import { customerRows, expect, expectContentHeading, livewireUpdate, navigateSidebar, openCustomerFromList, test, wireNavigate } from './helpers.js';

async function changeFilter(page, label, property, value) {
    await livewireUpdate(page, () => page.getByLabel(label, { exact: true }).selectOption(value), { property });
    await expect(page.getByLabel(label, { exact: true })).toHaveValue(value);
}

for (const entry of ['fresh load', 'wire:navigate away and back']) {
    test(`customer list filters, opens a customer and returns to the same list on ${entry}`, async ({ page, fixtures }) => {
        await page.goto('/admin/customers');
        await expectContentHeading(page.locator('main'), 'Customers');
        if (entry !== 'fresh load') {
            await navigateSidebar(page, 'Payments', '/admin/payments', 'Record payment');
            await navigateSidebar(page, 'Customers', '/admin/customers', 'Customers');
        }

        await livewireUpdate(page, () => page.getByLabel('Search customers', { exact: true }).fill(fixtures.prefix), { property: 'search' });
        await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

        for (let update = 0; update < 2; update++) {
            for (const [status, key] of [['ACTIVE', 'owing'], ['DISCONNECTED', 'credit']]) {
                await changeFilter(page, 'Water supply', 'connectionFilter', status);
                await expect(customerRows(page)).toHaveCount(1);
                await expect(customerRows(page).first()).toContainText(fixtures.customers[key].number);
            }
            await changeFilter(page, 'Water supply', 'connectionFilter', 'PENDING');
            await expect(customerRows(page)).toHaveCount(2);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.clear.number })).toHaveCount(1);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.fee.number })).toHaveCount(1);
            await changeFilter(page, 'Water supply', 'connectionFilter', 'ALL');
            await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

            // Owing includes the unpaid new-service fee, which is part of the account balance.
            await changeFilter(page, 'Balance', 'balanceFilter', 'OWING');
            await expect(customerRows(page)).toHaveCount(2);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.owing.number })).toHaveCount(1);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.fee.number })).toHaveCount(1);
            await changeFilter(page, 'Balance', 'balanceFilter', 'CREDIT');
            await expect(customerRows(page)).toHaveCount(1);
            await expect(customerRows(page).first()).toContainText(fixtures.customers.credit.number);
            await changeFilter(page, 'Balance', 'balanceFilter', 'CLEAR');
            await expect(customerRows(page)).toHaveCount(fixtures.clearCount);
            await changeFilter(page, 'Balance', 'balanceFilter', 'ALL');
            await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

            await changeFilter(page, 'Customers', 'customerStatusFilter', 'INACTIVE');
            await expect(customerRows(page)).toHaveCount(1);
            await expect(customerRows(page).first()).toContainText(fixtures.customers.inactive.number);
            await changeFilter(page, 'Customers', 'customerStatusFilter', 'ACTIVE');
            await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

            await changeFilter(page, 'Sort', 'sort', 'BALANCE_HIGH');
            await expect(customerRows(page).first()).toContainText(fixtures.customers.owing.number);
            await changeFilter(page, 'Sort', 'sort', 'BALANCE_LOW');
            await expect(customerRows(page).first()).toContainText(fixtures.customers.credit.number);
            await changeFilter(page, 'Sort', 'sort', 'NAME');
        }

        // Open a customer from the filtered list, then come back to the same list.
        await changeFilter(page, 'Balance', 'balanceFilter', 'OWING');
        await openCustomerFromList(page, fixtures.customers.owing);
        await expect(page.locator('main')).toContainText('Account balance');
        await expect(page.locator('main nav[aria-label="Move through the customer list"]')).toContainText('of 2');
        await wireNavigate(page, page.locator('main').getByRole('link', { name: 'Customers', exact: true }),
            `/admin/customers?search=${encodeURIComponent(fixtures.prefix)}&balance=OWING`, 'Customers');
        await expect(page.getByLabel('Balance', { exact: true })).toHaveValue('OWING');
        await expect(customerRows(page)).toHaveCount(2);
    });
}
