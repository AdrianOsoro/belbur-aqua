<?php


use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Services\CustomerConnectionLifecycleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $customerId;

    #[Locked]
    public ?int $selectedInstallationId = null;

    #[Locked]
    public ?int $selectedConnectionId = null;

    #[Locked]
    public ?string $replacementToken = null;

    public bool $showConnectionForm = false;
    
    public string $zone = '';
    public string $address = '';
    public string $connectedAt = '';

    public string $meterNumber = '';
    public string $initialReading = '0.0000';

    public ?string $successMessage = null;

    public function createConnection(): void
    {
        $this->resetConnectionForm();

        $this->connectedAt = now()->toDateString();
        $this->showConnectionForm = true;
        $this->successMessage = null;
    }

    public function cancelConnectionForm(): void
    {
        $this->resetConnectionForm();
    }

    private function resetConnectionForm(): void
    {
        $this->showConnectionForm = false;

        $this->zone = '';
        $this->address = '';
        $this->connectedAt = '';

        $this->meterNumber = '';
        $this->initialReading = '0.0000';

        $this->resetValidation();
    }

    public function saveConnection(): void
    {
        $validated = $this->validate([

           'zone' => [
                'nullable',
                'string',
                'max:100',
            ],

            'address' => [
                'nullable',
                'string',
            ],

            'connectedAt' => [
                'required',
                'date',
            ],

            'meterNumber' => [
                'required',
                'string',
                'max:50',
                Rule::unique(
                    'meters',
                    'meter_number'
                ),
            ],

            'initialReading' => [
                'required',
                'numeric',
                'min:0',
            ],
        ]);

        app(CustomerConnectionLifecycleService::class)->createConnectionWithMeter(
            $this->customerId,
            $validated,
            Auth::id(),
        );

        $this->successMessage =
            'Connection and meter installed successfully.';

        $this->resetConnectionForm();
    }

    #[On('meter-replaced')]
    public function refreshConnections(?int $customerId, int $installationId, ?string $replacementToken): void
    {
        if ($customerId !== $this->customerId) {
            return;
        }

        $this->clearReplacement($customerId, $installationId, $replacementToken);
        $this->successMessage =
            'Meter replaced successfully. Any unpaid bills remain on the customer’s account.';
    }

    public function selectReplacement(int $installationId): void
    {
        $installation = MeterInstallation::query()
            ->whereHas('connection', fn ($query) => $query->where('customer_id', $this->customerId))
            ->whereNull('removed_at')
            ->findOrFail($installationId);

        $this->selectedInstallationId = $installation->id;
        $this->selectedConnectionId = $installation->connection_id;
        // Distinguish this form from an earlier selection of the same meter.
        $this->replacementToken = (string) Str::uuid();
        $this->successMessage = null;
    }

    #[On('meter-replacement-cancelled')]
    public function clearReplacement(?int $customerId, int $installationId, ?string $replacementToken): void
    {
        // A late response from an old form must not discard the current form.
        if ($customerId !== $this->customerId || $installationId !== $this->selectedInstallationId
            || $replacementToken !== $this->replacementToken) {
            return;
        }

        $this->selectedInstallationId = null;
        $this->selectedConnectionId = null;
        $this->replacementToken = null;
    }

    public function with(): array
    {
        $customer = Customer::query()
            ->with([
                'connections' => fn ($query) =>
                    $query
                        ->with('meterInstallations.meter')
                        ->orderBy('connection_number'),
            ])
            ->findOrFail($this->customerId);

        return [
            'customer' => $customer,
        ];
    }
};
?>

<div class="space-y-5">

    <div class="flex items-center justify-between">

        <flux:heading size="sm">
            Water Connections
        </flux:heading>

        <flux:button
            size="sm"
            variant="primary"
            wire:click="createConnection"
        >
            Add Connection
        </flux:button>

    </div>

    @error('customer')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @else
        @if ($customer->migration_hold)
            <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                This customer is on migration hold. Customer-specific service and financial operations are unavailable. Releasing the hold is not available in this phase.
            </div>
        @endif
    @enderror

    @if ($successMessage)

        <div class="rounded-lg border p-4">
            {{ $successMessage }}
        </div>

    @endif

    @if ($showConnectionForm)

        <form
            wire:submit="saveConnection"
            class="space-y-5 rounded-lg border p-5"
        >

            <flux:heading size="lg">
                New Water Connection
            </flux:heading>

            <flux:text>
                Create the customer's premises connection
                and install its initial meter.
            </flux:text>

            <flux:text class="text-sm text-zinc-500">
                Connection number will be generated automatically.
            </flux:text>

            <div class="grid gap-4 md:grid-cols-2">

                <flux:input
                    wire:model="connectedAt"
                    type="date"
                    label="Connection Date"
                />

                <flux:input
                    wire:model="zone"
                    label="Zone"
                    placeholder="e.g. Zone A"
                />

                <flux:input
                    wire:model="address"
                    label="Premises / Address"
                />

            </div>

            <div class="border-t pt-5">

                <flux:heading size="sm">
                    Meter Installation
                </flux:heading>

                <div class="mt-4 grid gap-4 md:grid-cols-2">

                    <flux:input
                        wire:model="meterNumber"
                        label="Meter Number"
                        placeholder="e.g. MTR-002"
                    />

                    <flux:input
                        wire:model="initialReading"
                        label="Initial Meter Reading"
                        type="number"
                        min="0"
                        step="0.0001"
                    />

                </div>

            </div>


            @error('connectedAt')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            @error('meterNumber')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            @error('initialReading')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >
                    Create Connection & Install Meter
                </flux:button>

                <flux:button
                    type="button"
                    variant="ghost"
                    wire:click="cancelConnectionForm"
                >
                    Cancel
                </flux:button>

            </div>

        </form>

    @endif

    @forelse ($customer->connections as $connection)

