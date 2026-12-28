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
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    #[Locked]
    public int $customerId;

    #[Locked]
    public ?int $selectedInstallationId = null;

    #[Locked]
    public ?int $selectedConnectionId = null;

    #[Locked]
    public ?string $replacementToken = null;

    public bool $showConnectionForm = false;

    /** The customer was added a moment ago: the form opens with a word on what comes next. */
    #[Locked]
    public bool $justAdded = false;

    public function mount(int $customerId, bool $openForm = false, bool $justAdded = false): void
    {
        $this->customerId = $customerId;
        $this->justAdded = $justAdded;
        if ($openForm) {
            $this->createConnection();
        }
    }
    
    public string $zone = '';
    public string $address = '';
    public string $connectedAt = '';

    public string $meterNumber = '';
    public string $initialReading = '';

    public ?string $successMessage = null;

    #[Locked]
    public ?int $editingDetailsId = null;

    public string $editZone = '';

    public string $editAddress = '';

    public string $editCategory = 'DOMESTIC';

    public function editDetails(int $connectionId): void
    {
        $connection = \App\Models\Connection::query()->where('customer_id', $this->customerId)->findOrFail($connectionId);
        $this->editingDetailsId = $connection->id;
        $this->editZone = (string) $connection->zone;
        $this->editAddress = (string) \App\Models\Connection::usableAddress($connection->address); // not "0.0" from an import
        $this->editCategory = (string) ($connection->tariff_category ?? 'DOMESTIC');
        $this->detailsLoaded = ['zone' => $this->editZone, 'address' => $this->editAddress, 'category' => $this->editCategory];
    }

    /** @var array<string, string> the connection's details as the form loaded them */
    #[\Livewire\Attributes\Locked]
    public array $detailsLoaded = [];

    public function saveDetails(): void
    {
        $this->validate(['editZone' => ['nullable', 'string', 'max:100'], 'editAddress' => ['nullable', 'string', 'max:1000'], 'editCategory' => ['required', 'in:'.implode(',', array_keys(\App\Models\TariffSchedule::CATEGORIES))]]);
        $connection = \App\Models\Connection::query()->where('customer_id', $this->customerId)->findOrFail($this->editingDetailsId);
        // Only what this admin changed, and not over another admin's change since the form opened (a stale save
        // undid their zone or tariff).
        $now = ['zone' => (string) $connection->zone, 'address' => (string) \App\Models\Connection::usableAddress($connection->address), 'category' => (string) ($connection->tariff_category ?? 'DOMESTIC')];
        $mine = ['zone' => $this->editZone, 'address' => $this->editAddress, 'category' => $this->editCategory];
        foreach ($mine as $field => $value) {
            $loaded = $this->detailsLoaded[$field] ?? $now[$field];
            if ($value === $loaded) {
                $mine[$field] = $now[$field];
            } elseif ($now[$field] !== $loaded && $now[$field] !== $value) {
                $this->addError(['zone' => 'editZone', 'address' => 'editAddress', 'category' => 'editCategory'][$field], 'Someone else changed this since you opened the form (it is now "'.$now[$field].'"). Open Edit again to see it.');

                return;
            }
        }
        app(CustomerConnectionLifecycleService::class)->updateConnectionDetails($connection, $mine['zone'], $mine['address'], Auth::user(), $mine['category']);
        $this->editingDetailsId = null;
        $this->successMessage = 'Connection details saved.';
        $this->dispatch('account-adjustment-recorded'); // the header shows the zone too
    }

    #[Locked]
    public ?int $correctingStartId = null;

    public string $startReading = '';

    public string $startReason = '';

    public function correctStart(int $installationId): void
    {
        $installation = $this->ownInstallation($installationId);
        $this->resetValidation();
        $this->correctingStartId = $installation->id;
        $this->startReading = \App\Support\Decimal::quantity((string) $installation->initial_reading);
        $this->startReason = '';
        $this->successMessage = null;
    }

    public function saveStart(\App\Services\MeterService $meters): void
    {
        $this->validate(['startReading' => ['required', 'numeric', 'min:0'], 'startReason' => ['required', 'string', 'max:500']], [], ['startReading' => 'starting reading', 'startReason' => 'reason']);
        $installation = $meters->correctStartingReading($this->ownInstallation((int) $this->correctingStartId), $this->startReading, $this->startReason, Auth::user());
        $this->correctingStartId = null;
        $this->successMessage = 'Starting reading corrected to '.\App\Support\Decimal::quantity((string) $installation->initial_reading).'.';
    }

    private function ownInstallation(int $id): MeterInstallation
    {
        return MeterInstallation::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->customerId))->findOrFail($id);
    }

    public function createConnection(): void
    {
        $this->resetConnectionForm();

        $this->connectedAt = \App\Support\BusinessDate::today()->toDateString();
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
        $this->initialReading = '';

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
                \App\Models\Meter::installableRule(),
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
            Auth::user(),
        );

        $this->successMessage =
            'Connection and meter installed successfully.';

        $this->dispatch('connection-created');
        $this->justAdded = false;

        $this->resetConnectionForm();
    }

    /** A connection closed or handed over (the dialog is its own component): drawn again as it now is. */
    #[On('connection-created')]
    public function refreshAfterChange(): void
    {
        // Nothing to do: running a listener draws the card again from the database.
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

    /** @return array<string, mixed> */
    public function with(): array
    {
        $customer = Customer::query()
            ->with([
                'connections' => fn ($query) =>
                    $query
                        ->with(['meterInstallations' => fn ($q) => $q->with('meter')->withExists(['readings as billed' => fn ($r) => $r->where('reading_purpose', 'BILLING')])])
                        ->orderBy('connection_number'),
            ])
            ->findOrFail($this->customerId);

        return [
            'zoneOptions' => \App\Models\Zone::names(),
            'customer' => $customer,
        ];
    }
};
?>
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading level="2" size="lg">Water connections</flux:heading>
        <div class="flex flex-wrap gap-2">
            <flux:button size="sm" x-on:click="$dispatch('open-connection-change', { action: 'apply', connection: null })">New application</flux:button>
            <flux:button size="sm" variant="primary" wire:click="createConnection">Add connection</flux:button>
        </div>
    </div>

    <livewire:admin.customers.connection-changes :customer-id="$customerId" :key="'connection-changes-'.$customerId" />

    @error('customer')
        <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
    @enderror

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif

    @if ($justAdded && $showConnectionForm)
        <x-ui.notice variant="success">{{ $customer->name }} was added as {{ $customer->customer_number }}. Now add their water connection and meter below, so they can be read and billed.</x-ui.notice>
    @endif

    @if ($showConnectionForm)
        <form wire:submit="saveConnection" class="space-y-5 rounded-lg border p-5">
            <div>
                <flux:heading level="3" size="base">New water connection</flux:heading>
                <flux:text class="mt-1">Create the customer's premises connection and install its first meter. The connection number is given automatically.</flux:text>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <flux:input wire:model="connectedAt" type="date" label="Connection date" />
                @if ($zoneOptions !== [])
                    <flux:select wire:model="zone" label="Zone" placeholder="Choose a zone" description="Add zones on Settings → Zones.">
                        @foreach ($zoneOptions as $option)
                            <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @else
                    <flux:input wire:model="zone" label="Zone" placeholder="e.g. Zone A" />
                @endif
                <flux:input wire:model="address" label="Directions or landmark" description="Shown to the meter agent, e.g. blue gate opposite the church." />
            </div>

            <div class="border-t pt-5">
                <flux:heading level="4" size="sm">Meter installation</flux:heading>
                <div class="mt-4 grid items-start gap-4 md:grid-cols-2">
                    {{-- Each input shows its own error underneath. --}}
                    <flux:input wire:model="meterNumber" label="Meter number" placeholder="e.g. MTR-002" />
                    <flux:input wire:model="initialReading" label="Starting reading" type="number" min="0" step="0.0001" placeholder="Number on the dial today" description:trailing="0 only if the dial shows 0." />
                </div>
            </div>

            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary">Create connection and install meter</flux:button>
                <flux:button type="button" variant="ghost" wire:click="cancelConnectionForm">Cancel</flux:button>
            </div>
        </form>
    @endif

    @forelse ($customer->connections as $connection)
        @php
            $activeInstallation = $connection->meterInstallations->firstWhere('removed_at', null);
        @endphp

        <div class="rounded-lg border p-4" wire:key="connection-{{ $connection->id }}">
            <flux:heading level="3" size="base">{{ $connection->connection_number }}</flux:heading>

            @if ($editingDetailsId === $connection->id)
                <form wire:submit="saveDetails" class="mt-3 grid gap-3 md:grid-cols-2">
                    <flux:select wire:model="editZone" label="Zone" placeholder="No zone">
                        <flux:select.option value="">No zone</flux:select.option>
                        @foreach ($zoneOptions as $option)
                            <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="editAddress" label="Premises / address" />
                    <flux:select wire:model="editCategory" label="Tariff" description="Applies from the next bill.">
                        @foreach (\App\Models\TariffSchedule::CATEGORIES as $value => $label)
                            <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <div class="flex gap-2 md:col-span-2">
                        <flux:button size="sm" type="submit" variant="primary">Save details</flux:button>
                        <flux:button size="sm" variant="ghost" wire:click="$set('editingDetailsId', null)">Cancel</flux:button>
                    </div>
                </form>
            @else
                <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-zinc-600">
                    {{ $connection->zone ?? 'No zone' }}
                    <x-ui.status-badge :status="$connection->status" />
                    @if (($connection->tariff_category ?? 'DOMESTIC') !== 'DOMESTIC')
                        <flux:badge size="sm" color="violet">{{ \App\Models\TariffSchedule::CATEGORIES[$connection->tariff_category] }}</flux:badge>
                    @endif
                    <button type="button" class="ba-tap text-xs font-medium text-accent hover:underline" wire:click="editDetails({{ $connection->id }})">Edit zone, address or tariff</button>
                </div>
                @if (\App\Models\Connection::usableAddress($connection->address))
                    <div class="mt-2 text-sm">{{ $connection->address }}</div>
                @endif
            @endif

            @if ($activeInstallation)
                <div class="mt-3 border-t pt-3">
                    <div class="text-sm text-zinc-500">Active meter</div>
                    <div class="font-medium">{{ $activeInstallation->meter->meter_number }}</div>
                    <div class="mt-1 flex flex-wrap items-center gap-x-3 text-sm text-zinc-600">
                        Starting reading: {{ \App\Support\Decimal::quantity((string) $activeInstallation->initial_reading) }}
                        @if ($correctingStartId !== $activeInstallation->id && ! $activeInstallation->billed)
                            <button type="button" class="ba-tap text-xs font-medium text-accent hover:underline" wire:click="correctStart({{ $activeInstallation->id }})">Correct it</button>
                        @endif
                    </div>
                    @if ($correctingStartId === $activeInstallation->id)
                        <form wire:submit="saveStart" class="mt-3 grid gap-3 md:grid-cols-2">
                            <flux:input wire:model="startReading" label="Right starting reading" type="number" min="0" step="0.0001" description="What the dial showed when the meter was fitted." />
                            <flux:input wire:model="startReason" label="Reason" placeholder="e.g. Left at 0 by mistake" />
                            <div class="flex gap-2 md:col-span-2">
                                <flux:button size="sm" type="submit" variant="primary">Save starting reading</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="$set('correctingStartId', null)">Cancel</flux:button>
                            </div>
                        </form>
                    @endif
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
                            <flux:button size="sm" wire:click="selectReplacement({{ $activeInstallation->id }})">Replace meter</flux:button>
                        @endif
                    </div>
                </div>
            @elseif ($connection->status === 'PENDING')
                <div class="mt-3 flex flex-wrap items-center gap-2 border-t pt-3 text-sm text-amber-800">
                    Applied for; no meter yet.
                    <flux:button size="sm" x-on:click="$dispatch('open-connection-change', { action: 'install', connection: {{ $connection->id }} })">Install meter</flux:button>
                </div>
            @elseif ($connection->status !== 'CLOSED')
                <div class="mt-3 text-sm font-medium text-amber-800">No active meter installed.</div>
            @endif

            @if (in_array($connection->status, ['ACTIVE', 'DISCONNECTED', 'PENDING'], true))
                <div class="mt-3 flex flex-wrap gap-4 text-xs">
                    @if ($connection->status === 'ACTIVE' && $activeInstallation)
                        <button type="button" class="ba-tap font-medium text-accent hover:underline" x-on:click="$dispatch('open-connection-change', { action: 'owner', connection: {{ $connection->id }} })">Change of owner</button>
                    @endif
                    <button type="button" class="ba-tap font-medium text-red-700 hover:underline" x-on:click="$dispatch('open-connection-change', { action: 'close', connection: {{ $connection->id }} })">Close connection</button>
                </div>
            @endif

            {{-- Meter installation history --}}
            @if ($connection->meterInstallations->isNotEmpty())
                <div class="mt-4 border-t pt-4">
                    <flux:heading level="4" size="sm">Meter history</flux:heading>
                    <ul class="mt-3 space-y-3">
                        @foreach ($connection->meterInstallations->sortByDesc('installed_at') as $installation)
                            <li class="rounded-lg border p-3" wire:key="installation-{{ $installation->id }}">
                                <div class="flex items-start justify-between gap-4">
                                    <div>
                                        <div class="font-medium">{{ $installation->meter->meter_number }}</div>
                                        <div class="mt-1 text-sm text-zinc-600">Installed {{ $installation->installed_at->format('j M Y') }}</div>
                                    </div>
                                    <x-ui.status-badge :status="$installation->removed_at ? 'RETIRED' : 'ACTIVE'" />
                                </div>
                                <div class="mt-2 text-sm text-zinc-600">Initial reading: {{ \App\Support\Decimal::quantity((string) $installation->initial_reading) }}</div>
                                @if ($installation->removed_at)
                                    <div class="mt-1 text-sm text-zinc-600">Removed {{ $installation->removed_at->format('j M Y') }}</div>
                                    @if ($installation->final_reading !== null)
                                        <div class="mt-1 text-sm text-zinc-600">Final reading: {{ \App\Support\Decimal::quantity((string) $installation->final_reading) }}</div>
                                    @endif
                                    @if ($installation->removal_reason)
                                        <div class="mt-1 text-sm text-zinc-600">Reason: {{ $installation->removal_reason }}</div>
                                    @endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    @empty
        <x-ui.empty title="No water connections yet">Use Add connection to connect and meter the premises, or New application if the meter is not fitted yet.</x-ui.empty>
    @endforelse
</div>
