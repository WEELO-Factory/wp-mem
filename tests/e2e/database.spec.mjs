import { test, expect, saveEditor } from './fixtures.mjs';

async function createDatabase(site, payload) {
    const res = await site.post('/wp-mem/v1/databases', payload);
    return res.database;
}

async function createRecord(site, dbId, payload) {
    const res = await site.post(`/wp-mem/v1/databases/${dbId}/records`, payload);
    return res.record;
}

async function createView(site, dbId, payload) {
    const res = await site.post(`/wp-mem/v1/databases/${dbId}/views`, payload);
    return res.view;
}

async function insertWorkspaceDatabaseBlock(page, canvas, { dbTitle, viewLabel } = {}) {
    const inserterToggle = page.getByRole('button', { name: 'Block Inserter', exact: true });
    if ((await inserterToggle.getAttribute('aria-pressed')) !== 'true') {
        await inserterToggle.click();
    }
    const search = page.getByRole('searchbox', { name: /Search/i }).first();
    await search.fill('Workspace Database');
    await page.locator('button.editor-block-list-item-wp-mem-database').click();

    const block = canvas.locator('.wm-db-block-editor').last();
    await expect(block).toBeVisible();

    if (dbTitle) {
        const dbSelect = block.getByLabel('Database', { exact: true });
        await expect(dbSelect).toBeVisible();
        await expect(dbSelect.locator('option', { hasText: dbTitle })).toHaveCount(1);
        await dbSelect.selectOption({ label: dbTitle });
        await expect(block).toContainText(dbTitle);
    }

    if (viewLabel) {
        const viewSelect = block.getByLabel('Saved view', { exact: true });
        await expect(viewSelect).toBeVisible();
        const option = viewSelect.locator('option', { hasText: viewLabel }).first();
        const value = await option.getAttribute('value');
        await viewSelect.selectOption(value);
    }

    return block;
}

// #40 — Store records as pages in a database

