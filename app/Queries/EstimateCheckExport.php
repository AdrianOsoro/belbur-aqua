<?php

namespace App\Queries;

use App\Enums\BillStatus;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * The meter history as estimate-checker (belbur-aqua-rust, crates/estimate-checker) reads it, so it can work every
 * estimated reading out again on its own, the way EstimationService::preview() and ZoneAdjustment did when it was
 * made, and report any the rules give differently or would have refused.
 *
 * Identifiers, dates and the stored decimal strings only: no names or phone numbers. Instants are UTC with
 * microseconds ("2026-12-04T05:06:07.123456Z"), so the checker can compare them as text. The checker sees each
 * estimate's history as it stood then (readings and bills by id, other records by when they were made), and skips
 * one whose history was corrected, reversed, voided or moved between zones since, so those times are exported.
 *
 * Format 1:
 *   {"format": 1, "exported_at", "check_since": instant|null, "settings": {history_bills, max_consecutive,
 *    zone_adjustment, zone_min_meters, zone_max_change},
 *    "installations": [{id, connection_id, meter_id, installed_at, removed_at, owner_change, initial_reading,
 *                       final_reading, created_at}],
 *    "connections": [{id, zone}],
 *    "readings": [{id, installation_id, billing_period, reading_date, reading_value, estimated, created_at,
 *                  corrected_at}]   (billing readings only),
 *    "bills": [{id, reading_id, connection_id, billing_period, consumption, months_covered, void, updated_at,
 *               revised_at}],
 *    "status_events": [{id, connection_id, kind, date, created_at}],
 *    "reversals": [{installation_id, reversed_at}],
 *    "zone_changes": [{zone, at}]}
 */
final class EstimateCheckExport
{
    public const FORMAT = 1;

    /**
     * @param  resource  $stream
     * @return int estimated readings in the export
     */
    public function write($stream): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $since = config('billing.estimation.check_since');
        $header = [
            'format' => self::FORMAT,
            'exported_at' => self::instant(now()),
            'check_since' => is_string($since) && $since !== '' ? self::instant($since) : null,
            'settings' => [
                'history_bills' => max(1, (int) config('billing.estimation.history_bills', 3)),
                'max_consecutive' => (int) config('billing.estimation.max_consecutive', 2),
                'zone_adjustment' => (bool) config('billing.estimation.zone_adjustment', true),
                'zone_min_meters' => max(1, (int) config('billing.estimation.zone_min_meters', 10)),
                'zone_max_change' => max(0, (int) config('billing.estimation.zone_max_change', 30)),
            ],
        ];
        fwrite($stream, substr(json_encode($header, $flags), 0, -1));
        $estimates = 0;
        foreach (['installations' => $this->installations(), 'connections' => $this->connections(), 'readings' => $this->readings(),
            'bills' => $this->bills(), 'status_events' => $this->statusEvents(), 'reversals' => $this->reversals(), 'zone_changes' => $this->zoneChanges()] as $key => $rows) {
            fwrite($stream, ',"'.$key.'":[');
            $first = true;
            foreach ($rows as $row) {
                fwrite($stream, ($first ? "\n" : ",\n").json_encode($row, $flags));
                $first = false;
                $estimates += $key === 'readings' && $row['estimated'] ? 1 : 0;
            }
            fwrite($stream, "\n]");
        }
        fwrite($stream, "}\n");

