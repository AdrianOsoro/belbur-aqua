import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/*
 * The public receipt check (/verify; resources/js/receipt-verify-page.js) in a real browser, with the checker as
 * the app ships it (resources/wasm/receipt-verify) and codes signed by the app's PHP (tests/Fixtures/
 * receipt-signatures.json; ReceiptSignatureTest checks PHP still signs exactly those). A harness page with the
 * page's markup: no database or app server needed.
 */

const file = (path) => readFileSync(fileURLToPath(new URL(`../../${path}`, import.meta.url)));
const fixture = JSON.parse(file('tests/Fixtures/receipt-signatures.json'));
const origin = 'http://receipt-harness.test';
const [mpesa, cash] = fixture.receipts;
const fragment = (link) => link.slice(link.indexOf('#'));

async function harness(page, { keys = [fixture.public_key], wasm = true } = {}) {
    const requests = [];
    page.on('request', (request) => requests.push(request.url()));
    await page.route(`${origin}/**`, async (route) => {
        const url = new URL(route.request().url());
        const files = {
            '/receipt-verify.js': ['text/javascript', file('resources/wasm/receipt-verify/receipt-verify.js')],
            '/receipt-verify-page.js': ['text/javascript', file('resources/js/receipt-verify-page.js')],
            ...(wasm ? { '/receipt_verify.wasm': ['application/wasm', file('resources/wasm/receipt-verify/receipt_verify.wasm')] } : {}),
        };
        if (url.pathname === '/verify') {
            const attribute = JSON.stringify(keys).replaceAll('"', '&quot;');
            return route.fulfill({
                contentType: 'text/html',
                body: `<!doctype html><div id="receipt-check" data-keys="${attribute}">`
                    + '<div class="card verdict" data-verdict role="status" hidden></div>'
                    + '<form data-form><textarea id="receipt-code" name="code"></textarea><button type="submit">Check</button></form></div>'
                    + '<script type="module">import { loadReceiptVerify } from "/receipt-verify.js"; import { startReceiptCheck } from "/receipt-verify-page.js";'
                    + 'const ready = loadReceiptVerify("/receipt_verify.wasm").catch(() => null);'
                    + 'window.receiptCheck = startReceiptCheck(document.getElementById("receipt-check"), ready);</script>',
            });
        }
        if (files[url.pathname]) {
            return route.fulfill({ contentType: files[url.pathname][0], body: files[url.pathname][1] });
        }
        return route.fulfill({ status: 404 });
    });
    return requests;
}

const open = async (page, hash = '') => {
    // A fresh load each time (going to the same page with another "#" alone would not reload it).
    await page.goto('about:blank');
    await page.goto(`${origin}/verify${hash}`);
    await page.waitForFunction(() => window.receiptCheck);
    await page.evaluate(() => window.receiptCheck.ready);
};
const verdict = (page) => page.locator('[data-verdict]');

test('a receipt signed by the app opens as genuine, with its facts, and nothing about it reaches the server', async ({ page }) => {
    const requests = await harness(page);
    await open(page, fragment(cash.link));

    await expect(verdict(page)).toHaveAttribute('data-status', 'genuine');
    await expect(verdict(page).locator('h2')).toHaveText('Genuine receipt');
    await expect(verdict(page).locator('p')).toHaveText('Genuine receipt: KES 1,500.00 paid 3 Dec 2026 (cash), receipt R-00001 for customer 10234.');
    await expect(verdict(page).locator('dd')).toHaveText(['R-00001', 'KES 1,500.00', '3 Dec 2026', '10234', 'cash', 'iplRyzIx']);
    // The facts live after "#", which is never sent: no request carried them.
    expect(requests.filter((url) => url.includes('R-00001') || url.includes('1500.00'))).toEqual([]);
});

test('a changed amount, date or number shows as NOT genuine', async ({ page }) => {
    await harness(page);
    for (const [from, to, shown] of [
        ['~3728.75~', '~8728.75~', 'KES 8,728.75'], ['~2026-10-10~', '~2026-11-10~', '10 Nov 2026'],
        ['~R-01838~', '~R-01938~', 'receipt R-01938'], ['~13672~', '~13673~', 'customer 13673'],
    ]) {
        await open(page, fragment(mpesa.link.replace(from, to)));
        await expect(verdict(page)).toHaveAttribute('data-status', 'altered');
        await expect(verdict(page).locator('h2')).toHaveText('NOT genuine');
        // What the edited code claims, and that Belbur did not sign it.
        await expect(verdict(page).locator('p')).toContainText(shown);
        await expect(verdict(page).locator('p')).toContainText("Belbur Aqua's signature does not match those details");
        await expect(verdict(page).locator('dt').first()).toHaveText('Receipt (as the code says)');
    }
    // A link that changes only after the "#" while the page is open is checked again.
    await page.evaluate((hash) => { location.hash = hash; }, fragment(mpesa.link));
    await expect(verdict(page)).toHaveAttribute('data-status', 'genuine');
    for (const [from, to] of [['~3728.75~', '~8728.75~']]) {
        await page.evaluate((hash) => { location.hash = hash; }, fragment(mpesa.link.replace(from, to)));
        await expect(verdict(page)).toHaveAttribute('data-status', 'altered');
        await expect(verdict(page).locator('dd').nth(1)).toHaveText('KES 8,728.75');
    }
});

test('works offline once loaded: a pasted link is checked with no connection', async ({ page }) => {
    const requests = await harness(page);
    await open(page);
    await expect(verdict(page)).toBeHidden();
    const before = requests.length;
    await page.context().setOffline(true);

    await page.locator('#receipt-code').fill(mpesa.link);
    await page.getByRole('button', { name: 'Check' }).click();
    await expect(verdict(page)).toHaveAttribute('data-status', 'genuine');
    await expect(verdict(page).locator('p')).toHaveText('Genuine receipt: KES 3,728.75 paid 10 Oct 2026 (M-Pesa), receipt R-01838 for customer 13672.');

    await page.locator('#receipt-code').fill(mpesa.link.replace('~2026-10-10~', '~2026-10-01~'));
    await page.getByRole('button', { name: 'Check' }).click();
    await expect(verdict(page)).toHaveAttribute('data-status', 'altered');
    expect(requests.length).toBe(before);
});

test('a code signed with a key this site does not list cannot be confirmed', async ({ page }) => {
    await harness(page, { keys: ['WGZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmZmY'] });
    await open(page, fragment(cash.link));
    await expect(verdict(page)).toHaveAttribute('data-status', 'unknown_key');
    await expect(verdict(page).locator('h2')).toHaveText('Cannot confirm');
});

test('anything else in the link is shown as text, never run', async ({ page }) => {
    await harness(page);
    const hostile = '#1~iplRyzIx~<img src=x onerror="window.pwned=1">~1.00~2026-12-03~1~CASH~AAAA';
    await open(page, hostile);
    await expect(verdict(page)).toHaveAttribute('data-status', 'unreadable');
    await expect(verdict(page).locator('h2')).toHaveText('Not a receipt code');
    expect(await page.locator('img').count()).toBe(0);
    expect(await page.evaluate(() => window.pwned)).toBeUndefined();
});

test('says so when the checker could not load', async ({ page }) => {
    await harness(page, { wasm: false });
    await open(page, fragment(cash.link));
    await expect(verdict(page)).toHaveAttribute('data-status', 'broken');
    await expect(verdict(page).locator('h2')).toHaveText('The checker could not load');
});
