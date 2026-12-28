{{--
    One share of a whole as a ring, with the percentage and a word in its middle ("72% of Nov paid"). The rest of the
    ring is what is not paid yet, in the pale colour of the columns beside it. Screen readers get the summary.

    Its size comes from the classes it is given (size-32).

    percent: float|null (null draws the empty track and a dash); summary: the sentence read out
--}}
@props(['percent', 'summary', 'caption' => null, 'color' => 'var(--color-accent)'])

@php
    $radius = 52;
    $circumference = 2 * M_PI * $radius;
    $filled = $percent === null ? 0 : max(0, min(100, $percent)) / 100 * $circumference;
@endphp

<span {{ $attributes->class('relative inline-grid shrink-0 place-items-center') }} role="img" aria-label="{{ $summary }}">
    <svg class="absolute inset-0 size-full -rotate-90" viewBox="0 0 120 120" aria-hidden="true">
        <circle cx="60" cy="60" r="{{ $radius }}" fill="none" style="stroke: var(--color-accent-line)" stroke-width="12" />
        @if ($filled > 0)
            <circle cx="60" cy="60" r="{{ $radius }}" fill="none" style="stroke: {{ $color }}" stroke-width="12"
                stroke-dasharray="{{ round($filled, 2) }} {{ round($circumference, 2) }}" />
        @endif
    </svg>
    <span class="relative text-center leading-none" aria-hidden="true">
        <span class="block text-2xl @5xl:text-3xl font-semibold tracking-tight text-ink">{{ $percent === null ? '—' : number_format($percent, 0).'%' }}</span>
        @if ($caption)<span class="mt-1 block text-xs font-normal text-zinc-500">{{ $caption }}</span>@endif
    </span>
</span>
