<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\User;
use App\Support\Idempotency;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class ConnectionStatusService
{
    public function __construct(private CustomerConnectionLifecycleService $lifecycle) {}

    /** Unkeyed legacy calls are supported, but are not replay protected. */
    public function disconnect(
        Connection $connection,
        CarbonInterface $effectiveDate,
        string $reason,
        User $createdBy,
        ?string $notes = null,
        ?string $operationKey = null,
        ?int $expectedStatusEventId = null,
    ): ConnectionStatusEvent {
        return $this->lifecycle->withLockedConnection($connection, function (Connection $connection) use ($effectiveDate, $reason, $createdBy, $notes, $operationKey, $expectedStatusEventId) {
            $createdBy = Staff::admin($createdBy);

            $reason = trim($reason);
            $hash = null;
            if ($operationKey !== null) {
                Idempotency::assertValidKey($operationKey);
                $hash = Idempotency::hash([
                    $connection->customer_id, $connection->id, $createdBy->id,
                    $effectiveDate->toDateString(), $reason, $notes, $expectedStatusEventId,
                ]);
                // The original audit event is not a claim about the current service state.
                if ($replay = Idempotency::replay(ConnectionStatusEvent::query()->lockForUpdate(), $operationKey, $hash)) {
                    return $replay;
                }
                if ($connection->statusEvents()->orderByDesc('id')->value('id') !== $expectedStatusEventId) {
                    throw ValidationException::withMessages(['connection' => 'Disconnection intent is stale. Select the connection again.']);
                }
            }

            if ($connection->status !== 'ACTIVE') {
                throw ValidationException::withMessages([
                    'connection' => 'Only an active connection can be disconnected.',
                ]);
            }

            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A disconnection reason is required.',
                ]);
            }

            $this->lifecycle->validateEffectiveDate($connection, $effectiveDate);
            $connection->update(['status' => 'DISCONNECTED']);

            app(WorkOrderService::class)->closeFor($connection->id, 'DISCONNECTION', 'Disconnection recorded for '.$effectiveDate->format('j M Y').'.', $createdBy);

            return ConnectionStatusEvent::create([
                'connection_id' => $connection->id,
                'event_type' => 'DISCONNECTION',
                'effective_date' => $effectiveDate,
                'reason' => $reason,
                'reconnection_fee' => null,
                'notes' => $notes,
                'created_by' => $createdBy->id,
                'operation_key' => $operationKey,
                'operation_payload_hash' => $hash,
            ]);
        });
    }
}
