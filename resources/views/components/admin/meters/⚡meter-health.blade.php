<?php

use App\Queries\MeterHealth;
use App\Support\BusinessDate;
use App\Support\Csv;
use App\Support\MeterInUse;
use App\Support\Paging;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * How the meters are doing: their age and where they are, how much water each measures, and the ones that may
 * have a fault. Age is shown, never a reason to replace one. Reads only (App\Queries\MeterHealth).
 */
new #[Title('Meter health')] class extends Component
{
    use WithPagination;

    public const ORDERS = ['number' => 'Meter number', 'oldest' => 'Oldest first', 'most' => 'Most water a month', 'least' => 'Least water a month', 'total' => 'Most water in total'];

    #[Url]
    public string $search = '';

    #[Url]
    public string $zone = '';

    #[Url]
    public string $order = 'oldest';

    /** Only meters that may have a fault. */
    #[Url]
    public bool $faults = false;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'zone', 'order', 'faults'], true)) {
            $this->resetPage();
        }
    }

    /** "See all" on a card: the full list below, in that card's order. */
    public function seeAll(string $order, bool $faults = false): void
    {
        $this->reset('search', 'zone');
        $this->order = array_key_exists($order, self::ORDERS) ? $order : 'oldest';
        $this->faults = $faults;
        $this->resetPage();
    }

    /**
     * @param  Collection<int, MeterInUse>  $meters
     * @return Collection<int, MeterInUse>
     */
    private static function ordered(Collection $meters, string $order): Collection
    {
        return match ($order) {
            'number' => $meters->values(),
            'most' => $meters->sortByDesc(fn (MeterInUse $m): float => $m->average ?? -1.0)->values(),
            // No bills yet is not "uses nothing": those go last.
            'least' => $meters->sortBy(fn (MeterInUse $m): float => $m->average ?? INF)->values(),
            'total' => $meters->sortByDesc('measured')->values(),
            default => $meters->sortBy(fn (MeterInUse $m): string => $m->since->toDateString())->values(),
        };
    }

    /**
     * @param  Collection<int, MeterInUse>  $meters
     * @return Collection<int, MeterInUse> the list as filtered and ordered on the page
     */
    private function listed(Collection $meters): Collection
    {
        $search = mb_strtolower(trim($this->search));

        return self::ordered($meters
            ->when($this->faults, fn (Collection $all) => $all->filter(fn (MeterInUse $m): bool => $m->signs !== []))
            ->when($this->zone !== '', fn (Collection $all) => $all->filter(fn (MeterInUse $m): bool => ($m->zone ?? '-') === $this->zone))
            ->when($search !== '', fn (Collection $all) => $all->filter(fn (MeterInUse $m): bool => str_contains(mb_strtolower($m->meter_number.' '.$m->customer_name.' '.$m->connection_number), $search))), $this->order);
    }

    /** The list as shown, as a spreadsheet. Meter and connection numbers, no names. */
    public function download(MeterHealth $health): StreamedResponse
    {
        $meters = $this->listed($health->meters());

        return Csv::download('meter-health-'.BusinessDate::today()->toDateString().'.csv', function ($out) use ($meters): void {
            Csv::row($out, ['meter', 'connection', 'zone', 'in_use_since', 'age_years', 'm3_measured_in_total', 'm3_a_month', 'months_of_bills', 'signs_of_a_fault']);
            foreach ($meters as $m) {
                Csv::row($out, [$m->meter_number, $m->connection_number, $m->zone ?? '', $m->since->toDateString(), number_format($m->years, 1, '.', ''),
                    number_format($m->measured, 1, '.', ''), $m->average === null ? '' : number_format($m->average, 1, '.', ''), $m->months, implode(' | ', $m->signs)]);
            }
        });
    }

    /** @return array<string, mixed> */
    public function with(MeterHealth $health): array
    {
        $meters = $health->meters();
        $used = $meters->filter(fn (MeterInUse $m): bool => $m->average !== null);
        $active = $used->filter(fn (MeterInUse $m): bool => $m->active);
        $listed = $this->listed($meters);

        return [
            'all' => $meters,
            'monthTitles' => array_map(fn ($month): string => $month->format('F Y'), $health->months()),
            'ages' => MeterHealth::ages($meters),
            'typicalAge' => (float) $meters->median('years'),
            'typicalUse' => $active->isEmpty() ? null : (float) $active->median('average'),
            'faulty' => $meters->filter(fn (MeterInUse $m): bool => $m->signs !== [])->values(),
            'zones' => $meters->groupBy(fn (MeterInUse $m): string => $m->zone ?? '-')->map(fn (Collection $in, string $zone): array => [
                'key' => $zone, 'name' => $zone === '-' ? 'No zone' : $zone, 'meters' => $in->count(), 'age' => (float) $in->avg('years'),
                'use' => $in->avg('average'), 'faults' => $in->filter(fn (MeterInUse $m): bool => $m->signs !== [])->count(),
            ])->sortByDesc('meters')->values(),
            'cards' => [
                ['order' => 'oldest', 'title' => 'Oldest meters', 'text' => 'Longest in use', 'rows' => self::ordered($meters, 'oldest')->take(5), 'value' => fn (MeterInUse $m): float => $m->years,
                    'shown' => fn (MeterInUse $m): string => MeterHealth::age($m->years), 'note' => fn (MeterInUse $m): string => 'Since '.$m->since->format('M Y')],
                ['order' => 'most', 'title' => 'Busiest meters', 'text' => 'Most water a month', 'rows' => self::ordered($active, 'most')->take(5), 'value' => fn (MeterInUse $m): float => $m->average,
                    'shown' => fn (MeterInUse $m): string => number_format($m->average, 1).' m³', 'note' => fn (MeterInUse $m): string => number_format($m->measured).' m³ in total'],
                ['order' => 'least', 'title' => 'Least used meters', 'text' => 'Least water a month. Full bar: typical use', 'rows' => self::ordered($active, 'least')->take(5), 'value' => fn (MeterInUse $m): float => $m->average,
                    'shown' => fn (MeterInUse $m): string => number_format($m->average, 1).' m³', 'note' => fn (MeterInUse $m): string => number_format($m->measured).' m³ in total'],
            ],
            'meters' => Paging::within($this, fn () => new LengthAwarePaginator($listed->forPage($this->getPage(), 25)->values(), $listed->count(), 25, $this->getPage(), ['path' => route('admin.meters.health')])),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Meter health" description="How old the meters are, where they are, how much water they measure, and which may have a fault.">
        @if ($all->isNotEmpty())
            <x-slot:actions>
                <flux:button icon="arrow-down-tray" wire:click="download">Download CSV</flux:button>
                <flux:button href="#list-heading" icon="list-bullet">All meters</flux:button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if ($all->isEmpty())
        <x-ui.empty title="No meters on connections yet">Add meters on the Meters page, then connect customers.</x-ui.empty>
    @else
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-ui.stat label="Meters in use">{{ number_format($all->count()) }}</x-ui.stat>
            <x-ui.stat label="Typical age" hint="Half are older, half newer">{{ MeterHealth::age($typicalAge) }}</x-ui.stat>
            <x-ui.stat label="Typical use" hint="A month, last {{ MeterHealth::MONTHS }} months">{{ $typicalUse === null ? '—' : number_format($typicalUse, 1).' m³' }}</x-ui.stat>
            <x-ui.stat label="May have a fault" :tone="$faulty->isEmpty() ? 'success' : 'warning'" :highlight="$faulty->isNotEmpty()" :hint="$faulty->isEmpty() ? 'No signs found' : 'Worth a visit'">{{ number_format($faulty->count()) }}</x-ui.stat>
        </div>

        @if ($faulty->isNotEmpty())
            <section class="ba-card p-5" aria-labelledby="faults-heading">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="faults-heading" class="text-lg font-semibold text-ink">May have a fault</h2>
                    @if ($faulty->count() > 6)
                        <flux:button size="sm" variant="ghost" wire:click="seeAll('oldest', true)" x-on:click="document.getElementById('all-meters').scrollIntoView({ behavior: 'smooth' })">See all {{ number_format($faulty->count()) }}</flux:button>
                    @endif
                </div>
                <ul class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($faulty->take(6) as $m)
                        <li class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm" wire:key="fault-{{ $m->installation_id }}">
                            <p class="flex flex-wrap items-baseline justify-between gap-x-3">
                                <a class="ba-name" href="{{ route('admin.billing.accounts.show', ['customer' => $m->customer_id]) }}" wire:navigate>{{ $m->customer_name }}</a>
                                <span class="text-xs text-zinc-600">{{ $m->meter_number }}@if ($m->zone) · {{ $m->zone }}@endif</span>
                            </p>
                            @foreach ($m->signs as $sign)<p class="mt-1 text-zinc-700">{{ $sign }}</p>@endforeach
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <div class="grid gap-5 lg:grid-cols-2">
            <section class="ba-card min-w-0 p-5" aria-labelledby="ages-heading">
                <h2 id="ages-heading" class="mb-4 text-lg font-semibold text-ink">Age of meters</h2>
                <x-chart.columns :labels="array_map(fn ($age) => str_replace(['Under ', 'Over ', ' months', ' years'], ['<', '>', 'm', 'y'], $age), array_keys($ages))" :titles="array_keys($ages)" unit="count" label-heading="Age" caption="Meters by age" all-values
                    :series="[['name' => 'Meters', 'color' => 'var(--color-accent)', 'values' => array_values($ages)]]" />
            </section>

            <section class="ba-card min-w-0 p-5" aria-labelledby="zones-heading">
                <h2 id="zones-heading" class="mb-4 text-lg font-semibold text-ink">Where they are</h2>
                <x-chart.bars unit="count" color="var(--color-accent)" caption="Meters by zone" name="Meters" label-heading="Zone"
                    :rows="$zones->map(fn ($z) => ['label' => $z['name'], 'value' => $z['meters'], 'note' => 'About '.mb_strtolower(MeterHealth::age($z['age'])).' old'.($z['use'] === null ? '' : ', '.number_format($z['use'], 1).' m³ a month')])->all()" />
            </section>
        </div>

        <div class="grid gap-5 lg:grid-cols-3">
            @foreach ($cards as $card)
                {{-- The least used are drawn against typical use, or the smallest would look like full bars. --}}
                @php($peak = max(0.0001, (float) $card['rows']->max($card['value']), $card['order'] === 'least' ? (float) $typicalUse : 0.0))
                <section class="ba-card flex min-w-0 flex-col p-5" aria-labelledby="card-{{ $card['order'] }}" wire:key="card-{{ $card['order'] }}">
                    <h2 id="card-{{ $card['order'] }}" class="text-lg font-semibold text-ink">{{ $card['title'] }}</h2>
                    <p class="text-xs text-zinc-500">{{ $card['text'] }}</p>
                    @if ($card['rows']->isEmpty())
                        <p class="mt-4 text-sm text-zinc-500">No bills yet.</p>
                    @else
                        <ol class="mt-4 flex-1 space-y-3">
                            @foreach ($card['rows'] as $m)
                                <li class="text-sm">
                                    <div class="flex items-baseline justify-between gap-3">
                                        <a class="min-w-0 truncate text-accent hover:underline" href="{{ route('admin.billing.accounts.show', ['customer' => $m->customer_id]) }}" wire:navigate>{{ $m->customer_name }}</a>
                                        <span class="shrink-0 font-semibold tabular-nums text-zinc-900">{{ $card['shown']($m) }}</span>
                                    </div>
                                    <div class="mt-1 h-1.5 rounded-full bg-surface-muted" aria-hidden="true"><div class="h-full rounded-full bg-accent" style="width: {{ round($card['value']($m) / $peak * 100, 1) }}%"></div></div>
                                    <div class="mt-1 flex justify-between gap-3 text-xs text-zinc-500"><span class="min-w-0 truncate">{{ $m->meter_number }}@if ($m->zone) · {{ $m->zone }}@endif</span><span class="shrink-0">{{ $card['note']($m) }}</span></div>
                                </li>
                            @endforeach
                        </ol>
                        <div class="mt-4"><flux:button size="sm" wire:click="seeAll('{{ $card['order'] }}')" x-on:click="document.getElementById('all-meters').scrollIntoView({ behavior: 'smooth' })">See all <span class="sr-only">{{ mb_strtolower($card['title']) }}</span></flux:button></div>
                    @endif
                </section>
            @endforeach
        </div>

        <section id="all-meters" class="scroll-mt-24 space-y-3" aria-labelledby="list-heading">
            <flux:heading size="lg" level="2" id="list-heading" class="scroll-mt-28">All meters</flux:heading>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_11rem_13rem_12rem]">
                <flux:input wire:model.live.debounce.300ms="search" label="Search" icon="magnifying-glass" placeholder="Meter or customer" />
                <flux:select wire:model.live="zone" label="Zone">
                    <flux:select.option value="">All zones</flux:select.option>
                    @foreach ($zones as $z)<flux:select.option :value="$z['key']">{{ $z['name'] }}</flux:select.option>@endforeach
                </flux:select>
                <flux:select wire:model.live="order" label="Order">
                    @foreach ($this::ORDERS as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
                </flux:select>
                <div class="flex items-end pb-2"><flux:checkbox wire:model.live="faults" label="May have a fault" /></div>
            </div>
            <div class="ba-tablewrap rounded-xl border border-line bg-white">
                <table class="ba-table ba-table-stack">
                    <caption class="sr-only">Meters in use</caption>
                    <thead><tr><th scope="col">Meter</th><th scope="col">Age</th><th scope="col">Water in total</th><th scope="col">A month</th><th scope="col">Last {{ MeterHealth::MONTHS }} months</th></tr></thead>
                    <tbody>
                        @forelse ($meters as $m)
                            <tr wire:key="meter-{{ $m->installation_id }}">
                                <td data-label="Meter" class="ba-stack-title font-medium">
                                    {{ $m->meter_number }}
                                    <span class="block max-w-72 text-xs font-normal whitespace-normal text-zinc-500"><a class="text-accent hover:underline" href="{{ route('admin.billing.accounts.show', ['customer' => $m->customer_id]) }}" wire:navigate>{{ $m->customer_name }}</a>@if ($m->zone) · {{ $m->zone }}@endif</span>
                                    @foreach ($m->signs as $sign)<span class="mt-1 block max-w-72 text-xs font-normal whitespace-normal text-amber-800">{{ $sign }}</span>@endforeach
                                </td>
                                <td data-label="Age">{{ MeterHealth::age($m->years) }}<span class="block text-xs text-zinc-500">Since {{ $m->since->format('M Y') }}</span></td>
                                <td data-label="Water in total" class="tabular-nums">{{ number_format($m->measured, 1) }} m³</td>
                                <td data-label="A month" class="tabular-nums">{{ $m->average === null ? 'No bills yet' : number_format($m->average, 1).' m³' }}</td>
                                <td data-label="Last {{ MeterHealth::MONTHS }} months">
                                    @if ($m->months >= 2)
                                        <x-chart.sparkline class="mr-2 w-32" :values="$m->use" :titles="$monthTitles" summary="Water use over the last {{ MeterHealth::MONTHS }} months, about {{ number_format($m->average, 1) }} m³ a month" />
                                    @else
                                        <span class="text-xs text-zinc-500">Too few bills</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5"><x-ui.empty title="No meters match">Change the search or the filters.</x-ui.empty></td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if ($meters->hasPages())<div class="p-3">{{ $meters->links() }}</div>@endif
            </div>
            <p class="text-xs text-zinc-500">Age counts from the earliest date the app has. Water in total is the last reading on the dial.</p>
        </section>
    @endif
</div>
