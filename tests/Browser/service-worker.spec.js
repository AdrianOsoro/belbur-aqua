import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/*
 * public/sw.js in a real browser, against a faked site (no app server needed): the reading screen opens with no
 * signal once opened with signal, assets come from what was kept, other pages are never kept, and signing out
 * forgets the kept page. Service workers need a secure origin; http://localhost is one.
 */

const file = (path) => readFileSync(fileURLToPath(new URL(`../../public/${path}`, import.meta.url)));
const origin = 'http://localhost:8799';
const page = (marker) => `<!doctype html><html><head><script src="/build/assets/app-test.js"></script></head><body>${marker}
<script>navigator.serviceWorker.register('/sw.js', { scope: '/' });</script></body></html>`;

test.use({ serviceWorkers: 'allow' });

test('opens the reading screen with no signal once it was opened with signal, and nothing else', async ({ context }) => {
    let readingVersion = 1;
    // No signal: the faked site answers nothing (setOffline alone does not stop Playwright's routes).
    let offline = false;
    await context.route(`${origin}/**`, (route) => {
        if (offline) return route.abort('internetdisconnected');
        const path = new URL(route.request().url()).pathname;
        if (path === '/sw.js') return route.fulfill({ contentType: 'text/javascript', body: file('sw.js') });
        if (path === '/offline.html') return route.fulfill({ contentType: 'text/html', body: file('offline.html') });
        if (path === '/readings') return route.fulfill({ contentType: 'text/html', body: page(`READING SCREEN ${readingVersion}`) });
        if (path === '/dashboard') return route.fulfill({ status: 302, headers: { location: '/readings' } });
        if (path === '/admin/money') return route.fulfill({ contentType: 'text/html', body: page('ADMIN MONEY') });
        if (path === '/build/assets/app-test.js') return route.fulfill({ contentType: 'text/javascript', body: 'window.appLoaded = true;' });
        return route.fulfill({ status: 404 });
    });
    const tab = await context.newPage();

    // With signal: the worker installs and takes over; the next visits keep a copy.
    await tab.goto(`${origin}/readings`);
    await tab.evaluate(() => navigator.serviceWorker.ready);
    await tab.reload();
    await expect.poll(() => tab.evaluate(() => Boolean(navigator.serviceWorker.controller))).toBe(true);
    readingVersion = 2;
    await tab.goto(`${origin}/readings`);
    await expect(tab.locator('body')).toContainText('READING SCREEN 2');
    await tab.goto(`${origin}/admin/money`);
    await expect(tab.locator('body')).toContainText('ADMIN MONEY');

    // No signal: the reading screen is the kept copy (version 2, though the site would now say 3), with its
    // script; /dashboard leads there too.
    offline = true;
    readingVersion = 3;
    await context.setOffline(true);
    await tab.goto(`${origin}/readings`);
    await expect(tab.locator('body')).toContainText('READING SCREEN 2');
    expect(await tab.evaluate(() => window.appLoaded)).toBe(true);
    await tab.goto(`${origin}/dashboard`);
    await expect(tab.locator('body')).toContainText('READING SCREEN 2');

    // Never kept: the admin page is not there with no signal.
    await expect(tab.goto(`${origin}/admin/money`)).rejects.toThrow();

    // Signing out forgets the kept page: with no signal, the page that says what to do instead. (A new tab: this
    // one is on the browser's own error page now.)
    const next = await context.newPage();
    await next.goto(`${origin}/readings`);
    await expect(next.locator('body')).toContainText('READING SCREEN 2');
    await next.evaluate(() => navigator.serviceWorker.controller.postMessage({ type: 'forget' }));
    await expect.poll(async () => {
        try {
            await next.goto(`${origin}/readings`);
            return await next.locator('body').innerText();
        } catch (error) {
            return String(error).slice(0, 200);
        }
    }, { timeout: 5000 }).toContain('No signal');
});
