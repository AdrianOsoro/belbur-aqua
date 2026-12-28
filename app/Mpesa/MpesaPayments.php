<?php

namespace App\Mpesa;

use App\Kcb\KcbNotification;
use App\Kcb\SamePayment;
use App\Models\AccountAdjustment;
use App\Models\Activity;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\MpesaImport;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns M-Pesa payments (statement rows now, Safaricom notifications later) into recorded payments.
 * Each is matched to a customer by the account number they typed; matched payments are recorded
 * oldest charge first, and the rest wait for an administrator, who can also send a payment to a
 * specific charge when the customer asked for that. A receipt is never recorded twice.
 */
final class MpesaPayments
{
    /** Charge types an administrator can send a payment to. */
    public const TARGETS = [
        'bill_id' => Bill::class,
        'reconnection_request_id' => ReconnectionRequest::class,
        'account_adjustment_id' => AccountAdjustment::class,
        'service_fee_id' => ServiceFee::class,
    ];

    /** Held while a statement or a KCB notification is filed, so neither misses the other's rows. */
    private const KCB_LOCK = 'KCB FILING';

    public function __construct(
        private ReadsStatements $reader,
        private AccountMatcher $matcher,
        private PaymentService $payments,
    ) {}

    /** Read a statement and file each money-in row as matched, needing review, or already recorded. Nothing is paid yet. */
    public function stageStatement(UploadedFile $file, User $actor, ?string $paybill = null): MpesaImport
    {
        $actor = Staff::admin($actor);
        $paybill = Paybills::forStatement($paybill);
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'txt'], true) || $file->getSize() > (int) config('mpesa.statement.max_file_kb', 5120) * 1024) {
            throw ValidationException::withMessages(['statement' => 'Upload the statement as a CSV file of at most 5 MB (in Excel: File → Save As → CSV).']);
        }
        $statement = $this->reader->read((string) $file->getRealPath(), (int) config('mpesa.statement.max_rows', 10000));
        Paybills::refuseWrongStatement($paybill, array_column($statement['rows'], 'receipt'));

        // Two administrators reading the same new statement at once: the second is told, not shown a server error.
        try {
            return $this->stageRows($file, $actor, $statement, $paybill);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['statement' => 'This statement was just read by someone else. Refresh the page to see it.']);
        }
    }

    /** @param  array<string, mixed>  $statement */
    private function stageRows(UploadedFile $file, User $actor, array $statement, ?string $paybill): MpesaImport
    {
        return DB::transaction(function () use ($file, $actor, $statement, $paybill) {
            // Every receipt the statement touches, locked first and in one order: two statements read at once with
            // the same receipts in opposite order deadlocked, and a reversal changed a receipt being assigned.
            /** @var list<array{receipt: string}> $statementRows */
            $statementRows = $statement['rows'];
            /** @var list<array{receipt: string}> $statementReversals */
            $statementReversals = $statement['reversals'];
            $receipts = array_unique(array_map(fn ($r) => strtoupper(trim((string) $r)), array_merge(array_column($statementRows, 'receipt'), array_column($statementReversals, 'receipt'))));
            sort($receipts);
            // First, one at a time with KCB's notifications: the same payment can arrive under another name in each.
            $this->payments->lockReference(self::KCB_LOCK);
            foreach ($receipts as $receipt) {
                $this->payments->lockReference($receipt);
            }
            $import = MpesaImport::query()->create(['file_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'uploaded_by' => $actor->id]);
            $summary = ['rows' => count($statement['rows']), 'seen_before' => 0, MpesaTransaction::MATCHED => 0, MpesaTransaction::NEEDS_REVIEW => 0, MpesaTransaction::ALREADY_RECORDED => 0];
            foreach ($statement['rows'] as $row) {
                $bankReference = SamePayment::bankReference($row['raw'] ?? null);
                if (($seen = SamePayment::known($row['receipt'], $bankReference, $row['amount'], $row['paid_at'])) !== null) {
                    $this->payments->lockReference($seen->trans_id);
                    SamePayment::name($seen, $row['receipt']);
                    // Its reversal was read before this line, when only the code was known.
                    if ($seen->mpesa_reversed_at !== null && $seen->source !== 'KCB') {
                        SamePayment::questionReversed($row['receipt'], $row['amount'], $row['paid_at'], $row['payer']);
                    }
                    $this->flagConflictingAmount($seen, $row['amount'], 'statement');
                    // Not known before, or an earlier statement was read under the wrong Paybill: this one corrects it.
                    if ($seen->paybill === null || $seen->source === 'STATEMENT') {
                        $this->paidTo($seen, $paybill);
                    }
                    // Matched by an earlier reading of a statement but never recorded: offered again with this one
                    // (re-reading said "nothing left to record" while they waited unrecorded).
                    if ($seen->fresh()?->status === MpesaTransaction::MATCHED && $seen->source === 'STATEMENT') {
                        $seen->update(['import_id' => $import->id, 'source_row' => $row['row']]);
                        $summary[MpesaTransaction::MATCHED]++;

                        continue;
                    }
                    $summary['seen_before']++; // in an earlier statement or notification

                    continue;
                }
                $transaction = $this->file('STATEMENT', $row['receipt'], $row['amount'], $row['paid_at'], $row['account'], $row['payer'], $row['raw'], $import->id, $row['row'], $paybill, $bankReference);
                $this->holdIfDoubtful($transaction);
                $summary[$transaction->status]++;
            }
            // Receipts the statement shows M-Pesa reversed: set aside if not recorded yet, flagged if already recorded.
            $summary['reversed'] = 0;
            $reversedButRecorded = [];
            foreach ($statement['reversals'] as $reversal) {
                // Kept as data (mpesa_reversed_at), not only in the note: a later move, repeat notification or
                // correction rewrote the note, and the reversed receipt could then be recorded again.
                // (A KCB payment is recorded under KCB's reference.)
                $names = SamePayment::names($reversal['receipt']);
                foreach ($names as $name) {
                    $this->payments->lockReference($name);
                }
                $live = self::liveTotal($reversal['receipt']);
                // Money held under the code by any method (a bank or cash entry of it is the same money).
                $recorded = Decimal::compare($live, '0') > 0 || Payment::query()->whereNull('reversed_at')->whereIn(DB::raw('UPPER(TRIM(transaction_reference))'), $names)->exists();
                $rows = MpesaTransaction::query()->whereIn('trans_id', $names)->lockForUpdate()->get();
                foreach ($rows as $transaction) {
                    $summary['reversed']++;
                    if ($transaction->mpesa_reversed_at === null && $transaction->source !== 'KCB') {
                        SamePayment::questionReversed($transaction->trans_id, (string) $transaction->amount, $transaction->paid_at, $transaction->payer);
                    }
                    $transaction->update(['mpesa_reversed_at' => $transaction->mpesa_reversed_at ?? now()] + (! $recorded && in_array($transaction->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::IGNORED], true)
                        ? ['status' => MpesaTransaction::IGNORED, 'note' => 'M-Pesa reversed this receipt (statement row '.$reversal['row'].'): no money was received.']
                        : ($recorded
                            ? ['note' => 'M-Pesa reversed this receipt (statement row '.$reversal['row'].'), but it is recorded as a payment: reverse that payment in the customer\'s Payments tab.']
                            : ['status' => MpesaTransaction::IGNORED, 'note' => 'M-Pesa reversed this receipt (statement row '.$reversal['row'].'): no money was received.'])));
                }
                // Not known as a receipt row (only from a payment typed by hand, from before go-live, or on an earlier
                // statement not read yet): remembered all the same, or the code could be recorded later.
                if ($rows->isEmpty()) {
                    $summary['reversed']++;
                    MpesaTransaction::query()->create(['source' => 'STATEMENT', 'import_id' => $import->id, 'source_row' => $reversal['row'], 'trans_id' => $reversal['receipt'], 'paybill' => $paybill,
                        // (Amount unknown when the statement shows none: a token amount, since a row needs one.)
                        // The M-Pesa money recorded, else the line's amount, else what other methods hold under it.
                        'amount' => Decimal::compare($live, '0') > 0 ? $live : ($reversal['amount'] ?? (($held = Decimal::normalize((string) Payment::query()->whereNull('reversed_at')
                            ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($reversal['receipt']))])->sum('amount'))) !== '0.00' ? $held : '0.01')), 'paid_at' => now()->utc(), 'status' => MpesaTransaction::IGNORED, 'mpesa_reversed_at' => now(),
                        'note' => $recorded
                            ? 'M-Pesa reversed this receipt (statement row '.$reversal['row'].'), but it is recorded as a payment: reverse that payment in the customer\'s Payments tab.'
                            : 'M-Pesa reversed this receipt (statement row '.$reversal['row'].'): no money was received.']);
                }
                if ($recorded) {
                    $reversedButRecorded[] = $names[0];
                }
            }
            $import->update(['summary' => $summary + ['reversed_but_recorded' => $reversedButRecorded, 'paybill' => $paybill, 'skipped' => $statement['skipped'], 'columns' => $statement['columns']]]);

            return $import;
        });
    }

    /**
     * Record the import's matched payments oldest charge first, except those the administrator held
     * back for review.
     *
     * @param  list<int>  $holdIds
     * @return array{recorded: int, already: int, review: int}
     */
    public function recordImport(MpesaImport $import, User $actor, array $holdIds = []): array
    {
        $actor = Staff::admin($actor);
        $result = ['recorded' => 0, 'already' => 0, 'review' => 0];
        foreach ($import->transactions()->where('status', MpesaTransaction::MATCHED)->orderBy('source_row')->get() as $transaction) {
            if (in_array($transaction->id, $holdIds, true)) {
                $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => 'Held for review when the statement was recorded.']);
                $result['review']++;

                continue;
            }
            $status = $this->record($transaction, Customer::query()->findOrFail($transaction->customer_id), $actor)->status;
            match ($status) {
                MpesaTransaction::RECORDED => $result['recorded']++,
                MpesaTransaction::ALREADY_RECORDED => $result['already']++,
                default => $result['review']++,
            };
        }

        return $result;
    }

    /**
     * Record a payment for a customer chosen by an administrator, optionally sent to one charge first
     * (the customer said what it was for); a targeted payment needs a reason, as on Record payment.
     */
    public function assign(MpesaTransaction $transaction, Customer $customer, User $actor, ?string $targetType = null, ?int $targetId = null, ?string $reason = null): MpesaTransaction
    {
        $actor = Staff::admin($actor);
        $transaction = $transaction->fresh() ?? $transaction; // as it is now, not as an older screen loaded it
        if (! in_array($transaction->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true)) {
            throw ValidationException::withMessages(['assign' => 'This payment has already been dealt with.']);
        }
        // The customer as they are now, too: a suggestion or a search shown before the account was closed (or merged
        // into another and deactivated) still offered them. PaymentService refuses it again under its lock.
        $customer = $customer->fresh() ?? throw ValidationException::withMessages(['customer' => 'That customer no longer exists. Choose who this payment is for.']);
        if ($customer->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['customer' => $customer->name.' ('.$customer->customer_number.') was closed after this page was loaded, so nothing was recorded. Choose who this payment is for.']);
        }
        $target = null;
        if ($targetType !== null) {
            $class = self::TARGETS[$targetType] ?? throw ValidationException::withMessages(['target' => 'Choose a valid charge.']);
            $target = $class::query()->findOrFail($targetId);
            if (blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Say why this payment goes to that charge, e.g. "customer asked for the reconnection fee".']);
            }
        }
        // The same money may be typed in for this customer already: said once, and assigning it again goes through.
        if (($typed = SamePayment::typedByHand($transaction, $customer->id)) !== null && ! str_contains((string) $transaction->note, $typed)) {
            $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => $typed]);
            throw ValidationException::withMessages(['assign' => $typed.' (Assign it once more to confirm.)']);
        }
        $transaction = $this->record($transaction, $customer, $actor, $target, $reason, strict: true);

        return $transaction;
    }

    /**
     * Record one M-Pesa payment as several customers' payments (someone paying for more than one
     * meter). The parts must add up to the receipt exactly; all are recorded or none.
     *
     * @param  list<array{customer: Customer, amount: string}>  $parts
     */
    public function split(MpesaTransaction $transaction, array $parts, User $actor): MpesaTransaction
    {
        $actor = Staff::admin($actor);
        $transaction = $transaction->fresh() ?? $transaction;
        if (! in_array($transaction->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true)) {
            throw ValidationException::withMessages(['split' => 'This payment has already been dealt with.']);
        }
        if (count($parts) < 2) {
            throw ValidationException::withMessages(['split' => 'A split needs at least two customers.']);
        }
        $customers = array_map(fn (array $part) => $part['customer']->id, $parts);
        if (count(array_unique($customers)) !== count($customers)) {
            throw ValidationException::withMessages(['split' => 'Each customer can appear only once; give them one part for their total.']);
        }
        $total = '0.00';
        foreach ($parts as $part) {
            // Cents only (100.004 was rounded quietly).
            if (preg_match('/\.\d{3,}\s*\z/', trim((string) $part['amount'])) === 1) {
                throw ValidationException::withMessages(['split' => 'Enter each part in shillings and cents (at most 2 decimals).']);
            }
            try {
                $amount = Decimal::nonNegative($part['amount'], 2);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['split' => 'Enter each part as an amount, e.g. 800.00.']);
            }
            if (Decimal::compare($amount, '0') <= 0) {
                throw ValidationException::withMessages(['split' => 'Every part must be more than zero.']);
            }
            $total = Decimal::add($total, $amount);
        }

        return DB::transaction(function () use ($transaction, $parts, $actor, $total) {
            // The receipt, its row, then every customer in id order: checked apart, a split and an Ignore both
            // "succeeded", and two splits listing customers in opposite orders deadlocked.
            $this->payments->lockReference($transaction->trans_id);
            $transaction = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (! in_array($transaction->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true)) {
                throw ValidationException::withMessages(['split' => 'This payment has already been dealt with.']);
            }
            Customer::query()->whereIn('id', array_map(fn (array $part) => $part['customer']->id, $parts))->orderBy('id')->lockForUpdate()->get();
            // What is left of the receipt (all of it, or the rest after a correction).
            $live = self::liveTotal($transaction->trans_id);
            $left = Decimal::subtract((string) $transaction->amount, $live);
            if (Decimal::compare($total, $left) !== 0) {
                throw ValidationException::withMessages(['split' => 'The parts add up to KES '.Decimal::format($total).' but KES '.Decimal::format($left).' of the payment is left to place.']);
            }
            $payments = [];
            $ever = self::paymentsEver($transaction->trans_id);
            foreach ($parts as $index => $part) {
                $payments[] = $this->payments->recordAndAllocate(
                    $part['customer'], null, Decimal::normalize($part['amount']), 'MPESA', $transaction->paid_at, $actor, $transaction->trans_id,
                    notes: 'Part of M-Pesa '.$transaction->trans_id.' split between '.count($parts).' customers'.($transaction->payer ? ' · '.$transaction->payer : ''),
                    operationKey: $this->operationKey('mpesa:'.$transaction->trans_id.':'.$part['customer']->id.($ever > 0 ? ':after-'.$ever : '')),
                    // (Or a receipt in review whose code a bank or cash entry holds: decided on the data, not the note.)
                    allowRepeatedReference: $index > 0 || Decimal::compare($live, '0') > 0 || ($transaction->status === MpesaTransaction::NEEDS_REVIEW
                        && Payment::query()->whereNull('reversed_at')->where('method', '!=', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($transaction->trans_id))])->exists()),
                    receiptRemainder: Decimal::compare($live, '0') > 0,
                );
            }
            $transaction->update([
                'status' => MpesaTransaction::RECORDED, 'payment_id' => $payments[0]->id, 'customer_id' => $parts[0]['customer']->id,
                'note' => 'Split: '.collect($parts)->map(fn ($part) => $part['customer']->customer_number.' KES '.Decimal::format(Decimal::normalize($part['amount'])))->join('; '),
                'resolved_by' => $actor->id, 'resolved_at' => now(),
            ]);

            return $transaction;
        });
    }

    public function ignore(MpesaTransaction $transaction, User $actor, string $reason): void
    {
        $actor = Staff::admin($actor);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why this is not a customer payment.']);
        }
        // Decided on the row as it is now, not as an older screen saw it: a second admin's stale "Ignore" turned a
        // receipt already assigned (its payment recorded) into IGNORED. Under the receipt's lock: a payment typed
        // by hand at the same moment either waits and is then asked to confirm, or wins and this is refused.
        DB::transaction(function () use ($transaction, $actor, $reason) {
            $this->payments->lockReference($transaction->trans_id);
            if (Decimal::compare(self::liveTotal($transaction->trans_id), '0') > 0) {
                throw ValidationException::withMessages(['assign' => 'Payments are recorded under this receipt. Reverse them first if it was not a customer payment.']);
            }
            $ignored = MpesaTransaction::query()->whereKey($transaction->id)->whereIn('status', [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW])
                ->update(['status' => MpesaTransaction::IGNORED, 'note' => trim($reason), 'resolved_by' => $actor->id, 'resolved_at' => now(), 'updated_at' => now()]);
            if ($ignored !== 1) {
                throw ValidationException::withMessages(['assign' => 'This payment has already been dealt with.']);
            }
        });
        $transaction->refresh();
    }

    /**
     * After checking a receipt that came back with a different amount: the amount already recorded is right.
     * The row leaves review (it could not be assigned, split or ignored with its money recorded).
     */
    public function keepAsRecorded(MpesaTransaction $transaction, User $actor): MpesaTransaction
    {
        $actor = Staff::admin($actor);

        return DB::transaction(function () use ($transaction, $actor): MpesaTransaction {
            $this->payments->lockReference($transaction->trans_id);
            $row = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $live = self::liveTotal($row->trans_id);
            if (! in_array($row->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true) || Decimal::compare($live, (string) $row->amount) !== 0) {
                throw ValidationException::withMessages(['assign' => 'Only a receipt whose whole amount is recorded can be kept as it is.']);
            }
            if ($row->mpesa_reversed_at !== null) {
                throw ValidationException::withMessages(['assign' => 'M-Pesa reversed this receipt: no money was received. Reverse its payment in the customer\'s Payments tab instead.']);
            }
            // The figure that was checked is remembered, and only that one is not flagged again (a new figure is).
            // Read before the note that holds it is replaced.
            $reported = preg_match('/shows KES ([0-9,]+\.[0-9]{2})/', (string) $row->note, $m) === 1 ? Decimal::normalize(str_replace(',', '', $m[1])) : null;
            $row->update(['status' => $row->payment_id !== null ? MpesaTransaction::RECORDED : MpesaTransaction::ALREADY_RECORDED,
                'note' => 'Checked by '.$actor->name.': KES '.Decimal::format($live).' recorded is right.', 'resolved_by' => $actor->id, 'resolved_at' => now()]);
            ActivityLog::record('mpesa receipt checked', $row, $reported !== null ? ['reported_amount' => [$reported, $live]] : [],
                'M-Pesa '.$row->trans_id.' kept at KES '.Decimal::format($live).' after a different amount was reported.');

            return $row;
        });
    }

    /**
     * Correct a receipt's amount (M-Pesa's later figure is the right one): the cap on what can be recorded under
     * its code follows, and any rest can then be assigned. Never below what is already recorded.
     */
    public function correctAmount(MpesaTransaction $transaction, string $amount, User $actor, string $reason): MpesaTransaction
    {
        $actor = Staff::admin($actor);
        $amount = Decimal::fromMoneyInput($amount) ?? throw ValidationException::withMessages(['correctedAmount' => 'Enter the amount, e.g. 1500.00.']);
        if (mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages(['reason' => 'Say how you checked the amount (e.g. M-Pesa statement line, Safaricom).']);
        }

        return DB::transaction(function () use ($transaction, $amount, $actor, $reason): MpesaTransaction {
            $this->payments->lockReference($transaction->trans_id);
            $row = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($row->status !== MpesaTransaction::NEEDS_REVIEW) {
                throw ValidationException::withMessages(['correctedAmount' => 'Only a receipt waiting for review can have its amount corrected.']);
            }
            if ($row->mpesa_reversed_at !== null) {
                throw ValidationException::withMessages(['correctedAmount' => 'M-Pesa reversed this receipt: no money was received, so there is no amount to correct.']);
            }
            $live = self::liveTotal($row->trans_id);
            if (Decimal::compare($amount, '0') <= 0 || Decimal::compare($amount, $live) < 0) {
                throw ValidationException::withMessages(['correctedAmount' => 'KES '.Decimal::format($live).' is already recorded under this receipt: the amount cannot be less. If too much was recorded, reverse that payment first (customer page, Payments).']);
            }
            $before = (string) $row->amount;
            $done = Decimal::compare($amount, $live) === 0;
            $row->update(['amount' => $amount,
                'status' => $done ? ($row->payment_id !== null ? MpesaTransaction::RECORDED : MpesaTransaction::ALREADY_RECORDED) : MpesaTransaction::NEEDS_REVIEW,
                'note' => 'Amount corrected by '.$actor->name.' from KES '.Decimal::format($before).' to KES '.Decimal::format($amount).': '.trim($reason)
                    .($done ? '' : '. KES '.Decimal::format(Decimal::subtract($amount, $live)).' is left to assign.')]);
            ActivityLog::record('mpesa amount corrected', $row, ['amount' => [$before, $amount]], 'M-Pesa '.$row->trans_id.' amount corrected: '.trim($reason));

            return $row;
        });
    }

    /**
     * The same receipt again with a different amount (a later statement, a repeated notification): the stored
     * row is not trusted silently. It goes back for review with both amounts, nothing recorded changes.
     */
    private function flagConflictingAmount(MpesaTransaction $existing, string $amount, string $source): MpesaTransaction
    {
        // Under the receipt's lock and as the row is now: an assign or split at the same moment wrote over a flag
        // set from a stale copy, and the row left the queue with the conflict unseen.
        return DB::transaction(function () use ($existing, $amount, $source): MpesaTransaction {
            $this->payments->lockReference($existing->trans_id);
            $existing = MpesaTransaction::query()->lockForUpdate()->findOrFail($existing->id);
            // Not again for a figure an administrator already checked and kept (re-reading the same statement sent
            // it straight back to review); a new figure is flagged.
            $checked = Activity::query()->where('action', 'mpesa receipt checked')->where('subject_type', 'MpesaTransaction')->where('subject_id', (string) $existing->id)
                ->get(['changes'])->contains(fn (Activity $a) => isset($a->changes['reported_amount'][0]) && Decimal::compare((string) $a->changes['reported_amount'][0], $amount) === 0);
            if (Decimal::compare($amount, (string) $existing->amount) !== 0 && $existing->status !== MpesaTransaction::IGNORED && ! $checked) {
                $existing->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'resolved_by' => null, 'resolved_at' => null,
                    'note' => 'A later '.$source.' shows KES '.Decimal::format($amount).' for this receipt, but KES '.Decimal::format((string) $existing->amount)
                        .' was filed (KES '.Decimal::format(self::liveTotal($existing->trans_id)).' recorded). Check the receipt with M-Pesa before changing anything.']);
            }

            return $existing;
        });
    }

    /**
     * A payment notification from Safaricom (Daraja C2B confirmation). Stored once per receipt; recorded
     * straight away when automatic recording is on, otherwise it waits on the M-Pesa page.
     *
     * @param  array<string, mixed>  $payload
     */
    public function receiveNotification(array $payload): MpesaTransaction
    {
        $receipt = strtoupper(trim((string) ($payload['TransID'] ?? '')));
        // Exact decimal, never via a float; "1e3" and amounts beyond any real payment are refused (a huge
        // amount used to crash with a database overflow, so Safaricom kept retrying).
        $amount = Decimal::fromMoneyInput((string) ($payload['TransAmount'] ?? ''));
        $timeText = (string) ($payload['TransTime'] ?? '');
        try {
            $time = CarbonImmutable::createFromFormat('!YmdHis', $timeText, BusinessDate::timezone());
        } catch (\Throwable) {
            $time = false;
        }
        // A real date only: month 13 or day 32 would otherwise roll over into another date.
        if ($time !== false && $time->format('YmdHis') !== $timeText) {
            $time = false;
        }
        if (preg_match('/\A[A-Z0-9]{10}\z/', $receipt) !== 1 || $amount === null || Decimal::compare($amount, '0') <= 0
            || Decimal::compare($amount, PaymentService::MAX_AMOUNT) > 0 || $time === false) {
            throw ValidationException::withMessages(['payload' => 'Not a valid M-Pesa payment notification.']);
        }
        $paybill = Paybills::number($payload['BusinessShortCode'] ?? null) ?? Paybills::number(config('mpesa.shortcode'));
        $existing = MpesaTransaction::query()->where('trans_id', $receipt)->first();
        if ($existing !== null) {
            $this->paidTo($existing, $paybill);

            return $this->flagConflictingAmount($existing, $amount, 'payment notification');
        }
        $payer = trim(implode(' ', array_filter([$payload['FirstName'] ?? null, $payload['MiddleName'] ?? null, $payload['LastName'] ?? null]))).(filled($payload['MSISDN'] ?? null) ? ' ('.$payload['MSISDN'].')' : '');
        try {
            $transaction = DB::transaction(fn () => $this->file('C2B', $receipt, $amount, $time,
                isset($payload['BillRefNumber']) ? mb_substr((string) $payload['BillRefNumber'], 0, 100) : null, mb_substr($payer, 0, 150), $payload, paybill: $paybill));
            $this->holdIfDoubtful($transaction);
        } catch (UniqueConstraintViolationException) {
            return MpesaTransaction::query()->where('trans_id', $receipt)->firstOrFail(); // Safaricom retried at the same moment
        }
        $system = self::autoRecording() ? $this->systemUser() : null;
        if ($transaction->status === MpesaTransaction::MATCHED && $system !== null) {
            $transaction = $this->record($transaction, Customer::query()->findOrFail($transaction->customer_id), $system);
        }

        return $transaction;
    }

    /**
     * A payment KCB reported (App\Kcb\KcbNotification; its signature is already checked). Stored once, whether KCB sends
     * it again, a statement showed it first or shows it later, or it was typed in by hand. Recorded straight away when
     * automatic recording is on and nothing about it is in doubt; otherwise it waits on the M-Pesa page.
     */
    public function receiveKcbNotification(KcbNotification $notification): MpesaTransaction
    {
        $paidAt = $notification->paidAt ?? CarbonImmutable::now();
        $transaction = DB::transaction(function () use ($notification, $paidAt): MpesaTransaction {
            $this->payments->lockReference(self::KCB_LOCK);
            $code = $notification->mpesaCode;
            $bankReference = $notification->bankReference === $code ? null : $notification->bankReference;
            $clash = $code !== null && $bankReference !== null ? SamePayment::clash($code, $bankReference, $paidAt) : null;
            [$code, $named] = $clash === null ? [$code, null] : [null, $code];
            $names = array_values(array_filter([$code, $bankReference]));
            sort($names);
            foreach ($names as $name) {
                $this->payments->lockReference($name);
            }
            $paybill = $notification->isOurs() ? Paybills::number(Paybills::main()) : null;
            $existing = SamePayment::known($code, $bankReference, $notification->amount, $paidAt);
            if ($existing !== null) {
                if ($code !== null) {
                    SamePayment::name($existing, $code);
                }
                if ($bankReference !== null && $existing->bank_reference === null) {
                    $existing->update(['bank_reference' => $bankReference]);
                }
                if ($existing->paybill === null) {
                    $this->paidTo($existing, $paybill);
                }

                return $this->flagConflictingAmount($existing, $notification->amount, 'KCB notification');
            }
            $transaction = $this->file('KCB', $code ?? $notification->bankReference, $notification->amount, $paidAt, $notification->account, $notification->payer, $notification->raw,
                paybill: $paybill, bankReference: $bankReference);
            if (! $notification->isOurs()) {
                $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'customer_id' => null, 'note' => 'KCB says this was paid to '.(implode(', ', $notification->paidTo) ?: 'an account it did not name')
                    .', which is not one of Belbur\'s (KCB_ACCOUNTS). Check with KCB before recording it.']);
            } elseif ($clash === 'dates') {
                $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => 'KCB gives this payment the M-Pesa code '.$named.', which is already here on another day. If it is the same money, mark this as not a customer payment; if not, assign it.']);
            }
            $this->holdIfDoubtful($transaction);

            return $transaction;
        });
        $system = $transaction->source === 'KCB' && $transaction->status === MpesaTransaction::MATCHED && config('mpesa.c2b.auto_record') ? $this->systemUser() : null;

        return $system === null ? $transaction : $this->record($transaction, Customer::query()->findOrFail($transaction->customer_id), $system);
    }

    /** A payment that may be one the app already has under its other name waits for an administrator. */
    private function holdIfDoubtful(MpesaTransaction $transaction): void
    {
        if (in_array($transaction->status, [MpesaTransaction::MATCHED, MpesaTransaction::ALREADY_RECORDED], true) && ($doubt = SamePayment::doubt($transaction)) !== null) {
            $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => $doubt]);
        } elseif ($transaction->status === MpesaTransaction::NEEDS_REVIEW && $transaction->customer_id === null && ($doubt = SamePayment::doubt($transaction)) !== null) {
            $transaction->update(['note' => trim($transaction->note.' '.$doubt)]);
        }
    }

    /**
     * A payment made from a prompt this app sent (M-Pesa Express, App\Mpesa\PayPrompts): filed and recorded exactly
     * like a payment notification, under its receipt. The same receipt arriving again (Safaricom's C2B notification,
     * a statement upload) is recognised by trans_id and never recorded twice, whichever comes first.
     *
     * @param  bool  $record  whether a matched payment may be recorded straight away (the caller trusts the result)
     * @param  string|null  $holdNote  set: filed, but held for an administrator with this note
     * @param  string|null  $note  set: a matched payment that is not recorded straight away waits with this note
     * @param  array<string, mixed>  $raw
     */
    public function receivePromptPayment(string $receipt, string $amount, CarbonImmutable $paidAt, string $account, ?string $payer, array $raw, bool $record, ?string $holdNote = null, ?string $note = null): MpesaTransaction
    {
        $paybill = Paybills::number(config('mpesa.stk.shortcode'));
        $existing = MpesaTransaction::query()->where('trans_id', $receipt)->first();
        if ($existing !== null) {
            $this->paidTo($existing, $paybill);

            return $this->flagConflictingAmount($existing, $amount, 'M-Pesa prompt result');
        }
        try {
            $transaction = DB::transaction(fn () => $this->file('STK', $receipt, $amount, $paidAt, $account, $payer, $raw, paybill: $paybill));
            $this->holdIfDoubtful($transaction);
        } catch (UniqueConstraintViolationException) {
            return MpesaTransaction::query()->where('trans_id', $receipt)->firstOrFail(); // the C2B notification at the same moment
        }
        if ($holdNote !== null && $transaction->status === MpesaTransaction::MATCHED) {
            $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => $holdNote]);
        }
        $system = $record && config('mpesa.c2b.auto_record') ? $this->systemUser() : null;
        if ($transaction->status === MpesaTransaction::MATCHED && $system !== null) {
            $transaction = $this->record($transaction, Customer::query()->findOrFail($transaction->customer_id), $system);
        } elseif ($note !== null && $transaction->status === MpesaTransaction::MATCHED) {
            $transaction->update(['note' => $note]);
        }

        return $transaction;
    }

    /**
     * Likely customers for a payment nobody could match: the payer's phone number first, then
     * customers whose name appears in the payer details. Suggestions only; never recorded automatically.
     *
     * @return Collection<int, Customer>
     */
    public function suggestions(MpesaTransaction $transaction, int $limit = 3): Collection
    {
        // A mistyped customer number first: the check digit shows it is a slip, and the near numbers are few.
        $nearMisses = $this->matcher->nearMisses($transaction->account_reference, $limit);
        $byNumber = $nearMisses === [] ? collect() : Customer::query()->whereIn('id', $nearMisses)->orderBy('customer_number')->get();
        $payer = trim((string) $transaction->payer);
        if ($payer === '') {
            return $byNumber;
        }
        // Whoever this payer (phone and name) paid for before, most often first: a landlord paying for two tenants
        // gets both offered.
        $key = $transaction->payer_key ?? AccountMatcher::payerKey($payer);
        $byHistory = $key === null ? collect() : Customer::query()->where('status', 'ACTIVE')->whereIn('id', DB::table('mpesa_transactions as t')
            ->join('payments as p', fn ($join) => $join->whereRaw('UPPER(TRIM(p.transaction_reference)) IN (t.trans_id, t.statement_code)'))
            ->where('t.payer_key', $key)->where('p.method', 'MPESA')->whereNull('p.reversed_at')->select('p.customer_id'))->limit($limit)->get();
        $byPhone = ($id = $this->customerByPhone($payer)) !== null ? Customer::query()->whereKey($id)->get() : collect();
        $words = trim((string) preg_replace('/[^A-Za-z ]+/', ' ', $payer));
        $byName = $words === '' ? collect() : Customer::query()->where('status', 'ACTIVE')
            ->whereRaw('word_similarity(LOWER(name), LOWER(?)) >= 0.5', [$words])
            ->orderByRaw('word_similarity(LOWER(name), LOWER(?)) DESC', [$words])->limit($limit)->get();

        return $byNumber->concat($byHistory)->concat($byPhone)->concat($byName)->unique('id')->take($limit)->values();
    }

    /** The one active customer every live M-Pesa payment from this payer (phone and name) was recorded for, if any. */
    private function customerByPayerHistory(string $payerKey): ?int
    {
        $ids = DB::table('mpesa_transactions as t')
            ->join('payments as p', fn ($join) => $join->whereRaw('UPPER(TRIM(p.transaction_reference)) IN (t.trans_id, t.statement_code)'))
            ->where('t.payer_key', $payerKey)->where('p.method', 'MPESA')->whereNull('p.reversed_at')
            ->distinct()->limit(2)->pluck('p.customer_id');
        if ($ids->count() !== 1) {
            return null;
        }

        return Customer::query()->whereKey($ids->first())->where('status', 'ACTIVE')->exists() ? (int) $ids->first() : null;
    }

    /** The one active customer whose phone number appears in full in the payer details, if any. */
    private function customerByPhone(?string $payer): ?int
    {
        if ($payer === null || preg_match('/(?<!\d)(?:254|0)([17]\d{8})(?!\d)/', (string) preg_replace('/[\s-]+/', '', $payer), $match) !== 1) {
            return null; // masked numbers such as 2547****678 identify nobody
        }
        $ids = DB::table('customers')->where('status', 'ACTIVE')
            ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g'), 9) = ?", [$match[1]])->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /**
     * The retry key for recording a receipt. A receipt whose payment was reversed (wrong customer,
     * duplicate) can be recorded again, so each later attempt gets a fresh key.
     */
    private function operationKey(string $base): string
    {
        $reversed = Payment::query()->whereNotNull('reversed_at')
            ->where(fn ($query) => $query->where('operation_key', $base)->orWhere('operation_key', 'like', $base.':again-%'))->count();

        return $reversed === 0 ? $base : $base.':again-'.$reversed;
    }

    /** The automatic account, created on first use; null when an administrator has deactivated it. */
    /**
     * Whether matched paybill payments are recorded with nobody checking them. Only when callbacks are limited
     * to Safaricom's addresses (MPESA_ALLOWED_IPS): otherwise anyone who saw the callback URL could post a
     * payment that clears a debt and reconnects the water. Without the list they wait for an administrator.
     */
    public static function autoRecording(): bool
    {
        return (bool) config('mpesa.c2b.auto_record') && config('mpesa.c2b.allowed_ips', []) !== [];
    }

    public function systemUser(): ?User
    {
        $user = Staff::automatic();

        return $user->active ? $user : null;
    }

    /** Remember which Paybill a receipt seen before was paid to. */
    private function paidTo(MpesaTransaction $transaction, ?string $paybill): void
    {
        if ($paybill !== null && $transaction->paybill !== $paybill) {
            $transaction->update(['paybill' => $paybill]);
        }
    }

    /** @param  array<string, mixed>|null  $raw */
    private function file(string $source, string $receipt, string $amount, CarbonImmutable $paidAt, ?string $account, ?string $payer, ?array $raw, ?int $importId = null, ?int $row = null, ?string $paybill = null, ?string $bankReference = null): MpesaTransaction
    {
        // A payment that was reversed no longer holds the receipt (as in PaymentService): its money must be
        // matched again, not hidden as "already recorded". Repeats of the same receipt are caught earlier, by trans_id.
        $recorded = Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$receipt])->value('id');
        // "Already recorded" only when what was recorded is what the statement shows: a code typed with the
        // wrong amount (1,500 for 150), or entered for two customers as a "split", used to pass unnoticed.
        $recordedTotal = $recorded === null ? '0.00' : self::liveTotal($receipt);
        $mismatch = $recorded !== null && Decimal::compare($recordedTotal, $amount) !== 0;
        // The account typed on the receipt, also when the code is already recorded: one typed in by hand for
        // another customer was closed as "already recorded" and the payer stayed in debt.
        $accountCustomer = $this->matcher->customerId($account);
        $holders = $recorded === null ? [] : Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$receipt])->pluck('customer_id')->unique()->all();
        $wrongHolder = $recorded !== null && $accountCustomer !== null && ! in_array($accountCustomer, $holders, true);
        // The same code already recorded as a bank or cash payment (KCB paybill money typed as Bank): recording
        // it again as M-Pesa doubled the money.
        $otherMethod = $recorded === null ? Payment::query()->with('customer:id,customer_number')->whereNull('reversed_at')->where('method', '!=', 'MPESA')
            // (Or under the bank's reference for it, for the same amount: a batch of lines can share one.)
            ->where(fn ($q) => $q->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$receipt])
                ->when($bankReference !== null, fn ($q) => $q->orWhere(fn ($q) => $q->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$bankReference])->where('amount', $amount))))->first() : null;
        // A closed (inactive) account is not matched: its money would sit where no list shows it (a new tenant
        // paying with the old customer number); the row waits for review instead.
        $inactiveAccount = $accountCustomer !== null && Customer::query()->whereKey($accountCustomer)->value('status') !== 'ACTIVE';
        $customerId = $recorded === null && ! $inactiveAccount ? $accountCustomer : null;
        // One payment for several accounts ("10184 10723"): split by hand. Matched by the payer's phone instead,
        // all of it went to the first customer.
        $several = $recorded === null && $accountCustomer === null ? $this->matcher->customersIn($account) : [];
        $byPhone = false;
        // (Not for a closed account's number: guessed by phone, it was recorded while the note asked for a choice.)
        if ($recorded === null && $customerId === null && ! $inactiveAccount && count($several) < 2 && ($phoneMatch = $this->customerByPhone($payer)) !== null) {
            [$customerId, $byPhone] = [$phoneMatch, true];
        }
        // A payer seen before (same phone and name) whose every live M-Pesa payment went to one customer: paid to
        // the shared account again, it is theirs. Two customers ever (a landlord paying for tenants) and it is not.
        $payerKey = AccountMatcher::payerKey($payer);
        $byHistory = false;
        if ($recorded === null && $customerId === null && ! $inactiveAccount && count($several) < 2 && $payerKey !== null && ($known = $this->customerByPayerHistory($payerKey)) !== null) {
            [$customerId, $byHistory] = [$known, true];
        }

        return MpesaTransaction::query()->create([
            'source' => $source, 'import_id' => $importId, 'source_row' => $row, 'trans_id' => $receipt, 'bank_reference' => $bankReference, 'paybill' => $paybill,
            'amount' => $amount, 'paid_at' => $paidAt->utc(), 'account_reference' => $account, 'payer' => $payer, 'payer_key' => $payerKey, 'raw' => $raw,
            'status' => match (true) {
                $mismatch, $wrongHolder, $otherMethod !== null => MpesaTransaction::NEEDS_REVIEW,
                $recorded !== null => MpesaTransaction::ALREADY_RECORDED,
                $customerId !== null => MpesaTransaction::MATCHED,
                default => MpesaTransaction::NEEDS_REVIEW,
            },
            'customer_id' => $otherMethod !== null ? null : $customerId,
            'payment_id' => null,
            'note' => match (true) {
                $otherMethod !== null => ($otherMethod->transaction_reference !== null && strtoupper(trim($otherMethod->transaction_reference)) === $receipt ? 'This code' : 'Its bank reference '.$bankReference).' is already recorded as a '.strtolower((string) $otherMethod->method).' payment ('.$otherMethod->payment_number.' for '.$otherMethod->customer?->customer_number
                    .'). If that was this M-Pesa money, it is recorded: mark this as not a customer payment. If not, assign it.',
                $recorded === null && $inactiveAccount => 'The account number "'.$account.'" belongs to an inactive (closed) customer. Choose who this payment is for.',
                $wrongHolder => 'Recorded by hand for '.implode(', ', Customer::query()->whereIn('id', $holders)->pluck('customer_number')->all())
                    .', but the account number "'.$account.'" is another customer\'s. Check who paid: move the payment if it is wrong, or keep it as recorded.',
                $mismatch => 'This receipt is recorded in the app as KES '.Decimal::format($recordedTotal).', but the statement says KES '.Decimal::format($amount).'. Check which is right and correct the payment.',
                $recorded !== null => 'This receipt was already recorded as a payment.',
                count($several) >= 2 => 'The account typed names '.count($several).' customers ('.implode(', ', Customer::query()->whereIn('id', $several)->orderBy('customer_number')->pluck('customer_number')->all())
                    .'): split the payment between them.',
                $byPhone => 'Matched by the payer\'s phone number.',
                $byHistory => 'Matched by the payer: every earlier payment from this phone and name was for '.Customer::query()->whereKey($customerId)->value('customer_number').'.',
                $customerId === null => filled($account) && AccountMatcher::key($account) !== AccountMatcher::key((string) config('billing.business.mpesa_account', ''))
                    ? 'No customer has the account number "'.$account.'".'.($this->matcher->nearMisses($account, 1) !== [] ? ' It is not a valid customer number, so a digit was probably mistyped.' : '')
                    : 'Paid to the shared account, so the customer must be chosen.',
                default => null,
            },
        ]);
    }

    /**
     * How many M-Pesa payments were ever recorded under a receipt, reversed ones included: it only grows, so a
     * key built on it is never used twice (the live total can come back to an earlier figure after a reversal).
     */
    private static function paymentsEver(string $code): int
    {
        return Payment::query()->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($code))])->count();
    }

    /** What is recorded in the app (live payments) under an M-Pesa code, or under the other name KCB gave that payment. */
    public static function liveTotal(string $receipt): string
    {
        return Decimal::normalize((string) Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')
            ->whereIn(DB::raw('UPPER(TRIM(transaction_reference))'), SamePayment::names($receipt))->sum('amount'));
    }

    /**
     * After a payment with this code is reversed: a statement row that was set aside as "already recorded"
     * goes back for review when the app no longer holds its full amount. It used to stay "already recorded",
     * and the money disappeared from every list.
     */
    public static function recheckRecorded(string $receipt, string $why): void
    {
        $live = self::liveTotal($receipt);
        $names = SamePayment::names($receipt);
        // Nothing of it recorded any more, and it was money M-Pesa took back, or set aside as not a customer's
        // (part of it confirmed by hand, then reversed): set aside again, not left to assign as customer money.
        if (Decimal::compare($live, '0') === 0) {
            MpesaTransaction::query()->whereIn(DB::raw('UPPER(TRIM(trans_id))'), $names)
                ->whereIn('status', [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::RECORDED])
                ->where(fn ($q) => $q->whereNotNull('mpesa_reversed_at')->orWhere('note', 'like', 'Set aside, then%'))
                ->update(['status' => MpesaTransaction::IGNORED, 'payment_id' => null, 'customer_id' => null, 'updated_at' => now(),
                    'note' => DB::raw("CASE WHEN mpesa_reversed_at IS NOT NULL THEN 'M-Pesa reversed this receipt and its payment was reversed: no money was received.' ELSE 'Set aside again: the part confirmed as a customer payment was reversed.' END")]);
        }
        MpesaTransaction::query()->whereIn(DB::raw('UPPER(TRIM(trans_id))'), $names)->where('status', MpesaTransaction::ALREADY_RECORDED)->get()
            ->each(function (MpesaTransaction $row) use ($live, $why) {
                // M-Pesa itself took this money back: reversing its payment was the fix, nothing is left to place.
                if ($row->mpesa_reversed_at !== null && Decimal::compare($live, '0') === 0) {
                    $row->update(['status' => MpesaTransaction::IGNORED, 'note' => 'M-Pesa reversed this receipt and its payment was reversed ('.$why.'): no money was received.']);

                    return;
                }
                if (Decimal::compare($live, (string) $row->amount) !== 0) {
                    $row->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'customer_id' => null, 'resolved_by' => null, 'resolved_at' => null,
                        'note' => 'The payment recorded for this receipt was reversed ('.$why.'). Now KES '.Decimal::format($live).' of KES '.Decimal::format((string) $row->amount).' is recorded: assign the rest, or ignore it if it was a duplicate.']);
                }
            });
    }

    /**
     * Record one transaction through PaymentService (same rules, audit and receipt text as Record payment).
     * The M-Pesa receipt is both the payment reference and its retry key, so it can never be paid twice.
     */
    private function record(MpesaTransaction $transaction, Customer $customer, User $actor, ?object $target = null, ?string $reason = null, bool $strict = false): MpesaTransaction
    {
        // The receipt, then its row, locked before anything else (the same order as every payment): an Ignore
        // at the same moment either waits and is refused, or wins and this is refused, never both "succeed".
        return DB::transaction(function () use ($transaction, $customer, $actor, $target, $reason, $strict): MpesaTransaction {
            $this->payments->lockReference($transaction->trans_id);
            $row = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (! in_array($row->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true)) {
                if ($strict) {
                    throw ValidationException::withMessages(['assign' => 'This payment has already been dealt with.']);
                }

                return $row;
            }
            // Already recorded in full by hand (the customer showed the SMS before the notification was dealt
            // with): the row leaves the queue instead of being stuck there for good.
            // Part of it typed in by hand meanwhile: recorded automatically, the rest went quietly to the matched
            // customer, whoever held the part (and a hand entry of 300 for a receipt of 500 is likely a typo).
            $live = self::liveTotal($row->trans_id);
            // (Also a receipt in review that was never recorded from this page: only hand entries hold its money.)
            if (($row->status === MpesaTransaction::MATCHED || ($strict && $row->payment_id === null)) && Decimal::compare($live, '0') > 0 && Decimal::compare($live, (string) $row->amount) < 0) {
                $holders = Payment::query()->with('customer:id,customer_number')->where('method', 'MPESA')->whereNull('reversed_at')
                    ->whereIn(DB::raw('UPPER(TRIM(transaction_reference))'), SamePayment::names($row->trans_id))->where('customer_id', '!=', $strict ? $customer->id : ($row->customer_id ?? $customer->id))->get();
                if ($strict && $holders->isNotEmpty()) {
                    throw ValidationException::withMessages(['assign' => 'KES '.Decimal::format($live).' of this receipt is already recorded by hand for '.$holders->map(fn (Payment $p) => $p->customer->customer_number)->unique()->implode(', ')
                        .'. Check who paid before recording the rest: Split it, or move that payment first.']);
                }
                if (! $strict && $row->status === MpesaTransaction::MATCHED) {
                    $row->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => 'This receipt is recorded in the app as KES '.Decimal::format($live).', but M-Pesa says KES '.Decimal::format((string) $row->amount)
                        .'. Check which is right: assign the rest, or correct the payment.']);

                    return $row;
                }
            }
            if ($row->status === MpesaTransaction::MATCHED && Decimal::compare($live, (string) $row->amount) === 0) {
                // Recorded for someone else than the customer who sent it: to be checked, not closed quietly.
                $holders = Payment::query()->with('customer:id,customer_number')->where('method', 'MPESA')->whereNull('reversed_at')
                    ->whereIn(DB::raw('UPPER(TRIM(transaction_reference))'), SamePayment::names($row->trans_id))->where('customer_id', '!=', $strict ? $customer->id : ($row->customer_id ?? $customer->id))->get();
                if ($holders->isNotEmpty()) {
                    $row->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => 'Already recorded by hand for '.$holders->map(fn (Payment $p) => $p->customer->customer_number)->unique()->implode(', ')
                        .', not the customer it was sent for. Check who paid: move the payment from that customer\'s Payments tab if it is wrong, or keep it as recorded.']);
                    if ($strict) {
                        throw ValidationException::withMessages(['assign' => 'Already recorded by hand for '.$holders->map(fn (Payment $p) => $p->customer->customer_number)->unique()->implode(', ')
                            .', not '.$customer->customer_number.'. Move that payment from its customer\'s Payments tab if it is wrong, or keep this receipt as recorded.']);
                    }

                    return $row;
                }
                $row->update(['status' => MpesaTransaction::ALREADY_RECORDED, 'note' => 'Already recorded under this code by hand.', 'resolved_by' => $actor->id, 'resolved_at' => now()]);

                return $row;
            }

            return $this->recordLocked($row, $customer, $actor, $target, $reason, $strict);
        });
    }

    private function recordLocked(MpesaTransaction $transaction, Customer $customer, User $actor, ?object $target, ?string $reason, bool $strict): MpesaTransaction
    {
        // Part of a receipt may still be recorded (the rest of it was reversed): only what is left is recorded now.
        $live = self::liveTotal($transaction->trans_id);
        $amount = Decimal::subtract((string) $transaction->amount, $live);
        try {
            if (Decimal::compare($amount, '0') <= 0) {
                throw ValidationException::withMessages(['assign' => 'The whole of this receipt is already recorded as payments.']);
            }
            $payment = $this->payments->recordAndAllocate(
                $customer,
                $target instanceof Bill ? $target : null,
                $amount,
                'MPESA',
                $transaction->paid_at,
                $actor,
                $transaction->trans_id,
                notes: trim('M-Pesa '.match ($transaction->source) {
                    'C2B' => 'payment notification', 'KCB' => 'payment reported by KCB', 'STK' => 'prompt sent from the app', default => 'statement'
                }.($transaction->payer ? ' · '.$transaction->payer : '').($transaction->account_reference ? ' · account '.$transaction->account_reference : '')),
                // The rest is keyed by how many payments the receipt ever had (a count that only grows): keyed by the
                // live total, a rest after a reversal reused an earlier key and replayed that payment.
                operationKey: $this->operationKey('mpesa:'.$transaction->trans_id.(($ever = self::paymentsEver($transaction->trans_id)) > 0 ? ':rest-after-'.$ever : '')),
                // (Or assigned on purpose from the M-Pesa page after its note said a bank or cash entry uses the code.)
                // (Or assigned on purpose from the M-Pesa page while a bank or cash entry uses the code: the page said so.)
                allowRepeatedReference: Decimal::compare($live, '0') > 0 || ($strict && $transaction->status === MpesaTransaction::NEEDS_REVIEW && Payment::query()->whereNull('reversed_at')->where('method', '!=', 'MPESA')
                    ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($transaction->trans_id))])->exists()),
                receiptRemainder: Decimal::compare($live, '0') > 0,
                reconnectionRequest: $target instanceof ReconnectionRequest ? $target : null,
                allocationReason: $target !== null ? trim((string) $reason) : null,
                accountAdjustment: $target instanceof AccountAdjustment ? $target : null,
                serviceFee: $target instanceof ServiceFee ? $target : null,
            );
        } catch (ValidationException $exception) {
            if ($strict) {
                throw $exception;
            }
            $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => 'Could not be recorded automatically: '.collect($exception->errors())->flatten()->first()]);

            return $transaction;
        }
        // Recorded only when the whole receipt now is: anything else stays in review, never "recorded" silently.
        $whole = Decimal::compare(self::liveTotal($transaction->trans_id), (string) $transaction->amount) === 0;
        $transaction->update([
            'status' => $whole ? MpesaTransaction::RECORDED : MpesaTransaction::NEEDS_REVIEW, 'payment_id' => $payment->id, 'customer_id' => $customer->id,
            'note' => $whole ? ($target !== null ? 'Sent to a chosen charge: '.trim((string) $reason) : null)
                : 'KES '.Decimal::format(self::liveTotal($transaction->trans_id)).' of KES '.Decimal::format((string) $transaction->amount).' is recorded: assign the rest.',
            'resolved_by' => $actor->id, 'resolved_at' => now(),
        ]);

        return $transaction;
    }
}
