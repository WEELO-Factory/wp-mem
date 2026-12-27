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

test('#526 sign in with the verified username and look up the Keychain item by email', async t => {
    const { page, expected } = await offlinePage(t);
    await page.route(site + '/wp-login.php', route => route.fulfill({ contentType: 'text/html',
        body: '<a id="jetpack-sso-button" href="https://wordpress.com/log-in">Sign in</a>' }));
    await page.route('https://wordpress.com/log-in', route => route.fulfill({ contentType: 'text/html', body:
        '<input id="usernameOrEmail"><input type="password">' +
        '<button type="submit" onclick="this.textContent=\'Log in\';this.onclick=()=>location.href=\'' + site + '/\'">Continue</button>',
    }));
    const filled: string[] = [];
    await page.exposeFunction('identify', (value: string) => filled.push(value));
    await page.addInitScript(() => document.addEventListener('input', event => {
        const target = event.target as HTMLInputElement;
        if (target.id === 'usernameOrEmail') (window as any).identify(target.value);
    }));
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
