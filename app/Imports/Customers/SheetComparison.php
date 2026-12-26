<?php

namespace App\Imports\Customers;

use App\Sms\PhoneNumber;
use App\Support\Decimal;

/**
 * The Google Sheet beside the app, customer by customer, while the two run side by side (owner, 23 Dec 2026):
 * what differs, so each difference can be explained or put right before the Sheet is retired.
 *
 * The Sheet is read exactly as go-live:prepare reads it (GoLivePreparation), so the comparison and the import
 * never disagree about what the Sheet says. Its balance is the running balance the customer was texted (the
 * latest bill's TotalDue less its PaidAmount, or the credit left where the Sheet shows 0); a customer never billed there has June's arrears less payments.
 */
final class SheetComparison
{
    public const HEADERS = ['CustomerID', 'Name', 'What', 'Sheet', 'App', 'Difference', 'Note'];

    /** Kinds of difference, in the order the report lists them. */
    public const KINDS = ['Only in the Sheet', 'Only in the app', 'Go-live not finished', 'Balance', 'Latest reading', 'Meter', 'Phone', 'Status'];

    /**
     * A difference as a plain signed number ("+200.00", "-7.5"): no thousands separator, so a spreadsheet reads it
     * as a number (with one, the CSV writer had to keep it as text, '+1,000.00).
     */
    private static function signed(string $value, int $scale): string
    {
        $plain = Decimal::normalize($value, $scale);
        if ($scale > 2 && str_contains($plain, '.')) {
            $plain = rtrim(rtrim($plain, '0'), '.');
        }

        return (Decimal::compare($value, '0', $scale) > 0 ? '+' : '').$plain;
    }

    /** @param  array<string, string>  $report  the customer's GoLivePreparation report row */
    private static function arrearsMayIncludePayments(array $report, string $appBalance): bool
    {
        if ($report === [] || $report['LatestReadingMonth'] !== '' || Decimal::compare($report['PaidSince'], '0') === 0) {
            return false;
        }

        return Decimal::compare(ltrim(Decimal::subtract($appBalance, $report['SheetOpeningArrears']), '-'), GoLivePreparation::BALANCE_TOLERANCE) <= 0;
    }

