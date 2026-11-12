<?php

namespace App\Queries;

use App\Models\TariffSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer categories in use with no tariff for a month. Every reading or estimate for such a
 * connection is refused ("No commercial tariff exists…"), and staff would otherwise only find out one
 * connection at a time; this lists the gaps up front on Tariffs and the Billing run.
 */
final class TariffCoverage
{
    /** @return Collection<int, array{category: string, label: string, connections: int}> */
    public function gaps(CarbonInterface $month): Collection
    {
        $date = $month->copy()->startOfMonth()->toDateString();
        $covered = TariffSchedule::query()->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->distinct()->pluck('category')->all();

        return DB::table('connections')->where('status', 'ACTIVE')
            ->whereNotIn('tariff_category', $covered)
            ->groupBy('tariff_category')->orderBy('tariff_category')
            ->selectRaw('tariff_category AS category, COUNT(*) AS connections')->get()
            ->map(fn ($row) => [
                'category' => (string) $row->category,
                'label' => TariffSchedule::CATEGORIES[$row->category] ?? (string) $row->category,
                'connections' => (int) $row->connections,
            ]);
    }
}
