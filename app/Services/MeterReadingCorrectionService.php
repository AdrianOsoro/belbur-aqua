<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\MeterReading;
use App\Models\MeterReadingCorrection;
use App\Models\PaymentAllocationAdjustment;
use App\Models\TariffBracket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MeterReadingCorrectionService
{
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


            $purpose = $reading->reading_purpose ?? 'BILLING';

            if ($purpose === 'MONITORING') {
                if ($reading->bill()->exists()) {
                    throw new RuntimeException(
                        'A monitoring reading must not have a bill. Resolve the linked bill before correcting it.'
                    );
                }

                $correction = MeterReadingCorrection::create([
                    'meter_reading_id' => $reading->id,
                    'previous_value' => $oldValue,
                    'corrected_value' => $newValue,
                    'reason' => trim($reason),
                    'corrected_by' => $correctedBy->id,
                ]);

                $reading->update(['reading_value' => $newValue]);

                return $correction;
            }

            if ($purpose !== 'BILLING') {
                throw new RuntimeException('Unsupported reading purpose.');
            }

            $previousReading = $this->adjacentBillingReading($reading, previous: true);
            $nextReading = $this->adjacentBillingReading($reading, previous: false);


            /*
             * For the first monthly reading,
             * use the installation initial reading.
             */
            $reading->load('meterInstallation');

            $previousValue = $previousReading
                ? (float) $previousReading->reading_value
                : (float) $reading
                    ->meterInstallation
                    ->initial_reading;


            /*
             * Preserve a valid meter sequence.
             */
            if ($newValue < $previousValue) {
                throw new RuntimeException(
                    'Corrected reading cannot be lower than the previous reading.'
                );
            }

            if (
                $nextReading !== null
                && $newValue >
                    (float) $nextReading->reading_value
            ) {
                throw new RuntimeException(
                    'Corrected reading cannot be higher than the next reading.'
                );
            }


            /*
             * Find and lock the generated bill.
             *
             * Payment allocations are deliberately
             * loaded because paid bills are now
             * supported.
             */
            $bill = Bill::query()
                ->where(
                    'meter_reading_id',
                    $reading->id
                )
                ->with([
                    'paymentAllocations.payment',
                ])
                ->lockForUpdate()
                ->first();

            if ($bill === null) {
                throw new RuntimeException(
                    'This billing reading has no bill to recalculate.'
                );
            }


            /*
             * Recalculate consumption.
             */
            $consumption =
                $newValue - $previousValue;


            /*
             * Find the correct full-consumption
             * tariff bracket using the SAME tariff
             * schedule originally used by the bill.
             */
            $bracket = TariffBracket::query()
                ->where(
                    'tariff_schedule_id',
                    $bill->tariff_schedule_id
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
                ->orderBy('min_consumption')
                ->first();


            if ($bracket === null) {
                throw new RuntimeException(
                    'No tariff bracket exists for the corrected consumption.'
                );
            }


            $rate =
                (float) $bracket->rate_per_m3;

            $consumptionCharge = round(
                $consumption * $rate,
                2
            );

            $standingFee =
                (float) $bill->standing_fee;

            $totalCharges = round(
                $consumptionCharge
                    + $standingFee,
                2
            );


            /*
             * Record the meter-reading correction
             * history BEFORE changing the effective
             * reading.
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
             * Update the effective meter reading.
             */
            $reading->update([
                'reading_value' =>
                    $newValue,
            ]);


            /*
             * Recalculate the existing bill.
             *
             * The bill ID and bill number remain
             * unchanged.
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
            ]);


            /*
             * ------------------------------------------------
             * PAYMENT ALLOCATION RECONCILIATION
             * ------------------------------------------------
             *
             * Payments themselves are NEVER reduced.
             *
             * If the corrected bill becomes smaller
             * than the amount allocated to it, release
             * the excess allocation.
             *
             * That released money automatically becomes
             * unallocated customer credit.
             */


            /*
             * Reload and lock allocations.
             *
             * Newest allocations are released first.
             */
            $allocations = $bill
                ->paymentAllocations()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();


            $totalAllocated = round(
                (float) $allocations->sum('amount'),
                2
            );


            /*
             * Example:
             *
             * corrected bill = 1440
             * allocated      = 5375
             *
             * excess         = 3935
             *
             * We release 3935 from allocations.
             */
            $excessAllocation = round(
                max(
                    0,
                    $totalAllocated
                        - $totalCharges
                ),
                2
            );


            if ($excessAllocation > 0) {
                $remainingToRelease =
                    $excessAllocation;


                foreach ($allocations as $allocation) {
                    if ($remainingToRelease <= 0) {
                        break;
                    }


                    $oldAllocationAmount =
                        (float) $allocation->amount;


                    /*
                     * Release either the entire
                     * allocation or only the amount
                     * still required.
                     */
                    $releaseAmount = min(
                        $oldAllocationAmount,
                        $remainingToRelease
                    );


                    $newAllocationAmount = round(
                        $oldAllocationAmount
                            - $releaseAmount,
                        2
                    );


                    /*
                     * Preserve allocation-change
                     * history before changing it.
                     */
                    PaymentAllocationAdjustment::create([
                        'payment_allocation_id' =>
                            $allocation->id,

                        'previous_amount' =>
                            $oldAllocationAmount,

                        'new_amount' =>
                            $newAllocationAmount,

                        'reason' =>
                            sprintf(
                                'Payment allocation reduced because meter reading was corrected from %.4f to %.4f. %s',
                                $oldValue,
                                $newValue,
                                trim($reason)
                            ),

                        'adjusted_by' =>
                            $correctedBy->id,
                    ]);


                    /*
                     * Keep the allocation row even if
                     * its amount becomes zero.
                     *
                     * This preserves its identity and
                     * allows its adjustment history to
                     * remain attached to it.
                     */
                    $allocation->update([
                        'amount' =>
                            $newAllocationAmount,
                    ]);


                    $remainingToRelease = round(
                        $remainingToRelease
                            - $releaseAmount,
                        2
                    );
                }


                /*
                 * Defensive safeguard.
                 *
                 * We should always be able to release
                 * the calculated excess from the
                 * existing allocations.
                 */
                if ($remainingToRelease > 0) {
                    throw new RuntimeException(
                        'Unable to reconcile payment allocations with the corrected bill.'
                    );
                }
            }


            /*
             * ------------------------------------------------
             * BILL STATUS
             * ------------------------------------------------
             *
             * Recalculate status AFTER allocation
             * reconciliation.
             */
            $finalAllocated = round(
                (float) $bill
                    ->paymentAllocations()
                    ->sum('amount'),
                2
            );


            if ($finalAllocated <= 0) {
                $status = 'UNPAID';
            } elseif (
                $finalAllocated >= $totalCharges
            ) {
                $status = 'PAID';
            } else {
                $status = 'PARTIALLY_PAID';
            }


            $bill->update([
                'status' => $status,
            ]);


            return $correction;
        });
    }

    private function adjacentBillingReading(
        MeterReading $reading,
        bool $previous,
    ): ?MeterReading {
        $operator = $previous ? '<' : '>';
        $direction = $previous ? 'desc' : 'asc';
        return MeterReading::query()
            ->where('meter_installation_id', $reading->meter_installation_id)
            ->where('reading_purpose', 'BILLING')
            ->where('billing_period', $operator, $reading->billing_period->toDateString())
            ->orderBy('billing_period', $direction)
            ->first();
    }
}