import { test, expect } from './fixtures.mjs';

async function createDb(site, title, extra = {}) {
    const res = await site.post('/wp-mem/v1/databases', { title, ...extra });
    return res.database;
}

async function createRecord(site, dbId, title, fields = {}, extra = {}) {
    const res = await site.post(`/wp-mem/v1/databases/${dbId}/records`, { title, fields, ...extra });
    return res.record;
}

async function openDatabase(page, site, dbId, title) {
    await site.open(page, `database/${dbId}`);
    if (title) {
        await expect(page.locator('#wm-content h1')).toHaveText(title);
    }
    await expect(page.locator('.wm-database')).toBeVisible();
    await expect(page.locator('.wm-database > [aria-busy="false"]')).toBeVisible();
}

async function openDbOption(page, label) {
    await page.getByRole('button', { name: 'Database options' }).click();
    await page.getByRole('menuitem', { name: label, exact: true }).click();
}

async function waitIdle(page) {
    await expect(page.locator('.wm-database > [aria-busy="false"]')).toBeVisible();
}

function tableBodyRows(page) {
    return page.locator('.dataviews-view-table tbody tr.dataviews-view-table__row');
}

function tableHeaders(page) {
    return page.locator('.dataviews-view-table thead th');
}

test('#49 saves a named view with layout, sorting, and grouping that persists across reloads', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Sprint Tasks');
    await createRecord(site, db.id, 'Fix auth bug', { status: 'In progress', priority: 1 });
    await createRecord(site, db.id, 'Ship dark mode', { status: 'In progress', priority: 5 });
    await createRecord(site, db.id, 'Write docs', { status: 'To do', priority: 2 });
    await createRecord(site, db.id, 'Close billing', { status: 'Done', priority: 4 });

    await openDatabase(page, site, db.id, 'Sprint Tasks');
    await expect(tableBodyRows(page)).toHaveCount(4);

    await openDbOption(page, 'New view');
    const dialog = page.getByRole('dialog', { name: 'New view' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('View name').fill('Grouped by status');
    await dialog.getByRole('button', { name: 'Sort and group' }).click();
    await dialog.getByLabel('Sort by').selectOption('priority');
    await dialog.getByLabel('Direction').selectOption('desc');
    await dialog.getByLabel('Group by').selectOption('status');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();

    const groupHeaders = page.locator('.dataviews-view-table__group-header-cell');
    await expect(groupHeaders).toHaveCount(3);
    await expect(groupHeaders.filter({ hasText: 'Status: In progress' })).toBeVisible();
    await expect(groupHeaders.filter({ hasText: 'Status: To do' })).toBeVisible();
    await expect(groupHeaders.filter({ hasText: 'Status: Done' })).toBeVisible();

    const inProgressGroup = page
        .locator('.dataviews-view-table tbody')
        .filter({ hasText: 'Status: In progress' });
    const inProgressTitles = inProgressGroup.locator('tr.dataviews-view-table__row button[type="button"].is-link');
    await expect(inProgressTitles).toHaveText(['Ship dark mode', 'Fix auth bug']);

    // Reload and verify the saved view retains grouping and sort order.
    await openDatabase(page, site, db.id, 'Sprint Tasks');
    await page.getByLabel('Saved view').selectOption({ label: 'Grouped by status' });
    await expect(page.locator('.dataviews-view-table__group-header-cell')).toHaveCount(3);
    await expect(
        page
            .locator('.dataviews-view-table tbody')
            .filter({ hasText: 'Status: In progress' })
            .locator('tr.dataviews-view-table__row button[type="button"].is-link')
    ).toHaveText(['Ship dark mode', 'Fix auth bug']);

    // Default Table view remains ungrouped.
    await page.getByLabel('Saved view').selectOption({ label: 'Table' });
    await expect(page.locator('.dataviews-view-table__group-header-cell')).toHaveCount(0);
    await expect(tableBodyRows(page)).toHaveCount(4);
});

test('#49 isolates private views per user while sharing shared views and deleting a view keeps records', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Team Roadmap');
    await createRecord(site, db.id, 'Launch v1', { status: 'In progress', notes: 'Core milestone' });
    await createRecord(site, db.id, 'Launch v2', { status: 'To do', notes: 'Follow-up release' });

    await openDatabase(page, site, db.id, 'Team Roadmap');

    // Create a shared Gallery view.
    await openDbOption(page, 'New view');
    let dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Gallery overview');
    await dialog.getByLabel('Layout').selectOption('grid');
    await dialog.getByLabel('Visibility').selectOption('shared');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.dataviews-view-grid')).toBeVisible();

    // Create a private List view for admin only.
    await openDbOption(page, 'New view');
    dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Admin scratchpad');
    await dialog.getByLabel('Layout').selectOption('list');
    await dialog.getByLabel('Visibility').selectOption('private');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.dataviews-view-list')).toBeVisible();

    // Editor sees shared view, does not see admin's private view, and can render Gallery layout.
    const editorPage = await site.login('editor');
    await openDatabase(editorPage, site, db.id, 'Team Roadmap');
    const editorViewOptions = await editorPage.getByLabel('Saved view').locator('option').allTextContents();
    expect(editorViewOptions).toContain('Gallery overview');
    expect(editorViewOptions).not.toContain('Admin scratchpad');

    await editorPage.getByLabel('Saved view').selectOption({ label: 'Gallery overview' });
    await expect(editorPage.locator('.dataviews-view-grid')).toBeVisible();
    await expect(editorPage.locator('.dataviews-view-grid')).toContainText('Launch v1');
    await expect(editorPage.locator('.dataviews-view-grid')).toContainText('Launch v2');

    // Admin deletes the private view; records stay intact.
    await openDbOption(page, 'Delete view');
    const confirm = page.getByRole('dialog', { name: 'Delete view?' });
    await expect(confirm).toContainText('Admin scratchpad');
    await confirm.getByRole('button', { name: 'Delete' }).click();
    await expect(confirm).toBeHidden();

    const adminViewOptions = await page.getByLabel('Saved view').locator('option').allTextContents();
    expect(adminViewOptions).not.toContain('Admin scratchpad');
    await expect(page.locator('.wm-database')).toContainText('Launch v1');
    await expect(page.locator('.wm-database')).toContainText('Launch v2');
});

