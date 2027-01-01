import { test, expect, emitWorkspaceEvent, saveEditor } from './fixtures.mjs';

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

function quickFilter(page, name) {
    return page.getByRole('group', { name: 'Quick filters' }).getByRole('button', { name, exact: true });
}

test('#749 Home opens personal assignments without inheriting a restrictive saved view', async ({ page, site }) => {
    const db = await createDb(site, 'Dispatch', { layout: 'calendar' });
    const mine = await createRecord(site, db.id, 'Arrange delivery', { owner: 1, status: 'Review' });
    await createRecord(site, db.id, 'Completed delivery', { owner: 1, status: 'Done' });
    await createRecord(site, db.id, 'Other delivery', { owner: 2, status: 'To do' });
    await site.api('PATCH', `/wp-mem/v1/databases/${db.id}/views/view_calendar`, {
        filters: [{ field: 'status', op: 'eq', value: 'Done' }],
    });
    const requests = [];
    page.on('request', (request) => {
        const url = new URL(request.url());
        if ((url.searchParams.get('rest_route') || url.pathname).endsWith('/databases/' + db.id)) requests.push(url);
    });
    await site.open(page);
    const home = page.locator('#wm-content');
    const toggle = home.getByRole('button', { name: 'My open assignments in Dispatch' });
    await expect(toggle).toBeVisible();
    expect(requests).toHaveLength(0);
    await toggle.press('Enter');
    const assignment = home.getByRole('button', { name: /Arrange delivery/ });
    await expect(assignment).toBeVisible();
    await expect(home).not.toContainText('Completed delivery');
    await expect(home).not.toContainText('Other delivery');
    await assignment.click();
    await expect(page).toHaveURL(new RegExp('#/read/' + mine.id + '$'));
    await expect(page.locator('.wm-record-properties')).toContainText('Review');
});

test('#749 Home keeps long assignments and pagination within a narrow screen', async ({ page, site }) => {
    const db = await createDb(site, 'Workshop' + 'A'.repeat(65));
    for (let n = 1; n <= 7; n++) {
        await createRecord(site, db.id, 'Review ' + n + ' ' + 'materials'.repeat(12), { owner: 1, status: 'In progress' });
    }
    await site.open(page);
    await page.setViewportSize({ width: 375, height: 720 });
    const assignments = page.locator('.wm-assignments');
    await assignments.getByRole('button', { name: /My open assignments in Workshop/ }).click();
    const rows = assignments.getByRole('button', { name: /^Review \d/ });
    await expect(rows).toHaveCount(6);
    const firstPage = await rows.allTextContents();
    expect(await assignments.evaluate((panel) => panel.scrollWidth <= panel.clientWidth)).toBe(true);
    const next = assignments.getByRole('button', { name: 'Next page' });
    const previous = assignments.getByRole('button', { name: 'Previous page' });
    await next.press('Enter');
    await expect(rows).toHaveCount(1);
    await expect(next).toBeFocused();
    await expect(next).toBeDisabled();
    expect(firstPage).not.toContain(await rows.textContent());
    await previous.press('Space');
    await expect(rows).toHaveText(firstPage);
    await expect(previous).toBeFocused();
});

test('#749 Home keeps keyboard paging through refresh and retry but clears results on lost access', async ({ page, site }) => {
    const db = await createDb(site, 'Dispatch');
    for (let n = 1; n <= 7; n++) await createRecord(site, db.id, 'Shipment ' + n, { owner: 1, status: 'Review' });
    await site.open(page);
    const panel = page.locator('.wm-assignments');
    await panel.getByRole('button', { name: /My open assignments/ }).click();
    const rows = panel.getByRole('button', { name: /^Shipment/ });
    const next = panel.getByRole('button', { name: 'Next page' });
    const previous = panel.getByRole('button', { name: 'Previous page' });
    await expect(rows).toHaveCount(6);
    const firstPage = await rows.allTextContents();
    const matches = (url) => (url.searchParams.get('rest_route') || url.pathname).endsWith('/databases/' + db.id);
    const started = Promise.withResolvers();
    const release = Promise.withResolvers();
    await page.route(matches, async (route) => {
        started.resolve();
        await release.promise;
        await route.fulfill({ status: 503, json: { message: 'Page unavailable.', data: { status: 503 } } });
    }, { times: 1 });
    await next.press('Enter');
    await started.promise;
    try {
        await expect(next).toBeFocused();
        await expect(next).toBeDisabled();
        await expect(rows).toHaveText(firstPage);
    } finally {
        release.resolve();
    }
    await expect(panel).toContainText('Page unavailable.');
    await expect(rows).toHaveText(firstPage);
    await expect(next).toBeFocused();
    await next.press('Enter');
    await expect(rows).toHaveCount(1);
    await expect(panel).not.toContainText('Page unavailable.');
    await previous.focus();
    const refreshed = page.waitForResponse((response) => matches(new URL(response.url())));
    await emitWorkspaceEvent(page, 'pages-changed');
    await refreshed;
    await expect(rows).toHaveCount(1);
    await expect(previous).toBeFocused();
    await page.route(matches, (route) => route.fulfill({
        status: 403, json: { code: 'rest_forbidden', message: 'Access denied.', data: { status: 403 } },
    }), { times: 1 });
    await previous.press('Enter');
    await expect(panel).toContainText('Access denied.');
    await expect(rows).toHaveCount(0);
    await expect(next).toHaveCount(0);
});

test('#749 Home recovers from an empty later page and a shrinking assignment list', async ({ page, site }) => {
    const db = await createDb(site, 'Dispatch');
    const jobs = [];
    for (let n = 1; n <= 7; n++) jobs.push(await createRecord(site, db.id, 'Job ' + n, { owner: 1, status: 'Review' }));
    await site.open(page);
    const panel = page.locator('.wm-assignments');
    await panel.getByRole('button', { name: /My open assignments/ }).click();
    const rows = panel.getByRole('button', { name: /^Job/ });
    const next = panel.getByRole('button', { name: 'Next page' });
    await expect(rows).toHaveCount(6);
    const matches = (url) => (url.searchParams.get('rest_route') || url.pathname).endsWith('/databases/' + db.id);
    await page.route((url) => matches(url) && url.searchParams.get('page') === '2', async (route) => {
        const response = await route.fetch();
        await route.fulfill({ response, json: { ...await response.json(), records: [] } });
    }, { times: 1 });
    const recovered = page.waitForResponse((response) => {
        const url = new URL(response.url());
        return matches(url) && url.searchParams.get('page') === '1';
    }, { timeout: 8000 });
    await next.press('Enter');
    await recovered;
    await expect(rows).toHaveCount(6);
    await expect(next).toBeEnabled();
    await expect(next).toBeFocused();
    const job = jobs[0];
    await site.api('PATCH', `/wp-mem/v1/databases/${db.id}/records/${job.id}`, {
        revision: job.revision, fields: { status: 'Done' },
    });
    await next.press('Enter');
    await expect(next).toHaveCount(0);
    await expect(rows).toHaveCount(6);
    await expect(rows.first()).toBeFocused();
    await expect(panel).not.toContainText('No open assignments');
});

test('#749 Home checks the viewer and recovers from a failed assignment query without exposing private work', async ({ site }) => {
    const db = await createDb(site, 'Tasks', { visibility: 'workspace' });
    await createDb(site, 'Private projects', { visibility: 'private' });
    await createRecord(site, db.id, 'Hidden request', { owner: 3, status: 'To do' }, { visibility: 'private' });
    await createRecord(site, db.id, 'Other owner', { owner: 1, status: 'To do' });
    const reader = await site.login('reader');
    await reader.route(
        (url) => (url.searchParams.get('rest_route') || url.pathname).endsWith('/databases/' + db.id),
        (route) => route.fulfill({ status: 503, json: { message: 'Please retry assignments.' } }),
        { times: 1 }
    );
    await site.open(reader);
    const home = reader.locator('#wm-content');
    const toggle = home.getByRole('button', { name: 'My open assignments in Tasks' });
    await toggle.click();
    await expect(home).toContainText('Please retry assignments.');
    await home.getByRole('button', { name: 'Retry' }).click();
    await expect(home).toContainText('No open assignments');
    await expect(home).not.toContainText('Private projects');
    await expect(home).not.toContainText('Hidden request');
    await toggle.click();
    await createRecord(site, db.id, 'Confirm schedule', { owner: 3, status: 'To do' });
    await toggle.click();
    await expect(home).toContainText('Confirm schedule');
    await expect(home).not.toContainText('Hidden request');
    await expect(home).not.toContainText('Other owner');
});

