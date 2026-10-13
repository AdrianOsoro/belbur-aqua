<?php

use App\Models\Connection;
use App\Services\AccountService;
use App\Services\ConnectionStatusService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public string $search = '';

    #[Locked]
    public ?int $selectedConnectionId = null;

    #[Locked]
    public ?int $expectedStatusEventId = null;

    #[Locked]
    public ?string $operationKey = null;

    public string $effectiveDate = '';

    public string $reason = 'Non-payment of bills';

    public string $notes = '';

    public ?string $successMessage = null;


    public function mount(): void
    {
        $this->effectiveDate = now()->toDateString();
    }


    public function selectConnection(int $connectionId): void
    {
        $connection = Connection::query()
            ->where('status', 'ACTIVE')
            ->findOrFail($connectionId);

        $this->selectedConnectionId = $connection->id;

        $this->expectedStatusEventId = $connection->statusEvents()->orderByDesc('id')->value('id');
        $this->operationKey = (string) Str::uuid();

        $this->effectiveDate = now()->toDateString();

        $this->reason = 'Non-payment of bills';

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;

        $this->expectedStatusEventId = null;
        $this->operationKey = null;

        $this->effectiveDate = now()->toDateString();

        $this->reason = 'Non-payment of bills';

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function disconnect(
        ConnectionStatusService $service
    ): void {
        $this->validate([
            'operationKey' => ['required', 'uuid'],
            'selectedConnectionId' => [
                'required',
                'integer',
                'exists:connections,id',
            ],

            'effectiveDate' => [
                'required',
                'date',
            ],

            'reason' => [
                'required',
                'string',
                'max:255',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);


        $connection = Connection::query()
            ->findOrFail($this->selectedConnectionId);


        $customerName = $connection->customer->name;


        $service->disconnect(
            $connection,
            Carbon::parse($this->effectiveDate),
            $this->reason,
            Auth::user(),
            $this->notes ?: null,
            $this->operationKey,
            $this->expectedStatusEventId,
        );


        $currentStatus = $connection->fresh()->status;
        $this->successMessage =
            "Disconnection recorded for {$customerName}. Current service status: {$currentStatus}. Replaying this action does not change the current status.";
    }


    public function with(): array
    {
        $accountService = app(AccountService::class);

        $query = Connection::query()
            ->with('customer')
            ->where('status', 'ACTIVE');


        if (strlen(trim($this->search)) >= 2) {

            $search = trim($this->search);

            $query->where(function ($query) use ($search) {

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
            });
        }


        $connections = $query
            ->orderBy('connection_number')
            ->limit(50)
            ->get();

        $balances = $accountService->accountBalances(
            $connections->pluck('customer_id')
        );

        $connections->each(function ($connection) use ($balances) {
            $connection->account_balance = $balances->get($connection->customer_id);
        });


        $selectedConnection = null;

        $selectedBalance = '0.00';


        if ($this->selectedConnectionId) {

            $selectedConnection = Connection::query()
                ->with([
                    'customer',
                    'statusEvents' => function ($query) {
                        $query
                            ->orderByDesc('effective_date')
                            ->orderByDesc('id');
                    },
                ])
                ->find($this->selectedConnectionId);


            if ($selectedConnection) {

                $selectedBalance = $balances->get($selectedConnection->customer_id)
                    ?? $accountService->accountBalance($selectedConnection->customer);
            }
        }


        return [
            'connections' => $connections,

            'selectedConnection' =>
                $selectedConnection,

            'selectedBalance' =>
                $selectedBalance,
        ];
    }
};

?>

<div class="space-y-6">

    {{-- =============================================================
         PAGE HEADER
    ============================================================== --}}

    <div>
        <flux:heading size="xl">
            Disconnections
        </flux:heading>

        <flux:text class="mt-1">
            Review active customer connections and record service disconnections.
        </flux:text>
    </div>


    @if ($successMessage)

        <div
            class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
        >
            {{ $successMessage }}
        </div>

    @endif


    <div
        class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_400px]"
    >

        {{-- =========================================================
             ACTIVE CONNECTIONS
        ========================================================== --}}

        <div class="space-y-4">

            <div
                class="rounded-xl border bg-white p-4 dark:bg-zinc-900"
            >
                <div
                    class="flex flex-wrap items-end justify-between gap-4"
                >
                    <div>
                        <flux:heading size="lg">
                            Active Connections
                        </flux:heading>

                        <flux:text class="mt-1">
                            Review balances before deciding whether to disconnect service.
                        </flux:text>
                    </div>

                    <div class="w-full sm:w-80">
                        <flux:input
                            wire:model.live.debounce.300ms="search"
                            placeholder="Search customer or connection..."
                        />
                    </div>
                </div>
            </div>


            <div
                class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900"
            >

                <div class="overflow-x-auto">

                    <table class="w-full text-sm">

                        <thead
                            class="bg-zinc-50 text-left text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800"
                        >
                            <tr>
                                <th class="px-4 py-3">
                                    Customer
                                </th>

                                <th class="px-4 py-3">
                                    Connection
                                </th>

                                <th class="px-4 py-3">
                                    Zone
                                </th>

                                <th class="px-4 py-3 text-right">
                                    Account Balance
                                </th>

                                <th class="px-4 py-3"></th>
                            </tr>
                        </thead>


                        <tbody class="divide-y">

                            @forelse ($connections as $connection)

                                <tr>

                                    <td class="px-4 py-3">

                                        <div class="font-medium">
                                            {{ $connection->customer->name }}
                                        </div>

                                        <div
                                            class="text-xs text-zinc-500"
                                        >
                                            {{ $connection->customer->customer_number }}
                                        </div>

                                    </td>


                                    <td class="px-4 py-3">
                                        {{ $connection->connection_number }}
                                    </td>


                                    <td class="px-4 py-3 text-zinc-500">
                                        {{ $connection->zone ?: '—' }}
                                    </td>


                                    <td
                                        class="px-4 py-3 text-right font-medium"
                                    >

                                        @if ((float) $connection->account_balance > 0)

                                            <span class="text-red-600">
                                                KES
                                                {{ number_format(
                                                    (float) $connection->account_balance,
                                                    2
                                                ) }}
                                            </span>

                                        @elseif ((float) $connection->account_balance < 0)

                                            <span class="text-green-600">
                                                CR KES
                                                {{ number_format(
                                                    abs((float) $connection->account_balance),
                                                    2
                                                ) }}
                                            </span>

                                        @else

                                            KES 0.00

                                        @endif

                                    </td>


                                    <td class="px-4 py-3 text-right">

                                        <flux:button
                                            size="sm"
                                            wire:click="selectConnection({{ $connection->id }})"
                                        >
                                            Review
                                        </flux:button>

                                    </td>

                                </tr>

                            @empty

                                <tr>
                                    <td
                                        colspan="5"
                                        class="px-4 py-8 text-center text-zinc-500"
                                    >
                                        No active connections found.
                                    </td>
                                </tr>

                            @endforelse

                        </tbody>

                    </table>

                </div>

            </div>

        </div>


        {{-- =========================================================
             REVIEW / DISCONNECT
        ========================================================== --}}

        <div>

            @if (! $selectedConnection)

                <div
                    class="rounded-xl border border-dashed p-8 text-center"
                >
                    <flux:heading size="lg">
                        Select a connection
                    </flux:heading>

                    <flux:text class="mt-2">
                        Choose an active connection to review before disconnection.
                    </flux:text>
                </div>


            @else

                <div
                    class="rounded-xl border bg-white p-5 dark:bg-zinc-900"
                >

                    <div
                        class="flex items-start justify-between gap-4"
                    >
                        <div>

                            <flux:heading size="lg">
                                {{ $selectedConnection->customer->name }}
                            </flux:heading>

                            <flux:text class="mt-1">
                                {{ $selectedConnection->connection_number }}
                            </flux:text>

                        </div>


                        <flux:button
                            variant="ghost"
                            wire:click="clearSelection"
                        >
                            Close
                        </flux:button>

                    </div>


                    <div
                        class="mt-5 rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800"
                    >
                        <div
                            class="text-xs uppercase tracking-wide text-zinc-500"
                        >
                            Current Account Balance
                        </div>

                        <div class="mt-1 text-xl font-semibold">

                            @if ((float) $selectedBalance > 0)

                                <span class="text-red-600">
                                    KES
                                    {{ number_format(
                                        (float) $selectedBalance,
                                        2
                                    ) }}
                                    owing
                                </span>

                            @elseif ((float) $selectedBalance < 0)

                                <span class="text-green-600">
                                    CR KES
                                    {{ number_format(
                                        abs((float) $selectedBalance),
                                        2
                                    ) }}
                                </span>

                            @else

                                KES 0.00

                            @endif

                        </div>
                    </div>


                    <form
                        wire:submit="disconnect"
                        class="mt-5 space-y-4"
                    >

                        <flux:input
                            wire:model="effectiveDate"
                            label="Disconnection Date"
                            type="date"
                        />


                        <flux:select
                            wire:model="reason"
                            label="Reason"
                        >
                            <flux:select.option
                                value="Non-payment of bills"
                            >
                                Non-payment of bills
                            </flux:select.option>

                            <flux:select.option
                                value="Customer request"
                            >
                                Customer request
                            </flux:select.option>

                            <flux:select.option
                                value="Illegal connection"
                            >
                                Illegal connection
                            </flux:select.option>

                            <flux:select.option
                                value="Meter or service issue"
                            >
                                Meter or service issue
                            </flux:select.option>

                            <flux:select.option
                                value="Other"
                            >
                                Other
                            </flux:select.option>
                        </flux:select>


                        <flux:textarea
                            wire:model="notes"
                            label="Notes"
                            rows="4"
                            placeholder="Additional details..."
                        />


                        <div
                            class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
                        >
                            This will change the connection status from
                            <strong>ACTIVE</strong>
                            to
                            <strong>DISCONNECTED</strong>
                            and permanently record the event.
                        </div>


                        <div class="flex justify-end">

                            <flux:button
                                type="submit"
                                variant="danger"
                            >
                                Disconnect Service
                            </flux:button>

                        </div>

                    </form>

                </div>

            @endif

        </div>

    </div>

</div>