<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Zone;
use App\Queries\CustomerDirectory;
use App\Services\ConnectionChangeService;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** Apply for, install, close or hand over a connection. Opened by the open-connection-change event. */
new class extends Component
{
    #[Locked]
    public int $customerId;

    #[Locked]
    public ?int $connectionId = null;

    public string $action = '';

    public string $zone = '';

    public string $address = '';

    public string $notes = '';

    public string $tariffCategory = 'DOMESTIC';

    /** Ticked to record a second application at premises that already have one waiting. */
    public bool $allowSecond = false;

    public string $meterNumber = '';

    public string $reading = '';

    /** Ticked after checking a final reading far above the usual use. */
    public bool $confirmHighUse = false;

    public string $date = '';

    public string $reason = '';

    public string $unpaidFeeReason = '';

    public string $ownerSearch = '';

    public ?int $newOwnerId = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    #[On('open-connection-change')]
    public function open(string $action, ?int $connection = null): void
    {
        $this->resetValidation();
        $this->reset('zone', 'address', 'notes', 'meterNumber', 'reading', 'reason', 'unpaidFeeReason', 'ownerSearch', 'newOwnerId', 'confirmHighUse', 'allowSecond');
        $this->action = $action;
        $this->connectionId = $connection !== null ? Connection::query()->where('customer_id', $this->customerId)->findOrFail($connection)->id : null;
        $this->date = BusinessDate::today()->toDateString();
        Flux::modal('connection-change')->show();
    }

    /** The tick is for the reading that was checked: another reading or date is checked again. */
    public function updatedReading(): void
    {
        $this->confirmHighUse = false;
    }

    public function updatedDate(): void
    {
        $this->confirmHighUse = false;
    }

    public function save(ConnectionChangeService $service): void
    {
        $actor = Auth::user();
        $connection = $this->connectionId ? Connection::query()->where('customer_id', $this->customerId)->findOrFail($this->connectionId) : null;
        $this->validate(['date' => [$this->action === 'apply' ? 'nullable' : 'required', 'date']]);
        // A final reading is billed straight away: the same check as the reading form (999 typed for 199 billed
        // KES 180,000 with no question asked).
        if (in_array($this->action, ['close', 'owner'], true) && $connection !== null && ! $this->confirmHighUse && is_numeric($this->reading)
            && ($installation = $connection->meterInstallations()->whereNull('removed_at')->latest('installed_at')->first()) !== null) {
            $last = $this->lastReading($installation);
            $used = (float) $this->reading - (float) $last;
            $typical = app(\App\Queries\MeterReadings::class)->typicalConsumption($installation);
            $months = max(1, app(\App\Services\BillingService::class)->monthsCovered($connection, Carbon::parse($this->date)->startOfMonth()));
            // A meter with no history yet (fitted this month): the first-bill ceiling the reading form uses.
            $limit = $typical !== null && (float) $typical > 0 ? 3 * (float) $typical * $months : 30.0 * $months;
            if ($used >= 5 && $used > $limit) {
                $this->addError('confirmHighUse', 'That is '.\App\Support\Decimal::format((string) round($used, 2), 2).' m³ since the last reading ('.\App\Support\Decimal::format($last, 2)
                    .'), more than '.($typical !== null && (float) $typical > 0 ? 'three times the usual '.\App\Support\Decimal::format((string) round((float) $typical * $months, 2), 2) : 'the '.\App\Support\Decimal::format((string) $limit, 0).' expected of a new meter').' m³. Check the dial. If the number is right, tick "I have checked the reading" and save again.');

                return;
            }
        }
        $message = match ($this->action) {
            'apply' => 'Application recorded as '.$service->apply(Customer::query()->findOrFail($this->customerId), $this->zone, $this->address, $actor, $this->notes, $this->tariffCategory, $this->allowSecond)->connection_number.'. An installation job is on the Jobs list.',
            'install' => 'Meter '.$service->install($connection, $this->meterNumber, $this->reading, Carbon::parse($this->date), $actor, $this->unpaidFeeReason ?: null)->meter->meter_number.' installed; the connection is active.',
            'close' => (function () use ($service, $connection, $actor) {
                $service->close($connection, $this->reading, Carbon::parse($this->date), $this->reason, $actor);

                return $connection->connection_number.' closed.';
            })(),
            'owner' => (function () use ($service, $connection, $actor) {
                if ($this->newOwnerId === null) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['newOwner' => 'Choose the new owner.']);
                }
                $new = $service->changeOwner($connection, Customer::query()->findOrFail($this->newOwnerId), $this->reading, Carbon::parse($this->date), $actor);

                return 'Handed over: the new owner has '.$new->connection_number.'. This customer keeps their balance and the final bill.';
            })(),
            default => abort(400),
        };
        Flux::modal('connection-change')->close();
        $this->dispatch('toast', message: $message, type: 'success');
        $this->dispatch('connection-created');
        $this->dispatch('account-adjustment-recorded');
    }

    private function lastReading(\App\Models\MeterInstallation $installation): string
    {
        return (string) ($installation->readings()->where('reading_purpose', 'BILLING')->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value') ?? $installation->initial_reading);
    }

    public function with(CustomerDirectory $directory): array
    {
        $connection = $this->connectionId ? Connection::query()->with(['serviceFee', 'meterInstallations' => fn ($q) => $q->whereNull('removed_at')->with('meter')])->find($this->connectionId) : null;

        return [
            'connection' => $connection,
            'lastReading' => ($current = $connection?->meterInstallations->first()) !== null ? $this->lastReading($current) : null,
            'zoneOptions' => Zone::names(),
            'matches' => $this->action === 'owner' && $this->newOwnerId === null ? $directory->quickSearch($this->ownerSearch, 6)->reject(fn ($row) => (int) $row->id === $this->customerId) : collect(),
            'newOwner' => $this->newOwnerId ? Customer::query()->find($this->newOwnerId) : null,
            'titles' => ['apply' => 'New connection application', 'install' => 'Install meter', 'close' => 'Close connection for good', 'owner' => 'Change of owner'],
        ];
    }
};

