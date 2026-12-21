<?php

namespace App\Queries;

use App\Support\BusinessDate;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Bills and tariffs as the bill checker (belbur-aqua-rust, crates/bill-checker) reads them, so it can work out
 * every bill again on its own and report any that BillingService::calculateForTariff() would not have made.
 *
 * Only what the calculation uses, and identifiers: no names or phone numbers, and of payments only the amounts
 * that were on a reversed bill. Numbers are the
 * stored decimal strings ("12.0000", "150.00"), never floats, so nothing is rounded on the way out.
 *
 * Format 4 (format 3 had no levies; format 2 had no band_mode, minimum_charge, water_bands or minimum_top_up:
 * a bill with something new must not reach a checker that would call it wrong, so the format changes each time;
 * format 1 had no issued_on, due_date, revised, previous_billing_period, reading_cutoff_day or connections):
 *   {"format": 4, "exported_at", "period": "2026-11"|null, "reading_cutoff_day",
 *    "tariffs": [{id, name, category, effective_from, effective_to, standing_fee, due_days, band_mode ("WHOLE" or
 *                 "STEPPED"), minimum_charge (null or a decimal a month), levies: [{name, percent}] in bill order,
 *                 brackets: [{min_consumption, max_consumption, rate_per_m3}]}],
 *    "bills": [{id, bill_number, connection_id, tariff_category, billing_period, tariff_schedule_id,
 *               previous_reading, current_reading, consumption, rate_per_m3, consumption_charge,
 *               standing_fee, minimum_top_up, water_bands ([{from, to, m3, rate, charge}] or null),
 *               levies ([{name, percent, amount}] or null), levies_total, total_charges,
 *               months_covered, issued_on, due_date, revised, previous_billing_period}],
 *    "connections": [{id, connected_at, first_meter: {installed_at, initial_reading_on, created_on}|null,
 *                     status_events: [{kind, date}]}],
 *    "reversals": [{id, bill_id, connection_id, meter_installation_id, billing_period, previous_reading, reading_value,
 *                   bill: {the kept bill, as in bills}, paid: [amounts], released_amount}]}
 *
 * The connection history is what BillingService::monthsCovered() works from: the previous billing reading, the
 * first billable month (firstBillableMonth) and the months disconnected throughout.
 *
 * reversals: readings taken back with their bills (ReadingReversalService), so the checker can say when a bill still
 * counts from one, or a reversed bill is back, and work each reversal out again: the kept bill, and the money it gave back. Optional, like each bill's meter_installation_id: a checker older
 * than 0.5.0 ignores both, so the format stays 4.
 *
 * tariff_category is the connection's category now: a connection moved to another category after it was
 * billed shows up as "a different tariff was in force", which is worth a look but not necessarily wrong.
 */
final class BillCheckExport
{
    public const FORMAT = 4;

    /** @return array{format: int, exported_at: string, period: string|null, tariffs: list<array<string, mixed>>} */
    public function header(?CarbonInterface $period): array
    {
        $brackets = [];
        $rows = DB::table('tariff_brackets')->orderBy('tariff_schedule_id')->orderBy('min_consumption')->orderBy('id')
            ->get(['tariff_schedule_id', 'min_consumption', 'max_consumption', 'rate_per_m3']);
        foreach ($rows as $bracket) {
            $brackets[(int) $bracket->tariff_schedule_id][] = [
                'min_consumption' => (string) $bracket->min_consumption,
                'max_consumption' => $bracket->max_consumption === null ? null : (string) $bracket->max_consumption,
                'rate_per_m3' => (string) $bracket->rate_per_m3,
            ];
        }

        $levies = [];
        foreach (DB::table('tariff_levies')->orderBy('tariff_schedule_id')->orderBy('position')->get(['tariff_schedule_id', 'name', 'percent']) as $levy) {
            $levies[(int) $levy->tariff_schedule_id][] = ['name' => (string) $levy->name, 'percent' => (string) $levy->percent];
        }

        $tariffs = DB::table('tariff_schedules')->orderBy('id')
            ->get(['id', 'name', 'category', 'effective_from', 'effective_to', 'standing_fee', 'due_days', 'band_mode', 'minimum_charge'])
            ->map(fn (object $tariff): array => [
                'id' => (int) $tariff->id,
                'name' => (string) $tariff->name,
                'category' => (string) $tariff->category,
                'effective_from' => self::date($tariff->effective_from),
                'effective_to' => $tariff->effective_to === null ? null : self::date($tariff->effective_to),
                'standing_fee' => (string) $tariff->standing_fee,
                'due_days' => (int) $tariff->due_days,
                'band_mode' => (string) $tariff->band_mode,
                'minimum_charge' => $tariff->minimum_charge === null ? null : (string) $tariff->minimum_charge,
                'levies' => $levies[(int) $tariff->id] ?? [],
                'brackets' => $brackets[(int) $tariff->id] ?? [],
            ])->all();

        return [
            'format' => self::FORMAT,
            'exported_at' => now()->toIso8601String(),
            'period' => $period?->format('Y-m'),
            'reading_cutoff_day' => ReadingRound::cutoffDay(),
            'tariffs' => array_values($tariffs),
        ];
    }

