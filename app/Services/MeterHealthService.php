<?php

namespace App\Services;

use App\Queries\MeterHealthExport;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Scores every installed meter with meter-health (belbur-aqua-rust): 0–100, higher means replace sooner, with the
 * reasons, for Water network → Meters to replace first and the yearly meter budget. Keeps the scores in
 * meter_health_scores. Only reads the rest of the data.
 *
 * Optional: without the binary (config data-health.meter_health_binary) it does nothing and says so.
 */
final class MeterHealthService
{
    public const KINDS = ['age', 'reported_faulty', 'could_not_be_read', 'stuck', 'fell_against_zone', 'swapped_digit_questions', 'jobs'];

    public const BANDS = ['replace_first' => 'Replace first', 'plan' => 'Plan to replace', 'watch' => 'Keep an eye on', 'none' => 'No reason found'];

    public function __construct(private readonly MeterHealthExport $export) {}

    public function binary(): string
    {
        return (string) config('data-health.meter_health_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /** @return array{scored: int, replace_first: int}|null or null when meter-health is not installed */
    public function run(): ?array
    {
        if (! $this->installed()) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'meter-health-');
        try {
            $stream = $path === false ? false : fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Could not write the meter export for meter-health to a temporary file.');
            }
            $this->export->write($stream);
            fclose($stream);
            $result = Process::timeout(300)->run([$this->binary(), '--json', $path]);
        } finally {
            if ($path !== false) {
                @unlink($path);
            }
        }
        // Exit 1 means some meter has a reason to look at it, not failure.
        $report = json_decode($result->output(), true);
        if (! in_array($result->exitCode(), [0, 1], true) || ! is_array($report) || ! is_array($report['meters'] ?? null)) {
            throw new RuntimeException('meter-health failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }

        return $this->keep(array_values($report['meters']));
    }

    /**
     * Replace the scores with this report's. Meters taken off since the export are skipped. A report this app
     * cannot read changes nothing.
     *
     * @param  list<mixed>  $meters
     * @return array{scored: int, replace_first: int}
     */
    public function keep(array $meters): array
    {
        $rows = [];
        $now = BusinessDate::instant(BusinessDate::now());
        foreach ($meters as $meter) {
            $rows[] = self::row($meter) + ['assessed_at' => $now];
        }

        return DB::transaction(function () use ($rows) {
            DB::table('meter_health_scores')->delete();
            $current = DB::table('meter_installations')->whereNull('removed_at')->whereIn('id', array_column($rows, 'meter_installation_id'))
                ->get(['id', 'connection_id', 'meter_id'])->keyBy('id');
            $kept = array_values(array_filter($rows, fn (array $row): bool => ($live = $current->get($row['meter_installation_id'])) !== null
                && (int) $live->connection_id === $row['connection_id'] && (int) $live->meter_id === $row['meter_id']));
            foreach (array_chunk($kept, 500) as $chunk) {
                DB::table('meter_health_scores')->insert($chunk);
            }

            return ['scored' => count($kept), 'replace_first' => count(array_filter($kept, fn (array $row): bool => $row['band'] === 'replace_first'))];
        });
    }

    /** @return array<string, mixed> one meter as stored, or a RuntimeException when it is not what meter-health 0.1 writes */
    private static function row(mixed $meter): array
    {
        $date = fn (mixed $value): bool => $value === null || (is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1);
        $ok = is_array($meter)
            && is_int($meter['installation_id'] ?? null) && is_int($meter['connection_id'] ?? null) && is_int($meter['meter_id'] ?? null)
            && is_int($meter['rank'] ?? null) && $meter['rank'] >= 1
            && is_int($meter['score'] ?? null) && $meter['score'] >= 0 && $meter['score'] <= 100
            && is_string($meter['band'] ?? null) && array_key_exists($meter['band'], self::BANDS)
            && is_int($meter['months_of_bills'] ?? null) && $meter['months_of_bills'] >= 0
            && $date($meter['history_from'] ?? null) && $date($meter['history_to'] ?? null)
            && (is_int($meter['age_years'] ?? null) || is_float($meter['age_years'] ?? null)) && $meter['age_years'] >= 0 && $meter['age_years'] < 1000
            && (($meter['zone'] ?? null) === null || is_string($meter['zone']))
            && is_array($meter['reasons'] ?? null) && array_is_list($meter['reasons']);
        foreach ($ok ? $meter['reasons'] : [] as $reason) {
            $ok = $ok && is_array($reason) && in_array($reason['kind'] ?? null, self::KINDS, true)
                && is_int($reason['points'] ?? null) && $reason['points'] > 0 && is_string($reason['detail'] ?? null);
        }
        if (! $ok) {
            throw new RuntimeException('meter-health gave a meter this app cannot read.');
        }

        return [
            'meter_installation_id' => $meter['installation_id'], 'connection_id' => $meter['connection_id'], 'meter_id' => $meter['meter_id'],
            'zone' => $meter['zone'] === null ? null : mb_substr($meter['zone'], 0, 100), 'rank' => $meter['rank'], 'score' => $meter['score'],
            'band' => $meter['band'], 'months_of_bills' => min($meter['months_of_bills'], 32767),
            'history_from' => $meter['history_from'], 'history_to' => $meter['history_to'], 'age_years' => round((float) $meter['age_years'], 1),
            'reasons' => json_encode(array_map(fn (array $r): array => ['kind' => $r['kind'], 'points' => $r['points'], 'detail' => mb_substr($r['detail'], 0, 2000)], $meter['reasons']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
    }
}
