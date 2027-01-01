import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempDisposableSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import test from 'node:test';
import { companyTime, schedule, companyDays, deliveryFor } from './company.ts';
import { budget, startPilot, pilotWindow } from './budget.ts';
import { original } from './calendar.ts';
import { people, team } from './models.ts';
import { visitSchema, safeText } from './visit.ts';
import { checkAccounts } from './profile.ts';
import { isAddress, address, validLetter, mailboxId } from './mail.ts';
import { access } from './browser.ts';
import { site } from './profile.ts';
import { scheduler, type Open } from './scheduler.ts';
import { runtime } from './runtime.ts';
import { observer } from './models.ts';
import { github } from './github.ts';
import { journalData } from './journal.ts';

const day = 86400000;
const start = Date.parse('2027-03-01T22:17:43Z');

test('#526 standalone doctor checks the original roster and sees company activation in the live WAL', () => {
    using fixture = mkdtempDisposableSync(join(tmpdir(), 'blue-finch-doctor-'));
    const home = join(fixture.path, 'Library', 'Application Support', 'Blue Finch');
    mkdirSync(home, { recursive: true });
    writeFileSync(join(home, 'site-origin'), 'https://workshop.example.invalid', { mode: 0o600 });
    function enroll(roster: readonly string[]) {
        const accounts = Object.fromEntries(roster.map((p, i) =>
            [p, { id: i + 1, login: p, email: p + '@example.invalid' }]));
        writeFileSync(join(home, 'accounts.json'), JSON.stringify(accounts));
    }
    function check(expected: 'OK' | 'FAIL', ...args: string[]) {
        // Deny writes and subprocesses, including Keychain and GitHub. Only
        // inspect the enrollment result, independent of those other checks.
        const run = spawnSync(process.execPath, ['--permission', '--allow-fs-read=*',
            join(import.meta.dirname, 'cli.ts'), 'doctor', ...args], { encoding: 'utf8', env: { HOME: fixture.path } });
        assert.match(run.stdout + run.stderr, new RegExp('^' + expected + ' Enrolled accounts\\b', 'm'));
    }
    const file = join(home, 'observer.sqlite');
    enroll(original.slice(1));
    check('FAIL');
    enroll(original);
    check('OK');
    assert.ok(!existsSync(file));
    check('FAIL', 'company');
    using db = new DatabaseSync(file);
    db.exec('PRAGMA journal_mode=WAL; SELECT 1 FROM sqlite_schema');
    check('OK');
    budget(db);
    startPilot(db, start, 1);
    check('OK');
    startPilot(db, start + day, 7);
    check('OK');
    // Only the WAL contains the move to twelve people.
    db.exec('PRAGMA wal_checkpoint(TRUNCATE)');
    startPilot(db, start + 8 * day, companyDays);
    check('FAIL');
    enroll(people);
    check('OK');
});

test('#526 twelve distinct people and independent logins, including one GM and two managers', () => {
    const reports = (name: string | null) => people.filter(p => team[p].reportsTo === name);
    assert.equal(people.length, 12);
    assert.deepEqual(reports(null), ['alex']);
    assert.deepEqual(reports('alex').sort(), ['mina','noor']);
    assert.equal(reports('mina').length + reports('noor').length, 9);
    assert.equal(new Set(people.map(p => team[p].zone)).size, 12);
    assert.equal(people.filter(p => team[p].model === team.jo.model).length, 6);
    const accounts = Object.fromEntries(people.map((p, i) => [p, { id: i+1, login: 'user'+i, email: p+'@example.invalid' }]));
    checkAccounts(accounts, people);
    for (const change of [{ id: accounts.jo.id }, { login: accounts.jo.login }, { email: 'wrong@example.invalid' }]) {
        assert.throws(() => checkAccounts({ ...accounts, remy: { ...accounts.remy, ...change } }, people));
    }
    assert.throws(() => checkAccounts({ ...accounts, kai: undefined }, people));
});

