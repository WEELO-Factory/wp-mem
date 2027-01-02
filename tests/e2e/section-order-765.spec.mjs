import { test, expect } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function sectionOrder(page, surface) {
    return page
        .locator(`[data-wm-reorder-list="${surface}"] [data-wm-section]`)
        .evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-wm-section')));
}

async function dragHandleToSection(page, surface, sourceId, targetId, edge = 'top') {
    const handle = page.locator(`[data-wm-reorder-list="${surface}"] [data-wm-drag-handle="${sourceId}"]`);
    const target = page.locator(`[data-wm-reorder-list="${surface}"] [data-wm-section="${targetId}"]`);
    await expect(handle).toBeVisible();
    await expect(target).toBeVisible();
    await handle.scrollIntoViewIfNeeded();
    const hBox = await handle.boundingBox();
    const tBox = await target.boundingBox();
    expect(hBox).toBeTruthy();
    expect(tBox).toBeTruthy();
    const startX = hBox.x + hBox.width / 2;
    const startY = hBox.y + hBox.height / 2;
    const endX = tBox.x + tBox.width / 2;
    const endY = edge === 'top' ? tBox.y + Math.min(12, tBox.height * 0.2) : tBox.y + tBox.height - Math.min(12, tBox.height * 0.2);

    await page.mouse.move(startX, startY);
    await page.mouse.down();
    await page.mouse.move(startX, startY + 8, { steps: 3 });
    await page.mouse.move(endX, endY, { steps: 10 });
    await page.mouse.up();
}

async function longPressDragSection(page, surface, sourceId, targetId, edge = 'top', holdMs = 460) {
    const source = page.locator(`[data-wm-reorder-list="${surface}"] [data-wm-section="${sourceId}"]`);
    const target = page.locator(`[data-wm-reorder-list="${surface}"] [data-wm-section="${targetId}"]`);
    await expect(source).toBeVisible();
    await expect(target).toBeVisible();
    await source.scrollIntoViewIfNeeded();
    const sBox = await source.boundingBox();
    const tBox = await target.boundingBox();
    expect(sBox).toBeTruthy();
    expect(tBox).toBeTruthy();

    const startX = sBox.x + sBox.width / 2;
    const startY = sBox.y + Math.min(24, sBox.height / 2);
    const endX = tBox.x + tBox.width / 2;
    const endY = edge === 'top' ? tBox.y + Math.min(12, tBox.height * 0.2) : tBox.y + tBox.height - Math.min(12, tBox.height * 0.2);

    await source.evaluate(
        (el, { startX, startY }) => {
            el.dispatchEvent(
                new PointerEvent('pointerdown', {
                    bubbles: true,
                    cancelable: true,
                    pointerId: 11,
                    pointerType: 'touch',
                    isPrimary: true,
                    clientX: startX,
                    clientY: startY,
                })
            );
        },
        { startX, startY }
    );

    await page.waitForTimeout(holdMs);
    await expect(source).toHaveClass(/wm-is-dragging/);

    await page.evaluate(
        ({ startX, startY, endX, endY }) => {
            const steps = 8;
            for (let i = 1; i <= steps; i++) {
                const x = startX + ((endX - startX) * i) / steps;
                const y = startY + ((endY - startY) * i) / steps;
                window.dispatchEvent(
                    new PointerEvent('pointermove', {
                        bubbles: true,
                        cancelable: true,
                        pointerId: 11,
                        pointerType: 'touch',
                        isPrimary: true,
                        clientX: x,
                        clientY: y,
                    })
                );
            }
            window.dispatchEvent(
                new PointerEvent('pointerup', {
                    bubbles: true,
                    cancelable: true,
                    pointerId: 11,
                    pointerType: 'touch',
                    isPrimary: true,
                    clientX: endX,
                    clientY: endY,
                })
            );
        },
        { startX, startY, endX, endY }
    );
}

test('#765 reorders Home page sections via desktop drag handle and persists across reloads', async ({ page, site }) => {
    const pageId = await site.createPage('Roadmap Overview', BLOCK('Q1 milestones.'));
    await site.post('/wp-mem/v1/databases', {
        title: 'Launch Tasks',
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'] },
            { id: 'owner', name: 'Owner', type: 'person' },
        ],
    });
    await site.post('/wp-mem/v1/tree/visit', { pageId });

    await page.setViewportSize({ width: 1280, height: 1050 });
    await site.open(page, 'home');

    await expect.poll(() => sectionOrder(page, 'home')).toEqual([
        'assignments',
        'recents',
        'pages',
        'posts',
        'databases',
    ]);

    const saveReq = page.waitForResponse(
        (res) =>
            res.request().method() === 'POST' &&
            decodeURIComponent(res.url()).includes('/wp-mem/v1/section-order') &&
            res.status() === 200
    );
    await dragHandleToSection(page, 'home', 'databases', 'recents', 'top');
    await saveReq;

    await expect.poll(() => sectionOrder(page, 'home')).toEqual([
        'assignments',
        'databases',
        'recents',
        'pages',
        'posts',
    ]);

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect.poll(() => sectionOrder(page, 'home')).toEqual([
        'assignments',
        'databases',
        'recents',
        'pages',
        'posts',
    ]);

    await site.post('/wp-mem/v1/tree/pin', { pageId, pinned: true });
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect.poll(() => sectionOrder(page, 'home')).toEqual([
        'assignments',
        'databases',
        'recents',
        'favorites',
        'pages',
        'posts',
    ]);
});

