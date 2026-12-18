import { test, expect, saveEditor } from './fixtures.mjs';
import { PNG_BYTES, PDF_BYTES, VIDEO_BYTES, WAV_BYTES } from './media.mjs';

const route = slug => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';
const write = (site, slug, input) => site.post(route(slug), { input });

// A block can render on the front end but fail Gutenberg validation on the
// next edit. Check the actual editor after a fresh HTTP request.
async function openBlocks(site, page, id, expected) {
    await site.editor(page, id);
    const blocks = await page.evaluate(() => {
        const simplify = block => ({
            name: block.name,
            valid: block.isValid,
            children: block.innerBlocks.map(simplify),
            ...(block.isValid ? {} : {
                stored: block.originalContent,
                expected: wp.blocks.getSaveContent(block.name, block.attributes, block.innerBlocks),
            }),
        });
        return wp.data.select('core/block-editor').getBlocks().map(simplify);
    });
    const check = items => {
        for (const block of items) {
            expect.soft(block.valid, JSON.stringify(block, null, 2)).toBe(true);
            check(block.children);
        }
    };
    check(blocks);
    expect(blocks.map(block => block.name)).toEqual(expected);
}

test('#5 opens ability-authored blocks and references in Gutenberg without recovery', async ({ site, page }) => {
    const { id: pageId } = await write(site, 'create-document', { title: 'Release notes' });
    const { id: targetPageId } = await write(site, 'create-document', { title: 'Next release' });
    for (const block of [
        { type: 'heading', level: 2, text: 'Weekly update', anchor: 'weekly' },
        { type: 'paragraph', text: 'Project notes' },
        { type: 'list', items: ['Review', 'Revise'] },
        { type: 'checklist', checklistItems: [{ id: 'todo1', text: 'Sign off', checked: false }] },
        { type: 'details', summary: 'Past decisions', body: ['Weekly demos'] },
        { command: '/quote', text: 'Ship small increments.', citation: 'Handbook' },
        { type: 'separator' },
        { type: 'callout', tone: 'warning', text: 'Release freeze' },
        { type: 'code', code: 'if (a < b) {\n  log("done");\n}' },
    ]) await write(site, 'insert-block', { pageId, ...block });
    await write(site, 'edit-table-block', {
        pageId, operation: 'create', head: [['Item', 'Count']], body: [['Test', '1']], caption: 'Counts',
    });
    for (const kind of ['page-link', 'button']) {
        await write(site, 'insert-page-reference', { pageId, targetPageId, kind, label: 'Next release' });
    }
    await openBlocks(site, page, pageId, [
        'core/heading', 'core/paragraph', 'core/list', 'wp-mem/checklist', 'core/details', 'core/quote',
        'core/separator', 'wp-mem/callout', 'core/code', 'core/table', 'core/navigation', 'core/buttons',
    ]);
    const result = await site.api('GET', route('get-document'), { 'input[pageId]': pageId });
    expect(result.html).toContain('Weekly update');
    expect(result.status).toBe('draft');
});

test('#16 opens ability-authored media in Gutenberg without recovery', async ({ site, page }) => {
    const { id: pageId } = await write(site, 'create-document', { title: 'Project media' });
    const upload = async (filename, bytes) => {
        const result = await write(site, 'upload-media', { pageId, filename, contentBase64: bytes.toString('base64') });
        return result.id;
    };
    const image = await upload('figure.png', PNG_BYTES);
    const second = await upload('photo.png', PNG_BYTES);
    const audio = await upload('interview.wav', WAV_BYTES);
    const video = await upload('demo.webm', VIDEO_BYTES);
    const file = await upload('instructions.pdf', PDF_BYTES);
    for (const block of [
        { kind: 'image', attachmentId: image, caption: 'A diagram' },
        { kind: 'gallery', attachmentIds: [image, second], columns: 2, caption: 'Gallery' },
        { kind: 'audio', attachmentId: audio },
        { kind: 'video', attachmentId: video },
    ]) await write(site, 'insert-media', { pageId, ...block });
    await write(site, 'attach-file', { pageId, attachmentId: file, label: 'Instructions', displayPreview: true });
    await openBlocks(site, page, pageId, ['core/image', 'core/gallery', 'core/audio', 'core/video', 'core/file']);
});

test('#25 keeps private titles out of references rendered on the public site', async ({ site }) => {
    const { id: pageId } = await write(site, 'create-document', { title: 'Release links', status: 'publish', public: true });
    const { id: targetPageId } = await write(site, 'create-document', { title: 'Confidential budget', status: 'private' });
    for (const kind of ['page-link', 'button']) {
        await write(site, 'insert-page-reference', { pageId, targetPageId, kind });
    }

    const visitor = await site.visitor();
    await visitor.goto('/?page_id=' + pageId);
    await expect(visitor.locator('.wp-block-button__link')).toHaveText('Restricted page');
    expect(await visitor.content()).not.toMatch(/confidential[ -]budget/i);
    const backlinks = await site.api('GET', route('get-backlinks'), { 'input[pageId]': targetPageId });
    expect(backlinks.count).toBe(1);
});

