<?php

namespace App\Queries;

use App\Enums\AdjustmentType;
use App\Enums\BillStatus;
use App\Models\AccountAdjustment;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finance reports: aged debt per customer, and billing against collections per month.
 * Amounts are computed in PostgreSQL numeric arithmetic, never PHP floats.
 */
final class FinancialReports
{
    /** Age bands in days past due, as [label, from, to]; from/to inclusive, null = open-ended. */
    public const BANDS = [
        'current' => ['Not yet due', null, 0],
        'days_1_30' => ['1–30 days', 1, 30],
        'days_31_60' => ['31–60 days', 31, 60],
        'days_61_90' => ['61–90 days', 61, 90],
        'days_90_plus' => ['Over 90 days', 91, null],
    ];

    public function __construct(private AccountService $accounts) {}

    /**
     * Every unpaid charge still owed, with its customer, due date and amount outstanding: water bills
     * (due date), reconnection and new-service fees and debit/opening adjustments (charge date).
     */
    public function outstandingCharges(): Builder
    {
        $bills = DB::table('bills as b')->join('connections as c', 'c.id', '=', 'b.connection_id')->where('b.status', '<>', BillStatus::Void->value)
            ->selectRaw('c.customer_id, b.due_date AS due_date, b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0) AS outstanding');
        $fees = DB::table('reconnection_requests as r')
            ->selectRaw('r.customer_id, r.assessed_at AS due_date, r.fee_amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.reconnection_request_id = r.id), 0) AS outstanding');
        $serviceFees = DB::table('service_fees as f')->join('connections as c', 'c.id', '=', 'f.connection_id')
            ->selectRaw('c.customer_id, f.assessed_at AS due_date, f.standard_fee + f.piping_fee - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.service_fee_id = f.id), 0) AS outstanding')
            // Not a waived fee, nor an undone debit (below): counted as owed, the waive credit came off the oldest
            // band and a 61–90-day debtor showed as current.
            ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments w WHERE w.waives_service_fee_id = f.id)');
        $adjustments = DB::table('account_adjustments as d')->whereIn('d.type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value])
            ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments u WHERE u.undoes_adjustment_id = d.id)')
            // Due as everywhere else: an opening balance at once, a debit adjustment after its days to pay.
            ->selectRaw("d.customer_id, CASE WHEN d.type = 'OPENING_BALANCE' THEN CAST(d.adjustment_date AS DATE) ELSE CAST(d.adjustment_date AS DATE) + ".AccountService::ADJUSTMENT_DUE_DAYS.' END AS due_date, d.amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.account_adjustment_id = d.id), 0) AS outstanding');

