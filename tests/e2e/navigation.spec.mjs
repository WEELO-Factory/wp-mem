import { execFileSync } from 'node:child_process';
import { test, expect, openAccountDialog, openAccountMenu, openAndFocusDialog } from './fixtures.mjs';
import { runWikiInventoryScenario } from './wiki-inventory-497.mjs';
import { runWikiHomesScenario } from './wiki-homes-492.mjs';
import { checkClassicIndexSections, checkPrivateSectionSave, checkSectionMoves } from './wiki-sections-498.mjs';

function coreAdminIcons(server, slugs) {
    const php = [
        "$_SERVER['HTTP_HOST'] = '127.0.0.1';",
        "$_SERVER['SERVER_PORT'] = 80;",
        "$_SERVER['REQUEST_URI'] = '/';",
        "require 'wordpress/wp-load.php';",
        '$slugs = json_decode( $argv[1], true );',
        '$icons = array();',
        'foreach ( $slugs as $slug ) {',
        "  $name = WP_Icons_Registry::get_instance()->get_admin_icon_name_for_dashicon( 'dashicons-' . $slug );",
        '  $icons[ $slug ] = wp_get_icon( $name );',
        '}',
        'echo json_encode( $icons );',
    ].join('\n');
    return JSON.parse(
        execFileSync('php', ['-r', php, JSON.stringify(slugs)], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
            encoding: 'utf8',
        })
    );
}

async function renderedAdminIconTrees(page, core) {
    return page.evaluate((icons) => {
        const canonical = (node) => {
            if (node.nodeType === Node.TEXT_NODE) return node.textContent.trim() || null;
            if (node.nodeType !== Node.ELEMENT_NODE) return null;
            return {
                tag: node.localName,
                attrs: [...node.attributes]
                    .map((attr) => [attr.name.toLowerCase() === 'viewbox' ? 'viewbox' : attr.name, attr.value])
                    .sort(([a], [b]) => a.localeCompare(b)),
                children: [...node.childNodes].map(canonical).filter(Boolean),
            };
        };
        return Object.fromEntries(
            Object.entries(icons).map(([slug, html]) => {
                const doc = new DOMParser().parseFromString(
                    '<svg xmlns="http://www.w3.org/2000/svg">' + html + '</svg>',
                    'text/html'
                );
                const actual = document.getElementById('wp-mem-icon-' + slug);
                return [
                    slug,
                    {
                        actual: actual ? [...actual.childNodes].map(canonical).filter(Boolean) : null,
                        expected: [...doc.querySelector('svg').childNodes].map(canonical).filter(Boolean),
                    },
                ];
            })
        );
    }, core);
}

function sidebarPanel(page, title) {
    return page
        .locator('#wm-sidebar .components-panel__body')
        .filter({ has: page.locator('.components-panel__body-title', { hasText: new RegExp(`^${title}$`) }) });
}

function treeRow(page, title) {
    return page.locator('#wm-tree [data-wm-action="tree-open"]').filter({ hasText: new RegExp(`^${title}$`) });
}

