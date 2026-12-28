{{--
    The administrator's home page, to take in at first glance: what needs doing, what is done, the
    money, the bills, who is late and the meters read. Nothing else goes here: the detail is one click away. Data: App\Queries\AdminOverview.
--}}
@php
    $card = 'relative min-w-0 rounded-xl border border-line bg-white p-4 sm:px-5';
    $line = 'flex min-h-11 w-full items-center gap-3.5 rounded-lg px-2.5 py-1.5 hover:bg-surface-subtle focus-visible:outline-2 focus-visible:outline-accent';
    $shown = 5;
    $justNow = now()->subMinutes(15);
    $latest = $history === [] ? null : $history[count($history) - 1];
    $days = (int) config('billing.collections.disconnect_after_days', 30);
    $recent = $overdue - $overdueLong;
    $toRead = $readingsExpected - $readingsDone;
    // Rounded down: 149 of 150 is not 100% read.
    $readPercent = $readingsExpected > 0 ? intdiv($readingsDone * 100, $readingsExpected) : 0;
@endphp

@push('page-heading')
    <flux:heading size="xl" level="1">Overview</flux:heading>
    <p class="text-sm whitespace-nowrap text-zinc-500"><span class="max-sm:hidden">{{ \App\Support\BusinessDate::today()->format('l j F') }}</span><span class="sm:hidden">{{ \App\Support\BusinessDate::today()->format('D j M') }}</span></p>
@endpush

@push('page-actions')
    <flux:button class="max-lg:hidden!" icon="clipboard-document-check" :href="route('readings.record')" wire:navigate>Record reading</flux:button>
    <flux:button class="max-lg:hidden!" variant="primary" icon="banknotes" :href="route('admin.payments.record')" wire:navigate>Record payment</flux:button>
@endpush

