<?php

use App\Models\Customer;
use Livewire\Component;

new class extends Component
{
    public string $search = '';

    public ?int $selectedCustomerId = null;


    public function selectCustomer(
        int $customerId
    ): void {
        $this->selectedCustomerId =
            $customerId;
    }


    public function closeCustomer(): void
    {
        $this->selectedCustomerId = null;
    }


    public function with(): array
    {
        $query = Customer::query()
            ->withCount('connections')
            ->orderBy('name');


        if (filled(trim($this->search))) {

            $search =
                trim($this->search);

            $query->where(
                function ($query) use ($search) {

                    $query
                        ->where(
                            'name',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'customer_number',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'phone',
                            'ilike',
                            "%{$search}%"
                        );
                }
            );
        }


        $customers =
            $query
                ->limit(50)
                ->get();


        $selectedCustomer = null;


        if ($this->selectedCustomerId) {

            $selectedCustomer =
                Customer::query()
                    ->with([
                        'connections' => fn ($query) =>
                            $query->orderBy(
                                'connection_number'
                            ),
                    ])
                    ->find(
                        $this->selectedCustomerId
                    );
        }


        return [
            'customers' =>
                $customers,

            'selectedCustomer' =>
                $selectedCustomer,
        ];
    }
};

?>

<div class="space-y-6">

    {{-- Page heading --}}
    <div>

        <flux:heading size="xl">
            Customer Accounts
        </flux:heading>

        <flux:text class="mt-2">
            View customer bills, payments and outstanding balances.
        </flux:text>

    </div>


    {{-- Search --}}
    <flux:input
        wire:model.live.debounce.300ms="search"
        label="Search customers"
        placeholder="Name, customer number or phone"
    />


    {{-- Customer search results --}}
    <div class="overflow-hidden rounded-lg border">

        @forelse ($customers as $customer)

            <button
                type="button"
                wire:click="
                    selectCustomer(
                        {{ $customer->id }}
                    )
                "
                class="
                    flex
                    w-full
                    items-center
                    justify-between
                    border-b
                    p-4
                    text-left
                    last:border-b-0
                    hover:bg-zinc-50
                    dark:hover:bg-zinc-800
                "
            >

                <div>

                    <div class="font-semibold">
                        {{ $customer->name }}
                    </div>

                    <div class="text-sm text-zinc-500">

                        {{ $customer->customer_number }}

                        @if ($customer->phone)
                            · {{ $customer->phone }}
                        @endif

                    </div>

                </div>


                <div class="text-sm text-zinc-500">

                    {{ $customer->connections_count }}
                    connection(s)

                </div>

            </button>

        @empty

            <div class="p-6 text-center text-zinc-500">
                No customers found.
            </div>

        @endforelse

    </div>


    {{-- Selected customer account --}}
    @if ($selectedCustomer)

        <div class="space-y-6 rounded-lg border p-5">


            {{-- Account heading --}}
            <div
                class="flex items-start justify-between gap-4"
            >

                <div>

                    <flux:heading size="lg">
                        {{ $selectedCustomer->name }}
                    </flux:heading>

                    <flux:text>
                        {{ $selectedCustomer
                            ->customer_number }}
                    </flux:text>

                </div>


                <flux:button
                    size="sm"
                    variant="ghost"
                    wire:click="closeCustomer"
                >
                    Close
                </flux:button>

            </div>

            {{-- Account summary --}}
            <livewire:admin.billing.account-summary
                :customer-id="$selectedCustomer->id"
                :key="'account-summary-'.$selectedCustomer->id"
            />


            {{-- Connections --}}
            <div>

                <flux:heading size="sm">
                    Connections
                </flux:heading>

                <div class="mt-3 space-y-2">

                    @forelse (
                        $selectedCustomer->connections
                        as $connection
                    )

                        <div
                            class="
                                flex
                                items-center
                                justify-between
                                rounded-lg
                                border
                                p-3
                            "
                        >

                            <div>

                                <div class="font-medium">
                                    {{ $connection
                                        ->connection_number }}
                                </div>

                                <div
                                    class="
                                        text-sm
                                        text-zinc-500
                                    "
                                >
                                    {{ $connection->zone
                                        ?? 'No zone'
                                    }}
                                </div>

                            </div>

                            <div class="text-sm">
                                {{ $connection->status }}
                            </div>

                        </div>

                    @empty

                        <div class="text-sm text-zinc-500">
                            No connections.
                        </div>

                    @endforelse

                </div>

            </div>

            {{-- Account adjustment --}}
            <livewire:admin.billing.record-account-adjustment
                :customer-id="$selectedCustomer->id"
                :key="'account-adjustment-'.$selectedCustomer->id"
            />

            {{-- Account statement --}}
            <livewire:admin.billing.account-statement
                :customer-id="$selectedCustomer->id"
                :key="'account-statement-'.$selectedCustomer->id"
            />

            {{-- Bills --}}
            <livewire:admin.billing.account-bills
                :customer-id="$selectedCustomer->id"
                :key="'account-bills-'.$selectedCustomer->id"
            />

            {{-- Payments --}}
            <livewire:admin.billing.account-payments
                :customer-id="$selectedCustomer->id"
                :key="'account-payments-'.$selectedCustomer->id"
            />

        </div>

    @endif

</div>