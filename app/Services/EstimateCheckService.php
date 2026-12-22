<?php

namespace App\Services;

use App\Queries\EstimateCheckExport;
use App\Support\BusinessDate;
use App\Support\RustTool;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Has estimate-checker (belbur-aqua-rust) work every estimated reading out again from the meter's history, nightly,
 * and keeps what it found in estimate_check_findings for the data health page (Integrity\EstimateCheckerFindings).
 * Only reads the billing data: it changes no reading and no bill.
 *
 * The choosing of what an estimate averages (the premises through changes of owner, runs of estimates and the bill
 * that settled them, days the water was off, the zone's month) is where estimates have gone wrong before; this is
 * a second, independent working of exactly that.
 *
 * Optional: without the binary (config billing.estimate_checker_binary) it does nothing and says so.
 */
final class EstimateCheckService
{
    public const KINDS = ['different', 'refused'];

    public function __construct(private readonly EstimateCheckExport $export) {}

    public function binary(): string
    {
        return $this->tool()->binary;
    }

    public function installed(): bool
    {
        return $this->tool()->installed();
    }

    private function tool(): RustTool
    {
        return RustTool::configured('estimate-checker', 'billing.estimate_checker_binary');
    }

    /** @return array{checked: int, found: int, skipped: int}|null null when estimate-checker is not installed */
    public function run(): ?array
    {
        if (! $this->installed()) {
            return null;
        }
        $report = $this->tool()->reportOnFile(fn ($stream) => $this->export->write($stream), 600);

        return $this->keep($report);
    }

    /**
     * Replace what was found with this report's findings. Every field is checked first: a report this app cannot
     * read is refused whole and the last good findings stay. Estimates gone since the export are skipped.
     *
     * @param  array<mixed>  $report
     * @return array{checked: int, found: int, skipped: int}
     */
    public function keep(array $report): array
    {
        $refuse = fn (string $why) => throw new RuntimeException('estimate-checker gave a report this app cannot read: '.$why.'.');
        if (($report['format'] ?? null) !== EstimateCheckExport::FORMAT) {
            $refuse('format '.json_encode($report['format'] ?? null));
        }
        if (! is_int($report['checked'] ?? null) || $report['checked'] < 0 || ! is_array($report['findings'] ?? null) || ! array_is_list($report['findings'])
            || ! is_array($report['skipped'] ?? null) || ! array_is_list($report['skipped'])) {
            $refuse('totals');
        }
        $skipped = 0;
        foreach ($report['skipped'] as $entry) {
            is_array($entry) && is_string($entry['reason'] ?? null) && is_int($entry['count'] ?? null) && $entry['count'] >= 0 || $refuse('skipped');
            $skipped += $entry['count'];
        }
        $reading = fn (mixed $value): bool => is_string($value) && preg_match('/\A\d{1,8}\.\d{4}\z/', $value) === 1;
        $rows = [];
        foreach ($report['findings'] as $i => $f) {
            $where = 'finding '.($i + 1);
            if (! is_array($f) || ! is_int($f['reading_id'] ?? null) || ! is_int($f['bill_id'] ?? null) || ! in_array($f['kind'] ?? null, self::KINDS, true)
                || ! $reading($f['app'] ?? null) || ! is_string($f['detail'] ?? null) || trim($f['detail']) === ''
                || ($f['kind'] === 'different' ? ! $reading($f['checker'] ?? null) || $f['checker'] === $f['app'] : ($f['checker'] ?? null) !== null)
                || isset($rows[$f['reading_id']])) {
                $refuse($where);
            }
            $rows[$f['reading_id']] = ['meter_reading_id' => $f['reading_id'], 'bill_id' => $f['bill_id'], 'kind' => $f['kind'],
                'app_value' => $f['app'], 'checker_value' => $f['checker'] ?? null, 'detail' => mb_substr($f['detail'], 0, 2000)];
        }
        count($rows) <= $report['checked'] || $refuse('more findings than estimates checked');

        return DB::transaction(function () use ($rows, $report, $skipped) {
            DB::table('estimate_check_findings')->delete();
            // Only estimates still as they were: one corrected or reversed since the export is left out.
            $current = DB::table('meter_readings as r')->join('bills as b', 'b.meter_reading_id', '=', 'r.id')
                ->whereIn('r.id', array_keys($rows))->where('r.is_estimated', true)
                ->get(['r.id', 'r.reading_value', 'b.id as bill_id'])->keyBy('id');
            $now = BusinessDate::instant(BusinessDate::now());
            $kept = 0;
            foreach ($rows as $id => $row) {
                $live = $current->get($id);
                if ($live === null || (int) $live->bill_id !== $row['bill_id'] || (string) $live->reading_value !== $row['app_value']) {
                    continue;
                }
                DB::table('estimate_check_findings')->insert($row + ['found_at' => $now]);
                $kept++;
            }

            return ['checked' => $report['checked'], 'found' => $kept, 'skipped' => $skipped];
        });
    }
}
