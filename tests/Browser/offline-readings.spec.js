import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/*
 * The phone's side of offline readings (resources/js/offline-readings.js), in a real browser with IndexedDB,
 * against a faked server: no database or app server needed. The server's side is OfflineReadingsTest.php.
 *
 * The component is driven directly (as Alpine calls it), on a bare page served from the app's origin so
 * IndexedDB works. Each test gets a fresh browser context, so a fresh IndexedDB.
 */

const source = (file) => readFileSync(fileURLToPath(new URL(`../../resources/${file}`, import.meta.url)));
const moduleSource = source('js/offline-readings.js');
// The shared rules exactly as the app ships them (resources/wasm/belbur-rules): the real WebAssembly.
const rulesLoader = source('wasm/belbur-rules/belbur-rules.js');
const rulesWasm = source('wasm/belbur-rules/belbur_rules.wasm');
const origin = 'http://offline-harness.test';
const meters = [
    { connection_id: 11, installation_id: 21, connection_number: 'CON-11', customer_name: 'Wanjiku', customer_number: '10011', meter_number: 'M-11', zone: 'A', address: null, previous_reading: '20.0000', usual_use: '10.0000', months: 1, reread: false, missed_reason: null },
    { connection_id: 12, installation_id: 22, connection_number: 'CON-12', customer_name: 'Otieno', customer_number: '10012', meter_number: 'M-12', zone: 'A', address: null, previous_reading: '5.0000', usual_use: null, months: 2, reread: false, missed_reason: null },
];

async function harness(page, answers = [], { rules = true, extraMeters = [] } = {}) {
    const sent = [];
    await page.route(`${origin}/**`, async (route) => {
        const url = new URL(route.request().url());
        if (url.pathname === '/') {
            const loadRules = rules
                ? '<script type="module">import { loadBelburRules } from "/belbur-rules.js"; window.belburRulesReady = loadBelburRules("/belbur_rules.wasm");</script>'
                : '<script>window.belburRulesReady = Promise.resolve(null);</script>';
            return route.fulfill({ contentType: 'text/html', body: `<!doctype html><script>window.belburShrinkPhoto = async (f) => f;</script>${loadRules}<script type="module" src="/offline-readings.js"></script>` });
        }
        if (url.pathname === '/belbur-rules.js') {
            return route.fulfill({ contentType: 'text/javascript', body: rulesLoader });
        }
        if (url.pathname === '/belbur_rules.wasm') {
            return route.fulfill({ contentType: 'application/wasm', body: rulesWasm });
        }
        if (url.pathname === '/offline-readings.js') {
            return route.fulfill({ contentType: 'text/javascript', body: moduleSource });
        }
        if (url.pathname === '/readings/offline/round') {
            return route.fulfill({ json: { round: '2026-10-01', round_label: 'October 2026', generated_at: '2026-11-12T09:00:00+03:00', meters: [...meters, ...extraMeters] } });
        }
        if (url.pathname === '/readings/offline' && route.request().method() === 'POST') {
            sent.push({ body: route.request().postData() ?? '', csrf: route.request().headers()['x-csrf-token'] });
            const answer = answers.shift() ?? { status: 200, json: { status: 'SAVED', message: 'Saved.' } };
            return answer === 'abort' ? route.abort('internetdisconnected') : route.fulfill(answer);
        }
        return route.fulfill({ status: 404 });
    });
    await page.goto(`${origin}/`);
    await page.waitForFunction(() => typeof window.belburOfflineReadings === 'function');
    await page.evaluate(async () => {
        window.offline = window.belburOfflineReadings({ user: 7, csrf: 'token-1', roundUrl: '/readings/offline/round', storeUrl: '/readings/offline' });
        Object.assign(window.offline, { $nextTick: (fn) => fn?.(), $root: document });
        await window.offline.init();
        // init() fetches the round without waiting for it: wait until it is kept.
        for (let i = 0; i < 50 && !window.offline.round; i++) await new Promise((r) => setTimeout(r, 20));
    });
    return sent;
}

const keep = (page, connectionId, reading, checked = false) => page.evaluate(async ([id, value, tick]) => {
    const o = window.offline;
    o.choose(o.round.meters.find((m) => m.connection_id === id));
    o.reading = value;
    await o.keep();
    if (tick) { // the box is only there once it has asked
        o.checked = true;
        await o.keep();
    }
    return { problem: o.problem, highUse: o.highUse, queued: o.queue.length };
}, [connectionId, reading, checked]);

