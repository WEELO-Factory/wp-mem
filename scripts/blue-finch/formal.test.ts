import assert from 'node:assert/strict';
import test from 'node:test';
import { DatabaseSync } from 'node:sqlite';
import {
    pilotDays,
    runAllFormalChecks,
} from '../../tests/formal/blue-finch.mts';
import { budget, BudgetPaused, startPilot } from './budget.ts';
import { github, type Ticket, type Tracker } from './github.ts';
import { observer } from './models.ts';
import { runtime } from './runtime.ts';
import { scheduler, type Open } from './scheduler.ts';
import type { Visit } from './visit.ts';

test('#473 formal model checker verifies all Blue Finch safety invariants and documents pre-fix counterexamples', () => {
    const { verified, floatRoundTrip, documentedCounterexamples } = runAllFormalChecks();
    for (const result of verified) {
        assert.equal(result.ok, true, `${result.model}: ${result.counterexample?.reason ?? 'failed'}`);
        for (const [witness, reached] of Object.entries(result.witnessesReached)) {
            assert.equal(reached, true, `${result.model} unreached witness: ${witness}`);
        }
    }
    assert.equal(floatRoundTrip.ok, true, floatRoundTrip.failure ?? undefined);

    const invariantsFound = documentedCounterexamples.map(r => r.counterexample?.invariant);
    assert.deepEqual(invariantsFound, [
        'UncertainWriteAlwaysHeld',
        'NeverDoubleFileByNormalizedTitle',
        'NeverOverwriteHumanTriage(includingPrePlacing)',
    ]);
});

test('#473 regression: normalized-equivalent titles never double-file across a delayed creating receipt', async () => {
    const issues: Ticket[] = [];
    let delayed: Ticket | null = null;
    let createCalls = 0;
    const tracker: Tracker = {
        ...github(() => { throw Error('Unexpected GitHub request'); }),
        list: () => ({ repo: 'repo', issues: [...issues], canFile: true }),
        create(_repo, title, body) {
            createCalls++;
            const ticket: Ticket = { id: 'i' + createCalls, number: createCalls, title, body, state: 'OPEN' };
            if (createCalls === 1) {
                delayed = ticket;
                throw Error('lost response');
            }
            issues.push(ticket);
            return ticket;
        },
        board: () => ({ id: 'board', field: 'status', backlog: 'backlog' }),
        add: (_board, issue) => issue,
        status: () => 'backlog',
        setBacklog: () => {},
    };
    let reviews = 0;
    const worker = runtime(':memory:', tracker, async ({ input }) => {
        reviews++;
        const vid = (input as { latest: Visit }).latest.id;
        return {
            findings: [{
                kind: 'improvement',
                symptom: reviews === 1 ? 'search-missing-project' : 'search-no-project',
                title: reviews === 1 ? 'Search: hides project' : 'Search hides project',
                steps: ['Open search'],
                expected: 'Shows project',
                observed: 'Hides project',
                impact: 'Wrong task opened',
                evidence: [{ visit: vid, step: 1 }],
                duplicateOf: 0,
            }],
        };
    });
    const base: Visit = {
        id: 'v1', actor: 'jo', build: '0.0.16', goal: 'Check search',
        outcome: 'completed', evidence: ['Searched for chairs'],
    };
    worker.enqueue(base);
    worker.enqueue({ ...base, id: 'v2', actor: 'mina' });
    await assert.rejects(worker.drain(), /Reporting incomplete/);
    assert.equal(createCalls, 1);
    assert.equal(worker.status().reports.length, 1);
    assert.equal(worker.status().reports[0].stage, 'creating');

    issues.push(delayed!);
    await worker.drain();
    assert.equal(createCalls, 1);
    assert.equal(issues.length, 1);
    assert.equal(worker.status().reports[0].stage, 'backlog');
    worker.close();
});

test('#473 regression: file() refuses to double-file a pre-existing sibling job while another normalized match is creating', async () => {
    const db = new DatabaseSync(':memory:');
    const issues: Ticket[] = [];
    let createCalls = 0;
    const tracker: Tracker = {
        ...github(() => { throw Error('Unexpected GitHub request'); }),
        list: () => ({ repo: 'repo', issues: [...issues], canFile: true }),
        create(_repo, title, body) {
            createCalls++;
            const ticket: Ticket = { id: 'i' + createCalls, number: createCalls, title, body, state: 'OPEN' };
            issues.push(ticket);
            return ticket;
        },
        board: () => ({ id: 'board', field: 'status', backlog: 'backlog' }),
        add: (_board, issue) => issue,
        status: () => 'backlog',
        setBacklog: () => {},
    };
    const worker = runtime(db, tracker, async () => ({ findings: [] }));
    db.prepare("INSERT INTO jobs(key,title,body,stage) VALUES('k1','Search: hides project','<!-- blue-finch:v1:k1 -->','creating')").run();
    db.prepare("INSERT INTO jobs(key,title,body,stage) VALUES('k2','Search hides project','<!-- blue-finch:v1:k2 -->','ready')").run();

    // Delayed receipt for k1: neither k1 nor k2 may POST a new issue.
    await assert.rejects(worker.drain(), /Reporting incomplete/);
    assert.equal(createCalls, 0);

    // Once k1's receipt arrives, k1 reconciles and k2 becomes duplicate without calling create().
    issues.push({
        id: 'i1', number: 1, title: 'Maintainer renamed issue',
        body: '<!-- blue-finch:v1:k1 -->', state: 'OPEN',
    });
    await worker.drain();
    assert.equal(createCalls, 0);
    assert.deepEqual(
        worker.status().reports.map(r => ({ number: r.number, stage: r.stage })),
        [{ number: 1, stage: 'backlog' }, { number: 1, stage: 'duplicate' }],
    );
    worker.close();
});

