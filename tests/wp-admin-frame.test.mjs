import assert from 'node:assert/strict';
import { test } from 'node:test';
import { accountIdentity, creationActions, databaseAction, frameState, isWorkspaceEmpty, itemIconName, nextWorkspaceRoute } from '../src/admin/frame.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/frame');

test('#42 refresh database counts on directory visits without refetching on every route (#688)', () => {
    const directory = { view: 'databases', id: 0 };
    const first = nextWorkspaceRoute({}, directory);
    assert.equal(first.directoryRevision, 0, 'Initial deep links already load the directory with the sidebar');
    const table = nextWorkspaceRoute(first, { view: 'database', id: 42 });
    assert.equal(table.directoryRevision, first.directoryRevision);
    const back = nextWorkspaceRoute(table, directory);
    assert.equal(back.directoryRevision, 1);
    assert.equal(back.generation, 3);
    assert.equal(nextWorkspaceRoute(back, directory).directoryRevision, 2);
});

test('#29 sidebar items use the wp-admin menu icons for built-in types and core icons for database items', () => {
    assert.equal(itemIconName('page'), 'admin-page');
    assert.equal(itemIconName('post'), 'admin-post');
    assert.equal(itemIconName('wp_mem_db'), 'database');
    assert.equal(itemIconName('wp_mem_record'), 'editor-table');
    assert.equal(itemIconName(), 'admin-page');
    assert.equal(itemIconName('unknown'), 'admin-page');
});

test('#438 the account menu identifies the signed-in user without empty separators or handles', () => {
    assert.equal(accountIdentity('Alex Rivera', 'alexR'), 'Alex Rivera - @alexR');
    assert.equal(accountIdentity('Alex Rivera', ''), 'Alex Rivera');
    assert.equal(accountIdentity('', 'alexR'), '@alexR');
    assert.equal(accountIdentity(), 'Account');
});

test('#615 Quick capture follows page access independently of the Create section (#29)', () => {
    assert.deepEqual(creationActions({}), []);
    assert.deepEqual(creationActions({ canCreatePost: true }), ['new-post']);
    assert.deepEqual(creationActions({}, true), ['new-database']);
    assert.deepEqual(creationActions({ canCreate: true }), ['new']);
    assert.deepEqual(creationActions({ canCreate: true, canCreatePost: true }, true), [
        'new', 'new-post', 'new-database',
    ]);
    assert.equal(frameState({ canCreatePost: true }).showNew, false);
    assert.equal(frameState({ canCreate: true }).showNew, true);
});

test('#30 an empty workspace requires both permission-filtered lists to have loaded successfully', () => {
    const tree = { pages: [] };
    const directory = { databases: [] };
    assert.equal(isWorkspaceEmpty(undefined, directory), false);
    assert.equal(isWorkspaceEmpty(tree, undefined), false);
    assert.equal(isWorkspaceEmpty({ pages: [{ id: 7 }] }, directory), false);
    assert.equal(isWorkspaceEmpty(tree, { databases: [{ id: 8 }] }), false);
    assert.equal(isWorkspaceEmpty(tree, directory), true);
});

check(
    80,
    'frameState',
    "Opening Inbox marks only Inbox active and keeps the WordPress switch available.",
    {
        "active": "inbox",
        "canCreate": true,
        "unread": 3
    },
    {
        "active": "inbox",
        "showNew": true,
        "unread": 3,
        "showAdmin": true
    },
);

check(
    80,
    'frameState',
    "Readers without creation rights see Home but no New page action.",
    {
        "active": "home",
        "canCreate": false,
        "unread": 0
    },
    {
        "active": "home",
        "showNew": false,
        "unread": 0,
        "showAdmin": true
    },
);

check(
    80,
    'frameState',
    "An unknown destination falls back to Home and an invalid unread count is clamped to zero.",
    {
        "active": "bogus",
        "canCreate": true,
        "unread": -1
    },
    {
        "active": "home",
        "showNew": true,
        "unread": 0,
        "showAdmin": true
    },
);

test('#68 database suggestions require a loaded, permission-filtered directory (#484, #485)', () => {
    assert.equal(databaseAction(undefined), null);
    assert.equal(databaseAction({ canCreate: true }), null);
    assert.equal(databaseAction({ databases: [], canCreate: false }), 'access');
    assert.equal(databaseAction({ databases: [], canCreate: true }), 'create');
    assert.equal(databaseAction({ databases: [{ id: 8 }], canCreate: true }), 'browse');
});
