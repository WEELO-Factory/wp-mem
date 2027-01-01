import { compare, difference, expect, paragraph, insert, change, save, blocks } from './core-workflows.mjs';

const title = 'Weekly workshop preparation';
const heading = '<!-- wp:heading --><h2 class="wp-block-heading">Agenda</h2><!-- /wp:heading -->';
const checklist = '<!-- wp:list --><ul class="wp-block-list">' +
    '<!-- wp:list-item --><li>☐ Chairs</li><!-- /wp:list-item -->' +
    '<!-- wp:list-item --><li>☑ Paper</li><!-- /wp:list-item --></ul><!-- /wp:list -->';

async function pattern(site, withTasks = false) {
    const tasks = '<!-- wp:wp-mem/checklist {"items":[{"id":"kit","text":"Pack kit","checked":true}]} /-->';
    return site.post('/wp/v2/blocks', { title, content: heading + checklist + (withTasks ? tasks : ''), status: 'publish' });
}

async function wrap(frame, label, ref) {
    await insert(frame, [paragraph('Before ' + label), ['block', { ref }], paragraph('After ' + label)]);
    await save(frame);
}

async function checkPage(body, name, text) {
    await expect(body.locator('p.wp-block-paragraph, h2, .wp-block-list > li')).toHaveText(['Before ' + name, text, '☐ Chairs', '☑ Paper', 'After ' + name]);
}

compare('#734 reuse a synced checklist through the block inserter', async ({ edit, site, read, active }) => {
    const { id: ref } = await pattern(site, active);
    for (const name of ['North', 'South']) {
        const id = await site.createPage(name);
        const { frame, canvas } = await edit(id);
        await insert(frame, [paragraph('Before ' + name)]);
        await frame.getByRole('button', { name: 'Block Inserter' }).click();
        const menu = frame.locator('.block-editor-inserter__menu');
        await menu.getByRole('searchbox', { name: 'Search' }).fill(title);
        await menu.getByRole('option', { name: title }).first().click();
        await expect(canvas.getByText('Agenda', { exact: true })).toBeVisible();
        await frame.evaluate(text => {
            wp.data.dispatch('core/block-editor').insertBlock(wp.blocks.createBlock('core/paragraph', { content: text }), 2);
        }, 'After ' + name);
        await save(frame);
        const reopened = await edit(id);
        expect((await blocks(reopened.frame))[1]).toMatchObject({ name: 'core/block', ref });
        const body = await read(id);
        await checkPage(body, name, 'Agenda');
        if (active) await expect(body.getByRole('checkbox', { name: 'Pack kit' })).toBeChecked();
    }
});

compare('#735 detach one copy and update the other two through a linked pattern', async ({ site, edit, read, active }) => {
    const { id: ref } = await pattern(site);
    const ids = [];
    for (const name of ['West', 'East', 'Local']) {
        const id = await site.createPage(name);
        ids.push(id);
        await wrap((await edit(id)).frame, name, ref);
    }
    const local = await edit(ids[2]);
    await expect(local.canvas.getByText('Agenda', { exact: true })).toBeVisible();
    await local.frame.evaluate(() => {
        const clientId = wp.data.select('core/block-editor').getBlockOrder()[1];
        wp.data.dispatch('core/block-editor').selectBlock(clientId);
    });
    await local.frame.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Options' }).click();
    await local.frame.getByRole('menuitem', { name: /Detach/ }).click();
    await local.frame.getByRole('button', { name: 'Detach', exact: true }).click();
    await expect.poll(async () => (await blocks(local.frame))[1].name).toBe('core/heading');
    await change(local.frame, [1], { content: 'Local only' });
    await save(local.frame);
    const linked = await edit(ids[0]);
    await expect(linked.canvas.getByText('Agenda', { exact: true })).toBeVisible();
    await linked.frame.evaluate(() => {
        const clientId = wp.data.select('core/block-editor').getBlockOrder()[1];
        wp.data.dispatch('core/block-editor').selectBlock(clientId);
    });
    await linked.frame.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Edit original' }).click();
    await expect.poll(() => linked.frame.evaluate(() => wp.data.select('core/editor').getCurrentPostId())).toBe(ref);
    await change(linked.frame, [0], { content: 'New agenda' });
    await save(linked.frame);
    expect((await site.api('GET', '/wp/v2/blocks/' + ref + '?context=edit')).content.raw).toContain('New agenda');
    for (const [index, name] of ['West', 'East', 'Local'].entries()) {
        const reader = active ? await site.login('reader') : await site.visitor();
        await checkPage(await read(ids[index], reader), name, index === 2 ? 'Local only' : 'New agenda');
    }
});

compare('#740 page patterns insert independent designs', async ({ site, edit, read, active }) => {
    const pages = [];
    for (const person of ['Robin', 'Alex']) {
        const id = await site.createPage(person + ' profile');
        pages.push(id);
        const { frame, canvas } = await edit(id);
        await frame.getByRole('button', { name: 'Block Inserter' }).click();
        const menu = frame.locator('.block-editor-inserter__menu');
        await menu.getByRole('tab', { name: 'Patterns' }).click();
        await menu.getByRole('tab', { name: 'Pages', exact: true }).click();
        const designs = menu.getByRole('listbox', { name: 'Pages' });
        await expect(designs.getByRole('option', { name: 'Coming Soon' })).toBeVisible();
        const bio = designs.getByRole('option', { name: 'Page Bio' });
        await bio.hover();
        await bio.click();
        const name = canvas.locator('h2', { hasText: 'Lorem' });
        await expect(name).toBeVisible();
        await name.fill(person);
        await save(frame);
        const reopened = await edit(id);
        await expect(reopened.canvas.locator('h2')).toHaveText(person);
        await expect(reopened.canvas.locator('.wp-block-column')).toHaveCount(2);
    }
    for (const [i, id] of pages.entries()) {
        const body = await read(id);
        await expect(body.locator('h2')).toHaveText(i === 0 ? 'Robin' : 'Alex');
        await expect(body.locator('.wp-block-column')).toHaveCount(2);
        await expect(body.locator('.wp-block-image img')).toHaveJSProperty('complete', true);
        await expect.poll(() => body.locator('.wp-block-image img').evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
        const [portrait, bio] = await body.locator('.wp-block-column').evaluateAll(nodes => nodes.map(n => n.getBoundingClientRect().x));
        if (active && portrait === bio) difference('Workspace stacks the profile design and strips its social icons.');
        else expect(portrait).toBeLessThan(bio);
        await expect(body.locator('.wp-block-social-links svg')).toHaveCount(active ? 0 : 3);
    }
});
