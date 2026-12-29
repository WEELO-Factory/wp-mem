import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import * as boot from '../src/admin/boot.mjs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    canOpenDiscussionTarget,
    commentAvailability,
    discussionItemKey,
    extractMentionQuery,
    focusDiscussionItem,
    resolveDiscussionTarget,
} from '../src/admin/sharing.mjs';
import {
    chooseLiveEditingMode,
    formatLiveBlockHelp,
    formatLiveBlockLabel,
    reconcileText,
} from '../src/admin/sharing-live.mjs';
import { applyFormattedTextUpdate } from '../src/collaboration/61.mjs';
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
        foreach (['comment', 'comment', 'wp_mem_note', 'wp_mem_editorial_note', 'editorial_note', 'note', 'reaction'] as $i => $type) {
            $comment = (object) ['comment_ID' => $i + 1, 'comment_type' => $type];
            $values[] = wp_mem_sharing_comment_is_private($comment);
        }
        echo json_encode($values);
    `, source]);
    assert.deepEqual(JSON.parse(results), [false, true, true, true, true, true, true]);
});

test('#63 commentAvailability keeps draft empty-state actions and read-only explanations aligned with permissions (#378)', () => {
    const closedReader = commentAvailability({ postStatus: 'draft', commentsOpen: false, canComment: false });
    assert.equal(closedReader.reason, 'Comments are turned off on this draft. You have read access. Ask an editor to enable comments.');
    assert.equal(closedReader.canPost || closedReader.canEnableComments || closedReader.canSwitchToNotes, false);
    assert.deepEqual(
        commentAvailability({ commentsOpen: false, canComment: true, canEdit: true, postStatus: 'draft', hasComments: false }),
        {
            state: 'closed_can_enable',
            canPost: false,
            canEnableComments: true,
            canSwitchToNotes: true,
            reason: 'Comments are turned off on this draft. Enable comments to start a discussion, or use Private notes for editor-only feedback.',
        }
    );
    assert.deepEqual(
        commentAvailability({ commentsOpen: false, canComment: true, canEdit: false, postStatus: 'draft', hasComments: false }),
        {
            state: 'closed_readonly',
            canPost: false,
            canEnableComments: false,
            canSwitchToNotes: false,
            reason: 'Comments are turned off on this draft. Ask an editor to enable comments before posting.',
        }
    );
    assert.deepEqual(
        commentAvailability({ commentsOpen: true, canComment: false, canEdit: false, postStatus: 'private', hasComments: true }),
        {
            state: 'view_only',
            canPost: false,
            canEnableComments: false,
            canSwitchToNotes: false,
            reason: 'Your current access lets you read comments, but not post new ones.',
        }
    );
    assert.deepEqual(
        commentAvailability({ commentsOpen: true, canComment: true, canEdit: false, postStatus: 'draft', hasComments: false }),
        {
            state: 'open',
            canPost: true,
            canEnableComments: false,
            canSwitchToNotes: false,
            reason: '',
        }
    );
});

test('#66 extractMentionQuery preserves supported spaced relative date queries and closes on unrelated spaces', () => {
    assert.deepEqual(extractMentionQuery('Due @next week', 14), { start: 4, end: 14, query: 'next week' });
    assert.deepEqual(extractMentionQuery('Due @next ', 10), { start: 4, end: 10, query: 'next ' });
    assert.deepEqual(extractMentionQuery('Due @in 3 days', 14), { start: 4, end: 14, query: 'in 3 days' });
    assert.equal(extractMentionQuery('Ask @editor to review', 21), null);
});

test('#65 core Notes marker extractor captures block references, inline quotes and nested marks', () => {
    const source = fileURLToPath(new URL('../includes/features/65.php', import.meta.url));
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        function absint($value) {
            return abs((int) $value);
        }
        function wp_strip_all_tags($text, $remove_breaks = false) {
            return strip_tags((string) $text);
        }
        function parse_blocks($content) {
            return [
                [
                    'blockName' => 'core/paragraph',
                    'attrs' => ['metadata' => ['noteId' => [11, 12]]],
                    'innerHTML' => '<p>Confirm <mark class="wp-note" data-id="11">deadline</mark> and <mark data-id="12" class="wp-note">budget</mark> today.</p>',
                    'innerBlocks' => [],
                ],
                [
                    'blockName' => 'core/paragraph',
                    'attrs' => ['metadata' => ['noteId' => 13]],
                    'innerHTML' => '<p>Block without inline mark after resolve.</p>',
                    'innerBlocks' => [],
                ],
            ];
        }
        require $argv[1];
        echo json_encode(wp_mem_core_notes_extract_markers('fixture'));
    `, source]);
    const parsed = JSON.parse(result);
    assert.equal(parsed['11'].quote, 'deadline');
    assert.equal(parsed['11'].prefix, 'Confirm ');
    assert.equal(parsed['11'].hasCoreMarker, true);
    assert.equal(parsed['11'].blockPath, '0');
    assert.equal(parsed['12'].quote, 'budget');
    assert.equal(parsed['12'].hasCoreMarker, true);
    assert.equal(parsed['13'].hasCoreMarker, false);
    assert.equal(parsed['13'].blockPath, '1');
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
        'Non-editor note target is denied without leaking missing status or notes tab.'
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

    for (const fn of listeners.get('popstate') || []) fn();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(seen.at(-1), { view: 'read', id: 14 }, 'Browser history popstate/reload drops ephemeral route.discussion.');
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

