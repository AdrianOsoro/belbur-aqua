<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    public bool $showConnectionForm = false;

    public string $connectionNumber = '';
    public string $zone = '';
    public string $address = '';
    public string $connectedAt = '';

    public string $meterNumber = '';
    public string $initialReading = '0.0000';

    public function createCustomer(): void
    {
        $this->resetForm();

        $this->showForm = true;
    }

    public function editCustomer(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);

        $this->editingCustomerId = $customer->id;
        $this->customerNumber = $customer->customer_number;
        $this->name = $customer->name;
        $this->phone = $customer->phone ?? '';
        $this->status = $customer->status;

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
                Rule::unique('customers', 'customer_number')
                    ->ignore($this->editingCustomerId),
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
                Rule::in(['ACTIVE', 'INACTIVE']),
            ],
        ]);

        $customer = $this->editingCustomerId
            ? Customer::findOrFail($this->editingCustomerId)
            : new Customer();

        $customer->customer_number =
            trim($validated['customerNumber']);

        $customer->name =
            trim($validated['name']);

        $customer->phone =
            filled($validated['phone'])
                ? trim($validated['phone'])
                : null;

        $customer->status =
            $validated['status'];

        $customer->save();

        $this->selectedCustomerId = $customer->id;

        $this->successMessage =
            $this->editingCustomerId
                ? 'Customer updated successfully.'
                : 'Customer created successfully.';

        $this->resetForm();
    }

        public function createConnection(): void
    {
        if (! $this->selectedCustomerId) {
            return;
        }

        $this->resetConnectionForm();

        $this->connectedAt = now()->toDateString();
        $this->showConnectionForm = true;
        $this->successMessage = null;
    }

    public function cancelConnectionForm(): void
    {
        $this->resetConnectionForm();
    }

    private function resetConnectionForm(): void
    {
        $this->showConnectionForm = false;

        $this->connectionNumber = '';
        $this->zone = '';
        $this->address = '';
        $this->connectedAt = '';

        $this->meterNumber = '';
        $this->initialReading = '0.0000';

        $this->resetValidation();
    }

    public function saveConnection(): void
    {
        if (! $this->selectedCustomerId) {
            return;
        }

        $validated = $this->validate([
            'connectionNumber' => [
                'required',
                'string',
                'max:30',
                Rule::unique('connections', 'connection_number'),
            ],

            'zone' => [
                'nullable',
                'string',
                'max:100',
            ],

            'address' => [
                'nullable',
                'string',
            ],

            'connectedAt' => [
                'required',
                'date',
            ],

            'meterNumber' => [
                'required',
                'string',
                'max:50',
                Rule::unique('meters', 'meter_number'),
            ],

            'initialReading' => [
                'required',
                'numeric',
                'min:0',
            ],
        ]);

        $customer = Customer::findOrFail(
            $this->selectedCustomerId
        );

        DB::transaction(function () use (
            $validated,
            $customer
        ) {
            $connection = Connection::create([
                'connection_number' =>
                    trim($validated['connectionNumber']),

                'customer_id' => $customer->id,

                'zone' =>
                    filled($validated['zone'])
                        ? trim($validated['zone'])
                        : null,

                'address' =>
                    filled($validated['address'])
                        ? trim($validated['address'])
                        : null,

                'connected_at' =>
                    $validated['connectedAt'],

                'status' => 'ACTIVE',
            ]);

            $meter = Meter::create([
                'meter_number' =>
                    trim($validated['meterNumber']),

                'status' => 'INSTALLED',
            ]);

            MeterInstallation::create([
                'connection_id' => $connection->id,
                'meter_id' => $meter->id,

                'installed_at' =>
                    $validated['connectedAt'],

                'initial_reading' =>
                    $validated['initialReading'],

                'created_by' => Auth::id(),
            ]);
        });

        $this->successMessage =
            'Connection and meter installed successfully.';

        $this->resetConnectionForm();
    }

    public function selectCustomer(int $customerId): void
    {
        $this->selectedCustomerId = $customerId;

        $this->showForm = false;
        $this->successMessage = null;
    }

    public function closeCustomer(): void
    {
        $this->selectedCustomerId = null;
        $this->successMessage = null;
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

    public function with(): array
    {
        $query = Customer::query()
            ->withCount('connections')
            ->orderBy('name');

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
                    );
            });
        }

        $customers = $query
            ->limit(50)
            ->get();

        $selectedCustomer = null;

        if ($this->selectedCustomerId) {
            $selectedCustomer = Customer::query()
            ->with([
                'connections' => fn ($query) =>
                    $query
                        ->with([
                            'meterInstallations.meter',
                        ])
                        ->orderBy('connection_number'),
            ])
            ->find($this->selectedCustomerId);
        }

        return [
            'customers' => $customers,
            'selectedCustomer' => $selectedCustomer,
        ];
    }
};
?>

<div class="space-y-6">

    <div class="flex items-start justify-between gap-4">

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

    @if ($successMessage)
        <div class="rounded-lg border p-4">
            {{ $successMessage }}
        </div>
    @endif

    {{-- Create / edit form --}}
    @if ($showForm)

        <form
            wire:submit="saveCustomer"
            class="space-y-4 rounded-lg border p-5"
        >

            <flux:heading size="lg">
                {{ $editingCustomerId
                    ? 'Edit Customer'
                    : 'Add Customer' }}
            </flux:heading>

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

            <flux:input
                wire:model="name"
                label="Customer Name"
            />

            @error('name')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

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

            <flux:select
                wire:model="status"
                label="Status"
            >
                <flux:select.option value="ACTIVE">
                    Active
                </flux:select.option>

                <flux:select.option value="INACTIVE">
                    Inactive
                </flux:select.option>
            </flux:select>

            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >
                    {{ $editingCustomerId
                        ? 'Save Changes'
                        : 'Create Customer' }}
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

    {{-- Customer details --}}
    @if ($selectedCustomer && ! $showForm)

