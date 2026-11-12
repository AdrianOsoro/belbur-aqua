<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceInterruption;
use App\Models\WorkOrder;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The administrator's home page: how this month is going and what needs doing today.
 * Figures are for the current Nairobi calendar month.
 */
final class AdminOverview
{
    /** How many rows each worklist shows; each links to the full screen. */
    public const WORKLIST_SIZE = 6;

    public function __construct(private BillingRun $billingRun, private DataHealthReport $health) {}

    /**
     * @return array{
     *     month: CarbonImmutable,
     *     monthStatus: string,
     *     readingsDone: int,
     *     readingsExpected: int,
     *     billed: string,
     *     estimatedBills: int,
     *     collected: string,
     *     activeCustomers: int,
     *     disconnected: int,
     *     toRead: Collection<int, \stdClass>,
     *     overdueAccounts: Collection<int, \stdClass>,
     *     overdueCount: int,
     *     overdueTotal: string,
     *     reconnections: Collection<int, ReconnectionRequest>,
     *     pendingReconnections: int,
     *     checklist: list<array{key: string, tone: string, icon: string, text: string, action: string, url: string, rows: list<array{label: string, detail: string, url: string}>}>,
     *     interruptions: \Illuminate\Database\Eloquent\Collection<int, ServiceInterruption>,
     *     jobs: array{open: int, urgent: int, overdue: int},
     *     health: array{openIssues: int, urgentIssues: int, newIssues: int, integrityFailures: int}
     * }
     */
    public function data(): array
    {
        $today = BusinessDate::today();
        $month = $today->startOfMonth();
        $run = $this->billingRun->summary($month);

        // Payment instants are stored in UTC; the month boundaries are Nairobi midnights.
        $collected = Payment::query()->counted()
            ->where('paid_at', '>=', BusinessDate::instant($month))
            ->where('paid_at', '<', BusinessDate::instant($month->addMonth()))
            ->sum('amount');

        // The worklist rows carry the full count and total (window functions run before LIMIT),
        // so the overdue figures cost one scan instead of three.
        $overdue = DB::query()->fromSub($this->overdueByCustomer($today), 'o')
            ->select('o.*')
            ->selectRaw('COUNT(*) OVER () AS overdue_count, SUM(o.overdue) OVER () AS overdue_total')
            ->orderByDesc('overdue')->orderBy('id')
            ->limit(self::WORKLIST_SIZE)
            ->get();
        $overdueCount = (int) ($overdue->first()->overdue_count ?? 0);
        $overdueTotal = Decimal::normalize((string) ($overdue->first()->overdue_total ?? '0'));
        $overdue->each(function (\stdClass $row): void {
            unset($row->overdue_count, $row->overdue_total);
        });

        return [
            'month' => $month,
            'monthStatus' => $run['status'],
            'readingsDone' => $run['billed_connections'],
            'readingsExpected' => $run['billed_connections'] + $run['missing_readings'],
            'billed' => $run['total_charges'],
            'estimatedBills' => $run['estimated'],
            'collected' => Decimal::normalize((string) $collected),
            'activeCustomers' => Customer::query()->where('status', 'ACTIVE')->count(),
            // Counted as on the Customers page: active customers with a disconnected connection.
            'disconnected' => Customer::query()->where('status', 'ACTIVE')
                ->whereHas('connections', fn ($q) => $q->where('status', 'DISCONNECTED'))->count(),
            'toRead' => collect($this->billingRun->missingReadings($month, self::WORKLIST_SIZE)->items()),
            'overdueAccounts' => $overdue,
            'overdueCount' => $overdueCount,
            'overdueTotal' => $overdueTotal,
            'reconnections' => ReconnectionRequest::query()->where('status', 'APPROVED')
                ->with('connection.customer')->oldest('updated_at')->limit(self::WORKLIST_SIZE)->get(),
            'pendingReconnections' => ReconnectionRequest::query()->where('status', 'PENDING')->count(),
            'readyToReconnect' => ($checklist = app(TodayChecklist::class))->readyToReconnect()->count(),
            'checklist' => $checklist->items($run['missing_readings']),
            'interruptions' => ServiceInterruption::query()->unresolved()->where('starts_at', '<=', BusinessDate::instant(now()->addDays(7)))->orderBy('starts_at')->get(),
            'jobs' => [
                'open' => WorkOrder::query()->open()->count(),
                'urgent' => WorkOrder::query()->open()->where('priority', 'URGENT')->count(),
                'overdue' => WorkOrder::query()->open()->where('due_on', '<', $today->toDateString())->count(),
            ],
            'health' => array_intersect_key($this->health->summary(), array_flip(['openIssues', 'urgentIssues', 'newIssues', 'integrityFailures'])),
        ];
    }

    /**
     * Customers with water bills past their due date and not fully paid: amount and oldest due date.
     * Bill status is kept current by every allocation write (and checked by Data Health), so only
     * UNPAID and PARTIALLY_PAID bills are read; the outstanding amount is still computed from allocations.
     */
    private function overdueByCustomer(CarbonImmutable $today): Builder
    {
        $unpaid = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->leftJoin('payment_allocations', 'payment_allocations.bill_id', '=', 'bills.id')
            ->whereIn('bills.status', Bill::OPEN_STATUSES)
            ->where('bills.due_date', '<', $today->toDateString())
            ->groupBy('bills.id', 'bills.total_charges', 'bills.due_date', 'connections.customer_id')
            ->havingRaw('bills.total_charges > COALESCE(SUM(payment_allocations.amount), 0)')
            ->selectRaw('connections.customer_id, bills.due_date, bills.total_charges - COALESCE(SUM(payment_allocations.amount), 0) AS outstanding');

        return DB::query()->fromSub($unpaid, 'unpaid')
            ->join('customers', 'customers.id', '=', 'unpaid.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->groupBy('customers.id', 'customers.name', 'customers.customer_number')
            ->selectRaw('customers.id, customers.name, customers.customer_number, SUM(unpaid.outstanding) AS overdue, MIN(unpaid.due_date) AS since');
    }
}
