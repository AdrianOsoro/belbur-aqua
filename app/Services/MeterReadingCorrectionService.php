<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\MeterReading;
use App\Models\MeterReadingCorrection;
use App\Models\TariffBracket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MeterReadingCorrectionService
{
    /**
     * Correct an existing meter reading and
     * recalculate its unpaid bill.
     *
     * V1 deliberately blocks corrections where
     * the bill already has payment allocations.
     */
    public function correct(
        MeterReading $reading,
        string $correctedValue,
        User $correctedBy,
        string $reason,
    ): MeterReadingCorrection {
        return DB::transaction(function () use (
            $reading,
            $correctedValue,
            $correctedBy,
            $reason,
        ) {
            /*
             * Reload and lock the reading.
             *
             * This prevents two admins from
             * correcting the same reading at
             * exactly the same time.
             */
            $reading = MeterReading::query()
                ->whereKey($reading->id)
                ->lockForUpdate()
                ->firstOrFail();


            $newValue =
                (float) $correctedValue;

            $oldValue =
                (float) $reading->reading_value;


            /*
             * Basic validation.
             */
            if ($newValue < 0) {
                throw new RuntimeException(
                    'Corrected reading cannot be negative.'
                );
            }

            if ($newValue === $oldValue) {
                throw new RuntimeException(
                    'Corrected reading must be different from the current reading.'
                );
            }

            if (blank(trim($reason))) {
                throw new RuntimeException(
                    'A correction reason is required.'
                );
            }


            /*
             * Find the previous monthly reading
             * for this meter installation.
             */
            $previousReading =
                MeterReading::query()
                    ->where(
                        'meter_installation_id',
                        $reading
                            ->meter_installation_id
                    )
                    ->where(
                        'billing_period',
                        '<',
                        $reading->billing_period
                    )
                    ->orderByDesc(
                        'billing_period'
                    )
                    ->first();


            /*
             * Find the next monthly reading.
             *
             * The corrected value cannot exceed
             * this reading, otherwise the meter
             * history becomes inconsistent.
             */
            $nextReading =
                MeterReading::query()
                    ->where(
                        'meter_installation_id',
                        $reading
                            ->meter_installation_id
                    )
                    ->where(
                        'billing_period',
                        '>',
                        $reading->billing_period
                    )
                    ->orderBy(
                        'billing_period'
                    )
                    ->first();


            /*
             * If this is the first monthly reading,
             * the installation's initial reading is
             * the previous value.
             */
            $reading->load(
                'meterInstallation'
            );

            $previousValue =
                $previousReading
                    ? (float)
                        $previousReading
                            ->reading_value
                    : (float)
                        $reading
                            ->meterInstallation
                            ->initial_reading;


            /*
             * Meter readings must remain
             * monotonically increasing.
             */
            if ($newValue < $previousValue) {
                throw new RuntimeException(
                    'Corrected reading cannot be lower than the previous reading.'
                );
            }

            if (
                $nextReading !== null
                && $newValue >
                    (float)
                    $nextReading->reading_value
            ) {
                throw new RuntimeException(
                    'Corrected reading cannot be higher than the next reading.'
                );
            }


            /*
             * Find and lock the bill generated
             * from this reading.
             */
            $bill =
                Bill::query()
                    ->where(
                        'meter_reading_id',
                        $reading->id
                    )
                    ->with(
                        'paymentAllocations'
                    )
                    ->lockForUpdate()
                    ->firstOrFail();


            /*
             * V1 SAFETY RULE
             *
             * Do not rewrite a bill that already
             * has payment allocations.
             *
             * Paid-bill corrections require a
             * separate financial reversal /
             * reallocation workflow.
             */
            if (
                $bill
                    ->paymentAllocations
                    ->isNotEmpty()
            ) {
                throw new RuntimeException(
                    'This reading cannot be corrected because its bill already has payment allocations.'
                );
            }


            /*
             * Recalculate consumption.
             */
            $consumption =
                $newValue
                - $previousValue;


            /*
             * Find the tariff bracket from the
             * SAME tariff schedule originally
             * used for this bill.
             *
             * Belbur uses full-consumption
             * bracket pricing.
             */
            $bracket =
                TariffBracket::query()
                    ->where(
                        'tariff_schedule_id',
                        $bill
                            ->tariff_schedule_id
                    )
                    ->where(
                        'min_consumption',
                        '<=',
                        $consumption
                    )
                    ->where(
                        function ($query) use (
                            $consumption
                        ) {
                            $query
                                ->whereNull(
                                    'max_consumption'
                                )
                                ->orWhere(
                                    'max_consumption',
                                    '>=',
                                    $consumption
                                );
                        }
                    )
                    ->orderBy(
                        'min_consumption'
                    )
                    ->first();


            if ($bracket === null) {
                throw new RuntimeException(
                    'No tariff bracket exists for the corrected consumption.'
                );
            }


            /*
             * Belbur full-consumption tariff:
             *
             * consumption × selected bracket rate.
             */
            $rate =
                (float)
                $bracket->rate_per_m3;

            $consumptionCharge =
                round(
                    $consumption
                        * $rate,
                    2
                );


            /*
             * Preserve the standing fee that was
             * already attached to this bill.
             */
            $standingFee =
                (float)
                $bill->standing_fee;

            $totalCharges =
                round(
                    $consumptionCharge
                        + $standingFee,
                    2
                );


            /*
             * Record the correction history BEFORE
             * replacing the effective reading.
             *
             * Example:
             *
             * 180 -> 108
             *
             * remains permanently recorded here.
             */
            $correction =
                MeterReadingCorrection::create([
                    'meter_reading_id' =>
                        $reading->id,

                    'previous_value' =>
                        $oldValue,

                    'corrected_value' =>
                        $newValue,

                    'reason' =>
                        trim($reason),

                    'corrected_by' =>
                        $correctedBy->id,
                ]);


            /*
             * Update the current effective reading.
             */
            $reading->update([
                'reading_value' =>
                    $newValue,
            ]);


            /*
             * Recalculate the existing bill.
             *
             * We deliberately preserve:
             *
             * - bill ID
             * - bill number
             * - billing period
             * - tariff schedule
             * - standing fee
             * - due date
             *
             * This is a correction to the existing
             * bill, not creation of a second bill.
             */
            $bill->update([
                'previous_reading' =>
                    $previousValue,

                'current_reading' =>
                    $newValue,

                'consumption' =>
                    $consumption,

                'rate_per_m3' =>
                    $rate,

                'consumption_charge' =>
                    $consumptionCharge,

                'total_charges' =>
                    $totalCharges,

                'status' =>
                    'UNPAID',
            ]);


            return $correction;
        });
    }
}