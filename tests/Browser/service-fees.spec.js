import { baseURL } from './environment.js';
import { expect, expectContentHeading, livewireUpdate, test } from './helpers.js';

async function selectFeeConnection(page, fixtures) {
    const main = page.locator('main');
    await expectContentHeading(main, 'New Service Fees');
    await livewireUpdate(page, () => page.getByPlaceholder('Search...', { exact: true }).fill(fixtures.customers.fee.connection.number), { property: 'search' });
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

test('service-fee payment double-click and exact signed request retries record money only once', async ({ page, fixtures }) => {
    await page.goto('/admin/service-management/new-service-fees');
    await selectFeeConnection(page, fixtures);
    await expect(page.getByText('No payments have been recorded yet.', { exact: true })).toBeVisible();

    const form = page.locator('main form[wire\\:submit="recordPayment"]');
    await expect(form).toBeVisible();
    const operationKey = await form.evaluate(element => {
        const component = element.closest('[wire\\:snapshot]');
        return JSON.parse(component.getAttribute('wire:snapshot')).data.operationKey;
    });
    expect(operationKey, 'The component must expose its locked operationKey contract').toMatch(/^[A-Za-z0-9._:-]{1,100}$/);

    const reference = fixtures.paymentReference;
    await form.getByLabel('Amount (KES)', { exact: true }).fill('40.00');
    await form.getByLabel('Payment Method', { exact: true }).selectOption('CASH');
    await form.getByLabel('Transaction Reference', { exact: true }).fill(reference);
    const response = await livewireUpdate(page, () => form.getByRole('button', { name: 'Record Payment', exact: true }).dblclick(), { method: 'recordPayment' });
    await expect(page.getByText('New Service Fee payment recorded successfully.', { exact: true })).toBeVisible();
    await assertSinglePayment(page, reference);

    const request = response.request();
    expect(new URL(request.url()).origin).toBe(new URL(baseURL).origin);
    const component = request.postDataJSON().components.find(value => value.calls?.some(call => call.method === 'recordPayment'));
    expect(JSON.parse(component.snapshot).data.operationKey).toBe(operationKey);

    // Retransmit the unmodified signed snapshot and CSRF token, as a client retry would.
    // Both requests are issued by the real browser; no synthesized keys or direct service calls.
    const retries = await page.evaluate(async ({ url, body, headers }) => Promise.all([0, 1].map(async () => {
        const result = await fetch(url, { method: 'POST', body, headers, credentials: 'same-origin' });
        const data = await result.json();
        return {
            status: result.status,
            success: data.components?.some(value => value.effects?.html?.includes('New Service Fee payment recorded successfully.')) ?? false,
        };
    })), {
        url: request.url(),
        body: request.postData(),
        headers: Object.fromEntries(Object.entries(request.headers()).filter(([name]) => name === 'content-type' || name.startsWith('x-'))),
    });
    expect(retries).toEqual([{ status: 200, success: true }, { status: 200, success: true }]);

    await page.reload();
    await selectFeeConnection(page, fixtures);
    await assertSinglePayment(page, reference);
});