for (const layout of ['table', 'board']) {
    test(`#753 names both search scopes before typing in a ${layout} view`, async ({ page, site }) => {
        const db = await createDb(site, 'Bookings', { layout });
        await createRecord(site, db.id, 'West wing');
        await createRecord(site, db.id, 'North hall');
        await openDatabase(page, site, db.id, db.title);
        const workspace = page.locator('#wm-sidebar').getByRole('button', { name: 'Search workspace', exact: true });
        const records = page.locator('.wm-database').getByRole('searchbox', { name: 'Search records', exact: true });
        await expect(workspace).toHaveText('Search workspace');
        await expect(records).toHaveAttribute('placeholder', 'Search records');
        await records.fill('West wing');
        await expect(page.locator('.wm-database')).not.toContainText('North hall');
        await expect(page.locator('.wm-database')).toContainText('West wing');
        await workspace.click();
        const dialog = page.getByRole('dialog', { name: 'Search workspace' });
        await expect(dialog).toContainText('pages, posts and comments');
        await expect(dialog.getByRole('searchbox')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(records).toHaveValue('West wing');
    });
}

test('#755 keyboard users can see, apply and clear My open items without opening a menu', async ({ page, site }) => {
    const db = await createDb(site, 'Tasks');
    await createRecord(site, db.id, 'My task', { owner: 1, status: 'Review' });
    await createRecord(site, db.id, 'Their task', { owner: 2, status: 'To do' });
    await openDatabase(page, site, db.id, db.title);
    const mine = quickFilter(page, 'My open items');
    await expect(mine).toHaveAttribute('aria-pressed', 'false');
    await mine.press('Space');
    await expect(mine).toHaveAttribute('aria-pressed', 'true');
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(tableBodyRows(page)).toContainText('My task');
    await expect(mine).toBeFocused();
    await mine.press('Enter');
    await expect(mine).toHaveAttribute('aria-pressed', 'false');
    await expect(tableBodyRows(page)).toHaveCount(2);
});

test('#755 extra presets remain selectable and share one active choice with the shortcuts', async ({ page, site }) => {
    const db = await createDb(site, 'Tasks');
    await createRecord(site, db.id, 'Open work', { owner: 1, status: 'To do' });
    await createRecord(site, db.id, 'Closed work', { owner: 2, status: 'Done' });
    for (const status of ['Review', 'In progress', 'Done']) {
        await site.post(`/wp-mem/v1/databases/${db.id}/presets`, {
            name: 'Only ' + status, visibility: 'shared', filters: [{ field: 'status', op: 'eq', value: status }],
        });
    }
    await openDatabase(page, site, db.id, db.title);
    const mine = quickFilter(page, 'My open items');
    const more = page.getByLabel('More quick filters');
    await page.setViewportSize({ width: 375, height: 720 });
    await mine.click();
    await expect(tableBodyRows(page)).toHaveCount(1);
    await more.selectOption({ label: 'Only Done' });
    await expect(mine).toHaveAttribute('aria-pressed', 'false');
    await expect(tableBodyRows(page)).toContainText('Closed work');
    await mine.click();
    await expect(more).toHaveValue('');
    await expect(tableBodyRows(page)).toContainText('Open work');
    expect(await page.locator('.wm-db-controls').evaluate((controls) => controls.scrollWidth <= controls.clientWidth)).toBe(true);
});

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

    await openDatabase(page, site, db.id, 'Sprint Tasks');
    await page.getByLabel('Saved view').selectOption({ label: 'Grouped by status' });
    await expect(page.locator('.dataviews-view-table__group-header-cell')).toHaveCount(3);
    await expect(
        page
            .locator('.dataviews-view-table tbody')
            .filter({ hasText: 'Status: In progress' })
            .locator('tr.dataviews-view-table__row button[type="button"].is-link')
    ).toHaveText(['Ship dark mode', 'Fix auth bug']);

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

    await openDbOption(page, 'New view');
    let dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Gallery overview');
    await dialog.getByLabel('Layout').selectOption('grid');
    await dialog.getByLabel('Visibility').selectOption('shared');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.dataviews-view-grid')).toBeVisible();

    await openDbOption(page, 'New view');
    dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Admin scratchpad');
    await dialog.getByLabel('Layout').selectOption('list');
    await dialog.getByLabel('Visibility').selectOption('private');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.dataviews-view-list')).toBeVisible();

    let editorPage;
    await test.step('Editor sees shared view, does not see admin\'s private view, and can render Gallery layout.', async () => {
        editorPage = await site.login('editor');
        await openDatabase(editorPage, site, db.id, 'Team Roadmap');
        const editorViewOptions = await editorPage.getByLabel('Saved view').locator('option').allTextContents();
        expect(editorViewOptions).toContain('Gallery overview');
        expect(editorViewOptions).not.toContain('Admin scratchpad');

        await editorPage.getByLabel('Saved view').selectOption({ label: 'Gallery overview' });
        await expect(editorPage.locator('.dataviews-view-grid')).toBeVisible();
        await expect(editorPage.locator('.dataviews-view-grid')).toContainText('Launch v1');
        await expect(editorPage.locator('.dataviews-view-grid')).toContainText('Launch v2');

    });
    let confirm;
    await test.step('Admin deletes the private view; records stay intact.', async () => {
        await openDbOption(page, 'Delete view');
        confirm = page.getByRole('dialog', { name: 'Delete view?' });
        await expect(confirm).toContainText('Admin scratchpad');
        await confirm.getByRole('button', { name: 'Delete' }).click();
        await expect(confirm).toBeHidden();

        const adminViewOptions = await page.getByLabel('Saved view').locator('option').allTextContents();
        expect(adminViewOptions).not.toContain('Admin scratchpad');
        await expect(page.locator('.wm-database')).toContainText('Launch v1');
        await expect(page.locator('.wm-database')).toContainText('Launch v2');
    });
});

test('#49 formats owner group labels, preserves multi-sort rules, gates non-owner visibility, and explains personal overrides', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Delivery Queue');
    await createRecord(site, db.id, 'Alpha low', { owner: 1, status: 'In progress', priority: 1 });
    await createRecord(site, db.id, 'Beta high', { owner: 1, status: 'In progress', priority: 9 });
    await createRecord(site, db.id, 'Gamma todo', { owner: 1, status: 'To do', priority: 5 });
    await createRecord(site, db.id, 'Editor task', { owner: 2, status: 'In progress', priority: 3 });
    await createRecord(site, db.id, 'Unowned item', { owner: null, status: 'To do', priority: 2 });

    await openDatabase(page, site, db.id, 'Delivery Queue');

    await openDbOption(page, 'New view');
    let dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('Owner multi-sort');
    await dialog.getByRole('button', { name: 'Sort and group' }).click();
    await dialog.getByLabel('Sort by').selectOption('status');
    await dialog.getByLabel('Direction').selectOption('asc');
    await dialog.getByRole('button', { name: 'Add sort' }).click();
    await dialog.getByLabel('Then by').selectOption('priority');
    await dialog.getByLabel('Then order').selectOption('desc');
    await dialog.getByLabel('Group by').selectOption('owner');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();

    await test.step('Group headings show WordPress display names and Unassigned rather than numeric IDs.', async () => {
        const groupHeaders = page.locator('.dataviews-view-table__group-header-cell');
        await expect(groupHeaders).toHaveCount(3);
        await expect(groupHeaders.filter({ hasText: 'Owner: admin' })).toBeVisible();
        await expect(groupHeaders.filter({ hasText: 'Owner: editor' })).toBeVisible();
        await expect(groupHeaders.filter({ hasText: 'Owner: Unassigned' })).toBeVisible();
        await expect(groupHeaders.filter({ hasText: /^Owner: [12]$/ })).toHaveCount(0);

        const adminRows = page
            .locator('.dataviews-view-table tbody')
            .filter({ hasText: 'Owner: admin' })
            .locator('tr.dataviews-view-table__row button[type="button"].is-link');
        await expect(adminRows).toHaveText(['Beta high', 'Alpha low', 'Gamma todo']);

    });
    await test.step('Edit primary sort direction and confirm the secondary Priority rule stays intact after reload.', async () => {
        await openDbOption(page, 'Edit view');
        dialog = page.getByRole('dialog', { name: 'Edit view' });
        await dialog.getByRole('button', { name: 'Sort and group' }).click();
        await expect(dialog.getByLabel('Sort by')).toHaveValue('status');
        await expect(dialog.getByLabel('Then by')).toHaveValue('priority');
        await expect(dialog.getByLabel('Then order')).toHaveValue('desc');
        await dialog.getByLabel('Direction').selectOption('desc');
        await dialog.getByRole('button', { name: 'Save view' }).click();
        await expect(dialog).toBeHidden();

        await openDatabase(page, site, db.id, 'Delivery Queue');
        await page.getByLabel('Saved view').selectOption({ label: 'Owner multi-sort' });
        await expect(
            page
                .locator('.dataviews-view-table tbody')
                .filter({ hasText: 'Owner: admin' })
                .locator('tr.dataviews-view-table__row button[type="button"].is-link')
        ).toHaveText(['Gamma todo', 'Beta high', 'Alpha low']);

        await openDbOption(page, 'Edit view');
        dialog = page.getByRole('dialog', { name: 'Edit view' });
        await dialog.getByRole('button', { name: 'Sort and group' }).click();
        await expect(dialog.getByLabel('Sort by')).toHaveValue('status');
        await expect(dialog.getByLabel('Direction')).toHaveValue('desc');
        await expect(dialog.getByLabel('Then by')).toHaveValue('priority');
        await expect(dialog.getByLabel('Then order')).toHaveValue('desc');
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();

    });
    let editorPage;
    await test.step('Non-owner editor sees the same saved order, cannot choose Private, and editing keeps other views untouched.', async () => {
        editorPage = await site.login('editor');
        await openDatabase(editorPage, site, db.id, 'Delivery Queue');
        await editorPage.getByLabel('Saved view').selectOption({ label: 'Owner multi-sort' });
        await expect(
            editorPage
                .locator('.dataviews-view-table tbody')
                .filter({ hasText: 'Owner: admin' })
                .locator('tr.dataviews-view-table__row button[type="button"].is-link')
        ).toHaveText(['Gamma todo', 'Beta high', 'Alpha low']);

        await openDbOption(editorPage, 'Edit view');
        const editorDialog = editorPage.getByRole('dialog', { name: 'Edit view' });
        await expect(editorDialog.getByLabel('Visibility')).toBeDisabled();
        await expect(editorDialog.getByLabel('Visibility').locator('option[value="private"]')).toBeDisabled();
        await expect(editorDialog).toContainText('Only the view owner can make a shared view private.');
        await editorDialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(editorDialog).toBeHidden();

    });
    let popover;
    await test.step('Personal overrides via DataViews explain that personal settings take precedence until Reset view.', async () => {
        await page.getByRole('button', { name: 'View options' }).click();
        popover = page.locator('.dataviews-config__popover');
        await expect(popover).toBeVisible();
        await popover.locator('.dataviews-view-config__properties').getByText('Priority', { exact: true }).click();
        await page.keyboard.press('Escape');

        await expect(page.locator('.wm-view-overrides-note')).toContainText('Personal settings override saved view changes');
        await openDbOption(page, 'Edit view');
        dialog = page.getByRole('dialog', { name: 'Edit view' });
        await expect(dialog).toContainText('Personal view settings on this device take precedence');
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await page.getByRole('button', { name: 'Reset view' }).click();
        await expect(page.locator('.wm-view-overrides-note')).toHaveCount(0);
    });
});

