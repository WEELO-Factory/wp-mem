import assert from 'node:assert/strict';
import test from 'node:test';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { Ticket, Tracker } from './github.ts';
import { observer, type Person, type Request } from './models.ts';
import { runtime } from './runtime.ts';
import type { Visit } from './visit.ts';
import { observe, type Finding } from './observer.ts';

const visit: Visit = {
    id: 'visit-1', actor: 'jo', build: '0.0.5', goal: 'Find the right pickup task',
    outcome: 'completed', evidence: ['Searched for chairs', 'Two identical rows', 'Opened the wrong task'],
};
const finding: Finding = {
    kind: 'improvement', symptom: 'search-missing-project', title: 'Search hides the task project',
    steps: ['Create two identically named tasks in separate projects', 'Search by task name'],
    expected: 'Each result identifies its project', observed: 'Both tasks look identical',
    impact: 'Opened an unrelated task', evidence: [{ visit: visit.id, step: 2 }], duplicateOf: 0,
};

test('#700 compact reviews keep the whole latest visit, the relevant handoff, evidence positions and the entire issue index', async () => {
    const tickets: Ticket[] = Array.from({length:400},(_,i) => ({
        id:'id'+i, number:i+1, title:'The workspace could show matching projects '+i, body:'never send bodies',
        state:i%2 ? 'CLOSED' : 'OPEN',
    }));
    tickets[3].title = 'Contact private@example.invalid';
    const prior: Visit[] = Array.from({length:10},(_,i) => ({
        ...visit, actor:'mina', id:'visit-'+(i+2),
        evidence:Array.from({length:40},(_,k)=>'Step '+k+' '+'Workspace view '.repeat(22)),
    }));
    prior[0].work = { available:true, waiting:0, mailChecked:true, tasks:[],
        delegated:[{ from:'BF-0000000000', task:'BF-1234567890', to:'jo' }] };
    const baseline = structuredClone(prior);
    await observe(visit, prior, tickets, async ({model,input}) => {
        assert.equal(model,observer);
        const data = input as { latest:Visit; prior:Visit[]; issues:unknown[] };
        assert.deepEqual(data.latest,visit);
        const handoff = data.prior.find(p=>p.id===prior[0].id);
        assert.deepEqual(handoff?.work,prior[0].work);
        assert.equal(handoff?.evidence.length,40);
        assert.ok(handoff?.evidence[27].startsWith('Step 27 '));
        assert.equal(data.issues.length,tickets.length);
        assert.match(JSON.stringify(data.issues[399]),/399/);
        assert.doesNotMatch(JSON.stringify(data),/never send bodies|private@example/);
        assert.ok(Buffer.byteLength(JSON.stringify(data.prior))<=10000);
        return { findings:[] };
    });
    assert.deepEqual(prior,baseline);
});

function fake() {
    const issues: Ticket[] = [];
    const items = new Map<string, string>();
    const calls: string[] = [];
    const tracker: Tracker = {
        list() { return { repo: 'repo', issues: [...issues], canFile: true }; },
        create(repo, title, body) {
            assert.equal(repo, 'repo');
            calls.push('file');
            const number = issues.length + 1;
            const ticket: Ticket = { id: 'i' + number, number, title, body, state: 'OPEN' };
            issues.push(ticket);
            return ticket;
        },
        board() { return { id: 'organization-board', field: 'status', backlog: 'backlog-option' }; },
        add(_board, issue) {
            calls.push('add');
            if (!items.has(issue)) items.set(issue, 'todo');
            return issue;
        },
        status(_board, item) { calls.push('read'); return items.get(item)!; },
        setBacklog(board, item) { calls.push('set'); items.set(item, board.backlog); },
    };
    return { tracker, issues, calls, items };
}

test('each person gets the assigned model, each visit reaches Astra, journals stay separate', async () => {
    const { tracker, calls } = fake();
    const seen: string[] = [];
    const ask = async ({ model, input, png }: Request) => {
        seen.push(model);
        if (model === observer) {
            assert.equal(png, undefined);
            assert.doesNotMatch(JSON.stringify(input), /journal|local-memory/);
            return { findings: [] };
        }
        assert.equal(png?.toString(), 'frame');
        assert.doesNotMatch(JSON.stringify(input), /findings|issues|prior/);
        return { kind: 'completed', x: 0, y: 0, text: '' };
    };
    const worker = runtime(':memory:', tracker, ask);
    for (const actor of ['jo', 'mina', 'leo', 'sam'] as Person[]) {
        await worker.visit({ actor, id: actor, goal: visit.goal, build: visit.build, journal: ['local-memory'] }, {
            async capture(name) {
                assert.equal(name, actor);
                return { png: Buffer.from('frame'), width: 900, height: 700, observation: 'Read the guide' };
            },
            async perform() { throw Error('Unexpected browser action'); },
        });
    }
    assert.deepEqual(seen, ['gpt-6.2-sol', 'gpt-6.3-astra', 'claude-opus-5-5', 'gpt-6.3-astra',
        'gpt-6.2-sol', 'gpt-6.3-astra', 'claude-opus-5-5', 'gpt-6.3-astra']);
    assert.deepEqual(calls, []);
    worker.close();
});