function isTreeRequest(url) {
    return (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/tree');
}

function isPinRequest(url) {
    return (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/tree/pin');
}

// Take the real WordPress response now and deliver it after an intervening change.
async function holdNextTreeResponse(page, matches = isTreeRequest) {
    const captured = Promise.withResolvers();
    const release = Promise.withResolvers();
    await page.route(matches, async (route) => {
        const response = await route.fetch();
        captured.resolve();
        await release.promise;
        await route.fulfill({ response });
    }, { times: 1 });
    return { captured: captured.promise, release: release.resolve };
}

function adminIcon(slug) {
    return `svg[aria-hidden="true"] use[href="#wp-mem-icon-${slug}"]`;
}

async function reloadWorkspace(page) {
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
}

async function checkSidebarHeader(page) {
    const header = page.locator('#wm-sidebar > .wm-site');
    await expect(header).toBeVisible();
    // The toolbar can wrap as its actions load. Measure the shared grid row in one frame.
    const [toolbar, band, name, home] = await header.evaluate((site) => [
        document.querySelector('.wm-toolbar'),
        site,
        site.querySelector('strong'),
        document.querySelector('#wm-sidebar [data-wm-action="home"]'),
    ].map((element) => {
        const { y, height } = element.getBoundingClientRect();
        return { y, height };
    }));
    expect(band.y).toBe(toolbar.y);
    expect(band.height).toBe(toolbar.height);
    expect(Math.abs(name.y + name.height / 2 - (band.y + band.height / 2))).toBeLessThan(1);
    await expect(header).toHaveCSS('border-bottom-width', '0px');
    expect(home.y).toBeGreaterThanOrEqual(band.y + band.height);
}

async function checkSidebarFooter(page) {
    const footer = page.locator('#wm-admin');
    const buttons = footer.getByRole('button');
    const names = ['Account menu', 'wp-admin', 'Appearance: System', 'Help', 'Trash'];
    await expect(buttons).toHaveText(['', '', '', '', '']);
    for (const [i, name] of names.entries()) {
        await expect(buttons.nth(i)).toHaveAccessibleName(name);
        await expect(buttons.nth(i).locator('svg')).toBeVisible();
    }
    await expect(page.locator('#wm-sidebar [data-wm-action="appearance"]')).toHaveCount(1);
    await expect(page.locator('#wm-sidebar [data-wm-action="trash"]')).toHaveCount(1);
    await expect(footer.locator('[data-wm-action="trash"]').locator(adminIcon('trash'))).toBeVisible();
    // The solid WordPress mark should fit the other icons' 16px outlines, including in the drawer.
    const diameter = await buttons.nth(1).locator('svg').evaluate((svg) => svg.getBBox().width * svg.getScreenCTM().a);
    expect(diameter).toBeLessThanOrEqual(16);
    // Measure in one frame. A horizontal slide can introduce rounding errors in bounding box widths.
    const [box, profile, logo, appearance, help, trash] = await buttons.evaluateAll((items) =>
        [items[0].closest('#wm-admin'), ...items].map((item) => {
            const { x, y, width, height } = item.getBoundingClientRect();
            return { x, right: x + width, width, height, centerX: x + width / 2, centerY: y + height / 2 };
        })
    );
    expect(profile.right).toBeLessThanOrEqual(logo.x);
    expect(logo.right).toBeLessThan(appearance.x);
    expect(appearance.right).toBeLessThan(help.x);
    expect(help.right).toBeLessThanOrEqual(trash.x);
    expect(Math.abs(appearance.centerX - box.centerX)).toBeLessThan(1.5);
    expect(Math.abs((appearance.x - logo.right) - (help.x - appearance.right))).toBeLessThan(1.5);
    expect(appearance.x - logo.right).toBeGreaterThan(logo.x - profile.right);
    expect(help.x - appearance.right).toBeGreaterThan(trash.x - help.right);
    for (const button of [profile, logo, appearance, help, trash]) {
        expect(button.width).toBeCloseTo(profile.width, 4);
        expect(button.height).toBe(profile.height);
        expect(Math.abs(button.centerY - box.centerY)).toBeLessThan(2);
    }
}

async function chooseDarkWithKeyboard(page, scope = page) {
    const trigger = scope.locator('#wp-mem-appearance-control');
    const menu = scope.getByRole('menu', { name: 'Appearance' });
    const choices = menu.getByRole('menuitemradio');
    await expect(trigger).toBeInViewport({ ratio: 1 });
    await trigger.press('Enter');
    await expect(choices).toHaveText(['Light', 'Dark', 'System']);
    await expect(choices.last()).toBeChecked();
    await expect(choices.first()).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(trigger).toBeFocused();

    await trigger.press('Enter');
    await expect(choices.first()).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(choices.nth(1)).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(menu).toBeHidden();
    await expect(trigger).toBeFocused();
    await expect(trigger).toBeEnabled();
    await expect(trigger).toHaveAccessibleName('Appearance: Dark');
    await expect(page.locator('html')).toHaveAttribute('data-wp-mem-appearance', 'dark');
}


test('#29 orders workspace navigation and keeps a single permission-aware account menu', async ({ page, site }) => {
    const id = await site.createPage('Shared handbook');
    await site.createPage('Private notes', '', { status: 'draft' });
    await site.post('/wp-mem/v1/tree/pin', { pageId: id, pinned: true });
    await site.post('/wp-mem/v1/tree/visit', { pageId: id });
    await site.open(page);
    const nav = page.locator('#wm-sidebar');
    await expect(nav.locator('strong').first()).toHaveText('Test workspace');
    await checkSidebarHeader(page);
    const destinations = ['Home', 'Inbox', 'Search workspace'];
    await expect(nav.locator('.wm-nav')).toHaveCount(1);
    await expect(nav.locator('[data-wm-action="wiki"], [data-wm-action="wiki-home"]')).toHaveCount(0);
    await expect(nav.locator('.wm-nav > button, .components-panel__body-title button')).toHaveText([
        'Home', 'Quick capture', 'Inbox', 'Search workspace', 'Create', 'Favorites', 'Recent', 'Personal', 'Shared', 'Databases',
    ]);
    await expect(sidebarPanel(page, 'Create').locator('[data-wm-action]')).toHaveText([
        'New page', 'New post', 'New database',
    ]);
    await expect(nav.locator('[data-wm-action="new-database"]')).toHaveCount(1);
    const createToggle = nav.getByRole('button', { name: 'Create', exact: true });
    await createToggle.click();
    await expect(nav.locator('[data-wm-action="new-database"]')).toBeHidden();
    await expect(sidebarPanel(page, 'Databases').getByText('All databases')).toBeVisible();
    await createToggle.click();
    await expect(nav.locator('[data-wm-action="new-database"]')).toBeVisible();
    await expect(nav.getByText('High contrast')).toHaveCount(0);
    await checkSidebarFooter(page);
    await chooseDarkWithKeyboard(page);
    await page.locator('#wm-toggle').click();
    await expect(nav).toHaveCount(0);
    await page.locator('#wm-toggle').click();
    await expect(nav.getByRole('button', { name: 'Appearance: Dark' })).toBeVisible();
    await expect(page.locator('html')).toHaveAttribute('data-wp-mem-appearance', 'dark');
    const toggle = nav.locator('#wp-mem-account-control');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    const menu = await openAccountMenu(page);
    await expect(menu.locator('[data-wm-action="admin"]').locator(adminIcon('admin-settings'))).toBeVisible();
    await expect(menu.locator('[data-wm-action="roles"]').locator(adminIcon('admin-users'))).toBeVisible();
    await expect(menu.getByRole('group', { name: 'admin - @admin' })).toBeVisible();
    await expect(menu.getByText('admin - @admin', { exact: true })).toBeVisible();
    await expect(menu.getByRole('menuitem')).toHaveText([
        'Account', 'Devices & sessions', 'Two-factor sign-in (Off)', 'Reset password', 'Import', 'Export workspace',
        'Backup & restore', 'Administration', 'Roles & access', 'Guests', 'Transfer ownership', 'Log out',
    ]);
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(toggle).toBeFocused();
    await openAccountDialog(page);
    await page.keyboard.press('Escape');
    await expect(toggle).toBeFocused();

    const reader = await site.login('reader');
    await site.open(reader);
    await checkSidebarFooter(reader);
    await expect(sidebarPanel(reader, 'Create')).toHaveCount(0);
    await expect((await openAccountMenu(reader)).getByRole('menuitem')).toHaveText([
        'Account', 'Devices & sessions', 'Two-factor sign-in (Off)', 'Reset password', 'Roles & access', 'Log out',
    ]);
    await reader.keyboard.press('Escape');
    await reader.setViewportSize({ width: 375, height: 600 });
    await reader.locator('#wm-toggle').click();
    const drawer = reader.getByRole('dialog', { name: 'Workspace', exact: true });
    await expect(drawer.locator('.wm-nav > button')).toHaveText(destinations);
    await expect(drawer.locator('[data-wm-action="wiki"], [data-wm-action="wiki-home"]')).toHaveCount(0);
    await drawer.getByRole('button', { name: 'Home', exact: true }).press('ArrowDown');
    await expect(drawer.getByRole('button', { name: 'Inbox', exact: true })).toBeFocused();
    await reader.keyboard.press('Enter');
    await expect(drawer).toBeHidden();
    await expect(reader.getByRole('heading', { name: 'Inbox', level: 1 })).toBeVisible();

    await site.post('/wp/v2/users', {
        username: 'writer', email: 'writer@example.test',
        password: process.env.WP_MEM_E2E_PASSWORD, roles: ['author'],
    });
    const author = await site.login('writer');
    await author.goto('/');
    const writerNav = author.locator('#wm-sidebar');
    await expect(writerNav.getByText('All databases', { exact: true })).toBeVisible();
    await expect(sidebarPanel(author, 'Create')).toHaveCount(0);
    await expect(writerNav.locator('.wm-nav > button')).toHaveText([...destinations, 'New post']);
    await writerNav.getByRole('button', { name: 'New post', exact: true }).click();
    await expect(author).toHaveURL(/#\/new-post/);
});

for (const width of [1440, 375]) {
    test(`#615 follows sidebar order by keyboard with and without Quick capture at ${width}px`, async ({ page, site }) => {
        async function checkNavigation(user, destinations) {
            await site.open(user);
            await user.setViewportSize({ width, height: 800 });
            if (width === 375) await user.locator('#wm-toggle').click();
            const buttons = user.locator('#wm-sidebar .wm-nav > button');
            await expect(buttons).toHaveText(destinations);
            await buttons.first().focus();
            for (let i = 1; i < destinations.length; i++) {
                await user.keyboard.press('ArrowDown');
                await expect(buttons.nth(i)).toBeFocused();
            }
        }

        await checkNavigation(page, ['Home', 'Quick capture', 'Inbox', 'Search workspace']);
        const capture = page.locator('#wm-sidebar [data-wm-action="capture"]');
        await expect(capture).toHaveCount(1);
        await capture.press('Enter');
        await expect(page.getByRole('dialog', { name: 'Quick capture' })).toBeVisible();

        const reader = await site.login('reader');
        await checkNavigation(reader, ['Home', 'Inbox', 'Search workspace']);
        await expect(reader.locator('#wm-sidebar [data-wm-action="capture"]')).toHaveCount(0);
        await reader.keyboard.press('Enter');
        await expect(reader.getByRole('dialog', { name: 'Search workspace' })).toBeVisible();
    });
}

test('#17 opens the account menu and returns from a dialog with the keyboard on a narrow screen', async ({ page, site }) => {
    await site.open(page);
    // A previous desktop popover must not leave the drawer menu in an aria-hidden portal.
    await openAccountMenu(page);
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 375, height: 600 });
    const opener = page.locator('#wm-toggle');
    await expect(opener).toHaveAttribute('aria-expanded', 'false');
    await opener.click();
    const trigger = page.locator('#wm-sidebar #wp-mem-account-control');
    await expect(trigger).toBeInViewport({ ratio: 1 });
    await checkSidebarFooter(page);
    const drawerDialog = page.getByRole('dialog', { name: 'Workspace' });
    await chooseDarkWithKeyboard(page, drawerDialog);
    await openAndFocusDialog(
        page,
        () => page.locator('#wm-admin').getByRole('button', { name: 'Trash', exact: true }).press('Enter'),
        { name: 'Trash' }
    );
    await expect(page.locator('#wm-sidebar')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(opener).toBeFocused();
    await opener.click();
    await expect(drawerDialog.getByRole('button', { name: 'Appearance: Dark' })).toBeVisible();
    await trigger.press('Enter');
    const menu = page.getByRole('dialog', { name: 'Workspace' }).getByRole('menu', { name: 'Account menu' });
    await expect(menu.getByRole('menuitem').first()).toBeFocused();
    await expect(menu.getByText('admin - @admin', { exact: true })).toBeInViewport();
    await page.keyboard.press('ArrowDown');
    await expect(menu.getByRole('menuitem', { name: 'Devices & sessions' })).toBeFocused();
    const dialog = await openAndFocusDialog(
        page,
        () => page.keyboard.press('Enter'),
        { name: 'Devices & sessions' }
    );
    await expect(page.locator('#wm-sidebar')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(opener).toBeFocused();
    await page.setViewportSize({ width: 667, height: 320 });
    await opener.click();
    await expect(page.locator('#wm-sidebar [data-wm-action="home"]')).toBeInViewport({ ratio: 1 });
    await expect(trigger).toBeInViewport({ ratio: 1 });
    await trigger.click();
    await menu.getByRole('menuitem', { name: 'Log out' }).scrollIntoViewIfNeeded();
    await expect(menu.getByRole('menuitem', { name: 'Log out' })).toBeInViewport({ ratio: 1 });
});

test('#29 expands and collapses sidebar branches and persists state across reloads', async ({ page, site }) => {
    const engId = await site.createPage('Engineering');
    await site.createPage('API Guide', '<p>Endpoint reference.</p>', { parent: engId });
    const designId = await site.createPage('Design');
    const briefId = await site.createPage('Design Brief', '<p>Visual direction.</p>', { parent: designId });

    await site.open(page, `read/${briefId}`);

    await expect(page.locator('#wm-content h1')).toHaveText('Design Brief');
    await expect(treeRow(page, 'Design Brief')).toBeVisible();
    await expect(treeRow(page, 'Design Brief')).toHaveAttribute('aria-pressed', 'true');
    await expect(treeRow(page, 'API Guide')).toHaveCount(0);

    const expandEng = page.getByRole('button', { name: 'Expand Engineering' });
    await expect(expandEng).toHaveAttribute('aria-expanded', 'false');
    await expandEng.click();

    await expect(treeRow(page, 'API Guide')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Collapse Engineering' })).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#wm-content h1')).toHaveText('Design Brief');

    await reloadWorkspace(page);
    await expect(treeRow(page, 'API Guide')).toBeVisible();
    await expect(treeRow(page, 'Design Brief')).toBeVisible();
    await expect(treeRow(page, 'Design Brief')).toHaveAttribute('aria-pressed', 'true');

    await page.getByRole('button', { name: 'Collapse Engineering' }).click();
    await expect(treeRow(page, 'API Guide')).toHaveCount(0);
    await expect(treeRow(page, 'Design Brief')).toBeVisible();
    await expect(treeRow(page, 'Design Brief')).toHaveAttribute('aria-pressed', 'true');

    await reloadWorkspace(page);
    await expect(treeRow(page, 'API Guide')).toHaveCount(0);
    await expect(treeRow(page, 'Design Brief')).toBeVisible();
});

test('#29 auto-expands collapsed ancestors when opening a deeply nested page', async ({ page, site }) => {
    const siteName = 'Engineering and design projects for the international operations team';
    await site.post('/wp/v2/settings', { title: siteName });
    const engId = await site.createPage('Engineering');
    const q2Id = await site.createPage('Q2 Launch', '', { parent: engId });
    const rolloutId = await site.createPage('Rollout Checklist', '<p>Final steps.</p>', { parent: q2Id });

    await site.open(page, 'home');
    await expect(treeRow(page, 'Engineering')).toBeVisible();
    await expect(treeRow(page, 'Q2 Launch')).toHaveCount(0);
    await expect(treeRow(page, 'Rollout Checklist')).toHaveCount(0);

    await site.open(page, `read/${rolloutId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Rollout Checklist');
    await expect(page.getByRole('button', { name: 'Collapse Engineering' })).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByRole('button', { name: 'Collapse Q2 Launch' })).toHaveAttribute('aria-expanded', 'true');
    await expect(treeRow(page, 'Rollout Checklist')).toBeVisible();
    await expect(treeRow(page, 'Rollout Checklist')).toHaveAttribute('aria-pressed', 'true');

    await page.setViewportSize({ width: 1024, height: 640 });
    await expect(page.locator('#wm-breadcrumbs button')).toHaveCount(2);
    await expect(page.locator('.wm-toolbar').getByRole('button', { name: 'Share', exact: true })).toBeVisible();
    await checkSidebarHeader(page);
    const name = page.locator('#wm-sidebar .wm-site strong');
    await expect(name).toHaveAttribute('title', siteName);
    await expect(name).toHaveCSS('text-overflow', 'ellipsis');
    expect(await name.evaluate((el) => el.scrollWidth > el.clientWidth)).toBe(true);
    for (const selector of ['#wm-breadcrumbs', '#wm-sidebar .wm-destinations']) {
        expect(await page.locator(selector).evaluate((el) => el.scrollWidth <= el.clientWidth), selector).toBe(true);
    }
    const destinations = page.locator('#wm-sidebar .wm-destinations');
    await destinations.evaluate((el) => { el.scrollTop = el.scrollHeight; });
    expect(await destinations.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
    await expect(name).toBeInViewport({ ratio: 1 });
    await expect(page.locator('#wm-admin')).toBeInViewport({ ratio: 1 });
});

test('#29 keeps sidebar branch state per user and hides restricted pages from readers', async ({ page, site }) => {
    const engId = await site.createPage('Engineering');
    await site.createPage('API Guide', '', { parent: engId });
    const opsId = await site.createPage('Operations');
    await site.createPage('Runbook', '', { parent: opsId });
    await site.createPage('Executive Plan', '<p>Confidential.</p>', { status: 'private' });

    await site.open(page, 'home');
    await expect(treeRow(page, 'Executive Plan')).toBeVisible();
    await page.getByRole('button', { name: 'Expand Engineering' }).click();
    await expect(treeRow(page, 'API Guide')).toBeVisible();
    await expect(treeRow(page, 'Runbook')).toHaveCount(0);

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');

    await expect(treeRow(readerPage, 'Engineering')).toBeVisible();
    await expect(treeRow(readerPage, 'Executive Plan')).toHaveCount(0);
    await expect(treeRow(readerPage, 'API Guide')).toHaveCount(0);

    await readerPage.getByRole('button', { name: 'Expand Operations' }).click();
    await expect(treeRow(readerPage, 'Runbook')).toBeVisible();

    await reloadWorkspace(page);
    await expect(treeRow(page, 'API Guide')).toBeVisible();
    await expect(treeRow(page, 'Runbook')).toHaveCount(0);
});

test('#29 handles keyboard disclosure, collapsing an active ancestor without reversing saved state, and highlighting a newly saved subpage', async ({
    page,
    site,
}) => {
    const engId = await site.createPage('Engineering');
    await site.createPage('API Guide', '<p>Endpoint reference.</p>', { parent: engId });
    const designId = await site.createPage('Design');
    const briefId = await site.createPage('Design Brief', '<p>Visual direction.</p>', { parent: designId });

    await test.step('Focus collapsed parent and press Right/Left to expand/collapse without moving focus.', async () => {
        await site.open(page, 'home');
        const engBtn = treeRow(page, 'Engineering');
        await engBtn.focus();
        await expect(engBtn).toBeFocused();
        await page.keyboard.press('ArrowRight');
        await expect(treeRow(page, 'API Guide')).toBeVisible();
        await expect(engBtn).toBeFocused();
        await page.keyboard.press('ArrowLeft');
        await expect(treeRow(page, 'API Guide')).toHaveCount(0);
        await expect(engBtn).toBeFocused();

    });
    await test.step('Open nested child (auto-expanding Design), then click Collapse Design:', async () => {
        //    branch collapses immediately and does NOT save Design as expanded.
        await site.open(page, `read/${briefId}`);
        await expect(treeRow(page, 'Design Brief')).toBeVisible();
        await expect(treeRow(page, 'Design Brief')).toHaveAttribute('aria-pressed', 'true');
        await page.getByRole('button', { name: 'Collapse Design' }).click();
        await expect(treeRow(page, 'Design Brief')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Expand Design' })).toHaveAttribute('aria-expanded', 'false');

        await site.open(page, 'home');
        await reloadWorkspace(page);
        await expect(treeRow(page, 'Design Brief')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Expand Design' })).toHaveAttribute('aria-expanded', 'false');

    });
    let readerPage;
    await test.step('Second user retains separate expanded state after reload.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, 'home');
        await readerPage.getByRole('button', { name: 'Expand Design' }).click();
        await expect(treeRow(readerPage, 'Design Brief')).toBeVisible();
        await reloadWorkspace(readerPage);
        await expect(treeRow(readerPage, 'Design Brief')).toBeVisible();
        await reloadWorkspace(page);
        await expect(treeRow(page, 'Design Brief')).toHaveCount(0);

    });
    let editorFrame;
    let canvas;
    await test.step('Create and save a subpage: newly saved subpage is highlighted instead of its parent.', async () => {
        await site.open(page, `read/${engId}`);
        await page.getByRole('button', { name: 'New subpage', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`#/new/${engId}$`));
        editorFrame = page.frameLocator('iframe.wm-editor');
        canvas = editorFrame.frameLocator('iframe[name="editor-canvas"]');
        const titleBox = canvas.getByRole('textbox', { name: 'Add title' });
        await expect(titleBox).toBeVisible({ timeout: 20_000 });
        await titleBox.click();
        await titleBox.fill('Subpage Alpha');
        await page.locator('#wm-page-actions').getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Page saved.');
        await expect(page).toHaveURL(/#\/edit\/\d+$/);
        await expect(treeRow(page, 'Subpage Alpha')).toBeVisible();
        await expect(treeRow(page, 'Subpage Alpha')).toHaveAttribute('aria-pressed', 'true');
        await expect(treeRow(page, 'Engineering')).toHaveAttribute('aria-pressed', 'false');
    });
});


const personalNote = 'Unshared drafts and private items. Site Administrators and Editors can still access them through their WordPress role.';

test.describe('Personal section on touch screens', () => {
    test.use({ hasTouch: true, viewport: { width: 320, height: 640 } });

    test('#30 shows the access note on tap without expanding Personal or closing the drawer', async ({ page, site }) => {
        await site.createPage('My draft', '', { status: 'draft' });
        await site.createPage('Shared handbook');
        await page.goto('/');
        await page.locator('#wm-toggle').tap();
        const panel = sidebarPanel(page, 'Personal');
        const toggle = panel.getByRole('button', { name: 'Personal', exact: true });
        const info = panel.getByRole('button', { name: 'Who can access Personal items?' });
        await toggle.tap();
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await info.tap();
        const note = page.getByText(personalNote, { exact: true });
        await expect(note).toBeInViewport({ ratio: 1 });
        await note.tap({ trial: true });
        await info.tap();
        await expect(note).toBeHidden();
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    });
});

test('#30 guides a reader from an empty workspace to shared pages without revealing private material', async ({ site }) => {
    const handoff = await site.createPage('Instructor handoff', 'Unpublished outline', { status: 'draft' });
    await site.post('/wp-mem/v1/databases', { title: 'Private roster', visibility: 'private' });
    const privateWikiRoot = await site.createPage('Private Instructor Wiki', '<p>Staff only hub.</p>', { status: 'private' });
    await site.createPage('Private Teaching Policy', '<p>Internal rules.</p>', {
        status: 'private',
        parent: privateWikiRoot,
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: privateWikiRoot });
    const reader = await site.login('reader');
    await site.open(reader);
    const content = reader.locator('#wm-content');
    const restricted = /Instructor handoff|Unpublished outline|Private roster|Private Instructor Wiki|Private Teaching Policy/;
    await expect(content).toContainText('under Shared in the sidebar');
    await expect(content).toContainText('Ask the page owner');
    await expect(content).toContainText('ask a site administrator for access');
    await expect(content.getByRole('button', { name: 'All databases' })).toHaveCount(0);
    await expect(reader.locator('body')).not.toContainText(restricted);

    await content.getByRole('button', { name: 'Search workspace' }).click();
    const dialog = reader.getByRole('dialog', { name: 'Search workspace' });
    const search = dialog.getByRole('searchbox');
    const results = dialog.getByRole('menu', { name: 'Results and actions' });
    await expect(dialog).toContainText('No matching results.');
    await expect(dialog).toContainText('Team Wiki is unavailable');
    await expect(dialog).toContainText('Ask the page owner');
    await expect(results.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
    await expect(dialog).not.toContainText(restricted);
    await search.fill('instructor');
    await expect(dialog).toContainText('No matching results.');
    await expect(dialog).toContainText('Team Wiki is unavailable');
    await expect(dialog).toContainText('Ask the page owner');
    await expect(results.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
    await expect(dialog).not.toContainText(restricted);
    await search.clear();
    await expect(dialog).toContainText('Team Wiki is unavailable');
    await expect(dialog).toContainText('Ask the page owner');
    await expect(results.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);

    await test.step('The first grant arrives while Search is open and the sidebar is still empty.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${handoff}/grants`, { user_id: 3, level: 'view' });
        await search.fill('unmatched457');
        await expect(results.getByRole('menuitem', { name: /Instructor handoff/ })).toBeVisible();
        await expect(dialog).not.toContainText('Private Instructor Wiki');
        await search.press('Escape');

        await sidebarPanel(reader, 'Databases').getByText('All databases', { exact: true }).click();
        await expect(content).toContainText('ask a site administrator for access');
        await expect(content).not.toContainText(restricted);
        await expect(content.getByRole('button', { name: 'New database' })).toHaveCount(0);

        await site.open(reader);
        await reloadWorkspace(reader);
        await expect(sidebarPanel(reader, 'Shared')).toContainText('Instructor handoff');
        await expect(content).toContainText('Instructor handoff');
        await expect(content).not.toContainText('Ask the page owner');
        await expect(reader.locator('body')).not.toContainText('Private roster');
        await content.getByRole('button', { name: 'Search workspace' }).click();
        await search.fill('instructor');
        await expect(dialog.getByRole('menuitem', { name: /Instructor handoff/ })).toBeVisible();
        await expect(dialog).not.toContainText('Ask the page owner');
    });
});

test('#30 separates personal drafts from shared pages in the sidebar for each user', async ({ page, site }) => {
    await site.createPage('Draft Memo', '<p>Admin private notes.</p>', { status: 'draft' });
    await site.createPage('Q3 Launch', '<p>Shared roadmap.</p>');
    await site.createPage('Editor Scratchpad', '<p>Editor private draft.</p>', { status: 'draft', author: 2 });

    await site.open(page, 'home');
    const adminPersonal = sidebarPanel(page, 'Personal');
    const adminShared = sidebarPanel(page, 'Shared');
    await expect(adminPersonal.getByRole('button', { name: 'Draft Memo', exact: true })).toBeVisible();
    await expect(adminPersonal.getByRole('button', { name: 'Q3 Launch', exact: true })).toHaveCount(0);
    await expect(adminShared.getByRole('button', { name: 'Q3 Launch', exact: true })).toBeVisible();
    await expect(adminShared.getByRole('button', { name: 'Editor Scratchpad', exact: true })).toHaveCount(0);
    await expect(adminShared.getByRole('button', { name: 'Draft Memo', exact: true })).toHaveCount(0);

    const editorPage = await site.login('editor');
    await site.open(editorPage, 'home');
    const editorPersonal = sidebarPanel(editorPage, 'Personal');
    const editorShared = sidebarPanel(editorPage, 'Shared');
    await expect(editorPersonal.getByRole('button', { name: 'Editor Scratchpad', exact: true })).toBeVisible();
    await expect(editorPersonal.getByRole('button', { name: 'Draft Memo', exact: true })).toHaveCount(0);
    await expect(editorShared.getByRole('button', { name: 'Q3 Launch', exact: true })).toBeVisible();
    await expect(editorShared.getByRole('button', { name: 'Draft Memo', exact: true })).toHaveCount(0);
    await expect(editorPage.locator('#wm-sidebar')).not.toContainText('Draft Memo');

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');
    const readerShared = sidebarPanel(readerPage, 'Shared');
    await expect(readerShared.getByRole('button', { name: 'Q3 Launch', exact: true })).toBeVisible();
    await expect(sidebarPanel(readerPage, 'Personal')).toHaveCount(0);
    await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Draft Memo');
    await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Editor Scratchpad');
});

test('#30 moves a personal draft into Shared when shared with another user and back when revoked', async ({
    page,
    site,
}) => {
    const draftId = await site.createPage('Draft Memo', '<p>Early outline.</p>', { status: 'draft' });
    await site.createPage('Q3 Launch', '<p>Shared plan.</p>');

    await site.open(page, `read/${draftId}`);
    await expect(sidebarPanel(page, 'Personal').getByRole('button', { name: 'Draft Memo', exact: true })).toBeVisible();
    await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Draft Memo', exact: true })).toHaveCount(0);

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');
    await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Draft Memo');

    await page.getByRole('button', { name: 'Share', exact: true }).click();
    const shareModal = page.getByRole('dialog', { name: 'Share page' });
    await expect(shareModal).toBeVisible();
    await shareModal.getByLabel('Email address').fill('reader@example.test');
    await shareModal.getByRole('button', { name: 'Invite', exact: true }).click();

    const linkInput = shareModal.getByLabel('Copy this link before closing');
    await expect(linkInput).toBeVisible();
    const inviteUrl = await linkInput.inputValue();
    await shareModal.getByRole('button', { name: 'Close' }).click();

    await readerPage.goto(inviteUrl);
    await expect(readerPage.locator('#wm-sidebar')).toBeVisible();
    await expect(readerPage.locator('#wm-content h1')).toHaveText('Draft Memo');
    await expect(
        sidebarPanel(readerPage, 'Shared').getByRole('button', { name: 'Draft Memo', exact: true })
    ).toBeVisible();
    await expect(
        sidebarPanel(readerPage, 'Shared').getByRole('button', { name: 'Q3 Launch', exact: true })
    ).toBeVisible();

    await reloadWorkspace(page);
    await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Draft Memo', exact: true })).toBeVisible();
    await expect(sidebarPanel(page, 'Personal').getByRole('button', { name: 'Draft Memo', exact: true })).toHaveCount(
        0
    );

    await page.getByRole('button', { name: 'Share', exact: true }).click();
    const revokeModal = page.getByRole('dialog', { name: 'Share page' });
    await expect(revokeModal).toBeVisible();
    const grantRow = revokeModal.getByText('reader · view', { exact: true }).locator('..');
    await grantRow.getByRole('button', { name: 'Revoke', exact: true }).click();
    await expect(revokeModal.getByText('reader · view', { exact: true })).toHaveCount(0);
    await revokeModal.getByRole('button', { name: 'Close' }).click();

    await expect(sidebarPanel(page, 'Personal').getByRole('button', { name: 'Draft Memo', exact: true })).toBeVisible();
    await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Draft Memo', exact: true })).toHaveCount(0);

    await site.open(readerPage, 'home');
    await reloadWorkspace(readerPage);
    await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Draft Memo');
    await expect(
        sidebarPanel(readerPage, 'Shared').getByRole('button', { name: 'Q3 Launch', exact: true })
    ).toBeVisible();
});

test('#30 moves Personal pages to Shared on live share links, honors independent grants, hides private ancestors, and explains WordPress roles', async ({
    page,
    site,
}) => {
    const privateParentId = await site.createPage('Private Parent Vault', '<p>Hidden parent.</p>', {
        status: 'private',
    });
    const draftId = await site.createPage('Link Shared Brief', '<p>Draft shared by link.</p>', {
        status: 'draft',
        parent: privateParentId,
    });
    await site.createPage('Owner Private Note', '<p>Unshared private note.</p>', { status: 'private' });

    await site.open(page, 'home');
    const adminPersonal = sidebarPanel(page, 'Personal');
    const info = adminPersonal.getByRole('button', { name: 'Who can access Personal items?' });
    const tooltip = page.getByRole('tooltip').filter({ hasText: personalNote });
    await expect(sidebarPanel(page, 'Create').getByRole('button', { name: 'New database' })).toBeVisible();
    await expect(adminPersonal.getByText(personalNote)).toBeHidden();
    await info.hover();
    await expect(tooltip).toBeVisible();
    await expect(tooltip).toBeInViewport({ ratio: 1 });
    const toggle = adminPersonal.getByRole('button', { name: 'Personal', exact: true });
    await toggle.hover();
    await expect(tooltip).toBeHidden();
    await toggle.press('Tab');
    await expect(info).toBeFocused();
    await expect(tooltip).toBeVisible();
    await expect(info).toHaveAccessibleDescription(personalNote);
    await page.keyboard.press('Escape');
    await expect(tooltip).toBeHidden();
    await info.click();
    await expect(page.getByText(personalNote, { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByText(personalNote, { exact: true })).toBeHidden();
    await expect(info).toBeFocused();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(adminPersonal.getByRole('button', { name: 'Owner Private Note', exact: true })).toBeVisible();

    let editorPage;
    let readerPage;
    await test.step('Editor can access owner\'s private pages through WordPress role under Shared; unshared drafts stay hidden; reader sees neither.', async () => {
        editorPage = await site.login('editor');
        await site.open(editorPage, 'home');
        await expect(sidebarPanel(editorPage, 'Shared')).toContainText('Owner Private Note');
        await expect(sidebarPanel(editorPage, 'Shared')).not.toContainText('Link Shared Brief');
        await expect(editorPage.locator('#wm-sidebar')).not.toContainText('Link Shared Brief');

        readerPage = await site.login('reader');
        await site.open(readerPage, 'home');
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Owner Private Note');
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Link Shared Brief');
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Private Parent Vault');

    });
    let shareUrl;
    await test.step('Issue a live Share link -> owner sees page move to Shared immediately and after reload BEFORE anyone opens it.', async () => {
        await site.open(page, `read/${draftId}`);
        await page.getByRole('button', { name: 'Share', exact: true }).click();
        const shareModal = page.getByRole('dialog', { name: 'Share page' });
        await shareModal.getByLabel('Link label (optional)').fill('Guest review link');
        await shareModal.getByRole('button', { name: 'Create link', exact: true }).click();
        const linkInput = shareModal.getByLabel('Copy this link before closing');
        await expect(linkInput).toBeVisible();
        shareUrl = await linkInput.inputValue();
        await shareModal.getByRole('button', { name: 'Close' }).click();

        await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Link Shared Brief', exact: true })).toBeVisible();
        await expect(sidebarPanel(page, 'Personal').getByRole('button', { name: 'Link Shared Brief', exact: true })).toHaveCount(0);
        await reloadWorkspace(page);
        await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Link Shared Brief', exact: true })).toBeVisible();

    });
    await test.step('Reader opens link -> sees child under Shared without exposing inaccessible Private Parent Vault.', async () => {
        await readerPage.goto(shareUrl);
        await expect(readerPage.locator('#wm-sidebar')).toBeVisible();
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Link Shared Brief');
        await expect(sidebarPanel(readerPage, 'Shared').getByRole('button', { name: 'Link Shared Brief', exact: true })).toBeVisible();
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Private Parent Vault');

        await page.getByRole('button', { name: 'Share', exact: true }).click();
        const revokeModal = page.getByRole('dialog', { name: 'Share page' });
        const linkRow = revokeModal.getByText('Guest review link · view', { exact: true }).locator('..');
        await linkRow.getByRole('button', { name: 'Revoke', exact: true }).click();
        await expect(revokeModal.getByText('Guest review link · view', { exact: true })).toHaveCount(0);
        await revokeModal.getByRole('button', { name: 'Close' }).click();

        await reloadWorkspace(page);
        await expect(sidebarPanel(page, 'Personal').getByRole('button', { name: 'Link Shared Brief', exact: true })).toBeVisible();
        await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Link Shared Brief', exact: true })).toHaveCount(0);

        await site.open(readerPage, 'home');
        await reloadWorkspace(readerPage);
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Link Shared Brief');

    });
    await test.step('Independent direct grant keeps draft in Shared even after a separate share link is revoked.', async () => {
        const directGrant = await site.post(`/wp-mem/v1/sharing/pages/${draftId}/grants`, { user_id: 3, level: 'view' });
        const directGrantId = directGrant.grants[0].id;
        const extraLink = await site.post(`/wp-mem/v1/sharing/pages/${draftId}/links`, { level: 'view', label: 'Temp link' });
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${draftId}/links/${extraLink.link.id}`);
        await reloadWorkspace(page);
        await expect(sidebarPanel(page, 'Shared').getByRole('button', { name: 'Link Shared Brief', exact: true })).toBeVisible();
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${draftId}/grants/${directGrantId}`);
        await reloadWorkspace(page);
        await expect(sidebarPanel(page, 'Personal').getByRole('button', { name: 'Link Shared Brief', exact: true })).toBeVisible();
    });
});


test('#31 pinned pages and posts keep their wp-admin icons in every sidebar list and on Home', async ({ page, site, server }) => {
    const pageId = await site.createPage('Planning guide');
    await site.createPage('Milestones', '', { parent: pageId });
    const { id: postId } = await site.post('/wp/v2/posts', { title: 'Release notes', status: 'draft' });
    for (const id of [pageId, postId]) {
        await site.post('/wp-mem/v1/tree/pin', { pageId: id, pinned: true });
        await site.post('/wp-mem/v1/tree/visit', { pageId: id });
    }
    await site.post('/wp-mem/v1/databases', { title: 'Publishing plan', visibility: 'workspace' });
    await site.open(page);
    const nav = page.locator('#wm-sidebar');
    const home = page.locator('#wm-content');
    await expandRecent(page);
    for (const [title, type, icon] of [
        ['Planning guide', 'page', 'admin-page'],
        ['Release notes', 'post', 'admin-post'],
    ]) {
        const glyph = adminIcon(icon);
        await expect(nav.getByRole('button', { name: 'New ' + type, exact: true }).locator(glyph)).toBeVisible();
        await test.step('Sidebar Recent shows sharing status only; Home Posts and Recently visited also mark empty drafts.', async () => {
            const navNames = type === 'post' ? [[title, 2], [title + ' · Not shared', 1]] : [[title, 3]];
            const homeNames = type === 'post'
                ? [[title, 1], [title + ' · Empty draft', 1], [title + ' · Empty draft · Not shared', 1]]
                : [[title, 3]];
            for (const [name, count] of navNames) {
                await expect(nav.getByRole('button', { name, exact: true }).locator(glyph)).toHaveCount(count);
            }
            for (const [name, count] of homeNames) {
                await expect(home.getByRole('menuitem', { name, exact: true }).locator(glyph)).toHaveCount(count);
            }
        });
    }
    for (const title of ['New database', 'All databases', 'Publishing plan']) {
        await expect(nav.getByRole('button', { name: title, exact: true }).locator(adminIcon('database'))).toBeVisible();
    }

    // Compare the actual artwork. WordPress 7.2 maps legacy names to SVGs when rendering wp-admin.
    const slugs = await page.locator('#wp-mem-admin-icons g[id^="wp-mem-icon-"]').evaluateAll((nodes) =>
        nodes.map((node) => node.id.slice('wp-mem-icon-'.length))
    );
    expect(slugs.length).toBeGreaterThan(0);
    const core = coreAdminIcons(server, slugs);
    const compare = async () => {
        const result = await renderedAdminIconTrees(page, core);
        for (const [slug, pair] of Object.entries(result)) expect.soft(pair.actual, slug).toEqual(pair.expected);
    };
    await compare();
    await chooseDarkWithKeyboard(page);
    await compare();
});

test('#31 pins and unpins favorites in order, opens from Favorites, and isolates pins per user', async ({
    page,
    site,
}) => {
    const handbookId = await site.createPage('Team Handbook', '<p>Operating manual.</p>');
    await site.createPage('Q2 Roadmap', '<p>Quarterly milestones.</p>');

    await site.open(page, 'home');
    await expect(sidebarPanel(page, 'Favorites')).toHaveCount(0);

    await page.getByRole('button', { name: 'Add to favorites — Team Handbook' }).click();
    const favPanel = sidebarPanel(page, 'Favorites');
    await expect(favPanel).toBeVisible();
    await expect(favPanel.locator('[data-wm-action^="read-"]')).toHaveText(['Team Handbook']);

    await page.getByRole('button', { name: 'Add to favorites — Q2 Roadmap' }).click();
    await expect(favPanel.locator('[data-wm-action^="read-"]')).toHaveText(['Team Handbook', 'Q2 Roadmap']);

    await favPanel.getByRole('button', { name: 'Team Handbook', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${handbookId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Team Handbook');

    await reloadWorkspace(page);
    await expect(sidebarPanel(page, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText([
        'Team Handbook',
        'Q2 Roadmap',
    ]);

    const editorPage = await site.login('editor');
    await site.open(editorPage, 'home');
    await expect(sidebarPanel(editorPage, 'Favorites')).toHaveCount(0);
    await editorPage.getByRole('button', { name: 'Add to favorites — Q2 Roadmap' }).click();
    await expect(sidebarPanel(editorPage, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText([
        'Q2 Roadmap',
    ]);

    await page.getByRole('button', { name: 'Remove from favorites — Team Handbook' }).click();
    await expect(sidebarPanel(page, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText(['Q2 Roadmap']);

    await reloadWorkspace(page);
    await expect(sidebarPanel(page, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText(['Q2 Roadmap']);

    await reloadWorkspace(editorPage);
    await expect(sidebarPanel(editorPage, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText([
        'Q2 Roadmap',
    ]);

    await test.step('A temporary wiki refresh failure preserves Favorites, but a denial clears them (#496)', async () => {
        const failNextTree = (status, message) =>
            editorPage.route(
                isTreeRequest,
                (route) => route.fulfill({ status, json: { code: 'tree_error', message, data: { status } } }),
                { times: 1 }
            );
        await failNextTree(503, 'Sidebar temporarily unavailable.');
        await editorPage.evaluate(() => { window.location.hash = '#/wiki'; });
        await expect(editorPage.getByText('Sidebar temporarily unavailable.', { exact: true }).first()).toBeVisible();
        await expect(sidebarPanel(editorPage, 'Favorites')).toContainText('Q2 Roadmap');
        await expect(treeRow(editorPage, 'Team Handbook')).toBeVisible();

        await editorPage.locator('#wm-sidebar [data-wm-action="home"]').click();
        await failNextTree(403, 'Sidebar access denied.');
        await editorPage.evaluate(() => { window.location.hash = '#/wiki'; });
        const sidebar = editorPage.locator('#wm-sidebar');
        await expect(sidebar).toContainText('Sidebar access denied.');
        await expect(sidebar).not.toContainText('Q2 Roadmap');
        await expect(sidebar).not.toContainText('Team Handbook');
        await sidebar.getByRole('button', { name: 'Retry' }).click();
        await expect(sidebarPanel(editorPage, 'Favorites')).toContainText('Q2 Roadmap');
    });
});

test('#31 omits revoked and trashed pages from Favorites on reload while preserving accessible pins', async ({
    site,
}) => {
    await site.createPage('Team Handbook');
    await site.createPage('Q2 Roadmap');
    await site.createPage('Release Notes');
    const oldSpecId = await site.createPage('Old Spec');
    const budgetId = await site.createPage('Budget 2026', '<p>Restricted budget.</p>', { status: 'draft' });
    const granted = await site.post(`/wp-mem/v1/sharing/pages/${budgetId}/grants`, { user_id: 3, level: 'view' });
    const grantId = granted.grants[0].id;

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');

    await readerPage.getByRole('button', { name: 'Add to favorites — Team Handbook' }).click();
    await readerPage.getByRole('button', { name: 'Add to favorites — Budget 2026' }).click();
    await readerPage.getByRole('button', { name: 'Add to favorites — Old Spec' }).click();
    await readerPage.getByRole('button', { name: 'Add to favorites — Q2 Roadmap' }).click();

    await expect(sidebarPanel(readerPage, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText([
        'Team Handbook',
        'Budget 2026',
        'Old Spec',
        'Q2 Roadmap',
    ]);

    let remaining;
    let favorites;
    await test.step('The pin response still includes the two titles that the later read removes.', async () => {
        const latePin = await holdNextTreeResponse(readerPage, isPinRequest);
        await readerPage.getByRole('button', { name: 'Add to favorites — Release Notes' }).click();
        await latePin.captured;
        remaining = ['Team Handbook', 'Q2 Roadmap', 'Release Notes'];
        favorites = sidebarPanel(readerPage, 'Favorites');
        try {
            await site.api('DELETE', `/wp-mem/v1/sharing/pages/${budgetId}/grants/${grantId}`);
            await site.api('DELETE', `/wp/v2/pages/${oldSpecId}`);
            await readerPage.evaluate(() => { window.location.hash = '#/wiki'; });
            await expect(favorites.locator('[data-wm-action^="read-"]')).toHaveText(remaining);
        } finally {
            latePin.release();
        }
        await expect(favorites.getByRole('button', { name: 'Unpin Release Notes' })).toBeEnabled();
        await expect(favorites.locator('[data-wm-action^="read-"]')).toHaveText(remaining);

        await reloadWorkspace(readerPage);
        await expect(favorites.locator('[data-wm-action^="read-"]')).toHaveText(remaining);
    });
});

test('#31 shows active state in Favorites and unpins from header and Favorites row by keyboard while original branch is collapsed', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage('Handbook Index', '<p>Index page.</p>');
    const childId = await site.createPage('Nested SOP', '<p>Procedure content stays intact.</p>', {
        parent: parentId,
    });
    const otherId = await site.createPage('Other Page', '<p>Unrelated page.</p>');

    await site.open(page, 'home');
    await page.getByRole('button', { name: 'Expand Handbook Index' }).click();
    await page.getByRole('button', { name: 'Add to favorites — Nested SOP' }).click();
    await page.getByRole('button', { name: 'Collapse Handbook Index' }).click();
    await expect(treeRow(page, 'Nested SOP')).toHaveCount(0);

    const favPanel = sidebarPanel(page, 'Favorites');
    const favRowBtn = favPanel.getByRole('button', { name: 'Nested SOP', exact: true });
    await favRowBtn.click();
    await expect(page).toHaveURL(new RegExp(`#/read/${childId}$`));
    await expect(favRowBtn).toHaveAttribute('aria-pressed', 'true');

    let headerUnpin;
    await test.step('Collapse parent branch so original tree entry is hidden, then unpin from page header; page stays intact.', async () => {
        await page.getByRole('button', { name: 'Collapse Handbook Index' }).click();
        await expect(treeRow(page, 'Nested SOP')).toHaveCount(0);
        headerUnpin = page.locator('#wm-page-actions').getByRole('button', { name: 'Unpin from favorites' });
        await expect(headerUnpin).toHaveAttribute('aria-pressed', 'true');
        await headerUnpin.click();
        await expect(sidebarPanel(page, 'Favorites')).toHaveCount(0);
        await expect(page.locator('#wm-content h1')).toHaveText('Nested SOP');
        await expect(page.locator('.wm-doc-body')).toContainText('Procedure content stays intact.');

    });
    let favUnpin;
    await test.step('Re-pin from page header, navigate elsewhere with branch collapsed, and unpin from Favorites row via keyboard.', async () => {
        await page.locator('#wm-page-actions').getByRole('button', { name: 'Pin to favorites' }).click();
        await expect(sidebarPanel(page, 'Favorites').getByRole('button', { name: 'Nested SOP', exact: true })).toHaveAttribute(
            'aria-pressed',
            'true'
        );
        await site.open(page, `read/${otherId}`);
        await expect(treeRow(page, 'Nested SOP')).toHaveCount(0);
        favUnpin = sidebarPanel(page, 'Favorites').getByRole('button', { name: 'Unpin Nested SOP' });
        await favUnpin.focus();
        await page.keyboard.press('Enter');
        await expect(sidebarPanel(page, 'Favorites')).toHaveCount(0);

        await reloadWorkspace(page);
        await expect(sidebarPanel(page, 'Favorites')).toHaveCount(0);
        await site.open(page, `read/${childId}`);
        await expect(page.locator('#wm-content h1')).toHaveText('Nested SOP');

        await test.step('A pin saved after a wiki conversion refresh appears in Favorites (#496)', async () => {
            const started = Promise.withResolvers();
            const save = Promise.withResolvers();
            await page.route(isPinRequest, async (route) => {
                started.resolve();
                await save.promise;
                await route.continue();
            }, { times: 1 });
            await page.getByRole('button', { name: 'Add to favorites — Other Page' }).click();
            await started.promise;
            try {
                await page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="enable"]').click();
                await expect(page.locator(`#wm-sidebar [data-wiki-home-id="${childId}"]`)).toBeVisible();
            } finally {
                save.resolve();
            }
            await expect(favPanel.getByRole('button', { name: 'Other Page', exact: true })).toBeVisible();
            await expect(page.locator(`#wm-sidebar [data-wiki-home-id="${childId}"]`)).toBeVisible();
        });
    });
});

test('#31 pins database records in Favorites across reloads, unpins by keyboard, and revokes record and database access independently (#414)', async ({
    page,
    site,
}) => {
    await site.createPage('Ops Handbook', '<p>Operating guide.</p>');
    const { database } = await site.post('/wp-mem/v1/databases', {
        title: 'Incident Queue',
        visibility: 'private',
    });
    const { record: privateRecord } = await site.post(`/wp-mem/v1/databases/${database.id}/records`, {
        title: 'Escalation Alpha',
        visibility: 'private',
        fields: { status: 'To do' },
    });
    const { record: sharedRecord } = await site.post(`/wp-mem/v1/databases/${database.id}/records`, {
        title: 'Shared Triage',
        visibility: 'workspace',
        fields: { status: 'To do' },
    });

    await test.step('Database records stay readable in the record view and cannot be pinned through navigation.', async () => {
        const nonce = await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const pin = await page.request.post('/', {
            params: { rest_route: '/wp-mem/v1/tree/pin' },
            headers: { 'X-WP-Nonce': nonce },
            data: { pageId: privateRecord.id, pinned: true },
        });
        expect(pin.status()).toBe(403);
        await site.open(page, `read/${privateRecord.id}`);
        await expect(page.locator('#wm-content article h1')).toHaveText('Escalation Alpha');
        await expect(treeRow(page, 'Escalation Alpha')).toHaveCount(0);
        await expect(page.locator('#wm-sidebar')).not.toContainText('Escalation Alpha');
    });

    await page.getByRole('button', { name: 'Add to favorites — Ops Handbook' }).click();
    let grantFor;
    let dbGrantId;
    let recGrantId;
    let readerPage;
    let readerTree;
    await test.step('Grant the reader database and private-record access without exposing records in Favorites.', async () => {
        grantFor = async (objectId) => {
            const res = await site.post(`/wp-mem/v1/sharing/pages/${objectId}/grants`, { user_id: 3, level: 'view' });
            return res.grants.find((g) => g.userId === 3 && !g.revokedAt).id;
        };
        dbGrantId = await grantFor(database.id);
        recGrantId = await grantFor(privateRecord.id);

        readerPage = await site.login('reader');
        readerTree = async () => {
            const nonce = await (await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
            const r = await readerPage.request.fetch('/', {
                method: 'GET',
                params: { rest_route: '/wp-mem/v1/tree' },
                headers: { 'X-WP-Nonce': nonce },
            });
            expect(r.status()).toBe(200);
            return r.json();
        };

        await site.open(readerPage, 'home');
        await readerPage.getByRole('button', { name: 'Add to favorites — Ops Handbook' }).click();
        await site.open(readerPage, `read/${privateRecord.id}`);
        await expect(readerPage.locator('#wm-content article h1')).toHaveText('Escalation Alpha');
        await site.open(readerPage, `read/${sharedRecord.id}`);
        await expect(readerPage.locator('#wm-content article h1')).toHaveText('Shared Triage');
        await expect(sidebarPanel(readerPage, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText(['Ops Handbook']);
        await expect(treeRow(readerPage, 'Escalation Alpha')).toHaveCount(0);
        await expect(treeRow(readerPage, 'Shared Triage')).toHaveCount(0);
    });
    await test.step('Path 1: revoke record access only (database access remains).', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateRecord.id}/grants/${recGrantId}`);
        await site.open(readerPage, `read/${privateRecord.id}`);
        await expect(readerPage.locator('#wm-content')).toContainText(/not available|permission|failed/i);
        await site.open(readerPage, `read/${sharedRecord.id}`);
        await expect(readerPage.locator('#wm-content article h1')).toHaveText('Shared Triage');
        expect(JSON.stringify(await readerTree())).not.toContain('Escalation Alpha');
    });
    await test.step('Admin record access stays intact; restoring the reader record grant restores the private record.', async () => {
        await site.open(page, `read/${privateRecord.id}`);
        await expect(page.locator('#wm-content article h1')).toHaveText('Escalation Alpha');
        recGrantId = await grantFor(privateRecord.id);
        await site.open(readerPage, `read/${privateRecord.id}`);
        await expect(readerPage.locator('#wm-content article h1')).toHaveText('Escalation Alpha');
    });
    await test.step('Path 2: revoke database access only (direct record grant remains active).', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${database.id}/grants/${dbGrantId}`);
        await site.open(readerPage, `read/${privateRecord.id}`);
        await expect(readerPage.locator('#wm-content')).toContainText(/not available|permission|failed/i);
        await site.open(readerPage, `read/${sharedRecord.id}`);
        await expect(readerPage.locator('#wm-content')).toContainText(/not available|permission|failed/i);
        const afterDbRevokeJson = JSON.stringify(await readerTree());
        expect(afterDbRevokeJson).not.toContain('Escalation Alpha');
        expect(afterDbRevokeJson).not.toContain('Shared Triage');
    });
    await test.step('Restoring database access restores readable records without adding them to Favorites.', async () => {
        dbGrantId = await grantFor(database.id);
        await site.open(readerPage, `read/${privateRecord.id}`);
        await expect(readerPage.locator('#wm-content article h1')).toHaveText('Escalation Alpha');
        await expect(sidebarPanel(readerPage, 'Favorites').locator('[data-wm-action^="read-"]')).toHaveText(['Ops Handbook']);
        await site.open(page, `read/${privateRecord.id}`);
        await expect(page.locator('#wm-content article h1')).toHaveText('Escalation Alpha');
        await expect(page.locator('#wm-sidebar')).not.toContainText('Escalation Alpha');
    });
});


async function expandRecent(page) {
    const toggle = sidebarPanel(page, 'Recent').getByRole('button', { name: 'Recent', exact: true });
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.click();
}

test('#32 contains long titles in Home and Recent without hiding draft sharing or empty draft status (#447, #448, #453, #456)', async ({ context, site }) => {
    const unbroken = 'InternationalProductDevelopmentAndOperationsTeamWeeklyHandoff'.repeat(3);
    const emptyDraft = 'Agenda and venue delivery handoff notes for the upcoming workshop, including chair contacts ' +
        'and Monday schedule adjustments before publication';
    const draft = 'Release readiness review and communications plan for the upcoming launch, including escalation paths, ' +
        'contacts for every region and a checklist for handling customer requests during the rollout';
    const titles = [
        'Quarterly planning notes for the engineering and customer support teams',
        'Partner onboarding checklist and follow-up questions for the next workshop',
        'Roadmap',
        unbroken,
        emptyDraft,
        draft,
    ];
    const ids = [];
    for (const title of titles) {
        if (title === emptyDraft) {
            ids.push(await site.createPage(title, '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->', { status: 'draft' }));
        } else if (title === draft) {
            ids.push(await site.createPage(title, '<p>Rollout instructions.</p>', { status: 'draft' }));
        } else {
            ids.push(await site.createPage(title, ''));
        }
    }
    await site.post('/wp-mem/v1/tree/pin', { pageId: ids[0], pinned: true });
    const database = 'Editorial calendar and assignments across all regional publications';
    await site.post('/wp-mem/v1/databases', { title: database, visibility: 'workspace' });
    const draftLabel = draft + ' · Not shared';
    const emptyRecentLabel = emptyDraft + ' · Empty draft · Not shared';
    const emptySidebarLabel = emptyDraft + ' · Not shared';
    const emptyPagesLabel = emptyDraft + ' · Empty draft';

    async function checkSuffixedRow(row, title, suffix) {
        await expect(row).toHaveAccessibleName(title + ' ' + suffix);
        await expect(row).toHaveAttribute('title', title);
        const status = row.getByText(suffix, { exact: true });
        await expect(status).toBeVisible();
        expect(await status.evaluate(el => el.clientWidth > 0 && el.scrollWidth <= el.clientWidth)).toBe(true);
        const name = row.getByText(title, { exact: true });
        await expect(name).toHaveAttribute('title', title);
        await expect(name).toHaveCSS('text-overflow', 'ellipsis');
        expect(await name.evaluate(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth)).toBe(true);
    }

    async function checkLayout(compact) {
        // Each keyboard navigation changes the visit order. Start both layouts with the drafts last.
        for (const pageId of ids.toReversed()) await site.post('/wp-mem/v1/tree/visit', { pageId });
        const page = await context.newPage();
        await page.setViewportSize({ width: 1180, height: 840 });
        await site.open(page);
        if (compact) await page.setViewportSize({ width: 320, height: 640 });
        const home = page.locator('#wm-content');
        const card = name => home.locator('.components-card').filter({ has: page.getByText(name, { exact: true }) });
        const visited = card('Recently visited').getByRole('menuitem', { name: draftLabel, exact: true });
        const visitedEmpty = card('Recently visited').getByRole('menuitem', { name: emptyRecentLabel, exact: true });
        const pagesEmpty = card('Pages').getByRole('menuitem', { name: emptyPagesLabel, exact: true });
        const guide = card('Pages').getByRole('menuitem', { name: unbroken, exact: true });
        await checkSuffixedRow(visited, draft, '· Not shared');
        await checkSuffixedRow(visitedEmpty, emptyDraft, '· Empty draft · Not shared');
        await checkSuffixedRow(pagesEmpty, emptyDraft, '· Empty draft');
        for (const row of [visited, visitedEmpty, pagesEmpty, guide]) {
            await expect(row).toBeVisible();
            expect(await row.evaluate(el => el.scrollWidth <= el.clientWidth && el.scrollHeight <= el.clientHeight)).toBe(true);
        }
        expect(await home.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
        if (compact) await page.locator('#wm-toggle').click();
        await expandRecent(page);
        const recent = sidebarPanel(page, 'Recent');
        const rows = recent.locator('[data-wm-action^="read-"]');
        await expect(rows).toHaveText([...titles.slice(0, -2), emptySidebarLabel, draftLabel]);
        await checkSuffixedRow(rows.last(), draft, '· Not shared');
        const sharedHeight = await treeRow(page, titles[0]).evaluate((button) => button.offsetHeight);
        const sizes = await rows.evaluateAll((buttons) => buttons.map((button) => ({
            height: button.offsetHeight,
            overflow: button.scrollHeight > button.clientHeight || button.scrollWidth > button.clientWidth,
        })));
        expect(sizes).toEqual(titles.map(() => ({ height: sharedHeight, overflow: false })));
        const labelStarts = await rows.locator('.wm-item-title').evaluateAll((labels) =>
            labels.map((label) => label.getBoundingClientRect().left)
        );
        expect(labelStarts).toEqual(titles.map(() => labelStarts[0]));
        const last = await rows.last().boundingBox();
        const personal = await sidebarPanel(page, 'Personal').boundingBox();
        expect(last.y + last.height).toBeLessThanOrEqual(personal.y);

        for (const [section, title] of [
            ['Recent', titles[0]], ['Recent', unbroken], ['Favorites', titles[0]], ['Shared', titles[0]],
            ['Personal', draft], ['Personal', emptyDraft], ['Databases', database],
        ]) {
            const button = sidebarPanel(page, section).getByRole('button', { name: title, exact: true });
            await expect(button).toHaveAttribute('title', title);
            const label = button.getByText(title, { exact: true });
            await expect(label).toHaveCSS('white-space', 'nowrap');
            await expect(label).toHaveCSS('text-overflow', 'ellipsis');
            expect(await label.evaluate((el) => el.scrollWidth > el.clientWidth)).toBe(true);
        }
        const second = recent.getByRole('button', { name: titles[1], exact: true });
        await rows.first().press('ArrowDown');
        await expect(second).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.locator('#wm-content h1')).toHaveText(titles[1]);
        if (compact) {
            await expect(page.locator('#wm-sidebar')).toHaveCount(0);
        } else {
            await expect(second).toHaveAttribute('aria-pressed', 'true');
            await recent.getByRole('button', { name: draftLabel, exact: true }).click();
            await expect(page.locator('article h1')).toHaveText(draft);
        }
        await page.close();
    }

    await test.step('Desktop sidebar', () => checkLayout(false));
    await test.step('Compact drawer', () => checkLayout(true));
});

test('#32 tracks visited pages in Recent without duplicates, reopens them, persists, and isolates per user', async ({
    page,
    site,
}) => {
    const handbookId = await site.createPage('Team Handbook', '<p>Handbook body.</p>');
    const roadmapId = await site.createPage('Q2 Roadmap', '<p>Roadmap body.</p>');

    await site.open(page, 'home');
    await expect(sidebarPanel(page, 'Recent')).toHaveCount(0);

    await treeRow(page, 'Team Handbook').click();
    await expect(page.locator('#wm-content h1')).toHaveText('Team Handbook');
    await expandRecent(page);
    const recentPanel = sidebarPanel(page, 'Recent');
    await expect(recentPanel.locator('[data-wm-action^="read-"]')).toHaveText(['Team Handbook']);

    await treeRow(page, 'Q2 Roadmap').click();
    await expect(page.locator('#wm-content h1')).toHaveText('Q2 Roadmap');
    await expect(recentPanel.locator('[data-wm-action^="read-"]')).toHaveText(['Q2 Roadmap', 'Team Handbook']);

    await recentPanel.getByRole('button', { name: 'Team Handbook', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${handbookId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Team Handbook');
    await expect(recentPanel.locator('[data-wm-action^="read-"]')).toHaveCount(2);

    await page.locator('#wm-sidebar [data-wm-action="home"]').click();
    await expect(page.locator('#wm-content')).toContainText('Recently visited');
    await reloadWorkspace(page);
    await expandRecent(page);
    await expect(sidebarPanel(page, 'Recent').locator('[data-wm-action^="read-"]')).toHaveCount(2);
    await expect(sidebarPanel(page, 'Recent')).toContainText('Team Handbook');
    await expect(sidebarPanel(page, 'Recent')).toContainText('Q2 Roadmap');

    const editorPage = await site.login('editor');
    await site.open(editorPage, 'home');
    await expect(sidebarPanel(editorPage, 'Recent')).toHaveCount(0);

    await site.open(editorPage, `read/${roadmapId}`);
    await expandRecent(editorPage);
    await expect(sidebarPanel(editorPage, 'Recent').locator('[data-wm-action^="read-"]')).toHaveText(['Q2 Roadmap']);
});

test('#32 distinguishes unshared drafts, shared handoffs and empty drafts in Recent and Home (#444, #453, #456)', async ({ page, site }) => {
    const emptyCopy = await site.createPage('Delivery handoff', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->', { status: 'draft' });
    const populatedHandoff = await site.createPage('Delivery handoff', '<p>Monday chair delivery instructions.</p>', { status: 'draft' });
    const mediaDraft = await site.createPage('Delivery diagram', '<img src="/diagram.png" alt="Delivery diagram">', { status: 'draft' });
    const emptyPublished = await site.createPage('Delivery archive', '');
    const emptyPrivate = await site.createPage('Delivery log', '', { status: 'private' });
    const deniedEmpty = await site.createPage('Delivery secret', '', { status: 'draft' });

    const handoffGrant = await site.post(`/wp-mem/v1/sharing/pages/${populatedHandoff}/grants`, { user_id: 3, level: 'view' });
    const emptyGrant = await site.post(`/wp-mem/v1/sharing/pages/${emptyCopy}/grants`, { user_id: 3, level: 'view' });
    for (const id of [emptyPublished, emptyPrivate, mediaDraft, populatedHandoff, emptyCopy]) {
        await site.post('/wp-mem/v1/tree/visit', { pageId: id });
    }

    await site.open(page);
    await expandRecent(page);
    const card = (name) => page.locator('#wm-content .components-card').filter({ has: page.getByText(name, { exact: true }) });
    const sidebarRecent = sidebarPanel(page, 'Recent').locator('[data-wm-action^="read-"]');
    const homeRecent = card('Recently visited');
    const homePages = card('Pages');

    await expect(sidebarRecent).toHaveText([
        'Delivery handoff · Shared',
        'Delivery handoff · Shared',
        'Delivery diagram · Not shared',
        'Delivery log · Not shared',
        'Delivery archive',
    ]);
    await expect(homeRecent.locator('[data-id]')).toHaveText([
        'Delivery handoff · Empty draft · Shared',
        'Delivery handoff · Shared',
        'Delivery diagram · Not shared',
        'Delivery log · Not shared',
        'Delivery archive',
    ]);
    await expect(homePages.locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName('Delivery handoff · Empty draft');
    await expect(homeRecent.locator(`[data-id="${emptyCopy}"]`).locator(adminIcon('admin-page'))).toBeVisible();
    await expect(homePages.locator(`[data-id="${emptyCopy}"]`).locator(adminIcon('admin-page'))).toBeVisible();
    await expect(homePages.locator(`[data-id="${populatedHandoff}"]`)).toHaveAccessibleName('Delivery handoff');
    await expect(homePages.locator(`[data-id="${mediaDraft}"]`)).toHaveAccessibleName('Delivery diagram');
    await expect(homePages.locator(`[data-id="${emptyPrivate}"]`)).toHaveAccessibleName('Delivery log');
    await expect(homePages.locator(`[data-id="${emptyPublished}"]`)).toHaveAccessibleName('Delivery archive');
    await expect(homePages.locator(`[data-id="${deniedEmpty}"]`)).toHaveAccessibleName('Delivery secret · Empty draft');

    let reader;
    await test.step('Reader sees granted empty and populated drafts accurately and never sees denied empty drafts.', async () => {
        reader = await site.login('reader');
        await site.open(reader, `read/${populatedHandoff}`);
        await site.open(reader, `read/${emptyCopy}`);
        await site.open(reader, 'home');
        const readerCard = (name) => reader.locator('#wm-content .components-card').filter({ has: reader.getByText(name, { exact: true }) });
        await expect(readerCard('Recently visited').locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName(
            'Delivery handoff · Empty draft · Shared'
        );
        await expect(readerCard('Recently visited').locator(`[data-id="${populatedHandoff}"]`)).toHaveAccessibleName(
            'Delivery handoff · Shared'
        );
        await expect(readerCard('Pages').locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName('Delivery handoff · Empty draft');
        await expect(readerCard('Pages').locator(`[data-id="${populatedHandoff}"]`)).toHaveAccessibleName('Delivery handoff');
        await expect(reader.locator('body')).not.toContainText('Delivery secret');

    });
    await test.step('Revoking grants updates admin sharing status while preserving Empty draft, and hides revoked drafts from reader.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${populatedHandoff}/grants/${handoffGrant.grants[0].id}`);
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${emptyCopy}/grants/${emptyGrant.grants[0].id}`);
        await reloadWorkspace(reader);
        await expect(reader.locator('body')).not.toContainText('Delivery handoff');

        await reloadWorkspace(page);
        await expect(homeRecent.locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName('Delivery handoff · Empty draft · Not shared');
        await expect(homeRecent.locator(`[data-id="${populatedHandoff}"]`)).toHaveAccessibleName('Delivery handoff · Not shared');
        await expect(homePages.locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName('Delivery handoff · Empty draft');

    });
    await test.step('Opening the empty draft works and populating its body clears the Empty draft indicator on Home.', async () => {
        await homePages.locator(`[data-id="${emptyCopy}"]`).click();
        await expect(page.locator('article h1')).toHaveText('Delivery handoff');
        await site.post(`/wp/v2/pages/${emptyCopy}`, { content: '<!-- wp:paragraph --><p>Confirmed Monday delivery.</p><!-- /wp:paragraph -->' });
        await site.open(page, 'home');
        await expect(homeRecent.locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName('Delivery handoff · Not shared');
        await expect(homePages.locator(`[data-id="${emptyCopy}"]`)).toHaveAccessibleName('Delivery handoff');
    });
});

test('#32 removes trashed and revoked pages from Recent on reload while keeping readable pages', async ({ site }) => {
    const handbookId = await site.createPage('Team Handbook', '<p>Handbook overview.</p>');
    const draftSpecId = await site.createPage('Draft Spec', '<p>Spec overview.</p>');
    const boardId = await site.createPage('Board Deck', '<p>Board notes.</p>', { status: 'draft' });
    const granted = await site.post(`/wp-mem/v1/sharing/pages/${boardId}/grants`, { user_id: 3, level: 'view' });
    const grantId = granted.grants[0].id;

    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${handbookId}`);
    await expandRecent(readerPage);
    await expect(sidebarPanel(readerPage, 'Recent')).toContainText('Team Handbook');

    await treeRow(readerPage, 'Draft Spec').click();
    await expect(sidebarPanel(readerPage, 'Recent')).toContainText('Draft Spec');

    await treeRow(readerPage, 'Board Deck').click();
    await expect(sidebarPanel(readerPage, 'Recent')).toContainText('Board Deck');
    await expect(sidebarPanel(readerPage, 'Recent').locator('[data-wm-action^="read-"]')).toHaveCount(3);

    await test.step('A delayed first visit cannot restore revoked or trashed titles (#496)', async () => {
        let fresh;
        let visit;
        let response;
        let result;
        await test.step('Let WordPress record the visit before revocation, then return it after the first tree read.', async () => {
            fresh = await site.login('reader');
            const startRead = Promise.withResolvers();
            await fresh.route(isTreeRequest, async (route) => {
                await startRead.promise;
                await route.continue();
            });
            const isVisit = (url) => (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/tree/visit');
            visit = await holdNextTreeResponse(fresh, isVisit);
            const delivered = fresh.waitForResponse((response) => isVisit(new URL(response.url())));
            try {
                await site.open(fresh, `read/${handbookId}`);
                await visit.captured;
                await site.api('DELETE', `/wp/v2/pages/${draftSpecId}`);
                await site.api('DELETE', `/wp-mem/v1/sharing/pages/${boardId}/grants/${grantId}`);
                startRead.resolve();
                await expect(treeRow(fresh, 'Team Handbook')).toBeVisible();
                await expect(treeRow(fresh, 'Board Deck')).toHaveCount(0);
            } finally {
                startRead.resolve();
                visit.release();
            }
            response = await delivered;
            result = await response.json();
            expect(result.recents.map((entry) => entry.id)).toEqual([handbookId, boardId, draftSpecId]);
            await expandRecent(fresh);
            await expect(sidebarPanel(fresh, 'Recent').locator('[data-wm-action^="read-"]')).toHaveText(['Team Handbook']);
        });
    });

    await site.open(readerPage, 'home');
    await reloadWorkspace(readerPage);
    await expandRecent(readerPage);
    await expect(sidebarPanel(readerPage, 'Recent').locator('[data-wm-action^="read-"]')).toHaveText([
        'Team Handbook',
    ]);
});

test('#32 keeps latest visit first across sidebar and Home when A, B, A occur within the same second', async ({
    page,
    site,
}) => {
    const pageA = await site.createPage('Page Alpha', '<p>Alpha body.</p>');
    const pageB = await site.createPage('Page Beta', '<p>Beta body.</p>');
    expect(pageB).toBeGreaterThan(pageA);

    // Record rapid A -> B -> A visits back-to-back (same Unix second).
    await site.post('/wp-mem/v1/tree/visit', { pageId: pageA });
    await site.post('/wp-mem/v1/tree/visit', { pageId: pageB });
    const third = await site.post('/wp-mem/v1/tree/visit', { pageId: pageA });
    expect(third.recents.map((item) => item.id)).toEqual([pageA, pageB]);

    await site.open(page, 'home');
    await expandRecent(page);
    await expect(sidebarPanel(page, 'Recent').locator('[data-wm-action^="read-"]')).toHaveText([
        'Page Alpha',
        'Page Beta',
    ]);
    const homeRecentCard = page.locator('#wm-content .components-card').filter({ hasText: 'Recently visited' });
    await expect(homeRecentCard.locator('.components-menu-item__button')).toHaveText(['Page Alpha', 'Page Beta']);

    await reloadWorkspace(page);
    await expandRecent(page);
    await expect(sidebarPanel(page, 'Recent').locator('[data-wm-action^="read-"]')).toHaveText([
        'Page Alpha',
        'Page Beta',
    ]);
    await expect(homeRecentCard.locator('.components-menu-item__button')).toHaveText(['Page Alpha', 'Page Beta']);
});


test('#33 captures a quick note without leaving the current page and saves it as a personal draft (#684, #760)', async ({
    page,
    site,
}) => {
    const specId = await site.createPage('API Spec', '<p>Current specification.</p>');

    await site.open(page, `read/${specId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('API Spec');

    await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
    const dialog = page.getByRole('dialog', { name: 'Quick capture' });
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('draft page under Personal');
    await expect(dialog).toContainText('anyone who can edit the draft can read it');
    await expect(dialog).toContainText('choose Share');
    await expect(dialog.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();

    await dialog.getByLabel('Title').fill('API Spec');
    await expect(dialog.locator(`[data-wm-capture-match="${specId}"] small`)).toHaveText('Published · Public');
    await dialog.getByLabel('Title').fill('Follow up on webhook retries');
    await dialog.getByLabel('Details').fill('Check backoff timing with platform team.');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();

    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${specId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('API Spec');

    const snackbar = page.locator('.wm-notifications');
    await expect(snackbar).toContainText('Saved “Follow up on webhook retries”.');
    const capturedNoteButton = sidebarPanel(page, 'Personal').getByRole('button', {
        name: 'Follow up on webhook retries',
        exact: true,
    });
    await expect(capturedNoteButton).toBeVisible();

    await capturedNoteButton.click();
    await expect(page.locator('#wm-content h1')).toHaveText('Follow up on webhook retries');
    await expect(page.locator('.wm-doc-body')).toContainText('Check backoff timing with platform team.');

    await reloadWorkspace(page);
    await expect(page.locator('#wm-content h1')).toHaveText('Follow up on webhook retries');
    await expect(page.locator('.wm-doc-body')).toContainText('Check backoff timing with platform team.');
    await expect(page.getByRole('button', { name: 'Share', exact: true })).toBeVisible();

    const editor = await site.login('editor');
    await site.open(editor);
    await expect(sidebarPanel(editor, 'Shared')).not.toContainText('Follow up on webhook retries');
    await expect(editor.locator('#wm-sidebar')).not.toContainText('Follow up on webhook retries');

    await test.step('Quick capture distinguishes role access, explicit grants and hidden drafts', async () => {
        const internal = await site.createPage('Webhook guidance', '<p>For site members</p>', {
            status: 'private',
            meta: { _wp_mem_audience: 'internal' },
        });
        const byRole = await site.createPage('Webhook plan', '<p>Planning</p>', { status: 'private' });
        const draft = await site.createPage('Webhook budget', '<p>Costs</p>', { status: 'draft', author: 2 });
        const shared = await site.createPage('Webhook agenda', '<p>Meet at noon</p>', { status: 'draft' });
        await site.post(`/wp-mem/v1/sharing/pages/${shared}/grants`, { user_id: 2, level: 'edit' });
        await site.open(editor, `read/${internal}`);
        await expect(editor.locator('#wm-content article')).toContainText('Published · Internal');
        await editor.locator('#wm-sidebar [data-wm-action="capture"]').click();
        const matches = editor.getByRole('dialog', { name: 'Quick capture' });
        await matches.getByLabel('Title').fill('Webhook');
        await expect(matches.locator(`[data-wm-capture-match="${internal}"] small`)).toHaveText('Published · Internal');
        await expect(matches.locator(`[data-wm-capture-match="${byRole}"] small`)).toHaveText('Private · Not shared');
        await expect(matches.locator(`[data-wm-capture-match="${draft}"] small`)).toHaveText('Draft · Not shared');
        await expect(matches.locator(`[data-wm-capture-match="${shared}"] small`)).toHaveText('Draft · Shared');
        await expect(matches).not.toContainText('Follow up on webhook retries');
    });

    const reader = await site.login('reader');
    await site.open(reader);
    await expect(treeRow(reader, 'API Spec')).toBeVisible();
    await expect(treeRow(reader, 'Follow up on webhook retries')).toHaveCount(0);
});

test('#33 captures a task with due date into a chosen database without leaving the current page', async ({
    page,
    site,
}) => {
    const specId = await site.createPage('API Spec', '<p>Spec content.</p>');
    const launchDb = await site.post('/wp-mem/v1/databases', { title: 'Q2 Launch' });
    const onboardingDb = await site.post('/wp-mem/v1/databases', { title: 'Onboarding' });
    const launchDbId = launchDb.database?.id ?? launchDb.id;
    const onboardingDbId = onboardingDb.database?.id ?? onboardingDb.id;

    await site.open(page, `read/${specId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('API Spec');

    await page.locator('#wm-content h1').click();
    await page.keyboard.press('Control+Shift+K');
    const dialog = page.getByRole('dialog', { name: 'Quick capture' });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('radio', { name: 'Task' }).check();
    await expect(dialog.getByRole('radio', { name: 'Task' })).toBeChecked();
    await expect(dialog).not.toContainText('draft page under Personal');
    await dialog.getByLabel('Title').fill('Finalize DNS cutover');
    await dialog.getByLabel('Details').fill('Verify TTL 24 hours ahead.');
    await expect(dialog.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();

    await dialog.getByLabel('Database').selectOption(String(launchDbId));
    await dialog.getByLabel('Due date').fill('2026-06-15');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();

    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${specId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('API Spec');

    const snackbar = page.locator('.wm-notifications');
    await expect(snackbar).toContainText('Saved “Finalize DNS cutover”.');

    await sidebarPanel(page, 'Databases').getByRole('button', { name: 'Q2 Launch', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${launchDbId}$`));
    await expect(page.locator('#wm-content')).toContainText('Finalize DNS cutover');
    await expect(page.locator('#wm-content')).toContainText('To do');
    await expect(page.locator('#wm-content')).toContainText('2026-06-15');

    await sidebarPanel(page, 'Databases').getByRole('button', { name: 'Onboarding', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${onboardingDbId}$`));
    await expect(page.locator('#wm-content')).toContainText('Onboarding');
    await expect(page.locator('#wm-content')).not.toContainText('Finalize DNS cutover');
});

test('#33 switching to Task by keyboard explains missing databases, sets up a task database or requests access, and preserves the draft (#386, #420)', async ({
    page,
    site,
}) => {
    const planId = await site.createPage('Workshop Plan', '<p>Planning notes for upcoming sessions.</p>');
    await site.open(page, `read/${planId}`);
    await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
    const dialog = page.getByRole('dialog', { name: 'Quick capture' });
    const note = dialog.getByRole('radio', { name: 'Note' });
    const task = dialog.getByRole('radio', { name: 'Task' });
    const save = dialog.getByRole('button', { name: 'Save', exact: true });
    await expect(note).toBeChecked();
    await dialog.getByLabel('Details').fill('Confirm replay period');
    await expect(save).toBeEnabled();

    await note.click();
    await note.press('ArrowDown');
    await expect(task).toBeChecked();
    await expect(dialog).toContainText('Tasks need a database you can edit');
    await expect(dialog).toContainText('New database');
    await expect(dialog.getByRole('combobox', { name: 'Database' })).toHaveCount(0);
    await expect(save).toBeDisabled();

    await task.press('ArrowUp');
    await expect(note).toBeChecked();
    await expect(dialog.getByLabel('Details')).toHaveValue('Confirm replay period');
    await expect(dialog).toContainText('draft page under Personal');
    await expect(save).toBeEnabled();

    await task.check();
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await page.locator('#wm-sidebar [data-wm-action="new-database"]').click();
    const create = page.getByRole('dialog', { name: 'Create database' });
    await create.getByLabel('Name', { exact: true }).fill('Support');
    await create.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Support', level: 1 })).toBeVisible();
    const databaseId = page.url().match(/#\/database\/(\d+)/)[1];
    await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
    await expect(task).toBeChecked();
    await expect(dialog.getByLabel('Details')).toHaveValue('Confirm replay period');
    await dialog.getByLabel('Database').selectOption({ label: 'Support' });
    await expect(save).toBeEnabled();

    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await site.api('DELETE', '/wp-mem/v1/databases/' + databaseId);
    await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
    await expect(dialog).toContainText('Tasks need a database you can edit');
    await expect(save).toBeDisabled();
    await dialog.getByRole('button', { name: 'Cancel' }).click();

    let prepDbId;
    await test.step('#386 path A: create a task database directly from Quick capture on a planning page without losing owner/due date.', async () => {
        await site.open(page, `read/${planId}`);
        await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
        await dialog.getByRole('radio', { name: 'Task' }).check();
        await expect(dialog).toContainText('Tasks need a database you can edit');
        await expect(save).toBeDisabled();

        await dialog.getByLabel('Title').fill('Confirm workshop handouts');
        await dialog.getByLabel('Details').fill('Check print quantities for all sessions.');
        await dialog.getByLabel('Owner (optional)').selectOption({ label: 'editor' });
        await dialog.getByLabel('Due date').fill('2026-07-10');

        await dialog.getByRole('button', { name: 'Create database', exact: true }).click();
        await dialog.getByLabel('Database name', { exact: true }).fill('Workshop Prep');
        await dialog.getByRole('button', { name: 'Create and select', exact: true }).click();

        await expect(page).toHaveURL(new RegExp(`#/read/${planId}$`));
        await expect(dialog.getByLabel('Title')).toHaveValue('Confirm workshop handouts');
        await expect(dialog.getByLabel('Details')).toHaveValue('Check print quantities for all sessions.');
        await expect(dialog.getByLabel('Due date')).toHaveValue('2026-07-10');
        await expect(dialog.getByLabel('Database')).toBeVisible();
        await expect(save).toBeEnabled();
        await save.click();

        await expect(dialog).toHaveCount(0);
        await expect(page).toHaveURL(new RegExp(`#/read/${planId}$`));
        await expect(page.locator('.wm-notifications')).toContainText('Saved “Confirm workshop handouts”.');

        await sidebarPanel(page, 'Databases').getByRole('button', { name: 'Workshop Prep', exact: true }).click();
        await expect(page.locator('#wm-content')).toContainText('Confirm workshop handouts');
        await expect(page.locator('#wm-content')).toContainText('editor');
        await expect(page.locator('#wm-content')).toContainText('2026-07-10');
        prepDbId = Number(page.url().match(/#\/database\/(\d+)/)[1]);

    });
    let writer;
    let writerPage;
    let writerDialog;
    let openWriterTaskCapture;
    let mailCountForAdmin;
    let mailBeforeReq1;
    await test.step('#386 / #420 path B: requester and manager in separate Chromium sessions.', async () => {
        // Reload while waiting, verify privacy, grant and revoke access, request again, save once, and verify discard.
        await site.post('/wp-mem/v1/databases', { title: 'Private Admin Tracker', visibility: 'private' });
        writer = await site.post('/wp/v2/users', {
            username: 'planner',
            email: 'planner@example.test',
            password: process.env.WP_MEM_E2E_PASSWORD,
            roles: ['page_writer'],
        });

        writerPage = await site.login('planner');
        await site.open(writerPage, `read/${planId}`);
        writerDialog = writerPage.getByRole('dialog', { name: 'Quick capture' });
        openWriterTaskCapture = async () => {
            await writerPage.locator('#wm-sidebar [data-wm-action="capture"]').click();
            await expect(writerDialog).toBeVisible();
            await writerDialog.getByRole('radio', { name: 'Task' }).check();
        };

        mailCountForAdmin = () =>
            site.mail().filter((m) => m.to === 'admin@example.test' && /access/i.test(m.subject)).length;
        mailBeforeReq1 = mailCountForAdmin();

        await openWriterTaskCapture();
        await writerDialog.getByLabel('Title').fill('Verify projector adapters');
        await writerDialog.getByLabel('Details').fill('Pack spare AV\\USB-C adapters.');
        await writerDialog.getByLabel('Owner (optional)').selectOption({ label: 'planner' });
        await writerDialog.getByLabel('Due date').fill('2026-07-12');
        await expect(writerDialog).not.toContainText('Private Admin Tracker');

        await writerDialog.getByRole('button', { name: 'Request access', exact: true }).click();
        await writerDialog.getByLabel('Choose collection', { exact: true }).selectOption(String(prepDbId));
        await writerDialog.getByLabel('Request note (optional)').fill('Need to add workshop tasks.');
        await writerDialog.getByRole('button', { name: 'Send request', exact: true }).click();

        await expect(writerDialog).toContainText('Access request sent');
        await expect(writerDialog.getByLabel('Title')).toHaveValue('Verify projector adapters');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('Pack spare AV\\USB-C adapters.');
        await expect(writerDialog.getByLabel('Owner (optional)')).toHaveValue(String(writer.id));
        await expect(writerDialog.getByLabel('Due date')).toHaveValue('2026-07-12');
        expect(mailCountForAdmin()).toBe(mailBeforeReq1 + 1);

    });
    await test.step('Private draft contents must never leak into email or the manager\'s Inbox or Quick capture.', async () => {
        const adminMailsAfterReq1 = site.mail().filter((m) => m.to === 'admin@example.test');
        expect(JSON.stringify(adminMailsAfterReq1)).not.toContain('Verify projector adapters');
        expect(JSON.stringify(adminMailsAfterReq1)).not.toContain('Pack spare AV');

    });
    await test.step('Retrying the same live pending request deduplicates with no extra manager email or inbox item.', async () => {
        await writerDialog.getByRole('button', { name: 'Request access', exact: true }).click();
        await writerDialog.getByLabel('Choose collection', { exact: true }).selectOption(String(prepDbId));
        await writerDialog.getByRole('button', { name: 'Send request', exact: true }).click();
        await expect(writerDialog).toContainText('already pending');
        expect(mailCountForAdmin()).toBe(mailBeforeReq1 + 1);

    });
    await test.step('Manager checks Inbox in their own Chromium session: 1 request notification, no private draft leak.', async () => {
        await site.open(page, 'inbox');
        const adminInboxAfterReq1 = await site.api('GET', '/wp-mem/v1/inbox');
        const prepInboxReq1 = adminInboxAfterReq1.items.filter(
            (item) => item.pageId === prepDbId && /requested edit access/i.test(item.message)
        );
        expect(prepInboxReq1).toHaveLength(1);
        expect(JSON.stringify(adminInboxAfterReq1)).not.toContain('Verify projector adapters');
        expect(JSON.stringify(adminInboxAfterReq1)).not.toContain('Pack spare AV');
        await expect(page.locator('#wm-content')).toContainText('Workshop Prep');
        await expect(page.locator('#wm-content')).not.toContainText('Verify projector adapters');

    });
    await test.step('Manager\'s own Quick capture must not read planner\'s private task draft.', async () => {
        await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
        const adminDialog = page.getByRole('dialog', { name: 'Quick capture' });
        await adminDialog.getByRole('radio', { name: 'Task' }).check();
        await expect(adminDialog.getByLabel('Title')).toHaveValue('');
        await expect(adminDialog.getByLabel('Details')).toHaveValue('');
        await adminDialog.getByRole('button', { name: 'Cancel' }).click();

        await reloadWorkspace(writerPage);
        await openWriterTaskCapture();
        await expect(writerDialog).toContainText('Access requested');
        await expect(writerDialog.getByLabel('Title')).toHaveValue('Verify projector adapters');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('Pack spare AV\\USB-C adapters.');
        await expect(writerDialog.getByLabel('Owner (optional)')).toHaveValue(String(writer.id));
        await expect(writerDialog.getByLabel('Due date')).toHaveValue('2026-07-12');

        const firstGrantRes = await site.post(`/wp-mem/v1/sharing/pages/${prepDbId}/grants`, {
            user_id: writer.id,
            level: 'edit',
        });
        const firstGrantId = firstGrantRes.grants.find((g) => g.userId === writer.id)?.id;
        expect(firstGrantId).toBeTruthy();
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${prepDbId}/grants/${firstGrantId}`);

    });
    await test.step('After revocation, requester reloads: no stale pending request, private draft still intact, fresh request reaches manager once.', async () => {
        await reloadWorkspace(writerPage);
        await openWriterTaskCapture();
        await expect(writerDialog).not.toContainText('Access requested');
        await expect(writerDialog).toContainText('Resumed your saved private task draft');
        await expect(writerDialog.getByLabel('Title')).toHaveValue('Verify projector adapters');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('Pack spare AV\\USB-C adapters.');
        await expect(writerDialog.getByLabel('Owner (optional)')).toHaveValue(String(writer.id));
        await expect(writerDialog.getByLabel('Due date')).toHaveValue('2026-07-12');

        await writerDialog.getByRole('button', { name: 'Request access', exact: true }).click();
        await writerDialog.getByLabel('Choose collection', { exact: true }).selectOption(String(prepDbId));
        await writerDialog.getByLabel('Request note (optional)').fill('Need access restored to save workshop task.');
        await writerDialog.getByRole('button', { name: 'Send request', exact: true }).click();

        await expect(writerDialog).toContainText('Access request sent');
        expect(mailCountForAdmin()).toBe(mailBeforeReq1 + 2);

    });
    await test.step('Manager reloads Inbox in their session and sees the second request (exactly one new notification).', async () => {
        await reloadWorkspace(page);
        const adminInboxAfterReq2 = await site.api('GET', '/wp-mem/v1/inbox');
        const prepInboxReq2 = adminInboxAfterReq2.items.filter(
            (item) => item.pageId === prepDbId && /requested edit access/i.test(item.message)
        );
        expect(prepInboxReq2).toHaveLength(2);
        expect(JSON.stringify(adminInboxAfterReq2)).not.toContain('Verify projector adapters');

    });
    let secondGrantId;
    await test.step('Manager grants edit access a second time; requester resumes, saves one task, and verifies all fields + cleared draft.', async () => {
        const secondGrantRes = await site.post(`/wp-mem/v1/sharing/pages/${prepDbId}/grants`, {
            user_id: writer.id,
            level: 'edit',
        });
        secondGrantId = secondGrantRes.grants.find((g) => g.userId === writer.id)?.id;
        expect(secondGrantId).toBeTruthy();

        await writerDialog.getByRole('button', { name: 'Check access', exact: true }).click();
        await expect(writerDialog.getByLabel('Database')).toBeVisible();
        await writerDialog.getByLabel('Database').selectOption(String(prepDbId));
        await expect(writerDialog.getByLabel('Title')).toHaveValue('Verify projector adapters');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('Pack spare AV\\USB-C adapters.');
        await expect(writerDialog.getByLabel('Owner (optional)')).toHaveValue(String(writer.id));
        await expect(writerDialog.getByLabel('Due date')).toHaveValue('2026-07-12');
        await writerDialog.getByRole('button', { name: 'Save', exact: true }).click();

        await expect(writerDialog).toHaveCount(0);
        await expect(writerPage).toHaveURL(new RegExp(`#/read/${planId}$`));
        await expect(writerPage.locator('.wm-notifications')).toContainText('Saved “Verify projector adapters”.');

        const writerNonce = await (await writerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const prepResponse = await writerPage.request.get('/', {
            params: { rest_route: `/wp-mem/v1/databases/${prepDbId}` },
            headers: { 'X-WP-Nonce': writerNonce },
        });
        expect(prepResponse.ok()).toBeTruthy();
        const prepRecords = await prepResponse.json();
        const savedTasks = (prepRecords.records || []).filter((r) => r.title === 'Verify projector adapters');
        expect(savedTasks).toHaveLength(1);
        expect(Number(savedTasks[0].fields?.owner)).toBe(writer.id);
        expect(savedTasks[0].fields?.due_date).toBe('2026-07-12');
        const savedDocResponse = await writerPage.request.get('/', {
            params: { rest_route: `/wp-mem/v1/document/${savedTasks[0].id}` },
            headers: { 'X-WP-Nonce': writerNonce },
        });
        expect(savedDocResponse.ok()).toBeTruthy();
        const savedDoc = await savedDocResponse.json();
        expect(savedDoc.html).toContain('Pack spare AV\\USB-C adapters.');

        await reloadWorkspace(writerPage);
        await openWriterTaskCapture();
        await expect(writerDialog.getByLabel('Title')).toHaveValue('');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('');
        await expect(writerDialog.getByLabel('Owner (optional)')).toHaveValue('');
        await expect(writerDialog.getByLabel('Due date')).toHaveValue('');
        await writerDialog.getByRole('button', { name: 'Cancel' }).click();

    });
    await test.step('Discard path: revoke access, save a new pending draft via request, reload, resume, discard, and reload blank.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${prepDbId}/grants/${secondGrantId}`);
        await reloadWorkspace(writerPage);
        await openWriterTaskCapture();
        await writerDialog.getByLabel('Title').fill('Disposable backup task');
        await writerDialog.getByLabel('Details').fill('Discard after reload.');
        await writerDialog.getByLabel('Owner (optional)').selectOption({ label: 'planner' });
        await writerDialog.getByLabel('Due date').fill('2026-07-20');
        await writerDialog.getByRole('button', { name: 'Request access', exact: true }).click();
        await writerDialog.getByLabel('Choose collection', { exact: true }).selectOption(String(prepDbId));
        await writerDialog.getByRole('button', { name: 'Send request', exact: true }).click();
        await expect(writerDialog).toContainText('Access request sent');

        await reloadWorkspace(writerPage);
        await openWriterTaskCapture();
        await expect(writerDialog.getByLabel('Title')).toHaveValue('Disposable backup task');
        await writerDialog.getByRole('button', { name: 'Discard draft', exact: true }).click();
        await expect(writerDialog).toContainText('Pending task draft discarded');
        await expect(writerDialog.getByLabel('Title')).toHaveValue('');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('');
        await expect(writerDialog.getByLabel('Owner (optional)')).toHaveValue('');
        await expect(writerDialog.getByLabel('Due date')).toHaveValue('');

        await reloadWorkspace(writerPage);
        await openWriterTaskCapture();
        await expect(writerDialog.getByLabel('Title')).toHaveValue('');
        await expect(writerDialog.getByLabel('Details')).toHaveValue('');
    });
});

test('#33 surfaces accessible existing notes and updates one intentionally without overwriting (#381, #685)', async ({
    page,
    site,
}) => {
    await site.createPage('About', '<p>This is a new example page. Write about your site.</p>');
    await site.createPage('Workshop accessibility checklist', '<p>Confirm accessible seating.</p>');
    const planId = await site.createPage('Workshop Plan', '<p>Active planning document.</p>');
    await site.createPage('Shared instructor brief overview', '<p>Shared reference for instructors.</p>');
    await site.createPage('Confidential instructor brief budget', '<p>Admin private budget.</p>', { status: 'private' });

    const blank = await site.createPage('Instructor brief outline', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->', {
        status: 'draft',
    });
    const image = await site.createPage('Instructor brief diagram', '<img src="/diagram.png" alt="Plan">', {
        status: 'draft',
    });

    await site.open(page, `read/${planId}`);
    await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
    const dialog = page.getByRole('dialog', { name: 'Quick capture' });

    await test.step('#694 Ignore incidental words in starter content', async () => {
        const response = page.waitForResponse(r => decodeURIComponent(r.url()).includes('/capture/matches')
            && r.request().postDataJSON()?.text === 'Write a new page for this event.');
        await dialog.getByLabel('Title').fill('Workshop briefing about accessibility');
        await dialog.getByLabel('Details').fill('Write a new page for this event.');
        expect((await (await response).json()).matches.map(item => item.title)).toEqual(['Workshop accessibility checklist']);
        await expect(dialog.locator('[data-wm-capture-match]')).toHaveCount(1);
        await expect(dialog.locator('[data-wm-capture-match]')).toContainText('Workshop accessibility checklist');
    });

    await dialog.getByLabel('Title').fill('Follow up on instructor brief for Sam');
    await dialog.getByLabel('Details').fill('Confirm room setup and schedule with Sam.');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${planId}$`));

    let suggestions;
    let request;
    let existingRow;
    await test.step('Later visit: capturing the same commitment with a shorter title surfaces the existing follow-up.', async () => {
        await reloadWorkspace(page);
        await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
        suggestions = page.waitForRequest(request =>
            decodeURIComponent(request.url()).includes('/capture/matches')
        );
        await dialog.getByLabel('Title').fill('Instructor brief');
        await dialog.getByLabel('Details').fill('Add slide deck link and arrival checklist.');
        request = await suggestions;
        expect(request.method()).toBe('POST');
        expect(request.url()).not.toMatch(/[?&](title|text)=/);
        expect(request.postDataJSON().title).toBe('Instructor brief');

        const matchesRegion = dialog.locator('[data-wm-capture-matches]');
        await expect(matchesRegion).toBeVisible();
        existingRow = matchesRegion.locator('[data-wm-capture-match]').filter({
            hasText: 'Follow up on instructor brief for Sam',
        });
        await expect(existingRow).toBeVisible();
        await expect(existingRow.locator('small')).toHaveText('Draft · Not shared');
        const emptyRow = matchesRegion.locator(`[data-wm-capture-match="${blank}"]`);
        await expect(emptyRow.locator('small')).toHaveText('Empty draft · Not shared');
        await expect(emptyRow.getByRole('button', { name: 'Update this' })).toBeVisible();
        await expect(emptyRow.getByRole('button', { name: 'Open' })).toBeVisible();
        await expect(matchesRegion.locator(`[data-wm-capture-match="${image}"] small`)).toHaveText('Draft · Not shared');
    });
    await test.step('Selecting Update this preserves draft, toggles cleanly back and forth, and appends without overwriting.', async () => {
        await existingRow.getByRole('button', { name: 'Update this', exact: true }).click();
        await expect(dialog).toContainText('Updating “Follow up on instructor brief for Sam”');
        await expect(dialog.getByRole('button', { name: 'Update existing', exact: true })).toBeEnabled();
        await dialog.getByRole('button', { name: 'Create new instead', exact: true }).click();
        await expect(dialog.getByLabel('Title')).toHaveValue('Instructor brief');
        await expect(dialog.getByLabel('Details')).toHaveValue('Add slide deck link and arrival checklist.');
        await expect(dialog.getByRole('button', { name: 'Save', exact: true })).toBeEnabled();

        await existingRow.getByRole('button', { name: 'Update this', exact: true }).click();
        await dialog.getByRole('button', { name: 'Update existing', exact: true }).click();

        await expect(dialog).toHaveCount(0);
        await expect(page).toHaveURL(new RegExp(`#/read/${planId}$`));
        await expect(page.locator('.wm-notifications')).toContainText('Updated “Follow up on instructor brief for Sam”.');

    });
    let noteId;
    await test.step('Only one follow-up page appears in Personal, Home, and Search (no duplicate shorter-title page).', async () => {
        const followupMatches = sidebarPanel(page, 'Personal')
            .locator('[data-wm-action="tree-open"]')
            .filter({ hasText: /instructor brief/i });
        await expect(followupMatches).toHaveText([
            'Confidential instructor brief budget',
            'Follow up on instructor brief for Sam',
            'Instructor brief diagram',
            'Instructor brief outline',
        ]);
        await expect(
            sidebarPanel(page, 'Personal').getByRole('button', { name: 'Instructor brief', exact: true })
        ).toHaveCount(0);

        await page.locator('#wm-sidebar [data-wm-action="home"]').click();
        await expect(page.locator('#wm-content')).toContainText('Follow up on instructor brief for Sam');
        await expect(
            page.locator('#wm-content .components-menu-item__button').filter({ hasText: /^Instructor brief$/ })
        ).toHaveCount(0);

        await sidebarPanel(page, 'Personal')
            .getByRole('button', { name: 'Follow up on instructor brief for Sam', exact: true })
            .click();
        noteId = Number(page.url().match(/#\/read\/(\d+)/)[1]);
        await expect(page.locator('#wm-content h1')).toHaveText('Follow up on instructor brief for Sam');
        await expect(page.locator('.wm-doc-body')).toContainText('Confirm room setup and schedule with Sam.');
        await expect(page.locator('.wm-doc-body')).toContainText('Add slide deck link and arrival checklist.');

    });
    await test.step('Concurrent edit conflict rejects stale update with 409, preserves draft, and lets user adopt latest version.', async () => {
        await site.open(page, `read/${planId}`);
        await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
        await dialog.getByLabel('Title').fill('Instructor brief');
        await dialog.getByLabel('Details').fill('Confirm microphone batteries.');
        const conflictRow = dialog
            .locator('[data-wm-capture-match]')
            .filter({ hasText: 'Follow up on instructor brief for Sam' });
        await expect(conflictRow).toBeVisible();
        await conflictRow.getByRole('button', { name: 'Update this', exact: true }).click();

        await site.post(`/wp-mem/v1/document/${noteId}`, {
            content:
                '<!-- wp:paragraph --><p>Confirm room setup and schedule with Sam.</p><!-- /wp:paragraph -->\n\n<!-- wp:paragraph --><p>Concurrent reviewer addition.</p><!-- /wp:paragraph -->',
        });

        await dialog.getByRole('button', { name: 'Update existing', exact: true }).click();
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('changed while you were reviewing it');
        await expect(dialog.getByLabel('Details')).toHaveValue('Confirm microphone batteries.');
        await conflictRow.getByRole('button', { name: 'Use latest version', exact: true }).click();
        await dialog.getByRole('button', { name: 'Update existing', exact: true }).click();
        await expect(dialog).toHaveCount(0);

        await site.open(page, `read/${noteId}`);
        await expect(page.locator('.wm-doc-body')).toContainText('Concurrent reviewer addition.');
        await expect(page.locator('.wm-doc-body')).toContainText('Confirm microphone batteries.');

    });
    await test.step('Permissions: a page_writer sees readable shared pages as read-only and never sees admin drafts or private pages.', async () => {
        await site.post('/wp/v2/users', {
            username: 'collaborator',
            email: 'collaborator@example.test',
            password: process.env.WP_MEM_E2E_PASSWORD,
            roles: ['page_writer'],
        });
        const writerPage = await site.login('collaborator');
        await site.open(writerPage, `read/${planId}`);
        await writerPage.locator('#wm-sidebar [data-wm-action="capture"]').click();
        const writerDialog = writerPage.getByRole('dialog', { name: 'Quick capture' });
        await writerDialog.getByLabel('Title').fill('Instructor brief');
        const sharedRow = writerDialog
            .locator('[data-wm-capture-match]')
            .filter({ hasText: 'Shared instructor brief overview' });
        await expect(sharedRow).toBeVisible();
        await expect(sharedRow).toContainText('Read-only');
        await expect(sharedRow.getByRole('button', { name: 'Update this' })).toHaveCount(0);
        await expect(writerDialog).not.toContainText('Follow up on instructor brief for Sam');
        await expect(writerDialog).not.toContainText('Confidential instructor brief budget');
    });
    await test.step('#694 Match a complete word before a Japanese suffix', async () => {
        const titles = [
            ['Agenda', 'Agenda参加者向けの案内', 'Agendas参加者向けの案内'],
            ['FAQ', 'FAQ案内', 'FAQs案内'],
            ['план', 'план案内', 'генплан案内'],
        ];
        for (const [, target, unrelated] of titles) {
            await site.createPage(target);
            await site.createPage(unrelated);
        }
        await page.locator('#wm-sidebar [data-wm-action="capture"]').click();
        for (const [term, target] of titles) {
            await dialog.getByLabel('Title').fill(term);
            await expect(dialog.locator('[data-wm-capture-match] strong')).toHaveText([target]);
        }
    });
});

test('#33 hides Quick capture from read-only users and ignores its keyboard shortcut', async ({ site }) => {
    const notesId = await site.createPage('Team Notes', '<p>Read-only notes.</p>');

    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${notesId}`);
    await expect(readerPage.locator('#wm-content h1')).toHaveText('Team Notes');

    await expect(readerPage.locator('#wm-sidebar [data-wm-action="capture"]')).toHaveCount(0);
    await readerPage.locator('#wm-content h1').click();
    await readerPage.keyboard.press('Control+Shift+K');
    await expect(readerPage.getByRole('dialog', { name: 'Quick capture' })).toHaveCount(0);
});


test('#34 highlights matches across blocks and steps forward and backward with wraparound', async ({ page, site }) => {
    const id = await site.createPage(
        'Release Guide',
        [
            '<!-- wp:heading --><h2>Release checklist</h2><!-- /wp:heading -->',
            '<!-- wp:paragraph --><p>Confirm the release notes and release date.</p><!-- /wp:paragraph -->',
            '<!-- wp:list --><ul><li>Announce the release in team chat.</li></ul><!-- /wp:list -->',
        ].join('\n')
    );

    await site.open(page, `read/${id}`);
    await page.getByRole('button', { name: 'Find in page' }).click();

    const findBar = page.locator('.wm-find');
    await expect(findBar).toBeVisible();
    const input = findBar.getByRole('searchbox', { name: 'Find in page' });
    await expect(input).toBeFocused();

    await input.fill('release');
    const marks = page.locator('.wm-doc-body mark');
    await expect(marks).toHaveCount(4);
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');
    await expect(marks.nth(0)).toHaveAttribute('aria-current', 'true');
    await expect(marks.nth(0)).toHaveText('Release');

    await findBar.getByRole('button', { name: 'Next match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('2 / 4');
    await expect(marks.nth(1)).toHaveAttribute('aria-current', 'true');
    await expect(marks.nth(0)).not.toHaveAttribute('aria-current', 'true');

    await findBar.getByRole('button', { name: 'Previous match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');
    await expect(marks.nth(0)).toHaveAttribute('aria-current', 'true');

    await findBar.getByRole('button', { name: 'Previous match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('4 / 4');
    await expect(marks.nth(3)).toHaveAttribute('aria-current', 'true');

    await findBar.getByRole('button', { name: 'Next match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');
    await expect(marks.nth(0)).toHaveAttribute('aria-current', 'true');
});

test('#34 reports zero matches for absent text and clears highlights on Escape without altering content', async ({
    page,
    site,
}) => {
    const id = await site.createPage(
        'Release Guide',
        '<!-- wp:paragraph --><p>Confirm the release notes and release date.</p><!-- /wp:paragraph -->'
    );

    await site.open(page, `read/${id}`);
    await page.locator('#wm-content h1').click();
    await page.keyboard.press('ControlOrMeta+f');

    const findBar = page.locator('.wm-find');
    await expect(findBar).toBeVisible();
    const input = findBar.getByRole('searchbox', { name: 'Find in page' });

    await input.fill('quarterly');
    await expect(findBar.getByRole('status')).toHaveText('0 / 0');
    await expect(page.locator('.wm-doc-body mark')).toHaveCount(0);

    await input.fill('release');
    await expect(findBar.getByRole('status')).toHaveText('1 / 2');
    await expect(page.locator('.wm-doc-body mark')).toHaveCount(2);

    await input.press('Escape');
    await expect(findBar).toHaveCount(0);
    await expect(page.locator('.wm-doc-body mark')).toHaveCount(0);
    await expect(page.locator('.wm-doc-body')).toHaveText('Confirm the release notes and release date.');
});

test('#34 restores reader selection and collapsed caret on Escape and Close button after highlights without altering content', async ({
    page,
    site,
}) => {
    const id = await site.createPage(
        'Search',
        '<!-- wp:paragraph --><p>Look here first.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second <strong>target</strong> passage.</p><!-- /wp:paragraph -->'
    );
    const before = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);

    await site.open(page, `read/${id}`);
    const firstParagraph = page.locator('.wm-doc-body p').first();
    await firstParagraph.evaluate((el) => {
        const text = el.firstChild;
        window.getSelection().setBaseAndExtent(text, 5, text, 9);
    });
    const selectedText = () => page.evaluate(() => String(window.getSelection()));
    expect(await selectedText()).toBe('here');

    let findBar;
    let input;
    await test.step('Exact QA #34.2 path: match in another block, then missing term, then Escape.', async () => {
        await page.keyboard.press('ControlOrMeta+f');
        findBar = page.locator('.wm-find');
        await expect(findBar).toBeVisible();
        input = findBar.getByRole('searchbox', { name: 'Find in page' });
        await input.fill('target');
        await expect(page.locator('.wm-doc-body mark')).toHaveCount(1);
        await input.fill('absent');
        await expect(findBar.getByRole('status')).toHaveText(/No matches|0/);
        await expect(page.locator('.wm-doc-body mark')).toHaveCount(0);
        await input.press('Escape');
        await expect(findBar).toBeHidden();
        await expect(firstParagraph).toHaveText('Look here first.');
        expect(await selectedText()).toBe('here');

    });
    await test.step('Toolbar open + overlapping highlight on the selected word itself + repeated Ctrl+F + Close button.', async () => {
        await page.getByRole('button', { name: 'Find in page' }).click();
        await expect(findBar).toBeVisible();
        await input.fill('here');
        await expect(page.locator('.wm-doc-body mark')).toHaveCount(1);
        await page.keyboard.press('ControlOrMeta+f');
        await expect(input).toBeFocused();
        await findBar.getByRole('button', { name: 'Close find' }).click();
        await expect(findBar).toBeHidden();
        await expect(page.locator('.wm-doc-body mark')).toHaveCount(0);
        await expect(firstParagraph).toHaveText('Look here first.');
        expect(await selectedText()).toBe('here');

    });
    await test.step('Collapsed caret inside a text node split by highlights is restored on Escape.', async () => {
        await firstParagraph.evaluate((el) => {
            const text = el.firstChild;
            window.getSelection().setBaseAndExtent(text, 5, text, 5);
        });
        await page.keyboard.press('ControlOrMeta+f');
        await input.fill('Look');
        await expect(page.locator('.wm-doc-body mark')).toHaveCount(1);
        await input.press('Escape');
        await expect(findBar).toBeHidden();
        const caret = await page.evaluate(() => {
            const sel = window.getSelection();
            const p = document.querySelector('.wm-doc-body p');
            return {
                collapsed: sel.isCollapsed,
                inFirstParagraph: Boolean(p && p.contains(sel.anchorNode)),
                anchorOffset: sel.anchorOffset,
                focusOffset: sel.focusOffset,
            };
        });
        expect(caret).toEqual({
            collapsed: true,
            inFirstParagraph: true,
            anchorOffset: 5,
            focusOffset: 5,
        });

    });
    let after;
    await test.step('Backward selection spanning inline formatting survives overlapping highlights on Escape.', async () => {
        const secondParagraph = page.locator('.wm-doc-body p').nth(1);
        await secondParagraph.evaluate((el) => {
            const strongText = el.querySelector('strong').firstChild;
            window.getSelection().setBaseAndExtent(strongText, 6, el.firstChild, 0);
        });
        expect(await selectedText()).toBe('Second target');
        await page.keyboard.press('ControlOrMeta+f');
        await input.fill('target');
        await expect(page.locator('.wm-doc-body mark')).toHaveCount(1);
        await input.press('Escape');
        await expect(findBar).toBeHidden();
        expect(await selectedText()).toBe('Second target');
        const direction = await page.evaluate(() => {
            const sel = window.getSelection();
            return { anchorTag: sel.anchorNode?.parentElement?.tagName, anchorOffset: sel.anchorOffset, focusOffset: sel.focusOffset };
        });
        expect(direction).toEqual({ anchorTag: 'STRONG', anchorOffset: 6, focusOffset: 0 });

        after = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);
        expect(after.content.raw).toBe(before.content.raw);
    });
});

test('#34 restores long-document scroll position and focus on close without carrying selection across pages', async ({
    site,
}) => {
    const blocks = [
        '<!-- wp:heading --><h2>Release checklist</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Confirm the release notes and release date.</p><!-- /wp:paragraph -->',
        ...Array.from({ length: 60 }, (_, i) => `<!-- wp:paragraph --><p>Context ${i}</p><!-- /wp:paragraph -->`),
        '<!-- wp:paragraph --><p>Midpoint marker with <a href="#midpoint-anchor">Midpoint link</a> here.</p><!-- /wp:paragraph -->',
        ...Array.from({ length: 60 }, (_, i) => `<!-- wp:paragraph --><p>Context ${i + 60}</p><!-- /wp:paragraph -->`),
        '<!-- wp:list --><ul><li>Announce the release in team chat.</li></ul><!-- /wp:list -->',
    ].join('\n');
    const longId = await site.createPage('Long Release Guide', blocks);
    const otherId = await site.createPage(
        'Followup Notes',
        '<!-- wp:paragraph --><p>Fresh destination content.</p><!-- /wp:paragraph -->'
    );

    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${longId}`);
    const link = readerPage.locator('.wm-doc-body a', { hasText: 'Midpoint link' });
    await link.scrollIntoViewIfNeeded();
    await link.focus();
    await expect(link).toBeFocused();
    const initialScrollTop = await readerPage.locator('#wm-content').evaluate((el) => el.scrollTop);
    expect(initialScrollTop).toBeGreaterThan(200);

    await readerPage.keyboard.press('ControlOrMeta+f');
    const findBar = readerPage.locator('.wm-find');
    await expect(findBar).toBeVisible();
    const input = findBar.getByRole('searchbox', { name: 'Find in page' });
    await input.fill('release');
    await expect(readerPage.locator('.wm-doc-body mark')).toHaveCount(4);
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');

    await test.step('Keyboard wraparound: Enter moves to 2 / 4, Shift+Enter back to 1 / 4, Shift+Enter wraps to 4 / 4 at bottom.', async () => {
        await input.press('Enter');
        await expect(findBar.getByRole('status')).toHaveText('2 / 4');
        await input.press('Shift+Enter');
        await expect(findBar.getByRole('status')).toHaveText('1 / 4');
        await input.press('Shift+Enter');
        await expect(findBar.getByRole('status')).toHaveText('4 / 4');
        const bottomScrollTop = await readerPage.locator('#wm-content').evaluate((el) => el.scrollTop);
        expect(bottomScrollTop).toBeGreaterThan(initialScrollTop + 200);

        await input.fill('not-in-this-long-document');
        await expect(findBar.getByRole('status')).toHaveText('0 / 0');
        await expect(readerPage.locator('.wm-doc-body mark')).toHaveCount(0);

        await input.press('Escape');
        await expect(findBar).toBeHidden();
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Context 119');
        await expect(link).toBeFocused();
        const restoredScrollTop = await readerPage.locator('#wm-content').evaluate((el) => el.scrollTop);
        expect(Math.abs(restoredScrollTop - initialScrollTop)).toBeLessThanOrEqual(4);

    });
    await test.step('Selection must not carry across pages when navigating away while Find is open.', async () => {
        const midpointParagraph = readerPage.locator('.wm-doc-body p', { hasText: 'Midpoint marker' });
        await midpointParagraph.evaluate((el) => {
            const text = el.firstChild;
            window.getSelection().setBaseAndExtent(text, 0, text, 8);
        });
        expect(await readerPage.evaluate(() => String(window.getSelection()))).toBe('Midpoint');
        await readerPage.keyboard.press('ControlOrMeta+f');
        await input.fill('release');
        await expect(readerPage.locator('.wm-doc-body mark')).toHaveCount(4);

        await readerPage.locator(`#wm-tree [data-wm-action="tree-open"][data-id="${otherId}"]`).click();
        await expect(readerPage).toHaveURL(new RegExp(`#/read/${otherId}$`));
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Followup Notes');
        await expect(findBar).toHaveCount(0);
        expect(await readerPage.evaluate(() => String(window.getSelection()))).toBe('');

    });
    await test.step('Opening and closing Find on the new page must not resurrect the previous page\'s selection.', async () => {
        await readerPage.keyboard.press('ControlOrMeta+f');
        await expect(findBar).toBeVisible();
        await findBar.getByRole('searchbox', { name: 'Find in page' }).fill('Fresh');
        await expect(readerPage.locator('.wm-doc-body mark')).toHaveCount(1);
        await findBar.getByRole('searchbox', { name: 'Find in page' }).press('Escape');
        await expect(findBar).toBeHidden();
        expect(await readerPage.evaluate(() => String(window.getSelection()))).toBe('');
    });
});

test('#34 restores toolbar trigger focus, steps cleanly via button keyboard activation, and keeps native block editor intact', async ({
    page,
    site,
}) => {
    const id = await site.createPage(
        'Editor Handshake',
        '<!-- wp:paragraph --><p>First release draft.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second release note.</p><!-- /wp:paragraph -->'
    );

    await site.open(page, `read/${id}`);
    const findTrigger = page.getByRole('button', { name: 'Find in page' });
    await findTrigger.focus();
    await page.keyboard.press('Enter');

    const findBar = page.locator('.wm-find');
    await expect(findBar).toBeVisible();
    const input = findBar.getByRole('searchbox', { name: 'Find in page' });
    await expect(input).toBeFocused();
    await input.fill('release');
    await expect(findBar.getByRole('status')).toHaveText('1 / 2');

    await test.step('Pressing Enter while focused on Next match must step once (to 2 / 2), not double-step back to 1 / 2.', async () => {
        const nextButton = findBar.getByRole('button', { name: 'Next match' });
        await nextButton.focus();
        await page.keyboard.press('Enter');
        await expect(findBar.getByRole('status')).toHaveText('2 / 2');

        await page.keyboard.press('Escape');
        await expect(findBar).toBeHidden();
        await expect(findTrigger).toBeFocused();

    });
    let canvas;
    await test.step('Switching to Edit keeps native block editor behavior intact without mounting reader Find.', async () => {
        await page.getByRole('button', { name: 'Edit', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`#/edit/${id}$`));
        await expect(page.locator('.wm-find')).toHaveCount(0);
        canvas = page.frameLocator('iframe.wm-editor').frameLocator('iframe[name="editor-canvas"]');
        const firstPara = canvas.locator('p[data-type="core/paragraph"]').first();
        await expect(firstPara).toHaveText('First release draft.');
        await firstPara.click();
        await page.keyboard.press('End');
        await page.keyboard.type(' Updated');
        await expect(firstPara).toHaveText('First release draft. Updated');
        await expect(page.locator('.wm-find')).toHaveCount(0);
    });
});


test('#35 searches pages, drafts and comments without listing database records (#446, #454, #691)', async ({ page, site }) => {
    const emptyDraftId = await site.createPage('Migration proposal A', '', { status: 'draft' });
    const populatedDraftId = await site.createPage('Migration proposal B', '<p>Working instructions</p>', { status: 'draft' });
    await site.createPage('Migration diagram', '<img src="/diagram.png" alt="Plan">', { status: 'draft' });
    const sharedHandoffTitle =
        'Migration handoff for operations, support and facilitation across every workshop session and venue checklist';
    const sharedHandoffId = await site.createPage(sharedHandoffTitle, '<p>Handoff sign-off needed.</p>', {
        status: 'draft',
    });
    const handoffGrant = await site.post(`/wp-mem/v1/sharing/pages/${sharedHandoffId}/grants`, {
        user_id: 3,
        level: 'view',
    });
    await site.post('/wp-mem/v1/tree/visit', { pageId: sharedHandoffId });
    await site.post('/wp-mem/v1/tree/visit', { pageId: emptyDraftId });
    await site.createPage('Internal Migration Policy', '<p>Keep this migration copy internal.</p>', {
        status: 'private',
        meta: { _wp_mem_audience: 'internal' },
    });
    await site.createPage('Storage Migration Guide', '<p>Step-by-step migration checklist.</p>', {
        comment_status: 'open',
    });
    const archId = await site.createPage('Architecture Notes', '<p>System topology overview.</p>', {
        comment_status: 'open',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${archId}/comments`, {
        content: 'We need a rollback plan for the migration window.',
    });
    const createdDb = await site.post('/wp-mem/v1/databases', { title: 'Ops Tracker' });
    const dbId = createdDb.database?.id ?? createdDb.id;
    const createdRecord = await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Cutover Runbook',
        content: '<p>Verify migration metrics before switching traffic.</p>',
    });
    const recordId = createdRecord.record.id;

    await site.open(page, 'home');
    let modal;
    let results;
    let publicGuide;
    let proposalA;
    let proposalB;
    let diagram;
    let sharedHandoff;
    let internalPolicy;
    let commentMatch;
    let recordMatch;
    await test.step('Confirm Recently visited shows sharing status for the same handoff and empty draft before comparing with Search.', async () => {
        const recentCard = page.locator('#wm-content .components-card').filter({ hasText: 'Recently visited' });
        await expect(recentCard.locator(`[data-id="${sharedHandoffId}"]`)).toHaveText(`${sharedHandoffTitle} · Shared`);
        await expect(recentCard.locator(`[data-id="${emptyDraftId}"]`)).toHaveText('Migration proposal A · Empty draft · Not shared');

        await page.locator('#wm-sidebar [data-wm-action="search"]').click();

        modal = page.getByRole('dialog', { name: 'Search workspace' });
        await expect(modal).toBeVisible();
        await modal.getByRole('searchbox', { name: 'Search' }).fill('migration');

        results = modal.getByRole('menu', { name: 'Results and actions' });
        publicGuide = results.getByRole('menuitem', { name: /Storage Migration Guide/ });
        proposalA = results.getByRole('menuitem', { name: /Migration proposal A/ });
        proposalB = results.getByRole('menuitem', { name: /Migration proposal B/ });
        diagram = results.getByRole('menuitem', { name: /Migration diagram/ });
        sharedHandoff = results.getByRole('menuitem', { name: new RegExp(sharedHandoffTitle) });
        internalPolicy = results.getByRole('menuitem', { name: /Internal Migration Policy/ });
        commentMatch = results.getByRole('menuitem', { name: /Architecture Notes/ });
        recordMatch = results.getByRole('menuitem', { name: /Cutover Runbook/ });

    });
    await test.step('Sharing status matches Recently visited while preserving empty-draft markers and keeping public/record/comment clean.', async () => {
        await expect(proposalA).toContainText('· Not shared');
        await expect(proposalA).toContainText('Empty draft');
        await expect(proposalA).toHaveAccessibleName(/Migration proposal A · Not shared.*Empty draft/);
        await expect(proposalB).toContainText('· Not shared');
        await expect(proposalB).toContainText('Working instructions');
        await expect(diagram).toContainText('· Not shared');
        await expect(diagram).not.toContainText('Empty draft');
        await expect(sharedHandoff).toContainText('· Shared');
        await expect(sharedHandoff).toContainText('Handoff sign-off needed.');
        await expect(sharedHandoff).toHaveAttribute('title', sharedHandoffTitle);
        const sharedTitle = sharedHandoff.getByText(sharedHandoffTitle, { exact: true });
        await expect(sharedTitle).toHaveAttribute('title', sharedHandoffTitle);
        await expect(sharedTitle).toHaveCSS('text-overflow', 'ellipsis');
        expect(await sharedTitle.evaluate((el) => el.clientWidth > 0 && el.scrollWidth > el.clientWidth)).toBe(true);
        const sharedSuffix = sharedHandoff.getByText('· Shared', { exact: true });
        await expect(sharedSuffix).toBeVisible();
        expect(await sharedSuffix.evaluate((el) => el.clientWidth > 0 && el.scrollWidth <= el.clientWidth)).toBe(true);
        expect(await sharedHandoff.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
        await expect(internalPolicy).toContainText('· Internal');
        await expect(publicGuide).toBeVisible();
        await expect(publicGuide).not.toContainText(/· (Shared|Not shared|Internal)/);
        await expect(commentMatch).toContainText('rollback plan for the migration window');
        await expect(commentMatch).not.toContainText(/· (Shared|Not shared|Internal)/);
        await expect(recordMatch).toHaveCount(0);

    });
    await test.step('An active share link flips an unshared draft to Shared, and revoking grant/link returns both to Not shared.', async () => {
        const shareLink = await site.post(`/wp-mem/v1/sharing/pages/${populatedDraftId}/links`, { level: 'view' });
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${sharedHandoffId}/grants/${handoffGrant.grants[0].id}`);
        await page.keyboard.press('Escape');
        await expect(modal).toHaveCount(0);
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await modal.getByRole('searchbox', { name: 'Search' }).fill('migration');
        await expect(results.getByRole('menuitem', { name: /Migration proposal B/ })).toContainText('· Shared');
        await expect(results.getByRole('menuitem', { name: new RegExp(sharedHandoffTitle) })).toContainText('· Not shared');
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${populatedDraftId}/links/${shareLink.link.id}`);
        await page.keyboard.press('Escape');
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await modal.getByRole('searchbox', { name: 'Search' }).fill('migration');
        await expect(results.getByRole('menuitem', { name: /Migration proposal B/ })).toContainText('· Not shared');

        await expect(results.getByRole('menuitem', { name: /Cutover Runbook/ })).toHaveCount(0);
        await page.keyboard.press('Escape');
        await site.open(page, `read/${recordId}`);
        await expect(page.locator('#wm-content h1')).toHaveText('Cutover Runbook');
    });
});

test('#35 enforces permissions in workspace search and offers safe empty-search recovery (#385, #418, #457, #688)', async ({
    page,
    site,
}) => {
    await site.createPage('Public Migration Guide', '<p>Public migration steps.</p>');
    const secretId = await site.createPage('Executive Migration Plan', '<p>Confidential migration budget.</p>', {
        status: 'private',
        comment_status: 'open',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${secretId}/comments`, {
        content: 'Secret migration approval details.',
    });
    await site.createPage('Payroll Schedule', '<p>Annual payroll numbers.</p>', { status: 'private' });
    const privateWikiRootId = await site.createPage('Restricted Handbook Root', '<p>Private root.</p>', {
        status: 'private',
    });
    const privateWikiPolicyId = await site.createPage('Confidential HR Policy', '<p>Private policy details.</p>', {
        status: 'private',
        parent: privateWikiRootId,
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: privateWikiRootId });
    const createdDb = await site.post('/wp-mem/v1/databases', { title: 'Ops Tracker' });
    const dbId = createdDb.database?.id ?? createdDb.id;
    await site.post('/wp-mem/v1/capture', {
        kind: 'task',
        title: 'Private Migration Task',
        text: 'Internal migration task details.',
        databaseId: dbId,
    });

    async function focusRecoveryItemByKeyboard(searchInput, menu, targetItem) {
        await searchInput.focus();
        await searchInput.press('ArrowDown');
        const count = await menu.getByRole('menuitem').count();
        for (let step = 0; step < count; step += 1) {
            if (await targetItem.evaluate((node) => node === document.activeElement)) {
                return;
            }
            await searchInput.page().keyboard.press('ArrowDown');
        }
    }

    const adminWikiRest = await site.api('GET', '/wp-mem/v1/search?q=wiki');
    expect(adminWikiRest.total).toBe(0);
    expect(adminWikiRest.recovery?.suggestions?.filter((item) => item.id === 'browse-wiki')).toHaveLength(1);

    await site.open(page, 'home');
    const adminModal = page.getByRole('dialog', { name: 'Search workspace' });
    const adminSearch = adminModal.getByRole('searchbox', { name: 'Search' });
    const adminResults = adminModal.getByRole('menu', { name: 'Results and actions' });
    await test.step('Local search recovery keeps browse actions while Quick capture refreshes the directory', async () => {
        const sidebar = page.locator('#wm-sidebar');
        await expect(sidebar).toContainText('Ops Tracker');
        const directory = await holdNextTreeResponse(page, (url) =>
            (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/databases')
        );
        const missingQuery = (url) => decodeURIComponent(url.href).includes('/wp-mem/v1/search') && url.href.includes('nohits688');
        await page.route(missingQuery, async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, json: { ...(await response.json()), recovery: null } });
        });
        try {
            await sidebar.locator('[data-wm-action="capture"]').click();
            const capture = page.getByRole('dialog', { name: 'Quick capture' });
            await capture.getByLabel('Title').fill('Review the schedule');
            await capture.getByRole('button', { name: 'Save', exact: true }).click();
            await directory.captured;
            await sidebar.locator('[data-wm-action="search"]').click();
            await adminSearch.fill('nohits688');
            await expect(adminResults).toContainText('No matching results.');
            await expect(adminResults.getByRole('menuitem', { name: 'Browse databases' })).toBeVisible();
            await expect(adminResults.getByRole('menuitem', { name: 'Browse Team Wiki' })).toBeVisible();
            await expect(adminResults).not.toContainText('Ops Tracker');
        } finally {
            directory.release();
        }
        await expect(sidebar).toContainText('Ops Tracker');
        await page.unroute(missingQuery);
    });

    await adminSearch.fill('migration');
    await expect(adminResults).toContainText('Public Migration Guide');
    await expect(adminResults).toContainText('Executive Migration Plan');
    await expect(adminResults).not.toContainText('Private Migration Task');

    await adminSearch.fill('wiki');
    await expect(adminResults).toContainText('No matching results.');
    const adminWikiItems = adminResults.getByRole('menuitem', { name: /wiki/i });
    await expect(adminWikiItems).toHaveCount(1);
    await expect(adminWikiItems.first()).toContainText('Team Wiki');
    await expect(adminResults.getByRole('menuitem', { name: 'Show all accessible items' })).toBeVisible();
    await expect(adminResults.getByRole('menuitem', { name: 'Start a new page' })).toBeVisible();
    await expect(adminResults.getByRole('menuitem', { name: 'Open Workspace help' })).toBeVisible();
    await focusRecoveryItemByKeyboard(adminSearch, adminResults, adminWikiItems.first());
    await expect(adminWikiItems.first()).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(adminModal).toHaveCount(0);
    await expect(page).toHaveURL(/#\/wiki$/);
    await expect(page.locator('[data-wp-mem-wiki-index] h1')).toHaveText('Team Wiki');
    await expect(page.locator('[data-wp-mem-wiki-index]')).toContainText('Confidential HR Policy');

    let readerPage;
    let readerNonce;
    let readerModal;
    let readerSearch;
    let readerResults;
    await test.step('#385/#418 Non-wiki unmatched query offers broadening, accessible browsing (including Team Wiki once), and page creation.', async () => {
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await expect(adminModal).toBeVisible();
        await adminSearch.fill('workshop385transfer');
        await expect(adminResults).toContainText('No matching results.');
        await expect(adminResults.getByRole('menuitem', { name: 'Show all accessible items' })).toBeVisible();
        await expect(adminResults.getByRole('menuitem', { name: 'Browse databases' })).toBeVisible();
        await expect(adminResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(1);
        await expect(adminResults.getByRole('menuitem', { name: 'Start a new page' })).toBeVisible();
        await expect(adminResults.getByRole('menuitem', { name: 'Open Workspace help' })).toBeVisible();
        await adminResults.getByRole('menuitem', { name: 'Show all accessible items' }).click();
        await expect(adminSearch).toHaveValue('');
        await expect(adminResults).toContainText('Public Migration Guide');

        readerPage = await site.login('reader');
        readerNonce = await (await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const readerWikiRestResponse = await readerPage.request.fetch('/', {
            method: 'GET',
            params: { rest_route: '/wp-mem/v1/search', q: 'wiki' },
            headers: { 'X-WP-Nonce': readerNonce },
        });
        expect(readerWikiRestResponse.status()).toBe(200);
        const readerWikiRest = await readerWikiRestResponse.json();
        expect(readerWikiRest.total).toBe(0);
        expect(readerWikiRest.recovery?.suggestions?.some((item) => item.id === 'browse-wiki')).toBe(false);
        expect(readerWikiRest.recovery?.message).toMatch(/Team Wiki is unavailable/i);
        expect(readerWikiRest.recovery?.suggestions?.some((item) => item.id === 'create-page')).toBe(false);
        expect(JSON.stringify(readerWikiRest)).not.toMatch(/Restricted Handbook Root|Confidential HR Policy|Payroll Schedule|Executive Migration Plan/);

        await site.open(readerPage, 'home');
        await readerPage.locator('#wm-sidebar [data-wm-action="search"]').click();
        readerModal = readerPage.getByRole('dialog', { name: 'Search workspace' });
        readerSearch = readerModal.getByRole('searchbox', { name: 'Search' });
        readerResults = readerModal.getByRole('menu', { name: 'Results and actions' });

        await readerSearch.fill('migration');
        await expect(readerResults).toContainText('Public Migration Guide');
        await expect(readerResults).not.toContainText('Executive Migration Plan');
        await expect(readerResults).not.toContainText('Secret migration approval');
        await expect(readerResults).not.toContainText('Private Migration Task');

    });
    await test.step('#457 Unmatched wiki query for reader with no accessible wiki omits Browse Team Wiki, explains unavailability, and keeps accessible recovery.', async () => {
        await readerSearch.fill('wiki');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults).toContainText('Team Wiki is unavailable');
        await expect(readerResults).not.toContainText('Restricted Handbook Root');
        await expect(readerResults).not.toContainText('Confidential HR Policy');
        await expect(readerResults).not.toContainText('Executive Migration Plan');
        await expect(readerResults.getByRole('menuitem', { name: 'Start a new page' })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: 'Show all accessible items' })).toBeVisible();
        await expect(readerResults.getByRole('menuitem', { name: 'Browse Home' })).toBeVisible();
        await expect(readerResults.getByRole('menuitem', { name: /Public Migration Guide/ })).toBeVisible();
        await expect(readerResults.getByRole('menuitem', { name: 'Open Workspace help' })).toBeVisible();

    });
    await test.step('#385/#457 Non-wiki unmatched query for reader offers safe recovery without unavailable wiki or creation actions.', async () => {
        await readerSearch.fill('payroll');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults).toContainText('Team Wiki is unavailable');
        await expect(readerResults).not.toContainText('Payroll Schedule');
        await expect(readerResults).not.toContainText('Executive Migration Plan');
        await expect(readerResults.getByRole('menuitem', { name: 'Show all accessible items' })).toBeVisible();
        await expect(readerResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: 'Start a new page' })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: /Public Migration Guide/ })).toBeVisible();
        await readerResults.getByRole('menuitem', { name: 'Show all accessible items' }).click();
        await expect(readerResults).toContainText('Public Migration Guide');

    });
    let users;
    let readerUser;
    let policyGrantId;
    let readerWiki;
    await test.step('#457 Granting only the wiki root (with zero readable categorized pages) still omits Browse Team Wiki;', async () => {
        // granting a categorized wiki page exposes Browse Team Wiki once and opens #/wiki by keyboard.
        users = await site.api('GET', '/wp/v2/users?search=reader&context=edit');
        readerUser = users.find((u) => u.slug === 'reader' || u.username === 'reader');
        expect(readerUser).toBeTruthy();
        await site.post(`/wp-mem/v1/sharing/pages/${privateWikiRootId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });
        await readerSearch.fill('wiki');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults).toContainText('Team Wiki is unavailable');
        await expect(readerResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);

        const policyGrantRes = await site.post(`/wp-mem/v1/sharing/pages/${privateWikiPolicyId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });
        policyGrantId = (policyGrantRes.grants || []).find((g) => g.userId === readerUser.id)?.id;
        expect(policyGrantId).toBeTruthy();
        await readerSearch.fill('unmatchedwiki457');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults).not.toContainText('Team Wiki is unavailable');
        const readerWikiItems = readerResults.getByRole('menuitem', { name: /wiki/i });
        await expect(readerWikiItems).toHaveCount(1);
        await focusRecoveryItemByKeyboard(readerSearch, readerResults, readerWikiItems.first());
        await expect(readerWikiItems.first()).toBeFocused();
        await readerPage.keyboard.press('Enter');
        await expect(readerModal).toHaveCount(0);
        await expect(readerPage).toHaveURL(/#\/wiki$/);
        readerWiki = readerPage.locator('[data-wp-mem-wiki-index]');
        await expect(readerWiki.locator('h1')).toHaveText('Team Wiki');
        await expect(readerWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('1');
        await expect(readerWiki).toContainText('Confidential HR Policy');

    });
    await test.step('Revoking the categorized page grant removes Browse Team Wiki again while leaving the saved wiki root intact.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateWikiPolicyId}/grants/${policyGrantId}`);
        await readerPage.locator('#wm-sidebar [data-wm-action="search"]').click();
        await expect(readerModal).toBeVisible();
        await readerSearch.fill('unmatchedwiki457');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults).toContainText('Team Wiki is unavailable');
        await expect(readerResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
        expect((await site.api('GET', '/wp-mem/v1/wiki/index')).rootPageId).toBe(privateWikiRootId);

        await readerModal.getByRole('button', { name: 'Filters', exact: true }).click();
        await readerModal.getByLabel('Content').selectOption('post');
        const clearFilters = readerResults.getByRole('menuitem', { name: 'Search without filters' });
        await expect(clearFilters).toBeVisible();
        await expect(readerResults).toContainText('Team Wiki is unavailable');
        await expect(readerResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
        await clearFilters.click();
        await expect(clearFilters).toHaveCount(0);

    });
    await test.step('#418 When the server omits Team Wiki or returns an unavailable suggestion, Search hides unavailable actions.', async () => {
        const routePattern = (url) => decodeURIComponent(url.href).includes('/wp-mem/v1/search') && decodeURIComponent(url.href).includes('unavailablewiki418');
        await readerPage.route(routePattern, async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    query: 'unavailablewiki418',
                    filters: { type: 'all', author: 0, from: '', to: '' },
                    total: 0,
                    limit: 25,
                    offset: 0,
                    hasMore: false,
                    results: [],
                    authors: [],
                    recovery: {
                        reason: 'query_no_match',
                        accessibleCount: 1,
                        message: 'No matching results in content you can access.',
                        suggestions: [
                            { id: 'clear-query', label: 'Show all accessible items', ability: 'wp-mem/search-workspace' },
                            { id: 'unknown-destination', label: 'Unavailable tool', ability: 'wp-mem/unknown' },
                            { id: 'create-page', label: 'Start a new page', ability: 'wp-mem/create-document' },
                            { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
                        ],
                    },
                }),
            });
        });
        await readerSearch.fill('unavailablewiki418');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults.getByRole('menuitem', { name: /wiki/i })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: /Unavailable tool/i })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: 'Start a new page' })).toHaveCount(0);
        await expect(readerResults.getByRole('menuitem', { name: 'Show all accessible items' })).toBeVisible();
        await expect(readerResults.getByRole('menuitem', { name: 'Open Workspace help' })).toBeVisible();
        await readerPage.unroute(routePattern);
    });
});

test('#35 opens Discuss focused on the matching comment while pages and records keep Discuss closed', async ({
    page,
    site,
}) => {
    const guideId = await site.createPage('Storage Migration Guide', '<p>Step-by-step migration checklist.</p>', {
        comment_status: 'open',
    });
    const archId = await site.createPage('Architecture Notes', '<p>System topology overview.</p>', {
        comment_status: 'open',
    });
    const createdComment = await site.post(`/wp-mem/v1/sharing/pages/${archId}/comments`, {
        content: 'We need a rollback plan for the migration window.',
    });
    const commentId = createdComment.commentId;
    const createdDb = await site.post('/wp-mem/v1/databases', { title: 'Ops Tracker' });
    const dbId = createdDb.database?.id ?? createdDb.id;
    const createdRecord = await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Cutover Runbook',
        content: '<p>Verify migration metrics before switching traffic.</p>',
    });
    const recordId = createdRecord.record.id;

    await site.open(page, 'home');
    const searchModal = page.getByRole('dialog', { name: 'Search workspace' });
    const searchBox = searchModal.getByRole('searchbox', { name: 'Search' });
    const results = searchModal.getByRole('menu', { name: 'Results and actions' });
    const discuss = page.getByRole('dialog', { name: 'Discuss' });

    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    await searchBox.fill('migration');
    await expect(results.getByRole('menuitem', { name: /Cutover Runbook/ })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await site.open(page, `read/${recordId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Cutover Runbook');
    await expect(discuss).toHaveCount(0);

    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    await searchBox.fill('migration');
    await results.getByRole('menuitem', { name: /Storage Migration Guide/ }).click();
    await expect(searchModal).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${guideId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Storage Migration Guide');
    await expect(discuss).toHaveCount(0);

    await test.step('Comment result navigates to #/read/<archId>, opens Discuss, and focuses the exact comment.', async () => {
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await searchBox.fill('migration');
        await results.getByRole('menuitem', { name: /Architecture Notes/ }).click();
        await expect(searchModal).toHaveCount(0);
        await expect(page).toHaveURL(new RegExp(`#/read/${archId}$`));
        await expect(page.locator('#wm-content h1')).toHaveText('Architecture Notes');
        await expect(discuss).toBeVisible();

        const target = discuss.locator(`[data-wm-discussion-item="comment:${commentId}"]`);
        await expect(target).toBeVisible();
        await expect(target).toContainText('We need a rollback plan for the migration window.');
        await expect(target).toHaveAttribute('aria-current', 'true');
        await expect(target).toBeFocused();

    });
    let palette;
    await test.step('Closing Discuss does not reopen it; reload and Back also keep route.discussion ephemeral.', async () => {
        await discuss.getByRole('button', { name: 'Close' }).click();
        await expect(discuss).toHaveCount(0);

        await page.reload();
        await expect(page.locator('#wm-content h1')).toHaveText('Architecture Notes');
        await expect(discuss).toHaveCount(0);

        await page.locator('#wm-sidebar [data-wm-action="home"]').click();
        await expect(page).toHaveURL(/#\/home$/);
        await page.goBack();
        await expect(page).toHaveURL(new RegExp(`#/read/${archId}$`));
        await expect(page.locator('#wm-content h1')).toHaveText('Architecture Notes');
        await expect(discuss).toHaveCount(0);

        await page.locator('#wm-sidebar [data-wm-action="home"]').click();
        await page.locator('#wm-content h1').click();
        await page.keyboard.press('ControlOrMeta+k');
        palette = page.getByRole('dialog');
        await expect(palette).toBeVisible();
        const paletteInput = palette.locator('input[type="search"], input[role="combobox"], input[type="text"]').first();
        await paletteInput.fill('rollback plan for the migration window');
        const paletteOption = palette.getByRole('option', { name: /Architecture Notes · comment/ });
        await expect(paletteOption).toBeVisible();
        await paletteOption.click();
        await expect(page).toHaveURL(new RegExp(`#/read/${archId}$`));
        await expect(discuss).toBeVisible();
        await expect(discuss.locator(`[data-wm-discussion-item="comment:${commentId}"]`)).toBeFocused();
        await discuss.getByRole('button', { name: 'Close' }).click();

    });
    let isSearchUrl;
    let deferred;
    let seenQueries;
    let waitForRequest;
    await test.step('#455 Controlled network delivery: immediate accessible loading feedback on open/reopen,', async () => {
        // debouncing, stale-response rejection, clear, empty state, failure + Retry, and permission boundary.
        await site.createPage('Restricted Search Secret 455', '<p>Private executive notes.</p>', { status: 'private' });
        await page.locator('#wm-sidebar [data-wm-action="home"]').click();
        await expect(page).toHaveURL(/#\/home$/);

        const searchParam = (url, key) => {
            const direct = url.searchParams.get(key);
            if (direct !== null) return direct;
            const restRoute = url.searchParams.get('rest_route') || '';
            const idx = restRoute.indexOf('?');
            return idx >= 0 ? new URLSearchParams(restRoute.slice(idx + 1)).get(key) || '' : '';
        };
        isSearchUrl = (url) => decodeURIComponent(url.href).includes('/wp-mem/v1/search');
        deferred = () => {
            let resolve;
            const promise = new Promise((res) => {
                resolve = res;
            });
            return { promise, resolve };
        };

        const heldRequests = [];
        seenQueries = [];
        let nextGate = null;
        waitForRequest = () => {
            const gate = deferred();
            nextGate = gate;
            return gate.promise;
        };
        await page.route(isSearchUrl, async (route) => {
            const url = new URL(route.request().url());
            const q = searchParam(url, 'q');
            seenQueries.push(q);
            const entry = { route, q, gate: deferred() };
            heldRequests.push(entry);
            if (nextGate) {
                const notify = nextGate;
                nextGate = null;
                notify.resolve(entry);
            }
            const action = await entry.gate.promise;
            if (action.kind === 'real') {
                const response = await route.fetch();
                await route.fulfill({ response }).catch(() => {});
            } else {
                await route.fulfill(action.response).catch(() => {});
            }
        });

    });
    await test.step('Opening from Home shows immediate accessible loading feedback until real results arrive.', async () => {
        const firstReqPromise = waitForRequest();
        await page.locator('#wm-content').getByRole('button', { name: 'Search workspace' }).click();
        const firstReq = await firstReqPromise;
        await expect(searchModal).toBeVisible();
        await expect(searchBox).toBeFocused();
        await expect(searchModal.getByRole('status')).toHaveText('Loading accessible results…');
        await expect(searchModal.locator('.components-spinner')).toBeVisible();
        await expect(searchModal.locator('[aria-busy="true"]')).toHaveCount(1);
        await expect(searchModal).not.toContainText('No matching results.');

        firstReq.gate.resolve({ kind: 'real' });
        await expect(searchModal.getByRole('status')).toContainText(/Showing \d+ of \d+ results?/);
        await expect(searchModal.locator('.components-spinner')).toHaveCount(0);
        await expect(searchModal.locator('[aria-busy="false"]')).toHaveCount(1);
        await expect(results).toContainText('Storage Migration Guide');

    });
    await test.step('Closing while pending and reopening shows immediate loading feedback and discards stale response.', async () => {
        await searchBox.press('Escape');
        await expect(searchModal).toHaveCount(0);

        const closedReqPromise = waitForRequest();
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const closedReq = await closedReqPromise;
        await expect(searchModal.getByRole('status')).toHaveText('Loading accessible results…');
        await expect(searchModal.locator('[aria-busy="true"]')).toHaveCount(1);
        await searchBox.press('Escape');
        await expect(searchModal).toHaveCount(0);

        const reopenReqPromise = waitForRequest();
        await page.locator('#wm-content').getByRole('button', { name: 'Search workspace' }).click();
        const reopenReq = await reopenReqPromise;
        await expect(searchModal.getByRole('status')).toHaveText('Loading accessible results…');
        await expect(searchModal.locator('.components-spinner')).toBeVisible();
        await expect(searchModal.locator('[aria-busy="true"]')).toHaveCount(1);

        closedReq.gate.resolve({
            kind: 'custom',
            response: {
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    results: [{ id: 'page:999999', type: 'page', title: 'Stale Closed Result 455' }],
                    total: 1,
                    offset: 0,
                    hasMore: false,
                    authors: [],
                }),
            },
        });
        await expect(searchModal.getByRole('status')).toHaveText('Loading accessible results…');
        await expect(results).not.toContainText('Stale Closed Result 455');

        reopenReq.gate.resolve({ kind: 'real' });
        await expect(searchModal.getByRole('status')).toContainText(/Showing \d+ of \d+ results?/);
        await expect(results).toContainText('Storage Migration Guide');
        await expect(results).not.toContainText('Stale Closed Result 455');

    });
    await test.step('Debouncing coalesces rapid typing into one request and rejects stale earlier query responses.', async () => {
        const migReqPromise = waitForRequest();
        await searchBox.fill('mig');
        await expect(searchModal.getByRole('status')).toHaveText('Searching accessible results…');
        await expect(searchModal.locator('[aria-busy="true"]')).toHaveCount(1);
        const migReq = await migReqPromise;

        seenQueries.length = 0;
        const cutoverReqPromise = waitForRequest();
        await searchBox.evaluate(async (input) => {
            const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
            const tick = () =>
                new Promise((resolve) => {
                    const channel = new MessageChannel();
                    channel.port1.onmessage = () => resolve();
                    channel.port2.postMessage(null);
                });
            for (const value of ['sto', 'stor', 'storage']) {
                set.call(input, value);
                input.dispatchEvent(new Event('input', { bubbles: true }));
                await tick();
            }
        });
        const cutoverReq = await cutoverReqPromise;
        expect(seenQueries).toEqual(['storage']);
        await expect(searchModal.getByRole('status')).toHaveText('Searching accessible results…');

        cutoverReq.gate.resolve({ kind: 'real' });
        await expect(results).toContainText('Storage Migration Guide');
        await expect(results).not.toContainText('Cutover Runbook');
        await expect(searchModal.locator('[aria-busy="false"]')).toHaveCount(1);

        migReq.gate.resolve({
            kind: 'custom',
            response: {
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    results: [{ id: 'page:888888', type: 'page', title: 'Stale Mig Result 455' }],
                    total: 1,
                    offset: 0,
                    hasMore: false,
                    authors: [],
                }),
            },
        });
        await expect(results).toContainText('Storage Migration Guide');
        await expect(results).not.toContainText('Cutover Runbook');
        await expect(results).not.toContainText('Stale Mig Result 455');

    });
    await test.step('Clearing search immediately enters loading feedback without keeping stale filtered results.', async () => {
        const clearReqPromise = waitForRequest();
        await searchModal.getByRole('button', { name: 'Reset search' }).click();
        const clearReq = await clearReqPromise;
        expect(clearReq.q).toBe('');
        await expect(searchModal.getByRole('status')).toHaveText('Loading accessible results…');
        await expect(searchModal.locator('[aria-busy="true"]')).toHaveCount(1);
        await expect(results).not.toContainText('Cutover Runbook');
        clearReq.gate.resolve({ kind: 'real' });
        await expect(results).toContainText('Storage Migration Guide');
        await expect(searchModal.locator('[aria-busy="false"]')).toHaveCount(1);

    });
    await test.step('Empty state transitions cleanly from loading feedback to No matching results.', async () => {
        const emptyReqPromise = waitForRequest();
        await searchBox.fill('nomatch455sentinel');
        await expect(searchModal.getByRole('status')).toHaveText('Searching accessible results…');
        await expect(searchModal).not.toContainText('No matching results.');
        const emptyReq = await emptyReqPromise;
        emptyReq.gate.resolve({ kind: 'real' });
        await expect(searchModal.locator('.components-spinner')).toHaveCount(0);
        await expect(searchModal.locator('[aria-busy="false"]')).toHaveCount(1);
        await expect(results).toContainText('No matching results.');

    });
    await test.step('Failure clears loading feedback, surfaces Retry (never empty state), and Retry recovers cleanly.', async () => {
        const failReqPromise = waitForRequest();
        await searchBox.fill('storage');
        await expect(searchModal.getByRole('status')).toHaveText('Searching accessible results…');
        const failReq = await failReqPromise;
        failReq.gate.resolve({
            kind: 'custom',
            response: {
                status: 500,
                contentType: 'application/json',
                body: JSON.stringify({ code: 'wp_mem_search_failed', message: 'Temporary search outage 455.' }),
            },
        });
        await expect(searchModal.locator('.components-spinner')).toHaveCount(0);
        await expect(searchModal.locator('[aria-busy="false"]')).toHaveCount(1);
        const errorNotice = searchModal.locator('.components-notice.is-error');
        await expect(errorNotice).toContainText('Temporary search outage 455.');
        await expect(searchModal).not.toContainText('No matching results.');

        const retryReqPromise = waitForRequest();
        await errorNotice.getByRole('button', { name: 'Retry', exact: true }).click();
        const retryReq = await retryReqPromise;
        await expect(errorNotice).toHaveCount(0);
        await expect(searchBox).toBeFocused();
        await expect(searchModal.getByRole('status')).toHaveText('Searching accessible results…');
        await expect(searchModal.locator('.components-spinner')).toBeVisible();
        await expect(searchModal.locator('[aria-busy="true"]')).toHaveCount(1);
        retryReq.gate.resolve({ kind: 'real' });
        await expect(searchModal.locator('.components-spinner')).toHaveCount(0);
        await expect(searchModal.locator('[aria-busy="false"]')).toHaveCount(1);
        await expect(results).toContainText('Storage Migration Guide');

        await page.unroute(isSearchUrl);

    });
    let readerPage;
    let readerModal;
    await test.step('Permission boundary: reader sees loading feedback then only accessible results (private pages stay hidden).', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, 'home');
        let releaseReaderSearch;
        const readerReqSeen = deferred();
        await readerPage.route(isSearchUrl, async (route) => {
            const wait = deferred();
            releaseReaderSearch = wait.resolve;
            readerReqSeen.resolve();
            await wait.promise;
            const response = await route.fetch();
            await route.fulfill({ response }).catch(() => {});
        });
        await readerPage.locator('#wm-content').getByRole('button', { name: 'Search workspace' }).click();
        await readerReqSeen.promise;
        readerModal = readerPage.getByRole('dialog', { name: 'Search workspace' });
        await expect(readerModal.getByRole('status')).toHaveText('Loading accessible results…');
        await expect(readerModal.locator('[aria-busy="true"]')).toHaveCount(1);
        await expect(readerModal).not.toContainText('Restricted Search Secret 455');
        releaseReaderSearch();
        await expect(readerModal.locator('[aria-busy="false"]')).toHaveCount(1);
        await expect(readerModal.getByRole('menu', { name: 'Results and actions' })).toContainText('Storage Migration Guide');
        await expect(readerModal).not.toContainText('Restricted Search Secret 455');
        await readerPage.unroute(isSearchUrl);
    });
});

test('#35 scrolls and focuses a nested reply inside a crowded discussion and supports same-page comment jumps', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage('Release Discussion', '<p>Launch readiness tracker.</p>', {
        comment_status: 'open',
    });

    const first = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/comments`, {
        content: 'Alpha opening checkpoint before traffic shift.',
    });
    const firstId = first.commentId;

    let lastRootId = firstId;
    for (let i = 1; i <= 22; i += 1) {
        const res = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/comments`, {
            content: `Thread ${i}: routine deployment checklist item with enough text to expand the discussion modal height cleanly.`,
        });
        lastRootId = res.commentId;
    }

    const deepReply = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/comments`, {
        parent_id: lastRootId,
        content: 'Zeta nested reply rollback signoff for crowded discussion.',
    });
    const deepReplyId = deepReply.commentId;

    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    const searchModal = page.getByRole('dialog', { name: 'Search workspace' });
    const searchBox = searchModal.getByRole('searchbox', { name: 'Search' });
    const results = searchModal.getByRole('menu', { name: 'Results and actions' });
    const discuss = page.getByRole('dialog', { name: 'Discuss' });

    await searchBox.fill('Zeta nested reply rollback signoff');
    await results.getByRole('menuitem', { name: /Release Discussion/ }).click();

    await expect(page).toHaveURL(new RegExp(`#/read/${pageId}$`));
    await expect(discuss).toBeVisible();

    const replyTarget = discuss.locator(`[data-wm-discussion-item="comment:${deepReplyId}"]`);
    await expect(replyTarget).toBeVisible();
    await expect(replyTarget).toContainText('Zeta nested reply rollback signoff');
    await expect(replyTarget).toHaveAttribute('aria-current', 'true');
    await expect(replyTarget).toBeFocused();

    await test.step('Confirm the nested reply is scrolled into the visible area of the modal, below its sticky header.', async () => {
        const box = await replyTarget.boundingBox();
        const contentBox = await discuss.locator('.components-modal__content').boundingBox();
        const headerBox = await discuss.locator('.components-modal__header').boundingBox();
        expect(box).not.toBeNull();
        expect(contentBox).not.toBeNull();
        expect(headerBox).not.toBeNull();
        expect(box.y).toBeGreaterThanOrEqual(headerBox.y + headerBox.height - 2);
        expect(box.y + box.height).toBeLessThanOrEqual(contentBox.y + contentBox.height + 2);

        await page.keyboard.press('Escape');
        await expect(discuss).toHaveCount(0);

        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await searchBox.fill('Alpha opening checkpoint');
        await results.getByRole('menuitem', { name: /Release Discussion/ }).click();

        await expect(page).toHaveURL(new RegExp(`#/read/${pageId}$`));
        await expect(discuss).toBeVisible();
        const firstTarget = discuss.locator(`[data-wm-discussion-item="comment:${firstId}"]`);
        await expect(firstTarget).toBeVisible();
        await expect(firstTarget).toHaveAttribute('aria-current', 'true');
        await expect(firstTarget).toBeFocused();
    });
});

test('#35 rechecks access and safely handles read-only viewers, revoked access, deleted comments, and cancelled navigation', async ({
    page,
    site,
    server,
}) => {
    const secretId = await site.createPage('Secret Acquisition Terms', '<p>Confidential terms.</p>', {
        status: 'private',
    });
    const sharedId = await site.createPage('Quarterly Operations', '<p>Quarterly status summary.</p>', {
        status: 'private',
        comment_status: 'open',
    });
    const otherId = await site.createPage(
        'Draft Scratchpad',
        '<!-- wp:paragraph -->\n<p>Editable notes.</p>\n<!-- /wp:paragraph -->',
    );

    let sharedCommentId;
    let restricted;
    let grantRes;
    let grantId;
    await test.step('Public comment referencing a private page, plus an editor-only private note.', async () => {
        const sharedComment = await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/comments`, {
            content: `Review quarterly35sync alongside [[page:${secretId}]].`,
            mentions: [{ type: 'page', id: secretId }],
        });
        sharedCommentId = sharedComment.commentId;
        // Match the protected metadata WordPress restores from a workspace backup.
        restricted = await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/comments`, {
            parent_id: sharedCommentId,
            content: 'Editor-only reply to quarterly35sync.',
        });
        const markPrivate = `
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            $_SERVER['SERVER_PORT'] = 80;
            $_SERVER['REQUEST_URI'] = '/';
            require 'wordpress/wp-load.php';
            if (!update_comment_meta((int) $argv[1], '_wp_mem_private', '1')) exit(1);
        `;
        execFileSync('php', ['-r', markPrivate, String(restricted.commentId)], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
        });
        await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/notes`, {
            content: 'Internal quarterly35sync editor-only note.',
        });

        grantRes = await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/grants`, {
            email: 'reader@example.test',
            level: 'view',
        });
        grantId = grantRes.grants.find((g) => g.level === 'view')?.id;
        expect(grantId).toBeTruthy();

    });
    let reader;
    let readerSearchBox;
    let readerResults;
    let readerDiscuss;
    await test.step('Read-only viewer searches and opens the comment without private note or secret title leaks.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'home');
        await reader.locator('#wm-sidebar [data-wm-action="search"]').click();
        const readerSearchModal = reader.getByRole('dialog', { name: 'Search workspace' });
        readerSearchBox = readerSearchModal.getByRole('searchbox', { name: 'Search' });
        readerResults = readerSearchModal.getByRole('menu', { name: 'Results and actions' });

        await readerSearchBox.fill('Quarterly Operations');
        await expect(readerResults.getByRole('menuitem', { name: /Quarterly Operations · Shared/ })).toBeVisible();
        await expect(readerResults).not.toContainText('reader@example.test');
        await expect(readerResults).not.toContainText('Secret Acquisition Terms');

        await readerSearchBox.fill('quarterly35sync');
        await expect(readerResults).toContainText('Review quarterly35sync alongside Private page.');
        await expect(readerResults).not.toContainText('Secret Acquisition Terms');
        await expect(readerResults).not.toContainText('editor-only note');
        await expect(readerResults).not.toContainText('Editor-only reply');

        await readerResults.getByRole('menuitem', { name: /Quarterly Operations/ }).click();
        await expect(reader).toHaveURL(new RegExp(`#/read/${sharedId}$`));
        readerDiscuss = reader.getByRole('dialog', { name: 'Discuss' });
        await expect(readerDiscuss).toBeVisible();
        const readerTarget = readerDiscuss.locator(`[data-wm-discussion-item="comment:${sharedCommentId}"]`);
        await expect(readerTarget).toContainText('Review quarterly35sync alongside Private page.');
        await expect(readerTarget).toBeFocused();
        await expect(readerDiscuss).not.toContainText('Secret Acquisition Terms');
        await expect(readerDiscuss).not.toContainText('Editor-only reply');
        await expect(readerDiscuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await expect(readerDiscuss.getByRole('textbox', { name: 'Post comment' })).toHaveCount(0);
        await expect(readerDiscuss.getByRole('button', { name: 'Reply', exact: true })).toHaveCount(0);

        await readerDiscuss.getByRole('button', { name: 'Close' }).click();
        await expect(readerDiscuss).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);

    });
    await test.step('Access revoked after search: clicking stale search result does not open Discuss or leak content.', async () => {
        await reader.locator('#wm-sidebar [data-wm-action="home"]').click();
        await reader.locator('#wm-sidebar [data-wm-action="search"]').click();
        await readerSearchBox.fill('quarterly35sync');
        await expect(readerResults.getByRole('menuitem', { name: /Quarterly Operations/ })).toBeVisible();

        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${sharedId}/grants/${grantId}`);

        await readerResults.getByRole('menuitem', { name: /Quarterly Operations/ }).click();
        await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
        await expect(readerDiscuss).toHaveCount(0);
        await expect(reader.locator('#wm-content')).not.toContainText('Quarterly status summary.');

    });
    await test.step('Fresh search after revocation omits the page for reader while owner sees it as Not shared (#454).', async () => {
        await reader.locator('#wm-sidebar [data-wm-action="search"]').click();
        await readerSearchBox.fill('Quarterly Operations');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults.locator('.wm-search-item')).toHaveCount(0);
    });
    await test.step('The open workspace still has the old page tree. Recovery must honor the new search permissions.', async () => {
        await expect(readerResults).not.toContainText('Quarterly Operations');
        await reloadWorkspace(reader);
        await reader.locator('#wm-sidebar [data-wm-action="search"]').click();
        await readerSearchBox.fill('Quarterly Operations');
        await expect(readerResults).toContainText('No matching results.');
        await expect(readerResults).not.toContainText('Quarterly Operations');
        await reader.keyboard.press('Escape');

    });
    let adminSearchBox;
    let adminResults;
    let adminDiscuss;
    await test.step('Deleted comment after search: Discuss opens safely and reports unavailable comment without crashing.', async () => {
        const deletableComment = await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/comments`, {
            content: 'Ephemeral deleted35target comment text.',
        });
        const deletableCommentId = deletableComment.commentId;

        await site.open(page, 'home');
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const adminSearchModal = page.getByRole('dialog', { name: 'Search workspace' });
        adminSearchBox = adminSearchModal.getByRole('searchbox', { name: 'Search' });
        adminResults = adminSearchModal.getByRole('menu', { name: 'Results and actions' });
        adminDiscuss = page.getByRole('dialog', { name: 'Discuss' });

        await adminSearchBox.fill('Quarterly Operations');
        await expect(adminResults.getByRole('menuitem', { name: /Quarterly Operations · Not shared/ })).toBeVisible();

        await adminSearchBox.fill('deleted35target');
        await expect(adminResults.getByRole('menuitem', { name: /Quarterly Operations/ })).toBeVisible();

        await site.api('DELETE', `/wp/v2/comments/${deletableCommentId}?force=true`);

        await adminResults.getByRole('menuitem', { name: /Quarterly Operations/ }).click();
        await expect(page).toHaveURL(new RegExp(`#/read/${sharedId}$`));
        await expect(adminDiscuss).toBeVisible();
        await expect(adminDiscuss).toContainText('The selected comment is no longer available.');
        await expect(adminDiscuss).toContainText('Review quarterly35sync alongside Secret Acquisition Terms.');
        await expect(adminDiscuss).toContainText('Editor-only reply');
        await adminDiscuss.getByRole('button', { name: 'Close' }).click();

    });
    await test.step('Cancelled navigation from a dirty editor keeps the editor open and never opens Discuss.', async () => {
        await site.open(page, 'edit/' + otherId);
        const editorFrame = page.frameLocator('iframe.wm-editor');
        const editorCanvas = editorFrame.frameLocator('iframe[name="editor-canvas"]');
        const editableParagraph = editorCanvas.locator('p', { hasText: 'Editable notes.' });
        await expect(editableParagraph).toBeVisible({ timeout: 15_000 });
        await editableParagraph.click();
        await page.keyboard.press('End');
        await page.keyboard.type(' Unsaved draft edit.');
        await expect(page.locator('#wm-breadcrumbs')).toContainText('*');

        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await adminSearchBox.fill('quarterly35sync');
        await adminResults
            .getByRole('menuitem', { name: /Quarterly Operations/ })
            .filter({ hasText: 'Review quarterly35sync' })
            .click();

        const discardDialog = page.getByRole('dialog', { name: 'Discard unsaved changes?' });
        await expect(discardDialog).toBeVisible();
        await discardDialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(discardDialog).toHaveCount(0);
        await expect(page).toHaveURL(new RegExp(`#/edit/${otherId}$`));
        await expect(adminDiscuss).toHaveCount(0);
    });
});


test('#36 narrows workspace search by content type and author and restores all matches on Clear filters', async ({
    page,
    site,
}) => {
    const adminPageId = await site.createPage('Admin Release Plan', '<p>Release overview from admin.</p>', {
        author: 1,
        comment_status: 'open',
    });
    await site.createPage('Editor Release Checklist', '<p>Release checklist from editor.</p>', { author: 2 });
    await site.post(`/wp-mem/v1/sharing/pages/${adminPageId}/comments`, {
        content: 'Release sign-off comment ready.',
    });
    const createdDb = await site.post('/wp-mem/v1/databases', { title: 'Releases' });
    const dbId = createdDb.database?.id ?? createdDb.id;
    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Release Sign-off Tracker',
        content: '<p>Track release approval status.</p>',
    });

    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();

    const modal = page.getByRole('dialog', { name: 'Search workspace' });
    await modal.getByRole('searchbox', { name: 'Search' }).fill('release');
    const results = modal.getByRole('menu', { name: 'Results and actions' });

    await expect(results).toContainText('Admin Release Plan');
    await expect(results).toContainText('Editor Release Checklist');
    await expect(results).toContainText('Release sign-off comment ready.');
    await expect(results).not.toContainText('Release Sign-off Tracker');

    await modal.getByRole('button', { name: 'Filters', exact: true }).click();
    const contentSelect = modal.getByLabel('Content');
    const authorSelect = modal.getByLabel('Author');

    await expect(contentSelect.locator('option[value="record"]')).toHaveCount(0);
    await contentSelect.selectOption('post');
    await expect(results).toContainText('No matching results');
    await expect(results.getByRole('menuitem', { name: /Release Sign-off Tracker/ })).toHaveCount(0);

    await contentSelect.selectOption('comment');
    await expect(results).toContainText('Release sign-off comment ready.');
    await expect(results).not.toContainText('Release Sign-off Tracker');
    await expect(results).not.toContainText('Editor Release Checklist');

    await contentSelect.selectOption('page');
    await authorSelect.selectOption({ label: 'editor' });
    await expect(results).toContainText('Editor Release Checklist');
    await expect(results).not.toContainText('Admin Release Plan');
    await expect(results).not.toContainText('Release Sign-off Tracker');

    await modal.getByRole('button', { name: 'Clear filters', exact: true }).click();
    await expect(contentSelect).toHaveValue('all');
    await expect(authorSelect).toHaveValue('0');
    await expect(results).toContainText('Admin Release Plan');
    await expect(results).toContainText('Editor Release Checklist');
    await expect(results).toContainText('Release sign-off comment ready.');
    await expect(results).not.toContainText('Release Sign-off Tracker');
});

