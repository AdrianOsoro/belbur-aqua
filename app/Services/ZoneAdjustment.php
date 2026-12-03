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
 *
 * @phpstan-type Adjustment array{factor:float, meters:int}
 * @phpstan-type RoundResult array{adjustment:Adjustment|null, readings:list<int>}
 */
final class ZoneAdjustment
{
    /** @var array<string, Adjustment|null> per zone and month, for a whole Estimate all */
    private array $known = [];

    /** @var array{adjustment:Adjustment|null}|null A held-out preview uses the completed round, even if it had no adjustment. */
    private ?array $pinnedRound = null;

    /** @param Adjustment|null $adjustment */
    public static function pinned(?array $adjustment): self
    {
        $zones = new self;
        $zones->pinnedRound = ['adjustment' => $adjustment];

        return $zones;
    }

    /** @return Adjustment|null null: no adjustment (switched off, no zone, too few read) */
    public function for(?string $zone, CarbonInterface $month): ?array
    {
        if ($this->pinnedRound !== null) {
            return $this->pinnedRound['adjustment'];
        }
        if (! $this->enabled($zone)) {
            return null;
        }
        $period = $month->copy()->startOfMonth()->toDateString();
        $key = $zone.'|'.$period;
        if (! array_key_exists($key, $this->known)) {
            $this->known[$key] = $this->work($zone, $period, includeReadings: false)['adjustment'];
        }

        return $this->known[$key];
    }

    /** @return RoundResult The historical adjustment and every source reading behind the peer ratios. */
    public function replay(?string $zone, CarbonInterface $month): array
    {
        if (! $this->enabled($zone)) {
            return ['adjustment' => null, 'readings' => []];
        }

        return $this->work($zone, $month->copy()->startOfMonth()->toDateString(), includeReadings: true);
    }

    /** @phpstan-assert-if-true non-empty-string $zone */
    private function enabled(?string $zone): bool
    {
        return $zone !== null && $zone !== '' && (bool) config('billing.estimation.zone_adjustment', true);
    }

    /** @return RoundResult */
    private function work(string $zone, string $period, bool $includeReadings): array
    {
        $history = max(1, (int) config('billing.estimation.history_bills', 3));
        // (A bill covering missed months counts a month's worth: its use over its months.)
        $historyIds = $includeReadings ? ', json_agg(reading_id) AS history_ids' : '';
        $sources = $includeReadings ? ', read_now.reading_id, usual.history_ids' : '';
        $rows = DB::select(<<<SQL
            WITH read_now AS (
                SELECT r.id AS reading_id, r.meter_installation_id AS id, b.consumption / GREATEST(b.months_covered, 1) AS used
                FROM bills b
                JOIN meter_readings r ON r.id = b.meter_reading_id
                JOIN connections c ON c.id = b.connection_id
                WHERE c.zone = ? AND b.billing_period = ? AND r.is_estimated = false AND b.status <> ?
            ), earlier AS (
                SELECT r.id AS reading_id, r.meter_installation_id AS id, b.consumption / GREATEST(b.months_covered, 1) AS used,
                    ROW_NUMBER() OVER (PARTITION BY r.meter_installation_id ORDER BY b.billing_period DESC, b.id DESC) AS position
                FROM bills b
                JOIN meter_readings r ON r.id = b.meter_reading_id
                WHERE r.meter_installation_id IN (SELECT id FROM read_now)
                    AND b.billing_period < ? AND r.is_estimated = false AND b.status <> ?
            ), usual AS (
                SELECT id, AVG(used) AS used$historyIds FROM earlier WHERE position <= ? GROUP BY id
            )
            SELECT read_now.used AS now, usual.used AS usual$sources
            FROM read_now JOIN usual ON usual.id = read_now.id
            WHERE usual.used > 0
            SQL, [$zone, $period, BillStatus::Void->value, $period, BillStatus::Void->value, $history]);

        if (count($rows) < max(1, (int) config('billing.estimation.zone_min_meters', 10))) {
            return ['adjustment' => null, 'readings' => []];
        }
        $ratios = $readings = [];
        foreach ($rows as $row) {
            /** @var \stdClass $row */
            if ($includeReadings) {
                $readings[] = (int) $row->reading_id;
                foreach (json_decode($row->history_ids, flags: JSON_THROW_ON_ERROR) as $id) {
                    $readings[] = (int) $id;
                }
            }
            $ratios[] = (float) $row->now / (float) $row->usual;
        }
        sort($ratios);
        $middle = intdiv(count($ratios), 2);
        $median = count($ratios) % 2 === 1 ? $ratios[$middle] : ($ratios[$middle - 1] + $ratios[$middle]) / 2;
        $cap = max(0, (int) config('billing.estimation.zone_max_change', 30)) / 100;
        // To whole percent, as the bill says it.
        $factor = round(min(1 + $cap, max(1 - $cap, $median)), 2);

        return ['adjustment' => $factor === 1.0 ? null : ['factor' => $factor, 'meters' => count($rows)], 'readings' => $readings];
    }
}
