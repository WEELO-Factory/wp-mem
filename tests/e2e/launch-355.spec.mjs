import { test, expect } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function restCall(page, method, route, data = null) {
    const nonceRes = await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    expect(nonceRes.ok()).toBe(true);
    const nonce = await nonceRes.text();
    const [path, query] = route.split('?');
    const params = { rest_route: path, ...Object.fromEntries(new URLSearchParams(query)) };
    const response = await page.request.fetch('/', {
        method,
        headers: { 'X-WP-Nonce': nonce },
        ...(method === 'GET' ? { params: { ...params, ...(data || {}) } } : { params, ...(data ? { data } : {}) }),
    });
    return { status: response.status(), body: await response.json().catch(() => null) };
}

async function openShareDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share page' });
    await expect(dialog).toBeVisible();
    return dialog;
}

test('#355 restricting a private page blocks sharing while preserving reading, commenting and editing', async ({ site }) => {
    const pageId = await site.createPage(
        'Board Strategy Draft',
        BLOCK('Confidential Q4 board strategy.'),
        { status: 'private', comment_status: 'open' }
    );

    let reader;
    await test.step('Owner grants reader view-only access; page stays on default owner_only resharing policy.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/grants`, { user_id: 3, level: 'view' });

        // Reader can read the page, sees resharing is restricted, has no Share button, and fails direct calls.
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        await expect(reader.locator('.wm-doc-body')).toContainText('Confidential Q4 board strategy.');
        await expect(reader.locator('.wm-resharing-status')).toContainText('Resharing restricted to the page owner');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);

        expect((await restCall(reader, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/links`, { level: 'view' })).status).toBe(403);
        expect((await restCall(reader, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/invites`, { email: 'guest@example.test', level: 'view' })).status).toBe(403);
        expect((await restCall(reader, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/grants`, { user_id: 2, level: 'view' })).status).toBe(403);
        expect((await restCall(reader, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/resharing-policy`, { mode: 'editors' })).status).toBe(403);

    });
    let editor;
    await test.step('Core editor sees resharing is restricted, has no Share button, fails direct sharing calls,', async () => {
        // yet can still perform ordinary content actions (commenting and editing via sync/UI).
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageId);
        await expect(editor.locator('.wm-doc-body')).toContainText('Confidential Q4 board strategy.');
        await expect(editor.locator('.wm-resharing-status')).toContainText('Resharing restricted to the page owner');
        await expect(editor.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        await expect(editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toBeVisible();

        expect((await restCall(editor, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/links`, { level: 'view' })).status).toBe(403);
        expect((await restCall(editor, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/invites`, { email: 'guest@example.test', level: 'view' })).status).toBe(403);
        expect((await restCall(editor, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/grants`, { user_id: 3, level: 'comment' })).status).toBe(403);
        expect((await restCall(editor, 'POST', `/wp-mem/v1/sharing/pages/${pageId}/resharing-policy`, { mode: 'editors', editorMaxLevel: 'edit' })).status).toBe(403);

        // Core editor posts a comment through the workspace UI.
        await editor.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
        const discuss = editor.getByRole('dialog', { name: 'Discuss' });
        await expect(discuss).toBeVisible();
        await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Reviewed numbers, ready for final pass.');
        await discuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(discuss).toContainText('Reviewed numbers, ready for final pass.');
    });
});

test('#355 allowing and withdrawing resharing enforces grant limits across open sessions and isolates pages', async ({ page, site }) => {
    const pageA = await site.createPage('Merger Brief', BLOCK('Confidential merger timeline.'), { status: 'private', comment_status: 'open' });
    const pageB = await site.createPage('Product Roadmap', BLOCK('Separate private roadmap.'), { status: 'private', comment_status: 'open' });

    let ownerDialog;
    let editor;
    let editorDialog;
    let reader;
    await test.step('Owner delegates resharing on page A to editor (up to Can view) via Share dialog UI,', async () => {
        // and allows editors on page B independently.
        await site.open(page, 'read/' + pageA);
        await expect(page.locator('.wm-resharing-status')).toContainText('Resharing: Owner only');
        ownerDialog = await openShareDialog(page);
        await ownerDialog.getByLabel('Who can reshare').selectOption('delegates');
        await ownerDialog.getByLabel('Eligible editor').selectOption('2');
        await ownerDialog.getByLabel('Maximum access delegate can grant').selectOption('view');
        await ownerDialog.getByRole('button', { name: 'Allow resharing', exact: true }).click();
        await expect(ownerDialog).toContainText('editor · up to Can view');
        await expect(ownerDialog).toContainText('Existing links, invitations and grants remain active until you revoke them.');

        await site.post(`/wp-mem/v1/sharing/pages/${pageB}/resharing-policy`, { mode: 'editors', editorMaxLevel: 'view' });

        // Editor opens page A: sees limit status, can open Share dialog, sees only Can view and no policy controls.
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageA);
        await expect(editor.locator('.wm-resharing-status')).toContainText('You can share up to Can view');
        editorDialog = await openShareDialog(editor);
        await expect(editorDialog).toContainText('You can share this page with up to Can view access.');
        await expect(editorDialog.getByLabel('Who can reshare')).toHaveCount(0);
        await expect(editorDialog.getByLabel('Access', { exact: true }).locator('option')).toHaveText(['Can view']);

        // Direct attempt by delegate to grant stronger level or change policy fails immediately.
        expect((await restCall(editor, 'POST', `/wp-mem/v1/sharing/pages/${pageA}/links`, { level: 'edit' })).status).toBe(403);
        expect((await restCall(editor, 'POST', `/wp-mem/v1/sharing/pages/${pageA}/resharing-policy`, { mode: 'editors', editorMaxLevel: 'edit' })).status).toBe(403);

        // Delegate creates a view link in the UI; recipient redeems and receives view-only access.
        await editorDialog.getByLabel('Link label (optional)').fill('Delegate brief link');
        await editorDialog.getByRole('button', { name: 'Create link', exact: true }).click();
        const viewUrl = await editorDialog.getByLabel('Copy this link before closing').inputValue();
        expect(viewUrl).toContain('wp_mem_share=');

        reader = await site.login('reader');
        await reader.goto(viewUrl);
        await expect(reader.locator('article h1')).toHaveText('Merger Brief');
        await expect(reader.locator('.wm-doc-body')).toContainText('Confidential merger timeline.');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);

    });
    await test.step('Owner withdraws resharing on page A while editor\'s Share dialog is STILL OPEN.', async () => {
        await ownerDialog.getByLabel('Who can reshare').selectOption('owner_only');
        await ownerDialog.getByRole('button', { name: 'Save resharing policy', exact: true }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Resharing policy updated.');

    });
    await test.step('Retrying from editor\'s already-open Share dialog fails immediately with an error notice.', async () => {
        await editorDialog.getByLabel('Link label (optional)').fill('Blocked retry link');
        await editorDialog.getByRole('button', { name: 'Create link', exact: true }).click();
        await expect(editorDialog.locator('.components-notice.is-error')).toContainText(/permission|restricted/i);

    });
    await test.step('Reloading page A removes the Share button for editor while preserving existing reader access and page B\'s policy.', async () => {
        await site.open(editor, 'read/' + pageA);
        await expect(editor.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        await expect(editor.locator('.wm-resharing-status')).toContainText('Resharing restricted to the page owner');

        await site.open(reader, 'read/' + pageA);
        await expect(reader.locator('.wm-doc-body')).toContainText('Confidential merger timeline.');

        await site.open(editor, 'read/' + pageB);
        await expect(editor.locator('.wm-resharing-status')).toContainText('You can share up to Can view');
        await expect(editor.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toBeVisible();
    });
});

test('#355 WordPress Abilities REST enforces resharing policy for owner, delegate and viewer', async ({ page, site }) => {
    const pageId = await site.createPage('Abilities Policy Doc', BLOCK('Agent policy verification.'), { status: 'private', comment_status: 'open' });
    const editor = await site.login('editor');
    const reader = await site.login('reader');

    // Discovery exposes both resharing policy abilities under wp-mem.
    const catalog = [];
    for (let p = 1; p <= 10; p++) {
        const res = await restCall(page, 'GET', '/wp-abilities/v1/abilities', { category: 'wp-mem', per_page: 25, page: p });
        expect(res.status).toBe(200);
        if (!Array.isArray(res.body) || !res.body.length) break;
        catalog.push(...res.body.map((item) => item.name));
        if (res.body.length < 25) break;
    }
    expect(catalog).toContain('wp-mem/get-resharing-policy');
    expect(catalog).toContain('wp-mem/set-resharing-policy');

    // Restricted editor is denied create-share-link and set-resharing-policy via Abilities REST.
    const deniedLink = await restCall(editor, 'POST', '/wp-abilities/v1/abilities/wp-mem/create-share-link/run', {
        input: { pageId, level: 'view' },
    });
    expect(deniedLink.status).toBe(403);

    const deniedPolicy = await restCall(editor, 'POST', '/wp-abilities/v1/abilities/wp-mem/set-resharing-policy/run', {
        input: { pageId, mode: 'editors', editorMaxLevel: 'edit' },
    });
    expect(deniedPolicy.status).toBe(403);

    // Owner enables editors mode capped at comment via set-resharing-policy ability.
    const allowedPolicy = await restCall(page, 'POST', '/wp-abilities/v1/abilities/wp-mem/set-resharing-policy/run', {
        input: { pageId, mode: 'editors', editorMaxLevel: 'comment' },
    });
    expect(allowedPolicy.status).toBe(200);
    expect(allowedPolicy.body.mode).toBe('editors');
    expect(allowedPolicy.body.editorMaxLevel).toBe('comment');

    // Editor inspects policy, creates a comment grant for reader, and is denied edit grant.
    const editorPolicy = await restCall(editor, 'GET', '/wp-abilities/v1/abilities/wp-mem/get-resharing-policy/run?input[pageId]=' + pageId);
    expect(editorPolicy.status).toBe(200);
    expect(editorPolicy.body.canShare).toBe(true);
    expect(editorPolicy.body.canManagePolicy).toBe(false);
    expect(editorPolicy.body.maxGrantLevel).toBe('comment');

    const granted = await restCall(editor, 'POST', '/wp-abilities/v1/abilities/wp-mem/grant-page-access/run', {
        input: { pageId, userId: 3, level: 'comment' },
    });
    expect(granted.status).toBe(200);
    expect(granted.body.grants[0].level).toBe('comment');

    const tooStrong = await restCall(editor, 'POST', '/wp-abilities/v1/abilities/wp-mem/grant-page-access/run', {
        input: { pageId, userId: 3, level: 'edit' },
    });
    expect(tooStrong.status).toBe(403);

    // Reader sees comment access and canShare=false via get-resharing-policy.
    const readerPolicy = await restCall(reader, 'GET', '/wp-abilities/v1/abilities/wp-mem/get-resharing-policy/run?input[pageId]=' + pageId);
    expect(readerPolicy.status).toBe(200);
    expect(readerPolicy.body.canShare).toBe(false);
    expect(readerPolicy.body.allowedGrantLevels).toEqual([]);

    // Owner withdraws resharing; editor is denied immediately.
    const withdrawn = await restCall(page, 'POST', '/wp-abilities/v1/abilities/wp-mem/set-resharing-policy/run', {
        input: { pageId, mode: 'owner_only' },
    });
    expect(withdrawn.status).toBe(200);
    const blockedAfter = await restCall(editor, 'POST', '/wp-abilities/v1/abilities/wp-mem/create-share-link/run', {
        input: { pageId, level: 'view' },
    });
    expect(blockedAfter.status).toBe(403);
});

test('#355 lowering a delegate ceiling updates Share actions immediately, explains owner-only grants, and denies unauthorized revocation', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage(
        'Board Ceiling Brief',
        BLOCK('Confidential Q4 board review.'),
        { status: 'private', comment_status: 'open' }
    );

    // Owner delegates resharing to editor (user 2) with maxLevel = comment.
    await site.open(page, 'read/' + pageId);
    const ownerShare = await openShareDialog(page);
    await ownerShare.getByLabel('Who can reshare').selectOption('delegates');
    await ownerShare.getByLabel('Eligible editor').selectOption('2');
    await ownerShare.getByLabel('Maximum access delegate can grant').selectOption('comment');
    await ownerShare.getByRole('button', { name: 'Allow resharing', exact: true }).click();
    await expect(ownerShare).toContainText('editor · up to Can comment');

    let editor;
    let commentGrant;
    await test.step('In a second browser, editor opens Share and creates both a comment grant for reader and a view link.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageId);
        const editorShare = await openShareDialog(editor);
        await editorShare.getByLabel('Access', { exact: true }).selectOption('comment');
        await editorShare.getByLabel('Email address').fill('reader@example.test');
        await editorShare.getByRole('button', { name: 'Grant access', exact: true }).click();
        await expect(editorShare).toContainText('reader · comment');

        await editorShare.getByLabel('Access', { exact: true }).selectOption('view');
        await editorShare.getByLabel('Link label (optional)').fill('Delegate view link');
        await editorShare.getByRole('button', { name: 'Create link', exact: true }).click();
        await expect(editorShare).toContainText('Delegate view link · view');
        await editorShare.getByRole('button', { name: 'Close' }).click();

        // Capture the comment grant ID for direct REST & Abilities checks.
        const adminSharing = await site.api('GET', `/wp-mem/v1/sharing/pages/${pageId}`);
        commentGrant = adminSharing.grants.find((g) => g.userId === 3);
        expect(commentGrant?.level).toBe('comment');

        // Owner reduces editor's maximum from Comment down to View.
        await ownerShare.getByLabel('Eligible editor').selectOption('2');
        await ownerShare.getByLabel('Maximum access delegate can grant').selectOption('view');
        await ownerShare.getByRole('button', { name: 'Allow resharing', exact: true }).click();
        await expect(ownerShare).toContainText('editor · up to Can view');

    });
    await test.step('Editor reopens Share without even reloading: pre-existing comment grant is read-only and explained,', async () => {
        // while the within-limit view link still offers Revoke and succeeds!
        const reopenedShare = await openShareDialog(editor);
        await expect(reopenedShare).toContainText('You can share this page with up to Can view access.');
        const commentGrantRow = reopenedShare.locator(`[data-share-item="${commentGrant.id}"]`);
        await expect(commentGrantRow).toContainText('reader · comment');
        await expect(commentGrantRow).toContainText(/exceeds your current view sharing limit/i);
        await expect(commentGrantRow).toContainText(/page owner or a site administrator/i);
        await expect(commentGrantRow.getByRole('button', { name: 'Revoke' })).toHaveCount(0);
        await expect(commentGrantRow.getByLabel('Access for reader')).toHaveCount(0);

        const viewLinkRow = reopenedShare.locator('span', { hasText: 'Delegate view link · view' }).locator('..');
        await expect(viewLinkRow.getByRole('button', { name: 'Revoke' })).toBeVisible();
        await viewLinkRow.getByRole('button', { name: 'Revoke' }).click();
        await expect(reopenedShare).not.toContainText('Delegate view link');
        await expect(reopenedShare.locator('.components-notice.is-error')).toHaveCount(0);

    });
    await test.step('Direct REST and WordPress Abilities REST attempts by lowered delegate to revoke or downgrade the comment grant fail 403.', async () => {
        expect((await restCall(editor, 'DELETE', `/wp-mem/v1/sharing/pages/${pageId}/grants/${commentGrant.id}`)).status).toBe(403);
        expect((await restCall(editor, 'PATCH', `/wp-mem/v1/sharing/pages/${pageId}/grants/${commentGrant.id}`, { level: 'view' })).status).toBe(403);
        expect(
            (
                await restCall(
                    editor,
                    'DELETE',
                    `/wp-abilities/v1/abilities/wp-mem/revoke-page-grant/run?input[pageId]=${pageId}&input[grantId]=${commentGrant.id}`
                )
            ).status
        ).toBe(403);
        expect(
            (
                await restCall(editor, 'POST', '/wp-abilities/v1/abilities/wp-mem/update-page-grant/run', {
                    input: { pageId, grantId: commentGrant.id, level: 'view' },
                })
            ).status
        ).toBe(403);

        // Reader's pre-existing comment grant remains preserved until the owner explicitly changes or revokes it.
        const reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Comment');

        // Owner reopens Share, downgrades reader's comment grant to view, and revokes it cleanly.
        await ownerShare.getByRole('button', { name: 'Close' }).click();
        const ownerRefreshed = await openShareDialog(page);
        await expect(ownerRefreshed).toContainText('reader · comment');
        await ownerRefreshed.getByLabel('Access for reader').selectOption('view');
        await expect(ownerRefreshed).toContainText('reader · view');
        const ownerGrantRow = ownerRefreshed.locator(`[data-share-item="${commentGrant.id}"]`);
        await ownerGrantRow.getByRole('button', { name: 'Revoke' }).click();
        await expect(ownerRefreshed).not.toContainText('reader · view');

        await site.open(reader, 'read/' + pageId);
        await expect(reader.locator('#wm-content')).not.toContainText('Confidential Q4 board review.');
    });
});
