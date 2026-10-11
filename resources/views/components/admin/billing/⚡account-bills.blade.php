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
            'bills' => $accountService->paginatedBills(
                $customer
            ),

            'accountService' => $accountService,
        ];
    }
};

?>

<div>

    <flux:heading size="sm">
        Bills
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
                        Period
                    </th>

                    <th class="p-3">
                        Connection
                    </th>

                    <th class="p-3 text-right">
                        Consumption
                    </th>

                    <th class="p-3 text-right">
                        Bill
                    </th>

                    <th class="p-3 text-right">
                        Paid
                    </th>

                    <th class="p-3 text-right">
                        Outstanding
                    </th>

                    <th class="p-3">
                        Status
                    </th>

                </tr>

            </thead>


            <tbody>

                @forelse ($bills as $bill)

                    @php
                        $allocated =
                            (float) ($bill
                                ->allocated_amount ?? 0);

                        $outstanding = max(
                            0,
                            (float) $bill->total_charges
                                - $allocated
                        );
                    @endphp

                    <tr
                        class="
                            border-b
                            last:border-b-0
                        "
                    >

                        <td class="p-3">

                            {{ $bill
                                ->billing_period
                                ->format('M Y') }}

                        </td>


                        <td class="p-3">

                            {{ $bill
                                ->connection
                                ->connection_number }}

                        </td>


                        <td class="p-3 text-right">

                            {{ number_format(
                                (float) $bill
                                    ->consumption,
                                4
                            ) }}
                            m³

                        </td>


                        <td class="p-3 text-right">

                            KES
                            {{ number_format(
                                (float) $bill
                                    ->total_charges,
                                2
                            ) }}

                        </td>


                        <td class="p-3 text-right">

                            KES
                            {{ number_format(
                                $allocated,
                                2
                            ) }}

                        </td>


                        <td class="p-3 text-right">

                            KES
                            {{ number_format(
                                $outstanding,
                                2
                            ) }}

                        </td>


                        <td class="p-3">
                            {{ $bill->status }}
                        </td>

                    </tr>

                @empty

                    <tr>

                        <td
                            colspan="7"
                            class="
                                p-6
                                text-center
                                text-zinc-500
                            "
                        >
                            No bills recorded.
                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>

    </div>

    @if ($bills->hasPages())
        <div class="mt-4">
            {{ $bills->links() }}
        </div>
    @endif

</div>