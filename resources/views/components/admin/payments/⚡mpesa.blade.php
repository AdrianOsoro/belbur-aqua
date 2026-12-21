<?php

use App\Models\Customer;
use App\Models\MpesaImport;
use App\Models\MpesaTransaction;
use App\Mpesa\MpesaPayments;
use App\Mpesa\Paybills;
use App\Queries\CustomerDirectory;
use App\Services\FuzzyMatchService;
use App\Services\PaymentService;
use App\Support\Decimal;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Title('M-Pesa payments')] class extends Component
{
    use WithFileUploads, WithPagination;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $statement = null;

    /** Which Paybill the statement is for, asked only when customers are offered two. */
    public string $paybill = '';

    #[Locked]
    public ?int $importId = null;

    /** @var list<int> matched rows of the open statement the administrator wants to handle by hand */
    public array $hold = [];

    #[Locked]
    public ?int $assigningId = null;

    public string $customerSearch = '';

    public ?int $customerId = null;

    /** "bill_id:12" to send the payment to one charge first; empty for oldest charge first. */
    public string $target = '';

    public string $reason = '';

    #[Locked]
    public ?int $ignoringId = null;

    #[Locked]
    public ?int $splittingId = null;

    /** @var list<array{customer?: string, amount?: string}> customer or connection number and amount per part (as sent by the browser) */
    public array $parts = [];

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /** "Prompts sent": one status, or '' for all. */
    public string $promptStatus = '';

    public function updatedPromptStatus(): void
    {
        $this->resetPage('promptsPage');
    }

    // Not named upload(): that is Livewire's own file-upload helper in the browser ($wire.upload), so a form
    // calling it never reached the server.
    public function readStatement(MpesaPayments $mpesa): void
    {
        $this->validate(['statement' => ['required', 'file', 'max:5120']], ['statement.required' => 'Choose the statement file.']);
        $import = $mpesa->stageStatement($this->statement, Auth::user(), $this->paybill);
        $this->reset('statement', 'hold');
        $this->importId = $import->id;
    }

    public function recordStatement(MpesaPayments $mpesa): void
    {
        $import = MpesaImport::query()->findOrFail($this->importId);
        $result = $mpesa->recordImport($import, Auth::user(), array_map('intval', $this->hold));
        $this->reset('hold');
        Flux::modal('confirm-record-statement')->close();
        // Nothing of it left here: the same statement was opened again on another screen, which took its rows.
        if ($result['recorded'] + $result['already'] + $result['review'] === 0 && ($newer = MpesaImport::query()->where('id', '>', $import->id)->with('uploader:id,name')->latest('id')->first()) !== null) {
            $this->dispatch('toast', type: 'warning', message: 'Nothing recorded: '.($newer->uploader->name ?? 'another administrator').' opened a statement at '
                .$newer->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('H:i').' that took these rows. Record them from there, or from Needs attention below.');

            return;
        }
        $this->dispatch('toast', type: 'success', message: $result['recorded'].' M-Pesa '.($result['recorded'] === 1 ? 'payment' : 'payments').' recorded'
            .($result['already'] ? '; '.$result['already'].' already recorded by hand' : '')
            .($result['review'] ? '; '.$result['review'].' moved to Needs attention.' : '.'));
    }

    public function toggleHold(int $transactionId): void
    {
        $hold = array_map('intval', $this->hold);
        $this->hold = in_array($transactionId, $hold, true) ? array_values(array_diff($hold, [$transactionId])) : [...$hold, $transactionId];
    }

    public function closeStatement(): void
    {
        $this->reset('importId', 'hold');
    }

    public function startAssign(int $transactionId): void
    {
        $transaction = MpesaTransaction::query()->findOrFail($transactionId);
        $this->reset('customerSearch', 'target', 'reason', 'ignoringId');
        $this->resetValidation();
        $this->assigningId = $transaction->id;
        $this->customerId = $transaction->customer_id;
    }

    public function chooseCustomer(int $customerId): void
    {
        $this->customerId = Customer::query()->findOrFail($customerId)->id;
        $this->reset('customerSearch', 'target');
    }

    /**
     * Unmatched payments in list order, for working through them.
     *
     * @return list<int>
     */
    private function reviewQueue(): array
    {
        return array_values(array_map('intval', MpesaTransaction::query()->where('status', MpesaTransaction::NEEDS_REVIEW)
            ->orderBy('paid_at')->orderBy('id')->limit(500)->pluck('id')->all()));
    }

    /** Open the next unmatched payment after one is dealt with (or the first, from the dashboard). */
    private function openNext(?int $afterId = null): void
    {
        $queue = $this->reviewQueue();
        $next = $queue[0] ?? null;
        if ($afterId !== null) {
            $later = array_values(array_filter($queue, fn (int $id) => $id > $afterId));
            $next = $later[0] ?? ($queue[0] ?? null);
        }
        if ($next !== null) {
            $this->startAssign($next);
        } elseif ($afterId !== null) {
            $this->dispatch('toast', message: 'All done: every M-Pesa payment is matched.', type: 'success');
            $this->allDone = true;
        }
    }

    /** Shown once the last unmatched payment is dealt with. */
    public bool $allDone = false;

    public function mount(): void
    {
        if (request()->boolean('start')) {
            $this->openNext();
        }
    }

    public function assign(MpesaPayments $mpesa): void
    {
        $this->validate(['customerId' => ['required', 'integer']], ['customerId.required' => 'Choose the customer this payment is for.']);
        [$type, $id] = $this->target !== '' ? explode(':', $this->target) + [null, null] : [null, null];
        $row = MpesaTransaction::query()->findOrFail($this->assigningId);
        try {
            $transaction = $mpesa->assign($row, Customer::query()->findOrFail($this->customerId), Auth::user(),
                $type, $id !== null ? (int) $id : null, $this->reason !== '' ? $this->reason : null);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            // Dealt with by someone else meanwhile: its form row has left the queue, so the refusal is said here.
            if (! in_array($row->fresh()?->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true)) {
                $this->reset('assigningId', 'customerId', 'customerSearch', 'target', 'reason');
                $this->dispatch('toast', type: 'error', message: 'M-Pesa '.$row->trans_id.' was dealt with by someone else meanwhile: nothing recorded. See Recently dealt with.');

                return;
            }
            throw $exception;
        }
        $done = $this->assigningId;
        $this->reset('assigningId', 'customerId', 'customerSearch', 'target', 'reason');
        $this->dispatch('toast', type: 'success', message: $transaction->status === \App\Models\MpesaTransaction::ALREADY_RECORDED
            ? 'M-Pesa '.$transaction->trans_id.' was already recorded by hand: nothing more recorded. Next one is open.'
            : 'M-Pesa '.$transaction->trans_id.' recorded for '.$transaction->customer?->name.'. Next one is open.');
        $this->openNext($done);
    }

    public function startSplit(int $transactionId): void
    {
        $transaction = MpesaTransaction::query()->findOrFail($transactionId);
        $this->cancel();
        $this->splittingId = $transaction->id;
        // The customers the payer named ("10184 10723"), or the matched one and a blank line.
        $named = Customer::query()->whereIn('id', app(\App\Mpesa\AccountMatcher::class)->customersIn($transaction->account_reference))
            ->orderBy('customer_number')->pluck('customer_number')->all();
        $this->parts = count($named) >= 2
            ? array_values(array_map(fn ($number) => ['customer' => (string) $number, 'amount' => ''], $named))
            : [['customer' => $transaction->customer->customer_number ?? '', 'amount' => ''], ['customer' => '', 'amount' => '']];
    }

    public function addPart(): void
    {
        $this->parts[] = ['customer' => '', 'amount' => ''];
    }

    public function removePart(int $index): void
    {
        $parts = $this->parts;
        unset($parts[$index]);
        $this->parts = array_values($parts);
    }

    /** Check every split line names a customer, then open the confirmation; nothing is recorded until split(). */
    public function reviewSplit(\App\Mpesa\AccountMatcher $matcher): void
    {
        $this->resetValidation();
        $this->resolveSplit($matcher);
        Flux::modal('confirm-split')->show();
    }

    /** @return list<array{customer: Customer, amount: string}> */
    private function resolveSplit(\App\Mpesa\AccountMatcher $matcher): array
    {
        $resolved = [];
        foreach ($this->parts as $index => $part) {
            if (trim($part['customer'] ?? '') === '' && trim($part['amount'] ?? '') === '') {
                continue;
            }
            $customer = $matcher->customer($part['customer'] ?? '');
            if ($customer === null) {
                throw \Illuminate\Validation\ValidationException::withMessages(['split' => 'Line '.($index + 1).': no customer has the number "'.($part['customer'] ?? '').'".']);
            }
            $resolved[] = ['customer' => $customer, 'amount' => trim((string) preg_replace('/[,\s]|KES/i', '', $part['amount'] ?? ''))];
        }

        return $resolved;
    }

    public function split(MpesaPayments $mpesa, \App\Mpesa\AccountMatcher $matcher): void
    {
        $resolved = $this->resolveSplit($matcher);
        $transaction = $this->unlessDealtWith($this->splittingId, fn () => $mpesa->split(MpesaTransaction::query()->findOrFail($this->splittingId), $resolved, Auth::user()));
        if ($transaction === null) {
            return;
        }
        $this->cancel();
        Flux::modal('confirm-split')->close();
        $this->dispatch('toast', type: 'success', message: 'M-Pesa '.$transaction->trans_id.' recorded for '.count($resolved).' customers.');
    }

    /** The one-click action waiting in the confirmation: 'assign' to a suggested customer, or 'keep' as recorded. */
    #[Locked]
    public ?string $pendingAction = null;

    #[Locked]
    public ?int $pendingTransactionId = null;

    #[Locked]
    public ?int $pendingCustomerId = null;

    /** Open the confirmation for a suggested customer; nothing is recorded until confirmPending(). */
    public function askAssignTo(int $transactionId, int $customerId): void
    {
        $this->resetValidation();
        $this->pendingAction = 'assign';
        $this->pendingTransactionId = MpesaTransaction::query()->findOrFail($transactionId)->id;
        $this->pendingCustomerId = Customer::query()->findOrFail($customerId)->id;
        Flux::modal('confirm-mpesa-action')->show();
    }

    /** Open the confirmation for keeping a receipt's recorded amount. */
    public function askKeep(int $transactionId): void
    {
        $this->resetValidation();
        $this->pendingAction = 'keep';
        $this->pendingTransactionId = MpesaTransaction::query()->findOrFail($transactionId)->id;
        $this->pendingCustomerId = null;
        Flux::modal('confirm-mpesa-action')->show();
    }

    public function confirmPending(MpesaPayments $mpesa): void
    {
        [$action, $transactionId, $customerId] = [$this->pendingAction, $this->pendingTransactionId, $this->pendingCustomerId];
        $this->reset('pendingAction', 'pendingTransactionId', 'pendingCustomerId');
        Flux::modal('confirm-mpesa-action')->close();
        if ($action === 'assign' && $transactionId !== null && $customerId !== null) {
            $this->assignTo($transactionId, $customerId, $mpesa);
        } elseif ($action === 'keep' && $transactionId !== null) {
            $this->keepAsRecorded($transactionId, $mpesa);
        }
    }

    /** One click from a suggestion: record for that customer, oldest charge first. */
    public function assignTo(int $transactionId, int $customerId, MpesaPayments $mpesa): void
    {
        $transaction = $this->unlessDealtWith($transactionId, fn () => $mpesa->assign(MpesaTransaction::query()->findOrFail($transactionId), Customer::query()->findOrFail($customerId), Auth::user()));
        if ($transaction === null) {
            return;
        }
        $this->cancel();
        $this->openNext($transactionId);
        $this->dispatch('toast', type: 'success', message: $transaction->status === \App\Models\MpesaTransaction::ALREADY_RECORDED
            ? 'M-Pesa '.$transaction->trans_id.' was already recorded by hand: nothing more recorded.'
            : 'M-Pesa '.$transaction->trans_id.' recorded for '.$transaction->customer?->name.'.');
    }

    /**
     * Matched payments waiting in Needs attention (a statement left without recording, or Safaricom's), oldest first.
     *
     * @return \Illuminate\Database\Eloquent\Builder<MpesaTransaction>
     */
    private function waitingMatched(): \Illuminate\Database\Eloquent\Builder
    {
        return MpesaTransaction::query()->where('status', MpesaTransaction::MATCHED)->whereNotNull('customer_id')
            ->where(fn ($q) => $q->whereIn('source', ['C2B', 'STK'])->orWhere(fn ($q) => $q->whereNotNull('import_id')
                ->when($this->importId !== null, fn ($q) => $q->where('import_id', '!=', $this->importId))))
            ->orderBy('paid_at')->orderBy('id');
    }

    /** Record every matched payment waiting below for its customer, oldest charge first (after the confirmation). */
    public function recordMatched(MpesaPayments $mpesa): void
    {
        Flux::modal('confirm-record-matched')->close();
        [$recorded, $left] = [0, 0];
        foreach ($this->waitingMatched()->with('customer')->limit(200)->get() as $row) {
            /** @var MpesaTransaction $row */
            if ($row->customer === null) {
                continue;
            }
            try {
                $mpesa->assign($row, $row->customer, Auth::user());
                $recorded++;
            } catch (\Illuminate\Validation\ValidationException) {
                $left++; // dealt with meanwhile, or refused: it stays (or leaves) the list as it now stands
            }
        }
        $this->dispatch('toast', type: $left > 0 ? 'warning' : 'success', message: $recorded.' M-Pesa '.\Illuminate\Support\Str::plural('payment', $recorded).' recorded'
            .($left > 0 ? '; '.$left.' could not be: see Needs attention.' : '.'));
    }

    public function startIgnore(int $transactionId): void
    {
        $this->reset('assigningId', 'reason', 'splittingId', 'parts');
        $this->resetValidation();
        $this->ignoringId = MpesaTransaction::query()->findOrFail($transactionId)->id;
    }

    public function ignore(MpesaPayments $mpesa): void
    {
        $done = $this->ignoringId;
        if ($this->unlessDealtWith($this->ignoringId, function () use ($mpesa): bool {
            $mpesa->ignore(MpesaTransaction::query()->findOrFail($this->ignoringId), Auth::user(), $this->reason);

            return true;
        }) === null) {
            return;
        }
        $this->reset('ignoringId', 'reason');
        $this->openNext($done);
        $this->dispatch('toast', type: 'success', message: 'Marked as not a customer payment.');
    }

    public ?int $correctingId = null;

    public string $correctedAmount = '';

    public function keepAsRecorded(int $transactionId, MpesaPayments $mpesa): void
    {
        if ($this->unlessDealtWith($transactionId, fn () => $mpesa->keepAsRecorded(MpesaTransaction::query()->findOrFail($transactionId), Auth::user())) === null) {
            return;
        }
        $this->dispatch('toast', type: 'success', message: 'Kept as recorded.');
    }

    public function startCorrect(int $transactionId): void
    {
        $this->reset('assigningId', 'ignoringId', 'splittingId', 'parts', 'reason', 'correctedAmount');
        $this->resetValidation();
        $this->correctingId = MpesaTransaction::query()->findOrFail($transactionId)->id;
    }

    public function correctAmount(MpesaPayments $mpesa): void
    {
        if ($this->unlessDealtWith($this->correctingId, fn () => $mpesa->correctAmount(MpesaTransaction::query()->findOrFail($this->correctingId), $this->correctedAmount, Auth::user(), $this->reason)) === null) {
            return;
        }
        $this->reset('correctingId', 'correctedAmount', 'reason');
        $this->dispatch('toast', type: 'success', message: 'Receipt amount corrected.');
    }

    /**
     * Run an action on a receipt; when another administrator dealt with it meanwhile, its form row has left the
     * queue and the refusal drawn there was never seen: close the form and say so instead. Null when refused so.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T|null
     */
    private function unlessDealtWith(?int $transactionId, callable $action): mixed
    {
        try {
            return $action();
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $row = $transactionId !== null ? MpesaTransaction::query()->find($transactionId) : null;
            if ($row !== null && ! in_array($row->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true)) {
                $this->cancel();
                $this->dispatch('toast', type: 'error', message: 'M-Pesa '.$row->trans_id.' was dealt with by someone else meanwhile: nothing changed. See Recently dealt with.');

                return null;
            }
            throw $exception;
        }
    }

    public function cancel(): void
    {
        $this->reset('correctingId', 'correctedAmount');
        $this->reset('assigningId', 'ignoringId', 'splittingId', 'parts', 'customerId', 'customerSearch', 'target', 'reason');
        $this->resetValidation();
    }

    /** @return array<string, mixed> */
    public function with(CustomerDirectory $directory, PaymentService $payments, MpesaPayments $mpesa, FuzzyMatchService $fuzzy): array
    {
        $import = $this->importId !== null ? MpesaImport::query()->find($this->importId) : null;
        $chosen = $this->customerId !== null ? Customer::query()->find($this->customerId) : null;
        // Matched statement rows that were never confirmed are listed too (they were shown only while their
        // statement was open, so leaving the page lost them), except the statement on screen now.
        $queue = MpesaTransaction::query()->whereIn('status', [MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::MATCHED])
            ->where(fn ($q) => $q->where('status', MpesaTransaction::NEEDS_REVIEW)->orWhereIn('source', ['C2B', 'STK'])
                ->orWhere(fn ($q) => $q->whereNotNull('import_id')->when($import !== null, fn ($q) => $q->where('import_id', '!=', $import->id))))
            ->with('customer:id,name,customer_number')->orderBy('paid_at')->paginate(25, pageName: 'queuePage');

        return [
            'import' => $import,
            'matched' => $import?->transactions()->where('status', MpesaTransaction::MATCHED)->with('customer:id,name,customer_number')->orderBy('source_row')->get() ?? collect(),
            'others' => $import?->transactions()->whereNot('status', MpesaTransaction::MATCHED)->with('customer:id,name,customer_number')->orderBy('source_row')->limit(200)->get() ?? collect(),
            'queue' => $queue,
            // fuzzy-match's likely customers (hourly in office hours; none while it is not installed), for the rows on
            // this page, and the rows too many customers fit.
            'likely' => $fuzzy->suggestionsFor($unmatched = collect($queue->items())->where('status', MpesaTransaction::NEEDS_REVIEW)->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'manyFit' => $fuzzy->manyFitFor($unmatched),
            'waiting' => $this->waitingMatched()->toBase()->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total')->reorder()->first(),
            'recent' => MpesaTransaction::query()->whereIn('status', [MpesaTransaction::RECORDED, MpesaTransaction::IGNORED])
                ->with(['customer:id,name,customer_number', 'payment:id,payment_number,amount'])->latest('resolved_at')->limit(15)->get(),
            'imports' => MpesaImport::query()->with('uploader:id,name')->latest('id')->limit(5)->get(),
            'found' => $this->assigningId !== null && mb_strlen(trim($this->customerSearch)) >= 2 ? $directory->quickSearch($this->customerSearch, 8) : collect(),
            'chosen' => $chosen,
            'charges' => $chosen ? $payments->eligibleCharges($chosen, includeServiceFees: true)->limit(50)->get() : collect(),
            'automatic' => config('mpesa.c2b.enabled'),
            // How many customers use each Paybill, while two are offered.
            'paybills' => Paybills::two() ? Paybills::received(now()->subDays(30)) : [],
            'autoRecord' => config('mpesa.c2b.auto_record') && $mpesa->systemUser() !== null,
            'mpesa' => $mpesa,
            // M-Pesa prompts sent from customers' pages (App\Mpesa\PayPrompts), shown while prompts are on or any were sent.
            'prompts' => \App\Mpesa\PayPrompts::available() || \App\Models\MpesaPrompt::query()->exists()
                ? \App\Models\MpesaPrompt::query()->when($this->promptStatus !== '' && isset(\App\Models\MpesaPrompt::LABELS[$this->promptStatus]), fn ($q) => $q->where('status', $this->promptStatus))
                    ->with(['customer:id,name,customer_number', 'requester:id,name', 'transaction:id,status,payment_id', 'transaction.payment:id,payment_number'])->latest('id')->paginate(15, pageName: 'promptsPage')
                : null,
        ];
    }
};
?>

@php
    $chargeLabels = ['bill_id' => 'Water bill', 'reconnection_request_id' => 'Reconnection fee', 'account_adjustment_id' => 'Opening balance / debit', 'service_fee_id' => 'New service fee'];
    $statusLabels = ['MATCHED' => ['Matched', 'green'], 'NEEDS_REVIEW' => ['Needs attention', 'amber'], 'RECORDED' => ['Recorded', 'zinc'], 'ALREADY_RECORDED' => ['Already recorded', 'zinc'], 'IGNORED' => ['Not a customer payment', 'zinc']];
@endphp

<div class="space-y-8">
    <x-ui.page-header title="M-Pesa payments" description="Record Paybill payments in bulk from the M-Pesa statement, and deal with any that do not match a customer." />

    <x-ui.notice variant="info">
        @if ($automatic)
            Safaricom sends each Paybill payment here as it happens. {{ $autoRecord ? 'Payments that match a customer are recorded straight away.' : 'Matched payments wait below for you to record.' }}
        @else
            Payments arrive by statement upload for now. Automatic notifications from Safaricom can be switched on by your system administrator once the Paybill is linked to Safaricom's Daraja service.
        @endif
    </x-ui.notice>

    @if ($paybills !== [])
        <section class="space-y-3" aria-labelledby="paybills-heading">
            <flux:heading level="2" id="paybills-heading" size="lg">Recorded by Paybill, last 30 days</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($paybills as $number => $got)
                    <x-ui.stat :label="'Paybill '.Paybills::label((string) $number)" :hint="number_format($got['payments']).' '.Str::plural('payment', $got['payments']).' from '.number_format($got['customers']).' '.Str::plural('customer', $got['customers'])"><x-ui.money :amount="$got['total']" /></x-ui.stat>
                @endforeach
            </div>
        </section>
    @endif

    {{-- 1. Upload --}}
    @if (! $import)
        <form wire:submit="readStatement" class="space-y-3 rounded-xl border p-5">
            <flux:heading level="2" size="lg">Upload a Paybill statement</flux:heading>
            <flux:text>Download the statement of the collection account (KCB, or the M-Pesa portal) for the period and save it as <strong>CSV</strong> (in Excel: File → Save As → CSV). Each payment is matched by the account reference the payer typed (e.g. 8104670#10427) or their phone number; the rest wait below with suggested customers. Payments already recorded are recognised and skipped. Nothing is recorded until you confirm.</flux:text>
            <x-ui.paybill-choice />
            <flux:input type="file" wire:model="statement" accept=".csv,text/csv" label="Statement (CSV)" />
            <flux:button type="submit" variant="primary" icon="arrow-up-tray">Read statement</flux:button>
            <p wire:loading wire:target="statement,readStatement" class="text-sm text-zinc-500">Reading…</p>
        </form>
    @else
        {{-- 2. Preview and record --}}
        <section class="space-y-4 rounded-xl border p-5" aria-labelledby="statement-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading level="2" id="statement-heading" size="lg">{{ $import->file_name }}</flux:heading>
                    @php($s = $import->summary ?? [])
                    <flux:text class="mt-1">
                        @if ($paybills !== [] && ! empty($s['paybill']))Paybill {{ $s['paybill'] }} · @endif
                        {{ number_format($s['rows'] ?? 0) }} payments received ·
                        <strong>{{ number_format($s['MATCHED'] ?? 0) }} matched</strong> ·
                        {{ number_format($s['NEEDS_REVIEW'] ?? 0) }} need attention ·
                        {{ number_format($s['ALREADY_RECORDED'] ?? 0) }} already recorded ·
                        {{ number_format($s['seen_before'] ?? 0) }} in an earlier statement
                    </flux:text>
                    @if (! empty($s['reversed_but_recorded']))
                        <x-ui.notice variant="error">M-Pesa reversed {{ count($s['reversed_but_recorded']) > 1 ? 'these receipts' : 'this receipt' }} on the statement, but {{ count($s['reversed_but_recorded']) > 1 ? 'they are' : 'it is' }} recorded as a payment: {{ implode(', ', $s['reversed_but_recorded']) }}. Search the code under Record payment and reverse the payment.</x-ui.notice>
                    @elseif (! empty($s['reversed']))
                        <flux:text class="text-xs">{{ $s['reversed'] }} reversed {{ \Illuminate\Support\Str::plural('receipt', $s['reversed']) }} set aside: no money was received.</flux:text>
                    @endif
                    @if (! empty($s['skipped']))
                        <flux:text class="text-xs">Left out: {{ collect($s['skipped'])->map(fn ($n, $why) => $n.' '.$why)->join(', ') }}.</flux:text>
                    @endif
                </div>
                <flux:button size="sm" variant="ghost" wire:click="closeStatement">Close</flux:button>
            </div>

            @if ($matched->isNotEmpty())
                <flux:text>Payments marked <strong>Record</strong> are recorded for the customer shown, oldest charge first. Switch any the customer asked to go to a specific charge to <strong>Hold</strong>; they move to <em>Needs attention</em> to assign by hand.</flux:text>
                <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <caption class="sr-only">Matched payments from this statement</caption>
                        <thead><tr><th scope="col">Record now</th><th scope="col">Receipt</th><th scope="col">Paid</th><th scope="col" class="text-right">Amount</th><th scope="col">Account typed</th><th scope="col">Customer</th><th scope="col">Payer</th></tr></thead>
                        <tbody>
                            @foreach ($matched as $row)
                                <tr wire:key="matched-{{ $row->id }}">
                                    @php($held = in_array($row->id, array_map('intval', $hold), true))
                                    {{-- A labelled tick box, not a pill: the pill showed the current state, so pressing "Record" put it on hold. --}}
                                    <td data-label="Record now"><label class="ba-tap-button inline-flex items-center gap-2 text-sm"><input type="checkbox" wire:click="toggleHold({{ $row->id }})" @checked(! $held) class="size-4 rounded border-zinc-300" /> {{ $held ? 'On hold' : 'Record' }}</label></td>
                                    <td data-label="Receipt" class="tabular-nums">{{ $row->trans_id }}</td>
                                    <td data-label="Paid">{{ $row->paid_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                                    <td data-label="Amount" class="ba-stack-key text-right"><x-ui.money :amount="(string) $row->amount" /></td>
                                    <td data-label="Account typed">{{ $row->account_reference }}</td>
                                    <td data-label="Customer" class="whitespace-normal!">{{ $row->customer?->name }} <span class="text-xs text-zinc-500">{{ $row->customer?->customer_number }}</span>
                                        {{-- Not by the account number typed: say so, so it can be held if the payer meant someone else. --}}
                                        @if ($row->note)<span class="block text-xs text-amber-800">{{ $row->note }}</span>@endif</td>
                                    <td data-label="Payer" class="text-zinc-600">{{ $row->payer }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @php($toRecord = $matched->reject(fn ($row) => in_array($row->id, array_map('intval', $hold), true)))
                <flux:modal.trigger name="confirm-record-statement">
                    <flux:button variant="primary" icon="banknotes">Record {{ number_format($toRecord->count()) }} {{ Str::plural('payment', $toRecord->count()) }}</flux:button>
                </flux:modal.trigger>
                <x-ui.confirm name="confirm-record-statement" title="Record these M-Pesa payments?" action="recordStatement" confirmLabel="Record payments">
                    <p>{{ number_format($toRecord->count()) }} {{ \Illuminate\Support\Str::plural('payment', $toRecord->count()) }} totalling <x-ui.money :amount="$toRecord->reduce(fn ($sum, $row) => Decimal::add($sum, (string) $row->amount), '0.00')" />, each for the customer shown and settling their oldest charges first. Each customer gets the usual receipt text, except for a receipt from a month already closed: that is recorded today, with its M-Pesa time in the note, and no text.</p>
                    @if (count($hold))<p>{{ count($hold) }} held back for you to assign by hand.</p>@endif
                </x-ui.confirm>
            @else
                <x-ui.empty title="Nothing left to record from this statement">Close it, or deal with any rows below under Needs attention.</x-ui.empty>
            @endif

            @if ($others->isNotEmpty())
                <details class="text-sm">
                    <summary class="cursor-pointer text-zinc-600">The other {{ $others->count() }} rows</summary>
                    <ul class="mt-2 space-y-1">
                        @foreach ($others as $row)
                            <li>{{ $row->trans_id }} · <x-ui.money :amount="(string) $row->amount" /> · {{ $row->account_reference ?? 'no account' }} · <flux:badge size="sm" :color="$statusLabels[$row->status][1]">{{ $statusLabels[$row->status][0] }}</flux:badge> {{ $row->note }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </section>
    @endif

    @if ($allDone)
        <x-ui.notice variant="success">
            <span class="flex items-start gap-2 font-medium"><flux:icon name="check-circle" variant="mini" class="mt-0.5 size-5 shrink-0 text-green-700" /> All done: every M-Pesa payment is matched to a customer.</span>
        </x-ui.notice>
    @endif

    {{-- 3. Needs attention --}}
    <section class="space-y-3" aria-labelledby="queue-heading">
        <flux:heading level="2" id="queue-heading" size="lg">Needs attention · {{ number_format($queue->total()) }}</flux:heading>
        {{-- Refusals from the one-click actions (Assign to…, Keep as recorded) used to be drawn only inside an open form. --}}
        @if (! $assigningId && ! $ignoringId && ! $splittingId && ! $correctingId)
            @error('assign')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror
            @error('customer')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror

            @error('correctedAmount')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror
        @endif
        <flux:text>Payments whose account number matched no customer, payments held back, and matched payments not recorded yet. Choose the customer and, if they said what it is for, the charge.</flux:text>
        @if ((int) ($waiting->n ?? 0) > 1)
            <x-ui.notice variant="info">
                {{ number_format((int) $waiting->n) }} matched payments below are not recorded yet: <x-ui.money :amount="(string) $waiting->total" /> in all.
                <x-slot:actions>
                    <flux:modal.trigger name="confirm-record-matched"><flux:button size="sm" variant="primary">Record all {{ number_format((int) $waiting->n) }}</flux:button></flux:modal.trigger>
                </x-slot:actions>
            </x-ui.notice>
            <x-ui.confirm name="confirm-record-matched" title="Record {{ number_format((int) $waiting->n) }} matched M-Pesa payments?" action="recordMatched" confirmLabel="Record payments">
                <p>{{ number_format((int) $waiting->n) }} payments totalling <x-ui.money :amount="(string) $waiting->total" />, each for the customer it matched and settling their oldest charges first. Each customer gets the usual receipt text.</p>
            </x-ui.confirm>
        @endif
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">M-Pesa payments that need attention</caption>
                <thead><tr><th scope="col">Receipt</th><th scope="col" class="text-right">Amount</th><th scope="col">Account typed · payer</th><th scope="col">Why, and what to do</th></tr></thead>
                <tbody>
                    @forelse ($queue as $row)
                        <tr wire:key="queue-{{ $row->id }}" class="align-top">
                            <td data-label="Receipt" class="ba-stack-title tabular-nums">{{ $row->trans_id }}
                                <span class="block text-xs font-normal text-zinc-500">{{ $row->paid_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} · {{ match ($row->source) { 'C2B' => 'Safaricom', 'STK' => 'M-Pesa prompt', default => 'Statement' } }}{{ $paybills !== [] && $row->paybill !== null ? ' · Paybill '.$row->paybill : '' }}</span></td>
                            <td data-label="Amount" class="ba-stack-key text-right"><x-ui.money :amount="(string) $row->amount" /></td>
                            <td data-label="Account typed · payer" class="whitespace-normal!"><div>{{ $row->account_reference ?? '—' }}<div class="text-xs text-zinc-500">{{ $row->payer }}</div></div></td>
                            <td data-label="Why" class="whitespace-normal! text-zinc-600 md:w-1/2"><div class="min-w-0">
                                {{ $row->status === 'MATCHED' ? 'Matched to '.$row->customer?->name.' ('.$row->customer?->customer_number.') but not recorded yet.' : $row->note }}
                                {{-- A prompt's result not from Safaricom's addresses: what Safaricom's status check said, before recording it. --}}
                                @if ($row->status === 'MATCHED' && $row->source === 'STK' && $row->note)
                                    <span class="mt-1 block">{{ $row->note }}</span>
                                @endif
                                @if ($row->status === 'MATCHED' && $row->customer)
                                    <button type="button" class="ba-touch-link mt-1 block text-left text-sm font-medium text-accent underline-offset-2 hover:underline" wire:click="askAssignTo({{ $row->id }}, {{ $row->customer_id }})">Record for {{ $row->customer->name }} · {{ $row->customer->customer_number }}</button>
                                @endif
                                @if ($row->status === 'NEEDS_REVIEW')
                                    {{-- No one-click suggestion while the whole receipt is already recorded. --}}
                                    @php($open = \App\Support\Decimal::compare(\App\Mpesa\MpesaPayments::liveTotal($row->trans_id), (string) $row->amount) < 0)
                                    @php($fuzzy = $open ? $likely->get($row->id, collect()) : collect())
                                    {{-- fuzzy-match's likely customers, with why: a suggestion only, confirmed like any other. --}}
                                    @foreach ($fuzzy as $suggested)
                                        <div class="mt-2" wire:key="likely-{{ $row->id }}-{{ $suggested->customer_id }}">
                                            <button type="button" class="ba-touch-link block text-left text-sm font-medium text-accent underline-offset-2 hover:underline" wire:click="askAssignTo({{ $row->id }}, {{ $suggested->customer_id }})">Assign to {{ $suggested->name }} · {{ $suggested->customer_number }}</button>
                                            <span class="text-xs text-zinc-600"><flux:badge size="sm" :color="['very likely' => 'green', 'likely' => 'sky', 'possible' => 'zinc'][$suggested->confidence] ?? 'zinc'">{{ ucfirst($suggested->confidence) }}</flux:badge> As of {{ $suggested->found_at->format('j M H:i') }}: {{ implode(' ', $suggested->reasons) }}</span>
                                        </div>
                                    @endforeach
                                    @php($crowd = $open ? $manyFit->get($row->id) : null)
                                    {{-- Too many alike (20 John Kamaus): three of them by name would hide the rest, so none are offered. --}}
                                    @if ($crowd)
                                        <p class="mt-2 text-xs text-zinc-600">As of {{ $crowd->found_at->format('j M H:i') }}: {{ number_format($crowd->customers) }} customers fit this payment about as well, so none is suggested. Search for the customer with Assign.</p>
                                    @endif
                                    @foreach ($open && ! $crowd ? $mpesa->suggestions($row)->whereNotIn('id', $fuzzy->pluck('customer_id')) : [] as $suggested)
                                        <button type="button" class="ba-touch-link mt-1 block text-left text-sm font-medium text-accent underline-offset-2 hover:underline" wire:click="askAssignTo({{ $row->id }}, {{ $suggested->id }})">Assign to {{ $suggested->name }} · {{ $suggested->customer_number }}</button>
                                    @endforeach
                                @endif
                                <div class="mt-2 flex flex-wrap gap-2">
                                <flux:button size="sm" wire:click="startAssign({{ $row->id }})">Assign</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="startSplit({{ $row->id }})">Split</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="startIgnore({{ $row->id }})">Not a customer payment</flux:button>
                                {{-- A receipt that came back with another amount while its money is recorded. --}}
                                {{-- Keep: only a receipt recorded in full. Correct: only one in review. --}}
                                @php($recordedLive = \App\Mpesa\MpesaPayments::liveTotal($row->trans_id))
                                @php($canKeep = \App\Support\Decimal::compare($recordedLive, (string) $row->amount) === 0)
                                @php($canCorrect = $row->status === 'NEEDS_REVIEW' && $row->mpesa_reversed_at === null)
                                @if ($canKeep)<flux:button size="sm" variant="ghost" wire:click="askKeep({{ $row->id }})">Keep as recorded</flux:button>@endif
                                @if ($canCorrect)<flux:button size="sm" variant="ghost" wire:click="startCorrect({{ $row->id }})">Correct the amount</flux:button>@endif
                                </div>
                            </div></td>
                        </tr>
                        @if ($assigningId === $row->id)
                            <tr wire:key="assign-{{ $row->id }}"><td colspan="4" class="whitespace-normal! bg-surface-subtle p-4 max-sm:!block max-sm:!text-left">
                                <form wire:submit="assign" class="space-y-3">
                                    @if ($chosen)
                                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-accent-line bg-accent-soft px-3 py-2 text-sm">
                                            <span>For <strong>{{ $chosen->name }}</strong> · {{ $chosen->customer_number }}</span>
                                            <flux:button size="sm" variant="ghost" wire:click="$set('customerId', null)">Change</flux:button>
                                        </div>
                                        <div class="grid gap-3 md:grid-cols-2">
                                            <flux:select wire:model.live="target" label="Pay towards">
                                                <flux:select.option value="">Oldest charges first (usual)</flux:select.option>
                                                @foreach ($charges as $charge)
                                                    <flux:select.option :value="$charge->target_type.':'.$charge->id">{{ $chargeLabels[$charge->target_type] ?? $charge->target_type }} · {{ \Carbon\CarbonImmutable::parse($charge->charge_date)->format('M Y') }} · KES {{ Decimal::format(Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount)) }} owed</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            @if ($target !== '')
                                                <flux:input wire:model="reason" label="Why this charge" placeholder="e.g. customer asked to pay the reconnection fee" />
                                            @endif
                                        </div>
                                    @else
                                        <flux:input wire:model.live.debounce.300ms="customerSearch" label="Find the customer" placeholder="Name, number or phone" />
                                        @if ($found->isNotEmpty())
                                            <ul class="divide-y divide-zinc-100 overflow-hidden rounded-lg border border-zinc-200 bg-white">
                                                @foreach ($found as $customer)
                                                    <li><button type="button" class="w-full px-3 py-3 text-left text-sm hover:bg-accent-soft focus-visible:bg-accent-soft" wire:click="chooseCustomer({{ $customer->id }})"><strong>{{ $customer->name }}</strong> · {{ $customer->customer_number }}</button></li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    @endif
                                    {{-- Refusals with no field of their own on this form (the target and reason fields show theirs). --}}
                                    @foreach (array_merge(['customerId', 'customer', 'amount', 'assign', 'transactionReference', 'operationKey', 'paidAt', 'payment'], $chosen ? [] : ['target'], $chosen && $target !== '' ? [] : ['reason']) as $field)
                                        <flux:error :name="$field" />
                                    @endforeach
                                    <div class="flex gap-2">
                                        <flux:button type="submit" variant="primary" size="sm" :disabled="! $chosen">Record payment</flux:button>
                                        <flux:button type="button" variant="ghost" size="sm" wire:click="cancel">Cancel</flux:button>
                                    </div>
                                </form>
                            </td></tr>
                        @elseif ($splittingId === $row->id)
                            <tr wire:key="split-{{ $row->id }}"><td colspan="4" class="whitespace-normal! bg-surface-subtle p-4 max-sm:!block max-sm:!text-left">
                                <form wire:submit="reviewSplit" class="space-y-3">
                                    <flux:text>Split <x-ui.money :amount="(string) $row->amount" /> between customers who shared one M-Pesa payment. Each part is recorded on that customer's account, oldest charge first.</flux:text>
                                    {{-- Who each typed number belongs to, before anything is recorded: a one-digit slip put money
                                         on another real customer's account unseen. --}}
                                    @php($matcher = app(\App\Mpesa\AccountMatcher::class))
                                    @foreach ($parts as $index => $part)
                                        <div class="space-y-1" wire:key="part-{{ $row->id }}-{{ $index }}">
                                            <div class="flex flex-wrap items-end gap-2">
                                                <flux:input wire:model.live.debounce.400ms="parts.{{ $index }}.customer" label="Customer or connection number" class="w-full sm:w-64" />
                                                <flux:input wire:model.live.debounce.300ms="parts.{{ $index }}.amount" label="Amount (KES)" inputmode="decimal" class="w-full sm:w-40" />
                                                @if (count($parts) > 2)<flux:button size="sm" variant="ghost" type="button" wire:click="removePart({{ $index }})">Remove</flux:button>@endif
                                            </div>
                                            @if (trim($part['customer'] ?? '') !== '')
                                                @php($named = $matcher->customer($part['customer']))
                                                <flux:text class="text-xs {{ $named ? 'text-zinc-700' : 'text-red-700' }}" aria-live="polite">
                                                    {{ $named ? '→ '.$named->name.' ('.$named->customer_number.')' : 'No customer has this number.' }}
                                                </flux:text>
                                            @endif
                                        </div>
                                    @endforeach
                                    @php($available = \App\Support\Decimal::subtract((string) $row->amount, \App\Mpesa\MpesaPayments::liveTotal($row->trans_id)))
                                    @php($entered = collect($parts)->reduce(fn ($sum, $p) => \App\Support\Decimal::add($sum, \App\Support\Decimal::fromMoneyInput((string) ($p['amount'] ?? '')) ?? '0.00'), '0.00'))
                                    @php($left = \App\Support\Decimal::subtract($available, $entered))
                                    <flux:text class="text-xs {{ \App\Support\Decimal::compare($left, '0') < 0 ? 'text-red-700' : '' }}" aria-live="polite">
                                        <x-ui.money :amount="$entered" /> entered of <x-ui.money :amount="$available" />: @if (\App\Support\Decimal::compare($left, '0') >= 0)<x-ui.money :amount="$left" /> left to place.@else<x-ui.money :amount="ltrim($left, '-')" /> too much.@endif
                                    </flux:text>
                                    <flux:error name="split" />
                                    <flux:error name="customer" />
                                    <flux:error name="transactionReference" />
                                    <div class="flex gap-2">
                                        <flux:button type="button" size="sm" variant="ghost" wire:click="addPart">Add a customer</flux:button>
                                        <flux:button type="submit" size="sm" variant="primary">Review split</flux:button>
                                        <flux:button type="button" size="sm" variant="ghost" wire:click="cancel">Cancel</flux:button>
                                    </div>
                                </form>
                                <x-ui.confirm name="confirm-split" title="Record this M-Pesa payment in {{ count(array_filter($parts, fn ($p) => trim($p['customer'] ?? '') !== '')) }} parts?" action="split" confirmLabel="Record split">
                                    <p>M-Pesa {{ $row->trans_id }}, <x-ui.money :amount="(string) $row->amount" /> from {{ $row->payer ?: 'the payer' }}, is recorded on each account below, oldest charge first:</p>
                                    <ul class="divide-y divide-zinc-100 rounded-lg border border-zinc-200">
                                        @foreach ($parts as $part)
                                            @continue(trim($part['customer'] ?? '') === '')
                                            @php($named = $matcher->customer($part['customer']))
                                            <li class="flex justify-between gap-3 px-3 py-2"><span>{{ $named?->name ?? $part['customer'] }}@if ($named) · {{ $named->customer_number }}@endif</span><x-ui.money :amount="\App\Support\Decimal::fromMoneyInput((string) ($part['amount'] ?? '')) ?? '0.00'" class="font-semibold" /></li>
                                        @endforeach
                                    </ul>
                                    @if (\App\Support\Decimal::compare($left, '0') > 0)<p><x-ui.money :amount="$left" /> is left unplaced and stays in Needs attention.</p>@endif
                                </x-ui.confirm>
                            </td></tr>
                        @elseif ($correctingId === $row->id)
                            <tr wire:key="correct-{{ $row->id }}"><td colspan="4" class="whitespace-normal! bg-surface-subtle p-4 max-sm:!block max-sm:!text-left">
                                <form wire:submit="correctAmount" class="flex flex-wrap items-end gap-2">
                                    <flux:input wire:model="correctedAmount" label="Right amount for {{ $row->trans_id }} (KES)" class="w-full sm:w-48" />
                                    <flux:input wire:model="reason" label="How you checked it" placeholder="e.g. M-Pesa statement line" class="w-full sm:w-72" />
                                    <flux:button type="submit" size="sm">Correct</flux:button>
                                    <flux:button type="button" variant="ghost" size="sm" wire:click="cancel">Cancel</flux:button>
                                </form>
                            </td></tr>
                        @elseif ($ignoringId === $row->id)
                            <tr wire:key="ignore-{{ $row->id }}"><td colspan="4" class="whitespace-normal! bg-surface-subtle p-4 max-sm:!block max-sm:!text-left">
                                <form wire:submit="ignore" class="flex flex-wrap items-end gap-2">
                                    <flux:input wire:model="reason" label="Why is this not a customer payment?" placeholder="e.g. owner's top-up, refunded to payer" class="w-full sm:w-96" />
                                    <flux:button type="submit" size="sm">Confirm</flux:button>
                                    <flux:button type="button" variant="ghost" size="sm" wire:click="cancel">Cancel</flux:button>
                                    <flux:error name="assign" class="w-full" />
                                </form>
                            </td></tr>
                        @endif
                    @empty
                        <tr><td colspan="4" class="whitespace-normal! p-4 max-sm:!block"><x-ui.empty title="Nothing needs attention">Every M-Pesa payment is matched or dealt with.</x-ui.empty></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $queue->links() }}
    </section>

    @php($pendingRow = $pendingTransactionId ? \App\Models\MpesaTransaction::query()->find($pendingTransactionId) : null)
    @php($pendingCustomer = $pendingCustomerId ? \App\Models\Customer::query()->find($pendingCustomerId, ['id', 'name', 'customer_number']) : null)
    @php($pendingRecorded = $pendingRow ? \App\Mpesa\MpesaPayments::liveTotal($pendingRow->trans_id) : '0.00')
    <x-ui.confirm name="confirm-mpesa-action"
        :title="$pendingAction === 'keep' ? 'Keep the recorded amount?' : 'Record this payment for '.($pendingCustomer?->name ?? 'this customer').'?'"
        action="confirmPending"
        :confirmLabel="$pendingAction === 'keep' ? 'Keep as recorded' : 'Record payment'">
        @if ($pendingRow)
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                <dt class="text-zinc-500">Receipt</dt><dd>{{ $pendingRow->trans_id }} · {{ $pendingRow->paid_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</dd>
                <dt class="text-zinc-500">Payer</dt><dd>{{ $pendingRow->payer ?: '—' }} · typed {{ $pendingRow->account_reference ?? 'no account' }}</dd>
                @if ($pendingAction === 'keep')
                    <dt class="text-zinc-500">M-Pesa now says</dt><dd><x-ui.money :amount="(string) $pendingRow->amount" /></dd>
                    <dt class="text-zinc-500">Recorded</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$pendingRecorded" /></dd>
                @else
                    <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $pendingCustomer?->name }} · {{ $pendingCustomer?->customer_number }}</dd>
                    <dt class="text-zinc-500">Amount</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="\App\Support\Decimal::subtract((string) $pendingRow->amount, $pendingRecorded)" /></dd>
                @endif
            </dl>
            <p>{{ $pendingAction === 'keep' ? 'The recorded payment stays as it is and the receipt leaves this list.' : 'It is recorded on this customer\'s account, oldest charge first, and they get the usual receipt text.' }}</p>
        @endif
    </x-ui.confirm>

    {{-- M-Pesa prompts sent from customers' pages, newest first --}}
    @if ($prompts !== null)
        <section class="space-y-3" aria-labelledby="prompts-heading">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <flux:heading level="2" id="prompts-heading" size="lg">Prompts sent</flux:heading>
                    <flux:text>"Enter your M-Pesa PIN" prompts sent to customers' phones from their page. A paid one is recorded like any M-Pesa payment.</flux:text>
                </div>
                <flux:select wire:model.live="promptStatus" class="max-w-56" aria-label="Show prompts">
                    <flux:select.option value="">All prompts</flux:select.option>
                    @foreach (\App\Models\MpesaPrompt::LABELS as $value => [$label, $color])
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="sr-only">M-Pesa prompts sent</caption>
                    <thead><tr><th scope="col">Sent</th><th scope="col">Customer</th><th scope="col" class="text-right">Amount</th><th scope="col">Status</th><th scope="col">Result</th></tr></thead>
                    <tbody>
                        @forelse ($prompts as $prompt)
                            @php([$promptLabel, $promptColor] = $prompt->label())
                            <tr wire:key="prompt-{{ $prompt->id }}" class="align-top">
                                <td data-label="Sent" class="ba-stack-title tabular-nums">{{ $prompt->created_at->setTimezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}
                                    <span class="block text-xs font-normal text-zinc-500">{{ $prompt->requester?->name ?? 'Customer' }} · to {{ $prompt->phoneForDisplay() }}</span></td>
                                <td data-label="Customer"><a class="font-medium text-accent underline-offset-2 hover:underline" href="{{ route('admin.billing.accounts.show', $prompt->customer_id) }}" wire:navigate>{{ $prompt->customer?->name }}</a>
                                    <span class="block text-xs text-zinc-500">{{ $prompt->customer?->customer_number }}</span></td>
                                <td data-label="Amount" class="ba-stack-key text-right"><x-ui.money :amount="(string) $prompt->amount" /></td>
                                <td data-label="Status"><flux:badge size="sm" :color="$promptColor">{{ $promptLabel }}</flux:badge></td>
                                <td data-label="Result" class="whitespace-normal! text-zinc-600">
                                    @if ($prompt->transaction)
                                        Receipt {{ $prompt->mpesa_receipt }}{{ $prompt->transaction->payment ? ', recorded as '.$prompt->transaction->payment->payment_number : ($prompt->transaction->status === 'RECORDED' || $prompt->transaction->status === 'ALREADY_RECORDED' ? ', recorded' : ', in the list above') }}.
                                    @else
                                        {{ $prompt->result_desc ?? '—' }}
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" data-label="Prompts"><x-ui.empty title="No prompts">Prompts sent from a customer's page appear here.</x-ui.empty></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $prompts->links() }}
        </section>
    @endif

    {{-- 4. Recently dealt with --}}
    @if ($recent->isNotEmpty())
        <section class="space-y-3" aria-labelledby="recent-heading">
            <flux:heading level="2" id="recent-heading" size="lg">Recently dealt with</flux:heading>
            <ul class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white text-sm">
                @foreach ($recent as $row)
                    <li class="p-3" wire:key="recent-{{ $row->id }}">
                        {{ $row->trans_id }} · <x-ui.money :amount="(string) $row->amount" /> ·
                        @if ($row->status === 'RECORDED')
                            {{-- The payment's own amount when only part of the receipt was recorded here (the rest after a hand entry). --}}
                            @if ($row->payment && \App\Support\Decimal::compare((string) $row->payment->amount, (string) $row->amount) !== 0)
                                <x-ui.money :amount="(string) $row->payment->amount" /> of it (the rest recorded separately)
                            @endif
                            recorded for <a class="font-medium text-accent underline-offset-2 hover:underline" href="{{ route('admin.billing.accounts.show', $row->customer_id) }}" wire:navigate>{{ $row->customer?->name }}</a> as {{ $row->payment?->payment_number }}
                        @else
                            not a customer payment: {{ $row->note }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
