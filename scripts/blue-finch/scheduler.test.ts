import test from 'node:test';
import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { calendar, original } from './calendar.ts';
import { scheduler, type Open } from './scheduler.ts';
import { runtime } from './runtime.ts';
import { observer, OpenAICreditError, type Person } from './models.ts';
import { ProfileError } from './profile.ts';
import { github } from './github.ts';

const tracker = {
    ...github(() => { throw Error('Unexpected GitHub request'); }),
    list: () => ({ repo: 'test', issues: [], canFile: true }),
};
const opening = Date.parse('2026-12-18T00:55:00Z');

function fixture() {
    const db = new DatabaseSync(':memory:');
    let time = opening;
    const actors: Person[] = [];
    const journals: string[][] = [];
    let reviews = 0;
    let mode = 'normal';
    const worker = runtime(db, tracker, async request => {
        if (request.model === observer) {
            assert.doesNotMatch(JSON.stringify(request.input), /memo for/);
            reviews++;
            if (mode === 'observer outage') throw Error('offline');
            if (mode === 'credits') throw new OpenAICreditError();
            return { findings: [] };
        }
        const input = request.input as { journal: string[]; name: string };
        journals.push(input.journal);
        if (mode === 'lost save') return { kind: 'click', x: 1, y: 1, text: '' };
        return { kind: 'completed', x: 0, y: 0, text: 'memo for ' + input.name };
    }, undefined, () => time);
    const open: Open = async (person, mark) => {
        actors.push(person);
        if (mode === 'auth') throw new ProfileError('challenge');
        return { build: 'mock', async close() {}, browser: {
            async capture() { return { width: 1180, height: 840, observation: 'Read inbox', png: Buffer.alloc(1) }; },
            async perform() { mark(); throw Error('crashed after save'); },
        } };
    };
    const plan = scheduler(db, worker, open, () => time);
    return { db, worker, plan, actors, journals, reviews: () => reviews,
        advance: (minutes: number) => { time += minutes * 60000; },
        set: (value: string) => { mode = value; } };
}

test('local windows stay in office hours across US, European and Australian clock changes', () => {
    for (const date of ['2027-03-13', '2027-03-15', '2027-03-29', '2027-04-04', '2027-10-04', '2027-11-08']) {
        for (const actor of original) {
            const start = Date.parse(date + 'T00:00:00Z');
            for (let h = 0; h < 24; h++) {
                const time = start + h * 3600000;
                const current = calendar(actor, time);
                if (current.due) {
                    const hour = Number(current.clock.slice(0, 2));
                    assert.ok(hour >= (actor === 'leo' ? 8 : 9) && hour < 18);
                    assert.ok(current.due.id.includes(current.date));
                    assert.ok(current.due.goal.length > 10);
                }
            }
        }
    }
    const winter = calendar('mina', Date.parse('2027-01-05T08:55:00Z'));
    const summer = calendar('mina', Date.parse('2027-06-08T07:55:00Z'));
    assert.equal(winter.clock, '09:55');
    assert.equal(summer.clock, winter.clock);
    assert.ok(winter.due && summer.due);
});

test('default is paused, concurrent ticks claim one visit, downtime skips stale visits, journals are local', async () => {
    const f = fixture();
    await f.plan.tick();
    assert.deepEqual(f.actors, []);
    assert.throws(() => f.plan.request('jo', 'Read'), /Paused/);
    f.plan.setEnabled(true);
    await Promise.all([f.plan.tick(), f.plan.tick()]);
    assert.deepEqual(f.actors, ['jo']);
    f.advance(5 * 60);
    await f.plan.tick();
    assert.deepEqual(f.actors, ['jo', 'jo']);
    assert.deepEqual(f.journals, [[], ['memo for Jo Park']]);
    f.plan.request('mina', 'Do the monthly review');
    await f.plan.tick();
    assert.deepEqual(f.journals[2], []);
    assert.equal(f.reviews(), 3);
    f.plan.setEnabled(false);
    f.advance(24 * 60);
    await f.plan.tick();
    assert.equal(f.actors.length, 3);
    f.worker.close();
});

test('an uncertain save or login challenge holds only that person until inspection', async () => {
    for (const [mode, state] of [['lost save', 'uncertain'], ['auth', 'login']]) {
        const f = fixture();
        f.plan.setEnabled(true);
        f.set(mode);
        await f.plan.tick();
        const hold = f.plan.status().heldProfiles[0];
        assert.equal(hold.state, state);
        f.set('normal');
        f.plan.request('mina', 'Check the handbook');
        f.advance(120);
        await f.plan.tick();
        assert.deepEqual(f.actors, ['jo', 'mina']);
        f.plan.release(String(hold.id));
        await f.plan.tick();
        assert.equal(f.actors.filter(a => a === 'jo').length, 2);
        assert.equal(f.plan.status().heldProfiles.length, 0);
        f.worker.close();
    }
});

