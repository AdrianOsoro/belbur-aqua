<?php

use App\Models\TariffSchedule;
use App\Services\TariffService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    // Office staff only: a second check behind the route, so the component refuses even if mounted elsewhere.
    public function boot(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
    }

    public string $name = '';

    public string $effectiveFrom = '';

    public string $effectiveTo = '';

    public string $standingFee = '200.00';

    public int $dueDays = 15;

    /** @var list<array{min_consumption: string, max_consumption: string, rate_per_m3: string}> */
    public array $brackets = [];

    public string $supersedeId = '';

    /** Which customers this tariff charges (a superseding tariff keeps its predecessor's). */
    public string $category = 'DOMESTIC';

    /** How the bands charge: WHOLE (all the water at its band's rate) or STEPPED (each band its own part). */
    public string $bandMode = 'WHOLE';

    /** A minimum charge a month in KES, or empty for none. */
    public string $minimumCharge = '';

    /** An early payment discount: a percentage of the water charge, and the days after issue to pay in full ('' for none). */
    public string $earlyDiscountPercent = '';

    public string $earlyDiscountDays = '';

    /** @var list<array{name: string, percent: string}> levies, each a percentage of the water charge (at most five) */
    public array $levies = [];

    public function addLevy(): void
    {
        if (count($this->levies) < 5) {
            $this->levies = [...$this->levies, ['name' => '', 'percent' => '']];
        }
    }

    public function removeLevy(int $index): void
    {
        $this->levies = array_values(array_filter($this->levies, fn (array $levy, int $i): bool => $i !== $index, ARRAY_FILTER_USE_BOTH));
    }

    public ?string $successMessage = null;

    /** Replacing a tariff starts from that tariff: from the defaults, a fee or levy nobody meant to change changed too. */
    public function updatedSupersedeId(): void
    {
        $old = $this->supersedeId === '' ? null : TariffSchedule::query()->with(['levies', 'brackets' => fn ($q) => $q->orderBy('min_consumption')])->find((int) $this->supersedeId);
        if ($old === null) {
            $this->reset('bandMode', 'minimumCharge', 'levies', 'earlyDiscountPercent', 'earlyDiscountDays');
            $this->loadBelburDefaults();

            return;
        }
        $this->standingFee = (string) $old->standing_fee;
        $this->dueDays = (int) $old->due_days;
        $this->bandMode = (string) $old->band_mode;
        $this->minimumCharge = (string) ($old->minimum_charge ?? '');
        $this->earlyDiscountPercent = (string) ($old->early_discount_percent ?? '');
        $this->earlyDiscountDays = (string) ($old->early_discount_days ?? '');
        $this->levies = array_values($old->levies->map(fn ($levy) => ['name' => (string) $levy->name, 'percent' => (string) $levy->percent])->all());
        $this->brackets = array_values($old->brackets->map(fn ($band) => ['min_consumption' => (string) $band->min_consumption,
            'max_consumption' => (string) ($band->max_consumption ?? ''), 'rate_per_m3' => (string) $band->rate_per_m3])->all());
    }

    public function mount(): void
    {
        $this->effectiveFrom =
            now()->addYear()->startOfYear()->toDateString();

        $this->loadBelburDefaults();
    }

    public function loadBelburDefaults(): void
    {
        /*
         * These are form defaults based on the current Belbur tariff.
         *
         * They are not used directly by BillingService.
         * Once Admin saves the tariff, PostgreSQL becomes authoritative.
         */
        $this->standingFee = '200.00';

        $this->dueDays = 15;

        $this->brackets = [
            [
                'min_consumption' => '0.0000',
                'max_consumption' => '3.9999',
                'rate_per_m3' => '95.00',
            ],
            [
                'min_consumption' => '4.0000',
                'max_consumption' => '6.9999',
                'rate_per_m3' => '125.00',
            ],
            [
                'min_consumption' => '7.0000',
                'max_consumption' => '10.9999',
                'rate_per_m3' => '155.00',
            ],
            [
                'min_consumption' => '11.0000',
                'max_consumption' => '15.9999',
                'rate_per_m3' => '175.00',
            ],
            [
                'min_consumption' => '16.0000',
                'max_consumption' => '20.9999',
                'rate_per_m3' => '195.00',
            ],
            [
                'min_consumption' => '21.0000',
                'max_consumption' => '',
                'rate_per_m3' => '225.00',
            ],
        ];
    }

    public function addBracket(): void
    {
        $this->brackets[] = [
            'min_consumption' => '',
            'max_consumption' => '',
            'rate_per_m3' => '',
        ];
    }

    public function removeBracket(int $index): void
    {
        if (count($this->brackets) <= 1) {
            return;
        }

        $brackets = $this->brackets;
        unset($brackets[$index]);

        $this->brackets = array_values($brackets);
    }

    /** Check the tariff, then show its rates and start date before they apply to every future bill. */
    public function reviewTariff(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('manage'), 403);
        $this->validateTariff();
        \Flux\Flux::modal('confirm-tariff')->show();
    }

    public function createTariff(
        TariffService $service
    ): void {
        $this->validateTariff();
        $this->saveTariff($service);
    }

    private function validateTariff(): void
    {
        $this->validate([
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'supersedeId' => ['nullable', 'integer', 'exists:tariff_schedules,id'],

            'effectiveFrom' => [
                'required',
                'date',
            ],

            'effectiveTo' => [
                'nullable',
                'date',
                'after_or_equal:effectiveFrom',
            ],

            'standingFee' => [
                'required',
                'numeric',
                'min:0',
            ],

            'dueDays' => [
                'required',
                'integer',
                'min:0',
                'max:365',
            ],

            'bandMode' => ['required', 'in:WHOLE,STEPPED'],

            'minimumCharge' => ['nullable', 'numeric', 'gt:0'],

            'earlyDiscountPercent' => ['nullable', 'numeric', 'gt:0', 'max:100', 'required_with:earlyDiscountDays'],

            'earlyDiscountDays' => ['nullable', 'integer', 'min:0', 'max:365', 'required_with:earlyDiscountPercent'],

            'levies' => ['array', 'max:5'],

            'levies.*.name' => ['nullable', 'string', 'max:60'],

            'levies.*.percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],

            'brackets' => [
                'required',
                'array',
                'min:1',
            ],

            'brackets.*.min_consumption' => [
                'required',
                'numeric',
                'min:0',
            ],

            'brackets.*.max_consumption' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'brackets.*.rate_per_m3' => [
                'required',
                'numeric',
                'min:0',
            ],
        ], [], [
            'effectiveFrom' => 'start date', 'dueDays' => 'days to pay', 'bandMode' => 'how the bands charge', 'minimumCharge' => 'minimum charge',
            'levies.*.name' => 'levy :position name', 'levies.*.percent' => 'levy :position percentage',
            'earlyDiscountPercent' => 'early payment discount', 'earlyDiscountDays' => 'days to pay for the discount',
            'brackets.*.min_consumption' => 'band :position "From"',
            'brackets.*.max_consumption' => 'band :position "To"',
            'brackets.*.rate_per_m3' => 'band :position price',
        ]);
    }

    private function saveTariff(TariffService $service): void
    {
        $normalisedBrackets =
            collect($this->brackets)
                ->map(function ($bracket) {

                    return [
                        'min_consumption' => (string) $bracket['min_consumption'],

                        'max_consumption' => $bracket['max_consumption'] === ''
                                ? null
                                : (string) $bracket['max_consumption'],

                        'rate_per_m3' => (string) $bracket['rate_per_m3'],
                    ];
                })
                ->values()
                ->all();

        $arguments = [
            $this->name,
            Carbon::parse($this->effectiveFrom),
            $this->effectiveTo !== ''
                ? Carbon::parse($this->effectiveTo)
                : null,
            $this->standingFee,
            $this->dueDays,
            $normalisedBrackets,
            Auth::user(),
        ];
        $minimum = $this->minimumCharge === '' ? null : $this->minimumCharge;
        $discount = $this->earlyDiscountPercent === '' ? [null, null] : [$this->earlyDiscountPercent, (int) $this->earlyDiscountDays];
        $tariff = $this->supersedeId === ''
            ? $service->create(...[...$arguments, $this->category, $this->bandMode, $minimum, $this->levies, ...$discount])
            : $service->supersede(TariffSchedule::findOrFail($this->supersedeId), ...[...$arguments, $this->bandMode, $minimum, $this->levies, ...$discount]);

        $this->successMessage =
            "{$tariff->name} was created successfully.";

        \Flux\Flux::modal('confirm-tariff')->close();
        \Flux\Flux::modal('tariff-form')->close();

        $this->name = '';

        $this->effectiveTo = '';

        $this->supersedeId = '';
        $this->updatedSupersedeId();

        $this->resetValidation();
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $tariffs = TariffSchedule::query()
            ->with([
                'levies',
                'brackets' => function ($query) {
                    $query->orderBy(
                        'min_consumption'
                    );
                },
            ])
            ->orderByRaw("CASE category WHEN 'DOMESTIC' THEN 0 WHEN 'COMMERCIAL' THEN 1 WHEN 'INSTITUTION' THEN 2 ELSE 3 END")
            ->orderByDesc('effective_from')
            ->get();

        $month = \App\Support\BusinessDate::today()->startOfMonth();

        return [
            'tariffs' => $tariffs,
            'gapMonth' => $month,
            'gaps' => app(\App\Queries\TariffCoverage::class)->gaps($month),
        ];
    }
};

