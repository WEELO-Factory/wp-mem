import { copyFileSync } from 'node:fs';
import { join } from 'node:path';
import { test as base, expect } from './fixtures.mjs';

export { expect };

const test = base.extend({
    server: async ({ server }, use) => {
        copyFileSync(join(process.env.WP_MEM_E2E_ROOT, 'core.sqlite'), join(server.state, 'site.sqlite'));
        await use(server);
    },
});

export function difference(description) {
    const { annotations } = test.info();
    if (!annotations.some(item => item.description === description)) {
        annotations.push({ type: 'reader difference', description });
    }
}

export function compare(name, verify) {
    for (const active of [false, true]) {
        test(name + (active ? ' with wp-mem' : ' in core'), async ({ site, page, server }) => {
            test.setTimeout(90_000);
            if (active) await site.post('/wp/v2/plugins/wp-mem/wp-mem', { status: 'active' });
            const plugins = await site.api('GET', '/wp/v2/plugins?status=active');
            expect(plugins.map(p => p.plugin)).toEqual(active ? ['wp-mem/wp-mem'] : []);
            const themes = await site.api('GET', '/wp/v2/themes?status=active');
            expect(themes.map(t => t.stylesheet)).toEqual(['ipsum']);

            async function edit(id) {
                if (active) await site.open(page, 'edit/' + id);
                else await site.editor(page, id);
                const frame = active
                    ? await (await page.locator('iframe.wm-editor').elementHandle()).contentFrame()
                    : page.mainFrame();
                const canvas = frame.frameLocator('iframe[name="editor-canvas"]');
                await expect(canvas.locator('.is-root-container')).toBeVisible({ timeout: 20_000 });
                await frame.waitForFunction(postId => window.wp?.data?.select('core/editor')?.getCurrentPostId() === postId, id);
                return { frame, canvas };
            }

            async function read(id, reader = page) {
                if (active) await site.open(reader, 'read/' + id);
                else await reader.goto('/?page_id=' + id);
                const body = reader.locator(active ? '.wm-doc-body' : '.wp-block-post-content');
                await expect(body).toBeVisible();
                return body;
            }

            await verify({ active, site, page, server, edit, read });
        });
    }
}

export const paragraph = (content, attrs = {}) => ['paragraph', { content, ...attrs }];

export async function insert(frame, blocks) {
    await frame.evaluate(rows => {
        const build = ([name, attrs = {}, children = []]) =>
            wp.blocks.createBlock('core/' + name, attrs, children.map(build));
        wp.data.dispatch('core/block-editor').resetBlocks(rows.map(build));
    }, blocks);
}

export async function save(frame) {
    await frame.waitForFunction(() => wp.data.select('core/editor').isEditedPostDirty());
    await frame.evaluate(async () => {
        await wp.data.dispatch('core/editor').savePost();
        if (!wp.data.select('core/editor').didPostSaveRequestSucceed()) throw new Error('Editor save failed');
    });
}

export async function change(frame, path, attrs) {
    await frame.evaluate(({ path, attrs }) => {
        const blocks = wp.data.select('core/block-editor');
        const id = path.reduce((parent, index) => blocks.getBlockOrder(parent)[index], '');
        if (!id) throw new Error('Missing editor block at ' + path.join('.'));
        wp.data.dispatch('core/block-editor').updateBlockAttributes(id, attrs);
    }, { path, attrs });
}

export async function published(site, id) {
    const visitor = await site.visitor();
    await visitor.goto('/?page_id=' + id);
    const body = visitor.locator('.wp-block-post-content');
    await expect(body).toBeVisible();
    return body;
}

export async function blocks(frame) {
    return frame.evaluate(() => wp.data.select('core/block-editor').getBlocks().map(b => ({
        name: b.name, valid: b.isValid, ref: b.attributes.ref,
    })));
}
