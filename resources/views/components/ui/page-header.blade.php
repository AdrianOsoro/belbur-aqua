{{-- Page title, one-line description and actions (primary action last). --}}
@props(['title', 'description' => null])

<div {{ $attributes->class('flex flex-wrap items-start justify-between gap-4') }}>
    <div class="min-w-0 flex-1 basis-80">
        <flux:heading size="xl" level="1">{{ $title }}</flux:heading>
        @if ($description)
            <flux:text class="mt-1.5 max-w-3xl text-pretty">{{ $description }}</flux:text>
        @endif
    </div>
    @isset($actions)
        <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
    @endisset
</div>
