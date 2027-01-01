import { compare, difference, expect, paragraph, insert, change, save, blocks, published } from './core-workflows.mjs';

async function image(page, name, fill) {
    const base64 = await page.evaluate(color => {
        const c = document.createElement('canvas');
        c.width = 480;
        c.height = 240;
        const ctx = c.getContext('2d');
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, c.width, c.height);
        return c.toDataURL().split(',')[1];
    }, fill);
    const nonce = await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    const result = await page.request.post('/?rest_route=/wp/v2/media', {
        headers: { 'X-WP-Nonce': await nonce.text() },
        multipart: { file: { name: name + '.png', mimeType: 'image/png', buffer: Buffer.from(base64, 'base64') } },
    });
    await expect(result).toBeOK();
    const media = await result.json();
    return { id: media.id, url: media.source_url };
}

async function visibleImage(img, url) {
    await expect(img).toBeVisible();
    await expect(img).toHaveAttribute('src', url);
    await expect.poll(() => img.evaluate(node => node.naturalWidth)).toBeGreaterThan(0);
}

compare('#729 replace a cover without losing its heading or the next paragraph', async ({ edit, read, page, site, active }) => {
    const id = await site.createPage('Banner');
    const first = await image(page, 'ocean', 'navy');
    const next = await image(page, 'forest', 'green');
    const { frame } = await edit(id);
    await insert(frame, [['cover', { ...first, dimRatio: 50 }, [['heading', { content: 'Workshop' }]]], paragraph('After')]);
    await save(frame);
    async function check(root, url, workspace = false) {
        const cover = root.locator('.wp-block-cover');
        await visibleImage(cover.locator('img'), url);
        await expect(cover.locator('h2')).toHaveText('Workshop');
        await expect(root.getByText('After', { exact: true })).toBeVisible();
        const rect = await cover.boundingBox();
        const title = await cover.locator('h2').boundingBox();
        const imageBox = await cover.locator('img').boundingBox();
        await expect(cover.locator('.wp-block-cover__background')).toHaveCount(1);
        expect(title.y).toBeGreaterThanOrEqual(rect.y);
        if (workspace && title.y >= imageBox.y + imageBox.height) {
            difference('Workspace renders the heading below the image.');
        } else {
            await expect(cover.locator('.wp-block-cover__background')).toBeVisible();
            expect(title.y + title.height).toBeLessThanOrEqual(imageBox.y + imageBox.height + 1);
        }
    }
    const { canvas } = await edit(id);
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await check(canvas, first.url);
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    const body = await read(id);
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await check(body, first.url, active);
    }
    const update = await edit(id);
    await change(update.frame, [0], next);
    await save(update.frame);
    await check(await published(site, id), next.url);
    await check(await read(id), next.url, active);
});

compare('#730 square crop and alignment survive a caption-only edit', async ({ edit, read, site, page, active }) => {
    const id = await site.createPage('Image');
    const media = await image(page, 'landscape', 'teal');
    const { frame } = await edit(id);
    await insert(frame, [['image', { ...media, aspectRatio: '1', scale: 'cover', align: 'center', caption: 'Start' }]]);
    await save(frame);
    async function check(root, caption, workspace = false) {
        const figure = root.locator('figure.wp-block-image');
        await expect(figure.locator('figcaption')).toHaveText(caption);
        const img = figure.locator('img');
        await visibleImage(img, media.url);
        await expect(figure).toHaveClass(/aligncenter/);
        const { width, height } = await img.boundingBox();
        if (workspace && width !== height) {
            expect(width / height).toBeCloseTo(2);
            difference('The workspace displays the original 2:1 image instead of the square crop.');
        } else {
            expect(width).toBeCloseTo(height);
            await expect(img).toHaveCSS('object-fit', 'cover');
        }
    }
    await check((await edit(id)).canvas, 'Start');
    await check(await read(id), 'Start', active);
    const update = await edit(id);
    await change(update.frame, [0], { caption: 'Finish' });
    await save(update.frame);
    await check((await edit(id)).canvas, 'Finish');
    await check(await published(site, id), 'Finish');
    await check(await read(id), 'Finish', active);
});

compare('#731 a fraction and exponent survive a Math block edit', async ({ edit, site, read, active }) => {
    const id = await site.createPage('Formula');
    for (const power of [2, 3]) {
        const { frame, canvas } = await edit(id);
        if (power === 2) await insert(frame, [paragraph('Before'), ['math'], paragraph('After')]);
        await frame.evaluate(() => {
            const editor = wp.data.select('core/block-editor');
            wp.data.dispatch('core/block-editor').selectBlock(editor.getBlockOrder()[1]);
        });
        const input = frame.getByRole('textbox', { name: /LaTeX math syntax/ });
        if (power === 3) await expect(input).toHaveValue('\\frac{a}{b} + x^2');
        await input.fill('\\frac{a}{b} + x^' + power);
        await expect(canvas.locator('math msup')).toContainText('x' + power);
        await save(frame);
        const reopened = await edit(id);
        expect((await blocks(reopened.frame))[1]).toMatchObject({ name: 'core/math', valid: true });
        const publicBody = await published(site, id);
        await expect(publicBody.locator('math mfrac')).toHaveText('ab');
        await expect(publicBody.locator('math msup')).toHaveText('x' + power);
        const body = await read(id);
        await expect(body.locator('p')).toHaveText(['Before', 'After']);
        if (active && !(await body.locator('math').count())) {
            difference('Workspace reader strips MathML.');
            await expect(body).not.toContainText('\\frac');
        } else {
            await expect(body.locator('math msup')).toHaveText('x' + power);
        }
    }
});

