<?php

use App\Bank\BankReconciliation;
use App\Bank\BankStatementReader;
use App\Bank\StatementFormats;
use App\Models\BankAccount;
use App\Models\BankStatementImport;
use App\Services\BankStatementService;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * Financial reports → Bank statement: import the bank account's statement and hold it against the cash deposits
 * (Cash-up) and payments recorded with the Bank method (BankReconciliation). Staff can confirm a suggested match
 * or record money nobody recorded as a customer's payment (through PaymentService). Administrators only.
 */
new class extends Component
{
    use WithFileUploads;

    public ?int $accountId = null;

    public bool $addingAccount = false;

    public string $accountName = '';

    public string $accountBank = '';

    public string $accountNumber = '';

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $statement = null;

    /** @var list<string> the uploaded statement's column names, when its layout is not one the app knows */
    public array $headers = [];

    /** @var array<string, string> role => column name */
    public array $mapping = [];

    public string $month = '';

    public ?int $recordingLineId = null;

    public string $customerNumber = '';

    public string $paymentReference = '';

    /** Recording a line although recorded money of the same amount may be it (with why: a different payment). */
    public bool $recordAnyway = false;

    public string $differentReason = '';

    /** The suggested match the open confirmation is about (set by reviewMatch, never from the browser). */
    #[Locked]
    public ?int $matchLineId = null;

    #[Locked]
    public string $matchType = '';

    #[Locked]
    public ?int $matchRecordId = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->month = BusinessDate::today()->format('Y-m');
        $this->accountId = BankAccount::query()->orderBy('id')->value('id');
        $this->addingAccount = $this->accountId === null;
    }

    // A month typed or put in by hand is checked, never passed to the date parser raw.
    public function updatedMonth(): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m', $this->month);
        if ($date === false || $date->format('Y-m') !== $this->month || $this->month > BusinessDate::today()->format('Y-m')) {
            $this->month = BusinessDate::today()->format('Y-m');
        }
    }

    public function updatedAccountId(): void
    {
        $this->reset('headers', 'mapping');
    }

    public function addAccount(BankStatementService $service): void
    {
        $this->resetValidation();
        $account = $service->addAccount($this->accountName, $this->accountBank ?: null, $this->accountNumber, Auth::user());
        $this->accountId = $account->id;
        $this->reset('accountName', 'accountBank', 'accountNumber', 'addingAccount');
        $this->dispatch('toast', message: 'Bank account added.', type: 'success');
    }

    public function import(BankStatementService $service, BankStatementReader $reader): void
    {
        $this->resetValidation();
        $this->validate(['statement' => ['required', 'file', 'max:5120']], ['statement.required' => 'Choose the statement (CSV) to import.']);
        $account = $this->account();
        try {
            $import = $service->import($account, $this->statement, Auth::user());
        } catch (ValidationException $refused) {
            // A layout the app does not know: offer the file's columns to choose from, once for this account.
            if (str_contains((string) collect($refused->errors())->flatten()->first(), 'Choose its columns') || str_contains((string) collect($refused->errors())->flatten()->first(), 'columns chosen')) {
                $this->headers = $reader->headerCandidates((string) $this->statement->getRealPath());
                $this->mapping = array_map(fn ($label): string => (string) $label, array_filter($account->column_mapping ?? []));
            }
            throw $refused;
        }
        $this->reset('statement', 'headers', 'mapping');
        $this->month = $import->last_date->format('Y-m');
        $this->dispatch('toast', type: 'success', message: 'Statement imported: '.$import->lines_read.' lines, '.$import->lines_new.' new'
            .($import->lines_new < $import->lines_read ? ' ('.($import->lines_read - $import->lines_new).' were already imported)' : '').'.');
    }

    public function saveMappingAndImport(BankStatementService $service, BankStatementReader $reader): void
    {
        $this->resetValidation();
        $service->saveMapping($this->account(), $this->mapping, Auth::user());
        $this->import($service, $reader);
    }

    /** Shows the line and the record side by side before a match is confirmed. */
    public function reviewMatch(int $lineId, string $type, int $recordId): void
    {
        $this->resetValidation();
        [$this->matchLineId, $this->matchType, $this->matchRecordId] = [$lineId, $type === 'deposit' ? 'deposit' : 'payment', $recordId];
        Flux::modal('confirm-match')->show();
    }

    public function confirmMatch(BankStatementService $service): void
    {
        if ($this->matchLineId === null || $this->matchRecordId === null) {
            return;
        }
        $service->confirm($this->matchLineId, $this->matchType, $this->matchRecordId, Auth::user());
        Flux::modal('confirm-match')->close();
        $this->reset('matchLineId', 'matchType', 'matchRecordId');
        $this->dispatch('toast', message: 'Match confirmed.', type: 'success');
    }

    public function unconfirm(BankStatementService $service, int $lineId): void
    {
        $service->unconfirm($lineId, Auth::user());
        $this->dispatch('toast', message: 'Match taken back.', type: 'success');
    }

    public function startRecording(int $lineId): void
    {
        $this->resetValidation();
        $line = \App\Models\BankStatementLine::query()->findOrFail($lineId);
        [$this->recordingLineId, $this->customerNumber, $this->paymentReference] = [$lineId, '', (string) $line->reference];
        $this->reset('recordAnyway', 'differentReason');
    }

    /** Checks the customer and reference, then asks to confirm (it records money on a customer's account). */
    public function reviewPayment(BankStatementService $service): void
    {
        $this->resetValidation();
        $service->customer($this->customerNumber);
        if (trim($this->paymentReference) === '') {
            throw ValidationException::withMessages(['paymentReference' => 'Enter the bank reference for the payment.']);
        }
        if ($this->recordAnyway && trim($this->differentReason) === '') {
            throw ValidationException::withMessages(['differentReason' => 'Say why this is a different payment (at least '.BankStatementService::MIN_DIFFERENT_REASON.' characters).']);
        }
        if ($this->recordingLineId !== null) {
            $service->reviewRecording($this->recordingLineId, $this->differentPayment());
        }
        Flux::modal('record-bank-payment')->show();
    }

    public function recordPayment(BankStatementService $service): void
    {
        if ($this->recordingLineId === null) {
            return;
        }
        $result = $service->recordPayment($this->recordingLineId, $service->customer($this->customerNumber), $this->paymentReference, Auth::user(), $this->differentPayment());
        Flux::modal('record-bank-payment')->close();
        $this->reset('recordingLineId', 'customerNumber', 'paymentReference', 'recordAnyway', 'differentReason');
        $result instanceof \App\Models\ApprovalRequest
            ? $this->dispatch('toast', message: 'Sent to the other administrator to approve (see Approvals). The line is held for this payment until then.', type: 'success')
            : $this->dispatch('toast', message: 'Payment '.$result->payment_number.' recorded.', type: 'success');
    }

    private function differentPayment(): ?string
    {
        return $this->recordAnyway ? $this->differentReason : null;
    }

    public function exportCsv(BankReconciliation $reconciliation): StreamedResponse
    {
        [$from, $to] = $this->period();
        $report = $reconciliation->period($from, $to);

        return \App\Support\Csv::download('bank-reconciliation-'.$this->month.'.csv', function ($out) use ($report): void {
            \App\Support\Csv::row($out, BankReconciliation::EXPORT_COLUMNS);
            foreach (BankReconciliation::rows($report) as $row) {
                \App\Support\Csv::row($out, $row);
            }
        });
    }

    public function exportExcel(BankReconciliation $reconciliation, \App\Queries\ReportWorkbooks $workbooks): ?StreamedResponse
    {
        [$from, $to] = $this->period();
        $download = \App\Support\ReportXlsx::download('bank-reconciliation-'.$this->month.'.xlsx', $workbooks->bankReconciliation($reconciliation->period($from, $to)), Auth::user());
        if ($download === null) {
            $this->dispatch('toast', type: 'error', message: 'The Excel file could not be made. The CSV download still works.');
        }

        return $download;
    }

    private function account(): BankAccount
    {
        return BankAccount::query()->find($this->accountId)
            ?? throw ValidationException::withMessages(['statement' => 'Add the bank account first.']);
    }

    /** @return array{string, string} the month's first and last day */
    private function period(): array
    {
        $this->updatedMonth();
        $first = CarbonImmutable::parse($this->month.'-01');

        return [$first->toDateString(), $first->endOfMonth()->toDateString()];
    }

    /** @return array<string, mixed> */
    public function with(BankReconciliation $reconciliation): array
    {
        [$from, $to] = $this->period();
        $recording = $this->recordingLineId !== null ? \App\Models\BankStatementLine::query()->find($this->recordingLineId) : null;
        $report = $reconciliation->period($from, $to);
        $matchLine = $this->matchLineId !== null ? \App\Models\BankStatementLine::query()->with('account:id,name')->find($this->matchLineId) : null;

        return [
            'accounts' => BankAccount::query()->orderBy('name')->get(['id', 'name', 'bank']),
            'imports' => BankStatementImport::query()->with('account:id,name')->latest('id')->limit(5)->get(),
            'report' => $report,
            'recording' => $recording,
            // Recorded money of the same amount that may be the line being recorded (recording it would count it twice).
            'sameMoney' => $recording !== null && $recording->payment_id === null && $recording->cash_deposit_id === null
                ? (($same = app(BankStatementService::class)->sameMoney($recording)) !== null ? BankStatementService::sameMoneyNote($same) : null) : null,
            // Lines held by a request waiting for the other administrator: line id => what is waiting.
            'waiting' => \App\Models\ApprovalRequest::query()->with(['customer:id,customer_number,name', 'requester:id,name'])->where('status', \App\Models\ApprovalRequest::PENDING)
                ->whereIn('bank_statement_line_id', array_column($report['not_recorded'], 'id'))->get()->keyBy('bank_statement_line_id'),
            'needsApproval' => $recording !== null && app(\App\Services\ApprovalService::class)->needed((string) $recording->amount, Auth::user()),
            'matchLine' => $matchLine,
            'matchPayment' => $matchLine !== null && $this->matchType === 'payment' ? \App\Models\Payment::query()->with('customer:id,customer_number,name')->find($this->matchRecordId) : null,
            'matchDeposit' => $matchLine !== null && $this->matchType === 'deposit' ? \Illuminate\Support\Facades\DB::table('cash_deposits')->where('id', $this->matchRecordId)->first() : null,
            'recordingCustomer' => $recording !== null && trim($this->customerNumber) !== '' ? rescue(fn () => app(BankStatementService::class)->customer($this->customerNumber), null, false) : null,
        ];
    }
};
?>

