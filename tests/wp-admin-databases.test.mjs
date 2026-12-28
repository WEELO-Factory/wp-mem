import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createWorkspace, parseRoute } from '../src/admin/boot.mjs';
import {
    canMoveBoardCard,
    createRecordSaver,
    groupRecordsForBoard,
    isUnavailableViewError,
    monthKeyToDate,
    normalizeCalendarMonth,
    normalizeEmbedLayout,
    normalizeEmbedPerPage,
    parseEmbedDataset,
    resolveRecordReturnRoute,
    shouldSubmitTextCell,
} from '../src/admin/databases.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/databases');
const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));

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

    // Reject malformed, overly long, traversal or non-database 3-segment hashes.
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

    // Normal default database route stays free of a savedView suffix.
    await app.go('database', 42);
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });

    // Selecting a saved view pushes a new history entry.
    await app.go('database', 42, 'view_Board77');
    assert.equal(env.win.location.hash, '#/database/42/view_Board77');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Board77' });
    assert.equal(env.entries.length, 3);

    // Browser Back and Forward restore the exact database view state.
    await env.popTo(1);
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });
    await env.popTo(2);
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Board77' });

    // Replacing a deleted or invalid view cleans the current entry without growing history.
    const countBeforeReplace = env.entries.length;
    await app.go('database', 42, '', { replace: true });
    assert.equal(env.entries.length, countBeforeReplace);
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });

    // Unsafe savedView values are stripped before touching URL or state.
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

    // Enqueue two rapid edits on the same record while both start from revision 1.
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
    ]);
    assert.deepEqual(
        applied.map((r) => r.revision),
        [2, 3]
    );

    // A stale out-of-order GET response at revision 2 cannot overwrite revision 3.
    const reconciled = saver.reconcile(5, [{ id: 99, revision: 2, fields: { status: 'Review', notes: 'Old' } }]);
    assert.equal(reconciled[0].revision, 3);
    assert.equal(reconciled[0].fields.notes, 'New');

    // A genuine conflict from another user (server now at rev 4) is NOT masked.
    let conflictRecord = null;
    await assert.rejects(
        () =>
            saver.save(
                { dbId: 5, recordId: 99, baseRevision: 3 },
                async (rev) => {
                    assert.equal(rev, 3);
                    const err = new Error('Conflict');
                    err.code = 'wp_mem_revision_conflict';
                    err.data = {
                        status: 409,
                        record: { id: 99, revision: 4, fields: { status: 'Done', notes: 'External' } },
                    };
                    throw err;
                },
                { onConflict: (rec) => (conflictRecord = rec) }
            ),
        /Conflict/
    );
    assert.equal(conflictRecord?.revision, 4);

    // After conflict cleared the chain, a leftover edit based on rev 1 does NOT silently upgrade to rev 4.
    const afterConflictRevs = [];
    await assert.rejects(
        () =>
            saver.save({ dbId: 5, recordId: 99, baseRevision: 1 }, async (rev) => {
                afterConflictRevs.push(rev);
                throw new Error('Still stale');
            }),
        /Still stale/
    );
    assert.deepEqual(afterConflictRevs, [1]);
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

    // Verify PHP field validation enforces required vs optional clearing identically.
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
    // Invalid month param is stripped safely without breaking the database route.
    assert.deepEqual(parseRoute('#/database/42/view_calendar?month=2027-13'), {
        view: 'database',
        id: 42,
        savedView: 'view_calendar',
    });

    // Return-route resolution restores existing saved view + calendar month and falls back when deleted.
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
        { dbId: 42, savedView: 'view_calendar', month: '2027-01' }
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

    // History transitions preserve calendar month via syncRoute and record origin across read <-> edit and Back.
    const env = mockWorkspaceEnv('https://example.test/#/database/42/view_calendar');
    const rendered = [];
    const app = createWorkspace(env.root, { workspaceUrl: 'https://example.test/' }, async () => ({}));
    app.register('database', (route) => rendered.push(route));
    app.register('read', (route) => rendered.push(route));
    app.register('edit', (route) => rendered.push(route));

    await app.start();
    assert.equal(env.win.location.hash, '#/database/42/view_calendar');

    // Moving to a non-current month updates the URL in place without adding extra renders.
    const rendersBeforeSync = rendered.length;
    app.syncRoute({ savedView: 'view_calendar', month: '2027-01' });
    assert.equal(rendered.length, rendersBeforeSync);
    assert.equal(env.win.location.hash, '#/database/42/view_calendar?month=2027-01');

    // Opening a record stores the originating view and month in history state.
    await app.go('read', 77, { origin: { dbId: 42, savedView: 'view_calendar', month: '2027-01' } });
    assert.equal(env.win.location.hash, '#/read/77');
    assert.deepEqual(rendered.at(-1).origin, { dbId: 42, savedView: 'view_calendar', month: '2027-01' });

    // Switching to edit and back to read on the same record preserves origin.
    await app.go('edit', 77);
    assert.deepEqual(rendered.at(-1).origin, { dbId: 42, savedView: 'view_calendar', month: '2027-01' });
    await app.go('read', 77);
    assert.deepEqual(rendered.at(-1).origin, { dbId: 42, savedView: 'view_calendar', month: '2027-01' });

    // Browser Back to the calendar entry restores both savedView and month.
    await env.popTo(0);
    assert.deepEqual(rendered.at(-1), {
        view: 'database',
        id: 42,
        savedView: 'view_calendar',
        month: '2027-01',
    });
});

