<?php

use App\Queries\MeterReadings;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\MeterReading;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingReversalService;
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

    /** @return array<string, list<string>> */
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

    /** Opened from Bill texts on one reading: go back there once it is corrected. */
    #[\Livewire\Attributes\Locked]
    public bool $fromBillTexts = false;

    public function mount(): void
    {
        // ?reading=227 opens that reading's correction straight away (Bill texts' "Correct the reading" landed on a
        // filtered list that needed a second click).
        $reading = request()->query('reading');
        if (is_string($reading) && ctype_digit($reading) && MeterReading::query()->whereKey((int) $reading)->exists()) {
            $this->search = '#'.$reading;
            $this->selectReading((int) $reading);
            $this->fromBillTexts = request()->query('from') === 'bill-texts';
        }
    }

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

        // As read ("99.4"), not "99.4000".
        $this->correctedValue = \App\Support\Decimal::quantity((string) $reading->reading_value);
        // To the top of the reading chosen: on a phone it opened scrolled down into the bill's details.
        $this->js("document.getElementById('correct-reading')?.scrollIntoView({ block: 'start' })");

        $this->reason = '';

        $this->reversal = [];

        $this->reversalReason = '';

        $this->successMessage = '';

        $this->errorMessage = '';

        $this->resetValidation();
    }


    public function cancelCorrection(): void
    {
        $this->readingId = null;

        $this->correctedValue = '';

        $this->reason = '';

        $this->reversal = [];

        $this->reversalReason = '';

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
        // Below the reading before it is refused by the correction itself: said now, not after the confirmation.
        if ($reading !== null && $reading->reading_purpose === 'BILLING' && ($previous = $this->previousValue($reading)) !== null
            && \App\Support\Decimal::compare(\App\Support\Decimal::normalize(trim((string) $this->correctedValue), 4), $previous, 4) < 0) {
            $this->addError('correctedValue', 'This is below the previous reading, '.\App\Support\Decimal::quantity($previous).' m³: a meter only counts up. Check the dial, or correct the earlier reading first.');

            return;
        }
        // The same check as the reading form: a corrected 5000 for 19.88 went through with one click.
        if ($reading !== null && $reading->reading_purpose === 'BILLING' && ! $this->confirmHighUse && ($installation = $reading->meterInstallation) !== null) {
            $check = app(\App\Services\ConsumptionCheck::class);
            $months = (int) (\App\Models\Bill::query()->where('meter_reading_id', $reading->id)->value('months_covered') ?? 1);
            if (($why = $check->tooHigh($installation, (string) $this->correctedValue, $check->previousReading($installation, $reading->billing_period), $months, 'review again')) !== null) {
                $this->addError('confirmHighUse', $why);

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
     * @var list<array{bill_id: int, bill_number: string, month: string, before: string, after: string}>
     */
    #[\Livewire\Attributes\Locked]
    public array $billChanges = [];

    /** The billing reading before this one (what its bill's water used is counted from); null for a check reading. */
    private function previousValue(MeterReading $reading): ?string
    {
        if ($reading->reading_purpose !== 'BILLING' || $reading->meterInstallation === null) {
            return null;
        }
        $bill = \App\Models\Bill::query()->where('meter_reading_id', $reading->id)->first();

        return $bill !== null ? (string) $bill->previous_reading
            : app(\App\Services\ConsumptionCheck::class)->previousReading($reading->meterInstallation, $reading->billing_period);
    }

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
                // A plain reading as on the dial ("1e3" passed as numeric).
                'regex:/\A\d+(\.\d{1,4})?\z/',
            ],

            'reason' => [
                'required',
                'string',
                'max:1000',
            ],
        ], [
            'correctedValue.regex' => 'Enter the reading as the dial shows it, e.g. 1245.5 (at most 4 decimal places).',
        ]);
    }

    /**
     * What the correction changed and what the customer is told, said plainly (it used to say only that "its bill,
     * the following billing period's bill (if present), and affected payment allocations have been recalculated").
     */
    private function outcome(MeterReading $reading, string $before): string
    {
        $reading->refresh();
        $bills = collect($this->billChanges)->map(fn (array $change) => $change['bill_number'].' '.$change['month'].': KES '.\App\Support\Decimal::format($change['before']).' → '.\App\Support\Decimal::format($change['after']))->join('; ');
        $text = 'Reading corrected from '.$before.' to '.\App\Support\Decimal::quantity((string) $reading->reading_value).' m³.'.($bills !== '' ? ' '.$bills.'.' : '');
        $billIds = collect($this->billChanges)->pluck('bill_id')->filter()->all() ?: array_filter([\App\Models\Bill::query()->where('meter_reading_id', $reading->id)->value('id')]);
        $subjects = array_map(fn ($id) => 'bill:'.$id, $billIds);
        $corrected = \App\Models\SmsMessage::query()->where('kind', 'bill_issued')->where(fn ($q) => collect($subjects)->each(fn ($s) => $q->orWhere('subject', 'like', $s.':corrected:%')))
            ->where('updated_at', '>=', now()->subMinute())->latest('id')->first();
        $waiting = \App\Models\SmsMessage::query()->where('kind', 'bill_issued')->whereIn('subject', $subjects)->where('status', \App\Models\SmsMessage::HELD)->exists();

        return $text.' '.match (true) {
            $corrected !== null && $corrected->status === \App\Models\SmsMessage::HELD => 'A text with the corrected figures is waiting for your approval on Bill texts.',
            $corrected !== null => 'The customer is being sent the corrected figures.',
            $waiting => 'The bill text waiting on Bill texts now shows the corrected figures.',
            default => 'The customer has not been texted about this bill, so no corrected text is needed.',
        };
    }

    public function correctReading(
        MeterReadingCorrectionService $service
    ): void {
        $this->successMessage = '';

        $this->errorMessage = '';

        $validated = $this->validateCorrection();

        $reading = MeterReading::query()->findOrFail((int) $validated['readingId']);
        if ($this->reviewedValue !== '' && \App\Support\Decimal::compare((string) $reading->reading_value, $this->reviewedValue, 4) !== 0) {
            Flux::modal('confirm-correction')->close();
            $this->errorMessage = 'Someone else corrected this reading to '.\App\Support\Decimal::quantity((string) $reading->reading_value).' meanwhile. Nothing was changed: review it again.';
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

            $before = \App\Support\Decimal::quantity($this->reviewedValue !== '' ? $this->reviewedValue : (string) $reading->getOriginal('reading_value'));
            $this->successMessage = ($reading->reading_purpose ?? 'BILLING') === 'MONITORING'
                ? 'Check reading corrected from '.$before.' to '.\App\Support\Decimal::quantity((string) $validated['correctedValue']).' m³. No bill or payment changed.'
                : $this->outcome($reading, $before);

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


    public string $reversalReason = '';

    /**
     * What reversing would do, as shown on its confirmation (ReadingReversalService::preview()); empty until asked.
     *
     * @var array<string, mixed>
     */
    #[\Livewire\Attributes\Locked]
    public array $reversal = [];

    /** Work out what reversing the reading would do, and ask; or say why it cannot be reversed. */
    public function reviewReversal(ReadingReversalService $service): void
    {
        $this->successMessage = '';
        $this->errorMessage = '';
        $this->resetValidation();
        $this->reversal = [];
        $reading = $this->readingId === null ? null : MeterReading::query()->find($this->readingId);
        if ($reading === null) {
            $this->readingId = null;
            $this->errorMessage = 'This reading is no longer there: someone else may have reversed it.';

            return;
        }
        $preview = $service->preview($reading);
        if ($preview['refused'] !== null) {
            $this->errorMessage = 'This reading cannot be reversed. '.$preview['refused'];

            return;
        }
        $this->reversal = $preview;
        Flux::modal('confirm-reversal')->show();
    }

    public function reverseReading(ReadingReversalService $service): void
    {
        $this->successMessage = '';
        $this->errorMessage = '';
        // Said in the dialog, which stays open: only the reason is missing.
        $this->validate(['reversalReason' => ['required', 'string', 'min:'.ReadingReversalService::MIN_REASON, 'max:'.ReadingReversalService::MAX_REASON]],
            ['reversalReason.*' => 'Say why the reading is being reversed ('.ReadingReversalService::MIN_REASON.' to '.ReadingReversalService::MAX_REASON.' characters).']);
        $reading = $this->readingId === null ? null : MeterReading::query()->find($this->readingId);
        try {
            if ($reading === null || $this->reversal === []) {
                throw ValidationException::withMessages(['reversal' => 'This reading is no longer there: someone else may have reversed it. Nothing was changed.']);
            }
            $done = $service->reverse($reading, Auth::user(), $this->reversalReason, (string) $this->reversal['state']);
            $this->successMessage = 'Reading '.\App\Support\Decimal::quantity((string) $done->reading_value).' for '.$done->customer->name.' reversed.'
                .($done->bill_number === null ? ' It was a check reading, so no bill changed.' : ' '.$done->bill_number.' of KES '.\App\Support\Decimal::format((string) $done->total_charges).' was removed, and '.$done->billing_period->format('F Y').' can be read again.')
                .(\App\Support\Decimal::compare((string) $done->released_amount, '0') > 0 ? ' KES '.\App\Support\Decimal::format((string) $done->released_amount).' paid on it went back to the account.' : '')
                .($done->customer_texted ? ' The customer was already texted about this bill: tell them it no longer stands.' : '');
            $this->readingId = null;
            $this->fromBillTexts = false;
            $this->search = '';
            $this->resetPage();
        } catch (ValidationException $exception) {
            $this->errorMessage = (string) collect($exception->errors())->flatten()->first();
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->errorMessage = 'Unable to reverse the reading. Nothing was changed: please try again or contact support.';
        }
        $this->reversal = [];
        $this->reversalReason = '';
        Flux::modal('confirm-reversal')->close();
    }

    /** @return array<string, mixed> */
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
            'selectedReading' => $selected = $this->readingId === null ? null : $readings->forCorrection($this->readingId),
            'previousValue' => $selected !== null ? $this->previousValue($selected) : null,
            // The latest few, under the list: where a reading that is "missing" went.
            'reversals' => $selected !== null ? collect() : \App\Models\ReadingReversal::query()->with(['customer:id,name', 'connection:id,connection_number', 'reversedBy:id,name'])
                ->latest('id')->limit(10)->get()->makeHidden('snapshot'),
            'usualUse' => $selected?->bill !== null ? app(\App\Queries\BillTextInbox::class)->usualUse($selected->bill) : null,
            // Readings in a closed month cannot be corrected until the month is reopened.
            'closedMonths' => \App\Models\BillingPeriod::query()->where('status', 'CLOSED')->pluck('period')
                ->map(fn ($period) => \Carbon\CarbonImmutable::parse($period)->format('Y-m'))->all(),
        ];
    }
};

