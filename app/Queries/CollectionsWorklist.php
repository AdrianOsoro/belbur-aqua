<?php

namespace App\Queries;

use App\Models\Bill;
use App\Services\AccountService;
use App\Services\CollectionAgreementService;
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

        $min = (string) config('billing.collections.disconnect_min_arrears', '1000.00');
        // Overdue bills count only as far as the customer really owes: credit adjustments (an opening
        // credit, a write-off) reduce the balance without settling bills.
        $owed = 'LEAST(o.overdue, COALESCE(balances.balance, 0))';

        return DB::query()->fromSub($overdue, 'o')
            ->join('customers', 'customers.id', '=', 'o.customer_id')
            ->leftJoinSub(app(AccountService::class)->balanceQuery(), 'balances', 'balances.customer_id', '=', 'o.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->whereRaw("{$owed} >= ?", [$min])
            ->select('customers.id', 'customers.name', 'customers.customer_number', 'customers.phone', 'o.since')
            ->selectRaw("{$owed} AS overdue")
            ->selectSub(DB::table('connections')->select('id')->whereColumn('customer_id', 'customers.id')->where('status', 'ACTIVE')->orderBy('id')->limit(1), 'connection_id')
            ->selectSub(DB::table('sms_messages')->selectRaw('MAX(created_at)')->whereColumn('customer_id', 'customers.id')->where('kind', 'disconnection_warning'), 'warned_at')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('connections')->whereColumn('customer_id', 'customers.id')->where('status', 'ACTIVE'))
            // Customers on an agreed payment plan or a collections hold are left alone on purpose.
            ->where(fn (Builder $q) => CollectionAgreementService::excludeProtected($q));
    }

    /**
     * Customers kept out of collections by an active plan or hold, with why.
     *
     * @return Collection<int, \stdClass>
     */
    public function protectedCustomers(): Collection
    {
        $today = BusinessDate::today()->toDateString();

        return DB::table('customers')
            ->leftJoin('payment_arrangements as pa', fn ($join) => $join->on('pa.customer_id', '=', 'customers.id')->where('pa.status', 'ACTIVE'))
            ->leftJoin('collection_holds as ch', fn ($join) => $join->on('ch.customer_id', '=', 'customers.id')->whereNull('ch.released_at')->where('ch.until', '>=', $today))
            ->where(fn (Builder $q) => $q->whereNotNull('pa.id')->orWhereNotNull('ch.id'))
            ->select('customers.id', 'customers.name', 'customers.customer_number', 'pa.id as plan_id', 'pa.total_amount as plan_total', 'pa.created_at as plan_since', 'ch.until as hold_until', 'ch.reason as hold_reason')
            ->orderBy('customers.name')->get();
    }

    /**
     * Most overdue first. With $notSentOnly, only those not yet on the field job list.
     *
     * @return LengthAwarePaginator<int, object>
     */
    public function paginate(int $perPage = 25, string $pageName = 'duePage', bool $notSentOnly = false): LengthAwarePaginator
    {
        return DB::query()->fromSub($this->dueForDisconnection(), 'due')
            ->when($notSentOnly, fn (Builder $q) => $this->whereNotSent($q))
            ->orderByDesc('overdue')->orderBy('id')->paginate($perPage, pageName: $pageName);
    }

    /**
     * The connections of the due list in its order (most overdue first), for working through it one by
     * one or selecting them all.
     *
     * @return list<int>
     */
    public function queue(bool $notSentOnly = false, int $limit = 500): array
    {
        return array_values(DB::query()->fromSub($this->dueForDisconnection(), 'due')
            ->when($notSentOnly, fn (Builder $q) => $this->whereNotSent($q))
            ->whereNotNull('connection_id')->orderByDesc('overdue')->orderBy('id')->limit($limit)
            ->pluck('connection_id')->map(fn ($id) => (int) $id)->all());
    }

    /** Customers due for disconnection with no open disconnection job yet. */
    public function unsentCount(): int
    {
        return $this->whereNotSent(DB::query()->fromSub($this->dueForDisconnection(), 'due'))->count();
    }

    /**
     * The most overdue customers not yet on the field list, for the dashboard.
     *
     * @return Collection<int, \stdClass>
     */
    public function unsent(int $limit = 10): Collection
    {
        return $this->whereNotSent(DB::query()->fromSub($this->dueForDisconnection(), 'due'))
            ->orderByDesc('overdue')->orderBy('id')->limit($limit)->get();
    }

    private function whereNotSent(Builder $query): Builder
    {
        return $query->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('work_orders as w')
            ->whereColumn('w.connection_id', 'due.connection_id')->where('w.type', 'DISCONNECTION')->whereIn('w.status', ['OPEN', 'IN_PROGRESS']));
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
            ->where(fn (Builder $q) => CollectionAgreementService::excludeProtected($q))
            // Nobody is reminded who owes nothing overall (credit adjustments do not settle bills).
            ->joinSub(app(AccountService::class)->balanceQuery(), 'bal', 'bal.customer_id', '=', 'customers.id')
            ->where('bal.balance', '>', 0)
            ->whereIn('b.status', Bill::OPEN_STATUSES)->where('b.due_date', '<=', $cutoff)->where('b.due_date', '>', $oldest)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('sms_messages as m')
                ->where('m.kind', 'overdue_reminder')->whereRaw("m.subject = CONCAT('bill:', b.id)"))
            ->select('b.id')
            ->selectRaw('b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0) AS outstanding')
            ->orderBy('b.id')->get();
    }
}
