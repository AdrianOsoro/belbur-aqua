<?php

namespace App\Imports\Customers\Readers;

use RuntimeException;

final class CustomerRows
{
    /** @var array<int, string> */
    private array $headers = [];

    private int $headerRow = 0;

    private int $headerWidth = 0;

    /** @var list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}> */
    private array $rows = [];

    public function __construct(private readonly ReaderLimits $limits, private readonly bool $csv = false) {}

    /** @param array<int, array{value: ?string, type: string}> $cells */
    public function accept(int $number, array $cells): void
    {
        if ($number < 1 || $number > $this->limits->scannedRows || count($cells) > $this->limits->columns) {
            throw new RuntimeException('Row limit exceeded.');
        }

        if ($this->headerRow === 0) {
            if ($number === 1 && $this->containsHeader($cells)) {
                $this->setHeaders($number, $cells);
            } elseif ($number === 3) {
                $this->setHeaders($number, $cells);
            } elseif ($number > 3) {
                throw new RuntimeException('Missing headers.');
            }

            return;
        }

        $hasData = false;
        foreach ($cells as $index => $cell) {
            $populated = trim($cell['value'] ?? '') !== '' || in_array($cell['type'], ['formula', 'error'], true);
            if (! $populated) {
                continue;
            }
            if (! isset($this->headers[$index])) {
                throw new RuntimeException('Data without a header.');
            }
            if ($this->headers[$index] !== 'FormLabel') {
                $hasData = true;
            }
        }

        if (! $hasData) {
            return;
        }
        if ($this->csv && count($cells) !== $this->headerWidth) {
            throw new RuntimeException('Ragged CSV row.');
        }
        if (count($this->rows) >= $this->limits->rows) {
            throw new RuntimeException('Customer row limit exceeded.');
        }

        $this->limits->memory->assertAvailable(65536);
        $values = $types = [];
        foreach ($this->headers as $index => $header) {
            if ($header === 'FormLabel') {
                continue;
            }
            $values[$header] = $cells[$index]['value'] ?? null;
            $types[$header] = $cells[$index]['type'] ?? 'text';
        }
        $this->rows[] = ['row_number' => $number, 'values' => $values, 'types' => $types];
    }

    /** @return array{sheet: string, header_row: int, rows: list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}>} */
    public function result(): array
    {
        if ($this->headerRow === 0) {
            throw new RuntimeException('Missing headers.');
        }

        return ['sheet' => 'Customers', 'header_row' => $this->headerRow, 'rows' => $this->rows];
    }

    /** @param array<int, array{value: ?string, type: string}> $cells */
    private function containsHeader(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (in_array(trim($cell['value'] ?? ''), [...CustomerSourceReader::HEADERS, ...CustomerSourceReader::HELPER_HEADERS], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array{value: ?string, type: string}> $cells */
    private function setHeaders(int $number, array $cells): void
    {
        $this->headerWidth = $cells === [] ? 0 : max(array_keys($cells)) + 1;
        $lastHeader = -1;
        foreach ($cells as $index => $cell) {
            if ($cell['type'] !== 'text') {
                throw new RuntimeException('Non-text header.');
            }
            if (trim($cell['value'] ?? '') !== '') {
                $lastHeader = max($lastHeader, $index);
            }
        }
        for ($index = 0; $index <= $lastHeader; $index++) {
            $cell = $cells[$index] ?? ['value' => null, 'type' => 'text'];
            $header = trim($cell['value'] ?? '');
            if (in_array($header, CustomerSourceReader::HELPER_HEADERS, true)) {
                $header = 'FormLabel';
            }
            if (! in_array($header, [...CustomerSourceReader::HEADERS, 'FormLabel'], true) || in_array($header, $this->headers, true)) {
                throw new RuntimeException('Invalid headers.');
            }
            $this->headers[$index] = $header;
        }
        if (! in_array('CustomerID', $this->headers, true) || ! in_array('Name', $this->headers, true)) {
            throw new RuntimeException('Required headers missing.');
        }
        $this->headerRow = $number;
    }
}
