<?php

use App\Models\Connection;
use App\Services\ServiceFeeService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $selectedConnectionId = null;

    /*
    |--------------------------------------------------------------------------
    | Service Fee Form
    |--------------------------------------------------------------------------
    */

    public string $standardFee = '';

    public string $pipingFee = '0.00';

    public string $assessedAt = '';

    public string $feeNotes = '';

    /*
    |--------------------------------------------------------------------------
    | UI State
    |--------------------------------------------------------------------------
    */

    public ?string $successMessage = null;


    public function mount(): void
    {
        $this->assessedAt = \App\Support\BusinessDate::today()->toDateString();

        // Opened from a customer's page: start with that connection selected.
        $connectionId = request()->query('connection');
        if (is_string($connectionId) && ctype_digit($connectionId)) {
            try {
                $this->selectConnection((int) $connectionId);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                // Not eligible on this screen (for example, already disconnected): start with a search.
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Select Connection
    |--------------------------------------------------------------------------
    */

    public function selectConnection(int $connectionId): void
    {
        $this->selectedConnectionId = $connectionId;

        $this->resetPage('paymentsPage');

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;

        $this->resetPage('paymentsPage');

        $this->successMessage = null;

        $this->resetValidation();

        $this->resetFeeForm();
    }


    /*
    |--------------------------------------------------------------------------
    | Create New Service Fee
    |--------------------------------------------------------------------------
    */

    public function createServiceFee(
        ServiceFeeService $service
    ): void {
        $this->validate([
            'selectedConnectionId' => [
                'required',
                'integer',
                'exists:connections,id',
            ],

            'standardFee' => [
                'required',
                'numeric',
                'min:0',
            ],

            'pipingFee' => [
                'required',
                'numeric',
                'min:0',
            ],

            'assessedAt' => [
                'required',
                'date',
            ],

            'feeNotes' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);


        $connection = Connection::query()
            ->findOrFail($this->selectedConnectionId);


        $service->create(
            $connection,
            $this->standardFee,
            $this->pipingFee,
            Carbon::parse($this->assessedAt),
            Auth::user(),
            $this->feeNotes ?: null,
        );


        $this->successMessage =
            'New Service Fee created successfully.';


        $this->resetFeeForm();
    }


    /*
    |--------------------------------------------------------------------------
    | Form Resets
    |--------------------------------------------------------------------------
    */

    private function resetFeeForm(): void
    {
        $this->standardFee = '';

        $this->pipingFee = '0.00';

        $this->assessedAt = \App\Support\BusinessDate::today()->toDateString();

        $this->feeNotes = '';
    }


    /*
    |--------------------------------------------------------------------------
    | Data
    |--------------------------------------------------------------------------
    */

    public function with(): array
    {
        $connections = collect();


        if (strlen(trim($this->search)) >= 2) {

            $search = trim($this->search);


            $connections = Connection::query()

                ->with([
                    'customer',
                    'serviceFee',
                ])

                ->where(function ($query) use ($search) {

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

                        ->orWhereHas(
                            'customer',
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
                })

                ->orderBy('connection_number')

                ->limit(20)

                ->get();
        }


        /*
        |--------------------------------------------------------------------------
        | Service fees requiring attention
        |--------------------------------------------------------------------------
        | When no connection is selected, the page becomes a lightweight worklist.
        | Fully-paid fees are intentionally excluded.
        */

        $serviceFeeAttention = collect();

        if (! $this->selectedConnectionId) {
            $serviceFeeAttention = Connection::query()
                ->where(function ($query) {
                    $query->whereDoesntHave('serviceFee')
                        ->orWhereHas('serviceFee', function ($query) {
                            $query->whereRaw('standard_fee + piping_fee > COALESCE((SELECT SUM(amount) FROM payment_allocations WHERE payment_allocations.service_fee_id = service_fees.id), 0)');
                        });
                })
                ->whereHas('customer', function ($query) {
                    $query->where('status', 'ACTIVE');
                })
                ->with([
                    'customer',
                    'serviceFee' => function ($query) {
                        $query->withSum('allocations', 'amount');
                    },
                ])
                ->orderBy('connection_number')
                ->paginate(25, ['*'], 'attentionPage')
                ->through(function (Connection $connection) {
                    $fee = $connection->serviceFee;

                    if (! $fee) {
                        $connection->fee_attention_status = 'UNALLOCATED';
                        $connection->fee_required = null;
                        $connection->fee_paid = null;
                        $connection->fee_balance = null;

                        return $connection;
                    }

                    $required = Decimal::add($fee->standard_fee, $fee->piping_fee, 2);
                    $paid = Decimal::normalize((string) ($fee->allocations_sum_amount ?? '0'));
                    $balance = Decimal::subtract($required, $paid, 2);

                    $connection->fee_attention_status = Decimal::compare($paid, '0.00', 2) > 0
                        ? 'PARTIALLY PAID'
                        : 'UNPAID';
                    $connection->fee_required = $required;
                    $connection->fee_paid = $paid;
                    $connection->fee_balance = $balance;

                    return $connection;
                });
        }


        $selectedConnection = null;

        $serviceFee = null;

        $required = '0.00';

        $paid = '0.00';

        $balance = '0.00';

        $status = null;

        $payments = collect();


        if ($this->selectedConnectionId) {

            $selectedConnection = Connection::query()

                ->with([
                    'customer',
                    'serviceFee' => function ($query) {
                        $query->withSum('allocations', 'amount');
                    },
                ])

                ->find($this->selectedConnectionId);


            if ($selectedConnection?->serviceFee) {

                $serviceFee =
                    $selectedConnection->serviceFee;


                $required = Decimal::add($serviceFee->standard_fee, $serviceFee->piping_fee, 2);
                $paid = Decimal::normalize((string) ($serviceFee->allocations_sum_amount ?? '0'));
                $balance = Decimal::subtract($required, $paid, 2);
                $status = Decimal::compare($paid, '0.00', 2) === 0
                    ? 'UNPAID'
                    : (Decimal::compare($paid, $required, 2) >= 0 ? 'PAID' : 'PARTIALLY_PAID');

                $payments = $serviceFee->payments()
                    ->orderByDesc('payments.paid_at')
                    ->orderByDesc('payments.id')
                    ->paginate(25, ['*'], 'paymentsPage');
            }
        }


        return [
            'connections' => $connections,

            'payments' => $payments,

            'serviceFeeAttention' => $serviceFeeAttention,

            'selectedConnection' =>
                $selectedConnection,

            'serviceFee' =>
                $serviceFee,

            'required' =>
                $required,

            'paid' =>
                $paid,

            'balance' =>
                $balance,

            'status' =>
                $status,
        ];
    }
};

?>

<div class="space-y-6">

    <x-ui.page-header title="New service fees" description="Manage initial service fees and installment payments for customer connections." />


    {{-- Success --}}
    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif


    @error('customer')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @enderror

    <div class="grid gap-6 {{ $selectedConnection ? 'lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]' : 'lg:grid-cols-[260px_minmax(0,1fr)]' }}">

        {{-- ========================================================= --}}
        {{-- LEFT: CONNECTION SEARCH --}}
        {{-- ========================================================= --}}

        <div class="space-y-4">

            <div class="rounded-xl border bg-white p-4 dark:bg-zinc-900">

                <flux:heading size="lg">
                    Find connection
                </flux:heading>

                <flux:text class="mt-1">
                    Search by customer, customer number, phone, connection number or zone.
                </flux:text>

                <div class="mt-4">
                    <flux:input
                        wire:model.live.debounce.300ms="search"
                        label="Search connections"
                        icon="magnifying-glass"
                        placeholder="Name, number, phone or zone"
                    />
                </div>

            </div>


            @if (strlen(trim($search)) >= 2)

                <div class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900">

                    @forelse ($connections as $connection)

                        <button
                            type="button"
                            wire:click="selectConnection({{ $connection->id }})"
                            class="block w-full border-b px-4 py-3 text-left transition last:border-b-0 hover:bg-zinc-50 dark:hover:bg-zinc-800
                                {{ $selectedConnectionId === $connection->id
                                    ? 'bg-zinc-50 dark:bg-zinc-800'
                                    : '' }}"
                        >

                            <div class="flex items-start justify-between gap-3">

                                <div class="min-w-0">

                                    <div class="font-medium">
                                        {{ $connection->customer->name }}
                                    </div>

                                    <div class="mt-1 text-sm text-zinc-500">
                                        {{ $connection->connection_number }}

                                        @if ($connection->zone)
                                            · {{ $connection->zone }}
                                        @endif
                                    </div>

                                </div>


                                @if ($connection->serviceFee)

                                    <span class="shrink-0 rounded-full bg-blue-100 px-2 py-1 text-xs font-medium text-blue-700">
                                        Fee exists
                                    </span>

                                @else

                                    <span class="shrink-0 rounded-full bg-zinc-100 px-2 py-1 text-xs font-medium text-zinc-600">
                                        No fee
                                    </span>

                                @endif

                            </div>

                        </button>

                    @empty

                        <div class="p-4 text-sm text-zinc-500">
                            No matching connections found.
                        </div>

                    @endforelse

                </div>

            @endif

        </div>


        {{-- ========================================================= --}}
        {{-- RIGHT: SELECTED CONNECTION --}}
        {{-- ========================================================= --}}

        <div>

            @if (! $selectedConnection)

                <div class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900">

                    <div class="border-b px-5 py-4">
                        <flux:heading size="lg">
                            Service fees requiring attention
                        </flux:heading>

                        <flux:text class="mt-1">
                            Unallocated, unpaid and partially paid service fees.
                        </flux:text>
                    </div>

                    @if ($serviceFeeAttention->isEmpty())

                        <div class="px-5 py-10 text-center text-sm text-zinc-500">
                            No service fees currently require attention.
                        </div>

                    @else

                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                            <thead class="border-b bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/50">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Customer</th>
                                    <th class="px-4 py-3 font-medium">Connection</th>
                                    <th class="px-4 py-3 font-medium">Required</th>
                                    <th class="px-4 py-3 font-medium">Paid</th>
                                    <th class="px-4 py-3 font-medium">Balance</th>
                                    <th class="px-4 py-3 font-medium">Status</th>
                                </tr>
                            </thead>

                                <tbody class="divide-y">
                                    @foreach ($serviceFeeAttention as $connection)
                                        <tr
                                            wire:key="service-fee-attention-{{ $connection->id }}"
                                            wire:click="selectConnection({{ $connection->id }})"
                                            class="cursor-pointer transition hover:bg-zinc-50 dark:hover:bg-zinc-800/60"
                                        >
                                            <td class="px-5 py-4">
                                                <div class="font-medium text-zinc-900 dark:text-zinc-100">
                                                    {{ $connection->customer->name }}
                                                </div>
                                                <div class="mt-1 text-xs text-zinc-500">
                                                    {{ $connection->customer->customer_number }}
                                                </div>
                                            </td>

                                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                                {{ $connection->connection_number }}
                                                @if ($connection->zone)
                                                    <div class="mt-1 text-xs text-zinc-500">{{ $connection->zone }}</div>
                                                @endif
                                            </td>

                                            @if ($connection->fee_attention_status === 'UNALLOCATED')
                                                <td class="px-5 py-4 text-zinc-500">—</td>
                                                <td class="px-5 py-4 text-zinc-500">—</td>
                                                <td class="px-5 py-4 text-zinc-500">—</td>
                                            @else
                                                <td class="whitespace-nowrap px-5 py-4">
                                                    <x-ui.money :amount="(string) ($connection->fee_required)" />
                                                </td>
                                                <td class="whitespace-nowrap px-5 py-4">
                                                    <x-ui.money :amount="(string) ($connection->fee_paid)" />
                                                </td>
                                                <td class="whitespace-nowrap px-5 py-4 font-medium">
                                                    <x-ui.money :amount="(string) ($connection->fee_balance)" />
                                                </td>
                                            @endif

                                            <td class="px-5 py-4">
                                                <x-ui.status-badge :status="$connection->fee_attention_status ?: 'UNALLOCATED'" />
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="px-5 py-4">{{ $serviceFeeAttention->links() }}</div>

                    @endif

                </div>


            @else

                <div class="space-y-5">


                    {{-- Connection Header --}}
                    <div class="rounded-xl border bg-white p-5 dark:bg-zinc-900">

                        <div class="flex flex-wrap items-start justify-between gap-4">

                            <div>

                                <flux:heading size="lg">
                                    {{ $selectedConnection->customer->name }}
                                </flux:heading>

                                <div class="mt-2 space-y-1 text-sm text-zinc-500">

                                    <div>
                                        Customer:
                                        {{ $selectedConnection->customer->customer_number }}
                                    </div>

                                    <div>
                                        Connection:
                                        {{ $selectedConnection->connection_number }}
                                    </div>

                                    @if ($selectedConnection->zone)
                                        <div>
                                            Zone:
                                            {{ $selectedConnection->zone }}
                                        </div>
                                    @endif

                                </div>

                            </div>


                            <flux:button
                                variant="ghost"
                                wire:click="clearSelection"
                            >
                                Close
                            </flux:button>

                        </div>

                    </div>


                    @if (! $serviceFee)

                        {{-- ================================================= --}}
                        {{-- CREATE FEE --}}
                        {{-- ================================================= --}}

                        <div class="rounded-xl border bg-white p-5 dark:bg-zinc-900">

                            <flux:heading size="lg">
                                Create new service fee
                            </flux:heading>

                            <flux:text class="mt-1">
                                No New Service Fee has been recorded for this connection.
                            </flux:text>


                            <form
                                wire:submit="createServiceFee"
                                class="mt-5 space-y-4"
                            >

                                <div class="grid gap-4 md:grid-cols-2">

                                    <flux:input
                                        wire:model="standardFee"
                                        label="Standard fee (KES)"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                    />

                                    <flux:input
                                        wire:model="pipingFee"
                                        label="Piping fee (KES)"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                    />

                                </div>


                                <flux:input
                                    wire:model="assessedAt"
                                    label="Assessment date"
                                    type="date"
                                />


                                <flux:textarea
                                    wire:model="feeNotes"
                                    label="Notes"
                                    rows="3"
                                />


                                <div class="flex justify-end">

                                    <flux:button
                                        type="submit"
                                        variant="primary"
                                    >
                                        Create new service fee
                                    </flux:button>

                                </div>

                            </form>

                        </div>


                    @else

                        {{-- ================================================= --}}
                        {{-- SUMMARY --}}
                        {{-- ================================================= --}}

                        <div class="rounded-xl border bg-white p-5 dark:bg-zinc-900">

                            <div class="flex flex-wrap items-center justify-between gap-3">

                                <flux:heading size="lg">
                                    New service fee
                                </flux:heading>


                                <x-ui.status-badge :status="$status" />

                            </div>


                            <div class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">

                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Standard fee
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($serviceFee->standard_fee)" />
                                    </div>
                                </div>


                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Piping fee
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($serviceFee->piping_fee)" />
                                    </div>
                                </div>


                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Total paid
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($paid)" />
                                    </div>
                                </div>


                                <div>
                                    <div class="text-xs uppercase tracking-wide text-zinc-500">
                                        Balance
                                    </div>

                                    <div class="mt-1 text-lg font-semibold">
                                        <x-ui.money :amount="(string) ($balance)" />
                                    </div>
                                </div>

                            </div>


                            <div class="mt-4 border-t pt-4 text-sm text-zinc-500">

                                Total required:
                                <span class="font-medium text-zinc-900 dark:text-zinc-100">
                                    <x-ui.money :amount="(string) ($required)" />
                                </span>

                                · Assessed:
                                {{ $serviceFee->assessed_at->format('d M Y') }}

                            </div>

                        </div>


                        {{-- ================================================= --}}
                        {{-- RECORD PAYMENT --}}
                        {{-- ================================================= --}}

                        @if ($status !== 'PAID')
                            {{-- Fee payments use the one Record payment screen, so they get the same
                                 checks, confirmation step and receipt as every other payment. --}}
                            <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-zinc-200 bg-white p-5">
                                <div>
                                    <flux:heading size="lg">Record a payment</flux:heading>
                                    <flux:text class="mt-1">Remaining balance: <x-ui.money :amount="(string) ($balance)" /></flux:text>
                                </div>
                                <flux:button variant="primary" icon="banknotes"
                                    :href="route('admin.payments.record', ['customer' => $selectedConnection->customer_id, 'charge' => 'service_fee_id:'.$serviceFee->id])"
                                    wire:navigate>Record payment</flux:button>
                            </div>
                        @endif


                        {{-- ================================================= --}}
                        {{-- PAYMENT HISTORY --}}
                        {{-- ================================================= --}}

                        <div class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900">

                            <div class="border-b px-5 py-4">

                                <flux:heading size="lg">
                                    Payment history
                                </flux:heading>

                            </div>


                            @if ($payments->isEmpty())

                                <div class="p-5 text-sm text-zinc-500">
                                    No payments have been recorded yet.
                                </div>

                            @else

                                <div class="overflow-x-auto">

                                    <table class="w-full text-sm">

                                        <thead class="bg-zinc-50 text-left text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800">

                                            <tr>
                                                <th class="px-5 py-3">
                                                    Date
                                                </th>

                                                <th class="px-5 py-3">
                                                    Method
                                                </th>

                                                <th class="px-5 py-3">
                                                    Reference
                                                </th>

                                                <th class="px-5 py-3 text-right">
                                                    Amount
                                                </th>

                                                <th class="px-5 py-3"><span class="sr-only">Actions</span></th>
                                            </tr>

                                        </thead>


                                        <tbody class="divide-y">

                                            @foreach ($payments as $payment)

                                                <tr>

                                                    <td class="px-5 py-3">
                                                        {{ $payment->paid_at->format('d M Y') }}
                                                    </td>

                                                    <td class="px-5 py-3">
                                                        {{ ['MPESA' => 'M-Pesa', 'CASH' => 'Cash', 'BANK' => 'Bank', 'OTHER' => 'Other'][$payment->method] ?? $payment->method }}
                                                    </td>

                                                    <td class="px-5 py-3 text-zinc-500">
                                                        {{ $payment->transaction_reference ?: '—' }}
                                                    </td>

                                                    <td class="px-5 py-3 text-right font-medium">
                                                        <x-ui.money :amount="(string) ($payment->pivot->amount)" />
                                                    </td>

                                                    <td class="px-5 py-3 text-right">
                                                        <a href="{{ route('admin.payments.receipt', $payment) }}" target="_blank" rel="noopener" class="ba-touch-link text-sm font-medium text-teal-700 underline-offset-2 hover:underline">Receipt</a>
                                                    </td>

                                                </tr>

                                            @endforeach

                                        </tbody>

                                    </table>

                                </div>

                                <div class="px-5 py-4">{{ $payments->links() }}</div>

                            @endif

                        </div>

                    @endif

                </div>

            @endif

        </div>

    </div>

</div>