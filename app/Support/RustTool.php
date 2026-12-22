<?php

namespace App\Support;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Runs one of the report tools from belbur-aqua-rust the way their contract says (belbur-aqua-rust's AGENTS.md):
 * the export goes in as a file or on stdin, the report comes back as JSON on stdout, and exit 0 means nothing
 * to report, 1 something found (not a failure), anything else a failure with the reason on stderr.
 *
 * Each tool's service still checks every field of the report before keeping anything: this only runs the
 * program. (Eight services each had their own copy of this, and the copies had drifted: one accepted only exit 0.)
 * The tools with their own protocol (statement-reader, statement-reconciler, the import normaliser, report-xlsx)
 * run themselves.
 */
final class RustTool
{
    public function __construct(public readonly string $name, public readonly string $binary) {}

    /** The tool at the binary its config entry names. */
    public static function configured(string $name, string $configKey): self
    {
        return new self($name, (string) config($configKey));
    }

    public function installed(): bool
    {
        return is_file($this->binary) && is_executable($this->binary);
    }

    /**
     * The report for an export written to a temporary file by $write. The file is removed afterwards, whatever
     * happened: some exports carry names and phone numbers (fuzzy-match) and must never be left behind.
     *
     * @param  callable(resource): mixed  $write  (what it returns is not used)
     * @return array<mixed>
     */
    public function reportOnFile(callable $write, int $timeoutSeconds): array
    {
        return $this->decoded($this->runOnFile($write, $timeoutSeconds), strict: true);
    }

    /**
     * The report for an export sent on stdin.
     *
     * @param  array<mixed>  $export
     * @return array<mixed>
     */
    public function reportOnInput(array $export, int $timeoutSeconds): array
    {
        return $this->decoded($this->runOnInput($export, $timeoutSeconds), strict: true);
    }

    /**
     * As reportOnInput, but output that is not a JSON object comes back as null for the caller to refuse in its own
     * words (bill-review says the report could not be read and keeps the last one). A failed exit still throws.
     *
     * @param  array<mixed>  $export
     * @return array<mixed>|null
     */
    public function reportOrNullOnInput(array $export, int $timeoutSeconds): ?array
    {
        return $this->decoded($this->runOnInput($export, $timeoutSeconds), strict: false);
    }

    /** @param callable(resource): mixed $write */
    private function runOnFile(callable $write, int $timeoutSeconds): ProcessResult
    {
        $path = tempnam(sys_get_temp_dir(), $this->name.'-');
        try {
            $stream = $path === false ? false : fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException("Could not write the export for {$this->name} to a temporary file.");
            }
            try {
                $write($stream);
            } finally {
                fclose($stream);
            }

            return Process::timeout($timeoutSeconds)->run([$this->binary, '--json', $path]);
        } finally {
            if ($path !== false) {
                @unlink($path);
            }
        }
    }

    /** @param array<mixed> $export */
    private function runOnInput(array $export, int $timeoutSeconds): ProcessResult
    {
        return Process::timeout($timeoutSeconds)->input(json_encode($export, JSON_THROW_ON_ERROR))->run([$this->binary, '--json', '-']);
    }

    /** @return ($strict is true ? array<mixed> : array<mixed>|null) */
    private function decoded(ProcessResult $result, bool $strict): ?array
    {
        // Exit 1 means something was found, not a failure.
        $report = in_array($result->exitCode(), [0, 1], true) ? json_decode($result->output(), true) : null;
        if (! in_array($result->exitCode(), [0, 1], true) || ($strict && ! is_array($report))) {
            throw new RuntimeException("{$this->name} failed (exit {$result->exitCode()}): ".mb_substr(trim($result->errorOutput()), 0, 500));
        }

        return is_array($report) ? $report : null;
    }
}