test('#40 creates a database record through the UI, opens it as a page, and edits its body in Gutenberg', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Product Launch' });
    await site.open(page, `database/${db.id}`);

    await expect(page.getByRole('heading', { name: 'Product Launch', level: 1 })).toBeVisible();
    await page.getByRole('button', { name: 'New record' }).click();

    const dialog = page.getByRole('dialog', { name: 'New record' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Title', { exact: true }).fill('Finalize pricing page');
    await dialog.getByLabel('Status', { exact: true }).selectOption('In progress');
    await dialog.getByLabel('Notes', { exact: true }).fill('Tier comparison matrix');
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(dialog).toBeHidden();

    const row = page.locator('.dataviews-view-table__row', { hasText: 'Finalize pricing page' });
    await expect(row).toBeVisible();
    await expect(row).toContainText('In progress');
    await expect(row).toContainText('Tier comparison matrix');

    // Database records stay out of the standalone Pages sidebar tree.
    await expect(page.locator('#wm-tree')).not.toContainText('Finalize pricing page');

    // Open the record as its own page and inspect its database properties header.
    await row.getByRole('button', { name: 'Finalize pricing page', exact: true }).click();
    await expect(page).toHaveURL(/#\/read\/\d+$/);
    const recordId = Number(page.url().match(/#\/read\/(\d+)$/)[1]);

    await expect(page.getByRole('heading', { name: 'Finalize pricing page', level: 1 })).toBeVisible();
    await expect(page.locator('#wm-content').getByRole('button', { name: 'Product Launch', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Edit Status for Finalize pricing page' })).toHaveText('In progress');
    await expect(page.getByRole('button', { name: 'Edit Notes for Finalize pricing page' })).toHaveText(
        'Tier comparison matrix'
    );

    // Edit the record's full page body in Gutenberg and verify both body and properties persist.
    const canvas = await site.editor(page, recordId);
    const bodyParagraph = canvas.getByRole('document', { name: /Add default block/i });
    await bodyParagraph.click();
    await page.keyboard.type('Compare starter and team plans in detail.');
    await saveEditor(page);

    await site.open(page, `read/${recordId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Compare starter and team plans in detail.');
    await expect(page.getByRole('button', { name: 'Edit Status for Finalize pricing page' })).toHaveText('In progress');
    await expect(page.getByRole('button', { name: 'Edit Notes for Finalize pricing page' })).toHaveText(
        'Tier comparison matrix'
    );
});

test('#40 edits record properties from its page view and reflects updates back in the database', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Launch Ops' });
    await createRecord(site, db.id, {
        title: 'Draft press release',
        fields: { status: 'In progress', notes: 'Embargo Tuesday' },
        content: '<!-- wp:paragraph --><p>Press announcement copy.</p><!-- /wp:paragraph -->',
    });
    const checklist = await createRecord(site, db.id, {
        title: 'Launch checklist',
        fields: { status: 'To do', notes: 'Pending legal' },
        content: '<!-- wp:paragraph --><p>Final readiness items.</p><!-- /wp:paragraph -->',
    });

    await site.open(page, `read/${checklist.id}`);
    await expect(page.getByRole('heading', { name: 'Launch checklist', level: 1 })).toBeVisible();
    await expect(page.locator('.wm-doc-body')).toContainText('Final readiness items.');

    await page.getByRole('button', { name: 'Edit properties', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Status', { exact: true }).selectOption('Review');
    await dialog.getByLabel('Notes', { exact: true }).fill('Legal sign-off received');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(dialog).toBeHidden();

    await expect(page.getByRole('button', { name: 'Edit Status for Launch checklist' })).toHaveText('Review');
    await expect(page.getByRole('button', { name: 'Edit Notes for Launch checklist' })).toHaveText(
        'Legal sign-off received'
    );

    // Navigate back to the database via the record's parent database link.
    await page.locator('#wm-content').getByRole('button', { name: 'Launch Ops', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}$`));

    const checklistRow = page.locator('.dataviews-view-table__row', { hasText: 'Launch checklist' });
    const pressRow = page.locator('.dataviews-view-table__row', { hasText: 'Draft press release' });
    await expect(checklistRow).toContainText('Review');
    await expect(checklistRow).toContainText('Legal sign-off received');
    await expect(pressRow).toContainText('In progress');
    await expect(pressRow).toContainText('Embargo Tuesday');

    await page.reload();
    await expect(page.locator('.dataviews-view-table__row', { hasText: 'Launch checklist' })).toContainText('Review');
});

// #41 — Typed fields and automatic metadata

test('#41 defines custom typed properties, saves typed values, and tracks creator vs last editor', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Budget Tracker' });
    await site.open(page, `database/${db.id}`);

    // Add a custom boolean property through Database settings.
    await page.getByRole('button', { name: 'Database options' }).click();
    await page.getByRole('menuitem', { name: 'Database settings' }).click();

    const settings = page.getByRole('dialog', { name: 'Database settings' });
    await expect(settings).toBeVisible();
    await settings.getByLabel('New property', { exact: true }).fill('Approved');
    await settings.getByLabel('Type', { exact: true }).selectOption('boolean');
    await settings.getByRole('button', { name: 'Add property' }).click();
    await expect(settings).toContainText('Approved · boolean');
    const schemaRefreshed = page.waitForResponse(
        async (res) =>
            res.request().method() === 'GET' &&
            res.ok() &&
            decodeURIComponent(res.url()).includes(`/wp-mem/v1/databases/${db.id}`) &&
            (await res.text()).includes('"approved"')
    );
    await settings.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(settings).toBeHidden();
    await schemaRefreshed;

    // Confirm DataViews has committed the new Approved property before opening New record.
    await page.getByRole('button', { name: 'Add filter' }).click();
    await expect(page.getByRole('menuitem', { name: 'Approved', exact: true })).toBeVisible();
    await page.keyboard.press('Escape');

    // Create a record populating every typed property.
    await page.getByRole('button', { name: 'New record' }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Title', { exact: true }).fill('Q2 Cloud Spend');
    await dialog.getByLabel('Status', { exact: true }).selectOption('In progress');
    await dialog.locator('.dataviews-controls__date input[type="date"]').fill('2026-06-15');
    await dialog.getByLabel('Owner', { exact: true }).selectOption({ label: 'editor' });
    await dialog.getByLabel('Priority', { exact: true }).fill('3');
    const tagsInput = dialog.getByLabel('Tags', { exact: true });
    await tagsInput.fill('Engineering');
    await tagsInput.press('Enter');
    await dialog.getByLabel('Notes', { exact: true }).fill('Reserved instances');
    await dialog.getByLabel('Approved', { exact: true }).check();
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(dialog).toBeHidden();

    const row = page.locator('.dataviews-view-table__row', { hasText: 'Q2 Cloud Spend' });
    await expect(row).toBeVisible();
    await expect(row).toContainText('In progress');
    await expect(row).toContainText('2026-06-15');
    await expect(row).toContainText('editor');
    await expect(row).toContainText('3');
    await expect(row).toContainText('Engineering');
    await expect(row).toContainText('Reserved instances');

    // Verify custom boolean field and automatic creator/last-editor metadata on the record page.
    await row.getByRole('button', { name: 'Q2 Cloud Spend', exact: true }).click();
    await expect(page).toHaveURL(/#\/read\/\d+$/);
    const recordId = Number(page.url().match(/#\/read\/(\d+)$/)[1]);
    await expect(page.getByRole('button', { name: 'Edit Approved for Q2 Cloud Spend' })).toHaveText('Yes');
    await expect(page.locator('#wm-content')).toContainText('Created by admin · Last edited by admin');

    // Have a second user (editor) open the record from the database, edit a property, and verify creator stays admin.
    const editorPage = await site.login('editor');
    await site.open(editorPage, `database/${db.id}`);
    await editorPage
        .locator('.dataviews-view-table__row', { hasText: 'Q2 Cloud Spend' })
        .getByRole('button', { name: 'Q2 Cloud Spend', exact: true })
        .click();
    await expect(editorPage).toHaveURL(new RegExp(`#/read/${recordId}$`));
    await editorPage.getByRole('button', { name: 'Edit Status for Q2 Cloud Spend' }).click();
    const popover = editorPage.locator('.wm-property');
    await popover.getByLabel('Status', { exact: true }).selectOption('Review');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();

    await expect(editorPage.locator('#wm-content')).toContainText('Created by admin · Last edited by editor');
    await editorPage.reload();
    await expect(editorPage.locator('#wm-content')).toContainText('Created by admin · Last edited by editor');
    await expect(editorPage.getByRole('button', { name: 'Edit Status for Q2 Cloud Spend' })).toHaveText('Review');
});

test('#41 enforces allowed typed options and protects against stale edits without data loss', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Compliance Queue' });
    const record = await createRecord(site, db.id, {
        title: 'SOC2 evidence',
        fields: { status: 'To do', priority: 2, tags: ['Docs'], notes: 'Initial draft' },
    });

    await site.open(page, `database/${db.id}`);
    await expect(page.locator('.dataviews-view-table__row', { hasText: 'SOC2 evidence' })).toBeVisible();

    // Unlisted tags are rejected by the typed FormTokenField validation.
    await page.getByRole('button', { name: 'Edit Tags for SOC2 evidence' }).click();
    const popover = page.locator('.wm-property');
    const tagsInput = popover.getByLabel('Tags', { exact: true });
    await tagsInput.fill('NotAValidTag');
    await tagsInput.press('Enter');
    await expect(popover.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
    await popover.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Edit Tags for SOC2 evidence' })).toHaveText('Docs');

    // Open Edit properties, have editor save a newer revision concurrently, and verify conflict notice preserves data.
    const row = page.locator('.dataviews-view-table__row', { hasText: 'SOC2 evidence' });
    await row.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'Edit properties' }).click();
    const editDialog = page.getByRole('dialog', { name: 'Edit properties' });
    await expect(editDialog).toBeVisible();
    await editDialog.getByLabel('Notes', { exact: true }).fill('Stale admin overwrite');

    const editorPage = await site.login('editor');
    await site.open(editorPage, `database/${db.id}`);
    await editorPage.getByRole('button', { name: 'Edit Notes for SOC2 evidence' }).click();
    const editorPopover = editorPage.locator('.wm-property');
    await editorPopover.getByLabel('Notes', { exact: true }).fill('Editor saved revision');
    await editorPopover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(editorPopover).toBeHidden();
    await expect(editorPage.getByRole('button', { name: 'Edit Notes for SOC2 evidence' })).toHaveText(
        'Editor saved revision'
    );

    // Admin's stale save is rejected with an error notice and does not clobber editor's saved value.
    await editDialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(editDialog).toContainText(/updated by someone else/i);
    await editDialog.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(editDialog).toBeHidden();

    await page.reload();
    await expect(page.getByRole('button', { name: 'Edit Notes for SOC2 evidence' })).toHaveText(
        'Editor saved revision'
    );
    expect(record.id).toBeGreaterThan(0);
});

test('#41 shows accessible feedback for unsupported tags across Enter and Tab and allows correction', async ({
    page,
    site,
}) => {
    const db = await createDatabase(site, { title: 'Types' });
    const record = await createRecord(site, db.id, {
        title: 'Brief',
        fields: {
            status: 'To do',
            tags: ['Docs'],
            priority: 3,
            notes: 'Scope',
            owner: 2,
            due_date: '2028-02-29',
        },
    });

    await site.open(page, `read/${record.id}`);
    await page.getByRole('button', { name: 'Edit Tags for Brief', exact: true }).click();
    const field = page.locator('.wm-property');
    const tags = field.getByLabel('Tags', { exact: true });
    const save = field.getByRole('button', { name: 'Save', exact: true });

    // Typing an unsupported tag and pressing Enter shows visible, accessible feedback and blocks Save.
    await tags.fill('UnsupportedTag');
    await tags.press('Enter');
    await expect(save).toBeDisabled();
    await expect(field.locator('.components-form-token-field__token.is-error')).toContainText('UnsupportedTag');
    await expect(field).toContainText(
        /invalid|allowed|choose|unknown|select|unlisted|valid |not a |not an |does not|isn.t|can.t/i
    );
    await expect(field).toContainText('UnsupportedTag');
    await expect(field).toContainText('Design, Engineering, Docs, Urgent');
    await expect(tags).toHaveAttribute('aria-invalid', 'true');
    const describedBy = await tags.getAttribute('aria-describedby');
    expect(describedBy).toBeTruthy();
    const describedText = await page.evaluate((ids) =>
        ids
            .split(/\s+/)
            .map((id) => document.getElementById(id)?.textContent || '')
            .join(' '),
        describedBy
    );
    expect(describedText).toContain('UnsupportedTag');

    // Tabbing away must preserve the unsupported tag feedback instead of silently discarding it.
    await tags.press('Tab');
    await expect(field).toContainText(
        /invalid|allowed|choose|unknown|select|unlisted|valid |not a |not an |does not|isn.t|can.t/i
    );
    await expect(field).toContainText('UnsupportedTag');
    await expect(field.locator('.components-form-token-field__token.is-error')).toContainText('UnsupportedTag');
    await expect(tags).toHaveAttribute('aria-invalid', 'true');
    await expect(save).toBeDisabled();

    // Cancelling leaves the saved record untouched.
    await field.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(field).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Tags for Brief', exact: true })).toHaveText('Docs');
    const unchanged = (await site.api('GET', `/wp-mem/v1/databases/${db.id}/records/${record.id}`)).record;
    expect(unchanged.fields.tags).toEqual(['Docs']);
    expect(unchanged.revision).toBe(record.revision);

    // Reopen, reproduce Enter + Tab, remove the invalid tag, add a valid tag, and save.
    await page.getByRole('button', { name: 'Edit Tags for Brief', exact: true }).click();
    await tags.fill('UnsupportedTag');
    await tags.press('Enter');
    await tags.press('Tab');
    await expect(save).toBeDisabled();
    await field.locator('.components-form-token-field__token.is-error button').click();
    await expect(field.locator('.components-form-token-field__token.is-error')).toHaveCount(0);
    await expect(tags).not.toHaveAttribute('aria-invalid', 'true');
    await tags.fill('Engineering');
    await tags.press('Enter');
    await expect(save).toBeEnabled();
    await save.click();
    await expect(field).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Tags for Brief', exact: true })).toHaveText(
        'Docs, Engineering'
    );
    await page.reload();
    await expect(page.getByRole('button', { name: 'Edit Tags for Brief', exact: true })).toHaveText(
        'Docs, Engineering'
    );

    // Edit properties dialog also prevents saving invalid tags even when Title is valid.
    await page.getByRole('button', { name: 'Edit properties', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    const modalTags = dialog.getByLabel('Tags', { exact: true });
    const modalSave = dialog.getByRole('button', { name: 'Save', exact: true });
    await expect(modalSave).toBeEnabled();
    await modalTags.fill('BadModalTag');
    await modalTags.press('Enter');
    await expect(modalSave).toBeDisabled();
    await expect(dialog).toContainText('BadModalTag');
    await expect(modalTags).toHaveAttribute('aria-invalid', 'true');
    await dialog.locator('.components-form-token-field__token.is-error button').click();
    await modalTags.fill('Design');
    await modalTags.press('Enter');
    await expect(modalSave).toBeEnabled();
    await modalSave.click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Tags for Brief', exact: true })).toHaveText(
        'Docs, Engineering, Design'
    );
});

test('#41 rejects invalid values across all six typed properties while preserving data, metadata and permissions', async ({
    page,
    site,
}) => {
    const db = await createDatabase(site, { title: 'Types' });
    const path = `/wp-mem/v1/databases/${db.id}/records`;
    const valid = {
        status: 'To do',
        tags: ['Docs'],
        priority: 3,
        notes: 'Scope',
        owner: 2,
        due_date: '2028-02-29',
    };
    const record = await createRecord(site, db.id, { title: 'Brief', fields: valid });
    expect(record.fields).toMatchObject(valid);

    await site.open(page, `read/${record.id}`);
    for (const [key, value] of Object.entries({
        status: 'Unlisted',
        tags: ['Unlisted'],
        priority: 'not numeric',
        notes: { x: 'test' },
        owner: 7777777,
        due_date: '2027-02-29',
    })) {
        const result = await page.evaluate(
            async ({ recordPath, revision, fieldKey, fieldValue }) => {
                try {
                    await window.wp.apiFetch({
                        path: recordPath,
                        method: 'PATCH',
                        data: { revision, fields: { [fieldKey]: fieldValue } },
                    });
                    return { status: 200 };
                } catch (e) {
                    return { status: e.data?.status, code: e.code, message: e.message, errors: e.data?.errors };
                }
            },
            { recordPath: `${path}/${record.id}`, fieldKey: key, fieldValue: value, revision: record.revision }
        );
        expect(result.status).toBeGreaterThanOrEqual(400);
        expect(result.message).toBeTruthy();
        expect(result.errors?.[key]).toBeTruthy();

        const actual = (await site.api('GET', `${path}/${record.id}`)).record;
        expect(actual.fields).toMatchObject(valid);
        expect(actual.revision).toBe(record.revision);
        expect(actual.creator).toEqual(record.creator);
        expect(actual.createdAt).toBe(record.createdAt);
        expect(actual.lastEditor).toEqual(record.lastEditor);
        expect(actual.modifiedAt).toBe(record.modifiedAt);
    }

    // A read-only subscriber sees the record values but gets no edit controls and is denied on write.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${record.id}`);
    await expect(readerPage.locator('#wm-content')).toContainText('Docs');
    await expect(readerPage.locator('#wm-content')).toContainText('Scope');
    await expect(readerPage.getByRole('button', { name: 'Edit Tags for Brief', exact: true })).toHaveCount(0);
    await expect(readerPage.getByRole('button', { name: 'Edit properties', exact: true })).toHaveCount(0);
    const denied = await readerPage.evaluate(
        async ({ recordPath, revision }) => {
            try {
                await window.wp.apiFetch({
                    path: recordPath,
                    method: 'PATCH',
                    data: { revision, fields: { tags: ['Urgent'] } },
                });
                return { status: 200 };
            } catch (e) {
                return { status: e.data?.status };
            }
        },
        { recordPath: `${path}/${record.id}`, revision: record.revision }
    );
    expect(denied.status).toBe(403);

    // An editor gets feedback on Tab without Enter too, corrects to a valid tag, and updates last editor while keeping creator fixed.
    const editorPage = await site.login('editor');
    await site.open(editorPage, `read/${record.id}`);
    await editorPage.getByRole('button', { name: 'Edit Tags for Brief', exact: true }).click();
    const field = editorPage.locator('.wm-property');
    const tags = field.getByLabel('Tags', { exact: true });
    const save = field.getByRole('button', { name: 'Save', exact: true });
    await tags.fill('UnsupportedTabTag');
    await tags.press('Tab');
    await expect(field).toContainText('UnsupportedTabTag');
    await expect(save).toBeDisabled();
    await field.locator('.components-form-token-field__token.is-error button').click();
    await tags.fill('Urgent');
    await tags.press('Enter');
    await expect(save).toBeEnabled();
    await save.click();
    await expect(field).toBeHidden();

    await expect(editorPage.getByRole('button', { name: 'Edit Tags for Brief', exact: true })).toHaveText(
        'Docs, Urgent'
    );
    await expect(editorPage.locator('#wm-content')).toContainText('Created by admin · Last edited by editor');

    const afterEdit = (await site.api('GET', `${path}/${record.id}`)).record;
    expect(afterEdit.fields).toMatchObject({ ...valid, tags: ['Docs', 'Urgent'] });
    expect(afterEdit.creator).toEqual(record.creator);
    expect(afterEdit.createdAt).toBe(record.createdAt);
    expect(afterEdit.lastEditor.name).toBe('editor');
    expect(afterEdit.revision).toBeGreaterThan(record.revision);
});

test('#41 requires optimistic version fields on REST updates and rejects competing schema edits without discarding fields', async ({
    page,
    site,
}) => {
    const db = await createDatabase(site, { title: 'Concurrent Schema Lab' });
    const record = await createRecord(site, db.id, {
        title: 'Guarded Row',
        fields: { status: 'To do', notes: 'Original note' },
    });

    await site.open(page, `database/${db.id}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Concurrent Schema Lab');

    // #568: Direct REST schema PATCH without schemaVersion and record PATCH without revision return 422 without mutating state.
    const restChecks = await page.evaluate(
        async ({ dbId, recordId, fields }) => {
            const call = async (path, data) => {
                try {
                    await window.wp.apiFetch({ path, method: 'PATCH', data });
                    return { status: 200 };
                } catch (err) {
                    return { status: err.data?.status, code: err.code };
                }
            };
            const missingSchemaVer = await call(`/wp-mem/v1/databases/${dbId}`, {
                fields: [...fields, { id: 'unversioned', name: 'Unversioned', type: 'text', default: '' }],
            });
            const missingRevision = await call(`/wp-mem/v1/databases/${dbId}/records/${recordId}`, {
                fields: { notes: 'Unversioned overwrite' },
            });
            const titleOnlyOk = await call(`/wp-mem/v1/databases/${dbId}`, {
                title: 'Concurrent Schema Lab v1',
            });
            return { missingSchemaVer, missingRevision, titleOnlyOk };
        },
        { dbId: db.id, recordId: record.id, fields: db.fields }
    );
    expect(restChecks.missingSchemaVer).toEqual({ status: 422, code: 'schema_version_required' });
    expect(restChecks.missingRevision).toEqual({ status: 422, code: 'revision_required' });
    expect(restChecks.titleOnlyOk).toEqual({ status: 200 });

    // #568 permission boundary: read-only subscriber omitting version fields receives 403, not 422.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `database/${db.id}`);
    const readerChecks = await readerPage.evaluate(
        async ({ dbId, recordId, fields }) => {
            const call = async (path, data) => {
                try {
                    await window.wp.apiFetch({ path, method: 'PATCH', data });
                    return { status: 200 };
                } catch (err) {
                    return { status: err.data?.status, code: err.code };
                }
            };
            return {
                schemaDenied: await call(`/wp-mem/v1/databases/${dbId}`, { fields }),
                recordDenied: await call(`/wp-mem/v1/databases/${dbId}/records/${recordId}`, { title: 'Denied' }),
            };
        },
        { dbId: db.id, recordId: record.id, fields: db.fields }
    );
    expect(readerChecks.schemaDenied.status).toBe(403);
    expect(readerChecks.recordDenied.status).toBe(403);

    // #571: Two editors open Database settings at the same schemaVersion; only the first save succeeds and the second sees a 409 error without losing Editor 1's property.
    const editorPage = await site.login('editor');
    await site.open(page, `database/${db.id}`);
    await site.open(editorPage, `database/${db.id}`);

    await page.getByRole('button', { name: 'Database options' }).click();
    await page.getByRole('menuitem', { name: 'Database settings' }).click();
    const adminDialog = page.getByRole('dialog', { name: 'Database settings' });

    await editorPage.getByRole('button', { name: 'Database options' }).click();
    await editorPage.getByRole('menuitem', { name: 'Database settings' }).click();
    const editorDialog = editorPage.getByRole('dialog', { name: 'Database settings' });

    await adminDialog.getByLabel('New property').fill('Budget Code');
    await adminDialog.getByRole('button', { name: 'Add property' }).click();
    await adminDialog.getByRole('button', { name: 'Save' }).click();
    await expect(adminDialog).toBeHidden();

    await editorDialog.getByLabel('New property').fill('Stale Field');
    await editorDialog.getByRole('button', { name: 'Add property' }).click();
    const staleResp = editorPage.waitForResponse((res) => {
        const req = res.request();
        const isPatch =
            req.method() === 'PATCH' || (req.headers()['x-http-method-override'] || '').toUpperCase() === 'PATCH';
        return isPatch && decodeURIComponent(res.url()).includes(`/wp-mem/v1/databases/${db.id}`);
    });
    await editorDialog.getByRole('button', { name: 'Save' }).click();
    expect((await staleResp).status()).toBe(409);
    await expect(editorDialog.locator('.components-notice.is-error')).toContainText(/changed|reload/i);

    // Parallel REST schema PATCHes sharing the same schemaVersion produce strictly one 200 and one 409.
    const currentDb = (await site.api('GET', `/wp-mem/v1/databases/${db.id}`)).database;
    const parallelStatuses = await page.evaluate(
        async ({ dbId, schemaVersion, fields }) => {
            const send = async (id, name) => {
                try {
                    await window.wp.apiFetch({
                        path: `/wp-mem/v1/databases/${dbId}`,
                        method: 'PATCH',
                        data: { schemaVersion, fields: [...fields, { id, name, type: 'text', default: '' }] },
                    });
                    return 200;
                } catch (err) {
                    return err.data?.status ?? 0;
                }
            };
            return Promise.all([send('race_one', 'Race One'), send('race_two', 'Race Two')]);
        },
        { dbId: db.id, schemaVersion: currentDb.schemaVersion, fields: currentDb.fields }
    );
    expect([...parallelStatuses].sort()).toEqual([200, 409]);

    await page.reload();
    const finalDb = (await site.api('GET', `/wp-mem/v1/databases/${db.id}`)).database;
    const finalFieldIds = finalDb.fields.map((f) => f.id);
    expect(finalFieldIds).toContain('budget_code');
    expect(finalFieldIds).not.toContain('stale_field');
    expect(finalFieldIds.includes('race_one') !== finalFieldIds.includes('race_two')).toBe(true);
    const finalRecord = (await site.api('GET', `/wp-mem/v1/databases/${db.id}/records/${record.id}`)).record;
    expect(finalRecord.fields.notes).toBe('Original note');
});

// #42 — Open a database as its own page

test('#42 creates a standalone database from the sidebar and opens it at its own workspace URL', async ({ page, site }) => {
    await site.open(page, 'home');

    await page.locator('#wm-sidebar [data-wm-action="new-database"]').click();
    const dialog = page.getByRole('dialog', { name: 'Create database' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Create', exact: true })).toBeDisabled();

    await dialog.getByLabel('Name', { exact: true }).fill('Engineering Roadmap');
    await dialog.getByLabel('Description', { exact: true }).fill('Quarterly technical milestones');
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(dialog).toBeHidden();

    await expect(page).toHaveURL(/#\/database\/\d+$/);
    await expect(page.getByRole('heading', { name: 'Engineering Roadmap', level: 1 })).toBeVisible();
    await expect(page.locator('#wm-content')).toContainText('Quarterly technical milestones');
    await expect(page.locator('#wm-breadcrumbs')).toContainText('Engineering Roadmap');

    const sidebarItem = page.locator('#wm-sidebar button.wm-page-name', { hasText: 'Engineering Roadmap' });
    await expect(sidebarItem).toHaveAttribute('aria-pressed', 'true');

    // Direct navigation / reload preserves the standalone database screen.
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Engineering Roadmap', level: 1 })).toBeVisible();
    await expect(page.locator('#wm-content')).toContainText('Quarterly technical milestones');
});

test('#42 navigates from the Databases directory and sidebar saved-view menu to standalone database pages', async ({ page, site }) => {
    const specsDb = await createDatabase(site, {
        title: 'Product Specs',
        description: 'Architecture proposals',
    });
    await createRecord(site, specsDb.id, { title: 'Sync engine spec' });
    await createRecord(site, specsDb.id, { title: 'Search index spec' });

    const triageDb = await createDatabase(site, {
        title: 'Bug Triage',
        description: 'Incoming defects',
    });
    await createRecord(site, triageDb.id, { title: 'Safari toolbar alignment', fields: { status: 'Review' } });

    await site.open(page, 'databases');
    await expect(page.getByRole('heading', { name: 'Databases', level: 1 })).toBeVisible();
    await expect(page.locator('#wm-content')).toContainText('Product Specs');
    await expect(page.locator('#wm-content')).toContainText('Architecture proposals');
    await expect(page.locator('#wm-content')).toContainText('Bug Triage');

    // Open Product Specs as its own full page from the directory.
    await page.locator('#wm-content').getByRole('menuitem', { name: /Product Specs/ }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${specsDb.id}$`));
    await expect(page.getByRole('heading', { name: 'Product Specs', level: 1 })).toBeVisible();
    await expect(page.locator('#wm-content')).toContainText('Sync engine spec');

    // Jump directly to Bug Triage's Board view using the sidebar view shortcut menu.
    await page.locator('#wm-sidebar').getByRole('button', { name: 'Views for Bug Triage' }).click();
    await page.getByRole('menuitem', { name: 'Board', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${triageDb.id}/view_board$`));
    await expect(page.getByRole('heading', { name: 'Bug Triage', level: 1 })).toBeVisible();
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue('view_board');
    await expect(page.locator('.wm-board')).toBeVisible();
    await expect(page.getByRole('region', { name: 'Review', exact: true })).toContainText('Safari toolbar alignment');
});

test('#42 round-trips a private saved board URL across tabs, reloads, history, unauthorized viewers, and deleted views', async ({
    page,
    site,
}) => {
    const db = await createDatabase(site, { title: 'Release flow', visibility: 'workspace' });
    await createRecord(site, db.id, {
        title: 'Brief',
        visibility: 'workspace',
        fields: { status: 'To do', priority: 2, notes: 'Launch 2', due_date: '2026-12-10' },
    });
    await createRecord(site, db.id, {
        title: 'Tasks',
        visibility: 'workspace',
        fields: { status: 'To do', priority: 1, notes: 'Launch 1', due_date: '2026-12-10' },
    });
    const privateBoard = await createView(site, db.id, {
        name: 'Private board',
        layout: 'board',
        visibility: 'private',
        groupBy: 'status',
        sort: [{ field: 'priority', direction: 'desc' }],
    });

    const vault = await createDatabase(site, { title: 'Executive Vault', visibility: 'private' });
    await createRecord(site, vault.id, {
        title: 'Vault secret',
        visibility: 'private',
        fields: { status: 'To do' },
    });

    // Opening the database normally preserves the default route without a saved-view segment.
    await site.open(page, `database/${db.id}`);
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(page.locator('table.dataviews-view-table')).toBeVisible();
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue('view_table');

    // Selecting the named private board updates the URL and renders sorted cards.
    await page.getByLabel('Saved view', { exact: true }).selectOption(privateBoard.id);
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/${privateBoard.id}$`));
    await expect(page.locator('.wm-board')).toContainText('Brief');
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue(privateBoard.id);
    const todoCards = page.getByRole('region', { name: 'To do', exact: true }).locator('[draggable="true"] button.is-link');
    await expect(todoCards).toHaveText(['Brief', 'Tasks']);

    // Copy link and open the copied URL in a fresh tab as the same user to verify the private board persists (QA #42.2).
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.getByRole('button', { name: 'Database options' }).click();
    await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Link copied.');
    const boardUrl = await page.evaluate(() => navigator.clipboard.readText());
    expect(boardUrl).toBe(page.url());
    const freshTab = await page.context().newPage();
    await freshTab.goto(boardUrl);
    await expect(freshTab.locator('.wm-board')).toContainText('Brief');
    await expect(freshTab.getByLabel('Saved view', { exact: true })).toHaveValue(privateBoard.id);
    await expect(freshTab).toHaveURL(new RegExp(`#/database/${db.id}/${privateBoard.id}$`));

    // Reloading the fresh tab also preserves the private board view.
    await freshTab.reload();
    await expect(freshTab.locator('.wm-board')).toContainText('Brief');
    await expect(freshTab.getByLabel('Saved view', { exact: true })).toHaveValue(privateBoard.id);

    // Browser history Back/Forward moves cleanly between views and the normal default route.
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_list');
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/view_list$`));
    await expect(page.locator('.dataviews-view-list')).toContainText('Brief');

    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/${privateBoard.id}$`));
    await expect(page.locator('.wm-board')).toContainText('Brief');
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue(privateBoard.id);

    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(page.locator('table.dataviews-view-table')).toContainText('Brief');
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue('view_table');

    await page.goForward();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/${privateBoard.id}$`));
    await expect(page.locator('.wm-board')).toContainText('Brief');
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue(privateBoard.id);

    // Another reader who can read the database cannot open the copied private view link or see its config/records.
    const reader = await site.login('reader');
    await reader.goto(boardUrl);
    await expect(reader.locator('#wm-sidebar')).toBeVisible();
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(reader.locator('.wm-board')).toHaveCount(0);
    await expect(reader.locator('#wm-content')).not.toContainText('Private board');
    await expect(reader.locator('#wm-content')).not.toContainText('Brief');

    // Reader can recover cleanly to the shared default view without discovering the private view.
    await reader.getByRole('button', { name: 'Open default view', exact: true }).click();
    await expect(reader).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(reader.locator('table.dataviews-view-table')).toContainText('Brief');
    const readerViewLabels = await reader.getByLabel('Saved view', { exact: true }).locator('option').allTextContents();
    expect(readerViewLabels).not.toContain('Private board');

    // Reader opening a saved-view link to a private database gets denied with zero metadata or record leaks.
    await site.open(reader, `database/${vault.id}/view_board`);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(reader.locator('#wm-content')).not.toContainText('Executive Vault');
    await expect(reader.locator('#wm-content')).not.toContainText('Vault secret');
    await expect(reader.getByRole('button', { name: 'Open default view', exact: true })).toHaveCount(0);

    // A logged-out visitor cannot access the copied view URL.
    const visitor = await site.visitor();
    await visitor.goto(boardUrl);
    await expect(visitor).toHaveURL(/wp-login\.php/);
    await expect(visitor.locator('body')).not.toContainText('Private board');
    await expect(visitor.locator('body')).not.toContainText('Brief');

    // Unknown saved view ID falls back safely to the default view and cleans the URL.
    await site.open(page, `database/${db.id}/view_does_not_exist`);
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(page.locator('table.dataviews-view-table')).toContainText('Brief');
    await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue('view_table');
    await expect(page.locator('.wm-notifications')).toContainText(/unavailable/i);

    // Malformed view segments fail closed to Home without crashing.
    await site.open(page, `database/${db.id}/bad..view`);
    await expect(page).toHaveURL(/#\/home$/);

    // Deleting the private board while another tab holds its URL recovers cleanly on reload.
    await site.api('DELETE', `/wp-mem/v1/databases/${db.id}/views/${privateBoard.id}`);
    await freshTab.reload();
    await expect(freshTab).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(freshTab.locator('table.dataviews-view-table')).toContainText('Brief');
    await expect(freshTab.getByLabel('Saved view', { exact: true })).toHaveValue('view_table');
    await expect(freshTab.locator('.wm-notifications')).toContainText(/unavailable/i);
    await freshTab.close();
});

// #43 — Place a database inside a document

test('#43 inserts a Workspace Database block in Gutenberg and edits records in place inside the document', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Sprint Tasks' });
    await createRecord(site, db.id, {
        title: 'Ship API docs',
        fields: { status: 'To do', notes: 'Add auth examples' },
    });
    const docId = await site.createPage(
        'Q3 Launch Plan',
        '<!-- wp:paragraph --><p>Plan overview before the embedded tracker.</p><!-- /wp:paragraph -->'
    );

    const canvas = await site.editor(page, docId);
    await insertWorkspaceDatabaseBlock(page, canvas, { dbTitle: 'Sprint Tasks' });
    await saveEditor(page);

    await site.open(page, `read/${docId}`);
    await expect(page.getByRole('heading', { name: 'Q3 Launch Plan', level: 1 })).toBeVisible();
    await expect(page.locator('.wm-doc-body')).toContainText('Plan overview before the embedded tracker.');

    const embed = page.locator('.wm-embedded');
    await expect(embed).toBeVisible();
    await expect(embed).toContainText('Sprint Tasks');
    await expect(embed).toContainText('Ship API docs');

    // Edit the record directly inside the embedded document view.
    await embed.getByRole('button', { name: 'Edit Status for Ship API docs' }).click();
    const popover = page.locator('.wm-property');
    await popover.getByLabel('Status', { exact: true }).selectOption('In progress');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(embed.getByRole('button', { name: 'Edit Status for Ship API docs' })).toHaveText('In progress');

    // Verify the in-place edit updated the source database itself.
    await embed.getByRole('button', { name: 'Sprint Tasks', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(page.getByRole('button', { name: 'Edit Status for Ship API docs' })).toHaveText('In progress');
});

test('#43 adds a record from an embedded database and removing the block leaves source records intact', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Design Reviews' });
    await createRecord(site, db.id, {
        title: 'Header audit',
        fields: { status: 'In progress' },
    });
    const docId = await site.createPage(
        'Design Critique Notes',
        `<!-- wp:paragraph --><p>Weekly visual QA checklist.</p><!-- /wp:paragraph -->\n<!-- wp:wp-mem/database {"databaseId":${db.id}} /-->`
    );

    await site.open(page, `read/${docId}`);
    const embed = page.locator('.wm-embedded');
    await expect(embed).toContainText('Header audit');

    await embed.getByRole('button', { name: 'New record' }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await dialog.getByLabel('Title', { exact: true }).fill('Footer contrast check');
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(embed).toContainText('Footer contrast check');

    // Remove the embedded block in Gutenberg and confirm source records remain untouched.
    const canvas = await site.editor(page, docId);
    const block = canvas.locator('.wm-db-block-editor');
    await expect(block).toContainText('Removing this block leaves the source database intact.');
    await block.click();
    const blockOptions = page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Options' });
    await blockOptions.click();
    await page.getByRole('menuitem', { name: /Delete|Remove/i }).click();
    await expect(block).toHaveCount(0);
    await saveEditor(page);

    await site.open(page, `read/${docId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Weekly visual QA checklist.');
    await expect(page.locator('.wm-embedded')).toHaveCount(0);

    await site.open(page, `database/${db.id}`);
    await expect(page.locator('.dataviews-view-table__row', { hasText: 'Header audit' })).toBeVisible();
    await expect(page.locator('.dataviews-view-table__row', { hasText: 'Footer contrast check' })).toBeVisible();
});

test('#43 honors embedded Rows per page, board layout and independent display settings across embeds without altering the source view', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Sprint Backlog' });
    for (let i = 1; i <= 7; i += 1) {
        await createRecord(site, db.id, {
            title: `Backlog Task ${String(i).padStart(2, '0')}`,
            visibility: 'workspace',
            fields: { status: i <= 4 ? 'To do' : 'In progress', priority: i },
        });
    }
    await createRecord(site, db.id, {
        title: 'Private Task 08',
        visibility: 'private',
        fields: { status: 'Done', priority: 8 },
    });

    const docId = await site.createPage(
        'Q4 Delivery Brief',
        '<!-- wp:paragraph --><p>Opening brief paragraph.</p><!-- /wp:paragraph -->\n<!-- wp:paragraph --><p>Closing brief paragraph.</p><!-- /wp:paragraph -->'
    );

    // Insert first embed via Gutenberg and set Rows per page to 5 in the block inspector.
    const canvas = await site.editor(page, docId);
    await insertWorkspaceDatabaseBlock(page, canvas, { dbTitle: 'Sprint Backlog' });
    const inspector = page.locator('.interface-complementary-area');
    if (!(await inspector.isVisible())) {
        await page.getByRole('button', { name: 'Settings', exact: true }).click();
    }
    const perPageInput = inspector.getByRole('spinbutton', { name: 'Rows per page' });
    await expect(perPageInput).toBeVisible();
    await perPageInput.fill('5');

    // Insert a second independent embed configured with Board layout and 5 cards per lane.
    await insertWorkspaceDatabaseBlock(page, canvas, { dbTitle: 'Sprint Backlog' });
    await inspector.getByLabel('Layout', { exact: true }).selectOption('board');
    await inspector.getByRole('spinbutton', { name: 'Rows per page' }).fill('5');
    await saveEditor(page);

    await site.open(page, `read/${docId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Opening brief paragraph.');
    await expect(page.locator('.wm-doc-body')).toContainText('Closing brief paragraph.');

    const embeds = page.locator('.wm-embedded');
    await expect(embeds).toHaveCount(2);

    const pagedEmbed = embeds.nth(0);
    const boardEmbed = embeds.nth(1);

    // First embed shows 5 rows on page 1 and 3 remaining rows on page 2.
    await expect(pagedEmbed.locator('tbody .dataviews-view-table__row')).toHaveCount(5);
    await pagedEmbed.getByRole('button', { name: 'Next page' }).click();
    await expect(pagedEmbed.locator('tbody .dataviews-view-table__row')).toHaveCount(3);
    await expect(pagedEmbed).toContainText('Private Task 08');

    // Second embed renders as a Kanban board independently of the first embed.
    await expect(boardEmbed.locator('.wm-board')).toBeVisible();
    await expect(boardEmbed.getByRole('region', { name: 'To do', exact: true })).toContainText('Backlog Task 01');
    await expect(boardEmbed.getByRole('region', { name: 'In progress', exact: true })).toContainText('Backlog Task 05');

    // Opening the source database retains its own default table view and page size (all 8 rows).
    await site.open(page, `database/${db.id}`);
    await expect(page.locator('tbody .dataviews-view-table__row')).toHaveCount(8);

    // A read-only subscriber gets the same perPage=5 and board layout without private rows or mutation controls.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${docId}`);
    const readerEmbeds = readerPage.locator('.wm-embedded');
    await expect(readerEmbeds).toHaveCount(2);
    await expect(readerEmbeds.nth(0).locator('tbody .dataviews-view-table__row')).toHaveCount(5);
    await readerEmbeds.nth(0).getByRole('button', { name: 'Next page' }).click();
    await expect(readerEmbeds.nth(0).locator('tbody .dataviews-view-table__row')).toHaveCount(2);
    await expect(readerEmbeds.nth(0)).not.toContainText('Private Task 08');
    await expect(readerEmbeds.nth(1).locator('.wm-board')).toBeVisible();
    await expect(readerEmbeds.nth(1).locator('[draggable="true"]')).toHaveCount(0);
});

// #44 — Show a linked view of an existing database

test('#44 renders two distinct linked saved views of the same database in one document without duplicating records', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Release Tracker' });
    await createRecord(site, db.id, {
        title: 'Build installer',
        fields: { status: 'In progress', priority: 1 },
    });
    await createRecord(site, db.id, {
        title: 'Publish release notes',
        fields: { status: 'Done', priority: 2 },
    });

    const activeView = await createView(site, db.id, {
        name: 'Active Only',
        layout: 'table',
        visibility: 'shared',
        filters: [{ field: 'status', op: 'neq', value: 'Done' }],
    });
    const doneView = await createView(site, db.id, {
        name: 'Completed Only',
        layout: 'list',
        visibility: 'shared',
        filters: [{ field: 'status', op: 'eq', value: 'Done' }],
    });

    const hubId = await site.createPage(
        'Release Hub',
        [
            '<!-- wp:heading --><h2>Open work</h2><!-- /wp:heading -->',
            `<!-- wp:wp-mem/database {"databaseId":${db.id},"viewId":"${activeView.id}"} /-->`,
            '<!-- wp:heading --><h2>Shipped work</h2><!-- /wp:heading -->',
            `<!-- wp:wp-mem/database {"databaseId":${db.id},"viewId":"${doneView.id}"} /-->`,
        ].join('\n')
    );

    await site.open(page, `read/${hubId}`);
    const embeds = page.locator('.wm-embedded');
    await expect(embeds).toHaveCount(2);

    const openEmbed = embeds.nth(0);
    const doneEmbed = embeds.nth(1);

    await expect(openEmbed.getByLabel('Saved view', { exact: true })).toHaveValue(activeView.id);
    await expect(openEmbed).toContainText('Build installer');
    await expect(openEmbed).not.toContainText('Publish release notes');

    await expect(doneEmbed.getByLabel('Saved view', { exact: true })).toHaveValue(doneView.id);
    await expect(doneEmbed.locator('.dataviews-view-list')).toBeVisible();
    await expect(doneEmbed).toContainText('Publish release notes');
    await expect(doneEmbed).not.toContainText('Build installer');

    // Updating a record in the first linked view propagates live to the second linked view.
    await openEmbed.getByRole('button', { name: 'Edit Status for Build installer' }).click();
    const popover = page.locator('.wm-property');
    await popover.getByLabel('Status', { exact: true }).selectOption('Done');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();

    await expect(openEmbed).not.toContainText('Build installer');
    await expect(doneEmbed).toContainText('Build installer');
    await expect(doneEmbed).toContainText('Publish release notes');
});

test('#44 picks a linked saved view in Gutenberg and enforces viewer permissions on linked records', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Team Backlog' });
    await createRecord(site, db.id, {
        title: 'Fix login crash',
        fields: { status: 'Review', notes: 'High severity' },
    });
    await createRecord(site, db.id, {
        title: 'Refactor CSS tokens',
        fields: { status: 'To do', notes: 'Cleanup' },
    });
    const reviewView = await createView(site, db.id, {
        name: 'Ready for Review',
        layout: 'table',
        visibility: 'shared',
        filters: [{ field: 'status', op: 'eq', value: 'Review' }],
    });

    const syncPageId = await site.createPage(
        'Weekly Sync',
        '<!-- wp:paragraph --><p>Items awaiting review this week:</p><!-- /wp:paragraph -->'
    );

    const canvas = await site.editor(page, syncPageId);
    await insertWorkspaceDatabaseBlock(page, canvas, {
        dbTitle: 'Team Backlog',
        viewLabel: 'Ready for Review',
    });
    await saveEditor(page);

    await site.open(page, `read/${syncPageId}`);
    const embed = page.locator('.wm-embedded');
    await expect(embed.getByLabel('Saved view', { exact: true })).toHaveValue(reviewView.id);
    await expect(embed).toContainText('Fix login crash');
    await expect(embed).not.toContainText('Refactor CSS tokens');

    // A subscriber sees the linked view read-only without record creation or inline editing controls.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${syncPageId}`);
    const readerEmbed = readerPage.locator('.wm-embedded');
    await expect(readerEmbed).toContainText('Fix login crash');
    await expect(readerEmbed).not.toContainText('Refactor CSS tokens');
    await expect(readerEmbed.getByRole('button', { name: 'New record' })).toHaveCount(0);
    await expect(readerEmbed.getByRole('button', { name: 'Edit Status for Fix login crash' })).toHaveCount(0);
});

test('#44 shows an unavailable state when a linked saved view is deleted while two pages are open and lets an editor replace it without dropping filters', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Work Tracker' });
    await createRecord(site, db.id, { title: 'Active Item', fields: { status: 'In progress' } });
    await createRecord(site, db.id, { title: 'Shipped Item', fields: { status: 'Done' } });

    const activeView = await createView(site, db.id, {
        name: 'Active Only',
        layout: 'table',
        visibility: 'shared',
        filters: [{ field: 'status', op: 'neq', value: 'Done' }],
    });
    const doneView = await createView(site, db.id, {
        name: 'Completed Only',
        layout: 'table',
        visibility: 'shared',
        filters: [{ field: 'status', op: 'eq', value: 'Done' }],
    });

    const pageOneId = await site.createPage(
        'Active Brief',
        `<!-- wp:paragraph --><p>Page one intro.</p><!-- /wp:paragraph -->\n<!-- wp:wp-mem/database {"databaseId":${db.id},"viewId":"${activeView.id}"} /-->`
    );
    const pageTwoId = await site.createPage(
        'Completed Brief',
        `<!-- wp:paragraph --><p>Page two intro.</p><!-- /wp:paragraph -->\n<!-- wp:wp-mem/database {"databaseId":${db.id},"viewId":"${doneView.id}"} /-->`
    );
    const repeated = `<!-- wp:wp-mem/database {"databaseId":${db.id},"viewId":"${activeView.id}","layout":"list","perPage":3} /-->`;
    const agentPageId = await site.createPage('Agent brief', repeated + '\n' + repeated);

    const pageTwo = await page.context().newPage();
    await site.open(page, `read/${pageOneId}`);
    await site.open(pageTwo, `read/${pageTwoId}`);

    await expect(page.locator('.wm-embedded')).toContainText('Active Item');
    await expect(page.locator('.wm-embedded')).not.toContainText('Shipped Item');
    await expect(pageTwo.locator('.wm-embedded')).toContainText('Shipped Item');
    await expect(pageTwo.locator('.wm-embedded')).not.toContainText('Active Item');

    // Delete the view referenced by Page 1 at the source while both pages are open.
    await site.api('DELETE', `/wp-mem/v1/databases/${db.id}/views/${activeView.id}`);

    // Reopening Page 1 must NOT silently fall back to the unfiltered table or leak excluded rows.
    await page.reload();
    const unavailable = page.locator('.wm-embedded-unavailable');
    await expect(unavailable).toBeVisible();
    await expect(unavailable).toContainText(/unavailable/i);
    await expect(page.locator('#wm-content')).not.toContainText('Shipped Item');
    await expect(page.locator('#wm-content')).not.toContainText('Active Item');
    await expect(page.locator('.wm-doc-body')).toContainText('Page one intro.');

    // Page 2's remaining linked embed stays intact with its own filter.
    await pageTwo.reload();
    await expect(pageTwo.locator('.wm-embedded')).toContainText('Shipped Item');
    await expect(pageTwo.locator('.wm-embedded')).not.toContainText('Active Item');
    await pageTwo.close();

    // A read-only subscriber sees the unavailable state with zero rows and no replacement selector.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${pageOneId}`);
    await expect(readerPage.locator('.wm-embedded-unavailable')).toBeVisible();
    await expect(readerPage.locator('#wm-content')).not.toContainText('Shipped Item');
    await expect(readerPage.locator('#wm-content')).not.toContainText('Active Item');
    await expect(readerPage.getByLabel('Replacement saved view', { exact: true })).toHaveCount(0);
    await expect(readerPage.getByRole('button', { name: 'Update linked view', exact: true })).toHaveCount(0);

    // Authorized editor selects and saves Completed Only as the replacement view; surrounding copy stays intact.
    await unavailable.getByLabel('Replacement saved view', { exact: true }).selectOption(doneView.id);
    await unavailable.getByRole('button', { name: 'Update linked view', exact: true }).click();
    await expect(page.locator('.wm-embedded-unavailable')).toHaveCount(0);
    await expect(page.locator('.wm-embedded')).toContainText('Shipped Item');
    await expect(page.locator('.wm-embedded')).not.toContainText('Active Item');

    await page.reload();
    await expect(page.locator('.wm-doc-body')).toContainText('Page one intro.');
    await expect(page.locator('.wm-embedded')).toContainText('Shipped Item');
    await expect(page.locator('.wm-embedded')).not.toContainText('Active Item');

    // The agent uses document order, even when two blocks point at the same deleted view.
    const result = await site.post('/wp-abilities/v1/abilities/wp-mem/embed-database/run', {
        input: { pageId: agentPageId, databaseId: db.id, replaceEmbedIndex: 1, viewId: doneView.id },
    });
    expect(result.embed).toMatchObject({ embedIndex: 1, viewId: doneView.id, layout: 'list', perPage: 3 });
    await site.open(page, `read/${agentPageId}`);
    await expect(page.locator('.wm-embedded-unavailable')).toHaveCount(1);
    await expect(page.locator('.wm-doc-body')).toContainText('Shipped Item');
    await expect(page.locator('.wm-doc-body')).not.toContainText('Active Item');
});

// #45 — View records in an editable table

test('#45 renders records in a DataViews table and persists inline cell edits across columns', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Customer Issues' });
    await createRecord(site, db.id, {
        title: 'Login timeout',
        fields: { status: 'To do', priority: 1, notes: 'Repro needed' },
    });
    await createRecord(site, db.id, {
        title: 'Export typo',
        fields: { status: 'In progress', priority: 2, notes: 'Header label' },
    });

    await site.open(page, `database/${db.id}`);
    const table = page.locator('table.dataviews-view-table');
    await expect(table).toBeVisible();
    for (const heading of ['Title', 'Status', 'Due date', 'Owner', 'Priority', 'Tags', 'Notes']) {
        await expect(table.locator('thead')).toContainText(heading);
    }

    // Inline-edit Status, Priority, and Notes cells on Login timeout.
    await page.getByRole('button', { name: 'Edit Status for Login timeout' }).click();
    let popover = page.locator('.wm-property');
    await popover.getByLabel('Status', { exact: true }).selectOption('Review');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Status for Login timeout' })).toHaveText('Review');

    await page.getByRole('button', { name: 'Edit Priority for Login timeout' }).click();
    popover = page.locator('.wm-property');
    await popover.getByLabel('Priority', { exact: true }).fill('9');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Priority for Login timeout' })).toHaveText('9');

    await page.getByRole('button', { name: 'Edit Notes for Login timeout' }).click();
    popover = page.locator('.wm-property');
    await popover.getByLabel('Notes', { exact: true }).fill('Verified on staging');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Notes for Login timeout' })).toHaveText('Verified on staging');

    const loginRow = page.locator('.dataviews-view-table__row', { hasText: 'Login timeout' });
    const typoRow = page.locator('.dataviews-view-table__row', { hasText: 'Export typo' });
    await expect(loginRow).toContainText('Review');
    await expect(loginRow).toContainText('9');
    await expect(loginRow).toContainText('Verified on staging');
    await expect(typoRow).toContainText('In progress');
    await expect(typoRow).toContainText('2');
    await expect(typoRow).toContainText('Header label');

    await page.reload();
    const reloadedRow = page.locator('.dataviews-view-table__row', { hasText: 'Login timeout' });
    await expect(reloadedRow).toContainText('Review');
    await expect(reloadedRow).toContainText('9');
    await expect(reloadedRow).toContainText('Verified on staging');
});

