<?php

use App\Models\ExpenseCategory;
use App\Models\WasrebFigure;
use App\Queries\ReportWorkbooks;
use App\Queries\WasrebReport;
use App\Services\WasrebFigures;
use App\Support\Csv;
use App\Support\ReportXlsx;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Title('WASREB report')] class extends Component
{
    #[Url]
    public string $year = '';

    /** @var array<string, string> figure => the value being typed */
    public array $values = [];

    /** @var array<string, string> figure => its note */
    public array $notes = [];

    /** @var array<int, string> expense category id => how it counts ('' a running cost, STAFF, NOT_OM) */
    public array $classes = [];

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->year = (string) $this->chosenYear();
        $this->loadFigures();
    }

    public function updatedYear(): void
    {
        $this->year = (string) $this->chosenYear();
        $this->resetErrorBag();
        $this->loadFigures();
    }

    /** The year asked for, or this financial year when it is not one that can be chosen. */
    private function chosenYear(): int
    {
        $year = (int) $this->year;

        return in_array($year, WasrebReport::years(), true) ? $year : WasrebReport::currentYear();
    }

    private function loadFigures(): void
    {
        $this->classes = ExpenseCategory::query()->pluck('wasreb_class', 'id')->map(fn (?string $class): string => (string) $class)->all();
        $saved = WasrebFigure::query()->where('financial_year', $this->chosenYear())->get()->keyBy('figure');
        foreach (array_keys(WasrebFigure::FIGURES) as $key) {
            $figure = $saved->get($key);
            $this->values[$key] = $figure !== null ? (WasrebFigure::FIGURES[$key]['whole'] ? \App\Support\Decimal::format((string) $figure->value, 0) : \App\Support\Decimal::quantity((string) $figure->value, 2)) : '';
            $this->notes[$key] = (string) $figure?->note;
        }
    }

    public function saveFigure(string $figure, WasrebFigures $figures): void
    {
        abort_unless(array_key_exists($figure, WasrebFigure::FIGURES), 404);
        $this->resetErrorBag();
        try {
            $saved = $figures->record($this->chosenYear(), $figure, (string) ($this->values[$figure] ?? ''), $this->notes[$figure] ?? null, Auth::user());
        } catch (\Illuminate\Validation\ValidationException $invalid) {
            // Shown under the figure it is about.
            $this->addError('values.'.$figure, collect($invalid->errors())->flatten()->first());

            return;
        }
        $label = WasrebFigure::FIGURES[$figure]['label'];
        $this->dispatch('toast', type: 'success', message: $saved === null ? $label.' removed for '.WasrebReport::label($this->chosenYear()).'.' : $label.' saved for '.WasrebReport::label($this->chosenYear()).'.');
        $this->loadFigures();
    }

    public function updatedClasses(mixed $class, string|int $categoryId): void
    {
        $category = ExpenseCategory::query()->findOrFail((int) $categoryId);
        $class = is_string($class) ? $class : '';
        try {
            app(WasrebFigures::class)->classify($category, $class, Auth::user());
        } catch (\Illuminate\Validation\ValidationException $invalid) {
            $this->classes[(int) $categoryId] = (string) $category->wasreb_class;
            $this->dispatch('toast', type: 'error', message: (string) collect($invalid->errors())->flatten()->first());

            return;
        }
        $this->dispatch('toast', type: 'success', message: $category->name.' now counts as '.strtolower($class === '' ? 'a running cost (O&M)' : ExpenseCategory::WASREB_CLASSES[$class]).'.');
    }

    public function exportCsv(WasrebReport $wasreb): StreamedResponse
    {
        $report = $wasreb->forYear($this->chosenYear());

        return Csv::download('wasreb-report-'.$this->chosenYear().'-'.substr((string) ($this->chosenYear() + 1), 2).'.csv', function ($out) use ($report): void {
            Csv::row($out, ['indicator', 'cluster', 'value', 'unit', 'wasreb_band', 'wasreb_bands', 'worked_out', 'data_from', 'notes', 'missing'], ',', '"', '');
            foreach ($report['indicators'] as $indicator) {
                Csv::row($out, ReportWorkbooks::wasrebRow($indicator), ',', '"', '');
            }
        });
    }

    public function exportExcel(ReportWorkbooks $workbooks): ?StreamedResponse
    {
        $download = ReportXlsx::download('wasreb-report-'.$this->chosenYear().'-'.substr((string) ($this->chosenYear() + 1), 2).'.xlsx', $workbooks->wasreb($this->chosenYear()), Auth::user());
        if ($download === null) {
            $this->dispatch('toast', type: 'error', message: 'The Excel file could not be made. The CSV export still works.');
        }

        return $download;
    }

    /** @return array<string, mixed> */
    public function with(WasrebReport $wasreb): array
    {
        return ['report' => $wasreb->forYear($this->chosenYear()), 'years' => WasrebReport::years()];
    }
};
?>

