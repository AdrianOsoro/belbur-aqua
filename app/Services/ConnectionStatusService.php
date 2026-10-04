<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConnectionStatusService
{
    public function disconnect(
        Connection $connection,
        CarbonInterface $effectiveDate,
        string $reason,
        User $createdBy,
        ?string $notes = null,
    ): ConnectionStatusEvent {
        return DB::transaction(function () use (
            $connection,
            $effectiveDate,
            $reason,
            $createdBy,
            $notes
        ) {
            /*
             * Lock the connection while changing its status.
             *
             * This prevents two admins from disconnecting/reconnecting
             * the same connection at exactly the same time.
             */
            $connection = Connection::query()
                ->lockForUpdate()
                ->findOrFail($connection->id);

            if ($connection->status !== 'ACTIVE') {
                throw ValidationException::withMessages([
                    'connection' =>
                        'Only an active connection can be disconnected.',
                ]);
            }

            $reason = trim($reason);

            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reason' =>
                        'A disconnection reason is required.',
                ]);
            }

            /*
             * Change the current state.
             */
            $connection->update([
                'status' => 'DISCONNECTED',
            ]);

            /*
             * Preserve the historical event.
             */
            return ConnectionStatusEvent::create([
                'connection_id' => $connection->id,
                'event_type' => 'DISCONNECTION',
                'effective_date' => $effectiveDate,
                'reason' => $reason,
                'reconnection_fee' => null,
                'notes' => $notes,
                'created_by' => $createdBy->id,
            ]);
        });
    }

    public function reconnect(
        Connection $connection,
        CarbonInterface $effectiveDate,
        string $reconnectionFee,
        User $createdBy,
        ?string $notes = null,
    ): ConnectionStatusEvent {
        return DB::transaction(function () use (
            $connection,
            $effectiveDate,
            $reconnectionFee,
            $createdBy,
            $notes
        ) {
            $connection = Connection::query()
                ->lockForUpdate()
                ->findOrFail($connection->id);

            if ($connection->status !== 'DISCONNECTED') {
                throw ValidationException::withMessages([
                    'connection' =>
                        'Only a disconnected connection can be reconnected.',
                ]);
            }

            if (bccomp($reconnectionFee, '0.00', 2) < 0) {
                throw ValidationException::withMessages([
                    'reconnection_fee' =>
                        'The reconnection fee cannot be negative.',
                ]);
            }

            /*
             * Change the current state.
             */
            $connection->update([
                'status' => 'ACTIVE',
            ]);

            /*
             * Preserve the historical event.
             *
             * This records the fee CHARGED at reconnection.
             * It does not claim that the fee was paid.
             */
            return ConnectionStatusEvent::create([
                'connection_id' => $connection->id,
                'event_type' => 'RECONNECTION',
                'effective_date' => $effectiveDate,
                'reason' => null,
                'reconnection_fee' => $reconnectionFee,
                'notes' => $notes,
                'created_by' => $createdBy->id,
            ]);
        });
    }
}