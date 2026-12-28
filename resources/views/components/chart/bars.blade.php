{{--
    Ranked horizontal bars, one hue (comparing parts: largest first). Bars ≤24px thick with a 4px rounded end,
    square at the baseline, with the value and its share of the total in a column of their own. (The value used to sit
    at the tip, with room for it taken off every bar: a zone with a fifth of the largest's water was drawn as a sliver.) Every value is printed; hover or keyboard focus on a row
    also lightens it and shows the row's full figures, and the table twin is offered as well.

    rows: list of ['label' => string, 'value' => float, 'note' => string|null] (note: a second line under the label)
--}}
@props(['rows', 'color', 'unit' => 'm3', 'caption', 'name' => 'Value', 'labelHeading' => 'Item'])

@php
    use App\Support\ChartScale;
    $max = max(1, (float) collect($rows)->max('value'));
    $total = (float) collect($rows)->sum('value');
    $share = fn (float $value): ?string => $total > 0 ? number_format($value / $total * 100, 0).'%' : null;
@endphp

<figure {{ $attributes->class('space-y-3') }} x-data="{ tip: null }">
    @if (count($rows) === 0)
        <x-ui.empty title="No bills for this month yet.">Figures appear once the month's bills are issued.</x-ui.empty>
    @else
        <ul class="space-y-1">
            @foreach ($rows as $i => $row)
                <li class="relative grid grid-cols-[minmax(0,7rem)_minmax(0,1fr)_4.5rem] items-center gap-3 rounded-md px-1 py-1 outline-none transition-colors hover:bg-surface-muted/80 focus-visible:ring-2 focus-visible:ring-accent sm:grid-cols-[minmax(0,9rem)_minmax(0,1fr)_5rem]"
                    tabindex="0" aria-label="{{ $row['label'] }}: {{ ChartScale::format($row['value'], $unit) }}{{ ! empty($row['note']) ? ', '.$row['note'] : '' }}"
                    x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null">
                    <span class="min-w-0 text-sm text-zinc-700" aria-hidden="true">
                        <span class="block wrap-anywhere">{{ $row['label'] }}</span>
                        @if (! empty($row['note']))<span class="block text-xs text-zinc-500">{{ $row['note'] }}</span>@endif
                    </span>
                    <span class="block border-l border-line-strong" aria-hidden="true">
                        <span class="block h-5 rounded-r-[4px]" style="width: max(2px, {{ round($row['value'] / $max * 100, 2) }}%); background: {{ $color }}"></span>
                    </span>
                    <span class="text-right text-xs tabular-nums" aria-hidden="true">
                        <span class="block font-medium text-zinc-900">{{ ChartScale::html($row['value'], $unit) }}</span>
                        @if ($share($row['value']) !== null)<span class="block text-zinc-500">{{ $share($row['value']) }}</span>@endif
                    </span>
                    <div x-show="tip === {{ $i }}" x-effect="tip === {{ $i }} && window.keepTipOnScreen?.($el)" x-cloak class="pointer-events-none absolute bottom-full left-0 z-20 mb-1 w-max max-w-[16rem] rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs shadow-lg" aria-hidden="true">
                        <div class="mb-1 text-zinc-600">{{ $row['label'] }}</div>
                        <div class="font-semibold tabular-nums text-zinc-900">{{ ChartScale::html($row['value'], $unit) }}</div>
                        @if (! empty($row['note']))<div class="text-zinc-600">{{ $row['note'] }}</div>@endif
                    </div>
                </li>
            @endforeach
        </ul>
        <x-chart.table :caption="$caption" :labels="collect($rows)->pluck('label')->all()"
            :series="[['name' => $name, 'values' => collect($rows)->pluck('value')->all()]]" :unit="$unit" :label-heading="$labelHeading" />
    @endif
</figure>