test('#526 90 business days in nine actual days with 180 distinct local shifts across DST', () => {
    assert.equal(companyTime(start, start + 360000), start + 3600000);
    assert.equal(companyTime(start, start + 144 * 60000), start + day);
    assert.equal(companyTime(start, start + companyDays * day), start + 90 * day);
    const slots = schedule(start);
    assert.deepEqual(schedule(start), slots);
    assert.equal(slots.length, 180);
    assert.equal(new Set(slots.map(s => s.id)).size, 180);
    assert.equal(slots.filter(s => deliveryFor(s)).length, 45);
    assert.equal(new Set(slots.map(s => s.workshop)).size, 15);
    for (const p of people) assert.equal(slots.filter(s => s.actor === p).length, 15);
    for (const slot of slots) {
        const { actor, id, goal, local, at } = slot;
        assert.ok(at >= start && at < start + 90 * day);
        assert.equal(new Intl.DateTimeFormat('sv-SE', { timeZone: team[actor].zone,
            dateStyle: 'short', timeStyle: 'short' }).format(at), local);
        assert.ok(+local.slice(11,13) >= 8 && +local.slice(11,13) < 18);
        visitSchema.parse({ actor, id, goal, evidence: ['Checked mail'], outcome: 'completed', build: 'mock' });
        const letter = deliveryFor(slot);
        if (letter) {
            assert.notEqual(actor, 'sam');
            assert.equal(letter.fields.to, address(actor));
            assert.ok(letter.title.includes(slot.workshop) && goal.includes(slot.workshop));
            assert.ok(!goal.includes(letter.fields.body));
        }
    }
});

test('#526 each full company day gives two people a full local shift across the autumn clock change', () => {
    for (const epoch of ['2027-10-24T05:59:59.983Z', '2027-10-30T08:03:00Z', '2027-11-06T15:15:00Z']) {
        const start = Date.parse(epoch);
        const slots = schedule(start);
        for (let d = 0; d < 90; d++) {
            const base = start + d * day;
            const pair = slots.filter(s => s.at >= base && s.at < base + day);
            assert.equal(pair.length, 2);
            assert.notEqual(pair[0].actor, pair[1].actor);
            for (const s of pair) {
                assert.ok(s.at + 3600000 <= base + day);
                assert.ok(+s.local.slice(11, 13) >= 8 && +s.local.slice(11, 13) <= 16);
            }
        }
    }
});

test('#526 March clock change, pause and restart cannot refresh the actual cost cap or move the cutoff', () => {
    let time = start - 8*day;
    const db = new DatabaseSync(':memory:');
    const book = budget(db, () => time);
    assert.throws(() => startPilot(db, time, companyDays));
    startPilot(db, time, 1);
    time += day;
    startPilot(db, time, 7);
    assert.throws(() => startPilot(db, time, companyDays));
    time = start;
    startPilot(db, time, companyDays);
    assert.equal(pilotWindow(db)?.ends, start + 9 * day);
    assert.equal(book.status().pilot?.limit, 45);
    book.reserve(team.jo.model, 100000, false, 10);
    const initial = book.status();
    time += 6 * 60000;
    assert.equal(budget(db, () => time).status().held, initial.held);
    assert.ok(initial.held > 0);
    time += 144 * 60000;
    assert.equal(book.status().pilot?.held, initial.held);
    assert.equal(book.status().held, 0);
    time = start + 9 * day;
    assert.ok(book.status().paused);
    assert.throws(() => startPilot(db, time, companyDays));
    db.close();
});

test('#526 simulated mail permits only fictional participants and keeps addresses out of reports', () => {
    const fields = {subject:'Room change', from:address('jo'), to:'venue@guest.invalid', body:'Is there space?'};
    assert.ok(isAddress(fields.from));
    assert.ok(!safeText(fields.from));
    assert.ok(validLetter(fields, 'jo'));
    assert.ok(!validLetter(fields, 'alex'));
    assert.ok(validLetter({...fields, to:address('mina')}, 'jo'));
    for (const change of [{to:'test@example.com'}, {to:'nobody@bfw.invalid'}, {to:'venue@guest.invalid.example'},
        {from:'jo'}, {body:'Contact test@example.com'}, {subject:' '}, {bcc:'unseen'}]) {
        assert.ok(!validLetter({...fields,...change}, 'jo'));
    }
});

test('#526 only workspace messages in the verified table may contain simulated addresses', () => {
    const table = { id: 21, title: 'Email', postStatus: 'publish', canCreateRecord: true,
        fields: ['Subject', 'From address', 'To address', 'Body'].map(name =>
            ({ id: name.split(' ')[0].toLowerCase(), name, type: 'text' })) };
    const mailbox = mailboxId([table], 'jo');
    assert.equal(mailbox, 21);
    for (const list of [[], [table, table], [{...table, fields:[]}], [{...table, postStatus:'private'}]]) {
        assert.throws(() => mailboxId(list, 'jo'));
    }
    assert.throws(() => mailboxId([table], 'sam'));
    const url = new URL('/wp-json/wp-mem/v1/databases/21/records', site);
    const fields = {subject:'Time', from:address('jo'), to:address('mina'), body:'Is this local time?'};
    const data = {title:'Thread 1', fields, templateId:'', visibility:'workspace'};
    assert.equal(access(url, 'POST', data, 'jo', 1, mailbox), 'write');
    assert.equal(access(url, 'POST', data, 'jo', 1, 25), 'block');
    assert.equal(access(url, 'POST', data, 'sam', 1, mailbox), 'block');
    assert.equal(access(url, 'POST', data, 'alex', 1, mailbox), 'block');
    assert.equal(access(url, 'POST', {...data, visibility:'private'}, 'jo', 1, mailbox), 'block');
    assert.equal(access(url, 'POST', {...data, templateId:1}, 'jo', 1, mailbox), 'block');
    assert.equal(access(new URL(url.href + '/7'), 'PATCH', {revision:1,fields:{body:'edit'}}, 'jo', 1, mailbox), 'block');
    assert.equal(access(new URL('/wp-json/wp-mem/v1/capture', site), 'POST',
        {kind:'task',title:'Task',databaseId:21}, 'jo', 1, mailbox), 'block');
});

