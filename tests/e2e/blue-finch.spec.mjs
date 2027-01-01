import { test, expect } from './fixtures.mjs';
import { visibleControls } from '../../scripts/blue-finch/controls.ts';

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

function teammate(page) {
    const panel = visibleControls(page, label => !label.includes('@'));
    return async (kind,label,text = '') => {
        if (kind === 'scroll') return panel.scroll('down');
        let control;
        await expect.poll(async () => {
            const controls = await panel.capture();
            control = controls.find(c => c.kind === kind && c.label.toLowerCase() === label.toLowerCase());
            return control && label;
        }).toBe(label);
        const result = await panel.perform(kind,control.id,text);
        expect(result).not.toContain('unavailable');
    };
}

test('#756 Blue Finch managers hand off a task and a recipient accepts and replies using visible controls', async ({site,page}) => {
    const teammatePage = await site.login('editor');
    const base = '/wp-mem/v1/databases';
    const create = async (title,fields) => (await site.post(base,{title,layout:'table',visibility:'workspace',fields})).database;
    const tasks = await create('Tasks',[
        {id:'owner',name:'Owner',type:'person'},
        {id:'status',name:'Status',type:'status',options:['Open','Accepted','Blocked','In review','Done']},
        {id:'due_date',name:'Due date',type:'date'},
        {id:'outcome',name:'Outcome',type:'text'},
        {id:'evidence',name:'Evidence',type:'text'},
    ]);
    const email = await create('Email',['Subject','From address','To address','Body'].map(name =>
        ({id:name.split(' ')[0].toLowerCase(),name,type:'text',required:true})));
    const task = 'Confirm step-free route';
    const letter = {title:'Access',visibility:'workspace',fields:{
        subject:'Arrival',from:'participant@guest.invalid',to:'jo@bfw.invalid',body:'Where is the entrance?',
    }};
    await site.post(base+'/'+email.id+'/records',letter);
    const mailCount = site.mail().length;
    const rows = async db => (await site.api('GET',base+'/'+db.id+'?layout=table')).records;
    for (const p of [page,teammatePage]) {
        await p.setViewportSize({width:1180,height:840});
        await site.open(p);
    }
    const owner = await teammatePage.evaluate(() => window.wpMemConfig.userId);
    const manager = teammate(page);
    await manager('activate','Tasks');
    await manager('activate','New record');
    await manager('fill','Title',task);
    await manager('select','Owner','editor');
    await manager('select','Status','Open');
    await manager('fill','Date','2027-01-08');
    await manager('scroll');
    await manager('fill','Outcome','BF-0123456789 Check access for the morning class.');
    await manager('scroll');
    await manager('activate','Create');
    await expect.poll(() => rows(tasks)).toMatchObject([{title:task,fields:{owner,status:'Open',due_date:'2027-01-08'}}]);

    const recipient = teammate(teammatePage);
    await recipient('activate','Tasks');
    await recipient('activate',task);
    await recipient('activate','Edit Status for '+task);
    await recipient('select','Status','Accepted');
    await recipient('activate','Save');
    await expect.poll(() => rows(tasks)).toMatchObject([{fields:{status:'Accepted'},lastEditor:{id:owner}}]);
    await recipient('activate','Email');
    await expect(teammatePage.locator('main')).toContainText(letter.fields.body);
    await recipient('activate','New record');
    await recipient('fill','Title',letter.title);
    await recipient('fill','Subject',letter.fields.subject);
    await recipient('fill','From address',letter.fields.to);
    await recipient('scroll');
    await recipient('fill','To address',letter.fields.from);
    await recipient('fill','Body','I will confirm which entrance has a step-free route.');
    await recipient('activate','Create');
    await expect.poll(async () => (await rows(email)).find(r => r.fields.from === letter.fields.to))
        .toMatchObject({title:letter.title,fields:{to:letter.fields.from},lastEditor:{id:owner}});
    expect(site.mail()).toHaveLength(mailCount);
});

test('#756 Blue Finch reader controls cannot create a task or edit the assigned status', async ({site}) => {
    const {database} = await site.post('/wp-mem/v1/databases',{
        title:'Tasks',layout:'table',visibility:'workspace',
        fields:[{id:'status',name:'Status',type:'status',options:['Open','Accepted']}],
    });
    const path = '/wp-mem/v1/databases/'+database.id+'/records';
    const {record} = await site.post(path,{title:'Check materials',visibility:'workspace',fields:{status:'Open'}});
    const reader = await site.login('reader');
    await site.open(reader,'database/'+database.id);
    await expect(reader.locator('main')).toContainText(record.title);
    const panel = visibleControls(reader, label => !label.includes('@'));
    expect((await panel.capture()).map(c => c.label)).not.toContain('New record');
    await teammate(reader)('activate',record.title);
    await expect(reader.locator('.wm-record-properties')).toContainText('Open');
    const controls = await panel.capture();
    expect(controls.some(c => /Edit Status|Edit properties/.test(c.label))).toBe(false);
    expect(await panel.perform('select',-1,'Accepted')).toContain('unavailable');
    const unchanged = await site.api('GET',path+'/'+record.id);
    expect(unchanged.record.fields.status).toBe('Open');
    expect(unchanged.record.revision).toBe(record.revision);
});
