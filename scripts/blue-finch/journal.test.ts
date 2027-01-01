import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { DatabaseSync } from 'node:sqlite';
import { mkdtempSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright';
import { scheduler } from './scheduler.ts';
import { runtime } from './runtime.ts';
import { type Visit } from './visit.ts';
import { type Tracker } from './github.ts';
import { branch, journalData } from './journal.ts';
import { documents } from './journal-view.ts';
import { publisher, writeJournal } from './journal-git.ts';

async function fixture() {
    const db = new DatabaseSync(':memory:');
    const tracker: Tracker = {
        list: () => ({ repo: 'repo', issues: [], canFile: true }),
        create: (_, title, body) => ({ id: 'id', number: 123, title, body, state: 'OPEN' }),
        add: () => 'item', status: () => 'backlog', setBacklog() {},
        board: () => ({ id: 'p', field: 'status', backlog: 'backlog' }),
    };
    const worker = runtime(db, tracker, async request => {
        const { latest } = request.input as { latest: Visit };
        return { findings: latest.actor === 'jo' ? [] : [{
            kind: latest.actor === 'sam' ? 'private' : 'improvement', symptom: 'draft-location',
            title: latest.actor === 'sam' ? 'suppressed-text' : 'Identify the destination',
            observed: 'Location missing', impact: 'Unclear audience', expected: 'State destination',
            duplicateOf: 0, steps: ['Save draft'], evidence: [{ visit: latest.id, step: 1 }],
        }] };
    });
    scheduler(db, worker, async () => { throw Error('Unexpected browser'); });
    const add = async (id: string, actor: Visit['actor'], evidence: string[], note: string) => {
        db.prepare("INSERT INTO shifts(id,actor,scheduled,state,started,finished) VALUES(?,?,'','deferred',?,?)")
            .run(id, actor, 1730000000000 + id.length, 1730000000100 + id.length);
        await worker.finish({ id, actor, goal: 'Prepare lesson', outcome: 'deferred', evidence, build: 'test' }, note);
    };
    await add('mina-1', 'mina', ['Home · visible but not stored', 'Clicked Save', 'Home · Saved “Lesson”'], 'Drafted lesson');
    await add('follow-up', 'jo', ['Lesson · Edit · Draft · hidden body', 'Clicked testLogin', 'Inbox · No updates yet'], 'Contact x@example.com');
    await add('sam-visit-2', 'sam', ['Inbox'], 'No material');
    return { db, worker, add };
}

test('the journal preserves step numbers and issue provenance without passing private content to Git', async t => {
    const { db, worker } = await fixture();
    t.after(() => worker.close());
    const data = journalData(db, ['testLogin']);
    assert.equal(data.visits.length, 3);
    const [mina, jo, sam] = data.visits;
    assert.equal(mina.findings[0].number, 123);
    assert.ok(mina.findings[0].placed);
    assert.equal(mina.findings[0].citations?.[0].step, 1);
    assert.equal(jo.steps.length, 3);
    assert.equal(jo.opened[0].source, mina.id);
    assert.equal(jo.scheduled, 'Manual follow-up');
    assert.equal(sam.findings[0].disposition, 'private');
    assert.doesNotMatch(JSON.stringify(data), /hidden body|visible but not stored|testLogin|suppressed-text|example\.com/);
    db.exec("DELETE FROM review_log; DELETE FROM filing_log");
    const old = journalData(db);
    assert.equal(old.visits[0].findings[0].observed, 'Location missing');
    assert.equal(old.visits[0].findings[0].citations?.[0].step, 1);
});

test('#697 task references connect two visits locally and malformed evidence stays out of the journal', async t => {
    const { db, worker } = await fixture();
    t.after(() => worker.close());
    const change = db.prepare("UPDATE visits SET payload=json_set(payload,'$.work',json(?)) WHERE id=?");
    const from = 'BF-0123456789', task = 'BF-abcdef0123';
    const saved = { ref:from, discovery:'found', status:'Accepted', response:'accepted', needsResponse:false, linked:['jo'] };
    const work = { available:true, waiting:1, mailChecked:true, tasks:[saved], delegated:[{from,task,to:'jo'}] };
    change.run(JSON.stringify(work),'mina-1');
    change.run(JSON.stringify({ ...work, tasks:[{ ...saved, ref:task, discovery:'assisted', linked:[] }], delegated:[] }),'follow-up');
    change.run(JSON.stringify({ ...work, tasks:[{ ...saved, ref:'private text' }] }),'sam-visit-2');
    const data = journalData(db);
    assert.equal(data.visits[0].write,'Task save verified by readback');
    assert.equal(data.visits[2].work,undefined);
    const docs = documents(data);
    for (const text of Object.values(docs)) {
        assert.doesNotMatch(text,/private text/);
        assert.equal(text.split(task).length,3);
    }
    assert.match(docs['README.md'],/delegated to Jo/);
    assert.match(docs['README.md'],/opened after shortcut/);
    assert.match(docs['Journal.html'],/Assignments and handoffs/);
});

test('#697 the journal separates a past save from the response needed on the current revision', async t => {
    const { db, worker } = await fixture();
    t.after(() => worker.close());
    const task = { ref:'BF-0123456789', discovery:'found', status:'Accepted', needsResponse:true, linked:[] };
    const work = { available:true, waiting:0, mailChecked:false, tasks:[task], delegated:[], writeChecks:{attempted:1,readBack:1} };
    const change = db.prepare("UPDATE visits SET payload=json_set(payload,'$.work',json(?)) WHERE id=?");
    change.run(JSON.stringify(work),'follow-up');
    change.run(JSON.stringify({...work,tasks:[{...task,privateResponse:'blocked'}],writeChecks:{attempted:0,readBack:0}}),'sam-visit-2');
    const data = journalData(db);
    assert.equal(data.visits[1].write,'Task save verified by readback');
    const docs = documents(data);
    for (const text of [docs['README.md'],docs['Journal.html']]) {
        assert.match(text,/opened independently · awaiting response · status Accepted/);
        assert.match(text,/opened independently · private note only · blocked/);
    }
});

test('#697 a verified task never hides a separate unconfirmed write in the journal', async t => {
    const { db, worker } = await fixture();
    t.after(() => worker.close());
    const saved = { ref:'BF-0123456789', discovery:'found', status:'Accepted', response:'accepted', needsResponse:false, linked:[] };
    const work = { available:true, waiting:0, mailChecked:false, tasks:[saved], delegated:[] };
    db.exec("UPDATE shifts SET attempted=1 WHERE id='follow-up'");
    const change = db.prepare("UPDATE visits SET payload=json_set(payload,'$.work',json(?)) WHERE id='follow-up'");
    change.run(JSON.stringify(work));
    const legacy = journalData(db).visits[1].write;
    assert.match(legacy,/Task save verified by readback/);
    assert.match(legacy,/unverified|unconfirmed/);
    change.run(JSON.stringify({ ...work, writeChecks:{attempted:2,readBack:1} }));
    const data = journalData(db);
    for (const text of Object.values(documents(data))) {
        assert.match(text,/Task save verified by readback/);
        assert.match(text,/Write attempted, confirmation not captured/);
    }
    change.run(JSON.stringify({ ...work, writeChecks:{attempted:1,readBack:1} }));
    assert.equal(journalData(db).visits[1].write,'Task save verified by readback');
    const mixed = { ...work, writeChecks:{attempted:1,readBack:1}, otherWrites:{attempted:2,httpOk:2} };
    change.run(JSON.stringify(mixed));
    const accepted = journalData(db).visits[1].write;
    assert.match(accepted,/Task save verified by readback/);
    assert.match(accepted,/Server accepted 2 other writes/);
    assert.doesNotMatch(accepted,/unverified|unconfirmed|not captured|lack readback/);
    for (const missed of [{otherWrites:{attempted:3,httpOk:2}}, {writeChecks:{attempted:2,readBack:1}}]) {
        change.run(JSON.stringify({...mixed,...missed}));
        assert.match(journalData(db).visits[1].write,/Write attempted, confirmation not captured/);
    }
    change.run(JSON.stringify({...mixed,tasks:[],writeChecks:{attempted:0,readBack:0}}));
    assert.equal(journalData(db).visits[1].write,'Server accepted 2 other writes');
});

test('the local journal commits once, updates after review, refuses unrelated branches and renders offline', async t => {
    const dir = realpathSync(mkdtempSync(join(tmpdir(), 'blue-finch-journal-')));
    const root = join(dir, 'blue-finch');
    const git = (cwd: string, ...args: string[]) => execFileSync('git', ['-C', cwd, ...args], { encoding: 'utf8', stdio: 'pipe' }).trim();
    const { db, worker, add } = await fixture();
    t.after(() => { worker.close(); rmSync(dir, { recursive: true, force: true }); });
    git(dir, 'init', '-b', 'main');
    git(dir, 'config', 'user.name', 'Journal test');
    git(dir, 'config', 'user.email', 'journal@example.invalid');
    git(dir, 'config', 'commit.gpgsign', 'false');
    git(dir, 'worktree', 'add', '--orphan', '-b', branch, root);
    writeFileSync(join(dir, 'journal-root'), root);
    const publish = publisher(db, dir, () => ['testLogin']);
    assert.equal(publish()?.visits, 3);
    assert.equal(publish(), undefined);
    publish(true);
    assert.equal(git(root, 'rev-list', '--count', 'HEAD'), '1');
    assert.equal(git(dir, 'symbolic-ref', '--short', 'HEAD'), 'main');
    writeFileSync(join(root, 'unrelated'), 'Unrelated');
    git(root, 'add', 'unrelated');
    await add('leo-later-21', 'leo', ['Home'], 'Later shift');
    assert.equal(publish()?.visits, 4);
    assert.equal(git(root, 'rev-list', '--count', 'HEAD'), '2');
    assert.equal(git(root, 'diff', '--cached', '--name-only'), 'unrelated');
    assert.equal(git(root, 'ls-tree', '--name-only', 'HEAD').split('\n').length, 3);
    for (const name of ['README.md', 'Journal.html', 'visits.jsonl']) {
        assert.doesNotMatch(readFileSync(join(root, name), 'utf8'), /suppressed-text|hidden body|x@example.com|testLogin/);
    }
    const browser = await chromium.launch();
    t.after(() => browser.close());
    const page = await browser.newPage({ offline: true });
    const errors: string[] = [];
    page.on('pageerror', e => errors.push(e.name));
    page.on('request', r => { if (!r.url().startsWith('file:')) errors.push('remote request'); });
    await page.goto(pathToFileURL(join(root, 'Journal.html')).href);
    assert.equal(await page.locator('article').count(), 4);
    await page.selectOption('#actor', 'jo');
    assert.equal(await page.locator('article:visible').count(), 1);
    await page.locator('article:visible .links a').click();
    await page.locator('#mina-1').waitFor({ state: 'visible', timeout: 2000 });
    assert.equal(await page.locator('article:visible').count(), 4);
    await page.fill('#search', '#123');
    assert.equal(await page.locator('article:visible').count(), 2);
    await page.locator('#mina-1 .refs a').first().click();
    await page.locator('#mina-1-s1').waitFor({ state: 'visible', timeout: 2000 });
    assert.equal(await page.locator('#mina-1-s1').isVisible(), true);
    for (const width of [360, 960]) {
        await page.setViewportSize({ width, height: 750 });
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    }
    assert.deepEqual(errors, []);
    writeFileSync(join(root, 'README.md'), 'manual edits');
    assert.throws(() => writeJournal(db, root, []), /local edit/);
    assert.equal(readFileSync(join(root, 'README.md'), 'utf8'), 'manual edits');
    git(root, 'switch', '-c', 'other');
    assert.throws(() => writeJournal(db, root, []), /Wrong journal/);
});

test('#756 the local journal distinguishes the requested outcome, verified progress and a reply from a table visit', async t => {
    const {db,worker} = await fixture();
    t.after(() => worker.close());
    const work = {available:true,waiting:2,mailChecked:true,replies:1,tasks:[],delegated:[]};
    db.prepare("UPDATE visits SET payload=json_set(payload,'$.work',json(?),'$.objective','reply','$.requestedOutcome','deferred') WHERE id=?")
        .run(JSON.stringify(work),'follow-up');
    const data = journalData(db);
    const docs = documents(data);
    assert.equal(data.visits[1].objective,'reply');
    assert.equal(data.visits[1].requestedOutcome,'deferred');
    for (const text of [docs['README.md'],docs['Journal.html']]) {
        assert.match(text,/Objective · reply · Actor reported deferred/);
        assert.match(text,/1 reply verified/);
    }
    assert.match(docs['Journal.html'],/value="progressed"/);
});
