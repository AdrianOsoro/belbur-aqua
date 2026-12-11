<?php

use App\Models\CollectionHold;
use App\Models\Customer;
use App\Models\PaymentArrangement;
use App\Services\AccountService;
use App\Services\CollectionAgreementService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * A customer's payment plan or collections hold: shown on their page, agreed or ended from here. Opened
 * from the page's More menu with the open-collections event.
 */
new class extends Component
{
    #[Locked]
    public int $customerId;

    public string $planTotal = '';

    public string $planCount = '3';

    public string $planFrequency = 'MONTHLY';

    public string $planFirstDue = '';

    public string $planNotes = '';

    public bool $planNotify = true;

    /** A promise to pay by one date: a one-instalment plan, with its own wording. */
    public bool $promise = false;

    public string $holdUntil = '';

    public string $holdReason = '';

    public string $endReason = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    #[On('open-collections')]
    public function open(string $what): void
    {
        $this->resetValidation();
        if ($what === 'hold') {
            $this->holdUntil = BusinessDate::today()->addDays(14)->toDateString();
            $this->holdReason = '';
            Flux::modal('collections-hold')->show();

            return;
        }
        $balance = app(AccountService::class)->accountBalance(Customer::query()->findOrFail($this->customerId));
        $this->planTotal = Decimal::compare($balance, '0') > 0 ? $balance : '';
        $this->planFirstDue = BusinessDate::today()->addDays(7)->toDateString();
        $this->planNotes = '';
        // A promise to pay is a plan of one instalment: reminders and the disconnection list wait until its date
        // (and the grace days), it closes by itself once the money comes in, and a missed one comes back to the
        // admin as a broken plan on the Today list.
        $this->promise = $what === 'promise';
        $this->planCount = $this->promise ? '1' : '3';
        Flux::modal('collections-plan')->show();
    }

    public function createPlan(CollectionAgreementService $service): void
    {
        $this->validate([
            'planTotal' => ['required', 'numeric', 'gt:0'],
            'planCount' => ['required', 'integer', 'min:1', 'max:'.CollectionAgreementService::MAX_INSTALMENTS],
            'planFrequency' => ['required', 'in:WEEKLY,FORTNIGHTLY,MONTHLY'],
            'planFirstDue' => ['required', 'date'],
            'planNotes' => ['nullable', 'string', 'max:1000'],
        ]);
        $service->createPlan(Customer::query()->findOrFail($this->customerId), (string) $this->planTotal, (int) $this->planCount,
            Carbon::parse($this->planFirstDue), $this->planFrequency, Auth::user(), $this->planNotes, $this->planNotify);
        Flux::modal('collections-plan')->close();
        $this->dispatch('toast', message: $this->promise
            ? 'Promise recorded. Reminders and disconnection wait until '.Carbon::parse($this->planFirstDue)->format('j M').'; it closes by itself when they pay, and comes back to you if they do not.'
            : 'Payment plan agreed. Reminders and disconnection are paused while it is kept.', type: 'success');
        $this->dispatch('account-adjustment-recorded');
    }

    public function cancelPlan(int $planId, CollectionAgreementService $service): void
    {
        $plan = PaymentArrangement::query()->where('customer_id', $this->customerId)->findOrFail($planId);
        try {
            $service->cancelPlan($plan, Auth::user(), $this->endReason);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Ended by another administrator meanwhile: the dialog had nothing left to show the refusal in.
            if ($plan->fresh()?->status !== PaymentArrangement::ACTIVE) {
                $this->reset('endReason');
                Flux::modal('collections-end-plan')->close();
                $this->dispatch('toast', message: 'This plan was already ended (perhaps by another administrator): nothing changed.', type: 'error');
                $this->dispatch('account-adjustment-recorded');

                return;
            }
            throw $e;
        }
        $this->reset('endReason');
        Flux::modal('collections-end-plan')->close();
        $this->dispatch('toast', message: 'Payment plan ended. Collections resume for this customer.', type: 'success');
        $this->dispatch('account-adjustment-recorded');
    }

    /** The hold the page showed when it was last drawn (none: null). */
    #[\Livewire\Attributes\Locked]
    public ?int $seenHoldId = null;

    public function rendering(): void
    {
        $this->seenHoldId = app(CollectionAgreementService::class)->activeHolds()->where('customer_id', $this->customerId)->latest('id')->value('id');
    }

    public function createHold(CollectionAgreementService $service): void
    {
        $this->validate(['holdUntil' => ['required', 'date'], 'holdReason' => ['required', 'string', 'max:500']]);
        $service->hold(Customer::query()->findOrFail($this->customerId), Carbon::parse($this->holdUntil), $this->holdReason, Auth::user(), $this->seenHoldId);
        Flux::modal('collections-hold')->close();
        $this->dispatch('toast', type: 'success', message: 'Collections paused until '.Carbon::parse($this->holdUntil)->format('j M Y').'.');
        $this->dispatch('account-adjustment-recorded');
    }

    /** The hold waiting for the lift confirmation. */
    #[Locked]
    public ?int $liftingHoldId = null;

    public function askReleaseHold(int $holdId): void
    {
        CollectionHold::query()->where('customer_id', $this->customerId)->findOrFail($holdId);
        $this->liftingHoldId = $holdId;
        Flux::modal('collections-lift-hold')->show();
    }

    public function confirmReleaseHold(CollectionAgreementService $service): void
    {
        if ($this->liftingHoldId !== null) {
            $this->releaseHold($this->liftingHoldId, $service);
        }
        $this->liftingHoldId = null;
        Flux::modal('collections-lift-hold')->close();
    }

    public function releaseHold(int $holdId, CollectionAgreementService $service): void
    {
        $lifted = $service->releaseHold(CollectionHold::query()->where('customer_id', $this->customerId)->findOrFail($holdId), Auth::user());
        $this->dispatch('toast', message: $lifted ? 'Hold lifted. Collections resume for this customer.' : 'This hold had already ended (perhaps lifted by another administrator): nothing changed.',
            type: $lifted ? 'success' : 'error');
        $this->dispatch('account-adjustment-recorded');
    }

    #[On('account-adjustment-recorded')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function with(CollectionAgreementService $service): array
    {
        $plan = PaymentArrangement::query()->with('instalments')->where('customer_id', $this->customerId)
            ->where('status', PaymentArrangement::ACTIVE)->first();
        $lastPlan = $plan ? null : PaymentArrangement::query()->where('customer_id', $this->customerId)->latest('id')->first();

        return [
            'plan' => $plan,
            'progress' => $plan ? $service->progress($plan) : null,
            'lastPlan' => $lastPlan,
            'hold' => $hold = $service->activeHolds()->where('customer_id', $this->customerId)->latest('id')->first(),
            'preview' => $this->preview(),
        ];
    }

    /** @return list<array{due: string, amount: string}> */
    private function preview(): array
    {
        $count = (int) $this->planCount;
        if (! is_numeric($this->planTotal) || $count < 1 || $count > CollectionAgreementService::MAX_INSTALMENTS || $this->planFirstDue === '') {
            return [];
        }
        try {
            $first = Carbon::parse($this->planFirstDue);
            $total = Decimal::nonNegative((string) $this->planTotal, 2);
        } catch (\Throwable) {
            return [];
        }
        $each = Decimal::normalize(bcdiv($total, (string) $count, 2));
        $rows = [];
        $remaining = $total;
        for ($i = 0; $i < $count; $i++) {
            $amount = $i === $count - 1 ? $remaining : $each;
            $remaining = Decimal::subtract($remaining, $amount);
            $due = match ($this->planFrequency) { 'WEEKLY' => $first->copy()->addWeeks($i), 'FORTNIGHTLY' => $first->copy()->addWeeks($i * 2), default => $first->copy()->addMonthsNoOverflow($i) };
            $rows[] = ['due' => $due->format('j M Y'), 'amount' => $amount];
        }

        return $rows;
    }
};

