import { test, expect } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';
const runAbility = (site, slug, input) => site.post(abilityRoute(slug), { input });

async function openShareDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share page' });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function createSubpageInUi(page, title, body, { keepPrivate = false, expectedPreview } = {}) {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'New subpage', exact: true }).click();
    const preview = page.getByRole('region', { name: 'Initial access preview' });
    await expect(preview).toBeVisible({ timeout: 15_000 });
    if (expectedPreview) {
        await expect(preview).toContainText(expectedPreview);
    }

    const editorIframe = page.locator('iframe.wm-editor');
    await expect(editorIframe).toBeVisible();
    const canvas = page.frameLocator('iframe.wm-editor').frameLocator('iframe[name="editor-canvas"]');
    const titleBox = canvas.getByRole('textbox', { name: 'Add title' });
    await expect(titleBox).toBeVisible({ timeout: 20_000 });

    if (keepPrivate) {
        const overrideBox = preview.getByRole('checkbox', {
            name: 'Keep this page private (do not apply parent sharing)',
        });
        await expect(overrideBox).toBeVisible();
        await overrideBox.check();
        await expect(preview).toContainText(/Private exception/i);
    }

    await titleBox.fill(title);
    await titleBox.press('Enter');
    const paragraph = canvas.locator('[data-type="core/paragraph"]').first();
    await expect(paragraph).toBeVisible();
    await paragraph.fill(body);
    await expect(paragraph).toHaveText(body);

    await page.locator('#wm-page-actions').getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Page saved.', { timeout: 15_000 });
    await expect(page).toHaveURL(/#\/edit\/(\d+)$/);
    const match = page.url().match(/#\/edit\/(\d+)$/);
    expect(match).not.toBeNull();
    return Number(match[1]);
}

async function restCallAsCurrentUser(page, path, method = 'GET', data = null) {
    return page.evaluate(
        async ({ apiPath, apiMethod, apiData }) => {
            const nonce = window.wpMemConfig?.nonce || '';
            const [route, qs] = apiPath.split('?');
            const url = '/index.php?rest_route=' + encodeURIComponent(route) + (qs ? '&' + qs : '');
            const options = {
                method: apiMethod,
                credentials: 'same-origin',
                headers: {
                    ...(nonce ? { 'X-WP-Nonce': nonce } : {}),
                    ...(apiData !== null ? { 'Content-Type': 'application/json' } : {}),
                },
                ...(apiData !== null ? { body: JSON.stringify(apiData) } : {}),
            };
            const res = await fetch(url, options);
            let body = null;
            try {
                body = await res.json();
            } catch {
                body = null;
            }
            return { status: res.status, body };
        },
        { apiPath: path, apiMethod: method, apiData: data }
    );
}

test('#354 configures a parent policy, previews audience, and applies it to UI and ability children while blocking outsiders', async ({
    page,
    site,
}) => {
    await site.post('/wp/v2/users', {
        username: 'outsider',
        email: 'outsider@example.test',
        password: process.env.WP_MEM_E2E_PASSWORD,
        roles: ['subscriber'],
    });

    const parentId = await site.createPage('Project Hub', BLOCK('Private parent overview.'), { status: 'private' });

    await site.open(page, 'read/' + parentId);
    const shareDialog = await openShareDialog(page);
    const policySection = shareDialog.getByRole('region', { name: 'Initial access for new subpages' });
    await expect(policySection).toBeVisible();
    await policySection.getByLabel('New subpage audience', { exact: true }).selectOption('members');
    await policySection.getByLabel('Member', { exact: true }).selectOption({ label: 'reader' });
    await policySection.getByLabel('Member access', { exact: true }).selectOption('view');
    await policySection.getByRole('button', { name: 'Add member', exact: true }).click();
    await policySection.getByRole('button', { name: 'Save policy', exact: true }).click();
    await expect(policySection).toContainText(/reader \(view\)/);
    await shareDialog.getByRole('button', { name: 'Close' }).click();

    const uiChildId = await createSubpageInUi(page, 'UI Brief', 'Shared from Project Hub policy.', {
        expectedPreview: /Inherited from "Project Hub".*reader \(view\)/i,
    });

    const abilityChild = await runAbility(site, 'create-document', {
        title: 'Agent Brief',
        content: BLOCK('Created through wp-mem/create-document.'),
        parentId,
    });
    expect(abilityChild.status).toBe('draft');
    expect(abilityChild.isPublic).toBe(false);

    let reader;
    let outsider;
    await test.step('Allowed member ("reader") can read both children, cannot edit/share them, and still cannot read the private parent.', async () => {
        reader = await site.login('reader');
        for (const [id, title, body] of [
            [uiChildId, 'UI Brief', 'Shared from Project Hub policy.'],
            [abilityChild.id, 'Agent Brief', 'Created through wp-mem/create-document.'],
        ]) {
            await site.open(reader, 'read/' + id);
            await expect(reader.locator('article h1')).toHaveText(title);
            await expect(reader.locator('.wm-doc-body')).toContainText(body);
            await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
            await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        }
        await site.open(reader, 'read/' + parentId);
        await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);
        await expect(reader.locator('#wm-content')).not.toContainText('Private parent overview.');

        // Outsider subscriber and logged-out visitor cannot see either child.
        outsider = await site.login('outsider');
        for (const id of [uiChildId, abilityChild.id]) {
            await site.open(outsider, 'read/' + id);
            await expect(outsider.locator('#wm-content')).toContainText(/not available|permission|failed/i);
            await expect(outsider.locator('#wm-content')).not.toContainText('Shared from Project Hub policy.');
            await expect(outsider.locator('#wm-content')).not.toContainText('Created through wp-mem/create-document.');
        }
        const visitor = await site.visitor();
        await visitor.goto('/?page_id=' + uiChildId);
        expect(await visitor.content()).not.toContain('Shared from Project Hub policy.');
    });
});