test('#50 filters records using DataViews typed operators for number and date fields', async ({ page, site }) => {
    const db = await createDb(site, 'Deliverables');
    await createRecord(site, db.id, 'Alpha spec', { priority: 2, due_date: '2026-05-05', status: 'To do' });
    await createRecord(site, db.id, 'Beta rollout', { priority: 8, due_date: '2026-05-12', status: 'In progress' });
    await createRecord(site, db.id, 'Gamma audit', { priority: 5, due_date: '2026-05-20', status: 'Review' });
    await createRecord(site, db.id, 'Delta archive', { priority: 10, due_date: '2026-06-01', status: 'Done' });

    await openDatabase(page, site, db.id, 'Deliverables');
    await expect(tableBodyRows(page)).toHaveCount(4);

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

test('#50 supports multi-status DataViews filters, false boolean round-trip, relation picker, and saved filter indicator', async ({
    page,
    site,
}) => {
    const projects = await createDb(site, 'Filter Projects');
    const sailing = await createRecord(site, projects.id, 'Sailing', { status: 'In progress' });
    const secret = await createRecord(site, projects.id, 'Secret Pier', { status: 'To do' }, { visibility: 'private' });

    const db = await createDb(site, 'Typed Filter Tracker', {
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'In progress', 'Review', 'Done'], default: 'To do' },
            { id: 'approved', name: 'Approved', type: 'boolean', options: [], default: false },
            { id: 'project', name: 'Project', type: 'relation', targetDb: projects.id },
        ],
    });
    await createRecord(site, db.id, 'Unapproved sailing todo', { status: 'To do', approved: false, project: [sailing.id] });
    await createRecord(site, db.id, 'Approved sailing progress', { status: 'In progress', approved: true, project: [sailing.id] });
    await createRecord(site, db.id, 'Unapproved secret review', { status: 'Review', approved: false, project: [secret.id] });
    await createRecord(site, db.id, 'Done item', { status: 'Done', approved: true, project: [] });

    await openDatabase(page, site, db.id, 'Typed Filter Tracker');
    await expect(tableBodyRows(page)).toHaveCount(4);

    let filterPopover;
    await test.step('Status -> Includes in standard DataViews bar allows selecting multiple statuses without replacing the first.', async () => {
        await page.getByRole('button', { name: 'Add filter' }).click();
        await page.getByRole('menuitem', { name: 'Status' }).click();
        filterPopover = page.locator('.dataviews-filters__summary-popover');
        await expect(filterPopover).toBeVisible();
        await filterPopover.getByRole('option', { name: 'To do' }).click();
        await filterPopover.getByRole('option', { name: 'In progress' }).click();
        await page.keyboard.press('Escape');

        await expect(tableBodyRows(page)).toHaveCount(2);
        await expect(page.locator('.dataviews-view-table')).toContainText('Unapproved sailing todo');
        await expect(page.locator('.dataviews-view-table')).toContainText('Approved sailing progress');
        await expect(page.locator('.dataviews-view-table')).not.toContainText('Done item');

        await page.getByRole('button', { name: 'Reset view' }).click();
        await expect(tableBodyRows(page)).toHaveCount(4);

    });
    let dialog;
    await test.step('Save a view with false boolean rule and accessible relation picker; verify toolbar indicator and reopen state.', async () => {
        await openDbOption(page, 'New view');
        dialog = page.getByRole('dialog', { name: 'New view' });
        await dialog.getByLabel('View name').fill('Unapproved Sailing');
        await dialog.getByRole('button', { name: 'Saved filters' }).click();

        await dialog.getByRole('button', { name: 'Add filter' }).click();
        await dialog.getByLabel('Property').first().selectOption('approved');
        await dialog.getByLabel('Condition').first().selectOption('eq');
        await expect(dialog.getByRole('checkbox', { name: 'Approved' })).not.toBeChecked();

        await dialog.getByRole('button', { name: 'Add filter' }).click();
        await dialog.getByLabel('Property').nth(1).selectOption('project');
        await dialog.getByLabel('Condition').nth(1).selectOption('contains');
        const relPicker = dialog.getByRole('combobox', { name: 'Project' });
        await expect(relPicker.locator(`option[value="${sailing.id}"]`)).toBeAttached();
        await relPicker.selectOption({ label: 'Sailing' });

        await dialog.getByRole('button', { name: 'Save view' }).click();
        await expect(dialog).toBeHidden();

    });
    let summary;
    await test.step('Active saved filters are clearly visible in the toolbar and narrow rows accurately.', async () => {
        summary = page.locator('.wm-saved-filters');
        await expect(summary).toBeVisible();
        await expect(summary).toContainText('Saved filters (2)');
        await expect(summary).toContainText('Approved is No');
        await expect(summary).toContainText('Project contains Sailing');
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Unapproved sailing todo');

    });
    await test.step('Reload and reopen Edit view: false boolean checkbox stays unchecked and relation picker keeps Sailing.', async () => {
        await openDatabase(page, site, db.id, 'Typed Filter Tracker');
        await page.getByLabel('Saved view').selectOption({ label: 'Unapproved Sailing' });
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Unapproved sailing todo');
        await expect(page.locator('.wm-saved-filters')).toContainText('Approved is No');

        await openDbOption(page, 'Edit view');
        dialog = page.getByRole('dialog', { name: 'Edit view' });
        await dialog.getByRole('button', { name: 'Saved filters' }).click();
        await expect(dialog.getByRole('checkbox', { name: 'Approved' })).not.toBeChecked();
        await expect(dialog.getByRole('combobox', { name: 'Project' })).toHaveValue(String(sailing.id));
        await dialog.getByRole('button', { name: 'Cancel' }).click();

    });
    let readerPage;
    let readerDialog;
    await test.step('Reader\'s relation picker only shows accessible records and never lists Secret Pier.', async () => {
        readerPage = await site.login('reader');
        await openDatabase(readerPage, site, db.id, 'Typed Filter Tracker');
        await readerPage.getByRole('button', { name: 'Advanced filters' }).click();
        readerDialog = readerPage.getByRole('dialog', { name: 'Advanced filters' });
        await readerDialog.getByRole('button', { name: 'Add filter' }).click();
        await readerDialog.getByLabel('Property').first().selectOption('project');
        const readerPicker = readerDialog.getByRole('combobox', { name: 'Project' });
        await expect(readerPicker.locator(`option[value="${sailing.id}"]`)).toBeAttached();
        const pickerLabels = await readerPicker.locator('option').allTextContents();
        expect(pickerLabels).toContain('Sailing');
        expect(pickerLabels).not.toContain('Secret Pier');
    });
});

test('#51 applies the built-in My open items quick filter in one click per viewer', async ({ page, site }) => {
    const db = await createDb(site, 'Action Items');
    await createRecord(site, db.id, 'Admin open task', { owner: 1, status: 'In progress' });
    await createRecord(site, db.id, 'Admin finished task', { owner: 1, status: 'Done' });
    await createRecord(site, db.id, 'Editor open task', { owner: 2, status: 'To do' });

    await openDatabase(page, site, db.id, 'Action Items');
    await expect(tableBodyRows(page)).toHaveCount(3);

    await quickFilter(page, 'My open items').click();
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Admin open task');

    await quickFilter(page, 'My open items').click();
    await expect(tableBodyRows(page)).toHaveCount(3);

    await test.step('The same quick filter evaluates relative to the signed-in editor.', async () => {
        const editorPage = await site.login('editor');
        await openDatabase(editorPage, site, db.id, 'Action Items');
        await expect(tableBodyRows(editorPage)).toHaveCount(3);
        await quickFilter(editorPage, 'My open items').click();
        await expect(tableBodyRows(editorPage)).toHaveCount(1);
        await expect(editorPage.locator('.dataviews-view-table')).toContainText('Editor open task');
    });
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

    await test.step('Reload: ad-hoc filters clear, saved quick filter stays available and applies in one click.', async () => {
        await openDatabase(page, site, db.id, 'Triage Queue');
        await expect(tableBodyRows(page)).toHaveCount(3);
        await quickFilter(page, 'Urgent items').click();
        await expect(tableBodyRows(page)).toHaveCount(2);
        await expect(page.locator('.dataviews-view-table')).toContainText('Checkout timeout');
        await expect(page.locator('.dataviews-view-table')).toContainText('Payment retry');
        await expect(page.locator('.dataviews-view-table')).not.toContainText('Copy polish');
    });
});

