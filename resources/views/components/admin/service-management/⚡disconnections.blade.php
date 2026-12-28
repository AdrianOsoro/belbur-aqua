<?php

use App\Models\Connection;
use App\Queries\CollectionsWorklist;
use App\Queries\ConnectionSearch;
use App\Services\AccountService;
use App\Services\ConnectionStatusService;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';

    /** Due list: all, or only those not yet on the field list (linked from the dashboard). */
    #[\Livewire\Attributes\Url(as: 'due')]
    public string $dueFilter = 'all';

    /** amount: largest overdue first (the rule's order); priority: who to call first, with the reasons. */
    public string $dueOrder = 'amount';

    /** The review window is open. */
    public bool $showDetail = false;

    /** What was just done, shown as a green banner (in the window, or on the page once the list is finished). */
    public ?string $doneMessage = null;

    /**
     * After finishing a record: open the next one in the list, or close the window when there is none.
     *
     * @param  list<int>  $queue  the list before the action
     */
    private function finishAndAdvance(array $queue, int|false $position, string $done): void
    {
        $remaining = $this->queue();
        $next = null;
        if ($position !== false) {
            foreach (array_slice($queue, $position + 1) as $candidate) {
                if (in_array($candidate, $remaining, true)) {
                    $next = $candidate;
                    break;
                }
            }
        }
        if ($next !== null) {
            $this->selectConnection($next);
            $this->doneMessage = $done.' Now showing the next one ('.(array_search($next, $remaining, true) + 1).' of '.count($remaining).').';
        } else {
            $this->clearSelection();
            $this->doneMessage = $done.($position !== false ? ' All done: nothing left in this list.' : '');
        }
        $this->dispatch('toast', message: $this->doneMessage, type: 'success');
    }

    /** @var array<int, int|string> ticked rows of the due list (connection ids), for bulk actions */
    public array $selected = [];

    public string $bulkDate = '';

    public string $bulkReason = 'Non-payment of bills';

    public string $bulkNotes = '';

    /** @var array{done: list<string>, failed: list<string>}|null */
    public ?array $bulkResult = null;

    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    /** @return list<int> the due list being worked through, in order */
    private function queue(): array
    {
        return app(CollectionsWorklist::class)->queue($this->dueFilter === 'unsent');
    }

    /** Open the first customer of the list and work through it. */
    public function startQueue(): void
    {
        $first = $this->queue()[0] ?? null;
        if ($first !== null) {
            $this->selectConnection($first);
        }
    }

    /** Previous (-1) or next (+1) customer in the list. */
    public function step(int $direction): void
    {
        $queue = $this->queue();
        $index = array_search($this->selectedConnectionId, $queue, true);
        $target = $index === false ? ($queue[0] ?? null) : ($queue[$index + $direction] ?? null);
        if ($target !== null) {
            $this->selectConnection($target);
        }
    }

    public function selectAll(): void
    {
        $this->selected = array_map('strval', $this->queue());
    }

    public function clearSelected(): void
    {
        $this->selected = [];
    }

    /** @return list<int> ticked connections still due, in list order */
    private function selectedIds(): array
    {
        $ticked = array_map('intval', $this->selected);

        return array_values(array_filter($this->queue(), fn (int $id) => in_array($id, $ticked, true)));
    }

    public function sendSelectedToField(): void
    {
        $count = 0;
        $already = 0;
        $skipped = [];
        // Every ticked row, not only those still listed: one that left the list since the page opened (paid, on a
        // plan or hold) was dropped without a word.
        foreach (array_values(array_unique(array_map('intval', $this->selected))) as $connectionId) {
            try {
                $this->raiseDisconnectionJob($connectionId, $created);
                $created ? $count++ : $already++;
            } catch (ValidationException $e) {
                $skipped[] = collect($e->errors())->flatten()->first();
            }
        }
        $this->selected = [];
        $this->successMessage = $count.' '.Str::plural('customer', $count).' added to the field list (Jobs). Print it from Jobs → Print field list.'
            .($already > 0 ? ' '.$already.' '.($already === 1 ? 'was' : 'were').' already on it.' : '')
            .($skipped === [] ? '' : ' Not added: '.implode(' ', $skipped));
    }

    public function reviewBulk(): void
    {
        $this->bulkResult = null;
        $this->validate(...$this->bulkRules());
        Flux::modal('confirm-bulk-disconnect')->show();
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} the bulk form's rules and messages */
    private function bulkRules(): array
    {
        return [[
            'selected' => ['required', 'array', 'min:1'],
            'bulkDate' => ['bail', 'required', 'date', 'before_or_equal:'.\App\Support\BusinessDate::today()->toDateString(), fn (string $attribute, mixed $value, \Closure $fail) => \App\Support\BusinessDate::isLongAgo(Carbon::parse((string) $value)) ? $fail('The disconnection date '.\App\Support\BusinessDate::LONG_AGO_MESSAGE) : null],
            'bulkReason' => ['required', 'string', 'max:255'],
            'bulkNotes' => ['nullable', 'string', 'max:2000'],
        ], ['selected.required' => 'Tick the customers to disconnect first.', 'bulkDate.before_or_equal' => 'The disconnection date cannot be in the future.']];
    }

    /** Record the disconnection of every ticked connection, each on its own; one failing does not stop the rest. */
    public function disconnectSelected(ConnectionStatusService $service): void
    {
        // (The same checks as before the dialog opened: its date can be changed inside it, and 2016 typed there failed
        // every ticked row instead of the field.)
        $this->validate(...$this->bulkRules());
        $result = ['done' => [], 'failed' => []];
        foreach ($this->selectedIds() as $connectionId) {
            $connection = Connection::query()->with('customer:id,name')->find($connectionId);
            if ($connection === null) {
                continue;
            }
            try {
                $service->disconnect($connection, Carbon::parse($this->bulkDate), $this->bulkReason, Auth::user(), $this->bulkNotes ?: null,
                    (string) Str::uuid(), $connection->statusEvents()->orderByDesc('id')->value('id'));
                $result['done'][] = $connection->customer->name;
            } catch (ValidationException $e) {
                $result['failed'][] = $connection->customer->name.': '.collect($e->errors())->flatten()->first();
            }
        }
        $this->bulkResult = $result;
        $this->selected = [];
        Flux::modal('confirm-bulk-disconnect')->close();
    }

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
        $this->bulkDate = \App\Support\BusinessDate::today()->toDateString();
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

        // From the dashboard: open the first customer of the list straight away.
        if ($this->selectedConnectionId === null && request()->boolean('start')) {
            $this->startQueue();
        }
    }

    /** Send someone to turn the water off: a job on the field list, closed when the disconnection is recorded. */
    public function orderDisconnection(int $connectionId): void
    {
        try {
            $this->successMessage = $this->raiseDisconnectionJob($connectionId);
        } catch (ValidationException $e) {
            $this->successMessage = null;
            $this->dispatch('toast', message: collect($e->errors())->flatten()->first(), type: 'error');
        }
    }

    /**
     * Raise the field job, checked again under the customer's lock: a page opened earlier may still list a customer
     * who has since paid, agreed a plan or been put on hold (which cancel open jobs under the same lock).
     */
    private function raiseDisconnectionJob(int $connectionId, ?bool &$created = null): string
    {
        return DB::transaction(function () use ($connectionId, &$created) {
            $connection = Connection::query()->with('customer')->find($connectionId);
            if ($connection === null || $connection->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['field' => ($connection->connection_number ?? 'This connection').' is no longer connected: nothing to send.']);
            }
            \App\Models\Customer::query()->lockForUpdate()->findOrFail($connection->customer_id);
            if (! app(CollectionsWorklist::class)->isDue($connection->customer_id)) {
                throw ValidationException::withMessages(['field' => $connection->customer->name.' is no longer due for disconnection (paid, on a payment plan or on hold).']);
            }
            $order = app(\App\Services\WorkOrderService::class)->raise('disconnection:'.$connection->id, [
                'type' => 'DISCONNECTION', 'connection_id' => $connection->id,
                'title' => 'Disconnect '.$connection->connection_number.' for arrears',
                'description' => 'Balance KES '.\App\Support\Decimal::format(app(\App\Services\AccountService::class)->accountBalance($connection->customer)).'. Record the disconnection here once the water is off.',
            ], Auth::user());
            $created = $order->wasRecentlyCreated;

            return $order->number().($created ? ' is on' : ' was already on').' the field list for '.$connection->customer->name.'.';
        });
    }

    private function warningTextsOn(): bool
    {
        return (bool) config('sms.send.disconnection_warning', true);
    }

    /** Switch the warning texts to what the dialog said (not simply the other way: someone may have switched them since). */
    public function setWarningTexts(bool $on): void
    {
        \App\Support\Settings::save(['sms.send.disconnection_warning' => $on], Auth::user());
        Flux::modal('confirm-warning-texts')->close();
        $this->dispatch('toast', message: 'Warning texts are '.($on ? 'on' : 'off').'.', type: 'success');
    }

    public function selectConnection(int $connectionId): void
    {
        $this->doneMessage = null;
        $connection = Connection::query()
            ->where('status', 'ACTIVE')
            ->findOrFail($connectionId);

        $this->selectedConnectionId = $connection->id;

        $this->expectedStatusEventId = $connection->statusEvents()->orderByDesc('id')->value('id');
        $this->operationKey = (string) Str::uuid();

        $this->effectiveDate = \App\Support\BusinessDate::today()->toDateString();

        $this->reason = 'Non-payment of bills';

        $this->showDetail = true;

        $this->notes = '';

        $this->successMessage = null;

        $this->resetValidation();
    }

    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;
        $this->showDetail = false;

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
        $queue = $this->queue();
        $position = array_search($connection->id, $queue, true);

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
        $message =
            "Disconnection recorded for {$customerName}. Current service status: {$currentStatus}. Replaying this action does not change the current status.";
        Flux::modal('confirm-disconnect')->close();

        // Working through the list: go straight on to the next customer, or close when the list is done.
        if ($currentStatus === 'DISCONNECTED') {
            $this->finishAndAdvance($queue, $position, "Disconnected {$customerName} ({$connection->connection_number}).");
        } else {
            $this->successMessage = $message;
        }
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
                'bail',
                'required',
                'date',
                // Caught on review, not only on the final confirm.
                'before_or_equal:'.\App\Support\BusinessDate::today()->toDateString(),
                // (Nor a year typed wrong: dated 2016 for 2026, the months before it could no longer be billed.)
                fn (string $attribute, mixed $value, \Closure $fail) => \App\Support\BusinessDate::isLongAgo(Carbon::parse((string) $value)) ? $fail('The disconnection date '.\App\Support\BusinessDate::LONG_AGO_MESSAGE) : null,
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
        ], ['effectiveDate.before_or_equal' => 'The disconnection date cannot be in the future.']);
    }

    /** @return array<string, mixed> */
    public function with(ConnectionSearch $search, AccountService $accounts, CollectionsWorklist $worklist): array
    {
        $connections = $search->find($this->search, status: 'ACTIVE', limit: 25, requireTerm: true);
        $balances = $accounts->accountBalances($connections->pluck('customer_id'));
        $connections->each(fn ($connection) => $connection->setAttribute('account_balance', $balances->get($connection->customer_id)));

        $selectedConnection = $this->selectedConnectionId === null ? null : Connection::query()
            ->with(['customer', 'statusEvents' => fn ($query) => $query->orderByDesc('effective_date')->orderByDesc('id')])
            ->find($this->selectedConnectionId);

        return [
            'warningTextsOn' => $this->warningTextsOn(),
            'fieldAfterDays' => (int) config('billing.collections.auto_field_after_days', 0),
            'connections' => $connections,
            'selectedConnection' => $selectedConnection,
            'due' => $worklist->paginate(10, notSentOnly: $this->dueFilter === 'unsent', whoToCallFirst: $this->dueOrder === 'priority' && $worklist->hasPriorities()),
            'hasPriorities' => $worklist->hasPriorities(),
            'dueUnsent' => $worklist->unsentCount(),
            'protected' => $worklist->protectedCustomers(),
            'ordered' => \App\Models\WorkOrder::query()->open()->where('type', 'DISCONNECTION')->pluck('connection_id')->map(fn ($id) => (int) $id)->all(),
            'queueIds' => $queueIds = $this->queue(),
            'queuePosition' => $selectedConnection ? array_search($selectedConnection->id, $queueIds, true) : false,
            'selectedBalance' => $selectedConnection === null ? '0.00'
                : ($balances->get($selectedConnection->customer_id) ?? $accounts->accountBalance($selectedConnection->customer)),
            // Whether the customer meets the disconnection rule, and when they were warned (null: not due).
            'selectedDue' => $selectedConnection === null ? null
                : DB::query()->fromSub($worklist->dueForDisconnection(), 'due')->where('id', $selectedConnection->customer_id)->first(),
            // The ticked customers, for the bulk confirmation: names, overdue amounts and warnings.
            'bulkRows' => $this->selected === [] ? collect()
                : DB::query()->fromSub($worklist->dueForDisconnection(), 'due')->whereIn('connection_id', $this->selectedIds())
                    ->orderByDesc('overdue')->get(['connection_id', 'name', 'customer_number', 'overdue', 'warned_at']),
        ];
    }
};

