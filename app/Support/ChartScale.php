<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Axis and label helpers for the server-rendered charts: clean round ticks starting at zero,
 * and one number style per unit (m³, KES, %). Chart geometry only; money totals are computed
 * with Decimal before they reach here.
 */
final class ChartScale
{
    /**
     * A zero-based axis with about $count clean steps (1, 2, 2.5 or 5 × 10ⁿ) that covers $max.
     *
     * @return array{max: float, ticks: list<float>}
     */
    public static function axis(float $max, int $count = 4): array
    {
        if ($max <= 0) {
            return ['max' => 1.0, 'ticks' => [0.0, 1.0]];
        }
        // The smallest clean step (1, 2, 2.5 or 5 × 10ⁿ) that covers $max in at most $count + 2 steps.
        $magnitude = 10 ** (floor(log10($max)) - 1);
        $step = $magnitude;
        foreach ([1, 2, 2.5, 5, 10, 20, 25, 50, 100] as $n) {
            $step = $n * $magnitude;
            if (ceil($max / $step) <= $count + 2) {
                break;
            }
        }
        $top = ceil($max / $step) * $step;
        $ticks = [];
        for ($tick = 0.0; $tick <= $top + $step / 2; $tick += $step) {
            $ticks[] = round($tick, 6);
        }

        return ['max' => (float) $top, 'ticks' => $ticks];
    }

    /** A value as the reader should see it: "1,234 m³", "KES 184,615", "52.4%". */
    public static function format(?float $value, string $unit, bool $compact = false): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($unit) {
            'kes' => 'KES '.self::number($value, $compact, 0),
            // A price for one cubic metre, where cents matter.
            'kes_each' => 'KES '.number_format($value, 2),
            'pct' => number_format($value, 1).'%',
            'm3' => self::number($value, $compact, $compact ? 0 : 1).' m³',
            default => self::number($value, $compact, 0),
        };
    }

    /**
     * A value for display in a chart, as HTML. Shillings follow the eye button (Hide amounts) like x-ui.money:
     * the figure with its masked twin, or for an axis tick a short "•••". Other units print as format() does.
     */
    public static function html(?float $value, string $unit, bool $tick = false): HtmlString
    {
        $text = $tick && $value !== null ? self::tick($value, $unit) : self::format($value, $unit);
        if (! in_array($unit, ['kes', 'kes_each'], true) || $value === null) {
            return new HtmlString(e($text));
        }

        return new HtmlString('<span data-money-value>'.e($text).'</span>'.($tick
            ? '<span data-money-alt aria-hidden="true">•••</span>'
            : '<span data-money-mask="KES"></span>'));
    }

    /** Axis tick text: full below 10,000, compact (12K, 1.2M) above. */
    public static function tick(float $value, string $unit): string
    {
        $text = abs($value) >= 10000 ? self::number($value, true, 0) : number_format($value, $value == floor($value) ? 0 : 1);

        return $unit === 'pct' ? $text.'%' : $text;
    }

    /**
     * How a figure differs from the one before it, for a tooltip: "12% more than Oct", or in points when the figure is
     * itself a percentage. Null when either is unknown or there is nothing to compare with.
     */
    public static function change(?float $now, ?float $before, string $unit, string $beforeName): ?string
    {
        if ($now === null || $before === null || ($unit !== 'pct' && $before <= 0.0)) {
            return null;
        }
        $points = $unit === 'pct';
        $diff = $points ? round($now - $before, 1) : round(($now - $before) / $before * 100);
        if ($diff == 0) {
            return 'Same as '.$beforeName;
        }

        return ($points ? abs($diff).' points' : number_format(abs($diff)).'%').($diff > 0 ? ' more' : ' less').' than '.$beforeName;
    }

    private static function number(float $value, bool $compact, int $decimals): string
    {
        if ($compact && abs($value) >= 1_000_000) {
            return rtrim(rtrim(number_format($value / 1_000_000, 1), '0'), '.').'M';
        }
        if ($compact && abs($value) >= 10_000) {
            return rtrim(rtrim(number_format($value / 1_000, 1), '0'), '.').'K';
        }

        return number_format($value, $decimals);
    }
}
