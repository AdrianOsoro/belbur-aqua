<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\MeterReading;
use App\Models\User;
use App\Support\Idempotency;
use App\Support\Staff;
use Carbon\CarbonImmutable;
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
        bool $historical = false,
    ): ConnectionStatusEvent {
        return $this->lifecycle->withLockedConnection($connection, function (Connection $connection) use ($effectiveDate, $reason, $createdBy, $notes, $operationKey, $expectedStatusEventId, $historical) {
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

            $this->lifecycle->validateEffectiveDate($connection, $effectiveDate, $historical);
            // Backdated over a month already billed: that month would have been without water from its 1st, yet
            // keep its water charge and standing fee.
            $billed = Bill::query()->where('connection_id', $connection->id)->where('status', '<>', BillStatus::Void->value)
                ->whereDate('billing_period', '>=', $effectiveDate->toDateString())->orderBy('billing_period')->value('billing_period');
            if ($billed !== null) {
                throw ValidationException::withMessages([
                    'effective_date' => CarbonImmutable::parse((string) $billed)->format('F Y').' is already billed for this connection. Choose a date after '
                        .CarbonImmutable::parse((string) $billed)->format('j F Y').', or correct that bill first.',
                ]);
            }
            // Nor in or before a closed month: that month's missing list and the next bill's months changed after it
            // went to the accountant (as for a reconnection). (Not a past disconnection recorded by the import,
            // $historical: the import failed once any month was closed. Any other never-billed connection is held
            // to it too, or it slipped off closed months' missing lists.)
            if (! $historical && ($closed = app(BillingPeriodService::class)->closedFrom($effectiveDate)) !== null) {
                throw ValidationException::withMessages([
                    'effective_date' => $closed->format('F Y').' is closed: date the disconnection after it, in an open month.',
                ]);
            }
            // Nor before the meter was last read: water was flowing then (a reading dated 1 Oct showed use while
            // the history said the water was off from 15 Sep).
            // (A real reading: an estimate is dated the month's last day without anyone seeing the meter.)
            $lastRead = MeterReading::query()->whereIn('meter_installation_id', $connection->meterInstallations()->select('id'))
                ->where('is_estimated', false)->max('reading_date');
            if ($lastRead !== null && $effectiveDate->toDateString() < CarbonImmutable::parse((string) $lastRead)->toDateString()) {
                throw ValidationException::withMessages([
                    'effective_date' => 'The meter was read on '.CarbonImmutable::parse((string) $lastRead)->format('j M Y').', so the water was on until then. Choose that day or later.',
                ]);
            }
            $connection->update(['status' => 'DISCONNECTED']);

            app(WorkOrderService::class)->closeFor($connection->id, 'DISCONNECTION', 'Disconnection recorded for '.$effectiveDate->format('j M Y').'.', $createdBy);
            app(UrgentJobs::class)->connectionOff($connection->id, $createdBy);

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
