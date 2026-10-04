<?php

use App\Models\Customer;
use App\Services\AccountAdjustmentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    public int $customerId;

    public string $type = 'DEBIT_ADJUSTMENT';

    public string $amount = '';

    public string $adjustmentDate = '';

    public string $reference = '';

    public string $reason = '';


    public function mount(): void
    {
        $this->adjustmentDate =
            now()->toDateString();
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


        $customer = Customer::findOrFail(
            $this->customerId
        );


        $service->record(
            customer: $customer,

            type: $validated['type'],

            amount:
                (string) $validated['amount'],

            adjustmentDate:
                Carbon::parse(
                    $validated['adjustmentDate']
                ),

            createdBy:
                Auth::user(),

            reason:
                $validated['reason'],

            reference:
                filled(
                    $validated['reference']
                    ?? null
                )
                    ? $validated['reference']
                    : null,
        );


        $this->reset(
            'amount',
            'reference',
            'reason'
        );


        $this->dispatch(
            'account-adjustment-recorded'
        );
    }
};

?>

<div class="rounded-lg border p-4">

    <flux:heading size="sm">
        Record Account Adjustment
    </flux:heading>

    <flux:text class="mt-1">
        Record an opening balance or authorised
        correction to this customer's account.
    </flux:text>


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
                Opening Balance
            </flux:select.option>

            <flux:select.option
                value="DEBIT_ADJUSTMENT"
            >
                Debit Adjustment
            </flux:select.option>

            <flux:select.option
                value="CREDIT_ADJUSTMENT"
            >
                Credit Adjustment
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


        <div class="flex justify-end">

            <flux:button
                type="submit"
                variant="primary"
            >
                Record Adjustment
            </flux:button>

        </div>

    </form>

</div>