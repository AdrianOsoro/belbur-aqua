<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReadingService
{
    public function __construct(
        private BillingService $billingService
    ) {
    }

    public function record(
        MeterInstallation $installation,
        CarbonInterface $billingPeriod,
        CarbonInterface $readingDate,
        string $readingValue,
        User $recordedBy,
        ?string $notes = null
    ): Bill {
        return DB::transaction(function () use (
            $installation,
            $billingPeriod,
            $readingDate,
            $readingValue,
            $recordedBy,
            $notes
        ) {
            if ($installation->removed_at !== null) {
                throw new RuntimeException(
                    'Cannot record a reading for a removed meter installation.'
                );
            }

            $previousReading = $installation->readings()
                ->where('billing_period', '<', $billingPeriod->toDateString())
                ->orderByDesc('billing_period')
                ->value('reading_value');

            if ($previousReading === null) {
                $previousReading = $installation->initial_reading;
            }

            if ((float) $readingValue < (float) $previousReading) {
                throw new RuntimeException(
                    'Current reading cannot be lower than previous reading.'
                );
            }

            $reading = MeterReading::create([
                'meter_installation_id' => $installation->id,
                'billing_period' => $billingPeriod->toDateString(),
                'reading_date' => $readingDate->toDateString(),
                'reading_value' => $readingValue,
                'recorded_by' => $recordedBy->id,
                'notes' => $notes,
            ]);

            return $this->billingService->createBill(
                $reading,
                $previousReading
            );
        });
    }
}