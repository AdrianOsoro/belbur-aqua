<?php

use App\Models\Customer;
use App\Models\Payment;
use App\Queries\CustomerDirectory;
use App\Services\AccountService;
use App\Services\PaymentReversalService;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    use WithPagination;

    #[Locked]
    public int $customerId;

    /** The payment being reversed or moved, and how. */
    public ?int $paymentId = null;

    public string $mode = 'reverse';

    public string $reason = '';

    public string $customerSearch = '';

    public ?int $transferToId = null;

    #[On('account-adjustment-recorded')]
    public function refresh(): void {}

    public function start(int $paymentId, string $mode): void
    {
        $payment = Payment::query()->where('customer_id', $this->customerId)->whereNull('reversed_at')->findOrFail($paymentId);
        $this->paymentId = $payment->id;
        $this->mode = $mode === 'move' ? 'move' : 'reverse';
        $this->reset('reason', 'customerSearch', 'transferToId');
        $this->resetErrorBag();
        Flux::modal('payment-correction')->show();
    }

    public function chooseCustomer(int $customerId): void
    {
        $this->transferToId = $customerId;
    }

    public function save(PaymentReversalService $service): void
    {
        abort_unless(Staff::permits(Auth::user(), 'manage'), 403);
        $this->validate([
            'reason' => ['required', 'string', 'min:'.PaymentReversalService::MIN_REASON, 'max:500'],
            'transferToId' => $this->mode === 'move' ? ['required', 'integer', 'exists:customers,id'] : ['nullable'],
        ], ['transferToId.required' => 'Choose the customer the payment belongs to.']);

        $payment = Payment::query()->where('customer_id', $this->customerId)->findOrFail($this->paymentId);
        // A large one waits for the other administrator, who carries it out by approving it.
        $approvals = app(\App\Services\ApprovalService::class);
        if ($approvals->needed((string) $payment->amount, Auth::user())) {
            $approvals->request($this->mode === 'move' ? 'TRANSFER' : 'REVERSAL', Customer::query()->findOrFail($this->customerId), (string) $payment->amount, $this->reason, Auth::user(),
                $this->mode === 'move' ? ['to_customer_id' => $this->transferToId] : [], $payment);
            session()->flash('payment-status', 'Payment '.$payment->payment_number.' sent to the other administrator to approve (see Approvals).');
            Flux::modal('payment-correction')->close();
            $this->reset('paymentId', 'reason', 'customerSearch', 'transferToId');

            return;
        }
        if ($this->mode === 'move') {
            $moved = $service->transfer($payment, Customer::query()->findOrFail($this->transferToId), Auth::user(), $this->reason);
            session()->flash('payment-status', 'Payment moved to '.$moved->customer->customer_number.' as '.$moved->payment_number.'.');
        } else {
            $service->reverse($payment, Auth::user(), $this->reason);
            session()->flash('payment-status', 'Payment '.$payment->payment_number.' reversed. The charges it paid are open again.');
        }

        Flux::modal('payment-correction')->close();
        $this->reset('paymentId', 'reason', 'customerSearch', 'transferToId');
        $this->dispatch('account-adjustment-recorded');
    }

    /** @return array<string, mixed> */
    public function with(AccountService $accountService, CustomerDirectory $directory): array
    {
        $customer = Customer::findOrFail($this->customerId);
        $selected = $this->paymentId ? Payment::query()->find($this->paymentId) : null;

        return [
            'payments' => $accountService->paginatedPayments($customer),
            'selected' => $selected,
            'earlier' => \App\Queries\SheetHistory::paymentsOf($this->customerId),
            'connectionFees' => \App\Queries\SheetHistory::connectionFees($this->customerId),
            'matches' => $this->mode === 'move' && $this->transferToId === null
                ? $directory->quickSearch($this->customerSearch, 6)->reject(fn ($row) => (int) $row->id === $this->customerId)
                : collect(),
            'transferTo' => $this->transferToId ? Customer::query()->find($this->transferToId) : null,
            // Reversing one share of a split M-Pesa receipt reverses the whole split: list it first.
            'splitShares' => $selected !== null && $selected->reversed_at === null && $this->mode === 'reverse'
                ? ($shares = app(PaymentReversalService::class)->splitShares($selected))->count() > 1 ? $shares->load('customer:id,name,customer_number') : collect()
                : collect(),
        ];
    }
};

?>

