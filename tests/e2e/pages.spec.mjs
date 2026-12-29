import { test, expect, saveEditor } from './fixtures.mjs';

function paragraphBlock(text, attrs = {}) {
    const json = Object.keys(attrs).length ? ' ' + JSON.stringify(attrs) : '';
    const idAttr = attrs.anchor ? ` id="${attrs.anchor}"` : '';
    return `<!-- wp:paragraph${json} -->\n<p${idAttr}>${text}</p>\n<!-- /wp:paragraph -->`;
}

function headingBlock(text, level = 2, attrs = {}) {
    const merged = { ...(level === 2 ? {} : { level }), ...attrs };
    const json = Object.keys(merged).length ? ' ' + JSON.stringify(merged) : '';
    const idAttr = attrs.anchor ? ` id="${attrs.anchor}"` : '';
    return `<!-- wp:heading${json} -->\n<h${level} class="wp-block-heading"${idAttr}>${text}</h${level}>\n<!-- /wp:heading -->`;
}

async function openQuickEdit(page, postId) {
    const row = page.locator(`#post-${postId}`);
    await expect(row).toBeVisible();
    await row.hover();
    await row.locator('button.editinline').click();
    const inlineRow = page.locator(`#edit-${postId}`);
    await expect(inlineRow).toBeVisible();
    return inlineRow;
}

async function saveQuickEdit(page, postId) {
    const inlineRow = page.locator(`#edit-${postId}`);
    await inlineRow.locator('button.save').click();
    await expect(inlineRow).toBeHidden();
}

async function ensurePageSidebarOpen(container) {
    const settingsBtn = container.getByRole('button', { name: 'Settings', exact: true });
    if ((await settingsBtn.getAttribute('aria-pressed')) !== 'true') {
        await settingsBtn.click();
    }
    const pageTab = container.getByRole('tab', { name: 'Page', exact: true });
    if (await pageTab.isVisible()) {
        if ((await pageTab.getAttribute('aria-selected')) !== 'true') {
            await pageTab.click();
        }
    }
}

async function publishPage(container) {
    const publishBtn = container.locator('.editor-post-publish-button__button, button.editor-post-publish-panel__toggle').first();
    await publishBtn.click();
    const panel = container.locator('.editor-post-publish-panel');
    const visibility = panel.getByRole('button', { name: /Visibility:/ });
    await visibility.click();
    await panel.getByRole('radio', { name: /^Public\b/ }).check();
    await expect(visibility).toContainText('Public');
    await panel.locator('button.editor-post-publish-button').click();
    await expect(
        container.locator('.components-snackbar, .editor-post-publish-panel__header-published').first()
    ).toBeVisible({ timeout: 15_000 });
}

async function setGutenbergParent(page, parentTitle) {
    await ensurePageSidebarOpen(page);
    const editParentBtn = page.getByRole('button', { name: 'Edit Parent' });
    await expect(editParentBtn).toBeVisible();
    await editParentBtn.click();

    const popover = page.locator('.components-popover:visible, [role="dialog"]:visible').last();
    await expect(popover).toBeVisible();

    if (parentTitle === null) {
        await popover.getByRole('heading', { name: 'Parent' }).click();
        const resetBtn = popover.getByRole('button', { name: /reset|clear/i }).first();
        await expect(resetBtn).toBeVisible();
        await resetBtn.click();
        await expect(page.getByRole('tabpanel', { name: 'Page' })).toContainText(/Parent\s*None/);
        await popover.getByRole('button', { name: 'Close' }).click();
        return;
    }

    const input = popover.getByRole('combobox').or(popover.locator('input')).first();
    await input.fill(parentTitle);
    const option = popover
        .getByRole('option', { name: new RegExp(`^${parentTitle}\\b`) })
        .or(popover.getByRole('button', { name: parentTitle }))
        .first();
    await expect(option).toBeVisible();
    await option.click();
}

async function openBlockOptionsMenu(page, blockLocator) {
    await blockLocator.click();
    const optionsBtn = page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Options' });
    await expect(optionsBtn).toBeVisible();
    await optionsBtn.click();
}

async function restFetchAsCurrentUser(page, path, method = 'GET', data = null) {
    return page.evaluate(
        async ({ apiPath, apiMethod, apiData }) => {
            const nonce = window.wpMemConfig?.nonce || window.wpApiSettings?.nonce || '';
            const [route, qs] = apiPath.split('?');
            const url = '/index.php?rest_route=' + encodeURIComponent(route) + (qs ? '&' + qs : '');
            const headers = nonce ? { 'X-WP-Nonce': nonce } : {};
            const init = { method: apiMethod, credentials: 'same-origin', headers };
            if (apiData !== null) {
                headers['Content-Type'] = 'application/json';
                init.body = JSON.stringify(apiData);
            }
            const res = await fetch(url, init);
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

async function enablePostNamePermalinks(page) {
    await page.goto('/wp-admin/options-permalink.php');
    const postNameRadio = page.getByRole('radio', { name: /Post name/i });
    await postNameRadio.check();
    await page.locator('#submit').click();
    await expect(page.locator('#setting-error-settings_updated, .notice-success').first()).toBeVisible();
}

async function getUserIdByLogin(site, login) {
    const users = await site.api('GET', `/wp/v2/users?search=${encodeURIComponent(login)}&context=edit`);
    const found = users.find((u) => u.slug === login || u.username === login);
    expect(found, `User ${login} must exist`).toBeTruthy();
    return found.id;
}

async function grantPageAccess(site, pageId, userId, level = 'view') {
    const res = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/grants`, { user_id: userId, level });
    const match = (res.grants || []).find((g) => g.userId === userId);
    expect(match, `Active grant for user ${userId} on page ${pageId}`).toBeTruthy();
    return match.id;
}

// #20 — Create, organize and manage pages

test('#20 creates a page from workspace, publishes it, and shows it in sidebar and frontend', async ({ page, site }) => {
    await site.open(page, 'home');
    await page.locator('[data-wm-action="new"]').click();

    const editorIframe = page.locator('iframe.wm-editor');
    await expect(editorIframe).toBeVisible();
    const editorFrame = page.frameLocator('iframe.wm-editor');

    const canvas = editorFrame.frameLocator('iframe[name="editor-canvas"]');
    const titleBox = canvas.getByRole('textbox', { name: 'Add title' });
    await expect(titleBox).toBeVisible({ timeout: 20_000 });

    await titleBox.fill('Onboarding Guide');
    await titleBox.press('Enter');
    const bodyBlock = canvas.locator('[data-type="core/paragraph"]').first();
    await expect(bodyBlock).toBeVisible();
    await bodyBlock.fill('Welcome to the team handbook.');
    await expect(bodyBlock).toHaveText('Welcome to the team handbook.');

    await publishPage(editorFrame);

    let pageId;
    let visitor;
    await test.step('Workspace receives saved event and refreshes tree.', async () => {
        const sidebarItem = page.locator('#wm-tree [data-wm-action="tree-open"]', { hasText: 'Onboarding Guide' });
        await expect(sidebarItem).toBeVisible({ timeout: 15_000 });

        pageId = Number(await sidebarItem.getAttribute('data-id'));
        expect(pageId).toBeGreaterThan(0);

        await sidebarItem.click();
        await expect(page.locator('#wm-content h1')).toHaveText('Onboarding Guide');
        await expect(page.locator('.wm-doc-body')).toContainText('Welcome to the team handbook.');

        // Verify public frontend rendering persists.
        visitor = await site.visitor();
        await visitor.goto(`/?page_id=${pageId}`);
        await expect(visitor.getByRole('heading', { name: 'Onboarding Guide' })).toBeVisible();
        await expect(visitor.getByText('Welcome to the team handbook.')).toBeVisible();
    });
});

test('#20 publishes Internal for site members, then switches to Public and back to Private', async ({ page, site }) => {
    const title = 'Staff handbook visibility';
    const body = 'Site members can read this handbook.';
    const id = await site.createPage(title, paragraphBlock(body), { status: 'draft' });
    await site.open(page, 'edit/' + id);
    const editor = page.frameLocator('iframe.wm-editor');
    await ensurePageSidebarOpen(editor);
    const visibility = editor.getByRole('combobox', { name: 'Visibility', exact: true });
    await expect(visibility).toHaveValue('private');
    await visibility.selectOption('internal');
    await saveEditor(editor);
    const reader = await site.login('reader');
    await site.open(reader, 'home');
    await expect(reader.locator('#wm-tree')).not.toContainText(title);
    await editor.locator('button.editor-post-publish-panel__toggle').click();
    const panel = editor.locator('.editor-post-publish-panel');
    await expect(panel.getByRole('combobox', { name: 'Visibility at publication' })).toHaveValue('internal');
    await panel.locator('button.editor-post-publish-button').click();
    await expect.poll(async () => (await site.api('GET', '/wp/v2/pages/' + id + '?context=edit')).status).toBe('private');
    const visitor = await site.visitor();
    const url = '/?page_id=' + id;
    await visitor.goto(url);
    await expect(visitor.locator('body')).not.toContainText(body);
    await reader.goto(url);
    await expect(reader.locator('.wm-doc-body')).toContainText(body);
    await expect(reader.locator('article')).toContainText('Published · Internal');
    await expect(reader.getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);

    let previous = 'internal';
    for (const audience of ['public', 'internal', 'private']) {
        await site.open(page, 'edit/' + id);
        await ensurePageSidebarOpen(editor);
        await expect(visibility).toHaveValue(previous);
        await visibility.selectOption(audience);
        await saveEditor(editor);
        await visitor.goto(url);
        if (audience === 'public') await expect(visitor.locator('body')).toContainText(body);
        else await expect(visitor.locator('body')).not.toContainText(body);
        await reader.goto(url);
        if (audience === 'private') await expect(reader.locator('body')).not.toContainText(body);
        else await expect(reader.locator('body')).toContainText(body);
        previous = audience;
    }

    await test.step('Exercise Gutenberg\'s actual Schedule button with a saved audience.', async () => {
        const planned = await site.createPage('Next handbook', paragraphBlock(body), { status: 'draft' });
        await site.open(page, 'edit/' + planned);
        await ensurePageSidebarOpen(editor);
        await visibility.selectOption('internal');
        await saveEditor(editor);
        const tomorrow = new Date(Date.now() + 86400000).toISOString().slice(0, 19);
        await editor.locator('body').evaluate((_, date) => window.wp.data.dispatch('core/editor').editPost({ date }), tomorrow);
        await editor.locator('button.editor-post-publish-panel__toggle').click();
        await panel.getByRole('button', { name: 'Schedule', exact: true }).click();
        const scheduled = () => site.api('GET', '/wp/v2/pages/' + planned + '?context=edit');
        await expect.poll(async () => (await scheduled()).status).toBe('future');
        expect(await scheduled()).toMatchObject({ date: tomorrow, meta: { _wp_mem_audience: 'internal' } });
        await reader.goto('/?page_id=' + planned);
        await expect(reader.locator('body')).not.toContainText(body);
    });
});

test('#20 searches pages, publishes a draft via Quick Edit, and trashes and restores in workspace', async ({ page, site }) => {
    await site.createPage('Launch Checklist', paragraphBlock('Verify release steps.'));
    const draftId = await site.createPage('Launch Draft', paragraphBlock('Draft release notes.'), { status: 'draft' });
    await site.createPage('Billing Policy', paragraphBlock('Quarterly invoicing rules.'));

    await page.goto('/wp-admin/edit.php?post_type=page');
    await page.locator('#post-search-input').fill('Launch');
    await page.locator('#search-submit').click();

    await expect(page.locator('#the-list')).toContainText('Launch Checklist');
    await expect(page.locator('#the-list')).toContainText('Launch Draft');
    await expect(page.locator('#the-list')).not.toContainText('Billing Policy');

    // Promote Launch Draft out of draft via Quick Edit.
    const inlineRow = await openQuickEdit(page, draftId);
    await inlineRow.locator('select[name="_status"]').selectOption('publish');
    await saveQuickEdit(page, draftId);

    await page.reload();
    const draftRow = page.locator(`#post-${draftId}`);
    await expect(draftRow).toContainText('Launch Draft');
    await expect(draftRow.locator('.post-state', { hasText: 'Draft' })).toHaveCount(0);

    // Move Launch Draft to trash from the wp-mem workspace.
    await site.open(page, `read/${draftId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Launch Draft');
    await page.getByRole('button', { name: 'Export and history' }).click();
    await page.getByRole('menuitem', { name: 'Move to trash' }).click();

    const trashDialog = page.getByRole('dialog', { name: 'Move to trash?' });
    await expect(trashDialog).toBeVisible();
    await trashDialog.getByRole('button', { name: 'Move to trash' }).click();

    await expect(page.locator('#wm-tree [data-wm-action="tree-open"]', { hasText: 'Launch Draft' })).toHaveCount(0);

    // Open Trash modal and restore Launch Draft.
    await page.locator('[data-wm-action="trash"]').click();
    const trashModal = page.getByRole('dialog', { name: 'Trash' });
    await expect(trashModal).toContainText('Launch Draft');
    await trashModal.locator('div, section, li').filter({ hasText: 'Launch Draft' }).getByRole('button', { name: 'Restore' }).first().click();

    const confirmRestore = page.getByRole('dialog', { name: 'Restore page?' });
    await expect(confirmRestore).toBeVisible();
    await confirmRestore.getByRole('button', { name: 'Restore' }).click();

    await expect(page.locator('#wm-content h1')).toHaveText('Launch Draft');
    await expect(page.locator('#wm-tree [data-wm-action="tree-open"]', { hasText: 'Launch Draft' })).toBeVisible();
});

test('#20 shows draft sharing before collaboration loads and distinguishes edit access from Edit (#443, #445)', async ({ page, site }) => {
    const id = await site.createPage('Handoff for review', paragraphBlock('Check the guide.'), { status: 'draft' });
    const sharing = `/wp-mem/v1/sharing/pages/${id}`;
    const gate = Promise.withResolvers();
    await page.route(url => decodeURIComponent(url.href).includes(sharing), async route => {
        await gate.promise;
        await route.continue();
    });
    try {
        await site.open(page, 'read/' + id);
        await expect(page.locator('article')).toContainText('Draft · Not shared (visible to the owner and workspace editors)');
        await expect(page.locator('.wm-access-level')).toHaveCount(0);
    } finally {
        gate.resolve();
    }
    await expect(page.locator('.wm-resharing-status')).toContainText('Resharing: Owner only');
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share page' });
    await dialog.getByLabel('Access', { exact: true }).selectOption('edit');
    await dialog.getByLabel('Email address').fill('reader@example.test');
    await dialog.getByRole('button', { name: 'Grant access' }).click();
    await expect(dialog).toContainText('reader · edit');
    await dialog.getByRole('button', { name: 'Close', exact: true }).click();
    await expect(page.locator('article')).toContainText('Draft · Shared');
    await expect(page.locator('.wm-resharing-status')).toContainText('Resharing: Owner only');
    const collaborator = await site.login('reader');
    await site.open(collaborator, 'read/' + id);
    const actions = collaborator.locator('#wm-page-actions');
    await expect(actions.locator('.wm-access-level')).toHaveText('Can edit');
    await expect(actions.getByText('Edit', { exact: true })).toHaveCount(1);
    await expect(collaborator.locator('article')).toContainText('Draft · Shared');
    await actions.getByRole('button', { name: 'Edit', exact: true }).click();
    await expect(collaborator.getByLabel('Content', { exact: true })).toBeEditable();
});

test('#20 hides draft, private, and trashed pages from readers in workspace and frontend', async ({
    page,
    site,
}) => {
    await site.createPage('Launch Checklist', paragraphBlock('Public launch steps.'));
    const draftId = await site.createPage('Launch Draft', paragraphBlock('Secret draft notes.'), { status: 'draft' });
    const privateId = await site.createPage('Launch Budget', paragraphBlock('Private budget numbers.'), {
        status: 'private',
    });
    const passwordId = await site.createPage('Launch Vault', paragraphBlock('Password protected launch details.'), {
        password: 'vault-e2e-password',
    });
    const privatePasswordRes = await site.post('/wp/v2/pages', {
        title: 'Launch Private Vault',
        content: paragraphBlock('Private password protected launch details.'),
        status: 'publish',
        password: 'vault-private-password',
    });
    expect(privatePasswordRes.status).toBe('private');
    const privatePasswordId = privatePasswordRes.id;
    const trashedId = await site.createPage('Old Launch Plan', paragraphBlock('Retired plan.'));
    await site.api('DELETE', `/wp/v2/pages/${trashedId}`);

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');

    const tree = readerPage.locator('#wm-tree');
    await expect(tree).toContainText('Launch Checklist');
    await expect(tree).not.toContainText('Launch Draft');
    await expect(tree).not.toContainText('Launch Budget');
    await expect(tree).not.toContainText('Launch Vault');
    await expect(tree).not.toContainText('Launch Private Vault');
    await expect(tree).not.toContainText('Old Launch Plan');

    await test.step('Workspace search modal also restricts results to readable published pages.', async () => {
        await readerPage.locator('[data-wm-action="search"]').click();
        const searchModal = readerPage.getByRole('dialog', { name: 'Search workspace' });
        await searchModal.getByRole('searchbox', { name: 'Search' }).fill('Launch');
        const resultsMenu = searchModal.getByRole('menu', { name: 'Results and actions' });
        await expect(resultsMenu).toContainText('Launch Checklist');
        await expect(resultsMenu).not.toContainText('Launch Draft');
        await expect(resultsMenu).not.toContainText('Launch Budget');
        await expect(resultsMenu).not.toContainText('Launch Vault');
        await expect(resultsMenu).not.toContainText('Launch Private Vault');
        await expect(resultsMenu).not.toContainText('Old Launch Plan');

        // Regression #560: REST and workspace reader return identical unavailable error for private/public password-protected, private, and nonexistent IDs.
        const unavailableProbes = [privatePasswordId, passwordId, privateId, 999999];
        const probeResults = [];
        for (const probeId of unavailableProbes) {
            const res = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/document/${probeId}`);
            expect(res.status).toBe(403);
            expect(res.body?.code).toBe('wp_mem_document_unavailable');
            expect(res.body?.message).toBe('This page is not available.');
            probeResults.push({ status: res.status, code: res.body?.code, message: res.body?.message });
        }
        for (const entry of probeResults) {
            expect(entry).toEqual(probeResults.at(-1));
        }

        for (const probeId of [privatePasswordId, passwordId, privateId, 999999]) {
            await site.open(readerPage, `read/${probeId}`);
            const errNotice = readerPage.locator('#wm-content .components-notice.is-error');
            await expect(errNotice).toBeVisible();
            await expect(errNotice).toContainText('This page is not available.');
            await expect(errNotice).not.toContainText(/password/i);
        }

        // Admin still reads the private and published password-protected pages in the workspace.
        await site.open(page, `read/${privatePasswordId}`);
        await expect(page.locator('#wm-content h1')).toHaveText('Launch Private Vault');
        await expect(page.locator('#wm-content')).toContainText('Private password protected launch details.');

        await site.open(page, `read/${passwordId}`);
        await expect(page.locator('#wm-content h1')).toHaveText('Launch Vault');
        await expect(page.locator('#wm-content')).toContainText('Password protected launch details.');

        // Frontend hides draft and private pages from reader.
        await readerPage.goto(`/?page_id=${draftId}`);
        await expect(readerPage.locator('body')).not.toContainText('Secret draft notes.');

        await readerPage.goto(`/?page_id=${privateId}`);
        await expect(readerPage.locator('body')).not.toContainText('Private budget numbers.');
    });
});

