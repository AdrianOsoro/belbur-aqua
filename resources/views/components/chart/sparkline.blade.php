{{--
    A stat tile's trend: up to 12 months as a thin line in the de-emphasis grey, the current month as a dot in
    the accent (dataviz stat-tile contract). Months without data break the line. It decorates a figure already
    printed beside it, so screen readers get one sentence instead of the shape.

    values: list<float|null>, oldest first; summary: the sentence read out; titles (optional, one per value): pointing
    at a month then shows its name and figure
--}}
@props(['values', 'summary', 'color' => 'var(--color-accent)', 'titles' => null, 'unit' => 'm3'])

@php
    $points = collect($values)->values();
    $known = $points->filter(fn ($v) => $v !== null);
    $lo = (float) ($known->min() ?? 0);
    $hi = (float) ($known->max() ?? 0);
    $span = $hi - $lo ?: 1.0;
    $count = max($points->count(), 2);
    // 3% padding top and bottom so the 2px line and the end dot are never clipped.
    $x = fn (int $i) => round($i / ($count - 1) * 100, 3);
    $y = fn (float $v) => round(97 - ($v - $lo) / $span * 94, 3);
    $d = '';
    $pen = 'M';
    foreach ($points as $i => $v) {
        if ($v === null) {
            $pen = 'M';

            continue;
        }
        $d .= $pen.$x($i).' '.$y($v).' ';
        $pen = 'L';
    }
    // The accent dot marks the selected (last) month only when it has a value; on an earlier month it would pass
    // last month's figure off as this month's.
    $last = $points->keys()->last();
    $lastKnown = $points[$last] !== null;
@endphp

@if ($known->count() >= 2)
    <span {{ $attributes->class('relative block h-7 w-full') }} x-data="{ tip: null }" x-on:scroll.window.passive="tip = null">
        <svg class="absolute inset-0 h-full w-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
            <path d="{{ trim($d) }}" fill="none" stroke="var(--color-zinc-400)" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
        </svg>
        @if ($lastKnown)
            <span class="absolute size-2 -translate-x-1/2 translate-y-1/2 rounded-full ring-2 ring-white" style="left: {{ $x($last) }}%; bottom: {{ 100 - $y($points[$last]) }}%; background: {{ $color }}" aria-hidden="true"></span>
        @endif
        @if ($titles)
            @foreach ($points as $i => $v)
                <span class="absolute inset-y-0 -translate-x-1/2" style="left: {{ $x($i) }}%; width: {{ round(100 / $count, 3) }}%" x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" aria-hidden="true">
                    {{-- A popover, so it is drawn above the page: inside a table it was cut off at the table's edge. --}}
                    <span popover="manual" x-show="tip === {{ $i }}" x-effect="tip === {{ $i }} ? window.openTip?.($el) : $el.hidePopover?.()" x-cloak class="pointer-events-none fixed inset-auto m-0 w-max rounded-lg border border-line bg-white px-2 py-1 text-xs text-zinc-600 shadow-lg">{{ $titles[$i] }} <span class="font-semibold tabular-nums text-zinc-900">{{ \App\Support\ChartScale::html($v, $unit) }}</span></span>
                </span>
            @endforeach
        @endif
        <span class="sr-only">{{ $summary }}</span>
    </span>
@endif
