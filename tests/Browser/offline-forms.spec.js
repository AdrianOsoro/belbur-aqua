import { expect, test } from './helpers.js';

test('a form sent offline can be sent again, and a failed save is not re-enabled later by the signal returning', async ({ page, context }) => {
    await page.goto('/admin/plant');
    const form = page.locator('main form[wire\\:submit="save"]');
    await expect(form).toBeVisible();
    const button = form.getByRole('button', { name: 'Log', exact: true });
    const notes = form.getByLabel('Notes (optional)', { exact: true });

    // Sent with no signal: no reply comes, so the form is enabled again shortly after.
    await context.setOffline(true);
    await button.click();
    await expect(button).toBeEnabled({ timeout: 5000 });
    await context.setOffline(false);

    // A request that fails outright: Livewire enables the form again when it gives up.
    await page.route('**/livewire*/update', route => route.abort(), { times: 1 });
    const failed = page.waitForEvent('requestfailed', request => request.url().includes('/update'));
    await button.click();
    await failed;
    await expect(button).toBeEnabled();

    // A control disabled after that failure must stay disabled when the signal drops and returns.
    await notes.evaluate(element => { element.disabled = true; });
    await context.setOffline(true);
    await context.setOffline(false);
    await page.waitForTimeout(2000);
    await expect(notes).toBeDisabled();
});
