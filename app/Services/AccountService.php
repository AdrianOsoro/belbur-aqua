<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountService
{
    /**
     * Return all bills belonging to a customer,
     * including payment allocations.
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
    public function billPaid(Bill $bill): float
    {
        return (float) $bill
            ->paymentAllocations
            ->sum('amount');
    }

    /**
     * Amount still outstanding on a bill.
     */
    public function billOutstanding(Bill $bill): float
    {
        return max(
            0,
            (float) $bill->total_charges
                - $this->billPaid($bill)
        );
    }

    /**
     * Total value of bills issued to the customer.
     */
    public function totalBilled(Collection $bills): float
    {
        return (float) $bills->sum(
            fn (Bill $bill) => (float) $bill->total_charges
        );
    }

    /**
     * Total money actually received from customer.
     *
     * This includes money that has not yet been
     * allocated to a bill.
     */
    public function totalPaymentsReceived(
        Collection $payments
    ): float {
        return (float) $payments->sum(
            fn (Payment $payment) => (float) $payment->amount
        );
    }

    /**
     * Total amount allocated from payments to bills.
     */
    public function totalAllocated(
        Collection $payments
    ): float {
        return (float) $payments->sum(
            fn (Payment $payment) => (float) $payment
                ->allocations
                ->sum('amount')
        );
    }

    /**
     * Customer money received but not yet allocated
     * to a bill.
     *
     * This represents customer credit/unallocated
     * payment rather than bill settlement.
     */
    public function unallocatedCredit(
        Collection $payments
    ): float {
        return max(
            0,
            $this->totalPaymentsReceived($payments)
                - $this->totalAllocated($payments)
        );
    }

    /**
     * Total amount still outstanding across bills.
     */
    public function totalOutstanding(
        Collection $bills
    ): float {
        return (float) $bills->sum(
            fn (Bill $bill) => $this->billOutstanding($bill)
        );
    }

    /**
     * Produce the complete account summary.
     */
    public function summary(Customer $customer): array
    {
        $totalBilled = (float) Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->sum('total_charges');

        $totalPayments = (float) Payment::query()
            ->where('customer_id', $customer->id)
            ->sum('amount');

        $totalAllocated = (float) DB::table(
            'payment_allocations'
        )
            ->join(
                'payments',
                'payments.id',
                '=',
                'payment_allocations.payment_id'
            )
            ->where('payments.customer_id', $customer->id)
            ->sum('payment_allocations.amount');

        $totalOutstanding = (float) DB::query()
            ->fromSub(
                DB::table('bills')
                    ->join(
                        'connections',
                        'connections.id',
                        '=',
                        'bills.connection_id'
                    )
                    ->leftJoin(
                        'payment_allocations',
                        'payment_allocations.bill_id',
                        '=',
                        'bills.id'
                    )
                    ->where(
                        'connections.customer_id',
                        $customer->id
                    )
                    ->groupBy('bills.id', 'bills.total_charges')
                    ->selectRaw(
                        'GREATEST(bills.total_charges - COALESCE(SUM(payment_allocations.amount), 0), 0) AS outstanding'
                    ),
                'bill_balances'
            )
            ->sum('outstanding');

        $totalDebits = (float) AccountAdjustment::query()
            ->where('customer_id', $customer->id)
            ->whereIn('type', [
                'OPENING_BALANCE',
                'DEBIT_ADJUSTMENT',
            ])
            ->sum('amount');

        $totalCredits = (float) AccountAdjustment::query()
            ->where('customer_id', $customer->id)
            ->where('type', 'CREDIT_ADJUSTMENT')
            ->sum('amount');

        return [
            'total_billed' => $totalBilled,
            'total_payments_received' => $totalPayments,
            'total_allocated' => $totalAllocated,
            'unallocated_credit' => (float) max(
                0,
                $totalPayments - $totalAllocated
            ),
            'total_outstanding' => $totalOutstanding,
            'account_balance' => round(
                $totalBilled
                    + $totalDebits
                    - $totalPayments
                    - $totalCredits,
                2
            ),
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
    ): float {
        /*
         * Total charges raised through all of the
         * customer's connections.
         */
        $totalBilled = (float) Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->sum('total_charges');

        /*
         * All money received from the customer.
         *
         * A payment reduces the customer's overall
         * account balance regardless of whether it has
         * already been allocated to a specific bill.
         */
        $totalPayments = (float) Payment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->sum('amount');

        /*
         * Opening balances and debit adjustments
         * increase the amount owed.
         */
        $totalDebits = (float) AccountAdjustment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->whereIn(
                'type',
                [
                    'OPENING_BALANCE',
                    'DEBIT_ADJUSTMENT',
                ]
            )
            ->sum('amount');

        /*
         * Credit adjustments reduce the amount owed.
         */
        $totalCredits = (float) AccountAdjustment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->where(
                'type',
                'CREDIT_ADJUSTMENT'
            )
            ->sum('amount');

        return round(
            $totalBilled
            + $totalDebits
            - $totalPayments
            - $totalCredits,
            2
        );
    }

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

    public function paginatedLedger(
        Customer $customer,
        int $perPage = 50,
        string $pageName = 'statementPage'
    ): LengthAwarePaginator {
        $query = $this->ledgerQuery($customer);
        $page = Paginator::resolveCurrentPage($pageName);
        $total = DB::query()->fromSub(
            clone $query,
            'ledger_count'
        )->count();

        $rows = DB::query()
            ->fromSub($query, 'ledger_entries')
            ->select('*')
            ->selectRaw(
                'SUM(debit - credit) OVER (ORDER BY entry_date, sort_time, entry_order, entry_id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS balance'
            )
            ->orderBy('entry_date')
            ->orderBy('sort_time')
            ->orderBy('entry_order')
            ->orderBy('entry_id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn ($entry) => [
                'date' => $entry->entry_date,
                'type' => $entry->type,
                'reference' => $entry->reference,
                'connection' => $entry->connection,
                'debit' => (float) $entry->debit,
                'credit' => (float) $entry->credit,
                'balance' => round((float) $entry->balance, 2),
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

        $payments = DB::table('payments')
            ->leftJoin(
                'connections',
                'connections.id',
                '=',
                'payments.connection_id'
            )
            ->where('payments.customer_id', $customer->id)
            ->selectRaw(
                "payments.id AS entry_id, CAST(payments.paid_at AS DATE) AS entry_date, payments.paid_at AS sort_time, 2 AS entry_order, 'PAYMENT' AS type, COALESCE(payments.transaction_reference, payments.payment_number) AS reference, connections.connection_number AS connection, CAST(0 AS DECIMAL(12, 2)) AS debit, payments.amount AS credit"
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
                        'sort_time' => $bill->created_at,

                        'type' => 'BILL',

                        'reference' => $bill->bill_number,

                        'connection' => $bill->connection
                            ->connection_number,

                        'debit' => (float)
                            $bill->total_charges,

                        'credit' => 0.0,
                    ];
                }
            );

        /*
         * Convert payments into ledger entries.
         */
        $paymentEntries =
            $payments->map(
                function (Payment $payment) {
                    return [
                        'date' => $payment->paid_at,

                        /*
                         * Payments already have an
                         * exact transaction timestamp.
                         */
                        'sort_time' => $payment->paid_at,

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

                        'debit' => 0.0,

                        'credit' => (float)
                            $payment->amount,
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
                        'sort_time' => $adjustment->created_at,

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
                                ? 0.0
                                : (float)
                                    $adjustment
                                        ->amount,

                        'credit' => $isCredit
                                ? (float)
                                    $adjustment
                                        ->amount
                                : 0.0,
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
                    ['date', 'asc'],
                    ['sort_time', 'asc'],
                ])
                ->values();

        /*
         * Positive balance = customer owes Belbur.
         * Negative balance = customer has credit.
         */
        $runningBalance = 0.0;

        return $entries->map(
            function (
                array $entry
            ) use (
                &$runningBalance
            ) {
                $runningBalance +=
                    $entry['debit'];

                $runningBalance -=
                    $entry['credit'];

                $entry['balance'] =
                    round(
                        $runningBalance,
                        2
                    );

                /*
                 * sort_time is only an internal
                 * sorting field. The account
                 * statement UI does not need it.
                 */
                unset(
                    $entry['sort_time']
                );

                return $entry;
            }
        );
    }
}
