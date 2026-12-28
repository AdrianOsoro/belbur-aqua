<?php

use App\Queries\FinancialReports;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Title('Financial reports')] class extends Component
{
    use WithPagination;

    private const TABS = ['aged' => 'Who owes', 'collections' => 'Billing', 'cashup' => 'Cash-up', 'bank' => 'Bank'];

    #[Url]
    public string $tab = 'aged';

    #[Url]
    public string $search = '';

    #[Url]
    public string $sort = 'total';

    public int $months = 12;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
        // An old or mistyped link opened a page with no tab chosen and nothing on it.
        if (! isset(self::TABS[$this->tab])) {
            $this->tab = 'aged';
        }
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function exportAged(FinancialReports $reports): StreamedResponse
    {
        return \App\Support\Csv::download('aged-debt-'.BusinessDate::today()->toDateString().'.csv', function ($out) use ($reports): void {
            \App\Support\Csv::row($out, ['customer_number', 'customer', 'status', ...array_keys(FinancialReports::BANDS), 'total_owed', 'oldest_due', 'account_balance'], ',', '"', '');
            $reports->agedDebt($this->search, $this->sort)->lazy(500)->each(function ($row) use ($out): void {
                \App\Support\Csv::row($out, [$row->customer_number, $row->name, $row->status, ...array_map(fn ($band) => \App\Support\Decimal::normalize((string) $row->{$band}), array_keys(FinancialReports::BANDS)), \App\Support\Decimal::normalize((string) $row->total), $row->oldest_due, \App\Support\Decimal::normalize((string) $row->balance)], ',', '"', '');
            });
        });
    }

    public function exportCollections(FinancialReports $reports): StreamedResponse
    {
        return \App\Support\Csv::download('billing-and-collections-'.BusinessDate::today()->format('Y-m').'.csv', function ($out) use ($reports): void {
            \App\Support\Csv::row($out, ['month', 'water_bills_issued', 'of_which_levies', 'fees', 'adjustments', 'total_billed', 'collected', 'water_bills_paid_percent', 'water_bills_all_due', 'partial_month'], ',', '"', '');
            foreach ($reports->billingAndCollections($this->months, earlier: true) as $row) {
                \App\Support\Csv::row($out, [$row['month']->format('Y-m'), $row['water'], $row['levies'], $row['fees'], $row['adjustments'], $row['billed'], $row['collected'], $row['billsPaid'], $row['billsDue'] ? 'yes' : 'no', $row['partial'] ? 'yes' : 'no'], ',', '"', '');
            }
        });
    }

    public function exportAgedExcel(\App\Queries\ReportWorkbooks $workbooks): ?StreamedResponse
    {
        return $this->excel('aged-debt-'.BusinessDate::today()->toDateString().'.xlsx', $workbooks->agedDebt($this->search, $this->sort));
    }

    public function exportCollectionsExcel(\App\Queries\ReportWorkbooks $workbooks): ?StreamedResponse
    {
        return $this->excel('billing-and-collections-'.BusinessDate::today()->format('Y-m').'.xlsx', $workbooks->billingAndCollections(in_array($this->months, [6, 12, 24], true) ? $this->months : 12));
    }

    /** @param  array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}  $report */
    private function excel(string $filename, array $report): ?StreamedResponse
    {
        $download = \App\Support\ReportXlsx::download($filename, $report, \Illuminate\Support\Facades\Auth::user());
        if ($download === null) {
            $this->dispatch('toast', type: 'error', message: 'The Excel file could not be made. The CSV export still works.');
        }

        return $download;
    }

    /** @return array<string, mixed> */
    public function with(FinancialReports $reports): array
    {
        $aged = $this->tab === 'aged';
        if ($this->tab === 'cashup' || $this->tab === 'bank') {
            return ['aged' => null, 'totals' => null, 'collections' => [], 'bands' => FinancialReports::BANDS, 'hasLevies' => false];
        }

        $collections = $aged ? [] : $reports->billingAndCollections(in_array($this->months, [6, 12, 24], true) ? $this->months : 12, earlier: true);

        return [
            // The levies column only once a tariff has charged levies.
            'hasLevies' => collect($collections)->contains(fn (array $row): bool => \App\Support\Decimal::compare($row['levies'], '0') !== 0),
            'aged' => $aged ? \App\Support\Paging::within($this, fn () => DB::query()->fromSub($reports->agedDebt($this->search, $this->sort), 'aged')->orderBy($this->sort === 'oldest' ? 'oldest_due' : 'total', $this->sort === 'oldest' ? 'asc' : 'desc')->orderBy('id')->paginate(50)) : null,
            'totals' => $aged ? $reports->agedDebtTotals() : null,
            'collections' => $collections,
            'bands' => FinancialReports::BANDS,
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Financial reports" description="Who owes what and for how long, and how much of each month's billing is being collected." />

    @php($financeTabs = self::TABS)
    {{-- Arrow keys, Home and End move between the tabs (the selected one is the only Tab stop). --}}
    <div class="flex gap-x-1 overflow-x-auto border-b border-line" role="tablist" aria-label="Financial reports" x-data x-on:keydown="const tabs = [...$el.querySelectorAll('[role=tab]')]; const i = tabs.indexOf(document.activeElement); const n = i < 0 ? undefined : ({ ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 })[$event.key]; if (n === undefined) return; $event.preventDefault(); const t = tabs[(n + tabs.length) % tabs.length]; t.focus(); t.click();">
        @foreach ($financeTabs as $key => $label)
            <button type="button" role="tab" id="finance-tab-{{ $key }}" aria-controls="finance-panel-{{ $key }}"
                aria-selected="{{ $tab === $key ? 'true' : 'false' }}" tabindex="{{ $tab === $key ? '0' : '-1' }}"
                wire:click="$set('tab', '{{ $key }}')"
                @class(['-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium transition', 'border-accent text-accent' => $tab === $key, 'border-transparent text-zinc-600 hover:text-zinc-900' => $tab !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    <div role="tabpanel" id="finance-panel-{{ $tab }}" aria-labelledby="finance-tab-{{ $tab }}" class="space-y-6">
    @if ($tab === 'cashup')
        <livewire:admin.reports.cash-up />
    @endif

    @if ($tab === 'bank')
        <livewire:admin.reports.bank-statement />
    @endif

    @if ($tab === 'aged')
        <flux:text>Unpaid charges by how long they are overdue. Bills count from their due date, fees and adjustments from the day charged.</flux:text>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 2xl:grid-cols-6">
            @foreach ($bands as $key => [$label])
                <x-ui.stat :label="$label" :tone="$key === 'days_90_plus' && \App\Support\Decimal::compare((string) $totals[$key], '0') > 0 ? 'danger' : null"><x-ui.money :amount="$totals[$key]" /></x-ui.stat>
            @endforeach
            <x-ui.stat label="Total owed" :hint="number_format((int) $totals['customers']).' '.\Illuminate\Support\Str::plural('customer', (int) $totals['customers'])"><x-ui.money :amount="$totals['total']" /></x-ui.stat>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" label="Customer" icon="magnifying-glass" placeholder="Name or number" class="w-56" />
            <flux:select wire:model.live="sort" label="Order" class="w-48">
                <flux:select.option value="total">Largest debt first</flux:select.option>
                <flux:select.option value="oldest">Oldest debt first</flux:select.option>
            </flux:select>
            <flux:button icon="arrow-down-tray" wire:click="exportAged">Export CSV</flux:button>
            @if (\App\Support\ReportXlsx::installed())
                <flux:button icon="table-cells" wire:click="exportAgedExcel">Download Excel</flux:button>
            @endif
        </div>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Unpaid charges by customer and how long they are overdue</caption>
                <thead><tr><th scope="col">Customer</th><th scope="col" class="text-right">Total owed</th>@foreach ($bands as [$label])<th scope="col" class="text-right">{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                    @forelse ($aged as $row)
                        <tr wire:key="aged-{{ $row->id }}">
                            <td data-label="Customer"><a class="ba-name" href="{{ route('admin.billing.accounts.show', $row->id) }}" wire:navigate>{{ $row->name }}</a> <span class="text-xs text-zinc-500 max-sm:block max-sm:font-normal">{{ $row->customer_number }}@if ($row->status !== 'ACTIVE') · {{ strtolower($row->status) }}@endif</span></td>
                            <td data-label="Total owed" class="ba-stack-key text-right font-semibold"><x-ui.money :amount="(string) $row->total" /></td>
                            @foreach ($bands as $band => [$label])
                                @php($bandSign = \App\Support\Decimal::compare((string) ($row->{$band} ?? '0'), '0'))
                                {{-- On a phone only the bands with money in them are listed. --}}
                                <td data-label="{{ $label }}" @class(['text-right', 'text-zinc-500 max-sm:hidden' => $bandSign === 0, 'text-red-700' => $band === 'days_90_plus' && $bandSign > 0])><x-ui.money :amount="(string) ($row->{$band} ?? '0')" /></td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="7" class="whitespace-normal p-4 max-sm:!block">@if (trim($search) !== '')<x-ui.empty title="Nobody who owes money matches">Try another name or number.</x-ui.empty>@else<x-ui.empty title="Nobody owes money">Every charge is paid.</x-ui.empty>@endif</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $aged->links() }}
    @elseif ($tab === 'collections')
        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="months" label="Period" class="w-48">
                <flux:select.option value="6">Last 6 months</flux:select.option>
                <flux:select.option value="12">Last 12 months</flux:select.option>
                <flux:select.option value="24">Last 24 months</flux:select.option>
            </flux:select>
            <flux:button icon="arrow-down-tray" wire:click="exportCollections">Export CSV</flux:button>
            @if (\App\Support\ReportXlsx::installed())
                <flux:button icon="table-cells" wire:click="exportCollectionsExcel">Download Excel</flux:button>
            @endif
        </div>
        <flux:text>Billed: water bills by the month they were issued (a September bill issued in October counts in October), plus reconnection and new-service fees and debit adjustments (opening balances are not new billing). Collected: payments received in that month, less payments reversed in it. Bills paid: of that month's water bills, the share paid so far (bills go out at the end of the month, so most are paid in the next one); "so far" until all of them are past their due date.</flux:text>
        <x-ui.from-sheet :from="$collections[0]['month'] ?? null" />
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Billing and collections by month</caption>
                <thead><tr><th scope="col">Month</th><th scope="col" class="text-right">Water bills issued</th>@if ($hasLevies)<th scope="col" class="text-right">Of which levies</th>@endif<th scope="col" class="text-right">Fees</th><th scope="col" class="text-right">Adjustments</th><th scope="col" class="text-right">Total billed</th><th scope="col" class="text-right">Collected</th><th scope="col" class="text-right">Bills paid</th></tr></thead>
                <tbody>
                    @foreach ($collections as $row)
                        <tr wire:key="month-{{ $row['month']->format('Y-m') }}">
                            <td data-label="Month" class="ba-stack-title font-medium text-zinc-900">{{ $row['month']->format('F Y') }}</td>
                            <td data-label="Water bills issued" class="text-right"><x-ui.money :amount="(string) $row['water']" /></td>
                            @if ($hasLevies)<td data-label="Of which levies" class="text-right"><x-ui.money :amount="(string) $row['levies']" /></td>@endif
                            <td data-label="Fees" class="text-right"><x-ui.money :amount="(string) $row['fees']" /></td>
                            <td data-label="Adjustments" class="text-right"><x-ui.money :amount="(string) $row['adjustments']" /></td>
                            <td data-label="Total billed" class="ba-stack-key text-right font-semibold"><x-ui.money :amount="(string) $row['billed']" /></td>
                            <td data-label="Collected" class="text-right text-green-700"><x-ui.money :amount="(string) $row['collected']" /></td>
                            <td data-label="Bills paid" @class(['text-right tabular-nums', 'text-amber-700' => $row['billsDue'] && $row['billsPaid'] !== null && (float) $row['billsPaid'] < 80])>{{ $row['billsPaid'] !== null ? $row['billsPaid'].'%'.($row['billsDue'] ? '' : ' so far') : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    </div>
</div>
