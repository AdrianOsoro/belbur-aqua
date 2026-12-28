<?php

use App\Models\Meter;
use App\Queries\MeterHealth;
use App\Queries\SheetHistory;
use App\Services\MeterStockService;
use App\Services\WorkOrderService;
use Flux\Flux;
use Livewire\Attributes\Locked;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Meters')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $status = '';

    #[Url]
    public string $search = '';

    #[Url]
    public string $sort = 'number';

    /** Only meters on active connections not read for three months. */
    #[Url]
    public bool $unread = false;

    public string $newMeters = '';

    public string $newNotes = '';

    public ?int $editingId = null;

    public string $newStatus = '';

    public string $statusNote = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'search', 'sort', 'unread'], true)) {
            $this->resetPage();
        }
    }

    public function addStock(MeterStockService $stock): void
    {
        $result = $stock->addToStock($this->newMeters, Auth::user(), $this->newNotes);
        $this->reset('newMeters', 'newNotes');
        Flux::modal('add-meters')->close();
        if ($result['added'] !== []) {
            // Straight to the meters just added, whatever the list was showing.
            $this->reset('search', 'sort', 'unread');
            $this->status = 'AVAILABLE';
            $this->resetPage();
        }
        $this->dispatch('toast', message: count($result['added']).' added to stock'.($result['skipped'] ? '; already registered: '.implode(', ', $result['skipped']) : '').'.', type: $result['added'] === [] ? 'info' : 'success');
    }

    public function edit(int $id): void
    {
        $this->resetValidation();
        $this->editingId = $id;
        $this->newStatus = (string) Meter::query()->whereKey($id)->value('status');
        $this->statusNote = '';
    }

    public function saveStatus(MeterStockService $stock): void
    {
        $stock->setStatus(Meter::query()->findOrFail($this->editingId), $this->newStatus, $this->statusNote, Auth::user());
        $this->editingId = null;
    }

    /** The installation a fault is being reported for, while the confirmation is open. */
    #[Locked]
    public ?int $faultInstallationId = null;

    /** Say which meter and customer before raising the replacement job. */
    public function askReportFault(int $installationId): void
    {
        $this->faultInstallationId = $installationId;
        Flux::modal('confirm-report-fault')->show();
    }

    public function confirmReportFault(WorkOrderService $jobs): void
    {
        if ($this->faultInstallationId !== null) {
            $this->reportFault($this->faultInstallationId, $jobs);
        }
        $this->faultInstallationId = null;
        Flux::modal('confirm-report-fault')->close();
    }

    /** An installed meter that is not working: raise a job to replace it. */
    public function reportFault(int $installationId, WorkOrderService $jobs): void
    {
        $installation = \App\Models\MeterInstallation::query()->with('meter')->whereNull('removed_at')->find($installationId);
        if ($installation === null) {
            // The page was opened before the meter came off (connection closed, meter replaced).
            $this->dispatch('toast', message: 'This meter is no longer on a connection: nothing to report. The list has been refreshed.', type: 'error');

            return;
        }
        $job = $jobs->raiseMeterFault($installation->connection_id, [
            'title' => 'Meter '.$installation->meter->meter_number.' faulty – replace or repair',
        ], Auth::user());
        $this->dispatch('toast', message: match (true) {
            ! $job->isOpen() => 'Fault recorded as '.$job->number().', but no crew is sent: the customer is inactive. It reopens if they are reactivated.',
            $job->wasRecentlyCreated => $job->number().' raised to replace the meter.',
            default => $job->number().' is already open for this meter: no second job raised.',
        }, type: $job->wasRecentlyCreated || ! $job->isOpen() ? 'success' : 'info');
    }

    /** Meters on active connections for over three months with no reading in that time, an estimate aside: in the app or the Sheet. */
    private function notRead(): \Illuminate\Database\Query\Builder
    {
        $since = BusinessDate::today()->subMonths(3)->toDateString();

        return DB::table('meter_installations as i')->whereNull('i.removed_at')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')->where('c.status', 'ACTIVE')->where('i.installed_at', '<', $since)
            ->whereNotIn('i.id', DB::table('meter_readings')->where('is_estimated', false)->where('reading_date', '>=', $since)->select('meter_installation_id'))
            ->whereNotIn('i.id', SheetHistory::readings()->where('h.billed_on', '>=', $since)->select('i.id'));
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $current = DB::table('meter_installations as i')->whereNull('i.removed_at')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->select('i.meter_id', 'i.id as installation_id', 'i.installed_at', 'c.connection_number', 'c.zone', 'c.status as connection_status', 'cu.id as customer_id', 'cu.name as customer_name', 'cu.customer_number')
            ->selectRaw(MeterHealth::SINCE.' AS since');
        $readings = DB::table('meter_readings as r')->join('meter_installations as ri', 'ri.id', '=', 'r.meter_installation_id')
            ->selectRaw('ri.meter_id, r.reading_value, r.reading_date, r.is_estimated, NULL::date AS sheet_month, r.id')
            ->unionAll(SheetHistory::readings()->selectRaw('i.meter_id, h.current_reading, h.billed_on, false, h.billing_period, 0'));
        // On the same day, the app's own reading.
        $lastReading = DB::query()->fromSub($readings, 'every')->selectRaw('DISTINCT ON (meter_id) meter_id, reading_value, reading_date, is_estimated, sheet_month')
            ->orderBy('meter_id')->orderByDesc('reading_date')->orderByDesc('id');
        $firstUse = DB::table('meter_installations')->groupBy('meter_id')->selectRaw('meter_id, MIN(installed_at) AS first_installed, COUNT(*) AS installs');

        $meters = DB::table('meters as m')
            ->leftJoinSub($current, 'cur', 'cur.meter_id', '=', 'm.id')
            ->leftJoinSub($lastReading, 'lr', 'lr.meter_id', '=', 'm.id')
            ->leftJoinSub($firstUse, 'fu', 'fu.meter_id', '=', 'm.id')
            ->when($this->status !== '', fn ($q) => $q->where('m.status', $this->status))
            ->when($this->unread, fn ($q) => $q->whereIn('cur.installation_id', $this->notRead()->select('i.id')))
            ->when(trim($this->search) !== '', function ($q) {
                $like = '%'.addcslashes(trim($this->search), '%_\\').'%';
                $q->where(fn ($q) => $q->where('m.meter_number', 'ilike', $like)->orWhere('m.meter_number', 'ilike', '%'.addcslashes(\App\Models\Meter::clean($this->search), '%_\\').'%')->orWhere('cur.customer_name', 'ilike', $like)
                    ->orWhere('cur.customer_number', 'ilike', $like)->orWhere('cur.connection_number', 'ilike', $like)->orWhere('cur.zone', 'ilike', $like));
            })
            ->select('m.id', 'm.meter_number', 'm.status', 'm.notes', 'cur.installation_id', 'cur.connection_number', 'cur.zone', 'cur.connection_status', 'cur.customer_id', 'cur.customer_name',
                'lr.reading_value', 'lr.reading_date', 'lr.is_estimated', 'lr.sheet_month', 'fu.installs')
            ->selectRaw('COALESCE(cur.since, fu.first_installed) AS in_use_since')
            ->when($this->sort === 'oldest', fn ($q) => $q->orderByRaw('COALESCE(cur.since, fu.first_installed) NULLS LAST'), fn ($q) => $q->orderBy($this->sort === 'zone' ? 'cur.zone' : 'm.meter_number'))
            ->orderBy('m.meter_number');
        $meters = \App\Support\Paging::within($this, fn () => (clone $meters)->paginate(25));

        return [
            'meters' => $meters,
            'counts' => DB::table('meters')->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all(),
            'notRead' => $this->notRead()->count(),
            'today' => BusinessDate::today(),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Meters" description="Every meter: where it is and its last reading.">
        <x-slot:actions>
            <flux:button variant="primary" icon="plus" x-on:click="$flux.modal('add-meters').show()">Add meters</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
        <x-ui.stat label="All meters" :pressed="$status === ''" wire:click="$set('status', '')">{{ number_format(array_sum($counts)) }}</x-ui.stat>
        @foreach (Meter::STATUSES as $value => $label)
            <x-ui.stat :label="$label" :pressed="$status === $value" wire:click="$set('status', '{{ $value }}')"
                :tone="in_array($value, ['FAULTY', 'LOST'], true) && ($counts[$value] ?? 0) > 0 ? 'danger' : null">{{ number_format($counts[$value] ?? 0) }}</x-ui.stat>
        @endforeach
    </div>
    @if ($notRead > 0 || $unread)
        <x-ui.notice :variant="$notRead > 0 ? 'warning' : 'info'">
            {{ $notRead === 0 ? 'Every meter has been read in the last 3 months.' : number_format($notRead).' '.Str::plural('meter', $notRead).' '.($notRead === 1 ? 'has' : 'have').' not been read for 3 months.' }}
            <x-slot:actions>
                <flux:button size="sm" wire:click="$set('unread', {{ $unread ? 'false' : 'true' }})">{{ $unread ? 'Show all meters' : 'Show them' }}</flux:button>
            </x-slot:actions>
        </x-ui.notice>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-56 flex-1"><flux:input wire:model.live.debounce.300ms="search" label="Search" icon="magnifying-glass" placeholder="Meter, customer or zone" size="sm" /></div>
        <flux:select wire:model.live="sort" label="Order" size="sm" class="w-44">
            <flux:select.option value="number">Meter number</flux:select.option>
            <flux:select.option value="zone">Zone</flux:select.option>
            <flux:select.option value="oldest">Oldest first</flux:select.option>
        </flux:select>
    </div>

    <div class="ba-tablewrap rounded-xl border border-line bg-white">
        <table class="ba-table ba-table-stack">
            <caption class="sr-only">Meters</caption>
            <thead><tr><th scope="col">Meter</th><th scope="col">Status</th><th scope="col">Where</th><th scope="col" class="sm:max-md:hidden">In service since</th><th scope="col">Last reading</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                @forelse ($meters as $meter)
                    <tr wire:key="meter-{{ $meter->id }}">
                        <td data-label="Meter" class="ba-stack-title font-medium">{{ $meter->meter_number }}@if ($meter->notes)<span class="block whitespace-pre-line text-xs font-normal text-zinc-500">{{ Str::limit($meter->notes, 120) }}</span>@endif</td>
                        <td data-label="Status" @class(['ba-stack-key' => $editingId !== $meter->id])>
                            @if ($editingId === $meter->id)
                                <form wire:submit="saveStatus" class="space-y-1">
                                    <flux:select wire:model="newStatus" size="sm">
                                        @foreach (['AVAILABLE', 'FAULTY', 'LOST', 'RETIRED'] as $value)<flux:select.option :value="$value">{{ Meter::STATUSES[$value] }}</flux:select.option>@endforeach
                                    </flux:select>
                                    <flux:input wire:model="statusNote" size="sm" placeholder="Note (optional)" />
                                    <flux:error name="status" />
                                    <div class="flex gap-1"><flux:button size="sm" type="submit" variant="primary">Save</flux:button><flux:button size="sm" variant="ghost" wire:click="$set('editingId', null)">Cancel</flux:button></div>
                                </form>
                            @else
                                <x-ui.status-badge :status="$meter->status" />
                            @endif
                        </td>
                        <td data-label="Where">
                            @if ($meter->customer_id)
                                <a class="text-accent hover:underline" href="{{ route('admin.billing.accounts.show', ['customer' => $meter->customer_id, 'tab' => 'connections']) }}" wire:navigate>{{ $meter->customer_name }}</a>
                                <span class="block text-xs text-zinc-500">{{ $meter->connection_number }}@if ($meter->zone) · {{ $meter->zone }}@endif @if ($meter->connection_status !== 'ACTIVE') · {{ strtolower($meter->connection_status) }}@endif</span>
                            @else
                                <span class="text-zinc-500">Not on a connection</span>
                            @endif
                        </td>
                        <td data-label="In service since" class="sm:max-md:hidden">
                            @if ($meter->in_use_since)
                                {{ \Carbon\CarbonImmutable::parse($meter->in_use_since)->format('M Y') }}
                                <span class="block text-xs text-zinc-500">{{ number_format(\Carbon\CarbonImmutable::parse($meter->in_use_since)->floatDiffInYears($today), 1) }} years @if ($meter->installs > 1) · {{ $meter->installs }} installs @endif</span>
                            @else — @endif
                        </td>
                        <td data-label="Last reading">
                            @if ($meter->reading_date)
                                {{ \App\Support\Decimal::quantity((string) $meter->reading_value) }} m³
                                <span class="block text-xs text-zinc-500">{{ $meter->sheet_month ? \Carbon\CarbonImmutable::parse($meter->sheet_month)->format('M Y').' · Google Sheet' : \Carbon\CarbonImmutable::parse($meter->reading_date)->format('j M Y') }}@if ($meter->is_estimated) · estimated @endif</span>
                            @else — @endif
                        </td>
                        <td class="ba-table-actions whitespace-nowrap text-right">
                            @if ($meter->installation_id)
                                <flux:button size="sm" variant="ghost" wire:click="askReportFault({{ $meter->installation_id }})">Report fault</flux:button>
                            @elseif ($editingId !== $meter->id)
                                <flux:button size="sm" variant="ghost" wire:click="edit({{ $meter->id }})">Change status</flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-ui.empty title="No meters match">Try another search, or choose All meters.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
        @if ($meters->hasPages())<div class="p-3">{{ $meters->links() }}</div>@endif
    </div>

    @php($faultMeter = $faultInstallationId ? \App\Models\MeterInstallation::query()->with(['meter:id,meter_number', 'connection:id,connection_number,customer_id', 'connection.customer:id,name'])->find($faultInstallationId) : null)
    <x-ui.confirm name="confirm-report-fault" title="Report this meter faulty?" action="confirmReportFault" confirmLabel="Raise replacement job">
        @if ($faultMeter)
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                <dt class="text-zinc-500">Meter</dt><dd class="font-medium text-zinc-900">{{ $faultMeter->meter?->meter_number }}</dd>
                <dt class="text-zinc-500">Customer</dt><dd>{{ $faultMeter->connection?->customer?->name }} · {{ $faultMeter->connection?->connection_number }}</dd>
            </dl>
        @endif
        <p>A job to replace or repair the meter is added to Jobs. If one is already open for this meter, no second job is raised.</p>
    </x-ui.confirm>

    <flux:modal name="add-meters" class="w-full max-w-lg">
        <form wire:submit="addStock" class="space-y-4">
            <flux:heading level="2" size="lg">Add meters to stock</flux:heading>
            <flux:textarea wire:model="newMeters" label="Meter numbers" rows="4" placeholder="One per line, or separated by commas" autofocus />
            <flux:input wire:model="newNotes" label="Notes (optional)" placeholder="e.g. Bought Nov 2026, batch of 20" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="addStock">Add to stock</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
