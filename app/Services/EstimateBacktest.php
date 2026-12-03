<?php

namespace App\Services;

use App\Models\Connection;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Replay one billing round using the real preview service. Temporary PostgreSQL views shadow its normal
 * tables on this connection only. Rolling back removes the views even if the preview throws.
 *
 * @phpstan-import-type Adjustment from ZoneAdjustment
 *
 * @phpstan-type Sample array{reference:string,zone:string,actual:string,estimate:string,error:string,absolute:string}
 */
final class EstimateBacktest
{
    /** @return array{samples:list<Sample>,skipped:array<string,int>} */
    public function run(CarbonImmutable $month): array
    {
        DB::beginTransaction();
        try {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $cases = DB::table('meter_readings as r')
                ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
                ->join('bills as b', 'b.meter_reading_id', '=', 'r.id')
                ->where('r.reading_purpose', 'BILLING')->where('r.is_estimated', false)
                ->where('r.billing_period', $month->startOfMonth()->toDateString())->where('b.status', '<>', 'VOID')
                ->orderBy('r.id')->get(['r.id', 'r.reading_date', 'r.created_at', 'r.reading_value', 'i.connection_id', 'r.meter_installation_id']);

            $this->historicalViews();
            $roundEnd = ReadingRound::doneFrom($month)->subDay()->endOfDay();
            $samples = $skipped = [];
            foreach ($cases as $case) {
                $day = CarbonImmutable::parse((string) $case->reading_date, BusinessDate::timezone());
                $recorded = CarbonImmutable::parse((string) $case->created_at, 'UTC');
                if ($recorded->lessThan($day->startOfDay())) {
                    // A replaced estimate can retain the original estimate's creation timestamp.
                    $reason = 'Original capture time unavailable for the actual reading.';
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;

                    continue;
                }
                $cutoff = $recorded->min($day->endOfDay())->utc();
                DB::table('estimate_backtest_case')->delete();
                $readingDay = ['day' => $day->toDateString(), 'cutoff' => $cutoff->format('Y-m-d H:i:s.u'), 'peers' => false];
                DB::table('estimate_backtest_case')->insert($readingDay + ['id' => $case->id, 'period' => $month->startOfMonth()->toDateString()]);
                $connection = Connection::find((int) $case->connection_id);
                if ($connection === null) {
                    $reason = 'Connection history unavailable on the reading day.';
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;

                    continue;
                }
                $round = $this->roundAdjustment($connection->zone, $month, $roundEnd, $readingDay);
                $estimator = app()->makeWith(EstimationService::class, ['zones' => ZoneAdjustment::pinned($round['adjustment'])]);
                $reason = null;
                if ($round['edited'] || $this->uncertainHistory($connection, $estimator)) {
                    $reason = 'A later edit or zone merge prevents a reliable historical comparison.';
                } else {
                    $preview = CarbonImmutable::withTestNow($cutoff, fn () => $estimator->preview($connection, $month));
                    if (isset($preview['error'])) {
                        $reason = $preview['error'];
                    } elseif ($preview['installation']->id !== (int) $case->meter_installation_id) {
                        $reason = 'The preview selected a different meter installation.';
                    } else {
                        $error = Decimal::subtract($preview['value'], (string) $case->reading_value, 4);
                        $samples[] = ['reference' => (string) $connection->connection_number, 'zone' => (string) ($connection->zone ?? 'No zone'),
                            'actual' => (string) $case->reading_value, 'estimate' => $preview['value'], 'error' => $error, 'absolute' => ltrim($error, '-')];
                    }
                }
                if ($reason !== null) {
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                }
            }

            return ['samples' => $samples, 'skipped' => $skipped];
        } finally {
            DB::rollBack();
        }
    }

