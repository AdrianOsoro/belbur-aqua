{{-- Data comes from App\Queries\AdminOverview via the dashboard route: this month, and today's work. --}}
@php
    use App\Support\BusinessDate;
    use App\Support\Decimal;

    $readingPercent = $readingsExpected > 0 ? (int) floor($readingsDone * 100 / $readingsExpected) : 100;
    $today = BusinessDate::today();
@endphp

<div class="space-y-8">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Business overview</flux:heading>
            <flux:text class="mt-1.5">
                {{ $month->format('F Y') }} · billing month {{ $monthStatus === 'CLOSED' ? 'closed' : 'open' }}
                · {{ number_format($activeCustomers) }} active customers
            </flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button icon="clipboard-document-check" :href="route('readings.record')" wire:navigate>Record reading</flux:button>
            <flux:button variant="primary" icon="banknotes" :href="route('admin.payments.record')" wire:navigate>Record payment</flux:button>
        </div>
    </div>

    {{-- Everything waiting on the administrator, most urgent first. --}}
    <section class="rounded-xl border border-zinc-200 bg-white" aria-labelledby="today-heading">
        <div class="flex items-center justify-between border-b border-zinc-100 px-4 py-3">
            <flux:heading level="2" id="today-heading" size="lg">Today</flux:heading>
            <span class="text-sm text-zinc-500">{{ $checklist === [] ? 'Nothing waiting' : count($checklist).' to do' }}</span>
        </div>
        @if (session('today'))
            <p role="status" class="border-b border-zinc-100 px-4 py-3 text-sm text-zinc-600">{{ session('today')['message'] }}</p>
        @endif
        @if ($checklist === [])
            {{-- Unread meters reach the list only near the end of the round, so say the round is still going
                 instead of calling readings up to date while the meters card below shows them unread. --}}
            <p class="px-4 py-4 text-sm text-zinc-600">
                @if ($readingsExpected > $readingsDone)
                    Nothing urgent. The {{ $month->format('F') }} reading round is under way:
                    {{ number_format($readingsExpected - $readingsDone) }} {{ $readingsExpected - $readingsDone === 1 ? 'meter' : 'meters' }}
                    to read by {{ \App\Support\ReadingRound::doneFrom($month)->format('j M') }}.
                @else
                    Nothing urgent. Every meter is read for {{ $month->format('F') }}.
                @endif
            </p>
        @else
            <ul class="divide-y divide-zinc-100">
                @foreach ($checklist as $item)
                    @php
                        $tone = ['red' => 'text-red-600', 'amber' => 'text-amber-600', 'green' => 'text-green-600', 'blue' => 'text-blue-600'][$item['tone']];
                    @endphp
                    <li class="text-sm">
                        @if ($item['rows'] === [])
                            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                <span class="flex items-start gap-2"><flux:icon :name="$item['icon']" variant="mini" class="mt-0.5 size-4 shrink-0 {{ $tone }}" /><span>{{ \App\Support\MaskedMoney::html($item['text']) }}</span></span>
                                <a href="{{ $item['url'] }}" wire:navigate class="font-medium text-accent hover:underline">{{ $item['action'] }}</a>
                            </div>
                        @else
                            {{-- Click to see exactly who: the most urgent records, each one click from being dealt with. --}}
                            <details class="group" @if ((session('today')['open'] ?? null) === $item['key']) open @endif>
                                <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-surface-subtle">
                                    <span class="flex items-start gap-2"><flux:icon :name="$item['icon']" variant="mini" class="mt-0.5 size-4 shrink-0 {{ $tone }}" /><span>{{ \App\Support\MaskedMoney::html($item['text']) }}</span></span>
                                    <span class="flex items-center gap-1 font-medium text-accent"><span class="group-open:hidden">Show who</span><span class="hidden group-open:inline">Hide</span><flux:icon name="chevron-down" variant="micro" class="size-4 transition group-open:rotate-180" /></span>
                                </summary>
                                <ol class="mx-4 mb-3 divide-y divide-zinc-100 overflow-hidden rounded-lg border border-zinc-200">
                                    @foreach ($item['rows'] as $row)
                                        <li class="flex items-stretch">
                                            <a href="{{ $row['url'] }}" wire:navigate class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-2 px-3 py-2 hover:bg-accent-soft">
                                                <span class="min-w-0"><span class="font-medium text-zinc-900">{{ \App\Support\MaskedMoney::html($row['label']) }}</span><span class="block text-xs text-zinc-500">{{ \App\Support\MaskedMoney::html($row['detail']) }}</span></span>
                                                <flux:icon name="chevron-right" variant="micro" class="size-4 shrink-0 text-zinc-400" />
                                            </a>
                                            @isset($row['dismiss'])
                                                {{-- Dealt with: off this list for every administrator, still on Messages. --}}
                                                <form method="post" action="{{ $row['dismiss'] }}" class="flex shrink-0 items-center border-l border-zinc-100 px-2">
                                                    @csrf
                                                    <flux:button type="submit" size="sm" variant="ghost">Dismiss<span class="sr-only"> the text to {{ $row['label'] }}</span></flux:button>
                                                </form>
                                            @endisset
                                        </li>
                                    @endforeach
                                </ol>
                                <div class="px-4 pb-3 text-right"><a href="{{ $item['url'] }}" wire:navigate class="font-medium text-accent hover:underline">{{ $item['action'] }}</a></div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>


    {{-- This month at a glance: pictures first. Amounts sit under the eye button (hidden by default), and each card
         opens the page with the full figures. --}}
    @php
        $historyLabels = array_map(fn ($row) => $row['month']->format('M'), $history);
        // Every bill month whose bills are not all past due yet is still being paid: each is marked "so far".
        // (search() found only the first, so with several months not yet due the oldest was marked, not the latest.)
        $partialIndexes = collect($history)->filter(fn ($row) => Decimal::compare($row['billed'], '0') > 0 && ! $row['due'])->keys()->all();
        $latestShare = $latestBills['share'] ?? null;
        $recentOverdue = $overdueCount - $overdueLong;
        $cutoffDays = (int) config('billing.collections.disconnect_after_days', 30);
        $card = 'group block min-w-0 rounded-xl border border-line bg-white p-5 shadow-sm transition-shadow hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
        $initials = fn (string $name) => collect(preg_split('/\s+/', trim($name)) ?: [])->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
    @endphp
    <section aria-label="This month" class="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-12">
        {{-- Collections: the ring and the two amounts behind it. --}}
        <a href="{{ route('admin.reports.finance', ['tab' => 'collections']) }}" wire:navigate class="{{ $card }} lg:col-span-5">
            <span class="flex items-center justify-between gap-2">
                <span class="text-sm font-medium text-zinc-600">Collections</span>
                <flux:icon name="arrow-up-right" variant="micro" class="size-4 text-zinc-400 transition group-hover:text-accent" aria-hidden="true" />
            </span>
            <span class="mt-4 flex flex-wrap items-center gap-6">
                {{-- The latest bills and how much of them is paid: bills go out at the end of a month and are paid in
                     the next, so money received this month is shown beside them, not divided by them. --}}
                <x-chart.ring :percent="$latestShare" :caption="$latestBills === null ? 'no bills yet' : 'paid'"
                    :summary="$latestBills === null ? 'No bills issued yet' : number_format($latestShare ?? 0.0, 0).'% of '.$latestBills['month']->format('F').'\'s bills paid'.($latestBills['due'] ? '' : ' so far')" />
                <span class="min-w-0 flex-1 space-y-3">
                    @if ($latestBills)
                        <span class="block">
                            <span class="flex items-center gap-2 text-xs text-zinc-500"><span class="size-2 rounded-full bg-accent-soft ring-1 ring-accent-line" aria-hidden="true"></span>{{ $latestBills['month']->format('F') }} bills</span>
                            <x-ui.money :amount="$latestBills['billed']" whole class="mt-0.5 block text-xl font-semibold text-ink" />
                        </span>
                    @endif
                    <span class="block">
                        <span class="flex items-center gap-2 text-xs text-zinc-500"><span class="size-2 rounded-full bg-accent" aria-hidden="true"></span>Collected in {{ ($calendarMonth ?? $month)->format('F') }}</span>
                        <x-ui.money :amount="$collected" whole class="mt-0.5 block text-xl font-semibold text-ink" />
                    </span>
                </span>
            </span>
            @if ($previousBills && $previousBills['share'] !== null)
                <span class="mt-4 inline-flex items-center gap-1 rounded-full bg-surface-muted px-2.5 py-1 text-xs font-medium text-zinc-700">
                    {{ $previousBills['month']->format('F') }} bills: {{ number_format($previousBills['share'], 0) }}% paid{{ $previousBills['due'] ? '' : ' so far' }}
                </span>
            @endif
        </a>

        {{-- Six bill months: what was billed and how much of it is paid so far. --}}
        <a href="{{ route('admin.reports.finance', ['tab' => 'collections']) }}" wire:navigate class="{{ $card }} lg:col-span-7">
            <span class="flex items-center justify-between gap-2">
                <span class="text-sm font-medium text-zinc-600">Bills and how much is paid, last 6 months</span>
                <flux:icon name="arrow-up-right" variant="micro" class="size-4 text-zinc-400 transition group-hover:text-accent" aria-hidden="true" />
            </span>
            <x-chart.mini-columns class="mt-4" :labels="$historyLabels" :titles="array_map(fn ($row) => $row['month']->format('F Y').' bills', $history)" :first="array_map(fn ($row) => (float) $row['billed'], $history)" :second="array_map(fn ($row) => (float) $row['paid'], $history)"
                :partial="$partialIndexes" first-name="Billed" second-name="Paid so far (% of that month's bills)" :first-color="\App\Support\ChartColours::BILLED" :second-color="\App\Support\ChartColours::MONEY_IN"
                :notes="array_map(fn ($row) => $row['share'] !== null ? number_format($row['share'], 0).'%' : null, $history)"
                :summary="'Share of each month\'s bills paid: '.collect($history)->map(fn ($row) => $row['month']->format('F').' '.($row['share'] !== null ? number_format($row['share'], 0).'%'.($row['due'] ? '' : ' so far') : 'no bills'))->implode(', ')" />
            <x-ui.from-sheet class="mt-2" :from="$history[0]['month'] ?? null" />
        </a>

        {{-- Overdue customers: how many, and how many are past the disconnection point. Counts, not money. --}}
        <a href="{{ route('admin.customers.index', ['balance' => 'OWING', 'sort' => 'BALANCE_HIGH']) }}" wire:navigate class="{{ $card }} lg:col-span-6">
            <span class="flex items-center justify-between gap-2">
                <span class="text-sm font-medium text-zinc-600">Customers overdue</span>
                <flux:icon name="arrow-up-right" variant="micro" class="size-4 text-zinc-400 transition group-hover:text-accent" aria-hidden="true" />
            </span>
            <span class="mt-3 flex items-baseline gap-2">
                <span class="text-4xl font-semibold tracking-tight text-ink">{{ number_format($overdueCount) }}</span>
                <span class="text-sm text-zinc-500">{{ Str::plural('customer', $overdueCount) }} · {{ number_format($disconnected) }} disconnected</span>
            </span>
            @if ($overdueCount > 0)
                <span class="mt-4 flex h-3 w-full gap-1" role="img" aria-label="{{ $recentOverdue }} overdue under {{ $cutoffDays }} days, {{ $overdueLong }} overdue {{ $cutoffDays }} days or more">
                    @if ($recentOverdue > 0)<span class="h-full rounded-full bg-amber-400" style="flex: {{ $recentOverdue }} 1 0%"></span>@endif
                    @if ($overdueLong > 0)<span class="h-full rounded-full bg-red-600" style="flex: {{ $overdueLong }} 1 0%"></span>@endif
                </span>
                <span class="mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-sm text-zinc-600">
                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-amber-400" aria-hidden="true"></span>{{ number_format($recentOverdue) }} under {{ $cutoffDays }} days</span>
                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-red-600" aria-hidden="true"></span>{{ number_format($overdueLong) }} for {{ $cutoffDays }}+ days</span>
                    <span title="Water bills and balances past their due date; fees are on Financial reports, Aged debt">Overdue water <x-ui.money :amount="$overdueTotal" whole class="font-semibold text-ink" /></span>
                </span>
            @else
                <span class="mt-4 flex items-center gap-2 text-sm text-green-800"><flux:icon name="check-circle" variant="mini" class="size-5" aria-hidden="true" />No water bills are overdue.</span>
            @endif
        </a>

        {{-- The reading round. --}}
        <a href="{{ route('admin.billing.run') }}" wire:navigate class="{{ $card }} lg:col-span-6">
            <span class="flex items-center justify-between gap-2">
                <span class="text-sm font-medium text-zinc-600">Meters read for {{ $month->format('F') }}</span>
                <flux:icon name="arrow-up-right" variant="micro" class="size-4 text-zinc-400 transition group-hover:text-accent" aria-hidden="true" />
            </span>
            <span class="mt-3 flex items-baseline gap-2">
                <span class="text-4xl font-semibold tracking-tight text-ink">{{ number_format($readingsDone) }}</span>
                <span class="text-sm text-zinc-500">of {{ number_format($readingsExpected) }}</span>
                @if ($readingsExpected > 0)<span class="ml-auto text-sm font-semibold text-accent-strong">{{ $readingPercent }}%</span>@endif
            </span>
            {{-- No bar when nothing is expected: "0 of 0" drew a full bar and read as all done. --}}
            @if ($readingsExpected > 0)
                <span class="mt-4 block h-3 overflow-hidden rounded-full bg-accent-soft" role="progressbar" aria-label="Meters read" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $readingPercent }}">
                    <span class="block h-full rounded-full bg-accent" style="width: {{ $readingPercent }}%"></span>
                </span>
                <span class="mt-3 flex flex-wrap justify-between gap-x-4 gap-y-1 text-sm text-zinc-600">
                    <span>{{ $readingPercent }}% · {{ number_format($readingsExpected - $readingsDone) }} still to read</span>
                    @if ($estimatedBills > 0)<span class="font-medium text-amber-800">{{ number_format($estimatedBills) }} on ESTIMATED readings</span>@endif
                </span>
            @else
                <span class="mt-4 block text-sm text-zinc-600">No meters are on the reading round yet</span>
            @endif
        </a>
    </section>

    {{-- Today's work: three short lists, folded until opened, so the page stays short. Each heading says how many. --}}
    @php
        $stillToRead = max(0, $readingsExpected - $readingsDone);
        $listBox = 'group min-w-0 rounded-xl border border-line bg-white shadow-sm open:shadow-md';
        $listSummary = 'flex min-h-11 cursor-pointer list-none items-center gap-3 rounded-xl px-5 py-4 hover:bg-surface-subtle focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent [&::-webkit-details-marker]:hidden';
    @endphp
    <div class="grid grid-cols-[minmax(0,1fr)] items-start gap-4 xl:grid-cols-3">
        <details class="{{ $listBox }}">
            <summary class="{{ $listSummary }}">
                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-accent-soft text-accent-strong" aria-hidden="true"><flux:icon name="clipboard-document-check" variant="mini" class="size-5" /></span>
                <span class="min-w-0 flex-1">
                    <flux:heading level="2" id="to-read-heading" size="lg">Meters still to read</flux:heading>
                    <span class="block text-sm text-zinc-500">{{ $stillToRead === 0 ? 'All read for '.$month->format('F') : number_format($stillToRead).' for '.$month->format('F') }}</span>
                </span>
                @if ($stillToRead > 0)<span class="rounded-full bg-accent-soft px-2.5 py-0.5 text-sm font-semibold text-accent-strong">{{ number_format($stillToRead) }}</span>@endif
                <flux:icon name="chevron-down" variant="mini" class="size-5 shrink-0 text-zinc-400 transition group-open:rotate-180" aria-hidden="true" />
            </summary>
            <ul class="divide-y divide-zinc-100 border-t border-zinc-100 px-2 py-2">
                @forelse ($toRead as $connection)
                    <li class="flex items-center gap-3 rounded-lg px-3 py-2.5 hover:bg-surface-subtle">
                        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-surface-muted text-xs font-semibold text-ink" aria-hidden="true">{{ $initials($connection->customer_name) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium text-zinc-900">{{ $connection->customer_name }}</span>
                            <span class="block text-xs text-zinc-500">{{ $connection->connection_number }}@if ($connection->zone) · {{ $connection->zone }}@endif</span>
                        </span>
                        <flux:button size="sm" :href="route('readings.record', ['connection' => $connection->id])" wire:navigate>Read</flux:button>
                    </li>
                @empty
                    <li class="flex flex-col items-center gap-2 px-5 py-6 text-center">
                        <span class="grid size-11 place-items-center rounded-full bg-green-50 text-green-700" aria-hidden="true"><flux:icon name="check" variant="mini" class="size-6" /></span>
                        <span class="text-sm text-zinc-600">Every meter has been read for {{ $month->format('F') }}.</span>
                    </li>
                @endforelse
            </ul>
            <div class="border-t border-zinc-100 px-5 py-3 text-right"><a href="{{ route('admin.billing.run') }}" wire:navigate class="ba-touch-link text-sm font-medium text-accent hover:underline">See all</a></div>
        </details>

        <details class="{{ $listBox }}">
            <summary class="{{ $listSummary }}">
                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-amber-50 text-amber-700" aria-hidden="true"><flux:icon name="clock" variant="mini" class="size-5" /></span>
                <span class="min-w-0 flex-1">
                    <flux:heading level="2" id="overdue-heading" size="lg">Overdue accounts</flux:heading>
                    <span class="block text-sm text-zinc-500">{{ $overdueCount === 0 ? 'None overdue' : number_format($overdueCount).' '.Str::plural('customer', $overdueCount).', largest first' }}</span>
                </span>
                @if ($overdueCount > 0)<span class="rounded-full bg-amber-50 px-2.5 py-0.5 text-sm font-semibold text-amber-800">{{ number_format($overdueCount) }}</span>@endif
                <flux:icon name="chevron-down" variant="mini" class="size-5 shrink-0 text-zinc-400 transition group-open:rotate-180" aria-hidden="true" />
            </summary>
            <ul class="divide-y divide-zinc-100 border-t border-zinc-100 px-2 py-2">
                @forelse ($overdueAccounts as $account)
                    @php($days = (int) \Carbon\CarbonImmutable::parse($account->since, BusinessDate::timezone())->diffInDays($today))
                    <li>
                        <a href="{{ route('admin.billing.accounts.show', $account->id) }}" wire:navigate class="flex items-center gap-3 rounded-lg px-3 py-2.5 hover:bg-surface-subtle">
                            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-surface-muted text-xs font-semibold text-ink" aria-hidden="true">{{ $initials($account->name) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium text-zinc-900">{{ $account->name }}</span>
                                <span class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-zinc-500">
                                    {{ $account->customer_number }}
                                    <span @class(['rounded-full px-2 py-0.5 font-medium', 'bg-red-50 text-red-800' => $days >= $cutoffDays, 'bg-amber-50 text-amber-800' => $days < $cutoffDays])>{{ $days }} {{ Str::plural('day', $days) }} overdue</span>
                                </span>
                            </span>
                            <x-ui.money :amount="Decimal::normalize((string) $account->overdue)" whole class="text-sm font-semibold text-ink" />
                        </a>
                    </li>
                @empty
                    <li class="flex flex-col items-center gap-2 px-5 py-6 text-center">
                        <span class="grid size-11 place-items-center rounded-full bg-green-50 text-green-700" aria-hidden="true"><flux:icon name="check" variant="mini" class="size-6" /></span>
                        <span class="text-sm text-zinc-600">No water bills are overdue.</span>
                    </li>
                @endforelse
            </ul>
            <div class="border-t border-zinc-100 px-5 py-3 text-right"><a href="{{ route('admin.customers.index', ['balance' => 'OWING', 'sort' => 'BALANCE_HIGH']) }}" wire:navigate class="ba-touch-link text-sm font-medium text-accent hover:underline">All who owe</a></div>
        </details>

        @php($reconnectWaiting = $reconnections->count() + $pendingReconnections + $readyToReconnect)
        <details class="{{ $listBox }}">
            <summary class="{{ $listSummary }}">
                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-accent-soft text-accent-strong" aria-hidden="true"><flux:icon name="arrow-path" variant="mini" class="size-5" /></span>
                <span class="min-w-0 flex-1">
                    <flux:heading level="2" id="reconnect-heading" size="lg">Reconnections</flux:heading>
                    <span class="block text-sm text-zinc-500">{{ $reconnections->isEmpty() ? 'None waiting to be turned on' : $reconnections->count().' approved, water still off' }}</span>
                </span>
                @if ($reconnectWaiting > 0)<span class="rounded-full bg-accent-soft px-2.5 py-0.5 text-sm font-semibold text-accent-strong">{{ $reconnectWaiting }}</span>@endif
                <flux:icon name="chevron-down" variant="mini" class="size-5 shrink-0 text-zinc-400 transition group-open:rotate-180" aria-hidden="true" />
            </summary>
            <ul class="divide-y divide-zinc-100 border-t border-zinc-100 px-2 py-2">
                @forelse ($reconnections as $request)
                    <li class="flex items-center gap-3 rounded-lg px-3 py-2.5 hover:bg-surface-subtle">
                        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-surface-muted text-xs font-semibold text-ink" aria-hidden="true">{{ $initials($request->connection->customer->name) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium text-zinc-900">{{ $request->connection->customer->name }}</span>
                            <span class="block text-xs text-zinc-500">{{ $request->connection->connection_number }} · approved, water still off</span>
                        </span>
                        <flux:button size="sm" :href="route('admin.reconnections.index', ['connection' => $request->connection_id])" wire:navigate>Confirm</flux:button>
                    </li>
                @empty
                    <li class="flex flex-col items-center gap-2 px-5 py-6 text-center">
                        <span class="grid size-11 place-items-center rounded-full bg-green-50 text-green-700" aria-hidden="true"><flux:icon name="check" variant="mini" class="size-6" /></span>
                        <span class="text-sm text-zinc-600">None approved and waiting to be turned back on.</span>
                    </li>
                @endforelse
            </ul>
            {{-- The other two stages, so this list and the Today list tell one story. --}}
            <div class="space-y-1 border-t border-zinc-100 px-5 py-3 text-xs text-zinc-600">
                @if ($pendingReconnections > 0)
                    <p>{{ $pendingReconnections }} {{ Str::plural('request', $pendingReconnections) }} started, waiting for fee payment or approval.</p>
                @endif
                @if ($readyToReconnect > 0)
                    <p><a href="{{ route('admin.reconnections.index', ['show' => 'ready']) }}" wire:navigate class="underline">{{ $readyToReconnect }} paid up</a>, reconnection not started yet.</p>
                @endif
                <p class="text-right"><a href="{{ route('admin.reconnections.index') }}" wire:navigate class="ba-touch-link text-sm font-medium text-accent hover:underline">See all</a></p>
            </div>
        </details>
    </div>
</div>
