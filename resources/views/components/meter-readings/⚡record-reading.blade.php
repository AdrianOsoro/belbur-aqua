<?php

use Illuminate\Support\Facades\Gate;
use App\Queries\BillingRun;
use App\Queries\MeterReadings;
use App\Support\BusinessDate;
use App\Queries\ConnectionSearch;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\Connection;
use App\Support\Decimal;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Illuminate\Support\Facades\Storage;
use App\Services\ReadingService;
use App\Services\ConsumptionCheck;
use App\Services\MeterRereadService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

new class extends Component
{
    use WithFileUploads, WithPagination;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null optional photo of the meter dial, kept with the reading as evidence */
    public $photo = null;

    public string $search = '';
    /** Set only on the server (selectConnection, mount), which allow agents active connections only. */
    #[Locked]
    public ?int $selectedConnectionId = null;
    #[Locked]
    public ?int $selectedInstallationId = null;
    public string $operationalContext = '';
    public string $notes = '';
    public string $currentReading = '';
    public string $billingPeriod = '';
    public string $readingDate = '';
    public ?string $successMessage = null;

    /** The last meter on the round was just read. */
    public bool $roundFinished = false;

    /** What was just done, shown above the search list once the meter's form has closed. */
    public ?string $listMessage = null;
    public string $readingPurpose = 'BILLING';

    /** The open "read again" job for the selected meter: this visit records a check reading, not a bill. */
    #[Locked]
    public ?int $rereadJobId = null;

    public ?string $rereadNote = null;
    public ?string $billNumber = null;
    public string $missedReason = '';

    /** Ticked to save a reading far above the meter's usual use (a 10× typo was billed with one tap). */
    public bool $confirmHighUse = false;

    /** The reading that tick is for: change the number and it is asked again. */
    #[Locked]
    public ?string $highUseAskedFor = null;

    /**
     * The last "did you mean 1245?" the screen showed for this meter ({typed, suggested}, set in the browser by the
     * live check): kept with what was saved, to see whether the question helps (App\Support\SwapPrompts).
     *
     * @var array<string, mixed>|null
     */
    public ?array $swapPrompt = null;
    /** After saving a reading, open the next meter on the walk list. */
    public bool $nextAfterSave = true;
    public string $missedNotes = '';
    /** @var array{form: list<mixed>, readingId: int, value: mixed, purpose: string, date: string}|array{} a same-day reading waiting to be confirmed */
    #[Locked]
    public array $pendingConfirmation = [];

    /** m³ a month above which a meter's first bill is checked before saving (no usual use to compare with yet). */
    public function mount(): void
    {
        $this->billingPeriod = \App\Support\ReadingRound::openMonth()->toDateString();
        $this->readingDate = \App\Support\BusinessDate::today()->toDateString();

        $query = request()->query();
        $connectionId = $query['connection'] ?? null;
        if (is_string($connectionId) && ctype_digit($connectionId)
            && filter_var($connectionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            // The same rule as selectConnection(), for a meter fitted now.
            $connection = app(ConnectionSearch::class)->forReading((int) $connectionId, Auth::user(), withActiveMeter: true);
            $this->selectedConnectionId = $connection?->id;
            $this->selectedInstallationId = $connection?->meterInstallations()->whereNull('removed_at')->value('id');
        }

        $readingDate = $this->queryDate($query['readingDate'] ?? null);
        if ($readingDate !== null) {
            $this->readingDate = $readingDate;
            $this->billingPeriod = \App\Support\ReadingRound::monthFor(Carbon::parse($readingDate))->toDateString();
        }

        $billingPeriod = $this->queryDate($query['billingPeriod'] ?? null);
        if ($billingPeriod !== null) {
            $this->billingPeriod = Carbon::parse($billingPeriod)->startOfMonth()->toDateString();
        }

        // Opened from its job: a meter to read again is a check here too, not a second bill. (Not from the billing run,
        // which names the month: that meter has no bill for it.)
        if ($this->selectedConnectionId !== null && $readingDate === null && $billingPeriod === null) {
            $this->readAgainIfAsked($this->selectedConnectionId);
        }

        $currentReading = $query['currentReading'] ?? null;
        if (is_string($currentReading)) {
            try {
                // Compare at the supplied precision so rounding cannot admit an out-of-range value.
                $scale = max(4, strlen(explode('.', $currentReading, 2)[1] ?? ''));
                if (Decimal::compare($currentReading, '0', $scale) >= 0
                    && Decimal::compare($currentReading, '99999999.9999', $scale) <= 0) {
                    $this->currentReading = $currentReading;
                }
            } catch (\InvalidArgumentException) {
                // Malformed query values are ignored rather than becoming form errors.
            }
        }

        // From the dashboard: open the first meter still to read.
        if ($this->selectedConnectionId === null && request()->boolean('start')) {
            $this->openNextAfter(null, $this->walkList());
        }
    }

    /** @return list<int> this month's meters still to read, in walk-list order */
    private function walkList(): array
    {
        return app(BillingRun::class)->walkListIds(\App\Support\ReadingRound::openMonth());
    }

    /**
     * Open the next meter on the walk list after $connectionId (or the first).
     *
     * @param  list<int>  $walk
     */
    private function openNextAfter(?int $connectionId, array $walk): bool
    {
        $index = $connectionId === null ? false : array_search($connectionId, $walk, true);
        // (After the last on the list, back to the first still unread: "All done" was said with 159 meters left
        // when the meter read was found by search and came last in walking order.)
        $next = $index === false ? ($walk[0] ?? null) : ($walk[$index + 1] ?? (array_values(array_filter($walk, fn ($id) => $id !== $connectionId))[0] ?? null));
        if ($next === null) {
            return false;
        }
        $this->selectConnection($next);

        return true;
    }

    private function queryDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }

    /**
     * The months a bill for the open round would cover for the chosen meter (more than one after missed months).
     * Also asked by the live "did you mean …?" check, only when it runs: renderless, so asking never redraws the form.
     */
    #[\Livewire\Attributes\Renderless]
    public function monthsThisBillCovers(): int
    {
        $connection = $this->selectedConnectionId !== null ? Connection::query()->find($this->selectedConnectionId) : null;

        return $connection !== null ? app(\App\Services\BillingService::class)->monthsCovered($connection, \App\Support\ReadingRound::openMonth()) : 1;
    }

    public function selectConnection(int $connectionId): void
    {
        $this->cancelConfirmation();
        $this->confirmHighUse = false;
        $this->swapPrompt = null;
        $this->photo = null;
        $this->successMessage = null;
        $this->roundFinished = false;
        $this->listMessage = null;
        $this->billNumber = null;
        // Agents open active connections only (ConnectionSearch::forReading): anything else is not found.
        $connection = app(ConnectionSearch::class)->forReading($connectionId, Auth::user());
        abort_if($connection === null, 404);
        $this->selectedConnectionId = $connectionId;
        $this->selectedInstallationId = $connection->meterInstallations()->whereNull('removed_at')->value('id');
        $this->currentReading = '';
        $this->operationalContext = '';
        $this->notes = '';
        $this->readAgainIfAsked($connectionId);
        // Back up to the form with the reading box ready: after saving at the bottom of a long page, the
        // next meter opened with the screen still scrolled down at the recent readings.
        $this->dispatch('reading-form-opened');
    }

    /** Sent back because its bill's reading looked wrong: read the dial again, as a check (no new bill). */
    private function readAgainIfAsked(int $connectionId): void
    {
        $reread = app(\App\Services\MeterRereadService::class)->openFor($connectionId);
        // The last meter was a check only because it was sent back: this one is billed as usual. (It stayed on
        // "check only", so the month's reading was saved and no bill was made.)
        if ($this->rereadJobId !== null) {
            $this->readingPurpose = 'BILLING';
        }
        $this->rereadJobId = $reread?->id;
        $this->rereadNote = $reread?->description;
        if ($reread !== null) {
            $this->readingPurpose = 'MONITORING';
            $this->readingDate = \App\Support\BusinessDate::today()->toDateString();
        }
    }

    public function clearSelection(): void
    {
        $this->cancelConfirmation();
        $this->confirmHighUse = false;
        $this->photo = null;
        $this->successMessage = null;
        $this->roundFinished = false;
        $this->billNumber = null;
        $this->selectedConnectionId = null;
        $this->selectedInstallationId = null;
        $this->currentReading = '';
        $this->operationalContext = '';
        $this->notes = '';
        if (! Gate::allows('manage') || $this->rereadJobId !== null) {
            $this->readingPurpose = 'BILLING';
        }
        $this->rereadJobId = null;
        $this->rereadNote = null;
    }

    public function recordReading(ReadingService $readingService): void
    {
        $this->pendingConfirmation = [];
        $this->saveReading($readingService);
    }

    public function confirmReading(ReadingService $readingService): void
    {
        if ($this->pendingConfirmation === []) {
            return;
        }
        if ($this->pendingConfirmation['form'] !== $this->readingForm()) {
            $this->cancelConfirmation();
            $this->addError('currentReading', 'The form has changed. Submit it again to review the confirmation.');
            return;
        }
        $this->saveReading($readingService, $this->pendingConfirmation['readingId']);
    }

    public function cancelConfirmation(): void
    {
        $this->pendingConfirmation = [];
        $this->resetValidation();
    }

    /** @return list<mixed> what the reading form holds, to tell whether it changed since it was confirmed */
    private function readingForm(): array
    {
        return [$this->selectedConnectionId, $this->selectedInstallationId, $this->readingPurpose, $this->billingPeriod, $this->readingDate, $this->currentReading, $this->operationalContext, $this->notes];
    }

    /**
     * A meter agent only records this month's billing reading, read today: one mis-tap must not save a
     * check-only reading (no bill) or bill the wrong month. Enforced here, whatever the browser sends.
     */
    private function applyAgentDefaults(): void
    {
        if (Gate::allows('manage')) {
            return;
        }
        // A meter sent back to read again: a check reading, read today (the bill already exists).
        if ($this->rereadJobId !== null) {
            $this->readingPurpose = 'MONITORING';
            $this->readingDate = \App\Support\BusinessDate::today()->toDateString();
            $this->operationalContext = '';

            return;
        }
        // The month being read now (early next month bills the previous month), the same as the billing run.
        $this->readingPurpose = 'BILLING';
        $this->billingPeriod = \App\Support\ReadingRound::openMonth()->toDateString();
        $this->readingDate = \App\Support\BusinessDate::today()->toDateString();
        $this->operationalContext = '';
    }

    private function saveReading(ReadingService $readingService, ?int $confirmedReadingId = null): void
    {
        $this->successMessage = null;
        $this->roundFinished = false;
        $this->billNumber = null;
        $this->resetValidation();
        $this->applyAgentDefaults();
        $this->validate([
            'selectedConnectionId' => ['required', 'integer'],
            'readingPurpose' => ['required', 'in:BILLING,MONITORING'],
            'currentReading' => ['required', 'numeric', 'min:0', 'max:99999999.9999'],
            'billingPeriod' => [$this->readingPurpose === 'BILLING' ? 'required' : 'nullable', 'date'],
            'readingDate' => ['required', 'date'],
            'operationalContext' => ['nullable', 'in:FINAL,VERIFICATION,INVESTIGATION'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['photo.max' => 'The photo must be smaller than 8 MB.', 'photo.image' => 'The photo must be a picture (JPG, PNG or WebP).'],
            ['currentReading' => 'meter reading', 'billingPeriod' => 'billing month', 'readingDate' => 'reading date', 'selectedConnectionId' => 'meter', 'readingPurpose' => 'reading type']);

        $connection = Connection::query()->with('meterInstallations')->findOrFail($this->selectedConnectionId);
        $installation = $connection->meterInstallations->firstWhere('id', $this->selectedInstallationId);
        if (! $installation) {
            $this->pendingConfirmation = [];
            $this->addError('currentReading', 'This connection does not have an active meter.');
            return;
        }

        // Far above this meter's usual use (or, on a new meter, above a ceiling per month): most likely a misread
        // or a typo. Saved only once someone has checked the dial and ticked the box (ConsumptionCheck).
        $this->confirmHighUse = $this->confirmHighUse && $this->highUseAskedFor === trim($this->currentReading);
        if ($this->readingPurpose === 'BILLING' && ! $this->confirmHighUse
            && ($why = app(ConsumptionCheck::class)->billingReading($installation, $this->currentReading, Carbon::parse($this->billingPeriod))) !== null) {
            $this->highUseAskedFor = trim($this->currentReading);
            $this->addError('confirmHighUse', $why);

            return;
        }

        $walk = $this->readingPurpose === 'BILLING' && $this->nextAfterSave ? $this->walkList() : [];

        // The agent cannot pick the month: normally the round's, but a replacement meter's first reading may be
        // for the month it went on (ReadingService::agentBillingMonth).
        if ($this->readingPurpose === 'BILLING' && ! Gate::allows('manage')) {
            $this->billingPeriod = $readingService->agentBillingMonth($installation, Carbon::parse($this->billingPeriod))->toDateString();
        }

        // Stored before saving so the reading row records it; removed again if the reading is refused.
        $photoPath = $this->photo ? \App\Support\Photos::store($this->photo, now()->format('Y/m')) : null;
        try {
            $bill = $readingService->record(
                $installation,
                Carbon::parse($this->readingPurpose === 'BILLING' ? $this->billingPeriod : $this->readingDate)->startOfMonth(),
                Carbon::parse($this->readingDate),
                $this->currentReading,
                Auth::user(),
                notes: $this->notes === '' ? null : $this->notes,
                readingPurpose: $this->readingPurpose,
                confirmedSameDayReadingId: $confirmedReadingId,
                operationalContext: $this->operationalContext === '' ? null : $this->operationalContext,
                expectedConnectionId: $this->selectedConnectionId,
                photoPath: $photoPath ?: null,
            );
            $photoPath = null;
            $this->photo = null;
            $this->confirmHighUse = false;
            if (is_array($this->swapPrompt)) {
                \App\Support\SwapPrompts::record((int) Auth::id(), $connection->id, $installation->id, 'online',
                    (string) ($this->swapPrompt['typed'] ?? ''), (string) ($this->swapPrompt['suggested'] ?? ''), $this->currentReading,
                    meterReadingId: $bill?->meter_reading_id);
                $this->swapPrompt = null;
            }
            if ($bill && ! Gate::allows('manage')) {
                // Meter agents never see customers' money: only that the bill was made.
                $this->successMessage = 'Reading saved and the '.$bill->billing_period->format('F Y').' bill issued.';
            } elseif ($bill) {
                $creditApplied = (string) $bill->paymentAllocations()->sum('amount');
                $outstanding = app(\App\Services\PaymentService::class)->outstanding($bill);
                $this->successMessage = 'Reading recorded and bill generated. '.$bill->billing_period->format('F Y')
                    .' · Bill '.$bill->bill_number.' · Charges: KES '.\App\Support\Decimal::format((string) $bill->total_charges)
                    .' · Credit applied: KES '.\App\Support\Decimal::format((string) $creditApplied)
                    .' · Outstanding: KES '.\App\Support\Decimal::format((string) $outstanding)
                    .' · Status: '.str_replace('_', ' ', $bill->status);
            } else {
                $this->successMessage = 'Monitoring reading saved. No bill was generated or changed.';
            }
            $this->dispatch('toast', message: $this->successMessage, type: 'success');
            $this->billNumber = $bill?->bill_number;
            $this->dispatch('reading-saved', connection: $connection->id); // the kept draft is no longer needed
            $this->pendingConfirmation = [];
            $savedValue = str_contains($this->currentReading, '.') ? rtrim(rtrim($this->currentReading, '0'), '.') : $this->currentReading;
            $savedUse = $bill !== null ? ' ('.\App\Support\Decimal::format((string) $bill->consumption, 1).' m³ used)' : '';
            $this->currentReading = '';
            // A meter read again: back to the list, saying the office will compare it with the bill.
            if ($this->rereadJobId !== null) {
                $name = $connection->customer?->name;
                $this->clearSelection();
                $this->listMessage = 'Saved the check reading for '.$name.'. The office will compare it with the bill.';
                $this->dispatch('toast', message: $this->listMessage, type: 'success');

                return;
            }
            // Walking the round: straight on to the next meter.
            $saved = $this->successMessage;
            $doneName = $connection->customer?->name;
            if ($walk !== [] && $this->openNextAfter($connection->id, $walk)) {
                // The figure saved, so a typo (1425 for 1245) can still be caught once the next meter is open.
                $this->successMessage = 'Saved '.$savedValue.' m³'.$savedUse.' for '.$doneName.'. Now showing the next meter on the list.';
                $this->billNumber = null;
                $this->dispatch('toast', message: 'Saved '.$savedValue.' m³'.$savedUse.' for '.$doneName.'. Next meter opened.', type: 'success');
            } elseif ($walk !== []) {
                // That was the last meter on the round: keep its bill on screen and say so.
                $this->successMessage = $saved.' All done: every meter on the list is read.';
                $this->roundFinished = true;
                $this->dispatch('toast', message: 'All done: every meter on the list is read.', type: 'success');
            } else {
                $this->successMessage = $saved;
            }
        } catch (ValidationException $e) {
            $this->pendingConfirmation = [];
            if (isset($e->errors()['sameDayConfirmation'])) {
                $existing = $installation->readings()->whereDate('reading_date', Carbon::parse($this->readingDate)->toDateString())->orderByDesc('id')->first();
                if ($existing) {
                    $this->pendingConfirmation = [
                        'form' => $this->readingForm(),
                        'readingId' => $existing->id,
                        'value' => $existing->reading_value,
                        'purpose' => $existing->reading_purpose,
                        'date' => $existing->reading_date->format('d M Y'),
                    ];
                    return;
                }
            }
            throw $e;
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->pendingConfirmation = [];
            $this->addError('currentReading', 'Unable to save the reading. Please try again. If the problem continues, contact support.');
        } finally {
            // The reading was not saved: drop the stored copy (the upload stays on the form for a retry).
            if ($photoPath) {
                Storage::disk('reading-photos')->delete($photoPath);
            }
        }
    }

    public function reportMissed(\App\Services\MissedReadingService $service): void
    {
        // An agent reports this month's round only (as when recording), whatever the browser sends.
        $this->applyAgentDefaults();
        $this->resetValidation();
        $this->validate([
            'missedReason' => ['required', 'in:'.implode(',', array_keys(\App\Models\MissedReading::REASONS))],
            'missedNotes' => ['nullable', 'string', 'max:1000'],
            'billingPeriod' => ['required', 'date'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['missedReason.required' => 'Choose why the meter could not be read.']);
        $installation = \App\Models\MeterInstallation::query()->whereKey($this->selectedInstallationId)->where('connection_id', $this->selectedConnectionId)->firstOrFail();
        $photoPath = $this->photo ? \App\Support\Photos::store($this->photo, now()->format('Y/m')) : null;
        try {
            $service->report($installation, Carbon::parse($this->billingPeriod), $this->missedReason, Auth::user(), $this->missedNotes, $photoPath);
            $photoPath = null;
            $this->photo = null;
        } finally {
            if ($photoPath) {
                Storage::disk('reading-photos')->delete($photoPath);
            }
        }
        $done = 'Reported '.($installation->connection->connection_number ?? 'the meter').' not read: '.\App\Models\MissedReading::label($this->missedReason).'.';
        $this->dispatch('toast', message: $done, type: 'success');
        $this->reset('missedReason', 'missedNotes');
        // Back to the walk list for the next meter, saying what was done (a toast is easy to miss outdoors).
        $this->clearSelection();
        $this->listMessage = $done;
    }

    /** @return array<string, mixed> */
    public function with(ConnectionSearch $search, MeterReadings $readings, BillingRun $billingRun, MeterRereadService $rereads): array
    {
        // Meter agents only see active service; administrators can also find non-active connections.
        $connections = $this->selectedConnectionId ? collect() : $search->find(
            $this->search,
            status: Gate::allows('manage') ? null : 'ACTIVE',
            limit: 10,
            with: ['customer', 'meterInstallations.meter'],
            matchMeters: true,
            requireTerm: true,
        );

        $selectedConnection = $this->selectedConnectionId
            ? Connection::query()->with(['customer', 'meterInstallations.meter'])->find($this->selectedConnectionId)
            : null;
        $activeInstallation = $selectedConnection?->meterInstallations->firstWhere('id', $this->selectedInstallationId);
        // For the live "used since last bill" check and the "last bill was estimated" notice (MeterReadings::billingBaseline).
        $baseline = $activeInstallation
            ? $readings->billingBaseline($activeInstallation, $this->billingPeriod !== '' ? Carbon::parse($this->billingPeriod) : null)
            : null;

        return [
            'missedReport' => $activeInstallation && $this->billingPeriod !== ''
                ? \App\Models\MissedReading::query()->with('reporter:id,name')->where('meter_installation_id', $activeInstallation->id)->whereDate('billing_period', Carbon::parse($this->billingPeriod)->startOfMonth()->toDateString())->first()
                : null,
            'connections' => $connections,
            // An agent searching for a disconnected customer used to see "No matching connections" and thought
            // the customer was missing: say it is disconnected instead.
            'inactiveMatches' => ! $this->selectedConnectionId && $connections->isEmpty() && ! Gate::allows('manage') && strlen(trim($this->search)) >= 2
                ? $search->find($this->search, status: null, limit: 3, with: ['customer'], matchMeters: true, requireTerm: true)->where('status', '!=', 'ACTIVE')
                : collect(),
            'selectedConnection' => $selectedConnection,
            'activeInstallation' => $activeInstallation,
            'previousReading' => $baseline['previous'] ?? null,
            'lastEstimate' => $baseline['last'] ?? null,
            'recentReadings' => $activeInstallation ? $readings->recent($activeInstallation) : collect(),
            'typicalUse' => $activeInstallation ? $readings->typicalConsumption($activeInstallation) : null,
            // The walk list: this month's meters still to read, in zone and connection order.
            'routeMonth' => \App\Support\ReadingRound::openMonth(),
            'rereads' => $selectedConnection === null && strlen(trim($this->search)) < 2
                ? $rereads->openInWalkOrder(50)
                : collect(),
            'stillToRead' => $selectedConnection === null && strlen(trim($this->search)) < 2
                ? $billingRun->missingReadings(\App\Support\ReadingRound::openMonth(), 15, 'routePage')
                : null,
        ];
    }
};
?>

<div class="space-y-8">

    <x-ui.page-header title="Record reading" description="Pick the next meter on the list below, or search for a customer, connection or meter." />

    {{-- No signal: carry on from the round kept on this phone, and send the readings when the signal is back
         (resources/js/offline-readings.js, OfflineReadingService). wire:ignore: Livewire never redraws it. --}}
    <div wire:ignore data-offline-panel
        x-data="belburOfflineReadings(@js(['user' => Auth::id(), 'csrf' => csrf_token(), 'roundUrl' => route('readings.offline.round'), 'storeUrl' => route('readings.offline.store')]))"
        class="space-y-4">

        {{-- Always: what the phone keeps and what is waiting to be sent. --}}
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-zinc-200 bg-white px-4 py-3 text-sm">
            <div class="min-w-0 space-y-0.5">
                <p x-show="round" x-cloak class="text-zinc-700">
                    <span class="font-medium">Kept on this phone:</span>
                    <span x-text="(round?.meters.length ?? 0) + ' meters for ' + (round?.round_label ?? '') + ', at ' + roundSavedAt()"></span>
                </p>
                <p x-show="!round" class="text-zinc-600">The meter list is kept on this phone the first time it opens with signal.</p>
                <p x-show="waiting.length" x-cloak class="font-medium text-amber-800" role="status">
                    <span x-text="waiting.length + (waiting.length === 1 ? ' reading waits' : ' readings wait') + ' to be sent'"></span><span x-show="sending"> · sending…</span>
                </p>
                <p x-show="signInNeeded" x-cloak class="font-medium text-red-800" role="alert">Sign in again to send the readings kept on this phone. They stay on the phone until then.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" x-show="waiting.length && online" x-cloak x-on:click="sync()" class="ba-tap-button min-h-9 rounded-lg border border-zinc-300 bg-white px-3 font-medium">Send now</button>
                <button type="button" x-show="queue.length" x-cloak x-on:click="showQueue = !showQueue" class="ba-tap-button min-h-9 rounded-lg border border-zinc-300 bg-white px-3 font-medium" x-text="showQueue ? 'Hide sent readings' : 'Readings from this phone'"></button>
                <button type="button" x-show="!active && round" x-cloak x-on:click="start()" class="ba-tap-button min-h-9 rounded-lg border border-amber-300 bg-amber-50 px-3 font-medium text-amber-900">No signal? Read on this phone</button>
                <button type="button" x-show="active" x-cloak x-on:click="stop()" class="ba-tap-button min-h-9 rounded-lg border border-zinc-300 bg-white px-3 font-medium">Back to the normal screen</button>
            </div>
        </div>

        {{-- The readings this phone sent, and what the server said: saved, or waiting for the office and why. --}}
        <ul x-show="showQueue" x-cloak class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white text-sm">
            <template x-for="item in queue" :key="item.uuid">
                <li class="px-4 py-3">
                    <div class="flex justify-between gap-3">
                        <span class="font-medium" x-text="item.customer_name + ' · ' + item.connection_number"></span>
                        <span class="tabular-nums" x-text="item.reading + ' m³'"></span>
                    </div>
                    <p class="text-zinc-600" x-text="{ waiting: 'Waiting to be sent', saved: 'Saved', held: item.message, refused: 'Not saved: ' + item.message }[item.status]"></p>
                </li>
            </template>
        </ul>

        {{-- Reading with no signal. --}}
        <section x-show="active" x-cloak aria-labelledby="offline-heading" class="space-y-4">
            <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <h2 id="offline-heading" class="font-semibold">Reading on this phone</h2>
                Each reading is kept here with the time it was taken and sent when there is signal. The office checks any that look wrong.
            </div>

            <template x-if="!meter">
                <div class="space-y-3">
                    <label class="block text-sm font-medium" for="offline-search">Search the kept list</label>
                    <input id="offline-search" type="search" x-model="search" placeholder="Name, number or meter" class="w-full rounded-lg border border-zinc-300 px-3 py-2" />
                    <p class="text-sm text-zinc-600" x-text="stillToRead.length + ' still to read, in walking order'"></p>
                    <ul class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white">
                        <template x-for="m in stillToRead.slice(0, 40)" :key="m.connection_id">
                            <li>
                                <button type="button" x-on:click="choose(m)" class="flex min-h-14 w-full flex-col items-start px-4 py-3 text-left hover:bg-surface-subtle">
                                    <span class="font-medium text-zinc-900" x-text="m.customer_name"></span>
                                    <span class="text-sm text-zinc-700" x-show="m.address" x-text="m.address"></span>
                                    <span class="text-sm text-zinc-500" x-text="(m.zone ? m.zone + ' · ' : '') + (m.meter_number ? 'Meter ' + m.meter_number : m.connection_number)"></span>
                                </button>
                            </li>
                        </template>
                    </ul>
                </div>
            </template>

            <template x-if="meter">
                <form x-on:submit.prevent="keep()" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-lg font-semibold" x-text="meter.customer_name"></p>
                            <p class="text-sm text-zinc-600" x-text="meter.connection_number + (meter.meter_number ? ' · Meter ' + meter.meter_number : '')"></p>
                            <p class="text-sm text-zinc-700" x-show="meter.address" x-text="meter.address"></p>
                            <p class="mt-1 text-sm">Previous billing reading: <span class="font-mono tabular-nums" x-text="Number(meter.previous_reading)"></span></p>
                        </div>
                        <button type="button" x-on:click="meter = null" class="ba-tap-button rounded-lg px-3 font-medium text-accent">Change</button>
                    </div>

                    <template x-if="meter.reread">
                        <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">This meter was sent back to be read again. Read it when there is signal, on the normal screen.</p>
                    </template>
                    <template x-if="!meter.reread">
                        <div class="space-y-4">
                            <div>
                                <label for="offline-reading" class="block text-sm font-medium">Meter reading (m³)</label>
                                <input id="offline-reading" data-offline-reading x-model="reading" inputmode="decimal" autocomplete="off" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 font-mono text-lg tabular-nums" />
                            </div>
                            <div>
                                <label for="offline-photo" class="block text-sm font-medium">Photo of the dial (optional)</label>
                                <input id="offline-photo" type="file" accept="image/*" capture="environment" x-on:change="takePhoto($event)" class="mt-1 block w-full text-sm" />
                                <p x-show="photoBusy" class="text-sm text-zinc-600" role="status">Getting the photo ready…</p>
                                <p x-show="photo && !photoBusy" class="text-sm text-green-800">Photo kept with the reading.</p>
                            </div>
                            <div>
                                <label for="offline-notes" class="block text-sm font-medium">Notes (optional)</label>
                                <textarea id="offline-notes" x-model="notes" rows="2" maxlength="1000" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2"></textarea>
                            </div>
                            <div x-show="likelySwap" class="space-y-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert" data-swap-prompt>
                                <p x-text="likelySwap?.message"></p>
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" x-on:click="useSwap()" class="ba-tap-button rounded-lg bg-white px-3 font-semibold ring-1 ring-amber-300">Use <span x-text="likelySwap?.reading"></span></button>
                                    <button type="button" x-on:click="keepTyped()" class="ba-tap-button rounded-lg bg-white px-3 ring-1 ring-amber-300">The dial says <span x-text="reading"></span></button>
                                </div>
                            </div>
                            <p x-show="problem && !likelySwap" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" role="alert" x-text="problem"></p>
                            <div x-show="highUse" class="space-y-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
                                <p x-text="highUse"></p>
                                <label class="flex items-center gap-2 font-medium"><input type="checkbox" x-model="checked" /> I have checked the reading</label>
                            </div>
                            <button type="submit" x-bind:disabled="photoBusy" class="ba-tap-button w-full rounded-lg bg-accent px-4 font-semibold text-white disabled:opacity-60">Keep reading on this phone</button>
                        </div>
                    </template>
                </form>
            </template>
        </section>
    </div>

    {{-- Hidden while reading on the phone (html.ba-offline-active): it needs the server for every tap. --}}
    <div data-online-only class="space-y-8">

    @error('customer')
        <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
    @enderror

    @if (! $activeInstallation)
        @error('currentReading')
            <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
        @enderror
    @endif

    @if (! $selectedConnection)
        @if ($listMessage)
            <x-ui.notice>{{ $listMessage }}</x-ui.notice>
        @endif

        <flux:input
            wire:model.live.debounce.300ms="search"
            label="Search"
            icon="magnifying-glass"
            placeholder="Name, number or meter"
        />
        {{-- On a slow field connection the old results stayed tappable with no sign a new search was running. --}}
        <div wire:loading.flex wire:target="search" class="items-center gap-2 text-sm text-zinc-600"><flux:icon.loading class="size-4" /> Searching…</div>

        @if (strlen(trim($search)) >= 2)

            {{-- The same row as the walk list below (name, address, meter), so two customers with one name can be told apart. --}}
            <div class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white" wire:loading.class="pointer-events-none opacity-60" wire:target="search">

                @forelse ($connections as $connection)
                    @php
                        $installation = $connection->meterInstallations->firstWhere('removed_at', null);
                    @endphp

                    <button
                        type="button"
                        wire:click="selectConnection({{ $connection->id }})"
                        class="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-surface-subtle"
                    >
                        <span class="min-w-0">
                            <span class="block font-medium text-zinc-900 wrap-anywhere max-sm:text-base">{{ $connection->customer->name }}</span>
                            @if ($address = \App\Models\Connection::usableAddress($connection->address))<span class="block text-sm text-zinc-700 wrap-anywhere">{{ $address }}</span>@endif
                            <span class="block text-sm text-zinc-600">{{ $connection->customer->customer_number }} · {{ $installation ? 'Meter '.$installation->meter->meter_number : $connection->connection_number }}</span>
                        </span>
                        <flux:icon name="chevron-right" class="size-5 shrink-0 text-zinc-400" />
                    </button>

                @empty

                    @if ($inactiveMatches->isNotEmpty())
                        {{-- Plain classes: ba-empty lives in admin.css, which the meter agent's layout does not load. --}}
                        <div class="px-4 py-4 text-sm">
                            <strong class="block text-zinc-900">Not on the reading round</strong>
                            <span class="text-zinc-700">{{ $inactiveMatches->map(fn ($c) => $c->customer->name.' ('.$c->connection_number.')')->join(', ') }}: {{ $inactiveMatches->count() === 1 ? 'this connection is' : 'these connections are' }} disconnected, so there is no meter to read. If water is flowing there, tell the office.</span>
                        </div>
                    @else
                        <div class="px-4 py-4 text-sm">
                            <strong class="block text-zinc-900">No matching connections</strong>
                            <span class="text-zinc-700">Try a different name, customer number, connection or meter.</span>
                        </div>
                    @endif

                @endforelse

            </div>

        @elseif ($stillToRead)

            @if ($rereads->isNotEmpty())
                {{-- Bills held because the reading looked wrong: read these again first. --}}
                <section aria-labelledby="reread-heading" class="space-y-3">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <flux:heading level="2" id="reread-heading" size="lg">Read again</flux:heading>
                        <flux:text>{{ $rereads->count() }} {{ Str::plural('meter', $rereads->count()) }} whose reading looked wrong</flux:text>
                    </div>
                    <ul class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-amber-200 bg-white">
                        @foreach ($rereads as $job)
                            <li>
                                <button type="button" wire:click="selectConnection({{ $job->connection_id }})" class="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-surface-subtle">
                                    <span class="min-w-0">
                                        <span class="block font-medium text-zinc-900 wrap-anywhere max-sm:text-base">{{ $job->customer?->name }}</span>
                                        @if ($address = \App\Models\Connection::usableAddress($job->connection?->address))<span class="block text-sm text-zinc-700 wrap-anywhere">{{ $address }}</span>@endif
                                        <span class="block text-sm text-zinc-500">{{ $job->title }}@if ($job->zone) · {{ $job->zone }}@endif</span>
                                    </span>
                                    <flux:icon name="chevron-right" class="size-5 shrink-0 text-zinc-400" />
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section aria-labelledby="route-heading" class="space-y-3">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <flux:heading level="2" id="route-heading" size="lg">Still to read for {{ $routeMonth->format('F') }}</flux:heading>
                    <flux:text>{{ number_format($stillToRead->total()) }} {{ Str::plural('meter', $stillToRead->total()) }}, in walking order by zone</flux:text>
                </div>
                @if ($stillToRead->isEmpty())
                    <x-ui.notice>Every meter has a reading for {{ $routeMonth->format('F') }}.</x-ui.notice>
                @else
                    <ul class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white">
                        @php($lastZone = false)
                        @foreach ($stillToRead as $stop)
                            @if ($stop->zone !== $lastZone)
                                {{-- A heading each time the zone changes, so the agent sees where one area ends. --}}
                                <li class="bg-surface-subtle px-4 py-1.5 text-xs font-semibold text-zinc-600" role="presentation">{{ $stop->zone ?: 'No zone' }}</li>
                                @php($lastZone = $stop->zone)
                            @endif
                            <li>
                                <button type="button" wire:click="selectConnection({{ $stop->id }})" class="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-surface-subtle">
                                    <span class="min-w-0">
                                        <span class="block font-medium text-zinc-900 wrap-anywhere max-sm:text-base">{{ $stop->customer_name }}</span>
                                        @if ($address = \App\Models\Connection::usableAddress($stop->address))<span class="block text-sm text-zinc-700 wrap-anywhere">{{ $address }}</span>@endif
                                        <span class="block text-sm text-zinc-500">{{ $stop->meter_number ? 'Meter '.$stop->meter_number : $stop->connection_number }}</span>
                                        @if ($stop->missed_reason)<span class="mt-0.5 inline-block rounded bg-amber-50 px-1.5 text-xs font-medium text-amber-800">Not read: {{ \App\Models\MissedReading::label($stop->missed_reason) }}</span>@endif
                                    </span>
                                    <flux:icon name="chevron-right" class="size-5 shrink-0 text-zinc-400" />
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    @if ($stillToRead->hasPages())
                        <div>{{ $stillToRead->links() }}</div>
                    @endif
                @endif
            </section>

        @endif

    @else

        <div class="rounded-xl border p-6 space-y-4">

            <div class="flex items-start justify-between">
                <div>
                    <flux:heading level="2" size="lg">
                        {{ $selectedConnection->customer->name }}
                    </flux:heading>

                    <flux:text>
                        {{ $selectedConnection->customer->customer_number }}
                    </flux:text>
                    @if ($address = \App\Models\Connection::usableAddress($selectedConnection->address))
                        <flux:text class="mt-1 font-medium text-zinc-800">{{ $address }}</flux:text>
                    @endif
                    @if ($selectedConnection->customer->phone)
                        {{-- One tap to ask the customer to open the gate or point out the meter. --}}
                        <a href="tel:{{ preg_replace('/[^0-9+]/', '', $selectedConnection->customer->phone) }}" class="mt-2 inline-flex min-h-11 items-center gap-2 rounded-lg border border-zinc-200 px-3 text-sm font-medium text-accent">
                            <flux:icon name="phone" variant="mini" class="size-4" /> Call {{ $selectedConnection->customer->phone }}
                        </a>
                    @endif
                </div>

                <flux:button
                    wire:click="clearSelection"
                    variant="ghost"
                    class="ba-tap-button"
                >
                    Change
                </flux:button>
            </div>

            {{-- Two columns on a phone too: one column pushed the reading box below the fold at every meter. --}}
            <div class="grid grid-cols-2 gap-x-4 gap-y-3">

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

                {{-- Its own row: nine rollers do not fit half a phone's width and ran off the card. --}}
                <div class="col-span-2">
                    <div class="text-sm text-zinc-500">
                        Previous billing reading
                    </div>

                    <div class="mt-1">
                        <x-ui.meter-register size="sm" :value="$previousReading" />
                    </div>
                </div>

            </div>

            @if (! $activeInstallation)

<x-ui.notice variant="warning">This connection has no meter fitted, so there is nothing to read. Tell the office.</x-ui.notice>

@else

<form wire:submit="recordReading" class="scroll-mt-4 space-y-5 pt-4" data-offline-connection="{{ $selectedConnectionId }}"
    x-data="{ photoBusy: false }"
    x-on:reading-form-opened.window="$nextTick(() => {
        $el.scrollIntoView({ block: 'start', behavior: 'smooth' });
        const box = $el.querySelector('[data-reading-input]');
        (box?.matches('input') ? box : box?.querySelector('input'))?.focus({ preventScroll: true });
    })">
    {{-- On a phone the card above scrolls away when the reading box opens: whose meter this is stays in view. --}}
    <p class="sticky top-0 z-10 -mx-1 truncate rounded-b-lg bg-white/95 px-1 py-2 text-sm sm:hidden" data-reading-for><span class="font-semibold text-zinc-900">{{ $selectedConnection->customer->name }}</span> <span class="text-zinc-600">Meter {{ $activeInstallation->meter?->meter_number }}</span></p>
    @if ($lastEstimate?->is_estimated)
        <div role="status" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
            <strong>The last bill ({{ $lastEstimate->billing_period->format('F Y') }}) was ESTIMATED</strong> at {{ $lastEstimate->reading_value }} ({{ $lastEstimate->estimate_basis }}).
            Read the meter carefully: this reading settles the estimate. If it is lower, the estimated bill is reduced automatically.
        </div>
    @endif

    @if ($successMessage)
        <x-ui.notice>
            {{ $successMessage }}
            @if ($billNumber && Gate::allows('manage'))
                <a class="ml-2 font-medium underline" href="{{ route('admin.billing.accounts.show', ['customer' => $selectedConnection->customer_id, 'tab' => 'bills']) }}" wire:navigate>View bill in customer account</a>
            @endif
            {{-- The round is done: the next step is the bills. --}}
            @if ($roundFinished && Gate::allows('manage'))
                <a class="ml-2 font-medium underline" href="{{ route('admin.messages.bills') }}" wire:navigate>Check and send the bills</a>
            @endif
        </x-ui.notice>
    @endif

    @if ($rereadNote)
        <x-ui.notice variant="warning"><strong>Read this meter again.</strong> {{ $rereadNote }}</x-ui.notice>
    @endif

    @cannot('manage')
        {{-- Agents always record this month's billing reading, read today (enforced on save). --}}
        {{-- (And how many months it covers: a meter not read since August got a two-month bill under "Monthly bill for October".) --}}
        @if ($rereadJobId)
        <flux:text>Check reading · read today, {{ \App\Support\BusinessDate::today()->format('j M') }} · no new bill</flux:text>
        @else
        <flux:text>Monthly bill for <strong>{{ \App\Support\ReadingRound::openMonth()->format('F Y') }}</strong>{{ ($covers = $this->monthsThisBillCovers()) > 1 ? ' · covers '.$covers.' months, since it was last billed' : '' }} · read today, {{ \App\Support\BusinessDate::today()->format('j M') }}</flux:text>
        @endif
    @else
    <flux:radio.group wire:model.live="readingPurpose" label="What is this reading for?" variant="segmented">
        <flux:radio value="BILLING" label="Monthly bill" />
        <flux:radio value="MONITORING" label="Check only (no bill)" />
    </flux:radio.group>
    <flux:text class="-mt-2">
        {{ $readingPurpose === 'BILLING' ? 'Saves the reading and creates the bill for the month below.' : 'Saves the reading for tracking. No bill is created or changed.' }}
    </flux:text>

    <div class="grid gap-4 sm:grid-cols-2">
        @if ($readingPurpose === 'BILLING')
            {{-- A list of months: the billing period is always the first day of the month. --}}
            <x-ui.month-select
                label="Billing month"
                :selected="substr($billingPeriod, 0, 7)"
                x-data
                x-bind:value="$wire.billingPeriod ? $wire.billingPeriod.slice(0, 7) : ''"
                x-on:change="$wire.billingPeriod = $event.target.value ? $event.target.value + '-01' : ''"
            />
        @endif

        <flux:input
            wire:model="readingDate"
            type="date"
            label="Date read"
        />
    </div>
    @endcannot
    <flux:error name="billingPeriod" />

    {{-- The typed reading is kept in this browser tab until it is saved: a session that expired over lunch made
         Save reload the page, and the number typed at the meter was lost. Restored if this meter opens empty again. --}}
    <div wire:key="reading-draft-{{ $selectedConnectionId }}"
        x-data="{
            key: 'belbur-reading-{{ $selectedConnectionId }}',
            {{-- (In methods: Alpine cannot run a try written straight in x-init, so nothing was restored.) --}}
            restore() { try { const kept = sessionStorage.getItem(this.key); if (kept && ! $wire.currentReading) { $wire.currentReading = kept } } catch (e) {} },
            keep(value) { try { sessionStorage.setItem(this.key, value) } catch (e) {} },
            forget(connection) { try { sessionStorage.removeItem('belbur-reading-' + connection) } catch (e) {} },
        }"
        x-init="restore()"
        x-on:input="if ($event.target.closest('[data-reading-input]')) keep($event.target.value)"
        x-on:reading-saved.window="forget($event.detail.connection)">
    <flux:input
        wire:model="currentReading"
        data-reading-input
        class:input="h-14! text-2xl! font-semibold tabular-nums"
        type="number"
        inputmode="decimal"
        step="0.0001"
        min="0"
        label="Meter reading (m³)"
        placeholder="Reading on the dial"
    />
    </div>

    {{-- The typed number drawn like the meter's window, under the last bill's and the same width, so each
         digit can be checked against the dial (a 10× typo was billed with one tap). $wire.currentReading is
         the box's own value, so a draft restored after an expired session shows here too. --}}
    <div class="space-y-1.5" x-data x-show="$wire.currentReading !== '' && $wire.currentReading !== null" x-cloak>
        @if ($previousReading !== null)
            <div class="flex items-center justify-between gap-3">
                <span class="whitespace-nowrap text-sm text-zinc-600">Last bill</span>
                <x-ui.meter-register :live="\Illuminate\Support\Js::from((string) $previousReading)" live-align-with="$wire.currentReading" />
            </div>
        @endif
        <div class="flex items-center justify-between gap-3">
            <span class="whitespace-nowrap text-sm font-medium text-zinc-900">This reading</span>
            <x-ui.meter-register live="$wire.currentReading" :live-align-with="\Illuminate\Support\Js::from($previousReading !== null ? (string) $previousReading : null)" />
        </div>
    </div>

    {{-- Live check while typing: water used since the last bill, and a warning for unlikely numbers.
         Advice only; the server still decides what can be saved. Keyed by meter and reading type: Alpine keeps an
         element's state, so without it the next meter was checked against the last one's numbers. --}}
    <div
        wire:key="live-check-{{ $selectedConnectionId }}-{{ $readingPurpose }}"
        x-data="{
            value: @js($currentReading),
            previous: {{ $previousReading !== null ? (float) $previousReading : 'null' }},
            typical: {{ $typicalUse !== null ? (float) $typicalUse : 'null' }},
            get used() { const v = parseFloat(this.value); return (isNaN(v) || this.previous === null) ? null : Math.round((v - this.previous) * 10000) / 10000; },
            {{-- Two neighbouring digits swapped? Asked of the shared rules (belbur-rules, WebAssembly), the same rule as
                 the nightly scan. Only a suggestion: the agent's figure stands unless they use the other. --}}
            {{-- (Months covered are asked of the server only when a check runs: worked out on every render, they cost a query each time.) --}}
            rule: { previous: @js($previousReading !== null ? (string) $previousReading : null), usual: @js($typicalUse !== null ? (string) $typicalUse : null), billing: @js($readingPurpose === 'BILLING'), months: null },
            swap: null,
            async askSwap() {
                this.swap = null;
                const rules = await (window.belburRulesReady ?? Promise.resolve(null));
                if (!rules || this.rule.previous === null || !/^[0-9]{1,8}(\.[0-9]{1,4})?$/.test(String(this.value ?? '').trim())) return;
                const typed = String(this.value).trim();
                if (this.rule.usual === null) return; // no usual use: nothing to measure a swap by
                if (this.rule.months === null) this.rule.months = this.rule.billing ? Number(await $wire.monthsThisBillCovers()) || 1 : 1;
                const check = rules.checkReading({ reading: typed, previous_reading: this.rule.previous, usual_use: this.rule.usual, months: this.rule.months });
                if (check.likely_swap && String(this.value).trim() === typed) {
                    this.swap = check.likely_swap;
                    $wire.swapPrompt = { typed, suggested: check.likely_swap.reading };
                }
            },
            useSwap() {
                const meant = this.swap.reading;
                $wire.currentReading = meant;
                this.value = meant;
                this.swap = null;
            },
        }"
        x-init="askSwap()"
        x-on:input.window="if ($event.target.closest('[data-reading-input]')) { value = $event.target.value; askSwap() }"
        x-show="used !== null"
        x-cloak
        aria-live="polite"
        class="-mt-2 space-y-2 text-sm"
    >
        <div class="flex justify-between rounded-lg bg-surface-subtle px-3 py-2">
            <span class="text-zinc-600">Water used since last bill</span>
            <strong class="tabular-nums text-zinc-900"><span x-text="used"></span> m³</strong>
        </div>
        <p x-show="used !== null && used < 0" class="rounded-lg bg-red-50 px-3 py-2 text-red-800">
            This is lower than the last reading ({{ $previousReading !== null ? \App\Support\Decimal::quantity((string) $previousReading) : '—' }}). Check the number, or report a replaced or faulty meter.
        </p>
        {{-- The same rule as on saving (at least 5 m³ and three times usual), and not while saving has asked already. --}}
        @unless ($errors->has('confirmHighUse'))
        <p x-show="used !== null && used >= 5 && typical !== null && typical > 0 && used > typical * 3" class="rounded-lg bg-amber-50 px-3 py-2 text-amber-900">
            That is more than three times this meter's usual <span x-text="Number(typical).toFixed(2)"></span> m³. Check the number before saving.
        </p>
        @endunless
        <p x-show="used === 0" class="rounded-lg bg-amber-50 px-3 py-2 text-amber-900">No water used since the last bill. Check the meter is working.</p>
        <div x-show="swap" class="space-y-2 rounded-lg bg-amber-50 px-3 py-2 text-amber-900" role="alert" data-swap-prompt>
            <p x-text="swap?.message"></p>
            <button type="button" x-on:click="useSwap()" class="ba-tap-button rounded-lg bg-white px-3 font-semibold ring-1 ring-amber-300">Use <span x-text="swap?.reading"></span></button>
        </div>
    </div>

    {{-- The photo is shrunk in the browser first (resources/js/app.js), so it uploads quickly over mobile data. --}}
    {{-- Keyed by meter: the browser kept the last file name in the field on the next meter, though nothing was attached. --}}
    {{-- photoBusy (on the form) covers the shrinking too, which takes a few seconds on a cheap phone: saving then
         stored the reading without its photo, and the late upload landed on the next meter's form. --}}
    <div class="space-y-2" x-data="{ failed: false }" x-ref="photoField" wire:key="photo-{{ $selectedConnectionId }}">
        <flux:input type="file" accept="image/*" capture="environment"
            :label="Gate::allows('manage') ? 'Photo of the meter (optional)' : 'Photo of the meter (recommended)'"
            :description="Gate::allows('manage') || ! config('sms.bill_review')
                ? 'Shows the dial clearly; kept with the reading in case it is questioned.'
                : 'Take one so the bill text goes straight to the customer.'"
            x-on:change="
                const file = $event.target.files[0];
                if (! file) return;
                const forMeter = $wire.selectedConnectionId;
                photoBusy = true; failed = false;
                let upload = file;
                try { upload = await window.belburShrinkPhoto(file); } catch (e) { upload = file; }
                if ($wire.selectedConnectionId !== forMeter) { photoBusy = false; return; }
                $wire.upload('photo', upload, () => { photoBusy = false }, () => { photoBusy = false; failed = true });
            " />
        {{-- Where the photo stands, said plainly: uploading, attached, or failed with a way to try again. --}}
        <p x-show="photoBusy" x-cloak role="status" class="flex items-center gap-2 rounded-lg bg-surface-muted px-3 py-2 text-sm font-medium text-zinc-700"><flux:icon.loading class="size-4" /> Uploading the photo…</p>
        <x-ui.notice variant="error" x-show="failed" x-cloak>
            The photo did not upload. Check the signal, then try again.
            <x-slot:actions>
                <button type="button" class="ba-tap-button rounded-lg border border-red-300 bg-white px-3 font-medium text-red-800" x-on:click="$refs.photoField.querySelector('input[type=file]').click()">Try again</button>
            </x-slot:actions>
        </x-ui.notice>
        @if ($photo && method_exists($photo, 'isPreviewable') && $photo->isPreviewable())
            <div x-show="! photoBusy && ! failed" class="flex items-center gap-3">
                <img src="{{ $photo->temporaryUrl() }}" alt="Meter photo to be saved" class="h-32 rounded-lg border object-cover" />
                <p role="status" class="flex items-center gap-1.5 text-sm font-medium text-green-800"><flux:icon.check-circle variant="mini" class="size-5" /> Photo attached</p>
            </div>
        @endif
    </div>

    {{-- Operational context applies to check-only readings, so it only shows for those
         (or if one is already chosen, so nothing is ever submitted unseen). --}}
    @if (Gate::allows('manage') && ($readingPurpose === 'MONITORING' || $operationalContext !== ''))
        <flux:select wire:model.live="operationalContext" label="Type of check">
            <flux:select.option value="">Ordinary check</flux:select.option>
            <flux:select.option value="FINAL">Final reading</flux:select.option>
            <flux:select.option value="VERIFICATION">Verification</flux:select.option>
            <flux:select.option value="INVESTIGATION">Investigation</flux:select.option>
        </flux:select>
    @endif
    @if ($operationalContext !== '')
        <flux:textarea wire:model="notes" rows="2" label="Reason (required)" />
    @else
        {{-- Folded away so Save sits right under the reading and photo; most meters need no note.
             Keyed by meter so it closes again on the next one; wire:ignore.self keeps it open across replies. --}}
        <details class="group" wire:key="notes-{{ $selectedConnectionId }}" wire:ignore.self @if ($notes !== '' || $errors->has('notes')) open @endif>
            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-zinc-700 [&::-webkit-details-marker]:hidden">Add a note (optional) <flux:icon.chevron-down variant="mini" class="size-4 text-zinc-400 group-open:rotate-180" /></summary>
            <flux:textarea wire:model="notes" rows="2" label="Notes (optional)" />
        </details>
    @endif

    @if ($pendingConfirmation)
        <div role="alert" class="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            <p>This meter already has a reading for {{ $pendingConfirmation['date'] }}.</p>
            <p>Latest reading: {{ $pendingConfirmation['value'] }} · {{ $pendingConfirmation['purpose'] === 'BILLING' ? 'Monthly bill' : 'Check only' }}.</p>
            <p>Do you want to record another reading? {{ $readingPurpose === 'BILLING' ? 'This will generate the monthly bill.' : 'No bill will be generated or changed.' }}</p>
            <flux:button type="button" wire:click="confirmReading" wire:loading.attr="disabled" variant="primary">Confirm and save</flux:button>
            <flux:button type="button" wire:click="cancelConfirmation" wire:loading.attr="disabled">Cancel</flux:button>
        </div>
    @endif

    @error('confirmHighUse')
        <div class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
            {{-- (The checkbox shows the message under itself: it was printed twice.) --}}
            <flux:checkbox wire:model="confirmHighUse" label="I have checked the reading" />
        </div>
    @enderror
    @if (! $pendingConfirmation && $readingPurpose === 'BILLING')
        <flux:checkbox wire:model="nextAfterSave" label="Then open the next meter on the list" />
    @endif

    @if (! $pendingConfirmation && ! $photo && $readingPurpose === 'BILLING' && ! Gate::allows('manage') && config('sms.bill_review'))
        {{-- Said again where the agent is about to save, not only under the photo field higher up. --}}
        <p x-show="! photoBusy" class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
            <flux:icon.camera variant="mini" class="mt-0.5 size-4 shrink-0" />
            <span>No photo yet: the customer's bill text will wait for the office to check this reading.</span>
        </p>
    @endif

    @if (! $pendingConfirmation)
    <flux:button
        type="submit"
        variant="primary"
        class="w-full sm:w-auto ba-tap-button"
        wire:loading.attr="disabled"
        x-bind:disabled="photoBusy"
    >
        <span x-show="photoBusy" x-cloak>Waiting for the photo…</span>
        <span wire:loading.remove wire:target="recordReading" x-show="! photoBusy">
            {{ $readingPurpose === 'BILLING' ? 'Save reading and create bill' : 'Save check reading' }}
        </span>

        <span wire:loading wire:target="recordReading">
            Saving…
        </span>
    </flux:button>
    @endif

</form>

{{-- Could not read: say why, so the office can estimate knowingly or send someone back. --}}
{{-- Kept open while a reason is being chosen or an error shows: it used to snap shut on the reply and hide the error. --}}
<details class="rounded-lg border border-zinc-200 p-4" @if ($missedReport || $missedReason !== '' || $missedNotes !== '' || $errors->hasAny(['missedReason', 'missedNotes'])) open @endif>
    <summary class="-m-2 flex min-h-11 cursor-pointer items-center p-2 font-medium text-zinc-800">Can't read this meter?</summary>
    <div class="mt-3 space-y-3">
        @if ($missedReport)
            <x-ui.notice variant="warning">
                Reported for {{ $missedReport->billing_period->format('F Y') }}: <strong>{{ \App\Models\MissedReading::label($missedReport->reason) }}</strong>
                @if ($missedReport->notes) · {{ $missedReport->notes }} @endif
                · by {{ $missedReport->reporter?->name }}. You can still record the reading if you get to it.
            </x-ui.notice>
        @endif
        <flux:select wire:model.live="missedReason" label="What stopped the reading?" placeholder="Choose a reason">
            @foreach (\App\Models\MissedReading::REASONS as $value => $label)
                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:input wire:model="missedNotes" label="Notes {{ $missedReason === 'OTHER' ? '(required)' : '(optional)' }}" placeholder="e.g. Meter under a parked lorry" />
        <flux:text class="text-xs">A photo chosen above is kept with the report.</flux:text>
        <flux:button wire:click="reportMissed" variant="filled" icon="exclamation-triangle">Report not read for {{ \Carbon\Carbon::parse($billingPeriod)->format('F Y') }}</flux:button>
    </div>
</details>

<div class="mt-6 space-y-3">
    <flux:heading level="2" size="lg">Recent readings</flux:heading>
    {{-- A stacked list, not a five-column table: it read sideways on a phone, and the agent's layout has no admin.css. --}}
    <ul class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white text-sm">
        @forelse ($recentReadings as $reading)
            <li wire:key="reading-{{ $reading->id }}" class="flex items-center justify-between gap-3 px-4 py-3">
                <div class="min-w-0">
                    <div class="font-medium text-zinc-900"><span class="tabular-nums">{{ $reading->reading_value }}</span> m³ <span class="font-normal text-zinc-600">· {{ $reading->reading_date->format('j M Y') }}</span></div>
                    <div class="text-zinc-600">
                        {{ $reading->reading_purpose === 'BILLING' ? 'Monthly bill · '.$reading->billing_period->format('M Y') : 'Check only' }}
                        @if ($reading->bill)
                            ·
                            @if (Gate::allows('manage'))
                                <a class="underline" href="{{ route('admin.billing.accounts.show', $selectedConnection->customer_id) }}" wire:navigate>{{ $reading->bill->bill_number }}</a>
                                {{-- Whether a customer has paid is money: the meter agent does not see it. --}}
                                <x-ui.status-badge :status="$reading->bill->status" />
                            @else
                                {{ $reading->bill->bill_number }}
                            @endif
                        @elseif ($reading->reading_purpose !== 'MONITORING')
                            · No bill linked
                        @endif
                    </div>
                </div>
                @if ($reading->photo_path)
                    <a class="inline-flex min-h-11 shrink-0 items-center gap-1 rounded-lg border border-zinc-200 px-3 font-medium text-accent" href="{{ route('readings.photo', $reading) }}" target="_blank" rel="noopener"><flux:icon name="photo" variant="mini" class="size-4" /> View photo</a>
                @endif
            </li>
        @empty
            <li class="px-4 py-3 text-zinc-600">No readings recorded yet.</li>
        @endforelse
    </ul>
</div>

@endif

        </div>

    @endif

    </div>

</div>