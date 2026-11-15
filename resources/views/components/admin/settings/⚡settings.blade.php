<?php

use App\Models\Zone;
use App\Services\ZoneService;
use App\Sms\MessageTemplate;
use App\Support\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Settings')] class extends Component
{
    #[Url]
    public string $tab = 'business';

    /** @var array<string, mixed> form values keyed by Settings::field($configKey) */
    public array $values = [];

    public string $zoneName = '';

    public ?int $renamingId = null;

    public string $renameTo = '';

    public ?int $mergingId = null;

    public string $mergeInto = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function mount(): void
    {
        if (! in_array($this->tab, ['business', 'collections', 'automation', 'messages', 'zones'], true)) {
            $this->tab = 'business';
        }
        $this->loadValues();
    }

    /** @var array<string, mixed> the values as the page loaded them */
    #[\Livewire\Attributes\Locked]
    public array $loaded = [];

    /** Load every setting, or only one tab's (saving one tab kept throwing away unsaved edits on the others). */
    private function loadValues(?string $group = null): void
    {
        foreach (Settings::DEFINITIONS as $key => $definition) {
            if ($group !== null && $definition['group'] !== $group) {
                continue;
            }
            $value = config($key);
            $field = Settings::field($key);
            $this->values[$field] = $definition['type'] === 'boolean' ? (bool) $value : (string) $value;
            $this->loaded[$field] = $this->values[$field];
        }
    }

    public function save(string $group): void
    {
        $this->resetValidation();
        // Only what this admin changed, and not over a change someone else saved since the page opened: the whole
        // tab used to be saved from the page's copy, undoing another admin's "Pause all texts" or Paybill.
        $values = [];
        foreach (Settings::group($group) as $key => $definition) {
            $field = Settings::field($key);
            $mine = $this->values[$field] ?? null;
            // (Strictly: "08104670" and "8104670" are different account numbers, not the same number.)
            if ($mine === ($this->loaded[$field] ?? null)) {
                continue;
            }
            $stored = $definition['type'] === 'boolean' ? (bool) config($key) : (string) config($key);
            if ($stored !== ($this->loaded[$field] ?? null) && $stored !== $mine) {
                $this->addError('values.'.$field, $definition['label'].' was changed by someone else since you opened this page (it is now "'.(is_bool($stored) ? ($stored ? 'on' : 'off') : $stored).'"). Reload the page, then change it again if needed.');

                return;
            }
            $values[$key] = $mine;
        }
        try {
            $changed = Settings::save($values, Auth::user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Show each error beside its field (values.<field>).
            throw \Illuminate\Validation\ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $field) => ['values.'.$field => $messages])->all());
        }
        $this->loadValues($group);
        $this->dispatch('toast', message: $changed === [] ? 'Nothing changed.' : 'Saved '.count($changed).' '.Str::plural('setting', count($changed)).'.', type: 'success');
    }

    /** @var array{field: string, label: string, default: string}|array{} the setting the reset dialog is about */
    #[\Livewire\Attributes\Locked]
    public array $resetting = [];

    /** @var array{id: int, name: string}|array{} the zone the delete dialog is about */
    #[\Livewire\Attributes\Locked]
    public array $deleting = [];

    public function confirmReset(string $field): void
    {
        $key = Settings::key($field);
        abort_unless(isset(Settings::DEFINITIONS[$key]), 404);
        $default = data_get(require config_path(Str::before($key, '.').'.php'), Str::after($key, '.'));
        $this->resetting = ['field' => $field, 'label' => (string) Settings::DEFINITIONS[$key]['label'],
            'default' => is_bool($default) ? ($default ? 'On' : 'Off') : (is_array($default) ? implode(', ', $default) : (string) $default)];
        \Flux\Flux::modal('confirm-reset-setting')->show();
    }

    public function resetConfirmed(): void
    {
        $field = (string) ($this->resetting['field'] ?? '');
        $this->resetting = [];
        \Flux\Flux::modal('confirm-reset-setting')->close();
        $field !== '' && $this->resetSetting($field);
    }

    public function confirmDeleteZone(int $id): void
    {
        $zone = $this->zoneOrGone($id);
        if ($zone === null) {
            return;
        }
        $this->deleting = ['id' => $zone->id, 'name' => $zone->name];
        \Flux\Flux::modal('confirm-delete-zone')->show();
    }

    public function deleteConfirmed(ZoneService $zones): void
    {
        $id = (int) ($this->deleting['id'] ?? 0);
        $this->deleting = [];
        \Flux\Flux::modal('confirm-delete-zone')->close();
        $id > 0 && $this->deleteZone($id, $zones);
    }

    public function resetSetting(string $field): void
    {
        Settings::reset(Settings::key($field), Auth::user());
        // The default comes back from config on the next request; reload it now from the config files.
        config([Settings::key($field) => data_get(require config_path(Str::before(Settings::key($field), '.').'.php'), Str::after(Settings::key($field), '.'))]);
        $this->loadValues(Settings::DEFINITIONS[Settings::key($field)]['group'] ?? null);
        $this->dispatch('toast', message: 'Returned to the default.', type: 'success');
    }

    public function addZone(ZoneService $zones): void
    {
        $zones->create($this->zoneName, Auth::user());
        $this->reset('zoneName');
    }

    /** A zone merged or deleted by another administrator since the page opened: say so, not a 404. */
    private function zoneOrGone(?int $id): ?Zone
    {
        $zone = $id === null ? null : Zone::query()->find($id);
        if ($zone === null) {
            $this->reset('renamingId', 'renameTo', 'mergingId', 'mergeInto');
            $this->dispatch('toast', message: 'That zone was merged or deleted by another administrator meanwhile: nothing changed.', type: 'error');
        }

        return $zone;
    }

    public function startRename(int $id): void
    {
        if (($zone = $this->zoneOrGone($id)) === null) {
            return;
        }
        $this->renamingId = $id;
        $this->renameTo = $zone->name;
        $this->mergingId = null;
    }

    public function rename(ZoneService $zones): void
    {
        if (($zone = $this->zoneOrGone($this->renamingId)) === null) {
            return;
        }
        $zones->rename($zone, $this->renameTo, Auth::user());
        $this->reset('renamingId', 'renameTo');
    }

    public function startMerge(int $id): void
    {
        $this->mergingId = $id;
        $this->mergeInto = '';
        $this->renamingId = null;
    }

    public function merge(ZoneService $zones): void
    {
        $this->validate(['mergeInto' => ['required', 'integer', 'exists:zones,id']], ['mergeInto.required' => 'Choose the zone to merge into.',
            'mergeInto.exists' => 'That zone was merged or deleted by another administrator meanwhile: choose another.']);
        if (($from = $this->zoneOrGone($this->mergingId)) === null) {
            return;
        }
        $moved = $zones->merge($from, Zone::query()->findOrFail((int) $this->mergeInto), Auth::user());
        $this->reset('mergingId', 'mergeInto');
        $this->dispatch('toast', message: "Merged: {$moved} ".Str::plural('connection', $moved).' moved.', type: 'success');
    }

    public function deleteZone(int $id, ZoneService $zones): void
    {
        $zone = Zone::query()->find($id);
        if ($zone === null) {
            return;
        }
        try {
            $zones->delete($zone, Auth::user());
            $this->dispatch('toast', message: 'Zone '.$zone->name.' deleted.', type: 'success');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('toast', message: (string) collect($e->errors())->flatten()->first(), type: 'error');
        }
    }

    public function move(int $id, int $direction, ZoneService $zones): void
    {
        $ids = array_values(array_map('intval', Zone::query()->orderBy('sort_order')->orderBy('name')->pluck('id')->all()));
        $position = array_search($id, $ids, true);
        $swap = $position === false ? false : $position + $direction;
        if ($swap === false || ! isset($ids[$swap])) {
            return;
        }
        [$ids[$position], $ids[$swap]] = [$ids[$swap], $ids[$position]];
        $zones->reorder(array_values($ids), Auth::user());
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $saved = Settings::saved();

        return [
            'groups' => ['business' => 'Business details', 'collections' => 'Collections and billing', 'automation' => 'Automation', 'messages' => 'Text messages', 'zones' => 'Zones'],
            'saved' => $saved,
            'zones' => $this->tab === 'zones'
                ? Zone::query()->orderBy('sort_order')->orderBy('name')->get()->each(function (Zone $zone) {
                    $zone->setAttribute('connection_count', DB::table('connections')->where('zone', $zone->name)->count());
                    $zone->setAttribute('has_jobs', DB::table('work_orders')->where('zone', $zone->name)->exists());
                })
                : collect(),
        ];
    }
};