// #21 — Nest pages under one another

test('#21 nests pages three levels deep via Gutenberg and navigates through subpages and tree', async ({ page, site }) => {
    const rootId = await site.createPage('Atlas Project', paragraphBlock('Top-level project hub.'));
    const childId = await site.createPage('Atlas Brief', paragraphBlock('Brief overview.'), { parent: rootId });
    const grandchildId = await site.createPage('Kickoff Notes', paragraphBlock('First meeting summary.'));

    // Nest Kickoff Notes under Atlas Brief using Gutenberg Page settings.
    await site.editor(page, grandchildId);
    await setGutenbergParent(page, 'Atlas Brief');
    await saveEditor(page);

    // Navigate down the 3-level hierarchy in wp-mem workspace.
    await site.open(page, `read/${rootId}`);
    await expect(page.locator('#wm-content h2', { hasText: 'Subpages' })).toBeVisible();
    await page.locator('#wm-content').getByRole('menuitem', { name: 'Atlas Brief' }).click();

    await expect(page.locator('#wm-content h1')).toHaveText('Atlas Brief');
    await page.locator('#wm-content').getByRole('menuitem', { name: 'Kickoff Notes' }).click();

    await expect(page.locator('#wm-content h1')).toHaveText('Kickoff Notes');

    await test.step('Sidebar tree automatically expands ancestors and indents each level deeper.', async () => {
        const rootRow = page.locator(`#wm-tree [data-wm-action="tree-open"][data-id="${rootId}"]`);
        const childRow = page.locator(`#wm-tree [data-wm-action="tree-open"][data-id="${childId}"]`);
        const grandchildRow = page.locator(`#wm-tree [data-wm-action="tree-open"][data-id="${grandchildId}"]`);
        await expect(rootRow).toBeVisible();
        await expect(childRow).toBeVisible();
        await expect(grandchildRow).toBeVisible();

        const indents = await Promise.all(
            [rootRow, childRow, grandchildRow].map((loc) =>
                loc.evaluate((el) => parseFloat(getComputedStyle(el.parentElement).paddingInlineStart) || 0)
            )
        );
        expect(indents[1]).toBeGreaterThan(indents[0]);
        expect(indents[2]).toBeGreaterThan(indents[1]);
    });
});

test('#21 orders nested siblings by menu order then title, hides trashed children, and persists tree expansion', async ({ page, site }) => {
    const parentId = await site.createPage('Atlas Project', paragraphBlock('Project root.'));
    await site.createPage('Meeting Notes', paragraphBlock('Notes.'), { parent: parentId, menu_order: 2 });
    await site.createPage('Decisions', paragraphBlock('Decisions.'), { parent: parentId, menu_order: 2 });
    await site.createPage('Atlas Brief', paragraphBlock('Brief.'), { parent: parentId, menu_order: 1 });
    const retiredId = await site.createPage('Retired Spec', paragraphBlock('Old.'), {
        parent: parentId,
        menu_order: 1,
    });
    await site.api('DELETE', `/wp/v2/pages/${retiredId}`);

    await site.open(page, `read/${parentId}`);
    const subpages = page.locator('#wm-content section').filter({ hasText: 'Subpages' }).getByRole('menuitem');
    await expect(subpages).toHaveText(['Atlas Brief', 'Decisions', 'Meeting Notes']);

    await test.step('Expand Atlas Project in sidebar tree and verify ordering + omission of trashed child.', async () => {
        const expandBtn = page.getByRole('button', { name: 'Expand Atlas Project' });
        await expect(expandBtn).toHaveAttribute('aria-expanded', 'false');
        await expandBtn.click();
        await expect(page.getByRole('button', { name: 'Collapse Atlas Project' })).toHaveAttribute('aria-expanded', 'true');

        const treeItems = page.locator('#wm-tree [data-wm-action="tree-open"]');
        const visibleTitles = await treeItems.allInnerTexts();
        const atlasIdx = visibleTitles.indexOf('Atlas Project');
        expect(visibleTitles.slice(atlasIdx, atlasIdx + 4)).toEqual([
            'Atlas Project',
            'Atlas Brief',
            'Decisions',
            'Meeting Notes',
        ]);
        expect(visibleTitles).not.toContain('Retired Spec');

        // Persisted expansion survives reload.
        await page.reload();
        await expect(page.locator('#wm-sidebar')).toBeVisible();
        await expect(page.locator('#wm-tree [data-wm-action="tree-open"]', { hasText: 'Atlas Brief' })).toBeVisible();
    });
});

test('#21 displays more than 50 readable subpages and more than 30 readable siblings without hiding later pages (#580)', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage('Large Handbook 580', paragraphBlock('Parent folder with 51+ subpages.'));

    // Create earlier-sorting private and password-protected children alongside 51 readable public children.
    await site.createPage('Item 00 Private', paragraphBlock('Hidden private child.'), {
        parent: parentId,
        status: 'private',
        menu_order: 1,
    });
    await site.createPage('Item 00 Locked', paragraphBlock('Hidden locked child.'), {
        parent: parentId,
        password: 'e2e-child-pass',
        menu_order: 1,
    });

    const childIds = [];
    for (let batchStart = 1; batchStart <= 51; batchStart += 10) {
        const batch = [];
        for (let i = batchStart; i <= Math.min(51, batchStart + 9); i += 1) {
            const label = `Item ${String(i).padStart(2, '0')}`;
            batch.push(
                site.createPage(label, paragraphBlock(`Body for ${label}.`), {
                    parent: parentId,
                    menu_order: 2,
                })
            );
        }
        childIds.push(...(await Promise.all(batch)));
    }
    const firstChildId = childIds[0];
    const thirtyFirstId = childIds[30];
    const fiftyFirstId = childIds[50];

    // Reader sees all 51 readable subpages including Item 51 and zero hidden children.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${parentId}`);
    const readerSubpages = readerPage.locator('#wm-content section').filter({ hasText: 'Subpages' }).getByRole('menuitem');
    await expect(readerSubpages).toHaveCount(51);
    await expect(readerSubpages.nth(50)).toHaveText('Item 51');
    await expect(readerPage.locator('#wm-content')).not.toContainText('Item 00 Private');
    await expect(readerPage.locator('#wm-content')).not.toContainText('Item 00 Locked');

    // Navigate to Item 51 directly from Subpages, then verify Related pages lists all 50 readable siblings past 30.
    await readerSubpages.nth(50).click();
    await expect(readerPage).toHaveURL(new RegExp(`#/read/${fiftyFirstId}$`));
    await expect(readerPage.locator('#wm-content h1')).toHaveText('Item 51');

    await site.open(readerPage, `read/${firstChildId}`);
    const readerRelated = readerPage.locator('[data-wp-mem-related-pages]');
    await expect(readerRelated.getByRole('menuitem')).toHaveCount(50);
    await expect(readerRelated).toContainText('Item 31');
    await expect(readerRelated).toContainText('Item 51');
    await expect(readerRelated).not.toContainText('Item 00 Private');
    await expect(readerRelated).not.toContainText('Item 00 Locked');

    // Clicking the 31st sibling in Related pages opens it cleanly.
    await readerRelated.getByRole('menuitem', { name: /Item 31/ }).click();
    await expect(readerPage).toHaveURL(new RegExp(`#/read/${thirtyFirstId}$`));
    await expect(readerPage.locator('#wm-content h1')).toHaveText('Item 31');

    // Admin sees all 53 children (including private and password-protected) on the parent page.
    await site.open(page, `read/${parentId}`);
    const adminSubpages = page.locator('#wm-content section').filter({ hasText: 'Subpages' }).getByRole('menuitem');
    await expect(adminSubpages).toHaveCount(53);
    await expect(adminSubpages.nth(52)).toHaveText('Item 51');
});

// #22 — Move a page to a new parent

test('#22 moves a page and its child subtree to a new parent via Quick Edit', async ({ page, site }) => {
    const productId = await site.createPage('Product', paragraphBlock('Product area.'));
    const engId = await site.createPage('Engineering', paragraphBlock('Engineering area.'));
    const apiSpecId = await site.createPage('API Spec', paragraphBlock('API specification.'), {
        parent: productId,
    });
    const authFlowId = await site.createPage('Auth Flow', paragraphBlock('OAuth flow.'), { parent: apiSpecId });
    await site.createPage('Roadmap', paragraphBlock('Product roadmap.'), { parent: productId });

    await page.goto('/wp-admin/edit.php?post_type=page');
    const inlineRow = await openQuickEdit(page, apiSpecId);
    await inlineRow.locator('select[name="post_parent"]').selectOption(String(engId));
    await saveQuickEdit(page, apiSpecId);

    // Product keeps Roadmap and no longer lists API Spec.
    await site.open(page, `read/${productId}`);
    const productSubpages = page.locator('#wm-content section').filter({ hasText: 'Subpages' }).getByRole('menuitem');
    await expect(productSubpages).toHaveText(['Roadmap']);

    // Engineering now lists API Spec.
    await site.open(page, `read/${engId}`);
    const engSubpages = page.locator('#wm-content section').filter({ hasText: 'Subpages' }).getByRole('menuitem');
    await expect(engSubpages).toHaveText(['API Spec']);

    await test.step('Child Auth Flow moved along with API Spec under Engineering.', async () => {
        await site.open(page, `read/${authFlowId}`);
        const crumbButtons = page.locator('#wm-breadcrumbs button');
        await expect(crumbButtons).toHaveText(['Engineering', 'API Spec']);
        await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Auth Flow');
    });
});

test('#22 promotes a nested page to top level in Gutenberg and prevents circular parent selection', async ({ page, site }) => {
    const productId = await site.createPage('Product', paragraphBlock('Product hub.'));
    const apiSpecId = await site.createPage('API Spec', paragraphBlock('API specification.'), {
        parent: productId,
    });
    const authFlowId = await site.createPage('Auth Flow', paragraphBlock('OAuth flow.'), { parent: apiSpecId });

    await test.step('WordPress Quick Edit Parent dropdown excludes the page itself and its descendants.', async () => {
        await page.goto('/wp-admin/edit.php?post_type=page');
        const productInline = await openQuickEdit(page, productId);
        const parentOptionValues = await productInline
            .locator('select[name="post_parent"] option')
            .evaluateAll((opts) => opts.map((o) => o.value));
        expect(parentOptionValues).not.toContain(String(productId));
        expect(parentOptionValues).not.toContain(String(apiSpecId));
        expect(parentOptionValues).not.toContain(String(authFlowId));

        // Promote API Spec to top-level in Gutenberg.
        await site.editor(page, apiSpecId);
        await setGutenbergParent(page, null);
        await saveEditor(page);

        // Verify API Spec is now top-level (no ancestor buttons) and Product has no subpages.
        await site.open(page, `read/${apiSpecId}`);
        await expect(page.locator('#wm-breadcrumbs button')).toHaveCount(0);
        await expect(page.locator('#wm-breadcrumbs span')).toHaveText('API Spec');

        await site.open(page, `read/${productId}`);
        await expect(page.locator('#wm-content h2', { hasText: 'Subpages' })).toHaveCount(0);
    });
});

