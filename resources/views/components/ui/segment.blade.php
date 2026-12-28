{{-- One choice in x-ui.segments: on says whether it is chosen, count is how many rows it shows. --}}
@props(['on' => false, 'count' => null])

<button type="button" aria-pressed="{{ $on ? 'true' : 'false' }}" {{ $attributes->class(['ba-tap-button inline-flex items-center gap-1.5 rounded-md px-3 py-1 text-sm font-medium transition-colors', 'bg-accent text-white' => $on, 'text-zinc-600 hover:bg-surface-muted' => ! $on]) }}>{{ $slot }}@if ($count !== null) <span class="tabular-nums opacity-75">{{ number_format((int) $count) }}</span>@endif</button>
