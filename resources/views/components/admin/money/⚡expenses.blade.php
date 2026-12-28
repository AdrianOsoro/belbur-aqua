<?php

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\ExpenseService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Expenses')] class extends Component
{
    /** The calendar month listed (YYYY-MM). */
    #[Url]
    public string $month = '';

    /** Show only this category's expenses: a cost chosen on Money flow, or in the month's list here. */
    #[Url(except: '')]
    public string $only = '';

    public string $spentOn = '';

    public string $categoryId = '';

    public string $amount = '';

    public string $paidBy = '';

    public string $payee = '';

    public string $reference = '';

    public string $notes = '';

    public string $newCategory = '';

    /** The expense waiting for the cancel confirmation. */
    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    /** @var list<int> plant log costs the expense being confirmed may repeat */
    #[Locked]
    public array $similarIds = [];

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->spentOn = BusinessDate::today()->toDateString();
        $this->month = $this->period()->format('Y-m');
    }

    /** Check the form, then ask for confirmation: the dialog says what, to whom and how much. */
    public function review(ExpenseService $expenses): void
    {
        $this->validate([
            'spentOn' => ['required', 'date'],
            'categoryId' => ['required', 'integer'],
            'amount' => ['required'],
            'paidBy' => ['required', 'in:'.implode(',', array_keys(Expense::PAID_BY))],
            'payee' => ['nullable', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'categoryId.required' => 'Choose what the money was spent on.',
            'paidBy.required' => 'Choose how it was paid.',
            'amount.required' => 'Enter the amount.',
        ]);
        $amount = Decimal::fromMoneyInput($this->amount);
        if ($amount === null || Decimal::compare($amount, '0') <= 0) {
            $this->addError('amount', 'Enter the amount in shillings, such as 12,000 or 12000.50.');

            return;
        }
        $this->similarIds = array_values($expenses->onTheOtherPage(Carbon::parse($this->spentOn), (int) $this->categoryId, $amount, enteringInPlantLog: false)
            ->map(fn (Expense $expense): int => $expense->id)->all());
        Flux::modal('expense-record')->show();
    }

    public function record(ExpenseService $expenses): void
    {
        $this->resetErrorBag();
        $expense = $expenses->record(Carbon::parse($this->spentOn), (int) $this->categoryId, $this->amount, $this->paidBy,
            ['payee' => $this->payee, 'reference' => $this->reference, 'notes' => $this->notes], Auth::user());
        Flux::modal('expense-record')->close();
        $this->reset('amount', 'payee', 'reference', 'notes', 'similarIds');
        $this->month = $expense->spent_on->format('Y-m');
        $this->only = '';
        $this->dispatch('toast', type: 'success', message: 'Recorded the '.$expense->category->name.' expense for '.$expense->spent_on->format('j M Y').'.');
    }

    public function askCancel(int $expenseId): void
    {
        Expense::query()->standing()->findOrFail($expenseId);
        $this->cancellingId = $expenseId;
        $this->cancelReason = '';
        $this->resetErrorBag('cancelReason');
        Flux::modal('expense-cancel')->show();
    }

    public function confirmCancel(ExpenseService $expenses): void
    {
        $this->resetErrorBag();
        if ($this->cancellingId !== null) {
            $expenses->cancel(Expense::query()->findOrFail($this->cancellingId), $this->cancelReason, Auth::user());
            $this->dispatch('toast', type: 'success', message: 'Expense cancelled. It no longer counts in the money flow.');
        }
        $this->cancellingId = null;
        Flux::modal('expense-cancel')->close();
    }

    public function addCategory(ExpenseService $expenses): void
    {
        $category = $expenses->addCategory($this->newCategory, Auth::user());
        $this->newCategory = '';
        $this->categoryId = (string) $category->id;
        $this->dispatch('toast', type: 'success', message: 'Added '.$category->name.'.');
    }

    public function setCategoryActive(int $categoryId, bool $active, ExpenseService $expenses): void
    {
        $category = ExpenseCategory::query()->findOrFail($categoryId);
        $expenses->setCategoryActive($category, $active, Auth::user());
        if (! $active && $this->categoryId === (string) $categoryId) {
            $this->categoryId = '';
        }
        $this->dispatch('toast', type: 'success', message: $active ? $category->name.' is back on the list.' : $category->name.' is hidden from the list. Its past expenses stay.');
    }

    public function shift(int $months): void
    {
        $target = $this->period()->addMonths($months);
        $this->month = ($target->gt(BusinessDate::today()->startOfMonth()) ? BusinessDate::today() : $target)->format('Y-m');
    }

    private function period(): CarbonImmutable
    {
        $today = BusinessDate::today()->startOfMonth();
        if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $this->month) !== 1) {
            return $today;
        }
        $month = CarbonImmutable::createFromFormat('!Y-m', $this->month);

        return $month->gt($today) ? $today : $month;
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $period = $this->period();
        $expenses = Expense::query()->with(['category:id,name', 'recorder:id,name', 'canceller:id,name'])
            ->where('spent_on', '>=', $period->toDateString())->where('spent_on', '<', $period->addMonth()->toDateString())
            ->orderByDesc('spent_on')->orderByDesc('id')->get();
        $standing = $expenses->whereNull('cancelled_at');
        $byCategory = $standing->groupBy('expense_category_id')->map(fn ($rows) => [
            'id' => (string) $rows->first()->expense_category_id,
            'name' => $rows->first()->category->name,
            'amount' => $rows->reduce(fn (string $sum, Expense $e) => Decimal::add($sum, (string) $e->amount), '0.00'),
            'count' => $rows->count(),
        ])->sortByDesc(fn ($row) => (float) $row['amount'])->values();
        $total = $byCategory->reduce(fn (string $sum, array $row) => Decimal::add($sum, $row['amount']), '0.00');
        $cancelling = $this->cancellingId !== null ? $expenses->firstWhere('id', $this->cancellingId) ?? Expense::query()->with('category:id,name')->find($this->cancellingId) : null;
        $category = $this->categoryId !== '' ? ExpenseCategory::query()->find((int) $this->categoryId) : null;

        return [
            'period' => $period,
            'isCurrent' => $period->isSameMonth(BusinessDate::today()),
            // (The month's total and its bars stay whole; only the list is narrowed.)
            'expenses' => $this->only === '' ? $expenses : $expenses->where('expense_category_id', (int) $this->only)->values(),
            'onlyName' => $this->only === '' ? null : ExpenseCategory::query()->whereKey((int) $this->only)->value('name'),
            'byCategory' => $byCategory,
            'total' => $total,
            'categories' => ExpenseCategory::query()->orderByDesc('active')->orderBy('name')->get(),
            'pendingAmount' => Decimal::fromMoneyInput($this->amount),
            'pendingCategory' => $category,
            'cancelling' => $cancelling,
            'similar' => $this->similarIds === [] ? collect() : Expense::query()->with(['category:id,name', 'recorder:id,name'])->whereKey($this->similarIds)->orderByDesc('spent_on')->get(),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Expenses" description="All the money the business spends, with who was paid and how.">
        <x-slot:actions>
            <flux:button icon="arrows-right-left" :href="route('admin.money-flow')" wire:navigate>Money flow</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.notice variant="info">
        <strong>Enter each cost once.</strong> A cost logged in the plant log is added here for you, marked “From the plant log”.
        Pump hours, tank levels, electricity units and water tests go in the plant log.
        <x-slot:actions>
            <flux:button size="sm" icon="beaker" :href="route('admin.plant.index')" wire:navigate>Plant log</flux:button>
        </x-slot:actions>
    </x-ui.notice>

    <form wire:submit="review" class="ba-card space-y-4 p-5" aria-labelledby="record-heading">
        <flux:heading level="2" id="record-heading" size="lg">Record an expense</flux:heading>
        <div class="grid items-start grid-cols-[minmax(0,1fr)] gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <flux:input type="date" wire:model="spentOn" label="Date" :max="BusinessDate::today()->toDateString()" />
            <flux:select wire:model="categoryId" label="Spent on" placeholder="Choose…">
                <flux:select.group label="Water plant running costs">
                    @foreach ($categories->where('active', true)->whereNotNull('plant_measure') as $option)
                        <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
                    @endforeach
                </flux:select.group>
                @if ($categories->where('active', true)->whereNull('plant_measure')->isNotEmpty())
                    <flux:select.group label="Other spending">
                        @foreach ($categories->where('active', true)->whereNull('plant_measure') as $option)
                            <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
                        @endforeach
                    </flux:select.group>
                @endif
            </flux:select>
            <flux:input wire:model="amount" label="Amount (KES)" inputmode="decimal" placeholder="12,000" />
            <flux:select wire:model="paidBy" label="Paid by" placeholder="Choose…">
                @foreach (Expense::PAID_BY as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="payee" label="Paid to (optional)" placeholder="e.g. KPLC tokens" />
            <flux:input wire:model="reference" label="Receipt or M-Pesa code (optional)" />
            <div class="sm:col-span-2"><flux:input wire:model="notes" label="Notes (optional)" /></div>
        </div>
        <div class="flex justify-end">
            <flux:button type="submit" variant="primary" icon="plus">Record expense</flux:button>
        </div>
    </form>

    <div class="flex flex-wrap items-end gap-2">
        <flux:button icon="chevron-left" wire:click="shift(-1)" aria-label="Previous month" />
        <x-ui.month-select wire:model.live="month" :selected="$month" />
        @unless ($isCurrent)<flux:button icon="chevron-right" wire:click="shift(1)" aria-label="Next month" />@endunless
    </div>

    <section class="space-y-3" aria-labelledby="month-heading">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <flux:heading level="2" id="month-heading" size="lg" class="scroll-mt-28">{{ $period->format('F Y') }}</flux:heading>
            <span class="text-sm text-zinc-600">Spent <x-ui.money :amount="$total" class="font-semibold text-zinc-900" /></span>
        </div>

        @if ($byCategory->isNotEmpty())
            {{-- What the month's money went on, largest first: a bar for the share, the amount under the eye button. --}}
            <ul class="ba-card divide-y divide-zinc-100" aria-label="Spent by category">
                @foreach ($byCategory as $row)
                    @php $share = (float) $total > 0 ? (float) $row['amount'] / (float) $total * 100 : 0; @endphp
                    {{-- The amounts take a fixed width, so every bar is drawn on the same length; on a phone the bar has its own line. --}}
                    <li class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 px-4 py-2.5 text-sm sm:grid-cols-[10rem_minmax(0,1fr)_11rem]">
                        <button type="button" class="ba-touch-link min-w-0 truncate text-left font-medium text-zinc-900 underline-offset-2 hover:underline" aria-pressed="{{ $only === $row['id'] ? 'true' : 'false' }}"
                            wire:click="$set('only', '{{ $only === $row['id'] ? '' : $row['id'] }}')">{{ $row['name'] }}</button>
                        <span class="order-last col-span-2 h-2.5 overflow-hidden rounded-full bg-surface-muted sm:order-none sm:col-span-1" role="img" aria-label="{{ number_format($share, 0) }}% of the month's spending">
                            {{-- Money going out has one colour on every page (ChartColours). --}}
                            <span class="block h-full rounded-full" style="width: {{ round($share, 1) }}%; background: {{ \App\Support\ChartColours::MONEY_OUT }}"></span>
                        </span>
                        <span class="text-right tabular-nums"><x-ui.money :amount="$row['amount']" /> <span class="text-xs text-zinc-500">{{ number_format($share, 0) }}%</span></span>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($onlyName !== null)
            <div class="flex flex-wrap items-center gap-3 text-sm" role="status">
                <span>Showing <strong>{{ $onlyName }}</strong> only.</span>
                <flux:button size="sm" wire:click="$set('only', '')">Show all</flux:button>
            </div>
        @endif
        @if ($expenses->isEmpty() && $onlyName !== null)
            <x-ui.empty title="Nothing spent on {{ $onlyName }} in {{ $period->format('F Y') }}.">Choose another month, or show all.</x-ui.empty>
        @elseif ($expenses->isEmpty())
            <x-ui.empty title="No expenses recorded for {{ $period->format('F Y') }}.">Record one above, or log a running cost in the plant log.</x-ui.empty>
        @else
            <div class="overflow-x-auto rounded-xl border border-line bg-white">
                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="sr-only">Expenses in {{ $period->format('F Y') }}</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Spent on</th><th scope="col">Paid to</th><th scope="col">Paid by</th><th scope="col" class="text-right">Amount</th><th scope="col">Recorded by</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($expenses as $expense)
                            <tr @class(['text-zinc-500' => $expense->cancelled_at])>
                                <td data-label="Date" class="whitespace-nowrap">{{ $expense->spent_on->format('j M Y') }}</td>
                                <td data-label="Spent on" class="ba-stack-title">
                                    {{ $expense->category->name }}
                                    @if ($expense->plant_log_entry_id)<span class="block text-xs text-zinc-500">From the plant log</span>@endif
                                    @if ($expense->notes)<span class="block text-xs text-zinc-500">{{ $expense->notes }}</span>@endif
                                </td>
                                <td data-label="Paid to">{{ $expense->payee ?? '—' }}@if ($expense->reference)<span class="block text-xs text-zinc-500">{{ $expense->reference }}</span>@endif</td>
                                <td data-label="Paid by">{{ Expense::paidByLabel($expense->paid_by) }}</td>
                                <td data-label="Amount" class="ba-stack-key text-right">
                                    <x-ui.money :amount="(string) $expense->amount" :class="$expense->cancelled_at ? 'line-through' : ''" />
                                    @if ($expense->cancelled_at)
                                        <span class="block text-xs">Cancelled by {{ $expense->canceller?->name ?? 'an administrator' }}: {{ $expense->cancel_reason }}</span>
                                    @endif
                                </td>
                                <td data-label="Recorded by">{{ $expense->recorder?->name ?? '—' }}</td>
                                <td class="ba-table-actions">
                                    @unless ($expense->cancelled_at)
                                        <flux:button size="sm" variant="ghost" wire:click="askCancel({{ $expense->id }})">Cancel</flux:button>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="ba-card space-y-4 p-5" aria-labelledby="categories-heading">
        <div>
            <flux:heading level="2" id="categories-heading" size="lg">Categories</flux:heading>
            <flux:text class="mt-1">The plant's running costs are always here and make up the cost per cubic metre. Categories you add count in total spending only. A hidden category keeps its past expenses.</flux:text>
        </div>
        <form wire:submit="addCategory" class="flex flex-wrap items-end gap-2">
            <div class="w-72 max-w-full"><flux:input wire:model="newCategory" label="New category" placeholder="e.g. Salaries" /></div>
            <flux:button type="submit">Add category</flux:button>
        </form>
        <flux:error name="categories" />
        <ul class="flex flex-wrap gap-2" aria-label="Categories">
            @foreach ($categories as $option)
                <li @class(['inline-flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm', 'border-accent-line bg-accent-soft text-zinc-900' => $option->active, 'border-line text-zinc-500' => ! $option->active])>
                    <span>{{ $option->name }}@if ($option->plant_measure)<span class="text-zinc-600"> (plant running cost)</span>@endif</span>
                    @if ($option->plant_measure)
                        <flux:icon name="beaker" variant="micro" class="size-4 text-zinc-400" aria-hidden="true" />
                    @elseif ($option->active)
                        <button type="button" wire:click="setCategoryActive({{ $option->id }}, false)" class="ba-touch-link font-medium text-accent hover:underline">Hide<span class="sr-only"> {{ $option->name }}</span></button>
                    @else
                        <button type="button" wire:click="setCategoryActive({{ $option->id }}, true)" class="ba-touch-link font-medium text-accent hover:underline">Show<span class="sr-only"> {{ $option->name }}</span></button>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>

    <x-ui.confirm name="expense-record" title="Record this expense?" action="record" confirmLabel="Record expense">
        <p>
            <strong>{{ $pendingCategory?->name ?? 'Expense' }}</strong>:
            @if ($pendingAmount)<x-ui.money :amount="$pendingAmount" class="font-semibold" />@endif
            on {{ $spentOn ? \Carbon\Carbon::parse($spentOn)->format('j M Y') : '' }},
            paid by {{ Expense::paidByLabel($paidBy ?: null) }}@if (filled($payee)) to {{ $payee }}@endif.
        </p>
        @if ($similar->isNotEmpty())
            <x-ui.notice variant="warning">
                <p class="font-semibold">Check: this may already be recorded from the plant log.</p>
                @foreach ($similar as $other)
                    <p>{{ $other->category->name }}, <x-ui.money :amount="(string) $other->amount" /> on {{ $other->spent_on->format('j M Y') }}, by {{ $other->recorder?->name ?? 'an administrator' }}</p>
                @endforeach
                <p>If it is the same cost, go back: recording it again counts it twice.</p>
            </x-ui.notice>
        @endif
        <p>It counts as money out on the Money flow page.</p>
    </x-ui.confirm>

    <x-ui.confirm name="expense-cancel" title="Cancel this expense?" action="confirmCancel" confirmLabel="Cancel expense" danger>
        @if ($cancelling)
            <p><strong>{{ $cancelling->category->name }}</strong>: <x-ui.money :amount="(string) $cancelling->amount" class="font-semibold" /> on {{ $cancelling->spent_on->format('j M Y') }}. It stays on the list, crossed out, and no longer counts as money out.</p>
        @endif
        <flux:input wire:model="cancelReason" label="Why cancel it?" placeholder="e.g. recorded twice" />
    </x-ui.confirm>
</div>
