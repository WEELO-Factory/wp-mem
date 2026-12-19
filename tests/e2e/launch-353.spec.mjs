import { test, expect } from './fixtures.mjs';
import { PDF_BYTES } from './media.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function getNonce(sessionPage) {
    const res = await sessionPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    expect(res.ok(), 'Fetch REST nonce for user session').toBe(true);
    return res.text();
}

async function sessionRest(sessionPage, nonce, method, route, data = undefined) {
    const [path, query] = route.split('?');
    const params = { rest_route: path, ...Object.fromEntries(new URLSearchParams(query)) };
    const options = {
        method,
        headers: { 'X-WP-Nonce': nonce },
        params,
    };
    if (data !== undefined) {
        if (method === 'GET' || method === 'DELETE') {
            options.params = { ...params, ...data };
        } else {
            options.data = data;
        }
    }
    return sessionPage.request.fetch('/', options);
}

async function openShareDialog(page, dialogTitle = 'Share page') {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: dialogTitle });
    await expect(dialog).toBeVisible();
    return dialog;
}

test('#353 owner assigns, upgrades, downgrades and revokes named access with UI and direct request enforcement', async ({ page, site }) => {
    const targetId = await site.createPage(
        'Access353 Controlled Brief',
        BLOCK('Original353 private brief body.'),
        { status: 'private', comment_status: 'open' }
    );
    const siblingId = await site.createPage(
        'Access353 Secret Sibling',
        BLOCK('Sibling353 confidential note.'),
        { status: 'private', comment_status: 'open' }
    );

    const reader = await site.login('reader');
    const readerNonce = await getNonce(reader);

    // Baseline: ungranted reader is denied in UI and by direct request.
    await site.open(reader, 'read/' + targetId);
    await expect(reader.locator('#wm-content')).not.toContainText('Original353 private brief body.');
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/document/${targetId}`)).status()).toBe(403);

    // Owner sees Manage access and grants named view access directly in Share modal.
    await site.open(page, 'read/' + targetId);
    await expect(page.locator('#wm-page-actions .wm-access-level')).toHaveText('Manage');
    const shareDialog = await openShareDialog(page);
    await expect(shareDialog).toContainText('Your access: Manage');
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Grant access', exact: true }).click();
    await expect(shareDialog).toContainText('reader · view');

    // Reader with view access: can read, sees Read badge, no Discuss/Edit/Share, direct writes fail 403.
    await site.open(reader, 'read/' + targetId);
    await expect(reader.locator('.wm-doc-body')).toContainText('Original353 private brief body.');
    await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Read');
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/sharing/pages/${targetId}/comments`, { content: 'Blocked viewer comment' })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/document/${targetId}`, { content: BLOCK('Blocked viewer edit') })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/sharing/pages/${targetId}/grants`, { email: 'editor@example.test', level: 'view' })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/document/${siblingId}`)).status()).toBe(403);

    // Upgrade to comment: reader can post a persistent comment, still cannot edit or manage.
    await shareDialog.getByLabel('Access for reader').selectOption('comment');
    await expect(shareDialog).toContainText('reader · comment');

    await site.open(reader, 'read/' + targetId);
    await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Comment');
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);

    await reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    const discuss = reader.getByRole('dialog', { name: 'Discuss' });
    await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Commenter353 review feedback.');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss).toContainText('Commenter353 review feedback.');
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/document/${targetId}`, { content: BLOCK('Blocked commenter edit') })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/sharing/pages/${targetId}/notes`, { content: 'Blocked commenter note' })).status()).toBe(403);

    // Upgrade to edit: reader can edit & save content, still cannot manage access.
    await shareDialog.getByLabel('Access for reader').selectOption('edit');
    await expect(shareDialog).toContainText('reader · edit');

    await site.open(reader, 'read/' + targetId);
    await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Edit');
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
    await reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true }).click();
    await reader.getByLabel('Content').fill(BLOCK('Edited353 by granted editor.'));
    await reader.locator('#wm-page-actions').getByRole('button', { name: 'Save', exact: true }).click();
    await expect(reader.locator('.wm-notifications')).toContainText('Page saved.');
    await reader.locator('#wm-page-actions').getByRole('button', { name: 'Read', exact: true }).click();
    await expect(reader.locator('.wm-doc-body')).toContainText('Edited353 by granted editor.');
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/sharing/pages/${targetId}/grants`, { email: 'editor@example.test', level: 'view' })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/sharing/pages/${targetId}/links`, { level: 'view' })).status()).toBe(403);

    // Downgrade to view -> edit fails immediately; then revoke -> read fails immediately.
    await shareDialog.getByLabel('Access for reader').selectOption('view');
    await expect(shareDialog).toContainText('reader · view');
    expect((await sessionRest(reader, readerNonce, 'POST', `/wp-mem/v1/document/${targetId}`, { content: BLOCK('Blocked post-downgrade edit') })).status()).toBe(403);

    const grantRow = shareDialog.locator('span', { hasText: 'reader · view' }).locator('..');
    await grantRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(shareDialog).not.toContainText('reader · view');

    await site.open(reader, 'read/' + targetId);
    await expect(reader.locator('#wm-content')).not.toContainText('Edited353 by granted editor.');
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/document/${targetId}`)).status()).toBe(403);
});

