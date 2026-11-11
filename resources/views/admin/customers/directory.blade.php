{{-- Part of the admin.customers.manage-customers Livewire component; shares its state. --}}
{{-- =====================================================
     Customer directory
     ===================================================== --}}

@php
    // Each figure is also a quick filter; it shows as selected when its filters are the ones in use.
    $tiles = [
        ['label' => 'Active customers', 'value' => $stats['total'], 'tone' => 'text-zinc-900', 'set' => ['customerStatusFilter' => 'ACTIVE', 'connectionFilter' => 'ALL', 'balanceFilter' => 'ALL']],
        ['label' => 'Connected', 'value' => $stats['connected'], 'tone' => 'text-teal-700', 'set' => ['customerStatusFilter' => 'ACTIVE', 'connectionFilter' => 'ACTIVE']],
        ['label' => 'Disconnected', 'value' => $stats['disconnected'], 'tone' => 'text-zinc-900', 'set' => ['customerStatusFilter' => 'ACTIVE', 'connectionFilter' => 'DISCONNECTED']],
        ['label' => 'Customers owing', 'value' => $stats['owing'], 'tone' => 'text-amber-700', 'set' => ['customerStatusFilter' => 'ACTIVE', 'balanceFilter' => 'OWING']],
        ['label' => 'In credit', 'value' => $stats['credit'], 'tone' => 'text-green-700', 'set' => ['customerStatusFilter' => 'ACTIVE', 'balanceFilter' => 'CREDIT']],
        ['label' => 'Inactive', 'value' => $stats['inactive'], 'tone' => 'text-zinc-900', 'set' => ['customerStatusFilter' => 'INACTIVE', 'connectionFilter' => 'ALL', 'balanceFilter' => 'ALL']],
    ];
    $filters = ['customerStatusFilter' => $customerStatusFilter, 'connectionFilter' => $connectionFilter, 'balanceFilter' => $balanceFilter];
@endphp