compare('#732 custom HTML respects the saving user and keeps adjacent text', async ({ site, edit, read, active }) => {
    const id = await site.createPage('Details');
    const markup = '<details><summary>More</summary>Optional</details>';
    const { frame } = await edit(id);
    await insert(frame, [paragraph('Before'), ['html', { content: markup }], paragraph('After')]);
    await save(frame);
    expect((await blocks((await edit(id)).frame))[1]).toMatchObject({ name: 'core/html', valid: true });
    const check = async body => {
        await expect(body.locator('p')).toHaveText(['Before', 'After']);
        await body.locator('summary').click();
        await expect(body.locator('details[open]')).toContainText('Optional');
    };
    await check(await read(id));
    const author = await site.post('/wp/v2/users', {
        username: 'writer', email: 'writer@example.test', roles: ['author'], password: process.env.WP_MEM_E2E_PASSWORD,
    });
    const writer = await site.login(author.username);
    await writer.goto('/wp-admin/post-new.php');
    const post = await writer.evaluate(async html => {
        const me = await wp.apiFetch({ path: '/wp/v2/users/me?context=edit' });
        if (me.capabilities.unfiltered_html) throw new Error('Expected restricted HTML');
        const result = await wp.apiFetch({ path: '/wp/v2/posts', method: 'POST', data: {
            title: 'Filtered', status: 'draft',
            content: '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph --><!-- wp:html -->' +
                html + '<iframe title="Empty"></iframe><!-- /wp:html --><!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->',
        } });
        return result.id;
    }, markup);
    const stored = await site.api('GET', '/wp/v2/posts/' + post + '?context=edit');
    expect(stored.content.raw).toContain(markup);
    expect(stored.content.raw).not.toContain('iframe');
    expect(stored.content.rendered).not.toContain('iframe');
    await writer.goto('/?p=' + post + '&preview=true');
    await check(writer.locator('.wp-block-post-content'));
    if (active) await check(await read(post, writer));
});

compare('#733 tab labels follow their panels through reorder and edit', async ({ site, edit, read, active }) => {
    const id = await site.createPage('Tabs');
    const { frame } = await edit(id);
    const panels = [['Tools', 'Paper'], ['Time', 'Friday']].map(([label, text]) => ['tab-panel', { label }, [paragraph(text)]]);
    await insert(frame, [['tabs', {}, [['tab-list'], ['tab-panels', {}, panels]]]]);
    await frame.evaluate(() => {
        const store = wp.data.select('core/block-editor');
        const list = store.getBlocks()[0].innerBlocks[1];
        wp.data.dispatch('core/block-editor').moveBlocksUp([list.innerBlocks[1].clientId], list.clientId);
    });
    await frame.waitForFunction(() => {
        const tabs = wp.data.select('core/block-editor').getBlocks()[0].innerBlocks[0].attributes.tabs;
        return tabs?.[0]?.label?.toString() === 'Time' && tabs[1]?.label?.toString() === 'Tools';
    });
    await save(frame);
    const reopened = await edit(id);
    await expect(reopened.canvas.locator('.wp-block-tab-list button')).toHaveText(['Time', 'Tools']);
    for (const day of ['Friday', 'Monday']) {
        const body = await published(site, id);
        const tabs = body.getByRole('tab');
        await expect(tabs).toHaveText(['Time', 'Tools']);
        await tabs.last().click();
        await expect(body.locator('[role="tabpanel"]:not([hidden])')).toHaveText('Paper');
        await tabs.last().press('ArrowLeft');
        await expect(tabs.first()).toBeFocused();
        await tabs.first().press('Enter');
        await expect(body.locator('[role="tabpanel"]:not([hidden])')).toHaveText(day);
        const workspace = await read(id);
        if (active && !(await workspace.getByRole('tab').count())) {
            difference('Workspace reader shows both panels as static text.');
            await expect(workspace.locator('p')).toHaveText([day, 'Paper']);
            await expect(workspace).toContainText('Time');
            await expect(workspace).toContainText('Tools');
        } else {
            await expect(workspace.getByRole('tab')).toHaveText(['Time', 'Tools']);
        }
        if (day === 'Friday') {
            const update = await edit(id);
            await change(update.frame, [0, 1, 0, 0], { content: 'Monday' });
            await save(update.frame);
        }
    }
});
