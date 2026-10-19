<?php

namespace App\Services;

use App\Exceptions\MeterReplacementException;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class MeterService
{
    private function reading(string $value, string $field): string
    {
        $normalized = Decimal::normalize($value, 4);
        if (Decimal::compare($value, '0', strlen($value)) < 0 || Decimal::compare($normalized, '99999999.9999', 4) > 0) {
            throw new MeterReplacementException('Enter a valid non-negative meter reading below 100,000,000.', $field, 'Enter a reading between 0 and 99,999,999.9999.');
        }

        return $normalized;
    }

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
            $storedInstallation = MeterInstallation::query()->whereKey($oldInstallation->id)->firstOrFail();
            if ($storedInstallation->connection_id !== $connection->id) {
                throw new MeterReplacementException('The meter installation does not belong to this connection.', 'replacement', 'The meter details have changed. Refresh this page and try again.');
            }
            $storedConnection = Connection::query()->whereKey($storedInstallation->connection_id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            CustomerMigrationHold::assertClear($customer);
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $oldInstallation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            if ($connection->customer_id !== $customer->id) {
                throw new MeterReplacementException('Connection ownership changed while replacing the meter. Please retry.', 'replacement', 'The connection details have changed. Refresh this page and try again.');
            }
            $finalReading = $this->reading($finalReading, 'oldMeterFinalReading');
            $newInitialReading = $this->reading($newInitialReading, 'newMeterInitialReading');

            /*
             * Make sure this installation actually belongs
             * to the connection we're modifying.
             */
            if (
                $oldInstallation->connection_id
                !== $connection->id
            ) {
                throw new MeterReplacementException(
                    'The meter installation does not belong to this connection.',
                    'replacement', 'The meter details have changed. Refresh this page and try again.'
                );
            }

            /*
             * A meter that has already been removed
             * cannot be replaced again.
             */
            if ($oldInstallation->removed_at !== null) {
                throw new MeterReplacementException(
                    'This meter installation is no longer active.',
                    'replacement', 'This meter has already been replaced. Refresh the page to see the current meter.'
                );
            }

            /*
             * The final reading cannot be below the
             * installation's starting reading.
             */
            if (
                Decimal::compare($finalReading, (string) $oldInstallation->initial_reading, 4) < 0
            ) {
                throw new MeterReplacementException(
                    'The final reading cannot be lower than the meter initial reading.',
                    'oldMeterFinalReading', 'The final reading must be at least '.$oldInstallation->initial_reading.'.'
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
                ->lockForUpdate()
                ->first();

            if (
                $latestReading
                && Decimal::compare($finalReading, (string) $latestReading->reading_value, 4) < 0
            ) {
                throw new MeterReplacementException(
                    'The final reading cannot be lower than the latest recorded meter reading.',
                    'oldMeterFinalReading', 'The final reading must be at least '.$latestReading->reading_value.' (the last recorded reading).'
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
                throw new MeterReplacementException(
                    'The replacement date cannot be before the meter installation date.',
                    'replacementDate', 'Choose '.$oldInstallation->installed_at->format('d M Y').' or a later date.'
                );
            }

            if ($latestReading && $replacementDate->toDateString() < $latestReading->reading_date->toDateString()) {
                throw new MeterReplacementException('The replacement date cannot be before the latest recorded meter reading date.', 'replacementDate', 'Choose '.$latestReading->reading_date->format('d M Y').' or later, after the last recorded reading.');
            }

            $billingReadings = $oldInstallation->readings()
                ->where('reading_purpose', 'BILLING')
                ->orderBy('billing_period')->orderBy('id')
                ->lockForUpdate()->get();
            $latestBillingReading = $billingReadings->last();

            if ($latestBillingReading && $replacementDate->toDateString() < $latestBillingReading->billing_period->toDateString()) {
                throw new MeterReplacementException('The replacement date cannot be before the latest billing period.', 'replacementDate', 'Choose a date on or after '.$latestBillingReading->billing_period->format('d M Y').', the latest billing period.');
            }
            if ($replacementDate->toDateString() > now()->toDateString()) {
                throw new MeterReplacementException('The replacement date cannot be in the future.', 'replacementDate', 'Choose today or an earlier date.');
            }

            // Reconciliation is a prerequisite, never an implicit bill or correction.
            $bills = Bill::query()->whereIn('meter_reading_id', $billingReadings->modelKeys())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('meter_reading_id');
            $previousReading = (string) $oldInstallation->initial_reading;
            foreach ($billingReadings as $billingReading) {
                $bill = $bills->get($billingReading->id);
                if (! $bill) {
                    throw new MeterReplacementException('A billing reading is missing its linked bill. Reconcile the missing bill before replacing the meter; contact billing support.', 'replacement', 'A previous reading has no bill. Ask billing support to review the account before replacing this meter.');
                }
                if ($bill->connection_id !== $connection->id
                    || $bill->billing_period->toDateString() !== $billingReading->billing_period->toDateString()
                    || Decimal::compare((string) $bill->current_reading, (string) $billingReading->reading_value, 4) !== 0
                    || Decimal::compare((string) $bill->previous_reading, $previousReading, 4) !== 0
                    || Decimal::compare((string) $bill->consumption, Decimal::subtract((string) $billingReading->reading_value, $previousReading, 4), 4) !== 0) {
                    throw new MeterReplacementException('A linked bill does not match the meter billing history. Reconcile it using Corrections or contact billing support before replacing the meter.', 'replacement', 'A previous bill needs review. Check the account with billing support before replacing this meter.');
                }
                $previousReading = (string) $billingReading->reading_value;
            }

            if (Decimal::compare($finalReading, $previousReading, 4) !== 0) {
                throw new MeterReplacementException('Final consumption is not reconciled. Record a billing reading for the old meter at the final reading before replacement. If that month already has a bill, use Corrections on the existing monthly reading instead. Monitoring readings do not settle consumption; replacement does not create a bill or carry consumption forward.', 'oldMeterFinalReading', 'Bill this final reading first, then return here to replace the meter. Payment is not required.');
            }

            /*
             * Close the old installation.
             */
            $oldInstallation->update([
                'removed_at' => $replacementDate->toDateString(),

                'final_reading' => $finalReading,

                'removal_reason' => trim($reason),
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
                'meter_number' => trim($newMeterNumber),

                'status' => 'INSTALLED',
            ]);

            /*
             * Install the replacement meter onto
             * the same water connection.
             */
            return MeterInstallation::create([
                'connection_id' => $connection->id,

                'meter_id' => $newMeter->id,

                'installed_at' => $replacementDate->toDateString(),

                'initial_reading' => $newInitialReading,

                'created_by' => $performedBy->id,
            ]);
        });
    }
}
