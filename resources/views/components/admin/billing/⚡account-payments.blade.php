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

<div>

    <flux:heading size="sm">
        Payments
    </flux:heading>

    <div
        class="
            mt-3
            overflow-x-auto
            rounded-lg
            border
        "
    >

        <table class="w-full text-sm">

            <thead class="border-b text-left">

                <tr>

                    <th class="p-3">
                        Date
                    </th>

                    <th class="p-3">
                        Method
                    </th>

                    <th class="p-3">
                        Reference
                    </th>

                    <th class="p-3">
                        Connection
                    </th>

                    <th class="p-3 text-right">
                        Amount
                    </th>

                </tr>

            </thead>

            <tbody>

                @forelse ($payments as $payment)

                    <tr
                        class="
                            border-b
                            last:border-b-0
                        "
                    >

                        <td class="p-3">

                            {{ $payment
                                ->paid_at
                                ->format(
                                    'd M Y H:i'
                                ) }}

                        </td>

                        <td class="p-3">
                            {{ $payment->method }}
                        </td>

                        <td class="p-3">

                            {{ $payment
                                ->transaction_reference
                                ?? '—'
                            }}

                        </td>

                        <td class="p-3">

                            {{ $payment->connection
                                ? $payment
                                    ->connection
                                    ->connection_number
                                : '—'
                            }}

                        </td>

                        <td class="p-3 text-right">

                            KES
                            {{ number_format(
                                (float) $payment
                                    ->amount,
                                2
                            ) }}

                        </td>

                    </tr>

                @empty

                    <tr>

                        <td
                            colspan="5"
                            class="
                                p-6
                                text-center
                                text-zinc-500
                            "
                        >
                            No payments recorded.
                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>

    </div>

    @if ($payments->hasPages())
        <div class="mt-4">
            {{ $payments->links() }}
        </div>
    @endif

</div>