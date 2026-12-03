import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/*
 * Tariffs → Try a change (resources/js/tariff-simulator.js) in a real browser, with the shared rules as the app
 * ships them (resources/wasm/belbur-rules), against a faked data route: no database or app server needed.
 */

const source = (file) => readFileSync(fileURLToPath(new URL(`../../resources/${file}`, import.meta.url)));
const origin = 'http://tariff-harness.test';
const data = {
    tariff: { name: 'Domestic 2026', standing_fee: '50.00', brackets: [{ min: '0.0000', max: '13.9999', rate: '100.00' }, { min: '14.0000', max: null, rate: '150.00' }] },
    bills: [
        { period: '2026-09-01', previous: '0.0000', current: '10.0000', months: 1, charged: '1050.00', connection: 'CON-1', customer: 'Wanjiku' },
        { period: '2026-10-01', previous: '10.0000', current: '30.0000', months: 1, charged: '3050.00', connection: 'CON-1', customer: 'Wanjiku' },
        { period: '2026-10-01', previous: '5.0000', current: '9.0000', months: 1, charged: '450.00', connection: 'CON-2', customer: 'Otieno' },
    ],
};

async function harness(page) {
    await page.route(`${origin}/**`, async (route) => {
        const url = new URL(route.request().url());
        const files = {
            '/belbur-rules.js': ['text/javascript', source('wasm/belbur-rules/belbur-rules.js')],
            '/belbur_rules.wasm': ['application/wasm', source('wasm/belbur-rules/belbur_rules.wasm')],
            '/tariff-simulator.js': ['text/javascript', source('js/tariff-simulator.js')],
        };
        if (url.pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><script type="module">import { loadBelburRules } from "/belbur-rules.js"; window.belburRulesReady = loadBelburRules("/belbur_rules.wasm");</script><script type="module" src="/tariff-simulator.js"></script>' });
        }
        if (files[url.pathname]) {
            return route.fulfill({ contentType: files[url.pathname][0], body: files[url.pathname][1] });
        }
        if (url.pathname === '/data') {
            return route.fulfill({ json: data });
        }
        return route.fulfill({ status: 404 });
    });
    await page.goto(`${origin}/`);
    await page.waitForFunction(() => typeof window.belburTariffSimulator === 'function');
    await page.evaluate(async () => {
        window.sim = window.belburTariffSimulator({ category: 'DOMESTIC', categories: { DOMESTIC: 'Domestic' }, dataUrl: '/data' });
        Object.assign(window.sim, { $watch: () => {} });
        await window.sim.init();
    });
}

const outcome = (page) => page.evaluate(() => window.sim.outcome && {
    charged: window.sim.outcome.charged, proposed: window.sim.outcome.proposed, difference: window.sim.outcome.difference,
    counts: [window.sim.outcome.more, window.sim.outcome.less, window.sim.outcome.same], uncovered: window.sim.outcome.uncovered,
});

test('starts from the tariff in force, which changes nothing', async ({ page }) => {
    await harness(page);
    expect(await page.evaluate(() => [window.sim.tariffName, window.sim.bands, window.sim.standingFee])).toEqual([
        'Domestic 2026', [{ min: '0', max: '13.9999', rate: '100.00' }, { min: '14', max: '', rate: '150.00' }], '50.00',
    ]);
    expect(await outcome(page)).toEqual({ charged: '4550.00', proposed: '4550.00', difference: '0.00', counts: [0, 0, 3], uncovered: 0 });
});

test('shows what a change would do: a higher top band and a lower standing fee', async ({ page }) => {
    await harness(page);
    await page.evaluate(async () => {
        window.sim.bands[1].rate = '175.00';
        window.sim.standingFee = '40';
        await window.sim.run();
    });
    // The heavy user pays 20 m³ × 25 more less 10 standing fee; the others save 10 each.
    expect(await outcome(page)).toEqual({ charged: '4550.00', proposed: '5020.00', difference: '470.00', counts: [1, 2, 0], uncovered: 0 });
    expect(await page.evaluate(() => window.sim.outcome.biggest_increases.map((c) => [window.sim.bill(c.index).customer, c.difference]))).toEqual([['Wanjiku', '490.00']]);
});

test('says when bands leave a gap or a number cannot be read', async ({ page }) => {
    await harness(page);
    await page.evaluate(async () => { window.sim.bands[0].max = '7.9999'; await window.sim.run(); });
    expect((await outcome(page)).uncovered).toBe(1);
    await page.evaluate(async () => { window.sim.bands[0].rate = 'abc'; await window.sim.run(); });
    expect(await page.evaluate(() => window.sim.problem)).toBe('rate "abc" is not an amount');
});

test('tries a step-by-step tariff with a minimum charge, starting from whole-band with none', async ({ page }) => {
    await harness(page);
    expect(await page.evaluate(() => [window.sim.bandMode, window.sim.minimumCharge])).toEqual(['WHOLE', '']);
    await page.evaluate(async () => {
        window.sim.bandMode = 'STEPPED';
        window.sim.minimumCharge = '500';
        await window.sim.run();
    });
    // Step by step: 10 m³ at 100 = 1,000 + 50 (1,050, as before); 20 m³ = 14 × 100 + 6 × 150 = 2,300 + 50 = 2,350
    // (was 3,050 at the top band for all); 4 m³ = 400 + 50 = 450, topped up to the 500 minimum.
    expect(await outcome(page)).toEqual({ charged: '4550.00', proposed: '3900.00', difference: '-650.00', counts: [1, 1, 1], uncovered: 0 });
    // A step-by-step tariff must start at 0 m³.
    await page.evaluate(async () => { window.sim.bands[0].min = '1'; await window.sim.run(); });
    expect(await page.evaluate(() => window.sim.problem)).toBe("A step-by-step tariff's first band must start at 0 m³.");
});

test('tries levies on the water charge, starting from the tariff in force without any', async ({ page }) => {
    await harness(page);
    expect(await page.evaluate(() => window.sim.levies)).toEqual([]);
    await page.evaluate(async () => {
        window.sim.addLevy();
        window.sim.levies[0].name = 'Sewerage levy';
        window.sim.levies[0].percent = '10';
        window.sim.addLevy(); // a row still being typed is left out
        await window.sim.run();
    });
    // 10% of the water charges: 1,000 + 3,000 (20 m³ in the 150 band) + 400 = 4,400, so 440.00 more.
    expect(await outcome(page)).toEqual({ charged: '4550.00', proposed: '4990.00', difference: '440.00', counts: [3, 0, 0], uncovered: 0 });
    await page.evaluate(async () => { window.sim.levies[0].percent = '150'; await window.sim.run(); });
    expect(await page.evaluate(() => window.sim.problem)).toContain('at most 100%');
});
