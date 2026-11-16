<?php

namespace App\Imports\Customers\Readers;

use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class CustomerSourceReader
{
    public const HEADERS = [
        'CustomerID', 'Name', 'Phone', 'MeterNo', 'Zone', 'Address',
        'ConnectionDate', 'OpeningReading', 'OpeningReadingDate', 'OpeningArrears', 'Status',
        'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate',
        'DisconnectedBy', 'DisconnectedNote',
    ];

    public const HELPER_HEADERS = ['FormLabel', 'FormLabel (used by Form + script — do not edit)'];

    /**
     * @return array{sheet: string, header_row: int, rows: list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}>}
     */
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
