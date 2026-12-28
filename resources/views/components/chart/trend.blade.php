{{--
    One figure's year in a small tile: its name, the chosen month's amount, a column a month with the chosen one in
    colour, and the usual level as a dashed line. For a row of tiles read side by side (small multiples); each tile
    has its own scale, since a small cost drawn against the largest would be a flat line.

    values: list<float|null>, oldest first; the last is the chosen month (partial: still running, so paler and "so far"). usual: float|null, the dashed line.
    The slot is the amount; the footer slot a line under the columns.
--}}
@props(['label', 'values', 'titles', 'color', 'usual' => null, 'unit' => 'kes', 'partial' => false])

@php
    use App\Support\ChartScale;
    $max = max(1.0, (float) max([0, $usual ?? 0, ...array_map(fn ($v) => $v ?? 0, $values)]));
    $last = count($values) - 1;
@endphp

<div {{ $attributes->class('min-w-0') }} x-data="{ tip: null }">
    <div class="text-sm font-medium text-zinc-700">{{ $label }}</div>
    <div class="text-lg font-semibold text-ink">{{ $slot }}</div>
    <div class="relative mt-2 flex h-16 items-end border-b border-line-strong">
        @foreach ($values as $i => $value)
            <div class="relative flex h-full flex-1 items-end justify-center rounded-sm outline-none hover:bg-surface-muted/80 focus-visible:ring-2 focus-visible:ring-accent" tabindex="0" role="img"
                aria-label="{{ $label }}, {{ $titles[$i] }}: {{ ChartScale::format($value, $unit) }}"
                x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null">
                <span class="w-3/5 max-w-4 rounded-t-[3px]" style="height: {{ $value > 0 ? max(2, round($value / $max * 100, 2)) : 0 }}%; background: {{ $i === $last ? $color : 'var(--color-line-strong)' }}{{ $partial && $i === $last ? '; opacity: 0.6' : '' }}"></span>
                <div x-show="tip === {{ $i }}" x-effect="tip === {{ $i }} && window.keepTipOnScreen?.($el)" x-cloak class="pointer-events-none absolute bottom-full z-20 mb-1 w-max rounded-lg border border-line bg-white px-3 py-2 text-xs shadow-lg" style="{{ $i <= $last / 2 ? 'left: 0' : 'right: 0' }}">
                    <div class="text-zinc-600">{{ $titles[$i] }}{{ $partial && $i === $last ? ' so far' : '' }}</div>
                    <div class="font-semibold tabular-nums text-zinc-900">{{ ChartScale::html($value, $unit) }}</div>
                </div>
            </div>
        @endforeach
        @if ($usual !== null && $usual > 0)<span class="pointer-events-none absolute inset-x-0 border-t border-dashed border-zinc-600" style="bottom: {{ round($usual / $max * 100, 2) }}%" aria-hidden="true"></span>@endif
    </div>
    @isset($footer)<div class="mt-1 text-xs text-zinc-500">{{ $footer }}</div>@endisset
</div>
