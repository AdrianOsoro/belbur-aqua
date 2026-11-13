{{--
    Columns over time (one or more series on ONE axis). Marks ≤24px wide, 4px rounded top,
    square on the baseline, 2px gap between grouped columns. Hover or keyboard focus on a month
    shows its values; the same figures are in the table below.

    series: list of ['name' => string, 'color' => css colour, 'values' => list<float|null>]
--}}
@props(['labels', 'series', 'unit' => 'm3', 'height' => 200, 'caption', 'highlight' => null, 'labelHeading' => 'Month'])

@php
    use App\Support\ChartScale;
    $count = count($labels);
    $values = collect($series)->flatMap(fn ($s) => $s['values'])->filter(fn ($v) => $v !== null);
    // Negative values (non-revenue water when more was billed than pumped) hang below a zero line; with
    // none, the axis starts at 0 as before.
    $high = max(0.0, (float) ($values->max() ?? 0));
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
        <div class="relative w-12 shrink-0 text-right text-[11px] tabular-nums text-zinc-500" style="height: {{ $height }}px" aria-hidden="true">
            @foreach ($axis['ticks'] as $tick)
                <span class="absolute right-0 translate-y-1/2" style="bottom: {{ $pct($tick) }}%">{{ ChartScale::tick($tick, $unit) }}</span>
            @endforeach
        </div>

        <div class="min-w-0 flex-1">
            <div class="relative border-b border-[#c3cad5]" style="height: {{ $height }}px">
                @foreach ($axis['ticks'] as $tick)
                    @if ($tick != $axisMin)
                        <div class="absolute inset-x-0 border-t border-[#e9edf3]" style="bottom: {{ $pct($tick) }}%" aria-hidden="true"></div>
                    @endif
                @endforeach

                <div class="absolute inset-0 flex">
                    @foreach ($labels as $i => $label)
                        @php
                            $summary = $label.': '.collect($series)->map(fn ($s) => $s['name'].' '.ChartScale::format($s['values'][$i], $unit))->join(', ');
                        @endphp
                        <div class="relative flex h-full flex-1 items-end justify-center gap-[2px] rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-teal-700 {{ $highlight === $i ? 'bg-zinc-100/70' : '' }}"
                             tabindex="0" role="img" aria-label="{{ $summary }}"
                             x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null">
                            @foreach ($series as $s)
                                @php $v = $s['values'][$i]; $negative = $v !== null && $v < 0; @endphp
                                <div class="relative {{ $negative ? 'rounded-b-[4px]' : 'rounded-t-[4px]' }}" style="width: {{ $barWidth }}; height: {{ $v === null ? 0 : abs($pct($v) - $zero) }}%; bottom: {{ $negative ? $pct($v) : $zero }}%; background: {{ $s['color'] }}"></div>
                            @endforeach

                            <div x-show="tip === {{ $i }}" x-cloak
                                 class="pointer-events-none absolute bottom-full z-20 mb-2 w-max max-w-[16rem] rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs shadow-lg"
                                 style="{{ $i < $count / 2 ? 'left: 0' : 'right: 0' }}">
                                <div class="mb-1 font-semibold text-zinc-900">{{ $label }}</div>
                                @foreach ($series as $s)
                                    <div class="flex items-center justify-between gap-4">
                                        <span class="flex items-center gap-1.5 text-zinc-600"><span class="size-2 rounded-sm" style="background: {{ $s['color'] }}"></span>{{ $s['name'] }}</span>
                                        <span class="font-medium tabular-nums text-zinc-900">{{ ChartScale::format($s['values'][$i], $unit) }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="mt-1.5 flex text-[11px] text-zinc-500" aria-hidden="true">
                @foreach ($labels as $i => $label)
                    <span @class(['flex-1 truncate text-center', 'font-semibold text-zinc-900' => $highlight === $i])>{{ $label }}</span>
                @endforeach
            </div>
        </div>
    </div>

    <x-chart.table :caption="$caption" :labels="$labels" :series="$series" :unit="$unit" :label-heading="$labelHeading" />
</figure>
