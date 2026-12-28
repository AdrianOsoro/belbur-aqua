<?php

use App\Models\SourceMeter;
use App\Models\SourceReading;
use App\Services\SourceReadingService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    /** @var array<string, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null> meter code => optional photo of its dial */
    public array $photos = [];

    /** Ticked after a second look at a reading far above the meter's usual month (SourceReadingService::unusual). */
    public bool $checkedUnusual = false;

    public string $month = '';

    public string $readOn = '';

    /** @var array<string, string> meter code => reading */
    public array $values = [];

    public string $notes = '';

    public ?string $successMessage = null;

    #[Locked]
    public ?int $correctingId = null;

    public string $correctValue = '';

    public string $correctReason = '';

    #[Locked]
    public ?int $openingMeterId = null;

    public string $openingReading = '';

    public string $installedOn = '';

    public function mount(): void
    {
        // The month being read, as for customer meters: in early November the source meters close October.
        $this->month = \App\Support\ReadingRound::openMonth()->format('Y-m');
        $this->readOn = BusinessDate::today()->toDateString();
        $this->values = SourceMeter::query()->pluck('code')->mapWithKeys(fn ($code) => [$code => ''])->all();
    }

    /** A changed number needs its own second look. */
    public function updatedValues(): void
    {
        $this->checkedUnusual = false;
        $this->resetValidation('checkedUnusual');
    }

    public function updatedMonth(): void
    {
        $this->resetValidation();
        $this->successMessage = null;
    }

    /**
     * Check the form, then ask for confirmation before anything is saved. Every check saving makes runs here
     * first: a reading lower than last month's was refused only after "Save readings", with "used -43 m³" in
     * the dialog.
     */
    public function review(SourceReadingService $service): void
    {
        $this->successMessage = null;
        $this->validateForm();
        if (collect($this->values)->every(fn ($v) => trim((string) $v) === '')) {
            $this->addError('values', 'Enter at least one meter reading.');

            return;
        }
        try {
            $service->check($this->values, $this->period(), CarbonImmutable::parse($this->readOn));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }
        if (! $this->checkedUnusual && ($unusual = $service->unusual($this->values, $this->period())) !== []) {
            $this->addError('checkedUnusual', implode(' ', $unusual).' Check the number; if it is right, tick "I have checked the readings".');

            return;
        }
        Flux::modal('confirm-source-readings')->show();
    }

    public function save(SourceReadingService $service): void
    {
        $this->validateForm();
        $period = $this->period();
        // Photos only for meters being saved now.
        $paths = [];
        foreach ($this->photos as $code => $photo) {
            if (trim((string) ($this->values[$code] ?? '')) !== '' && $photo !== null) {
                $paths[$code] = \App\Support\Photos::store($photo, 'source/'.$period->format('Y/m'), "photos.{$code}");
            }
        }
        try {
            $saved = $service->recordMonth($this->values, $period, CarbonImmutable::parse($this->readOn), Auth::user(), trim($this->notes) ?: null, $paths, $this->checkedUnusual);
        } catch (\Throwable $e) {
            Storage::disk('reading-photos')->delete(array_values($paths));

            throw $e;
        }
        $this->photos = [];
        $this->checkedUnusual = false;

        $this->successMessage = $saved->count().' source '.str('reading')->plural($saved->count()).' saved for '.$period->format('F Y').'.';
        $this->values = array_map(fn () => '', $this->values);
        $this->notes = '';
        Flux::modal('confirm-source-readings')->close();
    }

    public function startCorrection(int $readingId): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $reading = SourceReading::query()->findOrFail($readingId);
        $this->correctingId = $reading->id;
        $this->correctValue = (string) $reading->reading_value;
        $this->correctReason = '';
        $this->resetValidation();
        Flux::modal('correct-source-reading')->show();
    }

    public function saveCorrection(SourceReadingService $service): void
    {
        abort_unless(Gate::allows('manage') && $this->correctingId !== null, 403);
        $this->validate(['correctValue' => ['required', 'numeric', 'min:0'], 'correctReason' => ['required', 'string', 'max:1000']], [
            'correctReason.required' => 'Say why this reading is being corrected.',
        ]);
        $reading = $service->correct(SourceReading::query()->findOrFail($this->correctingId), $this->correctValue, $this->correctReason, Auth::user());

        $this->successMessage = "{$reading->meter->name} reading for {$reading->period->format('F Y')} corrected.";
        $this->correctingId = null;
        Flux::modal('correct-source-reading')->close();
    }

    public function startOpening(int $meterId): void
    {
        abort_unless(Gate::allows('manage'), 403);
        $meter = SourceMeter::query()->findOrFail($meterId);
        $this->openingMeterId = $meter->id;
        $this->openingReading = (string) $meter->opening_reading;
        $this->installedOn = $meter->installed_on?->toDateString() ?? '';
        $this->resetValidation();
        Flux::modal('source-meter-opening')->show();
    }

    public function saveOpening(SourceReadingService $service): void
    {
        abort_unless(Gate::allows('manage') && $this->openingMeterId !== null, 403);
        $this->validate(['openingReading' => ['required', 'numeric', 'min:0'], 'installedOn' => ['nullable', 'date']]);
        $meter = $service->setOpening(
            SourceMeter::query()->findOrFail($this->openingMeterId),
            $this->openingReading,
            $this->installedOn !== '' ? CarbonImmutable::parse($this->installedOn) : null,
            Auth::user(),
        );

        $this->successMessage = "{$meter->name} opening reading saved.";
        $this->openingMeterId = null;
        Flux::modal('source-meter-opening')->close();
    }

    private function validateForm(): void
    {
        $this->validate([
            'month' => ['required', 'date_format:Y-m'],
            'readOn' => ['required', 'date'],
            'values' => ['array'],
            'values.*' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'values.*.numeric' => 'Enter the reading as a number of cubic metres.',
            'values.*.min' => 'A meter reading cannot be negative.',
        ]);
        // Each photo on its own: in a list, Livewire's rules saw the upload as text and refused every photo.
        foreach ($this->photos as $code => $photo) {
            if ($photo === null) {
                continue;
            }
            $check = \Illuminate\Support\Facades\Validator::make(['photo' => $photo], ['photo' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192']],
                ['photo.max' => 'The photo must be smaller than 8 MB.', 'photo.image' => 'The photo must be a picture (JPG, PNG or WebP).', 'photo.mimes' => 'The photo must be a picture (JPG, PNG or WebP).']);
            if ($check->fails()) {
                throw ValidationException::withMessages(["photos.{$code}" => $check->errors()->first('photo')]);
            }
        }
    }

    private function period(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $this->month)->startOfMonth();
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $period = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $this->month) === 1 ? $this->period() : BusinessDate::today()->startOfMonth();
        $from = $period->subMonths(11);
        $meters = SourceMeter::query()->orderBy('sort_order')
            ->with(['readings' => fn ($query) => $query->with('recordedBy:id,name', 'correctedBy:id,name')->orderBy('period')])
            ->get();

        // Per meter: the reading before the chosen month (the baseline for "used this month"),
        // whether the month is already recorded, and the last 12 months with their volumes.
        $service = app(SourceReadingService::class);
        $rows = $meters->map(function (SourceMeter $meter) use ($period, $from, $service) {
            $previous = (string) $meter->opening_reading;
            // No opening reading set: the first reading is the meter's starting point, not a month's water
            // (the borehole's 14,544 showed as June's use). As on Water statistics.
            $unknownStart = $meter->installed_on === null && Decimal::compare((string) $meter->opening_reading, '0', 4) === 0;
            $first = true;
            $last = null;
            $history = [];
            $before = null;
            $existing = null;
            foreach ($meter->readings as $reading) {
                $volume = $unknownStart && $first ? null : Decimal::subtract((string) $reading->reading_value, $previous, 4);
                $first = false;
                if ($reading->period->toDateString() < $period->toDateString()) {
                    $before = $reading;
                }
                if ($reading->period->toDateString() === $period->toDateString()) {
                    $existing = $reading;
                }
                if ($reading->period->toDateString() >= $from->toDateString() && $reading->period->toDateString() <= $period->toDateString()) {
                    $history[$reading->period->format('Y-m')] = ['reading' => $reading, 'volume' => $volume, 'months' => $last === null ? 1 : max(1, (int) round($last->diffInMonths($reading->period)))];
                }
                $previous = (string) $reading->reading_value;
                $last = $reading->period;
            }

            return [
                'meter' => $meter,
                'baseline' => $before->reading_value ?? $meter->opening_reading,
                'baselineLabel' => $before ? $before->period->format('M Y').' reading' : 'Opening reading',
                'existing' => $existing,
                'history' => $history,
                'notYetInstalled' => $meter->installed_on !== null && $period->toDateString() < $meter->installed_on->copy()->startOfMonth()->toDateString(),
                'usual' => $service->usualVolume($meter, $period),
            ];
        });

        // Newest first, from the chosen month back to the earliest month with a reading (12 at most).
        $earliest = $rows->flatMap(fn ($row) => array_keys($row['history']))->min();
        $months = collect(range(0, 11))->map(fn ($i) => $period->subMonths($i))
            ->filter(fn ($m) => $earliest !== null && $m->format('Y-m') >= $earliest || $m->equalTo($period))->values();

        return [
            'rows' => $rows,
            'months' => $months,
            'periodLabel' => $period->format('F Y'),
            'maxDate' => BusinessDate::today()->toDateString(),
            'correcting' => $this->correctingId ? SourceReading::with('meter')->find($this->correctingId) : null,
            'openingMeter' => $this->openingMeterId ? $meters->firstWhere('id', $this->openingMeterId) : null,
            'canManage' => Gate::allows('manage'),
        ];
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Source meters" description="Read these meters once a month. They show how much water was pumped and how much was lost.">
        {{-- Their graphs come first for an administrator: this leads past them to the form. --}}
        @if ($canManage)
            <x-slot:actions><flux:button href="#source-form" variant="primary" icon="clipboard-document-check">Enter readings</flux:button></x-slot:actions>
        @endif
    </x-ui.page-header>

    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif

    {{-- An administrator looks at the figures first; a meter agent has readings to enter. --}}
    @if ($canManage)
        <x-meter-readings.source-graphs :rows="$rows" :months="$months" can-manage />
    @endif

    <form wire:submit="review" class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5" aria-labelledby="source-form">
        <flux:heading level="2" id="source-form" size="lg" class="scroll-mt-28">Enter readings</flux:heading>
        <div class="flex flex-wrap items-end gap-4">
            {{-- (Labelled inputs show their own errors; "period" is the service's check of the month.) --}}
            <div class="w-44"><x-ui.month-select wire:model.live="month" :selected="$month" /><flux:error name="period" /></div>
            <div class="w-44"><flux:input type="date" wire:model="readOn" label="Date read" :max="$maxDate" /></div>
        </div>

        <div class="grid gap-4 md:grid-cols-2 2xl:grid-cols-4">
            @foreach ($rows as $row)
                @php $meter = $row['meter']; $code = $meter->code; @endphp
                <div wire:key="meter-{{ $code }}" class="space-y-2 rounded-lg border border-zinc-200 p-4"
                     x-data="{ value: @js($values[$code] ?? ''), base: {{ (float) $row['baseline'] }}, usual: {{ $row['usual'] !== null ? (float) $row['usual'] : 'null' }},
                        get used() { const v = parseFloat(this.value); return isNaN(v) ? null : Math.round((v - this.base) * 10000) / 10000 },
                        get unusual() { return this.used !== null && this.usual !== null && this.usual > 0 && this.used > this.usual * {{ \App\Services\SourceReadingService::UNUSUAL_FACTOR }} && this.used - this.usual >= {{ \App\Services\SourceReadingService::UNUSUAL_MIN_EXTRA }} } }">
                    <div>
                        <div class="font-semibold text-zinc-900">{{ $meter->name }}</div>
                        <div class="text-xs text-zinc-500">{{ $meter->description }}</div>
                    </div>
                    @if ($row['existing'])
                        <div class="rounded-md bg-surface-subtle px-3 py-2 text-sm">
                            Recorded for {{ $periodLabel }}: <x-ui.meter-register size="sm" decimals="1" :value="$row['existing']->reading_value" />
                        </div>
                    @elseif ($row['notYetInstalled'])
                        <div class="rounded-md bg-surface-subtle px-3 py-2 text-sm text-zinc-500">Installed {{ $meter->installed_on->format('F Y') }}; no reading for {{ $periodLabel }}.</div>
                    @else
                        <flux:input wire:model="values.{{ $code }}" x-on:input="value = $event.target.value" type="number" inputmode="decimal" step="0.0001" min="0"
                            :label="$meter->name.' reading (m³)'" placeholder="Number on the meter" />
                        {{-- The last reading and the typed one drawn like the meter's window, the same width, so each digit can be checked against the dial. --}}
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-xs text-zinc-500">{{ $row['baselineLabel'] }}</span>
                            <x-ui.meter-register size="sm" decimals="1" :live="\Illuminate\Support\Js::from((string) $row['baseline'])" live-align-with="value" />
                        </div>
                        <div x-show="value !== ''" x-cloak class="flex items-center justify-between gap-3">
                            <span class="text-xs font-medium text-zinc-900">This reading</span>
                            <x-ui.meter-register size="sm" decimals="1" live="value" :live-align-with="\Illuminate\Support\Js::from((string) $row['baseline'])" />
                        </div>
                        <div x-show="used !== null" x-cloak aria-live="polite" class="space-y-2 text-sm">
                            <span x-show="used >= 0" class="block text-zinc-700">Used this month: <strong class="tabular-nums" x-text="(used ?? 0).toLocaleString() + ' m³'"></strong></span>
                            {{-- Advice while typing; "Review readings" then checks the same things on the server. (Not beside a
                                 server message for this meter: the same warning showed twice.) --}}
                            @unless ($errors->has("values.{$code}"))
                                <x-ui.notice variant="error" x-show="used < 0">Lower than the last reading. Meter readings only go up; check the number.</x-ui.notice>
                            @endunless
                            <x-ui.notice variant="warning" x-show="unusual">More than three times this meter's usual <span x-text="Math.round(usual).toLocaleString()"></span> m³ a month. Check the number against the dial.</x-ui.notice>
                        </div>
                        {{-- An optional photo of the dial, so an administrator can check a doubtful reading without a trip to
                             the borehole. Shrunk in the browser first (resources/js/app.js), as on the reading form. --}}
                        <div class="space-y-2" x-data="{ busy: false, failed: false }">
                            <flux:input type="file" accept="image/*" capture="environment" label="Photo of the meter (optional)"
                                x-on:change="
                                    const file = $event.target.files[0];
                                    if (! file) return;
                                    busy = true; failed = false;
                                    let upload = file;
                                    try { upload = await window.belburShrinkPhoto(file); } catch (e) { upload = file; }
                                    $wire.upload('photos.{{ $code }}', upload, () => { busy = false }, () => { busy = false; failed = true });
                                " />
                            <flux:error name="photos.{{ $code }}" />
                            <p x-show="busy" x-cloak role="status" class="flex items-center gap-2 rounded-lg bg-surface-muted px-3 py-2 text-sm font-medium text-zinc-700"><flux:icon.loading class="size-4" /> Uploading the photo…</p>
                            <x-ui.notice variant="error" x-show="failed" x-cloak>The photo did not upload. Check the signal, then choose it again.</x-ui.notice>
                            @if (($photos[$code] ?? null) && method_exists($photos[$code], 'isPreviewable') && $photos[$code]->isPreviewable())
                                <div x-show="! busy && ! failed" class="flex items-center gap-3">
                                    <img src="{{ $photos[$code]->temporaryUrl() }}" alt="{{ $meter->name }} photo to be saved" class="h-20 rounded-lg border object-cover" />
                                    <p role="status" class="flex items-center gap-1.5 text-sm font-medium text-green-800"><flux:icon.check-circle variant="mini" class="size-5" /> Photo attached</p>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
        {{-- Only the form's own message ("Enter at least one meter reading"): <flux:error name="values"> also
             printed each meter's error, so a lower reading showed twice. --}}
        @error('values')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror
        @error('checkedUnusual')
            <div class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
                {{-- (The checkbox shows the message under itself.) --}}
                <flux:checkbox wire:model="checkedUnusual" label="I have checked the readings" />
            </div>
        @enderror

        <flux:textarea wire:model="notes" label="Notes (optional)" rows="2" />
        <flux:button type="submit" variant="primary" class="ba-tap-button max-sm:w-full">Review readings</flux:button>
    </form>

    <x-ui.confirm name="confirm-source-readings" title="Save these readings for {{ $periodLabel }}?" action="save" confirmLabel="Save readings">
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
            @foreach ($rows as $row)
                @if (trim((string) ($values[$row['meter']->code] ?? '')) !== '' && is_numeric($values[$row['meter']->code]))
                    <dt class="text-zinc-500">{{ $row['meter']->name }}</dt>
                    <dd class="tabular-nums"><x-ui.meter-register size="sm" decimals="1" :value="$values[$row['meter']->code]" />
                        <span class="text-zinc-500">· used {{ Decimal::quantity(Decimal::subtract(Decimal::normalize((string) $values[$row['meter']->code], 4), Decimal::normalize((string) $row['baseline'], 4), 4)) }} m³@if ($photos[$row['meter']->code] ?? null) · photo @endif</span></dd>
                @elseif (! $row['existing'] && ! $row['notYetInstalled'])
                    {{-- A meter left blank is said, so it is a choice: it was skipped without a word. --}}
                    <dt class="text-zinc-500">{{ $row['meter']->name }}</dt>
                    <dd class="font-medium text-amber-800">Not read. It can be added later, before next month's reading.</dd>
                @endif
            @endforeach
        </dl>
        <p>Readings can only be changed afterwards by an administrator, with a reason.</p>
    </x-ui.confirm>

    @unless ($canManage)
        <x-meter-readings.source-graphs :rows="$rows" :months="$months" />
    @endunless

    {{-- Recent months --}}
    <section class="rounded-xl border border-zinc-200 bg-white" aria-labelledby="source-history">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5">
            <flux:heading level="2" id="source-history" size="lg">Recent months</flux:heading>
            @if ($canManage)
                <flux:dropdown align="end">
                    <flux:button size="sm" icon:trailing="chevron-down">Opening readings</flux:button>
                    <flux:menu>
                        @foreach ($rows as $row)
                            <flux:menu.item wire:click="startOpening({{ $row['meter']->id }})">{{ $row['meter']->name }}</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
        <p class="px-5 text-xs text-zinc-500">Water measured each month, with the meter reading under it.</p>
        {{-- Phones and tablets: one block per month (the meter columns scrolled sideways). Plain Tailwind: the meter agent's layout has no admin.css. --}}
        <ul class="mt-3 divide-y divide-zinc-100 border-t border-zinc-100 xl:hidden">
            @foreach ($months as $m)
                <li wire:key="month-phone-{{ $m->format('Y-m') }}" class="px-5 py-3">
                    <div class="text-sm font-semibold text-zinc-900">{{ $m->format('M Y') }}</div>
                    <dl class="mt-1 space-y-1 text-sm">
                        @foreach ($rows as $row)
                            @php $cell = $row['history'][$m->format('Y-m')] ?? null; @endphp
                            <div class="flex items-start justify-between gap-3">
                                <dt class="text-zinc-600">{{ $row['meter']->name }}</dt>
                                <dd class="text-right">
                                    @if ($cell)
                                        <span class="block font-medium tabular-nums text-zinc-900">{{ $cell['volume'] !== null ? Decimal::quantity($cell['volume']).' m³' : 'Starting point' }}</span>
                                        <span class="block text-xs tabular-nums text-zinc-500">Reading {{ Decimal::quantity((string) $cell['reading']->reading_value) }}@if ($cell['reading']->corrected_at) · corrected @endif</span>
                                        @if ($cell['reading']->photo_path)
                                            <a href="{{ route('readings.source.photo', $cell['reading']) }}" target="_blank" rel="noopener" class="ba-tap-button text-xs font-medium text-accent underline">Photo</a>
                                        @endif
                                        @if ($canManage)
                                            <button type="button" class="ba-tap-button text-xs font-medium text-accent underline" wire:click="startCorrection({{ $cell['reading']->id }})" aria-label="Correct {{ $row['meter']->name }} reading for {{ $m->format('F Y') }}">Correct</button>
                                        @endif
                                    @else
                                        <span class="text-zinc-500">—</span>
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </li>
            @endforeach
        </ul>
        <div class="mt-3 hidden overflow-x-auto xl:block">
            <table class="w-full text-sm [&_td]:px-4 [&_td]:py-2.5 [&_th]:px-4 [&_th]:py-2.5">
                <caption class="sr-only">Source meter readings and the volume each measured, by month</caption>
                <thead class="border-y border-zinc-100 bg-surface-subtle text-left text-xs font-medium text-zinc-500">
                    <tr>
                        <th scope="col">Month</th>
                        @foreach ($rows as $row)
                            <th scope="col" class="text-right font-medium">{{ $row['meter']->name }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100">
                    @foreach ($months as $m)
                        <tr wire:key="month-{{ $m->format('Y-m') }}">
                            <th scope="row" class="whitespace-nowrap text-left font-medium text-zinc-900">{{ $m->format('M Y') }}</th>
                            @foreach ($rows as $row)
                                @php $cell = $row['history'][$m->format('Y-m')] ?? null; @endphp
                                <td class="text-right align-top">
                                    @if ($cell)
                                        <span class="block whitespace-nowrap font-medium tabular-nums text-zinc-900">{{ $cell['volume'] !== null ? Decimal::quantity($cell['volume']).' m³' : 'Starting point' }}</span>
                                        <span class="block whitespace-nowrap text-xs tabular-nums text-zinc-500">Reading {{ Decimal::quantity((string) $cell['reading']->reading_value) }}@if ($cell['reading']->corrected_at) · corrected @endif</span>
                                        @if ($cell['reading']->photo_path)
                                            <a href="{{ route('readings.source.photo', $cell['reading']) }}" target="_blank" rel="noopener" class="ba-tap-button text-xs font-medium text-accent underline">Photo</a>
                                        @endif
                                        @if ($canManage)
                                            <button type="button" class="ba-tap-button text-xs font-medium text-accent underline" wire:click="startCorrection({{ $cell['reading']->id }})" aria-label="Correct {{ $row['meter']->name }} reading for {{ $m->format('F Y') }}">Correct</button>
                                        @endif
                                    @else
                                        <span class="text-zinc-500">—</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($canManage)
        <flux:modal name="correct-source-reading" class="w-full max-w-md">
            <form wire:submit="saveCorrection" class="space-y-4">
                <flux:heading level="2" size="lg">Correct {{ $correcting?->meter->name }} reading</flux:heading>
                @if ($correcting)
                    <flux:text>{{ $correcting->period->format('F Y') }} · currently <x-ui.meter-register size="sm" decimals="1" :value="$correcting->reading_value" />@if ($correcting->original_value) · first recorded as {{ Decimal::quantity((string) $correcting->original_value) }}@endif</flux:text>
                @endif
                <div>
                    <flux:input wire:model="correctValue" type="number" inputmode="decimal" step="0.0001" min="0" label="Corrected reading (m³)" />
                    <flux:error name="value" />
                </div>
                <div>
                    <flux:textarea wire:model="correctReason" label="Reason" rows="2" />
                    <flux:error name="reason" />
                </div>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Save correction</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="source-meter-opening" class="w-full max-w-md">
            <form wire:submit="saveOpening" class="space-y-4">
                <flux:heading level="2" size="lg">{{ $openingMeter?->name }} opening reading</flux:heading>
                <flux:text>The number on the meter when it was first used. The first month's volume is measured from it.</flux:text>
                {{-- (Labelled inputs show their own errors: repeated below, each showed twice.) --}}
                <flux:input wire:model="openingReading" type="number" inputmode="decimal" step="0.0001" min="0" label="Opening reading (m³)" />
                <flux:input wire:model="installedOn" type="date" label="Date first used (optional)" :max="$maxDate" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</div>
