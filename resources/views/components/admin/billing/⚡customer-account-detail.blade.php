<?php

use App\Models\Customer;
use Livewire\Component;

new class extends Component
{
    public Customer $customer;


    public function mount(
        Customer $customer
    ): void {
        $this->customer = $customer->load([
            'connections' => fn ($query) =>
                $query->orderBy('connection_number'),
        ]);
    }
};

?>

<div class="space-y-6">

    {{-- =====================================================
        BACK
    ====================================================== --}}

    <div>
        <a
            href="{{ route('admin.billing.accounts') }}"
            wire:navigate
            class="
                inline-flex
                items-center
                gap-2
                text-sm
                font-medium
                text-zinc-500
                transition
                hover:text-zinc-900
            "
        >
            <flux:icon
                name="arrow-left"
                class="size-4"
            />

            Customer Accounts
        </a>
    </div>


    {{-- =====================================================
        ACCOUNT HEADER
    ====================================================== --}}

    <div
        class="
            flex
            flex-col
            gap-4
            sm:flex-row
            sm:items-start
            sm:justify-between
        "
    >

        <div>

            <flux:heading size="xl">
                {{ $customer->name }}
            </flux:heading>

            <div
                class="
                    mt-2
                    flex
                    flex-wrap
                    items-center
                    gap-3
                "
            >

                <flux:text>
                    {{ $customer->customer_number }}
                </flux:text>

                <span
                    class="
                        rounded-full
                        bg-zinc-100
                        px-2.5
                        py-1
                        text-xs
                        font-semibold
                        text-zinc-600
                    "
                >
                    {{ $customer->status }}
                </span>

            </div>

        </div>

    </div>


    {{-- =====================================================
        ACCOUNT SUMMARY
    ====================================================== --}}

    <livewire:admin.billing.account-summary
        :customer-id="$customer->id"
        :key="'account-summary-'.$customer->id"
    />


    {{-- =====================================================
        CUSTOMER DETAILS
    ====================================================== --}}

    <div class="rounded-xl border p-5">

        <flux:heading size="sm">
            Customer details
        </flux:heading>


        <div
            class="
                mt-4
                grid
                gap-5
                sm:grid-cols-2
                lg:grid-cols-4
            "
        >

            <div>
                <div class="text-xs text-zinc-500">
                    Customer number
                </div>

                <div class="mt-1 font-medium">
                    {{ $customer->customer_number }}
                </div>
            </div>


            <div>
                <div class="text-xs text-zinc-500">
                    Phone
                </div>

                <div class="mt-1 font-medium">
                    {{ $customer->phone ?? '—' }}
                </div>
            </div>


            <div>
                <div class="text-xs text-zinc-500">
                    Status
                </div>

                <div class="mt-1 font-medium">
                    {{ $customer->status }}
                </div>
            </div>


            <div>
                <div class="text-xs text-zinc-500">
                    Connections
                </div>

                <div class="mt-1 font-medium">
                    {{ $customer->connections->count() }}
                </div>
            </div>

        </div>

    </div>


    {{-- =====================================================
        CONNECTIONS
    ====================================================== --}}

    <div class="rounded-xl border p-5">

        <flux:heading size="sm">
            Connections
        </flux:heading>


        <div class="mt-4 space-y-2">

            @forelse ($customer->connections as $connection)

                <div
                    class="
                        flex
                        flex-col
                        gap-3
                        rounded-lg
                        border
                        p-4
                        sm:flex-row
                        sm:items-center
                        sm:justify-between
                    "
                >

                    <div>

                        <div class="font-medium">
                            {{ $connection->connection_number }}
                        </div>

                        <div
                            class="
                                mt-1
                                text-sm
                                text-zinc-500
                            "
                        >
                            {{ $connection->zone ?? 'No zone' }}

                            @if ($connection->address)
                                · {{ $connection->address }}
                            @endif
                        </div>

                    </div>


                    <span
                        class="
                            text-sm
                            font-medium
                            text-zinc-600
                        "
                    >
                        {{ $connection->status }}
                    </span>

                </div>

            @empty

                <div class="text-sm text-zinc-500">
                    No connections.
                </div>

            @endforelse

        </div>

    </div>


    {{-- =====================================================
        ACCOUNT ADJUSTMENTS
    ====================================================== --}}

    <livewire:admin.billing.record-account-adjustment
        :customer-id="$customer->id"
        :key="'account-adjustment-'.$customer->id"
    />


    {{-- =====================================================
        ACCOUNT STATEMENT / LEDGER
    ====================================================== --}}

    <livewire:admin.billing.account-statement
        :customer-id="$customer->id"
        :key="'account-statement-'.$customer->id"
    />


    {{-- =====================================================
        BILLS
    ====================================================== --}}

    <livewire:admin.billing.account-bills
        :customer-id="$customer->id"
        :key="'account-bills-'.$customer->id"
    />


    {{-- =====================================================
        PAYMENTS
    ====================================================== --}}

    <livewire:admin.billing.account-payments
        :customer-id="$customer->id"
        :key="'account-payments-'.$customer->id"
    />

</div>