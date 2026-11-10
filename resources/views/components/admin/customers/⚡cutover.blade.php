<?php

use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Queries\CutoverChecklist;
use App\Services\CutoverService;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public bool $pendingOnly = true;

    public string $search = '';

    /** Reconciliation source noted on every confirmed balance, e.g. "LIVE workbook, 31 Oct 2026". */
    public string $balanceSource = '';

    public string $balanceAsOf = '';

    /** @var array<int|string, string> keyed by meter installation id */
    public array $openingReadings = [];

    /** @var array<int|string, string> keyed by meter installation id */
    public array $readingReasons = [];

    /** @var array<int|string, string> keyed by customer id; negative = credit */
    public array $openingBalances = [];

    public function mount(): void
    {
        $this->balanceAsOf = BusinessDate::today()->toDateString();
    }

    public function updatedSearch(): void
    {
        $this->resetPage('cutoverPage');
    }

    public function updatedPendingOnly(): void
    {
        $this->resetPage('cutoverPage');
    }

    public function verifyReading(int $installationId, CutoverService $cutover): void
    {
        $this->resetValidation();
        $installation = MeterInstallation::query()->whereNull('removed_at')
            ->whereHas('connection.customer', fn ($query) => $query->whereNotNull('legacy_customer_id'))->findOrFail($installationId);
        $cutover->verifyOpeningReading($installation, (string) ($this->openingReadings[$installationId] ?? ''), Auth::user(), $this->readingReasons[$installationId] ?? null);
        $this->dispatch('toast', message: 'Opening reading verified.', type: 'success');
    }

    public function confirmBalance(int $customerId, CutoverService $cutover): void
    {
        $this->resetValidation();
        $this->validate([
            'balanceSource' => ['required', 'string', 'max:500'],
            'balanceAsOf' => ['required', 'date', 'before_or_equal:'.BusinessDate::today()->toDateString()],
        ], ['balanceSource.required' => 'Note where these balances were reconciled from before confirming.']);
        $customer = Customer::query()->whereNotNull('legacy_customer_id')->findOrFail($customerId);
        $cutover->confirmOpeningBalance($customer, trim((string) ($this->openingBalances[$customerId] ?? '')), Carbon::parse($this->balanceAsOf), Auth::user(), $this->balanceSource);
        $this->dispatch('toast', message: 'Opening balance confirmed for '.$customer->name.'.', type: 'success');
    }

    public function with(CutoverChecklist $checklist): array
    {
        $customers = $checklist->page($this->pendingOnly, $this->search);
        // Prefill each visible row once: the meter's current opening reading and the spreadsheet arrears.
        foreach ($customers as $customer) {
            $this->openingBalances[$customer->id] ??= (string) ($customer->source_arrears ?? '');
            foreach ($customer->connections as $connection) {
                foreach ($connection->meterInstallations as $installation) {
                    $this->openingReadings[$installation->id] ??= (string) $installation->initial_reading;
                }
            }
        }

        return ['customers' => $customers, 'progress' => $checklist->progress()];
    }
};
?>