?>

<div class="space-y-8">

    <x-ui.page-header title="Disconnections" description="Review an active connection's balance, then record the day water was turned off." />

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif

    @if ($doneMessage && ! $showDetail)
        <x-ui.notice>{{ $doneMessage }}</x-ui.notice>
    @endif

    <flux:input wire:model.live.debounce.300ms="search" label="Find any active connection" icon="magnifying-glass" placeholder="Name, number, phone or zone" />

    {{-- Straight under the box: below the whole due list, it looked as if nobody was found. --}}
    @if ($connections->isNotEmpty() || mb_strlen(trim($search)) >= \App\Queries\ConnectionSearch::MIN_LENGTH)
    <section class="space-y-3" aria-label="Search results">
        <ul class="grid gap-3 md:grid-cols-2 xl:grid-cols-3" aria-label="Active connections">
            @forelse ($connections as $connection)
                <li @class(['rounded-xl border bg-white p-4', 'border-accent-line ring-2 ring-accent-line' => $selectedConnection?->id === $connection->id, 'border-line' => $selectedConnection?->id !== $connection->id])>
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
                <li class="md:col-span-2 xl:col-span-3"><x-ui.empty title="No active connection matches">Try a customer name, number, phone, connection or zone.</x-ui.empty></li>
            @endforelse
        </ul>
    </section>
    @endif

    <section class="space-y-3 rounded-xl border border-amber-200 bg-white p-5" aria-labelledby="due-heading">
        <div>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading level="2" id="due-heading" size="lg">Due for disconnection · {{ number_format($due->total()) }}</flux:heading>
                <div class="flex gap-1 rounded-lg border border-line bg-white p-1" role="group" aria-label="Show">
                    <button type="button" wire:click="$set('dueFilter', 'all')" aria-pressed="{{ $dueFilter !== 'unsent' ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1 text-sm font-medium', 'bg-accent text-white' => $dueFilter !== 'unsent', 'text-zinc-600 hover:bg-surface-muted' => $dueFilter === 'unsent'])>All due</button>
                    <button type="button" wire:click="$set('dueFilter', 'unsent')" aria-pressed="{{ $dueFilter === 'unsent' ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1 text-sm font-medium', 'bg-accent text-white' => $dueFilter === 'unsent', 'text-zinc-600 hover:bg-surface-muted' => $dueFilter !== 'unsent'])>Not on field list yet <span class="opacity-75">{{ $dueUnsent }}</span></button>
                </div>
            </div>
            @if ($hasPriorities)
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-zinc-600">Order:</span>
                    <div class="flex gap-1 rounded-lg border border-line bg-white p-1" role="group" aria-label="Order the list">
                        <button type="button" wire:click="$set('dueOrder', 'amount')" aria-pressed="{{ $dueOrder !== 'priority' ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1 font-medium', 'bg-accent text-white' => $dueOrder !== 'priority', 'text-zinc-600 hover:bg-surface-muted' => $dueOrder === 'priority'])>Largest amount first</button>
                        <button type="button" wire:click="$set('dueOrder', 'priority')" aria-pressed="{{ $dueOrder === 'priority' ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1 font-medium', 'bg-accent text-white' => $dueOrder === 'priority', 'text-zinc-600 hover:bg-surface-muted' => $dueOrder !== 'priority'])>Who to call first</button>
                    </div>
                    @if ($dueOrder === 'priority')
                        <span class="text-zinc-600">From how each customer has paid this year, with the reasons. The same people as by amount.</span>
                    @endif
                </div>
            @endif
            <flux:text class="mt-1">Water bills overdue more than {{ config('billing.collections.disconnect_after_days') }} days, adding up to <x-ui.money :amount="(string) config('billing.collections.disconnect_min_arrears')" /> or more. Record the disconnection here only once water is actually turned off.</flux:text>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-surface-subtle px-3 py-2 text-sm">
                <p class="min-w-0 flex-1 basis-64"><strong>Warning texts are {{ $warningTextsOn ? 'on' : 'off' }}.</strong>
                    @if ($warningTextsOn)
                        Each customer is texted a warning first{{ $fieldAfterDays > 0 ? ', and goes on the field list '.$fieldAfterDays.' '.Str::plural('day', $fieldAfterDays).' later if still unpaid' : '' }}.
                    @else
                        No warning is sent.{{ $fieldAfterDays > 0 ? ' Customers still go on the field list by themselves.' : '' }}
                    @endif
                </p>
                <flux:button size="sm" x-on:click="$flux.modal('confirm-warning-texts').show()">{{ $warningTextsOn ? 'Switch off' : 'Switch on' }}</flux:button>
            </div>
        </div>
        @if ($bulkResult)
            <x-ui.notice :variant="$bulkResult['failed'] === [] ? 'success' : 'warning'">
                <div>
                    <p><strong>{{ count($bulkResult['done']) }} disconnected</strong>@if ($bulkResult['done'] !== []): {{ implode(', ', $bulkResult['done']) }}@endif.</p>
                    @if ($bulkResult['failed'] !== [])
                        <p class="mt-1"><strong>{{ count($bulkResult['failed']) }} not disconnected:</strong></p>
                        <ul class="list-disc pl-5">@foreach ($bulkResult['failed'] as $failure)<li>{{ $failure }}</li>@endforeach</ul>
                    @endif
                </div>
            </x-ui.notice>
        @endif
        @if ($due->total() === 0)
            <x-ui.empty :title="'Nobody '.($dueFilter === 'unsent' ? 'is left in this list' : 'meets the disconnection rule today')">{{ $dueFilter === 'unsent' ? 'Everyone due is already on the field list.' : 'Customers appear here once their water bills are overdue long enough.' }}</x-ui.empty>
        @else
            {{-- Work through the list: one by one in the review window, or tick and act on many at once. --}}
            <div class="flex flex-wrap items-center gap-2 rounded-lg border border-line bg-surface-subtle p-2">
                <flux:button size="sm" variant="primary" icon="play" wire:click="startQueue">Start with the most overdue</flux:button>
                <span class="mx-1 h-6 w-px bg-zinc-300" aria-hidden="true"></span>
                @if (count($selected) > 0)
                    <span class="text-sm font-medium">{{ count($selected) }} ticked</span>
                    <flux:button size="sm" wire:click="sendSelectedToField">Send ticked to field</flux:button>
                    <flux:button size="sm" variant="danger" wire:click="reviewBulk">Disconnect ticked…</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="clearSelected">Clear</flux:button>
                @else
                    <flux:button size="sm" variant="ghost" wire:click="selectAll">Tick all {{ count($queueIds) }} in this list</flux:button>
                    <span class="text-sm text-zinc-500">or tick customers below to act on several at once.</span>
                @endif
            </div>
            <flux:error name="selected" />
            <div class="ba-tablewrap rounded-lg border">
                <table class="ba-table ba-table-stack">
                    <caption class="sr-only">Customers due for disconnection</caption>
                    <thead><tr><th scope="col">Customer</th><th scope="col" class="w-12"><span class="sr-only">Tick</span></th><th scope="col">Overdue</th><th scope="col">Since</th><th scope="col">Warned</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($due as $row)
                            <tr wire:key="due-{{ $row->id }}">
                                <td data-label="Customer"><a class="ba-tap font-semibold text-ink underline hover:text-accent" href="{{ route('admin.billing.accounts.show', $row->id) }}" wire:navigate>{{ $row->name }}</a> <span class="text-zinc-500">· {{ $row->customer_number }}</span>
                                    @if ($dueOrder === 'priority' && isset($row->priority_reasons))
                                        <ul class="mt-1 space-y-0.5 text-xs text-zinc-600">@foreach (json_decode((string) $row->priority_reasons, true) ?: [] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
                                    @endif
                                </td>
                                <td data-label="Tick to disconnect">@if ($row->connection_id)<label class="-m-2 inline-flex size-11 cursor-pointer items-center justify-center"><input type="checkbox" class="size-5 rounded border-zinc-300" wire:model.live="selected" value="{{ $row->connection_id }}" aria-label="Tick {{ $row->name }}"></label>@endif</td>
                                <td data-label="Overdue" class="ba-stack-key"><x-ui.money :amount="(string) $row->overdue" /></td>
                                <td data-label="Since" class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($row->since)->format('j M Y') }}</td>
                                <td data-label="Warned" class="whitespace-nowrap">{{ $row->warned_at ? \Carbon\CarbonImmutable::parse($row->warned_at)->timezone(\App\Support\BusinessDate::timezone())->format('j M Y') : ($row->unreachable_at ? 'Not yet: text not delivered' : 'Not yet') }}</td>
                                <td class="ba-table-actions">@if ($row->connection_id)
                                    @if (in_array($row->connection_id, $ordered, true))
                                        <span class="mr-2 text-xs text-zinc-500">On field list</span>
                                    @else
                                        <flux:button size="sm" variant="ghost" wire:click="orderDisconnection({{ $row->connection_id }})">Send to field</flux:button>
                                    @endif
                                    <flux:button size="sm" wire:click="selectConnection({{ $row->connection_id }})">Review</flux:button>
                                @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $due->links() }}
        @endif
        @if ($protected->isNotEmpty())
            <details class="text-sm">
                <summary class="cursor-pointer text-zinc-600">{{ $protected->count() }} {{ Str::plural('customer', $protected->count()) }} left out on purpose (payment plan or paused collections)</summary>
                <ul class="mt-2 divide-y rounded-lg border">
                    @foreach ($protected as $row)
                        <li class="flex flex-wrap justify-between gap-2 px-3 py-2">
                            <a class="ba-tap underline" href="{{ route('admin.billing.accounts.show', $row->id) }}" wire:navigate>{{ $row->name }} · {{ $row->customer_number }}</a>
                            <span class="text-zinc-600">
                                @if ($row->plan_id) Payment plan, <x-ui.money :amount="(string) $row->plan_total" /> @endif
                                @if ($row->hold_until) Paused until {{ \Carbon\CarbonImmutable::parse($row->hold_until)->format('j M Y') }}: {{ $row->hold_reason }} @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>


        {{-- =========================================================
             REVIEW / DISCONNECT
        ========================================================== --}}

        <x-ui.confirm name="confirm-warning-texts" :title="$warningTextsOn ? 'Switch warning texts off?' : 'Switch warning texts on?'" :action="'setWarningTexts('.($warningTextsOn ? 'false' : 'true').')'" :confirmLabel="$warningTextsOn ? 'Switch off' : 'Switch on'">
            @if ($warningTextsOn)
                <p>Customers due for disconnection will no longer be texted first.{{ $fieldAfterDays > 0 ? ' They still go on the field list by themselves.' : '' }}</p>
            @else
                <p>Every customer due for disconnection will be texted a warning at 9:00 in the morning, including those already listed.{{ $fieldAfterDays > 0 ? ' They go on the field list '.$fieldAfterDays.' '.Str::plural('day', $fieldAfterDays).' later if still unpaid, even if the text could not reach them.' : '' }}</p>
            @endif
        </x-ui.confirm>

        <flux:modal name="confirm-bulk-disconnect" class="w-full max-w-lg">
            <form wire:submit="disconnectSelected" class="space-y-4">
                <flux:heading level="2" size="lg">Disconnect {{ count($selected) }} {{ Str::plural('connection', count($selected)) }}?</flux:heading>
                <flux:text>Only for connections whose water has actually been turned off. Any that cannot be recorded are listed afterwards; the rest still go through.</flux:text>
                @if ($bulkRows->isNotEmpty())
                    <div class="ba-tablewrap max-h-56 overflow-y-auto rounded-lg border border-line">
                        <table class="ba-table ba-table-stack">
                            <caption class="sr-only">Connections to be recorded as disconnected</caption>
                            <thead><tr><th scope="col">Customer</th><th scope="col" class="text-right">Overdue</th></tr></thead>
                            <tbody>
                                @foreach ($bulkRows as $row)
                                    <tr wire:key="bulk-row-{{ $row->connection_id }}">
                                        <td data-label="Customer">{{ $row->name }} <span class="text-xs text-zinc-500">{{ $row->customer_number }}</span>
                                            @if ($row->warned_at === null)<span class="block text-xs font-medium text-amber-800">Not warned yet</span>@endif
                                        </td>
                                        <td data-label="Overdue" class="ba-stack-key whitespace-nowrap text-right"><x-ui.money :amount="(string) $row->overdue" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="font-semibold">
                                <tr><td data-label="Total overdue" class="ba-stack-key">Total overdue</td><td data-label="Total overdue" class="ba-stack-key whitespace-nowrap text-right"><x-ui.money :amount="\App\Support\Decimal::normalize((string) $bulkRows->reduce(fn ($sum, $row) => bcadd($sum, (string) $row->overdue, 2), '0'))" /></td></tr>
                            </tfoot>
                        </table>
                    </div>
                    @if (($unwarned = $bulkRows->whereNull('warned_at')->count()) > 0)
                        <x-ui.notice variant="warning">{{ $unwarned }} of them {{ $unwarned === 1 ? 'has' : 'have' }} not been sent a disconnection warning yet.</x-ui.notice>
                    @endif
                @endif
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="bulkDate" type="date" label="Disconnection date" />
                    <flux:select wire:model="bulkReason" label="Reason">
                        @foreach (\App\Models\ConnectionStatusEvent::DISCONNECTION_REASONS as $option)
                            <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <flux:input wire:model="bulkNotes" label="Notes (optional)" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Go back</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="danger">Disconnect {{ count($selected) }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="disconnection-review" variant="flyout" class="w-full max-w-xl" wire:model.self="showDetail" wire:close="clearSelection">

            @if ($selectedConnection)

                <div class="space-y-4">
            @if ($doneMessage)
                <x-ui.notice>{{ $doneMessage }}</x-ui.notice>
            @endif
                    @if ($queuePosition !== false)
                        {{-- Working through the list without going back to it. --}}
                        <div class="mb-4 flex items-center justify-between gap-2 rounded-lg bg-surface-subtle px-3 py-2 text-sm">
                            <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="step(-1)" :disabled="$queuePosition === 0">Previous</flux:button>
                            <span class="font-medium">{{ $queuePosition + 1 }} of {{ count($queueIds) }} {{ $dueFilter === 'unsent' ? 'not on the field list' : 'due' }}</span>
                            <flux:button size="sm" variant="ghost" icon:trailing="chevron-right" wire:click="step(1)" :disabled="$queuePosition >= count($queueIds) - 1">Next</flux:button>
                        </div>
                    @endif
                    @if ($successMessage)
                        <x-ui.notice class="mb-4">{{ $successMessage }}</x-ui.notice>
                    @endif

                    <div
                        class="flex items-start justify-between gap-4"
                    >
                        <div>

                            <flux:heading level="2" size="lg">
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


                    <x-ui.stat label="Account balance" class="mt-5"><x-ui.money :amount="$selectedBalance" balance /></x-ui.stat>


                    <form
                        wire:submit="review"
                        class="mt-5 space-y-4"
                    >

                        <flux:input
                            wire:model="effectiveDate"
                            label="Disconnection date"
                            type="date"
                        />


                        <flux:select wire:model="reason" label="Reason">
                            @foreach (\App\Models\ConnectionStatusEvent::DISCONNECTION_REASONS as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>


                        <flux:textarea
                            wire:model="notes"
                            label="Notes"
                            rows="4"
                            placeholder="Additional details..."
                        />


                        <x-ui.notice variant="warning">This marks the connection <strong>disconnected</strong> from the date above and keeps the event in its history permanently.</x-ui.notice>


                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <span class="text-xs text-zinc-500">@if ($queuePosition !== false) After this, the next customer opens. @endif</span>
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
                            <dt class="text-zinc-500">Date</dt><dd>{{ $effectiveDate ? \Carbon\Carbon::parse($effectiveDate)->format('j M Y') : '—' }}</dd>
                            <dt class="text-zinc-500">Reason</dt><dd>{{ $reason }}</dd>
                            <dt class="text-zinc-500">Balance</dt><dd><x-ui.money :amount="$selectedBalance" balance /></dd>
                        </dl>
                        @if ($selectedDue === null)
                            <x-ui.notice variant="warning">
                                Not due for disconnection: overdue water bills are under <x-ui.money :amount="(string) config('billing.collections.disconnect_min_arrears')" />, less than {{ config('billing.collections.disconnect_after_days') }} days overdue, or covered by a payment plan or hold. Only continue for another reason, such as the customer asking.
                            </x-ui.notice>
                        @elseif ($selectedDue->warned_at === null)
                            <x-ui.notice variant="warning">Not warned yet: no disconnection warning text has been sent for this debt.</x-ui.notice>
                        @endif
                        <p>Service stops from this date and the event is kept permanently in the connection history.</p>
                    </x-ui.confirm>

                </div>

            @endif

        </flux:modal>

</div>
