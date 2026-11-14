<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceFee;
use App\Queries\CustomerDirectory;
use App\Services\AccountService;
use App\Services\PaymentService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
    public string $operationKey;

    public string $search = '';

    public ?int $selectedCustomerId = null;

    public ?int $selectedBillId = null;

    public ?int $selectedReconnectionRequestId = null;

    public ?int $selectedAdjustmentId = null;

    public ?int $selectedServiceFeeId = null;

    public string $allocationReason = '';

    public bool $showAllocationHistory = false;

    public string $amount = '';

    public string $method = 'MPESA';

    public string $transactionReference = '';

    /** The administrator confirmed a repeated (non-M-Pesa) reference is a different payment. */
    public bool $differentPayment = false;

    /** Ticked to record a payment the same as one recorded for this customer a few minutes ago. */
    public bool $confirmRepeat = false;

    /** Date and time as staff read it on the business clock (Africa/Nairobi by default). */
    public string $paidAt = '';

    public ?string $successMessage = null;

    #[Locked]
    public ?int $receiptPaymentId = null;

    public function mount(): void
    {
        $this->operationKey = (string) Str::uuid();
        $this->paidAt = BusinessDate::now()->format('Y-m-d\TH:i');

        // Opened from a customer's page: start with that customer selected.
        $customerId = request()->query('customer');
        if (is_string($customerId) && ctype_digit($customerId) && Customer::query()->whereKey((int) $customerId)->exists()) {
            $this->selectCustomer((int) $customerId);

            // ...and, from a charge's own page (a new service fee), with that charge chosen.
            $charge = request()->query('charge');
            if (is_string($charge) && preg_match('/\A(service_fee_id|reconnection_request_id|account_adjustment_id):([1-9][0-9]{0,18})\z/', $charge, $match) === 1) {
                $this->selectCharge($match[1], (int) $match[2], app(PaymentService::class));
                if ($match[1] === 'service_fee_id' && ! $this->getErrorBag()->has('target')) {
                    $this->allocationReason = 'New service fee payment';
                }
            }
        }
    }

    public function selectCustomer(int $customerId): void
    {
        $this->resetPage(pageName: 'billsPage');
        $this->selectedCustomerId = $customerId;
        $this->automaticAllocation();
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
        $charge = $service->eligibleCharges($customer, includeServiceFees: true)->where('target_type', $type)->where('id', $id)->first();
        if (! $charge || ! in_array($type, ['reconnection_request_id', 'account_adjustment_id', 'service_fee_id'], true)) {
            $this->addError('target', 'Select an eligible charge belonging to this customer.');

            return;
        }
        $this->automaticAllocation();
        match ($type) {
            'reconnection_request_id' => $this->selectedReconnectionRequestId = $id,
            'service_fee_id' => $this->selectedServiceFeeId = $id,
            default => $this->selectedAdjustmentId = $id,
        };
        $this->amount = Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount);
    }

    public function automaticAllocation(): void
    {
        $this->reset('selectedBillId', 'selectedReconnectionRequestId', 'selectedAdjustmentId', 'selectedServiceFeeId', 'allocationReason');
        $this->resetValidation();
    }

    public function viewAllocationHistory(): void
    {
        $this->showAllocationHistory = ! $this->showAllocationHistory;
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

    /** Validate and open the confirmation step; the payment is only written by recordPayment(). */
    public function review(): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $this->successMessage = null;
        if ($this->validatePayment()) {
            Flux::modal('confirm-payment')->show();
        }
    }

    public function recordPayment(PaymentService $paymentService): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $this->successMessage = null;
        if (! $this->validatePayment()) {
            return;
        }
        $targeted = $this->isTargeted();

        try {
            $customer = Customer::findOrFail($this->selectedCustomerId);
            $bill = $this->selectedBillId ? Bill::whereHas('connection', fn ($query) => $query->where('customer_id', $customer->id))->findOrFail($this->selectedBillId) : null;
            $request = $this->selectedReconnectionRequestId ? ReconnectionRequest::where('customer_id', $customer->id)->findOrFail($this->selectedReconnectionRequestId) : null;
            $adjustment = $this->selectedAdjustmentId ? AccountAdjustment::where('customer_id', $customer->id)
                ->whereIn('type', ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT'])->findOrFail($this->selectedAdjustmentId) : null;
            $serviceFee = $this->selectedServiceFeeId ? ServiceFee::whereHas('connection', fn ($query) => $query->where('customer_id', $customer->id))->findOrFail($this->selectedServiceFeeId) : null;
            $payment = $paymentService->recordAndAllocate(
                $customer,
                $bill,
                $this->amount,
                $this->method,
                CarbonImmutable::parse($this->paidAt, BusinessDate::timezone()),
                Auth::user(),
                $this->transactionReference ?: null,
                operationKey: $this->operationKey,
                reconnectionRequest: $request,
                allocationReason: $targeted ? $this->allocationReason : null,
                accountAdjustment: $adjustment,
                serviceFee: $serviceFee,
                allowRepeatedReference: $this->differentPayment,
                askIfRepeated: ! $this->confirmRepeat,
            );
            $this->operationKey = (string) Str::uuid();
            $this->differentPayment = false;
            $this->confirmRepeat = false;
            $this->receiptPaymentId = $payment->id;
            $this->successMessage = 'Payment of KES '.Decimal::format((string) $payment->amount).' recorded for '.$customer->name.'.'
                .(str_contains((string) $payment->notes, 'was closed, so it is recorded today') ? ' Its month is closed, so it is dated today; the M-Pesa time is kept in the note.' : '');
            $this->automaticAllocation();
            $this->amount = '';
            $this->transactionReference = '';
            Flux::modal('confirm-payment')->close();
        } catch (ValidationException|AuthorizationException $e) {
            Flux::modal('confirm-payment')->close();
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            Flux::modal('confirm-payment')->close();
            $this->addError('amount', 'Unable to record payment. Please try again.');
        }
    }

    private function isTargeted(): bool
    {
        return (bool) ($this->selectedBillId || $this->selectedReconnectionRequestId || $this->selectedAdjustmentId || $this->selectedServiceFeeId);
    }

    private function validatePayment(): bool
    {
        $targeted = $this->isTargeted();
        // "1,000", " 50 " and "KES 1,000.50" are what people type: store the plain amount.
        $parsed = Decimal::fromMoneyInput($this->amount);
        if ($parsed !== null) {
            $this->amount = $parsed;
        }
        $this->validate([
            'selectedCustomerId' => ['required', 'integer'],
            'selectedBillId' => ['nullable', 'integer'],
            'selectedReconnectionRequestId' => ['nullable', 'integer'],
            'selectedAdjustmentId' => ['nullable', 'integer'],
            'selectedServiceFeeId' => ['nullable', 'integer'],
            'allocationReason' => [$targeted ? 'required' : 'nullable', 'string', 'max:2000'],
            'amount' => ['required', function (string $attribute, mixed $value, \Closure $fail): void {
                $amount = Decimal::fromMoneyInput((string) $value);
                if ($amount === null) {
                    $fail('Enter the amount as a number, e.g. 1500 or 1,500.50 (at most 2 decimal places).');
                } elseif (Decimal::compare($amount, '0.01') < 0) {
                    $fail('The amount must be at least KES 0.01.');
                } elseif (Decimal::compare($amount, PaymentService::MAX_AMOUNT) > 0) {
                    $fail('One payment cannot be more than KES '.Decimal::format(PaymentService::MAX_AMOUNT).'. Check the amount.');
                }
            }],
            'method' => ['required', Rule::in(Payment::METHODS)],
            'transactionReference' => [Rule::requiredIf(in_array($this->method, ['MPESA', 'BANK'], true)), 'nullable', 'string', 'max:100'],
            'paidAt' => ['bail', 'required', 'date', function (string $attribute, mixed $value, \Closure $fail): void {
                if (BusinessDate::isFuture(CarbonImmutable::parse((string) $value, BusinessDate::timezone()))) {
                    $fail('The payment date cannot be in the future.');
                } elseif ($this->method !== 'MPESA' && app(\App\Services\BillingPeriodService::class)->isClosed(CarbonImmutable::parse((string) $value, BusinessDate::timezone()))) {
                    // (Not an M-Pesa receipt typed in for a missed callback: it is recorded today with its time in the note,
                    // as callbacks and statements are; the review says so.)
                    // Not into a month already with the accountant (its cash-up and journal changed afterwards).
                    $fail(CarbonImmutable::parse((string) $value)->format('F Y').' is closed: date the payment in an open month (today, usually), or reopen the month.');
                } elseif (BusinessDate::isLongAgo(CarbonImmutable::parse((string) $value, BusinessDate::timezone()))) {
                    // (M-Pesa too when typed in: 1926 for 2026 put a receipt received today into 1926's journal.)
                    $fail('The payment date '.BusinessDate::LONG_AGO_MESSAGE);
                }
            }],
        ], [
            'allocationReason.required' => 'Say why this charge should be paid first.',
            'transactionReference.required' => $this->method === 'MPESA'
                ? 'Enter the M-Pesa confirmation code from the customer\'s message, e.g. QK12AB34CD.'
                : 'Enter the bank reference or deposit slip number.',
        ]);
        $reference = strtoupper((string) preg_replace('/\s+/', '', $this->transactionReference));
        if ($this->method === 'MPESA' && preg_match(PaymentService::MPESA_REFERENCE, $reference) !== 1) {
            $this->addError('transactionReference', 'An M-Pesa code is 10 letters and digits, e.g. QK12AB34CD.');

            return false;
        }
        $existing = $this->paymentWithReference();
        if ($existing !== null && $this->method === 'MPESA' && $existing['same_customer']) {
            $this->addError('transactionReference', 'This M-Pesa code is already recorded for this customer ('.$existing['label'].'). Record one payment for the full amount instead.');

            return false;
        }
        if ($existing !== null && isset($existing['message']) && ($existing['confirm'] === null || ! $this->differentPayment)) {
            // (The notice under the field already explains it.)
            $this->addError('transactionReference', $existing['confirm'] === null ? 'This receipt cannot be recorded.' : 'Tick the box below to confirm, or change the reference.');

            return false;
        }
        if ($existing !== null && ! $this->differentPayment) {
            $this->addError('transactionReference', $this->method === 'MPESA'
                ? 'This M-Pesa code is already recorded ('.$existing['label'].'). If one payment is being split between customers, tick the box below.'
                : 'This reference is already used ('.$existing['label'].'). If this really is a different payment, tick the box below.');

            return false;
        }
        if ($targeted && trim($this->allocationReason) === '') {
            $this->addError('allocationReason', 'Say why this charge should be paid first.');

            return false;
        }
        if (count(array_filter([$this->selectedBillId, $this->selectedReconnectionRequestId, $this->selectedAdjustmentId, $this->selectedServiceFeeId])) > 1) {
            $this->addError('target', 'Choose one charge, or let the payment settle the oldest charges first.');

            return false;
        }
        return true;
    }

    /**
     * The payment already carrying the typed reference, described for the warning; null when unused.
     *
     * @return array{label: string, same_customer: bool}|null
     */
    private function paymentWithReference(): ?array
    {
        $key = strtoupper(trim((string) preg_replace('/\s+/', $this->method === 'MPESA' ? '' : ' ', $this->transactionReference)));
        if (mb_strlen($key) < 4) {
            return null;
        }
        // A reversed payment no longer uses its code: "reverse, then record correctly" must work.
        $existing = Payment::query()->with('customer:id,customer_number')->whereNull('reversed_at')->where('method', $this->method)
            ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$key])->orderBy('id')->get();
        if ($existing->isEmpty()) {
            // A bank or cash reference that is a known M-Pesa receipt code: confirm it is a different payment
            // (the server asks; the screen offered no way to confirm).
            if ($this->method !== 'MPESA' && (\App\Models\MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [$key])->exists()
                || Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$key])->exists())) {
                return ['label' => 'the M-Pesa receipt '.$key, 'same_customer' => false,
                    'message' => $key.' is an M-Pesa receipt code. If this money came by M-Pesa, choose M-Pesa; if it really is a different payment, tick the box below.',
                    'confirm' => 'This is a different payment with the same reference'];
            }
            // An M-Pesa code already recorded as a bank or cash payment: most likely the same money (the server
            // asks to confirm; the screen offered no box, so a different payment could never be recorded).
            if ($this->method === 'MPESA' && ($other = Payment::query()->with('customer:id,customer_number')->whereNull('reversed_at')->where('method', '!=', 'MPESA')
                ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$key])->first()) !== null) {
                return ['label' => $other->payment_number, 'same_customer' => false,
                    'message' => $key.' is already recorded as a '.strtolower((string) $other->method).' payment ('.$other->payment_number.' for '.$other->customer?->customer_number.'). If that was this M-Pesa money, it is recorded already; if it really is a different payment, tick the box below.',
                    'confirm' => 'This is a different payment with the same reference'];
            }
            // An M-Pesa receipt waiting on the M-Pesa page for another customer: recording it here for this one
            // put the money on the wrong account unseen.
            if ($this->method === 'MPESA' && ($row = \App\Models\MpesaTransaction::query()->with('customer:id,customer_number')->whereRaw('UPPER(TRIM(trans_id)) = ?', [$key])
                ->whereIn('status', [\App\Models\MpesaTransaction::MATCHED])->whereNotNull('customer_id')->where('customer_id', '!=', $this->selectedCustomerId)->first()) !== null) {
                return ['label' => $key, 'same_customer' => false,
                    'message' => 'M-Pesa '.$key.' is waiting on the M-Pesa page, matched to '.$row->customer?->customer_number.' (the account number the payer typed). If it really is this customer\'s, tick the box below.',
                    'confirm' => 'This really is this customer\'s payment'];
            }
            // An M-Pesa receipt set aside on the M-Pesa page as not a customer payment: recorded only once confirmed.
            if ($this->method === 'MPESA' && ($ignored = \App\Models\MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [$key])
                ->where(fn ($q) => $q->where('status', \App\Models\MpesaTransaction::IGNORED)->orWhereNotNull('mpesa_reversed_at'))->orderByRaw('mpesa_reversed_at IS NULL')->orderByDesc('id')->first()) !== null) {
                return $ignored->mpesa_reversed_at !== null
                    ? ['label' => 'M-Pesa reversed '.$key, 'same_customer' => false, 'message' => 'M-Pesa reversed '.$key.': no money was received for it, so it cannot be recorded as a payment.', 'confirm' => null]
                    : ['label' => 'M-Pesa '.$key, 'same_customer' => false, 'message' => 'M-Pesa '.$key.' was marked as not a customer payment ('.trim((string) $ignored->note).'). If it really is this customer\'s payment, tick the box below.',
                        'confirm' => 'This really is this customer\'s payment'];
            }

            return null;
        }
        $first = $existing->first();

        return [
            'label' => $first->payment_number.' for '.($first->customer?->customer_number ?? 'another customer').' on '.$first->paid_at?->timezone(BusinessDate::timezone())->format('j M Y')
                .($existing->count() > 1 ? ' and '.($existing->count() - 1).' more' : ''),
            'same_customer' => $this->selectedCustomerId !== null && $existing->contains('customer_id', $this->selectedCustomerId),
        ];
    }

    public function updatedTransactionReference(): void
    {
        $this->differentPayment = false;
        $this->resetValidation('transactionReference');
    }

    private function outstandingAmount(Bill $bill): string
    {
        $remaining = Decimal::subtract((string) $bill->total_charges, (string) ($bill->payment_allocations_sum_amount ?? '0'), 2);

        return Decimal::compare($remaining, '0', 2) > 0 ? $remaining : '0.00';
    }

    /**
     * Payments recorded since midnight (Nairobi), for the desk to check against the till.
     *
     * @return array{today: \Illuminate\Support\Collection<int, \App\Models\Payment>, todayTotals: object, todayByMethod: \Illuminate\Support\Collection<string, string>}
     */
    private function today(): array
    {
        $start = \App\Support\BusinessDate::today()->startOfDay()->utc();
        $payments = fn () => \App\Models\Payment::query()->where('paid_at', '>=', $start);
        // Live payments only: a moved payment's copy keeps its date (so it counts once), and one moved and then
        // reversed no longer counts at all (it did, through the original).
        $received = fn ($query) => $query->whereNull('reversed_at');

        return [
            'today' => $payments()->with('customer:id,name,customer_number')->latest('paid_at')->latest('id')->limit(15)->get(),
            // The till check, as on Cash-up: money received today and kept. A payment moved to another account
            // still counts once (its original; the copy is the same money), a reversed one does not.
            'todayTotals' => $received($payments())->selectRaw('COUNT(*) AS receipts, COALESCE(SUM(amount), 0) AS total')->toBase()->first(),
            'todayByMethod' => $received($payments())->groupBy('method')->selectRaw('method, SUM(amount) AS total')->toBase()->pluck('total', 'method'),
        ];
    }

    public function with(CustomerDirectory $directory, AccountService $accounts, PaymentService $payments): array
    {

        $customer = $this->selectedCustomerId ? Customer::query()->find($this->selectedCustomerId) : null;
        $bills = collect();
        $otherCharges = collect();
        $summary = null;

        if ($customer) {
            $bills = Bill::query()->with('connection')->withSum('paymentAllocations', 'amount')
                ->whereHas('connection', fn ($query) => $query->where('customer_id', $customer->id))
                ->whereIn('status', ['UNPAID', 'PARTIALLY_PAID'])
                ->orderBy('billing_period')->orderBy('id')
                ->paginate(20, pageName: 'billsPage')
                ->through(function (Bill $bill) {
                    $bill->outstanding_amount = $this->outstandingAmount($bill);

                    return $bill;
                });
            $otherCharges = $payments->eligibleCharges($customer, includeServiceFees: true)
                ->whereIn('target_type', ['reconnection_request_id', 'account_adjustment_id', 'service_fee_id'])
                ->limit(50)->get()
                ->each(fn ($charge) => $charge->outstanding = Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount));
            $summary = $accounts->summary($customer);
        }

        $balance = $summary['account_balance'] ?? '0.00';
        // What was typed, as an amount, or null while it is not one yet (never passed raw to a money display).
        $amountParsed = Decimal::fromMoneyInput($this->amount);

        return [
            'customers' => $customer ? collect() : $directory->quickSearch($this->search),
            'selectedCustomer' => $customer,
            'outstandingBills' => $bills,
            'otherCharges' => $otherCharges,
            'summary' => $summary,
            'otherChargesTotal' => $otherCharges->reduce(fn (string $sum, $charge) => Decimal::add($sum, $charge->outstanding), '0.00'),
            'balanceAfter' => $amountParsed !== null ? Decimal::subtract($balance, $amountParsed) : null,
            'amountParsed' => $amountParsed,
            // Far more than is owed (and over KES 10,000): most likely a typo or the wrong customer. A warning, not a refusal.
            'muchMoreThanOwed' => $amountParsed !== null && Decimal::compare($amountParsed, '10000.00') > 0
                && Decimal::compare($amountParsed, Decimal::multiply(Decimal::compare($balance, '0') > 0 ? $balance : '0.00', '3')) > 0,
            'targetLabel' => $this->targetLabel($bills, $otherCharges),
            'maxPaidAt' => BusinessDate::now()->format('Y-m-d\TH:i'),
            'referenceInUse' => $this->paymentWithReference(),
            'allocationHistory' => $customer && $this->showAllocationHistory
                ? DB::table('payment_allocation_operations as operations')
                    ->join('payment_allocations as allocations', 'allocations.id', '=', 'operations.payment_allocation_id')
                    ->join('payments', 'payments.id', '=', 'allocations.payment_id')
                    ->leftJoin('users', 'users.id', '=', 'operations.allocated_by')
                    ->leftJoin('bills', 'bills.id', '=', 'allocations.bill_id')
                    ->leftJoin('reconnection_requests as requests', 'requests.id', '=', 'allocations.reconnection_request_id')
                    ->leftJoin('account_adjustments as adjustments', 'adjustments.id', '=', 'allocations.account_adjustment_id')
                    ->where('payments.customer_id', $customer->id)->orderByDesc('operations.id')->limit(50)
                    ->get(['operations.amount', 'operations.created_at', 'operations.allocation_mode', 'operations.reason',
                        'users.name as actor', 'bills.bill_number', 'requests.request_number', 'adjustments.reference as adjustment_reference', 'allocations.account_adjustment_id', 'allocations.service_fee_id'])
                : collect(),
        ] + ($customer === null ? $this->today() : ['today' => collect(), 'todayTotals' => null, 'todayByMethod' => collect()]);
    }

    private function targetLabel($bills, $otherCharges): string
    {
        if ($this->selectedBillId) {
            $bill = collect($bills instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator ? $bills->items() : $bills)->firstWhere('id', $this->selectedBillId);

            return 'Water bill '.($bill?->bill_number ?? '#'.$this->selectedBillId).', then oldest charges';
        }
        foreach (['reconnection_request_id' => [$this->selectedReconnectionRequestId, 'Reconnection fee'], 'service_fee_id' => [$this->selectedServiceFeeId, 'New service fee'], 'account_adjustment_id' => [$this->selectedAdjustmentId, 'Opening balance / debit']] as $type => [$id, $label]) {
            if ($id) {
                return $label.' #'.$id.', then oldest charges';
            }
        }

        return 'Oldest charges first';
    }
};
?>

