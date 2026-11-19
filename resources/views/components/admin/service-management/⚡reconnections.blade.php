<?php

use App\Models\Connection;
use App\Models\ReconnectionRequest;
use App\Queries\ConnectionSearch;
use App\Services\AccountService;
use App\Services\ReconnectionService;
use App\Support\Decimal;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    /** Most disconnected connections listed at once; a notice shows if there are ever more. */
    private const LIST_LIMIT = 5000;

    #[\Livewire\Attributes\Url]
    public string $search = '';

    /** all | ready (paid up, nothing started) | started (fee assessed or approved) */
    #[\Livewire\Attributes\Url]
    public string $show = 'all';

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

    #[Locked]
    public ?int $selectedConnectionId = null;

    #[Locked]
    public ?int $selectedRequestId = null;

    #[Locked]
    public ?int $selectedDisconnectionId = null;

    #[Locked]
    public ?string $requestOperationKey = null;

    public string $effectiveDate = '';

    public string $notes = '';

    public bool $allowWaterArrears = false;

    public bool $allowUnpaidFee = false;

    public string $approvalReason = '';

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
        if ($this->selectedConnectionId === null && request()->boolean('start')) {
            $this->startQueue();
        }
    }

    public function selectConnection(int $connectionId): void
    {
        $connection = Connection::query()->where('status', 'DISCONNECTED')->findOrFail($connectionId);
        $this->clearSelection();
        $this->doneMessage = null;
        $this->selectedConnectionId = $connection->id;
        $this->selectedDisconnectionId = $connection->statusEvents()
            ->where('event_type', 'DISCONNECTION')->orderByDesc('id')->value('id');
        $this->requestOperationKey = (string) Str::uuid();
        $this->showDetail = true;
        $this->selectedRequestId = ReconnectionRequest::query()->where('connection_id', $connection->id)
            ->whereIn('status', ['PENDING', 'APPROVED'])->latest('id')->value('id');
        // A customer keeping an agreed payment plan may be reconnected with the plan's arrears still owed.
        $plan = \App\Models\PaymentArrangement::query()->where('customer_id', $connection->customer_id)->where('status', 'ACTIVE')->first();
        if ($plan) {
            $this->allowWaterArrears = true;
            $this->approvalReason = 'On payment plan agreed '.$plan->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y').' (KES '.\App\Support\Decimal::format((string) $plan->total_amount).').';
        }
    }

    public function clearSelection(): void
    {
        $this->reset('selectedConnectionId', 'selectedRequestId', 'selectedDisconnectionId', 'requestOperationKey', 'notes', 'allowWaterArrears', 'allowUnpaidFee', 'approvalReason', 'successMessage', 'showDetail');
        $this->effectiveDate = \App\Support\BusinessDate::today()->toDateString();
        $this->resetValidation();
    }

    public function requestFee(ReconnectionService $service): void
    {
        $this->perform(function () use ($service) {
            if ($this->requestOperationKey === null) {
                throw ValidationException::withMessages(['request' => 'Select the connection before assessing its fee.']);
            }
            $request = $service->request(Connection::findOrFail($this->selectedConnectionId), Auth::user(), $this->notes ?: null, $this->selectedDisconnectionId, $this->requestOperationKey);
            $this->selectedRequestId = $request->id;
            $connection = $request->connection()->firstOrFail();
            $this->successMessage = 'Reconnection fee of KES '.\App\Support\Decimal::format((string) $request->fee_amount)." charged. Current service status: {$connection->status}.";
            Flux::modal('confirm-reconnection-fee')->close();
        });
    }

    /** Check the exception fields, then show what approving will mean before doing it. */
    public function reviewApproval(): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $this->resetValidation();
        if ($this->approvalIsValid()) {
            Flux::modal('confirm-approval')->show();
        }
    }

    private function approvalIsValid(): bool
    {
        $this->validate(['approvalReason' => [
            $this->allowWaterArrears || $this->allowUnpaidFee ? 'required' : 'nullable', 'string', 'max:2000',
        ]], ['approvalReason.required' => 'An exception reason is required.']);
        if (($this->allowWaterArrears || $this->allowUnpaidFee) && trim($this->approvalReason) === '') {
            $this->addError('approvalReason', 'An exception reason is required.');

            return false;
        }

        return true;
    }

    public function approve(ReconnectionService $service): void
    {
        if (! $this->approvalIsValid()) {
            return;
        }
        $this->perform(function () use ($service) {
            $service->approve($this->selectedRequest(), Auth::user(), $this->allowWaterArrears, $this->allowUnpaidFee, $this->approvalReason ?: null);
            Flux::modal('confirm-approval')->close();
            $this->successMessage = 'Approval recorded. Service remains disconnected until actual reconnection is confirmed.';
        });
    }

    /** The customer withdrew, or it was requested by mistake: the fee is dropped, anything paid becomes credit. */
    public function cancelRequest(ReconnectionService $service): void
    {
        $this->validate(['notes' => ['required', 'string', 'max:500']], ['notes.required' => 'Write in Notes why the request is cancelled.']);
        $this->perform(function () use ($service) {
            $service->cancel($this->selectedRequest(), Auth::user(), $this->notes);
            Flux::modal('confirm-cancel-reconnection')->close();
            // A new request can be started from here: with the old retry key it came back as the cancelled one.
            $this->notes = '';
            $this->selectedRequestId = null;
            $this->requestOperationKey = (string) Str::uuid();
            $this->successMessage = 'Request cancelled. The fee is no longer charged; anything paid towards it is now credit on the account.';
        });
    }

    public function confirm(ReconnectionService $service): void
    {
        $this->validate(['effectiveDate' => ['required', 'date']]);
        $this->perform(function () use ($service) {
            $queue = $this->queue();
            $position = array_search($this->selectedConnectionId, $queue, true);
            $event = $service->confirm($this->selectedRequest(), Carbon::parse($this->effectiveDate), Auth::user(), $this->notes ?: null);
            $connection = Connection::findOrFail($this->selectedConnectionId);
            $latestEventId = $connection->statusEvents()->orderByDesc('id')->value('id');
            $this->successMessage = $connection->status === 'ACTIVE' && $latestEventId === $event->id
                ? 'Actual reconnection confirmed. Service is now active.'
                : "Reconnection recorded, but service state has since changed. Current status: {$connection->status}. Refresh before continuing.";
            Flux::modal('confirm-reconnection')->close();
            if ($connection->status === 'ACTIVE' && $latestEventId === $event->id) {
                $this->finishAndAdvance($queue, $position, 'Reconnected '.$connection->customer->name.' ('.$connection->connection_number.'): water is on.');
            }
        });
    }

    private function selectedRequest(): ReconnectionRequest
    {
        // Only an open request: one cancelled meanwhile by another admin is not acted on from a stale screen.
        $request = ReconnectionRequest::query()->where('connection_id', $this->selectedConnectionId)->findOrFail($this->selectedRequestId);
        if (! in_array($request->status, ['PENDING', 'APPROVED'], true)) {
            throw ValidationException::withMessages(['request' => 'This request was '.strtolower($request->status).' meanwhile. Reopen the customer to see where it stands.']);
        }

        return $request;
    }

    private function perform(callable $action): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $this->successMessage = null;
        $this->resetValidation();
        $this->validate(['selectedConnectionId' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:2000']]);
        try {
            $action();
        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('workflow', 'Unable to complete reconnection action. Please refresh and try again.');
        }
    }

    /**
     * The disconnected connections for the list and its filters, with balance and open request.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Collection<int, Connection>, 1: array<string, int>}
     */
    private function rows(ConnectionSearch $search): array
    {
        // Every disconnected connection (the search's default 50 silently cut the list short).
        $connections = $search->find($this->search, status: 'DISCONNECTED', limit: self::LIST_LIMIT, with: ['customer', 'latestDisconnection']);
        // Overdue water bills (what approval checks): a bill not yet due, new-service and reconnection fees
        // do not block a reconnection.
        $accounts = app(AccountService::class);
        $arrears = $accounts->overdueWaterArrearsFor($connections->pluck('customer_id'));
        $balances = $accounts->accountBalances($connections->pluck('customer_id'));
        $requests = ReconnectionRequest::query()->whereIn('connection_id', $connections->modelKeys())->whereIn('status', ['PENDING', 'APPROVED'])
            ->latest('id')->get()->unique('connection_id')->keyBy('connection_id');
        $connections->each(function (Connection $connection) use ($arrears, $balances, $requests) {
            $connection->setAttribute('water_arrears', $arrears->get($connection->customer_id, '0.00'));
            $connection->setAttribute('balance', $balances->get($connection->customer_id, '0.00'));
            $connection->setAttribute('open_request', $requests->get($connection->id));
        });
        // Paid up and nothing started, for an open account (as on the dashboard): a closed account is not reconnected.
        $ready = fn ($c) => ! $requests->has($c->id) && $c->customer?->status === 'ACTIVE'
            && \App\Support\Decimal::compare((string) $c->water_arrears, '0') <= 0;
        $counts = [
            'all' => $connections->count(),
            'ready' => $connections->filter($ready)->count(),
            'started' => $connections->filter(fn ($c) => $requests->has($c->id))->count(),
        ];
        $filtered = match ($this->show) {
            'ready' => $connections->filter($ready)->values(),
            'started' => $connections->filter(fn ($c) => $requests->has($c->id))->values(),
            default => $connections,
        };

        return [$filtered, $counts];
    }

    /** @return list<int> the list being worked through, in order */
    private function queue(): array
    {
        return array_values($this->rows(app(ConnectionSearch::class))[0]->modelKeys());
    }

    /** Open the first in the list (from the dashboard: ?start=1). */
    public function startQueue(): void
    {
        $first = $this->queue()[0] ?? null;
        if ($first !== null) {
            $this->selectConnection($first);
        }
    }

    public function step(int $direction): void
    {
        $queue = $this->queue();
        $index = array_search($this->selectedConnectionId, $queue, true);
        $target = $index === false ? ($queue[0] ?? null) : ($queue[$index + $direction] ?? null);
        if ($target !== null) {
            $this->selectConnection($target);
        }
    }

    /**
     * What the customer pays to have the water back: overdue water bills plus the reconnection fee (charged, or
     * still to be charged), less any credit not yet used. Null once the request is approved (nothing left to pay).
     *
     * @return array{total: string, water: string, fee: string, credit: string}|null
     */
    private function toCollect(Connection $connection, ?ReconnectionRequest $request): ?array
    {
        if ($request?->status === 'APPROVED') {
            return null;
        }
        $accounts = app(AccountService::class);
        $water = $accounts->overdueWaterArrears($connection->customer);
        $fee = $request ? app(ReconnectionService::class)->feeOutstanding($request) : Decimal::normalize((string) config('billing.reconnection_fee'));
        // Once the fee is charged, credit already pays it (feeOutstanding is net of it); before, it will.
        $balance = $accounts->accountBalance($connection->customer);
        $credit = $request === null && Decimal::compare($balance, '0') < 0 ? ltrim($balance, '-') : '0.00';
        $total = Decimal::subtract(Decimal::add($water, $fee), $credit);

        return ['total' => Decimal::compare($total, '0') > 0 ? $total : '0.00', 'water' => $water, 'fee' => $fee, 'credit' => $credit];
    }

    /** @return array<string, mixed> */
    public function with(ConnectionSearch $search): array
    {
        [$connections, $counts] = $this->rows($search);
        $selectedConnection = $this->selectedConnectionId
            ? ($connections->find($this->selectedConnectionId) ?? Connection::with(['customer', 'latestDisconnection'])->find($this->selectedConnectionId))
            : null;
        $request = $this->selectedRequestId
            ? ReconnectionRequest::with('latestApproval.approvedBy')->withSum('paymentAllocations', 'amount')
                ->where('connection_id', $this->selectedConnectionId)->find($this->selectedRequestId)
            : null;

        return [
            'connections' => $connections,
            'counts' => $counts,
            'selectedConnection' => $selectedConnection,
            'lastDisconnection' => $selectedConnection?->latestDisconnection,
            'request' => $request,
            'waterArrears' => $selectedConnection ? app(AccountService::class)->overdueWaterArrears($selectedConnection->customer) : '0.00',
            'feeOutstanding' => $request ? app(ReconnectionService::class)->feeOutstanding($request) : null,
            // Credit on the account pays the fee: staff asked why "outstanding" was lower than the fee.
            'accountBalance' => $selectedConnection ? app(AccountService::class)->accountBalance($selectedConnection->customer) : '0.00',
            'toCollect' => $selectedConnection ? $this->toCollect($selectedConnection, $request) : null,
            'automatic' => (bool) config('billing.reconnection_automatic', false),
            'onPlan' => $selectedConnection !== null && \App\Models\PaymentArrangement::query()
                ->where('customer_id', $selectedConnection->customer_id)->where('status', 'ACTIVE')->exists(),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Reconnections" :description="config('billing.reconnection_automatic')
        ? 'To get the water back, a disconnected customer pays their overdue water bills and the reconnection fee. Take the payment here: the system then approves the reconnection and raises a job for the field team. Confirm here once the water is flowing.'
        : 'To get the water back, a disconnected customer pays their overdue water bills and the reconnection fee. Take the payment here, approve the reconnection, and confirm once the water is flowing.'" />

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif

    @if ($doneMessage && ! $showDetail)
        <x-ui.notice>{{ $doneMessage }}</x-ui.notice>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-64 flex-1">
            <flux:input wire:model.live.debounce.300ms="search" label="Search disconnected connections" icon="magnifying-glass" placeholder="Name, number, phone or zone" />
        </div>
        <div class="flex gap-1 rounded-lg border border-line bg-white p-1" role="group" aria-label="Show">
            @foreach (['all' => 'All disconnected', 'ready' => 'Paid up, ready', 'started' => 'Reconnection started'] as $value => $label)
                <button type="button" wire:click="$set('show', '{{ $value }}')" aria-pressed="{{ $show === $value ? 'true' : 'false' }}"
                    @class(['rounded-md px-3 py-1.5 text-sm font-medium', 'bg-accent text-white' => $show === $value, 'text-zinc-600 hover:bg-surface-muted' => $show !== $value])>{{ $label }} <span class="opacity-75">{{ $counts[$value] }}</span></button>
            @endforeach
        </div>
    </div>

    @if ($counts['all'] >= 5000)
        <x-ui.notice variant="warning">Showing the first 5,000 disconnected connections. Search to find others.</x-ui.notice>
    @endif
    <div class="ba-tablewrap rounded-xl border border-line bg-white">
        <table class="ba-table ba-table-stack">
            <caption class="sr-only">Disconnected connections</caption>
            <thead><tr><th scope="col">Customer</th><th scope="col">Connection</th><th scope="col">Off since</th><th scope="col">Reason</th><th scope="col" class="text-right">Overdue water bills</th><th scope="col">Reconnection</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
            <tbody>
                @forelse ($connections as $connection)
                    <tr wire:key="reconnect-{{ $connection->id }}" wire:click="selectConnection({{ $connection->id }})" class="cursor-pointer hover:bg-surface-subtle">
                        <td data-label="Customer"><span class="font-semibold text-zinc-900">{{ $connection->customer->name }}</span><span class="block text-xs text-zinc-500">{{ $connection->customer->customer_number }}</span></td>
                        <td data-label="Connection">{{ $connection->connection_number }}@if ($connection->zone)<span class="block text-xs text-zinc-500">{{ $connection->zone }}</span>@endif</td>
                        <td data-label="Off since" class="whitespace-nowrap">{{ $connection->latestDisconnection?->effective_date->format('j M Y') ?? '—' }}</td>
                        <td data-label="Reason" class="text-zinc-600">{{ Str::limit((string) $connection->latestDisconnection?->reason, 40) ?: '—' }}</td>
                        <td data-label="Overdue water bills" class="ba-stack-key whitespace-nowrap text-right">
                            @if (\App\Support\Decimal::compare((string) $connection->water_arrears, '0') > 0)
                                <span class="font-medium text-red-700"><x-ui.money :amount="(string) $connection->water_arrears" /></span>
                            @else
                                <span class="font-medium text-green-700">Paid up</span>
                            @endif
                            @if (\App\Support\Decimal::compare((string) $connection->balance, (string) $connection->water_arrears) > 0)
                                <span class="block text-xs font-normal text-zinc-500">Account balance <x-ui.money :amount="(string) $connection->balance" /> incl. fees</span>
                            @endif
                        </td>
                        <td data-label="Reconnection">
                            @if ($connection->open_request)<x-ui.status-badge :status="$connection->open_request->status" />@else<span class="text-zinc-500">Not started</span>@endif
                        </td>
                        <td class="ba-table-actions text-right"><flux:button size="sm" wire:click.stop="selectConnection({{ $connection->id }})">Open</flux:button></td>
                    </tr>
                @empty
                    <tr><td colspan="7"><x-ui.empty :title="trim($search) !== '' ? 'No disconnected connection matches' : ($show === 'all' ? 'No disconnected connections' : 'None in this list')">{{ $show !== 'all' && trim($search) === '' ? 'Choose All disconnected to see everyone.' : '' }}</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <flux:modal name="reconnection-detail" variant="flyout" class="w-full max-w-2xl" wire:model.self="showDetail" wire:close="clearSelection">
        {{-- Only the messages are announced (each notice is its own live region), not the whole panel. --}}
        <section class="space-y-5">
            @if ($doneMessage)
                <x-ui.notice>{{ $doneMessage }}</x-ui.notice>
            @endif
            @php($queuePosition = $selectedConnection ? $connections->search(fn ($c) => $c->id === $selectedConnection->id) : false)
            @if ($queuePosition !== false)
                <div class="flex items-center justify-between gap-2 rounded-lg bg-surface-subtle px-3 py-2 text-sm">
                    <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="step(-1)" :disabled="$queuePosition === 0">Previous</flux:button>
                    <span class="font-medium">{{ $queuePosition + 1 }} of {{ $connections->count() }}</span>
                    <flux:button size="sm" variant="ghost" icon:trailing="chevron-right" wire:click="step(1)" :disabled="$queuePosition >= $connections->count() - 1">Next</flux:button>
                </div>
            @endif
            @if ($successMessage)
                <x-ui.notice>{{ $successMessage }}</x-ui.notice>
            @endif
            @if ($selectedConnection)
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading level="2" size="lg">{{ $selectedConnection->customer->name }}</flux:heading>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-zinc-500">
                            {{ $selectedConnection->connection_number }} <x-ui.status-badge :status="$selectedConnection->status" />
                        </div>
                    </div>
                </div>

                <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                    @if ($lastDisconnection)
                        <dt class="text-zinc-500">Disconnected</dt><dd>{{ $lastDisconnection->effective_date->format('j M Y') }}</dd>
                        <dt class="text-zinc-500">Reason</dt><dd>{{ $lastDisconnection->reason }}@if ($lastDisconnection->notes)<span class="block text-zinc-500">{{ $lastDisconnection->notes }}</span>@endif</dd>
                    @endif
                    <dt class="text-zinc-500">Overdue water bills</dt><dd><x-ui.money :amount="$waterArrears" /></dd>
                    @if (\App\Support\Decimal::compare($accountBalance, '0') < 0)
                        <dt class="text-zinc-500">Account credit</dt><dd class="text-green-700"><x-ui.money :amount="ltrim($accountBalance, '-')" /> (pays charges first)</dd>
                    @endif
                    @if ($request)
                        <dt class="text-zinc-500">Request</dt><dd class="flex flex-wrap items-center gap-2">{{ $request->request_number }} <x-ui.status-badge :status="$request->status" /></dd>
                        <dt class="text-zinc-500">Fee required</dt><dd><x-ui.money :amount="$request->fee_amount" /></dd>
                        <dt class="text-zinc-500">Fee paid</dt><dd><x-ui.money :amount="$request->payment_allocations_sum_amount ?? '0.00'" /></dd>
                        @php($byCredit = \App\Support\Decimal::subtract(\App\Support\Decimal::subtract((string) $request->fee_amount, (string) ($request->payment_allocations_sum_amount ?? '0.00')), (string) $feeOutstanding))
                        @if (\App\Support\Decimal::compare($byCredit, '0') > 0)
                            <dt class="text-zinc-500">Covered by account credit</dt><dd class="text-green-700"><x-ui.money :amount="$byCredit" /></dd>
                        @endif
                        <dt class="text-zinc-500">Fee outstanding</dt><dd class="font-semibold"><x-ui.money :amount="$feeOutstanding" /></dd>
                    @endif
                </dl>

                @if ($approval = $request?->latestApproval)
                    <div class="rounded-lg border border-line bg-surface-subtle p-4 text-sm">
                        <div class="font-medium text-zinc-900">Approved by {{ $approval->approvedBy?->name ?? $approval->approved_by }} on {{ $approval->approved_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y, H:i') }}</div>
                        <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-6 gap-y-1">
                            <dt class="text-zinc-500">Water bills owed then</dt><dd><x-ui.money :amount="$approval->water_arrears" /></dd>
                            <dt class="text-zinc-500">Fee outstanding then</dt><dd><x-ui.money :amount="$approval->fee_outstanding" /></dd>
                            <dt class="text-zinc-500">Water arrears exception</dt><dd>{{ $approval->allow_water_arrears ? 'Yes' : 'No' }}</dd>
                            <dt class="text-zinc-500">Unpaid fee authorised</dt><dd>{{ $approval->allow_unpaid_fee ? 'Yes — not a payment' : 'No' }}</dd>
                            <dt class="text-zinc-500">Reason</dt><dd>{{ $approval->reason ?: 'Standard approval' }}</dd>
                        </dl>
                    </div>
                @endif

                @if ($toCollect !== null)
                    {{-- The customer's side of it: what to pay, taken from here (Record payment opens filled in). --}}
                    <div class="space-y-3 rounded-xl border border-accent-line bg-accent-soft p-4 text-sm">
                        @if (\App\Support\Decimal::compare($toCollect['total'], '0') > 0)
                            <p class="font-semibold text-ink">To reconnect, the customer pays <x-ui.money :amount="$toCollect['total']" /></p>
                            <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-1 text-zinc-700">
                                <dt>Overdue water bills</dt><dd class="text-right"><x-ui.money :amount="$toCollect['water']" /></dd>
                                <dt>Reconnection fee{{ $request ? ' still due' : '' }}</dt><dd class="text-right"><x-ui.money :amount="$toCollect['fee']" /></dd>
                                @if (\App\Support\Decimal::compare($toCollect['credit'], '0') > 0)
                                    <dt>Less account credit</dt><dd class="text-right text-green-700">−<x-ui.money :amount="$toCollect['credit']" /></dd>
                                @endif
                            </dl>
                            <flux:button variant="primary" icon="banknotes" :href="route('admin.payments.record', ['customer' => $selectedConnection->customer_id, 'amount' => $toCollect['total']])" wire:navigate>Take payment</flux:button>
                            <p class="text-zinc-600">{{ $automatic ? 'Once it is recorded, the system approves the reconnection and raises a job for the field team. Nothing else to do until the water is on.' : 'Once it is recorded, come back and approve the reconnection below.' }}</p>
                        @else
                            <p class="font-semibold text-ink">Everything needed is paid.</p>
                            <p class="text-zinc-600">{{ $automatic ? 'The system approves the reconnection within a few minutes and raises a job for the field team, or approve it now below.' : 'Approve the reconnection below.' }}</p>
                        @endif
                    </div>
                @endif

                <div class="space-y-4 border-t border-line pt-5">
                    @if (! $request)
                        <flux:text>{{ $automatic ? 'Charging the fee before the customer pays (for example, they will pay at the office later):' : 'Step 1.' }} The reconnection fee is <x-ui.money :amount="(string) config('billing.reconnection_fee')" />. Charging it does not turn the water back on.</flux:text>
                        <flux:modal.trigger name="confirm-reconnection-fee">
                            <flux:button>Charge reconnection fee</flux:button>
                        </flux:modal.trigger>
                        <x-ui.confirm name="confirm-reconnection-fee" title="Charge the reconnection fee?" action="requestFee" confirmLabel="Charge {{ 'KES '.\App\Support\Decimal::format((string) config('billing.reconnection_fee')) }}">
                            <p><strong>{{ $selectedConnection->customer->name }}</strong> · {{ $selectedConnection->connection_number }} is charged <strong><x-ui.money :amount="(string) config('billing.reconnection_fee')" /></strong> now. Any credit on the account pays it straight away.</p>
                            <p>Water stays off. If the customer changes their mind, Cancel request drops the fee.</p>
                        </x-ui.confirm>
                    @endif

                    <flux:textarea wire:model.live.blur="notes" label="Notes" rows="2" />

                    @if ($request?->status === 'PENDING')
                        <flux:text>Step 2. Approve once the fee is paid and water bills are settled, or record an exception below.</flux:text>
                        @if ($onPlan)
                            <x-ui.notice variant="info">This customer has an active payment plan, so the water-bills exception below is ticked and its reason filled in. Untick it if the plan should not cover reconnection.</x-ui.notice>
                        @endif
                        <flux:checkbox wire:model="allowWaterArrears" label="Allow reconnection with water bills still owed" />
                        <flux:checkbox wire:model="allowUnpaidFee" label="Authorise an unpaid fee (this is not a payment)" />
                        <flux:textarea wire:model="approvalReason" label="Reason for the exception" rows="2" />
                        <flux:button wire:click="reviewApproval" wire:loading.attr="disabled" variant="primary">Approve — service stays off</flux:button>
                        <x-ui.confirm name="confirm-approval" title="Approve reconnection?" action="approve" confirmLabel="Approve">
                            <p><strong>{{ $selectedConnection->customer->name }}</strong> · {{ $selectedConnection->connection_number }} will be approved for reconnection. Water stays off until you confirm it is flowing.</p>
                            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                                <dt class="text-zinc-500">Overdue water bills</dt>
                                <dd><x-ui.money :amount="$waterArrears" />@if ($allowWaterArrears && \App\Support\Decimal::compare($waterArrears, '0') > 0) <strong class="text-amber-700">— reconnecting anyway</strong>@endif</dd>
                                <dt class="text-zinc-500">Fee outstanding</dt>
                                <dd><x-ui.money :amount="$feeOutstanding" />@if ($allowUnpaidFee && \App\Support\Decimal::compare($feeOutstanding, '0') > 0) <strong class="text-amber-700">— authorised unpaid (not a payment)</strong>@endif</dd>
                            </dl>
                            @if ($allowWaterArrears || $allowUnpaidFee)
                                <p>Exception reason: {{ $approvalReason }}</p>
                            @endif
                        </x-ui.confirm>
                    @endif

                    @if ($request?->status === 'APPROVED')
                        <flux:text>Step 3. Confirm only once water is actually flowing again.</flux:text>
                        <div class="max-w-xs"><flux:input wire:model="effectiveDate" type="date" label="Date service was restored" /></div>
                        <flux:modal.trigger name="confirm-reconnection">
                            <flux:button variant="primary">Confirm reconnection</flux:button>
                        </flux:modal.trigger>
                        <x-ui.confirm name="confirm-reconnection" title="Turn service back on?" action="confirm" confirmLabel="Confirm reconnection">
                            <p><strong>{{ $selectedConnection->customer->name }}</strong> · {{ $selectedConnection->connection_number }} becomes active from the restoration date you entered.</p>
                            <p>This does not pay the fee or clear water bills.</p>
                        </x-ui.confirm>
                    @endif

                    @if (in_array($request?->status, ['PENDING', 'APPROVED'], true))
                        <div class="border-t border-line pt-4">
                            <flux:modal.trigger name="confirm-cancel-reconnection">
                                <flux:button variant="ghost" size="sm">Cancel request</flux:button>
                            </flux:modal.trigger>
                        </div>
                        <x-ui.confirm name="confirm-cancel-reconnection" title="Cancel this reconnection request?" action="cancelRequest" confirmLabel="Cancel request" danger>
                            <p><strong>{{ $selectedConnection->customer->name }}</strong> · {{ $selectedConnection->connection_number }} stays disconnected. The <x-ui.money :amount="(string) $request->fee_amount" /> fee is dropped, and anything paid towards it becomes credit on the account.</p>
                            <p>Reason (from Notes): {{ $notes ?: 'write it in Notes first' }}</p>
                        </x-ui.confirm>
                    @endif
                </div>

                @if ($errors->any())
                    <x-ui.notice variant="error">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</x-ui.notice>
                @endif
            @endif
        </section>
    </flux:modal>
</div>
