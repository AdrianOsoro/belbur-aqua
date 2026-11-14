<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class MeterService
{
    private function reading(string $value, string $field): string
    {
        try {
            return Decimal::nonNegative($value, 4);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter a reading between 0 and 99,999,999.9999.']);
        }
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
                throw ValidationException::withMessages(['replacement' => 'The meter details have changed. Refresh this page and try again.']);
            }
            $storedConnection = Connection::query()->whereKey($storedInstallation->connection_id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $oldInstallation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            $performedBy = Staff::admin($performedBy);
            if ($connection->customer_id !== $customer->id) {
                throw ValidationException::withMessages(['replacement' => 'The connection details have changed. Refresh this page and try again.']);
            }
            $finalReading = $this->reading($finalReading, 'oldMeterFinalReading');
            $newInitialReading = $this->reading($newInitialReading, 'newMeterInitialReading');

            /*
             * A meter that has already been removed
             * cannot be replaced again.
             */
            if ($oldInstallation->removed_at !== null) {
                throw ValidationException::withMessages(['replacement' => 'This meter has already been replaced. Refresh the page to see the current meter.']);
            }

            /*
             * The final reading cannot be below the
             * installation's starting reading.
             */
            if (
                Decimal::compare($finalReading, (string) $oldInstallation->initial_reading, 4) < 0
            ) {
                throw ValidationException::withMessages(['oldMeterFinalReading' => 'The final reading must be at least '.$oldInstallation->initial_reading.'.']);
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
                throw ValidationException::withMessages(['oldMeterFinalReading' => 'The final reading must be at least '.$latestReading->reading_value.' (the last recorded reading).']);
            }

            /*
            * Meter replacement date should not be before meter
            * installation date
            */
            if (
                $replacementDate->toDateString()
                < $oldInstallation->installed_at->toDateString()
            ) {
                throw ValidationException::withMessages(['replacementDate' => 'Choose '.$oldInstallation->installed_at->format('d M Y').' or a later date.']);
            }

            if ($latestReading && $replacementDate->toDateString() < $latestReading->reading_date->toDateString()) {
                throw ValidationException::withMessages(['replacementDate' => 'Choose '.$latestReading->reading_date->format('d M Y').' or later, after the last recorded reading.']);
            }

            $billingReadings = $oldInstallation->readings()
                ->where('reading_purpose', 'BILLING')
                ->orderBy('billing_period')->orderBy('id')
                ->lockForUpdate()->get();
            $latestBillingReading = $billingReadings->last();

            if ($latestBillingReading && $replacementDate->toDateString() < $latestBillingReading->billing_period->toDateString()) {
                throw ValidationException::withMessages(['replacementDate' => 'Choose a date on or after '.$latestBillingReading->billing_period->format('d M Y').', the latest billing period.']);
            }
            if (BusinessDate::isFuture($replacementDate)) {
                throw ValidationException::withMessages(['replacementDate' => 'Choose today or an earlier date.']);
            }
            if (BusinessDate::isLongAgo($replacementDate)) {
                throw ValidationException::withMessages(['replacementDate' => 'The replacement date '.BusinessDate::LONG_AGO_MESSAGE]);
            }

            // Reconciliation is a prerequisite, never an implicit bill or correction.
            $bills = Bill::query()->whereIn('meter_reading_id', $billingReadings->modelKeys())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('meter_reading_id');
            $previousReading = (string) $oldInstallation->initial_reading;
            foreach ($billingReadings as $billingReading) {
                $bill = $bills->get($billingReading->id);
                if (! $bill) {
                    throw ValidationException::withMessages(['replacement' => 'A previous reading has no bill. Ask billing support to review the account before replacing this meter.']);
                }
                if ($bill->connection_id !== $connection->id
                    || $bill->billing_period->toDateString() !== $billingReading->billing_period->toDateString()
                    || Decimal::compare((string) $bill->current_reading, (string) $billingReading->reading_value, 4) !== 0
                    || Decimal::compare((string) $bill->previous_reading, $previousReading, 4) !== 0
                    || Decimal::compare((string) $bill->consumption, Decimal::subtract((string) $billingReading->reading_value, $previousReading, 4), 4) !== 0) {
                    throw ValidationException::withMessages(['replacement' => 'A previous bill needs review. Check the account with billing support before replacing this meter.']);
                }
                $previousReading = (string) $billingReading->reading_value;
            }

            if (Decimal::compare($finalReading, $previousReading, 4) !== 0) {
                // A connection whose billing has not started yet (a new owner's, before their first month) cannot
                // bill it: say when it can, rather than "bill it first", which is refused.
                $starts = $connection->connected_at !== null ? CarbonImmutable::parse((string) $connection->connected_at)->startOfMonth() : null;
                if ($starts !== null && $starts->greaterThan(BusinessDate::today()->startOfMonth()->subMonth()) && $starts->greaterThan(ReadingRound::monthFor(BusinessDate::today()))) {
                    throw ValidationException::withMessages(['oldMeterFinalReading' => 'Billing for this connection starts in '.$starts->format('F Y').', so this reading cannot be billed yet. '
                        .'Bill this reading for '.$starts->format('F Y').' first (choose that month on the reading form, from 1 '.$starts->format('F').'), then replace the meter; if it must come off now, note the reading and add the water to the first bill by hand.']);
                }
                throw ValidationException::withMessages(['oldMeterFinalReading' => 'Bill this final reading first, then return here to replace the meter. Payment is not required. '
                    .'If this month is already billed, correct its reading to this final reading under Reading corrections instead.']);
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
            $newMeter = Meter::takeForInstall($newMeterNumber, 'newMeterNumber', $replacementDate);

            /*
             * Install the replacement meter onto
             * the same water connection.
             */
            $installation = MeterInstallation::create([
                'connection_id' => $connection->id,

                'meter_id' => $newMeter->id,

                'installed_at' => $replacementDate->toDateString(),

                'initial_reading' => $newInitialReading,

                'created_by' => $performedBy->id,
            ]);
            // A meter-fault job for this connection is done once the meter is replaced.
            app(WorkOrderService::class)->closeFor($connection->id, 'METER_FAULT', 'Meter replaced with '.$newMeter->meter_number.'.', $performedBy);

            return $installation;
        });
    }
}