    /**
     * One bill at a time, oldest first, so a full export of years of bills stays small in memory.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function bills(?CarbonInterface $period): Generator
    {
        $query = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->select([
                'bills.id', 'bills.bill_number', 'bills.connection_id', 'connections.tariff_category', 'bills.billing_period',
                'bills.tariff_schedule_id', 'bills.previous_reading', 'bills.current_reading', 'bills.consumption',
                'bills.rate_per_m3', 'bills.consumption_charge', 'bills.standing_fee', 'bills.total_charges', 'bills.months_covered',
                'bills.minimum_top_up', 'bills.water_bands', 'bills.levies', 'bills.levies_total',
                'bills.created_at', 'bills.due_date',
            ])
            ->selectRaw('EXISTS (SELECT 1 FROM bill_revisions v WHERE v.bill_id = bills.id) AS revised')
            // The connection's latest billing reading before this bill's month, on any of its meters (monthsCovered).
            ->selectRaw("(SELECT MAX(pr.billing_period) FROM meter_readings pr JOIN meter_installations pi ON pi.id = pr.meter_installation_id
                WHERE pi.connection_id = bills.connection_id AND pr.reading_purpose = 'BILLING' AND pr.billing_period < bills.billing_period) AS previous_billing_period")
            ->selectRaw('(SELECT r.meter_installation_id FROM meter_readings r WHERE r.id = bills.meter_reading_id) AS meter_installation_id');
        if ($period !== null) {
            $query->whereBetween('bills.billing_period', [$period->copy()->startOfMonth()->toDateString(), $period->copy()->endOfMonth()->toDateString()]);
        }

        foreach ($query->lazyById(500, 'bills.id', 'id') as $bill) {
            yield [
                'id' => (int) $bill->id,
                'bill_number' => (string) $bill->bill_number,
                'connection_id' => (int) $bill->connection_id,
                'meter_installation_id' => $bill->meter_installation_id === null ? null : (int) $bill->meter_installation_id,
                'tariff_category' => (string) $bill->tariff_category,
                'billing_period' => self::date($bill->billing_period),
                'tariff_schedule_id' => (int) $bill->tariff_schedule_id,
                'previous_reading' => (string) $bill->previous_reading,
                'current_reading' => (string) $bill->current_reading,
                'consumption' => (string) $bill->consumption,
                'rate_per_m3' => (string) $bill->rate_per_m3,
                'consumption_charge' => (string) $bill->consumption_charge,
                'standing_fee' => (string) $bill->standing_fee,
                'minimum_top_up' => (string) $bill->minimum_top_up,
                // The stored bands as they are (strings, as the app wrote them), for the checker to work out again.
                'water_bands' => $bill->water_bands === null ? null : json_decode((string) $bill->water_bands, true, flags: JSON_THROW_ON_ERROR),
                'levies' => $bill->levies === null ? null : json_decode((string) $bill->levies, true, flags: JSON_THROW_ON_ERROR),
                'levies_total' => (string) $bill->levies_total,
                'total_charges' => (string) $bill->total_charges,
                'months_covered' => (int) $bill->months_covered,
                // The business day it was made (created_at is UTC): its due date counts from then.
                'issued_on' => CarbonImmutable::parse((string) $bill->created_at, 'UTC')->setTimezone(BusinessDate::timezone())->toDateString(),
                'due_date' => self::date($bill->due_date),
                'revised' => (bool) $bill->revised,
                'previous_billing_period' => $bill->previous_billing_period === null ? null : self::date($bill->previous_billing_period),
            ];
        }
    }

    /**
     * The whole export written as JSON to a stream, a bill at a time.
     *
     * @param  resource  $stream
     * @return int the number of bills written
     */
    public function write($stream, ?CarbonInterface $period): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $header = json_encode($this->header($period), $flags);
        fwrite($stream, substr($header, 0, -1).',"bills":[');
        $count = 0;
        $connections = [];
        foreach ($this->bills($period) as $bill) {
            fwrite($stream, ($count++ === 0 ? "\n" : ",\n").json_encode($bill, $flags));
            $connections[$bill['connection_id']] = true;
        }
        fwrite($stream, "\n],\"connections\":[");
        $first = true;
        foreach (array_chunk(array_keys($connections), 500) as $ids) {
            foreach ($this->connections($ids) as $connection) {
                fwrite($stream, ($first ? "\n" : ",\n").json_encode($connection, $flags));
                $first = false;
            }
        }
        fwrite($stream, "\n],\"reversals\":".json_encode($this->reversals(), $flags)."}\n");