test('#45 cancels inline table edits cleanly, supports row actions, and renders read-only cells for readers', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Infra Migrations' });
    await createRecord(site, db.id, {
        title: 'Migrate storage',
        fields: { status: 'To do', notes: 'Initial plan' },
    });

    await site.open(page, `database/${db.id}`);

    // Canceling an inline edit leaves the cell unchanged.
    await page.getByRole('button', { name: 'Edit Notes for Migrate storage' }).click();
    const popover = page.locator('.wm-property');
    await popover.getByLabel('Notes', { exact: true }).fill('Discarded scratch note');
    await popover.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Notes for Migrate storage' })).toHaveText('Initial plan');

    // Edit properties through the DataViews table row Actions menu.
    const row = page.locator('.dataviews-view-table__row', { hasText: 'Migrate storage' });
    await row.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'Edit properties' }).click();

    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    await dialog.getByLabel('Title', { exact: true }).fill('Migrate object storage');
    await dialog.getByLabel('Status', { exact: true }).selectOption('In progress');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(dialog).toBeHidden();

    const updatedRow = page.locator('.dataviews-view-table__row', { hasText: 'Migrate object storage' });
    await expect(updatedRow).toContainText('In progress');

    // A read-only subscriber sees table values without inline edit buttons.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `database/${db.id}`);
    const readerRow = readerPage.locator('.dataviews-view-table__row', { hasText: 'Migrate object storage' });
    await expect(readerRow).toContainText('In progress');
    await expect(readerRow).toContainText('Initial plan');
    await expect(readerRow.getByRole('button', { name: /Edit Status for/i })).toHaveCount(0);
    await expect(readerRow.getByRole('button', { name: /Edit Notes for/i })).toHaveCount(0);
});

