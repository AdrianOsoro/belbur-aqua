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

    public function __construct(private BillingRun $billingRun, private DataHealthReport $health, private WaterBalance $water) {}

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
     *     overdueLong: int,
     *     history: list<array{month: CarbonImmutable, billed: string, paid: string, share: float|null, due: bool}>,
     *     latestBills: array{month: CarbonImmutable, billed: string, paid: string, share: float|null, due: bool}|null,
     *     previousBills: array{month: CarbonImmutable, billed: string, paid: string, share: float|null, due: bool}|null,
     *     reconnections: Collection<int, ReconnectionRequest>,
     *     pendingReconnections: int,
     *     checklist: list<array{key: string, tone: string, icon: string, text: string, action: string, url: string, rows: list<array{label: string, detail: string, url: string, dismiss?: string}>}>,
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
        // The month the app took over in: what the Google Sheet had already received counts too.
        $collected = Decimal::add($collected, SheetHistory::received($calendarMonth, $calendarMonth->addMonth()));

        // The worklist rows carry the full count and total (window functions run before LIMIT),
        // so the overdue figures cost one scan instead of three.
        $overdue = DB::query()->fromSub($this->overdueByCustomer($today), 'o')
            ->select('o.*')
            ->selectRaw('COUNT(*) OVER () AS overdue_count, SUM(o.overdue) OVER () AS overdue_total, SUM(CASE WHEN o.since <= ? THEN 1 ELSE 0 END) OVER () AS overdue_long', [$today->subDays((int) config('billing.collections.disconnect_after_days', 30))->toDateString()])
            ->orderByDesc('overdue')->orderBy('id')
            ->limit(self::WORKLIST_SIZE)
            ->get();
        $overdueCount = (int) ($overdue->first()->overdue_count ?? 0);
        $overdueTotal = Decimal::normalize((string) ($overdue->first()->overdue_total ?? '0'));
        $overdueLong = (int) ($overdue->first()->overdue_long ?? 0);
        $overdue->each(function (\stdClass $row): void {
            unset($row->overdue_count, $row->overdue_total, $row->overdue_long);
        });

        // Six bill months: each month's water bills and how much of them is paid so far. Money received in a month
        // was once set against the bills issued that month, but bills go out on the 26th–28th and are paid in the
        // next month: November read 12% collected and December 106%, and the ring said "nothing billed" for most
        // of every month.
        $history = array_map(fn (array $m): array => [
            'month' => $m['period'], 'billed' => $m['billed'], 'paid' => $m['paid'],
            'share' => self::rate($m['paid'], $m['billed']), 'due' => $m['due'],
        ], $this->water->withEarlier()->billing($calendarMonth->subMonths(5), $calendarMonth));
        $billedMonths = array_values(array_filter($history, fn (array $m): bool => Decimal::compare($m['billed'], '0') > 0));
        $latestBills = $billedMonths === [] ? null : $billedMonths[count($billedMonths) - 1];
        $previousBills = count($billedMonths) < 2 ? null : $billedMonths[count($billedMonths) - 2];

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
            'toRead' => $this->billingRun->firstMissingReadings($month, self::WORKLIST_SIZE),
            'overdueAccounts' => $overdue,
            'overdueCount' => $overdueCount,
            'overdueTotal' => $overdueTotal,
            'overdueLong' => $overdueLong,
            'history' => $history,
            'latestBills' => $latestBills,
            'previousBills' => $previousBills,
            'reconnections' => ReconnectionRequest::query()->where('status', 'APPROVED')
                ->with('connection.customer')->oldest('updated_at')->limit(self::WORKLIST_SIZE)->get(),
            'pendingReconnections' => ReconnectionRequest::query()->where('status', 'PENDING')->count(),
            'readyToReconnect' => ($checklist = app(TodayChecklist::class))->readyToReconnect()->count(),
            'checklist' => $checklist->forOverview($run['missing_readings']),
            'interruptions' => ServiceInterruption::query()->unresolved()->where('starts_at', '<=', BusinessDate::instant(now()->addDays(7)))->orderBy('starts_at')->get(),
            'jobs' => [
                'open' => WorkOrder::query()->open()->count(),
                'urgent' => WorkOrder::query()->open()->where('priority', 'URGENT')->count(),
                'overdue' => WorkOrder::query()->open()->where('due_on', '<', $today->toDateString())->count(),
            ],
            'health' => array_intersect_key($this->health->summary(), array_flip(['openIssues', 'urgentIssues', 'newIssues', 'integrityFailures'])),
        ];
    }

    /** Paid as a share of billed, in percent; null when nothing was billed. */
    private static function rate(string $collected, string $billed): ?float
    {
        return Decimal::compare($billed, '0') > 0 ? round((float) bcdiv(bcmul(Decimal::normalize($collected), '100', 4), Decimal::normalize($billed), 4), 1) : null;
    }

    /**
     * Customers owing something past its due date (AccountService::overdueChargesQuery: water bills, opening
     * and debit balances), capped at what they really owe for water: the dashboard listed customers in
     * credit as overdue, and left out opening arrears.
     */
    private function overdueByCustomer(CarbonImmutable $today): Builder
    {
        $accounts = app(AccountService::class);
        // (Already capped per charge at what is owed for water: overdueChargesQuery.)
        $overdue = $accounts->overdueChargesQuery($today->toDateString(), false);

        return DB::query()->fromSub($overdue, 'unpaid')
            ->join('customers', 'customers.id', '=', 'unpaid.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->where('unpaid.overdue', '>', 0)
            ->selectRaw('customers.id, customers.name, customers.customer_number, unpaid.overdue AS overdue, unpaid.since');
    }
}