test('#36 narrows workspace search by date range and combines date with content type', async ({ page, site }) => {
    await site.createPage('April Early Release', '<p>Early release notes.</p>', { date: '2026-04-02T10:00:00' });
    await site.createPage('April Mid Release', '<p>Mid release notes.</p>', { date: '2026-04-10T10:00:00' });
    await site.createPage('April Late Release', '<p>Late release notes.</p>', { date: '2026-04-20T10:00:00' });

    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();

    const modal = page.getByRole('dialog', { name: 'Search workspace' });
    await modal.getByRole('searchbox', { name: 'Search' }).fill('release');
    const results = modal.getByRole('menu', { name: 'Results and actions' });
    await expect(results).toContainText('April Early Release');
    await expect(results).toContainText('April Mid Release');
    await expect(results).toContainText('April Late Release');

    await modal.getByRole('button', { name: 'Filters', exact: true }).click();
    await modal.getByLabel('From').fill('2026-04-05');
    await modal.getByLabel('To').fill('2026-04-12');

    await expect(results).toContainText('April Mid Release');
    await expect(results).not.toContainText('April Early Release');
    await expect(results).not.toContainText('April Late Release');

    await modal.getByLabel('Content').selectOption('comment');
    await expect(results).toContainText('No matching results.');

    await modal.getByRole('button', { name: 'Clear filters', exact: true }).click();
    await expect(results).toContainText('April Early Release');
    await expect(results).toContainText('April Mid Release');
    await expect(results).toContainText('April Late Release');
});