function createRequestBarrier() {
    let markReached;
    let releaseGate;
    let released = false;
    const reached = new Promise((resolve) => {
        markReached = resolve;
    });
    const gate = new Promise((resolve) => {
        releaseGate = resolve;
    });
    return {
        reached,
        release() {
            if (released) return;
            released = true;
            releaseGate();
        },
        async hold(req) {
            markReached(req);
            await gate;
        },
    };
}

test('#45 clears numeric cells explicitly, commits on Enter, preserves Escape, and keeps consecutive edits intact under delayed responses', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Triage Grid' });
    const alpha = await createRecord(site, db.id, {
        title: 'Alpha ticket',
        fields: { status: 'To do', priority: 5, notes: 'Initial note' },
    });
    const beta = await createRecord(site, db.id, {
        title: 'Beta ticket',
        fields: { status: 'To do', priority: 2, notes: 'Second row' },
    });

    await site.open(page, `database/${db.id}`);
    await expect(page.getByRole('button', { name: 'Edit Priority for Alpha ticket' })).toHaveText('5');

    // Clear Priority 5 and confirm the PATCH explicitly sends null and persists across reload.
    const isPatch = (req) =>
        req.method() === 'PATCH' || (req.headers()['x-http-method-override'] || '').toUpperCase() === 'PATCH';
    const isRecordPatch = (req, recordId) =>
        isPatch(req) && decodeURIComponent(req.url()).includes(`/records/${recordId}`);
    const databaseGetPattern = new RegExp(`/wp-mem/v1/databases/${db.id}(?:$|[?&])`);
    const isDatabaseGet = (req) => req.method() === 'GET' && databaseGetPattern.test(decodeURIComponent(req.url()));
    const databaseRoute = new RegExp(
        `(?:/|%2F)wp-mem(?:/|%2F)v1(?:/|%2F)databases(?:/|%2F)${db.id}(?:$|[/?&#]|%2F)`,
        'i'
    );

    await page.getByRole('button', { name: 'Edit Priority for Alpha ticket' }).click();
    let popover = page.locator('.wm-property');
    const clearRequest = page.waitForResponse((res) => isRecordPatch(res.request(), alpha.id));
    const priorityInput = popover.getByLabel('Priority', { exact: true });
    await priorityInput.fill('');
    await priorityInput.press('Enter');
    const clearResponse = await clearRequest;
    expect(clearResponse.status()).toBe(200);
    expect(clearResponse.request().postDataJSON().fields).toEqual({ priority: null });
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Priority for Alpha ticket' })).toHaveText('—');

    // Preserve literal line breaks in exported text, with Enter to save and Escape to cancel.
    await page.getByRole('button', { name: 'Edit Notes for Alpha ticket' }).click();
    popover = page.locator('.wm-property');
    const notesInput = popover.getByLabel('Notes', { exact: true });
    await notesInput.fill('Committed via Enter');
    await notesInput.press('Shift+Enter');
    await notesInput.pressSequentially('Second line');
    await expect(notesInput).toHaveValue('Committed via Enter\nSecond line');
    const priorRefresh = page.waitForResponse(async (res) => {
        if (!isDatabaseGet(res.request()) || res.status() !== 200) return false;
        const body = await res.json();
        const row = body.records?.find((item) => Number(item.id) === Number(alpha.id));
        return row?.fields?.notes === 'Committed via Enter\nSecond line';
    });
    await notesInput.press('Enter');
    await expect(popover).toBeHidden();
    const saved = await site.api('GET', `/wp-mem/v1/databases/${db.id}/records/${alpha.id}`);
    expect(saved.record.fields.notes).toBe('Committed via Enter\nSecond line');
    await expect(page.getByRole('button', { name: 'Edit Notes for Alpha ticket' })).toHaveText('Committed via Enter Second line');

    await page.getByRole('button', { name: 'Edit Notes for Alpha ticket' }).click();
    popover = page.locator('.wm-property');
    await popover.getByLabel('Notes', { exact: true }).fill('Discarded via Escape');
    await page.keyboard.press('Escape');
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Notes for Alpha ticket' })).toHaveText('Committed via Enter Second line');
    await priorRefresh;

    // Hold specific database requests with explicit deferred barriers and drain all handlers before reload.
    const barriers = [];
    const activeHandlers = new Set();
    let disarmed = false;
    let drained = false;
    const holdOnce = (predicate) => {
        const barrier = createRequestBarrier();
        barriers.push({ predicate, barrier, matched: false });
        return barrier;
    };
    const handler = async (route) => {
        const pending = (async () => {
            const req = route.request();
            const entry = !disarmed
                ? barriers.find((item) => !item.matched && item.predicate(req))
                : null;
            if (entry) {
                entry.matched = true;
                await entry.barrier.hold(req);
            }
            await route.continue();
        })();
        activeHandlers.add(pending);
        try {
            await pending;
        } finally {
            activeHandlers.delete(pending);
        }
    };
    const drainAndUnroute = async () => {
        if (drained) return;
        drained = true;
        disarmed = true;
        for (const item of barriers) {
            item.barrier.release();
        }
        if (!page.isClosed()) {
            await page.unrouteAll({ behavior: 'wait' });
        }
        await Promise.all([...activeHandlers]);
    };

    await page.route(databaseRoute, handler);
    try {
        // Hold Save 1 (Status -> Review) on Alpha ticket while opening and drafting Notes on the SAME row.
        const statusPopover = page.locator('.wm-property').filter({ has: page.getByLabel('Status', { exact: true }) });
        const notesPopover = page.locator('.wm-property').filter({ has: page.getByLabel('Notes', { exact: true }) });
        const patch1Barrier = holdOnce(
            (req) => isRecordPatch(req, alpha.id) && req.postDataJSON()?.fields?.status === 'Review'
        );
        await page.getByRole('button', { name: 'Edit Status for Alpha ticket' }).click();
        await statusPopover.getByLabel('Status', { exact: true }).selectOption('Review');
        const patch1Done = page.waitForResponse(
            (res) => isRecordPatch(res.request(), alpha.id) && res.request().postDataJSON()?.fields?.status === 'Review'
        );
        await statusPopover.getByRole('button', { name: 'Save', exact: true }).click();
        await patch1Barrier.reached;

        // Open Notes on the SAME row and type a draft strictly while Save 1 is still in flight.
        await page.getByRole('button', { name: 'Edit Notes for Alpha ticket' }).click();
        const draftInput = notesPopover.getByLabel('Notes', { exact: true });
        await draftInput.fill('Chained same-row');
        await expect(draftInput).toBeFocused();

        // Arm the delayed GET refresh barrier before releasing Save 1 so both updates are observed deterministically.
        const refresh1Barrier = holdOnce((req) => isDatabaseGet(req));
        const refresh1Done = page.waitForResponse((res) => isDatabaseGet(res.request()));
        patch1Barrier.release();
        expect((await patch1Done).status()).toBe(200);

        // Verify the open Notes DataForm editor stayed mounted and focused across Save 1 and its GET refresh.
        await expect(statusPopover).toBeHidden();
        await expect(notesPopover).toBeVisible();
        await expect(draftInput).toHaveValue('Chained same-row');
        await expect(draftInput).toBeFocused();
        await expect(page.getByRole('button', { name: 'Edit Status for Alpha ticket' })).toHaveText('Review');

        await refresh1Barrier.reached;
        await expect(notesPopover).toBeVisible();
        await expect(draftInput).toHaveValue('Chained same-row');
        await expect(draftInput).toBeFocused();
        refresh1Barrier.release();
        const refresh1Response = await refresh1Done;
        expect(refresh1Response.status()).toBe(200);
        const refresh1Body = await refresh1Response.json();
        expect(refresh1Body.records?.find((item) => Number(item.id) === Number(alpha.id))?.fields?.status).toBe(
            'Review'
        );
        await expect(notesPopover).toBeVisible();
        await expect(draftInput).toBeFocused();
        // Continue typing and commit via keyboard without re-focusing, proving the textarea never remounted on refresh.
        await page.keyboard.type(' note');
        await expect(draftInput).toHaveValue('Chained same-row note');

        // Hold Save 2 (Notes) in flight and immediately queue Save 3 (Status -> In progress) on the SAME row
        // from the prior revision; the client must serialize and chain the new server revision without a 409.
        const patch2Barrier = holdOnce(
            (req) => isRecordPatch(req, alpha.id) && req.postDataJSON()?.fields?.notes === 'Chained same-row note'
        );
        const patch2Done = page.waitForResponse(
            (res) =>
                isRecordPatch(res.request(), alpha.id) &&
                res.request().postDataJSON()?.fields?.notes === 'Chained same-row note'
        );
        await page.keyboard.press('Enter');
        await patch2Barrier.reached;

        await page.getByRole('button', { name: 'Edit Status for Alpha ticket' }).click();
        await statusPopover.getByLabel('Status', { exact: true }).selectOption('In progress');
        const statusSave = statusPopover.getByRole('button', { name: 'Save', exact: true });
        const patch3Done = page.waitForResponse(
            (res) =>
                isRecordPatch(res.request(), alpha.id) &&
                res.request().postDataJSON()?.fields?.status === 'In progress'
        );
        await statusSave.click();
        await expect(statusSave).toBeDisabled();

        patch2Barrier.release();
        const patch2Response = await patch2Done;
        expect(patch2Response.status()).toBe(200);
        const patch2Body = await patch2Response.json();
        const patch3Response = await patch3Done;
        expect(patch3Response.status()).toBe(200);
        expect(patch3Response.request().postDataJSON().revision).toBe(patch2Body.record.revision);
        await expect(notesPopover).toBeHidden();
        await expect(statusPopover).toBeHidden();

        // Also edit a second row (Beta ticket) immediately while debounced refreshes may be in flight.
        await page.getByRole('button', { name: 'Edit Priority for Beta ticket' }).click();
        popover = page.locator('.wm-property');
        const betaPatchDone = page.waitForResponse((res) => isRecordPatch(res.request(), beta.id));
        const betaPriority = popover.getByLabel('Priority', { exact: true });
        await betaPriority.fill('8');
        await betaPriority.press('Enter');
        const betaPatchResponse = await betaPatchDone;
        expect(betaPatchResponse.status()).toBe(200);
        expect(Number(betaPatchResponse.request().postDataJSON().fields.priority)).toBe(8);
        await expect(popover).toBeHidden();
    } finally {
        await drainAndUnroute();
    }

    // Reload and verify every saved edit (including explicit numeric clear) persisted.
    await page.reload();
    await expect(page.getByRole('button', { name: 'Edit Status for Alpha ticket' })).toHaveText('In progress');
    await expect(page.getByRole('button', { name: 'Edit Priority for Alpha ticket' })).toHaveText('—');
    await expect(page.getByRole('button', { name: 'Edit Notes for Alpha ticket' })).toHaveText('Chained same-row note');
    await expect(page.getByRole('button', { name: 'Edit Priority for Beta ticket' })).toHaveText('8');

    // A genuine concurrent edit on the server must still produce a 409 conflict instead of overwriting silently.
    const latest = (await site.api('GET', `/wp-mem/v1/databases/${db.id}/records/${alpha.id}`)).record;
    await site.api('PATCH', `/wp-mem/v1/databases/${db.id}/records/${alpha.id}`, {
        revision: latest.revision,
        fields: { notes: 'Updated by another editor' },
    });
    await page.getByRole('button', { name: 'Edit Notes for Alpha ticket' }).click();
    popover = page.locator('.wm-property');
    await popover.getByLabel('Notes', { exact: true }).fill('Stale browser edit');
    const conflictDone = page.waitForResponse(
        (res) =>
            isRecordPatch(res.request(), alpha.id) &&
            res.request().postDataJSON()?.fields?.notes === 'Stale browser edit'
    );
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    expect((await conflictDone).status()).toBe(409);
    await expect(popover.locator('.components-notice.is-error')).toContainText(/updated by someone else/i);
    await popover.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Edit Notes for Alpha ticket' })).toHaveText(
        'Updated by another editor'
    );
});

