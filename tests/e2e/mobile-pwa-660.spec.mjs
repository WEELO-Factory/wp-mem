import { test, expect, openAccountDialog } from './fixtures.mjs';

const picker = (page) => page.locator('#wm-admin').getByRole('button', { name: /Appearance/i });
const accountRequest = (url) => (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/account');

async function chooseAppearance(page, label) {
    await picker(page).click();
    const saved = page.waitForResponse(
        (response) => accountRequest(new URL(response.url())) && response.request().method() === 'POST',
    );
    await page.getByRole('menuitemradio', { name: label, exact: true }).click();
    expect((await saved).ok()).toBe(true);
    await expect(picker(page)).toHaveAccessibleName(new RegExp(label, 'i'));
}

async function assertPngResponse(request, url) {
    const response = await request.get(url, { maxRedirects: 0 });
    expect(response.status(), `Icon URL ${url}`).toBe(200);
    expect(response.headers()['content-type'] || '').toContain('image/png');
    const body = await response.body();
    expect(body.subarray(0, 8).toString('hex')).toBe('89504e470d0a1a0a');
}

test('#660 serves public Web App Manifest with standalone metadata and loadable PNG icons for signed-in and signed-out requests', async ({ page, site }) => {
    await site.createPage('Private Strategy Memo', '<!-- wp:paragraph --><p>Confidential</p><!-- /wp:paragraph -->', {
        status: 'private',
    });

    const visitor = await site.visitor();
    for (const [label, request] of [
        ['signed-in', page.request],
        ['signed-out', visitor.request],
    ]) {
        const response = await request.get('/?wp_mem_manifest=1', { maxRedirects: 0 });
        expect(response.status(), `${label} manifest status`).toBe(200);
        expect(response.headers()['content-type'] || '').toContain('application/manifest+json');
        expect(response.headers()['x-robots-tag'] || '').toContain('noindex, nofollow');

        const raw = await response.text();
        expect(raw).not.toContain('Private Strategy Memo');
        expect(raw).not.toContain('Confidential');

        const manifest = JSON.parse(raw);
        expect(Object.keys(manifest).sort()).toEqual([
            'background_color',
            'display',
            'icons',
            'name',
            'scope',
            'short_name',
            'start_url',
            'theme_color',
        ]);
        expect(manifest.display).toBe('standalone');
        expect(manifest.name).toBe('Test workspace');
        expect(manifest.short_name).toBe('Test workspace');
        expect(manifest.start_url.endsWith('/')).toBe(true);
        expect(manifest.scope).toBe(manifest.start_url);
        expect(manifest.background_color).toBe('#ffffff');
        expect(manifest.theme_color).toBe('#ffffff');
        expect(manifest.icons.length).toBeGreaterThanOrEqual(2);

        for (const icon of manifest.icons) {
            expect(icon.type).toBe('image/png');
            expect(icon.purpose).toBe('any');
            await assertPngResponse(request, icon.src);
        }
    }
});

test('#660 renders workspace PWA meta tags and syncs dynamic theme-color with Light, Dark, and System appearance', async ({ page, site }) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await site.open(page);

    await expect(page.locator('meta[name="viewport"]')).toHaveAttribute(
        'content',
        'width=device-width, initial-scale=1, viewport-fit=cover',
    );
    const manifestLink = page.locator('link[rel="manifest"]');
    await expect(manifestLink).toHaveAttribute('crossorigin', 'use-credentials');
    const manifestHref = await manifestLink.getAttribute('href');
    expect(manifestHref || '').toContain('wp_mem_manifest=1');

    await expect(page.locator('meta[name="apple-mobile-web-app-capable"]')).toHaveAttribute('content', 'yes');
    await expect(page.locator('meta[name="mobile-web-app-capable"]')).toHaveAttribute('content', 'yes');
    await expect(page.locator('meta[name="apple-mobile-web-app-status-bar-style"]')).toHaveAttribute(
        'content',
        'default',
    );
    await expect(page.locator('meta[name="apple-mobile-web-app-title"]')).toHaveAttribute('content', 'Test workspace');

    const touchIcon = page.locator('link[rel="apple-touch-icon"][sizes="180x180"]');
    await expect(touchIcon).toHaveCount(1);
    const touchIconHref = await touchIcon.getAttribute('href');
    expect(touchIconHref || '').toContain('assets/icons/icon-180.png');
    await assertPngResponse(page.request, touchIconHref);

    const swCount = await page.evaluate(async () => {
        if (!('serviceWorker' in navigator)) return 0;
        const regs = await navigator.serviceWorker.getRegistrations();
        return regs.length;
    });
    expect(swCount).toBe(0);

    const themeColor = page.locator('meta[name="theme-color"]');
    await expect(themeColor).toHaveCount(1);
    await expect(themeColor).toHaveAttribute('content', '#ffffff');

    await page.emulateMedia({ colorScheme: 'dark' });
    await expect(themeColor).toHaveAttribute('content', '#141517');

    await chooseAppearance(page, 'Light');
    await expect(themeColor).toHaveAttribute('content', '#ffffff');

    await page.emulateMedia({ colorScheme: 'light' });
    await chooseAppearance(page, 'Dark');
    await expect(themeColor).toHaveAttribute('content', '#141517');

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(themeColor).toHaveAttribute('content', '#141517');

    await page.emulateMedia({ contrast: 'more' });
    await expect(themeColor).toHaveAttribute('content', '#ffffff');
    await page.emulateMedia({ contrast: 'no-preference' });
    await expect(themeColor).toHaveAttribute('content', '#141517');

    const account = await openAccountDialog(page);
    await account.getByRole('button', { name: 'High contrast' }).click();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(themeColor).toHaveAttribute('content', '#ffffff');
});

