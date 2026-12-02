<?php

namespace App\Queries;

use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Bills and tariffs as the bill checker (belbur-aqua-rust, crates/bill-checker) reads them, so it can work out
 * every bill again on its own and report any that BillingService::calculateForTariff() would not have made.
 *
 * Only what the calculation uses, and identifiers: no names, phone numbers or payments. Numbers are the
 * stored decimal strings ("12.0000", "150.00"), never floats, so nothing is rounded on the way out.
 *
 * Format 1:
 *   {"format": 1, "exported_at", "period": "2026-11"|null,
 *    "tariffs": [{id, name, category, effective_from, effective_to, standing_fee, due_days,
 *                 brackets: [{min_consumption, max_consumption, rate_per_m3}]}],
 *    "bills": [{id, bill_number, connection_id, tariff_category, billing_period, tariff_schedule_id,
 *               previous_reading, current_reading, consumption, rate_per_m3, consumption_charge,
 *               standing_fee, total_charges, months_covered}]}
 *
 * tariff_category is the connection's category now: a connection moved to another category after it was
 * billed shows up as "a different tariff was in force", which is worth a look but not necessarily wrong.
 */
final class BillCheckExport
{
    public const FORMAT = 1;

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

        $tariffs = DB::table('tariff_schedules')->orderBy('id')
            ->get(['id', 'name', 'category', 'effective_from', 'effective_to', 'standing_fee', 'due_days'])
            ->map(fn (object $tariff): array => [
                'id' => (int) $tariff->id,
                'name' => (string) $tariff->name,
                'category' => (string) $tariff->category,
                'effective_from' => self::date($tariff->effective_from),
                'effective_to' => $tariff->effective_to === null ? null : self::date($tariff->effective_to),
                'standing_fee' => (string) $tariff->standing_fee,
                'due_days' => (int) $tariff->due_days,
                'brackets' => $brackets[(int) $tariff->id] ?? [],
            ])->all();

        return [
            'format' => self::FORMAT,
            'exported_at' => now()->toIso8601String(),
            'period' => $period?->format('Y-m'),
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
            ]);
        if ($period !== null) {
            $query->whereBetween('bills.billing_period', [$period->copy()->startOfMonth()->toDateString(), $period->copy()->endOfMonth()->toDateString()]);
        }

        foreach ($query->lazyById(500, 'bills.id', 'id') as $bill) {
            yield [
                'id' => (int) $bill->id,
                'bill_number' => (string) $bill->bill_number,
                'connection_id' => (int) $bill->connection_id,
                'tariff_category' => (string) $bill->tariff_category,
                'billing_period' => self::date($bill->billing_period),
                'tariff_schedule_id' => (int) $bill->tariff_schedule_id,
                'previous_reading' => (string) $bill->previous_reading,
                'current_reading' => (string) $bill->current_reading,
                'consumption' => (string) $bill->consumption,
                'rate_per_m3' => (string) $bill->rate_per_m3,
                'consumption_charge' => (string) $bill->consumption_charge,
                'standing_fee' => (string) $bill->standing_fee,
                'total_charges' => (string) $bill->total_charges,
                'months_covered' => (int) $bill->months_covered,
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
        foreach ($this->bills($period) as $bill) {
            fwrite($stream, ($count++ === 0 ? "\n" : ",\n").json_encode($bill, $flags));
        }
        fwrite($stream, "\n]}\n");

        return $count;
    }

    private static function date(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }
}
