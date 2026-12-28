<?php

use App\Models\SmsMessage;
use App\Queries\PossibleLeaks;
use App\Sms\HeldBillTexts;
use App\Sms\Messenger;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Customers whose last bill shows far more water than usual, who may have a leak. The app prepares a text to each;
 * nothing is sent until an administrator approves it here.
 */
new #[Title('Possible leaks')] class extends Component
{
    use WithPagination;

    /** @var array{id: int, name: string, phone: ?string, body: string}|array{} the one text the open dialog is about */
    #[Locked]
    public array $confirming = [];

    #[Locked]
    public ?int $editingId = null;

    public string $editBody = '';

    /** The text as the edit box loaded it: a correction meanwhile rewrites it, and is not overwritten. */
    #[Locked]
    public string $editingOriginal = '';

    #[Locked]
    public string $editingOpenedAt = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function confirmSend(int $id): void
    {
        $this->openConfirm($id, 'confirm-send-leak');
    }

    public function confirmSkip(int $id): void
    {
        $this->openConfirm($id, 'confirm-skip-leak');
    }

    public function send(Messenger $messenger): void
    {
        $shown = $this->confirming;
        $this->confirming = [];
        Flux::modal('confirm-send-leak')->close();
        // Only the wording the administrator was shown: one rewritten by a correction meanwhile is read again first.
        $message = PossibleLeaks::waiting()->whereKey($shown['id'] ?? 0)->first();
        if ($message === null) {
            $this->alreadyDealtWith();

            return;
        }
        if ($message->body !== ($shown['body'] ?? null)) {
            $this->dispatch('toast', type: 'warning', message: 'Not sent: this text changed while you were reading it. Read it again, then send.');

            return;
        }
        $sent = $messenger->release([$message], oneByOne: true);
        $after = $message->fresh();
        $this->dispatch('toast', type: $sent === 1 ? 'success' : 'warning', message: $sent === 1
            ? 'Leak text '.HeldBillTexts::approvalOutcome((string) $after?->phone)
            : ($after->error ?? 'That text was already dealt with.'));
    }

    public function skip(HeldBillTexts $texts): void
    {
        $id = (int) ($this->confirming['id'] ?? 0);
        $this->confirming = [];
        Flux::modal('confirm-skip-leak')->close();
        $texts->skip(Auth::user(), PossibleLeaks::waiting(), $id, 'checking possible leaks') || $this->alreadyDealtWith();
    }

    public function edit(int $id): void
    {
        $message = PossibleLeaks::waiting()->find($id);
        if ($message === null) {
            $this->alreadyDealtWith();

            return;
        }
        $this->resetErrorBag();
        [$this->editingId, $this->editBody, $this->editingOriginal, $this->editingOpenedAt] = [$message->id, (string) $message->body, (string) $message->body, now()->toIso8601String()];
        Flux::modal('edit-leak-text')->show();
    }

    public function saveEdit(HeldBillTexts $texts): void
    {
        $this->validate(['editBody' => HeldBillTexts::rules()], attributes: ['editBody' => 'text']);
        $result = $texts->save(Auth::user(), PossibleLeaks::waiting(), (int) $this->editingId, $this->editingOriginal, $this->editingOpenedAt, $this->editBody);
        $this->reset('editingId', 'editBody', 'editingOriginal', 'editingOpenedAt');
        Flux::modal('edit-leak-text')->close();
        match ($result) {
            HeldBillTexts::CHANGED => $this->dispatch('toast', type: 'warning', message: HeldBillTexts::CHANGED_MESSAGE),
            HeldBillTexts::GONE => $this->alreadyDealtWith(),
            default => $this->dispatch('toast', type: 'success', message: 'Text saved. It is not sent yet.'),
        };
    }

    private function openConfirm(int $id, string $modal): void
    {
        $message = PossibleLeaks::waiting()->with('customer:id,name,phone')->find($id);
        if ($message === null) {
            $this->alreadyDealtWith();

            return;
        }
        $this->confirming = ['id' => $message->id, 'name' => $message->customer->name ?? 'the customer',
            'phone' => $message->customer?->phone, 'body' => (string) $message->body];
        Flux::modal($modal)->show();
    }

    private function alreadyDealtWith(): void
    {
        $this->dispatch('toast', type: 'warning', message: 'That one was already dealt with. The list is up to date now.');
    }

    /** @return array<string, mixed> */
    public function with(PossibleLeaks $leaks): array
    {
        return ['leaks' => $leaks->paginate()];
    }
};
?>

@use(App\Sms\MessageTemplate)
@use(App\Sms\PhoneNumber)
@use(App\Support\Decimal)

