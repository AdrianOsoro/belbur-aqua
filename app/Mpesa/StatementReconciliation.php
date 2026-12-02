<?php

namespace App\Mpesa;

use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
 * Only for the days the statement covers. Reads only: nothing is recorded or changed.
 *
 * @phpstan-type Reconciliation array{from: string, to: string, statement_total: string, recorded_total: string, statement_count: int, recorded_count: int, not_on_statement: list<array{payment_id: int, payment_number: string, customer_id: int, reference: string, amount: string, paid_at: string}>, not_recorded: list<array{receipt: string, amount: string, paid_at: string, payer: string|null, account: string|null}>, amounts_differ: list<array{receipt: string, statement: string, recorded: string, payment_ids: list<int>}>, reversed_but_recorded: list<array{receipt: string, recorded: string, payment_ids: list<int>}>, without_code: list<array{payment_id: int, payment_number: string, customer_id: int, amount: string, paid_at: string}>}
 */
final class StatementReconciliation
{
    public function __construct(private readonly ReadsStatements $reader) {}

    /**
     * @return Reconciliation
     */
    public function reconcile(UploadedFile $file, User $actor): array
    {
        Staff::admin($actor);
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'], true) || $file->getSize() > (int) config('mpesa.statement.max_file_kb', 5120) * 1024) {
            throw ValidationException::withMessages(['statement' => 'Upload the statement as a CSV file of at most 5 MB (in Excel: File → Save As → CSV).']);
        }
        $statement = $this->reader->read((string) $file->getRealPath(), (int) config('mpesa.statement.max_rows', 10000));

        return $this->compare($statement['rows'], $statement['reversals']);
    }

    /**
     * @param  list<array{receipt: string, paid_at: CarbonImmutable, amount: string, account: string|null, payer: string|null}>  $rows
     * @param  list<array{receipt: string, amount: string|null}>  $reversals
     * @return Reconciliation
     */
    public function compare(array $rows, array $reversals): array
    {
        if ($rows === []) {
            throw ValidationException::withMessages(['statement' => 'The statement has no money received to check against.']);
        }
        $zone = BusinessDate::timezone();
        $days = array_map(fn (array $row) => $row['paid_at']->setTimezone($zone)->toDateString(), $rows);
        [$from, $to] = [min($days), max($days)];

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
        $start = BusinessDate::instant(CarbonImmutable::parse($from, $zone));
        $end = BusinessDate::instant(CarbonImmutable::parse($to, $zone)->addDay());
        $inPeriod = Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')
            ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)->get();
        $codes = array_keys($received + $reversed);
        $byCode = Payment::query()->whereNull('reversed_at')
            // Written the same way as code() below: no spaces anywhere, capitals.
            ->whereIn(DB::raw("UPPER(REGEXP_REPLACE(transaction_reference, '\\s+', '', 'g'))"), $codes)->get();
        $payments = $inPeriod->concat($byCode)->unique('id');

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
        // Receipts set aside on the M-Pesa page as not a customer's payment are not "missing".
        $setAside = MpesaTransaction::query()->where('status', MpesaTransaction::IGNORED)
            ->whereIn('trans_id', array_keys($received))->pluck('trans_id')->map(fn ($code) => self::code((string) $code))->flip();

        $result = ['not_on_statement' => [], 'not_recorded' => [], 'amounts_differ' => [], 'reversed_but_recorded' => [], 'without_code' => []];
        foreach ($recordedByCode as $code => $list) {
            $total = array_reduce($list, fn (string $sum, Payment $p) => Decimal::add($sum, (string) $p->amount), '0.00');
            $ids = array_map(fn (Payment $p) => $p->id, $list);
            if (isset($reversed[$code])) {
                $result['reversed_but_recorded'][] = ['receipt' => $code, 'recorded' => $total, 'payment_ids' => $ids];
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

        return [
            'from' => $from, 'to' => $to,
            'statement_total' => array_reduce($received, fn (string $sum, array $r) => Decimal::add($sum, $r['amount']), '0.00'),
            'statement_count' => count($received),
            'recorded_total' => $inPeriod->reduce(fn (string $sum, Payment $p) => Decimal::add($sum, (string) $p->amount), '0.00'),
            'recorded_count' => $inPeriod->count(),
        ] + $result;
    }

    /** An M-Pesa code as written anywhere: "qk 1234 567x " → "QK1234567X". */
    private static function code(string $reference): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $reference));
    }

    /** @return array{payment_id: int, payment_number: string, customer_id: int, amount: string, paid_at: string} */
    private static function payment(Payment $payment): array
    {
        return [
            'payment_id' => $payment->id, 'payment_number' => (string) $payment->payment_number, 'customer_id' => (int) $payment->customer_id,
            'amount' => Decimal::normalize((string) $payment->amount), 'paid_at' => $payment->paid_at->setTimezone(BusinessDate::timezone())->format('j M Y H:i'),
        ];
    }
}