test('#765 reorders Sidebar sections via desktop drag handle, preserves #wm-tree and panel state, and persists', async ({
    page,
    site,
}) => {
    const privateId = await site.createPage('Private Notes 765', BLOCK('Only me.'), { status: 'private' });
    const sharedId = await site.createPage('Team Handbook 765', BLOCK('Shared docs.'));
    await site.post('/wp-mem/v1/tree/pin', { pageId: sharedId, pinned: true });
    await site.post('/wp-mem/v1/tree/visit', { pageId: privateId });

    await page.setViewportSize({ width: 1280, height: 1050 });
    await site.open(page, 'home');

    await expect.poll(() => sectionOrder(page, 'sidebar')).toEqual([
        'create',
        'favorites',
        'recents',
        'personal',
        'shared',
        'databases',
    ]);

    const saveFirst = page.waitForResponse(
        (res) =>
            res.request().method() === 'POST' &&
            decodeURIComponent(res.url()).includes('/wp-mem/v1/section-order') &&
            res.status() === 200
    );
    await dragHandleToSection(page, 'sidebar', 'databases', 'create', 'top');
    await saveFirst;

    await expect.poll(() => sectionOrder(page, 'sidebar')).toEqual([
        'databases',
        'create',
        'favorites',
        'recents',
        'personal',
        'shared',
    ]);

    const saveSplit = page.waitForResponse(
        (res) =>
            res.request().method() === 'POST' &&
            decodeURIComponent(res.url()).includes('/wp-mem/v1/section-order') &&
            res.status() === 200
    );
    await dragHandleToSection(page, 'sidebar', 'databases', 'shared', 'top');
    await saveSplit;

    await expect.poll(() => sectionOrder(page, 'sidebar')).toEqual([
        'create',
        'favorites',
        'recents',
        'personal',
        'databases',
        'shared',
    ]);
    await expect(page.locator('#wm-tree [data-wm-action="tree-open"]', { hasText: 'Private Notes 765' })).toBeVisible();
    await expect(page.locator('#wm-tree [data-wm-action="tree-open"]', { hasText: 'Team Handbook 765' })).toBeVisible();

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect.poll(() => sectionOrder(page, 'sidebar')).toEqual([
        'create',
        'favorites',
        'recents',
        'personal',
        'databases',
        'shared',
    ]);
});

