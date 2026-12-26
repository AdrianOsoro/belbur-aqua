import { expect, test } from '@playwright/test';

// Staff read meters and take payments on phones: every page fits a small one, without scrolling sideways.
test.use({ viewport: { width: 360, height: 740 } });

// Used on phones or opened from other pages, so not all in the menu.
const pages = [
    '/dashboard', '/admin/jobs', '/admin/customers', '/admin/meters',
    '/admin/billing/tariffs/try',
    '/admin/customers/cutover',
    '/admin/expenses',
    '/admin/messages/bill-texts',
    '/admin/messages/new',
    '/admin/meters/replace-first',
    '/admin/payments',
    '/admin/payments/mpesa',
    '/admin/payments/mpesa/check',
    '/admin/plant',
    '/admin/readings/corrections',
    '/admin/readings/offline',
    '/readings',
    '/readings/source',
];

test('every page in the menu fits a small phone', async ({ page }) => {
    test.setTimeout(150_000);
    const errors = [];
    let current = '';
    page.on('pageerror', (error) => errors.push(`${current}: ${error.message}`));
    await page.goto('/dashboard');
    const links = await page.locator('a[href]').evaluateAll((anchors) => anchors.map((a) => new URL(a.href))
        .filter((url) => url.origin === location.origin && /^\/(admin|readings|dashboard)/.test(url.pathname) && !/(print|pdf|export|download)/.test(url.pathname))
        .map((url) => url.pathname));
    await page.goto('/admin/customers');
    const customer = await page.locator('main a[href*="/admin/customers/"]').first().getAttribute('href');
    const paths = [...new Set([...pages, ...links, new URL(customer, page.url()).pathname])];
    expect(paths.length).toBeGreaterThan(20);

    const wide = [];
    for (const path of paths) {
        current = path;
        const response = await page.goto(path);
        if (response === null || response.status() !== 200) {
            wide.push(`${path}: status ${response?.status()}`);
            continue;
        }
        await page.waitForLoadState('load');
        const over = await page.evaluate(() => {
            const width = document.documentElement.clientWidth;
            if (document.documentElement.scrollWidth <= width + 1) return null;
            const widest = [...document.querySelectorAll('main *')].filter((el) => el.getBoundingClientRect().right > width + 1)
                .slice(0, 3).map((el) => `${el.tagName.toLowerCase()} "${(el.textContent ?? '').trim().slice(0, 40)}"`);
            return `${document.documentElement.scrollWidth}px wide: ${widest.join(', ')}`;
        });
        if (over !== null) wide.push(`${path}: ${over}`);
    }
    expect(wide).toEqual([]);
    expect(errors).toEqual([]);
});