test('the actor remembers earlier checks while typed drafts stay out of the review', async () => {
    let turns = 0;
    const worker = runtime(':memory:', fake().tracker, async ({ model, input }) => {
        if (model === observer) {
            assert.doesNotMatch(JSON.stringify(input), /unsaved words|actionsRemaining/);
            return { findings: [] };
        }
        const request = input as { history: { action: string; result: string }[]; actionsRemaining: number };
        assert.equal(request.actionsRemaining, 25 - turns);
        if (turns++ === 0) return { kind: 'type', x: 0, y: 0, text: 'unsaved words\nsecond line' };
        if (turns < 9) return { kind: 'wait', x: 0, y: 0, text: '' };
        assert.equal(request.history[0].action, 'Typed unsaved words\nsecond line');
        assert.equal(request.history[0].result, 'No results');
        return { kind: 'deferred', x: 0, y: 0, text: 'Check later' };
    });
    const outcome = await worker.visit({ actor: 'mina', id: 'm1', goal: 'Check workshop', build: 'test', journal: [] }, {
        async capture() { return { width: 900, height: 700, observation: turns === 1 ? 'No results' : 'Home', png: Buffer.alloc(1) }; },
        async perform() { return 'Gesture'; },
    });
    assert.equal(outcome, 'deferred');
    assert.equal(worker.status().unreviewed.length, 0);
    worker.close();
});

test('#700 a company visit can recover from one unsupported key without executing it or echoing private input', async () => {
    let turns = 0;
    const worker = runtime(':memory:',fake().tracker,async ({model,input}) => {
        if (model === observer) return { findings:[] };
        if (!turns++) return { kind:'press',x:0,y:0,text:'private unsupported key' };
        assert.doesNotMatch(JSON.stringify(input),/private unsupported key/);
        assert.match(JSON.stringify(input),/Unsupported key/);
        return {kind:'completed',x:0,y:0,text:'Reviewed.'};
    });
    const outcome=await worker.visit({actor:'mina',id:'mina-work',goal:'Check tasks',journal:[],build:'test'},{
        async capture(){return {width:1180,height:840,observation:'Home',png:Buffer.alloc(1)};},
        async perform(){assert.fail('No keys or browser actions allowed');},
    },()=>0);
    assert.equal(outcome,'completed');
    assert.equal(turns,2);
    worker.close();
});

test('#700 repeating an unsupported key still stops the visit and sends the interruption for review', async () => {
    let turns=0, reviews=0;
    const worker = runtime(':memory:',fake().tracker,async ({model,input}) => {
        if (model === observer) {
            assert.doesNotMatch(JSON.stringify(input),/sensitive shortcut/);
            reviews++;
            return {findings:[]};
        }
        turns++;
        return {kind:'press',x:0,y:0,text:'sensitive shortcut'};
    });
    await assert.rejects(worker.visit({actor:'mina',id:'mina-work',goal:'Check tasks',journal:[],build:'test'},{
        async capture(){return {width:1180,height:840,observation:'Home',png:Buffer.alloc(1)};},
        async perform(){assert.fail('No keys or browser actions allowed');},
    },()=>0),/Invalid key/);
    assert.equal(turns,2);
    assert.equal(reviews,1);
    worker.close();
});

test('out-of-bounds click stops the actor, still reviews the interrupted visit', async () => {
    let outcome: string | undefined;
    const worker = runtime(':memory:', fake().tracker, async ({ model, input }) => {
        if (model !== observer) return { kind: 'click', x: 900, y: 30, text: '' };
        outcome = (input as { latest: Visit }).latest.outcome;
        return { findings: [] };
    });
    let count = 0;
    await assert.rejects(worker.visit({ actor: 'jo', id: 'j1', goal: 'Work', build: 'test', journal: [] }, {
        async capture() { return { png: Buffer.alloc(1), width: 900, height: 700, observation: 'Inbox' }; },
        async perform() { count++; return 'Clicked'; },
    }), /outside viewport/);
    assert.equal(outcome, 'interrupted');
    assert.equal(count, 0);
    worker.close();
});