// #46 — Compact list of records

test('#46 displays records in a compact DataViews list with configured summary fields and page navigation', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Reading Queue' });
    const rfc = await createRecord(site, db.id, {
        title: 'Architecture RFC',
        fields: { status: 'In progress', due_date: '2026-07-10', owner: 1, notes: 'Hidden detailed notes' },
    });
    await createRecord(site, db.id, {
        title: 'Security Audit',
        fields: { status: 'Review', due_date: '2026-07-14', owner: 2, notes: 'Second hidden note' },
    });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_list');

    const list = page.locator('.dataviews-view-list');
    await expect(list).toBeVisible();
    await expect(page.locator('table.dataviews-view-table')).toHaveCount(0);

    // Compact list displays configured summary fields (status, due_date, owner) without inline edit buttons or hidden fields.
    await expect(list).toContainText('Architecture RFC');
    await expect(list).toContainText('In progress');
    await expect(list).toContainText('2026-07-10');
    await expect(list).toContainText('admin');
    await expect(list).toContainText('Security Audit');
    await expect(list).toContainText('Review');
    await expect(list).not.toContainText('Hidden detailed notes');
    await expect(list.getByRole('button', { name: /Edit Status for/i })).toHaveCount(0);

    // Clicking a record title opens its full page.
    await list
        .locator('.dataviews-view-list__title-field')
        .getByRole('button', { name: 'Architecture RFC', exact: true })
        .click();
    await expect(page).toHaveURL(new RegExp(`#/read/${rfc.id}$`));
    await expect(page.getByRole('heading', { name: 'Architecture RFC', level: 1 })).toBeVisible();
});