test('#473 regression: beforeWrite atomically rejects writes after concurrent lease expiry without losing hold semantics', async () => {
    const db = new DatabaseSync(':memory:');
    let time = Date.parse('2026-12-18T00:55:00Z');
    const tracker: Tracker = {
        ...github(() => { throw Error('Unexpected GitHub request'); }),
        list: () => ({ repo: 'repo', issues: [], canFile: true }),
    };
    const worker = runtime(db, tracker, async ({ model }) => {
        if (model === observer) return { findings: [] };
        return { kind: 'click', x: 1, y: 1, text: '' };
    }, undefined, () => time);

    let capturedBeforeWrite: (() => void) | null = null;
    const gate = Promise.withResolvers<void>();
    const open: Open = async (_person, beforeWrite) => {
        capturedBeforeWrite = beforeWrite;
        return {
            build: 'mock',
            async close() {},
            browser: {
                async capture() {
                    return { width: 1180, height: 840, observation: 'Inbox', png: Buffer.alloc(1) };
                },
                async perform() {
                    await gate.promise;
                    beforeWrite();
                    return 'Saved';
                },
            },
        };
    };
    const plan = scheduler(db, worker, open, () => time);
    plan.setEnabled(true);

    const firstTick = plan.tick();
    // Wait until perform() is parked at the gate before calling beforeWrite().
    while (!capturedBeforeWrite) await new Promise(resolve => setImmediate(resolve));

    // Expire the 15-minute lease and reclaim via a concurrent tick while attempted is still 0.
    time += 15 * 60000;
    await plan.tick();
    const rowAfterReclaim = db.prepare("SELECT state, attempted FROM shifts WHERE actor='jo'").get();
    assert.deepEqual({ ...rowAfterReclaim }, { state: 'interrupted', attempted: 0 });

    // Stalled worker wakes up and invokes beforeWrite(): must throw and must NOT set attempted=1 on the closed shift.
    assert.throws(() => capturedBeforeWrite!(), /Paused or expired visit/);
    const rowAfterAttempt = db.prepare("SELECT state, attempted FROM shifts WHERE actor='jo'").get();
    assert.deepEqual({ ...rowAfterAttempt }, { state: 'interrupted', attempted: 0 });

    gate.resolve();
    await firstTick;
    worker.close();
});

test('#473 conformance: SQLite budget ledger preserves unsettled reservations across Vienna midnight and pilot->week transition', () => {
    const db = new DatabaseSync(':memory:');
    let time = Date.parse('2026-12-18T22:59:55Z'); // 23:59:55 Europe/Vienna
    const ledger = budget(db, () => time);
    startPilot(db, time, 1);

    const settle1 = ledger.reserve(observer, 195904, false, 4096); // 2_163_840 microdollars
    const beforeMidnight = ledger.status();
    assert.equal(beforeMidnight.date, '2026-12-18');
    assert.equal(Math.round(beforeMidnight.held * 1e6), 2_163_840);
    assert.equal(Math.round(beforeMidnight.remaining * 1e6), 2_836_160);

    // Cross Vienna midnight without settling: reservation stays held in Pilot 1.
    time += 10_000;
    const afterMidnight = ledger.status();
    assert.equal(afterMidnight.date, '2026-12-19');
    assert.equal(afterMidnight.held, 0);
    assert.equal(Math.round(afterMidnight.pilot!.held * 1e6), 2_163_840);
    assert.equal(Math.round(afterMidnight.remaining * 1e6), 2_836_160);

    // Settle after midnight: updates original 2026-12-18 row, never misattributed to 2026-12-19.
    settle1({ input_tokens: 1000, output_tokens: 100 });
    const afterSettle = ledger.status();
    assert.equal(afterSettle.spent, 0);
    assert.equal(afterSettle.held, 0);
    assert.equal(Math.round(afterSettle.pilot!.spent * 1e6), 14_000);
    assert.equal(afterSettle.pilot!.held, 0);
    db.close();
});

test('#526 SQLite enforces the modeled company ceiling even on the tenth Vienna date', () => {
    using db = new DatabaseSync(':memory:');
    const day = 86_400_000;
    const start = Date.parse('2027-01-15T12:00:00Z');
    let time = start - 1;
    const ledger = budget(db, () => time);
    startPilot(db, start - 8 * day, pilotDays[1]);
    startPilot(db, start - 7 * day, pilotDays[2]);
    const reserve = () => ledger.reserve(observer, 195904, false, 4096);
    reserve();
    time = start;
    startPilot(db, start, pilotDays[3]);
    assert.equal(ledger.status().pilot?.id, 3);
    assert.equal(ledger.status().pilot?.held, 0);
    assert.equal(ledger.status().remaining, 2.83616);

    // Two $2.16384 holds and one $0.67232 hold fill each real day.
    // The first hold belongs to the previous pilot on the same Vienna date.
    for (let i = 0; i < pilotDays[3]; i++) {
        time = start + i * day;
        if (i > 0) reserve();
        reserve();
        ledger.reserve(observer, 56992, false, 1536);
        assert.equal(ledger.status().remaining, 0);
    }
    time = start + pilotDays[3] * day - 1;
    assert.equal(ledger.status().pilot?.expired, false);
    assert.equal(ledger.status().remaining, 2.16384);
    reserve();
    assert.equal(ledger.status().pilot?.held, 45);
    assert.throws(reserve, BudgetPaused);
    assert.equal(ledger.status().pilot?.held, 45);
});
