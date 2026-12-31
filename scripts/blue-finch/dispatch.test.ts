import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import test, { type TestContext } from 'node:test';
import { budget, spendingRoom, startPilot } from './budget.ts';
import { companyDays, companyTime, localTime, schedule, speed } from './company.ts';
import { choose, opportunities } from './dispatch.ts';
import { github } from './github.ts';
import { observer, people, team, type Person } from './models.ts';
import { runtime } from './runtime.ts';
import { scheduler, type Open } from './scheduler.ts';
import { priorities, type Priorities, type Row } from './work.ts';

const minute = 60000;
const day = 1440 * minute;
const start = Date.parse('2027-01-06T15:00:00Z');

function fixture(t: TestContext, metered = false) {
    const db = new DatabaseSync(':memory:');
    let time = start;
    const actors: Person[] = [];
    const priorities: Priorities = new Map();
    const scan = t.mock.fn(async (_person: Person) => priorities);
    const book = budget(db, () => time);
    const worker = runtime(db, {
        ...github(() => { throw Error('Unexpected GitHub request'); }),
        list: () => ({ repo:'test', issues:[], canFile:true }),
    }, async request => {
        const review = request.model === observer;
        if (metered) {
            if (review) book.reserve(observer,53000,false,4096)({input_tokens:11200,output_tokens:350});
            else for (let i=0;i<17;i++) {
                book.reserve(request.model,11000,true,4096)({
                    input_tokens:request.model === team.mina.model ? 4700 : 2850, output_tokens:110,
                });
            }
        }
        return review ? { findings: [] } : { kind:'completed', text:'Checked work.', x:0, y:0 };
    }, undefined, () => time);
    t.after(() => worker.close());
    startPilot(db, time - 8 * day, 1);
    startPilot(db, time - 7 * day, 7);
    const open: Open = async (person, _mark, company) => {
        actors.push(person);
        if (metered && company?.delivery) {
            company.delivery.begin();
            company.delivery.saved(actors.length);
        } else assert.equal(company?.delivery, undefined);
        return { build: 'test', async close() {}, browser: {
            async capture() { return { width:1180, height:840, observation:'Home', png:Buffer.alloc(1) }; },
            async perform() { throw Error('Unexpected action'); },
        }};
    };
    const restart = () => scheduler(db, worker, open, () => time, scan);
    const plan = restart();
    plan.beginPilot(companyDays);
    return { plan, db, restart, actors, priorities, scan, book,
        advance(realMinutes:number) { time += realMinutes * minute; } };
}

test('#700 a new assignment gets a local shift ahead of routine work once across overlapping ticks and restart', async t => {
    const f = fixture(t);
    f.priorities.set('alex','assignment');
    f.priorities.set('mina','mail');
    assert.equal(localTime('alex',start).slice(11,13),'10');
    assert.ok(!schedule(start).some(s=>s.actor==='alex' && s.at<=start));
    await Promise.all([f.plan.tick(),f.plan.tick()]);
    await f.restart().tick();
    assert.deepEqual(f.actors,['alex']);
    const [visit] = f.plan.report().visits;
    assert.equal(visit.scheduled,localTime('alex',start));
    assert.equal(visit.reviewed,1);
    assert.ok(String(visit.id).startsWith('alex-'));
    f.advance(6);
    f.priorities.set('inez','handoff');
    await f.restart().tick();
    assert.deepEqual(f.actors,['alex','inez']);
    assert.equal(f.plan.report().visits[1].scheduled,localTime('inez',companyTime(start,start+6*minute)));
});

test('#700 a large early charge paces automatic work without latching a budget pause or resetting on restart', async t => {
    const f = fixture(t);
    f.priorities.set('alex','assignment');
    for (let i=0;i<2;i++) f.book.reserve(observer, 125000, false, 500)({input_tokens:125000,output_tokens:1});
    await f.plan.tick();
    await f.restart().tick();
    assert.equal(f.scan.mock.callCount(),0);
    assert.equal(f.book.status().paused,false);
    assert.deepEqual(f.actors,[]);
    f.advance(288);
    await f.plan.tick();
    assert.deepEqual(f.actors,['alex']);
    assert.equal(f.book.status().limit,5);
    assert.equal(f.book.status().pilot!.limit,45);
});

test('#700 queued requests keep their goals and take priority over an automatic visit', async t => {
    const f=fixture(t);
    f.priorities.set('alex','assignment');
    f.plan.request('mina','Check the stock count.');
    await f.plan.tick();
    assert.deepEqual(f.actors,['mina']);
    assert.equal(f.plan.status().queued.length,0);
    assert.equal(f.scan.mock.callCount(),0);
});

