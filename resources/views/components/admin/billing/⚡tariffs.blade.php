<?php

use App\Models\TariffSchedule;
use App\Services\TariffService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    public string $name = '';

    public string $effectiveFrom = '';

    public string $effectiveTo = '';

    public string $standingFee = '200.00';

    public int $dueDays = 15;

    public array $brackets = [];

    public string $supersedeId = '';

    public ?string $successMessage = null;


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

        unset($this->brackets[$index]);

        $this->brackets =
            array_values($this->brackets);
    }


    public function createTariff(
        TariffService $service
    ): void {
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
        ]);


        $normalisedBrackets =
            collect($this->brackets)
                ->map(function ($bracket) {

                    return [
                        'min_consumption' =>
                            (string) $bracket['min_consumption'],

                        'max_consumption' =>
                            $bracket['max_consumption'] === ''
                                ? null
                                : (string) $bracket['max_consumption'],

                        'rate_per_m3' =>
                            (string) $bracket['rate_per_m3'],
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
        $tariff = $this->supersedeId === ''
            ? $service->create(...$arguments)
            : $service->supersede(TariffSchedule::findOrFail($this->supersedeId), ...$arguments);


        $this->successMessage =
            "{$tariff->name} was created successfully.";


        $this->name = '';

        $this->effectiveTo = '';

        $this->supersedeId = '';

        $this->resetValidation();
    }


    public function with(): array
    {
        $tariffs = TariffSchedule::query()
            ->with([
                'brackets' => function ($query) {
                    $query->orderBy(
                        'min_consumption'
                    );
                },
            ])
            ->orderByDesc('effective_from')
            ->get();


        return [
            'tariffs' => $tariffs,
        ];
    }
};

?>

<div class="space-y-6">

    {{-- =============================================================
         HEADER
    ============================================================== --}}

    <div>
        <flux:heading size="xl">
            Tariffs
        </flux:heading>
        <a href="{{ route('dashboard') }}" wire:navigate class="inline-flex items-center gap-2 text-sm font-medium text-zinc-500 hover:text-zinc-900 mt-1">
            <flux:icon name="arrow-left" class="size-4" /> Back to overview
        </a>

        <flux:text class="mt-1">
            Manage water consumption rates, standing fees and billing terms.
        </flux:text>
    </div>


    @if ($successMessage)

        <div
            class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
        >
            {{ $successMessage }}
        </div>

    @endif


    <div
        class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_440px]"
    >

        {{-- =========================================================
             EXISTING TARIFFS
        ========================================================== --}}

        <div class="space-y-4">

            <flux:heading size="lg">
                Tariff History
            </flux:heading>


            @forelse ($tariffs as $tariff)

                <div
                    class="overflow-hidden rounded-xl border bg-white dark:bg-zinc-900"
                >

                    <div
                        class="flex flex-wrap items-start justify-between gap-4 border-b p-5"
                    >

                        <div>
                            <flux:heading size="lg">
                                {{ $tariff->name }}
                            </flux:heading>

                            <flux:text class="mt-1">

                                {{ $tariff->effective_from->format('d M Y') }}

                                →

                                {{ $tariff->effective_to
                                    ? $tariff->effective_to->format('d M Y')
                                    : 'Ongoing' }}

                            </flux:text>
                        </div>


                        <div class="text-right">

                            <div
                                class="text-xs uppercase tracking-wide text-zinc-500"
                            >
                                Standing Fee
                            </div>

                            <div class="font-semibold">
                                KES
                                {{ number_format(
                                    (float) $tariff->standing_fee,
                                    2
                                ) }}
                            </div>

                            <div
                                class="mt-1 text-xs text-zinc-500"
                            >
                                Due in
                                {{ $tariff->due_days }}
                                days
                            </div>

                        </div>

                    </div>


                    <div class="overflow-x-auto">

                        <table class="w-full text-sm">

                            <thead
                                class="bg-zinc-50 text-left text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800"
                            >
                                <tr>
                                    <th class="px-5 py-3">
                                        From
                                    </th>

                                    <th class="px-5 py-3">
                                        To
                                    </th>

                                    <th class="px-5 py-3 text-right">
                                        Rate / m³
                                    </th>
                                </tr>
                            </thead>


                            <tbody class="divide-y">

                                @foreach ($tariff->brackets as $bracket)

                                    <tr>
                                        <td class="px-5 py-3">
                                            {{ number_format(
                                                (float) $bracket->min_consumption,
                                                4
                                            ) }}
                                            m³
                                        </td>

                                        <td class="px-5 py-3">

                                            @if ($bracket->max_consumption !== null)

                                                {{ number_format(
                                                    (float) $bracket->max_consumption,
                                                    4
                                                ) }}
                                                m³

                                            @else

                                                No limit

                                            @endif

                                        </td>

                                        <td
                                            class="px-5 py-3 text-right font-medium"
                                        >
                                            KES
                                            {{ number_format(
                                                (float) $bracket->rate_per_m3,
                                                2
                                            ) }}
                                        </td>
                                    </tr>

                                @endforeach

                            </tbody>

                        </table>

                    </div>

                </div>

            @empty

                <div
                    class="rounded-xl border border-dashed p-8 text-center"
                >
                    <flux:heading size="lg">
                        No tariffs yet
                    </flux:heading>

                    <flux:text class="mt-2">
                        Create the first Belbur water tariff using the form.
                    </flux:text>
                </div>

            @endforelse

        </div>


        {{-- =========================================================
             CREATE TARIFF
        ========================================================== --}}

        <div>

            <div
                class="rounded-xl border bg-white p-5 dark:bg-zinc-900"
            >

                <flux:heading size="lg">
                    Create New Tariff
                </flux:heading>

                <flux:text class="mt-1">
                    Rates do not change automatically each month. Each bill uses the tariff effective
                    on the first day of its billing month, for the whole month's consumption.
                </flux:text>


                <form
                    wire:submit="createTariff"
                    class="mt-5 space-y-5"
                >

                    <flux:select wire:model.live="supersedeId" label="Create independently or supersede an ongoing tariff">
                        <flux:select.option value="">Create an independent schedule</flux:select.option>
                        @foreach ($tariffs->whereNull('effective_to') as $ongoing)
                            <flux:select.option value="{{ $ongoing->id }}">Supersede {{ $ongoing->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input
                        wire:model="name"
                        label="Tariff Name"
                        placeholder="e.g. Belbur Tariff 2027"
                    />


                    <div class="grid grid-cols-2 gap-3">

                        <flux:input
                            wire:model="effectiveFrom"
                            label="Effective From (first day of month)"
                            type="date"
                        />

                        <flux:input
                            wire:model="effectiveTo"
                            label="Effective Until"
                            type="date"
                        />

                    </div>


                    <div class="grid grid-cols-2 gap-3">

                        <flux:input
                            wire:model="standingFee"
                            label="Standing Fee (KES)"
                            type="number"
                            min="0"
                            step="0.01"
                        />

                        <flux:input
                            wire:model="dueDays"
                            label="Due Days"
                            type="number"
                            min="0"
                        />

                    </div>


                    <div class="border-t pt-5">

                        <div
                            class="flex items-center justify-between"
                        >
                            <div>
                                <div class="font-medium">
                                    Consumption Rates
                                </div>

                                <div
                                    class="text-xs text-zinc-500"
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
                                Load Current Defaults
                            </flux:button>
                        </div>


                        <div class="mt-4 space-y-3">

                            @foreach ($brackets as $index => $bracket)

                                <div
                                    wire:key="tariff-bracket-{{ $index }}"
                                    class="rounded-lg border p-3"
                                >

                                    <div
                                        class="grid grid-cols-[1fr_1fr_1fr_auto] items-end gap-2"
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
                                        >
                                            ×
                                        </flux:button>

                                    </div>

                                </div>

                            @endforeach

                        </div>


                        <flux:button
                            type="button"
                            variant="ghost"
                            class="mt-3"
                            wire:click="addBracket"
                        >
                            + Add Bracket
                        </flux:button>

                    </div>


                    <div
                        class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800"
                    >
                        Superseding closes the old schedule on the day before the successor starts.
                        Old rates, issued bills and original-tariff corrections are preserved.
                        The successor cannot start in or before any already issued old-tariff billing month.
                    </div>


                    <div class="flex justify-end">

                        <flux:button
                            type="submit"
                            variant="primary"
                            wire:loading.attr="disabled"
                        >
                            {{ $supersedeId === '' ? 'Create Tariff' : 'Supersede Tariff' }}
                        </flux:button>

                    </div>

                </form>

            </div>

        </div>

    </div>

</div>