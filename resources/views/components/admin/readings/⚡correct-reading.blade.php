<?php

use App\Models\MeterReading;
use App\Services\MeterReadingCorrectionService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    public ?int $readingId = null;

    public string $correctedValue = '';

    public string $reason = '';

    public string $successMessage = '';

    public string $errorMessage = '';


    public function selectReading(int $readingId): void
    {
        $reading = MeterReading::query()
            ->with([
                'meterInstallation.meter',
                'meterInstallation.connection.customer',
                'bill.paymentAllocations',
                'corrections.correctedBy',
            ])
            ->findOrFail($readingId);

        $this->readingId = $reading->id;

        $this->correctedValue =
            (string) $reading->reading_value;

        $this->reason = '';

        $this->successMessage = '';

        $this->errorMessage = '';

        $this->resetValidation();
    }


    public function cancelCorrection(): void
    {
        $this->readingId = null;

        $this->correctedValue = '';

        $this->reason = '';

        $this->successMessage = '';

        $this->errorMessage = '';

        $this->resetValidation();
    }


    public function correctReading(
        MeterReadingCorrectionService $service
    ): void {
        $this->successMessage = '';

        $this->errorMessage = '';

        $validated = $this->validate([
            'readingId' => [
                'required',
                'integer',
            ],

            'correctedValue' => [
                'required',
                'numeric',
                'min:0',
            ],

            'reason' => [
                'required',
                'string',
                'max:1000',
            ],
        ]);

        $reading = MeterReading::query()
            ->findOrFail(
                $validated['readingId']
            );

        try {
            $service->correct(
                reading: $reading,
                correctedValue:
                    (string)
                    $validated['correctedValue'],
                correctedBy: Auth::user(),
                reason: $validated['reason'],
            );

            $this->successMessage =
                'Meter reading corrected successfully. The bill and any affected payment allocations have been recalculated.';

            $this->reason = '';

            $reading->refresh();

            $this->correctedValue =
                (string)
                $reading->reading_value;

            $this->dispatch(
                'meter-reading-corrected'
            );
        } catch (\RuntimeException $exception) {
            $this->errorMessage =
                $exception->getMessage();
        }
    }


    public function with(): array
    {
        $readings = MeterReading::query()
            ->with([
                'meterInstallation.meter',
                'meterInstallation.connection.customer',
                'bill.paymentAllocations',
                'corrections.correctedBy',
            ])
            ->orderByDesc('billing_period')
            ->orderByDesc('reading_date')
            ->limit(50)
            ->get();

        $selectedReading = null;

        if ($this->readingId !== null) {
            $selectedReading =
                MeterReading::query()
                    ->with([
                        'meterInstallation.meter',
                        'meterInstallation.connection.customer',
                        'bill.paymentAllocations',
                        'corrections.correctedBy',
                    ])
                    ->find($this->readingId);
        }

        return [
            'readings' =>
                $readings,

            'selectedReading' =>
                $selectedReading,
        ];
    }
};

?>