test('#353 enforces permissions on associated files, database views, search and exports before and after revocation', async ({ page, site }) => {
    const adminNonce = await getNonce(page);

    // Create private database with 1 workspace record, 1 private record, and 1 admin private view.
    const { database: db } = await site.post('/wp-mem/v1/databases', {
        title: 'View353 Private Tracker',
        visibility: 'private',
    });
    await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'View353 Shared Task',
        visibility: 'workspace',
        fields: { status: 'To do', notes: 'ReadableRecord353' },
    });
    await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'View353 Hidden Record',
        visibility: 'private',
        fields: { status: 'Review', notes: 'SecretRecord353' },
    });
    const { view: privateView } = await site.post(`/wp-mem/v1/databases/${db.id}/views`, {
        name: 'Admin Only View 353',
        layout: 'table',
        visibility: 'private',
    });

    // Create private page embedding the database view, plus a private sibling page with its own attached file.
    const sharedPageId = await site.createPage(
        'View353 Project Hub',
        BLOCK('Hub353 intro content.') + `\n\n<!-- wp:wp-mem/database {"databaseId":${db.id}} /-->`,
        { status: 'private' }
    );
    const siblingPageId = await site.createPage(
        'View353 Private Sibling',
        BLOCK('Sibling353 hidden secret.'),
        { status: 'private' }
    );

    // Upload one PDF attached to sharedPageId and one PDF attached to siblingPageId via Abilities REST.
    const uploadMain = await sessionRest(page, adminNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/attach-file/run', {
        input: {
            pageId: sharedPageId,
            upload: {
                filename: 'hub-353-spec.pdf',
                contentBase64: PDF_BYTES.toString('base64'),
                title: 'Hub353 Permitted File',
            },
            label: 'Hub353 Permitted File',
        },
    });
    expect(uploadMain.ok(), 'Attach file to shared page').toBe(true);

    const uploadSibling = await sessionRest(page, adminNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/attach-file/run', {
        input: {
            pageId: siblingPageId,
            upload: {
                filename: 'sibling-353-secret.pdf',
                contentBase64: PDF_BYTES.toString('base64'),
                title: 'Sibling353 Secret File',
            },
            label: 'Sibling353 Secret File',
        },
    });
    expect(uploadSibling.ok(), 'Attach file to private sibling').toBe(true);
    const siblingAtt = (await uploadSibling.json()).attachment;

    // Embed sibling's file block inside sharedPageId to prove rendering, search, and export strip it for unauthorized readers.
    const currentPage = await site.api('GET', `/wp/v2/pages/${sharedPageId}?context=edit`);
    await site.post(`/wp/v2/pages/${sharedPageId}`, {
        content:
            currentPage.content.raw +
            `\n\n<!-- wp:file {"id":${siblingAtt.id},"href":"${siblingAtt.url}"} --><div class="wp-block-file"><a href="${siblingAtt.url}">Leaked353FileBlock</a></div><!-- /wp:file -->`,
    });

    // Owner grants reader view access to both the page and the private database via Share UI.
    await site.open(page, 'read/' + sharedPageId);
    const pageShare = await openShareDialog(page, 'Share page');
    await pageShare.getByLabel('Access', { exact: true }).selectOption('view');
    await pageShare.getByLabel('Email address').fill('reader@example.test');
    await pageShare.getByRole('button', { name: 'Grant access', exact: true }).click();
    await expect(pageShare).toContainText('reader · view');
    await pageShare.getByRole('button', { name: 'Close' }).click();

    await site.open(page, 'database/' + db.id);
    const dbShare = await openShareDialog(page, 'Share database');
    await dbShare.getByLabel('Access', { exact: true }).selectOption('view');
    await dbShare.getByLabel('Email address').fill('reader@example.test');
    await dbShare.getByRole('button', { name: 'Grant access', exact: true }).click();
    await expect(dbShare).toContainText('reader · view');

    // Reader session checks page content, associated file, embedded view, search, and exports.
    const reader = await site.login('reader');
    const readerNonce = await getNonce(reader);

    await site.open(reader, 'read/' + sharedPageId);
    await expect(reader.locator('.wm-doc-body')).toContainText('Hub353 intro content.');
    await expect(reader.locator('.wm-doc-body')).toContainText('Hub353 Permitted File');
    await expect(reader.locator('.wm-doc-body')).not.toContainText('Leaked353FileBlock');
    await expect(reader.locator('.wm-doc-body')).toContainText('View353 Shared Task');
    await expect(reader.locator('.wm-doc-body')).not.toContainText('View353 Hidden Record');

    // Direct private view and private sibling file requests fail 403.
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/databases/${db.id}`, { viewId: privateView.id })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp/v2/media/${siblingAtt.id}`)).status()).toBe(403);

    // Search returns only permitted objects, never hidden records, sibling page, or stripped file text.
    const searchRes = await sessionRest(reader, readerNonce, 'GET', '/wp-mem/v1/search', { q: 'View353' });
    expect(searchRes.ok()).toBe(true);
    const searchData = await searchRes.json();
    const searchTitles = searchData.results.map((r) => r.title);
    expect(searchTitles).toContain('View353 Project Hub');
    expect(searchTitles).toContain('View353 Shared Task');
    expect(searchTitles).not.toContain('View353 Private Sibling');
    expect(searchTitles).not.toContain('View353 Hidden Record');

    // Page & database exports succeed with only permitted content/rows.
    const pageExportRes = await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/transfer/export/page/${sharedPageId}`, { format: 'markdown' });
    expect(pageExportRes.ok()).toBe(true);
    const pageExport = await pageExportRes.json();
    expect(pageExport.content).toContain('Hub353 Permitted File');
    expect(pageExport.content).not.toContain('Leaked353FileBlock');
    expect(pageExport.content).not.toContain('sibling-353-secret');

    const dbExportRes = await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/transfer/export/database/${db.id}`);
    expect(dbExportRes.ok()).toBe(true);
    const dbExport = await dbExportRes.json();
    expect(dbExport.rowCount).toBe(1);
    expect(dbExport.content).toContain('View353 Shared Task');
    expect(dbExport.content).not.toContain('View353 Hidden Record');

    // Owner revokes database and page grants -> reader immediately loses search, view, content, and export access.
    const dbGrantRow = dbShare.locator('span', { hasText: 'reader · view' }).locator('..');
    await dbGrantRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(dbShare).not.toContainText('reader · view');
    await dbShare.getByRole('button', { name: 'Close' }).click();

    await site.open(page, 'read/' + sharedPageId);
    const pageShare2 = await openShareDialog(page, 'Share page');
    const pageGrantRow = pageShare2.locator('span', { hasText: 'reader · view' }).locator('..');
    await pageGrantRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(pageShare2).not.toContainText('reader · view');

    await site.open(reader, 'read/' + sharedPageId);
    await expect(reader.locator('#wm-content')).not.toContainText('Hub353 intro content.');
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/transfer/export/page/${sharedPageId}`, { format: 'markdown' })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp-mem/v1/transfer/export/database/${db.id}`)).status()).toBe(403);
    const searchAfter = await (await sessionRest(reader, readerNonce, 'GET', '/wp-mem/v1/search', { q: 'View353' })).json();
    expect(searchAfter.total).toBe(0);
    expect(searchAfter.results).toEqual([]);
});

