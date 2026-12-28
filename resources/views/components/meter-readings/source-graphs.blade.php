{{--
    One small graph for each source meter: the water it measured each month, oldest first. Each has its own scale: the
    borehole measures hundreds of times what the homestead does, so on one graph the homestead could not be seen.
    Every graph shows the same months, so they can be read across. Losses are on Water statistics.

    rows: the page's meters, each with 'meter', 'history' (month => ['volume' => m³ or null, 'months' => months it covers])
    months: the page's months (CarbonImmutable), newest first
--}}
@props(['rows', 'months', 'canManage' => false])

@php
    use App\Support\ChartScale;
    use App\Support\Decimal;
    $volume = fn (array $row, $month): ?float => isset($row['history'][$month->format('Y-m')]['volume']) ? (float) $row['history'][$month->format('Y-m')]['volume'] : null;
    $measured = collect($months)->reverse()->values()->filter(fn ($month) => $rows->contains(fn ($row) => $volume($row, $month) !== null));
    // From the first month any meter has water for to the last, with a gap for a month between that was not read.
    $shown = $measured->isEmpty() ? collect() : collect($months)->reverse()->filter(fn ($month) => $month->betweenIncluded($measured->first(), $measured->last()))->values();
@endphp

<section {{ $attributes->class('space-y-3') }} aria-labelledby="source-graphs">
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <flux:heading level="2" id="source-graphs" size="lg">Water through each meter</flux:heading>
        <p class="text-xs text-zinc-500">m³ a month. Each graph has its own scale.@if ($canManage) <a class="font-medium text-accent underline" href="{{ route('admin.reports.water') }}" wire:navigate>See losses</a>@endif</p>
    </div>
    <div class="grid gap-4 md:grid-cols-2">
        @foreach ($rows as $row)
            @php
                $values = $shown->map(fn ($month) => $volume($row, $month));
                $at = $values->filter(fn ($v) => $v !== null)->keys()->last();
                $before = $at > 0 ? $values[$at - 1] : null;
                $covers = fn (int $i): int => (int) ($row['history'][$shown[$i]->format('Y-m')]['months'] ?? 1);
                $titles = $shown->map(fn ($month, $i) => $month->format('F Y').($covers($i) > 1 ? ' ('.$covers($i).' months)' : ''))->all();
            @endphp
            <div class="min-w-0 rounded-xl border border-line bg-white p-4 shadow-sm" wire:key="graph-{{ $row['meter']->code }}">
                <h3 class="text-sm font-semibold text-zinc-900">{{ $row['meter']->name }}</h3>
                @if ($at === null)
                    <p class="mt-1 text-sm text-zinc-500">{{ $row['history'] === [] ? 'No readings yet.' : 'One reading so far. The graph starts with the next one.' }}</p>
                @else
                    <div class="mt-1 flex flex-wrap items-baseline gap-x-3">
                        <span class="text-2xl font-semibold text-zinc-900">{{ Decimal::quantity((string) $row['history'][$shown[$at]->format('Y-m')]['volume']) }} m³</span>
                        {{-- A share of next to nothing says little: 5.9 m³ after 0.1 is "5,800% more". --}}
                        <span class="text-xs text-zinc-500">{{ $titles[$at] }}@if ($before !== null && $before >= 1 && $covers($at) === 1 && $covers($at - 1) === 1) · {{ ChartScale::change($values[$at], $before, 'm3', $shown[$at - 1]->format('F')) }}@endif</span>
                    </div>
                    <x-chart.columns class="mt-3" :height="120" unit="m3" :labels="$shown->map(fn ($month) => $month->format('M'))->all()" :titles="$titles" :highlight="$at"
                        :caption="$row['meter']->name.': water measured each month (m³)'"
                        :series="[['name' => $row['meter']->name, 'color' => '#2a78d6', 'values' => $values->all()]]" />
                @endif
            </div>
        @endforeach
    </div>
</section>
