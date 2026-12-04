<?php

namespace App\Services;

use App\Bank\BankReconciliation;
use App\Bank\BankStatementReader;
use App\Bank\StatementFormats;
use App\Models\ApprovalRequest;
use App\Models\BankAccount;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bank statements: the accounts, importing a statement (each line kept once), and what staff decide about a line:
 * confirm it is a recorded cash deposit or bank payment, or record it as a customer's payment (through
 * PaymentService, as any payment; at or above the approval threshold through the other administrator's approval,
 * see ApprovalService). Administrators only.
 *
 * @phpstan-import-type Statement from BankStatementReader
 */
class BankStatementService
{
    /** The fewest characters of the reason given for recording a line that may already be recorded. */
    public const MIN_DIFFERENT_REASON = 10;

    public function __construct(private readonly BankStatementReader $reader) {}

    public function addAccount(string $name, ?string $bank, ?string $accountNumber, User $actor): BankAccount
    {
        Staff::admin($actor);
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['accountName' => 'Name the account, e.g. "Equity current account".']);
        }
        if ($bank !== null && $bank !== '' && ! array_key_exists($bank, StatementFormats::BANKS)) {
            throw ValidationException::withMessages(['accountBank' => 'Choose the bank.']);
        }
        if (BankAccount::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['accountName' => 'There is already an account named '.$name.'.']);
        }
        $account = BankAccount::create(['name' => $name, 'bank' => $bank ?: null, 'account_number' => filled($accountNumber) ? mb_substr(trim((string) $accountNumber), 0, 40) : null]);
        ActivityLog::record('bank account added', $account, [], 'Bank account added: '.$name);

        return $account;
    }

    /**
     * The columns of a statement layout the app does not know, chosen once for the account.
     *
     * @param  array<string, string|null>  $mapping  role => column name
     */
    public function saveMapping(BankAccount $account, array $mapping, User $actor): void
    {
        Staff::admin($actor);
        $mapping = array_map(fn ($label): ?string => trim((string) $label) !== '' ? mb_substr(trim((string) $label), 0, 100) : null, array_intersect_key($mapping, array_flip(StatementFormats::ROLES)));
        if (! StatementFormats::complete($mapping)) {
            throw ValidationException::withMessages(['mapping' => 'Choose the date, description and balance columns, and either the amount column or both the money in and money out columns.']);
        }
        if (filled($mapping['amount'] ?? null) && (filled($mapping['debit'] ?? null) || filled($mapping['credit'] ?? null))) {
            throw ValidationException::withMessages(['mapping' => 'Choose either one amount column or the money in and money out columns, not both.']);
        }
        $chosen = array_filter($mapping);
        if (count(array_unique(array_map(StatementFormats::key(...), $chosen))) !== count($chosen)) {
            throw ValidationException::withMessages(['mapping' => 'Each column can be chosen once.']);
        }
        $account->update(['column_mapping' => $mapping]);
        ActivityLog::record('bank columns chosen', $account, [], 'Statement columns chosen for '.$account->name);
    }

    /**
     * Imports a statement. Its lines already kept (the same statement again, or one that overlaps an earlier one)
     * are not added twice: a line is the same line when its date, amount, reference and running balance are.
     */
    public function import(BankAccount $account, UploadedFile $file, User $actor): BankStatementImport
    {
        Staff::admin($actor);
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'], true) || $file->getSize() > (int) config('bank.statement.max_file_kb', 5120) * 1024) {
            throw ValidationException::withMessages(['statement' => 'Upload the statement as a CSV file of at most 5 MB (in Excel: File → Save As → CSV).']);
        }
        // The very same file again is refused outright (an overlapping or re-exported statement still imports, its
        // lines already kept being skipped by the line identity index). The hash also ties an import to its file.
        $sha256 = hash_file('sha256', (string) $file->getRealPath());
        if ($sha256 === false) {
            throw ValidationException::withMessages(['statement' => 'The file could not be read. Choose it again.']);
        }
        $this->refuseSameFile($sha256);
        $statement = $this->reader->read((string) $file->getRealPath(), $account->column_mapping, (int) config('bank.statement.max_rows', 20000));

        try {
            return $this->store($account, $file, $actor, $statement, $sha256);
        } catch (UniqueConstraintViolationException) {
            // The same file imported at the same moment by someone else.
            $this->refuseSameFile($sha256);
            throw ValidationException::withMessages(['statement' => 'This file was just imported. Reload the page to see it.']);
        }
    }

    private function refuseSameFile(string $sha256): void
    {
        $same = BankStatementImport::query()->with('account:id,name')->where('sha256', $sha256)->first();
        if ($same !== null) {
            throw ValidationException::withMessages(['statement' => 'This exact file was already imported on '.$same->created_at->timezone(BusinessDate::timezone())->format('j M Y')
                .' into '.$same->account?->name.' ('.$same->file_name.'), so nothing was imported again. A statement exported again or covering more days can still be imported: lines already there are not added twice.']);
        }
    }

    /**
     * @param  Statement  $statement
     */
    private function store(BankAccount $account, UploadedFile $file, User $actor, array $statement, string $sha256): BankStatementImport
    {
        return DB::transaction(function () use ($account, $file, $actor, $statement, $sha256) {
            // One import of an account at a time: two at once could both find a line new.
            $account = BankAccount::query()->lockForUpdate()->findOrFail($account->id);
            $import = BankStatementImport::create([
                'bank_account_id' => $account->id, 'file_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'format' => $statement['format'],
                'first_date' => $statement['from'], 'last_date' => $statement['to'],
                'opening_balance' => $statement['opening'], 'closing_balance' => $statement['closing'],
                'lines_read' => count($statement['lines']), 'lines_new' => 0, 'uploaded_by' => $actor->id, 'sha256' => $sha256,
            ]);
            $new = 0;
            foreach (array_chunk($statement['lines'], 500, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $position => $line) {
                    $rows[] = [
                        'bank_account_id' => $account->id, 'import_id' => $import->id, 'position' => $position, 'source_row' => $line['row'],
                        'posted_on' => $line['posted_on'], 'value_date' => $line['value_date'], 'description' => $line['description'],
                        'reference' => $line['reference'], 'reference_key' => self::referenceKey($line['reference']),
                        'amount' => $line['amount'], 'balance' => $line['balance'], 'kind' => StatementFormats::kind($line['amount'], $line['description']),
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                $new += DB::table('bank_statement_lines')->insertOrIgnore($rows);
            }
            $import->update(['lines_new' => $new]);
            ActivityLog::record('bank statement imported', $account, [], 'Bank statement imported for '.$account->name.': '.$statement['from'].' to '.$statement['to']
                .', '.count($statement['lines']).' lines ('.$new.' new), file SHA-256 '.$sha256);

            return $import;
        });
    }

    /** Confirms a statement line is a recorded cash deposit ('deposit') or bank payment ('payment'). */
    public function confirm(int $lineId, string $type, int $recordId, User $actor): void
    {
        DB::transaction(function () use ($lineId, $type, $recordId, $actor) {
            $actor = Staff::admin($actor);
            $line = $this->freeCredit($lineId);
            if ($type === 'deposit') {
                $record = DB::table('cash_deposits')->where('id', $recordId)->lockForUpdate()->first()
                    ?? throw ValidationException::withMessages(['match' => 'That deposit no longer exists.']);
                $taken = BankStatementLine::query()->where('cash_deposit_id', $recordId)->exists();
                $label = 'Deposit '.$record->bank_reference;
            } elseif ($type === 'payment') {
                $record = Payment::query()->whereKey($recordId)->lockForUpdate()->first();
                if ($record === null || $record->reversed_at !== null || $record->method !== 'BANK') {
                    throw ValidationException::withMessages(['match' => 'That bank payment is no longer recorded.']);
                }
                $taken = BankStatementLine::query()->where('payment_id', $recordId)->exists();
                $label = 'Payment '.$record->payment_number;
            } else {
                throw ValidationException::withMessages(['match' => 'Choose a deposit or a payment.']);
            }
            if ($taken) {
                throw ValidationException::withMessages(['match' => $label.' is already matched to another statement line.']);
            }
            // A match is the same money: a different amount is a short or split deposit, to look into, not to match.
            if (Decimal::compare((string) $record->amount, (string) $line->amount) !== 0) {
                throw ValidationException::withMessages(['match' => $label.' is KES '.Decimal::format((string) $record->amount).' and the line KES '.Decimal::format((string) $line->amount).': only the same amount can be matched.']);
            }
            // And money of about the same days: any same-amount record from months away is not this line's. The wider
            // near-miss window, not match_days, so cash banked late (a long weekend, a holiday) can still be confirmed.
            $recordDay = $type === 'deposit' ? substr((string) $record->deposited_on, 0, 10) : $record->paid_at->timezone(BusinessDate::timezone())->toDateString();
            $days = max((int) config('bank.match_days', 3), (int) config('bank.near_miss_days', 10));
            $apart = (int) abs(CarbonImmutable::parse($recordDay)->diffInDays(CarbonImmutable::parse($line->posted_on->toDateString())));
            if ($apart > $days) {
                throw ValidationException::withMessages(['match' => $label.' is dated '.CarbonImmutable::parse($recordDay)->format('j M Y').', '.$apart.' days from the line of '.$line->posted_on->format('j M Y')
                    .': only a record within '.$days.' days of the line can be confirmed as its match.']);
            }
            $line->update([$type === 'deposit' ? 'cash_deposit_id' : 'payment_id' => $recordId, 'confirmed_by' => $actor->id, 'confirmed_at' => now()]);
            ActivityLog::record('bank line matched', $line, [], $label.' matched to the bank line of '.$line->posted_on->format('j M Y').' (KES '.Decimal::format((string) $line->amount).') by '.$actor->name);
        });
    }

    /** Takes back a confirmed match (confirmed by mistake). A payment recorded from the line stays recorded. */
    public function unconfirm(int $lineId, User $actor): void
    {
        DB::transaction(function () use ($lineId, $actor) {
            $actor = Staff::admin($actor);
            $line = BankStatementLine::query()->lockForUpdate()->find($lineId)
                ?? throw ValidationException::withMessages(['match' => 'That statement line no longer exists.']);
            if ($line->cash_deposit_id === null && $line->payment_id === null) {
                return;
            }
            $line->update(['cash_deposit_id' => null, 'payment_id' => null, 'confirmed_by' => null, 'confirmed_at' => null]);
            ActivityLog::record('bank line unmatched', $line, [], 'Match taken back for the bank line of '.$line->posted_on->format('j M Y').' (KES '.Decimal::format((string) $line->amount).') by '.$actor->name);
        });
    }

    /** The customer a typed customer number names, for recording a line as their payment. */
    public function customer(string $number): Customer
    {
        $number = trim($number);
        $customer = $number === '' ? null : Customer::query()->whereRaw('UPPER(customer_number) = ?', [mb_strtoupper($number)])->first()
            ?? Customer::query()->whereRaw('UPPER(previous_customer_number) = ?', [mb_strtoupper($number)])->first();

        return $customer ?? throw ValidationException::withMessages(['customerNumber' => 'No customer has the number '.($number === '' ? '(none)' : $number).'.']);
    }

    /**
     * Records money in on the statement that nobody recorded (a customer who paid straight into the bank) as that
     * customer's bank payment, through PaymentService like any other payment, and links it to the line.
     *
     * At or above the approval threshold, with another active administrator, it is not recorded yet: it becomes a
     * request the other administrator carries out by approving it (ApprovalService), and the line stays held for
     * that request until it is approved, refused or withdrawn.
     *
     * Refused when recorded money of the same amount may already be this line (see sameMoney()), unless staff say
     * why this is a different payment ($differentPayment, kept on the payment's note and the activity log).
     */
    public function recordPayment(int $lineId, Customer $customer, string $reference, User $actor, ?string $differentPayment = null): Payment|ApprovalRequest
    {
        $reference = trim($reference);
        if ($reference === '') {
            throw ValidationException::withMessages(['paymentReference' => 'Enter the bank reference for the payment.']);
        }
        $differentPayment = self::differentPaymentReason($differentPayment);

        return DB::transaction(function () use ($lineId, $customer, $reference, $actor, $differentPayment) {
            $actor = Staff::admin($actor);
            $line = $this->freeCredit($lineId);
            $this->assertRecordable($line, $differentPayment);
            $approvals = app(ApprovalService::class);
            if ($approvals->needed((string) $line->amount, $actor)) {
                return $approvals->request('BANK_PAYMENT', $customer, (string) $line->amount,
                    'Paid into the bank on '.$line->posted_on->format('j M Y').': '.mb_substr($line->description, 0, 150).($differentPayment !== null ? '. Recorded anyway as a different payment: '.$differentPayment : ''),
                    $actor, ['reference' => mb_substr($reference, 0, 100), 'different_payment' => $differentPayment], null, $line);
            }

            return $this->recordFromLine($line, $customer, $reference, $actor, $differentPayment);
        });
    }

    /**
     * The checks recordPayment() makes, without recording anything: for the page to show a problem before it asks
     * to confirm.
     */
    public function reviewRecording(int $lineId, ?string $differentPayment = null): void
    {
        $differentPayment = self::differentPaymentReason($differentPayment);
        DB::transaction(fn () => $this->assertRecordable($this->freeCredit($lineId), $differentPayment));
    }

    /**
     * An approved BANK_PAYMENT request carried out (ApprovalService, inside its transaction): the line is locked and
     * checked again as it is now, since it may have been matched or recorded while the request waited.
     */
    public function recordApproved(ApprovalRequest $request, User $approver): Payment
    {
        $line = $this->freeCredit((int) $request->bank_statement_line_id, $request->id);
        $differentPayment = $request->payload['different_payment'] ?? null;
        $differentPayment = is_string($differentPayment) && $differentPayment !== '' ? $differentPayment : null;
        $this->assertRecordable($line, $differentPayment);

        return $this->recordFromLine($line, Customer::query()->findOrFail($request->customer_id), (string) ($request->payload['reference'] ?? ''), $approver, $differentPayment, $request);
    }

    /**
     * Recorded money that may be this very line, for staff to look at before recording it as a new payment: the
     * deposit or bank payment the matching pairs with it (same amount and days, or its reference), or a deposit or
     * bank payment of the same amount within the near-miss days that no statement line accounts for.
     *
     * @return array<string, mixed>|null the record, as BankReconciliation lists it, and 'paired' => whether it is
     *                                   paired with this line
     */
    public function sameMoney(BankStatementLine $line): ?array
    {
        $near = (int) config('bank.near_miss_days', 10);
        $day = CarbonImmutable::parse($line->posted_on->toDateString());
        $report = app(BankReconciliation::class)->period($day->subDays($near)->toDateString(), $day->addDays($near)->toDateString());
        foreach ([...$report['matched'], ...$report['suggested']] as $pair) {
            if ($pair['line']['id'] === $line->id) {
                return $pair['item'] + ['paired' => true];
            }
        }
        foreach ([...$report['not_on_statement'], ...$report['not_covered']] as $item) {
            if (Decimal::compare($item['amount'], (string) $line->amount) === 0 && abs(CarbonImmutable::parse($item['date'])->diffInDays($day)) <= $near) {
                return $item + ['paired' => false];
            }
        }

        return null;
    }

    /**
     * What staff are told when sameMoney() finds a record (plain words, for the page and the refusal).
     *
     * @param  array<string, mixed>  $item  as sameMoney() gives it
     */
    public static function sameMoneyNote(array $item): string
    {
        return 'Check first: '.$item['label'].($item['customer'] !== null ? ' ('.$item['customer'].')' : '').' of KES '.Decimal::format($item['amount'])
            .' on '.CarbonImmutable::parse($item['date'])->format('j M Y').' may be this same money: '
            .($item['paired'] ? 'it is listed as this line\'s match.' : 'no statement line accounts for it yet.')
            .' If it is, confirm that match instead. If this line is a different payment, tick "Record anyway: this is a different payment" and say why.';
    }

    private static function differentPaymentReason(?string $reason): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }
        if (mb_strlen($reason) < self::MIN_DIFFERENT_REASON) {
            throw ValidationException::withMessages(['differentReason' => 'Say why this is a different payment (at least '.self::MIN_DIFFERENT_REASON.' characters).']);
        }

        return mb_substr($reason, 0, 300);
    }

    /** A line that can be recorded as a payment now: its month open, and no recorded money that may be it (unless staff said why not). */
    private function assertRecordable(BankStatementLine $line, ?string $differentPayment): void
    {
        $day = CarbonImmutable::parse($line->posted_on->toDateString(), BusinessDate::timezone());
        // Not into a month already with the accountant (its figures would change after they went to them).
        if (app(BillingPeriodService::class)->isClosed($day)) {
            throw ValidationException::withMessages(['paymentReference' => $day->format('F Y').' is closed: reopen the month to record this payment.']);
        }
        // The same money recorded twice (once as a deposit or payment, once from the line) inflates what was paid.
        if ($differentPayment === null && ($same = $this->sameMoney($line)) !== null) {
            throw ValidationException::withMessages(['sameMoney' => self::sameMoneyNote($same)]);
        }
    }

    private function recordFromLine(BankStatementLine $line, Customer $customer, string $reference, User $actor, ?string $differentPayment, ?ApprovalRequest $request = null): Payment
    {
        $day = CarbonImmutable::parse($line->posted_on->toDateString(), BusinessDate::timezone());
        // The bank's day, at noon (or now, if that is still to come today). No operation key when recorded at once:
        // the line's lock and link already make a repeated click find the line matched, and a key would replay a
        // payment since reversed. On approval the request's key marks it as carried out for the one who asked.
        $paidAt = $day->setTime(12, 0);
        $paidAt = $paidAt->greaterThan(BusinessDate::now()) ? BusinessDate::now() : $paidAt;
        $note = 'From the bank statement of '.$line->account->name.', '.$day->format('j M Y').': '.mb_substr($line->description, 0, 150)
            .($differentPayment !== null ? '. Recorded anyway as a different payment: '.$differentPayment : '');
        $payment = app(PaymentService::class)->recordAndAllocate($customer, null, (string) $line->amount, 'BANK', $paidAt, $actor, $reference, $note,
            $request !== null ? 'approval-'.$request->id : null);
        $line->update(['payment_id' => $payment->id, 'confirmed_by' => $actor->id, 'confirmed_at' => now()]);
        if ($differentPayment !== null) {
            ActivityLog::record('bank line recorded anyway', $line, [], 'Bank line of '.$line->posted_on->format('j M Y').' (KES '.Decimal::format((string) $line->amount).') recorded as payment '
                .$payment->payment_number.' although recorded money of the same amount may be it. Reason given: '.$differentPayment);
        }

        return $payment;
    }

    /**
     * A line of money in not yet matched, nor waiting for approval to be recorded, locked for the rest of the
     * transaction. $forRequest: the approval request being carried out, which holds the line itself.
     */
    private function freeCredit(int $lineId, ?int $forRequest = null): BankStatementLine
    {
        $line = BankStatementLine::query()->lockForUpdate()->find($lineId)
            ?? throw ValidationException::withMessages(['match' => 'That statement line no longer exists.']);
        if (Decimal::compare((string) $line->amount, '0') <= 0 || $line->kind !== 'CREDIT') {
            throw ValidationException::withMessages(['match' => 'Only money paid in can be matched to a deposit or payment.']);
        }
        // (A payment matched and later reversed no longer stands for the line: it can be matched again.)
        if ($line->payment_id !== null && Payment::query()->whereKey($line->payment_id)->whereNotNull('reversed_at')->exists()) {
            $line->payment_id = null;
        }
        if ($line->cash_deposit_id !== null || $line->payment_id !== null) {
            throw ValidationException::withMessages(['match' => 'That statement line is already matched.']);
        }
        $waiting = self::waitingRequest($line->id, $forRequest);
        if ($waiting !== null) {
            throw ValidationException::withMessages(['match' => self::waitingNote($waiting)]);
        }

        return $line;
    }

    /** The approval request waiting to record a line as a payment, if any. */
    public static function waitingRequest(int $lineId, ?int $except = null): ?ApprovalRequest
    {
        return ApprovalRequest::query()->with(['customer:id,customer_number,name', 'requester:id,name'])
            ->where('bank_statement_line_id', $lineId)->where('status', ApprovalRequest::PENDING)
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->first();
    }

    public static function waitingNote(ApprovalRequest $request): string
    {
        return 'Waiting for approval: '.$request->requester?->name.' asked on '.$request->created_at->timezone(BusinessDate::timezone())->format('j M Y')
            .' to record this line as '.$request->customer?->customer_number.' '.$request->customer?->name.'\'s payment. The other administrator approves or refuses it on Approvals.';
    }

    /** A reference as compared: capitals, no spaces. */
    public static function referenceKey(?string $reference): string
    {
        return mb_substr(strtoupper((string) preg_replace('/\s+/', '', (string) $reference)), 0, 100);
    }
}
