<?php

use App\Models\Connection;
use App\Queries\BillingDocuments;
use App\Queries\BillingRun;
use App\Services\BillingPeriodService;
use App\Services\EstimationService;
use App\Support\BusinessDate;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    use WithPagination;

    /** Billing month as YYYY-MM. */
    #[Url]
    public string $month = '';

    public string $reason = '';

    /** The held bill text being edited, and its new wording. */
    #[\Livewire\Attributes\Locked]
    public ?int $editingTextId = null;

    public string $textBody = '';

    /** Zone to print or export bills for; empty means every zone. */
    public string $zone = '';

    /** @var array{estimated: list<string>, skipped: array<string, string>}|null outcome of the last bulk estimate */
    public ?array $estimateResult = null;

    public function mount(): void
    {
        if (! $this->validMonth($this->month)) {
            $this->month = $this->defaultMonth();
        }
    }

    /**
     * Until this month's reading day, the month still being finished is last month (while it is open);
     * after it, this month.
     */
    private function defaultMonth(): string
    {
        return ReadingRound::openMonth()->format('Y-m');
    }

    public function updatedMonth(): void
    {
        if (! $this->validMonth($this->month)) {
            $this->month = BusinessDate::today()->format('Y-m');
        }
        $this->reset('reason', 'estimateResult');
        $this->resetValidation();
        $this->resetPage('missingPage');
    }

    public function closeMonth(BillingPeriodService $periods): void
    {
        $this->resetValidation();
        $periods->close($this->period(), Auth::user(), $this->reason);
        $this->reset('reason');
        Flux::modal('confirm-close-month')->close();
        $this->dispatch('toast', message: $this->period()->format('F Y').' is closed. Its bills can no longer change.', type: 'success');
    }

    /** The text as the edit box loaded it. */
    #[\Livewire\Attributes\Locked]
    public string $textOriginal = '';

    /** When the edit box loaded the figures: the edit is dated then, so a payment while it was open is noticed. */
    #[\Livewire\Attributes\Locked]
    public string $textOpenedAt = '';

    public function editText(int $messageId, \App\Sms\HeldBillTexts $texts): void
    {
        $opened = $texts->open($this->heldTexts(), $messageId);
        if ($opened === null) {
            $this->dispatch('toast', type: 'warning', message: 'That text was already dealt with by someone else (sent or skipped).');

            return;
        }
        $opened['reset'] && $this->dispatch('toast', type: 'info', message: \App\Sms\HeldBillTexts::RESET_MESSAGE);
        [$this->editingTextId, $this->textBody, $this->textOriginal, $this->textOpenedAt] = [$opened['id'], $opened['body'], $opened['body'], $opened['openedAt']];
    }

    public function saveText(\App\Sms\HeldBillTexts $texts): void
    {
        \App\Support\Staff::admin(Auth::user());
        $this->validate(['textBody' => \App\Sms\HeldBillTexts::rules()]);
        $result = $texts->save(Auth::user(), $this->heldTexts(), (int) $this->editingTextId, $this->textOriginal, $this->textOpenedAt, $this->textBody);
        $this->reset('editingTextId', 'textBody', 'textOriginal', 'textOpenedAt');
        if ($result !== \App\Sms\HeldBillTexts::SAVED) {
            $this->dispatch('toast', type: 'warning', message: $result === \App\Sms\HeldBillTexts::CHANGED
                ? \App\Sms\HeldBillTexts::CHANGED_MESSAGE : 'That text was already dealt with by someone else (sent or skipped).');
        }
    }

    public function skipText(int $messageId, \App\Sms\HeldBillTexts $texts): void
    {
        if (! $texts->skip(Auth::user(), $this->heldTexts(), $messageId, 'reviewing bill texts')) {
            $this->dispatch('toast', type: 'warning', message: 'That text was already dealt with by someone else (sent or skipped).');
        }
    }

    /** Up to the newest text the page showed: ones arriving while the dialog was open were sent too, unseen. */
    public function sendTexts(\App\Sms\Messenger $messenger, ?int $upTo = null): void
    {
        \App\Support\Staff::admin(Auth::user());
        $sent = $messenger->release($this->heldTexts()->when($upTo !== null, fn ($q) => $q->where('id', '<=', $upTo))->orderBy('id')->get());
        $this->reset('editingTextId', 'textBody');
        Flux::modal('confirm-send-texts')->close();
        // What happened, as on Bill texts: approved is not always sent (paused, test week).
        $outcome = \App\Sms\HeldBillTexts::approvalOutcome();
        $this->dispatch('toast', type: 'success', message: $sent.' bill '.($sent === 1 ? 'text' : 'texts').' for '.$this->period()->format('F Y').' '.$outcome.$messenger->leftOutNote());
    }

    /**
     * Bill texts for this month still waiting for review.
     *
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\SmsMessage>
     */
    private function heldTexts(): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\SmsMessage::query()->where('kind', 'bill_issued')->where('status', 'HELD')
            ->where('subject_type', 'bill')->whereIn('subject_id', DB::table('bills')->whereDate('billing_period', $this->period()->toDateString())->select('id'));
    }

    /** The month's bills as a spreadsheet, for distribution lists or the accountant. */
    public function exportBills(BillingDocuments $documents): StreamedResponse
    {
        $period = $this->period();
        $zone = $this->zone !== '' ? $this->zone : null;

        return \App\Support\Csv::download('bills-'.$period->format('Y-m').($zone !== null ? '-'.Str::slug($zone) : '').'.csv', function ($out) use ($documents, $period, $zone): void {
            \App\Support\Csv::row($out, ['bill_number', 'customer_number', 'customer', 'phone', 'connection', 'zone', 'month', 'previous_reading', 'current_reading', 'consumption_m3', 'estimated', 'total_charges', 'paid', 'outstanding', 'due_date', 'status', 'account_balance'], ',', '"', '');
            foreach ($documents->billsForMonth($period, $zone) as $doc) {
                $bill = $doc['bill'];
                \App\Support\Csv::row($out, [
                    $bill->bill_number, $bill->connection->customer->customer_number, $bill->connection->customer->name, $bill->connection->customer->phone,
                    $bill->connection->connection_number, $bill->connection->zone, $bill->billing_period->format('Y-m'),
                    $bill->previous_reading, $bill->current_reading, $bill->consumption, $bill->meterReading?->is_estimated ? 'yes' : 'no',
                    $bill->total_charges, $doc['paid'], $doc['outstanding'], $bill->due_date->toDateString(), $bill->status, $doc['accountBalance'],
                ], ',', '"', '');
            }
        });
    }

    /** The one connection waiting in the "Estimate" confirmation. */
    #[\Livewire\Attributes\Locked]
    public ?int $estimatingConnectionId = null;

    /** Open the confirmation for estimating one connection's bill; nothing is billed until confirmEstimate(). */
    public function askEstimate(int $connectionId): void
    {
        $this->resetValidation();
        $this->estimatingConnectionId = Connection::query()->findOrFail($connectionId)->id;
        Flux::modal('confirm-estimate-one')->show();
    }

    public function confirmEstimate(EstimationService $estimates): void
    {
        $connectionId = $this->estimatingConnectionId;
        $this->estimatingConnectionId = null;
        Flux::modal('confirm-estimate-one')->close();
        if ($connectionId !== null) {
            $this->estimate($connectionId, $estimates);
        }
    }

    public function estimate(int $connectionId, EstimationService $estimates): void
    {
        $this->resetValidation();
        try {
            $bill = $estimates->estimate(Connection::query()->findOrFail($connectionId), $this->period(), Auth::user());
        } catch (\Illuminate\Validation\ValidationException $exception) {
            // The row clicked may be far down the list: say why where the admin is looking, too.
            // (Billed meanwhile by another admin or a reading: said so, not the reading form's advice.)
            $alreadyBilled = \App\Models\Bill::query()->where('connection_id', $connectionId)->where('status', '!=', 'VOID')->whereDate('billing_period', $this->period()->toDateString())->exists();
            $this->dispatch('toast', type: 'error', message: $alreadyBilled ? 'Not estimated: this month was billed meanwhile (another admin, or a reading came in).' : 'Not estimated: '.collect($exception->errors())->flatten()->first());
            throw $exception;
        }
        $this->dispatch('toast', type: 'warning', message: 'Bill '.$bill->bill_number.' issued on an ESTIMATED reading. The next actual reading will settle the difference.');
    }

    public function estimateAll(): void
    {
        $this->resetValidation();
        \App\Support\Staff::admin(Auth::user());
        \App\Support\ReadingRound::assertDone($this->period(), 'estimating all missing readings for');
        Flux::modal('confirm-estimate-all')->close();
        if (! \App\Jobs\EstimateMissingReadings::start($this->period()->toDateString(), Auth::user())) {
            $this->dispatch('toast', type: 'warning', message: 'Estimating is already running for '.$this->period()->format('F Y').': this page shows the result when it finishes.');

            return;
        }
        $this->estimateShown = false;
        $this->showEstimateResult();
    }

    /** Whether the finished run's toast was given (the result panel stays while the page is open). */
    public bool $estimateShown = false;

    /** Polled while estimating runs: the result, once there. */
    public function showEstimateResult(): void
    {
        $state = \App\Jobs\EstimateMissingReadings::state($this->period()->toDateString());
        if ($state === null || $this->estimateShown || $state['status'] === 'running') {
            return;
        }
        $this->estimateShown = true;
        if ($state['status'] === 'failed') {
            $this->dispatch('toast', type: 'error', message: 'Estimating stopped before finishing. The bills it issued are kept; press Estimate all again for the rest.');

            return;
        }
        $this->estimateResult = $state['result'] ?? ['estimated' => [], 'skipped' => []];
        $this->resetPage('missingPage');
        $done = count($this->estimateResult['estimated']);
        $this->dispatch('toast', type: 'warning', message: $done.' '.($done === 1 ? 'bill' : 'bills').' issued on ESTIMATED readings'
            .($this->estimateResult['skipped'] ? '; '.count($this->estimateResult['skipped']).' could not be estimated and still need reading.' : '.'));
    }

    public function reopenMonth(BillingPeriodService $periods): void
    {
        $this->resetValidation();
        $periods->reopen($this->period(), Auth::user(), $this->reason);
        $this->reset('reason');
        Flux::modal('confirm-reopen-month')->close();
        $this->dispatch('toast', message: $this->period()->format('F Y').' is open again.', type: 'warning');
    }

    /** @return array<string, mixed> */
    public function with(BillingRun $run): array
    {
        $period = $this->period();
        $summary = $run->summary($period);
        // The day it is actually read (today), for this month: a late reading used to be dated the month's last day.
        $readingDate = CarbonImmutable::parse(min($period->endOfMonth()->addMonthNoOverflow()->toDateString(), BusinessDate::today()->toDateString()));

        return [
            'summary' => $summary,
            'missing' => $run->missingReadings($period, includeDisconnected: true),
            'estimatedBills' => $run->estimatedBills($period),
            'heldTexts' => $this->heldTexts()->with('customer:id,name,customer_number')->orderBy('id')->paginate(25, pageName: 'textsPage'),
            'zones' => DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')
                ->whereDate('bills.billing_period', $period->toDateString())->whereNotNull('connections.zone')
                ->distinct()->orderBy('connections.zone')->pluck('connections.zone'),
            'events' => $summary['billing_period']?->events()->with('actedBy:id,name')->limit(10)->get() ?? collect(),
            'periodLabel' => $period->format('F Y'),
            'roundDone' => ReadingRound::isDone($period),
            'tariffGaps' => app(\App\Queries\TariffCoverage::class)->gaps($period),
            'periodDate' => $period,
            'roundNotice' => [
                'estimate' => ReadingRound::notDoneMessage($period, 'estimating all missing readings for'),
                'close' => ReadingRound::notDoneMessage($period, 'closing'),
            ],
            'readingDate' => $readingDate->toDateString(),
            'maxMonth' => BusinessDate::today()->format('Y-m'),
        ];
    }

    private function period(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $this->month)->startOfMonth();
    }

    private function validMonth(string $month): bool
    {
        return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1
            && $month <= BusinessDate::today()->format('Y-m');
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Billing run" description="Check a month's bills, record any missing meter readings, then close the month so its bills cannot change.">
        <x-slot:actions>
            <flux:input type="month" wire:model.live="month" label="Billing month" max="{{ $maxMonth }}" class="w-48" />
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Status</div>
            <div class="mt-1">
                <flux:badge :color="$summary['status'] === 'CLOSED' ? 'zinc' : 'green'">{{ $summary['status'] === 'CLOSED' ? 'Closed' : 'Open' }}</flux:badge>
            </div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Bills issued</div>
            <div class="mt-1 text-xl font-semibold">{{ number_format($summary['bills']) }}</div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Total billed</div>
            <div class="mt-1 text-xl font-semibold"><x-ui.money :amount="(string) ($summary['total_charges'])" /></div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Connections missing a reading</div>
            <div class="mt-1 text-xl font-semibold {{ $summary['missing_readings'] > 0 ? 'text-amber-700' : '' }}">{{ number_format($summary['missing_readings']) }}</div>
        </div>
        <div @class(['rounded-xl border p-4', 'border-amber-300 bg-amber-50' => $summary['estimated'] > 0])>
            <div class="text-sm text-zinc-500">Bills on estimated readings</div>
            <div class="mt-1 text-xl font-semibold {{ $summary['estimated'] > 0 ? 'text-amber-700' : '' }}">{{ number_format($summary['estimated']) }}</div>
        </div>
    </div>

    @if ($summary['bills'] > 0)
        <section class="flex flex-wrap items-end gap-3 rounded-xl border p-4" aria-label="Print or export this month's bills">
            <flux:select wire:model.live="zone" label="Zone" class="w-56">
                <flux:select.option value="">All zones</flux:select.option>
                @foreach ($zones as $name)<flux:select.option :value="$name">{{ $name }}</flux:select.option>@endforeach
            </flux:select>
            <flux:button icon="printer" :href="route('admin.billing.run.bills.print', ['month' => $month] + ($zone !== '' ? ['zone' => $zone] : []))" target="_blank">Print all bills</flux:button>
            <flux:button icon="arrow-down-tray" wire:click="exportBills">Export bills (CSV)</flux:button>
            <flux:text class="text-xs">One bill per page, in zone and connection order; save as one PDF from the print dialog.</flux:text>
        </section>
    @endif

    <x-ui.tariff-gaps :gaps="$tariffGaps" :month="$periodDate" />

    @error('estimate')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror
    @php($estimating = \App\Jobs\EstimateMissingReadings::state($periodDate->toDateString()))
    @if ($estimating !== null && $estimating['status'] === 'running')
        <x-ui.notice variant="info" wire:poll.3s="showEstimateResult">
            <span class="flex items-center gap-2"><flux:icon.loading class="size-4 shrink-0" /> Estimating the missing readings in the background. This page shows the result when it is done; you can leave it meanwhile.</span>
        </x-ui.notice>
    @endif
    @if ($estimateResult)
        <x-ui.notice variant="warning">
            <div class="space-y-2">
            <p><strong>{{ count($estimateResult['estimated']) }} {{ Str::plural('bill', count($estimateResult['estimated'])) }} issued on ESTIMATED readings.</strong> Each is marked estimated on the bill and the customer's account; the next actual reading settles the difference.</p>
            @if ($estimateResult['skipped'])
                <p>Could not estimate (these still need reading):</p>
                <ul class="list-disc pl-5">
                    @foreach ($estimateResult['skipped'] as $connection => $why)<li><span class="tabular-nums">{{ $connection }}</span>: {{ $why }}</li>@endforeach
                </ul>
            @endif
            </div>
        </x-ui.notice>
    @endif

    <section class="space-y-3 rounded-xl border p-5" aria-labelledby="missing-readings">
        <flux:heading level="2" id="missing-readings" size="lg">Missing billing readings · {{ $periodLabel }}</flux:heading>
        @if ($missing->total() === 0)
            <flux:text>Every active connection has a billing reading or bill for this month.</flux:text>
        @else
            <flux:text>Active connections with no billing reading for this month yet. Recording one issues its bill. A meter that cannot be read can be billed on an estimate (its recent average), clearly marked as estimated.</flux:text>
            @if ($summary['status'] !== 'CLOSED' && ! $roundDone)
                <x-ui.notice variant="info">{{ $roundNotice['estimate'] }}</x-ui.notice>
            @elseif ($summary['status'] !== 'CLOSED')
                <flux:modal.trigger name="confirm-estimate-all">
                    <flux:button size="sm" icon="calculator">Estimate all {{ number_format($missing->total()) }} missing</flux:button>
                </flux:modal.trigger>
                <x-ui.confirm name="confirm-estimate-all" title="Bill {{ number_format($missing->total()) }} {{ Str::plural('connection', $missing->total()) }} on estimates?" action="estimateAll" confirmLabel="Issue estimated bills">
                    <p>Each meter is billed its average use over its last {{ config('billing.estimation.history_bills') }} bills from actual readings, and the bill is marked <strong>ESTIMATED</strong>.</p>
                    <p>Meters with no bill history yet, or already estimated {{ config('billing.estimation.max_consecutive') }} months in a row, are skipped and listed so they can be read.</p>
                    <p>When the meter is next read, the actual reading settles the difference automatically.</p>
                </x-ui.confirm>
            @endif
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <thead>
                        <tr><th scope="col">Customer</th><th scope="col">Connection</th><th scope="col">Zone</th><th scope="col">Why not read</th><th scope="col"><span class="sr-only">Actions</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($missing as $connection)
                            <tr wire:key="missing-{{ $connection->id }}">
                                <td data-label="Customer">{{ $connection->customer_name }} <span class="text-zinc-500">· {{ $connection->customer_number }}</span></td>
                                <td data-label="Connection" class="tabular-nums">{{ $connection->connection_number }}</td>
                                <td data-label="Zone">{{ $connection->zone ?? '—' }}</td>
                                <td data-label="Why not read" class="whitespace-normal">
                                    @if ($connection->missed_reason)
                                        <span @class(['font-medium', 'text-red-700' => in_array($connection->missed_reason, \App\Models\MissedReading::METER_FAULTS, true), 'text-amber-700' => ! in_array($connection->missed_reason, \App\Models\MissedReading::METER_FAULTS, true)])>{{ \App\Models\MissedReading::label($connection->missed_reason) }}</span>
                                        @if ($connection->missed_notes)<span class="block text-xs text-zinc-500">{{ Str::limit($connection->missed_notes, 80) }}</span>@endif
                                        @if (in_array($connection->missed_reason, \App\Models\MissedReading::METER_FAULTS, true))<span class="block text-xs text-red-700">Meter needs replacing</span>@endif
                                    @else
                                        <span class="text-zinc-500">Not reported</span>
                                    @endif
                                </td>
                                <td class="ba-table-actions text-right">
                                    @if ($summary['status'] !== 'CLOSED')
                                        <div class="flex flex-wrap justify-end gap-2">
                                            <flux:button size="sm" :href="route('readings.record', ['connection' => $connection->id, 'readingDate' => $readingDate, 'billingPeriod' => $periodDate->toDateString()])">Record reading</flux:button>
                                            <flux:button size="sm" variant="ghost" wire:click="askEstimate({{ $connection->id }})">Estimate</flux:button>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $missing->links() }}
            @php($estimateConnection = $estimatingConnectionId ? \App\Models\Connection::query()->with('customer:id,name,customer_number')->find($estimatingConnectionId) : null)
            @php($estimatePreview = $estimateConnection ? app(\App\Services\EstimationService::class)->preview($estimateConnection, $periodDate) : null)
            <x-ui.confirm name="confirm-estimate-one" title="Bill {{ $estimateConnection?->connection_number }} on an estimate?" action="confirmEstimate" confirmLabel="Issue estimated bill">
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                    <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $estimateConnection?->customer?->name }} · {{ $estimateConnection?->customer?->customer_number }}</dd>
                    <dt class="text-zinc-500">Month</dt><dd>{{ $periodLabel }}</dd>
                    @if ($estimatePreview !== null && ! isset($estimatePreview['error']))
                        <dt class="text-zinc-500">Basis</dt><dd>{{ $estimatePreview['basis'] }}</dd>
                    @endif
                </dl>
                @if (isset($estimatePreview['error']))
                    <x-ui.notice variant="warning">{{ $estimatePreview['error'] }}</x-ui.notice>
                @else
                    <p>The bill is issued now on the meter's recent average and marked <strong>ESTIMATED</strong>. The next actual reading settles the difference.</p>
                @endif
            </x-ui.confirm>
        @endif
    </section>

    @if ($heldTexts->total() > 0)
        <section class="space-y-3 rounded-xl border border-sky-300 p-5" aria-labelledby="bill-texts">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading level="2" id="bill-texts" size="lg">Bill texts to review · {{ number_format($heldTexts->total()) }}</flux:heading>
                    <flux:text class="mt-1">Check the wording, edit or skip any, then send. Texts you have not edited are refreshed with each account's latest balance when sent.
                        <a class="font-medium text-teal-700 underline" href="{{ route('admin.messages.bills', ['month' => $month]) }}" wire:navigate>Open the approval inbox</a>, which shows each reading next to the meter's usual use and marks the ones to check.</flux:text>
                </div>
                <flux:modal.trigger name="confirm-send-texts">
                    <flux:button variant="primary" icon="paper-airplane">Send all {{ number_format($heldTexts->total()) }}</flux:button>
                </flux:modal.trigger>
            </div>
            <x-ui.confirm name="confirm-send-texts" title="Send {{ number_format($heldTexts->total()) }} bill {{ \Illuminate\Support\Str::plural('text', $heldTexts->total()) }}?" action="sendTexts({{ (int) $this->heldTexts()->max('id') }})" confirmLabel="Send texts">
                <p>Every bill text for {{ $periodLabel }} still waiting is sent now. Texts cannot be recalled once sent.</p>
            </x-ui.confirm>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <thead><tr><th scope="col">Customer</th><th scope="col">Message</th><th scope="col">Size</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($heldTexts as $text)
                            <tr class="align-top" wire:key="held-{{ $text->id }}">
                                <td data-label="Customer" class="ba-stack-title">{{ $text->customer?->name }}<div class="text-xs text-zinc-500">{{ $text->phone }}</div></td>
                                <td class="whitespace-normal sm:min-w-72 max-sm:!block max-sm:!text-left">
                                    @if ($editingTextId === $text->id)
                                        <form wire:submit="saveText" class="space-y-2">
                                            <flux:textarea wire:model="textBody" rows="6" />
                                            <div class="flex gap-2"><flux:button type="submit" size="sm" variant="primary">Save</flux:button><flux:button type="button" size="sm" variant="ghost" wire:click="$set('editingTextId', null)">Cancel</flux:button></div>
                                        </form>
                                    @else
                                        <div class="whitespace-pre-line">{{ $text->body }}</div>
                                        @if ($text->edited_at)<div class="text-xs text-zinc-500">Edited</div>
                                            {{-- (As Bill texts flags it: the old wording above no longer matches the account.) --}}
                                            @if ($text->customer_id && \App\Queries\BillTextInbox::accountChangedSince((int) $text->customer_id, $text->edited_at))<div class="text-xs font-medium text-amber-800">The account changed since this was edited: Edit to see today's figures.</div>@endif
                                        @endif
                                    @endif
                                </td>
                                <td data-label="Size" class="text-xs text-zinc-600">{{ mb_strlen($text->body) }} chars · {{ \App\Sms\MessageTemplate::parts($text->body) }} SMS</td>
                                <td class="ba-table-actions text-right">
                                    <div class="flex justify-end gap-2">
                                        <flux:button size="sm" variant="ghost" wire:click="editText({{ $text->id }})">Edit</flux:button>
                                        <flux:button size="sm" variant="ghost" wire:click="skipText({{ $text->id }})">Skip</flux:button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $heldTexts->links() }}
        </section>
    @endif

    @if ($estimatedBills->total() > 0)
        <section class="space-y-3 rounded-xl border border-amber-300 p-5" aria-labelledby="estimated-bills">
            <flux:heading level="2" id="estimated-bills" size="lg">Bills on estimated readings · {{ $periodLabel }}</flux:heading>
            <flux:text>These meters were not read; their bills use an estimate. Read them next month: the actual reading settles the difference, and an estimate that was too high is lowered automatically.</flux:text>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <thead><tr><th scope="col">Customer</th><th scope="col">Bill</th><th scope="col">Connection</th><th scope="col">Estimated use</th><th scope="col">Basis</th></tr></thead>
                    <tbody>
                        @foreach ($estimatedBills as $bill)
                            <tr wire:key="estimated-{{ $bill->id }}">
                                <td data-label="Customer"><a class="font-medium text-teal-700 underline-offset-2 hover:underline" href="{{ route('admin.billing.accounts.show', $bill->customer_id) }}" wire:navigate>{{ $bill->customer_name }}</a></td>
                                <td data-label="Bill"><flux:badge size="sm" color="amber">Estimated</flux:badge> {{ $bill->bill_number }}</td>
                                <td data-label="Connection" class="tabular-nums">{{ $bill->connection_number }}</td>
                                <td data-label="Estimated use" class="tabular-nums">{{ \App\Support\Decimal::quantity((string) $bill->consumption) }} m³ · <x-ui.money :amount="(string) $bill->total_charges" /></td>
                                <td data-label="Basis" class="whitespace-normal text-zinc-600">{{ $bill->estimate_basis }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $estimatedBills->links() }}
        </section>
    @endif

    <section class="space-y-3 rounded-xl border p-5" aria-labelledby="month-close">
        @if ($summary['status'] === 'CLOSED')
            <flux:heading level="2" id="month-close" size="lg">Reopen {{ $periodLabel }}</flux:heading>
            <flux:text>Closed {{ $summary['billing_period']?->closed_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} by {{ $summary['billing_period']?->closedBy?->name ?? '—' }}. Reopening allows new bills and corrections for this month again.</flux:text>
            <flux:textarea wire:model="reason" label="Reason for reopening" rows="2" />
            <flux:modal.trigger name="confirm-reopen-month">
                <flux:button variant="danger">Reopen month</flux:button>
            </flux:modal.trigger>
            <x-ui.confirm name="confirm-reopen-month" title="Reopen {{ $periodLabel }}?" action="reopenMonth" confirmLabel="Reopen month" danger>
                <p>New bills can be issued and readings corrected for {{ $periodLabel }} again, so its bills may change.</p>
                <p>The reopening and your reason are kept in the month's history.</p>
            </x-ui.confirm>
        @else
            <flux:heading level="2" id="month-close" size="lg">Close {{ $periodLabel }}</flux:heading>
            <flux:text>After closing, no new bills can be issued for this month and readings that would change its bills cannot be corrected. Corrections then belong in an account adjustment in an open month.</flux:text>
            @if (! $roundDone)
                <x-ui.notice variant="info">{{ $roundNotice['close'] }}</x-ui.notice>
            @elseif ($summary['missing_readings'] > 0)
                <flux:textarea wire:model="reason" label="Reason for closing with {{ $summary['missing_readings'] }} missing reading(s)" rows="2" />
            @endif
            @if ($roundDone)
            <flux:modal.trigger name="confirm-close-month">
                <flux:button variant="primary">Close month</flux:button>
            </flux:modal.trigger>
            @endif
            <x-ui.confirm name="confirm-close-month" title="Close {{ $periodLabel }}?" action="closeMonth" confirmLabel="Close month">
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                    <dt class="text-zinc-500">Bills issued</dt><dd>{{ number_format($summary['bills']) }}, totalling <x-ui.money :amount="$summary['total_charges']" /></dd>
                    <dt class="text-zinc-500">Still unread</dt><dd @class(['font-semibold text-amber-700' => $summary['missing_readings'] > 0])>{{ number_format($summary['missing_readings']) }} {{ Str::plural('meter', $summary['missing_readings']) }}</dd>
                </dl>
                @if ($summary['missing_readings'] > 0)
                    <p class="font-medium text-amber-800">Those meters will get no bill for {{ $periodLabel }}.</p>
                @endif
                <p>Once closed, the month's bills are frozen. Later corrections go in as account adjustments.</p>
            </x-ui.confirm>
        @endif
        {{-- The reason box and the month picker show their own errors; only a reason asked for with no box on screen needs one here. --}}
        @if ($summary['status'] !== 'CLOSED' && ! ($roundDone && $summary['missing_readings'] > 0))
            <flux:error name="reason" />
        @endif
    </section>

    @if ($events->isNotEmpty())
        <section class="space-y-2 rounded-xl border p-5" aria-labelledby="month-history">
            <flux:heading level="2" id="month-history" size="lg">History</flux:heading>
            <ul class="divide-y text-sm">
                @foreach ($events as $event)
                    <li class="py-2" wire:key="event-{{ $event->id }}">
                        <span class="font-medium">{{ $event->action === 'CLOSE' ? 'Closed' : 'Reopened' }}</span>
                        · {{ $event->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} · {{ $event->actedBy?->name }}
                        @if ($event->reason) · {{ $event->reason }} @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
