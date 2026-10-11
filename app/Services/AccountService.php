<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountService
{
    private function nonNegative(string $value): string
    {
        return Decimal::compare($value, '0.00') < 0 ? '0.00' : $value;
    }

    /**
     * Return all bills belonging to a customer,
     * including payment allocations.
     *
     * @return Collection<int, Bill>
     */
    public function bills(Customer $customer): Collection
    {
        return Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->with([
                'connection',
                'paymentAllocations',
            ])
            ->orderByDesc('billing_period')
            ->get();
    }

    /**
     * Return all payments received from a customer.
     *
     * @return Collection<int, Payment>
     */
    public function payments(Customer $customer): Collection
    {
        return Payment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->with([
                'connection',
                'allocations',
            ])
            ->orderByDesc('paid_at')
            ->get();
    }

    /**
     * Return all account adjustments belonging
     * to a customer.
     *
     * @return Collection<int, AccountAdjustment>
     */
    public function adjustments(
        Customer $customer
    ): Collection {
        return AccountAdjustment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->with('connection')
            ->orderBy('adjustment_date')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Amount of a bill that has actually been paid.
     */
    public function billPaid(Bill $bill): string
    {
        return $bill->paymentAllocations->reduce(
            fn (string $total, $allocation) => Decimal::add($total, $allocation->amount),
            '0.00'
        );
    }

    /**
     * Amount still outstanding on a bill.
     */
    public function billOutstanding(Bill $bill): string
    {
        return $this->nonNegative(Decimal::subtract((string) $bill->total_charges, $this->billPaid($bill)));
    }

    /**
     * Total value of bills issued to the customer.
     *
     * @param  Collection<int, Bill>  $bills
     */
    public function totalBilled(Collection $bills): string
    {
        return $bills->reduce(
            fn (string $total, $item) => Decimal::add($total, $item->total_charges),
            '0.00'
        );
    }

    /**
     * Total money actually received from customer.
     *
     * This includes money that has not yet been
     * allocated to a bill.
     *
     * @param  Collection<int, Payment>  $payments
     */
    public function totalPaymentsReceived(
        Collection $payments
    ): string {
        return $payments->reduce(
            fn (string $total, $item) => Decimal::add($total, $item->amount),
            '0.00'
        );
    }

    /**
     * Total amount allocated from payments to bills.
     *
     * @param  Collection<int, Payment>  $payments
     */
    public function totalAllocated(
        Collection $payments
    ): string {
        return $payments->reduce(
            fn (string $total, $item) => Decimal::add($total, $item->allocations->reduce(fn (string $sum, $allocation) => Decimal::add($sum, $allocation->amount), '0.00')),
            '0.00'
        );
    }

    /**
     * Customer money received but not yet allocated
     * to a bill.
     *
     * This represents customer credit/unallocated
     * payment rather than bill settlement.
     *
     * @param  Collection<int, Payment>  $payments
     */
    public function unallocatedCredit(
        Collection $payments
    ): string {
        return $this->nonNegative(Decimal::subtract($this->totalPaymentsReceived($payments), $this->totalAllocated($payments)));
    }

    /**
     * Total amount still outstanding across bills.
     *
     * @param  Collection<int, Bill>  $bills
     */
    public function totalOutstanding(
        Collection $bills
    ): string {
        return $bills->reduce(
            fn (string $total, $item) => Decimal::add($total, $this->billOutstanding($item)),
            '0.00'
        );
    }

    /**
     * Produce the complete account summary.
     *
     * @return array{total_billed: string, total_payments_received: string, total_allocated: string, unallocated_credit: string, total_outstanding: string, account_balance: string}
     */
    public function summary(Customer $customer): array
    {
        // Collapse allocations to one row per bill before summing charges. Outstanding
        // is clamped per bill, not after summing the customer's over/underpayments.
        $billBalances = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->leftJoin('payment_allocations', 'payment_allocations.bill_id', '=', 'bills.id')
            ->where('connections.customer_id', $customer->id)
            ->groupBy('bills.id', 'bills.total_charges')
            ->selectRaw('bills.total_charges, GREATEST(bills.total_charges - COALESCE(SUM(payment_allocations.amount), 0), 0) AS outstanding');

        $billTotals = DB::query()->fromSub($billBalances, 'bill_balances')
            ->selectRaw('COALESCE(SUM(total_charges), 0) AS total_billed, COALESCE(SUM(outstanding), 0) AS total_outstanding');
        $paymentTotals = DB::table('payments')
            ->where('customer_id', $customer->id)
            ->selectRaw('COALESCE(SUM(amount), 0) AS total_payments_received');
        $allocationTotals = DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.customer_id', $customer->id)
            ->selectRaw('COALESCE(SUM(payment_allocations.amount), 0) AS total_allocated');
        $adjustmentTotals = DB::table('account_adjustments')
            ->where('customer_id', $customer->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN type IN ('OPENING_BALANCE', 'DEBIT_ADJUSTMENT') THEN amount ELSE 0 END), 0) AS total_debits, COALESCE(SUM(CASE WHEN type = 'CREDIT_ADJUSTMENT' THEN amount ELSE 0 END), 0) AS total_credits");

        // Each aggregate returns exactly one row, including for an empty account.
        // One statement gives every total the same MVCC snapshot at READ COMMITTED.
        /** @var object{total_billed: numeric-string, total_outstanding: numeric-string, total_payments_received: numeric-string, total_allocated: numeric-string, total_debits: numeric-string, total_credits: numeric-string} $totals */
        $totals = DB::query()->fromSub($billTotals, 'bill_totals')
            ->crossJoinSub($paymentTotals, 'payment_totals')
            ->crossJoinSub($allocationTotals, 'allocation_totals')
            ->crossJoinSub($adjustmentTotals, 'adjustment_totals')
            ->select('bill_totals.*', 'payment_totals.*', 'allocation_totals.*', 'adjustment_totals.*')
            ->first();

        $totalBilled = Decimal::normalize((string) $totals->total_billed);
        $totalPayments = Decimal::normalize((string) $totals->total_payments_received);
        $totalAllocated = Decimal::normalize((string) $totals->total_allocated);
        $totalOutstanding = Decimal::normalize((string) $totals->total_outstanding);
        $totalDebits = Decimal::normalize((string) $totals->total_debits);
        $totalCredits = Decimal::normalize((string) $totals->total_credits);

        return [
            'total_billed' => $totalBilled,
            'total_payments_received' => $totalPayments,
            'total_allocated' => $totalAllocated,
            'unallocated_credit' => $this->nonNegative(Decimal::subtract($totalPayments, $totalAllocated)),
            'total_outstanding' => $totalOutstanding,
            'account_balance' => Decimal::subtract(Decimal::subtract(Decimal::add($totalBilled, $totalDebits), $totalPayments), $totalCredits),
        ];
    }

    /**
     * Current overall customer account balance.
     *
     * Positive = customer owes Belbur.
     * Negative = customer has credit.
     */
    public function accountBalance(
        Customer $customer
    ): string {
        return $this->accountBalances([$customer->id])->get($customer->id, '0.00');
    }

    /**
     * Current account balances keyed by customer ID, using one snapshot per batch.
     *
     * @param  iterable<int>  $customerIds
     * @return Collection<int, numeric-string>
     */
    public function accountBalances(iterable $customerIds): Collection
    {
        $ids = collect($customerIds)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        // The builder casts integer IDs safely; inlining avoids multiplying the
        // batch's bound-parameter count across all three union branches.
        $billed = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->whereIntegerInRaw('connections.customer_id', $ids)
            ->selectRaw('connections.customer_id, SUM(bills.total_charges) AS amount')
            ->groupBy('connections.customer_id');
        $payments = DB::table('payments')
            ->whereIntegerInRaw('customer_id', $ids)
            ->selectRaw('customer_id, -SUM(amount) AS amount')
            ->groupBy('customer_id');
        $adjustments = DB::table('account_adjustments')
            ->whereIntegerInRaw('customer_id', $ids)
            ->whereIn('type', ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT', 'CREDIT_ADJUSTMENT'])
            ->selectRaw("customer_id, SUM(CASE WHEN type = 'CREDIT_ADJUSTMENT' THEN -amount ELSE amount END) AS amount")
            ->groupBy('customer_id');

        // UNION ALL keeps the independent financial sources from multiplying each
        // other, and SQL NUMERIC arithmetic keeps cents exact without PHP floats.
        $balances = DB::query()
            ->fromSub($billed->unionAll($payments)->unionAll($adjustments), 'account_amounts')
            ->selectRaw('customer_id, SUM(amount) AS balance')
            ->groupBy('customer_id')
            ->pluck('balance', 'customer_id');

        return $ids->mapWithKeys(fn ($id) => [$id => Decimal::normalize((string) $balances->get($id, '0.00'))]);
    }

    /** @return LengthAwarePaginator<int, Bill> */
    public function paginatedBills(
        Customer $customer,
        int $perPage = 25,
        string $pageName = 'billsPage'
    ): LengthAwarePaginator {
        return Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->with('connection:id,connection_number')
            ->withSum('paymentAllocations as allocated_amount', 'amount')
            ->orderByDesc('billing_period')
            ->orderByDesc('id')
            ->paginate(
                perPage: $perPage,
                pageName: $pageName
            );
    }

    /** @return LengthAwarePaginator<int, Payment> */
    public function paginatedPayments(
        Customer $customer,
        int $perPage = 25,
        string $pageName = 'paymentsPage'
    ): LengthAwarePaginator {
        return Payment::query()
            ->where('customer_id', $customer->id)
            ->with('connection:id,connection_number')
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(
                perPage: $perPage,
                pageName: $pageName
            );
    }

    /** @return LengthAwarePaginator<int, array{date: string, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string}> */
    public function paginatedLedger(
        Customer $customer,
        int $perPage = 50,
        string $pageName = 'statementPage'
    ): LengthAwarePaginator {
        $query = $this->ledgerQuery($customer);
        $page = Paginator::resolveCurrentPage($pageName);
        $totals = DB::query()->fromSub(clone $query, 'ledger_count')
            ->selectRaw('COUNT(*) AS total');

        // Keep the lifetime window before LIMIT/OFFSET: moving pagination inside
        // this window would reset later pages to zero without an opening balance.
        $ledgerPage = DB::query()
            ->fromSub($query, 'ledger_entries')
            ->select('*')
            ->selectRaw(
                'SUM(debit - credit) OVER (ORDER BY entry_date, sort_time, entry_order, entry_id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS balance'
            )
            ->orderBy('entry_date')
            ->orderBy('sort_time')
            ->orderBy('entry_order')
            ->orderBy('entry_id')
            ->forPage($page, $perPage);

        // The left join retains the total even for an empty/out-of-range page.
        // Count and running balances must be read by the same SQL statement.
        $snapshot = DB::query()->fromSub($totals, 'ledger_totals')
            ->leftJoinSub($ledgerPage, 'ledger_page', fn (JoinClause $join) => $join->whereRaw('1 = 1'))
            ->select('ledger_page.*', 'ledger_totals.total')
            ->orderBy('ledger_page.entry_date')
            ->orderBy('ledger_page.sort_time')
            ->orderBy('ledger_page.entry_order')
            ->orderBy('ledger_page.entry_id')
            ->get();
        $total = (int) $snapshot->first()?->total;

        /** @var Collection<int, object{entry_date: string, type: string, reference: string, connection: string|null, debit: numeric-string, credit: numeric-string, balance: numeric-string}> $ledgerRows */
        $ledgerRows = $snapshot->whereNotNull('entry_id')->values();
        $rows = $ledgerRows->map(fn ($entry) => [
            'date' => $entry->entry_date,
            'type' => $entry->type,
            'reference' => $entry->reference,
            'connection' => $entry->connection,
            'debit' => Decimal::normalize((string) $entry->debit),
            'credit' => Decimal::normalize((string) $entry->credit),
            'balance' => Decimal::normalize((string) $entry->balance),
        ]);

        return new Paginator(
            $rows,
            $total,
            $perPage,
            $page,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ]
        );
    }

    private function ledgerQuery(Customer $customer): Builder
    {
        $bills = DB::table('bills')
            ->join(
                'connections',
                'connections.id',
                '=',
                'bills.connection_id'
            )
            ->where('connections.customer_id', $customer->id)
            ->selectRaw(
                "bills.id AS entry_id, bills.billing_period AS entry_date, bills.created_at AS sort_time, 1 AS entry_order, 'BILL' AS type, bills.bill_number AS reference, connections.connection_number AS connection, bills.total_charges AS debit, CAST(0 AS DECIMAL(12, 2)) AS credit"
            );

        // created_at stores UTC wall-clock timestamps without a timezone. Use
        // that same type for paid_at so UNION cannot reinterpret them using the
        // PostgreSQL session timezone, including payment dates near midnight.
        $payments = DB::table('payments')
            ->leftJoin(
                'connections',
                'connections.id',
                '=',
                'payments.connection_id'
            )
            ->where('payments.customer_id', $customer->id)
            ->selectRaw(
                "payments.id AS entry_id, CAST(payments.paid_at AT TIME ZONE 'UTC' AS DATE) AS entry_date, payments.paid_at AT TIME ZONE 'UTC' AS sort_time, 2 AS entry_order, 'PAYMENT' AS type, COALESCE(payments.transaction_reference, payments.payment_number) AS reference, connections.connection_number AS connection, CAST(0 AS DECIMAL(12, 2)) AS debit, payments.amount AS credit"
            );

        $adjustments = DB::table('account_adjustments')
            ->leftJoin(
                'connections',
                'connections.id',
                '=',
                'account_adjustments.connection_id'
            )
            ->where(
                'account_adjustments.customer_id',
                $customer->id
            )
            ->selectRaw(
                "account_adjustments.id AS entry_id, account_adjustments.adjustment_date AS entry_date, account_adjustments.created_at AS sort_time, 3 AS entry_order, account_adjustments.type AS type, COALESCE(account_adjustments.reference, CONCAT('ADJ-', account_adjustments.id)) AS reference, connections.connection_number AS connection, CASE WHEN account_adjustments.type = 'CREDIT_ADJUSTMENT' THEN CAST(0 AS DECIMAL(12, 2)) ELSE account_adjustments.amount END AS debit, CASE WHEN account_adjustments.type = 'CREDIT_ADJUSTMENT' THEN account_adjustments.amount ELSE CAST(0 AS DECIMAL(12, 2)) END AS credit"
            );

        return $bills
            ->unionAll($payments)
            ->unionAll($adjustments);
    }

    /**
     * Build a chronological customer account ledger.
     *
     * Debit:
     * - Bill
     * - Opening balance
     * - Debit adjustment
     *
     * Credit:
     * - Payment
     * - Credit adjustment
     *
     * Positive running balance means the customer
     * owes Belbur.
     *
     * Negative running balance means the customer
     * has credit with Belbur.
     *
     * @return Collection<int, array{date: Carbon, type: string, reference: string, connection: string|null, debit: string, credit: string, balance: string}>
     */
    public function ledger(
        Customer $customer
    ): Collection {
        $bills =
            $this->bills($customer);

        $payments =
            $this->payments($customer);

        $adjustments =
            $this->adjustments($customer);

        /*
         * Convert bills into ledger entries.
         */
        $billEntries =
            $bills->map(
                function (Bill $bill) {
                    return [
                        'date' => $bill->billing_period,

                        /*
                         * Used internally to order
                         * entries occurring on the
                         * same accounting date.
                         */
                        'entry_date' => $bill->billing_period->toDateString(),
                        'sort_time_null' => $bill->created_at === null ? 1 : 0,
                        'sort_time' => $bill->created_at,
                        'entry_order' => 1,
                        'entry_id' => $bill->id,

                        'type' => 'BILL',

                        'reference' => $bill->bill_number,

                        'connection' => $bill->connection
                            ->connection_number,

                        'debit' => Decimal::normalize((string) $bill->total_charges),

                        'credit' => '0.00',
                    ];
                }
            );

        /*
         * Convert payments into ledger entries.
         */
        $paymentEntries =
            $payments->map(
                function (Payment $payment) {
                    // PostgreSQL renders timestamptz in its session timezone.
                    $paidAt = $payment->paid_at->copy()->utc();

                    return [
                        'date' => $paidAt,

                        /*
                         * Payments already have an
                         * exact transaction timestamp.
                         */
                        'entry_date' => $paidAt->toDateString(),
                        'sort_time_null' => 0,
                        'sort_time' => $paidAt,
                        'entry_order' => 2,
                        'entry_id' => $payment->id,

                        'type' => 'PAYMENT',

                        'reference' => $payment
                            ->transaction_reference
                            ?? $payment
                                ->payment_number,

                        'connection' => $payment->connection
                                ? $payment
                                    ->connection
                                    ->connection_number
                                : null,

                        'debit' => '0.00',

                        'credit' => Decimal::normalize((string) $payment->amount),
                    ];
                }
            );

        /*
         * Convert account adjustments into
         * ledger entries.
         *
         * OPENING_BALANCE and DEBIT_ADJUSTMENT
         * increase what the customer owes.
         *
         * CREDIT_ADJUSTMENT decreases what the
         * customer owes.
         */
        $adjustmentEntries =
            $adjustments->map(
                function (
                    AccountAdjustment $adjustment
                ) {
                    $isCredit =
                        $adjustment->type
                            === 'CREDIT_ADJUSTMENT';

                    return [
                        'date' => $adjustment
                            ->adjustment_date,

                        /*
                         * adjustment_date tells us
                         * which accounting day this
                         * adjustment belongs to.
                         *
                         * created_at preserves the
                         * order in which adjustments
                         * were actually recorded.
                         */
                        'entry_date' => $adjustment->adjustment_date->toDateString(),
                        'sort_time_null' => $adjustment->created_at === null ? 1 : 0,
                        'sort_time' => $adjustment->created_at,
                        'entry_order' => 3,
                        'entry_id' => $adjustment->id,

                        'type' => $adjustment->type,

                        'reference' => $adjustment->reference
                            ?? 'ADJ-'
                                .$adjustment->id,

                        'connection' => $adjustment->connection
                                ? $adjustment
                                    ->connection
                                    ->connection_number
                                : null,

                        'debit' => $isCredit
                                ? '0.00'
                                : Decimal::normalize((string) $adjustment->amount),

                        'credit' => $isCredit
                                ? Decimal::normalize((string) $adjustment->amount)
                                : '0.00',
                    ];
                }
            );

        /*
         * Combine every financial event into one
         * chronological ledger.
         *
         * First sort by accounting date.
         *
         * If multiple entries share that date,
         * sort by the time they were recorded.
         */
        $entries =
            $billEntries
                ->concat($paymentEntries)
                ->concat($adjustmentEntries)
                ->sortBy([
                    ['entry_date', 'asc'],
                    // Match PostgreSQL ASC NULLS LAST for historical timestamps.
                    ['sort_time_null', 'asc'],
                    ['sort_time', 'asc'],
                    ['entry_order', 'asc'],
                    ['entry_id', 'asc'],
                ])
                ->values();

        /*
         * Positive balance = customer owes Belbur.
         * Negative balance = customer has credit.
         */
        $runningBalance = '0.00';

        return $entries->map(
            function (
                array $entry
            ) use (
                &$runningBalance
            ) {
                $runningBalance = Decimal::subtract(Decimal::add($runningBalance, $entry['debit']), $entry['credit']);
                $entry['balance'] = $runningBalance;

                /*
                 * Keep the public row shape unchanged; ordering fields are
                 * internal and match the paginated SQL ledger.
                 */
                unset(
                    $entry['entry_date'],
                    $entry['sort_time_null'],
                    $entry['sort_time'],
                    $entry['entry_order'],
                    $entry['entry_id']
                );

                return $entry;
            }
        );
    }
}