test('#22 redirects moved child and descendant URLs under post-name permalinks without guessing duplicate slugs or leaking denied targets', async ({
    page,
    site,
}) => {
    await enablePostNamePermalinks(page);

    const productId = await site.createPage('Product', paragraphBlock('Product hub.'));
    const engineeringId = await site.createPage('Engineering', paragraphBlock('Engineering hub.'));
    const operationsId = await site.createPage('Operations', paragraphBlock('Operations hub.'));

    const prodOverviewId = await site.createPage('Overview', paragraphBlock('Product overview body.'), {
        parent: productId,
    });
    const metricsId = await site.createPage('Metrics', paragraphBlock('Quarterly metrics body.'), {
        parent: prodOverviewId,
    });
    await site.createPage('Overview', paragraphBlock('Operations overview summary.'), {
        parent: operationsId,
    });

    const [oldOverview, oldMetrics] = await Promise.all([
        site.api('GET', `/wp/v2/pages/${prodOverviewId}`),
        site.api('GET', `/wp/v2/pages/${metricsId}`),
    ]);
    const oldOverviewUrl = oldOverview.link;
    const oldMetricsUrl = oldMetrics.link;
    expect(new URL(oldOverviewUrl).pathname).toMatch(/\/product\/overview\/$/);
    expect(new URL(oldMetricsUrl).pathname).toMatch(/\/product\/overview\/metrics\/$/);

    // Move Product/Overview -> Engineering/Overview, then promote to root (successive moves).
    await site.post(`/wp/v2/pages/${prodOverviewId}`, { parent: engineeringId });
    await site.post(`/wp/v2/pages/${prodOverviewId}`, { parent: 0 });

    const [finalOverview, finalMetrics] = await Promise.all([
        site.api('GET', `/wp/v2/pages/${prodOverviewId}`),
        site.api('GET', `/wp/v2/pages/${metricsId}`),
    ]);
    expect(new URL(finalOverview.link).pathname).toMatch(/\/overview\/$/);
    expect(new URL(finalMetrics.link).pathname).toMatch(/\/overview\/metrics\/$/);

    let readerPage;
    await test.step('Follow old URLs in a separate reader browser: single-hop 301 straight to current destination.', async () => {
        readerPage = await site.login('reader');
        const overviewHop = await readerPage.request.get(oldOverviewUrl, { maxRedirects: 0 });
        expect(overviewHop.status()).toBe(301);
        expect(overviewHop.headers().location).toBe(finalOverview.link);

        const metricsHop = await readerPage.request.get(oldMetricsUrl, { maxRedirects: 0 });
        expect(metricsHop.status()).toBe(301);
        expect(metricsHop.headers().location).toBe(finalMetrics.link);

    });
    await test.step('Following old child URL loads the moved Overview (not Operations/Overview) with updated trail.', async () => {
        await readerPage.goto(oldOverviewUrl);
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Overview');
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Product overview body.');
        await expect(readerPage.locator('.wm-doc-body')).not.toContainText('Operations overview summary.');
        await expect(readerPage.locator('#wm-breadcrumbs button')).toHaveCount(0);
        await expect(readerPage.locator('#wm-breadcrumbs span')).toHaveText('Overview');

        // Following old descendant URL loads Metrics with its updated parent breadcrumb trail.
        await readerPage.goto(oldMetricsUrl);
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Metrics');
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Quarterly metrics body.');
        await expect(readerPage.locator('#wm-breadcrumbs button')).toHaveText(['Overview']);
        await expect(readerPage.locator('#wm-breadcrumbs span')).toHaveText('Metrics');

        // Plain page_id URL still reaches the exact moved object.
        await readerPage.goto(`/?page_id=${prodOverviewId}`);
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Overview');
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Product overview body.');

    });
    await test.step('Unrecorded path with duplicate slug returns 404 instead of guessing Operations/Overview.', async () => {
        const unrecordedRes = await readerPage.request.get('/legacy/overview/', { maxRedirects: 0 });
        expect(unrecordedRes.status()).toBe(404);

    });
    let readerId;
    await test.step('Making the moved target private denies old URL redirects, plain page_id slug leaks, and REST reads.', async () => {
        await site.post(`/wp/v2/pages/${prodOverviewId}`, { status: 'private' });
        const deniedOld = await readerPage.request.get(oldOverviewUrl, { maxRedirects: 0 });
        expect(deniedOld.status()).toBe(404);
        const deniedPlain = await readerPage.request.get(`/?page_id=${prodOverviewId}`, { maxRedirects: 0 });
        expect(deniedPlain.status()).toBe(404);
        await site.open(readerPage, 'home');
        const deniedRest = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/document/${prodOverviewId}`);
        expect(deniedRest.status).toBe(403);

        // Granting explicit page access restores single-hop redirect and workspace read access for reader.
        readerId = await getUserIdByLogin(site, 'reader');
        await grantPageAccess(site, prodOverviewId, readerId, 'view');
        const privateOverview = await site.api('GET', `/wp/v2/pages/${prodOverviewId}`);
        const grantedHop = await readerPage.request.get(oldOverviewUrl, { maxRedirects: 0 });
        expect(grantedHop.status()).toBe(301);
        expect([privateOverview.link, `${new URL(oldOverviewUrl).origin}/?page_id=${prodOverviewId}`]).toContain(
            grantedHop.headers().location
        );
        await readerPage.goto(oldOverviewUrl);
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Overview');
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Product overview body.');
    });
});

// #23 — Make a copy of a page

test('#23 duplicates a nested page from Pages list preserving blocks, parent, excerpt, and regenerating block IDs', async ({ page, site }) => {
    const parentId = await site.createPage('Projects', paragraphBlock('All projects.'));
    const nestedContent = [
        paragraphBlock('Deliver the onboarding refresh by August.'),
        '<!-- wp:group {"layout":{"type":"constrained"}} -->',
        '<div class="wp-block-group">',
        headingBlock('Milestones', 2),
        paragraphBlock('Beta opens July 15.'),
        '</div>',
        '<!-- /wp:group -->',
    ].join('\n');

    const sourceId = await site.createPage('Q3 Brief', nestedContent, {
        parent: parentId,
        excerpt: 'Scope and timeline for the Q3 launch.',
        comment_status: 'closed',
    });

    const sourceBefore = await site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`);
    const sourceBlockIds = [...sourceBefore.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
    expect(sourceBlockIds.length).toBeGreaterThanOrEqual(3);

    await page.goto('/wp-admin/edit.php?post_type=page');
    const row = page.locator(`#post-${sourceId}`);
    await row.hover();
    await row.getByRole('link', { name: /Duplicate.*Q3 Brief/i }).click();

    await page.waitForURL(/\/wp-admin\/post\.php\?post=\d+&action=edit/);
    const copyId = Number(new URL(page.url()).searchParams.get('post'));
    expect(copyId).toBeGreaterThan(0);
    expect(copyId).not.toBe(sourceId);

    const copyData = await site.api('GET', `/wp/v2/pages/${copyId}?context=edit`);
    expect(copyData.title.raw).toBe('Copy of Q3 Brief');
    expect(copyData.status).toBe('draft');
    expect(copyData.parent).toBe(parentId);
    expect(copyData.excerpt.raw).toBe('Scope and timeline for the Q3 launch.');
    expect(copyData.comment_status).toBe('closed');
    expect(copyData.content.raw).toContain('Deliver the onboarding refresh by August.');
    expect(copyData.content.raw).toContain('Milestones');
    expect(copyData.content.raw).toContain('Beta opens July 15.');

    let copyBlockIds;
    let sourceAfter;
    await test.step('Block IDs must be freshly generated so duplicated blocks don\'t collide with the source.', async () => {
        copyBlockIds = [...copyData.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
        expect(copyBlockIds.length).toBeGreaterThanOrEqual(3);
        for (const id of copyBlockIds) {
            expect(sourceBlockIds).not.toContain(id);
        }

        // Original page stays published and unchanged.
        sourceAfter = await site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`);
        expect(sourceAfter.status).toBe('publish');
        expect(sourceAfter.title.raw).toBe('Q3 Brief');
    });
});

test('#23 duplicates a page from the Gutenberg editor action and assigns unique slugs to repeated copies', async ({ page, site }) => {
    const sourceId = await site.createPage('Design Doc', paragraphBlock('Initial architecture spec.'));

    // First copy via the Page settings sidebar Duplicate page button.
    await site.editor(page, sourceId);
    await ensurePageSidebarOpen(page);
    await page.getByRole('button', { name: 'Duplicate page', exact: true }).click();

    await page.waitForURL(new RegExp(`/wp-admin/post\\.php\\?post=(?!${sourceId}\\b)\\d+&action=edit`));
    const copy1Id = Number(new URL(page.url()).searchParams.get('post'));
    expect(copy1Id).not.toBe(sourceId);

    let sourceAfter;
    await test.step('Second copy from Gutenberg editor confirms sequential unique slugs.', async () => {
        await site.editor(page, sourceId);
        await ensurePageSidebarOpen(page);
        await page.getByRole('button', { name: 'Duplicate page', exact: true }).click();

        await page.waitForURL(new RegExp(`/wp-admin/post\\.php\\?post=(?!${sourceId}\\b)(?!${copy1Id}\\b)\\d+&action=edit`));
        const copy2Id = Number(new URL(page.url()).searchParams.get('post'));
        expect(copy2Id).not.toBe(sourceId);
        expect(copy2Id).not.toBe(copy1Id);

        const [copy1, copy2] = await Promise.all([
            site.api('GET', `/wp/v2/pages/${copy1Id}?context=edit`),
            site.api('GET', `/wp/v2/pages/${copy2Id}?context=edit`),
        ]);

        expect(copy1.title.raw).toBe('Copy of Design Doc');
        expect(copy2.title.raw).toBe('Copy of Design Doc');
        expect(copy1.status).toBe('draft');
        expect(copy2.status).toBe('draft');
        expect(copy1.slug).toBe('design-doc-copy');
        expect(copy2.slug).toBe('design-doc-copy-2');

        // Editing copy 1 leaves original Design Doc unchanged.
        const canvas1 = await site.editor(page, copy1Id);
        await canvas1.getByRole('textbox', { name: 'Add title' }).fill('Revised Copy');
        await saveEditor(page);

        sourceAfter = await site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`);
        expect(sourceAfter.title.raw).toBe('Design Doc');
    });
});

test('#23 preserves privacy when duplicating a private page and blocks readers from duplicating', async ({ page, site }) => {
    const privateId = await site.createPage('Salary Bands', paragraphBlock('Confidential compensation bands.'), {
        status: 'private',
    });

    await page.goto('/wp-admin/edit.php?post_type=page');
    const row = page.locator(`#post-${privateId}`);
    await row.hover();
    await row.getByRole('link', { name: /Duplicate.*Salary Bands/i }).click();
    await page.waitForURL(/\/wp-admin\/post\.php\?post=\d+&action=edit/);
    const copyId = Number(new URL(page.url()).searchParams.get('post'));

    const readerPage = await site.login('reader');
    await site.open(readerPage, 'home');
    await expect(readerPage.locator('#wm-tree')).not.toContainText('Salary Bands');
    await expect(readerPage.locator('#wm-tree')).not.toContainText('Copy of Salary Bands');

    // Reader cannot view duplicated private page on frontend.
    await readerPage.goto(`/?page_id=${copyId}`);
    await expect(readerPage.locator('body')).not.toContainText('Confidential compensation bands.');

    // Reader cannot invoke the duplicate REST endpoint on the private page.
    await site.open(readerPage, 'home');
    const res = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${privateId}/duplicate`, 'POST');
    expect(res.status).toBe(403);
});

test('#23 duplicates a shared page inside the workspace editor without native chrome or stale sharing and discussion state', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage('Projects', paragraphBlock('Project index.'));
    const nestedBody = [
        paragraphBlock('Agenda summary for leadership review.'),
        '<!-- wp:group {"layout":{"type":"constrained"}} -->',
        '<div class="wp-block-group">',
        headingBlock('Action items', 2),
        paragraphBlock('Confirm launch milestones.'),
        '</div>',
        '<!-- /wp:group -->',
    ].join('\n');
    const sourceId = await site.createPage('Q3 Agenda', nestedBody, {
        parent: parentId,
        status: 'private',
        excerpt: 'Private Q3 agenda.',
        comment_status: 'open',
    });

    let readerId;
    let sourceBlockIds;
    await test.step('Attach active grant, revoked grant history, share link, and editorial discussion note on source.', async () => {
        readerId = await getUserIdByLogin(site, 'reader');
        const editorId = await getUserIdByLogin(site, 'editor');
        await grantPageAccess(site, sourceId, readerId, 'view');
        const tempGrantId = await grantPageAccess(site, sourceId, editorId, 'view');
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${sourceId}/grants/${tempGrantId}`);
        await site.post(`/wp-mem/v1/sharing/pages/${sourceId}/links`, { level: 'view' });
        await site.post(`/wp-mem/v1/sharing/pages/${sourceId}/notes`, { content: 'Private editorial note on source.' });
        await site.post(`/wp-mem/v1/sharing/pages/${sourceId}/comments`, { content: 'Public comment on source.' });

        const sourceBefore = await site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`);
        sourceBlockIds = [...sourceBefore.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
        expect(sourceBlockIds.length).toBeGreaterThanOrEqual(3);

    });
    let canvas;
    await test.step('Open in embedded workspace editor and verify Duplicate page is discoverable in editor menus.', async () => {
        await site.open(page, `edit/${sourceId}`);
        const editorFrame = page.frameLocator('iframe.wm-editor');
        canvas = editorFrame.frameLocator('iframe[name="editor-canvas"]');
        await expect(canvas.locator('.block-editor-block-list__layout.is-root-container')).toBeVisible({ timeout: 20_000 });

        // Embedded editor hides native wp-admin chrome.
        await expect(editorFrame.locator('#wpadminbar')).toBeHidden();
        await expect(editorFrame.locator('#adminmenumain')).toBeHidden();

        // Check Options -> Panels menu exposes Duplicate page.
        await editorFrame.getByRole('button', { name: 'Options', exact: true }).click();
        const panelsItem = editorFrame.getByRole('menuitem', { name: 'Panels' });
        await expect(panelsItem).toBeVisible();
        await panelsItem.click();
        await expect(editorFrame.getByRole('menuitem', { name: 'Duplicate page' })).toBeVisible();
        await page.keyboard.press('Escape');
        await page.keyboard.press('Escape');

        // Duplicate directly from WordPress 7.2 Page Actions menu inside Page Settings.
        await ensurePageSidebarOpen(editorFrame);
        const actionsBtn = editorFrame.locator('.editor-sidebar').getByRole('button', { name: 'Actions', exact: true }).first();
        await expect(actionsBtn).toBeVisible();
        await actionsBtn.click();
        const duplicateAction = editorFrame.getByRole('menuitem', { name: 'Duplicate page', exact: true });
        await expect(duplicateAction).toBeVisible();
        await duplicateAction.click();

    });
    let copyId;
    let copyFrame;
    let copyCanvas;
    await test.step('Copy opens inside the workspace editor route without loading native admin chrome.', async () => {
        await expect(page).toHaveURL(new RegExp(`#/edit/(?!${sourceId}\\b)(\\d+)$`), { timeout: 20_000 });
        copyId = Number(page.url().match(/#\/edit\/(\d+)/)[1]);
        expect(copyId).toBeGreaterThan(0);
        expect(copyId).not.toBe(sourceId);
        await expect(page.locator('#wm-sidebar')).toBeVisible();

        copyFrame = page.frameLocator('iframe.wm-editor');
        copyCanvas = copyFrame.frameLocator('iframe[name="editor-canvas"]');
        await expect(copyCanvas.getByRole('textbox', { name: 'Add title' })).toHaveText('Copy of Q3 Agenda', {
            timeout: 20_000,
        });
        await expect(copyFrame.locator('#wpadminbar')).toBeHidden();
        await expect(copyFrame.locator('#adminmenumain')).toBeHidden();

    });
    await test.step('Verify fresh block IDs, clean sharing state (no active/revoked grants or links), and zero copied discussions.', async () => {
        const [copyData, copySharing, copyDiscussions] = await Promise.all([
            site.api('GET', `/wp/v2/pages/${copyId}?context=edit`),
            site.api('GET', `/wp-mem/v1/sharing/pages/${copyId}`),
            site.api('GET', `/wp-mem/v1/sharing/pages/${copyId}/discussions`),
        ]);
        expect(copyData.parent).toBe(parentId);
        expect(copyData.status).toBe('draft');
        expect(copyData.excerpt.raw).toBe('Private Q3 agenda.');
        const copyBlockIds = [...copyData.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
        expect(copyBlockIds.length).toBeGreaterThanOrEqual(3);
        for (const id of copyBlockIds) {
            expect(sourceBlockIds).not.toContain(id);
        }
        expect(copySharing.grants || []).toHaveLength(0);
        expect(copySharing.links || []).toHaveLength(0);
        expect(copySharing.invites || []).toHaveLength(0);
        expect(copyDiscussions.comments || []).toHaveLength(0);
        expect(copyDiscussions.notes || []).toHaveLength(0);

        // Edit the copy independently and confirm source keeps its title, grant, and discussion intact.
        await copyCanvas.getByRole('textbox', { name: 'Add title' }).fill('Q4 Agenda Draft');
        await saveEditor(copyFrame);

        const [sourceAfter, sourceSharing, sourceDiscussions] = await Promise.all([
            site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`),
            site.api('GET', `/wp-mem/v1/sharing/pages/${sourceId}`),
            site.api('GET', `/wp-mem/v1/sharing/pages/${sourceId}/discussions`),
        ]);
        expect(sourceAfter.title.raw).toBe('Q3 Agenda');
        expect((sourceSharing.grants || []).some((g) => g.userId === readerId)).toBe(true);
        expect((sourceDiscussions.comments || []).length).toBeGreaterThanOrEqual(1);
        expect((sourceDiscussions.notes || []).length).toBeGreaterThanOrEqual(1);

    });
    let readerPage;
    await test.step('Reader retains access to Q3 Agenda but has zero access to Copy of Q3 Agenda / Q4 Agenda Draft.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${sourceId}`);
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Q3 Agenda');
        await expect(readerPage.locator('#wm-tree')).not.toContainText('Q4 Agenda Draft');
        await expect(readerPage.locator('#wm-tree')).not.toContainText('Copy of Q3 Agenda');
        const copyDocRes = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/document/${copyId}`);
        expect(copyDocRes.status).toBe(403);
        const copyShareRes = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/sharing/pages/${copyId}`);
        expect(copyShareRes.status).toBe(403);
    });
});

// #24 — Links between pages

test('#24 searches pages in Gutenberg link picker, excludes trashed pages, and inserts a working internal link', async ({ page, site }) => {
    await site.createPage('Release Checklist', paragraphBlock('Verify changelog before deploy.'));
    const trashedId = await site.createPage('Old Release Plan', paragraphBlock('Deprecated plan.'));
    await site.api('DELETE', `/wp/v2/pages/${trashedId}`);

    const guideId = await site.createPage(
        'Shipping Guide',
        paragraphBlock('Read the release guide before shipping.')
    );

    const canvas = await site.editor(page, guideId);
    const para = canvas.locator('p', { hasText: 'Read the release guide before shipping.' });
    await expect(para).toBeVisible();

    // Select the exact phrase "release guide" inside the paragraph.
    await para.click();
    await para.evaluate((el) => {
        const textNode = el.firstChild;
        const idx = textNode.textContent.indexOf('release guide');
        const range = el.ownerDocument.createRange();
        range.setStart(textNode, idx);
        range.setEnd(textNode, idx + 'release guide'.length);
        const sel = el.ownerDocument.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    });

    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Link', exact: true }).click();
    const linkPopover = page.locator('.block-editor-link-control');
    await expect(linkPopover).toBeVisible();

    const urlInput = linkPopover.locator('input[type="text"], input[type="url"], input[role="combobox"]').first();
    await urlInput.fill('Release');

    const suggestion = linkPopover.locator('.block-editor-link-control__search-item', {
        hasText: 'Release Checklist',
    });
    await expect(suggestion).toBeVisible();
    await expect(
        linkPopover.locator('.block-editor-link-control__search-item', { hasText: 'Old Release Plan' })
    ).toHaveCount(0);

    await suggestion.click();
    await saveEditor(page);

    // Frontend renders the inline link with surrounding text intact and navigates to Release Checklist.
    await page.goto(`/?page_id=${guideId}`);
    const renderedPara = page.locator('p', { hasText: 'Read the release guide before shipping.' });
    await expect(renderedPara).toBeVisible();
    const link = renderedPara.getByRole('link', { name: 'release guide' });
    await expect(link).toBeVisible();
    await link.click();

    await expect(page.locator('main, article, body').first()).toContainText('Release Checklist');
    await expect(page.locator('main, article, body').first()).toContainText('Verify changelog before deploy.');
});

test('#24 retargets an existing internal link in Gutenberg while keeping its visible text', async ({ page, site }) => {
    const checklistId = await site.createPage('Release Checklist', paragraphBlock('Checklist body.'));
    await site.createPage('Hotfix Runbook', paragraphBlock('Cherry-pick the fix onto release branch.'));
    const checklistPage = await site.api('GET', `/wp/v2/pages/${checklistId}`);
    const guideId = await site.createPage(
        'Shipping Guide',
        paragraphBlock(`Read the <a href="${checklistPage.link}">release guide</a> before shipping.`)
    );

    const canvas = await site.editor(page, guideId);
    await canvas.getByRole('link', { name: 'release guide' }).click();

    const linkPopover = page.locator('.block-editor-link-control');
    await expect(linkPopover).toBeVisible();
    await linkPopover.getByRole('button', { name: 'Edit' }).click();

    const urlInput = linkPopover.getByRole('combobox').first();
    await urlInput.fill('Hotfix Runbook');
    await linkPopover.getByRole('option', { name: /^Hotfix Runbook\b/ }).click();
    const saveLinkBtn = linkPopover.getByRole('button', { name: /^Save$/ });
    if (await saveLinkBtn.isVisible()) {
        await saveLinkBtn.click();
    }
    await saveEditor(page);

    await page.goto(`/?page_id=${guideId}`);
    const link = page.getByRole('link', { name: 'release guide' });
    await expect(link).toBeVisible();
    await link.click();

    await expect(page.locator('main, article, body').first()).toContainText('Hotfix Runbook');
    await expect(page.locator('main, article, body').first()).toContainText('Cherry-pick the fix onto release branch.');
});

test('#24 finds readable Public, Internal, Private, and Draft pages with [[ and link picker, follows links, backlinks, and Related pages with no wiki configured (#491)', async ({
    page,
    site,
}) => {
    await enablePostNamePermalinks(page);

    const areaId = await site.createPage('LinkScope Area', paragraphBlock('Parent area for move check.'));
    const publicId = await site.createPage('LinkScope Public', paragraphBlock('Public overview content.'));
    const internalId = await site.createPage('LinkScope Internal', paragraphBlock('Internal team handbook.'), {
        status: 'private',
        meta: { _wp_mem_audience: 'internal' },
    });
    const privateId = await site.createPage('LinkScope Private', paragraphBlock('Confidential private plan.'), {
        status: 'private',
    });
    const draftId = await site.createPage('LinkScope Draft', paragraphBlock('Work-in-progress draft notes.'), {
        status: 'draft',
    });
    const trashedId = await site.createPage('LinkScope Trashed', paragraphBlock('Retired page.'));
    await site.api('DELETE', `/wp/v2/pages/${trashedId}`);
    let sourceId;
    let editorPage;
    await test.step('Published blog post with the same prefix confirms mixed search preserves non-page results.', async () => {
        await site.post('/wp/v2/posts', {
            title: 'LinkScope Blog Post',
            content: paragraphBlock('Published blog post body.'),
            status: 'publish',
            meta: { _wp_mem_explicit_public: true },
        });

        sourceId = await site.createPage(
            'LinkScope Hub',
            [
                paragraphBlock(''),
                paragraphBlock('Read the secret plan and external docs before launch.'),
            ].join('\n'),
            { status: 'private' }
        );

        // Editor opens and verifies readability of Public, Internal, Private, and Draft pages with no wiki configured.
        editorPage = await site.login('editor');
        for (const [id, title] of [
            [publicId, 'LinkScope Public'],
            [internalId, 'LinkScope Internal'],
            [privateId, 'LinkScope Private'],
            [draftId, 'LinkScope Draft'],
        ]) {
            await site.open(editorPage, `read/${id}`);
            await expect(editorPage.locator('#wm-content h1')).toHaveText(title);
        }

    });
    let canvas;
    let autocomplete;
    await test.step('Exercise Gutenberg [[ flow: suggestions include Public, Internal, Private, Draft (never Trashed),', async () => {
        // cancelling with Escape keeps keyboard focus in the paragraph, and choosing inserts the link.
        canvas = await site.editor(editorPage, sourceId);
        const firstPara = canvas.locator('[data-type="core/paragraph"]').first();
        await expect(firstPara).toBeVisible();
        await firstPara.click();
        await editorPage.keyboard.type('[[LinkScope');

        autocomplete = editorPage.locator('.components-autocomplete__popover');
        await expect(autocomplete).toBeVisible();
        await expect(autocomplete).toContainText('LinkScope Public');
        await expect(autocomplete).toContainText('LinkScope Internal');
        await expect(autocomplete).toContainText('LinkScope Private');
        await expect(autocomplete).toContainText('LinkScope Draft');
        await expect(autocomplete).toContainText('LinkScope Blog Post');
        await expect(autocomplete).not.toContainText('LinkScope Trashed');

        // Cancel [[ suggestion with Escape and confirm keyboard focus remains in the paragraph.
        await editorPage.keyboard.press('Escape');
        await expect(autocomplete).toBeHidden();
        await editorPage.keyboard.press('ControlOrMeta+a');
        await editorPage.keyboard.press('Backspace');
        await editorPage.keyboard.type('See [[LinkScope');
        const internalOpt = autocomplete.getByRole('option', { name: /LinkScope Internal/i }).first();
        await expect(internalOpt).toBeVisible();
        // Choose LinkScope Internal via keyboard navigation + Enter.
        for (let step = 0; step < 6; step += 1) {
            if ((await internalOpt.getAttribute('aria-selected')) === 'true') {
                break;
            }
            await editorPage.keyboard.press('ArrowDown');
        }
        await expect(internalOpt).toHaveAttribute('aria-selected', 'true');
        await editorPage.keyboard.press('Enter');
        await expect(firstPara.getByRole('link', { name: 'LinkScope Internal' })).toBeVisible();

    });
    let linkPopover;
    let urlInput;
    await test.step('Exercise Gutenberg Link picker: select custom text, verify Internal/Private/Draft suggestions,', async () => {
        // preserve custom link text on choose, cancel retarget cleanly, retarget to Internal (dedup backlinks),
        // and keep external linking working.
        const secondPara = canvas.locator('[data-type="core/paragraph"]').nth(1);
        const selectPhrase = async (phrase) => {
            await secondPara.click();
            await secondPara.evaluate((el, target) => {
                const walker = el.ownerDocument.createTreeWalker(el, NodeFilter.SHOW_TEXT);
                let node = walker.nextNode();
                while (node) {
                    const idx = node.textContent.indexOf(target);
                    if (idx !== -1) {
                        const range = el.ownerDocument.createRange();
                        range.setStart(node, idx);
                        range.setEnd(node, idx + target.length);
                        const sel = el.ownerDocument.getSelection();
                        sel.removeAllRanges();
                        sel.addRange(range);
                        return;
                    }
                    node = walker.nextNode();
                }
                throw new Error(`Phrase not found: ${target}`);
            }, phrase);
        };

        await selectPhrase('secret plan');
        await editorPage.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Link', exact: true }).click();
        linkPopover = editorPage.locator('.block-editor-link-control');
        await expect(linkPopover).toBeVisible();
        urlInput = linkPopover.locator('input[type="text"], input[type="url"], input[role="combobox"]').first();
        await urlInput.fill('LinkScope');
        await expect(linkPopover).toContainText('LinkScope Private');
        await expect(linkPopover).toContainText('LinkScope Internal');
        await expect(linkPopover).toContainText('LinkScope Draft');
        await expect(linkPopover).not.toContainText('LinkScope Trashed');
        await linkPopover.locator('.block-editor-link-control__search-item', { hasText: 'LinkScope Private' }).click();
        await expect(secondPara.getByRole('link', { name: 'secret plan' })).toBeVisible();

        // Cancel retargeting via Escape: link text and target stay intact.
        if (!(await linkPopover.isVisible())) {
            await secondPara.getByRole('link', { name: 'secret plan' }).click();
            await expect(linkPopover).toBeVisible();
        }
        await linkPopover.getByRole('button', { name: 'Edit' }).click();
        await linkPopover.getByRole('combobox').first().fill('LinkScope Draft');
        await expect(linkPopover).toContainText('LinkScope Draft');
        await editorPage.keyboard.press('Escape');
        await expect(secondPara.getByRole('link', { name: 'secret plan' })).toHaveAttribute('href', new RegExp(`page_id=${privateId}\\b`));

        // Retarget "secret plan" to LinkScope Internal while keeping its custom visible text.
        if (!(await linkPopover.isVisible())) {
            await secondPara.getByRole('link', { name: 'secret plan' }).click();
            await expect(linkPopover).toBeVisible();
        }
        await linkPopover.getByRole('button', { name: 'Edit' }).click();
        await linkPopover.getByRole('combobox').first().fill('LinkScope Internal');
        await linkPopover.getByRole('option', { name: /^LinkScope Internal\b/ }).click();
        const saveLinkBtn = linkPopover.getByRole('button', { name: /^Save$/ });
        if (await saveLinkBtn.isVisible()) {
            await saveLinkBtn.click();
        }
        await expect(secondPara.getByRole('link', { name: 'secret plan' })).toHaveAttribute('href', new RegExp(`page_id=${internalId}\\b`));

        // External URL linking still works in the same paragraph.
        await selectPhrase('external docs');
        await editorPage.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Link', exact: true }).click();
        const extInput = linkPopover.locator('input[type="text"], input[type="url"], input[role="combobox"]').first();
        await extInput.fill('https://example.test/docs');
        await extInput.press('Enter');
        await expect(secondPara.getByRole('link', { name: 'external docs' })).toHaveAttribute('href', 'https://example.test/docs');

        await saveEditor(editorPage);

    });
    let backlinksAside;
    let related;
    await test.step('Follow the saved link in the workspace with NO wiki configured; verify deduplicated backlink and Related pages.', async () => {
        await site.open(editorPage, `read/${sourceId}`);
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'LinkScope Internal' })).toBeVisible();
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'secret plan' })).toBeVisible();
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'external docs' })).toHaveAttribute(
            'href',
            'https://example.test/docs'
        );

        await editorPage.locator('.wm-doc-body').getByRole('link', { name: 'LinkScope Internal' }).click();
        await expect(editorPage.locator('#wm-content h1')).toHaveText('LinkScope Internal');

        backlinksAside = editorPage.locator('aside.wp-mem-backlinks');
        await expect(backlinksAside).toBeVisible();
        await expect(backlinksAside.locator('li a')).toHaveCount(1);
        await expect(backlinksAside.locator('li a').first()).toContainText('LinkScope Hub');

        related = editorPage.locator('[data-wp-mem-related-pages]');
        await expect(related).toBeVisible();
        await expect(related.getByRole('menuitem', { name: /LinkScope Hub/ })).toBeVisible();

        // Follow the automatic backlink back to LinkScope Hub in the workspace.
        await backlinksAside.locator('li a').first().click();
        await expect(editorPage.locator('#wm-content h1')).toHaveText('LinkScope Hub');

    });
    await test.step('Move and rename LinkScope Internal without editing LinkScope Hub -> generated label updates, custom text stays intact,', async () => {
        // and backlinks + Related pages survive the move and rename.
        await site.post(`/wp/v2/pages/${internalId}`, { title: 'LinkScope Internal Renamed', parent: areaId });
        await site.open(editorPage, `read/${sourceId}`);
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'LinkScope Internal Renamed' })).toBeVisible();
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'secret plan' })).toBeVisible();
        await editorPage.locator('.wm-doc-body').getByRole('link', { name: 'LinkScope Internal Renamed' }).click();
        await expect(editorPage.locator('#wm-content h1')).toHaveText('LinkScope Internal Renamed');
        await expect(editorPage.locator('#wm-breadcrumbs button')).toHaveText(['LinkScope Area']);
        await expect(editorPage.locator('aside.wp-mem-backlinks li a')).toHaveCount(1);

        // Unlink from LinkScope Hub -> backlink and Related pages update immediately.
        await site.post(`/wp/v2/pages/${sourceId}`, { content: paragraphBlock('All internal links removed.') });
        await site.open(editorPage, `read/${internalId}`);
        await expect(editorPage.locator('aside.wp-mem-backlinks')).toHaveCount(0);
        await expect(editorPage.locator('[data-wp-mem-related-pages]')).toHaveCount(0);

    });
    await test.step('On a brand-new Gutenberg page (auto-draft), [[ preserves real target titles for non-public pages', async () => {
        // without exposing the auto-draft itself as a link target.
        await editorPage.goto('/wp-admin/post-new.php?post_type=page');
        const newCanvas = editorPage.frameLocator('iframe[name="editor-canvas"]');
        const newTitle = newCanvas.getByRole('textbox', { name: 'Add title' });
        await expect(newTitle).toBeVisible({ timeout: 20_000 });
        await newTitle.press('Enter');
        const newPara = newCanvas.locator('[data-type="core/paragraph"]').first();
        await expect(newPara).toBeVisible();
        await newPara.click();
        await editorPage.keyboard.type('[[LinkScope');
        const newPopover = editorPage.locator('.components-autocomplete__popover');
        const newPrivOpt = newPopover.getByRole('option', { name: /LinkScope Private/i }).first();
        await expect(newPrivOpt).toBeVisible();
        await newPrivOpt.click();
        await expect(newPara.getByRole('link', { name: 'LinkScope Private' })).toBeVisible();
        await expect(newPara).not.toContainText('Restricted page');
    });
});

