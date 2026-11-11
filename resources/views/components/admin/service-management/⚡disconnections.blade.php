<?php

use App\Queries\ConnectionSearch;
use App\Models\Connection;
use App\Services\AccountService;
use App\Services\ConnectionStatusService;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use App\Queries\CollectionsWorklist;

new class extends Component
{
    use WithPagination;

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
        $this->effectiveDate = \App\Support\BusinessDate::today()->toDateString();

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


    public function selectConnection(int $connectionId): void
    {
        $connection = Connection::query()
            ->where('status', 'ACTIVE')
            ->findOrFail($connectionId);

        $this->selectedConnectionId = $connection->id;

        $this->expectedStatusEventId = $connection->statusEvents()->orderByDesc('id')->value('id');
        $this->operationKey = (string) Str::uuid();

        $this->effectiveDate = \App\Support\BusinessDate::today()->toDateString();

        $this->reason = 'Non-payment of bills';

        $this->dispatch('connection-selected');

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }


    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;

        $this->expectedStatusEventId = null;
        $this->operationKey = null;

        $this->effectiveDate = \App\Support\BusinessDate::today()->toDateString();

        $this->reason = 'Non-payment of bills';

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }


    /** Validate the form, then ask the administrator to confirm before anything changes. */
    public function review(): void
    {
        $this->successMessage = null;
        $this->validateDisconnection();
        Flux::modal('confirm-disconnect')->show();
    }

    public function disconnect(
        ConnectionStatusService $service
    ): void {
        $this->validateDisconnection();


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
        Flux::modal('confirm-disconnect')->close();
    }

    private function validateDisconnection(): void
    {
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
    }


    public function with(ConnectionSearch $search, AccountService $accounts, CollectionsWorklist $worklist): array
    {
        $connections = $search->find($this->search, status: 'ACTIVE', limit: 25, requireTerm: true);
        $balances = $accounts->accountBalances($connections->pluck('customer_id'));
        $connections->each(fn ($connection) => $connection->account_balance = $balances->get($connection->customer_id));

        $selectedConnection = $this->selectedConnectionId === null ? null : Connection::query()
            ->with(['customer', 'statusEvents' => fn ($query) => $query->orderByDesc('effective_date')->orderByDesc('id')])
            ->find($this->selectedConnectionId);

        return [
            'connections' => $connections,
            'selectedConnection' => $selectedConnection,
            'due' => $worklist->paginate(10),
            'selectedBalance' => $selectedConnection === null ? '0.00'
                : ($balances->get($selectedConnection->customer_id) ?? $accounts->accountBalance($selectedConnection->customer)),
        ];
    }
};

?>

