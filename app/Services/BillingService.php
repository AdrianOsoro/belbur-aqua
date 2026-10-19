<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BillingService
{
    public function __construct(private PaymentService $paymentService) {}

    public function findTariff(
        CarbonInterface $billingPeriod
    ): TariffSchedule {
        $query = TariffSchedule::query()
            ->whereDate('effective_from', '<=', $billingPeriod)
            ->where(function ($query) use ($billingPeriod) {
                $query
                    ->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $billingPeriod);
            })
            ->orderByDesc('effective_from');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $tariff = $query->first();
        // READ COMMITTED may recheck a closed predecessor after a lock wait;
        // a fresh statement sees its newly committed successor.
        if (! $tariff && DB::transactionLevel() > 0) {
            $tariff = $query->first();
        }

        if (! $tariff) {
            throw new RuntimeException(
                'No tariff schedule exists for this billing period.'
            );
        }

        return $tariff;
    }

    public function findBracket(
        TariffSchedule $tariff,
        string $consumption
    ): TariffBracket {
        $bracket = $tariff->brackets()
            ->where('min_consumption', '<=', $consumption)
            ->where(function ($query) use ($consumption) {
                $query
                    ->whereNull('max_consumption')
                    ->orWhere('max_consumption', '>=', $consumption);
            })
            ->orderBy('min_consumption')
            ->first();

        if (! $bracket) {
            throw new RuntimeException(
                'No tariff bracket exists for this consumption.'
            );
        }

        return $bracket;
    }

    /** @return array{tariff_schedule_id: int, previous_reading: numeric-string, current_reading: numeric-string, consumption: numeric-string, rate_per_m3: numeric-string, consumption_charge: numeric-string, standing_fee: numeric-string, total_charges: numeric-string, due_date: string} */
    public function calculate(
        CarbonInterface $billingPeriod,
        string $previousReading,
        string $currentReading
    ): array {
        $tariff = $this->findTariff($billingPeriod);

        return $this->calculateForTariff($tariff, $previousReading, $currentReading) + [
            'due_date' => $billingPeriod->copy()->addDays($tariff->due_days)->toDateString(),
        ];
    }

    /** @return array{tariff_schedule_id: int, previous_reading: numeric-string, current_reading: numeric-string, consumption: numeric-string, rate_per_m3: numeric-string, consumption_charge: numeric-string, standing_fee: numeric-string, total_charges: numeric-string} */
    public function calculateForTariff(
        TariffSchedule $tariff,
        string $previous,
        string $current,
        ?string $standingFee = null,
    ): array {
        $previousReading = $this->nonNegativeDecimal($previous, 4);
        $currentReading = $this->nonNegativeDecimal($current, 4);

        if (Decimal::compare($currentReading, $previousReading, 4) < 0) {
            throw new RuntimeException(
                'Current reading cannot be lower than previous reading.'
            );
        }

        $consumption = Decimal::subtract($currentReading, $previousReading, 4);
        $bracket = $this->findBracket($tariff, $consumption);
        $rate = $this->nonNegativeDecimal((string) $bracket->rate_per_m3, 2);
        $standingFee = $this->nonNegativeDecimal($standingFee ?? (string) $tariff->standing_fee, 2);
        $consumptionCharge = $this->nonNegativeDecimal(Decimal::multiply($consumption, $rate), 2);
        $totalCharges = $this->nonNegativeDecimal(Decimal::add($consumptionCharge, $standingFee), 2);

        return [
            'tariff_schedule_id' => $tariff->id,
            'previous_reading' => $previousReading,
            'current_reading' => $currentReading,
            'consumption' => $consumption,
            'rate_per_m3' => $rate,
            'consumption_charge' => $consumptionCharge,
            'standing_fee' => $standingFee,
            'total_charges' => $totalCharges,
        ];
    }

    /** @return numeric-string */
    private function nonNegativeDecimal(string $value, int $scale): string
    {
        $normalized = Decimal::normalize($value, $scale);
        $maximum = $scale === 4 ? '99999999.9999' : '9999999999.99';
        if (Decimal::compare($value, '0', strlen($value)) < 0 || Decimal::compare($normalized, $maximum, $scale) > 0) {
            throw new RuntimeException('The reading or charge is outside the database decimal range.');
        }

        return $normalized;
    }

    public function createBill(
        MeterReading $reading,
        string $previousReading
    ): Bill {
        return DB::transaction(function () use ($reading, $previousReading) {
            $storedReading = MeterReading::query()->whereKey($reading->id)->firstOrFail();
            $storedInstallation = MeterInstallation::query()->whereKey($storedReading->meter_installation_id)->firstOrFail();
            $storedConnection = Connection::query()->whereKey($storedInstallation->connection_id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            CustomerMigrationHold::assertClear($customer);
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            $reading = MeterReading::query()->whereKey($storedReading->id)->lockForUpdate()->firstOrFail();

            if ($connection->customer_id !== $customer->id
                || $installation->connection_id !== $connection->id
                || $reading->meter_installation_id !== $installation->id) {
                throw new RuntimeException('Meter reading ownership changed while creating the bill. Please retry.');
            }
            if (($reading->reading_purpose ?? 'BILLING') !== 'BILLING') {
                throw new RuntimeException('Monitoring readings cannot generate bills.');
            }

            if ($installation->readings()->where('reading_purpose', 'BILLING')
                ->where('billing_period', '>', $reading->billing_period->toDateString())->exists()) {
                throw new RuntimeException('A later billing reading exists. Use Reading Corrections instead of backdated billing.');
            }
            $baseline = $installation->readings()->where('reading_purpose', 'BILLING')
                ->where('billing_period', '<', $reading->billing_period->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->lockForUpdate()->first();
            $persistedPrevious = (string) ($baseline->reading_value ?? $installation->initial_reading);
            if (Decimal::compare($this->nonNegativeDecimal($previousReading, 4), $persistedPrevious, 4) !== 0) {
                throw new RuntimeException('Previous reading does not match the persisted billing baseline. Please retry.');
            }

            $result = $this->calculate(
                $reading->billing_period,
                $persistedPrevious,
                $reading->reading_value
            );

            $bill = Bill::create([
                'bill_number' => 'BILL-'.$reading->billing_period->format('Ym').'-'.$connection->id,

                'connection_id' => $connection->id,
                'meter_reading_id' => $reading->id,
                'tariff_schedule_id' => $result['tariff_schedule_id'],

                'billing_period' => $reading->billing_period,

                'previous_reading' => $result['previous_reading'],
                'current_reading' => $result['current_reading'],
                'consumption' => $result['consumption'],

                'rate_per_m3' => $result['rate_per_m3'],
                'consumption_charge' => $result['consumption_charge'],
                'standing_fee' => $result['standing_fee'],
                'total_charges' => $result['total_charges'],

                'due_date' => $result['due_date'],
                'status' => Decimal::compare($result['total_charges'], '0.00') === 0 ? 'PAID' : 'UNPAID',
            ]);

            $this->paymentService->applyAvailableCredit($bill);

            return $bill->refresh();
        });
    }
}