?>

<div class="space-y-6">
    <x-ui.page-header title="Settings" description="Business details, collection rules, text messages and zones. Changes apply straight away and are kept in the activity log." />

    <div role="tablist" aria-label="Settings sections" x-data class="flex flex-wrap gap-1 border-b border-zinc-200">
        @foreach ($groups as $key => $label)
            <button type="button" role="tab" id="settings-tab-{{ $key }}" aria-controls="settings-panel" wire:click="$set('tab', '{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" tabindex="{{ $tab === $key ? '0' : '-1' }}"
                x-on:keydown.arrow-right.prevent="let t = $el.nextElementSibling ?? $el.parentElement.firstElementChild; t.focus(); t.click()"
                x-on:keydown.arrow-left.prevent="let t = $el.previousElementSibling ?? $el.parentElement.lastElementChild; t.focus(); t.click()"
                @class(['-mb-px border-b-2 px-3 py-2 text-sm font-medium', 'border-accent text-accent' => $tab === $key, 'border-transparent text-zinc-600 hover:text-zinc-900' => $tab !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    <div id="settings-panel" role="tabpanel" aria-labelledby="settings-tab-{{ $tab }}">
    @if ($tab !== 'zones')
        <form wire:submit="save('{{ $tab }}')" class="max-w-3xl space-y-5">
            @if ($tab === 'collections')
                <x-ui.notice variant="info">These rules decide who is reminded, who appears as due for disconnection and how estimates are made. Customers on an active payment plan or hold are left out either way.</x-ui.notice>
            @endif
            @if ($tab === 'automation')
                <x-ui.notice variant="info">Routine work the system does for you, so you only handle the exceptions. Each one checks the records again just before it acts, never does the same thing twice, and is in the activity log as "Automatic (system)". What it cannot finish comes to you on the Today list.</x-ui.notice>
                <div class="divide-y rounded-lg border text-sm" aria-label="Automations">
                    @foreach (\App\Support\Automation::definitions() as $name => $auto)
                        @php($on = \App\Support\Automation::enabled($name))
                        @php($last = \App\Support\Automation::lastRun($name))
                        <div class="space-y-1 px-3 py-2" wire:key="automation-{{ $name }}">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-medium">{{ $auto['label'] }}</span>
                                <flux:badge size="sm" :color="! $on ? 'zinc' : ($last?->failed ? 'red' : 'green')">{{ ! $on ? 'Off' : ($last?->failed ? 'Failed' : 'On') }}</flux:badge>
                            </div>
                            <p class="text-xs text-zinc-600">{{ $auto['does'] }}</p>
                            <p class="text-xs text-zinc-500">{{ $auto['runs'] }}.
                                @if ($last) Last run {{ $last->started_at->timezone(\App\Support\BusinessDate::timezone())->format('j M H:i') }}: {{ $last->summary }} @elseif ($on) Not run yet. @endif
                                Exceptions: {{ $auto['exceptions'] }}</p>
                        </div>
                    @endforeach
                </div>
            @endif
            @foreach (Settings::group($tab) as $key => $definition)
                @php($field = Settings::field($key))
                <div class="space-y-1" wire:key="setting-{{ $field }}">
                    @if ($definition['type'] === 'boolean')
                        <flux:checkbox wire:model="values.{{ $field }}" :label="$definition['label']" />
                    @elseif ($definition['type'] === 'template')
                        <flux:textarea wire:model.live.debounce.500ms="values.{{ $field }}" :label="$definition['label']" rows="4" />
                        {{-- Counted as it will be sent: curly quotes and dashes become plain ones. --}}
                        @php($text = \App\Sms\Messenger::plain((string) ($values[$field] ?? ''), false))
                        <p class="text-xs text-zinc-500">
                            {{ mb_strlen($text) }} characters · about {{ MessageTemplate::parts($text) }} SMS {{ Str::plural('part', MessageTemplate::parts($text)) }} before placeholders are filled.
                            Placeholders: {{ implode(' ', array_unique(array_merge(Settings::COMMON_PLACEHOLDERS, $definition['placeholders'] ?? []))) }}
                        </p>
                        @if ($text !== '' && ! MessageTemplate::gsm($text))
                            <p class="text-xs text-amber-700">This text has a special character (for example ³, → or an emoji). Each SMS part then holds 70 characters instead of 160, which roughly doubles the cost.</p>
                        @endif
                    @else
                        <flux:input wire:model="values.{{ $field }}" :label="$definition['label']" :type="in_array($definition['type'], ['integer', 'money'], true) ? 'number' : 'text'" :step="$definition['type'] === 'money' ? '0.01' : '1'" />
                    @endif
                    @if (isset($definition['help']))<p class="text-xs text-zinc-500">{{ $definition['help'] }}</p>@endif
                    {{-- (A labelled textarea shows its own error: shown twice.) --}}
                    {{-- (Labelled inputs show their own error; only checkboxes need one here.) --}}
                    @if ($definition['type'] === 'boolean')<flux:error name="values.{{ $field }}" />@endif
                    @if (array_key_exists($key, $saved))
                        <button type="button" class="ba-tap text-xs text-zinc-600 underline" wire:click="confirmReset('{{ $field }}')">Use default</button>
                    @endif
                </div>
            @endforeach
            @if ($errors->any())<x-ui.notice variant="error">Not saved: check the messages above.</x-ui.notice>@endif
            <flux:button type="submit" variant="primary">Save {{ strtolower($groups[$tab]) }}</flux:button>
        </form>
    @else
        <div class="max-w-3xl space-y-4">
            <flux:text>Zones group connections for the meter-reading walk list (in this order), printed bills and texts. Merge spelling variants into one zone; renaming a zone renames it on every connection.</flux:text>
            <form wire:submit="addZone" class="flex items-end gap-2">
                <div class="flex-1"><flux:input wire:model="zoneName" label="New zone" placeholder="e.g. Kiamumbi North" /></div>
                <flux:button type="submit">Add zone</flux:button>
            </form>
            <flux:error name="zoneName" />
            <flux:error name="zone" />

            <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white">
                <table class="ba-table w-full text-sm">
                    <thead><tr><th scope="col">Zone</th><th scope="col" class="text-right">Connections</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @forelse ($zones as $zone)
                            <tr wire:key="zone-{{ $zone->id }}">
                                <td>
                                    @if ($renamingId === $zone->id)
                                        <form wire:submit="rename" class="flex gap-2">
                                            <flux:input wire:model="renameTo" size="sm" aria-label="New name" />
                                            <flux:button size="sm" type="submit" variant="primary">Save</flux:button>
                                            <flux:button size="sm" variant="ghost" wire:click="$set('renamingId', null)">Cancel</flux:button>
                                        </form>
                                    @elseif ($mergingId === $zone->id)
                                        <form wire:submit="merge" class="flex flex-wrap items-center gap-2">
                                            <span>Merge <strong>{{ $zone->name }}</strong> into</span>
                                            <flux:select wire:model="mergeInto" size="sm" placeholder="Choose zone">
                                                @foreach ($zones->where('id', '!=', $zone->id) as $other)
                                                    <flux:select.option :value="$other->id">{{ $other->name }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            <flux:button size="sm" type="submit" variant="primary">Merge</flux:button>
                                            <flux:button size="sm" variant="ghost" wire:click="$set('mergingId', null)">Cancel</flux:button>
                                        </form>
                                        <flux:error name="mergeInto" />
                                    @else
                                        {{ $zone->name }}
                                    @endif
                                </td>
                                <td class="text-right tabular-nums">{{ number_format($zone->connection_count) }}</td>
                                <td class="ba-table-actions">
                                    <flux:button size="sm" variant="ghost" icon="chevron-up" wire:click="move({{ $zone->id }}, -1)" aria-label="Move {{ $zone->name }} up" />
                                    <flux:button size="sm" variant="ghost" icon="chevron-down" wire:click="move({{ $zone->id }}, 1)" aria-label="Move {{ $zone->name }} down" />
                                    <flux:dropdown align="end">
                                        <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="More for {{ $zone->name }}" />
                                        <flux:menu>
                                            <flux:menu.item icon="pencil" wire:click="startRename({{ $zone->id }})">Rename</flux:menu.item>
                                            <flux:menu.item icon="arrows-pointing-in" wire:click="startMerge({{ $zone->id }})">Merge into another zone</flux:menu.item>
                                            @if ($zone->connection_count === 0 && ! $zone->has_jobs)
                                                <flux:menu.item icon="trash" variant="danger" wire:click="confirmDeleteZone({{ $zone->id }})">Delete</flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="p-0"><x-ui.empty title="No zones yet.">Add the first zone above.</x-ui.empty></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
    </div>

    <x-ui.confirm name="confirm-reset-setting" title="Return this setting to its default?" action="resetConfirmed" confirmLabel="Use default">
        @if ($resetting !== [])
            <p><strong>{{ $resetting['label'] }}</strong> goes back to <strong>{{ $resetting['default'] === '' ? 'empty' : $resetting['default'] }}</strong>. It applies straight away and is kept in the activity log.</p>
        @endif
    </x-ui.confirm>

    <x-ui.confirm name="confirm-delete-zone" title="Delete this zone?" action="deleteConfirmed" confirmLabel="Delete zone" danger>
        @if ($deleting !== [])
            <p>The zone <strong>{{ $deleting['name'] }}</strong> is removed. It has no connections or jobs, so nothing else changes.</p>
        @endif
    </x-ui.confirm>
</div>
