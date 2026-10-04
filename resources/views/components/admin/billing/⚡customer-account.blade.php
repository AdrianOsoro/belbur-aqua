<?php

use App\Models\Customer;
use App\Services\AccountService;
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


    public function with(
        AccountService $accountService
    ): array {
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
    
        $bills = collect();
    
        $payments = collect();
    
        $totalBilled = 0.0;
    
        $totalPaid = 0.0;
    
        $totalAllocated = 0.0;
    
        $unallocatedCredit = 0.0;
    
        $totalOutstanding = 0.0;
    
    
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
    
    
            if ($selectedCustomer) {
    
                $account =
                    $accountService->summary(
                        $selectedCustomer
                    );
    
    
                $bills =
                    $account['bills'];
    
                $payments =
                    $account['payments'];
    
                $totalBilled =
                    $account['total_billed'];
    
                $totalPaid =
                    $account[
                        'total_payments_received'
                    ];
    
                $totalAllocated =
                    $account['total_allocated'];
    
                $unallocatedCredit =
                    $account['unallocated_credit'];
    
                $totalOutstanding =
                    $account['total_outstanding'];
            }
        }
    
    
        return [
            'customers' =>
                $customers,
    
            'selectedCustomer' =>
                $selectedCustomer,
    
            'bills' =>
                $bills,
    
            'payments' =>
                $payments,
    
            'totalBilled' =>
                $totalBilled,
    
            'totalPaid' =>
                $totalPaid,
    
            'totalAllocated' =>
                $totalAllocated,
    
            'unallocatedCredit' =>
                $unallocatedCredit,
    
            'totalOutstanding' =>
                $totalOutstanding,
    
            'accountService' =>
                $accountService,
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
            <div
                class="
                    grid
                    gap-4
                    md:grid-cols-4
                "
            >

                <div class="rounded-lg border p-4">

                    <div class="text-sm text-zinc-500">
                        Total Billed
                    </div>

                    <div class="mt-1 text-xl font-semibold">
                        KES
                        {{ number_format(
                            $totalBilled,
                            2
                        ) }}
                    </div>

                </div>


                <div class="rounded-lg border p-4">

                    <div class="text-sm text-zinc-500">
                        Total Payments Received
                    </div>

                    <div class="mt-1 text-xl font-semibold">
                        KES
                        {{ number_format(
                            $totalPaid,
                            2
                        ) }}
                    </div>

                </div>


                <div class="rounded-lg border p-4">

                    <div class="text-sm text-zinc-500">
                        Outstanding Bills
                    </div>

                    <div class="mt-1 text-xl font-semibold">
                        KES
                        {{ number_format(
                            $totalOutstanding,
                            2
                        ) }}
                    </div>

                </div>

                <div class="rounded-lg border p-4">

                    <div class="text-sm text-zinc-500">
                        Unallocated Credit
                    </div>

                    <div class="mt-1 text-xl font-semibold">
                        KES
                        {{ number_format(
                            $unallocatedCredit,
                            2
                        ) }}
                    </div>
                 </div>
                

            </div>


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


            {{-- Bills --}}
            <div>

                <flux:heading size="sm">
                    Bills
                </flux:heading>


                <div
                    class="
                        mt-3
                        overflow-x-auto
                        rounded-lg
                        border
                    "
                >

                    <table class="w-full text-sm">

                        <thead
                            class="
                                border-b
                                text-left
                            "
                        >

                            <tr>

                                <th class="p-3">
                                    Period
                                </th>

                                <th class="p-3">
                                    Connection
                                </th>

                                <th class="p-3 text-right">
                                    Consumption
                                </th>

                                <th class="p-3 text-right">
                                    Bill
                                </th>

                                <th class="p-3 text-right">
                                    Paid
                                </th>

                                <th class="p-3 text-right">
                                    Outstanding
                                </th>

                                <th class="p-3">
                                    Status
                                </th>

                            </tr>

                        </thead>


                        <tbody>

                            @forelse ($bills as $bill)

                             
                            @php
                                $allocated =
                                    $accountService->billPaid($bill);

                                $outstanding =
                                    $accountService
                                        ->billOutstanding($bill);
                            @endphp

                                <tr class="border-b last:border-b-0">

                                    <td class="p-3">

                                        {{ $bill
                                            ->billing_period
                                            ->format('M Y') }}

                                    </td>


                                    <td class="p-3">

                                        {{ $bill
                                            ->connection
                                            ->connection_number }}

                                    </td>


                                    <td class="p-3 text-right">

                                        {{ number_format(
                                            (float) $bill
                                                ->consumption,
                                            4
                                        ) }}
                                        m³

                                    </td>


                                    <td class="p-3 text-right">

                                        KES
                                        {{ number_format(
                                            (float) $bill
                                                ->$bill->total_charges,
                                            2
                                        ) }}

                                    </td>


                                    <td class="p-3 text-right">

                                        KES
                                        {{ number_format(
                                            $allocated,
                                            2
                                        ) }}

                                    </td>


                                    <td class="p-3 text-right">

                                        KES
                                        {{ number_format(
                                            $outstanding,
                                            2
                                        ) }}

                                    </td>


                                    <td class="p-3">
                                        {{ $bill->status }}
                                    </td>

                                </tr>

                            @empty

                                <tr>

                                    <td
                                        colspan="7"
                                        class="
                                            p-6
                                            text-center
                                            text-zinc-500
                                        "
                                    >
                                        No bills recorded.
                                    </td>

                                </tr>

                            @endforelse

                        </tbody>

                    </table>

                </div>

            </div>


            {{-- Payments --}}
            <div>

                <flux:heading size="sm">
                    Payments
                </flux:heading>


                <div
                    class="
                        mt-3
                        overflow-x-auto
                        rounded-lg
                        border
                    "
                >

                    <table class="w-full text-sm">

                        <thead class="border-b text-left">

                            <tr>

                                <th class="p-3">
                                    Date
                                </th>

                                <th class="p-3">
                                    Method
                                </th>

                                <th class="p-3">
                                    Reference
                                </th>

                                <th class="p-3">
                                    Connection
                                </th>

                                <th class="p-3 text-right">
                                    Amount
                                </th>

                            </tr>

                        </thead>


                        <tbody>

                            @forelse ($payments as $payment)

                                <tr class="border-b last:border-b-0">

                                    <td class="p-3">

                                        {{ $payment
                                            ->paid_at
                                            ->format(
                                                'd M Y H:i'
                                            ) }}

                                    </td>


                                    <td class="p-3">
                                        {{ $payment->method }}
                                    </td>


                                    <td class="p-3">

                                        {{ $payment
                                            ->transaction_reference
                                            ?? '—'
                                        }}

                                    </td>


                                    <td class="p-3">

                                        {{ $payment->connection
                                            ? $payment
                                                ->connection
                                                ->connection_number
                                            : '—'
                                        }}

                                    </td>


                                    <td class="p-3 text-right">

                                        KES
                                        {{ number_format(
                                            (float) $payment
                                                ->amount,
                                            2
                                        ) }}

                                    </td>

                                </tr>

                            @empty

                                <tr>

                                    <td
                                        colspan="5"
                                        class="
                                            p-6
                                            text-center
                                            text-zinc-500
                                        "
                                    >
                                        No payments recorded.
                                    </td>

                                </tr>

                            @endforelse

                        </tbody>

                    </table>

                </div>

            </div>

        </div>

    @endif

</div>