test('#526 repeated ticks, restart, pause and a lost delivery receipt keep the correct work and time', async t => {
    const db = new DatabaseSync(':memory:');
    let time = start;
    const calls: { localTime: string; directory: unknown[] }[] = [];
    const worker = runtime(db, {
        ...github(() => { throw Error('Unexpected GitHub request'); }),
        list: () => ({ repo:'test', issues:[], canFile:true }),
    }, async request => {
        if (request.model === observer) return { findings: [] };
        calls.push(request.input as typeof calls[number]);
        return { kind:'completed', text:'I checked the room.', x:0, y:0 };
    }, undefined, () => time);
    t.after(() => worker.close());
    startPilot(db, start - 8 * day, 1);
    startPilot(db, start - 7 * day, 7);
    const sent: string[] = [];
    let fail = false;
    const open: Open = async (actor, _mark, company) => {
        const m = company?.delivery;
        if (m) {
            assert.equal(m.letter.fields.to, address(actor));
            m.begin();
            assert.throws(() => m.begin(), /UNIQUE constraint failed: deliveries.visit/);
            sent.push(m.letter.title);
            if (fail) throw Error('Connection interrupted');
            m.saved(123);
            m.saved(456);
        }
        return { build: 'test', async close() {}, browser: {
            async capture() { return { width:1180, height:840, observation:'Home', png:Buffer.alloc(1) }; },
            async perform() { throw Error('Unexpected action'); },
        } };
    };
    const service = () => scheduler(db, worker, open, () => time);
    const first = service();
    first.beginPilot(companyDays);
    const shifts = schedule(start).filter(s => deliveryFor(s));
    time = start + (shifts[0].at - start) / 10;
    await Promise.all([first.tick(), first.tick()]);
    const afterRestart = service();
    await afterRestart.tick();
    assert.equal(sent.length, 1);
    assert.equal(calls[0].directory.length, 12);
    assert.equal(calls[0].localTime, new Intl.DateTimeFormat('en-GB', {
        timeZone: team[shifts[0].actor].zone, dateStyle:'full', timeStyle:'short',
    }).format(shifts[0].at));
    const [saved] = afterRestart.report().visits;
    assert.equal(saved.writeAttempted, 0);
    assert.equal(saved.deliveredRecord, 123);
    const entry = journalData(db).visits[0];
    assert.equal(entry.incoming, 'Simulated mail delivered');
    assert.equal(entry.companyLocal?.slice(0,16), shifts[0].local);
    assert.ok(!JSON.stringify(entry).includes(sent[0]));
    first.setEnabled(false);
    time = start + (shifts[1].at - start) / 10;
    await afterRestart.tick();
    assert.equal(sent.length, 1);
    time = start + (shifts[2].at - start) / 10;
    afterRestart.setEnabled(true);
    fail = true;
    await afterRestart.tick();
    await afterRestart.tick();
    assert.equal(sent.length, 2);
    assert.equal(sent[1], deliveryFor(shifts[2])!.title);
    assert.equal(afterRestart.status().heldProfiles[0].actor, shifts[2].actor);
    assert.equal(afterRestart.status().heldProfiles[0].state, 'uncertain');
    afterRestart.release(shifts[2].id);
    await service().tick();
    assert.equal(sent.length, 2);
    time = start + 9 * day;
    await afterRestart.tick();
    assert.equal(afterRestart.enabled(), false);
    assert.throws(() => afterRestart.setEnabled(true));
});

test('#756 when queues are empty each working role has one concrete deliverable and the instructor stays read-only', () => {
    for (const {actor,goal} of schedule(Date.UTC(2027,0,1))) {
        if (actor === 'sam') assert.match(goal,/read-only/);
        else assert.match(goal,/\b(save|draft|write|record)\b/i);
    }
});
