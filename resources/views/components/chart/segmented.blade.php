{{--
    One whole split into its parts, at a glance: the tall segmented bar (28px, 4px corners,
    2px surface gap between parts). Each part's share is printed on it where it fits; the legend
    lists names in the same order with their amounts; hover/focus gives every part's figures.

    parts: list of ['label' => string, 'value' => float, 'color' => css colour, 'ink' => '#fff'|'#0b0b0b']
--}}
@props(['parts', 'total', 'unit' => 'm3', 'caption'])

@php
    use App\Support\ChartScale;
    $parts = collect($parts)->filter(fn ($p) => $p['value'] > 0)->values();
@endphp

<figure {{ $attributes->class('space-y-3') }} x-data="{ tip: null }">
    <div class="relative flex h-7 w-full gap-[2px]" role="list" aria-label="{{ $caption }}">
        @foreach ($parts as $i => $part)
            @php $share = $total > 0 ? $part['value'] / $total * 100 : 0; @endphp
            <div class="relative flex h-full min-w-[3px] items-center overflow-visible rounded-[4px] px-2 outline-none focus-visible:ring-2 focus-visible:ring-teal-700 focus-visible:ring-offset-2"
                 style="flex: {{ max($share, 0.01) }} 1 0%; background: {{ $part['color'] }}"
                 role="listitem" tabindex="0" aria-label="{{ $part['label'] }}: {{ ChartScale::format($part['value'], $unit) }}, {{ number_format($share, 1) }}%"
                 x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null">
                @if ($share >= 9)
                    <span class="text-xs font-semibold" style="color: {{ $part['ink'] }}" aria-hidden="true">{{ number_format($share, 0) }}%</span>
                @endif
                <div x-show="tip === {{ $i }}" x-cloak class="pointer-events-none absolute bottom-full z-20 mb-2 w-max rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs shadow-lg" style="{{ $i < $parts->count() / 2 ? 'left: 0' : 'right: 0' }}">
                    <div class="font-semibold text-zinc-900">{{ $part['label'] }}</div>
                    <div class="tabular-nums text-zinc-700">{{ ChartScale::format($part['value'], $unit) }} · {{ number_format($share, 1) }}%</div>
                </div>
            </div>
        @endforeach
    </div>

    <ul class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2" aria-hidden="true">
        @foreach ($parts as $part)
            <li class="flex items-center justify-between gap-3">
                <span class="flex items-center gap-2 text-zinc-700"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $part['color'] }}"></span>{{ $part['label'] }}</span>
                <span class="tabular-nums text-zinc-900">{{ ChartScale::format($part['value'], $unit) }}</span>
            </li>
        @endforeach
    </ul>
</figure>
