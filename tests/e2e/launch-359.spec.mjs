import { test, expect, saveEditor, openAccountMenu } from './fixtures.mjs';
import { PNG_BYTES } from './media.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

async function restClient(page) {
    const res = await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    await expect(res).toBeOK();
    const nonce = await res.text();

    async function raw(method, path, data = {}) {
        const [route, query] = path.split('?');
        const params = { rest_route: route, ...Object.fromEntries(new URLSearchParams(query)) };
        return page.request.fetch('/', {
            method,
            headers: { 'X-WP-Nonce': nonce },
            ...(method === 'GET' ? { params: { ...params, ...data } } : { params, data }),
        });
    }

    async function json(method, path, data = {}) {
        const response = await raw(method, path, data);
        if (!response.ok()) {
            throw new Error(method + ' ' + path + ': ' + response.status() + ' ' + (await response.text()).slice(0, 600));
        }
        return response.json();
    }

    async function uploadUnattached(filename, bytes) {
        const response = await page.request.fetch('/', {
            method: 'POST',
            params: { rest_route: '/wp/v2/media' },
            headers: {
                'X-WP-Nonce': nonce,
                'Content-Disposition': 'attachment; filename="' + filename + '"',
                'Content-Type': 'image/png',
            },
            data: bytes,
        });
        if (!response.ok()) {
            throw new Error('Upload media failed: ' + response.status() + ' ' + (await response.text()).slice(0, 600));
        }
        return response.json();
    }

    return { raw, json, post: (path, data) => json('POST', path, data), get: (path, data) => json('GET', path, data), uploadUnattached };
}

async function createUser(site, username, role = 'editor', name = username) {
    const user = await site.post('/wp/v2/users', {
        username,
        email: username + '@example.test',
        password: process.env.WP_MEM_E2E_PASSWORD,
        name,
        roles: [role],
    });
    expect(user.id).toBeGreaterThan(0);
    return user;
}

