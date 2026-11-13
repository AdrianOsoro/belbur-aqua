<?php

use Illuminate\Auth\Access\AuthorizationException;
use App\Models\Customer;
use App\Services\AccountAdjustmentService;
use Carbon\Carbon;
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


    public function save(
        AccountAdjustmentService $service
    ): void {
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

            return;
        }
        // The same adjustment for this customer a few minutes ago (two admins, or entered twice): asked first.
        if (! $this->confirmRepeat && ($twin = \App\Models\AccountAdjustment::query()->with('createdBy:id,name')->where('customer_id', $this->customerId)->where('type', $validated['type'])
            ->where('amount', \App\Support\Decimal::normalize((string) $validated['amount']))->where('operation_key', '!=', $this->operationKey)
            ->where('created_at', '>=', now()->subMinutes(10))->latest('id')->first()) !== null) {
            $this->addError('confirmRepeat', 'The same adjustment (KES '.\App\Support\Decimal::format((string) $twin->amount).') was recorded for this customer at '
                .$twin->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('H:i').($twin->createdBy ? ' by '.$twin->createdBy->name : '').'. If this is another one, tick the box and save again.');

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
            );
        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('amount', 'Unable to record adjustment. Please try again.');
            return;
        }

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

<div class="rounded-lg border p-4">

    <flux:heading size="sm">
        Record account adjustment
    </flux:heading>

    <flux:text class="mt-1">
        Record an opening balance or authorised
        correction to this customer's account.
    </flux:text>


    @error('customer')
        <div role="alert" class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300">
            {{ $message }}
        </div>
    @enderror

    <form
        wire:submit="save"
        class="mt-4 space-y-4"
    >

        <flux:select
            wire:model="type"
            label="Adjustment type"
        >
            <flux:select.option
                value="OPENING_BALANCE"
            >
                Opening balance
            </flux:select.option>

            <flux:select.option
                value="DEBIT_ADJUSTMENT"
            >
                Debit adjustment
            </flux:select.option>

            <flux:select.option
                value="CREDIT_ADJUSTMENT"
            >
                Credit adjustment
            </flux:select.option>
        </flux:select>


        <div class="grid gap-4 md:grid-cols-2">

            <flux:input
                wire:model="amount"
                type="number"
                step="0.01"
                min="0.01"
                label="Amount (KES)"
                placeholder="0.00"
            />

            <flux:input
                wire:model="adjustmentDate"
                type="date"
                label="Adjustment date"
            />

        </div>


        <flux:input
            wire:model="reference"
            label="Reference"
            placeholder="Optional reference"
        />


        <flux:textarea
            wire:model="reason"
            label="Reason"
            placeholder="Explain why this adjustment is being made"
        />


        @error('confirmRepeat')<div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert"><flux:checkbox wire:model="confirmRepeat" label="This is another adjustment" /></div>@enderror
        <div class="flex justify-end">

            {{-- Checked before it goes on the account: a mistyped amount (5,000,000) went straight on with no word. --}}
            <flux:button
                type="submit"
                variant="primary"
                wire:loading.attr="disabled"
                x-on:click="if (! confirm('Record ' + ({OPENING_BALANCE: 'an opening balance', DEBIT_ADJUSTMENT: 'a debit (the customer owes more)', CREDIT_ADJUSTMENT: 'a credit (the customer owes less)'}[$wire.type] ?? 'an adjustment') + ' of KES ' + Number($wire.amount || 0).toLocaleString('en-KE', {minimumFractionDigits: 2}) + '?')) { $event.preventDefault(); }"
            >
                Record adjustment
            </flux:button>

        </div>

    </form>

</div>