import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as boot from '../src/admin/boot.mjs';
import * as sharing from '../src/admin/sharing.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/sharing');

test('#67 read route carries ephemeral route.discussion while preserving database savedView', async () => {
    assert.equal(
        typeof boot.normalizeDiscussionTarget,
        'function',
        'Expected normalizeDiscussionTarget export in src/admin/boot.mjs'
    );
    assert.deepEqual(boot.normalizeDiscussionTarget({ scope: 'comment', threadId: '42' }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(boot.normalizeDiscussionTarget({ scope: 'comment', threadId: 'comment-42' }), {
        scope: 'comment',
        threadId: '42',
    });
    assert.deepEqual(boot.normalizeDiscussionTarget({ scope: 'note', threadId: 'note_abc123' }), {
        scope: 'note',
        threadId: 'note_abc123',
    });
    assert.equal(boot.normalizeDiscussionTarget({ scope: 'bogus', threadId: '42' }), null);
    assert.equal(boot.normalizeDiscussionTarget({ scope: 'comment', threadId: '0' }), null);
    assert.equal(boot.normalizeDiscussionTarget({ scope: 'note', threadId: '../bad' }), null);
    assert.equal(boot.normalizeDiscussionTarget(null), null);

    // Lightweight window/document stub for createWorkspace router checks.
    const listeners = new Map();
    const location = {
        origin: 'https://demo.invalid',
        href: 'https://demo.invalid/notes/#/inbox',
        hash: '#/inbox',
    };
    const updateUrl = (url) => {
        const next = new URL(url, location.href);
        location.href = next.href;
        location.hash = next.hash;
    };
    const win = {
        location,
        history: {
            pushState: (_s, _t, url) => updateUrl(url),
            replaceState: (_s, _t, url) => updateUrl(url),
        },
        addEventListener: (type, fn) => {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
    };
    const root = { ownerDocument: { defaultView: win } };
    const app = boot.createWorkspace(root, { workspaceUrl: 'https://demo.invalid/notes/' }, async () => ({}));
    const seen = [];
    for (const view of ['home', 'inbox', 'read', 'database']) {
        app.register(view, (next) => {
            seen.push(next);
        });
    }
    await app.start();

    await app.go('read', 14, { scope: 'comment', threadId: 'comment-99' });
    assert.equal(location.hash, '#/read/14');
    assert.deepEqual(seen.at(-1), {
        view: 'read',
        id: 14,
        discussion: { scope: 'comment', threadId: '99' },
    });

    // Browser history popstate/reload drops ephemeral route.discussion.
    for (const fn of listeners.get('popstate') || []) fn();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(seen.at(-1), { view: 'read', id: 14 });
    assert.equal('discussion' in seen.at(-1), false);

    // Private note target on read route works, while invalid target is ignored.
    await app.go('read', 14, { scope: 'note', threadId: 'note_xyz789' });
    assert.deepEqual(seen.at(-1), {
        view: 'read',
        id: 14,
        discussion: { scope: 'note', threadId: 'note_xyz789' },
    });
    await app.go('read', 14, { scope: 'invalid', threadId: '1' });
    assert.deepEqual(seen.at(-1), { view: 'read', id: 14 });

    // Existing database savedView behavior stays intact.
    await app.go('database', 17, 'board-view');
    assert.equal(location.hash, '#/database/17');
    assert.deepEqual(seen.at(-1), { view: 'database', id: 17, savedView: 'board-view' });
});

test('#67 canOpenDiscussionTarget enforces read access for comments and separate edit access for private notes', () => {
    assert.equal(
        typeof sharing.canOpenDiscussionTarget,
        'function',
        'Expected canOpenDiscussionTarget export in src/admin/sharing.mjs'
    );
    const commentTarget = { scope: 'comment', threadId: '12' };
    const noteTarget = { scope: 'note', threadId: 'note_1' };

    assert.equal(sharing.canOpenDiscussionTarget({ read: false, comment: true, edit: true }, commentTarget), false);
    assert.equal(sharing.canOpenDiscussionTarget({ read: false, comment: true, edit: true }, noteTarget), false);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: false, edit: false }, commentTarget), true);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: false, edit: false }, noteTarget), false);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: true, edit: false }, commentTarget), true);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: true, edit: false }, noteTarget), false);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: true, edit: true }, commentTarget), true);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: true, edit: true }, noteTarget), true);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: true, edit: true }, commentTarget, true), false);
    assert.equal(sharing.canOpenDiscussionTarget({ read: true, comment: true, edit: true }, null), false);
});