test('#24 enforces workspace read checks, wider-audience label/path protection, revocation, public search isolation, and inaccessible floods (#491)', async ({
    page,
    site,
}) => {
    await enablePostNamePermalinks(page);

    const internalTargetId = await site.createPage('Guard491 Internal', paragraphBlock('Internal team notes.'), {
        status: 'private',
        meta: { _wp_mem_audience: 'internal' },
    });
    const privateTargetId = await site.createPage('Guard491 Secret Budget', paragraphBlock('Confidential budget.'), {
        status: 'private',
    });
    const grantedTargetId = await site.createPage('Guard491 Shared Brief', paragraphBlock('Individually shared brief.'), {
        status: 'private',
    });
    const lockedTargetId = await site.createPage('Guard491 Locked Spec', paragraphBlock('Password protected spec.'), {
        status: 'publish',
        password: 'pw491',
    });
    const trashedTargetId = await site.createPage('Guard491 Trashed Old', paragraphBlock('Retired note.'));
    await site.api('DELETE', `/wp/v2/pages/${trashedTargetId}`);

    const readerId = await getUserIdByLogin(site, 'reader');
    const sharedGrantId = await grantPageAccess(site, grantedTargetId, readerId, 'view');

    let publicSourceId;
    let editorPage;
    let canvas;
    let linkPopover;
    await test.step('Create a wider-audience Public source page and insert links to Internal and Private targets via Gutenberg [[ and Link picker.', async () => {
        publicSourceId = await site.createPage(
            'Guard491 Public Hub',
            [paragraphBlock(''), paragraphBlock('See confidential pointer for details.')].join('\n')
        );

        editorPage = await site.login('editor');
        canvas = await site.editor(editorPage, publicSourceId);
        const p1 = canvas.locator('[data-type="core/paragraph"]').first();
        await p1.click();
        await editorPage.keyboard.type('[[Guard491');
        const autocomplete = editorPage.locator('.components-autocomplete__popover');
        const guardInternalOpt = autocomplete.getByRole('option', { name: /Guard491 Internal/i }).first();
        await expect(guardInternalOpt).toBeVisible();
        await guardInternalOpt.click();
        await editorPage.keyboard.type(' and [[Guard491');
        const guardSecretOpt = autocomplete.getByRole('option', { name: /Guard491 Secret Budget/i }).first();
        await expect(guardSecretOpt).toBeVisible();
        await guardSecretOpt.click();

        // Add custom link text to the Private target via Link picker.
        const p2 = canvas.locator('[data-type="core/paragraph"]').nth(1);
        await p2.click();
        await p2.evaluate((el) => {
            const textNode = el.firstChild;
            const idx = textNode.textContent.indexOf('confidential pointer');
            const range = el.ownerDocument.createRange();
            range.setStart(textNode, idx);
            range.setEnd(textNode, idx + 'confidential pointer'.length);
            const sel = el.ownerDocument.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
        });
        await editorPage.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Link', exact: true }).click();
        linkPopover = editorPage.locator('.block-editor-link-control');
        await linkPopover.locator('input[type="text"], input[type="url"], input[role="combobox"]').first().fill('Guard491 Secret');
        await linkPopover.locator('.block-editor-link-control__search-item', { hasText: 'Guard491 Secret Budget' }).click();
        await saveEditor(editorPage);

    });
    await test.step('Persisted raw content on the Public source must never store restricted titles or pretty slugs.', async () => {
        const rawSaved = await site.api('GET', `/wp/v2/pages/${publicSourceId}?context=edit`);
        expect(rawSaved.content.raw).not.toContain('Guard491 Secret Budget');
        expect(rawSaved.content.raw).not.toContain('guard491-secret-budget');
        expect(rawSaved.content.raw).toContain(`page_id=${privateTargetId}`);
        expect(rawSaved.content.raw).toContain(`page_id=${internalTargetId}`);

    });
    let visitor;
    await test.step('Public /wp/v2/search must stay narrow (no Internal/Private/Granted/Trashed suggestions) and /wp-mem/v1/link-targets must require auth.', async () => {
        visitor = await site.visitor();
        const pubSearchRes = await visitor.request.get('/index.php?rest_route=%2Fwp%2Fv2%2Fsearch&search=Guard491&type=post');
        expect(pubSearchRes.status()).toBe(200);
        const pubSearchIds = (await pubSearchRes.json()).map((item) => item.id);
        expect(pubSearchIds).toContain(publicSourceId);
        expect(pubSearchIds).not.toContain(internalTargetId);
        expect(pubSearchIds).not.toContain(privateTargetId);
        expect(pubSearchIds).not.toContain(grantedTargetId);
        expect(pubSearchIds).not.toContain(trashedTargetId);

        const anonTargetsRes = await visitor.request.get('/index.php?rest_route=%2Fwp-mem%2Fv1%2Flink-targets&search=Guard491');
        expect(anonTargetsRes.status()).toBe(401);

        // Authorized editor sees live titles and clickable links on Guard491 Public Hub.
        await site.open(editorPage, `read/${publicSourceId}`);
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'Guard491 Internal' })).toBeVisible();
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'Guard491 Secret Budget' })).toBeVisible();
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'confidential pointer' })).toBeVisible();

    });
    let readerPage;
    await test.step('Restricted reader sees Internal + Granted pages in lookup, never Private/Locked/Trashed.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${publicSourceId}`);
        const readerLookup = await restFetchAsCurrentUser(readerPage, '/wp-mem/v1/link-targets?search=Guard491');
        expect(readerLookup.status).toBe(200);
        const readerLookupIds = readerLookup.body.pages.map((p) => p.id);
        expect(readerLookupIds).toContain(publicSourceId);
        expect(readerLookupIds).toContain(internalTargetId);
        expect(readerLookupIds).toContain(grantedTargetId);
        expect(readerLookupIds).not.toContain(privateTargetId);
        expect(readerLookupIds).not.toContain(lockedTargetId);
        expect(readerLookupIds).not.toContain(trashedTargetId);

    });
    await test.step('On Guard491 Public Hub, reader follows Internal link & backlink, while Private link grants NO access', async () => {
        // and discloses neither its title, path, href, nor Related page entry; custom text remains non-linking prose.
        const readerBody = readerPage.locator('.wm-doc-body');
        await expect(readerBody.getByRole('link', { name: 'Guard491 Internal' })).toBeVisible();
        await expect(readerBody).not.toContainText('Guard491 Secret Budget');
        await expect(readerBody).toContainText('Restricted page');
        await expect(readerBody).toContainText('confidential pointer');
        await expect(readerBody.getByRole('link', { name: 'confidential pointer' })).toHaveCount(0);
        await expect(readerPage.locator('[data-wp-mem-related-pages]')).toContainText('Guard491 Internal');
        await expect(readerPage.locator('[data-wp-mem-related-pages]')).not.toContainText('Guard491 Secret Budget');

        const deniedDirect = await readerPage.request.get(`/?page_id=${privateTargetId}`, { maxRedirects: 0 });
        expect(deniedDirect.status()).toBe(404);
        const deniedBacklinks = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${privateTargetId}/backlinks`);
        expect(deniedBacklinks.status).toBe(403);

        // #544: context=edit on /wp-mem/v1/document/{id} still masks private links for unauthorized readers.
        const ctxEditDoc = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/document/${publicSourceId}?context=edit`);
        expect(ctxEditDoc.status).toBe(200);
        expect(ctxEditDoc.body.html).toContain('Restricted page');
        expect(ctxEditDoc.body.html).not.toContain('Guard491 Secret Budget');

        // #548: Private post targets are included in link-targets for editors, masked for readers,
        // and enforce backlink permissions.
        const privatePost548 = await site.api('POST', '/wp/v2/posts', {
            title: 'Guard548 Private Post',
            content: paragraphBlock('Private post details.'),
            status: 'private',
        });
        const postSource548Id = await site.createPage(
            'Guard548 Internal Source',
            paragraphBlock(
                `See <a href="${privatePost548.link}" data-type="post" data-id="${privatePost548.id}">Guard548 Private Post</a> and <a href="${privatePost548.link}">post prose 548</a>.`
            ),
            { status: 'private', meta: { _wp_mem_audience: 'internal' } }
        );
        const edPostLookup = await restFetchAsCurrentUser(editorPage, '/wp-mem/v1/link-targets?search=Guard548&subtype=post');
        expect(edPostLookup.status).toBe(200);
        expect(
            edPostLookup.body.pages.some(
                (p) => p.id === privatePost548.id && p.subtype === 'post' && p.url.includes(`p=${privatePost548.id}`)
            )
        ).toBe(true);
        const rdPostLookup = await restFetchAsCurrentUser(readerPage, '/wp-mem/v1/link-targets?search=Guard548&subtype=post');
        expect(rdPostLookup.status).toBe(200);
        expect(rdPostLookup.body.pages.map((p) => p.id)).not.toContain(privatePost548.id);

        await site.open(editorPage, `read/${postSource548Id}`);
        await expect(editorPage.locator('.wm-doc-body').getByRole('link', { name: 'Guard548 Private Post' })).toBeVisible();
        const edPostBacklinks = await restFetchAsCurrentUser(editorPage, `/wp-mem/v1/pages/${privatePost548.id}/backlinks`);
        expect(edPostBacklinks.status).toBe(200);
        expect(edPostBacklinks.body.backlinks.map((b) => b.id)).toContain(postSource548Id);

        await site.open(readerPage, `read/${postSource548Id}`);
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Restricted page');
        await expect(readerPage.locator('.wm-doc-body')).not.toContainText('Guard548 Private Post');
        await expect(readerPage.locator('.wm-doc-body')).toContainText('post prose 548');
        await expect(readerPage.locator('.wm-doc-body').getByRole('link', { name: 'post prose 548' })).toHaveCount(0);
        const rdPostCtxEdit = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/document/${postSource548Id}?context=edit`);
        expect(rdPostCtxEdit.status).toBe(200);
        expect(rdPostCtxEdit.body.html).not.toContain('Guard548 Private Post');
        const rdPostBacklinks = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${privatePost548.id}/backlinks`);
        expect(rdPostBacklinks.status).toBe(403);
        await site.open(readerPage, `read/${publicSourceId}`);

        // Reader clicks the Internal link and sees Guard491 Public Hub in Backlinks and Related pages.
        await readerBody.getByRole('link', { name: 'Guard491 Internal' }).click();
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Guard491 Internal');
        await expect(readerPage.locator('aside.wp-mem-backlinks li a')).toHaveText(['Guard491 Public Hub']);
        await expect(readerPage.locator('[data-wp-mem-related-pages]')).toContainText('Guard491 Public Hub');

    });
    await test.step('Granting then revoking reader access to Guard491 Secret Budget toggles lookup, rendered link, and backlinks cleanly.', async () => {
        const privGrantId = await grantPageAccess(site, privateTargetId, readerId, 'view');
        await site.open(readerPage, `read/${publicSourceId}`);
        await expect(readerPage.locator('.wm-doc-body').getByRole('link', { name: 'Guard491 Secret Budget' })).toBeVisible();
        await expect(readerPage.locator('.wm-doc-body').getByRole('link', { name: 'confidential pointer' })).toBeVisible();
        const grantedBacklinks = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${privateTargetId}/backlinks`);
        expect(grantedBacklinks.status).toBe(200);
        expect(grantedBacklinks.body.count).toBe(1);

        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateTargetId}/grants/${privGrantId}`);
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${grantedTargetId}/grants/${sharedGrantId}`);
        await site.open(readerPage, `read/${publicSourceId}`);
        await expect(readerPage.locator('.wm-doc-body')).not.toContainText('Guard491 Secret Budget');
        const revokedLookup = await restFetchAsCurrentUser(readerPage, '/wp-mem/v1/link-targets?search=Guard491');
        expect(revokedLookup.body.pages.map((p) => p.id)).not.toContain(privateTargetId);
        expect(revokedLookup.body.pages.map((p) => p.id)).not.toContain(grantedTargetId);
        const revokedBacklinks = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${privateTargetId}/backlinks`);
        expect(revokedBacklinks.status).toBe(403);

    });
    await test.step('Many inaccessible matches ordered alphabetically before a readable page must never hide the readable one.', async () => {
        await Promise.all(
            Array.from({ length: 12 }, (_, i) =>
                site.createPage(`A${String(i + 1).padStart(2, '0')} FloodUI Secret`, paragraphBlock('Hidden.'), {
                    status: 'private',
                })
            )
        );
        const floodReadableId = await site.createPage('Z99 FloodUI Readable', paragraphBlock('Visible internal page.'), {
            status: 'private',
            meta: { _wp_mem_audience: 'internal' },
        });
        const floodLookup = await restFetchAsCurrentUser(readerPage, '/wp-mem/v1/link-targets?search=FloodUI&per_page=5');
        expect(floodLookup.status).toBe(200);
        expect(floodLookup.body.count).toBe(1);
        expect(floodLookup.body.pages.map((p) => p.id)).toEqual([floodReadableId]);

    });
    await test.step('If /wp-mem/v1/link-targets fails transiently (500), Gutenberg\'s [[ flow falls back to core\'s safe public results.', async () => {
        const fallbackRoute = (url) => decodeURIComponent(url.href).includes('/wp-mem/v1/link-targets');
        await editorPage.route(fallbackRoute, (route) =>
            route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ code: 'temp_error' }) })
        );
        try {
            const fbCanvas = await site.editor(editorPage, publicSourceId);
            const fbPara = fbCanvas.locator('[data-type="core/paragraph"]').first();
            await fbPara.click();
            await editorPage.keyboard.press('End');
            await editorPage.keyboard.type(' [[Guard491');
            const fbPopover = editorPage.locator('.components-autocomplete__popover');
            await expect(fbPopover).toContainText('Guard491 Public Hub');
            await expect(fbPopover).not.toContainText('Guard491 Secret Budget');
            await editorPage.keyboard.press('Escape');
        } finally {
            await editorPage.unroute(fallbackRoute);
        }
    });
});

