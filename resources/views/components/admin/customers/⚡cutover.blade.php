<?php

use App\Models\Customer;
use App\Models\CutoverEvent;
use App\Models\MeterInstallation;
use App\Queries\CutoverChecklist;
use App\Services\CutoverService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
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

    /** pending: customers with steps left; attention: those that need a decision; all. */
    #[Url]
    public string $show = 'pending';

    public string $search = '';

    /** Reconciliation source noted on every confirmed balance, e.g. "LIVE workbook, 31 Oct 2026". */
    public string $balanceSource = '';

    public string $balanceAsOf = '';

    /** @var array<int|string, string> keyed by meter installation id */
    public array $openingReadings = [];

    /** @var array<int|string, string> keyed by meter installation id */
    public array $readingReasons = [];

    /** @var array<int|string, string> keyed by customer id; negative = credit */
    public array $openingBalances = [];

    /** @var array<int, string> why a confirmed balance differs from the spreadsheet, by customer id */
    public array $balanceReasons = [];

    /** The spreadsheet's arrears total as the administrator has it, checked against the imported total. */
    public string $expectedTotal = '';

    /** @var array<int|string, list<string>> why steps failed in the last bulk confirmation, by customer id */
    #[Locked]
    public array $batchFailures = [];

    public function mount(): void
    {
        $this->balanceAsOf = BusinessDate::today()->toDateString();
        // The note the last balance was confirmed with: after a reload, confirming one more customer asked for it
        // again, and the refusal showed at the top of the page while the administrator looked at the row.
        $last = (string) CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)->latest('id')->value('reason');
        $this->balanceSource = trim(\Illuminate\Support\Str::before($last, ' — differs from the spreadsheet'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage('cutoverPage');
    }

    public function updatedShow(): void
    {
        if (! in_array($this->show, CutoverChecklist::SHOW, true)) {
            $this->show = 'pending';
        }
        $this->resetPage('cutoverPage');
    }

    /** The meter whose opening-reading error is shown on its own row (not on every verified row). */
    public ?int $errorInstallationId = null;

    /** @param  string|null  $seen  for a correction, the verified reading the page showed */
    public function verifyReading(int $installationId, ?string $seen = null, bool $firstVerify = false): void
    {
        $this->resetValidation();
        $this->errorInstallationId = $installationId;
        $installation = MeterInstallation::query()->whereNull('removed_at')
            ->whereHas('connection.customer', fn ($query) => $query->whereNotNull('legacy_customer_id'))->findOrFail($installationId);
        try {
            $event = app(CutoverService::class)->verifyOpeningReading($installation, (string) ($this->openingReadings[$installationId] ?? ''), Auth::user(), $this->readingReasons[$installationId] ?? null, $seen, $firstVerify);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // (Also as a toast: when the other admin's verify finished the customer, the row left the list and the
            // refusal had nowhere to show; the admin thought their reading was saved.)
            $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first(), type: 'error');
            throw $e;
        }
        unset($this->batchFailures[$installation->connection->customer_id]);
        // (The correction box closes once saved: it stayed open with the value and reason.)
        unset($this->readingReasons[$installationId]);
        $this->dispatch('reading-saved', id: $installationId);
        $this->dispatch('toast', message: $seen !== null ? 'Opening reading corrected to '.$event->confirmed_value.'.' : 'Opening reading verified.', type: 'success');
    }

    /**
     * A meter to add to an imported customer the import left without one, prefilled from the import file.
     *
     * @var array<int|string, array{meter: string, reading: string, read_on: string}>
     */
    public array $newMeters = [];

    public ?int $meterRow = null;

    /**
     * Adds the connection and meter the import could not (CutoverChecklist::withoutMeter()), dated as the Sheet has
     * it: on the customer page a connection from last year was refused as long ago, and the reading typed here is
     * its starting reading, so there is nothing left to verify.
     */
    public function addMeter(int $customerId, CutoverChecklist $checklist): void
    {
        $this->resetValidation();
        $this->meterRow = $customerId;
        $info = $checklist->withoutMeter()[$customerId] ?? null;
        if ($info === null) {
            $this->dispatch('toast', message: 'This customer has a connection now: nothing to add.', type: 'success');

            return;
        }
        $typed = $this->newMeters[$customerId] ?? [];
        $values = validator(['meterNumber' => trim((string) ($typed['meter'] ?? '')), 'initialReading' => trim((string) ($typed['reading'] ?? '')), 'readOn' => (string) ($typed['read_on'] ?? '')], [
            'meterNumber' => ['required', 'string', 'max:50', 'regex:/[1-9A-Za-z]/', \App\Models\Meter::installableRule()],
            'initialReading' => ['required', 'numeric', 'min:0'],
            'readOn' => ['required', 'date', 'before_or_equal:'.BusinessDate::today()->toDateString()],
        ], [
            'meterNumber.regex' => 'Enter the meter\'s real number, not a placeholder such as 00.',
            'meterNumber.unique' => 'That meter is already fitted on another connection: check the number, or remove it there first.',
            'readOn.before_or_equal' => 'The reading date cannot be in the future.',
        ], ['meterNumber' => 'meter number', 'initialReading' => 'opening reading', 'readOn' => 'date read'])->validate();
        $readOn = Carbon::parse($values['readOn'])->toDateString();
        // Connected when the Sheet says, but never after its first reading.
        $connectedAt = $info['connected_at'] !== '' && $info['connected_at'] <= $readOn ? $info['connected_at'] : $readOn;

        try {
            app(\App\Services\CustomerConnectionLifecycleService::class)->createConnectionWithMeter($customerId, [
                'connectedAt' => $connectedAt, 'zone' => $info['zone'] !== '' ? $info['zone'] : null, 'address' => null,
                'meterNumber' => $values['meterNumber'], 'initialReading' => $values['initialReading'], 'initialReadingOn' => $readOn,
            ], Auth::user(), historical: true);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['newMeter' => (string) collect($e->errors())->flatten()->first()]);
        }
        unset($this->newMeters[$customerId]);
        $this->meterRow = null;
        $this->dispatch('toast', message: 'Meter '.$values['meterNumber'].' added, with opening reading '.$values['initialReading'].'.', type: 'success');
    }

    /** @var array<int, string> per customer: the hand adjustment that is the opening balance (its id), or 'none' */
    public array $handChoice = [];

    public ?int $askNotOpening = null;

    public ?int $refusedRow = null;

    /** The go-live source note and balance date, as every balance confirmation needs them. */
    private function validateBalanceDate(): void
    {
        $this->validate([
            'balanceSource' => ['required', 'string', 'max:500'],
            'balanceAsOf' => ['bail', 'required', 'date', 'before_or_equal:'.BusinessDate::today()->toDateString(), function (string $attribute, mixed $value, \Closure $fail): void {
                // (Checked here, where the date is: refused later under another field, nothing showed on the page.)
                if (app(\App\Services\BillingPeriodService::class)->isClosed(Carbon::parse((string) $value))) {
                    $fail(Carbon::parse((string) $value)->format('F Y').' is closed: date the opening balances in an open month.');
                } elseif (BusinessDate::isLongAgo(Carbon::parse((string) $value))) {
                    $fail('The opening balance date '.BusinessDate::LONG_AGO_MESSAGE);
                }
            }],
        ], ['balanceSource.required' => 'Note where these balances were reconciled from before confirming.', 'balanceAsOf.before_or_equal' => 'The opening balance date cannot be in the future.']);
    }

    /**
     * Whether the customer's opening balance is confirmed now: asked again at each step, since another administrator
     * may confirm it at any moment.
     *
     * @phpstan-impure
     */
    private function confirmedMeanwhile(int $customerId): bool
    {
        return CutoverEvent::query()->where('customer_id', $customerId)->where('type', CutoverEvent::OPENING_BALANCE)->exists();
    }

    public function confirmBalance(int $customerId, CutoverService $cutover): void
    {
        $this->resetValidation();
        try {
            $this->validateBalanceDate();
        } catch (\Illuminate\Validation\ValidationException $e) {
            // (Shown under the date at the top of the page too: confirming a row far down, nothing seemed to happen.)
            $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first(), type: 'error');
            throw $e;
        }

        $customer = Customer::query()->whereNotNull('legacy_customer_id')->findOrFail($customerId);
        // Confirmed by another administrator meanwhile: said first (with a different amount typed, the "say why" refusal
        // came first and had nowhere to show on the now-confirmed row, so the admin's amount was dropped in silence).
        if ($this->confirmedMeanwhile($customerId)) {
            $this->askNotOpening = null;
            unset($this->batchFailures[$customerId]);
            $this->dispatch('toast', message: $customer->name.'\'s opening balance was confirmed by another administrator meanwhile: nothing more was posted.', type: 'error');

            return;
        }
        // A balance other than the spreadsheet's needs a reason on the row, as a changed reading does: a sign typed
        // the wrong way turned an 800 debt into an 800 refundable credit with nothing to show for it.
        try {
            $typedBalance = self::plainBalance((string) ($this->openingBalances[$customerId] ?? ''));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->refusedRow = $customerId;
            throw $e;
        }
        $sheet = app(CutoverChecklist::class)->sheetArrears($customer);
        $differs = $this->differsFromSheet($sheet, $typedBalance);
        if ($differs && mb_strlen(trim((string) ($this->balanceReasons[$customerId] ?? ''))) < 5) {
            // (Checked again here: confirmed by the other admin a moment ago, the row is gone and this refusal had
            // nowhere to show.)
            if ($this->confirmedMeanwhile($customerId)) {
                $this->dispatch('toast', message: $customer->name.'\'s opening balance was confirmed by another administrator meanwhile: nothing more was posted.', type: 'error');

                return;
            }
            $this->refusedRow = $customerId;
            throw \Illuminate\Validation\ValidationException::withMessages(['openingBalance' => 'This differs from the spreadsheet (KES '.Decimal::format($sheet).'): say why in the box below, then confirm.']);
        }
        try {
            // The choice counts only while it is on screen for this customer (a hidden one stayed set).
            $shown = $this->askNotOpening === $customerId || str_contains(implode(' ', (array) ($this->batchFailures[$customerId] ?? [])), CutoverService::HAND_QUESTION)
                || $this->asksWhichAdjustment($customerId);
            $choice = $shown ? (string) ($this->handChoice[$customerId] ?? '') : '';
            $cutover->confirmOpeningBalance($customer, $typedBalance, Carbon::parse($this->balanceAsOf), Auth::user(),
                $differs ? $this->balanceSource.' — differs from the spreadsheet (KES '.Decimal::format((string) $sheet).'): '.trim((string) $this->balanceReasons[$customerId]) : $this->balanceSource,
                postOverHandAdjustments: $choice === 'none', linkAdjustmentId: ctype_digit($choice) ? (int) $choice : null);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            // Confirmed by another administrator meanwhile: the row is gone, so its refusal ended up under the table
            // without the customer's name.
            if ($this->confirmedMeanwhile($customerId)) {
                $this->askNotOpening = null;
                unset($this->batchFailures[$customerId]);
                $this->dispatch('toast', message: $customer->name.'\'s opening balance was confirmed by another administrator meanwhile: nothing more was posted.', type: 'error');

                return;
            }
            // The "none of these" box shows on this customer's row when the refusal is about hand adjustments.
            $this->askNotOpening = str_starts_with((string) collect($exception->errors())->flatten()->first(), CutoverService::HAND_QUESTION) ? $customerId : null;
            $this->refusedRow = $customerId; // the refusal is shown on this row, not below the table
            throw $exception;
        }
        $this->askNotOpening = null;
        unset($this->batchFailures[$customer->id]);
        $this->dispatch('toast', message: 'Opening balance confirmed for '.$customer->name.'.', type: 'success');
    }

    /**
     * Confirm every step whose value is the one imported from the spreadsheet, each through the same
     * service call (and audit event) as the individual buttons. $fingerprint is the batch the administrator
     * reviewed; a step that fails is reported and left for individual attention.
     */
    public function confirmMatching(string $fingerprint, CutoverService $cutover, CutoverChecklist $checklist): void
    {
        $this->resetValidation();
        $review = $checklist->review($this->openingReadings, $this->openingBalances, $this->batchFailures);
        if (! hash_equals($review['fingerprint'], $fingerprint)) {
            throw ValidationException::withMessages(['bulk' => 'The checklist changed since you reviewed it. Check the summary again, then confirm.']);
        }
        if ($review['balances'] !== []) {
            // (The same checks as one row's: a date over a year back failed every balance row instead of the field.)
            $this->validateBalanceDate();
            if (! $this->totalAgrees($review['importedTotal'])) {
                throw ValidationException::withMessages(['expectedTotal' => 'Enter the spreadsheet\'s arrears total; it must equal the imported total before balances can be confirmed in bulk.']);
            }
        }

        Flux::modal('confirm-bulk')->close();
        if (! \App\Jobs\ConfirmGoLiveSteps::start($review['readings'], $review['balances'], $this->balanceAsOf, $this->balanceSource, Auth::user())) {
            $this->dispatch('toast', type: 'warning', message: 'Confirming is already running: this page shows the result when it finishes.');

            return;
        }
        $this->bulkShown = false;
        $this->showBulkResult();
    }

    /** Whether the finished bulk confirmation's result was given (polled while it runs). */
    public bool $bulkShown = false;

    public function showBulkResult(): void
    {
        $state = \App\Jobs\ConfirmGoLiveSteps::state();
        if ($state === null || $this->bulkShown || $state['status'] === 'running') {
            return;
        }
        $this->bulkShown = true;
        if ($state['status'] === 'failed') {
            $this->dispatch('toast', type: 'error', message: 'Confirming stopped before finishing. What it confirmed is kept; check the summary again and confirm the rest.');

            return;
        }
        $failures = $state['failures'];
        $done = $state['done'];
        $byOthers = $state['byOthers'];
        $this->batchFailures = $failures + $this->batchFailures;
        $failedSteps = array_sum(array_map('count', $failures));
        $others = $byOthers > 0 ? " {$byOthers} ".($byOthers === 1 ? 'was' : 'were').' already confirmed by another administrator meanwhile.' : '';
        $this->dispatch('toast', type: $failures === [] ? 'success' : 'warning', message: $failures === []
            ? "Confirmed {$done} go-live steps.".$others
            : "Confirmed {$done} go-live steps; {$failedSteps} could not be confirmed and are listed under Needs attention.".$others);
        if ($failures !== []) {
            $this->show = 'attention';
            $this->resetPage('cutoverPage');
        }
    }

    /** Whether the total the administrator typed equals the imported spreadsheet total. */
    private function totalAgrees(string $importedTotal): bool
    {
        // The same reading of a typed amount as everywhere else (a total can be negative: credit outweighs debt).
        $typed = Decimal::fromMoneyInput($this->expectedTotal, signed: true);

        return $typed !== null && Decimal::compare($typed, $importedTotal) === 0;
    }

    /**
     * The typed balance as the confirmation will read it: thousands commas only in their groups ("1,200,50" was
     * read as 120050), and dropped once for the check and the confirmation alike.
     */
    public static function plainBalance(string $typed): string
    {
        $typed = trim($typed);
        if (str_contains($typed, ',')) {
            if (preg_match('/\A[+-]?\d{1,3}(,\d{3})+(\.\d*)?\z/', $typed) !== 1) {
                throw \Illuminate\Validation\ValidationException::withMessages(['openingBalance' => 'Enter the opening balance as a plain amount, negative for credit (commas only between thousands).']);
            }
            $typed = str_replace(',', '', $typed);
        }

        return $typed;
    }

    /**
     * Whether the amount, read as the confirmation will read it (a leading "+", a trailing "." and so on), is other
     * than the spreadsheet's: matched against a pattern instead, "+800" against a sheet of -800 was confirmed with
     * no reason. Not an amount at all: left for the confirmation's own message.
     */
    public function differsFromSheet(?string $sheet, string $typed): bool
    {
        if ($sheet === null || preg_match('/\.\d{3,}\s*\z/', $typed) === 1) {
            return false;
        }
        $amount = Decimal::fromMoneyInput($typed, signed: true);

        return $amount !== null && Decimal::compare($amount, $sheet) !== 0;
    }

    /** The account's hand adjustments need staff to say which, if any, is the opening balance (shown after a reload too). */
    private function asksWhichAdjustment(int $customerId): bool
    {
        $amount = trim((string) ($this->openingBalances[$customerId] ?? ''));
        try {
            $amount = Decimal::normalize($amount, 2);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return str_starts_with((string) CutoverService::handRefusal(CutoverService::handAdjustments($customerId), $amount), CutoverService::HAND_QUESTION);
    }

    /** @return array<string, mixed> */
    public function with(CutoverChecklist $checklist): array
    {
        // Review before prefilling: prefilled values equal the imported ones, so they never change it.
        $review = $checklist->review($this->openingReadings, $this->openingBalances, $this->batchFailures);
        $show = in_array($this->show, CutoverChecklist::SHOW, true) ? $this->show : 'pending';
        $customers = $checklist->page($show, $this->search, attentionIds: array_keys($review['attention']));
        // Prefill each visible row once: the meter's current opening reading and the spreadsheet arrears.
        $withoutMeter = $checklist->withoutMeter();
        foreach ($customers->items() as $customer) {
            $this->openingBalances[$customer->id] ??= (string) ($customer->source_arrears ?? '');
            if (isset($withoutMeter[$customer->id])) {
                $info = $withoutMeter[$customer->id];
                $this->newMeters[$customer->id] ??= ['meter' => $info['meter'], 'reading' => $info['reading'], 'read_on' => $info['read_on']];
            }
            foreach ($customer->connections as $connection) {
                foreach ($connection->meterInstallations as $installation) {
                    $this->openingReadings[$installation->id] ??= (string) $installation->initial_reading;
                }
            }
        }

        return [
            'customers' => $customers,
            'progress' => $checklist->progress(),
            'review' => $review,
            'withoutMeter' => $withoutMeter,
            'totalAgrees' => $this->totalAgrees($review['importedTotal']),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Go-live checklist" description="For each customer migrated from the spreadsheet, verify the meter's opening reading (the baseline for the first bill) and confirm the reconciled opening balance. Each is recorded once." />

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
        <x-ui.stat label="Imported customers">{{ number_format($progress['customers']) }}</x-ui.stat>
        <x-ui.stat label="Opening readings verified">{{ number_format($progress['readings_verified']) }} / {{ number_format($progress['readings']) }}</x-ui.stat>
        <x-ui.stat label="Opening balances confirmed">{{ number_format($progress['balances_confirmed']) }} / {{ number_format($progress['customers']) }}</x-ui.stat>
        @if ($progress['meters_to_add'] > 0)
            <x-ui.stat label="Meters to add">{{ number_format($progress['meters_to_add']) }}</x-ui.stat>
        @endif
    </div>

    <section class="grid gap-4 rounded-xl border p-5 md:grid-cols-[2fr_1fr]" aria-label="Balance reconciliation details">
        <flux:input wire:model="balanceSource" label="Balances reconciled from" placeholder="e.g. LIVE workbook arrears, checked against Payments_Log on 31 Oct 2026" />
        <flux:input type="date" wire:model="balanceAsOf" label="Opening balance date" />
        <flux:text class="md:col-span-2">Enter balances as the customer owes (positive) or is owed (negative, a credit). Zero confirms nothing is owed. Once confirmed, later changes need an account adjustment.</flux:text>
    </section>

    @php
        $bulkReadings = count($review['readings']);
        $bulkBalances = count($review['balances']);
        $attentionCount = count($review['attention']);
        $bulkReady = ($bulkReadings + $bulkBalances) > 0 && ($bulkBalances === 0 || $totalAgrees);
    @endphp
    <section class="space-y-4 rounded-xl border p-5" aria-labelledby="bulk-heading">
        <div>
            <flux:heading level="2" id="bulk-heading" size="lg">Confirm what matches the spreadsheet</flux:heading>
            <flux:text class="mt-1">Steps whose value is exactly what was imported can be confirmed together. Each is still recorded on its own, as if confirmed individually. Anything changed on this page, or missing from the spreadsheet, is left under <strong>Needs attention</strong>.</flux:text>
        </div>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <x-ui.stat label="Opening readings to verify">{{ number_format($bulkReadings) }}</x-ui.stat>
            <x-ui.stat label="Opening balances to confirm">{{ number_format($bulkBalances) }}</x-ui.stat>
            {{-- A filter tile: shows the customers left out of the bulk confirm. --}}
            <x-ui.stat label="Need attention" :hint="$attentionCount > 0 ? 'Select to show them below' : null" :tone="$attentionCount > 0 ? 'warning' : null"
                :pressed="$show === 'attention'" wire:click="$set('show', 'attention')">{{ number_format($attentionCount) }} {{ Str::plural('customer', $attentionCount) }}</x-ui.stat>
        </div>
        @if ($bulkBalances > 0)
            <flux:text>Balances to confirm: owed <x-ui.money :amount="$review['owed']" /> · credit <x-ui.money :amount="$review['credit']" /></flux:text>
        @endif

        @if ($bulkBalances > 0)
            <div class="grid gap-3 md:grid-cols-[1fr_1fr] md:items-end">
                <div>
                    <flux:text>Imported arrears for all {{ number_format($review['importedCustomers'] - $review['missingArrears']) }} customers with an amount in the spreadsheet
                        @if ($review['missingArrears'] > 0)
                            ({{ number_format($review['missingArrears']) }} had none)
                        @endif
                        total <strong><x-ui.money :amount="$review['importedTotal']" /></strong>.</flux:text>
                    <flux:text class="mt-1 text-xs">Type the arrears total from your reconciled spreadsheet. If they agree, the import read every amount correctly.</flux:text>
                </div>
                <flux:input wire:model.live.debounce.400ms="expectedTotal" label="Spreadsheet arrears total (KES)" placeholder="e.g. 1,469,950.00" />
            </div>
            @if (trim($expectedTotal) !== '')
                @if ($totalAgrees)
                    <x-ui.notice>The totals agree.</x-ui.notice>
                @else
                    <x-ui.notice variant="error">The totals do not agree. Check the spreadsheet total, or look for rows the import read differently, before confirming balances.</x-ui.notice>
                @endif
            @endif
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <flux:modal.trigger name="confirm-bulk">
                <flux:button variant="primary" :disabled="! $bulkReady">Confirm {{ number_format($bulkReadings + $bulkBalances) }} matching {{ Str::plural('step', $bulkReadings + $bulkBalances) }}</flux:button>
            </flux:modal.trigger>
            @if ($bulkReadings + $bulkBalances === 0)
                <flux:text>Nothing left to confirm in bulk.</flux:text>
            @elseif (! $bulkReady)
                <flux:text>Enter a spreadsheet total that agrees to enable this.</flux:text>
            @endif
        </div>
        @error('bulk')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror
        {{-- (The expectedTotal error shows under its own field.) --}}

        @php($bulkRun = \App\Jobs\ConfirmGoLiveSteps::state())
        @if ($bulkRun !== null && $bulkRun['status'] === 'running')
            <div wire:poll.3s="showBulkResult" role="status" class="flex items-center gap-2 rounded-xl border border-line bg-surface-subtle p-4 text-sm text-zinc-700">
                <flux:icon.loading class="size-4" /> Confirming the matching go-live steps in the background. This page shows the result when it is done.
            </div>
        @endif
        <x-ui.confirm name="confirm-bulk" title="Confirm these go-live steps?" action="confirmMatching('{{ $review['fingerprint'] }}')" confirmLabel="Confirm all">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                <dt class="text-zinc-500">Opening readings verified as imported</dt><dd class="font-medium">{{ number_format($bulkReadings) }}</dd>
                <dt class="text-zinc-500">Opening balances confirmed</dt><dd class="font-medium">{{ number_format($bulkBalances) }}</dd>
                @if ($bulkBalances > 0)
                    <dt class="text-zinc-500">Owed by customers</dt><dd><x-ui.money :amount="$review['owed']" /></dd>
                    <dt class="text-zinc-500">Credit to customers</dt><dd><x-ui.money :amount="$review['credit']" /></dd>
                    <dt class="text-zinc-500">Reconciled from</dt><dd class="break-words">{{ $balanceSource !== '' ? $balanceSource : 'not given yet' }}</dd>
                    <dt class="text-zinc-500">As of</dt><dd>{{ $balanceAsOf }}</dd>
                @endif
            </dl>
            <p>Each is recorded once, with you as the person who confirmed it. Later balance changes need an account adjustment.</p>
            <p wire:loading wire:target="confirmMatching" role="status" class="text-zinc-500">Confirming… about a second for every 40 customers.</p>
        </x-ui.confirm>
    </section>

    <div class="flex flex-wrap items-end gap-4">
        <flux:input wire:model.live.debounce.300ms="search" label="Search" placeholder="Name, number or CustomerID" class="w-72" />
        <flux:select wire:model.live="show" label="Show" class="w-64">
            <flux:select.option value="pending">Customers with steps left</flux:select.option>
            <flux:select.option value="attention">Needs attention ({{ number_format($attentionCount) }})</flux:select.option>
            <flux:select.option value="all">All imported customers</flux:select.option>
        </flux:select>
    </div>

    <div class="ba-card ba-tablewrap">
        <table class="ba-table ba-table-stack">
            <caption class="sr-only">Imported customers and their go-live steps</caption>
            <thead>
                <tr><th scope="col">Customer</th><th scope="col">Opening reading</th><th scope="col">Opening balance (KES)</th></tr>
            </thead>
            <tbody>
                @forelse ($customers as $customer)
                    <tr class="align-top" wire:key="cutover-{{ $customer->id }}">
                        <td data-label="Customer">
                            <div class="font-medium">{{ $customer->name }}</div>
                            <div class="text-zinc-500">{{ $customer->customer_number }} · ID {{ $customer->legacy_customer_id }}</div>
                            {{-- (Not the opening-balance note when the refusal is shown on this row already: it was said twice.) --}}
                            @foreach ($review['attention'][$customer->id] ?? [] as $reason)
                                @continue($refusedRow === $customer->id && $errors->has('openingBalance') && str_starts_with($reason, 'Opening balance:'))
                                {{-- (Wrapped: table cells do not, and one long note pushed the reading and balance off screen.) --}}
                                <div class="mt-1 max-w-xs whitespace-normal text-xs text-amber-700">{{ $reason }}</div>
                            @endforeach
                        </td>
                        <td data-label="Opening reading" class="space-y-2">
                            @php($installations = $customer->connections->flatMap->meterInstallations)
                            @forelse ($installations as $installation)
                                <div wire:key="reading-{{ $installation->id }}" class="space-y-1">
                                    <div class="text-xs text-zinc-500">Meter {{ $installation->meter?->meter_number }}</div>
                                    @if (in_array($installation->id, $customer->verified_installation_ids, true))
                                        {{-- Correctable until a reading depends on it (a typo confirmed in bulk). --}}
                                        <div x-data="{ correcting: false }" x-on:reading-saved.window="if ($event.detail.id === {{ $installation->id }}) correcting = false" class="space-y-1">
                                            <div class="flex items-center gap-2">
                                                <flux:badge color="green" size="sm">Verified · {{ \App\Support\Decimal::quantity((string) $installation->initial_reading) }}</flux:badge>
                                                @if ($installation->readings_exists)
                                                    {{-- Readings depend on it now: the checklist would refuse; say where to go instead. --}}
                                                    <a href="{{ route('admin.readings.corrections', ['search' => $installation->meter?->meter_number]) }}" class="ba-tap text-xs font-medium text-accent underline" wire:navigate>Reading Corrections</a>
                                                @else
                                                    <button type="button" class="ba-tap text-xs font-medium text-accent underline" x-show="! correcting" x-on:click="correcting = true">Correct</button>
                                                @endif
                                            </div>
                                            <div x-show="correcting" x-cloak class="flex flex-wrap items-start gap-2">
                                                <flux:input wire:model="openingReadings.{{ $installation->id }}" class="w-36" aria-label="Corrected opening reading" />
                                                <flux:input wire:model="readingReasons.{{ $installation->id }}" placeholder="Reason for the correction" class="w-64" />
                                                <flux:button size="sm" wire:click="verifyReading({{ $installation->id }}, {{ \Illuminate\Support\Js::from((string) $installation->initial_reading) }})">Save correction</flux:button>
                                            </div>
                                            @if ($errorInstallationId === $installation->id)
                                                <flux:error name="openingReading" />
                                            @endif
                                        </div>
                                    @else
                                        {{-- When it was read: an old opening reading bills every m³ since on the first bill. --}}
                                        @php($readOn = $installation->initial_reading_on?->toDateString())
                                        @php($readingTooOld = \App\Queries\CutoverChecklist::readingTooOld($readOn))
                                        <div @class(['max-w-xs whitespace-normal text-xs', 'text-zinc-500' => ! $readingTooOld && $readOn !== null, 'font-medium text-amber-800' => $readingTooOld || $readOn === null])>
                                            {{ $readOn !== null ? 'Read '.$installation->initial_reading_on->format('j M Y').($readingTooOld ? ': over '.\App\Queries\CutoverChecklist::READING_MAX_AGE_DAYS.' days ago. Keep it with a reason if not read since, or enter the latest billed reading.' : '') : 'No reading date in the import file: check it is the latest billed reading.' }}
                                        </div>
                                        <div class="flex flex-wrap items-start gap-2">
                                            <flux:input wire:model="openingReadings.{{ $installation->id }}" class="w-44 min-w-44" aria-label="Opening reading" />
                                            <flux:button size="sm" wire:click="verifyReading({{ $installation->id }}, null, true)">Verify</flux:button>
                                        </div>
                                        @if ($readingTooOld || ($openingReadings[$installation->id] ?? (string) $installation->initial_reading) !== (string) $installation->initial_reading)
                                            <flux:input wire:model="readingReasons.{{ $installation->id }}" placeholder="{{ $readingTooOld ? 'Reason' : 'Reason for the change' }}" class="w-72" aria-label="Reason" />
                                        @endif
                                        {{-- (On the row: it was printed only below the table, off-screen.) --}}
                                        @if ($errorInstallationId === $installation->id)
                                            <flux:error name="openingReading" />
                                        @endif
                                    @endif
                                </div>
                            @empty
                                {{-- Replacement meters were fitted by staff with their own starting reading. --}}
                                @if (isset($withoutMeter[$customer->id]))
                                    {{-- Left without a meter by the import: add it here, with what the Sheet had. --}}
                                    @php($info = $withoutMeter[$customer->id])
                                    <div x-data="{ open: {{ $info['active'] ? 'true' : 'false' }} }" class="space-y-2">
                                        @unless ($info['active'])
                                            <div class="max-w-xs whitespace-normal text-xs text-zinc-500">{{ \App\Queries\CutoverChecklist::withoutMeterReason($info) }}</div>
                                            <button type="button" class="ba-tap text-xs font-medium text-accent underline" x-show="! open" x-on:click="open = true">Add a meter</button>
                                        @endunless
                                        <div x-show="open" @unless ($info['active']) x-cloak @endunless class="space-y-2" wire:key="new-meter-{{ $customer->id }}">
                                            <div class="flex flex-wrap items-start gap-2">
                                                <flux:input wire:model="newMeters.{{ $customer->id }}.meter" placeholder="Meter number" class="w-36" aria-label="Meter number" />
                                                <flux:input wire:model="newMeters.{{ $customer->id }}.reading" placeholder="Reading" class="w-28" aria-label="Opening reading" />
                                                <flux:input type="date" wire:model="newMeters.{{ $customer->id }}.read_on" class="w-40" aria-label="Date read" />
                                            </div>
                                            <flux:button size="sm" variant="primary" wire:click="addMeter({{ $customer->id }})">Add meter</flux:button>
                                            @if ($meterRow === $customer->id)
                                                @foreach (['newMeter', 'meterNumber', 'initialReading', 'readOn'] as $field)
                                                    <flux:error name="{{ $field }}" class="max-w-xs" />
                                                @endforeach
                                            @endif
                                        </div>
                                    </div>
                                @elseif ($customer->has_connection && ! $customer->has_replacement_meter)
                                    <flux:text>Meter added after the import: its starting reading was set then.</flux:text>
                                @else
                                    <flux:text>{{ $customer->has_replacement_meter ? 'Replacement meter: nothing to verify.' : 'No meter installed.' }}</flux:text>
                                @endif
                            @endforelse
                        </td>
                        <td data-label="Opening balance" class="space-y-1">
                            @if ($customer->opening_balance_event)
                                <flux:badge color="green" size="sm">Confirmed · {{ \App\Support\Decimal::format((string) $customer->opening_balance_event->confirmed_value) }}</flux:badge>
                                @if ($customer->source_arrears !== null && \App\Support\Decimal::compare((string) $customer->opening_balance_event->confirmed_value, (string) $customer->source_arrears) !== 0)
                                    <div class="text-xs text-amber-800">Spreadsheet: {{ \App\Support\Decimal::format((string) $customer->source_arrears) }} · {{ str_contains((string) $customer->opening_balance_event->reason, '— differs from the spreadsheet (') ? \Illuminate\Support\Str::after(\Illuminate\Support\Str::after((string) $customer->opening_balance_event->reason, '— differs from the spreadsheet ('), '): ') : '' }}</div>
                                @endif
                            @else
                                {{-- One block: on a phone the cell lays its children side by side. --}}
                                <div class="min-w-0 space-y-1 text-left">
                                <div class="flex flex-wrap items-start gap-2">
                                    <flux:input wire:model="openingBalances.{{ $customer->id }}" class="w-36" aria-label="Opening balance" />
                                    <flux:button size="sm" wire:click="confirmBalance({{ $customer->id }})">Confirm</flux:button>
                                    @if ($refusedRow === $customer->id)<flux:error name="openingBalance" class="mt-1 max-w-[calc(100vw-4rem)] sm:max-w-sm" />@endif
                                    {{-- Which hand adjustment is the sheet's balance (linked), or none (the amount is posted). Also
                                         for a row a bulk confirm left here for that reason. --}}
                                    @if ($askNotOpening === $customer->id || str_contains(implode(' ', (array) ($review['attention'][$customer->id] ?? [])), \App\Services\CutoverService::HAND_QUESTION))
                                        <flux:select wire:model="handChoice.{{ $customer->id }}" class="mt-1 w-full max-w-[calc(100vw-4rem)] sm:w-72" aria-label="Which adjustment is the opening balance">
                                            <flux:select.option value="">Which adjustment is the opening balance?</flux:select.option>
                                            @foreach (\App\Services\CutoverService::handAdjustments($customer->id) as $hand)
                                                <flux:select.option :value="$hand->id">{{ $hand->type === 'CREDIT_ADJUSTMENT' ? 'Credit' : 'Debit' }} KES {{ \App\Support\Decimal::format((string) $hand->amount) }} · {{ $hand->adjustment_date->format('j M') }} · {{ \Illuminate\Support\Str::limit($hand->reason, 30) }}</flux:select.option>
                                            @endforeach
                                            <flux:select.option value="none">None of these is the opening balance</flux:select.option>
                                        </flux:select>
                                    @endif
                                </div>
                                @if ($customer->source_arrears !== null && $this->differsFromSheet(\App\Support\Decimal::normalize((string) $customer->source_arrears, 2), str_replace(',', '', trim((string) ($openingBalances[$customer->id] ?? '')))))
                                    <flux:input wire:model="balanceReasons.{{ $customer->id }}" placeholder="Why it differs from the spreadsheet" class="mt-1 w-full max-w-[calc(100vw-4rem)] sm:w-72" />
                                @endif
                                @if ($customer->sheet_balance !== null && ($customer->sheet_balance['sheet'] ?? $customer->sheet_balance['calculated']) !== null)
                                    {{-- The two figures that disagree, each one tap from the box: typed from the Sheet's Arrears
                                         column, a credit missed its last bill. --}}
                                    @php($made = $customer->sheet_balance)
                                    @php($money = fn (?string $amount): string => \App\Support\Decimal::format((string) $amount))
                                    <div class="max-w-xs space-y-1 whitespace-normal rounded-lg bg-surface-subtle p-2 text-xs text-zinc-700 sm:max-w-sm">
                                        <div class="font-medium">The Sheet gives two balances. Choose the right one:</div>
                                        @if ($made['sheet'] !== null)
                                            <div>
                                                <button type="button" class="ba-tap font-medium text-accent underline" wire:click="$set('openingBalances.{{ $customer->id }}', '{{ $made['sheet'] }}')">Use {{ $money($made['sheet']) }}</button>
                                                after the last bill{{ $made['month'] !== '' ? ' ('.\Illuminate\Support\Carbon::parse($made['month'].'-01')->format('M Y').')' : '' }}@if ($made['bill'] !== null): arrears {{ $money($made['arrears']) }} + bill {{ $money($made['bill']) }} − paid {{ $money($made['paid']) }}@endif
                                            </div>
                                        @endif
                                        @if ($made['calculated'] !== null)
                                            <div>
                                                <button type="button" class="ba-tap font-medium text-accent underline" wire:click="$set('openingBalances.{{ $customer->id }}', '{{ $made['calculated'] }}')">Use {{ $money($made['calculated']) }}</button>
                                                from every bill and logged payment
                                            </div>
                                        @endif
                                        <div>A minus means the customer is in credit. Don't copy the Sheet's Arrears column: it is before the last bill.</div>
                                    </div>
                                @endif
                                <div class="text-xs text-zinc-500">Spreadsheet: {{ $customer->source_arrears !== null ? \App\Support\Decimal::format((string) $customer->source_arrears) : ($customer->source_arrears_raw !== null ? '"'.$customer->source_arrears_raw.'" (not an amount: enter it)' : 'not given') }}</div>
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3"><x-ui.empty :title="trim($search) !== '' ? 'No customer matches “'.trim($search).'” here' : match ($show) { 'pending' => 'Every imported customer is ready for go-live', 'attention' => 'Nothing needs attention', default => 'No imported customers' }">{{ trim($search) !== '' ? 'Try a name, customer number or CustomerID.' : '' }}</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $customers->links() }}

    @if ($errorInstallationId === null)@error('openingReading')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror @endif
    {{-- (Only when no row shows it: it was printed twice, the second time off-screen.) --}}
    @if ($refusedRow === null)@error('openingBalance')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror @endif
    {{-- (The balanceSource error shows under its own field at the top of the page.) --}}
</div>
