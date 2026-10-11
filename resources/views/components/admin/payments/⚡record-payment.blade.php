<?php

use App\Models\Bill;
use App\Models\Customer;
use App\Services\PaymentService;
use App\Support\Decimal;
use Livewire\WithPagination;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Carbon\Carbon;

new class extends Component
{
    use WithPagination;
    #[Locked]
    public string $operationKey;

    public string $search = '';

    public ?int $selectedCustomerId = null;
    public ?int $selectedBillId = null;

    public string $amount = '';
    public string $method = 'MPESA';
    public string $transactionReference = '';
    public string $paidAt = '';

    public ?string $successMessage = null;

    public function mount(): void
    {
        $this->operationKey = (string) Str::uuid();
        $this->paidAt = now()->format('Y-m-d\TH:i');
    }

    public function selectCustomer(int $customerId): void
    {
        $this->resetPage(pageName: 'billsPage');
        $this->selectedCustomerId = $customerId;
        $this->selectedBillId = null;
        $this->successMessage = null;
    }

    public function selectBill(int $billId): void
    {
        $this->selectedBillId = $billId;

        $bill = Bill::query()->withSum('paymentAllocations', 'amount')->findOrFail($billId);

        $this->amount = $this->outstandingAmount($bill);
    }

    public function clearSelection(): void
    {
        $this->resetPage(pageName: 'billsPage');
        $this->selectedCustomerId = null;
        $this->selectedBillId = null;
        $this->amount = '';
        $this->successMessage = null;
    }

    public function recordPayment(PaymentService $paymentService): void
    {
        $this->validate([
            'selectedCustomerId' => ['required', 'integer'],
            'selectedBillId' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'in:MPESA,CASH,BANK,OTHER'],
            'transactionReference' => ['nullable', 'string', 'max:100'],
            'paidAt' => ['required', 'date'],
        ]);

        try {
            $customer = Customer::findOrFail($this->selectedCustomerId);
            $bill = $this->selectedBillId ? Bill::findOrFail($this->selectedBillId) : null;
            $paymentService->recordAndAllocate(
                $customer,
                $bill,
                $this->amount,
                $this->method,
                Carbon::parse($this->paidAt),
                Auth::user(),
                $this->transactionReference ?: null,
                operationKey: $this->operationKey,
            );
            $this->operationKey = (string) Str::uuid();
        
            $this->successMessage =
                'Payment of KES '.
                number_format((float) $this->amount, 2).
                ' recorded successfully.';
        
            $this->selectedBillId = null;
            $this->amount = '';
            $this->transactionReference = '';
        
        } catch (QueryException $e) {
            report($e);
            $this->addError('amount', 'Unable to record payment. Please try again.');
        } catch (\RuntimeException $e) {
            if ($e::class !== \RuntimeException::class) {
                report($e);
            }
            $this->addError('amount', $e::class === \RuntimeException::class
                ? $e->getMessage()
                : 'Unable to record payment. Please try again.');
        } catch (\Throwable $e) {
            report($e);
            $this->addError('amount', 'Unable to record payment. Please try again.');
        }
    }

    private function outstandingAmount(Bill $bill): string
    {
        $remaining = Decimal::subtract((string) $bill->total_charges, (string) ($bill->payment_allocations_sum_amount ?? '0'), 2);

        return Decimal::compare($remaining, '0', 2) > 0 ? $remaining : '0.00';
    }

    public function with(): array
    {
        $customers = collect();

        if (! $this->selectedCustomerId && strlen(trim($this->search)) >= 2) {
            $search = trim($this->search);

            $customers = Customer::query()
                ->where(function ($query) use ($search) {
                    $query
                        ->where('name', 'ilike', "%{$search}%")
                        ->orWhere(
                            'customer_number',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'phone',
                            'ilike',
                            "%{$search}%"
                        )
                        ->orWhereHas(
                            'connections',
                            function ($query) use ($search) {
                                $query->where(
                                    'connection_number',
                                    'ilike',
                                    "%{$search}%"
                                );
                            }
                        );
                })
                ->limit(10)
                ->get();
        }

        $selectedCustomer = null;
        $outstandingBills = collect();

        if ($this->selectedCustomerId) {
            $selectedCustomer = Customer::query()

                ->find($this->selectedCustomerId);

            if ($selectedCustomer) {
                $outstandingBills = Bill::query()
                    ->with('connection')
                    ->withSum('paymentAllocations', 'amount')
                    ->whereHas(
                        'connection',
                        fn ($query) =>
                            $query->where(
                                'customer_id',
                                $selectedCustomer->id
                            )
                    )
                    ->whereIn(
                        'status',
                        ['UNPAID', 'PARTIALLY_PAID']
                    )
                    ->orderBy('billing_period')
                    ->orderBy('id')
                    ->paginate(20, pageName: 'billsPage')
                    ->through(function (Bill $bill) {
                        $bill->outstanding_amount = $this->outstandingAmount($bill);

                        return $bill;
                    });
            }
        }

        return [
            'customers' => $customers,
            'selectedCustomer' => $selectedCustomer,
            'outstandingBills' => $outstandingBills,
        ];
    }
};
?>

