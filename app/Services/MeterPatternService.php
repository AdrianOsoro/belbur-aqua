<?php

namespace App\Services;

use App\Queries\MeterHistoryExport;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Looks through every active meter's billing history with meter-patterns (belbur-aqua-rust), for swapped
 * digits, drops (its own, or against its zone), steady climbs and guessed readings, and keeps what it found in meter_pattern_findings for the data
 * health page (App\Health\Checks\Issues\MeterPatterns). Only reads the billing data.
 *
 * Optional: without the binary (config data-health.meter_patterns_binary) it does nothing and says so.
 */
final class MeterPatternService
{
    private const KINDS = ['swapped_digits', 'sustained_drop', 'steady_climb', 'fell_behind_zone', 'guessed_readings'];

    public function __construct(private readonly MeterHistoryExport $export) {}

    public function binary(): string
    {
        return (string) config('data-health.meter_patterns_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /** @return int|null findings kept, or null when meter-patterns is not installed */
    public function run(): ?int
    {
        if (! $this->installed()) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'meter-history-');
        try {
            $stream = $path === false ? false : fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Could not write the meter history for meter-patterns to a temporary file.');
            }
            $this->export->write($stream);
            fclose($stream);
            $result = Process::timeout(300)->run([$this->binary(), '--json', $path]);
        } finally {
            if ($path !== false) {
                @unlink($path);
            }
        }
        // Exit 1 means findings, not failure.
        $report = json_decode($result->output(), true);
        if (! in_array($result->exitCode(), [0, 1], true) || ! is_array($report) || ! is_array($report['findings'] ?? null)) {
            throw new RuntimeException('meter-patterns failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }

        return $this->keep(array_values($report['findings']));
    }

    /**
     * Replace what was found with this report's findings. Meters gone since the export are skipped.
     *
     * @param  list<mixed>  $findings
     */
    public function keep(array $findings): int
    {
        return DB::transaction(function () use ($findings) {
            DB::table('meter_pattern_findings')->delete();
            $now = BusinessDate::instant(BusinessDate::now());
            $kept = 0;
            foreach ($findings as $finding) {
                if (! is_array($finding) || ! in_array($finding['kind'] ?? null, self::KINDS, true)
                    || ! is_int($finding['installation_id'] ?? null) || ! is_int($finding['connection_id'] ?? null)
                    || ! is_string($finding['period'] ?? null) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $finding['period']) !== 1
                    || ! is_string($finding['detail'] ?? null)
                    // m³ a month it is about (0.2); none for guessed readings, or from 0.1.
                    || ! (($finding['water_at_stake'] ?? null) === null || ((is_int($finding['water_at_stake']) || is_float($finding['water_at_stake'])) && $finding['water_at_stake'] >= 0))) {
                    throw new RuntimeException('meter-patterns gave a finding this app cannot read.');
                }
                $exists = DB::table('meter_installations')->where('id', $finding['installation_id'])->where('connection_id', $finding['connection_id'])->exists();
                if (! $exists) {
                    continue;
                }
                DB::table('meter_pattern_findings')->insert([
                    'meter_installation_id' => $finding['installation_id'], 'connection_id' => $finding['connection_id'],
                    'kind' => $finding['kind'], 'billing_period' => $finding['period'], 'detail' => mb_substr($finding['detail'], 0, 2000),
                    'evidence' => json_encode($finding['evidence'] ?? new \stdClass, JSON_THROW_ON_ERROR), 'found_at' => $now,
                    'water_at_stake' => isset($finding['water_at_stake']) ? round((float) $finding['water_at_stake'], 1) : null,
                ]);
                $kept++;
            }

            return $kept;
        });
    }
}
