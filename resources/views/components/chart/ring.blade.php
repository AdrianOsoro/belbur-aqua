{{--
    One share of a whole as a ring, with the percentage and a word in its middle ("72% collected"). The arc
    has round ends on a pale track; values over 100% print as they are and the ring is simply full. It
    decorates a sentence printed beside it, so screen readers get the summary instead of the shape.

    percent: float|null (null draws the empty track and a dash); summary: the sentence read out
--}}
@props(['percent', 'summary', 'size' => 120, 'caption' => null, 'color' => 'var(--color-accent)'])

@php
    $radius = 52;
    $circumference = 2 * M_PI * $radius;
    $filled = $percent === null ? 0 : max(0, min(100, $percent)) / 100 * $circumference;
@endphp

<span {{ $attributes->class('relative inline-grid shrink-0 place-items-center') }} style="width: {{ $size }}px; height: {{ $size }}px" role="img" aria-label="{{ $summary }}">
    <svg class="absolute inset-0 size-full -rotate-90" viewBox="0 0 120 120" aria-hidden="true">
        <circle cx="60" cy="60" r="{{ $radius }}" fill="none" style="stroke: var(--color-accent-soft)" stroke-width="12" />
        @if ($filled > 0)
            <circle cx="60" cy="60" r="{{ $radius }}" fill="none" style="stroke: {{ $color }}" stroke-width="12" stroke-linecap="round"
                stroke-dasharray="{{ round($filled, 2) }} {{ round($circumference, 2) }}" />
        @endif
    </svg>
    <span class="relative text-center leading-none" aria-hidden="true">
        <span class="block text-[1.75rem] font-semibold tracking-tight text-ink">{{ $percent === null ? '—' : number_format($percent, 0).'%' }}</span>
        @if ($caption)<span class="mt-1 block text-xs font-normal text-zinc-500">{{ $caption }}</span>@endif
    </span>
</span>
