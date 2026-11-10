<?php

namespace App\Imports\Customers;

use App\Support\Decimal;
use InvalidArgumentException;

/** Normalizes decoded financial worksheet rows without interpreting tokens or performing writes. */
final class FinancialSourceNormalizer
{
    public const POLICY_VERSION = 'financial-source-normalizer-v1';

    private const REQUIRED = [
        'Readings_Bills' => ['CustomerID', 'BillMonth', 'PreviousReading', 'CurrentReading', 'Consumption', 'ConsumptionCharge', 'StandingFee', 'Bill', 'Arrears', 'TotalDue', 'PaidAmount', 'MpesaRef'],
        'Payments_Log' => ['CustomerID', 'BillMonth', 'AmountPaid', 'MpesaRef', 'PaymentDate'],
        'Connection_Fees' => ['CustomerID', 'StandardFee', 'PipingFee', 'RequiredFee', 'TotalPaid', 'Balance', 'Status'],
        'Connection_Fee_Payments_Log' => ['CustomerID', 'AmountPaid', 'PipingFeePaid', 'PaymentDate'],
        'Reconnections' => [],
    ];

    /**
     * Accepts ordered source rows as [{row_number:int,cells:array<int|string,array{value:?string,type:string}}].
     * Header rows are discovered by required field names; header rows may differ by worksheet.
     *
     * @param  list<array{row_number:int,cells:array<int|string,array{value:?string,type:string}>}>  $sourceRows
     * @return array{sheet:string,header_row:int,rows:list<array{row_number:int,values:array<string,?string>,types:array<string,string>,issues:list<string>}>}
     */
    public function normalize(string $sheet, array $sourceRows): array
    {
        if (! array_key_exists($sheet, self::REQUIRED)) {
            throw new InvalidArgumentException('Unsupported financial worksheet.');
        }
        $required = self::REQUIRED[$sheet];
        if ($required === []) {
            $rows = [];
            foreach ($sourceRows as $row) {
                $values = $types = [];
                foreach ($row['cells'] as $column => $cell) {
                    $key = 'Column_'.(is_int($column) ? $column + 1 : $column);
                    $values[$key] = $cell['value'];
                    $types[$key] = $cell['type'];
                }
                if (array_filter($values, static fn (?string $value): bool => $value !== null && $value !== '') !== []) {
                    $rows[] = [
                        'row_number' => $row['row_number'], 'values' => $values, 'types' => $types,
                        'issues' => ['UNMAPPED_WORKSHEET_SCHEMA'],
                    ];
                }
            }

            return ['sheet' => $sheet, 'header_row' => $sourceRows[0]['row_number'] ?? 1, 'rows' => $rows];
        }
        $header = null;
        foreach ($sourceRows as $index => $row) {
            $labels = [];
            foreach ($row['cells'] as $cell) {
                if ($cell['type'] === 'text' && $cell['value'] !== null) {
                    $labels[] = trim($cell['value']);
                }
            }
            if (array_diff($required, $labels) === []) {
                $header = $index;
                break;
            }
        }
        if ($header === null) {
            throw new InvalidArgumentException('Worksheet header row was not found.');
        }
        $map = [];
        foreach ($sourceRows[$header]['cells'] as $column => $cell) {
            if ($cell['type'] === 'text' && $cell['value'] !== null && trim($cell['value']) !== '') {
                $map[$column] = trim($cell['value']);
            }
        }
        if (array_diff($required, $map) !== []) {
            throw new InvalidArgumentException('Required worksheet headers are missing.');
        }
        $rows = [];
        foreach (array_slice($sourceRows, $header + 1) as $row) {
            $values = $types = $issues = [];
            foreach ($map as $column => $name) {
                $cell = $row['cells'][$column] ?? ['value' => null, 'type' => 'text'];
                $values[$name] = $cell['value'];
                $types[$name] = $cell['type'];
                if ($cell['type'] === 'formula') {
                    $issues[] = 'FORMULA_CELL:'.$name;
                } elseif ($cell['type'] === 'error') {
                    $issues[] = 'INVALID_DATE_OR_CELL:'.$name;
                }
            }
            if (array_filter($values, static fn (?string $value): bool => $value !== null && $value !== '') !== []) {
                $issues = [...$issues, ...$this->validateRow($sheet, $values, $types)];
                $rows[] = ['row_number' => $row['row_number'], 'values' => $values, 'types' => $types, 'issues' => array_values(array_unique($issues))];
            }
        }

        return ['sheet' => $sheet, 'header_row' => $sourceRows[$header]['row_number'], 'rows' => $rows];
    }

