<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    ): ?Bill {
        $billingPeriod = ($readingPurpose === 'MONITORING' ? $readingDate : $billingPeriod)->copy()->startOfMonth();

        return DB::transaction(function () use ($installation, $billingPeriod, $readingDate, $readingValue, $recordedBy, $notes, $readingPurpose, $confirmedSameDayReadingId) {
            // Serialize submissions across installations belonging to the same billing account.
            Connection::query()->whereKey($installation->connection_id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($installation->id)->lockForUpdate()->firstOrFail();

            if (! in_array($readingPurpose, ['BILLING', 'MONITORING'], true)) {
                throw ValidationException::withMessages(['readingPurpose' => 'Choose a valid reading purpose.']);
            }
            if ($installation->removed_at !== null) {
                throw ValidationException::withMessages(['currentReading' => 'Cannot record a reading for a removed meter installation.']);
            }
            if (! is_numeric($readingValue) || ! is_finite((float) $readingValue) || (float) $readingValue < 0 || (float) $readingValue > 99999999.9999) {
                throw ValidationException::withMessages(['currentReading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
            }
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
            if ((float) $readingValue < (float) $minimumReading) {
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

            $reading = MeterReading::create([
                'meter_installation_id' => $installation->id,
                'billing_period' => $billingPeriod->toDateString(),
                'reading_date' => $readingDate->toDateString(),
                'reading_value' => $readingValue,
                'reading_purpose' => $readingPurpose,
                'recorded_by' => $recordedBy->id,
                'notes' => $notes,
            ]);

            return $readingPurpose === 'MONITORING' ? null : $this->billingService->createBill($reading, $previousReading);
        });
    }
}
