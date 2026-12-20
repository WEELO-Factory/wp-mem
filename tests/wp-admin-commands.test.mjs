import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import * as commands from '../src/admin/commands.mjs';
import { casesFor } from './support/unit.mjs';

const { buildHelpTopics, canSaveCapture, filterCommands } = commands;
const check = casesFor('admin/commands');

test('#67 inboxTarget builds read-route discussion targets only for valid scope and threadId', () => {
    assert.equal(typeof commands.inboxTarget, 'function', 'Expected inboxTarget export in src/admin/commands.mjs');
    assert.deepEqual(commands.inboxTarget({ pageId: 10, scope: 'comment', threadId: '42' }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(commands.inboxTarget({ pageId: 10, scope: 'comment', threadId: 42 }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(commands.inboxTarget({ pageId: 10, scope: 'note', threadId: 'note_abc123' }), {
        scope: 'note',
        threadId: 'note_abc123',
    });
    assert.equal(commands.inboxTarget({ pageId: 10 }), null);
    assert.equal(commands.inboxTarget({ pageId: 10, scope: 'comment', threadId: '' }), null);
    assert.equal(commands.inboxTarget({ pageId: 10, scope: 'invite', threadId: 'inv_1' }), null);
    assert.equal(commands.inboxTarget(null), null);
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
