import assert from 'node:assert/strict';
import test from 'node:test';
import { DatabaseSync } from 'node:sqlite';
import { chmodSync, mkdtempDisposableSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { z } from 'zod';
import { budget, BudgetPaused, inspectPilot, startPilot } from './budget.ts';
import { companyDays } from './company.ts';
import { modelClient, observer, OpenAICreditError, team } from './models.ts';

test('#526 doctor reads a cleanly closed WAL ledger without creating SQLite sidecars', () => {
    using dir = mkdtempDisposableSync(join(tmpdir(), 'blue-finch-closed-'));
    const name = 'ledger #1 ? 100%.sqlite';
    const file = join(dir.path, name);
    const day = 86400000;
    {
        using db = new DatabaseSync(file);
        db.exec('PRAGMA journal_mode=WAL');
        budget(db);
        startPilot(db, 0, 1);
        startPilot(db, day, 7);
        startPilot(db, 8 * day, companyDays);
    }
    assert.deepEqual(readdirSync(dir.path), [name]);
    const before = readFileSync(file);
    chmodSync(dir.path, 0o500);
    try {
        assert.equal(inspectPilot(file)?.id, 3);
    } finally { chmodSync(dir.path, 0o700); }
    assert.equal(inspectPilot(file)?.id, 3);
    assert.deepEqual(readdirSync(dir.path), [name]);
    assert.deepEqual(readFileSync(file), before);
});

test('#526 doctor never creates a ledger or guesses the roster during WAL recovery', () => {
    using dir = mkdtempDisposableSync(join(tmpdir(), 'blue-finch-recovery-'));
    const file = join(dir.path, 'observer.sqlite');
    assert.equal(inspectPilot(file), undefined);
    assert.deepEqual(readdirSync(dir.path), []);
    writeFileSync(file, '');
    assert.equal(inspectPilot(file), undefined);
    writeFileSync(file + '-wal', '');
    assert.throws(() => inspectPilot(file), /pending recovery/);
    assert.deepEqual(readdirSync(dir.path).sort(), ['observer.sqlite', 'observer.sqlite-wal']);
});

test('credit rejections release only their own reservation and ambiguous responses keep theirs', async t => {
    const db = new DatabaseSync(':memory:');
    t.after(() => db.close());
    const ledger = budget(db);
    const call = modelClient(ledger, () => 'example');
    const request = { model: observer, instructions: 'test', input: {}, schema: z.strictObject({}) } as const;
    let response: Response;
    t.mock.method(globalThis, 'fetch', async () => response);
    const error = { type: 'insufficient_quota', code: 'credit_balance_exhausted' };
    response = Response.json({ error }, { status: 503 });
    await assert.rejects(call(request), /503/);
    const held = ledger.status().held;
    assert.ok(held > 0);
    response = Response.json({ error }, { status: 429 });
    await assert.rejects(call(request), OpenAICreditError);
    assert.equal(ledger.status().held, held);
    assert.equal(ledger.status().spent, 0);
    assert.equal(db.prepare('SELECT status FROM rejections').get()?.status, 429);
    response = Response.json({ error, usage: { output_tokens: 2 } }, { status: 429 });
    await assert.rejects(call(request), /429/);
    assert.equal(ledger.status().held, held * 2);
    response = new Response('', { status: 400 });
    await assert.rejects(call(request), /400/);
    assert.equal(ledger.status().held, held * 3);
});

test('one daily ledger covers both providers and the observer, with conservative cache accounting', () => {
    const db = new DatabaseSync(':memory:');
    const ledger = budget(db);
    const pending = Object.values(team).map(p => ledger.reserve(p.model, 1000, true, 1536));
    const review = ledger.reserve(observer, 500, false, 4096);
    assert.ok(ledger.status().held > 0.6);
    for (const settle of pending) settle({ input_tokens: 1000, output_tokens: 100, cache_creation_input_tokens: 200 });
    review({ input_tokens: 1000, output_tokens: 100 });
    // Six Sol receipts, six Opus receipts with cache writes, and one Astra review.
    assert.equal(ledger.status().spent, (6 * 3500 + 6 * 7600 + 14000) / 1e6);
    assert.equal(ledger.status().held, 0);
    db.close();
});

test('overlapping reservations cannot overspend, including after a crash or across Vienna midnight', t => {
    const dir = mkdtempSync(join(tmpdir(), 'blue-finch-budget-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const path = join(dir, 'ledger.sqlite');
    let time = Date.parse('2026-07-12T21:59:58Z');
    const first = new DatabaseSync(path);
    const second = new DatabaseSync(path);
    const a = budget(first, () => time);
    const b = budget(second, () => time);
    a.reserve(observer, 195904, false, 4096);
    b.reserve(observer, 195904, false, 4096);
    assert.equal(a.status().held, 4.32768);
    first.close();
    assert.throws(() => b.reserve(observer, 51000, false, 4096), BudgetPaused);
    second.close();
    const reopen = new DatabaseSync(path);
    const c = budget(reopen, () => time);
    assert.throws(() => c.reserve(team.mina.model, 1, false, 1), BudgetPaused);
    time += 2000;
    assert.equal(c.status().date, '2026-07-13');
    assert.equal(c.status().remaining, 5);
    c.reserve(team.sam.model, 1, false, 1);
    reopen.close();
});

test('no fetch on overflow, lost or malformed receipts keep the full reservation', async t => {
    const db = new DatabaseSync(':memory:');
    t.after(() => db.close());
    const ledger = budget(db);
    let count = 0;
    t.mock.method(globalThis, 'fetch', async () => {
        if (++count === 1) throw Error('timeout');
        return Response.json({ usage: { output_tokens: 30 } });
    });
    const call = modelClient(ledger, () => 'example');
    const request = { model: observer, instructions: 'test', input: {}, schema: z.strictObject({}) } as const;
    await assert.rejects(call(request), /timeout/);
    const held = ledger.status().held;
    await assert.rejects(call(request), /Usage unavailable/);
    assert.equal(ledger.status().held, 2 * held);
    await assert.rejects(call({ ...request, input: 'a'.repeat(210000) }), /outside supported/);
    ledger.reserve(observer, 195904, false, 4096);
    ledger.reserve(observer, 195904, false, 4096);
    await assert.rejects(call({ ...request, input: 'a'.repeat(45000) }), BudgetPaused);
    assert.equal(count, 2);
});

test('a 24 hour pilot never gets another five dollars at midnight', async () => {
    const db = new DatabaseSync(':memory:');
    let time = Date.parse('2026-12-18T22:59:55Z');
    const ledger = budget(db, () => time);
    startPilot(db, time);
    ledger.reserve(observer, 195904, false, 4096);
    ledger.reserve(observer, 195904, false, 4096);
    time += 10000;
    assert.equal(ledger.status().date, '2026-12-19');
    assert.equal(ledger.status().remaining, 0.67232);
    assert.throws(() => ledger.reserve(observer, 51000, false, 4096), BudgetPaused);
    assert.equal(ledger.status().pilot?.exhausted, true);
    db.close();
});

test('the week keeps today’s spend, resets daily limits at Vienna midnight and caps the entire 168 hours', () => {
    const db = new DatabaseSync(':memory:');
    let time = Date.parse('2026-12-18T12:41:37Z');
    const ledger = budget(db, () => time);
    startPilot(db, time);
    time += 86400000 - 1000;
    ledger.reserve(observer, 195904, false, 4096);
    assert.throws(() => startPilot(db, time, 7));
    time += 2000;
    startPilot(db, time, 7);
    const first = ledger.status();
    assert.equal(first.pilot?.held, 0);
    assert.equal(first.pilot?.limit, 35);
    assert.equal(first.remaining, 2.83616);
    assert.equal(Date.parse(first.pilot!.ends) - time, 168 * 3600000);
    ledger.reserve(observer, 195904, false, 4096);
    assert.throws(() => ledger.reserve(observer, 51000, false, 4096), BudgetPaused);
    assert.equal(ledger.status().paused, true);
    assert.equal(ledger.status().pilot?.exhausted, false);
    time = Date.parse('2026-12-19T23:00:00Z');
    assert.equal(ledger.status().paused, false);
    assert.equal(ledger.status().remaining, 5);
    assert.equal(ledger.status().pilot?.held, 2.16384);
    for (let i = 0; i < 6; i++) {
        ledger.reserve(observer, 195904, false, 4096);
        ledger.reserve(observer, 195904, false, 4096);
        ledger.reserve(observer, 55000, false, 1536);
        time += 86400000;
    }
    assert.ok(ledger.status().remaining < 5);
    ledger.reserve(observer, 195904, false, 4096);
    assert.throws(() => ledger.reserve(observer, 195904, false, 4096), BudgetPaused);
    assert.equal(ledger.status().pilot?.exhausted, true);
    assert.equal(db.prepare('SELECT exhausted FROM pilot WHERE id=1').get()?.exhausted, 0);
    db.close();
});
