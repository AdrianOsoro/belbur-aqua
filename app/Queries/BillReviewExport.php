<?php

namespace App\Queries;

use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * One billing month's bills as bill-review (belbur-aqua-rust, crates/bill-review) reads them, each with its
 * connection's earlier bills, so it can rank the month's bills by what is at stake if they are wrong.
 *
 * Only what the review uses, and ids: no names, phone numbers, addresses or payments. Water is the stored decimal
 * string ("41.0000"); money is whole cents (integers), never floats.
 *
 * Format 1: {"format": 1, "period": "2026-10-01",
 *            "bills": [{bill_id, connection_id, zone (or null), category (or null), active, months, previous_reading,
 *                       consumption, total_cents, estimated,
 *                       earlier: [{period, months, consumption, total_cents, estimated}]}]}
 * earlier: the connection's bills before the month, oldest first, at most EARLIER of them: the app's, and the Google
 * Sheet's for the months before the app. Void bills are left out.
 */
final class BillReviewExport
{
    public const FORMAT = 1;

    /** Earlier bills sent per connection: the review looks at the latest six read ones, and estimates in a row. */
    public const EARLIER = 12;

    /**
     * @return array{format: int, period: string, bills: list<array<string, mixed>>}
     */
    public function export(CarbonInterface $period): array
    {
        $month = $period->copy()->startOfMonth()->toDateString();
        $rows = DB::table('bills as b')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->whereDate('b.billing_period', $month)->where('b.status', '<>', 'VOID')
            ->orderBy('b.id')
            ->get(['b.id', 'b.connection_id', 'c.zone', 'c.tariff_category', 'c.status as connection_status', 'b.months_covered',
                'b.previous_reading', 'b.consumption', 'b.total_charges', 'r.is_estimated']);

        $bills = [];
        // The earlier bills of 200 connections at a time: one query per 200, not one per bill.
        foreach ($rows->chunk(200) as $chunk) {
            $earlier = $this->earlier($chunk->pluck('connection_id')->unique()->map(fn ($id): int => (int) $id)->values()->all(), $month);
            foreach ($chunk as $bill) {
                $bills[] = [
                    'bill_id' => (int) $bill->id,
                    'connection_id' => (int) $bill->connection_id,
                    'zone' => filled($bill->zone) ? (string) $bill->zone : null,
                    'category' => filled($bill->tariff_category) ? (string) $bill->tariff_category : null,
                    'active' => $bill->connection_status === 'ACTIVE',
                    'months' => max(1, (int) $bill->months_covered),
                    'previous_reading' => (string) $bill->previous_reading,
                    'consumption' => (string) $bill->consumption,
                    'total_cents' => self::cents((string) $bill->total_charges),
                    'estimated' => (bool) $bill->is_estimated,
                    'earlier' => $earlier[(int) $bill->connection_id] ?? [],
                ];
            }
        }

        return ['format' => self::FORMAT, 'period' => $month, 'bills' => $bills];
    }

    /**
     * @param  array<int, int>  $connections
     * @return array<int, list<array{period: string, months: int, consumption: string, total_cents: int, estimated: bool}>>
     */
    private function earlier(array $connections, string $month): array
    {
        $bills = DB::table('bills as b')
            ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->whereIn('b.connection_id', $connections)->where('b.status', '<>', 'VOID')->where('b.billing_period', '<', $month)
            ->select('b.id', 'b.connection_id', 'b.billing_period', 'b.months_covered', 'b.consumption', 'b.total_charges', 'r.is_estimated');
        $sheet = SheetHistory::usage()->whereIn('h.connection_id', $connections)->where('h.billing_period', '<', $month)
            ->select('h.id', 'h.connection_id', 'h.billing_period')->selectRaw('1 AS months_covered')->addSelect('h.consumption', 'h.total_charges')->selectRaw('false AS is_estimated');
        $latest = DB::query()->fromSub($bills->unionAll($sheet), 'all_bills')->select('all_bills.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY connection_id ORDER BY billing_period DESC, id DESC) AS newest');
        $rows = DB::query()->fromSub($latest, 'e')->where('newest', '<=', self::EARLIER)
            ->orderBy('connection_id')->orderBy('billing_period')->orderBy('id')->get();

        $earlier = [];
        foreach ($rows as $bill) {
            $earlier[(int) $bill->connection_id][] = [
                'period' => substr((string) $bill->billing_period, 0, 10),
                'months' => max(1, (int) $bill->months_covered),
                'consumption' => (string) $bill->consumption,
                'total_cents' => self::cents((string) $bill->total_charges),
                'estimated' => (bool) $bill->is_estimated,
            ];
        }

        return $earlier;
    }

    /** "1234.56" as 123456: exact, through strings. */
    public static function cents(string $amount): int
    {
        return (int) bcmul(Decimal::normalize($amount), '100', 0);
    }
}
