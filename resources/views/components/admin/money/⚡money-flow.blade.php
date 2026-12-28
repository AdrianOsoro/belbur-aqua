<?php

use App\Queries\MoneyFlow;
use App\Services\PlantLogService;
use App\Support\BusinessDate;
use App\Support\Decimal;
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
        // A year, from its first month with money in or out: empty months before go-live would read as no business.
        $history = $flow->history($period, 12);
        $start = 0;
        while ($start < count($history) - 1 && Decimal::compare($history[$start]['in'], '0') === 0 && Decimal::compare($history[$start]['out'], '0') === 0) {
            $start++;
        }
        $history = array_slice($history, $start);
        $costs = array_values(array_filter($plant->monthlyCosts(12), fn (array $row): bool => $row['period']->lte($period)));

        return array_diff_key($flow->month($period), ['month' => true]) + [
            'period' => $period,
            'history' => $history,
            'spending' => $flow->spendingByKind($period, count($history)),
            'unitCosts' => $costs,
            'running' => collect($costs)->first(fn (array $row): bool => $row['period']->isSameMonth($period)),
            'isCurrent' => $period->isSameMonth(BusinessDate::today()),
        ];
    }
};
?>

@php
    use App\Support\ChartColours;

    $monthName = $period->format('F');
    $before = count($history) >= 2 ? $history[count($history) - 2] : null;
    $beforeName = $before ? $before['month']->format('F') : null;
    $keptSign = Decimal::compare($kept, '0');

    // The month as a sum: money in, each kind of spending taken away (largest first), what was kept.
    $spentBefore = collect($spending)->mapWithKeys(fn ($kind) => [$kind['key'] => count($kind['amounts']) >= 2 ? $kind['amounts'][count($kind['amounts']) - 2] : null]);
    $steps = [[
        'label' => 'Money in', 'kind' => 'total', 'value' => (float) $totalIn, 'amount' => $totalIn, 'color' => ChartColours::MONEY_IN,
        'note' => collect($in)->map(fn ($row) => $row['label'].($row['share'] !== null ? ' '.$row['share'] : ''))->implode(' · '),
        'parts' => array_map(fn ($row) => ['label' => $row['label'].($row['share'] !== null ? ' '.$row['share'] : ''), 'value' => (float) $row['amount']], $in),
    ]];
    foreach ($out as $row) {
        // Against last month only once this one is over: half a month always looks cheaper than a whole one.
        $was = $isCurrent ? null : ($spentBefore[$row['key']] ?? null);
        $difference = $was !== null ? Decimal::subtract($row['amount'], $was) : '0';
        $sign = Decimal::compare($difference, '0');
        $steps[] = [
            'label' => $row['label'], 'kind' => 'minus', 'value' => (float) $row['amount'], 'amount' => $row['amount'], 'color' => ChartColours::MONEY_OUT,
            'share' => MoneyFlow::share($row['amount'], $totalIn), 'href' => route('admin.expenses.index', ['month' => $period->format('Y-m'), 'only' => Str::after($row['key'], 'category-')]).'#month-heading',
            'note' => $was === null ? null : ($sign === 0 ? 'Same as '.$beforeName : (Decimal::compare($was, '0') === 0 ? 'None in '.$beforeName : null)),
            'change' => $was !== null && $sign !== 0 && Decimal::compare($was, '0') > 0 ? ['amount' => ltrim($difference, '-'), 'word' => $sign > 0 ? 'more' : 'less', 'than' => $beforeName] : null,
        ];
    }
    $steps[] = ['label' => $keptSign < 0 ? 'Short by' : 'Kept', 'kind' => 'left', 'value' => (float) $kept, 'amount' => ltrim($kept, '-'),
        'color' => $keptSign < 0 ? 'var(--color-danger)' : ChartColours::KEPT, 'share' => $keptShare];
    // Spent and kept as whole percentages that add up to 100.
    $keptPercent = $keptShare !== null ? (int) $keptShare : null;

    $labels = array_map(fn ($row) => $row['month']->format('M'), $history);
    $titles = array_map(fn ($row) => $row['month']->format('F Y'), $history);
    $keptByMonth = array_map(fn ($row) => Decimal::subtract($row['in'], $row['out']), $history);
    $monthsShort = count(array_filter($keptByMonth, fn ($amount) => Decimal::compare($amount, '0') < 0));
    $lastN = count($history) > 1 ? 'last '.count($history).' months' : $period->format('F Y');
    $unitCosts = array_slice($unitCosts, (int) collect($unitCosts)->search(fn ($row) => $row['perExtracted'] !== null || $row['perBilled'] !== null));