        return $estimates;
    }

    /** @return Generator<array<string, mixed>> */
    private function installations(): Generator
    {
        foreach (DB::table('meter_installations')->orderBy('id')->lazyById(1000) as $i) {
            yield [
                'id' => (int) $i->id, 'connection_id' => (int) $i->connection_id, 'meter_id' => (int) $i->meter_id,
                'installed_at' => self::date($i->installed_at), 'removed_at' => $i->removed_at === null ? null : self::date($i->removed_at),
                // As EstimationService finds a handover: removal_reason LIKE 'Change of owner to %'.
                'owner_change' => str_starts_with((string) $i->removal_reason, 'Change of owner to '),
                'initial_reading' => (string) $i->initial_reading, 'final_reading' => $i->final_reading === null ? null : (string) $i->final_reading,
                'created_at' => self::instant($i->created_at),
            ];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function connections(): Generator
    {
        foreach (DB::table('connections')->select(['id', 'zone'])->orderBy('id')->lazyById(1000) as $c) {
            yield ['id' => (int) $c->id, 'zone' => $c->zone === null ? null : (string) $c->zone];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function readings(): Generator
    {
        $rows = DB::table('meter_readings as r')->where('r.reading_purpose', 'BILLING')
            ->select(['r.id', 'r.meter_installation_id', 'r.billing_period', 'r.reading_date', 'r.reading_value', 'r.is_estimated', 'r.created_at'])
            ->selectSub(DB::table('meter_reading_corrections as m')->whereColumn('m.meter_reading_id', 'r.id')->selectRaw('MAX(m.created_at)'), 'corrected_at')
            ->lazyById(1000, 'r.id', 'id');
        foreach ($rows as $r) {
            yield [
                'id' => (int) $r->id, 'installation_id' => (int) $r->meter_installation_id, 'billing_period' => self::date($r->billing_period),
                'reading_date' => self::date($r->reading_date), 'reading_value' => (string) $r->reading_value, 'estimated' => (bool) $r->is_estimated,
                'created_at' => self::instant($r->created_at), 'corrected_at' => $r->corrected_at === null ? null : self::instant($r->corrected_at),
            ];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function bills(): Generator
    {
        $rows = DB::table('bills as b')
            ->select(['b.id', 'b.meter_reading_id', 'b.connection_id', 'b.billing_period', 'b.consumption', 'b.months_covered', 'b.status', 'b.updated_at'])
            ->selectSub(DB::table('bill_revisions as v')->whereColumn('v.bill_id', 'b.id')->selectRaw('MAX(v.created_at)'), 'revised_at')
            ->lazyById(1000, 'b.id', 'id');
        foreach ($rows as $b) {
            yield [
                'id' => (int) $b->id, 'reading_id' => (int) $b->meter_reading_id, 'connection_id' => (int) $b->connection_id,
                'billing_period' => self::date($b->billing_period), 'consumption' => (string) $b->consumption,
                'months_covered' => $b->months_covered === null ? null : (int) $b->months_covered,
                'void' => $b->status === BillStatus::Void->value, 'updated_at' => self::instant($b->updated_at),
                'revised_at' => $b->revised_at === null ? null : self::instant($b->revised_at),
            ];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function statusEvents(): Generator
    {
        $rows = DB::table('connection_status_events')->whereIn('event_type', ['DISCONNECTION', 'RECONNECTION'])
            ->select(['id', 'connection_id', 'event_type', 'effective_date', 'created_at'])->lazyById(1000);
        foreach ($rows as $e) {
            yield ['id' => (int) $e->id, 'connection_id' => (int) $e->connection_id, 'kind' => (string) $e->event_type,
                'date' => self::date($e->effective_date), 'created_at' => self::instant($e->created_at)];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function reversals(): Generator
    {
        foreach (DB::table('reading_reversals')->select(['id', 'meter_installation_id', 'reversed_at'])->lazyById(1000) as $r) {
            yield ['installation_id' => (int) $r->meter_installation_id, 'reversed_at' => self::instant($r->reversed_at)];
        }
    }

    /**
     * Connections moved between zones and zones merged: both names' comparisons changed then.
     *
     * @return Generator<array<string, mixed>>
     */
    private function zoneChanges(): Generator
    {
        $rows = DB::table('activity_log')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('subject_type', 'Connection')->where('action', 'updated'))
                ->orWhere(fn ($q) => $q->where('subject_type', 'Zone')->where('action', 'merged')))
            ->whereRaw("changes->'zone' IS NOT NULL")
            ->selectRaw("id, created_at, changes->'zone'->>0 AS before, changes->'zone'->>1 AS after")->lazyById(1000);
        foreach ($rows as $row) {
            foreach (array_unique(array_filter([$row->before, $row->after], fn ($zone) => is_string($zone) && $zone !== '')) as $zone) {
                yield ['zone' => $zone, 'at' => self::instant($row->created_at)];
            }
        }
    }

    private static function date(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }

    /** UTC with microseconds, so instants compare as text. A record with no time counts as there all along. */
    public static function instant(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '1970-01-01T00:00:00.000000Z';
        }
        $time = $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse((string) $value, 'UTC');

        return $time->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