<div class="space-y-6">

    <div>
        <flux:heading size="xl">
            Record Payment
        </flux:heading>

        <flux:text class="mt-2">
            Search for a customer and allocate a payment
            to an outstanding water bill.
        </flux:text>
    </div>

    @if ($successMessage)
        <div class="rounded-lg border p-4">
            {{ $successMessage }}
        </div>
    @endif

    {{-- Customer search --}}
    <div class="space-y-3">

        <flux:input
            wire:model.live.debounce.300ms="search"
            label="Search customer"
            placeholder="Name, customer number, phone or connection"
        />

        @if (
            strlen(trim($search)) >= 2 &&
            ! $selectedCustomerId
        )
            <div class="space-y-2">

                @forelse ($customers as $customer)

                    <button
                        type="button"
                        wire:click="selectCustomer({{ $customer->id }})"
                        class="w-full rounded-lg border p-4 text-left hover:bg-zinc-50 dark:hover:bg-zinc-800"
                    >
                        <div class="font-semibold">
                            {{ $customer->name }}
                        </div>

                        <div class="text-sm text-zinc-500">
                            {{ $customer->customer_number }}

                            @if ($customer->phone)
                                · {{ $customer->phone }}
                            @endif
                        </div>
                    </button>

                @empty

                    <div class="text-sm text-zinc-500">
                        No customers found.
                    </div>

                @endforelse

            </div>
        @endif

    </div>

    {{-- Selected customer --}}
    @if ($selectedCustomer)

        <div class="rounded-lg border p-4">

            <div class="flex items-start justify-between">

                <div>
                    <div class="font-semibold">
                        {{ $selectedCustomer->name }}
                    </div>

                    <div class="text-sm text-zinc-500">
                        {{ $selectedCustomer->customer_number }}
                    </div>
                </div>

                <flux:button
                    size="sm"
                    variant="ghost"
                    wire:click="clearSelection"
                >
                    Change
                </flux:button>

            </div>

        </div>

        {{-- Outstanding bills --}}
        <div class="space-y-3">

            <flux:heading size="lg">
                Outstanding Bills
            </flux:heading>

            @forelse ($outstandingBills as $bill)

                <button
                    type="button"
                    wire:click="selectBill({{ $bill->id }})"
                    class="w-full rounded-lg border p-4 text-left hover:bg-zinc-50 dark:hover:bg-zinc-800"
                >

                    <div class="flex justify-between gap-4">

                        <div>
                            <div class="font-semibold">
                                {{ $bill->bill_number }}
                            </div>

                            <div class="text-sm text-zinc-500">
                                {{ $bill->billing_period->format('F Y') }}
                                ·
                                {{ $bill->connection->connection_number }}
                            </div>
                        </div>

                        <div class="text-right">

                            <div class="font-semibold">
                                KES
                                {{ number_format(
                                    $bill->outstanding_amount,
                                    2
                                ) }}
                            </div>

                            <div class="text-sm text-zinc-500">
                                {{ $bill->status }}
                            </div>

                        </div>

                    </div>

                </button>

                @empty

                    <div class="rounded-lg border p-4">
                        <div class="font-medium">
                            No outstanding bills
                        </div>

                        <div class="mt-1 text-sm text-zinc-500">
                            You can still record a payment.
                            The full amount will be stored as
                            unallocated customer credit.
                        </div>
                    </div>

            @endforelse

            @if ($outstandingBills instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                {{ $outstandingBills->links() }}
            @endif

        </div>

    @endif

    {{-- Payment form --}}
    @if ($selectedCustomer)

        <form
            wire:submit="recordPayment"
            class="space-y-4 rounded-lg border p-5"
        >

            <flux:heading size="lg">
                Payment Details
            </flux:heading>

            @if (! $selectedBillId)

                <div class="rounded-lg border p-3 text-sm">
                    No bill selected. This payment will be recorded
                    as unallocated customer credit.
                </div>

            @endif

            <flux:input
                wire:model="amount"
                label="Amount (KES)"
                type="number"
                step="0.01"
                min="0.01"
            />

            <flux:select
                wire:model="method"
                label="Payment Method"
            >
                <flux:select.option value="MPESA">
                    M-Pesa
                </flux:select.option>

                <flux:select.option value="CASH">
                    Cash
                </flux:select.option>

                <flux:select.option value="BANK">
                    Bank
                </flux:select.option>

                <flux:select.option value="OTHER">
                    Other
                </flux:select.option>
            </flux:select>

            <flux:input
                wire:model="transactionReference"
                label="Transaction Reference"
                placeholder="e.g. M-Pesa reference"
            />

            <flux:input
                wire:model="paidAt"
                label="Payment Date / Time"
                type="datetime-local"
            />

            @error('amount')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            @error('selectedBillId')
                <div class="text-sm text-red-600">
                    {{ $message }}
                </div>
            @enderror

            <flux:button
                type="submit"
                variant="primary"
                wire:loading.attr="disabled"
            >
                Record Payment
            </flux:button>

        </form>

    @endif

</div>