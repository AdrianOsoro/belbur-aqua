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

<div class="space-y-8">
    <x-ui.page-header title="WASREB report" description="The yearly performance indicators WASREB, the water regulator, ranks providers on, worked out from the app for a financial year (1 July to 30 June), ready to copy into the return.">
        <x-slot:actions>
            <flux:button icon="arrow-down-tray" wire:click="exportCsv">Export CSV</flux:button>
            @if (\App\Support\ReportXlsx::installed())
                <flux:button icon="table-cells" wire:click="exportExcel">Download Excel</flux:button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-wrap items-end gap-3">
        <flux:select wire:model.live="year" label="Financial year" class="w-56">
            @foreach ($years as $option)
                <flux:select.option :value="$option">{{ \App\Queries\WasrebReport::label($option) }} (July {{ $option }} to June {{ $option + 1 }})</flux:select.option>
            @endforeach
        </flux:select>
        <flux:text>Counted: {{ $report['period'] }}</flux:text>
    </div>

    @if ($report['notes'] !== [])
        <x-ui.notice variant="warning">
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($report['notes'] as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </x-ui.notice>
    @endif

    <section class="space-y-3" aria-labelledby="indicators-heading">
        <flux:heading level="2" id="indicators-heading" size="lg">Indicators</flux:heading>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">WASREB indicators for {{ $report['label'] }}</caption>
                <thead><tr><th scope="col">Indicator</th><th scope="col" class="text-right">Value</th><th scope="col">WASREB band</th><th scope="col">How it was worked out</th></tr></thead>
                <tbody>
                    @foreach ($report['indicators'] as $indicator)
                        <tr wire:key="indicator-{{ $indicator['key'] }}">
                            <td data-label="Indicator" class="ba-stack-title align-top">
                                <span class="font-medium text-zinc-900">{{ $indicator['name'] }}</span>
                                <span class="block text-xs text-zinc-500">{{ $indicator['cluster'] }}</span>
                            </td>
                            <td data-label="Value" class="ba-stack-key whitespace-nowrap text-right align-top font-semibold tabular-nums">
                                @if ($indicator['value'] !== null)
                                    {{ $indicator['value'] }}{{ $indicator['unit'] === '%' ? '%' : ' '.$indicator['unit'] }}
                                @else
                                    <span class="font-normal text-zinc-500">Not worked out</span>
                                @endif
                            </td>
                            <td data-label="WASREB band" class="align-top">
                                @if ($indicator['band'] !== null)
                                    <flux:badge size="sm" :color="['Good' => 'green', 'Satisfactory' => 'amber', 'Poor' => 'red'][$indicator['band']]" :icon="$indicator['band'] === 'Good' ? 'check-circle' : 'exclamation-triangle'">{{ $indicator['band'] }}</flux:badge>
                                @endif
                                <span class="mt-1 block text-xs text-zinc-500">{{ $indicator['bands'] }}</span>
                            </td>
                            <td data-label="How it was worked out" class="whitespace-normal align-top">
                                <p class="text-zinc-900">{{ $indicator['formula'] }}</p>
                                <p class="mt-1 text-xs text-zinc-600">From: {{ $indicator['source'] }}</p>
                                @foreach ($indicator['missing'] as $missing)
                                    <p class="mt-1 text-xs font-medium text-amber-800">{{ $missing }}</p>
                                @endforeach
                                @foreach ($indicator['notes'] as $note)
                                    <p class="mt-1 text-xs text-zinc-600">{{ $note }}</p>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="ba-card space-y-4 p-5" aria-labelledby="figures-heading">
        <div>
            <flux:heading level="2" id="figures-heading" size="lg">Figures the app does not hold, for {{ $report['label'] }}</flux:heading>
            <flux:text class="mt-1">Enter them from your records; nothing is guessed. Each change is kept in the activity log. Leave a figure empty and save to remove it.</flux:text>
        </div>
        <div class="divide-y divide-zinc-100">
            @foreach (\App\Models\WasrebFigure::FIGURES as $key => $definition)
                @php($saved = $report['figures'][$key] ?? null)
                <form wire:submit="saveFigure('{{ $key }}')" wire:key="figure-{{ $key }}" class="grid grid-cols-[minmax(0,1fr)] gap-3 py-4 sm:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_auto] sm:items-end">
                    <flux:input wire:model="values.{{ $key }}" :label="$definition['label'].' ('.$definition['unit'].')'" inputmode="decimal" :description="$definition['help']" />
                    <flux:input wire:model="notes.{{ $key }}" label="Where it comes from (optional)" placeholder="e.g. 2019 census, sub-locations A and B" />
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
    </section>

    <section class="ba-card space-y-4 p-5" aria-labelledby="categories-heading">
        <div>
            <flux:heading level="2" id="categories-heading" size="lg">How each expense counts</flux:heading>
            <flux:text class="mt-1">WASREB's operation and maintenance (O&amp;M) costs are the running costs, staff costs included, without assets bought, loan repayments, depreciation or provisions. Mark the categories that are staff costs, and any that are not O&amp;M at all. This applies to every year.</flux:text>
        </div>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Expense categories and how they count in O&amp;M costs</caption>
                <thead><tr><th scope="col">Category</th><th scope="col" class="text-right">Spent in the months counted</th><th scope="col">Counts as</th></tr></thead>
                <tbody>
                    @forelse ($report['categories'] as $category)
                        <tr wire:key="category-{{ $category['id'] }}">
                            <td data-label="Category" class="ba-stack-title font-medium text-zinc-900">{{ $category['name'] }}</td>
                            <td data-label="Spent in the months counted" class="text-right"><x-ui.money :amount="$category['amount']" /></td>
                            <td data-label="Counts as">
                                @if ($category['plant'])
                                    Running cost (O&amp;M), from the plant log
                                @else
                                    <flux:select size="sm" class="w-72 max-w-full" aria-label="How {{ $category['name'] }} counts" wire:model.live="classes.{{ $category['id'] }}">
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
    </section>

    <section class="space-y-2" aria-labelledby="sources-heading">
        <flux:heading level="2" id="sources-heading" size="lg">Sources</flux:heading>
        <flux:text>Definitions, formulas and bands are WASREB's, from its IMPACT reports (the bands are the same in the last three). Bands are those for a small provider, under 5,000 connections. Where WASREB's own wording is unclear, the indicator says so.</flux:text>
        <ul class="list-disc space-y-1 pl-5 text-sm text-zinc-700">
            @foreach (\App\Queries\WasrebReport::SOURCES as $source)
                <li class="break-words">{{ $source }}</li>
            @endforeach
        </ul>
    </section>
</div>