test('#50 filters records using DataViews typed operators for number and date fields', async ({ page, site }) => {
    const db = await createDb(site, 'Deliverables');
    await createRecord(site, db.id, 'Alpha spec', { priority: 2, due_date: '2026-05-05', status: 'To do' });
    await createRecord(site, db.id, 'Beta rollout', { priority: 8, due_date: '2026-05-12', status: 'In progress' });
    await createRecord(site, db.id, 'Gamma audit', { priority: 5, due_date: '2026-05-20', status: 'Review' });
    await createRecord(site, db.id, 'Delta archive', { priority: 10, due_date: '2026-06-01', status: 'Done' });

    await openDatabase(page, site, db.id, 'Deliverables');
    await expect(tableBodyRows(page)).toHaveCount(4);

    // Add Priority >= 5 filter using DataViews 7.2 native filter controls.
    await page.getByRole('button', { name: 'Add filter' }).click();
    await page.getByRole('menuitem', { name: 'Priority' }).click();
    const filterPopover = page.locator('.dataviews-filters__summary-popover');
    await expect(filterPopover).toBeVisible();
    await filterPopover.getByRole('combobox', { name: 'Conditions' }).click();
    await page.getByRole('option', { name: 'Greater than or equal' }).click();
    await filterPopover.getByRole('spinbutton').fill('5');
    await page.keyboard.press('Escape');

    await expect(tableBodyRows(page)).toHaveCount(3);
    await expect(page.locator('.dataviews-view-table')).toContainText('Beta rollout');
    await expect(page.locator('.dataviews-view-table')).toContainText('Gamma audit');
    await expect(page.locator('.dataviews-view-table')).toContainText('Delta archive');
    await expect(page.locator('.dataviews-view-table')).not.toContainText('Alpha spec');

    // Combine with Due date < 2026-05-25 filter.
    await page.getByRole('button', { name: 'Add filter' }).click();
    await page.getByRole('menuitem', { name: 'Due date' }).click();
    await expect(filterPopover).toBeVisible();
    await filterPopover.getByRole('combobox', { name: 'Conditions' }).click();
    await page.getByRole('option', { name: 'Before', exact: true }).click();
    await filterPopover.locator('input[type="date"]').fill('2026-05-25');
    await page.keyboard.press('Escape');

    await expect(tableBodyRows(page)).toHaveCount(2);
    await expect(page.locator('.dataviews-view-table')).toContainText('Beta rollout');
    await expect(page.locator('.dataviews-view-table')).toContainText('Gamma audit');
    await expect(page.locator('.dataviews-view-table')).not.toContainText('Delta archive');

    // Reset filters restores all records.
    await page.getByRole('button', { name: 'Reset view' }).click();
    await expect(tableBodyRows(page)).toHaveCount(4);
});

test('#50 applies advanced filter operators including is me, date before, and is empty', async ({ page, site }) => {
    const db = await createDb(site, 'Ownership Queue');
    await createRecord(site, db.id, 'Admin early', { owner: 1, due_date: '2026-06-10', status: 'In progress' });
    await createRecord(site, db.id, 'Admin late', { owner: 1, due_date: '2026-06-25', status: 'In progress' });
    await createRecord(site, db.id, 'Editor early', { owner: 2, due_date: '2026-06-10', status: 'In progress' });
    await createRecord(site, db.id, 'Unscheduled idea', { owner: null, due_date: '', status: 'To do' });

    await openDatabase(page, site, db.id, 'Ownership Queue');
    await expect(tableBodyRows(page)).toHaveCount(4);

    // Apply Owner is_me AND Due date before 2026-06-15.
    await page.getByRole('button', { name: 'Advanced filters' }).click();
    let dialog = page.getByRole('dialog', { name: 'Advanced filters' });
    await dialog.getByRole('button', { name: 'Add filter' }).click();
    await dialog.getByLabel('Property').first().selectOption('owner');
    await dialog.getByLabel('Condition').first().selectOption('is_me');

    await dialog.getByRole('button', { name: 'Add filter' }).click();
    await dialog.getByLabel('Property').nth(1).selectOption('due_date');
    await dialog.getByLabel('Condition').nth(1).selectOption('before');
    await dialog.getByLabel('Due date').fill('2026-06-15');

    await dialog.getByRole('button', { name: 'Apply' }).click();
    await expect(dialog).toBeHidden();

    await expect(page.getByRole('button', { name: 'Advanced filters (2)' })).toBeVisible();
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Admin early');

    // Replace with Due date is_empty.
    await page.getByRole('button', { name: 'Advanced filters (2)' }).click();
    dialog = page.getByRole('dialog', { name: 'Advanced filters' });
    await dialog.getByRole('button', { name: 'Remove rule' }).first().click();
    await dialog.getByRole('button', { name: 'Remove rule' }).first().click();
    await dialog.getByRole('button', { name: 'Add filter' }).click();
    await dialog.getByLabel('Property').first().selectOption('due_date');
    await dialog.getByLabel('Condition').first().selectOption('is_empty');
    await dialog.getByRole('button', { name: 'Apply' }).click();
    await expect(dialog).toBeHidden();

    await expect(page.getByRole('button', { name: 'Advanced filters (1)' })).toBeVisible();
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Unscheduled idea');
});

