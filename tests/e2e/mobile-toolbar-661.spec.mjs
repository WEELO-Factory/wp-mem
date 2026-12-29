import { test, expect } from './fixtures.mjs';

const COMPACT_VIEWPORTS = [
    { name: '402x874', width: 402, height: 874 },
    { name: '440x956', width: 440, height: 956 },
    { name: '466x678', width: 466, height: 678 },
    { name: '626x890', width: 626, height: 890 },
    { name: '874x402', width: 874, height: 402 },
];

async function createNestedHierarchy(site) {
    const rootId = await site.createPage('Workspace', '<p>Root content.</p>');
    const deptId = await site.createPage('Engineering', '<p>Department content.</p>', { parent: rootId });
    const groupId = await site.createPage('Architecture RFCs', '<p>RFC index.</p>', { parent: deptId });
    const leafId = await site.createPage(
        'Mobile Toolbar Design Spec',
        '<!-- wp:paragraph --><p>Confirm toolbar layout and search target matches on narrow phones.</p><!-- /wp:paragraph -->',
        { parent: groupId }
    );
    return { rootId, deptId, groupId, leafId };
}

test('#661 compact deeply nested toolbar stays single-row and clickable across mobile viewports', async ({ page, site }) => {
    const { deptId, leafId } = await createNestedHierarchy(site);
    await site.open(page, `read/${leafId}`);

    for (const vp of COMPACT_VIEWPORTS) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await expect(page.locator('#wm-page-options')).toBeVisible();

        const metrics = await page.evaluate(() => {
            const toolbar = document.querySelector('.wm-toolbar');
            const crumbs = document.querySelector('#wm-breadcrumbs');
            const toolbarRect = toolbar.getBoundingClientRect();
            const crumbItems = Array.from(crumbs.children).map((el) => {
                const r = el.getBoundingClientRect();
                return { top: r.top, bottom: r.bottom, height: r.height };
            });
            return {
                toolbarHeight: toolbarRect.height,
                docOverflow: document.documentElement.scrollWidth > window.innerWidth,
                crumbTopSpread: Math.max(...crumbItems.map((i) => i.top)) - Math.min(...crumbItems.map((i) => i.top)),
                crumbFlexWrap: getComputedStyle(crumbs).flexWrap,
            };
        });

        expect(metrics.toolbarHeight, `${vp.name} toolbar height`).toBeLessThan(64);
        expect(metrics.docOverflow, `${vp.name} document horizontal overflow`).toBe(false);
        expect(metrics.crumbFlexWrap, `${vp.name} breadcrumbs flex-wrap`).toBe('nowrap');
        expect(metrics.crumbTopSpread, `${vp.name} breadcrumbs single row`).toBeLessThan(4);
    }

    await page.setViewportSize({ width: 402, height: 874 });
    await expect(page.locator('#wm-breadcrumbs button')).toHaveText(['Workspace', 'Engineering', 'Architecture RFCs']);
    await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Mobile Toolbar Design Spec');

    await page.locator('#wm-breadcrumbs button', { hasText: 'Engineering' }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${deptId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Engineering');
});

test('#661 compact Page Options labels controls cleanly and closes when TransferActions opens a modal', async ({ page, site }) => {
    const { leafId } = await createNestedHierarchy(site);
    await site.open(page, `read/${leafId}`);

    for (const vp of COMPACT_VIEWPORTS) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        const optionsBtn = page.locator('#wm-page-options');
        await expect(optionsBtn).toBeVisible();
        await optionsBtn.click();

        const actions = page.locator('#wm-page-actions');
        await expect(actions).toBeVisible();

        const pinBtn = actions.getByRole('button', { name: 'Pin to favorites', exact: true });
        const findBtn = actions.getByRole('button', { name: 'Find in page', exact: true });
        const transferBtn = actions.getByRole('button', { name: 'Export and history', exact: true });
        await expect(pinBtn).toHaveText('Pin to favorites');
        await expect(findBtn).toHaveText('Find in page');
        await expect(transferBtn).toHaveText('Export and history');

        const layout = await actions.evaluate((container) => {
            const rect = container.getBoundingClientRect();
            const buttons = Array.from(container.querySelectorAll('.components-button'));
            return {
                fitsViewportX: rect.left >= -1 && rect.right <= window.innerWidth + 1,
                fitsViewportY: rect.height <= window.innerHeight - 60,
                horizontalOverflow: container.scrollWidth > container.clientWidth + 1,
                buttonChecks: buttons.map((btn) => {
                    const style = getComputedStyle(btn);
                    return {
                        text: btn.textContent?.trim(),
                        height: btn.offsetHeight,
                        whiteSpace: style.whiteSpace,
                        justifyContent: style.justifyContent,
                        singleLine: btn.offsetHeight <= 48,
                    };
                }),
            };
        });

        expect(layout.fitsViewportX, `${vp.name} popover horizontal bounds`).toBe(true);
        expect(layout.fitsViewportY, `${vp.name} popover vertical bounds`).toBe(true);
        expect(layout.horizontalOverflow, `${vp.name} popover horizontal overflow`).toBe(false);
        for (const item of layout.buttonChecks) {
            expect(item.height, `${vp.name} button ${item.text} height`).toBeGreaterThanOrEqual(36);
            expect(item.whiteSpace, `${vp.name} button ${item.text} nowrap`).toBe('nowrap');
            expect(item.justifyContent, `${vp.name} button ${item.text} alignment`).toMatch(/^(flex-start|flow-start|start)$/);
            expect(item.singleLine, `${vp.name} button ${item.text} single line`).toBe(true);
        }

        await transferBtn.click();
        const historyItem = page.getByRole('menuitem', { name: 'Version history', exact: true });
        await expect(historyItem).toBeVisible();
        await historyItem.click();

        const modal = page.getByRole('dialog', { name: 'Version history' });
        await expect(modal).toBeVisible();
        await expect(actions).toBeHidden();
        await expect(optionsBtn).toHaveAttribute('aria-expanded', 'false');

        await page.keyboard.press('Escape');
        await expect(modal).toBeHidden();
    }

    await page.setViewportSize({ width: 402, height: 874 });
    await page.locator('#wm-page-options').click();
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true }).click();
    await expect(page.locator('iframe.wm-editor')).toBeVisible();
    await page.locator('#wm-page-options').click();
    const nativeLink = page.locator('#wm-page-actions').getByRole('link', { name: 'Open native editor', exact: true });
    await expect(nativeLink).toHaveText('Open native editor');
    await page.keyboard.press('Escape');
});

