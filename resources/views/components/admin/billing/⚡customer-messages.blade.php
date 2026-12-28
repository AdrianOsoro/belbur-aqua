<?php

use App\Models\Customer;
use App\Models\SmsMessage;
use App\Services\AccountService;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
use App\Support\Staff;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $customerId;

    public string $body = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function send(Messenger $messenger, AccountService $accounts): void
    {
        $actor = Staff::admin(Auth::user());
        $this->validate(['body' => ['required', 'string', 'max:'.Messenger::MAX_LENGTH, Messenger::partsRule(), new \App\Rules\KnownPlaceholders(MessageTemplate::PLACEHOLDERS)]], ['body.required' => 'Write the message first.']);
        $customer = Customer::query()->findOrFail($this->customerId);
        // Never sent to an inactive customer: said now (it read as "queued" and was then skipped).
        if ($customer->status !== 'ACTIVE') {
            $this->addError('body', $customer->name.' is inactive, so texts are not sent to them. Reactivate the customer first.');

            return;
        }
        $filled = MessageTemplate::render(trim($this->body), $customer, $accounts->accountBalance($customer));
        // Checked once filled in for this customer too: the placeholders made it longer, and it was cut off.
        if (mb_strlen($filled) > Messenger::MAX_LENGTH || MessageTemplate::parts(Messenger::plain($filled, false)) > Messenger::MAX_PARTS) {
            $this->addError('body', 'Filled in for '.$customer->name.', this message is too long for '.Messenger::MAX_PARTS.' SMS parts. Shorten it.');

            return;
        }
        $message = $messenger->sendFromStaff($customer, $filled, $actor);
        $this->reset('body');
        // What really happens to it (an inactive customer's or a paused one read as "queued").
        $hold = \App\Sms\SendingControls::holdReason();
        $this->dispatch('toast', type: $message->status === 'SKIPPED' || $hold !== null ? 'warning' : 'success',
            message: match (true) {
                $message->status === 'SKIPPED' => 'Not sent: '.lcfirst(\Illuminate\Support\Str::after((string) ($message->error ?? 'this customer has no usable mobile number.'), 'Not sent: ')),
                $hold !== null => 'Message for '.$customer->name.' is waiting: '.lcfirst(\Illuminate\Support\Str::after($hold, 'Held: ')),
                default => 'Message queued for '.$customer->name.'.',
            });
    }

    public function setOptOut(bool $optOut): void
    {
        Staff::admin(Auth::user());
        Customer::query()->findOrFail($this->customerId)->update(['sms_opt_out' => $optOut]);
        $this->dispatch('toast', type: 'success', message: $optOut ? 'No more announcements to this customer. Bills and receipts still go.' : 'Announcements will reach this customer again.');
    }

    /** @return array<string, mixed> */
    public function with(AccountService $accounts): array
    {
        $customer = Customer::query()->findOrFail($this->customerId);
        $preview = trim($this->body) === '' ? '' : MessageTemplate::render(trim($this->body), $customer, $accounts->accountBalance($customer));

        return [
            'customer' => $customer,
            'phone' => PhoneNumber::kenyan($customer->phone),
            'secondPhone' => PhoneNumber::kenyan($customer->alt_phone),
            'preview' => $preview,
            'parts' => MessageTemplate::parts($preview),
            'messages' => SmsMessage::query()->where('customer_id', $customer->id)->with('sender:id,name')->latest('id')->limit(50)->get(),
            'earlier' => \App\Queries\SheetHistory::messagesOf($customer->id),
        ];
    }
};
?>

<div class="space-y-6">
    <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="send-heading">
        <flux:heading level="2" id="send-heading" size="lg">Send a text message</flux:heading>
        @if ($phone === null)
            <x-ui.notice variant="warning">This customer has no usable mobile number, so messages cannot reach them. Add one on the Customers page.</x-ui.notice>
        @else
            <flux:text>To {{ $phone }}@if ($secondPhone && $secondPhone !== $phone) and their second phone, {{ $secondPhone }}@endif. You can use {{ implode(', ', \App\Sms\MessageTemplate::PLACEHOLDERS) }}; they are filled in for this customer.</flux:text>
        @endif
        <form wire:submit="send" class="space-y-3">
            <flux:textarea wire:model.live.debounce.300ms="body" rows="3" label="Message" placeholder="Hello {first_name}, ..." />
            @if ($preview !== '')
                <div class="rounded-lg bg-surface-subtle p-3 text-sm"><span class="text-xs text-zinc-500">They will receive ({{ mb_strlen($preview) }} characters, {{ $parts }} SMS {{ \Illuminate\Support\Str::plural('part', $parts) }}):</span><div class="mt-1">{{ $preview }}</div></div>
            @endif
            <flux:button type="submit" variant="primary" icon="paper-airplane" :disabled="$phone === null">Send message</flux:button>
        </form>
    </section>

    <section class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4">
        <flux:text>
            @if ($customer->sms_opt_out)
                <strong>Announcements are off</strong> for this customer. Bills, receipts, reminders and warnings are still sent.
            @else
                This customer receives announcements as well as bills and receipts.
            @endif
        </flux:text>
        <flux:button size="sm" wire:click="setOptOut({{ $customer->sms_opt_out ? 'false' : 'true' }})">{{ $customer->sms_opt_out ? 'Turn announcements back on' : 'Stop announcements' }}</flux:button>
    </section>

    <section class="space-y-3" aria-labelledby="history-heading">
        <flux:heading level="2" id="history-heading" size="lg">Messages to this customer</flux:heading>
        @if ($messages->isEmpty())
            <x-ui.empty title="No messages yet">Bills, receipts, reminders and messages you send are listed here.</x-ui.empty>
        @else
        <ul class="divide-y divide-zinc-100 rounded-xl border border-line bg-white">
            @foreach ($messages as $message)
                <li wire:key="customer-sms-{{ $message->id }}" class="space-y-1 p-4 text-sm">
                    <div class="flex flex-wrap items-center gap-2 text-xs text-zinc-500">
                        <span>{{ $message->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</span>
                        <span>· {{ \App\Models\SmsMessage::KINDS[$message->kind] ?? $message->kind }}@if ($message->sender) by {{ $message->sender->name }}@endif</span>
                        @if ($message->phone)<span>· to {{ $message->phone }}@if ($message->copy_of_id) (second phone)@endif</span>@endif
                        <x-ui.status-badge :status="$message->status" />
                    </div>
                    <div>{{ \App\Support\MaskedMoney::html((string) $message->body) }}</div>
                    @if ($message->error)<div class="text-xs text-zinc-600">{{ $message->error }}</div>@endif
                </li>
            @endforeach
        </ul>
        @endif
    </section>

    @if ($earlier->isNotEmpty())
        <section class="space-y-3" aria-labelledby="earlier-texts-heading">
            <flux:heading level="3" id="earlier-texts-heading">Before the app</flux:heading>
            <flux:text>Sent from the Google Sheet, to look back on.</flux:text>
            <ul class="divide-y divide-zinc-100 rounded-xl border border-line bg-white">
                @foreach ($earlier as $message)
                    <li wire:key="earlier-text-{{ $message->id }}" class="space-y-1 p-4 text-sm">
                        <div class="text-xs text-zinc-500">{{ \Carbon\CarbonImmutable::parse($message->sent_at, 'UTC')->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} · {{ ucfirst($message->kind) }}@if ($message->phone) · to {{ $message->phone }}@endif</div>
                        <div class="whitespace-pre-line">{{ \App\Support\MaskedMoney::html((string) $message->body) }}</div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
