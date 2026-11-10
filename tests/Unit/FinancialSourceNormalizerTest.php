<?php

namespace Tests\Unit;

use App\Imports\Customers\FinancialSourceNormalizer;
use PHPUnit\Framework\TestCase;

final class FinancialSourceNormalizerTest extends TestCase
{
    public function test_preserves_synthetic_tokens_and_flags_formula_and_invalid_date_cells(): void
    {
        $headers = ['CustomerID', 'BillMonth', 'PreviousReading', 'CurrentReading', 'Consumption', 'ConsumptionCharge', 'StandingFee', 'Bill', 'Arrears', 'TotalDue', 'PaidAmount', 'MpesaRef'];
        $header = [];
        foreach ($headers as $i => $name) {
            $header["c{$i}"] = ['value' => $name, 'type' => 'text'];
        }
        $values = ['00042', '2026-13', '000001.2300', '900719925474099312345', '001.00', '12.3400', '0.00', '12.3400', '000.50', '12.8400', null, 'SYNTHETIC-REF'];
        $cells = [];
        foreach ($values as $i => $value) {
            $cells["c{$i}"] = ['value' => $value, 'type' => 'text'];
        }
        $cells['c1'] = ['value' => 'not-a-date', 'type' => 'error'];
        $cells['c10'] = ['value' => '=SUM(A1:A2)', 'type' => 'formula'];
        $result = (new FinancialSourceNormalizer)->normalize('Readings_Bills', [
            ['row_number' => 4, 'cells' => $header],
            ['row_number' => 5, 'cells' => $cells],
        ]);
        self::assertSame(4, $result['header_row']);
        self::assertSame('00042', $result['rows'][0]['values']['CustomerID']);
        self::assertSame('000001.2300', $result['rows'][0]['values']['PreviousReading']);
        self::assertSame('900719925474099312345', $result['rows'][0]['values']['CurrentReading']);
        self::assertSame('=SUM(A1:A2)', $result['rows'][0]['values']['PaidAmount']);
        self::assertContains('FORMULA_CELL:PaidAmount', $result['rows'][0]['issues']);
        self::assertContains('INVALID_DATE_OR_CELL:BillMonth', $result['rows'][0]['issues']);
    }

    public function test_flags_bill_arithmetic_discrepancies_for_review_without_changing_amounts(): void
    {
        $headers = ['CustomerID', 'BillMonth', 'PreviousReading', 'CurrentReading', 'Consumption', 'ConsumptionCharge', 'StandingFee', 'Bill', 'Arrears', 'TotalDue', 'PaidAmount', 'MpesaRef'];
        $header = [];
        foreach ($headers as $i => $name) {
            $header[$i] = ['value' => $name, 'type' => 'text'];
        }
        $values = ['SYNTHETIC-01', '2026-09', '10.0000', '14.0000', '3.5000', '20.00', '5.00', '25.00', '2.00', '30.00', '0.00', 'SYNTHETIC-REF'];
        $cells = [];
        foreach ($values as $i => $value) {
            $cells[$i] = ['value' => $value, 'type' => 'text'];
        }

        $result = (new FinancialSourceNormalizer)->normalize('Readings_Bills', [
            ['row_number' => 2, 'cells' => $header], ['row_number' => 5, 'cells' => $cells],
        ]);

        self::assertSame('25.00', $result['rows'][0]['values']['Bill']);
        self::assertSame('30.00', $result['rows'][0]['values']['TotalDue']);
        self::assertContains('CONSUMPTION_MISMATCH', $result['rows'][0]['issues']);
        self::assertContains('TOTAL_DUE_MISMATCH', $result['rows'][0]['issues']);
    }

    public function test_reconnection_rows_are_preserved_as_unmapped_review_data_not_misread_as_headers(): void
    {
        $result = (new FinancialSourceNormalizer)->normalize('Reconnections', [
            ['row_number' => 1, 'cells' => [0 => ['value' => 'Old reconnection records', 'type' => 'text']]],
            ['row_number' => 4, 'cells' => [0 => ['value' => 'SYNTHETIC-01', 'type' => 'text'], 1 => ['value' => '2026-08-02', 'type' => 'date']]],
        ]);

        self::assertCount(2, $result['rows']);
        self::assertSame('Old reconnection records', $result['rows'][0]['values']['Column_1']);
        self::assertSame('SYNTHETIC-01', $result['rows'][1]['values']['Column_1']);
        self::assertContains('UNMAPPED_WORKSHEET_SCHEMA', $result['rows'][1]['issues']);
    }

    public function test_finds_master_sheet_header_at_row_three_and_supports_varying_financial_headers(): void
    {
        $rows = [
            ['row_number' => 1, 'cells' => ['A' => ['value' => 'synthetic title', 'type' => 'text']]],
            ['row_number' => 2, 'cells' => []],
            ['row_number' => 3, 'cells' => ['A' => ['value' => 'CustomerID', 'type' => 'text'], 'B' => ['value' => 'StandardFee', 'type' => 'text'], 'C' => ['value' => 'PipingFee', 'type' => 'text'], 'D' => ['value' => 'RequiredFee', 'type' => 'text'], 'E' => ['value' => 'TotalPaid', 'type' => 'text'], 'F' => ['value' => 'Balance', 'type' => 'text'], 'G' => ['value' => 'Status', 'type' => 'text']]],
            ['row_number' => 4, 'cells' => ['A' => ['value' => '0009', 'type' => 'text'], 'B' => ['value' => '10.00', 'type' => 'number'], 'C' => ['value' => '2.00', 'type' => 'number'], 'D' => ['value' => '12.00', 'type' => 'number'], 'E' => ['value' => '0.00', 'type' => 'number'], 'F' => ['value' => '12.00', 'type' => 'number'], 'G' => ['value' => 'Open', 'type' => 'text']]],
        ];
        $result = (new FinancialSourceNormalizer)->normalize('Connection_Fees', $rows);
        self::assertSame(3, $result['header_row']);
        self::assertSame('10.00', $result['rows'][0]['values']['StandardFee']);
        self::assertSame('number', $result['rows'][0]['types']['StandardFee']);
    }
}
