/*
 * Tariffs → Try a change: proposed bands, standing fee, band mode and minimum charge tried on a category's last months of real bills, in
 * the browser, as they are typed. The arithmetic is belbur-rules' simulate_tariff (resources/js/rules.js,
 * WebAssembly): the rules every bill is made by, so the totals are what those bills would have charged.
 */
window.belburTariffSimulator = (config) => ({
    category: config.category,
    categories: config.categories,
    tariffName: null,
    bands: [],
    standingFee: '',
    // The billing engine: how the bands charge (WHOLE or STEPPED) and a minimum charge a month ('' for none).
    bandMode: 'WHOLE',
    minimumCharge: '',
    // Levies: [{ name, percent }], each a percentage of the water charge.
    levies: [],
    bills: [],
    outcome: null,
    problem: null,
    loading: false,
    timer: null,

    async init() {
        await this.load();
        this.$watch('bands', () => this.later(), { deep: true });
        this.$watch('standingFee', () => this.later());
        this.$watch('bandMode', () => this.later());
        this.$watch('minimumCharge', () => this.later());
        this.$watch('levies', () => this.later(), { deep: true });
    },

    async load() {
        this.loading = true;
        this.outcome = null;
        try {
            const response = await fetch(`${config.dataUrl}?category=${encodeURIComponent(this.category)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await response.json();
            this.bills = data.bills;
            this.tariffName = data.tariff?.name ?? null;
            // Start from the tariff in force: the proposal is a change to it.
            this.bands = (data.tariff?.brackets ?? [{ min: '0', max: null, rate: '' }]).map((b) => ({ min: trim(b.min), max: b.max === null ? '' : trim(b.max), rate: b.rate }));
            this.standingFee = data.tariff?.standing_fee ?? '0';
            this.bandMode = data.tariff?.band_mode ?? 'WHOLE';
            this.minimumCharge = data.tariff?.minimum_charge ?? '';
            this.levies = (data.tariff?.levies ?? []).map((l) => ({ name: l.name, percent: trim(l.percent) }));
        } finally {
            this.loading = false;
        }
        this.run();
    },

    later() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.run(), 120);
    },

    async run() {
        const rules = await (window.belburRulesReady ?? Promise.resolve(null));
        if (!rules?.simulateTariff) {
            this.problem = 'The tariff rules could not be loaded in this browser. Reload the page.';
            return;
        }
        const result = rules.simulateTariff({
            bills: this.bills.map(({ period, previous, current, months, charged }) => ({ period, previous, current, months, charged })),
            brackets: this.bands.map((b) => ({ min: String(b.min).trim() || '0', max: String(b.max).trim() === '' ? null : String(b.max).trim(), rate: String(b.rate).trim() })),
            standing_fee: String(this.standingFee).trim() || '0',
            band_mode: this.bandMode,
            minimum_charge: String(this.minimumCharge ?? '').trim() || null,
            // Rows still being typed (no percentage yet) are left out.
            levies: this.levies.filter((l) => String(l.percent).trim() !== '').map((l) => ({ name: String(l.name).trim() || 'Levy', percent: String(l.percent).trim() })),
        });
        if (result.error) {
            this.problem = result.error.replace(/^bad request: .*/, 'Check the numbers: each band needs a start, a rate and (except the last) an end.');
            return;
        }
        this.problem = null;
        this.outcome = result;
    },

    addBand() {
        this.bands.push({ min: '', max: '', rate: '' });
    },

    removeBand(index) {
        this.bands.splice(index, 1);
    },

    addLevy() {
        if (this.levies.length < 5) this.levies.push({ name: '', percent: '' });
    },

    removeLevy(index) {
        this.levies.splice(index, 1);
    },

    bill(index) {
        return this.bills[index] ?? {};
    },

    money(amount) {
        const n = Number(amount);
        return 'KES ' + n.toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },

    month(period) {
        // (The browser's own short month is "Sept"; every other page says "Sep".)
        const [year, month] = period.split('-');

        return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][Number(month) - 1] + ' ' + year;
    },
});

function trim(decimal) {
    return String(decimal).includes('.') ? String(decimal).replace(/0+$/, '').replace(/\.$/, '') : String(decimal);
}
