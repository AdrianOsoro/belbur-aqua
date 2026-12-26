<?php

use App\Jobs\SendSmsCampaign;
use App\Models\SmsCampaign;
use App\Sms\MessageAudience;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('New message')] class extends Component
{
    public string $audience = 'all';

    public string $zone = '';

    public string $minBalance = '1000';

    public string $body = '';

    /** Customers ticked on the Customers page (?customers=1,2,3). */
    #[Url(as: 'customers', except: '')]
    public string $customerIds = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        if ($this->chosen() !== []) {
            $this->audience = MessageAudience::SELECTED;
        }
    }

    /** @return list<int> */
    private function chosen(): array
    {
        return MessageAudience::selectedIds(['customer_ids' => explode(',', $this->customerIds)]);
    }

    /** The message filled in for one real customer in the group, shown on the confirmation. */
    public string $preview = '';

    public function review(MessageAudience $audiences, \App\Services\AccountService $accounts): void
    {
        $this->validate(['body' => self::bodyRules()], ['body.required' => 'Write the message first.']);
        if ($audiences->count($this->audience, $this->options())['recipients'] === 0) {
            throw ValidationException::withMessages(['audience' => 'Nobody in this group can be reached.']);
        }
        $sample = \App\Models\Customer::query()->whereIn('id', $audiences->query($this->audience, $this->options()))
            ->whereNotNull('phone')->orderBy('name')->first();
        $this->preview = $sample === null ? '' : MessageTemplate::render(trim($this->body), $sample, $accounts->accountBalance($sample));
        Flux::modal('confirm-campaign')->show();
    }

    /** @return list<mixed> */
    private static function bodyRules(): array
    {
        return ['required', 'string', 'max:'.Messenger::MAX_LENGTH, new \App\Rules\KnownPlaceholders(MessageTemplate::PLACEHOLDERS),
            // Checked once filled in for the longest name and the real payment details: a text that fits as typed
            // was cut off after the placeholders were replaced.
            function (string $attribute, mixed $value, \Closure $fail): void {
                $longest = MessageTemplate::longest(trim((string) $value));
                $filled = mb_strlen($longest);
                if (is_string($value) && $filled > Messenger::MAX_LENGTH) {
                    $fail('Once the names and payment details are filled in, this message can be '.$filled.' characters, over the '.Messenger::MAX_LENGTH.' limit. Shorten it by '.($filled - Messenger::MAX_LENGTH).'.');

                    return;
                }
                // And in SMS parts: one emoji or special letter makes each part hold 70 characters, and the text
                // was cut off mid-word after its payment details.
                if (is_string($value) && ($parts = MessageTemplate::parts(Messenger::plain($longest, false))) > Messenger::MAX_PARTS) {
                    $fail('Once filled in, this message would take '.$parts.' SMS parts; keep it to '.Messenger::MAX_PARTS.' (remove emoji and special letters, or shorten it).');
                }
            }];
    }

    public function send(MessageAudience $audiences): void
    {
        $actor = Staff::admin(Auth::user());
        $this->validate(['body' => self::bodyRules()]);
        $audiences->count($this->audience, $this->options()); // validates the group
        // The same announcement to the same group just now (two admins with the dialog open): not sent twice.
        $campaign = \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $audiences) {
            \Illuminate\Support\Facades\DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-campaigns'))");
            // (The same group: the same zone or chosen customers, not the same kind of group; a failed send can be repeated.)
            $twin = SmsCampaign::query()->with('author:id,name')->where('body', trim($this->body))->where('audience', $this->audience)
                ->whereRaw('audience_options::jsonb = ?::jsonb', [json_encode($this->options())])->where('status', '!=', 'FAILED')
                ->where('created_at', '>=', now()->subMinutes(30))->latest('id')->first();
            if ($twin !== null) {
                Flux::modal('confirm-campaign')->close();
                $this->dispatch('toast', type: 'warning', message: 'Not sent: the same announcement went to this group at '.$twin->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('H:i')
                    .($twin->author ? ' (sent by '.$twin->author->name.')' : '').'.');

                return null;
            }

            return SmsCampaign::query()->create([
                'body' => trim($this->body), 'audience' => $this->audience, 'audience_options' => $this->options(),
                'audience_label' => $audiences->label($this->audience, $this->options()), 'created_by' => $actor->id,
            ]);
        });
        if ($campaign === null) {
            return;
        }
        SendSmsCampaign::dispatch($campaign->id);
        Flux::modal('confirm-campaign')->close();
        $this->reset('body');
        // Said plainly when texts are held (it read as sent while sending was paused).
        $hold = \App\Sms\SendingControls::holdReason();
        $this->dispatch('toast', type: $hold === null ? 'success' : 'warning', message: $hold === null
            ? 'Announcement queued. It appears under Messages as each text goes out.'
            : 'Announcement queued but not going out yet: '.lcfirst(\Illuminate\Support\Str::after($hold, 'Held: ')).' Once that changes, use Send paused texts on Messages.');
    }

    /** @return array<string, mixed> */
    public function with(MessageAudience $audiences): array
    {
        $count = null;
        $error = null;
        try {
            $count = $audiences->count($this->audience, $this->options());
        } catch (ValidationException $exception) {
            $error = collect($exception->errors())->flatten()->first();
        }
        $sample = trim($this->body);

        return [
            'audiences' => ($chosen = $this->chosen()) === [] ? MessageAudience::AUDIENCES
                : [MessageAudience::SELECTED => 'Customers chosen on the Customers page'] + MessageAudience::AUDIENCES,
            'chosenNames' => $chosen === [] ? collect() : DB::table('customers')->whereIntegerInRaw('id', array_slice($chosen, 0, 6))->orderBy('name')->pluck('name'),
            'chosenCount' => count($chosen),
            'zones' => collect(\App\Models\Zone::names()),
            'count' => $count,
            'countError' => $error,
            'parts' => MessageTemplate::parts($longest = ($sample === '' ? '' : MessageTemplate::longest($sample))),
            // What makes it cost more, as it will be sent (curly quotes and accents are already made plain by then).
            'costly' => MessageTemplate::costlyCharacters($longest),
            'pricePerPart' => is_numeric(config('sms.price_per_part')) ? (string) config('sms.price_per_part') : null,
            'label' => $audiences->label($this->audience, $this->options()),
            'campaigns' => SmsCampaign::query()->with('author:id,name')->latest('id')->limit(10)->get(),
        ];
    }

    /** @return array{zone?: string|null, min_balance?: string|null, customer_ids?: list<int>} */
    private function options(): array
    {
        return match ($this->audience) {
            'zone' => ['zone' => $this->zone],
            'owing' => ['min_balance' => trim($this->minBalance)],
            MessageAudience::SELECTED => ['customer_ids' => $this->chosen()],
            default => [],
        };
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="New message" description="Send an announcement to a group of customers, such as a supply interruption or a payment reminder.">
        <x-slot:actions>
            <flux:button :href="route('admin.messages.index')" wire:navigate>All messages</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <form wire:submit="review" class="space-y-4 rounded-xl border p-5">
        <div class="grid gap-4 md:grid-cols-3">
            {{-- (A labelled select shows its own "audience" error: repeated under the form, it showed twice.) --}}
            <flux:select wire:model.live="audience" label="Send to">
                @foreach ($audiences as $value => $name)<flux:select.option :value="$value">{{ $name }}</flux:select.option>@endforeach
            </flux:select>
            @if ($audience === 'zone')
                <flux:select wire:model.live="zone" label="Zone">
                    <flux:select.option value="">Choose a zone</flux:select.option>
                    @foreach ($zones as $name)<flux:select.option :value="$name">{{ $name }}</flux:select.option>@endforeach
                </flux:select>
            @elseif ($audience === 'owing')
                <flux:input wire:model.live.debounce.400ms="minBalance" label="Owing at least (KES)" inputmode="decimal" />
            @elseif ($audience === 'selected')
                <div class="text-sm text-zinc-600 md:col-span-2 md:pt-7">
                    {{ $chosenNames->join(', ') }}@if ($chosenCount > $chosenNames->count()) and {{ number_format($chosenCount - $chosenNames->count()) }} more @endif
                </div>
            @endif
        </div>
        <flux:text>
            @if ($count)
                <strong>{{ number_format($count['recipients']) }} {{ \Illuminate\Support\Str::plural('customer', $count['recipients']) }}</strong> will receive it.
                @if (($count['second_phones'] ?? 0) > 0) {{ number_format($count['second_phones']) }} of them also get it on their second phone. @endif
                @if ($count['without_phone'] > 0) {{ number_format($count['without_phone']) }} more have no usable mobile number. @endif
                @if (($count['shared_phone'] ?? 0) > 0)
                    {{ number_format($count['shared_phone']) }} {{ $count['shared_phone'] === 1 ? 'shares a phone' : 'share a phone' }} with another of them{{ config('sms.announcements_once_per_phone') ? ': that phone gets it once, unless the message includes their name or balance.' : '.' }}
                @endif
                Customers who stopped announcements are left out.
            @elseif ($countError)
                {{ $countError }}
            @endif
        </flux:text>
        <flux:textarea wire:model.live.debounce.300ms="body" rows="4" label="Message" placeholder="Dear {first_name}, water supply in your area will be off on ..." />
        {{-- The limit shows while typing, not only after pressing send. --}}
        @php $length = mb_strlen(trim($body)); $max = \App\Sms\Messenger::MAX_LENGTH; @endphp
        <flux:text class="text-xs">Placeholders filled in for each customer: {{ implode(', ', \App\Sms\MessageTemplate::PLACEHOLDERS) }}.
            <span @class(['font-medium text-red-700' => $length > $max])>{{ number_format($length) }} of {{ number_format($max) }} characters</span>@if ($length > 0), about {{ $parts }} SMS {{ \Illuminate\Support\Str::plural('part', $parts) }} per customer @endif.</flux:text>
        @if ($length > 0 && $costly['wide'] !== [])
            <flux:text class="text-xs text-amber-800">{{ implode(' ', $costly['wide']) }} {{ count($costly['wide']) === 1 ? 'is' : 'are' }} not in the SMS alphabet: every part then holds 70 characters instead of 160, so the message costs about twice as much. Leave {{ count($costly['wide']) === 1 ? 'it' : 'them' }} out to send it at the normal rate.</flux:text>
        @endif
        @if ($length > 0 && $costly['double'] !== [])
            <flux:text class="text-xs text-zinc-600">{{ implode(' ', $costly['double']) }} {{ count($costly['double']) === 1 ? 'takes' : 'take' }} two places each in an SMS.</flux:text>
        @endif
        @if ($length > 0 && $pricePerPart !== null && $count && $count['recipients'] > 0)
            <flux:text class="text-xs">Costs about <x-ui.money :amount="\App\Support\Decimal::multiply(\App\Support\Decimal::multiply($pricePerPart, (string) $parts), (string) $count['recipients'])" /> to send ({{ $parts }} {{ \Illuminate\Support\Str::plural('part', $parts) }} × {{ number_format($count['recipients']) }} {{ \Illuminate\Support\Str::plural('customer', $count['recipients']) }} × <x-ui.money :amount="$pricePerPart" />).</flux:text>
        @endif
        @if ($length > $max)
            <flux:text class="text-xs text-red-700" role="alert">Too long by {{ number_format($length - $max) }} {{ \Illuminate\Support\Str::plural('character', $length - $max) }}: shorten the message before sending.</flux:text>
        @endif
        <flux:button type="submit" variant="primary" icon="paper-airplane">Review and send</flux:button>
    </form>

    <x-ui.confirm name="confirm-campaign" title="Send this announcement?" action="send" confirmLabel="Send to {{ number_format($count['recipients'] ?? 0) }}">
        <p><strong>{{ $label }}</strong>: {{ number_format($count['recipients'] ?? 0) }} {{ \Illuminate\Support\Str::plural('customer', $count['recipients'] ?? 0) }}, about {{ number_format(($count['recipients'] ?? 0) * $parts) }} SMS {{ \Illuminate\Support\Str::plural('part', ($count['recipients'] ?? 0) * $parts) }} in all.</p>
        @if ($preview !== '')
            <p class="text-xs font-medium text-zinc-500">How it reads for one of them:</p>
            <p class="whitespace-pre-line rounded-lg bg-surface-subtle p-3">{{ $preview }}</p>
        @else
            <p class="whitespace-pre-line rounded-lg bg-surface-subtle p-3">{{ $body }}</p>
        @endif
        <p>Texts cannot be recalled once sent.</p>
    </x-ui.confirm>

    <section class="space-y-3" aria-labelledby="recent-campaigns">
        <flux:heading level="2" id="recent-campaigns" size="lg">Recent announcements</flux:heading>
        <ul class="divide-y rounded-xl border">
            @forelse ($campaigns as $campaign)
                <li wire:key="campaign-{{ $campaign->id }}" class="space-y-1 p-4 text-sm">
                    <div class="text-xs text-zinc-500">{{ $campaign->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} · {{ $campaign->audience_label }} · by {{ $campaign->author?->name }} · {{ $campaign->status === 'SENT' ? number_format($campaign->recipients).' sent' : strtolower($campaign->status) }}</div>
                    <div>{{ $campaign->body }}</div>
                </li>
            @empty
                <li class="p-0"><x-ui.empty title="No announcements yet." class="border-0">Announcements you send appear here.</x-ui.empty></li>
            @endforelse
        </ul>
    </section>
</div>
