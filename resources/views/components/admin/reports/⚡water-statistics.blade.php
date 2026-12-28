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
        $balance = $balance->withEarlier();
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
        $balance = $balance->withEarlier();
        $period = CarbonImmutable::createFromFormat('!Y-m', $this->month)->startOfMonth();
        $history = $balance->months($period->subMonths(11), $period);
        // A year of billing, like the water history: the lost-water cost and collection charts need every month;
        // the billed-and-paid chart shows the last six.
        $billingYear = $balance->billing($period->subMonths(11), $period);
        $billing = array_slice($billingYear, -6);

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
            'billingYear' => $billingYear,
            'zones' => $balance->byZone($period),
            'lines' => $balance->lines($period),
            'bands' => $balance->usageBands($period),
            'hasSourceMeters' => SourceMeter::query()->whereHas('readings')->exists(),
        ];
    }
};
?>

@php
    use App\Support\ChartColours;
    use App\Support\ChartScale;
    use App\Support\Decimal;

    // Chart colours, validated for colour-blind separation on white (dataviz validator):
    // water in = blue, billed/collected = teal, domestic = grey-blue, losses = yellow and red.
    $colors = [
        'extracted' => '#2a78d6',
        'billed' => '#0d9488',
        // Grey-blue, not violet: beside the blue for pumped water the two were hard to tell apart (dataviz validator).
        'domestic' => '#64748b',
        'distribution' => '#eda100',
        'transmission' => '#e34948',
        // Money has its own pair, so "billed" is not teal in one chart and blue in the next.
        'moneyBilled' => ChartColours::BILLED,
        'moneyPaid' => ChartColours::MONEY_IN,
        // De-emphasis grey for "the other months" in an emphasis chart. At 2.5:1 it is below 3:1 by design (it
        // recedes); every value it carries is also in the tooltip and the table view (dataviz relief rule).
        'context' => '#a1a1aa',
        // Usage bands are ordered, so they take a one-hue light-to-dark ramp. dataviz --ordinal passes (monotone,
        // steps ≥ 0.06 apart, light end 2.42:1 ≥ the 2:1 floor); below 3:1, so the tooltip and table give relief.
        'ordinal' => ['#14b8a6', '#0d9488', '#0f766e', '#0c5c56', '#0a4440', '#042f2e'],
    ];
    $n = fn (?string $v) => $v === null ? null : (float) $v;
    // Keeps "13.2 m³ each" on one line in a zone's note (it broke as "13.2 / m³ each" on a phone).
    $nbsp = "\u{00A0}";
    $s = $selected;
    $nrw = $s['nrw'];
    // Status always has an icon and a word, never colour alone (dataviz).
    $nrwLevel = match (true) {
        $nrw === null => null,
        // Below zero means more was billed than pumped: wrong readings, not a good month.
        $nrw < 0 => ['label' => 'Check readings', 'color' => 'red', 'icon' => 'exclamation-triangle'],
        $nrw <= 25 => ['label' => 'Good', 'color' => 'green', 'icon' => 'check-circle'],
        $nrw <= 40 => ['label' => 'Needs attention', 'color' => 'amber', 'icon' => 'exclamation-triangle'],
        default => ['label' => 'High', 'color' => 'red', 'icon' => 'exclamation-triangle'],
    };
    // Short axis labels ("Jan"), full names for tooltips, tables and screen readers ("January 2026"): "Jan 2…" was
    // all a 12-month axis could show, so March, May, June and July looked alike.
    $monthLabels = collect($history)->map(fn ($m) => $m['period']->format('M'))->all();
    $monthTitles = collect($history)->map(fn ($m) => $m['period']->format('F Y'))->all();
    $previous = count($history) >= 2 ? $history[count($history) - 2] : null;
    $prevName = $previous ? $previous['period']->format('F') : null;
    // A change against last month, as text and a direction; $goodWhenUp says whether a rise is good news.
    $change = function (?float $now, ?float $before, ?bool $goodWhenUp, bool $points = false, ?string $beforeName = null) use ($prevName): array {
        $prevName = $beforeName ?? $prevName;
        if ($now === null || $before === null || $prevName === null || (! $points && $before == 0.0)) {
            return ['text' => null, 'tone' => 'neutral', 'up' => null];
        }
        $diff = $points ? round($now - $before, 1) : round(($now - $before) / abs($before) * 100);
        if ($diff == 0) {
            return ['text' => 'Same as '.$prevName, 'tone' => 'neutral', 'up' => null];
        }
        $up = $diff > 0;
        $amount = $points ? abs($diff).' points' : abs($diff).'%';

        return ['text' => $amount.' '.($up ? 'more' : 'less').' than '.$prevName, 'up' => $up,
            'tone' => $goodWhenUp === null ? 'neutral' : (($up === $goodWhenUp) ? 'good' : 'bad')];
    };
    $extractedDelta = $change($n($s['extracted']), $previous ? $n($previous['extracted']) : null, null);
    $billedDelta = $change($s['hasBills'] ? (float) $s['billed'] : null, ($previous && $previous['hasBills']) ? (float) $previous['billed'] : null, true);
    $nrwDelta = $change($nrw, $previous['nrw'] ?? null, false, true);
    // A month still being read set against a finished one is a partial-period comparison (data validation, 16 Nov):
    // its billed water and loss are "so far" and are not called good or bad yet.
    if (! \App\Support\ReadingRound::isDone($period)) {
        foreach (['billedDelta', 'nrwDelta'] as $which) {
            if ($$which['text'] !== null) {
                $$which = ['text' => $$which['text'].' so far', 'tone' => 'neutral', 'up' => $$which['up']];
            }
        }
    }
    $spark = fn (string $key) => collect($history)->map(fn ($m) => $m[$key] === null ? null : (float) $m[$key])->all();

    // What the lost water would have earned: the m³ not billed at this month's average water charge per m³
    // (standing fees left out). Live data, October 2026: about KES 181,000, nearly a whole month's billing.
    $rate = $billingNow['chargePerM3'];
    $lostKes = ($s['totalLoss'] !== null && $rate !== null && (float) $s['totalLoss'] > 0) ? round((float) $s['totalLoss'] * $rate, -2) : null;
    // While the month is still being read, part of that "lost" water is only not billed yet (code review).
    $soFar = ! \App\Support\ReadingRound::isDone($period);

    // Collections are judged on the newest month whose bills are all past their due date: a month just billed
    // read "Bills paid 5.8%" (33% in the live sheet) and looked like a crisis when nothing was due yet.
    $collectRate = fn (array $m) => Decimal::compare($m['billed'], '0') > 0 ? round((float) $m['paid'] / (float) $m['billed'] * 100, 1) : null;
    $dueMonths = collect($billing)->filter(fn ($m) => $m['due'])->values();
    $collected = $dueMonths->last();
    $collectedBefore = $dueMonths->count() >= 2 ? $dueMonths[$dueMonths->count() - 2] : null;
    $collectedDelta = $collected && $collectedBefore
        ? $change($collectRate($collected), $collectRate($collectedBefore), true, true, $collectedBefore['period']->format('F'))
        : ['text' => null, 'tone' => 'neutral', 'up' => null];
    $billingNowDue = $billingNow['due'];

    // Month by month, over the same months as the water history: what the lost water cost (its m³ at that month's
    // average water charge) and how much of each month's bills was paid, for months whose bills are all due.
    $billingByMonth = collect($billingYear)->keyBy(fn ($m) => $m['period']->format('Y-m'));
    $lostCost = collect($history)->map(function ($m) use ($billingByMonth) {
        $rateThen = $billingByMonth[$m['period']->format('Y-m')]['chargePerM3'] ?? null;

        // A month that billed more than was pumped (bad readings) is unknown, not "KES 0 lost".
        return ($m['totalLoss'] !== null && $rateThen !== null && (float) $m['totalLoss'] >= 0) ? round((float) $m['totalLoss'] * $rateThen, -2) : null;
    })->all();
    $dueRate = collect($history)->map(function ($m) use ($billingByMonth, $collectRate) {
        $b = $billingByMonth[$m['period']->format('Y-m')] ?? null;

        return ($b && $b['due']) ? $collectRate($b) : null;
    })->all();
    $lastDue = collect($dueRate)->filter(fn ($v) => $v !== null)->keys()->last();

    // One plain sentence per section (x-ui.takeaway): what the chart says for the chosen month.
    $monthName = $period->format('F');
    $extractedNow = $n($s['extracted']);
    $billedShare = $s['complete'] && $extractedNow > 0 && $s['hasBills'] ? round((float) $s['billed'] / $extractedNow * 100) : null;
    $lostShare = $s['complete'] && $extractedNow > 0 && $s['totalLoss'] !== null ? round(max(0, (float) $s['totalLoss']) / $extractedNow * 100) : null;
    $billingTotals = collect($billing)->reduce(fn (array $t, array $m) => [$t[0] + (float) $m['billed'], $t[1] + (float) $m['paid']], [0.0, 0.0]);
    $paidShare = $billingTotals[0] > 0 ? round($billingTotals[1] / $billingTotals[0] * 100) : null;
    $topZone = collect($zones)->sortByDesc(fn ($z) => (float) $z['m3'])->first();
    $bandBills = (int) collect($bands)->sum('bills');
    $topBand = collect($bands)->sortByDesc(fn ($b) => (int) $b['bills'])->first();

    // Where the extracted water went, as a sum: what was pumped, each use or loss taken away, what reached a bill.
    // Without a bulk meter reading the loss cannot be split. Only when the loss is known, or the sum would not add up.
    $steps = [];
    if ($s['complete'] && $extractedNow > 0 && $s['totalLoss'] !== null) {
        $ofPumped = fn (string $m3): string => round((float) $m3 / $extractedNow * 100).'%';
        $step = fn (string $label, string $kind, string $m3, string $color, ?string $note = null): array => ['label' => $label, 'kind' => $kind,
            'value' => (float) $m3, 'color' => $color, 'share' => $kind === 'total' || (float) $m3 < 0 ? null : $ofPumped($m3), 'note' => (float) $m3 < 0 ? 'Below zero: check the readings' : $note];
        $steps[] = $step('Pumped from the borehole', 'total', $s['extracted'], $colors['extracted']);
        if ($s['domestic'] !== null) {
            $steps[] = $step('Domestic homestead', 'minus', $s['domestic'], $colors['domestic'], 'Used on purpose');
        }
        if ($s['bulk'] !== null && $s['distributionLoss'] !== null && $s['transmissionLoss'] !== null) {
            $steps[] = $step('Transmission loss', 'minus', $s['transmissionLoss'], $colors['transmission'], 'Between borehole and tanks');
            $steps[] = $step('Left the storage tanks', 'subtotal', $s['bulk'], $colors['extracted'], 'Bulk supply out');
            $steps[] = $step('Distribution loss', 'minus', $s['distributionLoss'], $colors['distribution'], 'Between tanks and customers');
        } else {
            $steps[] = $step('Water lost', 'minus', $s['totalLoss'], $colors['transmission'], 'Pumped but not billed');
        }
        $steps[] = $step('Billed to households', 'left', $s['billed'], $colors['billed']);
    }