?>

<div>
    @if ($plan || $hold || ($lastPlan && $lastPlan->status === 'BROKEN' && $lastPlan->ended_at?->gt(now()->subDays(30))))
        <section class="ba-card space-y-3 p-4" aria-labelledby="collections-heading">
            <h3 id="collections-heading" class="text-sm font-semibold text-zinc-900">Collections</h3>

            @if ($plan)
                <div class="space-y-2 text-sm">
                    <div class="flex items-center justify-between">
                        <span class="font-medium">Payment plan</span>
                        <span @class(['rounded px-2 py-0.5 text-xs font-medium', 'bg-green-50 text-green-800' => $progress['onTrack'], 'bg-amber-50 text-amber-800' => ! $progress['onTrack']])>{{ $progress['onTrack'] ? 'On track' : 'Behind' }}</span>
                    </div>
                    <p class="text-zinc-600"><x-ui.money :amount="(string) $plan->total_amount" /> in {{ $plan->instalments->count() }} instalments, agreed {{ $plan->created_at->timezone(BusinessDate::timezone())->format('j M Y') }}. New bills are paid as usual on top.</p>
                    @php($pct = Decimal::compare($progress['required'], '0') > 0 ? min(100, (int) round(((float) $progress['paid'] / (float) $progress['required']) * 100)) : 0)
                    <div class="h-2 overflow-hidden rounded bg-surface-muted" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Plan paid"><div class="h-2 bg-accent" style="width: {{ $pct }}%"></div></div>
                    <p class="text-xs text-zinc-500">Paid <x-ui.money :amount="$progress['paid']" /> of <x-ui.money :amount="$progress['required']" /> (plan plus new bills).
                        @if ($progress['nextDue']) Next: <x-ui.money :amount="(string) $progress['nextDue']->amount" /> by {{ $progress['nextDue']->due_date->format('j M Y') }}. @endif
                        @if (! $progress['onTrack']) <span class="text-amber-800"><x-ui.money :amount="$progress['shortfall']" /> behind; it breaks at the next daily review unless paid.</span> @endif
                    </p>
                    <details class="text-xs">
                        <summary class="ba-tap cursor-pointer text-accent">Instalments</summary>
                        <ul class="mt-1 space-y-0.5">
                            @foreach ($plan->instalments as $instalment)
                                <li class="flex justify-between"><span>{{ $instalment->due_date->format('j M Y') }}</span><x-ui.money :amount="(string) $instalment->amount" /></li>
                            @endforeach
                        </ul>
                    </details>
                    <flux:modal.trigger name="collections-end-plan"><button type="button" class="ba-tap text-xs font-medium text-red-700 hover:underline">End plan</button></flux:modal.trigger>
                </div>
            @elseif ($lastPlan && $lastPlan->status === 'BROKEN')
                <p class="text-sm text-amber-800">The payment plan broke on {{ $lastPlan->ended_at->timezone(BusinessDate::timezone())->format('j M Y') }} ({{ $lastPlan->end_reason }}). Normal collections apply again.</p>
            @endif

            @if ($hold)
                <div class="space-y-1 text-sm">
                    <p><span class="font-medium">On hold until {{ $hold->until->format('j M Y') }}</span>: {{ $hold->reason }}</p>
                    <button type="button" class="ba-tap text-xs font-medium text-accent hover:underline" wire:click="askReleaseHold({{ $hold->id }})">Lift hold now</button>
                </div>
            @endif
        </section>
    @endif

    <flux:modal name="collections-plan" class="w-full max-w-lg">
        <form wire:submit="createPlan" class="space-y-4">
            @if ($promise)
                <flux:heading level="2" size="lg">Promise to pay</flux:heading>
                <flux:text>Until the date (and {{ CollectionAgreementService::GRACE_DAYS }} grace days) they get no overdue reminders and are not listed for disconnection. When the money comes in the promise closes by itself; if it does not, it shows on the Today list for a call and collections resume.</flux:text>
                {{-- Keyed apart from the plan's fields: unkeyed, the page reused the plan's Instalments box as "Pay by",
                     and the date showed empty. --}}
                <div class="grid gap-3 sm:grid-cols-2" wire:key="promise-fields">
                    <flux:input wire:model.live.debounce.400ms="planTotal" type="number" step="0.01" label="Amount promised (KES)" />
                    <flux:input wire:model.live="planFirstDue" type="date" label="Pay by" />
                </div>
            @else
            <flux:heading level="2" size="lg">Agree a payment plan</flux:heading>
            <flux:text>While the customer keeps to the plan they get no overdue reminders and are not listed for disconnection. New bills must still be paid on top. A missed instalment ends the plan.</flux:text>
            <div class="grid gap-3 sm:grid-cols-2" wire:key="plan-fields">
                <flux:input wire:model.live.debounce.400ms="planTotal" type="number" step="0.01" label="Amount the plan clears (KES)" />
                <flux:input wire:model.live="planCount" type="number" min="1" max="{{ CollectionAgreementService::MAX_INSTALMENTS }}" label="Instalments" />
                <flux:select wire:model.live="planFrequency" label="Every">
                    <flux:select.option value="WEEKLY">Week</flux:select.option>
                    <flux:select.option value="FORTNIGHTLY">Two weeks</flux:select.option>
                    <flux:select.option value="MONTHLY">Month</flux:select.option>
                </flux:select>
                <flux:input wire:model.live="planFirstDue" type="date" label="First instalment due" />
            </div>
            @endif
            @if ($preview !== [] && ! $promise)
                <div class="max-h-40 overflow-y-auto rounded-lg border text-sm">
                    @foreach ($preview as $row)
                        <div class="flex justify-between border-b px-3 py-1 last:border-0"><span>{{ $row['due'] }}</span><x-ui.money :amount="$row['amount']" /></div>
                    @endforeach
                </div>
            @endif
            <flux:input wire:model="planNotes" label="Notes (optional)" placeholder="e.g. Agreed by phone; pays after salary" />
            <flux:checkbox wire:model="planNotify" :label="$promise ? 'Text the customer the promise' : 'Text the customer the plan'" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $promise ? 'Record promise' : 'Agree plan' }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="collections-end-plan" class="w-full max-w-md">
        @if ($plan)
            <form wire:submit="cancelPlan({{ $plan->id }})" class="space-y-4">
                <flux:heading level="2" size="lg">End payment plan</flux:heading>
                <flux:text>The customer returns to normal reminders and the disconnection rule.</flux:text>
                <flux:input wire:model="endReason" label="Reason" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Go back</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="danger">End plan</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <x-ui.confirm name="collections-lift-hold" title="Lift the hold now?" action="confirmReleaseHold" confirmLabel="Lift hold">
        @if ($hold)
            <p>On hold until {{ $hold->until->format('j M Y') }}: {{ $hold->reason }}</p>
        @endif
        <p>Collections resume: reminders, warnings and the field list apply to this customer again.</p>
    </x-ui.confirm>

    <flux:modal name="collections-hold" class="w-full max-w-md">
        <form wire:submit="createHold" class="space-y-4">
            <flux:heading level="2" size="lg">Pause collections</flux:heading>
            <flux:text>No overdue reminders or disconnection listing until the date you choose (at most 90 days). Use it for a disputed bill under investigation or a hardship you have agreed to wait for.</flux:text>
            <flux:input wire:model="holdUntil" type="date" label="Until" />
            <flux:input wire:model="holdReason" label="Reason" placeholder="e.g. Customer disputes October bill; meter being tested" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Pause collections</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