test('reviewing a visit on a public repo can hold a report locally without posting or retrying it', async () => {
    const { tracker, calls } = fake();
    let canFile = false;
    let reviews = 0;
    const worker = runtime(':memory:', {
        ...tracker, list: () => ({ ...tracker.list(), canFile }),
    }, async () => {
        reviews++;
        return { findings: [finding] };
    });
    await worker.finish(visit);
    assert.deepEqual(worker.status().unreviewed, []);
    assert.equal(worker.status().reports[0].stage, 'public-review');
    canFile = true;
    await worker.drain();
    await worker.finish(visit);
    assert.equal(reviews, 1);
    assert.deepEqual(calls, []);
    worker.close();
});

test('three distinct findings publish immediately and replaying the event does nothing', async () => {
    const { tracker, issues, calls, items } = fake();
    const worker = runtime(':memory:', tracker, async () => ({
        findings: [1, 2, 3].map(n => ({ ...finding, title: 'Obstacle ' + n, symptom: 'symptom-' + n })),
    }));
    await worker.finish(visit);
    await worker.finish(visit);
    await assert.rejects(worker.finish({ ...visit, goal: 'Different' }), /already used/);
    assert.equal(issues.length, 3);
    assert.ok(issues.every(t => t.body.includes('Simulated use') && t.body.includes('visit-1 / step 2')));
    assert.equal(calls.filter(s => s === 'read').length, 6);
    assert.deepEqual([...items.values()], Array(3).fill('backlog-option'));
    worker.close();
});

test('human issues, closed matches and repeat observations do not produce new tickets or reset status', async () => {
    const { tracker, calls, items, issues } = fake();
    const worker = runtime(':memory:', tracker, async ({ input }) => {
        const { latest, prior } = input as { latest: Visit; prior: Visit[] };
        if (latest.actor === 'mina') assert.equal(prior[0].actor, 'jo');
        return { findings: [{ ...finding, title: latest.id, evidence: [{ visit: latest.id, step: 1 }] }] };
    });
    await worker.finish(visit);
    items.set('i1', 'in-progress');
    await worker.finish({ ...visit, id: 'new-title', actor: 'mina' });
    issues[0].state = 'CLOSED';
    await worker.finish({ ...visit, id: 'another' });
    assert.equal(worker.status().attention[0].disposition, 'regression-review');
    assert.deepEqual(calls, ['file', 'add', 'read', 'set', 'read']);
    assert.equal(items.get('i1'), 'in-progress');
    worker.close();
    issues[0].body = 'Existing human report';
    const other = runtime(':memory:', tracker, async () => ({ findings: [{ ...finding, duplicateOf: 1 }] }));
    await other.finish(visit);
    assert.equal(issues.length, 1);
    other.close();
});

test('blocked project access survives process restart, and retry only places the issue', async t => {
    const directory = mkdtempSync(join(tmpdir(), 'blue-finch-'));
    t.after(() => rmSync(directory, { recursive: true, force: true }));
    const db = join(directory, 'state.sqlite');
    const { tracker, calls } = fake();
    const first = runtime(db, { ...tracker, board() { throw Error('project scope'); } }, async () => ({ findings: [finding] }));
    await assert.rejects(first.finish(visit), /project scope/);
    assert.equal(first.status().reports[0].stage, 'created');
    first.close();
    const second = runtime(db, tracker, async () => { throw Error('must not re-review'); });
    await second.drain();
    assert.equal(second.status().reports[0].stage, 'backlog');
    assert.deepEqual(calls, ['file', 'add', 'read', 'set', 'read']);
    second.close();
});

test('a late create receipt is reconciled by its marker even after a title edit', async () => {
    const { tracker, issues, calls } = fake();
    const worker = runtime(':memory:', {
        ...tracker, create(...args) { tracker.create(...args); throw Error('lost response'); },
    }, async () => ({ findings: [finding] }));
    await assert.rejects(worker.finish(visit));
    const delayed = issues.pop()!;
    await assert.rejects(worker.drain());
    assert.equal(worker.status().reports[0].stage, 'creating');
    issues.push({ ...delayed, title: 'Maintainer edit' });
    await worker.drain();
    assert.deepEqual(calls, ['file', 'add', 'read', 'set', 'read']);
    worker.close();
});