test('#36 keeps comment-only and page-only authors discoverable, exposes active filters when collapsed, and reports reversed dates', async ({
    page,
    site,
}) => {
    const publicId = await site.createPage('Shared Release Notes', '<p>Notes for everyone.</p>', {
        author: 1,
        comment_status: 'open',
    });
    await site.createPage('Editor Spec Page', '<p>Written only by editor.</p>', { author: 2 });

    let readerPage;
    let modal;
    await test.step('Reader posts the only approved comment and has authored no pages, posts, or records.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${publicId}`);
        await readerPage.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
        const discuss = readerPage.getByRole('dialog', { name: 'Discuss' });
        await discuss.getByLabel('Post comment').fill('Comment-only author release question.');
        await discuss.getByRole('button', { name: 'Post comment', exact: true }).click();
        await expect(discuss).toContainText('Comment-only author release question.');

        await site.open(page, 'home');
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        modal = page.getByRole('dialog', { name: 'Search workspace' });
        await modal.getByRole('button', { name: 'Filters', exact: true }).click();

    });
    let authorSelect;
    await test.step('Comment-only author is already discoverable on initial load and stays present when switching to Post.', async () => {
        authorSelect = modal.getByLabel('Author');
        await expect(authorSelect.locator('option', { hasText: 'reader' })).toHaveCount(1);
        await modal.getByLabel('Content').selectOption('post');
        await expect(authorSelect.locator('option', { hasText: 'reader' })).toHaveCount(1);
        await expect(authorSelect.locator('option', { hasText: 'editor' })).toHaveCount(1);

    });
    await test.step('Collapsing Filters keeps active filter badges and Clear filters visible.', async () => {
        await modal.getByLabel('Content').selectOption('page');
        await authorSelect.selectOption({ label: 'editor' });
        await modal.getByRole('button', { name: 'Filters', exact: true }).click();

        const activeRegion = modal.getByRole('region', { name: 'Active filters' });
        await expect(activeRegion).toBeVisible();
        await expect(activeRegion).toContainText('Content: Page');
        await expect(activeRegion).toContainText('Author: editor');
        await activeRegion.getByRole('button', { name: 'Remove Author: editor' }).click();
        await expect(activeRegion).not.toContainText('Author: editor');

    });
    await test.step('Reversed date range reports an explicit validation error instead of silently swapping inputs.', async () => {
        await modal.getByRole('button', { name: 'Filters', exact: true }).click();
        await modal.getByLabel('From').fill('2026-04-20');
        await modal.getByLabel('To').fill('2026-04-05');
        await expect(modal.locator('.components-notice.is-error')).toContainText('From date must be on or before the To date');
        await expect(modal.getByLabel('From')).toHaveValue('2026-04-20');
        await expect(modal.getByLabel('To')).toHaveValue('2026-04-05');

        await modal.getByRole('button', { name: 'Clear filters', exact: true }).click();
        await expect(modal.locator('.components-notice.is-error')).toHaveCount(0);
        await expect(modal.getByRole('menu', { name: 'Results and actions' })).toContainText('Shared Release Notes');
    });
});

