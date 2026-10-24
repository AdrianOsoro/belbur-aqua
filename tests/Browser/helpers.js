import { test as base, expect } from '@playwright/test';
import { baseURL, readFixtures, rememberSessionCookies } from './environment.js';

export { expect };

export const test = base.extend({
    fixtures: async ({}, use) => {
        await use(readFixtures());
    },
    page: async ({ page }, use, testInfo) => {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('response', response => {
            if (response.url().startsWith(`${baseURL}/`) && response.status() >= 500) {
                errors.push(`HTTP ${response.status()} ${response.url()}`);
            }
        });
        await page.addInitScript(() => {
            window.__browserTest = { documentId: crypto.randomUUID(), navigations: 0, detailsScrolls: 0 };
            document.addEventListener('livewire:navigated', () => window.__browserTest.navigations++);
            const original = Element.prototype.scrollIntoView;
            Element.prototype.scrollIntoView = function (...arguments_) {
                if (this.id === 'customer-details') {
                    window.__browserTest.detailsScrolls++;
                }

                // Observe the real native operation; do not replace scrolling with a stub.
                return original.apply(this, arguments_);
            };
        });
        try {
            await use(page);
        } finally {
            await rememberSessionCookies(page.context());
        }
        if (errors.length) {
            await testInfo.attach('browser-errors', { body: errors.join('\n'), contentType: 'text/plain' });
        }
        expect(errors, 'No browser exceptions or application HTTP 5xx responses').toEqual([]);
    },
});

export function isLivewireRequest(request, { property, method }) {
    if (request.method() !== 'POST') {
        return false;
    }
    try {
        return request.postDataJSON()?.components?.some(component =>
            (property && Object.hasOwn(component.updates ?? {}, property))
            || (method && component.calls?.some(call => call.method === method)),
        ) ?? false;
    } catch {
        return false;
    }
}

export async function livewireUpdate(page, action, selector) {
    const responsePromise = page.waitForResponse(response => isLivewireRequest(response.request(), selector));
    // A failed action must not leave an unhandled waiter rejection during teardown.
    responsePromise.catch(() => {});
    await action();
    const response = await responsePromise;
    expect(response.status(), 'The real Livewire update must succeed').toBe(200);
    expect(await response.finished(), 'The Livewire response body must finish successfully').toBeNull();

    return response;
}

export async function expectContentHeading(scope, name) {
    // Flux headings without a level render as divs, not accessible heading roles.
    const heading = scope.locator('[data-flux-heading]')
        .and(scope.getByText(name, { exact: true }))
        .or(scope.getByRole('heading', { name, exact: true }));
    await expect(heading).toHaveCount(1);
    await expect(heading).toBeVisible();
}

export async function wireNavigate(page, link, pathname, heading) {
    await expect(link).toHaveCount(1);

    const before = await page.evaluate(() => ({ ...window.__browserTest }));
    const renderedLink = await link.evaluate(element => element.outerHTML);

    expect(
        await link.getAttribute('wire:navigate'),
        `Expected wire:navigate on this rendered link:\n${renderedLink}`
    ).not.toBeNull();

    await link.click();
    await expect(page).toHaveURL(`${baseURL}${pathname}`);
    await expectContentHeading(page.locator('main'), heading);

    await expect.poll(() =>
        page.evaluate(() => window.__browserTest.navigations)
    ).toBeGreaterThan(before.navigations);

    expect(
        await page.evaluate(() => window.__browserTest.documentId),
        'wire:navigate must not perform a full document reload'
    ).toBe(before.documentId);
}

export async function navigateSidebar(page, label, pathname, heading) {
    const sidebar = page.locator('aside.ba-sidebar');
    if (['Service fees', 'Disconnect service', 'Reconnect service'].includes(label)) {
        const directory = sidebar.locator('details.ba-nav-subdirectory');
        if (await directory.getAttribute('open') === null) {
            await directory.locator(':scope > summary').click();
        }
    }
    await wireNavigate(page, sidebar.getByRole('link', { name: label, exact: true }), pathname, heading);
}

export function customerRows(page) {
    return page.locator('main table.ba-table > tbody > tr');
}

export async function assertManageScroll(page, customer) {
    const manage = customerRows(page).filter({ hasText: customer.number }).getByRole('button', { name: 'Manage →', exact: true });
    await expect(manage).toHaveCount(1);
    await manage.scrollIntoViewIfNeeded();
    const before = await page.evaluate(() => ({
        calls: window.__browserTest.detailsScrolls,
        scroll: Math.max(window.scrollY, document.querySelector('.ba-main')?.scrollTop ?? 0, document.querySelector('.ba-workspace')?.scrollTop ?? 0),
        detailsTop: document.querySelector('#customer-details')?.getBoundingClientRect().top ?? null,
    }));
    expect(before.scroll, 'Manage must start from a genuinely scrolled directory').toBeGreaterThan(100);
    if (before.detailsTop !== null) {
        expect(before.detailsTop, 'Existing details must start outside the viewport').toBeLessThan(0);
    }

    await livewireUpdate(page, () => manage.click(), { method: 'selectCustomer' });
    const details = page.locator('#customer-details');
    await expectContentHeading(details, customer.name);
    await expect(details).toBeInViewport({ ratio: 0.1 });
    await expect.poll(() => details.evaluate(element => Math.abs(element.getBoundingClientRect().top))).toBeLessThan(80);
    expect(await page.evaluate(() => window.__browserTest.detailsScrolls), 'Each Manage action must scroll once, without lost or duplicated listeners').toBe(before.calls + 1);
}