test('#568 PHP REST version token parser requires positive integers and rejects omitted or malformed values', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function __( $text ) { return $text; }
                class WP_Error {
                    public $code; public $message; public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                require $argv[1];
                $check = function($params, $key) {
                    $r = wp_mem_databases_require_version_token($params, $key, $key . '_required', 'missing', 'invalid_' . $key, 'invalid');
                    return is_wp_error($r) ? ['err' => $r->code, 'status' => $r->data['status'] ?? 0] : ['ok' => $r];
                };
                echo json_encode([
                    'intValid' => $check(['schemaVersion' => 5], 'schemaVersion'),
                    'strValid' => $check(['revision' => '12'], 'revision'),
                    'omitted' => $check(['fields' => []], 'schemaVersion'),
                    'nullVal' => $check(['revision' => null], 'revision'),
                    'emptyStr' => $check(['revision' => ''], 'revision'),
                    'zero' => $check(['schemaVersion' => 0], 'schemaVersion'),
                    'negative' => $check(['revision' => -3], 'revision'),
                    'floatVal' => $check(['schemaVersion' => 2.5], 'schemaVersion'),
                    'boolTrue' => $check(['revision' => true], 'revision'),
                    'alpha' => $check(['revision' => 'abc'], 'revision'),
                    'padded' => $check(['schemaVersion' => ' 3 '], 'schemaVersion'),
                    'leadingZero' => $check(['revision' => '01'], 'revision'),
                    'arrayVal' => $check(['schemaVersion' => [1]], 'schemaVersion'),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        intValid: { ok: 5 },
        strValid: { ok: 12 },
        omitted: { err: 'schemaVersion_required', status: 422 },
        nullVal: { err: 'revision_required', status: 422 },
        emptyStr: { err: 'revision_required', status: 422 },
        zero: { err: 'invalid_schemaVersion', status: 422 },
        negative: { err: 'invalid_revision', status: 422 },
        floatVal: { err: 'invalid_schemaVersion', status: 422 },
        boolTrue: { err: 'invalid_revision', status: 422 },
        alpha: { err: 'invalid_revision', status: 422 },
        padded: { err: 'invalid_schemaVersion', status: 422 },
        leadingZero: { err: 'invalid_revision', status: 422 },
        arrayVal: { err: 'invalid_schemaVersion', status: 422 },
    });
});

