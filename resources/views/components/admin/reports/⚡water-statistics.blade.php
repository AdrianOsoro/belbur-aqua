<?php

use App\Models\SourceMeter;
use App\Queries\WaterBalance;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    #[Url]
    public string $month = '';

    public function mount(WaterBalance $balance): void
    {
        if (! $this->validMonth($this->month)) {
            $this->month = ($balance->latestMonthWithData() ?? BusinessDate::today()->startOfMonth())->format('Y-m');
        }
    }

    public function updatedMonth(): void
    {
        if (! $this->validMonth($this->month)) {
            $this->month = BusinessDate::today()->format('Y-m');
        }
    }

    /** @param  list<array<string, mixed>>  $months */
    private function firstWithData(array $months, callable $hasData): int
    {
        foreach ($months as $i => $month) {
            if ($hasData($month)) {
                return $i;
            }
        }

        return max(0, count($months) - 1);
    }

    private function validMonth(string $month): bool
    {
        return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1 && $month <= BusinessDate::today()->format('Y-m');
    }

    /** @return array<string, mixed> */
    public function with(WaterBalance $balance): array
    {
        $period = CarbonImmutable::createFromFormat('!Y-m', $this->month)->startOfMonth();
        $history = $balance->months($period->subMonths(11), $period);
        $billing = $balance->billing($period->subMonths(5), $period);

        $selected = end($history);
        $billingNow = end($billing);
        // Trends start at the first month with any data, so empty months before go-live do not
        // read as zero use; the selected month is always kept.
        $history = array_slice($history, $this->firstWithData($history, fn ($m) => $m['complete'] || $m['hasBills']));
        $billing = array_slice($billing, $this->firstWithData($billing, fn ($m) => $m['bills'] > 0));

        return [
            'period' => $period,
            'selected' => $selected,
            'history' => $history,
            'billing' => $billing,
            'billingNow' => $billingNow,
            'zones' => $balance->byZone($period),
            'bands' => $balance->usageBands($period),
            'maxMonth' => BusinessDate::today()->format('Y-m'),
            'hasSourceMeters' => SourceMeter::query()->whereHas('readings')->exists(),
        ];
    }
};
?>

@php
    use App\Support\ChartScale;
    use App\Support\Decimal;

    // Chart colours, validated for colour-blind separation on white (dataviz validator):
    // water in = blue, billed/collected = teal, domestic = violet, losses = yellow and red.
    $colors = [
        'extracted' => '#2a78d6',
        'billed' => '#0d9488',
        'domestic' => '#6250d6',
        'distribution' => '#eda100',
        'transmission' => '#e34948',
        // Money has its own pair, so "billed" is not teal in one chart and blue in the next.
        'moneyBilled' => '#64748b',
        'moneyPaid' => '#15803d',
    ];
    $n = fn (?string $v) => $v === null ? null : (float) $v;
    $s = $selected;
    $nrw = $s['nrw'];
    $nrwLevel = match (true) {
        $nrw === null => null,
        // Below zero means more was billed than pumped: wrong readings, not a good month.
        $nrw < 0 => ['label' => 'Check readings', 'color' => 'red'],
        $nrw <= 25 => ['label' => 'Good', 'color' => 'green'],
        $nrw <= 40 => ['label' => 'Needs attention', 'color' => 'amber'],
        default => ['label' => 'High', 'color' => 'red'],
    };
    $collectionRate = Decimal::compare($billingNow['billed'], '0') > 0 ? round((float) $billingNow['paid'] / (float) $billingNow['billed'] * 100, 1) : null;
    $monthLabels = collect($history)->map(fn ($m) => $m['period']->format('M Y'))->all();

    // Where the extracted water went. Without a bulk meter reading the loss cannot be split.
    $parts = [['label' => 'Billed to households', 'value' => (float) $s['billed'], 'color' => $colors['billed'], 'ink' => '#ffffff']];
    if ($s['domestic'] !== null) {
        $parts[] = ['label' => 'Domestic homestead', 'value' => (float) $s['domestic'], 'color' => $colors['domestic'], 'ink' => '#ffffff'];
    }
    if ($s['distributionLoss'] !== null && $s['transmissionLoss'] !== null) {
        $parts[] = ['label' => 'Distribution loss', 'value' => max(0, (float) $s['distributionLoss']), 'color' => $colors['distribution'], 'ink' => '#0b0b0b'];
        $parts[] = ['label' => 'Transmission loss', 'value' => max(0, (float) $s['transmissionLoss']), 'color' => $colors['transmission'], 'ink' => '#ffffff'];
    } elseif ($s['totalLoss'] !== null) {
        $parts[] = ['label' => 'Water lost', 'value' => max(0, (float) $s['totalLoss']), 'color' => $colors['transmission'], 'ink' => '#ffffff'];
    }
