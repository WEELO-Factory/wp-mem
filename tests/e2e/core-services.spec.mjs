import { copyFileSync, mkdirSync, renameSync, symlinkSync, writeFileSync } from 'node:fs';
import { join, basename } from 'node:path';
import { compare, expect, insert, paragraph, change, save } from './core-workflows.mjs';

compare('#736 provider and generic embeds preserve their sources and allow replacement', async ({ edit, read, page, site, server }) => {
    writeFileSync(join(server.state, 'oembed'), '');
    const youtube = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
    const vimeo = 'https://vimeo.com/76979871';
    const invalid = 'https://vimeo.com/000000000';
    const id = await site.createPage('Videos');
    const offline = reader => reader.route(/^https:\/\/(www\.youtube|player\.vimeo)\.com\//, route =>
        route.fulfill({ contentType: 'text/html', body: '<p>Player</p>' }));
    await offline(page);
    const { frame } = await edit(id);
    const attrs = await frame.evaluate(() => {
        const types = wp.blocks.getBlockVariations('core/embed');
        if (!types.some(t => t.name === 'vimeo')) throw new Error('Missing Vimeo');
        return types.find(t => t.name === 'youtube').attributes;
    });
    await insert(frame, [paragraph('Before'), ['embed', { ...attrs, url: youtube }], ['embed', { url: vimeo }], paragraph('After')]);
    await expect(frame.frameLocator('iframe[name="editor-canvas"]').locator('.wp-block-embed iframe')).toHaveCount(2);
    await save(frame);
    const verify = async () => {
        const { frame, canvas } = await edit(id);
        const previews = canvas.locator('.wp-block-embed iframe');
        await expect(previews).toHaveCount(2);
        for (const preview of await previews.all()) {
            await expect(preview).toBeVisible();
            expect(await preview.evaluate(el => el.clientWidth <= el.ownerDocument.documentElement.clientWidth)).toBe(true);
        }
        expect(await frame.evaluate(() => wp.data.select('core/block-editor').getBlocks()
            .filter(b => b.name === 'core/embed').map(b => b.attributes.url))).toEqual([youtube, vimeo]);
        const visitor = await site.visitor();
        await offline(visitor);
        await visitor.goto('/?page_id=' + id);
        const players = visitor.locator('.wp-block-embed iframe');
        await expect(players).toHaveCount(2);
        await expect(players.first()).toHaveAttribute('src', /youtube\.com\/embed\/aqz-KE-bpKQ/);
        await expect(players.last()).toHaveAttribute('src', /player\.vimeo\.com\/video\/76979871/);
        const body = await read(id);
        await expect(body).toContainText('Before');
        await expect(body).toContainText('After');
        const embeds = body.locator('.wp-block-embed iframe');
        await expect(embeds).toHaveCount(2);
        await expect(embeds.first()).toHaveAttribute('src', /youtube\.com\/embed\/aqz-KE-bpKQ/);
        await expect(embeds.last()).toHaveAttribute('src', /player\.vimeo\.com\/video\/76979871/);
        for (const player of await embeds.all()) await expect(player.contentFrame().locator('p')).toHaveText('Player');
        for (const width of [1440, 390]) {
            await visitor.setViewportSize({ width, height: 900 });
            await page.setViewportSize({ width, height: 900 });
            for (const player of [...await players.all(), ...await embeds.all()]) {
                await expect(player).toBeVisible();
                const rect = await player.boundingBox();
                expect(rect.x).toBeGreaterThanOrEqual(0);
                expect(rect.x + rect.width).toBeLessThanOrEqual(width);
            }
        }
        await page.setViewportSize({ width: 1440, height: 900 });
    };
    await verify();
    const update = await edit(id);
    await change(update.frame, [2], { url: invalid });
    await save(update.frame);
    const fallback = await read(id);
    await expect(fallback.locator('iframe')).toHaveCount(1);
    await expect(fallback).toContainText(invalid);
    await expect(fallback).toContainText('Before');
    await expect(fallback).toContainText('After');
    const retry = await edit(id);
    await change(retry.frame, [2], { url: vimeo });
    await save(retry.frame);
    await verify();
});

compare('#745 the installer adds an inactive package and denies subscribers', async ({ site, server, page }) => {
    const root = process.env.WP_MEM_E2E_ROOT;
    const name = basename(server.state);
    const plugins = join(root, 'wordpress/wp-content/uploads', name, 'plugins');
    mkdirSync(plugins, { recursive: true });
    writeFileSync(join(server.state, 'installer'), '');
    symlinkSync(join(root, 'wordpress/wp-content/plugins/wp-mem'), join(plugins, 'wp-mem'), 'dir');
    copyFileSync(join(import.meta.dirname, '.cache/two-factor.0.17.0.zip'), join(server.state, name + '.zip'));
    const path = '/wp-admin/plugin-install.php?tab=search&type=term&s=two-factor';
    await page.goto(path);
    const card = page.locator('.plugin-card-two-factor');
    await card.getByRole('link', { name: /More information about Two Factor/ }).click();
    const details = page.frameLocator('#TB_iframeContent').locator('body');
    await expect(details).toContainText('Two Factor');
    await expect(details).toContainText('0.17.0');
    await expect(details).toContainText('WordPress.org');
    await page.locator('#TB_closeWindowButton').click();
    await card.locator('.install-now').click();
    await expect(card.locator('.activate-now')).toBeVisible();
    await page.goto('/wp-admin/plugins.php');
    await page.reload();
    await expect(page.locator('tr[data-slug="two-factor"].inactive')).toBeVisible();
    const list = async () => (await site.api('GET', '/wp/v2/plugins')).map(p => [p.plugin, p.status]);
    const before = await list();
    expect(before).toContainEqual(['two-factor/two-factor', 'inactive']);
    const user = await site.login('reader');
    expect((await user.goto(path)).status()).toBe(403);
    await expect(user.locator('.install-now')).toHaveCount(0);
    expect(await list()).toEqual(before);
    renameSync(join(plugins, 'two-factor'), join(server.state, 'removed-two-factor'));
    expect(await list()).not.toContainEqual(['two-factor/two-factor', 'inactive']);
});
