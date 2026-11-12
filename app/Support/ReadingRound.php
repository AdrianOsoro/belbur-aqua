<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * The monthly meter-reading round. Until the reading day (Settings → Collections and billing) the round
 * is still going, so a month cannot be estimated in bulk or closed: doing so early would bill hundreds of
 * meters on estimates before the agent has read them. A single connection can still be estimated on
 * purpose (a locked gate), each with its own confirmation.
 */
final class ReadingRound
{
    /** Day of the month from which that month's round counts as done. */
    public static function cutoffDay(): int
    {
        return max(1, min(28, (int) config('billing.reading_cutoff_day', 25)));
    }

    /** Whether the month's reading round is done: an earlier month, or this month on or after the reading day. */
    public static function isDone(CarbonInterface $month): bool
    {
        $month = self::month($month);
        $today = BusinessDate::today();

        return $month->lessThan($today->startOfMonth())
            || ($month->equalTo($today->startOfMonth()) && $today->day >= self::cutoffDay());
    }

    /** The first day bulk estimates and closing are allowed for the month. */
    public static function doneFrom(CarbonInterface $month): CarbonImmutable
    {
        return self::month($month)->day(self::cutoffDay());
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
            .', when the reading round is done (reading day: Settings → Collections and billing). Until then, record readings or estimate single meters.';
    }

    private static function month(CarbonInterface $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month->toDateString(), BusinessDate::timezone())->startOfMonth();
    }
}
