import { test, expect } from './fixtures.mjs';
import { resolve } from 'node:path';
const para = (s) => '<!-- wp:paragraph --><p>' + s + '</p><!-- /wp:paragraph -->';
const btn = (p, name) => p.getByRole('button', { name, exact: true });
const shot = (p, name) => p.screenshot({ path: resolve(import.meta.dirname, '../../../run/' + name + '.png') });
test('#41.1 six typed properties, field validation and unchanged stored values', async ({ page, site }) => {
    const { database: db } = await site.post('/wp-mem/v1/databases', { title: 'Types' });
    const path = '/wp-mem/v1/databases/' + db.id + '/records';
    const valid = {
        status: 'To do',
        tags: ['Docs'],
        priority: 3,
        notes: 'Scope',
        owner: 2,
        due_date: '2028-02-29',
    };
    const { record } = await site.post(path, { title: 'Check', fields: valid });
    expect(record.fields).toMatchObject(valid);
    await site.open(page, 'read/' + record.id);
    for (const [key, value] of Object.entries({
        status: 'Unlisted',
        tags: ['Unlisted'],
        priority: 'not numeric',
        notes: { x: 'test' },
        owner: 7777777,
        due_date: '2027-02-29',
    })) {
        const result = await page.evaluate(
            async ({ path, revision, key, value }) => {
                try {
                    await window.wp.apiFetch({
                        path,
                        method: 'POST',
                        data: { revision, fields: { [key]: value } },
                    });
                    return { status: 200 };
                } catch (e) {
                    return { status: e.data?.status, code: e.code, message: e.message, errors: e.data?.errors };
                }
            },
            { path: path + '/' + record.id, key, value, revision: record.revision },
        );
        console.log('typed field', key, result);
        expect.soft(result.status).toBeGreaterThanOrEqual(400);
        expect.soft(result.message).toBeTruthy();
        expect.soft(result.errors?.[key]).toBeTruthy();
        const actual = (await site.api('GET', path + '/' + record.id)).record;
        expect(actual.fields).toMatchObject(valid);
    }
});
test('#17.1 #17.2 select, style, insert, undo and save with the keyboard, return focus from menus', async ({
    page,
    site,
}) => {
    const id = await site.createPage('Keyboard test', para('First item') + para('Second item'));
    const c = await site.editor(page, id);
    const p = c.locator('p[data-type="core/paragraph"]').first();
    const k = (key) => page.keyboard.press(key);
    const focus = () =>
        page.evaluate(() => {
            let e = document.activeElement;
            while (e?.contentDocument) e = e.contentDocument.activeElement;
            return [e?.tagName, e?.getAttribute('aria-label'), e?.className?.slice?.(0, 39)];
        });
    console.log('start focus', await focus());
    for (let i = 0; i < 42; i++) {
        await k('Tab');
        await page.waitForTimeout(95);
        const t = await focus();
        console.log('tab focus', t);
        if (['P', 'H1'].includes(t[0])) break;
    }
    console.log('focus after cycle', await page.evaluate(() => document.activeElement?.tagName));
    await k('ArrowDown');
    await page.waitForTimeout(300);
    console.log(
        'selection',
        await c
            .locator('body')
            .evaluate((e) => [
                e.ownerDocument.getSelection()?.anchorNode?.textContent?.slice(0, 40),
                e.ownerDocument.getSelection().anchorOffset,
            ]),
    );
    await k('Home');
    await k('Shift+End');
    await k('ControlOrMeta+b');
    await expect(p.locator('strong')).toHaveText('First item');
    await k('ArrowDown');
    await k('End');
    await k('Enter');
    await page.keyboard.type('Temporary words');
    await expect(c.getByText('Temporary words')).toBeVisible();
    for (let i = 0; i < 4 && (await c.getByText('Temporary words').count()); i++) await k('ControlOrMeta+z');
    await expect(c.getByText('Temporary words')).toHaveCount(0);
    await Promise.all([
        page.waitForResponse(
            (r) =>
                r.request().method() === 'POST' && decodeURIComponent(r.url()).includes('/wp/v2/pages/') && r.ok(),
        ),
        k('ControlOrMeta+s'),
    ]);
    await site.open(page, 'read/' + id);
    await expect(page.locator('.wm-doc-body strong')).toHaveText('First item');
    const b = btn(page.locator('#wm-sidebar'), 'Search');
    for (let i = 0; i < 14 && !(await b.evaluate((e) => document.activeElement === e)); i++) await k('Tab');
    await expect(b).toBeFocused();
    await k('Enter');
    const dialog = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('searchbox').first()).toBeFocused();
    await k('Escape');
    await expect(dialog).toBeHidden();
    await expect(b).toBeFocused();
    await shot(page, 'keyboard-return');
});
test('#18.1 #18.2 #18.3 forced colors across the reader and embedded Gutenberg, including restoration', async ({
    site,
    page,
}) => {
    const id = await site.createPage(
        'Contrast check',
        para('Read the <a href="https://example.test/guide">guide</a> before approving the budget.') +
            para('Review the plan.'),
    );
    const raw = async () => (await site.api('GET', '/wp/v2/pages/' + id + '?context=edit')).content.raw;
    const before = await raw();
    await site.open(page, 'read/' + id);
    const a = page.locator('.wm-doc-body a').first();
    const style = (el) =>
        el.evaluate((n) => [
            getComputedStyle(n).color,
            getComputedStyle(n).textDecorationLine,
            getComputedStyle(n).backgroundColor,
        ]);
    const standard = await style(a);
    await page.emulateMedia({ forcedColors: 'active' });
    await expect(a).toHaveCSS('text-decoration-line', /underline/);
    await a.focus();
    await page.keyboard.press('Tab');
    await page.keyboard.press('Shift+Tab');
    await expect(a).toBeFocused();
    await shot(page, 'reader');
    const content = page.locator('.wm-doc-body p').first();
    await content.evaluate((el) => {
        const r = document.createRange();
        r.selectNodeContents(el);
        getSelection().removeAllRanges();
        getSelection().addRange(r);
    });
    await shot(page, 'reader-selection');
    await btn(page, 'Export and history').click();
    await expect(page.getByRole('menuitem', { name: 'Move to trash' })).toBeVisible();
    await shot(page, 'reader-menu');
    await page.keyboard.press('Escape');
    await btn(page, 'Edit').click();
    const embed = page.frameLocator('iframe.wm-editor');
    const canvas = embed.frameLocator('iframe[name=editor-canvas]');
    const link = canvas.locator('a').first();
    await expect(link).toBeVisible();
    await expect
        .poll(() => link.evaluate((e) => e.ownerDocument.defaultView.matchMedia('(forced-colors: active)').matches))
        .toBe(true);
    const p = canvas.locator('p[data-type="core/paragraph"]').first();
    await p.click();
    await page.keyboard.press('Home');
    await page.keyboard.press('Shift+End');
    await page.waitForTimeout(340);
    await shot(page, 'editor-selection');
    await embed.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Options' }).click();
    await expect(embed.getByRole('menu', { name: 'Options' })).toBeVisible();
    await shot(page, 'editor-menu');
    await page.keyboard.press('Escape');
    await page.emulateMedia({ forcedColors: 'none' });
    await expect
        .poll(() => link.evaluate((e) => e.ownerDocument.defaultView.matchMedia('(forced-colors: active)').matches))
        .toBe(false);
    await shot(page, 'editor-reset');
    await site.open(page, 'read/' + id);
    expect(await style(a)).toEqual(standard);
    expect(await raw()).toBe(before);
});
