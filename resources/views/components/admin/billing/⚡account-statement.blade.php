<?php

use App\Models\Customer;
use App\Services\AccountService;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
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
        ];
    }
};

?>

<div>

    <div
        class="
            flex
            items-center
            justify-between
            gap-4
        "
    >

        <div>

            <flux:heading size="sm">
                Account Statement
            </flux:heading>

            <flux:text class="mt-1">
                Chronological history of bills,
                reconnection fees, payments and account adjustments.
            </flux:text>

        </div>

    </div>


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
                        Type
                    </th>

                    <th class="p-3">
                        Reference
                    </th>

                    <th class="p-3">
                        Connection
                    </th>

                    <th class="p-3 text-right">
                        Debit
                    </th>

                    <th class="p-3 text-right">
                        Credit
                    </th>

                    <th class="p-3 text-right">
                        Balance
                    </th>

                </tr>

            </thead>


            <tbody>

                @forelse ($ledger as $entry)

                    <tr
                        class="
                            border-b
                            last:border-b-0
                        "
                    >

                        {{-- Date --}}
                        <td class="p-3">

                            {{ \Illuminate\Support\Carbon::parse(
                                $entry['date']
                            )->format('d M Y') }}

                        </td>


                        {{-- Transaction type --}}
                        <td class="p-3">

                            <span class="font-medium">

                                @switch($entry['type'])

                                    @case('BILL')
                                        Bill
                                        @break

                                    @case('PAYMENT')
                                        Payment
                                        @break

                                    @case('RECONNECTION_FEE')
                                        Reconnection Fee
                                        @break

                                    @case('SERVICE_FEE')
                                        New Service Fee
                                        @break

                                    @case('SERVICE_FEE_PAYMENT')
                                        New Service Fee Payment
                                        @break

                                    @case('OPENING_BALANCE')
                                        Opening Balance
                                        @break

                                    @case('DEBIT_ADJUSTMENT')
                                        Debit Adjustment
                                        @break

                                    @case('CREDIT_ADJUSTMENT')
                                        Credit Adjustment
                                        @break

                                    @default
                                        {{ $entry['type'] }}

                                @endswitch

                            </span>

                        </td>


                        {{-- Reference --}}
                        <td class="p-3">

                            {{ $entry['reference']
                                ?? '—' }}

                        </td>


                        {{-- Connection --}}
                        <td class="p-3">

                            {{ $entry['connection']
                                ?? '—' }}

                        </td>


                        {{-- Debit --}}
                        <td class="p-3 text-right">

                            @if ($entry['debit'] > 0)

                                KES
                                {{ number_format(
                                    $entry['debit'],
                                    2
                                ) }}

                            @else

                                —

                            @endif

                        </td>


                        {{-- Credit --}}
                        <td class="p-3 text-right">

                            @if ($entry['credit'] > 0)

                                KES
                                {{ number_format(
                                    $entry['credit'],
                                    2
                                ) }}

                            @else

                                —

                            @endif

                        </td>


                        {{-- Running balance --}}
                        <td
                            class="
                                p-3
                                text-right
                                font-medium
                            "
                        >

                            @if ($entry['balance'] < 0)

                                KES
                                {{ number_format(
                                    abs(
                                        $entry['balance']
                                    ),
                                    2
                                ) }}
                                CR

                            @else

                                KES
                                {{ number_format(
                                    $entry['balance'],
                                    2
                                ) }}

                            @endif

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

                            No account activity recorded.

                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>

    </div>

    @if ($ledger->hasPages())
        <div class="mt-4">
            {{ $ledger->links() }}
        </div>
    @endif

</div>