test('#661 Find in page keeps single-line match counter and zero overflow on narrow phones', async ({ page, site }) => {
    const { leafId } = await createNestedHierarchy(site);
    await site.open(page, `read/${leafId}`);

    for (const width of [375, 402]) {
        await page.setViewportSize({ width, height: 812 });
        await page.locator('#wm-page-options').click();
        const actions = page.locator('#wm-page-actions');
        await expect(actions).toBeVisible();
        await actions.getByRole('button', { name: 'Find in page', exact: true }).click();
        await expect(actions).toBeHidden();

        const findBar = page.locator('.wm-find');
        await expect(findBar).toBeVisible();
        const status = findBar.getByRole('status');
        await expect(status).toHaveText('0 / 0');

        const metrics = await findBar.evaluate((bar) => {
            const barRect = bar.getBoundingClientRect();
            const statusEl = bar.querySelector('[role="status"]');
            const statusRect = statusEl.getBoundingClientRect();
            const buttons = Array.from(bar.querySelectorAll(':scope > .components-button')).map((btn) => {
                const r = btn.getBoundingClientRect();
                return { width: r.width, height: r.height };
            });
            return {
                docOverflow: document.documentElement.scrollWidth > window.innerWidth,
                barOverflow: bar.scrollWidth > bar.clientWidth + 1,
                barRight: barRect.right,
                viewportWidth: window.innerWidth,
                statusHeight: statusRect.height,
                statusWhiteSpace: getComputedStyle(statusEl).whiteSpace,
                buttons,
            };
        });

        expect(metrics.docOverflow, `${width}px document overflow`).toBe(false);
        expect(metrics.barOverflow, `${width}px find bar overflow`).toBe(false);
        expect(metrics.barRight, `${width}px find bar within viewport`).toBeLessThanOrEqual(metrics.viewportWidth + 1);
        expect(metrics.statusWhiteSpace, `${width}px status nowrap`).toBe('nowrap');
        expect(metrics.statusHeight, `${width}px status single line`).toBeLessThan(28);
        expect(metrics.buttons.length).toBe(3);
        for (const btn of metrics.buttons) {
            expect(btn.width, `${width}px find button width`).toBeGreaterThanOrEqual(36);
            expect(btn.height, `${width}px find button height`).toBeGreaterThanOrEqual(36);
        }

        const input = findBar.getByRole('searchbox', { name: 'Find in page' });
        await input.fill('target');
        await expect(status).toHaveText('1 / 1');
        await findBar.getByRole('button', { name: 'Close find' }).click();
        await expect(findBar).toBeHidden();
    }
});