@endphp

<div class="space-y-8">
    <x-ui.page-header title="Money flow" description="Payments received (less any reversed), what was spent, and what was kept.">
        <x-slot:actions>
            <flux:button icon="printer" :href="route('admin.money-flow.print', $period->format('Y-m'))" target="_blank">Print</flux:button>
            <flux:button variant="primary" icon="plus" :href="route('admin.expenses.index')" wire:navigate>Record expense</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-wrap items-end gap-2">
        <flux:button icon="chevron-left" wire:click="shift(-1)" aria-label="Previous month" />
        <x-ui.month-select wire:model.live="month" :selected="$month" />
        @unless ($isCurrent)<flux:button icon="chevron-right" wire:click="shift(1)" aria-label="Next month" />@endunless
    </div>

    <section class="grid grid-cols-[minmax(0,1fr)] gap-4 sm:grid-cols-3" aria-label="{{ $period->format('F Y') }} in short">
        <x-ui.stat size="lg" label="Money in" tone="success" :hint="$isCurrent ? 'This month so far' : $period->format('F Y')"><x-ui.money :amount="$totalIn" whole /></x-ui.stat>
        <x-ui.stat size="lg" label="Money out" :hint="count($out).' '.Str::plural('kind', count($out)).' of spending'"><x-ui.money :amount="$totalOut" whole /></x-ui.stat>
        <x-ui.stat size="lg" :label="$keptSign < 0 ? 'Spent more than came in' : 'Kept'" :tone="$keptSign < 0 ? 'danger' : ($keptSign > 0 ? 'success' : null)"
            :hint="$keptShare !== null ? $keptShare.' of the money in' : null">
            <x-ui.money :amount="ltrim($kept, '-')" whole />
        </x-ui.stat>
    </section>

    <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="flow-heading">
        <flux:heading level="2" id="flow-heading" size="lg">Where the money went</flux:heading>
        @if ($out !== [])
            <x-ui.takeaway :period="$period->format('F Y').($isCurrent ? ' so far' : '')" unit="KES">
                @if ($keptPercent !== null){{ 100 - $keptPercent }}% of the money that came in was spent and {{ $keptPercent }}% was kept.@else Spending was <x-ui.money :amount="ltrim($kept, '-')" whole /> more than the money that came in.@endif
                {{ $out[0]['label'] }} cost the most.
            </x-ui.takeaway>
            <flux:text class="mt-1">Start at the top with the money that came in; each cost takes its piece away, largest first. Choose a cost to see its expenses.</flux:text>
        @endif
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
                <x-chart.waterfall class="mt-4" :rows="$steps" share-of="of money in"
                    :caption="'Money in for '.$period->format('F Y').', each kind of spending taken away from it, and what was '.($keptSign < 0 ? 'missing' : 'kept').'.'" />
            @endif

            {{-- The exact amounts, to the cent. Open when there is no graph above to say it. --}}
            <details class="group mt-4 text-sm" @if ($out === []) open @endif>
                <summary class="ba-touch-link inline-flex min-h-11 cursor-pointer list-none items-center gap-1 text-xs font-medium text-zinc-600 hover:text-zinc-900 [&::-webkit-details-marker]:hidden">
                    <flux:icon name="chevron-right" variant="micro" class="size-4 transition-transform group-open:rotate-90" />
                    Show as a table
                </summary>
            <div class="mt-2 grid grid-cols-[minmax(0,1fr)] items-start gap-6 lg:grid-cols-2">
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
            </details>
        @endif
    </section>

    {{-- Month by month: in beside out, and what each month left, over the same months. --}}
    <div class="grid grid-cols-[minmax(0,1fr)] gap-4 xl:grid-cols-2">
        <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="history-heading">
            <flux:heading level="2" id="history-heading" size="lg">In and out, {{ $lastN }}</flux:heading>
            <x-ui.from-sheet class="mt-1" :from="$history[0]['month'] ?? null" />
            <x-chart.columns class="mt-4" :labels="$labels" :titles="$titles" unit="kes" compare :partial="$isCurrent" caption="Money in and out by month (KES)" :highlight="count($history) - 1"
                :series="[
                    ['name' => 'Money in', 'color' => ChartColours::MONEY_IN, 'values' => array_map(fn ($row) => (float) $row['in'], $history)],
                    ['name' => 'Money out', 'color' => ChartColours::MONEY_OUT, 'values' => array_map(fn ($row) => (float) $row['out'], $history)],
                ]" :extra="[['name' => 'Kept', 'unit' => 'kes', 'values' => array_map(fn ($amount) => (float) $amount, $keptByMonth)]]" />
        </section>

        <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="kept-heading">
            <flux:heading level="2" id="kept-heading" size="lg">What each month left, {{ $lastN }}</flux:heading>
            <x-ui.takeaway :period="count($history) > 1 ? 'To '.$period->format('F Y') : $period->format('F Y')" unit="KES">
                @if (collect($history)->every(fn ($row) => (float) $row['in'] === 0.0 && (float) $row['out'] === 0.0))No money recorded yet.@elseif ($monthsShort === 0)More came in than went out every month.@else Spending was higher than the money in for {{ $monthsShort }} of {{ count($history) }} {{ Str::plural('month', count($history)) }}.@endif
            </x-ui.takeaway>
            <x-chart.columns class="mt-4" :labels="$labels" :titles="$titles" unit="kes" :partial="$isCurrent" caption="Money kept by month (KES)" :highlight="count($history) - 1" cap-value
                :series="[['name' => 'Kept', 'color' => ChartColours::KEPT, 'values' => array_map(fn ($amount) => (float) $amount, $keptByMonth),
                    'colors' => array_map(fn ($amount) => Decimal::compare($amount, '0') < 0 ? 'var(--color-danger)' : ChartColours::KEPT, $keptByMonth)]]" />
        </section>
    </div>

    @if ($spending !== [] && count($history) >= 2)
        <section class="rounded-xl border border-line bg-white p-5" aria-labelledby="kinds-heading">
            <flux:heading level="2" id="kinds-heading" size="lg">What each cost usually is, {{ $lastN }}</flux:heading>
            <flux:text class="mt-1">{{ $period->format('F Y') }}{{ $isCurrent ? ' so far' : '' }} is the last, darker column; the dashed line is the average of the months before it. Each cost has its own scale, so compare a cost with itself, not with its neighbour.</flux:text>
            <div class="mt-5 grid grid-cols-2 gap-x-6 gap-y-6 lg:grid-cols-3 xl:grid-cols-4">
                @foreach ($spending as $kind)
                    @php
                        $earlier = array_slice($kind['amounts'], 0, -1);
                        $usual = Decimal::normalize(bcdiv(array_reduce($earlier, fn ($total, $amount) => Decimal::add($total, $amount), '0.00'), (string) count($earlier), 2));
                    @endphp
                    <x-chart.trend :label="$kind['label']" :values="array_map(fn ($amount) => (float) $amount, $kind['amounts'])" :titles="$titles" :usual="(float) $usual" :color="ChartColours::MONEY_OUT" :partial="$isCurrent">
                        <x-ui.money :amount="end($kind['amounts'])" whole />
                        <x-slot:footer>Average <x-ui.money :amount="$usual" whole /> a month</x-slot:footer>
                    </x-chart.trend>
                @endforeach
            </div>
            <x-chart.table caption="Spending by kind and month (KES)" :labels="$titles" unit="kes"
                :series="array_map(fn ($kind) => ['name' => $kind['label'], 'values' => array_map(fn ($amount) => (float) $amount, $kind['amounts'])], $spending)" />
        </section>
    @endif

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
            {{-- The months already known, even while this one waits for its readings. --}}
            @if (count($unitCosts) >= 2)
                <x-chart.line class="mt-4" :height="160" unit="kes_each" compare :partial="$isCurrent" :caption="'Running cost per cubic metre by month (KES)'"
                    :labels="array_map(fn ($row) => $row['period']->format('M'), $unitCosts)" :titles="array_map(fn ($row) => $row['period']->format('F Y'), $unitCosts)"
                    :series="[
                        ['name' => 'Per m³ billed', 'color' => ChartColours::MONEY_OUT, 'values' => array_map(fn ($row) => $row['perBilled'] === null ? null : (float) $row['perBilled'], $unitCosts)],
                        ['name' => 'Per m³ pumped', 'color' => ChartColours::PUMPED, 'values' => array_map(fn ($row) => $row['perExtracted'] === null ? null : (float) $row['perExtracted'], $unitCosts)],
                    ]" />
            @endif
            <a href="{{ route('admin.plant.index') }}" wire:navigate class="ba-touch-link mt-3 inline-flex text-sm font-medium text-accent hover:underline">Plant log, month by month</a>
        </section>
</div>
