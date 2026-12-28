<?php

use App\Jobs\SendInterruptionNotice;
use App\Models\ServiceInterruption;
use Flux\Flux;
use Illuminate\Support\Str;
use App\Models\Zone;
use App\Services\InterruptionService;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Interruptions')] class extends Component
{
    use WithPagination;

    public bool $showForm = false;

    public string $kind = 'UNPLANNED';

    public string $cause = '';

    /** @var array<int, string> zone names ticked (from the browser, so not necessarily a list) */
    public array $zones = [];

    public bool $wholeNetwork = false;

    public string $startsAt = '';

    public string $expectedEnd = '';

    public bool $notify = true;

    public ?int $endingId = null;

    public string $endedAt = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function startNew(): void
    {
        $this->resetValidation();
        $this->reset('cause', 'zones', 'wholeNetwork', 'expectedEnd');
        $this->kind = 'UNPLANNED';
        $this->notify = true;
        $this->startsAt = now(BusinessDate::timezone())->format('Y-m-d\TH:i');
        $this->showForm = true;
    }

    /** Check the form, then show who loses water and how many customers will be texted before logging it. */
    public function review(): void
    {
        $this->validateForm();
        $this->recipients = $this->notify ? SendInterruptionNotice::recipients($this->wholeNetwork ? [] : array_values($this->zones))->count() : 0;
        Flux::modal('confirm-interruption')->show();
    }

    private function validateForm(): void
    {
        $this->validate([
            'startsAt' => ['required', 'date'], 'expectedEnd' => ['nullable', 'date'],
            'zones' => [$this->wholeNetwork ? 'nullable' : 'required', 'array'],
        ], ['zones.required' => 'Choose the zones affected, or tick the whole network.'], ['startsAt' => 'start time', 'expectedEnd' => 'expected end']);
    }

    /** Customers the notice will text, counted when the form is reviewed. */
    public int $recipients = 0;

    public function announce(InterruptionService $service): void
    {
        $this->validateForm();
        $tz = BusinessDate::timezone();
        $service->announce($this->kind, $this->cause, $this->wholeNetwork ? [] : array_values($this->zones),
            CarbonImmutable::parse($this->startsAt, $tz), $this->expectedEnd !== '' ? CarbonImmutable::parse($this->expectedEnd, $tz) : null,
            $this->notify, Auth::user(), $this->wholeNetwork);
        Flux::modal('confirm-interruption')->close();
        $this->showForm = false;
        // Said plainly when texts are held (customers were thought warned while sending was paused).
        $hold = \App\Sms\SendingControls::holdReason();
        // Interruption notices switched off in Settings: nobody is texted (it said they were).
        if ($this->notify && ! config('sms.send.interruption_notice', true)) {
            $hold = 'Held: interruption notices are switched off in Settings.';
        }
        $this->dispatch('toast', message: ! $this->notify ? 'Interruption logged.' : ($hold === null
            ? 'Interruption logged. '.number_format($this->recipients).' affected '.Str::plural('customer', $this->recipients).' '.($this->recipients === 1 ? 'is' : 'are').' being texted.'
            : 'Interruption logged, but texts are not going out: '.lcfirst(Str::after($hold, 'Held: ')).' Once that changes, use Send paused texts on Messages.'), type: $hold === null || ! $this->notify ? 'success' : 'warning');
    }

    public function startEnd(int $id): void
    {
        $this->endingId = $id;
        $this->endedAt = now(BusinessDate::timezone())->format('Y-m-d\TH:i');
    }

    public ?int $callingOffId = null;

    public function reviewCallOff(int $id): void
    {
        $this->resetValidation();
        $this->callingOffId = $id;
        Flux::modal('confirm-call-off')->show();
    }

    public function callOff(InterruptionService $service): void
    {
        $interruption = $service->callOff(ServiceInterruption::query()->findOrFail($this->callingOffId), Auth::user());
        Flux::modal('confirm-call-off')->close();
        $this->callingOffId = null;
        $this->dispatch('toast', message: 'Planned work called off.'.($interruption->notify ? ' Customers who were told are being texted.' : ''), type: 'success');
    }

    /** Customers the restored notice will text, counted when the restore is reviewed. */
    public int $restoreRecipients = 0;

    /** Check the time, then say who will be texted before supply is marked restored. */
    public function reviewEnd(): void
    {
        $this->validate(['endedAt' => ['required', 'date']]);
        $interruption = ServiceInterruption::query()->findOrFail($this->endingId);
        $this->restoreRecipients = $interruption->notify ? SendInterruptionNotice::recipients($interruption->zones ?? [])->count() : 0;
        Flux::modal('confirm-restored')->show();
    }

    public function end(InterruptionService $service): void
    {
        $this->validate(['endedAt' => ['required', 'date']]);
        $service->end(ServiceInterruption::query()->findOrFail($this->endingId), CarbonImmutable::parse($this->endedAt, BusinessDate::timezone()), Auth::user());
        Flux::modal('confirm-restored')->close();
        $this->endingId = null;
        $this->dispatch('toast', message: 'Supply restored.', type: 'success');
    }

    /** @return array<string, mixed> */
    public function with(InterruptionService $service): array
    {
        $since = now()->subMonths(12);
        $past = \App\Support\Paging::within($this, fn () => ServiceInterruption::query()->whereNotNull('ended_at')->latest('starts_at')->paginate(15));
        // Hours without water in the last twelve months, by zone (whole-network outages count for every zone).
        $hours = [];
        foreach (ServiceInterruption::query()->whereNull('called_off_at')->where('starts_at', '>=', \App\Support\BusinessDate::instant($since))->get() as $interruption) {
            foreach ($interruption->zones === [] ? ['Whole network'] : $interruption->zones as $zone) {
                $hours[$zone] = ($hours[$zone] ?? 0) + $interruption->hours();
            }
        }
        arsort($hours);

        return ['unresolved' => $service->unresolved(), 'past' => $past, 'zoneOptions' => Zone::names(), 'hours' => $hours, 'tz' => BusinessDate::timezone()];
    }
};

