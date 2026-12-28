import { baseURL, rememberSessionCookies } from './environment.js';
import { expect, livewireUpdate, navigateSidebar, test, wireNavigate } from './helpers.js';

test('critical admin workspaces and customer account navigation keep the same Livewire document', async ({ page, fixtures }) => {
    await page.goto('/dashboard');
    await expect(page.getByRole('heading', { name: 'Overview', exact: true })).toBeVisible();
    await navigateSidebar(page, 'Customers', '/admin/customers', 'Customers');

    await livewireUpdate(page, () => page.getByLabel('Search customers', { exact: true }).fill(fixtures.customers.owing.number), { property: 'search' });
    await wireNavigate(
        page,
        page.locator('main table a').filter({ hasText: fixtures.customers.owing.name }),
        `/admin/customers/${fixtures.customers.owing.id}?list%5Bsearch%5D=${encodeURIComponent(fixtures.customers.owing.number)}`,
        fixtures.customers.owing.name,
    );
    await expect(page.locator('main')).toContainText('12,500.00');
    // The tabs load when first opened: the opening balance's reference is on the Statement tab.
    await page.getByRole('tab', { name: 'Statement', exact: true }).click();
    // Each part of a tab loads as it scrolls into view: scroll down to the statement table.
    await page.locator('#panel-statement').hover();
    await page.mouse.wheel(0, 1500);
    await expect(page.locator('#panel-statement')).toContainText(`${fixtures.prefix}-owing`);
    await wireNavigate(page, page.locator('main').getByRole('link', { name: 'Customers', exact: true }),
        `/admin/customers?search=${encodeURIComponent(fixtures.customers.owing.number)}`, 'Customers');

    for (const [label, pathname, heading] of [
        ['Record reading', '/readings', 'Record meter reading'],
        ['Billing run', '/admin/billing/run', 'Billing run'],
        ['Payments', '/admin/payments', 'Record payment'],
        ['New connections', '/admin/service-management/new-service-fees', 'New connections'],
        ['Collections', '/admin/service-management/disconnections', 'Disconnections'],
        ['Jobs', '/admin/jobs', 'Jobs'],
        ['Water network', '/admin/service-management/interruptions', 'Interruptions'],
        ['Settings', '/admin/settings', 'Settings'],
        ['Tariffs', '/admin/billing/tariffs', 'Tariffs'],
        ['Data health', '/admin/reports/data-health', 'Data health'],
        ['Financial reports', '/admin/reports/finance', 'Financial reports'],
        ['Messages', '/admin/messages', 'Messages'],
        ['Staff', '/admin/staff', 'Staff'],
        ['Activity log', '/admin/activity', 'Activity log'],
        ['Overview', '/dashboard', 'Overview'],
        ['Customers', '/admin/customers', 'Customers'],
    ]) {
        await navigateSidebar(page, label, pathname, heading);
        // The overview has the date under its own heading.
        await expect(page.locator(label === 'Overview' ? '.ba-header p' : '#ba-local-date')).not.toHaveText('');
    }
});

test('a guest is redirected away from the protected customer workspace', async ({ browser }) => {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    try {
        const page = await context.newPage();
        await page.goto(`${baseURL}/admin/customers`);
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
    } finally {
        try {
            await rememberSessionCookies(context);
        } finally {
            await context.close();
        }
    }
});
