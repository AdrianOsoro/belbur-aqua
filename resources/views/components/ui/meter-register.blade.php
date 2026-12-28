{{--
    A meter reading drawn like the meter's own window: black rollers for whole m³, red rollers for the fraction,
    so the number on screen can be checked against the dial digit by digit (a 10× typo was once billed).
    The number itself is also given as text for screen readers, search and tests.

    Static:  <x-ui.meter-register :value="$reading" />
    Aligned: :align-with="$other" pads both to the same width, so two registers line up digit for digit.
    Live:    live="value" draws an Alpine expression from the surrounding x-data as it changes; align-with
             still applies, or live-align-with="otherExpression" to line up with another live value. Needs window.belburRegister (resources/js/app.js), which follows cells() below.
    Decimals: :decimals="1" always draws at least that many red rollers, so a whole number is seen to be one
             (24154 on the borehole was taken for 241.54).
    Sizes:   sm, md (default), lg.
--}}
@props(['value' => null, 'alignWith' => null, 'live' => null, 'liveAlignWith' => null, 'size' => 'md', 'decimals' => 0])

@php
    // Digits of a reading: [whole, fraction], with trailing zeros of the fraction dropped (as Decimal::quantity).
    $split = function ($reading): ?array {
        if ($reading === null || trim((string) $reading) === '' || ! is_numeric(str_replace(',', '', (string) $reading))) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', \App\Support\Decimal::normalize(str_replace(',', '', (string) $reading), 4)), 2, '');

        return [ltrim($whole, '-'), rtrim($fraction, '0')];
    };
    $mine = $split($value);
    $other = $split($alignWith);
    $wholeWidth = max(5, strlen($mine[0] ?? ''), strlen($other[0] ?? ''));
    $fractionWidth = max((int) $decimals, strlen($mine[1] ?? ''), strlen($other[1] ?? ''));
    $sizeClass = ['sm' => 'meter-register--sm', 'lg' => 'meter-register--lg'][$size] ?? '';
@endphp

@if ($live !== null)
    <span {{ $attributes->class("meter-register $sizeClass") }}
        x-data="{ get register() { return window.belburRegister({{ $live }}, {{ $liveAlignWith ?? \Illuminate\Support\Js::from($alignWith !== null ? (string) $alignWith : null) }}, {{ (int) $decimals }}) } }"
        x-show="register.cells.length > 0">
        <template x-for="(cell, index) in register.cells" :key="index">
            <span x-bind:class="cell.point ? 'meter-register__point' : ['meter-register__cell', cell.fraction ? 'meter-register__cell--fraction' : '', cell.pad ? 'meter-register__cell--pad' : '']" x-text="cell.point ? '.' : cell.digit" aria-hidden="true"></span>
        </template>
        <span class="sr-only" x-text="register.text + ' cubic metres'"></span>
    </span>
@elseif ($mine !== null)
    <span {{ $attributes->class("meter-register $sizeClass") }}>
        @php($whole = str_pad($mine[0], $wholeWidth, '0', STR_PAD_LEFT))
        @php($padding = $wholeWidth - strlen($mine[0]))
        @foreach (str_split($whole) as $index => $digit)
            <span @class(['meter-register__cell', 'meter-register__cell--pad' => $index < $padding]) aria-hidden="true">{{ $digit }}</span>
        @endforeach
        @if ($fractionWidth > 0)
            <span class="meter-register__point" aria-hidden="true">.</span>
            @foreach (str_split(str_pad($mine[1], $fractionWidth, '0')) as $digit)
                <span class="meter-register__cell meter-register__cell--fraction" aria-hidden="true">{{ $digit }}</span>
            @endforeach
        @endif
        <span class="sr-only">{{ \App\Support\Decimal::quantity(str_replace(',', '', (string) $value)) }} cubic metres</span>
    </span>
@else
    <span {{ $attributes->class('text-zinc-500') }}>—</span>
@endif
