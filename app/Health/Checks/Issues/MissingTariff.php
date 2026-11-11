<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MissingTariff extends Check
{
    public function key(): string
    {
        return 'tariff_gap';
    }

    public function label(): string
    {
        return 'Months without a tariff';
    }

    public function description(): string
    {
        return 'This month or the next has no tariff schedule. Bills for that month cannot be created.';
    }

    public function guidance(): string
    {
        return 'Add or extend a tariff schedule in Billing → Tariffs before readings for that month are recorded.';
    }

    public function severity(): string
    {
        return self::URGENT;
    }

    public function query(): Builder
    {
        $months = (int) config('data-health.tariff_months_ahead', 1);
        $start = BusinessDate::today()->startOfMonth()->toDateString();
        $query = DB::query()->fromSub(
            DB::query()->selectRaw('(CAST(? AS DATE) + make_interval(months => g))::date AS month', [$start])->fromRaw('generate_series(0, ?) AS g', [$months]),
            'm',
        )->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('tariff_schedules as t')
            ->whereColumn('t.effective_from', '<=', 'm.month')
            ->where(fn (Builder $q) => $q->whereNull('t.effective_to')->orWhereColumn('t.effective_to', '>=', 'm.month')));

        return $this->columns($query, 'm.month', "TO_CHAR(m.month, 'FMMonth YYYY')", 'NULL',
            'No tariff covers this month.', "'A tariff schedule'", "'None'", 'NULL', 'NULL');
    }

    /** @return array{label: string, url: string} */
    public function link(object $finding): array
    {
        return ['label' => 'Tariffs', 'url' => route('admin.billing.tariffs')];
    }
}
