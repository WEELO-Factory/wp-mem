import { test, expect, openAccountDialog, openAndFocusDialog } from './fixtures.mjs';

const picker = page => page.locator('#wm-admin').getByRole('button', { name: /Appearance/i });
const accountRequest = url => (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/account');
const colorBlocks = [
    '<!-- wp:paragraph {"backgroundColor":"white"} --><p class="has-white-background-color has-background">White paper</p><!-- /wp:paragraph -->',
    '<!-- wp:paragraph {"style":{"color":{"text":"#09242d","background":"#e6f4f4"}}} --><p class="has-text-color has-background" style="color:#09242d;background-color:#e6f4f4">Custom ink</p><!-- /wp:paragraph -->',
].join('\n');

async function choose(page, label) {
    await picker(page).click();
    const saved = page.waitForResponse(response => accountRequest(new URL(response.url())) && response.request().method() === 'POST');
    await page.getByRole('menuitemradio', { name: label, exact: true }).click();
    expect((await saved).ok()).toBe(true);
    await expect(picker(page)).toHaveAccessibleName(new RegExp(label, 'i'));
    await expect(picker(page)).toBeFocused();
}

// Composite inherited and translucent surface colors in the document under test.
async function contrast(locator, foreground) {
    await expect(locator).toBeVisible();
    return locator.evaluate((element, foreground) => {
        const ctx = document.createElement('canvas').getContext('2d');
        function paint(color) {
            ctx.fillStyle = color;
            ctx.fillRect(0, 0, 1, 1);
        }
        function luminance() {
            const [r, g, b] = Array.from(ctx.getImageData(0, 0, 1, 1).data, channel => {
                const value = channel / 255;
                return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        }
        const layers = [];
        for (let node = element; node; node = node.parentElement) layers.unshift(getComputedStyle(node).backgroundColor);
        paint('white');
        layers.forEach(paint);
        const surface = luminance();
        paint(foreground ?? getComputedStyle(element).color);
        const ink = luminance();
        return { surface, ratio: (Math.max(ink, surface) + 0.05) / (Math.min(ink, surface) + 0.05) };
    }, foreground);
}

async function readableOnDark(locator, minimum = 4.5) {
    const { surface, ratio } = await contrast(locator);
    // A white panel with black text would pass a contrast-only assertion.
    expect(surface, String(locator)).toBeLessThan(0.1);
    expect(ratio, String(locator)).toBeGreaterThanOrEqual(minimum);
}

async function checkBlockColors(root) {
    const paper = root.getByText('White paper', { exact: true });
    await expect(paper).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    expect((await contrast(paper)).ratio).toBeGreaterThanOrEqual(7);
    const ink = root.getByText('Custom ink', { exact: true });
    await expect(ink).toHaveCSS('background-color', 'rgb(230, 244, 244)');
    await expect(ink).toHaveCSS('color', 'rgb(9, 36, 45)');
}

test('#452 applies the saved appearance before the workspace bundle and keeps the dashboard exit readable', async ({ page, site }) => {
    await site.post('/wp-mem/v1/account', { appearance: 'dark' });
    await page.emulateMedia({ colorScheme: 'light' });
    await page.route('**/assets/admin/workspace.js*', route => route.abort());
    await page.goto('/');
    await expect(page.locator('#wp-mem-root')).toBeEmpty();
    await expect(page.locator('html')).toHaveCSS('color-scheme', 'dark');
    await readableOnDark(page.locator('#wp-mem-native-form button'));
});

test('#452 hides the picker and its help when profile editing is denied', async ({ site, server }) => {
    const reader = await site.login('reader');
    server.denySelfEdit();
    await site.open(reader);
    await expect(reader.locator('html')).not.toHaveAttribute('data-wp-mem-appearance');
    await expect(picker(reader)).toHaveCount(0);
    await reader.locator('#wm-admin').getByRole('button', { name: 'Help' }).click();
    const help = reader.getByRole('dialog', { name: 'Workspace help' });
    await help.getByRole('button', { name: 'Editing pages and posts' }).click();
    await expect(help).toContainText('Open a page or post');
    await expect(help).not.toContainText('Choose Appearance');
});

test('#452 follows system changes live, persists overrides per user and recovers from a rejected save', async ({ page, site }) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await site.open(page);
    const html = page.locator('html');
    await expect(picker(page)).toHaveAccessibleName(/System/i);
    await expect(html).toHaveCSS('color-scheme', 'dark');
    await readableOnDark(page.locator('#wm-content h1'), 7);
    await page.emulateMedia({ colorScheme: 'light' });
    await expect(html).not.toHaveCSS('color-scheme', 'dark');
    await choose(page, 'Dark');
    await page.reload();
    await expect(html).toHaveCSS('color-scheme', 'dark');
    await expect(picker(page)).toHaveAccessibleName(/Dark/i);
    const reader = await site.login('reader');
    await site.open(reader);
    await expect(picker(reader)).toHaveAccessibleName(/System/i);
    await expect(reader.locator('html')).not.toHaveCSS('color-scheme', 'dark');

    await page.route(accountRequest, route => route.fulfill({
        status: 403, json: { code: 'rest_forbidden', message: 'Appearance save denied.' },
    }), { times: 1 });
    await picker(page).click();
    await page.getByRole('menuitemradio', { name: 'Light' }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Appearance save denied.');
    await expect(picker(page)).toHaveAccessibleName(/Dark/i);
    await expect(html).toHaveCSS('color-scheme', 'dark');
    expect((await site.api('GET', '/wp-mem/v1/account')).appearance).toBe('dark');

    await choose(page, 'Light');
    await page.emulateMedia({ colorScheme: 'dark' });
    await expect(html).not.toHaveCSS('color-scheme', 'dark');
    await choose(page, 'System');
    await expect(html).toHaveCSS('color-scheme', 'dark');
    await page.emulateMedia({ contrast: 'more' });
    await expect(html).not.toHaveCSS('color-scheme', 'dark');
    await page.emulateMedia({ contrast: 'no-preference', forcedColors: 'active' });
    await expect(picker(page)).toBeVisible();
    await expect(html).not.toHaveCSS('color-scheme', 'dark');
    await page.emulateMedia({ forcedColors: 'none' });
    await expect(html).toHaveCSS('color-scheme', 'dark');
});

test('#452 keeps reader text, menus, forms and database rows legible and respects high contrast', async ({ page, site }) => {
    const id = await site.createPage('Field guide', [
        '<!-- wp:paragraph --><p>Read the <a href="https://example.test/">guide</a>.</p><!-- /wp:paragraph -->',
        '<!-- wp:code --><pre class="wp-block-code"><code>sample()</code></pre><!-- /wp:code -->',
        '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>Sample</td></tr></tbody></table></figure><!-- /wp:table -->',
        colorBlocks,
    ].join('\n'));
    const { database } = await site.post('/wp-mem/v1/databases', { title: 'Expeditions' });
    await site.post('/wp-mem/v1/databases/' + database.id + '/records', { title: 'Plan trip' });
    await site.post('/wp-abilities/v1/abilities/wp-mem/update-account/run', { input: { appearance: 'dark' } });
    await site.open(page, 'read/' + id);
    await expect(picker(page)).toHaveAccessibleName(/Dark/i);
    await readableOnDark(page.locator('#wm-sidebar .wm-site strong'), 7);
    const body = page.locator('.wm-doc-body');
    await readableOnDark(body.locator('p').first(), 7);
    await checkBlockColors(body);
    for (const selector of ['a', 'code', 'td']) await readableOnDark(page.locator('.wm-doc-body ' + selector));
    await picker(page).press('Enter');
    await expect(page.getByRole('menuitemradio', { name: 'Light' })).toBeFocused();
    await page.keyboard.press('ArrowDown');
    const selected = page.getByRole('menuitemradio', { name: 'Dark' });
    await expect(selected).toBeFocused();
    await expect(selected).toBeChecked();
    expect((await contrast(selected)).ratio).toBeGreaterThanOrEqual(4.5);
    await readableOnDark(page.getByText('System', { exact: true }));
    await page.keyboard.press('Escape');
    await page.locator('#wm-content h1').click();
    await page.keyboard.press('ControlOrMeta+k');
    const palette = page.getByRole('dialog');
    await palette.locator('[cmdk-input]').fill('Field guide');
    await expect(palette).toContainText('Field guide');
    await readableOnDark(palette.locator('[cmdk-input]'));
    await readableOnDark(palette.locator('[cmdk-group-heading]').first());
    await readableOnDark(palette.locator('[cmdk-item][aria-selected="true"] .commands-command-menu__item-label'));
    await page.keyboard.press('Escape');
    await expect(palette).toBeHidden();
    await site.open(page, 'database/' + database.id);
    await readableOnDark(page.getByRole('button', { name: 'Plan trip', exact: true }));
    const form = await openAndFocusDialog(
        page,
        () => page.getByRole('button', { name: 'New record' }).click(),
        { name: 'New record' }
    );
    await readableOnDark(form.getByLabel('Title', { exact: true }));
    await readableOnDark(form.getByRole('heading', { name: 'New record' }));
    await page.keyboard.press('Escape');
    await expect(form).toBeHidden();

    await site.open(page, 'read/' + id);
    const account = await openAccountDialog(page);
    await readableOnDark(account.getByLabel('Display name'));
    await account.getByRole('button', { name: 'High contrast' }).click();
    await expect(page.locator('.wm-doc-body')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(page.locator('.wm-doc-body a')).toHaveCSS('color', 'rgb(0, 0, 204)');
    await expect(picker(page)).toHaveAccessibleName(/Dark/i);
    const settings = await openAccountDialog(page);
    await settings.getByRole('button', { name: 'High contrast' }).click();
    await expect(page.locator('html')).toHaveCSS('color-scheme', 'dark');
    await readableOnDark(body.locator('p').first(), 7);
});

async function checkStarterPatternFooter(page, site) {
    // The test install normally suppresses this dialog. Opt in only for this user.
    const preferences = async () => (await site.api('GET', '/wp/v2/users/me?context=edit')).meta.persisted_preferences;
    const saved = await preferences();
    saved.core.enableChoosePatternModal = true;
    await site.post('/wp/v2/users/me', { meta: { persisted_preferences: saved } });
    await page.emulateMedia({ colorScheme: 'light' });
    await site.open(page);
    await choose(page, 'Dark');
    const dialog = await openAndFocusDialog(
        page.frameLocator('iframe.wm-editor'),
        () => page.locator('#wm-sidebar').getByText('New page', { exact: true }).click(),
        { name: 'Choose a pattern' }
    );
    const footer = dialog.locator('.editor-start-page-options__modal__actions');
    const name = 'Always show starter patterns for new pages';
    const label = footer.getByText(name);
    const checkbox = footer.getByRole('checkbox', { name });
    const headerColor = await dialog.locator('.components-modal__header').evaluate(node => getComputedStyle(node).backgroundColor);
    await expect(footer).toHaveCSS('background-color', headerColor);
    await readableOnDark(label);
    await expect(checkbox).toBeChecked();
    // Core draws the checkmark over the input using a sibling SVG.
    const tick = footer.locator('.components-checkbox-control__checked');
    const ink = await tick.evaluate(node => getComputedStyle(node).stroke);
    expect((await contrast(checkbox, ink)).ratio).toBeGreaterThanOrEqual(3);
    await checkbox.press('Space');
    await expect(checkbox).not.toBeChecked();
    await expect(checkbox).toBeFocused();
    await expect(checkbox).toHaveCSS('outline-style', 'solid');
    const ring = await checkbox.evaluate(node => getComputedStyle(node).outlineColor);
    expect((await contrast(footer, ring)).ratio).toBeGreaterThanOrEqual(3);
    await checkbox.press('Space');

    await choose(page, 'System');
    await expect(footer).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await page.emulateMedia({ colorScheme: 'dark' });
    await expect(footer).toHaveCSS('background-color', headerColor);
    await readableOnDark(label);
    await choose(page, 'Light');
    await expect(footer).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    expect((await contrast(label)).ratio).toBeGreaterThanOrEqual(4.5);
    await expect(checkbox).toBeChecked();
    await dialog.getByRole('button', { name: 'Close', exact: true }).click();
    await expect(dialog).toBeHidden();
    expect((await preferences()).core.enableChoosePatternModal).toBe(true);
}

test('#452 switches the embedded editor in place without touching authored content or standalone WordPress', async ({ page, site }) => {
    await test.step('#463 keeps the starter pattern footer readable on a new page', () => checkStarterPatternFooter(page, site));

    const content = '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Expedition journal</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->';
    const id = await site.createPage('Itinerary', content + '\n' + colorBlocks);
    const stored = await site.api('GET', '/wp/v2/pages/' + id + '?context=edit');
    await site.open(page, 'edit/' + id);
    const editor = page.frameLocator('iframe.wm-editor');
    const canvas = editor.frameLocator('iframe[name="editor-canvas"]');
    const paragraph = canvas.getByText('Expedition journal');
    await expect(paragraph).toBeVisible();
    await choose(page, 'Dark');
    await expect(canvas.locator('html')).toHaveCSS('color-scheme', 'dark');
    await readableOnDark(paragraph, 7);
    await checkBlockColors(canvas);
    await readableOnDark(editor.locator('.editor-document-bar__post-title'));
    await readableOnDark(editor.locator('#poststuff h2.hndle').first());
    await paragraph.click();
    await readableOnDark(editor.locator('.block-editor-block-card__name'));
    await readableOnDark(editor.locator('.block-editor-block-card__description'));
    await readableOnDark(editor.locator('.block-editor-block-parent-selector__button'));
    const inserter = editor.getByRole('button', { name: 'Block Inserter', exact: true });
    await inserter.click();
    await readableOnDark(editor.locator('.block-editor-block-types-list__item-title').first());
    await readableOnDark(editor.locator('.block-editor-block-types-list__item-icon svg').first(), 3);
    await inserter.click();
    await paragraph.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' in progress');
    await choose(page, 'Light');
    await expect(canvas.locator('html')).not.toHaveCSS('color-scheme', 'dark');
    await expect(paragraph).toHaveText('Expedition journal in progress');
    await choose(page, 'Dark');
    await expect(page).toHaveURL(new RegExp('#/edit/' + id + '$'));
    expect((await site.api('GET', '/wp/v2/pages/' + id + '?context=edit')).content.raw).toBe(stored.content.raw);
    const native = await site.login('admin');
    await site.editor(native, id);
    const visitor = await site.visitor();
    await visitor.goto('/?page_id=' + id);
    for (const outside of [native, visitor]) {
        await expect(outside.locator('html')).not.toHaveAttribute('data-wp-mem-appearance');
        await expect(outside.locator('#wp-mem-appearance-css')).toHaveCount(0);
    }
});
