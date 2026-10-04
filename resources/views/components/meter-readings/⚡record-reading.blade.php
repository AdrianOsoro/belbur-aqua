<?php

use App\Models\Connection;
use Livewire\Component;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

new class extends Component
{
    public string $search = '';
    public ?int $selectedConnectionId = null;
    public string $currentReading = '';
    public string $billingPeriod = '';
    public string $readingDate = '';
    public ?string $successMessage = null;

    public function mount(): void
    {
        $this->billingPeriod = now()->startOfMonth()->toDateString();
        $this->readingDate = now()->toDateString();
    }

    public function selectConnection(int $connectionId): void
    {
        $this->selectedConnectionId = $connectionId;
    }

    public function clearSelection(): void
    {
        $this->selectedConnectionId = null;
    }

    public function recordReading(ReadingService $readingService): void
    {
        $this->validate([
            'selectedConnectionId' => ['required', 'integer'],
            'currentReading' => ['required', 'numeric', 'min:0'],
            'billingPeriod' => ['required', 'date'],
            'readingDate' => ['required', 'date'],
        ]);

        $connection = Connection::query()
            ->with('meterInstallations')
            ->findOrFail($this->selectedConnectionId);

        $installation = $connection
            ->meterInstallations
            ->firstWhere('removed_at', null);

        if (! $installation) {
            $this->addError(
                'currentReading',
                'This connection does not have an active meter.'
            );

            return;
        }

        try {
            $bill = $readingService->record(
                $installation,
                Carbon::parse($this->billingPeriod)->startOfMonth(),
                Carbon::parse($this->readingDate),
                $this->currentReading,
                Auth::user(),
            );

            $this->successMessage =
                'Reading recorded successfully. Bill '.$bill->bill_number.
                ' generated for KES '.number_format((float) $bill->total_charges, 2);

            $this->currentReading = '';

        } catch (\Throwable $e) {
            $this->addError('currentReading', $e->getMessage());
        }
    }

    public function with(): array
    {
        $connections = collect();

        if (strlen(trim($this->search)) >= 2) {
            $search = trim($this->search);

            $connections = Connection::query()
                ->with([
                    'customer',
                    'meterInstallations.meter',
                ])
                ->where('status', 'ACTIVE')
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
                    'meterInstallations.readings',
                ])
                ->find($this->selectedConnectionId);

            if ($selectedConnection) {
                $activeInstallation = $selectedConnection
                    ->meterInstallations
                    ->firstWhere('removed_at', null);

                if ($activeInstallation) {
                    $previousReading = $activeInstallation
                        ->readings
                        ->sortByDesc('billing_period')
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

                    <div class="rounded-lg border p-4">
                        No matching active connections found.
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
                        Previous Reading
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
        </div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">

        <flux:input
            wire:model="billingPeriod"
            type="date"
            label="Billing Period"
        />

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

    @error('currentReading')
        <div class="text-sm text-red-600">
            {{ $message }}
        </div>
    @enderror

    <flux:button
        type="submit"
        variant="primary"
        wire:loading.attr="disabled"
    >
        <span wire:loading.remove wire:target="recordReading">
            Record Reading
        </span>

        <span wire:loading wire:target="recordReading">
            Recording...
        </span>
    </flux:button>

</form>

@endif

        </div>

    @endif

</div>