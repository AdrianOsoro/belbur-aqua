import { test as setup, expect } from '@playwright/test';
import { chmodSync } from 'node:fs';
import { authFile, readFixtures, rememberSessionCookies } from './environment.js';

setup('authenticate the dedicated fixture admin through the real login form', async ({ page }) => {
    const { admin } = readFixtures();
    try {
        const response = await page.goto('/login');
        expect(response.ok()).toBe(true);
        await rememberSessionCookies(page.context());
        await page.getByLabel('Email address', { exact: true }).fill(admin.email);
        await page.getByLabel('Password', { exact: true }).fill(admin.password);
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByRole('heading', { name: 'Business overview', exact: true })).toBeVisible();
        await expect(page.locator('aside.ba-sidebar').getByText(admin.name, { exact: true })).toBeVisible();
        await page.context().storageState({ path: authFile });
        chmodSync(authFile, 0o600);
    } finally {
        await rememberSessionCookies(page.context());
    }
});
