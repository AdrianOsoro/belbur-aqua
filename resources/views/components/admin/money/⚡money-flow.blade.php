<?php

use App\Queries\MoneyFlow;
use App\Services\PlantLogService;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Money flow')] class extends Component
{
    /** The calendar month shown (YYYY-MM). */
    #[Url]
    public string $month = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->month = $this->period()->format('Y-m');
    }

    public function shift(int $months): void
    {
        $target = $this->period()->addMonths($months);
        $this->month = ($target->gt(BusinessDate::today()->startOfMonth()) ? BusinessDate::today() : $target)->format('Y-m');
    }

    private function period(): CarbonImmutable
    {
        $today = BusinessDate::today()->startOfMonth();
        if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $this->month) !== 1) {
            return $today;
        }
        $month = CarbonImmutable::createFromFormat('!Y-m', $this->month);

        return $month->gt($today) ? $today : $month;
    }

    /** @return array<string, mixed> */
    public function with(MoneyFlow $flow, PlantLogService $plant): array
    {
        $period = $this->period();
        $running = collect($plant->monthlyCosts(12))->first(fn (array $row): bool => $row['period']->isSameMonth($period));

        return array_diff_key($flow->month($period), ['month' => true]) + [
            'period' => $period,
            'history' => $flow->history($period),
            'running' => $running,
            'isCurrent' => $period->isSameMonth(BusinessDate::today()),
        ];
    }
};
?>

@php use App\Support\Decimal; @endphp

