<?php

namespace App\Mpesa;

use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Reads a statement with the Rust port of StatementReader (rust/statement-reader), run as a separate
 * program. It answers in the same shape as StatementReader, so callers cannot tell them apart.
 *
 * Exit 0 is the statement as JSON, exit 2 is a message for the person who uploaded the file, and
 * anything else means the program itself failed (missing, not executable, crashed).
 */
final class RustStatementReader implements ReadsStatements
{
    public function __construct(private string $binary, private int $timeoutSeconds = 30) {}

    public function read(string $path, int $maxRows): array
    {
        if (! is_file($this->binary) || ! is_executable($this->binary)) {
            throw new RuntimeException("The Rust statement reader is not built at {$this->binary}: run `cargo build --release` in rust/statement-reader.");
        }
        $zone = BusinessDate::timezone();
        $result = Process::timeout($this->timeoutSeconds)
            ->run([$this->binary, '--max-rows', (string) $maxRows, '--timezone', $zone, $path]);

        $output = json_decode($result->output(), true);
        if ($result->exitCode() === 2 && is_array($output) && is_string($output['error'] ?? null)) {
            throw ValidationException::withMessages(['statement' => $output['error']]);
        }
        if (! $result->successful() || ! is_array($output)) {
            throw new RuntimeException('The Rust statement reader failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }

        /** @var array{columns: array<string, string>, rows: list<array<string, mixed>>, skipped: array<string, int>, reversals: list<array{row: int, receipt: string, amount: string|null}>} $output */
        $output['rows'] = array_map(function (array $row) use ($zone): array {
            $row['paid_at'] = CarbonImmutable::parse((string) $row['paid_at'])->setTimezone($zone);

            return $row;
        }, $output['rows']);

        /** @phpstan-ignore return.type (the shape is checked against StatementReader by StatementReaderParityTest) */
        return $output;
    }
}