test('#36 shows search totals and loads further pages to reach the 28th match', async ({ page, site }) => {
    for (let i = 1; i <= 28; i += 1) {
        const label = String(i).padStart(2, '0');
        await site.createPage(`Paginated Match ${label}`, `<p>Shared batch36token entry ${label}.</p>`, {
            date: `2026-04-${String(Math.min(28, i)).padStart(2, '0')}T10:${label}:00`,
        });
    }

    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    const modal = page.getByRole('dialog', { name: 'Search workspace' });
    await modal.getByRole('searchbox', { name: 'Search' }).fill('batch36token');

    await expect(modal).toContainText('Showing 25 of 28 results');
    const results = modal.getByRole('menu', { name: 'Results and actions' });
    await expect(results.getByRole('menuitem', { name: /Paginated Match/ })).toHaveCount(25);

    const loadMore = modal.getByRole('button', { name: 'Show more results', exact: true });
    await expect(loadMore).toBeVisible();

    await test.step('#455 Show more results gives accessible loading feedback, preserves loaded rows on failure, and retries cleanly.', async () => {
        const isPage2 = (url) => {
            const href = decodeURIComponent(url.href);
            return href.includes('/wp-mem/v1/search') && href.includes('offset=25');
        };
        let page2Attempt = 0;
        let releasePage2 = null;
        let page2Seen = null;
        const awaitPage2 = () =>
            new Promise((resolve) => {
                page2Seen = resolve;
            });
        await page.route(isPage2, async (route) => {
            page2Attempt += 1;
            const attempt = page2Attempt;
            const gate = new Promise((resolve) => {
                releasePage2 = resolve;
            });
            if (page2Seen) {
                const done = page2Seen;
                page2Seen = null;
                done();
            }
            await gate;
            if (attempt === 1) {
                await route.fulfill({
                    status: 500,
                    contentType: 'application/json',
                    body: JSON.stringify({ code: 'wp_mem_search_failed', message: 'Could not load more results.' }),
                });
                return;
            }
            const response = await route.fetch();
            await route.fulfill({ response });
        });

        const firstPage2Seen = awaitPage2();
        await loadMore.click();
        await firstPage2Seen;
        await expect(modal.getByRole('status')).toHaveText('Showing 25 of 28 results · Loading more results…');
        await expect(modal.locator('.components-spinner')).toBeVisible();
        await expect(modal.locator('[aria-busy="true"]')).toHaveCount(1);
        await expect(loadMore).toBeDisabled();
        await expect(results.getByRole('menuitem', { name: /Paginated Match/ })).toHaveCount(25);

        releasePage2();
        const page2Error = modal.locator('.components-notice.is-error');
        await expect(page2Error).toContainText('Could not load more results.');
        await expect(modal.locator('[aria-busy="false"]')).toHaveCount(1);
        await expect(results.getByRole('menuitem', { name: /Paginated Match/ })).toHaveCount(25);

        const retryPage2Seen = awaitPage2();
        await page2Error.getByRole('button', { name: 'Retry', exact: true }).click();
        await retryPage2Seen;
        await expect(page2Error).toHaveCount(0);
        await expect(modal.getByRole('status')).toHaveText('Showing 25 of 28 results · Loading more results…');
        await expect(modal.locator('[aria-busy="true"]')).toHaveCount(1);

        releasePage2();
        await expect(modal).toContainText('Showing 28 of 28 results');
        await expect(modal.locator('[aria-busy="false"]')).toHaveCount(1);
        await expect(loadMore).toHaveCount(0);
        await expect(results.getByRole('menuitem', { name: /Paginated Match/ })).toHaveCount(28);
        await page.unroute(isPage2);

        await results.getByRole('menuitem', { name: /Paginated Match 01/ }).click();
        await expect(page.locator('#wm-content h1')).toHaveText('Paginated Match 01');
    });
});

