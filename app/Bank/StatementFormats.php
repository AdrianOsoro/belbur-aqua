<?php

namespace App\Bank;

use App\Support\Decimal;

/**
 * The bank statement layouts the app recognises by their column names, and the words that mark a line as a bank
 * charge or interest.
 *
 * No real statement of Belbur's was available when these were written: each layout is the bank's CSV export as
 * commonly seen (column names, date style, debit/credit or signed amount), and is an assumption until a real
 * export is tried. A statement that fits none of them is read through the columns staff choose once for that
 * bank account (the generic mapping), so a layout that differs only costs that one choice.
 */
final class StatementFormats
{
    /** The roles a column can play. date and balance are always needed, and either amount or debit and credit. */
    public const ROLES = ['date', 'value_date', 'description', 'reference', 'debit', 'credit', 'amount', 'balance'];

    public const ROLE_LABELS = [
        'date' => 'Date', 'value_date' => 'Value date (optional)', 'description' => 'Description', 'reference' => 'Reference (optional)',
        'debit' => 'Money out (debit)', 'credit' => 'Money in (credit)', 'amount' => 'Amount (money out negative)', 'balance' => 'Balance',
    ];

    public const BANKS = ['equity' => 'Equity Bank', 'kcb' => 'KCB', 'coop' => 'Co-operative Bank', 'ncba' => 'NCBA', 'family' => 'Family Bank', 'other' => 'Another bank'];

    /**
     * Each bank's layout: role => column name as the export writes it. Checked most columns first, so a layout
     * whose names are a subset of another's is not taken by mistake.
     *
     * @var array<string, array<string, string>>
     */
    public const LAYOUTS = [
        // Equity (EazzyBiz / online banking CSV): day-month-year dates, separate debit and credit columns.
        'equity' => ['date' => 'Transaction Date', 'value_date' => 'Value Date', 'description' => 'Narrative', 'reference' => 'Transaction Reference', 'debit' => 'Debit', 'credit' => 'Credit', 'balance' => 'Running Balance'],
        // KCB (iBank CSV): "02 Nov 2026" dates, Money Out / Money In, ledger balance.
        'kcb' => ['date' => 'Transaction Date', 'value_date' => 'Value Date', 'description' => 'Transaction Details', 'reference' => 'Bank Reference Number', 'debit' => 'Money Out', 'credit' => 'Money In', 'balance' => 'Ledger Balance'],
        // Co-operative Bank (Co-op Kwik / online CSV): posting date, dd/mm/yyyy, book balance.
        'coop' => ['date' => 'Posting Date', 'value_date' => 'Value Date', 'description' => 'Narration', 'reference' => 'Reference No', 'debit' => 'Debit', 'credit' => 'Credit', 'balance' => 'Book Balance'],
        // NCBA (online CSV): one signed amount column (money out negative), "02-Nov-2026" dates.
        'ncba' => ['date' => 'Transaction Date', 'value_date' => 'Value Date', 'description' => 'Description', 'reference' => 'Reference', 'amount' => 'Amount', 'balance' => 'Balance'],
        // Family Bank (online CSV): newest line first, ISO dates, withdrawals and deposits.
        'family' => ['date' => 'Date', 'description' => 'Particulars', 'reference' => 'Reference', 'debit' => 'Withdrawals', 'credit' => 'Deposits', 'balance' => 'Balance'],
    ];

    /** Money out that is the bank's own charge or a tax on the account (shown apart from other money out). */
    public const CHARGE = '/\b(charges?|commission|fees?|excise\s*duty|stamp\s*duty|ledger\s*fee|maintenance|sms\s*alert|withholding\s*tax|w\/?tax|levy)\b/i';

    /**
     * Money in that is interest paid by the bank: the bank's own wording at the very start of the narration
     * ("INTEREST CREDIT", "INT CR", "Credit interest"). A transfer that only mentions interest somewhere ("RTGS
     * J. OTIENO INTEREST ON LOAN") is a customer's money, not the bank's, so the word must lead.
     */
    public const INTEREST = '/^[^a-z0-9]*(interest|int\.?\s*(?:cr|credit|paid)|credit\s+interest)\b/i';

    /** A line that only states the balance the statement starts or ends with. */
    public const OPENING = '/\b(opening\s*balance|balance\s*b\/?f|brought\s*forward|balance\s*brought\s*forward)\b/i';

    public const CLOSING = '/\b(closing\s*balance|balance\s*c\/?f|carried\s*forward|balance\s*carried\s*forward)\b/i';

    public static function label(string $format): string
    {
        return $format === 'custom' ? 'columns chosen for this account' : (self::BANKS[$format] ?? $format);
    }

    /** A column name as compared: no case, spaces or punctuation. */
    public static function key(string $label): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($label));
    }

    /**
     * Whether a mapping can read a statement: a date, a balance, and an amount or both money columns.
     *
     * @param  array<string, string|null>  $mapping
     */
    public static function complete(array $mapping): bool
    {
        $has = fn (string $role): bool => trim((string) ($mapping[$role] ?? '')) !== '';

        return $has('date') && $has('balance') && $has('description') && ($has('amount') || ($has('debit') && $has('credit')));
    }

    /**
     * The kind a line is: CREDIT, INTEREST, DEBIT or CHARGE. Interest is kept out of "not recorded", so a line is
     * only taken for interest when it reads like the bank's own entry and is small (under bank.interest_max): a
     * large credit worded like interest stays an ordinary credit that someone has to account for.
     */
    public static function kind(string $amount, string $description): string
    {
        if (str_starts_with($amount, '-')) {
            return preg_match(self::CHARGE, $description) === 1 ? 'CHARGE' : 'DEBIT';
        }

        return preg_match(self::INTEREST, $description) === 1 && Decimal::compare($amount, self::interestMax()) < 0 ? 'INTEREST' : 'CREDIT';
    }

    /** The most a credit can be and still be taken for the bank's interest (KES, config bank.interest_max). */
    public static function interestMax(): string
    {
        $max = (string) config('bank.interest_max', '1000');

        return is_numeric($max) ? $max : '1000';
    }
}
