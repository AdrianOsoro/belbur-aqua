<?php

namespace App\Services;

use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use Carbon\CarbonInterface;
use RuntimeException;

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
}