test('#51 saves current DataViews filters as a preset, edits, deletes, and preserves base view and private presets across reload', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Sprint Preset Board');
    await createRecord(site, db.id, 'High ready', { status: 'To do', priority: 9 });
    await createRecord(site, db.id, 'High active', { status: 'In progress', priority: 8 });
    await createRecord(site, db.id, 'High done', { status: 'Done', priority: 7 });
    await createRecord(site, db.id, 'Low ready', { status: 'To do', priority: 1 });

    const baseView = await site.post(`/wp-mem/v1/databases/${db.id}/views`, {
        name: 'Priority Base',
        layout: 'table',
        visibility: 'shared',
        filters: [{ field: 'priority', op: 'gte', value: '5' }],
    });

    await openDatabase(page, site, db.id, 'Sprint Preset Board');
    await page.getByLabel('Saved view').selectOption(baseView.view.id);
    await expect(tableBodyRows(page)).toHaveCount(3);
    await expect(page.locator('.wm-saved-filters')).toContainText('Priority >= 5');

    let dialog;
    await test.step('Filter in the standard DataViews filter bar and save those compatible filters as a quick filter preset.', async () => {
        await page.getByRole('button', { name: 'Add filter' }).click();
        await page.getByRole('menuitem', { name: 'Status' }).click();
        const filterPopover = page.locator('.dataviews-filters__summary-popover');
        await expect(filterPopover).toBeVisible();
        await filterPopover.getByRole('option', { name: 'To do' }).click();
        await filterPopover.getByRole('option', { name: 'In progress' }).click();
        await page.keyboard.press('Escape');
        await expect(tableBodyRows(page)).toHaveCount(2);

        await page.getByRole('button', { name: 'Save quick filter' }).click();
        dialog = page.getByRole('dialog', { name: 'New quick filter' });
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Preset name').fill('Active work');
        await dialog.getByRole('button', { name: 'Save quick filter' }).click();
        await expect(dialog).toBeHidden();

    });
    await test.step('Reload onto Priority Base: saved quick filter applies in one click and composes with Priority >= 5.', async () => {
        await openDatabase(page, site, db.id, 'Sprint Preset Board');
        await page.getByLabel('Saved view').selectOption(baseView.view.id);
        await expect(tableBodyRows(page)).toHaveCount(3);
        await quickFilter(page, 'Active work').click();
        await expect(tableBodyRows(page)).toHaveCount(2);
        await expect(page.locator('.dataviews-view-table')).toContainText('High ready');
        await expect(page.locator('.dataviews-view-table')).toContainText('High active');

        await page.getByRole('button', { name: 'Edit quick filter' }).click();
        dialog = page.getByRole('dialog', { name: 'Edit quick filter' });
        await expect(dialog.getByLabel('Preset name')).toHaveValue('Active work');
        await dialog.getByLabel('Preset name').fill('In progress focus');
        await dialog.getByLabel('Condition').first().selectOption('eq');
        await dialog.getByLabel('Status').selectOption('In progress');
        await dialog.getByRole('button', { name: 'Save quick filter' }).click();
        await expect(dialog).toBeHidden();

        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('High active');
        await expect(page.locator('.wm-saved-filters')).toContainText('Priority >= 5');

    });
    let readerPage;
    await test.step('Reader cannot edit/delete shared preset, can create own private preset, invisible to admin.', async () => {
        readerPage = await site.login('reader');
        await openDatabase(readerPage, site, db.id, 'Sprint Preset Board');
        await readerPage.getByLabel('Saved view').selectOption(baseView.view.id);
        await quickFilter(readerPage, 'In progress focus').click();
        await expect(tableBodyRows(readerPage)).toHaveCount(1);
        await expect(readerPage.getByRole('button', { name: 'Edit quick filter' })).toHaveCount(0);
        await expect(readerPage.getByRole('button', { name: 'Delete quick filter' })).toHaveCount(0);

        await openDbOption(readerPage, 'New quick filter');
        const readerDialog = readerPage.getByRole('dialog', { name: 'New quick filter' });
        await readerDialog.getByLabel('Preset name').fill('Reader Only Todo');
        await expect(readerDialog.getByLabel('Visibility')).toBeDisabled();
        await expect(readerDialog.getByLabel('Visibility')).toHaveValue('private');
        await readerDialog.getByRole('button', { name: 'Add filter' }).click();
        await readerDialog.getByLabel('Property').first().selectOption('status');
        await readerDialog.getByLabel('Condition').first().selectOption('eq');
        await readerDialog.getByLabel('Status').selectOption('To do');
        await readerDialog.getByRole('button', { name: 'Save quick filter' }).click();
        await expect(readerDialog).toBeHidden();
        await expect(tableBodyRows(readerPage)).toHaveCount(1);
        await expect(readerPage.locator('.dataviews-view-table')).toContainText('High ready');

    });
    let confirm;
    await test.step('Admin reloads: sees renamed shared preset (not reader\'s private preset), deletes it, and base view restores.', async () => {
        await openDatabase(page, site, db.id, 'Sprint Preset Board');
        await page.getByLabel('Saved view').selectOption(baseView.view.id);
        await expect(quickFilter(page, 'In progress focus')).toBeVisible();
        await expect(quickFilter(page, 'Reader Only Todo')).toHaveCount(0);

        await quickFilter(page, 'In progress focus').click();
        await expect(tableBodyRows(page)).toHaveCount(1);
        await page.getByRole('button', { name: 'Delete quick filter' }).click();
        confirm = page.getByRole('dialog', { name: 'Delete quick filter?' });
        await expect(confirm).toContainText('In progress focus');
        await confirm.getByRole('button', { name: 'Delete' }).click();
        await expect(confirm).toBeHidden();

    });
    await test.step('Base view rows return and deleted preset stays gone after reload, while reader\'s private preset survives.', async () => {
        await expect(tableBodyRows(page)).toHaveCount(3);
        await expect(page.locator('.wm-saved-filters')).toContainText('Priority >= 5');
        await openDatabase(page, site, db.id, 'Sprint Preset Board');
        await expect(quickFilter(page, 'In progress focus')).toHaveCount(0);

        await openDatabase(readerPage, site, db.id, 'Sprint Preset Board');
        await expect(quickFilter(readerPage, 'Reader Only Todo')).toBeVisible();
    });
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

    await test.step('Default Table view remains unaffected and still shows Notes and Tags.', async () => {
        await page.getByLabel('Saved view').selectOption({ label: 'Table' });
        await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toBeVisible();
        await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toBeVisible();
        await expect(page.locator('.dataviews-view-table')).toContainText('Verify checksums');

        await openDatabase(page, site, db.id, 'Release Tracker');
        await page.getByLabel('Saved view').selectOption({ label: 'Compact summary' });
        await expect(tableHeaders(page).filter({ hasText: 'Status' })).toBeVisible();
        await expect(tableHeaders(page).filter({ hasText: 'Notes' })).toHaveCount(0);
        await expect(tableHeaders(page).filter({ hasText: 'Tags' })).toHaveCount(0);
    });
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

    await test.step('Matches title in current database without leaking matching record from Marketing database.', async () => {
        await searchInput.fill('billing');
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Deploy billing service');
        await expect(page.locator('.dataviews-view-table')).not.toContainText('Deploy billing newsletter');

        await searchInput.fill('cloudflare');
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Audit DNS records');

        await searchInput.fill('webhook retry');
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Deploy billing service');
    });
});

test('#53 combines database search with active filters and clears cleanly', async ({ page, site }) => {
    const db = await createDb(site, 'Launch Checklist');
    await createRecord(site, db.id, 'Release alpha', { status: 'In progress' });
    await createRecord(site, db.id, 'Release beta', { status: 'Done' });
    await createRecord(site, db.id, 'Design alpha', { status: 'In progress' });

    await openDatabase(page, site, db.id, 'Launch Checklist');
    await expect(tableBodyRows(page)).toHaveCount(3);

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

    await test.step('Clearing search restores the filtered set without dropping the active status filter.', async () => {
        await searchInput.fill('');
        await expect(tableBodyRows(page)).toHaveCount(2);
        await expect(page.locator('.dataviews-view-table')).toContainText('Release alpha');
        await expect(page.locator('.dataviews-view-table')).toContainText('Design alpha');
        await expect(page.locator('.dataviews-view-table')).not.toContainText('Release beta');
    });
});

