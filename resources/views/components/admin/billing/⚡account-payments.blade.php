<?php

use App\Models\Customer;
use App\Services\AccountService;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public int $customerId;

    public function with(
        AccountService $accountService
    ): array {
        $customer = Customer::findOrFail(
            $this->customerId
        );

        return [
            'payments' => $accountService->paginatedPayments(
                $customer
            ),
        ];
    }
};

?>

@php($methodLabels = ['MPESA' => 'M-Pesa', 'CASH' => 'Cash', 'BANK' => 'Bank', 'OTHER' => 'Other'])
<div>
    <flux:heading size="lg">Payments</flux:heading>

    <div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Payments received from this customer, newest first</caption>
            <thead>
                <tr>
                    <th scope="col">Received</th>
                    <th scope="col">Method</th>
                    <th scope="col">Reference</th>
                    <th scope="col">Connection</th>
                    <th scope="col" class="text-right">Amount</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payments as $payment)
                    <tr>
                        <td data-label="Received">{{ $payment->paid_at->timezone(\App\Support\BusinessDate::timezone())->format('d M Y H:i') }}</td>
                        <td data-label="Method">{{ $methodLabels[$payment->method] ?? $payment->method }}</td>
                        <td data-label="Reference">{{ $payment->transaction_reference ?? '—' }}</td>
                        <td data-label="Connection">{{ $payment->connection?->connection_number ?? '—' }}</td>
                        <td data-label="Amount" class="text-right font-medium"><x-ui.money :amount="(string) $payment->amount" /></td>
                        <td class="ba-table-actions text-right">
                            <a href="{{ route('admin.payments.receipt', $payment) }}" target="_blank" rel="noopener" class="text-sm font-medium text-teal-700 underline-offset-2 hover:underline ba-touch-link">Receipt</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-6 text-center text-zinc-500">No payments yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($payments->hasPages())
        <div class="mt-4">{{ $payments->links() }}</div>
    @endif
</div>
