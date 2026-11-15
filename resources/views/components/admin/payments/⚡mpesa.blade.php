<?php

use App\Models\Customer;
use App\Models\MpesaImport;
use App\Models\MpesaTransaction;
use App\Mpesa\MpesaPayments;
use App\Queries\CustomerDirectory;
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

    // Not named upload(): that is Livewire's own file-upload helper in the browser ($wire.upload), so a form
    // calling it never reached the server.
    public function readStatement(MpesaPayments $mpesa): void
    {
        $this->validate(['statement' => ['required', 'file', 'max:5120']], ['statement.required' => 'Choose the statement file.']);
        $import = $mpesa->stageStatement($this->statement, Auth::user());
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
        $first = $transaction->customer->customer_number ?? '';
        $this->parts = [['customer' => $first, 'amount' => ''], ['customer' => '', 'amount' => '']];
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

    public function split(MpesaPayments $mpesa, \App\Mpesa\AccountMatcher $matcher): void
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
        $transaction = $this->unlessDealtWith($this->splittingId, fn () => $mpesa->split(MpesaTransaction::query()->findOrFail($this->splittingId), $resolved, Auth::user()));
        if ($transaction === null) {
            return;
        }
        $this->cancel();
        $this->dispatch('toast', type: 'success', message: 'M-Pesa '.$transaction->trans_id.' recorded for '.count($resolved).' customers.');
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
    public function with(CustomerDirectory $directory, PaymentService $payments, MpesaPayments $mpesa): array
    {
        $import = $this->importId !== null ? MpesaImport::query()->find($this->importId) : null;
        $chosen = $this->customerId !== null ? Customer::query()->find($this->customerId) : null;

        return [
            'import' => $import,
            'matched' => $import?->transactions()->where('status', MpesaTransaction::MATCHED)->with('customer:id,name,customer_number')->orderBy('source_row')->get() ?? collect(),
            'others' => $import?->transactions()->whereNot('status', MpesaTransaction::MATCHED)->with('customer:id,name,customer_number')->orderBy('source_row')->limit(200)->get() ?? collect(),
            // Matched statement rows that were never confirmed are listed too (they were shown only while their
            // statement was open, so leaving the page lost them), except the statement on screen now.
            'queue' => MpesaTransaction::query()->whereIn('status', [MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::MATCHED])
                ->where(fn ($q) => $q->where('status', MpesaTransaction::NEEDS_REVIEW)->orWhere('source', 'C2B')
                    ->orWhere(fn ($q) => $q->whereNotNull('import_id')->when($import !== null, fn ($q) => $q->where('import_id', '!=', $import->id))))
                ->with('customer:id,name,customer_number')->orderBy('paid_at')->paginate(25, pageName: 'queuePage'),
            'recent' => MpesaTransaction::query()->whereIn('status', [MpesaTransaction::RECORDED, MpesaTransaction::IGNORED])
                ->with(['customer:id,name,customer_number', 'payment:id,payment_number,amount'])->latest('resolved_at')->limit(15)->get(),
            'imports' => MpesaImport::query()->with('uploader:id,name')->latest('id')->limit(5)->get(),
            'found' => $this->assigningId !== null && mb_strlen(trim($this->customerSearch)) >= 2 ? $directory->quickSearch($this->customerSearch, 8) : collect(),
            'chosen' => $chosen,
            'charges' => $chosen ? $payments->eligibleCharges($chosen, includeServiceFees: true)->limit(50)->get() : collect(),
            'automatic' => config('mpesa.c2b.enabled'),
            'autoRecord' => config('mpesa.c2b.auto_record') && $mpesa->systemUser() !== null,
            'mpesa' => $mpesa,
        ];
    }
};
?>

@php
    $chargeLabels = ['bill_id' => 'Water bill', 'reconnection_request_id' => 'Reconnection fee', 'account_adjustment_id' => 'Opening balance / debit', 'service_fee_id' => 'New service fee'];
    $statusLabels = ['MATCHED' => ['Matched', 'green'], 'NEEDS_REVIEW' => ['Needs attention', 'amber'], 'RECORDED' => ['Recorded', 'zinc'], 'ALREADY_RECORDED' => ['Already recorded', 'zinc'], 'IGNORED' => ['Not a customer payment', 'zinc']];