test('#359 previews, cancels, then confirms ownership transfer in the workspace and lets the successor edit transferred work', async ({ site, page }) => {
    const departing = await createUser(site, 'departing359a', 'editor', 'Departing Alice');
    const successor = await createUser(site, 'successor359a', 'editor', 'Successor Ben');
    const other = await createUser(site, 'other359a', 'editor', 'Other Cara');

    const departingPage = await site.login(departing.username);
    const departingApi = await restClient(departingPage);

    const parent = await departingApi.post('/wp/v2/pages', {
        title: 'Handoff Parent',
        content: '<!-- wp:paragraph --><p>Private parent notes.</p><!-- /wp:paragraph -->',
        status: 'private',
    });
    const child = await departingApi.post('/wp/v2/pages', {
        title: 'Handoff Child',
        content: '<!-- wp:paragraph --><p>Nested child plan.</p><!-- /wp:paragraph -->',
        status: 'private',
        parent: parent.id,
    });
    const attached = await departingApi.post(abilityRoute('upload-media'), {
        input: { pageId: parent.id, filename: 'handoff-diagram.png', contentBase64: PNG_BYTES.toString('base64') },
    });
    const unassociated = await departingApi.uploadUnattached('scratch-unattached.png', PNG_BYTES);
    const dbRes = await departingApi.post('/wp-mem/v1/databases', { title: 'Handoff DB', visibility: 'private' });
    const dbId = dbRes.database.id;
    const recRes = await departingApi.post('/wp-mem/v1/databases/' + dbId + '/records', {
        title: 'Handoff Task',
        visibility: 'private',
        fields: { status: 'In progress' },
    });
    const recordId = recRes.record.id;

    const otherPage = await site.login(other.username);
    const otherApi = await restClient(otherPage);
    const unaffected = await otherApi.post('/wp/v2/pages', {
        title: 'Unaffected Author Doc',
        content: '<!-- wp:paragraph --><p>Must not move.</p><!-- /wp:paragraph -->',
        status: 'private',
    });

    await site.open(page);
    const launcher = (await openAccountMenu(page)).getByRole('menuitem', { name: 'Transfer ownership' });
    await expect(launcher).toBeVisible();
    await launcher.click();

    const modal = page.getByRole('dialog', { name: 'Transfer workspace ownership' });
    await expect(modal).toBeVisible();
    await modal.getByLabel('Departing member').selectOption(String(departing.id));
    await modal.getByLabel('New owner (successor)').selectOption(String(successor.id));
    await modal.getByRole('button', { name: 'Preview transfer' }).click();

    await expect(modal.locator('.wm-ownership-preview')).toBeVisible();
    await expect(modal.locator('.wm-ownership-preview')).toContainText('Departing Alice → Successor Ben');
    await expect(modal.locator('.wm-ownership-preview')).toContainText('Handoff Parent');
    await expect(modal.locator('.wm-ownership-preview')).toContainText('Handoff Child');
    await expect(modal.locator('.wm-ownership-preview')).toContainText('Handoff DB');
    await expect(modal.locator('.wm-ownership-preview')).toContainText('Handoff Task');
    await expect(modal.locator('.wm-ownership-preview')).toContainText('1 unassociated media');

    // Cancel without modifying ownership.
    await modal.getByRole('button', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    const stillDeparting = await site.api('GET', '/wp/v2/pages/' + parent.id, { context: 'edit' });
    expect(stillDeparting.author).toBe(departing.id);

    // Reopen, preview, confirm transfer.
    await openAccountMenu(page);
    await launcher.click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Departing member').selectOption(String(departing.id));
    await modal.getByLabel('New owner (successor)').selectOption(String(successor.id));
    await modal.getByRole('button', { name: 'Preview transfer' }).click();
    await expect(modal.locator('.wm-ownership-preview')).toBeVisible();
    await modal.getByRole('checkbox').check();
    await modal.getByRole('button', { name: 'Confirm transfer' }).click();

    await expect(modal.locator('.wm-ownership-result')).toContainText('Ownership transfer complete');
    await expect(modal.getByRole('link', { name: 'Open WordPress Users' })).toBeVisible();
    await modal.getByRole('button', { name: 'Done' }).click();

    await test.step('Verify ownership moved, hierarchy/visibility/records preserved, and exclusions/other authors untouched.', async () => {
        const movedParent = await site.api('GET', '/wp/v2/pages/' + parent.id, { context: 'edit' });
        const movedChild = await site.api('GET', '/wp/v2/pages/' + child.id, { context: 'edit' });
        const movedMedia = await site.api('GET', '/wp/v2/media/' + attached.id, { context: 'edit' });
        const untouchedMedia = await site.api('GET', '/wp/v2/media/' + unassociated.id, { context: 'edit' });
        const untouchedOther = await site.api('GET', '/wp/v2/pages/' + unaffected.id, { context: 'edit' });

        expect(movedParent.author).toBe(successor.id);
        expect(movedParent.status).toBe('private');
        expect(movedChild.author).toBe(successor.id);
        expect(movedChild.parent).toBe(parent.id);
        expect(movedMedia.author).toBe(successor.id);
        expect(movedMedia.post).toBe(parent.id);
        expect(untouchedMedia.author).toBe(departing.id);
        expect(untouchedOther.author).toBe(other.id);

    });
    let successorPage;
    await test.step('Successor edits the transferred child page in Gutenberg and opens the transferred database record.', async () => {
        successorPage = await site.login(successor.username);
        const canvas = await site.editor(successorPage, child.id);
        const welcomeClose = successorPage.locator('.edit-post-welcome-guide button[aria-label="Close"], .components-modal__screen-overlay button[aria-label="Close"]').first();
        if (await welcomeClose.isVisible().catch(() => false)) {
            await welcomeClose.click();
        }
        await canvas.locator('p', { hasText: 'Nested child plan.' }).click();
        await successorPage.keyboard.press('End');
        await successorPage.keyboard.type(' Updated by successor.');
        await saveEditor(successorPage);

        await site.open(successorPage, 'read/' + child.id);
        await expect(successorPage.locator('#wm-content')).toContainText('Updated by successor.');
        await site.open(successorPage, 'database/' + dbId);
        await expect(successorPage.locator('#wm-content')).toContainText('Handoff Task');
        const updatedRecord = await site.api('GET', '/wp/v2/wp_mem_record/' + recordId, { context: 'edit' });
        expect(updatedRecord.author).toBe(successor.id);
    });
});

test('#359 removes the departing member through core WordPress Users after transfer and blocks non-owners', async ({ site, page }) => {
    const departing = await createUser(site, 'departing359b', 'editor', 'Departing Dana');
    const other = await createUser(site, 'other359b', 'editor', 'Other Evan');

    const departingPage = await site.login(departing.username);
    const departingApi = await restClient(departingPage);

    const runbook = await departingApi.post('/wp/v2/pages', {
        title: 'Shared Runbook 359',
        content: '<!-- wp:paragraph --><p>Survives core member deletion.</p><!-- /wp:paragraph -->',
        status: 'private',
    });
    const dbRes = await departingApi.post('/wp-mem/v1/databases', { title: 'Roster DB 359', visibility: 'private' });
    const dbId = dbRes.database.id;
    await departingApi.post('/wp-mem/v1/databases/' + dbId + '/records', {
        title: 'On-call Shift 359',
        visibility: 'private',
    });

    const otherPage = await site.login(other.username);
    const otherApi = await restClient(otherPage);
    const otherDoc = await otherApi.post('/wp/v2/pages', {
        title: 'Other Team Notes 359',
        content: '<!-- wp:paragraph --><p>Unaffected by departing member.</p><!-- /wp:paragraph -->',
        status: 'private',
    });

    // Non-owner (editor) sees no ownership transfer button and is denied REST + wp-admin access.
    const editorPage = await site.login('editor');
    await site.open(editorPage);
    await expect((await openAccountMenu(editorPage)).getByRole('menuitem', { name: 'Transfer ownership' })).toHaveCount(0);
    const editorApi = await restClient(editorPage);
    const deniedPreview = await editorApi.raw('GET', '/wp-mem/v1/ownership-transfer/preview', {
        fromUserId: String(departing.id),
        toUserId: '2',
    });
    expect(deniedPreview.status()).toBe(403);
    const deniedAdmin = await editorPage.goto('/wp-admin/users.php?page=wp-mem-ownership-transfer');
    expect(deniedAdmin.status()).toBe(403);

    let userRow;
    await test.step('Owner transfers from the Users screen row action, then removes the departing user via core Users flow.', async () => {
        await page.goto('/wp-admin/users.php');
        userRow = page.locator('#the-list tr', { hasText: departing.username });
        await expect(userRow).toBeVisible();
        await userRow.hover();
        await userRow.getByRole('link', { name: 'Transfer workspace content' }).click();

        await expect(page.getByRole('heading', { name: 'Transfer workspace ownership' })).toBeVisible();
        await expect(page.getByLabel('Departing member')).toHaveValue(String(departing.id));
        await page.getByLabel('New owner (successor)').selectOption('2');
        await page.getByRole('button', { name: 'Preview transfer' }).click();
        await expect(page.locator('.wm-ownership-preview')).toContainText('Shared Runbook 359');
        await expect(page.locator('.wm-ownership-preview')).toContainText('Roster DB 359');
        await expect(page.locator('.wm-ownership-preview')).toContainText('On-call Shift 359');
        await page.getByRole('checkbox').check();
        await page.getByRole('button', { name: 'Confirm transfer' }).click();
        await expect(page.locator('.wm-ownership-result')).toContainText('Ownership transfer complete');

    });
    await test.step('Complete core member removal via WordPress Users (without reassigning in wp_delete_user).', async () => {
        await page.getByRole('link', { name: 'Open WordPress Users' }).click();
        const deleteRow = page.locator('#the-list tr', { hasText: departing.username });
        await expect(deleteRow).toBeVisible();
        await deleteRow.hover();
        await deleteRow.getByRole('link', { name: 'Delete' }).click();
        await expect(page.getByRole('button', { name: 'Confirm Deletion' })).toBeVisible();
        await page.getByRole('button', { name: 'Confirm Deletion' }).click();
        await expect(page.locator('#message, .notice-success')).toContainText(/User deleted/i);

    });
    await test.step('Reopen transferred shared work as the successor (editor) and confirm other author\'s content is untouched.', async () => {
        await site.open(editorPage, 'read/' + runbook.id);
        await expect(editorPage.locator('#wm-content')).toContainText('Survives core member deletion.');
        await site.open(editorPage, 'database/' + dbId);
        await expect(editorPage.locator('#wm-content')).toContainText('On-call Shift 359');

        const unaffected = await site.api('GET', '/wp/v2/pages/' + otherDoc.id, { context: 'edit' });
        expect(unaffected.author).toBe(other.id);
    });
});

test('#359 verifies discovery, permission checks, conflict handling and execution through WordPress Abilities REST', async ({ site, page }) => {
    const departing = await createUser(site, 'departing359c', 'editor', 'Departing Frank');
    const successor = await createUser(site, 'successor359c', 'editor', 'Successor Grace');

    const departingPage = await site.login(departing.username);
    const departingApi = await restClient(departingPage);

    const doc = await departingApi.post('/wp/v2/pages', {
        title: 'Ability Handoff Doc',
        content: '<!-- wp:paragraph --><p>Transferred via ability.</p><!-- /wp:paragraph -->',
        status: 'private',
    });
    await departingApi.post(abilityRoute('upload-media'), {
        input: { pageId: doc.id, filename: 'ability-asset.png', contentBase64: PNG_BYTES.toString('base64') },
    });

    const adminApi = await restClient(page);

    // Discover all three ownership transfer abilities in the Abilities REST catalog.
    const names = [];
    for (let p = 1; p <= 10; p++) {
        const res = await adminApi.raw('GET', '/wp-abilities/v1/abilities', {
            category: 'wp-mem',
            per_page: '25',
            page: String(p),
        });
        if (!res.ok()) break;
        const batch = await res.json();
        names.push(...batch.map((item) => item.name));
        if (p >= Number(res.headers()['x-wp-totalpages'] || 1)) break;
    }
    expect(names).toContain('wp-mem/list-ownership-transfer-members');
    expect(names).toContain('wp-mem/preview-ownership-transfer');
    expect(names).toContain('wp-mem/transfer-ownership');

    // Non-owner (editor) is denied through Abilities REST.
    const editorPage = await site.login('editor');
    const editorApi = await restClient(editorPage);
    const denied = await editorApi.raw('GET', abilityRoute('preview-ownership-transfer'), {
        'input[fromUserId]': String(departing.id),
        'input[toUserId]': String(successor.id),
    });
    expect(denied.status()).toBe(403);

    await test.step('Ineligible target (reader ID 3) and identical target rejected.', async () => {
        const ineligible = await adminApi.raw('GET', abilityRoute('preview-ownership-transfer'), {
            'input[fromUserId]': String(departing.id),
            'input[toUserId]': '3',
        });
        expect(ineligible.status()).toBe(422);

        const sameUser = await adminApi.raw('GET', abilityRoute('preview-ownership-transfer'), {
            'input[fromUserId]': String(departing.id),
            'input[toUserId]': String(departing.id),
        });
        expect(sameUser.status()).toBe(400);

    });
    let preview;
    let successorPage;
    await test.step('Preview, mutate content, verify 409 conflict on stale token, then re-preview and execute.', async () => {
        preview = await adminApi.get(abilityRoute('preview-ownership-transfer'), {
            'input[fromUserId]': String(departing.id),
            'input[toUserId]': String(successor.id),
        });
        expect(preview.total).toBe(2);

        const unconfirmed = await adminApi.raw('POST', abilityRoute('transfer-ownership'), {
            input: {
                fromUserId: departing.id,
                toUserId: successor.id,
                previewToken: preview.previewToken,
                confirm: false,
            },
        });
        expect(unconfirmed.status()).toBe(400);

        await departingApi.post('/wp/v2/pages', {
            title: 'Late Ability Draft',
            content: '<!-- wp:paragraph --><p>Causes preview drift.</p><!-- /wp:paragraph -->',
            status: 'draft',
        });

        const stale = await adminApi.raw('POST', abilityRoute('transfer-ownership'), {
            input: {
                fromUserId: departing.id,
                toUserId: successor.id,
                previewToken: preview.previewToken,
                confirm: true,
            },
        });
        expect(stale.status()).toBe(409);

        const fresh = await adminApi.get(abilityRoute('preview-ownership-transfer'), {
            'input[fromUserId]': String(departing.id),
            'input[toUserId]': String(successor.id),
        });
        expect(fresh.total).toBe(3);

        const executed = await adminApi.post(abilityRoute('transfer-ownership'), {
            input: {
                fromUserId: departing.id,
                toUserId: successor.id,
                previewToken: fresh.previewToken,
                confirm: true,
            },
        });
        expect(executed.completed).toBe(true);
        expect(executed.transferredCount).toBe(3);

        successorPage = await site.login(successor.username);
        await site.open(successorPage, 'read/' + doc.id);
        await expect(successorPage.locator('#wm-content')).toContainText('Transferred via ability.');
    });
});

test('#359 reconciles transfer and member removal with attached and unattached uploads while preserving files', async ({ site, page }) => {
    const departing = await createUser(site, 'departing359d', 'editor', 'Departing Hannah');
    const successor = await createUser(site, 'successor359d', 'editor', 'Successor Ivan');

    const departingPage = await site.login(departing.username);
    const departingApi = await restClient(departingPage);

    let doc;
    let attached;
    let unattached;
    await test.step('Seed workspace doc + attached media + one unattached media upload.', async () => {
        doc = await departingApi.post('/wp/v2/pages', {
            title: 'Mixed Uploads Brief 359',
            content: '<!-- wp:paragraph --><p>Workspace document with attached upload.</p><!-- /wp:paragraph -->',
            status: 'private',
        });
        attached = await departingApi.post(abilityRoute('upload-media'), {
            input: { pageId: doc.id, filename: 'attached-359d.png', contentBase64: PNG_BYTES.toString('base64') },
        });
        unattached = await departingApi.uploadUnattached('unattached-359d.png', PNG_BYTES);
        expect(attached.id).toBeGreaterThan(0);
        expect(unattached.id).toBeGreaterThan(0);

    });
    await test.step('Transfer workspace content in the UI: preview and result both surface the unattached upload blocker.', async () => {
        await site.open(page);
        await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Transfer ownership' }).click();
        const modal = page.getByRole('dialog', { name: 'Transfer workspace ownership' });
        await modal.getByLabel('Departing member').selectOption(String(departing.id));
        await modal.getByLabel('New owner (successor)').selectOption(String(successor.id));
        await modal.getByRole('button', { name: 'Preview transfer' }).click();

        await expect(modal.locator('.wm-ownership-preview')).toContainText('Mixed Uploads Brief 359');
        await expect(modal.locator('.wm-ownership-blockers')).toContainText(/unassociated media/i);
        await expect(modal.locator('.wm-ownership-blockers')).toContainText('unattached-359d');

        await modal.getByRole('checkbox').check();
        await modal.getByRole('button', { name: 'Confirm transfer' }).click();
        await expect(modal.locator('.wm-ownership-result')).toContainText('Ownership transfer complete');
        await expect(modal.locator('.wm-ownership-blockers')).toContainText('unattached-359d');
        await expect(modal.locator('.wm-ownership-blockers')).toContainText(/Attribute all content to/i);
        await modal.getByRole('button', { name: 'Done' }).click();

    });
    await test.step('Workspace page + attached upload moved; unattached upload was NOT silently deleted or taken over.', async () => {
        const attachedAfterTransfer = await site.api('GET', '/wp/v2/media/' + attached.id, { context: 'edit' });
        const unattachedAfterTransfer = await site.api('GET', '/wp/v2/media/' + unattached.id, { context: 'edit' });
        expect(attachedAfterTransfer.author).toBe(successor.id);
        expect(unattachedAfterTransfer.author).toBe(departing.id);

    });
    await test.step('REST & Abilities repeat preview and #352 removal surface the EXACT SAME blocker, while non-owners are denied.', async () => {
        const adminApi = await restClient(page);
        const repeatPreview = await adminApi.get(abilityRoute('preview-ownership-transfer'), {
            'input[fromUserId]': String(departing.id),
            'input[toUserId]': String(successor.id),
        });
        expect(repeatPreview.total).toBe(0);
        expect(repeatPreview.removalBlockers.unassociatedMedia).toBe(1);
        expect(repeatPreview.removalBlockers.requiresCoreReassignment).toBe(true);

        const abilityRemoveBlocked = await adminApi.raw('DELETE', abilityRoute('remove-workspace-member') + '?input[userId]=' + departing.id);
        expect(abilityRemoveBlocked.status()).toBe(409);
        const blockedJson = await abilityRemoveBlocked.json();
        expect(blockedJson.data.blockers).toEqual(repeatPreview.removalBlockers);

        const editorPage = await site.login('editor');
        const editorApi = await restClient(editorPage);
        expect((await editorApi.raw('DELETE', abilityRoute('remove-workspace-member') + '?input[userId]=' + departing.id)).status()).toBe(403);

    });
    let blockersBox;
    await test.step('In Workspace Administration (#352), Remove surfaces the unattached upload blocker with direct core Users link.', async () => {
        await site.open(page, 'admin');
        await page.getByPlaceholder('Search by name, username or email').fill(departing.username);
        const row = page.locator(`[data-member-login="${departing.username}"]`);
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Remove' }).click();

        const removeDialog = page.locator('.components-modal__frame');
        await expect(removeDialog).toBeVisible();
        await removeDialog.getByRole('button', { name: 'Remove member' }).click();
        await expect(removeDialog.locator('.components-notice.is-error')).toContainText(/Attribute all content to/i);
        blockersBox = removeDialog.locator('[data-wm-removal-blockers="1"]');
        await expect(blockersBox).toContainText('unattached-359d');

    });
    await test.step('Follow the core reassignment link to WordPress Users, attribute remaining content to successor, and confirm deletion.', async () => {
        await blockersBox.getByRole('link', { name: /Reassign and delete in WordPress Users/i }).click();
        const userRow = page.locator('#the-list tr', { hasText: departing.username });
        await expect(userRow).toBeVisible();
        await userRow.hover();
        await userRow.getByRole('link', { name: 'Delete' }).click();

        const attributeRadio = page.getByRole('radio', { name: /Attribute all content/i });
        await expect(attributeRadio).toBeVisible();
        await attributeRadio.check();
        await page.getByRole('combobox', { name: /Select a user/i }).selectOption(String(successor.id));
        await page.getByRole('button', { name: 'Confirm Deletion' }).click();
        await expect(page.locator('#message, .notice-success')).toContainText(/User deleted/i);

    });
    await test.step('Verify both attached and unattached uploads belong to successor AND both files remain preserved and downloadable!', async () => {
        const attachedFinal = await site.api('GET', '/wp/v2/media/' + attached.id, { context: 'edit' });
        const unattachedFinal = await site.api('GET', '/wp/v2/media/' + unattached.id, { context: 'edit' });
        expect(attachedFinal.author).toBe(successor.id);
        expect(unattachedFinal.author).toBe(successor.id);

        const attachedFileRes = await page.request.get(attachedFinal.source_url);
        const unattachedFileRes = await page.request.get(unattachedFinal.source_url);
        expect(attachedFileRes.status()).toBe(200);
        expect(unattachedFileRes.status()).toBe(200);
        expect((await unattachedFileRes.body()).equals(PNG_BYTES)).toBe(true);

        const successorPage = await site.login(successor.username);
        await site.open(successorPage, 'read/' + doc.id);
        await expect(successorPage.locator('#wm-content')).toContainText('Workspace document with attached upload.');
    });
});
