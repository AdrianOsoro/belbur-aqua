{{--
    Columns over time or over ordered bands (one or more series on ONE axis). Marks ≤24px wide, 4px rounded
    data-end, square on the baseline, 2px gap between grouped columns. Hover or keyboard focus on a column
    shows its values (the column's band lightens so it visibly responds); the same figures are in the table.

    labels:  short axis labels ("Jan"); titles: the full names for tooltips, the table and screen readers
             ("January 2026"), defaulting to the labels. Labels are never cut off: with many columns on a
             phone every other label is hidden instead.
    series:  list of ['name' => string, 'color' => css colour, 'values' => list<float|null>,
             'colors' => list<css colour>|null (one per column: emphasis or an ordinal ramp)]
    target:  ['value' => float, 'label' => string] draws a labelled reference line (e.g. a 25% goal).
    capValue: print the highlighted column's value on its cap (one selective direct label, not one per column).
    allValues: print every column's value on its cap instead; for a few columns with short values (counts).
    compare: the tooltip also says how a column differs from the one before it ("12% more than Oct").
    partial: the last month is still running: its columns are paler, its label and
             tooltip say "so far", and it is not compared with a finished month.
    extra:   list of ['name' => string, 'values' => list<float|null>, 'unit' => string]: figures worked out from the
             series (still owed, share of the total), listed in the tooltip and the table but not drawn.
--}}
@props(['labels', 'series', 'unit' => 'm3', 'height' => 200, 'caption', 'highlight' => null, 'labelHeading' => 'Month',
    'titles' => null, 'target' => null, 'capValue' => false,
    'allValues' => false, 'compare' => false, 'partial' => false, 'extra' => []])

@php
    use App\Support\ChartScale;
    $titles = $titles ?? $labels;
    $count = count($labels);
    $values = collect($series)->flatMap(fn ($s) => $s['values'])->filter(fn ($v) => $v !== null);
    // Negative values (non-revenue water when more was billed than pumped) hang below a zero line; with
    // none, the axis starts at 0. A target line is kept inside the axis.
    $high = max(0.0, (float) ($values->max() ?? 0), (float) ($target['value'] ?? 0));
    $low = min(0.0, (float) ($values->min() ?? 0));
    $axis = ChartScale::axis(max($high, -$low));
    if ($low < 0) {
        $step = count($axis['ticks']) > 1 ? $axis['ticks'][1] - $axis['ticks'][0] : 1.0;
        $top = $high > 0 ? ceil($high / $step) * $step : 0.0;
        $bottom = -ceil(-$low / $step) * $step;
        $axis = ['max' => $top, 'min' => $bottom, 'ticks' => []];
        for ($tick = $bottom; $tick <= $top + $step / 2; $tick += $step) {
            $axis['ticks'][] = round($tick, 6);
        }
    }
    $axisMin = $axis['min'] ?? 0.0;
    $range = ($axis['max'] - $axisMin) ?: 1.0;
    $pct = fn (?float $v) => $v === null ? 0 : max(0, min(100, ($v - $axisMin) / $range * 100));
    $zero = $pct(0.0);
    $barWidth = count($series) > 1 ? 'min(18px, 32%)' : 'min(24px, 60%)';
    // Every other label on a phone once the columns get narrow; the newest and the highlighted month keep theirs.
    $thin = $count > 6;
@endphp

<figure {{ $attributes->class('space-y-3') }} x-data="{ tip: null }">
    @if (count($series) > 1)
        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-zinc-600" aria-label="Legend">
            @foreach ($series as $s)
                <li class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background: {{ $s['color'] }}" aria-hidden="true"></span>{{ $s['name'] }}</li>
            @endforeach
        </ul>
    @endif

    <div class="flex gap-2">
        {{-- Y axis --}}
        <div class="relative w-12 shrink-0 text-right text-xs tabular-nums text-zinc-500" style="height: {{ $height }}px" aria-hidden="true">
            @foreach ($axis['ticks'] as $tick)
                <span class="absolute right-0 translate-y-1/2" style="bottom: {{ $pct($tick) }}%">{{ ChartScale::html($tick, $unit, tick: true) }}</span>
            @endforeach
        </div>

        <div class="min-w-0 flex-1">
            <div class="relative border-b border-line-strong" style="height: {{ $height }}px">
                @foreach ($axis['ticks'] as $tick)
                    @if ($tick != $axisMin)
                        <div @class(['absolute inset-x-0 border-t', 'border-zinc-500' => $tick == 0.0, 'border-line' => $tick != 0.0]) style="bottom: {{ $pct($tick) }}%" aria-hidden="true"></div>
                    @endif
                @endforeach

                <div class="absolute inset-0 flex">
                    @foreach ($labels as $i => $label)
                        @php
                            $summary = $titles[$i].': '.collect($series)->map(fn ($s) => $s['name'].' '.ChartScale::format($s['values'][$i], $unit))->join(', ');
                        @endphp
                        <div class="relative flex h-full flex-1 items-end justify-center gap-[2px] rounded-sm outline-none transition-colors hover:bg-surface-muted/80 focus-visible:ring-2 focus-visible:ring-accent {{ $highlight === $i ? 'bg-surface-muted/70' : '' }}"
                             tabindex="0" role="img" aria-label="{{ $summary }}"
                             x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null">
                            @foreach ($series as $s)
                                @php $v = $s['values'][$i]; $negative = $v !== null && $v < 0; $fill = $s['colors'][$i] ?? $s['color']; @endphp
                                <div class="relative {{ $negative ? 'rounded-b-[4px]' : 'rounded-t-[4px]' }}" style="width: {{ $barWidth }}; height: {{ $v === null ? 0 : abs($pct($v) - $zero) }}%; bottom: {{ $negative ? $pct($v) : $zero }}%; background: {{ $partial && $i === $count - 1 ? 'color-mix(in srgb, '.$fill.' 60%, white)' : $fill }}">
                                    @if (($allValues || ($capValue && $highlight === $i)) && $v !== null && count($series) === 1)
                                        {{-- Shillings in short ("58K"): a full amount was wider than its column and lay over the month beside it. --}}
                                        <span class="absolute bottom-full left-1/2 mb-1 -translate-x-1/2 whitespace-nowrap text-xs font-semibold text-zinc-900" aria-hidden="true">{{ ChartScale::html($v, $unit, tick: $unit === 'kes') }}</span>
                                    @endif
                                </div>
                            @endforeach

                            <div x-show="tip === {{ $i }}" x-effect="tip === {{ $i }} && window.keepTipOnScreen?.($el)" x-cloak
                                 class="pointer-events-none absolute bottom-full z-20 mb-2 w-max max-w-[16rem] rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs shadow-lg"
                                 style="{{ $i < $count / 2 ? 'left: 0' : 'right: 0' }}">
                                <div class="mb-1 text-zinc-600">{{ $titles[$i] }}{{ $partial && $i === $count - 1 ? ' so far' : '' }}</div>
                                @foreach ($series as $s)
                                    {{-- Value first and strong, the series name secondary, keyed by a short line. --}}
                                    <div class="flex items-center justify-between gap-4">
                                        <span class="flex items-center gap-1.5 text-zinc-600"><span class="h-0.5 w-3 rounded-full" style="background: {{ $s['colors'][$i] ?? $s['color'] }}"></span>{{ $s['name'] }}</span>
                                        <span class="font-semibold tabular-nums text-zinc-900">{{ ChartScale::html($s['values'][$i], $unit) }}</span>
                                    </div>
                                    @if ($compare && $i > 0 && ! ($partial && $i === $count - 1) && ($change = ChartScale::change($s['values'][$i], $s['values'][$i - 1], $unit, $labels[$i - 1])) !== null)
                                        <div class="text-right text-zinc-600">{{ $change }}</div>
                                    @endif
                                @endforeach
                                @foreach ($extra as $e)
                                    <div @class(['flex items-center justify-between gap-4 text-zinc-600', 'mt-1 border-t border-line pt-1' => $loop->first])><span>{{ $e['name'] }}</span><span class="font-semibold tabular-nums text-zinc-900">{{ ChartScale::html($e['values'][$i], $e['unit']) }}</span></div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($target !== null)
                    {{-- A reference line, darker than the grid and labelled, so it never reads as just another gridline. --}}
                    <div class="pointer-events-none absolute inset-x-0 border-t border-zinc-700" style="bottom: {{ $pct((float) $target['value']) }}%" aria-hidden="true">
                        {{-- At the left: the newest (highlighted) column is at the right, with its value on the cap. --}}
                        <span class="absolute left-0 -translate-y-full rounded-sm bg-white/90 px-1 pb-0.5 text-xs font-medium text-zinc-700">{{ $target['label'] }}</span>
                    </div>
                @endif
            </div>

            <div class="mt-1.5 flex text-xs text-zinc-500" aria-hidden="true">
                @foreach ($labels as $i => $label)
                    <span @class(['flex-1 whitespace-nowrap text-center', 'font-semibold text-zinc-900' => $highlight === $i, 'max-sm:invisible' => $thin && $highlight !== $i && ($count - 1 - $i) % 2 === 1])>{{ $label }}@if ($partial && $i === $count - 1)<span class="block font-normal text-zinc-500">so far</span>@endif</span>
                @endforeach
            </div>
        </div>
    </div>

    @if ($target !== null)
        <p class="sr-only">{{ $target['label'] }}.</p>
    @endif
    <x-chart.table :caption="$caption" :labels="$titles" :series="[...$series, ...$extra]" :unit="$unit" :label-heading="$labelHeading" />
</figure>
