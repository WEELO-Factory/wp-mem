import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createWorkspace, parseRoute } from '../src/admin/boot.mjs';
import { updateRequestData } from '../src/admin/ui.mjs';
import {
    assignmentDatabases,
    assignmentPage,
    canMoveBoardCard,
    createRecordSaver,
    groupRecordsForBoard,
    isUnavailableViewError,
    monthKeyToDate,
    normalizeCalendarMonth,
    normalizeEmbedLayout,
    normalizeEmbedPerPage,
    parseEmbedDataset,
    quickFilterChoices,
    recordReference,
    resolveRecordReturnRoute,
    shouldSubmitTextCell,
} from '../src/admin/databases.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/databases');
const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));

test('#768 reference shows complete, readable properties from the source schema without exposing raw relations', () => {
    const body = 'Which entrance?\n' + 'Long instructions. '.repeat(60);
    const data = {
        isRecord: true,
        database: { id: 2, fields: [
            { id: 'notes', name: 'Body', type: 'text' },
            { id: 'author', name: 'From', type: 'person' },
            { id: 'visits', name: 'Visits', type: 'relation' },
            { id: 'confirmed', name: 'Confirmed', type: 'boolean' },
        ] },
        people: [{ id: 3, name: 'Jo' }],
        record: {
            id: 7, title: 'Access', fields: { notes: body, author: 3, visits: [11, 12], confirmed: false, removed: 'Old' },
            resolvedRelations: { visits: [{ id: 11, title: 'Monday' }] },
        },
    };
    assert.deepEqual(recordReference(data, 2, 7), { title: 'Access', properties: [
        { id: 'notes', name: 'Body', value: body },
        { id: 'author', name: 'From', value: 'Jo' },
        { id: 'visits', name: 'Visits', value: 'Monday' },
        { id: 'confirmed', name: 'Confirmed', value: 'No' },
    ] });
    assert.equal(recordReference({ ...data, isRecord: false }, 2, 7), null);
    assert.equal(recordReference(data, 5, 7), null);
    assert.equal(recordReference(data, 2, 9), null);
});

test('#749 Home offers assignments for readable databases with a person owner and a Done status', () => {
    const owner = { id: 'owner', type: 'person' };
    const status = { id: 'status', type: 'status', options: ['Open', 'Done'] };
    const projects = { id: 8, title: 'Projects', fields: [owner, status], presets: [] };
    const tasks = { ...projects, id: 13, title: 'Tasks' };
    const databases = [
        { ...tasks, fields: [status] },
        { ...tasks, fields: [{ ...owner, type: 'text' }, status] },
        { ...tasks, fields: [owner, { ...status, options: ['New', 'Closed'] }] },
        { ...tasks, fields: [owner, { ...status, type: 'tags' }] },
        projects,
        tasks,
    ];
    assert.deepEqual(assignmentDatabases(undefined), []);
    assert.deepEqual(assignmentDatabases(databases), [projects, tasks]);
});

test('#749 paging keeps readable results on retry, discards them on access changes and recovers empty pages once', () => {
    const data = { records: [{ id: 8 }], pagination: { page: 1, totalPages: 2, total: 7 } };
    const last = { revision: 1, data };
    assert.equal(assignmentPage(2, { pending: true }, last, 1).visible, data);
    assert.equal(assignmentPage(2, { error: { data: { status: 503 } } }, last, 1).visible, data);
    for (const status of [401, 403, 404]) {
        assert.equal(assignmentPage(2, { error: { data: { status } } }, last, 1).visible, null);
    }
    const refresh = assignmentPage(2, { pending: true, data }, last, 2);
    assert.equal(refresh.visible, null);
    assert.equal(refresh.pagination, data.pagination);
    const empty = { records: [], pagination: { page: 2, totalPages: 1, total: 6 } };
    assert.equal(assignmentPage(2, { data: empty }, last, 1).rewind, true);
    assert.equal(assignmentPage(1, { data: empty }, last, 1).rewind, false);
    assert.equal(assignmentPage(2, { data }, last, 1).visible, data);
    assert.equal(assignmentPage(2, { data: { ...empty, pagination: { page: 1, total: 0 } } }, last, 1).rewind, false);
});

test('#755 quick filters surface the personal preset and keep every other visible choice reachable once', () => {
    const presets = ['a', 'b', 'c', 'd', 'preset_my_open'].map((id) => ({ id, name: id }));
    const { shortcuts, more } = quickFilterChoices(presets);
    assert.deepEqual(shortcuts.map((p) => p.id), ['preset_my_open', 'a', 'b']);
    assert.deepEqual(more.map((p) => p.id), ['c', 'd']);
    assert.equal(presets[0].id, 'a');
    assert.deepEqual(quickFilterChoices([presets[0]]), { shortcuts: [presets[0]], more: [] });
    assert.deepEqual(quickFilterChoices([]), { shortcuts: [], more: [] });
});

test('#40 ignored record saves preserve pending requests, errors and refreshes (#690)', () => {
    const request = { path: '/records/7/context', refresh: 2, serial: 1 };
    const pending = {};
    const failed = { ...request, error: new Error('Try again') };
    const loaded = { ...request, refresh: 1, data: { isRecord: true, record: { id: 7, revision: 3 } } };
    for (const previous of [pending, failed, loaded]) {
        assert.equal(updateRequestData(previous, request, (data) => data), previous);
    }

    const saved = { id: 7, revision: 4 };
    const updated = updateRequestData(loaded, request, (data) => ({ ...data, record: saved }));
    assert.deepEqual(updated, { ...request, data: { isRecord: true, record: saved } });
    assert.equal(loaded.data.record.revision, 3);
});