?>

<div>
    <flux:modal name="connection-change" class="w-full max-w-lg">
        @if ($action !== '')
            <form wire:submit="save" class="space-y-4">
                <flux:heading size="lg">{{ $titles[$action] ?? '' }}@if ($connection) · {{ $connection->connection_number }}@endif</flux:heading>

                @if ($action === 'apply')
                    <flux:text>Records the application before anything is installed. Assess the new-service fee on New connections, then install the meter from this card. An installation job is added to Jobs.</flux:text>
                    @if ($zoneOptions !== [])
                        <flux:select wire:model="zone" label="Zone" placeholder="Choose a zone">
                            @foreach ($zoneOptions as $option)<flux:select.option :value="$option">{{ $option }}</flux:select.option>@endforeach
                        </flux:select>
                    @else
                        <flux:input wire:model="zone" label="Zone" />
                    @endif
                    <flux:input wire:model="address" label="Premises / address" />
                    <flux:select wire:model="tariffCategory" label="Tariff">
                        @foreach (\App\Models\TariffSchedule::CATEGORIES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
                    </flux:select>
                    <flux:input wire:model="notes" label="Notes (optional)" placeholder="e.g. Needs 40 m of pipe from the road" />
                    @error('allowSecond')
                        <flux:error name="allowSecond" />
                        <flux:checkbox wire:model="allowSecond" label="Record a second application at these premises" />
                    @enderror
                @elseif ($action === 'install')
                    @if ($connection?->serviceFee === null)
                        <x-ui.notice variant="warning">No new service fee has been assessed for this connection.</x-ui.notice>
                    @endif
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input wire:model="meterNumber" label="Meter number" />
                        <flux:input wire:model="reading" type="number" step="0.0001" min="0" label="Reading on the dial" />
                        <flux:input wire:model="date" type="date" label="Installed on" />
                    </div>
                    <flux:error name="installedAt" />
                    @if ($errors->has('unpaidFeeReason') || $unpaidFeeReason !== '')
                        <flux:input wire:model="unpaidFeeReason" label="Reason to install with the fee unpaid" />
                    @endif
                    <flux:error name="meterNumber" />
                @elseif ($action === 'close')
                    @if ($connection?->status === 'PENDING')
                        {{-- An application never installed: no meter, no reading. --}}
                        <flux:text>For an application that will not go ahead. Its installation job is cancelled and the connection cannot be reopened. The customer's balance stays.</flux:text>
                        @if ($connection->serviceFee)
                            <x-ui.notice variant="warning">A new-service fee of KES {{ \App\Support\Decimal::format(\App\Support\Decimal::add((string) $connection->serviceFee->standard_fee, (string) $connection->serviceFee->piping_fee)) }} was charged for this application and stays on the account. If it will not be used, waive it once the application is closed (Waive fee on the account statement); any part already paid then becomes credit that can be refunded.</x-ui.notice>
                        @endif
                    @else
                    @php($faultOpen = $connection !== null && \App\Models\WorkOrder::query()->open()->where('type', 'METER_FAULT')->where('connection_id', $connection->id)->exists())
                    <flux:text>For a customer moving out or giving up the service. The final reading is billed for this month (when the water is on), the meter comes off and {{ $faultOpen ? 'is marked faulty (it has an open meter-fault job, which is cancelled)' : 'goes back into stock' }}, and the connection cannot be reconnected. The customer's balance stays; refund credit or write off debt from the More menu.</flux:text>
                    @endif
                    <div class="grid gap-3 sm:grid-cols-2">
                        @if ($connection?->status !== 'PENDING')
                        <flux:input wire:model="reading" type="number" step="0.0001" min="0" label="Final reading{{ $connection?->status === 'ACTIVE' ? '' : ' (optional)' }}" :description="$lastReading !== null ? 'Last reading: '.\App\Support\Decimal::format($lastReading, 2) : null" />
                        @error('confirmHighUse')<div class="sm:col-span-2"><flux:checkbox wire:model="confirmHighUse" label="I have checked the reading" /></div>@enderror
                        @endif
                        <flux:input wire:model="date" type="date" label="Closing date" />
                    </div>
                    <flux:error name="closedAt" />
                    <flux:input wire:model="reason" label="Reason" placeholder="e.g. Moved out of the plot" />
                @elseif ($action === 'owner')
                    <flux:text>For a sale or new tenant. This customer gets the final bill for this month and keeps their balance. The new owner gets a new connection with the same meter, first billed next month from the final reading.</flux:text>
                    @if ($newOwner)
                        <div class="flex items-center justify-between rounded-lg border bg-zinc-50 px-3 py-2 text-sm">
                            <span><strong>{{ $newOwner->name }}</strong> · {{ $newOwner->customer_number }}</span>
                            <flux:button size="xs" variant="ghost" wire:click="$set('newOwnerId', null)">Change</flux:button>
                        </div>
                    @else
                        <flux:input wire:model.live.debounce.300ms="ownerSearch" label="New owner (add them as a customer first)" icon="magnifying-glass" />
                        @if ($matches->isNotEmpty())
                            <ul class="divide-y rounded-lg border">
                                @foreach ($matches as $m)<li><button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-zinc-50" wire:click="$set('newOwnerId', {{ $m->id }})">{{ $m->name }} · {{ $m->customer_number }}</button></li>@endforeach
                            </ul>
                        @endif
                    @endif
                    <flux:error name="newOwner" />
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input wire:model="reading" type="number" step="0.0001" min="0" label="Final reading" :description="$lastReading !== null ? 'Last reading: '.\App\Support\Decimal::format($lastReading, 2) : null" />
                        @error('confirmHighUse')<div class="sm:col-span-2"><flux:checkbox wire:model="confirmHighUse" label="I have checked the reading" /></div>@enderror
                        <flux:input wire:model="date" type="date" label="Handover date" />
                    </div>
                    <flux:error name="closedAt" />
                @endif

                <flux:error name="finalReading" />
                <flux:error name="initialReading" />
                <flux:error name="connection" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button type="submit" :variant="$action === 'close' ? 'danger' : 'primary'">{{ ['apply' => 'Record application', 'install' => 'Install', 'close' => 'Close connection', 'owner' => 'Hand over'][$action] }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
