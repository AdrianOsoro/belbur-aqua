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

    /** Only entries from this day on, and up to and including this day (Y-m-d, the business's days). */
    #[Url]
    public string $from = '';

    #[Url]
    public string $until = '';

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
        // A day is the business's day: entries are stored in UTC, and 00:30 in Nairobi is the evening before there.
        $day = fn (string $date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && strtotime($date) !== false
            ? \Carbon\CarbonImmutable::parse($date, \App\Support\BusinessDate::timezone())->startOfDay()->utc() : null;
        if (($start = $day($this->from)) !== null) {
            $entries->where('created_at', '>=', $start);
        }
        if (($end = $day($this->until)) !== null) {
            $entries->where('created_at', '<', $end->addDay());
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

<div class="space-y-8">
    <x-ui.page-header title="Activity log" description="Who changed what, and when. Bills and reading corrections have their own history on each account." />

    <div class="flex flex-wrap items-end gap-4">
        <flux:input wire:model.live.debounce.300ms="search" label="Search" icon="magnifying-glass" placeholder="Customer number, name, meter…" class="w-64" />
        <flux:select wire:model.live="type" label="Record type" class="w-48">
            <flux:select.option value="">All</flux:select.option>
            @foreach ($types as $value)<flux:select.option :value="$value">{{ \App\Support\ActivityPresenter::field($value) }}</flux:select.option>@endforeach
        </flux:select>
        <flux:select wire:model.live="actor" label="Done by" class="w-48">
            <flux:select.option value="">Anyone</flux:select.option>
            @foreach ($actors as $person)<flux:select.option :value="$person->id">{{ $person->name }}</flux:select.option>@endforeach
        </flux:select>
        <flux:input type="date" wire:model.live="from" label="From" class="w-40" />
        <flux:input type="date" wire:model.live="until" label="Until" class="w-40" />
        @if ($from !== '' || $until !== '')
            <flux:button size="sm" variant="ghost" wire:click="$set('from', ''); $set('until', '')">All dates</flux:button>
        @endif
        @if ($record !== '')
            <flux:button size="sm" variant="ghost" wire:click="$set('record', '')">Show all records</flux:button>
        @endif
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Activity, newest first</caption>
            <thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">What</th><th scope="col">Changes</th></tr></thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr wire:key="activity-{{ $entry->id }}" class="align-top">
                        <td data-label="When" class="whitespace-nowrap">{{ $entry->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }}</td>
                        <td data-label="Who">{{ $entry->actor?->name ?? 'System' }}</td>
                        <td data-label="What" class="ba-stack-title !whitespace-normal">
                            <div><span class="font-medium">{{ \App\Support\ActivityPresenter::field((string) $entry->subject_type) }}</span> {{ $entry->subject_label ?? ($entry->subject_id ? '#'.$entry->subject_id : '') }}</div>
                            <div class="text-xs text-zinc-500">{{ $entry->description ?? \App\Support\ActivityPresenter::field((string) $entry->action) }}</div>
                        </td>
                        <td data-label="Changes" class="!whitespace-normal {{ $entry->changes ? '' : 'max-sm:hidden' }}">
                            @if ($entry->changes)
                                <ul class="space-y-0.5 text-xs">
                                    @foreach ($entry->changes as $field => [$before, $after])
                                        @continue(in_array($field, \App\Support\ActivityPresenter::HIDDEN, true) || ($entry->action === 'created' && \App\Support\ActivityPresenter::noise((string) $field, $after)))
                                        <li><span class="text-zinc-500">{{ \App\Support\ActivityPresenter::field((string) $field) }}:</span>
                                            @if ($entry->action !== 'created')<span class="text-zinc-600 line-through decoration-zinc-400">{{ \App\Support\ActivityPresenter::html((string) $field, $before) }}</span> → @endif
                                            {{ \App\Support\ActivityPresenter::html((string) $field, $after) }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-0"><x-ui.empty title="No activity found.">Changes appear here as staff make them.</x-ui.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $entries->links() }}
</div>