function mockWorkspaceEnv(initialUrl = 'https://example.test/#/home') {
    const entries = [{ url: new URL(initialUrl), state: null }];
    let index = 0;
    const listeners = new Map();
    const location = {
        get href() {
            return entries[index].url.href;
        },
        get origin() {
            return entries[index].url.origin;
        },
        get hash() {
            return entries[index].url.hash;
        },
    };
    const win = {
        location,
        history: {
            get state() {
                return entries[index].state;
            },
            pushState(state, _title, url) {
                entries.splice(index + 1);
                entries.push({ url: new URL(url, location.href), state: state ? structuredClone(state) : null });
                index = entries.length - 1;
            },
            replaceState(state, _title, url) {
                entries[index] = { url: new URL(url, location.href), state: state ? structuredClone(state) : null };
            },
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
    };
    const popTo = async (nextIndex) => {
        index = nextIndex;
        for (const fn of listeners.get('popstate') || []) {
            await fn();
        }
    };
    const root = { ownerDocument: { defaultView: win } };
    return { root, win, entries, getIndex: () => index, popTo };
}

test('#42 parseRoute round-trips safe database saved view identifiers while keeping default and non-database routes intact', () => {
    assert.deepEqual(parseRoute('#/database/42'), { view: 'database', id: 42 });
    assert.deepEqual(parseRoute('#/database/42/view_board'), {
        view: 'database',
        id: 42,
        savedView: 'view_board',
    });
    assert.deepEqual(parseRoute('#/database/42/view_Ab3xK9pQ'), {
        view: 'database',
        id: 42,
        savedView: 'view_Ab3xK9pQ',
    });
    assert.deepEqual(parseRoute('#/database/42/custom-view_1'), {
        view: 'database',
        id: 42,
        savedView: 'custom-view_1',
    });

    for (const invalid of [
        '#/database/42/',
        '#/database/42/..%2Fsecret',
        '#/database/42/bad.view',
        '#/database/42/<script>',
        '#/database/42/a/b',
        '#/database/42/' + 'v'.repeat(65),
        '#/database/0/view_board',
        '#/database/99999999999999999999/view_board',
        '#/read/12/view_board',
        '#/edit/12/view_board',
    ]) {
        assert.deepEqual(parseRoute(invalid), { view: 'home', id: 0 }, `Expected fallback for ${invalid}`);
    }

    assert.deepEqual(parseRoute('#/read/12'), { view: 'read', id: 12 });
    assert.deepEqual(parseRoute('#/home'), { view: 'home', id: 0 });
});

test('#42 createWorkspace round-trips saved database views across direct entry, navigation, history and replace', async () => {
    const env = mockWorkspaceEnv('https://example.test/#/database/42/view_Priv99');
    const rendered = [];
    const app = createWorkspace(env.root, { workspaceUrl: 'https://example.test/' }, async () => ({}));
    app.register('home', (route) => rendered.push(route));
    app.register('database', (route) => rendered.push(route));

    await app.start();
    assert.equal(env.win.location.hash, '#/database/42/view_Priv99');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Priv99' });

    await app.go('database', 42);
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });

    await app.go('database', 42, 'view_Board77');
    assert.equal(env.win.location.hash, '#/database/42/view_Board77');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Board77' });
    assert.equal(env.entries.length, 3);

    await env.popTo(1);
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });
    await env.popTo(2);
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Board77' });

    const countBeforeReplace = env.entries.length;
    await app.go('database', 42, '', { replace: true });
    assert.equal(env.entries.length, countBeforeReplace, 'Replacing a deleted or invalid view cleans the current entry without growing history.');
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });

    await app.go('database', 42, '../evil');
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });
});

test('#42 PHP view link helper formats safe saved-view links and falls back to the default database link', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function wp_mem_entry_workspace_url() { return 'https://example.test/'; }
                require $argv[1];
                echo json_encode([
                    'default' => wp_mem_databases_view_link(42),
                    'saved' => wp_mem_databases_view_link(42, 'view_Ab3xK9pQ'),
                    'traversal' => wp_mem_databases_view_link(42, '../secret'),
                    'slash' => wp_mem_databases_view_link(42, 'a/b'),
                    'long' => wp_mem_databases_view_link(42, str_repeat('a', 65)),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        default: 'https://example.test/#/database/42',
        saved: 'https://example.test/#/database/42/view_Ab3xK9pQ',
        traversal: 'https://example.test/#/database/42',
        slash: 'https://example.test/#/database/42',
        long: 'https://example.test/#/database/42',
    });
});

