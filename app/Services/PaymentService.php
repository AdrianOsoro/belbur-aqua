<?php

namespace App\Services;

use App\Models\Bill;
use RuntimeException;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function outstanding(Bill $bill): string
    {
        $allocated = $bill->paymentAllocations()->sum('amount');

        $outstanding = (float) $bill->total_charges - (float) $allocated;

        return number_format(max(0, $outstanding), 2, '.', '');
    }

    public function allocate(Payment $payment, Bill $bill, string $amount): void
    {
        DB::transaction(function () use ($payment, $bill, $amount) {
            $amount = round((float) $amount, 2);

            if ($amount <= 0) {
                throw new RuntimeException('Allocation must be greater than zero.');
            }

            if ($payment->customer_id !== $bill->connection->customer_id) {
                throw new RuntimeException(
                    'Payment and bill belong to different customers.'
                );
            }

            $alreadyAllocated = (float) $payment
                ->allocations()
                ->sum('amount');

            $paymentRemaining =
                (float) $payment->amount - $alreadyAllocated;

            if ($amount > $paymentRemaining) {
                throw new RuntimeException(
                    'Allocation exceeds the remaining payment amount.'
                );
            }

            $billOutstanding = (float) $this->outstanding($bill);

            if ($amount > $billOutstanding) {
                throw new RuntimeException(
                    'Allocation exceeds the bill outstanding balance.'
                );
            }

            $payment->allocations()->create([
                'bill_id' => $bill->id,
                'amount' => $amount,
            ]);

            $remaining = (float) $this->outstanding($bill);

            $bill->update([
                'status' => $remaining <= 0
                    ? 'PAID'
                    : 'PARTIALLY_PAID',
            ]);
        });
    }

    public function recordAndAllocate(
        Customer $customer,
        ?Bill $bill,
        string $amount,
        string $method,
        CarbonInterface $paidAt,
        User $recordedBy,
        ?string $transactionReference = null,
        ?string $notes = null,
    ): Payment {
        return DB::transaction(function () use (
            $customer,
            $bill,
            $amount,
            $method,
            $paidAt,
            $recordedBy,
            $transactionReference,
            $notes
        ) {
            /*
             * A payment may be recorded without a bill.
             * In that case the entire payment remains
             * unallocated customer credit.
             */
            if ($bill) {
                $bill->loadMissing('connection');
    
                if ($bill->connection->customer_id !== $customer->id) {
                    throw new RuntimeException(
                        'The selected bill does not belong to this customer.'
                    );
                }
            }
    
            /*
             * If a bill exists, associate the payment with
             * that bill's connection.
             *
             * If there is no bill, use the customer's active
             * connection where possible.
             */
            $connectionId = $bill?->connection_id;
    
            if (! $connectionId) {
                $connectionId = $customer
                    ->connections()
                    ->where('status', 'ACTIVE')
                    ->value('id');
            }
    
            $payment = Payment::create([
                'payment_number' =>
                    'PAY-'.now()->format('YmdHis').'-'.
                    strtoupper(substr(uniqid(), -5)),
    
                'customer_id' => $customer->id,
                'connection_id' => $connectionId,
                'amount' => $amount,
                'method' => $method,
                'transaction_reference' => $transactionReference,
                'paid_at' => $paidAt,
                'recorded_by' => $recordedBy->id,
                'notes' => $notes,
            ]);
    
            /*
             * Only create an allocation when a bill exists.
             *
             * Any amount above the bill outstanding remains
             * unallocated customer credit.
             */
            if ($bill) {
                $billOutstanding =
                    (float) $this->outstanding($bill);
    
                $paymentAmount =
                    round((float) $amount, 2);
    
                $allocationAmount = min(
                    $paymentAmount,
                    $billOutstanding
                );
    
                if ($allocationAmount > 0) {
                    $this->allocate(
                        $payment,
                        $bill,
                        number_format(
                            $allocationAmount,
                            2,
                            '.',
                            ''
                        )
                    );
                }
            }
    
            return $payment;
        });
    }
}