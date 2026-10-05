<?php

use App\Models\Customer;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';


    public function updatedSearch(): void
    {
        $this->resetPage();
    }


    public function with(): array
    {
        $search = trim($this->search);

        $customers = Customer::query()
            ->withCount('connections')
            ->when(
                filled($search),
                function ($query) use ($search) {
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
            )
            ->orderBy('name')
            ->paginate(25);

        return [
            'customers' => $customers,
        ];
    }
};

?>

<div class="space-y-6">

    {{-- =====================================================
        PAGE HEADING
    ====================================================== --}}

    <div>
        <flux:heading size="xl">
            Customer Accounts
        </flux:heading>

        <flux:text class="mt-2">
            Search and open a customer account to view
            bills, payments and account history.
        </flux:text>
    </div>


    {{-- =====================================================
        SEARCH
    ====================================================== --}}

    <flux:input
        wire:model.live.debounce.300ms="search"
        label="Search customer accounts"
        placeholder="Name, customer number or phone"
    />


    {{-- =====================================================
        ACCOUNT DIRECTORY
    ====================================================== --}}

    <div class="overflow-hidden rounded-xl border">

        {{-- Table heading --}}
        <div
            class="
                hidden
                grid-cols-[minmax(0,2fr)_minmax(140px,1fr)_120px_44px]
                gap-4
                border-b
                bg-zinc-50
                px-4
                py-3
                text-xs
                font-semibold
                uppercase
                tracking-wide
                text-zinc-500
                md:grid
            "
        >
            <div>Customer</div>

            <div>Customer number</div>

            <div>Connections</div>

            <div></div>
        </div>


        {{-- Accounts --}}
        @forelse ($customers as $customer)

            <a
                href="{{
                    route(
                        'admin.billing.accounts.show',
                        $customer
                    )
                }}"
                wire:navigate
                class="
                    grid
                    grid-cols-[minmax(0,1fr)_auto]
                    items-center
                    gap-4
                    border-b
                    px-4
                    py-4
                    transition
                    last:border-b-0
                    hover:bg-zinc-50
                    dark:hover:bg-zinc-800
                    md:grid-cols-[minmax(0,2fr)_minmax(140px,1fr)_120px_44px]
                "
            >

                {{-- Customer --}}
                <div class="min-w-0">

                    <div class="font-semibold">
                        {{ $customer->name }}
                    </div>

                    @if ($customer->phone)

                        <div
                            class="
                                mt-1
                                truncate
                                text-sm
                                text-zinc-500
                            "
                        >
                            {{ $customer->phone }}
                        </div>

                    @endif

                </div>


                {{-- Customer number --}}
                <div
                    class="
                        hidden
                        text-sm
                        text-zinc-600
                        md:block
                    "
                >
                    {{ $customer->customer_number }}
                </div>


                {{-- Connections --}}
                <div
                    class="
                        hidden
                        text-sm
                        text-zinc-500
                        md:block
                    "
                >
                    {{ $customer->connections_count }}
                </div>


                {{-- Arrow --}}
                <div
                    class="
                        flex
                        items-center
                        justify-end
                        text-zinc-400
                    "
                >
                    <flux:icon
                        name="chevron-right"
                        class="size-5"
                    />
                </div>

            </a>

        @empty

            <div
                class="
                    p-8
                    text-center
                    text-sm
                    text-zinc-500
                "
            >
                No customer accounts found.
            </div>

        @endforelse

    </div>


    {{-- =====================================================
        PAGINATION
    ====================================================== --}}

    @if ($customers->hasPages())

        <div>
            {{ $customers->links() }}
        </div>

    @endif

</div>