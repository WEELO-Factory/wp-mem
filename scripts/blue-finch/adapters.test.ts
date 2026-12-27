import assert from 'node:assert/strict';
import test from 'node:test';
import { z } from 'zod';
import { github } from './github.ts';
import { DatabaseSync } from 'node:sqlite';
import { budget } from './budget.ts';
import { checkModel, modelClient, observer, team } from './models.ts';

test('model requests use the right API, key, schema, and image format', async t => {
    const db = new DatabaseSync(':memory:');
    t.after(() => db.close());
    const generate = modelClient(budget(db), name => 'example-' + name, () => 'wrkspc_Test');
    const png = Buffer.alloc(24);
    png.writeUInt32BE(0x89504e47);
    png.writeUInt32BE(1180, 16);
    png.writeUInt32BE(840, 20);
    const usage = { input_tokens: 2000, output_tokens: 52 };
    const endpoints: string[] = [];
    t.mock.method(globalThis, 'fetch', async (url: string, init: RequestInit) => {
        endpoints.push(url);
        const body = JSON.parse(String(init.body));
        const headers = new Headers(init.headers);
        assert.equal(body.tools, undefined);
        assert.doesNotMatch(JSON.stringify(body), /example-openai|example-anthropic/);
        if (body.model === 'claude-opus-5-5') {
            assert.equal(headers.get('anthropic-workspace-id'), 'wrkspc_Test');
            assert.equal(headers.get('x-api-key'), 'example-anthropic');
            assert.equal(headers.get('authorization'), null);
            assert.equal(body.output_config.format.schema.additionalProperties, false);
            assert.equal(body.messages[0].content[1].source.data, png.toString('base64'));
            return Response.json({ usage, stop_reason: 'end_turn', content: [
                { type: 'thinking' }, { type: 'text', text: '{"answer":"ok"}' },
            ] });
        }
        assert.equal(headers.get('authorization'), 'Bearer example-openai');
        assert.equal(headers.get('anthropic-workspace-id'), null);
        assert.equal(headers.get('x-api-key'), null);
        assert.equal(body.store, false);
        assert.equal(body.text.format.strict, true);
        if (body.model === 'gpt-6.3-astra') assert.equal(body.input[0].content.length, 1);
        else assert.equal(body.input[0].content[1].image_url, 'data:image/png;base64,' + png.toString('base64'));
        return Response.json({ usage, status: 'completed', output: [
            { type: 'reasoning' }, { type: 'message', content: [{ type: 'output_text', text: '{"answer":"ok"}' }] },
        ] });
    });
    for (const model of [team.jo.model, team.mina.model, observer] as const) {
        const response = await generate({
            model, schema: z.strictObject({ answer: z.string() }), instructions: 'Example',
            input: {}, png: model === observer ? undefined : png,
        });
        assert.deepEqual(response, { answer: 'ok' });
    }
    assert.deepEqual(endpoints, ['https://api.openai.com/v1/responses', 'https://api.anthropic.com/v1/messages',
        'https://api.openai.com/v1/responses']);
});

test('Claude access checks use the selected workspace and reject a different one', async t => {
    let workspace: string | undefined = 'wrkspc_Test';
    t.mock.method(globalThis, 'fetch', async (_url: string, init: RequestInit) => {
        assert.equal(new Headers(init.headers).get('anthropic-workspace-id'), workspace ?? null);
        return Response.json({ id: team.mina.model }, { headers: { 'anthropic-workspace-id': 'wrkspc_Test' } });
    });
    const check = () => checkModel(team.mina.model, () => 'example', () => workspace);
    await check();
    workspace = 'wrkspc_Other';
    await assert.rejects(check(), /different workspace/);
    workspace = undefined;
    await check();
});

test('GitHub uses the organization board and resolves its own Backlog value even when Todo comes first', () => {
    const requests: string[] = [];
    const tracker = github(<T>(query: string, variables = {}, project = false) => {
        if (query.startsWith('query Issues')) return { repository: {
            id: 'r', nameWithOwner: 'WEELO-Factory/wp-mem', isPrivate: true, hasIssuesEnabled: true,
            label: { name: 'blue-finch', id: 'source' }, issues: { nodes: [], pageInfo: { hasNextPage: false } },
        } } as T;
        if (query.startsWith('mutation Tag')) {
            assert.equal(project, false);
            assert.deepEqual(variables, { issue: 'issue', label: 'source' });
            return { addLabelsToLabelable: { labelable: { labels: { nodes: [{ name: 'blue-finch' }] } } } } as T;
        }
        assert.equal(project, true);
        requests.push(query);
        if (query.startsWith('query Roadmap')) {
            assert.match(query, /organization\(login:"WEELO-Factory"\).*projectV2\(number:1\)/);
            return { organization: { login: 'WEELO-Factory', projectV2: {
                number: 1, id: 'orgProject', viewerCanUpdate: true, closed: false,
                field: { id: 'field', options: [{ id: 'one', name: 'Todo' }, { id: 'two', name: 'Backlog' }] },
            } } } as T;
        }
        if (query.startsWith('mutation Add')) {
            assert.deepEqual(variables, { project: 'orgProject', issue: 'issue' });
            return { addProjectV2ItemById: { item: { id: 'item' } } } as T;
        }
        if (query.startsWith('mutation Backlog')) {
            assert.deepEqual(variables, { project: 'orgProject', field: 'field', option: 'two', item: 'item' });
            return {} as T;
        }
        return { node: { project: { id: 'orgProject' }, content: { id: 'issue', state: 'OPEN' }, status: { optionId: 'two' } } } as T;
    });
    const board = tracker.board();
    const item = tracker.add(board, 'issue');
    tracker.setBacklog(board, item);
    assert.equal(tracker.status(board, item, 'issue'), 'two');
    assert.equal(requests.length, 4);
    assert.throws(() => tracker.status(board, item, 'wrong issue'));
});

