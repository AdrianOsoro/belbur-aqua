<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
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
            CustomerMigrationHold::assertClear($customer);
            $actor = $this->admin($actor);
            $this->lifecycle->assertActiveCustomer($customer);
            $cycleId = $this->latestDisconnectionId($connection);
            // Omitted intent is supported only for legacy connections without event history.
            if (($operationKey === null && ($cycleId !== null || $expectedDisconnectionId !== null))
                || ($operationKey !== null && ! Str::isUuid($operationKey))
                || $cycleId !== $expectedDisconnectionId) {
                throw ValidationException::withMessages(['request' => 'Reconnection intent is stale or invalid. Select the connection again.']);
            }
            $hash = hash('sha256', json_encode([
                $connection->id, $customer->id, $expectedDisconnectionId, $actor->id, $notes,
            ], JSON_THROW_ON_ERROR));
            if ($operationKey !== null) {
                $replay = ReconnectionRequest::query()->where('operation_key', $operationKey)->lockForUpdate()->first();
                if ($replay) {
                    $this->ownership($replay, $customer);
                    if ($replay->connection_id !== $connection->id || $replay->request_payload_hash !== $hash) {
                        throw ValidationException::withMessages(['request' => 'This operation key was already used for a different request payload.']);
                    }
                    $this->currentCycle($replay, $connection);
                    if ($replay->status === 'CONFIRMED') {
                        $this->currentConfirmation($replay, $connection);
                    } else {
                        $this->disconnected($connection);
                    }

                    return $replay;
                }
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
            CustomerMigrationHold::assertClear($customer);
            $actor = $this->admin($actor);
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
            $water = $this->accounts->waterArrears($customer);
            $fee = $this->feeOutstanding($request);
            $this->eligible($water, $fee, $allowWaterArrears, $allowUnpaidFee);
            $request->approvals()->create([
                'approved_by' => $actor->id, 'water_arrears' => $water, 'fee_outstanding' => $fee,
                'allow_water_arrears' => $allowWaterArrears, 'allow_unpaid_fee' => $allowUnpaidFee,
                'reason' => $reason, 'approved_at' => now(),
            ]);
            $request->update(['status' => 'APPROVED']);

            return $request;
        });
    }

    public function confirm(ReconnectionRequest $request, CarbonInterface $effectiveDate, User $actor, ?string $notes = null): ConnectionStatusEvent
    {
        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($effectiveDate, $actor, $notes) {
            CustomerMigrationHold::assertClear($customer);
            $actor = $this->admin($actor);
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
            $this->eligible($this->accounts->waterArrears($customer), $this->feeOutstanding($request), $approval->allow_water_arrears, $approval->allow_unpaid_fee);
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

            return $event;
        });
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

    private function admin(User $actor): User
    {
        $actor = User::query()->sharedLock()->findOrFail($actor->id);
        if (! $actor->active || $actor->role !== 'ADMIN') {
            throw ValidationException::withMessages(['actor' => 'An active ADMIN is required for reconnection.']);
        }

        return $actor;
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
            throw ValidationException::withMessages(['water_arrears' => 'Settle water arrears or explicitly approve a water-arrears exception.']);
        }
        if (Decimal::compare($fee, '0') > 0 && ! $allowFee) {
            throw ValidationException::withMessages(['fee' => 'Pay the reconnection fee or explicitly approve an unpaid-fee exception.']);
        }
    }
}
