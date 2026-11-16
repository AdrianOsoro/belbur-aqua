{{-- The table twin of a chart: every value, readable without colour, hover or sight. --}}
@props(['caption', 'labels', 'series', 'unit' => 'm3', 'labelHeading' => 'Month'])

@php use App\Support\ChartScale; @endphp

<details class="group text-sm">
    <summary class="ba-touch-link inline-flex min-h-11 cursor-pointer list-none items-center gap-1 text-xs font-medium text-zinc-600 hover:text-zinc-900 [&::-webkit-details-marker]:hidden">
        <flux:icon name="chevron-right" variant="micro" class="size-4 transition-transform group-open:rotate-90" />
        Show as a table
    </summary>
    <div class="mt-2 overflow-x-auto">
        <table class="w-full text-left text-xs">
            <caption class="sr-only">{{ $caption }}</caption>
            <thead class="text-zinc-500">
                <tr>
                    <th scope="col" class="py-1.5 pr-4 font-medium">{{ $labelHeading }}</th>
                    @foreach ($series as $s)
                        <th scope="col" class="py-1.5 pl-4 text-right font-medium">{{ $s['name'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100">
                @foreach ($labels as $i => $label)
                    <tr>
                        <th scope="row" class="py-1.5 pr-4 font-normal text-zinc-700">{{ $label }}</th>
                        @foreach ($series as $s)
                            <td class="py-1.5 pl-4 text-right tabular-nums text-zinc-900">{{ ChartScale::format($s['values'][$i], $s['unit'] ?? $unit) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>
