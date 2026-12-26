<?php

use App\Queries\CashUp;
use App\Services\CashDepositService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

new class extends Component
{
    #[Url(as: 'day')]
    public string $day = '';

    public string $depositAmount = '';

    public string $depositReference = '';

    public string $depositNotes = '';

    public bool $moreThanOnHand = false;

    public ?int $removingDepositId = null;

    public string $removeReason = '';

    public string $journalMonth = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->day = $this->validDay($this->day);
        $this->journalMonth = BusinessDate::today()->format('Y-m');
    }

    // A day or month typed or put in the address is checked, never passed to the date parser raw (that
    // was a server error): anything not a real past-or-today date falls back to today.
    public function updatedDay(): void
    {
        $this->day = $this->validDay($this->day);
    }

    public function updatedJournalMonth(): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m', $this->journalMonth);
        if ($date === false || $date->format('Y-m') !== $this->journalMonth || $this->journalMonth > BusinessDate::today()->format('Y-m')) {
            $this->journalMonth = BusinessDate::today()->format('Y-m');
        }
    }

    private function validDay(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $date !== false && $date->format('Y-m-d') === $day && $day <= BusinessDate::today()->toDateString()
            ? $day : BusinessDate::today()->toDateString();
    }

    public function shift(int $days): void
    {
        $this->day = $this->validDay(Carbon::parse($this->validDay($this->day))->addDays($days)->toDateString());
    }

    public function bank(CashDepositService $deposits): void
    {
        $this->resetValidation();
        $deposits->record(Carbon::parse($this->day), $this->depositAmount, $this->depositReference, Auth::user(), $this->depositNotes, $this->moreThanOnHand);
        $this->reset('depositAmount', 'depositReference', 'depositNotes', 'moreThanOnHand');
        // The same slip recorded already (by someone else, or a double click): said, not "recorded" again.
        $this->dispatch('toast', message: $deposits->lastWasReplay ? 'That slip was already recorded; nothing more was added.' : 'Deposit recorded.', type: $deposits->lastWasReplay ? 'warning' : 'success');
    }

    public function removeDeposit(CashDepositService $deposits): void
    {
        $this->resetValidation();
        if ($this->removingDepositId === null) {
            return;
        }
        $deposits->remove($this->removingDepositId, Auth::user(), $this->removeReason);
        $this->reset('removingDepositId', 'removeReason');
        $this->dispatch('toast', message: 'Deposit removed.', type: 'success');
    }

    public function exportJournal(CashUp $cashUp): StreamedResponse
    {
        $this->updatedJournalMonth();
        $month = Carbon::parse($this->journalMonth.'-01');

        return \App\Support\Csv::download('accounts-'.$month->format('Y-m').'.csv', function ($out) use ($cashUp, $month): void {
            \App\Support\Csv::row($out, ['date', 'item', 'amount_kes'], ',', '"', '');
            foreach ($cashUp->monthJournal($month) as $row) {
                \App\Support\Csv::row($out, [$row['date'], $row['kind'], $row['amount']], ',', '"', '');
            }
        });
    }

    public function exportJournalExcel(\App\Queries\ReportWorkbooks $workbooks): ?StreamedResponse
    {
        $this->updatedJournalMonth();
        $month = Carbon::parse($this->journalMonth.'-01');
        $download = \App\Support\ReportXlsx::download('accounts-'.$month->format('Y-m').'.xlsx', $workbooks->accountsJournal($month), Auth::user());
        if ($download === null) {
            $this->dispatch('toast', type: 'error', message: 'The Excel file could not be made. The CSV download still works.');
        }

        return $download;
    }

    /** @return array<string, mixed> */
    public function with(CashUp $cashUp): array
    {
        return ['data' => $cashUp->day(Carbon::parse($this->day)), 'isToday' => $this->day === BusinessDate::today()->toDateString()];
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-end gap-2">
        <flux:button icon="chevron-left" wire:click="shift(-1)" aria-label="Previous day" />
        <flux:input type="date" wire:model.live="day" label="Day" :max="BusinessDate::today()->toDateString()" />
        @unless ($isToday)<flux:button icon="chevron-right" wire:click="shift(1)" aria-label="Next day" />@endunless
    </div>

    @php($moved = $data['reversals']->whereNotNull('transferred_to_payment_id')->count())
    @php($onHandSign = Decimal::compare($data['cashOnHand'], '0'))
    <div class="grid gap-3 sm:grid-cols-3">
        <x-ui.stat :label="'Received '.($isToday ? 'today' : 'this day')">
            <x-ui.money :amount="$data['total']" />
            <x-slot:hint>{{ number_format($data['count']) }} {{ Str::plural('payment', $data['count']) }} · <x-ui.money :amount="$data['received']" />@if (Decimal::compare($data['reversed'], '0') > 0) less <x-ui.money :amount="$data['reversed']" /> reversed {{ $isToday ? 'today' : 'this day' }}@endif</x-slot:hint>
        </x-ui.stat>
        <x-ui.stat label="Cash not yet banked (end of day)" :tone="$onHandSign > 0 ? 'warning' : ($onHandSign < 0 ? 'danger' : null)">
            <x-ui.money :amount="$data['cashOnHand']" />
            <x-slot:hint>Cash received <x-ui.money :amount="$data['cashReceived']" /> less banked <x-ui.money :amount="$data['cashBanked']" /></x-slot:hint>
        </x-ui.stat>
        <x-ui.stat :label="'Reversed '.($isToday ? 'today' : 'this day')">
            {{ $data['reversals']->count() - $moved }}
            <x-slot:hint><x-ui.money :amount="$data['reversed']" />@if ($moved > 0) · {{ $moved }} more moved to another account (not money out)@endif</x-slot:hint>
        </x-ui.stat>
    </div>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="space-y-2">
            <flux:heading level="2" size="lg">By method</flux:heading>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table w-full text-sm">
                    <thead><tr><th scope="col">Method</th><th scope="col" class="text-right">Payments</th><th scope="col" class="text-right">Amount</th></tr></thead>
                    <tbody>
                        @forelse ($data['byMethod'] as $row)
                            <tr><td>{{ $row->label }}</td><td class="text-right tabular-nums">{{ number_format((int) $row->count) }}</td><td class="text-right"><x-ui.money :amount="(string) $row->total" /></td></tr>
                        @empty
                            <tr><td colspan="3" class="whitespace-normal p-4"><x-ui.empty title="Nothing received" class="py-6" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        <section class="space-y-2">
            <flux:heading level="2" size="lg">By who recorded it</flux:heading>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table w-full text-sm">
                    <thead><tr><th scope="col">Recorded by</th><th scope="col" class="text-right">Payments</th><th scope="col" class="text-right">Amount</th></tr></thead>
                    <tbody>
                        @forelse ($data['byRecorder'] as $row)
                            <tr><td>{{ $row->recorder ?? '—' }}</td><td class="text-right tabular-nums">{{ number_format((int) $row->count) }}</td><td class="text-right"><x-ui.money :amount="(string) $row->total" /></td></tr>
                        @empty
                            <tr><td colspan="3" class="whitespace-normal p-4"><x-ui.empty title="Nothing received" class="py-6" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    @if ($data['reversals']->isNotEmpty())
        <section class="space-y-2">
            <flux:heading level="2" size="lg">Reversed or moved</flux:heading>
            <ul class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white text-sm">
                @foreach ($data['reversals'] as $row)
                    <li class="flex justify-between gap-2 px-3 py-2"><span>{{ $row->payment_number }} · {{ $row->customer_number }} · {{ $row->transferred_to_payment_id ? 'moved' : 'reversed' }}: {{ $row->reversal_reason }}</span><x-ui.money :amount="(string) $row->amount" /></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="space-y-3">
        <flux:heading level="2" size="lg">Cash banked</flux:heading>
        @if ($data['deposits']->isEmpty())
            <x-ui.empty :title="'No cash banked '.($isToday ? 'today' : 'this day').' yet'" class="py-6">Record each deposit slip below when the cash goes to the bank.</x-ui.empty>
        @endif
        @foreach ($data['deposits'] as $deposit)
            <div class="text-sm" wire:key="deposit-{{ $deposit->id }}">
                <x-ui.money :amount="(string) $deposit->amount" /> · {{ $deposit->bank_reference }} · {{ $deposit->by }}@if ($deposit->notes) · {{ $deposit->notes }}@endif
                @if ($removingDepositId === $deposit->id)
                    <form wire:submit="removeDeposit" class="mt-1 flex flex-wrap items-end gap-2">
                        <flux:input wire:model="removeReason" label="Why remove it?" placeholder="e.g. typed 50,000 for 5,000" />
                        <flux:button type="submit" variant="danger" size="sm">Remove deposit</flux:button>
                        <flux:button type="button" size="sm" wire:click="$set('removingDepositId', null)">Keep it</flux:button>
                    </form>
                @else
                    · <button type="button" class="ba-tap text-xs underline" wire:click="$set('removingDepositId', {{ $deposit->id }})">Remove</button>
                @endif
            </div>
        @endforeach
        <form wire:submit="bank" class="flex flex-wrap items-end gap-2">
            <flux:input wire:model="depositAmount" type="number" step="0.01" min="0" label="Amount banked (KES)" />
            <flux:input wire:model="depositReference" label="Deposit slip / reference" />
            <flux:input wire:model="depositNotes" label="Notes (optional)" />
            {{-- Asked only once the amount was refused as more than the cash on hand (or already ticked). --}}
            @if ($moreThanOnHand || str_contains((string) $errors->first('depositAmount'), 'tick the box'))
                <flux:checkbox wire:model="moreThanOnHand" label="More than the cash on hand is right" />
            @endif
            <flux:button type="submit">Record deposit</flux:button>
        </form>
        {{-- The fields show their own errors; only the date (not a field here) needs one. --}}
        <flux:error name="depositDate" />
        <flux:text>To check deposits against the bank's own record, import the statement on <a class="underline" href="{{ route('admin.reports.finance', ['tab' => 'bank']) }}" wire:navigate>Bank statement</a>.</flux:text>
    </section>

    <section class="space-y-2 border-t pt-4">
        <flux:heading level="2" size="lg">For the accountant</flux:heading>
        <flux:text>A month's charges and receipts by day, as a spreadsheet: water billed, fees, adjustments, write-offs, refunds, money received by method (net of reversals) and cash banked.</flux:text>
        <div class="flex items-end gap-2">
            <x-ui.month-select wire:model="journalMonth" :selected="$journalMonth" />
            <flux:button icon="arrow-down-tray" wire:click="exportJournal">Download CSV</flux:button>
            @if (\App\Support\ReportXlsx::installed())
                <flux:button icon="table-cells" wire:click="exportJournalExcel">Download Excel</flux:button>
            @endif
        </div>
    </section>
</div>
