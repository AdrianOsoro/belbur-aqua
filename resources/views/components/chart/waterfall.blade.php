{{--
    Where a total went, step by step: the whole at the top, each part taken away in turn from where the last one
    ended, and what is left at the bottom. Reads top to bottom like a sum, and every row prints its name, amount and
    share, so nothing has to be traced or hovered. (It replaced a Sankey diagram: its labels drifted away from the
    small costs they named, and on a phone the half that said where the money went was off the screen.)
    When more is taken away than there was, the steps cross a "nothing left" line and turn red past it.

    rows: list of ['label' => string, 'kind' => 'total'|'minus'|'subtotal'|'left', 'value' => float (bar geometry),
          'amount' => decimal string|null (the figure printed for money), 'color' => css colour, 'share' => string|null,
          'note' => string|null, 'change' => ['amount' => decimal string, 'word' => 'more'|'less', 'than' => string]|null,
          'href' => string|null, 'parts' => list<['label' => string, 'value' => float, 'share' => string|null]>|null]
    A 'minus' below zero (readings that disagree) steps back up. shareOf names the whole ("of money in").
--}}
@props(['rows', 'caption', 'unit' => 'kes', 'shareOf' => null])

@php
    use App\Support\ChartScale;
    $running = 0.0;
    $steps = [];
    foreach ($rows as $row) {
        $minus = $row['kind'] === 'minus';
        $from = $minus ? $running : 0.0;
        $running = $minus ? $running - $row['value'] : (float) $row['value'];
        $steps[] = $row + ['from' => $from, 'to' => $running];
    }
    $ends = [0.0, ...array_column($steps, 'from'), ...array_column($steps, 'to')];
    [$low, $high] = [min($ends), max($ends)];
    $span = ($high - $low) ?: 1.0;
    $x = fn (float $v): float => round(($v - $low) / $span * 100, 3);
    $last = count($steps) - 1;
@endphp

<figure {{ $attributes }}>
    <figcaption class="sr-only">{{ $caption }}</figcaption>
    <ol>
        @foreach ($steps as $i => $step)
            @php
                $strong = $step['kind'] !== 'minus';
                $start = min($step['from'], $step['to']);
                $end = max($step['from'], $step['to']);
                // The part of a step past "nothing left" is money that was not there.
                $over = $step['kind'] === 'minus' ? max(0.0, min($end, 0.0) - $start) : 0.0;
                $href = $step['href'] ?? null;
                $parts = array_values(array_filter($step['parts'] ?? [], fn (array $part): bool => $part['value'] > 0));
                $partsTotal = array_sum(array_column($parts, 'value')) ?: 1.0;
            @endphp
            <li @class(['relative', 'border-t border-line' => $strong && $i > 0])>
                <{{ $href ? 'a' : 'div' }} @if ($href) href="{{ $href }}" wire:navigate @endif
                    @class(['group grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 rounded-md px-1 outline-none transition-colors hover:bg-surface-subtle sm:grid-cols-[11rem_minmax(0,1fr)_8.5rem]', 'focus-visible:ring-2 focus-visible:ring-accent' => $href])>
                    <span class="min-w-0 pt-2 text-sm sm:py-2">
                        <span @class(['block wrap-anywhere', 'font-semibold text-ink' => $strong, 'font-medium text-zinc-700' => ! $strong, 'group-hover:text-accent group-hover:underline' => $href])>{{ $step['label'] }}</span>
                        @if (! empty($step['change']))
                            <span class="block text-xs text-zinc-500"><x-ui.money :amount="$step['change']['amount']" whole /> {{ $step['change']['word'] }} than {{ $step['change']['than'] }}</span>
                        @elseif (! empty($step['note']))
                            <span class="block text-xs text-zinc-500">{{ $step['note'] }}</span>
                        @endif
                    </span>

                    {{-- The bar, on its own line below the words on a phone. --}}
                    <span class="relative order-last col-span-2 block h-8 sm:order-none sm:col-span-1 sm:h-auto sm:min-h-12 sm:self-stretch" aria-hidden="true">
                        @if ($low < 0)<span class="absolute inset-y-0 border-l border-zinc-500" style="left: {{ $x(0.0) }}%"></span>@endif
                        @if ($i > 0)<span class="absolute top-0 h-1/2 border-l border-dashed border-line-strong" style="left: {{ $x($step['kind'] === 'minus' ? $step['from'] : $step['to']) }}%"></span>@endif
                        @if ($i < $last)<span class="absolute bottom-0 h-1/2 border-l border-dashed border-line-strong" style="left: {{ $x($step['to']) }}%"></span>@endif
                        <span class="absolute top-1/2 flex h-5 -translate-y-1/2 gap-[2px] overflow-hidden rounded-[4px] sm:h-7" style="left: {{ $x($start) }}%; width: max(3px, {{ round(($end - $start) / $span * 100, 3) }}%)">
                            @if (count($parts) > 1)
                                @foreach ($parts as $part)
                                    <span class="flex h-full min-w-0 items-center overflow-hidden whitespace-nowrap px-2 text-xs font-medium text-white" style="flex: {{ max($part['value'], 0.01) }} 1 0%; background: {{ $step['color'] }}">@if ($part['value'] / $partsTotal >= 0.18){{ $part['label'] }}@endif</span>
                                @endforeach
                            @else
                                @if ($over > 0)<span class="h-full" style="flex: {{ $over }} 1 0%; background: var(--color-danger)"></span>@endif
                                @if ($end - $start - $over > 0)<span class="h-full" style="flex: {{ $end - $start - $over }} 1 0%; background: {{ $step['color'] }}"></span>@endif
                            @endif
                        </span>
                    </span>

                    <span class="pt-2 text-right text-sm sm:py-2">
                        <span @class(['block tabular-nums', 'font-semibold text-ink' => $strong, 'font-medium text-zinc-900' => ! $strong])>
                            @if ($unit === 'kes')@if ($step['kind'] === 'minus')<span aria-hidden="true">−</span>@endif<x-ui.money :amount="$step['amount']" whole />@else{{ $step['kind'] === 'minus' && $step['value'] > 0 ? '−' : '' }}{{ ChartScale::format(abs($step['value']), $unit) }}@endif
                        </span>
                        @if (! empty($step['share']))<span class="block text-xs tabular-nums text-zinc-500">{{ $step['share'] }}{{ $shareOf ? ' '.$shareOf : '' }}</span>@endif
                    </span>
                </{{ $href ? 'a' : 'div' }}>
            </li>
        @endforeach
    </ol>
    @if ($low < 0)
        <p class="mt-2 flex items-center gap-1.5 text-xs text-zinc-600"><span class="size-2.5 rounded-sm" style="background: var(--color-danger)" aria-hidden="true"></span>Past the upright line: spent after the month's money had run out.</p>
    @endif
</figure>
