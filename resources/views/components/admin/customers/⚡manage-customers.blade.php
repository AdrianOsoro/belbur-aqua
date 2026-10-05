<?php

use App\Models\Customer;
use App\Services\AccountService;
use Illuminate\Validation\Rule;
use Livewire\Component;


new class extends Component
{
    public string $search = '';

    public string $connectionFilter = 'ALL';

    public string $balanceFilter = 'ALL';

    public string $sort = 'NAME';

    public ?int $selectedCustomerId = null;

    public bool $showForm = false;

    public ?int $editingCustomerId = null;

    public string $customerNumber = '';

    public string $name = '';

    public string $phone = '';

    public string $status = 'ACTIVE';

    public ?string $successMessage = null;


    /*
    |--------------------------------------------------------------------------
    | Customer form actions
    |--------------------------------------------------------------------------
    */

    public function createCustomer(): void
    {
        $this->resetForm();

        $this->showForm = true;
        $this->successMessage = null;
    }


    public function editCustomer(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);

        $this->editingCustomerId = $customer->id;

        $this->customerNumber =
            $customer->customer_number;

        $this->name =
            $customer->name;

        $this->phone =
            $customer->phone ?? '';

        $this->status =
            $customer->status;

        $this->showForm = true;
        $this->successMessage = null;
    }


    public function saveCustomer(): void
    {
        $validated = $this->validate([
            'customerNumber' => [
                'required',
                'string',
                'max:30',

                Rule::unique(
                    'customers',
                    'customer_number'
                )->ignore(
                    $this->editingCustomerId
                ),
            ],

            'name' => [
                'required',
                'string',
                'max:150',
            ],

            'phone' => [
                'nullable',
                'string',
                'max:30',
            ],

            'status' => [
                'required',
                Rule::in([
                    'ACTIVE',
                    'INACTIVE',
                ]),
            ],
        ]);


        $customer = $this->editingCustomerId
            ? Customer::findOrFail(
                $this->editingCustomerId
            )
            : new Customer();


        $customer->customer_number =
            trim(
                $validated['customerNumber']
            );

        $customer->name =
            trim(
                $validated['name']
            );

        $customer->phone =
            filled($validated['phone'])
                ? trim($validated['phone'])
                : null;

        $customer->status =
            $validated['status'];


        $customer->save();


        /*
         * Keep this customer selected after
         * creating or editing it.
         */
        $this->selectedCustomerId =
            $customer->id;


        $this->successMessage =
            $this->editingCustomerId
                ? 'Customer updated successfully.'
                : 'Customer created successfully.';


        $this->resetForm();
    }


    /*
    |--------------------------------------------------------------------------
    | Customer selection
    |--------------------------------------------------------------------------
    */

    public function selectCustomer(
        int $customerId
    ): void {
        $this->selectedCustomerId =
            $customerId;

        $this->showForm = false;

        $this->successMessage = null;
    }


    public function closeCustomer(): void
    {
        $this->selectedCustomerId = null;

        $this->successMessage = null;

        $this->resetForm();
    }


    public function cancelForm(): void
    {
        $this->resetForm();
    }


    private function resetForm(): void
    {
        $this->showForm = false;

        $this->editingCustomerId = null;

        $this->customerNumber = '';

        $this->name = '';

        $this->phone = '';

        $this->status = 'ACTIVE';

        $this->resetValidation();
    }


    /*
    |--------------------------------------------------------------------------
    | Data supplied to the Blade template
    |--------------------------------------------------------------------------
    */

    public function with(): array
    {
        $accountService = app(AccountService::class);
    
        /*
         * Start with customers and their connections.
         *
         * Connections are eager loaded because the directory
         * needs to display and filter service status.
         */
        $query = Customer::query()
            ->with('connections')
            ->withCount('connections');
    
    
        /*
         * Search.
         *
         * Search customer information as well as connection
         * number, zone and address.
         */
        if (filled(trim($this->search))) {
            $search = trim($this->search);
    
            $query->where(function ($query) use ($search) {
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
                    )
                    ->orWhereHas(
                        'connections',
                        function ($query) use ($search) {
                            $query
                                ->where(
                                    'connection_number',
                                    'ilike',
                                    "%{$search}%"
                                )
                                ->orWhere(
                                    'zone',
                                    'ilike',
                                    "%{$search}%"
                                )
                                ->orWhere(
                                    'address',
                                    'ilike',
                                    "%{$search}%"
                                );
                        }
                    );
            });
        }
    
    
        /*
         * Connection/service filter.
         *
         * A customer may own more than one connection, so
         * these mean "has at least one connection with
         * this status".
         */
        if ($this->connectionFilter !== 'ALL') {
            $status = $this->connectionFilter;
    
            $query->whereHas(
                'connections',
                fn ($query) =>
                    $query->where('status', $status)
            );
        }
    
    
        /*
         * Retrieve the current result set.
         *
         * Balance filtering/sorting happens below because
         * AccountService is currently the authoritative
         * account ledger implementation.
         */
        $customers = $query->get();
    
    
        /*
         * Attach calculated account information.
         */
        $customers->each(
            function (Customer $customer) use ($accountService) {
                $customer->account_balance =
                    $accountService->accountBalance($customer);
    
                $customer->active_connections_count =
                    $customer->connections
                        ->where('status', 'ACTIVE')
                        ->count();
    
                $customer->disconnected_connections_count =
                    $customer->connections
                        ->where('status', 'DISCONNECTED')
                        ->count();
    
                $customer->pending_connections_count =
                    $customer->connections
                        ->where('status', 'PENDING')
                        ->count();
            }
        );
    
    
        /*
         * Account-position filter.
         *
         * Positive = customer owes Belbur.
         * Negative = customer has credit.
         */
        $customers = match ($this->balanceFilter) {
            'OWING' =>
                $customers
                    ->filter(
                        fn ($customer) =>
                            $customer->account_balance > 0.009
                    ),
    
            'HIGH_BALANCE' =>
                $customers
                    ->filter(
                        fn ($customer) =>
                            $customer->account_balance >= 10000
                    ),
    
            'CREDIT' =>
                $customers
                    ->filter(
                        fn ($customer) =>
                            $customer->account_balance < -0.009
                    ),
    
            'CLEAR' =>
                $customers
                    ->filter(
                        fn ($customer) =>
                            abs($customer->account_balance) <= 0.009
                    ),
    
            default => $customers,
        };
    
    
        /*
         * Sorting.
         */
        $customers = match ($this->sort) {
            'BALANCE_HIGH' =>
                $customers->sortByDesc('account_balance'),
    
            'BALANCE_LOW' =>
                $customers->sortBy('account_balance'),
    
            'NEWEST' =>
                $customers->sortByDesc('created_at'),
    
            default =>
                $customers->sortBy(
                    fn ($customer) =>
                        strtolower($customer->name)
                ),
        };
    
    
        $customers = $customers
            ->take(50)
            ->values();
    
    
        /*
         * Directory summary cards.
         *
         * These intentionally describe the entire customer
         * database, not only the currently filtered list.
         */
        $allCustomers = Customer::query()
            ->with('connections')
            ->get();
    
        $allCustomers->each(
            function (Customer $customer) use ($accountService) {
                $customer->directory_balance =
                    $accountService->accountBalance($customer);
            }
        );
    
        $stats = [
            'total' =>
                $allCustomers->count(),
    
            'connected' =>
                $allCustomers
                    ->filter(
                        fn ($customer) =>
                            $customer->connections
                                ->contains('status', 'ACTIVE')
                    )
                    ->count(),
    
            'disconnected' =>
                $allCustomers
                    ->filter(
                        fn ($customer) =>
                            $customer->connections
                                ->contains(
                                    'status',
                                    'DISCONNECTED'
                                )
                    )
                    ->count(),
    
            'owing' =>
                $allCustomers
                    ->filter(
                        fn ($customer) =>
                            $customer->directory_balance > 0.009
                    )
                    ->count(),
    
            'credit' =>
                $allCustomers
                    ->filter(
                        fn ($customer) =>
                            $customer->directory_balance < -0.009
                    )
                    ->count(),
    
            'total_outstanding' =>
                $allCustomers->sum(
                    fn ($customer) =>
                        max(
                            0,
                            $customer->directory_balance
                        )
                ),
        ];
    
    
        /*
         * Selected customer.
         */
        $selectedCustomer = null;
    
        if ($this->selectedCustomerId) {
            $selectedCustomer =
                Customer::query()
                    ->withCount('connections')
                    ->find(
                        $this->selectedCustomerId
                    );
        }
    
    
        return [
            'customers' => $customers,
            'selectedCustomer' => $selectedCustomer,
            'stats' => $stats,
        ];
    }
};

