<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class PaymentService
{
    public function outstanding(Bill $bill): string
    {
        $remaining = Decimal::subtract((string) $bill->total_charges, (string) $bill->paymentAllocations()->sum('amount'), 2);

        return Decimal::compare($remaining, '0', 2) > 0 ? $remaining : '0.00';
    }

    /** Apply received payment credit oldest first, without changing the bill's charges. */
    public function applyAvailableCredit(Bill $bill): string
    {
        return DB::transaction(function () use ($bill) {
            $connectionId = Bill::query()->whereKey($bill->id)->value('connection_id');
            $customerId = Connection::query()->whereKey($connectionId)->value('customer_id');
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $bill = $this->lockBill($bill, $customer, 'Bill ownership changed while applying credit. Please retry.');
            $remaining = $this->outstanding($bill);
            $applied = '0.00';

            $cursor = null;
            while (Decimal::compare($remaining, '0') > 0) {
                // The customer lock stabilizes allocation totals, including correction releases.
                // Exact filtering skips exhausted row locks/hydration, not their aggregate evaluation.
                // The SUM also appears in projection; timings/plans must establish any latency benefit.
                $allocated = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('payment_id', 'payments.id');
                $query = Payment::query()->where('customer_id', $customer->id)
                    ->select('payments.*')
                    ->selectSub($allocated, 'allocated_amount')
                    ->where('payments.amount', '>', $allocated);
                if ($cursor !== null) {
                    $query->where(function ($query) use ($cursor) {
                        $query->where('paid_at', '>', $cursor['paid_at'])
                            ->orWhere(function ($query) use ($cursor) {
                                $query->where('paid_at', $cursor['paid_at'])->where('id', '>', $cursor['id']);
                            });
                    });
                }
                // 100 bounds this fetch; locks from all fetched pages last until the outer transaction ends.
                $payments = $query->orderBy('paid_at')->orderBy('id')->limit(100)->lockForUpdate()->get();
                if ($payments->isEmpty()) {
                    break;
                }
                foreach ($payments as $payment) {
                    $cursor = ['paid_at' => $payment->getRawOriginal('paid_at'), 'id' => $payment->id];
                    $available = Decimal::subtract((string) $payment->amount, (string) $payment->getAttribute('allocated_amount'));
                    if (Decimal::compare($available, '0') <= 0) {
                        continue;
                    }
                    $amount = Decimal::compare($available, $remaining) < 0 ? $available : $remaining;
                    $allocationId = $this->allocateLocked($payment, $bill, $amount, true, $available, $remaining);
                    $this->recordAllocationOperation((string) Str::uuid(), $payment, $bill, $amount, $allocationId);
                    $applied = Decimal::add($applied, $amount);
                    $remaining = Decimal::subtract($remaining, $amount);
                    if (Decimal::compare($remaining, '0') === 0) {
                        break;
                    }
                }
                if ($payments->count() < 100) {
                    break;
                }
            }
            if (Decimal::compare($applied, '0') > 0) {
                $bill->update(['status' => Decimal::compare($remaining, '0') === 0 ? 'PAID' : 'PARTIALLY_PAID']);
            }

            return $applied;
        });
    }

    public function allocate(Payment $payment, Bill $bill, string $amount, ?string $operationKey = null): void
    {
        $this->validateOperationKey($operationKey);
        $amount = $this->normalizeAmount($amount, 'Allocation');
        $hash = hash('sha256', json_encode([
            'payment' => $payment->id, 'bill' => $bill->id, 'amount' => $amount,
        ], JSON_THROW_ON_ERROR));

        try {
            DB::transaction(function () use ($payment, $bill, $amount, $operationKey, $hash) {
                // Discover ownership from storage, never from a caller's stale model.
                $customerId = Payment::query()->whereKey($payment->id)->value('customer_id');
                $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
                $bill = $this->lockBill($bill, $customer, 'Payment and bill belong to different customers.');
                $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

                if ($payment->customer_id !== $customer->id) {
                    throw new RuntimeException('Payment and bill belong to different customers.');
                }
                if ($this->existingAllocationOperation($operationKey, $hash)) {
                    return;
                }

                $allocationId = $this->allocateLocked($payment, $bill, $amount, $operationKey !== null);
                if ($operationKey !== null) {
                    $this->recordAllocationOperation($operationKey, $payment, $bill, $amount, $allocationId);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            // Resolve global key races only after rolling back allocation and status changes.
            if (! $this->existingAllocationOperation($operationKey, $hash)) {
                throw $e;
            }
        }
    }

    private function existingAllocationOperation(?string $key, string $hash): bool
    {
        $existing = $key === null ? null : DB::table('payment_allocation_operations')->where('operation_key', $key)->first();
        if ($existing && $existing->payload_hash !== $hash) {
            throw new RuntimeException('This operation key has already been used for a different payment allocation.');
        }

        return $existing !== null;
    }

    private function recordAllocationOperation(string $key, Payment $payment, Bill $bill, string $amount, int $allocationId): void
    {
        DB::table('payment_allocation_operations')->insert([
            'operation_key' => $key,
            'payload_hash' => hash('sha256', json_encode([
                'payment' => $payment->id, 'bill' => $bill->id, 'amount' => $amount,
            ], JSON_THROW_ON_ERROR)),
            'payment_allocation_id' => $allocationId, 'amount' => $amount,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Supplied balances are only used by the private customer/bill/payment-locked FIFO path. */
    private function allocateLocked(Payment $payment, Bill $bill, string $amount, bool $allowTopUp = false, ?string $available = null, ?string $outstanding = null): int
    {
        $allocation = $payment->allocations()->where('bill_id', $bill->id)->lockForUpdate()->first();
        if ($allocation && ! $allowTopUp) {
            throw new RuntimeException('This payment already has an allocation to this bill. An operation key is required for an intentional top-up.');
        }

        // Parent locks serialize aggregate reads, including the case with no allocation rows yet.
        $remaining = $available ?? Decimal::subtract((string) $payment->amount, (string) $payment->allocations()->sum('amount'), 2);
        if (Decimal::compare($amount, $remaining, 2) > 0) {
            throw new RuntimeException('Allocation exceeds the remaining payment amount.');
        }
        if (Decimal::compare($amount, $outstanding ?? $this->outstanding($bill), 2) > 0) {
            throw new RuntimeException('Allocation exceeds the bill outstanding balance.');
        }

        if ($allocation) {
            $allocation->update(['amount' => Decimal::add((string) $allocation->amount, $amount, 2)]);
        } else {
            $allocation = $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => $amount]);
        }
        if ($outstanding === null) {
            $this->updateBillStatus($bill);
        }

        return $allocation->id;
    }

    private function updateBillStatus(Bill $bill): void
    {
        $allocated = (string) $bill->paymentAllocations()->sum('amount');
        $status = Decimal::compare($allocated, (string) $bill->total_charges) >= 0
            ? 'PAID'
            : (Decimal::compare($allocated, '0') > 0 ? 'PARTIALLY_PAID' : 'UNPAID');
        if ($bill->status !== $status) {
            $bill->update(['status' => $status]);
        }
    }

    private function lockBill(Bill $bill, Customer $customer, string $message): Bill
    {
        $connectionId = Bill::query()->whereKey($bill->id)->value('connection_id');
        $connection = Connection::query()->whereKey($connectionId)->lockForUpdate()->firstOrFail();
        $freshBill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
        if ($connection->customer_id !== $customer->id || $freshBill->connection_id !== $connection->id) {
            throw new RuntimeException($message);
        }

        return $freshBill;
    }

    private function normalizeAmount(string $amount, string $label): string
    {
        try {
            $amount = Decimal::normalize($amount, 2);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($label.' amount must be a valid decimal.', previous: $e);
        }
        if (Decimal::compare($amount, '0', 2) <= 0) {
            throw new RuntimeException($label === 'Allocation' ? 'Allocation must be greater than zero.' : 'Payment amount must be greater than zero.');
        }
        if (Decimal::compare($amount, '9999999999.99', 2) > 0) {
            throw new RuntimeException($label.' amount exceeds the supported range.');
        }

        return $amount;
    }

    private function existingOperation(?string $key, string $hash): ?Payment
    {
        $existing = $key === null ? null : Payment::query()->where('operation_key', $key)->first();
        if ($existing && $existing->operation_payload_hash !== $hash) {
            throw new RuntimeException('This operation key has already been used for a different payment.');
        }

        return $existing;
    }

    private function validateOperationKey(?string $operationKey): void
    {
        if ($operationKey !== null && preg_match('/\A[A-Za-z0-9._:-]{1,100}\z/', $operationKey) !== 1) {
            throw new RuntimeException('Operation key must contain 1–100 letters, numbers, dots, underscores, colons or hyphens.');
        }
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
        ?string $operationKey = null,
    ): Payment {
        $this->validateOperationKey($operationKey);
        $amount = $this->normalizeAmount($amount, 'Payment');
        if (! in_array($method, ['MPESA', 'CASH', 'BANK', 'OTHER'], true)) {
            throw new RuntimeException('Invalid payment method.');
        }
        if ($transactionReference !== null && mb_strlen($transactionReference) > 100) {
            throw new RuntimeException('Transaction reference must not exceed 100 characters.');
        }
        $paidAt = $paidAt->copy()->utc()->startOfSecond();
        $hash = hash('sha256', json_encode([
            'customer' => $customer->id, 'bill' => $bill?->id, 'actor' => $recordedBy->id,
            'amount' => $amount, 'method' => $method, 'date' => $paidAt->toIso8601String(),
            'reference' => $transactionReference, 'notes' => $notes,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($customer, $bill, $amount, $method, $paidAt, $recordedBy, $transactionReference, $notes, $operationKey, $hash) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                if ($existing = $this->existingOperation($operationKey, $hash)) {
                    return $existing;
                }
                if ($bill) {
                    $bill = $this->lockBill($bill, $customer, 'The selected bill does not belong to this customer.');
                    $connectionId = $bill->connection_id;
                } else {
                    $connectionId = $customer->connections()->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->first()?->id;
                }
                $payment = Payment::create([
                    'payment_number' => 'PAY-'.Str::uuid(),
                    'customer_id' => $customer->id, 'connection_id' => $connectionId,
                    'amount' => $amount, 'method' => $method, 'paid_at' => $paidAt,
                    'transaction_reference' => $transactionReference, 'recorded_by' => $recordedBy->id,
                    'notes' => $notes, 'operation_key' => $operationKey,
                    'operation_payload_hash' => $operationKey === null ? null : $hash,
                ]);
                if ($bill) {
                    $outstanding = $this->outstanding($bill);
                    $allocation = Decimal::compare($amount, $outstanding, 2) < 0 ? $amount : $outstanding;
                    if (Decimal::compare($allocation, '0', 2) > 0) {
                        $this->allocateLocked($payment, $bill, $allocation);
                    } else {
                        $this->updateBillStatus($bill);
                    }
                }

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A global key can race across different customer locks. The failed transaction is rolled back first.
            return $this->existingOperation($operationKey, $hash) ?? throw $e;
        }
    }
}
