<?php

namespace App\Queries;

use App\Health\Check;
use App\Health\DataHealth;
use App\Health\DataHealthScanner;
use App\Models\DataHealthFinding;
use App\Models\DataHealthResult;
use App\Models\DataHealthRun;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads the latest data health scan for the report page, the dashboard and the menu, brought up to date with the
 * records first (at most once a minute), so a problem solved elsewhere is not still listed.
 *
 * @phpstan-type CheckSummary array{check: Check, count: int, open: int, acknowledged: int, new: int, error: string|null}
 * @phpstan-type Summary array{run: DataHealthRun|null, checks: array<string, CheckSummary>, openIssues: int, newIssues: int, urgentIssues: int, acknowledged: int, integrityFailures: int, failedChecks: int}
 */
final class DataHealthReport
{
    /** Cached for the minute after the stored scan was last brought up to date. */
    public const REFRESHED = 'data-health-refreshed';

    public function __construct(private DataHealth $health, private DataHealthScanner $scanner) {}

    /** @return Summary */
    public function summary(): array
    {
        if (Cache::add(self::REFRESHED, true, 60)) {
            $this->scanner->refresh();
        }
        $run = DataHealthRun::latestFinished();
        $checks = [];
        $totals = ['openIssues' => 0, 'newIssues' => 0, 'urgentIssues' => 0, 'acknowledged' => 0, 'integrityFailures' => 0, 'failedChecks' => 0];
        if ($run === null) {
            return ['run' => null, 'checks' => $checks] + $totals;
        }

        $results = DataHealthResult::query()->where('run_id', $run->id)->get()->keyBy('check_key');
        $marks = DB::table('data_health_findings as f')
            ->leftJoin('data_health_acknowledgements as a', fn (JoinClause $join) => $join->on('a.check_key', '=', 'f.check_key')->on('a.record_id', '=', 'f.record_id'))
            ->where('f.run_id', $run->id)->groupBy('f.check_key')->select('f.check_key')
            ->selectRaw('COUNT(a.id) AS acknowledged')
            ->selectRaw('COUNT(*) FILTER (WHERE a.id IS NULL AND f.first_seen_at >= ?) AS new', [$run->started_at])
            ->get()->keyBy('check_key');

        foreach ($this->health->all() as $key => $check) {
            $result = $results->get($key);
            $acknowledged = (int) ($marks->get($key)->acknowledged ?? 0);
            $count = $result->finding_count ?? 0;
            $summary = [
                'check' => $check, 'count' => $count, 'open' => max(0, $count - $acknowledged), 'acknowledged' => $acknowledged,
                'new' => (int) ($marks->get($key)->new ?? 0), 'error' => $result === null ? 'Not part of this scan.' : $result->error,
            ];
            $checks[$key] = $summary;
            $summary['error'] !== null && $totals['failedChecks']++;
            if ($check->audience() === Check::INTEGRITY) {
                $totals['integrityFailures'] += $summary['open'];

                continue;
            }
            $totals['openIssues'] += $summary['open'];
            $totals['newIssues'] += $summary['new'];
            $totals['acknowledged'] += $acknowledged;
            $check->severity() === Check::URGENT && $totals['urgentIssues'] += $summary['open'];
        }

        return ['run' => $run, 'checks' => $checks] + $totals;
    }

    /**
     * Stored findings of one check, new first (a ranked check: in its rank, as the scan saved them, most important
     * first), with any "marked as OK" decision.
     *
     * @return LengthAwarePaginator<int, object>
     */
    public function findings(DataHealthRun $run, string $key, bool $withAcknowledged = false, int $perPage = 25, string $pageName = 'findingsPage'): LengthAwarePaginator
    {
        $check = $this->health->get($key);
        $query = DataHealthFinding::query()->from('data_health_findings as f')
            ->leftJoin('data_health_acknowledgements as a', fn (JoinClause $join) => $join->on('a.check_key', '=', 'f.check_key')->on('a.record_id', '=', 'f.record_id'))
            ->leftJoin('users as u', 'u.id', '=', 'a.acknowledged_by')
            ->where('f.run_id', $run->id)->where('f.check_key', $check->key())
            ->select('f.*', 'a.reason as acknowledged_reason', 'a.created_at as acknowledged_at', 'u.name as acknowledged_by_name')
            // (The scanner saves findings in the check's order, so f.id is the rank.)
            ->when(! $check->ranked(), fn ($query) => $query->orderByDesc('f.first_seen_at'))->orderBy('f.id');
        if (! $withAcknowledged) {
            $query->whereNull('a.id');
        }

        return $query->toBase()->paginate($perPage, pageName: $pageName);
    }
}
