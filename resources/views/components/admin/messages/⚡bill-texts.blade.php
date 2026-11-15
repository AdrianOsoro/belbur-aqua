<?php

use App\Models\SmsMessage;
use App\Models\Zone;
use App\Queries\BillTextInbox;
use App\Sms\Messenger;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Bill texts waiting for approval. A meter agent may misread a dial, so no bill is texted until an
 * administrator has looked at the reading behind it. Send one, tick several, or send them all.
 */
new #[Title('Bill texts to approve')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $month = '';

    #[Url]
    public string $zone = '';

    #[Url]
    public string $search = '';

    /** Only the readings that look wrong. */
    #[Url]
    public bool $flagged = false;

    /** Ticked text ids. */
    public array $selected = [];

    public ?int $editingId = null;

    public string $editBody = '';

    /** What the confirmation is about to send: selected | normal | all */
    public string $sending = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /**
     * Open on the latest bill month waiting, not "All months": with every month showing, "Send all" once
     * offered June to September together, several bill texts to one phone at once.
     */
    public function mount(): void
    {
        // Texts that can no longer go (the bill's due date passed while they waited) leave the list, as the
        // dashboard already leaves them out: they offered "Send" and were skipped one by one.
        \App\Sms\Messenger::skipPastDueHeld();
        if ($this->month === '' && ! request()->query->has('month')) {
            $latest = SmsMessage::query()->where('sms_messages.kind', 'bill_issued')->where('sms_messages.status', SmsMessage::HELD)
                ->join('bills', fn ($join) => $join->on(DB::raw("CONCAT('bill:', bills.id)"), '=', 'sms_messages.subject')
                    // (Corrected-bill texts too: one for an older month was never offered.)
                    ->orOn('sms_messages.subject', 'like', DB::raw("CONCAT('bill:', bills.id, ':corrected:%')")))
                ->max('bills.billing_period');
            $this->month = $latest !== null ? substr((string) $latest, 0, 7) : '';
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['month', 'zone', 'search', 'flagged'], true)) {
            $this->resetPage('inboxPage');
            $this->selected = [];
        }
    }

    private function held(): \Illuminate\Database\Eloquent\Builder
    {
        return SmsMessage::query()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD);
    }

    /** @var array<int, true> edited texts the admin was told are out of date and chose to send as they are */
    #[\Livewire\Attributes\Locked]
    public array $sendAsItIs = [];

    public function sendOne(int $id, Messenger $messenger): void
    {
        Staff::admin(Auth::user());
        // (An edited text the account has moved on from still shows the old figures: sent on its own without a word,
        // a customer who had paid was told to pay the whole bill. Said first; a second Send sends it as it is.)
        $held = $this->held()->find($id);
        if ($held !== null && $held->edited_at !== null && $held->customer_id !== null && ! isset($this->sendAsItIs[$id])
            && \App\Queries\BillTextInbox::accountChangedSince((int) $held->customer_id, $held->edited_at)) {
            $this->sendAsItIs[$id] = true;
            $this->dispatch('toast', type: 'warning', message: 'The customer paid or the account changed since this text was edited: it still shows the old figures. Edit it to see today\'s, or press Send again to send it as it is.');

            return;
        }
        unset($this->sendAsItIs[$id]);
        $sent = $messenger->release($this->held()->whereKey($id)->get(), oneByOne: true);
        $this->selected = array_values(array_diff($this->selected, [(string) $id]));
        // What happens next is known now, not from the text's status (the send job has not run yet).
        $hold = \App\Sms\SendingControls::holdReason();
        $phone = (string) SmsMessage::query()->whereKey($id)->value('phone');
        $this->dispatch('toast', type: $sent === 1 ? 'success' : 'warning', message: match (true) {
            $sent === 1 && $hold !== null => 'Bill text approved; it is not sent yet: '.lcfirst(\Illuminate\Support\Str::after($hold, 'Held: ')).' Once that changes, use Send paused texts on Messages.',
            $sent === 1 && \App\Sms\SendingControls::blockedByTestMode($phone, 'bill_issued') => 'Bill text approved and logged: test mode sends only to the test numbers.',
            $sent === 1 && (config('sms.driver') !== 'africastalking' || blank(config('sms.africastalking.api_key'))) => 'Bill text approved and logged: texts are not connected to Africa\'s Talking yet, so it was not sent.',
            $sent === 1 => 'Bill text approved and sent.',
            $messenger->backForReview > 0 => 'Not sent. '.SmsMessage::query()->whereKey($id)->value('error'),
            $messenger->skipped > 0 => 'Not sent: that text is out of date. See Messages for why.',
            default => 'That text was already dealt with.',
        });
    }

    public function skip(int $id): void
    {
        $actor = Staff::admin(Auth::user());
        // Dealt with by the other administrator meanwhile: said in words (it showed a bare "404 Not Found").
        $done = $this->held()->whereKey($id)->update(['status' => SmsMessage::SKIPPED, 'error' => 'Not sent: skipped by '.$actor->name.' when approving bill texts.']);
        $this->selected = array_values(array_diff($this->selected, [(string) $id]));
        $done === 0 && $this->alreadyDealtWith();
    }

    /** The text as the edit dialog loaded it. */
    #[\Livewire\Attributes\Locked]
    public string $editingOriginal = '';

    /** When the edit box loaded the figures: the edit is dated then, so a payment while it was open is noticed. */
    #[\Livewire\Attributes\Locked]
    public string $editingOpenedAt = '';

    public function edit(int $id): void
    {
        $message = $this->held()->find($id);
        if ($message === null) {
            $this->alreadyDealtWith();

            return;
        }
        $this->editingId = $message->id;
        $messenger = app(Messenger::class);
        $this->editBody = $messenger->refreshHeldBillText($message);
        if ($messenger->editReset) {
            $this->dispatch('toast', type: 'info', message: 'The account changed since this text was edited: it shows today\'s figures now. Make your change again.');
        }
        // (A new edit is new wording: a warning given about the old one no longer stands.)
        unset($this->sendAsItIs[$message->id]);
        $this->editingOriginal = $this->editBody;
        $this->editingOpenedAt = now()->toIso8601String();
        Flux::modal('edit-bill-text')->show();
    }

    public function saveEdit(): void
    {
        Staff::admin(Auth::user());
        if ($this->editingId !== null) {
            unset($this->sendAsItIs[$this->editingId]);
        }
        $this->validate(['editBody' => ['required', 'string', 'max:'.Messenger::MAX_LENGTH, Messenger::partsRule()]]);
        // The same clean-up as every other text: one curly apostrophe typed here made it cost 5 SMS parts.
        // Only over the text as it was when the dialog opened: a reading corrected meanwhile rebuilt it, and saving
        // put the old reading and amount back (and they were sent).
        $saved = $this->held()->whereKey($this->editingId)->where('body', $this->editingOriginal)->update(['body' => Messenger::plain($this->editBody), 'edited_at' => $this->editingOpenedAt !== '' ? \Carbon\CarbonImmutable::parse($this->editingOpenedAt) : now()]);
        $stillHeld = $this->held()->whereKey($this->editingId)->exists();
        $this->reset('editingId', 'editBody', 'editingOriginal', 'editingOpenedAt');
        Flux::modal('edit-bill-text')->close();
        if ($saved === 0) {
            $stillHeld
                ? $this->dispatch('toast', type: 'warning', message: 'Not saved: this text changed since you opened it (the bill was corrected, or someone else edited it). Open it again to see the new figures.')
                : $this->alreadyDealtWith();
        }
    }

    private function alreadyDealtWith(): void
    {
        $this->dispatch('toast', type: 'warning', message: 'That text was already dealt with by someone else (sent or skipped). The list is up to date now.');
    }

    public function selectPage(array $ids): void
    {
        $this->selected = array_values(array_unique(array_merge($this->selected, array_map('strval', $ids))));
    }

    public function confirmSend(string $what): void
    {
        if ($what === 'selected' && $this->selected === []) {
            $this->addError('selected', 'Tick the texts to send first.');

            return;
        }
        $this->sending = in_array($what, ['selected', 'normal', 'all'], true) ? $what : 'selected';
        // The texts the dialog counts, fixed now: ones arriving while it is open (an agent's new readings) were
        // sent too, unseen.
        $inbox = app(BillTextInbox::class);
        $this->sendIds = match ($this->sending) {
            'normal' => $inbox->normalIds($this->month, $this->zone, $this->search),
            'all' => $inbox->ids($this->month, $this->zone, $this->search),
            default => array_map('intval', $this->selected),
        };
        Flux::modal('confirm-send-bill-texts')->show();
    }

    /** @var list<int> the held texts the open send dialog is about */
    #[\Livewire\Attributes\Locked]
    public array $sendIds = [];

    public function send(Messenger $messenger): void
    {
        Staff::admin(Auth::user());
        $ids = $this->sendIds;
        $this->sendIds = [];
        $sent = $messenger->release($this->held()->whereIn('id', $ids)->orderBy('id')->get());
        $this->selected = [];
        Flux::modal('confirm-send-bill-texts')->close();
        $this->sending = '';
        // What happens next, as for a single text: approved is not always sent (paused, test week).
        $hold = \App\Sms\SendingControls::holdReason();
        $outcome = match (true) {
            $hold !== null => 'approved; not sent yet: '.lcfirst(Str::after($hold, 'Held: ')).' Once that changes, use Send paused texts on Messages.',
            (bool) config('sms.test_mode') => 'approved; test mode sends only to the test numbers, the others are logged.',
            config('sms.driver') !== 'africastalking' || blank(config('sms.africastalking.api_key')) => 'approved and logged: texts are not connected to Africa\'s Talking yet.',
            default => 'approved and sent.',
        };
        $this->dispatch('toast', type: 'success', message: $sent.' bill '.Str::plural('text', $sent).' '.$outcome.$messenger->leftOutNote());
    }

    /** Bill texts approved while texts were only logged (test week), sent now that texts are live. */
    public function sendLogged(Messenger $messenger): void
    {
        Staff::admin(Auth::user());
        $sent = $messenger->sendLogged($this->logged()->orderBy('id')->get());
        $this->dispatch('toast', type: 'success', message: $sent.' logged bill '.Str::plural('text', $sent).' sent.'
            .$messenger->leftOutNote());
    }

    private function logged(): \Illuminate\Database\Eloquent\Builder
    {
        return SmsMessage::query()->where('kind', 'bill_issued')->where('status', SmsMessage::LOGGED)
            ->whereIn('subject', \Illuminate\Support\Facades\DB::table('bills')->where('due_date', '>=', \App\Support\BusinessDate::today()->toDateString())->selectRaw("CONCAT('bill:', id)"));
    }

    public function with(BillTextInbox $inbox): array
    {
        // A month typed into the address (?month=2026-13, ?month=abc) used to reach the database and fail.
        if ($this->month !== '' && (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $this->month) !== 1)) {
            $this->month = '';
        }
        $texts = \App\Support\Paging::within($this, fn () => $inbox->paginate($this->month, $this->zone, $this->search, $this->flagged), 'inboxPage');

        return [
            'texts' => $texts,
            'total' => $this->held()->count(),
            'inView' => count($inbox->ids($this->month, $this->zone, $this->search)),
            'normal' => count($inbox->normalIds($this->month, $this->zone, $this->search)),
            'loggedWaiting' => Messenger::isLive() ? $this->logged()->count() : 0,
            'months' => SmsMessage::query()->where('sms_messages.kind', 'bill_issued')->where('sms_messages.status', SmsMessage::HELD)
                ->join('bills', fn ($join) => $join->on(DB::raw("CONCAT('bill:', bills.id)"), '=', 'sms_messages.subject')
                    // (Corrected-bill texts too: one for an older month was never offered.)
                    ->orOn('sms_messages.subject', 'like', DB::raw("CONCAT('bill:', bills.id, ':corrected:%')")))
                ->selectRaw("TO_CHAR(bills.billing_period, 'YYYY-MM') AS month, COUNT(*) AS waiting")->groupByRaw("TO_CHAR(bills.billing_period, 'YYYY-MM')")->orderBy('month')->pluck('waiting', 'month')->map(fn ($n) => (int) $n)->all(),
            'zones' => Zone::names(),
        ];
    }
};
?>

