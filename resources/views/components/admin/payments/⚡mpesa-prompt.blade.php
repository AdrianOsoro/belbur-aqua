<?php

use App\Models\Customer;
use App\Models\MpesaPrompt;
use App\Mpesa\PayPrompts;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Send M-Pesa prompt" on a customer's page: an "enter your M-Pesa PIN" prompt to the customer's phone on file
 * for the balance or a smaller amount (App\Mpesa\PayPrompts). Shown only while prompts are switched on.
 */
new class extends Component
{
    #[Locked]
    public int $customerId;

    /** 'balance' or 'other'. */
    public string $choice = 'balance';

    public string $amount = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function open(): void
    {
        $this->resetValidation();
        $this->reset('choice', 'amount');
        Flux::modal('mpesa-prompt')->show();
    }

    public function send(PayPrompts $prompts): void
    {
        $this->resetValidation();
        $customer = Customer::query()->findOrFail($this->customerId);
        $amount = $this->choice === 'balance' ? (string) $prompts->balanceAmount($customer) : $this->amount;
        $prompt = $prompts->send($customer, $amount, Auth::user());
        if ($prompt->status === MpesaPrompt::FAILED) {
            $this->addError('prompt', (string) $prompt->result_desc);

            return;
        }
        $this->reset('amount');
        $this->dispatch('toast', message: 'Prompt for KES '.number_format((int) $prompt->amount).' sent to '.$prompt->phoneForDisplay().'. It waits up to a minute for the customer\'s PIN.', type: 'success');
    }

    /** Ask M-Pesa now about a prompt still waiting, instead of waiting for the scheduled check. */
    public function checkNow(int $promptId, PayPrompts $prompts): void
    {
        $prompts->check(MpesaPrompt::query()->where('customer_id', $this->customerId)->findOrFail($promptId));
    }

    /** @return array<string, mixed> */
    public function with(PayPrompts $prompts): array
    {
        $customer = Customer::query()->findOrFail($this->customerId);
        $recent = MpesaPrompt::query()->where('customer_id', $customer->id)->with('transaction.payment:id,payment_number')->latest('id')->limit(5)->get();

        return [
            'customer' => $customer,
            'available' => PayPrompts::available(),
            'phone' => $prompts->phoneFor($customer),
            'balanceAmount' => $prompts->balanceAmount($customer),
            'refusal' => PayPrompts::available() ? $prompts->refusal($customer) : null,
            'recent' => $recent,
            'waiting' => $recent->contains('status', MpesaPrompt::PENDING),
            // The latest prompt, when Safaricom gave no answer to it in the last hour (staff are about to send another).
            'unanswered' => ($latest = $recent->first()) !== null && $latest->unanswered_send && $latest->created_at->greaterThan(now()->subHour()) ? $latest : null,
        ];
    }
};
?>

<div>
    @if ($available)
        <flux:button icon="device-phone-mobile" wire:click="open">Send M-Pesa prompt</flux:button>

        <flux:modal name="mpesa-prompt" class="w-full max-w-md">
            <div class="space-y-4" @if ($waiting) wire:poll.5s @endif>
                <flux:heading level="2" size="lg">Send M-Pesa prompt</flux:heading>
                <flux:text>
                    The customer's phone asks them to enter their M-Pesa PIN to pay Belbur Aqua, with their customer number as the account.
                    When they pay, the payment is recorded like any other M-Pesa payment and they get the usual receipt text.
                </flux:text>
                <div class="rounded-lg bg-surface-subtle px-3 py-2 text-sm">
                    <div class="font-medium text-zinc-900">{{ $customer->name }} · {{ $customer->customer_number }}</div>
                    <div class="text-zinc-600">{{ $phone !== null ? 'To the phone on file: 0'.substr($phone, 3) : 'No Kenyan mobile number on file' }}</div>
                </div>

                {{-- The last prompt got no answer from Safaricom: it may still reach the phone, and a second one could be paid too. --}}
                @if ($unanswered !== null)
                    <x-ui.notice variant="warning">{{ \App\Mpesa\PayPrompts::UNANSWERED_SEND }}</x-ui.notice>
                @endif
                @if ($refusal !== null)
                    <x-ui.notice variant="warning">{{ $refusal }}</x-ui.notice>
                @else
                    <form wire:submit="send" class="space-y-3">
                        <flux:radio.group wire:model.live="choice" label="Amount">
                            <flux:radio value="balance" :label="'The balance, KES '.number_format((int) $balanceAmount)" />
                            <flux:radio value="other" label="A smaller amount" />
                        </flux:radio.group>
                        @if ($choice === 'other')
                            <flux:input wire:model="amount" inputmode="numeric" label="Amount (whole shillings)" placeholder="e.g. 1500" />
                        @endif
                        <flux:error name="amount" />
                        <div class="flex justify-end gap-2">
                            <flux:modal.close><flux:button variant="ghost">Close</flux:button></flux:modal.close>
                            <flux:button type="submit" variant="primary" icon="device-phone-mobile">Send prompt</flux:button>
                        </div>
                    </form>
                @endif
                <flux:error name="prompt" />

                @if ($recent->isNotEmpty())
                    <div class="space-y-2">
                        <h3 class="text-sm font-semibold text-zinc-900">Prompts sent</h3>
                        <ul class="divide-y divide-line rounded-lg border border-line text-sm">
                            @foreach ($recent as $prompt)
                                @php([$label, $color] = $prompt->label())
                                <li class="flex flex-wrap items-center justify-between gap-2 p-2" wire:key="prompt-{{ $prompt->id }}">
                                    <div class="min-w-0">
                                        <span class="font-medium text-zinc-900"><x-ui.money :amount="(string) $prompt->amount" /></span>
                                        <span class="text-zinc-500">· {{ $prompt->created_at->setTimezone(\App\Support\BusinessDate::timezone())->format('j M H:i') }}</span>
                                        @if ($prompt->transaction)
                                            <span class="block text-xs text-zinc-600">Receipt {{ $prompt->mpesa_receipt }}: {{ match ($prompt->transaction->status) {
                                                'RECORDED' => 'recorded'.($prompt->transaction->payment ? ' as '.$prompt->transaction->payment->payment_number : ''),
                                                'ALREADY_RECORDED' => 'already recorded under this code',
                                                'IGNORED' => 'set aside on the M-Pesa payments page',
                                                default => 'waiting on the M-Pesa payments page to be recorded',
                                            } }}.</span>
                                        @elseif ($prompt->result_desc)
                                            <span @class(['block text-xs', 'font-medium text-amber-800' => $prompt->unanswered_send, 'text-zinc-600' => ! $prompt->unanswered_send])>{{ $prompt->result_desc }}</span>
                                        @endif
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <flux:badge size="sm" :color="$color">{{ $label }}</flux:badge>
                                        @if ($prompt->status === 'PENDING' && $prompt->checkout_request_id)
                                            <flux:button size="xs" variant="ghost" wire:click="checkNow({{ $prompt->id }})">Check now</flux:button>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </flux:modal>
    @endif
</div>
