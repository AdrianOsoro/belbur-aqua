{{-- One check on the Data health page: count, what is new, and how urgent. --}}
@php
    $check = $c['check'];
    $integrity = $check->audience() === \App\Health\Check::INTEGRITY;
    $tone = $integrity ? 'red' : ($check->severity() === \App\Health\Check::URGENT ? 'red' : 'amber');
@endphp
<button type="button" wire:key="health-check-{{ $key }}" wire:click="selectCheck('{{ $key }}')" aria-pressed="{{ $selectedKey === $key ? 'true' : 'false' }}"
    class="rounded-xl border p-4 text-left transition {{ $selectedKey === $key ? 'border-[var(--ba-accent)] ring-2 ring-[var(--ba-accent)]/30' : 'border-zinc-200 hover:border-zinc-300' }}">
    <div class="flex items-start justify-between gap-3">
        <span class="font-medium">{{ $check->label() }}</span>
        <span class="text-lg font-semibold tabular-nums">{{ number_format($c['open']) }}</span>
    </div>
    <div class="mt-2 flex flex-wrap gap-2">
        @if ($c['error'])
            <flux:badge size="sm" color="zinc">Could not run</flux:badge>
        @elseif ($integrity)
            <flux:badge size="sm" color="red">Software fault</flux:badge>
        @else
            <flux:badge size="sm" :color="$tone">{{ $check->severity() === \App\Health\Check::URGENT ? 'Urgent' : 'Review' }}</flux:badge>
        @endif
        @if ($c['new'] > 0)
            <flux:badge size="sm" color="sky">{{ number_format($c['new']) }} new</flux:badge>
        @endif
    </div>
</button>
