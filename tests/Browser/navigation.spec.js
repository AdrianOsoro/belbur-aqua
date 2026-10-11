import { baseURL, rememberSessionCookies } from './environment.js';
import { expect, livewireUpdate, navigateSidebar, test, wireNavigate } from './helpers.js';

test('critical admin workspaces and customer account navigation keep the same Livewire document', async ({ page, fixtures }) => {
    await page.goto('/dashboard');
    await expect(page.getByRole('heading', { name: 'Business overview', exact: true })).toBeVisible();
    await navigateSidebar(page, 'Customers', '/admin/customers', 'Customers');
    await navigateSidebar(page, 'Customer accounts', '/admin/billing/accounts', 'Customer Accounts');

    await livewireUpdate(page, () => page.getByLabel('Search customer accounts', { exact: true }).fill(fixtures.customers.owing.number), { property: 'search' });
    await wireNavigate(
        page,
        page.locator('main a').filter({ hasText: fixtures.customers.owing.number }),
        `/admin/billing/accounts/${fixtures.customers.owing.id}`,
        fixtures.customers.owing.name,
    );
    await expect(page.locator('main')).toContainText('12,500.00');
    await expect(page.locator('main')).toContainText(`${fixtures.prefix}-owing`);
    await wireNavigate(page, page.locator('main').getByRole('link', { name: 'Customer Accounts', exact: true }), '/admin/billing/accounts', 'Customer Accounts');

    for (const [label, pathname, heading] of [
        ['Meter readings', '/readings', 'Record Meter Reading'],
        ['Reading corrections', '/admin/readings/corrections', 'Meter Reading Corrections'],
        ['Payments', '/admin/payments', 'Record Payment'],
        ['Service fees', '/admin/service-management/new-service-fees', 'New Service Fees'],
        ['Disconnect service', '/admin/service-management/disconnections', 'Disconnections'],
        ['Reconnect service', '/admin/service-management/reconnections', 'Reconnections'],
        ['Tariffs', '/admin/billing/tariffs', 'Tariffs'],
        ['Data health', '/admin/reports/data-health', 'Data Health'],
        ['Overview', '/dashboard', 'Business overview'],
        ['Customers', '/admin/customers', 'Customers'],
    ]) {
        await navigateSidebar(page, label, pathname, heading);
        await expect(page.locator('#ba-local-date')).not.toHaveText('');
    }
});

test('a guest is redirected away from the protected customer workspace', async ({ browser }) => {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    try {
        const page = await context.newPage();
        await page.goto(`${baseURL}/admin/customers`);
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('button', { name: 'Log in', exact: true })).toBeVisible();
    } finally {
        try {
            await rememberSessionCookies(context);
        } finally {
            await context.close();
        }
    }
});
