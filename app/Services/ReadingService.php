<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ReadingService
{
    public function __construct(private BillingService $billingService) {}

    public function record(
        MeterInstallation $installation,
        CarbonInterface $billingPeriod,
        CarbonInterface $readingDate,
        string $readingValue,
        User $recordedBy,
        ?string $notes = null,
        string $readingPurpose = 'BILLING',
        ?int $confirmedSameDayReadingId = null,
        ?string $operationalContext = null,
        ?int $expectedConnectionId = null,
    ): ?Bill {
        if ($readingDate->toDateString() > now()->toDateString()) {
            throw ValidationException::withMessages(['readingDate' => 'The actual reading date cannot be in the future.']);
        }
        if ($billingPeriod->copy()->startOfMonth()->toDateString() > now()->startOfMonth()->toDateString()) {
            throw ValidationException::withMessages(['billingPeriod' => 'The billing month cannot be in the future.']);
        }
        $billingPeriod = ($readingPurpose === 'MONITORING' ? $readingDate : $billingPeriod)->copy()->startOfMonth();

        return DB::transaction(function () use ($installation, $billingPeriod, $readingDate, $readingValue, $recordedBy, $notes, $readingPurpose, $confirmedSameDayReadingId, $operationalContext, $expectedConnectionId) {
            // All financial writers acquire the customer lock before subordinate locks.
            $storedInstallation = MeterInstallation::query()->whereKey($installation->id)->firstOrFail();
            $storedConnection = Connection::query()->whereKey($storedInstallation->connection_id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            CustomerMigrationHold::assertClear($customer);
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();

            if ($connection->customer_id !== $customer->id || $installation->connection_id !== $connection->id
                || ($expectedConnectionId !== null && $connection->id !== $expectedConnectionId)) {
                throw ValidationException::withMessages(['currentReading' => 'Meter ownership changed while recording the reading. Please retry.']);
            }

            $recordedBy = User::query()->whereKey($recordedBy->id)->sharedLock()->firstOrFail();
            if (! $recordedBy->active || ! in_array($recordedBy->role, ['ADMIN', 'METER_AGENT'], true)) {
                throw ValidationException::withMessages(['readingPurpose' => 'Only active administrators and meter agents may record readings.']);
            }
            if (! in_array($readingPurpose, ['BILLING', 'MONITORING'], true)) {
                throw ValidationException::withMessages(['readingPurpose' => 'Choose a valid reading purpose.']);
            }
            if ($operationalContext !== null && (
                ! in_array($operationalContext, ['FINAL', 'VERIFICATION', 'INVESTIGATION'], true)
                || $readingPurpose !== 'MONITORING'
                || $recordedBy->role !== 'ADMIN'
                || trim($notes ?? '') === ''
            )) {
                throw ValidationException::withMessages(['operationalContext' => 'Operational readings require an administrator, Monitoring purpose, a valid context and a reason.']);
            }
            if ($connection->status !== 'ACTIVE' && ($readingPurpose !== 'MONITORING' || $operationalContext === null)) {
                throw ValidationException::withMessages(['readingPurpose' => 'Non-active connections require an explicit administrator operational monitoring reading with a reason.']);
            }
            if ($installation->removed_at !== null) {
                throw ValidationException::withMessages(['currentReading' => 'The selected meter has been retired or replaced. Reselect the connection and enter the reading for that meter.']);
            }
            try {
                $normalizedReading = Decimal::normalize($readingValue, 4);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['currentReading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
            }
            if (Decimal::compare($readingValue, '0', strlen($readingValue)) < 0 || Decimal::compare($normalizedReading, '99999999.9999', 4) > 0) {
                throw ValidationException::withMessages(['currentReading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
            }
            $readingValue = $normalizedReading;
            if ($readingDate->toDateString() < $installation->installed_at->toDateString()) {
                throw ValidationException::withMessages(['readingDate' => 'The reading date cannot be before the meter installation date.']);
            }

            if ($readingPurpose === 'BILLING' && (
                Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', $billingPeriod->toDateString())->exists()
                || $installation->readings()->where('reading_purpose', 'BILLING')->whereDate('billing_period', $billingPeriod->toDateString())->exists()
            )) {
                throw ValidationException::withMessages(['billingPeriod' => 'This month already has a billing reading or bill. Save this as Monitoring only, or use Reading Corrections to amend the existing billing reading.']);
            }

            $previousReading = $installation->readings()
                ->where('reading_purpose', 'BILLING')
                ->where('billing_period', '<', $billingPeriod->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value')
                ?? $installation->initial_reading;

            $minimumReading = $readingPurpose === 'BILLING' ? $previousReading : $installation->initial_reading;
            if (Decimal::compare($readingValue, (string) $minimumReading, 4) < 0) {
                throw ValidationException::withMessages(['currentReading' => $readingPurpose === 'BILLING'
                    ? 'Current reading cannot be lower than previous billing reading.'
                    : 'Monitoring reading cannot be lower than the meter initial reading.']);
            }

            if ($readingPurpose === 'BILLING') {
                $nextReading = $installation->readings()->where('reading_purpose', 'BILLING')
                    ->where('billing_period', '>', $billingPeriod->toDateString())
                    ->orderBy('billing_period')->orderBy('id')->value('reading_value');
                if ($nextReading !== null) {
                    throw ValidationException::withMessages(['billingPeriod' => 'A later month has already been billed. Backdated billing readings would change its consumption; use Reading Corrections instead.']);
                }
            }

            $sameDayReadingId = $installation->readings()->whereDate('reading_date', $readingDate->toDateString())->max('id');
            if ($sameDayReadingId !== null && (int) $sameDayReadingId !== $confirmedSameDayReadingId) {
                throw ValidationException::withMessages(['sameDayConfirmation' => 'A reading already exists for this meter on the selected date. Review it and confirm before saving another reading.']);
            }

            $reading = new MeterReading([
                'meter_installation_id' => $installation->id,
                'billing_period' => $billingPeriod->toDateString(),
                'reading_date' => $readingDate->toDateString(),
                'reading_value' => $readingValue,
                'reading_purpose' => $readingPurpose,
                'recorded_by' => $recordedBy->id,
                'notes' => $notes,
            ]);
            $reading->forceFill(['operational_context' => $operationalContext])->save();

            return $readingPurpose === 'MONITORING' ? null : $this->billingService->createBill($reading, $previousReading);
        });
    }
}