test('#36 keeps subscriber search, tree, wiki, inbox, and capture matches permission-filtered on a crowded workspace (#561)', async ({
    site,
}) => {
    // Seed unshared private/draft pages and a private comment as admin.
    for (let i = 1; i <= 12; i += 1) {
        const status = i % 3 === 0 ? 'draft' : 'private';
        const secretId = await site.createPage(
            `Vault Secret 561-${i}`,
            `<p>Confidential secret561phrase ${i}.</p>`,
            i === 1 ? { status, comment_status: 'open' } : { status }
        );
        if (i === 1) {
            await site.post('/wp/v2/comments', {
                post: secretId,
                content: 'Hidden secret561comment on private page.',
            });
        }
    }

    // Seed readable pages for subscriber: public, internal, directly shared, and a wiki with a shared leaf.
    const publicId = await site.createPage(
        'Public 561 Overview',
        '<p>Visible token561readable summary.</p><!-- wp:wp-mem/checklist {"items":[{"id":"e561","text":"Subscriber visible checklist","checked":false}]} /-->',
        { comment_status: 'open' }
    );
    await site.post('/wp/v2/comments', {
        post: publicId,
        content: 'Visible comment561readable discussion.',
    });

    await site.createPage(
        'Internal 561 Update',
        '<p>Member token561readable notes.</p>',
        { status: 'private', meta: { _wp_mem_audience: 'internal' } }
    );

    const sharedId = await site.createPage(
        'Shared 561 Private Note',
        '<p>Granted token561readable content.</p>',
        { status: 'private' }
    );
    await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/grants`, { user_id: 3, level: 'view' });

    const wikiHomeId = await site.createPage('Wiki 561 Home', '<p>Shared handbook intro.</p>');
    await site.post(`/wp-mem/v1/wiki/pages/${wikiHomeId}/home`, { enabled: true });
    const wikiGuideId = await site.createPage('Wiki 561 Public Guide', '<p>Guide body.</p>', {
        parent: wikiHomeId,
    });
    await site.post(`/wp-mem/v1/wiki/pages/${wikiGuideId}/section`, { section: 'guides' });
    const wikiPrivateFolderId = await site.createPage('Wiki 561 Private Folder', '<p>Hidden folder.</p>', {
        parent: wikiHomeId,
        status: 'private',
    });
    const wikiSharedLeafId = await site.createPage('Wiki 561 Shared Leaf', '<p>Granted leaf.</p>', {
        parent: wikiPrivateFolderId,
        status: 'private',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${wikiSharedLeafId}/grants`, { user_id: 3, level: 'view' });

    const readerPage = await site.login('reader');
    const readerNonceResp = await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    expect(readerNonceResp.ok()).toBe(true);
    const readerNonce = await readerNonceResp.text();

    // 1. Sidebar tree shows only readable documents and omits all private/draft admin pages.
    await site.open(readerPage, 'home');
    const sidebar = readerPage.locator('#wm-sidebar');
    await expect(sidebar).toContainText('Public 561 Overview');
    await expect(sidebar).toContainText('Internal 561 Update');
    await expect(sidebar).toContainText('Shared 561 Private Note');
    await expect(sidebar).not.toContainText('Vault Secret 561-1');

    // 2. Search returns public, internal, and shared pages + public comment, never private docs/comments.
    await sidebar.locator('[data-wm-action="search"]').click();
    const modal = readerPage.getByRole('dialog', { name: 'Search workspace' });
    const results = modal.getByRole('menu', { name: 'Results and actions' });
    await modal.getByRole('searchbox', { name: 'Search' }).fill('token561readable');
    await expect(results).toContainText('Public 561 Overview');
    await expect(results).toContainText('Internal 561 Update');
    await expect(results).toContainText('Shared 561 Private Note');
    await expect(results).not.toContainText('Vault Secret 561');

    await modal.getByRole('searchbox', { name: 'Search' }).fill('comment561readable');
    await expect(results).toContainText('Visible comment561readable discussion.');

    await modal.getByRole('searchbox', { name: 'Search' }).fill('secret561');
    await expect(modal).toContainText('No matching results');
    await expect(results).not.toContainText('Vault Secret 561');
    await expect(results).not.toContainText('Hidden secret561comment');
    await readerPage.keyboard.press('Escape');

    // 3. Wiki home displays public guide and directly shared leaf without exposing private folder.
    await site.open(readerPage, `read/${wikiHomeId}`);
    const content = readerPage.locator('#wm-content');
    await expect(content).toContainText('Wiki 561 Public Guide');
    await expect(content).toContainText('Wiki 561 Shared Leaf');
    await expect(content).not.toContainText('Wiki 561 Private Folder');

    // 4. Inbox surfaces only readable follow-ups and excludes private admin pages.
    await site.open(readerPage, 'inbox');
    await expect(content).toContainText('Public 561 Overview');
    await expect(content).not.toContainText('Vault Secret 561');

    // 5. Direct REST permission boundaries: capture/matches returns readable match, guests and capture deny 403, invalid date returns 400.
    const matchesResp = await readerPage.request.post('/?rest_route=/wp-mem/v1/capture/matches', {
        headers: { 'X-WP-Nonce': readerNonce },
        data: { kind: 'note', title: 'Shared 561 Private Note' },
    });
    expect(matchesResp.status()).toBe(200);
    const matchesData = await matchesResp.json();
    expect(matchesData.matches.map((m) => m.id)).toContain(sharedId);
    expect(matchesData.matches.some((m) => String(m.title).includes('Vault Secret'))).toBe(false);

    const guestsDenied = await readerPage.request.get('/?rest_route=/wp-mem/v1/guests', {
        headers: { 'X-WP-Nonce': readerNonce },
    });
    expect(guestsDenied.status()).toBe(403);

    const badDateResp = await readerPage.request.get('/?rest_route=/wp-mem/v1/search&from=2026-06-10&to=2026-06-01', {
        headers: { 'X-WP-Nonce': readerNonce },
    });
    expect(badDateResp.status()).toBe(400);
});


