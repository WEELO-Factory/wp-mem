import { compare, expect, change, save } from './core-workflows.mjs';

const content = (a, b) => [a, b].map(t => '<!-- wp:paragraph --><p>' + t + '</p><!-- /wp:paragraph -->').join('\n\n');
const get = (site, id) => site.api('GET', '/wp/v2/pages/' + id + '?context=edit');

async function fetchPage(client, id, updates) {
    return client.evaluate(async ({ id, updates }) => {
        try {
            const row = await wp.apiFetch({
                path: '/wp/v2/pages/' + id + '?context=edit',
                ...(updates ? { method: 'POST', data: updates } : {}),
            });
            return { id: row.id, title: row.title.raw, body: row.content.raw };
        } catch (error) {
            return { status: error.data?.status, code: error.code };
        }
    }, { id, updates });
}

async function subscriber(site) {
    const user = await site.login('reader');
    await user.goto('/wp-admin/profile.php');
    await user.waitForFunction(() => typeof window.wp?.apiFetch === 'function');
    return user;
}

compare('#742 REST and editor share one draft and reject unauthorized access', async ({ edit, site }) => {
    const { id } = await site.post('/wp/v2/pages', { title: 'Packing list', status: 'draft', content: content('Tent', 'Pegs') });
    const first = await get(site, id);
    expect(first.title.raw).toBe('Packing list');
    expect(first.status).toBe('draft');
    await expect((await edit(id)).canvas.locator('p.wp-block-paragraph')).toHaveText(['Tent', 'Pegs']);
    await site.post('/wp/v2/pages/' + id, { content: first.content.raw.replace('Tent', 'Shelter') });
    const { frame, canvas } = await edit(id);
    await expect(canvas.locator('p.wp-block-paragraph')).toHaveText(['Shelter', 'Pegs']);
    await change(frame, [1], { content: 'Stakes' });
    await save(frame);
    const saved = await get(site, id);
    expect(saved.id).toBe(id);
    expect(saved.content.raw).toMatch(/<p>Shelter<\/p>[\s\S]*<p>Stakes<\/p>/);
    const guest = await site.visitor();
    const response = await guest.request.get('/?rest_route=/wp/v2/pages/' + id);
    expect([401, 403, 404]).toContain(response.status());
    expect(await response.text()).not.toMatch(/Shelter|Stakes|Packing list/);
    const reader = await subscriber(site);
    const denied = await fetchPage(reader, id, { content: 'Attempted edit' });
    expect(denied.status).toBe(403);
    expect((await get(site, id)).content.raw).toBe(saved.content.raw);
});

compare('#743 WordPress apiFetch reads and updates the page resource with capability checks', async ({ edit, page, site }) => {
    const id = await site.createPage('Agenda', content('One', 'Two'), { status: 'draft' });
    await page.goto('/wp-admin/post.php?post=' + id + '&action=edit');
    const before = await fetchPage(page, id);
    expect(before).toMatchObject({ id, title: 'Agenda' });
    expect(before.body).toMatch(/<p>One<\/p>[\s\S]*<p>Two<\/p>/);
    const changed = { ...before, title: 'Revised agenda' };
    expect(await fetchPage(page, id, { title: changed.title })).toEqual(changed);
    expect(await fetchPage(page, id)).toEqual(changed);
    const { frame, canvas } = await edit(id);
    await expect(canvas.locator('p.wp-block-paragraph')).toHaveText(['One', 'Two']);
    expect(await frame.evaluate(() => wp.data.select('core/editor').getEditedPostAttribute('title'))).toBe(changed.title);
    const reader = await subscriber(site);
    expect(await fetchPage(reader, id, { title: 'Blocked' })).toMatchObject({ status: 403 });
    expect(await fetchPage(frame, id)).toEqual(changed);
});

compare('#744 Connectors shows service setup to administrators only', async ({ page, site }) => {
    const path = '/wp-admin/options-connectors.php';
    await page.goto(path);
    await expect(page.getByRole('heading', { name: 'Connectors', exact: true }).first()).toBeVisible();
    const services = page.locator('#wpbody-content').getByRole('group');
    await expect(services.getByRole('heading')).toHaveText(['Akismet Anti-spam', 'Anthropic', 'Google', 'OpenAI']);
    await expect(services.getByRole('button')).toHaveText(['Activate', 'Install', 'Install', 'Install']);
    await expect(page.getByRole('link', { name: 'search the plugin directory' })).toBeVisible();
    const user = await site.login('reader');
    const denied = await user.goto(path);
    expect(denied.status()).toBe(403);
    await expect(user.getByRole('heading', { name: 'Connectors' })).toHaveCount(0);
});
