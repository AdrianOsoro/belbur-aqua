<?php

use Illuminate\Support\Facades\Gate;
use App\Queries\ConnectionSearch;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\Connection;
use App\Models\ReconnectionRequest;
use App\Services\AccountService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public string $search = '';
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
    }

    public function selectConnection(int $connectionId): void
    {
        $connection = Connection::query()->where('status', 'DISCONNECTED')->findOrFail($connectionId);
        $this->clearSelection();
        $this->selectedConnectionId = $connection->id;
        $this->selectedDisconnectionId = $connection->statusEvents()
            ->where('event_type', 'DISCONNECTION')->orderByDesc('id')->value('id');
        $this->requestOperationKey = (string) Str::uuid();
        $this->selectedRequestId = ReconnectionRequest::query()->where('connection_id', $connection->id)
            ->whereIn('status', ['PENDING', 'APPROVED'])->latest('id')->value('id');
    }

    public function clearSelection(): void
    {
        $this->reset('selectedConnectionId', 'selectedRequestId', 'selectedDisconnectionId', 'requestOperationKey', 'notes', 'allowWaterArrears', 'allowUnpaidFee', 'approvalReason', 'successMessage');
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
            $this->successMessage = "Fee request recorded. Current service status: {$connection->status}.";
        });
    }

    public function approve(ReconnectionService $service): void
    {
        $this->validate(['approvalReason' => [
            $this->allowWaterArrears || $this->allowUnpaidFee ? 'required' : 'nullable', 'string', 'max:2000',
        ]]);
        if (($this->allowWaterArrears || $this->allowUnpaidFee) && trim($this->approvalReason) === '') {
            $this->addError('approvalReason', 'An exception reason is required.');

            return;
        }
        $this->perform(function () use ($service) {
            $service->approve($this->selectedRequest(), Auth::user(), $this->allowWaterArrears, $this->allowUnpaidFee, $this->approvalReason ?: null);
            $this->successMessage = 'Approval recorded. Service remains disconnected until actual reconnection is confirmed.';
        });
    }

    public function confirm(ReconnectionService $service): void
    {
        $this->validate(['effectiveDate' => ['required', 'date']]);
        $this->perform(function () use ($service) {
            $event = $service->confirm($this->selectedRequest(), Carbon::parse($this->effectiveDate), Auth::user(), $this->notes ?: null);
            $connection = Connection::findOrFail($this->selectedConnectionId);
            $latestEventId = $connection->statusEvents()->orderByDesc('id')->value('id');
            $this->successMessage = $connection->status === 'ACTIVE' && $latestEventId === $event->id
                ? 'Actual reconnection confirmed. Service is now active.'
                : "Reconnection recorded, but service state has since changed. Current status: {$connection->status}. Refresh before continuing.";
            Flux::modal('confirm-reconnection')->close();
        });
    }

    private function selectedRequest(): ReconnectionRequest
    {
        return ReconnectionRequest::query()->where('connection_id', $this->selectedConnectionId)->findOrFail($this->selectedRequestId);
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

    public function with(ConnectionSearch $search): array
    {
        $connections = $search->find($this->search, status: 'DISCONNECTED', with: ['customer', 'latestDisconnection']);
        $selectedConnection = $this->selectedConnectionId
            ? ($connections->find($this->selectedConnectionId) ?? Connection::with(['customer', 'latestDisconnection'])->find($this->selectedConnectionId))
            : null;
        $request = $this->selectedRequestId
            ? ReconnectionRequest::with('latestApproval.approvedBy')->withSum('paymentAllocations', 'amount')
                ->where('connection_id', $this->selectedConnectionId)->find($this->selectedRequestId)
            : null;

        return [
            'connections' => $connections,
            'selectedConnection' => $selectedConnection,
            'lastDisconnection' => $selectedConnection?->latestDisconnection,
            'request' => $request,
            'waterArrears' => $selectedConnection ? app(AccountService::class)->waterArrears($selectedConnection->customer) : '0.00',
            'feeOutstanding' => $request ? app(ReconnectionService::class)->feeOutstanding($request) : null,
        ];
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Reconnections" description="Three steps: assess the fee, approve eligibility, then confirm the day service was actually restored. Only the last step turns water back on." />

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif

    <div class="max-w-md">
        <flux:input wire:model.live.debounce.300ms="search" label="Search disconnected connections" icon="magnifying-glass" placeholder="Name, customer number, phone, connection or zone" />
    </div>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <div class="self-start overflow-hidden rounded-xl border border-zinc-200 bg-white">
            <p class="border-b border-zinc-100 px-4 py-2 text-xs font-medium text-zinc-500">
                {{ $connections->count() }} disconnected {{ Str::plural('connection', $connections->count()) }}{{ trim($search) !== '' ? ' match' : '' }}@if ($connections->count() >= 50) · showing the first 50, search to narrow @endif
            </p>
            <ul class="max-h-[70vh] divide-y divide-zinc-100 overflow-y-auto" aria-label="Disconnected connections">
                @forelse ($connections as $connection)
                    @php
                        $open = $selectedConnection?->id === $connection->id;
                    @endphp
                    <li wire:key="reconnect-{{ $connection->id }}">
                        <button type="button" wire:click="selectConnection({{ $connection->id }})" aria-current="{{ $open ? 'true' : 'false' }}"
                            @class(['flex w-full items-start justify-between gap-3 px-4 py-3 text-left transition', 'bg-teal-50' => $open, 'hover:bg-zinc-50' => ! $open])>
                            <span class="min-w-0">
                                <span class="block font-semibold text-zinc-900">{{ $connection->customer->name }}</span>
                                <span class="block text-xs text-zinc-500">{{ $connection->customer->customer_number }} · {{ $connection->connection_number }}@if ($connection->zone) · {{ $connection->zone }}@endif</span>
                            </span>
                            <span class="shrink-0 text-right text-xs text-zinc-500">
                                @if ($connection->latestDisconnection)
                                    Off since {{ $connection->latestDisconnection->effective_date->format('d M Y') }}
                                    @if ($connection->latestDisconnection->reason)<span class="block">{{ Str::limit($connection->latestDisconnection->reason, 28) }}</span>@endif
                                @else
                                    Off since —
                                @endif
                            </span>
                        </button>
                    </li>
                @empty
                    <li class="p-6 text-center text-sm text-zinc-500">{{ trim($search) !== '' ? 'No disconnected connection matches.' : 'No disconnected connections.' }}</li>
                @endforelse
            </ul>
        </div>

        <section class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5 lg:sticky lg:top-4 lg:self-start" aria-live="polite">
            @if ($selectedConnection)
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading size="lg">{{ $selectedConnection->customer->name }}</flux:heading>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-zinc-500">
                            {{ $selectedConnection->connection_number }} <x-ui.status-badge :status="$selectedConnection->status" />
                        </div>
                    </div>
                    <flux:button variant="ghost" size="sm" wire:click="clearSelection">Close</flux:button>
                </div>

                <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                    @if ($lastDisconnection)
                        <dt class="text-zinc-500">Disconnected</dt><dd>{{ $lastDisconnection->effective_date->format('d M Y') }}</dd>
                        <dt class="text-zinc-500">Reason</dt><dd>{{ $lastDisconnection->reason }}@if ($lastDisconnection->notes)<span class="block text-zinc-500">{{ $lastDisconnection->notes }}</span>@endif</dd>
                    @endif
                    <dt class="text-zinc-500">Water bills owed</dt><dd><x-ui.money :amount="$waterArrears" /></dd>
                    @if ($request)
                        <dt class="text-zinc-500">Request</dt><dd class="flex flex-wrap items-center gap-2">{{ $request->request_number }} <x-ui.status-badge :status="$request->status" /></dd>
                        <dt class="text-zinc-500">Fee required</dt><dd><x-ui.money :amount="$request->fee_amount" /></dd>
                        <dt class="text-zinc-500">Fee paid</dt><dd><x-ui.money :amount="$request->payment_allocations_sum_amount ?? '0.00'" /></dd>
                        <dt class="text-zinc-500">Fee outstanding</dt><dd class="font-semibold"><x-ui.money :amount="$feeOutstanding" /></dd>
                    @endif
                </dl>

                @if ($approval = $request?->latestApproval)
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4 text-sm">
                        <div class="font-medium text-zinc-900">Approved by {{ $approval->approvedBy?->name ?? $approval->approved_by }} on {{ $approval->approved_at?->format('d M Y, H:i') }}</div>
                        <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-6 gap-y-1">
                            <dt class="text-zinc-500">Water bills owed then</dt><dd><x-ui.money :amount="$approval->water_arrears" /></dd>
                            <dt class="text-zinc-500">Fee outstanding then</dt><dd><x-ui.money :amount="$approval->fee_outstanding" /></dd>
                            <dt class="text-zinc-500">Water arrears exception</dt><dd>{{ $approval->allow_water_arrears ? 'Yes' : 'No' }}</dd>
                            <dt class="text-zinc-500">Unpaid fee authorised</dt><dd>{{ $approval->allow_unpaid_fee ? 'Yes — not a payment' : 'No' }}</dd>
                            <dt class="text-zinc-500">Reason</dt><dd>{{ $approval->reason ?: 'Standard approval' }}</dd>
                        </dl>
                    </div>
                @endif

                <div class="space-y-4 border-t border-zinc-100 pt-5">
                    @if (! $request)
                        <flux:text>Step 1. The reconnection fee is <x-ui.money :amount="(string) config('billing.reconnection_fee')" />. Assessing it does not turn service back on.</flux:text>
                        <flux:button wire:click="requestFee" wire:loading.attr="disabled">Assess reconnection fee</flux:button>
                    @endif

                    <flux:textarea wire:model="notes" label="Notes" rows="2" />

                    @if ($request?->status === 'PENDING')
                        <flux:text>Step 2. Approve once the fee is paid and water bills are settled, or record an exception below.</flux:text>
                        <flux:checkbox wire:model="allowWaterArrears" label="Allow reconnection with water bills still owed" />
                        <flux:checkbox wire:model="allowUnpaidFee" label="Authorise an unpaid fee (this is not a payment)" />
                        <flux:textarea wire:model="approvalReason" label="Reason for the exception" rows="2" />
                        <flux:button wire:click="approve" wire:loading.attr="disabled" variant="primary">Approve — service stays off</flux:button>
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
                </div>

                @if ($errors->any())
                    <x-ui.notice variant="error">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</x-ui.notice>
                @endif
            @else
                <div class="py-10 text-center text-sm text-zinc-500">Choose a disconnected connection to review.</div>
            @endif
        </section>
    </div>
</div>
