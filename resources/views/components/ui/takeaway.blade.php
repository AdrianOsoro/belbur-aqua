{{--
    The one thing a chart section says, in a sentence, led by its period and unit ("October 2026 · m³"), so a
    reader gets the point before reading the chart. Goes under the section heading.
--}}
@props(['period', 'unit' => null])

<p {{ $attributes->class('mt-2 flex flex-wrap items-baseline gap-x-2 gap-y-1 text-sm') }}>
    <span class="rounded-md bg-surface-subtle px-2 py-0.5 text-xs font-medium text-zinc-600">{{ $period }}@if ($unit) · {{ $unit }} @endif</span>
    <span class="font-semibold text-ink">{{ $slot }}</span>
</p>
