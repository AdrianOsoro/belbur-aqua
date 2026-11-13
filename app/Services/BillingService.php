<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use App\Sms\CustomerNotifications;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class BillingService
{
    public function __construct(
        private PaymentService $paymentService,
        private BillingPeriodService $periods,
    ) {}

    public function findTariff(
        CarbonInterface $billingPeriod,
        string $category = 'DOMESTIC',
    ): TariffSchedule {
        $query = TariffSchedule::query()
            ->where('category', $category)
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
            throw ValidationException::withMessages(['billingPeriod' => $category === 'DOMESTIC'
                ? 'No tariff schedule exists for this billing period.'
                : 'No '.strtolower(TariffSchedule::CATEGORIES[$category] ?? $category).' tariff exists for this billing period. Add one in Billing → Tariffs.']);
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
            throw ValidationException::withMessages(['currentReading' => 'No tariff bracket exists for this consumption.']);
        }

        return $bracket;
    }

    /** @return array{tariff_schedule_id: int, previous_reading: numeric-string, current_reading: numeric-string, consumption: numeric-string, rate_per_m3: numeric-string, consumption_charge: numeric-string, standing_fee: numeric-string, total_charges: numeric-string, due_date: string} */
    public function calculate(
        CarbonInterface $billingPeriod,
        string $previousReading,
        string $currentReading,
        string $category = 'DOMESTIC',
    ): array {
        $tariff = $this->findTariff($billingPeriod, $category);

        // Due the tariff's days after the bill is issued (decided 2026-11-13). Counting from the 1st of the
        // billing month made a bill issued on the 26th already overdue the day it was made.
        return $this->calculateForTariff($tariff, $previousReading, $currentReading) + [
            'due_date' => BusinessDate::today()->addDays($tariff->due_days)->toDateString(),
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
            throw ValidationException::withMessages(['currentReading' => 'Current reading cannot be lower than previous reading.']);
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
        try {
            return Decimal::nonNegative($value, $scale);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['currentReading' => 'The reading or charge is outside the database decimal range.']);
        }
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
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            $reading = MeterReading::query()->whereKey($storedReading->id)->lockForUpdate()->firstOrFail();

            if ($connection->customer_id !== $customer->id
                || $installation->connection_id !== $connection->id
                || $reading->meter_installation_id !== $installation->id) {
                throw ValidationException::withMessages(['currentReading' => 'Meter reading ownership changed while creating the bill. Please retry.']);
            }
            if (($reading->reading_purpose ?? 'BILLING') !== 'BILLING') {
                throw ValidationException::withMessages(['currentReading' => 'Monitoring readings cannot generate bills.']);
            }

            if ($installation->readings()->where('reading_purpose', 'BILLING')
                ->where('billing_period', '>', $reading->billing_period->toDateString())->exists()) {
                throw ValidationException::withMessages(['currentReading' => 'A later billing reading exists. Use Reading Corrections instead of backdated billing.']);
            }
            $baseline = $installation->readings()->where('reading_purpose', 'BILLING')
                ->where('billing_period', '<', $reading->billing_period->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->lockForUpdate()->first();
            $persistedPrevious = (string) ($baseline->reading_value ?? $installation->initial_reading);
            if (Decimal::compare($this->nonNegativeDecimal($previousReading, 4), $persistedPrevious, 4) !== 0) {
                throw ValidationException::withMessages(['currentReading' => 'Previous reading does not match the persisted billing baseline. Please retry.']);
            }

            $this->periods->assertOpen($reading->billing_period);

            $result = $this->calculate(
                $reading->billing_period,
                $persistedPrevious,
                $reading->reading_value,
                (string) ($connection->tariff_category ?? 'DOMESTIC'),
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
            $bill->refresh();
            // Sent after commit, and never blocks the bill.
            app(CustomerNotifications::class)->billIssued($bill);

            return $bill;
        });
    }
}
