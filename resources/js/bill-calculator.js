/*
 * Billing → Bill calculator: what a bill would be for so much water, line by line, as it is typed. The arithmetic
 * is belbur-rules' quote_bill (resources/js/rules.js, WebAssembly): the rules every bill is made by.
 */
window.belburBillCalculator = (config) => ({
    tariffs: config.tariffs,
    category: Object.keys(config.tariffs)[0],
    from: 'water',
    water: '',
    previous: '',
    current: '',
    months: '1',
    quote: null,
    problem: null,

    init() {
        for (const field of ['category', 'from', 'water', 'previous', 'current', 'months']) {
            this.$watch(field, () => this.run());
        }
    },

    tariff() {
        return this.tariffs[this.category];
    },

    async run() {
        const rules = await (window.belburRulesReady ?? Promise.resolve(null));
        if (!rules?.quoteBill) {
            this.problem = 'The billing rules could not be loaded in this browser. Reload the page.';
            return;
        }
        const usingWater = this.from === 'water';
        if (usingWater ? String(this.water).trim() === '' : String(this.current).trim() === '') {
            this.quote = null;
            this.problem = null;
            return;
        }
        const t = this.tariff();
        const result = rules.quoteBill({
            brackets: t.brackets,
            standing_fee: t.standing_fee,
            band_mode: t.band_mode,
            minimum_charge: t.minimum_charge,
            levies: t.levies ?? [],
            early_discount_percent: t.early_discount_percent,
            ...(usingWater ? { water: String(this.water).trim() } : { previous: String(this.previous).trim() || '0', current: String(this.current).trim() }),
            months: Math.max(1, Number.parseInt(this.months, 10) || 1),
        });
        if (result.error) {
            this.problem = result.error.replace(/^bad request: .*/, 'Check the numbers.');
            this.quote = null;
            return;
        }
        this.problem = null;
        this.quote = result;
    },

    waterLine() {
        const m3 = short(this.quote.water_m3);
        return this.quote.water_bands ? `Water: ${m3} m³, band by band` : `Water: ${m3} m³ × ${this.money(this.quote.rate_per_m3)}/m³`;
    },

    bandLine(band) {
        return `${short(band.m3)} m³ (${short(band.from)} to ${band.to === null ? 'more' : short(band.to)} m³) × ${this.money(band.rate)}/m³`;
    },

    money(amount) {
        return 'KES ' + Number(amount).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },

    short,
});

/** "15.0000" → "15", "2.5000" → "2.5": as people write quantities. */
function short(decimal) {
    const text = String(decimal);
    return text.includes('.') ? text.replace(/0+$/, '').replace(/\.$/, '') : text;
}