test('#59 PHP effective rights and comment-link enforcement align with discussion status and guard disclosure', () => {
    const permissionsPhp = fileURLToPath(new URL('../includes/permissions.php', import.meta.url));
    const resharingPhp = fileURLToPath(new URL('../includes/resharing.php', import.meta.url));
    const sharingPhp = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));

    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', __DIR__ . '/');
            define('DAY_IN_SECONDS', 86400);
            define('WP_MEM_DOCUMENT_TYPES', array('page', 'post', 'wp_mem_record'));
            class WP_Post {
                public int $ID; public string $post_type = 'page'; public string $post_status = 'private';
                public int $post_author = 1; public string $post_title = 'Fresh Page'; public string $post_content = '';
                public string $post_password = ''; public string $post_modified_gmt = '2026-12-21 00:00:00';
                public string $comment_status = 'closed';
                public function __construct(array $p) { foreach ($p as $k => $v) $this->$k = $v; }
            }
            class WP_User {
                public int $ID; public string $display_name; public string $user_email; public string $user_nicename;
                public function __construct(int $id, string $n, string $e) { $this->ID=$id; $this->display_name=$n; $this->user_email=$e; $this->user_nicename=strtolower($n); }
            }
            class WP_Error {
                public string $code; public string $message; public array $data;
                public function __construct(string $c, string $m='', $d=array()) { $this->code=$c; $this->message=$m; $this->data=is_array($d)?$d:array(); }
                public function get_error_code(): string { return $this->code; }
                public function get_error_message(): string { return $this->message; }
                public function get_error_data() { return $this->data; }
            }
            function is_wp_error($t): bool { return $t instanceof WP_Error; }
            function absint($v): int { return abs((int)$v); }
            function __(string $t): string { return $t; }
            function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
            function sanitize_key(string $s): string { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower($s)); }
            function sanitize_email(string $s): string { return trim($s); }
            function is_email(string $s): bool { return (bool)filter_var($s, FILTER_VALIDATE_EMAIL); }
            function add_action() {}
            function add_filter() {}
            function wp_salt(): string { return 'unit-salt'; }
            $GLOBALS['__posts'] = array(
                101 => new WP_Post(array('ID' => 101, 'comment_status' => 'closed')),
                102 => new WP_Post(array('ID' => 102, 'comment_status' => 'open')),
                201 => new WP_Post(array('ID' => 201, 'post_type' => 'wp_mem_db', 'comment_status' => 'closed')),
            );
            $GLOBALS['__users'] = array(
                1 => new WP_User(1, 'Owner', 'owner@example.test'),
                2 => new WP_User(2, 'Editor', 'editor@example.test'),
                3 => new WP_User(3, 'Reader', 'reader@example.test'),
                4 => new WP_User(4, 'Outsider', 'outsider@example.test'),
            );
            $GLOBALS['__meta'] = array();
            $GLOBALS['__current_user'] = 1;
            function get_post($id) { return $GLOBALS['__posts'][(int)$id] ?? null; }
            function get_userdata($id) { return $GLOBALS['__users'][(int)$id] ?? false; }
            function get_user_by($f, $v) { foreach ($GLOBALS['__users'] as $u) if ($f==='email' && strtolower($u->user_email)===strtolower($v)) return $u; return false; }
            function get_users() { return array_values($GLOBALS['__users']); }
            function get_current_user_id(): int { return (int)$GLOBALS['__current_user']; }
            function comments_open($id): bool { return ($GLOBALS['__posts'][(int)$id]->comment_status ?? 'closed') === 'open'; }
            function post_password_required($p): bool { return false; }
            function get_post_meta($id, $k, $s=false) { return $GLOBALS['__meta'][(int)$id][$k] ?? ''; }
            function update_post_meta($id, $k, $v) { $GLOBALS['__meta'][(int)$id][$k] = $v; return true; }
            function wp_update_post(array $args, $wp_error = false) {
                $id = (int)($args['ID'] ?? 0);
                if (!isset($GLOBALS['__posts'][$id])) return new WP_Error('missing', 'Missing');
                if (isset($args['comment_status'])) $GLOBALS['__posts'][$id]->comment_status = $args['comment_status'];
                return $id;
            }
            function user_can($uid, $cap, $oid=0): bool {
                if ($cap === 'manage_options') return $uid === 1;
                if ($cap === 'edit_post' || $cap === 'read_post') return in_array($uid, array(1, 2), true);
                return isset($GLOBALS['__users'][$uid]);
            }
            require $argv[1];
            require $argv[2];
            require $argv[3];

            $err = static fn($v) => true === $v ? array('ok' => true) : array('code' => $v->get_error_code(), 'status' => $v->get_error_data()['status'] ?? 0, 'data' => $v->get_error_data());

            // Seed comment link-sourced grant for reader on closed page 101 and open page 102.
            wp_mem_sharing_save_grants(101, array(
                array('id' => 'grt_c1', 'page_id' => 101, 'user_id' => 3, 'email' => 'reader@example.test', 'level' => 'comment', 'source' => 'link', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0),
            ));
            wp_mem_sharing_save_grants(102, array(
                array('id' => 'grt_c2', 'page_id' => 102, 'user_id' => 3, 'email' => 'reader@example.test', 'level' => 'comment', 'source' => 'link', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0),
            ));

            // Delegate user 2 capped at comment on closed page 101.
            wp_mem_resharing_update_policy(101, 1, array(
                'mode' => 'delegates',
                'delegates' => array(array('userId' => 2, 'maxLevel' => 'comment')),
            ));

            $closedReaderMatrix = wp_mem_sharing_access_matrix(101, 3);
            $openReaderMatrix   = wp_mem_sharing_access_matrix(102, 3);
            $closedOwnerMatrix  = wp_mem_sharing_access_matrix(101, 1);
            $closedOwnerAllowed = wp_mem_resharing_allowed_grant_levels(101, 1);
            $closedDelAllowed   = wp_mem_resharing_allowed_grant_levels(101, 2);
            $openOwnerAllowed   = wp_mem_resharing_allowed_grant_levels(102, 1);
            $dbOwnerAllowed     = wp_mem_resharing_allowed_grant_levels(201, 1);

            $ownerBlocked       = $err(wp_mem_sharing_enforce_comment_setting(101, 'comment', 1, false));
            $delegateBlocked    = $err(wp_mem_sharing_enforce_comment_setting(101, 'comment', 2, false));
            $delegateEnableDeny = $err(wp_mem_sharing_enforce_comment_setting(101, 'comment', 2, true));
            $stillClosedAfterDel = comments_open(101);
            $dbCommentBlocked   = $err(wp_mem_sharing_enforce_comment_setting(201, 'comment', 1, false));

            // Pure context evaluator agrees when commentsOpen is false vs true.
            $ctxClosed = wp_mem_permissions_evaluate_context(array(
                'userId' => 3, 'postType' => 'page', 'postStatus' => 'private',
                'coreEdit' => false, 'coreRead' => false, 'commentsOpen' => false, 'grantLevel' => 'comment',
            ));
            $ctxOpen = wp_mem_permissions_evaluate_context(array(
                'userId' => 3, 'postType' => 'page', 'postStatus' => 'private',
                'coreEdit' => false, 'coreRead' => false, 'commentsOpen' => true, 'grantLevel' => 'comment',
            ));

            // Owner explicitly enables comments -> succeeds and reader immediately gets effective comment rights.
            $ownerEnabled = $err(wp_mem_sharing_enforce_comment_setting(101, 'comment', 1, true));
            $afterEnableOpen = comments_open(101);
            $afterEnableMatrix = wp_mem_sharing_access_matrix(101, 3);

            echo json_encode(compact(
                'closedReaderMatrix', 'openReaderMatrix', 'closedOwnerMatrix',
                'closedOwnerAllowed', 'closedDelAllowed', 'openOwnerAllowed', 'dbOwnerAllowed',
                'ownerBlocked', 'delegateBlocked', 'delegateEnableDeny', 'stillClosedAfterDel', 'dbCommentBlocked',
                'ctxClosed', 'ctxOpen', 'ownerEnabled', 'afterEnableOpen', 'afterEnableMatrix'
            ));
            `,
            permissionsPhp,
            resharingPhp,
            sharingPhp,
        ],
        { encoding: 'utf8' }
    );
    const r = JSON.parse(out);

    assert.equal(r.closedReaderMatrix.level, 'read');
    assert.equal(r.closedReaderMatrix.access.comment, false);
    assert.equal(r.closedReaderMatrix.controls.discuss, false);

    assert.equal(r.openReaderMatrix.level, 'comment');
    assert.equal(r.openReaderMatrix.access.comment, true);
    assert.equal(r.openReaderMatrix.controls.discuss, true);

    assert.equal(r.closedOwnerMatrix.level, 'manage');
    assert.equal(r.closedOwnerMatrix.access.comment, false);
    assert.equal(r.closedOwnerMatrix.controls.discuss, true);

    assert.deepEqual(r.closedOwnerAllowed, ['view', 'edit']);
    assert.deepEqual(r.closedDelAllowed, ['view']);
    assert.deepEqual(r.openOwnerAllowed, ['view', 'comment', 'edit']);
    assert.deepEqual(r.dbOwnerAllowed, ['view', 'edit']);

    assert.equal(r.ownerBlocked.code, 'wp_mem_comments_closed');
    assert.equal(r.ownerBlocked.status, 409);
    assert.equal(r.ownerBlocked.data.canEnableComments, true);
    assert.equal(r.delegateBlocked.code, 'wp_mem_comments_closed');
    assert.equal(r.delegateBlocked.data.canEnableComments, false);
    assert.equal(r.delegateEnableDeny.code, 'wp_mem_forbidden');
    assert.equal(r.delegateEnableDeny.status, 403);
    assert.equal(r.stillClosedAfterDel, false);
    assert.equal(r.dbCommentBlocked.code, 'wp_mem_comments_unsupported');
    assert.equal(r.dbCommentBlocked.status, 400);

    assert.equal(r.ctxClosed.level, 'read');
    assert.equal(r.ctxClosed.access.comment, false);
    assert.equal(r.ctxOpen.level, 'comment');
    assert.equal(r.ctxOpen.access.comment, true);

    assert.equal(r.ownerEnabled.ok, true);
    assert.equal(r.afterEnableOpen, true);
    assert.equal(r.afterEnableMatrix.level, 'comment');
    assert.equal(r.afterEnableMatrix.access.comment, true);
    assert.equal(r.afterEnableMatrix.controls.discuss, true);
});

test('#60 guest invitation evaluation reflects discussion status safely without leaking on denied invites', () => {
    const onboardingPhp = fileURLToPath(new URL('../includes/guest-onboarding.php', import.meta.url));
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', __DIR__ . '/');
            require $argv[1];
            $invite = array(
                'id' => 'inv_60',
                'page_id' => 42,
                'email' => 'reviewer@example.test',
                'level' => 'comment',
                'status' => 'pending',
                'expires_at' => 2000,
                'revoked_at' => 0,
            );
            $openPending = wp_mem_guest_evaluate_invite(array(
                'invite' => $invite, 'now' => 1000, 'targetPageId' => 42, 'targetPageValid' => true,
                'commentsOpen' => true, 'existingUserId' => 0, 'currentUserId' => 0, 'currentUserEmail' => '',
            ));
            $closedPending = wp_mem_guest_evaluate_invite(array(
                'invite' => $invite, 'now' => 1000, 'targetPageId' => 42, 'targetPageValid' => true,
                'commentsOpen' => false, 'existingUserId' => 0, 'currentUserId' => 0, 'currentUserEmail' => '',
            ));
            $closedRedeem = wp_mem_guest_evaluate_invite(array(
                'invite' => $invite, 'now' => 1000, 'targetPageId' => 42, 'targetPageValid' => true,
                'commentsOpen' => false, 'existingUserId' => 7, 'currentUserId' => 7, 'currentUserEmail' => 'reviewer@example.test',
            ));
            $closedWrongEmail = wp_mem_guest_evaluate_invite(array(
                'invite' => $invite, 'now' => 1000, 'targetPageId' => 42, 'targetPageValid' => true,
                'commentsOpen' => false, 'existingUserId' => 7, 'currentUserId' => 9, 'currentUserEmail' => 'other@example.test',
            ));
            $closedEditInvite = wp_mem_guest_evaluate_invite(array(
                'invite' => array_merge($invite, array('level' => 'edit')), 'now' => 1000, 'targetPageId' => 42, 'targetPageValid' => true,
                'commentsOpen' => false, 'existingUserId' => 0, 'currentUserId' => 0, 'currentUserEmail' => '',
            ));
            echo json_encode(compact('openPending', 'closedPending', 'closedRedeem', 'closedWrongEmail', 'closedEditInvite'));
            `,
            onboardingPhp,
        ],
        { encoding: 'utf8' }
    );
    const r = JSON.parse(out);

    assert.equal(r.openPending.allowed, true);
    assert.equal(r.openPending.level, 'comment');
    assert.equal(r.closedPending.allowed, true);
    assert.equal(r.closedPending.level, 'view');
    assert.equal(r.closedRedeem.allowed, true);
    assert.equal(r.closedRedeem.level, 'view');
    assert.equal(r.closedWrongEmail.allowed, false);
    assert.equal(r.closedWrongEmail.code, 'wp_mem_invite_wrong_email');
    assert.equal(r.closedWrongEmail.level, '');
    assert.equal(r.closedEditInvite.allowed, true);
    assert.equal(r.closedEditInvite.level, 'edit');
});