@php
    $chargeLabels = ['reconnection_request_id' => 'Reconnection fee', 'service_fee_id' => 'New service fee', 'account_adjustment_id' => 'Opening balance / debit'];
    $methodLabels = \App\Models\Payment::METHOD_LABELS;
    $targeted = $selectedBillId || $selectedReconnectionRequestId || $selectedAdjustmentId || $selectedServiceFeeId;
@endphp

<div class="space-y-6">
    <x-ui.page-header title="Record payment" description="Find the customer, check what they owe, then record the money received. A receipt is ready as soon as it is saved." />

    @if ($successMessage)
        <x-ui.notice variant="success">
            {{ $successMessage }}
            @if ($receiptPaymentId)
                <x-slot:actions>
                    <flux:button size="sm" :href="route('admin.payments.receipt', $receiptPaymentId)" target="_blank" icon="printer">Print receipt</flux:button>
                </x-slot:actions>
            @endif
        </x-ui.notice>
    @endif

    {{-- 1. Customer --}}
    @if (! $selectedCustomer)
        <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="payment-customer">
            <flux:heading id="payment-customer" size="lg">Customer</flux:heading>
            <flux:input wire:model.live.debounce.300ms="search" label="Search customers" placeholder="Name, customer number, phone or connection" icon="magnifying-glass" />
            <div wire:loading.flex wire:target="search" class="items-center gap-2 text-sm text-zinc-500"><flux:icon.loading class="size-4" /> Searching…</div>
            @if (mb_strlen(trim($search)) >= 2)
                <ul class="divide-y divide-zinc-100 overflow-hidden rounded-lg border border-zinc-200" wire:loading.class="opacity-60" wire:target="search">
                    @forelse ($customers as $result)
                        <li wire:key="customer-{{ $result->id }}">
                            <button type="button" wire:click="selectCustomer({{ $result->id }})" class="flex w-full items-center justify-between gap-4 px-4 py-3 text-left hover:bg-teal-50 focus-visible:bg-teal-50">
                                <span class="min-w-0">
                                    <span class="block font-medium text-zinc-900">{{ $result->name }}</span>
                                    <span class="block text-sm text-zinc-500">{{ $result->customer_number }}@if ($result->phone) · {{ $result->phone }}@endif</span>
                                </span>
                                <x-ui.money :amount="$result->account_balance" balance class="text-sm" />
                            </button>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-center text-sm text-zinc-500">No customer matches "{{ $search }}". Try a phone number or customer number.</li>
                    @endforelse
                </ul>
            @else
                <flux:text>Type at least two characters.</flux:text>
            @endif
        </section>

        {{-- The day so far, so the desk can check the till against what was recorded. --}}
        <section class="rounded-xl border border-zinc-200 bg-white" aria-labelledby="payments-today">
            <div class="flex flex-wrap items-baseline justify-between gap-3 border-b border-zinc-100 px-5 py-4">
                <div>
                    <flux:heading id="payments-today" size="lg">Recorded today</flux:heading>
                    <flux:text class="mt-1">
                        {{ number_format((int) $todayTotals->receipts) }} {{ Str::plural('payment', (int) $todayTotals->receipts) }} · <x-ui.money :amount="(string) $todayTotals->total" class="font-semibold text-zinc-900" />
                        @foreach ($todayByMethod as $todayMethod => $todayAmount) · {{ \App\Models\Payment::methodLabel($todayMethod) }} <x-ui.money :amount="(string) $todayAmount" />@endforeach
                    </flux:text>
                </div>
            </div>
            @if ($today->isEmpty())
                <p class="px-5 py-6 text-center text-sm text-zinc-500">No payments recorded yet today.</p>
            @else
                <ul class="divide-y divide-zinc-100">
                    @foreach ($today as $todayPayment)
                        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm" wire:key="today-{{ $todayPayment->id }}">
                            <span class="min-w-0">
                                <a class="font-medium text-zinc-900 hover:underline" href="{{ route('admin.billing.accounts.show', $todayPayment->customer_id) }}" wire:navigate>{{ $todayPayment->customer?->name }}</a>
                                <span class="block text-xs text-zinc-500">{{ $todayPayment->paid_at->setTimezone(\App\Support\BusinessDate::timezone())->format('H:i') }} · {{ \App\Models\Payment::methodLabel($todayPayment->method) }}@if ($todayPayment->transaction_reference) · {{ $todayPayment->transaction_reference }}@endif</span>
                            </span>
                            <span class="flex items-center gap-3">
                                <x-ui.money :amount="(string) $todayPayment->amount" class="font-semibold" />
                                <flux:button size="xs" variant="ghost" icon="printer" :href="route('admin.payments.receipt', $todayPayment)" target="_blank">Receipt</flux:button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @else
        {{-- Account context --}}
        <section class="rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="payment-customer">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading id="payment-customer" size="lg">{{ $selectedCustomer->name }}</flux:heading>
                    <flux:text>{{ $selectedCustomer->customer_number }}@if ($selectedCustomer->phone) · {{ $selectedCustomer->phone }}@endif</flux:text>
                </div>
                <div class="flex gap-2">
                    <flux:button size="sm" variant="ghost" :href="route('admin.billing.accounts.show', $selectedCustomer)" wire:navigate>Open account</flux:button>
                    <flux:button size="sm" wire:click="clearSelection">Change customer</flux:button>
                </div>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-lg bg-zinc-50 p-3">
                    <dt class="text-xs font-medium text-zinc-500">Account balance</dt>
                    <dd class="mt-1 text-lg"><x-ui.money :amount="$summary['account_balance']" balance /></dd>
                </div>
                <div class="rounded-lg bg-zinc-50 p-3">
                    <dt class="text-xs font-medium text-zinc-500">Water bills due</dt>
                    <dd class="mt-1 text-lg font-semibold text-zinc-900"><x-ui.money :amount="$summary['total_outstanding']" /></dd>
                </div>
                <div class="rounded-lg bg-zinc-50 p-3">
                    <dt class="text-xs font-medium text-zinc-500">Fees and other charges due</dt>
                    <dd class="mt-1 text-lg font-semibold text-zinc-900"><x-ui.money :amount="$otherChargesTotal" /></dd>
                </div>
                <div class="rounded-lg bg-zinc-50 p-3">
                    <dt class="text-xs font-medium text-zinc-500">Credit available</dt>
                    <dd class="mt-1 text-lg font-semibold text-zinc-900"><x-ui.money :amount="$summary['unallocated_credit']" /></dd>
                </div>
            </dl>
        </section>

        <div class="grid gap-6 lg:grid-cols-5">
            {{-- 2. What the payment settles --}}
            <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5 lg:col-span-3" aria-labelledby="payment-target">
                <div>
                    <flux:heading id="payment-target" size="lg">What this payment pays</flux:heading>
                    <flux:text class="mt-1">By default it pays the oldest unpaid charges first. Anything left over is kept as credit and used on the next bill.</flux:text>
                </div>

                <button type="button" wire:click="automaticAllocation" aria-pressed="{{ $targeted ? 'false' : 'true' }}"
                    @class(['flex w-full items-center justify-between gap-3 rounded-lg border px-4 py-3 text-left', 'border-teal-600 bg-teal-50 ring-1 ring-teal-600' => ! $targeted, 'border-zinc-200 hover:bg-zinc-50' => $targeted])>
                    <span>
                        <span class="block font-medium text-zinc-900">Oldest charges first</span>
                        <span class="block text-sm text-zinc-500">Recommended for ordinary payments. A new-service fee is paid only when chosen below.</span>
                    </span>
                    @unless ($targeted)<flux:icon.check-circle class="size-5 text-teal-600" />@endunless
                </button>

                @if (count($outstandingBills) || $otherCharges->isNotEmpty())
                    <p class="pt-2 text-xs font-semibold uppercase tracking-wide text-zinc-500">Or pay one charge first</p>
                    <ul class="space-y-2">
                        @foreach ($outstandingBills as $bill)
                            <li wire:key="bill-{{ $bill->id }}">
                                <button type="button" wire:click="selectBill({{ $bill->id }})" aria-pressed="{{ $selectedBillId === $bill->id ? 'true' : 'false' }}"
                                    @class(['flex w-full items-center justify-between gap-3 rounded-lg border px-4 py-3 text-left', 'border-teal-600 bg-teal-50 ring-1 ring-teal-600' => $selectedBillId === $bill->id, 'border-zinc-200 hover:bg-zinc-50' => $selectedBillId !== $bill->id])>
                                    <span class="min-w-0">
                                        <span class="block font-medium text-zinc-900">Water bill · {{ $bill->billing_period->format('F Y') }}</span>
                                        <span class="block text-sm text-zinc-500">{{ $bill->bill_number }} · {{ $bill->connection->connection_number }}</span>
                                    </span>
                                    <span class="text-right">
                                        <x-ui.money :amount="$bill->outstanding_amount" class="block font-semibold text-zinc-900" />
                                        <x-ui.status-badge :status="$bill->status" />
                                    </span>
                                </button>
                            </li>
                        @endforeach
                        @foreach ($otherCharges as $charge)
                            @php($chargeSelected = ['reconnection_request_id' => $selectedReconnectionRequestId, 'service_fee_id' => $selectedServiceFeeId, 'account_adjustment_id' => $selectedAdjustmentId][$charge->target_type] === $charge->id)
                            <li wire:key="charge-{{ $charge->target_type }}-{{ $charge->id }}">
                                <button type="button" wire:click="selectCharge('{{ $charge->target_type }}', {{ $charge->id }})" aria-pressed="{{ $chargeSelected ? 'true' : 'false' }}"
                                    @class(['flex w-full items-center justify-between gap-3 rounded-lg border px-4 py-3 text-left', 'border-teal-600 bg-teal-50 ring-1 ring-teal-600' => $chargeSelected, 'border-zinc-200 hover:bg-zinc-50' => ! $chargeSelected])>
                                    <span>
                                        <span class="block font-medium text-zinc-900">{{ $chargeLabels[$charge->target_type] }}</span>
                                        <span class="block text-sm text-zinc-500">#{{ $charge->id }} · {{ \Illuminate\Support\Carbon::parse($charge->charge_date)->format('j M Y') }}</span>
                                    </span>
                                    <x-ui.money :amount="$charge->outstanding" class="font-semibold text-zinc-900" />
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    @if ($outstandingBills instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $outstandingBills->hasPages())
                        {{ $outstandingBills->links() }}
                    @endif
                @else
                    <flux:text>Nothing is owed right now. The payment will be kept as credit for the next bill.</flux:text>
                @endif

                @if ($targeted)
                    <flux:textarea wire:model="allocationReason" label="Why pay this charge first?" rows="2" description="Saved with the payment so other staff can see why it was applied this way." />
                @endif
                @error('target')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
                @error('selectedBillId')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror

                <div class="border-t border-zinc-100 pt-3">
                    <flux:button size="sm" variant="ghost" wire:click="viewAllocationHistory" icon="clock">{{ $showAllocationHistory ? 'Hide' : 'Show' }} how past payments were applied</flux:button>
                    @if ($showAllocationHistory)
                        <ul class="mt-3 divide-y divide-zinc-100 text-sm">
                            @forelse ($allocationHistory as $operation)
                                <li class="flex flex-wrap justify-between gap-2 py-2">
                                    <span>
                                        <span class="font-medium">{{ $operation->bill_number ?? $operation->request_number ?? $operation->adjustment_reference ?? ($operation->service_fee_id ? 'New service fee SF-'.$operation->service_fee_id : 'Adjustment #'.$operation->account_adjustment_id) }}</span>
                                        <span class="text-zinc-500">· {{ $operation->allocation_mode === 'ADMIN_TARGET' ? 'Chosen by '.($operation->actor ?? 'admin') : 'Automatic' }} · {{ \Illuminate\Support\Carbon::parse($operation->created_at)->format('j M Y') }}</span>
                                        @if ($operation->reason)<span class="block text-zinc-500">{{ $operation->reason }}</span>@endif
                                    </span>
                                    <x-ui.money :amount="$operation->amount" />
                                </li>
                            @empty
                                <li class="py-2 text-zinc-500">No payments have been applied yet.</li>
                            @endforelse
                        </ul>
                    @endif
                </div>
            </section>

            {{-- 3. Payment details --}}
            <form wire:submit="review" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 lg:col-span-2" aria-labelledby="payment-details">
                <flux:heading id="payment-details" size="lg">Payment details</flux:heading>
                <flux:input wire:model.live.debounce.400ms="amount" label="Amount received (KES)" inputmode="decimal" placeholder="0.00" />
                @error('confirmRepeat')<div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert"><flux:checkbox wire:model="confirmRepeat" label="This is another payment" /></div>@enderror
                <flux:select wire:model="method" label="Method">
                    @foreach ($methodLabels as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model.blur="transactionReference" :label="in_array($method, ['MPESA', 'BANK'], true) ? 'Reference (required)' : 'Reference'" :placeholder="$method === 'MPESA' ? 'M-Pesa code, e.g. QK12AB34CD' : ($method === 'BANK' ? 'Bank reference or slip number' : 'Receipt number (optional)')" />
                @if ($referenceInUse)
                    <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                        @if (isset($referenceInUse['message']))
                            {{ $referenceInUse['message'] }}
                            @if ($referenceInUse['confirm'])<flux:checkbox wire:model="differentPayment" :label="$referenceInUse['confirm']" class="mt-2" />@endif
                        @else
                        This reference is already recorded: {{ $referenceInUse['label'] }}.
                        @endif
                        @if (isset($referenceInUse['message']))
                        @elseif ($method === 'MPESA' && $referenceInUse['same_customer'])
                            It is already on this customer's account: record one payment for the full amount instead.
                        @elseif ($method === 'MPESA')
                            <flux:checkbox wire:model="differentPayment" label="This M-Pesa payment is being split between customers (e.g. one payment for several meters)" class="mt-2" />
                        @else
                            <flux:checkbox wire:model="differentPayment" label="This is a different payment with the same reference" class="mt-2" />
                        @endif
                    </div>
                @endif
                <flux:input wire:model="paidAt" type="datetime-local" label="Date and time received" :max="$maxPaidAt" description:trailing="Nairobi time." />

                @if ($balanceAfter !== null)
                    <div class="flex items-center justify-between rounded-lg bg-zinc-50 px-3 py-2 text-sm">
                        <span class="text-zinc-600">Balance after this payment</span>
                        <x-ui.money :amount="$balanceAfter" balance />
                    </div>
                @endif

                <flux:button type="submit" variant="primary" class="w-full" wire:loading.attr="disabled" wire:target="review">Review payment</flux:button>
            </form>
        </div>

        <x-ui.confirm name="confirm-payment" title="Record this payment?" action="recordPayment" confirmLabel="Record payment">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $selectedCustomer->name }} · {{ $selectedCustomer->customer_number }}</dd>
                <dt class="text-zinc-500">Amount</dt><dd class="font-semibold text-zinc-900">@if ($amountParsed !== null)<x-ui.money :amount="$amountParsed" />@else — @endif</dd>
                <dt class="text-zinc-500">Method</dt><dd>{{ $methodLabels[$method] ?? $method }}@if ($transactionReference) · {{ $transactionReference }}@endif</dd>
                <dt class="text-zinc-500">Received</dt><dd>{{ $paidAt ? rescue(fn () => \Carbon\CarbonImmutable::parse($paidAt)->format('j M Y, H:i'), $paidAt, false) : '—' }}
                    {{-- (Said here: the review showed the receipt's date and a different one was saved.) --}}
                    @if ($method === 'MPESA' && $paidAt && rescue(fn () => app(\App\Services\BillingPeriodService::class)->isClosed(\Carbon\CarbonImmutable::parse($paidAt)), false, false))
                        <span class="block text-xs text-amber-800">{{ \Carbon\CarbonImmutable::parse($paidAt)->format('F Y') }} is closed: it is recorded today, with this M-Pesa time in the note.</span>
                    @endif</dd>
                <dt class="text-zinc-500">Pays</dt><dd>{{ $targetLabel }}</dd>
                @if ($balanceAfter !== null)
                    <dt class="text-zinc-500">Balance after</dt><dd><x-ui.money :amount="$balanceAfter" balance /></dd>
                @endif
            </dl>
            @if ($muchMoreThanOwed)
                <x-ui.notice variant="warning">This is much more than {{ $selectedCustomer->name }} owes (<x-ui.money :amount="$summary['account_balance'] ?? '0.00'" balance />). Check the amount and the customer before recording it.</x-ui.notice>
            @endif
        </x-ui.confirm>
    @endif
</div>