@php
    $activeInstallation = $connection
        ->meterInstallations
        ->firstWhere('removed_at', null);
@endphp

<div class="rounded-lg border p-4">

    <div class="font-semibold">
        {{ $connection->connection_number }}
    </div>

    <div class="mt-1 text-sm text-zinc-500">
        {{ $connection->zone ?? 'No zone' }}
        ·
        {{ $connection->status }}
    </div>

    @if ($connection->address)

        <div class="mt-2 text-sm">
            {{ $connection->address }}
        </div>

    @endif


    @if ($activeInstallation)

        <div class="mt-3 border-t pt-3">

            <div class="text-sm text-zinc-500">
                Active Meter
            </div>

            <div class="font-medium">
                {{ $activeInstallation
                    ->meter
                    ->meter_number }}
            </div>

            <div class="mt-1 text-sm text-zinc-500">
                Initial reading:
                {{ number_format(
                    (float) $activeInstallation
                        ->initial_reading,
                    4
                ) }}
            </div>


            <div class="mt-3">

                @if ($selectedInstallationId === $activeInstallation->id)
                    <livewire:admin.customers.replace-meter
                        :customer-id="$customerId"
                        :connection-id="$selectedConnectionId"
                        :installation-id="$selectedInstallationId"
                        :replacement-token="$replacementToken"
                        :open-on-mount="true"
                        :key="'replace-meter-'.$replacementToken"
                    />
                @else
                    <flux:button
                        size="sm"
                        wire:click="selectReplacement({{ $activeInstallation->id }})"
                    >
                        Replace Meter
                    </flux:button>
                @endif

            </div>

        </div>

    @else

        <div class="mt-3 text-sm text-red-600">
            No active meter installed.
        </div>

    @endif

    {{-- Meter installation history --}}
@if ($connection->meterInstallations->isNotEmpty())

    <div class="mt-4 border-t pt-4">

        <flux:heading size="sm">
            Meter History
        </flux:heading>

        <div class="mt-3 space-y-3">

            @foreach (
                $connection->meterInstallations
                    ->sortByDesc('installed_at')
                as $installation
            )

                <div class="rounded-lg border p-3">

                    <div
                        class="flex items-start justify-between gap-4"
                    >

                        <div>

                            <div class="font-medium">
                                {{ $installation
                                    ->meter
                                    ->meter_number }}
                            </div>

                            <div
                                class="mt-1 text-sm text-zinc-500"
                            >
                                Installed:
                                {{ $installation
                                    ->installed_at
                                    ->format('d M Y') }}
                            </div>

                        </div>


                        <div class="text-sm font-medium">

                            @if ($installation->removed_at)

                                RETIRED

                            @else

                                ACTIVE

                            @endif

                        </div>

                    </div>


                    <div
                        class="mt-2 text-sm text-zinc-500"
                    >
                        Initial reading:
                        {{ number_format(
                            (float) $installation
                                ->initial_reading,
                            4
                        ) }}
                    </div>


                    @if ($installation->removed_at)

                        <div
                            class="mt-1 text-sm text-zinc-500"
                        >
                            Removed:
                            {{ $installation
                                ->removed_at
                                ->format('d M Y') }}
                        </div>


                        @if (
                            $installation->final_reading
                            !== null
                        )

                            <div
                                class="mt-1 text-sm text-zinc-500"
                            >
                                Final reading:
                                {{ number_format(
                                    (float) $installation
                                        ->final_reading,
                                    4
                                ) }}
                            </div>

                        @endif


                        @if ($installation->removal_reason)

                            <div
                                class="mt-1 text-sm text-zinc-500"
                            >
                                Reason:
                                {{ $installation
                                    ->removal_reason }}
                            </div>

                        @endif

                    @endif

                </div>

            @endforeach

        </div>

    </div>

@endif

</div>

@empty

<div class="text-sm text-zinc-500">
    This customer has no water connections yet.
</div>

@endforelse

</div>
