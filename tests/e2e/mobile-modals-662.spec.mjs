import { test, expect } from './fixtures.mjs';

const TEXT_INPUT_SELECTOR = [
    'input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="submit"]):not([type="button"]):not([type="file"]):not([type="hidden"])',
    'select',
    'textarea',
].join(', ');

async function collectInputFontSizes(container) {
    return container.locator(TEXT_INPUT_SELECTOR).evaluateAll((elements) =>
        elements
            .filter((el) => {
                const style = getComputedStyle(el);
                const rect = el.getBoundingClientRect();
                return style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 0 && rect.height > 0;
            })
            .map((el) => ({
                tag: el.tagName.toLowerCase(),
                type: el.getAttribute('type') || '',
                name: el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.className,
                fontSize: Number.parseFloat(getComputedStyle(el).fontSize),
            }))
    );
}

test('#662 prevents iOS Safari input auto-zoom across Duo unfolded and landscape viewports while keeping desktop untouched', async ({ page, site }) => {
    const wikiRoot = await site.createPage('Team Wiki Hub', '<p>Wiki root.</p>');
    await site.createPage('Onboarding Guide', '<p>Welcome.</p>', {
        parent: wikiRoot,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: wikiRoot });
    const docId = await site.createPage('Sprint Plan', '<p>Details.</p>');

    await site.open(page);
    await page.setViewportSize({ width: 1440, height: 1000 });
    const treeToggleBox = await page.locator('#wm-sidebar [data-wm-action="tree-toggle"]').first().boundingBox();
    expect(treeToggleBox).not.toBeNull();
    expect(treeToggleBox.width).toBeLessThan(36);
    expect(treeToggleBox.height).toBeLessThan(36);
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    const desktopSearch = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(desktopSearch).toBeVisible();
    for (const item of await collectInputFontSizes(desktopSearch)) {
        expect(item.fontSize, `Desktop Search ${item.tag} ${item.name}`).toBeLessThan(16);
    }
    await page.keyboard.press('Escape');
    await expect(desktopSearch).toBeHidden();

    for (const viewport of [
        { width: 626, height: 890 },
        { width: 874, height: 402 },
        { width: 890, height: 626 },
    ]) {
        const isDrawerViewport = viewport.width <= 600 || (viewport.width <= 900 && viewport.height <= 500);
        await page.setViewportSize(viewport);
        await page.goto('/wp-admin/admin.php?page=wp-mem#/home');
        await expect(page.locator('#wm-toggle')).toBeVisible();

        if (isDrawerViewport) await page.locator('#wm-toggle').click();
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const searchDialog = page.getByRole('dialog', { name: 'Search workspace' });
        await expect(searchDialog).toBeVisible();
        const searchInputs = await collectInputFontSizes(searchDialog);
        expect(searchInputs.length).toBeGreaterThan(0);
        for (const item of searchInputs) {
            expect(item.fontSize, `${viewport.width}x${viewport.height} Search ${item.tag} ${item.name}`).toBeGreaterThanOrEqual(16);
        }
        await page.keyboard.press('Escape');
        await expect(searchDialog).toBeHidden();

        if (isDrawerViewport) await page.locator('#wm-toggle').click();
        await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
        const captureDialog = page.getByRole('dialog', { name: 'Quick capture' });
        await expect(captureDialog).toBeVisible();
        await expect(captureDialog.locator('textarea').first()).toBeVisible();
        const captureInputs = await collectInputFontSizes(captureDialog);
        expect(captureInputs.length).toBeGreaterThan(0);
        for (const item of captureInputs) {
            expect(item.fontSize, `${viewport.width}x${viewport.height} Quick capture ${item.tag} ${item.name}`).toBeGreaterThanOrEqual(16);
        }
        await page.keyboard.press('Escape');
        await expect(captureDialog).toBeHidden();

        await page.goto('/wp-admin/admin.php?page=wp-mem#/wiki');
        await expect(page.locator('#wm-content')).toBeVisible();
        await expect(page.locator('#wm-content select, #wm-content input[type="search"]').first()).toBeVisible();
        const wikiInputs = await collectInputFontSizes(page.locator('#wm-content'));
        expect(wikiInputs.length).toBeGreaterThan(0);
        for (const item of wikiInputs) {
            expect(item.fontSize, `${viewport.width}x${viewport.height} Wiki ${item.tag} ${item.name}`).toBeGreaterThanOrEqual(16);
        }

        await page.goto(`/wp-admin/admin.php?page=wp-mem#/read/${docId}`);
        await expect(page.locator('#wm-content > article')).toBeVisible();
        await page.locator('#wm-page-options').click();
        await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
        const shareDialog = page.getByRole('dialog', { name: 'Share page' });
        await expect(shareDialog).toBeVisible();
        await expect(shareDialog.getByLabel('Email address')).toBeVisible();
        const shareInputs = await collectInputFontSizes(shareDialog);
        expect(shareInputs.length).toBeGreaterThan(0);
        for (const item of shareInputs) {
            expect(item.fontSize, `${viewport.width}x${viewport.height} Share ${item.tag} ${item.name}`).toBeGreaterThanOrEqual(16);
        }
        await page.keyboard.press('Escape');
        await expect(shareDialog).toBeHidden();
    }
});