test('#50 PHP filter validation and matching normalize boolean operands, handle multi-status in/not_in, missing values, and prune stale fields', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function __( $text ) { return $text; }
                function sanitize_key( $s ) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $s)); }
                function sanitize_text_field( $s ) { return trim((string) $s); }
                class WP_Error {
                    public $code; public $message; public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                require $argv[1];
                $schema = [
                    ['id' => 'approved', 'name' => 'Approved', 'type' => 'boolean', 'options' => []],
                    ['id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => ['To do', 'In progress', 'Done']],
                    ['id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => 9],
                ];
                $map = wp_mem_databases_schema_map($schema);
                $validated = wp_mem_databases_validate_filters([
                    ['field' => 'approved', 'op' => 'eq', 'value' => 'false'],
                    ['field' => 'status', 'op' => 'in', 'value' => ['To do', 'In progress']],
                    ['field' => 'status', 'op' => 'not_in', 'value' => ['Done']],
                ], $schema);
                $bad_bool = wp_mem_databases_validate_filters([
                    ['field' => 'approved', 'op' => 'eq', 'value' => 'maybe'],
                ], $schema);
                $normalized = wp_mem_databases_normalize_filter_rules([
                    ['field' => 'approved', 'op' => 'eq', 'value' => 'false'],
                    ['field' => 'stale_removed', 'op' => 'eq', 'value' => 'x'],
                ], $schema);
                $r_false = ['fields' => ['approved' => false, 'status' => 'To do', 'project' => [11]]];
                $r_true  = ['fields' => ['approved' => true, 'status' => 'Done', 'project' => []]];
                $r_null  = ['fields' => ['approved' => null, 'status' => '', 'project' => []]];
                echo json_encode([
                    'boolNormalized' => $validated[0]['value'],
                    'badBoolCode' => is_wp_error($bad_bool) ? $bad_bool->code : null,
                    'stalePruned' => $normalized,
                    'matchFalseOnFalse' => wp_mem_databases_matches_filter($r_false, $validated[0], $map, 1),
                    'matchFalseOnTrue' => wp_mem_databases_matches_filter($r_true, $validated[0], $map, 1),
                    'matchFalseOnNull' => wp_mem_databases_matches_filter($r_null, $validated[0], $map, 1),
                    'matchInTodo' => wp_mem_databases_matches_filter($r_false, $validated[1], $map, 1),
                    'matchInDone' => wp_mem_databases_matches_filter($r_true, $validated[1], $map, 1),
                    'matchNotInDoneOnTodo' => wp_mem_databases_matches_filter($r_false, $validated[2], $map, 1),
                    'matchNotInDoneOnDone' => wp_mem_databases_matches_filter($r_true, $validated[2], $map, 1),
                    'matchNotInDoneOnEmpty' => wp_mem_databases_matches_filter($r_null, $validated[2], $map, 1),
                    'deniedRelContains' => wp_mem_databases_matches_filter($r_true, ['field' => 'project', 'op' => 'contains', 'value' => '99'], $map, 2),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        boolNormalized: false,
        badBoolCode: 'invalid_filter_value',
        stalePruned: [{ field: 'approved', op: 'eq', value: false }],
        matchFalseOnFalse: true,
        matchFalseOnTrue: false,
        matchFalseOnNull: false,
        matchInTodo: true,
        matchInDone: false,
        matchNotInDoneOnTodo: true,
        matchNotInDoneOnDone: false,
        matchNotInDoneOnEmpty: true,
        deniedRelContains: false,
    });
});

check(
    85,
    'chooseLayout',
    "A status field enables a saved board layout.",
    {
        "layout": "board",
        "types": [
            "status",
            "text"
        ]
    },
    "board",
);

check(
    85,
    'chooseLayout',
    "A calendar falls back to the table after its last date field is removed.",
    {
        "layout": "calendar",
        "types": [
            "text"
        ]
    },
    "table",
);

check(
    85,
    'chooseLayout',
    "An unknown layout falls back to the table.",
    {
        "layout": "unknown",
        "types": []
    },
    "table",
);

check(
    85,
    'applySavedRecord',
    "A rejected card move leaves the prior status intact.",
    {
        "records": [
            {
                "id": 2,
                "status": "Todo"
            }
        ],
        "result": {
            "ok": false,
            "record": {
                "id": 2,
                "status": "Done"
            }
        }
    },
    [
        {
            "id": 2,
            "status": "Todo"
        }
    ],
);

check(
    85,
    'applySavedRecord',
    "A saved edit updates the source row exactly once and preserves its neighbors.",
    {
        "records": [
            {
                "id": 2,
                "status": "Todo"
            },
            {
                "id": 3,
                "status": "Done"
            }
        ],
        "result": {
            "ok": true,
            "record": {
                "id": 2,
                "status": "Review"
            }
        }
    },
    [
        {
            "id": 2,
            "status": "Review"
        },
        {
            "id": 3,
            "status": "Done"
        }
    ],
);

test('#43 embedded database settings normalize layout and clamp perPage bounds consistently in JS and PHP', () => {
    assert.equal(normalizeEmbedPerPage(5), 5);
    assert.equal(normalizeEmbedPerPage('5'), 5);
    assert.equal(normalizeEmbedPerPage(0), 1);
    assert.equal(normalizeEmbedPerPage(-12), 1);
    assert.equal(normalizeEmbedPerPage(250), 100);
    assert.equal(normalizeEmbedPerPage('', 25), 25);
    assert.equal(normalizeEmbedPerPage('not-a-number', 25), 25);
    assert.equal(normalizeEmbedPerPage(false, 25), 25);

    assert.equal(normalizeEmbedLayout('board'), 'board');
    assert.equal(normalizeEmbedLayout('gallery'), 'grid');
    assert.equal(normalizeEmbedLayout('calendar'), 'calendar');
    assert.equal(normalizeEmbedLayout('unknown'), '');
    assert.equal(normalizeEmbedLayout(''), '');

    assert.deepEqual(
        parseEmbedDataset({
            dbId: '17',
            viewId: 'view_table',
            requestedViewId: '',
            layout: 'board',
            layoutOverride: 'board',
            perPage: '5',
        }),
        {
            dbId: 17,
            viewId: '',
            layout: 'board',
            perPage: 5,
            unavailable: false,
            canEditPage: false,
        }
    );

    assert.deepEqual(
        parseEmbedDataset({
            dbId: '17',
            viewId: 'view_filtered',
            requestedViewId: 'view_filtered',
            layoutOverride: 'bogus',
            perPage: '500',
        }),
        {
            dbId: 17,
            viewId: 'view_filtered',
            layout: '',
            perPage: 100,
            unavailable: false,
            canEditPage: false,
        }
    );

    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function sanitize_text_field($v) { return trim((string) $v); }
                require $argv[1];
                echo json_encode([
                    'boardFive' => wp_mem_databases_normalize_embed_attributes(['databaseId' => 17, 'layout' => 'board', 'perPage' => 5]),
                    'clampedLow' => wp_mem_databases_normalize_embed_attributes(['databaseId' => 17, 'layout' => 'gallery', 'perPage' => 0]),
                    'clampedHigh' => wp_mem_databases_normalize_embed_attributes(['databaseId' => 17, 'layout' => 'invalid', 'perPage' => 500]),
                    'defaults' => wp_mem_databases_normalize_embed_attributes(['databaseId' => 17, 'perPage' => 'abc']),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        boardFive: { databaseId: 17, viewId: '', layout: 'board', perPage: 5 },
        clampedLow: { databaseId: 17, viewId: '', layout: 'grid', perPage: 1 },
        clampedHigh: { databaseId: 17, viewId: '', layout: '', perPage: 100 },
        defaults: { databaseId: 17, viewId: '', layout: '', perPage: 25 },
    });
});

test('#44 saved view validation rejects missing, deleted, malformed and private view IDs without silent fallback', () => {
    assert.equal(isUnavailableViewError({ code: 'wp_mem_view_not_found' }), true);
    assert.equal(isUnavailableViewError({ code: 'wp_mem_view_forbidden' }), true);
    assert.equal(isUnavailableViewError({ code: 'invalid_view_id' }), true);
    assert.equal(isUnavailableViewError({ code: 'wp_mem_db_not_found' }), false);

    assert.deepEqual(
        parseEmbedDataset({
            dbId: '17',
            viewId: 'view_deleted',
            requestedViewId: 'view_deleted',
            embedState: 'unavailable',
            canEditPage: '1',
        }),
        {
            dbId: 17,
            viewId: 'view_deleted',
            layout: '',
            perPage: null,
            unavailable: true,
            canEditPage: true,
        }
    );

    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                class WP_Error {
                    public $code;
                    public $message;
                    public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                }
                function add_action() {}
                function __($s) { return $s; }
                $GLOBALS['test_uid'] = 2;
                function get_current_user_id() { return $GLOBALS['test_uid']; }
                function get_post_meta($id, $key, $single = false) {
                    if ($key === '_wp_mem_db_views') {
                        return [
                            ['id' => 'view_shared', 'name' => 'Shared', 'visibility' => 'shared', 'ownerId' => 1],
                            ['id' => 'view_secret', 'name' => 'Secret Admin View', 'visibility' => 'private', 'ownerId' => 1],
                        ];
                    }
                    return '';
                }
                require $argv[1];
                $fmt = static fn($res) => $res instanceof WP_Error
                    ? ['error' => $res->code, 'status' => $res->data['status'] ?? 0, 'message' => $res->message]
                    : ['view' => $res['id'] ?? null];
                $out = [
                    'empty' => wp_mem_databases_resolve_requested_view(10, [], ''),
                    'shared' => $fmt(wp_mem_databases_resolve_requested_view(10, [], 'view_shared')),
                    'missing' => $fmt(wp_mem_databases_resolve_requested_view(10, [], 'view_deleted')),
                    'malformed' => $fmt(wp_mem_databases_resolve_requested_view(10, [], '../evil')),
                    'privateDenied' => $fmt(wp_mem_databases_resolve_requested_view(10, [], 'view_secret')),
                ];
                $GLOBALS['test_uid'] = 1;
                $out['privateOwner'] = $fmt(wp_mem_databases_resolve_requested_view(10, [], 'view_secret'));
                echo json_encode($out);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    const parsed = JSON.parse(output);
    assert.equal(parsed.empty, null);
    assert.deepEqual(parsed.shared, { view: 'view_shared' });
    assert.equal(parsed.missing.error, 'wp_mem_view_not_found');
    assert.equal(parsed.missing.status, 404);
    assert.equal(parsed.malformed.error, 'invalid_view_id');
    assert.equal(parsed.malformed.status, 422);
    assert.equal(parsed.privateDenied.error, 'wp_mem_view_forbidden');
    assert.equal(parsed.privateDenied.status, 403);
    assert.doesNotMatch(parsed.privateDenied.message, /Secret Admin View/);
    assert.deepEqual(parsed.privateOwner, { view: 'view_secret' });
});

test('#44 replacing a nested linked view keeps adjacent blocks and independent display options', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                require $argv[1];
                $embed = [
                    'blockName' => 'wp-mem/database',
                    'attrs' => ['databaseId' => 17, 'viewId' => 'old', 'perPage' => 3, 'layout' => 'list'],
                ];
                $other = $embed;
                $other['attrs']['databaseId'] = 18;
                $blocks = [$embed, $other, ['blockName' => 'core/group', 'innerBlocks' => [$embed, $embed]]];
                $seen = 0;
                $replaced = false;
                $result = wp_mem_databases_replace_embed_view_blocks($blocks, 17, 'old', 1, 'new', $seen, $replaced);
                $blocks[2]['innerBlocks'][0]['attrs']['viewId'] = 'new';
                echo json_encode([$replaced, $blocks === $result]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), [true, true]);
});

