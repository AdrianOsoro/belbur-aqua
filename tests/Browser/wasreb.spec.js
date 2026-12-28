import { expect, test } from '@playwright/test';

// The report's table once ran three screens to the right inside its own box, which a check of the page's width misses.
const scrollsSideways = (page) => page.evaluate(() => [...document.querySelectorAll('main *')]
    .filter((el) => el.clientWidth > 1 && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== 'visible' && el.closest('thead, .sr-only') === null && ! el.matches('input, select'))
    .map((el) => `${el.tagName.toLowerCase()} "${(el.textContent ?? '').trim().slice(0, 40)}" ${el.scrollWidth - el.clientWidth}px`));

for (const [name, width, height] of [['laptop', 1366, 768], ['tablet', 768, 1024], ['phone', 360, 740]]) {
    test(`the WASREB report needs no sideways scroll on a ${name}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.goto('/admin/reports/wasreb');
        expect(await scrollsSideways(page)).toEqual([]);

        const workings = page.locator('details[data-working]');
        await page.getByRole('button', { name: 'Show all details' }).click();
        await expect(page.locator('details[data-working][open]')).toHaveCount(await workings.count());
        for (const heading of ['Figures to enter', 'Staff and running costs', 'Sources']) {
            await page.locator('summary', { hasText: heading }).click();
        }
        expect(await scrollsSideways(page)).toEqual([]);

        await page.getByRole('button', { name: 'Hide all details' }).click();
        await expect(page.locator('details[data-working][open]')).toHaveCount(0);
    });
}

test('the WASREB report prints every working, then folds them again', async ({ page }) => {
    await page.goto('/admin/reports/wasreb');
    const open = page.locator('details[data-working][open]');
    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await expect(open).toHaveCount(await page.locator('details[data-working]').count());
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    await expect(open).toHaveCount(0);
});

test('saving a WASREB figure keeps its section open', async ({ page }) => {
    await page.goto('/admin/reports/wasreb');
    await page.getByRole('button', { name: /Enter \d+ missing figures?/ }).click();
    const staff = page.getByLabel('Staff at the end of the year (staff)');
    await staff.fill('2.5');
    await page.getByRole('button', { name: 'Save staff at the end of the year' }).click();
    // Refused (a whole number is needed), so nothing is kept in the test data.
    await expect(page.locator('details[open]').filter({ has: staff }).locator('[data-flux-error]:visible').first()).toBeVisible();
    await expect(staff).toBeVisible();
});
