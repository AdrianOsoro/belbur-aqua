<?php

namespace App\Imports\Customers\Readers;

use RuntimeException;

final readonly class CsvCustomerReader
{
    public function __construct(private ReaderLimits $limits) {}

    /** @return array{sheet: string, header_row: int, rows: list<array{row_number: int, values: array<string, ?string>, types: array<string, string>}>} */
    public function read(string $path): array
    {
        $this->limits->memory->assertAvailable($this->limits->fileBytes * 2);
        $source = @file_get_contents($path, false, null, 0, $this->limits->fileBytes + 1);
        if ($source === false || strlen($source) > $this->limits->fileBytes || ! mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0")) {
            throw new RuntimeException('Invalid CSV encoding or size.');
        }
        if (str_starts_with($source, "\xEF\xBB\xBF")) {
            $source = substr($source, 3);
        }

        $rows = new CustomerRows($this->limits, csv: true);
        $fields = [];
        $value = '';
        $state = 'start';
        $line = $recordLine = 1;
        $length = strlen($source);
        $pending = false;

        for ($offset = 0; $offset < $length; $offset++) {
            $char = $source[$offset];
            $newline = $char === "\r" || $char === "\n";
            $pending = true;

            if ($newline) {
                $separator = $char;
                if ($char === "\r" && ($source[$offset + 1] ?? '') === "\n") {
                    $separator .= "\n";
                    $offset++;
                }
                if ($state === 'quoted') {
                    $value .= $separator;
                } else {
                    $this->field($fields, $value);
                    $rows->accept($recordLine, $fields);
                    $fields = [];
                    $value = '';
                    $state = 'start';
                    $pending = false;
                }
                $line++;
                $recordLine = $state === 'quoted' ? $recordLine : $line;
                // A final line terminator does not introduce another physical row.
                if ($line > $this->limits->scannedRows && $offset + 1 < $length) {
                    throw new RuntimeException('Scanned row limit exceeded.');
                }

                continue;
            }

            if ($state === 'quoted') {
                if ($char === '"') {
                    $state = 'closed';
                } else {
                    $value .= $char;
                }
            } elseif ($state === 'closed') {
                if ($char === '"') {
                    $value .= '"';
                    $state = 'quoted';
                } elseif ($char === ',') {
                    $this->field($fields, $value);
                    $value = '';
                    $state = 'start';
                } else {
                    throw new RuntimeException('Malformed CSV quoting.');
                }
            } elseif ($char === ',') {
                $this->field($fields, $value);
                $value = '';
                $state = 'start';
            } elseif ($char === '"') {
                if ($state !== 'start') {
                    throw new RuntimeException('Malformed CSV quoting.');
                }
                $state = 'quoted';
            } else {
                $value .= $char;
                $state = 'unquoted';
            }

            if (strlen($value) > $this->limits->cellChars * 4) {
                throw new RuntimeException('Cell limit exceeded.');
            }
        }

        if ($state === 'quoted') {
            throw new RuntimeException('Unclosed CSV field.');
        }
        if ($pending) {
            $this->field($fields, $value);
            $rows->accept($recordLine, $fields);
        }

        return $rows->result();
    }

    /** @param list<array{value: ?string, type: string}> $fields */
    private function field(array &$fields, string $value): void
    {
        $this->limits->checkText($value);
        if (count($fields) >= $this->limits->columns) {
            throw new RuntimeException('Column limit exceeded.');
        }
        $fields[] = [
            'value' => $value === '' ? null : $value,
            'type' => preg_match('/^\s*=/u', $value) === 1 ? 'formula' : 'text',
        ];
    }
}
