import { test, expect } from './fixtures.mjs';
const btn = (p, name) => p.getByRole('button', { name, exact: true });
const base = '/wp-mem/v1/databases';
const create = async (s, title) => (await s.post(base, { title })).database.id;
const row = async (s, id, title) => (await s.post(base + '/' + id + '/records', { title })).record.id;
const get = async (s, id, r) => (await s.api('GET', base + '/' + id + '/records/' + r)).record;
const props = async (p) => {
    await btn(p, 'Edit properties').click();
    return p.getByRole('dialog', { name: 'Edit properties' });
};
const save = async (d) => {
    await btn(d, 'Save').click();
    await expect(d).toBeHidden();
};
async function rename(p, title) {
    const d = await props(p);
    await d.getByLabel('Title', { exact: true }).fill(title);
    await save(d);
    await expect(p.locator('article h1')).toContainText(title);
}
test('#46.2 open and rename from a 390px list', async ({ site, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const db = await create(site, 'Mobile');
    const r = await row(site, db, 'Phone');
    const show = async () => {
        await page.goto('/wp-admin/admin.php?page=wp-mem#/database/' + db);
        await page.getByLabel('Saved view', { exact: true }).selectOption('view_list');
        return page.locator('.dataviews-view-list');
    };
    await btn((await show()).locator('.dataviews-view-list__title-field'), 'Phone').click();
    await expect(page).toHaveURL(new RegExp('/read/' + r + '$'));
    await rename(page, 'On the go');
    const list = await show();
    await expect(list).toContainText('On the go');
    await expect(list).not.toContainText('Phone');
});
test('#54.1 #54.2 #54.3 link two tasks, rename, then detach while preserving records', async ({ page, site }) => {
    const d = await create(site, 'Projects'),
        t = await create(site, 'Tasks');
    const p = await row(site, d, 'Launch'),
        a = await row(site, t, 'Call'),
        b = await row(site, t, 'Write');
    await site.open(page, 'database/' + d);
    await btn(page, 'Database options').click();
    await page.getByRole('menuitem', { name: 'Database settings' }).click();
    const s = page.getByRole('dialog', { name: 'Database settings' });
    await s.getByLabel('New property').fill('Related tasks');
    await s.getByLabel('Type').selectOption('relation');
    await s.getByLabel('Related database').selectOption(String(t));
    await btn(s, 'Add property').click();
    await save(s);
    const link = async (ids) => {
        await site.open(page, 'read/' + p);
        const edit = await props(page);
        await edit.getByLabel('Related tasks').selectOption(ids.map(String));
        await save(edit);
        await page.reload();
    };
    await link([a, b]);
    const field = btn(page, 'Edit Related tasks for Launch');
    await expect(field).toContainText('Call');
    await expect(field).toContainText('Write');
    const initial = await get(site, d, p);
    const prop = Object.keys(initial.resolvedRelations).find((k) => initial.resolvedRelations[k].length === 2);
    expect(initial.fields[prop].map(Number)).toEqual([a, b]);
    for (const id of [a, b]) {
        await site.open(page, 'read/' + id);
        await expect(page.locator('article h1')).toContainText(id === a ? 'Call' : 'Write');
    }
    await rename(page, 'Publish');
    await site.open(page, 'read/' + p);
    await expect(field).toContainText('Publish');
    await expect(field).not.toContainText('Write');
    expect((await get(site, d, p)).fields[prop]).toEqual(initial.fields[prop]);
    await link([a]);
    await expect(field).toContainText('Call');
    await expect(field).not.toContainText('Publish');
    expect((await get(site, t, a)).title).toBe('Call');
    expect((await get(site, t, b)).title).toBe('Publish');
    expect((await get(site, d, p)).title).toBe('Launch');
});
test('#56.2 #57.2 editing one of two template instances leaves its sibling, template and blank row independent', async ({
    site,
    page,
}) => {
    const db = await create(site, 'Agenda');
    const path = base + '/' + db;
    await site.post(path + '/templates', {
        name: 'Weekly',
        content: '<!-- wp:paragraph --><p>Topics here</p><!-- /wp:paragraph -->',
        fields: { status: 'Done', notes: 'Seed' },
    });
    const createOne = async (title, blank = false) => {
        await page.goto('/wp-admin/admin.php?page=wp-mem#/database/' + db);
        await btn(page, 'New record').click();
        const d = page.getByRole('dialog', { name: 'New record' });
        await d.getByLabel('Title').fill(title);
        if (blank) await expect(d.getByLabel('Template')).toHaveValue('');
        else await d.getByLabel('Template').selectOption({ label: 'Weekly' });
        await btn(d, 'Create').click();
        await expect(d).toBeHidden();
        await expect(btn(page.locator('table'), title)).toBeVisible();
        return (await site.api('GET', path)).records.find((r) => r.title === title).id;
    };
    const a = await createOne('One'),
        b = await createOne('Two');
    const one = await get(site, db, a);
    await site.post(path + '/records/' + a, {
        revision: one.revision,
        fields: { notes: 'Edited' },
        content: '<!-- wp:paragraph --><p>New body</p><!-- /wp:paragraph -->',
    });
    const c = await createOne('Three', true),
        d = await createOne('Four');
    for (const id of [a, b, c, d]) {
        const r = await get(site, db, id);
        await site.open(page, 'read/' + id);
        const body = page.locator('.wm-doc-body');
        if (id === c) {
            expect(r.fields.notes || '').toBe('');
            await expect(body).not.toContainText('Topics here');
        } else {
            expect(r.fields.notes).toBe(id === a ? 'Edited' : 'Seed');
            await expect(body).toContainText(id === a ? 'New body' : 'Topics here');
        }
    }
});