?>


<div class="space-y-6">

    {{-- =====================================================
         Page heading
         ===================================================== --}}

    <div
        class="flex items-start justify-between gap-4"
    >

        <div>

            <flux:heading size="xl">
                Customers
            </flux:heading>

            <flux:text class="mt-2">
                Manage Belbur Aqua customer records.
            </flux:text>

        </div>


        <flux:button
            variant="primary"
            wire:click="createCustomer"
        >
            Add Customer
        </flux:button>

    </div>


    {{-- =====================================================
         Success message
         ===================================================== --}}

    @if ($successMessage)

        <div class="rounded-lg border p-4">
            {{ $successMessage }}
        </div>

    @endif


    {{-- =====================================================
         Create / edit customer form
         ===================================================== --}}

    @if ($showForm)

        <form
            wire:submit="saveCustomer"
            class="space-y-4 rounded-lg border p-5"
        >

            <flux:heading size="lg">

                {{ $editingCustomerId
                    ? 'Edit Customer'
                    : 'Add Customer'
                }}

            </flux:heading>


            {{-- Customer number --}}

            <flux:input
                wire:model="customerNumber"
                label="Customer Number"
                placeholder="e.g. CUST-001"
            />

            @error('customerNumber')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            {{-- Name --}}

            <flux:input
                wire:model="name"
                label="Customer Name"
            />

            @error('name')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            {{-- Phone --}}

            <flux:input
                wire:model="phone"
                label="Phone"
                placeholder="e.g. 0720550358"
            />

            @error('phone')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            {{-- Status --}}

            <flux:select
                wire:model="status"
                label="Status"
            >

                <flux:select.option
                    value="ACTIVE"
                >
                    Active
                </flux:select.option>

                <flux:select.option
                    value="INACTIVE"
                >
                    Inactive
                </flux:select.option>

            </flux:select>


            @error('status')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            {{-- Form buttons --}}

            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >

                    {{ $editingCustomerId
                        ? 'Save Changes'
                        : 'Create Customer'
                    }}

                </flux:button>


                <flux:button
                    type="button"
                    variant="ghost"
                    wire:click="cancelForm"
                >
                    Cancel
                </flux:button>

            </div>

        </form>

    @endif


    {{-- =====================================================
         Selected customer
         ===================================================== --}}

    @if ($selectedCustomer && ! $showForm)

        <div
            class="space-y-6 rounded-lg border p-5"
        >

            {{-- Customer heading --}}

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


                <div class="flex gap-2">

                    <flux:button
                        size="sm"
                        wire:click="
                            editCustomer(
                                {{ $selectedCustomer->id }}
                            )
                        "
                    >
                        Edit
                    </flux:button>


                    <flux:button
                        size="sm"
                        variant="ghost"
                        wire:click="closeCustomer"
                    >
                        Close
                    </flux:button>

                </div>

            </div>


            {{-- Customer information --}}

            <div
                class="grid gap-4 md:grid-cols-3"
            >

                <div>

                    <div
                        class="text-sm text-zinc-500"
                    >
                        Phone
                    </div>

                    <div>
                        {{ $selectedCustomer->phone
                            ?? '—'
                        }}
                    </div>

                </div>


                <div>

                    <div
                        class="text-sm text-zinc-500"
                    >
                        Status
                    </div>

                    <div>
                        {{ $selectedCustomer->status }}
                    </div>

                </div>


                <div>

                    <div
                        class="text-sm text-zinc-500"
                    >
                        Connections
                    </div>

                    <div>
                        {{ $selectedCustomer
                            ->connections_count }}
                    </div>

                </div>

            </div>


            {{-- =================================================
                 Child Livewire component(customers-connections.blade.php)

                 EVERYTHING related to:
                 - connections
                 - meters
                 - meter installations

                 now belongs to this component.
                 ================================================= --}}

            <div class="border-t pt-5">

                <livewire:admin.customers.customer-connections
                    :customer-id="$selectedCustomer->id"
                    :key="'customer-connections-'.$selectedCustomer->id"
                />

            </div>

        </div>

    @endif


    {{-- =====================================================
     Customer directory
     ===================================================== --}}

