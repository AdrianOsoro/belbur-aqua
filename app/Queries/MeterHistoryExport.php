<?php

namespace App\Queries;

use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Every fitted meter on an active connection with its billing history, for meter-patterns (belbur-aqua-rust,
 * crates/meter-patterns), which looks for swapped digits, drops (a meter's own, or against its zone), steady
 * climbs and guessed readings.
 *
 * Format 1: {"format": 1, "installations": [{installation_id, connection_id, reference, zone (or null; read by
 *            meter-patterns 0.2 to compare a meter with its zone, ignored before),
 *            bills: [{period, previous, reading, months, estimated}]}]}, bills oldest first. Readings are the
 * stored decimal strings. No names or phone numbers: the reference is the connection and meter number.
 */
final class MeterHistoryExport
{
    public const FORMAT = 1;

    /** @return Generator<int, array<string, mixed>> one installation at a time */
    public function installations(): Generator
    {
        $installations = DB::table('meter_installations as i')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')
            ->whereNull('i.removed_at')->where('c.status', 'ACTIVE')
            ->select('i.id', 'i.connection_id', 'c.connection_number', 'c.zone', 'm.meter_number');

        foreach ($installations->lazyById(200, 'i.id', 'id') as $installation) {
            $bills = DB::table('bills as b')
                ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
                ->where('r.meter_installation_id', $installation->id)->where('b.status', '<>', 'VOID')
                ->orderBy('b.billing_period')->orderBy('b.id')
                ->get(['b.billing_period', 'b.previous_reading', 'b.current_reading', 'b.months_covered', 'r.is_estimated']);

            yield [
                'installation_id' => (int) $installation->id,
                'connection_id' => (int) $installation->connection_id,
                'reference' => $installation->connection_number.' / meter '.$installation->meter_number,
                'zone' => filled($installation->zone) ? (string) $installation->zone : null,
                'bills' => $bills->map(fn (object $bill): array => [
                    'period' => substr((string) $bill->billing_period, 0, 10),
                    'previous' => (string) $bill->previous_reading,
                    'reading' => (string) $bill->current_reading,
                    'months' => max(1, (int) $bill->months_covered),
                    'estimated' => (bool) $bill->is_estimated,
                ])->values()->all(),
            ];
        }
    }

    /**
     * @param  resource  $stream
     * @return int meters written
     */
    public function write($stream): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        fwrite($stream, '{"format":'.self::FORMAT.',"installations":[');
        $count = 0;
        foreach ($this->installations() as $installation) {
            fwrite($stream, ($count++ === 0 ? "\n" : ",\n").json_encode($installation, $flags));
        }
        fwrite($stream, "\n]}\n");

        return $count;
    }
}