@php($methodLabels = \App\Models\Payment::METHOD_LABELS)
@php($tz = \App\Support\BusinessDate::timezone())
<div>
    <flux:heading level="2" size="lg">Payments</flux:heading>

    @if (session('payment-status'))
        <x-ui.notice variant="success" class="mt-3">{{ session('payment-status') }}</x-ui.notice>
    @endif

    <div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Payments received from this customer, newest first</caption>
            <thead>
                <tr>
                    <th scope="col">Received</th>
                    <th scope="col">Receipt</th>
                    <th scope="col">Method</th>
                    <th scope="col">Reference</th>
                    <th scope="col">Connection</th>
                    <th scope="col" class="text-right">Amount</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payments as $payment)
                    <tr @class(['text-zinc-500' => $payment->reversed_at])>
                        <td data-label="Received">
                            {{ $payment->paid_at->timezone($tz)->format('j M Y H:i') }}
                            @if ($payment->transferredFrom)
                                <span class="block text-xs text-zinc-500">Moved from {{ $payment->transferredFrom->customer->customer_number }}</span>
                            @endif
                        </td>
                        <td data-label="Receipt" class="tabular-nums">{{ $payment->payment_number }}</td>
                        <td data-label="Method">{{ $methodLabels[$payment->method] ?? $payment->method }}</td>
                        <td data-label="Reference">{{ $payment->transaction_reference ?? '—' }}
                            {{-- (Recorded today out of a closed month: the customer paid then.) --}}
                            @if (preg_match('/M-Pesa time ([^:]+:\d{2}): .+ was closed/', (string) $payment->notes, $mpesaTime) === 1)<span class="block text-xs text-zinc-500">M-Pesa time {{ $mpesaTime[1] }}</span>@endif
                        </td>
                        <td data-label="Connection">{{ $payment->connection?->connection_number ?? '—' }}</td>
                        <td data-label="Amount" class="ba-stack-key text-right font-medium">
                            <span @class(['line-through' => $payment->reversed_at])><x-ui.money :amount="(string) $payment->amount" /></span>
                            @if ($payment->reversed_at)
                                {{-- (Wraps, and without "Moved to …" twice: a long reason pushed every row's amount and actions off-screen.) --}}
                                <span class="block max-w-xs whitespace-normal text-xs font-normal text-red-700">
                                    {{ $payment->transferredTo ? 'Moved to '.$payment->transferredTo->customer->customer_number : 'Reversed' }}
                                    {{ $payment->reversed_at->timezone($tz)->format('j M Y') }} · {{ \Illuminate\Support\Str::after((string) $payment->reversal_reason, ': ') !== '' && str_starts_with((string) $payment->reversal_reason, 'Moved to ') ? \Illuminate\Support\Str::after((string) $payment->reversal_reason, ': ') : $payment->reversal_reason }}
                                </span>
                            @endif
                        </td>
                        <td class="ba-table-actions text-right whitespace-nowrap">
                            <a href="{{ route('admin.payments.receipt', $payment) }}" target="_blank" rel="noopener" class="text-sm font-medium text-accent underline-offset-2 hover:underline ba-touch-link">Receipt</a>
                            @if (! $payment->reversed_at)
                                <flux:dropdown align="end">
                                    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="Correct payment {{ $payment->payment_number }}" />
                                    <flux:menu>
                                        <flux:menu.item icon="arrows-right-left" wire:click="start({{ $payment->id }}, 'move')">Move to another customer</flux:menu.item>
                                        <flux:menu.item icon="arrow-uturn-left" variant="danger" wire:click="start({{ $payment->id }}, 'reverse')">Reverse payment</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="whitespace-normal p-4 max-sm:!block"><x-ui.empty title="No payments yet">Payments recorded for this customer, by hand or from M-Pesa, are listed here.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($payments->hasPages())
        <div class="mt-4">{{ $payments->links() }}</div>
    @endif

    @if ($earlier->isNotEmpty())
        <section class="mt-8" aria-labelledby="earlier-payments-heading">
            <flux:heading level="3" id="earlier-payments-heading">Before the app</flux:heading>
            <flux:text class="mt-1">From the Google Sheet, to look back on. These are already counted in the opening balance.</flux:text>
            <div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="sr-only">Payments from before the app, newest first</caption>
                    <thead><tr><th scope="col">Received</th><th scope="col">Reference</th><th scope="col">For</th><th scope="col" class="text-right">Amount</th></tr></thead>
                    <tbody>
                        @foreach ($earlier as $payment)
                            <tr wire:key="earlier-payment-{{ $payment->id }}">
                                <td data-label="Received">{{ \Carbon\CarbonImmutable::parse($payment->paid_on)->format('j M Y') }}</td>
                                <td data-label="Reference">{{ $payment->reference ?? '—' }}</td>
                                <td data-label="For">{{ $payment->for_month !== null ? \Carbon\CarbonImmutable::parse($payment->for_month)->format('M Y') : '—' }}</td>
                                <td data-label="Amount" class="ba-stack-key text-right font-medium"><x-ui.money :amount="(string) $payment->amount" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($connectionFees->isNotEmpty())
        <section class="mt-8" aria-labelledby="earlier-fee-heading">
            <flux:heading level="3" id="earlier-fee-heading">Connection fee before the app</flux:heading>
            <flux:text class="mt-1">From the Google Sheet, to look back on. It is not part of the balance.</flux:text>
            @include('admin.sheet-connection-fees', ['fees' => $connectionFees])
        </section>
    @endif

    <flux:modal name="payment-correction" class="w-full max-w-lg">
        @if ($selected)
            <form wire:submit="save" class="space-y-5">
                <div>
                    <flux:heading level="2" size="lg">{{ $mode === 'move' ? 'Move payment to another customer' : 'Reverse payment' }}</flux:heading>
                    <flux:text class="mt-1">
                        <x-ui.money :amount="(string) $selected->amount" /> · {{ $methodLabels[$selected->method] ?? $selected->method }}
                        @if ($selected->transaction_reference) · {{ $selected->transaction_reference }} @endif
                        · {{ $selected->paid_at->timezone($tz)->format('j M Y') }}
                    </flux:text>
                </div>

                <div class="space-y-2 text-sm text-zinc-700">
                    @if ($mode === 'move')
                        <p>Use this when the money was recorded on the wrong account. This account's bills that the payment paid open again; the same amount, reference and date are recorded on the customer you choose and applied to their oldest charges.</p>
                    @else
                        <p>Use this for a duplicate entry, a bounced cheque or money that never arrived. The payment stays on the statement, marked reversed; the bills it paid open again and the customer owes that amount once more.</p>
                        @if ($splitShares->isNotEmpty())
                            <x-ui.notice variant="warning"><div class="space-y-1">
                                <p><strong>This M-Pesa receipt was recorded in {{ $splitShares->count() }} parts{{ $splitShares->pluck('customer_id')->unique()->count() > 1 ? ' for '.$splitShares->pluck('customer_id')->unique()->count().' customers' : '' }}.</strong> Reversing it reverses every share and sends the receipt back to M-Pesa payments to split again:</p>
                                <ul class="list-disc pl-5">
                                    @foreach ($splitShares as $share)
                                        <li>{{ $share->customer?->name }} · {{ $share->customer?->customer_number }} · <x-ui.money :amount="(string) $share->amount" /></li>
                                    @endforeach
                                </ul>
                                <p>If only this share is on the wrong account, use <strong>Move</strong> instead.</p>
                            </div></x-ui.notice>
                        @elseif ($selected->method === 'MPESA')
                            <p class="text-amber-800">If this M-Pesa money really arrived, use <strong>Move</strong> instead. A reversed M-Pesa receipt goes back to M-Pesa payments for review.</p>
                        @endif
                    @endif
                </div>

                @if ($mode === 'move')
                    @if ($transferTo)
                        <div class="flex items-center justify-between rounded-lg border border-accent-line bg-accent-soft px-3 py-2 text-sm">
                            <span><strong>{{ $transferTo->name }}</strong> · {{ $transferTo->customer_number }}</span>
                            <flux:button size="sm" variant="ghost" wire:click="$set('transferToId', null)">Change</flux:button>
                        </div>
                    @else
                        <flux:input wire:model.live.debounce.300ms="customerSearch" label="Customer the payment belongs to" icon="magnifying-glass" placeholder="Name, number, phone or meter" />
                        @if ($matches->isNotEmpty())
                            <ul class="divide-y divide-zinc-100 overflow-hidden rounded-lg border border-zinc-200">
                                @foreach ($matches as $match)
                                    <li><button type="button" wire:click="chooseCustomer({{ $match->id }})" class="w-full px-3 py-3 text-left text-sm hover:bg-accent-soft focus-visible:bg-accent-soft">
                                        <strong>{{ $match->name }}</strong> · {{ $match->customer_number }}@if ($match->phone) · {{ $match->phone }}@endif
                                    </button></li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                    <flux:error name="transferTo" />
                    <flux:error name="transferToId" />
                @endif

                <flux:textarea wire:model="reason" label="Reason" rows="2" placeholder="{{ $mode === 'move' ? 'e.g. Customer typed a neighbour\'s account number' : 'e.g. Entered twice; cheque returned unpaid' }}" />
                {{-- Any refusal the service gives (a reference rule, a closed month): it used to be hidden, so nothing seemed to happen. --}}
                @foreach (['transactionReference', 'paidAt', 'amount', 'billingPeriod', 'customer'] as $field)
                    <flux:error :name="$field" />
                @endforeach
                <flux:error name="payment" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Go back</flux:button></flux:modal.close>
                    <flux:button type="submit" :variant="$mode === 'move' ? 'primary' : 'danger'">{{ $mode === 'move' ? 'Move payment' : 'Reverse payment' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
