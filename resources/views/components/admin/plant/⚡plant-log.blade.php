<?php

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PlantLogEntry;
use App\Models\SourceMeter;
use App\Services\ExpenseService;
use App\Services\PlantLogService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\Carbon;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Plant log')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $group = '';

    public string $loggedOn = '';

    public string $measure = 'PUMP_HOURS';

    public string $value = '';

    public string $sourceMeterId = '';

    public string $notes = '';

    /** @var list<int> expenses the cost being logged may repeat, waiting for the confirmation */
    #[Locked]
    public array $similarIds = [];

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        $this->loggedOn = BusinessDate::today()->toDateString();
    }

    /** Log it, unless it is a cost that may already be on the Expenses page: then ask first. */
    public function save(PlantLogService $service, ExpenseService $expenses): void
    {
        $this->validate(['loggedOn' => ['required', 'date'], 'value' => ['required', 'numeric', 'min:0']]);
        $this->similarIds = $this->similarExpenses($expenses);
        if ($this->similarIds !== []) {
            Flux::modal('plant-cost-again')->show();

            return;
        }
        $this->log($service);
    }

    /** The administrator has seen the similar expense and says this is another cost. */
    public function logAnyway(PlantLogService $service): void
    {
        $this->validate(['loggedOn' => ['required', 'date'], 'value' => ['required', 'numeric', 'min:0']]);
        $this->log($service);
        Flux::modal('plant-cost-again')->close();
    }

    /** @return list<int> */
    private function similarExpenses(ExpenseService $expenses): array
    {
        $category = ExpenseCategory::query()->where('plant_measure', $this->measure)->first();
        // (A value it cannot read, such as 1e3, is left for the service to refuse with its own message.)
        $amount = Decimal::fromMoneyInput($this->value);
        if ($category === null || $amount === null) {
            return [];
        }

        return array_values($expenses->onTheOtherPage(Carbon::parse($this->loggedOn), $category->id, $amount, enteringInPlantLog: true)
            ->map(fn (Expense $expense): int => $expense->id)->all());
    }

    private function log(PlantLogService $service): void
    {
        $entry = $service->record(Carbon::parse($this->loggedOn), $this->measure, (string) $this->value, Auth::user(), $this->sourceMeterId !== '' ? (int) $this->sourceMeterId : null, $this->notes);
        $this->reset('value', 'notes', 'similarIds');
        $this->dispatch('toast', message: $entry->outOfRange() ? 'Logged. The result is out of range, so an urgent job was raised.' : 'Logged.', type: $entry->outOfRange() ? 'error' : 'success');
    }

    /** @return array<string, mixed> */
    public function with(PlantLogService $service): array
    {
        $groups = array_keys(array_filter(PlantLogEntry::MEASURES, fn ($m) => $this->group === '' || $m['group'] === $this->group));

        return [
            'entries' => \App\Support\Paging::within($this, fn () => PlantLogEntry::query()->with(['sourceMeter:id,name', 'recorder:id,name'])->whereIn('measure', $groups)->latest('logged_on')->latest('id')->paginate(25)),
            'costs' => $service->monthlyCosts(6),
            'isCost' => (PlantLogEntry::definition($this->measure)['group'] ?? '') === 'cost',
            'similar' => $this->similarIds === [] ? collect() : Expense::query()->with(['category:id,name', 'recorder:id,name'])->whereKey($this->similarIds)->orderByDesc('spent_on')->get(),
            'sources' => SourceMeter::query()->orderBy('sort_order')->get(['id', 'name']),
            'latestQuality' => collect(array_keys(array_filter(PlantLogEntry::MEASURES, fn ($m) => $m['group'] === 'quality')))
                ->mapWithKeys(fn ($m) => [$m => PlantLogEntry::query()->where('measure', $m)->latest('logged_on')->latest('id')->first()]),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Plant log" description="How the water plant is running: pump hours, tank levels, electricity and chemicals used, water tests, and what each cubic metre costs." />

    <x-ui.notice variant="info">
        <strong>Enter each cost once.</strong> A plant cost logged here is added to Expenses for you. To keep who was paid and the receipt,
        record it on Expenses instead: it still counts in the cost per cubic metre below. All other spending goes on Expenses.
        <x-slot:actions>
            <flux:button size="sm" icon="banknotes" :href="route('admin.expenses.index')" wire:navigate>Expenses</flux:button>
        </x-slot:actions>
    </x-ui.notice>

    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Latest water tests">
        @foreach ($latestQuality as $measure => $entry)
            @php($def = PlantLogEntry::MEASURES[$measure])
            @if ($entry)
                <x-ui.stat :label="$def['label']" :hint="$entry->logged_on->format('j M').' · '.($entry->outOfRange() ? 'out of range' : 'OK')" :tone="$entry->outOfRange() ? 'danger' : null" :highlight="$entry->outOfRange()">{{ Decimal::format((string) $entry->value, 2) }} {{ $def['unit'] }}</x-ui.stat>
            @else
                <x-ui.stat :label="$def['label']" hint="Not tested yet">—</x-ui.stat>
            @endif
        @endforeach
    </section>

    <form wire:submit="save" class="ba-card flex flex-wrap items-end gap-3 p-4">
        <flux:input type="date" wire:model="loggedOn" label="Date" :max="BusinessDate::today()->toDateString()" class="w-40" />
        <flux:select wire:model.live="measure" label="What" class="w-64">
            @foreach (['running' => 'Running the plant', 'quality' => 'Water tests', 'cost' => 'Costs (also added to Expenses)'] as $groupKey => $groupLabel)
                <flux:select.group :label="$groupLabel">
                    @foreach (array_filter(PlantLogEntry::MEASURES, fn ($m) => $m['group'] === $groupKey) as $key => $def)<flux:select.option :value="$key">{{ $def['label'] }}{{ $def['unit'] ? ' ('.$def['unit'].')' : '' }}</flux:select.option>@endforeach
                </flux:select.group>
            @endforeach
        </flux:select>
        <flux:input wire:model="value" type="number" step="0.0001" min="0" :label="(PlantLogEntry::MEASURES[$this->measure]['unit'] ?? '') !== '' ? 'Value ('.PlantLogEntry::MEASURES[$this->measure]['unit'].')' : 'Value'" class="w-40" />
        @if ($sources->isNotEmpty())
            <flux:select wire:model="sourceMeterId" label="Where (optional)" class="w-48">
                <flux:select.option value="">Whole scheme</flux:select.option>
                @foreach ($sources as $source)<flux:select.option :value="$source->id">{{ $source->name }}</flux:select.option>@endforeach
            </flux:select>
        @endif
        <div class="min-w-48 flex-1"><flux:input wire:model="notes" label="Notes (optional)" /></div>
        <flux:button type="submit" variant="primary">Log</flux:button>
        {{-- (Value and date show their own messages at the field: repeated here, each refusal showed twice.) --}}
        <flux:error name="measure" />
        @if ($isCost)
            <p class="w-full text-sm text-zinc-600" role="status">This cost is also added to Expenses. If it is already recorded there, do not log it again.</p>
        @endif
    </form>

    <section class="space-y-2" aria-labelledby="costs-heading">
        <flux:heading level="2" id="costs-heading" size="lg">Running cost per cubic metre</flux:heading>
        <flux:text>Electricity, fuel, chemicals and repairs, from here and Expenses, divided by the water pumped and the water billed.</flux:text>
        <div class="overflow-x-auto rounded-xl border bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <caption class="sr-only">Running cost per cubic metre, by month</caption>
                <thead><tr><th scope="col">Month</th><th scope="col" class="text-right">Running costs</th><th scope="col" class="text-right">Pumped m³</th><th scope="col" class="text-right">KES per m³ pumped</th><th scope="col" class="text-right">Billed m³</th><th scope="col" class="text-right">KES per m³ billed</th><th scope="col" class="text-right">Pump hours</th></tr></thead>
                <tbody>
                    @foreach (array_reverse($costs) as $row)
                        <tr>
                            <td data-label="Month" class="font-medium">{{ $row['period']->format('M Y') }}</td>
                            <td data-label="Running costs" class="text-right tabular-nums"><x-ui.money :amount="$row['cost']" /></td>
                            <td data-label="Pumped m³" class="text-right tabular-nums">{{ $row['extracted'] !== null ? Decimal::format((string) $row['extracted'], 0) : '—' }}</td>
                            <td data-label="KES per m³ pumped" class="text-right tabular-nums">@if ($row['perExtracted'] !== null)<x-ui.money :amount="$row['perExtracted']" />@else — @endif</td>
                            <td data-label="Billed m³" class="text-right tabular-nums">{{ Decimal::format((string) $row['billed'], 0) }}</td>
                            <td data-label="KES per m³ billed" class="text-right tabular-nums">@if ($row['perBilled'] !== null)<x-ui.money :amount="$row['perBilled']" />@else — @endif</td>
                            <td data-label="Pump hours" class="text-right tabular-nums">{{ $row['pumpHours'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="space-y-2" aria-labelledby="log-heading">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading level="2" id="log-heading" size="lg">Log</flux:heading>
            <flux:select wire:model.live="group" size="sm" class="w-48" aria-label="Show log entries for">
                <flux:select.option value="">Everything</flux:select.option>
                <flux:select.option value="running">Running</flux:select.option>
                <flux:select.option value="cost">Costs</flux:select.option>
                <flux:select.option value="quality">Water tests</flux:select.option>
            </flux:select>
        </div>
        <div class="overflow-x-auto rounded-xl border bg-white">
            <table class="ba-table ba-table-stack w-full text-sm">
                <thead><tr><th>Date</th><th>What</th><th class="text-right">Value</th><th>Where</th><th>Notes</th><th>By</th></tr></thead>
                <tbody>
                    @forelse ($entries as $entry)
                        @php($def = PlantLogEntry::MEASURES[$entry->measure] ?? ['label' => $entry->measure, 'unit' => ''])
                        <tr>
                            <td data-label="Date">{{ $entry->logged_on->format('j M Y') }}</td>
                            <td data-label="What">{{ $def['label'] }}</td>
                            <td data-label="Value" class="text-right tabular-nums">@if ($def['unit'] === 'KES')<x-ui.money :amount="(string) $entry->value" />@else {{ Decimal::format((string) $entry->value, 2) }} {{ $def['unit'] }} @endif
                                @if ($entry->outOfRange())<flux:badge size="sm" color="red" class="ml-1">Out of range</flux:badge>@endif</td>
                            <td data-label="Where">{{ $entry->sourceMeter?->name ?? '—' }}</td>
                            <td data-label="Notes" class="!whitespace-normal">{{ $entry->notes }}</td>
                            <td data-label="By">{{ $entry->recorder?->name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-0"><x-ui.empty title="Nothing logged yet.">Use the form above to log pump hours, costs or a water test.</x-ui.empty></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $entries->links() }}
    </section>

    <x-ui.confirm name="plant-cost-again" title="Is this already on Expenses?" action="logAnyway" confirmLabel="It is another cost, log it">
        <p>The same amount was recorded on the Expenses page:</p>
        @foreach ($similar as $other)
            <p><strong>{{ $other->category->name }}</strong>: <x-ui.money :amount="(string) $other->amount" class="font-semibold" /> on {{ $other->spent_on->format('j M Y') }}@if ($other->payee), paid to {{ $other->payee }}@endif, by {{ $other->recorder?->name ?? 'an administrator' }}</p>
        @endforeach
        <p>If it is the same cost, go back: it already counts in the cost per cubic metre, and logging it again counts it twice.</p>
    </x-ui.confirm>
</div>