test('#37 opens the command palette from the keyboard, jumps to a page by title, and closes the palette', async ({
    page,
    site,
}) => {
    const handbookId = await site.createPage('Team Handbook', '<p>Handbook guide.</p>');
    await site.createPage('Unfinished proposal', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->', { status: 'draft' });

    await site.open(page, 'home');
    await page.locator('#wm-content h1').click();
    await page.keyboard.press('ControlOrMeta+k');

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    const input = dialog.locator('input[type="search"], input[role="combobox"], input[type="text"]').first();
    await expect(input).toBeFocused();

    await input.fill('Unfinished proposal');
    await expect(dialog).toContainText('Unfinished proposal · Empty draft · Not shared');
    await input.fill('handbook');
    await expect(dialog).toContainText('Team Handbook');
    await input.press('Enter');

    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${handbookId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Team Handbook');
});

test('#37 steps through matching pages with ArrowDown and cancels with Escape leaving current page active', async ({
    site,
}) => {
    const planId = await site.createPage('Q2 Launch Plan', '<p>Launch plan.</p>', {
        date: '2026-05-01T10:00:00',
    });
    const retroId = await site.createPage('Q2 Launch Retrospective', '<p>Retro notes.</p>', {
        date: '2026-05-02T10:00:00',
    });
    await site.createPage('Q2 Launch Budget', '<p>Restricted budget.</p>', { status: 'private' });

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');
    await readerPage.locator('#wm-content h1').click();
    await readerPage.keyboard.press('ControlOrMeta+k');

    const dialog = readerPage.getByRole('dialog');
    await expect(dialog).toBeVisible();
    const input = dialog.locator('input[type="search"], input[role="combobox"], input[type="text"]').first();
    await input.fill('q2 launch');

    await expect(dialog).toContainText('Q2 Launch Retrospective');
    await expect(dialog).toContainText('Q2 Launch Plan');
    await expect(dialog).not.toContainText('Q2 Launch Budget');

    await input.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(readerPage).toHaveURL(/#\/home$/);

    await readerPage.locator('#wm-content h1').click();
    await readerPage.keyboard.press('ControlOrMeta+k');
    await expect(dialog).toBeVisible();
    const reopenInput = dialog.locator('input[type="search"], input[role="combobox"], input[type="text"]').first();
    await reopenInput.fill('q2 launch');
    await expect(dialog).toContainText('Q2 Launch Retrospective');
    await expect(dialog).toContainText('Q2 Launch Plan');

    // Core Command Palette highlights the first match by default; step down once to the second match.
    await reopenInput.press('ArrowDown');
    await readerPage.keyboard.press('Enter');

    await expect(dialog).toHaveCount(0);
    await expect(readerPage).toHaveURL(new RegExp(`#/read/(${planId}|${retroId})$`));
    await expect(readerPage.locator('#wm-content h1')).toHaveText('Q2 Launch Plan');
});


test('#493 root picker marks only empty page drafts and keeps them selectable (#38)', async ({ page, site }) => {
    const empty = await site.createPage('Outline', '<p> </p>', { status: 'draft' });
    const full = await site.createPage('Handbook', '<p>Notes</p>', { status: 'draft' });
    const published = await site.createPage('Current guide', '');
    await site.open(page, 'wiki');
    const picker = page.getByLabel('Wiki root page', { exact: true });
    await expect(picker.locator(`option[value="${empty}"]`)).toHaveText('Outline — Empty draft');
    await expect(picker.locator(`option[value="${full}"]`)).toHaveText('Handbook');
    await expect(picker.locator(`option[value="${published}"]`)).toHaveText('Current guide');
    await picker.selectOption(String(empty));
    await expect(picker).toHaveValue(String(empty));
    await site.post('/wp/v2/pages/' + empty, { content: '<p>First entry</p>' });
    await page.reload();
    await expect(picker.locator(`option[value="${empty}"]`)).toHaveText('Outline');
});

test('#493 the wiki picker does not reveal empty drafts to a reader (#38)', async ({ site }) => {
    await site.createPage('Outline', '', { status: 'draft' });
    const reader = await site.login('reader');
    await site.open(reader, 'wiki');
    await expect(reader.locator('#wm-content')).toContainText(/wiki/i);
    await expect(reader.getByLabel('Wiki root page', { exact: true })).toHaveCount(0);
    await expect(reader.locator('body')).not.toContainText('Outline');
});

for (const name of ['All pages', 'Pages I own']) {
    test('#497 inventory search preserves word boundaries across refresh and Back in ' + name + ' (#38)', async ({ page, site }) => {
        const root = await site.createPage('Handbook');
        await site.createPage('Alpine Report', '', { parent: root });
        const report = await site.createPage('Zebra Report', '', { parent: root });
        await site.createPage('Zebra Schedule', '', { parent: root });
        await site.post('/wp-mem/v1/wiki/root', { root_page_id: root });
        await page.clock.install();
        await site.open(page, 'wiki');
        const tab = page.getByRole('tab', { name, exact: true });
        await tab.click();
        const list = page.locator('[data-wp-mem-wiki-inventory]');
        const count = page.locator('[data-wp-mem-wiki-inventory-count]');
        const search = list.locator('input[type="search"]');
        await expect(list).toContainText('Alpine Report');
        await search.fill('Zebra ');
        await expect(list).not.toContainText('Alpine Report');
        await expect(count).toHaveText('2 pages');
        await expect(list).toContainText('Zebra Report');
        await expect(search).toHaveValue('Zebra ');

        await test.step('Open a visible result before the second word\'s debounced refresh can run.', async () => {
            await page.clock.pauseAt(new Date(Date.now() + 60_000));
            await search.pressSequentially('Report');
            await expect(search).toHaveValue('Zebra Report');
            await expect(count).toHaveText('2 pages');
            await list.locator(`[data-wp-mem-wiki-open="${report}"]`).click();
            await page.clock.resume();
            await expect(page).toHaveURL(new RegExp(`#/read/${report}$`));
            await expect(page.locator('#wm-content h1')).toHaveText('Zebra Report');
            expect(await page.evaluate(() => history.state.wpMemWikiOrigin.search)).toBe('Zebra Report');
            await page.goBack();

            await expect(tab).toHaveAttribute('aria-selected', 'true');
            await expect(search).toHaveValue('Zebra Report');
            await expect(count).toHaveText('1 page');
            await expect(list).toContainText('Zebra Report');
            await expect(list).not.toContainText('Zebra Schedule');
            await search.clear();
            await expect(list).toContainText('Alpine Report');
        });
    });
}

test('#38 configures a wiki root and displays categorized pages by section with paths and counts', async ({
    page,
    site,
}) => {
    const rootId = await site.createPage('Engineering Wiki');
    const guideId = await site.createPage('Deployment Guide', '<p>Deploy steps.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    const policyId = await site.createPage('Security Policy', '<p>Security rules.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    const archId = await site.createPage('Architecture', '<p>Overview.</p>', { parent: rootId });
    const decisionId = await site.createPage('ADR 001 Cache', '<p>Cache choice.</p>', {
        parent: archId,
        meta: { _wp_mem_wiki_category: 'decision' },
    });
    await site.createPage('Scratchpad', '<p>Unrelated notes.</p>', {
        meta: { _wp_mem_wiki_category: 'guide' },
    });

    await page.goto('/wp-admin/edit.php?post_type=page&page=wp-mem-wiki');
    const root = page.locator('[data-wp-mem-wiki-index]');
    await expect(root.locator('h1')).toHaveText('Team Wiki');

    await root.locator('#wp-mem-wiki-root-select').selectOption(String(rootId));
    await root.getByRole('button', { name: 'Save wiki root', exact: true }).click();

    await expect(root.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Wiki root updated.');
    await expect(root.locator('[data-wp-mem-wiki-total]')).toHaveText('3');
    await expect(root.locator('[data-wp-mem-wiki-verified]')).toHaveText('0');
    await expect(root.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('0');

    const guides = root.locator('[data-wp-mem-wiki-section="guides"]');
    const policies = root.locator('[data-wp-mem-wiki-section="policies"]');
    const decisions = root.locator('[data-wp-mem-wiki-section="decisions"]');

    await expect(guides.locator(`[data-wp-mem-wiki-row="${guideId}"]`)).toContainText('Deployment Guide');
    await expect(guides.locator(`[data-wp-mem-wiki-row="${guideId}"]`)).toContainText(
        'Engineering Wiki / Deployment Guide'
    );
    await expect(policies.locator(`[data-wp-mem-wiki-row="${policyId}"]`)).toContainText('Security Policy');
    await expect(decisions.locator(`[data-wp-mem-wiki-row="${decisionId}"]`)).toContainText(
        'Engineering Wiki / Architecture / ADR 001 Cache'
    );
    await expect(guides).not.toContainText('Scratchpad');
    await expect(policies).not.toContainText('Scratchpad');
    await expect(decisions).not.toContainText('Scratchpad');

    await page.reload();
    await expect(root.locator('[data-wp-mem-wiki-total]')).toHaveText('3');
    await expect(guides.locator(`[data-wp-mem-wiki-row="${guideId}"]`)).toBeVisible();
    await expect(decisions.locator(`[data-wp-mem-wiki-row="${decisionId}"]`)).toBeVisible();

    let handbook;
    let notes;
    let unclassified;
    await test.step('Saving a different root without reloading must replace the entire admin index.', async () => {
        handbook = await site.createPage('Design');
        notes = await site.createPage('Design notes', '', { parent: handbook });
        const nested = await site.createPage('Typography', '', { parent: handbook });
        for (const id of [handbook, nested]) {
            await site.post(`/wp-mem/v1/wiki/pages/${id}/home`, { enabled: true });
        }
        await page.reload();
        const selectRoot = async (id) => {
            await root.locator('#wp-mem-wiki-root-select').selectOption(String(id));
            await root.getByRole('button', { name: 'Save wiki root' }).click();
            await expect(root).toHaveAttribute('data-root-page-id', String(id));
        };
        unclassified = root.locator('[data-wp-mem-wiki-section="uncategorized"]');
        const nestedLink = root.locator('[data-wp-mem-wiki-nested-homes] a');
        await selectRoot(handbook);
        await expect(unclassified.locator(`[data-wp-mem-wiki-row="${notes}"]`)).toBeVisible();
        await expect(nestedLink).toHaveText('Typography');
        await site.post(`/wp-mem/v1/wiki/pages/${nested}/home`, { enabled: false });
        await unclassified.locator(`[data-wp-mem-wiki-row="${notes}"] [data-wp-mem-wiki-action="verified"]`).click();
        await expect(root.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
        await expect(nestedLink).toHaveCount(0);
        await selectRoot(rootId);
        await expect(unclassified).toBeHidden();
        await expect(root.locator(`[data-wp-mem-wiki-row="${notes}"]`)).toHaveCount(0);

    });
    await test.step('The site root picker is independent of the displayed wiki. Clearing it', async () => {
        // should display the same fallback as opening the workspace again.
        await site.open(page, 'wiki');
        const homePicker = root.getByLabel('Wiki home', { exact: true });
        const rootPicker = root.getByLabel('Wiki root page', { exact: true });
        await homePicker.selectOption(String(handbook));
        await expect(root).toHaveAttribute('data-root-page-id', String(handbook));
        await expect(rootPicker).toHaveValue(String(rootId));
        await site.open(page, `wiki/${rootId}`);
        await rootPicker.selectOption('0');
        await root.getByRole('button', { name: 'Save wiki root' }).click();
        await expect(root.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Wiki root updated.');
        await expect(root).toHaveAttribute('data-root-page-id', String(handbook));
        await expect(rootPicker).toHaveValue('0');
        await expect(unclassified.locator(`[data-wp-mem-wiki-row="${notes}"]`)).toHaveText(/Design notes/);
        await expect(page).toHaveURL(/#\/wiki$/);
        await reloadWorkspace(page);
        await expect(root).toHaveAttribute('data-root-page-id', String(handbook));
        await expect(rootPicker).toHaveValue('0');

    });
    let supportHomeId;
    let engHomeId;
    let secretHomeId;
    let supportUncatId;
    let supportGuideId;
    let supportPrivateId;
    let engGuideId;
    let wsWiki;
    let homeSelect;
    await test.step('#498 — Per-handbook custom sections, uncategorized pages, removal confirmation,', async () => {
        // independent section assignment preserving review status, and restricted reader boundaries.
        supportHomeId = await site.createPage('Support Handbook', '<p>Support intro.</p>', {
            meta: { _wp_mem_wiki_home: true },
        });
        engHomeId = await site.createPage('Platform Handbook', '<p>Platform intro.</p>', {
            meta: { _wp_mem_wiki_home: true },
        });
        secretHomeId = await site.createPage('Exec Secret Handbook', '<p>Restricted home.</p>', {
            status: 'private',
            meta: { _wp_mem_wiki_home: true },
        });
        supportUncatId = await site.createPage('Login Recovery', '<p>Steps to recover login.</p>', {
            parent: supportHomeId,
        });
        supportGuideId = await site.createPage('Ticket Escalation', '<p>Escalation flow.</p>', {
            parent: supportHomeId,
            meta: { _wp_mem_wiki_category: 'guide' },
        });
        supportPrivateId = await site.createPage('Billing Override', '<p>Private billing runbook.</p>', {
            parent: supportHomeId,
            status: 'private',
        });
        engGuideId = await site.createPage('Deploy Pipeline', '<p>Deploy steps.</p>', {
            parent: engHomeId,
            meta: { _wp_mem_wiki_category: 'guide' },
        });

        await site.post('/wp-mem/v1/wiki/sections', {
            root_page_id: secretHomeId,
            action: 'add',
            label: 'Confidential Board Notes',
        });
        await site.post(`/wp-mem/v1/wiki/pages/${supportGuideId}/review`, {
            status: 'verified',
            note: 'Verified escalation flow',
            root_page_id: supportHomeId,
        });

        await site.open(page, 'wiki');
        wsWiki = page.locator('[data-wp-mem-wiki-index]');
        homeSelect = wsWiki.locator('[data-wp-mem-wiki-home-select]');
        await expect(homeSelect).toBeVisible();
        await homeSelect.selectOption(String(supportHomeId));
        await expect(wsWiki).toHaveAttribute('data-root-page-id', String(supportHomeId));

    });
    await test.step('Uncategorized page is immediately discoverable in the opted-in handbook without choosing a section.', async () => {
        await expect(wsWiki.locator('[data-wp-mem-wiki-section="uncategorized"]')).toContainText('Login Recovery');
        await expect(wsWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('3');

    });
    let secModal;
    await test.step('Open Manage sections modal: reject duplicate, add Troubleshooting & FAQs, rename Guides -> How-Tos.', async () => {
        await wsWiki.locator('[data-wp-mem-wiki-manage-sections]').click();
        secModal = page.locator('[data-wp-mem-wiki-sections-modal]');
        await expect(secModal).toBeVisible();

        const newSecInput = secModal.getByLabel('New section name');
        await newSecInput.fill('Guides');
        await secModal.locator('[data-wp-mem-wiki-add-section-submit]').click();
        await expect(secModal).toContainText('already exists');

        await newSecInput.fill('Troubleshooting');
        await secModal.locator('[data-wp-mem-wiki-add-section-submit]').click();
        await expect(secModal.locator('[data-wp-mem-wiki-section-item="troubleshooting"]')).toContainText('Troubleshooting');

        await newSecInput.fill('FAQs');
        await secModal.locator('[data-wp-mem-wiki-add-section-submit]').click();
        await expect(secModal.locator('[data-wp-mem-wiki-section-item="faqs"]')).toContainText('FAQs');

        await secModal.locator('[data-wp-mem-wiki-rename-section="guides"]').click();
        await secModal.getByLabel('Rename Guides').fill('How-Tos');
        await secModal.locator('[data-wp-mem-wiki-save-rename]').click();
        await expect(secModal.locator('[data-wp-mem-wiki-section-item="guides"]')).toContainText('How-Tos');

        await secModal.getByRole('button', { name: 'Done', exact: true }).click();
        await expect(secModal).toHaveCount(0);

    });
    await test.step('Assign Troubleshooting to unreviewed Login Recovery without marking it reviewed,', async () => {
        // and move verified Ticket Escalation to FAQs while preserving Verified badge + note.
        const uncatRow = wsWiki.locator(`[data-wp-mem-wiki-row="${supportUncatId}"]`);
        await uncatRow.locator('[data-wp-mem-wiki-section-select]').selectOption('troubleshooting');
        await expect(wsWiki.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Page section updated.');
        const triageSection = wsWiki.locator('[data-wp-mem-wiki-section="troubleshooting"]');
        await expect(triageSection.locator(`[data-wp-mem-wiki-row="${supportUncatId}"]`)).toContainText('Login Recovery');
        await expect(
            triageSection.locator(`[data-wp-mem-wiki-row="${supportUncatId}"] [data-wp-mem-wiki-status-badge]`)
        ).toHaveText('Unreviewed');

        await wsWiki.locator(`[data-wp-mem-wiki-row="${supportGuideId}"] [data-wp-mem-wiki-section-select]`).selectOption('faqs');
        await wsWiki.locator(`[data-wp-mem-wiki-row="${supportPrivateId}"] [data-wp-mem-wiki-section-select]`).selectOption('faqs');
        const faqsSection = wsWiki.locator('[data-wp-mem-wiki-section="faqs"]');
        const movedGuideRow = faqsSection.locator(`[data-wp-mem-wiki-row="${supportGuideId}"]`);
        await expect(movedGuideRow.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(movedGuideRow).toContainText('Verified escalation flow');

    });
    await test.step('Dynamic section filter narrows visible cards without mutating data.', async () => {
        const sectionFilter = wsWiki.locator('[data-wp-mem-wiki-section-filter]');
        await sectionFilter.selectOption('faqs');
        await expect(wsWiki.locator('[data-wp-mem-wiki-section="faqs"]')).toBeVisible();
        await expect(wsWiki.locator('[data-wp-mem-wiki-section="troubleshooting"]')).toHaveCount(0);
        await sectionFilter.selectOption('all');

    });
    await test.step('Switch to Platform Handbook and confirm its sections remain default Guides/Policies/Decisions unchanged.', async () => {
        await homeSelect.selectOption(String(engHomeId));
        await expect(wsWiki).toHaveAttribute('data-root-page-id', String(engHomeId));
        await expect(wsWiki.locator('[data-wp-mem-wiki-section="guides"] h2')).toHaveText('Guides');
        await expect(wsWiki.locator('[data-wp-mem-wiki-section="troubleshooting"]')).toHaveCount(0);
        await expect(wsWiki.locator(`[data-wp-mem-wiki-row="${engGuideId}"]`)).toContainText('Deploy Pipeline');

    });
    await test.step('Switch back to Support Handbook and remove Troubleshooting after checking the confirmation explanation.', async () => {
        await homeSelect.selectOption(String(supportHomeId));
        await wsWiki.locator('[data-wp-mem-wiki-manage-sections]').click();
        await secModal.locator('[data-wp-mem-wiki-remove-section="troubleshooting"]').click();
        const confirmBox = secModal.locator('[data-wp-mem-wiki-remove-confirm]');
        await expect(confirmBox).toContainText('1 visible page is currently assigned to “Troubleshooting”');
        await expect(confirmBox).toContainText('will not delete, move, or unpublish');
        await expect(confirmBox).toContainText('Other handbooks will not be changed');
        await confirmBox.locator('[data-wp-mem-wiki-confirm-remove]').click();
        await secModal.getByRole('button', { name: 'Done', exact: true }).click();

        await expect(wsWiki.locator('[data-wp-mem-wiki-section="troubleshooting"]')).toHaveCount(0);
        await expect(
            wsWiki.locator(`[data-wp-mem-wiki-section="uncategorized"] [data-wp-mem-wiki-row="${supportUncatId}"]`)
        ).toContainText('Login Recovery');

    });
    let readerPage;
    let readerWiki;
    await test.step('Restricted reader cannot see Exec Secret Handbook, its custom section name, private FAQs page,', async () => {
        // or any section management/assignment controls, and is denied writes via REST & Abilities REST.
        readerPage = await site.login('reader');
        await site.open(readerPage, 'wiki');
        readerWiki = readerPage.locator('[data-wp-mem-wiki-index]');
        const readerHomeSelect = readerWiki.locator('[data-wp-mem-wiki-home-select]');
        await expect(readerHomeSelect.locator(`option[value="${supportHomeId}"]`)).toHaveCount(1);
        await expect(readerHomeSelect.locator(`option[value="${secretHomeId}"]`)).toHaveCount(0);

        await readerHomeSelect.selectOption(String(supportHomeId));
        await expect(readerWiki).toHaveAttribute('data-root-page-id', String(supportHomeId));
        await expect(readerWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('2');
        await expect(readerWiki.locator('[data-wp-mem-wiki-section="faqs"]')).toContainText('Ticket Escalation');
        await expect(readerWiki).not.toContainText('Billing Override');
        await expect(readerWiki).not.toContainText('Confidential Board Notes');
        await expect(readerWiki.locator('[data-wp-mem-wiki-manage-sections]')).toHaveCount(0);
        await expect(readerWiki.locator('[data-wp-mem-wiki-section-select]')).toHaveCount(0);

        const readerNonce = await (await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const deniedSecWrite = await readerPage.request.post('/', {
            params: { rest_route: '/wp-mem/v1/wiki/sections' },
            headers: { 'X-WP-Nonce': readerNonce },
            data: { root_page_id: supportHomeId, action: 'add', label: 'Reader Group' },
        });
        expect(deniedSecWrite.status()).toBe(403);
        const deniedPageSecWrite = await readerPage.request.post('/', {
            params: { rest_route: `/wp-mem/v1/wiki/pages/${supportUncatId}/section` },
            headers: { 'X-WP-Nonce': readerNonce },
            data: { section: 'faqs' },
        });
        expect(deniedPageSecWrite.status()).toBe(403);
    });
});

test('#38 updates wiki review status, reviewer metadata, and notes across Team Wiki and page editor', async ({
    page,
    site,
    server,
}) => {
    const rootId = await site.createPage('Engineering Wiki');
    const guideId = await site.createPage('Deployment Guide', '<p>Deploy steps.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: rootId });

    await page.goto('/wp-admin/edit.php?post_type=page&page=wp-mem-wiki');
    const root = page.locator('[data-wp-mem-wiki-index]');
    const row = root.locator(`[data-wp-mem-wiki-row="${guideId}"]`);
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Unreviewed');

    await row.locator('input[name="note"]').fill('Checked for Q2 release');
    await row.getByRole('button', { name: 'Mark verified', exact: true }).click();

    await expect(root.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Review status updated.');
    await expect(root.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await expect(row).toContainText('Checked for Q2 release');
    await expect(row).toContainText('admin · ');

    await page.reload();
    await expect(root.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await expect(row).toContainText('Checked for Q2 release');

    await test.step('Classic section changes recover from errors and work without JavaScript (#498)', () =>
        checkClassicIndexSections(page, site, guideId, rootId));

    await row.locator('input[name="note"]').fill('Update rollback steps');
    await row.getByRole('button', { name: 'Needs review', exact: true }).click();
    await expect(root.locator('[data-wp-mem-wiki-verified]')).toHaveText('0');
    await expect(root.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');

    await site.editor(page, guideId);
    const metaBox = page.locator('[data-wp-mem-wiki-metabox]');
    await expect(metaBox).toBeVisible();
    await expect(metaBox.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(metaBox.locator('#wp-mem-wiki-review-note')).toHaveValue('Update rollback steps');
    await expect(metaBox.locator('[data-wp-mem-wiki-review-meta]')).toContainText('Last reviewed by admin on');
    await test.step('Page moves respect the destination handbook in both editors (#498)', () =>
        checkSectionMoves(page, site, server));
});

test('#38 excludes restricted wiki pages and hides review controls for read-only users', async ({ page, site, server }) => {
    const rootId = await site.createPage('Team Wiki');
    const securityId = await site.createPage('Security Policy', '<p>Public security rules.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    const compId = await site.createPage('Compensation Policy', '<p>Private compensation bands.</p>', {
        parent: rootId,
        status: 'private',
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: rootId });
    await site.post(`/wp-mem/v1/wiki/pages/${securityId}/review`, {
        status: 'needs_review',
        note: 'Refresh MFA guidance',
    });
    await site.post(`/wp-mem/v1/wiki/pages/${compId}/review`, {
        status: 'verified',
        note: 'HR approved',
    });

    await page.goto('/wp-admin/edit.php?post_type=page&page=wp-mem-wiki');
    const adminRoot = page.locator('[data-wp-mem-wiki-index]');
    await expect(adminRoot.locator('[data-wp-mem-wiki-total]')).toHaveText('2');
    await expect(adminRoot.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
    await expect(adminRoot.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');

    const readerPage = await site.login('reader');
    await readerPage.goto('/wp-admin/edit.php?post_type=page&page=wp-mem-wiki');
    const readerRoot = readerPage.locator('[data-wp-mem-wiki-index]');

    await expect(readerRoot.locator('[data-wp-mem-wiki-root-form]')).toHaveCount(0);
    await expect(readerRoot.locator('[data-wp-mem-wiki-total]')).toHaveText('1');
    await expect(readerRoot.locator('[data-wp-mem-wiki-verified]')).toHaveText('0');
    await expect(readerRoot.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');

    const securityRow = readerRoot.locator(`[data-wp-mem-wiki-row="${securityId}"]`);
    await expect(securityRow).toContainText('Security Policy');
    await expect(securityRow.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(securityRow).toContainText('Read only');
    await expect(securityRow.locator('[data-wp-mem-wiki-action]')).toHaveCount(0);
    await expect(securityRow.locator('[data-wp-mem-wiki-section-select]')).toHaveCount(0);
    await expect(readerRoot).not.toContainText('Compensation Policy');
    await test.step('A draft author can save and review without seeing or clearing a private section (#498)', () =>
        checkPrivateSectionSave(site, server));
});

test('#38 surfaces Team Wiki and document review badges in the workspace with labeled notes and keyboard focus recovery', async ({
    page,
    site,
    server,
}) => {
    const rootId = await site.createPage('Engineering Wiki');
    const guideId = await site.createPage('Deployment Guide', '<p>Deploy checklist.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: rootId });

    await site.open(page, 'home');
    const wikiShortcut = page.locator('#wm-sidebar [data-wm-action="wiki"]');
    await wikiShortcut.focus();
    let delayedTree;
    let favorite;
    let guideRow;
    await test.step('Hold the real server snapshot until the user has expanded and pinned a page.', async () => {
        await site.createPage('New since opening Home');
        delayedTree = await holdNextTreeResponse(page);
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/#\/wiki$/);
        const wikiView = page.locator('[data-wp-mem-wiki-index]');
        await expect(wikiView.getByRole('heading', { name: 'Team Wiki', level: 1 })).toBeVisible();
        await expect(wikiShortcut).toBeFocused();
        await delayedTree.captured;
        favorite = sidebarPanel(page, 'Favorites').locator(`[data-wm-action="read-${guideId}"]`);
        try {
            await page.getByRole('button', { name: 'Expand Engineering Wiki' }).click();
            await page.getByRole('button', { name: 'Add to favorites — Deployment Guide' }).click();
            await expect(favorite).toBeVisible();
        } finally {
            delayedTree.release();
        }
        // The new page proves the delayed response was applied before checking the newer changes.
        await expect(treeRow(page, 'New since opening Home')).toBeVisible();
        await expect(favorite).toBeVisible();
        await expect(treeRow(page, 'Deployment Guide')).toBeVisible();

        guideRow = wikiView.locator(`[data-wp-mem-wiki-row="${guideId}"]`);
        const noteInput = guideRow.getByLabel(/Review note for Deployment Guide/);
        await expect(noteInput).toBeVisible();
        await noteInput.fill('Verified for Q3');

        const verifyBtn = guideRow.locator('[data-wp-mem-wiki-action="verified"]');
        await verifyBtn.focus();
        await verifyBtn.press('Enter');
        await expect(guideRow.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(wikiView.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
        await expect(verifyBtn).toBeFocused();

    });
    await test.step('Open the guide in the workspace reader and verify document review badge + keyboard review update.', async () => {
        await guideRow.getByRole('button', { name: 'Deployment Guide', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`#/read/${guideId}$`));
        const docWiki = page.locator('[data-wp-mem-doc-wiki]');
        await expect(docWiki).toBeVisible();
        await expect(docWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(docWiki).toContainText('Verified for Q3');
        await expect(docWiki.getByRole('button', { name: 'Team Wiki', exact: true })).toBeVisible();

        const docNoteInput = docWiki.getByLabel(/Review note for Deployment Guide/);
        await docNoteInput.fill('Needs rollback check');
        const docNeedsReviewBtn = docWiki.locator('[data-wp-mem-wiki-action="needs_review"]');
        await docNeedsReviewBtn.focus();
        await docNeedsReviewBtn.press('Enter');
        await expect(docWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
        await expect(docNeedsReviewBtn).toBeFocused();

    });
    await test.step('Also verify persistent label and keyboard focus recovery on the wp-admin Team Wiki screen.', async () => {
        await page.goto('/wp-admin/edit.php?post_type=page&page=wp-mem-wiki');
        const adminRow = page.locator(`[data-wp-mem-wiki-row="${guideId}"]`);
        await expect(adminRow.locator(`label[for="wp-mem-wiki-note-${guideId}"]`)).toBeVisible();
        const adminNote = adminRow.getByRole('textbox', { name: 'Review note for Deployment Guide' });
        await expect(adminNote).toBeVisible();
        await adminNote.fill('Re-verified in admin');
        const adminVerifyBtn = adminRow.locator('[data-wp-mem-wiki-action="verified"]');
        await adminVerifyBtn.focus();
        await adminVerifyBtn.press('Enter');
        await expect(adminRow.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(adminVerifyBtn).toBeFocused();

    });
    let altRootId;
    let runbookId;
    let privateRootId;
    let lockedRootId;
    let restCall;
    await test.step('#415 — Split page creation from edit_pages across two separate WordPress role fixtures:', async () => {
        // Save wiki root follows canEditPages (edit_pages), not canCreate, and inaccessible roots stay excluded.
        altRootId = await site.createPage('Product Wiki');
        runbookId = await site.createPage('Release Runbook', '<p>Release steps.</p>', {
            parent: altRootId,
            meta: { _wp_mem_wiki_category: 'guide' },
        });
        privateRootId = await site.createPage('Private Exec Wiki', '<p>Restricted root.</p>', {
            status: 'private',
        });
        lockedRootId = await site.createPage('Locked Team Wiki', '<p>Password root.</p>', {
            password: 'wiki-root-secret',
        });

        server.splitPageCreateCapability();
        const seedRolesScript = `
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            $_SERVER['SERVER_PORT'] = 80;
            $_SERVER['REQUEST_URI'] = '/';
            require 'wordpress/wp-load.php';
            $pass = getenv('WP_MEM_E2E_PASSWORD');
            $admin_role = get_role('administrator');
            if ($admin_role) {
                $admin_role->add_cap('wp_mem_test_create_pages');
            }
            add_role('wiki_editor_no_create', 'Wiki editor (no create)', ['read' => true, 'edit_pages' => true]);
            add_role('wiki_creator_no_edit', 'Wiki creator (no edit)', ['read' => true, 'wp_mem_test_create_pages' => true]);
            foreach ([
                ['wikieditor415', 'wiki_editor_no_create'],
                ['wikicreator415', 'wiki_creator_no_edit'],
            ] as [$login, $role]) {
                $id = wp_insert_user([
                    'user_login' => $login,
                    'user_email' => $login . '@example.test',
                    'user_pass'  => $pass,
                    'role'       => $role,
                ]);
                if (is_wp_error($id)) {
                    fwrite(STDERR, $id->get_error_message());
                    exit(1);
                }
            }
        `;
        execFileSync('php', ['-r', seedRolesScript], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
            stdio: 'pipe',
        });

        restCall = async (actorPage, method, restRoute, data = null) => {
            const nonce = await (await actorPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
            const res = await actorPage.request.fetch('/', {
                method,
                params: { rest_route: restRoute },
                headers: { 'X-WP-Nonce': nonce },
                ...(data !== null ? { data } : {}),
            });
            return { status: res.status(), body: await res.json().catch(() => null) };
        };

    });
    let editorOnly;
    await test.step('Editor without creation rights sees Save wiki root, saves a readable root, sees it after reload,', async () => {
        //    and cannot select or write inaccessible roots.
        editorOnly = await site.login('wikieditor415');
        await site.open(editorOnly, 'wiki');
        const editorWiki = editorOnly.locator('[data-wp-mem-wiki-index]');
        await expect(editorWiki.locator('[data-wp-mem-wiki-total]')).toBeVisible();

        const editorCaps = await editorOnly.evaluate(() => ({
            canCreate: window.wpMemConfig.canCreate,
            canEditPages: window.wpMemConfig.canEditPages,
        }));
        expect(editorCaps).toEqual({ canCreate: false, canEditPages: true });

        const editorSaveBtn = editorWiki.getByRole('button', { name: 'Save wiki root', exact: true });
        await expect(editorSaveBtn).toBeVisible();
        const editorSelect = editorWiki.getByLabel('Wiki root page');
        await expect(editorSelect.locator(`option[value="${altRootId}"]`)).toHaveCount(1);
        await expect(editorSelect.locator(`option[value="${privateRootId}"]`)).toHaveCount(0);
        await expect(editorSelect.locator(`option[value="${lockedRootId}"]`)).toHaveCount(0);

        await editorSelect.selectOption(String(altRootId));
        await editorSaveBtn.click();
        await expect(editorWiki.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Wiki root updated.');
        await expect(editorWiki).toHaveAttribute('data-root-page-id', String(altRootId));
        await expect(editorWiki.locator(`[data-wp-mem-wiki-row="${runbookId}"]`)).toContainText('Release Runbook');

        await reloadWorkspace(editorOnly);
        await expect(editorWiki).toHaveAttribute('data-root-page-id', String(altRootId));
        await expect(editorWiki.locator(`[data-wp-mem-wiki-row="${runbookId}"]`)).toContainText('Release Runbook');

        const editorDirectOk = await restCall(editorOnly, 'POST', '/wp-mem/v1/wiki/root', { root_page_id: rootId });
        expect(editorDirectOk.status).toBe(200);
        expect(editorDirectOk.body?.index?.rootPageId).toBe(rootId);

        const editorAbilityOk = await restCall(
            editorOnly,
            'POST',
            '/wp-abilities/v1/abilities/wp-mem/set-wiki-root/run',
            { input: { rootPageId: altRootId } }
        );
        expect(editorAbilityOk.status).toBe(200);
        expect(editorAbilityOk.body?.index?.rootPageId).toBe(altRootId);

        for (const forbiddenRoot of [privateRootId, lockedRootId]) {
            expect(
                (await restCall(editorOnly, 'POST', '/wp-mem/v1/wiki/root', { root_page_id: forbiddenRoot })).status
            ).toBe(403);
            expect(
                (
                    await restCall(editorOnly, 'POST', '/wp-abilities/v1/abilities/wp-mem/set-wiki-root/run', {
                        input: { rootPageId: forbiddenRoot },
                    })
                ).status
            ).toBe(403);
        }
        const editorIndexAfterDenied = await restCall(
            editorOnly,
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run'
        );
        expect(editorIndexAfterDenied.status).toBe(200);
        expect(editorIndexAfterDenied.body?.rootPageId).toBe(altRootId);

    });
    let creatorOnly;
    await test.step('Creator without edit_pages never sees Save wiki root and is denied on both REST paths,', async () => {
        //    leaving the persisted root intact.
        creatorOnly = await site.login('wikicreator415');
        await site.open(creatorOnly, 'wiki');
        const creatorWiki = creatorOnly.locator('[data-wp-mem-wiki-index]');
        await expect(creatorWiki.locator('[data-wp-mem-wiki-total]')).toBeVisible();

        const creatorCaps = await creatorOnly.evaluate(() => ({
            canCreate: window.wpMemConfig.canCreate,
            canEditPages: window.wpMemConfig.canEditPages,
        }));
        expect(creatorCaps).toEqual({ canCreate: true, canEditPages: false });

        await expect(creatorWiki.locator('[data-wp-mem-wiki-root-form]')).toHaveCount(0);
        await expect(creatorWiki.getByRole('button', { name: 'Save wiki root', exact: true })).toHaveCount(0);
        await expect(creatorWiki).toHaveAttribute('data-root-page-id', String(altRootId));
        await expect(creatorWiki.locator(`[data-wp-mem-wiki-row="${runbookId}"]`)).toContainText('Release Runbook');

        for (const attemptRoot of [rootId, 0, privateRootId]) {
            expect(
                (await restCall(creatorOnly, 'POST', '/wp-mem/v1/wiki/root', { root_page_id: attemptRoot })).status
            ).toBe(403);
            expect(
                (
                    await restCall(creatorOnly, 'POST', '/wp-abilities/v1/abilities/wp-mem/set-wiki-root/run', {
                        input: { rootPageId: attemptRoot },
                    })
                ).status
            ).toBe(403);
        }
        const creatorDirectIndex = await restCall(creatorOnly, 'GET', '/wp-mem/v1/wiki/index');
        expect(creatorDirectIndex.status).toBe(200);
        expect(creatorDirectIndex.body?.rootPageId).toBe(altRootId);
        const creatorAbilityIndex = await restCall(
            creatorOnly,
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run'
        );
        expect(creatorAbilityIndex.status).toBe(200);
        expect(creatorAbilityIndex.body?.rootPageId).toBe(altRootId);

    });
    await test.step('When admin configures an inaccessible private root, both split roles see it excluded across UI and REST.', async () => {
        await site.post('/wp-mem/v1/wiki/root', { root_page_id: privateRootId });
        for (const [actorPage, expectSaveControl] of [
            [editorOnly, true],
            [creatorOnly, false],
        ]) {
            await site.open(actorPage, 'wiki');
            const view = actorPage.locator('[data-wp-mem-wiki-index]');
            await expect(view).toHaveAttribute('data-root-page-id', '0');
            await expect(view.locator('[data-wp-mem-wiki-total]')).toHaveText('0');
            await expect(view).not.toContainText('Private Exec Wiki');
            await expect(view.getByRole('button', { name: 'Save wiki root', exact: true })).toHaveCount(
                expectSaveControl ? 1 : 0
            );
            const directIdx = await restCall(actorPage, 'GET', '/wp-mem/v1/wiki/index');
            expect(directIdx.status).toBe(200);
            expect(directIdx.body?.rootPageId).toBe(0);
            expect(directIdx.body?.rootTitle).toBeNull();
            const abilityIdx = await restCall(
                actorPage,
                'GET',
                '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run'
            );
            expect(abilityIdx.status).toBe(200);
            expect(abilityIdx.body?.rootPageId).toBe(0);
            expect(abilityIdx.body?.rootTitle).toBeNull();
        }
    });
});

test('#38 aligns wiki visibility and offers search without changing an inaccessible root, including the multi-account inventory and multi-home workflows (#437)', async ({
    page,
    site,
    server,
}) => {
    test.slow();
    const rootId = await site.createPage('Team Wiki');
    const securityId = await site.createPage('Security Policy', '<p>Public security rules.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    const compId = await site.createPage('Compensation Policy', '<p>Private compensation bands.</p>', {
        parent: rootId,
        status: 'private',
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    await site.createPage('Secret Runbook', '<p>Password locked runbook.</p>', {
        parent: rootId,
        password: 'wiki-secret-pass',
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: rootId });
    await site.post(`/wp-mem/v1/wiki/pages/${securityId}/review`, { status: 'needs_review', note: 'Refresh MFA' });
    await site.post(`/wp-mem/v1/wiki/pages/${compId}/review`, { status: 'verified', note: 'Approved' });

    const users = await site.api('GET', '/wp/v2/users?search=reader&context=edit');
    const readerUser = users.find((u) => u.slug === 'reader' || u.username === 'reader');
    expect(readerUser).toBeTruthy();

    const restAsReader = async (readerPage, route, method = 'GET', data = null, query = '') =>
        readerPage.evaluate(
            async ({ apiRoute, apiMethod, apiData, apiQuery }) => {
                const nonce = window.wpMemConfig?.nonce || window.wpApiSettings?.nonce || '';
                const headers = nonce ? { 'X-WP-Nonce': nonce } : {};
                const init = { method: apiMethod, credentials: 'same-origin', headers };
                if (apiData !== null) {
                    headers['Content-Type'] = 'application/json';
                    init.body = JSON.stringify(apiData);
                }
                const suffix = apiQuery ? '&' + apiQuery : '';
                const res = await fetch('/index.php?rest_route=' + encodeURIComponent(apiRoute) + suffix, init);
                return { status: res.status, body: await res.json().catch(() => null) };
            },
            { apiRoute: route, apiMethod: method, apiData: data, apiQuery: query }
        );

    await site.open(page, 'wiki');
    await expect(page.locator('[data-wp-mem-wiki-total]')).toHaveText('3');
    await expect(page.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
    await expect(page.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');

    let readerPage;
    let readerWiki;
    let grantRes;
    let grantId;
    await test.step('Before grant: reader sees only Security Policy; Compensation Policy and password-protected Secret Runbook are hidden.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, 'wiki');
        readerWiki = readerPage.locator('[data-wp-mem-wiki-index]');
        await expect(readerWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('1');
        await expect(readerWiki.locator('[data-wp-mem-wiki-verified]')).toHaveText('0');
        await expect(readerWiki.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');
        await expect(readerWiki).toContainText('Security Policy');
        await expect(readerWiki).not.toContainText('Compensation Policy');
        await expect(readerWiki).not.toContainText('Secret Runbook');
        await expect(readerWiki.getByRole('button', { name: 'Search workspace' })).toHaveCount(0);

        const deniedWrite = await restAsReader(readerPage, `/wp-mem/v1/wiki/pages/${securityId}/review`, 'POST', {
            status: 'verified',
        });
        expect(deniedWrite.status).toBe(403);

        grantRes = await site.post(`/wp-mem/v1/sharing/pages/${compId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });
        grantId = (grantRes.grants || []).find((g) => g.userId === readerUser.id)?.id;
        expect(grantId).toBeTruthy();

        await site.open(readerPage, 'wiki');
        await expect(readerWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('2');
        await expect(readerWiki.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
        await expect(readerWiki.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');
        await expect(readerWiki).toContainText('Compensation Policy');
        await expect(readerWiki).not.toContainText('Secret Runbook');

        const grantedRest = await restAsReader(readerPage, '/wp-mem/v1/wiki/index');
        expect(grantedRest.status).toBe(200);
        expect(grantedRest.body.totalPages).toBe(2);
        expect(grantedRest.body.countsByStatus).toEqual({ verified: 1, needs_review: 1 });

        await site.open(readerPage, `read/${compId}`);
        const grantedBadge = readerPage.locator('[data-wp-mem-doc-wiki]');
        await expect(grantedBadge.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(grantedBadge.locator('[data-wp-mem-wiki-action]')).toHaveCount(0);

        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${compId}/grants/${grantId}`);
        await site.open(readerPage, 'wiki');
        await expect(readerWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('1');
        await expect(readerWiki.locator('[data-wp-mem-wiki-verified]')).toHaveText('0');
        await expect(readerWiki).not.toContainText('Compensation Policy');

    });
    let search;
    let searchBox;
    await test.step('Password-protected wiki root hides rootPageId, title, and child entries from reader.', async () => {
        const lockedRootId = await site.createPage('Locked Wiki Root', '<p>Protected root.</p>', {
            password: 'root-secret-pass',
        });
        await site.createPage('Child Under Locked Root', '<p>Child guide.</p>', {
            parent: lockedRootId,
            meta: { _wp_mem_wiki_category: 'guide' },
        });
        await site.post('/wp-mem/v1/wiki/root', { root_page_id: lockedRootId });

        await site.open(readerPage, 'wiki');
        await expect(readerWiki.locator('[data-wp-mem-wiki-total]')).toHaveText('0');
        await expect(readerWiki).not.toContainText('Locked Wiki Root');
        await expect(readerWiki).not.toContainText('Child Under Locked Root');
        const lockedRest = await restAsReader(readerPage, '/wp-mem/v1/wiki/index');
        expect(lockedRest.status).toBe(200);
        expect(lockedRest.body.configuredRootPageId).toBe(0);
        expect(lockedRest.body.rootPageId).toBe(0);
        expect(lockedRest.body.rootTitle).toBeNull();
        expect(lockedRest.body.totalPages).toBe(0);
        await readerWiki.getByRole('button', { name: 'Search workspace' }).click();
        search = readerPage.getByRole('dialog', { name: 'Search workspace' });
        searchBox = search.getByRole('searchbox');
        const searchMenu = search.getByRole('menu', { name: 'Results and actions' });
        await searchBox.fill('unmatched457locked');
        await expect(searchMenu).toContainText('No matching results.');
        await expect(searchMenu).toContainText('Team Wiki is unavailable');
        await expect(searchMenu.getByRole('menuitem', { name: 'Browse Team Wiki' })).toHaveCount(0);
        await searchBox.fill('Policy');
        await expect(search.getByRole('menuitem', { name: /Security Policy/ })).toBeVisible();
        await expect(search).not.toContainText('Compensation Policy');
        await search.getByRole('menuitem', { name: /Security Policy/ }).click();
        await expect(readerPage.locator('article h1')).toHaveText('Security Policy');
        expect((await site.api('GET', '/wp-mem/v1/wiki/index')).rootPageId).toBe(lockedRootId);

        await test.step('Browse and review a wiki inventory as its owners and a reader (#497)', () =>
            runWikiInventoryScenario({ page, site, server, readerUser, readerPage, readerWiki, restAsReader, reloadWorkspace }));

    });
    await test.step('#492 — Reversible independent wiki homes, moves, undo, locked home isolation, revoked grants, and shortcode compatibility.', async () => {
        await runWikiHomesScenario({ page, site, readerPage, readerUser, restAsReader });
    });
});


test('#39 opens Workspace help from sidebar and keyboard, filters topics, and matches real controls', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');

    await page.locator('#wm-sidebar [data-wm-action="help"]').click();
    const modal = page.getByRole('dialog', { name: 'Workspace help' });
    await expect(modal).toBeVisible();
    const { version } = await site.api('GET', '/wp/v2/plugins/wp-mem/wp-mem');
    const footer = modal.locator('footer');
    await expect(footer).toHaveText(`wp-mem ${version}`);
    await expect(footer).toBeInViewport();

    for (const topic of [
        /^Editing pages\b/,
        'Search and filters',
        'Quick capture and Inbox',
        'Sharing and discussions',
        'Imports, exports, and recovery',
        'Keyboard shortcuts',
    ]) {
        await expect(modal.getByRole('button', { name: topic, exact: true })).toBeVisible();
    }

    await modal.getByRole('button', { name: /^Editing pages\b/ }).click();
    await expect(modal).toContainText(/New page .*block editor/);
    await expect(page.locator('#wm-sidebar [data-wm-action="new"]')).toBeVisible();

    const filterInput = modal.getByRole('searchbox', { name: 'Filter help' });
    await filterInput.fill('import');
    await expect(modal.getByRole('button', { name: 'Imports, exports, and recovery', exact: true })).toBeVisible();
    await expect(modal.getByRole('button', { name: /^Editing pages\b/ })).toHaveCount(0);
    const importPanelToggle = modal.getByRole('button', { name: 'Imports, exports, and recovery', exact: true });
    if ((await importPanelToggle.getAttribute('aria-expanded')) !== 'true') {
        await importPanelToggle.click();
    }
    await expect(modal).toContainText('Trash next to Help at the bottom of the sidebar');
    await expect(modal).toContainText('WordPress logo next to the profile icon');

    await filterInput.fill('billing');
    await expect(modal.locator('.components-panel__body')).toHaveCount(0);
    await expect(footer).toHaveText(`wp-mem ${version}`);

    await filterInput.press('Escape');
    await expect(modal).toHaveCount(0);

    await page.locator('#wm-content h1').click();
    await page.keyboard.press('?');
    await expect(modal).toBeVisible();
    await expect(footer).toHaveText(`wp-mem ${version}`);
    await modal.getByRole('button', { name: 'Keyboard shortcuts', exact: true }).click();
    await expect(modal.locator('kbd', { hasText: '?' })).toBeVisible();
    await expect(modal.locator('kbd', { hasText: 'Esc' })).toBeVisible();
});

test('#39 tailors in-product help guidance to read-only permissions for readers', async ({ site }) => {
    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');

    await expect(readerPage.locator('#wm-sidebar [data-wm-action="new"]')).toHaveCount(0);
    await expect(readerPage.locator('#wm-sidebar [data-wm-action="capture"]')).toHaveCount(0);

    await readerPage.locator('#wm-sidebar [data-wm-action="help"]').click();
    const modal = readerPage.getByRole('dialog', { name: 'Workspace help' });
    await expect(modal).toBeVisible();
    const { version } = await site.api('GET', '/wp/v2/plugins/wp-mem/wp-mem');
    await expect(modal.locator('footer')).toHaveText(`wp-mem ${version}`);

    await modal.getByRole('button', { name: /^Editing pages\b/ }).click();
    await expect(modal).toContainText(/read-only access|permission to change an item/);
    await expect(modal).not.toContainText('New page');

    await modal.getByRole('button', { name: 'Quick capture and Inbox', exact: true }).click();
    await expect(modal).toContainText('Quick capture requires page creation permissions.');

    await modal.getByRole('searchbox', { name: 'Filter help' }).fill('shared');
    const sharing = modal.getByRole('button', { name: 'Sharing and discussions' });
    if ((await sharing.getAttribute('aria-expanded')) !== 'true') await sharing.click();
    await expect(modal).toContainText('Ask the page owner');
    await expect(modal).toContainText('ask a site administrator for access');
});

test('#39 aligns help with active page permissions, includes wiki guidance, filters step text, and recovers from empty queries', async ({
    site,
}) => {
    const viewOnlyId = await site.createPage('View Only Policy', '<p>Read-only policy.</p>', {
        status: 'draft',
        comment_status: 'closed',
    });
    const granted = await site.post(`/wp-mem/v1/sharing/pages/${viewOnlyId}/grants`, { user_id: 3, level: 'view' });
    const grantId = granted.grants[0].id;

    let readerPage;
    let readerModal;
    await test.step('Read-only user on a view-only page: Import, Quick capture shortcut, Share, and Discuss are absent in UI and Help.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${viewOnlyId}`);
        await expect(readerPage.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        await expect(readerPage.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        await expect((await openAccountMenu(readerPage)).getByRole('menuitem', { name: 'Import', exact: true })).toHaveCount(0);
        await readerPage.keyboard.press('Escape');

        await readerPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        readerModal = readerPage.getByRole('dialog', { name: 'Workspace help' });
        await readerModal.getByRole('button', { name: 'Editing pages and posts', exact: true }).click();
        await expect(readerModal).toContainText('This page is view-only for your account.');
        await expect(readerModal).not.toContainText('Choose Edit in the page header');
        await expect(readerModal.getByRole('button', { name: 'Exports and recovery', exact: true })).toBeVisible();
        await readerModal.getByRole('button', { name: 'Exports and recovery', exact: true }).click();
        await expect(readerModal).not.toContainText('Choose Import');

        await readerModal.getByRole('button', { name: 'Sharing and discussions', exact: true }).click();
        await expect(readerModal).not.toContainText('open Share or Discuss');
        await expect(readerModal).not.toContainText('use Share');

        await readerModal.getByRole('button', { name: 'Keyboard shortcuts', exact: true }).click();
        await expect(readerModal).not.toContainText('Open Quick capture');

    });
    let readerFilter;
    await test.step('Search for wiki and for a phrase inside a help step, plus unmatched recovery with Clear search.', async () => {
        readerFilter = readerModal.getByRole('searchbox', { name: 'Filter help' });
        await readerFilter.fill('wiki');
        await expect(readerModal).toContainText('1 matching help topic.');
        await expect(readerModal).toContainText('wiki shortcuts are hidden from the sidebar');
        await expect(readerModal).not.toContainText('Open a readable handbook');

        await readerFilter.fill('verification status');
        await expect(readerModal).toContainText('1 matching help topic.');
        await expect(readerModal.getByRole('button', { name: 'Team wiki', exact: true })).toBeVisible();

        await readerFilter.fill('billing');
        await expect(readerModal).toContainText('No help topics match “billing”');
        await readerModal.getByRole('button', { name: 'Clear search', exact: true }).click();
        await expect(readerFilter).toHaveValue('');
        await expect(readerModal.getByRole('button', { name: 'Team wiki', exact: true })).toBeVisible();
        await readerModal.getByRole('button', { name: 'Close' }).click();

        await site.api('PATCH', `/wp-mem/v1/sharing/pages/${viewOnlyId}/grants/${grantId}`, {
            level: 'comment',
            enableComments: true,
        });
        await reloadWorkspace(readerPage);
        await expect(readerPage.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
        await readerPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        await readerModal.getByRole('button', { name: 'Sharing and discussions', exact: true }).click();
        await expect(readerModal).toContainText('Use Discuss in the page header');
        await expect(readerModal).not.toContainText('use Share');

    });
    let editorPage;
    let editorModal;
    await test.step('Editor sees editing, sharing, wiki review, and CSV/Markdown/ZIP import guidance matching visible controls.', async () => {
        editorPage = await site.login('editor');
        await site.open(editorPage, 'home');
        await editorPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        editorModal = editorPage.getByRole('dialog', { name: 'Workspace help' });
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).fill('column type mapping');
        await expect(editorModal).toContainText('1 matching help topic.');
        await expect(editorModal.getByRole('button', { name: 'Imports, exports, and recovery', exact: true })).toBeVisible();
        await expect(editorModal).toContainText('Notion ZIP archives');
    });
});

test('#39 matches editing guidance to database, record, page, post, editor, and read-only screens (#416)', async ({
    page,
    site,
}) => {
    const { database } = await site.post('/wp-mem/v1/databases', {
        title: 'Editorial Queue',
        visibility: 'workspace',
    });
    const { record } = await site.post(`/wp-mem/v1/databases/${database.id}/records`, {
        title: 'Draft Release Checklist',
        visibility: 'workspace',
        fields: { status: 'To do' },
    });
    const pageId = await site.createPage('Team Handbook', '<p>Handbook body.</p>', {
        comment_status: 'closed',
    });
    const post = await site.post('/wp/v2/posts', {
        title: 'Quarterly Update',
        content: '<p>Update body.</p>',
        status: 'publish',
        comment_status: 'closed',
        meta: { _wp_mem_explicit_public: true },
    });

    await test.step('Database owner (admin) sees Share (without Discuss or header Edit), and Help matches both editing and sharing controls.', async () => {
        await site.open(page, `database/${database.id}`);
        await expect(page.getByLabel('Saved view', { exact: true })).toBeVisible();
        await expect(page.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
        await expect(page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toBeVisible();
        await expect(page.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        await page.locator('#wm-sidebar [data-wm-action="help"]').click();
        const adminModal = page.getByRole('dialog', { name: 'Workspace help' });
        await adminModal.getByRole('searchbox', { name: 'Filter help' }).fill('Sharing and discussions');
        await expect(adminModal).toContainText('Manage database access and guest links.');
        await expect(adminModal).toContainText('Use Share in the header');
        await expect(adminModal).not.toContainText('Discuss');
        await adminModal.getByRole('searchbox', { name: 'Filter help' }).press('Escape');

    });
    let editorPage;
    let editorModal;
    await test.step('Editor on admin\'s database: no header Edit, Share, or Discuss buttons; Help explains opening an editable record first,', async () => {
        // supports keyboard open/close and empty-search recovery, and updates as the user enters the record and editor.
        editorPage = await site.login('editor');
        await site.open(editorPage, `database/${database.id}`);
        await expect(editorPage.getByLabel('Saved view', { exact: true })).toBeVisible();
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(
            0
        );
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(
            0
        );
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        await expect(editorPage.getByRole('button', { name: 'New record', exact: true })).toBeVisible();

        await editorPage.locator('#wm-content h1').click();
        await editorPage.keyboard.press('?');
        editorModal = editorPage.getByRole('dialog', { name: 'Workspace help' });
        await expect(editorModal).toBeVisible();

        const editorFilter = editorModal.getByRole('searchbox', { name: 'Filter help' });
        await editorFilter.fill('Editing pages and posts');
        await expect(editorModal).toContainText('Open a page or post');
        await expect(editorModal).toContainText('open an editable record first');
        await expect(editorModal).toContainText('New record');
        await expect(editorModal).toContainText('Database options');
        await expect(editorModal).not.toContainText('Choose Edit in the page header');

        await editorFilter.fill('Sharing and discussions');
        await expect(editorModal).not.toContainText('Use Share in the header');
        await expect(editorModal).not.toContainText('Discuss');

        await editorFilter.fill('zz-missing-help-topic');
        await expect(editorModal).toContainText('No help topics match “zz-missing-help-topic”');
        await editorModal.getByRole('button', { name: 'Clear search', exact: true }).click();
        await expect(editorFilter).toHaveValue('');
        await expect(editorFilter).toBeFocused();
        await editorFilter.press('Escape');
        await expect(editorModal).toHaveCount(0);

        await editorPage.locator('#wm-content').getByText('Draft Release Checklist', { exact: true }).first().click();
        await expect(editorPage).toHaveURL(new RegExp(`#/read/${record.id}`));
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toBeVisible();
        await expect(editorPage.getByRole('button', { name: 'Edit properties', exact: true })).toBeVisible();

        await editorPage.locator('#wm-content article h1').click();
        await editorPage.keyboard.press('?');
        await expect(editorModal).toBeVisible();
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).fill('Edit properties');
        await expect(editorModal).toContainText('1 matching help topic.');
        await expect(editorModal).toContainText(
            'Choose Edit in the page header to update this record in the block editor, or Edit properties to change its database fields.'
        );
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).press('Escape');
        await expect(editorModal).toHaveCount(0);

    });
    await test.step('Follow Edit into the block editor: Edit button disappears, Help guides Save/Read instead.', async () => {
        await editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true }).click();
        await expect(editorPage).toHaveURL(new RegExp(`#/edit/${record.id}$`));
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(
            0
        );
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Save', exact: true })).toBeVisible();
        await editorPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).fill('Editing pages and posts');
        await expect(editorModal).toContainText(
            'You are editing this record in the block editor. Choose Save in the page header'
        );
        await expect(editorModal).not.toContainText('Choose Edit in the page header');
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).press('Escape');

        await site.open(editorPage, `read/${pageId}`);
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toBeVisible();
        await editorPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).fill('Editing pages and posts');
        await expect(editorModal).toContainText('Choose Edit in the page header to update this page in the block editor.');
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).press('Escape');

        await site.open(editorPage, `read/${post.id}`);
        await expect(editorPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toBeVisible();
        await editorPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).fill('Editing pages and posts');
        await expect(editorModal).toContainText('Choose Edit in the page header to update this post in the block editor.');
        await editorModal.getByRole('searchbox', { name: 'Filter help' }).press('Escape');

    });
    let readerPage;
    await test.step('Reader on the same database, record, and post: view-only guidance with no absent controls.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, `database/${database.id}`);
        await expect(readerPage.getByLabel('Saved view', { exact: true })).toBeVisible();
        await expect(readerPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(
            0
        );
        await expect(readerPage.getByRole('button', { name: 'New record', exact: true })).toHaveCount(0);

        await readerPage.locator('#wm-content h1').click();
        await readerPage.keyboard.press('?');
        const readerModal = readerPage.getByRole('dialog', { name: 'Workspace help' });
        await expect(readerModal).toBeVisible();
        const readerFilter = readerModal.getByRole('searchbox', { name: 'Filter help' });
        await readerFilter.fill('Editing pages and posts');
        await expect(readerModal).toContainText('This database is view-only for your account. Open a record to read it');
        await expect(readerModal).not.toContainText('Choose Edit in the page header');
        await expect(readerModal).not.toContainText('New record');
        await expect(readerModal).not.toContainText('Edit properties');
        await expect(readerModal).not.toContainText('New page');

        await readerFilter.fill('zz-reader-empty');
        await expect(readerModal).toContainText('No help topics match “zz-reader-empty”');
        await readerModal.getByRole('button', { name: 'Clear search', exact: true }).click();
        await expect(readerFilter).toHaveValue('');
        await expect(readerFilter).toBeFocused();
        await readerFilter.press('Escape');
        await expect(readerModal).toHaveCount(0);

        await readerPage.locator('#wm-content').getByText('Draft Release Checklist', { exact: true }).first().click();
        await expect(readerPage).toHaveURL(new RegExp(`#/read/${record.id}`));
        await expect(readerPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(
            0
        );
        await expect(readerPage.getByRole('button', { name: 'Edit properties', exact: true })).toHaveCount(0);
        await readerPage.locator('#wm-content article h1').click();
        await readerPage.keyboard.press('?');
        await readerModal.getByRole('searchbox', { name: 'Filter help' }).fill('view-only');
        await expect(readerModal).toContainText('This record is view-only for your account.');
        await expect(readerModal).not.toContainText('Choose Edit in the page header');
        await expect(readerModal).not.toContainText('Edit properties');
        await readerModal.getByRole('searchbox', { name: 'Filter help' }).press('Escape');

        await site.open(readerPage, `read/${post.id}`);
        await expect(readerPage.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(
            0
        );
        await readerPage.locator('#wm-sidebar [data-wm-action="help"]').click();
        await readerModal.getByRole('searchbox', { name: 'Filter help' }).fill('Editing pages and posts');
        await expect(readerModal).toContainText('This post is view-only for your account.');
        await expect(readerModal).not.toContainText('Choose Edit in the page header');
    });
});

test('#37 omits empty wiki shortcuts across navigation, command palette, Help, and search while keeping linked notes and editor setup discoverable (#29, #38, #496)', async ({
    page,
    site,
}) => {
    let nav;
    await test.step('Empty workspace (no pages, no wiki): sidebar, mobile drawer, command palette, and search omit wiki shortcuts.', async () => {
        await site.open(page, 'home');
        nav = page.locator('#wm-sidebar');
        await expect(nav.locator('[data-wm-action="wiki"], [data-wm-action="wiki-home"]')).toHaveCount(0);

        await page.setViewportSize({ width: 375, height: 600 });
        await page.locator('#wm-toggle').click();
        const drawer = page.getByRole('dialog', { name: 'Workspace', exact: true });
        await expect(drawer.locator('[data-wm-action="wiki"], [data-wm-action="wiki-home"]')).toHaveCount(0);
        await page.keyboard.press('Escape');
        await page.setViewportSize({ width: 1280, height: 800 });

        await page.locator('#wm-content h1').click();
        await page.keyboard.press('Control+k');
        const palette = page.locator('.commands-command-menu__container');
        if ((await palette.count()) > 0) {
            await palette.getByRole('combobox').fill('Team Wiki');
            await expect(palette.getByRole('option', { name: /Team Wiki/i })).toHaveCount(0);
            await page.keyboard.press('Escape');
        } else {
            await page.keyboard.press('Escape');
        }

    });
    let targetId;
    let sourceId;
    await test.step('Normal linked pages, search, backlinks, and Related pages work without any wiki setup.', async () => {
        targetId = await site.createPage('Architecture Overview', '<p>Core system design notes.</p>');
        sourceId = await site.createPage(
            'Project Notes',
            `<p>See <a href="/#/read/${targetId}">Architecture Overview</a> for context.</p>`
        );

        await site.open(page, `read/${targetId}`);
        await expect(page.locator('#wm-sidebar [data-wm-action="wiki"], #wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(0);
        await expect(page.locator('[data-wp-mem-related-pages]')).toContainText('Project Notes');

    });
    await test.step('Authorized editor discovers Wiki setup from Export and history on an editable page before any wiki exists.', async () => {
        await page.getByRole('button', { name: 'Export and history' }).click();
        const setupMenuItem = page.getByRole('menuitem', { name: 'Wiki setup', exact: true });
        await expect(setupMenuItem).toBeVisible();
        await setupMenuItem.click();
        await expect(page).toHaveURL(/#\/wiki$/);
        await expect(page.locator('[data-wp-mem-wiki-root-form]')).toBeVisible();
        await expect(page.locator('[data-wp-mem-wiki-index]').getByRole('button', { name: 'Search workspace' })).toBeVisible();
        await expect(page.locator('[data-wp-mem-wiki-index]').getByRole('button', { name: 'Browse Home' })).toBeVisible();

        await page.locator('#wm-sidebar [data-wm-action="help"]').click();
        const editorHelp = page.getByRole('dialog', { name: 'Workspace help' });
        await editorHelp.getByRole('searchbox', { name: 'Filter help' }).fill('wiki');
        await expect(editorHelp).toContainText('wiki shortcuts stay hidden from the sidebar');
        await expect(editorHelp).toContainText('Wiki setup in Export and history');
        await page.keyboard.press('Escape');

        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const searchDialog = page.getByRole('dialog', { name: 'Search workspace' });
        const searchBox = searchDialog.getByRole('searchbox', { name: 'Search' });
        await searchBox.fill('Architecture');
        await expect(searchDialog.getByRole('menuitem', { name: /^Architecture Overview/ })).toBeVisible();
        await searchBox.fill('unmatched496nowiki');
        await expect(searchDialog.getByRole('menuitem', { name: /Team Wiki/i })).toHaveCount(0);
        await page.keyboard.press('Escape');

    });
    let readerPage;
    await test.step('Read-only reader sees neither Wiki setup in page actions nor wiki shortcuts, and old #/wiki bookmark gives safe guidance.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${sourceId}`);
        await expect(readerPage.locator('#wm-sidebar [data-wm-action="wiki"], #wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(0);
        await readerPage.getByRole('button', { name: 'Export and history' }).click();
        await expect(readerPage.getByRole('menuitem', { name: 'Wiki setup', exact: true })).toHaveCount(0);
        await readerPage.keyboard.press('Escape');

        await site.open(readerPage, 'wiki');
        const readerWiki = readerPage.locator('[data-wp-mem-wiki-index]');
        await expect(readerWiki).toContainText('No accessible wiki is available yet.');
        await expect(readerWiki.locator('[data-wp-mem-wiki-root-form]')).toHaveCount(0);
        await readerWiki.getByRole('button', { name: 'Browse Home' }).click();
        await expect(readerPage).toHaveURL(/#\/home$/);

        await test.step('Assigning and clearing the first section updates the curated wiki shortcut (#38, #496)', async () => {
            await site.post(`/wp/v2/pages/${sourceId}`, { parent: targetId });
            await site.post('/wp-mem/v1/wiki/root', { root_page_id: targetId });
            await site.open(page, 'wiki');
            const shortcut = page.locator('#wm-sidebar [data-wm-action="wiki"]');
            await page.getByRole('tab', { name: 'All pages', exact: true }).click();
            await page.locator(`[data-wp-mem-wiki-open="${sourceId}"]`).click();
            const bar = page.locator('[data-wp-mem-doc-wiki]');
            const section = bar.locator('[data-wp-mem-wiki-section-select]');
            await expect(section).toBeVisible();
            await expect(shortcut).toHaveCount(0);
            const note = bar.getByLabel('Review note for Project Notes', { exact: true });
            const expiry = bar.getByLabel(/^Verification expiry for Project Notes /);
            await note.fill('Review pending');
            await expiry.fill('2030-10-15T12:30');
            await section.selectOption('guides');
            await expect(shortcut).toBeVisible();
            await expect(note).toHaveValue('Review pending');
            await expect(expiry).toHaveValue('2030-10-15T12:30');
            await section.selectOption('');
            await expect(shortcut).toHaveCount(0);
            await expect(note).toHaveValue('Review pending');
            await expect(expiry).toHaveValue('2030-10-15T12:30');
        });
    });
});

test('#39 shows readable handbook shortcuts for one and two homes, integrates Favorites pins, lifecycle updates, keyboard focus recovery, and revocation (#29, #38, #496)', async ({
    page,
    site,
    server,
}) => {
    const runSitePhp = (script) =>
        execFileSync(
            'php',
            [
                '-r',
                `
                $_SERVER['HTTP_HOST'] = '127.0.0.1';
                $_SERVER['SERVER_PORT'] = 80;
                $_SERVER['REQUEST_URI'] = '/';
                require 'wordpress/wp-load.php';
                ${script}
                `,
            ],
            {
                cwd: process.env.WP_MEM_E2E_ROOT,
                env: { ...process.env, WP_MEM_E2E_STATE: server.state },
                stdio: 'pipe',
            }
        );

    await test.step('Blank explicit home with no readable children is omitted (distinguished from an authored home).', async () => {
        const blankHomeId = await site.createPage('Blank Handbook 496', '');
        await site.post(`/wp-mem/v1/wiki/pages/${blankHomeId}/home`, { enabled: true });

        await site.open(page, 'home');
        await expect(page.locator('#wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(0);

    });
    let engHomeId;
    let dailyNotesId;
    let engShortcut;
    await test.step('One authored explicit handbook opens its actual home (#/read/{id}), works from old #/wiki bookmarks,', async () => {
        //    and integrates with Favorites pins without duplicates.
        engHomeId = await site.createPage('Engineering Handbook', '<p>Welcome to the engineering handbook.</p>');
        dailyNotesId = await site.createPage('Daily Notes', '<p>Ordinary personal/shared notes.</p>');
        await site.open(page, `read/${engHomeId}`);
        engShortcut = page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`);
        await test.step('A pin saved during a wiki conversion survives the older tree response (#496)', async () => {
            await expect(treeRow(page, 'Daily Notes')).toBeVisible();
            const delayedTree = await holdNextTreeResponse(page);
            await page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="enable"]').click();
            await delayedTree.captured;
            const favorite = sidebarPanel(page, 'Favorites').locator(`[data-wm-action="read-${dailyNotesId}"]`);
            try {
                await page.getByRole('button', { name: 'Add to favorites — Daily Notes' }).click();
                await expect(favorite).toBeVisible();
            } finally {
                delayedTree.release();
            }
            await expect(engShortcut).toBeVisible();
            await expect(favorite).toBeVisible();
            await sidebarPanel(page, 'Favorites').getByRole('button', { name: 'Unpin Daily Notes' }).click();
            await expect(favorite).toHaveCount(0);
        });
        await expect(engShortcut).toContainText('Engineering Handbook');
        await page.locator('#wm-sidebar [data-wm-action="home"]').click();
        await expect(page).toHaveURL(/#\/home$/);
        await engShortcut.click();
        await expect(page).toHaveURL(new RegExp(`#/read/${engHomeId}$`));
        await expect(page.locator('#wm-content article h1')).toHaveText('Engineering Handbook');

        await site.open(page, 'wiki');
        await page.locator('[data-wp-mem-wiki-index]').getByRole('button', { name: 'Open Engineering Handbook' }).click();
        await expect(page).toHaveURL(new RegExp(`#/read/${engHomeId}$`));

        await page.locator('#wm-sidebar [data-wm-action="help"]').click();
        const helpDialog = page.getByRole('dialog', { name: 'Workspace help' });
        await helpDialog.getByRole('searchbox', { name: 'Filter help' }).fill('wiki');
        await expect(helpDialog).toContainText('Open a readable handbook from the sidebar below Search');
        await page.keyboard.press('Escape');

    });
    await test.step('Pinning Engineering Handbook moves it into Favorites and avoids duplicating the shortcut in .wm-nav.', async () => {
        await engShortcut.focus();
        const toolbarToggle = page.locator('#wm-toggle');
        await toolbarToggle.focus();
        // Trigger the real pin request while keyboard focus stays on a different control.
        await page.getByRole('button', { name: 'Pin to favorites', exact: true }).evaluate((button) => button.click());
        await expect(sidebarPanel(page, 'Favorites').locator(`[data-wm-action="read-${engHomeId}"]`)).toBeVisible();
        await expect(page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`)).toHaveCount(0);
        await expect(toolbarToggle).toBeFocused();

        await page.getByRole('button', { name: 'Unpin from favorites', exact: true }).click();
        await expect(page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`)).toBeVisible();

        await site.post(`/wp/v2/pages/${engHomeId}`, { title: 'Platform Handbook' });
        await site.open(page, 'home');
        const renamedShortcut = page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`);
        await expect(renamedShortcut).toContainText('Platform Handbook');

    });
    await test.step('Keyboard focus recovery: when a focused wiki shortcut disappears on a live /tree refresh,', async () => {
        // focus moves cleanly to a usable sidebar control (Inbox) rather than dropping to document.body.
        await site.open(page, `read/${engHomeId}`);
        const focusShortcut = page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`);
        await expect(focusShortcut).toBeVisible();
        let dropShortcut = false;
        await page.route(
            isTreeRequest,
            async (route) => {
                const response = await route.fetch();
                if (!dropShortcut) {
                    await route.fulfill({ response });
                    return;
                }
                const json = await response.json();
                json.wikiHomes = [];
                await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(json) });
            }
        );
        await focusShortcut.focus();
        await expect(focusShortcut).toBeFocused();
        dropShortcut = true;
        // Pressing Ctrl+Shift+U opens Inbox and triggers tree.retry() while the sidebar stays mounted.
        await page.keyboard.press('Control+Shift+U');
        await expect(page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`)).toHaveCount(0);
        const activeTagAfterDrop = await page.evaluate(() => ({
            tag: document.activeElement?.tagName,
            action: document.activeElement?.dataset?.wmAction || '',
        }));
        expect(activeTagAfterDrop.tag).toBe('BUTTON');
        expect(['inbox', 'home']).toContain(activeTagAfterDrop.action);
        dropShortcut = false;

        runSitePhp(`wp_trash_post(${engHomeId});`);
        await site.open(page, 'home');
        await expect(page.locator('#wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(0);

        runSitePhp(`wp_untrash_post(${engHomeId});`);
        await site.post(`/wp/v2/pages/${engHomeId}`, {
            status: 'publish',
            meta: { _wp_mem_explicit_public: true },
        });
        await site.open(page, 'home');
        await expect(page.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`)).toBeVisible();

    });
    let secHomeId;
    let wikisPanel;
    await test.step('Two handbooks (one public, one private) + restricted reader grant, pinning, and revocation.', async () => {
        secHomeId = await site.createPage('Security Handbook', '<p>Private security handbook.</p>', {
            status: 'private',
        });
        await site.post(`/wp-mem/v1/wiki/pages/${secHomeId}/home`, { enabled: true });

        await site.open(page, 'home');
        wikisPanel = sidebarPanel(page, 'Wikis');
        await expect(wikisPanel).toBeVisible();
        await expect(wikisPanel.locator('[data-wm-action="wiki-home"]')).toHaveCount(2);
        await expect(wikisPanel).toContainText('Platform Handbook');
        await expect(wikisPanel).toContainText('Security Handbook');

        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        const adminSearchDialog = page.getByRole('dialog', { name: 'Search workspace' });
        await adminSearchDialog.getByRole('searchbox', { name: 'Search' }).fill('unmatched496twohomes');
        const adminMenu = adminSearchDialog.getByRole('menu', { name: 'Results and actions' });
        await expect(adminMenu.getByRole('menuitem', { name: 'Open Platform Handbook' })).toHaveCount(1);
        await expect(adminMenu.getByRole('menuitem', { name: 'Open Security Handbook' })).toHaveCount(1);
        await adminMenu.getByRole('menuitem', { name: 'Open Security Handbook' }).click();
        await expect(page).toHaveURL(new RegExp(`#/read/${secHomeId}$`));

        await expect(page.locator('#wm-content article h1')).toHaveText('Security Handbook');
        await engShortcut.focus();
        await page.getByRole('button', { name: 'Pin to favorites', exact: true }).evaluate((button) => button.click());
        await expect(page.locator('#wm-sidebar .wm-nav [data-wm-action="wiki-home"]')).toBeVisible();
        await expect(engShortcut).toBeFocused();
        await page.getByRole('button', { name: 'Unpin from favorites', exact: true }).evaluate((button) => button.click());
        await expect(wikisPanel.locator('[data-wm-action="wiki-home"]')).toHaveCount(2);
        await expect(engShortcut).toBeFocused();

    });
    await test.step('Pinning the focused shortcut itself should leave focus on the remaining handbook.', async () => {
        await wikisPanel.locator(`[data-wiki-home-id="${secHomeId}"]`).focus();
        await page.getByRole('button', { name: 'Pin to favorites', exact: true }).evaluate((button) => button.click());
        await expect(page.locator('#wm-sidebar .wm-nav [data-wm-action="wiki-home"]')).toBeVisible();
        await expect(engShortcut).toBeFocused();
        await page.getByRole('button', { name: 'Unpin from favorites', exact: true }).evaluate((button) => button.click());
        await expect(wikisPanel.locator('[data-wm-action="wiki-home"]')).toHaveCount(2);
        await expect(engShortcut).toBeFocused();

    });
    let readerPage;
    let grantId;
    let openWikiBookmark;
    let bookmark;
    await test.step('Restricted reader before grant: sees only Platform Handbook (never Security Handbook) and keeps own Favorites.', async () => {
        readerPage = await site.login('reader');
        const readerUsers = await site.api('GET', '/wp/v2/users?search=reader&context=edit');
        const readerUser = readerUsers.find((u) => u.slug === 'reader' || u.username === 'reader');
        expect(readerUser).toBeTruthy();

        await site.open(readerPage, `read/${dailyNotesId}`);
        await readerPage.getByRole('button', { name: 'Pin to favorites', exact: true }).click();
        await expect(sidebarPanel(readerPage, 'Favorites').locator(`[data-wm-action="read-${dailyNotesId}"]`)).toBeVisible();
        await expect(readerPage.locator('#wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(1);
        await expect(readerPage.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`)).toBeVisible();
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Security Handbook');

        const grantRes = await site.post(`/wp-mem/v1/sharing/pages/${secHomeId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });
        grantId = (grantRes.grants || []).find((g) => g.userId === readerUser.id)?.id;
        expect(grantId).toBeTruthy();

        // Revisit the old bookmark in the same workspace, with the pre-grant tree still cached.
        openWikiBookmark = async () => {
            await readerPage.locator('#wm-sidebar [data-wm-action="home"]').click();
            await expect(readerPage).toHaveURL(/#\/home$/);
            await readerPage.evaluate(() => { window.location.hash = '#/wiki'; });
        };
        bookmark = readerPage.locator('[data-wp-mem-wiki-index]');
        await openWikiBookmark();
        await expect(bookmark.getByRole('button', { name: 'Open Security Handbook' })).toBeVisible();
        await expect(bookmark.getByRole('button', { name: 'Open Platform Handbook' })).toBeVisible();
        await expect(sidebarPanel(readerPage, 'Wikis').locator('[data-wm-action="wiki-home"]')).toHaveCount(2);

        await site.open(readerPage, 'home');
        await expect(sidebarPanel(readerPage, 'Wikis').locator('[data-wm-action="wiki-home"]')).toHaveCount(2);
        await sidebarPanel(readerPage, 'Wikis').locator(`[data-wiki-home-id="${secHomeId}"]`).click();
        await expect(readerPage).toHaveURL(new RegExp(`#/read/${secHomeId}$`));
        await readerPage.getByRole('button', { name: 'Pin to favorites', exact: true }).click();
        await expect(sidebarPanel(readerPage, 'Favorites').locator(`[data-wm-action="read-${dailyNotesId}"]`)).toBeVisible();
        await expect(sidebarPanel(readerPage, 'Favorites').locator(`[data-wm-action="read-${secHomeId}"]`)).toBeVisible();
    });
    await test.step('Only Platform Handbook stays as the single unpinned shortcut (no duplicate Security Handbook).', async () => {
        await expect(readerPage.locator('#wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(1);
        await expect(readerPage.locator(`#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="${engHomeId}"]`)).toBeVisible();

    });
    await test.step('Revoke reader\'s grant to Security Handbook -> disappears everywhere, Daily Notes pin preserved, zero leaks.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${secHomeId}/grants/${grantId}`);
        await openWikiBookmark();
        await expect(bookmark.getByRole('button', { name: 'Open Platform Handbook' })).toBeVisible();
        await expect(bookmark).not.toContainText('Security Handbook');
        await expect(sidebarPanel(readerPage, 'Favorites').locator(`[data-wm-action="read-${dailyNotesId}"]`)).toBeVisible();
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Security Handbook');
        await site.open(readerPage, 'home');
        await expect(sidebarPanel(readerPage, 'Favorites').locator(`[data-wm-action="read-${dailyNotesId}"]`)).toBeVisible();
        await expect(sidebarPanel(readerPage, 'Favorites').locator(`[data-wm-action="read-${secHomeId}"]`)).toHaveCount(0);
        await expect(readerPage.locator('#wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(1);
        await expect(readerPage.locator('#wm-sidebar')).not.toContainText('Security Handbook');

    });
    let readerSearch;
    let readerMenu;
    await test.step('Search recovery never discloses Security Handbook and ignores stale wiki home suggestions.', async () => {
        await readerPage.locator('#wm-sidebar [data-wm-action="search"]').click();
        readerSearch = readerPage.getByRole('dialog', { name: 'Search workspace' });
        await readerSearch.getByRole('searchbox', { name: 'Search' }).fill('unmatched496revoked');
        readerMenu = readerSearch.getByRole('menu', { name: 'Results and actions' });
        await expect(readerMenu.getByRole('menuitem', { name: 'Open Platform Handbook' })).toHaveCount(1);
        await expect(readerMenu).not.toContainText('Security Handbook');

    });
    await test.step('Undo the last shared handbook. The reader still has ordinary pages available.', async () => {
        await site.open(page, `read/${engHomeId}`);
        await page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="disable"]').click();
        await expect(engShortcut).toHaveCount(0);
        await site.open(readerPage, 'home');
        await expect(readerPage.locator('#wm-sidebar [data-wm-action="wiki-home"]')).toHaveCount(0);
        await readerPage.route(
            (url) => decodeURIComponent(url.href).includes('/wp-mem/v1/search') && decodeURIComponent(url.href).includes('stale496'),
            async (route) => {
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        query: 'stale496',
                        filters: { type: 'all', author: 0, from: '', to: '' },
                        total: 0,
                        limit: 25,
                        offset: 0,
                        hasMore: false,
                        results: [],
                        authors: [],
                        recovery: {
                            reason: 'query_no_match',
                            accessibleCount: 2,
                            message: 'No matching pages.',
                            wikiHomes: [],
                            suggestions: [
                                { id: `browse-wiki-home:${secHomeId}`, pageId: secHomeId, label: 'Open Security Handbook', ability: 'wp-mem/get-document' },
                                { id: 'help', label: 'Open Workspace help', ability: 'wp-mem/get-workspace-help' },
                            ],
                            suggestedPages: [],
                        },
                    }),
                });
            }
        );
        await readerPage.locator('#wm-sidebar [data-wm-action="search"]').click();
        await readerSearch.getByRole('searchbox', { name: 'Search' }).fill('stale496');
        await expect(readerMenu.getByRole('menuitem', { name: 'Open Workspace help' })).toBeVisible();
        await expect(readerMenu.getByRole('menuitem', { name: /Security Handbook/i })).toHaveCount(0);
    });
});