test('#660 emits PWA Home Screen meta tags on wp-login.php for standalone re-authentication', async ({ site }) => {
    const visitor = await site.visitor();
    await visitor.goto('/wp-login.php');

    const manifestLink = visitor.locator('link[rel="manifest"]');
    await expect(manifestLink).toHaveAttribute('crossorigin', 'use-credentials');
    expect((await manifestLink.getAttribute('href')) || '').toContain('wp_mem_manifest=1');

    await expect(visitor.locator('meta[name="apple-mobile-web-app-capable"]')).toHaveAttribute('content', 'yes');
    await expect(visitor.locator('meta[name="mobile-web-app-capable"]')).toHaveAttribute('content', 'yes');
    await expect(visitor.locator('meta[name="apple-mobile-web-app-status-bar-style"]')).toHaveAttribute(
        'content',
        'default',
    );
    await expect(visitor.locator('meta[name="apple-mobile-web-app-title"]')).toHaveAttribute(
        'content',
        'Test workspace',
    );
    await expect(visitor.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#ffffff');

    const touchIcon = visitor.locator('link[rel="apple-touch-icon"][sizes="180x180"]');
    await expect(touchIcon).toHaveCount(1);
    const touchIconHref = await touchIcon.getAttribute('href');
    await assertPngResponse(visitor.request, touchIconHref);
});

test('#660 preserves safe-area viewport layout and overscroll ergonomics across mobile portrait and landscape sizes', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Mobile Field Notes',
        '<!-- wp:paragraph --><p>Checking portrait and landscape standalone layout ergonomics.</p><!-- /wp:paragraph -->',
    );

    const viewports = [
        { width: 402, height: 874 },
        { width: 874, height: 402 },
        { width: 466, height: 678 },
        { width: 626, height: 890 },
    ];

    for (const viewport of viewports) {
        await page.setViewportSize(viewport);
        await page.goto('/wp-admin/admin.php?page=wp-mem#/read/' + pageId);
        await expect(page.locator('#wm-content article')).toBeVisible();

        const layout = await page.evaluate(() => {
            const htmlStyle = getComputedStyle(document.documentElement);
            const bodyStyle = getComputedStyle(document.body);
            const content = document.querySelector('#wm-content');
            const toolbar = document.querySelector('#wp-mem-root .wm-toolbar');
            const toolbarRect = toolbar ? toolbar.getBoundingClientRect() : null;
            return {
                htmlOverscroll: htmlStyle.overscrollBehavior,
                bodyOverscroll: bodyStyle.overscrollBehavior,
                contentOverscrollY: content ? getComputedStyle(content).overscrollBehaviorY : '',
                scrollWidth: document.documentElement.scrollWidth,
                innerWidth: window.innerWidth,
                toolbarTop: toolbarRect ? toolbarRect.top : -1,
                toolbarBottom: toolbarRect ? toolbarRect.bottom : -1,
                toolbarWidth: toolbarRect ? toolbarRect.width : -1,
            };
        });

        expect(layout.htmlOverscroll, `viewport ${viewport.width}x${viewport.height}`).toBe('none');
        expect(layout.bodyOverscroll, `viewport ${viewport.width}x${viewport.height}`).toBe('none');
        expect(layout.contentOverscrollY, `viewport ${viewport.width}x${viewport.height}`).toBe('contain');
        expect(layout.scrollWidth, `no horizontal overflow at ${viewport.width}x${viewport.height}`).toBeLessThanOrEqual(
            layout.innerWidth,
        );
        expect(layout.toolbarTop).toBeGreaterThanOrEqual(0);
        expect(layout.toolbarBottom).toBeGreaterThan(layout.toolbarTop);
        expect(layout.toolbarWidth).toBeLessThanOrEqual(viewport.width);

        const isDrawerViewport = viewport.width <= 600 || (viewport.width <= 900 && viewport.height <= 500);
        if (isDrawerViewport) {
            const navButton = page.locator('#wp-mem-root .wm-toolbar button').first();
            await navButton.click();
            const drawer = page.locator('.wm-sidebar-modal');
            await expect(drawer).toBeVisible();
            await drawer.evaluate((el) => Promise.all(el.getAnimations().map((animation) => animation.finished)));

            const drawerMetrics = await page.evaluate(() => {
                const frame = document.querySelector('.wm-sidebar-modal');
                const destinations = document.querySelector('.wm-sidebar-modal .wm-destinations');
                const admin = document.querySelector('.wm-sidebar-modal #wm-admin');
                const frameRect = frame ? frame.getBoundingClientRect() : null;
                const adminRect = admin ? admin.getBoundingClientRect() : null;
                return {
                    destinationsOverscrollY: destinations ? getComputedStyle(destinations).overscrollBehaviorY : '',
                    frameTop: frameRect ? frameRect.top : -1,
                    frameBottom: frameRect ? frameRect.bottom : -1,
                    adminBottom: adminRect ? adminRect.bottom : -1,
                    innerHeight: window.innerHeight,
                };
            });

            expect(drawerMetrics.destinationsOverscrollY).toBe('contain');
            expect(drawerMetrics.frameTop).toBeGreaterThanOrEqual(0);
            expect(drawerMetrics.frameBottom).toBeLessThanOrEqual(drawerMetrics.innerHeight + 1);
            expect(drawerMetrics.adminBottom).toBeLessThanOrEqual(drawerMetrics.innerHeight + 1);

            await page.keyboard.press('Escape');
            await expect(drawer).toBeHidden();
        } else {
            await expect(page.locator('#wp-mem-root > #wm-sidebar')).toBeVisible();
            const railMetrics = await page.evaluate(() => {
                const destinations = document.querySelector('#wp-mem-root > #wm-sidebar .wm-destinations');
                const admin = document.querySelector('#wp-mem-root > #wm-sidebar #wm-admin');
                const adminRect = admin ? admin.getBoundingClientRect() : null;
                return {
                    destinationsOverscrollY: destinations ? getComputedStyle(destinations).overscrollBehaviorY : '',
                    adminBottom: adminRect ? adminRect.bottom : -1,
                    innerHeight: window.innerHeight,
                };
            });
            expect(railMetrics.destinationsOverscrollY).toBe('contain');
            expect(railMetrics.adminBottom).toBeLessThanOrEqual(railMetrics.innerHeight + 1);
        }
    }
});
