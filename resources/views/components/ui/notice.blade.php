{{-- An inline result message, announced to screen readers. --}}
@props(['variant' => 'success'])

@php
    $styles = [
        'success' => 'border-green-200 bg-green-50 text-green-900',
        'error' => 'border-red-200 bg-red-50 text-red-900',
        'warning' => 'border-amber-200 bg-amber-50 text-amber-900',
        'info' => 'border-blue-200 bg-blue-50 text-blue-900',
    ][$variant] ?? '';
@endphp

<div role="{{ $variant === 'error' ? 'alert' : 'status' }}" {{ $attributes->class("flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-3 text-sm $styles") }}>
    <div class="min-w-0">{{ $slot }}</div>
    @isset($actions)
        <div class="flex flex-wrap gap-2">{{ $actions }}</div>
    @endisset
</div>
