<?php

use App\Models\Zone;
use App\Models\Connection;
use App\Services\WalkingRouteService;
use App\Services\ZoneService;
use App\Sms\MessageTemplate;
use App\Support\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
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

    /** The zone whose walking order is open below the zones table. */
    #[Url(as: 'route')]
    public ?int $routeZoneId = null;

    /** The month whose reading order the confirm dialog offers to copy, as Y-m-d. */
    #[Locked]
    public ?string $learnMonth = null;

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
        $default = Settings::default($key);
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
        $key = Settings::key($field);
        $default = Settings::default($key);
        Settings::reset($key, Auth::user());
        // The value config had before the saved one (cached .env included), so this page shows it at once.
        config([$key => $default]);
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

    public function moveStop(int $connectionId, int $direction, WalkingRouteService $route): void
    {
        $connection = Connection::query()->find($connectionId);
        if ($connection === null) {
            return;
        }
        $route->move($connection, $direction, Auth::user());
    }

    /** Offer to copy the order of the latest month with meters read in the field. */
    public function askLearnRoute(): void
    {
        $month = DB::table('meter_readings')->where('reading_purpose', 'BILLING')->where('is_estimated', false)->max('billing_period');
        if ($month === null) {
            $this->dispatch('toast', message: 'No meters have been read yet. Set the order after the first reading round.', type: 'error');

            return;
        }
        $this->learnMonth = \Carbon\CarbonImmutable::parse($month)->toDateString();
        \Flux\Flux::modal('confirm-learn-route')->show();
    }

    public function learnRoute(WalkingRouteService $route): void
    {
        if ($this->learnMonth === null) {
            return;
        }
        $month = \Carbon\CarbonImmutable::parse($this->learnMonth);
        $placed = $route->learnFromReadings($month, Auth::user());
        \Flux\Flux::modal('confirm-learn-route')->close();
        $this->learnMonth = null;
        $this->dispatch('toast', message: 'Walking order set from '.$month->format('F').': '.$placed.' '.($placed === 1 ? 'meter' : 'meters').' placed.', type: 'success');
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $saved = Settings::saved();

        return [
            'groups' => ['business' => 'Business details', 'collections' => 'Collections and billing', 'automation' => 'Automation', 'messages' => 'Text messages', 'zones' => 'Zones'],
            'saved' => $saved,
            'routeZone' => $this->tab === 'zones' && $this->routeZoneId !== null ? Zone::query()->find($this->routeZoneId) : null,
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

<div class="space-y-8">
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
                        @php($last = ($lastRuns ??= \App\Support\Automation::lastRuns())[$name] ?? null)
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
                                            <flux:menu.item icon="map" wire:click="$set('routeZoneId', {{ $zone->id }})">Walking order</flux:menu.item>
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

            {{-- The meter agent's walk inside each zone. Set it once from the order a month's meters were read,
                 then move single meters. Directions are each connection's address. --}}
            <section class="space-y-3 pt-4" aria-labelledby="walking-order-heading">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <flux:heading level="2" size="lg" id="walking-order-heading">Walking order</flux:heading>
                        <flux:text class="mt-1">The order the meter agent's list follows inside each zone. Meters not placed yet come last, by name.</flux:text>
                    </div>
                    <flux:button icon="arrow-path" wire:click="askLearnRoute">Use the last reading round's order</flux:button>
                </div>
                @if ($routeZone)
                    @php($stops = app(WalkingRouteService::class)->inZone($routeZone->name))
                    @php($anyPlaced = $stops->contains(fn ($stop) => $stop->route_position !== null))
                    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white">
                        <div class="flex items-center justify-between gap-3 border-b border-zinc-100 px-4 py-3">
                            <span class="font-medium text-ink">{{ $routeZone->name }} · {{ $stops->count() }} {{ Str::plural('connection', $stops->count()) }}</span>
                            <flux:button size="sm" variant="ghost" wire:click="$set('routeZoneId', null)">Close</flux:button>
                        </div>
                        <ol class="divide-y divide-zinc-100 text-sm">
                            @forelse ($stops as $stop)
                                <li wire:key="stop-{{ $stop->id }}" class="flex items-center gap-3 px-4 py-2">
                                    <span class="w-8 shrink-0 text-right tabular-nums text-zinc-500">{{ $loop->iteration }}</span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium text-ink">{{ $stop->customer_name }}</span>
                                        <span class="block text-xs text-zinc-600">{{ \App\Models\Connection::usableAddress($stop->address) ?? 'No directions yet' }}@if ($anyPlaced && $stop->route_position === null) · not placed yet @endif</span>
                                    </span>
                                    <flux:button size="sm" variant="ghost" icon="chevron-up" wire:click="moveStop({{ $stop->id }}, -1)" aria-label="Move {{ $stop->customer_name }} earlier" :disabled="$loop->first" />
                                    <flux:button size="sm" variant="ghost" icon="chevron-down" wire:click="moveStop({{ $stop->id }}, 1)" aria-label="Move {{ $stop->customer_name }} later" :disabled="$loop->last" />
                                </li>
                            @empty
                                <li><x-ui.empty title="No connections in this zone.">Connections join a zone on the customer's page.</x-ui.empty></li>
                            @endforelse
                        </ol>
                    </div>
                @else
                    <flux:text>Choose <strong>Walking order</strong> in a zone's menu above to see and change its order.</flux:text>
                @endif
            </section>
        </div>
    @endif
    </div>

    <x-ui.confirm name="confirm-reset-setting" title="Return this setting to its default?" action="resetConfirmed" confirmLabel="Use default">
        @if ($resetting !== [])
            <p><strong>{{ $resetting['label'] }}</strong> goes back to <strong>{{ $resetting['default'] === '' ? 'empty' : $resetting['default'] }}</strong>. It applies straight away and is kept in the activity log.</p>
        @endif
    </x-ui.confirm>

    <x-ui.confirm name="confirm-learn-route" title="Set the walking order from the readings?" action="learnRoute" confirmLabel="Set walking order">
        @if ($learnMonth)
            <p>Every zone's order is replaced by the order its meters were read for <strong>{{ \Carbon\CarbonImmutable::parse($learnMonth)->format('F Y') }}</strong>. Meters not read that month keep their place after those that were.</p>
        @endif
    </x-ui.confirm>

    <x-ui.confirm name="confirm-delete-zone" title="Delete this zone?" action="deleteConfirmed" confirmLabel="Delete zone" danger>
        @if ($deleting !== [])
            <p>The zone <strong>{{ $deleting['name'] }}</strong> is removed. It has no connections or jobs, so nothing else changes.</p>
        @endif
    </x-ui.confirm>
</div>
