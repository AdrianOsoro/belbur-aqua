<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use App\Support\BusinessDate;
use App\Support\ReadingRound;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonthNotClosed extends Check
{
    public function key(): string
    {
        return 'open_past_month';
    }

    public function label(): string
    {
        return 'Finished months not closed';
    }

    public function description(): string
    {
        return 'Past billing months that have bills but were never closed, so their bills can still change.';
    }

    public function guidance(): string
    {
        return 'Open the billing run for the month, record or explain any missing readings, then close the month.';
    }

    public function query(): Builder
    {
        // A month is read in the first weeks of the next one (ReadingRound): it is late to close only some days
        // after its round is done. Counted from the 1st, September was "not closed" on 11 October, mid-round.
        $grace = (int) config('data-health.close_grace_days', 10);
        $latest = BusinessDate::today()->startOfMonth();
        while (BusinessDate::today()->lt(ReadingRound::doneFrom($latest)->addDays($grace))) {
            $latest = $latest->subMonth();
        }
        $months = DB::table('bills')->select('billing_period')->distinct()->where('billing_period', '<=', $latest->toDateString());
        $query = DB::query()->fromSub($months, 'm')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('billing_periods as p')
                ->whereColumn('p.period', 'm.billing_period')->where('p.status', 'CLOSED'));

        return $this->columns($query, "TO_CHAR(m.billing_period, 'YYYY-MM')", "TO_CHAR(m.billing_period, 'FMMonth YYYY')", 'NULL',
            'This month still accepts new and changed bills.', "'Closed'", "'Open'", 'NULL', 'NULL');
    }

    /** @return array{label: string, url: string} */
    public function link(object $finding): array
    {
        return ['label' => 'Billing run', 'url' => route('admin.billing.run', ['month' => (string) data_get($finding, 'record_id')])];
    }
}
