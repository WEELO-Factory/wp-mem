import { test, expect } from './fixtures.mjs';

const MOBILE_VIEWPORTS = [
    { name: '320x640', width: 320, height: 640 },
    { name: '375x667', width: 375, height: 667 },
    { name: '382x678', width: 382, height: 678 },
    { name: '402x874', width: 402, height: 874 },
    { name: '440x956', width: 440, height: 956 },
    { name: '626x890', width: 626, height: 890 },
    { name: '669x951', width: 669, height: 951 },
];

test('#763 keeps New page, New post, and Search on a single row across mobile and narrow Duo viewports', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');

    for (const vp of MOBILE_VIEWPORTS) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        if (vp.width > 600) {
            await expect(page.locator('#wm-sidebar')).toBeVisible();
        } else {
            await expect(page.locator('#wm-sidebar')).toBeHidden();
        }
        const row = page.locator('#wm-content .wm-home-actions');
        await expect(row).toBeVisible();

        const metrics = await row.evaluate((container) => {
            const buttons = Array.from(container.querySelectorAll(':scope > .components-button'));
            const rowRect = container.getBoundingClientRect();
            const content = document.getElementById('wm-content');
            const rects = buttons.map((btn) => {
                const r = btn.getBoundingClientRect();
                return {
                    label: btn.getAttribute('aria-label') || btn.innerText.trim(),
                    visibleText: btn.innerText.trim(),
                    top: r.top,
                    bottom: r.bottom,
                    left: r.left,
                    right: r.right,
                    width: r.width,
                    height: r.height,
                };
            });
            return {
                count: buttons.length,
                rowLeft: rowRect.left,
                rowRight: rowRect.right,
                rowOverflow: container.scrollWidth > container.clientWidth + 1,
                contentOverflow: content ? content.scrollWidth > content.clientWidth + 1 : false,
                docOverflow: document.documentElement.scrollWidth > window.innerWidth + 1,
                rects,
            };
        });

        expect(metrics.count, `${vp.name}: renders all 3 Home buttons`).toBe(3);
        expect(metrics.rowOverflow, `${vp.name}: action row has zero overflow`).toBe(false);
        expect(metrics.contentOverflow, `${vp.name}: #wm-content has zero overflow`).toBe(false);
        expect(metrics.docOverflow, `${vp.name}: document has zero overflow`).toBe(false);

        const topSpread = Math.max(...metrics.rects.map((r) => r.top)) - Math.min(...metrics.rects.map((r) => r.top));
        expect(topSpread, `${vp.name}: all 3 buttons share one row`).toBeLessThan(4);

        for (const btn of metrics.rects) {
            expect(btn.height, `${vp.name}: ${btn.label} stays single-line >= 36px`).toBeGreaterThanOrEqual(36);
            expect(btn.height, `${vp.name}: ${btn.label} does not wrap vertically`).toBeLessThan(48);
            expect(btn.right, `${vp.name}: ${btn.label} fits within row`).toBeLessThanOrEqual(metrics.rowRight + 1);
        }
        expect(metrics.rects[2].visibleText, `${vp.name}: Search button shortens visibly`).toBe('Search');
    }

    await page.setViewportSize({ width: 382, height: 678 });
    const searchBtn = page.locator('#wm-content').getByRole('button', { name: 'Search workspace' });
    await expect(searchBtn).toBeVisible();
    await searchBtn.click();
    const dialog = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
});

test('#763 preserves full Search workspace label on wide viewports and when fewer than three Home buttons appear', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');

    for (const vp of [
        { name: 'threshold-transition', width: 540, height: 800 },
        { name: 'duo-open-landscape', width: 867, height: 669 },
        { name: 'desktop', width: 1280, height: 800 },
    ]) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        if (vp.width > 600) {
            await expect(page.locator('#wm-sidebar')).toBeVisible();
        } else {
            await expect(page.locator('#wm-sidebar')).toBeHidden();
        }
        const searchBtn = page.locator('#wm-content .wm-home-search-action');
        await expect(searchBtn).toBeVisible();
        const info = await searchBtn.evaluate((btn) => {
            const buttons = Array.from(btn.parentElement.querySelectorAll(':scope > .components-button'));
            const tops = buttons.map((el) => el.getBoundingClientRect().top);
            return {
                visibleText: btn.innerText.trim(),
                topSpread: Math.max(...tops) - Math.min(...tops),
            };
        });
        expect(info.visibleText, `${vp.name}: preserves full Search workspace text`).toBe('Search workspace');
        expect(info.topSpread, `${vp.name}: stays single-row`).toBeLessThan(4);
    }

    const reader = await site.login('reader');
    await reader.setViewportSize({ width: 382, height: 678 });
    await reader.goto('/wp-admin/admin.php?page=wp-mem#/home');
    const readerSearch = reader.locator('#wm-content .wm-home-search-action');
    await expect(readerSearch).toBeVisible();
    expect(await readerSearch.evaluate((btn) => btn.innerText.trim())).toBe('Search workspace');
});
