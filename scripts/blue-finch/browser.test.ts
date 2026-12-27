import assert from 'node:assert/strict';
import test from 'node:test';
import { chmodSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { access, workspace } from './browser.ts';
import { loginService, readSiteOrigin } from './credentials.ts';
import { enrollment, launch, site } from './profile.ts';
import { runVisit, safeText } from './visit.ts';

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

test('offline Chromium verifies before capture, performs a real gesture and stops on account switch', async t => {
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
    await page.evaluate(() => { (window as any).wpMemConfig.userId = 24; });
    await assert.rejects(browser.capture('jo', new AbortController().signal), /mismatch/);
    assert.equal(captures, 2);
});
