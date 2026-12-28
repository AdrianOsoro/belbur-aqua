<?php

use App\Models\Customer;
use App\Queries\CustomerTimeline;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** The first tab of a customer's page: water use over the year and one timeline of everything. */
new class extends Component
{
    #[Locked]
    public int $customerId;

    public int $limit = 25;

    /** Narrow the timeline to one kind of event, or '' for everything. */
    public string $kind = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function more(): void
    {
        $this->limit = min($this->limit + 25, 300);
    }

    #[On('customer-notes-changed')]
    #[On('account-adjustment-recorded')]
    #[On('customer-message-sent')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function with(CustomerTimeline $timeline): array
    {
        $customer = Customer::query()->findOrFail($this->customerId);
        $events = $timeline->for($customer, $this->kind === '' ? $this->limit : 300);
        $filtered = $this->kind === '' ? $events : $events->where('kind', $this->kind)->take($this->limit)->values();
        $use = $timeline->monthlyUse($customer);
        $billed = array_values(array_filter($use, fn ($month) => $month['billed']));

        return [
            'events' => $filtered,
            'hasMore' => $events->count() >= ($this->kind === '' ? $this->limit : 300) || ($this->kind !== '' && $events->where('kind', $this->kind)->count() > $this->limit),
            'use' => $use,
            'peak' => max(1, ...array_map(fn ($month) => $month['consumption'], $use)),
            'average' => $billed === [] ? 0 : array_sum(array_column($billed, 'consumption')) / count($billed),
            'kinds' => ['' => 'Everything', 'bill' => 'Bills', 'payment' => 'Payments', 'reading' => 'Readings', 'message' => 'Texts', 'note' => 'Notes', 'job' => 'Jobs', 'adjustment' => 'Adjustments', 'change' => 'Changes'],
        ];
    }
};
?>

@php $hatched = 'repeating-linear-gradient(45deg, var(--color-amber-400) 0 4px, var(--color-amber-200) 4px 7px)'; @endphp

