{{-- One thing waiting: its number (or icon), what it is in a few words, and the word that opens it. --}}
@php
    $tone = ['red' => 'bg-red-100 text-red-800', 'amber' => 'bg-amber-100 text-amber-900'][$item['tone']] ?? 'bg-accent-soft text-accent-strong';
@endphp
<span class="grid h-6 min-w-9 shrink-0 place-items-center rounded-md px-1.5 text-xs font-semibold tabular-nums {{ $tone }}">@if ($item['count'] !== null){{ number_format($item['count']) }}@else<flux:icon :name="$item['icon']" variant="mini" class="size-4" aria-hidden="true" />@endif</span>
<span class="min-w-0 flex-1 leading-snug text-ink">{{ $item['short'] }}</span>
<span class="shrink-0 text-sm font-medium text-accent">{{ $item['verb'] }}</span>
