import { compare, difference, expect, insert, change, save } from './core-workflows.mjs';

const text = words => '<!-- wp:paragraph --><p>' + words + '</p><!-- /wp:paragraph -->';

async function hidden(site, id, marker) {
    const visitor = await site.visitor();
    const response = await visitor.goto('/?page_id=' + id);
    expect(response.status()).toBe(404);
    await expect(visitor.locator('body')).not.toContainText(marker);
}

compare('#737 publishing and unpublishing a page changes anonymous access', async ({ site, edit }) => {
    const id = await site.createPage('Open', text('Public schedule'));
    const other = await site.createPage('Staff', text('Internal schedule'), { status: 'private' });
    const guest = await site.visitor();
    await guest.goto('/?page_id=' + id);
    await expect(guest.locator('.wp-block-post-content')).toContainText('Public schedule');
    await hidden(site, other, 'Internal schedule');
    await site.post('/wp/v2/pages/' + id, { status: 'draft' });
    await hidden(site, id, 'Public schedule');
    const { canvas } = await edit(id);
    await expect(canvas.getByText('Public schedule', { exact: true })).toBeEditable();
});

compare('#738 a static site reflects saved changes without workspace controls', async ({ site, edit, server, active }) => {
    const next = await site.createPage('Dates', text('Tuesday'));
    const url = server.url + '/?page_id=' + next;
    const home = await site.createPage('Home', text('<a href="' + url + '">See dates</a>'));
    const other = await site.createPage('Staff', text('Staff notes'), { status: 'private' });
    await site.post('/wp/v2/settings', { show_on_front: 'page', page_on_front: home });
    const guest = await site.visitor();
    await guest.goto('/');
    await expect(guest.locator('header.wp-block-template-part')).toBeVisible();
    const bodyLink = guest.getByRole('link', { name: 'See dates' });
    if (active && !(await bodyLink.count())) {
        await expect(guest.locator('.wp-mem-restricted-link[aria-disabled=true]')).toHaveText('See dates');
        difference('The public body link is disabled. The same published destination works in the header.');
        await guest.locator('header').getByRole('link', { name: 'Dates' }).click();
    } else {
        await bodyLink.click();
    }
    await expect(guest).toHaveURL(url);
    await expect(guest.locator('.wp-block-post-content')).toHaveText('Tuesday');
    await expect(guest.locator('header').getByRole('link', { name: 'Staff' })).toHaveCount(0);
    await guest.locator('header .wp-block-site-title a').first().click();
    await expect(guest).toHaveURL(server.url + '/');
    await hidden(site, other, 'Staff notes');
    const { frame } = await edit(next);
    await change(frame, [0], { content: 'Wednesday' });
    await save(frame);
    await guest.goto(url);
    await expect(guest.locator('.wp-block-post-content')).toHaveText('Wednesday');
    await expect(guest.locator('#wpadminbar, #wp-mem-root, a.post-edit-link')).toHaveCount(0);
});

compare('#739 the shared header follows a Navigation edit on both pages', async ({ page, site, server }) => {
    const pages = [];
    for (const label of ['East', 'West']) {
        const id = await site.createPage(label, text(label + ' date'));
        pages.push({ label, id, type: 'page', kind: 'post-type', url: server.url + '/?page_id=' + id });
    }
    const custom = { label: 'Contact', kind: 'custom', url: server.url + '/?contact=1' };
    await page.goto('/wp-admin/site-editor.php');
    await page.waitForFunction(() => window.wp?.data?.select('core') && wp.blocks?.getBlockType('core/navigation'));
    const order = [pages[1], custom, pages[0]];
    const update = (links, id) => page.evaluate(async ({ links, id }) => {
        const { createBlock, serialize } = wp.blocks;
        const core = wp.data.dispatch('core');
        const menu = await core.saveEntityRecord('postType', 'wp_navigation', {
            id, title: 'Locations', status: 'publish',
            content: serialize(links.map(attrs => createBlock('core/navigation-link', attrs))),
        }, { throwOnError: true });
        if (!id) {
            const header = await wp.data.resolveSelect('core').getEntityRecord('postType', 'wp_template_part', 'ipsum//header');
            await core.saveEntityRecord('postType', 'wp_template_part', {
                id: header.id, content: serialize([createBlock('core/navigation', { ref: menu.id, overlayMenu: 'mobile' })]),
            }, { throwOnError: true });
        }
        return menu.id;
    }, { links, id });
    const nav = await update(order);
    const visitor = await site.visitor();
    async function check(links) {
        for (const item of pages) {
            await visitor.goto(item.url);
            await expect(visitor.locator('.wp-block-post-content')).toHaveText(item.label + ' date');
            const menu = visitor.locator('header nav');
            const entries = menu.getByRole('link');
            await expect(entries).toHaveText(links.map(l => l.label));
            expect(await entries.evaluateAll(nodes => nodes.map(n => n.href))).toEqual(links.map(l => l.url));
        }
    }
    await check(order);
    const menu = visitor.locator('header nav');
    await menu.getByRole('link', { name: 'East' }).press('Enter');
    await expect(visitor).toHaveURL(pages[0].url);
    await visitor.setViewportSize({ width: 390, height: 844 });
    await visitor.reload();
    await menu.getByRole('button', { name: /Open menu/i }).click();
    await visitor.getByRole('link', { name: 'West', exact: true }).filter({ visible: true }).first().click();
    await expect(visitor).toHaveURL(pages[1].url);
    await update(pages, nav);
    await visitor.setViewportSize({ width: 1440, height: 900 });
    await check(pages);
});

compare('#741 Buttons retain three distinct destinations after one edit', async ({ site, page, server, edit, read, active }) => {
    const target = await site.createPage('Visit', text('Arrival'));
    const urls = [server.url + '/?page_id=' + target, 'https://form.example.test/start', 'https://wordpress.org/'];
    const names = ['Visit page', 'Test form', 'Website'];
    const id = await site.createPage('Destinations');
    const { frame } = await edit(id);
    await insert(frame, [['buttons', {}, names.map((text, i) => ['button', { text, url: urls[i] }])]]);
    await save(frame);
    for (const target of ['https://form.example.test/**', 'https://wordpress.org/**']) {
        await page.route(target, route => route.fulfill({ contentType: 'text/html', body: '<p>Destination</p>' }));
    }
    const check = async () => {
        const reopened = await edit(id);
        await expect(reopened.canvas.locator('.wp-block-button__link')).toHaveText(names);
        for (const [i, name] of names.entries()) {
            for (const method of ['click', 'key']) {
                const link = (await read(id)).getByRole('link', { name, exact: true });
                await expect(link).toHaveAttribute('href', urls[i]);
                if (method === 'click') await link.click();
                else await link.press('Enter');
                if (active && i === 0) {
                    await expect(page.locator('.wm-doc-body p').first()).toHaveText('Arrival');
                    await expect(page).toHaveURL(urls[i] + '#/read/' + target);
                } else {
                    await expect(page).toHaveURL(urls[i]);
                    if (i === 0) await expect(page.locator('.wp-block-post-content')).toHaveText('Arrival');
                }
            }
        }
    };
    await check();
    const update = await edit(id);
    urls[1] = 'https://form.example.test/revised';
    await change(update.frame, [0, 1], { url: urls[1] });
    await save(update.frame);
    await check();
});