test('#46 searches within the compact list and updates a record through list item actions', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Release Notes' });
    await createRecord(site, db.id, { title: 'Alpha checklist', fields: { status: 'To do' } });
    await createRecord(site, db.id, { title: 'Beta rollout', fields: { status: 'In progress' } });
    await createRecord(site, db.id, { title: 'Gamma retro', fields: { status: 'Review' } });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_list');

    const list = page.locator('.dataviews-view-list');
    await expect(list).toContainText('Alpha checklist');
    await expect(list).toContainText('Beta rollout');
    await expect(list).toContainText('Gamma retro');

    // Narrow the compact list with DataViews search.
    const searchInput = page.locator('#wm-content').getByRole('searchbox', { name: /Search/i });
    await searchInput.fill('Beta');
    await expect(list).toContainText('Beta rollout');
    await expect(list).not.toContainText('Alpha checklist');
    await expect(list).not.toContainText('Gamma retro');

    // Clear search and edit Alpha checklist via the list item Actions menu.
    await searchInput.fill('');
    await expect(list).toContainText('Alpha checklist');

    const alphaRow = list.locator('[role="row"]', { hasText: 'Alpha checklist' });
    await alphaRow.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'Edit properties' }).click();

    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    await dialog.getByLabel('Status', { exact: true }).selectOption('Done');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(dialog).toBeHidden();

    await expect(list.locator('[role="row"]', { hasText: 'Alpha checklist' })).toContainText('Done');

    await page.reload();
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_list');
    await expect(page.locator('.dataviews-view-list [role="row"]', { hasText: 'Alpha checklist' })).toContainText(
        'Done'
    );
});

