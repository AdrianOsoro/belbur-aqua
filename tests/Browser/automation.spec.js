import path from 'node:path';
import { browserDirectory } from './environment.js';
import { expect, test } from './helpers.js';

// The screens added for workflow automation (AUTOMATION.md). Read-only: windows are opened and closed without
// saving, so the fixture cleanup owns every row it finds.
const shot = (name) => ({ path: path.join(browserDirectory, 'screens', `${name}.png`), fullPage: true });

test('Settings shows each automation with its switch, status and last run', async ({ page }) => {
    await page.goto('/admin/settings');
    await page.getByRole('tab', { name: 'Automation', exact: true }).click();
    const list = page.getByLabel('Automations');
    await expect(list).toContainText('Reconnections');
    await expect(list).toContainText('Morning summary text');
    await expect(list).toContainText('Exceptions:');
    await expect(page.getByLabel('Run reconnections automatically')).toBeVisible();
    await expect(page.getByLabel(/Hold only bill texts worth checking/)).toBeVisible();
    await page.screenshot(shot('settings-automation'));
});

test('Jobs offers repeating jobs without leaving the page', async ({ page }) => {
    await page.goto('/admin/jobs');
    await expect(page.getByRole('heading', { name: 'Jobs', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Repeating jobs', exact: true }).click();
    const dialog = page.getByRole('dialog').filter({ hasText: 'Add a repeating job' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('What is done')).toBeVisible();
    await expect(dialog.getByLabel('Every (days)')).toHaveValue('30');
    await page.screenshot(shot('jobs-repeating'));
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
});

test('a customer page records a promise to pay from the More menu', async ({ page, fixtures }) => {
    await page.goto(`/admin/customers/${fixtures.customers.owing.id}`);
    await expect(page.locator('main')).toContainText(fixtures.customers.owing.name);
    await page.getByRole('button', { name: 'More', exact: true }).click();
    await page.getByRole('menuitem', { name: 'Record a promise to pay', exact: true }).click();
    const dialog = page.getByRole('dialog').filter({ hasText: 'Promise to pay' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Amount promised (KES)')).toBeVisible();
    await expect(dialog.getByLabel('Pay by')).toHaveValue(/^\d{4}-\d{2}-\d{2}$/);
    await expect(dialog.getByRole('button', { name: 'Record promise', exact: true })).toBeVisible();
    await expect(dialog.getByLabel('Instalments')).toHaveCount(0);
    await page.screenshot(shot('customer-promise'));
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(dialog).toBeHidden();
});

test('the dashboard still loads with the new checks', async ({ page }) => {
    await page.goto('/dashboard');
    await expect(page.getByRole('heading', { name: 'Business overview', exact: true })).toBeVisible();
    await page.screenshot(shot('dashboard'));
});
