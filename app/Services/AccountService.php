<?php

namespace App\Services;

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
                $this->totalOutstanding($bills),
        ];
    }
}