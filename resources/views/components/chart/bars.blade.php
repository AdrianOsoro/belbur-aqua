{{--
    Ranked horizontal bars, one hue (comparing parts: largest first). Bars ≤24px thick with a
    4px rounded end, square at the baseline; the value sits at the tip. Every value is printed,
    so no tooltip is needed; the table twin is still offered.

    rows: list of ['label' => string, 'value' => float, 'note' => string|null]
--}}
@props(['rows', 'color', 'unit' => 'm3', 'caption', 'name' => 'Value', 'labelHeading' => 'Item'])

@php
    use App\Support\ChartScale;
    $max = max(1, (float) collect($rows)->max('value'));
@endphp

<figure {{ $attributes->class('space-y-3') }}>
    @if (count($rows) === 0)
        <x-ui.empty title="No bills for this month yet.">Figures appear once the month's bills are issued.</x-ui.empty>
    @else
        <ul class="space-y-3">
            @foreach ($rows as $row)
                <li class="grid grid-cols-[minmax(0,7rem)_minmax(0,1fr)] items-center gap-3 sm:grid-cols-[minmax(0,9rem)_minmax(0,1fr)]">
                    <span class="min-w-0 text-sm text-zinc-700">
                        <span class="block truncate">{{ $row['label'] }}</span>
                        @if (! empty($row['note']))<span class="block text-xs text-zinc-500">{{ $row['note'] }}</span>@endif
                    </span>
                    <span class="flex min-w-0 items-center gap-2">
                        <span class="h-5 shrink-0 rounded-r-[4px]" style="width: max(2px, calc({{ $row['value'] / $max * 100 }}% - 5.5rem)); background: {{ $color }}" aria-hidden="true"></span>
                        <span class="shrink-0 text-xs font-medium tabular-nums text-zinc-900">{{ ChartScale::format($row['value'], $unit) }}</span>
                    </span>
                </li>
            @endforeach
        </ul>
        <x-chart.table :caption="$caption" :labels="collect($rows)->pluck('label')->all()"
            :series="[['name' => $name, 'values' => collect($rows)->pluck('value')->all()]]" :unit="$unit" :label-heading="$labelHeading" />
    @endif
</figure>
