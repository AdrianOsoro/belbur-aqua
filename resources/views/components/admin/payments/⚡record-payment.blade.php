<?php

use App\Models\Bill;
use App\Models\AccountAdjustment;
use App\Models\ReconnectionRequest;
use App\Models\Customer;
use App\Services\PaymentService;
use App\Support\Decimal;
use Livewire\WithPagination;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
    public ?int $selectedReconnectionRequestId = null;
    public ?int $selectedAdjustmentId = null;
    public string $allocationReason = '';
    public bool $showAllocationHistory = false;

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
        $this->automaticAllocation();
        $this->resetPage(pageName: 'chargesPage');
        $this->showAllocationHistory = false;
        $this->successMessage = null;
    }

    public function selectBill(int $billId): void
    {
        $bill = Bill::query()->withSum('paymentAllocations', 'amount')
            ->whereHas('connection', fn ($query) => $query->where('customer_id', $this->selectedCustomerId))->find($billId);
        if (! $bill) {
            $this->addError('selectedBillId', 'Select a bill belonging to this customer.');

            return;
        }
        $this->automaticAllocation();
        $this->selectedBillId = $billId;
        $this->amount = $this->outstandingAmount($bill);
    }

    public function selectCharge(string $type, int $id, PaymentService $service): void
    {
        $customer = Customer::findOrFail($this->selectedCustomerId);
        $charge = $service->eligibleCharges($customer)->where('target_type', $type)->where('id', $id)->first();
        if (! $charge || ! in_array($type, ['reconnection_request_id', 'account_adjustment_id'], true)) {
            $this->addError('target', 'Select an eligible charge belonging to this customer.');

            return;
        }
        $this->automaticAllocation();
        if ($type === 'reconnection_request_id') {
            $this->selectedReconnectionRequestId = $id;
        } else {
            $this->selectedAdjustmentId = $id;
        }
        $this->amount = Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount);
    }

    public function automaticAllocation(): void
    {
        $this->reset('selectedBillId', 'selectedReconnectionRequestId', 'selectedAdjustmentId', 'allocationReason');
        $this->resetValidation();
    }

    public function viewAllocationHistory(): void
    {
        $this->showAllocationHistory = true;
    }

    public function clearSelection(): void
    {
        $this->resetPage(pageName: 'billsPage');
        $this->selectedCustomerId = null;
        $this->automaticAllocation();
        $this->showAllocationHistory = false;
        $this->amount = '';
        $this->successMessage = null;
    }

    public function recordPayment(PaymentService $paymentService): void
    {
        abort_unless(Auth::user()?->active && Auth::user()?->role === 'ADMIN', 403);
        $this->successMessage = null;
        $targeted = $this->selectedBillId || $this->selectedReconnectionRequestId || $this->selectedAdjustmentId;
        $this->validate([
            'selectedCustomerId' => ['required', 'integer'],
            'selectedBillId' => ['nullable', 'integer'],
            'selectedReconnectionRequestId' => ['nullable', 'integer'],
            'selectedAdjustmentId' => ['nullable', 'integer'],
            'allocationReason' => [$targeted ? 'required' : 'nullable', 'string', 'max:2000'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'in:MPESA,CASH,BANK,OTHER'],
            'transactionReference' => ['nullable', 'string', 'max:100'],
            'paidAt' => ['required', 'date'],
        ]);
        if ($targeted && trim($this->allocationReason) === '') {
            $this->addError('allocationReason', 'An allocation override reason is required.');

            return;
        }
        if (count(array_filter([$this->selectedBillId, $this->selectedReconnectionRequestId, $this->selectedAdjustmentId])) > 1) {
            $this->addError('target', 'Choose only one target, or automatic allocation.');

            return;
        }

        try {
            $customer = Customer::findOrFail($this->selectedCustomerId);
            $bill = $this->selectedBillId ? Bill::whereHas('connection', fn ($query) => $query->where('customer_id', $customer->id))->findOrFail($this->selectedBillId) : null;
            $request = $this->selectedReconnectionRequestId ? ReconnectionRequest::where('customer_id', $customer->id)->findOrFail($this->selectedReconnectionRequestId) : null;
            $adjustment = $this->selectedAdjustmentId ? AccountAdjustment::where('customer_id', $customer->id)
                ->whereIn('type', ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT'])->findOrFail($this->selectedAdjustmentId) : null;
            $paymentService->recordAndAllocate(
                $customer,
                $bill,
                $this->amount,
                $this->method,
                Carbon::parse($this->paidAt),
                Auth::user(),
                $this->transactionReference ?: null,
                operationKey: $this->operationKey,
                reconnectionRequest: $request,
                allocationReason: $targeted ? $this->allocationReason : null,
                accountAdjustment: $adjustment,
            );
            $this->operationKey = (string) Str::uuid();
        
            $this->successMessage =
                'Payment of KES '.
                number_format((float) $this->amount, 2).
                ' recorded successfully.';
        
            $this->automaticAllocation();
            $this->amount = '';
            $this->transactionReference = '';
        
        } catch (ValidationException $e) {
            throw $e;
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
            'otherCharges' => $selectedCustomer ? app(PaymentService::class)->eligibleCharges($selectedCustomer)
                ->whereIn('target_type', ['reconnection_request_id', 'account_adjustment_id'])
                ->paginate(20, pageName: 'chargesPage') : collect(),
            'allocationHistory' => $selectedCustomer && $this->showAllocationHistory
                ? DB::table('payment_allocation_operations as operations')
                    ->join('payment_allocations as allocations', 'allocations.id', '=', 'operations.payment_allocation_id')
                    ->join('payments', 'payments.id', '=', 'allocations.payment_id')
                    ->leftJoin('users', 'users.id', '=', 'operations.allocated_by')
                    ->leftJoin('bills', 'bills.id', '=', 'allocations.bill_id')
                    ->leftJoin('reconnection_requests as requests', 'requests.id', '=', 'allocations.reconnection_request_id')
                    ->leftJoin('account_adjustments as adjustments', 'adjustments.id', '=', 'allocations.account_adjustment_id')
                    ->where('payments.customer_id', $selectedCustomer->id)->orderByDesc('operations.id')->limit(50)
                    ->get(['operations.amount', 'operations.created_at', 'operations.allocation_mode', 'operations.reason',
                        'users.name as actor', 'bills.bill_number', 'requests.request_number', 'adjustments.reference as adjustment_reference', 'allocations.account_adjustment_id'])
                : collect(),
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
            automatically oldest-first, or choose an audited charge target.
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

        @if ($selectedCustomer->migration_hold && ! $errors->has('customer'))
            <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                This customer is on migration hold. Customer-specific service and financial operations are unavailable. Releasing the hold is not available in this phase.
            </div>
        @endif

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
                            Other eligible charges may still be settled by automatic allocation.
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

            <flux:button type="button" wire:click="automaticAllocation">Automatic oldest-first (default)</flux:button>
            <p class="text-sm">Automatic receipts settle oldest eligible water bills, reconnection fees and opening/debit adjustments. A selected target is settled first; excess then settles other charges oldest-first. Only the remainder becomes customer credit. Fee payments cannot be reused as water credit.</p>
            @foreach ($otherCharges as $charge)
                <flux:button type="button" wire:click="selectCharge('{{ $charge->target_type }}', {{ $charge->id }})">
                    {{ $charge->target_type === 'reconnection_request_id' ? 'Reconnection fee' : 'Opening / debit adjustment' }}
                    #{{ $charge->id }} · {{ $charge->charge_date }} · Outstanding KES {{ \App\Support\Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount) }}
                </flux:button>
            @endforeach
            @if ($otherCharges instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                {{ $otherCharges->links() }}
            @endif
            @if ($selectedBillId || $selectedReconnectionRequestId || $selectedAdjustmentId)
                <p>ADMIN target: {{ $selectedBillId ? 'Water bill #'.$selectedBillId : ($selectedReconnectionRequestId ? 'Reconnection fee #'.$selectedReconnectionRequestId : 'Adjustment #'.$selectedAdjustmentId) }}. Actor: {{ auth()->user()->name }}.</p>
                <flux:textarea wire:model="allocationReason" label="Mandatory allocation override reason" />
            @else
                <p>Automatic oldest-first selected.</p>
            @endif
            <flux:button type="button" wire:click="viewAllocationHistory">View allocation history</flux:button>
            @if ($showAllocationHistory)
                <div class="space-y-2 rounded-lg border p-3">
                    <p>Latest 50 allocation operations</p>
                    @forelse ($allocationHistory as $operation)
                        <p>{{ $operation->created_at }} · {{ $operation->actor ?? 'System' }} · {{ $operation->allocation_mode ?? 'Legacy' }} · KES {{ $operation->amount }} · {{ $operation->bill_number ?? $operation->request_number ?? $operation->adjustment_reference ?? ('Adjustment #'.$operation->account_adjustment_id) }} · {{ $operation->reason }}</p>
                    @empty
                        <p>No allocation history.</p>
                    @endforelse
                </div>
            @endif
            @foreach ($errors->all() as $message)
                <p role="alert" class="text-sm text-red-600">{{ $message }}</p>
            @endforeach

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