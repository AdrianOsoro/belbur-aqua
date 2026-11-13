<?php

use App\Models\Customer;
use App\Queries\BillingDocuments;
use App\Services\AccountService;
use App\Support\Decimal;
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
    public function with(
        AccountService $accountService
    ): array {
        $customer = Customer::findOrFail(
            $this->customerId
        );

        return [
            'ledger' => $accountService->paginatedLedger(
                $customer
            ),
            'customer' => $customer,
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
                        <td data-label="Reference">{{ $entry['reference'] ?? '—' }}</td>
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
