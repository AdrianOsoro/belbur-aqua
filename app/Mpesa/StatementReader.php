<?php

namespace App\Mpesa;

use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads a statement of Paybill payments as CSV: the M-Pesa organisation portal's export, or a KCB
 * account statement (Belbur collects through KCB's Paybill 522533). Statements have a few lines about
 * the account before the table and column names vary, so the header row is found by its columns and
 * each column is recognised by several names. When there is no receipt column (bank statements), the
 * M-Pesa code is taken from the transaction description.
 *
 * Only completed money received is kept; withdrawals, charges and failed transactions are skipped.
 */
final class StatementReader implements ReadsStatements
{
    /** Recognised column names, compared without case, spaces or punctuation. */
    public const COLUMNS = [
        'receipt' => ['receiptno', 'receipt', 'receiptnumber', 'transactionid', 'transid', 'mpesareceiptnumber', 'transactioncode', 'mpesacode', 'mpesaref', 'mpesareference'],
        'time' => ['completiontime', 'transactiontime', 'transtime', 'completiondate', 'transactiondate', 'postingdate', 'valuedate', 'datetime', 'date', 'initiationtime', 'time'],
        'amount' => ['paidin', 'moneyin', 'amount', 'credit', 'credits', 'creditamount', 'deposit', 'deposits', 'transamount', 'amountpaid', 'amountkes'],
        'account' => ['acno', 'accountno', 'accountnumber', 'account', 'billrefnumber', 'accountreference', 'reference', 'acnumber'],
        'payer' => ['otherpartyinfo', 'otherparty', 'payer', 'customername', 'name', 'sender', 'msisdn', 'phonenumber'],
        'status' => ['transactionstatus', 'status'],
        'details' => ['details', 'transactiondetails', 'description', 'narrative', 'narration', 'particulars', 'remarks', 'reasontype', 'transactiontype'],
        'linked' => ['linkedtransactionid', 'linkedtransaction', 'originaltransactionid', 'originalreceipt'],
        'withdrawn' => ['withdrawn', 'withdrawal', 'withdrawals', 'amountwithdrawn', 'withdrawnamount', 'paidout', 'moneyout', 'debit', 'debits', 'debitamount'],
    ];

    /**
     * @return array{columns: array<string, string>, rows: list<array{row: int, receipt: string, paid_at: CarbonImmutable, amount: string, account: string|null, payer: string|null, raw: array<string, string>}>, skipped: array<string, int>, reversals: list<array{row: int, receipt: string, amount: string|null}>}
     */
    public function read(string $path, int $maxRows): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['statement' => 'The file could not be opened. Upload it again.']);
        }
        try {
            $first = (string) fgets($handle);
            rewind($handle);
            $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
            $header = null;
            $columns = [];
            $rows = [];
            $reversals = [];
            $skipped = ['not money received' => 0, 'not completed' => 0, 'no valid receipt number' => 0, 'no readable date' => 0];
            $line = 0;
            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $line++;
                $cells = array_map(fn ($cell) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell)), $cells);
                if ($header === null) {
                    $found = $this->header($cells);
                    if ($found !== null) {
                        [$header, $columns] = $found;
                    } elseif ($line > 30) {
                        break;
                    }

                    continue;
                }
                if (count(array_filter($cells, fn ($cell) => $cell !== '')) === 0) {
                    continue;
                }
                if (count($rows) >= $maxRows) {
                    throw ValidationException::withMessages(['statement' => "The statement has more than {$maxRows} rows. Export a shorter period."]);
                }
                $value = fn (string $field): string => isset($header[$field]) ? (string) ($cells[$header[$field]] ?? '') : '';
                $status = strtolower($value('status'));
                if ($status !== '' && $status !== 'completed') {
                    $skipped['not completed']++;

                    continue;
                }
                // "Ksh. 1,000" once became 0.10 (the period after Ksh was kept as a decimal point).
                $amount = Decimal::fromMoneyInput($value('amount'));
                if ($amount === null || Decimal::compare($amount, '0') <= 0) {
                    // Money out that reverses an earlier receipt ("Reversal for QK…", "MPESA REVERSAL QK…"): the
                    // receipt it names must not be recorded (it used to be, as if the money had stayed).
                    $linked = strtoupper((string) preg_replace('/\s+/', '', $value('linked')));
                    $details = $value('details');
                    // Only a line that says it is a reversal: a charge or settlement row also carries a linked ID, and
                    // one set a real receipt aside for good.
                    if (stripos($details, 'revers') !== false) {
                        $reversed = preg_match('/\A[A-Z0-9]{10}\z/', $linked) === 1 ? $linked : $this->codeFromDetails((string) preg_replace('/'.preg_quote(strtoupper($value('receipt')), '/').'/', '', strtoupper($details)));
                        if ($reversed !== '') {
                            $out = Decimal::fromMoneyInput(ltrim(trim($value('withdrawn') !== '' ? $value('withdrawn') : $value('amount')), '-'));
                            $reversals[] = ['row' => $line, 'receipt' => $reversed, 'amount' => $out !== null && Decimal::compare($out, '0') > 0 ? $out : null];

                            continue;
                        }
                    }
                    $skipped['not money received']++;

                    continue;
                }
                // Money in that says it is a reversal (a charge refunded): not a customer's payment.
                if (stripos($value('details'), 'revers') !== false) {
                    $skipped['not money received']++;

                    continue;
                }
                $receipt = strtoupper((string) preg_replace('/\s+/', '', $value('receipt')));
                if (preg_match('/\A[A-Z0-9]{10}\z/', $receipt) !== 1) {
                    $receipt = $this->codeFromDetails($value('details'));
                }
                if (preg_match('/\A[A-Z0-9]{10}\z/', $receipt) !== 1) {
                    $skipped['no valid receipt number']++;

                    continue;
                }
                $paidAt = $this->time($value('time'));
                if ($paidAt === null) {
                    $skipped['no readable date']++;

                    continue;
                }
                $account = $value('account') !== '' ? $value('account') : $this->accountFromDetails($value('details'));
                $raw = [];
                foreach ($cells as $index => $cell) {
                    $raw[$columns[$index] ?? 'column '.($index + 1)] = mb_substr($cell, 0, 300);
                }
                $rows[] = [
                    'row' => $line, 'receipt' => $receipt, 'paid_at' => $paidAt,
                    'amount' => $amount,
                    'account' => $account !== '' ? mb_substr($account, 0, 100) : null,
                    // Bank statements have no payer column: the description names the payer.
                    'payer' => ($value('payer') !== '' ? $value('payer') : $value('details')) !== '' ? mb_substr($value('payer') !== '' ? $value('payer') : $value('details'), 0, 150) : null,
                    'raw' => $raw,
                ];
            }
        } finally {
            fclose($handle);
        }
        if ($header === null) {
            throw ValidationException::withMessages(['statement' => 'No table with a receipt number and an amount column was found. Export the Paybill statement as CSV from the M-Pesa portal.']);
        }
        $used = [];
        foreach ($header as $field => $index) {
            $used[$field] = $columns[$index];
        }

        return ['columns' => $used, 'rows' => $rows, 'skipped' => array_filter($skipped), 'reversals' => $reversals];
    }

    /**
     * @param  array<int, string>  $cells
     * @return array{0: array<string, int>, 1: array<int, string>}|null field => column index, and the row's labels
     */
    private function header(array $cells): ?array
    {
        $map = [];
        foreach ($cells as $index => $cell) {
            $key = (string) preg_replace('/[^a-z0-9]/', '', strtolower($cell));
            foreach (self::COLUMNS as $field => $names) {
                if (! isset($map[$field]) && in_array($key, $names, true)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }

        return (isset($map['receipt']) || isset($map['details'])) && isset($map['amount'], $map['time']) ? [$map, $cells] : null;
    }

    private function time(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }
        $zone = BusinessDate::timezone();
        // Day first, as in Kenya. Excel re-saves dates without leading zeros ("5/11/2026 8:05"), so those
        // forms are listed too: the free-form parser below read them month-first (5 November → 11 May).
        foreach (['d/m/Y H:i:s', 'd-m-Y H:i:s', 'Y-m-d H:i:s', 'd/m/Y H:i', 'd-m-Y H:i', 'Y-m-d H:i', 'YmdHis', 'd.m.Y H:i:s', 'd/m/Y', 'Y-m-d',
            'j/n/Y G:i:s', 'j/n/Y G:i', 'j-n-Y G:i:s', 'j-n-Y G:i', 'j/n/Y', 'j-n-Y'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $value, $zone);
            } catch (Throwable) {
                continue;
            }
            if ($parsed !== null && $parsed->format($format) === $value) {
                return $parsed;
            }
        }
        // Never guess a numeric date with slashes: it would be read month-first.
        if (str_contains($value, '/')) {
            return null;
        }
        if (! $this->writesOutADay($value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value, $zone);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether a value names a whole day of this century. The free-form parser fills in whatever is missing from
     * the clock: "x" and "10:00" were read as now, "2026-11" as the 1st, and "05-11-26" as 2005.
     */
    private function writesOutADay(string $value): bool
    {
        $forms = [
            '\d{4}-\d{2}-\d{2}(?!\d)', // 2026-11-05, 2026-11-05T10:00:00Z
            '\d{8}\z', // 20261105
            '\d{1,2}[.-]\d{1,2}[.-]\d{4}(?!\d)', // 05.11.2026, 05-11-2026 02:00 PM
            '(?:[a-z]+,? )?\d{1,2}[ -][a-z]{3,9}[ -](?:\d{4}|\d{2})(?![\d:])', // 5 Nov 2026, 05-Nov-26, Thursday, 5 November 2026
            '[a-z]{3,9} \d{1,2},? \d{4}(?!\d)', // Nov 5, 2026
            '[a-z]{3} [a-z]{3} +\d{1,2} [\d:]+ \d{4}\z', // Thu Nov 5 10:00:00 2026
        ];
        $parts = date_parse($value);

        return preg_match('/\A(?:'.implode('|', $forms).')/i', $value) === 1
            // A warning is a day that does not exist (30 February) or a time past midnight.
            && $parts['error_count'] === 0 && $parts['warning_count'] === 0
            && is_int($parts['year']) && $parts['year'] >= 2000 && $parts['year'] <= 2099
            // "2026-11-05x": a stray letter is read as a military time zone.
            && (strlen($parts['tz_abbr'] ?? '') !== 1 || $parts['tz_abbr'] === 'Z');
    }

    /** The M-Pesa code inside a description such as "MPS 254712345678 UGB82AX6B1 JANE DOE"; '' if none. */
    private function codeFromDetails(string $details): string
    {
        // Ten letters and digits, starting with a letter and containing at least one digit and two letters.
        return preg_match('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z][A-Z0-9]*[A-Z])[A-Z][A-Z0-9]{9}\b/', strtoupper($details), $match) === 1 ? $match[0] : '';
    }

    /** "Pay Bill Online from 2547…  - JANE DOE Acc. CUS-0042" → "CUS-0042". */
    private function accountFromDetails(string $details): string
    {
        return preg_match('/\bAcc(?:ount)?\.?\s*(?:No\.?)?\s*[:#]?\s*([A-Za-z0-9-]+)/i', $details, $match) === 1 ? $match[1] : '';
    }
}
