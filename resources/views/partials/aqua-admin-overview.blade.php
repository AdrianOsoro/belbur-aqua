{{-- Data comes from App\Queries\AdminOverview via the dashboard route: this month, and today's work. --}}
@php
    use App\Support\BusinessDate;
    use App\Support\Decimal;

    $readingPercent = $readingsExpected > 0 ? (int) floor($readingsDone * 100 / $readingsExpected) : 100;
    $today = BusinessDate::today();
@endphp

<div class="space-y-6">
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
        @if ($checklist === [])
            <p class="px-4 py-4 text-sm text-zinc-600">Nothing needs you right now. Readings, payments and texts are up to date.</p>
        @else
            <ul class="divide-y divide-zinc-100">
                @foreach ($checklist as $item)
                    @php
                        $tone = ['red' => 'text-red-600', 'amber' => 'text-amber-600', 'green' => 'text-green-600', 'blue' => 'text-blue-600'][$item['tone']];
                    @endphp
                    <li class="text-sm">
                        @if ($item['rows'] === [])
                            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                <span class="flex items-start gap-2"><flux:icon :name="$item['icon']" variant="mini" class="mt-0.5 size-4 shrink-0 {{ $tone }}" /><span>{{ $item['text'] }}</span></span>
                                <a href="{{ $item['url'] }}" wire:navigate class="font-medium text-teal-700 hover:underline">{{ $item['action'] }}</a>
                            </div>
                        @else
                            {{-- Click to see exactly who: the most urgent records, each one click from being dealt with. --}}
                            <details class="group">
                                <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-zinc-50">
                                    <span class="flex items-start gap-2"><flux:icon :name="$item['icon']" variant="mini" class="mt-0.5 size-4 shrink-0 {{ $tone }}" /><span>{{ $item['text'] }}</span></span>
                                    <span class="flex items-center gap-1 font-medium text-teal-700"><span class="group-open:hidden">Show who</span><span class="hidden group-open:inline">Hide</span><flux:icon name="chevron-down" variant="micro" class="size-4 transition group-open:rotate-180" /></span>
                                </summary>
                                <ol class="mx-4 mb-3 divide-y divide-zinc-100 overflow-hidden rounded-lg border border-zinc-200">
                                    @foreach ($item['rows'] as $row)
                                        <li>
                                            <a href="{{ $row['url'] }}" wire:navigate class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 hover:bg-teal-50">
                                                <span class="min-w-0"><span class="font-medium text-zinc-900">{{ $row['label'] }}</span><span class="block text-xs text-zinc-500">{{ $row['detail'] }}</span></span>
                                                <flux:icon name="chevron-right" variant="micro" class="size-4 shrink-0 text-zinc-400" />
                                            </a>
                                        </li>
                                    @endforeach
                                </ol>
                                <div class="px-4 pb-3 text-right"><a href="{{ $item['url'] }}" wire:navigate class="font-medium text-teal-700 hover:underline">{{ $item['action'] }}</a></div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($health['integrityFailures'] > 0 || $health['openIssues'] > 0)
        <a href="{{ route('admin.reports.data-health') }}" wire:navigate @class([
            'flex flex-wrap items-center justify-between gap-2 rounded-xl border px-5 py-3 text-sm transition',
            'border-red-300 bg-red-50 text-red-900 hover:border-red-400' => $health['integrityFailures'] > 0,
            'border-amber-200 bg-amber-50 text-amber-900 hover:border-amber-300' => $health['integrityFailures'] === 0,
        ])>
            <span>
                @if ($health['integrityFailures'] > 0)
                    <strong>{{ number_format($health['integrityFailures']) }} system integrity {{ Str::plural('problem', $health['integrityFailures']) }}</strong> need support.
                @endif
                @if ($health['openIssues'] > 0)
                    <strong>{{ number_format($health['openIssues']) }} data {{ Str::plural('issue', $health['openIssues']) }}</strong> to look at{{ $health['urgentIssues'] > 0 ? ', '.number_format($health['urgentIssues']).' urgent' : '' }}{{ $health['newIssues'] > 0 ? ' · '.number_format($health['newIssues']).' new' : '' }}.
                @endif
            </span>
            <span class="font-medium underline">Open data health</span>
        </a>
    @endif

    {{-- This month at a glance --}}
    <section aria-label="This month" class="grid grid-cols-[minmax(0,1fr)] gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <a href="{{ route('admin.billing.run') }}" wire:navigate class="block rounded-xl border border-zinc-200 bg-white p-5 transition hover:border-zinc-300">
            <div class="text-sm font-medium text-zinc-500">Meters read for {{ $month->format('F') }}</div>
            <div class="mt-2 text-2xl font-semibold text-zinc-900 tabular-nums">{{ number_format($readingsDone) }} <span class="text-base font-normal text-zinc-500">of {{ number_format($readingsExpected) }}</span></div>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-zinc-100" role="progressbar" aria-label="Meters read" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $readingPercent }}">
                <div class="h-full rounded-full bg-[var(--ba-accent)]" style="width: {{ $readingPercent }}%"></div>
            </div>
            <div class="mt-2 text-xs text-zinc-500">{{ $readingPercent }}% · {{ number_format($readingsExpected - $readingsDone) }} still to read</div>
        </a>

        <a href="{{ route('admin.billing.run') }}" wire:navigate class="block rounded-xl border border-zinc-200 bg-white p-5 transition hover:border-zinc-300">
            <div class="text-sm font-medium text-zinc-500">Billed for {{ $month->format('F') }}</div>
            <div class="mt-2 text-2xl font-semibold text-zinc-900"><x-ui.money :amount="$billed" /></div>
            <div class="mt-2 text-xs text-zinc-500">Water bills for {{ $month->format('F') }}</div>
            @if ($estimatedBills > 0)
                <div class="mt-1 text-xs font-medium text-amber-700">{{ number_format($estimatedBills) }} on ESTIMATED readings</div>
            @endif
        </a>

        <div class="rounded-xl border border-zinc-200 bg-white p-5">
            <div class="text-sm font-medium text-zinc-500">Collected this month</div>
            <div class="mt-2 text-2xl font-semibold text-green-700"><x-ui.money :amount="$collected" /></div>
            <div class="mt-2 text-xs text-zinc-500">All payments received since 1 {{ ($calendarMonth ?? $month)->format('F') }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5">
            <div class="text-sm font-medium text-zinc-500">Overdue water bills</div>
            <div @class(['mt-2 text-2xl font-semibold', 'text-amber-700' => $overdueCount > 0, 'text-zinc-900' => $overdueCount === 0])><x-ui.money :amount="$overdueTotal" /></div>
            <div class="mt-2 text-xs text-zinc-500">{{ number_format($overdueCount) }} {{ Str::plural('customer', $overdueCount) }} past the due date · {{ number_format($disconnected) }} disconnected</div>
        </div>
    </section>

    {{-- Today's work --}}
    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 xl:grid-cols-3">
        <section class="rounded-xl border border-zinc-200 bg-white" aria-labelledby="to-read-heading">
            <div class="flex items-center justify-between gap-3 border-b border-zinc-100 px-5 py-4">
                <flux:heading level="2" id="to-read-heading" size="lg">Meters still to read</flux:heading>
                <a href="{{ route('admin.billing.run') }}" wire:navigate class="ba-touch-link text-sm font-medium text-[var(--ba-accent)] hover:underline">See all</a>
            </div>
            <ul class="divide-y divide-zinc-100">
                @forelse ($toRead as $connection)
                    <li class="flex items-center justify-between gap-3 px-5 py-3">
                        <div class="min-w-0">
                            <div class="truncate text-sm font-medium text-zinc-900">{{ $connection->customer_name }}</div>
                            <div class="text-xs text-zinc-500">{{ $connection->connection_number }}@if ($connection->zone) · {{ $connection->zone }}@endif</div>
                        </div>
                        <flux:button size="sm" :href="route('readings.record', ['connection' => $connection->id])" wire:navigate>Read</flux:button>
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-sm text-zinc-500">Every meter has been read for {{ $month->format('F') }}.</li>
                @endforelse
            </ul>
        </section>

        <section class="rounded-xl border border-zinc-200 bg-white" aria-labelledby="overdue-heading">
            <div class="flex items-center justify-between gap-3 border-b border-zinc-100 px-5 py-4">
                <flux:heading level="2" id="overdue-heading" size="lg">Overdue accounts</flux:heading>
                <a href="{{ route('admin.customers.index', ['balance' => 'OWING', 'sort' => 'BALANCE_HIGH']) }}" wire:navigate class="ba-touch-link text-sm font-medium text-[var(--ba-accent)] hover:underline">All who owe</a>
            </div>
            <ul class="divide-y divide-zinc-100">
                @forelse ($overdueAccounts as $account)
                    @php($days = (int) \Carbon\CarbonImmutable::parse($account->since, BusinessDate::timezone())->diffInDays($today))
                    <li>
                        <a href="{{ route('admin.billing.accounts.show', $account->id) }}" wire:navigate class="flex items-center justify-between gap-3 px-5 py-3 hover:bg-zinc-50">
                            <div class="min-w-0">
                                <div class="truncate text-sm font-medium text-zinc-900">{{ $account->name }}</div>
                                <div class="text-xs text-zinc-500">{{ $account->customer_number }} · {{ $days }} {{ Str::plural('day', $days) }} overdue</div>
                            </div>
                            <x-ui.money :amount="Decimal::normalize((string) $account->overdue)" class="text-sm font-semibold text-amber-700" />
                        </a>
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-sm text-zinc-500">No water bills are overdue.</li>
                @endforelse
            </ul>
        </section>

        <section class="rounded-xl border border-zinc-200 bg-white" aria-labelledby="reconnect-heading">
            <div class="flex items-center justify-between gap-3 border-b border-zinc-100 px-5 py-4">
                <flux:heading level="2" id="reconnect-heading" size="lg">Reconnections</flux:heading>
                <a href="{{ route('admin.reconnections.index') }}" wire:navigate class="ba-touch-link text-sm font-medium text-[var(--ba-accent)] hover:underline">Reconnections</a>
            </div>
            <ul class="divide-y divide-zinc-100">
                @forelse ($reconnections as $request)
                    <li class="flex items-center justify-between gap-3 px-5 py-3">
                        <div class="min-w-0">
                            <div class="truncate text-sm font-medium text-zinc-900">{{ $request->connection->customer->name }}</div>
                            <div class="text-xs text-zinc-500">{{ $request->connection->connection_number }} · approved, water still off</div>
                        </div>
                        <flux:button size="sm" :href="route('admin.reconnections.index', ['connection' => $request->connection_id])" wire:navigate>Confirm</flux:button>
                    </li>
                @empty
                    <li class="px-5 py-6 text-center text-sm text-zinc-500">None approved and waiting to be turned back on.</li>
                @endforelse
            </ul>
            {{-- The other two stages, so this panel and the Today list tell one story. --}}
            <div class="space-y-1 border-t border-zinc-100 px-5 py-3 text-xs text-zinc-500">
                @if ($pendingReconnections > 0)
                    <p>{{ $pendingReconnections }} {{ Str::plural('request', $pendingReconnections) }} started, waiting for fee payment or approval.</p>
                @endif
                @if ($readyToReconnect > 0)
                    <p><a href="{{ route('admin.reconnections.index', ['show' => 'ready']) }}" wire:navigate class="underline">{{ $readyToReconnect }} paid up</a>, reconnection not started yet.</p>
                @endif
            </div>
        </section>
    </div>
</div>
