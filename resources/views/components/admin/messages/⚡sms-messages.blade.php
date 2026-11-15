<?php

use App\Models\SmsMessage;
use App\Sms\Messenger;
use App\Sms\SendingControls;
use App\Support\Staff;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Messages')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $kind = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $search = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function retry(int $messageId, Messenger $messenger): void
    {
        Staff::admin(Auth::user());
        $message = SmsMessage::query()->findOrFail($messageId);
        // Not while sending is paused (it was parked, said "queued", and a failed warning stopped counting for the
        // field list), and not one already sent again from another page or by the morning run.
        // (A staff alert goes even then: it may be about why texts are held.)
        if ($message->kind !== 'system_alert' && SendingControls::holdReason() !== null) {
            $this->dispatch('toast', type: 'warning', message: 'Sending is still paused or today\'s limit is reached. Change that on Settings first.');

            return;
        }
        if (in_array($message->status, [SmsMessage::QUEUED, SmsMessage::SENDING, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED, SmsMessage::PAUSED], true)) {
            $this->dispatch('toast', type: 'warning', message: $message->status === SmsMessage::PAUSED ? 'Already waiting to go (held by the pause or daily limit): it goes with "Send paused texts".'
                : 'Already sent again (by another administrator, or by the morning run).');

            return;
        }
        $queued = $messenger->retry($message);
        // Skipped as out of date on the way: say why, not just "cannot be sent".
        $fresh = $message->fresh();
        $skipped = $fresh?->status === SmsMessage::SKIPPED ? $fresh->error : null;
        $this->dispatch('toast', type: $queued ? 'success' : 'warning', message: match (true) {
            $queued => 'Message queued to send again.',
            $skipped !== null => (string) $skipped,
            $messenger->backForReview > 0 => 'Back on Bill texts to check. '.$message->fresh()?->error,
            // (Sent again by another administrator a moment ago.)
            $message->status === SmsMessage::FAILED && $message->fresh()?->status !== SmsMessage::FAILED => 'Already sent again by another administrator.',
            default => 'This message cannot be sent again from here.',
        });
    }

    /** Re-send a text that may already have reached the customer, after the administrator has checked. */
    public function sendAnyway(int $messageId, Messenger $messenger): void
    {
        $user = Staff::admin(Auth::user());
        $message = SmsMessage::query()->findOrFail($messageId);
        // Not while sending is paused or the daily limit is reached (it was parked and said "queued", and a warning
        // that may have reached the customer stopped counting for the field list).
        if ($message->kind !== 'system_alert' && SendingControls::holdReason() !== null) {
            $this->dispatch('toast', type: 'warning', message: 'Sending is still paused or today\'s limit is reached. Change that on Settings first.');

            return;
        }
        $queued = $messenger->retry($message, $user);
        $this->dispatch('toast', type: $queued ? 'success' : 'warning', message: $queued ? 'Message queued to send again.' : 'This message cannot be sent again from here.');
    }

    public function retryFailed(Messenger $messenger): void
    {
        Staff::admin(Auth::user());
        if (SendingControls::holdReason() !== null) {
            $this->dispatch('toast', type: 'warning', message: 'Sending is still paused or today\'s limit is reached. Change that on Settings first.');

            return;
        }
        $queued = $messenger->retryFailed();
        $this->dispatch('toast', type: 'success', message: $queued.' failed '.Str::plural('text', $queued).' queued to send again.'.$messenger->leftOutNote());
    }

    public function resumePaused(Messenger $messenger): void
    {
        Staff::admin(Auth::user());
        if (SendingControls::holdReason() !== null) {
            $this->dispatch('toast', type: 'warning', message: 'Sending is still paused or today\'s limit is reached. Change that on Settings first.');

            return;
        }
        $resumed = $messenger->resumePaused();
        $this->dispatch('toast', type: 'success', message: $resumed.' paused '.Str::plural('text', $resumed).' queued to send.'.$messenger->leftOutNote());
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $messages = SmsMessage::query()->with('customer:id,name,customer_number')->latest('id');
        if (array_key_exists($this->kind, SmsMessage::KINDS)) {
            $messages->where('kind', $this->kind);
        }
        if (array_key_exists($this->status, SmsMessage::STATUSES)) {
            $messages->where('status', $this->status);
        }
        if (($search = trim($this->search)) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $messages->whereHas('customer', fn ($q) => $q->where('name', 'ilike', $like)->orWhere('customer_number', 'ilike', $like));
        }

        return [
            'messages' => \App\Support\Paging::within($this, fn () => (clone $messages)->paginate(50)),
            'sending' => config('sms.driver') === 'africastalking' && filled(config('sms.africastalking.api_key')),
            'counts' => SmsMessage::query()->where('created_at', '>=', now()->subDays(30))->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
            'paused' => SmsMessage::query()->where('status', SmsMessage::PAUSED)->count(),
            'recentlyFailed' => Messenger::retryableFailed()->count(), // what the button would try again
            'holdReason' => SendingControls::holdReason(),
            'testMode' => (bool) config('sms.test_mode'),
            'testNumbers' => SendingControls::testNumbers(),
        ];
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <x-ui.page-header title="Messages" description="Text messages to customers: bills, payment receipts, reminders, warnings and announcements." />
        <flux:button variant="primary" icon="paper-airplane" :href="route('admin.messages.compose')" wire:navigate>New message</flux:button>
    </div>

    @if (! $sending)
        <x-ui.notice variant="warning">
            <strong>Messages are not being sent yet.</strong> No SMS provider is set up, so messages are recorded here as "Logged" instead. Ask your system administrator to connect the Africa's Talking account to start sending.
        </x-ui.notice>
    @endif

    @if ($testMode)
        <x-ui.notice variant="warning">
            <strong>Test mode is on.</strong>
            @if ($testNumbers === [])
                No staff phones are set, so no text is sent to anyone; every text is recorded as "Logged".
            @else
                Real texts go only to {{ implode(', ', $testNumbers) }}. Texts to customers are recorded as "Logged" and not sent.
            @endif
            Turn it off on <a class="underline" href="{{ route('admin.settings.index') }}" wire:navigate>Settings → Text messages</a>.
        </x-ui.notice>
    @endif

    @if ($recentlyFailed > 1 && $holdReason === null)
        {{-- A whole batch failed (wrong sender ID, key or credit at go-live): one click, not one per text. --}}
        <x-ui.notice variant="warning">
            {{ number_format($recentlyFailed) }} texts failed in the last 3 days and can be tried again. Once the cause is fixed (Africa's Talking credit, key or sender ID), send them again together; numbers the network refuses for good are left out.
            <flux:button size="sm" class="ml-2" wire:click="retryFailed" wire:confirm="Try the failed texts of the last 3 days again?">Try failed texts again</flux:button>
        </x-ui.notice>
    @endif

    @if ($holdReason !== null || $paused > 0)
        <x-ui.notice :variant="$holdReason !== null ? 'warning' : 'info'">
            @if ($holdReason !== null)
                <strong>Texts are not going out.</strong> {{ Str::ucfirst(Str::after($holdReason, 'Held: ')) }}
            @endif
            @if ($paused > 0)
                {{ number_format($paused) }} paused {{ Str::plural('text', $paused) }} waiting.
                @if ($holdReason === null)
                    <flux:button size="sm" class="ml-2" wire:click="resumePaused" wire:confirm="Send {{ $paused }} paused {{ Str::plural('text', $paused) }} now?">Send paused texts</flux:button>
                @endif
            @endif
        </x-ui.notice>
    @endif

    <flux:text>Last 30 days:
        @foreach (['HELD' => 'waiting for approval (Bill texts to approve)', 'SENT' => 'sent', 'DELIVERED' => 'delivered', 'UNCONFIRMED' => 'not confirmed', 'PAUSED' => 'paused', 'LOGGED' => 'logged (not sent)', 'QUEUED' => 'waiting', 'FAILED' => 'failed', 'SKIPPED' => 'skipped'] as $key => $label)
            {{ number_format((int) ($counts[$key] ?? 0)) }} {{ $label }}@if (! $loop->last) · @endif
        @endforeach
    </flux:text>

    <div class="flex flex-wrap items-end gap-4">
        <flux:input wire:model.live.debounce.300ms="search" label="Customer" placeholder="Name or number" class="w-56" />
        <flux:select wire:model.live="kind" label="Type" class="w-56">
            <flux:select.option value="">All</flux:select.option>
            @foreach (\App\Models\SmsMessage::KINDS as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
        </flux:select>
        <flux:select wire:model.live="status" label="Status" class="w-48">
            <flux:select.option value="">All</flux:select.option>
            @foreach (\App\Models\SmsMessage::STATUSES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
        </flux:select>
    </div>

    <div class="overflow-x-auto rounded-xl border">
        <table class="ba-table-stack min-w-full text-left text-sm">
            <thead class="bg-zinc-50"><tr><th class="p-3">Customer</th><th class="p-3">When</th><th class="p-3">Message</th><th class="p-3">Status</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($messages as $message)
                    <tr wire:key="sms-{{ $message->id }}" class="align-top">
                        <td data-label="Customer" class="p-3">
                            @if ($message->customer)
                                <a class="underline" href="{{ route('admin.billing.accounts.show', $message->customer_id) }}" wire:navigate>{{ $message->customer->name }}</a>
                                <div class="text-xs text-zinc-500">{{ $message->customer->customer_number }} · {{ $message->phone ?? 'no mobile' }}</div>
                            @elseif ($message->kind === 'system_alert')
                                Staff alert<div class="text-xs text-zinc-500">{{ $message->phone }}</div>
                            @endif
                        </td>
                        <td data-label="When" class="p-3 whitespace-nowrap">{{ $message->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                        <td class="p-3 max-w-xl max-sm:!block max-sm:!text-left">
                            <div class="text-xs font-medium text-zinc-500">{{ \App\Models\SmsMessage::KINDS[$message->kind] ?? $message->kind }}</div>
                            <div>{{ $message->body }}</div>
                        </td>
                        <td data-label="Status" class="p-3 max-sm:!block max-sm:!text-left">
                            @php($maybeSent = $message->maybeSent())
                            <flux:badge size="sm" :color="$maybeSent ? 'orange' : match ($message->status) { 'SENT' => 'green', 'DELIVERED' => 'green', 'FAILED' => 'red', 'SKIPPED' => 'zinc', 'HELD' => 'sky', default => 'amber' }">{{ $maybeSent ? 'Not confirmed' : (\App\Models\SmsMessage::STATUSES[$message->status] ?? $message->status) }}</flux:badge>
                            @if ($message->error)
                                <div class="mt-1 text-xs text-zinc-600">{{ $message->error }}</div>
                            @elseif ($maybeSent)
                                <div class="mt-1 text-xs text-zinc-600">Sending was interrupted, so this text may have reached the customer. Check the Africa's Talking dashboard before sending it again.</div>
                            @endif
                            {{-- A bill text approved while texts were only logged can be sent once they are live. --}}
                            @if ($message->phone && ($message->status === 'FAILED' || ($message->status === 'LOGGED' && $message->kind === 'bill_issued' && \App\Sms\Messenger::isLive())))
                                <button type="button" class="mt-1 block text-xs underline" wire:click="retry({{ $message->id }})">Try again</button>
                            @elseif ($maybeSent && $message->phone)
                                <button type="button" class="mt-1 block text-xs underline" wire:click="sendAnyway({{ $message->id }})"
                                    wire:confirm="This text may already have reached the customer. Check the Africa's Talking dashboard first: sending again could text them twice. Send it again?">Send again anyway</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-0"><div class="ba-empty"><strong>No messages.</strong><span>Messages appear here as bills and payments are recorded.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $messages->links() }}
</div>