@endphp

<div class="space-y-6">
    <x-ui.page-header title="Water statistics" description="How much water was pumped, billed and lost, and how the money followed it. Figures come from the source meters and every customer's bills.">
        <x-slot:actions>
            <div class="flex flex-wrap items-end gap-2">
                <div class="w-44"><flux:input type="month" wire:model.live="month" label="Month" :max="$maxMonth" /></div>
                <flux:button icon="arrow-up-circle" :href="route('readings.source')" wire:navigate>Source meters</flux:button>
            </div>
        </x-slot:actions>
    </x-ui.page-header>

    @if (! $hasSourceMeters)
        <x-ui.notice variant="info">
            No source meter readings yet, so extraction and water loss cannot be worked out. Record the borehole, domestic and bulk supply readings each month on the Source meters screen.
            <x-slot:actions><flux:button size="sm" :href="route('readings.source')" wire:navigate>Record source readings</flux:button></x-slot:actions>
        </x-ui.notice>
    @elseif (! $s['complete'])
        <x-ui.notice variant="warning">The borehole meter has no reading for {{ $period->format('F Y') }}, so water loss for this month cannot be worked out yet.</x-ui.notice>
    @endif
    @if (! \App\Support\ReadingRound::isDone($period))
        <x-ui.notice variant="info">{{ $period->format('F Y') }} is still being read (the round is done from {{ \App\Support\ReadingRound::doneFrom($period)->format('j F') }}), so its figures are incomplete.</x-ui.notice>
    @endif
    @foreach ($s['warnings'] as $warning)
        <x-ui.notice variant="warning">{{ $warning }}</x-ui.notice>
    @endforeach
    @if ($s['confidence'] === 'provisional')
        {{-- Why the loss is only an estimate this month (WaterBalance: firm needs coverage and few estimates). --}}
        <x-ui.notice variant="info">
            <strong>Provisional figures for {{ $period->format('F Y') }}:</strong>
            <ul class="mt-1 list-disc pl-5">@foreach ($s['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
        </x-ui.notice>
    @endif

    {{-- Headline figures for the month --}}
    <section aria-label="{{ $period->format('F Y') }} at a glance" class="grid grid-cols-[minmax(0,1fr)] gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-zinc-200 bg-white p-5">
            <div class="flex items-center gap-2 text-sm font-medium text-zinc-500"><span class="size-2.5 rounded-sm" style="background: {{ $colors['extracted'] }}" aria-hidden="true"></span>Water extracted</div>
            <div class="mt-2 text-2xl font-semibold text-zinc-900">{{ ChartScale::format($n($s['extracted']), 'm3') }}</div>
            <div class="mt-1 text-xs text-zinc-500">Pumped from the borehole</div>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-5">
            <div class="flex items-center gap-2 text-sm font-medium text-zinc-500"><span class="size-2.5 rounded-sm" style="background: {{ $colors['billed'] }}" aria-hidden="true"></span>Billed to households</div>
            <div class="mt-2 text-2xl font-semibold text-zinc-900">{{ ChartScale::format((float) $s['billed'], 'm3') }}</div>
            <div class="mt-1 text-xs text-zinc-500">Used in {{ $period->format('F') }}: {{ ChartScale::format((float) $s['billedMeasured'], 'm3') }} read, {{ ChartScale::format((float) $s['billedEstimated'], 'm3') }} estimated</div>
            @if ($s['coverage'] !== null)
                <div class="mt-1 text-xs text-zinc-500">{{ number_format($s['connectionsBilled']) }} of {{ number_format($s['connectionsExpected']) }} connections billed ({{ ChartScale::format($s['coverage'], 'pct') }})</div>
            @endif
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-5">
            <div class="flex items-center gap-2 text-sm font-medium text-zinc-500"><span class="size-2.5 rounded-sm" style="background: {{ $colors['transmission'] }}" aria-hidden="true"></span>Non-revenue water</div>
            <div class="mt-2 flex flex-wrap items-baseline gap-2">
                <span class="text-2xl font-semibold text-zinc-900">{{ ChartScale::format($nrw, 'pct') }}</span>
                @if ($nrwLevel)<flux:badge size="sm" :color="$nrwLevel['color']">{{ $nrwLevel['label'] }}</flux:badge>@endif
                @if ($s['confidence'] === 'firm')<flux:badge size="sm" color="zinc">Firm</flux:badge>
                @elseif ($s['confidence'] === 'provisional')<flux:badge size="sm" color="zinc" variant="outline">Provisional</flux:badge>@endif
            </div>
            <div class="mt-1 text-xs text-zinc-500">{{ ChartScale::format($n($s['totalLoss']), 'm3') }} pumped but not billed · lower is better</div>
            @if ($s['nrw3'] !== null)
                <div class="mt-1 text-xs text-zinc-500">Last 3 months: {{ ChartScale::format($s['nrw3'], 'pct') }}</div>
            @endif
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-5">
            <div class="text-sm font-medium text-zinc-500">Bills paid</div>
            <div class="mt-2 text-2xl font-semibold text-zinc-900">{{ ChartScale::format($collectionRate, 'pct') }}</div>
            <div class="mt-1 text-xs text-zinc-500"><x-ui.money :amount="$billingNow['paid']" /> of <x-ui.money :amount="$billingNow['billed']" /> · {{ number_format($billingNow['paidBills']) }} of {{ number_format($billingNow['bills']) }} paid in full</div>
        </div>
    </section>

    {{-- Where the water went --}}
    <section class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="flow-heading">
        <div>
            <flux:heading level="2" id="flow-heading" size="lg">Where the water went in {{ $period->format('F Y') }}</flux:heading>
            <flux:text class="mt-1">From the borehole, through storage and the bulk supply meter, to customers' taps.</flux:text>
        </div>
        <x-chart.water-flow :balance="$s" :colors="$colors" />
        @if ($s['complete'] && (float) $s['extracted'] > 0)
            <div class="space-y-2">
                <div class="text-sm font-medium text-zinc-700">Share of the {{ ChartScale::format($n($s['extracted']), 'm3') }} extracted</div>
                <x-chart.segmented :parts="$parts" :total="(float) $s['extracted']" caption="Share of water extracted in {{ $period->format('F Y') }}" />
            </div>
        @endif
        @if ($s['bulk'] === null && $s['complete'])
            <flux:text class="text-xs">No bulk supply reading this month, so the loss between the tanks and customers cannot be split into transmission and distribution loss.</flux:text>
        @endif
    </section>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 xl:grid-cols-2">
        <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="trend-heading">
            <div>
                <flux:heading level="2" id="trend-heading" size="lg">Extracted and billed, last {{ count($history) }} {{ Str::plural('month', count($history)) }}</flux:heading>
                <flux:text class="mt-1">The gap between the lines is water that earned nothing.</flux:text>
            </div>
            <x-chart.line :labels="$monthLabels" unit="m3" caption="Water extracted and billed by month (m³)"
                :series="[
                    ['name' => 'Extracted', 'color' => $colors['extracted'], 'values' => collect($history)->map(fn ($m) => $n($m['extracted']))->all()],
                    ['name' => 'Billed to households', 'color' => $colors['billed'], 'values' => collect($history)->map(fn ($m) => $m['hasBills'] ? (float) $m['billed'] : null)->all()],
                ]" />
        </section>

        <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="nrw-heading">
            <div>
                <flux:heading level="2" id="nrw-heading" size="lg">Non-revenue water, last {{ count($history) }} {{ Str::plural('month', count($history)) }}</flux:heading>
                <flux:text class="mt-1">Share of extracted water that was never billed. Lower is better.</flux:text>
            </div>
            <x-chart.columns :labels="$monthLabels" unit="pct" caption="Non-revenue water by month (%)" :highlight="count($history) - 1"
                :series="[['name' => 'Non-revenue water', 'color' => $colors['transmission'], 'values' => collect($history)->map(fn ($m) => $m['nrw'])->all()]]" />
        </section>
    </div>

    <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="money-heading">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <flux:heading level="2" id="money-heading" size="lg">Billed and paid, last {{ count($billing) }} {{ Str::plural('month', count($billing)) }}</flux:heading>
                <flux:text class="mt-1">Each month's water bills and how much of them has been paid so far.</flux:text>
            </div>
            <dl class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                <div><dt class="text-xs text-zinc-500">Billed for {{ $period->format('F') }}</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$billingNow['billed']" /></dd></div>
                <div><dt class="text-xs text-zinc-500">Paid</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$billingNow['paid']" /></dd></div>
                <div><dt class="text-xs text-zinc-500">Still owed</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$billingNow['outstanding']" /></dd></div>
            </dl>
        </div>
        <x-chart.columns :labels="collect($billing)->map(fn ($m) => $m['period']->format('M Y'))->all()" unit="kes" caption="Water bills and payments by month (KES)" :highlight="count($billing) - 1"
            :series="[
                ['name' => 'Billed', 'color' => $colors['moneyBilled'], 'values' => collect($billing)->map(fn ($m) => (float) $m['billed'])->all()],
                ['name' => 'Paid', 'color' => $colors['moneyPaid'], 'values' => collect($billing)->map(fn ($m) => (float) $m['paid'])->all()],
            ]" />
    </section>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 xl:grid-cols-2">
        <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="zone-heading">
            <div>
                <flux:heading level="2" id="zone-heading" size="lg">Water billed by zone, {{ $period->format('F Y') }}</flux:heading>
                <flux:text class="mt-1">Largest first.</flux:text>
            </div>
            <x-chart.bars :rows="collect($zones)->map(fn ($z) => ['label' => $z['zone'], 'value' => (float) $z['m3'], 'note' => $z['connections'].' '.Str::plural('connection', $z['connections'])])->all()"
                :color="$colors['billed']" unit="m3" name="Billed (m³)" label-heading="Zone" caption="Water billed by zone in {{ $period->format('F Y') }}" />
        </section>

        <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="usage-heading">
            <div>
                <flux:heading level="2" id="usage-heading" size="lg">How much households used, {{ $period->format('F Y') }}</flux:heading>
                <flux:text class="mt-1">Number of bills by water used (m³).</flux:text>
            </div>
            <x-chart.columns :labels="collect($bands)->pluck('label')->all()" unit="count" label-heading="Water used (m³)" caption="Bills by water used in {{ $period->format('F Y') }}"
                :series="[['name' => 'Bills', 'color' => $colors['billed'], 'values' => collect($bands)->map(fn ($b) => (float) $b['bills'])->all()]]" />
        </section>
    </div>
</div>
