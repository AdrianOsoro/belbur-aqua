<?php

namespace App\Services;

use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\PaymentAllocationAdjustment;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Idempotency;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReconnectionService
{
    public function __construct(
        private CustomerConnectionLifecycleService $lifecycle,
        private AccountService $accounts,
        private PaymentService $payments,
    ) {}

    public function request(Connection $connection, User $actor, ?string $notes = null, ?int $expectedDisconnectionId = null, ?string $operationKey = null): ReconnectionRequest
    {
        return $this->lifecycle->withLockedConnection($connection, function (Connection $connection, Customer $customer) use ($actor, $notes, $expectedDisconnectionId, $operationKey) {
            $actor = Staff::admin($actor);
            $this->lifecycle->assertActiveCustomer($customer);
            $cycleId = $this->latestDisconnectionId($connection);
            // Omitted intent is supported only for legacy connections without event history.
            Idempotency::assertValidKey($operationKey);
            if (($operationKey === null && ($cycleId !== null || $expectedDisconnectionId !== null))
                || $cycleId !== $expectedDisconnectionId) {
                throw ValidationException::withMessages(['request' => 'Reconnection intent is stale or invalid. Select the connection again.']);
            }
            $hash = Idempotency::hash([
                $connection->id, $customer->id, $expectedDisconnectionId, $actor->id, $notes,
            ]);
            if ($replay = Idempotency::replay(ReconnectionRequest::query()->lockForUpdate(), $operationKey, $hash, 'request_payload_hash')) {
                $this->ownership($replay, $customer);
                $this->currentCycle($replay, $connection);
                if ($replay->status === 'CONFIRMED') {
                    $this->currentConfirmation($replay, $connection);
                } else {
                    $this->disconnected($connection);
                }

                return $replay;
            }
            $this->disconnected($connection);
            $existing = ReconnectionRequest::query()->where('connection_id', $connection->id)
                ->whereIn('status', ['PENDING', 'APPROVED'])->lockForUpdate()->first(); // a cancelled request does not block a new one
            if ($existing) {
                $this->ownership($existing, $customer);
                $this->currentCycle($existing, $connection);

                // One charge per current cycle. A fresh selection can resume it,
                // but never replace its original assessment payload or audit actor.
                return $existing;
            }
            $fee = Decimal::normalize((string) config('billing.reconnection_fee', '1000.00'), 2);
            if (Decimal::compare($fee, '0') < 0 || Decimal::compare($fee, '9999999999.99') > 0) {
                throw ValidationException::withMessages(['fee' => 'Configured reconnection fee is outside the supported range.']);
            }
            $request = ReconnectionRequest::create([
                'request_number' => 'REC-'.Str::uuid(), 'customer_id' => $customer->id,
                'connection_id' => $connection->id, 'fee_amount' => $fee, 'assessed_at' => BusinessDate::today(),
                'requested_by' => $actor->id, 'notes' => $notes, 'status' => 'PENDING',
                'disconnection_event_id' => $expectedDisconnectionId,
                'operation_key' => $operationKey ?? (string) Str::uuid(),
                'request_payload_hash' => $hash,
            ]);
            $this->payments->applyCustomerCredit($customer);

            return $request->refresh();
        });
    }

    public function approve(ReconnectionRequest $request, User $actor, bool $allowWaterArrears = false, bool $allowUnpaidFee = false, ?string $reason = null): ReconnectionRequest
    {
        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($actor, $allowWaterArrears, $allowUnpaidFee, $reason) {
            $actor = Staff::admin($actor);
            $this->disconnected($connection);
            $this->currentCycle($request, $connection);
            $this->lifecycle->assertActiveCustomer($customer);
            if ($request->status === 'CONFIRMED') {
                throw ValidationException::withMessages(['request' => 'This request is already confirmed.']);
            }
            // A cancelled request (another admin, or a stale screen) is not approved: water went back on with
            // no fee and no reason.
            if (! in_array($request->status, ['PENDING', 'APPROVED'], true) || $request->cancelled_at !== null) {
                throw ValidationException::withMessages(['request' => 'This request was cancelled. Start a new request to reconnect.']);
            }
            $reason = $reason === null ? null : trim($reason);
            if (($allowWaterArrears || $allowUnpaidFee) && ! filled($reason)) {
                throw ValidationException::withMessages(['reason' => 'A reason is required for each requested financial exception.']);
            }
            $water = $this->accounts->overdueWaterArrears($customer); // only overdue water blocks a reconnection
            $fee = $this->feeOutstanding($request);
            $this->eligible($water, $fee, $allowWaterArrears, $allowUnpaidFee);
            $request->approvals()->create([
                'approved_by' => $actor->id, 'water_arrears' => $water, 'fee_outstanding' => $fee,
                'allow_water_arrears' => $allowWaterArrears, 'allow_unpaid_fee' => $allowUnpaidFee,
                'reason' => $reason, 'approved_at' => now(),
            ]);
            $request->update(['status' => 'APPROVED']);
            app(WorkOrderService::class)->raise('reconnection:'.$request->id, [
                'type' => 'RECONNECTION', 'connection_id' => $connection->id, 'priority' => 'URGENT',
                'title' => 'Reconnect '.$connection->connection_number,
                'description' => 'Approved reconnection '.$request->request_number.'. Confirm it on Reconnections once the water is back on.',
            ], $actor);

            return $request;
        });
    }

    public function confirm(ReconnectionRequest $request, CarbonInterface $effectiveDate, User $actor, ?string $notes = null): ConnectionStatusEvent
    {
        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($effectiveDate, $actor, $notes) {
            $actor = Staff::admin($actor);
            $this->lifecycle->assertActiveCustomer($customer);
            $this->currentCycle($request, $connection);
            if ($request->status === 'CANCELLED' || $request->cancelled_at !== null) {
                throw ValidationException::withMessages(['request' => 'This request was cancelled. Start a new request to reconnect.']);
            }
            if ($request->status === 'CONFIRMED') {
                $this->currentConfirmation($request, $connection);
                $event = ConnectionStatusEvent::query()->findOrFail($request->status_event_id);
                if ($event->effective_date->toDateString() !== $effectiveDate->toDateString()) {
                    throw ValidationException::withMessages(['effective_date' => 'This request was already confirmed on another date.']);
                }

                return $event;
            }
            $this->disconnected($connection);
            $this->lifecycle->assertActiveCustomer($customer);
            if ($request->status !== 'APPROVED') {
                throw ValidationException::withMessages(['request' => 'Approve the reconnection request before confirmation.']);
            }
            $approval = $request->approvals()->orderByDesc('id')->firstOrFail();
            $this->eligible($this->accounts->overdueWaterArrears($customer), $this->feeOutstanding($request), $approval->allow_water_arrears, $approval->allow_unpaid_fee);
            $this->lifecycle->validateEffectiveDate($connection, $effectiveDate);
            // Not in a month already closed: dated back into months closed as off all month, those months were billed
            // a standing fee each and came back on the missing-readings list. (Recording it after the crew restored the
            // water, in an open month, is fine.)
            // (Nor before one: dated into an open January, a closed February off all month was billed all the same.)
            if (($closed = BillingPeriod::query()->where('status', 'CLOSED')->whereDate('period', '>=', $effectiveDate->copy()->startOfMonth()->toDateString())->max('period')) !== null) {
                throw ValidationException::withMessages(['effective_date' => CarbonImmutable::parse((string) $closed)->format('F Y').' is closed: date the reconnection after it, in an open month.']);
            }
            $connection->update(['status' => 'ACTIVE']);
            $event = ConnectionStatusEvent::create([
                'connection_id' => $connection->id, 'event_type' => 'RECONNECTION',
                'effective_date' => $effectiveDate, 'reason' => null, 'reconnection_fee' => $request->fee_amount,
                'notes' => $notes, 'created_by' => $actor->id,
            ]);
            $request->update([
                'status' => 'CONFIRMED', 'confirmed_at' => now(), 'confirmed_by' => $actor->id,
                'status_event_id' => $event->id,
            ]);
            app(WorkOrderService::class)->closeFor($connection->id, 'RECONNECTION', 'Reconnection confirmed for '.$effectiveDate->format('j M Y').'.', $actor);

            return $event;
        });
    }

    /**
     * After money leaves a customer's account (a payment reversed or moved), re-check their approved
     * reconnections. One that no longer qualifies goes back to pending and its field job is closed, so a
     * crew does not turn the water on for an approval that has lost its fee payment. Call with the
     * customer locked.
     *
     * @return int approvals withdrawn
     */
    public function withdrawIneligibleApprovals(Customer $customer, User $actor, string $why): int
    {
        $withdrawn = 0;
        $requests = ReconnectionRequest::query()->with('latestApproval')->where('customer_id', $customer->id)->where('status', 'APPROVED')->get();
        foreach ($requests as $request) {
            $approval = $request->latestApproval;
            try {
                $this->eligible($this->accounts->overdueWaterArrears($customer), $this->feeOutstanding($request),
                    (bool) $approval?->allow_water_arrears, (bool) $approval?->allow_unpaid_fee);

                continue;
            } catch (ValidationException) {
                // No longer eligible: withdraw below.
            }
            $request->update(['status' => 'PENDING']);
            app(WorkOrderService::class)->closeFor($request->connection_id, 'RECONNECTION', 'Approval withdrawn ('.$why.'): do not reconnect.', $actor, 'CANCELLED');
            ActivityLog::record('approval withdrawn', $request, ['status' => ['APPROVED', 'PENDING']], 'Reconnection approval withdrawn: '.$why.'. Approve it again once it qualifies.');
            $withdrawn++;
        }

        return $withdrawn;
    }

    /**
     * What is still to pay on the fee. Credit on the account counts too: credit adjustments (an opening credit,
     * a write-off) are never allocated to anything, so a customer who owed nothing at all was refused and told
     * to pay the fee again. The fee is capped at what the customer owes beyond bills not yet due.
     */
    public function feeOutstanding(ReconnectionRequest $request): string
    {
        if ($request->status === 'CANCELLED') {
            return '0.00';
        }
        $remaining = Decimal::subtract((string) $request->fee_amount, (string) $request->paymentAllocations()->sum('amount'));
        if (Decimal::compare($remaining, '0') <= 0) {
            return '0.00';
        }
        $customer = Customer::query()->findOrFail($request->customer_id);
        $accounts = app(AccountService::class);
        $owedNow = Decimal::subtract($accounts->accountBalance($customer), $accounts->notYetDue($customer));

        return Decimal::compare($owedNow, '0') <= 0 ? '0.00' : (Decimal::compare($owedNow, $remaining) < 0 ? $owedNow : $remaining);
    }

    /**
     * Cancel a request that will not go ahead (the customer changed their mind, the connection is closing).
     * The fee is not charged: anything paid towards it becomes credit and is applied to what they owe.
     */
    public function cancel(ReconnectionRequest $request, User $actor, string $reason): ReconnectionRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Say why the request is cancelled (at least 3 characters).']);
        }

        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($actor, $reason) {
            $actor = Staff::admin($actor);
            if (! in_array($request->status, ['PENDING', 'APPROVED'], true)) {
                throw ValidationException::withMessages(['request' => 'Only a pending or approved request can be cancelled.']);
            }
            $this->cancelLocked($request, $customer, $actor, $reason);

            return $request;
        });
    }

    /** Cancel with the customer locked (also used when a connection is closed). */
    public function cancelLocked(ReconnectionRequest $request, Customer $customer, User $actor, string $reason): void
    {
        $fee = (string) $request->fee_amount;
        foreach ($request->paymentAllocations()->where('amount', '>', 0)->lockForUpdate()->get() as $allocation) {
            PaymentAllocationAdjustment::create([
                'payment_allocation_id' => $allocation->id, 'previous_amount' => (string) $allocation->amount, 'new_amount' => '0.00',
                'reason' => 'Reconnection '.$request->request_number.' cancelled: '.$reason, 'adjusted_by' => $actor->id,
            ]);
            $allocation->update(['amount' => '0.00']);
        }
        $request->forceFill(['status' => 'CANCELLED', 'cancelled_at' => now(), 'fee_amount' => '0.00'])->save();
        app(WorkOrderService::class)->closeFor($request->connection_id, 'RECONNECTION', 'Reconnection cancelled: '.$reason, $actor, 'CANCELLED');
        ActivityLog::record('cancelled', $request, ['fee_amount' => [$fee, '0.00']],
            'Reconnection cancelled ('.$reason.'). The KES '.Decimal::format($fee).' fee is not charged.');
        app(PaymentService::class)->reallocateOldestFirst($customer, $actor, 'reconnection '.$request->request_number.' cancelled');
    }

    /** Re-check every approved reconnection (the daily review): bills fall due and charges are added after approval. */
    public function withdrawAllIneligible(User $actor): int
    {
        $withdrawn = 0;
        $ids = ReconnectionRequest::query()->where('status', 'APPROVED')->distinct()->pluck('customer_id')->map(fn ($id): int => (int) $id);
        foreach ($ids as $customerId) {
            $withdrawn += DB::transaction(function () use ($customerId, $actor): int {
                $customer = Customer::query()->lockForUpdate()->whereKey($customerId)->first();

                return $customer === null ? 0 : $this->withdrawIneligibleApprovals($customer, $actor, 'it no longer qualifies');
            });
        }

        return $withdrawn;
    }

    private function locked(ReconnectionRequest $request, callable $operation): mixed
    {
        $stored = ReconnectionRequest::query()->findOrFail($request->id);

        return $this->lifecycle->withLockedConnection(Connection::query()->findOrFail($stored->connection_id), function (Connection $connection, Customer $customer) use ($stored, $operation) {
            $fresh = ReconnectionRequest::query()->lockForUpdate()->findOrFail($stored->id);
            $this->ownership($fresh, $customer);
            if ($fresh->connection_id !== $connection->id) {
                throw ValidationException::withMessages(['request' => 'Request ownership changed. Reload and try again.']);
            }

            return $operation($fresh, $connection, $customer);
        });
    }

    private function ownership(ReconnectionRequest $request, Customer $customer): void
    {
        if ($request->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['request' => 'Request ownership changed. Reload and try again.']);
        }
    }

    private function disconnected(Connection $connection): void
    {
        if ($connection->status !== 'DISCONNECTED') {
            throw ValidationException::withMessages(['connection' => 'Only a disconnected connection can be reconnected.']);
        }
    }

    private function latestDisconnectionId(Connection $connection): ?int
    {
        return $connection->statusEvents()->where('event_type', 'DISCONNECTION')->orderByDesc('id')->value('id');
    }

    private function currentCycle(ReconnectionRequest $request, Connection $connection): void
    {
        if ($request->disconnection_event_id !== $this->latestDisconnectionId($connection)) {
            throw ValidationException::withMessages(['request' => 'This request belongs to an older disconnection cycle. Select the connection again.']);
        }
    }

    private function currentConfirmation(ReconnectionRequest $request, Connection $connection): void
    {
        if ($connection->status !== 'ACTIVE'
            || $connection->statusEvents()->orderByDesc('id')->value('id') !== $request->status_event_id) {
            throw ValidationException::withMessages(['request' => 'This historical confirmation does not represent the current service state.']);
        }
    }

    private function eligible(string $water, string $fee, bool $allowWater, bool $allowFee): void
    {
        if (Decimal::compare($water, '0') > 0 && ! $allowWater) {
            throw ValidationException::withMessages(['water_arrears' => 'Pay the overdue water bills, or explicitly approve a water-arrears exception.']);
        }
        if (Decimal::compare($fee, '0') > 0 && ! $allowFee) {
            throw ValidationException::withMessages(['fee' => 'Pay the reconnection fee or explicitly approve an unpaid-fee exception.']);
        }
    }
}
