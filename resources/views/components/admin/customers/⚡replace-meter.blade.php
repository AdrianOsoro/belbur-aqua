<?php

use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Services\MeterService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public int $connectionId;

    public int $installationId;

    public bool $showForm = false;

    public string $replacementDate = '';

    public string $oldMeterFinalReading = '';

    public string $newMeterNumber = '';

    public string $newMeterInitialReading = '0.0000';

    public string $replacementReason = '';

    public ?string $successMessage = null;


    public function openForm(): void
    {
        /*
         * Verify that the connection exists.
         */
        $connection = Connection::findOrFail(
            $this->connectionId
        );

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
            now()->toDateString();

        $this->oldMeterFinalReading = '';

        $this->newMeterNumber = '';

        $this->newMeterInitialReading =
            '0.0000';

        $this->replacementReason = '';

        $this->successMessage = null;

        $this->resetValidation();

        $this->showForm = true;
    }


    public function cancel(): void
    {
        $this->showForm = false;

        $this->resetValidation();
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

                Rule::unique(
                    'meters',
                    'meter_number'
                ),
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


        $connection = Connection::findOrFail(
            $this->connectionId
        );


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


        $meterService->replaceMeter(
            $connection,

            $installation,

            $validated[
                'oldMeterFinalReading'
            ],

            $validated[
                'newMeterNumber'
            ],

            $validated[
                'newMeterInitialReading'
            ],

            Carbon::parse(
                $validated[
                    'replacementDate'
                ]
            ),

            Auth::user(),

            $validated[
                'replacementReason'
            ],
        );


        $this->showForm = false;

        $this->successMessage =
            'Meter replaced successfully.';


        /*
         * Tell the parent connection component
         * that its meter information is now stale.
         */
        $this->dispatch(
            'meter-replaced'
        );
    }


    public function with(): array
    {
        $installation =
            MeterInstallation::query()
                ->with('meter')
                ->where(
                    'connection_id',
                    $this->connectionId
                )
                ->find(
                    $this->installationId
                );


        return [
            'installation' =>
                $installation,
        ];
    }
};

?>


<div class="space-y-3">

    @if ($successMessage)

        <div class="rounded-lg border p-3 text-sm">
            {{ $successMessage }}
        </div>

    @endif


    @if (! $showForm)

        @if (
            $installation
            && $installation->removed_at === null
        )

            <flux:button
                size="sm"
                wire:click="openForm"
            >
                Replace Meter
            </flux:button>

        @endif

    @else

        <form
            wire:submit="save"
            class="space-y-5 rounded-lg border p-5"
        >

            <div>

                <flux:heading size="lg">
                    Replace Meter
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


            <div
                class="grid gap-4 md:grid-cols-2"
            >

                <flux:input
                    wire:model="replacementDate"
                    type="date"
                    label="Replacement Date"
                />


                <flux:input
                    wire:model="oldMeterFinalReading"
                    type="number"
                    min="0"
                    step="0.0001"
                    label="Old Meter Final Reading"
                />

            </div>


            <div class="border-t pt-5">

                <flux:heading size="sm">
                    New Meter
                </flux:heading>


                <div
                    class="mt-4 grid gap-4 md:grid-cols-2"
                >

                    <flux:input
                        wire:model="newMeterNumber"
                        label="New Meter Number"
                        placeholder="e.g. MTR-017"
                    />


                    <flux:input
                        wire:model="newMeterInitialReading"
                        type="number"
                        min="0"
                        step="0.0001"
                        label="New Meter Initial Reading"
                    />

                </div>

            </div>


            <flux:textarea
                wire:model="replacementReason"
                label="Replacement Reason"
                placeholder="e.g. Damaged meter"
            />


            @error('replacementDate')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            @error('oldMeterFinalReading')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            @error('newMeterNumber')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            @error('newMeterInitialReading')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            @error('replacementReason')

                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>

            @enderror


            <div class="flex gap-3">

                <flux:button
                    type="submit"
                    variant="primary"
                >
                    Confirm Replacement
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