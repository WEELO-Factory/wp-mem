import { test, expect } from './fixtures.mjs';

test('#45 shares a simulated email thread in the editable table without sending WordPress mail (#526)', async ({ site, page }) => {
    const fields = [
        { id: 'subject', name: 'Subject' },
        { id: 'from', name: 'From address' },
        { id: 'to', name: 'To address' },
        { id: 'body', name: 'Body' },
    ].map((field) => ({ ...field, type: 'text', required: true }));
    const { database } = await site.post('/wp-mem/v1/databases', { title: 'Email', layout: 'table', visibility: 'workspace', fields });
    const path = '/wp-mem/v1/databases/' + database.id + '/records';
    const title = 'Lantern · Arrival';
    const mailBefore = site.mail().length;
    const incoming = {
        title, visibility: 'workspace',
        fields: { subject: 'Moving the class', from: 'venue@guest.invalid', to: 'omar@bfw.invalid', body: 'Can we move upstairs?' },
    };
    const { record } = await site.post(path, incoming);
    expect(record.id).toBeGreaterThan(0);
    expect(record.title).toBe(incoming.title);
    expect(record.fields).toEqual(incoming.fields);

    const editor = await site.login('editor');
    const route = 'database/' + database.id;
    await site.open(editor, route);
    await expect(editor.locator('#wm-content')).toContainText('Can we move upstairs?');
    await editor.getByRole('button', { name: 'New record' }).click();
    const dialog = editor.getByRole('dialog', { name: 'New record' });
    const reply = { subject: 'Need step-free access', from: 'omar@bfw.invalid', to: 'inez@bfw.invalid', body: 'Please check the lift.' };
    await dialog.getByLabel('Title', { exact: true }).fill(title);
    for (const field of fields) await dialog.getByLabel(field.name, { exact: true }).fill(reply[field.id]);
    const created = editor.waitForRequest((req) => req.method() === 'POST' && decodeURIComponent(req.url()).includes(path));
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    expect((await created).postDataJSON()).toMatchObject({ title, visibility: 'workspace', fields: reply });
    await expect(dialog).toBeHidden();

    await site.open(page, route);
    await expect(page.locator('.dataviews-view-table__row', { hasText: title })).toHaveCount(2);
    await expect(page.locator('#wm-content')).toContainText(reply.body);
    const reader = await site.login('reader');
    await site.open(reader, route);
    await expect(reader.locator('#wm-content')).toContainText(reply.body);
    await expect(reader.getByRole('button', { name: 'New record' })).toHaveCount(0);
    const visitor = await site.visitor();
    const outside = await visitor.request.get('/', { params: { rest_route: path } });
    expect([401, 403, 404]).toContain(outside.status());
    expect(await outside.text()).not.toContain(reply.body);
    expect(site.mail()).toHaveLength(mailBefore);
});
