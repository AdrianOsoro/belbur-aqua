import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/*
 * Billing → Bill calculator (resources/js/bill-calculator.js) in a real browser, with the shared rules as the app
 * ships them (resources/wasm/belbur-rules): no database or app server needed.
 */

const source = (file) => readFileSync(fileURLToPath(new URL(`../../resources/${file}`, import.meta.url)));
const origin = 'http://calculator-harness.test';
const band = (min, max, rate) => ({ min, max, rate });
const tariffs = {
    DOMESTIC: {
        label: 'Domestic', name: 'Domestic 2027', standing_fee: '200.00', band_mode: 'STEPPED', minimum_charge: '300.00',
        early_discount_percent: '2.0000', early_discount_days: 7, levies: [{ name: 'Sewerage levy', percent: '10.0000' }],
        brackets: [band('0.0000', '3.9999', '95.00'), band('4.0000', '6.9999', '125.00'), band('7.0000', '10.9999', '155.00'), band('11.0000', '15.9999', '175.00'), band('16.0000', '20.9999', '195.00'), band('21.0000', null, '225.00')],
    },
    COMMERCIAL: { label: 'Commercial', name: 'Commercial 2026', standing_fee: '500.00', band_mode: 'WHOLE', minimum_charge: null, early_discount_percent: null, early_discount_days: null, levies: [], brackets: [band('0.0000', null, '150.00')] },
};

async function harness(page) {
    await page.route(`${origin}/**`, async (route) => {
        const files = {
            '/belbur-rules.js': ['text/javascript', source('wasm/belbur-rules/belbur-rules.js')],
            '/belbur_rules.wasm': ['application/wasm', source('wasm/belbur-rules/belbur_rules.wasm')],
            '/bill-calculator.js': ['text/javascript', source('js/bill-calculator.js')],
        };
        const path = new URL(route.request().url()).pathname;
        if (path === '/') {
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><script type="module">import { loadBelburRules } from "/belbur-rules.js"; window.belburRulesReady = loadBelburRules("/belbur_rules.wasm");</script><script type="module" src="/bill-calculator.js"></script>' });
        }
        return files[path] ? route.fulfill({ contentType: files[path][0], body: files[path][1] }) : route.fulfill({ status: 404 });
    });
    await page.goto(`${origin}/`);
    await page.waitForFunction(() => typeof window.belburBillCalculator === 'function');
    await page.evaluate((t) => {
        window.calc = window.belburBillCalculator({ tariffs: t });
        Object.assign(window.calc, { $watch: () => {} });
    }, tariffs);
}

const quote = (page, set) => page.evaluate(async (values) => {
    Object.assign(window.calc, values);
    await window.calc.run();
    const c = window.calc;
    return c.problem ?? { total: c.quote.total, lines: [c.waterLine(), ...(c.quote.water_bands ?? []).map((b) => c.bandLine(b))], levies: c.quote.levies.map((l) => l.amount), discount: c.quote.early_discount, topUp: c.quote.minimum_top_up };
}, set);

test('quotes a stepped bill with a levy, line by line, and the discount on offer', async ({ page }) => {
    await harness(page);
    // 15 m³: 380 + 375 + 620 + 700 = 2,075; levy 207.50; + 200 standing = 2,482.50; 2% = 41.50 off if paid in time.
    expect(await quote(page, { water: '15' })).toEqual({
        total: '2482.50', levies: ['207.50'], discount: '41.50', topUp: '0.00',
        lines: ['Water: 15 m³, band by band', '4 m³ (0 to 4 m³) × KES 95.00/m³', '3 m³ (4 to 7 m³) × KES 125.00/m³', '4 m³ (7 to 11 m³) × KES 155.00/m³', '4 m³ (11 to 16 m³) × KES 175.00/m³'],
    });
});

test('quotes from two readings, tops up to the minimum, and switches category', async ({ page }) => {
    await harness(page);
    // 0.5 m³ × 95 = 47.50 + 200 = 247.50, topped up to 300; levy 4.75 on the water only.
    expect(await quote(page, { from: 'readings', previous: '1230', current: '1230.5' })).toMatchObject({ total: '304.75', topUp: '52.50' });
    // Commercial: a flat 150 a m³, 500 standing: 20 m³ = 3,000 + 500.
    expect(await quote(page, { category: 'COMMERCIAL', from: 'water', water: '20' })).toMatchObject({ total: '3500.00', lines: ['Water: 20 m³ × KES 150.00/m³'], discount: null });
});

test('says what is wrong in words', async ({ page }) => {
    await harness(page);
    expect(await quote(page, { from: 'readings', previous: '20', current: '19' })).toBe('The current reading is lower than the previous one.');
    expect(await quote(page, { from: 'water', water: 'lots' })).toBe('Type the water used as a number, with at most four decimals.');
});
