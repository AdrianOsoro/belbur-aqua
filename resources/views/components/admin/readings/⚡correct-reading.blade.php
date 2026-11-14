<?php

use App\Queries\MeterReadings;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\MeterReading;
use App\Services\MeterReadingCorrectionService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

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


    /** The reading's value when the confirmation was shown: another admin's correction meanwhile is not overwritten unseen. */
    #[\Livewire\Attributes\Locked]
    public string $reviewedValue = '';

    /** Ticked after checking a corrected reading far above the usual use. */
    public bool $confirmHighUse = false;

    public function updatedCorrectedValue(): void
    {
        $this->confirmHighUse = false; // the tick is for the value that was checked
    }

    /** Validate, then show what will change and ask for confirmation. */
    public function review(\App\Services\MeterReadingCorrectionService $service): void
    {
        $this->successMessage = '';
        $this->errorMessage = '';
        $this->validateCorrection();
        $reading = \App\Models\MeterReading::query()->find($this->readingId);
        // The same check as the reading form: a corrected 5000 for 19.88 went through with one click.
        if ($reading !== null && $reading->reading_purpose === 'BILLING' && ! $this->confirmHighUse && ($installation = $reading->meterInstallation) !== null) {
            $previous = (string) ($installation->readings()->where('reading_purpose', 'BILLING')->where('billing_period', '<', $reading->billing_period->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value') ?? $installation->initial_reading);
            $used = (float) $this->correctedValue - (float) $previous;
            $months = max(1, (int) (\App\Models\Bill::query()->where('meter_reading_id', $reading->id)->value('months_covered') ?? 1));
            $typical = app(\App\Queries\MeterReadings::class)->typicalConsumption($installation);
            $limit = $typical !== null && (float) $typical > 0 ? 3 * (float) $typical * $months : 30.0 * $months;
            if ($used >= 5 && $used > $limit) {
                $this->addError('confirmHighUse', 'That is '.\App\Support\Decimal::format((string) round($used, 2), 2).' m³ since the previous reading ('.\App\Support\Decimal::format($previous, 2)
                    .'), more than '.\App\Support\Decimal::format((string) round($limit, 2), 2).' m³ expected. Check the dial. If the number is right, tick "I have checked the reading" and review again.');

                return;
            }
        }
        $this->billChanges = $reading === null ? [] : $service->previewBills($reading, (string) $this->correctedValue);
        $this->reviewedValue = $reading === null ? '' : (string) $reading->reading_value;
        Flux::modal('confirm-correction')->show();
    }

    /**
     * Bills the correction would change, before and after, shown on the confirmation (display only).
     *
     * @var list<array{bill_number: string, month: string, before: string, after: string}>
     */
    #[\Livewire\Attributes\Locked]
    public array $billChanges = [];

    /** @return array<string, mixed> */
    private function validateCorrection(): array
    {
        return $this->validate([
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
    }

    public function correctReading(
        MeterReadingCorrectionService $service
    ): void {
        $this->successMessage = '';

        $this->errorMessage = '';

        $validated = $this->validateCorrection();

        $reading = MeterReading::query()
            ->findOrFail(
                $validated['readingId']
            );
        if ($this->reviewedValue !== '' && \App\Support\Decimal::compare((string) $reading->reading_value, $this->reviewedValue, 4) !== 0) {
            Flux::modal('confirm-correction')->close();
            $this->errorMessage = 'Someone else corrected this reading to '.\App\Support\Decimal::format((string) $reading->reading_value, 4).' meanwhile. Nothing was changed: review it again.';
            $this->reviewedValue = '';

            return;
        }

        try {
            $service->correct(
                reading: $reading,
                correctedValue:
                    (string)
                    $validated['correctedValue'],
                correctedBy: Auth::user(),
                reason: $validated['reason'],
                reviewedValue: $this->reviewedValue,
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
            // Business-rule failures are shown in the correction banner, not beside one field.
            $this->errorMessage = collect($exception->errors())->flatten()->first();
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->errorMessage = 'Unable to correct the reading. Please try again or contact support.';
        }

        // The outcome banner sits on the page, so close the dialog whether it worked or not.
        Flux::modal('confirm-correction')->close();
    }


    public function with(MeterReadings $readings): array
    {
        $filters = $this->only(['search', 'readingDateFrom', 'readingDateTo', 'purposeFilter', 'perPage']);

        return [
            'readings' => $readings->search(
                search: $this->search,
                purpose: $this->purposeFilter,
                from: $this->readingDateFrom,
                to: $this->readingDateTo,
                perPage: in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25,
                valid: ! Validator::make($filters, $this->filterRules())->fails(),
            ),
            'selectedReading' => $this->readingId === null ? null : $readings->forCorrection($this->readingId),
            // Readings in a closed month cannot be corrected until the month is reopened.
            'closedMonths' => \App\Models\BillingPeriod::query()->where('status', 'CLOSED')->pluck('period')
                ->map(fn ($period) => \Carbon\CarbonImmutable::parse($period)->format('Y-m'))->all(),
        ];
    }
};

?>

<div class="space-y-6">

    <x-ui.page-header title="Meter reading corrections" description="Correct submitted meter readings while preserving the original reading and correction history." />


    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif


    @if ($errorMessage)
        <x-ui.notice variant="error">{{ $errorMessage }}</x-ui.notice>
    @endif


    @error('customer')
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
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
                        Correct reading
                    </flux:heading>

                    <flux:text class="mt-1">
                        {{ $selectedReading
                            ->meterInstallation
                            ->connection
                            ->customer
                            ->name }}
                    </flux:text>

                    <flux:text class="mt-1">
                        Purpose: {{ ($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING' ? 'Check only' : 'Monthly bill' }}
                        · Read on {{ $selectedReading->reading_date->format('d M Y') }}
                        · Reading #{{ $selectedReading->id }}
                    </flux:text>
                    @if ($selectedReading->photo_path)
                        <a href="{{ route('readings.photo', $selectedReading) }}" target="_blank" rel="noopener" class="mt-3 inline-block">
                            <img src="{{ route('readings.photo', $selectedReading) }}" alt="Meter photo taken with reading #{{ $selectedReading->id }}" class="h-40 rounded-lg border object-cover" />
                            <span class="mt-1 block text-xs underline">Photo taken with this reading — open full size</span>
                        </a>
                    @endif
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
                        Billing period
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
                        Current reading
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
                                Current bill total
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
                                Payment allocations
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
                                Amount allocated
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
                                If the corrected bill is lower, the money freed first pays
                                the customer's other unpaid charges, oldest first; only what
                                is left stays as credit.
                            </div>

                            <div class="mt-1">
                                If the corrected bill is higher, any credit the customer
                                already has pays it first; the rest is owed.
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
                wire:submit="review"
                class="mt-6 space-y-5"
            >
                <flux:input
                    wire:model.live.debounce.150ms="correctedValue"
                    label="Corrected reading"
                    type="number"
                    step="0.0001"
                    min="0"
                    required
                />
                @error('confirmHighUse')
                    <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
                        <flux:checkbox wire:model="confirmHighUse" label="I have checked the reading" />
                    </div>
                @enderror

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
                    <span class="font-semibold {{ $newValue !== null && $newValue < $currentValue ? 'text-red-600' : 'text-teal-600' }}">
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
                        wire:target="review"
                    >
                        Review correction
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

            @php
                $isMonitoring = ($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING';
                $fmt = fn ($v) => is_numeric($v) ? \App\Support\Decimal::format((string) $v, 4) : '—';
            @endphp
            <x-ui.confirm name="confirm-correction" title="Correct this reading?" action="correctReading" confirmLabel="Correct reading">
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                    <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $selectedReading->meterInstallation?->connection?->customer?->name ?? '—' }}</dd>
                    <dt class="text-zinc-500">Reading</dt><dd><span class="tabular-nums">{{ $fmt($selectedReading->reading_value) }}</span> → <strong class="tabular-nums">{{ $fmt($correctedValue) }}</strong></dd>
                    <dt class="text-zinc-500">Reason</dt><dd>{{ $reason }}</dd>
                </dl>
                @if ($isMonitoring)
                    <p>This is a monitoring reading. No bill or payment changes.</p>
                @else
                    @if ($billChanges !== [])
                        <table class="w-full text-left">
                            <thead class="text-zinc-500"><tr><th class="py-1 font-normal">Bill</th><th class="py-1 text-right font-normal">Now</th><th class="py-1 text-right font-normal">After</th></tr></thead>
                            <tbody>
                                @foreach ($billChanges as $change)
                                    <tr>
                                        <td class="py-1">{{ $change['month'] }} <span class="text-xs text-zinc-500">{{ $change['bill_number'] }}</span></td>
                                        <td class="py-1 text-right"><x-ui.money :amount="$change['before']" /></td>
                                        <td @class(['py-1 text-right font-semibold', 'text-amber-700' => \App\Support\Decimal::compare($change['after'], $change['before']) > 0, 'text-green-700' => \App\Support\Decimal::compare($change['after'], $change['before']) < 0])><x-ui.money :amount="$change['after']" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                    @if ($selectedReading->is_estimated)
                        <p class="font-medium text-amber-800">This reading was an estimate. The corrected value is recorded as an actual reading.</p>
                    @endif
                    <p>Money freed by a lower bill first pays the customer's other unpaid charges, oldest first; only what is left stays as credit. A higher bill is first covered by any credit the customer already has. The old value is kept in the correction history.</p>
                @endif
            </x-ui.confirm>


            @if (
                $selectedReading
                    ->corrections
                    ->isNotEmpty()
            )
                <div class="mt-8">
                    <flux:heading size="md">
                        Correction history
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
                                        <th class="px-4 py-3 text-left font-medium">Affected bills</th>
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
                                                    ->timezone(\App\Support\BusinessDate::timezone())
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
                                                        <div>KES {{ \App\Support\Decimal::format((string) $revision->before['total_charges']) }} → {{ \App\Support\Decimal::format((string) $revision->after['total_charges']) }}</div>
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
                    Meter readings
                </flux:heading>

                <flux:text class="mt-1">
                    Select a submitted reading to inspect and correct it. Newest recorded first.
                </flux:text>

                <div class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <flux:input wire:model.live.debounce.300ms="search" label="Search readings" placeholder="Customer, connection, meter or #reading ID" type="search" />
                    <flux:select wire:model.live="purposeFilter" label="Reading purpose">
                        <flux:select.option value="">All purposes</flux:select.option>
                        <flux:select.option value="BILLING">Monthly bill</flux:select.option>
                        <flux:select.option value="MONITORING">Check only (no bill)</flux:select.option>
                    </flux:select>
                    <flux:select wire:model.live="perPage" label="Readings per page">
                        <flux:select.option value="25">25</flux:select.option>
                        <flux:select.option value="50">50</flux:select.option>
                        <flux:select.option value="100">100</flux:select.option>
                    </flux:select>
                    <flux:input wire:model.live="readingDateFrom" type="date" label="Reading date from" />
                    <flux:input wire:model.live="readingDateTo" type="date" label="Reading date to" />
                    <div class="flex items-end">
                        <flux:button type="button" wire:click="clearFilters">Clear filters</flux:button>
                    </div>
                </div>
                <flux:text class="mt-4" role="status" aria-live="polite">
                    Showing {{ $readings->firstItem() ?? 0 }}–{{ $readings->lastItem() ?? 0 }} of {{ number_format($readings->total()) }} readings
                </flux:text>
            </div>


            <div class="overflow-x-auto" wire:loading.class="opacity-50" wire:target="search,readingDateFrom,readingDateTo,purposeFilter,perPage">
                {{-- Four columns: when, whose meter, what was read, what it billed. --}}
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="sr-only">Submitted meter readings, newest first</caption>
                    <thead>
                        <tr>
                            <th scope="col">Reading date</th>
                            <th scope="col">Customer</th>
                            <th scope="col" class="text-right">Reading (m³)</th>
                            <th scope="col">Bill</th>
                            <th scope="col"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($readings as $reading)
                            @php
                                $connection = $reading->meterInstallation->connection;
                                $isCheck = ($reading->reading_purpose ?? 'BILLING') === 'MONITORING';
                            @endphp
                            <tr wire:key="reading-{{ $reading->id }}">
                                <td data-label="Reading date">
                                    <span class="font-medium text-zinc-900">{{ $reading->reading_date->format('d M Y') }}</span>
                                    <small>recorded {{ $reading->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('d M Y H:i') ?? 'unknown' }}</small>
                                </td>
                                <td data-label="Customer" class="!whitespace-normal">
                                    <span class="font-medium text-zinc-900">{{ $connection->customer->name }}</span>
                                    <small>{{ $connection->connection_number }} · meter {{ $reading->meterInstallation->meter->meter_number }}</small>
                                </td>
                                <td data-label="Reading (m³)" class="text-right">
                                    <span class="font-medium tabular-nums text-zinc-900">{{ \App\Support\Decimal::format((string) $reading->reading_value, 4) }}</span>
                                    <small>{{ $isCheck ? 'Check only' : 'Monthly bill · '.$reading->billing_period->format('M Y') }}</small>
                                    @if ($reading->is_estimated)<flux:badge size="sm" color="amber" class="mt-1">Estimated</flux:badge>@endif
                                    @if (! $isCheck && in_array($reading->billing_period->format('Y-m'), $closedMonths, true))
                                        <flux:badge size="sm" color="zinc" class="mt-1" title="Reopen the month on Billing run to correct this reading">Month closed</flux:badge>
                                    @endif
                                </td>
                                <td data-label="Bill">
                                    @if ($reading->bill)
                                        <a href="{{ route('admin.billing.accounts.show', ['customer' => $connection->customer, 'tab' => 'bills']) }}" wire:navigate class="ba-touch-link font-medium text-teal-700 underline-offset-2 hover:underline" title="View bill in customer account">{{ $reading->bill->bill_number }}</a>
                                        <small><x-ui.money :amount="(string) $reading->bill->total_charges" /></small>
                                    @else
                                        <span class="text-zinc-500">{{ $isCheck ? 'No bill (check only)' : 'No bill' }}</span>
                                    @endif
                                </td>
                                <td class="ba-table-actions">
                                    @if ($reading->corrections_count > 0)
                                        <flux:badge size="sm" color="amber">{{ $reading->corrections_count }} {{ Str::plural('correction', $reading->corrections_count) }}</flux:badge>
                                    @endif
                                    <flux:button size="sm" wire:click="selectReading({{ $reading->id }})">Review</flux:button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center text-zinc-500">No meter readings found.</td>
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