test('#45 inline text saves on Enter and keeps line breaks, composition and other controls intact', () => {
    const enter = { key: 'Enter', target: { tagName: 'TEXTAREA' } };
    assert.equal(shouldSubmitTextCell(enter), true);
    for (const change of [
        { key: 'Escape' },
        { target: { tagName: 'INPUT' } },
        { shiftKey: true },
        { ctrlKey: true },
        { altKey: true },
        { metaKey: true },
        { defaultPrevented: true },
        { nativeEvent: { isComposing: true } },
        { isComposing: true },
        { keyCode: 229 },
    ]) {
        assert.equal(shouldSubmitTextCell({ ...enter, ...change }), false);
    }
});

test('#45 record saver serializes consecutive edits, chains server revisions, rejects stale fetches, and preserves real 409 conflicts', async () => {
    const saver = createRecordSaver();
    const sentRevisions = [];
    const applied = [];
    let releaseFirst;
    const firstGate = new Promise((resolve) => {
        releaseFirst = resolve;
    });

    const first = saver.save(
        { dbId: 5, recordId: 99, baseRevision: 1 },
        async (rev) => {
            sentRevisions.push({ edit: 1, rev });
            await firstGate;
            return { ok: true, record: { id: 99, revision: 2, fields: { status: 'Review', notes: 'Old' } } };
        },
        { onSaved: (r) => applied.push(r) }
    );

    const second = saver.save(
        { dbId: 5, recordId: 99, baseRevision: 1 },
        async (rev) => {
            sentRevisions.push({ edit: 2, rev });
            return { ok: true, record: { id: 99, revision: 3, fields: { status: 'Review', notes: 'New' } } };
        },
        { onSaved: (r) => applied.push(r) }
    );

    releaseFirst();
    await Promise.all([first, second]);

    assert.deepEqual(sentRevisions, [
        { edit: 1, rev: 1 },
        { edit: 2, rev: 2 },
    ], 'Enqueue two rapid edits on the same record while both start from revision 1.');
    assert.deepEqual(
        applied.map((r) => r.revision),
        [2, 3]
    );

    const reconciled = saver.reconcile(5, [{ id: 99, revision: 2, fields: { status: 'Review', notes: 'Old' } }]);
    assert.equal(reconciled[0].revision, 3, 'A stale out-of-order GET response at revision 2 cannot overwrite revision 3.');
    assert.equal(reconciled[0].fields.notes, 'New');

    let conflictRecord = null;
    await assert.rejects(
        () =>
            saver.save(
                { dbId: 5, recordId: 99, baseRevision: 3 },
                async (rev) => {
                    assert.equal(rev, 3, 'A genuine conflict from another user (server now at rev 4) is NOT masked.');
                    const err = Object.assign(new Error('Conflict'), {
                        code: 'wp_mem_revision_conflict',
                        data: {
                            status: 409,
                            record: { id: 99, revision: 4, fields: { status: 'Done', notes: 'External' } },
                        },
                    });
                    throw err;
                },
                { onConflict: (rec) => (conflictRecord = rec) }
            ),
        /Conflict/
    );
    assert.equal(conflictRecord?.revision, 4);

    const afterConflictRevs = [];
    await assert.rejects(
        () =>
            saver.save({ dbId: 5, recordId: 99, baseRevision: 1 }, async (rev) => {
                afterConflictRevs.push(rev);
                throw new Error('Still stale');
            }),
        /Still stale/
    );
    assert.deepEqual(afterConflictRevs, [1], 'After conflict cleared the chain, a leftover edit based on rev 1 does NOT silently upgrade to rev 4.');
});