?>

<div class="space-y-8">

    {{-- =============================================================
         HEADER
    ============================================================== --}}

    <x-ui.page-header title="Tariffs" description="Water rates, standing fees and payment terms for each customer category. Each bill uses the tariff in force on the first day of its month.">
        <x-slot:actions>
            <flux:button href="{{ route('admin.billing.tariffs.try') }}" wire:navigate icon="beaker">Try a change</flux:button>
            <flux:modal.trigger name="tariff-form">
                <flux:button variant="primary" icon="plus">New tariff</flux:button>
            </flux:modal.trigger>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.tariff-gaps :gaps="$gaps" :month="$gapMonth" :link="false" />


    @if ($successMessage)
        <x-ui.notice>{{ $successMessage }}</x-ui.notice>
    @endif


    <div class="space-y-6">

        {{-- =========================================================
             EXISTING TARIFFS
        ========================================================== --}}

        <div class="min-w-0 space-y-4">

            <flux:heading level="2" size="lg">
                Tariff history
            </flux:heading>


            @forelse ($tariffs as $tariff)

                <div
                    class="overflow-hidden rounded-xl border border-zinc-200 bg-white"
                >

                    <div
                        class="flex flex-wrap items-start justify-between gap-4 border-b p-5"
                    >

                        <div>
                            <flux:heading level="3" size="lg">
                                {{ $tariff->name }}
                                <span class="ml-1 rounded bg-surface-muted px-1.5 py-0.5 text-xs font-medium text-zinc-700">{{ \App\Models\TariffSchedule::CATEGORIES[$tariff->category] ?? $tariff->category }}</span>
                            </flux:heading>

                            <flux:text class="mt-1">

                                {{ $tariff->effective_from->format('j M Y') }}

                                →

                                {{ $tariff->effective_to
                                    ? $tariff->effective_to->format('j M Y')
                                    : 'Ongoing' }}

                            </flux:text>
                        </div>


                        <div class="text-right">

                            <div
                                class="text-xs text-zinc-500"
                            >
                                Standing fee
                            </div>

                            <div class="font-semibold">
                                <x-ui.money :amount="(string) $tariff->standing_fee" />
                            </div>

                            <div
                                class="mt-1 text-xs text-zinc-500"
                            >
                                Due in
                                {{ $tariff->due_days }}
                                days
                            </div>

                            <div class="mt-1 text-xs text-zinc-500">
                                {{ $tariff->band_mode === 'STEPPED' ? 'Bands step by step' : 'Whole-band rates' }}@if ($tariff->minimum_charge !== null) · minimum <x-ui.money :amount="(string) $tariff->minimum_charge" /> a month @endif
                                @foreach ($tariff->levies as $levy) · {{ $levy->name }} {{ \App\Support\Decimal::quantity((string) $levy->percent) }}% @endforeach
                                @if ($tariff->early_discount_percent !== null) · {{ \App\Support\Decimal::quantity((string) $tariff->early_discount_percent) }}% off if paid within {{ $tariff->early_discount_days }} days @endif
                            </div>

                        </div>

                    </div>


                    <div class="overflow-x-auto">
                        <table class="ba-table ba-table-stack w-full text-sm">
                            <caption class="sr-only">Water rates for {{ $tariff->name }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">From</th>
                                    <th scope="col">To</th>
                                    <th scope="col" class="text-right">Rate / m³</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tariff->brackets as $bracket)
                                    <tr>
                                        <td data-label="From">{{ \App\Support\Decimal::quantity((string) $bracket->min_consumption) }} m³</td>
                                        <td data-label="To">{{ $bracket->max_consumption !== null ? ucfirst(\App\Models\TariffSchedule::bandLimit((string) $bracket->max_consumption)) : 'No limit' }}</td>
                                        <td data-label="Rate / m³" class="text-right font-medium"><x-ui.money :amount="(string) $bracket->rate_per_m3" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                </div>

            @empty

                <x-ui.empty title="No tariffs yet">Use New tariff to create the first water tariff.</x-ui.empty>

            @endforelse

        </div>


        {{-- =========================================================
             CREATE TARIFF (in a window, so the history keeps the full width)
        ========================================================== --}}

        <flux:modal name="tariff-form" variant="flyout" class="w-full max-w-xl">

            <div>

                <flux:heading level="2" size="lg">
                    Create new tariff
                </flux:heading>

                <flux:text class="mt-1">
                    Rates do not change automatically each month. Each bill uses the tariff effective
                    on the first day of its billing month, for the whole month's consumption.
                </flux:text>


                <form
                    wire:submit="reviewTariff"
                    class="mt-5 space-y-5"
                >

                    <flux:select wire:model.live="supersedeId" label="Create independently or supersede an ongoing tariff"
                        description="To change a category's prices from a date, supersede its tariff in force: it ends the month before the new one starts. An independent schedule is only for months no tariff covers yet.">
                        <flux:select.option value="">Create an independent schedule</flux:select.option>
                        @foreach ($tariffs->whereNull('effective_to') as $ongoing)
                            <flux:select.option value="{{ $ongoing->id }}">Supersede {{ $ongoing->name }} ({{ \App\Models\TariffSchedule::CATEGORIES[$ongoing->category] ?? $ongoing->category }})</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($supersedeId === '')
                        <flux:select wire:model="category" label="Charges these connections">
                            @foreach (\App\Models\TariffSchedule::CATEGORIES as $value => $label)
                                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif

                    <flux:input
                        wire:model="name"
                        label="Tariff name"
                        placeholder="e.g. Belbur Tariff 2027"
                    />


                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                        <flux:input
                            wire:model="effectiveFrom"
                            label="Effective from (first day of month)"
                            type="date"
                        />

                        <flux:input
                            wire:model="effectiveTo"
                            label="Effective until"
                            type="date"
                        />

                    </div>


                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                        <flux:input
                            wire:model="standingFee"
                            label="Standing fee (KES)"
                            type="number"
                            min="0"
                            step="0.01"
                        />

                        <flux:input
                            wire:model="dueDays"
                            label="Due days"
                            type="number"
                            min="0"
                        />

                    </div>

                    {{-- The billing engine (owner's choice, 3 Dec 2026): how the bands charge, and a minimum a month. --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <flux:select wire:model="bandMode" label="How the bands charge">
                            <flux:select.option value="WHOLE">All the water at the rate of the band it reaches</flux:select.option>
                            <flux:select.option value="STEPPED">Step by step: each band charges its own part</flux:select.option>
                        </flux:select>
                        <flux:input wire:model="minimumCharge" label="Minimum charge a month (KES, optional)" type="number" min="0" step="0.01"
                            description="A bill for less is topped up to this, shown as its own line." />
                    </div>

                    {{-- Early payment discount (billing engine, part 3): credited when a bill is paid in full in time. --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <flux:input wire:model="earlyDiscountPercent" label="Early payment discount (% of the water charge, optional)" type="number" min="0" max="100" step="0.0001"
                            description="Credited to the account when a bill is paid in full in time; taken back if that payment is reversed." />
                        <flux:input wire:model="earlyDiscountDays" label="Days after the bill to pay in full" type="number" min="0" max="365" />
                    </div>

                    {{-- Levies (billing engine, part 2): each a percentage of the water charge, its own line on the bill. --}}
                    <div class="space-y-2">
                        <flux:text class="font-medium text-ink">Levies (optional): a percentage of each bill's water charge, shown as its own line</flux:text>
                        @foreach ($levies as $index => $levy)
                            <div class="flex flex-wrap items-end gap-2" wire:key="levy-{{ $index }}">
                                <flux:input wire:model="levies.{{ $index }}.name" label="Levy name" placeholder="Sewerage levy" class="min-w-48 flex-1" />
                                <flux:input wire:model="levies.{{ $index }}.percent" label="% of the water charge" type="number" min="0" max="100" step="0.0001" class="w-40" />
                                <flux:button type="button" variant="ghost" icon="x-mark" wire:click="removeLevy({{ $index }})" aria-label="Remove this levy" />
                            </div>
                        @endforeach
                        @if (count($levies) < 5)
                            <flux:button type="button" size="sm" icon="plus" wire:click="addLevy">Add a levy</flux:button>
                        @endif
                    </div>


                    <div class="border-t pt-5">

                        <div
                            class="flex items-center justify-between"
                        >
                            <div>
                                <div class="font-medium">
                                    Consumption rates
                                </div>

                                <div
                                    class="text-sm text-zinc-500"
                                >
                                    The customer's full consumption uses the matching bracket rate.
                                </div>
                            </div>

                            <flux:button
                                type="button"
                                size="sm"
                                variant="ghost"
                                wire:click="loadBelburDefaults"
                            >
                                Load current defaults
                            </flux:button>
                        </div>


                        <div class="mt-4 space-y-3">

                            @foreach ($brackets as $index => $bracket)

                                <div
                                    wire:key="tariff-bracket-{{ $index }}"
                                    class="rounded-lg border p-3"
                                >

                                    <div
                                        class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)] items-end gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto]"
                                    >

                                        <flux:input
                                            wire:model="brackets.{{ $index }}.min_consumption"
                                            label="From"
                                            type="number"
                                            min="0"
                                            step="0.0001"
                                        />


                                        <flux:input
                                            wire:model="brackets.{{ $index }}.max_consumption"
                                            label="To"
                                            type="number"
                                            min="0"
                                            step="0.0001"
                                            placeholder="No limit"
                                        />


                                        <flux:input
                                            wire:model="brackets.{{ $index }}.rate_per_m3"
                                            label="KES / m³"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                        />


                                        <flux:button
                                            type="button"
                                            variant="ghost"
                                            wire:click="removeBracket({{ $index }})"
                                            icon="x-mark"
                                            aria-label="Remove band {{ $loop->iteration }}"
                                        />

                                    </div>

                                </div>

                            @endforeach

                        </div>


                        <flux:button
                            type="button"
                            variant="ghost"
                            icon="plus"
                            class="mt-3"
                            wire:click="addBracket"
                        >
                            Add bracket
                        </flux:button>

                    </div>


                    @if ($supersedeId !== '')
                        <x-ui.notice variant="info">
                            Superseding closes the old schedule on the day before the successor starts.
                            Old rates, issued bills and original-tariff corrections are preserved.
                            The successor cannot start in or before any already issued old-tariff billing month.
                        </x-ui.notice>
                    @endif


                    <div class="flex justify-end">

                        <flux:button
                            type="submit"
                            variant="primary"
                            wire:loading.attr="disabled"
                        >
                            {{ $supersedeId === '' ? 'Review tariff' : 'Review replacement' }}
                        </flux:button>

                    </div>

                </form>

            </div>

        </flux:modal>

        @php($superseded = $supersedeId !== '' ? \App\Models\TariffSchedule::query()->find($supersedeId) : null)
        <x-ui.confirm name="confirm-tariff" :title="$superseded ? 'Replace '.$superseded->name.'?' : 'Create this tariff?'" action="createTariff" :confirmLabel="$superseded ? 'Replace tariff' : 'Create tariff'">
            <p>
                Every <strong>{{ \App\Models\TariffSchedule::CATEGORIES[$superseded->category ?? $category] ?? ($superseded->category ?? $category) }}</strong> bill for a month starting on or after
                <strong>{{ $effectiveFrom !== '' ? \Carbon\CarbonImmutable::parse($effectiveFrom)->format('j F Y') : '—' }}</strong> uses these rates{{ $effectiveTo !== '' ? ', until '.\Carbon\CarbonImmutable::parse($effectiveTo)->format('j F Y') : '' }}.
                @if ($superseded) {{ $superseded->name }} stops applying from then. @endif
            </p>
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                <dt class="text-zinc-500">Name</dt><dd>{{ $name }}</dd>
                <dt class="text-zinc-500">Standing fee</dt><dd><x-ui.money :amount="\App\Support\Decimal::normalize(is_numeric($standingFee) ? (string) $standingFee : '0')" /> a month</dd>
                <dt class="text-zinc-500">Payment due</dt><dd>{{ $dueDays }} days after the bill</dd>
                <dt class="text-zinc-500">Bands</dt><dd>{{ $bandMode === 'STEPPED' ? 'Step by step: each band charges only its own part' : 'All the water at the rate of the band it reaches' }}</dd>
                <dt class="text-zinc-500">Early payment discount</dt><dd>@if (is_numeric($earlyDiscountPercent) && (float) $earlyDiscountPercent > 0){{ \App\Support\Decimal::quantity((string) $earlyDiscountPercent) }}% of the water charge if paid in full within {{ (int) $earlyDiscountDays }} days @else None @endif</dd>
                <dt class="text-zinc-500">Levies</dt><dd>@php($named = array_filter($levies, fn ($l) => trim((string) ($l['name'] ?? '')) !== '')){{ $named === [] ? 'None' : implode(', ', array_map(fn ($l) => trim($l['name']).' '.(is_numeric($l['percent'] ?? null) ? \App\Support\Decimal::quantity((string) $l['percent']) : '?').'% of water', $named)) }}</dd>
                <dt class="text-zinc-500">Minimum charge</dt><dd>@if (is_numeric($minimumCharge) && (float) $minimumCharge > 0)<x-ui.money :amount="\App\Support\Decimal::normalize((string) $minimumCharge)" /> a month @else None @endif</dd>
            </dl>
            {{-- The rates as a short list of band and price, like the summary above (not a data table). --}}
            <div>
                <p class="font-medium text-ink">Rates</p>
                <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                    @foreach ($brackets as $bracket)
                        <dt class="text-zinc-500">{{ is_numeric($bracket['min_consumption']) ? \App\Support\Decimal::quantity((string) $bracket['min_consumption']) : $bracket['min_consumption'] }}{{ ($bracket['max_consumption'] ?? '') === '' || $bracket['max_consumption'] === null ? ' m³ and above' : ' to '.(is_numeric($bracket['max_consumption']) ? \App\Models\TariffSchedule::bandLimit((string) $bracket['max_consumption']) : $bracket['max_consumption']) }}</dt>
                        <dd class="text-right"><x-ui.money :amount="\App\Support\Decimal::normalize(is_numeric($bracket['rate_per_m3']) ? (string) $bracket['rate_per_m3'] : '0')" /> per m³</dd>
                    @endforeach
                </dl>
            </div>
            <p>Bills already issued do not change.</p>
        </x-ui.confirm>

    </div>

</div>
