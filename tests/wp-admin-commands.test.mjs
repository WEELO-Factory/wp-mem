import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { createWorkspace, normalizeDiscussionTarget, parseRoute } from '../src/admin/boot.mjs';
import {
    buildHelpTopics,
    canCreateCaptureDatabase,
    canRequestCaptureAccess,
    canSaveCapture,
    captureMatchQuery,
    captureSubmitLabel,
    filterCommands,
    inboxNavigation,
    inboxTarget,
    searchResultNavigation,
} from '../src/admin/commands.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/commands');

function createMockWindow(initialHash = '') {
    let hash = initialHash;
    let href = 'https://example.test/workspace/' + initialHash;
    const listeners = new Map();
    const historyCalls = [];
    const win = {
        location: {
            origin: 'https://example.test',
            get hash() {
                return hash;
            },
            get href() {
                return href;
            },
        },
        history: {
            pushState(_state, _title, url) {
                historyCalls.push({ method: 'pushState', url });
                const parsed = new URL(url, href);
                href = parsed.href;
                hash = parsed.hash;
            },
            replaceState(_state, _title, url) {
                historyCalls.push({ method: 'replaceState', url });
                const parsed = new URL(url, href);
                href = parsed.href;
                hash = parsed.hash;
            },
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        dispatch(type) {
            for (const fn of listeners.get(type) || []) fn();
        },
    };
    const root = { ownerDocument: { defaultView: win } };
    return { root, win, historyCalls, setHash(nextHash) { hash = nextHash; href = 'https://example.test/workspace/' + nextHash; } };
}

test('#35 searchResultNavigation targets Discuss for comments and replies while keeping pages and records plain', () => {
    assert.deepEqual(
        searchResultNavigation({
            id: 'comment:22',
            objectId: 22,
            commentId: 22,
            pageId: 10,
            type: 'comment',
            route: { view: 'read', id: 10, discussion: { scope: 'comment', threadId: '22' } },
        }),
        { view: 'read', id: 10, options: { scope: 'comment', threadId: '22' } },
    );

    assert.deepEqual(
        searchResultNavigation({
            id: 'comment:45',
            objectId: 45,
            commentId: 45,
            pageId: 10,
            type: 'comment',
        }),
        { view: 'read', id: 10, options: { scope: 'comment', threadId: '45' } },
    );

    assert.deepEqual(
        searchResultNavigation({
            id: 'page:10',
            objectId: 10,
            pageId: 10,
            type: 'page',
            route: { view: 'read', id: 10 },
        }),
        { view: 'read', id: 10 },
    );

    assert.deepEqual(
        searchResultNavigation({
            id: 'record:35',
            objectId: 35,
            pageId: 35,
            databaseId: 7,
            type: 'record',
            route: { view: 'read', id: 35 },
        }),
        { view: 'read', id: 35 },
    );

    assert.equal(searchResultNavigation({ id: 'comment:99', type: 'comment' }), null);
    assert.equal(searchResultNavigation(null), null);
});

test('#35 read route carries ephemeral route.discussion while preserving #/read/<id>, savedView, and cancelled navigation', async () => {
    assert.deepEqual(normalizeDiscussionTarget({ scope: 'comment', threadId: '22' }), {
        scope: 'comment',
        threadId: '22',
    });
    assert.deepEqual(normalizeDiscussionTarget({ scope: 'note', threadId: 'note_7' }), {
        scope: 'note',
        threadId: 'note_7',
    });
    assert.equal(normalizeDiscussionTarget({ scope: 'other', threadId: '22' }), null);
    assert.equal(normalizeDiscussionTarget('board'), null);

    const { root, win, setHash } = createMockWindow('#/home');
    const app = createWorkspace(root, {}, async () => ({}));
    const rendered = [];
    for (const view of ['home', 'read', 'edit', 'database']) {
        app.register(view, (next) => {
            rendered.push(next);
        });
    }
    await app.start();

    // Comment navigation attaches ephemeral discussion metadata and keeps #/read/<id>.
    const ok = await app.go('read', 42, { scope: 'comment', threadId: '15' });
    assert.equal(ok, true);
    assert.equal(win.location.hash, '#/read/42');
    assert.deepEqual(app.route, {
        view: 'read',
        id: 42,
        discussion: { scope: 'comment', threadId: '15' },
    });

    // Parsing the URL hash (reload / history navigation) never carries route.discussion.
    assert.deepEqual(parseRoute(win.location.hash), { view: 'read', id: 42 });

    // Database savedView behavior remains intact.
    await app.go('database', 17, 'kanban');
    assert.equal(win.location.hash, '#/database/17/kanban');
    assert.deepEqual(app.route, { view: 'database', id: 17, savedView: 'kanban' });

    // Popstate back to #/read/42 omits ephemeral discussion state.
    setHash('#/read/42');
    win.dispatch('popstate');
    await Promise.resolve();
    assert.deepEqual(app.route, { view: 'read', id: 42 });

    // Cancelled navigation (e.g. dirty editor guard) never activates route.discussion.
    await app.go('edit', 9);
    const unguard = app.guard(async () => false);
    const countBefore = rendered.length;
    const cancelled = await app.go('read', 42, { scope: 'comment', threadId: '15' });
    assert.equal(cancelled, false);
    assert.equal(rendered.length, countBefore);
    assert.deepEqual(app.route, { view: 'edit', id: 9 });
    assert.equal(win.location.hash, '#/edit/9');
    unguard();

    // Superseded async navigation discards the earlier discussion route.
    let releaseFirst;
    const unguardSlow = app.guard(async (next) => {
        if (next.id === 42) {
            return new Promise((resolve) => {
                releaseFirst = resolve;
            });
        }
        return true;
    });
    const slowNav = app.go('read', 42, { scope: 'comment', threadId: '15' });
    const fastNav = app.go('read', 77);
    assert.equal(await fastNav, true);
    releaseFirst(true);
    assert.equal(await slowNav, false);
    assert.deepEqual(app.route, { view: 'read', id: 77 });
    assert.equal(win.location.hash, '#/read/77');
    unguardSlow();
});

test('#67 inboxTarget builds read-route discussion targets only for valid scope and threadId', () => {
    assert.equal(typeof inboxTarget, 'function', 'Expected inboxTarget export in src/admin/commands.mjs');
    assert.deepEqual(inboxTarget({ pageId: 10, scope: 'comment', threadId: '42' }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(inboxTarget({ pageId: 10, scope: 'comment', threadId: 42 }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(inboxTarget({ pageId: 10, scope: 'note', threadId: 'note_abc123' }), {
        scope: 'note',
        threadId: 'note_abc123',
    });
    assert.equal(inboxTarget({ pageId: 10 }), null);
    assert.equal(inboxTarget({ pageId: 10, scope: 'comment', threadId: '' }), null);
    assert.equal(inboxTarget({ pageId: 10, scope: 'invite', threadId: 'inv_1' }), null);
    assert.equal(inboxTarget(null), null);
});

test('#67 inbox target parsing normalizes comment, private note and legacy inbox entries', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const parse = (entry) =>
        JSON.parse(
            execFileSync(
                'php',
                [
                    '-r',
                    `
                    define('ABSPATH', dirname($argv[1]) . '/');
                    require $argv[1];
                    if (!function_exists('wp_mem_commands_parse_inbox_target')) {
                        fwrite(STDERR, 'Missing wp_mem_commands_parse_inbox_target');
                        exit(2);
                    }
                    $entry = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                    echo json_encode(wp_mem_commands_parse_inbox_target($entry), JSON_THROW_ON_ERROR);
                    `,
                    file,
                ],
                { input: JSON.stringify(entry), encoding: 'utf8' }
            )
        );

    assert.deepEqual(parse({ scope: 'comment', threadId: 'comment-42' }), {
        isNote: false,
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(parse({ scope: 'comment', threadId: '42' }), {
        isNote: false,
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(parse({ scope: 'comment', eventKey: 'comment:10:c-55:3' }), {
        isNote: false,
        scope: 'comment',
        threadId: '55',
    });
    assert.deepEqual(parse({ scope: 'note', threadId: 'note_abc123' }), {
        isNote: true,
        scope: 'note',
        threadId: 'note_abc123',
    });
    assert.deepEqual(parse({ threadId: 'note_legacy01' }), {
        isNote: true,
        scope: 'note',
        threadId: 'note_legacy01',
    });
    assert.deepEqual(parse({ eventKey: 'note:10:n-note_legacy02:2' }), {
        isNote: true,
        scope: 'note',
        threadId: 'note_legacy02',
    });
    assert.deepEqual(parse({ scope: 'note', threadId: '' }), {
        isNote: true,
        scope: '',
        threadId: '',
    });
    assert.deepEqual(parse({ scope: 'note', threadId: '../bad' }), {
        isNote: true,
        scope: '',
        threadId: '',
    });
    assert.deepEqual(parse({ scope: 'comment', threadId: 'comment-0' }), {
        isNote: false,
        scope: '',
        threadId: '',
    });
    assert.deepEqual(parse({ pageId: 10, message: 'Legacy alert without metadata' }), {
        isNote: false,
        scope: '',
        threadId: '',
    });
});

test('#39 readers can find page and database access instructions by searching help for shared material', () => {
    const [topic] = filterCommands(buildHelpTopics({ canCreate: false }), 'shared');
    assert.equal(topic?.id, 'sharing');
    assert.match(topic.steps.join(' '), /under Shared in the sidebar.*Ask the page owner.*site administrator/);
});

test('#33 capture help explains the draft destination and access only to people who can capture', () => {
    const steps = (canCreate) => buildHelpTopics({ canCreate }).find(({ id }) => id === 'capture').steps.join(' ');
    assert.match(steps(true), /draft page under Personal.*can edit the draft.*Share/);
    assert.match(steps(true), /database you can edit.*New database/);
    assert.doesNotMatch(steps(false), /draft page under Personal/);
    assert.doesNotMatch(steps(false), /New database/);
});

test('#33 tasks need a current, editable database while notes can be saved without one', () => {
    const task = { kind: 'task', title: 'Review replay policy', text: '', databaseId: '42' };
    const destinations = { canCreate: true, databases: [{ id: 42 }] };
    assert.equal(canSaveCapture(task, destinations), true);
    assert.equal(canSaveCapture({ ...task, title: ' ' }, destinations), false);
    assert.equal(canSaveCapture({ ...task, databaseId: 0 }, destinations), false);
    assert.equal(canSaveCapture(task, undefined), false);
    assert.equal(canSaveCapture(task, { canCreate: true, databases: [] }), false);
    assert.equal(canSaveCapture(task, { canCreate: true, databases: [{ id: 18 }] }), false);
    assert.equal(canSaveCapture({ ...task, kind: 'note' }, { canCreate: true, databases: [] }), true);
    assert.equal(canSaveCapture({ ...task, kind: 'note' }, { canCreate: false, databases: [] }), false);
});

test('#33 capture draft helpers distinguish intentional updates from new captures (#381)', () => {
    const destinations = { canCreate: true, databases: [] };
    const base = { kind: 'note', title: 'Instructor brief', text: 'Add arrival checklist.', databaseId: 0 };
    assert.deepEqual(captureMatchQuery(base), {
        title: 'Instructor brief',
        text: 'Add arrival checklist.',
        kind: 'note',
        databaseId: 0,
    });
    assert.equal(captureMatchQuery({ kind: 'note', title: ' ', text: 'a', databaseId: 0 }), null);
    assert.equal(captureSubmitLabel(base), 'Save');
    assert.equal(captureSubmitLabel({ ...base, targetId: 19 }), 'Update existing');
    assert.equal(canSaveCapture({ ...base, kind: 'task', targetId: 19, targetCanEdit: true }, destinations), true);
    assert.equal(canSaveCapture({ ...base, kind: 'note', targetId: 19, targetCanEdit: false }, destinations), false);
    assert.equal(canSaveCapture({ ...base, title: ' ', text: ' ', targetId: 19, targetCanEdit: true }, destinations), false);
    assert.equal(canSaveCapture({ ...base, targetId: 19, targetCanEdit: true }, { canCreate: false, databases: [] }), false);
});

test('#33 capture matching scores shorter titles and builds non-overwriting append blocks (#381)', () => {
    const file = fileURLToPath(new URL('../includes/commands.php', import.meta.url));
    const runPhp = (code, payload) =>
        JSON.parse(
            execFileSync(
                'php',
                [
                    '-r',
                    `
                    define('ABSPATH', dirname($argv[1]) . '/');
                    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
                    require $argv[1];
                    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                    ${code}
                    `,
                    file,
                ],
                { input: JSON.stringify(payload), encoding: 'utf8' }
            )
        );

    const scores = runPhp(
        `
        if (!function_exists('wp_mem_commands_score_capture_match')) {
            fwrite(STDERR, 'Missing wp_mem_commands_score_capture_match');
            exit(2);
        }
        $out = array();
        foreach ($input['cases'] as $name => $case) {
            $out[$name] = wp_mem_commands_score_capture_match($case['draft'], $case['candidate']);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        {
            cases: {
                shorterTitle: {
                    draft: {
                        kind: 'note',
                        title: 'Instructor brief',
                        text: 'Add slide deck link for Sam.',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Follow up on instructor brief for Sam',
                        body: 'Confirm room setup and schedule.',
                        fieldsText: '',
                        context: 'Personal',
                        databaseId: 0,
                        captured: true,
                    },
                },
                reorderedTokens: {
                    draft: {
                        kind: 'note',
                        title: 'Sam brief workshop',
                        text: 'Share checklist.',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Workshop instructor brief for Sam',
                        body: 'Room prep.',
                        fieldsText: '',
                        context: 'Personal',
                        databaseId: 0,
                        captured: false,
                    },
                },
                stopWordsOnly: {
                    draft: {
                        kind: 'note',
                        title: 'For the with',
                        text: 'and to of',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Follow up for the team with notes',
                        body: 'Notes and details to share.',
                        fieldsText: '',
                        context: 'Personal',
                        databaseId: 0,
                        captured: false,
                    },
                },
                unrelated: {
                    draft: {
                        kind: 'note',
                        title: 'Instructor brief',
                        text: 'Add slide deck link.',
                        databaseId: 0,
                    },
                    candidate: {
                        type: 'page',
                        title: 'Quarterly invoice audit',
                        body: 'Review catering receipts.',
                        fieldsText: '',
                        context: 'Shared',
                        databaseId: 0,
                        captured: false,
                    },
                },
            },
        }
    );

    assert.ok(scores.shorterTitle > 50, 'Shorter title + extra details must score strongly');
    assert.ok(scores.reorderedTokens > 30, 'Reordered overlapping tokens must score strongly');
    assert.equal(scores.stopWordsOnly, 0, 'Stopwords alone must not trigger matches');
    assert.equal(scores.unrelated, 0, 'Unrelated pages must score 0');

    const appended = runPhp(
        `
        if (!function_exists('wp_mem_commands_build_append_blocks')) {
            fwrite(STDERR, 'Missing wp_mem_commands_build_append_blocks');
            exit(2);
        }
        $out = array(
            'shorterTitle' => wp_mem_commands_build_append_blocks(
                'Follow up on instructor brief for Sam',
                'Instructor brief',
                'Add slide deck link.'
            ),
            'distinctTitle' => wp_mem_commands_build_append_blocks(
                'Follow up on instructor brief for Sam',
                'Arrival checklist',
                'Confirm badge pickup.'
            ),
            'emptyUpdate' => wp_mem_commands_build_append_blocks(
                'Follow up on instructor brief for Sam',
                'Instructor brief',
                ''
            ),
        );
        echo json_encode($out, JSON_THROW_ON_ERROR);
        `,
        {}
    );

    assert.match(appended.shorterTitle, /Add slide deck link\./);
    assert.doesNotMatch(appended.shorterTitle, /Instructor brief/);
    assert.match(appended.distinctTitle, /<strong>Arrival checklist<\/strong>/);
    assert.match(appended.distinctTitle, /Confirm badge pickup\./);
    assert.equal(appended.emptyUpdate, '');
});

test('#33 capture destination helpers support direct setup, access requests, and inbox routing (#386)', () => {
    assert.equal(canCreateCaptureDatabase({ canCreate: true, canCreateDatabase: true }), true);
    assert.equal(canCreateCaptureDatabase({ canCreate: true, canCreateDatabase: false }), false);
    assert.equal(canCreateCaptureDatabase({ canCreate: false, canCreateDatabase: false }), false);
    assert.equal(canRequestCaptureAccess({ canCreate: true, canRequestAccess: true }), true);
    assert.equal(canRequestCaptureAccess({ canCreate: false, canRequestAccess: false }), false);

    assert.deepEqual(
        inboxNavigation({ pageId: 14, route: { view: 'database', id: 14 } }),
        { view: 'database', id: 14 }
    );
    assert.deepEqual(
        inboxNavigation({ pageId: 0, route: { view: 'databases' } }),
        { view: 'databases' }
    );
    assert.deepEqual(
        inboxNavigation({ pageId: 10, scope: 'comment', threadId: '42' }),
        { view: 'read', id: 10, options: { scope: 'comment', threadId: '42' } }
    );
});

check(
    83,
    'shortcut',
    "Command K opens search from the workspace.",
    {
        "key": "k",
        "metaKey": true
    },
    "search",
);

check(
    83,
    'shortcut',
    "Ctrl K opens search on a non-Mac keyboard.",
    {
        "key": "K",
        "ctrlKey": true
    },
    "search",
);

check(
    83,
    'shortcut',
    "Typing in the document leaves Ctrl K available to the link editor.",
    {
        "key": "k",
        "ctrlKey": true,
        "editable": true
    },
    null,
);

check(
    83,
    'shortcut',
    "Keyboard composition cannot trigger a workspace action.",
    {
        "key": "k",
        "metaKey": true,
        "isComposing": true
    },
    null,
);

check(
    83,
    'inboxCount',
    "The unread badge counts only unread updates on pages this user may read.",
    {
        "items": [
            {
                "pageId": 1,
                "read": false
            },
            {
                "pageId": 1,
                "read": true
            },
            {
                "pageId": 2,
                "read": false
            }
        ],
        "visible": [
            1
        ]
    },
    1,
);