test.describe('Coarse pointer landscape inputs', () => {
    test.use({ hasTouch: true, viewport: { width: 956, height: 440 } });

    test('#662 prevents iOS Safari input auto-zoom and keeps Account menu scrollable on coarse-pointer 956x440 landscape', async ({ page, site }) => {
        await site.open(page);
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const searchDialog = page.getByRole('dialog', { name: 'Search workspace' });
        await expect(searchDialog).toBeVisible();
        const searchInputs = await collectInputFontSizes(searchDialog);
        expect(searchInputs.length).toBeGreaterThan(0);
        for (const item of searchInputs) {
            expect(item.fontSize, `956x440 coarse ${item.tag} ${item.name}`).toBeGreaterThanOrEqual(16);
        }
        await page.keyboard.press('Escape');
        await expect(searchDialog).toBeHidden();

        const accountTrigger = page.locator('#wm-sidebar #wp-mem-account-control');
        await accountTrigger.click();
        const accountMenu = page.getByRole('menu', { name: 'Account menu' });
        await expect(accountMenu).toBeVisible();
        const popoverContent = accountMenu.locator('xpath=ancestor::div[contains(@class,"components-popover__content")]');
        const popoverBox = await popoverContent.boundingBox();
        expect(popoverBox).not.toBeNull();
        expect(popoverBox.y).toBeGreaterThanOrEqual(0);
        expect(popoverBox.y + popoverBox.height).toBeLessThanOrEqual(441);

        const logoutItem = accountMenu.getByRole('menuitem', { name: 'Log out', exact: true });
        await logoutItem.scrollIntoViewIfNeeded();
        await expect(logoutItem).toBeInViewport({ ratio: 1 });
        await logoutItem.click({ trial: true });

        const accountItem = accountMenu.getByRole('menuitem', { name: 'Account', exact: true });
        await accountItem.scrollIntoViewIfNeeded();
        await expect(accountItem).toBeInViewport({ ratio: 1 });
        await page.keyboard.press('Escape');

        await page.locator('#wm-sidebar #wp-mem-appearance-control').click();
        const appearanceMenu = page.getByRole('menu', { name: 'Appearance' });
        await expect(appearanceMenu).toBeVisible();
        for (const label of ['Light', 'Dark', 'System']) {
            await expect(appearanceMenu.getByRole('menuitemradio', { name: label, exact: true })).toBeInViewport({ ratio: 1 });
        }
    });
});

