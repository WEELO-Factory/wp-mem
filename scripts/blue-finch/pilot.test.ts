import assert from 'node:assert/strict';
import test, { type TestContext } from 'node:test';
import { DatabaseSync } from 'node:sqlite';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { launch, site } from './profile.ts';
import { workspace } from './browser.ts';
import { scheduler } from './scheduler.ts';
import { runtime } from './runtime.ts';
import { modelClient, observer } from './models.ts';
import { budget } from './budget.ts';
import type { Ticket, Tracker } from './github.ts';

test('a scheduled offline Chromium visit reaches the observer, one issue and verified Backlog placement',
    t => exerciseVisit(t));

test('#526 a manual Chromium visit with a 601-character goal still files its finding',
    t => exerciseVisit(t, 'Check the draft. '.repeat(35) + 'Retry.'));

async function exerciseVisit(t: TestContext, manualGoal?: string) {
    const dir = mkdtempSync(join(tmpdir(), 'blue-finch-pilot-'));
    const db = new DatabaseSync(join(dir, 'pilot.sqlite'));
    t.after(() => { db.close(); rmSync(dir, { recursive: true, force: true }); });
    const tickets: Ticket[] = [];
    let status: string | null = null;
    const tracker: Tracker = {
        list: () => ({ repo: 'test', issues: [...tickets], canFile: true }),
        create(repo, title, body) {
            assert.equal(repo, 'test');
            const ticket: Ticket = { id: 'example', number: 42, title, body, state: 'OPEN' };
            tickets.push(ticket);
            return ticket;
        },
        board: () => ({ id: 'test', field: 'status', backlog: 'backlog' }),
        add(_board, issue) { assert.equal(issue, 'example'); return 'item'; },
        status: () => status,
        setBacklog(board) { status = board.backlog; },
    };
    const seen: string[] = [];
    t.mock.method(globalThis, 'fetch', async (_url: string, init: RequestInit) => {
        const payload = JSON.parse(String(init.body));
        seen.push(payload.model);
        const input = JSON.parse(payload.input[0].content[0].text);
        let answer: unknown;
        if (payload.model === observer) {
            assert.equal(input.latest.actor, 'jo');
            assert.match(input.latest.evidence.at(-1), /Save failed/);
            assert.doesNotMatch(JSON.stringify(input), /private journal entry/);
            answer = { findings: [{
                kind: 'bug', symptom: 'draft-save-failure', title: 'Saving the draft fails',
                steps: ['Open a draft', 'Click Save'], expected: 'The draft is saved',
                observed: 'Save failed appears', impact: 'The participant answer cannot be saved',
                evidence: [{ visit: input.latest.id, step: 3 }], duplicateOf: 0,
            }] };
        } else {
            assert.equal(payload.input[0].content[1].type, 'input_image');
            answer = seen.length === 1 ? { kind: 'click', x: 24, y: 17, text: '' } :
                { kind: 'blocked', x: 0, y: 0, text: 'A private journal entry' };
        }
        return Response.json({
            status: 'completed', usage: { input_tokens: 1200, output_tokens: 75 },
            output: [{ content: [{ type: 'output_text', text: JSON.stringify(answer) }] }],
        });
    });
    const worker = runtime(db, tracker, modelClient(budget(db), () => 'offline-test'));
    const plan = scheduler(db, worker, async (actor, mark) => {
        const context = await launch(actor, dir);
        await context.setOffline(true);
        const page = context.pages()[0];
        await page.route(site + '/', route => route.fulfill({ contentType: 'text/html', body:
            '<script>window.wpMemConfig={userId:1,canCreate:true}</script>' +
            '<main id="wp-mem-root"><button onclick="this.textContent=&quot;Save failed&quot;">Save</button></main>' }));
        await page.goto(site);
        const browser = await workspace(page, actor, { email: 'fake@example.invalid', id: 1, login: 'fake' }, mark);
        return { browser, build: 'mock', close: () => context.close() };
    }, () => Date.parse('2026-12-18T00:55:00Z'));
    plan.setEnabled(true);
    if (manualGoal) plan.request('jo', manualGoal);
    await plan.tick();
    if (!manualGoal) await plan.tick();
    assert.deepEqual(seen, ['gpt-6.2-sol', 'gpt-6.2-sol', 'gpt-6.3-astra']);
    assert.deepEqual(worker.journal('jo'), ['A private journal entry']);
    assert.deepEqual(worker.journal('mina'), []);
    assert.equal(tickets.length, 1);
    if (manualGoal) assert.ok(tickets[0].body.includes(manualGoal));
    assert.doesNotMatch(tickets[0].body, /journal entry/);
    assert.equal(plan.status().reports[0].stage, 'backlog');
    assert.equal(status, 'backlog');
    assert.equal(plan.status().budget.held, 0);
    assert.ok(plan.status().budget.spent > 0);
}