test('the publisher cannot silently fall back to a different project or a different status', () => {
    for (const [login, number, viewerCanUpdate, option] of [
        ['WEELO-Factory', 1, false, 'Backlog'], ['unknown', 1, true, 'Backlog'],
        ['WEELO-Factory', 2, true, 'Backlog'], ['WEELO-Factory', 1, true, 'Todo'],
    ]) {
        const tracker = github(<T>() => ({ organization: { login, projectV2: {
            number, id: 'board', viewerCanUpdate, field: { id: 'status', options: [{ name: option, id: 'one' }] },
        } } }) as T);
        assert.throws(() => tracker.board());
    }
});

test('the issue index includes later pages and closed tickets, with no project credential', () => {
    const tracker = github(<T>(query: string, variables?: Record<string, string | null>, project = false) => {
        assert.equal(project, false);
        assert.match(query, /repository\(owner:"WEELO-Factory",name:"wp-mem"\)/);
        const second = variables?.cursor === 'next';
        return { repository: {
            id: 'r', nameWithOwner: 'WEELO-Factory/wp-mem', isPrivate: true, hasIssuesEnabled: true,
            label: { name: 'blue-finch', id: 'source' },
            issues: { nodes: [{ state: second ? 'CLOSED' : 'OPEN' }], pageInfo: { hasNextPage: !second, endCursor: 'next' } },
        } } as T;
    });
    assert.deepEqual(tracker.list().issues.map(t => t.state), ['OPEN', 'CLOSED']);
});

test('public issue reads stay available, but creating a public issue requires the specific repository ID', () => {
    let writes = 0;
    const repository = {
        id: 'public-repo', nameWithOwner: 'WEELO-Factory/wp-mem', isPrivate: false, hasIssuesEnabled: true,
        label: { name: 'blue-finch', id: 'source' }, issues: { nodes: [], pageInfo: { hasNextPage: false } },
    };
    const run = <T>(query: string) => {
        if (query.startsWith('query Issues')) return { repository } as T;
        writes++;
        return { createIssue: { issue: { id: 'issue', labels: { nodes: [{ id: 'source' }] } } } } as T;
    };
    for (const target of [undefined, 'different-id']) {
        const reader = github(run, target);
        assert.equal(reader.list().canFile, false);
        assert.throws(() => reader.create(repository.id, 'Example', 'Test'), /filing/);
    }
    assert.equal(writes, 0);
    const writer = github(run, repository.id);
    assert.equal(writer.list().canFile, true);
    assert.throws(() => writer.create('different-id', 'Example', 'Test'), /filing/);
    writer.create(repository.id, 'Example', 'Test');
    repository.hasIssuesEnabled = false;
    assert.throws(writer.list, /repository/);
    assert.throws(() => writer.create(repository.id, 'Example', 'Test'), /filing/);
    assert.equal(writes, 1);
});

test('every new issue carries the repository label in the create mutation, missing label stops filing', () => {
    let calls = 0;
    let available = false;
    const tracker = github(<T>(query: string, variables?: Record<string, string | null>) => {
        if (query.startsWith('query Issues')) {
            assert.match(query, /label\(name:"blue-finch"\)/);
            return { repository: {
                id: 'r', nameWithOwner: 'WEELO-Factory/wp-mem', isPrivate: true, hasIssuesEnabled: true,
                label: available ? { name: 'blue-finch', id: 'source' } : null,
                issues: { nodes: [], pageInfo: { hasNextPage: false } },
            } } as T;
        }
        calls++;
        assert.match(query, /createIssue.*labelIds:\[\$label\]/);
        assert.equal(variables?.label, 'source');
        return { createIssue: { issue: { id: 'issue', labels: { nodes: [{ id: 'source' }] } } } } as T;
    });
    assert.throws(tracker.list, /label/);
    assert.throws(() => tracker.create('r', 'Example', 'Test'), /label/);
    available = true;
    tracker.create(tracker.list().repo, 'Example', 'Test');
    assert.equal(calls, 1);
});
