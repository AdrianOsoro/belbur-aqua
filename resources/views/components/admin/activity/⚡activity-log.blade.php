<?php

use App\Models\Activity;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Activity log')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $type = '';

    #[Url]
    public string $record = '';

    #[Url]
    public string $actor = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $entries = Activity::query()->with('actor:id,name')->latest('id');
        if ($this->type !== '') {
            $entries->where('subject_type', $this->type);
        }
        if ($this->record !== '') {
            $entries->where('subject_id', $this->record);
        }
        if (ctype_digit($this->actor)) {
            $entries->where('actor_id', (int) $this->actor);
        }
        if (($search = trim($this->search)) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $entries->where(fn ($q) => $q->where('subject_label', 'ilike', $like)->orWhere('description', 'ilike', $like));
        }

        return [
            'entries' => \App\Support\Paging::within($this, fn () => (clone $entries)->paginate(50)),
            'types' => Activity::query()->distinct()->orderBy('subject_type')->pluck('subject_type'),
            'actors' => User::query()->orderBy('name')->get(['id', 'name']),
        ];
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Activity log" description="Who did what: customers, connections, meters, tariffs, fees, staff, settings, payment plans, reversed or moved payments, cash banked and texts sent again. Bills and reading corrections keep their own detailed history on each account." />

    <div class="flex flex-wrap items-end gap-4">
        <flux:input wire:model.live.debounce.300ms="search" label="Search" placeholder="Customer number, name, meter…" class="w-64" />
        <flux:select wire:model.live="type" label="Record type" class="w-48">
            <flux:select.option value="">All</flux:select.option>
            @foreach ($types as $value)<flux:select.option :value="$value">{{ \Illuminate\Support\Str::headline($value) }}</flux:select.option>@endforeach
        </flux:select>
        <flux:select wire:model.live="actor" label="Done by" class="w-48">
            <flux:select.option value="">Anyone</flux:select.option>
            @foreach ($actors as $person)<flux:select.option :value="$person->id">{{ $person->name }}</flux:select.option>@endforeach
        </flux:select>
        @if ($record !== '')
            <flux:button size="sm" variant="ghost" wire:click="$set('record', '')">Show all records</flux:button>
        @endif
    </div>

    <div class="overflow-x-auto rounded-xl border">
        <table class="min-w-full text-left text-sm">
            <thead class="bg-zinc-50"><tr><th class="p-3">When</th><th class="p-3">Who</th><th class="p-3">What</th><th class="p-3">Changes</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($entries as $entry)
                    <tr wire:key="activity-{{ $entry->id }}" class="align-top">
                        <td class="p-3 whitespace-nowrap">{{ $entry->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                        <td class="p-3">{{ $entry->actor?->name ?? 'System' }}</td>
                        <td class="p-3">
                            <div><span class="font-medium">{{ \Illuminate\Support\Str::headline($entry->subject_type) }}</span> {{ $entry->subject_label ?? ($entry->subject_id ? '#'.$entry->subject_id : '') }}</div>
                            <div class="text-xs text-zinc-500">{{ $entry->description ?? \Illuminate\Support\Str::headline($entry->action) }}</div>
                        </td>
                        <td class="p-3">
                            @if ($entry->changes)
                                <ul class="space-y-0.5 text-xs">
                                    @foreach ($entry->changes as $field => [$before, $after])
                                        @continue(in_array($field, \App\Support\ActivityPresenter::HIDDEN, true))
                                        <li><span class="text-zinc-500">{{ \App\Support\ActivityPresenter::field((string) $field) }}:</span>
                                            @if ($entry->action !== 'created')<span class="line-through decoration-zinc-400">{{ \App\Support\ActivityPresenter::value((string) $field, $before) }}</span> → @endif
                                            {{ \App\Support\ActivityPresenter::value((string) $field, $after) }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-0"><div class="ba-empty"><strong>No activity found.</strong><span>Changes appear here as staff make them.</span></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $entries->links() }}
</div>