test('#24 private links protect generated labels and retained markup without losing later blocks (#491)', async ({ site, page }) => {
    const target = await site.createPage('Confidential figures', paragraphBlock('Private notes'), {
        status: 'private',
        slug: 'figures-491',
    });
    const open = `<a href="/figures-491/" data-type="page" data-id="${target}">`;
    const percentTarget = await site.createPage('Ops%2Fplan', '', { status: 'private', slug: 'internal-code-491' });
    const percentOpen = `<a href="/internal-code-491/#Ops%252Fplan" data-type="page" data-id="${percentTarget}">`;
    const routeTarget = await site.createPage('Read', paragraphBlock('Authorized route destination'), { status: 'private', slug: 'edit' });
    const readRoute = `#/read/${routeTarget}`;
    const editRoute = `#/edit/${routeTarget}`;
    const adminTarget = await site.createPage('R&D', paragraphBlock('Admin route destination'), { status: 'private', slug: 'wp-mem' });
    await site.post(`/wp/v2/pages/${adminTarget}`, { title: 'wp-mem&caption=Atlas' });
    await site.post(`/wp/v2/pages/${adminTarget}`, { title: 'Admin' });
    const adminRoute = `/wp-admin/admin.php?page=wp-mem#/read/${adminTarget}`;
    const oldCaption = `/wp-admin/admin.php?page=wp-mem&amp;caption=R&amp;D#/read/${adminTarget}`;
    const spanningCaption = `/wp-admin/admin.php?page=wp-mem&amp;caption=Atlas#/edit/${adminTarget}`;
    const middle = paragraphBlock('<strong>Keep this paragraph</strong>');
    const source = await site.createPage('Public figures index', [
        paragraphBlock(`${open}Confidential figures`),
        middle,
        paragraphBlock(`${open}<strong>Confidential</strong> figures`),
        paragraphBlock(`${open}<!--note--><br><span>figures-<em>491</em></span>`),
        paragraphBlock(`${open}Confid</em>ential figures`),
        paragraphBlock(`${open}Confidential\u2003figures\u202flater`),
        paragraphBlock(`${open}<img src="/wp-includes/images/blank.gif?size=16:9" alt="Confidential figures" title="figures-491">Confidential <em aria-label="Confidential figures">figures, more</em>`),
        paragraphBlock(`${open}figures-491</a> and ${open}<span data-tooltip="Confidential figures">custom pointer</span><img src="/figures-491.jpg" srcset="/Confidential%20figures.jpg 2x" alt=""></a>`),
        `<!-- wp:html --><div>${percentOpen}<span title="Ops%252Fplan">team pointer</span><img src="/Ops%252Fplan.jpg" alt=""><aside class="wp-mem-backlinks"><a href="/icons/internal-code-491.png">nested pointer</a><a href="index.php?page_id=${percentTarget}">relative pointer</a></aside></a></div><!-- /wp:html -->`,
        paragraphBlock(`<a href="${readRoute}">Open notes</a> and <a href="${editRoute}">Change notes</a>`),
        paragraphBlock(`<a href="${oldCaption}">Open dashboard</a> or <a href="${spanningCaption}">Change dashboard</a>`),
    ].join('\n'));

    const saved = await site.api('GET', `/wp/v2/pages/${source}?context=edit`);
    expect(saved.content.raw).toContain('<p><strong>Keep this paragraph</strong></p>');
    expect(saved.content.raw).toContain('Restricted page</a></p>');
    expect(saved.content.raw).toContain('Restricted page</a>\u202flater');
    expect(saved.content.raw).toContain('blank.gif?size=16%3A9');
    expect(saved.content.raw).not.toMatch(/Confidential|figures-/i);
    expect(saved.content.raw).not.toMatch(/Ops%|internal-code-491/i);
    expect(saved.content.raw).toContain(`href="${readRoute}"`);
    expect(saved.content.raw).toContain(`href="${editRoute}"`);
    expect(saved.content.raw).toContain(`href="${adminRoute}"`);
    expect(saved.content.raw).not.toContain('caption=');
    expect(saved.content.raw).not.toContain('index.php?page_id=');
    expect(saved.content.raw.split(`?page_id=${percentTarget}"`)).toHaveLength(2);

    await site.open(page, `read/${source}`);
    const adminBody = page.locator('.wm-doc-body');
    await expect(adminBody.getByRole('link', { name: 'Confidential figures' })).toHaveCount(7);
    await expect(adminBody.getByRole('link', { name: 'custom pointer' })).toBeVisible();
    await expect(adminBody.getByRole('link', { name: 'team pointer' })).toBeVisible();
    await expect(adminBody.locator('p > strong')).toHaveText('Keep this paragraph');
    await expect(adminBody.getByRole('link', { name: 'Change notes' })).toHaveAttribute('href', editRoute);
    const dashboard = await adminBody.getByRole('link', { name: 'Open dashboard' }).getAttribute('href');
    expect(dashboard).toBe(adminRoute);
    await expect(adminBody.getByRole('link', { name: 'Change dashboard' })).toHaveAttribute('href', `/wp-admin/admin.php?page=wp-mem#/edit/${adminTarget}`);
    await adminBody.getByRole('link', { name: 'Open notes' }).click();
    await expect(page).toHaveURL(new RegExp(readRoute + '$'));
    await expect(adminBody).toContainText('Authorized route destination');
    await page.goto(dashboard);
    await expect(adminBody).toContainText('Admin route destination');

    const reader = await site.login('reader');
    await site.open(reader, `read/${source}`);
    const body = reader.locator('.wm-doc-body');
    await expect(body.locator('p')).toHaveText([
        'Restricted page', 'Keep this paragraph', 'Restricted page', 'Restricted page', 'Restricted page',
        'Restricted page\u202flater', 'Restricted page, more', 'Restricted page and custom pointer',
        'Open notes and Change notes', 'Open dashboard or Change dashboard',
    ]);
    const image = body.locator('img[src]');
    await expect(image).toHaveAttribute('src', /blank\.gif\?size=16%3A9$/);
    await expect.poll(() => image.evaluate(node => node.naturalWidth)).toBeGreaterThan(0);
    expect(await body.innerHTML()).not.toMatch(/Confidential|figures-/i);
    await expect(body).toContainText('nested pointer');
    await expect(body).toContainText('relative pointer');
    expect(await body.innerHTML()).not.toMatch(/Ops%|internal-code-491|page_id=|caption=Atlas/i);
    await expect(body.getByRole('link')).toHaveCount(0);
});

