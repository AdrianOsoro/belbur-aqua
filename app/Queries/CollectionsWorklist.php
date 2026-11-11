<?php

namespace App\Queries;

use App\Models\Bill;
use App\Support\BusinessDate;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is due for collection action, under the rules in config/billing.php → collections
 * (decided 2026-11-12: no penalty; disconnection after 30 days overdue and KES 1,000).
 */
final class CollectionsWorklist
{
    /**
     * Active customers with an active connection whose water bills have been overdue longer than the
     * disconnection threshold and add up to at least the minimum: overdue amount, oldest due date,
     * one active connection to act on, and when they were last warned.
     */
    public function dueForDisconnection(): Builder
    {
        $cutoff = BusinessDate::today()->subDays((int) config('billing.collections.disconnect_after_days', 30))->toDateString();
        $overdue = DB::table('bills as b')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->whereIn('b.status', Bill::OPEN_STATUSES)->where('b.due_date', '<', $cutoff)
            ->groupBy('c.customer_id')->select('c.customer_id')
            ->selectRaw('SUM(b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0)) AS overdue')
            ->selectRaw('MIN(b.due_date) AS since');

        return DB::query()->fromSub($overdue, 'o')
            ->join('customers', 'customers.id', '=', 'o.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->where('o.overdue', '>=', (string) config('billing.collections.disconnect_min_arrears', '1000.00'))
            ->select('customers.id', 'customers.name', 'customers.customer_number', 'customers.phone', 'o.overdue', 'o.since')
            ->selectSub(DB::table('connections')->select('id')->whereColumn('customer_id', 'customers.id')->where('status', 'ACTIVE')->orderBy('id')->limit(1), 'connection_id')
            ->selectSub(DB::table('sms_messages')->selectRaw('MAX(created_at)')->whereColumn('customer_id', 'customers.id')->where('kind', 'disconnection_warning'), 'warned_at')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('connections')->whereColumn('customer_id', 'customers.id')->where('status', 'ACTIVE'));
    }

    /** @return LengthAwarePaginator<int, object> */
    public function paginate(int $perPage = 25, string $pageName = 'duePage'): LengthAwarePaginator
    {
        return DB::query()->fromSub($this->dueForDisconnection(), 'due')->orderByDesc('overdue')->orderBy('id')->paginate($perPage, pageName: $pageName);
    }

    /**
     * Unpaid bills overdue by the reminder period that have not been reminded yet.
     *
     * @return Collection<int, \stdClass>
     */
    public function dueForReminder(): Collection
    {
        $cutoff = BusinessDate::today()->subDays((int) config('billing.collections.reminder_after_days', 7));
        $oldest = $cutoff->subDays((int) config('billing.collections.reminder_window_days', 30))->toDateString();
        $cutoff = $cutoff->toDateString();

        return DB::table('bills as b')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers', 'customers.id', '=', 'c.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->whereIn('b.status', Bill::OPEN_STATUSES)->where('b.due_date', '<=', $cutoff)->where('b.due_date', '>', $oldest)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('sms_messages as m')
                ->where('m.kind', 'overdue_reminder')->whereRaw("m.subject = CONCAT('bill:', b.id)"))
            ->select('b.id')
            ->selectRaw('b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0) AS outstanding')
            ->orderBy('b.id')->get();
    }
}
