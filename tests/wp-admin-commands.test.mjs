import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildHelpTopics, canSaveCapture, filterCommands } from '../src/admin/commands.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/commands');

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