<div class="space-y-6">
    <div>
        <flux:heading size="xl">Go-live checklist</flux:heading>
        <flux:text class="mt-2">For each customer migrated from the spreadsheet, verify the meter's opening reading (the baseline for the first bill) and confirm the reconciled opening balance. Each is recorded once.</flux:text>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Imported customers</div>
            <div class="mt-1 text-xl font-semibold">{{ number_format($progress['customers']) }}</div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Opening readings verified</div>
            <div class="mt-1 text-xl font-semibold">{{ number_format($progress['readings_verified']) }} / {{ number_format($progress['readings']) }}</div>
        </div>
        <div class="rounded-xl border p-4">
            <div class="text-sm text-zinc-500">Opening balances confirmed</div>
            <div class="mt-1 text-xl font-semibold">{{ number_format($progress['balances_confirmed']) }} / {{ number_format($progress['customers']) }}</div>
        </div>
    </div>

    <section class="grid gap-4 rounded-xl border p-5 md:grid-cols-[2fr_1fr]" aria-label="Balance reconciliation details">
        <flux:input wire:model="balanceSource" label="Balances reconciled from" placeholder="e.g. LIVE workbook arrears, checked against Payments_Log on 31 Oct 2026" />
        <flux:input type="date" wire:model="balanceAsOf" label="Opening balance date" />
        <flux:text class="md:col-span-2">Enter balances as the customer owes (positive) or is owed (negative, a credit). Zero confirms nothing is owed. Once confirmed, later changes need an account adjustment.</flux:text>
    </section>

    <div class="flex flex-wrap items-end gap-4">
        <flux:input wire:model.live.debounce.300ms="search" label="Search" placeholder="Name, customer number or CustomerID" class="w-72" />
        <flux:checkbox wire:model.live="pendingOnly" label="Only customers with steps left" />
    </div>

    <div class="overflow-x-auto rounded-xl border">
        <table class="min-w-full text-left text-sm">
            <thead class="bg-zinc-50 dark:bg-zinc-800">
                <tr><th class="p-3">Customer</th><th class="p-3">Opening reading</th><th class="p-3">Opening balance (KES)</th></tr>
            </thead>
            <tbody>
                @forelse ($customers as $customer)
                    <tr class="border-t align-top" wire:key="cutover-{{ $customer->id }}">
                        <td class="p-3">
                            <div class="font-medium">{{ $customer->name }}</div>
                            <div class="text-zinc-500">{{ $customer->customer_number }} · ID {{ $customer->legacy_customer_id }}</div>
                        </td>
                        <td class="p-3 space-y-2">
                            @php($installations = $customer->connections->flatMap->meterInstallations)
                            @forelse ($installations as $installation)
                                <div wire:key="reading-{{ $installation->id }}" class="space-y-1">
                                    <div class="text-xs text-zinc-500">Meter {{ $installation->meter?->meter_number }}</div>
                                    @if (in_array($installation->id, $customer->verified_installation_ids, true))
                                        <flux:badge color="green" size="sm">Verified · {{ $installation->initial_reading }}</flux:badge>
                                    @else
                                        <div class="flex flex-wrap items-start gap-2">
                                            <flux:input wire:model="openingReadings.{{ $installation->id }}" class="w-36" aria-label="Opening reading" />
                                            <flux:button size="sm" wire:click="verifyReading({{ $installation->id }})">Verify</flux:button>
                                        </div>
                                        @if (($openingReadings[$installation->id] ?? (string) $installation->initial_reading) !== (string) $installation->initial_reading)
                                            <flux:input wire:model="readingReasons.{{ $installation->id }}" placeholder="Reason for the change" class="w-72" />
                                        @endif
                                    @endif
                                </div>
                            @empty
                                <flux:text>No meter installed.</flux:text>
                            @endforelse
                        </td>
                        <td class="p-3 space-y-1">
                            @if ($customer->opening_balance_event)
                                <flux:badge color="green" size="sm">Confirmed · {{ number_format((float) $customer->opening_balance_event->confirmed_value, 2) }}</flux:badge>
                            @else
                                <div class="flex flex-wrap items-start gap-2">
                                    <flux:input wire:model="openingBalances.{{ $customer->id }}" class="w-36" aria-label="Opening balance" />
                                    <flux:button size="sm" wire:click="confirmBalance({{ $customer->id }})">Confirm</flux:button>
                                </div>
                                <div class="text-xs text-zinc-500">Spreadsheet: {{ $customer->source_arrears !== null ? number_format((float) $customer->source_arrears, 2) : 'not given' }}</div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-4 text-zinc-500">{{ $pendingOnly ? 'Every imported customer is ready for go-live.' : 'No imported customers.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $customers->links() }}

    @error('openingReading')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
    @error('openingBalance')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
    @error('balanceSource')<flux:text class="text-red-600">{{ $message }}</flux:text>@enderror
</div>