// #61 – Structured rich collaborative editing, native preference, and PHP block round-trips

test('#61 chooseLiveEditingMode prefers native WordPress collaborative editing when active and falls back safely', () => {
    assert.equal(
        chooseLiveEditingMode({
            nativeCollab: { supported: true, active: true },
            canNativeEdit: true,
            liveEditing: true,
            hasEditAccess: true,
        }),
        'native',
    );
    // Page-scoped guest editors cannot open wp-admin/post.php, so they keep the structured fallback.
    assert.equal(
        chooseLiveEditingMode({
            nativeCollab: { supported: true, active: true },
            canNativeEdit: false,
            liveEditing: true,
            hasEditAccess: true,
        }),
        'fallback',
    );
    assert.equal(
        chooseLiveEditingMode({
            nativeCollab: { supported: false, active: false },
            canNativeEdit: true,
            liveEditing: true,
            hasEditAccess: true,
        }),
        'fallback',
        'Standard WordPress 7.2 installs without active native collaboration use the structured fallback.'
    );
    // Users without edit access never see live editing controls.
    assert.equal(
        chooseLiveEditingMode({
            nativeCollab: { supported: true, active: true },
            canNativeEdit: true,
            liveEditing: true,
            hasEditAccess: false,
        }),
        'none',
    );
});

