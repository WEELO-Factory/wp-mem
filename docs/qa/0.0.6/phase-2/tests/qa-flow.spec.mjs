import { test, expect, saveEditor } from './fixtures.mjs';
const para = (s) => '<!-- wp:paragraph --><p>' + s + '</p><!-- /wp:paragraph -->';
const btn = (p, name) => p.getByRole('button', { name, exact: true });
const base = '/wp-mem/v1/databases';
async function seed(site) {
    const { database: db } = await site.post(base, { title: 'Release flow' });
    const path = base + '/' + db.id;
    const make = async (title, priority) =>
        (
            await site.post(path + '/records', {
                title,
                content: para('Source brief'),
                fields: { status: 'To do', priority, notes: 'Launch ' + priority, due_date: '2026-12-10' },
            })
        ).record;
    const a = await make('Brief', 2),
        b = await make('Tasks', 1);
    const current = async (id = a.id) => (await site.api('GET', path)).records.find((r) => r.id === id);
    return { db, path, a, b, current };
}
async function cell(p, title, key, value) {
    await p.waitForTimeout(800);
    await btn(p, 'Edit ' + key + ' for ' + title).click();
    const form = p.locator('.wm-property');
    const field = form.getByLabel(key, { exact: true });
    if (key === 'Status') await field.selectOption(value);
    else if (key === 'Due date') await form.locator('input[type=date]').fill(value);
    else await field.fill(value);
    await btn(form, 'Save').click();
    await expect(form).toBeHidden();
    const updated = btn(p, 'Edit ' + key + ' for ' + title);
    await expect(updated).toContainText(key === 'Due date' ? value.slice(-2) : value);
    if (await p.locator('.wm-database').count())
        await expect(p.locator('.wm-database > [aria-busy="false"]')).toBeVisible();
}
const view = (p, id) => p.getByLabel('Saved view', { exact: true }).selectOption(id);
const dbpage = (site, page, db) => site.open(page, 'database/' + db.id);
test('#43.1 #43.2 #44.1 #44.2 separate embeds refresh a shared record without changing adjacent paragraphs', async ({
    page,
    site,
}) => {
    const { db, a, path, current } = await seed(site);
    const create = async (name, op, value) =>
        (
            await site.post(path + '/views', {
                name,
                layout: 'table',
                visibility: 'shared',
                filters: [{ field: 'status', op, value }],
            })
        ).view;
    const v1 = await create('Open work', 'neq', 'Done'),
        v2 = await create('Not closed', 'neq', 'Closed');
    const doc = (name, v) =>
        site.createPage(
            name,
            para('Before ' + name) +
                '\n<!-- wp:wp-mem/database ' +
                JSON.stringify({ databaseId: db.id, viewId: v.id }) +
                ' /-->\n' +
                para('After ' + name),
        );
    const ids = [await doc('Alpha', v1), await doc('Beta', v2)];
    const pages = [page, await page.context().newPage()];
    for (let i = 0; i < 2; i++) {
        const p = pages[i];
        await site.open(p, 'read/' + ids[i]);
        await expect(p.locator('.wm-embedded')).toContainText('Brief');
        await expect(p.locator('.wm-embedded').getByLabel('Saved view', { exact: true })).toHaveValue(
            [v1, v2][i].id,
        );
    }
    await cell(pages[0], 'Brief', 'Status', 'Review');
    expect((await current()).fields.status).toBe('Review');
    for (let i = 0; i < 2; i++) {
        const p = pages[i];
        await p.reload();
        const body = p.locator('.wm-doc-body');
        await expect(btn(body, 'Edit Status for Brief')).toHaveText('Review');
        const label = ['Alpha', 'Beta'][i];
        await expect(body).toHaveText(new RegExp('Before ' + label + '[\\s\\S]*Brief[\\s\\S]*After ' + label));
        await btn(body, 'Brief').click();
        await expect(p).toHaveURL(new RegExp('/read/' + a.id + '$'));
    }
});
test('#45.1 #47.2 #47.3 #48.2 same card round-trips through board, record, table and calendar', async ({
    page,
    site,
}) => {
    await page.clock.setFixedTime(new Date('2026-12-05T12:00:00Z'));
    const { db, a, b, current } = await seed(site);
    await dbpage(site, page, db);
    await view(page, 'view_board');
    const lane = (name) => page.getByRole('region', { name, exact: true });
    await lane('To do')
        .locator('[draggable=true]', { hasText: 'Brief' })
        .dragTo(lane('Review'), { sourcePosition: { x: 10, y: 10 } });
    await expect(lane('Review')).toContainText('Brief');
    await btn(lane('Review'), 'Brief').click();
    await expect(page).toHaveURL(new RegExp('/read/' + a.id + '$'));
    await expect(btn(page, 'Edit Status for Brief')).toHaveText('Review');
    await dbpage(site, page, db);
    await view(page, 'view_table');
    await expect(btn(page.locator('table'), 'Edit Status for Brief')).toHaveText('Review');
    await cell(page, 'Tasks', 'Due date', '2026-12-12');
    await cell(page, 'Brief', 'Status', 'Done');
    await cell(page, 'Brief', 'Notes', 'Ready');
    await cell(page, 'Tasks', 'Priority', '7');
    await page.reload();
    await view(page, 'view_board');
    await expect(lane('Done')).toContainText('Brief');
    await expect(page.locator('.wm-board [draggable=true]', { hasText: 'Brief' })).toHaveCount(1);
    await expect(lane('Review')).not.toContainText('Brief');
    console.log('BOARD complete');
    await view(page, 'view_calendar');
    const day = (d) =>
        page.locator('.wm-calendar > div', { has: page.locator('time[datetime="2026-12-' + d + '"]') });
    await btn(day(10), 'Brief').click();
    await expect(page).toHaveURL(new RegExp('/read/' + a.id + '$'));
    await cell(page, 'Brief', 'Due date', '2026-12-19');
    await dbpage(site, page, db);
    await view(page, 'view_calendar');
    await expect(day(19)).toContainText('Brief');
    await expect(day(10)).not.toContainText('Brief');
    await expect(day(12)).toContainText('Tasks');
    await view(page, 'view_table');
    await expect(btn(page, 'Edit Notes for Brief')).toHaveText('Ready');
    await expect(btn(page, 'Edit Priority for Tasks')).toHaveText('7');
    console.log(
        'date labels',
        await btn(page, 'Edit Due date for Brief').innerText(),
        await btn(page, 'Edit Due date for Tasks').innerText(),
    );
    await expect(btn(page, 'Edit Due date for Brief')).toContainText('19');
    expect((await current()).fields.due_date).toBe('2026-12-19');
    expect((await current(b.id)).fields.due_date).toBe('2026-12-12');
});
test('#4.2 #40.2 #41.2 reopen a multiblock record after a second editor changes properties', async ({
    page,
    site,
}) => {
    const { a, db, current } = await seed(site);
    const initial = await current();
    const canvas = await site.editor(page, a.id);
    const p = canvas.locator('p').filter({ hasText: 'Source brief' });
    await p.click();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Second line');
    await saveEditor(page);
    const editor = await site.login('editor');
    await site.open(editor, 'read/' + a.id);
    await cell(editor, 'Brief', 'Notes', 'Updated');
    await editor.reload();
    await expect(btn(editor, 'Edit Notes for Brief')).toHaveText('Updated');
    await expect(btn(editor.locator('#wm-content'), db.title)).toBeVisible();
    await expect(editor.locator('.wm-doc-body p')).toHaveText(['Source brief', 'Second line']);
    await expect(editor.locator('#wm-content')).toContainText('Created by admin · Last edited by editor');
    const last = await current();
    console.log('times', initial.createdAt, initial.modifiedAt, last.createdAt, last.modifiedAt);
    expect(last.createdAt).toBe(initial.createdAt);
    expect(Date.parse(last.modifiedAt)).toBeGreaterThan(Date.parse(initial.modifiedAt));
    expect(last.dbId).toBe(db.id);
});
test('#42.2 URL opened in a fresh tab keeps the saved board view', async ({ site, page }) => {
    const { db, path } = await seed(site);
    const { view: saved } = await site.post(path + '/views', {
        name: 'Private board',
        layout: 'board',
        groupBy: 'status',
        sort: [{ field: 'priority', direction: 'desc' }],
    });
    await dbpage(site, page, db);
    await view(page, saved.id);
    await expect(page.locator('.wm-board')).toContainText('Brief');
    const copy = await page.context().newPage();
    console.log('URL', new URL(page.url()).hash);
    await copy.goto(page.url());
    await expect(copy.locator('#wm-content')).toContainText('Brief');
    console.log('fresh view', await copy.getByLabel('Saved view', { exact: true }).inputValue());
    await expect(copy.getByLabel('Saved view', { exact: true })).toHaveValue(saved.id, { timeout: 2500 });
});
test('#49.1 #49.2 #52.1 #52.2 named table and board use separate sort, grouping and visible fields', async ({
    page,
    site,
}) => {
    const { db, path, a, b, current } = await seed(site);
    const table = {
        name: 'Priorities',
        layout: 'table',
        groupBy: 'priority',
        sort: [{ field: 'priority', direction: 'desc' }],
        visibleFields: ['notes', 'priority'],
    };
    const board = {
        name: 'Activity',
        layout: 'board',
        groupBy: 'status',
        sort: [{ field: 'title', direction: 'desc' }],
        visibleFields: ['notes', 'status'],
    };
    const make = async (payload) => (await site.post(path + '/views', { ...payload, visibility: 'shared' })).view;
    const t = await make(table),
        v = await make(board);
    const show = async (which, order, config) => {
        await view(page, which.id);
        await expect(page.getByLabel('Saved view', { exact: true })).toHaveValue(which.id);
        const x = await site.api('GET', path, { viewId: which.id });
        expect(x.activeView).toMatchObject(config);
        expect(x.records.map((r) => r.id)).toEqual(order);
    };
    await dbpage(site, page, db);
    for (let i = 0; i < 2; i++) {
        await show(t, [a.id, b.id], table);
        await expect(page.locator('table')).toContainText('Launch 2');
        await show(v, [b.id, a.id], board);
        const card = page.locator('.wm-board [draggable=true]', { hasText: 'Brief' });
        await expect(card).toBeVisible();
        console.log('card labels', await card.innerText());
        expect.soft(await card.innerText()).toContain('Launch 2');
        await page.reload();
    }
    const hidden = ['status'];
    await site.api('PATCH', path + '/views/' + v.id, { visibleFields: hidden });
    await page.reload();
    await show(v, [b.id, a.id], { ...board, visibleFields: hidden });
    await expect(page.locator('.wm-board')).toContainText('Brief');
    await expect(page.locator('.wm-board')).not.toContainText('Launch 2');
    await show(t, [a.id, b.id], table);
    await expect(page.locator('table')).toContainText('Launch 2');
    expect((await current()).fields.notes).toBe('Launch 2');
});
test('#53.1 #53.2 restricted database search honors scope, count and clearing', async ({ page, site }) => {
    const { database: d } = await site.post(base, { title: 'Roadmap', visibility: 'workspace' });
    const path = base + '/' + d.id;
    const make = async (title, visibility) =>
        (await site.post(path + '/records', { title, visibility, fields: { status: 'Review' } })).record;
    const a = await make('Meridian visible', 'workspace'),
        b = await make('Ordinary', 'workspace');
    const { database: other } = await site.post(base, { title: 'Separate', visibility: 'workspace' });
    await site.post(base + '/' + other.id + '/records', {
        title: 'Meridian elsewhere',
        visibility: 'workspace',
        fields: { status: 'Review' },
    });
    await site.createPage('Meridian unrelated');
    const r = await site.login('reader');
    await site.open(r, 'home');
    const query = (q) =>
        r.evaluate(
            (path) => wp.apiFetch({ path }),
            path +
                '?search=' +
                q +
                '&filters=' +
                encodeURIComponent(JSON.stringify([{ field: 'status', op: 'eq', value: 'Review' }])),
        );
    const snapshot = async (q) => {
        const x = await query(q);
        return [x.pagination.total, x.records.map((y) => y.id).sort()];
    };
    expect(await snapshot('Meridian')).toEqual([1, [a.id]]);
    await make('Meridian classified', 'private');
    expect(await snapshot('Meridian')).toEqual([1, [a.id]]);
    expect(await snapshot('')).toEqual([2, [a.id, b.id].sort()]);
});
