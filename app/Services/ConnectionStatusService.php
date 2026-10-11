<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class ConnectionStatusService
{
    public function __construct(private CustomerConnectionLifecycleService $lifecycle) {}

    public function disconnect(
        Connection $connection,
        CarbonInterface $effectiveDate,
        string $reason,
        User $createdBy,
        ?string $notes = null,
    ): ConnectionStatusEvent {
        return $this->lifecycle->withLockedConnection($connection, function (Connection $connection) use ($effectiveDate, $reason, $createdBy, $notes) {
            if ($connection->status !== 'ACTIVE') {
                throw ValidationException::withMessages([
                    'connection' => 'Only an active connection can be disconnected.',
                ]);
            }

            $reason = trim($reason);
            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A disconnection reason is required.',
                ]);
            }

            $this->lifecycle->validateEffectiveDate($connection, $effectiveDate);
            $connection->update(['status' => 'DISCONNECTED']);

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

    /** @param numeric-string $reconnectionFee */
    public function reconnect(
        Connection $connection,
        CarbonInterface $effectiveDate,
        string $reconnectionFee,
        User $createdBy,
        ?string $notes = null,
    ): ConnectionStatusEvent {
        return $this->lifecycle->withLockedConnection($connection, function (Connection $connection, Customer $customer) use ($effectiveDate, $reconnectionFee, $createdBy, $notes) {
            if ($connection->status !== 'DISCONNECTED') {
                throw ValidationException::withMessages([
                    'connection' => 'Only a disconnected connection can be reconnected.',
                ]);
            }

            $this->lifecycle->assertActiveCustomer($customer);
            $this->lifecycle->validateEffectiveDate($connection, $effectiveDate);

            if (bccomp($reconnectionFee, '0.00', 2) < 0) {
                throw ValidationException::withMessages([
                    'reconnection_fee' => 'The reconnection fee cannot be negative.',
                ]);
            }

            $connection->update(['status' => 'ACTIVE']);

            // The fee is charged here, not recorded as paid.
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