<section class="ba-card">

    <div class="ba-cardtop">
        <div>
            <h2>Customer directory</h2>

            <p class="ba-subtitle">
                Find customers by account, balance and
                water-service status
            </p>
        </div>

        <span class="ba-pill">
            {{ count($customers) }} shown
        </span>
    </div>


    {{-- Summary cards --}}

    <div
        class="grid gap-3 px-6 pb-5
               sm:grid-cols-2 lg:grid-cols-5"
    >

        <button
            type="button"
            wire:click="
                $set('balanceFilter', 'ALL');
                $set('connectionFilter', 'ALL')
            "
            class="rounded-xl border p-4 text-left"
        >
            <div class="text-2xl font-semibold">
                {{ $stats['total'] }}
            </div>

            <div class="text-sm text-zinc-500">
                Total customers
            </div>
        </button>


        <button
            type="button"
            wire:click="
                $set('connectionFilter', 'ACTIVE')
            "
            class="rounded-xl border p-4 text-left"
        >
            <div class="text-2xl font-semibold">
                {{ $stats['connected'] }}
            </div>

            <div class="text-sm text-zinc-500">
                Connected
            </div>
        </button>


        <button
            type="button"
            wire:click="
                $set('connectionFilter', 'DISCONNECTED')
            "
            class="rounded-xl border p-4 text-left"
        >
            <div class="text-2xl font-semibold">
                {{ $stats['disconnected'] }}
            </div>

            <div class="text-sm text-zinc-500">
                Disconnected
            </div>
        </button>


        <button
            type="button"
            wire:click="
                $set('balanceFilter', 'OWING')
            "
            class="rounded-xl border p-4 text-left"
        >
            <div
                class="text-2xl font-semibold text-red-600"
            >
                {{ $stats['owing'] }}
            </div>

            <div class="text-sm text-zinc-500">
                Customers owing
            </div>
        </button>


        <button
            type="button"
            wire:click="
                $set('balanceFilter', 'CREDIT')
            "
            class="rounded-xl border p-4 text-left"
        >
            <div
                class="text-2xl font-semibold text-emerald-600"
            >
                {{ $stats['credit'] }}
            </div>

            <div class="text-sm text-zinc-500">
                In credit
            </div>
        </button>

    </div>


    {{-- Total outstanding --}}

    <div class="px-6 pb-5">
        <div
            class="rounded-xl border border-red-200
                   bg-red-50 p-4"
        >
            <div class="text-sm text-red-700">
                Total customer balances outstanding
            </div>

            <div
                class="mt-1 text-xl font-semibold
                       text-red-700"
            >
                KES
                {{ number_format(
                    $stats['total_outstanding'],
                    2
                ) }}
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

    <div
        class="grid gap-4 px-6 pb-6
               md:grid-cols-3"
    >

        <flux:select
            wire:model.live="connectionFilter"
            label="Connection status"
        >

            <flux:select.option value="ALL">
                All connections
            </flux:select.option>

            <flux:select.option value="ACTIVE">
                Connected
            </flux:select.option>

            <flux:select.option value="DISCONNECTED">
                Disconnected
            </flux:select.option>

            <flux:select.option value="PENDING">
                Pending
            </flux:select.option>

        </flux:select>


        <flux:select
            wire:model.live="balanceFilter"
            label="Account position"
        >

            <flux:select.option value="ALL">
                All balances
            </flux:select.option>

            <flux:select.option value="OWING">
                Owes money
            </flux:select.option>

            <flux:select.option value="HIGH_BALANCE">
                High balance (KES 10,000+)
            </flux:select.option>

            <flux:select.option value="CREDIT">
                In credit
            </flux:select.option>

            <flux:select.option value="CLEAR">
                Clear balance
            </flux:select.option>

        </flux:select>


        <flux:select
            wire:model.live="sort"
            label="Sort by"
        >

            <flux:select.option value="NAME">
                Name A–Z
            </flux:select.option>

            <flux:select.option value="BALANCE_HIGH">
                Highest outstanding
            </flux:select.option>

            <flux:select.option value="BALANCE_LOW">
                Highest credit
            </flux:select.option>

            <flux:select.option value="NEWEST">
                Newest customer
            </flux:select.option>

        </flux:select>

    </div>


    {{-- Table --}}

    <div class="ba-tablewrap">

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

                @forelse ($customers as $customer)

                    <tr
                        wire:key="
                            customer-row-{{ $customer->id }}
                        "
                    >

                        {{-- Customer --}}

                        <td>
                            <strong>
                                {{ $customer->name }}
                            </strong>

                            <small>
                                {{ $customer->customer_number }}
                            </small>
                        </td>


                        {{-- Phone --}}

                        <td>
                            {{ $customer->phone ?: '—' }}
                        </td>


                        {{-- Connection/service --}}

                        <td>

                            @if (
                                $customer
                                    ->active_connections_count > 0
                            )

                                <span
                                    class="inline-flex rounded-full
                                           bg-emerald-50 px-2.5
                                           py-1 text-xs font-medium
                                           text-emerald-700"
                                >
                                    Connected
                                </span>

                            @elseif (
                                $customer
                                    ->disconnected_connections_count > 0
                            )

                                <span
                                    class="inline-flex rounded-full
                                           bg-red-50 px-2.5 py-1
                                           text-xs font-medium
                                           text-red-700"
                                >
                                    Disconnected
                                </span>

                            @elseif (
                                $customer
                                    ->pending_connections_count > 0
                            )

                                <span
                                    class="inline-flex rounded-full
                                           bg-amber-50 px-2.5 py-1
                                           text-xs font-medium
                                           text-amber-700"
                                >
                                    Pending
                                </span>

                            @else

                                <span class="text-zinc-500">
                                    No connection
                                </span>

                            @endif

                            <small>
                                {{ $customer->connections_count }}
                                connection(s)
                            </small>

                        </td>


                        {{-- Account balance --}}

                        <td>

                            @if (
                                $customer->account_balance >= 10000
                            )

                                <span
                                    class="inline-flex rounded-lg
                                           bg-red-100 px-2.5 py-1.5
                                           font-semibold text-red-700"
                                >
                                    KES
                                    {{ number_format(
                                        $customer->account_balance,
                                        2
                                    ) }}
                                    owed
                                </span>

                            @elseif (
                                $customer->account_balance > 0.009
                            )

                                <span
                                    class="font-semibold text-red-600"
                                >
                                    KES
                                    {{ number_format(
                                        $customer->account_balance,
                                        2
                                    ) }}
                                    owed
                                </span>

                            @elseif (
                                $customer->account_balance < -0.009
                            )

                                <span
                                    class="inline-flex rounded-lg
                                           bg-emerald-50 px-2.5
                                           py-1.5 font-semibold
                                           text-emerald-700"
                                >
                                    KES
                                    {{ number_format(
                                        abs(
                                            $customer
                                                ->account_balance
                                        ),
                                        2
                                    ) }}
                                    credit
                                </span>

                            @else

                                <span class="text-zinc-500">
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
                                        $customer->status === 'ACTIVE'
                                            ? ''
                                            : 'inactive'
                                    }}
                                "
                            >
                                {{
                                    ucfirst(
                                        strtolower(
                                            $customer->status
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
                        <td
                            colspan="6"
                            style="
                                padding:35px;
                                text-align:center;
                                color:var(--ba-muted)
                            "
                        >
                            No customers match these filters.
                        </td>
                    </tr>

                @endforelse

            </tbody>

        </table>

    </div>

</section>
</div>
