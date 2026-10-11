<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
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
        $totalBilled = Decimal::normalize((string) Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->sum('total_charges'));

        $totalPayments = Decimal::normalize((string) Payment::query()
            ->where('customer_id', $customer->id)
            ->sum('amount'));

        $totalAllocated = Decimal::normalize((string) DB::table(
            'payment_allocations'
        )
            ->join(
                'payments',
                'payments.id',
                '=',
                'payment_allocations.payment_id'
            )
            ->where('payments.customer_id', $customer->id)
            ->sum('payment_allocations.amount'));

        $totalOutstanding = Decimal::normalize((string) DB::query()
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
            ->sum('outstanding'));

        $totalDebits = Decimal::normalize((string) AccountAdjustment::query()
            ->where('customer_id', $customer->id)
            ->whereIn('type', [
                'OPENING_BALANCE',
                'DEBIT_ADJUSTMENT',
            ])
            ->sum('amount'));

        $totalCredits = Decimal::normalize((string) AccountAdjustment::query()
            ->where('customer_id', $customer->id)
            ->where('type', 'CREDIT_ADJUSTMENT')
            ->sum('amount'));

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
        /*
         * Total charges raised through all of the
         * customer's connections.
         */
        $totalBilled = Decimal::normalize((string) Bill::query()
            ->whereHas(
                'connection',
                fn ($query) => $query->where(
                    'customer_id',
                    $customer->id
                )
            )
            ->sum('total_charges'));

        /*
         * All money received from the customer.
         *
         * A payment reduces the customer's overall
         * account balance regardless of whether it has
         * already been allocated to a specific bill.
         */
        $totalPayments = Decimal::normalize((string) Payment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->sum('amount'));

        /*
         * Opening balances and debit adjustments
         * increase the amount owed.
         */
        $totalDebits = Decimal::normalize((string) AccountAdjustment::query()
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
            ->sum('amount'));

        /*
         * Credit adjustments reduce the amount owed.
         */
        $totalCredits = Decimal::normalize((string) AccountAdjustment::query()
            ->where(
                'customer_id',
                $customer->id
            )
            ->where(
                'type',
                'CREDIT_ADJUSTMENT'
            )
            ->sum('amount'));

        return Decimal::subtract(Decimal::subtract(Decimal::add($totalBilled, $totalDebits), $totalPayments), $totalCredits);
    }

    /**
     * Current account balances keyed by customer ID, using four queries per batch.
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

        $billed = Bill::query()
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->whereIn('connections.customer_id', $ids)
            ->selectRaw('connections.customer_id, SUM(bills.total_charges) as total')
            ->groupBy('connections.customer_id')
            ->pluck('total', 'customer_id');

        $payments = Payment::query()
            ->whereIn('customer_id', $ids)
            ->selectRaw('customer_id, SUM(amount) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');

        $debits = AccountAdjustment::query()
            ->whereIn('customer_id', $ids)
            ->whereIn('type', ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT'])
            ->selectRaw('customer_id, SUM(amount) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');

        $credits = AccountAdjustment::query()
            ->whereIn('customer_id', $ids)
            ->where('type', 'CREDIT_ADJUSTMENT')
            ->selectRaw('customer_id, SUM(amount) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');

        return $ids->mapWithKeys(function ($id) use ($billed, $payments, $debits, $credits) {
            $totalBilled = Decimal::normalize((string) $billed->get($id, '0.00'));
            $totalPayments = Decimal::normalize((string) $payments->get($id, '0.00'));
            $totalDebits = Decimal::normalize((string) $debits->get($id, '0.00'));
            $totalCredits = Decimal::normalize((string) $credits->get($id, '0.00'));

            return [$id => Decimal::subtract(Decimal::subtract(Decimal::add($totalBilled, $totalDebits), $totalPayments), $totalCredits)];
        });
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
        $total = DB::query()->fromSub(
            clone $query,
            'ledger_count'
        )->count();

        /** @var Collection<int, object{entry_date: string, type: string, reference: string, connection: string|null, debit: numeric-string, credit: numeric-string, balance: numeric-string}> $ledgerRows */
        $ledgerRows = DB::query()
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
            ->get();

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
                        'sort_time' => $bill->created_at,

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
                    ['date', 'asc'],
                    ['sort_time', 'asc'],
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
