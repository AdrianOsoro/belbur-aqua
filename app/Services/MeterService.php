<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MeterService
{
    public function replaceMeter(
        Connection $connection,
        MeterInstallation $oldInstallation,
        string $finalReading,
        string $newMeterNumber,
        string $newInitialReading,
        CarbonInterface $replacementDate,
        User $performedBy,
        string $reason,
    ): MeterInstallation {
        return DB::transaction(function () use (
            $connection,
            $oldInstallation,
            $finalReading,
            $newMeterNumber,
            $newInitialReading,
            $replacementDate,
            $performedBy,
            $reason
        ) {
            /*
             * Make sure this installation actually belongs
             * to the connection we're modifying.
             */
            if (
                $oldInstallation->connection_id
                !== $connection->id
            ) {
                throw new RuntimeException(
                    'The meter installation does not belong to this connection.'
                );
            }

            /*
             * A meter that has already been removed
             * cannot be replaced again.
             */
            if ($oldInstallation->removed_at !== null) {
                throw new RuntimeException(
                    'This meter installation is no longer active.'
                );
            }

            /*
             * The final reading cannot be below the
             * installation's starting reading.
             */
            if (
                (float) $finalReading
                < (float) $oldInstallation->initial_reading
            ) {
                throw new RuntimeException(
                    'The final reading cannot be lower than the meter initial reading.'
                );
            }

            /*
            * The final reading must also be at least as high
            * as the latest recorded reading for this meter.
            */
            $latestReading = $oldInstallation
                ->readings()
                ->orderByDesc('reading_date')
                ->orderByDesc('id')
                ->first();

            if (
                $latestReading
                && (float) $finalReading
                    < (float) $latestReading->reading_value
            ) {
                throw new RuntimeException(
                    'The final reading cannot be lower than the latest recorded meter reading.'
                );
            }

            /* 
            * Meter replacement date should not be before meter
            * installation date
            */
            if (
                $replacementDate->toDateString()
                < $oldInstallation->installed_at->toDateString()
            ) {
                throw new RuntimeException(
                    'The replacement date cannot be before the meter installation date.'
                );
            }

            /*
             * Later we'll also compare this against the
             * latest monthly meter reading.
             */


            /*
             * Close the old installation.
             */
            $oldInstallation->update([
                'removed_at' =>
                    $replacementDate->toDateString(),

                'final_reading' =>
                    $finalReading,

                'removal_reason' =>
                    trim($reason),
            ]);


            /*
             * Retire the old physical meter.
             */
            $oldInstallation
                ->meter()
                ->update([
                    'status' => 'RETIRED',
                ]);


            /*
             * Create the new physical meter.
             */
            $newMeter = Meter::create([
                'meter_number' =>
                    trim($newMeterNumber),

                'status' =>
                    'INSTALLED',
            ]);


            /*
             * Install the replacement meter onto
             * the same water connection.
             */
            return MeterInstallation::create([
                'connection_id' =>
                    $connection->id,

                'meter_id' =>
                    $newMeter->id,

                'installed_at' =>
                    $replacementDate->toDateString(),

                'initial_reading' =>
                    $newInitialReading,

                'created_by' =>
                    $performedBy->id,
            ]);
        });
    }
}