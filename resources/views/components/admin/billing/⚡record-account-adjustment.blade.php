<?php

use Illuminate\Auth\Access\AuthorizationException;
use App\Models\Customer;
use App\Services\AccountAdjustmentService;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    #[Locked]
    public string $operationKey;

    #[Locked]
    public int $customerId;

    public string $type = 'DEBIT_ADJUSTMENT';

    public string $amount = '';

    public string $adjustmentDate = '';

    public string $reference = '';

    public string $reason = '';

    /** Ticked to record an adjustment the same as one made for this customer a few minutes ago. */
    public bool $confirmRepeat = false;


    public function mount(): void
    {
        $this->operationKey = (string) Str::uuid();
        $this->adjustmentDate =
            \App\Support\BusinessDate::today()->toDateString();
    }


    /** Validate and open the confirmation step; nothing is written until save(). */
    public function review(): void
    {
        if ($this->validateAdjustment() !== null) {
            Flux::modal('confirm-adjustment')->show();
        }
    }

    /** @return array<string, mixed>|null the validated input, or null when a rule refused it */
    private function validateAdjustment(): ?array
    {
        $validated = $this->validate([
            'type' => [
                'required',
                'in:OPENING_BALANCE,DEBIT_ADJUSTMENT,CREDIT_ADJUSTMENT',
            ],

            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'decimal:0,2', // cents only: 100.005 was rounded quietly
            ],

            'adjustmentDate' => [
                'required',
                'date',
            ],

            'reference' => [
                'nullable',
                'string',
                'max:255',
                // Kept for the statement's Undo and Waive fee links (they mark a credit that cancels one charge).
                'not_regex:/^\s*(UNDO-ADJ-|WAIVE-FEE-|CUTOVER-)/i',
            ],

            'reason' => [
                'required',
                'string',
                'max:1000',
            ],
        ]);


        // One opening balance per customer: a second one doubled the debt the account started with.
        if ($validated['type'] === 'OPENING_BALANCE' && \App\Models\AccountAdjustment::query()->where('customer_id', $this->customerId)->where('type', 'OPENING_BALANCE')->exists()) {
            $this->addError('type', 'This customer already has an opening balance. Use a debit or credit adjustment to change it.');

            return null;
        }

        return $validated;
    }

    public function save(AccountAdjustmentService $service): void
    {
        $validated = $this->validateAdjustment();
        if ($validated === null) {
            Flux::modal('confirm-adjustment')->close();

            return;
        }
        try {
            $customer = Customer::findOrFail($this->customerId);
            $service->record(
                customer: $customer,
                type: $validated['type'],
                amount: (string) $validated['amount'],
                adjustmentDate: Carbon::parse($validated['adjustmentDate']),
                createdBy: Auth::user(),
                reason: $validated['reason'],
                reference: filled($validated['reference'] ?? null) ? $validated['reference'] : null,
                operationKey: $this->operationKey,
                askIfRepeated: ! $this->confirmRepeat,
            );
        } catch (ValidationException|AuthorizationException $e) {
            // The repeat question is answered on the form, so the dialog steps aside for it.
            Flux::modal('confirm-adjustment')->close();
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            Flux::modal('confirm-adjustment')->close();
            $this->addError('amount', 'Unable to record adjustment. Please try again.');
            return;
        }

        Flux::modal('confirm-adjustment')->close();

        $this->operationKey = (string) Str::uuid();


        $this->reset(
            'amount',
            'reference',
            'reason',
            'confirmRepeat'
        );


        $this->dispatch(
            'account-adjustment-recorded'
        );
        $this->dispatch('toast', type: 'success', message: 'Adjustment of KES '.\App\Support\Decimal::format((string) $validated['amount']).' recorded.');
    }
};

?>

@php
    $adjustmentCustomer = \App\Models\Customer::query()->find($customerId, ['id', 'name', 'customer_number']);
    $typeLabel = \App\Enums\AdjustmentType::tryFrom($type)?->label() ?? $type;
    $amountParsed = is_numeric($amount) ? \App\Support\Decimal::normalize((string) $amount) : null;
@endphp

<section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="adjustment-heading">
    <div>
        <flux:heading level="2" id="adjustment-heading" size="lg">Record account adjustment</flux:heading>
        <flux:text class="mt-1">Record an opening balance, or correct this customer's account by adding a charge (debit) or taking one off (credit).</flux:text>
    </div>

    @error('customer')
        <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
    @enderror

    <form wire:submit="review" class="space-y-4">
        <flux:select wire:model="type" label="Adjustment type">
            {{-- "Debit" and "credit" said which way the balance moves only in the confirm dialog. --}}
            {{-- One opening balance per customer: offered only while there is none (saving refused a second one,
                 after the form had offered it). --}}
            @php
                $hasOpening = \App\Models\AccountAdjustment::query()->where('customer_id', $customerId)->where('type', \App\Enums\AdjustmentType::OpeningBalance->value)->exists()
                    || \App\Models\CutoverEvent::query()->where('customer_id', $customerId)->where('type', \App\Models\CutoverEvent::OPENING_BALANCE)->exists();
            @endphp
            @foreach (\App\Enums\AdjustmentType::cases() as $adjustmentType)
                @continue($hasOpening && $adjustmentType === \App\Enums\AdjustmentType::OpeningBalance)
                <flux:select.option :value="$adjustmentType->value">{{ $adjustmentType->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <div class="grid gap-4 md:grid-cols-2">
            <flux:input wire:model="amount" type="number" step="0.01" min="0.01" label="Amount (KES)" placeholder="0.00" />
            <flux:input wire:model="adjustmentDate" type="date" label="Adjustment date" />
        </div>

        <flux:input wire:model="reference" label="Reference" placeholder="Optional reference" />

        <flux:textarea wire:model="reason" label="Reason" placeholder="Explain why this adjustment is being made" />

        <x-admin.billing.repeat-check label="This is another adjustment" />

        <div class="flex justify-end">
            {{-- Checked before it goes on the account: a mistyped amount (5,000,000) went straight on with no word. --}}
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="review">Review adjustment</flux:button>
        </div>
    </form>

    <x-ui.confirm name="confirm-adjustment" title="Record this adjustment?" action="save" confirmLabel="Record adjustment">
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
            <dt class="text-zinc-500">Customer</dt><dd class="font-medium text-zinc-900">{{ $adjustmentCustomer?->name }} · {{ $adjustmentCustomer?->customer_number }}</dd>
            <dt class="text-zinc-500">Type</dt><dd>{{ $typeLabel }}</dd>
            <dt class="text-zinc-500">Amount</dt><dd class="font-semibold text-zinc-900">@if ($amountParsed !== null)<x-ui.money :amount="$amountParsed" />@else — @endif</dd>
            <dt class="text-zinc-500">Date</dt><dd>{{ $adjustmentDate !== '' ? rescue(fn () => \Carbon\CarbonImmutable::parse($adjustmentDate)->format('j M Y'), $adjustmentDate, false) : '—' }}</dd>
            @if ($reference !== '')<dt class="text-zinc-500">Reference</dt><dd>{{ $reference }}</dd>@endif
            <dt class="text-zinc-500">Reason</dt><dd>{{ $reason }}</dd>
        </dl>
        <p>{{ $type === 'CREDIT_ADJUSTMENT' ? 'The customer will owe this much less.' : 'The customer will owe this much more.' }}</p>
    </x-ui.confirm>
</section>