@endphp

<div class="space-y-6">
    <x-ui.page-header title="M-Pesa payments" description="Record Paybill payments in bulk from the M-Pesa statement, and deal with any that do not match a customer." />

    <x-ui.notice variant="info">
        @if ($automatic)
            Safaricom sends each Paybill payment here as it happens. {{ $autoRecord ? 'Payments that match a customer are recorded straight away.' : 'Matched payments wait below for you to record.' }}
        @else
            Payments arrive by statement upload for now. Automatic notifications from Safaricom can be switched on by your system administrator once the Paybill is linked to Safaricom's Daraja service.
        @endif
    </x-ui.notice>

    {{-- 1. Upload --}}
    @if (! $import)
        <form wire:submit="readStatement" class="space-y-3 rounded-xl border p-5">
            <flux:heading level="2" size="lg">Upload a Paybill statement</flux:heading>
            <flux:text>Download the statement of the collection account (KCB, or the M-Pesa portal) for the period and save it as <strong>CSV</strong> (in Excel: File → Save As → CSV). Each payment is matched by the account reference the payer typed (e.g. 8104670#CUS-0042) or their phone number; the rest wait below with suggested customers. Payments already recorded are recognised and skipped. Nothing is recorded until you confirm.</flux:text>
            <flux:input type="file" wire:model="statement" accept=".csv,text/csv" label="Statement (CSV)" />
            @error('statement')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
            <flux:button type="submit" variant="primary" icon="arrow-up-tray">Read statement</flux:button>
            <p wire:loading wire:target="upload,statement" class="text-sm text-zinc-500">Reading…</p>
        </form>
    @else
        {{-- 2. Preview and record --}}
        <section class="space-y-4 rounded-xl border p-5" aria-labelledby="statement-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading level="2" id="statement-heading" size="lg">{{ $import->file_name }}</flux:heading>
                    @php($s = $import->summary ?? [])
                    <flux:text class="mt-1">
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
                        <flux:text class="text-xs">Left out: @foreach ($s['skipped'] as $why => $n){{ $n }} {{ $why }}@if (! $loop->last), @endif @endforeach.</flux:text>
                    @endif
                    @if (! empty($s['columns']))
                        <flux:text class="text-xs">Columns read: @foreach ($s['columns'] as $field => $column){{ $field }} = "{{ $column }}"@if (! $loop->last), @endif @endforeach.</flux:text>
                    @endif
                </div>
                <flux:button size="sm" variant="ghost" wire:click="closeStatement">Close</flux:button>
            </div>

            @if ($matched->isNotEmpty())
                <flux:text>Payments marked <strong>Record</strong> are recorded for the customer shown, oldest charge first. Switch any the customer asked to go to a specific charge to <strong>Hold</strong>; they move to <em>Needs attention</em> to assign by hand.</flux:text>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-zinc-50"><tr><th class="p-2">Record now</th><th class="p-2">Receipt</th><th class="p-2">Paid</th><th class="p-2">Amount</th><th class="p-2">Account typed</th><th class="p-2">Customer</th><th class="p-2">Payer</th></tr></thead>
                        <tbody>
                            @foreach ($matched as $row)
                                <tr class="border-t" wire:key="matched-{{ $row->id }}">
                                    @php($held = in_array($row->id, array_map('intval', $hold), true))
                                    {{-- A labelled tick box, not a pill: the pill showed the current state, so pressing "Record" put it on hold. --}}
                                    <td class="p-2"><label class="inline-flex items-center gap-1.5 text-xs whitespace-nowrap"><input type="checkbox" wire:click="toggleHold({{ $row->id }})" @checked(! $held) class="rounded border-zinc-300" /> {{ $held ? 'On hold' : 'Record' }}</label></td>
                                    <td class="p-2 tabular-nums">{{ $row->trans_id }}</td>
                                    <td class="p-2 whitespace-nowrap">{{ $row->paid_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                                    <td class="p-2 tabular-nums"><x-ui.money :amount="(string) $row->amount" /></td>
                                    <td class="p-2">{{ $row->account_reference }}</td>
                                    <td class="p-2">{{ $row->customer?->name }} <span class="text-xs text-zinc-500">{{ $row->customer?->customer_number }}</span></td>
                                    <td class="p-2 text-zinc-600">{{ $row->payer }}</td>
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
                <flux:text>Nothing left to record from this statement.</flux:text>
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
        <div role="status" class="flex items-start gap-2 rounded-xl border border-green-300 bg-green-50 px-4 py-3 text-sm font-medium text-green-900">
            <flux:icon name="check-circle" variant="mini" class="mt-0.5 size-5 shrink-0 text-green-600" /> <span>All done: every M-Pesa payment is matched to a customer.</span>
        </div>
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
        <flux:text>Payments whose account number matched no customer, payments held back, and (once automatic) payments waiting to be confirmed. Choose the customer and, if they said what it is for, the charge.</flux:text>
        <div class="overflow-x-auto rounded-xl border">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-zinc-50"><tr><th class="p-3">Receipt</th><th class="p-3">Paid</th><th class="p-3">Amount</th><th class="p-3">Account typed · payer</th><th class="p-3">Why</th><th class="p-3"></th></tr></thead>
                <tbody class="divide-y">
                    @forelse ($queue as $row)
                        <tr wire:key="queue-{{ $row->id }}" class="align-top">
                            <td class="p-3 tabular-nums">{{ $row->trans_id }}<div class="text-xs text-zinc-500">{{ $row->source === 'C2B' ? 'Safaricom' : 'Statement' }}</div></td>
                            <td class="p-3 whitespace-nowrap">{{ $row->paid_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                            <td class="p-3 tabular-nums"><x-ui.money :amount="(string) $row->amount" /></td>
                            <td class="p-3">{{ $row->account_reference ?? '—' }}<div class="text-xs text-zinc-500">{{ $row->payer }}</div></td>
                            <td class="p-3 text-zinc-600">
                                {{ $row->status === 'MATCHED' ? 'Matched '.$row->customer?->name.'; confirm to record.' : $row->note }}
                                @if ($row->status === 'NEEDS_REVIEW')
                                    {{-- No one-click suggestion while the whole receipt is already recorded. --}}
                                    @foreach (\App\Support\Decimal::compare(\App\Mpesa\MpesaPayments::liveTotal($row->trans_id), (string) $row->amount) >= 0 ? [] : $mpesa->suggestions($row) as $suggested)
                                        <button type="button" class="mt-1 block text-left text-xs text-teal-700 underline" wire:click="assignTo({{ $row->id }}, {{ $suggested->id }})" wire:confirm="Record KES {{ \App\Support\Decimal::format(\App\Support\Decimal::subtract((string) $row->amount, \App\Mpesa\MpesaPayments::liveTotal($row->trans_id))) }} for {{ $suggested->name }} ({{ $suggested->customer_number }}), oldest charge first?">Assign to {{ $suggested->name }} · {{ $suggested->customer_number }}</button>
                                    @endforeach
                                @endif
                            </td>
                            <td class="p-3 space-x-2 whitespace-nowrap">
                                <flux:button size="sm" wire:click="startAssign({{ $row->id }})">Assign</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="startSplit({{ $row->id }})">Split</flux:button>
                                <button type="button" class="text-xs underline" wire:click="startIgnore({{ $row->id }})">Not a customer payment</button>
                                {{-- A receipt that came back with another amount while its money is recorded. --}}
                                {{-- Keep: only a receipt recorded in full. Correct: only one in review. --}}
                                @php($recordedLive = \App\Mpesa\MpesaPayments::liveTotal($row->trans_id))
                                @php($canKeep = \App\Support\Decimal::compare($recordedLive, (string) $row->amount) === 0)
                                @php($canCorrect = $row->status === 'NEEDS_REVIEW' && $row->mpesa_reversed_at === null)
                                @if ($canKeep || $canCorrect)
                                    <span class="block mt-1">
                                        @if ($canKeep)<button type="button" class="text-xs underline" wire:click="keepAsRecorded({{ $row->id }})" wire:confirm="Keep KES {{ \App\Support\Decimal::format($recordedLive) }} as the right amount for {{ $row->trans_id }}?">Keep as recorded</button>@endif
                                        @if ($canKeep && $canCorrect) · @endif
                                        @if ($canCorrect)<button type="button" class="text-xs underline" wire:click="startCorrect({{ $row->id }})">Correct the amount</button>@endif
                                    </span>
                                @endif
                            </td>
                        </tr>
                        @if ($assigningId === $row->id)
                            <tr wire:key="assign-{{ $row->id }}"><td colspan="6" class="bg-zinc-50 p-4">
                                <form wire:submit="assign" class="space-y-3">
                                    @if ($chosen)
                                        <flux:text>For <strong>{{ $chosen->name }}</strong> ({{ $chosen->customer_number }}) <button type="button" class="text-xs underline" wire:click="$set('customerId', null)">change</button></flux:text>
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
                                        <flux:input wire:model.live.debounce.300ms="customerSearch" label="Find the customer" placeholder="Name, customer number, phone or connection" />
                                        <ul class="space-y-1">
                                            @foreach ($found as $customer)
                                                <li><button type="button" class="underline" wire:click="chooseCustomer({{ $customer->id }})">{{ $customer->name }} · {{ $customer->customer_number }}</button></li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    @foreach (['customerId', 'customer', 'reason', 'target', 'amount', 'assign', 'transactionReference', 'operationKey', 'paidAt', 'payment'] as $field)
                                        @error($field)<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
                                    @endforeach
                                    <div class="flex gap-2">
                                        <flux:button type="submit" variant="primary" size="sm" :disabled="! $chosen">Record payment</flux:button>
                                        <flux:button type="button" variant="ghost" size="sm" wire:click="cancel">Cancel</flux:button>
                                    </div>
                                </form>
                            </td></tr>
                        @elseif ($splittingId === $row->id)
                            <tr wire:key="split-{{ $row->id }}"><td colspan="6" class="bg-zinc-50 p-4">
                                <form wire:submit="split" class="space-y-3">
                                    <flux:text>Split <x-ui.money :amount="(string) $row->amount" /> between customers who shared one M-Pesa payment. Each part is recorded on that customer's account, oldest charge first.</flux:text>
                                    {{-- Who each typed number belongs to, before anything is recorded: a one-digit slip put money
                                         on another real customer's account unseen. --}}
                                    @php($matcher = app(\App\Mpesa\AccountMatcher::class))
                                    @foreach ($parts as $index => $part)
                                        <div class="space-y-1" wire:key="part-{{ $row->id }}-{{ $index }}">
                                            <div class="flex flex-wrap items-end gap-2">
                                                <flux:input wire:model.live.debounce.400ms="parts.{{ $index }}.customer" label="Customer or connection number" class="w-64" />
                                                <flux:input wire:model.live.debounce.300ms="parts.{{ $index }}.amount" label="Amount (KES)" inputmode="decimal" class="w-40" />
                                                @if (count($parts) > 2)<flux:button size="sm" variant="ghost" type="button" wire:click="removePart({{ $index }})">Remove</flux:button>@endif
                                            </div>
                                            @if (trim($part['customer'] ?? '') !== '')
                                                @php($named = $matcher->customer($part['customer']))
                                                <flux:text class="text-xs {{ $named ? 'text-zinc-700' : 'text-red-600' }}" aria-live="polite">
                                                    {{ $named ? '→ '.$named->name.' ('.$named->customer_number.')' : 'No customer has this number.' }}
                                                </flux:text>
                                            @endif
                                        </div>
                                    @endforeach
                                    @php($available = \App\Support\Decimal::subtract((string) $row->amount, \App\Mpesa\MpesaPayments::liveTotal($row->trans_id)))
                                    @php($entered = collect($parts)->reduce(fn ($sum, $p) => \App\Support\Decimal::add($sum, \App\Support\Decimal::fromMoneyInput((string) ($p['amount'] ?? '')) ?? '0.00'), '0.00'))
                                    @php($left = \App\Support\Decimal::subtract($available, $entered))
                                    <flux:text class="text-xs {{ \App\Support\Decimal::compare($left, '0') < 0 ? 'text-red-600' : '' }}">
                                        KES {{ \App\Support\Decimal::format($entered) }} entered of KES {{ \App\Support\Decimal::format($available) }}: {{ \App\Support\Decimal::compare($left, '0') >= 0 ? 'KES '.\App\Support\Decimal::format($left).' left to place.' : 'KES '.\App\Support\Decimal::format(ltrim($left, '-')).' too much.' }}
                                    </flux:text>
                                    @error('split')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
                                    @error('customer')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
                                    @error('transactionReference')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
                                    <div class="flex gap-2">
                                        <flux:button type="button" size="sm" variant="ghost" wire:click="addPart">Add a customer</flux:button>
                                        <flux:button type="submit" size="sm" variant="primary" wire:confirm="Record this M-Pesa payment on {{ collect($parts)->filter(fn ($p) => trim($p['customer'] ?? '') !== '')->count() }} customers' accounts, as shown?">Record split</flux:button>
                                        <flux:button type="button" size="sm" variant="ghost" wire:click="cancel">Cancel</flux:button>
                                    </div>
                                </form>
                            </td></tr>
                        @elseif ($correctingId === $row->id)
                            <tr wire:key="correct-{{ $row->id }}"><td colspan="6" class="bg-zinc-50 p-4">
                                <form wire:submit="correctAmount" class="flex flex-wrap items-end gap-2">
                                    <flux:input wire:model="correctedAmount" label="Right amount for {{ $row->trans_id }} (KES)" class="w-48" />
                                    <flux:input wire:model="reason" label="How you checked it" placeholder="e.g. M-Pesa statement line" class="w-72" />
                                    <flux:button type="submit" size="sm">Correct</flux:button>
                                    <flux:button type="button" variant="ghost" size="sm" wire:click="cancel">Cancel</flux:button>
                                </form>
                            </td></tr>
                        @elseif ($ignoringId === $row->id)
                            <tr wire:key="ignore-{{ $row->id }}"><td colspan="6" class="bg-zinc-50 p-4">
                                <form wire:submit="ignore" class="flex flex-wrap items-end gap-2">
                                    <flux:input wire:model="reason" label="Why is this not a customer payment?" placeholder="e.g. owner's top-up, refunded to payer" class="w-96" />
                                    <flux:button type="submit" size="sm">Confirm</flux:button>
                                    <flux:button type="button" variant="ghost" size="sm" wire:click="cancel">Cancel</flux:button>
                                    @error('reason')<flux:text class="w-full text-red-600">{{ $message }}</flux:text>@enderror
                                    @error('assign')<flux:text class="w-full text-red-600">{{ $message }}</flux:text>@enderror
                                </form>
                            </td></tr>
                        @endif
                    @empty
                        <tr><td colspan="6" class="p-0"><div class="ba-empty"><strong>Nothing needs attention.</strong><span>Every M-Pesa payment is matched or dealt with.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $queue->links() }}
    </section>

    {{-- 4. Recently dealt with --}}
    @if ($recent->isNotEmpty())
        <section class="space-y-3" aria-labelledby="recent-heading">
            <flux:heading level="2" id="recent-heading" size="lg">Recently dealt with</flux:heading>
            <ul class="divide-y rounded-xl border text-sm">
                @foreach ($recent as $row)
                    <li class="p-3" wire:key="recent-{{ $row->id }}">
                        {{ $row->trans_id }} · <x-ui.money :amount="(string) $row->amount" /> ·
                        @if ($row->status === 'RECORDED')
                            {{-- The payment's own amount when only part of the receipt was recorded here (the rest after a hand entry). --}}
                            @if ($row->payment && \App\Support\Decimal::compare((string) $row->payment->amount, (string) $row->amount) !== 0)
                                KES {{ \App\Support\Decimal::format((string) $row->payment->amount) }} of it (the rest recorded separately)
                            @endif
                            recorded for <a class="underline" href="{{ route('admin.billing.accounts.show', $row->customer_id) }}" wire:navigate>{{ $row->customer?->name }}</a> as {{ $row->payment?->payment_number }}
                        @else
                            not a customer payment: {{ $row->note }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
