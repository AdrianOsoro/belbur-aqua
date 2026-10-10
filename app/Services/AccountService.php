<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use Illuminate\Support\Collection;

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
                fn ($query) =>
                    $query->where(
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
            fn (Bill $bill) =>
                (float) $bill->total_charges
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
            fn (Payment $payment) =>
                (float) $payment->amount
        );
    }


    /**
     * Total amount allocated from payments to bills.
     */
    public function totalAllocated(
        Collection $payments
    ): float {
        return (float) $payments->sum(
            fn (Payment $payment) =>
                (float) $payment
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
            fn (Bill $bill) =>
                $this->billOutstanding($bill)
        );
    }


    /**
     * Produce the complete account summary.
     */
    public function summary(Customer $customer): array
    {
        $bills =
            $this->bills($customer);

        $payments =
            $this->payments($customer);

        return [
            'bills' =>
                $bills,

            'payments' =>
                $payments,

            'total_billed' =>
                $this->totalBilled($bills),

            'total_payments_received' =>
                $this->totalPaymentsReceived(
                    $payments
                ),

            'total_allocated' =>
                $this->totalAllocated(
                    $payments
                ),

            'unallocated_credit' =>
                $this->unallocatedCredit(
                    $payments
                ),

            'total_outstanding' =>
                $this->totalOutstanding(
                    $bills
                ),

            'account_balance' =>
                $this->accountBalance(
                    $customer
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
                fn ($query) =>
                    $query->where(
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
                        'date' =>
                            $bill->billing_period,

                        /*
                         * Used internally to order
                         * entries occurring on the
                         * same accounting date.
                         */
                        'sort_time' =>
                            $bill->created_at,

                        'type' =>
                            'BILL',

                        'reference' =>
                            $bill->bill_number,

                        'connection' =>
                            $bill->connection
                                ->connection_number,

                        'debit' =>
                            (float)
                            $bill->total_charges,

                        'credit' =>
                            0.0,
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
                        'date' =>
                            $payment->paid_at,

                        /*
                         * Payments already have an
                         * exact transaction timestamp.
                         */
                        'sort_time' =>
                            $payment->paid_at,

                        'type' =>
                            'PAYMENT',

                        'reference' =>
                            $payment
                                ->transaction_reference
                            ?? $payment
                                ->payment_number,

                        'connection' =>
                            $payment->connection
                                ? $payment
                                    ->connection
                                    ->connection_number
                                : null,

                        'debit' =>
                            0.0,

                        'credit' =>
                            (float)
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
                        'date' =>
                            $adjustment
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
                        'sort_time' =>
                            $adjustment->created_at,

                        'type' =>
                            $adjustment->type,

                        'reference' =>
                            $adjustment->reference
                            ?? 'ADJ-'
                                .$adjustment->id,

                        'connection' =>
                            $adjustment->connection
                                ? $adjustment
                                    ->connection
                                    ->connection_number
                                : null,

                        'debit' =>
                            $isCredit
                                ? 0.0
                                : (float)
                                    $adjustment
                                        ->amount,

                        'credit' =>
                            $isCredit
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