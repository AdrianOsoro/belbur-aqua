<?php

use App\Models\Connection;
use App\Models\ReconnectionRequest;
use App\Services\AccountService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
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
        $this->effectiveDate = now()->toDateString();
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
        $this->effectiveDate = now()->toDateString();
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
        });
    }

    private function selectedRequest(): ReconnectionRequest
    {
        return ReconnectionRequest::query()->where('connection_id', $this->selectedConnectionId)->findOrFail($this->selectedRequestId);
    }

    private function perform(callable $action): void
    {
        abort_unless(Auth::user()?->active && Auth::user()?->role === 'ADMIN', 403);
        $this->successMessage = null;
        $this->resetValidation();
        $this->validate(['selectedConnectionId' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:2000']]);
        try {
            $action();
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('workflow', 'Unable to complete reconnection action. Please refresh and try again.');
        }
    }

    public function with(): array
    {
        $query = Connection::query()->with(['customer', 'latestDisconnection'])->where('status', 'DISCONNECTED');
        if (strlen(trim($this->search)) >= 2) {
            $search = trim($this->search);
            $query->where(function ($query) use ($search) {
                $query->where('connection_number', 'ilike', "%{$search}%")->orWhere('zone', 'ilike', "%{$search}%")
                    ->orWhereHas('customer', function ($query) use ($search) {
                        $query->where('name', 'ilike', "%{$search}%")->orWhere('customer_number', 'ilike', "%{$search}%")->orWhere('phone', 'ilike', "%{$search}%");
                    });
            });
        }
        $connections = $query->orderBy('connection_number')->limit(50)->get();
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
    <flux:heading size="xl">Reconnections</flux:heading>
    <flux:text>Assess the fee, approve eligibility, then confirm actual restoration of service.</flux:text>
    @if ($successMessage)
        <div class="rounded-lg border p-4">{{ $successMessage }}</div>
    @endif
    @if ($selectedConnection?->customer?->migration_hold && ! $errors->has('customer'))
        <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
            This customer is on migration hold. Customer-specific service and financial operations are unavailable. Releasing the hold is not available in this phase.
        </div>
    @endif
    <flux:input wire:model.live.debounce.300ms="search" label="Search disconnected connections" />
    <div class="grid gap-6 lg:grid-cols-2">
        <div class="space-y-3">
            @forelse ($connections as $connection)
                <div class="rounded-lg border p-4">
                    <strong>{{ $connection->customer->name }}</strong>
                    <p>{{ $connection->customer->customer_number }} · {{ $connection->connection_number }}</p>
                    <p>{{ $connection->latestDisconnection?->effective_date->format('d M Y') ?? '—' }}</p>
                    <p>{{ $connection->latestDisconnection?->reason ?: '—' }}</p>
                    <flux:button size="sm" wire:click="selectConnection({{ $connection->id }})">Review</flux:button>
                </div>
            @empty
                <p>No disconnected connections.</p>
            @endforelse
        </div>
        <div class="space-y-4 rounded-lg border p-5">
            @if ($selectedConnection)
                <flux:heading size="lg">{{ $selectedConnection->customer->name }}</flux:heading>
                <p>{{ $selectedConnection->connection_number }} · {{ $selectedConnection->status }}</p>
                <flux:button variant="ghost" wire:click="clearSelection">Close</flux:button>
                @if ($lastDisconnection)
                    <p>Disconnected: {{ $lastDisconnection->effective_date->format('d M Y') }}</p>
                    <p>Reason: {{ $lastDisconnection->reason }}</p>
                    <p>{{ $lastDisconnection->notes }}</p>
                @endif
                <p>WATER arrears: KES {{ $waterArrears }}</p>
                @if ($request)
                    <p>{{ $request->request_number }} · {{ $request->status }}</p>
                    <p>Fee required: KES {{ $request->fee_amount }}</p>
                    <p>Fee paid: KES {{ $request->payment_allocations_sum_amount ?? '0.00' }}</p>
                    <p>Fee outstanding: KES {{ $feeOutstanding }}</p>
                    @if ($approval = $request->latestApproval)
                        <div class="rounded-lg border p-3 text-sm">
                            <p>Approved by {{ $approval->approvedBy?->name ?? $approval->approved_by }} at {{ $approval->approved_at }}.</p>
                            <p>Recorded WATER arrears: KES {{ $approval->water_arrears }}; fee outstanding: KES {{ $approval->fee_outstanding }}.</p>
                            <p>Water arrears exception: {{ $approval->allow_water_arrears ? 'Yes' : 'No' }}.</p>
                            <p>Unpaid fee authorised: {{ $approval->allow_unpaid_fee ? 'Yes — not a payment' : 'No' }}.</p>
                            <p>Reason: {{ $approval->reason ?: 'Standard approval' }}</p>
                        </div>
                    @endif
                @else
                    <p>Configured fee: KES {{ config('billing.reconnection_fee') }}. Assessment does not activate service.</p>
                    <flux:button wire:click="requestFee" wire:loading.attr="disabled">Assess / request fee</flux:button>
                @endif
                <flux:textarea wire:model="notes" label="Notes" />
                @if ($request?->status === 'PENDING')
                    <flux:checkbox wire:model="allowWaterArrears" label="Allow WATER arrears exception" />
                    <flux:checkbox wire:model="allowUnpaidFee" label="Authorise unpaid fee (not payment)" />
                    <flux:textarea wire:model="approvalReason" label="Approval / exception reason" />
                    <flux:button wire:click="approve" wire:loading.attr="disabled">Approve — keep disconnected</flux:button>
                @endif
                @if ($request?->status === 'APPROVED')
                    <flux:input wire:model="effectiveDate" type="date" label="Actual reconnection date" />
                    <flux:button wire:click="confirm" wire:loading.attr="disabled" variant="primary">Confirm actual reconnection</flux:button>
                @endif
                <p class="text-sm">Approval does not activate service, waive water debt or pay the fee. Only confirmed actual reconnection activates service.</p>
                @foreach ($errors->all() as $message)
                    <p role="alert" class="text-sm text-red-600">{{ $message }}</p>
                @endforeach
            @else
                <flux:heading>Select a connection</flux:heading>
            @endif
        </div>
    </div>
</div>
