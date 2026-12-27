<?php

namespace App\Queries;

use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Read-side queries for meter readings: billing baselines, recent history and the corrections search. */
final class MeterReadings
{
    /** The value the next bill is measured from: the latest billing reading, or the installation's opening reading. */
    public function lastBillingValue(MeterInstallation $installation): string
    {
        return (string) ($installation->readings()->where('reading_purpose', 'BILLING')
            ->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value')
            ?? $installation->initial_reading);
    }

    /**
     * For the reading form: the latest billing reading (with whether it was an estimate, and why), and the value a
     * reading for $month is measured from. That is the latest billing reading before $month: when $month was
     * billed on an estimate the new reading replaces it, so the estimate is not the one to compare with. The
     * meter's opening reading before any. (The same baseline as ConsumptionCheck::previousReading, in one query
     * unless the latest reading is for $month itself: the reading screen is opened for every meter on the walk.)
     *
     * @return array{last: MeterReading|null, previous: string}
     */
    public function billingBaseline(MeterInstallation $installation, ?CarbonInterface $month = null): array
    {
        $billing = fn () => $installation->readings()->where('reading_purpose', 'BILLING')->orderByDesc('billing_period')->orderByDesc('id');
        $last = $billing()->first(['billing_period', 'reading_value', 'is_estimated', 'estimate_basis']);
        $last = $last instanceof MeterReading ? $last : null;
        $start = $month?->copy()->startOfMonth()->toDateString();

        $previous = $last === null || $start === null || $last->billing_period->toDateString() < $start
            ? $last?->reading_value
            : $billing()->where('billing_period', '<', $start)->value('reading_value');

        return ['last' => $last, 'previous' => (string) ($previous ?? $installation->initial_reading)];
    }

    /**
     * What each meter used a month, bill by bill, to say what is usual for it: meter_installation_id, billing_period,
     * consumption, from_sheet. Actual readings only: an estimate (or the one being replaced) is not usual use. Per
     * month: a bill covering two missed months counts as two months' use, not one big month.
     *
     * The months before the app come from the Google Sheet, for the meter the connection started in the app with (one
     * fitted later starts afresh, as it does from the app's own bills).
     */
    public static function monthlyUse(): QueryBuilder
    {
        $app = DB::table('bills as ub')->join('meter_readings as ur', 'ur.id', '=', 'ub.meter_reading_id')->where('ur.is_estimated', false)
            ->select('ur.meter_installation_id', 'ub.billing_period')
            ->selectRaw('ub.consumption / GREATEST(ub.months_covered, 1) AS consumption, false AS from_sheet');
        $sheet = SheetHistory::usage()->join('meter_installations as ui', 'ui.connection_id', '=', 'h.connection_id')
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('meter_installations as older')
                ->whereColumn('older.connection_id', 'ui.connection_id')->whereColumn('older.id', '<', 'ui.id'))
            ->select('ui.id as meter_installation_id', 'h.billing_period', 'h.consumption')->selectRaw('true AS from_sheet');

        return DB::query()->fromSub($app->unionAll($sheet), 'monthly_use');
    }

    /**
     * Average water used per bill over this meter's last few bills, to spot an unlikely new reading.
     * Null until the meter has a bill, in the app or in the Sheet before it.
     */
    public function typicalConsumption(MeterInstallation $installation, int $bills = 3): ?string
    {
        $average = DB::query()->fromSub(
            self::monthlyUse()->where('meter_installation_id', $installation->id)->orderByDesc('billing_period')->limit($bills)->select('consumption'),
            'recent_bills',
        )->avg('consumption');

        return $average === null ? null : Decimal::normalize((string) $average, 4);
    }

    /**
     * typicalConsumption() for many installations at once: one query.
     *
     * @param  list<int>  $installationIds
     * @param  int<1, max>  $bills
     * @return array<int, string|null> installation id => usual use a month, null with no actual bills yet
     */
    public function typicalConsumptions(array $installationIds, int $bills = 3): array
    {
        if ($installationIds === []) {
            return [];
        }
        $recent = self::monthlyUse()->whereIn('meter_installation_id', $installationIds)->select('meter_installation_id', 'consumption')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY meter_installation_id ORDER BY billing_period DESC) AS position');
        $averages = DB::query()->fromSub($recent, 'recent')->where('position', '<=', $bills)
            ->groupBy('meter_installation_id')->selectRaw('meter_installation_id, AVG(consumption) AS average')->pluck('average', 'meter_installation_id');

        $usual = [];
        foreach ($installationIds as $id) {
            $usual[$id] = isset($averages[$id]) ? Decimal::normalize((string) $averages[$id], 4) : null;
        }

        return $usual;
    }

    /** @return Collection<int, MeterReading> */
    public function recent(MeterInstallation $installation, int $limit = 20): Collection
    {
        return $installation->readings()->with('bill')->orderByDesc('reading_date')->orderByDesc('id')->limit($limit)->get();
    }

    /**
     * Readings for the corrections workspace, newest first. "#123" matches only reading 123; any other
     * term matches customer name/number, connection number or meter number (and a bare number also
     * matches the reading ID). Pass $valid = false when the filters failed validation: nothing matches.
     *
     * @return LengthAwarePaginator<int, MeterReading>
     */
    public function search(string $search = '', string $purpose = '', string $from = '', string $to = '', int $perPage = 25, bool $valid = true): LengthAwarePaginator
    {
        $query = MeterReading::query()
            ->with(['meterInstallation.meter', 'meterInstallation.connection.customer', 'bill'])
            ->withCount('corrections')
            ->orderByDesc('created_at')->orderByDesc('id');

        if (! $valid) {
            // Invalid dates must never reach PostgreSQL, even during a re-render.
            return $query->whereRaw('1 = 0')->paginate($perPage);
        }

        $search = trim($search);
        $id = ltrim($search, '#');
        $isReadingId = ctype_digit($id) && strlen($id) <= 18;
        if (str_starts_with($search, '#') && $isReadingId) {
            $query->whereKey((int) $id);
        } elseif ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $meterLike = '%'.addcslashes(Meter::clean($search), '%_\\').'%';
            $query->where(function (Builder $query) use ($like, $meterLike, $id, $isReadingId) {
                $query->whereHas('meterInstallation.connection.customer', fn (Builder $query) => $query
                    ->where('name', 'ilike', $like)->orWhere('customer_number', 'ilike', $like))
                    ->orWhereHas('meterInstallation.connection', fn (Builder $query) => $query->where('connection_number', 'ilike', $like))
                    ->orWhereHas('meterInstallation.meter', fn (Builder $query) => $query->where('meter_number', 'ilike', $like)->orWhere('meter_number', 'ilike', $meterLike));
                // The bill number, as printed on the bill and quoted by customers.
                $query->orWhereHas('bill', fn (Builder $query) => $query->where('bill_number', 'ilike', $like));
                if ($isReadingId) {
                    $query->orWhereKey((int) $id);
                }
            });
        }
        if ($purpose !== '') {
            $query->where('reading_purpose', $purpose);
        }
        if ($from !== '') {
            $query->where('reading_date', '>=', $from);
        }
        if ($to !== '') {
            $query->where('reading_date', '<=', $to);
        }

        return $query->paginate($perPage);
    }

    /** A reading with everything the correction panel shows. */
    public function forCorrection(int $readingId): ?MeterReading
    {
        return MeterReading::query()->with([
            'meterInstallation.meter', 'meterInstallation.connection.customer', 'bill.paymentAllocations',
            'corrections.correctedBy', 'corrections.billRevisions',
        ])->find($readingId);
    }
}
