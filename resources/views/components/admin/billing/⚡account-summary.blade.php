<?php

use App\Models\Customer;
use App\Services\AccountService;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    public int $customerId;


    /**
     * Re-render the summary whenever an
     * account adjustment is recorded.
     */
    #[On('account-adjustment-recorded')]
    public function refreshSummary(): void
    {
        //
    }


    public function with(
        AccountService $accountService
    ): array {
        $customer = Customer::findOrFail(
            $this->customerId
        );

        $account = $accountService->summary(
            $customer
        );

        return [
            'reconnectionTotals' => $accountService->reconnectionTotals($customer),
            'totalBilled' =>
                $account['total_billed'],

            'totalPaid' =>
                $account[
                    'total_payments_received'
                ],

            'totalOutstanding' =>
                $account[
                    'total_outstanding'
                ],

            'unallocatedCredit' =>
                $account[
                    'unallocated_credit'
                ],

            'serviceFeeOutstanding' => $account['service_fee_outstanding'],

            'accountBalance' =>
                $account[
                    'account_balance'
                ],
        ];
    }
};

?>

<div
    class="
        grid
        gap-4
        md:grid-cols-2
        xl:grid-cols-5
    "
>

    {{-- Total Billed --}}
    <div class="rounded-lg border p-4">

        <div class="text-sm text-zinc-500">
            Water Billed
        </div>

        <div class="mt-1 text-xl font-semibold">

            KES
            {{ number_format(
                $totalBilled,
                2
            ) }}

        </div>

    </div>


    {{-- Total Payments --}}
    <div class="rounded-lg border p-4">

        <div class="text-sm text-zinc-500">
            Total Payments Received
        </div>

        <div class="mt-1 text-xl font-semibold">

            KES
            {{ number_format(
                $totalPaid,
                2
            ) }}

        </div>

    </div>


    {{-- Outstanding Bills --}}
    <div class="rounded-lg border p-4">

        <div class="text-sm text-zinc-500">
            Outstanding Water Bills
        </div>

        <div class="mt-1 text-xl font-semibold">

            KES
            {{ number_format(
                $totalOutstanding,
                2
            ) }}

        </div>

    </div>


    {{-- Unallocated Credit --}}
    <div class="rounded-lg border p-4">

        <div class="text-sm text-zinc-500">
            Unallocated Credit
        </div>

        <div class="mt-1 text-xl font-semibold">

            KES
            {{ number_format(
                $unallocatedCredit,
                2
            ) }}

        </div>

    </div>


    @foreach (['charged' => 'Reconnection Fees Charged', 'paid' => 'Reconnection Fees Paid', 'outstanding' => 'Outstanding Reconnection Fees'] as $key => $label)
        <div class="rounded-lg border p-4">
            <div class="text-sm text-zinc-500">{{ $label }}</div>
            <div class="mt-1 text-xl font-semibold">
                KES {{ number_format($reconnectionTotals[$key], 2) }}
            </div>
        </div>
    @endforeach

    <div class="rounded-lg border p-4">
        <div class="text-sm text-zinc-500">Outstanding New Service Fees</div>
        <div class="mt-1 text-xl font-semibold">
            KES {{ number_format($serviceFeeOutstanding, 2) }}
        </div>
    </div>

    {{-- Account Balance --}}
    <div class="rounded-lg border p-4">

        <div class="text-sm text-zinc-500">
            Consolidated Account Balance (Including Fees)
        </div>

        <div class="mt-1 text-xl font-semibold">

            KES
            {{ number_format(
                abs($accountBalance),
                2
            ) }}

        </div>


        <div class="mt-1 text-xs text-zinc-500">

            @if ($accountBalance > 0)

                Customer owes Belbur

            @elseif ($accountBalance < 0)

                Customer credit

            @else

                Account settled

            @endif

        </div>

    </div>

</div>