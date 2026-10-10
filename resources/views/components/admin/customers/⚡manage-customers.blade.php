<?php

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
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

    public string $customerNumber = '';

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
        $this->actionError = null;

        $this->cancelDeactivateCustomer();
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


        $this->selectedCustomerId =
            $customer->id;


        $this->successMessage =
            $this->editingCustomerId
                ? 'Customer updated successfully.'
                : 'Customer created successfully.';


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

        $this->customerNumber = '';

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


        /*
         * Reload from the database so that the connection
         * status is checked again at confirmation time.
         */
        $customer = Customer::query()
            ->with('connections')
            ->findOrFail(
                $this->deactivatingCustomerId
            );


        $hasActiveConnection =
            $customer->connections
                ->contains(
                    fn ($connection) =>
                        $connection->status === 'ACTIVE'
                );


        if ($hasActiveConnection) {
            $this->actionError =
                'This customer now has an active water '.
                'connection and cannot be deactivated. '.
                'Disconnect the service first.';

            $this->cancelDeactivateCustomer();

            return;
        }


        $customer->update([
            'status' => 'INACTIVE',
        ]);


        $customerName =
            $customer->name;


        $this->cancelDeactivateCustomer();

        $this->selectedCustomerId = null;

        $this->successMessage =
            $customerName.
            ' has been deactivated. All historical '.
            'billing, payment and service records '.
            'have been preserved.';

        $this->actionError = null;
    }


    public function reactivateCustomer(
        int $customerId
    ): void {
        $customer =
            Customer::findOrFail(
                $customerId
            );


        $customer->update([
            'status' => 'ACTIVE',
        ]);


        $this->selectedCustomerId =
            $customer->id;

        $this->successMessage =
            $customer->name.
            ' has been reactivated.';

        $this->actionError = null;
    }


    /*
    |--------------------------------------------------------------------------
    | Reusable account aggregation queries
    |--------------------------------------------------------------------------
    |
    | These queries calculate totals for ALL customers in batches.
    |
    | This replaces the old pattern where accountBalance() executed
    | four separate SQL queries for every individual customer.
    |
    */

    private function billedByCustomer()
    {
        return DB::table('connections')
            ->join(
                'bills',
                'bills.connection_id',
                '=',
                'connections.id'
            )
            ->select(
                'connections.customer_id'
            )
            ->selectRaw(
                'SUM(bills.total_charges) AS total_billed'
            )
            ->groupBy(
                'connections.customer_id'
            );
    }


    private function paymentsByCustomer()
    {
        return DB::table('payments')
            ->select(
                'customer_id'
            )
            ->selectRaw(
                'SUM(amount) AS total_payments'
            )
            ->groupBy(
                'customer_id'
            );
    }


    private function adjustmentsByCustomer()
    {
        return DB::table('account_adjustments')
            ->select(
                'customer_id'
            )
            ->selectRaw("
                SUM(
                    CASE
                        WHEN type IN (
                            'OPENING_BALANCE',
                            'DEBIT_ADJUSTMENT'
                        )
                        THEN amount
                        ELSE 0
                    END
                ) AS total_debits
            ")
            ->selectRaw("
                SUM(
                    CASE
                        WHEN type = 'CREDIT_ADJUSTMENT'
                        THEN amount
                        ELSE 0
                    END
                ) AS total_credits
            ")
            ->groupBy(
                'customer_id'
            );
    }


    private function connectionStatsByCustomer()
    {
        return DB::table('connections')
            ->select(
                'customer_id'
            )
            ->selectRaw(
                'COUNT(*) AS connections_count'
            )
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE status = 'ACTIVE'
                ) AS active_connections_count
            ")
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE status = 'DISCONNECTED'
                ) AS disconnected_connections_count
            ")
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE status = 'PENDING'
                ) AS pending_connections_count
            ")
            ->groupBy(
                'customer_id'
            );
    }


    /*
    |--------------------------------------------------------------------------
    | Base customer account query
    |--------------------------------------------------------------------------
    |
    | PostgreSQL calculates account balances and connection counts.
    |
    | One row is produced per customer.
    |
    */

    private function customerAccountQuery()
    {
        return DB::table('customers')
            ->leftJoinSub(
                $this->billedByCustomer(),
                'customer_bills',
                fn ($join) =>
                    $join->on(
                        'customer_bills.customer_id',
                        '=',
                        'customers.id'
                    )
            )
            ->leftJoinSub(
                $this->paymentsByCustomer(),
                'customer_payments',
                fn ($join) =>
                    $join->on(
                        'customer_payments.customer_id',
                        '=',
                        'customers.id'
                    )
            )
            ->leftJoinSub(
                $this->adjustmentsByCustomer(),
                'customer_adjustments',
                fn ($join) =>
                    $join->on(
                        'customer_adjustments.customer_id',
                        '=',
                        'customers.id'
                    )
            )
            ->leftJoinSub(
                $this->connectionStatsByCustomer(),
                'connection_stats',
                fn ($join) =>
                    $join->on(
                        'connection_stats.customer_id',
                        '=',
                        'customers.id'
                    )
            )
            ->select(
                'customers.*'
            )
            ->selectRaw("
                (
                    COALESCE(
                        customer_bills.total_billed,
                        0
                    )
                    +
                    COALESCE(
                        customer_adjustments.total_debits,
                        0
                    )
                    -
                    COALESCE(
                        customer_payments.total_payments,
                        0
                    )
                    -
                    COALESCE(
                        customer_adjustments.total_credits,
                        0
                    )
                ) AS account_balance
            ")
            ->selectRaw("
                COALESCE(
                    connection_stats.connections_count,
                    0
                ) AS connections_count
            ")
            ->selectRaw("
                COALESCE(
                    connection_stats.active_connections_count,
                    0
                ) AS active_connections_count
            ")
            ->selectRaw("
                COALESCE(
                    connection_stats.disconnected_connections_count,
                    0
                ) AS disconnected_connections_count
            ")
            ->selectRaw("
                COALESCE(
                    connection_stats.pending_connections_count,
                    0
                ) AS pending_connections_count
            ");
    }

        /*
    |--------------------------------------------------------------------------
    | Pagination reset hooks
    |--------------------------------------------------------------------------
    |
    | Whenever directory criteria change, return to page 1.
    |
    */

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

    public function with(): array
    {
        /*
         * --------------------------------------------------------------
         * Customer directory
         * --------------------------------------------------------------
         *
         * Filtering, account calculation and sorting now happen inside
         * PostgreSQL BEFORE the result is returned to PHP.
         *
         * The old implementation loaded every customer, executed
         * accountBalance() for every customer, sorted everything in PHP
         * and only then discarded everything after the first 50 rows.
         *
         */

        $query =
            $this->customerAccountQuery();


        /*
         * Customer status.
         */
        if (
            $this->customerStatusFilter !== 'ALL'
        ) {
            $query->where(
                'customers.status',
                $this->customerStatusFilter
            );
        }


        /*
         * Search customer and connection information.
         */
        if (filled(trim($this->search))) {
            $search =
                trim($this->search);


            $query->where(
                function ($query) use ($search) {
                    $query
                        ->where(
                            'customers.name',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'customers.customer_number',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'customers.phone',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhereExists(
                            function ($query) use ($search) {
                                $query
                                    ->selectRaw('1')
                                    ->from('connections')
                                    ->whereColumn(
                                        'connections.customer_id',
                                        'customers.id'
                                    )
                                    ->where(
                                        function ($query) use ($search) {
                                            $query
                                                ->where(
                                                    'connections.connection_number',
                                                    'ilike',
                                                    "%{$search}%"
                                                )
                                                ->orWhere(
                                                    'connections.zone',
                                                    'ilike',
                                                    "%{$search}%"
                                                )
                                                ->orWhere(
                                                    'connections.address',
                                                    'ilike',
                                                    "%{$search}%"
                                                );
                                        }
                                    );
                            }
                        );
                }
            );
        }


        /*
         * Connection status.
         *
         * A customer matches when at least one connection has
         * the selected status.
         */
        if (
            $this->connectionFilter !== 'ALL'
        ) {
            $connectionStatus =
                $this->connectionFilter;


            $query->whereExists(
                function ($query) use ($connectionStatus) {
                    $query
                        ->selectRaw('1')
                        ->from('connections')
                        ->whereColumn(
                            'connections.customer_id',
                            'customers.id'
                        )
                        ->where(
                            'connections.status',
                            $connectionStatus
                        );
                }
            );
        }


        /*
         * --------------------------------------------------------------
         * Balance filtering
         * --------------------------------------------------------------
         *
         * account_balance is a SELECT alias, so wrap the base query
         * before filtering on it.
         *
         */

        $directoryQuery =
            DB::query()
                ->fromSub(
                    $query,
                    'customer_directory'
                );


        $directoryQuery =
            match ($this->balanceFilter) {

                'OWING' =>
                    $directoryQuery
                        ->where(
                            'account_balance',
                            '>',
                            0.009
                        ),

                'HIGH_BALANCE' =>
                    $directoryQuery
                        ->where(
                            'account_balance',
                            '>=',
                            10000
                        ),

                'CREDIT' =>
                    $directoryQuery
                        ->where(
                            'account_balance',
                            '<',
                            -0.009
                        ),

                'CLEAR' =>
                    $directoryQuery
                        ->whereBetween(
                            'account_balance',
                            [
                                -0.009,
                                0.009,
                            ]
                        ),

                default =>
                    $directoryQuery,
            };


        /*
         * Sorting is now performed by PostgreSQL.
         */
        match ($this->sort) {

            'BALANCE_HIGH' =>
                $directoryQuery
                    ->orderByDesc(
                        'account_balance'
                    )
                    ->orderBy(
                        'name'
                    ),

            'BALANCE_LOW' =>
                $directoryQuery
                    ->orderBy(
                        'account_balance'
                    )
                    ->orderBy(
                        'name'
                    ),

            'NEWEST' =>
                $directoryQuery
                    ->orderByDesc(
                        'created_at'
                    )
                    ->orderBy(
                        'name'
                    ),

            default =>
                $directoryQuery
                    ->orderByRaw(
                        'LOWER(name) ASC'
                    ),
        };


        /*
         * IMPORTANT:
         *
         * PostgreSQL applies the limit.
         *
         * Therefore if the database eventually contains 10,000
         * customers, PHP does NOT create 10,000 customer records
         * merely to display the first 50.
         */
        $customers =
        $directoryQuery
            ->paginate(
                perPage: 50,
                pageName: 'customersPage'
            );


        /*
         * --------------------------------------------------------------
         * Global directory statistics
         * --------------------------------------------------------------
         *
         * These statistics describe the entire directory, not merely
         * the 50 rows currently displayed.
         *
         * No Customer models are loaded here.
         *
         */

        $totalActive =
            DB::table('customers')
                ->where(
                    'status',
                    'ACTIVE'
                )
                ->count();


        $totalInactive =
            DB::table('customers')
                ->where(
                    'status',
                    'INACTIVE'
                )
                ->count();


        $totalConnected =
            DB::table('customers')
                ->where(
                    'customers.status',
                    'ACTIVE'
                )
                ->whereExists(
                    function ($query) {
                        $query
                            ->selectRaw('1')
                            ->from('connections')
                            ->whereColumn(
                                'connections.customer_id',
                                'customers.id'
                            )
                            ->where(
                                'connections.status',
                                'ACTIVE'
                            );
                    }
                )
                ->count();


        $totalDisconnected =
            DB::table('customers')
                ->where(
                    'customers.status',
                    'ACTIVE'
                )
                ->whereExists(
                    function ($query) {
                        $query
                            ->selectRaw('1')
                            ->from('connections')
                            ->whereColumn(
                                'connections.customer_id',
                                'customers.id'
                            )
                            ->where(
                                'connections.status',
                                'DISCONNECTED'
                            );
                    }
                )
                ->count();


        /*
         * Build balances for active customers only.
         *
         * This is still a set-based SQL operation. There is no
         * four-queries-per-customer loop.
         */
        $activeBalances =
            $this->customerAccountQuery()
                ->where(
                    'customers.status',
                    'ACTIVE'
                );


        $balanceStats =
            DB::query()
                ->fromSub(
                    $activeBalances,
                    'active_customer_balances'
                )
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE account_balance > 0.009
                    ) AS owing
                ")
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE account_balance < -0.009
                    ) AS credit
                ")
                ->selectRaw("
                    COALESCE(
                        SUM(
                            CASE
                                WHEN account_balance > 0
                                THEN account_balance
                                ELSE 0
                            END
                        ),
                        0
                    ) AS total_outstanding
                ")
                ->first();


        $stats = [

            'total' =>
                $totalActive,

            'connected' =>
                $totalConnected,

            'disconnected' =>
                $totalDisconnected,

            'owing' =>
                (int) (
                    $balanceStats->owing
                    ?? 0
                ),

            'credit' =>
                (int) (
                    $balanceStats->credit
                    ?? 0
                ),

            'inactive' =>
                $totalInactive,

            'total_outstanding' =>
                (float) (
                    $balanceStats
                        ->total_outstanding
                    ?? 0
                ),
        ];


        /*
         * --------------------------------------------------------------
         * Selected customer
         * --------------------------------------------------------------
         *
         * Loading connections here is fine because this is ONE
         * specifically selected customer.
         *
         */

        $selectedCustomer = null;


        if ($this->selectedCustomerId) {
            $selectedCustomer =
                Customer::query()
                    ->withCount(
                        'connections'
                    )
                    ->with(
                        'connections'
                    )
                    ->find(
                        $this->selectedCustomerId
                    );
        }


        return [
            'customers' =>
                $customers,

            'selectedCustomer' =>
                $selectedCustomer,

            'stats' =>
                $stats,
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


    {{-- =====================================================
         Create / edit customer form
         ===================================================== --}}

    @if ($showForm)

        <form
            wire:submit="saveCustomer"
            class="space-y-4 rounded-lg border p-5"
        >

            <flux:heading size="lg">

                {{
                    $editingCustomerId
                        ? 'Edit Customer'
                        : 'Add Customer'
                }}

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


            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >

                    {{
                        $editingCustomerId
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

         @if (
            $selectedCustomer
            &&
            ! $showForm
        )

            <div
                id="customer-details"
                class="space-y-6 rounded-lg border p-5"
            >

            {{-- Customer heading --}}

            <div
                class="flex items-start
                       justify-between gap-4"
            >

                <div>

                    <flux:heading size="lg">
                        {{ $selectedCustomer->name }}
                    </flux:heading>

                    <flux:text>
                        {{
                            $selectedCustomer
                                ->customer_number
                        }}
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
                        {{
                            $selectedCustomer->phone
                                ?? '—'
                        }}
                    </div>

                </div>


                <div>

                    <div
                        class="text-sm text-zinc-500"
                    >
                        Customer Status
                    </div>

                    <div>
                        {{
                            ucfirst(
                                strtolower(
                                    $selectedCustomer
                                        ->status
                                )
                            )
                        }}
                    </div>

                </div>


                <div>

                    <div
                        class="text-sm text-zinc-500"
                    >
                        Connections
                    </div>

                    <div>
                        {{
                            $selectedCustomer
                                ->connections_count
                        }}
                    </div>

                </div>

            </div>


            {{-- =================================================
                 Customer account status
                 ================================================= --}}

            <div class="border-t pt-5">

                <flux:heading size="sm">
                    Customer account status
                </flux:heading>


                @if (
                    $selectedCustomer->status
                    === 'ACTIVE'
                )

                    <div
                        class="mt-3 rounded-xl border
                               border-red-200
                               bg-red-50 p-4"
                    >

                        <div
                            class="flex items-start
                                   justify-between gap-4"
                        >

                            <div>

                                <div
                                    class="font-medium
                                           text-red-800"
                                >
                                    Deactivate customer
                                </div>

                                <div
                                    class="mt-1 text-sm
                                           text-red-700"
                                >
                                    Deactivation removes
                                    this customer from the
                                    normal active customer
                                    directory. Billing,
                                    payment, connection and
                                    meter history will be
                                    preserved.
                                </div>

                            </div>


                            <flux:button
                                type="button"
                                wire:click="
                                    requestDeactivateCustomer(
                                        {{ $selectedCustomer->id }}
                                    )
                                "
                            >
                                Deactivate
                            </flux:button>

                        </div>


                        @if (
                            $showDeactivateConfirmation
                            &&
                            $deactivatingCustomerId
                                === $selectedCustomer->id
                        )

                            <div
                                class="mt-4 border-t
                                       border-red-200 pt-4"
                            >

                                <div
                                    class="font-semibold
                                           text-red-900"
                                >
                                    Deactivate
                                    {{ $selectedCustomer->name }}?
                                </div>


                                <p
                                    class="mt-2 text-sm
                                           text-red-800"
                                >
                                    This customer will no
                                    longer appear in the
                                    default active customer
                                    directory.
                                </p>


                                <p
                                    class="mt-2 text-sm
                                           text-red-800"
                                >
                                    Historical bills,
                                    payments, connections,
                                    meter records and other
                                    account history will not
                                    be deleted.
                                </p>


                                <div
                                    class="mt-4 flex gap-2"
                                >

                                    <flux:button
                                        type="button"
                                        variant="ghost"
                                        wire:click="
                                            cancelDeactivateCustomer
                                        "
                                    >
                                        Cancel
                                    </flux:button>


                                    <flux:button
                                        type="button"
                                        wire:click="
                                            deactivateCustomer
                                        "
                                    >
                                        Confirm Deactivation
                                    </flux:button>

                                </div>

                            </div>

                        @endif

                    </div>

                @else

                    <div
                        class="mt-3 rounded-xl border
                               border-emerald-200
                               bg-emerald-50 p-4"
                    >

                        <div
                            class="flex items-start
                                   justify-between gap-4"
                        >

                            <div>

                                <div
                                    class="font-medium
                                           text-emerald-800"
                                >
                                    Inactive customer
                                </div>

                                <div
                                    class="mt-1 text-sm
                                           text-emerald-700"
                                >
                                    This customer is not
                                    included in the normal
                                    active directory. Their
                                    historical records are
                                    still preserved.
                                </div>

                            </div>


                            <flux:button
                                type="button"
                                wire:click="
                                    reactivateCustomer(
                                        {{ $selectedCustomer->id }}
                                    )
                                "
                            >
                                Reactivate
                            </flux:button>

                        </div>

                    </div>

                @endif

            </div>


            {{-- =================================================
                 Customer connections child component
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
                   sm:grid-cols-2 lg:grid-cols-6"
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
                       p-4 text-left"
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
                       p-4 text-left"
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
                       p-4 text-left"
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
                       p-4 text-left"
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
                       p-4 text-left"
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
                       p-4 text-left"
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

        <div
            class="grid gap-4 px-6 pb-6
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


        {{-- Customer table --}}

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
                                            px-2.5 py-1
                                            text-xs
                                            font-medium
                                            text-emerald-700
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
                                            px-2.5 py-1
                                            text-xs
                                            font-medium
                                            text-red-700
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
                                            px-2.5 py-1
                                            text-xs
                                            font-medium
                                            text-amber-700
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

                            <td
                                colspan="6"
                                style="
                                    padding:35px;
                                    text-align:center;
                                    color:var(--ba-muted)
                                "
                            >
                                No customers match
                                these filters.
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


        <script>
    document.addEventListener(
        'livewire:init',
        () => {
            Livewire.on(
                'customer-selected',
                () => {
                    requestAnimationFrame(() => {
                        requestAnimationFrame(() => {
                            const details =
                                document.getElementById(
                                    'customer-details'
                                );

                            if (details) {
                                details.scrollIntoView({
                                    behavior: 'smooth',
                                    block: 'start'
                                });
                            }
                        });
                    });
                }
            );
        }
    );
</script>

</div>