<?php

use App\Models\Customer;
use App\Services\AccountService;
use App\Support\Decimal;
use Livewire\Attributes\Locked;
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

    /** @return array<string, mixed> */
    public function with(
        AccountService $accountService
    ): array {
        $customer = Customer::findOrFail(
            $this->customerId
        );

        return [
            'bills' => $accountService->paginatedBills(
                $customer
            ),

            'accountService' => $accountService,
            'earlier' => \App\Queries\SheetHistory::billsOf($this->customerId),
        ];
    }
};

?>

<div>
    <flux:heading level="2" size="lg">Bills</flux:heading>

    <div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Water bills for this customer, newest first</caption>
            <thead>
                <tr>
                    <th scope="col">Month</th>
                    <th scope="col">Connection</th>
                    <th scope="col" class="text-right">Water used</th>
                    <th scope="col" class="text-right">Bill</th>
                    <th scope="col" class="text-right">Paid</th>
                    <th scope="col" class="text-right">Still due</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($bills as $bill)
                    @php
                        // Exact decimal arithmetic, never floats, for money.
                        $allocated = Decimal::normalize((string) ($bill->allocated_amount ?? '0'));
                        $outstanding = Decimal::subtract((string) $bill->total_charges, $allocated);
                        $outstanding = Decimal::compare($outstanding, '0') > 0 ? $outstanding : '0.00';
                        $overdue = Decimal::compare($outstanding, '0') > 0 && $bill->due_date->lt(\App\Support\BusinessDate::today());
                    @endphp
                    <tr>
                        <td data-label="Month" class="font-medium text-zinc-900">{{ $bill->billing_period->format('M Y') }}</td>
                        <td data-label="Connection">{{ $bill->connection->connection_number }}</td>
                        <td data-label="Water used" class="text-right tabular-nums">{{ Decimal::quantity((string) $bill->consumption) }} m³</td>
                        <td data-label="Bill" class="text-right"><x-ui.money :amount="(string) $bill->total_charges" /></td>
                        <td data-label="Paid" class="text-right"><x-ui.money :amount="$allocated" /></td>
                        <td data-label="Still due" @class(['ba-stack-key', 'text-right', 'font-semibold text-amber-700' => $overdue, 'font-semibold text-zinc-900' => ! $overdue && Decimal::compare($outstanding, '0') > 0])><x-ui.money :amount="$outstanding" /></td>
                        <td data-label="Status" class="whitespace-nowrap"><x-ui.status-badge :status="$bill->status" />@if ($overdue) <flux:badge size="sm" color="amber">Overdue</flux:badge>@endif @if ($bill->meterReading?->is_estimated)<flux:badge size="sm" color="amber" title="{{ $bill->meterReading->estimate_basis }}">Estimated</flux:badge>@endif</td>
                        <td class="ba-table-actions text-right">
                            <a href="{{ route('admin.billing.bills.print', $bill) }}" target="_blank" rel="noopener" class="text-sm font-medium text-accent underline-offset-2 hover:underline ba-touch-link">Print bill</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="whitespace-normal p-4 max-sm:!block"><x-ui.empty title="No bills yet">A bill is issued when a billing reading is recorded for one of this customer's connections.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($bills->hasPages())
        <div class="mt-4">{{ $bills->links() }}</div>
    @endif

    @if ($earlier->isNotEmpty())
        @php($details = $earlier->contains(fn ($bill) => $bill->total_due !== null))
        <section class="mt-8" aria-labelledby="earlier-bills-heading">
            <flux:heading level="3" id="earlier-bills-heading">Before the app</flux:heading>
            <flux:text class="mt-1">From the Google Sheet, to look back on. What was still owed is already in the opening balance.</flux:text>
            <div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="sr-only">Bills from before the app, newest first</caption>
                    <thead><tr><th scope="col">Month</th><th scope="col" class="text-right">Previous reading</th><th scope="col" class="text-right">Reading</th><th scope="col" class="text-right">Water used</th><th scope="col" class="text-right">Bill</th>@if ($details)<th scope="col" class="text-right">Arrears</th><th scope="col" class="text-right">Total due</th><th scope="col" class="text-right">Paid</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($earlier as $bill)
                            <tr wire:key="earlier-bill-{{ $bill->id }}">
                                <td data-label="Month" class="font-medium text-zinc-900">{{ \Carbon\CarbonImmutable::parse($bill->billing_period)->format('M Y') }}</td>
                                <td data-label="Previous reading" class="text-right tabular-nums">{{ $bill->previous_reading !== null ? Decimal::quantity((string) $bill->previous_reading) : '—' }}</td>
                                <td data-label="Reading" class="text-right tabular-nums">{{ $bill->current_reading !== null ? Decimal::quantity((string) $bill->current_reading) : '—' }}</td>
                                <td data-label="Water used" class="text-right tabular-nums">{{ Decimal::quantity((string) $bill->consumption) }} m³</td>
                                <td data-label="Bill" class="ba-stack-key text-right"><x-ui.money :amount="(string) $bill->total_charges" /></td>
                                @if ($details)
                                    @foreach (['Arrears' => $bill->arrears, 'Total due' => $bill->total_due, 'Paid' => $bill->paid_amount] as $label => $amount)
                                        <td data-label="{{ $label }}" class="text-right">@if ($amount !== null)<x-ui.money :amount="(string) $amount" />@else — @endif</td>
                                    @endforeach
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
