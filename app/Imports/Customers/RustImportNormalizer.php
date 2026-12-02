<?php

namespace App\Imports\Customers;

use App\Support\BusinessDate;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The Rust port of CustomerImportNormalizer (belbur-aqua-rust's customer-import-normalizer), run once for a
 * whole import: rows go in as JSON lines, results come back one per line, in the PHP shape. Tested there
 * against 7,829 of the PHP class's own answers.
 */
final class RustImportNormalizer implements NormalizesImportRows
{
    public function __construct(private string $binary, private int $timeoutSeconds = 120) {}

    public function installed(): bool
    {
        return is_file($this->binary) && is_executable($this->binary);
    }

    public function normalizeAll(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        if (! $this->installed()) {
            throw new RuntimeException("The Rust import normalizer is not installed at {$this->binary}.");
        }
        $input = '';
        foreach ($rows as $row) {
            // Not every source cell can travel as JSON (text that is not UTF-8): the PHP normalizer then decides.
            $input .= json_encode(['values' => (object) $row['values'], 'types' => (object) $row['types']], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
        }
        $result = Process::timeout($this->timeoutSeconds)->input($input)
            ->run([$this->binary, '--today', BusinessDate::today()->toDateString()]);
        if (! $result->successful()) {
            throw new RuntimeException('The Rust import normalizer failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }
        $lines = preg_split('/\R/', trim($result->output())) ?: [];
        if (count($lines) !== count($rows)) {
            throw new RuntimeException('The Rust import normalizer answered '.count($lines).' rows for '.count($rows).'.');
        }

        /** @var list<array{normalized: array<string, ?string>, issues: list<array{code: string, field: string, message: string, severity: string}>}> */
        return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }
}
