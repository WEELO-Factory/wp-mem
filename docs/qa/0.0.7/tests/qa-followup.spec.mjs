import { test, expect } from './fixtures.mjs';
const para = (s) => '<!-- wp:paragraph --><p>' + s + '</p><!-- /wp:paragraph -->';
const btn = (p, name) => p.getByRole('button', { name, exact: true });
test('#41.1 invalid tag provides a useful message in the inline editor', async ({ page, site }) => {
    const { database: db } = await site.post('/wp-mem/v1/databases', { title: 'Types' });
    const { record } = await site.post('/wp-mem/v1/databases/' + db.id + '/records', {
        title: 'Brief',
        fields: { tags: ['Docs'] },
    });
    await site.open(page, 'read/' + record.id);
    await btn(page, 'Edit Tags for Brief').click();
    const field = page.locator('.wm-property');
    const tags = field.getByLabel('Tags', { exact: true });
    await tags.fill('UnsupportedTag');
    await tags.press('Enter');
    await expect(btn(field, 'Save')).toBeDisabled();
    await page.waitForTimeout(260);
    console.log('pre-tab', await field.innerText());
    await tags.press('Tab');
    await page.waitForTimeout(200);
    console.log('tag', await field.innerText(), await tags.getAttribute('aria-invalid'));
    await expect(field).toContainText(
        /invalid|allowed|choose|unknown|select|unlisted|valid |not a |not an |does not|isn.t|can.t/i,
        { timeout: 1500 },
    );
});
test('#69.1 invitation for an existing WordPress reader generates one private email', async ({ site }) => {
    const id = await site.createPage('Fixture title', para('A protected paragraph.'), { status: 'private' });
    const result = await site.post('/wp-mem/v1/sharing/pages/' + id + '/invites', {
        email: 'reader@example.test',
        level: 'comment',
    });
    const messages = site
        .mail()
        .filter(
            (m) => m.to === 'reader@example.test' && m.subject.includes('invited you to collaborate on a page'),
        );
    expect(messages.length).toBe(1);
    const mail = messages[0];
    expect(mail.message.startsWith('Open the workspace to view this update.')).toBe(true);
    expect(mail.message.includes('A protected paragraph.')).toBe(false);
    expect(mail.subject.includes('Fixture title')).toBe(false);
    expect(mail.message.includes(result.url)).toBe(true);
});
test('#34.2 reader Find closes and preserves the selected passage', async ({ page, site }) => {
    const id = await site.createPage('Search', para('Look here first.') + para('Second target.'));
    await site.open(page, 'read/' + id);
    const p = page.locator('.wm-doc-body p').first();
    await p.evaluate((e) => {
        const t = e.firstChild;
        getSelection().setBaseAndExtent(t, 5, t, 9);
    });
    const selected = () => page.evaluate(() => String(getSelection()));
    expect(await selected()).toBe('here');
    await page.keyboard.press('ControlOrMeta+f');
    const field = page.locator('.wm-find input').first();
    await field.fill('target');
    await expect(page.locator('.wm-doc-body mark')).toHaveCount(1);
    await field.fill('absent');
    await expect(page.locator('.wm-find [role=status]')).toHaveText(/No matches|0/);
    await field.press('Escape');
    await expect(page.locator('.wm-find')).toBeHidden();
    await expect(p).toHaveText('Look here first.');
    console.log('remaining', await selected());
    expect(await selected()).toBe('here');
});
test('#39.2 follow help for creating, sharing and importing as a new editor', async ({ site }) => {
    const [editor] = await site.api('GET', '/wp/v2/users?context=edit&slug=editor');
    const id = await site.createPage('Guide', para('Quick start'), { author: editor.id });
    const other = await site.createPage('Other owner', para('Another page'));
    const page = await site.login('editor');
    await site.open(page, 'home');
    const help = async (name) => {
        await page.locator('#wm-sidebar [data-wm-action=help]').click();
        const d = page.getByRole('dialog', { name: 'Workspace help' });
        const head = d.getByRole('button', { name });
        if ((await head.getAttribute('aria-expanded')) !== 'true') await head.click();
        console.log('guidance', await d.innerText());
        await page.keyboard.press('Escape');
        await expect(d).toBeHidden();
    };
    await help(/^Editing pages/);
    await page.locator('#wm-sidebar [data-wm-action=new]').click();
    await expect(
        page.frameLocator('iframe.wm-editor').frameLocator('iframe[name=editor-canvas]').locator('body'),
    ).toBeVisible();
    // Since #355 the owner controls resharing unless they delegate it.
    await site.open(page, 'read/' + other);
    await expect(page.locator('.wm-resharing-status')).toContainText('Resharing restricted to the page owner');
    await expect(btn(page, 'Share')).toHaveCount(0);
    await site.open(page, 'read/' + id);
    await help('Sharing and discussions');
    await expect(btn(page, 'Edit')).toBeVisible();
    await btn(page, 'Share').click();
    const share = page.getByRole('dialog', { name: 'Share page' });
    await expect(share.getByLabel('Email address')).toBeVisible();
    await btn(share, 'Close').click();
    await page
        .locator('#wm-page-actions')
        .getByRole('button', { name: /^Discuss/ })
        .click();
    await btn(page.getByRole('dialog', { name: 'Discuss' }), 'Close').click();
    await help('Imports, exports, and recovery');
    await expect(btn(page, 'Export and history')).toBeVisible();
    await page.locator('#wm-sidebar [data-wm-action=import]').click();
    const d = page.getByRole('dialog', { name: 'Import', exact: true });
    await expect(btn(d, 'Choose file')).toBeVisible();
    await btn(d, 'Close').click();
    await page.locator('#wm-sidebar [data-wm-action=trash]').click();
    await expect(page.getByText('Trash', { exact: true }).last()).toBeVisible();
});
test('#75 record recovery with database still available', async ({ site }) => {
    const { database: db } = await site.post('/wp-mem/v1/databases', { title: 'Trash' });
    const { record } = await site.post('/wp-mem/v1/databases/' + db.id + '/records', {
        title: 'Recover me',
        fields: { notes: 'Start' },
    });
    const path = '/wp-mem/v1/transfer/trash';
    const name = path + '/' + record.id;
    const removed = await site.post(name, {});
    expect(removed.trashed).toBe(true);
    const list = await site.api('GET', path);
    console.log(
        'trash before db removal',
        list.items.map((i) => i.postType),
    );
    expect.soft(list.items.some((x) => x.id === record.id)).toBe(true);
    await site.post(name + '/restore', {});
    const data = await site.api('GET', '/wp-mem/v1/databases/' + db.id);
    expect(data.records[0].fields.notes).toBe('Start');
});
