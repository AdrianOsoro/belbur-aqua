<?php

namespace App\Services;

use App\Models\MeterInstallation;
use App\Queries\MeterReadings;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Whether a billing reading being entered is so high it is probably a misread or a typo (42.0 for 4.20 became a
 * KES 8,705 bill), so it is saved only once someone has checked the dial and ticked "I have checked the reading".
 *
 * The one rule for every place a billing reading is typed: the reading form, a final reading when a connection
 * is closed or changes owner, and a reading correction. (The bill-text inbox flags smaller jumps for review,
 * and the data health scan has its own configurable rule: both look back at bills already made.)
 */
final class ConsumptionCheck
{
    /** More than this many times the meter's usual use per month... */
    public const FACTOR = 3;

    /** ...and at least this many m³: a few cubic metres more is never worth stopping for. */
    public const MINIMUM = 5;

    /** A meter with no usual use yet (a first bill, or only zero bills): at most this many m³ a month. */
    public const NEW_METER_CEILING = 30;

    public function __construct(private readonly MeterReadings $readings, private readonly BillingService $billing) {}

    /**
     * Why a billing reading for $period needs checking before it is saved, or null: measured from the reading
     * before $period, against the months the bill will cover (a reading after missed months covers them all).
     */
    public function billingReading(MeterInstallation $installation, string $reading, CarbonInterface $period): ?string
    {
        $period = $period->copy()->startOfMonth();

        return $this->tooHigh($installation, $reading, $this->previousReading($installation, $period),
            $this->billing->monthsCovered($installation->connection, $period));
    }

    /**
     * The billing reading this one is measured from: the latest before $period (an estimate for $period itself
     * is replaced, not added to), or the latest of all when no period is given; the installation's starting
     * reading when there is none.
     */
    public function previousReading(MeterInstallation $installation, ?CarbonInterface $period = null): string
    {
        return (string) ($installation->readings()->where('reading_purpose', 'BILLING')
            ->when($period !== null, fn ($q) => $q->where('billing_period', '<', $period->copy()->startOfMonth()->toDateString()))
            ->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value') ?? $installation->initial_reading);
    }

    /**
     * previousReading() for many installations at once, all measured from before the same $period: one query.
     *
     * @param  Collection<int, MeterInstallation>  $installations
     * @return array<int, string> installation id => reading
     */
    public function previousReadings(Collection $installations, CarbonInterface $period): array
    {
        if ($installations->isEmpty()) {
            return [];
        }
        $latest = DB::table('meter_readings')->whereIn('meter_installation_id', $installations->pluck('id'))
            ->where('reading_purpose', 'BILLING')->where('billing_period', '<', $period->copy()->startOfMonth()->toDateString())
            ->orderBy('meter_installation_id')->orderByDesc('billing_period')->orderByDesc('id')
            ->selectRaw('DISTINCT ON (meter_installation_id) meter_installation_id, reading_value')->pluck('reading_value', 'meter_installation_id');
        $readings = [];
        foreach ($installations as $installation) {
            $readings[$installation->id] = (string) ($latest[$installation->id] ?? $installation->initial_reading);
        }

        return $readings;
    }

    /**
     * Why $reading needs checking before it is saved, or null when it looks fine.
     *
     * @param  int  $months  months the bill will cover (a reading after missed months covers them all)
     * @param  string  $again  what to do once ticked ("save again", "review again")
     */
    public function tooHigh(MeterInstallation $installation, string $reading, string $previous, int $months, string $again = 'save again'): ?string
    {
        return self::explain($reading, $previous, $this->readings->typicalConsumption($installation), $months, $again);
    }

    /**
     * The rule itself, with nothing looked up: the same answer the meter agent's phone gives with no signal
     * (belbur-rules in belbur-aqua-rust, compiled to WebAssembly; tested against this method's answers, written
     * by tools/belbur-rules/export-consumption.php).
     *
     * @param  string|null  $typical  the meter's usual use a month (MeterReadings::typicalConsumption), null with none yet
     * @param  int  $months  months the bill will cover (a reading after missed months covers them all)
     * @param  string  $again  what to do once ticked ("save again", "review again")
     */
    public static function explain(string $reading, string $previous, ?string $typical, int $months, string $again = 'save again'): ?string
    {
        if (! is_numeric($reading)) {
            return null;
        }
        $months = max(1, $months);
        $used = (float) $reading - (float) $previous;
        $typical = (float) ($typical ?? 0);
        // (A usual use of 0, a vacant house, is no measure either: it got no question at all.)
        $limit = $typical > 0 ? self::FACTOR * $typical * $months : (float) (self::NEW_METER_CEILING * $months);
        if ($used < self::MINIMUM || $used <= $limit) {
            return null;
        }
        $expected = $typical > 0
            ? 'more than three times the usual '.Decimal::format((string) round($typical * $months, 2), 2).' m³'.($months > 1 ? ' for '.$months.' months' : '')
            : 'more than the '.Decimal::format((string) $limit, 0).' m³ expected of a meter with no usual use yet';

        return 'That is '.Decimal::format((string) round($used, 2), 2).' m³ since the previous reading ('.Decimal::format($previous, 2).'), '
            .$expected.'. Check the dial'.($typical > 0 ? '' : ' and the starting reading').'. If the number is right, tick "I have checked the reading" and '.$again.'.';
    }
}