test('#61 live block labels, formatting help, and reconcileText handle rich edits and conflicts', () => {
    assert.equal(formatLiveBlockLabel({ label: 'Paragraph' }, 0), 'Block 1 · Paragraph');
    assert.equal(formatLiveBlockLabel({ label: 'List item 2' }, 2), 'Block 3 · List item 2');
    assert.equal(formatLiveBlockLabel({}, 0), 'Block 1');
    assert.equal(
        formatLiveBlockHelp({ formatted: true, formats: ['bold', 'link'] }),
        'Formatting preserved: bold, link.',
    );
    assert.equal(
        formatLiveBlockHelp({ kind: 'code', formatted: false, formats: [] }),
        'Code block — line breaks and symbols save as literal text.',
    );
    assert.equal(formatLiveBlockHelp({ formatted: false, formats: [] }), undefined);

    assert.equal(
        reconcileText(
            'Launch plan with a bold word.',
            'Q4 Launch plan with a bold word today.',
            'Launch plan with a vivid word.',
        ),
        'Q4 Launch plan with a vivid word today.',
        'Multi-spot edit around a middle formatted word merges cleanly with a concurrent middle edit.'
    );
    assert.equal(
        reconcileText(
            'Launch plan with a bold word.',
            'Launch plan with a sharp word.',
            'Launch plan with a vivid word.',
        ),
        null,
        'Overlapping replacements on the same formatted word halt with conflict (null).'
    );
    assert.equal(
        applyFormattedTextUpdate(
            'Launch plan with a <strong>bold</strong> word and <a href="https://example.test">link</a>.',
            'Q4 Launch plan with a bolder word and link <script>[tag]</script>.',
        ),
        'Q4 Launch plan with a <strong>bolder</strong> word and <a href="https://example.test">link</a> &lt;script&gt;&#91;tag&#93;&lt;/script&gt;.',
        'Inline formatting projection preserves tags around multi-spot edits and escapes unsafe text.'
    );
    // Deleting a formatted word drops the empty tag cleanly.
    assert.equal(
        applyFormattedTextUpdate('Keep <strong>bold</strong> clean.', 'Keep clean.'),
        'Keep clean.',
    );
    // Unsupported inline HTML fails closed.
    assert.equal(applyFormattedTextUpdate('Hi <img src="x.png"> there', 'Hi there'), null);
});

