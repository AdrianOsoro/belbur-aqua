{{--
    The administrator's home page, to take in at first glance: what needs doing, what is done, how the bills are being
    paid and four figures. Nothing else goes here: the detail is one click away. Data: App\Queries\AdminOverview.
--}}
@php
    $card = 'min-w-0 rounded-xl border border-line bg-white p-5 sm:p-6';
    $line = 'flex min-h-13 w-full items-center gap-3.5 rounded-lg px-2.5 py-1.5 hover:bg-surface-subtle focus-visible:outline-2 focus-visible:outline-accent';
    $shown = 5;
    $justNow = now()->subMinutes(15);
    $facts = [
        ['Money received', $collected, 'text-green-800', route('admin.money-flow')],
        ['Still owed', $owed, 'text-amber-800', route('admin.customers.index', ['balance' => 'OWING', 'sort' => 'BALANCE_HIGH'])],
        [$month->equalTo($calendarMonth) ? 'Meters to read' : $month->format('F').' meters to read', $toRead, 'text-ink', route('admin.billing.run')],
        ['Disconnected', $disconnected, 'text-ink', route('admin.reconnections.index')],
    ];
@endphp

@push('page-heading')
    <flux:heading size="xl" level="1">Overview</flux:heading>
    <p class="text-sm whitespace-nowrap text-zinc-500"><span class="max-sm:hidden">{{ \App\Support\BusinessDate::today()->format('l j F') }}</span><span class="sm:hidden">{{ \App\Support\BusinessDate::today()->format('D j M') }}</span></p>
@endpush

@push('page-actions')
    <flux:button class="max-lg:hidden!" icon="clipboard-document-check" :href="route('readings.record')" wire:navigate>Record reading</flux:button>
    <flux:button class="max-lg:hidden!" variant="primary" icon="banknotes" :href="route('admin.payments.record')" wire:navigate>Record payment</flux:button>
@endpush

<div class="space-y-5">
    {{-- On a phone or tablet the header has no room for these two. --}}
    <div class="grid grid-cols-2 gap-2.5 lg:hidden">
        <flux:button icon="clipboard-document-check" :href="route('readings.record')" wire:navigate>Record reading</flux:button>
        <flux:button variant="primary" icon="banknotes" :href="route('admin.payments.record')" wire:navigate>Record payment</flux:button>
    </div>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-5 xl:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]">
        <section class="{{ $card }}" aria-labelledby="today-heading">
            @include('partials.overview-card', ['id' => 'today-heading', 'title' => 'Needs you today', 'icon' => 'bell', 'tile' => 'bg-amber-100 text-amber-900'])
            @if (session('today'))<p role="status" class="mb-2 text-sm text-zinc-600">{{ session('today')['message'] }}</p>@endif
            @if ($checklist === [])
                <p class="flex min-h-13 items-center text-ink">Nothing needs you today.</p>
            @endif
            @foreach (array_chunk($checklist, $shown) as $part => $items)
                @if ($part === 1)
                    <details class="group/more">
                        <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1 px-1 font-semibold text-accent [&::-webkit-details-marker]:hidden"><span class="group-open/more:hidden">Show {{ count($checklist) - $shown }} more</span><span class="hidden group-open/more:inline">Show fewer</span></summary>
                @endif
                <ul class="-mx-2.5">
                    @foreach ($items as $item)
                        <li>
                            @if ($item['rows'] === [])
                                <a href="{{ $item['url'] }}" wire:navigate title="{{ $item['text'] }}" class="{{ $line }}">@include('partials.overview-task')</a>
                            @else
                                {{-- Failed texts are dealt with here: each can be dismissed. --}}
                                <details @if ((session('today')['open'] ?? null) === $item['key']) open @endif>
                                    <summary title="{{ $item['text'] }}" class="{{ $line }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">@include('partials.overview-task')</summary>
                                    <ul class="mx-2.5 mb-2 divide-y divide-surface-muted rounded-lg border border-line">
                                        @foreach ($item['rows'] as $row)
                                            <li class="flex items-center">
                                                <a href="{{ $row['url'] }}" wire:navigate class="min-w-0 flex-1 rounded-lg px-3 py-2 hover:bg-surface-subtle"><span class="font-medium text-ink">{{ $row['label'] }}</span><span class="block text-sm text-zinc-500">{{ $row['detail'] }}</span></a>
                                                @isset($row['dismiss'])
                                                    <form method="post" action="{{ $row['dismiss'] }}" class="shrink-0 px-2">
                                                        @csrf
                                                        <flux:button type="submit" size="sm" variant="ghost">Dismiss<span class="sr-only"> the text to {{ $row['label'] }}</span></flux:button>
                                                    </form>
                                                @endisset
                                            </li>
                                        @endforeach
                                    </ul>
                                    <a href="{{ $item['url'] }}" wire:navigate class="mx-2.5 mb-2 inline-flex min-h-11 items-center font-semibold text-accent hover:underline">All failed texts</a>
                                </details>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($part >= 1 && $loop->last)</details>@endif
            @endforeach
        </section>

        <section class="{{ $card }}" aria-labelledby="done-heading">
            @include('partials.overview-card', ['id' => 'done-heading', 'title' => 'Done for you', 'icon' => 'check', 'tile' => 'bg-green-100 text-green-800', 'note' => 'Today'])
            @if ($done === [])
                <p class="flex min-h-13 items-center text-zinc-600">Nothing yet today.</p>
            @else
                <ul class="-mx-2.5">
                    @foreach ($done as $item)
                        <li @class(['flex min-h-13 items-center gap-3 rounded-lg px-2.5 py-1.5 text-ink', 'bg-green-50' => $item['at']->gte($justNow)]) title="{{ $item['at']->timezone(\App\Support\BusinessDate::timezone())->format('H:i') }}">
                            <flux:icon name="check-circle" class="size-6 text-green-700" aria-hidden="true" />{{ $item['text'] }}
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="{{ $card }}" aria-labelledby="paid-heading">
            @include('partials.overview-card', ['id' => 'paid-heading', 'title' => 'How much of each bill is paid', 'icon' => 'chart-bar', 'tile' => 'bg-accent-soft text-accent-strong', 'url' => route('admin.reports.finance', ['tab' => 'collections'])])
            @if ($history === [])
                <p class="flex min-h-13 items-center text-zinc-600">No bills yet.</p>
            @else
                <x-chart.paid-columns :months="$history" />
                <x-ui.from-sheet class="sr-only" :from="$history[0]['month']" />
            @endif
        </section>

        <section class="{{ $card }} flex flex-col" aria-labelledby="month-heading">
            @include('partials.overview-card', ['id' => 'month-heading', 'title' => 'This month so far', 'icon' => 'calendar', 'tile' => 'bg-sky-100 text-sky-800', 'note' => $calendarMonth->format('F')])
            <dl class="grid flex-1 grid-cols-2 content-center gap-x-4 gap-y-6 py-2">
                @foreach ($facts as [$label, $value, $colour, $url])
                    <div class="relative min-w-0">
                        <dt class="text-zinc-600"><a href="{{ $url }}" wire:navigate class="after:absolute after:inset-0 hover:underline">{{ $label }}</a></dt>
                        <dd class="text-xl font-semibold tabular-nums max-[374px]:text-base sm:text-2xl {{ $colour }}">@if (is_string($value))<x-ui.money :amount="$value" whole />@else{{ number_format($value) }}@endif</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    </div>
</div>
