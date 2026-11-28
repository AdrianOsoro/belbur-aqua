<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\User;
use App\Models\Zone;
use App\Support\ActivityLog;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The meter agent's walking order inside each zone (connections.route_position). Set once from the order
 * a month's meters were actually read, then corrected meter by meter. Positions go 10, 20, 30… and are
 * written afresh for the whole zone on every change. Connections without one (new ones) come after the
 * placed ones, by customer name. Administrators only.
 */
class WalkingRouteService
{
    /**
     * A zone's connections in walking order.
     *
     * @return Collection<int, Connection>
     */
    public function inZone(string $zone): Collection
    {
        $query = Connection::query()->where('connections.zone', $zone)
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->select('connections.*', 'customers.name as customer_name');
        self::walkingOrder($query->getQuery());

        return $query->get();
    }

    /** Orders a query on connections (joined to customers) the way the agent walks a zone. */
    public static function walkingOrder(QueryBuilder $query): QueryBuilder
    {
        return $query->orderByRaw('connections.route_position NULLS LAST')
            ->orderBy('customers.name')->orderBy('connections.id');
    }

    /** Move one connection a place earlier (-1) or later (1) on its zone's walk. */
    public function move(Connection $connection, int $direction, User $actor): void
    {
        DB::transaction(function () use ($connection, $direction, $actor) {
            Staff::admin($actor);
            $this->lockZone((string) $connection->zone);
            $ids = $this->idsInZone((string) $connection->zone);
            $at = array_search($connection->id, $ids, true);
            $to = $at === false ? false : $at + ($direction < 0 ? -1 : 1);
            if ($to === false || ! isset($ids[$to])) {
                return;
            }
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            $this->write(array_values($ids));
        });
    }

    /**
     * Set every zone's walk from the order the month's billing readings were saved: the meters read that
     * month first, in the order they were read, then the rest as they were. Returns how many meters were
     * placed from readings.
     */
    public function learnFromReadings(CarbonInterface $month, User $actor): int
    {
        return DB::transaction(function () use ($month, $actor) {
            Staff::admin($actor);
            // When each connection's billing reading for the month was saved (an estimate is not walked).
            $readAt = DB::table('meter_readings')
                ->join('meter_installations', 'meter_installations.id', '=', 'meter_readings.meter_installation_id')
                ->where('meter_readings.reading_purpose', 'BILLING')->where('meter_readings.is_estimated', false)
                ->whereDate('meter_readings.billing_period', $month->copy()->startOfMonth()->toDateString())
                ->groupBy('meter_installations.connection_id')
                ->selectRaw('meter_installations.connection_id, MIN(meter_readings.created_at) AS read_at, MIN(meter_readings.id) AS first_id')
                ->get()->keyBy('connection_id');

            $placed = 0;
            foreach (Zone::query()->orderBy('sort_order')->pluck('name') as $zone) {
                $this->lockZone($zone);
                $current = $this->idsInZone($zone);
                $read = array_values(array_filter($current, fn (int $id) => $readAt->has($id)));
                usort($read, fn (int $a, int $b) => [$readAt[$a]->read_at, $readAt[$a]->first_id] <=> [$readAt[$b]->read_at, $readAt[$b]->first_id]);
                $placed += count($read);
                $this->write(array_merge($read, array_values(array_diff($current, $read))));
            }

            ActivityLog::record('route set', null, [], 'Walking order set from the order meters were read for '.$month->format('F Y').': '.$placed.' '.($placed === 1 ? 'meter' : 'meters').' placed.');

            return $placed;
        });
    }

    /** @return list<int> */
    private function idsInZone(string $zone): array
    {
        return array_values(array_map(fn (Connection $connection): int => (int) $connection->id, $this->inZone($zone)->all()));
    }

    /** @param  list<int>  $ids */
    private function write(array $ids): void
    {
        foreach ($ids as $index => $id) {
            DB::table('connections')->where('id', $id)->update(['route_position' => ($index + 1) * 10]);
        }
    }

    /** One change to a zone's walk at a time: two administrators moving meters would otherwise interleave. */
    private function lockZone(string $zone): void
    {
        DB::table('connections')->where('zone', $zone)->orderBy('id')->lockForUpdate()->pluck('id');
    }
}
