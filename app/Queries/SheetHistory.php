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
 * a debt, a reminder or the regulator's report may read these tables. (Usual water use may: usage().)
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

    /**
     * The Sheet's bills that say how much water a connection uses, to compare a new bill or reading with. Not one with
     * less than no water or money: a meter changed in the Sheet, whose old and new readings were subtracted.
     */
    public static function usage(): Builder
    {
        return self::bills()->whereNotNull('h.connection_id')->where('h.consumption', '>=', 0)->where('h.total_charges', '>=', 0);
    }

    /**
     * The readings behind the Sheet's bills, for the meter now on each connection (as i): not those of a meter it
     * replaced. They are dated by the bill, a day or so after the reading.
     */
    public static function readings(): Builder
    {
        return self::bills()->join('meter_installations as i', 'i.connection_id', '=', 'h.connection_id')->whereNull('i.removed_at')
            ->whereNotNull('h.current_reading')->whereRaw("h.billing_period >= DATE_TRUNC('month', ".MeterHealth::SINCE.'::timestamp)');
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

    /** @return Collection<int, \stdClass> connection fee accounts, each with its payments, by name */
    public static function connectionFees(?int $customerId = null): Collection
    {
        $fees = DB::table('sheet_connection_fees')->when($customerId !== null, fn ($query) => $query->where('customer_id', $customerId))->orderBy('name')->orderBy('id')->get();
        $payments = DB::table('sheet_connection_fee_payments')->whereIn('sheet_connection_fee_id', $fees->pluck('id'))->orderBy('paid_on')->orderBy('id')->get()->groupBy('sheet_connection_fee_id');

        return $fees->each(function (\stdClass $fee) use ($payments): void {
            $fee->payments = $payments->get($fee->id) ?? collect();
        });
    }

    /** @return Collection<int, \stdClass> texts the Sheet sent, newest first */
    public static function messagesOf(int $customerId): Collection
    {
        return DB::table('sheet_messages')->where('customer_id', $customerId)->orderByDesc('sent_at')->orderByDesc('id')->get();
    }

    /** @return Collection<int, \stdClass> water turned off and on, and meters changed, newest first */
    public static function eventsOf(int $customerId): Collection
    {
        return DB::table('sheet_events')->where('customer_id', $customerId)->orderByDesc('happened_on')->orderByDesc('id')->get();
    }
}