test('#353 enforces connected user permissions through WordPress Abilities REST discovery and execution', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Ability353 Permission Target',
        BLOCK('Ability353 initial body.'),
        { status: 'private', comment_status: 'open' }
    );
    const adminNonce = await getNonce(page);
    const reader = await site.login('reader');
    const readerNonce = await getNonce(reader);

    // Connected reader can discover wp-mem abilities via Abilities REST (paginated catalog + direct describe).
    const catalogNames = [];
    for (let p = 1; p <= 10; p++) {
        const catalogRes = await sessionRest(reader, readerNonce, 'GET', '/wp-abilities/v1/abilities', {
            category: 'wp-mem',
            per_page: '50',
            page: String(p),
        });
        expect(catalogRes.ok(), 'Reader discovers Abilities REST catalog').toBe(true);
        const batch = await catalogRes.json();
        catalogNames.push(...batch.map((a) => a.name));
        const totalPages = Number(catalogRes.headers()['x-wp-totalpages'] || 1);
        if (p >= totalPages) break;
    }
    expect(catalogNames).toContain('wp-mem/get-page-sharing');
    expect(catalogNames).toContain('wp-mem/grant-page-access');

    // Before grant: reader is denied get-page-sharing and get-document.
    expect((await sessionRest(reader, readerNonce, 'GET', '/wp-abilities/v1/abilities/wp-mem/get-page-sharing/run', { 'input[pageId]': String(pageId) })).status()).toBe(403);

    // Owner grants view -> comment -> edit via grant-page-access & update-page-grant abilities.
    const grantRes = await sessionRest(page, adminNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/grant-page-access/run', {
        input: { pageId, email: 'reader@example.test', level: 'view' },
    });
    expect(grantRes.ok()).toBe(true);
    const grantId = (await grantRes.json()).grants[0].id;

    const readerShare = await sessionRest(reader, readerNonce, 'GET', '/wp-abilities/v1/abilities/wp-mem/get-page-sharing/run', { 'input[pageId]': String(pageId) });
    expect(readerShare.ok()).toBe(true);
    const readerShareData = await readerShare.json();
    expect(readerShareData.level).toBe('read');
    expect(readerShareData.access).toMatchObject({ read: true, comment: false, edit: false, manage: false });
    expect((await sessionRest(reader, readerNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/add-comment/run', { input: { pageId, content: 'Denied view comment' } })).status()).toBe(403);

    // Upgrade to edit: reader can update-document via ability, still denied grant-page-access (manage).
    const upgradeRes = await sessionRest(page, adminNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/update-page-grant/run', {
        input: { pageId, grantId, level: 'edit' },
    });
    expect(upgradeRes.ok()).toBe(true);

    const updateRes = await sessionRest(reader, readerNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/update-document/run', {
        input: { pageId, content: BLOCK('Ability353 edited body.') },
    });
    expect(updateRes.ok()).toBe(true);
    expect((await updateRes.json()).html).toContain('Ability353 edited body.');
    expect((await sessionRest(reader, readerNonce, 'POST', '/wp-abilities/v1/abilities/wp-mem/grant-page-access/run', { input: { pageId, email: 'editor@example.test', level: 'view' } })).status()).toBe(403);

    // Revoke via revoke-page-grant -> reader immediately denied get-document & export-page abilities.
    const revokeRes = await sessionRest(page, adminNonce, 'DELETE', '/wp-abilities/v1/abilities/wp-mem/revoke-page-grant/run', {
        'input[pageId]': String(pageId),
        'input[grantId]': grantId,
    });
    expect(revokeRes.ok()).toBe(true);
    expect((await sessionRest(reader, readerNonce, 'GET', '/wp-abilities/v1/abilities/wp-mem/get-document/run', { 'input[pageId]': String(pageId) })).status()).toBe(403);
    expect((await sessionRest(reader, readerNonce, 'GET', '/wp-abilities/v1/abilities/wp-mem/export-page/run', { 'input[pageId]': String(pageId), 'input[format]': 'markdown' })).status()).toBe(403);
});
