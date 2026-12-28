{{--
    A list's search box with its other filters beside it. On a phone the filters fold behind one "Filters" button, so the
    list starts near the top; the button counts those in use. The Customers list folds its own the same way.

    id: for the button to name what it opens; active: how many filters are not at their usual setting
--}}
@props(['id', 'active' => 0])

<div {{ $attributes->class('flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end') }} x-data="{ filtersOpen: false }">
    <div class="flex min-w-0 items-end gap-2 sm:min-w-56 sm:flex-1">
        <div class="min-w-0 flex-1">{{ $search }}</div>
        <button type="button" class="ba-tap-button inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-line bg-white px-3 text-sm font-medium text-zinc-700 sm:hidden"
            x-on:click="filtersOpen = ! filtersOpen" x-bind:aria-expanded="filtersOpen" aria-controls="{{ $id }}">
            <flux:icon name="adjustments-horizontal" variant="mini" class="size-4" aria-hidden="true" />
            <span>Filters</span> @if ($active > 0)<span class="rounded-full bg-accent px-1.5 text-xs font-semibold text-white">{{ $active }}<span class="sr-only"> in use</span></span>@endif
        </button>
    </div>
    <div id="{{ $id }}" class="grid grid-cols-2 items-end gap-3 max-sm:[&_:is(select,input)]:w-full max-sm:[&>:has(input[type=date])]:col-span-2 sm:flex sm:flex-wrap" x-bind:class="filtersOpen ? '' : 'max-sm:hidden'">
        {{ $slot }}
    </div>
</div>