<div
    class="space-y-5"
    x-data="{
        allOpen: false,
        opened: [],
        workings() { return [...this.$root.querySelectorAll('details[data-working]')] },
        toggleAll() { this.allOpen = ! this.allOpen; this.workings().forEach((row) => row.open = this.allOpen) },
        show(fold) { fold.open = true; this.$nextTick(() => { fold.scrollIntoView({ block: 'start' }); fold.querySelector('summary').focus({ preventScroll: true }) }) },
    }"
    {{-- A printed report has every working, whatever is folded on screen. --}}
    x-on:beforeprint.window="opened = workings().filter((row) => ! row.open); opened.forEach((row) => row.open = true)"
    x-on:afterprint.window="opened.forEach((row) => row.open = false); opened = []"
>
    <x-ui.page-header title="WASREB report" description="How the year scores against WASREB's limits.">
        <x-slot:actions>
            <flux:button icon="arrow-down-tray" wire:click="exportCsv">Export CSV</flux:button>
            @if (\App\Support\ReportXlsx::installed())
                <flux:button icon="table-cells" wire:click="exportExcel">Download Excel</flux:button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <label for="wasreb-year" class="text-sm font-medium text-zinc-900">Financial year</label>
        <flux:select id="wasreb-year" wire:model.live="year" class="w-full sm:w-80">
            @foreach ($years as $option)
                <flux:select.option :value="$option">{{ \App\Queries\WasrebReport::label($option) }} (July {{ $option }} to June {{ $option + 1 }})</flux:select.option>
            @endforeach
        </flux:select>
        <flux:text>Counted: {{ $report['period'] }}</flux:text>
    </div>

    @if ($report['notes'] !== [])
        <x-ui.notice variant="warning">
            {{ implode(' ', $report['notes']) }}
        </x-ui.notice>
    @endif

    @php
        $bandColours = ['Good' => 'green', 'Satisfactory' => 'amber', 'Poor' => 'red'];
        $counts = collect($report['indicators'])->countBy(fn (array $i): string => $i['value'] === null ? 'Not worked out' : ($i['band'] ?? 'No band'));
        $entered = count($report['figures']);
        $toEnter = count(\App\Models\WasrebFigure::FIGURES) - $entered;
    @endphp

    {{-- One row an indicator, so the year reads on one screen with no sideways scroll; its working opens under it. --}}
    <section class="@container space-y-3" aria-labelledby="indicators-heading">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <flux:heading level="2" id="indicators-heading" size="lg">Indicators</flux:heading>
            <ul class="flex flex-wrap gap-2" aria-label="How many have each rating">
                @foreach (['Good', 'Satisfactory', 'Poor', 'No band', 'Not worked out'] as $band)
                    @if ($counts->has($band))
                        <li><flux:badge size="sm" :color="$bandColours[$band] ?? 'zinc'">{{ $counts[$band] }} {{ strtolower($band === 'No band' ? 'not ranked' : $band) }}</flux:badge></li>
                    @endif
                @endforeach
            </ul>
            <div class="flex flex-wrap gap-2 sm:ml-auto">
                @if ($toEnter > 0)
                    <flux:button size="sm" icon="pencil-square" x-on:click="show($refs.figures)">Enter {{ $toEnter }} missing {{ $toEnter === 1 ? 'figure' : 'figures' }}</flux:button>
                @endif
                <flux:button size="sm" x-on:click="toggleAll()"><span x-text="allOpen ? 'Hide all details' : 'Show all details'">Show all details</span></flux:button>
            </div>
        </div>
        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white">
            <div aria-hidden="true" class="hidden grid-cols-[1rem_minmax(0,1.3fr)_10.5rem_7.5rem_minmax(0,1fr)] gap-x-4 border-b border-zinc-200 bg-surface-subtle px-4 py-2 text-xs font-semibold text-zinc-600 @2xl:grid">
                <span></span><span>Indicator</span><span class="text-right">Value</span><span>Rating</span><span>WASREB's limits</span>
            </div>
            @foreach ($report['indicators'] as $indicator)
                <details wire:key="indicator-{{ $indicator['key'] }}" wire:ignore.self data-working class="group border-b border-zinc-100 last:border-b-0">
                    <summary class="grid min-h-11 cursor-pointer list-none grid-cols-[1rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 px-4 py-1.5 hover:bg-surface-subtle focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-teal-ink @2xl:grid-cols-[1rem_minmax(0,1.3fr)_10.5rem_7.5rem_minmax(0,1fr)] @2xl:gap-x-4 [&::-webkit-details-marker]:hidden">
                        <flux:icon name="chevron-right" variant="micro" class="size-4 text-zinc-500 transition-transform group-open:rotate-90" />
                        <span class="min-w-0">
                            <span class="block text-sm font-medium text-zinc-900">{{ $indicator['name'] }}</span>
                        </span>
                        <span class="text-right">
                            @if ($indicator['value'] !== null)
                                <span class="block font-semibold tabular-nums text-zinc-900">{{ $indicator['value'] }}{{ $indicator['unit'] === '%' ? '%' : '' }}</span>
                                @if ($indicator['unit'] !== '%')
                                    <span class="block text-xs text-zinc-500">{{ $indicator['unit'] }}</span>
                                @endif
                            @else
                                <span class="text-sm text-zinc-500">Not worked out</span>
                            @endif
                        </span>
                        <span class="col-span-2 col-start-2 flex flex-wrap items-center gap-x-3 gap-y-1 @2xl:contents">
                            <span class="empty:hidden @2xl:empty:block">@if ($indicator['band'] !== null)<flux:badge size="sm" :color="$bandColours[$indicator['band']]" :icon="$indicator['band'] === 'Good' ? 'check-circle' : 'exclamation-triangle'">{{ $indicator['band'] }}</flux:badge>@endif</span>
                            <span class="min-w-0 text-xs text-zinc-600">
                                @foreach ($indicator['missing'] as $missing)
                                    <span class="block font-medium text-amber-800">{{ $missing }}</span>
                                @endforeach
                                <span class="block">{{ $indicator['bands'] }}</span>
                            </span>
                        </span>
                    </summary>
                    <div class="space-y-2 border-t border-zinc-100 bg-surface-subtle py-3 pl-11 pr-4 text-sm text-zinc-700 [overflow-wrap:anywhere]">
                        <p class="text-zinc-900"><span class="font-medium">Worked out:</span> {{ $indicator['formula'] }}</p>
                        <p><span class="font-medium">From:</span> {{ $indicator['source'] }}</p>
                        @foreach ($indicator['notes'] as $note)
                            <p><span class="font-medium">Note:</span> {{ $note }}</p>
                        @endforeach
                    </div>
                </details>
            @endforeach
        </div>
    </section>

    <div class="ba-card divide-y divide-zinc-100">
        <details x-ref="figures" wire:ignore.self class="group/fold scroll-mt-20" aria-labelledby="figures-heading">
            <summary class="flex min-h-11 cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 [&::-webkit-details-marker]:hidden">
                <flux:icon name="chevron-right" variant="micro" class="size-4 text-zinc-500 transition-transform group-open/fold:rotate-90" />
                <flux:heading level="2" size="lg" id="figures-heading">Figures to enter for {{ $report['label'] }}</flux:heading>
                <flux:badge size="sm" :color="$toEnter > 0 ? 'amber' : 'green'">{{ $entered }} of {{ count(\App\Models\WasrebFigure::FIGURES) }} entered</flux:badge>
            </summary>
            <div class="space-y-4 border-t border-zinc-100 p-5">
                <flux:text>From your own records. To remove a figure, clear it and save.</flux:text>
                <div class="divide-y divide-zinc-100">
                    @foreach (\App\Models\WasrebFigure::FIGURES as $key => $definition)
                        @php($saved = $report['figures'][$key] ?? null)
                        <form wire:submit="saveFigure('{{ $key }}')" wire:key="figure-{{ $key }}" class="grid grid-cols-[minmax(0,1fr)] gap-3 py-4 sm:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_auto] sm:items-end">
                            <flux:input wire:model="values.{{ $key }}" :label="$definition['label'].' ('.$definition['unit'].')'" inputmode="decimal" :description="$definition['help']" />
                            <flux:input wire:model="notes.{{ $key }}" label="Source (optional)" placeholder="e.g. 2019 census" />
                            <flux:button type="submit">Save<span class="sr-only"> {{ strtolower($definition['label']) }}</span></flux:button>
                            <flux:error name="values.{{ $key }}" class="sm:col-span-3" />
                            <p class="text-xs text-zinc-500 sm:col-span-3">
                                @if ($saved)
                                    Recorded by {{ $saved->recorder?->name ?? 'a former member of staff' }} on {{ $saved->updated_at->setTimezone(\App\Support\BusinessDate::timezone())->format('j M Y, H:i') }}.
                                @else
                                    Not entered for {{ $report['label'] }}.
                                @endif
                            </p>
                        </form>
                    @endforeach
                </div>
            </div>
        </details>
        <details x-ref="categories" wire:ignore.self class="group/fold scroll-mt-20" aria-labelledby="categories-heading">
            <summary class="flex min-h-11 cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 [&::-webkit-details-marker]:hidden">
                <flux:icon name="chevron-right" variant="micro" class="size-4 text-zinc-500 transition-transform group-open/fold:rotate-90" />
                <flux:heading level="2" size="lg" id="categories-heading">Staff and running costs</flux:heading>
            </summary>
            <div class="space-y-4 border-t border-zinc-100 p-5">
                <flux:text>Choose how each expense counts, for every year. Not running costs: assets bought, loans, depreciation and provisions.</flux:text>
                <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white">
                    <table class="ba-table ba-table-stack w-full text-sm">
                        <caption class="sr-only">Expense categories and how they count in O&amp;M costs</caption>
                        <thead><tr><th scope="col">Category</th><th scope="col" class="text-right">Spent</th><th scope="col">Counts as</th></tr></thead>
                        <tbody>
                            @forelse ($report['categories'] as $category)
                                <tr wire:key="category-{{ $category['id'] }}">
                                    <td class="ba-stack-title font-medium text-zinc-900">{{ $category['name'] }}</td>
                                    <td data-label="Spent" class="ba-stack-key text-right"><x-ui.money :amount="$category['amount']" /></td>
                                    <td data-label="Counts as">
                                        @if ($category['plant'])
                                            Running cost (O&amp;M)
                                        @else
                                            <flux:select size="sm" class="w-full sm:w-52" aria-label="How {{ $category['name'] }} counts" wire:model.live="classes.{{ $category['id'] }}">
                                                <flux:select.option value="">Running cost (O&amp;M)</flux:select.option>
                                                @foreach (\App\Models\ExpenseCategory::WASREB_CLASSES as $value => $label)
                                                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="whitespace-normal p-4 max-sm:!block"><x-ui.empty title="No expense categories">Add them on Expenses.</x-ui.empty></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
        <details x-ref="sources" wire:ignore.self class="group/fold scroll-mt-20" aria-labelledby="sources-heading">
            <summary class="flex min-h-11 cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 [&::-webkit-details-marker]:hidden">
                <flux:icon name="chevron-right" variant="micro" class="size-4 text-zinc-500 transition-transform group-open/fold:rotate-90" />
                <flux:heading level="2" size="lg" id="sources-heading">Sources</flux:heading>
            </summary>
            <div class="space-y-4 border-t border-zinc-100 p-5">
                <flux:text>Formulas and limits are from WASREB's reports, for a provider with under 5,000 connections.</flux:text>
                <ul class="list-disc space-y-1 pl-5 text-sm text-zinc-700">
                    @foreach (\App\Queries\WasrebReport::SOURCES as $source)
                        <li><a href="{{ \Illuminate\Support\Str::after($source, ': ') }}" target="_blank" rel="noopener" class="underline">{{ \Illuminate\Support\Str::before($source, ': ') }}</a></li>
                    @endforeach
                </ul>
            </div>
        </details>
    </div>
</div>