    /**
     * @param  array{import: list<array<string, string>>, report: list<array<string, string>>}  $sheet  GoLivePreparation's result
     * @param  list<array<string, string>>  $app  AppSnapshot rows
     * @return array{differences: list<array<string, string>>, summary: array{customers_in_sheet: int, customers_in_app: int, matching: int, by_kind: array<string, int>, sheet_total: string, app_total: string}}
     */
    public function compare(array $sheet, array $app): array
    {
        $names = [];
        $balances = [];
        $reports = [];
        foreach ($sheet['report'] as $row) {
            $reports[$row['CustomerID']] = $row;
            $names[$row['CustomerID']] = $row['Name'];
            $balances[$row['CustomerID']] = $row['SheetRunningBalance'] !== '' ? $row['SheetRunningBalance'] : $row['CalculatedBalance'];
        }
        $sheetRows = [];
        foreach ($sheet['import'] as $row) {
            $sheetRows[$row['CustomerID']] = $row;
        }
        $appRows = [];
        foreach ($app as $row) {
            $appRows[$row['CustomerID']] = $row;
        }

        $differences = [];
        $add = function (string $id, string $what, string $inSheet, string $inApp, string $difference = '', string $note = '') use (&$differences, $names): void {
            $differences[] = ['CustomerID' => $id, 'Name' => $names[$id] ?? '', 'What' => $what, 'Sheet' => $inSheet, 'App' => $inApp, 'Difference' => $difference, 'Note' => $note];
        };
        $sheetTotal = '0.00';
        $appTotal = '0.00';
        $differing = [];

        foreach ($sheetRows as $id => $row) {
            $sheetBalance = $balances[$id] ?? '0.00';
            $sheetTotal = Decimal::add($sheetTotal, $sheetBalance);
            $inApp = $appRows[$id] ?? null;
            if ($inApp === null) {
                $add($id, 'Only in the Sheet', 'KES '.Decimal::format($sheetBalance), '', '', 'Not in the app: add the customer, or check the CustomerID.');
                $differing[$id] = true;

                continue;
            }
            $before = count($differences);
            $unconfirmed = $inApp['GoLiveBalance'] === 'not confirmed';
            if ($unconfirmed) {
                $add($id, 'Go-live not finished', 'KES '.Decimal::format($sheetBalance), 'none', '', 'The opening balance was never confirmed on the go-live checklist, so the app has none for this customer: confirm it there.');
            }

            // Balance: within the Sheet's own rounding (it rounds TotalDue to whole shillings each month).
            $gap = Decimal::subtract($inApp['Balance'], $sheetBalance);
            if (Decimal::compare(ltrim($gap, '-'), GoLivePreparation::BALANCE_TOLERANCE) > 0) {
                $add($id, 'Balance', 'KES '.Decimal::format($sheetBalance), 'KES '.Decimal::format($inApp['Balance']), self::signed($gap, 2), match (true) {
                    // (Only when nothing else is on the account: else the rest still differs once it is confirmed.)
                    $unconfirmed && Decimal::compare(ltrim($inApp['Balance'], '-'), GoLivePreparation::BALANCE_TOLERANCE) <= 0 => 'No opening balance in the app (go-live not finished): confirming it on the checklist puts this right.',
                    // Never billed in the Sheet, so its balance here is the Arrears column less the logged payments: when the
                    // app has the Arrears column's figure, one of the two has the payment twice or not at all.
                    self::arrearsMayIncludePayments($reports[$id] ?? [], $inApp['Balance']) => 'The app matches the Sheet\'s Arrears column (KES '.Decimal::format($reports[$id]['SheetOpeningArrears']).'), before KES '.Decimal::format($reports[$id]['PaidSince']).' of logged payments. If that column was already lowered by the payment and the app has the payment too, nothing is wrong.',
                    Decimal::compare($gap, '0') > 0 => 'The app says more is owed: a payment in the Sheet not yet in the app, or a charge only in the app?',
                    default => 'The app says less is owed: a payment in the app not yet in the Sheet, or a bill only in the Sheet?',
                });
            }

            // Latest reading, and which side has the newer one.
            $sheetReading = $row['OpeningReading'];
            if ($sheetReading !== '' && $inApp['LatestReading'] !== '' && Decimal::compare($sheetReading, $inApp['LatestReading'], 4) !== 0) {
                $sheetDate = $row['OpeningReadingDate'];
                $appDate = $inApp['LatestReadingDate'];
                $add($id, 'Latest reading', Decimal::quantity($sheetReading).($sheetDate !== '' ? ' ('.$sheetDate.')' : ''), Decimal::quantity($inApp['LatestReading']).($appDate !== '' ? ' ('.$appDate.')' : ''),
                    self::signed(Decimal::subtract($inApp['LatestReading'], $sheetReading, 4), 4), match (true) {
                        $sheetDate !== '' && $appDate !== '' && $appDate > $sheetDate => 'The app has a newer reading: enter it in the Sheet.',
                        $sheetDate !== '' && $appDate !== '' && $sheetDate > $appDate => 'The Sheet has a newer reading: record it in the app.',
                        default => 'Same date, different reading: check the meter.',
                    });
            }

            // Meter: the Sheet's meter among those fitted in the app.
            $meters = array_filter(explode(';', $inApp['MeterNo']), fn (string $m): bool => $m !== '');
            if ($row['MeterNo'] !== '' && ! in_array($row['MeterNo'], $meters, true)) {
                $add($id, 'Meter', $row['MeterNo'], implode(', ', $meters), '', $meters === [] ? 'No meter fitted in the app (a meter shared with another customer is added by hand).' : 'A different meter is fitted in the app.');
            }

            // Phone, as the app would text it.
            $sheetPhone = (string) PhoneNumber::kenyan($row['Phone']);
            // Two numbers in one cell ("0728…/0740…"): fine when the app has both, whichever is first.
            $several = array_values(array_filter(array_map(fn (string $n): string => (string) PhoneNumber::kenyan(trim($n)), preg_split('~[/,;&]|\bor\b~i', $row['Phone']) ?: [])));
            $bothInApp = count($several) > 1 && array_diff($several, [$inApp['Phone'], $inApp['OtherPhone']]) === [];
            if (! $bothInApp && $sheetPhone !== $inApp['Phone'] && ! ($sheetPhone === '' && $row['Phone'] === '')) {
                $add($id, 'Phone', $row['Phone'], $inApp['Phone'], '', count($several) > 1 ? 'The Sheet has two numbers: add the missing one to the customer in the app.' : ($sheetPhone === '' ? 'The Sheet\'s number is not a Kenyan mobile.' : 'Texts go to the app\'s number.'));
            }

            // The connection's status (a customer with two has both).
            $sheetStatus = strtoupper($row['Status']);
            // (An active customer with no connection is already on the list for its meter.)
            $noConnection = $inApp['Status'] === AppSnapshot::NO_CONNECTION;
            if ($sheetStatus !== '' && $sheetStatus !== strtoupper($inApp['Status']) && ! ($noConnection && $sheetStatus === 'ACTIVE' && $row['MeterNo'] !== '')) {
                $add($id, 'Status', $row['Status'], $inApp['Status'], '', $noConnection
                    ? 'No connection in the app (a meter shared with another customer is added by hand): add it, '.strtolower($row['Status']).'.' : '');
            }

            if (count($differences) > $before) {
                $differing[$id] = true;
            }
        }
        foreach ($appRows as $id => $row) {
            $appTotal = Decimal::add($appTotal, $row['Balance']);
            if (! isset($sheetRows[$id])) {
                $add($id, 'Only in the app', '', 'KES '.Decimal::format($row['Balance']), '', 'Customer '.$row['CustomerNumber'].' is not on the Sheet.');
                $differing[$id] = true;
            }
        }

        $order = array_flip(self::KINDS);
        usort($differences, fn (array $a, array $b): int => [$order[$a['What']], $a['Name'], $a['CustomerID']] <=> [$order[$b['What']], $b['Name'], $b['CustomerID']]);
        $byKind = array_fill_keys(self::KINDS, 0);
        foreach ($differences as $difference) {
            $byKind[$difference['What']]++;
        }

        return ['differences' => $differences, 'summary' => [
            'customers_in_sheet' => count($sheetRows), 'customers_in_app' => count($appRows),
            // In both, with nothing different.
            'matching' => count(array_diff_key(array_intersect_key($sheetRows, $appRows), $differing)),
            'by_kind' => $byKind, 'sheet_total' => $sheetTotal, 'app_total' => $appTotal,
        ]];
    }
}
