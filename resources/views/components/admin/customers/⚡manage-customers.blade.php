<?php

use App\Models\Customer;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public string $search = '';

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
        /*
         * Customer list.
         *
         * We only ask PostgreSQL for the number
         * of connections here.
         *
         * The CustomerConnections child component
         * is responsible for loading the actual
         * connection and meter records.
         */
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


        $customers = $query
            ->limit(50)
            ->get();


        /*
         * Selected customer.
         *
         * Notice that we DO NOT load:
         *
         * connections
         * meters
         * meter installations
         *
         * here anymore.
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
            'customers' =>
                $customers,

            'selectedCustomer' =>
                $selectedCustomer,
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
         Customer search/list
         ===================================================== --}}

    <section class="ba-card">
        <div class="ba-cardtop"><div><h2>Customer directory</h2><p class="ba-subtitle">People at the heart of your business</p></div><span class="ba-pill">{{ count($customers) }} shown · Up to 50 results</span></div>
        <div style="padding:0 24px 20px;max-width:420px"><flux:input wire:model.live.debounce.300ms="search" label="Search customers" placeholder="Name, customer number or phone" /></div>
        <div class="ba-tablewrap"><table class="ba-table"><thead><tr><th>Customer</th><th>Phone</th><th>Connections</th><th>Status</th><th>Action</th></tr></thead><tbody>
            @forelse ($customers as $customer)
                <tr wire:key="customer-row-{{ $customer->id }}"><td><strong>{{ $customer->name }}</strong><small>{{ $customer->customer_number }}</small></td><td>{{ $customer->phone ?: '—' }}</td><td>{{ $customer->connections_count }} connection(s)</td><td><span class="ba-badge {{ $customer->status === 'ACTIVE' ? '' : 'inactive' }}">{{ ucfirst(strtolower($customer->status)) }}</span></td><td><button type="button" class="ba-link" wire:click="selectCustomer({{ $customer->id }})">Manage →</button></td></tr>
            @empty
                <tr><td colspan="5" style="padding:35px;text-align:center;color:var(--ba-muted)">No customers found.</td></tr>
            @endforelse
        </tbody></table></div>
    </section>
</div>
