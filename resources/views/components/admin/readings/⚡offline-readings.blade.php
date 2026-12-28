<?php

use App\Models\OfflineReading;
use App\Services\OfflineReadingService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/*
 * Readings taken on a phone with no signal that could not be saved as they stood (OfflineReadingService):
 * far above usual use without the dial checked, a second reading the same day, the connection or meter
 * changed meanwhile... Each says why. The office saves it (ticking what was checked) or sets it aside.
 */
new #[Title('Readings from phones')] class extends Component
{
    use WithPagination;

    public string $show = 'HELD';

    /** @var array<int, bool> per held reading: the dial was checked, the reading is right */
    public array $confirmHighUse = [];

    /** @var array<int, bool> per held reading: save it beside the other reading taken that day */
    public array $confirmSameDay = [];

    /** @var array<int, string> per held reading: why it is set aside */
    public array $discardReason = [];

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function save(int $id, OfflineReadingService $offline): void
    {
        $reading = OfflineReading::query()->findOrFail($id);
        try {
            $offline->save($reading, Auth::user(), (bool) ($this->confirmHighUse[$id] ?? false), (bool) ($this->confirmSameDay[$id] ?? false));
        } catch (ValidationException $refused) {
            $this->addError('offline.'.$id, collect($refused->errors())->flatten()->implode(' '));

            return;
        }
        $this->dispatch('toast', message: 'Reading saved for '.$reading->connection->connection_number.'.', type: 'success');
    }

    public function discard(int $id, OfflineReadingService $offline): void
    {
        $reading = OfflineReading::query()->findOrFail($id);
        try {
            $offline->discard($reading, Auth::user(), (string) ($this->discardReason[$id] ?? ''));
        } catch (ValidationException $refused) {
            $this->addError('offline.'.$id, collect($refused->errors())->flatten()->implode(' '));

            return;
        }
        $this->dispatch('toast', message: 'Reading set aside.', type: 'success');
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        return [
            'readings' => \App\Support\Paging::within($this, fn () => OfflineReading::query()
                ->with(['agent:id,name', 'connection:id,connection_number,customer_id', 'connection.customer:id,name', 'installation.meter:id,meter_number', 'meterReading:id,reading_value'])
                ->where('status', in_array($this->show, ['HELD', 'SAVED', 'DISCARDED'], true) ? $this->show : 'HELD')
                ->orderBy($this->show === 'HELD' ? 'read_at' : 'updated_at', $this->show === 'HELD' ? 'asc' : 'desc')->orderBy('id')
                ->paginate(25)),
            'heldCount' => OfflineReading::query()->where('status', OfflineReading::HELD)->count(),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Readings from phones" description="Readings taken with no signal that could not be saved on arrival. Each says why. Check it, then save it or set it aside." />

    <x-ui.segments>
        <x-ui.segment :on="$show === 'HELD'" :count="$heldCount" wire:click="$set('show', 'HELD')">Waiting</x-ui.segment>
        <x-ui.segment :on="$show === 'SAVED'" wire:click="$set('show', 'SAVED')">Saved</x-ui.segment>
        <x-ui.segment :on="$show === 'DISCARDED'" wire:click="$set('show', 'DISCARDED')">Set aside</x-ui.segment>
    </x-ui.segments>

    <div class="space-y-4">
        @forelse ($readings as $reading)
            <article wire:key="offline-{{ $reading->id }}" class="rounded-xl border border-zinc-200 bg-white p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="font-semibold">{{ $reading->connection->customer?->name }} · {{ $reading->connection->connection_number }}</h2>
                        <p class="text-sm text-zinc-600">
                            Meter {{ $reading->installation->meter?->meter_number ?? '—' }} ·
                            read {{ $reading->read_at->timezone(BusinessDate::timezone())->format('j M Y H:i') }} by {{ $reading->agent?->name }},
                            sent {{ $reading->received_at->timezone(BusinessDate::timezone())->format('j M H:i') }}
                        </p>
                    </div>
                    <p class="font-mono text-2xl tabular-nums">{{ Decimal::quantity((string) $reading->reading_value) }} m³</p>
                </div>

                @if ($reading->held_reason)
                    <x-ui.notice :variant="$reading->status === 'HELD' ? 'warning' : 'info'" class="mt-3">{{ $reading->held_reason }}</x-ui.notice>
                @endif
                @if ($reading->notes)
                    <p class="mt-2 text-sm"><span class="font-medium">Agent's note:</span> {{ $reading->notes }}</p>
                @endif
                @if ($reading->photo_path)
                    <a href="{{ route('admin.readings.offline.photo', $reading) }}" target="_blank" rel="noopener" class="mt-3 inline-block">
                        <img src="{{ route('admin.readings.offline.photo', $reading) }}" alt="Photo of the meter dial taken with this reading" class="h-32 rounded-lg border object-cover" loading="lazy" />
                    </a>
                @endif

                @if ($reading->status === 'HELD')
                    @php($ask = app(OfflineReadingService::class)->questions($reading))
                    @if ($ask)
                        <dl class="mt-3 flex flex-wrap gap-x-8 gap-y-2 text-sm">
                            <div><dt class="text-zinc-500">Last reading</dt><dd class="font-medium tabular-nums">{{ Decimal::quantity($ask['previous']) }} m³</dd></div>
                            <div><dt class="text-zinc-500">Water used since</dt><dd class="font-medium tabular-nums">{{ Decimal::quantity($ask['used']) }} m³</dd></div>
                            @if ($ask['sameDay'] !== null)
                                <div><dt class="text-zinc-500">Already saved that day</dt><dd class="font-medium tabular-nums">{{ Decimal::quantity($ask['sameDay']) }} m³</dd></div>
                            @endif
                        </dl>
                    @endif
                    <div class="mt-4 space-y-3 border-t border-zinc-100 pt-4">
                        @error('offline.'.$reading->id) <x-ui.notice variant="error">{{ $message }}</x-ui.notice> @enderror
                        {{-- Only the ticks this reading needs: both used to show whatever the reason. --}}
                        @if ($ask && ($ask['highUse'] || $ask['sameDay'] !== null))
                            <div class="flex flex-wrap gap-x-6 gap-y-2">
                                @if ($ask['highUse'])<flux:checkbox wire:model="confirmHighUse.{{ $reading->id }}" label="The dial was checked: the reading is right" />@endif
                                @if ($ask['sameDay'] !== null)<flux:checkbox wire:model="confirmSameDay.{{ $reading->id }}" label="Save it beside the other reading that day" />@endif
                            </div>
                        @endif
                        <div class="flex flex-wrap items-end gap-3">
                            <flux:button wire:click="save({{ $reading->id }})" variant="primary">Save reading</flux:button>
                            <div class="flex flex-wrap items-end gap-2">
                                <flux:input wire:model="discardReason.{{ $reading->id }}" label="Or set aside, because" placeholder="e.g. Typed twice; the second is right" class="min-w-64" />
                                <flux:button wire:click="discard({{ $reading->id }})" variant="filled">Set aside</flux:button>
                            </div>
                        </div>
                    </div>
                @elseif ($reading->status === 'SAVED' && $reading->meterReading)
                    <p class="mt-3 text-sm text-zinc-600">Saved as reading #{{ $reading->meter_reading_id }}.</p>
                @endif
            </article>
        @empty
            <x-ui.empty title="{{ $show === 'HELD' ? 'Nothing waiting.' : 'None yet.' }}">Readings sent from phones that need a decision appear here.</x-ui.empty>
        @endforelse
    </div>
    {{ $readings->links() }}
</div>