test('#67 resolveDiscussionFocusPlan selects tab, expands resolved notes, matches replies and ignores deleted targets', () => {
    assert.equal(
        typeof sharing.resolveDiscussionFocusPlan,
        'function',
        'Expected resolveDiscussionFocusPlan export in src/admin/sharing.mjs'
    );
    const data = {
        canEdit: true,
        comments: [
            { id: 1, replies: [] },
            { id: 2, replies: [{ id: 5, replies: [] }] },
        ],
        notes: [
            { id: 'note_open', status: 'open', replies: [] },
            { id: 'note_done', status: 'resolved', replies: [{ id: 'rep_9' }] },
        ],
    };

    assert.deepEqual(sharing.resolveDiscussionFocusPlan(data, { scope: 'comment', threadId: '2' }), {
        tab: 'comments',
        showResolved: false,
        found: true,
        scope: 'comment',
        threadId: '2',
    });
    assert.deepEqual(sharing.resolveDiscussionFocusPlan(data, { scope: 'comment', threadId: 'comment-5' }), {
        tab: 'comments',
        showResolved: false,
        found: true,
        scope: 'comment',
        threadId: '5',
    });
    assert.deepEqual(sharing.resolveDiscussionFocusPlan(data, { scope: 'note', threadId: 'note_open' }), {
        tab: 'notes',
        showResolved: false,
        found: true,
        scope: 'note',
        threadId: 'note_open',
    });
    assert.deepEqual(sharing.resolveDiscussionFocusPlan(data, { scope: 'note', threadId: 'note_done' }), {
        tab: 'notes',
        showResolved: true,
        found: true,
        scope: 'note',
        threadId: 'note_done',
    });
    assert.deepEqual(sharing.resolveDiscussionFocusPlan(data, { scope: 'comment', threadId: '999' }), {
        tab: 'comments',
        showResolved: false,
        found: false,
        scope: null,
        threadId: null,
    });
    assert.deepEqual(
        sharing.resolveDiscussionFocusPlan({ canEdit: false, comments: data.comments, notes: [] }, { scope: 'note', threadId: 'note_open' }),
        {
            tab: 'comments',
            showResolved: false,
            found: false,
            scope: null,
            threadId: null,
        }
    );
});

test('#67 focusDiscussionElement scrolls and focuses only the matching scoped thread inside Discuss', () => {
    assert.equal(
        typeof sharing.focusDiscussionElement,
        'function',
        'Expected focusDiscussionElement export in src/admin/sharing.mjs'
    );
    const makeEl = (scope, threadId) => {
        const calls = [];
        return {
            dataset: { wmDiscussionScope: scope, wmThreadId: threadId },
            calls,
            scrollIntoView(opts) {
                calls.push(['scrollIntoView', opts]);
            },
            focus(opts) {
                calls.push(['focus', opts]);
            },
        };
    };
    const first = makeEl('comment', '1');
    const second = makeEl('comment', '2');
    const note = makeEl('note', '2');
    const container = {
        querySelectorAll(selector) {
            assert.equal(selector, '[data-wm-discussion-scope][data-wm-thread-id]');
            return [first, second, note];
        },
    };

    const focused = sharing.focusDiscussionElement(container, 'comment', '2');
    assert.equal(focused, second);
    assert.deepEqual(first.calls, []);
    assert.deepEqual(note.calls, []);
    assert.deepEqual(second.calls, [
        ['scrollIntoView', { block: 'center' }],
        ['focus', { preventScroll: true }],
    ]);

    assert.equal(sharing.focusDiscussionElement(container, 'comment', '404'), null);
    assert.equal(sharing.focusDiscussionElement(null, 'comment', '2'), null);
});

check(
    86,
    'pageControls',
    "A commenter may reply but cannot edit, share or join an editor session.",
    {
        "read": true,
        "comment": true,
        "edit": false,
        "share": false
    },
    {
        "discuss": true,
        "edit": false,
        "share": false,
        "presence": false
    },
);

check(
    86,
    'pageControls',
    "A loss of read access removes stale controls immediately.",
    {
        "read": false,
        "comment": true,
        "edit": true,
        "share": true
    },
    {
        "discuss": false,
        "edit": false,
        "share": false,
        "presence": false
    },
);

check(
    86,
    'pageControls',
    "An authorized owner sees discussion, edit, sharing and live presence controls.",
    {
        "read": true,
        "comment": true,
        "edit": true,
        "share": true
    },
    {
        "discuss": true,
        "edit": true,
        "share": true,
        "presence": true
    },
);

check(
    86,
    'acceptRevision',
    "A stale server revision cannot silently replace a locally edited draft.",
    {
        "draftDirty": true,
        "localRevision": 8,
        "remoteRevision": 7
    },
    false,
);