// #25 — Standalone page references in a document

test('#25 inserts a standalone linked Button block in Gutenberg and activates it by keyboard on frontend', async ({ page, site }) => {
    await site.createPage('Rollout Plan', paragraphBlock('Phase 1 launches in May.'));
    const indexId = await site.createPage('Atlas Index', headingBlock('Atlas Index', 2));

    const canvas = await site.editor(page, indexId);
    // Insert a Buttons block using the block inserter.
    await page.getByRole('button', { name: 'Block Inserter' }).click();
    const inserterSearch = page.locator('.block-editor-inserter__search input');
    await inserterSearch.fill('Buttons');
    await page.locator('.block-editor-block-types-list__item', { hasText: /^Buttons$/ }).first().click();

    const buttonEditor = canvas.locator('.wp-block-button__link');
    await expect(buttonEditor).toBeVisible();
    await buttonEditor.fill('Open Rollout Plan');

    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Link', exact: true }).click();
    const linkPopover = page.locator('.block-editor-link-control');
    const urlInput = linkPopover.getByRole('combobox').first();
    await urlInput.fill('Rollout Plan');
    await linkPopover.getByRole('option', { name: /^Rollout Plan\b/ }).click();
    await saveEditor(page);

    // Visit frontend, focus the button link and activate with Enter.
    await page.goto(`/?page_id=${indexId}`);
    const buttonLink = page.locator('a.wp-block-button__link', { hasText: 'Open Rollout Plan' });
    await expect(buttonLink).toBeVisible();
    await buttonLink.focus();
    await expect(buttonLink).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(page.locator('main, article, body').first()).toContainText('Rollout Plan');
    await expect(page.locator('main, article, body').first()).toContainText('Phase 1 launches in May.');
});

test('#25 renders standalone Navigation Page Link references in order and omits trashed targets for readers', async ({
    site,
}) => {
    const archId = await site.createPage('Architecture Overview', paragraphBlock('Service topology diagram.'));
    const rolloutId = await site.createPage('Rollout Plan', paragraphBlock('Launch schedule.'));
    const legacyId = await site.createPage('Legacy Notes', paragraphBlock('Deprecated architecture.'));

    const [arch, rollout, legacy] = await Promise.all([
        site.api('GET', `/wp/v2/pages/${archId}`),
        site.api('GET', `/wp/v2/pages/${rolloutId}`),
        site.api('GET', `/wp/v2/pages/${legacyId}`),
    ]);

    const indexContent = [
        headingBlock('Atlas Index', 2),
        '<!-- wp:navigation {"overlayMenu":"never"} -->',
        `<!-- wp:navigation-link {"label":"Architecture Overview","type":"page","id":${archId},"url":"${arch.link}","kind":"post-type"} /-->`,
        `<!-- wp:navigation-link {"label":"Legacy Notes","type":"page","id":${legacyId},"url":"${legacy.link}","kind":"post-type"} /-->`,
        '<!-- /wp:navigation -->',
        '<!-- wp:buttons -->',
        `<div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="${rollout.link}">Open Rollout Plan</a></div><!-- /wp:button --></div>`,
        '<!-- /wp:buttons -->',
    ].join('\n');

    const indexId = await site.createPage('Atlas Index', indexContent);
    let readerPage;
    let order;
    await test.step('Trash Legacy Notes so it must be omitted from rendered navigation references.', async () => {
        await site.api('DELETE', `/wp/v2/pages/${legacyId}`);

        readerPage = await site.login('reader');
        await readerPage.goto(`/?page_id=${indexId}`);

        const contentArea = readerPage.locator('main .entry-content, .entry-content, main').first();
        const archLink = contentArea.getByRole('link', { name: 'Architecture Overview' });
        const rolloutLink = contentArea.getByRole('link', { name: 'Open Rollout Plan' });
        await expect(archLink).toBeVisible();
        await expect(rolloutLink).toBeVisible();
        await expect(contentArea.getByRole('link', { name: 'Legacy Notes' })).toHaveCount(0);

        // Document order: Architecture Overview precedes Open Rollout Plan inside page content.
        order = await contentArea.evaluate((root) => {
            const links = [...root.querySelectorAll('a')].map((a) => a.textContent.trim());
            return [links.indexOf('Architecture Overview'), links.indexOf('Open Rollout Plan')];
        });
        expect(order[0]).toBeGreaterThanOrEqual(0);
        expect(order[1]).toBeGreaterThan(order[0]);

        // Also visible in wp-mem workspace reader.
        await site.open(readerPage, `read/${indexId}`);
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Architecture Overview');
        await expect(readerPage.locator('.wm-doc-body')).toContainText('Open Rollout Plan');
        await expect(readerPage.locator('.wm-doc-body')).not.toContainText('Legacy Notes');
    });
});

test('#25 updates default Navigation Link labels on rename, preserves custom button text, omits trashed or revoked targets, and keeps keyboard order', async ({
    site,
}) => {
    const parentAId = await site.createPage('Area Alpha', paragraphBlock('Alpha hub.'));
    const parentBId = await site.createPage('Area Beta', paragraphBlock('Beta hub.'));
    const archId = await site.createPage('Architecture Overview', paragraphBlock('Topology details.'), {
        parent: parentAId,
    });
    const rolloutId = await site.createPage('Rollout Plan', paragraphBlock('Launch milestones.'));
    const retiredId = await site.createPage('Retired Spec', paragraphBlock('Old specification.'));
    const privateId = await site.createPage('Private Brief', paragraphBlock('Scoped private notes.'), {
        status: 'private',
    });

    const readerId = await getUserIdByLogin(site, 'reader');
    const grantId = await grantPageAccess(site, privateId, readerId, 'view');

    const [arch, rollout, retired, priv] = await Promise.all([
        site.api('GET', `/wp/v2/pages/${archId}`),
        site.api('GET', `/wp/v2/pages/${rolloutId}`),
        site.api('GET', `/wp/v2/pages/${retiredId}`),
        site.api('GET', `/wp/v2/pages/${privateId}`),
    ]);

    const indexContent = [
        headingBlock('Project Index', 2),
        '<!-- wp:navigation {"overlayMenu":"never"} -->',
        `<!-- wp:navigation-link {"label":"Architecture Overview","type":"page","id":${archId},"url":"${arch.link}","kind":"post-type"} /-->`,
        `<!-- wp:navigation-link {"label":"Private Brief","type":"page","id":${privateId},"url":"${priv.link}","kind":"post-type"} /-->`,
        '<!-- /wp:navigation -->',
        '<!-- wp:buttons -->',
        [
            '<div class="wp-block-buttons">',
            `<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="${rollout.link}">Open Rollout Plan</a></div><!-- /wp:button -->`,
            `<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="${retired.link}">Open Retired Spec</a></div><!-- /wp:button -->`,
            '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.test/docs">External Docs</a></div><!-- /wp:button -->',
            '</div>',
        ].join(''),
        '<!-- /wp:buttons -->',
    ].join('\n');
    const indexId = await site.createPage('Project Index', indexContent);

    let readerPage;
    let docBody;
    await test.step('Rename and move Architecture Overview AND trash Retired Spec WITHOUT editing the index.', async () => {
        await site.post(`/wp/v2/pages/${archId}`, { title: 'System Architecture', parent: parentBId });
        await site.api('DELETE', `/wp/v2/pages/${retiredId}`);

        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${indexId}`);
        docBody = readerPage.locator('.wm-doc-body');
        await expect(docBody.getByRole('link', { name: 'System Architecture', exact: true })).toBeVisible();
        await expect(docBody.getByRole('link', { name: 'Private Brief', exact: true })).toBeVisible();
        await expect(docBody.getByRole('link', { name: 'Open Rollout Plan', exact: true })).toBeVisible();
        await expect(docBody.getByRole('link', { name: 'External Docs', exact: true })).toHaveAttribute(
            'href',
            'https://example.test/docs'
        );
        await expect(docBody.getByRole('link', { name: 'Architecture Overview' })).toHaveCount(0);
        await expect(docBody.getByRole('link', { name: 'Open Retired Spec' })).toHaveCount(0);

    });
    await test.step('Verify natural Tab and Shift+Tab keyboard order across standalone references, then Enter opens renamed moved target.', async () => {
        const sysLink = docBody.getByRole('link', { name: 'System Architecture', exact: true });
        await sysLink.focus();
        await expect(sysLink).toBeFocused();
        await readerPage.keyboard.press('Tab');
        await expect(docBody.getByRole('link', { name: 'Private Brief', exact: true })).toBeFocused();
        await readerPage.keyboard.press('Tab');
        await expect(docBody.getByRole('link', { name: 'Open Rollout Plan', exact: true })).toBeFocused();
        await readerPage.keyboard.press('Tab');
        await expect(docBody.getByRole('link', { name: 'External Docs', exact: true })).toBeFocused();
        await readerPage.keyboard.press('Shift+Tab');
        await expect(docBody.getByRole('link', { name: 'Open Rollout Plan', exact: true })).toBeFocused();
        await readerPage.keyboard.press('Shift+Tab');
        await readerPage.keyboard.press('Shift+Tab');
        await expect(sysLink).toBeFocused();
        await readerPage.keyboard.press('Enter');

        await expect(readerPage.locator('#wm-content h1')).toHaveText('System Architecture');
        await expect(readerPage.locator('#wm-breadcrumbs button')).toHaveText(['Area Beta']);

    });
    await test.step('Revoking reader access omits Private Brief from standalone references without leaking its title.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateId}/grants/${grantId}`);
        await site.open(readerPage, `read/${indexId}`);
        await expect(readerPage.locator('.wm-doc-body')).not.toContainText('Private Brief');
        await expect(readerPage.locator('.wm-doc-body').getByRole('link', { name: 'System Architecture' })).toBeVisible();
        await expect(readerPage.locator('.wm-doc-body').getByRole('link', { name: 'External Docs' })).toBeVisible();
    });
});

