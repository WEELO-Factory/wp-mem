import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import * as boot from '../src/admin/boot.mjs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    canOpenDiscussionTarget,
    discussionItemKey,
    focusDiscussionItem,
    resolveDiscussionTarget,
} from '../src/admin/sharing.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/sharing');

test('#35 search and discussion use both comment type and restored privacy metadata', () => {
    const source = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));
    const results = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        function add_action() {}
        function add_filter() {}
        function get_comment_meta($id, $key, $single) {
            return $id === 2 && $key === '_wp_mem_private' && $single ? '1' : '';
        }
        require $argv[1];
        foreach (['comment', 'comment', 'wp_mem_note', 'wp_mem_editorial_note', 'editorial_note'] as $i => $type) {
            $comment = (object) ['comment_ID' => $i + 1, 'comment_type' => $type];
            $values[] = wp_mem_sharing_comment_is_private($comment);
        }
        echo json_encode($values);
    `, source]);
    assert.deepEqual(JSON.parse(results), [false, true, true, true, true]);
});

test('#35 canOpenDiscussionTarget rechecks permissions and fails closed on databases, revoked read, and non-editor notes', () => {
    const commentTarget = { scope: 'comment', threadId: '15' };
    const noteTarget = { scope: 'note', threadId: 'note_1' };

    // Revoked read / missing access always fails closed.
    assert.equal(canOpenDiscussionTarget(null, commentTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: false, comment: true, edit: true }, commentTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: false, edit: true }, noteTarget), false);

    // Databases never open Discuss.
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: true }, commentTarget, true), false);

    // Readable comment targets open for view-only readers, commenters, and editors.
    assert.equal(canOpenDiscussionTarget({ read: true, comment: false, edit: false }, commentTarget), true);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: false }, commentTarget), true);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: true }, commentTarget), true);

    // Private notes require edit permission; non-editors are denied.
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: false }, noteTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: false, edit: true }, noteTarget), true);

    // Unknown or missing targets are ignored.
    assert.equal(canOpenDiscussionTarget({ read: true, edit: true }, null), false);
    assert.equal(canOpenDiscussionTarget({ read: true, edit: true }, { scope: 'unknown', threadId: '1' }), false);
});

test('#35 resolveDiscussionTarget locates comments, nested replies, resolved notes, and safely flags deleted or inaccessible targets', () => {
    const data = {
        canEdit: true,
        comments: [
            {
                id: 10,
                replies: [
                    {
                        id: 15,
                        replies: [{ id: 19, replies: [] }],
                    },
                ],
            },
            { id: 22, replies: [] },
        ],
        notes: [
            { id: 'note_open', status: 'open', replies: [{ id: 'rep_1' }] },
            { id: 'note_done', status: 'resolved', replies: [] },
        ],
    };

    // Exact top-level comment match (plain ID and comment- prefix).
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: '22' }), {
        allowed: true,
        tab: 'comments',
        found: true,
        showResolved: false,
        targetKey: discussionItemKey('comment', 22),
        missing: false,
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: 'comment-10' }), {
        allowed: true,
        tab: 'comments',
        found: true,
        showResolved: false,
        targetKey: discussionItemKey('comment', 10),
        missing: false,
    });

    // Nested reply and deeply nested reply match exact reply node.
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: '15' }), {
        allowed: true,
        tab: 'comments',
        found: true,
        showResolved: false,
        targetKey: discussionItemKey('comment', 15),
        missing: false,
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: '19' }), {
        allowed: true,
        tab: 'comments',
        found: true,
        showResolved: false,
        targetKey: discussionItemKey('comment', 19),
        missing: false,
    });

    // Deleted / missing comment flags missing safely without throwing.
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: '999' }), {
        allowed: true,
        tab: 'comments',
        found: false,
        showResolved: false,
        targetKey: null,
        missing: true,
    });

    // Editor note target finds resolved notes and note replies.
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'note', threadId: 'note_done' }), {
        allowed: true,
        tab: 'notes',
        found: true,
        showResolved: true,
        targetKey: discussionItemKey('note', 'note_done'),
        missing: false,
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'note', threadId: 'rep_1' }), {
        allowed: true,
        tab: 'notes',
        found: true,
        showResolved: false,
        targetKey: discussionItemKey('note', 'rep_1'),
        missing: false,
    });

    // Non-editor note target is denied without leaking missing status or notes tab.
    assert.deepEqual(
        resolveDiscussionTarget({ ...data, canEdit: false, notes: [] }, { scope: 'note', threadId: 'note_open' }),
        {
            allowed: false,
            tab: 'comments',
            found: false,
            showResolved: false,
            targetKey: null,
            missing: false,
        },
    );
});

test('#35 focusDiscussionItem scopes lookup to Discuss container, scrolls into view, and sets accessible focus', () => {
    const calls = [];
    const makeNode = (key) => {
        const attrs = new Map([['data-wm-discussion-item', key]]);
        return {
            getAttribute: (name) => attrs.get(name) ?? null,
            hasAttribute: (name) => attrs.has(name),
            setAttribute: (name, value) => attrs.set(name, String(value)),
            scrollIntoView(options) {
                calls.push(['scroll', key, options]);
            },
            focus(options) {
                calls.push(['focus', key, options]);
            },
        };
    };

    const targetNode = makeNode('comment:15');
    const otherNode = makeNode('comment:10');
    const container = {
        querySelectorAll(selector) {
            assert.equal(selector, '[data-wm-discussion-item]');
            return [otherNode, targetNode];
        },
    };

    assert.equal(focusDiscussionItem(container, 'comment:15'), true);
    assert.equal(targetNode.getAttribute('tabindex'), '-1');
    assert.deepEqual(calls, [
        ['scroll', 'comment:15', { block: 'center', inline: 'nearest' }],
        ['focus', 'comment:15', { preventScroll: true }],
    ]);

    // Missing target or missing container safely returns false without throwing.
    assert.equal(focusDiscussionItem(container, 'comment:999'), false);
    assert.equal(focusDiscussionItem(null, 'comment:15'), false);
    assert.equal(focusDiscussionItem(container, ''), false);
});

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
    assert.equal(location.hash, '#/database/17/board-view');
    assert.deepEqual(seen.at(-1), { view: 'database', id: 17, savedView: 'board-view' });
});

test('#67 canOpenDiscussionTarget enforces read access for comments and separate edit access for private notes', () => {
    assert.equal(
        typeof canOpenDiscussionTarget,
        'function',
        'Expected canOpenDiscussionTarget export in src/admin/sharing.mjs'
    );
    const commentTarget = { scope: 'comment', threadId: '12' };
    const noteTarget = { scope: 'note', threadId: 'note_1' };

    assert.equal(canOpenDiscussionTarget({ read: false, comment: true, edit: true }, commentTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: false, comment: true, edit: true }, noteTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: false, edit: false }, commentTarget), true);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: false, edit: false }, noteTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: false }, commentTarget), true);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: false }, noteTarget), false);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: true }, commentTarget), true);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: true }, noteTarget), true);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: true }, commentTarget, true), false);
    assert.equal(canOpenDiscussionTarget({ read: true, comment: true, edit: true }, null), false);
});

test('#67 resolveDiscussionTarget selects tab, expands resolved notes, matches replies and ignores deleted targets', () => {
    assert.equal(
        typeof resolveDiscussionTarget,
        'function',
        'Expected resolveDiscussionTarget export in src/admin/sharing.mjs'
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

    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: '2' }), {
        tab: 'comments',
        showResolved: false,
        found: true,
        allowed: true,
        missing: false,
        targetKey: 'comment:2',
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: 'comment-5' }), {
        tab: 'comments',
        showResolved: false,
        found: true,
        allowed: true,
        missing: false,
        targetKey: 'comment:5',
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'note', threadId: 'note_open' }), {
        tab: 'notes',
        showResolved: false,
        found: true,
        allowed: true,
        missing: false,
        targetKey: 'note:note_open',
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'note', threadId: 'note_done' }), {
        tab: 'notes',
        showResolved: true,
        found: true,
        allowed: true,
        missing: false,
        targetKey: 'note:note_done',
    });
    assert.deepEqual(resolveDiscussionTarget(data, { scope: 'comment', threadId: '999' }), {
        tab: 'comments',
        showResolved: false,
        found: false,
        allowed: true,
        missing: true,
        targetKey: null,
    });
    assert.deepEqual(
        resolveDiscussionTarget({ canEdit: false, comments: data.comments, notes: [] }, { scope: 'note', threadId: 'note_open' }),
        {
            tab: 'comments',
            showResolved: false,
            found: false,
            allowed: false,
            missing: false,
            targetKey: null,
        }
    );
});

test('#67 focusDiscussionItem scrolls and focuses only the matching scoped thread inside Discuss', () => {
    assert.equal(
        typeof focusDiscussionItem,
        'function',
        'Expected focusDiscussionItem export in src/admin/sharing.mjs'
    );
    const makeEl = (scope, threadId) => {
        const calls = [];
        return {
            getAttribute(name) {
                return name === 'data-wm-discussion-item' ? discussionItemKey(scope, threadId) : null;
            },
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
            assert.equal(selector, '[data-wm-discussion-item]');
            return [first, second, note];
        },
    };

    const focused = focusDiscussionItem(container, 'comment:2');
    assert.equal(focused, true);
    assert.deepEqual(first.calls, []);
    assert.deepEqual(note.calls, []);
    assert.deepEqual(second.calls, [
        ['scrollIntoView', { block: 'center', inline: 'nearest' }],
        ['focus', { preventScroll: true }],
    ]);

    assert.equal(focusDiscussionItem(container, 'comment:404'), false);
    assert.equal(focusDiscussionItem(null, 'comment:2'), false);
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

// #62 – Extend editor presence with live participants and cursors

check(
    62,
    'buildPresencePayload',
    'Opening Edit together from reading view reports editing mode with the active block and selection.',
    {
        routeView: 'read',
        dialog: 'live',
        sessionId: 'wm_2_sess',
        cursor: {
            blockId: 'blk-1',
            blockLabel: 'Block 1',
            selection: { start: 0, end: 13 },
        },
    },
    {
        session_id: 'wm_2_sess',
        mode: 'editing',
        block_id: 'blk-1',
        block_label: 'Block 1',
        selection: { start: 0, end: 13 },
    },
);

check(
    62,
    'buildPresencePayload',
    'Reading a page without Edit together keeps viewing mode and strips stale block cursors.',
    {
        routeView: 'read',
        dialog: 'presence',
        sessionId: 'wm_1_sess',
        cursor: {
            blockId: 'blk-2',
            blockLabel: 'Block 2',
            selection: { start: 2, end: 6 },
        },
    },
    {
        session_id: 'wm_1_sess',
        mode: 'viewing',
        block_id: '',
        block_label: '',
        selection: null,
    },
);

check(
    62,
    'buildPresencePayload',
    'Embedded editor view reports editing mode and normalizes reversed selection bounds.',
    {
        routeView: 'edit',
        dialog: null,
        sessionId: 'wm_2_edit',
        cursor: {
            blockId: 'blk-3',
            blockLabel: 'Block 3 · Paragraph',
            selection: { start: 14, end: 4 },
        },
    },
    {
        session_id: 'wm_2_edit',
        mode: 'editing',
        block_id: 'blk-3',
        block_label: 'Block 3 · Paragraph',
        selection: { start: 4, end: 14 },
    },
);

check(
    62,
    'activePresenceRoster',
    'Active presence roster retains viewing readers and editing cursors while expiring idle peers via controlled time.',
    {
        participants: [
            {
                sessionId: 'sess-admin',
                userId: 1,
                name: 'admin',
                mode: 'viewing',
                blockId: 'stale-blk',
                blockLabel: 'Block 9',
                selection: { start: 1, end: 3 },
                lastSeen: 1000,
            },
            {
                sessionId: 'sess-editor',
                userId: 2,
                name: 'editor',
                mode: 'editing',
                blockId: 'blk-2',
                blockLabel: 'Block 2',
                selection: { start: 5, end: 5 },
                lastSeen: 995,
            },
            {
                sessionId: 'sess-idle',
                userId: 3,
                name: 'stale-editor',
                mode: 'editing',
                blockId: 'blk-1',
                blockLabel: 'Block 1',
                selection: null,
                lastSeen: 960,
            },
        ],
        serverTime: 1000,
        receivedAtMs: 50000,
        nowMs: 55000,
        ttlSeconds: 30,
    },
    [
        {
            sessionId: 'sess-admin',
            userId: 1,
            name: 'admin',
            mode: 'viewing',
            blockId: '',
            blockLabel: '',
            selection: null,
            lastSeen: 1000,
        },
        {
            sessionId: 'sess-editor',
            userId: 2,
            name: 'editor',
            mode: 'editing',
            blockId: 'blk-2',
            blockLabel: 'Block 2',
            selection: { start: 5, end: 5 },
            lastSeen: 995,
        },
    ],
);

check(
    62,
    'activePresenceRoster',
    'Active presence roster expires stale cached peers when disconnected past the presence TTL.',
    {
        participants: [
            {
                sessionId: 'sess-editor',
                userId: 2,
                name: 'editor',
                mode: 'editing',
                blockId: 'blk-1',
                blockLabel: 'Block 1',
                selection: null,
                lastSeen: 1000,
            },
        ],
        serverTime: 1000,
        receivedAtMs: 50000,
        nowMs: 81000,
        ttlSeconds: 30,
    },
    [],
);

check(
    62,
    'activePresenceRoster',
    'A response delayed beyond the presence window cannot revive expired collaborators.',
    {
        participants: [{ sessionId: 'stale', mode: 'editing', lastSeen: 1000 }],
        serverTime: 1000,
        requestedAtMs: 50000,
        receivedAtMs: 85000,
        nowMs: 85001,
    },
    [],
);

check(
    62,
    'formatPresenceParticipant',
    'Formatting an active Edit together writer includes editing mode and block label.',
    {
        name: 'editor',
        mode: 'editing',
        blockLabel: 'Block 2',
    },
    'editor · editing · Block 2',
);

check(
    62,
    'formatPresenceParticipant',
    'Formatting a viewing reader never displays a stale block label.',
    {
        name: 'admin',
        mode: 'viewing',
        blockLabel: 'Block 1',
    },
    'admin · viewing',
);