@php
    use App\Support\Decimal;
    $countFor = ['selected' => count($selected), 'normal' => $normal, 'all' => $inView];
    // Owner's policy (15 Nov 2026): normal bill texts go out on issue and only ones that look wrong wait here,
    // so "send all" sends exactly the suspected misreads: not the main button then.
    $flaggedOnlyHeld = (bool) config('sms.bill_review_flagged_only');
@endphp
<div class="space-y-6">
    <x-ui.page-header title="Bill texts to approve" :description="$flaggedOnlyHeld
        ? 'Bills that look unusual wait here (no photo of the meter, much higher or lower use than usual); the rest were texted when issued. Fix a wrong reading first (the text updates itself), then send the ones that are right.'
        : 'No bill is texted until you have checked the reading behind it. Fix a wrong reading first (the text updates itself), then send one, the ones you tick, or all that look right.'">
        @if ($inView > 0)
            <x-slot:actions>
                @if ($normal > 0)
                    <flux:button wire:click="confirmSend('normal')" icon="check">Send {{ number_format($normal) }} that look right</flux:button>
                @endif
                <flux:button :variant="$flaggedOnlyHeld ? 'ghost' : 'primary'" wire:click="confirmSend('all')" icon="paper-airplane">Send all {{ number_format($inView) }}</flux:button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if ($loggedWaiting > 0)
        {{-- Approved in test week, so only logged: they never reached the customers. --}}
        <x-ui.notice variant="warning">
            {{ number_format($loggedWaiting) }} bill {{ Str::plural('text', $loggedWaiting) }} approved while texts were only being logged {{ $loggedWaiting === 1 ? 'has' : 'have' }} not reached {{ $loggedWaiting === 1 ? 'the customer' : 'customers' }}.
            <flux:button size="sm" class="ml-2" wire:click="sendLogged" wire:confirm="Send {{ $loggedWaiting }} logged bill texts now, each with today's figures?">Send logged bill texts</flux:button>
        </x-ui.notice>
    @endif

    @if (! config('sms.bill_review'))
        <x-ui.notice variant="warning">Bill texts are currently sent straight away without approval. Turn on <strong>Hold bill texts for review</strong> on Settings → Text messages to approve them here first.</x-ui.notice>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-64 flex-1"><flux:input wire:model.live.debounce.300ms="search" label="Search" icon="magnifying-glass" placeholder="Customer, connection or meter" /></div>
        @if (count($months) > 1)
            <flux:select wire:model.live="month" label="Bill month" class="w-44">
                <flux:select.option value="">All months</flux:select.option>
                @foreach ($months as $value => $waiting)<flux:select.option :value="$value">{{ \Carbon\Carbon::parse($value.'-01')->format('F Y') }} ({{ $waiting }})</flux:select.option>@endforeach
            </flux:select>
        @endif
        {{-- Texts waiting in other months are said, not only hidden in the list (the dashboard counted them). --}}
        @php($elsewhere = $month !== '' ? array_sum(array_diff_key($months, [$month => 0])) : 0)
        @if ($elsewhere > 0)
            <flux:text class="pb-2 text-amber-700">{{ $elsewhere }} more waiting in other months: choose them under Bill month.</flux:text>
        @endif
        @if ($zones !== [])
            <flux:select wire:model.live="zone" label="Zone" class="w-44">
                <flux:select.option value="">All zones</flux:select.option>
                @foreach ($zones as $option)<flux:select.option :value="$option">{{ $option }}</flux:select.option>@endforeach
            </flux:select>
        @endif
        <div class="flex gap-1 rounded-lg border border-zinc-200 bg-white p-1" role="group" aria-label="Show">
            <button type="button" wire:click="$set('flagged', false)" aria-pressed="{{ ! $flagged ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1.5 text-sm font-medium', 'bg-teal-700 text-white' => ! $flagged, 'text-zinc-600 hover:bg-zinc-100' => $flagged])>All <span class="opacity-75">{{ $inView }}</span></button>
            <button type="button" wire:click="$set('flagged', true)" aria-pressed="{{ $flagged ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1.5 text-sm font-medium', 'bg-teal-700 text-white' => $flagged, 'text-zinc-600 hover:bg-zinc-100' => ! $flagged])>Check these first <span class="opacity-75">{{ $inView - $normal }}</span></button>
        </div>
    </div>

    @if ($total === 0)
        <div class="rounded-xl border border-green-300 bg-green-50 px-4 py-6 text-center text-sm font-medium text-green-900">All done: no bill texts are waiting for approval.</div>
    @else
        @if (count($selected) > 0)
            <div class="flex flex-wrap items-center gap-2 rounded-lg border border-zinc-200 bg-zinc-50 p-2 text-sm">
                <span class="font-medium">{{ count($selected) }} ticked</span>
                <flux:button size="sm" variant="primary" wire:click="confirmSend('selected')">Send ticked</flux:button>
                <flux:button size="sm" variant="ghost" wire:click="$set('selected', [])">Clear</flux:button>
            </div>
        @endif
        <flux:error name="selected" />

        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Bill texts waiting for approval</caption>
                <thead>
                    <tr>
                        <th scope="col" class="w-10"><button type="button" class="text-xs font-medium text-teal-700 hover:underline" wire:click="selectPage({{ json_encode($texts->pluck('id')->all()) }})">All</button></th>
                        <th scope="col">Customer</th>
                        <th scope="col">Reading</th>
                        <th scope="col" class="text-right">Used</th>
                        <th scope="col" class="text-right">Bill</th>
                        <th scope="col">Check</th>
                        <th scope="col"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($texts as $text)
                        <tr wire:key="bill-text-{{ $text->id }}" @class(['bg-amber-50/60' => $text->warning])>
                            <td><input type="checkbox" class="size-4 rounded border-zinc-300" wire:model.live="selected" value="{{ $text->id }}" aria-label="Tick {{ $text->customer_name }}"></td>
                            {{-- (Customer and reading wrap too: with them on one line each, Send and the menu were off-screen at 1440px.) --}}
                            <td data-label="Customer" class="min-w-44 !whitespace-normal">
                                <a class="font-medium text-zinc-900 hover:underline" href="{{ route('admin.billing.accounts.show', $text->customer_id) }}" wire:navigate>{{ $text->customer_name }}</a>
                                <span class="block text-xs text-zinc-500">{{ $text->customer_number }} · {{ $text->connection_number }}@if ($text->zone) · {{ $text->zone }}@endif</span>
                            </td>
                            <td data-label="Reading" class="min-w-40 !whitespace-normal">
                                {{ Decimal::format((string) $text->previous_reading, 2) }} → <strong>{{ Decimal::format((string) $text->current_reading, 2) }}</strong>
                                <span class="block text-xs text-zinc-500">Meter {{ $text->meter_number }} · {{ \Carbon\Carbon::parse($text->reading_date)->format('j M') }}@if ($text->read_by) · {{ $text->read_by }}@endif</span>
                                @if ($text->photo_path)<a class="text-xs text-teal-700 underline" href="{{ route('readings.photo', $text->reading_id) }}" target="_blank">Photo</a>@endif
                            </td>
                            <td data-label="Used" class="whitespace-nowrap text-right">
                                <strong>{{ Decimal::format((string) $text->consumption, 1) }} m³</strong>
                                <span class="block text-xs text-zinc-500">{{ $text->usual !== null ? 'usually '.Decimal::format((string) $text->usual, 1) : 'no history' }}</span>
                            </td>
                            <td data-label="Bill" class="whitespace-nowrap text-right"><x-ui.money :amount="(string) $text->total_charges" /><span class="block text-xs text-zinc-500">{{ \Carbon\Carbon::parse($text->billing_period)->format('M Y') }}</span></td>
                            {{-- (Wraps: one long check kept the row's Send and menu off-screen at desktop width.) --}}
                            <td data-label="Check" class="min-w-56 max-w-80 !whitespace-normal">
                                @if ($text->warning)
                                    <span class="text-xs font-medium text-amber-800">{{ $text->warning }}</span>
                                @else
                                    <span class="text-xs text-green-700">Looks right</span>
                                @endif
                                <details class="mt-1 text-xs">
                                    <summary class="cursor-pointer text-teal-700">Text{{ $text->edited_at ? ' (edited)' : '' }}</summary>
                                    @if ($text->error)<p class="mt-1 text-xs font-medium text-amber-800">{{ $text->error }}</p>@endif
                                    <p class="mt-1 max-w-md whitespace-pre-line rounded bg-zinc-50 p-2 text-zinc-700">{{ $text->body }}</p>
                                </details>
                            </td>
                            <td class="ba-table-actions whitespace-nowrap text-right">
                                <flux:button size="sm" variant="primary" wire:click="sendOne({{ $text->id }})" :wire:confirm="$text->warning ? 'Send this text although: '.$text->warning : null">Send</flux:button>
                                <flux:dropdown align="end">
                                    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="More for {{ $text->customer_name }}" />
                                    <flux:menu>
                                        <flux:menu.item icon="pencil-square" :href="route('admin.readings.corrections', ['search' => '#'.$text->reading_id])" wire:navigate>Correct the reading</flux:menu.item>
                                        <flux:menu.item icon="chat-bubble-left-ellipsis" wire:click="edit({{ $text->id }})">Edit the text</flux:menu.item>
                                        <flux:menu.item icon="x-mark" wire:click="skip({{ $text->id }})" wire:confirm="Don't text {{ $text->customer_name }} about this bill? It cannot be sent from here afterwards.">Don't send</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-6 text-center text-zinc-500">{{ $flagged ? 'Nothing here looks wrong.' : 'No texts match.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
            @if ($texts->hasPages())<div class="p-3">{{ $texts->links() }}</div>@endif
        </div>
    @endif

    <flux:modal name="confirm-send-bill-texts" class="w-full max-w-md">
        <div class="space-y-4">
            <flux:heading size="lg">Send {{ number_format(count($sendIds)) }} bill {{ Str::plural('text', count($sendIds)) }}?</flux:heading>
            <flux:text>
                @if ($sending === 'normal')
                    Only the texts whose reading looks normal. Those marked to check stay here.
                @elseif ($sending === 'all')
                    Every text in this list, including {{ $inView - $normal }} marked to check because the reading looks wrong. Check those first: a misread sent now has to be corrected with a second text.
                @else
                    The texts you ticked.
                @endif
                Each shows the account as it stands when sent. Out-of-date texts are skipped, not sent: a bill with a later bill after it, past its due date, or issued more than {{ \App\Sms\Messenger::BILL_TEXT_MAX_AGE_DAYS }} days ago.
            </flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Go back</flux:button></flux:modal.close>
                <flux:button variant="primary" wire:click="send">Send</flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="edit-bill-text" class="w-full max-w-lg">
        <form wire:submit="saveEdit" class="space-y-4">
            <flux:heading size="lg">Edit bill text</flux:heading>
            <flux:text>An edited text is sent exactly as written. To fix a wrong reading, correct the reading instead: the bill and an unedited text update themselves.</flux:text>
            <flux:textarea wire:model.live.debounce.300ms="editBody" rows="7" label="Text" />
            {{-- Counted as it will be sent (plain characters), so the cost shows before saving, not only on refusal. --}}
            {{-- (One-line @php only: this file uses that form, and a block @php here swallowed the template up to it.) --}}
            @php($editPlain = \App\Sms\Messenger::plain($editBody, false))
            @php($editParts = \App\Sms\MessageTemplate::parts($editPlain))
            <flux:text class="text-xs" aria-live="polite">
                <span @class(['font-medium text-red-600' => mb_strlen($editPlain) > \App\Sms\Messenger::MAX_LENGTH || $editParts > \App\Sms\Messenger::MAX_PARTS])>{{ number_format(mb_strlen($editPlain)) }} characters, {{ $editParts }} SMS {{ Str::plural('part', $editParts) }}</span>
                (at most {{ \App\Sms\Messenger::MAX_PARTS }}).
            </flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Save text</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
