{{--
    Each month's bills as one column: the paid part dark, the rest pale, so its height is what was billed. The share
    paid is printed over it; "so far" when some of its bills are not due yet. Amounts are not printed: pointing at a
    month shows them, behind the eye button like any other. Screen readers get the shares as a sentence.

    months: list of ['month' => CarbonImmutable, 'billed' => string, 'paid' => string, 'share' => float|null, 'due' => bool]
--}}
@props(['months'])

@php
    $max = max(1.0, ...array_map(fn (array $m) => (float) $m['billed'], $months));
    $share = fn (array $m) => number_format($m['share'] ?? 0, 0).'%'.($m['due'] ? '' : ' so far');
@endphp

<figure {{ $attributes }}>
    <div role="img" aria-label="{{ 'Share of each month\'s bills paid: '.collect($months)->map(fn (array $m) => $m['month']->format('F').' '.$share($m))->implode(', ') }}">
    <div class="flex items-end gap-2" aria-hidden="true">
        @foreach ($months as $i => $m)
            <div class="group relative flex min-w-0 flex-1 flex-col items-center">
                <div class="flex h-36 w-full flex-col items-center justify-end">
                    <span class="mb-1.5 text-center text-sm leading-tight font-semibold text-ink">{{ $share($m) }}</span>
                    <span class="flex w-full max-w-12 @5xl:max-w-16 flex-col justify-end overflow-hidden rounded-t-md bg-accent-line" style="height: {{ round((float) $m['billed'] / $max * 75, 2) }}%">
                        <span class="block bg-accent" style="height: {{ min(100, max(0, $m['share'] ?? 0)) }}%"></span>
                    </span>
                </div>
                <span class="mt-2 text-sm text-zinc-500">{{ $m['month']->format('M') }}</span>
                <span class="pointer-events-none absolute bottom-full z-20 hidden w-max rounded-lg border border-line bg-white px-3 py-2 text-xs text-zinc-600 shadow-lg group-hover:block" style="{{ $i < count($months) / 2 ? 'left: 0' : 'right: 0' }}">
                    <span class="mb-1 block font-semibold text-ink">{{ $m['month']->format('F Y') }}</span>
                    <span class="flex justify-between gap-4">Billed <x-ui.money :amount="$m['billed']" whole class="font-semibold text-ink" /></span>
                    <span class="flex justify-between gap-4">Paid <x-ui.money :amount="$m['paid']" whole class="font-semibold text-ink" /></span>
                </span>
            </div>
        @endforeach
    </div>
    </div>
    <figcaption class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-sm text-zinc-500" aria-hidden="true">
        <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded-sm bg-accent"></span>Paid</span>
        <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded-sm bg-accent-line"></span>Not paid yet</span>
    </figcaption>
</figure>
