<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            $createdBy = User::query()->sharedLock()->findOrFail($createdBy->id);
            if (! $createdBy->active || $createdBy->role !== 'ADMIN') {
                throw ValidationException::withMessages(['actor' => 'An active ADMIN is required for disconnection.']);
            }

            $reason = trim($reason);
            $hash = null;
            if ($operationKey !== null) {
                if (! Str::isUuid($operationKey)) {
                    throw ValidationException::withMessages(['operationKey' => 'Select the connection again to create a valid disconnection intent.']);
                }
                $hash = hash('sha256', json_encode([
                    $connection->customer_id, $connection->id, $createdBy->id,
                    $effectiveDate->toDateString(), $reason, $notes, $expectedStatusEventId,
                ], JSON_THROW_ON_ERROR));
                $replay = ConnectionStatusEvent::query()->where('operation_key', $operationKey)->lockForUpdate()->first();
                if ($replay) {
                    if ($replay->connection_id !== $connection->id
                        || $replay->event_type !== 'DISCONNECTION'
                        || $replay->operation_payload_hash !== $hash) {
                        throw ValidationException::withMessages(['operationKey' => 'This operation key was already used for a different payload or connection owner.']);
                    }

                    // The original audit event is not a claim about the current service state.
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
            DB::select("SELECT set_config('belbur.held_customer_disconnect_connection_id', ?, true)", [(string) $connection->id]);
            DB::select("SELECT set_config('belbur.held_customer_disconnect_actor_id', ?, true)", [(string) $createdBy->id]);

            $event = ConnectionStatusEvent::create([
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
            DB::select("SELECT set_config('belbur.held_customer_disconnect_connection_id', ?, true)", ['']);
            DB::select("SELECT set_config('belbur.held_customer_disconnect_actor_id', ?, true)", ['']);

            return $event;
        });
    }

    /** @param numeric-string $reconnectionFee */
    public function reconnect(
        Connection $connection,
        CarbonInterface $effectiveDate,
        string $reconnectionFee,
        User $createdBy,
        ?string $notes = null,
    ): ConnectionStatusEvent {
        throw ValidationException::withMessages([
            'connection' => 'Use ReconnectionService to request, approve and confirm reconnection; direct reconnection is no longer allowed.',
        ]);
    }
}
