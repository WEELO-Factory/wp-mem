import { test, expect } from './fixtures.mjs';

async function checkResultBounds(rows) {
    const measurements = await rows.evaluateAll(buttons => buttons.map(button => {
        const row = button.getBoundingClientRect();
        const title = button.querySelector('.wm-item-title').getBoundingClientRect();
        const label = button.querySelector('.components-menu-item__item');
        const excerpt = document.createRange();
        excerpt.selectNodeContents(button.querySelector('.components-menu-item__info'));
        const lines = Array.from(excerpt.getClientRects());
        return {
            title: button.title,
            top: row.top,
            bottom: row.bottom,
            labelTop: label.getBoundingClientRect().top,
            labelRight: label.lastElementChild.getBoundingClientRect().right,
            right: row.right,
            nextTop: button.nextElementSibling.getBoundingClientRect().top,
            lines: lines.map(line => ({ offset: line.left - title.left, right: line.right, bottom: line.bottom })),
        };
    }));
    for (const row of measurements) {
        expect(row.labelTop, row.title).toBeGreaterThanOrEqual(row.top - 1);
        if (row.title.startsWith('Workshop')) expect(row.lines.length, row.title).toBeGreaterThan(1);
        expect(row.labelRight, row.title).toBeLessThanOrEqual(row.right + 1);
        for (const line of row.lines) {
            expect(Math.abs(line.offset), row.title).toBeLessThanOrEqual(1);
            expect(line.right, row.title).toBeLessThanOrEqual(row.right + 1);
            expect(line.bottom, row.title).toBeLessThanOrEqual(row.bottom + 1);
        }
        expect(row.bottom, row.title).toBeLessThanOrEqual(row.nextTop + 1);
    }
}

for (const width of [1440, 360]) {
    test(`#614 keeps wrapped excerpts inside hovered and focused search results at ${width}px`, async ({ page, site }) => {
        await site.createPage('Workshop link', '<p>https://example.org/' + 'a'.repeat(135) + '</p>', { status: 'draft' });
        const content = '<p>' + 'Review the next workshop with the team. '.repeat(4) + '</p>';
        await site.createPage('Workshop notes', content, { status: 'draft' });
        await site.createPage('Workshop plan', content, { status: 'draft' });
        await site.open(page);
        await page.setViewportSize({ width, height: 800 });
        if (width === 360) await page.locator('#wm-toggle').click();
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const dialog = page.getByRole('dialog', { name: 'Search workspace' });
        const input = dialog.getByRole('searchbox', { name: 'Search' });
        await expect(input).toHaveValue('');
        const rows = dialog.locator('.wm-search-item:has(.components-menu-item__info)');
        await expect(rows.filter({ hasText: 'Workshop' })).toHaveCount(3);
        await expect(rows.first()).toHaveAccessibleName(/^Workshop .* · Not shared/);
        await expect(rows.nth(1)).toHaveAccessibleName(/^Workshop .* · Not shared/);
        await rows.nth(1).hover();
        await checkResultBounds(rows);
        await input.hover();
        await input.press('ArrowDown');
        await expect(rows.first()).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(rows.nth(1)).toBeFocused();
        await checkResultBounds(rows);
    });
}