<div class="space-y-5 rounded-lg border p-5">

    {{-- Customer heading and actions --}}
    <div class="flex items-start justify-between gap-4">

        <div>
            <flux:heading size="lg">
                {{ $selectedCustomer->name }}
            </flux:heading>

            <flux:text>
                {{ $selectedCustomer->customer_number }}
            </flux:text>
        </div>

        <div class="flex gap-2">

            <flux:button
                size="sm"
                variant="primary"
                wire:click="createConnection"
            >
                Add Connection
            </flux:button>

            <flux:button
                size="sm"
                wire:click="editCustomer({{ $selectedCustomer->id }})"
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
    <div class="grid gap-4 md:grid-cols-3">

        <div>
            <div class="text-sm text-zinc-500">
                Phone
            </div>

            <div>
                {{ $selectedCustomer->phone ?? '—' }}
            </div>
        </div>

        <div>
            <div class="text-sm text-zinc-500">
                Status
            </div>

            <div>
                {{ $selectedCustomer->status }}
            </div>
        </div>

        <div>
            <div class="text-sm text-zinc-500">
                Connections
            </div>

            <div>
                {{ $selectedCustomer->connections->count() }}
            </div>
        </div>

    </div>

    {{-- New connection + meter form --}}
    @if ($showConnectionForm)

        <form
            wire:submit="saveConnection"
            class="space-y-5 rounded-lg border p-5"
        >

            <flux:heading size="lg">
                New Water Connection
            </flux:heading>

            <flux:text>
                Create the customer's premises connection
                and install its initial meter.
            </flux:text>

            <div class="grid gap-4 md:grid-cols-2">

                <flux:input
                    wire:model="connectionNumber"
                    label="Connection Number"
                    placeholder="e.g. CON-002"
                />

                <flux:input
                    wire:model="connectedAt"
                    type="date"
                    label="Connection Date"
                />

                <flux:input
                    wire:model="zone"
                    label="Zone"
                    placeholder="e.g. Zone A"
                />

                <flux:input
                    wire:model="address"
                    label="Premises / Address"
                />

            </div>

            <div class="border-t pt-5">

                <flux:heading size="sm">
                    Meter Installation
                </flux:heading>

                <div class="mt-4 grid gap-4 md:grid-cols-2">

                    <flux:input
                        wire:model="meterNumber"
                        label="Meter Number"
                        placeholder="e.g. MTR-002"
                    />

                    <flux:input
                        wire:model="initialReading"
                        label="Initial Meter Reading"
                        type="number"
                        min="0"
                        step="0.0001"
                    />

                </div>

            </div>

            @error('connectionNumber')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            @error('connectedAt')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            @error('meterNumber')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            @error('initialReading')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >
                    Create Connection & Install Meter
                </flux:button>

                <flux:button
                    type="button"
                    variant="ghost"
                    wire:click="cancelConnectionForm"
                >
                    Cancel
                </flux:button>

            </div>

        </form>

    @endif

    {{-- Existing connections --}}
    <div class="space-y-3">

        <flux:heading size="sm">
            Water Connections
        </flux:heading>

        @forelse (
            $selectedCustomer->connections
            as $connection
        )

            @php
                $activeInstallation = $connection
                    ->meterInstallations
                    ->firstWhere('removed_at', null);
            @endphp

            <div class="rounded-lg border p-4">

                <div class="font-semibold">
                    {{ $connection->connection_number }}
                </div>

                <div class="mt-1 text-sm text-zinc-500">

                    {{ $connection->zone ?? 'No zone' }}

                    ·

                    {{ $connection->status }}

                </div>

                @if ($connection->address)

                    <div class="mt-2 text-sm">
                        {{ $connection->address }}
                    </div>

                @endif

                @if ($activeInstallation)

                    <div class="mt-3 border-t pt-3">

                        <div class="text-sm text-zinc-500">
                            Active Meter
                        </div>

                        <div class="font-medium">
                            {{ $activeInstallation->meter->meter_number }}
                        </div>

                        <div class="mt-1 text-sm text-zinc-500">
                            Initial reading:
                            {{ number_format(
                                (float) $activeInstallation->initial_reading,
                                4
                            ) }}
                        </div>

                    </div>

                @else

                    <div class="mt-3 text-sm text-red-600">
                        No active meter installed.
                    </div>

                @endif

            </div>

        @empty

            <div class="text-sm text-zinc-500">
                This customer has no water connections yet.
            </div>

        @endforelse

    </div>

</div>

@endif

    {{-- Customer list --}}
    <div class="space-y-4">

        <flux:input
            wire:model.live.debounce.300ms="search"
            label="Search customers"
            placeholder="Name, customer number or phone"
        />

        <div class="overflow-hidden rounded-lg border">

            @forelse ($customers as $customer)

                <button
                    type="button"
                    wire:click="selectCustomer({{ $customer->id }})"
                    class="flex w-full items-center justify-between border-b p-4 text-left last:border-b-0 hover:bg-zinc-50 dark:hover:bg-zinc-800"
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

                    <div class="text-right">

                        <div class="text-sm">
                            {{ $customer->status }}
                        </div>

                        <div class="text-sm text-zinc-500">
                            {{ $customer->connections_count }}
                            connection(s)
                        </div>

                    </div>

                </button>

            @empty

                <div class="p-6 text-center text-zinc-500">
                    No customers found.
                </div>

            @endforelse

        </div>

    </div>

</div>