<div class="space-y-6">
    <flux:text>Import the bank account's statement and hold it against the cash deposits (Cash-up) and payments recorded with the Bank method. Recorded money the statement does not show is listed first: it is worth a look.</flux:text>

    <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4">
        <div class="flex flex-wrap items-end gap-3">
            @if ($accounts->isNotEmpty())
                <flux:select wire:model.live="accountId" label="Bank account" class="w-64">
                    @foreach ($accounts as $account)
                        <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            @unless ($addingAccount)
                <flux:button size="sm" wire:click="$set('addingAccount', true)">Add a bank account</flux:button>
            @endunless
        </div>
        @if ($addingAccount)
            <form wire:submit="addAccount" class="flex flex-wrap items-end gap-3">
                <flux:input wire:model="accountName" label="Account name" placeholder="e.g. Equity current account" />
                <flux:select wire:model="accountBank" label="Bank" class="w-48">
                    <flux:select.option value="">Choose…</flux:select.option>
                    @foreach (StatementFormats::BANKS as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="accountNumber" label="Account number (optional)" />
                <flux:button type="submit" variant="primary">Add account</flux:button>
            </form>
        @endif

        @if ($accountId !== null)
            <form wire:submit="import" class="flex flex-wrap items-end gap-3">
                <flux:input type="file" wire:model="statement" label="Statement (CSV from online banking)" accept=".csv,.txt" />
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="statement,import">Import statement</flux:button>
            </form>
            @error('statement') <x-ui.notice variant="error">{{ $message }}</x-ui.notice> @enderror
            @if ($headers !== [])
                <form wire:submit="saveMappingAndImport" class="space-y-3 rounded-lg border border-line p-3">
                    <flux:text>Choose which column holds each item. This is kept for this account, so its next statements are read the same way.</flux:text>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach (StatementFormats::ROLE_LABELS as $role => $label)
                            <flux:select wire:model="mapping.{{ $role }}" :label="$label">
                                <flux:select.option value="">Not in this statement</flux:select.option>
                                @foreach ($headers as $header)
                                    <flux:select.option :value="$header">{{ $header }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endforeach
                    </div>
                    @error('mapping') <x-ui.notice variant="error">{{ $message }}</x-ui.notice> @enderror
                    <flux:button type="submit" variant="primary">Keep these columns and import</flux:button>
                </form>
            @endif
        @endif
        @if ($imports->isNotEmpty())
            <details class="text-sm">
                <summary class="cursor-pointer">Statements imported recently</summary>
                <ul class="mt-2 space-y-1">
                    @foreach ($imports as $import)
                        <li>{{ $import->account?->name }}: {{ $import->first_date->format('j M Y') }} to {{ $import->last_date->format('j M Y') }} · {{ StatementFormats::label($import->format) }} · {{ $import->lines_read }} lines, {{ $import->lines_new }} new · {{ $import->file_name }}
                            @if ($import->sha256)<span class="block break-all font-mono text-xs text-zinc-500">File SHA-256: {{ $import->sha256 }}</span>@endif
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>

    <div class="flex flex-wrap items-end gap-2">
        <flux:input type="month" wire:model.live="month" label="Month" />
        <flux:button icon="arrow-down-tray" wire:click="exportCsv">Download CSV</flux:button>
        @if (\App\Support\ReportXlsx::installed())
            <flux:button icon="table-cells" wire:click="exportExcel">Download Excel</flux:button>
        @endif
    </div>
    @error('match') <x-ui.notice variant="error">{{ $message }}</x-ui.notice> @enderror

    @php($t = $report['totals'])
    @if ($report['accounts'] === [] && $report['not_on_statement'] === [] && $report['not_covered'] === [])
        <x-ui.empty title="No statement lines or bank money recorded this month">Import the month's statement to check it.</x-ui.empty>
    @else
        @if ($report['accounts'] !== [])
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <thead><tr><th scope="col">Account</th><th scope="col" class="text-right">Opening balance</th><th scope="col" class="text-right">Money in</th><th scope="col" class="text-right">Money out</th><th scope="col" class="text-right">Closing balance</th></tr></thead>
                    <tbody>
                        @foreach ($report['accounts'] as $account)
                            <tr>
                                <td data-label="Account">{{ $account['name'] }} ({{ $account['lines'] }} lines)
                                    @foreach ($account['gaps'] as $gap)
                                        <span class="block text-xs text-amber-800">Check: the balance on {{ \Carbon\Carbon::parse($gap['on'])->format('j M') }} does not follow from {{ \Carbon\Carbon::parse($gap['after'])->format('j M') }}'s. A statement for the days between may not be imported.</span>
                                    @endforeach
                                </td>
                                <td data-label="Opening balance" class="text-right"><x-ui.money :amount="$account['opening']" /></td>
                                <td data-label="Money in" class="text-right"><x-ui.money :amount="$account['money_in']" /></td>
                                <td data-label="Money out" class="text-right"><x-ui.money :amount="$account['money_out']" /></td>
                                <td data-label="Closing balance" class="text-right"><x-ui.money :amount="$account['closing']" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.stat label="Money in on the statement">
                <x-ui.money :amount="$t['statement_in']" />
                <x-slot:hint>matched <x-ui.money :amount="$t['matched_in']" /> · to confirm <x-ui.money :amount="$t['suggested_in']" /> · not recorded <x-ui.money :amount="$t['not_recorded_in']" /> · interest <x-ui.money :amount="$t['interest_in']" /></x-slot:hint>
            </x-ui.stat>
            <x-ui.stat label="Recorded as banked (deposits and bank payments)" :tone="\App\Support\Decimal::compare($t['not_on_statement'], '0') > 0 ? 'warning' : null">
                <x-ui.money :amount="$t['recorded']" />
                <x-slot:hint>matched <x-ui.money :amount="$t['matched_recorded']" /> · to confirm <x-ui.money :amount="$t['suggested_recorded']" /> · not on the statement <x-ui.money :amount="$t['not_on_statement']" /> · not yet on a statement <x-ui.money :amount="$t['not_covered']" /></x-slot:hint>
            </x-ui.stat>
        </div>

        @if ($report['not_on_statement'] !== [])
            <section class="space-y-2">
                <flux:heading level="2" size="lg">Recorded, not on the statement ({{ count($report['not_on_statement']) }})</flux:heading>
                <flux:text>Worth a look: no statement line accounts for these. The deposit may be missing or short at the bank, or the slip or amount typed differently.</flux:text>
                <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <thead><tr><th scope="col">Recorded</th><th scope="col">Date</th><th scope="col" class="text-right">Amount</th><th scope="col">Closest on the statement</th></tr></thead>
                        <tbody>
                            @foreach ($report['not_on_statement'] as $item)
                                <tr wire:key="missing-{{ $item['type'] }}-{{ $item['id'] }}">
                                    <td data-label="Recorded">
                                        @if ($item['customer_id'])<a class="underline" href="{{ route('admin.billing.accounts.show', $item['customer_id']) }}" wire:navigate>{{ $item['label'] }}</a> · {{ $item['customer'] }}@else{{ $item['label'] }}@endif
                                    </td>
                                    <td data-label="Date">{{ \Carbon\Carbon::parse($item['date'])->format('j M Y') }}</td>
                                    <td data-label="Amount" class="text-right"><x-ui.money :amount="$item['amount']" /></td>
                                    <td data-label="Closest on the statement" class="whitespace-normal">
                                        @if ($item['split'])
                                            Check: two lines add up to it:
                                            @foreach ($item['split'] as $line)
                                                <x-ui.money :amount="$line['amount']" /> on {{ \Carbon\Carbon::parse($line['posted_on'])->format('j M') }}{{ $loop->last ? '.' : ' and' }}
                                            @endforeach
                                            Not matched automatically.
                                        @elseif ($item['near'])
                                            {{ $item['near']['note'] }}: {{ $item['near']['line']['description'] }}
                                        @else
                                            No line comes close.
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($report['not_recorded'] !== [])
            <section class="space-y-2">
                <flux:heading level="2" size="lg">On the statement, not recorded ({{ count($report['not_recorded']) }})</flux:heading>
                <flux:text>Money in with no deposit or bank payment recorded for it, such as a customer paying straight into the bank. Record it as the customer's payment, or record the deposit on Cash-up.</flux:text>
                <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <thead><tr><th scope="col">Date</th><th scope="col">Description</th><th scope="col" class="text-right">Amount</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                        <tbody>
                            @foreach ($report['not_recorded'] as $line)
                                <tr wire:key="unknown-{{ $line['id'] }}">
                                    <td data-label="Date">{{ \Carbon\Carbon::parse($line['posted_on'])->format('j M Y') }}</td>
                                    <td data-label="Description" class="whitespace-normal">{{ $line['description'] }}@if ($line['reference']) · {{ $line['reference'] }}@endif
                                        @if ($line['split_of'])<span class="block text-xs text-amber-800">Check: with another line, it adds up to {{ $line['split_of']['label'] }}.</span>@endif
                                    </td>
                                    <td data-label="Amount" class="text-right"><x-ui.money :amount="$line['amount']" /></td>
                                    <td data-label="Action">
                                        @if ($waiting->has($line['id']))
                                            <span class="text-xs text-zinc-600">Waiting for approval: {{ $waiting[$line['id']]->customer?->customer_number }}, asked by {{ $waiting[$line['id']]->requester?->name }}. See Approvals.</span>
                                        @elseif ($recordingLineId === $line['id'])
                                            @if ($sameMoney)
                                                <x-ui.notice variant="warning">{{ $sameMoney }}</x-ui.notice>
                                            @endif
                                            <form wire:submit="reviewPayment" class="flex flex-wrap items-end gap-2">
                                                <flux:input wire:model="customerNumber" label="Customer number" size="sm" />
                                                <flux:input wire:model="paymentReference" label="Bank reference" size="sm" />
                                                @if ($sameMoney || $recordAnyway)
                                                    <flux:checkbox wire:model.live="recordAnyway" label="Record anyway: this is a different payment" />
                                                    @if ($recordAnyway)
                                                        <flux:input wire:model="differentReason" label="Why it is a different payment" size="sm" />
                                                    @endif
                                                @endif
                                                <flux:button type="submit" size="sm" variant="primary">Record payment</flux:button>
                                                <flux:button type="button" size="sm" wire:click="$set('recordingLineId', null)">Cancel</flux:button>
                                            </form>
                                            @error('customerNumber') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                            @error('paymentReference') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                            @error('differentReason') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                            @unless ($sameMoney)
                                                @error('sameMoney') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                            @endunless
                                        @else
                                            <flux:button size="sm" wire:click="startRecording({{ $line['id'] }})">Record as a customer payment</flux:button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($report['suggested'] !== [])
            <section class="space-y-2">
                <flux:heading level="2" size="lg">To confirm ({{ count($report['suggested']) }})</flux:heading>
                <flux:text>The same amount within a few days, but not certain: confirm each that is the same money.</flux:text>
                <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <thead><tr><th scope="col">Statement line</th><th scope="col">Recorded</th><th scope="col" class="text-right">Amount</th><th scope="col">Why not certain</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                        <tbody>
                            @foreach ($report['suggested'] as $pair)
                                <tr wire:key="suggested-{{ $pair['line']['id'] }}">
                                    <td data-label="Statement line" class="whitespace-normal">{{ \Carbon\Carbon::parse($pair['line']['posted_on'])->format('j M Y') }} · {{ $pair['line']['description'] }}</td>
                                    <td data-label="Recorded">{{ $pair['item']['label'] }} · {{ \Carbon\Carbon::parse($pair['item']['date'])->format('j M Y') }}</td>
                                    <td data-label="Amount" class="text-right"><x-ui.money :amount="$pair['line']['amount']" /></td>
                                    <td data-label="Why not certain" class="whitespace-normal">{{ $pair['note'] }}</td>
                                    <td data-label="Action"><flux:button size="sm" wire:click="reviewMatch({{ $pair['line']['id'] }}, '{{ $pair['item']['type'] }}', {{ $pair['item']['id'] }})">Confirm match</flux:button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @foreach (['charges' => 'Bank charges', 'interest' => 'Interest', 'other_out' => 'Other money out'] as $key => $heading)
            @if ($report[$key] !== [])
                <section class="space-y-2">
                    <flux:heading level="2" size="lg">{{ $heading }} ({{ count($report[$key]) }})</flux:heading>
                    @if ($key === 'interest')
                        <flux:text>Credits taken for the bank's interest: the description starts with the bank's interest wording and the amount is under <x-ui.money :amount="StatementFormats::interestMax()" whole />. They are not matched to deposits or payments. Any other credit is listed under "On the statement, not recorded".</flux:text>
                    @endif
                    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                        <table class="ba-table ba-table-stack w-full text-sm">
                            <thead><tr><th scope="col">Date</th><th scope="col">Description</th><th scope="col" class="text-right">Amount</th>@if ($key !== 'interest')<th scope="col">Expense</th>@endif</tr></thead>
                            <tbody>
                                @foreach ($report[$key] as $line)
                                    <tr wire:key="{{ $key }}-{{ $line['id'] }}">
                                        <td data-label="Date">{{ \Carbon\Carbon::parse($line['posted_on'])->format('j M Y') }}</td>
                                        <td data-label="Description" class="whitespace-normal">{{ $line['description'] }}</td>
                                        <td data-label="Amount" class="text-right"><x-ui.money :amount="ltrim($line['amount'], '-')" /></td>
                                        @if ($key !== 'interest')
                                            <td data-label="Expense" class="whitespace-normal">{{ isset($line['expense']) ? 'Recorded: '.$line['expense']['label'] : 'Not recorded as an expense paid by bank' }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        @endforeach

        @if ($report['matched'] !== [])
            <details class="space-y-2">
                <summary class="cursor-pointer text-lg font-semibold">Matched ({{ count($report['matched']) }})</summary>
                <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <thead><tr><th scope="col">Statement line</th><th scope="col">Recorded</th><th scope="col" class="text-right">Amount</th><th scope="col">How</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                        <tbody>
                            @foreach ($report['matched'] as $pair)
                                <tr wire:key="matched-{{ $pair['line']['id'] }}">
                                    <td data-label="Statement line" class="whitespace-normal">{{ \Carbon\Carbon::parse($pair['line']['posted_on'])->format('j M Y') }} · {{ $pair['line']['description'] }}</td>
                                    <td data-label="Recorded">{{ $pair['item']['label'] }} · {{ \Carbon\Carbon::parse($pair['item']['date'])->format('j M Y') }}</td>
                                    <td data-label="Amount" class="text-right"><x-ui.money :amount="$pair['line']['amount']" /></td>
                                    <td data-label="How">{{ ['confirmed' => 'Confirmed', 'reference' => 'Same reference', 'amount and date' => 'Same amount and days'][$pair['how']] ?? $pair['how'] }}@if ($pair['note']) · {{ $pair['note'] }}@endif</td>
                                    <td data-label="Action">@if ($pair['how'] === 'confirmed')<button type="button" class="ba-tap text-xs underline" wire:click="unconfirm({{ $pair['line']['id'] }})">Take back</button>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif

        @if ($report['not_covered'] !== [])
            <flux:text>{{ count($report['not_covered']) }} recorded {{ Str::plural('deposit or payment', count($report['not_covered'])) }} (<x-ui.money :amount="$t['not_covered']" />) {{ count($report['not_covered']) === 1 ? 'is' : 'are' }} not yet covered by an imported statement (it needs one that runs {{ config('bank.match_days') }} days past the date). They are checked once that statement is imported.</flux:text>
        @endif
    @endif

    <x-ui.confirm name="record-bank-payment" title="Record this bank payment?" action="recordPayment" confirm-label="Record payment">
        @if ($recording && $recordingCustomer)
            <p>Record <x-ui.money :amount="(string) $recording->amount" /> paid into the bank on {{ $recording->posted_on->format('j M Y') }} as a bank payment by {{ $recordingCustomer->customer_number }} {{ $recordingCustomer->name }}, reference {{ $paymentReference }}.</p>
            <p>It is applied to their account like any payment, and the line is marked as recorded.</p>
            @if ($needsApproval)
                <p>It is <x-ui.money :amount="(string) config('billing.approval_threshold', '5000')" whole /> or more, so it goes to the other administrator to approve first (see Approvals). Nothing is recorded until they do.</p>
            @endif
            @if ($recordAnyway && trim($differentReason) !== '')
                <p>Recorded anyway as a different payment: {{ $differentReason }}</p>
            @endif
        @endif
    </x-ui.confirm>

    <x-ui.confirm name="confirm-match" title="Confirm this match?" action="confirmMatch" confirm-label="Confirm match">
        @if ($matchLine)
            <p>Statement line: {{ $matchLine->account?->name }}, {{ $matchLine->posted_on->format('j M Y') }}, <x-ui.money :amount="(string) $matchLine->amount" />, {{ $matchLine->description }}{{ $matchLine->reference ? ' · reference '.$matchLine->reference : '' }}.</p>
            @if ($matchPayment)
                <p>Recorded: bank payment {{ $matchPayment->payment_number }} by {{ $matchPayment->customer?->customer_number }} {{ $matchPayment->customer?->name }}, <x-ui.money :amount="(string) $matchPayment->amount" /> on {{ $matchPayment->paid_at->timezone(BusinessDate::timezone())->format('j M Y') }}, reference {{ $matchPayment->transaction_reference ?: '(none)' }}.</p>
            @elseif ($matchDeposit)
                <p>Recorded: cash deposit, slip {{ $matchDeposit->bank_reference }}, <x-ui.money :amount="(string) $matchDeposit->amount" /> on {{ \Carbon\Carbon::parse($matchDeposit->deposited_on)->format('j M Y') }}.</p>
            @endif
            <p>Confirm only if they are the same money. You can take it back later.</p>
        @endif
    </x-ui.confirm>
</div>
