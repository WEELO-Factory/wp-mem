import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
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
