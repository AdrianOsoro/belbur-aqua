<?php

use App\Models\Customer;
use App\Queries\CustomerDirectory;
use App\Services\CustomerConnectionLifecycleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;
    
    /*
    |--------------------------------------------------------------------------
    | Directory filters
    |--------------------------------------------------------------------------
    */

    public string $search = '';

    public string $customerStatusFilter = 'ACTIVE';

    public string $connectionFilter = 'ALL';

    public string $balanceFilter = 'ALL';

    public string $sort = 'NAME';


    /*
    |--------------------------------------------------------------------------
    | Customer selection
    |--------------------------------------------------------------------------
    */

    public ?int $selectedCustomerId = null;


    /*
    |--------------------------------------------------------------------------
    | Create / edit form
    |--------------------------------------------------------------------------
    */

    public bool $showForm = false;

    public ?int $editingCustomerId = null;

    public string $name = '';

    public string $phone = '';

    public string $status = 'ACTIVE';


    /*
    |--------------------------------------------------------------------------
    | Deactivation confirmation
    |--------------------------------------------------------------------------
    */

    public bool $showDeactivateConfirmation = false;

    public ?int $deactivatingCustomerId = null;


    /*
    |--------------------------------------------------------------------------
    | Messages
    |--------------------------------------------------------------------------
    */

    public ?string $successMessage = null;

    public ?string $actionError = null;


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
        $this->actionError = null;
    }


    public function editCustomer(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);

        $this->editingCustomerId = $customer->id;

        $this->name =
            $customer->name;

        $this->phone =
            $customer->phone ?? '';

        $this->status =
            $customer->status;

        $this->showForm = true;

        $this->successMessage = null;
        $this->actionError = null;

        $this->cancelDeactivateCustomer();
    }


    public function saveCustomer(): void
    {
        $validated = $this->validate([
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
    
    
        $customer = app(CustomerConnectionLifecycleService::class)->saveCustomer(
            $this->editingCustomerId,
            [
                'name' => trim($validated['name']),
                'phone' => filled($validated['phone']) ? trim($validated['phone']) : null,
                'status' => $validated['status'],
            ],
            Auth::user(),
        );

        $this->selectedCustomerId =
            $customer->id;


        $this->successMessage =
            $this->editingCustomerId
                ? 'Customer updated successfully.'
                : 'Customer created successfully.';

        $this->dispatch('toast', message: $this->successMessage, type: 'success');

        $this->actionError = null;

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
        $this->actionError = null;

        $this->cancelDeactivateCustomer();

        $this->dispatch('customer-selected');
    }


    public function closeCustomer(): void
    {
        $this->selectedCustomerId = null;

        $this->successMessage = null;
        $this->actionError = null;

        $this->resetForm();

        $this->cancelDeactivateCustomer();
    }


    public function cancelForm(): void
    {
        $this->resetForm();
    }


    private function resetForm(): void
    {
        $this->showForm = false;

        $this->editingCustomerId = null;

        $this->name = '';

        $this->phone = '';

        $this->status = 'ACTIVE';

        $this->resetValidation();
    }


    /*
    |--------------------------------------------------------------------------
    | Customer deactivation
    |--------------------------------------------------------------------------
    */

    public function requestDeactivateCustomer(
        int $customerId
    ): void {
        $customer = Customer::query()
            ->with('connections')
            ->findOrFail($customerId);


        /*
         * Do not allow a customer account to become
         * inactive while water service is still active.
         */
        $hasActiveConnection =
            $customer->connections
                ->contains(
                    fn ($connection) =>
                        $connection->status === 'ACTIVE'
                );


        if ($hasActiveConnection) {
            $this->actionError =
                'This customer still has an active water '.
                'connection. Disconnect the active service '.
                'before deactivating the customer account.';

            $this->dispatch('toast', message: $this->actionError, type: 'error');

            $this->showDeactivateConfirmation = false;
            $this->deactivatingCustomerId = null;

            return;
        }


        $this->deactivatingCustomerId =
            $customer->id;

        $this->showDeactivateConfirmation = true;

        $this->actionError = null;
        $this->successMessage = null;
    }


    public function cancelDeactivateCustomer(): void
    {
        $this->showDeactivateConfirmation = false;

        $this->deactivatingCustomerId = null;
    }


    public function deactivateCustomer(): void
    {
        if (! $this->deactivatingCustomerId) {
            return;
        }


        try {
            $customer = app(CustomerConnectionLifecycleService::class)->saveCustomer(
                $this->deactivatingCustomerId,
                ['status' => 'INACTIVE'],
                Auth::user(),
            );
        } catch (ValidationException $exception) {
            $this->actionError = $exception->errors()['status'][0];
            $this->cancelDeactivateCustomer();

            return;
        }


        $customerName =
            $customer->name;


        $this->cancelDeactivateCustomer();

        $this->selectedCustomerId = null;

        $this->successMessage =
            $customerName.
            ' has been deactivated. All historical '.
            'billing, payment and service records '.
            'have been preserved.';

        $this->dispatch('toast', message: $this->successMessage, type: 'success');

        $this->actionError = null;
    }


    public function reactivateCustomer(
        int $customerId
    ): void {
        $customer = app(CustomerConnectionLifecycleService::class)->saveCustomer(
            $customerId,
            ['status' => 'ACTIVE'],
            Auth::user(),
        );


        $this->selectedCustomerId =
            $customer->id;

        $this->successMessage =
            $customer->name.
            ' has been reactivated.';

        $this->dispatch('toast', message: $this->successMessage, type: 'success');

        $this->actionError = null;
    }


    public function updatedSearch(): void
    {
        $this->resetPage();
    }


    public function updatedCustomerStatusFilter(): void
    {
        $this->resetPage();
    }


    public function updatedConnectionFilter(): void
    {
        $this->resetPage();
    }


    public function updatedBalanceFilter(): void
    {
        $this->resetPage();
    }


    public function updatedSort(): void
    {
        $this->resetPage();
    }


    /*
    |--------------------------------------------------------------------------
    | Data supplied to the Blade template
    |--------------------------------------------------------------------------
    */

    public function with(CustomerDirectory $directory): array
    {
        return [
            'customers' => $directory->paginate(
                search: $this->search,
                customerStatus: in_array($this->customerStatusFilter, CustomerDirectory::CUSTOMER_STATUSES, true) ? $this->customerStatusFilter : 'ACTIVE',
                connectionStatus: in_array($this->connectionFilter, CustomerDirectory::CONNECTION_FILTERS, true) ? $this->connectionFilter : 'ALL',
                balance: in_array($this->balanceFilter, CustomerDirectory::BALANCE_FILTERS, true) ? $this->balanceFilter : 'ALL',
                sort: in_array($this->sort, CustomerDirectory::SORTS, true) ? $this->sort : 'NAME',
            ),
            'stats' => $directory->stats(),
            'selectedCustomer' => $this->selectedCustomerId === null ? null
                : Customer::query()->withCount('connections')->with('connections')->find($this->selectedCustomerId),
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


        <div class="flex flex-wrap items-center gap-3">
            <flux:button
                :href="route('admin.customers.import')"
                wire:navigate
            >
                Import customers
            </flux:button>

            <flux:button
                variant="primary"
                wire:click="createCustomer"
            >
                Add Customer
            </flux:button>
        </div>

    </div>


    {{-- =====================================================
         Messages
         ===================================================== --}}

    @if ($successMessage)

        <div
            class="rounded-lg border
                   border-emerald-200
                   bg-emerald-50 p-4
                   text-emerald-800"
        >
            {{ $successMessage }}
        </div>

    @endif


    @if ($actionError)

        <div
            class="rounded-lg border
                   border-red-200
                   bg-red-50 p-4
                   text-red-800"
        >
            {{ $actionError }}
        </div>

    @endif



    @include('admin.customers.customer-form')

    @include('admin.customers.selected-customer')

    @include('admin.customers.directory')
</div>

@script
<script>
    $wire.on('customer-selected', () => {
        const details = $wire.$el.querySelector('#customer-details');

        details?.scrollIntoView({
            behavior: 'smooth',
            block: 'start',
        });
    });
</script>
@endscript