<div class="space-y-6">
    <x-ui.page-header title="Possible leaks" description="These customers used far more water than usual. Check first, then decide whether to text them. Nothing is sent until you approve it." />

    <div class="space-y-4">
        @forelse ($leaks as $leak)
            @php
                $message = $leak['message'];
                $bill = $leak['bill'];
                $customer = $message->customer;
                $phone = PhoneNumber::kenyan($customer?->phone);
                $used = (float) ($bill?->consumption ?? 0);
                $usual = (float) ($leak['usual'] ?? 0);
            @endphp
            <article wire:key="leak-{{ $message->id }}" class="rounded-xl border border-line bg-white p-4 sm:p-5">
                <div class="grid gap-5 lg:grid-cols-2">
                    <div class="min-w-0">
                        <h2 class="font-semibold text-ink">
                            <a class="hover:underline" href="{{ route('admin.billing.accounts.show', $message->customer_id) }}" wire:navigate>{{ $customer?->name }}</a>
                        </h2>
                        <p class="text-sm text-zinc-500">{{ $bill?->connection?->connection_number }}@if ($bill?->connection?->zone), {{ $bill->connection->zone }}@endif</p>

                        @if ($bill)
                            <dl class="mt-4 grid grid-cols-[max-content_1fr_max-content] items-center gap-x-3 gap-y-2 text-sm">
                                @foreach ([[$bill->billing_period->format('F'), $used, 'bg-amber-500'], ['Usual', $usual, 'bg-accent']] as [$label, $value, $colour])
                                    <dt class="text-zinc-600">{{ $label }}</dt>
                                    <dd class="h-3" aria-hidden="true"><span class="block h-full rounded-r {{ $colour }}" style="width: {{ round($value / max(1, $used, $usual) * 100, 1) }}%"></span></dd>
                                    <dd class="text-right font-medium whitespace-nowrap text-ink tabular-nums">{{ Decimal::format((string) $value, 1) }} m³</dd>
                                @endforeach
                            </dl>
                        @endif
                        <p class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                            @if ($leak['photo'])<a class="ba-tap font-medium text-accent hover:underline" href="{{ route('readings.photo', $leak['photo']) }}" target="_blank" rel="noopener">See meter photo</a>@endif
                            @if ($phone)<a class="ba-tap font-medium text-accent hover:underline" href="tel:{{ $phone }}">Call {{ $customer?->phone }}</a>@endif
                        </p>
                    </div>

                    <div class="flex min-w-0 flex-col">
                        <p class="text-sm font-medium text-ink">Text ready to send</p>
                        <p class="mt-2 rounded-lg bg-surface-subtle p-3 text-sm break-words whitespace-pre-line text-zinc-700">{{ $message->body }}</p>
                        @unless ($phone)
                            <p class="mt-2 text-sm text-amber-800">No working phone number, so this cannot be sent. Add one on the customer's page.</p>
                        @endunless
                        <div class="mt-4 flex flex-wrap gap-2">
                            <flux:button variant="primary" wire:click="confirmSend({{ $message->id }})" :disabled="$phone === null">Approve and send</flux:button>
                            <flux:button variant="filled" wire:click="edit({{ $message->id }})">Edit</flux:button>
                            <flux:button variant="ghost" wire:click="confirmSkip({{ $message->id }})">Don't send</flux:button>
                        </div>
                    </div>
                </div>
            </article>
        @empty
            <x-ui.empty title="No possible leaks">When a bill shows far more water than a customer usually uses, it appears here for you to check.</x-ui.empty>
        @endforelse
    </div>
    {{ $leaks->links() }}

    <x-ui.confirm name="confirm-send-leak" title="Send this text?" action="send" confirmLabel="Approve and send">
        @if ($confirming !== [])
            <p><strong>{{ $confirming['name'] }}</strong>@if ($confirming['phone']) ({{ $confirming['phone'] }})@endif gets this text:</p>
            <p class="rounded-lg bg-surface-subtle p-3 whitespace-pre-line">{{ $confirming['body'] }}</p>
        @endif
    </x-ui.confirm>

    <x-ui.confirm name="confirm-skip-leak" title="Don't send this text?" action="skip" confirmLabel="Don't send" danger>
        @if ($confirming !== [])
            <p><strong>{{ $confirming['name'] }}</strong> is not texted about this bill, and leaves this list. The bill does not change.</p>
        @endif
    </x-ui.confirm>

    <flux:modal name="edit-leak-text" class="w-full max-w-lg">
        <form wire:submit="saveEdit" class="space-y-4">
            <flux:heading level="2" size="lg">Edit text</flux:heading>
            <flux:textarea wire:model.live.debounce.300ms="editBody" rows="6" label="Text" />
            @php
                $editPlain = Messenger::plain($editBody, false);
            @endphp
            <flux:text class="text-xs" aria-live="polite">{{ number_format(mb_strlen($editPlain)) }} characters, {{ MessageTemplate::parts($editPlain) }} SMS (at most {{ Messenger::MAX_PARTS }})</flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Save text</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
