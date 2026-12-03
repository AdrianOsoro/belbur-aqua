<?php

use App\Services\MeterHealthService;
use App\Support\BusinessDate;
use App\Support\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * The meters to replace first, for the yearly meter budget: meter-health's score for every installed meter
 * (0–100, higher means replace sooner) with its reasons, refreshed nightly by meters:health. Reads only.
 */
new #[Title('Meters to replace first')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $band = '';

    #[Url]
    public string $zone = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['band', 'zone'], true)) {
            $this->resetPage();
        }
    }

    /** @return \Illuminate\Database\Query\Builder the scores with each meter's number and connection, best first */
    private function scores(): \Illuminate\Database\Query\Builder
    {
        return DB::table('meter_health_scores as s')
            ->join('meters as m', 'm.id', '=', 's.meter_id')
            ->join('connections as c', 'c.id', '=', 's.connection_id')
            ->join('meter_installations as i', 'i.id', '=', 's.meter_installation_id')
            ->when(array_key_exists($this->band, MeterHealthService::BANDS), fn ($q) => $q->where('s.band', $this->band))
            ->when($this->zone !== '', fn ($q) => $this->zone === '-' ? $q->whereNull('s.zone') : $q->where('s.zone', $this->zone))
            ->select('s.*', 'm.meter_number', 'c.connection_number', 'c.customer_id')
            ->selectRaw('(SELECT MIN(f.installed_at) FROM meter_installations f WHERE f.meter_id = s.meter_id) AS first_seen')
            ->orderBy('s.rank');
    }

    /** The whole list (as filtered) as a spreadsheet, for the budget. Meter and connection numbers, no names. */
    public function download(): StreamedResponse
    {
        $scores = $this->scores();

        return Csv::download('meters-to-replace-first-'.BusinessDate::today()->toDateString().'.csv', function ($out) use ($scores): void {
            Csv::row($out, ['rank', 'meter', 'connection', 'zone', 'score', 'band', 'in_service_since', 'age_years', 'months_of_bills', 'reasons']);
            foreach ($scores->lazy(500) as $row) {
                /** @var \stdClass $row */
                $reasons = json_decode((string) $row->reasons, true) ?: [];
                Csv::row($out, [
                    $row->rank, $row->meter_number, $row->connection_number, $row->zone ?? '', $row->score, MeterHealthService::BANDS[$row->band] ?? $row->band,
                    $row->first_seen ? substr((string) $row->first_seen, 0, 10) : '', $row->age_years, $row->months_of_bills,
                    implode(' | ', array_map(fn (array $r): string => '+'.$r['points'].' '.$r['detail'], $reasons)),
                ]);
            }
        });
    }

    /** @return array<string, mixed> */
    public function with(MeterHealthService $health): array
    {
        $all = DB::table('meter_health_scores');
        $history = (clone $all)->selectRaw('COUNT(*) AS meters, MAX(assessed_at) AS assessed_at, MIN(history_from) AS first_month, MAX(history_to) AS latest_month,
            PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY months_of_bills) AS median_months,
            COUNT(*) FILTER (WHERE months_of_bills < 3) AS under_three, COUNT(*) FILTER (WHERE months_of_bills >= 6) AS six_or_more')->first();
        $zones = (clone $all)->groupBy('zone')->orderByRaw('zone NULLS LAST')
            ->selectRaw("zone, COUNT(*) AS meters, COUNT(*) FILTER (WHERE band = 'replace_first') AS replace_first,
                COUNT(*) FILTER (WHERE band = 'plan') AS plan, COUNT(*) FILTER (WHERE band = 'watch') AS watch, ROUND(AVG(age_years), 1) AS average_age")->get();

        return [
            'installed' => $health->installed(),
            'history' => $history,
            'counts' => (clone $all)->groupBy('band')->selectRaw('band, COUNT(*) AS n')->pluck('n', 'band')->map(fn ($n) => (int) $n)->all(),
            'zones' => $zones,
            'meters' => \App\Support\Paging::within($this, fn () => $this->scores()->paginate(50)),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Meters to replace first" description="Every installed meter scored from 0 to 100 (higher: replace sooner) from what the app records about it: its age, faults reported on the walk list or as jobs, months it could not be read, a reading that stopped moving, use falling against its zone, repeated swapped-digit questions, and meter check jobs or billing queries. For the yearly meter budget; worked out each night.">
        @if ((int) ($history->meters ?? 0) > 0)
            <x-slot:actions>
                <flux:button size="sm" icon="arrow-down-tray" wire:click="download">Download CSV</flux:button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if ((int) ($history->meters ?? 0) === 0)
        @if ($installed)
            <x-ui.notice variant="info">No scores yet: they are worked out each night (or run <code>php artisan meters:health</code>).</x-ui.notice>
        @else
            <x-ui.notice variant="info">meter-health is not installed, so no meters are scored. See DEPLOYMENT.md, Rust tools.</x-ui.notice>
        @endif
    @else
        @php
            $firstMonth = $history->first_month ? CarbonImmutable::parse($history->first_month) : null;
            $latestMonth = $history->latest_month ? CarbonImmutable::parse($history->latest_month) : null;
            $median = (float) $history->median_months;
        @endphp
        <x-ui.notice variant="info">
            Scores from {{ CarbonImmutable::parse($history->assessed_at)->setTimezone(BusinessDate::timezone())->format('j M Y, H:i') }}.
            They rest on {{ rtrim(rtrim(number_format($median, 1), '0'), '.') }} {{ Str::plural('month', (int) ceil($median)) }} of bills for the typical meter
            @if ($firstMonth && $latestMonth) ({{ $firstMonth->format('F Y') }} to {{ $latestMonth->format('F Y') }}) @endif;
            {{ number_format((int) $history->under_three) }} {{ (int) $history->under_three === 1 ? 'meter has' : 'meters have' }} fewer than 3 months, too few to compare month with month.
            Comparisons with the zone count fully from 6 months of readings ({{ number_format((int) $history->six_or_more) }} {{ (int) $history->six_or_more === 1 ? 'meter has' : 'meters have' }} that many), so expect scores to firm up as months are added.
            Age counts from the earliest date the app has for a meter: for meters brought in at go-live that may be the connection's date.
        </x-ui.notice>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
            <x-ui.stat label="All meters scored" :pressed="$band === ''" wire:click="$set('band', '')">{{ number_format(array_sum($counts)) }}</x-ui.stat>
            @foreach (MeterHealthService::BANDS as $value => $label)
                <x-ui.stat :label="$label" :pressed="$band === $value" wire:click="$set('band', '{{ $value }}')"
                    :tone="$value === 'replace_first' && ($counts[$value] ?? 0) > 0 ? 'danger' : ($value === 'plan' && ($counts[$value] ?? 0) > 0 ? 'warning' : null)">{{ number_format($counts[$value] ?? 0) }}</x-ui.stat>
            @endforeach
        </div>

        <section class="space-y-3">
            <flux:heading size="lg" level="2">By zone</flux:heading>
            <div class="ba-tablewrap rounded-xl border border-line bg-white">
                <table class="ba-table ba-table-stack">
                    <caption class="sr-only">Meters to replace by zone</caption>
                    <thead><tr><th scope="col">Zone</th><th scope="col">Meters</th><th scope="col">Replace first</th><th scope="col">Plan to replace</th><th scope="col">Keep an eye on</th><th scope="col">Average age</th></tr></thead>
                    <tbody>
                        @foreach ($zones as $z)
                            <tr wire:key="zone-{{ $z->zone ?? 'none' }}">
                                <td data-label="Zone"><button type="button" class="text-accent hover:underline" wire:click="$set('zone', @js($z->zone ?? '-'))">{{ $z->zone ?? 'No zone' }}</button></td>
                                <td data-label="Meters">{{ number_format((int) $z->meters) }}</td>
                                <td data-label="Replace first">{{ number_format((int) $z->replace_first) }}</td>
                                <td data-label="Plan to replace">{{ number_format((int) $z->plan) }}</td>
                                <td data-label="Keep an eye on">{{ number_format((int) $z->watch) }}</td>
                                <td data-label="Average age">{{ $z->average_age }} years</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-3">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <flux:heading size="lg" level="2">Highest score first</flux:heading>
                <flux:select wire:model.live="zone" label="Zone" size="sm" class="w-44">
                    <flux:select.option value="">All zones</flux:select.option>
                    @foreach ($zones as $z)
                        <flux:select.option :value="$z->zone ?? '-'">{{ $z->zone ?? 'No zone' }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="ba-tablewrap rounded-xl border border-line bg-white">
                <table class="ba-table ba-table-stack">
                    <caption class="sr-only">Meters, highest score first</caption>
                    <thead><tr><th scope="col">Rank</th><th scope="col">Meter</th><th scope="col">Score</th><th scope="col">In service since</th><th scope="col">History</th><th scope="col">Why</th></tr></thead>
                    <tbody>
                        @forelse ($meters as $meter)
                            @php($reasons = json_decode((string) $meter->reasons, true) ?: [])
                            <tr wire:key="health-{{ $meter->id }}">
                                <td data-label="Rank">{{ $meter->rank }}</td>
                                <td data-label="Meter" class="font-medium">
                                    {{ $meter->meter_number }}
                                    <span class="block text-xs font-normal text-zinc-500">
                                        <a class="text-accent hover:underline" href="{{ route('admin.billing.accounts.show', ['customer' => $meter->customer_id, 'tab' => 'connections']) }}" wire:navigate>{{ $meter->connection_number }}</a>
                                        @if ($meter->zone) · {{ $meter->zone }} @endif
                                    </span>
                                </td>
                                <td data-label="Score">
                                    <span class="font-semibold">{{ $meter->score }}</span>
                                    <span class="block text-xs text-zinc-500">{{ MeterHealthService::BANDS[$meter->band] ?? $meter->band }}</span>
                                </td>
                                <td data-label="In service since">
                                    @if ($meter->first_seen) {{ CarbonImmutable::parse($meter->first_seen)->format('M Y') }} @else — @endif
                                    <span class="block text-xs text-zinc-500">{{ $meter->age_years }} years</span>
                                </td>
                                <td data-label="History">{{ $meter->months_of_bills }} {{ Str::plural('month', (int) $meter->months_of_bills) }} of bills</td>
                                <td data-label="Why">
                                    @if ($reasons === [])
                                        <span class="text-zinc-500">Nothing found.</span>
                                    @else
                                        <ul class="space-y-1 text-sm">
                                            @foreach ($reasons as $reason)
                                                <li><span class="font-medium tabular-nums">+{{ $reason['points'] }}</span> {{ $reason['detail'] }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6"><x-ui.empty title="No meters match">Choose another band or zone.</x-ui.empty></td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if ($meters->hasPages())<div class="p-3">{{ $meters->links() }}</div>@endif
            </div>
        </section>
    @endif
</div>
