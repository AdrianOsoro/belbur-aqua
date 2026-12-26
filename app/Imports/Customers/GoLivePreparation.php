<?php

namespace App\Imports\Customers;

use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * Turns the live billing workbook into the customer import file for go-live, and a reconciliation report.
 *
 * The workbook's Customers sheet holds each meter's reading and arrears from when billing began in the sheet (June),
 * not today's: imported as they stand, every first bill charged all the water since June at one month's band (about
 * KES 765,000 too much on the live sheet). So the import file takes:
 *
 * - OpeningReading: the customer's latest CurrentReading on Readings_Bills, with its BillDate as OpeningReadingDate
 *   (the go-live checklist keeps an old or undated one out of the bulk confirm). A customer never billed in the
 *   sheet keeps the Customers sheet's reading, dated their ConnectionDate.
 * - OpeningArrears: the sheet's running balance (the latest bill's TotalDue less its PaidAmount, the figure the
 *   customer was texted) when it agrees within KES 5 with June's arrears + every Bill − every logged payment (the
 *   sheet rounds TotalDue to whole shillings each month, so the two drift by a few shillings). Otherwise blank:
 *   the checklist asks for that balance, and the report shows both figures to decide from.
 *
 * When a credit covers the latest bill, the sheet shows TotalDue 0 and carries what is left of the credit into the next
 * bill's Arrears: the running balance is then that credit (Arrears + Bill), not 0.
 *
 * Nothing is changed in the workbook. The report lists what to check per customer; it holds names and balances,
 * so it is written next to the import file in private storage, never into the repository.
 */
final class GoLivePreparation
{
    /** Two balances closer than this (KES) agree: the sheet rounds TotalDue to whole shillings each month. */
    public const BALANCE_TOLERANCE = '5.00';

    /** The import file's columns: the importer's own, in its template order. */
    public const IMPORT_HEADERS = [
        'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate', 'OpeningReading', 'OpeningReadingDate',
        'OpeningArrears', 'Status', 'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
    ];

    public const REPORT_HEADERS = [
        'CustomerID', 'Name', 'Zone', 'LatestReadingMonth', 'SheetOpeningReading', 'ImportOpeningReading', 'ImportOpeningReadingDate',
        'SheetOpeningArrears', 'BilledSince', 'PaidSince', 'CalculatedBalance', 'SheetRunningBalance', 'Difference', 'ImportOpeningArrears',
        'LastBillArrears', 'LastBill', 'LastBillPaid', 'Check',
    ];