test('#25 navigates related planning pages via contextual links in the reader without returning to Home (#379)', async ({
    page,
    site,
}) => {
    const planRootId = await site.createPage('Operations Planning', paragraphBlock('Upcoming workshop operations.'));
    const teamHandoffId = await site.createPage('Team Handoff', paragraphBlock('Team commitments and owners.'), {
        parent: planRootId,
    });
    const workingDraftId = await site.createPage('Working Draft', paragraphBlock('Draft agenda and open gaps.'), {
        parent: planRootId,
    });
    const planningHandoffId = await site.createPage(
        'Planning Handoff',
        paragraphBlock(`Coordinate with <a href="#/read/${teamHandoffId}">Team Handoff</a> before kickoff.`),
        { parent: planRootId }
    );
    await site.createPage(
        'Follow-up Notes',
        paragraphBlock(`Tracks items from <a href="#/read/${planningHandoffId}">Planning Handoff</a>.`),
        { parent: planRootId }
    );
    await site.createPage('Private Budget Notes', paragraphBlock('Restricted finance sheet.'), {
        parent: planRootId,
        status: 'private',
    });

    await site.open(page, `read/${planningHandoffId}`);
    const visitedRoutes = [];
    page.on('framenavigated', () => visitedRoutes.push(page.url()));

    const related = page.locator('[data-wp-mem-related-pages]');
    await expect(related).toBeVisible();
    await expect(related.getByRole('menuitem', { name: /Follow-up Notes/ })).toBeVisible();
    await expect(related.getByRole('menuitem', { name: /Team Handoff/ })).toBeVisible();
    await expect(related.getByRole('menuitem', { name: /Working Draft/ })).toBeVisible();

    // Move directly across connected planning pages via contextual links without returning to Home.
    await related.getByRole('menuitem', { name: /Team Handoff/ }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${teamHandoffId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Team Handoff');

    await page.locator('[data-wp-mem-related-pages]').getByRole('menuitem', { name: /Working Draft/ }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${workingDraftId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Working Draft');
    expect(visitedRoutes.some((u) => u.includes('#/home'))).toBe(false);

    // Reader sees only permitted related pages and never restricted sibling titles.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${planningHandoffId}`);
    const readerRelated = readerPage.locator('[data-wp-mem-related-pages]');
    await expect(readerRelated).toContainText('Follow-up Notes');
    await expect(readerRelated).toContainText('Team Handoff');
    await expect(readerRelated).toContainText('Working Draft');
    await expect(readerRelated).not.toContainText('Private Budget Notes');

    const docRes = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/document/${planningHandoffId}`);
    expect(docRes.status).toBe(200);
    const relTitles = (docRes.body.relatedPages || []).map((item) => item.title);
    expect(relTitles).toContain('Team Handoff');
    expect(relTitles).toContain('Working Draft');
    expect(relTitles).not.toContain('Private Budget Notes');
});

// #26 — Backlinks to pages that cite the current page

test('#26 shows deduplicated backlinks in Gutenberg panel and Page Backlinks block while excluding self-links', async ({ page, site }) => {
    const targetId = await site.createPage(
        'ADR 014 Caching',
        [paragraphBlock('Cache layer design.'), '<!-- wp:wp-mem/backlinks /-->'].join('\n')
    );
    const target = await site.api('GET', `/wp/v2/pages/${targetId}`);

    // Add a self-link to ADR 014 Caching to confirm self-references are excluded.
    await site.api('POST', `/wp/v2/pages/${targetId}`, {
        content: [
            paragraphBlock(`Top of <a href="/${target.slug}">this document</a>.`),
            '<!-- wp:wp-mem/backlinks /-->',
        ].join('\n'),
    });

    let backlinksAside;
    await test.step('Checkout Brief cites ADR 014 Caching twice (inline path link + standalone navigation-link) -> must deduplicate.', async () => {
        await site.createPage(
            'Checkout Brief',
            [
                paragraphBlock(`Follow <a href="/${target.slug}">the caching decision</a> during checkout.`),
                '<!-- wp:navigation {"overlayMenu":"never"} -->',
                `<!-- wp:navigation-link {"label":"ADR 014 Caching","type":"page","id":${targetId},"url":"${target.link}","kind":"post-type"} /-->`,
                '<!-- /wp:navigation -->',
            ].join('\n')
        );

        // Perf Review cites ADR 014 Caching via a path link.
        await site.createPage(
            'Perf Review',
            paragraphBlock(`See <a href="/${target.slug}">Caching ADR</a> for latency targets.`)
        );

        // Dynamic wp-mem/backlinks block renders deduplicated backlinks in reading view, excluding self-link.
        await page.goto(`/?page_id=${targetId}`);
        backlinksAside = page.locator('aside.wp-mem-backlinks');
        await expect(backlinksAside).toBeVisible();
        await expect(backlinksAside.locator('li a')).toHaveText(['Checkout Brief', 'Perf Review']);

        // Clicking a backlink navigates to the citing page.
        await backlinksAside.getByRole('link', { name: 'Checkout Brief' }).click();
        await expect(page.locator('main, article, body').first()).toContainText('Checkout Brief');

        // Gutenberg Backlinks sidebar panel displays the same count and entries.
        await site.editor(page, targetId);
        await ensurePageSidebarOpen(page);
        const panelButton = page.getByRole('button', { name: /Backlinks \(2\)/ });
        await expect(panelButton).toBeVisible();
        if ((await panelButton.getAttribute('aria-expanded')) !== 'true') {
            await panelButton.click();
        }
        const editorBacklinks = page.locator('.wp-mem-backlinks-editor-list li a');
        await expect(editorBacklinks).toHaveText(['Checkout Brief', 'Perf Review']);
    });
});

test('#26 automatically displays backlinks in reading view without inserting a manual block', async ({ page, site }) => {
    const targetId = await site.createPage('ADR 016 Logging', paragraphBlock('Structured logging standard.'));
    const target = await site.api('GET', `/wp/v2/pages/${targetId}`);

    await site.createPage(
        'Observability Guide',
        [
            '<!-- wp:navigation {"overlayMenu":"never"} -->',
            `<!-- wp:navigation-link {"label":"ADR 016 Logging","type":"page","id":${targetId},"url":"${target.link}","kind":"post-type"} /-->`,
            '<!-- /wp:navigation -->',
        ].join('\n')
    );

    await page.goto(`/?page_id=${targetId}`);
    const backlinksAside = page.locator('aside.wp-mem-backlinks');
    await expect(backlinksAside).toBeVisible();
    await expect(backlinksAside.locator('li a')).toHaveText(['Observability Guide']);
});

test('#26 indexes inline internal links using WordPress plain permalink URLs', async ({ page, site }) => {
    const targetId = await site.createPage(
        'ADR 015 Queues',
        [paragraphBlock('Queue architecture.'), '<!-- wp:wp-mem/backlinks /-->'].join('\n')
    );
    const target = await site.api('GET', `/wp/v2/pages/${targetId}`);

    // Gutenberg's link picker inserts the page's permalink (e.g. /?page_id=ID on plain permalinks).
    await site.createPage(
        'Worker Notes',
        paragraphBlock(`Refer to <a href="${target.link}">ADR 015 Queues</a> before changing retries.`)
    );
    // Workspace reader links (#/read/{id}) are also indexed as backlinks.
    await site.createPage(
        'Workspace Runbook',
        paragraphBlock(`Open <a href="#/read/${targetId}">ADR 015 Queues</a> in workspace.`)
    );

    await page.goto(`/?page_id=${targetId}`);
    const backlinksAside = page.locator('aside.wp-mem-backlinks');
    await expect(backlinksAside).toBeVisible();
    await expect(backlinksAside.locator('li a')).toHaveText(['Worker Notes', 'Workspace Runbook']);

    let restRes;
    await test.step('Under post-name permalinks, resaving a citing page after moving its target preserves the backlink.', async () => {
        await enablePostNamePermalinks(page);
        const areaAId = await site.createPage('Area A', paragraphBlock('Area A.'));
        const areaBId = await site.createPage('Area B', paragraphBlock('Area B.'));
        const movedTargetId = await site.createPage(
            'ADR 017 Storage',
            [paragraphBlock('Storage architecture.'), '<!-- wp:wp-mem/backlinks /-->'].join('\n'),
            { parent: areaAId }
        );
        const movedBefore = await site.api('GET', `/wp/v2/pages/${movedTargetId}`);
        const citingId = await site.createPage(
            'Migration Brief',
            paragraphBlock(`See <a href="${movedBefore.link}">ADR 017 Storage</a> for storage rules.`)
        );

        await site.post(`/wp/v2/pages/${movedTargetId}`, { parent: areaBId });
        await site.post(`/wp/v2/pages/${citingId}`, {
            content: [
                paragraphBlock(`See <a href="${movedBefore.link}">ADR 017 Storage</a> for storage rules.`),
                paragraphBlock('Added unrelated migration note.'),
            ].join('\n'),
        });

        const movedAfter = await site.api('GET', `/wp/v2/pages/${movedTargetId}`);
        await page.goto(movedAfter.link);
        await expect(page.locator('aside.wp-mem-backlinks li a')).toHaveText(['Migration Brief']);

        restRes = await site.api('GET', `/wp-mem/v1/pages/${movedTargetId}/backlinks`);
        expect(restRes.count).toBe(1);
        expect(restRes.backlinks.map((b) => b.title)).toEqual(['Migration Brief']);

        await site.editor(page, movedTargetId);
        await ensurePageSidebarOpen(page);
        const panelBtn = page.getByRole('button', { name: /Backlinks \(1\)/ });
        await expect(panelBtn).toBeVisible();
        if ((await panelBtn.getAttribute('aria-expanded')) !== 'true') {
            await panelBtn.click();
        }
        await expect(page.locator('.wp-mem-backlinks-editor-list li a')).toHaveText(['Migration Brief']);
    });
});

test('#26 reconciles backlinks when a citing page is trashed, restored, or its link is removed', async ({ page, site }) => {
    const targetId = await site.createPage(
        'ADR 014 Caching',
        [paragraphBlock('Cache layer design.'), '<!-- wp:wp-mem/backlinks /-->'].join('\n')
    );
    const target = await site.api('GET', `/wp/v2/pages/${targetId}`);

    const checkoutId = await site.createPage(
        'Checkout Brief',
        [
            '<!-- wp:navigation {"overlayMenu":"never"} -->',
            `<!-- wp:navigation-link {"label":"ADR 014 Caching","type":"page","id":${targetId},"url":"${target.link}","kind":"post-type"} /-->`,
            '<!-- /wp:navigation -->',
        ].join('\n')
    );
    const perfId = await site.createPage(
        'Perf Review',
        [
            '<!-- wp:navigation {"overlayMenu":"never"} -->',
            `<!-- wp:navigation-link {"label":"ADR 014 Caching","type":"page","id":${targetId},"url":"${target.link}","kind":"post-type"} /-->`,
            '<!-- /wp:navigation -->',
        ].join('\n')
    );

    await page.goto(`/?page_id=${targetId}`);
    await expect(page.locator('aside.wp-mem-backlinks li a')).toHaveText(['Checkout Brief', 'Perf Review']);

    // Trash Perf Review in wp-admin Pages list.
    await page.goto('/wp-admin/edit.php?post_type=page');
    const perfRow = page.locator(`#post-${perfId}`);
    await perfRow.hover();
    await perfRow.locator('.trash a').click();
    await expect(page.locator('#message')).toContainText(/moved to the Trash/i);

    await page.goto(`/?page_id=${targetId}`);
    await expect(page.locator('aside.wp-mem-backlinks li a')).toHaveText(['Checkout Brief']);

    // Restore Perf Review from Trash -> re-indexed for admin.
    await page.goto('/wp-admin/edit.php?post_status=trash&post_type=page');
    const trashedRow = page.locator(`#post-${perfId}`);
    await trashedRow.hover();
    await trashedRow.locator('.untrash a').click();
    await expect(page.locator('#message')).toContainText(/restored from the Trash/i);

    await page.goto(`/?page_id=${targetId}`);
    await expect(page.locator('aside.wp-mem-backlinks li a')).toHaveText(['Checkout Brief', 'Perf Review']);

    // Remove the outgoing link from Checkout Brief and save -> disappears from backlinks.
    await site.api('POST', `/wp/v2/pages/${checkoutId}`, {
        content: paragraphBlock('Updated after cache removal.'),
    });
    await page.goto(`/?page_id=${targetId}`);
    await expect(page.locator('aside.wp-mem-backlinks li a')).toHaveText(['Perf Review']);
});

test('#26 hides private and draft citing pages from readers without disclosing titles or counts', async ({ page, site }) => {
    const targetId = await site.createPage(
        'ADR 014 Caching',
        [paragraphBlock('Cache layer design.'), '<!-- wp:wp-mem/backlinks /-->'].join('\n')
    );
    const target = await site.api('GET', `/wp/v2/pages/${targetId}`);
    const navCite = [
        '<!-- wp:navigation {"overlayMenu":"never"} -->',
        `<!-- wp:navigation-link {"label":"ADR 014 Caching","type":"page","id":${targetId},"url":"${target.link}","kind":"post-type"} /-->`,
        '<!-- /wp:navigation -->',
    ].join('\n');

    await site.createPage('Checkout Brief', navCite);
    const execBudgetId = await site.createPage('Executive Budget', navCite, { status: 'private' });
    await site.createPage('Draft Postmortem', navCite, { status: 'draft' });

    // Admin sees all 3 backlinks (WordPress prefixes private page titles).
    await page.goto(`/?page_id=${targetId}`);
    await expect(page.locator('aside.wp-mem-backlinks li a')).toHaveText([
        'Checkout Brief',
        'Draft Postmortem',
        'Private: Executive Budget',
    ]);

    // Reader sees only published Checkout Brief; restricted pages are completely undisclosed.
    const readerPage = await site.login('reader');
    await readerPage.goto(`/?page_id=${targetId}`);
    await expect(readerPage.locator('aside.wp-mem-backlinks li a')).toHaveText(['Checkout Brief']);
    await expect(readerPage.locator('body')).not.toContainText('Executive Budget');
    await expect(readerPage.locator('body')).not.toContainText('Draft Postmortem');

    // REST backlinks endpoint also filters count and items for reader.
    await site.open(readerPage, 'home');
    const restRes = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${targetId}/backlinks`);
    expect(restRes.status).toBe(200);
    expect(restRes.body.count).toBe(1);
    expect(restRes.body.backlinks.map((b) => b.title)).toEqual(['Checkout Brief']);

    // Granting reader access to private citing page Executive Budget makes it appear; revoking hides it again.
    const readerId = await getUserIdByLogin(site, 'reader');
    const grantId = await grantPageAccess(site, execBudgetId, readerId, 'view');

    await readerPage.goto(`/?page_id=${targetId}`);
    await expect(readerPage.locator('aside.wp-mem-backlinks li a')).toHaveText([
        'Checkout Brief',
        'Private: Executive Budget',
    ]);
    await site.open(readerPage, 'home');
    const grantedRes = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${targetId}/backlinks`);
    expect(grantedRes.status).toBe(200);
    expect(grantedRes.body.count).toBe(2);
    expect(grantedRes.body.backlinks.map((b) => b.title)).toEqual(['Checkout Brief', 'Private: Executive Budget']);

    await site.api('DELETE', `/wp-mem/v1/sharing/pages/${execBudgetId}/grants/${grantId}`);
    await readerPage.goto(`/?page_id=${targetId}`);
    await expect(readerPage.locator('aside.wp-mem-backlinks li a')).toHaveText(['Checkout Brief']);
    await expect(readerPage.locator('body')).not.toContainText('Executive Budget');
    await site.open(readerPage, 'home');
    const revokedRes = await restFetchAsCurrentUser(readerPage, `/wp-mem/v1/pages/${targetId}/backlinks`);
    expect(revokedRes.status).toBe(200);
    expect(revokedRes.body.count).toBe(1);
    expect(revokedRes.body.backlinks.map((b) => b.title)).toEqual(['Checkout Brief']);
});

// #27 — Copy a link to a specific block

test('#27 copies a stable block deep link from Gutenberg and lands on that block on frontend', async ({ page, site }) => {
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);

    const pageId = await site.createPage(
        'Pricing',
        [
            headingBlock('Overview', 2),
            paragraphBlock('Standard monthly plans renew automatically.'),
            paragraphBlock('Annual plans include a 20 percent discount.'),
        ].join('\n')
    );

    const canvas = await site.editor(page, pageId);
    const targetPara = canvas.locator('p', { hasText: 'Annual plans include a 20 percent discount.' });
    await expect(targetPara).toBeVisible();

    await openBlockOptionsMenu(page, targetPara);
    await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();

    await expect(
        page.locator('.components-snackbar').filter({ hasText: 'Block link copied to clipboard.' })
    ).toBeVisible();

    const copiedUrl = await page.evaluate(() => navigator.clipboard.readText());
    const parsed = new URL(copiedUrl);
    expect(parsed.hash).toMatch(/^#block-b-[a-z0-9]+$/i);
    const anchorId = parsed.hash.slice(1);

    // Navigate to the copied deep link on the frontend and verify target block anchor.
    await page.goto(copiedUrl);
    const targetEl = page.locator(`#${anchorId}`);
    await expect(targetEl).toBeVisible();
    await expect(targetEl).toContainText('Annual plans include a 20 percent discount.');
    await expect(targetEl).toHaveAttribute('data-wp-mem-block-id', /^b-[a-z0-9]+$/i);
});

test('#27 preserves manual HTML anchors and keeps block deep links stable after reordering blocks', async ({ page, site }) => {
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);

    const pageId = await site.createPage(
        'Pricing',
        [
            headingBlock('Pricing FAQ', 2, { anchor: 'pricing-faq' }),
            paragraphBlock('Annual plans include a 20 percent discount.'),
        ].join('\n')
    );

    const canvas = await site.editor(page, pageId);

    await test.step('Heading with manual anchor preserves #pricing-faq.', async () => {
        await openBlockOptionsMenu(page, canvas.locator('h2', { hasText: 'Pricing FAQ' }));
        await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
        const headingUrl = await page.evaluate(() => navigator.clipboard.readText());
        expect(new URL(headingUrl).hash).toBe('#pricing-faq');

    });
    let discountPara;
    let paraUrl;
    let paraAnchor;
    await test.step('Paragraph without manual anchor gets a persistent #block-b-... deep link.', async () => {
        discountPara = canvas.locator('p', { hasText: 'Annual plans include a 20 percent discount.' });
        await openBlockOptionsMenu(page, discountPara);
        await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
        paraUrl = await page.evaluate(() => navigator.clipboard.readText());
        paraAnchor = new URL(paraUrl).hash.slice(1);
        expect(paraAnchor).toMatch(/^block-b-[a-z0-9]+$/i);

    });
    let insertedPara;
    await test.step('Insert a new block before the discount paragraph and save to shift block positions.', async () => {
        await openBlockOptionsMenu(page, discountPara);
        await page.getByRole('menuitem', { name: 'Add before' }).click();
        insertedPara = canvas.locator('[data-type="core/paragraph"]').first();
        await insertedPara.fill('Updated pricing takes effect in April.');
        await expect(insertedPara).toHaveText('Updated pricing takes effect in April.');
        await saveEditor(page);

    });
    await test.step('Original deep links still resolve to the exact blocks on the frontend.', async () => {
        await page.goto(paraUrl);
        await expect(page.locator(`#${paraAnchor}`)).toContainText('Annual plans include a 20 percent discount.');
        await expect(page.locator('#pricing-faq')).toContainText('Pricing FAQ');
    });
});

test('#27 prevents unauthorized readers from opening or resolving a block deep link on a private page', async ({
    site,
}) => {
    const privateId = await site.createPage('Salary Bands', paragraphBlock('Senior band starts at level 5.'), {
        status: 'private',
    });

    const pageData = await site.api('GET', `/wp/v2/pages/${privateId}?context=edit`);
    const match = pageData.content.raw.match(/"wpMemBlockId":"([^"]+)"/);
    expect(match).not.toBeNull();
    const blockId = match[1];

    const linkData = await site.api('GET', `/wp-mem/v1/pages/${privateId}/block-link?block_id=${blockId}`);
    expect(linkData.href).toContain(`#block-${blockId}`);

    const readerPage = await site.login('reader');
    await readerPage.goto(linkData.href);
    await expect(readerPage.locator('body')).not.toContainText('Senior band starts at level 5.');
    await expect(readerPage.locator(`#block-${blockId}`)).toHaveCount(0);

    await test.step('REST resolve-block-link enforces page permissions before inspecting blocks.', async () => {
        await site.open(readerPage, 'home');
        const resolveRes = await restFetchAsCurrentUser(
            readerPage,
            `/wp-mem/v1/resolve-block-link?href=${encodeURIComponent(linkData.href)}`
        );
        expect(resolveRes.status).toBe(403);
    });
});

test('#27 scrolls a separate reader to copied block and manual anchors before and after reordering, across history, public visits, and denied access', async ({
    page,
    site,
}) => {
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);

    const pageId = await site.createPage(
        'Long Pricing Guide',
        [
            headingBlock('Pricing FAQ', 2, { anchor: 'pricing-faq' }),
            ...Array.from({ length: 48 }, (_, i) => paragraphBlock(`Section ${i}`)),
            paragraphBlock('Annual plans include a 20 percent discount.'),
            ...Array.from({ length: 24 }, (_, i) => paragraphBlock(`Appendix ${i}`)),
            headingBlock('Enterprise Terms', 2, { anchor: 'enterprise-terms' }),
            paragraphBlock('Custom invoicing is available for annual teams.'),
        ].join('\n')
    );

    const privateId = await site.createPage(
        'Executive Comp',
        [
            ...Array.from({ length: 48 }, (_, i) => paragraphBlock(`Confidential band ${i}`)),
            paragraphBlock('VP band starts at level 8.'),
        ].join('\n'),
        { status: 'private' }
    );

    const canvas = await site.editor(page, pageId);

    let discountPara;
    let paraUrl;
    let paraAnchor;
    let manualUrl;
    await test.step('Copy link for the generated paragraph anchor far below the fold.', async () => {
        discountPara = canvas.locator('p', { hasText: 'Annual plans include a 20 percent discount.' });
        await openBlockOptionsMenu(page, discountPara);
        await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
        paraUrl = await page.evaluate(() => navigator.clipboard.readText());
        paraAnchor = new URL(paraUrl).hash.slice(1);
        expect(paraAnchor).toMatch(/^block-b-[a-z0-9]+$/i);

        // Copy link for a manual HTML anchor further below the fold.
        const enterpriseHeading = canvas.locator('h2', { hasText: 'Enterprise Terms' });
        await openBlockOptionsMenu(page, enterpriseHeading);
        await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
        manualUrl = await page.evaluate(() => navigator.clipboard.readText());
        expect(new URL(manualUrl).hash).toBe('#enterprise-terms');

    });
    let reader;
    await test.step('Separate signed-in reader follows the copied permalink and lands with the target block in viewport.', async () => {
        reader = await site.login('reader');
        await reader.goto(paraUrl);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator(`#${paraAnchor}`)).toHaveText('Annual plans include a 20 percent discount.');
        expect(new URL(reader.url()).hash).toBe(`#${paraAnchor}`);
        await expect(reader.locator(`#${paraAnchor}`)).toBeInViewport();
        await expect(reader.locator('#pricing-faq')).not.toBeInViewport();

        // Navigating to the manual anchor on the same page scrolls to that manual anchor.
        await reader.goto(manualUrl);
        await expect(reader.locator('#enterprise-terms')).toHaveText('Enterprise Terms');
        expect(new URL(reader.url()).hash).toBe('#enterprise-terms');
        await expect(reader.locator('#enterprise-terms')).toBeInViewport();

    });
    await test.step('Back/forward navigation preserves workspace routing and scrolls back to each anchor.', async () => {
        await reader.locator('#wm-sidebar [data-wm-action="home"]').click();
        await expect(reader).toHaveURL(/#\/home$/);

        await reader.goBack();
        await expect(reader.locator('#enterprise-terms')).toHaveText('Enterprise Terms');
        expect(new URL(reader.url()).hash).toBe('#enterprise-terms');
        await expect(reader.locator('#enterprise-terms')).toBeInViewport();

        await reader.goBack();
        await expect(reader.locator(`#${paraAnchor}`)).toHaveText('Annual plans include a 20 percent discount.');
        expect(new URL(reader.url()).hash).toBe(`#${paraAnchor}`);
        await expect(reader.locator(`#${paraAnchor}`)).toBeInViewport();

        await reader.goForward();
        await expect(reader.locator('#enterprise-terms')).toBeInViewport();

        await reader.goForward();
        await expect(reader).toHaveURL(/#\/home$/);

    });
    await test.step('Missing anchors load the page cleanly at the top without errors.', async () => {
        const missingUrl = `${paraUrl.split('#')[0]}#missing-block-anchor`;
        await reader.goto(missingUrl);
        await expect(reader.locator('#wm-content h1')).toHaveText('Long Pricing Guide');
        await expect(reader.locator('#pricing-faq')).toBeInViewport();
        await expect(reader.locator('#wm-content .components-notice.is-error')).toHaveCount(0);

    });
    await test.step('Insert a paragraph before the target block in Gutenberg and save; re-opening paraUrl still scrolls to it.', async () => {
        await reader.goto('about:blank');
        await page.bringToFront();
        await openBlockOptionsMenu(page, discountPara);
        await page.getByRole('menuitem', { name: 'Add before' }).click();
        const insertedPara = canvas.locator('[data-type="core/paragraph"]').nth(48);
        await insertedPara.fill('Updated pricing takes effect in April.');
        await expect(insertedPara).toHaveText('Updated pricing takes effect in April.');
        await saveEditor(page);

        await reader.goto(paraUrl);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('#wm-content')).toContainText('Updated pricing takes effect in April.');
        await expect(reader.locator(`#${paraAnchor}`)).toHaveText('Annual plans include a 20 percent discount.');
        expect(new URL(reader.url()).hash).toBe(`#${paraAnchor}`);
        await expect(reader.locator(`#${paraAnchor}`)).toBeInViewport();

    });
    await test.step('Native public WordPress behavior stays intact for logged-out visitors.', async () => {
        const visitor = await site.visitor();
        await visitor.goto(paraUrl);
        await expect(visitor.locator('#wm-sidebar')).toHaveCount(0);
        await expect(visitor.locator(`#${paraAnchor}`)).toHaveText('Annual plans include a 20 percent discount.');
        await expect(visitor.locator(`#${paraAnchor}`)).toBeInViewport();

    });
    await test.step('Denied access on a private page block link exposes neither the block nor private text.', async () => {
        const privateData = await site.api('GET', `/wp/v2/pages/${privateId}?context=edit`);
        const privateIds = [...privateData.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
        const privateTargetId = privateIds.at(-1);
        expect(privateTargetId).toBeTruthy();
        const privateLink = await site.api('GET', `/wp-mem/v1/pages/${privateId}/block-link?block_id=${privateTargetId}`);

        await reader.goto(privateLink.href);
        await expect(reader.locator('body')).not.toContainText('VP band starts at level 8.');
        await expect(reader.locator(`#block-${privateTargetId}`)).toHaveCount(0);

        await site.open(reader, 'home');
        const deniedResolve = await restFetchAsCurrentUser(
            reader,
            `/wp-mem/v1/resolve-block-link?href=${encodeURIComponent(privateLink.href)}`
        );
        expect(deniedResolve.status).toBe(403);
    });
});

// #28 — Show the path to parent pages

test('#28 displays clickable parent breadcrumbs in workspace and updates them when a page moves', async ({ page, site }) => {
    const wsId = await site.createPage('Workspace', paragraphBlock('Root workspace.'));
    const engId = await site.createPage('Engineering', paragraphBlock('Engineering docs.'), { parent: wsId });
    const rfcsId = await site.createPage('RFCs', paragraphBlock('Request for comments.'), { parent: engId });
    const cacheId = await site.createPage('Cache Design', paragraphBlock('Caching architecture.'), {
        parent: rfcsId,
    });
    const prodId = await site.createPage('Product', paragraphBlock('Product docs.'), { parent: wsId });
    const specsId = await site.createPage('Specs', paragraphBlock('Product specs.'), { parent: prodId });

    // Open deeply nested page and verify 4-step trail.
    await site.open(page, `read/${cacheId}`);
    await expect(page.locator('#wm-breadcrumbs button')).toHaveText(['Workspace', 'Engineering', 'RFCs']);
    await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Cache Design');

    // Click ancestor Engineering to navigate up.
    await page.locator('#wm-breadcrumbs button', { hasText: 'Engineering' }).click();
    await expect(page.locator('#wm-content h1')).toHaveText('Engineering');
    await expect(page.locator('#wm-breadcrumbs button')).toHaveText(['Workspace']);
    await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Engineering');

    await test.step('Click root Workspace -> top-level page has no ancestor links.', async () => {
        await page.locator('#wm-breadcrumbs button', { hasText: 'Workspace' }).click();
        await expect(page.locator('#wm-content h1')).toHaveText('Workspace');
        await expect(page.locator('#wm-breadcrumbs button')).toHaveCount(0);
        await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Workspace');

        // Move Cache Design under Specs via Quick Edit and verify breadcrumbs update.
        await page.goto('/wp-admin/edit.php?post_type=page');
        const inlineRow = await openQuickEdit(page, cacheId);
        await inlineRow.locator('select[name="post_parent"]').selectOption(String(specsId));
        await saveQuickEdit(page, cacheId);

        await site.open(page, `read/${cacheId}`);
        await expect(page.locator('#wm-breadcrumbs button')).toHaveText(['Workspace', 'Product', 'Specs']);
        await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Cache Design');
    });
});

test('#28 hides inaccessible private ancestors from workspace breadcrumbs for readers', async ({ page, site }) => {
    const wsId = await site.createPage('Workspace', paragraphBlock('Public root.'));
    const secretId = await site.createPage('Secret Dept', paragraphBlock('Private department.'), {
        parent: wsId,
        status: 'private',
    });
    const faqId = await site.createPage('Public FAQ', paragraphBlock('Public answers.'), { parent: secretId });

    // Admin sees full trail including private ancestor.
    await site.open(page, `read/${faqId}`);
    await expect(page.locator('#wm-breadcrumbs button')).toHaveText(['Workspace', 'Secret Dept']);
    await expect(page.locator('#wm-breadcrumbs span')).toHaveText('Public FAQ');

    // Reader sees only accessible ancestors; Secret Dept is omitted.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${faqId}`);
    await expect(readerPage.locator('#wm-breadcrumbs button')).toHaveText(['Workspace']);
    await expect(readerPage.locator('#wm-breadcrumbs')).not.toContainText('Secret Dept');
    await expect(readerPage.locator('#wm-breadcrumbs span')).toHaveText('Public FAQ');
});

test('#28 renders the WordPress Breadcrumbs block trail on the frontend for nested pages', async ({ page, site }) => {
    const wsId = await site.createPage('Workspace', paragraphBlock('Root workspace.'));
    const engId = await site.createPage('Engineering', paragraphBlock('Engineering docs.'), { parent: wsId });
    const rfcsId = await site.createPage('RFCs', paragraphBlock('Request for comments.'), { parent: engId });
    const cacheId = await site.createPage(
        'Cache Design',
        ['<!-- wp:breadcrumbs /-->', paragraphBlock('Caching architecture.')].join('\n'),
        { parent: rfcsId }
    );

    await page.goto(`/?page_id=${cacheId}`);
    const crumbs = page.locator('nav.wp-block-breadcrumbs, nav[aria-label*="Breadcrumb" i]').first();
    await expect(crumbs).toBeVisible();
    await expect(crumbs.getByRole('link', { name: 'Workspace' })).toBeVisible();
    await expect(crumbs.getByRole('link', { name: 'Engineering' })).toBeVisible();
    await expect(crumbs.getByRole('link', { name: 'RFCs' })).toBeVisible();
    await expect(crumbs).toContainText('Cache Design');

    // Clicking an ancestor link in the Breadcrumbs block navigates to that parent page.
    await crumbs.getByRole('link', { name: 'Engineering' }).click();
    await expect(page.locator('main, article, body').first()).toContainText('Engineering docs.');
});
