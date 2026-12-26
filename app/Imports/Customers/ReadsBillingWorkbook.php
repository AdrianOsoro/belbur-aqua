<?php

namespace App\Imports\Customers;

use App\Support\Decimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/** Reads the live billing workbook's sheets and cells, the same way for the go-live import and for the history. */
trait ReadsBillingWorkbook
{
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
     * Each named sheet's rows, keyed by the header row (the first of the top ten holding CustomerID, or AccountKey). Helper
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
                        if (in_array('CustomerID', $cells, true) || in_array('AccountKey', $cells, true)) {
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
}