// #47 — Kanban board grouped by status

test('#47 groups records into status lanes and moves cards by drag-and-drop and lane selector', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Feature Board' });
    await createRecord(site, db.id, { title: 'Wireframes', fields: { status: 'To do' } });
    await createRecord(site, db.id, { title: 'API schema', fields: { status: 'In progress' } });
    await createRecord(site, db.id, { title: 'Legacy item', fields: { status: '' } });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_board');

    await expect(page.locator('.wm-board')).toBeVisible();
    const todoLane = page.getByRole('region', { name: 'To do', exact: true });
    const progressLane = page.getByRole('region', { name: 'In progress', exact: true });
    const reviewLane = page.getByRole('region', { name: 'Review', exact: true });
    const doneLane = page.getByRole('region', { name: 'Done', exact: true });
    const unassignedLane = page.getByRole('region', { name: 'Unassigned', exact: true });

    await expect(todoLane.getByRole('heading', { level: 2 })).toHaveText('To do (1)');
    await expect(todoLane).toContainText('Wireframes');
    await expect(progressLane.getByRole('heading', { level: 2 })).toHaveText('In progress (1)');
    await expect(progressLane).toContainText('API schema');
    await expect(reviewLane.getByRole('heading', { level: 2 })).toHaveText('Review (0)');
    await expect(doneLane.getByRole('heading', { level: 2 })).toHaveText('Done (0)');
    await expect(unassignedLane.getByRole('heading', { level: 2 })).toHaveText('Unassigned (1)');
    await expect(unassignedLane).toContainText('Legacy item');

    // Drag Wireframes from To do to Review (grab card edge away from the Move select).
    const wireframesCard = todoLane.locator('[draggable="true"]', { hasText: 'Wireframes' });
    await wireframesCard.dragTo(reviewLane, { sourcePosition: { x: 10, y: 10 } });
    await expect(todoLane.getByRole('heading', { level: 2 })).toHaveText('To do (0)');
    await expect(reviewLane.getByRole('heading', { level: 2 })).toHaveText('Review (1)');
    await expect(reviewLane).toContainText('Wireframes');

    // Move API schema from In progress to Done via the accessible lane selector.
    await progressLane.getByLabel('Move API schema', { exact: true }).selectOption('Done');
    await expect(progressLane.getByRole('heading', { level: 2 })).toHaveText('In progress (0)');
    await expect(doneLane.getByRole('heading', { level: 2 })).toHaveText('Done (1)');
    await expect(doneLane).toContainText('API schema');

    // Verify both lane moves persist after reload.
    await page.reload();
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_board');
    await expect(page.getByRole('region', { name: 'Review', exact: true })).toContainText('Wireframes');
    await expect(page.getByRole('region', { name: 'Done', exact: true })).toContainText('API schema');
});

test('#47 creates a record directly inside a status lane and hides board mutation controls from readers', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Support Queue' });
    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_board');

    const progressLane = page.getByRole('region', { name: 'In progress', exact: true });
    await expect(progressLane.getByRole('heading', { level: 2 })).toHaveText('In progress (0)');

    await progressLane.getByRole('button', { name: 'New record for In progress' }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Status', { exact: true })).toHaveValue('In progress');
    await dialog.getByLabel('Title', { exact: true }).fill('Investigate webhook retries');
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(dialog).toBeHidden();

    await expect(progressLane.getByRole('heading', { level: 2 })).toHaveText('In progress (1)');
    await expect(progressLane).toContainText('Investigate webhook retries');

    // Reader sees the card in its lane without drag handles, lane selects, or lane add buttons.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `database/${db.id}`);
    await readerPage.getByLabel('Saved view', { exact: true }).selectOption('view_board');
    const readerLane = readerPage.getByRole('region', { name: 'In progress', exact: true });
    await expect(readerLane).toContainText('Investigate webhook retries');
    await expect(readerLane.getByLabel('Move Investigate webhook retries')).toHaveCount(0);
    await expect(readerLane.getByRole('button', { name: 'New record for In progress' })).toHaveCount(0);
    await expect(readerLane.locator('[draggable="true"]')).toHaveCount(0);
});

test('#47 moves cards to and from Unassigned by drag-and-drop and selector and blocks clearing a required status field', async ({ page, site }) => {
    const db = await createDatabase(site, { title: 'Board Unassigned Flow' });
    await createRecord(site, db.id, { title: 'Launch task', fields: { status: 'To do' } });
    await createRecord(site, db.id, { title: 'Polish task', fields: { status: 'In progress' } });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_board');

    const todoLane = page.getByRole('region', { name: 'To do', exact: true });
    const reviewLane = page.getByRole('region', { name: 'Review', exact: true });
    const doneLane = page.getByRole('region', { name: 'Done', exact: true });
    const unassignedLane = page.getByRole('region', { name: 'Unassigned', exact: true });

    await expect(unassignedLane.getByRole('heading', { level: 2 })).toHaveText('Unassigned (0)');

    // Drag assigned card -> Unassigned lane.
    await todoLane
        .locator('[draggable="true"]', { hasText: 'Launch task' })
        .dragTo(unassignedLane, { sourcePosition: { x: 10, y: 10 } });
    await expect(todoLane.getByRole('heading', { level: 2 })).toHaveText('To do (0)');
    await expect(unassignedLane.getByRole('heading', { level: 2 })).toHaveText('Unassigned (1)');
    await expect(unassignedLane).toContainText('Launch task');

    // Drag Unassigned -> Review lane.
    await unassignedLane
        .locator('[draggable="true"]', { hasText: 'Launch task' })
        .dragTo(reviewLane, { sourcePosition: { x: 10, y: 10 } });
    await expect(unassignedLane.getByRole('heading', { level: 2 })).toHaveText('Unassigned (0)');
    await expect(reviewLane.getByRole('heading', { level: 2 })).toHaveText('Review (1)');

    // Use the Move selector in both directions: In progress -> None (Unassigned), verify table & board, then -> Done.
    await page.getByLabel('Move Polish task', { exact: true }).selectOption('');
    await expect(unassignedLane.getByRole('heading', { level: 2 })).toHaveText('Unassigned (1)');
    await expect(unassignedLane).toContainText('Polish task');

    await page.getByLabel('Saved view', { exact: true }).selectOption('view_table');
    await expect(page.getByRole('button', { name: 'Edit Status for Polish task' })).toHaveText('—');
    await expect(page.getByRole('button', { name: 'Edit Status for Launch task' })).toHaveText('Review');

    await page.reload();
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_board');
    await expect(page.getByRole('region', { name: 'Unassigned', exact: true })).toContainText('Polish task');
    await page.getByLabel('Move Polish task', { exact: true }).selectOption('Done');
    await expect(doneLane.getByRole('heading', { level: 2 })).toHaveText('Done (1)');
    await expect(doneLane).toContainText('Polish task');

    // Required status field gives a clear reason when dropping into Unassigned and omits None from Move.
    const strictDb = await createDatabase(site, {
        title: 'Strict Board',
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['Open', 'Closed'], default: 'Open' },
        ],
    });
    await createRecord(site, strictDb.id, { title: 'Legacy blank item', fields: { status: '' } });
    await createRecord(site, strictDb.id, { title: 'Mandatory item', fields: { status: 'Open' } });
    await site.api('PATCH', `/wp-mem/v1/databases/${strictDb.id}`, {
        schemaVersion: strictDb.schemaVersion,
        fields: [
            {
                id: 'status',
                name: 'Status',
                type: 'status',
                options: ['Open', 'Closed'],
                default: 'Open',
                required: true,
            },
        ],
    });

    await site.open(page, `database/${strictDb.id}/view_board`);
    const openLane = page.getByRole('region', { name: 'Open', exact: true });
    const strictUnassigned = page.getByRole('region', { name: 'Unassigned', exact: true });
    await expect(openLane).toContainText('Mandatory item');
    await expect(strictUnassigned).toContainText('Legacy blank item');
    await expect(openLane.getByLabel('Move Mandatory item', { exact: true }).locator('option[value=""]')).toHaveCount(0);

    await openLane
        .locator('[draggable="true"]', { hasText: 'Mandatory item' })
        .dragTo(strictUnassigned, { sourcePosition: { x: 10, y: 10 } });
    await expect(page.locator('.wm-notifications')).toContainText(/required/i);
    await expect(openLane).toContainText('Mandatory item');
    await expect(strictUnassigned).not.toContainText('Mandatory item');
});

// #48 — Plot dated records on a calendar

test('#48 plots dated records on month grid days, separates undated records, and navigates months and date fields', async ({ page, site }) => {
    await page.clock.setFixedTime(new Date('2026-12-05T12:00:00Z'));
    const currentMidIso = '2026-12-15';
    const currentAltIso = '2026-12-18';
    const nextMonthIso = '2027-01-10';

    const db = await createDatabase(site, {
        title: 'Editorial Calendar',
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['Draft', 'Published'], default: 'Draft' },
            { id: 'due_date', name: 'Due date', type: 'date', default: '' },
            { id: 'publish_date', name: 'Publish date', type: 'date', default: '' },
        ],
    });
    await createRecord(site, db.id, {
        title: 'Mid-month feature',
        fields: { due_date: currentMidIso, publish_date: currentAltIso },
    });
    await createRecord(site, db.id, {
        title: 'Next month launch',
        fields: { due_date: nextMonthIso, publish_date: '' },
    });
    await createRecord(site, db.id, {
        title: 'Backlog pitch',
        fields: { due_date: '', publish_date: '' },
    });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_calendar');

    const calendar = page.locator('.wm-calendar');
    await expect(calendar).toBeVisible();

    const midCell = calendar.locator('> div', { has: page.locator(`time[datetime="${currentMidIso}"]`) });
    const altCell = calendar.locator('> div', { has: page.locator(`time[datetime="${currentAltIso}"]`) });
    await expect(midCell).toContainText('Mid-month feature');
    await expect(calendar).not.toContainText('Next month launch');

    // Undated records remain listed outside the dated grid.
    await expect(page.locator('#wm-content')).toContainText('Undated records (1)');
    await expect(page.locator('.components-panel__body', { hasText: 'Undated records' })).toContainText(
        'Backlog pitch'
    );

    // Switch to the second date field (Publish date) and confirm the record moves to its publish date.
    await page.getByLabel('Date field', { exact: true }).selectOption('publish_date');
    await expect(altCell).toContainText('Mid-month feature');
    await expect(midCell).not.toContainText('Mid-month feature');

    // Switch back to Due date and step to next month to inspect Next month launch.
    await page.getByLabel('Date field', { exact: true }).selectOption('due_date');
    await expect(midCell).toContainText('Mid-month feature');

    await page.getByRole('button', { name: 'Next month' }).click();
    const nextCell = calendar.locator('> div', { has: page.locator(`time[datetime="${nextMonthIso}"]`) });
    await expect(nextCell).toContainText('Next month launch');

    // Jump back to Today and confirm the current month returns.
    await page.getByRole('button', { name: 'Today', exact: true }).click();
    await expect(calendar.locator('> div', { has: page.locator(`time[datetime="${currentMidIso}"]`) })).toContainText(
        'Mid-month feature'
    );
});

