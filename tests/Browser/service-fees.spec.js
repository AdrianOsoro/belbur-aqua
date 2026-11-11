import { baseURL } from './environment.js';
import { expect, expectContentHeading, livewireUpdate, test } from './helpers.js';

async function selectFeeConnection(page, fixtures) {
    const main = page.locator('main');
    await expectContentHeading(main, 'New service fees');
    await livewireUpdate(page, () => page.getByLabel('Search connections', { exact: true }).fill(fixtures.customers.fee.connection.number), { property: 'search' });
    const connection = main.getByRole('button').filter({ hasText: fixtures.customers.fee.connection.number });
    await expect(connection).toHaveCount(1);
    await livewireUpdate(page, () => connection.click(), { method: 'selectConnection' });
    await expectContentHeading(main, fixtures.customers.fee.name);
}

async function assertSinglePayment(page, reference) {
    const history = page.getByRole('table').filter({ has: page.getByRole('columnheader', { name: 'Reference', exact: true }) });
    await expect(history.locator('tbody tr')).toHaveCount(1);
    await expect(history.locator('tbody tr').first()).toContainText(reference);
    await expect(history.locator('tbody tr').first()).toContainText('40.00');
    await expect(page.getByText('Remaining balance: KES 60.00', { exact: true })).toBeVisible();
}

test('service-fee payments go through Record payment and a double-click or signed retry records money once', async ({ page, fixtures }) => {
    await page.goto('/admin/service-management/new-service-fees');
    await selectFeeConnection(page, fixtures);
    await expect(page.getByText('No payments have been recorded yet.', { exact: true })).toBeVisible();

    // The fee page hands over to the one payment screen with the fee already chosen.
    await page.locator('main').getByRole('link', { name: 'Record payment', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/payments\?/);
    const form = page.locator('main form[wire\\:submit="review"]');
    await expect(form).toBeVisible();

    const reference = fixtures.paymentReference;
    await form.getByLabel('Amount received (KES)', { exact: true }).fill('40.00');
    await form.getByLabel('Method', { exact: true }).selectOption('CASH');
    await form.getByLabel('Reference', { exact: true }).fill(reference);
    await livewireUpdate(page, () => form.getByRole('button', { name: 'Review payment', exact: true }).click(), { method: 'review' });

    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Record this payment?', { exact: true })).toBeVisible();
    const operationKey = await page.locator('main form[wire\\:submit="review"]').evaluate(element => {
        const component = element.closest('[wire\\:snapshot]');
        return JSON.parse(component.getAttribute('wire:snapshot')).data.operationKey;
    });
    expect(operationKey, 'The component must expose its locked operationKey contract').toMatch(/^[A-Za-z0-9._:-]{1,100}$/);

    const response = await livewireUpdate(page, () => dialog.getByRole('button', { name: 'Record payment', exact: true }).dblclick(), { method: 'recordPayment' });
    await expect(page.getByText(`Payment of KES 40.00 recorded for ${fixtures.customers.fee.name}.`, { exact: true })).toBeVisible();

    const request = response.request();
    expect(new URL(request.url()).origin).toBe(new URL(baseURL).origin);
    const component = request.postDataJSON().components.find(value => value.calls?.some(call => call.method === 'recordPayment'));
    expect(JSON.parse(component.snapshot).data.operationKey).toBe(operationKey);

    // Retransmit the unmodified signed snapshot and CSRF token, as a client retry would.
    const retries = await page.evaluate(async ({ url, body, headers }) => Promise.all([0, 1].map(async () => {
        const result = await fetch(url, { method: 'POST', body, headers, credentials: 'same-origin' });
        return { status: result.status };
    })), {
        url: request.url(),
        body: request.postData(),
        headers: Object.fromEntries(Object.entries(request.headers()).filter(([name]) => name === 'content-type' || name.startsWith('x-'))),
    });
    expect(retries).toEqual([{ status: 200 }, { status: 200 }]);

    await page.goto('/admin/service-management/new-service-fees');
    await selectFeeConnection(page, fixtures);
    await assertSinglePayment(page, reference);
});