        return $count;
    }

    /** @return list<array<string, mixed>> */
    public function reversals(): array
    {
        return array_values(DB::table('reading_reversals as r')->join('connections as c', 'c.id', '=', 'r.connection_id')
            ->whereNotNull('r.bill_id')->orderBy('r.id')
            ->get(['r.id', 'r.bill_id', 'r.connection_id', 'r.meter_installation_id', 'r.billing_period', 'r.reading_value', 'r.released_amount', 'r.snapshot', 'c.tariff_category'])
            ->map(function (object $row): array {
                $kept = json_decode((string) $row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                $bill = $kept['bill'];
                $lines = fn (?string $json): ?array => $json === null ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);

                return [
                    'id' => (int) $row->id, 'bill_id' => (int) $row->bill_id, 'connection_id' => (int) $row->connection_id,
                    'meter_installation_id' => (int) $row->meter_installation_id, 'billing_period' => self::date($row->billing_period),
                    'previous_reading' => (string) $bill['previous_reading'], 'reading_value' => (string) $row->reading_value,
                    'bill' => [
                        'id' => (int) $bill['id'], 'bill_number' => (string) $bill['bill_number'], 'tariff_category' => (string) $row->tariff_category,
                        'billing_period' => self::date($bill['billing_period']), 'tariff_schedule_id' => (int) $bill['tariff_schedule_id'],
                        ...array_intersect_key($bill, array_flip(['previous_reading', 'current_reading', 'consumption', 'rate_per_m3', 'consumption_charge',
                            'standing_fee', 'minimum_top_up', 'levies_total', 'total_charges'])),
                        'water_bands' => $lines($bill['water_bands']), 'levies' => $lines($bill['levies']), 'months_covered' => (int) $bill['months_covered'],
                    ],
                    'paid' => array_column($kept['payment_allocations'], 'amount'),
                    'released_amount' => (string) $row->released_amount,
                ];
            })->all());
    }

    /**
     * What BillingService::monthsCovered() works from, for these connections.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function connections(array $ids): array
    {
        $events = [];
        $rows = DB::table('connection_status_events')->whereIn('connection_id', $ids)->whereIn('event_type', ['DISCONNECTION', 'RECONNECTION'])
            ->orderBy('effective_date')->orderBy('id')->get(['connection_id', 'event_type', 'effective_date']);
        foreach ($rows as $event) {
            $events[(int) $event->connection_id][] = ['kind' => (string) $event->event_type, 'date' => self::date($event->effective_date)];
        }
        // The first meter by installation date (BillingService::firstBillableMonth).
        $meters = [];
        $rows = DB::table('meter_installations')->whereIn('connection_id', $ids)->orderBy('installed_at')->orderBy('id')
            ->get(['connection_id', 'installed_at', 'initial_reading_on', 'created_at']);
        foreach ($rows as $meter) {
            $meters[(int) $meter->connection_id] ??= [
                'installed_at' => self::date($meter->installed_at),
                'initial_reading_on' => $meter->initial_reading_on === null ? null : self::date($meter->initial_reading_on),
                'created_on' => $meter->created_at === null ? null
                    : CarbonImmutable::parse((string) $meter->created_at, 'UTC')->setTimezone(BusinessDate::timezone())->toDateString(),
            ];
        }

        $connections = [];
        foreach (DB::table('connections')->whereIn('id', $ids)->orderBy('id')->get(['id', 'connected_at']) as $connection) {
            $connections[] = [
                'id' => (int) $connection->id,
                'connected_at' => $connection->connected_at === null ? null : self::date($connection->connected_at),
                'first_meter' => $meters[(int) $connection->id] ?? null,
                'status_events' => $events[(int) $connection->id] ?? [],
            ];
        }

        return $connections;
    }

    private static function date(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }
}