test('#47 board transitions allow clearing optional status to Unassigned and deny required status or read-only moves', () => {
    const optionalField = { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'] };
    const requiredField = { id: 'status', name: 'Status', type: 'status', options: ['To do', 'Done'], required: true };
    const editableRecord = { id: 1, canEdit: true, fields: { status: 'To do' } };
    const readOnlyRecord = { id: 2, canEdit: false, fields: { status: 'To do' } };

    assert.deepEqual(canMoveBoardCard({ record: editableRecord, field: optionalField, targetStatus: '' }), {
        allowed: true,
        value: '',
    });
    assert.deepEqual(canMoveBoardCard({ record: editableRecord, field: optionalField, targetStatus: 'Done' }), {
        allowed: true,
        value: 'Done',
    });

    const requiredDenied = canMoveBoardCard({ record: editableRecord, field: requiredField, targetStatus: '' });
    assert.equal(requiredDenied.allowed, false);
    assert.equal(requiredDenied.code, 'REQUIRED_FIELD');
    assert.match(requiredDenied.reason, /required/i);

    const readOnlyDenied = canMoveBoardCard({ record: readOnlyRecord, field: optionalField, targetStatus: '' });
    assert.equal(readOnlyDenied.allowed, false);
    assert.equal(readOnlyDenied.code, 'FORBIDDEN');

    const invalidLane = canMoveBoardCard({ record: editableRecord, field: optionalField, targetStatus: 'Blocked' });
    assert.equal(invalidLane.allowed, false);
    assert.equal(invalidLane.code, 'INVALID_STATUS');

    const lanesWithEmptyDrop = groupRecordsForBoard([editableRecord], optionalField, { includeEmptyUnassigned: true });
    assert.equal(lanesWithEmptyDrop.at(-1)?.label, 'Unassigned');
    assert.equal(lanesWithEmptyDrop.at(-1)?.isUnassigned, true);
    assert.deepEqual(lanesWithEmptyDrop.at(-1)?.records, []);

    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function __($s) { return $s; }
                function sanitize_text_field($v) { return trim((string) $v); }
                require $argv[1];
                $opt = ['id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => ['To do', 'Done']];
                $req = ['id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => ['To do', 'Done'], 'required' => true];
                echo json_encode([
                    'optionalClear' => wp_mem_databases_validate_field_value($opt, ''),
                    'requiredClear' => wp_mem_databases_validate_field_value($req, ''),
                    'requiredSet' => wp_mem_databases_validate_field_value($req, 'Done'),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    const phpRes = JSON.parse(output);
    assert.deepEqual(phpRes.optionalClear, { ok: true, value: '', error: '' });
    assert.equal(phpRes.requiredClear.ok, false);
    assert.match(phpRes.requiredClear.error, /required/i);
    assert.deepEqual(phpRes.requiredSet, { ok: true, value: 'Done', error: '' });
});

test('#48 calendar month normalization, view deletion fallback and history transitions preserve originating view and month', async () => {
    assert.equal(normalizeCalendarMonth('2027-01'), '2027-01');
    assert.equal(normalizeCalendarMonth('2026-12'), '2026-12');
    for (const bad of ['', '2026-00', '2026-13', '2026-6', '0000-01', '2026-06-01', '../2026-06', null]) {
        assert.equal(normalizeCalendarMonth(bad), '', `Expected empty month for ${bad}`);
    }
    const localFirst = monthKeyToDate('2027-01');
    assert.equal(localFirst.getFullYear(), 2027);
    assert.equal(localFirst.getMonth(), 0);
    assert.equal(localFirst.getDate(), 1);

    assert.deepEqual(parseRoute('#/database/42/view_calendar?month=2027-01'), {
        view: 'database',
        id: 42,
        savedView: 'view_calendar',
        month: '2027-01',
    });
    assert.deepEqual(parseRoute('#/database/42?month=2027-01'), {
        view: 'database',
        id: 42,
        month: '2027-01',
    });
    assert.deepEqual(parseRoute('#/database/42/view_calendar?month=2027-13'), {
        view: 'database',
        id: 42,
        savedView: 'view_calendar',
    });

    const db = {
        id: 42,
        defaultViewId: 'view_table',
        fields: [{ id: 'due_date', type: 'date' }],
        views: [
            { id: 'view_table', layout: 'table' },
            { id: 'view_list', layout: 'list' },
            { id: 'view_calendar', layout: 'calendar' },
        ],
    };
    assert.deepEqual(
        resolveRecordReturnRoute({ dbId: 42, savedView: 'view_calendar', month: '2027-01' }, db),
        { dbId: 42, savedView: 'view_calendar', month: '2027-01' },
        'Return-route resolution restores existing saved view + calendar month and falls back when deleted.'
    );
    assert.deepEqual(
        resolveRecordReturnRoute({ dbId: 42, savedView: 'view_list', month: '2027-01' }, db),
        { dbId: 42, savedView: 'view_list', month: '' }
    );
    assert.deepEqual(
        resolveRecordReturnRoute({ dbId: 42, savedView: 'view_deleted', month: '2027-01' }, db),
        { dbId: 42, savedView: '', month: '' }
    );
    assert.deepEqual(
        resolveRecordReturnRoute({ dbId: 99, savedView: 'view_calendar', month: '2027-01' }, db),
        { dbId: 42, savedView: '', month: '' }
    );

    const env = mockWorkspaceEnv('https://example.test/#/database/42/view_calendar');
    const rendered = [];
    const app = createWorkspace(env.root, { workspaceUrl: 'https://example.test/' }, async () => ({}));
    app.register('database', (route) => rendered.push(route));
    app.register('read', (route) => rendered.push(route));
    app.register('edit', (route) => rendered.push(route));

    await app.start();
    assert.equal(env.win.location.hash, '#/database/42/view_calendar');

    const rendersBeforeSync = rendered.length;
    app.syncRoute({ savedView: 'view_calendar', month: '2027-01' });
    assert.equal(rendered.length, rendersBeforeSync, 'Moving to a non-current month updates the URL in place without adding extra renders.');
    assert.equal(env.win.location.hash, '#/database/42/view_calendar?month=2027-01');

    await app.go('read', 77, { origin: { dbId: 42, savedView: 'view_calendar', month: '2027-01' } });
    assert.equal(env.win.location.hash, '#/read/77');
    assert.deepEqual(rendered.at(-1).origin, { dbId: 42, savedView: 'view_calendar', month: '2027-01' });

    await app.go('edit', 77);
    assert.deepEqual(rendered.at(-1).origin, { dbId: 42, savedView: 'view_calendar', month: '2027-01' }, 'Switching to edit and back to read on the same record preserves origin.');
    await app.go('read', 77);
    assert.deepEqual(rendered.at(-1).origin, { dbId: 42, savedView: 'view_calendar', month: '2027-01' });

    await env.popTo(0);
    assert.deepEqual(rendered.at(-1), {
        view: 'database',
        id: 42,
        savedView: 'view_calendar',
        month: '2027-01',
    });
});

test('#50 PHP replaceFilters flag, preset lookup, empty-operand predicate parity, and relation sort (#565, #569, #570, #577)', () => {
    const recordQueryPhp = fileURLToPath(new URL('../includes/record-query.php', import.meta.url));
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function __( $text ) { return $text; }
                function sanitize_key( $s ) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $s)); }
                function sanitize_text_field( $s ) { return trim((string) $s); }
                function get_current_user_id() { return $GLOBALS['test_uid']; }
                function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['test_meta'][$id][$key] ?? ''; }
                class WP_Error {
                    public $code; public $message; public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                class FakeWpdb {
                    public $prefix = 'wp_';
                    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\\\' ); }
                    public function prepare( $query, ...$args ) {
                        if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
                        $i = 0;
                        return preg_replace_callback('/%(?:\\.\\d+f|s|d|f|i)/', function($m) use ($args, &$i) {
                            $v = $args[$i++] ?? '';
                            if (str_ends_with($m[0], 'f')) return sprintf($m[0], (float) $v);
                            if ($m[0] === '%d') return (string) (int) $v;
                            if ($m[0] === '%i') return '\`' . $v . '\`';
                            return "'" . addslashes((string) $v) . "'";
                        }, $query);
                    }
                }
                $GLOBALS['wpdb'] = new FakeWpdb();
                $GLOBALS['test_uid'] = 2;
                $GLOBALS['test_meta'] = [
                    10 => [
                        '_wp_mem_db_presets' => [
                            ['id' => 'preset_shared', 'name' => 'Shared', 'visibility' => 'shared', 'ownerId' => 1, 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'Done']]],
                            ['id' => 'preset_priv', 'name' => 'Admin Private', 'visibility' => 'private', 'ownerId' => 1, 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'To do']]],
                            ['id' => 'preset_mine', 'name' => 'My Private', 'visibility' => 'private', 'ownerId' => 2, 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'Review']]],
                        ],
                    ],
                ];
                require $argv[1];
                require $argv[2];

                $schema = [
                    ['id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => ['To do', 'Review', 'Done']],
                    ['id' => 'priority', 'name' => 'Priority', 'type' => 'number', 'options' => []],
                    ['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => []],
                    ['id' => 'due_date', 'name' => 'Due date', 'type' => 'date', 'options' => []],
                    ['id' => 'approved', 'name' => 'Approved', 'type' => 'boolean', 'options' => []],
                    ['id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => 99],
                ];
                $map = wp_mem_databases_schema_map($schema);

                // #565 bool flag parsing
                $bools = [
                    'strFalse' => wp_mem_databases_parse_bool_flag('false'),
                    'strFALSE' => wp_mem_databases_parse_bool_flag('FALSE'),
                    'strZero' => wp_mem_databases_parse_bool_flag('0'),
                    'empty' => wp_mem_databases_parse_bool_flag(''),
                    'null' => wp_mem_databases_parse_bool_flag(null),
                    'boolFalse' => wp_mem_databases_parse_bool_flag(false),
                    'strTrue' => wp_mem_databases_parse_bool_flag('true'),
                    'strOne' => wp_mem_databases_parse_bool_flag('1'),
                    'boolTrue' => wp_mem_databases_parse_bool_flag(true),
                ];

                // #569 preset lookup
                $presetEmpty = wp_mem_databases_resolve_requested_preset(10, $schema, '');
                $presetInvalid = wp_mem_databases_resolve_requested_preset(10, $schema, '../bad');
                $presetUnknown = wp_mem_databases_resolve_requested_preset(10, $schema, 'preset_does_not_exist');
                $presetForbidden = wp_mem_databases_resolve_requested_preset(10, $schema, 'preset_priv');
                $presetShared = wp_mem_databases_resolve_requested_preset(10, $schema, 'preset_shared');
                $presetMine = wp_mem_databases_resolve_requested_preset(10, $schema, 'preset_mine');

                // #570 empty operand predicates & PHP fallback parity
                $recEmpty = ['fields' => ['status' => '', 'priority' => null, 'notes' => '', 'due_date' => '', 'approved' => null]];
                $recZero  = ['fields' => ['status' => 'Done', 'priority' => 0, 'notes' => 'hello', 'due_date' => '2026-12-16', 'approved' => false]];
                $predicates = [
                    'numEqEmpty' => wp_mem_index_predicate(['field' => 'priority', 'op' => 'eq', 'value' => ''], 'number'),
                    'numNeqEmpty' => wp_mem_index_predicate(['field' => 'priority', 'op' => 'neq', 'value' => ''], 'number'),
                    'textContainsEmpty' => wp_mem_index_predicate(['field' => 'notes', 'op' => 'contains', 'value' => ''], 'text'),
                    'textNotContainsEmpty' => wp_mem_index_predicate(['field' => 'notes', 'op' => 'not_contains', 'value' => ''], 'text'),
                    'textEqEmptyIsNotExists' => str_starts_with(wp_mem_index_predicate(['field' => 'notes', 'op' => 'eq', 'value' => ''], 'text'), 'NOT EXISTS (') && !str_contains(wp_mem_index_predicate(['field' => 'notes', 'op' => 'eq', 'value' => ''], 'text'), 'LOWER('),
                    'textNeqEmptyIsExists' => str_starts_with(wp_mem_index_predicate(['field' => 'notes', 'op' => 'neq', 'value' => ''], 'text'), 'EXISTS (') && !str_contains(wp_mem_index_predicate(['field' => 'notes', 'op' => 'neq', 'value' => ''], 'text'), 'LOWER('),
                    'statusEqEmptyIsNotExists' => str_starts_with(wp_mem_index_predicate(['field' => 'status', 'op' => 'eq', 'value' => ''], 'status'), 'NOT EXISTS (') && !str_contains(wp_mem_index_predicate(['field' => 'status', 'op' => 'eq', 'value' => ''], 'status'), 'text_value'),
                    'statusNeqEmptyIsExists' => str_starts_with(wp_mem_index_predicate(['field' => 'status', 'op' => 'neq', 'value' => ''], 'status'), 'EXISTS (') && !str_contains(wp_mem_index_predicate(['field' => 'status', 'op' => 'neq', 'value' => ''], 'status'), 'text_value'),
                    'dateAfterEmpty' => wp_mem_index_predicate(['field' => 'due_date', 'op' => 'after', 'value' => ''], 'date'),
                    'boolEqEmpty' => wp_mem_index_predicate(['field' => 'approved', 'op' => 'eq', 'value' => ''], 'boolean'),
                ];
                $phpFallback = [
                    'numEqEmptyOnZero' => wp_mem_databases_matches_filter($recZero, ['field' => 'priority', 'op' => 'eq', 'value' => ''], $map, 1),
                    'textContainsEmptyOnEmpty' => wp_mem_databases_matches_filter($recEmpty, ['field' => 'notes', 'op' => 'contains', 'value' => ''], $map, 1),
                    'textContainsEmptyOnHello' => wp_mem_databases_matches_filter($recZero, ['field' => 'notes', 'op' => 'contains', 'value' => ''], $map, 1),
                    'textNotContainsEmptyOnEmpty' => wp_mem_databases_matches_filter($recEmpty, ['field' => 'notes', 'op' => 'not_contains', 'value' => ''], $map, 1),
                    'textEqEmptyOnEmpty' => wp_mem_databases_matches_filter($recEmpty, ['field' => 'notes', 'op' => 'eq', 'value' => ''], $map, 1),
                    'textEqEmptyOnHello' => wp_mem_databases_matches_filter($recZero, ['field' => 'notes', 'op' => 'eq', 'value' => ''], $map, 1),
                    'dateAfterEmptyOnDated' => wp_mem_databases_matches_filter($recZero, ['field' => 'due_date', 'op' => 'after', 'value' => ''], $map, 1),
                    'statusInEmptyOnEmpty' => wp_mem_databases_matches_filter($recEmpty, ['field' => 'status', 'op' => 'in', 'value' => ''], $map, 1),
                    'statusNotInEmptyOnEmpty' => wp_mem_databases_matches_filter($recEmpty, ['field' => 'status', 'op' => 'not_in', 'value' => ''], $map, 1),
                ];

                // #577 shared relation sort comparator
                $recordsAsc = [
                    ['id' => 1, 'fields' => ['project' => [], 'priority' => 1]],
                    ['id' => 2, 'fields' => ['project' => [30], 'priority' => 2]],
                    ['id' => 3, 'fields' => ['project' => [10], 'priority' => 3]],
                    ['id' => 4, 'fields' => ['project' => [20], 'priority' => 1]],
                ];
                $recordsDesc = $recordsAsc;
                wp_mem_databases_sort_records($recordsAsc, [['field' => 'project', 'direction' => 'asc']], $map);
                wp_mem_databases_sort_records($recordsDesc, [['field' => 'project', 'direction' => 'desc']], $map);

                echo json_encode([
                    'bools' => $bools,
                    'presets' => [
                        'empty' => $presetEmpty,
                        'invalid' => [$presetInvalid->code, $presetInvalid->data['status']],
                        'unknown' => [$presetUnknown->code, $presetUnknown->data['status']],
                        'forbidden' => [$presetForbidden->code, $presetForbidden->data['status']],
                        'sharedId' => $presetShared['id'],
                        'mineId' => $presetMine['id'],
                    ],
                    'predicates' => $predicates,
                    'phpFallback' => $phpFallback,
                    'relSortAsc' => array_column($recordsAsc, 'id'),
                    'relSortDesc' => array_column($recordsDesc, 'id'),
                ]);
            `,
            databasesPhp,
            recordQueryPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        bools: {
            strFalse: false,
            strFALSE: false,
            strZero: false,
            empty: false,
            null: false,
            boolFalse: false,
            strTrue: true,
            strOne: true,
            boolTrue: true,
        },
        presets: {
            empty: null,
            invalid: ['invalid_preset_id', 422],
            unknown: ['wp_mem_preset_not_found', 404],
            forbidden: ['wp_mem_preset_forbidden', 403],
            sharedId: 'preset_shared',
            mineId: 'preset_mine',
        },
        predicates: {
            numEqEmpty: '0=1',
            numNeqEmpty: '0=1',
            textContainsEmpty: '1=1',
            textNotContainsEmpty: '0=1',
            textEqEmptyIsNotExists: true,
            textNeqEmptyIsExists: true,
            statusEqEmptyIsNotExists: true,
            statusNeqEmptyIsExists: true,
            dateAfterEmpty: '0=1',
            boolEqEmpty: '0=1',
        },
        phpFallback: {
            numEqEmptyOnZero: false,
            textContainsEmptyOnEmpty: true,
            textContainsEmptyOnHello: true,
            textNotContainsEmptyOnEmpty: false,
            textEqEmptyOnEmpty: true,
            textEqEmptyOnHello: false,
            dateAfterEmptyOnDated: false,
            statusInEmptyOnEmpty: false,
            statusNotInEmptyOnEmpty: true,
        },
        relSortAsc: [3, 4, 2, 1],
        relSortDesc: [2, 4, 3, 1],
    });
});