?>

<div class="space-y-8">

    <x-ui.page-header title="Reading corrections" description="Correct a submitted meter reading, or reverse one that should not have been recorded. The original and every change are kept." />


    @if ($successMessage)
        <x-ui.notice variant="success">{{ $successMessage }}
            @if ($fromBillTexts)
                <x-slot:actions><flux:button size="sm" :href="route('admin.messages.bills')" wire:navigate>Back to Bill texts</flux:button></x-slot:actions>
            @endif
        </x-ui.notice>
    @endif


    @if ($errorMessage)
        <x-ui.notice variant="error">{{ $errorMessage }}</x-ui.notice>
    @endif


    @error('customer')
        <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
    @enderror

    @if ($selectedReading)
        @php
            $installation = $selectedReading->meterInstallation;
            $allocatedAmount = $selectedReading->bill ? (string) $selectedReading->bill->paymentAllocations->sum('amount') : '0';
            $hasPaymentAllocations = $selectedReading->bill && $selectedReading->bill->paymentAllocations->isNotEmpty();
            $timezone = \App\Support\BusinessDate::timezone();
        @endphp

        @php
            $isBillingReading = ($selectedReading->reading_purpose ?? 'BILLING') === 'BILLING';
            $monthClosed = $isBillingReading && in_array($selectedReading->billing_period->format('Y-m'), $closedMonths, true);
            $usedNow = $previousValue !== null ? \App\Support\Decimal::subtract((string) $selectedReading->reading_value, $previousValue, 4) : null;
        @endphp
        <div id="correct-reading" class="scroll-mt-20 rounded-xl border border-zinc-200 bg-white p-6 shadow-sm">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <flux:heading level="2" size="lg">Correct reading</flux:heading>
                    <flux:text class="mt-1">{{ $installation->connection->customer->name }}</flux:text>
                    <flux:text class="mt-1">
                        Purpose: {{ ($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING' ? 'Check only' : 'Monthly bill' }}
                        · Read on {{ $selectedReading->reading_date->format('j M Y') }}
                        · Reading #{{ $selectedReading->id }}
                    </flux:text>
                    @if ($selectedReading->photo_path)
                        <a href="{{ route('readings.photo', $selectedReading) }}" target="_blank" rel="noopener" class="mt-3 inline-block">
                            <img src="{{ route('readings.photo', $selectedReading) }}" alt="Meter photo taken with reading #{{ $selectedReading->id }}" class="h-40 rounded-lg border object-cover">
                            <span class="mt-1 block text-xs underline">Photo taken with this reading — open full size</span>
                        </a>
                    @endif
                </div>
                <flux:button variant="ghost" wire:click="cancelCorrection">Cancel</flux:button>
            </div>

            <dl class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                <div><dt class="text-sm text-zinc-500">Connection</dt><dd class="mt-1 font-medium">{{ $installation->connection->connection_number }}</dd></div>
                <div><dt class="text-sm text-zinc-500">Meter</dt><dd class="mt-1 font-medium">{{ $installation->meter->meter_number }}</dd></div>
                <div><dt class="text-sm text-zinc-500">Billing period</dt><dd class="mt-1 font-medium">{{ $selectedReading->billing_period->format('M Y') }}</dd></div>
                <div><dt class="text-sm text-zinc-500">Current reading</dt><dd class="mt-1"><x-ui.meter-register size="sm" :value="$selectedReading->reading_value" /></dd></div>
                {{-- What decides whether a reading is wrong: where the meter was before, and the water that makes. --}}
                @if ($previousValue !== null)
                    <div><dt class="text-sm text-zinc-500">Previous reading</dt><dd class="mt-1 font-medium tabular-nums">{{ \App\Support\Decimal::quantity($previousValue) }} m³</dd></div>
                    <div><dt class="text-sm text-zinc-500">Water used</dt><dd class="mt-1"><span class="font-medium tabular-nums">{{ \App\Support\Decimal::quantity($usedNow) }} m³</span>
                        <span class="block text-xs text-zinc-500">{{ $usualUse !== null ? 'usually '.\App\Support\Decimal::quantity(number_format($usualUse, 2, '.', '')).' m³' : 'no earlier bills to compare with' }}</span></dd></div>
                @endif
            </dl>

            @if ($selectedReading->bill)
                <div class="mt-6 rounded-lg bg-surface-subtle p-4">
                    <dl class="grid gap-4 md:grid-cols-4">
                        <div>
                            <dt class="text-sm text-zinc-500">Bill</dt>
                            <dd class="mt-1"><a href="{{ route('admin.billing.accounts.show', ['customer' => $installation->connection->customer, 'tab' => 'bills']) }}" wire:navigate class="ba-touch-link underline" title="View bill in customer account">{{ $selectedReading->bill->bill_number }}</a></dd>
                        </div>
                        <div><dt class="text-sm text-zinc-500">Current bill total</dt><dd class="mt-1"><x-ui.money :amount="(string) $selectedReading->bill->total_charges" /></dd></div>
                        <div><dt class="text-sm text-zinc-500">Payment allocations</dt><dd class="mt-1">{{ $selectedReading->bill->paymentAllocations->count() }}</dd></div>
                        <div><dt class="text-sm text-zinc-500">Amount allocated</dt><dd class="mt-1"><x-ui.money :amount="$allocatedAmount" /></dd></div>
                    </dl>

                    @if ($hasPaymentAllocations)
                        <x-ui.notice variant="warning" class="mt-4">
                            <p class="font-semibold">This bill has <x-ui.money :amount="$allocatedAmount" /> of payments allocated to it.</p>
                            <p class="mt-2">You can still correct this reading; the bill is recalculated automatically.</p>
                            <p class="mt-2">If the corrected bill is lower, the money freed first pays the customer's other unpaid charges, oldest first; only what is left stays as credit.</p>
                            <p class="mt-1">If the corrected bill is higher, any credit the customer already has pays it first; the rest is owed.</p>
                        </x-ui.notice>
                    @endif
                </div>
            @endif

            @if ($monthClosed)
                {{-- Said when the reading opens: the form used to be filled in and confirmed before the refusal came. --}}
                <x-ui.notice variant="warning" class="mt-6">
                    <strong>{{ $selectedReading->billing_period->format('F Y') }} is closed, so this reading cannot be corrected.</strong>
                    Reopen the month on Billing run to correct it, or put the difference right with an account adjustment in an open month.
                    <x-slot:actions>
                        <flux:button size="sm" :href="route('admin.billing.run', ['month' => $selectedReading->billing_period->format('Y-m')])" wire:navigate>Open {{ $selectedReading->billing_period->format('F Y') }} on Billing run</flux:button>
                        <flux:button size="sm" variant="ghost" :href="route('admin.billing.accounts.show', ['customer' => $installation->connection->customer, 'tab' => 'adjustments'])" wire:navigate>Account adjustments</flux:button>
                    </x-slot:actions>
                </x-ui.notice>
            @elseif (($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING')
                <flux:text class="mt-6">Monitoring corrections update the reading and its correction history only. No bill is generated or recalculated.</flux:text>
            @elseif (! $selectedReading->bill)
                <flux:text class="mt-6">This billing reading has no bill to recalculate and cannot be corrected here.</flux:text>
            @endif

            @unless ($monthClosed)
            <form wire:submit="review" class="mt-6 space-y-5">
                <flux:input wire:model.live.debounce.150ms="correctedValue" label="Corrected reading (m³)" type="number" inputmode="decimal" step="0.0001" min="0" required />
                @error('confirmHighUse')
                    {{-- The reason the reading looks wrong, then the tick that says it was checked. --}}
                    <x-ui.notice variant="warning">
                        <p>{{ $message }}</p>
                        <flux:checkbox class="mt-2" wire:model="confirmHighUse" label="I have checked the reading" />
                    </x-ui.notice>
                @enderror

                @php
                    $currentValue = (float) $selectedReading->reading_value;
                    $newValue = preg_match('/\A\d+(\.\d{1,4})?\z/', trim((string) $correctedValue)) === 1 ? (float) $correctedValue : null;
                @endphp
                {{-- Both readings drawn like the meter's window and the same width, so the changed digits stand out. --}}
                <div class="space-y-2 rounded-lg border border-line bg-surface-subtle p-3 text-sm" aria-live="polite">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-zinc-600">Current</span>
                        <x-ui.meter-register :value="$selectedReading->reading_value" :align-with="$newValue !== null ? $correctedValue : null" />
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <span class="font-medium text-zinc-900">Corrected</span>
                        <x-ui.meter-register :value="$newValue !== null ? $correctedValue : null" :align-with="$selectedReading->reading_value" />
                    </div>
                    @if ($previousValue !== null && $newValue !== null)
                        @php
                            $usedAfter = \App\Support\Decimal::subtract(\App\Support\Decimal::normalize(trim((string) $correctedValue), 4), $previousValue, 4);
                        @endphp
                        @if (\App\Support\Decimal::compare($usedAfter, '0', 4) < 0)
                            <p class="text-xs font-medium text-red-700">Below the previous reading ({{ \App\Support\Decimal::quantity($previousValue) }} m³): a meter only counts up.</p>
                        @else
                            <p class="text-xs text-zinc-600">Water used would be <strong class="tabular-nums">{{ \App\Support\Decimal::quantity($usedAfter) }} m³</strong> (now {{ \App\Support\Decimal::quantity($usedNow) }} m³{{ $usualUse !== null ? ', usually '.\App\Support\Decimal::quantity(number_format($usualUse, 2, '.', '')) : '' }}).</p>
                        @endif
                    @elseif ($newValue !== null && $newValue < $currentValue)
                        <p class="text-xs font-medium text-red-700">Lower than the current reading.</p>
                    @endif
                </div>

                <flux:textarea wire:model="reason" label="Reason for correction" placeholder="Explain why this reading is being corrected..." rows="4" required />

                <div class="flex gap-3">
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="review">Review correction</flux:button>
                    <flux:button type="button" variant="ghost" wire:click="cancelCorrection">Cancel</flux:button>
                </div>
            </form>
            @endunless

            @unless ($monthClosed)
                {{-- Not another menu item: the same reading, for when no correct value exists. --}}
                <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-line pt-5">
                    <flux:text class="max-w-xl">Recorded by mistake, such as a demonstration, the wrong meter or the wrong month? Reverse it{{ $isBillingReading ? ' and its bill' : '' }} instead of correcting it.</flux:text>
                    <flux:button type="button" icon="arrow-uturn-left" wire:click="reviewReversal" wire:loading.attr="disabled" wire:target="reviewReversal">Reverse this reading</flux:button>
                </div>
            @endunless

            <x-ui.confirm name="confirm-reversal" title="Reverse this reading?" action="reverseReading" confirmLabel="Reverse reading" danger>
                @if ($reversal !== [])
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                        <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $installation->connection->customer->name }}</dd>
                        <dt class="text-zinc-500">Reading</dt><dd class="tabular-nums">{{ $reversal['value'] }} m³{{ $reversal['month'] !== null ? ' for '.$reversal['month'] : ' (check only)' }}</dd>
                        @if ($reversal['bill_number'] !== null)
                            <dt class="text-zinc-500">Bill removed</dt><dd>{{ $reversal['bill_number'] }}, <x-ui.money :amount="$reversal['total']" /></dd>
                        @endif
                    </dl>
                    @if ($reversal['bill_number'] === null)
                        <p>This is a check reading. No bill or payment changes.</p>
                    @else
                        <p>{{ $reversal['month'] }} will be unread again, so the right reading can be recorded.</p>
                        @if (\App\Support\Decimal::compare($reversal['paid'], '0') > 0)
                            <p><strong><x-ui.money :amount="$reversal['paid']" /> was paid on this bill.</strong> It goes to the customer's other unpaid charges, oldest first; what is left stays as credit.</p>
                        @endif
                        @if ($reversal['texted'])
                            <p class="font-medium text-amber-800">The customer has already been texted about this bill. No text is sent about the reversal: tell them yourself.</p>
                        @elseif ($reversal['waiting_texts'] > 0)
                            <p>The customer's text about this bill has not gone out, and will not be sent.</p>
                        @endif
                        @if ($reversal['lowered_estimates'] !== [])
                            <p>This reading had lowered the estimated bill for {{ implode(' and ', $reversal['lowered_estimates']) }}. That stays as it is: the next reading bills the difference.</p>
                        @endif
                    @endif
                    {{-- (A field, not the label shorthand: the dialog shows the error itself, and it would be said twice.) --}}
                    <flux:field>
                        <flux:label>Reason for reversing</flux:label>
                        <flux:textarea wire:model="reversalReason" placeholder="e.g. Recorded during a demonstration" rows="3" required />
                    </flux:field>
                @endif
            </x-ui.confirm>

            @php
                $isMonitoring = ($selectedReading->reading_purpose ?? 'BILLING') === 'MONITORING';
                $fmt = fn ($v) => is_numeric($v) ? \App\Support\Decimal::quantity((string) $v) : '—';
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
                        <div class="overflow-x-auto rounded-lg border border-line">
                        <table class="ba-table ba-table-stack w-full text-sm">
                            <caption class="sr-only">Bills this correction changes</caption>
                            <thead><tr><th scope="col">Bill</th><th scope="col" class="text-right">Now</th><th scope="col" class="text-right">After</th></tr></thead>
                            <tbody>
                                @foreach ($billChanges as $change)
                                    <tr>
                                        <td data-label="Bill">{{ $change['month'] }} <span class="text-xs text-zinc-500">{{ $change['bill_number'] }}</span></td>
                                        <td data-label="Now" class="text-right"><x-ui.money :amount="$change['before']" /></td>
                                        <td data-label="After" @class(['text-right font-semibold', 'text-amber-700' => \App\Support\Decimal::compare($change['after'], $change['before']) > 0, 'text-green-700' => \App\Support\Decimal::compare($change['after'], $change['before']) < 0])><x-ui.money :amount="$change['after']" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        </div>
                    @endif
                    @if ($selectedReading->is_estimated)
                        <p class="font-medium text-amber-800">This reading was an estimate. The corrected value is recorded as an actual reading.</p>
                    @endif
                    <p>Money freed by a lower bill first pays the customer's other unpaid charges, oldest first; only what is left stays as credit. A higher bill is first covered by any credit the customer already has. The old value is kept in the correction history.</p>
                @endif
            </x-ui.confirm>

            @if ($selectedReading->corrections->isNotEmpty())
                <div class="mt-8">
                    <flux:heading level="3" size="md">Correction history</flux:heading>
                    <div class="mt-4 overflow-x-auto rounded-lg border border-zinc-200">
                        <table class="ba-table ba-table-stack w-full text-sm">
                            <caption class="sr-only">Earlier corrections of this reading, newest first</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col" class="text-right">From</th>
                                    <th scope="col" class="text-right">To</th>
                                    <th scope="col">Reason</th>
                                    <th scope="col">Admin</th>
                                    <th scope="col">Affected bills</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($selectedReading->corrections->sortByDesc('created_at') as $correction)
                                    <tr wire:key="correction-{{ $correction->id }}">
                                        <td data-label="Date" class="whitespace-nowrap">{{ $correction->created_at->timezone($timezone)->format('j M Y H:i') }}</td>
                                        <td data-label="From" class="text-right tabular-nums">{{ \App\Support\Decimal::quantity((string) $correction->previous_value) }}</td>
                                        <td data-label="To" class="text-right tabular-nums">{{ \App\Support\Decimal::quantity((string) $correction->corrected_value) }}</td>
                                        <td data-label="Reason" class="!whitespace-normal">{{ $correction->reason }}</td>
                                        <td data-label="Admin">{{ $correction->correctedBy?->name ?? 'Unknown' }}</td>
                                        <td data-label="Affected bills" class="!whitespace-normal">
                                            @forelse ($correction->billRevisions as $revision)
                                                <div class="mb-2">
                                                    <div>{{ $revision->after['bill_number'] }}</div>
                                                    {{-- (One "KES a → b" range: the before and after totals read as a pair.) --}}
                                                    <div class="tabular-nums"><span data-money-value>KES {{ \App\Support\Decimal::format((string) $revision->before['total_charges']) }} → {{ \App\Support\Decimal::format((string) $revision->after['total_charges']) }}</span><span data-money-mask="KES"></span></div>
                                                    <div class="text-xs text-zinc-500">Water used: {{ \App\Support\Decimal::quantity((string) $revision->before['consumption']) }} → {{ \App\Support\Decimal::quantity((string) $revision->after['consumption']) }} m³</div>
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
            @endif
        </div>

    @else

        <div
            class="overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-sm"
        >
            <div class="border-b p-5">
                <flux:heading level="2" size="lg">
                    Meter readings
                </flux:heading>

                <flux:text class="mt-1">
                    Select a submitted reading to inspect and correct it. Newest recorded first.
                </flux:text>

                <x-ui.filter-bar id="reading-filters" class="mt-4" :active="(int) ($purposeFilter !== '') + (int) filled($readingDateFrom) + (int) filled($readingDateTo)">
                    <x-slot:search><flux:input wire:model.live.debounce.300ms="search" label="Search readings" icon="magnifying-glass" placeholder="Customer, meter or #reading" type="search" /></x-slot:search>
                    <flux:select wire:model.live="purposeFilter" label="Reading purpose">
                        <flux:select.option value="">All purposes</flux:select.option>
                        <flux:select.option value="BILLING">Monthly bill</flux:select.option>
                        <flux:select.option value="MONITORING">Check only (no bill)</flux:select.option>
                    </flux:select>
                    <flux:select wire:model.live="perPage" label="Per page">
                        <flux:select.option value="25">25</flux:select.option>
                        <flux:select.option value="50">50</flux:select.option>
                        <flux:select.option value="100">100</flux:select.option>
                    </flux:select>
                    <flux:input wire:model.live="readingDateFrom" type="date" label="Read from" />
                    <flux:input wire:model.live="readingDateTo" type="date" label="Read until" />
                    <div class="flex items-end">
                        <flux:button type="button" wire:click="clearFilters">Clear filters</flux:button>
                    </div>
                </x-ui.filter-bar>
                <flux:text class="mt-4" role="status" aria-live="polite">
                    @if ($readings->total() > 0) Showing {{ number_format($readings->firstItem()) }}–{{ number_format($readings->lastItem()) }} of {{ number_format($readings->total()) }} {{ \Illuminate\Support\Str::plural('reading', $readings->total()) }} @endif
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
                                    <span class="font-medium text-zinc-900">{{ $reading->reading_date->format('j M Y') }}</span>
                                    <small>Recorded {{ $reading->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') ?? 'unknown' }}</small>
                                </td>
                                <td data-label="Customer" class="!whitespace-normal">
                                    <span class="font-medium text-zinc-900">{{ $connection->customer->name }}</span>
                                    <small>{{ $connection->connection_number }} · meter {{ $reading->meterInstallation->meter->meter_number }}</small>
                                </td>
                                <td data-label="Reading (m³)" class="text-right">
                                    <span class="font-medium tabular-nums text-zinc-900">{{ \App\Support\Decimal::quantity((string) $reading->reading_value) }}</span>
                                    <small>{{ $isCheck ? 'Check only' : 'Monthly bill · '.$reading->billing_period->format('M Y') }}</small>
                                    @if ($reading->is_estimated)<flux:badge size="sm" color="amber" class="mt-1">Estimated</flux:badge>@endif
                                    @if (! $isCheck && in_array($reading->billing_period->format('Y-m'), $closedMonths, true))
                                        <flux:badge size="sm" color="zinc" class="mt-1" title="Reopen the month on Billing run to correct this reading">Month closed</flux:badge>
                                    @endif
                                </td>
                                <td data-label="Bill">
                                    @if ($reading->bill)
                                        <a href="{{ route('admin.billing.accounts.show', ['customer' => $connection->customer, 'tab' => 'bills']) }}" wire:navigate class="ba-touch-link font-medium text-accent underline-offset-2 hover:underline" title="View bill in customer account">{{ $reading->bill->bill_number }}</a>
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
                                <td colspan="5" class="p-0"><x-ui.empty title="No meter readings found.">Try a different search, purpose or date range.</x-ui.empty></td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t p-5">
                {{ $readings->links() }}
            </div>
        </div>

        @if ($reversals->isNotEmpty())
            <details class="rounded-xl border border-zinc-200 bg-white shadow-sm">
                <summary class="cursor-pointer p-5 text-sm font-medium text-zinc-900">Recently reversed readings</summary>
                <div class="overflow-x-auto border-t">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <caption class="sr-only">The latest reversed readings, newest first</caption>
                        <thead><tr><th scope="col">Reversed</th><th scope="col">Customer</th><th scope="col" class="text-right">Reading (m³)</th><th scope="col">Bill removed</th><th scope="col">Reason</th></tr></thead>
                        <tbody>
                            @foreach ($reversals as $reversed)
                                <tr wire:key="reversal-{{ $reversed->id }}">
                                    <td data-label="Reversed">{{ $reversed->reversed_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}<small>by {{ $reversed->reversedBy?->name ?? 'Unknown' }}</small></td>
                                    <td data-label="Customer" class="!whitespace-normal">{{ $reversed->customer?->name }}<small>{{ $reversed->connection?->connection_number }}</small></td>
                                    <td data-label="Reading (m³)" class="text-right"><span class="tabular-nums">{{ \App\Support\Decimal::quantity((string) $reversed->reading_value) }}</span><small>{{ $reversed->bill_number === null ? 'Check only' : $reversed->billing_period->format('M Y') }}</small></td>
                                    <td data-label="Bill removed">@if ($reversed->bill_number !== null){{ $reversed->bill_number }}<small><x-ui.money :amount="(string) $reversed->total_charges" /></small>@else<span class="text-zinc-500">No bill</span>@endif</td>
                                    <td data-label="Reason" class="!whitespace-normal">{{ $reversed->reason }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif

    @endif

</div>