test('#662 keeps Account menu and Appearance popovers scrollable without viewport clipping on landscape and folded viewports', async ({ page, site }) => {
    await site.open(page);
    for (const viewport of [
        { width: 874, height: 402 },
        { width: 466, height: 678 },
    ]) {
        await page.setViewportSize(viewport);
        await page.locator('#wm-toggle').click();
        const drawer = page.getByRole('dialog', { name: 'Workspace' });
        await expect(drawer).toBeVisible();

        const accountTrigger = drawer.locator('#wp-mem-account-control');
        await expect(accountTrigger).toBeInViewport({ ratio: 1 });
        await accountTrigger.click();

        const accountMenu = drawer.getByRole('menu', { name: 'Account menu' });
        await expect(accountMenu).toBeVisible();
        const popoverContent = accountMenu.locator('xpath=ancestor::div[contains(@class,"components-popover__content")]');
        const popoverBox = await popoverContent.boundingBox();
        expect(popoverBox).not.toBeNull();
        expect(popoverBox.y).toBeGreaterThanOrEqual(0);
        expect(popoverBox.y + popoverBox.height).toBeLessThanOrEqual(viewport.height + 1);
        expect(popoverBox.x).toBeGreaterThanOrEqual(0);
        expect(popoverBox.x + popoverBox.width).toBeLessThanOrEqual(viewport.width + 1);

        const logoutItem = accountMenu.getByRole('menuitem', { name: 'Log out', exact: true });
        await logoutItem.scrollIntoViewIfNeeded();
        await expect(logoutItem).toBeInViewport({ ratio: 1 });
        await logoutItem.click({ trial: true });

        const accountItem = accountMenu.getByRole('menuitem', { name: 'Account', exact: true });
        await accountItem.scrollIntoViewIfNeeded();
        await expect(accountItem).toBeInViewport({ ratio: 1 });
        await accountItem.click();
        const accountDialog = page.getByRole('dialog', { name: 'Account' });
        await expect(accountDialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(accountDialog).toBeHidden();

        await page.locator('#wm-toggle').click();
        const appearanceTrigger = drawer.locator('#wp-mem-appearance-control');
        await expect(appearanceTrigger).toBeInViewport({ ratio: 1 });
        await appearanceTrigger.click();
        const appearanceMenu = drawer.getByRole('menu', { name: 'Appearance' });
        await expect(appearanceMenu).toBeVisible();
        for (const label of ['Light', 'Dark', 'System']) {
            await expect(appearanceMenu.getByRole('menuitemradio', { name: label, exact: true })).toBeInViewport({ ratio: 1 });
        }
        await page.keyboard.press('Escape');
        await page.keyboard.press('Escape');
        await expect(drawer).toBeHidden();
    }
});

test('#662 provides usable height and smooth scrolling in Quick capture and Search modals at 874x402 landscape', async ({ page, site }) => {
    for (let i = 1; i <= 8; i += 1) {
        await site.createPage(`Landscape Note ${i}`, `<p>Content for note ${i}.</p>`);
    }
    await site.open(page);
    await page.setViewportSize({ width: 874, height: 402 });

    await page.locator('#wm-toggle').click();
    await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
    const captureDialog = page.getByRole('dialog', { name: 'Quick capture' });
    await expect(captureDialog).toBeVisible();

    const captureMetrics = await captureDialog.evaluate((frame) => {
        const header = frame.querySelector('.components-modal__header');
        const content = frame.querySelector('.components-modal__content');
        const frameRect = frame.getBoundingClientRect();
        const headerRect = header.getBoundingClientRect();
        const contentRect = content.getBoundingClientRect();
        return {
            frameHeight: frameRect.height,
            frameTop: frameRect.top,
            frameBottom: frameRect.bottom,
            headerHeight: headerRect.height,
            contentHeight: contentRect.height,
            scrollHeight: content.scrollHeight,
            clientHeight: content.clientHeight,
            overflowY: getComputedStyle(content).overflowY,
        };
    });
    expect(captureMetrics.frameTop).toBeGreaterThanOrEqual(0);
    expect(captureMetrics.frameBottom).toBeLessThanOrEqual(403);
    expect(captureMetrics.headerHeight).toBeLessThanOrEqual(56);
    expect(captureMetrics.contentHeight).toBeGreaterThan(220);
    expect(captureMetrics.overflowY).toBe('auto');

    const submitButton = captureDialog.getByRole('button', { name: /Save/i }).first();
    await submitButton.scrollIntoViewIfNeeded();
    await expect(submitButton).toBeInViewport({ ratio: 1 });
    await page.keyboard.press('Escape');

    await page.locator('#wm-toggle').click();
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    const searchDialog = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(searchDialog).toBeVisible();
    await searchDialog.getByRole('searchbox', { name: 'Search' }).fill('Landscape Note');
    await expect(searchDialog.getByRole('menuitem', { name: /Landscape Note 8/ })).toBeVisible();

    const lastResult = searchDialog.getByRole('menuitem', { name: /Landscape Note 8/ });
    await lastResult.scrollIntoViewIfNeeded();
    await expect(lastResult).toBeInViewport({ ratio: 1 });
});

test('#662 enlarges compact sidebar icon touch targets to >= 36px across mobile viewports', async ({ page, site }) => {
    const parentId = await site.createPage('Engineering');
    await site.createPage('API Guide', '<p>Docs.</p>', { parent: parentId });
    await site.createPage('Private Draft', '<p>Note.</p>', { status: 'draft' });
    await site.post('/wp-mem/v1/tree/pin', { pageId: parentId, pinned: true });
    await site.post('/wp-mem/v1/databases', { title: 'Projects', visibility: 'workspace' });

    await site.open(page);
    for (const viewport of [
        { width: 402, height: 874 },
        { width: 874, height: 402 },
        { width: 466, height: 678 },
        { width: 626, height: 890 },
        { width: 890, height: 626 },
    ]) {
        const isDrawerViewport = viewport.width <= 600 || (viewport.width <= 900 && viewport.height <= 500);
        await page.setViewportSize(viewport);
        let sidebar;
        if (isDrawerViewport) {
            await page.locator('#wm-toggle').click();
            sidebar = page.getByRole('dialog', { name: 'Workspace' });
            await expect(sidebar).toBeVisible();
        } else {
            sidebar = page.locator('#wp-mem-root > #wm-sidebar');
            await expect(sidebar).toBeVisible();
        }

        const treeToggle = sidebar.locator('[data-wm-action="tree-toggle"]').first();
        await treeToggle.scrollIntoViewIfNeeded();
        const treeToggleBox = await treeToggle.boundingBox();
        expect(treeToggleBox).not.toBeNull();
        expect(treeToggleBox.width).toBeGreaterThanOrEqual(36);
        expect(treeToggleBox.height).toBeGreaterThanOrEqual(36);

        const favoriteStar = sidebar.getByRole('button', { name: /Remove from favorites — Engineering/ }).first();
        await favoriteStar.scrollIntoViewIfNeeded();
        const starBox = await favoriteStar.boundingBox();
        expect(starBox).not.toBeNull();
        expect(starBox.width).toBeGreaterThanOrEqual(36);
        expect(starBox.height).toBeGreaterThanOrEqual(36);

        const unpinStar = sidebar.getByRole('button', { name: 'Unpin Engineering' }).first();
        await unpinStar.scrollIntoViewIfNeeded();
        const unpinBox = await unpinStar.boundingBox();
        expect(unpinBox).not.toBeNull();
        expect(unpinBox.width).toBeGreaterThanOrEqual(36);
        expect(unpinBox.height).toBeGreaterThanOrEqual(36);

        const personalInfo = sidebar.getByRole('button', { name: 'Who can access Personal items?' });
        await personalInfo.scrollIntoViewIfNeeded();
        const infoBox = await personalInfo.boundingBox();
        expect(infoBox).not.toBeNull();
        expect(infoBox.width).toBeGreaterThanOrEqual(36);
        expect(infoBox.height).toBeGreaterThanOrEqual(36);

        const arrowBox = await sidebar.locator('.wm-personal .components-panel__arrow').boundingBox();
        expect(arrowBox).not.toBeNull();
        expect(infoBox.x + infoBox.width).toBeLessThan(arrowBox.x);

        const viewsButton = sidebar.getByRole('button', { name: 'Views for Projects' });
        await viewsButton.scrollIntoViewIfNeeded();
        const viewsBox = await viewsButton.boundingBox();
        expect(viewsBox).not.toBeNull();
        expect(viewsBox.width).toBeGreaterThanOrEqual(36);
        expect(viewsBox.height).toBeGreaterThanOrEqual(36);

        await personalInfo.scrollIntoViewIfNeeded();
        await personalInfo.click();
        const personalNote = page.locator('.wm-personal-note');
        await expect(personalNote).toBeVisible();
        const noteBox = await personalNote.boundingBox();
        expect(noteBox).not.toBeNull();
        expect(noteBox.x).toBeGreaterThanOrEqual(0);
        expect(noteBox.x + noteBox.width).toBeLessThanOrEqual(viewport.width + 1);
        expect(noteBox.y).toBeGreaterThanOrEqual(0);
        expect(noteBox.y + noteBox.height).toBeLessThanOrEqual(viewport.height + 1);
        await page.keyboard.press('Escape');
        if (isDrawerViewport) {
            await page.keyboard.press('Escape');
            await expect(sidebar).toBeHidden();
        }
    }
});
