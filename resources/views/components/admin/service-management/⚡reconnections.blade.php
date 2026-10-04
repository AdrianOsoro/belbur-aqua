<?php

use App\Models\Connection;
use App\Services\ConnectionStatusService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    public string $search = '';

    public ?int $selectedConnectionId = null;

    public string $effectiveDate = '';

    public string $reconnectionFee = '1000.00';

    public string $notes = '';

    public ?string $successMessage = null;


    public function mount(): void
    {
        $this->effectiveDate = now()->toDateString();

        /*
         * Temporary UI default matching current Belbur configuration.
         *
         * We will move this to the Laravel settings system rather than
         * treating 1000 as a permanent application constant.
         */
        $this->reconnectionFee = '1000.00';
    }


    public function selectConnection(int $connectionId): void
    {
        $connection = Connection::query()
            ->where('status', 'DISCONNECTED')
            ->findOrFail($connectionId);

        $this->selectedConnectionId =
            $connection->id;

        $this->effectiveDate =
            now()->toDateString();

        $this->reconnectionFee =
            '1000.00';

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;

        $this->effectiveDate =
            now()->toDateString();

        $this->reconnectionFee =
            '1000.00';

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function reconnect(
        ConnectionStatusService $service
    ): void {
        $this->validate([
            'selectedConnectionId' => [
                'required',
                'integer',
                'exists:connections,id',
            ],

            'effectiveDate' => [
                'required',
                'date',
            ],

            'reconnectionFee' => [
                'required',
                'numeric',
                'min:0',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);


        $connection = Connection::query()
            ->findOrFail(
                $this->selectedConnectionId
            );


        $customerName =
            $connection->customer->name;


        $service->reconnect(
            $connection,
            Carbon::parse(
                $this->effectiveDate
            ),
            $this->reconnectionFee,
            Auth::user(),
            $this->notes ?: null,
        );


        $this->selectedConnectionId = null;

        $this->effectiveDate =
            now()->toDateString();

        $this->reconnectionFee =
            '1000.00';

        $this->notes = '';

        $this->successMessage =
            "{$customerName}'s connection was reconnected successfully.";
    }


    public function with(): array
    {
        $query = Connection::query()
            ->with([
                'customer',

                'statusEvents' => function ($query) {
                    $query
                        ->orderByDesc('effective_date')
                        ->orderByDesc('id');
                },
            ])
            ->where(
                'status',
                'DISCONNECTED'
            );


        if (strlen(trim($this->search)) >= 2) {

            $search = trim($this->search);


            $query->where(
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
                }
            );
        }


        $connections = $query
            ->orderBy('connection_number')
            ->limit(50)
            ->get();


        $selectedConnection = null;

        $lastDisconnection = null;


        if ($this->selectedConnectionId) {

            $selectedConnection =
                Connection::query()
                    ->with('customer')
                    ->find(
                        $this->selectedConnectionId
                    );


            if ($selectedConnection) {

                $lastDisconnection =
                    $selectedConnection
                        ->statusEvents()
                        ->where(
                            'event_type',
                            'DISCONNECTION'
                        )
                        ->orderByDesc(
                            'effective_date'
                        )
                        ->orderByDesc('id')
                        ->first();
            }
        }


        return [
            'connections' =>
                $connections,

            'selectedConnection' =>
                $selectedConnection,

            'lastDisconnection' =>
                $lastDisconnection,
        ];
    }
};

?>

<div class="space-y-6">

    <div>
        <flux:heading size="xl">
            Reconnections
        </flux:heading>

        <flux:text class="mt-1">
            Review disconnected connections and record restoration of water service.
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

        {{-- Disconnected connections --}}
        <div class="space-y-4">

            <div
                class="rounded-xl border bg-white p-4 dark:bg-zinc-900"
            >
                <div
                    class="flex flex-wrap items-end justify-between gap-4"
                >
                    <div>
                        <flux:heading size="lg">
                            Disconnected Connections
                        </flux:heading>

                        <flux:text class="mt-1">
                            Connections currently awaiting reconnection.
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
                                    Disconnected
                                </th>

                                <th class="px-4 py-3">
                                    Reason
                                </th>

                                <th class="px-4 py-3"></th>
                            </tr>
                        </thead>


                        <tbody class="divide-y">

                            @forelse ($connections as $connection)

                                @php
                                    $disconnection =
                                        $connection
                                            ->statusEvents
                                            ->firstWhere(
                                                'event_type',
                                                'DISCONNECTION'
                                            );
                                @endphp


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


                                    <td class="px-4 py-3">
                                        {{ $disconnection
                                            ? $disconnection->effective_date->format('d M Y')
                                            : '—' }}
                                    </td>


                                    <td class="px-4 py-3 text-zinc-500">
                                        {{ $disconnection?->reason ?: '—' }}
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
                                        No disconnected connections.
                                    </td>
                                </tr>

                            @endforelse

                        </tbody>

                    </table>

                </div>

            </div>

        </div>


        {{-- Reconnection panel --}}
        <div>

            @if (! $selectedConnection)

                <div
                    class="rounded-xl border border-dashed p-8 text-center"
                >
                    <flux:heading size="lg">
                        Select a connection
                    </flux:heading>

                    <flux:text class="mt-2">
                        Choose a disconnected connection to review and reconnect.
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


                    @if ($lastDisconnection)

                        <div
                            class="mt-5 rounded-lg bg-zinc-50 p-4 text-sm dark:bg-zinc-800"
                        >
                            <div>
                                <span class="text-zinc-500">
                                    Disconnected:
                                </span>

                                {{ $lastDisconnection->effective_date->format('d M Y') }}
                            </div>

                            <div class="mt-1">
                                <span class="text-zinc-500">
                                    Reason:
                                </span>

                                {{ $lastDisconnection->reason }}
                            </div>

                            @if ($lastDisconnection->notes)

                                <div class="mt-1">
                                    <span class="text-zinc-500">
                                        Notes:
                                    </span>

                                    {{ $lastDisconnection->notes }}
                                </div>

                            @endif
                        </div>

                    @endif


                    <form
                        wire:submit="reconnect"
                        class="mt-5 space-y-4"
                    >

                        <flux:input
                            wire:model="effectiveDate"
                            label="Reconnection Date"
                            type="date"
                        />


                        <flux:input
                            wire:model="reconnectionFee"
                            label="Reconnection Fee Charged (KES)"
                            type="number"
                            min="0"
                            step="0.01"
                        />


                        <flux:textarea
                            wire:model="notes"
                            label="Notes"
                            rows="4"
                            placeholder="Additional details..."
                        />


                        <div
                            class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800"
                        >
                            The fee above records the amount
                            <strong>charged</strong>.
                            It does not record a payment.
                        </div>


                        <div class="flex justify-end">

                            <flux:button
                                type="submit"
                                variant="primary"
                            >
                                Reconnect Service
                            </flux:button>

                        </div>

                    </form>

                </div>

            @endif

        </div>

    </div>

</div>