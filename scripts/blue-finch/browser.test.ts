import assert from 'node:assert/strict';
import test, { type TestContext } from 'node:test';
import { chmodSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { access, workspace } from './browser.ts';
import { loginService, readSiteOrigin } from './credentials.ts';
import { authenticate, enrollment, launch, site } from './profile.ts';
import { runVisit, safeText } from './visit.ts';
import { prepareMail, address } from './mail.ts';
import type { Person } from './models.ts';
import type { Row } from './work.ts';
import { readPriorities } from './work-browser.ts';

test('only an owner-only file with a single HTTPS origin can select a workspace', t => {
    const dir = mkdtempSync(join(tmpdir(), 'blue-finch-origin-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const file = join(dir, 'site-origin');
    assert.equal(readSiteOrigin(dir), undefined);
    writeFileSync(file, 'https://workshops.example.org\n', { mode: 0o600 });
    assert.equal(readSiteOrigin(dir), 'https://workshops.example.org');
    chmodSync(file, 0o644);
    assert.throws(() => readSiteOrigin(dir), /private file/);
    chmodSync(file, 0o600);
    for (const value of ['', 'http://example.org', 'https://user@example.org', 'https://example.org/path',
        'https://example.org?q=1', 'https://example.org#fragment', 'https://one.example.org\nhttps://two.example.org']) {
        writeFileSync(file, value);
        assert.throws(() => readSiteOrigin(dir), /HTTPS origin/);
    }
});

test('offline runs cannot enroll a live account or include the workspace hostname in a report', () => {
    assert.equal(site, 'https://blue-finch.invalid');
    assert.equal(loginService, 'wp-mem.blue-finch.invalid');
    assert.throws(() => enrollment('jo'), /workspace origin/);
    assert.equal(safeText('Visit BLUE-FINCH.invalid/#/read/1'), false);
    assert.equal(safeText('Visit blue-finch.invalid'), false);
    assert.equal(safeText('Open the workshop brief'), true);
});

test('allowlisted private actions, role and method checks', () => {
    const url = (path: string) => new URL(site + '/wp-json/wp-mem/v1/' + path);
    assert.equal(access(url('search?q=chairs'), 'GET', null, 'sam'), 'read');
    assert.equal(access(url('capture'), 'POST', { kind: 'note' }, 'jo'), 'write');
    assert.equal(access(url('document'), 'POST', { status: 'private' }, 'leo'), 'write');
    assert.equal(access(url('databases/1/records/2'), 'PATCH', { revision: 1, fields: {} }, 'mina'), 'write');
    assert.equal(access(url('tree/visit'), 'POST', { pageId: 1 }, 'sam'), 'personal');
    assert.equal(access(url('capture'), 'POST', { kind: 'task' }, 'sam'), 'block');
    assert.equal(access(url('document'), 'POST', { status: 'publish' }, 'leo'), 'block');
    assert.equal(access(url('document?status=publish'), 'POST', { status: 'private' }, 'leo'), 'block');
    assert.equal(access(url('capture'), 'POST', { kind: 'task', _method: 'DELETE' }, 'jo'), 'block');
    assert.equal(access(url('databases'), 'POST', { title: 'Team handbook', layout: 'table' }, 'mina'), 'write');
    assert.equal(access(url('databases/1/records'), 'POST', { title: 'Room setup' }, 'jo'), 'write');
    assert.equal(access(url('databases/1/records'), 'POST', { title: 'Guide', status: 'publish' }, 'jo'), 'block');
    assert.equal(access(url('document/6'), 'DELETE', {}, 'mina'), 'block');
    assert.equal(access(url('sharing/pages/1/invite'), 'POST', {}, 'mina'), 'block');
    assert.equal(access(new URL(site + '/wp-admin/'), 'GET', null, 'leo'), 'block');
    assert.equal(access(new URL('https://elsewhere.invalid/'), 'GET', null, 'jo'), 'block');
});

test('#513 database, Quick capture and record creation accept only internal visibility', () => {
    const databases = new URL('/wp-json/wp-mem/v1/databases?_locale=user', site);
    const records = new URL('/wp-json/wp-mem/v1/databases/12/records?_locale=user', site);
    const database = { title: 'Team handbook', description: '', layout: 'table' };
    const record = { title: 'Room setup', fields: {}, templateId: '' };
    for (const [url, body] of [[databases, database], [records, record]] as const) {
        assert.equal(access(url, 'POST', body, 'leo'), 'write');
        for (const visibility of ['private', 'workspace']) {
            const data = { ...body, visibility };
            assert.equal(access(url, 'POST', data, 'leo'), 'write');
            assert.equal(access(url, 'POST', data, 'sam'), 'block');
            assert.equal(access(url, 'POST', { ...data, status: 'publish' }, 'leo'), 'block');
            assert.equal(access(url, 'POST', { ...data, share: true }, 'leo'), 'block');
        }
        for (const visibility of ['public', 'publish', 'shared', '', null, false, 1, ['private'], {}]) {
            assert.equal(access(url, 'POST', { ...body, visibility }, 'leo'), 'block');
        }
    }
    const quick = { title: 'Workshop tasks', layout: 'table', visibility: 'private' };
    assert.equal(access(databases, 'POST', quick, 'mina'), 'write');
    assert.equal(access(records, 'POST', { ...record, visibility: 'workspace', templateId: 7 }, 'jo'), 'block');
    const update = new URL('/wp-json/wp-mem/v1/databases/12/records/3', site);
    assert.equal(access(update, 'PATCH', { revision: 1, fields: {}, visibility: 'workspace' }, 'jo'), 'block');
});

test('#513 Quick capture checks for matches before database creation without writing', () => {
    const url = new URL('/wp-json/wp-mem/v1/capture/matches?_locale=user', site);
    const query = { kind: 'task', title: 'Print handouts', text: '', databaseId: 0 };
    assert.equal(access(url, 'POST', query, 'mina'), 'read');
    assert.equal(access(url, 'POST', { ...query, databaseId: 12 }, 'mina'), 'read');
    assert.equal(access(url, 'POST', { ...query, kind: 'note' }, 'leo'), 'read');
    assert.equal(access(url, 'POST', query, 'sam'), 'block');
    assert.equal(access(url, 'PATCH', query, 'mina'), 'block');
    for (const extra of [{ kind: 'all' }, { title: [] }, { text: false }, { databaseId: -1 },
        { databaseId: '12' }, { targetId: 3 }, { status: 'publish' }, { visibility: 'workspace' }]) {
        assert.equal(access(url, 'POST', { ...query, ...extra }, 'mina'), 'block');
    }
});

test('a reader can enter and leave presence only for their own viewing session', () => {
    const url = new URL(site + '/wp-json/wp-mem/v1/sharing/pages/11/presence?_locale=user');
    const leave = new URL(url.pathname + '/leave', site);
    const session = { session_id: 'wm_12_example_abcdefgh' };
    const viewing = { ...session, mode: 'viewing', block_id: '', block_label: '', selection: null };
    assert.equal(access(url, 'POST', viewing, 'mina', 12), 'personal');
    assert.equal(access(leave, 'POST', session, 'mina', 12), 'personal');
    assert.equal(access(url, 'POST', viewing, 'mina', 1), 'block');
    assert.equal(access(url, 'POST', viewing, 'sam', 12), 'block');
    assert.equal(access(url, 'POST', { ...viewing, mode: 'editing' }, 'mina', 12), 'block');
    assert.equal(access(url, 'POST', { ...viewing, role: 'editor' }, 'mina', 12), 'block');
    assert.equal(access(leave, 'POST', {}, 'mina', 12), 'block');
    assert.equal(access(new URL(url.pathname + '/invite', site), 'POST', viewing, 'mina', 12), 'block');
});

async function offlinePage(t: TestContext) {
    const dir = mkdtempSync(join(tmpdir(), 'blue-finch-browser-'));
    const ctx = await launch('jo', dir);
    t.after(async () => { await ctx.close(); rmSync(dir, { recursive: true, force: true }); });
    await ctx.setOffline(true);
    const page = ctx.pages()[0];
    const expected = { id: 12, email: 'fiction@example.invalid', login: 'example' };
    await page.route(site + '/', route => route.fulfill({ contentType: 'text/html', body:
        '<script>window.wpMemConfig={userId:12,canCreate:true,nonce:"never-use"}</script>' +
        '<main id="wp-mem-root"><button onclick="this.textContent=\'Inbox opened\'">Open inbox</button>' +
        '<p>fiction@example.invalid</p><p>token=example</p></main>' }));
    await page.goto(site);
    return { page, expected };
}

async function workPage(t: TestContext, rows: Row[], user: number, mail: Row[] = []) {
    const { page, expected } = await offlinePage(t);
    const members = new Map<number,Person>([[12,'mina'],[14,'jo'],[17,'sam']]);
    const actor = members.get(user)!;
    const fields = Object.entries({owner:'person',status:'status',due_date:'date',outcome:'text',evidence:'text'})
        .map(([id,type]) => ({id,type}));
    const tasks = { id:7, title:'Tasks', fields, postStatus:'publish' };
    const email = { id:8, title:'Email', fields:[], postStatus:'publish' };
    await page.exposeFunction('getTable', (path: string) => {
        const url = new URL(path,site);
        if (url.pathname === '/wp-mem/v1/databases') return { databases:[tasks,email] };
        if (path.includes('/records/')) return {record:(path.includes('/8/records/') ? mail : rows).find(r => path.endsWith('/'+r.id))};
        assert.equal(url.searchParams.get('replaceFilters'),'1');
        const db = url.pathname.endsWith('/7') ? tasks : email;
        const n = Number(url.searchParams.get('page'));
        const records = db === tasks ? rows : mail;
        return { database:db, records:records.slice(n-1,n),
            pagination:{page:n,total:records.length,hasMore:n<records.length} };
    });
    await page.evaluate(({user,canCreate}) => {
        const api = window as unknown as { getTable(path:string):Promise<unknown> };
        Object.assign(window, { wpMemConfig:{userId:user,canCreate}, wp:{apiFetch:({path}:{path:string}) => api.getTable(path)} });
        window.addEventListener('hashchange', () => {
            const id = Number(location.hash.split('/').pop());
            document.querySelector('main')!.innerHTML = '<article><h1>Task '+id+'</h1><div class="wm-record-properties"><button>Tasks</button></div></article>';
        });
    }, {user,canCreate:actor!=='sam'});
    await page.route('**/wp-json/wp-mem/v1/databases/7/records**', async route => {
        t.mock.method(route, 'continue', async () => {
            const {title,fields} = route.request().postDataJSON();
            const last = new URL(route.request().url()).pathname.split('/').pop();
            const id = Number(last === 'records' ? title.split(' ').pop() : last);
            const prior = rows.find(r=>r.id===id);
            if (!prior && !title) return route.fulfill({ status:404 });
            const record = { id, title:title ?? prior?.title, dbId:7, postStatus:'publish', creator:prior?.creator ?? {id:user},
                revision:(prior?.revision ?? 0)+1, lastEditor:{id:user}, fields:{...prior?.fields,...fields} };
            if (prior) Object.assign(prior,record);
            else rows.push(record);
            await route.fulfill({ json:{ ok:true, record } });
        });
        await route.fallback();
    });
    const save = async (id:number, fields:Row['fields'], create=false) => {
        const path = '/wp-json/wp-mem/v1/databases/7/records' + (create ? '' : '/' + id);
        const method = create ? 'POST' : 'PATCH';
        const body = create
            ? { title:'Task '+id, fields, visibility:'workspace' }
            : { fields, revision:rows.find(r => r.id === id)?.revision ?? 1 };
        const [, status] = await Promise.all([
            page.waitForEvent('requestfinished', request => request.method() === method && request.url() === site + path),
            page.evaluate(async ({path,method,body}) => {
                const response = await fetch(path, {
                    method, headers:{ 'Content-Type':'application/json' }, body:JSON.stringify(body),
                });
                return response.status;
            }, {path,method,body}),
        ]);
        return status;
    };
    const post = (path:string, body:object, override?:string) => page.evaluate(async ({path,body,override}) => {
        const headers = new Headers({'Content-Type':'application/json'});
        if (override) headers.set('X-HTTP-Method-Override',override);
        const response = await fetch('/wp-json/wp-mem/v1/'+path,{method:'POST',headers,body:JSON.stringify(body)});
        return response.status;
    }, {path,body,override});
    const beforeWrite = t.mock.fn();
    const browser = await workspace(page,actor,{...expected,id:user},beforeWrite,8,members);
    const signal = AbortSignal.timeout(15000);
    const capture = async () => (await browser.capture(actor,signal)).review!;
    return { page, browser, capture, save, post, beforeWrite, signal, members };
}

function openTask(id:number, owner:number): Row {
    return { id, title:'Task '+id, dbId:7, postStatus:'publish', creator:{id:99}, lastEditor:{id:99},
        fields:{owner,status:'Open'}, revision:1 };
}

test('#700 Chromium routes shared work without opening it or sending task details to another employee', async t => {
    const rows = [openTask(41,12),{ ...openTask(42,14), postStatus:'private' }];
    const mail = [{...openTask(50,14), dbId:8, fields:{ from:address('mina'), to:address('jo') }}];
    const lead = await workPage(t,rows,12,mail);
    const scan = () => readPriorities(lead.page,lead.members,8);
    assert.deepEqual(await scan(),new Map([['jo','mail'],['mina','assignment']]));
    assert.equal(lead.beforeWrite.mock.callCount(),0);
    assert.equal((await lead.capture()).evidence.tasks[0].discovery,'unseen');
    assert.equal(await lead.save(43,{owner:14,status:'Open',outcome:'Arrange supplies',due_date:'2027-01-02'},true),200);
    const after = await scan();
    assert.equal(after.get('jo'),'handoff');
    assert.doesNotMatch(JSON.stringify([...after]),/Arrange|Task |@|2027/);
    const recipient = await workPage(t,rows,14,mail);
    const frame = await recipient.capture();
    assert.equal(frame.evidence.tasks.length,1);
    assert.equal(frame.evidence.tasks[0].discovery,'unseen');
    assert.equal(frame.evidence.waiting,1);
    assert.equal(recipient.beforeWrite.mock.callCount(),0);
});

test('#697 Chromium verifies discovery, an owner response, a direct report handoff and independent reopening', async t => {
    const rows = [openTask(29,99),openTask(30,12)];
    const lead = await workPage(t,rows,12);
    const first = await lead.capture();
    assert.equal(first.evidence.tasks.length,1);
    assert.ok(first.assist);
    await lead.page.evaluate(() => { location.hash = '/read/30'; });
    const props = lead.page.locator('.wm-record-properties');
    await props.evaluate(el => { (el as HTMLElement).style.visibility = 'hidden'; });
    assert.equal((await lead.capture()).evidence.tasks[0].discovery,'unseen');
    await props.evaluate(el => { (el as HTMLElement).style.visibility = 'visible'; });
    const seen = await lead.capture();
    assert.equal(seen.evidence.tasks[0].discovery,'found');
    await lead.save(30,{status:'Accepted'});
    assert.equal((await lead.capture()).evidence.tasks[0].response,'accepted');
    await lead.save(31,{owner:14,status:'Open',due_date:'2027-01-05',outcome:seen.focus+' Check the room'},true);
    const [handoff] = (await lead.capture()).evidence.delegated;
    assert.equal(handoff.to,'jo');
    const recipient = await workPage(t,rows,14);
    let turns = 0;
    const outcome = await runVisit({ id:'receipt', actor:'jo', build:'mock', goal:'Next scenario', journal:['Earlier promise'] },
        recipient.browser, async v => {
            assert.equal(v.work?.tasks[0].ref,handoff.task);
            assert.equal(v.work?.tasks[0].discovery,'assisted');
            assert.ok(v.evidence.includes('Discovery missed. Used the internal task shortcut.'));
        }, async req => {
            const input = JSON.stringify(req.input);
            assert.match(input,/Earlier promise/);
            assert.doesNotMatch(input,/Next scenario|Check the room/);
            if (!turns++) assert.ok(!input.includes(handoff.task));
            return {kind:'completed',x:0,y:0,text:'I accepted'};
        },Date.now);
    assert.equal(turns,2);
    assert.equal(outcome,'deferred');
    await recipient.save(31,{status:'Accepted'});
    assert.equal((await recipient.capture()).evidence.tasks[0].response,'accepted');
});

test('#697 Chromium keeps reviewing later saves when earlier receipts are superseded', async t => {
    const first = openTask(31,14);
    const second = openTask(32,14);
    const jo = await workPage(t,[first,second],14);
    await jo.capture();
    await jo.save(31,{status:'Accepted'});
    await jo.save(31,{status:'Blocked',evidence:'Waiting for room'});
    await jo.save(32,{status:'Accepted'});
    second.lastEditor = {id:12};
    second.revision++;
    const review = await jo.capture();
    assert.ok(review.evidence.available);
    assert.deepEqual(review.evidence.writeChecks,{attempted:3,readBack:1});
    assert.equal(review.saving,false);
    assert.equal(review.evidence.tasks[0].response,'blocked');
    assert.equal(review.evidence.tasks[1].response,undefined);
    assert.equal(review.evidence.tasks[1].status,'changed');
    await jo.save(31,{status:'Accepted'});
    const confirmed = await jo.capture();
    assert.equal(confirmed.evidence.tasks[0].response,'accepted');
    assert.deepEqual(confirmed.evidence.writeChecks,{attempted:4,readBack:2});
    await jo.save(32,{status:'Accepted'});
    const resubmitted = await jo.capture();
    assert.equal(resubmitted.evidence.tasks[1].response,'accepted');
    assert.deepEqual(resubmitted.evidence.writeChecks,{attempted:5,readBack:3});
});

async function acceptedTaskInTable(t: TestContext) {
    const task = openTask(31,14);
    const jo = await workPage(t,[task],14);
    await jo.capture();
    const open = async () => {
        await jo.page.evaluate(() => { location.hash = '/read/31'; });
        await jo.page.getByRole('heading',{name:task.title}).waitFor();
        return jo.capture();
    };
    await open();
    await jo.save(31,{status:'Accepted'});
    assert.equal((await jo.capture()).evidence.tasks[0].response,'accepted');
    await jo.page.evaluate(() => { location.hash = '/database/7'; });
    await jo.capture();
    return { task, jo, open };
}

test('#697 Chromium rechecks an answered task on return and retains the earlier save receipt', async t => {
    const { task, jo, open } = await acceptedTaskInTable(t);
    task.lastEditor = {id:12};
    task.fields.due_date = '2027-01-15';
    task.revision++;
    const {evidence} = await open();
    assert.equal(evidence.tasks[0].response,undefined);
    assert.equal(evidence.tasks[0].needsResponse,true);
    assert.equal(evidence.tasks[0].discovery,'found');
    assert.deepEqual(evidence.writeChecks,{attempted:1,readBack:1});
    await jo.post('databases/7/records/31',{title:task.title,fields:{},revision:task.revision},'PATCH');
    const fresh = await jo.capture();
    assert.equal(fresh.evidence.tasks[0].response,'accepted');
    assert.equal(fresh.evidence.tasks[0].needsResponse,false);
});

test('#697 Chromium rechecks an assignment after a teammate revises it and the owner edits a different field', async t => {
    const { task, jo, open } = await acceptedTaskInTable(t);
    task.lastEditor = {id:12};
    task.fields.outcome = 'Revised plan';
    task.revision++;
    await jo.save(31,{due_date:'2027-01-15'});
    assert.equal((await jo.capture()).evidence.tasks[0].needsResponse,true);
    const {evidence} = await open();
    assert.equal(evidence.tasks[0].response,undefined);
    assert.equal(evidence.tasks[0].needsResponse,true);
    assert.deepEqual(evidence.writeChecks,{attempted:2,readBack:2});
    await jo.post('databases/7/records/31',{title:task.title,fields:{},revision:task.revision},'PATCH');
    assert.equal((await jo.capture()).evidence.tasks[0].response,'accepted');
});

test('#697 #756 Chromium restores the scheduled goal without crediting it for a previously completed task', async t => {
    const {task,jo,open} = await acceptedTaskInTable(t);
    await open();
    await jo.save(31,{status:'Done',evidence:'Room booked'});
    assert.equal((await jo.capture()).evidence.tasks[0].completed,true);
    task.lastEditor = {id:12};
    task.fields.due_date = '2027-01-15';
    task.revision++;
    await jo.post('databases/7/records/31',{title:task.title,fields:{},revision:task.revision},'PATCH');
    const brief = {id:'resaved',actor:'jo' as const,goal:'Prepare a new class',journal:[],build:'test'};
    const outcome = await runVisit(brief,jo.browser,async visit => {
        assert.equal(visit.work?.tasks[0].completed,true);
        assert.equal(visit.goal,brief.goal);
        assert.equal(visit.objective,'prepare');
        assert.equal(visit.requestedOutcome,'completed');
        assert.deepEqual(visit.work?.writeChecks,{attempted:3,readBack:3});
    },async () => ({kind:'completed',x:0,y:0,text:'Ready'}),Date.now);
    assert.equal(outcome,'deferred');
});

test('#697 Chromium records an unconfirmed write after a verified save even when interrupted before the next capture', async t => {
    const jo = await workPage(t,[openTask(31,14)],14);
    await jo.capture();
    assert.equal(await jo.save(31,{status:'Accepted'}),200);
    const { evidence } = await jo.capture();
    assert.deepEqual(evidence.writeChecks,{attempted:1,readBack:1});
    assert.equal(await jo.save(32,{status:'Accepted'}),404);
    assert.deepEqual(evidence.writeChecks,{attempted:2,readBack:1});
    const finished = await jo.capture();
    assert.equal(finished.saving,false);
    assert.deepEqual(finished.evidence.writeChecks,{attempted:2,readBack:1});
});

test('#697 Chromium distinguishes an explicit same-status save from an unrelated edit', async t => {
    const task = openTask(31,14);
    task.fields.status = 'Accepted';
    const jo = await workPage(t,[task],14);
    await jo.capture();
    await jo.save(31,{due_date:'2027-01-11'});
    const later = (await jo.capture()).evidence.tasks[0];
    assert.equal(later.response,undefined);
    assert.equal(later.needsResponse,true);
    await jo.save(31,{status:'Accepted'});
    assert.equal((await jo.capture()).evidence.tasks[0].response,'accepted');
});

test('#697 Chromium recognizes Edit properties on a task revised between inventory and opening', async t => {
    const task = openTask(31,14);
    task.fields.status = 'Accepted';
    task.lastEditor.id = 14;
    const jo = await workPage(t,[task],14);
    assert.equal((await jo.capture()).evidence.tasks[0].needsResponse,false);
    task.lastEditor.id = 12;
    task.revision += 2;
    task.fields.outcome = 'Revised plan';
    await jo.page.evaluate(() => { location.hash = '/read/31'; });
    await jo.page.locator('.wm-record-properties').waitFor();
    const opened = await jo.capture();
    assert.equal(opened.evidence.tasks[0].discovery,'found');
    assert.equal(opened.evidence.tasks[0].needsResponse,true);
    const update = (fields:object) => jo.post('databases/7/records/31?_locale=user',
        {title:task.title,fields,revision:task.revision},'PATCH');
    assert.equal(await update({}),200);
    const confirmed = await jo.capture();
    assert.equal(confirmed.evidence.tasks[0].response,'accepted');
    assert.equal(confirmed.evidence.tasks[0].needsResponse,false);
    assert.equal(await update({status:'Blocked',evidence:'Room unavailable'}),200);
    const blocked = await jo.capture();
    assert.equal(blocked.evidence.tasks[0].response,'blocked');
    assert.deepEqual(blocked.evidence.writeChecks,{attempted:2,readBack:2});
    assert.equal(jo.beforeWrite.mock.callCount(),2);
});

test('#697 Chromium limits method overrides to versioned updates of verified Tasks records by editors', async t => {
    const path = 'databases/7/records/31';
    const body = {title:'Task 31',fields:{},revision:1};
    for (const [user,route,data,method,inventory] of [
        [14,path,body,'PATCH',false], [17,path,body,'PATCH',true], [14,path,body,'DELETE',true],
        [14,'databases/8/records/31',body,'PATCH',true], [14,'databases/9/records/31',body,'PATCH',true],
        [14,path,{...body,revision:0},'PATCH',true], [14,path,{...body,visibility:'public'},'PATCH',true],
        [14,path+'?_method=DELETE',body,'PATCH',true],
    ] as const) {
        const worker = await workPage(t,[openTask(31,user)],user);
        if (inventory) await worker.capture();
        await assert.rejects(worker.post(route,data,method));
        assert.equal(worker.beforeWrite.mock.callCount(),0);
        await assert.rejects(worker.capture(),/Browser policy stop/);
        await worker.page.context().close();
    }
});

test('#697 Chromium tracks mail, captures, documents and other records separately from task readbacks', async t => {
    const jo = await workPage(t,[openTask(31,14)],14);
    await jo.capture();
    await jo.save(31,{status:'Accepted'});
    const {evidence} = await jo.capture();
    await jo.page.route('**/wp-json/wp-mem/v1/**',async route => {
        t.mock.method(route,'continue',async () => route.fulfill({
            status:route.request().postDataJSON().title === 'Conflict' ? 409 : 201, json:{},
        }));
        await route.fallback();
    });
    assert.equal(await jo.post('databases/8/records',{title:'Plans',visibility:'workspace',
        fields:{from:address('jo'),to:address('mina'),subject:'Plans',body:'Ready'}}),201);
    assert.equal(await jo.post('capture',{kind:'note',title:'Quick note'}),201);
    assert.equal(await jo.post('document',{title:'Guide',status:'draft'}),201);
    assert.equal(await jo.post('databases/9/records',{title:'Workshop'}),201);
    assert.deepEqual(evidence.writeChecks,{attempted:1,readBack:1});
    assert.deepEqual(evidence.otherWrites,{attempted:4,httpOk:4});
    assert.equal(await jo.post('document',{title:'Conflict',status:'draft'}),409);
    assert.deepEqual(evidence.otherWrites,{attempted:5,httpOk:4});
    assert.deepEqual((await jo.capture()).evidence.writeChecks,{attempted:1,readBack:1});
    assert.equal(jo.beforeWrite.mock.callCount(),6);
});

test('#697 Chromium rechecks ownership when a teammate finds the task without help', async t => {
    const task = openTask(31,12);
    const lead = await workPage(t,[task],12);
    assert.ok((await lead.capture()).assist);
    task.fields.owner=14;
    await lead.page.evaluate(() => { location.hash = '/read/31'; });
    await lead.page.locator('.wm-record-properties').waitFor();
    const frame = await lead.capture();
    assert.equal(frame.evidence.tasks[0].status,'changed');
    assert.equal(frame.evidence.tasks[0].discovery,'unseen');
    assert.equal(frame.focus,undefined);
    assert.equal(frame.assist,false);
});

test('#697 Chromium protects active edits, read-only profiles and reassigned work during fallback', async t => {
    const task = openTask(31,17);
    const sam = await workPage(t,[task],17);
    assert.ok((await sam.capture()).assist);
    await sam.page.evaluate(() => {
        const field = document.createElement('textarea');
        document.querySelector('main')!.append(field);
        field.focus();
    });
    assert.equal((await sam.capture()).assist,false);
    await sam.page.evaluate(()=> (document.activeElement as HTMLElement).blur());
    task.fields.owner=14;
    await sam.browser.perform('sam',{kind:'assist'},sam.signal);
    assert.equal(new URL(sam.page.url()).hash,'');
    assert.equal((await sam.capture()).evidence.tasks[0].status,'changed');
});

test('#526 sign in with the verified username and look up the Keychain item by email', async t => {
    const { page, expected } = await offlinePage(t);
    await page.route(site + '/wp-login.php', route => route.fulfill({ contentType: 'text/html',
        body: '<a id="jetpack-sso-button" href="https://wordpress.com/log-in">Sign in</a>' }));
    await page.route('https://wordpress.com/log-in', route => route.fulfill({ contentType: 'text/html', body:
        '<input id="usernameOrEmail" oninput="window.identify(this.value)"><input type="password">' +
        '<button type="submit" onclick="this.textContent=\'Log in\';this.onclick=()=>location.href=\'' + site + '/\'">Continue</button>',
    }));
    const filled: string[] = [];
    await page.exposeFunction('identify', (value: string) => filled.push(value));
    await authenticate(page, expected, (service, email) => {
        assert.equal(service, loginService);
        assert.equal(email, expected.email);
        return 'test value';
    });
    assert.deepEqual(filled, [expected.login]);
    assert.equal(new URL(page.url()).origin, site);
});

test('#526 Chromium delivers only an approved simulated message and sends no address to the observer', async t => {
    const { page, expected } = await offlinePage(t);
    await page.evaluate(() => {
        const fields = ['Subject','From address','To address','Body'].map(name =>
            ({ id: name.split(' ')[0].toLowerCase(), name, type:'text' }));
        Object.assign(window, { wp: { apiFetch: async (req: {path:string;data?:object}) => {
            if (req.path === '/wp-mem/v1/databases') return { databases: [
                { id: 21, title: 'Email', fields, postStatus: 'publish', canCreateRecord: true },
            ] };
            if (req.path !== '/wp-mem/v1/databases/21/records') throw Error('Wrong destination');
            return { record:{id:42,...req.data} };
        } } });
        const input = document.createElement('input');
        const row = document.createElement('table');
        row.innerHTML = '<tr><td>Room change</td><td>venue@guest.invalid</td><td>jo@bfw.invalid</td></tr>';
        document.querySelector('main')!.append(row);
        document.querySelector('main')!.append(input);
        input.focus();
    });
    const letter = { title:'Room change', fields:{ subject:'Venue', body:'Check building',
        from:'venue@guest.invalid', to:address('jo') } };
    const events: number[] = [];
    const delivery = { letter, begin:()=>events.push(0), saved:(id:number)=>events.push(id) };
    await assert.rejects(prepareMail(page,'jo',{...expected,id:11},delivery));
    await assert.rejects(prepareMail(page,'jo',expected,{...delivery,
        letter:{ ...letter, fields:{ ...letter.fields, to:address('leo') } }}));
    const mailbox = await prepareMail(page,'jo',expected,delivery);
    assert.deepEqual(events,[0,42]);
    const browser = await workspace(page, 'jo', expected, () => { throw Error('Unexpected write'); }, mailbox);
    let actions = 0;
    await runVisit({ id:'read', actor:'jo', build:'mock', goal:'Check mail', journal:[] }, browser, async visit => {
        assert.doesNotMatch(JSON.stringify(visit), /@|example.invalid/);
        assert.match(visit.evidence[0], /Room change venue at guest.invalid jo at bfw.invalid/);
    }, async () => ({kind:actions++ ? 'completed' : 'type', x:0, y:0, text:address('jo')}), () => Date.now());
    assert.equal(await page.locator('input').inputValue(), address('jo'));
});

test('#513 Chromium puts internal database and record saves through the write guard', async t => {
    const { page, expected } = await offlinePage(t);
    let writes = 0;
    const browser = await workspace(page, 'jo', expected, () => { writes++; });
    const send = (path: string, body: object) => page.evaluate(async ({ path, body }) => {
        // The context is offline. Only requests approved by the driver reach beforeWrite.
        await fetch('/wp-json/wp-mem/v1/' + path + '?_locale=user', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
        }).catch(() => {});
    }, { path, body });
    await send('capture/matches', { kind: 'task', title: 'Print handouts', text: '', databaseId: 0 });
    assert.equal(writes, 0);
    await browser.capture('jo', new AbortController().signal);
    await send('databases', { title: 'Handbook', description: '', layout: 'table', visibility: 'workspace' });
    assert.equal(writes, 1);
    const record = { title: 'Room setup', fields: {}, templateId: '' };
    await send('databases/12/records', { ...record, visibility: 'private' });
    assert.equal(writes, 2);
    await browser.capture('jo', new AbortController().signal);
    await send('databases/12/records', { ...record, visibility: 'public' });
    assert.equal(writes, 2);
    await assert.rejects(browser.capture('jo', new AbortController().signal), /Browser policy stop/);
});

test('offline Chromium verifies before capture, performs a real gesture and stops on account switch', async t => {
    const { page, expected } = await offlinePage(t);
    let captures = 0;
    const screenshot = page.screenshot.bind(page);
    t.mock.method(page, 'screenshot', (...args: Parameters<typeof page.screenshot>) => { captures++; return screenshot(...args); });
    await assert.rejects(workspace(page, 'jo', { ...expected, id: 11 }, () => {}), /mismatch/);
    assert.equal(captures, 0);
    const browser = await workspace(page, 'jo', expected, () => { throw Error('Unexpected write'); });
    let count = 0;
    const outcome = await runVisit({ id: 'b', actor: 'jo', build: 'mock', goal: 'Read inbox', journal: [] },
        browser, async visit => {
            assert.doesNotMatch(JSON.stringify(visit), /example|never-use/);
            assert.match(visit.evidence.at(-1)!, /Inbox opened/);
        }, async request => {
            assert.ok(request.png && request.png.length > 100);
            if (!count++) return { kind: 'click', x: 30, y: 15, text: '' };
            return { kind: 'completed', x: 0, y: 0, text: 'Read inbox' };
        });
    assert.equal(outcome, 'completed');
    assert.equal(captures, 2);
    await page.evaluate(() => {
        const config = (window as unknown as { wpMemConfig: { userId: number } }).wpMemConfig;
        config.userId = 24;
    });
    await assert.rejects(browser.capture('jo', new AbortController().signal), /mismatch/);
    assert.equal(captures, 2);
});

test('#756 a reply requires an independently read back message to a waiting correspondent', async t => {
    const mail: Row[] = [{ ...openTask(50,14), dbId:8, fields:{ from:address('mina'), to:address('jo') } }];
    const jo = await workPage(t,[],14,mail);
    assert.equal((await jo.capture()).evidence.waiting,1);
    await jo.page.route('**/wp-json/wp-mem/v1/databases/8/records**',async route => {
        t.mock.method(route,'continue',async () => {
            const {title,fields} = route.request().postDataJSON();
            const record = { ...openTask(50+mail.length,14), dbId:8, title, fields, lastEditor:{id:14}, creator:{id:14} };
            mail.push({ ...record,lastEditor:{id:fields.subject === 'Revised' ? 12 : 14} });
            await route.fulfill({ json:{ ok:true,record } });
        });
        await route.fallback();
    });
    for (const [subject,to,replies] of [['Unrelated','leo',0],['Revised','mina',0],['Ready','mina',1]] as const) {
        await jo.post('databases/8/records',{title:mail[0].title,visibility:'workspace',
            fields:{from:address('jo'),to:address(to),subject,body:'Confirmed'}});
        const frame = await jo.capture();
        assert.equal(frame.evidence.replies,replies);
        assert.doesNotMatch(JSON.stringify(frame),/Task 50|Confirmed|@/);
    }
});

test('#756 Chromium acts on named visible controls, never stale, obscured or sensitive fields', async t => {
    const { page, expected } = await offlinePage(t);
    await page.locator('main').evaluate(el => {
        el.innerHTML = '<button hidden>Invisible</button><button disabled>Disabled</button><button>fiction@example.invalid</button>' +
            '<input type="password" aria-label="Private"><input type="email" aria-label="Address">' +
            '<input type="date" aria-label="Due date"><label for="subject">Subject</label><textarea id="subject"></textarea>' +
            '<select aria-label="Status"><option>Open</option><option>Accepted</option><option disabled>Done</option></select>' +
            '<button onclick="this.textContent=\'Saved\'">Save</button><button style="position:fixed;top:2000px">Below</button>' +
            '<button style="position:fixed;top:300px;left:100px">Covered</button><div style="position:fixed;inset:290px 0 0"></div>';
    });
    const driver = await workspace(page,'jo',expected,() => assert.fail('Unexpected write'));
    const signal = AbortSignal.timeout(20000);
    const find = async (label:string) => {
        const {controls} = await driver.capture('jo',signal);
        assert.ok(controls);
        assert.doesNotMatch(JSON.stringify(controls),/Invisible|Disabled|Private|Address|example|Below|Covered|Done|edited/);
        const control = controls.find(c => c.label === label);
        assert.ok(control);
        return control;
    };
    const use = async (label:string,text:string) => {
        const {kind,id} = await find(label);
        return driver.perform('jo',{kind,text,x:id,y:0},signal);
    };
    await use('Due date','2027-01-08');
    await use('Subject','edited');
    assert.equal(await page.locator('textarea').inputValue(),'edited');
    assert.equal(await page.locator('input[type=date]').inputValue(),'2027-01-08');
    assert.deepEqual((await find('Status')).options,['Open','Accepted']);
    await use('Status','Done');
    assert.equal(await page.locator('select').inputValue(),'Open');
    await use('Status','Accepted');
    assert.equal(await page.locator('select').inputValue(),'Accepted');
    const old = await find('Save');
    await page.getByText('Save',{exact:true}).evaluate(el => el.replaceWith(el.cloneNode(true)));
    await driver.perform('jo',{kind:old.kind,x:old.id,y:0,text:''},signal);
    assert.equal(await page.getByText('Saved',{exact:true}).count(),0);
    await use('Save','');
    assert.equal(await page.getByText('Saved',{exact:true}).count(),1);
});

test('#756 hidden duplicate choices, out-of-scope dialogs, invalid dates and stale routes cannot redirect a gesture', async t => {
    const {page,expected} = await offlinePage(t);
    await page.locator('main').evaluate(el => {
        el.innerHTML = '<select aria-label="Owner"><option hidden>Other</option>' +
            '<option hidden value="1">Same</option><option value="2">Same</option><option value="3">Third</option></select>' +
            '<input aria-label="Date" type="date"><button onclick="this.textContent=\'Wrong\'">Save</button>';
        const outside = document.createElement('div');
        outside.innerHTML = '<div role="dialog"><button>Unrelated</button></div>';
        document.body.append(outside);
    });
    const driver = await workspace(page,'jo',expected,() => assert.fail('Unexpected write'));
    const signal = AbortSignal.timeout(15000);
    const controls = async () => (await driver.capture('jo',signal)).controls!;
    const first = await controls();
    assert.doesNotMatch(JSON.stringify(first),/Unrelated|Same|Other/);
    const choose = first.find(c => c.kind === 'select')!;
    assert.deepEqual(choose.options,['Third']);
    await page.locator('option').last().evaluate(el => el.setAttribute('value','4'));
    await driver.perform('jo',{kind:'select',x:choose.id,y:0,text:'Third'},signal);
    assert.equal(await page.locator('select').inputValue(),'Other');
    const date = (await controls()).find(c => c.date)!;
    await driver.perform('jo',{kind:'fill',x:date.id,y:0,text:'2027-02-29'},signal);
    assert.equal(await page.locator('input').inputValue(),'');
    const save = (await controls()).find(c => c.label === 'Save')!;
    await page.evaluate(() => { location.hash = '/database/7'; });
    await driver.perform('jo',{kind:'activate',x:save.id,y:0,text:''},signal);
    assert.equal(await page.getByText('Wrong').count(),0);
});

test('#756 a control with a covered center lets the actor try a different control without a retry', async t => {
    const {page,expected} = await offlinePage(t);
    await page.locator('main').evaluate(el => {
        el.innerHTML = '<button style="height:100px" onclick="this.textContent=\'Wrong\'">First</button>' +
            '<div style="position:fixed;left:0;top:44px;width:75px;height:28px"></div>' +
            '<button onclick="this.textContent=\'Worked\'">Another</button>';
    });
    const driver = await workspace(page,'jo',expected,() => assert.fail('Unexpected write'));
    const signal = AbortSignal.timeout(10000);
    const click = async (label:string) => {
        const {controls} = await driver.capture('jo',signal);
        const item = controls!.find(c => c.label === label)!;
        return driver.perform('jo',{kind:'activate',x:item.id,y:0,text:''},signal);
    };
    assert.match(await click('First'),/^Control unavailable/);
    await click('Another');
    assert.equal(await page.getByText('Wrong').count(),0);
    assert.equal(await page.getByText('Worked').count(),1);
});

test('#756 Chromium distinguishes in-flight writes from rejected or failed saves', async t => {
    const jo = await workPage(t,[openTask(31,14)],14);
    await jo.capture();
    for (const fail of [false,true]) {
        const started = Promise.withResolvers<void>();
        const release = Promise.withResolvers<void>();
        await jo.page.route('**/wp-json/wp-mem/v1/capture',async route => {
            t.mock.method(route,'continue',async () => {
                started.resolve();
                await release.promise;
                return fail ? route.abort() : route.fulfill({status:409});
            });
            await route.fallback();
        },{times:1});
        const done = fail ? jo.page.waitForEvent('requestfailed') : jo.page.waitForEvent('requestfinished');
        const status = jo.post('capture',{kind:'note',title:'Quick note'}).catch(() => 0);
        await started.promise;
        try {
            assert.equal((await jo.capture()).saving,true);
        } finally {
            release.resolve();
            await done;
        }
        assert.equal(await status,fail ? 0 : 409);
        const frame = await jo.capture();
        assert.equal(frame.saving,false);
        assert.deepEqual(frame.evidence.otherWrites,{attempted:fail ? 2 : 1,httpOk:0});
    }
});
