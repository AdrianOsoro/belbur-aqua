<?php

use App\Queries\MeterReadings;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Services\MeterService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    #[Locked]
    public int $connectionId;

    #[Locked]
    public int $installationId;

    #[Locked]
    public ?int $customerId = null;

    #[Locked]
    public ?string $replacementToken = null;

    public bool $showForm = false;

    public string $replacementDate = '';

    public string $oldMeterFinalReading = '';

    public string $newMeterNumber = '';

    public string $newMeterInitialReading = '';

    public string $replacementReason = '';

    public ?string $successMessage = null;


    public function mount(bool $openOnMount = false): void
    {
        if ($openOnMount) {
            $this->openForm();
        }
    }

    public function openForm(): void
    {
        /*
         * Verify that the connection exists.
         */
        $connection = Connection::query()
            ->when($this->customerId !== null, fn ($query) => $query->where('customer_id', $this->customerId))
            ->findOrFail($this->connectionId);

        /*
         * Verify that the installation belongs
         * to this connection and is still active.
         */
        MeterInstallation::query()
            ->where(
                'connection_id',
                $connection->id
            )
            ->whereNull('removed_at')
            ->findOrFail(
                $this->installationId
            );

        $this->replacementDate =
            \App\Support\BusinessDate::today()->toDateString();

        $this->oldMeterFinalReading = '';

        $this->newMeterNumber = '';

        $this->newMeterInitialReading =
            '';

        $this->replacementReason = '';

        $this->successMessage = null;

        $this->resetValidation();

        $this->showForm = true;
    }


    public function cancel(): void
    {
        $this->showForm = false;

        $this->resetValidation();

        if ($this->customerId !== null) {
            $this->dispatch('meter-replacement-cancelled',
                customerId: $this->customerId, installationId: $this->installationId,
                replacementToken: $this->replacementToken);
        }
    }


    public function save(
        MeterService $meterService
    ): void {
        $validated = $this->validate([
            'replacementDate' => [
                'required',
                'date',
            ],

            'oldMeterFinalReading' => [
                'required',
                'numeric',
                'min:0',
            ],

            'newMeterNumber' => [
                'required',
                'string',
                'max:50',

                \App\Models\Meter::installableRule(),
            ],

            'newMeterInitialReading' => [
                'required',
                'numeric',
                'min:0',
            ],

            'replacementReason' => [
                'required',
                'string',
                'max:500',
            ],
        ]);


        $connection = Connection::query()
            ->when($this->customerId !== null, fn ($query) => $query->where('customer_id', $this->customerId))
            ->findOrFail($this->connectionId);


        $installation =
            MeterInstallation::query()
                ->with('meter')
                ->where(
                    'connection_id',
                    $connection->id
                )
                ->whereNull('removed_at')
                ->findOrFail(
                    $this->installationId
                );


        $this->successMessage = null;
        $this->resetValidation();

        try {
            $meterService->replaceMeter(
                $connection,
                $installation,
                $validated['oldMeterFinalReading'],
                $validated['newMeterNumber'],
                $validated['newMeterInitialReading'],
                Carbon::parse($validated['replacementDate']),
                Auth::user(),
                $validated['replacementReason'],
            );
        } catch (ValidationException|AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('replacement', 'We could not replace the meter. Please try again, or contact support if this continues.');

            return;
        }

        $this->showForm = false;

        $this->successMessage =
            'Meter replaced successfully. Any unpaid bills remain on the customer’s account.';


        /*
         * Tell the parent connection component
         * that its meter information is now stale.
         */
        $this->dispatch(
            'meter-replaced',
            customerId: $this->customerId, installationId: $this->installationId,
            replacementToken: $this->replacementToken,
        );
    }


    /** @return array<string, mixed> */
    public function with(MeterReadings $readings): array
    {
        if (! $this->showForm) {
            return [
                'installation' => MeterInstallation::query()
                    ->where('connection_id', $this->connectionId)
                    ->find($this->installationId, ['id', 'removed_at']),
            ];
        }

        $installation = MeterInstallation::query()->with(['meter', 'connection:id,customer_id'])
            ->where('connection_id', $this->connectionId)->find($this->installationId);
        $validDate = ! Validator::make(['date' => $this->replacementDate], ['date' => ['required', 'date_format:Y-m-d']])->fails();
        $date = $validDate ? Carbon::parse($this->replacementDate) : now();
        // The month a reading on that day bills (read early in the next month: a meter changed on 5 November
        // closes October), and a later bill covering several months counts as billing it too. When that bill
        // is for a month before the replacement's own month, the final reading starts the next month instead.
        $period = \App\Support\ReadingRound::monthFor($date);
        $existingBill = Bill::query()->where('connection_id', $this->connectionId)->where('billing_period', '>=', $period->toDateString())
            ->orderByDesc('billing_period')->select(['meter_reading_id', 'billing_period'])
            ->addSelect(['is_estimated' => \App\Models\MeterReading::query()->select('is_estimated')->whereColumn('meter_readings.id', 'bills.meter_reading_id')])
            ->first();
        // An estimated bill for that month is replaced by the final reading (ReadingService), not followed by another.
        $estimated = $existingBill !== null && (bool) $existingBill->getAttribute('is_estimated');
        if ($estimated) {
            $period = \Carbon\CarbonImmutable::parse($existingBill->billing_period->toDateString());
            $existingBill = null;
        } elseif ($existingBill !== null && $existingBill->billing_period->format('Y-m') < $date->format('Y-m')) {
            $period = \Carbon\CarbonImmutable::parse($existingBill->billing_period->toDateString())->addMonthNoOverflow();
            $existingBill = null;
        } elseif ($existingBill !== null) {
            $period = \Carbon\CarbonImmutable::parse($existingBill->billing_period->toDateString());
        }
        $period = $period->toDateString();

        return [
            'installation' => $installation,
            'lastBilledReading' => $installation ? $readings->lastBillingValue($installation) : null,
            'hasMonthlyBill' => $existingBill !== null,
            'billingUrl' => route('readings.record', [
                'connection' => $this->connectionId,
                'readingDate' => $date->toDateString(),
                'billingPeriod' => $period,
                'currentReading' => $this->oldMeterFinalReading,
            ]),
            'correctionUrl' => route('admin.readings.corrections', [
                'search' => $existingBill ? '#'.$existingBill->meter_reading_id : ($installation->meter->meter_number ?? ''),
            ]),
            'accountUrl' => $installation?->connection ? route('admin.billing.accounts.show', $installation->connection->customer_id) : null,
        ];
    }
};