test('#354 preserves private exceptions, leaves earlier children unchanged after clearing, and blocks non-managers', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage('Client Space', BLOCK('Client notes.'), { status: 'private' });

    await site.open(page, 'read/' + parentId);
    const shareDialog = await openShareDialog(page);
    const policySection = shareDialog.getByRole('region', { name: 'Initial access for new subpages' });
    await policySection.getByLabel('New subpage audience', { exact: true }).selectOption('members');
    await policySection.getByLabel('Member', { exact: true }).selectOption({ label: 'reader' });
    await policySection.getByLabel('Member access', { exact: true }).selectOption('view');
    await policySection.getByRole('button', { name: 'Add member', exact: true }).click();
    await policySection.getByRole('button', { name: 'Save policy', exact: true }).click();
    await expect(policySection).toContainText(/reader \(view\)/);
    await shareDialog.getByRole('button', { name: 'Close' }).click();

    const sharedChildId = await createSubpageInUi(page, 'Shared Before Clear', 'Accessible to reader.', {
        expectedPreview: /reader \(view\)/i,
    });

    await site.open(page, 'read/' + parentId);
    const privateChildId = await createSubpageInUi(page, 'Private Exception', 'Secret executive notes.', {
        keepPrivate: true,
        expectedPreview: /reader \(view\)/i,
    });

    // Clear the parent policy and create another child under the cleared parent.
    await site.open(page, 'read/' + parentId);
    const clearDialog = await openShareDialog(page);
    const clearSection = clearDialog.getByRole('region', { name: 'Initial access for new subpages' });
    await clearSection.getByRole('button', { name: 'Clear policy', exact: true }).click();
    await expect(clearSection).toContainText(/no initial access policy/i);
    await clearDialog.getByRole('button', { name: 'Close' }).click();

    const afterClearChildId = await createSubpageInUi(page, 'After Policy Clear', 'Private by default again.', {
        expectedPreview: /no initial access policy/i,
    });

    let reader;
    await test.step('Give reader an edit grant on the parent itself; a non-manager still cannot set or clear the parent policy.', async () => {
        await runAbility(site, 'grant-page-access', { pageId: parentId, userId: 3, level: 'edit' });

        reader = await site.login('reader');
        // Earlier child remains readable.
        await site.open(reader, 'read/' + sharedChildId);
        await expect(reader.locator('article h1')).toHaveText('Shared Before Clear');
        await expect(reader.locator('.wm-doc-body')).toContainText('Accessible to reader.');

        // Private exception and post-clear child remain inaccessible to reader.
        for (const hiddenId of [privateChildId, afterClearChildId]) {
            await site.open(reader, 'read/' + hiddenId);
            await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);
            await expect(reader.locator('#wm-content')).not.toContainText('Secret executive notes.');
            await expect(reader.locator('#wm-content')).not.toContainText('Private by default again.');
        }

    });
    let preview;
    await test.step('Even with edit access on the parent, reader has no Share button and cannot call policy write endpoints/abilities.', async () => {
        await site.open(reader, 'read/' + parentId);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        const restAttempt = await restCallAsCurrentUser(reader, `/wp-mem/v1/initial-access/pages/${parentId}`, 'POST', {
            audience: 'private',
        });
        expect(restAttempt.status).toBe(403);
        const abilityAttempt = await restCallAsCurrentUser(reader, abilityRoute('set-initial-access-policy'), 'POST', {
            input: { pageId: parentId, audience: 'private' },
        });
        expect(abilityAttempt.status).toBe(403);

        const editor = await site.login('editor');
        await site.open(editor, 'read/' + parentId);
        const path = '/wp-mem/v1/initial-access/pages/' + parentId;
        preview = await restCallAsCurrentUser(editor, path);
        expect(preview.status).toBe(200);
        expect(preview.body.canManage).toBe(false);
        expect(preview.body.candidates).toEqual([]);
        expect((await restCallAsCurrentUser(editor, path, 'POST', { audience: 'private' })).status).toBe(403);
    });
});

