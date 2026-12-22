{{-- Part of the admin.customers.manage-customers Livewire component; shares its state.
     The customer list. A row opens the customer's own page. --}}
@php
    $pageIds = collect($customers->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
    $selectedIds = array_map('intval', $selected);
    $allOnPage = $pageIds !== [] && array_diff($pageIds, $selectedIds) === [];
    $tz = \App\Support\BusinessDate::timezone();
    $flagLabels = ['due_disconnection' => 'Due for disconnection', 'no_phone' => 'No working phone number', 'estimated' => 'Last bill estimated', 'broken_plan' => 'Payment plan broke this week'];
@endphp

<section class="ba-card" aria-labelledby="customer-list-heading">
    <h2 id="customer-list-heading" class="sr-only">Customer list</h2>

    @php
        $activeFilters = (int) ($customerStatusFilter !== 'ACTIVE') + (int) ($balanceFilter !== 'ALL') + (int) ($connectionFilter !== 'ALL') + (int) ($zone !== '') + (int) ($sort !== 'NAME');
    @endphp
    {{-- Below laptop width the filters fold behind one button, so the list starts near the top of a phone. --}}
    <div class="flex flex-col gap-3 border-b border-line p-4 lg:flex-row lg:items-end" x-data="{ filtersOpen: false }">
        <div class="flex min-w-0 flex-1 items-end gap-2">
            <div class="min-w-0 flex-1">
                <flux:input wire:model.live.debounce.300ms="search" label="Search customers" icon="magnifying-glass"
                    placeholder="Name, number, phone or meter" clearable />
            </div>
            <button type="button" class="ba-tap inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-line bg-white px-3 text-sm font-medium text-zinc-700 lg:hidden"
                x-on:click="filtersOpen = ! filtersOpen" x-bind:aria-expanded="filtersOpen" aria-controls="customer-filters">
                <flux:icon name="adjustments-horizontal" variant="mini" class="size-4" aria-hidden="true" />
                Filters and sort @if ($activeFilters > 0)<span class="rounded-full bg-accent px-1.5 text-xs font-semibold text-white">{{ $activeFilters }}</span>@endif
            </button>
        </div>
        <div id="customer-filters" class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:flex lg:flex-none" x-bind:class="filtersOpen ? '' : 'max-lg:hidden'">
            <flux:select wire:model.live="customerStatusFilter" label="Customers" size="sm">
                <flux:select.option value="ACTIVE">Active</flux:select.option>
                <flux:select.option value="INACTIVE">Inactive</flux:select.option>
                <flux:select.option value="ALL">All</flux:select.option>
            </flux:select>
            <flux:select wire:model.live="balanceFilter" label="Balance" size="sm">
                <flux:select.option value="ALL">Any balance</flux:select.option>
                <flux:select.option value="OWING">Owing</flux:select.option>
                <flux:select.option value="HIGH_BALANCE">Owing 10,000+</flux:select.option>
                <flux:select.option value="CREDIT">In credit</flux:select.option>
                <flux:select.option value="CLEAR">Settled</flux:select.option>
            </flux:select>
            {{-- "Water" alone read as an amount of water used; this is whether the supply is on. --}}
            <flux:select wire:model.live="connectionFilter" label="Water supply" size="sm">
                <flux:select.option value="ALL">On or off</flux:select.option>
                <flux:select.option value="ACTIVE">On (connected)</flux:select.option>
                <flux:select.option value="DISCONNECTED">Off (disconnected)</flux:select.option>
                <flux:select.option value="PENDING">Waiting to be connected</flux:select.option>
            </flux:select>
            @if ($zoneOptions !== [])
                <flux:select wire:model.live="zone" label="Zone" size="sm">
                    <flux:select.option value="">All zones</flux:select.option>
                    @foreach ($zoneOptions as $option)<flux:select.option :value="$option">{{ $option }}</flux:select.option>@endforeach
                </flux:select>
            @endif
            <flux:select wire:model.live="sort" label="Sort" size="sm">
                <flux:select.option value="NAME">Name A–Z</flux:select.option>
                <flux:select.option value="BALANCE_HIGH">Owes most</flux:select.option>
                <flux:select.option value="BALANCE_LOW">Most credit</flux:select.option>
                <flux:select.option value="NEWEST">Newest</flux:select.option>
            </flux:select>
        </div>
    </div>

    {{-- What is showing, or what to do with the ticked customers --}}
    <div class="flex min-h-12 flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-2 text-sm">
        @if ($selectedIds !== [])
            <span class="font-medium text-zinc-900">{{ number_format(count($selectedIds)) }} selected</span>
            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" icon="chat-bubble-left-right" wire:click="messageSelected">Message selected</flux:button>
                <flux:button size="sm" icon="arrow-down-tray" wire:click="export">Export selected</flux:button>
                <flux:button size="sm" variant="ghost" wire:click="$set('selected', [])">Clear selection</flux:button>
            </div>
        @else
            <span class="text-zinc-500">
                @if ($customers->total() > 0)
                    Showing {{ number_format($customers->firstItem()) }}–{{ number_format($customers->lastItem()) }} of {{ number_format($customers->total()) }}
                @else
                    No customers
                @endif
                @if ($flag !== '') · <span class="font-medium text-zinc-800">{{ $flagLabels[$flag] ?? '' }}</span>@endif
                @if ($filtered) · <button type="button" class="ba-tap font-medium text-accent hover:underline" wire:click="clearFilters">Clear filters</button>@endif
            </span>
            <flux:button size="sm" variant="ghost" icon="arrow-down-tray" wire:click="export">Export CSV</flux:button>
        @endif
    </div>

    <div class="ba-tablewrap" wire:loading.class="opacity-50" wire:target="search,customerStatusFilter,connectionFilter,balanceFilter,sort,zone,flag,show,clearFilters,gotoPage,nextPage,previousPage">
        <table class="ba-table">
            <caption class="sr-only">Customers; open one to see everything about them</caption>
            <thead>
                <tr>
                    <th scope="col" class="w-12">
                        <label class="-m-2 flex size-11 cursor-pointer items-center justify-center">
                            <input type="checkbox" class="size-5 rounded border-zinc-300" aria-label="Select every customer on this page"
                                @checked($allOnPage) @disabled($pageIds === []) wire:click="togglePage(@js($pageIds), {{ $allOnPage ? 'false' : 'true' }})">
                        </label>
                    </th>
                    <th scope="col">Customer</th>
                    <th scope="col" class="hidden md:table-cell">Phone</th>
                    <th scope="col" class="hidden lg:table-cell">Zone</th>
                    <th scope="col" class="hidden sm:table-cell">Water supply</th>
                    <th scope="col" class="hidden lg:table-cell">Last payment</th>
                    <th scope="col" class="text-right">Balance</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($customers as $customer)
                    @php
                        $water = match (true) {
                            $customer->status !== 'ACTIVE' => $customer->status,
                            $customer->active_connections_count > 0 => 'ACTIVE',
                            $customer->disconnected_connections_count > 0 => 'DISCONNECTED',
                            $customer->pending_connections_count > 0 => 'PENDING',
                            default => null,
                        };
                        $payment = $lastPayments->get($customer->id);
                        $initials = collect(preg_split('/\s+/', trim($customer->name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('');
                        $url = route('admin.billing.accounts.show', ['customer' => $customer->id] + ($listContext === [] ? [] : ['list' => $listContext]));
                    @endphp
                    <tr wire:key="customer-row-{{ $customer->id }}" class="cursor-pointer hover:bg-surface-subtle"
                        x-on:click="if (! $event.target.closest('a, button, input, label')) $el.querySelector('a[data-open]').click()">
                        <td>
                            {{-- A thumb-sized hit area: a near miss would otherwise open the customer. --}}
                            <label class="-m-2 flex size-11 cursor-pointer items-center justify-center">
                                <input type="checkbox" class="size-5 rounded border-zinc-300" wire:model.live="selected" value="{{ $customer->id }}" aria-label="Select {{ $customer->name }}">
                            </label>
                        </td>
                        <td>
                            <div class="flex items-center gap-3">
                                <span class="hidden size-9 shrink-0 items-center justify-center rounded-full bg-accent-soft text-xs font-semibold text-accent-strong sm:flex" aria-hidden="true">{{ $initials }}</span>
                                <div class="min-w-0">
                                    <a href="{{ $url }}" wire:navigate data-open class="font-semibold text-ink hover:text-accent hover:underline">{{ $customer->name }}</a>
                                    <small class="block text-zinc-500">{{ $customer->customer_number }}</small>
                                    {{-- (md:hidden! : admin.css's ".ba-table small { display: block }" beat md:hidden, so desktop showed the phone twice.) --}}
                                    @if ($customer->phone)<small class="block text-zinc-500 md:hidden!">{{ $customer->phone }}</small>@endif
                                    {{-- The Water supply column is hidden on phones: show anything other than connected here. --}}
                                    @if ($water !== 'ACTIVE')
                                        <span class="mt-1 inline-block sm:hidden">@if ($water)<x-ui.status-badge :status="$water" />@else<small class="text-zinc-500">No connection</small>@endif</span>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td class="hidden whitespace-nowrap text-zinc-600 md:table-cell">{{ $customer->phone ?: '—' }}</td>
                        <td class="hidden text-zinc-600 lg:table-cell">{{ $customer->zones ?: '—' }}</td>
                        <td class="hidden sm:table-cell">
                            @if ($water)<x-ui.status-badge :status="$water === 'ACTIVE' ? 'ACTIVE' : $water" />@else<small class="text-zinc-500">No connection</small>@endif
                        </td>
                        <td class="hidden whitespace-nowrap text-zinc-600 lg:table-cell">
                            @if ($payment)
                                <x-ui.money :amount="(string) $payment->amount" />
                                <small class="block text-zinc-500">{{ \Carbon\CarbonImmutable::parse($payment->paid_at, 'UTC')->setTimezone($tz)->format('j M Y') }}</small>
                            @else
                                <small class="text-zinc-500">None</small>
                            @endif
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <x-ui.money :amount="(string) $customer->account_balance" balance />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">
                            <x-ui.empty title="No customers match">
                                Try a different search, or clear the filters.
                                <x-slot:actions>
                                    <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                                </x-slot:actions>
                            </x-ui.empty>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($customers->hasPages())
        <div class="border-t px-4 py-4">{{ $customers->links() }}</div>
    @endif
</section>
