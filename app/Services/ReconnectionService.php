<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Decimal;
use App\Support\Idempotency;
use App\Support\Staff;
use Carbon\CarbonInterface;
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
                ->where('status', '!=', 'CONFIRMED')->lockForUpdate()->first();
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
                'connection_id' => $connection->id, 'fee_amount' => $fee, 'assessed_at' => today(),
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
            app(WorkOrderService::class)->closeFor($request->connection_id, 'RECONNECTION', 'Approval withdrawn ('.$why.'): do not reconnect.', $actor);
            ActivityLog::record('approval withdrawn', $request, ['status' => ['APPROVED', 'PENDING']], 'Reconnection approval withdrawn: '.$why.'. Approve it again once it qualifies.');
            $withdrawn++;
        }

        return $withdrawn;
    }

    public function feeOutstanding(ReconnectionRequest $request): string
    {
        $remaining = Decimal::subtract((string) $request->fee_amount, (string) $request->paymentAllocations()->sum('amount'));

        return Decimal::compare($remaining, '0') > 0 ? $remaining : '0.00';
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
