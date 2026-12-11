<?php

use App\Models\Customer;
use App\Queries\BillingDocuments;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Support\Decimal;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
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

    #[Locked]
    public int $customerId;

    /**
     * Re-render the statement whenever an account
     * adjustment is successfully recorded.
     */
    #[On('account-adjustment-recorded')]
    public function refreshStatement(): void
    {
        //
    }

    /** The statement action waiting in the confirmation dialog: 'undo' a hand debit or 'waive' a new-service fee. */
    #[Locked]
    public ?string $pendingAction = null;

    #[Locked]
    public ?int $pendingId = null;

    /** The credit already typed that the administrator says cancelled the charge (no new credit is added). */
    #[Locked]
    public ?int $pendingLinkId = null;

    /** Open the confirmation for one row's Undo, Waive fee or Link; nothing changes until confirmSettlement(). */
    public function ask(string $action, int $id, ?int $linkCreditId = null): void
    {
        abort_unless(in_array($action, ['undo', 'waive'], true), 404);
        $this->pendingAction = $action;
        $this->pendingId = $id;
        $this->pendingLinkId = $linkCreditId;
        Flux::modal('confirm-settlement')->show();
    }

    public function confirmSettlement(AccountSettlementService $settlement): void
    {
        [$action, $id, $link] = [$this->pendingAction, $this->pendingId, $this->pendingLinkId];
        $this->reset('pendingAction', 'pendingId', 'pendingLinkId');
        Flux::modal('confirm-settlement')->close();
        if ($action === null || $id === null) {
            return;
        }
        $action === 'undo' ? $this->undo($id, $settlement, $link) : $this->waiveFee($id, $settlement, $link);
    }

    /** $linkCreditId: the credit already typed that the administrator says cancelled it (no new credit added). */
    public function undo(int $adjustmentId, AccountSettlementService $settlement, ?int $linkCreditId = null): void
    {
        $this->settle(fn () => $settlement->undoAdjustment(\App\Models\AccountAdjustment::query()->where('customer_id', $this->customerId)->findOrFail($adjustmentId),
            'Entered by mistake', Auth::user(), $linkCreditId), 'Debit undone: a matching credit was added.');
    }

    public function waiveFee(int $feeId, AccountSettlementService $settlement, ?int $linkCreditId = null): void
    {
        $fee = \App\Models\ServiceFee::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $this->customerId))->findOrFail($feeId);
        $this->settle(fn () => $settlement->waiveServiceFee($fee, 'Application closed before installation', Auth::user(), $linkCreditId), 'New-service fee waived: a matching credit was added.');
    }

    private function settle(callable $action, string $done): void
    {
        try {
            $credit = $action();
            // (A credit of the same amount typed earlier was linked instead of adding another.)
            $this->dispatch('toast', message: $credit instanceof \App\Models\AccountAdjustment && ! $credit->wasRecentlyCreated
                ? 'Linked to the credit of KES '.Decimal::format((string) $credit->amount).' already added (ADJ-'.$credit->id.'): nothing more was credited.' : $done, type: 'success');
            $this->dispatch('account-adjustment-recorded');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first(), type: 'error');
            // (The other admin's change is on the account: the cards and balance refresh too.)
            $this->dispatch('account-adjustment-recorded');
        }
    }

    /** @return array<string, mixed> */
    public function with(
        AccountService $accountService
    ): array {
        $customer = Customer::findOrFail(
            $this->customerId
        );

        $ledger = $accountService->paginatedLedger($customer, withIds: true);
        $rows = collect($ledger->items());
        $debitIds = $rows->where('type', 'DEBIT_ADJUSTMENT')->pluck('id')->all();
        $feeIds = $rows->where('type', 'SERVICE_FEE')->pluck('id')->all();

        // Adjustments whose own reference was replaced by a link (UNDO-/WAIVE-/CUTOVER-): the typed one, from the reason.
        $adjustmentIds = $rows->filter(fn ($row) => in_array($row['type'], ['CREDIT_ADJUSTMENT', 'DEBIT_ADJUSTMENT', 'OPENING_BALANCE'], true))->pluck('id')->all();
        $typedRefs = \App\Models\AccountAdjustment::query()->whereKey($adjustmentIds)->where('reason', 'like', '%(ref %')
            ->where(fn ($q) => $q->whereNotNull('undoes_adjustment_id')->orWhereNotNull('waives_service_fee_id')->orWhere('reference', 'like', 'CUTOVER-%'))
            ->get(['id', 'type', 'reason'])
            ->mapWithKeys(fn ($a) => [$a->id.$a->type => 'ref '.\Illuminate\Support\Str::of($a->reason)->afterLast('(ref ')->beforeLast(')')])->all();

        return [
            'typedRefs' => $typedRefs,
            'ledger' => $ledger,
            'customer' => $customer,
            // Hand debits and closed applications' fees that can still be undone or waived (the same checks as the
            // actions themselves).
            // ... with the credit already typed that may have cancelled it, offered to link (never automatic).
            'undoable' => \App\Models\AccountAdjustment::query()->whereKey($debitIds)->get()
                ->filter(fn ($debit) => AccountSettlementService::cannotUndo($debit) === null)
                ->mapWithKeys(fn ($debit) => [$debit->id => AccountSettlementService::linkableCredits($debit->customer_id, (string) $debit->amount, $debit->created_at)->take(3)])->all(),
            'waivable' => \App\Models\ServiceFee::query()->whereKey($feeIds)->with('connection:id,customer_id')->get()
                ->filter(fn ($fee) => AccountSettlementService::cannotWaive($fee) === null)
                ->mapWithKeys(fn ($fee) => [$fee->id => AccountSettlementService::linkableCredits((int) $fee->connection->customer_id, \App\Support\Decimal::add((string) $fee->standard_fee, (string) $fee->piping_fee), $fee->created_at)->take(3)])->all(),
        ];
    }
};