test('#27 opens a block link from an ability after a move and a normal Gutenberg save', async ({ site, page }) => {
    const { id: pageId } = await write(site, 'create-document', { title: 'Link target', status: 'publish', public: true });
    await write(site, 'insert-block', { pageId, type: 'paragraph', text: 'Intro' });
    const target = await write(site, 'insert-block', { pageId, type: 'paragraph', text: 'Second paragraph' });
    const { href } = await site.api('GET', route('get-block-link'), {
        'input[pageId]': pageId, 'input[blockId]': target.block.blockId,
    });
    await write(site, 'move-blocks', { pageId, blockRef: target.block.blockRef, toIndex: 0, version: target.version });

    const canvas = await site.editor(page, pageId);
    await canvas.locator('p', { hasText: 'Second paragraph' }).click();
    await page.keyboard.press('End');
    await page.keyboard.type(' updated');
    await saveEditor(page);
    const resolved = await site.api('GET', route('resolve-block-link'), { 'input[href]': href });
    expect(resolved).toMatchObject({ pageId, blockId: target.block.blockId, blockIndex: 0 });
    const visitor = await site.visitor();
    await visitor.goto(href);
    await expect(visitor.locator('#' + resolved.anchor)).toContainText('Second paragraph updated');
});

test('#45 edits an ability-created row in DataViews and reads its new revision back through the API', async ({ site, page }) => {
    const { database } = await write(site, 'create-database', { title: 'Bug queue' });
    const { record } = await write(site, 'create-record', {
        databaseId: database.id, title: 'Missing labels', fields: { status: 'To do' },
    });
    await site.open(page, 'database/' + database.id);
    const status = page.getByRole('button', { name: 'Edit Status for Missing labels' });
    await expect(status).toHaveText('To do');
    await status.click();
    const editor = page.locator('.wm-property');
    await editor.getByLabel('Status', { exact: true }).selectOption('Review');
    await editor.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(editor).toBeHidden();
    await expect(status).toHaveText('Review');

    const updated = await site.api('GET', route('get-record'), {
        'input[databaseId]': database.id, 'input[recordId]': record.id,
    });
    expect(updated.record.fields.status).toBe('Review');
    expect(updated.record.revision).toBeGreaterThan(record.revision);
    await write(site, 'update-record', {
        databaseId: database.id, recordId: record.id, revision: updated.record.revision, fields: { status: 'Done' },
    });
    await page.reload();
    await expect(status).toHaveText('Done');
});

test('#59 revokes an ability-issued link after browser redemption', async ({ site }) => {
    const { id: pageId } = await write(site, 'create-document', { title: 'Partner notes', status: 'private' });
    const { link, url } = await write(site, 'create-share-link', { pageId, level: 'view' });
    const reader = await site.login('reader');
    await reader.goto(url);
    await expect(reader.locator('article h1')).toHaveText('Partner notes');
    await site.api('DELETE', route('revoke-share-link') + '?input[pageId]=' + pageId + '&input[linkId]=' + link.id);
    await reader.reload();
    await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);
    await expect(reader.locator('#wm-content')).not.toContainText('Partner notes');
    await reader.goto(url);
    await expect(reader.locator('.wm-notifications')).toContainText(/revoked/i);
});

test('#42 keeps private ability creations out of another reader’s workspace and the public site', async ({ site, page }) => {
    const { database: vault } = await write(site, 'create-database', { title: 'Confidential planning' });
    const { database: team } = await write(site, 'create-database', { title: 'Team planning', visibility: 'workspace' });
    const { record: child } = await write(site, 'create-record', {
        databaseId: vault.id, title: 'Restricted by parent', visibility: 'workspace',
    });
    const { record: personal } = await write(site, 'create-record', { databaseId: team.id, title: 'Personal notes' });
    const { record: shared } = await write(site, 'create-record', {
        databaseId: team.id, title: 'Shared agenda', visibility: 'workspace',
    });
    expect([vault, team, child, personal, shared].map(item => item.postStatus))
        .toEqual(['private', 'publish', 'publish', 'private', 'publish']);

    await site.open(page, 'database/' + vault.id);
    await expect(page.locator('#wm-content')).toContainText(child.title);
    await site.open(page, 'database/' + team.id);
    await expect(page.locator('#wm-content')).toContainText(personal.title);

    const reader = await site.login('reader');
    await site.open(reader, 'database/' + team.id);
    await expect(reader.locator('#wm-content')).toContainText(shared.title);
    await expect(reader.locator('#wm-content')).not.toContainText(personal.title);
    await expect(reader.locator('#wm-sidebar')).toContainText(team.title);
    await expect(reader.locator('#wm-sidebar')).not.toContainText(vault.title);
    await site.open(reader, 'database/' + vault.id);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(reader.locator('#wm-content')).not.toContainText(child.title);

    const visitor = await site.visitor();
    for (const item of [vault, team, child, personal, shared]) {
        const type = item.dbId ? 'wp_mem_record' : 'wp_mem_db';
        const response = await visitor.request.get('/?post_type=' + type + '&p=' + item.id);
        expect(await response.text()).not.toContain(item.title);
        const api = await visitor.request.get('/?rest_route=/wp/v2/' + type + '/' + item.id);
        expect([401, 403, 404]).toContain(api.status());
        expect(await api.text()).not.toContain(item.title);
    }
});
