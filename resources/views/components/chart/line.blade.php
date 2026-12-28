{{--
    Lines over time on ONE axis. 2px lines with round joins, 8px end dots with a 2px surface
    ring, a value label at each line's end, a crosshair + tooltip on hover or keyboard focus,
    and the table twin. A single series also gets a 10% area wash.

    series: list of ['name' => string, 'color' => css colour, 'values' => list<float|null>]
    titles: full names for the tooltip, table and screen readers ("January 2026"); labels stay short ("Jan").
    gap:    ['name' => string, 'color' => css colour, 'values' => list<float|null>|null] shades the area between the
            first two series (a 14% wash, named in the legend). Its tooltip and table read 'values' when given, so the
            figure matches the page's own definition (otherwise first series minus second).
    compare: the tooltip also says how each figure differs from the month before.
    partial: the last month is still running: its tooltip says "so far", and it is not compared with a finished month.
--}}
@props(['labels', 'series', 'unit' => 'm3', 'height' => 220, 'caption', 'titles' => null, 'gap' => null, 'compare' => false, 'partial' => false])

@php
    use App\Support\ChartScale;
    $titles = $titles ?? $labels;
    $count = count($labels);
    $values = collect($series)->flatMap(fn ($s) => $s['values'])->filter(fn ($v) => $v !== null);
    $axis = ChartScale::axis((float) ($values->max() ?? 0));
    $y = fn (float $v) => max(0, min(100, $v / $axis['max'] * 100));
    $x = fn (int $i) => $count > 1 ? $i / ($count - 1) * 100 : 50;

    $paths = collect($series)->map(function ($s) use ($x, $y) {
        $d = ''; $pen = 'M';
        foreach ($s['values'] as $i => $v) {
            if ($v === null) { $pen = 'M'; continue; }
            $d .= $pen.round($x($i), 3).' '.round(100 - $y($v), 3).' '; $pen = 'L';
        }
        $last = collect($s['values'])->filter(fn ($v) => $v !== null)->keys()->last();

        return $s + ['d' => trim($d), 'last' => $last];
    });
    $gapValue = fn (int $i) => ($gap['values'] ?? null) !== null
        ? ($gap['values'][$i] ?? null)
        : (($series[0]['values'][$i] ?? null) !== null && ($series[1]['values'][$i] ?? null) !== null ? $series[0]['values'][$i] - $series[1]['values'][$i] : null);
    // The gap between the first two series, as closed shapes over each run of months where both are known.
    $gapPaths = [];
    if ($gap !== null && count($series) >= 2) {
        $run = [];
        foreach (array_keys($labels) as $i) {
            $a = $series[0]['values'][$i] ?? null;
            $b = $series[1]['values'][$i] ?? null;
            if ($a !== null && $b !== null) {
                $run[] = $i;
            }
            if (($a === null || $b === null || $i === $count - 1) && count($run) >= 2) {
                $top = collect($run)->map(fn ($j) => round($x($j), 3).' '.round(100 - $y($series[0]['values'][$j]), 3));
                $bottom = collect($run)->reverse()->map(fn ($j) => round($x($j), 3).' '.round(100 - $y($series[1]['values'][$j]), 3));
                $gapPaths[] = 'M'.$top->join(' L').' L'.$bottom->join(' L').' Z';
            }
            if ($a === null || $b === null) {
                $run = [];
            }
        }
    }
    // End labels only when they will not collide (28px apart: a label and its dot); otherwise the legend and tooltip carry them.
    $ends = $paths->filter(fn ($p) => $p['last'] !== null)->map(fn ($p) => $y($p['values'][$p['last']]))->sort()->values();
    $endLabels = $ends->count() < 2 || $ends->sliding(2)->every(fn ($pair) => abs($pair->last() - $pair->first()) / 100 * $height >= 28);
@endphp