@endphp

{{-- While another month loads, the current figures stay in place, dimmed: no blank flash or layout jump. --}}
<div class="space-y-6 transition-opacity" wire:loading.class="opacity-60" wire:target="month">
    <x-ui.page-header title="Water statistics" description="How much water was pumped, billed and lost, and how the money followed it. Figures come from the source meters and every customer's bills.">
        <x-slot:actions>
            <div class="flex flex-wrap items-end gap-2">
                <x-ui.month-select wire:model.live="month" :selected="$month" />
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

    <x-ui.from-sheet :from="$history[0]['period'] ?? null" />

    {{-- Headline figures for the month: each with its change on last month and a 12-month trend. --}}
    <section aria-label="{{ $period->format('F Y') }} at a glance" class="grid grid-cols-[minmax(0,1fr)] gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-ui.stat size="lg" hint="Pumped from the borehole" :delta="$extractedDelta['text']" :delta-tone="$extractedDelta['tone']" :delta-up="$extractedDelta['up']">
            <x-slot:label><span class="inline-block size-2.5 rounded-sm align-middle" style="background: {{ $colors['extracted'] }}" aria-hidden="true"></span> Water extracted</x-slot:label>
            {{ ChartScale::format($n($s['extracted']), 'm3') }}
            <x-slot:footer><x-chart.sparkline :values="$spark('extracted')" :color="$colors['extracted']" :titles="$monthTitles" :summary="'Water extracted over the last '.count($history).' months'" /></x-slot:footer>
        </x-ui.stat>
        <x-ui.stat size="lg" :delta="$billedDelta['text']" :delta-tone="$billedDelta['tone']" :delta-up="$billedDelta['up']">
            <x-slot:label><span class="inline-block size-2.5 rounded-sm align-middle" style="background: {{ $colors['billed'] }}" aria-hidden="true"></span> Billed to households</x-slot:label>
            {{ ChartScale::format((float) $s['billed'], 'm3') }}
            <x-slot:hint>{{ number_format($s['connectionsBilled']).($s['connectionsExpected'] ? ' of '.number_format($s['connectionsExpected']) : '') }} connections billed{{ $s['coverage'] !== null ? ' ('.ChartScale::format($s['coverage'], 'pct').')' : '' }} · {{ ChartScale::format((float) $s['billedEstimated'], 'm3') }} estimated</x-slot:hint>
            <x-slot:footer><x-chart.sparkline :values="collect($history)->map(fn ($m) => $m['hasBills'] ? (float) $m['billed'] : null)->all()" :color="$colors['billed']" :titles="$monthTitles" :summary="'Water billed over the last '.count($history).' months'" /></x-slot:footer>
        </x-ui.stat>
        <x-ui.stat size="lg" :delta="$nrwDelta['text']" :delta-tone="$nrwDelta['tone']" :delta-up="$nrwDelta['up']">
            <x-slot:label><span class="inline-block size-2.5 rounded-sm align-middle" style="background: {{ $colors['transmission'] }}" aria-hidden="true"></span> Non-revenue water</x-slot:label>
            {{ ChartScale::format($nrw, 'pct') }}
            @if ($nrwLevel)<flux:badge size="sm" :color="$nrwLevel['color']" :icon="$nrwLevel['icon']" class="align-middle">{{ $nrwLevel['label'] }}</flux:badge>@endif
            @if ($s['confidence'] === 'firm')<flux:badge size="sm" color="zinc" icon="check-circle" class="align-middle">Firm</flux:badge>
            @elseif ($s['confidence'] === 'provisional')<flux:badge size="sm" color="zinc" variant="outline" icon="information-circle" class="align-middle">Provisional</flux:badge>@endif
            <x-slot:hint>{{ ChartScale::format($n($s['totalLoss']), 'm3') }} pumped but not billed{{ $soFar ? ' so far' : '' }}{{ $lostKes !== null ? ', about' : '' }} @if ($lostKes !== null)<strong class="font-semibold text-zinc-900"><x-ui.money :amount="(string) $lostKes" whole /></strong> of water at this month's average of <x-ui.money :amount="(string) $rate" whole /> per m³ @endif</x-slot:hint>
            <x-slot:footer>
                @if ($s['nrw3'] !== null)<span class="mb-1 block text-zinc-600">Last 3 months: {{ ChartScale::format($s['nrw3'], 'pct') }}</span>@endif
                <x-chart.sparkline :values="$spark('nrw')" :color="$colors['transmission']" :titles="$monthTitles" unit="pct" :summary="'Non-revenue water over the last '.count($history).' months'" />
            </x-slot:footer>
        </x-ui.stat>
        @if ($collected)
            {{-- The newest month whose bills are all past due; the month on screen, if newer, is "so far" underneath. --}}
            <x-ui.stat size="lg" :label="'Bills paid, '.$collected['period']->format('F')" :delta="$collectedDelta['text']" :delta-tone="$collectedDelta['tone']" :delta-up="$collectedDelta['up']">
                {{ ChartScale::format($collectRate($collected), 'pct') }}
                <x-slot:hint><x-ui.money :amount="$collected['paid']" whole /> of <x-ui.money :amount="$collected['billed']" whole /> · {{ number_format($collected['paidBills']) }} of {{ number_format($collected['bills']) }} in full · all due by {{ $collected['dueBy']->format('j M') }}</x-slot:hint>
                @if (! $billingNowDue && $billingNow['bills'] > 0)
                    <x-slot:footer><span class="text-zinc-600">{{ $period->format('F') }} so far: {{ ChartScale::format($collectRate($billingNow), 'pct') }} (due by {{ $billingNow['dueBy']->format('j M') }})</span></x-slot:footer>
                @endif
            </x-ui.stat>
        @else
            <x-ui.stat size="lg" :label="'Bills paid so far, '.$period->format('F')">
                {{ ChartScale::format($collectRate($billingNow), 'pct') }}
                <x-slot:hint>@if ($billingNow['bills'] > 0)<x-ui.money :amount="$billingNow['paid']" /> of <x-ui.money :amount="$billingNow['billed']" /> · {{ number_format($billingNow['paidBills']) }} of {{ number_format($billingNow['bills']) }} paid in full · not all due until {{ $billingNow['dueBy']?->format('j M') }}, so not yet a collection rate @else No bills this month @endif</x-slot:hint>
            </x-ui.stat>
        @endif
    </section>

    {{-- Where the water went --}}
    <section class="space-y-5 rounded-xl border border-line bg-white p-5" aria-labelledby="flow-heading">
        <div>
            <flux:heading level="2" id="flow-heading" size="lg">Where the water went in {{ $period->format('F Y') }}</flux:heading>
        <x-ui.takeaway :period="$period->format('F Y')" unit="m³">
            @if ($billedShare !== null){{ $billedShare }}% of the water extracted was billed to customers{{ $lostShare !== null ? '; '.$lostShare.'% was lost on the way' : '' }}{{ $soFar ? ' (month still being read)' : '' }}.@else Waiting for {{ $monthName }}'s source meter readings and bills. @endif
        </x-ui.takeaway>
            <flux:text class="mt-1">From the borehole, through storage and the bulk supply meters, to customers' taps.</flux:text>
        </div>
        @if ($steps !== [])
            <x-chart.waterfall :rows="$steps" unit="m3" share-of="of pumped" :caption="'Water pumped in '.$period->format('F Y').', each use and loss taken away from it, and what was billed.'" />
        @else
            <x-chart.water-flow :balance="$s" :colors="$colors" />
        @endif
        @if ($lostKes !== null)
            <p class="text-sm text-zinc-700">
                <strong class="font-semibold text-zinc-900">{{ ChartScale::format($n($s['totalLoss']), 'm3') }} never reached a bill{{ $soFar ? ' so far' : '' }}</strong>: about <x-ui.money :amount="(string) $lostKes" whole /> at this month's average water charge of <x-ui.money :amount="(string) $rate" whole /> per m³, set against <x-ui.money :amount="$billingNow['billed']" whole /> billed.
                @if ($soFar)The month is still being read, so part of this is water not billed yet.@endif
            </p>
        @endif
        @if ($s['bulk'] === null && $s['complete'])
            <flux:text class="text-xs">The bulk supply for this month is not known, so the loss between the tanks and customers cannot be split into transmission and distribution loss.</flux:text>
        @endif
        @if ($lines !== [])
            <div>
                <h3 class="text-sm font-medium text-zinc-700">Lost on each bulk supply line</h3>
                <div class="ba-tablewrap mt-2">
                    <table class="ba-table ba-table-stack">
                        <caption class="sr-only">Water supplied, billed and lost on each bulk supply line in {{ $period->format('F Y') }}</caption>
                        <thead><tr><th scope="col">Line</th><th scope="col" class="text-right">Left the tanks</th><th scope="col" class="text-right">Billed</th><th scope="col" class="text-right">Lost</th></tr></thead>
                        <tbody>
                            @foreach ($lines as $line)
                                <tr>
                                    <td data-label="Line" class="font-medium">{{ $line['name'] }}</td>
                                    <td data-label="Left the tanks" class="text-right tabular-nums">{{ ChartScale::format((float) $line['supplied'], 'm3') }}</td>
                                    <td data-label="Billed" class="text-right tabular-nums">{{ ChartScale::format((float) $line['billed'], 'm3') }}</td>
                                    <td data-label="Lost" class="text-right tabular-nums">
                                        @if ((float) $line['loss'] < 0)
                                            <span class="text-amber-800">Billed more than supplied: check the readings</span>
                                        @else
                                            <span class="font-semibold">{{ ChartScale::format((float) $line['loss'], 'm3') }}</span>@if ($line['percent'] !== null) <span class="text-zinc-500">· {{ round($line['percent']) }}%</span>@endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </section>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 xl:grid-cols-2">
        <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="trend-heading">
            <div>
                <flux:heading level="2" id="trend-heading" size="lg">Extracted and billed, last {{ count($history) }} {{ Str::plural('month', count($history)) }}</flux:heading>
            <x-ui.takeaway :period="'To '.$period->format('F Y')" unit="m³">
                Extracted: {{ $extractedDelta['text'] ?? 'no earlier month to compare' }}. Billed: {{ $billedDelta['text'] ?? 'no earlier month to compare' }}.
            </x-ui.takeaway>
                <flux:text class="mt-1">The shaded gap between the lines is water that earned nothing (the homestead's own small use sits inside it).</flux:text>
            </div>
            <x-chart.line :labels="$monthLabels" :titles="$monthTitles" unit="m3" compare :partial="$soFar" caption="Water extracted and billed by month (m³)"
                :gap="['name' => 'Not billed (the gap)', 'color' => $colors['transmission'], 'values' => collect($history)->map(fn ($m) => $m['totalLoss'] === null ? null : (float) $m['totalLoss'])->all()]"
                :series="[
                    ['name' => 'Extracted', 'color' => $colors['extracted'], 'values' => collect($history)->map(fn ($m) => $n($m['extracted']))->all()],
                    ['name' => 'Billed to households', 'color' => $colors['billed'], 'values' => collect($history)->map(fn ($m) => $m['hasBills'] ? (float) $m['billed'] : null)->all()],
                ]" />
        </section>

        <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="nrw-heading">
            <div>
                <flux:heading level="2" id="nrw-heading" size="lg">Non-revenue water, last {{ count($history) }} {{ Str::plural('month', count($history)) }}</flux:heading>
            <x-ui.takeaway :period="'To '.$period->format('F Y')" unit="%">
                @if ($nrw !== null){{ round($nrw) }}% never billed in {{ $monthName }} ({{ strtolower($nrwLevel['label']) }}){{ $nrwDelta['text'] ? ', '.$nrwDelta['text'] : '' }}.@else Not known for {{ $monthName }} until its readings and bills are in. @endif
            </x-ui.takeaway>
                <flux:text class="mt-1">Share of extracted water that was never billed. Lower is better; {{ $period->format('F') }} is highlighted.</flux:text>
            </div>
            {{-- Emphasis, not alarm: the chosen month in the loss colour, the others grey. A bar's height already says
                 how bad a month was; every bar in red said "bad" even at 6%. The line is the "Good" mark on the tile. --}}
            <x-chart.columns :labels="$monthLabels" :titles="$monthTitles" unit="pct" compare :partial="$soFar" caption="Non-revenue water by month (%)" :highlight="count($history) - 1" cap-value
                :target="['value' => 25, 'label' => 'Good: 25% or less']"
                :series="[['name' => 'Non-revenue water', 'color' => $colors['transmission'], 'values' => collect($history)->map(fn ($m) => $m['nrw'])->all(),
                    'colors' => collect($history)->keys()->map(fn ($i) => $i === count($history) - 1 ? $colors['transmission'] : $colors['context'])->all()]]" />
        </section>
    </div>

    {{-- Is it getting better? The loss in money, and collections, month by month (two charts: two scales, never one
         chart with two axes). --}}
    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 xl:grid-cols-2">
        <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="lost-cost-heading">
            <div>
                <flux:heading level="2" id="lost-cost-heading" size="lg">What the lost water cost, by month</flux:heading>
            <x-ui.takeaway :period="'To '.$period->format('F Y')" unit="KES">
                @if ($lostKes !== null)About <x-ui.money :amount="(string) $lostKes" whole /> of water lost in {{ $monthName }}{{ $soFar ? ' so far' : '' }}.@else {{ $monthName }} cannot be costed yet. @endif
            </x-ui.takeaway>
                <flux:text class="mt-1">Water pumped but never billed, at each month's average water charge per m³. {{ $period->format('F') }} is highlighted.</flux:text>
            </div>
            @if (collect($lostCost)->filter(fn ($v) => $v !== null)->isEmpty())
                <x-ui.empty title="No month to cost yet">A month is costed once its borehole reading and its bills are both in.</x-ui.empty>
            @else
                <x-chart.columns :labels="$monthLabels" :titles="$monthTitles" unit="kes" compare :partial="$soFar" caption="Value of water lost by month (KES)" :highlight="count($history) - 1" cap-value
                    :series="[['name' => 'Water lost (KES)', 'color' => $colors['transmission'], 'values' => $lostCost,
                        'colors' => collect($history)->keys()->map(fn ($i) => $i === count($history) - 1 ? $colors['transmission'] : $colors['context'])->all()]]" />
            @endif
        </section>

        <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="collection-heading">
            <div>
                <flux:heading level="2" id="collection-heading" size="lg">Bills paid, by bill month</flux:heading>
            <x-ui.takeaway :period="$collected ? $collected['period']->format('F Y') : 'No month due yet'" unit="%">
                @if ($collected){{ round((float) $collectRate($collected)) }}% of {{ $collected['period']->format('F') }}'s bills are paid{{ $collectedDelta['text'] ? ', '.$collectedDelta['text'] : '' }}.@else No month's bills are all past due yet. @endif
            </x-ui.takeaway>
                <flux:text class="mt-1">Share of each month's bills paid, once all of them are past due; a month still due shows no bar yet. Payments go to each customer's oldest charges first.</flux:text>
            </div>
            @if ($lastDue === null)
                <x-ui.empty title="No month is fully due yet">A month appears once all its bills are past their due date.</x-ui.empty>
            @else
                <x-chart.columns :labels="$monthLabels" :titles="$monthTitles" unit="pct" compare caption="Share of bills paid by bill month (%)" :highlight="$lastDue" cap-value
                    :series="[['name' => 'Paid', 'color' => $colors['moneyPaid'], 'values' => $dueRate]]" />
            @endif
        </section>
    </div>

    <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="money-heading">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <flux:heading level="2" id="money-heading" size="lg">Billed and paid, last {{ count($billing) }} {{ Str::plural('month', count($billing)) }}</flux:heading>
                <x-ui.takeaway :period="'Last '.count($billing).' '.Str::plural('month', count($billing))" unit="KES">
                    @if ($paidShare !== null){{ $paidShare }}% of the water bills in these months has been paid so far.@else Nothing billed in these months. @endif
                </x-ui.takeaway>
                <flux:text class="mt-1">Each month's water bills and how much of them has been paid so far. The newest months are not all due yet.</flux:text>
            </div>
            <dl class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                <div><dt class="text-xs text-zinc-500">Billed for {{ $period->format('F') }}</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$billingNow['billed']" /></dd></div>
                <div><dt class="text-xs text-zinc-500">Paid</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$billingNow['paid']" /></dd></div>
                <div><dt class="text-xs text-zinc-500">Still owed</dt><dd class="font-semibold text-zinc-900"><x-ui.money :amount="$billingNow['outstanding']" /></dd></div>
            </dl>
        </div>
        <x-chart.columns :labels="collect($billing)->map(fn ($m) => $m['period']->format('M'))->all()" :titles="collect($billing)->map(fn ($m) => $m['period']->format('F Y'))->all()" unit="kes" caption="Water bills and payments by month (KES)" :highlight="count($billing) - 1"
            :series="[
                ['name' => 'Billed', 'color' => $colors['moneyBilled'], 'values' => collect($billing)->map(fn ($m) => (float) $m['billed'])->all()],
                ['name' => 'Paid', 'color' => $colors['moneyPaid'], 'values' => collect($billing)->map(fn ($m) => (float) $m['paid'])->all()],
            ]" :extra="[
                ['name' => 'Still owed', 'unit' => 'kes', 'values' => collect($billing)->map(fn ($m) => (float) $m['outstanding'])->all()],
                ['name' => 'Share paid', 'unit' => 'pct', 'values' => collect($billing)->map($collectRate)->all()],
            ]" />
    </section>

    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 xl:grid-cols-2">
        <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="zone-heading">
            <div>
                <flux:heading level="2" id="zone-heading" size="lg">Water billed by zone, {{ $period->format('F Y') }}</flux:heading>
            <x-ui.takeaway :period="$period->format('F Y')" unit="m³">
                @if ($topZone){{ $topZone['zone'] }} used the most: {{ ChartScale::format((float) $topZone['m3'], 'm3') }}.@else No bills by zone for {{ $monthName }} yet. @endif
            </x-ui.takeaway>
                <flux:text class="mt-1">Largest first, with each zone's use per connection: totals alone hide a zone where each household uses far more.</flux:text>
            </div>
            <x-chart.bars :rows="collect($zones)->map(fn ($z) => ['label' => $z['zone'], 'value' => (float) $z['m3'], 'note' => $z['connections'].' '.Str::plural('connection', $z['connections']).' · '.str_replace(' ', $nbsp, ChartScale::format($z['perConnection'], 'm3').' each')])->all()"
                :color="$colors['billed']" unit="m3" name="Billed (m³)" label-heading="Zone" caption="Water billed by zone in {{ $period->format('F Y') }}" />
        </section>

        <section class="space-y-4 rounded-xl border border-line bg-white p-5" aria-labelledby="usage-heading">
            <div>
                <flux:heading level="2" id="usage-heading" size="lg">How much households used, {{ $period->format('F Y') }}</flux:heading>
            <x-ui.takeaway :period="$period->format('F Y')" unit="bills">
                @if ($topBand && (int) $topBand['bills'] > 0)The most common use was {{ $topBand['label'] }} m³: {{ number_format((int) $topBand['bills']) }} of {{ number_format($bandBills) }} bills.@else No bills for {{ $monthName }} yet. @endif
            </x-ui.takeaway>
                <flux:text class="mt-1">Number of bills in each tariff band (m³ used), so also how many households paid each rate.</flux:text>
            </div>
            <x-chart.columns :labels="collect($bands)->pluck('label')->all()" :titles="collect($bands)->pluck('title')->all()" unit="count" label-heading="Water used (m³)" caption="Bills by water used in {{ $period->format('F Y') }}"
                :series="[['name' => 'Bills', 'color' => $colors['billed'], 'values' => collect($bands)->map(fn ($b) => (float) $b['bills'])->all(),
                    'colors' => collect($bands)->keys()->map(fn ($i) => $colors['ordinal'][min($i, count($colors['ordinal']) - 1)])->all()]]"
                all-values :extra="[['name' => 'Share of bills', 'unit' => 'pct', 'values' => collect($bands)->map(fn ($b) => $bandBills > 0 ? $b['bills'] / $bandBills * 100 : null)->all()]]" />
        </section>
    </div>
</div>
