<?php

namespace App\Imports\Customers\Readers;

use Illuminate\Container\Container;
use RuntimeException;

final readonly class ReaderLimits
{
    /** @var positive-int */
    public int $fileBytes;

    public int $rows;

    public int $scannedRows;

    public int $columns;

    public int $zipEntries;

    public int $uncompressedBytes;

    public int $cellChars;

    public ReaderMemoryBudget $memory;

    public function __construct()
    {
        $this->memory = new ReaderMemoryBudget;
        $this->fileBytes = $this->setting('max_file_kb', 5120) * 1024;
        $this->rows = $this->setting('max_rows', 5000);
        $this->scannedRows = $this->setting('max_scanned_rows', 10000);
        $this->columns = $this->setting('max_columns', 32);
        $this->zipEntries = $this->setting('max_zip_entries', 512);
        $this->uncompressedBytes = $this->setting('max_uncompressed_bytes', 33554432);
        $this->cellChars = $this->setting('max_cell_chars', 4096);
    }

    public function checkText(string $value): void
    {
        if (strlen($value) > $this->cellChars * 4 || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $this->cellChars) {
            throw new RuntimeException('Cell limit exceeded.');
        }
    }

    /**
     * @param  positive-int  $default
     * @return positive-int
     */
    private function setting(string $name, int $default): int
    {
        $container = Container::getInstance();
        $value = $container->bound('config')
            ? $container->make('config')->get('customer-imports.'.$name, $default)
            : $default;

        return is_int($value) && $value > 0 ? $value : $default;
    }
}