    /**
     * @return array{import: list<array<string, string>>, report: list<array<string, string>>, summary: array<string, int|string>}
     */
    public function fromWorkbook(string $path): array
    {
        return $this->prepare($this->sheets($path, ['Customers', 'Readings_Bills', 'Payments_Log']));
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $sheets  rows by sheet name, each keyed by its header
     * @return array{import: list<array<string, string>>, report: list<array<string, string>>, summary: array<string, int|string>}
     */
    public function prepare(array $sheets): array
    {
        $customers = [];
        foreach ($sheets['Customers'] ?? [] as $row) {
            if (($id = $this->identifier($row['CustomerID'] ?? null)) !== null) {
                $customers[$id] = $row;
            }
        }
        if ($customers === []) {
            throw new RuntimeException('The Customers sheet has no customers (a CustomerID header and rows below it).');
        }

        $readings = [];
        $orphans = 0;
        foreach ($sheets['Readings_Bills'] ?? [] as $row) {
            $id = $this->identifier($row['CustomerID'] ?? null);
            $month = $this->monthKey($row['MonthKey'] ?? null);
            if ($id === null || $month === null) {
                continue;
            }
            isset($customers[$id]) ? $readings[$id][] = $row + ['_month' => $month] : $orphans++;
        }
        $newestMonth = null;
        foreach ($readings as $id => $rows) {
            usort($rows, fn (array $a, array $b): int => strcmp($a['_month'], $b['_month']));
            $readings[$id] = $rows;
            $newestMonth = max($newestMonth ?? '', end($rows)['_month']);
        }

        $payments = [];
        foreach ($sheets['Payments_Log'] ?? [] as $row) {
            $id = $this->identifier($row['CustomerID'] ?? null);
            $amount = $this->number($row['AmountPaid'] ?? null, 2);
            if ($id === null || $amount === null) {
                continue;
            }
            isset($customers[$id]) ? $payments[$id][] = ['amount' => $amount, 'date' => $this->date($row['PaymentDate'] ?? null)] : $orphans++;
        }

        // Meter numbers on more than one customer, and zone names that look like a typo of a bigger zone.
        $meterCount = [];
        $zoneCount = [];
        foreach ($customers as $row) {
            ($meter = $this->identifier($row['MeterNo'] ?? null)) !== null && $meterCount[$meter] = ($meterCount[$meter] ?? 0) + 1;
            ($zone = $this->text($row['Zone'] ?? null)) !== '' && $zoneCount[$zone] = ($zoneCount[$zone] ?? 0) + 1;
        }
        $typoOf = [];
        foreach ($zoneCount as $zone => $count) {
            foreach ($zoneCount as $other => $otherCount) {
                if ($zone !== $other && $count === 1 && $otherCount > 1 && levenshtein(mb_strtolower($zone), mb_strtolower($other)) <= 2) {
                    $typoOf[$zone] = $other;
                }
            }
        }

        $today = BusinessDate::today();
        $import = [];
        $report = [];
        $summary = ['customers' => count($customers), 'readings_moved' => 0, 'never_billed' => 0, 'not_read_in_newest_month' => 0,
            'balances_agreed' => 0, 'balances_to_decide' => 0, 'to_check' => 0, 'placeholder_addresses' => 0, 'rows_for_unknown_customers' => $orphans,
            'newest_month' => (string) $newestMonth, 'arrears_total' => '0.00'];

        foreach ($customers as $id => $row) {
            $checks = [];
            $history = $readings[$id] ?? [];
            $sheetReading = $this->number($row['OpeningReading'] ?? null, 4);
            $sheetArrears = $this->number($row['OpeningArrears'] ?? null, 2) ?? '0.00';

            if ($history === []) {
                $summary['never_billed']++;
                $reading = $sheetReading;
                $readingDate = $this->date($row['ConnectionDate'] ?? null);
                $latestMonth = '';
                $checks[] = 'Never billed in the sheet: the opening reading is the Customers sheet\'s, dated the connection date. Check it on the meter.';
            } else {
                $latest = end($history);
                $latestMonth = $latest['_month'];
                $reading = $this->number($latest['CurrentReading'] ?? null, 4);
                $readingDate = $this->date($latest['BillDate'] ?? null);
                $summary['readings_moved']++;
                if ($latestMonth !== $newestMonth) {
                    $summary['not_read_in_newest_month']++;
                    $checks[] = 'Last read in '.$latestMonth.', not '.$newestMonth.': read the meter before go-live.';
                }
                $previousCurrent = null;
                foreach ($history as $bill) {
                    $previous = $this->number($bill['PreviousReading'] ?? null, 4);
                    $current = $this->number($bill['CurrentReading'] ?? null, 4);
                    if ($previous !== null && $current !== null && Decimal::compare($current, $previous, 4) < 0) {
                        $checks[] = 'Reading lower than the month before in '.$bill['_month'].'.';
                    }
                    if ($previousCurrent !== null && $previous !== null && Decimal::compare($previous, $previousCurrent, 4) !== 0) {
                        $checks[] = $bill['_month'].'\'s previous reading ('.$previous.') is not the month before\'s reading ('.$previousCurrent.').';
                    }
                    $previousCurrent = $current;
                }
            }

            // Balance two ways: the sheet's own running balance, and June's arrears + bills − logged payments.
            $billed = '0.00';
            foreach ($history as $bill) {
                $billed = Decimal::add($billed, $this->number($bill['Bill'] ?? null, 2) ?? '0.00');
            }
            $paid = '0.00';
            foreach ($payments[$id] ?? [] as $payment) {
                $paid = Decimal::add($paid, $payment['amount']);
                $date = $payment['date'];
                if ($date === null || $date < '2024-01-01' || $date > $today->toDateString()) {
                    $checks[] = 'A payment of KES '.Decimal::format($payment['amount']).' is dated '.($date ?? 'nothing').': check its date (it is counted).';
                }
            }
            $calculated = Decimal::subtract(Decimal::add($sheetArrears, $billed), $paid);
            $last = $history === [] ? null : end($history);
            $lastArrears = $last === null ? '' : ($this->number($last['Arrears'] ?? null, 2) ?? '0.00');
            $lastBill = $last === null ? '' : ($this->number($last['Bill'] ?? null, 2) ?? '0.00');
            $lastPaid = $last === null ? '' : ($this->number($last['PaidAmount'] ?? null, 2) ?? '0.00');
            $running = $last === null ? null : Decimal::subtract(self::totalDue($this->number($last['TotalDue'] ?? null, 2) ?? '0.00', $lastArrears, $lastBill), $lastPaid);
            $difference = $running === null ? null : Decimal::subtract($calculated, $running);
            $agreed = $difference === null || Decimal::compare(ltrim($difference, '-'), self::BALANCE_TOLERANCE) <= 0;
            $arrears = $agreed ? ($running ?? $calculated) : null;
            if ($agreed) {
                $summary['balances_agreed']++;
                $summary['arrears_total'] = Decimal::add((string) $summary['arrears_total'], (string) $arrears);
            } else {
                $summary['balances_to_decide']++;
                $checks[] = 'Balance: the sheet says KES '.Decimal::format((string) $running).', its bills and logged payments make KES '.Decimal::format($calculated).'. Decide on the go-live checklist.';
            }

            $meter = $this->identifier($row['MeterNo'] ?? null);
            if ($meter !== null && ($meterCount[$meter] ?? 0) > 1) {
                $checks[] = 'Meter '.$meter.' is also on another customer.';
            }
            $zone = $this->text($row['Zone'] ?? null);
            if (isset($typoOf[$zone])) {
                $checks[] = 'Zone "'.$zone.'" is on this customer only: a typo of "'.$typoOf[$zone].'"?';
            }
            $address = $this->text($row['Address'] ?? null);
            if (in_array($address, ['0', '-', 'N/A', 'n/a'], true)) {
                $address = '';
                $summary['placeholder_addresses']++;
            }
            $checks !== [] && $summary['to_check']++;

            $import[] = [
                'CustomerID' => $id, 'Name' => $this->text($row['Name'] ?? null), 'MeterNo' => (string) $meter,
                'Phone' => $this->phone($row['Phone'] ?? null), 'Zone' => $zone, 'Address' => $address,
                'ConnectionDate' => (string) $this->date($row['ConnectionDate'] ?? null), 'OpeningReading' => (string) $reading,
                'OpeningReadingDate' => (string) $readingDate, 'OpeningArrears' => (string) $arrears,
                'Status' => $this->text($row['Status'] ?? null), 'DisconnectedDate' => (string) $this->date($row['DisconnectedDate'] ?? null),
                'DisconnectedReason' => $this->text($row['DisconnectedReason'] ?? null), 'ReconnectedDate' => (string) $this->date($row['ReconnectedDate'] ?? null),
                'DisconnectedBy' => $this->text($row['DisconnectedBy'] ?? null), 'DisconnectedNote' => $this->text($row['DisconnectedNote'] ?? null),
            ];
            $report[] = [
                'CustomerID' => $id, 'Name' => $this->text($row['Name'] ?? null), 'Zone' => $zone, 'LatestReadingMonth' => $latestMonth,
                'SheetOpeningReading' => (string) $sheetReading, 'ImportOpeningReading' => (string) $reading, 'ImportOpeningReadingDate' => (string) $readingDate,
                'SheetOpeningArrears' => $sheetArrears, 'BilledSince' => $billed, 'PaidSince' => $paid, 'CalculatedBalance' => $calculated,
                'SheetRunningBalance' => (string) $running, 'Difference' => (string) $difference, 'ImportOpeningArrears' => (string) $arrears,
                'LastBillArrears' => $lastArrears, 'LastBill' => $lastBill, 'LastBillPaid' => $lastPaid,
                'Check' => implode(' ', array_unique($checks)),
            ];
        }

        // Customers with something to check first, then by name.
        usort($report, fn (array $a, array $b): int => [$a['Check'] === '', $a['Name']] <=> [$b['Check'] === '', $b['Name']]);

        return ['import' => $import, 'report' => $report, 'summary' => $summary];
    }

    /**
     * What the latest bill left owing before payments: the sheet's TotalDue, or the credit still left where the sheet
     * shows 0 because a credit covered the bill. (Not when the bill itself is negative: that is a wrong reading, and
     * the balance is left for a decision.)
     */
    private static function totalDue(string $totalDue, string $arrears, string $bill): string
    {
        $left = Decimal::add($arrears, $bill);

        return Decimal::compare($totalDue, '0') === 0 && Decimal::compare($bill, '0') >= 0 && Decimal::compare($left, '0') < 0 ? $left : $totalDue;
    }

    /**
     * Each named sheet's rows, keyed by the header row (the first of the top ten holding CustomerID). Helper
     * columns and cells beyond the last real header are dropped.
     *
     * @param  list<string>  $names
     * @return array<string, list<array<string, mixed>>>
     */
    private function sheets(string $path, array $names): array
    {
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if (! in_array($sheet->getName(), $names, true)) {
                    continue;
                }
                $headers = null;
                $rows = [];
                foreach ($sheet->getRowIterator() as $number => $row) {
                    // A formula cell's last calculated value (Google Sheets exports helper formulas, e.g. the
                    // CustomerID on Payments_Log), not the formula text.
                    $cells = array_map(fn (Cell $cell): mixed => $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(), $row->cells);
                    if ($headers === null) {
                        if (in_array('CustomerID', $cells, true)) {
                            $headers = array_map(fn ($cell): string => is_string($cell) ? trim($cell) : '', $cells);
                        } elseif ($number >= 10) {
                            break;
                        }

                        continue;
                    }
                    $values = [];
                    foreach ($headers as $index => $header) {
                        if ($header !== '' && ! str_starts_with($header, 'FormLabel')) {
                            $values[$header] = $cells[$index] ?? null;
                        }
                    }
                    $rows[] = $values;
                }
                $sheets[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }
        foreach (['Customers', 'Readings_Bills'] as $required) {
            if (! isset($sheets[$required])) {
                throw new RuntimeException("The workbook has no {$required} sheet with a CustomerID header.");
            }
        }

        return $sheets;
    }

    /** A spreadsheet identifier as exact text: 4210000000001.0 (a number cell) is "4210000000001". */
    private function identifier(mixed $value): ?string
    {
        if (is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 1e15)) {
            return number_format((float) $value, 0, '', '');
        }
        $text = $this->text($value);

        return $text === '' ? null : $text;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** A number cell (or numeric text) as a plain decimal at $scale, or null. */
    private function number(mixed $value, int $scale): ?string
    {
        if (is_int($value) || is_float($value)) {
            return Decimal::normalize(number_format((float) $value, $scale, '.', ''), $scale);
        }
        $text = str_replace(',', '', $this->text($value));

        return is_numeric($text) ? Decimal::normalize(number_format((float) $text, $scale, '.', ''), $scale) : null;
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = $this->text($value);
        if ($text === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($text)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** "2026-07", from text or a date cell. */
    private function monthKey(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m');
        }

        return preg_match('/\A(\d{4})-(\d{2})/', $this->text($value), $m) === 1 ? $m[1].'-'.$m[2] : null;
    }

    /** A phone Excel stored as a number lost its leading 0 ("712345678"): it is given back. */
    private function phone(mixed $value): string
    {
        $phone = $this->identifier($value) ?? '';

        return preg_match('/\A[17]\d{8}\z/', $phone) === 1 ? '0'.$phone : $phone;
    }
}
