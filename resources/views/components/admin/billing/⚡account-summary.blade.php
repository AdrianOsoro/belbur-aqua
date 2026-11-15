<?php

use App\Models\Customer;
use App\Services\AccountService;
use App\Support\Decimal;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    public int $customerId;

    /** Re-render the summary whenever an account adjustment is recorded. */
    #[On('account-adjustment-recorded')]
    public function refreshSummary(): void {}

    /** @return array<string, mixed> */
    public function with(AccountService $accounts): array
    {
        $customer = Customer::findOrFail($this->customerId);
        $summary = $accounts->summary($customer);
        $parts = $accounts->chargeBreakdown($customer);
        $charged = array_reduce(['water_bills', 'reconnection_fees', 'service_fees', 'debit_adjustments'], fn (string $sum, string $key) => Decimal::add($sum, $parts[$key]), '0.00');
        $paid = Decimal::add($parts['payments'], $parts['credit_adjustments']);
        $reconnection = $accounts->reconnectionTotals($customer);

        return [
            'summary' => $summary,
            'parts' => $parts,
            'charged' => $charged,
            'paid' => $paid,
            'due' => [
                'Water bills' => $summary['total_outstanding'],
                'Reconnection fees' => $reconnection['outstanding'],
                'New service fees' => $summary['service_fee_outstanding'],
            ],
        ];
    }
};
?>

<div class="space-y-5">
    {{-- The balance itself is in the page header; this tab shows how it is made up. --}}
    @if (Decimal::compare($summary['unallocated_credit'], '0') > 0)
        <x-ui.notice>
            <x-ui.money :amount="$summary['unallocated_credit']" class="font-semibold" /> of payments is unused credit and will go towards the next bill.
        </x-ui.notice>
    @endif

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="charged-heading">
            <flux:heading level="2" id="charged-heading" size="lg">Charged</flux:heading>
            <dl class="mt-3 divide-y divide-zinc-100 text-sm">
                @foreach (['Water bills' => 'water_bills', 'Reconnection fees' => 'reconnection_fees', 'New service fees' => 'service_fees', 'Opening balance and debit adjustments' => 'debit_adjustments'] as $label => $key)
                    <div class="flex justify-between gap-4 py-2"><dt class="text-zinc-600">{{ $label }}</dt><dd><x-ui.money :amount="$parts[$key]" /></dd></div>
                @endforeach
                <div class="flex justify-between gap-4 py-2 font-semibold"><dt>Total charged</dt><dd><x-ui.money :amount="$charged" /></dd></div>
            </dl>
        </section>

        <section class="rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="paid-heading">
            <flux:heading level="2" id="paid-heading" size="lg">Paid and credited</flux:heading>
            <dl class="mt-3 divide-y divide-zinc-100 text-sm">
                <div class="flex justify-between gap-4 py-2"><dt class="text-zinc-600">Payments received</dt><dd><x-ui.money :amount="$parts['payments']" /></dd></div>
                <div class="flex justify-between gap-4 py-2"><dt class="text-zinc-600">Credit adjustments</dt><dd><x-ui.money :amount="$parts['credit_adjustments']" /></dd></div>
                <div class="flex justify-between gap-4 py-2 font-semibold"><dt>Total paid and credited</dt><dd><x-ui.money :amount="$paid" /></dd></div>
            </dl>
        </section>
    </div>

    <section class="rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="due-heading">
        <flux:heading level="2" id="due-heading" size="lg">Still due</flux:heading>
        <dl class="mt-3 grid gap-3 sm:grid-cols-3">
            @foreach ($due as $label => $amount)
                <div class="rounded-lg bg-zinc-50 p-3">
                    <dt class="text-xs font-medium text-zinc-500">{{ $label }}</dt>
                    <dd class="mt-1 text-lg font-semibold text-zinc-900"><x-ui.money :amount="$amount" /></dd>
                </div>
            @endforeach
        </dl>
    </section>
</div>
