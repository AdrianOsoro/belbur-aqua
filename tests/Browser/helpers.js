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
            window.__browserTest = { documentId: crypto.randomUUID(), navigations: 0 };
            document.addEventListener('livewire:navigated', () => window.__browserTest.navigations++);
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

    // wire:navigate, or a modifier of it such as wire:navigate.hover (the menu loads a page while the pointer rests on it).
    expect(
        await link.evaluate(element => element.getAttributeNames().some(name => name === 'wire:navigate' || name.startsWith('wire:navigate.'))),
        `Expected wire:navigate on this rendered link:\n${renderedLink}`
    ).toBe(true);

    await link.click();
    await expect(page).toHaveURL(`${baseURL}${pathname}`);
    // The overview's heading is in the page header, beside its buttons; every other page's is in main.
    await expectContentHeading(page.locator(heading === 'Overview' ? '.ba-header' : 'main'), heading);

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
    const link = sidebar.getByRole('link', { name: label, exact: true });
    // Rarely used groups are folded; open the group the way an administrator would.
    const folded = sidebar.locator('details.ba-navgroup:not([open])', { has: page.getByRole('link', { name: label, exact: true, includeHidden: true }) });
    if (await folded.count()) {
        await folded.locator('summary').click();
    }
    await wireNavigate(page, link, pathname, heading);
}

export function customerRows(page) {
    return page.locator('main table.ba-table > tbody > tr');
}

export async function openCustomerFromList(page, customer) {
    // A row opens the customer's own page with wire:navigate, carrying the list's filters for Previous / Next.
    const link = customerRows(page).filter({ hasText: customer.number }).getByRole('link', { name: customer.name, exact: true });
    await expect(link).toHaveCount(1);
    expect(await link.getAttribute('wire:navigate')).not.toBeNull();
    const before = await page.evaluate(() => ({ ...window.__browserTest }));

    await link.click();
    await expect(page).toHaveURL(new RegExp(`/admin/customers/${customer.id}(\\?|$)`));
    await expectContentHeading(page.locator('main'), customer.name);
    await expect.poll(() => page.evaluate(() => window.__browserTest.navigations)).toBeGreaterThan(before.navigations);
    expect(await page.evaluate(() => window.__browserTest.documentId), 'wire:navigate must not perform a full document reload').toBe(before.documentId);
}
