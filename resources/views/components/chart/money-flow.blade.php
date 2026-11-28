{{--
    A month's money as one picture (a Sankey diagram): money in by how it was paid on the left, flowing through the
    month's total into each kind of spending on the right, with what was kept. Ribbon thickness is the amount.
    When more went out than came in, the difference comes in on the left as "From money already held".
    Amounts follow the eye button (each label has a masked twin); shares are always shown. The table below
    the chart has every figure.

    in, out: list of ['label' => string, 'amount' => decimal string]; kept: decimal string (may be negative)
--}}
@props(['in', 'out', 'kept'])

@php
    use App\Support\Decimal;

    $left = collect($in)->map(fn ($row) => ['label' => $row['label'], 'amount' => (float) $row['amount'], 'kind' => 'in'])->all();
    $right = collect($out)->map(fn ($row) => ['label' => $row['label'], 'amount' => (float) $row['amount'], 'kind' => 'out'])->all();
    if (Decimal::compare($kept, '0') > 0) {
        $right[] = ['label' => 'Kept this month', 'amount' => (float) $kept, 'kind' => 'kept'];
    } elseif (Decimal::compare($kept, '0') < 0) {
        $left[] = ['label' => 'From money already held', 'amount' => abs((float) $kept), 'kind' => 'held'];
    }
    $total = max(array_sum(array_column($left, 'amount')), 0.01);

    $gap = 10;
    $nodes = max(count($left), count($right), 1);
    $plot = max(300, $nodes * 46);
    $top = 26;
    $height = $plot + $top + 40;
    $k = ($plot - $gap * (max(count($left), count($right)) - 1)) / $total;
    [$xL, $xM, $xR, $nw] = [210, 420, 630, 12];
    // The same colours as money in, out and kept on every other chart (App\Support\ChartColours).
    $colour = ['in' => \App\Support\ChartColours::MONEY_IN, 'held' => 'var(--color-warning)', 'out' => \App\Support\ChartColours::MONEY_OUT, 'kept' => \App\Support\ChartColours::KEPT];

    $ribbon = function (float $x0, float $y0, float $x1, float $y1, float $h): string {
        $mx = ($x0 + $x1) / 2;
        $f = fn (float $v) => round($v, 2);

        return "M{$f($x0)} {$f($y0)} C{$f($mx)} {$f($y0)} {$f($mx)} {$f($y1)} {$f($x1)} {$f($y1)} L{$f($x1)} {$f($y1 + $h)} C{$f($mx)} {$f($y1 + $h)} {$f($mx)} {$f($y0 + $h)} {$f($x0)} {$f($y0 + $h)} Z";
    };
    // Each side's labels sit beside their node, pushed apart where small nodes crowd together.
    $place = function (array $rows, float $spacing) use ($k, $top, $gap): array {
        $y = $top;
        $last = -INF;
        foreach ($rows as $i => $row) {
            $h = $row['amount'] * $k;
            $rows[$i]['y'] = $y;
            $rows[$i]['h'] = $h;
            $rows[$i]['labelY'] = $last = max($y + $h / 2, $last + $spacing);
            $y += $h + $gap;
        }

        return $rows;
    };
    $left = $place($left, 40);
    $right = $place($right, 40);
    $lastLabel = max([0, ...array_column($left, 'labelY'), ...array_column($right, 'labelY')]);
    $height = max($height, (int) ceil($lastLabel + 30));
    $middleY = $top;
    $middleH = $total * $k;
    $share = fn (float $amount) => number_format($amount / $total * 100, 0).'%';
    $money = fn (float $amount) => \App\Support\ChartScale::format($amount, 'kes');
@endphp

<div {{ $attributes->class('overflow-x-auto') }}>
    <svg class="block h-auto w-full min-w-[640px]" viewBox="0 0 860 {{ $height }}" role="img"
        aria-label="Money in by how it was paid, flowing out to what it was spent on{{ Decimal::compare($kept, '0') > 0 ? ' and what was kept' : '' }}. The table below has every figure.">
        @php $runIn = $middleY; @endphp
        @foreach ($left as $row)
            <path d="{{ $ribbon($xL + $nw, $row['y'], $xM, $runIn, $row['h']) }}" style="fill: {{ $colour[$row['kind']] }}" fill-opacity="0.22" />
            @php $runIn += $row['h']; @endphp
        @endforeach
        @php $runOut = $middleY; @endphp
        @foreach ($right as $row)
            <path d="{{ $ribbon($xM + $nw + 6, $runOut, $xR, $row['y'], $row['h']) }}" style="fill: {{ $colour[$row['kind']] }}" fill-opacity="0.18" />
            @php $runOut += $row['h']; @endphp
        @endforeach

        @foreach ($left as $row)
            <rect x="{{ $xL }}" y="{{ round($row['y'], 2) }}" width="{{ $nw }}" height="{{ round(max($row['h'], 2), 2) }}" rx="2" style="fill: {{ $colour[$row['kind']] }}" />
            <text x="{{ $xL - 10 }}" y="{{ round($row['labelY'] - 2, 2) }}" text-anchor="end" font-size="13" font-weight="600" style="fill: var(--color-ink)">{{ Str::limit($row['label'], 28) }}</text>
            <text x="{{ $xL - 10 }}" y="{{ round($row['labelY'] + 13, 2) }}" text-anchor="end" font-size="12" style="fill: var(--color-zinc-500)" data-money-value>{{ $money($row['amount']) }} · {{ $share($row['amount']) }}</text>
            <text x="{{ $xL - 10 }}" y="{{ round($row['labelY'] + 13, 2) }}" text-anchor="end" font-size="12" style="fill: var(--color-zinc-500)" data-money-alt>{{ $share($row['amount']) }}</text>
        @endforeach

        <rect x="{{ $xM }}" y="{{ round($middleY, 2) }}" width="{{ $nw + 6 }}" height="{{ round($middleH, 2) }}" rx="3" style="fill: var(--color-navy)" />
        <text x="{{ $xM + 9 }}" y="{{ $top - 10 }}" text-anchor="middle" font-size="13" font-weight="700" style="fill: var(--color-ink)">This month</text>

        @foreach ($right as $row)
            <rect x="{{ $xR }}" y="{{ round($row['y'], 2) }}" width="{{ $nw }}" height="{{ round(max($row['h'], 2), 2) }}" rx="2" style="fill: {{ $colour[$row['kind']] }}" />
            <text x="{{ $xR + $nw + 10 }}" y="{{ round($row['labelY'] - 2, 2) }}" font-size="13" font-weight="{{ $row['kind'] === 'kept' ? 700 : 600 }}" style="fill: {{ $row['kind'] === 'kept' ? $colour['kept'] : 'var(--color-ink)' }}">{{ Str::limit($row['label'], 28) }}</text>
            <text x="{{ $xR + $nw + 10 }}" y="{{ round($row['labelY'] + 13, 2) }}" font-size="12" style="fill: var(--color-zinc-500)" data-money-value>{{ $money($row['amount']) }} · {{ $share($row['amount']) }}</text>
            <text x="{{ $xR + $nw + 10 }}" y="{{ round($row['labelY'] + 13, 2) }}" font-size="12" style="fill: var(--color-zinc-500)" data-money-alt>{{ $share($row['amount']) }}</text>
        @endforeach
    </svg>
</div>
