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
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function exportAged(FinancialReports $reports): StreamedResponse
    {
        return response()->streamDownload(function () use ($reports): void {
            $out = fopen('php://output', 'wb');
            \App\Support\Csv::row($out, ['customer_number', 'customer', 'status', ...array_keys(FinancialReports::BANDS), 'total_owed', 'oldest_due', 'account_balance'], ',', '"', '');
            $reports->agedDebt($this->search, $this->sort)->lazy(500)->each(function ($row) use ($out): void {
                \App\Support\Csv::row($out, [$row->customer_number, $row->name, $row->status, ...array_map(fn ($band) => \App\Support\Decimal::normalize((string) $row->{$band}), array_keys(FinancialReports::BANDS)), \App\Support\Decimal::normalize((string) $row->total), $row->oldest_due, \App\Support\Decimal::normalize((string) $row->balance)], ',', '"', '');
            });
            fclose($out);
        }, 'aged-debt-'.BusinessDate::today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportCollections(FinancialReports $reports): StreamedResponse
    {
        return response()->streamDownload(function () use ($reports): void {
            $out = fopen('php://output', 'wb');
            \App\Support\Csv::row($out, ['month', 'water_bills_issued', 'fees', 'adjustments', 'total_billed', 'collected', 'collection_efficiency_percent', 'partial_month'], ',', '"', '');
            foreach ($reports->billingAndCollections($this->months) as $row) {
                \App\Support\Csv::row($out, [$row['month']->format('Y-m'), $row['water'], $row['fees'], $row['adjustments'], $row['billed'], $row['collected'], $row['efficiency'], $row['partial'] ? 'yes' : 'no'], ',', '"', '');
            }
            fclose($out);
        }, 'billing-and-collections-'.BusinessDate::today()->format('Y-m').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function with(FinancialReports $reports): array
    {
        $aged = $this->tab === 'aged';
        if ($this->tab === 'cashup') {
            return ['aged' => null, 'totals' => null, 'collections' => [], 'bands' => FinancialReports::BANDS];
        }

        return [
            'aged' => $aged ? \App\Support\Paging::within($this, fn () => DB::query()->fromSub($reports->agedDebt($this->search, $this->sort), 'aged')->orderBy($this->sort === 'oldest' ? 'oldest_due' : 'total', $this->sort === 'oldest' ? 'asc' : 'desc')->orderBy('id')->paginate(50)) : null,
            'totals' => $aged ? $reports->agedDebtTotals() : null,
            'collections' => $aged ? [] : $reports->billingAndCollections(in_array($this->months, [6, 12, 24], true) ? $this->months : 12),
            'bands' => FinancialReports::BANDS,
        ];
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Financial reports" description="Who owes what and for how long, and how much of each month's billing is being collected." />

    <div class="flex flex-wrap gap-2" role="tablist">
        <flux:button :variant="$tab === 'aged' ? 'primary' : 'ghost'" wire:click="$set('tab', 'aged')" role="tab" aria-selected="{{ $tab === 'aged' ? 'true' : 'false' }}">Aged debt</flux:button>
        <flux:button :variant="$tab === 'collections' ? 'primary' : 'ghost'" wire:click="$set('tab', 'collections')" role="tab" aria-selected="{{ $tab === 'collections' ? 'true' : 'false' }}">Billing and collections</flux:button>
        <flux:button :variant="$tab === 'cashup' ? 'primary' : 'ghost'" wire:click="$set('tab', 'cashup')" role="tab" aria-selected="{{ $tab === 'cashup' ? 'true' : 'false' }}">Cash-up</flux:button>
    </div>

    @if ($tab === 'cashup')
        <livewire:admin.reports.cash-up />
    @endif

    @if ($tab === 'aged')
        <flux:text>Unpaid charges by how long they have been overdue: water bills from their due date; fees and adjustments from the day they were charged. Credit a customer holds is shown in their account balance.</flux:text>
        <dl class="grid gap-3 sm:grid-cols-3 xl:grid-cols-6">
            @foreach ($bands as $key => [$label])
                <div class="rounded-xl border p-3"><dt class="text-xs text-zinc-500">{{ $label }}</dt><dd class="mt-1 font-semibold"><x-ui.money :amount="$totals[$key]" /></dd></div>
            @endforeach
            <div class="rounded-xl border border-zinc-400 p-3"><dt class="text-xs text-zinc-500">Total owed · {{ number_format((int) $totals['customers']) }} customers</dt><dd class="mt-1 font-semibold"><x-ui.money :amount="$totals['total']" /></dd></div>
        </dl>
        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" label="Customer" placeholder="Name or number" class="w-56" />
            <flux:select wire:model.live="sort" label="Order" class="w-48">
                <flux:select.option value="total">Largest debt first</flux:select.option>
                <flux:select.option value="oldest">Oldest debt first</flux:select.option>
            </flux:select>
            <flux:button icon="arrow-down-tray" wire:click="exportAged">Export CSV</flux:button>
        </div>
        <div class="overflow-x-auto rounded-xl border">
            <table class="ba-table-stack min-w-full text-right text-sm">
                <thead class="bg-zinc-50"><tr><th class="p-3 text-left">Customer</th><th class="p-3">Total owed</th>@foreach ($bands as [$label])<th class="p-3">{{ $label }}</th>@endforeach<th class="p-3">Balance</th></tr></thead>
                <tbody class="divide-y">
                    @forelse ($aged as $row)
                        <tr wire:key="aged-{{ $row->id }}">
                            <td data-label="Customer" class="p-3 text-left"><a class="underline" href="{{ route('admin.billing.accounts.show', $row->id) }}" wire:navigate>{{ $row->name }}</a> <span class="text-xs text-zinc-500">{{ $row->customer_number }}@if ($row->status !== 'ACTIVE') · {{ strtolower($row->status) }}@endif</span></td>
                            <td data-label="Total owed" class="p-3 font-semibold tabular-nums">{{ number_format((float) $row->total, 2) }}</td>
                            @foreach ($bands as $band => [$label])
                                {{-- On a phone only the bands with money in them are listed. --}}
                                <td data-label="{{ $label }}" @class(['p-3 tabular-nums', 'text-zinc-400 max-sm:hidden' => (float) $row->{$band} === 0.0, 'text-red-700' => $band === 'days_90_plus' && (float) $row->{$band} > 0])>{{ number_format((float) $row->{$band}, 2) }}</td>
                            @endforeach
                            <td data-label="Balance" class="p-3 tabular-nums"><x-ui.money :amount="(string) $row->balance" balance /></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="p-0 text-left"><div class="ba-empty"><strong>Nobody owes money.</strong><span>Every charge is paid.</span></div></td></tr>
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
        </div>
        <flux:text>Billed: water bills by the month they were issued (a September bill issued in October counts in October), plus reconnection and new-service fees and debit adjustments (opening balances are not new billing). Collected: payments received in that month, less payments reversed in it. Efficiency above 100% means arrears were paid off.</flux:text>
        <div class="overflow-x-auto rounded-xl border">
            <table class="min-w-full text-right text-sm">
                <thead class="bg-zinc-50"><tr><th class="p-3 text-left">Month</th><th class="p-3">Water bills issued</th><th class="p-3">Fees</th><th class="p-3">Adjustments</th><th class="p-3">Total billed</th><th class="p-3">Collected</th><th class="p-3">Efficiency</th></tr></thead>
                <tbody class="divide-y">
                    @foreach ($collections as $row)
                        <tr wire:key="month-{{ $row['month']->format('Y-m') }}">
                            <td class="p-3 text-left">{{ $row['month']->format('F Y') }}</td>
                            <td class="p-3 tabular-nums">{{ number_format((float) $row['water'], 2) }}</td>
                            <td class="p-3 tabular-nums">{{ number_format((float) $row['fees'], 2) }}</td>
                            <td class="p-3 tabular-nums">{{ number_format((float) $row['adjustments'], 2) }}</td>
                            <td class="p-3 font-semibold tabular-nums">{{ number_format((float) $row['billed'], 2) }}</td>
                            <td class="p-3 tabular-nums text-green-700">{{ number_format((float) $row['collected'], 2) }}</td>
                            <td @class(['p-3 tabular-nums', 'text-amber-700' => $row['efficiency'] !== null && (float) $row['efficiency'] < 80])>{{ $row['efficiency'] !== null ? $row['efficiency'].'%' : ($row['partial'] ? 'month so far' : '—') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