test('#48 creates a dated record from a calendar day, reschedules by drag-and-drop, and dates an undated record', async ({ page, site }) => {
    await page.clock.setFixedTime(new Date('2026-12-05T12:00:00Z'));
    const day10Iso = '2026-12-10';
    const day20Iso = '2026-12-20';

    const db = await createDatabase(site, { title: 'Deadlines' });
    await createRecord(site, db.id, { title: 'Draft proposal', fields: { due_date: day10Iso } });
    await createRecord(site, db.id, { title: 'Unscheduled review', fields: { due_date: '' } });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_calendar');

    const calendar = page.locator('.wm-calendar');
    const day10Cell = calendar.locator('> div', { has: page.locator(`time[datetime="${day10Iso}"]`) });
    const day20Cell = calendar.locator('> div', { has: page.locator(`time[datetime="${day20Iso}"]`) });
    await expect(day10Cell).toContainText('Draft proposal');

    // Reschedule Draft proposal from day 10 to day 20 via drag-and-drop.
    await day10Cell.locator('[draggable="true"]', { hasText: 'Draft proposal' }).dragTo(day20Cell);
    await expect(day20Cell).toContainText('Draft proposal');
    await expect(day10Cell).not.toContainText('Draft proposal');

    // Create a new dated record directly on day 10.
    await day10Cell.getByRole('button', { name: `New record for ${day10Iso}` }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Title', { exact: true }).fill('Kickoff call');
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(day10Cell).toContainText('Kickoff call');

    // Assign a date to the undated record inline and verify it moves onto the calendar grid.
    const undatedPanel = page.locator('.components-panel__body', { hasText: 'Undated records' });
    await expect(undatedPanel).toContainText('Undated records (1)');
    await undatedPanel.getByRole('button', { name: 'Edit Due date for Unscheduled review' }).click();
    const popover = page.locator('.wm-property');
    await popover.locator('.dataviews-controls__date input[type="date"]').fill(day20Iso);
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();

    await expect(day20Cell).toContainText('Unscheduled review');
    await expect(undatedPanel).toContainText('Undated records (0)');

    // Reload and confirm all three calendar changes persisted.
    await page.reload();
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_calendar');
    await expect(calendar.locator('> div', { has: page.locator(`time[datetime="${day10Iso}"]`) })).toContainText(
        'Kickoff call'
    );
    const reloadedDay20 = calendar.locator('> div', { has: page.locator(`time[datetime="${day20Iso}"]`) });
    await expect(reloadedDay20).toContainText('Draft proposal');
    await expect(reloadedDay20).toContainText('Unscheduled review');
});

test('#48 retains non-current calendar month and originating narrow list view on return from an edited record and falls back if deleted', async ({ page, site }) => {
    await page.clock.setFixedTime(new Date('2026-12-05T12:00:00Z'));

    const db = await createDatabase(site, { title: 'Release Schedule' });
    const janRec = await createRecord(site, db.id, {
        title: 'January kickoff',
        fields: { status: 'To do', due_date: '2027-01-10' },
    });
    await createRecord(site, db.id, {
        title: 'December sync',
        fields: { status: 'In progress', due_date: '2026-12-15' },
    });

    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_calendar');
    await page.getByRole('button', { name: 'Next month' }).click();

    const calendar = page.locator('.wm-calendar');
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/view_calendar\\?month=2027-01$`));
    const jan10 = calendar.locator('> div', { has: page.locator('time[datetime="2027-01-10"]') });
    await expect(jan10).toContainText('January kickoff');

    // Open record from January 2027, reschedule it to 2027-01-22, and return via the parent database link.
    await jan10.getByRole('button', { name: 'January kickoff', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${janRec.id}$`));

    await page.getByRole('button', { name: 'Edit Due date for January kickoff' }).click();
    const popover = page.locator('.wm-property');
    await popover.locator('.dataviews-controls__date input[type="date"]').fill('2027-01-22');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: 'Edit Due date for January kickoff' })).toHaveText('2027-01-22');

    await page.locator('#wm-content').getByRole('button', { name: 'Release Schedule', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/view_calendar\\?month=2027-01$`));
    const jan22 = page.locator('.wm-calendar > div', { has: page.locator('time[datetime="2027-01-22"]') });
    await expect(jan22).toContainText('January kickoff');

    // Open again and return via browser Back; January 2027 stays active.
    await jan22.getByRole('button', { name: 'January kickoff', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/read/${janRec.id}$`));
    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/view_calendar\\?month=2027-01$`));
    await expect(page.locator('.wm-calendar > div', { has: page.locator('time[datetime="2027-01-22"]') })).toContainText(
        'January kickoff'
    );

    // If the originating saved view is deleted while on the record, the database link falls back to the default view.
    const customCal = await createView(site, db.id, {
        name: 'Q1 Calendar',
        layout: 'calendar',
        visibility: 'shared',
        dateField: 'due_date',
    });
    await site.open(page, `database/${db.id}/${customCal.id}?month=2027-01`);
    await page
        .locator('.wm-calendar > div', { has: page.locator('time[datetime="2027-01-22"]') })
        .getByRole('button', { name: 'January kickoff', exact: true })
        .click();
    await expect(page).toHaveURL(new RegExp(`#/read/${janRec.id}$`));
    await site.api('DELETE', `/wp-mem/v1/databases/${db.id}/views/${customCal.id}`);
    await page.reload();
    await page.locator('#wm-content').getByRole('button', { name: 'Release Schedule', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(page.locator('table.dataviews-view-table')).toContainText('January kickoff');

    // Returning from a record opened in a narrow compact list (#46) restores the compact list instead of default table.
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(new URL(`#/database/${db.id}/view_list`, page.url()).href);
    const list = page.locator('.dataviews-view-list');
    await expect(list).toBeVisible();
    await list
        .locator('.dataviews-view-list__title-field')
        .getByRole('button', { name: 'January kickoff', exact: true })
        .click();
    await expect(page).toHaveURL(new RegExp(`#/read/${janRec.id}$`));
    await page.locator('#wm-content').getByRole('button', { name: 'Release Schedule', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${db.id}/view_list$`));
    await expect(page.locator('.dataviews-view-list')).toBeVisible();
});

test('#40 creation dialogs send the chosen visibility and keep private rows out of shared views', async ({ site, page }) => {
    await site.open(page, 'home');
    const create = async (label, title, visibility, defaultChoice) => {
        const dialog = page.getByRole('dialog', { name: label });
        const isDatabase = label === 'Create database';
        await dialog.getByLabel(isDatabase ? 'Name' : 'Title', { exact: true }).fill(title);
        const picker = dialog.getByLabel('Visibility', { exact: true });
        await expect(picker).toHaveValue(defaultChoice);
        if (visibility !== defaultChoice) await picker.selectOption(visibility);
        const saved = page.waitForResponse(response => {
            const request = response.request();
            return request.method() === 'POST' && decodeURIComponent(response.url()).includes('/wp-mem/v1/databases')
                && request.postDataJSON().title === title;
        });
        await dialog.getByRole('button', { name: 'Create', exact: true }).click();
        const response = await saved;
        expect(response.request().postDataJSON().visibility).toBe(visibility);
        const item = (await response.json())[isDatabase ? 'database' : 'record'];
        expect(item.postStatus).toBe(visibility === 'workspace' ? 'publish' : 'private');
        await expect(dialog).toBeHidden();
        return item;
    };
    const newDatabase = async (title, visibility) => {
        await page.locator('#wm-sidebar [data-wm-action="new-database"]').click();
        const db = await create('Create database', title, visibility, 'workspace');
        await expect(page.getByRole('heading', { name: title, level: 1 })).toBeVisible();
        return db;
    };
    const newRecord = async (title, visibility, defaultChoice) => {
        await page.getByRole('button', { name: 'New record' }).click();
        await create('New record', title, visibility, defaultChoice);
        await expect(page.locator('#wm-content')).toContainText(title);
    };

    await newDatabase('Private desk', 'private');
    await newRecord('Private default', 'private', 'private');
    const team = await newDatabase('Team desk', 'workspace');
    await newRecord('Private reminder', 'private', 'workspace');
    await newRecord('Team reminder', 'workspace', 'workspace');

    const reader = await site.login('reader');
    await site.open(reader, 'database/' + team.id);
    await expect(reader.locator('#wm-content')).toContainText('Team reminder');
    await expect(reader.locator('#wm-content')).not.toContainText('Private reminder');
    await expect(reader.locator('#wm-sidebar')).not.toContainText('Private desk');
});

test('#42 page writers without publishing rights see and save drafts for databases and records', async ({ site }) => {
    await site.post('/wp/v2/users', {
        username: 'pagewriter', email: 'pagewriter@example.test',
        roles: ['page_writer'], password: process.env.WP_MEM_E2E_PASSWORD,
    });
    const writer = await site.login('pagewriter');
    await site.open(writer, 'home');
    await writer.locator('#wm-sidebar [data-wm-action="new-database"]').click();
    for (const [label, field, title] of [
        ['Create database', 'Name', 'Unpublished board'],
        ['New record', 'Title', 'Unpublished item'],
    ]) {
        const dialog = writer.getByRole('dialog', { name: label });
        await expect(dialog).toContainText('WordPress will save a draft');
        await expect(dialog.getByLabel('Visibility', { exact: true })).toHaveCount(0);
        await dialog.getByLabel(field, { exact: true }).fill(title);
        await dialog.getByRole('button', { name: 'Create', exact: true }).click();
        await expect(dialog).toBeHidden();
        await expect(writer.locator('#wm-content')).toContainText(title);
        if (field === 'Name') await writer.getByRole('button', { name: 'New record' }).click();
    }
    const id = writer.url().match(/#\/database\/(\d+)/)[1];
    const result = await site.api('GET', '/wp-mem/v1/databases/' + id);
    expect(result.database.postStatus).toBe('draft');
    expect(result.records.map(record => record.postStatus)).toEqual(['draft']);
});

test('#40 rejects overlapping record PATCHes with the same revision and keeps winning edits intact', async ({ page, site }) => {
    const db = (await site.post('/wp-mem/v1/databases', {
        title: 'Concurrency Tracker',
        visibility: 'workspace',
    })).database;
    const created = (await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'Shared task',
        visibility: 'workspace',
        fields: { status: 'To do', notes: 'initial' },
    })).record;

    await site.open(page, `read/${created.id}`);
    await expect(page.getByRole('heading', { name: 'Shared task', level: 1 })).toBeVisible();

    // Send two overlapping PATCH requests with the same revision from the browser session.
    const responses = await page.evaluate(async ({ dbId, recordId, revision }) => {
        const nonceRes = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce');
        const nonce = await nonceRes.text();
        const url = `/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}/records/${recordId}`)}`;
        const send = (fields) =>
            fetch(url, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
                body: JSON.stringify({ revision, fields }),
            }).then(async (res) => ({ status: res.status, body: await res.json() }));
        return Promise.all([
            send({ notes: 'Patch A won' }),
            send({ status: 'Done' }),
        ]);
    }, { dbId: db.id, recordId: created.id, revision: created.revision });

    const statuses = responses.map((r) => r.status).sort((a, b) => a - b);
    expect(statuses).toEqual([200, 409]);

    const winner = responses.find((r) => r.status === 200);
    const loser = responses.find((r) => r.status === 409);
    expect(loser.body.code).toBe('wp_mem_revision_conflict');
    expect(winner.body.record.revision).toBe(created.revision + 1);

    // Non-editor attempting to PATCH at the current revision gets 403 and does not alter state.
    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${created.id}`);
    const readerDenied = await readerPage.evaluate(async ({ dbId, recordId, revision }) => {
        const nonceRes = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce');
        const nonce = await nonceRes.text();
        const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}/records/${recordId}`)}`, {
            method: 'PATCH',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
            body: JSON.stringify({ revision, fields: { notes: 'Reader overwrite' } }),
        });
        return { status: res.status, body: await res.json() };
    }, { dbId: db.id, recordId: created.id, revision: winner.body.record.revision });
    expect(readerDenied.status).toBe(403);

    const latest = (await site.api('GET', `/wp-mem/v1/databases/${db.id}/records/${created.id}`)).record;
    expect(latest.revision).toBe(winner.body.record.revision);
    expect(latest.fields).toEqual(winner.body.record.fields);
});
