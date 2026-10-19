<?php

use App\Models\Customer;
use App\Services\AccountAdjustmentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

new class extends Component
{
    #[Locked]
    public string $operationKey;

    public int $customerId;

    public string $type = 'DEBIT_ADJUSTMENT';

    public string $amount = '';

    public string $adjustmentDate = '';

    public string $reference = '';

    public string $reason = '';


    public function mount(): void
    {
        $this->operationKey = (string) Str::uuid();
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
        } catch (ValidationException $e) {
            throw $e;
        } catch (QueryException $e) {
            report($e);
            $this->addError('amount', 'Unable to record adjustment. Please try again.');
            return;
        } catch (\RuntimeException $e) {
            if ($e::class !== \RuntimeException::class) {
                report($e);
            }
            $this->addError('amount', $e::class === \RuntimeException::class
                ? $e->getMessage()
                : 'Unable to record adjustment. Please try again.');
            return;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('amount', 'Unable to record adjustment. Please try again.');
            return;
        }

        $this->operationKey = (string) Str::uuid();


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
                wire:loading.attr="disabled"
            >
                Record Adjustment
            </flux:button>

        </div>

    </form>

</div>