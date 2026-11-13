<?php

namespace App\Queries;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceInterruption;
use App\Models\WorkOrder;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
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
        // Readings and bills: the month being read (in early November, October). Money: this calendar month.
        $month = ReadingRound::openMonth();
        $calendarMonth = $today->startOfMonth();
        // The agent's round: active connections only, as on the list below (a disconnected meter's final bill
        // is for the billing run, and counted it as "to read" though no one would read it).
        $run = $this->billingRun->summary($month, includeDisconnected: false);

        // Payment instants are stored in UTC; the month boundaries are Nairobi midnights.
        // As the finance report: money received this month less payments reversed this month (a transfer moves
        // money between accounts, so neither side counts). Counting only payments still standing changed a
        // past month's figure whenever an old payment was reversed.
        $from = BusinessDate::instant($calendarMonth);
        $to = BusinessDate::instant($calendarMonth->addMonth());
        $collected = Decimal::subtract(
            Decimal::normalize((string) Payment::query()->whereNull('transferred_from_payment_id')->where('paid_at', '>=', $from)->where('paid_at', '<', $to)->sum('amount')),
            Decimal::normalize((string) Payment::query()->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('reversed_at', '>=', $from)->where('reversed_at', '<', $to)->sum('amount')),
        );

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
            'calendarMonth' => $calendarMonth,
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
     * Customers owing something past its due date (AccountService::overdueChargesQuery: water bills, opening
     * and debit balances), capped at what they really owe for water: the dashboard listed customers in
     * credit as overdue, and left out opening arrears.
     */
    private function overdueByCustomer(CarbonImmutable $today): Builder
    {
        $accounts = app(AccountService::class);
        $overdue = $accounts->overdueChargesQuery($today->toDateString(), false);
        $candidates = array_map('intval', (clone $overdue)->pluck('customer_id')->all());

        return DB::query()->fromSub($overdue, 'unpaid')
            ->join('customers', 'customers.id', '=', 'unpaid.customer_id')
            ->leftJoinSub($accounts->overdueWaterArrearsQuery($candidates), 'arrears', 'arrears.customer_id', '=', 'unpaid.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->whereRaw('LEAST(unpaid.overdue, COALESCE(arrears.arrears, 0)) > 0')
            ->selectRaw('customers.id, customers.name, customers.customer_number, LEAST(unpaid.overdue, COALESCE(arrears.arrears, 0)) AS overdue, unpaid.since');
    }
}
