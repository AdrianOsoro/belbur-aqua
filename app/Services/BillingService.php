<?php

namespace App\Services;

use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use Carbon\CarbonInterface;
use RuntimeException;
use App\Models\Bill;
use App\Models\MeterReading;
use Illuminate\Support\Facades\DB;

class BillingService
{
    public function findTariff(
        CarbonInterface $billingPeriod
    ): TariffSchedule {
        $tariff = TariffSchedule::query()
            ->whereDate('effective_from', '<=', $billingPeriod)
            ->where(function ($query) use ($billingPeriod) {
                $query
                    ->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $billingPeriod);
            })
            ->orderByDesc('effective_from')
            ->first();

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

    public function calculate(
        CarbonInterface $billingPeriod,
        string $previousReading,
        string $currentReading
    ): array {
        if ((float) $currentReading < (float) $previousReading) {
            throw new RuntimeException(
                'Current reading cannot be lower than previous reading.'
            );
        }
    
        $consumption = round(
            (float) $currentReading - (float) $previousReading,
            4
        );
    
        $tariff = $this->findTariff($billingPeriod);
    
        $bracket = $this->findBracket(
            $tariff,
            number_format($consumption, 4, '.', '')
        );
    
        $rate = (float) $bracket->rate_per_m3;
        $standingFee = (float) $tariff->standing_fee;
    
        $consumptionCharge = round($consumption * $rate, 2);
        $totalCharges = round($consumptionCharge + $standingFee, 2);
    
        $dueDate = $billingPeriod
            ->copy()
            ->addDays($tariff->due_days);
    
        return [
            'tariff_schedule_id' => $tariff->id,
            'previous_reading' => number_format((float) $previousReading, 4, '.', ''),
            'current_reading' => number_format((float) $currentReading, 4, '.', ''),
            'consumption' => number_format($consumption, 4, '.', ''),
            'rate_per_m3' => number_format($rate, 2, '.', ''),
            'consumption_charge' => number_format($consumptionCharge, 2, '.', ''),
            'standing_fee' => number_format($standingFee, 2, '.', ''),
            'total_charges' => number_format($totalCharges, 2, '.', ''),
            'due_date' => $dueDate->toDateString(),
        ];
    }

    public function createBill(
        MeterReading $reading,
        string $previousReading
    ): Bill {
        if (($reading->reading_purpose ?? 'BILLING') !== 'BILLING') {
            throw new RuntimeException('Monitoring readings cannot generate bills.');
        }

        return DB::transaction(function () use ($reading, $previousReading) {
    
            $reading->load('meterInstallation.connection');
    
            $connection = $reading->meterInstallation->connection;
    
            $result = $this->calculate(
                $reading->billing_period,
                $previousReading,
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
                'status' => 'UNPAID',
            ]);
    
            return $bill;
        });
    }
}