<div class="space-y-8">
    <x-ui.page-header title="Money flow" description="Payments received (less any reversed), what was spent, and what was kept.">
        <x-slot:actions>
            <flux:button icon="printer" :href="route('admin.money-flow.print', $period->format('Y-m'))" target="_blank">Print</flux:button>
            <flux:button variant="primary" icon="plus" :href="route('admin.expenses.index')" wire:navigate>Record expense</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-wrap items-end gap-2">
        <flux:button icon="chevron-left" wire:click="shift(-1)" aria-label="Previous month" />
        <flux:input type="month" wire:model.live="month" label="Month" :max="BusinessDate::today()->format('Y-m')" class="w-48" />
        @unless ($isCurrent)<flux:button icon="chevron-right" wire:click="shift(1)" aria-label="Next month" />@endunless
    </div>

    <section class="grid grid-cols-[minmax(0,1fr)] gap-4 sm:grid-cols-3" aria-label="{{ $period->format('F Y') }} in short">
        <x-ui.stat size="lg" label="Money in" tone="success" :hint="$isCurrent ? 'This month so far' : $period->format('F Y')"><x-ui.money :amount="$totalIn" whole /></x-ui.stat>
        <x-ui.stat size="lg" label="Money out" :hint="count($out).' '.Str::plural('kind', count($out)).' of spending'"><x-ui.money :amount="$totalOut" whole /></x-ui.stat>
        @php $keptSign = Decimal::compare($kept, '0'); @endphp
        <x-ui.stat size="lg" :label="$keptSign < 0 ? 'Spent more than came in' : 'Kept'" :tone="$keptSign < 0 ? 'danger' : ($keptSign > 0 ? 'success' : null)"
            :hint="$keptShare !== null ? $keptShare.' of the money in' : null">
            <x-ui.money :amount="ltrim($kept, '-')" whole />
        </x-ui.stat>
    </section>

    <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="flow-heading">
        <flux:heading level="2" id="flow-heading" size="lg">Where the money went</flux:heading>
        <flux:text class="mt-1">Ribbon thickness is the amount; each share is of the money that came in.</flux:text>
        @if ($in === [] && $out === [])
            <x-ui.empty class="mt-4" title="Nothing came in or went out in {{ $period->format('F Y') }}.">Payments appear as they are recorded; record money spent on the Expenses page.</x-ui.empty>
        @else
            {{-- With nothing spent the ribbons only said "100% came in, 100% kept": say that in words instead. --}}
            @if ($out === [])
                <x-ui.empty class="mt-4" title="No expenses recorded for {{ $period->format('F Y') }}, so all the money that came in was kept.">
                    Record what was spent (electricity, chlorine, repairs) to see where the money went.
                    <x-slot:actions><flux:button size="sm" icon="plus" :href="route('admin.expenses.index')" wire:navigate>Record expense</flux:button></x-slot:actions>
                </x-ui.empty>
            @else
                <x-chart.money-flow class="mt-4" :in="$in" :out="$out" :kept="$kept" />
            @endif

            <div class="mt-6 grid grid-cols-[minmax(0,1fr)] items-start gap-6 lg:grid-cols-2">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="pb-2 text-left font-semibold text-zinc-900">Money in, by how it was paid</caption>
                    <thead><tr><th scope="col">Paid by</th><th scope="col" class="text-right">Amount</th><th scope="col" class="text-right">Share of money in</th></tr></thead>
                    <tbody>
                        @forelse ($in as $row)
                            <tr><td data-label="Paid by">{{ $row['label'] }}</td><td data-label="Amount" class="text-right"><x-ui.money :amount="$row['amount']" /></td><td data-label="Share of money in" class="text-right tabular-nums">{{ $row['share'] ?? '—' }}</td></tr>
                        @empty
                            <tr><td colspan="3" class="text-zinc-500">No payments this month.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="pb-2 text-left font-semibold text-zinc-900">Money out, by what it was spent on</caption>
                    <thead><tr><th scope="col">Spent on</th><th scope="col" class="text-right">Amount</th><th scope="col" class="text-right">Share of money out</th></tr></thead>
                    <tbody>
                        @forelse ($out as $row)
                            <tr><td data-label="Spent on">{{ $row['label'] }}</td><td data-label="Amount" class="text-right"><x-ui.money :amount="$row['amount']" /></td><td data-label="Share of money out" class="text-right tabular-nums">{{ $row['share'] ?? '—' }}</td></tr>
                        @empty
                            <tr><td colspan="3" class="text-zinc-500">No expenses recorded this month.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-2">
        <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="history-heading">
            <flux:heading level="2" id="history-heading" size="lg">In and out, last 6 months</flux:heading>
            <x-ui.from-sheet class="mt-1" :from="$history[0]['month'] ?? null" />
            <x-chart.mini-columns class="mt-4" :labels="array_map(fn ($row) => $row['month']->format('M'), $history)" :first="array_map(fn ($row) => (float) $row['in'], $history)" :second="array_map(fn ($row) => (float) $row['out'], $history)"
                :summary="collect($history)->map(fn ($row) => $row['month']->format('F').': '.(Decimal::compare($row['in'], $row['out']) >= 0 ? 'more came in than went out' : 'more went out than came in'))->implode('; ')" first-name="Money in" second-name="Money out" :first-color="\App\Support\ChartColours::MONEY_IN" :second-color="\App\Support\ChartColours::MONEY_OUT" />
        </section>

        <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="unit-heading">
            <flux:heading level="2" id="unit-heading" size="lg">What a cubic metre costs to run</flux:heading>
            <flux:text class="mt-1">Electricity, fuel, chemicals and repairs for {{ $period->format('F') }}, divided by the water pumped and the water billed.</flux:text>
            @if ($running && ($running['perExtracted'] !== null || $running['perBilled'] !== null))
                <dl class="mt-4 grid grid-cols-2 gap-4">
                    <div><dt class="text-sm text-zinc-500">Per m³ pumped</dt><dd class="text-xl font-semibold">@if ($running['perExtracted'] !== null)<x-ui.money :amount="$running['perExtracted']" />@else — @endif</dd></div>
                    <div><dt class="text-sm text-zinc-500">Per m³ billed</dt><dd class="text-xl font-semibold">@if ($running['perBilled'] !== null)<x-ui.money :amount="$running['perBilled']" />@else — @endif</dd></div>
                </dl>
            @else
                <p class="mt-4 text-sm text-zinc-600">Shows once running costs and the source meter readings for {{ $period->format('F') }} are in.</p>
            @endif
            <a href="{{ route('admin.plant.index') }}" wire:navigate class="ba-touch-link mt-3 inline-flex text-sm font-medium text-accent hover:underline">Plant log, month by month</a>
        </section>
    </div>
</div>