?>

<div class="space-y-8">
    <x-ui.page-header title="Interruptions" description="Planned maintenance and outages. Customers in the affected zones are texted when you log one and when supply is back.">
        <x-slot:actions>
            <flux:button variant="primary" icon="plus" wire:click="startNew">Log interruption</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($showForm)
        <form wire:submit="review" class="ba-card max-w-3xl space-y-4 p-5">
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select wire:model="kind" label="Kind">
                    <flux:select.option value="UNPLANNED">Unplanned (burst, power cut)</flux:select.option>
                    <flux:select.option value="PLANNED">Planned maintenance</flux:select.option>
                </flux:select>
                <flux:input wire:model="cause" label="Cause (used in the text)" placeholder="e.g. repairs to the main line" />
                <flux:input wire:model="startsAt" type="datetime-local" label="Starts" />
                <flux:input wire:model="expectedEnd" type="datetime-local" label="Expected back (optional)" />
            </div>
            {{-- (Cause, start and expected end show their errors under their own fields.) --}}
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">Zones affected</legend>
                <flux:checkbox wire:model.live="wholeNetwork" label="The whole network" />
                @unless ($wholeNetwork)
                    <div class="grid gap-1 sm:grid-cols-3">
                        @foreach ($zoneOptions as $option)
                            {{-- Plain boxes: each Flux checkbox repeated the zones error under itself. --}}
                            <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-md px-1 text-sm hover:bg-surface-subtle"><input type="checkbox" wire:model="zones" value="{{ $option }}" class="size-5 rounded border-zinc-300 text-accent"> {{ $option }}</label>
                        @endforeach
                    </div>
                @endunless
                <flux:error name="zones" />
            </fieldset>
            <flux:checkbox wire:model="notify" label="Text the affected customers now, and again when supply is restored" />
            <div class="flex gap-2">
                <flux:button type="submit" variant="primary">Log interruption</flux:button>
                <flux:button variant="ghost" wire:click="$set('showForm', false)">Cancel</flux:button>
            </div>
        </form>
        <x-ui.confirm name="confirm-interruption" title="Log this interruption?" action="announce" confirmLabel="{{ $notify ? 'Log and text '.number_format($recipients).' '.Str::plural('customer', $recipients) : 'Log interruption' }}">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                <dt class="text-zinc-500">Where</dt><dd>{{ $wholeNetwork ? 'The whole network' : implode(', ', $zones) }}</dd>
                <dt class="text-zinc-500">From</dt><dd>{{ $startsAt !== '' ? \Carbon\CarbonImmutable::parse($startsAt)->format('j M Y, H:i') : '' }}{{ $expectedEnd !== '' ? ' until about '.\Carbon\CarbonImmutable::parse($expectedEnd)->format('j M, H:i') : '' }}</dd>
                <dt class="text-zinc-500">Cause</dt><dd>{{ $cause !== '' ? $cause : '—' }}</dd>
            </dl>
            @if ($notify)
                <p class="font-medium text-amber-800">{{ number_format($recipients) }} {{ Str::plural('customer', $recipients) }} will be texted now, and again when supply is restored.</p>
            @else
                <p>No texts will be sent.</p>
            @endif
        </x-ui.confirm>
    @endif

    <section class="space-y-3" aria-labelledby="current-heading">
        <flux:heading level="2" id="current-heading" size="lg">Current and upcoming</flux:heading>
        @forelse ($unresolved as $interruption)
            {{-- Water off now is red (act now); a planned one not yet started is amber. --}}
            <x-ui.notice :variant="$interruption->hasStarted() ? 'error' : 'warning'" wire:key="int-{{ $interruption->id }}">
                        <p class="font-semibold">{{ $interruption->hasStarted() ? 'No water' : 'Planned' }}: {{ $interruption->zonesLabel() }}</p>
                        <p>{{ ucfirst($interruption->cause) }} · from {{ $interruption->starts_at->timezone($tz)->format('j M, H:i') }}@if ($interruption->expected_end_at), expected back {{ $interruption->expected_end_at->timezone($tz)->format('j M, H:i') }}@endif</p>
                        <p class="text-xs">{{ $interruption->notify ? ($interruption->notice_sent_at ? 'Customers texted '.$interruption->notice_sent_at->timezone($tz)->format('j M, H:i') : 'Texts being sent') : 'No texts' }}</p>
                <x-slot:actions>
                    @if ($endingId === $interruption->id)
                        <form wire:submit="reviewEnd" class="flex flex-wrap items-end gap-2">
                            <flux:input wire:model="endedAt" type="datetime-local" label="Restored at" size="sm" />
                            <flux:button size="sm" type="submit" variant="primary">{{ $interruption->notify ? 'Confirm and text customers' : 'Confirm' }}</flux:button>
                        </form>
                        <x-ui.confirm name="confirm-restored" title="Mark supply restored?" action="end" confirmLabel="{{ $interruption->notify ? 'Restore and text '.number_format($restoreRecipients).' '.Str::plural('customer', $restoreRecipients) : 'Mark restored' }}">
                            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                                <dt class="text-zinc-500">Where</dt><dd>{{ $interruption->zonesLabel() }}</dd>
                                <dt class="text-zinc-500">Restored at</dt><dd>{{ $endedAt !== '' ? \Carbon\CarbonImmutable::parse($endedAt)->format('j M Y, H:i') : '—' }}</dd>
                            </dl>
                            @if ($interruption->notify)
                                <p class="font-medium text-amber-800">{{ number_format($restoreRecipients) }} {{ Str::plural('customer', $restoreRecipients) }} will be texted that supply is back.</p>
                            @else
                                <p>No texts will be sent.</p>
                            @endif
                        </x-ui.confirm>
                    @else
                        @if ($interruption->hasStarted())
                            <flux:button size="sm" wire:click="startEnd({{ $interruption->id }})">Supply restored</flux:button>
                        @else
                            <flux:button size="sm" wire:click="reviewCallOff({{ $interruption->id }})">Call off</flux:button>
                        @endif
                    @endif
                </x-slot:actions>
            </x-ui.notice>
        @empty
            <x-ui.empty title="No interruptions right now">Use Log interruption when a zone loses water or maintenance is planned.</x-ui.empty>
        @endforelse
    </section>

    <x-ui.confirm name="confirm-call-off" title="Call off this planned work?" action="callOff" confirmLabel="Call off">
        <p>The water stays on. Customers who were told about it get this text: "The planned water interruption will not go ahead."</p>
    </x-ui.confirm>

    @if ($hours !== [])
        <section class="space-y-2" aria-labelledby="hours-heading">
            <flux:heading level="2" id="hours-heading" size="lg">Hours without water, last 12 months</flux:heading>
            <div class="max-w-md overflow-hidden rounded-xl border bg-white">
                <table class="ba-table w-full text-sm">
                    <tbody>
                        @foreach ($hours as $zone => $total)
                            <tr><td>{{ $zone }}</td><td class="text-right tabular-nums">{{ number_format($total, 1) }} h</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="space-y-2" aria-labelledby="past-heading">
        <flux:heading level="2" id="past-heading" size="lg">Past interruptions</flux:heading>
        <div class="ba-tablewrap rounded-xl border border-line bg-white">
            <table class="ba-table ba-table-stack">
                <caption class="sr-only">Past interruptions</caption>
                <thead><tr><th scope="col">When</th><th scope="col">Zones</th><th scope="col">Cause</th><th scope="col" class="text-right">Hours</th></tr></thead>
                <tbody>
                    @forelse ($past as $interruption)
                        <tr>
                            <td data-label="When">{{ $interruption->starts_at->timezone($tz)->format('j M Y, H:i') }}</td>
                            <td data-label="Zones">{{ $interruption->zonesLabel() }}</td>
                            <td data-label="Cause">{{ $interruption->kind === 'PLANNED' ? 'Planned: ' : '' }}{{ $interruption->cause }}</td>
                            <td data-label="Hours" class="text-right tabular-nums">{{ $interruption->called_off_at ? 'Called off' : number_format($interruption->hours(), 1) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4"><x-ui.empty title="No past interruptions">Interruptions appear here once supply is restored.</x-ui.empty></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $past->links() }}
    </section>
</div>