test('#51 applies the built-in My open items quick filter in one click per viewer', async ({ page, site }) => {
    const db = await createDb(site, 'Action Items');
    await createRecord(site, db.id, 'Admin open task', { owner: 1, status: 'In progress' });
    await createRecord(site, db.id, 'Admin finished task', { owner: 1, status: 'Done' });
    await createRecord(site, db.id, 'Editor open task', { owner: 2, status: 'To do' });

    await openDatabase(page, site, db.id, 'Action Items');
    await expect(tableBodyRows(page)).toHaveCount(3);

    await page.getByLabel('Quick filter').selectOption({ label: 'My open items' });
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Admin open task');

    await page.getByLabel('Quick filter').selectOption({ label: 'None' });
    await expect(tableBodyRows(page)).toHaveCount(3);

    // The same quick filter evaluates relative to the signed-in editor.
    const editorPage = await site.login('editor');
    await openDatabase(editorPage, site, db.id, 'Action Items');
    await expect(tableBodyRows(editorPage)).toHaveCount(3);
    await editorPage.getByLabel('Quick filter').selectOption({ label: 'My open items' });
    await expect(tableBodyRows(editorPage)).toHaveCount(1);
    await expect(editorPage.locator('.dataviews-view-table')).toContainText('Editor open task');
});

test('#51 saves a custom quick filter preset and reuses it across reloads', async ({ page, site }) => {
    const db = await createDb(site, 'Triage Queue');
    await createRecord(site, db.id, 'Checkout timeout', { tags: ['Urgent'], priority: 9 });
    await createRecord(site, db.id, 'Copy polish', { tags: ['Docs'], priority: 2 });
    await createRecord(site, db.id, 'Payment retry', { tags: ['Urgent', 'Engineering'], priority: 8 });

    await openDatabase(page, site, db.id, 'Triage Queue');
    await expect(tableBodyRows(page)).toHaveCount(3);

    await page.getByRole('button', { name: 'Advanced filters' }).click();
    const dialog = page.getByRole('dialog', { name: 'Advanced filters' });
    await dialog.getByRole('button', { name: 'Add filter' }).click();
    await dialog.getByLabel('Property').first().selectOption('tags');
    await dialog.getByLabel('Condition').first().selectOption('contains');
    await dialog.getByLabel('Tags').selectOption('Urgent');
    await dialog.getByLabel('Save as a quick filter (optional)').fill('Urgent items');
    await dialog.getByRole('button', { name: 'Apply' }).click();
    await expect(dialog).toBeHidden();

    await expect(tableBodyRows(page)).toHaveCount(2);
    await expect(page.locator('.dataviews-view-table')).toContainText('Checkout timeout');
    await expect(page.locator('.dataviews-view-table')).toContainText('Payment retry');

    // Reload: ad-hoc filters clear, saved quick filter stays available and applies in one click.
    await openDatabase(page, site, db.id, 'Triage Queue');
    await expect(tableBodyRows(page)).toHaveCount(3);
    await page.getByLabel('Quick filter').selectOption({ label: 'Urgent items' });
    await expect(tableBodyRows(page)).toHaveCount(2);
    await expect(page.locator('.dataviews-view-table')).toContainText('Checkout timeout');
    await expect(page.locator('.dataviews-view-table')).toContainText('Payment retry');
    await expect(page.locator('.dataviews-view-table')).not.toContainText('Copy polish');
});

test('#52 creates views with distinct visible fields that persist independently across reloads', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Release Tracker');
    await createRecord(site, db.id, 'Build installer', {
        status: 'In progress',
        priority: 3,
        tags: ['Engineering'],
        notes: 'Verify checksums',
    });
    await createRecord(site, db.id, 'Update changelog', {
        status: 'Review',
        priority: 1,
        tags: ['Docs'],
        notes: 'Highlight breaking fixes',
    });

    await openDatabase(page, site, db.id, 'Release Tracker');
    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toBeVisible();
    await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toBeVisible();

    // Create a compact Table view omitting Notes and Tags.
    await openDbOption(page, 'New view');
    const dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Compact summary');
    await dialog.getByRole('button', { name: 'Visible properties' }).click();
    await dialog.getByLabel('Notes').uncheck();
    await dialog.getByLabel('Tags').uncheck();
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();

    await expect(tableHeaders(page).filter({ hasText: 'Status' })).toBeVisible();
    await expect(tableHeaders(page).filter({ hasText: 'Priority' })).toBeVisible();
    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toHaveCount(0);
    await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toHaveCount(0);

    // Default Table view remains unaffected and still shows Notes and Tags.
    await page.getByLabel('Saved view').selectOption({ label: 'Table' });
    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toBeVisible();
    await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toBeVisible();
    await expect(page.locator('.dataviews-view-table')).toContainText('Verify checksums');

    // Reload and confirm Compact summary persisted its reduced column set.
    await openDatabase(page, site, db.id, 'Release Tracker');
    await page.getByLabel('Saved view').selectOption({ label: 'Compact summary' });
    await expect(tableHeaders(page).filter({ hasText: 'Status' })).toBeVisible();
    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toHaveCount(0);
    await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toHaveCount(0);
});

