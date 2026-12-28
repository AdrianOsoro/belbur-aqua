{{--
    A number tile: a label, the figure (the slot) and an optional one-line hint.
    Give it wire:click (or any click handler) and :pressed to make it a filter button: it then renders as a
    <button> that announces whether it is on (aria-pressed) and lifts on hover. Without one it is static.
    tone colours the figure (danger, warning, success); highlight also tints the whole tile in that tone.
    size="lg" is for a page's headline figures (the dashboard); a footer slot holds extra lines or a progress bar.
    delta is a change against a named period ("12% more than September"); deltaTone says whether that change is
    good, bad or neutral, which sets its colour and arrow. The figure uses proportional digits (dataviz: tabular
    digits look loose at display sizes; they are for columns that must line up).
    Plain Tailwind on purpose, so it works in the admin, agent and sign-in layouts alike.
--}}
@props(['label', 'hint' => null, 'tone' => null, 'highlight' => false, 'pressed' => null, 'size' => 'md', 'delta' => null, 'deltaTone' => 'neutral', 'deltaUp' => null])

@php
    $interactive = $pressed !== null || $attributes->whereStartsWith(['wire:click', 'x-on:click', '@click', 'href'])->isNotEmpty();
    $figure = match ($tone) {
        'danger' => 'text-red-700',
        'warning' => 'text-amber-700',
        'success' => 'text-green-700',
        default => 'text-zinc-900',
    };
    $tint = $highlight ? match ($tone) {
        'danger' => 'border-red-300 bg-red-50',
        'warning' => 'border-amber-300 bg-amber-50',
        'success' => 'border-green-300 bg-green-50',
        default => 'border-line bg-white',
    } : 'border-line bg-white';
    $large = $size === 'lg';
    $classes = 'flex w-full min-w-0 flex-col rounded-xl border text-left shadow-sm '.($large ? 'p-5 ' : 'p-4 ').$tint;
    if ($interactive) {
        $classes .= ' min-h-11 transition-shadow hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
    }
    if ($pressed) {
        $classes .= ' ring-2 ring-accent/40';
    }
@endphp

@if ($interactive && ! $attributes->has('href'))
    <button type="button" @if ($pressed !== null) aria-pressed="{{ $pressed ? 'true' : 'false' }}" @endif {{ $attributes->class($classes) }}>
@elseif ($attributes->has('href'))
    <a {{ $attributes->class($classes) }}>
@else
    <div {{ $attributes->class($classes) }}>
@endif
        <span class="block text-sm text-zinc-500">{{ $label }}</span>
        {{-- An amount may break after "KES" when the tile is narrow: on a phone, two tiles to a row, "KES 49,272.00"
             ran past the tile's border. The figure itself never breaks. --}}
        <span @class(['block font-semibold [&_.whitespace-nowrap]:whitespace-normal', $figure, 'mt-2 text-2xl' => $large, 'mt-1 text-xl' => ! $large])>{{ $slot }}</span>
        @if ($delta)
            {{-- Arrow for the direction, colour for whether that is good: never colour alone. --}}
            <span @class(['mt-1 flex items-center gap-1 text-xs font-medium', 'text-green-700' => $deltaTone === 'good', 'text-red-700' => $deltaTone === 'bad', 'text-zinc-600' => ! in_array($deltaTone, ['good', 'bad'], true)])>
                @if ($deltaUp === true)<flux:icon.arrow-up-right variant="micro" class="size-3.5" aria-hidden="true" />@elseif ($deltaUp === false)<flux:icon.arrow-down-right variant="micro" class="size-3.5" aria-hidden="true" />@endif
                <span>{{ $delta }}</span>
            </span>
        @endif
        @if ($hint)
            <span @class(['block text-xs text-zinc-500', 'mt-2' => $large, 'mt-0.5' => ! $large])>{{ $hint }}</span>
        @endif
        @isset($footer)
            {{-- Its own line height: footer text is small, and inherited the figure's tall lines. --}}
            <span class="mt-2 block text-xs leading-snug">{{ $footer }}</span>
        @endisset
@if ($interactive && ! $attributes->has('href'))
    </button>
@elseif ($attributes->has('href'))
    </a>
@else
    </div>
@endif