<div class="space-y-6">

    <x-ui.page-header title="Disconnections" description="Review an active connection's balance, then record the day water was turned off." />

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif

    <section class="space-y-3 rounded-xl border border-amber-200 bg-white p-5" aria-labelledby="due-heading">
        <div>
            <flux:heading id="due-heading" size="lg">Due for disconnection · {{ number_format($due->total()) }}</flux:heading>
            <flux:text class="mt-1">Water bills overdue more than {{ config('billing.collections.disconnect_after_days') }} days, adding up to KES {{ number_format((float) config('billing.collections.disconnect_min_arrears')) }} or more. Each is sent a warning text first; record the disconnection here only once water is actually turned off.</flux:text>
        </div>
        @if ($due->total() === 0)
            <flux:text>Nobody meets the disconnection rule today.</flux:text>
        @else
            <div class="overflow-x-auto rounded-lg border">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-zinc-50"><tr><th class="p-2">Customer</th><th class="p-2">Overdue</th><th class="p-2">Since</th><th class="p-2">Warned</th><th class="p-2"></th></tr></thead>
                    <tbody>
                        @foreach ($due as $row)
                            <tr class="border-t" wire:key="due-{{ $row->id }}">
                                <td class="p-2"><a class="underline" href="{{ route('admin.billing.accounts.show', $row->id) }}" wire:navigate>{{ $row->name }}</a> <span class="text-zinc-500">· {{ $row->customer_number }}</span></td>
                                <td class="p-2"><x-ui.money :amount="(string) $row->overdue" /></td>
                                <td class="p-2 whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($row->since)->format('j M Y') }}</td>
                                <td class="p-2 whitespace-nowrap">{{ $row->warned_at ? \Carbon\CarbonImmutable::parse($row->warned_at)->timezone(\App\Support\BusinessDate::timezone())->format('j M Y') : 'Not yet' }}</td>
                                <td class="p-2 text-right">@if ($row->connection_id)<flux:button size="sm" wire:click="selectConnection({{ $row->connection_id }})">Review</flux:button>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $due->links() }}
        @endif
    </section>

    <div class="max-w-md">
        <flux:input wire:model.live.debounce.300ms="search" label="Find another active connection" icon="magnifying-glass" placeholder="Customer name, number, phone, connection or zone" />
    </div>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">

        <ul class="space-y-3" aria-label="Active connections">
            @forelse ($connections as $connection)
                <li @class(['rounded-xl border bg-white p-4', 'border-teal-300 ring-2 ring-teal-100' => $selectedConnection?->id === $connection->id, 'border-zinc-200' => $selectedConnection?->id !== $connection->id])>
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="font-semibold text-zinc-900">{{ $connection->customer->name }}</div>
                            <div class="text-sm text-zinc-500">{{ $connection->customer->customer_number }} · {{ $connection->connection_number }}@if ($connection->zone) · {{ $connection->zone }}@endif</div>
                            <div class="mt-1 text-sm"><x-ui.money :amount="(string) $connection->account_balance" balance /></div>
                        </div>
                        <flux:button size="sm" wire:click="selectConnection({{ $connection->id }})">Review</flux:button>
                    </div>
                </li>
            @empty
                <li class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500">
                    {{ mb_strlen(trim($search)) < \App\Queries\ConnectionSearch::MIN_LENGTH ? 'Customers due for disconnection are listed above. To disconnect anyone else, type at least '.\App\Queries\ConnectionSearch::MIN_LENGTH.' characters.' : 'No active connection matches.' }}
                </li>
            @endforelse
        </ul>

        {{-- =========================================================
             REVIEW / DISCONNECT
        ========================================================== --}}

        <div id="disconnection-review" class="scroll-mt-4" x-data x-on:connection-selected.window="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'start' }))">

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
                            class="text-xs font-medium text-zinc-500"
                        >
                            Account balance
                        </div>

                        <div class="mt-1 text-xl font-semibold">

                            <x-ui.money :amount="$selectedBalance" balance />

                        </div>
                    </div>


                    <form
                        wire:submit="review"
                        class="mt-5 space-y-4"
                    >

                        <flux:input
                            wire:model="effectiveDate"
                            label="Disconnection date"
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
                            This marks the connection <strong>disconnected</strong> from the date above and keeps the event in its history permanently.
                        </div>


                        <div class="flex justify-end">

                            <flux:button
                                type="submit"
                                variant="danger"
                            >
                                Review disconnection
                            </flux:button>

                        </div>

                    </form>

                    <x-ui.confirm name="confirm-disconnect" title="Disconnect this connection?" action="disconnect" confirmLabel="Disconnect service" danger>
                        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                            <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $selectedConnection->customer->name }}</dd>
                            <dt class="text-zinc-500">Connection</dt><dd>{{ $selectedConnection->connection_number }}</dd>
                            <dt class="text-zinc-500">Date</dt><dd>{{ $effectiveDate ? \Carbon\Carbon::parse($effectiveDate)->format('d M Y') : '—' }}</dd>
                            <dt class="text-zinc-500">Reason</dt><dd>{{ $reason }}</dd>
                            <dt class="text-zinc-500">Balance</dt><dd><x-ui.money :amount="$selectedBalance" balance /></dd>
                        </dl>
                        <p>Service stops from this date and the event is kept permanently in the connection history.</p>
                    </x-ui.confirm>

                </div>

            @endif

        </div>

    </div>

</div>