        return DB::query()->fromSub($bills->unionAll($fees)->unionAll($serviceFees)->unionAll($adjustments), 'charges')
            ->where('outstanding', '>', 0);
    }

    /**
     * Customers owing money, with what they owe by age band (see BANDS), total, and account balance.
     *
     * Credit adjustments (write-offs, opening credits) lower the balance without settling charges, so the
     * charges alone overstate the debt (a written-off customer stayed here for ever, a refunded credit
     * showed as owed). Each customer's debt is capped at their balance, the credit taken off the oldest
     * band first, as payments are; customers left owing nothing drop off.
     */
    public function agedDebt(string $search = '', string $sort = 'total'): Builder
    {
        $excess = 'GREATEST(r.total - GREATEST(r.balance, 0), 0)';
        $older = ['days_90_plus' => '0', 'days_61_90' => 'r.days_90_plus', 'days_31_60' => '(r.days_90_plus + r.days_61_90)',
            'days_1_30' => '(r.days_90_plus + r.days_61_90 + r.days_31_60)', 'current' => '(r.days_90_plus + r.days_61_90 + r.days_31_60 + r.days_1_30)'];
        $query = DB::query()->fromSub($this->rawAgedDebt($search), 'r')
            ->select('r.id', 'r.name', 'r.customer_number', 'r.status', 'r.balance', 'r.oldest_due')
            ->selectRaw('LEAST(r.total, GREATEST(r.balance, 0)) AS total');
        foreach ($older as $band => $before) {
            $query->selectRaw("r.{$band} - LEAST(r.{$band}, GREATEST({$excess} - {$before}, 0)) AS {$band}");
        }
        $query->whereRaw('LEAST(r.total, GREATEST(r.balance, 0)) > 0');

        return $sort === 'oldest' ? $query->orderBy('r.oldest_due')->orderBy('r.id') : $query->orderByRaw('LEAST(r.total, GREATEST(r.balance, 0)) DESC')->orderBy('r.id');
    }

    /** Outstanding charges by customer and age band, before credit adjustments are taken into account. */
    private function rawAgedDebt(string $search): Builder
    {
        $today = BusinessDate::today()->toDateString();
        $query = DB::query()->fromSub($this->outstandingCharges(), 'o')
            ->join('customers', 'customers.id', '=', 'o.customer_id')
            ->leftJoinSub($this->accounts->balanceQuery(), 'balances', 'balances.customer_id', '=', 'customers.id')
            ->groupBy('customers.id', 'customers.name', 'customers.customer_number', 'customers.status', 'balances.balance')
            ->select('customers.id', 'customers.name', 'customers.customer_number', 'customers.status')
            ->selectRaw('COALESCE(balances.balance, 0) AS balance')
            ->selectRaw('SUM(o.outstanding) AS total')
            ->selectRaw('MIN(o.due_date) AS oldest_due')
            ->selectRaw('COALESCE(SUM(o.outstanding) FILTER (WHERE CAST(? AS DATE) - o.due_date <= 0), 0) AS current', [$today])
            ->selectRaw('COALESCE(SUM(o.outstanding) FILTER (WHERE CAST(? AS DATE) - o.due_date BETWEEN 1 AND 30), 0) AS days_1_30', [$today])
            ->selectRaw('COALESCE(SUM(o.outstanding) FILTER (WHERE CAST(? AS DATE) - o.due_date BETWEEN 31 AND 60), 0) AS days_31_60', [$today])
            ->selectRaw('COALESCE(SUM(o.outstanding) FILTER (WHERE CAST(? AS DATE) - o.due_date BETWEEN 61 AND 90), 0) AS days_61_90', [$today])
            ->selectRaw('COALESCE(SUM(o.outstanding) FILTER (WHERE CAST(? AS DATE) - o.due_date > 90), 0) AS days_90_plus', [$today]);
        if (($search = trim($search)) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('customers.name', 'ilike', $like)->orWhere('customers.customer_number', 'ilike', $like));
        }

        return $query;
    }

    /** @return array<string, string> band key => total across every customer, plus 'total' and 'customers' */
    public function agedDebtTotals(): array
    {
        $row = DB::query()->fromSub($this->agedDebt(), 'aged')
            ->selectRaw('COALESCE(SUM(current), 0) AS current, COALESCE(SUM(days_1_30), 0) AS days_1_30, COALESCE(SUM(days_31_60), 0) AS days_31_60')
            ->selectRaw('COALESCE(SUM(days_61_90), 0) AS days_61_90, COALESCE(SUM(days_90_plus), 0) AS days_90_plus, COALESCE(SUM(total), 0) AS total')
            ->selectRaw('COUNT(*) AS customers')->first();
        $totals = [];
        foreach ([...array_keys(self::BANDS), 'total'] as $key) {
            $totals[$key] = Decimal::normalize((string) $row->{$key});
        }

        return $totals + ['customers' => (string) (int) $row->customers];
    }

    /**
     * Per month: what was billed (water bills by the month they were issued, fees, debit adjustments less
     * billing corrections; opening balances excluded as they are not new billing), what was collected
     * (payments by Nairobi date), and how much of the month's water bills has been paid so far (billsPaid,
     * WaterBalance::billing). Money received was once divided by the bills issued in the same month, but bills
     * go out on the 26th–28th and are paid the next month: November read 11.8% and December 106%. The current
     * month is partial, and months before the first bill are left out. $last ends the months earlier than this
     * month (the WASREB report's financial year). $earlier adds the Google Sheet's bills and payments from before
     * the app (SheetHistory): for the app's own page, not for the regulator's report.
     *
     * @return array<int, array{month: CarbonImmutable, water: string, levies: string, fees: string, adjustments: string, billed: string, collected: string, billsPaid: string|null, billsDue: bool, partial: bool}>
     */
    public function billingAndCollections(int $months = 12, ?CarbonInterface $last = null, bool $earlier = false): array
    {
        $thisMonth = BusinessDate::today()->startOfMonth();
        $end = $last !== null ? CarbonImmutable::parse($last->toDateString())->startOfMonth() : $thisMonth;
        $start = $end->subMonths(max(1, $months) - 1);
        $from = $start->toDateString();
        $series = DB::query()->selectRaw("generate_series(CAST(? AS DATE), CAST(? AS DATE), INTERVAL '1 month')::date AS month", [$from, $end->toDateString()]);
        $tz = BusinessDate::timezone();
        // created_at holds UTC without a zone: the issue month is the Nairobi month.
        $water = DB::table('bills')->where('status', '<>', BillStatus::Void->value)->where('created_at', '>=', CarbonImmutable::parse($from.' 00:00:00', $tz)->utc()->format('Y-m-d H:i:s'))
            ->selectRaw("date_trunc('month', (created_at AT TIME ZONE 'UTC') AT TIME ZONE ?)::date AS month, SUM(total_charges) AS amount, SUM(levies_total) AS levies", [$tz])->groupByRaw('1');
        $reconnections = DB::table('reconnection_requests')->where('assessed_at', '>=', $from)
            ->selectRaw("date_trunc('month', assessed_at)::date AS month, SUM(fee_amount) AS amount")->groupByRaw('1');
        $serviceFees = DB::table('service_fees')->where('assessed_at', '>=', $from)
            ->selectRaw("date_trunc('month', assessed_at)::date AS month, SUM(standard_fee + piping_fee) AS amount")->groupByRaw('1');
        // A refund pays credit back to the customer: it is not billing.
        // A billing correction (an ordinary credit adjustment) takes billing back off; write-offs are debt given
        // up, and go-live opening credits are not billing. A 5,000 debit then its 5,000 correction added 5,000.
        $adjustments = DB::table('account_adjustments')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('type', AdjustmentType::DebitAdjustment->value)->where(fn ($q) => $q->whereNull('category')->orWhere('category', '<>', 'REFUND')))
                ->orWhere(fn ($q) => $q->where('type', AdjustmentType::CreditAdjustment->value)->whereNull('category')->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CUTOVER-%')))
                // An early payment discount gives billing back (and its taking back, a debit, bills it again).
                ->orWhere(fn ($q) => $q->where('type', AdjustmentType::CreditAdjustment->value)->where('category', AccountAdjustment::EARLY_DISCOUNT)))
            ->where('adjustment_date', '>=', $from)
            ->selectRaw("date_trunc('month', adjustment_date)::date AS month, SUM(CASE WHEN type = 'CREDIT_ADJUSTMENT' THEN -amount ELSE amount END) AS amount")->groupByRaw('1');
        // Payments are UTC instants; months are Nairobi calendar months. As in the accountant's month journal
        // (CashUp): money counts in the month it was received and a reversal in the month it was made, so a
        // later reversal never rewrites a closed month. A payment moved between customers is the same money.
        $received = DB::table('payments')->whereNull('transferred_from_payment_id')->where('paid_at', '>=', BusinessDate::instant($start))
            ->selectRaw("date_trunc('month', paid_at AT TIME ZONE ?)::date AS month, amount", [$tz]);
        $reversed = DB::table('payments')->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('reversed_at', '>=', BusinessDate::instant($start))
            ->selectRaw("date_trunc('month', reversed_at AT TIME ZONE ?)::date AS month, -amount AS amount", [$tz]);
        $money = $received->unionAll($reversed);
        if ($earlier) {
            $money->unionAll(DB::table('sheet_payments')->where('paid_on', '>=', $from)->selectRaw("date_trunc('month', paid_on)::date AS month, amount"));
            $issued = $water->unionAll(SheetHistory::bills()->where('h.billed_on', '>=', $from)
                ->selectRaw("date_trunc('month', h.billed_on)::date AS month, SUM(h.total_charges) AS amount, 0 AS levies")->groupByRaw('1'));
            $water = DB::query()->fromSub($issued, 'issued')->groupBy('month')->selectRaw('month, SUM(amount) AS amount, SUM(levies) AS levies');
        }
        $paid = DB::query()->fromSub($money, 'money')->groupBy('month')->selectRaw('month, SUM(amount) AS amount');

        $rows = DB::query()->fromSub($series, 's')
            ->leftJoinSub($water, 'water', 'water.month', '=', 's.month')
            ->leftJoinSub($reconnections, 'reconnection', 'reconnection.month', '=', 's.month')
            ->leftJoinSub($serviceFees, 'service', 'service.month', '=', 's.month')
            ->leftJoinSub($adjustments, 'adjustment', 'adjustment.month', '=', 's.month')
            ->leftJoinSub($paid, 'paid', 'paid.month', '=', 's.month')
            ->orderBy('s.month')
            ->selectRaw('s.month, COALESCE(water.amount, 0) AS water, COALESCE(water.levies, 0) AS levies, COALESCE(reconnection.amount, 0) + COALESCE(service.amount, 0) AS fees, COALESCE(adjustment.amount, 0) AS adjustments, COALESCE(paid.amount, 0) AS collected')
            ->get();

        $balance = app(WaterBalance::class);
        $bills = collect(($earlier ? $balance->withEarlier() : $balance)->billing($start, $end))->keyBy(fn (array $month): string => $month['period']->format('Y-m'));
        $mapped = $rows->map(function ($row) use ($thisMonth, $bills): array {
            $collected = Decimal::normalize((string) $row->collected);
            $billed = Decimal::add(Decimal::add((string) $row->water, (string) $row->fees), (string) $row->adjustments);
            $month = CarbonImmutable::parse($row->month);
            $partial = $month->format('Y-m') === $thisMonth->format('Y-m'); // calendar months, not instants (UTC vs Nairobi)

            return [
                'month' => $month,
                'water' => Decimal::normalize((string) $row->water),
                // Of the water bills, the levies (billing engine, part 2): often owed on to someone else.
                'levies' => Decimal::normalize((string) $row->levies),
                'fees' => Decimal::normalize((string) $row->fees),
                'adjustments' => Decimal::normalize((string) $row->adjustments),
                'billed' => $billed,
                'collected' => $collected,
                // Of that month's water bills, the share paid so far; billsDue once every one is past its due date.
                'billsPaid' => ($b = $bills->get($month->format('Y-m'))) !== null && Decimal::compare($b['billed'], '0') > 0
                    ? Decimal::normalize(bcdiv(Decimal::multiply($b['paid'], '100', 4), Decimal::normalize($b['billed'], 4), 4), 1) : null,
                'billsDue' => (bool) ($b['due'] ?? false),
                'partial' => $partial,
            ];
        })->values();
        // Leave out the empty months before anything was billed or collected.
        $first = $mapped->search(fn (array $row): bool => $row['billed'] !== '0.00' || $row['collected'] !== '0.00');

        return $first === false ? [] : $mapped->slice($first)->values()->all();
    }
}
