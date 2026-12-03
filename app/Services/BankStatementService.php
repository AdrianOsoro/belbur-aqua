<?php

namespace App\Services;

use App\Bank\BankStatementReader;
use App\Bank\StatementFormats;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bank statements: the accounts, importing a statement (each line kept once), and what staff decide about a line:
 * confirm it is a recorded cash deposit or bank payment, or record it as a customer's payment (through
 * PaymentService, as any payment). Administrators only.
 */
class BankStatementService
{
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
        $statement = $this->reader->read((string) $file->getRealPath(), $account->column_mapping, (int) config('bank.statement.max_rows', 20000));

        return DB::transaction(function () use ($account, $file, $actor, $statement) {
            // One import of an account at a time: two at once could both find a line new.
            $account = BankAccount::query()->lockForUpdate()->findOrFail($account->id);
            $import = BankStatementImport::create([
                'bank_account_id' => $account->id, 'file_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'format' => $statement['format'],
                'first_date' => $statement['from'], 'last_date' => $statement['to'],
                'opening_balance' => $statement['opening'], 'closing_balance' => $statement['closing'],
                'lines_read' => count($statement['lines']), 'lines_new' => 0, 'uploaded_by' => $actor->id,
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
                .', '.count($statement['lines']).' lines ('.$new.' new)');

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
     */
    public function recordPayment(int $lineId, Customer $customer, string $reference, User $actor): Payment
    {
        $reference = trim($reference);
        if ($reference === '') {
            throw ValidationException::withMessages(['paymentReference' => 'Enter the bank reference for the payment.']);
        }

        return DB::transaction(function () use ($lineId, $customer, $reference, $actor) {
            Staff::admin($actor);
            $line = $this->freeCredit($lineId);
            $day = CarbonImmutable::parse($line->posted_on->toDateString(), BusinessDate::timezone());
            // Not into a month already with the accountant (its figures would change after they went to them).
            if (app(BillingPeriodService::class)->isClosed($day)) {
                throw ValidationException::withMessages(['paymentReference' => $day->format('F Y').' is closed: reopen the month to record this payment.']);
            }
            // The bank's day, at noon (or now, if that is still to come today). No operation key: the line's lock and
            // link already make a repeated click find the line matched, and a key would replay a payment since reversed.
            $paidAt = $day->setTime(12, 0);
            $paidAt = $paidAt->greaterThan(BusinessDate::now()) ? BusinessDate::now() : $paidAt;
            $payment = app(PaymentService::class)->recordAndAllocate($customer, null, (string) $line->amount, 'BANK', $paidAt, $actor, $reference,
                'From the bank statement of '.$line->account->name.', '.$day->format('j M Y').': '.mb_substr($line->description, 0, 150));
            $line->update(['payment_id' => $payment->id, 'confirmed_by' => $actor->id, 'confirmed_at' => now()]);

            return $payment;
        });
    }

    /** A line of money in not yet matched, locked for the rest of the transaction. */
    private function freeCredit(int $lineId): BankStatementLine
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

        return $line;
    }

    /** A reference as compared: capitals, no spaces. */
    public static function referenceKey(?string $reference): string
    {
        return mb_substr(strtoupper((string) preg_replace('/\s+/', '', (string) $reference)), 0, 100);
    }
}
