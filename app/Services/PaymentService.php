<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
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

    /** Settle customer-wide FIFO; return only the newly applied amount to this bill. */
    public function applyAvailableCredit(Bill $bill): string
    {
        return DB::transaction(function () use ($bill) {
            $connectionId = Bill::query()->whereKey($bill->id)->value('connection_id');
            $customerId = Connection::query()->whereKey($connectionId)->value('customer_id');
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            CustomerMigrationHold::assertClear($customer);
            $bill = $this->lockBill($bill, $customer, 'Bill ownership changed while applying credit. Please retry.');
            $before = $this->outstanding($bill);
            $this->applyCustomerCredit($customer);

            return Decimal::subtract($before, $this->outstanding($bill));
        });
    }

    /**
     * Eligible charges ordered by date, then target column name, then id.
     * Query remains pageable by callers; no customer or payment data is mutated.
     */
    public function eligibleCharges(Customer $customer): QueryBuilder
    {
        $targets = [
            ['bills', 'bill_id', 'billing_period', 'total_charges'],
            ['reconnection_requests', 'reconnection_request_id', 'assessed_at', 'fee_amount'],
            ['account_adjustments', 'account_adjustment_id', 'adjustment_date', 'amount'],
        ];
        $union = null;
        foreach ($targets as [$table, $column, $date, $amount]) {
            $allocated = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn($column, $table.'.id');
            $query = DB::table($table)->selectRaw("$table.id, '$column' AS target_type, $date AS charge_date, $amount AS charge_amount")
                ->selectSub($allocated, 'allocated_amount')->where($amount, '>', $allocated);
            if ($table === 'bills') {
                $query->whereIn('connection_id', Connection::query()->where('customer_id', $customer->id)->select('id'));
                $query->where('status', '!=', 'VOID');
            } else {
                $query->where('customer_id', $customer->id);
            }
            if ($table === 'account_adjustments') {
                $query->whereIn('type', ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT']);
            }
            $union = $union === null ? $query : $union->unionAll($query);
        }

        return DB::query()->fromSub($union, 'eligible_charges')->orderBy('charge_date')->orderBy('target_type')->orderBy('id');
    }

    /** Customer lock precedes charge/payment locks; all targets consume the same receipt pool. */
    public function applyCustomerCredit(Customer $customer): void
    {
        DB::transaction(function () use ($customer) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            CustomerMigrationHold::assertClear($customer);
            // Lock connection parents before charge rows, even when the customer has no water bills.
            Connection::query()->where('customer_id', $customer->id)->orderBy('id')->lockForUpdate()->get();
            $charges = $this->eligibleCharges($customer)->get();
            $models = [
                'bill_id' => Bill::class,
                'reconnection_request_id' => ReconnectionRequest::class,
                'account_adjustment_id' => AccountAdjustment::class,
            ];
            foreach ($models as $column => $model) {
                $model::query()->whereIn('id', $charges->where('target_type', $column)->pluck('id'))
                    ->orderBy('id')->lockForUpdate()->get();
            }
            $index = 0;
            $cursor = null;
            while ($index < $charges->count()) {
                $allocated = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('payment_id', 'payments.id');
                $query = Payment::query()->where('customer_id', $customer->id)->select('payments.*')
                    ->selectSub($allocated, 'allocated_amount')->where('payments.amount', '>', $allocated);
                if ($cursor !== null) {
                    $query->where(function ($query) use ($cursor) {
                        $query->where('paid_at', '>', $cursor[0])->orWhere(function ($query) use ($cursor) {
                            $query->where('paid_at', $cursor[0])->where('id', '>', $cursor[1]);
                        });
                    });
                }
                $payments = $query->orderBy('paid_at')->orderBy('id')->limit(100)->lockForUpdate()->get();
                if ($payments->isEmpty()) {
                    break;
                }
                // Preserve allocation identities (including released zero rows) without per-payment SELECTs.
                $existing = PaymentAllocation::query()->whereIn('payment_id', $payments->modelKeys())
                    ->orderBy('id')->lockForUpdate()->get()->keyBy(fn ($row) => $row->payment_id.':'.$this->targetColumn($row).':'.$row->{$this->targetColumn($row)});
                foreach ($payments as $payment) {
                    $cursor = [$payment->getRawOriginal('paid_at'), $payment->id];
                    $available = Decimal::subtract((string) $payment->amount, (string) $payment->getAttribute('allocated_amount'));
                    while ($index < $charges->count() && Decimal::compare($available, '0') > 0) {
                        $charge = $charges[$index];
                        $remaining = Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount);
                        $amount = Decimal::compare($available, $remaining) < 0 ? $available : $remaining;
                        $key = $payment->id.':'.$charge->target_type.':'.$charge->id;
                        $row = $existing->get($key);
                        if ($row) {
                            $row->update(['amount' => Decimal::add((string) $row->amount, $amount)]);
                        } else {
                            $row = $payment->allocations()->create([$charge->target_type => $charge->id, 'amount' => $amount]);
                            $existing->put($key, $row);
                        }
                        $this->auditTarget($payment, $charge->target_type, $charge->id, $amount, $row->id);
                        $charge->allocated_amount = Decimal::add((string) $charge->allocated_amount, $amount);
                        $available = Decimal::subtract($available, $amount);
                        $charge->changed = true;
                        if (Decimal::compare((string) $charge->allocated_amount, (string) $charge->charge_amount) >= 0) {
                            $index++;
                        }
                    }
                    if ($index >= $charges->count()) {
                        break;
                    }
                }
                if ($payments->count() < 100) {
                    break;
                }
            }
            foreach ($charges as $charge) {
                if ($charge->target_type === 'bill_id' && ($charge->changed ?? false)) {
                    Bill::query()->whereKey($charge->id)->update([
                        'status' => Decimal::compare((string) $charge->allocated_amount, (string) $charge->charge_amount) >= 0 ? 'PAID' : 'PARTIALLY_PAID',
                    ]);
                }
            }
        });
    }

    private function targetColumn(PaymentAllocation $row): string
    {
        return $row->bill_id !== null ? 'bill_id' : ($row->reconnection_request_id !== null ? 'reconnection_request_id' : 'account_adjustment_id');
    }

    private function auditTarget(Payment $payment, string $column, int $id, string $amount, int $allocationId, ?User $actor = null, ?string $reason = null, ?string $key = null): void
    {
        // The original bill hash deliberately stays unchanged for old replay compatibility.
        $payload = ['payment' => $payment->id, $column === 'bill_id' ? 'bill' : $column => $id, 'amount' => $amount];
        if ($column !== 'bill_id') {
            $payload += ['actor' => $actor?->id, 'mode' => $actor ? 'ADMIN_TARGET' : 'FIFO', 'reason' => $reason];
        }
        DB::table('payment_allocation_operations')->insert([
            'operation_key' => $key ?? (string) Str::uuid(), 'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'payment_allocation_id' => $allocationId, 'amount' => $amount,
            'allocated_by' => $actor?->id, 'allocation_mode' => $actor ? 'ADMIN_TARGET' : 'FIFO', 'reason' => $reason,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertRecorder(User $actor): User
    {
        $actor = User::query()->sharedLock()->findOrFail($actor->id);
        if (! $actor->active || ! in_array($actor->role, ['ADMIN', 'METER_AGENT'], true)) {
            throw new RuntimeException('An active staff recorder is required.');
        }

        return $actor;
    }

    private function assertAdmin(User $actor): User
    {
        $actor = $this->assertRecorder($actor);
        if ($actor->role !== 'ADMIN') {
            throw new RuntimeException('An active ADMIN is required to target a charge.');
        }

        return $actor;
    }

    private function targetLocked(Payment $payment, ReconnectionRequest|AccountAdjustment $target, string $column, Customer $customer, User $actor, ?string $reason, ?string $amount = null, ?string $operationKey = null): void
    {
        $class = $target::class;
        $stored = $class::query()->findOrFail($target->id);
        if ($stored->connection_id !== null) {
            // Settlement follows the charge's snapshotted owner, not a later
            // connection owner. Service restoration has separate ownership checks.
            Connection::query()->whereKey($stored->connection_id)->lockForUpdate()->firstOrFail();
        }
        $fresh = $class::query()->lockForUpdate()->findOrFail($target->id);
        if ($fresh->customer_id !== $customer->id || $fresh->connection_id !== $stored->connection_id) {
            throw new RuntimeException('The selected charge ownership changed. Please retry.');
        }
        if ($fresh instanceof AccountAdjustment && ! in_array($fresh->type, ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT'], true)) {
            throw new RuntimeException('Only opening balances and debit adjustments can receive allocations.');
        }
        $remaining = Decimal::subtract(
            (string) ($fresh instanceof ReconnectionRequest ? $fresh->fee_amount : $fresh->amount),
            (string) PaymentAllocation::query()->where($column, $fresh->id)->sum('amount'),
        );
        $available = Decimal::subtract((string) $payment->amount, (string) $payment->allocations()->sum('amount'));
        $amount ??= Decimal::compare($available, $remaining) < 0 ? $available : $remaining;
        if (Decimal::compare($amount, $available) > 0 || Decimal::compare($amount, $remaining) > 0) {
            throw new RuntimeException('Allocation exceeds the payment availability or charge outstanding.');
        }
        if (Decimal::compare($amount, '0') <= 0) {
            return;
        }
        $row = $payment->allocations()->where($column, $fresh->id)->lockForUpdate()->first();
        if ($row) {
            $row->update(['amount' => Decimal::add((string) $row->amount, $amount)]);
        } else {
            $row = $payment->allocations()->create([$column => $fresh->id, 'amount' => $amount]);
        }
        $this->auditTarget($payment, $column, $fresh->id, $amount, $row->id, $actor, $reason, $operationKey);
    }

    public function allocateReconnection(Payment $payment, ReconnectionRequest $request, string $amount, User $actor, ?string $reason = null, ?string $operationKey = null): void
    {
        $this->validateOperationKey($operationKey);
        $amount = $this->normalizeAmount($amount, 'Allocation');
        $hash = hash('sha256', json_encode([
            'payment' => $payment->id, 'reconnection_request_id' => $request->id, 'amount' => $amount,
            'actor' => $actor->id, 'mode' => 'ADMIN_TARGET', 'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        try {
            DB::transaction(function () use ($payment, $request, $amount, $actor, $reason, $operationKey, $hash) {
                $customerId = Payment::query()->whereKey($payment->id)->value('customer_id');
                $customer = Customer::query()->lockForUpdate()->findOrFail((int) $customerId);
                CustomerMigrationHold::assertClear($customer);
                $actor = $this->assertAdmin($actor);
                // Revalidate ownership even on replay.
                $stored = ReconnectionRequest::query()->findOrFail($request->id);
                $connection = Connection::query()->whereKey($stored->connection_id)->lockForUpdate()->firstOrFail();
                $stored = ReconnectionRequest::query()->lockForUpdate()->findOrFail($request->id);
                if ($stored->customer_id !== $customer->id
                    || $stored->connection_id !== $connection->id) {
                    throw new RuntimeException('Payment and reconnection request belong to different customers.');
                }
                $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
                if ($payment->customer_id !== $customer->id) {
                    throw new RuntimeException('Payment ownership changed. Please retry.');
                }
                if ($this->existingAllocationOperation($operationKey, $hash)) {
                    return;
                }
                $this->targetLocked($payment, $request, 'reconnection_request_id', $customer, $actor, $reason, $amount, $operationKey);
                $this->applyCustomerCredit($customer);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! $this->existingAllocationOperationAfterRollback($payment, $operationKey, $hash)) {
                throw $e;
            }
        }
    }

    public function allocate(Payment $payment, Bill $bill, string $amount, ?string $operationKey = null, ?User $actor = null, ?string $reason = null): void
    {
        $this->validateOperationKey($operationKey);
        $amount = $this->normalizeAmount($amount, 'Allocation');
        $actor ??= auth()->user();
        if (! $actor instanceof User) {
            throw new RuntimeException('Supply an active ADMIN actor to target a bill.');
        }
        $hash = hash('sha256', json_encode([
            'payment' => $payment->id, 'bill' => $bill->id, 'amount' => $amount,
        ], JSON_THROW_ON_ERROR));

        try {
            DB::transaction(function () use ($payment, $bill, $amount, $operationKey, $hash, $actor, $reason) {
                // Discover ownership from storage, never from a caller's stale model.
                $customerId = Payment::query()->whereKey($payment->id)->value('customer_id');
                $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
                CustomerMigrationHold::assertClear($customer);
                $bill = $this->lockBill($bill, $customer, 'Payment and bill belong to different customers.');
                $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
                $actor = $this->assertAdmin($actor);

                if ($payment->customer_id !== $customer->id) {
                    throw new RuntimeException('Payment and bill belong to different customers.');
                }
                if ($this->existingAllocationOperation($operationKey, $hash)) {
                    return;
                }

                $allocationId = $this->allocateLocked($payment, $bill, $amount, $operationKey !== null);
                $this->auditTarget($payment, 'bill_id', $bill->id, $amount, $allocationId, $actor, $reason, $operationKey);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Resolve global key races only after rolling back allocation and status changes.
            if (! $this->existingAllocationOperationAfterRollback($payment, $operationKey, $hash)) {
                throw $e;
            }
        }
    }

    private function existingAllocationOperationAfterRollback(Payment $payment, ?string $key, string $hash): bool
    {
        // Savepoint rollback can release the original lock; never acknowledge a held-source command.
        return DB::transaction(function () use ($payment, $key, $hash) {
            $customerId = Payment::query()->whereKey($payment->id)->value('customer_id');
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            CustomerMigrationHold::assertClear($customer);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($payment->customer_id !== $customer->id) {
                throw new RuntimeException('Payment ownership changed. Please retry.');
            }

            return $this->existingAllocationOperation($key, $hash);
        });
    }

    private function existingAllocationOperation(?string $key, string $hash): bool
    {
        $existing = $key === null ? null : DB::table('payment_allocation_operations')->where('operation_key', $key)->first();
        if ($existing && $existing->payload_hash !== $hash) {
            throw new RuntimeException('This operation key has already been used for a different payment allocation.');
        }

        return $existing !== null;
    }

    /** Manual bill transfer; automatic FIFO uses batch-loaded balances and allocations above. */
    private function allocateLocked(Payment $payment, Bill $bill, string $amount, bool $allowTopUp = false): int
    {
        $allocation = $payment->allocations()->where('bill_id', $bill->id)->lockForUpdate()->first();
        if ($allocation && ! $allowTopUp) {
            throw new RuntimeException('This payment already has an allocation to this bill. An operation key is required for an intentional top-up.');
        }

        // Parent locks serialize aggregate reads, including the case with no allocation rows yet.
        $remaining = Decimal::subtract((string) $payment->amount, (string) $payment->allocations()->sum('amount'), 2);
        if (Decimal::compare($amount, $remaining, 2) > 0) {
            throw new RuntimeException('Allocation exceeds the remaining payment amount.');
        }
        if (Decimal::compare($amount, $this->outstanding($bill), 2) > 0) {
            throw new RuntimeException('Allocation exceeds the bill outstanding balance.');
        }

        if ($allocation) {
            $allocation->update(['amount' => Decimal::add((string) $allocation->amount, $amount, 2)]);
        } else {
            $allocation = $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => $amount]);
        }
        $this->updateBillStatus($bill);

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
        if ($freshBill->status === 'VOID') {
            throw new RuntimeException('Void bills cannot receive payment allocations.');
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
        ?ReconnectionRequest $reconnectionRequest = null,
        ?string $allocationReason = null,
        ?AccountAdjustment $accountAdjustment = null,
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
        if (count(array_filter([$bill, $reconnectionRequest, $accountAdjustment])) > 1) {
            throw new RuntimeException('Select only one charge target.');
        }
        $payload = [
            'customer' => $customer->id, 'bill' => $bill?->id, 'actor' => $recordedBy->id,
            'amount' => $amount, 'method' => $method, 'date' => $paidAt->toIso8601String(),
            'reference' => $transactionReference, 'notes' => $notes,
        ];
        if ($reconnectionRequest || $accountAdjustment || $allocationReason !== null) {
            $payload += ['reconnection_request' => $reconnectionRequest?->id, 'account_adjustment' => $accountAdjustment?->id, 'allocation_reason' => $allocationReason];
        }
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($customer, $bill, $amount, $method, $paidAt, $recordedBy, $transactionReference, $notes, $operationKey, $hash, $reconnectionRequest, $allocationReason, $accountAdjustment) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $recordedBy = $this->assertRecorder($recordedBy);
                if ($bill || $reconnectionRequest || $accountAdjustment) {
                    if ($recordedBy->role !== 'ADMIN') {
                        throw new RuntimeException('An active ADMIN is required to target a charge.');
                    }
                }
                if ($bill) {
                    $bill = $this->lockBill($bill, $customer, 'The selected bill does not belong to this customer.');
                    $connectionId = $bill->connection_id;
                } elseif ($reconnectionRequest || $accountAdjustment) {
                    $target = $reconnectionRequest ?? $accountAdjustment;
                    $class = $target::class;
                    $stored = $class::query()->findOrFail($target->id);
                    $connectionId = $stored->connection_id;
                    if ($connectionId !== null) {
                        Connection::query()->whereKey($connectionId)->lockForUpdate()->firstOrFail();
                    }
                    $fresh = $class::query()->lockForUpdate()->findOrFail($stored->id);
                    if ($fresh->customer_id !== $customer->id || $fresh->connection_id !== $connectionId) {
                        throw new RuntimeException('The selected charge ownership changed. Please retry.');
                    }
                    if ($fresh instanceof AccountAdjustment && ! in_array($fresh->type, ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT'], true)) {
                        throw new RuntimeException('Only opening balances and debit adjustments can receive allocations.');
                    }
                } else {
                    $connectionId = $customer->connections()->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->first()?->id;
                }
                // An exact receipt replay only returns the original receipt; it never reapplies credit.
                if ($existing = $this->existingOperation($operationKey, $hash)) {
                    return $existing;
                }
                CustomerMigrationHold::assertClear($customer);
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
                        $id = $this->allocateLocked($payment, $bill, $allocation);
                        $this->auditTarget($payment, 'bill_id', $bill->id, $allocation, $id, $recordedBy, $allocationReason);
                    } else {
                        $this->updateBillStatus($bill);
                    }
                } elseif ($reconnectionRequest || $accountAdjustment) {
                    $target = $reconnectionRequest ?? $accountAdjustment;
                    $column = $reconnectionRequest ? 'reconnection_request_id' : 'account_adjustment_id';
                    $this->targetLocked($payment, $target, $column, $customer, $recordedBy, $allocationReason);
                }
                $this->applyCustomerCredit($customer);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A global key can race across different customer locks. The failed transaction is rolled back first.
            return $this->existingOperation($operationKey, $hash) ?? throw $e;
        }
    }
}