test('#765 supports mobile long-press-and-drag on Home and mobile Sidebar drawer without hijacking scroll', async ({
    browser,
    server,
    site,
}) => {
    const pageId = await site.createPage('Mobile Doc 765', BLOCK('Touch reorder test.'));
    await site.post('/wp-mem/v1/tree/visit', { pageId });

    const mobileContext = await browser.newContext({
        baseURL: server.url,
        viewport: { width: 382, height: 678 },
        hasTouch: true,
        isMobile: true,
    });
    try {
        const login = await mobileContext.request.post('/wp-login.php', {
            form: { log: 'admin', pwd: process.env.WP_MEM_E2E_PASSWORD },
            maxRedirects: 0,
        });
        expect(login.status()).toBe(302);
        const mobile = await mobileContext.newPage();
        await mobile.goto('/wp-admin/admin.php?page=wp-mem#/home');
        await expect(mobile.locator('#wm-content .wm-home-sections')).toBeVisible();

        const handleWidth = await mobile
            .locator('[data-wm-reorder-list="home"] [data-wm-drag-handle]')
            .first()
            .evaluate((el) => el.getBoundingClientRect().width);
        expect(handleWidth, 'Desktop drag handle stays hidden on coarse touch screens').toBeLessThanOrEqual(2);

        await expect.poll(() => sectionOrder(mobile, 'home')).toEqual(['recents', 'pages', 'posts']);
        const initialHome = await sectionOrder(mobile, 'home');

        const postsSection = mobile.locator('[data-wm-reorder-list="home"] [data-wm-section="posts"]');
        const pBox = await postsSection.boundingBox();
        await postsSection.evaluate(
            (el, { x, y }) => {
                el.dispatchEvent(
                    new PointerEvent('pointerdown', {
                        bubbles: true,
                        cancelable: true,
                        pointerId: 9,
                        pointerType: 'touch',
                        isPrimary: true,
                        clientX: x,
                        clientY: y,
                    })
                );
                window.dispatchEvent(
                    new PointerEvent('pointermove', {
                        bubbles: true,
                        cancelable: true,
                        pointerId: 9,
                        pointerType: 'touch',
                        isPrimary: true,
                        clientX: x,
                        clientY: y - 40,
                    })
                );
                window.dispatchEvent(
                    new PointerEvent('pointerup', {
                        bubbles: true,
                        cancelable: true,
                        pointerId: 9,
                        pointerType: 'touch',
                        isPrimary: true,
                        clientX: x,
                        clientY: y - 40,
                    })
                );
            },
            { x: pBox.x + 20, y: pBox.y + 20 }
        );
        expect(await sectionOrder(mobile, 'home'), 'Quick touch swipe cancels long press without reordering').toEqual(
            initialHome
        );

        const homeSave = mobile.waitForResponse(
            (res) =>
                res.request().method() === 'POST' &&
                decodeURIComponent(res.url()).includes('/wp-mem/v1/section-order') &&
                res.status() === 200
        );
        await longPressDragSection(mobile, 'home', 'posts', 'recents', 'top');
        await homeSave;
        await expect.poll(() => sectionOrder(mobile, 'home')).toEqual(['posts', 'recents', 'pages']);

        await mobile.locator('#wm-toggle').click();
        await expect(mobile.locator('.wm-sidebar-modal #wm-sidebar')).toBeVisible();
        await expect.poll(async () => (await sectionOrder(mobile, 'sidebar')).length).toBeGreaterThanOrEqual(4);
        const initialSidebar = await sectionOrder(mobile, 'sidebar');
        expect(initialSidebar[0]).toBe('create');
        expect(initialSidebar[initialSidebar.length - 1]).toBe('databases');

        const sidebarSave = mobile.waitForResponse(
            (res) =>
                res.request().method() === 'POST' &&
                decodeURIComponent(res.url()).includes('/wp-mem/v1/section-order') &&
                res.status() === 200
        );
        await longPressDragSection(mobile, 'sidebar', 'databases', 'create', 'top');
        await sidebarSave;
        await expect(mobile.locator('.wm-sidebar-modal #wm-sidebar')).toBeVisible();
        await expect.poll(async () => (await sectionOrder(mobile, 'sidebar'))[0]).toBe('databases');

        await mobile.reload();
        await expect(mobile.locator('#wm-content .wm-home-sections')).toBeVisible();
        await expect.poll(() => sectionOrder(mobile, 'home')).toEqual(['posts', 'recents', 'pages']);
    } finally {
        await mobileContext.close();
    }
});

test('#765 supports keyboard section reordering with cancel/commit and rolls back on save failure', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage('Keyboard Doc 765', BLOCK('Accessible reorder.'));
    await site.post('/wp-mem/v1/tree/visit', { pageId });

    await page.setViewportSize({ width: 1280, height: 1050 });
    await site.open(page, 'home');
    await expect.poll(() => sectionOrder(page, 'home')).toEqual(['recents', 'pages', 'posts']);

    const postsHandle = page.locator('[data-wm-reorder-list="home"] [data-wm-drag-handle="posts"]');
    await postsHandle.focus();
    await page.keyboard.press('Space');
    await expect(postsHandle).toHaveAttribute('aria-pressed', 'true');
    await page.keyboard.press('ArrowUp');
    expect(await sectionOrder(page, 'home')).toEqual(['recents', 'posts', 'pages']);

    await page.keyboard.press('Escape');
    await expect(postsHandle).toHaveAttribute('aria-pressed', 'false');
    expect(await sectionOrder(page, 'home')).toEqual(['recents', 'pages', 'posts']);

    await postsHandle.focus();
    await page.keyboard.press('Space');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    const saveReq = page.waitForResponse(
        (res) =>
            res.request().method() === 'POST' &&
            decodeURIComponent(res.url()).includes('/wp-mem/v1/section-order') &&
            res.status() === 200
    );
    await page.keyboard.press('Enter');
    await saveReq;
    expect(await sectionOrder(page, 'home')).toEqual(['posts', 'recents', 'pages']);

    await page.route(
        (url) => decodeURIComponent(url.toString()).includes('/wp-mem/v1/section-order'),
        async (route) => {
            await route.fulfill({ status: 500, json: { message: 'Temporary layout save failure.' } });
        },
        { times: 1 }
    );
    const pagesHandle = page.locator('[data-wm-reorder-list="home"] [data-wm-drag-handle="pages"]');
    await pagesHandle.focus();
    await page.keyboard.press('Alt+ArrowUp');
    await expect(page.locator('.wm-notifications')).toContainText('Temporary layout save failure.');
    await expect.poll(() => sectionOrder(page, 'home')).toEqual(['posts', 'recents', 'pages']);
});
