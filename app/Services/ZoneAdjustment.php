<?php

namespace App\Services;

use App\Enums\BillStatus;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * How this month's water use in a zone compares with usual, for estimates (EstimationService): an unread meter's
 * own average is adjusted by it. Owner's choice (3 Dec 2026), as bills only go back to July 2026 and "the same
 * month last year" is not there yet: a dry month that put a zone's read meters 15% up was estimated at the plain
 * average, and the difference only came back with the next actual reading.
 *
 * The meters read (actual readings) in the zone this month, each against its own usual use (its last actual bills
 * before this month, a month's worth each); the MEDIAN of those ratios, so one leak or one empty house does not
 * move a zone. None with fewer than billing.estimation.zone_min_meters read; capped at ±zone_max_change percent.
 */
final class ZoneAdjustment
{
    /** @var array<string, array{factor: float, meters: int}|null> per zone and month, for a whole Estimate all */
    private array $known = [];

    /** @return array{factor: float, meters: int}|null null: no adjustment (switched off, no zone, too few read) */
    public function for(?string $zone, CarbonInterface $month): ?array
    {
        if ($zone === null || $zone === '' || ! (bool) config('billing.estimation.zone_adjustment', true)) {
            return null;
        }
        $period = $month->copy()->startOfMonth()->toDateString();

        return $this->known[$zone.'|'.$period] ??= $this->work($zone, $period);
    }

    /** @return array{factor: float, meters: int}|null */
    private function work(string $zone, string $period): ?array
    {
        $history = max(1, (int) config('billing.estimation.history_bills', 3));
        // (A bill covering missed months counts a month's worth: its use over its months.)
        $rows = DB::select(<<<'SQL'
            WITH read_now AS (
                SELECT r.meter_installation_id AS id, b.consumption / GREATEST(b.months_covered, 1) AS used
                FROM bills b
                JOIN meter_readings r ON r.id = b.meter_reading_id
                JOIN connections c ON c.id = b.connection_id
                WHERE c.zone = ? AND b.billing_period = ? AND r.is_estimated = false AND b.status <> ?
            ), earlier AS (
                SELECT r.meter_installation_id AS id, b.consumption / GREATEST(b.months_covered, 1) AS used,
                    ROW_NUMBER() OVER (PARTITION BY r.meter_installation_id ORDER BY b.billing_period DESC, b.id DESC) AS position
                FROM bills b
                JOIN meter_readings r ON r.id = b.meter_reading_id
                WHERE r.meter_installation_id IN (SELECT id FROM read_now)
                    AND b.billing_period < ? AND r.is_estimated = false AND b.status <> ?
            ), usual AS (
                SELECT id, AVG(used) AS used FROM earlier WHERE position <= ? GROUP BY id
            )
            SELECT read_now.used AS now, usual.used AS usual
            FROM read_now JOIN usual ON usual.id = read_now.id
            WHERE usual.used > 0
            SQL, [$zone, $period, BillStatus::Void->value, $period, BillStatus::Void->value, $history]);

        if (count($rows) < max(1, (int) config('billing.estimation.zone_min_meters', 10))) {
            return null;
        }
        $ratios = [];
        foreach ($rows as $row) {
            /** @var \stdClass $row */
            $ratios[] = (float) $row->now / (float) $row->usual;
        }
        sort($ratios);
        $middle = intdiv(count($ratios), 2);
        $median = count($ratios) % 2 === 1 ? $ratios[$middle] : ($ratios[$middle - 1] + $ratios[$middle]) / 2;
        $cap = max(0, (int) config('billing.estimation.zone_max_change', 30)) / 100;
        // To whole percent, as the bill says it.
        $factor = round(min(1 + $cap, max(1 - $cap, $median)), 2);

        return $factor === 1.0 ? null : ['factor' => $factor, 'meters' => count($rows)];
    }
}
