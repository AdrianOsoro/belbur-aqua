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

    /** Zone to print or export bills for; empty means every zone. */
    public string $zone = '';

    /** @var array{estimated: list<string>, skipped: array<string, string>}|null outcome of the last bulk estimate */
    public ?array $estimateResult = null;

    public function mount(): void
    {
        // Texts whose bill's due date passed can no longer go: as on Bill texts, they leave the list.
        \App\Sms\Messenger::skipPastDueHeld();
        if (! $this->validMonth($this->month)) {
            $this->month = $this->defaultMonth();
        }
    }

    /**
     * The month readings are being taken for; but in the first week after last month's round ended, last month
     * while it waits to be closed (on the reading day the page opened the new month, with no bills and every
     * meter "missing", and last month was out of sight). Older months waiting are shown as a notice.
     */
    private function defaultMonth(): string
    {
        $open = ReadingRound::openMonth();
        $previous = $open->subMonthNoOverflow();
        $waiting = collect(app(BillingRun::class)->readyToClose())->contains(fn (CarbonImmutable $month) => $month->format('Y-m') === $previous->format('Y-m'));
        $recent = BusinessDate::today()->lessThan(ReadingRound::doneFrom($previous)->addDays(7));

        return ($waiting && $recent ? $previous : $open)->format('Y-m');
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

    /** Up to the newest text the page showed: ones arriving while the dialog was open were sent too, unseen. */
    public function sendTexts(\App\Sms\Messenger $messenger, ?int $upTo = null): void
    {
        \App\Support\Staff::admin(Auth::user());
        $sent = $messenger->release($this->heldTexts()->when($upTo !== null, fn ($q) => $q->where('id', '<=', $upTo))->orderBy('id')->get());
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

    /** Rank the month's bills again now (bill-review): readings saved since the morning's run made new bills. */
    public function reviewBills(\App\Services\BillReviewService $reviews): void
    {
        try {
            $result = $reviews->runLogged($this->period());
        } catch (\Throwable $failed) {
            report($failed);
            $this->dispatch('toast', type: 'error', message: 'The check could not finish, so the last one is kept. System health shows why.');

            return;
        }
        if ($result !== null) {
            $this->dispatch('toast', type: 'success', message: number_format($result['reviewed']).' '.Str::plural('bill', $result['reviewed']).' checked: '
                .($result['flagged'] === 0 ? 'none stands out.' : number_format($result['flagged']).' worth checking first.'));
        }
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

    /** The month's bills as an Excel workbook: the CSV's columns, with amounts as numbers, totals and dates. */
    public function exportBillsExcel(\App\Queries\ReportWorkbooks $workbooks): ?StreamedResponse
    {
        $period = $this->period();
        $zone = $this->zone !== '' ? $this->zone : null;
        $download = \App\Support\ReportXlsx::download('bills-'.$period->format('Y-m').($zone !== null ? '-'.Str::slug($zone) : '').'.xlsx', $workbooks->monthBills($period, $zone), Auth::user());
        if ($download === null) {
            $this->dispatch('toast', type: 'error', message: 'The Excel file could not be made. The CSV export still works.');
        }

        return $download;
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
            'heldCount' => $this->heldTexts()->count(),
            'heldFirstDue' => DB::table('bills')->whereIn('id', $this->heldTexts()->select('subject_id'))->min('due_date'),
            'heldElsewhere' => $run->heldTextsByMonth()->reject(fn ($row) => substr((string) $row->period, 0, 10) === $period->toDateString())->values(),
            'readyToClose' => collect($run->readyToClose())->reject(fn (CarbonImmutable $month) => $month->format('Y-m') === $period->format('Y-m'))->values(),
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
            // The bills worth checking first (bill-review), only while it is installed: without it, as before.
            'review' => ($reviews = app(\App\Services\BillReviewService::class))->installed() ? [
                'last' => $reviews->lastReview($period),
                'findings' => $reviews->findings($period),
                'changed' => $reviews->changedSince($period),
            ] : null,
            'readingDate' => $readingDate->toDateString(),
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

<div class="space-y-8">
    <x-ui.page-header title="Billing run" description="Check a month's bills, record any missing meter readings, then close the month so its bills cannot change.">
        <x-slot:actions>
            <x-ui.month-select wire:model.live="month" label="Billing month" :selected="$month" />
        </x-slot:actions>
    </x-ui.page-header>

    {{-- One notice for every month waiting to be closed (oldest first): one notice per month stacked up and pushed the page down. --}}
    @if ($readyToClose->count() === 1)
        @php
            $waitingMonth = $readyToClose->first();
        @endphp
        <x-ui.notice variant="warning">
            <strong>{{ $waitingMonth->format('F Y') }} is ready to close.</strong> Its reading round is over: estimate any meters still unread, check its bill texts, then close it.
            <x-slot:actions><flux:button size="sm" :href="route('admin.billing.run', ['month' => $waitingMonth->format('Y-m')])" wire:navigate>Open {{ $waitingMonth->format('F Y') }}</flux:button></x-slot:actions>
        </x-ui.notice>
    @elseif ($readyToClose->isNotEmpty())
        @php
            // "July, August and September 2026" within one year; "November 2026 and January 2027" across years.
            $oneYear = $readyToClose->map(fn (CarbonImmutable $m) => $m->year)->unique()->count() === 1;
            $waitingNames = $readyToClose->map(fn (CarbonImmutable $m) => $m->format($oneYear ? 'F' : 'F Y'))->join(', ', ' and ').($oneYear ? ' '.$readyToClose->first()->format('Y') : '');
        @endphp
        <x-ui.notice variant="warning">
            <strong>{{ $readyToClose->count() }} months are ready to close: {{ $waitingNames }}.</strong> Their reading rounds are over: for each, estimate any meters still unread, check its bill texts, then close it.
            <x-slot:actions>
                @foreach ($readyToClose as $waitingMonth)
                    <flux:button size="sm" :href="route('admin.billing.run', ['month' => $waitingMonth->format('Y-m')])" wire:navigate>Open {{ $waitingMonth->format($oneYear ? 'F' : 'M Y') }}</flux:button>
                @endforeach
            </x-slot:actions>
        </x-ui.notice>
    @endif
    @if ($heldElsewhere->isNotEmpty())
        <x-ui.notice variant="info">
            Bill texts are also waiting for approval for {{ $heldElsewhere->map(fn ($row) => CarbonImmutable::parse(substr((string) $row->period, 0, 10))->format('F Y').' ('.$row->texts.', first due '.CarbonImmutable::parse($row->first_due)->format('j M').')')->join(', ', ' and ') }}.
            <x-slot:actions><flux:button size="sm" :href="route('admin.messages.bills')" wire:navigate>Review texts</flux:button></x-slot:actions>
        </x-ui.notice>
    @endif

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <x-ui.stat label="Status"><x-ui.status-badge :status="$summary['status'] === 'CLOSED' ? 'CLOSED' : 'OPEN'" /></x-ui.stat>
        <x-ui.stat label="Bills issued">{{ number_format($summary['bills']) }}</x-ui.stat>
        <x-ui.stat label="Total billed" class="col-span-2 lg:col-span-1"><x-ui.money :amount="(string) ($summary['total_charges'])" /></x-ui.stat>
        {{-- While the round runs these are simply not read yet: orange on its first day (118 "missing") alarmed for nothing. --}}
        @if ($summary['status'] !== 'CLOSED' && ! $roundDone)
            <x-ui.stat label="Still to read" :hint="'Round ends '.\App\Support\ReadingRound::doneFrom($periodDate)->subDay()->format('j M')">{{ number_format($summary['missing_readings']) }}</x-ui.stat>
        @else
            <x-ui.stat label="Connections missing a reading" :tone="$summary['missing_readings'] > 0 ? 'warning' : null">{{ number_format($summary['missing_readings']) }}</x-ui.stat>
        @endif
        <x-ui.stat label="Bills on estimated readings" :tone="$summary['estimated'] > 0 ? 'warning' : null" :highlight="$summary['estimated'] > 0">{{ number_format($summary['estimated']) }}</x-ui.stat>
    </div>

    @if ($summary['bills'] > 0)
        <section class="flex flex-wrap items-end gap-3 rounded-xl border border-line bg-white p-4" aria-label="Print or export this month's bills">
            <flux:select wire:model.live="zone" label="Zone" class="w-56">
                <flux:select.option value="">All zones</flux:select.option>
                @foreach ($zones as $name)<flux:select.option :value="$name">{{ $name }}</flux:select.option>@endforeach
            </flux:select>
            <flux:button icon="printer" :href="route('admin.billing.run.bills.print', ['month' => $month] + ($zone !== '' ? ['zone' => $zone] : []))" target="_blank">Print all bills</flux:button>
            <flux:button icon="arrow-down-tray" wire:click="exportBills">Export bills (CSV)</flux:button>
            @if (\App\Support\ReportXlsx::installed())
                <flux:button icon="table-cells" wire:click="exportBillsExcel">Download Excel</flux:button>
            @endif
            @if (\App\Support\Typst::installed())
                {{-- Each billed customer's full statement, in delivery order, to go out with the bills. --}}
                <flux:button icon="document-text" :href="route('admin.billing.run.statements.pdf', ['month' => $month] + ($zone !== '' ? ['zone' => $zone] : []))">Statements (PDF)</flux:button>
            @endif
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

    <section class="space-y-3 rounded-xl border border-line bg-white p-5" aria-labelledby="missing-readings">
        <flux:heading level="2" id="missing-readings" size="lg">Missing billing readings · {{ $periodLabel }}</flux:heading>
        @if ($missing->total() === 0)
            <flux:text>{{ $summary['bills'] > 0 ? 'Every active connection has a billing reading or bill for this month.' : 'No connection was due a bill in this month, and none was issued.' }}</flux:text>
        @else
            <flux:text>Not read yet this month. Recording a reading issues the bill. A meter that cannot be read can be billed on an estimate, marked as estimated.</flux:text>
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
            <x-ui.confirm name="confirm-estimate-one" title="Estimate {{ $estimateConnection?->customer?->name ?? 'this customer' }}'s {{ $periodLabel }} bill?" action="confirmEstimate" confirmLabel="Issue estimated bill">
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                    <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $estimateConnection?->customer?->name }} · {{ $estimateConnection?->customer?->customer_number }}</dd>
                    <dt class="text-zinc-500">Connection</dt><dd>{{ $estimateConnection?->connection_number }}</dd>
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

    {{-- One line, not every text in full: 16 texts made the page over 7,000px tall on a phone with Close month at
         the bottom, and Bill texts shows them better (why each was held, the reading beside the meter's usual use). --}}
    @if ($heldCount > 0)
        <x-ui.notice variant="warning">
            <strong>{{ number_format($heldCount) }} bill {{ Str::plural('text', $heldCount) }} for {{ $periodLabel }} {{ $heldCount === 1 ? 'is' : 'are' }} waiting for approval.</strong>
            @if ($heldFirstDue) A text not sent by its bill's due date is dropped: the first is due {{ CarbonImmutable::parse($heldFirstDue)->format('j M Y') }}.@endif
            <x-slot:actions>
                <flux:button size="sm" variant="primary" :href="route('admin.messages.bills', ['month' => $month])" wire:navigate>Review texts</flux:button>
                <flux:modal.trigger name="confirm-send-texts">
                    <flux:button size="sm" icon="paper-airplane">Send all {{ number_format($heldCount) }}</flux:button>
                </flux:modal.trigger>
            </x-slot:actions>
        </x-ui.notice>
        <x-ui.confirm name="confirm-send-texts" title="Send {{ number_format($heldCount) }} bill {{ Str::plural('text', $heldCount) }}?" action="sendTexts({{ (int) $this->heldTexts()->max('id') }})" confirmLabel="Send texts">
            <p>These texts were held so their bills could be checked first. Every bill text for {{ $periodLabel }} still waiting is sent now, with each account's latest balance unless you edited it. Texts cannot be recalled once sent.</p>
        </x-ui.confirm>
    @endif

    @if ($review !== null)
        {{-- bill-review: the month's bills ranked by the money at stake if they are wrong, checked before their texts go out. --}}
        <section class="space-y-3 rounded-xl border border-line bg-white p-5" aria-labelledby="bills-to-check">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <flux:heading level="2" id="bills-to-check" size="lg">Bills worth checking first · {{ $periodLabel }}</flux:heading>
                <flux:button size="sm" icon="arrow-path" wire:click="reviewBills" wire:loading.attr="disabled" wire:target="reviewBills">Check again</flux:button>
            </div>
            <flux:text>Bills that look unusual, most money first. Not always mistakes: check the reading before the text goes out.</flux:text>
            @if ($review['last'] === null)
                <flux:text>Not checked yet. Bills are checked each morning at 06:20 and after missing readings are estimated; press Check again to check now.</flux:text>
            @else
                <flux:text class="text-sm">
                    Checked {{ $review['last']->reviewed_at->timezone(BusinessDate::timezone())->format('j M H:i') }}: {{ number_format($review['last']->bills_reviewed) }} {{ Str::plural('bill', $review['last']->bills_reviewed) }},
                    {{ $review['last']->flagged === 0 ? 'none stands out.' : number_format($review['last']->flagged).' worth checking first'.($review['last']->flagged > $review['findings']->count() + $review['changed'] ? ' (the '.($review['findings']->count() + $review['changed']).' with most at stake listed).' : '.') }}
                    @if ($review['changed'] > 0) {{ $review['changed'] }} {{ $review['changed'] === 1 ? 'bill was' : 'bills were' }} corrected since and {{ $review['changed'] === 1 ? 'is' : 'are' }} left out until the next check. @endif
                </flux:text>
                @if ($review['findings']->isNotEmpty())
                    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                        <table class="ba-table ba-table-stack w-full text-sm">
                            <thead><tr><th scope="col">#</th><th scope="col">Customer</th><th scope="col">Bill</th><th scope="col" class="text-right">At stake</th><th scope="col">Why check</th><th scope="col">Text</th></tr></thead>
                            <tbody>
                                @foreach ($review['findings'] as $finding)
                                    <tr wire:key="review-{{ $finding->bill_id }}">
                                        <td data-label="#" class="tabular-nums">{{ $finding->rank }}</td>
                                        <td data-label="Customer"><a class="font-medium text-accent underline-offset-2 hover:underline" href="{{ route('admin.billing.accounts.show', $finding->customer_id) }}" wire:navigate>{{ $finding->customer_name }}</a><span class="block text-xs text-zinc-500">{{ $finding->connection_number }}</span></td>
                                        <td data-label="Bill" class="tabular-nums">{{ $finding->bill_number }}<span class="block text-xs text-zinc-500">{{ \App\Support\Decimal::quantity((string) $finding->consumption) }} m³ · <x-ui.money :amount="(string) $finding->total_charges" /></span></td>
                                        <td data-label="At stake" class="text-right tabular-nums"><x-ui.money :amount="(string) $finding->at_stake" whole /></td>
                                        <td data-label="Why check" class="min-w-64 !whitespace-normal"><ul class="space-y-1">
                                            @foreach ($finding->reasons as $reason)
                                                <li>{{ $reason['detail'] ?? '' }}</li>
                                            @endforeach
                                        </ul></td>
                                        <td data-label="Text">
                                            @if ($finding->text_held)
                                                <a class="text-accent underline-offset-2 hover:underline" href="{{ route('admin.messages.bills', ['month' => $month, 'order' => 'risk']) }}" wire:navigate>Waiting for approval</a>
                                            @else
                                                <span class="text-zinc-500">Not held for approval</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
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
                                <td data-label="Customer"><a class="font-medium text-accent underline-offset-2 hover:underline" href="{{ route('admin.billing.accounts.show', $bill->customer_id) }}" wire:navigate>{{ $bill->customer_name }}</a></td>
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

    <section class="space-y-3 rounded-xl border border-line bg-white p-5" aria-labelledby="month-close">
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
        @elseif ($summary['bills'] === 0 && $summary['missing_readings'] === 0)
            <flux:heading level="2" id="month-close" size="lg">Close {{ $periodLabel }}</flux:heading>
            <flux:text>No bills were issued for this month, so there is nothing to close.</flux:text>
        @else
            <flux:heading level="2" id="month-close" size="lg">Close {{ $periodLabel }}</flux:heading>
            <flux:text>After closing, no bill for this month can be added or changed, nor its reading corrected. Later corrections are made as account adjustments.</flux:text>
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
                @if ($heldCount > 0)
                    <x-ui.notice variant="warning">{{ number_format($heldCount) }} bill {{ Str::plural('text', $heldCount) }} for {{ $periodLabel }} {{ $heldCount === 1 ? 'has' : 'have' }} not been sent. Closing does not send {{ $heldCount === 1 ? 'it' : 'them' }}: approve or skip {{ $heldCount === 1 ? 'it' : 'them' }} on Bill texts before the due date.</x-ui.notice>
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
        <section class="space-y-2 rounded-xl border border-line bg-white p-5" aria-labelledby="month-history">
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
