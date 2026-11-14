<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MissedReading;
use App\Models\User;
use App\Sms\CustomerNotifications;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Records why a meter could not be read. Meter agents and administrators may report. */
class MissedReadingService
{
    public function report(MeterInstallation $installation, CarbonInterface $month, string $reason, User $actor, ?string $notes = null, ?string $photoPath = null): MissedReading
    {
        if (! array_key_exists($reason, MissedReading::REASONS)) {
            throw ValidationException::withMessages(['missedReason' => 'Choose why the meter could not be read.']);
        }
        $notes = $notes === null ? null : (trim($notes) === '' ? null : trim($notes));
        if ($reason === 'OTHER' && $notes === null) {
            throw ValidationException::withMessages(['missedNotes' => 'Say what stopped the reading.']);
        }
        $period = CarbonImmutable::parse($month->toDateString())->startOfMonth();
        if ($period->toDateString() > BusinessDate::today()->startOfMonth()->toDateString()) {
            throw ValidationException::withMessages(['missedReason' => 'A future month cannot be reported.']);
        }

        $missed = DB::transaction(function () use ($installation, $period, $reason, $actor, $notes, $photoPath) {
            $actor = Staff::readingRecorder($actor);
            $installation = MeterInstallation::query()->lockForUpdate()->findOrFail($installation->id);
            if ($installation->removed_at !== null) {
                throw ValidationException::withMessages(['missedReason' => 'This meter has been removed.']);
            }
            $connectedAt = Connection::query()->whereKey($installation->connection_id)->value('connected_at');
            if ($connectedAt !== null && $period->format('Y-m') < CarbonImmutable::parse((string) $connectedAt)->format('Y-m')) {
                throw ValidationException::withMessages(['missedReason' => 'This connection is billed from '.CarbonImmutable::parse((string) $connectedAt)->format('F Y').': '.$period->format('F Y').' is not its month.']);
            }
            if ($period->format('Y-m') < $installation->installed_at->format('Y-m')) {
                throw ValidationException::withMessages(['missedReason' => 'This meter was fitted in '.$installation->installed_at->format('F Y').': there was nothing to read in '.$period->format('F Y').'.']);
            }
            // Only for a connection on the round (an agent's screen opened before the disconnection).
            $status = Connection::query()->whereKey($installation->connection_id)->value('status');
            if ($status !== 'ACTIVE' && ! Staff::permits($actor, 'manage')) {
                throw ValidationException::withMessages(['missedReason' => 'This connection is no longer active, so it is not on the reading round. Tell the office.']);
            }
            $hasReading = $installation->readings()->where('reading_purpose', 'BILLING')->whereDate('billing_period', $period->toDateString())->exists();
            if ($hasReading) {
                throw ValidationException::withMessages(['missedReason' => 'This meter already has a reading for '.$period->format('F Y').'.']);
            }

            $missed = MissedReading::query()->updateOrCreate(
                ['meter_installation_id' => $installation->id, 'billing_period' => $period->toDateString()],
                ['connection_id' => $installation->connection_id, 'reason' => $reason, 'notes' => $notes, 'reported_by' => $actor->id]
                    + ($photoPath !== null ? ['photo_path' => $photoPath] : []),
            );
            if ($missed->isMeterFault()) {
                $job = app(WorkOrderService::class)->raise('meter-fault:'.$installation->connection_id, [
                    'type' => 'METER_FAULT', 'connection_id' => $installation->connection_id,
                    'title' => MissedReading::label($reason).' – replace or repair',
                    'description' => 'Reported from the walk list for '.$period->format('F Y').($notes ? ': '.$notes : '.').' Bills are estimated until the meter is replaced.',
                ], $actor);
                // An inactive customer: recorded, but no crew sent (their water is off); cancelled as by the
                // deactivation, so reactivating reopens it and closing the connection still marks the meter faulty.
                // (Not raised at all, a meter reported broken went back into stock.)
                if ($job->isOpen() && Customer::query()->whereKey($installation->connection?->customer_id)->value('status') !== 'ACTIVE') {
                    $job->update(['status' => 'CANCELLED', 'outcome' => WorkOrderService::CUSTOMER_DEACTIVATED, 'completed_at' => now(), 'completed_by' => $actor->id]);
                }
            }
            ActivityLog::record('reported', $installation->connection, [], 'Meter not read for '.$period->format('F Y').': '.MissedReading::label($reason).($notes ? ' ('.$notes.')' : ''));

            return $missed;
        });

        // Access problems the customer can fix: ask them, once a month per meter.
        // Not to a customer whose water is off: "give us access so your bill is not estimated" made no sense.
        if (in_array($missed->reason, MissedReading::ACCESS_PROBLEMS, true) && $missed->connection->status === 'ACTIVE') {
            app(CustomerNotifications::class)->missedReading($missed->connection->customer, $missed);
        }

        return $missed;
    }
}
