<?php

use App\Models\TariffSchedule;
use App\Queries\TariffSimulation;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The bill calculator at the counter: "what would 20 m³ cost me?". Each category's tariff in force, worked out in
 * the browser (resources/js/bill-calculator.js, belbur-rules' quote_bill): the same rules every bill is made by,
 * so the answer is what the bill would say. Nothing is saved. Office staff only: meter agents never see money.
 */
new #[Title('Bill calculator')] class extends Component
{
    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /** @return array{tariffs: array<string, array<string, mixed>>} */
    public function with(TariffSimulation $tariffs): array
    {
        $inForce = [];
        foreach (TariffSchedule::CATEGORIES as $category => $label) {
            if (($tariff = $tariffs->inForce($category)) !== null) {
                $inForce[$category] = ['label' => $label] + $tariff;
            }
        }

        return ['tariffs' => $inForce];
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Bill calculator" description="What a bill would be for so much water, line by line, on the tariff in force: the same rules every bill is made by. Nothing is saved.">
        <x-slot:actions>
            <flux:button href="{{ route('admin.billing.tariffs') }}" wire:navigate variant="ghost">Tariffs</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($tariffs === [])
        <x-ui.notice variant="warning">No tariff is in force yet: add one on the Tariffs page.</x-ui.notice>
    @else
    <div wire:ignore x-data="belburBillCalculator(@js(['tariffs' => $tariffs]))" class="grid gap-6 lg:grid-cols-2">
        <section aria-labelledby="calc-heading" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4">
            <h2 id="calc-heading" class="text-lg font-semibold">The water</h2>
            <div>
                <label class="block text-sm font-medium" for="calc-category">Customer category</label>
                <select id="calc-category" x-model="category" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2">
                    <template x-for="(tariff, key) in tariffs" :key="key"><option :value="key" x-text="tariff.label + ' (' + tariff.name + ')'"></option></template>
                </select>
            </div>
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">Work it out from</legend>
                <label class="mr-4 inline-flex items-center gap-2 text-sm"><input type="radio" value="water" x-model="from" /> water used</label>
                <label class="inline-flex items-center gap-2 text-sm"><input type="radio" value="readings" x-model="from" /> two readings</label>
            </fieldset>
            <div x-show="from === 'water'">
                <label class="block text-sm font-medium" for="calc-water">Water used (m³)</label>
                <input id="calc-water" x-model="water" inputmode="decimal" class="mt-1 w-40 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" />
            </div>
            <div x-show="from === 'readings'" x-cloak class="flex flex-wrap gap-3">
                <label class="text-sm font-medium">Previous reading <input x-model="previous" inputmode="decimal" class="mt-1 block w-36 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" /></label>
                <label class="text-sm font-medium">Current reading <input x-model="current" inputmode="decimal" class="mt-1 block w-36 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" /></label>
            </div>
            <div>
                <label class="block text-sm font-medium" for="calc-months">Months the bill covers</label>
                <input id="calc-months" x-model="months" inputmode="numeric" class="mt-1 w-24 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" />
                <p class="mt-1 text-xs text-zinc-600">1, unless readings were missed: each month adds a standing fee and widens the bands.</p>
            </div>
        </section>

        <section aria-labelledby="bill-heading" aria-live="polite" class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4">
            <h2 id="bill-heading" class="text-lg font-semibold">The bill</h2>
            <p x-show="problem" x-text="problem" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert"></p>
            <template x-if="quote && !problem">
                <div class="space-y-3">
                    <table class="ba-table ba-table-stack w-full text-sm" data-bill-quote>
                        <caption class="sr-only">Every line of the bill</caption>
                        <thead><tr><th scope="col">Line</th><th scope="col" class="text-right">Amount</th></tr></thead>
                        <tbody>
                            <tr><td data-label="Line" x-text="waterLine()"></td><td data-label="Amount" class="text-right tabular-nums" x-text="money(quote.water_charge)"></td></tr>
                            <template x-for="band in (quote.water_bands ?? [])">
                                <tr><td data-label="Band" class="pl-6 text-zinc-600" x-text="bandLine(band)"></td><td data-label="Amount" class="text-right tabular-nums text-zinc-600" x-text="money(band.charge)"></td></tr>
                            </template>
                            <tr><td data-label="Line" x-text="'Standing fee' + (Number(months) > 1 ? ' (' + months + ' months)' : '')"></td><td data-label="Amount" class="text-right tabular-nums" x-text="money(quote.standing_fee)"></td></tr>
                            <tr x-show="Number(quote.minimum_top_up) > 0"><td data-label="Line">Minimum charge</td><td data-label="Amount" class="text-right tabular-nums" x-text="money(quote.minimum_top_up)"></td></tr>
                            <template x-for="levy in quote.levies">
                                <tr><td data-label="Line" x-text="levy.name + ' (' + short(levy.percent) + '% of the water charge)'"></td><td data-label="Amount" class="text-right tabular-nums" x-text="money(levy.amount)"></td></tr>
                            </template>
                            <tr class="font-semibold"><td data-label="Line">Bill total</td><td data-label="Amount" class="text-right tabular-nums" x-text="money(quote.total)"></td></tr>
                        </tbody>
                    </table>
                    <p x-show="quote.early_discount" class="text-sm text-zinc-700" x-text="'Paid in full within ' + tariff().early_discount_days + ' days of the bill: ' + money(quote.early_discount) + ' off (credited to the account).'"></p>
                </div>
            </template>
        </section>
    </div>
    @endif
</div>