test('#61 PHP structured live block engine preserves formatting, list items, checklists, quotes, toggles, code, and explains unsupported blocks', () => {
    const source = fileURLToPath(new URL('../includes/sharing-live.php', import.meta.url));
    const output = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            function add_action() {}
            function __($s) { return $s; }
            require $argv[1];

            $blocks = [
                [
                    'blockName' => 'core/paragraph',
                    'attrs' => ['wpMemBlockId' => 'p-rich'],
                    'innerBlocks' => [],
                    'innerHTML' => '<p>Launch plan with a <strong>bold</strong> word and <a href="https://example.test/doc">doc</a>.</p>',
                    'innerContent' => ['<p>Launch plan with a <strong>bold</strong> word and <a href="https://example.test/doc">doc</a>.</p>'],
                ],
                [
                    'blockName' => 'core/heading',
                    'attrs' => ['level' => 2],
                    'innerBlocks' => [],
                    'innerHTML' => '<h2 class="wp-block-heading">Key <em>Milestones</em></h2>',
                    'innerContent' => ['<h2 class="wp-block-heading">Key <em>Milestones</em></h2>'],
                ],
                [
                    'blockName' => 'core/list',
                    'attrs' => [],
                    'innerBlocks' => [
                        [
                            'blockName' => 'core/list-item',
                            'attrs' => [],
                            'innerBlocks' => [],
                            'innerHTML' => '<li>First <strong>task</strong></li>',
                            'innerContent' => ['<li>First <strong>task</strong></li>'],
                        ],
                        [
                            'blockName' => 'core/list-item',
                            'attrs' => [],
                            'innerBlocks' => [
                                [
                                    'blockName' => 'core/list',
                                    'attrs' => ['ordered' => true],
                                    'innerBlocks' => [
                                        [
                                            'blockName' => 'core/list-item',
                                            'attrs' => [],
                                            'innerBlocks' => [],
                                            'innerHTML' => '<li>Sub step one</li>',
                                            'innerContent' => ['<li>Sub step one</li>'],
                                        ],
                                    ],
                                    'innerHTML' => '<ol class="wp-block-list"></ol>',
                                    'innerContent' => ['<ol class="wp-block-list">', null, '</ol>'],
                                ],
                            ],
                            'innerHTML' => '<li>Second task</li>',
                            'innerContent' => ['<li>Second task', null, '</li>'],
                        ],
                    ],
                    'innerHTML' => '<ul class="wp-block-list"></ul>',
                    'innerContent' => ['<ul class="wp-block-list">', null, null, '</ul>'],
                ],
                [
                    'blockName' => 'wp-mem/checklist',
                    'attrs' => [
                        'items' => [
                            ['id' => 't1', 'text' => 'Verify <code>backup</code>', 'checked' => true],
                            ['id' => 't2', 'text' => 'Notify team', 'checked' => false],
                        ],
                    ],
                    'innerBlocks' => [],
                    'innerHTML' => '',
                    'innerContent' => [],
                ],
                [
                    'blockName' => 'core/quote',
                    'attrs' => [],
                    'innerBlocks' => [
                        [
                            'blockName' => 'core/paragraph',
                            'attrs' => [],
                            'innerBlocks' => [],
                            'innerHTML' => '<p>Stay <em>focused</em>.</p>',
                            'innerContent' => ['<p>Stay <em>focused</em>.</p>'],
                        ],
                    ],
                    'innerHTML' => '<blockquote class="wp-block-quote"><cite>Lead</cite></blockquote>',
                    'innerContent' => ['<blockquote class="wp-block-quote">', null, '<cite>Lead</cite></blockquote>'],
                ],
                [
                    'blockName' => 'core/details',
                    'attrs' => ['showContent' => true],
                    'innerBlocks' => [
                        [
                            'blockName' => 'core/paragraph',
                            'attrs' => [],
                            'innerBlocks' => [],
                            'innerHTML' => '<p>Hidden details.</p>',
                            'innerContent' => ['<p>Hidden details.</p>'],
                        ],
                    ],
                    'innerHTML' => '<details class="wp-block-details" open><summary>More info</summary></details>',
                    'innerContent' => ['<details class="wp-block-details" open><summary>More info</summary>', null, '</details>'],
                ],
                [
                    'blockName' => 'wp-mem/callout',
                    'attrs' => ['tone' => 'warning', 'icon' => 'alert'],
                    'innerBlocks' => [],
                    'innerHTML' => '<p>Watch <strong>latency</strong>.</p>',
                    'innerContent' => ['<p>Watch <strong>latency</strong>.</p>'],
                ],
                [
                    'blockName' => 'core/code',
                    'attrs' => [],
                    'innerBlocks' => [],
                    'innerHTML' => '<pre class="wp-block-code"><code>const x = 1 &lt; 2;</code></pre>',
                    'innerContent' => ['<pre class="wp-block-code"><code>const x = 1 &lt; 2;</code></pre>'],
                ],
                [
                    'blockName' => 'core/table',
                    'attrs' => [],
                    'innerBlocks' => [],
                    'innerHTML' => '<figure class="wp-block-table"><table><tbody><tr><td>A</td></tr></tbody></table></figure>',
                    'innerContent' => ['<figure class="wp-block-table"><table><tbody><tr><td>A</td></tr></tbody></table></figure>'],
                ],
                [
                    'blockName' => 'core/image',
                    'attrs' => ['id' => 9],
                    'innerBlocks' => [],
                    'innerHTML' => '<figure class="wp-block-image"><img src="x.png" alt="x"/></figure>',
                    'innerContent' => ['<figure class="wp-block-image"><img src="x.png" alt="x"/></figure>'],
                ],
                [
                    'blockName' => 'core/paragraph',
                    'attrs' => [],
                    'innerBlocks' => [],
                    'innerHTML' => '<p>Inline <img src="badge.png" alt=""/> image</p>',
                    'innerContent' => ['<p>Inline <img src="badge.png" alt=""/> image</p>'],
                ],
            ];

            $initial = wp_mem_live_inspect_blocks($blocks);
            $byId = [];
            foreach ($initial['blocks'] as $row) {
                $byId[$row['id']] = $row;
            }
            $updated = wp_mem_live_inspect_blocks($blocks, [
                'p-rich' => 'Q4 Launch plan with a bolder word and doc <bad>[sc]</bad>.',
                'position-1' => 'Key Milestones 2027',
                'position-2/item-0' => 'First task done',
                'position-2/item-1' => 'Second task updated',
                'position-2/item-1/sub-0/item-0' => 'Sub step one verified',
                'position-3/check-t1' => 'Verify backup nightly',
                'position-4/cite' => '2027 Engineering',
                'position-5/summary' => '2027 Rollout FAQ',
                'position-6' => 'Watch latency closely.',
                'position-7' => "const x = 1 < 3;\nconst y = [2];",
            ]);

            echo json_encode([
                'initialCount' => count($initial['blocks']),
                'unsupported' => $initial['unsupportedBlocks'],
                'pRichFormats' => $byId['p-rich']['formats'],
                'pRichHtml' => $blocks[0]['innerHTML'],
                'headingHtml' => $blocks[1]['innerHTML'],
                'listItem0Html' => $blocks[2]['innerBlocks'][0]['innerHTML'],
                'listItem1Chunk0' => $blocks[2]['innerBlocks'][1]['innerContent'][0],
                'nestedListItemHtml' => $blocks[2]['innerBlocks'][1]['innerBlocks'][0]['innerBlocks'][0]['innerHTML'],
                'checklistItem0' => $blocks[3]['attrs']['items'][0],
                'checklistItem1' => $blocks[3]['attrs']['items'][1],
                'quoteCiteChunk' => $blocks[4]['innerContent'][2],
                'detailsSummaryChunk' => $blocks[5]['innerContent'][0],
                'calloutAttrs' => $blocks[6]['attrs'],
                'calloutHtml' => $blocks[6]['innerHTML'],
                'codeHtml' => $blocks[7]['innerHTML'],
                'tableHtml' => $blocks[8]['innerHTML'],
                'imageHtml' => $blocks[9]['innerHTML'],
                'inlineImgHtml' => $blocks[10]['innerHTML'],
                'updatedCount' => count($updated['blocks']),
            ]);
            `,
            source,
        ],
        { encoding: 'utf8' },
    );

    const data = JSON.parse(output);
    assert.equal(data.initialCount, 13);
    assert.equal(data.updatedCount, 13);
    assert.deepEqual(data.pRichFormats, ['bold', 'link']);
    assert.equal(
        data.pRichHtml,
        '<p>Q4 Launch plan with a <strong>bolder</strong> word and <a href="https://example.test/doc">doc</a> &lt;bad&gt;&#91;sc&#93;&lt;/bad&gt;.</p>',
    );
    assert.equal(data.headingHtml, '<h2 class="wp-block-heading">Key <em>Milestones</em> 2027</h2>');
    assert.equal(data.listItem0Html, '<li>First <strong>task</strong> done</li>');
    assert.equal(data.listItem1Chunk0, '<li>Second task updated');
    assert.equal(data.nestedListItemHtml, '<li>Sub step one verified</li>');
    assert.deepEqual(data.checklistItem0, {
        id: 't1',
        text: 'Verify <code>backup</code> nightly',
        checked: true,
    });
    assert.deepEqual(data.checklistItem1, {
        id: 't2',
        text: 'Notify team',
        checked: false,
    });
    assert.equal(data.quoteCiteChunk, '<cite>2027 Engineering</cite></blockquote>');
    assert.equal(data.detailsSummaryChunk, '<details class="wp-block-details" open><summary>2027 Rollout FAQ</summary>');
    assert.deepEqual(data.calloutAttrs, { tone: 'warning', icon: 'alert' });
    assert.equal(data.calloutHtml, '<p>Watch <strong>latency</strong> closely.</p>');
    assert.equal(
        data.codeHtml,
        '<pre class="wp-block-code"><code>const x = 1 &lt; 3;\nconst y = &#91;2&#93;;</code></pre>',
    );
    // Unsupported blocks remain untouched and explicitly explained.
    assert.equal(data.unsupported.length, 3);
    assert.deepEqual(
        data.unsupported.map((u) => u.label),
        ['Table', 'Image', 'Paragraph'],
    );
    assert.match(data.unsupported[0].reason, /block editor/i);
    assert.match(data.unsupported[1].reason, /block editor/i);
    assert.match(data.unsupported[2].reason, /<img>/i);
    assert.equal(
        data.tableHtml,
        '<figure class="wp-block-table"><table><tbody><tr><td>A</td></tr></tbody></table></figure>',
    );
    assert.equal(data.imageHtml, '<figure class="wp-block-image"><img src="x.png" alt="x"/></figure>');
    assert.equal(data.inlineImgHtml, '<p>Inline <img src="badge.png" alt=""/> image</p>');
});

test('#63 PHP comment toggles keep KSES registered, scope preservation to the target update across nested saves, and enforce permissions (#579)', () => {
    const permissionsPhp = fileURLToPath(new URL('../includes/permissions.php', import.meta.url));
    const resharingPhp = fileURLToPath(new URL('../includes/resharing.php', import.meta.url));
    const sharingPhp = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));

    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', __DIR__ . '/');
            define('DAY_IN_SECONDS', 86400);
            define('WP_MEM_DOCUMENT_TYPES', array('page', 'post', 'wp_mem_record'));

            class WP_Post {
                public int $ID; public string $post_type = 'page'; public string $post_status = 'private';
                public int $post_author = 1; public string $post_title = 'Title <kept>';
                public string $post_content = '<!-- wp:html --><iframe src="https://example.test/embed"></iframe><!-- /wp:html -->';
                public string $post_excerpt = '<iframe src="https://example.test/excerpt"></iframe>';
                public string $post_content_filtered = '<iframe src="https://example.test/filtered"></iframe>';
                public string $post_password = ''; public string $post_modified_gmt = '2026-12-28 00:00:00';
                public string $comment_status = 'closed';
                public function __construct(array $p) { foreach ($p as $k => $v) $this->$k = $v; }
            }
            class WP_User {
                public int $ID; public string $display_name; public string $user_email; public string $user_nicename;
                public function __construct(int $id, string $n, string $e) { $this->ID=$id; $this->display_name=$n; $this->user_email=$e; $this->user_nicename=strtolower($n); }
            }
            class WP_Error {
                public string $code; public string $message; public array $data;
                public function __construct(string $c, string $m='', $d=array()) { $this->code=$c; $this->message=$m; $this->data=is_array($d)?$d:array(); }
                public function get_error_code(): string { return $this->code; }
                public function get_error_data() { return $this->data; }
            }
            class WP_REST_Request implements ArrayAccess {
                private array $params;
                public function __construct(array $params = array()) { $this->params = $params; }
                public function get_param(string $key) { return $this->params[$key] ?? null; }
                public function offsetExists($offset): bool { return array_key_exists($offset, $this->params); }
                public function offsetGet($offset): mixed { return $this->params[$offset] ?? null; }
                public function offsetSet($offset, $value): void { $this->params[$offset] = $value; }
                public function offsetUnset($offset): void { unset($this->params[$offset]); }
            }

            $GLOBALS['__hooks'] = array();
            function add_filter(string $tag, $cb, int $priority = 10, int $accepted_args = 1) {
                $GLOBALS['__hooks'][$tag][$priority][] = $cb;
                ksort($GLOBALS['__hooks'][$tag], SORT_NUMERIC);
                return true;
            }
            function add_action(string $tag, $cb, int $priority = 10, int $accepted_args = 1) {
                return add_filter($tag, $cb, $priority, $accepted_args);
            }
            function has_filter(string $tag, $cb = false) {
                if (empty($GLOBALS['__hooks'][$tag])) return false;
                if (false === $cb) return true;
                foreach ($GLOBALS['__hooks'][$tag] as $prio => $cbs) {
                    foreach ($cbs as $item) {
                        if ($item === $cb) return $prio;
                    }
                }
                return false;
            }
            function remove_filter(string $tag, $cb, int $priority = 10): bool {
                if (empty($GLOBALS['__hooks'][$tag][$priority])) return false;
                foreach ($GLOBALS['__hooks'][$tag][$priority] as $idx => $item) {
                    if ($item === $cb) {
                        unset($GLOBALS['__hooks'][$tag][$priority][$idx]);
                        if (empty($GLOBALS['__hooks'][$tag][$priority])) unset($GLOBALS['__hooks'][$tag][$priority]);
                        return true;
                    }
                }
                return false;
            }
            function apply_filters(string $tag, $value, ...$args) {
                if (empty($GLOBALS['__hooks'][$tag])) return $value;
                $priorities = array_keys($GLOBALS['__hooks'][$tag]);
                sort($priorities, SORT_NUMERIC);
                foreach ($priorities as $prio) {
                    foreach (array_values($GLOBALS['__hooks'][$tag][$prio] ?? array()) as $cb) {
                        if (is_callable($cb)) {
                            $value = $cb($value, ...$args);
                        }
                    }
                }
                return $value;
            }
            function do_action(string $tag, ...$args): void {
                if (empty($GLOBALS['__hooks'][$tag])) return;
                $priorities = array_keys($GLOBALS['__hooks'][$tag]);
                sort($priorities, SORT_NUMERIC);
                foreach ($priorities as $prio) {
                    foreach (array_values($GLOBALS['__hooks'][$tag][$prio] ?? array()) as $cb) {
                        if (is_callable($cb)) {
                            $cb(...$args);
                        }
                    }
                }
            }
            function wp_slash($v) { return is_string($v) ? addslashes($v) : $v; }
            function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }

            function wp_filter_kses($v) { return addslashes(strip_tags(stripslashes((string)$v))); }
            function wp_filter_post_kses($v) { return addslashes(strip_tags(stripslashes((string)$v), '<p>')); }
            function wp_filter_global_styles_post($v) { return $v; }
            function install_kses_filters(): void {
                add_filter('title_save_pre', 'wp_filter_kses', 10);
                add_filter('pre_comment_content', 'wp_filter_kses', 10);
                add_filter('content_save_pre', 'wp_filter_global_styles_post', 9);
                add_filter('content_filtered_save_pre', 'wp_filter_global_styles_post', 9);
                add_filter('content_save_pre', 'wp_filter_post_kses', 10);
                add_filter('excerpt_save_pre', 'wp_filter_post_kses', 10);
                add_filter('content_filtered_save_pre', 'wp_filter_post_kses', 10);
            }
            function snapshot_kses_and_temp_hooks(): array {
                return array(
                    'title' => has_filter('title_save_pre', 'wp_filter_kses'),
                    'comment' => has_filter('pre_comment_content', 'wp_filter_kses'),
                    'content_gs' => has_filter('content_save_pre', 'wp_filter_global_styles_post'),
                    'content' => has_filter('content_save_pre', 'wp_filter_post_kses'),
                    'excerpt' => has_filter('excerpt_save_pre', 'wp_filter_post_kses'),
                    'filtered_gs' => has_filter('content_filtered_save_pre', 'wp_filter_global_styles_post'),
                    'filtered' => has_filter('content_filtered_save_pre', 'wp_filter_post_kses'),
                    'temp_data_hooks' => count($GLOBALS['__hooks']['wp_insert_post_data'][PHP_INT_MIN] ?? array()),
                    'temp_empty_hooks' => count($GLOBALS['__hooks']['wp_insert_post_empty_content'][10] ?? array()),
                );
            }

            function is_wp_error($t): bool { return $t instanceof WP_Error; }
            function absint($v): int { return abs((int)$v); }
            function __(string $t): string { return $t; }
            if (!class_exists('WP_REST_Response')) {
            class WP_REST_Response implements ArrayAccess, JsonSerializable {
                private $data;
                public function __construct($data = null, $status = 200) { $this->data = $data; }
                public function get_data() { return $this->data; }
                public function jsonSerialize(): mixed { return $this->data; }
                public function offsetExists($offset): bool { return is_array($this->data) && array_key_exists($offset, $this->data); }
                public function offsetGet($offset): mixed { return $this->data[$offset]; }
                public function offsetSet($offset, $value): void { $this->data[$offset] = $value; }
                public function offsetUnset($offset): void { unset($this->data[$offset]); }
            }
        }
        function rest_ensure_response($value) {
            if ((class_exists('WP_Error') && $value instanceof WP_Error) || $value instanceof WP_REST_Response) { return $value; }
            return new WP_REST_Response($value);
        }
            function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
            function sanitize_key(string $s): string { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower($s)); }
            function sanitize_email(string $s): string { return trim($s); }
            function is_email(string $s): bool { return (bool)filter_var($s, FILTER_VALIDATE_EMAIL); }
            function wp_salt(): string { return 'unit-salt'; }
            function wp_is_post_revision($id): bool { return false; }

            $GLOBALS['__posts'] = array(
                101 => new WP_Post(array(
                    'ID' => 101, 'post_type' => 'page', 'post_author' => 1, 'comment_status' => 'closed',
                    'post_content' => '<!-- wp:html --><iframe src="https://example.test/embed"></iframe><!-- /wp:html --><!-- wp:paragraph {"note":"a\\\\b"} --><p>O\\'Reilly</p><!-- /wp:paragraph -->',
                )),
                102 => new WP_Post(array('ID' => 102, 'post_type' => 'post', 'post_author' => 2, 'comment_status' => 'closed')),
                103 => new WP_Post(array(
                    'ID' => 103, 'post_type' => 'page', 'post_author' => 1, 'comment_status' => 'closed',
                    'post_title' => '', 'post_excerpt' => '', 'post_content' => '<iframe src="https://example.test/only"></iframe>',
                )),
                104 => new WP_Post(array(
                    'ID' => 104, 'post_type' => 'page', 'post_author' => 1, 'comment_status' => 'closed',
                    'post_title' => 'Unrelated Page', 'post_content' => '<p>Initial</p>',
                )),
            );
            $GLOBALS['__users'] = array(
                1 => new WP_User(1, 'Admin', 'admin@example.test'),
                2 => new WP_User(2, 'Author', 'author@example.test'),
                3 => new WP_User(3, 'ScopedEditor', 'scoped@example.test'),
                4 => new WP_User(4, 'Reader', 'reader@example.test'),
            );
            $GLOBALS['__meta'] = array();
            $GLOBALS['__current_user'] = 1;
            $GLOBALS['__update_calls'] = 0;
            $GLOBALS['__throw_next_update'] = false;
            $GLOBALS['__kses_observed_always_on'] = true;
            $GLOBALS['__fired_hooks'] = array();

            function get_post($id) { return $GLOBALS['__posts'][(int)$id] ?? null; }
            function get_userdata($id) { return $GLOBALS['__users'][(int)$id] ?? false; }
            function get_user_by($f, $v) { foreach ($GLOBALS['__users'] as $u) if ($f==='email' && strtolower($u->user_email)===strtolower($v)) return $u; return false; }
            function get_users() { return array_values($GLOBALS['__users']); }
            function get_current_user_id(): int { return (int)$GLOBALS['__current_user']; }
            function comments_open($id): bool { return ($GLOBALS['__posts'][(int)$id]->comment_status ?? 'closed') === 'open'; }
            function post_password_required($p): bool { return false; }
            function get_post_meta($id, $k, $s=false) { return $GLOBALS['__meta'][(int)$id][$k] ?? ''; }
            function update_post_meta($id, $k, $v) { $GLOBALS['__meta'][(int)$id][$k] = $v; return true; }
            function user_can($uid, $cap, $oid=0): bool {
                if ($cap === 'manage_options') return $uid === 1;
                if ($cap === 'edit_post') {
                    if ($uid === 1) return true;
                    $p = $GLOBALS['__posts'][(int)$oid] ?? null;
                    return $p && 'post' === $p->post_type && $p->post_author === $uid;
                }
                if ($cap === 'read_post') return $uid === 1;
                return isset($GLOBALS['__users'][$uid]);
            }

            function wp_update_post(array $args, $wp_error = false) {
                $GLOBALS['__update_calls']++;
                if ($GLOBALS['__throw_next_update']) {
                    $GLOBALS['__throw_next_update'] = false;
                    throw new RuntimeException('simulated update failure');
                }
                $id = (int)($args['ID'] ?? 0);
                if (!isset($GLOBALS['__posts'][$id])) {
                    return $wp_error ? new WP_Error('invalid_post', 'Invalid post ID.') : 0;
                }
                // Verify KSES remained registered before sanitize_post runs.
                if (false === has_filter('content_save_pre', 'wp_filter_post_kses') || false === has_filter('title_save_pre', 'wp_filter_kses')) {
                    $GLOBALS['__kses_observed_always_on'] = false;
                }
                $post = $GLOBALS['__posts'][$id];
                $before = clone $post;
                $merged = array_merge(array(
                    'ID' => $post->ID,
                    'post_title' => wp_slash($post->post_title),
                    'post_content' => wp_slash($post->post_content),
                    'post_excerpt' => wp_slash($post->post_excerpt),
                    'post_content_filtered' => wp_slash($post->post_content_filtered),
                    'comment_status' => $post->comment_status,
                ), $args);
                $unsanitized_postarr = $merged;
                $postarr = $merged;
                $postarr['post_title'] = apply_filters('title_save_pre', $postarr['post_title']);
                $postarr['post_content'] = apply_filters('content_save_pre', $postarr['post_content']);
                $postarr['post_excerpt'] = apply_filters('excerpt_save_pre', $postarr['post_excerpt']);
                $postarr['post_content_filtered'] = apply_filters('content_filtered_save_pre', $postarr['post_content_filtered']);

                $maybe_empty = !$postarr['post_title'] && !$postarr['post_content'] && !$postarr['post_excerpt'];
                if (apply_filters('wp_insert_post_empty_content', $maybe_empty, $postarr)) {
                    return $wp_error ? new WP_Error('empty_content', 'Content, title, and excerpt are empty.') : 0;
                }

                $data = array(
                    'post_title' => $postarr['post_title'],
                    'post_content' => $postarr['post_content'],
                    'post_excerpt' => $postarr['post_excerpt'],
                    'post_content_filtered' => $postarr['post_content_filtered'],
                    'comment_status' => $postarr['comment_status'],
                );
                $data = apply_filters('wp_insert_post_data', $data, $postarr, $unsanitized_postarr, true);
                foreach ($data as $k => $v) $post->$k = wp_unslash($v);
                do_action('post_updated', $id, $post, $before);
                do_action('save_post_' . $post->post_type, $id, $post, true);
                do_action('save_post', $id, $post, true);
                return $id;
            }

            require $argv[1];
            require $argv[2];
            require $argv[3];

            add_action('post_updated', static function ($id) { $GLOBALS['__fired_hooks'][] = 'post_updated:' . $id; });
            add_action('save_post', static function ($id) { $GLOBALS['__fired_hooks'][] = 'save_post:' . $id; });

            wp_mem_sharing_save_grants(101, array(
                array('id' => 'grt_ed', 'page_id' => 101, 'user_id' => 3, 'email' => 'scoped@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0),
                array('id' => 'grt_rd', 'page_id' => 101, 'user_id' => 4, 'email' => 'reader@example.test', 'level' => 'view', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0),
            ));
            wp_mem_sharing_save_grants(103, array(
                array('id' => 'grt_ed3', 'page_id' => 103, 'user_id' => 3, 'email' => 'scoped@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0),
            ));

            install_kses_filters();

            // 1. Reader without edit grant is denied 403 without invoking wp_update_post.
            $GLOBALS['__current_user'] = 4;
            $denied = wp_mem_sharing_rest_discussion_settings(new WP_REST_Request(array('id' => 101, 'commentsOpen' => true)));
            $deniedUpdates = $GLOBALS['__update_calls'];

            // 2. Nested unrelated post save during wp_insert_post_empty_content still runs KSES
            //    and does not consume or disrupt preservation of target page 101.
            $nestedRan = false;
            $nestedHook = static function ($maybe_empty, $postarr) use (&$nestedRan) {
                if (!$nestedRan && (int)($postarr['ID'] ?? 0) === 101) {
                    $nestedRan = true;
                    wp_update_post(array(
                        'ID' => 104,
                        'post_content' => wp_slash('<iframe src="https://example.test/nested-strip"></iframe><p>Nested safe</p>'),
                    ), true);
                }
                return $maybe_empty;
            };
            add_filter('wp_insert_post_empty_content', $nestedHook, 5, 2);

            $before101 = clone $GLOBALS['__posts'][101];
            $GLOBALS['__current_user'] = 3;
            $opened = wp_mem_sharing_rest_discussion_settings(new WP_REST_Request(array('id' => 101, 'commentsOpen' => true)));
            remove_filter('wp_insert_post_empty_content', $nestedHook, 5);

            $afterOpen101 = clone $GLOBALS['__posts'][101];
            $unrelated104After = $GLOBALS['__posts'][104]->post_content;
            $stateAfterOpen = snapshot_kses_and_temp_hooks();

            // 3. Untitled page whose stored content is pure KSES-stripped markup does not fail empty_content.
            $before103 = clone $GLOBALS['__posts'][103];
            $opened103 = wp_mem_sharing_rest_discussion_settings(new WP_REST_Request(array('id' => 103, 'commentsOpen' => true)));
            $afterOpen103 = clone $GLOBALS['__posts'][103];

            // 4. Author (non-unfiltered_html owner of post 102) enables comments while sharing.
            $before102 = clone $GLOBALS['__posts'][102];
            $GLOBALS['__current_user'] = 2;
            $shareEnabled = wp_mem_sharing_enforce_comment_setting(102, 'comment', 2, true);
            $afterShare102 = clone $GLOBALS['__posts'][102];
            $stateAfterShare = snapshot_kses_and_temp_hooks();

            // 5. Missing post returns WP_Error and cleans up temporary hooks.
            $missingErr = wp_mem_sharing_update_comment_status(999, true);
            $stateAfterMissing = snapshot_kses_and_temp_hooks();

            // 6. Exception inside wp_update_post cleans up temporary hooks.
            $GLOBALS['__throw_next_update'] = true;
            $caught = '';
            try {
                wp_mem_sharing_update_comment_status(101, false);
            } catch (RuntimeException $e) {
                $caught = $e->getMessage();
            }
            $stateAfterThrow = snapshot_kses_and_temp_hooks();

            echo json_encode(array(
                'deniedCode' => is_wp_error($denied) ? $denied->get_error_code() : '',
                'deniedStatus' => is_wp_error($denied) ? ($denied->get_error_data()['status'] ?? 0) : 0,
                'deniedUpdates' => $deniedUpdates,
                'ksesAlwaysOn' => $GLOBALS['__kses_observed_always_on'],
                'nestedRan' => $nestedRan,
                'unrelated104After' => $unrelated104After,
                'opened' => $opened,
                'page101Preserved' => $before101->post_content === $afterOpen101->post_content
                    && $before101->post_title === $afterOpen101->post_title
                    && $before101->post_excerpt === $afterOpen101->post_excerpt
                    && $before101->post_content_filtered === $afterOpen101->post_content_filtered,
                'stateAfterOpen' => $stateAfterOpen,
                'opened103' => $opened103,
                'page103Preserved' => $before103->post_content === $afterOpen103->post_content && 'open' === $afterOpen103->comment_status,
                'shareEnabled' => true === $shareEnabled,
                'post102Open' => 'open' === $afterShare102->comment_status,
                'post102Preserved' => $before102->post_content === $afterShare102->post_content
                    && $before102->post_title === $afterShare102->post_title,
                'stateAfterShare' => $stateAfterShare,
                'missingErrCode' => is_wp_error($missingErr) ? $missingErr->get_error_code() : '',
                'stateAfterMissing' => $stateAfterMissing,
                'caught' => $caught,
                'stateAfterThrow' => $stateAfterThrow,
                'firedHooks' => $GLOBALS['__fired_hooks'],
            ));
            `,
            permissionsPhp,
            resharingPhp,
            sharingPhp,
        ],
        { encoding: 'utf8' },
    );

    const r = JSON.parse(out);
    const cleanState = {
        title: 10,
        comment: 10,
        content_gs: 9,
        content: 10,
        excerpt: 10,
        filtered_gs: 9,
        filtered: 10,
        temp_data_hooks: 0,
        temp_empty_hooks: 0,
    };

    assert.equal(r.deniedCode, 'wp_mem_forbidden');
    assert.equal(r.deniedStatus, 403);
    assert.equal(r.deniedUpdates, 0);

    assert.equal(r.ksesAlwaysOn, true);
    assert.equal(r.nestedRan, true);
    assert.equal(r.unrelated104After, '<p>Nested safe</p>');
    assert.deepEqual(r.opened, { commentsOpen: true });
    assert.equal(r.page101Preserved, true);
    assert.deepEqual(r.stateAfterOpen, cleanState);

    assert.deepEqual(r.opened103, { commentsOpen: true });
    assert.equal(r.page103Preserved, true);

    assert.equal(r.shareEnabled, true);
    assert.equal(r.post102Open, true);
    assert.equal(r.post102Preserved, true);
    assert.deepEqual(r.stateAfterShare, cleanState);

    assert.equal(r.missingErrCode, 'invalid_post');
    assert.deepEqual(r.stateAfterMissing, cleanState);

    assert.equal(r.caught, 'simulated update failure');
    assert.deepEqual(r.stateAfterThrow, cleanState);

    assert.deepEqual(r.firedHooks, [
        'post_updated:104',
        'save_post:104',
        'post_updated:101',
        'save_post:101',
        'post_updated:103',
        'save_post:103',
        'post_updated:102',
        'save_post:102',
    ]);
});
