<?php

use App\Models\TariffSchedule;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Try a tariff change on the last months' real bills before making it. Nothing is saved here: the proposal is
 * worked out in the browser (resources/js/tariff-simulator.js, belbur-rules' simulate_tariff), and a tariff is
 * changed only on the Tariffs page.
 */
new #[Title('Try a tariff change')] class extends Component
{
    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Try a tariff change" description="See what the last {{ \App\Queries\TariffSimulation::MONTHS }} months' bills would have been on other rates. Nothing is saved: to change a tariff, use the Tariffs page.">
        <x-slot:actions>
            <flux:button href="{{ route('admin.billing.tariffs') }}" wire:navigate variant="ghost">Back to Tariffs</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <div wire:ignore x-data="belburTariffSimulator(@js(['category' => 'DOMESTIC', 'categories' => TariffSchedule::CATEGORIES, 'dataUrl' => route('admin.billing.tariffs.try.data')]))" class="space-y-6">
        <div class="grid gap-6 lg:grid-cols-2">
            <section aria-labelledby="proposal-heading" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4">
                <h2 id="proposal-heading" class="text-lg font-semibold">The proposal</h2>
                <label class="block text-sm font-medium" for="sim-category">Customer category</label>
                <select id="sim-category" x-model="category" x-on:change="load()" class="w-full rounded-lg border border-zinc-300 px-3 py-2">
                    <template x-for="(label, key) in categories" :key="key"><option :value="key" x-text="label"></option></template>
                </select>
                <p class="text-sm text-zinc-600" x-show="tariffName" x-text="'Starting from the tariff in force: ' + tariffName"></p>
                <p class="text-sm text-amber-800" x-show="!loading && !tariffName" x-cloak>No tariff in force for this category: start from a blank one.</p>

                <table class="ba-table ba-table-stack w-full text-sm">
                    <caption class="sr-only">Bands of the proposed tariff</caption>
                    <thead><tr class="text-left text-zinc-600"><th class="py-1 font-medium">From m³</th><th class="py-1 font-medium">To m³ (blank: no end)</th><th class="py-1 font-medium">KES a m³</th><th><span class="sr-only">Remove</span></th></tr></thead>
                    <tbody>
                        <template x-for="(band, index) in bands" :key="index">
                            <tr>
                                <td data-label="From m³" class="py-1 pr-2"><input x-model="band.min" inputmode="decimal" :aria-label="'Band ' + (index + 1) + ' from'" class="w-full rounded border border-zinc-300 px-2 py-1 tabular-nums" /></td>
                                <td data-label="To m³" class="py-1 pr-2"><input x-model="band.max" inputmode="decimal" :aria-label="'Band ' + (index + 1) + ' to'" class="w-full rounded border border-zinc-300 px-2 py-1 tabular-nums" /></td>
                                <td data-label="KES a m³" class="py-1 pr-2"><input x-model="band.rate" inputmode="decimal" :aria-label="'Band ' + (index + 1) + ' rate'" class="w-full rounded border border-zinc-300 px-2 py-1 tabular-nums" /></td>
                                <td data-label="" class="py-1"><button type="button" x-on:click="removeBand(index)" x-show="bands.length > 1" class="ba-tap-button rounded px-2 text-red-700" :aria-label="'Remove band ' + (index + 1)">×</button></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <button type="button" x-on:click="addBand()" class="ba-tap-button rounded-lg border border-zinc-300 px-3 text-sm font-medium">Add a band</button>
                <div>
                    <label class="block text-sm font-medium" for="sim-fee">Standing fee a month (KES)</label>
                    <input id="sim-fee" x-model="standingFee" inputmode="decimal" class="mt-1 w-40 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" />
                </div>
                {{-- The billing engine (owner's choice, 3 Dec 2026): how the bands charge, and a minimum a month. --}}
                <div>
                    <label class="block text-sm font-medium" for="sim-mode">How the bands charge</label>
                    <select id="sim-mode" x-model="bandMode" class="mt-1 w-full max-w-md rounded-lg border border-zinc-300 px-3 py-2">
                        <option value="WHOLE">All the water at the rate of the band it reaches</option>
                        <option value="STEPPED">Step by step: each band charges its own part</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium" for="sim-minimum">Minimum charge a month (KES, optional)</label>
                    <input id="sim-minimum" x-model="minimumCharge" inputmode="decimal" class="mt-1 w-40 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" />
                </div>
                <div class="space-y-2">
                    <p class="text-sm font-medium">Levies: a percentage of the water charge, each its own line</p>
                    <template x-for="(levy, index) in levies" :key="index">
                        <div class="flex flex-wrap items-end gap-2">
                            <label class="text-sm">Name <input x-model="levy.name" class="mt-1 block w-48 rounded-lg border border-zinc-300 px-3 py-2" /></label>
                            <label class="text-sm">% of water <input x-model="levy.percent" inputmode="decimal" class="mt-1 block w-28 rounded-lg border border-zinc-300 px-3 py-2 tabular-nums" /></label>
                            <button type="button" x-on:click="removeLevy(index)" class="ba-tap-button rounded-lg border border-zinc-300 px-3 text-sm">Remove</button>
                        </div>
                    </template>
                    <button type="button" x-show="levies.length < 5" x-on:click="addLevy()" class="ba-tap-button rounded-lg border border-zinc-300 px-3 text-sm font-medium">Add a levy</button>
                </div>
            </section>

            <section aria-labelledby="effect-heading" aria-live="polite" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4">
                <h2 id="effect-heading" class="text-lg font-semibold">Its effect on real bills</h2>
                <p x-show="loading" class="text-sm text-zinc-600">Loading the bills…</p>
                <p x-show="problem" x-cloak class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" x-text="problem"></p>
                <template x-if="outcome && !loading">
                    <div class="space-y-4">
                        <p class="text-sm text-zinc-600" x-text="outcome.bills + ' bills from the last {{ \App\Queries\TariffSimulation::MONTHS }} months'"></p>
                        <dl class="grid grid-cols-2 gap-3">
                            <div><dt class="text-sm text-zinc-600">Charged</dt><dd class="text-lg font-semibold tabular-nums"><span data-money-value x-text="money(outcome.charged)"></span><span data-money-mask="KES"></span></dd></div>
                            <div><dt class="text-sm text-zinc-600">With the proposal</dt><dd class="text-lg font-semibold tabular-nums"><span data-money-value x-text="money(outcome.proposed)"></span><span data-money-mask="KES"></span></dd></div>
                            <div class="col-span-2"><dt class="text-sm text-zinc-600">Difference</dt>
                                <dd class="text-2xl font-semibold tabular-nums" :class="Number(outcome.difference) > 0 ? 'text-green-800' : (Number(outcome.difference) < 0 ? 'text-red-800' : '')"><span data-money-value x-text="(Number(outcome.difference) > 0 ? '+' : '') + money(outcome.difference)"></span><span data-money-mask="KES"></span></dd></div>
                        </dl>
                        <p class="text-sm" x-text="outcome.more + ' bills would cost more, ' + outcome.less + ' less, ' + outcome.same + ' the same.'"></p>
                        <p x-show="outcome.uncovered" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" x-text="outcome.uncovered + ' bills fall in a gap between the bands: they are left out of the totals. Make each band start where the one before ends.'"></p>

                        <table class="ba-table ba-table-stack w-full text-sm">
                            <caption class="text-left font-medium">By month</caption>
                            <thead><tr class="text-left text-zinc-600"><th class="font-medium">Month</th><th class="text-right font-medium">Charged</th><th class="text-right font-medium">Proposal</th></tr></thead>
                            <tbody>
                                <template x-for="m in outcome.by_month" :key="m.period">
                                    <tr><td data-label="Month" x-text="month(m.period)"></td><td data-label="Charged" class="text-right tabular-nums"><span data-money-value x-text="money(m.charged)"></span><span data-money-mask="KES"></span></td><td data-label="Proposal" class="text-right tabular-nums"><span data-money-value x-text="money(m.proposed)"></span><span data-money-mask="KES"></span></td></tr>
                                </template>
                            </tbody>
                        </table>

                        <template x-for="[heading, list] in [['Largest increases', outcome.biggest_increases], ['Largest decreases', outcome.biggest_decreases]]" :key="heading">
                            <div x-show="list.length">
                                <h3 class="font-medium" x-text="heading"></h3>
                                <ul class="divide-y divide-zinc-100 text-sm">
                                    <template x-for="c in list" :key="c.index">
                                        <li class="flex justify-between gap-3 py-1">
                                            <span x-text="bill(c.index).customer + ' · ' + bill(c.index).connection + ' · ' + month(bill(c.index).period)"></span>
                                            <span class="tabular-nums"><span data-money-value x-text="money(c.charged) + ' → ' + money(c.proposed)"></span><span data-money-mask="KES"></span></span>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </template>
                    </div>
                </template>
            </section>
        </div>
    </div>
</div>
