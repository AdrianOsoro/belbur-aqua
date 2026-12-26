<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bills and payments from before the app (Imports\Customers\SheetHistoryImport), for charts and for looking back.
 * Read here only: what they left owing is in each customer's opening balance, so nothing that works out a balance,
 * a debt, a reminder or the regulator's report may read these tables.
 */
final class SheetHistory
{
    public const LABEL = 'Before the app (Google Sheet)';

    /** A bill's connection for counting them; a customer with none in the app counts as one of their own. */
    public const PLACE = 'COALESCE(h.connection_id, -h.customer_id) AS connection_id';

    /** The Sheet's bills, as h, with their connection, as c (if any); without any the app has a bill of its own for. */
    public static function bills(): Builder
    {
        return DB::table('sheet_bills as h')->leftJoin('connections as c', 'c.id', '=', 'h.connection_id')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('bills as own')->whereColumn('own.connection_id', 'h.connection_id')
                ->whereColumn('own.billing_period', 'h.billing_period')->where('own.status', '<>', BillStatus::Void->value));
    }

    /** Whether a chart starting in this month shows any of the Sheet's months. */
    public static function reaches(CarbonImmutable $from): bool
    {
        return DB::table('sheet_bills')->where('billing_period', '>=', $from->startOfMonth()->toDateString())->exists()
            || DB::table('sheet_payments')->where('paid_on', '>=', $from->startOfMonth()->toDateString())->exists();
    }

    /** Money received from one Nairobi day up to, not including, another. */
    public static function received(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return Decimal::normalize((string) DB::table('sheet_payments')->where('paid_on', '>=', $from->toDateString())->where('paid_on', '<', $to->toDateString())->sum('amount'));
    }

    /** @return Collection<int, \stdClass> newest first */
    public static function billsOf(int $customerId): Collection
    {
        return DB::table('sheet_bills')->where('customer_id', $customerId)->orderByDesc('billing_period')->orderBy('id')->get();
    }

    /** @return Collection<int, \stdClass> newest first */
    public static function paymentsOf(int $customerId): Collection
    {
        return DB::table('sheet_payments')->where('customer_id', $customerId)->orderByDesc('paid_on')->orderByDesc('id')->get();
    }
}