<div class="space-y-5">
    {{-- Twelve months of water use: estimated months are hatched so they are never mistaken for a real reading. --}}
    <section class="ba-card p-4" aria-labelledby="use-heading">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 id="use-heading" class="text-sm font-semibold text-zinc-900">Water use, last 12 months</h3>
            <p class="text-xs text-zinc-500">
                @if ($average > 0)Average {{ number_format($average, 1) }} m³ a billed month @else No bills in this period @endif
                <span class="ml-2 inline-flex items-center gap-1"><span class="inline-block size-2.5 rounded-sm bg-accent"></span> Read</span>
                <span class="ml-2 inline-flex items-center gap-1"><span class="inline-block size-2.5 rounded-sm" style="background: {{ $hatched }}"></span> Estimated</span>
            </p>
        </div>
        <ol class="mt-4 grid h-36 grid-cols-12 items-end gap-1.5" aria-label="Cubic metres billed each month" x-data="{ tip: null }">
            @foreach ($use as $month)
                @php $height = $month['consumption'] > 0 ? round($month['consumption'] / $peak * 100, 2) : 0; @endphp
                {{-- Every bar is a share of the same height, the room under the number: the tallest used to be squeezed by its own
                     number, so a month of heavy use looked closer to an ordinary one than it was. --}}
                {{-- A month with no bill (before the first one, or not read) says so: it showed as "0.0 m³", as if no water was used. --}}
                @php $useText = $month['billed'] ? \App\Support\Decimal::quantity((string) $month['consumption']).' m³'.($month['estimated'] ? ' (estimated)' : '') : 'no bill'; @endphp
                <li class="relative flex h-full flex-col items-center justify-end gap-1 rounded-sm hover:bg-surface-muted/80" x-on:mouseenter="tip = {{ $loop->index }}" x-on:mouseleave="tip = null">
                    <span x-show="tip === {{ $loop->index }}" x-effect="tip === {{ $loop->index }} && window.keepTipOnScreen?.($el)" x-cloak class="pointer-events-none absolute bottom-full z-20 mb-1 w-max rounded-lg border border-line bg-white px-3 py-2 text-xs shadow-lg" style="{{ $loop->index < 6 ? 'left: 0' : 'right: 0' }}" aria-hidden="true">
                        <span class="block text-zinc-600">{{ $month['month']->format('F Y') }}</span>
                        <span class="block font-semibold tabular-nums text-zinc-900">{{ $useText }}</span>
                        @if ($month['billed'] && $average > 0)<span class="block text-zinc-600">{{ str_replace(' than average', ' than the average', \App\Support\ChartScale::change((float) $month['consumption'], (float) $average, 'm3', 'average') ?? '') }}</span>@endif
                    </span>
                    <span class="text-xs tabular-nums text-zinc-600">{{ $month['consumption'] > 0 ? rtrim(rtrim(number_format($month['consumption'], 1), '0'), '.') : '' }}</span>
                    <span @class(['w-full shrink-0 rounded-t', 'bg-accent' => $month['billed'] && ! $month['estimated'], 'bg-surface-muted' => $height === 0, 'opacity-0' => ! $month['billed']])
                        style="height: max(2px, calc((100% - 1.25rem) * {{ $height / 100 }}));{{ $month['estimated'] ? ' background: '.$hatched : '' }}"></span>
                    <span class="sr-only">{{ $month['month']->format('F Y') }}: {{ $month['billed'] ? \App\Support\Decimal::quantity((string) $month['consumption']).' cubic metres'.($month['estimated'] ? ', estimated' : '') : 'no bill' }}</span>
                </li>
            @endforeach
        </ol>
        <div class="mt-1 grid grid-cols-12 gap-1.5 text-center text-xs text-zinc-600" aria-hidden="true">
            @foreach ($use as $month)<span>{{ $month['month']->format('M') }}</span>@endforeach
        </div>
    </section>

    <section class="ba-card p-4" aria-labelledby="timeline-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h3 id="timeline-heading" class="text-sm font-semibold text-zinc-900">Timeline</h3>
            <div class="flex flex-wrap gap-1" role="group" aria-label="Show in timeline">
                @foreach ($kinds as $value => $label)
                    <button type="button" wire:click="$set('kind', '{{ $value }}')" aria-pressed="{{ $kind === $value ? 'true' : 'false' }}"
                        @class(['rounded-full px-2.5 py-0.5 text-xs font-medium transition', 'bg-accent text-white' => $kind === $value, 'bg-surface-muted text-zinc-700 hover:bg-line' => $kind !== $value])>{{ $label }}</button>
                @endforeach
            </div>
        </div>

        @php
            $tones = [
                'blue' => 'bg-blue-50 text-blue-700', 'green' => 'bg-green-50 text-green-700', 'amber' => 'bg-amber-50 text-amber-700',
                'zinc' => 'bg-surface-muted text-zinc-600', 'violet' => 'bg-violet-50 text-violet-700', 'sky' => 'bg-sky-50 text-sky-700',
                'red' => 'bg-red-50 text-red-700', 'yellow' => 'bg-yellow-50 text-yellow-700',
            ];
            $lastDay = null;
        @endphp
        <ol class="mt-4 space-y-1" wire:loading.class="opacity-60" wire:target="kind,more">
            @forelse ($events as $event)
                @if ($lastDay !== $event['at']->format('Y-m-d'))
                    @php $lastDay = $event['at']->format('Y-m-d'); @endphp
                    <li class="pb-1 pt-3 text-xs font-semibold text-zinc-500 first:pt-0">{{ $event['at']->isToday() ? 'Today' : ($event['at']->isYesterday() ? 'Yesterday' : $event['at']->format('j F Y')) }}</li>
                @endif
                <li wire:key="{{ $event['key'] }}" class="flex gap-3 rounded-lg px-2 py-2 hover:bg-surface-subtle">
                    <span class="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full {{ $tones[$event['tone']] ?? $tones['zinc'] }}">
                        <flux:icon :name="$event['icon']" variant="micro" class="size-4" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <p class="text-sm font-medium text-zinc-900">{{ \App\Support\MaskedMoney::html((string) $event['title']) }}</p>
                            @if ($event['amount'] !== null)
                                <span @class(['text-sm font-semibold tabular-nums', 'text-green-700' => $event['kind'] === 'payment', 'text-zinc-900' => $event['kind'] !== 'payment'])>
                                    {{ $event['kind'] === 'payment' ? '−' : '' }}<x-ui.money :amount="$event['amount']" />
                                </span>
                            @endif
                        </div>
                        @if ($event['detail'])<p class="mt-0.5 break-words text-sm text-zinc-600">{{ \App\Support\MaskedMoney::html((string) $event['detail']) }}</p>@endif
                        {{-- (The Google Sheet has only the day.) --}}
                        @unless (str_starts_with($event['key'], 'sheet-'))<p class="mt-0.5 text-xs text-zinc-500">{{ $event['at']->format('H:i') }}@if ($event['by']) · {{ $event['by'] }}@endif</p>@endunless
                    </div>
                </li>
            @empty
                <li><x-ui.empty title="Nothing recorded yet">Bills, payments, readings and messages for this customer appear here.</x-ui.empty></li>
            @endforelse
        </ol>
        @if ($hasMore)
            <div class="mt-3 text-center"><flux:button size="sm" variant="ghost" wire:click="more">Show older</flux:button></div>
        @endif
    </section>
</div>
