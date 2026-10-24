<?php

use App\Models\Connection;
use App\Support\Decimal;
use Livewire\Component;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

new class extends Component
{
    public string $search = '';
    public ?int $selectedConnectionId = null;
    #[Locked]
    public ?int $selectedInstallationId = null;
    public string $operationalContext = '';
    public string $notes = '';
    public string $currentReading = '';
    public string $billingPeriod = '';
    public string $readingDate = '';
    public ?string $successMessage = null;
    public string $readingPurpose = 'BILLING';
    public ?string $billNumber = null;
    #[Locked]
    public array $pendingConfirmation = [];

    public function mount(): void
    {
        $this->billingPeriod = now()->startOfMonth()->toDateString();
        $this->readingDate = now()->toDateString();

        $query = request()->query();
        $connectionId = $query['connection'] ?? null;
        if (is_string($connectionId) && ctype_digit($connectionId)
            && filter_var($connectionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            $connection = Connection::query()
                ->whereHas('meterInstallations', fn ($query) => $query->whereNull('removed_at'))
                ->find((int) $connectionId);
            $this->selectedConnectionId = $connection?->id;
            $this->selectedInstallationId = $connection?->meterInstallations()->whereNull('removed_at')->value('id');
        }

        $readingDate = $this->queryDate($query['readingDate'] ?? null);
        if ($readingDate !== null) {
            $this->readingDate = $readingDate;
            $this->billingPeriod = Carbon::parse($readingDate)->startOfMonth()->toDateString();
        }

        $billingPeriod = $this->queryDate($query['billingPeriod'] ?? null);
        if ($billingPeriod !== null) {
            $this->billingPeriod = Carbon::parse($billingPeriod)->startOfMonth()->toDateString();
        }

        $currentReading = $query['currentReading'] ?? null;
        if (is_string($currentReading)) {
            try {
                // Compare at the supplied precision so rounding cannot admit an out-of-range value.
                $scale = max(4, strlen(explode('.', $currentReading, 2)[1] ?? ''));
                if (Decimal::compare($currentReading, '0', $scale) >= 0
                    && Decimal::compare($currentReading, '99999999.9999', $scale) <= 0) {
                    $this->currentReading = $currentReading;
                }
            } catch (\InvalidArgumentException) {
                // Malformed query values are ignored rather than becoming form errors.
            }
        }
    }

    private function queryDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }

    public function selectConnection(int $connectionId): void
    {
        $this->cancelConfirmation();
        $this->successMessage = null;
        $this->billNumber = null;
        $this->selectedConnectionId = $connectionId;
        $this->selectedInstallationId = Connection::findOrFail($connectionId)->meterInstallations()->whereNull('removed_at')->value('id');
        $this->currentReading = '';
        $this->operationalContext = '';
        $this->notes = '';
    }

    public function clearSelection(): void
    {
        $this->cancelConfirmation();
        $this->successMessage = null;
        $this->billNumber = null;
        $this->selectedConnectionId = null;
        $this->selectedInstallationId = null;
        $this->currentReading = '';
        $this->operationalContext = '';
        $this->notes = '';
    }

    public function recordReading(ReadingService $readingService): void
    {
        $this->pendingConfirmation = [];
        $this->saveReading($readingService);
    }

    public function confirmReading(ReadingService $readingService): void
    {
        if ($this->pendingConfirmation === []) {
            return;
        }
        if ($this->pendingConfirmation['form'] !== $this->readingForm()) {
            $this->cancelConfirmation();
            $this->addError('currentReading', 'The form has changed. Submit it again to review the confirmation.');
            return;
        }
        $this->saveReading($readingService, $this->pendingConfirmation['readingId']);
    }

    public function cancelConfirmation(): void
    {
        $this->pendingConfirmation = [];
        $this->resetValidation();
    }

    private function readingForm(): array
    {
        return [$this->selectedConnectionId, $this->selectedInstallationId, $this->readingPurpose, $this->billingPeriod, $this->readingDate, $this->currentReading, $this->operationalContext, $this->notes];
    }

    private function saveReading(ReadingService $readingService, ?int $confirmedReadingId = null): void
    {
        $this->successMessage = null;
        $this->billNumber = null;
        $this->resetValidation();
        $this->validate([
            'selectedConnectionId' => ['required', 'integer'],
            'readingPurpose' => ['required', 'in:BILLING,MONITORING'],
            'currentReading' => ['required', 'numeric', 'min:0', 'max:99999999.9999'],
            'billingPeriod' => [$this->readingPurpose === 'BILLING' ? 'required' : 'nullable', 'date'],
            'readingDate' => ['required', 'date'],
            'operationalContext' => ['nullable', 'in:FINAL,VERIFICATION,INVESTIGATION'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $connection = Connection::query()->with('meterInstallations')->findOrFail($this->selectedConnectionId);
        $installation = $connection->meterInstallations->firstWhere('id', $this->selectedInstallationId);
        if (! $installation) {
            $this->pendingConfirmation = [];
            $this->addError('currentReading', 'This connection does not have an active meter.');
            return;
        }

        try {
            $bill = $readingService->record(
                $installation,
                Carbon::parse($this->readingPurpose === 'BILLING' ? $this->billingPeriod : $this->readingDate)->startOfMonth(),
                Carbon::parse($this->readingDate),
                $this->currentReading,
                Auth::user(),
                notes: $this->notes === '' ? null : $this->notes,
                readingPurpose: $this->readingPurpose,
                confirmedSameDayReadingId: $confirmedReadingId,
                operationalContext: $this->operationalContext === '' ? null : $this->operationalContext,
                expectedConnectionId: $this->selectedConnectionId,
            );
            if ($bill) {
                $creditApplied = (string) $bill->paymentAllocations()->sum('amount');
                $outstanding = app(\App\Services\PaymentService::class)->outstanding($bill);
                $this->successMessage = 'Reading recorded and bill generated. '.$bill->billing_period->format('F Y')
                    .' · Bill '.$bill->bill_number.' · Charges: KES '.number_format((float) $bill->total_charges, 2)
                    .' · Credit applied: KES '.number_format((float) $creditApplied, 2)
                    .' · Outstanding: KES '.number_format((float) $outstanding, 2)
                    .' · Status: '.str_replace('_', ' ', $bill->status);
            } else {
                $this->successMessage = 'Monitoring reading saved. No bill was generated or changed.';
            }
            if ($this->successMessage) {
                $this->dispatch('toast', message: $this->successMessage, type: 'success');
            }
            $this->billNumber = $bill?->bill_number;
            $this->pendingConfirmation = [];
            $this->currentReading = '';
        } catch (ValidationException $e) {
            $this->pendingConfirmation = [];
            if (isset($e->errors()['sameDayConfirmation'])) {
                $existing = $installation->readings()->whereDate('reading_date', Carbon::parse($this->readingDate)->toDateString())->orderByDesc('id')->first();
                if ($existing) {
                    $this->pendingConfirmation = [
                        'form' => $this->readingForm(),
                        'readingId' => $existing->id,
                        'value' => $existing->reading_value,
                        'purpose' => $existing->reading_purpose,
                        'date' => $existing->reading_date->format('d M Y'),
                    ];
                    return;
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->pendingConfirmation = [];
            $this->addError('currentReading', 'Unable to save the reading. Please try again. If the problem continues, contact support.');
        }
    }

    public function with(): array
    {
        $connections = collect();

        if (! $this->selectedConnectionId && strlen(trim($this->search)) >= 2) {
            $search = trim($this->search);

            $connections = Connection::query()
                ->with([
                    'customer',
                    'meterInstallations.meter',
                ])
                ->when(Auth::user()->role !== 'ADMIN', fn ($query) => $query->where('status', 'ACTIVE'))
                ->where(function ($query) use ($search) {
                    $query
                        ->where('connection_number', 'ilike', "%{$search}%")
                        ->orWhereHas('customer', function ($query) use ($search) {
                            $query
                                ->where('name', 'ilike', "%{$search}%")
                                ->orWhere('customer_number', 'ilike', "%{$search}%");
                        })
                        ->orWhereHas('meterInstallations.meter', function ($query) use ($search) {
                            $query->where('meter_number', 'ilike', "%{$search}%");
                        });
                })
                ->limit(10)
                ->get();
        }

        $selectedConnection = null;
        $activeInstallation = null;
        $previousReading = null;

        if ($this->selectedConnectionId) {
            $selectedConnection = Connection::query()
                ->with([
                    'customer',
                    'meterInstallations.meter',

                ])
                ->find($this->selectedConnectionId);

            if ($selectedConnection) {
                $activeInstallation = $selectedConnection
                    ->meterInstallations
                    ->firstWhere('id', $this->selectedInstallationId);

                if ($activeInstallation) {
                    $previousReading = $activeInstallation
                        ->readings()
                        ->where('reading_purpose', 'BILLING')
                        ->orderByDesc('billing_period')
                        ->first()
                        ?->reading_value
                        ?? $activeInstallation->initial_reading;
                }
            }
        }

        return [
            'connections' => $connections,
            'selectedConnection' => $selectedConnection,
            'activeInstallation' => $activeInstallation,
            'previousReading' => $previousReading,
            'recentReadings' => $activeInstallation
                ? $activeInstallation->readings()->with('bill')->orderByDesc('reading_date')->orderByDesc('id')->limit(20)->get()
                : collect(),
        ];
    }
};
?>

<div class="space-y-6">

    <div>
        <flux:heading size="xl">
            Record Meter Reading
        </flux:heading>

        <flux:text class="mt-2">
            Search for a customer, connection or meter.
        </flux:text>
    </div>

    @error('customer')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @else
        @if ($selectedConnection?->customer?->migration_hold)
            <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                This customer is on migration hold. Customer-specific service and financial operations are unavailable. Migration holds cannot be released here.
            </div>
        @endif
    @enderror

    @if (! $activeInstallation)
        @error('currentReading')
            <div role="alert" class="rounded-lg border p-3 text-sm text-red-600">
                {{ $message }}
            </div>
        @enderror
    @endif

    @if (! $selectedConnection)

        <flux:input
            wire:model.live.debounce.300ms="search"
            label="Search"
            placeholder="Customer name, customer number, connection or meter..."
        />

        @if (strlen(trim($search)) >= 2)

            <div class="space-y-2">

                @forelse ($connections as $connection)

                    <button
                        type="button"
                        wire:click="selectConnection({{ $connection->id }})"
                        class="w-full rounded-lg border p-4 text-left hover:bg-zinc-50 dark:hover:bg-zinc-800"
                    >
                        <div class="font-semibold">
                            {{ $connection->customer->name }}
                        </div>

                        <div class="text-sm text-zinc-600 dark:text-zinc-400">
                            Customer:
                            {{ $connection->customer->customer_number }}

                            · Connection:
                            {{ $connection->connection_number }}

                            @php
                                $installation = $connection
                                    ->meterInstallations
                                    ->firstWhere('removed_at', null);
                            @endphp

                            @if ($installation)
                                · Meter:
                                {{ $installation->meter->meter_number }}
                            @endif
                        </div>
                    </button>

                @empty

                    <div class="ba-empty">
                        <strong>No matching connections</strong>
                        <span>Try a different name, customer number, connection or meter.</span>
                    </div>

                @endforelse

            </div>

        @endif

    @else

        <div class="rounded-xl border p-6 space-y-4">

            <div class="flex items-start justify-between">
                <div>
                    <flux:heading size="lg">
                        {{ $selectedConnection->customer->name }}
                    </flux:heading>

                    <flux:text>
                        {{ $selectedConnection->customer->customer_number }}
                    </flux:text>
                </div>

                <flux:button
                    wire:click="clearSelection"
                    variant="ghost"
                    size="sm"
                >
                    Change
                </flux:button>
            </div>

            <div class="grid gap-4 md:grid-cols-2">

                <div>
                    <div class="text-sm text-zinc-500">
                        Connection
                    </div>

                    <div class="font-medium">
                        {{ $selectedConnection->connection_number }}
                    </div>
                </div>

                <div>
                    <div class="text-sm text-zinc-500">
                        Zone
                    </div>

                    <div class="font-medium">
                        {{ $selectedConnection->zone ?? '—' }}
                    </div>
                </div>

                <div>
                    <div class="text-sm text-zinc-500">
                        Meter
                    </div>

                    <div class="font-medium">
                        {{ $activeInstallation?->meter?->meter_number ?? 'No active meter' }}
                    </div>
                </div>

                <div>
                    <div class="text-sm text-zinc-500">
                        Previous Billing Reading
                    </div>

                    <div class="font-medium">
                        {{ $previousReading ?? '—' }}
                    </div>
                </div>

            </div>

            @if (! $activeInstallation)

<div class="rounded-lg border p-4">
    This connection does not have an active meter installation.
</div>

@else

<form wire:submit="recordReading" class="space-y-5 pt-4">

    @if ($successMessage)
        <div class="rounded-lg border p-4">
            {{ $successMessage }}
            @if ($billNumber && Auth::user()->role === 'ADMIN')
                <a class="underline ml-2" href="{{ route('admin.billing.accounts.show', $selectedConnection->customer_id) }}" wire:navigate>View bill in customer account</a>
            @endif
        </div>
    @endif

    <flux:select wire:model.live="readingPurpose" label="Reading Purpose">
        <flux:select.option value="BILLING">Monthly billing</flux:select.option>
        <flux:select.option value="MONITORING">Monitoring only</flux:select.option>
    </flux:select>
    <flux:text>
        {{ $readingPurpose === 'BILLING' ? 'Records the reading and generates the bill for the selected billing month.' : 'Records the reading for tracking. No bill will be generated or changed.' }}
    </flux:text>

    @if (Auth::user()->role === 'ADMIN')
        <flux:select wire:model="operationalContext" label="Operational context (Monitoring only)">
            <flux:select.option value="">Ordinary reading</flux:select.option>
            <flux:select.option value="FINAL">Final</flux:select.option>
            <flux:select.option value="VERIFICATION">Verification</flux:select.option>
            <flux:select.option value="INVESTIGATION">Investigation</flux:select.option>
        </flux:select>
    @endif
    <flux:textarea wire:model="notes" label="Reason / notes (required for operational readings)" />

    <div class="grid gap-4 md:grid-cols-2">
        @if ($readingPurpose === 'BILLING')
            <flux:input
                wire:model="billingPeriod"
                type="date"
                label="Billing Period"
            />
        @endif

        <flux:input
            wire:model="readingDate"
            type="date"
            label="Reading Date"
        />

    </div>

    <flux:input
        wire:model="currentReading"
        type="number"
        step="0.0001"
        min="0"
        label="Current Meter Reading"
        placeholder="Enter meter reading"
    />

    @if ($pendingConfirmation)
        <div role="alert" class="rounded-lg border border-amber-400 p-4 space-y-3">
            <p>This meter already has a reading for {{ $pendingConfirmation['date'] }}.</p>
            <p>Latest reading: {{ $pendingConfirmation['value'] }} · {{ $pendingConfirmation['purpose'] === 'BILLING' ? 'Monthly billing' : 'Monitoring only' }}.</p>
            <p>Do you want to record another reading? {{ $readingPurpose === 'BILLING' ? 'This will generate the monthly bill.' : 'No bill will be generated or changed.' }}</p>
            <flux:button type="button" wire:click="confirmReading" wire:loading.attr="disabled" variant="primary">Confirm and save</flux:button>
            <flux:button type="button" wire:click="cancelConfirmation" wire:loading.attr="disabled">Cancel</flux:button>
        </div>
    @endif

    @if (! $pendingConfirmation)
    <flux:button
        type="submit"
        variant="primary"
        wire:loading.attr="disabled"
    >
        <span wire:loading.remove wire:target="recordReading">
            {{ $readingPurpose === 'BILLING' ? 'Record Reading & Generate Bill' : 'Save Monitoring Reading' }}
        </span>

        <span wire:loading wire:target="recordReading">
            Recording...
        </span>
    </flux:button>
    @endif

</form>

<div class="mt-6 space-y-3">
    <flux:heading>Recent readings</flux:heading>
    <div class="overflow-x-auto">
        <table class="w-full text-sm text-left">
            <thead><tr><th class="p-2">Reading date</th><th class="p-2">Value</th><th class="p-2">Purpose</th><th class="p-2">Bill</th></tr></thead>
            <tbody>
            @forelse ($recentReadings as $reading)
                <tr wire:key="reading-{{ $reading->id }}" class="border-t">
                    <td class="p-2">{{ $reading->reading_date->format('d M Y') }} · #{{ $reading->id }}</td>
                    <td class="p-2">{{ $reading->reading_value }}</td>
                    <td class="p-2">{{ $reading->reading_purpose === 'BILLING' ? 'Monthly billing · '.$reading->billing_period->format('M Y') : 'Monitoring only' }}</td>
                    <td class="p-2">
                        @if ($reading->bill)
                            @if (Auth::user()->role === 'ADMIN')
                                <a class="underline" href="{{ route('admin.billing.accounts.show', $selectedConnection->customer_id) }}" wire:navigate>{{ $reading->bill->bill_number }}</a>
                            @else
                                {{ $reading->bill->bill_number }}
                            @endif
                            · {{ $reading->bill->status }}
                        @else
                            {{ $reading->reading_purpose === 'MONITORING' ? 'Not billed' : 'No bill linked' }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="p-2">No readings recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@endif

        </div>

    @endif

</div>