test('#700 a failed work check falls back to a real rotation window without replaying missed mail', async t => {
    const f=fixture(t);
    f.scan.mock.mockImplementation(async () => { throw Error('Read failed'); });
    await f.plan.tick();
    assert.equal(f.actors.length,0);
    const slot=schedule(start).find(s=>s.at>start && s.actor==='kai')!;
    f.advance((slot.at-start)/speed/minute);
    await f.plan.tick();
    await f.restart().tick();
    assert.deepEqual(f.actors,[slot.actor]);
    assert.equal(f.plan.report().visits[0].id,slot.id);
});

test('#700 a failed check just before a rotation still delivers its customer message once', async t => {
    const f = fixture(t, true);
    f.scan.mock.mockImplementation(async () => { throw Error('Read failed'); });
    const slot = schedule(start).find(s => s.actor === 'jo')!;
    f.advance((slot.at - start) / speed / minute - 5 / 60);
    await f.plan.tick();
    await f.plan.tick();
    assert.equal(f.scan.mock.callCount(), 1);
    assert.deepEqual(f.actors, []);
    const tickSeconds = 61;
    for (let i = 0; i < 6; i++) {
        f.advance(tickSeconds / 60);
        await f.plan.tick();
    }
    await f.restart().tick();
    assert.deepEqual(f.actors, ['jo']);
    const [visit] = f.plan.report().visits;
    assert.equal(visit.id, slot.id);
    assert.equal(visit.deliveredRecord, 1);
    assert.equal(visit.reviewed, 1);
});

test('#700 a rotation cannot preempt a handoff while another tick is checking work', async t => {
    const f = fixture(t, true);
    const slot = schedule(start).find(s => s.actor === 'jo')!;
    f.advance((slot.at - start) / speed / minute);
    const check = Promise.withResolvers<Priorities>();
    f.scan.mock.mockImplementationOnce(() => check.promise);
    const first = f.plan.tick();
    await f.plan.tick();
    check.resolve(new Map([['leo', 'handoff']]));
    await first;
    assert.deepEqual(f.actors, ['leo']);
    assert.equal(f.plan.report().visits[0].deliveredRecord, null);
});

test('#700 held and off-duty profiles cannot scan or claim work, even after restart', async t => {
    const f=fixture(t);
    f.priorities.set('alex','handoff');
    f.priorities.set('jo','assignment');
    f.priorities.set('noor','mail');
    f.db.prepare("INSERT INTO shifts(id,actor,state,started) VALUES('unclear','alex','uncertain',?)").run(start-1);
    await f.restart().tick();
    assert.deepEqual(f.actors,['noor']);
    assert.ok(!['alex','jo'].includes(f.scan.mock.calls[0].arguments[0]));
    f.advance(companyDays*1440);
    await f.restart().tick();
    assert.equal(f.plan.enabled(),false);
    assert.equal(f.scan.mock.callCount(),1);
});

test('#700 the owner handles a new assignment, the manager handles an evidenced blocker and closed work drops out', () => {
    const members = new Map<number,Person>([[4,'mina'],[5,'alex'],[6,'jo']]);
    const row:Row = {id:23,dbId:6,revision:1,postStatus:'publish',title:'Private information',creator:{id:5},
        lastEditor:{id:5},fields:{owner:4,status:'Open'}};
    const only = (p:Person, key:string) => assert.deepEqual([...priorities(members,[row],[])],[[p,key]]);
    only('mina','handoff');
    row.lastEditor.id=4;
    row.fields.status='Accepted';
    only('mina','followup');
    row.fields.status='Blocked';
    only('mina','assignment');
    row.fields.evidence='Waiting for the manager';
    only('alex','blocker');
    row.fields.status='In review';
    only('alex','blocker');
    row.fields.status='Done';
    assert.equal(priorities(members,[row],[]).size,0);
});

