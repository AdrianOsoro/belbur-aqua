<?php

namespace Tests\Support;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceFee;
use App\Services\AccountService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Collection-based reference implementation of AccountService's SQL reads.
 *
 * Tests compare the production single-statement queries (summary, accountBalances,
 * paginatedLedger) against this straightforward, multi-query version.
 */
final class ReferenceAccountService extends AccountService
{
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
            ->whereNull('reversed_at')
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

        // The statement lists reversed payments too, each followed by its reversal.
        $payments = Payment::query()->where('customer_id', $customer->id)->with('connection')->orderByDesc('paid_at')->get();

        $adjustments =
            $this->adjustments($customer);

        /*
         * Convert bills into ledger entries.
         */
        $billEntries =
            $bills->map(
                function (Bill $bill) {
                    return [
                        // The Nairobi day it was issued.
                        'date' => $bill->created_at === null ? $bill->billing_period : CarbonImmutable::parse($bill->created_at->format('Y-m-d H:i:s'), 'UTC')->setTimezone(BusinessDate::timezone())->startOfDay(),

                        /*
                         * Used internally to order
                         * entries occurring on the
                         * same accounting date.
                         */
                        'entry_date' => $bill->created_at === null ? $bill->billing_period->toDateString() : CarbonImmutable::parse($bill->created_at->format('Y-m-d H:i:s'), 'UTC')->setTimezone(BusinessDate::timezone())->toDateString(),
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
                    // Statement dates are business (Nairobi) days; ordering stays on the UTC instant.
                    $businessDay = $paidAt->copy()->setTimezone(BusinessDate::timezone());

                    return [
                        'date' => $businessDay,

                        /*
                         * Payments already have an
                         * exact transaction timestamp.
                         */
                        'entry_date' => $businessDay->toDateString(),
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

        $reversalEntries = $payments->filter(fn (Payment $payment) => $payment->reversed_at !== null)->map(function (Payment $payment) {
            $at = $payment->reversed_at->copy()->utc();
            $businessDay = $at->copy()->setTimezone(BusinessDate::timezone());

            return [
                'date' => $businessDay, 'entry_date' => $businessDay->toDateString(), 'sort_time_null' => 0, 'sort_time' => $at,
                'entry_order' => 6, 'entry_id' => $payment->id,
                'type' => $payment->transferred_to_payment_id === null ? 'PAYMENT_REVERSAL' : 'PAYMENT_TRANSFER',
                'reference' => $payment->transaction_reference ?? $payment->payment_number,
                'connection' => $payment->connection?->connection_number,
                'debit' => Decimal::normalize((string) $payment->amount), 'credit' => '0.00',
            ];
        });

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

                        'type' => $adjustment->category ?? $adjustment->type,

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

        $serviceFees = ServiceFee::query()
            ->whereHas('connection', fn ($query) => $query->where('customer_id', $customer->id))
            ->with('connection')
            ->get();
        $serviceFeeEntries = $serviceFees->flatMap(fn (ServiceFee $fee) => collect([[
            'date' => $fee->assessed_at,
            'entry_date' => $fee->assessed_at->toDateString(),
            'sort_time_null' => $fee->created_at === null ? 1 : 0,
            'sort_time' => $fee->created_at?->copy()->utc(),
            'entry_order' => 5,
            'entry_id' => $fee->id,
            'type' => 'SERVICE_FEE',
            'reference' => 'SF-'.$fee->id,
            'connection' => $fee->connection->connection_number,
            'debit' => Decimal::add((string) $fee->standard_fee, (string) $fee->piping_fee),
            'credit' => '0.00',
        ]]));

        $feeEntries = ReconnectionRequest::query()
            ->where('customer_id', $customer->id)
            ->with('connection')
            ->get()
            ->map(fn (ReconnectionRequest $fee) => [
                'date' => $fee->assessed_at,
                'entry_date' => $fee->assessed_at->toDateString(),
                'sort_time_null' => $fee->created_at === null ? 1 : 0,
                'sort_time' => $fee->created_at,
                'entry_order' => 4,
                'entry_id' => $fee->id,
                'type' => 'RECONNECTION_FEE',
                'reference' => $fee->request_number,
                'connection' => $fee->connection?->connection_number,
                'debit' => Decimal::normalize((string) $fee->fee_amount),
                'credit' => '0.00',
            ]);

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
                ->concat($reversalEntries)
                ->concat($adjustmentEntries)
                ->concat($feeEntries)
                ->concat($serviceFeeEntries)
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
