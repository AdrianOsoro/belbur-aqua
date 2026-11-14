<?php

use App\Models\Customer;
use App\Queries\BillingDocuments;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Support\Decimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    /**
     * Load the customer's chronological ledger.
     */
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
            ->where(fn ($q) => $q->where('reference', 'like', AccountSettlementService::UNDO_PREFIX.'%')->orWhere('reference', 'like', AccountSettlementService::WAIVE_PREFIX.'%')->orWhere('reference', 'like', 'CUTOVER-%'))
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
            <flux:heading size="lg">Account statement</flux:heading>
            <flux:text class="mt-1">Every charge and payment in date order: water bills, reconnection and new service fees, payments and adjustments.</flux:text>
        </div>
        <flux:button size="sm" icon="printer" :href="route('admin.customers.statement.print', $customer)" target="_blank">Print statement</flux:button>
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
                        <td data-label="Date" class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($entry['date'])->format('d M Y') }}</td>
                        <td data-label="Entry" class="font-medium text-zinc-900">{{ BillingDocuments::ENTRY_LABELS[$entry['type']] ?? $entry['type'] }}</td>
                        <td data-label="Reference">
                            <div class="flex flex-wrap items-center gap-1">
                            {{ $entry['reference'] ?? '—' }}
                            {{-- A linked or go-live credit's own typed reference, kept in its reason. --}}
                            @if (isset($typedRefs[$entry['id'].$entry['type']]))<span class="text-xs text-zinc-500">({{ $typedRefs[$entry['id'].$entry['type']] }})</span>@endif
                            @if ($entry['type'] === 'DEBIT_ADJUSTMENT' && array_key_exists($entry['id'], $undoable))
                                @php($links = $undoable[$entry['id']])
                                <flux:button size="xs" variant="ghost" wire:click="undo({{ $entry['id'] }})" wire:confirm="Undo this debit of KES {{ Decimal::format($entry['debit']) }}? A matching credit is added; use it only for a debit entered by mistake.{{ $links->isNotEmpty() ? ' If a credit of the same amount typed since ('.$links->map(fn ($l) => 'ADJ-'.$l->id)->implode(', ').') already cancelled it, use Link instead.' : '' }}">Undo</flux:button>
                                @foreach ($links as $link)
                                    <flux:button size="xs" variant="ghost" wire:click="undo({{ $entry['id'] }}, {{ $link->id }})" wire:confirm="Link the credit ADJ-{{ $link->id }} (KES {{ Decimal::format((string) $link->amount) }}, {{ $link->adjustment_date->format('j M Y') }}: {{ \Illuminate\Support\Str::limit($link->reason, 60) }}) as the one that cancelled this debit? No new credit is added. Only if that credit was for this debit.">Link ADJ-{{ $link->id }}</flux:button>
                                @endforeach
                            @elseif ($entry['type'] === 'SERVICE_FEE' && array_key_exists($entry['id'], $waivable))
                                @php($links = $waivable[$entry['id']])
                                <flux:button size="xs" variant="ghost" wire:click="waiveFee({{ $entry['id'] }})" wire:confirm="Waive this new-service fee of KES {{ Decimal::format($entry['debit']) }}? The application was closed before installation; a matching credit is added.{{ $links->isNotEmpty() ? ' If a credit of the same amount typed since ('.$links->map(fn ($l) => 'ADJ-'.$l->id)->implode(', ').') already cancelled it, use Link instead.' : '' }}">Waive fee</flux:button>
                                @foreach ($links as $link)
                                    <flux:button size="xs" variant="ghost" wire:click="waiveFee({{ $entry['id'] }}, {{ $link->id }})" wire:confirm="Link the credit ADJ-{{ $link->id }} (KES {{ Decimal::format((string) $link->amount) }}, {{ $link->adjustment_date->format('j M Y') }}: {{ \Illuminate\Support\Str::limit($link->reason, 60) }}) as the one that cancelled this fee? No new credit is added. Only if that credit was for this fee.">Link ADJ-{{ $link->id }}</flux:button>
                                @endforeach
                            @endif
                            </div>
                        </td>
                        <td data-label="Connection">{{ $entry['connection'] ?? '—' }}</td>
                        <td data-label="Charged" class="text-right">@if (Decimal::compare($entry['debit'], '0') > 0)<x-ui.money :amount="$entry['debit']" />@else <span class="text-zinc-500">—</span> @endif</td>
                        <td data-label="Paid" class="text-right">@if (Decimal::compare($entry['credit'], '0') > 0)<x-ui.money :amount="$entry['credit']" class="text-green-700" />@else <span class="text-zinc-500">—</span> @endif</td>
                        <td data-label="Balance" class="text-right font-medium">
                            @if (Decimal::compare($entry['balance'], '0') < 0)
                                <x-ui.money :amount="ltrim($entry['balance'], '-')" /> CR
                            @else
                                <x-ui.money :amount="$entry['balance']" />
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="p-6 text-center text-zinc-500">No account activity yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($ledger->hasPages())
        <div class="mt-4">{{ $ledger->links() }}</div>
    @endif
</div>
