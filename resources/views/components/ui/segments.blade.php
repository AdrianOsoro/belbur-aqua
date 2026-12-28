{{--
    A row of choices that filter one list ("All due", "Not on field list yet"): one style on every page.
    Put x-ui.segment buttons inside; label names the group for screen readers.
--}}
@props(['label' => 'Show'])

<div role="group" aria-label="{{ $label }}" {{ $attributes->class('inline-flex max-w-full flex-wrap gap-1 rounded-lg border border-line bg-white p-1') }}>{{ $slot }}</div>
