{{--
    Two series over a few months as paired columns (billed against collected), with no amounts printed: the
    shape is the point, and the card opens the report with the figures. Pointing at a month shows its two amounts
    (mouse only: the whole card is one link, so a month cannot take the keyboard). Faint guide lines at a quarter, half and
    three quarters of the tallest column; each series in the colour it has on every chart (App\Support\ChartColours,
    passed as firstColor and secondColor; pale grey and the accent when not given); the month still
    running is lighter and its label says "so far". notes (optional) prints a short figure over each pair, such
    as the share collected ("93%"), which is not money. Screen readers get the summary.

    labels: short month labels; first/second: list<float> of the same length; partial: index, or list of indexes,
    of months still running ("so far"); several can be, such as bill months not yet due
--}}
@props(['labels', 'first', 'second', 'summary', 'partial' => null, 'notes' => null, 'firstName' => null, 'secondName' => null, 'firstColor' => 'var(--color-line-strong)', 'secondColor' => 'var(--color-accent)', 'titles' => null, 'unit' => 'kes'])

@php
    $max = max(1.0, (float) max([0, ...$first, ...$second]));
    $height = fn ($v) => round(max(0.0, (float) $v) / $max * 100, 2);
    $partials = is_array($partial) ? array_values($partial) : ($partial === null ? [] : [$partial]);
    $isPartial = fn (int $i) => in_array($i, $partials, true);
@endphp

<figure {{ $attributes->class('block') }} role="img" aria-label="{{ $summary }}" x-data="{ tip: null }">
    <div class="relative h-36" aria-hidden="true">
        @foreach ([25, 50, 75] as $line)
            <span class="absolute inset-x-0 border-t border-dashed border-surface-muted" style="bottom: {{ $line }}%"></span>
        @endforeach
        <span class="absolute inset-x-0 bottom-0 border-t border-line-strong"></span>
        <div class="relative flex h-full items-end gap-1">
            @foreach ($labels as $i => $label)
                <div class="relative flex h-full flex-1 flex-col items-center justify-end rounded-sm transition-colors hover:bg-surface-muted/80" x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null">
                    @if ($firstName && $secondName)
                        <div x-show="tip === {{ $i }}" x-effect="tip === {{ $i }} && window.keepTipOnScreen?.($el)" x-cloak class="pointer-events-none absolute bottom-full z-20 mb-1 w-max rounded-lg border border-line bg-white px-3 py-2 text-xs shadow-lg" style="{{ $i < count($labels) / 2 ? 'left: 0' : 'right: 0' }}">
                            <div class="mb-1 text-zinc-600">{{ $titles[$i] ?? $label }}</div>
                            @foreach ([[$firstName, $firstColor, $first[$i] ?? null], [$secondName, $secondColor, $second[$i] ?? null]] as [$name, $colour, $value])
                                <div class="flex items-center justify-between gap-4">
                                    <span class="flex items-center gap-1.5 text-zinc-600"><span class="h-0.5 w-3 rounded-full" style="background-color: {{ $colour }}"></span>{{ $name }}</span>
                                    <span class="font-semibold tabular-nums text-zinc-900">{{ \App\Support\ChartScale::html($value === null ? null : (float) $value, $unit) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @if ($notes && ($notes[$i] ?? null) !== null)
                        <span @class(['mb-1 text-xs tabular-nums', 'font-semibold text-accent-strong' => $isPartial($i), 'text-zinc-500' => ! $isPartial($i)])>{{ $notes[$i] }}</span>
                    @endif
                    <div class="flex w-full items-end justify-center gap-1" style="height: calc(100% - {{ $notes ? '1.25rem' : '0px' }})">
                        <span @class(['w-3 rounded-t-[5px] sm:w-3.5', 'opacity-55' => $isPartial($i)]) style="height: {{ $height($first[$i] ?? 0) }}%; background-color: {{ $firstColor }}"></span>
                        <span @class(['w-3 rounded-t-[5px] sm:w-3.5', 'opacity-55' => $isPartial($i)]) style="height: {{ $height($second[$i] ?? 0) }}%; background-color: {{ $secondColor }}"></span>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
    <div class="mt-2 flex gap-1 text-xs" aria-hidden="true">
        @foreach ($labels as $i => $label)
            <span @class(['flex-1 text-center', 'font-semibold text-ink' => $isPartial($i), 'text-zinc-500' => ! $isPartial($i)])>{{ $label }}@if ($isPartial($i))<span class="block font-normal text-zinc-500">so far</span>@endif</span>
        @endforeach
    </div>
    @if ($firstName && $secondName)
        <figcaption class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-zinc-600">
            <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background-color: {{ $firstColor }}" aria-hidden="true"></span>{{ $firstName }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background-color: {{ $secondColor }}" aria-hidden="true"></span>{{ $secondName }}</span>
        </figcaption>
    @endif
</figure>
