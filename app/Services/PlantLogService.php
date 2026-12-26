<?php

namespace App\Services;

use App\Models\PlantLogEntry;
use App\Models\User;
use App\Queries\WaterBalance;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The plant log, and what running the scheme costs per cubic metre. */
class PlantLogService
{
    public function __construct(private WaterBalance $balance, private WorkOrderService $jobs, private ExpenseService $expenses) {}

    public function record(CarbonInterface $date, string $measure, string $value, User $actor, ?int $sourceMeterId = null, ?string $notes = null): PlantLogEntry
    {
        if (! array_key_exists($measure, PlantLogEntry::MEASURES)) {
            throw ValidationException::withMessages(['measure' => 'Choose what you are logging.']);
        }
        try {
            $value = Decimal::nonNegative(trim($value), 4);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['value' => 'Enter a number of zero or more.']);
        }
        if (BusinessDate::isFuture($date)) {
            throw ValidationException::withMessages(['loggedOn' => 'The date cannot be in the future.']);
        }
        // (Nor a year typed wrong: 2016 for 2026 went into the water statistics.)
        if (BusinessDate::isLongAgo($date)) {
            throw ValidationException::withMessages(['loggedOn' => 'The date '.BusinessDate::LONG_AGO_MESSAGE]);
        }

        return DB::transaction(function () use ($date, $measure, $value, $actor, $sourceMeterId, $notes) {
            $actor = Staff::admin($actor);
            // The same entry from two admins at once (or twice in a row) counted the cost twice, with no way to
            // remove it: the same day, measure, value and place within ten minutes is refused.
            DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-plant-log'))");
            $twin = PlantLogEntry::query()->where('logged_on', $date->toDateString())->where('measure', $measure)->where('value', $value)
                ->where('source_meter_id', $sourceMeterId)->where('created_at', '>=', now()->subMinutes(10))->exists();
            if ($twin) {
                throw ValidationException::withMessages(['value' => 'The same entry was logged a moment ago (perhaps by another administrator). It is not added twice.']);
            }
            $entry = PlantLogEntry::query()->create([
                'logged_on' => $date->toDateString(), 'measure' => $measure, 'value' => $value,
                'source_meter_id' => $sourceMeterId, 'notes' => filled($notes) ? mb_substr(trim((string) $notes), 0, 500) : null, 'recorded_by' => $actor->id,
            ]);
            // A cost is also an expense (typed once here, counted once on the Money flow page).
            $this->expenses->recordFromPlantLog($entry);
            // A failed water test needs action: raise an urgent job once per day and measure.
            if ($entry->outOfRange()) {
                $definition = PlantLogEntry::definition($measure) ?? ['label' => $measure, 'unit' => '', 'group' => 'quality'];
                $range = (array_key_exists('min', $definition) ? $definition['min'].' to ' : 'up to ').($definition['max'] ?? '');
                $this->jobs->raise('water-quality:'.$measure.':'.$date->toDateString(), [
                    'type' => 'MAINTENANCE', 'priority' => 'URGENT',
                    'title' => $definition['label'].' out of range: '.Decimal::format($value, 2).' '.$definition['unit'],
                    'description' => 'Test on '.$date->format('j M Y').'. Acceptable: '.$range.' '.$definition['unit'].'. Check dosing and retest.',
                ], $actor);
            }

            return $entry;
        });
    }

    /**
     * Monthly running costs against water pumped and billed.
     *
     * @return list<array{period: CarbonImmutable, cost: string, extracted: string|null, billed: string, perExtracted: string|null, perBilled: string|null, pumpHours: string, kwh: string}>
     */
    public function monthlyCosts(int $months = 12): array
    {
        $to = BusinessDate::today()->startOfMonth();
        $from = $to->subMonths($months - 1);
        $rows = DB::table('plant_log_entries')->where('logged_on', '>=', $from->toDateString())
            ->groupByRaw("date_trunc('month', logged_on)::date")
            ->selectRaw("date_trunc('month', logged_on)::date AS month")
            ->selectRaw("COALESCE(SUM(value) FILTER (WHERE measure = 'PUMP_HOURS'), 0) AS pump_hours")
            ->selectRaw("COALESCE(SUM(value) FILTER (WHERE measure = 'POWER_KWH'), 0) AS kwh")
            ->get()->keyBy(fn ($row) => CarbonImmutable::parse($row->month)->toDateString());
        // Running costs are the expenses in the plant log's categories (electricity, fuel, chemicals, repairs),
        // whether logged here or recorded on the Expenses page; a cancelled expense no longer counts.
        $costs = DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->whereNotNull('expense_categories.plant_measure')->whereNull('expenses.cancelled_at')
            ->where('expenses.spent_on', '>=', $from->toDateString())
            ->groupByRaw("date_trunc('month', expenses.spent_on)::date")
            ->selectRaw("date_trunc('month', expenses.spent_on)::date AS month, SUM(expenses.amount) AS cost")
            ->pluck('cost', 'month')->mapWithKeys(fn ($cost, $month) => [CarbonImmutable::parse($month)->toDateString() => $cost]);

        $result = [];
        foreach ($this->balance->withEarlier()->months($from, $to) as $month) {
            $row = $rows[$month['period']->toDateString()] ?? null;
            $cost = Decimal::normalize((string) ($costs[$month['period']->toDateString()] ?? '0'));
            $per = fn (?string $m3): ?string => $m3 !== null && Decimal::compare($m3, '0', 4) > 0 && Decimal::compare($cost, '0') > 0 ? Decimal::normalize(bcdiv($cost, $m3, 2)) : null;
            $result[] = [
                'period' => $month['period'], 'cost' => $cost, 'extracted' => $month['extracted'], 'billed' => $month['billed'],
                'perExtracted' => $per($month['extracted']), 'perBilled' => $month['hasBills'] ? $per($month['billed']) : null,
                'pumpHours' => Decimal::normalize((string) ($row->pump_hours ?? '0'), 1), 'kwh' => Decimal::normalize((string) ($row->kwh ?? '0'), 1),
            ];
        }

        return $result;
    }
}
