import { expect, test } from './helpers.js';

// A small graph's tip once opened inside its table and was cut off at the table's edge on the top row.
for (const [where, top] of [['above, over the edge of its table', 200], ['below, with no room above', 0]]) {
    test(`a small graph's tip opens ${where}`, async ({ page }) => {
        await page.goto('/dashboard');
        const box = await page.evaluate(async (y) => {
            document.body.insertAdjacentHTML('beforeend', `<div id="cut" style="position:fixed;top:${y}px;right:0;width:60px;height:28px;overflow:auto;z-index:99">
                <span style="display:block;height:28px;translate:0"><span id="tip" popover="manual" style="position:fixed;inset:auto;margin:0;width:120px">November 2026 12.0 m³</span></span></div>`);
            const tip = document.getElementById('tip');
            window.openTip(tip);
            await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
            const { left, right, top, bottom } = tip.getBoundingClientRect();
            const edge = document.getElementById('cut').getBoundingClientRect();
            tip.style.pointerEvents = 'auto';
            return { seen: document.elementFromPoint((left + right) / 2, (top + bottom) / 2) === tip, inside: left >= 0 && right <= innerWidth && top >= 0, above: bottom <= edge.top, below: top >= edge.bottom };
        }, top);
        expect(box).toEqual({ seen: true, inside: true, above: top > 0, below: top === 0 });
    });
}
