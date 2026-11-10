<?php

namespace App\Imports\Customers;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\HistoricalFinancialEntry;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceFee;

use DateTimeInterface;

/** Read-only chronological union; historical evidence remains visibly separate from native transactions. */
final class CustomerFinancialHistory
{
    /** @return list<array{date:?string,origin:string,type:string,reference:string,amount:?string,status:string}> */
    public function forCustomer(Customer $customer, string $batchId): array
    {
        /** @var list<array{date:?string,origin:string,type:string,reference:string,amount:?string,status:string}> $events */
        $events = [];
        foreach (HistoricalFinancialEntry::query()->where('batch_id', $batchId)->where('customer_id', $customer->getKey())->get() as $entry) {
            $review = $entry->reviewDecisions()->orderByDesc('revision_number')->first();
            $events[] = ['date' => $entry->effective_date ?: $entry->billing_period, 'origin' => 'IMPORTED HISTORICAL EVIDENCE', 'type' => $entry->entry_type, 'reference' => $entry->source_sheet.' row '.$entry->source_row, 'amount' => $entry->amount === null ? null : (string) $entry->amount, 'status' => $review === null ? $entry->review_status : $review->decision];
        }
        foreach (Bill::query()->whereHas('connection', fn ($query) => $query->where('customer_id', $customer->getKey()))->get() as $bill) {
            $events[] = ['date' => $this->date($bill->billing_period), 'origin' => 'BELBUR OPERATIONAL', 'type' => 'BILL', 'reference' => (string) $bill->bill_number, 'amount' => (string) $bill->total_charges, 'status' => (string) $bill->status];
        }
        foreach (Payment::query()->where('customer_id', $customer->getKey())->get() as $payment) {
            $events[] = ['date' => $this->date($payment->paid_at), 'origin' => 'BELBUR OPERATIONAL', 'type' => 'PAYMENT', 'reference' => (string) ($payment->transaction_reference ?: $payment->payment_number), 'amount' => (string) $payment->amount, 'status' => 'RECORDED'];
        }
        foreach (AccountAdjustment::query()->where('customer_id', $customer->getKey())->get() as $adjustment) {
            $events[] = ['date' => $this->date($adjustment->adjustment_date), 'origin' => 'BELBUR OPERATIONAL', 'type' => (string) $adjustment->type, 'reference' => (string) ($adjustment->reference ?? ''), 'amount' => (string) $adjustment->amount, 'status' => 'RECORDED'];
        }
        foreach (ServiceFee::query()->with('payments')->whereHas('connection', fn ($query) => $query->where('customer_id', $customer->getKey()))->get() as $fee) {
            $events[] = ['date' => $this->date($fee->assessed_at), 'origin' => 'BELBUR OPERATIONAL', 'type' => 'SERVICE_FEE', 'reference' => 'Connection '.$fee->connection_id, 'amount' => (string) bcadd((string) $fee->standard_fee, (string) $fee->piping_fee, 2), 'status' => 'ASSESSED'];
            foreach ($fee->payments as $feePayment) {
                $events[] = ['date' => $this->date($feePayment->payment_date), 'origin' => 'BELBUR OPERATIONAL', 'type' => 'SERVICE_FEE_PAYMENT', 'reference' => (string) ($feePayment->transaction_reference ?? ''), 'amount' => (string) $feePayment->amount, 'status' => 'RECORDED'];
            }
        }
        foreach (ReconnectionRequest::query()->where('customer_id', $customer->getKey())->get() as $request) {
            $events[] = ['date' => $this->date($request->assessed_at), 'origin' => 'BELBUR OPERATIONAL', 'type' => 'RECONNECTION_FEE', 'reference' => 'Connection '.$request->connection_id, 'amount' => (string) $request->fee_amount, 'status' => (string) $request->status];
        }

        usort($events, static fn (array $left, array $right): int => [$left['date'] ?? '9999-12-31', $left['origin'], $left['type'], $left['reference']] <=> [$right['date'] ?? '9999-12-31', $right['origin'], $right['type'], $right['reference']]);

        return $events;
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_string($value) ? substr($value, 0, 10) : null;
    }
}