test('#571 and #572 PHP schema CAS allows a single winner, avoids double bumps, and rolls back multi-target reciprocal conflicts', () => {
    const recordIndexPhp = fileURLToPath(new URL('../includes/record-index.php', import.meta.url));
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
                function is_user_logged_in() { return true; }
                function current_user_can( $cap, $id = 0 ) {
                    if ($cap === 'read' || $cap === 'read_post') return true;
                    return !in_array((int) $id, $GLOBALS['denied_edit_ids'] ?? [], true);
                }
                class WP_Post {
                    public $ID; public $post_type = 'wp_mem_db'; public $post_status = 'publish'; public $post_password = '';
                    public function __construct($id) { $this->ID = $id; }
                }
                class WP_Error {
                    public $code; public $message; public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                    public function get_error_code() { return $this->code; }
                    public function get_error_data() { return $this->data; }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                $GLOBALS['posts'] = [10 => new WP_Post(10), 20 => new WP_Post(20), 30 => new WP_Post(30), 40 => new WP_Post(40)];
                $GLOBALS['denied_edit_ids'] = [40];
                function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
                $GLOBALS['meta'] = [
                    10 => ['_wp_mem_db_schema' => [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 5],
                    20 => ['_wp_mem_db_schema' => [['id' => 'status', 'name' => 'Status', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 1],
                    30 => ['_wp_mem_db_schema' => [['id' => 'summary', 'name' => 'Summary', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 1],
                    40 => ['_wp_mem_db_schema' => [['id' => 'locked', 'name' => 'Locked', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 1],
                ];
                $GLOBALS['rebuilds'] = [];
                $GLOBALS['wpdb'] = new class {
                    public $posts = 'wp_posts';
                    public $postmeta = 'wp_postmeta';
                    public $last_error = '';
                    public function prepare($sql, ...$args) { return $sql; }
                    public function get_col($sql) { return []; }
                };
                function get_option($k, $d = false) { return $k === 'wp_mem_index_version' ? 1 : $d; }
                function wp_next_scheduled() { return true; }
                function wp_schedule_single_event() {}
                function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][(int) $id][$key] ?? ''; }
                function update_post_meta($id, $key, $val) {
                    $id = (int) $id;
                    $prev = $GLOBALS['meta'][$id][$key] ?? null;
                    if ($prev === $val) return false;
                    $GLOBALS['meta'][$id][$key] = $val;
                    if ($key === '_wp_mem_db_schema') {
                        wp_mem_index_on_meta(1, $id, $key);
                    }
                    if ($key === '_wp_mem_index_cursor') {
                        $GLOBALS['rebuilds'][] = $id;
                    }
                    return true;
                }
                function delete_post_meta($id, $key) { unset($GLOBALS['meta'][(int) $id][$key]); return true; }
                function current_filter() { return 'updated_post_meta'; }
                require $argv[2];
                require $argv[1];

                // #571: Two commits with the same expected schemaVersion=5 -> strictly one succeeds (5->6), no double bump, index rebuilt.
                $schemaA = [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''], ['id' => 'alpha', 'name' => 'Alpha', 'type' => 'text', 'options' => [], 'default' => '']];
                $schemaB = [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''], ['id' => 'beta', 'name' => 'Beta', 'type' => 'text', 'options' => [], 'default' => '']];
                $first  = wp_mem_schema_commit(10, 5, $schemaA);
                $second = wp_mem_schema_commit(10, 5, $schemaB);

                // #572: Plan reciprocal relations to DB 20 and DB 30, then advance DB 30 concurrently before commit.
                $plan = wp_mem_databases_plan_reciprocal_schema([
                    ['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''],
                    ['id' => 'rel20', 'name' => 'Rel20', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 20, 'reciprocalName' => 'Back 20'],
                    ['id' => 'rel30', 'name' => 'Rel30', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 30, 'reciprocalName' => 'Back 30'],
                ], 10);
                // Concurrent Editor A updates DB 30 (version 1 -> 2, adds concurrent_field).
                $db30Concurrent = [
                    ['id' => 'summary', 'name' => 'Summary', 'type' => 'text', 'options' => [], 'default' => ''],
                    ['id' => 'concurrent_field', 'name' => 'Concurrent', 'type' => 'text', 'options' => [], 'default' => ''],
                ];
                wp_mem_schema_commit(30, 1, $db30Concurrent);
                $commitConflict = wp_mem_databases_commit_reciprocal_schema($plan['target_updates'], 10);

                // Unauthorized reciprocal target (DB 40) is rejected with 403 before acquiring any locks.
                $unauthLock = wp_mem_databases_collect_reciprocal_lock_ids([
                    ['id' => 'rel40', 'name' => 'Rel40', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 40, 'reciprocalName' => 'Denied'],
                ], 10);
                $sortedLocks = wp_mem_databases_collect_reciprocal_lock_ids([
                    ['id' => 'rel30', 'name' => 'Rel30', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 30, 'reciprocalName' => 'B30'],
                    ['id' => 'rel20', 'name' => 'Rel20', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 20, 'reciprocalName' => 'B20'],
                ], 10);

                echo json_encode([
                    'firstOk' => !is_wp_error($first) && $first['next_version'] === 6,
                    'secondCode' => is_wp_error($second) ? $second->get_error_code() : null,
                    'secondStatus' => is_wp_error($second) ? ($second->get_error_data()['status'] ?? 0) : 0,
                    'db10Version' => wp_mem_schema_version(10),
                    'db10Fields' => array_column(wp_mem_databases_get_schema(10), 'id'),
                    'rebuiltDb10' => in_array(10, $GLOBALS['rebuilds'], true),
                    'commitConflictCode' => is_wp_error($commitConflict) ? $commitConflict->get_error_code() : null,
                    'commitConflictStatus' => is_wp_error($commitConflict) ? ($commitConflict->get_error_data()['status'] ?? 0) : 0,
                    'db20RolledBackVersion' => wp_mem_schema_version(20),
                    'db20RolledBackFields' => array_column(wp_mem_databases_get_schema(20), 'id'),
                    'db30PreservedVersion' => wp_mem_schema_version(30),
                    'db30PreservedFields' => array_column(wp_mem_databases_get_schema(30), 'id'),
                    'unauthLockCode' => is_wp_error($unauthLock) ? $unauthLock->get_error_code() : null,
                    'unauthLockStatus' => is_wp_error($unauthLock) ? ($unauthLock->get_error_data()['status'] ?? 0) : 0,
                    'sortedLocks' => $sortedLocks,
                ]);
            `,
            databasesPhp,
            recordIndexPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        firstOk: true,
        secondCode: 'stale_schema',
        secondStatus: 409,
        db10Version: 6,
        db10Fields: ['notes', 'alpha'],
        rebuiltDb10: true,
        commitConflictCode: 'stale_schema',
        commitConflictStatus: 409,
        db20RolledBackVersion: 1,
        db20RolledBackFields: ['status'],
        db30PreservedVersion: 2,
        db30PreservedFields: ['summary', 'concurrent_field'],
        unauthLockCode: 'wp_mem_reciprocal_forbidden',
        unauthLockStatus: 403,
        sortedLocks: [20, 30],
    });
});
