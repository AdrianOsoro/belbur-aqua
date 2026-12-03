<?php

namespace App\Queries;

use App\Models\TariffSchedule;
use App\Support\ReadingRound;
use Illuminate\Support\Facades\DB;

/**
 * What the Tariffs page's "Try a change" works from: a category's bills of the last months (their readings and
 * what they charged) and the tariff in force now, to start the proposal from. The recalculating itself happens
 * in the browser (belbur-rules' simulate_tariff, WebAssembly), so trying changes puts no load on the server.
 */
final class TariffSimulation
{
    /** How many months of bills a proposal is tried on. */
    public const MONTHS = 6;

    /** @return list<array{period: string, previous: string, current: string, months: int, charged: string, connection: string, customer: string}> */
    public function pastBills(string $category): array
    {
        $since = ReadingRound::openMonth()->subMonths(self::MONTHS)->toDateString();
        $rows = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->where('connections.tariff_category', $category)
            ->where('bills.status', '<>', 'VOID')
            ->where('bills.billing_period', '>', $since)
            ->orderBy('bills.billing_period')->orderBy('bills.id')
            ->get(['bills.billing_period', 'bills.previous_reading', 'bills.current_reading', 'bills.months_covered', 'bills.total_charges', 'connections.connection_number', 'customers.name']);

        $bills = [];
        foreach ($rows as $row) {
            $bills[] = [
                'period' => substr((string) $row->billing_period, 0, 10),
                'previous' => (string) $row->previous_reading,
                'current' => (string) $row->current_reading,
                'months' => max(1, (int) $row->months_covered),
                'charged' => (string) $row->total_charges,
                'connection' => (string) $row->connection_number,
                'customer' => (string) $row->name,
            ];
        }

        return $bills;
    }

    /** @return array{name: string, standing_fee: string, band_mode: string, minimum_charge: string|null, early_discount_percent: string|null, early_discount_days: int|null, levies: list<array{name: string, percent: string}>, brackets: list<array{min: string, max: string|null, rate: string}>}|null */
    public function inForce(string $category): ?array
    {
        $today = ReadingRound::openMonth()->toDateString();
        $tariff = TariffSchedule::query()->with(['brackets' => fn ($q) => $q->orderBy('min_consumption'), 'levies'])
            ->where('category', $category)->whereDate('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderByDesc('effective_from')->first();
        if ($tariff === null) {
            return null;
        }
        $brackets = [];
        foreach ($tariff->brackets as $bracket) {
            $brackets[] = [
                'min' => (string) $bracket->min_consumption,
                'max' => $bracket->max_consumption === null ? null : (string) $bracket->max_consumption,
                'rate' => (string) $bracket->rate_per_m3,
            ];
        }

        return ['name' => (string) $tariff->name, 'standing_fee' => (string) $tariff->standing_fee,
            // The billing engine: how its bands charge and any minimum, so "Try a change" starts from them.
            'band_mode' => (string) $tariff->band_mode, 'minimum_charge' => $tariff->minimum_charge === null ? null : (string) $tariff->minimum_charge,
            // (The bill calculator shows the discount on offer too.)
            'early_discount_percent' => $tariff->early_discount_percent === null ? null : (string) $tariff->early_discount_percent,
            'early_discount_days' => $tariff->early_discount_days,
            'levies' => array_values($tariff->levies->map(fn ($levy): array => ['name' => (string) $levy->name, 'percent' => (string) $levy->percent])->all()),
            'brackets' => $brackets];
    }
}
