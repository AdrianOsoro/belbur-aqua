<?php

use App\Models\MeterReading;
use App\Services\MeterReadingCorrectionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';
    public string $readingDateFrom = '';
    public string $readingDateTo = '';
    public string $purposeFilter = '';
    public int $perPage = 25;

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'readingDateFrom', 'readingDateTo', 'purposeFilter', 'perPage'], true)) {
            $this->resetPage();
            $this->resetValidation();
            $this->validate($this->filterRules());
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'readingDateFrom', 'readingDateTo', 'purposeFilter', 'perPage');
        $this->resetValidation();
        $this->resetPage();
    }

    private function filterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:200'],
            'readingDateFrom' => ['nullable', 'date_format:Y-m-d'],
            'readingDateTo' => array_filter(['nullable', 'date_format:Y-m-d', $this->readingDateFrom !== '' ? 'after_or_equal:readingDateFrom' : null]),
            'purposeFilter' => ['nullable', 'in:BILLING,MONITORING'],
            'perPage' => ['required', 'integer', 'in:25,50,100'],
        ];
    }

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

            $this->successMessage = ($reading->reading_purpose ?? 'BILLING') === 'MONITORING'
                ? 'Monitoring reading corrected successfully. No bill or payment allocations were changed.'
                : 'Meter reading corrected successfully. Its bill, the following billing period’s bill (if present), and affected payment allocations have been recalculated. Bill changes are recorded in Correction History.';

            $this->reason = '';

            $reading->refresh();

            $this->correctedValue =
                (string)
                $reading->reading_value;

            $this->dispatch(
                'meter-reading-corrected'
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Illuminate\Database\QueryException $exception) {
            report($exception);
            $this->errorMessage = 'Unable to correct the reading. Please try again or contact support.';
        } catch (\RuntimeException $exception) {
            if ($exception::class !== \RuntimeException::class) {
                report($exception);
            }
            $this->errorMessage = $exception::class === \RuntimeException::class
                ? $exception->getMessage()
                : 'Unable to correct the reading. Please try again or contact support.';
        } catch (\Throwable $exception) {
            report($exception);
            $this->errorMessage = 'Unable to correct the reading. Please try again or contact support.';
        }
    }


    public function with(): array
    {
        $query = MeterReading::query()
            ->with(['meterInstallation.meter', 'meterInstallation.connection.customer', 'bill'])
            ->withCount('corrections');

        $filters = $this->only(['search', 'readingDateFrom', 'readingDateTo', 'purposeFilter', 'perPage']);
        if (Validator::make($filters, $this->filterRules())->fails()) {
            // Invalid dates must never reach PostgreSQL, even during a re-render.
            $query->whereRaw('1 = 0');
        } else {
            $search = trim($this->search);
            $id = ltrim($search, '#');
            $isReadingId = ctype_digit($id) && strlen($id) <= 18;
            if (str_starts_with($search, '#') && $isReadingId) {
                $query->whereKey((int) $id);
            } elseif ($search !== '') {
                $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(function ($query) use ($pattern, $id, $isReadingId) {
                    $query->whereHas('meterInstallation.connection.customer', function ($query) use ($pattern) {
                        $query->where('name', 'ilike', $pattern)->orWhere('customer_number', 'ilike', $pattern);
                    })
                    ->orWhereHas('meterInstallation.connection', fn ($query) => $query->where('connection_number', 'ilike', $pattern))
                    ->orWhereHas('meterInstallation.meter', fn ($query) => $query->where('meter_number', 'ilike', $pattern));
                    if ($isReadingId) {
                        $query->orWhereKey((int) $id);
                    }
                });
            }
            if ($this->purposeFilter !== '') {
                $query->where('reading_purpose', $this->purposeFilter);
            }
            if ($this->readingDateFrom !== '') {
                $query->where('reading_date', '>=', $this->readingDateFrom);
            }
            if ($this->readingDateTo !== '') {
                $query->where('reading_date', '<=', $this->readingDateTo);
            }
        }

        $readings = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25);

        $selectedReading = null;

        if ($this->readingId !== null) {
            $selectedReading =
                MeterReading::query()
                    ->with([
                        'meterInstallation.meter',
                        'meterInstallation.connection.customer',
                        'bill.paymentAllocations',
                        'corrections.correctedBy',
                        'corrections.billRevisions',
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


    @error('customer')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @else
        @if ($selectedReading?->meterInstallation?->connection?->customer?->migration_hold)
            <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                This customer is on migration hold. Customer-specific service and financial operations are unavailable. Migration holds cannot be released here.
            </div>
        @endif
    @enderror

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

                    <flux:text class="mt-1">
                        Purpose: {{ ($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING' ? 'Monitoring only' : 'Monthly billing' }}
                        · Read on {{ $selectedReading->reading_date->format('d M Y') }}
                        · Reading #{{ $selectedReading->id }}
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
                                <a
                                    href="{{ route('admin.billing.accounts.show', ['customer' => $selectedReading->meterInstallation->connection->customer]) }}"
                                    wire:navigate
                                    class="underline"
                                    title="View bill in customer account"
                                >
                                    {{ $selectedReading->bill->bill_number }}
                                </a>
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


            @if (($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING')
                <flux:text class="mt-6">
                    Monitoring corrections update the reading and its correction history only.
                    No bill is generated or recalculated.
                </flux:text>
            @elseif (! $selectedReading->bill)
                <flux:text class="mt-6">
                    This billing reading has no bill to recalculate and cannot be corrected here.
                </flux:text>
            @endif

            <form
                wire:submit="correctReading"
                class="mt-6 space-y-5"
            >
                <flux:input
                    wire:model.live.debounce.150ms="correctedValue"
                    label="Corrected Reading"
                    type="number"
                    step="0.0001"
                    min="0"
                    required
                />

                @php
                    $currentValue = (float) $selectedReading->reading_value;
                    $newValue = is_numeric($correctedValue) ? (float) $correctedValue : null;
                @endphp

                <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    <span class="text-zinc-500">Current:</span>
                    <span class="font-medium text-zinc-700 dark:text-zinc-200">
                        {{ number_format($currentValue, 4) }}
                    </span>
                    <span class="mx-2 text-zinc-400">→</span>
                    <span class="text-zinc-500">Corrected:</span>
                    <span class="font-semibold {{ $newValue !== null && $newValue < $currentValue ? 'text-red-600' : 'text-blue-600' }}">
                        {{ $newValue !== null ? number_format($newValue, 4) : '—' }}
                    </span>
                    @if ($newValue !== null && $newValue < $currentValue)
                        <span class="ml-2 text-xs text-red-600">(lower than current)</span>
                    @endif
                </div>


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
                                        <th class="px-4 py-3 text-left font-medium">Affected Bills</th>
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
                                            <td class="px-4 py-3">
                                                @forelse ($correction->billRevisions as $revision)
                                                    <div class="mb-2">
                                                        <div>{{ $revision->after['bill_number'] }}</div>
                                                        <div>KES {{ $revision->before['total_charges'] }} → {{ $revision->after['total_charges'] }}</div>
                                                        <div class="text-xs text-zinc-500">Consumption: {{ $revision->before['consumption'] }} → {{ $revision->after['consumption'] }} m³</div>
                                                    </div>
                                                @empty
                                                    <span class="text-zinc-500">No bill revisions recorded</span>
                                                @endforelse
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
                    Meter Readings
                </flux:heading>

                <flux:text class="mt-1">
                    Select a submitted reading to inspect and correct it. Newest recorded first.
                </flux:text>

                <div class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <flux:input wire:model.live.debounce.300ms="search" label="Search readings" placeholder="Customer, connection, meter or #reading ID" type="search" />
                    <flux:select wire:model.live="purposeFilter" label="Reading purpose">
                        <flux:select.option value="">All purposes</flux:select.option>
                        <flux:select.option value="BILLING">Monthly billing</flux:select.option>
                        <flux:select.option value="MONITORING">Monitoring only</flux:select.option>
                    </flux:select>
                    <flux:select wire:model.live="perPage" label="Readings per page">
                        <flux:select.option value="25">25</flux:select.option>
                        <flux:select.option value="50">50</flux:select.option>
                        <flux:select.option value="100">100</flux:select.option>
                    </flux:select>
                    <flux:input wire:model.live="readingDateFrom" type="date" label="Reading date from" />
                    <flux:input wire:model.live="readingDateTo" type="date" label="Reading date to" />
                    <div class="flex items-end">
                        <flux:button type="button" wire:click="clearFilters">Clear Filters</flux:button>
                    </div>
                </div>
                <flux:text class="mt-4" role="status" aria-live="polite">
                    Showing {{ $readings->firstItem() ?? 0 }}–{{ $readings->lastItem() ?? 0 }} of {{ number_format($readings->total()) }} readings
                </flux:text>
            </div>


            <div class="overflow-x-auto" wire:loading.class="opacity-50" wire:target="search,readingDateFrom,readingDateTo,purposeFilter,perPage">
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
                                Reading Date
                            </th>
                            <th class="px-4 py-3 text-left font-medium">
                                Recorded At
                            </th>

                            <th
                                class="px-4 py-3 text-left font-medium"
                            >
                                Purpose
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
                            <tr wire:key="reading-{{ $reading->id }}">
                                <td class="px-4 py-3">
                                    {{ $reading->reading_date->format('d M Y') }}
                                    <div class="text-xs text-zinc-500">#{{ $reading->id }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    {{ $reading->created_at?->format('d M Y H:i') ?? 'Unknown' }}
                                </td>

                                <td class="px-4 py-3">
                                    {{ ($reading->reading_purpose ?? 'BILLING') === 'MONITORING' ? 'Monitoring only' : 'Monthly billing' }}
                                    @if (($reading->reading_purpose ?? 'BILLING') === 'BILLING')
                                        <div class="text-xs text-zinc-500">{{ $reading->billing_period->format('M Y') }}</div>
                                    @endif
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
                                        <a
                                            href="{{ route('admin.billing.accounts.show', ['customer' => $reading->meterInstallation->connection->customer]) }}"
                                            wire:navigate
                                            class="block underline"
                                            title="View bill in customer account"
                                        >
                                            {{ $reading->bill->bill_number }}
                                        </a>
                                        KES
                                        {{ number_format(
                                            (float)
                                            $reading
                                                ->bill
                                                ->total_charges,
                                            2
                                        ) }}
                                    @else
                                        {{ ($reading->reading_purpose ?? 'BILLING') === 'MONITORING' ? 'No bill (monitoring)' : 'No bill' }}
                                    @endif
                                </td>

                                <td class="px-4 py-3">
                                    {{ $reading->corrections_count }}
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
                                    colspan="10"
                                    class="px-4 py-8 text-center text-zinc-500"
                                >
                                    No meter readings found.
                                </td>
                            </tr>

                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t p-5 dark:border-zinc-700">
                {{ $readings->links() }}
            </div>
        </div>

    @endif

</div>