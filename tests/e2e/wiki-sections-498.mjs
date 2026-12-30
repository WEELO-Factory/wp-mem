import { execFileSync } from 'node:child_process';
import { test, expect } from './fixtures.mjs';

function wikiSectionMeta(server, pageId) {
    const php = [
        "$_SERVER['HTTP_HOST'] = '127.0.0.1';",
        "$_SERVER['SERVER_PORT'] = '80';",
        "$_SERVER['REQUEST_URI'] = '/';",
        "require 'wordpress/wp-load.php';",
        'echo (string) get_post_meta( (int) $argv[1], \'_wp_mem_wiki_category\', true );',
    ].join('\n');
    return execFileSync('php', ['-r', php, String(pageId)], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: server.state },
        encoding: 'utf8',
    }).trim();
}

async function handbooks(site) {
    const meta = { _wp_mem_wiki_home: true };
    const support = await site.createPage('Support', '', { meta });
    const engineering = await site.createPage('Engineering', '', { meta });
    await site.post('/wp-mem/v1/wiki/sections', {
        root_page_id: support, action: 'rename', section_key: 'guides', label: 'Escalations',
    });
    return { support, engineering };
}

async function saveClassicPage(page, button = '#publish') {
    await Promise.all([page.waitForNavigation(), page.locator(button).click()]);
    await expect(page.locator('#message')).toBeVisible();
}

export async function checkClassicIndexSections(page, site, guideId, rootId) {
    const root = page.locator('[data-wp-mem-wiki-index]');
    const picker = root.getByLabel('Section for Deployment Guide', { exact: true });
    const feedback = root.locator('[data-wp-mem-wiki-feedback]');
    const denyOnce = () => page.route(
        url => (url.searchParams.get('rest_route') || url.pathname).endsWith(`/wiki/pages/${guideId}/section`),
        route => route.fulfill({ status: 403, json: { message: 'Section change denied.' } }),
        { times: 1 }
    );
    let context;
    await test.step('Both the original PHP row and rows rebuilt after a successful change', async () => {
        // must revert a failed choice and allow another attempt.
        await expect(picker).toHaveValue('guides');
        await denyOnce();
        await picker.selectOption('decisions');
        await expect(feedback).toHaveText('Section change denied.');
        await expect(picker).toHaveValue('guides');
        await expect(picker).toBeEnabled();
        await picker.selectOption('policies');
        await expect(feedback).toHaveText('Page section updated.');
        await expect(picker).toHaveValue('policies');
        await denyOnce();
        await picker.selectOption('');
        await expect(feedback).toHaveText('Section change denied.');
        await expect(picker).toHaveValue('policies');
        await expect(picker).toBeEnabled();

        context = await page.context().browser().newContext({
            javaScriptEnabled: false, storageState: await page.context().storageState(),
        });
        try {
            const plain = await context.newPage();
            await plain.goto(page.url());
            const row = plain.locator(`[data-wp-mem-wiki-row="${guideId}"]`);
            const section = row.getByLabel('Section for Deployment Guide', { exact: true });
            await expect(section).toHaveValue('policies');
            await section.selectOption('guides');
            await row.getByRole('button', { name: 'Save section', exact: true }).click();
            await expect(plain.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Page section updated.');
            expect(new URL(plain.url()).searchParams.get('root_page_id')).toBe(String(rootId));
            await expect(section).toHaveValue('guides');
            await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
            const doc = await site.api('GET', `/wp-mem/v1/document/${guideId}`);
            expect(doc.wiki.section).toBe('guides');
            expect(doc.wiki.reviewNote).toBe('Checked for Q2 release');
        } finally {
            await context.close();
        }
    });
}

export async function checkSectionMoves(page, site, server) {
    const { support, engineering } = await handbooks(site);
    await test.step('An ordinary block editor save preserves a newer section on the same page', async () => {
        const id = await site.createPage('Triage', '', { parent: support, meta: { _wp_mem_wiki_category: 'guide' } });
        const { meta } = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);
        expect(meta._wp_mem_wiki_category).toBe('guide');
        await site.post(`/wp-mem/v1/wiki/pages/${id}/section`, { section: 'decisions' });
        await site.post(`/wp/v2/pages/${id}`, { title: 'Triage updated', meta });
        const doc = await site.api('GET', `/wp-mem/v1/document/${id}`);
        expect(doc.title).toBe('Triage updated');
        expect(doc.wiki.section).toBe('decisions');
    });
    await test.step('Gutenberg cannot replay the previous section when changing parents', async () => {
        const id = await site.createPage('Escalation process', '', { parent: support, meta: { _wp_mem_wiki_category: 'guide' } });
        const { meta } = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);
        expect(meta).not.toHaveProperty('_wp_mem_wiki_sections');
        expect(meta).not.toHaveProperty('_wp_mem_wiki_section_home');
        await site.post(`/wp/v2/pages/${id}`, { parent: engineering, meta });
        const doc = await site.api('GET', `/wp-mem/v1/document/${id}`);
        expect(doc.wiki.rootPageId).toBe(engineering);
        expect(doc.wiki.section).toBeNull();
    });

    server.enableClassicEditor();
    const id = await site.createPage('On call', '', { parent: engineering, meta: { _wp_mem_wiki_category: 'guide' } });
    await page.goto(`/wp-admin/post.php?post=${id}&action=edit`);
    const section = page.locator('#wp-mem-wiki-category');
    await expect(section).toHaveValue('guide');
    await site.post(`/wp-mem/v1/wiki/pages/${id}/section`, { section: 'policies' });
    await page.locator('#title').fill('Revised on call');
    await saveClassicPage(page);
    await expect(section).toHaveValue('policy');
    await section.selectOption('guide');
    await saveClassicPage(page);
    await expect(section).toHaveValue('guide');
    await page.locator('#parent_id').selectOption(String(support));
    await saveClassicPage(page);
    await expect(section).toHaveValue('');
    await section.selectOption('guide');
    await saveClassicPage(page);
    await expect(section.locator('option:checked')).toHaveText('Escalations');
    await page.locator('#parent_id').selectOption({ label: '(no parent)' });
    await saveClassicPage(page);
    await expect(page.locator('[name="wp_mem_wiki_section_home"]')).toHaveValue('0');
    await saveClassicPage(page);
    await page.locator('#parent_id').selectOption(String(engineering));
    await saveClassicPage(page);
    await expect(section).toHaveValue('');
    await section.selectOption('policy');
    await saveClassicPage(page);
    await expect(section).toHaveValue('policy');
    await section.selectOption('');
    await saveClassicPage(page);
    await expect(section).toHaveValue('');
}