test('#354 supports parent_collaborators without reusing share links and enforces ability discovery and permissions', async ({
    site,
}) => {
    const parentId = await site.createPage('Design Specs', BLOCK('Specs overview.'), { status: 'private' });
    await runAbility(site, 'grant-page-access', { pageId: parentId, userId: 3, level: 'edit' });
    const { url: parentLinkUrl } = await runAbility(site, 'create-share-link', {
        pageId: parentId,
        level: 'view',
        label: 'Parent share link',
    });

    // Discover the #354 abilities through WordPress Abilities REST (paginated within core's 1..100 per_page bound).
    const names = [];
    for (let pageNum = 1; pageNum <= 5; pageNum++) {
        const batch = await site.api('GET', '/wp-abilities/v1/abilities', {
            category: 'wp-mem',
            per_page: 100,
            page: pageNum,
        });
        names.push(...batch.map((item) => item.name));
        if (batch.length < 100) break;
    }
    for (const slug of [
        'wp-mem/get-initial-access-policy',
        'wp-mem/set-initial-access-policy',
        'wp-mem/clear-initial-access-policy',
        'wp-mem/preview-initial-access',
    ]) {
        expect(names).toContain(slug);
    }

    await runAbility(site, 'set-initial-access-policy', {
        pageId: parentId,
        audience: 'parent_collaborators',
        defaultLevel: 'view',
    });
    const preview = await site.api('GET', abilityRoute('preview-initial-access'), {
        'input[parentId]': parentId,
    });
    expect(preview.applied).toBe(true);
    expect(preview.effectiveAudience).toBe('parent_collaborators');
    expect(preview.grants).toEqual([{ userId: 3, name: 'reader', level: 'view' }]);

    const child = await runAbility(site, 'create-document', {
        title: 'Component Tokens',
        content: BLOCK('Token table draft.'),
        parentId,
    });
    const childSharing = await site.api('GET', abilityRoute('get-page-sharing'), {
        'input[pageId]': child.id,
    });
    expect(childSharing.links).toEqual([]);
    expect(childSharing.invites).toEqual([]);

    await test.step('Reader opens the child in Chromium with capped view-only access (no Edit button).', async () => {
        const reader = await site.login('reader');
        await site.open(reader, 'read/' + child.id);
        await expect(reader.locator('article h1')).toHaveText('Component Tokens');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);

        // An outsider cannot redeem the parent's share token against the child page.
        await site.post('/wp/v2/users', {
            username: 'outsider2',
            email: 'outsider2@example.test',
            password: process.env.WP_MEM_E2E_PASSWORD,
            roles: ['subscriber'],
        });
        const outsider = await site.login('outsider2');
        const token = new URL(parentLinkUrl).searchParams.get('wp_mem_share');
        await site.open(outsider, 'home');
        const redeemAttempt = await restCallAsCurrentUser(outsider, abilityRoute('redeem-share-token'), 'POST', {
            input: { pageId: child.id, type: 'link', token },
        });
        expect(redeemAttempt.status).toBe(403);
    });
});
