{{--
    The water's path through the scheme for one month: borehole → storage → bulk supply →
    households, with what is used or lost between each stage. Volumes are printed on every
    stage; losses are called out on the pipe where they happen, with their share of the water extracted.
--}}
@props(['balance', 'colors'])

@php
    use App\Support\ChartScale;
    $f = fn (?string $v) => ChartScale::format($v === null ? null : (float) $v, 'm3');
    // Each leak's share of the water extracted, so "283.2 m³" also reads as "4% of what was pumped".
    $extracted = $balance['extracted'] !== null ? (float) $balance['extracted'] : 0.0;
    $share = fn (?string $v) => ($v === null || $extracted <= 0) ? null : round(max(0.0, (float) $v) / $extracted * 100);
    $stages = [
        ['icon' => 'arrow-up-circle', 'title' => 'Borehole', 'caption' => 'Water extracted', 'value' => $balance['extracted'], 'color' => $colors['extracted']],
        ['icon' => 'circle-stack', 'title' => 'Storage tanks', 'caption' => 'Bulk supply out', 'value' => $balance['bulk'], 'color' => $colors['extracted']],
        ['icon' => 'home-modern', 'title' => 'Households', 'caption' => 'Billed to customers', 'value' => $balance['billed'], 'color' => $colors['billed']],
    ];
    $pipes = [
        // Between borehole and the bulk meter: domestic use leaves on purpose, the rest is transmission loss.
        [
            ['label' => 'Domestic homestead', 'value' => $balance['domestic'], 'color' => $colors['domestic']],
            ['label' => 'Transmission loss', 'value' => $balance['transmissionLoss'], 'color' => $colors['transmission']],
        ],
        [
            ['label' => 'Distribution loss', 'value' => $balance['distributionLoss'], 'color' => $colors['distribution']],
        ],
    ];
@endphp

<div {{ $attributes->class('flex flex-col items-stretch gap-3 lg:flex-row lg:items-center') }} role="group" aria-label="Water flow for {{ $balance['period']->format('F Y') }}">
    @foreach ($stages as $i => $stage)
        <div class="flex min-w-0 flex-1 items-center gap-3 rounded-xl border border-zinc-200 bg-white p-4">
            {{-- The icon gives way on a laptop-width row (lg to 2xl), where it squeezed the figures onto two lines. --}}
            <span class="flex size-11 shrink-0 items-center justify-center rounded-full lg:hidden 2xl:flex" style="background: color-mix(in srgb, {{ $stage['color'] }} 12%, white)">
                <flux:icon :name="$stage['icon']" class="size-6" style="color: {{ $stage['color'] }}" />
            </span>
            <div class="min-w-0">
                <div class="text-sm font-semibold text-zinc-900">{{ $stage['title'] }}</div>
                <div class="text-xs text-zinc-500">{{ $stage['caption'] }}</div>
                <div class="mt-0.5 whitespace-nowrap text-lg font-semibold text-zinc-900">{{ $stage['value'] === null ? 'Not read' : $f($stage['value']) }}</div>
            </div>
        </div>

        @if (isset($pipes[$i]))
            {{-- The pipe: an arrow, with what leaves it before the next stage. --}}
            <div class="flex shrink-0 flex-row items-center gap-3 px-2 lg:w-48 lg:flex-col lg:gap-2 lg:px-0 2xl:w-56">
                <div class="flex items-center text-zinc-400 lg:w-full" aria-hidden="true">
                    <span class="h-6 w-0.5 bg-zinc-300 lg:h-0.5 lg:w-full"></span>
                    <flux:icon name="chevron-right" class="hidden size-4 -ml-2 lg:block" />
                    <flux:icon name="chevron-down" class="size-4 -mt-2 -ml-[9px] lg:hidden" />
                </div>
                <ul class="flex flex-col gap-1 lg:w-full">
                    @foreach ($pipes[$i] as $leak)
                        <li class="flex items-center gap-2 rounded-md bg-surface-subtle px-2 py-1 text-xs">
                            <span class="size-2 shrink-0 rounded-sm" style="background: {{ $leak['color'] }}" aria-hidden="true"></span>
                            {{-- Name with its share underneath on the left, the volume on the right: side by side, the share
                                 overlapped a name that wrapped. --}}
                            {{-- "Transmission loss · 38%": the share of water pumped, on the name's line, so a box is two
                                 lines at most (it ran to four on a laptop). --}}
                            <span class="min-w-0 flex-1 text-zinc-600">{{ $leak['label'] }}@if (($pct = $share($leak['value'])) !== null) <span class="whitespace-nowrap text-zinc-500">· {{ $pct }}%</span>@endif</span>
                            <span class="shrink-0 whitespace-nowrap font-semibold tabular-nums text-zinc-900">{{ $leak['value'] === null ? '—' : $f($leak['value']) }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endforeach
</div>