test('#53 searches records by visible related project title and person display name while hiding private targets', async ({
    page,
    site,
}) => {
    const projects = await createDb(site, 'Search Projects');
    const sailing = await createRecord(site, projects.id, 'Sailing', { status: 'In progress' });
    const vault = await createRecord(site, projects.id, 'VaultHarbor', { status: 'In progress' }, { visibility: 'private' });

    const db = await createDb(site, 'Dock Tasks', {
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'], default: 'To do' },
            { id: 'owner', name: 'Owner', type: 'person', options: [], default: null },
            { id: 'project', name: 'Project', type: 'relation', targetDb: projects.id },
        ],
    });
    await createRecord(
        site,
        db.id,
        'Aster',
        { owner: 1, project: [sailing.id] },
        { content: '<!-- wp:paragraph --><p>Hull preparation notes.</p><!-- /wp:paragraph -->' }
    );
    await createRecord(
        site,
        db.id,
        'Bay',
        { owner: 2, project: [sailing.id, vault.id] },
        { content: '<!-- wp:paragraph --><p>Mooring line checklist.</p><!-- /wp:paragraph -->' }
    );
    await createRecord(
        site,
        db.id,
        'Pier',
        { owner: null, project: [] },
        { content: '<!-- wp:paragraph --><p>Standalone dock inspection.</p><!-- /wp:paragraph -->' }
    );

    await openDatabase(page, site, db.id, 'Dock Tasks');
    await expect(tableBodyRows(page)).toHaveCount(3);

    const searchInput = page.locator('.dataviews-search input[type="search"]');

    await searchInput.fill('Pier');
    await expect(tableBodyRows(page)).toHaveCount(1);
    await expect(page.locator('.dataviews-view-table')).toContainText('Pier');

    await test.step('Match by visible related project name (absent from source title and body).', async () => {
        await searchInput.fill('Sailing');
        await expect(tableBodyRows(page)).toHaveCount(2);
        await expect(page.locator('.dataviews-view-table')).toContainText('Aster');
        await expect(page.locator('.dataviews-view-table')).toContainText('Bay');

        await searchInput.fill('editor');
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Bay');

        await searchInput.fill('Hull preparation');
        await expect(tableBodyRows(page)).toHaveCount(1);
        await expect(page.locator('.dataviews-view-table')).toContainText('Aster');

        await searchInput.fill('');
        await expect(tableBodyRows(page)).toHaveCount(3);

        await site.api('PATCH', `/wp-mem/v1/databases/${projects.id}/records/${sailing.id}`, {
            revision: sailing.revision,
            title: 'HarborWay',
        });
        await openDatabase(page, site, db.id, 'Dock Tasks');
        const refreshedSearch = page.locator('.dataviews-search input[type="search"]');
        await refreshedSearch.fill('HarborWay');
        await expect(tableBodyRows(page)).toHaveCount(2);
        await refreshedSearch.fill('Sailing');
        await expect(tableBodyRows(page)).toHaveCount(0);

    });
    let readerPage;
    await test.step('Subscriber cannot match the private related project VaultHarbor, and totals stay zero.', async () => {
        readerPage = await site.login('reader');
        await openDatabase(readerPage, site, db.id, 'Dock Tasks');
        const readerSearch = readerPage.locator('.dataviews-search input[type="search"]');
        await readerSearch.fill('VaultHarbor');
        await expect(tableBodyRows(readerPage)).toHaveCount(0);
        await readerSearch.fill('HarborWay');
        await expect(tableBodyRows(readerPage)).toHaveCount(2);
        await readerSearch.fill('');
        await expect(tableBodyRows(readerPage)).toHaveCount(3);
    });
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

    await page.getByRole('button', { name: 'Finalize rollout', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Edit properties' })).toBeVisible();
    await page.getByRole('button', { name: 'Edit properties' }).click();

    const editDialog = page.getByRole('dialog', { name: 'Edit properties' });
    const projectSelect = editDialog.getByLabel('Project');
    await expect(projectSelect.locator(`option[value="${atlas.id}"]`)).toBeAttached();
    await projectSelect.selectOption(String(atlas.id));
    await editDialog.getByRole('button', { name: 'Save' }).click();
    await expect(editDialog).toBeHidden();

    await expect(page.locator('#wm-content')).toContainText('Atlas Launch');
    await site.open(page, `read/${rollout.id}`);
    await expect(page.locator('#wm-content')).toContainText('Atlas Launch');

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

test('#54 opens linked targets by keyboard, reflects renames by stable ID and preserves hidden links on collaborator edits', async ({
    page,
    site,
}) => {
    const tasks = await createDb(site, 'Launch Tasks');
    const taskAlpha = await createRecord(
        site,
        tasks.id,
        'Build header nav',
        { status: 'To do' },
        { content: '<!-- wp:paragraph --><p>Header navigation specs.</p><!-- /wp:paragraph -->' }
    );
    const taskBeta = await createRecord(
        site,
        tasks.id,
        'QA checkout flow',
        { status: 'To do' },
        { content: '<!-- wp:paragraph --><p>Checkout test cases.</p><!-- /wp:paragraph -->' }
    );
    const taskGamma = await createRecord(
        site,
        tasks.id,
        'Publish changelog',
        { status: 'To do' },
        { content: '<!-- wp:paragraph --><p>Changelog draft.</p><!-- /wp:paragraph -->' }
    );
    const secretTask = await createRecord(
        site,
        tasks.id,
        'Private Security Audit',
        { status: 'In progress' },
        { visibility: 'private', content: '<!-- wp:paragraph --><p>Internal audit.</p><!-- /wp:paragraph -->' }
    );

    const projects = await createDb(site, 'Client Initiatives', {
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'In progress', 'Done'], default: 'To do' },
            { id: 'tasks', name: 'Tasks', type: 'relation', targetDb: tasks.id },
        ],
    });
    const relaunch = await createRecord(
        site,
        projects.id,
        'Website Relaunch',
        {
            status: 'In progress',
            tasks: [taskAlpha.id, taskBeta.id, secretTask.id],
        },
        { content: '<!-- wp:paragraph --><p>Relaunch hub.</p><!-- /wp:paragraph -->' }
    );

    await test.step('Grant reader (user 3) edit access to Website Relaunch only; reader cannot access Private Security Audit.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${relaunch.id}/grants`, {
            user_id: 3,
            level: 'edit',
        });

    });
    await test.step('Open the first linked task directly from the table cell via keyboard, rename it, and verify stable ID resolution.', async () => {
        await openDatabase(page, site, projects.id, 'Client Initiatives');
        const firstOpenLink = page.getByRole('link', { name: 'Open Build header nav', exact: true });
        await expect(firstOpenLink).toBeVisible();
        await firstOpenLink.focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(new RegExp(`#/read/${taskAlpha.id}$`));
        await expect(page.locator('#wm-content h1')).toHaveText('Build header nav');

        await page.getByRole('button', { name: 'Edit properties' }).click();
        const renameDialog = page.getByRole('dialog', { name: 'Edit properties' });
        await renameDialog.getByLabel('Title').fill('Ship New Navigation');
        await renameDialog.getByRole('button', { name: 'Save' }).click();
        await expect(renameDialog).toBeHidden();
        await expect(page.locator('#wm-content h1')).toHaveText('Ship New Navigation');

        await site.open(page, `read/${relaunch.id}`);
        await expect(page.getByRole('link', { name: 'Open Ship New Navigation', exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Edit Tasks for Website Relaunch', exact: true })).toBeVisible();
        const secondOpenLink = page.getByRole('link', { name: 'Open QA checkout flow', exact: true });
        await expect(secondOpenLink).toBeVisible();
        await secondOpenLink.focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(new RegExp(`#/read/${taskBeta.id}$`));
        await expect(page.locator('#wm-content h1')).toHaveText('QA checkout flow');

    });
    let collabPage;
    await test.step('Limited collaborator edits only their visible selection without removing the owner\'s hidden Private Security Audit link.', async () => {
        collabPage = await site.login('reader');
        await site.open(collabPage, `read/${relaunch.id}`);
        await expect(collabPage.getByRole('link', { name: 'Open Ship New Navigation', exact: true })).toBeVisible();
        await expect(collabPage.locator('#wm-content')).not.toContainText('Private Security Audit');

        await collabPage.getByRole('button', { name: 'Edit properties' }).click();
        const collabDialog = collabPage.getByRole('dialog', { name: 'Edit properties' });
        const tasksSelect = collabDialog.getByLabel('Tasks');
        await expect(tasksSelect.locator(`option[value="${taskGamma.id}"]`)).toBeAttached();
        await expect(tasksSelect.locator(`option[value="${secretTask.id}"]`)).toHaveCount(0);
        await tasksSelect.selectOption([String(taskGamma.id)]);
        await collabDialog.getByRole('button', { name: 'Save' }).click();
        await expect(collabDialog).toBeHidden();

        await expect(collabPage.getByRole('link', { name: 'Open Publish changelog', exact: true })).toBeVisible();
        await expect(collabPage.locator('#wm-content')).not.toContainText('Private Security Audit');

    });
    await test.step('Verify collaborator REST read omits the hidden link while owner retains both Publish changelog and Private Security Audit.', async () => {
        const collabRest = await collabPage.evaluate(async ({ dbId, recId }) => {
            const nonce = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce').then((r) => r.text());
            const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}/records/${recId}`)}`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            return res.json();
        }, { dbId: projects.id, recId: relaunch.id });
        expect(collabRest.record.fields.tasks).toEqual([taskGamma.id]);

        await site.open(page, `read/${relaunch.id}`);
        await expect(page.getByRole('link', { name: 'Open Publish changelog', exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Open Private Security Audit', exact: true })).toBeVisible();
        const ownerRest = await site.api('GET', `/wp-mem/v1/databases/${projects.id}/records/${relaunch.id}`);
        expect(ownerRest.record.fields.tasks).toEqual(expect.arrayContaining([taskGamma.id, secretTask.id]));
        expect(ownerRest.record.fields.tasks).toHaveLength(2);
    });
});

test('#55 preserves concurrent target-database schema edits when adding a two-way relation', async ({ page, site }) => {
    const targetDb = await createDb(site, 'Target Initiatives');
    const sourceDb = await createDb(site, 'Source Deliverables');

    await openDatabase(page, site, sourceDb.id, 'Source Deliverables');

    // Race a target DB schema PATCH (adding 'Budget') against a source DB PATCH adding a two-way relation to target DB.
    const race = await page.evaluate(
        async ({ srcId, srcVer, srcFields, tgtId, tgtVer, tgtFields }) => {
            const send = async (path, data) => {
                try {
                    const body = await window.wp.apiFetch({ path, method: 'PATCH', data });
                    return { status: 200, database: body.database };
                } catch (err) {
                    return { status: err.data?.status ?? 0, code: err.code };
                }
            };
            const [targetRes, sourceRes] = await Promise.all([
                send(`/wp-mem/v1/databases/${tgtId}`, {
                    schemaVersion: tgtVer,
                    fields: [...tgtFields, { id: 'budget', name: 'Budget', type: 'number', default: null }],
                }),
                send(`/wp-mem/v1/databases/${srcId}`, {
                    schemaVersion: srcVer,
                    fields: [
                        ...srcFields,
                        {
                            id: 'initiative',
                            name: 'Initiative',
                            type: 'relation',
                            targetDb: tgtId,
                            reciprocalName: 'Linked deliverables',
                        },
                    ],
                }),
            ]);
            return { targetRes, sourceRes };
        },
        {
            srcId: sourceDb.id,
            srcVer: sourceDb.schemaVersion,
            srcFields: sourceDb.fields,
            tgtId: targetDb.id,
            tgtVer: targetDb.schemaVersion,
            tgtFields: targetDb.fields,
        }
    );

    // Neither write may silently discard the other: either both serialize cleanly onto fresh target schema, or the loser gets 409.
    expect([200, 409]).toContain(race.targetRes.status);
    expect([200, 409]).toContain(race.sourceRes.status);
    expect(race.targetRes.status === 200 || race.sourceRes.status === 200).toBe(true);

    let tgtAfter = (await site.api('GET', `/wp-mem/v1/databases/${targetDb.id}`)).database;
    let srcAfter = (await site.api('GET', `/wp-mem/v1/databases/${sourceDb.id}`)).database;
    if (race.targetRes.status === 200) {
        expect(tgtAfter.fields.some((f) => f.id === 'budget')).toBe(true);
    }
    if (race.sourceRes.status === 200) {
        expect(srcAfter.fields.some((f) => f.id === 'initiative')).toBe(true);
        expect(tgtAfter.fields.some((f) => f.id === 'linked_deliverables')).toBe(true);
    }

    // If either side received 409, retrying with the refreshed schemaVersion preserves both changes cleanly in the workspace UI.
    if (race.targetRes.status === 409) {
        await site.api('PATCH', `/wp-mem/v1/databases/${targetDb.id}`, {
            schemaVersion: tgtAfter.schemaVersion,
            fields: [...tgtAfter.fields, { id: 'budget', name: 'Budget', type: 'number', default: null }],
        });
    }
    if (race.sourceRes.status === 409) {
        await openDatabase(page, site, sourceDb.id, 'Source Deliverables');
        await openDbOption(page, 'Database settings');
        const settings = page.getByRole('dialog', { name: 'Database settings' });
        await settings.getByLabel('New property').fill('Initiative');
        await settings.getByLabel('Type').selectOption('relation');
        await settings.getByLabel('Related database').selectOption(String(targetDb.id));
        await settings.getByLabel('Reciprocal field name (optional)').fill('Linked deliverables');
        await settings.getByRole('button', { name: 'Add property' }).click();
        await settings.getByRole('button', { name: 'Save' }).click();
        await expect(settings).toBeHidden();
    }

    await openDatabase(page, site, targetDb.id, 'Target Initiatives');
    await openDbOption(page, 'Database settings');
    const finalTargetDialog = page.getByRole('dialog', { name: 'Database settings' });
    await expect(finalTargetDialog).toContainText('Budget');
    await expect(finalTargetDialog).toContainText('Linked deliverables');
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

    await site.open(page, `read/${spec.id}`);
    await page.getByRole('button', { name: 'Edit properties' }).click();
    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    const programSelect = dialog.getByLabel('Program');
    await expect(programSelect.locator(`option[value="${apollo.id}"]`)).toBeAttached();
    await programSelect.selectOption(String(apollo.id));
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('#wm-content')).toContainText('Apollo');

    await site.open(page, `read/${apollo.id}`);
    await expect(page.locator('#wm-content')).toContainText('Tasks');
    await expect(page.locator('#wm-content')).toContainText('Draft spec');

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

    await site.open(page, `read/${apollo.id}`);
    await expect(page.locator('#wm-content')).toContainText('Write runbook');

    await site.open(page, `read/${runbook.id}`);
    await page.getByRole('button', { name: 'Edit properties' }).click();
    const dialog = page.getByRole('dialog', { name: 'Edit properties' });
    const select = dialog.getByLabel('Initiative');
    await expect(select.locator(`option[value="${gemini.id}"]`)).toBeAttached();
    await select.selectOption(String(gemini.id));
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('#wm-content')).toContainText('Gemini');

    await site.open(page, `read/${apollo.id}`);
    await expect(page.locator('#wm-content')).toContainText('Linked tasks');
    await expect(page.locator('#wm-content')).not.toContainText('Write runbook');

    await site.open(page, `read/${gemini.id}`);
    await expect(page.locator('#wm-content')).toContainText('Linked tasks');
    await expect(page.locator('#wm-content')).toContainText('Write runbook');
});

test('#55 disables unavailable reciprocal setup, rejects one-sided REST pairing and syncs unlinks from both ends', async ({
    page,
    site,
}) => {
    const programs = await createDb(site, 'Shared Programs');
    const apollo = await createRecord(
        site,
        programs.id,
        'Apollo Program',
        { status: 'In progress' },
        { content: '<!-- wp:paragraph --><p>Apollo overview.</p><!-- /wp:paragraph -->' }
    );

    const workItems = await createDb(site, 'Team Work Items');
    const specOne = await createRecord(site, workItems.id, 'Draft API spec', { status: 'To do' });
    const specTwo = await createRecord(site, workItems.id, 'Write migration guide', { status: 'To do' });

    let limitedPage;
    await test.step('Reader has edit access on Team Work Items ONLY, and read-only access on Shared Programs.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${workItems.id}/grants`, {
            user_id: 3,
            level: 'edit',
        });

        limitedPage = await site.login('reader');
        await openDatabase(limitedPage, site, workItems.id, 'Team Work Items');
        await openDbOption(limitedPage, 'Database settings');
        const limitedSettings = limitedPage.getByRole('dialog', { name: 'Database settings' });
        await limitedSettings.getByLabel('New property').fill('Program');
        await limitedSettings.getByLabel('Type').selectOption('relation');
        await limitedSettings.getByLabel('Related database').selectOption(String(programs.id));

        const reciprocalInput = limitedSettings.getByLabel('Reciprocal field name (optional)');
        await expect(reciprocalInput).toBeDisabled();
        await expect(limitedSettings).toContainText('Two-way links require edit access to Shared Programs');
        await limitedSettings.getByRole('button', { name: 'Cancel' }).click();
        await expect(limitedSettings).toBeHidden();

    });
    await test.step('Direct REST PATCH attempting a one-sided reciprocal setup must fail with 403 and leave both schemas unchanged.', async () => {
        const restDenied = await limitedPage.evaluate(async ({ dbId, targetDbId, schemaVersion, fields }) => {
            const nonceRes = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce');
            const nonce = await nonceRes.text();
            const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}`)}`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
                body: JSON.stringify({
                    schemaVersion,
                    fields: [
                        ...fields,
                        {
                            id: 'program',
                            name: 'Program',
                            type: 'relation',
                            targetDb: targetDbId,
                            reciprocalName: 'Linked work',
                        },
                    ],
                }),
            });
            return { status: res.status, body: await res.json() };
        }, {
            dbId: workItems.id,
            targetDbId: programs.id,
            schemaVersion: workItems.schemaVersion,
            fields: workItems.fields,
        });
        expect(restDenied.status).toBe(403);
        expect(restDenied.body.code).toBe('wp_mem_reciprocal_forbidden');

        const workAfterDenied = await site.api('GET', `/wp-mem/v1/databases/${workItems.id}`);
        const programsAfterDenied = await site.api('GET', `/wp-mem/v1/databases/${programs.id}`);
        expect(workAfterDenied.database.fields.some((f) => f.id === 'program')).toBe(false);
        expect(programsAfterDenied.database.fields.some((f) => f.id === 'linked_work')).toBe(false);

    });
    await test.step('As admin (edit access on both DBs), create the two-way relation, deduplicate links, open from Apollo and unlink from Apollo\'s side.', async () => {
        await openDatabase(page, site, workItems.id, 'Team Work Items');
        await openDbOption(page, 'Database settings');
        const adminSettings = page.getByRole('dialog', { name: 'Database settings' });
        await adminSettings.getByLabel('New property').fill('Program');
        await adminSettings.getByLabel('Type').selectOption('relation');
        await adminSettings.getByLabel('Related database').selectOption(String(programs.id));
        await expect(adminSettings.getByLabel('Reciprocal field name (optional)')).toBeEnabled();
        await adminSettings.getByLabel('Reciprocal field name (optional)').fill('Linked work');
        await adminSettings.getByRole('button', { name: 'Add property' }).click();
        await adminSettings.getByRole('button', { name: 'Save' }).click();
        await expect(adminSettings).toBeHidden();

        const dupRes = await site.api('PATCH', `/wp-mem/v1/databases/${workItems.id}/records/${specOne.id}`, {
            revision: specOne.revision,
            fields: { program: [apollo.id, apollo.id] },
        });
        expect(dupRes.record.fields.program).toEqual([apollo.id]);
        await site.api('PATCH', `/wp-mem/v1/databases/${workItems.id}/records/${specTwo.id}`, {
            revision: specTwo.revision,
            fields: { program: [apollo.id] },
        });

        await site.open(page, `read/${apollo.id}`);
        await expect(page.getByRole('link', { name: 'Open Draft API spec', exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Open Write migration guide', exact: true })).toBeVisible();

        await page.getByRole('link', { name: 'Open Draft API spec', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`#/read/${specOne.id}$`));
        await expect(page.getByRole('link', { name: 'Open Apollo Program', exact: true })).toBeVisible();

    });
    await test.step('Return to Apollo and unlink Draft API spec from the project side, keeping Write migration guide linked.', async () => {
        await page.getByRole('link', { name: 'Open Apollo Program', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`#/read/${apollo.id}$`));
        await page.getByRole('button', { name: 'Edit properties' }).click();
        const apolloEdit = page.getByRole('dialog', { name: 'Edit properties' });
        const linkedSelect = apolloEdit.getByLabel('Linked work');
        await expect(linkedSelect.locator(`option[value="${specTwo.id}"]`)).toBeAttached();
        await linkedSelect.selectOption([String(specTwo.id)]);
        await apolloEdit.getByRole('button', { name: 'Save' }).click();
        await expect(apolloEdit).toBeHidden();

        await expect(page.locator('#wm-content')).not.toContainText('Draft API spec');
        await expect(page.getByRole('link', { name: 'Open Write migration guide', exact: true })).toBeVisible();

        await site.open(page, `read/${specOne.id}`);
        await expect(page.locator('#wm-content')).not.toContainText('Apollo Program');
        await site.open(page, `read/${specTwo.id}`);
        await expect(page.getByRole('link', { name: 'Open Apollo Program', exact: true })).toBeVisible();
    });
});

test('#55 keeps reciprocal links atomic on denied creates and failed record updates', async ({ page, site }) => {
    const programs = await createDb(site, 'Atomic Programs');
    const workItems = await createDb(site, 'Atomic Work Items', {
        fields: [
            ...programs.fields,
            {
                id: 'program',
                name: 'Program',
                type: 'relation',
                targetDb: programs.id,
                reciprocalName: 'Linked work',
            },
        ],
    });
    const apollo = await createRecord(site, programs.id, 'Apollo Target');
    const linked = await createRecord(site, workItems.id, 'Initial Work Item', { program: [apollo.id] });

    // Confirm positive reciprocal link appears on both records in the workspace UI.
    await site.open(page, `read/${apollo.id}`);
    await expect(page.getByRole('link', { name: 'Open Initial Work Item', exact: true })).toBeVisible();

    // Grant subscriber edit access on Atomic Work Items ONLY (not on Atomic Programs).
    const readerUser = (await site.api('GET', `/wp-mem/v1/databases/${workItems.id}`)).people.find((u) => u.name === 'reader');
    expect(readerUser).toBeTruthy();
    await site.post(`/wp-mem/v1/sharing/pages/${workItems.id}/grants`, {
        user_id: readerUser.id,
        level: 'edit',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${linked.id}/grants`, {
        user_id: readerUser.id,
        level: 'edit',
    });

    const readerPage = await site.login('reader');
    await site.open(readerPage, `database/${workItems.id}`);

    // Denied reciprocal create must return 403 without creating an orphan record or one-way link.
    const deniedCreate = await readerPage.evaluate(async ({ dbId, targetId }) => {
        const nonceRes = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce');
        const nonce = await nonceRes.text();
        const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}/records`)}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
            body: JSON.stringify({
                title: 'Unauthorized Reciprocal Create',
                visibility: 'workspace',
                fields: { program: [targetId] },
            }),
        });
        return { status: res.status, body: await res.json() };
    }, { dbId: workItems.id, targetId: apollo.id });
    expect(deniedCreate.status).toBe(403);
    expect(deniedCreate.body.code).toBe('wp_mem_reciprocal_forbidden');

    // Denied reciprocal update must return 403 and keep both sides intact.
    const deniedUpdate = await readerPage.evaluate(async ({ dbId, recordId, revision }) => {
        const nonceRes = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce');
        const nonce = await nonceRes.text();
        const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}/records/${recordId}`)}`, {
            method: 'PATCH',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
            body: JSON.stringify({
                revision,
                title: 'Should Not Persist',
                fields: { program: [] },
            }),
        });
        return { status: res.status, body: await res.json() };
    }, { dbId: workItems.id, recordId: linked.id, revision: linked.revision });
    expect(deniedUpdate.status).toBe(403);
    expect(deniedUpdate.body.code).toBe('wp_mem_reciprocal_forbidden');

    // Confirm no orphan record was created and Apollo still links only to Initial Work Item.
    const workItemsAfter = await site.api('GET', `/wp-mem/v1/databases/${workItems.id}`);
    expect(workItemsAfter.records.map((r) => r.title)).toEqual(['Initial Work Item']);
    const apolloAfter = (await site.api('GET', `/wp-mem/v1/databases/${programs.id}/records/${apollo.id}`)).record;
    expect(apolloAfter.fields.linked_work).toEqual([linked.id]);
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

    await test.step('Reload: existing record stays intact, deleted template is gone from New record.', async () => {
        await openDatabase(page, site, db.id, 'Weekly Ops');
        await expect(page.locator('.dataviews-view-table')).toContainText('Week 1 Standup');

        await page.getByRole('button', { name: 'New record' }).click();
        const newRecord = page.getByRole('dialog', { name: 'New record' });
        const templateOptions = await newRecord.getByLabel('Template').locator('option').allTextContents();
        expect(templateOptions).not.toContain('Weekly Standup');
    });
});