test('#700 an observed delegation can bring forward a visit, but only for its still-waiting recipient', async t => {
    const f = fixture(t);
    f.book.reserve(observer, 50000, false, 500)({input_tokens:50000,output_tokens:1});
    f.priorities.set('noor','handoff');
    f.priorities.set('inez','assignment');
    f.advance(6);
    await f.plan.tick();
    assert.equal(f.scan.mock.callCount(),0);
    const payload={id:'lead',actor:'alex',build:'test',goal:'Check tasks',evidence:['Saved a task'],outcome:'deferred',
        work:{available:true,mailChecked:false,waiting:0,tasks:[],
            delegated:[{from:'BF-0000000000',task:'BF-0000000001',to:'noor'}]}};
    f.db.prepare("INSERT INTO shifts(id,actor,started,state) VALUES('lead','alex',?,'completed')").run(start);
    f.db.prepare("INSERT INTO visits VALUES('lead',?,1)").run(JSON.stringify(payload));
    f.scan.mock.mockImplementationOnce(async () => new Map([['inez','assignment']] as const));
    await f.restart().tick();
    assert.deepEqual(f.actors,[]);
    await f.restart().tick();
    assert.deepEqual(f.actors,['noor']);
    f.advance(6);
    await f.restart().tick();
    assert.deepEqual(f.actors,['noor']);
});

test('#700 a pause, shift change or new charge during a work check is respected before opening the browser', async t => {
    const f = fixture(t);
    f.priorities.set('alex','assignment');
    f.scan.mock.mockImplementationOnce(async () => { f.plan.setEnabled(false); return f.priorities; });
    await f.plan.tick();
    assert.equal(f.actors.length,0);
    f.plan.setEnabled(true);
    f.scan.mock.mockImplementationOnce(async () => {
        f.book.reserve(observer, 100000, false, 500)({input_tokens:100000,output_tokens:1});
        return f.priorities;
    });
    await f.restart().tick();
    assert.equal(f.actors.length,0);
    f.advance(144);
    f.scan.mock.mockImplementationOnce(async () => { f.advance(48); return f.priorities; });
    await f.restart().tick();
    assert.ok(!f.actors.includes('alex'));
});

test('#700 pacing uses actual Vienna days, holds and the remaining campaign, including 23 and 25 hour days', () => {
    for (const [epoch,hours] of [['2027-03-27T23:00Z',23],['2027-10-30T22:00Z',25]] as const) {
        const first=Date.parse(epoch);
        const now=first+hours*30*minute;
        using db = new DatabaseSync(':memory:');
        const book=budget(db,()=>now);
        startPilot(db,first-8*day,1);
        startPilot(db,first-7*day,7);
        startPilot(db,first,companyDays);
        assert.equal(spendingRoom(now,book.status()),2.5);
        book.reserve(observer,50000,false,500);
        const state=book.status();
        assert.equal(spendingRoom(now,state),2.5-state.held);
        const pilot={...state.pilot!,spent:44};
        assert.equal(spendingRoom(now,{...state,pilot}),undefined);
        assert.equal(spendingRoom(now,{...state,remaining:0.1}),undefined);
    }
});

test('#700 rotation gives a long-waiting coworker a turn and weekend work stays inside the roster', () => {
    const time=start+7*day/speed;
    const history=[{actor:'alex' as const,started:time-day/speed,state:'deferred'}];
    const options=opportunities(start,time,[],history,a=>a==='alex'||a==='noor');
    const work:Priorities = new Map([['alex','handoff']]);
    assert.equal(choose(options,work,2)?.actor,'alex');
    assert.equal(choose(options,work,3)?.actor,'noor');
    assert.equal(choose(options,undefined,3),undefined);
    assert.deepEqual(opportunities(start,start+3*day/speed,[],[],()=>true),[]);
});

test('#700 a metered nine-day run covers the whole team, leaves no pending reviews and observes both limits', async t => {
    const f=fixture(t,true);
    for (const p of ['alex','mina','noor'] as const) f.priorities.set(p,'assignment');
    let plan=f.plan;
    for (let i=0;i<companyDays*24*speed;i++) {
        if (i===100) plan=f.restart();
        await plan.tick();
        f.advance(60/speed);
    }
    await plan.tick();
    const report=plan.report();
    assert.equal(report.enabled,false);
    assert.equal(report.unreviewed.length,0);
    assert.equal(report.budget.pilot!.held,0);
    assert.ok(report.budget.pilot!.spent<=45);
    assert.ok(report.budget.pilot!.spent>40);
    const days=f.db.prepare('SELECT day,sum(coalesce(actual,reserved)) AS cost FROM costs GROUP BY day').all();
    assert.ok(days.every(row=>Number(row.cost)<=5000000));
    assert.deepEqual(new Set(f.actors),new Set(people));
    assert.ok(report.visits.length>100);
    assert.ok(f.scan.mock.callCount()<=report.visits.length+1);
    assert.equal(new Set(report.visits.map(v=>v.id)).size,report.visits.length);
    assert.ok(report.visits.every(v=>Number(v.started)<start+companyDays*day));
});