test('reclaiming a dead worker never repeats the browser save', async () => {
    const f = fixture();
    f.db.exec("INSERT INTO shifts(id,actor,scheduled,state,started,attempted,lease) VALUES('old','jo','yesterday','active',1,1,2)");
    f.plan.setEnabled(true);
    await f.plan.tick();
    assert.equal(f.plan.status().heldProfiles[0].state, 'uncertain');
    assert.deepEqual(f.actors, []);
    f.worker.close();
});

test('a later report retry does not repeat completed browser work', async () => {
    const f = fixture();
    f.set('observer outage');
    f.plan.setEnabled(true);
    await f.plan.tick();
    assert.equal(f.plan.status().unreviewed.length, 1);
    assert.equal(f.plan.status().recent[0].state, 'completed');
    f.advance(10);
    f.set('normal');
    await f.plan.tick();
    assert.equal(f.reviews(), 1);
    f.advance(6);
    await f.plan.tick();
    assert.equal(f.plan.status().unreviewed.length, 0);
    assert.equal(f.reviews(), 2);
    assert.deepEqual(f.actors, ['jo']);
    f.worker.close();
});

test('an OpenAI credit hold defers the observer and Sol while allowing Claude and preserving queued work', async () => {
    const f = fixture();
    f.set('credits');
    f.plan.setEnabled(true);
    await f.plan.tick();
    assert.ok(f.plan.status().openaiCreditRetry);
    assert.equal(f.worker.canVisit('jo'), false);
    assert.equal(f.worker.canVisit('leo'), false);
    assert.equal(f.worker.canVisit('sam'), true);
    f.plan.request('mina', 'Check the handbook');
    f.plan.request('leo', 'Check the guides');
    await f.plan.tick();
    assert.equal(f.plan.status().unreviewed.length, 2);
    assert.deepEqual(f.actors, ['jo', 'mina']);
    assert.equal(f.reviews(), 1);
    f.set('normal');
    f.plan.retry();
    await f.plan.tick();
    assert.equal(f.reviews(), 4);
    assert.deepEqual(f.actors, ['jo', 'mina', 'leo']);
    assert.equal(f.plan.status().openaiCreditRetry, null);
    assert.deepEqual(f.plan.status().unreviewed, []);
    f.worker.close();
});

test('the 24-hour stop boundary survives a scheduler restart, pause and resume', async () => {
    const f = fixture();
    f.plan.beginPilot();
    assert.throws(() => f.plan.beginPilot(), /already/);
    assert.equal(f.plan.status().budget.pilot?.ends, new Date(opening + 86400000).toISOString());
    f.plan.setEnabled(false);
    f.advance(1439);
    f.plan.setEnabled(true);
    assert.equal(f.plan.enabled(), true);
    f.advance(1);
    assert.equal(f.plan.enabled(), false);
    await f.plan.tick();
    const restarted = scheduler(f.db, f.worker, async () => { throw Error('Should never run'); }, () => opening + 86400001);
    assert.equal(restarted.enabled(), false);
    assert.throws(() => restarted.setEnabled(true), /finished/);
    assert.equal(restarted.report().visits.length, 0);
    assert.equal(restarted.report().costs.length, 0);
    f.worker.close();
});

test('the follow-up week is one-shot and preserves the earlier trial and its evidence', async () => {
    const f = fixture();
    assert.throws(() => f.plan.beginPilot(7));
    f.plan.beginPilot();
    await f.plan.tick();
    assert.equal(f.plan.report().visits.length, 1);
    f.plan.setEnabled(false);
    assert.throws(() => f.plan.beginPilot(7));
    f.advance(24 * 60);
    await f.plan.tick();
    f.plan.beginPilot(7);
    assert.equal(f.plan.report().visits.length, 0);
    assert.equal(f.db.prepare('select count(*) n from visits').get()?.n, 1);
    assert.equal(f.worker.journal('jo').length, 1);
    assert.equal(f.plan.status().budget.pilot?.ends, new Date(opening + 8 * 86400000).toISOString());
    f.plan.setEnabled(false);
    assert.throws(() => f.plan.beginPilot(7));
    f.plan.setEnabled(true);
    f.advance(7 * 24 * 60);
    await f.plan.tick();
    assert.equal(f.plan.enabled(), false);
    assert.throws(() => f.plan.setEnabled(true));
    assert.throws(() => f.plan.beginPilot(7));
    f.worker.close();
});
