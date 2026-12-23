<?php

namespace Tests\Support;

use App\Imports\Customers\Readers\CustomerSourceReader;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/** Synthetic caller-supplied data only; never opens an existing application workbook. */
final class CustomerImportFixture
{
    /**
     * @param  array<array<array-key, mixed>>  $rows
     * @param  list<string>|null  $headers
     */
    public static function csv(array $rows, ?array $headers = null): UploadedFile
    {
        $headers ??= CustomerSourceReader::HEADERS;
        $path = self::temporaryPath();
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Could not create synthetic CSV.');
        }
        try {
            fputcsv($stream, $headers, ',', '"', '', "\n");
            foreach ($rows as $row) {
                fputcsv($stream, self::values($row, $headers), ',', '"', '', "\n");
            }
        } finally {
            fclose($stream);
        }

        return new UploadedFile($path, 'customers.csv', 'text/csv', null, true);
    }

    /**
     * @param  array<array<array-key, mixed>>  $rows
     * @param  list<string>|null  $headers
     */
    public static function xlsx(array $rows, ?array $headers = null): UploadedFile
    {
        $headers ??= CustomerSourceReader::HEADERS;
        $path = self::temporaryPath();
        $writer = new Writer;
        $writer->openToFile($path);
        try {
            $writer->getCurrentSheet()->setName('Customers');
            $writer->addRow(Row::fromValues($headers));
            foreach ($rows as $row) {
                $sheetRow = Row::fromValues(self::values($row, $headers));
                // (OpenSpout 5: rows and cells are read-only; a styled cell is a new cell.)
                $writer->addRow($sheetRow->withCells(array_map(fn (Cell $cell): Cell => $cell->getValue() instanceof DateTimeInterface
                    ? $cell->withStyle((new Style)->withFormat('yyyy-mm-dd hh:mm:ss')) : $cell, $sheetRow->cells)));
            }
        } finally {
            $writer->close();
        }

        return new UploadedFile($path, 'customers.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private static function temporaryPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'customer-import-fixture-');
        if ($path === false) {
            throw new RuntimeException('Could not allocate synthetic fixture.');
        }
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        return $path;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  list<string>  $headers
     * @return list<mixed>
     */
    private static function values(array $row, array $headers): array
    {
        if (array_is_list($row)) {
            return $row;
        }

        return array_map(static fn (string $header): mixed => $row[$header] ?? null, $headers);
    }
}