test('asks about a reading far above usual use with the server\'s own words (the shared rules, as WebAssembly), and refuses an impossible one', async ({ page }) => {
    await harness(page);
    // 60 m³ on a meter that uses 10 a month: the same sentence ConsumptionCheck gives on the server.
    expect((await keep(page, 11, '80')).highUse).toBe('That is 60.00 m³ since the previous reading (20.00), more than three times the usual 10.00 m³. Check the dial. If the number is right, tick "I have checked the reading" and save again.');
    // No usual use yet, a bill for two months: the 60 m³ ceiling.
    expect((await keep(page, 12, '70')).highUse).toBe('That is 65.00 m³ since the previous reading (5.00), more than the 60 m³ expected of a meter with no usual use yet. Check the dial and the starting reading. If the number is right, tick "I have checked the reading" and save again.');
    // At the boundary: three times usual use is fine, a little more is asked about (35 > 3 × 10; 30 is not).
    expect((await keep(page, 11, '55')).highUse).toContain('That is 35.00 m³');
    expect((await keep(page, 12, '9.9999')).highUse).toBeNull(); // under 5 m³ is never worth stopping for
    expect((await keep(page, 11, '19')).problem).toBe('That is lower than the previous reading (20). Check the dial.');
    expect((await keep(page, 11, '12.34567')).problem).toBe('Type the reading as a number, with at most four decimals.');
    expect((await keep(page, 11, '50')).highUse).toBeNull(); // exactly three times: kept
    // Ticked for 70, then changed to 700: asked again, not kept.
    const changed = await page.evaluate(async () => {
        const o = window.offline;
        o.choose(o.round.meters.find((m) => m.connection_id === 12));
        o.reading = '70';
        await o.keep();
        o.checked = true;
        o.reading = '700';
        await o.keep();
        return { highUse: o.highUse, checked: o.checked, queued: o.queue.length };
    });
    expect(changed.highUse).toContain('That is 695.00 m³');
    expect([changed.checked, changed.queued]).toEqual([false, 2]);
    expect((await keep(page, 12, '70', true)).queued).toBe(3);
});

test('keeps readings on the phone with no signal and sends them, once, when it is back', async ({ page, context }) => {
    const sent = await harness(page, [
        { status: 200, json: { status: 'SAVED', message: 'Saved.' } },
        { status: 200, json: { status: 'HELD', message: 'The office will check this reading: far above usual use.' } },
    ]);
    await context.setOffline(true);
    await keep(page, 11, '28.5');
    await keep(page, 12, '9');
    expect(sent).toHaveLength(0);

    // The phone is switched off and on: the readings are still there, and so is the round.
    await context.setOffline(false);
    await page.route(`${origin}/readings/offline`, (route) => route.abort('internetdisconnected'));
    await page.reload();
    const kept = await page.evaluate(async () => {
        const o = window.belburOfflineReadings({ user: 7, csrf: 'token-1', roundUrl: '/readings/offline/round', storeUrl: '/readings/offline' });
        await o.load();
        return { queue: o.queue.map((i) => [i.connection_id, i.reading, i.status]), round: o.round?.meters.length, toRead: o.stillToRead.length };
    });
    expect(kept).toEqual({ queue: [[11, '28.5', 'waiting'], [12, '9', 'waiting']], round: 2, toRead: 0 });
    await page.unroute(`${origin}/readings/offline`);

    // Signal again: each is sent once, oldest first, with the time it was taken and the phone's id.
    await page.evaluate(async () => {
        window.offline = window.belburOfflineReadings({ user: 7, csrf: 'token-1', roundUrl: '/readings/offline/round', storeUrl: '/readings/offline' });
        await window.offline.load();
        await window.offline.sync();
    });
    expect(sent).toHaveLength(2);
    expect(sent[0].csrf).toBe('token-1');
    expect(sent[0].body).toContain('name="reading"\r\n\r\n28.5');
    expect(sent[0].body).toMatch(/name="read_at"\r\n\r\n\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d/);
    expect(sent[0].body).toMatch(/name="uuid"\r\n\r\n[0-9a-f-]{36}/);
    const statuses = await page.evaluate(() => window.offline.queue.map((i) => [i.status, i.message]));
    expect(statuses).toEqual([['saved', 'Saved.'], ['held', 'The office will check this reading: far above usual use.']]);

    // Nothing left to send: sending again sends nothing.
    await page.evaluate(() => window.offline.sync());
    expect(sent).toHaveLength(2);
});

