import { expect, test } from '@playwright/test';

// The month was a box some browsers give no picker for: it is a list, and picking one changes the page.
for (const width of [360, 1280]) {
    test(`picks a month from the list at ${width}px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 800 });
        for (const path of ['/admin/reports/water', '/admin/money-flow']) {
            await page.goto(path);
            const month = page.getByLabel('Month', { exact: true });
            const earlier = await month.locator('option').nth(3).getAttribute('value');
            await month.selectOption(earlier);
            await expect(page).toHaveURL(new RegExp(`month=${earlier}`));
            await expect(month).toHaveValue(earlier);
            await page.reload();
            await expect(month).toHaveValue(earlier);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    });
}