{{-- The boxes follow the width of the page itself (@container), so they fit with the menu open, at any zoom. --}}
<div class="@container space-y-4">
    {{-- On a phone or tablet the header has no room for these two. --}}
    <div class="grid grid-cols-2 gap-2.5 lg:hidden">
        <flux:button icon="clipboard-document-check" :href="route('readings.record')" wire:navigate>Record reading</flux:button>
        <flux:button variant="primary" icon="banknotes" :href="route('admin.payments.record')" wire:navigate>Record payment</flux:button>
    </div>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-4 @2xl:grid-cols-12">
        <section class="{{ $card }} @2xl:col-span-6 @3xl:col-span-7" aria-labelledby="today-heading">
            @include('partials.overview-card', ['id' => 'today-heading', 'title' => 'Needs you today', 'icon' => 'bell', 'tile' => 'bg-amber-100 text-amber-900'])
            @if (session('today'))<p role="status" class="mb-2 text-sm text-zinc-600">{{ session('today')['message'] }}</p>@endif
            @if ($checklist === [])
                <p class="flex min-h-11 items-center text-ink">Nothing needs you today.</p>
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

        <section class="{{ $card }} @2xl:col-span-6 @3xl:col-span-5" aria-labelledby="done-heading">
            @include('partials.overview-card', ['id' => 'done-heading', 'title' => 'Done for you', 'icon' => 'check', 'tile' => 'bg-green-100 text-green-800', 'note' => 'Latest'])
            @if ($done === [])
                <p class="flex min-h-11 items-center text-zinc-600">Nothing in the last week.</p>
            @else
                <ul class="-mx-2.5">
                    @foreach ($done as $item)
                        <li @class(['flex min-h-11 items-center gap-3 rounded-lg px-2.5 py-1.5 text-ink', 'bg-green-50' => $item['at']->gte($justNow)]) title="{{ $item['at']->timezone(\App\Support\BusinessDate::timezone())->format('H:i') }}">
                            <flux:icon name="check-circle" class="size-6 text-green-700" aria-hidden="true" /><span class="min-w-0 flex-1">{{ $item['text'] }}</span><span class="shrink-0 text-sm text-zinc-500">{{ $item['when'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- Bills go out at the end of a month and are paid in the next, so the ring is the latest bills, not this month's money. --}}
        <section class="{{ $card }} flex flex-col @2xl:col-span-6 @3xl:col-span-5" aria-labelledby="money-heading">
            @include('partials.overview-card', ['id' => 'money-heading', 'title' => 'Collections', 'icon' => 'banknotes', 'tile' => 'bg-accent-soft text-accent-strong', 'note' => $calendarMonth->format('F')])
            <div class="flex flex-1 items-center gap-3 py-2 min-[375px]:gap-4 @5xl:gap-8">
                <x-chart.ring :percent="$latest['share'] ?? null" class="size-28 min-[375px]:size-32 @5xl:size-40" :caption="$latest === null ? 'no bills yet' : 'of '.$latest['month']->format('M').' paid'"
                    :summary="$latest === null ? 'No bills yet' : number_format($latest['share'] ?? 0, 0).'% of '.$latest['month']->format('F').' bills paid'.($latest['due'] ? '' : ' so far')" />
                <dl class="min-w-0 flex-1 space-y-3">
                    @foreach ([['Money received', $collected, 'text-green-800', route('admin.money-flow')], ['Still owed', $owed, 'text-amber-800', route('admin.customers.index', ['balance' => 'OWING', 'sort' => 'BALANCE_HIGH'])]] as [$label, $amount, $colour, $url])
                        <div class="relative">
                            <dt class="text-zinc-600"><a href="{{ $url }}" wire:navigate class="after:absolute after:inset-0 hover:underline">{{ $label }}</a></dt>
                            <dd class="text-xl font-semibold whitespace-nowrap tabular-nums max-[374px]:text-base @5xl:text-2xl {{ $colour }}"><x-ui.money :amount="$amount" whole /></dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </section>

        <section class="{{ $card }} @2xl:col-span-6 @3xl:col-span-7" aria-labelledby="paid-heading">
            @include('partials.overview-card', ['id' => 'paid-heading', 'title' => 'How much of each bill is paid', 'icon' => 'chart-bar', 'tile' => 'bg-accent-soft text-accent-strong', 'url' => route('admin.reports.finance', ['tab' => 'collections'])])
            @if ($history === [])
                <p class="flex min-h-11 items-center text-zinc-600">No bills yet.</p>
            @else
                <x-chart.paid-columns :months="$history" />
                <x-ui.from-sheet class="sr-only" :from="$history[0]['month']" />
            @endif
        </section>

        <section class="{{ $card }} @2xl:col-span-6" aria-labelledby="overdue-heading">
            @include('partials.overview-card', ['id' => 'overdue-heading', 'title' => 'Customers overdue', 'icon' => 'clock', 'tile' => 'bg-red-100 text-red-800', 'whole' => true, 'url' => route('admin.customers.index', ['balance' => 'OWING', 'sort' => 'BALANCE_HIGH'])])
            <p class="flex flex-wrap items-baseline gap-x-2 text-zinc-600"><span class="text-2xl leading-none font-semibold text-ink">{{ number_format($overdue) }}</span>{{ Str::plural('customer', $overdue) }}<span class="ms-auto text-sm whitespace-nowrap">{{ number_format($disconnected) }} disconnected</span></p>
            @if ($overdue > 0)
                <div class="mt-3 flex h-3 gap-0.5 overflow-hidden rounded-full" aria-hidden="true">
                    @if ($recent > 0)<span class="bg-amber-400" style="flex: {{ $recent }} 1 0%"></span>@endif
                    @if ($overdueLong > 0)<span class="bg-red-600" style="flex: {{ $overdueLong }} 1 0%"></span>@endif
                </div>
                <p class="mt-2.5 flex flex-wrap gap-x-5 gap-y-1 text-sm text-zinc-600">
                    <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded-sm bg-amber-400" aria-hidden="true"></span>{{ number_format($recent) }} under {{ $days }} days</span>
                    <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded-sm bg-red-600" aria-hidden="true"></span>{{ number_format($overdueLong) }} for {{ $days }} days or more</span>
                </p>
            @else
                <p class="mt-2.5 text-sm text-green-800">No water bills are overdue.</p>
            @endif
        </section>

        <section class="{{ $card }} @2xl:col-span-6" aria-labelledby="read-heading">
            @include('partials.overview-card', ['id' => 'read-heading', 'title' => 'Meters read', 'icon' => 'clipboard-document-check', 'tile' => 'bg-sky-100 text-sky-800', 'note' => $month->format('F'), 'whole' => true, 'url' => route('admin.billing.run')])
            @if ($readingsExpected > 0)
                <p class="flex items-baseline gap-2 text-zinc-600"><span class="text-2xl leading-none font-semibold text-ink">{{ number_format($readingsDone) }}</span>of {{ number_format($readingsExpected) }}<span class="ms-auto font-semibold text-accent-strong">{{ $readPercent }}%</span></p>
                <flux:progress :value="$readPercent" class="mt-3 h-3 bg-accent-soft" aria-labelledby="read-heading" />
                <p class="mt-2.5 text-sm text-zinc-600">{{ $toRead === 0 ? 'All read' : number_format($toRead).' still to read' }}@if ($metersOff > 0). {{ $metersOff === 1 ? '1 disconnected meter is' : number_format($metersOff).' disconnected meters are' }} not counted.@endif</p>
            @else
                <p class="text-zinc-600">No meters to read yet.</p>
            @endif
        </section>
    </div>
</div>