?>


<div class="space-y-3">

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif


    @error('customer')
        <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
    @enderror

    @if (! $showForm)

        @if (
            $customerId === null
            && $installation
            && $installation->removed_at === null
        )

            <flux:button
                size="sm"
                wire:click="openForm"
            >
                Replace meter
            </flux:button>

        @endif

    @else

        <form
            wire:submit="save"
            class="space-y-5 rounded-xl border border-line p-5"
        >

            <div>

                <flux:heading level="4" size="base">
                    Replace meter
                </flux:heading>

                @if ($installation)

                    <flux:text class="mt-1">

                        Current meter:

                        {{ $installation
                            ->meter
                            ->meter_number }}

                    </flux:text>

                @endif

            </div>


            {{-- The steps in order. The billing and correction pages open in a new tab so this form keeps what was typed. --}}
            <div class="space-y-2 rounded-lg bg-surface-subtle p-4 text-sm text-zinc-700">
                <flux:heading level="5" size="sm">Before you replace this meter</flux:heading>
                <ol class="list-decimal space-y-2 pl-5">
                    <li>
                        @if ($hasMonthlyBill)
                            This month already has a bill. Change its reading to the old meter’s final reading in
                            <a href="{{ $correctionUrl }}" target="_blank" rel="noopener noreferrer" class="ba-touch-link font-medium text-accent underline">Reading corrections<span class="sr-only"> (opens in a new tab)</span></a>.
                        @else
                            Bill the old meter’s final reading first:
                            <a href="{{ $billingUrl }}" target="_blank" rel="noopener noreferrer" class="ba-touch-link font-medium text-accent underline">Record the final reading<span class="sr-only"> (opens in a new tab)</span></a>.
                            If this month turns out to be billed already, use
                            <a href="{{ $correctionUrl }}" target="_blank" rel="noopener noreferrer" class="ba-touch-link font-medium text-accent underline">Reading corrections<span class="sr-only"> (opens in a new tab)</span></a> instead.
                        @endif
                        @if ($lastBilledReading !== null)
                            <span class="block text-zinc-500">Last billed reading: {{ \App\Support\Decimal::quantity((string) $lastBilledReading) }}</span>
                        @endif
                    </li>
                    <li>
                        Fill in the replacement below. Payment is not needed first: any unpaid amount stays on the
                        @if ($accountUrl)
                            <a href="{{ $accountUrl }}" target="_blank" rel="noopener noreferrer" class="ba-touch-link font-medium text-accent underline">customer’s account<span class="sr-only"> (opens in a new tab)</span></a>.
                        @else
                            customer’s account.
                        @endif
                    </li>
                    <li>Choose Confirm replacement.</li>
                </ol>
            </div>

            <div
                class="grid gap-4 md:grid-cols-2"
            >

                <flux:input
                    wire:model.live="replacementDate"
                    type="date"
                    label="Replacement date"
                />


                <flux:input
                    wire:model.live.debounce.300ms="oldMeterFinalReading"
                    type="number"
                    min="0"
                    step="0.0001"
                    label="Old meter final reading"
                />

            </div>


            <div class="border-t pt-5">

                <flux:heading size="sm">
                    New meter
                </flux:heading>


                <div
                    class="mt-4 grid items-start gap-4 md:grid-cols-2"
                >

                    <flux:input
                        wire:model="newMeterNumber"
                        label="New meter number"
                        placeholder="e.g. MTR-017"
                    />


                    <flux:input
                        wire:model="newMeterInitialReading"
                        type="number"
                        min="0"
                        step="0.0001"
                        label="New meter starting reading"
                        placeholder="Number on the dial today"
                        description:trailing="0 only if the dial shows 0."
                    />

                </div>

            </div>


            <flux:textarea
                wire:model="replacementReason"
                label="Replacement reason"
                placeholder="e.g. Damaged meter"
            />


            @error('replacement')
                <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
            @enderror


            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >
                    Confirm replacement
                </flux:button>


                <flux:button
                    type="button"
                    variant="ghost"
                    wire:click="cancel"
                >
                    Cancel
                </flux:button>

            </div>

        </form>

    @endif

</div>