test('stops at the first lost connection or expired sign-in, and keeps a refused reading with the reason', async ({ page }) => {
    const sent = await harness(page, [
        'abort',
        { status: 419, json: { message: 'Page expired' } },
        { status: 422, json: { errors: { uuid: ['This phone sent a different reading under the same id. Nothing was saved.'] } } },
        { status: 200, json: { status: 'SAVED', message: 'Saved.' } },
    ]);
    await page.evaluate(() => { window.offline.sync = async () => {}; }); // keep() would send at once: hold it
    await keep(page, 11, '28.5');
    await keep(page, 12, '9');
    // Each attempt as a page opened afresh would make it, from what IndexedDB kept.
    const sync = () => page.evaluate(async () => {
        const fresh = window.belburOfflineReadings({ user: 7, csrf: 'token-1', roundUrl: '/readings/offline/round', storeUrl: '/readings/offline' });
        await fresh.load();
        await fresh.sync();
        return { states: fresh.queue.map((i) => i.status), signIn: fresh.signInNeeded, message: fresh.queue[0].message };
    });

    expect(await sync()).toMatchObject({ states: ['waiting', 'waiting'], signIn: false }); // lost connection: stops
    expect(await sync()).toMatchObject({ states: ['waiting', 'waiting'], signIn: true });  // sign in again: stops
    expect(await sync()).toEqual({ states: ['refused', 'saved'], signIn: false, message: 'This phone sent a different reading under the same id. Nothing was saved.' });
    expect(sent).toHaveLength(4);
});

test('keeps each user\'s readings apart on a shared phone', async ({ page }) => {
    await harness(page);
    await page.evaluate(() => { window.offline.sync = async () => {}; });
    await keep(page, 11, '28.5');
    const other = await page.evaluate(async () => {
        const o = window.belburOfflineReadings({ user: 8, csrf: 'token-2', roundUrl: '/readings/offline/round', storeUrl: '/readings/offline' });
        await o.load();
        return { queue: o.queue.length, round: o.round };
    });
    expect(other).toEqual({ queue: 0, round: null });
});

test('keeps a reading the phone could not check, saying the office checks it if it looks high', async ({ page }) => {
    await harness(page, [], { rules: false });
    await page.evaluate(() => { window.offline.sync = async () => {}; });
    expect(await keep(page, 11, '80')).toEqual({ problem: null, highUse: null, queued: 1 });
    expect(await page.evaluate(() => window.offline.savedNote)).toContain('The phone could not check it, so the office checks it if it looks high.');
    // Not ticked: the server asks the question itself and holds a high reading for the office.
    expect(await page.evaluate(() => window.offline.queue[0].confirmed_high_use)).toBe(false);
});

test('asks "did you mean …?" when two digits look swapped, and keeps what the agent chooses (the shared rules)', async ({ page }) => {
    // A meter last read at 1230 that uses about 15 m³ a month.
    const sent = await harness(page, [], { extraMeters: [{ connection_id: 13, installation_id: 23, connection_number: 'CON-13', customer_name: 'Akinyi', customer_number: '10013', meter_number: 'M-13', zone: 'A', address: null, previous_reading: '1230.0000', usual_use: '15.0000', months: 1, reread: false, missed_reason: null }] });

    // 1425 typed: asked, and nothing is kept until the agent answers.
    const asked = await keep(page, 13, '1425');
    expect(asked.queued).toBe(0);
    expect(await page.evaluate(() => window.offline.likelySwap)).toEqual({
        reading: '1245',
        message: "Did you mean 1245? 1425 would be 195 m³ since the last reading; 1245 would be 15 m³, close to this meter's usual 15 m³ a month. Check the dial.",
    });

    // "Use 1245": kept as 1245, and the phone says it asked.
    await page.evaluate(() => window.offline.useSwap());
    await expect.poll(() => page.evaluate(() => window.offline.queue.length)).toBe(1);
    expect(await page.evaluate(() => window.offline.queue[0].reading)).toBe('1245');
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0].body).toContain('name="swap_typed"\r\n\r\n1425');
    expect(sent[0].body).toContain('name="swap_suggested"\r\n\r\n1245');

    // "The dial says 2145" (2145 → 1245, the first two swapped): their own figure, after the high-use question it still needs.
    await keep(page, 13, '2145');
    expect(await page.evaluate(() => window.offline.likelySwap?.reading)).toBe('1245');
    await page.evaluate(() => window.offline.keepTyped());
    expect(await page.evaluate(() => [window.offline.highUse !== null, window.offline.queue.length])).toEqual([true, 1]);
    await page.evaluate(async () => { window.offline.checked = true; await window.offline.keep(); });
    await expect.poll(() => page.evaluate(() => window.offline.queue.length)).toBe(2);
    expect(await page.evaluate(() => window.offline.queue[1].reading)).toBe('2145');
    expect(await page.evaluate(() => window.offline.queue[1].swap_typed)).toBe('2145');

    // An ordinary reading asks nothing and sends nothing about it.
    const ordinary = await keep(page, 13, '1246');
    expect([ordinary.problem, ordinary.highUse, await page.evaluate(() => window.offline.likelySwap)]).toEqual([null, null, null]);
    await expect.poll(() => sent.length).toBe(3);
    expect(sent[2].body).toContain('name="reading"\r\n\r\n1246');
    expect(sent[2].body).not.toContain('swap_typed');
});
