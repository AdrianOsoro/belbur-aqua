<?php

use App\Models\Customer;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Support\Decimal;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** Refund a customer's credit, or write off debt that will not be collected. */
new class extends Component
{
    #[Locked]
    public int $customerId;

    #[Locked]
    public string $operationKey = '';

    public string $mode = '';

    public string $amount = '';

    public string $method = 'M-Pesa';

    public string $reference = '';

    public string $reason = '';

    public bool $confirmed = false;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /** The balance when the form opened: a refusal after another admin's refund or write-off says so. */
    #[\Livewire\Attributes\Locked]
    public string $openedBalance = '';

    #[On('open-settlement')]
    public function open(string $mode): void
    {
        $this->resetValidation();
        $this->reset('reference', 'reason', 'confirmed');
        $this->mode = $mode === 'writeoff' ? 'writeoff' : 'refund';
        $this->operationKey = (string) Str::uuid();
        $balance = app(AccountService::class)->accountBalance(Customer::query()->findOrFail($this->customerId));
        $this->openedBalance = $balance;
        $this->amount = $this->mode === 'refund'
            ? (Decimal::compare($balance, '0') < 0 ? Decimal::multiply($balance, '-1', 2) : '')
            : (Decimal::compare($balance, '0') > 0 ? $balance : '');
        Flux::modal('account-settlement')->show();
    }

    public function save(AccountSettlementService $service): void
    {
        $this->resetValidation();
        $customer = Customer::query()->findOrFail($this->customerId);
        if ($this->mode === 'writeoff' && ! $this->confirmed) {
            $this->addError('confirmed', 'Tick the box to confirm the write-off.');

            return;
        }
        // Accept "1,500" or "KES 1,500.00" as typed; anything unreadable goes to the service unchanged and is refused there.
        $this->amount = Decimal::fromMoneyInput($this->amount) ?? $this->amount;
        // A large one waits for the other administrator, who carries it out by approving it.
        $approvals = app(\App\Services\ApprovalService::class);
        if (Decimal::fromMoneyInput($this->amount) !== null && $approvals->needed($this->amount, Auth::user())) {
            $approvals->request($this->mode === 'writeoff' ? 'WRITE_OFF' : 'REFUND', $customer, $this->amount, $this->reason, Auth::user(),
                $this->mode === 'refund' ? ['method' => $this->method, 'reference' => trim($this->reference)] : []);
            Flux::modal('account-settlement')->close();
            $this->dispatch('toast', message: ($this->mode === 'writeoff' ? 'Write-off' : 'Refund').' of KES '.Decimal::format($this->amount).' sent to the other administrator to approve (see Approvals).', type: 'success');

            return;
        }
        try {
            if ($this->mode === 'writeoff') {
                $service->writeOff($customer, $this->amount, $this->reason, Auth::user(), $this->operationKey);
                $message = 'KES '.Decimal::format($this->amount).' written off.';
            } else {
                $service->refundCredit($customer, $this->amount, $this->method, $this->reference, $this->reason, Auth::user(), $this->operationKey);
                $message = 'Refund of KES '.Decimal::format($this->amount).' recorded.';
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Changed by another administrator meanwhile (a refund or write-off at the same moment): say so, and
            // refresh the figures behind the dialog, which still showed the old credit.
            // (Only for a refusal about the amount; one about the reference or reason stays as it is, on its field.)
            $now = app(AccountService::class)->accountBalance($customer);
            if (isset($e->errors()['amount']) && $this->openedBalance !== '' && Decimal::compare($now, $this->openedBalance) !== 0) {
                $this->dispatch('account-adjustment-recorded');
                throw \Illuminate\Validation\ValidationException::withMessages(['amount' => ($e->errors()['amount'][0] ?? '')
                    .' The account changed since you opened this (perhaps another administrator recorded a refund, write-off or payment): check the figures again.']);
            }
            throw $e;
        }
        Flux::modal('account-settlement')->close();
        $this->dispatch('toast', message: $message, type: 'success');
        $this->dispatch('account-adjustment-recorded');
    }
};
?>

<div>
    <flux:modal name="account-settlement" class="w-full max-w-md">
        @if ($mode !== '')
            <form wire:submit="save" class="space-y-4">
                <flux:heading level="2" size="lg">{{ $mode === 'writeoff' ? 'Write off debt' : 'Refund credit' }}</flux:heading>
                @if ($mode === 'writeoff')
                    <flux:text>For debt you have decided not to collect: the customer has left, died, or cannot be traced. It reduces the balance and shows as a write-off on the statement and in the financial report. It cannot be undone except with a new debit adjustment.</flux:text>
                @else
                    <flux:text>Record money paid back to the customer from their credit (for example when they move out).</flux:text>
                @endif
                {{-- Whose account and what it does to the balance, before saving (the amount came pre-filled with the
                     whole balance and one click recorded it, with no name on the dialog). --}}
                @php($settlementCustomer = \App\Models\Customer::query()->find($customerId, ['id', 'name', 'customer_number']))
                @php($typedAmount = \App\Support\Decimal::fromMoneyInput($amount) ?? '0.00')
                @php($balanceAfter = $mode === 'writeoff' ? \App\Support\Decimal::subtract($openedBalance ?: '0', $typedAmount) : \App\Support\Decimal::add($openedBalance ?: '0', $typedAmount))
                @php($describe = fn (string $b) => \App\Support\Decimal::compare($b, '0') < 0 ? 'KES '.\App\Support\Decimal::format(ltrim($b, '-')).' credit' : 'KES '.\App\Support\Decimal::format($b).' owed')
                <div class="rounded-lg bg-surface-subtle px-3 py-2 text-sm" aria-live="polite">
                    <div class="font-medium text-zinc-900">{{ $settlementCustomer?->name }} · {{ $settlementCustomer?->customer_number }}</div>
                    <div class="text-zinc-600">Now: {{ $describe($openedBalance ?: '0') }} → after: {{ $describe($balanceAfter) }}</div>
                </div>
                <flux:input wire:model.live.debounce.300ms="amount" inputmode="decimal" label="Amount (KES)" placeholder="e.g. 1,500" />
                @if ($mode === 'refund')
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:select wire:model="method" label="Paid by">
                            <flux:select.option value="M-Pesa">M-Pesa</flux:select.option>
                            <flux:select.option value="bank transfer">Bank transfer</flux:select.option>
                            <flux:select.option value="cash">Cash</flux:select.option>
                        </flux:select>
                        <flux:input wire:model="reference" label="Reference" />
                    </div>
                @endif
                <flux:input wire:model="reason" label="Reason" />
                @if ($mode === 'writeoff')
                    <flux:checkbox wire:model="confirmed" label="I confirm this debt will not be collected" />
                    <flux:error name="confirmed" />
                @endif
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button type="submit" :variant="$mode === 'writeoff' ? 'danger' : 'primary'">{{ $mode === 'writeoff' ? 'Write off' : 'Record refund' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