<section class="ba-card" aria-labelledby="customer-list-heading">

    <div class="flex flex-wrap items-center justify-between gap-3 px-6 pb-4 pt-5">
        <h2 id="customer-list-heading" class="sr-only">Customer list</h2>
        <p class="text-sm text-zinc-500">
            Active customers owe <strong class="font-semibold text-zinc-900"><x-ui.money :amount="(string) $stats['total_outstanding']" /></strong> in total.
        </p>
        <span class="ba-pill">
            @if ($customers->total() > 0)
                {{ number_format($customers->firstItem()) }}–{{ number_format($customers->lastItem()) }} of {{ number_format($customers->total()) }}
            @else
                0 customers
            @endif
        </span>
    </div>

    <div class="-mx-px flex snap-x gap-2 overflow-x-auto px-6 pb-5 sm:grid sm:grid-cols-3 sm:gap-3 xl:grid-cols-6" role="group" aria-label="Quick filters">
        @foreach ($tiles as $tile)
            @php
                $selected = collect($tile['set'])->every(fn ($value, $key) => $filters[$key] === $value)
                    && collect($filters)->except(array_keys($tile['set']))->every(fn ($value) => $value === 'ALL');
                $click = collect($tile['set'])->map(fn ($value, $key) => "\$set('{$key}', '{$value}')")->join('; ');
            @endphp
            <button type="button" wire:click="{{ $click }}" aria-pressed="{{ $selected ? 'true' : 'false' }}"
                @class([
                    'min-w-[8.5rem] shrink-0 snap-start overflow-hidden rounded-xl border px-3 py-2 text-left transition sm:min-w-0 sm:p-4',
                    'hover:border-zinc-400 hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700',
                    'border-teal-700 bg-teal-50 ring-1 ring-teal-700' => $selected,
                    'border-zinc-200 bg-white' => ! $selected,
                ])>
                <span class="block text-lg font-semibold tabular-nums sm:text-2xl {{ $tile['tone'] }}">{{ number_format($tile['value']) }}</span>
                <span class="block text-sm text-zinc-500">{{ $tile['label'] }}</span>
            </button>
        @endforeach
    </div>

    {{-- Search --}}

    <div class="px-6 pb-4">

        <flux:input
            wire:model.live.debounce.300ms="search"
            label="Search customers"
            placeholder="Name, customer no., phone, connection, zone or address"
        />

    </div>


    {{-- Filters --}}

    <details class="group px-6 pb-6" open>
        <summary class="ba-touch-link mb-3 flex min-h-8 cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-zinc-600 hover:text-zinc-900 [&::-webkit-details-marker]:hidden">
            <flux:icon name="chevron-right" variant="micro" class="size-4 transition-transform group-open:rotate-90" />
            Filters
        </summary>

        <div
            class="grid gap-4
                   md:grid-cols-2
                   lg:grid-cols-4"
        >

        <flux:select
            wire:model.live="
                customerStatusFilter
            "
            label="Customer status"
        >

            <flux:select.option
                value="ACTIVE"
            >
                Active customers
            </flux:select.option>

            <flux:select.option
                value="INACTIVE"
            >
                Inactive customers
            </flux:select.option>

            <flux:select.option
                value="ALL"
            >
                All customers
            </flux:select.option>

        </flux:select>


        <flux:select
            wire:model.live="
                connectionFilter
            "
            label="Connection status"
        >

            <flux:select.option
                value="ALL"
            >
                All connections
            </flux:select.option>

            <flux:select.option
                value="ACTIVE"
            >
                Connected
            </flux:select.option>

            <flux:select.option
                value="DISCONNECTED"
            >
                Disconnected
            </flux:select.option>

            <flux:select.option
                value="PENDING"
            >
                Pending
            </flux:select.option>

        </flux:select>


        <flux:select
            wire:model.live="
                balanceFilter
            "
            label="Account position"
        >

            <flux:select.option
                value="ALL"
            >
                All balances
            </flux:select.option>

            <flux:select.option
                value="OWING"
            >
                Owes money
            </flux:select.option>

            <flux:select.option
                value="HIGH_BALANCE"
            >
                High balance
                (KES 10,000+)
            </flux:select.option>

            <flux:select.option
                value="CREDIT"
            >
                In credit
            </flux:select.option>

            <flux:select.option
                value="CLEAR"
            >
                Clear balance
            </flux:select.option>

        </flux:select>


        <flux:select
            wire:model.live="sort"
            label="Sort by"
        >

            <flux:select.option
                value="NAME"
            >
                Name A–Z
            </flux:select.option>

            <flux:select.option
                value="BALANCE_HIGH"
            >
                Highest outstanding
            </flux:select.option>

            <flux:select.option
                value="BALANCE_LOW"
            >
                Highest credit
            </flux:select.option>

            <flux:select.option
                value="NEWEST"
            >
                Newest customer
            </flux:select.option>

        </flux:select>

    </div>

    </details>


    {{-- Customer table --}}

    <div class="ba-tablewrap" wire:loading.class="opacity-50">
        <div wire:loading class="ba-skeleton-row">
            <span class="ba-skeleton"></span>
            <span class="ba-skeleton"></span>
            <span class="ba-skeleton"></span>
        </div>
        <table class="ba-table ba-table-stack">
            <caption class="sr-only">Customers, their water service and account balance</caption>
            <thead>
                <tr>
                    <th scope="col">Customer</th>
                    <th scope="col">Phone</th>
                    <th scope="col">Water service</th>
                    <th scope="col" class="text-right">Account balance</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($customers as $customer)
                    @php
                        // One status column: ordinary "connected" customers stay quiet so exceptions stand out.
                        $exception = match (true) {
                            $customer->status !== 'ACTIVE' => $customer->status,
                            $customer->active_connections_count > 0 => null,
                            $customer->disconnected_connections_count > 0 => 'DISCONNECTED',
                            $customer->pending_connections_count > 0 => 'PENDING',
                            default => 'NONE',
                        };
                        $connections = (int) $customer->connections_count;
                    @endphp
                    <tr wire:key="customer-row-{{ $customer->id }}">
                        <td data-label="Customer">
                            <a href="{{ route('admin.billing.accounts.show', $customer->id) }}" wire:navigate class="font-semibold text-[color:var(--ba-ink)] hover:text-[color:var(--ba-accent)] hover:underline">{{ $customer->name }}</a>
                            <small>{{ $customer->customer_number }}</small>
                        </td>
                        <td data-label="Phone">{{ $customer->phone ?: '—' }}</td>
                        <td data-label="Water service">
                            @if ($exception === null)
                                <span class="text-zinc-700">Connected</span>
                            @elseif ($exception === 'NONE')
                                <span class="text-zinc-500">No connection</span>
                            @else
                                <x-ui.status-badge :status="$exception" />
                            @endif
                            @if ($connections > 1)
                                <small>{{ $connections }} connections</small>
                            @endif
                        </td>
                        <td data-label="Balance" class="text-right">
                            <x-ui.money :amount="(string) $customer->account_balance" balance @class(['rounded-md bg-amber-50 px-2 py-1' => \App\Support\Decimal::compare((string) $customer->account_balance, '10000') >= 0]) />
                        </td>
                        <td class="ba-table-actions">
                            <button type="button" class="ba-link" wire:click="selectCustomer({{ $customer->id }})">Edit details</button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="p-0">
                            <div class="ba-empty">
                                <strong>No customers match</strong>
                                <span>Try a different search, or clear the filters.</span>
                            </div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

    </div>

    {{-- Pagination --}}

    @if ($customers->hasPages())

        <div
            class="border-t px-6 py-5"
        >
            {{ $customers->links() }}
        </div>

    @endif

    </section>