<figure {{ $attributes->class('space-y-3') }} x-data="{ tip: null }">
    @if (count($series) > 1)
        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-zinc-600" aria-label="Legend">
            @foreach ($series as $s)
                <li class="flex items-center gap-1.5"><span class="h-0.5 w-4 rounded-full" style="background: {{ $s['color'] }}" aria-hidden="true"></span>{{ $s['name'] }}</li>
            @endforeach
            @if ($gapPaths !== [])
                <li class="flex items-center gap-1.5"><span class="h-2.5 w-4 rounded-sm" style="background: color-mix(in srgb, {{ $gap['color'] }} 22%, white)" aria-hidden="true"></span>{{ $gap['name'] }}</li>
            @endif
        </ul>
    @endif

    <div class="flex gap-2">
        <div class="relative w-12 shrink-0 text-right text-xs tabular-nums text-zinc-500" style="height: {{ $height }}px" aria-hidden="true">
            @foreach ($axis['ticks'] as $tick)
                <span class="absolute right-0 translate-y-1/2" style="bottom: {{ $y($tick) }}%">{{ ChartScale::html($tick, $unit, tick: true) }}</span>
            @endforeach
        </div>

        <div class="min-w-0 flex-1">
            <div class="relative mx-2 border-b border-line-strong" style="height: {{ $height }}px">
                @foreach ($axis['ticks'] as $tick)
                    @if ($tick > 0)
                        <div class="absolute inset-x-0 border-t border-line" style="bottom: {{ $y($tick) }}%" aria-hidden="true"></div>
                    @endif
                @endforeach

                <svg class="absolute inset-0 h-full w-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                    @foreach ($gapPaths as $gapPath)
                        <path d="{{ $gapPath }}" fill="{{ $gap['color'] }}" fill-opacity="0.14" stroke="none" />
                    @endforeach
                    @foreach ($paths as $p)
                        @if (count($series) === 1 && $p['d'] !== '')
                            <path d="{{ $p['d'] }} L{{ round($x($p['last']), 3) }} 100 L{{ round($x(collect($p['values'])->filter(fn ($v) => $v !== null)->keys()->first()), 3) }} 100 Z" fill="{{ $p['color'] }}" fill-opacity="0.1" stroke="none" />
                        @endif
                        <path d="{{ $p['d'] }}" fill="none" stroke="{{ $p['color'] }}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
                    @endforeach
                </svg>

                {{-- End dots and labels --}}
                @foreach ($paths as $p)
                    @if ($p['last'] !== null)
                        <span class="absolute size-3 -translate-x-1/2 translate-y-1/2 rounded-full ring-2 ring-white" style="left: {{ $x($p['last']) }}%; bottom: {{ $y($p['values'][$p['last']]) }}%; background: {{ $p['color'] }}" aria-hidden="true"></span>
                        @if ($endLabels)
                            {{-- A white backing keeps the end value readable where it crosses another line (it sat on the line on a phone). --}}
                            <span class="absolute mb-1 -translate-y-full whitespace-nowrap rounded-sm bg-white/90 px-1 text-xs font-semibold tabular-nums text-zinc-900" style="right: {{ 100 - $x($p['last']) }}%; bottom: {{ $y($p['values'][$p['last']]) }}%" aria-hidden="true">{{ ChartScale::html($p['values'][$p['last']], $unit, true) }}</span>
                        @endif
                    @endif
                @endforeach

                {{-- Hover / focus targets: one per month, each as wide as the gap between months --}}
                @foreach ($labels as $i => $label)
                    @php
                        $left = $count > 1 ? max(0, ($i - 0.5) / ($count - 1) * 100) : 0;
                        $right = $count > 1 ? min(100, ($i + 0.5) / ($count - 1) * 100) : 100;
                        $summary = $titles[$i].': '.collect($series)->map(fn ($s) => $s['name'].' '.ChartScale::format($s['values'][$i], $unit))->join(', ');
                    @endphp
                    <div class="absolute inset-y-0 outline-none focus-visible:ring-2 focus-visible:ring-accent" style="left: {{ $left }}%; width: {{ $right - $left }}%"
                         tabindex="0" role="img" aria-label="{{ $summary }}"
                         x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null">
                        <template x-if="tip === {{ $i }}">
                            <div>
                                <div class="pointer-events-none absolute inset-y-0 w-px bg-zinc-400" style="left: {{ ($x($i) - $left) / max($right - $left, 0.0001) * 100 }}%"></div>
                                @foreach ($series as $s)
                                    @if ($s['values'][$i] !== null)
                                        <span class="pointer-events-none absolute size-2.5 -translate-x-1/2 translate-y-1/2 rounded-full ring-2 ring-white" style="left: {{ ($x($i) - $left) / max($right - $left, 0.0001) * 100 }}%; bottom: {{ $y($s['values'][$i]) }}%; background: {{ $s['color'] }}"></span>
                                    @endif
                                @endforeach
                                <div x-init="window.keepTipOnScreen?.($el)" class="pointer-events-none absolute top-0 z-20 w-max max-w-[16rem] rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs shadow-lg"
                                     style="{{ $i < $count / 2 ? 'left: calc('.(($x($i) - $left) / max($right - $left, 0.0001) * 100).'% + 10px)' : 'right: calc('.(100 - ($x($i) - $left) / max($right - $left, 0.0001) * 100).'% + 10px)' }}">
                                    <div class="mb-1 text-zinc-600">{{ $titles[$i] }}{{ $partial && $i === $count - 1 ? ' so far' : '' }}</div>
                                    @foreach ($series as $s)
                                        <div class="flex items-center justify-between gap-4">
                                            <span class="flex items-center gap-1.5 text-zinc-600"><span class="h-0.5 w-3 rounded-full" style="background: {{ $s['color'] }}"></span>{{ $s['name'] }}</span>
                                            <span class="font-semibold tabular-nums text-zinc-900">{{ ChartScale::html($s['values'][$i], $unit) }}</span>
                                        </div>
                                        @if ($compare && $i > 0 && ! ($partial && $i === $count - 1) && ($change = ChartScale::change($s['values'][$i], $s['values'][$i - 1], $unit, $labels[$i - 1])) !== null)
                                            <div class="text-right text-zinc-600">{{ $change }}</div>
                                        @endif
                                    @endforeach
                                    @if ($gapPaths !== [] && $gapValue($i) !== null)
                                        <div class="mt-1 flex items-center justify-between gap-4 border-t border-zinc-100 pt-1">
                                            <span class="flex items-center gap-1.5 text-zinc-600"><span class="h-2 w-3 rounded-sm" style="background: color-mix(in srgb, {{ $gap['color'] }} 22%, white)"></span>{{ $gap['name'] }}</span>
                                            <span class="font-semibold tabular-nums text-zinc-900">{{ ChartScale::html($gapValue($i), $unit) }}</span>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </template>
                    </div>
                @endforeach
            </div>

            <div class="relative mx-2 mt-1.5 h-4 text-xs text-zinc-500" aria-hidden="true">
                @foreach ($labels as $i => $label)
                    @if ($count <= 8 || $i % 2 === ($count - 1) % 2)
                        <span class="absolute -translate-x-1/2 whitespace-nowrap" style="left: {{ $x($i) }}%">{{ $label }}</span>
                    @endif
                @endforeach
            </div>
        </div>
    </div>

    <x-chart.table :caption="$caption" :labels="$titles" :series="$gapPaths === [] ? $series : [...$series, ['name' => $gap['name'], 'values' => collect(array_keys($labels))->map(fn ($i) => $gapValue($i))->all()]]" :unit="$unit" />
</figure>