<div class="space-y-6">

    <div>
        <flux:heading size="xl">
            Meter Reading Corrections
        </flux:heading>

        <flux:text class="mt-2">
            Correct submitted meter readings while preserving
            the original reading and correction history.
        </flux:text>
    </div>


    @if ($successMessage)
        <div
            class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800"
        >
            {{ $successMessage }}
        </div>
    @endif


    @if ($errorMessage)
        <div
            class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800"
        >
            {{ $errorMessage }}
        </div>
    @endif


    @if ($selectedReading)

        @php
            $allocatedAmount =
                $selectedReading->bill
                    ? (float) $selectedReading
                        ->bill
                        ->paymentAllocations
                        ->sum('amount')
                    : 0;

            $hasPaymentAllocations =
                $selectedReading->bill
                && $selectedReading
                    ->bill
                    ->paymentAllocations
                    ->isNotEmpty();
        @endphp

        <div
            class="rounded-xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900"
        >
            <div
                class="flex items-start justify-between gap-4"
            >
                <div>
                    <flux:heading size="lg">
                        Correct Reading
                    </flux:heading>

                    <flux:text class="mt-1">
                        {{ $selectedReading
                            ->meterInstallation
                            ->connection
                            ->customer
                            ->name }}
                    </flux:text>
                </div>

                <flux:button
                    variant="ghost"
                    wire:click="cancelCorrection"
                >
                    Cancel
                </flux:button>
            </div>


            <div
                class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4"
            >
                <div>
                    <div
                        class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                    >
                        Connection
                    </div>

                    <div class="mt-1 font-medium">
                        {{ $selectedReading
                            ->meterInstallation
                            ->connection
                            ->connection_number }}
                    </div>
                </div>


                <div>
                    <div
                        class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                    >
                        Meter
                    </div>

                    <div class="mt-1 font-medium">
                        {{ $selectedReading
                            ->meterInstallation
                            ->meter
                            ->meter_number }}
                    </div>
                </div>


                <div>
                    <div
                        class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                    >
                        Billing Period
                    </div>

                    <div class="mt-1 font-medium">
                        {{ $selectedReading
                            ->billing_period
                            ->format('M Y') }}
                    </div>
                </div>


                <div>
                    <div
                        class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                    >
                        Current Reading
                    </div>

                    <div class="mt-1 font-medium">
                        {{ number_format(
                            (float)
                            $selectedReading
                                ->reading_value,
                            4
                        ) }}
                    </div>
                </div>
            </div>


            @if ($selectedReading->bill)

                <div
                    class="mt-6 rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800"
                >
                    <div
                        class="grid gap-4 md:grid-cols-4"
                    >
                        <div>
                            <div
                                class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                            >
                                Bill
                            </div>

                            <div class="mt-1">
                                {{ $selectedReading
                                    ->bill
                                    ->bill_number }}
                            </div>
                        </div>


                        <div>
                            <div
                                class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                            >
                                Current Bill Total
                            </div>

                            <div class="mt-1">
                                KES
                                {{ number_format(
                                    (float)
                                    $selectedReading
                                        ->bill
                                        ->total_charges,
                                    2
                                ) }}
                            </div>
                        </div>


                        <div>
                            <div
                                class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                            >
                                Payment Allocations
                            </div>

                            <div class="mt-1">
                                {{ $selectedReading
                                    ->bill
                                    ->paymentAllocations
                                    ->count() }}
                            </div>
                        </div>


                        <div>
                            <div
                                class="text-xs font-medium uppercase tracking-wide text-zinc-500"
                            >
                                Amount Allocated
                            </div>

                            <div class="mt-1">
                                KES
                                {{ number_format(
                                    $allocatedAmount,
                                    2
                                ) }}
                            </div>
                        </div>
                    </div>


                    @if ($hasPaymentAllocations)
                        <div
                            class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            <div class="font-semibold">
                                This bill has payment allocations.
                            </div>

                            <div class="mt-2">
                                Currently allocated:
                                <strong>
                                    KES
                                    {{ number_format(
                                        $allocatedAmount,
                                        2
                                    ) }}
                                </strong>
                            </div>

                            <div class="mt-2">
                                You can still correct this reading.
                                The bill will be recalculated
                                automatically.
                            </div>

                            <div class="mt-2">
                                If the corrected bill becomes lower
                                than the amount already allocated,
                                the excess payment will become
                                unallocated customer credit.
                            </div>

                            <div class="mt-1">
                                If the corrected bill becomes higher,
                                existing allocations will remain
                                unchanged and the difference will
                                become outstanding.
                            </div>
                        </div>
                    @endif
                </div>

            @endif


            <form
                wire:submit="correctReading"
                class="mt-6 space-y-5"
            >
                <flux:input
                    wire:model="correctedValue"
                    label="Corrected Reading"
                    type="number"
                    step="0.0001"
                    min="0"
                    required
                />


                <flux:textarea
                    wire:model="reason"
                    label="Reason for Correction"
                    placeholder="Explain why this reading is being corrected..."
                    rows="4"
                    required
                />


                <div class="flex gap-3">
                    <flux:button
                        type="submit"
                        variant="primary"
                        wire:loading.attr="disabled"
                        wire:target="correctReading"
                    >
                        Correct Reading
                    </flux:button>

                    <flux:button
                        type="button"
                        variant="ghost"
                        wire:click="cancelCorrection"
                    >
                        Cancel
                    </flux:button>
                </div>
            </form>


            @if (
                $selectedReading
                    ->corrections
                    ->isNotEmpty()
            )
                <div class="mt-8">
                    <flux:heading size="md">
                        Correction History
                    </flux:heading>

                    <div
                        class="mt-4 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700"
                    >
                        <div class="overflow-x-auto">
                            <table
                                class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700"
                            >
                                <thead
                                    class="bg-zinc-50 dark:bg-zinc-800"
                                >
                                    <tr>
                                        <th
                                            class="px-4 py-3 text-left font-medium"
                                        >
                                            Date
                                        </th>

                                        <th
                                            class="px-4 py-3 text-left font-medium"
                                        >
                                            From
                                        </th>

                                        <th
                                            class="px-4 py-3 text-left font-medium"
                                        >
                                            To
                                        </th>

                                        <th
                                            class="px-4 py-3 text-left font-medium"
                                        >
                                            Reason
                                        </th>

                                        <th
                                            class="px-4 py-3 text-left font-medium"
                                        >
                                            Admin
                                        </th>
                                    </tr>
                                </thead>

                                <tbody
                                    class="divide-y divide-zinc-200 dark:divide-zinc-700"
                                >
                                    @foreach (
                                        $selectedReading
                                            ->corrections
                                            ->sortByDesc('created_at')
                                        as $correction
                                    )
                                        <tr>
                                            <td
                                                class="px-4 py-3"
                                            >
                                                {{ $correction
                                                    ->created_at
                                                    ->format(
                                                        'd M Y H:i'
                                                    ) }}
                                            </td>

                                            <td
                                                class="px-4 py-3"
                                            >
                                                {{ number_format(
                                                    (float)
                                                    $correction
                                                        ->previous_value,
                                                    4
                                                ) }}
                                            </td>

                                            <td
                                                class="px-4 py-3"
                                            >
                                                {{ number_format(
                                                    (float)
                                                    $correction
                                                        ->corrected_value,
                                                    4
                                                ) }}
                                            </td>

                                            <td
                                                class="px-4 py-3"
                                            >
                                                {{ $correction
                                                    ->reason }}
                                            </td>

                                            <td
                                                class="px-4 py-3"
                                            >
                                                {{ $correction
                                                    ->correctedBy
                                                    ?->name
                                                    ?? 'Unknown' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif

        </div>

    @else

        <div
            class="overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900"
        >
            <div class="border-b p-5 dark:border-zinc-700">
                <flux:heading size="lg">
                    Recent Meter Readings
                </flux:heading>

                <flux:text class="mt-1">
                    Select a submitted reading to inspect
                    and correct it.
                </flux:text>
            </div>


            <div class="overflow-x-auto">
                <table
                    class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700"
                >
                    <thead
                        class="bg-zinc-50 dark:bg-zinc-800"
                    >
                        <tr>
                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Period
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Customer
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Connection
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Meter
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Reading
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Bill
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Corrections
                            </th>

                            <th
                                class="px-4 py-3 text-right font-medium"
                            >
                            </th>
                        </tr>
                    </thead>

                    <tbody
                        class="divide-y divide-zinc-200 dark:divide-zinc-700"
                    >
                        @forelse ($readings as $reading)
                            <tr>
                                <td class="px-4 py-3">
                                    {{ $reading
                                        ->billing_period
                                        ->format('M Y') }}
                                </td>

                                <td class="px-4 py-3">
                                    {{ $reading
                                        ->meterInstallation
                                        ->connection
                                        ->customer
                                        ->name }}
                                </td>

                                <td class="px-4 py-3">
                                    {{ $reading
                                        ->meterInstallation
                                        ->connection
                                        ->connection_number }}
                                </td>

                                <td class="px-4 py-3">
                                    {{ $reading
                                        ->meterInstallation
                                        ->meter
                                        ->meter_number }}
                                </td>

                                <td class="px-4 py-3">
                                    {{ number_format(
                                        (float)
                                        $reading
                                            ->reading_value,
                                        4
                                    ) }}
                                </td>

                                <td class="px-4 py-3">
                                    @if ($reading->bill)
                                        KES
                                        {{ number_format(
                                            (float)
                                            $reading
                                                ->bill
                                                ->total_charges,
                                            2
                                        ) }}
                                    @else
                                        —
                                    @endif
                                </td>

                                <td class="px-4 py-3">
                                    {{ $reading
                                        ->corrections
                                        ->count() }}
                                </td>

                                <td
                                    class="px-4 py-3 text-right"
                                >
                                    <flux:button
                                        size="sm"
                                        wire:click="selectReading({{ $reading->id }})"
                                    >
                                        Review
                                    </flux:button>
                                </td>
                            </tr>

                        @empty

                            <tr>
                                <td
                                    colspan="8"
                                    class="px-4 py-8 text-center text-zinc-500"
                                >
                                    No meter readings found.
                                </td>
                            </tr>

                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

    @endif

</div>