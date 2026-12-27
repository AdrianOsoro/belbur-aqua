<?php

namespace App\Mpesa;

use App\Kcb\SamePayment;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\RustTools;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * A bank or M-Pesa statement held against what is recorded, both ways. Reading a statement on the M-Pesa page
 * finds the money the statement shows; this also finds what the app shows that the statement does not:
 *
 * - **recorded, not on the statement**: an M-Pesa payment with a code the statement never received (mistyped,
 *   cash entered as M-Pesa, or made up);
 * - **on the statement, not recorded**: money received with no live payment (and not set aside on the M-Pesa
 *   page as not a customer's);
 * - **amounts differ**: the payments recorded under a code add up to something else than the statement;
 * - **reversed, still recorded**: M-Pesa took the money back, the payment still counts;
 * - **recorded without a code**: M-Pesa payments that cannot be checked at all.
 *
 * With two Paybills, M-Pesa payments known to have been paid to the other one are left out, and the report says how
 * many: they are on that Paybill's statement, never on this one. A payment whose Paybill is not known stays in.
 *
 * Only for the days the statement covers. Reads only: nothing is recorded or changed.
 *
 * @phpstan-type Reconciliation array{from: string, to: string, statement_total: string, recorded_total: string, statement_count: int, recorded_count: int, not_on_statement: list<array{payment_id: int, payment_number: string, customer_id: int, reference: string, amount: string, paid_at: string}>, not_recorded: list<array{receipt: string, amount: string, paid_at: string, payer: string|null, account: string|null}>, amounts_differ: list<array{receipt: string, statement: string, recorded: string, payment_ids: list<int>}>, reversed_but_recorded: list<array{receipt: string, recorded: string, payment_ids: list<int>}>, without_code: list<array{payment_id: int, payment_number: string, customer_id: int, amount: string, paid_at: string}>, overlaps?: list<array<string,mixed>>, review_receipts?: list<array<string,mixed>>, ranges?: list<array{string,string}>, paybill?: string|null, other_paybills?: list<array{paybill: string, count: int, total: string}>}
 */
final class StatementReconciliation
{
    public function __construct(private readonly ReadsStatements $reader) {}

    /**
     * @return Reconciliation
     */
    public function reconcile(UploadedFile $file, User $actor, ?string $paybill = null): array
    {
        return $this->reconcileUploads([$file], $actor, $paybill);
    }

    private function uploadPath(UploadedFile $file): string
    {
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'], true) || $file->getSize() > (int) config('mpesa.statement.max_file_kb', 5120) * 1024) {
            throw ValidationException::withMessages(['statement' => 'Upload the statement as a CSV file of at most 5 MB (in Excel: File → Save As → CSV).']);
        }

        return (string) $file->getRealPath();
    }

    /** @return Reconciliation */
    public function reconcilePair(UploadedFile $first, UploadedFile $second, User $actor, ?string $paybill = null): array
    {
        return $this->reconcileUploads([$first, $second], $actor, $paybill);
    }

    /**
     * @param  non-empty-list<UploadedFile>  $files
     * @return Reconciliation
     */
    private function reconcileUploads(array $files, User $actor, ?string $paybill): array
    {
        Staff::admin($actor);
        $paybill = Paybills::forStatement($paybill);
        $wrongPaybill = null;
        $paths = array_map($this->uploadPath(...), $files);
        try {
            $statements = [];
            foreach ($paths as $path) {
                $statement = $this->reader->read($path, (int) config('mpesa.statement.max_rows', 10000));
                $statements[] = ['rows' => $statement['rows'], 'reversals' => $statement['reversals']];
            }
            try {
                Paybills::refuseWrongStatement($paybill, array_merge(...array_map(fn (array $statement): array => array_column($statement['rows'], 'receipt'), $statements)));
            } catch (ValidationException $wrongPaybill) {
                throw $wrongPaybill;
            }
            if (count($paths) === 1) {
                return $this->compare($statements[0]['rows'], $statements[0]['reversals'], $paths[0], paybill: $paybill);
            }
            $pair = new OverlappingStatements($paths, $statements);

            return $this->compare($pair->rows, $pair->reversals, $paths[0], $pair, $paybill);
        } catch (ValidationException $rejected) {
            // (Not a statement of the wrong Paybill: the Rust tool reads the file only, and would be marked as disagreeing.)
            if ($rejected !== $wrongPaybill && config('mpesa.statement.reconciliation') === 'compare') {
                app(RustReconciliation::class)->compareRejection($paths, $rejected);
            }
            throw $rejected;
        }
    }

    /**
     * @param  list<array{row?:int,file?:int,receipt: string, paid_at: CarbonImmutable, amount: string, account: string|null, payer: string|null}>  $rows
     * @param  list<array{receipt: string, amount: string|null}>  $reversals
     * @return Reconciliation
     */
    public function compare(array $rows, array $reversals, ?string $path = null, ?OverlappingStatements $pair = null, ?string $paybill = null): array
    {
        $zone = BusinessDate::timezone();
        $ranges = $pair->ranges ?? [];
        if ($pair === null && $rows !== []) {
            $days = array_map(fn (array $row) => $row['paid_at']->setTimezone($zone)->toDateString(), $rows);
            $ranges[] = [min($days), max($days)];
        }
        if ($ranges === []) {
            throw ValidationException::withMessages(['statement' => 'The statement has no money received to check against.']);
        }
        [$from, $to] = [min(array_column($ranges, 0)), max(array_column($ranges, 1))];

        // The statement's money in, by receipt (a receipt appears once; twice would be the bank's own error).
        $received = [];
        foreach ($rows as $row) {
            $code = self::code($row['receipt']);
            $received[$code] = [
                'amount' => Decimal::add($received[$code]['amount'] ?? '0', $row['amount']),
                'paid_at' => $row['paid_at']->setTimezone($zone),
                'payer' => $row['payer'], 'account' => $row['account'],
            ];
        }
        $reversed = array_fill_keys(array_map(fn (array $r) => self::code($r['receipt']), $reversals), true);

        // Live M-Pesa payments on those days (by the business day they were paid), and any live payment under a
        // code the statement names, whatever its day or method (a statement receipt entered as Bank still counts).
        $inPeriod = Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')
            ->where(function ($query) use ($ranges, $zone) {
                foreach ($ranges as [$start, $end]) {
                    $query->orWhere(fn ($range) => $range->where('paid_at', '>=', BusinessDate::instant(CarbonImmutable::parse($start, $zone)))
                        ->where('paid_at', '<', BusinessDate::instant(CarbonImmutable::parse($end, $zone)->addDay())));
                }
            })->get();
        $conflicts = $pair->conflicts ?? [];
        $codes = array_keys($received + $reversed + $conflicts);
        [$inPeriod, $elsewhere] = $this->withoutOtherPaybills($inPeriod, array_map('strval', $codes), $paybill);
        [$inPeriod, $kcb] = $this->byStatementCode($inPeriod, $rows, array_map('strval', $codes));
        $byCode = Payment::query()->whereNull('reversed_at')
            // Written the same way as code() below: no spaces anywhere, capitals.
            ->whereIn(DB::raw("UPPER(REGEXP_REPLACE(transaction_reference, '\\s+', '', 'g'))"), [...$codes, ...array_map('strval', array_keys($kcb))])->get()
            ->each(fn (Payment $payment) => self::rename($payment, $kcb));
        $payments = $inPeriod->concat($byCode)->unique('id');

        // Receipts set aside on the M-Pesa page as not a customer's payment are not "missing".
        $setAside = MpesaTransaction::query()->where('status', MpesaTransaction::IGNORED)
            ->where(fn ($q) => $q->whereIn('trans_id', array_keys($received))->orWhereIn('statement_code', array_keys($received)))->selectRaw('COALESCE(statement_code, trans_id) AS code')->pluck('code')->map(fn ($code) => self::code((string) $code))->flip();

        $mode = config('mpesa.statement.reconciliation', 'php');
        if ($path !== null && in_array($mode, ['compare', 'rust'], true)) {
            $byId = $payments->keyBy('id');
            $inPeriodIds = array_fill_keys($inPeriod->pluck('id')->all(), true);
            $known = $received + $reversed + $conflicts;
            $aliases = [];
            $ledger = [];
            foreach ($payments as $payment) {
                $code = self::code((string) $payment->transaction_reference);
                // Free-form references can contain personal details. Only statement codes leave Laravel.
                if ($code !== '' && ! array_key_exists($code, $known)) {
                    $code = $aliases[$code] ??= '#'.count($aliases);
                }
                $ledger[] = ['id' => $payment->id, 'code' => $code, 'amount' => (string) $payment->amount, 'in_period' => isset($inPeriodIds[$payment->id])];
            }
            try {
                $tool = app(RustReconciliation::class);
                $rust = $tool->report($path, ['format' => $pair === null ? 1 : 2, 'ranges' => $ranges, 'from' => $from, 'to' => $to, 'codes' => array_map('strval', $codes),
                    'payments' => $ledger, 'ignored' => array_map('strval', $setAside->keys()->all())], $byId, $rows, $pair);
                if ($mode === 'rust') {
                    return $rust + $elsewhere;
                }
            } catch (\Throwable $failure) {
                Log::warning('Statement reconciliation used PHP.', ['reason' => $failure::class]);
            }
        }
        $php = $this->phpReport($from, $to, $received, $reversed, $inPeriod, $payments, $setAside, $pair);
        if ($path !== null && $mode === 'compare') {
            $differences = isset($rust) ? ComparingStatementReader::differences($php, $rust) : ['tool unavailable or incompatible'];
            RustTools::recordComparison('statement-reconciler', $differences === []);
            if ($differences !== []) {
                Log::warning('Statement reconciliations differ.', ['fields' => array_slice($differences, 0, 25)]);
            }
        }

        return $php + $elsewhere;
    }

    /**
     * Payments KCB reported without their M-Pesa code are recorded under KCB's reference, and the statement names them
     * by the code: give each its code here, in memory only, so the two are held against each other.
     *
     * @param  Collection<int, Payment>  $payments
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $codes
     * @return array{Collection<int, Payment>, array<string, string>} the payments, and KCB's reference => M-Pesa code
     */
    private function byStatementCode(Collection $payments, array $rows, array $codes): array
    {
        $references = $payments->map(fn (Payment $p) => self::code((string) $p->transaction_reference))->filter()->unique()->values()->all();
        $named = MpesaTransaction::query()->where('source', 'KCB')->where(fn ($q) => $q->whereIn('trans_id', $references)->orWhereIn('statement_code', $codes))->get(['trans_id', 'statement_code', 'bank_reference', 'amount', 'paid_at']);
        $kcb = $named->whereNotNull('statement_code')->pluck('statement_code', 'trans_id')->all();
        // A statement not read on the M-Pesa page yet: matched as it will be there, by the bank's own reference.
        $waiting = $named->filter(fn (MpesaTransaction $t) => $t->statement_code === null && $t->trans_id === $t->bank_reference)->keyBy('trans_id');
        foreach ($waiting->isEmpty() ? [] : $rows as $row) {
            $transaction = $waiting->get((string) SamePayment::bankReference($row['raw'] ?? null));
            if ($transaction !== null && ! isset($kcb[$transaction->trans_id]) && Decimal::compare((string) $transaction->amount, (string) $row['amount']) === 0 && abs($transaction->paid_at->diffInDays($row['paid_at'])) <= 3) {
                $kcb[$transaction->trans_id] = self::code((string) $row['receipt']);
            }
        }

        return [$payments->each(fn (Payment $payment) => self::rename($payment, $kcb)), $kcb];
    }

    /** @param  array<string, string>  $kcb */
    private static function rename(Payment $payment, array $kcb): void
    {
        $payment->transaction_reference = $kcb[self::code((string) $payment->transaction_reference)] ?? $payment->transaction_reference;
    }

    /**
     * Take out the payments known to have been paid to another Paybill, unless this statement names their code (then
     * the statement is right). Done here, before the figures are worked out, so PHP and the Rust tool get the same list.
     *
     * @param  Collection<int, Payment>  $inPeriod
     * @param  list<string>  $codes
     * @return array{Collection<int, Payment>, array{paybill: string|null, other_paybills: list<array{paybill: string, count: int, total: string}>}}
     */
    private function withoutOtherPaybills(Collection $inPeriod, array $codes, ?string $paybill): array
    {
        if ($paybill === null) {
            return [$inPeriod, ['paybill' => null, 'other_paybills' => []]];
        }
        $onStatement = array_fill_keys($codes, true);
        $asked = $inPeriod->map(fn (Payment $p) => self::code((string) $p->transaction_reference))->filter(fn (string $code) => $code !== '' && ! isset($onStatement[$code]))->unique()->values();
        $known = MpesaTransaction::query()->whereIn('trans_id', $asked)->whereNotNull('paybill')->where('paybill', '!=', $paybill)->pluck('paybill', 'trans_id');
        [$left, $kept] = $inPeriod->partition(fn (Payment $p) => $known->has(self::code((string) $p->transaction_reference)));
        $others = array_values($left->groupBy(fn (Payment $p) => (string) $known[self::code((string) $p->transaction_reference)])->sortKeys()
            ->map(fn (Collection $payments, int|string $other) => ['paybill' => (string) $other, 'count' => $payments->count(),
                'total' => $payments->reduce(fn (string $sum, Payment $p) => Decimal::add($sum, (string) $p->amount), '0.00')])->all());

        return [$kept->values(), ['paybill' => $paybill, 'other_paybills' => $others]];
    }

    /**
     * @param  array<string, array{amount:string,paid_at:CarbonImmutable,payer:?string,account:?string}>  $received
     * @param  array<string, bool>  $reversed
     * @param  Collection<int, Payment>  $inPeriod
     * @param  Collection<int, Payment>  $payments
     * @param  Collection<string, int|string>  $setAside
     * @return Reconciliation
     */
    private function phpReport(string $from, string $to, array $received, array $reversed, Collection $inPeriod, Collection $payments, Collection $setAside, ?OverlappingStatements $pair): array
    {
        $recordedByCode = [];
        $withoutCode = [];
        foreach ($payments as $payment) {
            $code = self::code((string) $payment->transaction_reference);
            if ($code === '') {
                $withoutCode[] = $payment;

                continue;
            }
            $recordedByCode[$code][] = $payment;
        }
        $result = ['not_on_statement' => [], 'not_recorded' => [], 'amounts_differ' => [], 'reversed_but_recorded' => [], 'without_code' => []];
        foreach ($recordedByCode as $code => $list) {
            $total = array_reduce($list, fn (string $sum, Payment $p) => Decimal::add($sum, (string) $p->amount), '0.00');
            $ids = array_map(fn (Payment $p) => $p->id, $list);
            if (isset($reversed[$code])) {
                $result['reversed_but_recorded'][] = ['receipt' => $code, 'recorded' => $total, 'payment_ids' => $ids];
            } elseif (isset($pair->conflicts[$code])) {
                continue;
            } elseif (! isset($received[$code])) {
                foreach ($list as $payment) {
                    $result['not_on_statement'][] = self::payment($payment) + ['reference' => $code];
                }
            } elseif (Decimal::compare($total, $received[$code]['amount']) !== 0) {
                $result['amounts_differ'][] = ['receipt' => $code, 'statement' => $received[$code]['amount'], 'recorded' => $total, 'payment_ids' => $ids];
            }
        }
        foreach ($received as $code => $row) {
            if (! isset($recordedByCode[$code]) && ! isset($setAside[$code]) && ! isset($reversed[$code])) {
                $result['not_recorded'][] = ['receipt' => $code, 'amount' => $row['amount'], 'paid_at' => $row['paid_at']->format('j M Y H:i'), 'payer' => $row['payer'], 'account' => $row['account']];
            }
        }
        $result['without_code'] = array_map(fn (Payment $p) => self::payment($p), $withoutCode);
        if ($pair !== null) {
            $result['overlaps'] = $pair->overlaps;
            $result['review_receipts'] = array_map(function (array $item) use ($recordedByCode): array {
                if ($item['different_amounts']) {
                    $item['recorded_payments'] = array_map(self::payment(...), $recordedByCode[$item['receipt']] ?? []);
                }

                return $item;
            }, $pair->review);
            $result['ranges'] = $pair->ranges;
        }

        return [
            'from' => $from, 'to' => $to,
            'statement_total' => array_reduce($received, fn (string $sum, array $r) => Decimal::add($sum, $r['amount']), '0.00'),
            'statement_count' => count($received),
            'recorded_total' => $inPeriod->reduce(fn (string $sum, Payment $p) => Decimal::add($sum, (string) $p->amount), '0.00'),
            'recorded_count' => $inPeriod->count(),
        ] + $result;
    }

    /** An M-Pesa code as written anywhere: "qk 1234 567x " → "QK1234567X". */
    public static function code(string $reference): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $reference));
    }

    /** @return array{payment_id: int, payment_number: string, customer_id: int, amount: string, paid_at: string} */
    public static function payment(Payment $payment): array
    {
        return [
            'payment_id' => $payment->id, 'payment_number' => (string) $payment->payment_number, 'customer_id' => (int) $payment->customer_id,
            'amount' => Decimal::normalize((string) $payment->amount), 'paid_at' => $payment->paid_at->setTimezone(BusinessDate::timezone())->format('j M Y H:i'),
        ];
    }
}
