import { assertManageScroll, customerRows, expect, expectContentHeading, livewireUpdate, navigateSidebar, test } from './helpers.js';

async function changeFilter(page, label, property, value) {
    await livewireUpdate(page, () => page.getByLabel(label, { exact: true }).selectOption(value), { property });
    await expect(page.getByLabel(label, { exact: true })).toHaveValue(value);
}

for (const entry of ['fresh load', 'wire:navigate away and back']) {
    test(`customer Manage scroll survives repeated filters on ${entry}`, async ({ page, fixtures }) => {
        await page.goto('/admin/customers');
        await expectContentHeading(page.locator('main'), 'Customers');
        if (entry !== 'fresh load') {
            await navigateSidebar(page, 'Record payment', '/admin/payments', 'Record payment');
            await navigateSidebar(page, 'Customers', '/admin/customers', 'Customers');
        }

        await livewireUpdate(page, () => page.getByLabel('Search customers', { exact: true }).fill(fixtures.prefix), { property: 'search' });
        await expect(customerRows(page)).toHaveCount(fixtures.activeCount);
        await assertManageScroll(page, fixtures.customers.scroll);

        for (let update = 0; update < 2; update++) {
            for (const [status, key] of [['ACTIVE', 'owing'], ['DISCONNECTED', 'credit']]) {
                await changeFilter(page, 'Connection status', 'connectionFilter', status);
                await expect(customerRows(page)).toHaveCount(1);
                await expect(customerRows(page).first()).toContainText(fixtures.customers[key].number);
            }
            await changeFilter(page, 'Connection status', 'connectionFilter', 'PENDING');
            await expect(customerRows(page)).toHaveCount(2);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.clear.number })).toHaveCount(1);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.fee.number })).toHaveCount(1);
            await changeFilter(page, 'Connection status', 'connectionFilter', 'ALL');
            await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

            // Owing includes the unpaid new-service fee, which is part of the account balance.
            await changeFilter(page, 'Account position', 'balanceFilter', 'OWING');
            await expect(customerRows(page)).toHaveCount(2);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.owing.number })).toHaveCount(1);
            await expect(customerRows(page).filter({ hasText: fixtures.customers.fee.number })).toHaveCount(1);
            await changeFilter(page, 'Account position', 'balanceFilter', 'CREDIT');
            await expect(customerRows(page)).toHaveCount(1);
            await expect(customerRows(page).first()).toContainText(fixtures.customers.credit.number);
            await changeFilter(page, 'Account position', 'balanceFilter', 'CLEAR');
            await expect(customerRows(page)).toHaveCount(fixtures.clearCount);
            await changeFilter(page, 'Account position', 'balanceFilter', 'ALL');
            await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

            await changeFilter(page, 'Customer status', 'customerStatusFilter', 'INACTIVE');
            await expect(customerRows(page)).toHaveCount(1);
            await expect(customerRows(page).first()).toContainText(fixtures.customers.inactive.number);
            await changeFilter(page, 'Customer status', 'customerStatusFilter', 'ACTIVE');
            await expect(customerRows(page)).toHaveCount(fixtures.activeCount);

            await changeFilter(page, 'Sort by', 'sort', 'BALANCE_HIGH');
            await expect(customerRows(page).first()).toContainText(fixtures.customers.owing.number);
            await changeFilter(page, 'Sort by', 'sort', 'BALANCE_LOW');
            await expect(customerRows(page).first()).toContainText(fixtures.customers.credit.number);
            await changeFilter(page, 'Sort by', 'sort', 'NAME');

            await assertManageScroll(page, fixtures.customers.credit);
            await assertManageScroll(page, fixtures.customers.credit);
        }

        await livewireUpdate(page, () => page.locator('#customer-details').getByRole('button', { name: 'Close', exact: true }).click(), { method: 'closeCustomer' });
        await expect(page.locator('#customer-details')).toHaveCount(0);
        await assertManageScroll(page, fixtures.customers.scroll);
    });
}