    /**
     * @param  array<string,?string>  $values
     * @param  array<string,string>  $types
     * @return list<string>
     */
    private function validateRow(string $sheet, array $values, array $types): array
    {
        $issues = [];
        if ($sheet === 'Reconnections') {
            return ['UNMAPPED_WORKSHEET_SCHEMA'];
        }
        $requiredFields = match ($sheet) {
            'Readings_Bills' => ['CustomerID', 'BillMonth', 'PreviousReading', 'CurrentReading', 'Consumption', 'ConsumptionCharge', 'StandingFee', 'Bill', 'Arrears', 'TotalDue'],
            'Payments_Log' => ['CustomerID', 'BillMonth', 'AmountPaid', 'PaymentDate'],
            'Connection_Fees' => ['CustomerID', 'StandardFee', 'PipingFee', 'RequiredFee', 'TotalPaid', 'Balance', 'Status'],
            'Connection_Fee_Payments_Log' => ['CustomerID', 'AmountPaid', 'PaymentDate'],
            default => ['CustomerID'],
        };
        foreach ($requiredFields as $field) {
            if (($values[$field] ?? null) === null || trim((string) $values[$field]) === '') {
                $issues[] = 'MISSING_FIELD:'.$field;
            }
        }
        foreach (['BillMonth', 'PaymentDate'] as $field) {
            if (! array_key_exists($field, $values) || $values[$field] === null || $values[$field] === '') {
                continue;
            }
            $valid = $field === 'BillMonth'
                ? preg_match('/\\A[0-9]{4}-(0[1-9]|1[0-2])\\z/D', $values[$field]) === 1
                : (in_array($types[$field], ['date', 'text'], true) && $this->validIsoDate($values[$field]));
            if (! $valid) {
                $issues[] = 'INVALID_DATE:'.$field;
            }
        }
        $amountFields = match ($sheet) {
            'Readings_Bills' => ['ConsumptionCharge', 'StandingFee', 'Bill', 'Arrears', 'TotalDue', 'PaidAmount'],
            'Payments_Log' => ['AmountPaid'],
            'Connection_Fees' => ['StandardFee', 'PipingFee', 'RequiredFee', 'TotalPaid', 'Balance'],
            'Connection_Fee_Payments_Log' => ['AmountPaid', 'PipingFeePaid'],
            default => [],
        };
        foreach ($amountFields as $field) {
            $value = $values[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ($types[$field] === 'formula' || $types[$field] === 'error') {
                continue;
            }
            if (preg_match('/\\A[+-]?(?:[0-9]+(?:\\.[0-9]*)?|\\.[0-9]+)\\z/D', $value) !== 1) {
                $issues[] = 'INVALID_AMOUNT:'.$field;

                continue;
            }
            try {
                $normalized = Decimal::normalize($value, 2);
                if (Decimal::compare($value, $normalized, max(2, $this->fractionDigits($value))) !== 0) {
                    $issues[] = 'CURRENCY_PRECISION:'.$field;
                }
            } catch (InvalidArgumentException) {
                $issues[] = 'INVALID_AMOUNT:'.$field;
            }
        }
        if ($sheet === 'Readings_Bills') {
            $this->compareDecimalDifference($values, 'CurrentReading', 'PreviousReading', 'Consumption', 4, 'CONSUMPTION_MISMATCH', $issues);
            $this->compareDecimalSum($values, 'Bill', 'Arrears', 'TotalDue', 2, 'TOTAL_DUE_MISMATCH', $issues);
        } elseif ($sheet === 'Connection_Fees') {
            $this->compareDecimalSum($values, 'StandardFee', 'PipingFee', 'RequiredFee', 2, 'REQUIRED_FEE_MISMATCH', $issues);
            if (($values['RequiredFee'] ?? null) !== null && ($values['TotalPaid'] ?? null) !== null && ($values['Balance'] ?? null) !== null) {
                try {
                    if (Decimal::compare(Decimal::subtract($values['RequiredFee'], $values['TotalPaid'], 2), $values['Balance'], 2) !== 0) {
                        $issues[] = 'FEE_BALANCE_MISMATCH';
                    }
                } catch (InvalidArgumentException) {
                    $issues[] = 'FEE_BALANCE_UNVERIFIABLE';
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<string,?string>  $values
     * @param  list<string>  $issues
     */
    private function compareDecimalDifference(array $values, string $minuend, string $subtrahend, string $result, int $scale, string $issue, array &$issues): void
    {
        if (($values[$minuend] ?? null) === null || ($values[$subtrahend] ?? null) === null || ($values[$result] ?? null) === null) {
            return;
        }
        try {
            $difference = Decimal::subtract($values[$minuend], $values[$subtrahend], $scale);
            if (Decimal::compare($difference, $values[$result], $scale) !== 0) {
                $issues[] = $issue;
            }
        } catch (InvalidArgumentException) {
            $issues[] = $issue.'_UNVERIFIABLE';
        }
    }

    /**
     * @param  array<string,?string>  $values
     * @param  list<string>  $issues
     */
    private function compareDecimalSum(array $values, string $left, string $right, string $total, int $scale, string $issue, array &$issues): void
    {
        if (($values[$left] ?? null) === null || ($values[$right] ?? null) === null || ($values[$total] ?? null) === null) {
            return;
        }
        try {
            $sum = Decimal::add($values[$left], $values[$right], $scale);
            if (Decimal::compare($sum, $values[$total], $scale) !== 0) {
                $issues[] = $issue;
            }
        } catch (InvalidArgumentException) {
            $issues[] = $issue.'_UNVERIFIABLE';
        }
    }

    private function validIsoDate(string $value): bool
    {
        if (preg_match('/\\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?:T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})?)?\\z/D', $value, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function fractionDigits(string $value): int
    {
        $decimal = strpos($value, '.');

        return $decimal === false ? 0 : strlen($value) - $decimal - 1;
    }
}