?>

<div>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading level="2" size="lg">Account statement</flux:heading>
            <flux:text class="mt-1">Every charge and payment in date order: water bills, reconnection and new service fees, payments and adjustments.</flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button size="sm" icon="printer" :href="route('admin.customers.statement.print', $customer)" target="_blank">Print statement</flux:button>
            @if (\App\Support\Typst::installed())
                <flux:button size="sm" icon="arrow-down-tray" :href="route('admin.customers.statement.pdf', $customer)">Download PDF</flux:button>
            @endif
        </div>
    </div>

    <div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Account statement, oldest first, with running balance</caption>
            <thead>
                <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Entry</th>
                    <th scope="col">Reference</th>
                    <th scope="col">Connection</th>
                    <th scope="col" class="text-right">Charged</th>
                    <th scope="col" class="text-right">Paid</th>
                    <th scope="col" class="text-right">Balance</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($ledger as $entry)
                    <tr>
                        <td data-label="Date" class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($entry['date'])->format('j M Y') }}</td>
                        <td data-label="Entry" class="font-medium text-zinc-900">{{ BillingDocuments::ENTRY_LABELS[$entry['type']] ?? $entry['type'] }}</td>
                        <td data-label="Reference">
                            <div class="flex flex-wrap items-center gap-1">
                            {{ $entry['reference'] ?? '—' }}
                            {{-- A linked or go-live credit's own typed reference, kept in its reason. --}}
                            @if (isset($typedRefs[$entry['id'].$entry['type']]))<span class="text-xs text-zinc-500">({{ $typedRefs[$entry['id'].$entry['type']] }})</span>@endif
                            @if ($entry['type'] === 'DEBIT_ADJUSTMENT' && array_key_exists($entry['id'], $undoable))
                                <flux:button size="sm" variant="ghost" wire:click="ask('undo', {{ $entry['id'] }})">Undo</flux:button>
                                @foreach ($undoable[$entry['id']] as $link)
                                    <flux:button size="sm" variant="ghost" wire:click="ask('undo', {{ $entry['id'] }}, {{ $link->id }})">Link ADJ-{{ $link->id }}</flux:button>
                                @endforeach
                            @elseif ($entry['type'] === 'SERVICE_FEE' && array_key_exists($entry['id'], $waivable))
                                <flux:button size="sm" variant="ghost" wire:click="ask('waive', {{ $entry['id'] }})">Waive fee</flux:button>
                                @foreach ($waivable[$entry['id']] as $link)
                                    <flux:button size="sm" variant="ghost" wire:click="ask('waive', {{ $entry['id'] }}, {{ $link->id }})">Link ADJ-{{ $link->id }}</flux:button>
                                @endforeach
                            @endif
                            </div>
                        </td>
                        <td data-label="Connection">{{ $entry['connection'] ?? '—' }}</td>
                        <td data-label="Charged" class="text-right">@if (Decimal::compare($entry['debit'], '0') > 0)<x-ui.money :amount="$entry['debit']" />@else <span class="text-zinc-500">—</span> @endif</td>
                        <td data-label="Paid" class="text-right">@if (Decimal::compare($entry['credit'], '0') > 0)<x-ui.money :amount="$entry['credit']" class="text-green-700" />@else <span class="text-zinc-500">—</span> @endif</td>
                        <td data-label="Balance" class="text-right font-medium">
                            @if (Decimal::compare($entry['balance'], '0') < 0)
                                <x-ui.money :amount="ltrim($entry['balance'], '-')" /> credit
                            @else
                                <x-ui.money :amount="$entry['balance']" />
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="whitespace-normal p-4 max-sm:!block"><x-ui.empty title="No account activity yet">Bills, fees, payments and adjustments appear here in date order.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @php
        $pendingCharge = match ($pendingAction) {
            'undo' => \App\Models\AccountAdjustment::query()->where('customer_id', $customerId)->find($pendingId),
            'waive' => \App\Models\ServiceFee::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $customerId))->find($pendingId),
            default => null,
        };
        $pendingAmount = $pendingCharge === null ? '0.00'
            : ($pendingAction === 'undo' ? (string) $pendingCharge->amount : Decimal::add((string) $pendingCharge->standard_fee, (string) $pendingCharge->piping_fee));
        $pendingLink = $pendingLinkId ? \App\Models\AccountAdjustment::query()->where('customer_id', $customerId)->find($pendingLinkId) : null;
        $pendingWhat = $pendingAction === 'undo' ? 'debit' : 'new-service fee';
    @endphp
    <x-ui.confirm name="confirm-settlement"
        :title="$pendingLink ? 'Link ADJ-'.$pendingLink->id.' to this '.$pendingWhat.'?' : ($pendingAction === 'undo' ? 'Undo this debit?' : 'Waive this new-service fee?')"
        action="confirmSettlement"
        :confirmLabel="$pendingLink ? 'Link credit' : ($pendingAction === 'undo' ? 'Undo debit' : 'Waive fee')">
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
            <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $customer->name }} · {{ $customer->customer_number }}</dd>
            <dt class="text-zinc-500">{{ ucfirst($pendingWhat) }}</dt><dd><x-ui.money :amount="$pendingAmount" class="font-semibold text-zinc-900" />@if ($pendingCharge?->created_at) · {{ $pendingCharge->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y') }}@endif</dd>
            @if ($pendingLink)
                <dt class="text-zinc-500">Credit</dt><dd>ADJ-{{ $pendingLink->id }} · <x-ui.money :amount="(string) $pendingLink->amount" /> · {{ $pendingLink->adjustment_date->format('j M Y') }}: {{ \Illuminate\Support\Str::limit($pendingLink->reason, 80) }}</dd>
            @endif
        </dl>
        @if ($pendingLink)
            <p>That credit is marked as the one that cancelled this {{ $pendingWhat }}. <strong>No new credit is added.</strong> Do this only if the credit was typed for this {{ $pendingWhat }}.</p>
        @elseif ($pendingAction === 'undo')
            <p>A matching credit is added, so the customer owes this much less. Use it only for a debit entered by mistake.</p>
        @else
            <p>The application was closed before installation. A matching credit is added, so the customer owes this much less.</p>
        @endif
        @if (! $pendingLink && $pendingCharge && (($pendingAction === 'undo' ? $undoable : $waivable)[$pendingCharge->id] ?? collect())->isNotEmpty())
            <p class="font-medium text-amber-800">A credit of the same amount was typed since. If it already cancelled this {{ $pendingWhat }}, go back and use Link instead.</p>
        @endif
    </x-ui.confirm>

    @if ($ledger->hasPages())
        <div class="mt-4">{{ $ledger->links() }}</div>
    @endif
</div>
