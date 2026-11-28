<?php

namespace App\Support;

use App\Models\BillingPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * The monthly meter-reading round. Belbur reads meters in the first days of the following month (owner's
 * decision, 13 Nov 2026): a month's round runs from its reading day (Settings → Collections and billing,
 * default the 25th) to the day before the reading day of the next month. So on 2 October a reading bills
 * September, and on 26 October it bills October. Until a month's round is done it cannot be estimated in
 * bulk or closed: doing so early would bill hundreds of meters on estimates while the agent is still
 * reading them. A single connection can still be estimated on purpose (a locked gate), with its own
 * confirmation. The agent's phone, the billing run and the dashboard all use the same month.
 */
final class ReadingRound
{
    /** Day of the month on which the round moves on to that month. */
    public static function cutoffDay(): int
    {
        return max(1, min(28, (int) config('billing.reading_cutoff_day', 25)));
    }

    /**
     * The month readings taken today are for: before the reading day, the previous month while it is still
     * open (not closed); otherwise this month.
     */
    public static function openMonth(): CarbonImmutable
    {
        return self::monthFor(BusinessDate::today());
    }

    /** The month a reading taken on this day is for (as openMonth(), for a reading dated another day). */
    public static function monthFor(CarbonInterface $day): CarbonImmutable
    {
        $day = CarbonImmutable::parse($day->toDateString(), BusinessDate::timezone());
        $previous = $day->startOfMonth()->subMonth();
        if ($day->day < self::cutoffDay()
            && BillingPeriod::query()->whereDate('period', $previous->toDateString())->where('status', 'CLOSED')->doesntExist()) {
            return $previous;
        }

        return $day->startOfMonth();
    }

    /**
     * The round a reading taken on $day belongs to by the reading day alone (not whether a month was closed since:
     * that changed the answer for a reading taken long ago). Before the reading day, the previous month.
     */
    public static function roundOf(CarbonInterface $day): CarbonImmutable
    {
        $day = CarbonImmutable::parse($day->toDateString(), BusinessDate::timezone());

        return $day->day < self::cutoffDay() ? $day->startOfMonth()->subMonth() : $day->startOfMonth();
    }

    /** The day month $month's round starts (its reading day): a reading taken before it is for an earlier month. */
    public static function startsOn(CarbonInterface $month): CarbonImmutable
    {
        return self::month($month)->day(self::cutoffDay());
    }

    /** Whether the month's reading round is done: from the reading day of the following month. */
    public static function isDone(CarbonInterface $month): bool
    {
        return BusinessDate::today()->greaterThanOrEqualTo(self::doneFrom($month));
    }

    /** The first day bulk estimates and closing are allowed for the month. */
    public static function doneFrom(CarbonInterface $month): CarbonImmutable
    {
        return self::month($month)->addMonthNoOverflow()->day(self::cutoffDay());
    }

    /** Refuse a bulk action while the month's reading round is still going. */
    public static function assertDone(CarbonInterface $month, string $action, string $field = 'month'): void
    {
        if (! self::isDone($month)) {
            throw ValidationException::withMessages([$field => self::notDoneMessage($month, $action)]);
        }
    }

    public static function notDoneMessage(CarbonInterface $month, string $action): string
    {
        return ucfirst($action).' '.self::month($month)->format('F Y').' is allowed from '.self::doneFrom($month)->format('j F')
            .', when its reading round ends. Until then, record readings or estimate single meters. The reading day is set in Settings, under Collections and billing.';
    }

    private static function month(CarbonInterface $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month->toDateString(), BusinessDate::timezone())->startOfMonth();
    }
}
