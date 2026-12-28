<?php

namespace App\Support;

/**
 * One colour per money series, used by every chart that shows it, so "collected" is the same green on the
 * overview, on Water statistics and on Money flow, and "billed" the same slate. Chart marks take these as inline
 * styles (CSS variables do not reach SVG presentation attributes). Each is at least 3:1 on white; the two that sit
 * side by side in a chart also differ in order, and their legend names them, so colour is never the only cue.
 */
final class ChartColours
{
    /** Money billed to customers. */
    public const BILLED = '#64748b';

    /** Money coming in: payments received, bills collected. */
    public const MONEY_IN = '#15803d';

    /** Money going out: expenses. Dark, so it differs from money in by lightness as well as hue. */
    public const MONEY_OUT = '#13294b';

    /** What was kept after expenses. */
    public const KEPT = '#0f766e';

    /** Per cubic metre pumped: the blue that water from the borehole has on Water statistics. */
    public const PUMPED = '#2a78d6';
}