test('#52 edits visible fields of an existing saved view and persists after reload', async ({ page, site }) => {
    const db = await createDb(site, 'Editable Columns');
    await createRecord(site, db.id, 'Build installer', {
        status: 'In progress',
        priority: 3,
        tags: ['Engineering'],
        notes: 'Verify checksums',
    });

    await openDatabase(page, site, db.id, 'Editable Columns');
    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toBeVisible();

    await openDbOption(page, 'Edit view');
    const dialog = page.getByRole('dialog', { name: 'Edit view' });
    await dialog.getByRole('button', { name: 'Visible properties' }).click();
    await dialog.getByLabel('Notes').uncheck();
    await dialog.getByLabel('Tags').uncheck();
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();

    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toHaveCount(0);
    await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toHaveCount(0);

    await openDatabase(page, site, db.id, 'Editable Columns');
    await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toHaveCount(0);
    await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toHaveCount(0);
});

test('#52 toggles columns via DataViews View options and resets to the saved view', async ({ page, site }) => {
    const db = await createDb(site, 'Column Toggles');
    await createRecord(site, db.id, 'Audit logs', { status: 'To do', priority: 7, notes: 'Check retention' });
    await createRecord(site, db.id, 'Rotate keys', { status: 'Done', priority: 4, notes: 'Quarterly rotation' });

    await openDatabase(page, site, db.id, 'Column Toggles');
    await expect(tableHeaders(page).filter({ hasText: 'Priority' })).toBeVisible();

    await page.getByRole('button', { name: 'View options' }).click();
    const popover = page.locator('.dataviews-config__popover');
    await expect(popover).toBeVisible();
    await popover.locator('.dataviews-view-config__properties').getByText('Priority', { exact: true }).click();
    await page.keyboard.press('Escape');

    await expect(tableHeaders(page).filter({ hasText: 'Priority' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Reset view' })).toBeVisible();

    await page.getByRole('button', { name: 'Reset view' }).click();
    await expect(tableHeaders(page).filter({ hasText: 'Priority' })).toBeVisible();
});

test('#53 searches records by title, property text, and page body scoped to the current database', async ({
    page,
    site,
}) => {
    const engDb = await createDb(site, 'Engineering');
    const mktDb = await createDb(site, 'Marketing');

    await createRecord(
        site,
        engDb.id,
        'Deploy billing service',
        { notes: 'quarterly rollover' },
        { content: '<!-- wp:paragraph --><p>Check stripe webhook retry budget.</p><!-- /wp:paragraph -->' }
    );
    await createRecord(
        site,
        engDb.id,
        'Audit DNS records',
        { notes: 'cloudflare migration' },
        { content: '<!-- wp:paragraph --><p>Verify zone TTL defaults.</p><!-- /wp:paragraph -->' }
    );
    await createRecord(site, mktDb.id, 'Deploy billing newsletter', { notes: 'quarterly rollover' });

    await openDatabase(page, site, engDb.id, 'Engineering');
    await expect(tableBodyRows(page)).toHaveCount(2);

    const searchInput = page.locator('.dataviews-search input[type="search"]');

    // Matches title in current database without leaking matching record from Marketing database.
    await searchInput.fill('billing');
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Deploy billing service');
    await expect(page.locator('.dataviews-view-table')).not.toContainText('Deploy billing newsletter');

    // Matches property text.
    await searchInput.fill('cloudflare');
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Audit DNS records');

    // Matches record page body content.
    await searchInput.fill('webhook retry');
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Deploy billing service');
});

test('#53 combines database search with active filters and clears cleanly', async ({ page, site }) => {
    const db = await createDb(site, 'Launch Checklist');
    await createRecord(site, db.id, 'Release alpha', { status: 'In progress' });
    await createRecord(site, db.id, 'Release beta', { status: 'Done' });
    await createRecord(site, db.id, 'Design alpha', { status: 'In progress' });

    await openDatabase(page, site, db.id, 'Launch Checklist');
    await expect(tableBodyRows(page)).toHaveCount(3);

    // Filter to In progress via Advanced filters, then narrow with database search.
    await page.getByRole('button', { name: 'Advanced filters' }).click();
    const dialog = page.getByRole('dialog', { name: 'Advanced filters' });
    await dialog.getByRole('button', { name: 'Add filter' }).click();
    await dialog.getByLabel('Property').first().selectOption('status');
    await dialog.getByLabel('Condition').first().selectOption('eq');
    await dialog.getByLabel('Status').selectOption('In progress');
    await dialog.getByRole('button', { name: 'Apply' }).click();
    await expect(dialog).toBeHidden();
    await expect(tableBodyRows(page)).toHaveCount(2);

    const searchInput = page.locator('.dataviews-search input[type="search"]');
    await searchInput.fill('Release');
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Release alpha');

    // Clearing search restores the filtered set without dropping the active status filter.
    await searchInput.fill('');
    await expect(tableBodyRows(page)).toHaveCount(2);
    await expect(page.locator('.dataviews-view-table')).toContainText('Release alpha');
    await expect(page.locator('.dataviews-view-table')).toContainText('Design alpha');
    await expect(page.locator('.dataviews-view-table')).not.toContainText('Release beta');
});

test('#54 adds a relation property and links records across two databases via the UI', async ({ page, site }) => {
    const projects = await createDb(site, 'Projects');
    const atlas = await createRecord(
        site,
        projects.id,
        'Atlas Launch',
        { status: 'In progress' },
        { content: '<!-- wp:paragraph --><p>Atlas launch plan.</p><!-- /wp:paragraph -->' }
    );
    await createRecord(site, projects.id, 'Orion Migration', { status: 'To do' });

    const tasks = await createDb(site, 'Tasks');
    const rollout = await createRecord(
        site,
        tasks.id,
        'Finalize rollout',
        { status: 'To do' },
        { content: '<!-- wp:paragraph --><p>Rollout steps.</p><!-- /wp:paragraph -->' }
    );

    await openDatabase(page, site, tasks.id, 'Tasks');
    await openDbOption(page, 'Database settings');
    const settings = page.getByRole('dialog', { name: 'Database settings' });
    await settings.getByLabel('New property').fill('Project');
    await settings.getByLabel('Type').selectOption('relation');
    await settings.getByLabel('Related database').selectOption(String(projects.id));
    await settings.getByRole('button', { name: 'Add property' }).click();
    await settings.getByRole('button', { name: 'Save' }).click();
    await expect(settings).toBeHidden();

    // Open the task record page and link it to Atlas Launch.
    await page.getByRole('button', { name: 'Finalize rollout', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Edit properties' })).toBeVisible();
    await page.getByRole('button', { name: 'Edit properties' }).click();

    const editDialog = page.getByRole('dialog', { name: 'Edit properties' });
    const projectSelect = editDialog.getByLabel('Project');
    await expect(projectSelect.locator(`option[value="${atlas.id}"]`)).toBeAttached();
    await projectSelect.selectOption(String(atlas.id));
    await editDialog.getByRole('button', { name: 'Save' }).click();
    await expect(editDialog).toBeHidden();

    // Verify linked target title appears on the record page and persists after reload.
    await expect(page.locator('#wm-content')).toContainText('Atlas Launch');
    await site.open(page, `read/${rollout.id}`);
    await expect(page.locator('#wm-content')).toContainText('Atlas Launch');

    // Verify it displays in the database table when Project is included in a view.
    await openDatabase(page, site, tasks.id, 'Tasks');
    await openDbOption(page, 'New view');
    const viewDialog = page.getByRole('dialog', { name: 'New view' });
    await viewDialog.getByLabel('View name').fill('Tasks with projects');
    await viewDialog.getByRole('button', { name: 'Save view' }).click();
    await expect(viewDialog).toBeHidden();

    await expect(tableHeaders(page).filter({ hasText: 'Project' })).toBeVisible();
    await expect(page.locator('.dataviews-view-table')).toContainText('Atlas Launch');
});

test('#54 hides inaccessible related records from viewers without read access', async ({ page, site }) => {
    const projects = await createDb(site, 'Client Projects');
    const pubProject = await createRecord(site, projects.id, 'Public Project', { status: 'In progress' });
    const secretProject = await createRecord(site, projects.id, 'Secret Project', { status: 'In progress' });
    await site.api('POST', `/wp/v2/wp_mem_record/${secretProject.id}`, { status: 'private' });

    const tasks = await createDb(site, 'Shared Tasks', {
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'], default: 'To do' },
            { id: 'project', name: 'Project', type: 'relation', targetDb: projects.id },
        ],
    });
    const sharedTask = await createRecord(
        site,
        tasks.id,
        'Client handoff',
        {
            status: 'To do',
            project: [pubProject.id, secretProject.id],
        },
        { content: '<!-- wp:paragraph --><p>Client handoff summary.</p><!-- /wp:paragraph -->' }
    );

    // Admin sees both linked projects in the table.
    await openDatabase(page, site, tasks.id, 'Shared Tasks');
    await expect(page.locator('.dataviews-view-table')).toContainText('Public Project');
    await expect(page.locator('.dataviews-view-table')).toContainText('Secret Project');

    // Subscriber (reader) only sees the accessible Public Project, never Secret Project.
    const readerPage = await site.login('reader');
    await openDatabase(readerPage, site, tasks.id, 'Shared Tasks');
    await expect(readerPage.locator('.dataviews-view-table')).toContainText('Client handoff');
    await expect(readerPage.locator('.dataviews-view-table')).toContainText('Public Project');
    await expect(readerPage.locator('.dataviews-view-table')).not.toContainText('Secret Project');

    await site.open(readerPage, `read/${sharedTask.id}`);
    await expect(readerPage.locator('#wm-content')).toContainText('Public Project');
    await expect(readerPage.locator('#wm-content')).not.toContainText('Secret Project');
});

test('#55 creates a reciprocal relation field and mirrors links on both databases', async ({ page, site }) => {
    const projects = await createDb(site, 'Programs');
    const apollo = await createRecord(
        site,
        projects.id,
        'Apollo',
        { status: 'In progress' },
        { content: '<!-- wp:paragraph --><p>Apollo program brief.</p><!-- /wp:paragraph -->' }
    );

    const tasks = await createDb(site, 'Work Items');
    const spec = await createRecord(
        site,
        tasks.id,
        'Draft spec',
        { status: 'To do' },
        { content: '<!-- wp:paragraph --><p>Specification notes.</p><!-- /wp:paragraph -->' }
    );

    // Configure reciprocal relation Project <-> Tasks via Database settings UI.
    await openDatabase(page, site, tasks.id, 'Work Items');
    await openDbOption(page, 'Database settings');
    const settings = page.getByRole('dialog', { name: 'Database settings' });
    await settings.getByLabel('New property').fill('Program');
    await settings.getByLabel('Type').selectOption('relation');
    await settings.getByLabel('Related database').selectOption(String(projects.id));
    await settings.getByLabel('Reciprocal field name (optional)').fill('Tasks');
    await settings.getByRole('button', { name: 'Add property' }).click();
    await settings.getByRole('button', { name: 'Save' }).click();
    await expect(settings).toBeHidden();

    // Link Draft spec -> Apollo.
    await site.open(page, `read/${spec.id}`);
    await page.getByRole('button', { name: 'Edit properties' }).click();
    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    const programSelect = dialog.getByLabel('Program');
    await expect(programSelect.locator(`option[value="${apollo.id}"]`)).toBeAttached();
    await programSelect.selectOption(String(apollo.id));
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('#wm-content')).toContainText('Apollo');

    // Open Apollo in the related database and verify the reciprocal Tasks field shows Draft spec.
    await site.open(page, `read/${apollo.id}`);
    await expect(page.locator('#wm-content')).toContainText('Tasks');
    await expect(page.locator('#wm-content')).toContainText('Draft spec');

    // Reload Apollo to verify reciprocal link persisted.
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#wm-content')).toContainText('Draft spec');
});

test('#55 updates both ends when a reciprocal link is reassigned to another record', async ({ page, site }) => {
    const projects = await createDb(site, 'Initiatives');
    const apollo = await createRecord(
        site,
        projects.id,
        'Apollo',
        { status: 'In progress' },
        { content: '<!-- wp:paragraph --><p>Apollo initiative.</p><!-- /wp:paragraph -->' }
    );
    const gemini = await createRecord(
        site,
        projects.id,
        'Gemini',
        { status: 'To do' },
        { content: '<!-- wp:paragraph --><p>Gemini initiative.</p><!-- /wp:paragraph -->' }
    );

    const tasks = await createDb(site, 'Deliverable Tasks');
    await site.api('PATCH', `/wp-mem/v1/databases/${tasks.id}`, {
        schemaVersion: tasks.schemaVersion,
        fields: [
            ...tasks.fields,
            {
                id: 'initiative',
                name: 'Initiative',
                type: 'relation',
                targetDb: projects.id,
                reciprocalName: 'Linked tasks',
            },
        ],
    });
    const runbook = await createRecord(
        site,
        tasks.id,
        'Write runbook',
        {
            status: 'To do',
            initiative: [apollo.id],
        },
        { content: '<!-- wp:paragraph --><p>Runbook draft.</p><!-- /wp:paragraph -->' }
    );

    // Confirm initial reciprocal link on Apollo.
    await site.open(page, `read/${apollo.id}`);
    await expect(page.locator('#wm-content')).toContainText('Write runbook');

    // Reassign Write runbook from Apollo to Gemini via UI.
    await site.open(page, `read/${runbook.id}`);
    await page.getByRole('button', { name: 'Edit properties' }).click();
    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    const select = dialog.getByLabel('Initiative');
    await expect(select.locator(`option[value="${gemini.id}"]`)).toBeAttached();
    await select.selectOption(String(gemini.id));
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('#wm-content')).toContainText('Gemini');

    // Apollo no longer lists Write runbook, while Gemini now lists it.
    await site.open(page, `read/${apollo.id}`);
    await expect(page.locator('#wm-content')).toContainText('Linked tasks');
    await expect(page.locator('#wm-content')).not.toContainText('Write runbook');

    await site.open(page, `read/${gemini.id}`);
    await expect(page.locator('#wm-content')).toContainText('Linked tasks');
    await expect(page.locator('#wm-content')).toContainText('Write runbook');
});

test('#56 creates a recurring entry template with default properties and page content', async ({ page, site }) => {
    const db = await createDb(site, 'Bug Tracker');
    await openDatabase(page, site, db.id, 'Bug Tracker');

    await openDbOption(page, 'Templates');
    let dialog = page.getByRole('dialog', { name: 'Templates' });
    await dialog.getByLabel('Template name').fill('Bug report');
    await dialog.getByLabel('Status').selectOption('In progress');
    await dialog.getByLabel('Priority').fill('1');
    await dialog.getByLabel('Notes').fill('Include reproduction steps');
    await dialog.getByLabel('Description').fill('Standard triage template');
    await dialog
        .getByLabel('Page content')
        .fill('<!-- wp:paragraph --><p>Steps to reproduce the issue.</p><!-- /wp:paragraph -->');
    await dialog.getByRole('button', { name: 'Save template' }).click();
    await expect(dialog).toBeHidden();

    // Reload and confirm template persists in both Templates dialog and New record selector.
    await openDatabase(page, site, db.id, 'Bug Tracker');
    await openDbOption(page, 'Templates');
    dialog = page.getByRole('dialog', { name: 'Templates' });
    await expect(dialog).toContainText('Bug report');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toBeHidden();

    await page.getByRole('button', { name: 'New record' }).click();
    const newRecord = page.getByRole('dialog', { name: 'New record' });
    const templateOptions = await newRecord.getByLabel('Template').locator('option').allTextContents();
    expect(templateOptions).toContain('Blank page');
    expect(templateOptions).toContain('Bug report');
});

test('#56 deletes a database template without affecting records already created from it', async ({ page, site }) => {
    const db = await createDb(site, 'Weekly Ops');
    const createdTpl = await site.post(`/wp-mem/v1/databases/${db.id}/templates`, {
        name: 'Weekly Standup',
        fields: { status: 'In progress', notes: 'Standup checklist' },
        content: '<!-- wp:paragraph --><p>What shipped this week?</p><!-- /wp:paragraph -->',
    });
    await createRecord(site, db.id, 'Week 1 Standup', {}, { templateId: createdTpl.template.id });

    await openDatabase(page, site, db.id, 'Weekly Ops');
    await expect(page.locator('.dataviews-view-table')).toContainText('Week 1 Standup');

    await openDbOption(page, 'Templates');
    const dialog = page.getByRole('dialog', { name: 'Templates' });
    await expect(dialog).toContainText('Weekly Standup');
    await dialog.getByRole('button', { name: 'Delete Weekly Standup' }).click();
    await expect(dialog).not.toContainText('Weekly Standup');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toBeHidden();

    // Reload: existing record stays intact, deleted template is gone from New record.
    await openDatabase(page, site, db.id, 'Weekly Ops');
    await expect(page.locator('.dataviews-view-table')).toContainText('Week 1 Standup');

    await page.getByRole('button', { name: 'New record' }).click();
    const newRecord = page.getByRole('dialog', { name: 'New record' });
    const templateOptions = await newRecord.getByLabel('Template').locator('option').allTextContents();
    expect(templateOptions).not.toContain('Weekly Standup');
});

test('#57 creates a new record from a template with pre-filled properties and page body', async ({ page, site }) => {
    const db = await createDb(site, 'Incidents');
    await site.post(`/wp-mem/v1/databases/${db.id}/templates`, {
        name: 'Incident Review',
        fields: { status: 'Review', priority: 1, notes: 'Postmortem required' },
        content: '<!-- wp:paragraph --><p>Root cause summary goes here.</p><!-- /wp:paragraph -->',
    });

    await openDatabase(page, site, db.id, 'Incidents');
    await page.getByRole('button', { name: 'New record' }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await dialog.getByLabel('Title').fill('API outage 2026-05');
    await dialog.getByLabel('Template').selectOption({ label: 'Incident Review' });

    // Choosing the template pre-fills the property inputs.
    await expect(dialog.getByLabel('Status')).toHaveValue('Review');
    await expect(dialog.getByLabel('Priority')).toHaveValue('1');
    await expect(dialog.getByLabel('Notes')).toHaveValue('Postmortem required');

    // Override Priority before creating the record.
    await dialog.getByLabel('Priority').fill('2');
    await dialog.getByRole('button', { name: 'Create' }).click();
    await expect(dialog).toBeHidden();

    await expect(page.locator('.dataviews-view-table')).toContainText('API outage 2026-05');
    await expect(page.locator('.dataviews-view-table')).toContainText('Review');

    // Open the newly created record page to verify template body and merged properties.
    await page.getByRole('button', { name: 'API outage 2026-05', exact: true }).click();
    await expect(page.locator('#wm-content')).toContainText('Root cause summary goes here.');
    await expect(page.locator('#wm-content')).toContainText('Postmortem required');
    await expect(page.getByRole('button', { name: 'Edit Priority for API outage 2026-05' })).toHaveText('2');
});

test('#57 creates a blank record alongside a templated one and opens the editor when checked', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Notes Hub');
    await site.post(`/wp-mem/v1/databases/${db.id}/templates`, {
        name: 'Meeting brief',
        fields: { status: 'Done', notes: 'From template' },
        content: '<!-- wp:paragraph --><p>Template agenda items.</p><!-- /wp:paragraph -->',
    });

    await openDatabase(page, site, db.id, 'Notes Hub');

    // Create a Blank page record and verify template defaults/content are not applied.
    await page.getByRole('button', { name: 'New record' }).click();
    let dialog = page.getByRole('dialog', { name: 'New record' });
    await dialog.getByLabel('Title').fill('Ad-hoc scratch note');
    await expect(dialog.getByLabel('Template')).toHaveValue('');
    await dialog.getByRole('button', { name: 'Create' }).click();
    await expect(dialog).toBeHidden();

    await page.getByRole('button', { name: 'Ad-hoc scratch note', exact: true }).click();
    await expect(page.locator('#wm-content')).not.toContainText('Template agenda items.');
    await expect(page.locator('#wm-content')).not.toContainText('From template');
    await expect(page.getByRole('button', { name: 'Edit Status for Ad-hoc scratch note' })).toHaveText('To do');

    // Return to database and create a templated record with "Open editor after creating".
    await openDatabase(page, site, db.id, 'Notes Hub');
    await page.getByRole('button', { name: 'New record' }).click();
    dialog = page.getByRole('dialog', { name: 'New record' });
    await dialog.getByLabel('Title').fill('Sprint retro');
    await dialog.getByLabel('Template').selectOption({ label: 'Meeting brief' });
    await dialog.getByLabel('Open editor after creating').check();
    await dialog.getByRole('button', { name: 'Create' }).click();
    await expect(dialog).toBeHidden();

    await expect(page).toHaveURL(/#\/edit\/\d+$/);
    await expect(page.locator('#wm-content iframe[src*="wp_mem_embed=1"]')).toBeVisible();
});

test('#58 paginates a large database view with deterministic ordering and no duplicates or gaps', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Large Backlog');
    for (let i = 1; i <= 26; i += 1) {
        const label = `Task ${String(i).padStart(2, '0')}`;
        await createRecord(site, db.id, label, { priority: i, status: 'To do' });
    }

    await openDatabase(page, site, db.id, 'Large Backlog');

    // Create a saved Table view with deterministic Priority ascending sort and 10 per page.
    await openDbOption(page, 'New view');
    const dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Sorted 10 per page');
    await dialog.getByRole('button', { name: 'Sort and group' }).click();
    await dialog.getByLabel('Sort by').selectOption('priority');
    await dialog.getByLabel('Direction').selectOption('asc');
    await dialog.getByLabel('Records per page').fill('10');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();

    const rowTitles = page.locator('.dataviews-view-table tbody tr.dataviews-view-table__row button.is-link');
    const prevBtn = page.getByRole('button', { name: 'Previous page' });
    const nextBtn = page.getByRole('button', { name: 'Next page' });

    // Page 1: Task 01..Task 10.
    await expect(rowTitles).toHaveText(Array.from({ length: 10 }, (_, i) => `Task ${String(i + 1).padStart(2, '0')}`));
    await expect(page.locator('.dataviews-pagination')).toContainText('of 3');
    await expect(prevBtn).toBeDisabled();
    await expect(nextBtn).toBeEnabled();

    // Page 2: Task 11..Task 20.
    await nextBtn.click();
    await expect(rowTitles).toHaveText(Array.from({ length: 10 }, (_, i) => `Task ${String(i + 11).padStart(2, '0')}`));
    await expect(prevBtn).toBeEnabled();
    await expect(nextBtn).toBeEnabled();

    // Page 3: Task 21..Task 26.
    await nextBtn.click();
    await expect(rowTitles).toHaveText(Array.from({ length: 6 }, (_, i) => `Task ${String(i + 21).padStart(2, '0')}`));
    await expect(nextBtn).toBeDisabled();

    // Back to Page 2.
    await prevBtn.click();
    await expect(rowTitles).toHaveText(Array.from({ length: 10 }, (_, i) => `Task ${String(i + 11).padStart(2, '0')}`));
});

test('#58 changes page size in DataViews View options and paginates Board lanes independently', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Work Pipeline');
    for (let i = 1; i <= 12; i += 1) {
        await createRecord(site, db.id, `Todo ${String(i).padStart(2, '0')}`, { status: 'To do' });
    }
    for (let i = 1; i <= 3; i += 1) {
        await createRecord(site, db.id, `Done ${String(i).padStart(2, '0')}`, { status: 'Done' });
    }

    await site.api('PATCH', `/wp-mem/v1/databases/${db.id}/views/view_table`, {
        sort: [{ field: 'title', direction: 'asc' }],
        pageSize: 10,
    });
    await site.api('PATCH', `/wp-mem/v1/databases/${db.id}/views/view_board`, {
        sort: [{ field: 'title', direction: 'asc' }],
        pageSize: 5,
    });

    await openDatabase(page, site, db.id, 'Work Pipeline');
    await expect(tableBodyRows(page)).toHaveCount(10);
    await expect(page.getByRole('button', { name: 'Next page' })).toBeVisible();

    // Increase Items per page from 10 to 20 via DataViews 7.2 View options.
    await page.getByRole('button', { name: 'View options' }).click();
    const popover = page.locator('.dataviews-config__popover');
    await expect(popover).toBeVisible();
    await popover.getByRole('radio', { name: '20', exact: true }).click();
    await page.keyboard.press('Escape');

    await expect(tableBodyRows(page)).toHaveCount(15);
    await expect(page.locator('.dataviews-pagination')).toHaveCount(0);

    // Switch to Board view and verify independent per-lane pagination.
    await page.getByLabel('Saved view').selectOption({ label: 'Board' });
    const todoLane = page.locator('.wm-board section[aria-label="To do"]');
    const doneLane = page.locator('.wm-board section[aria-label="Done"]');

    await expect(todoLane.locator('h2')).toHaveText('To do (12)');
    await expect(todoLane.locator('.components-card')).toHaveCount(5);
    await expect(todoLane).toContainText('1 / 3');
    await expect(todoLane).toContainText('Todo 01');
    await expect(todoLane).not.toContainText('Todo 06');

    await expect(doneLane.locator('h2')).toHaveText('Done (3)');
    await expect(doneLane.locator('.components-card')).toHaveCount(3);
    await expect(doneLane.getByRole('button', { name: 'Next page' })).toHaveCount(0);

    await todoLane.getByRole('button', { name: 'Next page' }).click();
    await waitIdle(page);
    await expect(todoLane).toContainText('2 / 3');
    await expect(todoLane.locator('.components-card')).toHaveCount(5);
    await expect(todoLane).toContainText('Todo 06');
    await expect(todoLane).not.toContainText('Todo 01');
    await expect(doneLane.locator('.components-card')).toHaveCount(3);
});
