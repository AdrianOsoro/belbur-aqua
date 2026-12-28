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

    /** @var array{id: int, name: string, phone: ?string, body: string}|array{} the text "send again anyway" is about */
    #[\Livewire\Attributes\Locked]
    public array $confirmingAnyway = [];

    /** @var array{what: string, count: int, sample: string}|array{} the batch the open dialog is about: failed | paused */
    #[\Livewire\Attributes\Locked]
    public array $batch = [];

    public function confirmSendAnyway(int $messageId): void
    {
        Staff::admin(Auth::user());
        $message = SmsMessage::query()->with('customer:id,name')->findOrFail($messageId);
        $this->confirmingAnyway = ['id' => $message->id, 'name' => (string) ($message->customer->name ?? 'Staff alert'), 'phone' => $message->phone, 'body' => (string) $message->body];
        \Flux\Flux::modal('confirm-send-anyway')->show();
    }

    public function sendAnywayConfirmed(Messenger $messenger): void
    {
        $id = (int) ($this->confirmingAnyway['id'] ?? 0);
        $this->confirmingAnyway = [];
        \Flux\Flux::modal('confirm-send-anyway')->close();
        $id > 0 && $this->sendAnyway($id, $messenger);
    }

    /** "failed" or "paused": counted and sampled now, so the dialog says how many customers get a text. */
    public function confirmBatch(string $what): void
    {
        Staff::admin(Auth::user());
        $query = $what === 'paused' ? SmsMessage::query()->where('status', SmsMessage::PAUSED) : Messenger::retryableFailed();
        $count = (clone $query)->count();
        if ($count === 0) {
            $this->dispatch('toast', type: 'warning', message: 'Nothing to send: the list changed meanwhile.');

            return;
        }
        $this->batch = ['what' => $what === 'paused' ? 'paused' : 'failed', 'count' => $count, 'sample' => (string) (clone $query)->orderBy('id')->value('body')];
        \Flux\Flux::modal('confirm-send-batch')->show();
    }

    public function sendBatchConfirmed(Messenger $messenger): void
    {
        $what = $this->batch['what'] ?? '';
        $this->batch = [];
        \Flux\Flux::modal('confirm-send-batch')->close();
        match ($what) {
            'paused' => $this->resumePaused($messenger),
            'failed' => $this->retryFailed($messenger),
            default => null,
        };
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

<div class="space-y-8">
    <x-ui.page-header title="Messages" description="Text messages to customers: bills, payment receipts, reminders, warnings and announcements.">
        <x-slot:actions>
            <flux:button variant="primary" icon="paper-airplane" :href="route('admin.messages.compose')" wire:navigate>New message</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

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
            <x-slot:actions><flux:button size="sm" wire:click="confirmBatch('failed')">Try failed texts again</flux:button></x-slot:actions>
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
                    <flux:button size="sm" class="ml-2" wire:click="confirmBatch('paused')">Send paused texts</flux:button>
                @endif
            @endif
        </x-ui.notice>
    @endif

    <section aria-labelledby="sms-last-30" class="space-y-2">
        <flux:heading level="2" size="lg" id="sms-last-30">Last 30 days</flux:heading>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            @foreach (['SENT' => 'Sent', 'DELIVERED' => 'Delivered', 'UNCONFIRMED' => 'Not confirmed', 'FAILED' => 'Failed', 'HELD' => 'Waiting for approval', 'QUEUED' => 'Waiting', 'PAUSED' => 'Paused', 'LOGGED' => 'Logged (not sent)', 'SKIPPED' => 'Skipped'] as $key => $label)
                @php($n = (int) ($counts[$key] ?? 0))
                {{-- Sent, delivered and failed always; the others only when there is something in them. --}}
                @continue($n === 0 && $status !== $key && ! in_array($key, ['SENT', 'DELIVERED', 'FAILED'], true))
                @if ($key === 'HELD' && $n > 0 && $n === \App\Queries\PossibleLeaks::waiting()->count())
                    <x-ui.stat :label="$label" hint="On Possible leaks" :href="route('admin.messages.leaks')" wire:navigate>{{ number_format($n) }}</x-ui.stat>
                @elseif ($key === 'HELD')
                    <x-ui.stat :label="$label" hint="On Bill texts to approve" :href="route('admin.messages.bills')" wire:navigate>{{ number_format($n) }}</x-ui.stat>
                @else
                    <x-ui.stat :label="$label" :tone="$key === 'FAILED' && $n > 0 ? 'danger' : null" :pressed="$status === $key" wire:click="$set('status', '{{ $status === $key ? '' : $key }}')">{{ number_format($n) }}</x-ui.stat>
                @endif
            @endforeach
        </div>
    </section>

    <x-ui.filter-bar id="message-filters" :active="(int) ($kind !== '') + (int) ($status !== '')">
        <x-slot:search><flux:input wire:model.live.debounce.300ms="search" label="Customer" icon="magnifying-glass" placeholder="Name or number" /></x-slot:search>
        <flux:select wire:model.live="kind" label="Type" class="w-56">
            <flux:select.option value="">All</flux:select.option>
            @foreach (\App\Models\SmsMessage::KINDS as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
        </flux:select>
        <flux:select wire:model.live="status" label="Status" class="w-48">
            <flux:select.option value="">All</flux:select.option>
            @foreach (\App\Models\SmsMessage::STATUSES as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
        </flux:select>
    </x-ui.filter-bar>

    @if ($status !== '')
        {{-- The tiles count 30 days, the list goes back to the start: 120 on a tile opened a list of 568. --}}
        <flux:text>{{ number_format($messages->total()) }} in all, from the first text to today.</flux:text>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Text messages, newest first</caption>
            <thead><tr><th scope="col">Customer</th><th scope="col">When</th><th scope="col">Message</th><th scope="col">Status</th></tr></thead>
            <tbody>
                @forelse ($messages as $message)
                    <tr wire:key="sms-{{ $message->id }}" class="align-top">
                        <td data-label="Customer" class="!whitespace-normal">
                            @if ($message->customer)
                                <a class="ba-name" href="{{ route('admin.billing.accounts.show', $message->customer_id) }}" wire:navigate>{{ $message->customer->name }}</a>
                                <div class="text-xs text-zinc-500">{{ $message->customer->customer_number }} · {{ $message->phone ?? 'no mobile' }}@if ($message->copy_of_id) (second phone)@endif</div>
                            @elseif ($message->kind === 'system_alert')
                                Staff alert<div class="text-xs text-zinc-500">{{ $message->phone }}</div>
                            @endif
                        </td>
                        <td data-label="When" class="whitespace-nowrap">{{ $message->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                        <td class="max-w-xl !whitespace-normal max-sm:!block max-sm:!text-left">
                            <div class="text-xs font-medium text-zinc-500">{{ \App\Models\SmsMessage::KINDS[$message->kind] ?? $message->kind }}</div>
                            {{-- One line each, so more texts fit; pressing it shows the rest. --}}
                            <button type="button" class="ba-touch-link block w-full text-left" x-data="{ whole: false }" x-on:click="whole = ! whole" x-bind:aria-expanded="whole">
                                <span class="line-clamp-1" x-bind:class="whole && 'line-clamp-none!'">{{ \App\Support\MaskedMoney::html((string) $message->body) }}</span>
                            </button>
                        </td>
                        <td data-label="Status" class="!whitespace-normal max-sm:!block max-sm:!text-left">
                            @php($maybeSent = $message->maybeSent())
                            <x-ui.status-badge :status="$maybeSent ? 'UNCONFIRMED' : $message->status" />
                            @if ($message->error)
                                <div class="mt-1 text-xs text-zinc-600">{{ $message->error }}</div>
                            @elseif ($maybeSent)
                                <div class="mt-1 text-xs text-zinc-600">Sending was interrupted, so this text may have reached the customer. Check the Africa's Talking dashboard before sending it again.</div>
                            @endif
                            {{-- A bill text approved while texts were only logged can be sent once they are live. --}}
                            @if ($message->phone && ($message->status === 'FAILED' || ($message->status === 'LOGGED' && $message->kind === 'bill_issued' && \App\Sms\Messenger::isLive())))
                                <button type="button" class="ba-tap mt-2 block text-sm font-medium text-accent underline" wire:click="retry({{ $message->id }})">Try again</button>
                            @elseif ($maybeSent && $message->phone)
                                <button type="button" class="ba-tap mt-2 block text-sm font-medium text-accent underline" wire:click="confirmSendAnyway({{ $message->id }})">Send again anyway</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-0"><x-ui.empty title="No messages.">Messages appear here as bills and payments are recorded.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $messages->links() }}

    <x-ui.confirm name="confirm-send-anyway" title="Send this text again?" action="sendAnywayConfirmed" confirmLabel="Send again" danger>
        @if ($confirmingAnyway !== [])
            <p><strong>{{ $confirmingAnyway['name'] }}</strong>@if ($confirmingAnyway['phone']) ({{ $confirmingAnyway['phone'] }})@endif gets this text again. 1 customer.</p>
            <p class="font-medium text-amber-800">It may already have reached them. Check the Africa's Talking dashboard first: sending again could text them twice.</p>
            <p class="whitespace-pre-line rounded-lg bg-surface-subtle p-3">{{ $confirmingAnyway['body'] }}</p>
        @endif
    </x-ui.confirm>

    <x-ui.confirm name="confirm-send-batch" :title="($batch['what'] ?? '') === 'paused' ? 'Send the paused texts?' : 'Try the failed texts again?'" action="sendBatchConfirmed" confirmLabel="Send {{ number_format($batch['count'] ?? 0) }} {{ Str::plural('text', $batch['count'] ?? 0) }}">
        @if ($batch !== [])
            <p>
                About {{ number_format($batch['count']) }} {{ Str::plural('customer', $batch['count']) }} get a text now.
                @if ($batch['what'] === 'failed') These failed in the last 3 days; numbers the network refuses for good are left out. @else These were held by the pause or the daily limit. @endif
                Texts that are out of date by now are skipped, not sent.
            </p>
            <p class="text-xs font-medium text-zinc-500">The first one:</p>
            <p class="whitespace-pre-line rounded-lg bg-surface-subtle p-3">{{ $batch['sample'] }}</p>
        @endif
    </x-ui.confirm>
</div>