test('a lost status response triggers readback and does not undo later human triage', async () => {
    for (const changed of [true, false]) {
        const { tracker, items, calls } = fake();
        const worker = runtime(':memory:', {
            ...tracker, setBacklog(...args) { tracker.setBacklog(...args); throw Error('timeout'); },
        }, async () => ({ findings: [finding] }));
        await assert.rejects(worker.finish(visit));
        if (changed) {
            items.set('i1', 'in-progress');
            await assert.rejects(worker.drain());
            assert.equal(items.get('i1'), 'in-progress');
        } else {
            await worker.drain();
            assert.equal(worker.status().reports[0].stage, 'backlog');
        }
        assert.deepEqual(calls, ['file', 'add', 'read', 'set', 'read']);
        worker.close();
    }
});

test('#526 goals and findings keep their separate length limits through Backlog placement', async () => {
    const { tracker, issues, items } = fake();
    const observed = 'Check '.repeat(100).trimEnd() + '.';
    const worker = runtime(':memory:', tracker, async () => ({ findings: [
        { ...finding, observed }, { ...finding, observed: observed + '!' },
    ] }));
    const goal = 'Check '.repeat(150).trimEnd() + '.';
    assert.equal(goal.length, 900);
    await worker.finish({ ...visit, goal });
    assert.equal(issues.length, 1);
    assert.ok(issues[0].body.includes(goal));
    assert.equal(items.get(issues[0].id), tracker.board().backlog);
    assert.equal(worker.status().attention.length, 1);
    await assert.rejects(worker.finish({ ...visit, id: 'too-long', goal: goal + '!' }));
    worker.close();
});

test('#526 privacy checks inspect the entire goal beyond the finding length limit', async () => {
    for (const suffix of ['jo at bfw.invalid', 'venue at guest.invalid', '[link]', '#123', 'BF-012345abcd']) {
        const { tracker, calls } = fake();
        const worker = runtime(':memory:', tracker, async () => ({ findings: [finding] }));
        await worker.finish({ ...visit, goal: 'Check '.repeat(140) + suffix });
        assert.equal(worker.status().attention.length, 1);
        assert.deepEqual(calls, []);
        worker.close();
    }
});

test('unsafe outputs, sensitive findings and unsupported references stay local', async () => {
    const { tracker, calls } = fake();
    const worker = runtime(':memory:', tracker, async () => ({ findings: [
        { ...finding, kind: 'private' }, { ...finding, evidence: [{ visit: visit.id, step: 99 }] },
        { ...finding, title: '@someone' }, { ...finding, observed: 'https://www.notion.com/product/all-features#feature-test' },
        { ...finding, expected: '<!-- hidden -->' }, { ...finding, steps: ['token=example'] },
        { ...finding, observed: 'Read the row from venue at guest.invalid' },
        { ...finding, title: 'Address shown as jo at bfw.invalid' },
        { ...finding, observed: 'Unable to open BF-012345abcd' },
    ] }));
    await worker.finish(visit);
    assert.equal(worker.status().attention.length, 9);
    await assert.rejects(worker.finish({ ...visit, evidence: ['contact test@example.org'] }));
    assert.deepEqual(calls, []);
    worker.close();
});

test('observer failures leave evidence available for retry', async () => {
    const { tracker, issues } = fake();
    let attempts = 0;
    const worker = runtime(':memory:', tracker, async () => (++attempts === 1 ? {} : { findings: [finding] }));
    await assert.rejects(worker.finish(visit));
    assert.deepEqual(worker.status().unreviewed, [visit.id]);
    await worker.drain();
    assert.equal(issues.length, 1);
    assert.deepEqual(worker.status().unreviewed, []);
    worker.close();
});

test('two profiles can overlap, a busy or completed visit cannot run twice and Astra reviews once each', async () => {
    const gate = Promise.withResolvers<void>();
    let reviews = 0;
    const worker = runtime(':memory:', fake().tracker, async ({ model }) => {
        if (model === observer) { reviews++; return { findings: [] }; }
        return { kind: 'completed', x: 0, y: 0, text: '' };
    });
    const run = (actor: Person, id: string) => worker.visit({ actor, id, goal: visit.goal, build: visit.build, journal: [] }, {
        async capture() {
            await gate.promise;
            return { png: Buffer.from('frame'), width: 900, height: 700, observation: 'Read the guide' };
        },
        async perform() { throw Error('Unexpected browser action'); },
    });
    const jo = run('jo', 'one');
    await assert.rejects(run('jo', 'another'), /busy/);
    await assert.rejects(run('mina', 'one'), /Existing visit/);
    const mina = run('mina', 'two');
    await assert.rejects(run('sam', 'three'), /busy/);
    gate.resolve();
    await Promise.all([jo, mina]);
    await assert.rejects(run('jo', 'one'), /Existing visit/);
    assert.equal(reviews, 2);
    worker.close();
});
