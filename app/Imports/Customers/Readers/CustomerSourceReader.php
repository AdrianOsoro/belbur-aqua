<?php

namespace App\Imports\Customers\Readers;

use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class CustomerSourceReader
{
    public const HEADERS = [
        'CustomerID', 'Name', 'Phone', 'MeterNo', 'Zone', 'Address',
        'ConnectionDate', 'OpeningReading', 'OpeningArrears', 'Status',
        'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate',
        'DisconnectedBy', 'DisconnectedNote',
    ];

    public const HELPER_HEADERS = ['FormLabel', 'FormLabel (used by Form + script — do not edit)'];

    public const FINANCIAL_SHEETS = ['Readings_Bills', 'Payments_Log', 'Connection_Fees', 'Connection_Fee_Payments_Log', 'Reconnections'];

    /** @return list<string> */
    public function availableFinancialWorksheets(string $path): array
    {
        try {
            $limits = new ReaderLimits;
            if (str_contains($path, "\0") || str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Invalid source.');
            }
            $size = @filesize($path);
            if ($size === false || $size < 1 || $size > $limits->fileBytes) {
                throw new RuntimeException('Invalid source size.');
            }
            $names = (new XlsxCustomerReader($limits))->worksheetNames($path);

            return array_values(array_intersect(self::FINANCIAL_SHEETS, $names));
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'upload' => 'The workbook worksheets could not be listed safely. Upload a valid XLSX workbook within the import limits.',
            ]);
        }
    }

    /** @return array{sheet:string,header_row:int,rows:list<array{row_number:int,cells:array<int,array{value:?string,type:string}>}>} */
    public function readFinancialWorksheet(string $path, string $sheetName): array
    {
        try {
            $limits = new ReaderLimits;
            if (! in_array($sheetName, self::FINANCIAL_SHEETS, true)
                || str_contains($path, "\0") || str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Invalid financial worksheet request.');
            }
            $size = @filesize($path);
            if ($size === false || $size < 1 || $size > $limits->fileBytes) {
                throw new RuntimeException('Invalid source size.');
            }

            return (new XlsxCustomerReader($limits))->readWorksheetCells($path, $sheetName);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'upload' => 'A financial worksheet could not be read safely. Check the selected worksheet and upload a valid XLSX workbook within the import limits.',
            ]);
        }
    }

    /** @return array{sheet:string,header_row:int,rows:list<array{row_number:int,values:array<string,?string>,types:array<string,string>}>} */
    public function read(string $path, string $extension): array
    {
        try {
            $limits = new ReaderLimits;

            if (str_contains($path, "\0") || str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Invalid source.');
            }

            $size = @filesize($path);
            if ($size === false || $size === 0 || $size > $limits->fileBytes) {
                throw new RuntimeException('Invalid source size.');
            }

            return match (strtolower($extension)) {
                'csv' => (new CsvCustomerReader($limits))->read($path),
                'xlsx' => (new XlsxCustomerReader($limits))->read($path),
                default => throw new RuntimeException('Unsupported source.'),
            };
        } catch (Throwable) {
            // Never expose source values, filenames, parser diagnostics, or filesystem paths.
            throw ValidationException::withMessages([
                'upload' => 'The customer file could not be read. Use a valid Customers CSV or XLSX template within the import limits.',
            ]);
        }
    }
}