    private function historicalViews(): void
    {
        $schema = DB::connection()->getQueryGrammar()->wrap((string) DB::scalar('SELECT current_schema()'));
        DB::statement('CREATE TEMP TABLE estimate_backtest_case (id bigint, period date, day date, cutoff timestamp, peers boolean) ON COMMIT DROP');
        // Restore the first recorded before-value after the cutoff for each changed field.
        foreach (['connections' => 'Connection', 'meter_installations' => 'MeterInstallation'] as $table => $type) {
            $effective = $table === 'meter_installations' ? ' AND prior.installed_at <= h.day' : '';
            DB::statement("CREATE TEMP VIEW $table AS SELECT prior.* FROM $schema.$table t CROSS JOIN estimate_backtest_case h
                CROSS JOIN LATERAL jsonb_populate_record(t, COALESCE((
                    SELECT jsonb_object_agg(field, old_value) FROM (
                        SELECT DISTINCT ON (field) field, change->0 AS old_value
                        FROM $schema.activity_log a CROSS JOIN LATERAL jsonb_each(a.changes) e(field, change)
                        WHERE a.subject_type = '$type' AND a.subject_id = t.id::text AND a.action = 'updated' AND a.created_at > h.cutoff
                        ORDER BY field, a.created_at, a.id
                    ) changes
                ), '{}'::jsonb)) prior
                WHERE t.created_at <= h.cutoff $effective");
        }
        DB::statement("CREATE TEMP VIEW meter_readings AS SELECT r.* FROM $schema.meter_readings r CROSS JOIN estimate_backtest_case h
            WHERE r.id <> h.id AND r.reading_date <= h.day AND (r.billing_period IS NULL OR r.billing_period <= h.period)
            AND (r.created_at < h.cutoff OR (r.created_at = h.cutoff AND (h.peers OR r.id < h.id)))");
        DB::statement("CREATE TEMP VIEW bills AS SELECT b.* FROM $schema.bills b JOIN meter_readings r ON r.id = b.meter_reading_id
            CROSS JOIN estimate_backtest_case h WHERE b.created_at <= h.cutoff AND b.billing_period <= h.period");
        DB::statement("CREATE TEMP VIEW connection_status_events AS SELECT e.* FROM $schema.connection_status_events e CROSS JOIN estimate_backtest_case h
            WHERE e.effective_date <= h.day AND e.created_at <= (h.cutoff AT TIME ZONE 'UTC')");
        // A replaced estimate can change both its date and its actual/estimated flag. Some old edits have
        // no complete before-image. Skip affected samples instead of silently training on corrected history.
        DB::statement("CREATE TEMP VIEW estimate_backtest_edited AS
            SELECT r.id, r.meter_installation_id, r.billing_period
            FROM $schema.meter_readings r CROSS JOIN estimate_backtest_case h
            WHERE r.id <> h.id AND r.reading_purpose = 'BILLING' AND r.billing_period <= h.period
            AND (r.created_at < h.cutoff OR (r.created_at = h.cutoff AND (h.peers OR r.id < h.id)))
            AND (r.updated_at > h.cutoff OR EXISTS (
                SELECT 1 FROM $schema.bills b JOIN $schema.bill_revisions v ON v.bill_id = b.id
                WHERE b.meter_reading_id = r.id AND v.created_at > h.cutoff))");
    }

    private function uncertainHistory(Connection $connection, EstimationService $estimator): bool
    {
        // Zone merges move connections in bulk; the per-connection history does not retain the old membership.
        $merged = DB::table('activity_log as a')->crossJoin('estimate_backtest_case as h')
            ->where('a.subject_type', 'Zone')->where('a.action', 'merged')->whereColumn('a.created_at', '>', 'h.cutoff')
            ->whereRaw("a.changes->'zone'->>1 = ?", [$connection->zone])->exists();

        return $merged || DB::table('estimate_backtest_edited')->crossJoin('estimate_backtest_case as h')
            ->whereColumn('billing_period', '<', 'h.period')
            ->whereIntegerInRaw('meter_installation_id', $estimator->premises($connection))->exists();
    }

    /**
     * @param  array{day:string,cutoff:string,peers:bool}  $readingDay
     * @return array{adjustment:Adjustment|null,edited:bool}
     */
    private function roundAdjustment(?string $zone, CarbonImmutable $month, CarbonImmutable $end, array $readingDay): array
    {
        // Bulk estimation opens after the reading round. A later peer in this round was available then,
        // while the held-out actual and every later billing month must stay out of the calculation.
        $context = DB::table('estimate_backtest_case');
        $context->update(['day' => $end->toDateString(), 'cutoff' => $end->utc()->format('Y-m-d H:i:s.u'), 'peers' => true]);
        $round = (new ZoneAdjustment)->replay($zone, $month);
        $edited = $round['readings'] !== [] && DB::table('estimate_backtest_edited')->whereIntegerInRaw('id', $round['readings'])->exists();
        $context->update($readingDay);

        return ['adjustment' => $round['adjustment'], 'edited' => $edited];
    }
}
