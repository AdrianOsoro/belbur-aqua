<?php

namespace App\Imports\Customers\Readers;

use RuntimeException;

/** Collects bounded, typed worksheet cells without assigning accounting meaning. */
final class RawWorksheetRows
{
    /** @var list<array{row_number:int,cells:array<int,array{value:?string,type:string}>}> */
    private array $rows = [];

    private int $headerRow = 0;

    public function __construct(private readonly ReaderLimits $limits) {}

    /** @param array<int,array{value:?string,type:string}> $cells */
    public function accept(int $number, array $cells): void
    {
        if ($number < 1 || $number > $this->limits->scannedRows || count($cells) > $this->limits->columns) {
            throw new RuntimeException('Worksheet row limit exceeded.');
        }
        $this->headerRow = $this->headerRow === 0 ? $number : $this->headerRow;
        $hasContent = false;
        foreach ($cells as $cell) {
            if (($cell['value'] ?? null) !== null || in_array($cell['type'], ['formula', 'error'], true)) {
                $hasContent = true;
                break;
            }
        }
        if (! $hasContent) {
            return;
        }
        if (count($this->rows) >= $this->limits->rows) {
            throw new RuntimeException('Worksheet row limit exceeded.');
        }
        $this->limits->memory->assertAvailable(65536);
        $this->rows[] = ['row_number' => $number, 'cells' => $cells];
    }

    /** @return array{sheet:string,header_row:int,rows:list<array{row_number:int,cells:array<int,array{value:?string,type:string}>}>} */
    public function result(string $sheet): array
    {
        if ($this->headerRow === 0) {
            throw new RuntimeException('Worksheet is empty.');
        }

        return ['sheet' => $sheet, 'header_row' => $this->headerRow, 'rows' => $this->rows];
    }
}
