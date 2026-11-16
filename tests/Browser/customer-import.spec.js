import { baseURL, rememberSessionCookies } from './environment.js';
import { expect, expectContentHeading, livewireUpdate, test, wireNavigate } from './helpers.js';

const templateHeaders = [
    'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
    'OpeningReading', 'OpeningReadingDate', 'OpeningArrears', 'Status', 'DisconnectedDate',
    'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
];

test('administrators can open the import page from the customer directory', async ({ page }) => {
    await page.goto('/admin/customers');
    await wireNavigate(
        page,
        page.locator('main').getByRole('link', { name: 'Import customers', exact: true }),
        '/admin/customers/import',
        'Import customers',
    );
    const main = page.locator('main');
    await expectContentHeading(main, '1. Upload a file');
    await expect(main.getByText('No uploads yet', { exact: true })).toBeVisible();
    await expect(main).not.toContainText(/Phase 1|Stage A\.1|Stage A\.2a|migration hold/);
    await expect(main.getByLabel('Customer workbook or CSV', { exact: true })).toHaveAttribute('accept', '.xlsx,.csv');
    await expect(main.getByRole('button', { name: 'Upload and check', exact: true })).toBeVisible();
    await wireNavigate(page, main.getByRole('link', { name: 'Manage customers', exact: true }), '/admin/customers', 'Customers');
});

test('the real Livewire template download contains only the canonical header and no customer rows', async ({ page }) => {
    await page.goto('/admin/customers/import');
    const downloadPromise = page.waitForEvent('download');
    downloadPromise.catch(() => {});
    await livewireUpdate(
        page,
        () => page.getByRole('button', { name: 'Download CSV template', exact: true }).click(),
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
    await expect(page.getByText('No uploads yet', { exact: true })).toBeVisible();
});

test('guests cannot access the customer import workspace', async ({ browser }) => {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    try {
        const page = await context.newPage();
        await page.goto(`${baseURL}/admin/customers/import`);
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
        await expect(page.getByLabel('Customer workbook or CSV', { exact: true })).toHaveCount(0);
    } finally {
        try {
            await rememberSessionCookies(context);
        } finally {
            await context.close();
        }
    }
});