test('#56 reconciles removed properties, repairs templates in the UI, filters restricted defaults and keeps records independent', async ({
    page,
    site,
}) => {
    const projects = await createDb(site, 'Template Target Projects');
    const pubProject = await createRecord(site, projects.id, 'Public Roadmap', { status: 'In progress' });
    const secretProject = await createRecord(
        site,
        projects.id,
        'Confidential Roadmap',
        { status: 'In progress' },
        { visibility: 'private' }
    );

    const bugs = await createDb(site, 'Defect Queue', {
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'In progress', 'Review', 'Done'], default: 'To do' },
            { id: 'severity', name: 'Severity', type: 'status', options: ['Low', 'Medium', 'High'], default: 'Medium' },
            { id: 'priority', name: 'Priority', type: 'number', default: null },
            { id: 'notes', name: 'Notes', type: 'text', default: '' },
            { id: 'project', name: 'Project', type: 'relation', targetDb: projects.id },
        ],
    });
    const templateBody =
        '<!-- wp:heading --><h2>Reproduction checklist</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Attach failing trace.</p><!-- /wp:paragraph -->';

    await openDatabase(page, site, bugs.id, 'Defect Queue');
    await openDbOption(page, 'Templates');
    let tplDialog = page.getByRole('dialog', { name: 'Templates' });
    await tplDialog.getByLabel('Template name').fill('Bug report');
    await tplDialog.getByLabel('Status').selectOption('In progress');
    await tplDialog.getByLabel('Severity').selectOption('High');
    await tplDialog.getByLabel('Notes').fill('Initial triage steps');
    const projectSelect = tplDialog.getByLabel('Project');
    await expect(projectSelect.locator(`option[value="${secretProject.id}"]`)).toBeAttached();
    await projectSelect.selectOption([String(pubProject.id), String(secretProject.id)]);
    await tplDialog.getByLabel('Description').fill('Standard defect brief');
    await tplDialog.getByLabel('Page content').fill(templateBody);
    await tplDialog.getByRole('button', { name: 'Save template' }).click();
    await expect(tplDialog).toBeHidden();

    let readerPage;
    await test.step('Compare owner and limited-reader REST responses: restricted relation default must never leak.', async () => {
        const ownerDbRes = await site.api('GET', `/wp-mem/v1/databases/${bugs.id}`);
        expect(ownerDbRes.database.templates[0].fields.project).toEqual([pubProject.id, secretProject.id]);

        readerPage = await site.login('reader');
        await openDatabase(readerPage, site, bugs.id, 'Defect Queue');
        const readerRest = await readerPage.evaluate(async (dbId) => {
            const nonce = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce').then((r) => r.text());
            const headers = { 'X-WP-Nonce': nonce };
            const dbRes = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}`)}`, { headers }).then((r) => r.json());
            const tplRes = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}/templates`)}`, { headers }).then((r) => r.json());
            return { dbTemplates: dbRes.database.templates, listTemplates: tplRes.templates };
        }, bugs.id);
        expect(readerRest.dbTemplates[0].fields.project).toEqual([pubProject.id]);
        expect(readerRest.listTemplates[0].fields.project).toEqual([pubProject.id]);

        await openDbOption(page, 'Database settings');
        const settingsDialog = page.getByRole('dialog', { name: 'Database settings' });
        await settingsDialog.getByRole('button', { name: 'Remove Severity' }).click();
        await settingsDialog.getByRole('button', { name: 'Save' }).click();
        await expect(settingsDialog).toBeHidden();

    });
    let newDialog;
    await test.step('Creating a row immediately after removing the referenced property succeeds without Unknown field.', async () => {
        await page.getByRole('button', { name: 'New record' }).click();
        newDialog = page.getByRole('dialog', { name: 'New record' });
        await newDialog.getByLabel('Title').fill('Bug Before Repair');
        await newDialog.getByLabel('Template').selectOption({ label: 'Bug report' });
        await expect(newDialog.getByLabel('Status')).toHaveValue('In progress');
        await newDialog.getByRole('button', { name: 'Create' }).click();
        await expect(newDialog).toBeHidden();
        await expect(page.locator('.dataviews-view-table')).toContainText('Bug Before Repair');

    });
    await test.step('Edit/repair the template in the UI and confirm unaffected body blocks remain intact.', async () => {
        await openDbOption(page, 'Templates');
        tplDialog = page.getByRole('dialog', { name: 'Templates' });
        await tplDialog.getByRole('button', { name: 'Edit Bug report' }).click();
        await expect(tplDialog.getByLabel('Template name')).toHaveValue('Bug report');
        await expect(tplDialog.getByLabel('Page content')).toHaveValue(templateBody);
        await tplDialog.getByLabel('Status').selectOption('Review');
        await tplDialog.getByLabel('Priority').fill('1');
        await tplDialog.getByLabel('Notes').fill('Repaired triage checklist');
        await tplDialog.getByRole('button', { name: 'Save template' }).click();
        await expect(tplDialog).toBeHidden();

        await page.getByRole('button', { name: 'New record' }).click();
        newDialog = page.getByRole('dialog', { name: 'New record' });
        await newDialog.getByLabel('Title').fill('Bug Alpha');
        await newDialog.getByLabel('Template').selectOption({ label: 'Bug report' });
        await expect(newDialog.getByLabel('Status')).toHaveValue('Review');
        await expect(newDialog.getByLabel('Notes')).toHaveValue('Repaired triage checklist');
        await newDialog.getByRole('button', { name: 'Create' }).click();
        await expect(newDialog).toBeHidden();

        await page.getByRole('button', { name: 'New record' }).click();
        newDialog = page.getByRole('dialog', { name: 'New record' });
        await newDialog.getByLabel('Title').fill('Bug Beta');
        await newDialog.getByLabel('Template').selectOption({ label: 'Bug report' });
        await newDialog.getByRole('button', { name: 'Create' }).click();
        await expect(newDialog).toBeHidden();

        await page.getByRole('button', { name: 'Bug Alpha', exact: true }).click();
        await expect(page.locator('#wm-content')).toContainText('Reproduction checklist');
        await expect(page.locator('#wm-content')).toContainText('Attach failing trace.');

        await page.getByRole('button', { name: 'Edit properties' }).click();
        const editProps = page.getByRole('dialog', { name: 'Edit properties' });
        await editProps.getByLabel('Status').selectOption('Done');
        await editProps.getByLabel('Notes').fill('Alpha resolved independently');
        await editProps.getByRole('button', { name: 'Save' }).click();
        await expect(editProps).toBeHidden();

        const bugAlphaId = Number(page.url().match(/#\/read\/(\d+)$/)?.[1]);
        expect(bugAlphaId).toBeGreaterThan(0);
        const canvas = await site.editor(page, bugAlphaId);
        await canvas.locator('p', { hasText: 'Attach failing trace.' }).click();
        await page.keyboard.type(' Updated only on Alpha.');
        await saveEditor(page);

    });
    await test.step('Verify Bug Beta and the saved template still have the original defaults and body blocks.', async () => {
        await openDatabase(page, site, bugs.id, 'Defect Queue');
        await page.getByRole('button', { name: 'Bug Beta', exact: true }).click();
        await expect(page.locator('#wm-content')).toContainText('Reproduction checklist');
        await expect(page.locator('#wm-content')).toContainText('Attach failing trace.');
        await expect(page.locator('#wm-content')).not.toContainText('Updated only on Alpha.');
        await expect(page.getByRole('button', { name: 'Edit Status for Bug Beta' })).toHaveText('Review');
        await expect(page.getByRole('button', { name: 'Edit Notes for Bug Beta' })).toHaveText('Repaired triage checklist');

        const finalTemplates = (await site.api('GET', `/wp-mem/v1/databases/${bugs.id}/templates`)).templates;
        expect(finalTemplates).toHaveLength(1);
        expect(finalTemplates[0].fields.status).toBe('Review');
        expect(finalTemplates[0].fields.notes).toBe('Repaired triage checklist');
        expect(finalTemplates[0].content).toBe(templateBody);
    });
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

    await expect(dialog.getByLabel('Status')).toHaveValue('Review');
    await expect(dialog.getByLabel('Priority')).toHaveValue('1');
    await expect(dialog.getByLabel('Notes')).toHaveValue('Postmortem required');

    await dialog.getByLabel('Priority').fill('2');
    await dialog.getByRole('button', { name: 'Create' }).click();
    await expect(dialog).toBeHidden();

    await expect(page.locator('.dataviews-view-table')).toContainText('API outage 2026-05');
    await expect(page.locator('.dataviews-view-table')).toContainText('Review');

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

    let dialog;
    await test.step('Create a Blank page record and verify template defaults/content are not applied.', async () => {
        await page.getByRole('button', { name: 'New record' }).click();
        dialog = page.getByRole('dialog', { name: 'New record' });
        await dialog.getByLabel('Title').fill('Ad-hoc scratch note');
        await expect(dialog.getByLabel('Template')).toHaveValue('');
        await dialog.getByRole('button', { name: 'Create' }).click();
        await expect(dialog).toBeHidden();

        await page.getByRole('button', { name: 'Ad-hoc scratch note', exact: true }).click();
        await expect(page.locator('#wm-content')).not.toContainText('Template agenda items.');
        await expect(page.locator('#wm-content')).not.toContainText('From template');
        await expect(page.getByRole('button', { name: 'Edit Status for Ad-hoc scratch note' })).toHaveText('To do');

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

    await expect(rowTitles).toHaveText(Array.from({ length: 10 }, (_, i) => `Task ${String(i + 1).padStart(2, '0')}`));
    await expect(page.locator('.dataviews-pagination')).toContainText('of 3');
    await expect(prevBtn).toBeDisabled();
    await expect(nextBtn).toBeEnabled();

    await nextBtn.click();
    await expect(rowTitles).toHaveText(Array.from({ length: 10 }, (_, i) => `Task ${String(i + 11).padStart(2, '0')}`));
    await expect(prevBtn).toBeEnabled();
    await expect(nextBtn).toBeEnabled();

    await nextBtn.click();
    await expect(rowTitles).toHaveText(Array.from({ length: 6 }, (_, i) => `Task ${String(i + 21).padStart(2, '0')}`));
    await expect(nextBtn).toBeDisabled();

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

    await page.getByRole('button', { name: 'View options' }).click();
    const popover = page.locator('.dataviews-config__popover');
    await expect(popover).toBeVisible();
    await popover.getByRole('radio', { name: '20', exact: true }).click();
    await page.keyboard.press('Escape');

    await expect(tableBodyRows(page)).toHaveCount(15);
    await expect(page.locator('.dataviews-pagination')).toHaveCount(0);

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

test('#49 sorts a saved view by a relation field consistently in the workspace and hides private targets (#577)', async ({
    page,
    site,
}) => {
    const projects = await createDb(site, 'Linked Projects');
    const alpha = await createRecord(site, projects.id, 'Alpha Project', {}, { visibility: 'workspace' });
    const omega = await createRecord(site, projects.id, 'Omega Project', {}, { visibility: 'workspace' });
    const secret = await createRecord(site, projects.id, 'Secret Project', {}, { visibility: 'private' });

    const tasks = await createDb(site, 'Relation Sort Tasks', {
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'], default: 'To do' },
            { id: 'project', name: 'Project', type: 'relation', targetDb: projects.id },
        ],
    });
    await createRecord(site, tasks.id, 'Task Omega', { project: [omega.id] });
    await createRecord(site, tasks.id, 'Task Alpha', { project: [alpha.id] });
    await createRecord(site, tasks.id, 'Task Secret', { project: [secret.id] });
    await createRecord(site, tasks.id, 'Task Unlinked', { project: [] });

    await openDatabase(page, site, tasks.id, 'Relation Sort Tasks');

    await openDbOption(page, 'New view');
    const dialog = page.getByRole('dialog', { name: 'New view' });
    await dialog.getByLabel('View name').fill('By Project Desc');
    await dialog.getByRole('button', { name: 'Sort and group' }).click();
    await dialog.getByLabel('Sort by').selectOption('project');
    await dialog.getByLabel('Direction').selectOption('desc');
    await dialog.getByRole('button', { name: 'Save view' }).click();
    await expect(dialog).toBeHidden();
    await waitIdle(page);

    const rowTitles = page.locator('.dataviews-view-table tbody tr.dataviews-view-table__row button[type="button"].is-link');
    const expectedDesc = [
        { id: String(alpha.id), title: 'Task Alpha' },
        { id: String(omega.id), title: 'Task Omega' },
        { id: String(secret.id), title: 'Task Secret' },
    ]
        .sort((a, b) => b.id.localeCompare(a.id, 'en', { sensitivity: 'base' }))
        .map((item) => item.title)
        .concat('Task Unlinked');
    await expect(rowTitles).toHaveText(expectedDesc);

    // Subscriber cannot read Secret Project, so Task Secret sorts as empty alongside Task Unlinked.
    const readerPage = await site.login('reader');
    await openDatabase(readerPage, site, tasks.id, 'Relation Sort Tasks');
    await readerPage.getByLabel('Saved view').selectOption({ label: 'By Project Desc' });
    await waitIdle(readerPage);
    const readerTitles = readerPage.locator(
        '.dataviews-view-table tbody tr.dataviews-view-table__row button[type="button"].is-link'
    );
    const expectedReaderDesc = [
        { id: String(alpha.id), title: 'Task Alpha' },
        { id: String(omega.id), title: 'Task Omega' },
    ]
        .sort((a, b) => b.id.localeCompare(a.id, 'en', { sensitivity: 'base' }))
        .map((item) => item.title)
        .concat(['Task Secret', 'Task Unlinked']);
    await expect(readerTitles).toHaveText(expectedReaderDesc);
});

test('#50 handles empty filter operands, replaceFilters=false, and unknown presetId consistently (#565, #569, #570)', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Query Guardrails');
    await createRecord(site, db.id, 'Zero Empty', { status: 'Done', priority: 0, notes: '' });
    await createRecord(site, db.id, 'Five Hello', { status: 'To do', priority: 5, notes: 'hello' });
    await createRecord(site, db.id, 'Done World', { status: 'Done', priority: 2, notes: 'world' });
    await createRecord(site, db.id, 'Secret Done', { status: 'Done', priority: 0, notes: '' }, { visibility: 'private' });

    const doneView = (
        await site.post(`/wp-mem/v1/databases/${db.id}/views`, {
            name: 'Done Only',
            filters: [{ field: 'status', op: 'eq', value: 'Done' }],
        })
    ).view;
    const privPreset = (
        await site.post(`/wp-mem/v1/databases/${db.id}/presets`, {
            name: 'Admin Only Preset',
            visibility: 'private',
            filters: [{ field: 'status', op: 'eq', value: 'To do' }],
        })
    ).preset;

    await openDatabase(page, site, db.id, 'Query Guardrails');

    // Advanced filter with empty Notes contains "" keeps records with empty Notes visible.
    await page.getByRole('button', { name: 'Advanced filters' }).click();
    const filterDialog = page.getByRole('dialog', { name: 'Advanced filters' });
    await filterDialog.getByRole('button', { name: 'Add filter' }).click();
    await filterDialog.getByLabel('Property').first().selectOption('notes');
    await filterDialog.getByLabel('Condition').first().selectOption('contains');
    await filterDialog.getByRole('button', { name: 'Apply' }).click();
    await expect(filterDialog).toBeHidden();
    await waitIdle(page);
    await expect(tableBodyRows(page)).toHaveCount(4);

    // REST GET checks from the signed-in browser session for #565, #569, and #570.
    const adminChecks = await page.evaluate(
        async ({ dbId, viewId }) => {
            const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
            const get = async (params) => {
                const qs = new URLSearchParams(params).toString();
                const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}`)}&${qs}`, {
                    headers: { 'X-WP-Nonce': nonce },
                });
                return { status: res.status, body: await res.json() };
            };
            const keepFalse = await get({
                viewId,
                replaceFilters: 'false',
                filters: JSON.stringify([{ field: 'notes', op: 'contains', value: 'world' }]),
            });
            const replaceTrue = await get({
                viewId,
                replaceFilters: 'true',
                filters: JSON.stringify([{ field: 'status', op: 'eq', value: 'To do' }]),
            });
            const unknownPreset = await get({ presetId: 'preset_does_not_exist' });
            const numEqEmpty = await get({
                filters: JSON.stringify([{ field: 'priority', op: 'eq', value: '' }]),
            });
            const textEqEmpty = await get({
                filters: JSON.stringify([{ field: 'notes', op: 'eq', value: '' }]),
            });
            return {
                keepFalseTitles: keepFalse.body.records?.map((r) => r.title),
                replaceTrueTitles: replaceTrue.body.records?.map((r) => r.title),
                unknownPresetStatus: unknownPreset.status,
                unknownPresetCode: unknownPreset.body.code,
                numEqEmptyCount: numEqEmpty.body.pagination?.total,
                textEqEmptyTitles: textEqEmpty.body.records?.map((r) => r.title),
            };
        },
        { dbId: db.id, viewId: doneView.id }
    );
    expect(adminChecks.keepFalseTitles).toEqual(['Done World']);
    expect(adminChecks.replaceTrueTitles).toEqual(['Five Hello']);
    expect(adminChecks.unknownPresetStatus).toBe(404);
    expect(adminChecks.unknownPresetCode).toBe('wp_mem_preset_not_found');
    expect(adminChecks.numEqEmptyCount).toBe(0);
    expect(adminChecks.textEqEmptyTitles).toEqual(['Zero Empty', 'Secret Done']);

    // Permission boundary: subscriber sees 3 records on empty Notes contains "" and gets 403 for admin's private preset.
    const readerPage = await site.login('reader');
    await openDatabase(readerPage, site, db.id, 'Query Guardrails');
    const readerChecks = await readerPage.evaluate(
        async ({ dbId, presetId }) => {
            const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
            const get = async (params) => {
                const qs = new URLSearchParams(params).toString();
                const res = await fetch(`/?rest_route=${encodeURIComponent(`/wp-mem/v1/databases/${dbId}`)}&${qs}`, {
                    headers: { 'X-WP-Nonce': nonce },
                });
                return { status: res.status, body: await res.json() };
            };
            const priv = await get({ presetId });
            const containsEmpty = await get({
                filters: JSON.stringify([{ field: 'notes', op: 'contains', value: '' }]),
            });
            return {
                privStatus: priv.status,
                containsEmptyCount: containsEmpty.body.pagination?.total,
                containsEmptyTitles: containsEmpty.body.records?.map((r) => r.title),
            };
        },
        { dbId: db.id, presetId: privPreset.id }
    );
    expect(readerChecks.privStatus).toBe(403);
    expect(readerChecks.containsEmptyCount).toBe(3);
    expect(readerChecks.containsEmptyTitles).not.toContain('Secret Done');
});