export async function checkPrivateSectionSave(site, server) {
    server.enableClassicEditor();
    const writer = await site.post('/wp/v2/users', {
        username: 'contributor498', email: 'writer498@example.test', password: process.env.WP_MEM_E2E_PASSWORD, roles: ['page_writer'],
    });
    const home = await site.createPage('Private handbook', '', { status: 'private', meta: { _wp_mem_wiki_home: true } });
    await site.post('/wp-mem/v1/wiki/sections', { root_page_id: home, action: 'add', label: 'Secret Minutes' });
    const id = await site.createPage('Draft note', '', { status: 'draft', author: writer.id, parent: home });
    await site.post(`/wp-mem/v1/wiki/pages/${id}/section`, { section: 'secret-minutes' });
    const page = await site.login('contributor498');
    await page.goto(`/wp-admin/post.php?post=${id}&action=edit`);
    const box = page.locator('[data-wp-mem-wiki-metabox]');
    await expect(box).toBeVisible();
    await expect(box).not.toContainText('Secret Minutes');
    await expect(page.locator('#parent_id option:checked')).toHaveText('Keep current parent');
    await expect(page.locator('#parent_id')).not.toContainText('Private handbook');
    await page.locator('#title').fill('Revised draft');
    await saveClassicPage(page, '#save-post');
    const nonce = await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    const readDraft = async () => {
        const response = await page.request.get('/', {
            params: { rest_route: `/wp-mem/v1/document/${id}` },
            headers: { 'X-WP-Nonce': nonce },
        });
        expect(response.ok()).toBeTruthy();
        return response.json();
    };
    const doc = await readDraft();
    expect(doc.title).toBe('Revised draft');
    expect(doc.parentId).toBe(0);
    expect((await site.api('GET', `/wp/v2/pages/${id}?context=edit`)).parent).toBe(home);
    expect(wikiSectionMeta(server, id)).toBe('secret-minutes');
    await expect(box.locator('#wp-mem-wiki-category')).toHaveCount(0);
    await box.locator('[data-wp-mem-wiki-action="verified"]').click();
    await expect(box.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    expect(wikiSectionMeta(server, id)).toBe('secret-minutes');
    const response = await page.request.get('/', {
        params: { rest_route: `/wp/v2/pages/${id}`, context: 'edit' }, headers: { 'X-WP-Nonce': nonce },
    });
    await expect(response).toBeOK();
    expect((await response.json()).meta).not.toHaveProperty('_wp_mem_wiki_category');
    const denied = await page.request.post('/', {
        params: { rest_route: `/wp/v2/pages/${id}` }, headers: { 'X-WP-Nonce': nonce },
        data: { meta: { _wp_mem_wiki_category: '' } },
    });
    expect(denied.status()).toBe(403);
    expect(wikiSectionMeta(server, id)).toBe('secret-minutes');
}

export async function checkSectionRestore({ site, page }) {
    const { support, engineering } = await handbooks(site);
    const assigned = await site.createPage('Assigned page', '', { parent: support });
    const legacy = await site.createPage('Legacy page', '', { parent: support, meta: { _wp_mem_wiki_category: 'guide' } });
    const ability = (slug, input) => site.post(`/wp-abilities/v1/abilities/wp-mem/${slug}/run`, { input });
    const review = await ability('review-wiki-page', {
        pageId: assigned, status: 'verified', section: 'guides', category: 'guide',
    });
    expect(review.page.sectionLabel).toBe('Escalations');
    const { snapshotId } = await ability('create-workspace-backup', { storePrivate: true });
    const restore = async (duplicateHandling) => {
        const options = { snapshotId, duplicateHandling };
        const { confirmationToken } = await ability('validate-workspace-backup', options);
        const result = await ability('restore-workspace-backup', { ...options, confirmationToken, confirm: true });
        expect(result.status).toBe('completed');
        return result.idMap.pages;
    };
    const ids = await restore('skip');
    for (const id of [ids[assigned], ids[legacy]]) {
        await site.post(`/wp/v2/pages/${id}`, { parent: ids[engineering] });
        await site.post(`/wp-mem/v1/wiki/pages/${id}/section`, { section: 'guides' });
    }
    await restore('skip');
    const skipped = await site.api('GET', `/wp-mem/v1/document/${ids[assigned]}`);
    expect(skipped.wiki.rootPageId).toBe(ids[engineering]);
    expect(skipped.wiki.sectionLabel).toBe('Guides');
    await restore('update');
    const updated = await site.api('GET', `/wp-mem/v1/document/${ids[legacy]}`);
    expect(updated.wiki.rootPageId).toBe(ids[support]);
    expect(updated.wiki.sectionLabel).toBe('Escalations');
    await site.open(page, `read/${ids[legacy]}`);
    await expect(page.locator('[data-wp-mem-doc-wiki]')).toContainText('Escalations');
}
