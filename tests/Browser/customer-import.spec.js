import { baseURL, rememberSessionCookies } from './environment.js';
import { expect, expectContentHeading, livewireUpdate, test, wireNavigate } from './helpers.js';

const templateHeaders = [
    'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
    'OpeningReading', 'OpeningArrears', 'Status', 'DisconnectedDate',
    'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
];

test('administrators can review the closed import workspace without developer-stage notices or execution controls', async ({ page }) => {
    await page.goto('/admin/customers');
    await wireNavigate(
        page,
        page.locator('main').getByRole('link', { name: 'Import customers', exact: true }),
        '/admin/customers/import',
        'Import customers',
    );
    const main = page.locator('main');
    await expectContentHeading(main, 'Prepare a preview');
    const tabs = main.getByRole('tablist', { name: 'Import workspace sections' });
    await expect(tabs.getByRole('tab', { name: /Batches/ })).toHaveAttribute('aria-selected', 'true');
    await expect(tabs.getByRole('tab', { name: /Source preview/ })).toBeDisabled();
    await expect(tabs.getByRole('tab', { name: /Identity plan/ })).toBeDisabled();
    await expect(tabs.getByRole('tab', { name: /Approval & progress/ })).toBeDisabled();
    await expect(main.getByText('Customer import is not enabled for this environment.', { exact: true })).toBeVisible();
    await expect(main.getByText('No preview batches yet.', { exact: true })).toBeVisible();
    await expect(main).toContainText('Imported customers remain on migration hold with billing locked; holds cannot be released here.');
    await expect(main).not.toContainText(/Phase 1|Stage A\.1|Stage A\.2a/);
    await expect(main.getByLabel('Customer workbook or CSV', { exact: true })).toHaveAttribute('accept', '.xlsx,.csv');
    await expect(main.getByRole('button', { name: 'Prepare preview', exact: true })).toBeVisible();
    await expect(main.locator('form[wire\\:submit="approveIdentityPlan"]')).toHaveCount(0);
    await expect(main.locator('[wire\\:click="executeIdentityChunk"]')).toHaveCount(0);
    await wireNavigate(page, main.getByRole('link', { name: 'Manage customers', exact: true }), '/admin/customers', 'Customers');
});

test('the real Livewire template download contains only the canonical header and no customer rows', async ({ page }) => {
    await page.goto('/admin/customers/import');
    const downloadPromise = page.waitForEvent('download');
    downloadPromise.catch(() => {});
    await livewireUpdate(
        page,
        () => page.getByRole('button', { name: 'Download blank CSV template', exact: true }).click(),
        { method: 'downloadTemplate' },
    );
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toBe('customer-import-template.csv');
    expect(await download.failure()).toBeNull();
    const stream = await download.createReadStream();
    expect(stream).not.toBeNull();
    const chunks = [];
    for await (const chunk of stream) {
        chunks.push(chunk);
    }
    expect(Buffer.concat(chunks).toString('utf8')).toBe(`${templateHeaders.join(',')}\n`);
    await expect(page.getByText('No preview batches yet.', { exact: true })).toBeVisible();
});

test('guests cannot access the customer import workspace', async ({ browser }) => {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    try {
        const page = await context.newPage();
        await page.goto(`${baseURL}/admin/customers/import`);
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('button', { name: 'Log in', exact: true })).toBeVisible();
        await expect(page.getByLabel('Customer workbook or CSV', { exact: true })).toHaveCount(0);
    } finally {
        try {
            await rememberSessionCookies(context);
        } finally {
            await context.close();
        }
    }
});
