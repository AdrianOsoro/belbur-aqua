{{-- Part of the admin.customers.manage-customers Livewire component; shares its state. --}}
{{-- =====================================================
     Customer directory
     ===================================================== --}}

<section class="ba-card">

    <div class="ba-cardtop">

        <div>

            <h2>
                Customer directory
            </h2>

            <p class="ba-subtitle">
                Find customers by account,
                balance and water-service status
            </p>

        </div>


        <span class="ba-pill">
            @if ($customers->total() > 0)
                {{
                    number_format(
                        $customers->firstItem()
                    )
                }}
                –
                {{
                    number_format(
                        $customers->lastItem()
                    )
                }}
                of
                {{
                    number_format(
                        $customers->total()
                    )
                }}
            @else
                0 customers
            @endif
        </span>

    </div>


    {{-- Summary cards --}}

    <div
        class="grid gap-3 px-6 pb-5
               sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6"
    >

        <button
            type="button"
            wire:click="
                $set(
                    'customerStatusFilter',
                    'ACTIVE'
                );
                $set(
                    'connectionFilter',
                    'ALL'
                );
                $set(
                    'balanceFilter',
                    'ALL'
                )
            "
            class="rounded-xl border
                   p-4 text-left
                   min-w-0 overflow-hidden"
        >

            <div
                class="text-2xl font-semibold"
            >
                {{ $stats['total'] }}
            </div>

            <div
                class="text-sm text-zinc-500"
            >
                Active customers
            </div>

        </button>


        <button
            type="button"
            wire:click="
                $set(
                    'customerStatusFilter',
                    'ACTIVE'
                );
                $set(
                    'connectionFilter',
                    'ACTIVE'
                )
            "
            class="rounded-xl border
                   p-4 text-left
                   min-w-0 overflow-hidden"
        >

            <div
                class="text-2xl font-semibold
                       text-emerald-600"
            >
                {{ $stats['connected'] }}
            </div>

            <div
                class="text-sm text-zinc-500"
            >
                Connected
            </div>

        </button>


        <button
            type="button"
            wire:click="
                $set(
                    'customerStatusFilter',
                    'ACTIVE'
                );
                $set(
                    'connectionFilter',
                    'DISCONNECTED'
                )
            "
            class="rounded-xl border
                   p-4 text-left
                   min-w-0 overflow-hidden"
        >

            <div
                class="text-2xl font-semibold
                       text-red-600"
            >
                {{ $stats['disconnected'] }}
            </div>

            <div
                class="text-sm text-zinc-500"
            >
                Disconnected
            </div>

        </button>


        <button
            type="button"
            wire:click="
                $set(
                    'customerStatusFilter',
                    'ACTIVE'
                );
                $set(
                    'balanceFilter',
                    'OWING'
                )
            "
            class="rounded-xl border
                   p-4 text-left
                   min-w-0 overflow-hidden"
        >

            <div
                class="text-2xl font-semibold
                       text-red-600"
            >
                {{ $stats['owing'] }}
            </div>

            <div
                class="text-sm text-zinc-500"
            >
                Customers owing
            </div>

        </button>


        <button
            type="button"
            wire:click="
                $set(
                    'customerStatusFilter',
                    'ACTIVE'
                );
                $set(
                    'balanceFilter',
                    'CREDIT'
                )
            "
            class="rounded-xl border
                   p-4 text-left
                   min-w-0 overflow-hidden"
        >

            <div
                class="text-2xl font-semibold
                       text-emerald-600"
            >
                {{ $stats['credit'] }}
            </div>

            <div
                class="text-sm text-zinc-500"
            >
                In credit
            </div>

        </button>


        <button
            type="button"
            wire:click="
                $set(
                    'customerStatusFilter',
                    'INACTIVE'
                );
                $set(
                    'connectionFilter',
                    'ALL'
                );
                $set(
                    'balanceFilter',
                    'ALL'
                )
            "
            class="rounded-xl border
                   p-4 text-left
                   min-w-0 overflow-hidden"
        >

            <div
                class="text-2xl font-semibold"
            >
                {{ $stats['inactive'] }}
            </div>

            <div
                class="text-sm text-zinc-500"
            >
                Inactive
            </div>

        </button>

    </div>


    {{-- Total outstanding --}}

    <div class="px-6 pb-5">

        <div
            class="rounded-xl border
                   border-red-200
                   bg-red-50 p-4"
        >

            <div
                class="text-sm text-red-700"
            >
                Total active customer balances
                outstanding
            </div>


            <div
                class="mt-1 text-xl
                       font-semibold text-red-700"
            >
                KES
                {{
                    number_format(
                        $stats[
                            'total_outstanding'
                        ],
                        2
                    )
                }}
            </div>

        </div>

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

    <details class="px-6 pb-6" open>
        <summary class="cursor-pointer text-sm font-medium text-zinc-600 hover:text-zinc-900 mb-3">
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
        <table class="ba-table">

            <thead>

                <tr>
                    <th>Customer</th>
                    <th>Phone</th>
                    <th>Service</th>
                    <th>Account Balance</th>
                    <th>Customer Status</th>
                    <th>Action</th>
                </tr>

            </thead>


            <tbody>

                @forelse (
                    $customers as $customer
                )

                    <tr
                        wire:key="
                            customer-row-
                            {{ $customer->id }}
                        "
                    >

                        {{-- Customer --}}

                        <td>

                            <strong>
                                {{ $customer->name }}
                            </strong>

                            <small>
                                {{
                                    $customer
                                        ->customer_number
                                }}
                            </small>

                        </td>


                        {{-- Phone --}}

                        <td>
                            {{
                                $customer->phone
                                    ?: '—'
                            }}
                        </td>


                        {{-- Service status --}}

                        <td>

                            @if (
                                $customer
                                    ->active_connections_count
                                > 0
                            )

                                <span
                                    class="
                                        inline-flex
                                        rounded-full
                                        bg-emerald-50
                                        border border-emerald-200
                                        px-2.5 py-1
                                        text-xs
                                        font-semibold
                                        text-emerald-800
                                    "
                                >
                                    Connected
                                </span>

                            @elseif (
                                $customer
                                    ->disconnected_connections_count
                                > 0
                            )

                                <span
                                    class="
                                        inline-flex
                                        rounded-full
                                        bg-red-50
                                        border border-red-200
                                        px-2.5 py-1
                                        text-xs
                                        font-semibold
                                        text-red-800
                                    "
                                >
                                    Disconnected
                                </span>

                            @elseif (
                                $customer
                                    ->pending_connections_count
                                > 0
                            )

                                <span
                                    class="
                                        inline-flex
                                        rounded-full
                                        bg-amber-50
                                        border border-amber-200
                                        px-2.5 py-1
                                        text-xs
                                        font-semibold
                                        text-amber-900
                                    "
                                >
                                    Pending
                                </span>

                            @else

                                <span
                                    class="text-zinc-500"
                                >
                                    No connection
                                </span>

                            @endif


                            <small>
                                {{
                                    $customer
                                        ->connections_count
                                }}
                                connection(s)
                            </small>

                        </td>


                        {{-- Account balance --}}

                        <td>

                            @if (
                                $customer
                                    ->account_balance
                                >= 10000
                            )

                                <span
                                    class="
                                        inline-flex
                                        rounded-lg
                                        bg-red-100
                                        px-2.5 py-1.5
                                        font-semibold
                                        text-red-700
                                    "
                                >
                                    KES
                                    {{
                                        number_format(
                                            $customer
                                                ->account_balance,
                                            2
                                        )
                                    }}
                                    owed
                                </span>

                            @elseif (
                                $customer
                                    ->account_balance
                                > 0.009
                            )

                                <span
                                    class="
                                        font-semibold
                                        text-red-600
                                    "
                                >
                                    KES
                                    {{
                                        number_format(
                                            $customer
                                                ->account_balance,
                                            2
                                        )
                                    }}
                                    owed
                                </span>

                            @elseif (
                                $customer
                                    ->account_balance
                                < -0.009
                            )

                                <span
                                    class="
                                        inline-flex
                                        rounded-lg
                                        bg-emerald-50
                                        px-2.5 py-1.5
                                        font-semibold
                                        text-emerald-700
                                    "
                                >
                                    KES
                                    {{
                                        number_format(
                                            abs(
                                                $customer
                                                    ->account_balance
                                            ),
                                            2
                                        )
                                    }}
                                    credit
                                </span>

                            @else

                                <span
                                    class="text-zinc-500"
                                >
                                    KES 0.00
                                </span>

                            @endif

                        </td>


                        {{-- Customer status --}}

                        <td>

                            <span
                                class="
                                    ba-badge
                                    {{
                                        $customer->status
                                            === 'ACTIVE'
                                            ? ''
                                            : 'inactive'
                                    }}
                                "
                            >
                                {{
                                    ucfirst(
                                        strtolower(
                                            $customer
                                                ->status
                                        )
                                    )
                                }}
                            </span>

                        </td>


                        {{-- Action --}}

                        <td>

                            <button
                                type="button"
                                class="ba-link"
                                wire:click="
                                    selectCustomer(
                                        {{ $customer->id }}
                                    )
                                "
                            >
                                Manage →
                            </button>

                        </td>

                    </tr>

                @empty

                    <tr>
                        <td colspan="6" class="p-0">
                            <div class="ba-empty">
                                <strong>No customers match</strong>
                                <span>Try adjusting your search or filters.</span>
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
