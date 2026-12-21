import { casesFor } from './support/unit.mjs';

const check = casesFor('collaboration');

// #59 – Extend page links with revocable access levels
check(
    59,
    'evaluateShareLinkAccess',
    'Opening Q3 Launch Brief with an active view link grants reading and denies commenting and editing.',
    {
        links: [{ token: 'lnk-q3-view', pageId: 401, level: 'view', revokedAt: null }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private' },
            { id: 402, title: 'Executive Compensation', visibility: 'private' },
        ],
        token: 'lnk-q3-view',
        requestedPageId: 401,
    },
    {
        allowed: true,
        pageId: 401,
        level: 'view',
        capabilities: { view: true, comment: false, edit: false },
        reason: null,
    },
);

check(
    59,
    'evaluateShareLinkAccess',
    'Opening Q3 Launch Brief with an active comment link grants reading and commenting while denying editing.',
    {
        links: [{ token: 'lnk-q3-comment', pageId: 401, level: 'comment', revokedAt: null }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private' },
            { id: 402, title: 'Executive Compensation', visibility: 'private' },
        ],
        token: 'lnk-q3-comment',
        requestedPageId: 401,
    },
    {
        allowed: true,
        pageId: 401,
        level: 'comment',
        capabilities: { view: true, comment: true, edit: false },
        reason: null,
    },
);

check(
    59,
    'evaluateShareLinkAccess',
    'Opening Q3 Launch Brief with an active edit link grants reading, commenting and editing.',
    {
        links: [{ token: 'lnk-q3-edit', pageId: 401, level: 'edit', revokedAt: null }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private' },
            { id: 402, title: 'Executive Compensation', visibility: 'private' },
        ],
        token: 'lnk-q3-edit',
        requestedPageId: 401,
    },
    {
        allowed: true,
        pageId: 401,
        level: 'edit',
        capabilities: { view: true, comment: true, edit: true },
        reason: null,
    },
);

check(
    59,
    'evaluateShareLinkAccess',
    'Opening Q3 Launch Brief with a revoked edit link denies all access and reports revocation.',
    {
        links: [{ token: 'lnk-q3-edit', pageId: 401, level: 'edit', revokedAt: '2026-06-10T12:00:00Z' }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private' },
            { id: 402, title: 'Executive Compensation', visibility: 'private' },
        ],
        token: 'lnk-q3-edit',
        requestedPageId: 401,
    },
    {
        allowed: false,
        pageId: 401,
        level: null,
        capabilities: { view: false, comment: false, edit: false },
        reason: 'revoked',
    },
);

check(
    59,
    'evaluateShareLinkAccess',
    'Using an active edit link for Q3 Launch Brief against private page Executive Compensation denies access.',
    {
        links: [{ token: 'lnk-q3-edit', pageId: 401, level: 'edit', revokedAt: null }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private' },
            { id: 402, title: 'Executive Compensation', visibility: 'private' },
        ],
        token: 'lnk-q3-edit',
        requestedPageId: 402,
    },
    {
        allowed: false,
        pageId: 402,
        level: null,
        capabilities: { view: false, comment: false, edit: false },
        reason: 'page_mismatch',
    },
);

check(
    59,
    'evaluateShareLinkAccess',
    'Opening Q3 Launch Brief with a comment link while discussion is closed grants viewing only and denies commenting and editing.',
    {
        links: [{ token: 'lnk-q3-comment', pageId: 401, level: 'comment', revokedAt: null }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private', commentsOpen: false },
            { id: 402, title: 'Executive Compensation', visibility: 'private' },
        ],
        token: 'lnk-q3-comment',
        requestedPageId: 401,
    },
    {
        allowed: true,
        pageId: 401,
        level: 'view',
        capabilities: { view: true, comment: false, edit: false },
        reason: null,
    },
);

check(
    59,
    'evaluateShareLinkAccess',
    'Opening Q3 Launch Brief with an edit link while discussion is closed preserves reading and editing without promising commenting.',
    {
        links: [{ token: 'lnk-q3-edit', pageId: 401, level: 'edit', revokedAt: null }],
        pages: [
            { id: 401, title: 'Q3 Launch Brief', visibility: 'private', commentStatus: 'closed' },
        ],
        token: 'lnk-q3-edit',
        requestedPageId: 401,
    },
    {
        allowed: true,
        pageId: 401,
        level: 'edit',
        capabilities: { view: true, comment: false, edit: true },
        reason: null,
    },
);

// #60 – Add invitations for outside collaborators on a single page
const guestPageTree = [
    { id: 501, parentId: null, title: 'Launch Hub', visibility: 'private' },
    { id: 502, parentId: 501, title: 'Launch Press Kit', visibility: 'private' },
    { id: 503, parentId: 501, title: 'Launch Budget', visibility: 'private' },
    { id: 504, parentId: 502, title: 'Launch Press Embargo', visibility: 'private' },
];

check(
    60,
    'evaluateGuestPageAccess',
    'Invited outside reviewer Nora Patel opening Launch Press Kit gets viewing and commenting rights without editing.',
    {
        invitations: [
            {
                id: 'inv-801',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'commenter',
                status: 'active',
                revokedAt: null,
            },
        ],
        pages: guestPageTree,
        guestEmail: 'nora.patel@agency.example',
        requestedPageId: 502,
    },
    {
        allowed: true,
        pageId: 502,
        role: 'commenter',
        capabilities: { view: true, comment: true, edit: false },
        reason: null,
    },
);

check(
    60,
    'evaluateGuestPageAccess',
    'Direct request by invited guest Nora Patel for private child page Launch Press Embargo is denied.',
    {
        invitations: [
            {
                id: 'inv-801',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'commenter',
                status: 'active',
                revokedAt: null,
            },
        ],
        pages: guestPageTree,
        guestEmail: 'nora.patel@agency.example',
        requestedPageId: 504,
    },
    {
        allowed: false,
        pageId: 504,
        role: null,
        capabilities: { view: false, comment: false, edit: false },
        reason: 'not_invited',
    },
);

check(
    60,
    'evaluateGuestPageAccess',
    "Revoking Nora Patel's invitation removes her access to Launch Press Kit.",
    {
        invitations: [
            {
                id: 'inv-801',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'commenter',
                status: 'revoked',
                revokedAt: '2026-06-12T09:30:00Z',
            },
        ],
        pages: guestPageTree,
        guestEmail: 'nora.patel@agency.example',
        requestedPageId: 502,
    },
    {
        allowed: false,
        pageId: 502,
        role: null,
        capabilities: { view: false, comment: false, edit: false },
        reason: 'revoked',
    },
);

check(
    60,
    'listGuestVisiblePages',
    'Searching Launch as guest Nora Patel returns only Launch Press Kit and hides private parent, sibling and child pages.',
    {
        invitations: [
            {
                id: 'inv-801',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'commenter',
                status: 'active',
                revokedAt: null,
            },
        ],
        pages: guestPageTree,
        guestEmail: 'nora.patel@agency.example',
        query: 'Launch',
    },
    [{ id: 502, title: 'Launch Press Kit' }],
);

check(
    60,
    'listGuestVisiblePages',
    'Listing visible pages for Nora Patel after her invitation is revoked returns an empty list.',
    {
        invitations: [
            {
                id: 'inv-801',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'commenter',
                status: 'revoked',
                revokedAt: '2026-06-12T09:30:00Z',
            },
        ],
        pages: [
            { id: 501, parentId: null, title: 'Launch Hub', visibility: 'private' },
            { id: 502, parentId: 501, title: 'Launch Press Kit', visibility: 'private' },
        ],
        guestEmail: 'nora.patel@agency.example',
        query: '',
    },
    [],
);

check(
    60,
    'evaluateGuestPageAccess',
    'Invited outside reviewer Nora Patel opening Launch Press Kit while discussion is closed gets viewing only without commenting or editing.',
    {
        invitations: [
            {
                id: 'inv-801',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'commenter',
                status: 'active',
                revokedAt: null,
            },
        ],
        pages: [
            { id: 502, parentId: 501, title: 'Launch Press Kit', visibility: 'private', commentsOpen: false },
        ],
        guestEmail: 'nora.patel@agency.example',
        requestedPageId: 502,
    },
    {
        allowed: true,
        pageId: 502,
        role: 'viewer',
        capabilities: { view: true, comment: false, edit: false },
        reason: null,
    },
);

check(
    60,
    'evaluateGuestPageAccess',
    'Invited outside editor opening Launch Press Kit while discussion is closed keeps editing without promising commenting.',
    {
        invitations: [
            {
                id: 'inv-802',
                email: 'nora.patel@agency.example',
                pageId: 502,
                role: 'editor',
                status: 'active',
                revokedAt: null,
            },
        ],
        pages: [
            { id: 502, parentId: 501, title: 'Launch Press Kit', visibility: 'private', commentStatus: 'closed' },
        ],
        guestEmail: 'nora.patel@agency.example',
        requestedPageId: 502,
    },
    {
        allowed: true,
        pageId: 502,
        role: 'editor',
        capabilities: { view: true, comment: false, edit: true },
        reason: null,
    },
);

// #61 – Add real-time collaborative page editing
check(
    61,
    'mergeCollaborativeEdits',
    'Concurrent edits by Maya and Devon to two separate blocks at revision 4 apply both updates without locking either editor out.',
    {
        baseRevision: 4,
        blocks: [
            { id: 'blk-1', text: 'Launch checklist' },
            { id: 'blk-2', text: 'Assign reviewers' },
        ],
        operations: [
            {
                id: 'op-1',
                sessionId: 'sess-maya',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:01Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 16,
                text: ' for Q3',
            },
            {
                id: 'op-2',
                sessionId: 'sess-devon',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:02Z',
                blockId: 'blk-2',
                type: 'insert',
                index: 16,
                text: ' by Friday',
            },
        ],
    },
    {
        revision: 6,
        blocks: [
            { id: 'blk-1', text: 'Launch checklist for Q3' },
            { id: 'blk-2', text: 'Assign reviewers by Friday' },
        ],
        appliedOperationIds: ['op-1', 'op-2'],
    },
);

check(
    61,
    'mergeCollaborativeEdits',
    'Concurrent insertions by Maya at the start and Devon at the end of the same paragraph preserve both changes.',
    {
        baseRevision: 4,
        blocks: [{ id: 'blk-1', text: 'Meeting notes' }],
        operations: [
            {
                id: 'op-1',
                sessionId: 'sess-maya',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:01Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 0,
                text: 'Weekly ',
            },
            {
                id: 'op-2',
                sessionId: 'sess-devon',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:02Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 13,
                text: ' for Tuesday',
            },
        ],
    },
    {
        revision: 6,
        blocks: [{ id: 'blk-1', text: 'Weekly Meeting notes for Tuesday' }],
        appliedOperationIds: ['op-1', 'op-2'],
    },
);

check(
    61,
    'mergeCollaborativeEdits',
    'Concurrent appends by Maya and Devon at the end of the same paragraph keep both additions in timestamp order.',
    {
        baseRevision: 4,
        blocks: [{ id: 'blk-1', text: 'Action items' }],
        operations: [
            {
                id: 'op-1',
                sessionId: 'sess-maya',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:01Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 12,
                text: ' from design',
            },
            {
                id: 'op-2',
                sessionId: 'sess-devon',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:02Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 12,
                text: ' and QA',
            },
        ],
    },
    {
        revision: 6,
        blocks: [{ id: 'blk-1', text: 'Action items from design and QA' }],
        appliedOperationIds: ['op-1', 'op-2'],
    },
);

check(
    61,
    'mergeCollaborativeEdits',
    "Replaying Devon's offline edit from revision 4 after Maya commits revisions 5 and 6 converges both sessions on revision 7.",
    {
        baseRevision: 4,
        blocks: [
            { id: 'blk-1', text: 'Release notes' },
            { id: 'blk-2', text: 'Owners' },
        ],
        operations: [
            {
                id: 'op-1',
                sessionId: 'sess-maya',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:01Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 13,
                text: ' for 7.2',
            },
            {
                id: 'op-2',
                sessionId: 'sess-maya',
                baseRevision: 5,
                timestamp: '2026-06-14T10:00:05Z',
                blockId: 'blk-2',
                type: 'insert',
                index: 6,
                text: ' Maya',
            },
            {
                id: 'op-3',
                sessionId: 'sess-devon',
                baseRevision: 4,
                timestamp: '2026-06-14T10:00:03Z',
                blockId: 'blk-1',
                type: 'insert',
                index: 0,
                text: 'Final ',
            },
        ],
    },
    {
        revision: 7,
        blocks: [
            { id: 'blk-1', text: 'Final Release notes for 7.2' },
            { id: 'blk-2', text: 'Owners Maya' },
        ],
        appliedOperationIds: ['op-1', 'op-2', 'op-3'],
    },
);

check(
    61,
    'mergeFormattedCollaborativeEdits',
    'Concurrent edits by Maya before and Devon after a bold word and link preserve inline formatting spans.',
    {
        baseRevision: 10,
        blocks: [
            {
                id: 'blk-rich',
                kind: 'p',
                html: 'Launch plan with a <strong>bold</strong> word and <a href="https://example.test/spec">spec</a>.',
            },
        ],
        operations: [
            {
                id: 'op-rich-1',
                sessionId: 'sess-maya',
                baseRevision: 10,
                timestamp: '2026-06-14T11:00:01Z',
                blockId: 'blk-rich',
                type: 'insert',
                index: 0,
                text: 'Q4 ',
            },
            {
                id: 'op-rich-2',
                sessionId: 'sess-devon',
                baseRevision: 10,
                timestamp: '2026-06-14T11:00:02Z',
                blockId: 'blk-rich',
                type: 'insert',
                index: 37,
                text: ' ready',
            },
        ],
    },
    {
        revision: 12,
        blocks: [
            {
                id: 'blk-rich',
                kind: 'p',
                text: 'Q4 Launch plan with a bold word and spec ready.',
                html: 'Q4 Launch plan with a <strong>bold</strong> word and <a href="https://example.test/spec">spec</a> ready.',
                formats: ['bold', 'link'],
            },
        ],
        appliedOperationIds: ['op-rich-1', 'op-rich-2'],
        conflicts: [],
    },
);

check(
    61,
    'mergeFormattedCollaborativeEdits',
    'Editing inside a bold word concurrently with an outside edit preserves bold formatting and converges.',
    {
        baseRevision: 2,
        blocks: [
            {
                id: 'blk-rich-inside',
                kind: 'p',
                html: 'Ship the <strong>bold</strong> release.',
            },
        ],
        operations: [
            {
                id: 'op-in-1',
                sessionId: 'sess-maya',
                baseRevision: 2,
                timestamp: '2026-06-14T11:05:01Z',
                blockId: 'blk-rich-inside',
                type: 'replace',
                index: 9,
                length: 4,
                text: 'vivid',
            },
            {
                id: 'op-in-2',
                sessionId: 'sess-devon',
                baseRevision: 2,
                timestamp: '2026-06-14T11:05:02Z',
                blockId: 'blk-rich-inside',
                type: 'insert',
                index: 21,
                text: ' notes',
            },
        ],
    },
    {
        revision: 4,
        blocks: [
            {
                id: 'blk-rich-inside',
                kind: 'p',
                text: 'Ship the vivid release notes.',
                html: 'Ship the <strong>vivid</strong> release notes.',
                formats: ['bold'],
            },
        ],
        appliedOperationIds: ['op-in-1', 'op-in-2'],
        conflicts: [],
    },
);

check(
    61,
    'mergeFormattedCollaborativeEdits',
    'Concurrent edits by Maya and Devon to independent list items and an offline replay converge without dropping formatting.',
    {
        baseRevision: 5,
        blocks: [
            { id: 'list-1/item-0', kind: 'li', html: 'Confirm <strong>budget</strong> owner' },
            { id: 'list-1/item-1', kind: 'li', html: 'Review <em>timeline</em> milestones' },
        ],
        operations: [
            {
                id: 'op-li-1',
                sessionId: 'sess-maya',
                baseRevision: 5,
                timestamp: '2026-06-14T11:10:01Z',
                blockId: 'list-1/item-0',
                type: 'insert',
                index: 20,
                text: ' today',
            },
            {
                id: 'op-li-2',
                sessionId: 'sess-devon',
                baseRevision: 5,
                timestamp: '2026-06-14T11:10:02Z',
                blockId: 'list-1/item-1',
                type: 'insert',
                index: 26,
                text: ' with QA',
            },
            {
                id: 'op-li-3',
                sessionId: 'sess-devon',
                baseRevision: 5,
                timestamp: '2026-06-14T11:10:03Z',
                blockId: 'list-1/item-0',
                type: 'insert',
                index: 0,
                text: 'Step 1: ',
            },
        ],
    },
    {
        revision: 8,
        blocks: [
            {
                id: 'list-1/item-0',
                kind: 'li',
                text: 'Step 1: Confirm budget owner today',
                html: 'Step 1: Confirm <strong>budget</strong> owner today',
                formats: ['bold'],
            },
            {
                id: 'list-1/item-1',
                kind: 'li',
                text: 'Review timeline milestones with QA',
                html: 'Review <em>timeline</em> milestones with QA',
                formats: ['italic'],
            },
        ],
        appliedOperationIds: ['op-li-1', 'op-li-2', 'op-li-3'],
        conflicts: [],
    },
);

check(
    61,
    'mergeFormattedCollaborativeEdits',
    'Overlapping conflicting replacements on the same formatted word halt with a conflict instead of silently overwriting.',
    {
        baseRevision: 3,
        blocks: [
            {
                id: 'blk-conflict',
                kind: 'p',
                html: 'Launch a <strong>bold</strong> draft.',
            },
        ],
        operations: [
            {
                id: 'op-c-1',
                sessionId: 'sess-maya',
                baseRevision: 3,
                timestamp: '2026-06-14T11:15:01Z',
                blockId: 'blk-conflict',
                type: 'replace',
                index: 9,
                length: 4,
                text: 'vivid',
            },
            {
                id: 'op-c-2',
                sessionId: 'sess-devon',
                baseRevision: 3,
                timestamp: '2026-06-14T11:15:02Z',
                blockId: 'blk-conflict',
                type: 'replace',
                index: 9,
                length: 4,
                text: 'sharp',
            },
        ],
    },
    {
        revision: 4,
        blocks: [
            {
                id: 'blk-conflict',
                kind: 'p',
                text: 'Launch a vivid draft.',
                html: 'Launch a <strong>vivid</strong> draft.',
                formats: ['bold'],
            },
        ],
        appliedOperationIds: ['op-c-1'],
        conflicts: [
            {
                operationId: 'op-c-2',
                blockId: 'blk-conflict',
                reason: 'overlapping_edit',
            },
        ],
    },
);

check(
    61,
    'parseFormattedInlineHtml',
    'Unsupported inline image markup fails closed instead of dropping or corrupting HTML.',
    'Hello <img src="chart.png" alt="Chart"> world',
    {
        supported: false,
        reason: 'Contains unsupported inline <img> markup.',
    },
);

// #62 – Extend editor presence with live participants and cursors
check(
    62,
    'resolvePagePresence',
    'Two active editors on page 401 appear in the live roster with their block cursors while an editor on page 402 is excluded.',
    {
        pageId: 401,
        now: '2026-06-14T10:05:00Z',
        staleAfterMs: 30000,
        events: [
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                blockId: 'blk-1',
                offset: 8,
                timestamp: '2026-06-14T10:04:50Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'cursor',
                blockId: 'blk-2',
                offset: 3,
                timestamp: '2026-06-14T10:04:55Z',
            },
            {
                pageId: 402,
                sessionId: 'sess-priya',
                userId: 13,
                name: 'Priya Nair',
                type: 'cursor',
                blockId: 'blk-1',
                offset: 0,
                timestamp: '2026-06-14T10:04:58Z',
            },
        ],
    },
    {
        pageId: 401,
        participants: [
            { userId: 11, name: 'Maya Lin', sessionId: 'sess-maya', blockId: 'blk-1', offset: 8 },
            { userId: 12, name: 'Devon Brooks', sessionId: 'sess-devon', blockId: 'blk-2', offset: 3 },
        ],
    },
);

check(
    62,
    'resolvePagePresence',
    "Moving Maya's cursor from block 1 to block 3 updates her indicator in place while keeping Devon on block 2.",
    {
        pageId: 401,
        now: '2026-06-14T10:05:10Z',
        staleAfterMs: 30000,
        events: [
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                blockId: 'blk-1',
                offset: 8,
                timestamp: '2026-06-14T10:04:50Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'cursor',
                blockId: 'blk-2',
                offset: 3,
                timestamp: '2026-06-14T10:04:55Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                blockId: 'blk-3',
                offset: 14,
                timestamp: '2026-06-14T10:05:06Z',
            },
        ],
    },
    {
        pageId: 401,
        participants: [
            { userId: 11, name: 'Maya Lin', sessionId: 'sess-maya', blockId: 'blk-3', offset: 14 },
            { userId: 12, name: 'Devon Brooks', sessionId: 'sess-devon', blockId: 'blk-2', offset: 3 },
        ],
    },
);

check(
    62,
    'resolvePagePresence',
    'Devon leaving page 401 immediately removes his cursor from the live roster while Maya remains active.',
    {
        pageId: 401,
        now: '2026-06-14T10:05:10Z',
        staleAfterMs: 30000,
        events: [
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                blockId: 'blk-1',
                offset: 8,
                timestamp: '2026-06-14T10:05:02Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'cursor',
                blockId: 'blk-2',
                offset: 3,
                timestamp: '2026-06-14T10:04:55Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'leave',
                blockId: null,
                offset: null,
                timestamp: '2026-06-14T10:05:04Z',
            },
        ],
    },
    {
        pageId: 401,
        participants: [{ userId: 11, name: 'Maya Lin', sessionId: 'sess-maya', blockId: 'blk-1', offset: 8 }],
    },
);

check(
    62,
    'resolvePagePresence',
    "Maya's cursor heartbeat older than 30 seconds expires from the page 401 roster while active Devon remains.",
    {
        pageId: 401,
        now: '2026-06-14T10:05:35Z',
        staleAfterMs: 30000,
        events: [
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                blockId: 'blk-1',
                offset: 8,
                timestamp: '2026-06-14T10:04:50Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'cursor',
                blockId: 'blk-2',
                offset: 3,
                timestamp: '2026-06-14T10:05:30Z',
            },
        ],
    },
    {
        pageId: 401,
        participants: [
            { userId: 12, name: 'Devon Brooks', sessionId: 'sess-devon', blockId: 'blk-2', offset: 3 },
        ],
    },
);

check(
    62,
    'resolvePagePresence',
    'An Edit together writer transitions from viewing to editing across blocks while a reader stays viewing without a block cursor.',
    {
        pageId: 401,
        now: '2026-06-14T10:05:20Z',
        staleAfterMs: 30000,
        events: [
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'heartbeat',
                mode: 'viewing',
                blockId: 'blk-stale',
                offset: 4,
                timestamp: '2026-06-14T10:05:00Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'heartbeat',
                mode: 'viewing',
                blockId: 'blk-1',
                offset: 2,
                timestamp: '2026-06-14T10:05:05Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                mode: 'editing',
                blockId: 'blk-1',
                offset: 13,
                timestamp: '2026-06-14T10:05:10Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                mode: 'editing',
                blockId: 'blk-2',
                offset: 0,
                timestamp: '2026-06-14T10:05:15Z',
            },
        ],
    },
    {
        pageId: 401,
        participants: [
            { userId: 11, name: 'Maya Lin', sessionId: 'sess-maya', mode: 'editing', blockId: 'blk-2', offset: 0 },
            { userId: 12, name: 'Devon Brooks', sessionId: 'sess-devon', mode: 'viewing', blockId: null, offset: null },
        ],
    },
);

check(
    62,
    'resolvePagePresence',
    'Closing Edit together transitions the writer back to viewing and clears their block cursor while revocation removes lost access.',
    {
        pageId: 401,
        now: '2026-06-14T10:05:25Z',
        staleAfterMs: 30000,
        events: [
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'cursor',
                mode: 'editing',
                blockId: 'blk-2',
                offset: 6,
                timestamp: '2026-06-14T10:05:10Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-maya',
                userId: 11,
                name: 'Maya Lin',
                type: 'heartbeat',
                mode: 'viewing',
                timestamp: '2026-06-14T10:05:18Z',
            },
            {
                pageId: 401,
                sessionId: 'sess-devon',
                userId: 12,
                name: 'Devon Brooks',
                type: 'cursor',
                mode: 'editing',
                blockId: 'blk-1',
                offset: 3,
                timestamp: '2026-06-14T10:05:12Z',
            },
            {
                pageId: 401,
                userId: 12,
                type: 'revoke',
                timestamp: '2026-06-14T10:05:20Z',
            },
        ],
    },
    {
        pageId: 401,
        participants: [
            { userId: 11, name: 'Maya Lin', sessionId: 'sess-maya', mode: 'viewing', blockId: null, offset: null },
        ],
    },
);

// #63 – Verify threaded comments on a page
const discussionEntries = [
    {
        id: 'c-1',
        pageId: 601,
        parentId: null,
        visibility: 'public',
        authorId: 21,
        authorName: 'Alice Kim',
        body: 'Should we include the migration dates here?',
        createdAt: '2026-06-15T09:00:00Z',
    },
    {
        id: 'c-2',
        pageId: 601,
        parentId: 'c-1',
        visibility: 'public',
        authorId: 22,
        authorName: 'Ben Ortiz',
        body: 'Yes, I will add the June 20 cutoff.',
        createdAt: '2026-06-15T09:15:00Z',
    },
    {
        id: 'n-1',
        pageId: 601,
        parentId: null,
        visibility: 'editorial_note',
        authorId: 22,
        authorName: 'Ben Ortiz',
        body: 'Hold legal signoff before publishing.',
        createdAt: '2026-06-15T09:20:00Z',
    },
];

check(
    63,
    'buildPageDiscussion',
    "Reader view of page 601 nests Ben Ortiz's reply under Alice Kim's comment and hides private editorial notes.",
    { pageId: 601, discussionEnabled: true, viewerRole: 'reader', entries: discussionEntries },
    {
        pageId: 601,
        canPostPublicComment: true,
        publicThreads: [
            {
                id: 'c-1',
                authorId: 21,
                authorName: 'Alice Kim',
                body: 'Should we include the migration dates here?',
                createdAt: '2026-06-15T09:00:00Z',
                replies: [
                    {
                        id: 'c-2',
                        authorId: 22,
                        authorName: 'Ben Ortiz',
                        body: 'Yes, I will add the June 20 cutoff.',
                        createdAt: '2026-06-15T09:15:00Z',
                    },
                ],
            },
        ],
        editorialNotes: [],
    },
);

check(
    63,
    'buildPageDiscussion',
    'Editor view of page 601 displays the public comment thread and keeps the private editorial note in a separate list.',
    { pageId: 601, discussionEnabled: true, viewerRole: 'editor', entries: discussionEntries },
    {
        pageId: 601,
        canPostPublicComment: true,
        publicThreads: [
            {
                id: 'c-1',
                authorId: 21,
                authorName: 'Alice Kim',
                body: 'Should we include the migration dates here?',
                createdAt: '2026-06-15T09:00:00Z',
                replies: [
                    {
                        id: 'c-2',
                        authorId: 22,
                        authorName: 'Ben Ortiz',
                        body: 'Yes, I will add the June 20 cutoff.',
                        createdAt: '2026-06-15T09:15:00Z',
                    },
                ],
            },
        ],
        editorialNotes: [
            {
                id: 'n-1',
                authorId: 22,
                authorName: 'Ben Ortiz',
                body: 'Hold legal signoff before publishing.',
                createdAt: '2026-06-15T09:20:00Z',
                replies: [],
            },
        ],
    },
);

check(
    63,
    'buildPageDiscussion',
    'Disabling discussion on page 601 turns off public commenting while keeping page 601 editorial notes and excluding page 602 comments.',
    {
        pageId: 601,
        discussionEnabled: false,
        viewerRole: 'editor',
        entries: [
            {
                id: 'c-9',
                pageId: 602,
                parentId: null,
                visibility: 'public',
                authorId: 21,
                authorName: 'Alice Kim',
                body: 'Comment on another page.',
                createdAt: '2026-06-15T09:05:00Z',
            },
            {
                id: 'n-1',
                pageId: 601,
                parentId: null,
                visibility: 'editorial_note',
                authorId: 22,
                authorName: 'Ben Ortiz',
                body: 'Hold legal signoff before publishing.',
                createdAt: '2026-06-15T09:20:00Z',
            },
        ],
    },
    {
        pageId: 601,
        canPostPublicComment: false,
        publicThreads: [],
        editorialNotes: [
            {
                id: 'n-1',
                authorId: 22,
                authorName: 'Ben Ortiz',
                body: 'Hold legal signoff before publishing.',
                createdAt: '2026-06-15T09:20:00Z',
                replies: [],
            },
        ],
    },
);

check(
    63,
    'describeCommentAvailability',
    'Draft page with comments closed gives editors a clear explanation and actions to enable comments or use private notes (#378).',
    {
        commentsOpen: false,
        canComment: true,
        canEdit: true,
        postStatus: 'draft',
        commentCount: 0,
    },
    {
        state: 'closed_can_enable',
        canPost: false,
        canEnableComments: true,
        canSwitchToNotes: true,
        hasComments: false,
        reason: 'Comments are turned off on this draft. Enable comments to start a discussion, or use Private notes for editor-only feedback.',
    },
);

check(
    63,
    'describeCommentAvailability',
    'Draft page with comments closed explains unavailability to a non-editor commenter without exposing editor controls (#378).',
    {
        commentsOpen: false,
        canComment: true,
        canEdit: false,
        postStatus: 'draft',
        commentCount: 0,
    },
    {
        state: 'closed_readonly',
        canPost: false,
        canEnableComments: false,
        canSwitchToNotes: false,
        hasComments: false,
        reason: 'Comments are turned off on this draft. Ask an editor to enable comments before posting.',
    },
);

check(
    63,
    'describeCommentAvailability',
    'View-only reader on an open page sees a read-only explanation without a composer or settings controls.',
    {
        commentsOpen: true,
        canComment: false,
        canEdit: false,
        postStatus: 'private',
        commentCount: 2,
    },
    {
        state: 'view_only',
        canPost: false,
        canEnableComments: false,
        canSwitchToNotes: false,
        hasComments: true,
        reason: 'Your current access lets you read comments, but not post new ones.',
    },
);

check(
    63,
    'describePublicCommentsAvailability',
    'Public page without a Comments block reports the theme block prerequisite while workspace discussion stays available and Notes stay editor-only.',
    {
        commentsOpen: true,
        postStatus: 'publish',
        hasCommentsBlock: false,
        isSignedIn: true,
        canRead: true,
        canEdit: false,
    },
    {
        publicThemeShowsComments: false,
        publicThemeCanSubmit: false,
        workspaceDiscussAvailable: true,
        privateNotesVisible: false,
        requiresCommentsBlock: true,
    },
);

check(
    63,
    'describePublicCommentsAvailability',
    'Public page with a Comments block allows public theme comment display and keeps private editorial notes restricted to editors.',
    {
        commentsOpen: true,
        postStatus: 'publish',
        hasCommentsBlock: true,
        isSignedIn: true,
        canRead: true,
        canEdit: true,
    },
    {
        publicThemeShowsComments: true,
        publicThemeCanSubmit: true,
        workspaceDiscussAvailable: true,
        privateNotesVisible: true,
        requiresCommentsBlock: false,
    },
);

// #64 – Verify comments anchored to selected text
check(
    64,
    'resolveAnchoredNotes',
    'Opening an unchanged paragraph as another editor resolves the note anchor to the exact selected phrase Revenue grew 18 percent.',
    {
        viewerRole: 'editor',
        block: { id: 'blk-10', text: 'Revenue grew 18 percent in Q2.' },
        editsSinceAnchor: [],
        notes: [
            {
                id: 'note-1',
                blockId: 'blk-10',
                start: 0,
                end: 23,
                quote: 'Revenue grew 18 percent',
                authorId: 31,
                body: 'Link the finance sheet for this figure.',
            },
        ],
    },
    [
        {
            id: 'note-1',
            blockId: 'blk-10',
            status: 'anchored',
            start: 0,
            end: 23,
            selectedText: 'Revenue grew 18 percent',
            authorId: 31,
            body: 'Link the finance sheet for this figure.',
        },
    ],
);

check(
    64,
    'resolveAnchoredNotes',
    'Inserting “Final draft ” before the selected phrase shifts its anchor to offsets 12–35 while preserving the quote.',
    {
        viewerRole: 'editor',
        block: { id: 'blk-10', text: 'Final draft Revenue grew 18 percent in Q2 after launch.' },
        editsSinceAnchor: [
            { type: 'insert', index: 0, text: 'Final draft ' },
            { type: 'insert', index: 41, text: ' after launch' },
        ],
        notes: [
            {
                id: 'note-1',
                blockId: 'blk-10',
                start: 0,
                end: 23,
                quote: 'Revenue grew 18 percent',
                authorId: 31,
                body: 'Link the finance sheet for this figure.',
            },
        ],
    },
    [
        {
            id: 'note-1',
            blockId: 'blk-10',
            status: 'anchored',
            start: 12,
            end: 35,
            selectedText: 'Revenue grew 18 percent',
            authorId: 31,
            body: 'Link the finance sheet for this figure.',
        },
    ],
);

check(
    64,
    'resolveAnchoredNotes',
    'Deleting the anchored phrase marks the note as orphaned without highlighting unrelated remaining text.',
    {
        viewerRole: 'editor',
        block: { id: 'blk-10', text: 'in Q2.' },
        editsSinceAnchor: [{ type: 'delete', index: 0, length: 24 }],
        notes: [
            {
                id: 'note-1',
                blockId: 'blk-10',
                start: 0,
                end: 23,
                quote: 'Revenue grew 18 percent',
                authorId: 31,
                body: 'Link the finance sheet for this figure.',
            },
        ],
    },
    [
        {
            id: 'note-1',
            blockId: 'blk-10',
            status: 'orphaned',
            start: null,
            end: null,
            selectedText: null,
            authorId: 31,
            body: 'Link the finance sheet for this figure.',
        },
    ],
);

check(
    64,
    'resolveAnchoredNotes',
    'Viewing a paragraph with anchored editorial notes as a reader returns no anchored notes.',
    {
        viewerRole: 'reader',
        block: { id: 'blk-10', text: 'Revenue grew 18 percent in Q2.' },
        editsSinceAnchor: [],
        notes: [
            {
                id: 'note-1',
                blockId: 'blk-10',
                start: 0,
                end: 23,
                quote: 'Revenue grew 18 percent',
                authorId: 31,
                body: 'Link the finance sheet for this figure.',
            },
        ],
    },
    [],
);

check(
    64,
    'captureQuoteAnchor',
    'Capturing a reading-view selection trims edge whitespace and stores bounded surrounding context.',
    {
        text: 'Draft budget overview.\nFinal budget forecast for Q2.',
        start: 28,
        end: 36,
        blockId: '',
    },
    {
        quote: 'budget',
        prefix: 'Draft budget overview. Final ',
        suffix: ' forecast for Q2.',
        blockId: '',
    },
);

check(
    64,
    'resolveQuoteAnchor',
    'Resolving a saved reading quote after nearby words change locates the shifted phrase.',
    {
        text: 'Revised. Before the budget forecast.',
        anchor: {
            quote: 'budget',
            prefix: 'Before the ',
            suffix: ' forecast.',
            blockId: '',
        },
    },
    {
        status: 'anchored',
        start: 20,
        end: 26,
        selectedText: 'budget',
        matchCount: 1,
        orphaned: false,
        ambiguous: false,
    },
);

check(
    64,
    'resolveQuoteAnchor',
    'Resolving a repeated quote with surrounding context selects the intended occurrence after nearby edits.',
    {
        text: 'Revised. Draft budget overview.\nUpdated budget forecast for Q2.',
        anchor: {
            quote: 'budget',
            prefix: 'Draft budget overview. Final ',
            suffix: ' forecast for Q2.',
            blockId: '',
        },
    },
    {
        status: 'anchored',
        start: 40,
        end: 46,
        selectedText: 'budget',
        matchCount: 2,
        orphaned: false,
        ambiguous: false,
    },
);

check(
    64,
    'resolveQuoteAnchor',
    'Resolving a repeated quote without distinguishing context marks it ambiguous instead of guessing.',
    {
        text: 'First budget overview and second budget forecast.',
        anchor: {
            quote: 'budget',
            blockId: '',
        },
    },
    {
        status: 'ambiguous',
        start: null,
        end: null,
        selectedText: null,
        matchCount: 2,
        orphaned: false,
        ambiguous: true,
    },
);

check(
    64,
    'resolveQuoteAnchor',
    'Resolving a repeated quote after surrounding words change with only coincidental shared letters stays ambiguous.',
    {
        text: 'One budget dog.\nThree budget cat.',
        anchor: {
            quote: 'budget',
            prefix: 'Gamma ',
            suffix: ' delta.',
            blockId: '',
        },
    },
    {
        status: 'ambiguous',
        start: null,
        end: null,
        selectedText: null,
        matchCount: 2,
        orphaned: false,
        ambiguous: true,
    },
);

check(
    64,
    'resolveQuoteAnchor',
    'Resolving a deleted reading quote marks it orphaned with no target range.',
    {
        text: 'Audited summary approved by finance.',
        anchor: {
            quote: 'budget',
            prefix: 'Before the ',
            suffix: ' forecast.',
            blockId: '',
        },
    },
    {
        status: 'orphaned',
        start: null,
        end: null,
        selectedText: null,
        matchCount: 0,
        orphaned: true,
        ambiguous: false,
    },
);

check(
    64,
    'resolveQuoteAnchor',
    'Resolving a quote against typographic apostrophes and collapsed whitespace maps back to the live reading range.',
    {
        text: 'Team\u2019s   budget forecast.',
        anchor: {
            quote: "Team's budget",
            prefix: '',
            suffix: ' forecast.',
            blockId: '',
        },
    },
    {
        status: 'anchored',
        start: 0,
        end: 15,
        selectedText: 'Team\u2019s   budget',
        matchCount: 1,
        orphaned: false,
        ambiguous: false,
    },
);

check(
    64,
    'describeAnchorAction',
    'Reading view returns an accessible Show in page action when the anchor uniquely resolves for an editor.',
    {
        view: 'read',
        canEdit: true,
        anchor: { quote: 'budget', blockId: '', orphaned: false, ambiguous: false },
        liveResolution: { status: 'anchored' },
    },
    {
        kind: 'reader',
        label: 'Show in page',
        ariaLabel: 'Show in page: “budget”',
    },
);

check(
    64,
    'describeAnchorAction',
    'Edit view preserves the native Show in editor action when a blockId is available.',
    {
        view: 'edit',
        canEdit: true,
        anchor: { quote: 'budget', blockId: 'blk-1', orphaned: false, ambiguous: false },
        liveResolution: null,
    },
    {
        kind: 'editor',
        label: 'Show in editor',
        ariaLabel: 'Show in editor',
    },
);

check(
    64,
    'describeAnchorAction',
    'Reading view reports multiple matches with no jump action when the quote is ambiguous.',
    {
        view: 'read',
        canEdit: true,
        anchor: { quote: 'budget', blockId: '', orphaned: false, ambiguous: true },
        liveResolution: { status: 'ambiguous' },
    },
    {
        kind: 'ambiguous',
        label: ' (multiple matches)',
        ariaLabel: '',
    },
);

check(
    64,
    'describeAnchorAction',
    'Reading view reports text changed with no jump action when the quote is orphaned.',
    {
        view: 'read',
        canEdit: true,
        anchor: { quote: 'budget', blockId: '', orphaned: true, ambiguous: false },
        liveResolution: { status: 'orphaned' },
    },
    {
        kind: 'orphaned',
        label: ' (text changed)',
        ariaLabel: '',
    },
);

check(
    64,
    'describeAnchorAction',
    'Non-editors receive no anchor navigation action for private notes.',
    {
        view: 'read',
        canEdit: false,
        anchor: { quote: 'budget', blockId: '', orphaned: false, ambiguous: false },
        liveResolution: { status: 'anchored' },
    },
    null,
);

// #65 – Verify resolving and reopening discussion threads
check(
    65,
    'transitionThreadStatus',
    'Resolving note thread 1 as an editor moves it to the resolved list with both replies intact while thread 2 stays open.',
    {
        threads: [
            {
                id: 'th-1',
                anchorQuote: 'Shipping starts July 1',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [
                    { id: 'm-1', authorId: 11, body: 'Confirm July 1 with ops.' },
                    { id: 'm-2', authorId: 12, body: 'Ops confirmed July 1.' },
                ],
            },
            {
                id: 'th-2',
                anchorQuote: 'Support hours expand in August',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [{ id: 'm-3', authorId: 11, body: 'Are weekend shifts staffed?' }],
            },
        ],
        threadId: 'th-1',
        action: 'resolve',
        actorId: 12,
        actorRole: 'editor',
        timestamp: '2026-06-15T14:00:00Z',
    },
    {
        ok: true,
        error: null,
        open: [
            {
                id: 'th-2',
                anchorQuote: 'Support hours expand in August',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [{ id: 'm-3', authorId: 11, body: 'Are weekend shifts staffed?' }],
            },
        ],
        resolved: [
            {
                id: 'th-1',
                anchorQuote: 'Shipping starts July 1',
                status: 'resolved',
                resolvedBy: 12,
                resolvedAt: '2026-06-15T14:00:00Z',
                messages: [
                    { id: 'm-1', authorId: 11, body: 'Confirm July 1 with ops.' },
                    { id: 'm-2', authorId: 12, body: 'Ops confirmed July 1.' },
                ],
            },
        ],
    },
);

check(
    65,
    'transitionThreadStatus',
    'Reopening resolved thread 1 restores it to the open list with its anchor quote and replies intact while leaving thread 2 unchanged.',
    {
        threads: [
            {
                id: 'th-1',
                anchorQuote: 'Shipping starts July 1',
                status: 'resolved',
                resolvedBy: 12,
                resolvedAt: '2026-06-15T14:00:00Z',
                messages: [
                    { id: 'm-1', authorId: 11, body: 'Confirm July 1 with ops.' },
                    { id: 'm-2', authorId: 12, body: 'Ops confirmed July 1.' },
                ],
            },
            {
                id: 'th-2',
                anchorQuote: 'Support hours expand in August',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [{ id: 'm-3', authorId: 11, body: 'Are weekend shifts staffed?' }],
            },
        ],
        threadId: 'th-1',
        action: 'reopen',
        actorId: 11,
        actorRole: 'editor',
        timestamp: '2026-06-15T15:00:00Z',
    },
    {
        ok: true,
        error: null,
        open: [
            {
                id: 'th-1',
                anchorQuote: 'Shipping starts July 1',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [
                    { id: 'm-1', authorId: 11, body: 'Confirm July 1 with ops.' },
                    { id: 'm-2', authorId: 12, body: 'Ops confirmed July 1.' },
                ],
            },
            {
                id: 'th-2',
                anchorQuote: 'Support hours expand in August',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [{ id: 'm-3', authorId: 11, body: 'Are weekend shifts staffed?' }],
            },
        ],
        resolved: [],
    },
);

check(
    65,
    'transitionThreadStatus',
    'Attempting to resolve note thread 1 as a reader returns a forbidden error and leaves the open threads unchanged.',
    {
        threads: [
            {
                id: 'th-1',
                anchorQuote: 'Shipping starts July 1',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [{ id: 'm-1', authorId: 11, body: 'Confirm July 1 with ops.' }],
            },
        ],
        threadId: 'th-1',
        action: 'resolve',
        actorId: 44,
        actorRole: 'reader',
        timestamp: '2026-06-15T16:00:00Z',
    },
    {
        ok: false,
        error: 'forbidden',
        open: [
            {
                id: 'th-1',
                anchorQuote: 'Shipping starts July 1',
                status: 'open',
                resolvedBy: null,
                resolvedAt: null,
                messages: [{ id: 'm-1', authorId: 11, body: 'Confirm July 1 with ops.' }],
            },
        ],
        resolved: [],
    },
);

check(
    65,
    'resolveReopenedNoteAnchor',
    'Reopening a core Note whose native marker still survives prefers the core anchor without re-marking.',
    {
        coreMarker: { quote: 'deadline', blockRef: 'core-block:0', start: 8, end: 16 },
        preservedAnchor: { quote: 'deadline', prefix: 'Confirm ', suffix: ' with ops.', blockRef: 'core-block:0' },
        blockText: 'Confirm deadline with ops.',
    },
    {
        source: 'core',
        status: 'anchored',
        quote: 'deadline',
        blockRef: 'core-block:0',
        start: 8,
        end: 16,
        shouldRestoreMarker: false,
    },
);

check(
    65,
    'resolveReopenedNoteAnchor',
    'Reopening a resolved core Note after core removed the marker restores the exact quote inside the owning block.',
    {
        coreMarker: null,
        preservedAnchor: { quote: 'deadline', prefix: 'Confirm ', suffix: ' with ops.', blockRef: 'core-block:0' },
        blockText: 'Please confirm deadline with ops.',
        documentText: 'Please confirm deadline with ops.',
    },
    {
        source: 'preserved',
        status: 'anchored',
        quote: 'deadline',
        blockRef: 'core-block:0',
        start: 15,
        end: 23,
        shouldRestoreMarker: true,
    },
);

check(
    65,
    'resolveReopenedNoteAnchor',
    'Reopening a resolved core Note after its owning block was edited marks it orphaned and never reattaches to unrelated words.',
    {
        coreMarker: null,
        preservedAnchor: { quote: 'deadline', prefix: 'Confirm ', suffix: ' with ops.', blockRef: 'core-block:0' },
        blockText: 'Confirm schedule with ops.',
        documentText: 'Confirm schedule with ops.\nAnother deadline in an unrelated paragraph.',
    },
    {
        source: 'preserved',
        status: 'orphaned',
        quote: 'deadline',
        blockRef: 'core-block:0',
        start: null,
        end: null,
        shouldRestoreMarker: false,
    },
);

check(
    65,
    'resolveReopenedNoteAnchor',
    'Reopening a resolved core Note with an ambiguous repeated phrase without distinguishing context does not reattach.',
    {
        coreMarker: null,
        preservedAnchor: { quote: 'budget', prefix: '', suffix: '', blockRef: 'core-block:0' },
        blockText: 'Draft budget and final budget.',
    },
    {
        source: 'preserved',
        status: 'ambiguous',
        quote: 'budget',
        blockRef: 'core-block:0',
        start: null,
        end: null,
        shouldRestoreMarker: false,
    },
);

// #66 – Extend inline mentions to people, pages and dates
check(
    66,
    'suggestInlineMentions',
    'Querying mar in the inline mention picker suggests Marco Silva and accessible page Marketing Plan while excluding inaccessible page Margin Targets.',
    {
        viewerId: 11,
        today: '2026-06-15',
        query: 'mar',
        people: [
            { id: 21, name: 'Marco Silva', handle: 'marco' },
            { id: 22, name: 'Elena Rostova', handle: 'elena' },
        ],
        pages: [
            { id: 701, title: 'Marketing Plan', slug: 'marketing-plan', allowedUserIds: [11, 21] },
            { id: 702, title: 'Margin Targets', slug: 'margin-targets', allowedUserIds: [22] },
        ],
    },
    [
        { kind: 'person', id: 21, label: 'Marco Silva', value: '@marco' },
        { kind: 'page', id: 701, label: 'Marketing Plan', value: '/pages/marketing-plan' },
    ],
);

check(
    66,
    'suggestInlineMentions',
    'Querying tomorrow in the inline mention picker on 2026-06-15 suggests the unambiguous calendar date 2026-06-16.',
    {
        viewerId: 11,
        today: '2026-06-15',
        query: 'tomorrow',
        people: [{ id: 21, name: 'Marco Silva', handle: 'marco' }],
        pages: [{ id: 701, title: 'Marketing Plan', slug: 'marketing-plan', allowedUserIds: [11, 21] }],
    },
    [{ kind: 'date', id: '2026-06-16', label: '2026-06-16', value: '2026-06-16' }],
);

check(
    66,
    'resolveInlineMentions',
    'Reopening a paragraph as authorized viewer 11 resolves Marco Silva, Q3 Marketing Plan and calendar date 2026-06-16.',
    {
        viewerId: 11,
        mentions: [
            { kind: 'person', id: 21 },
            { kind: 'page', id: 701 },
            { kind: 'date', isoDate: '2026-06-16' },
        ],
        people: [{ id: 21, name: 'Marco Silva', handle: 'marco' }],
        pages: [{ id: 701, title: 'Q3 Marketing Plan', slug: 'marketing-plan', allowedUserIds: [11, 21] }],
    },
    [
        { kind: 'person', id: 21, accessible: true, label: 'Marco Silva', href: '/users/marco' },
        {
            kind: 'page',
            id: 701,
            accessible: true,
            label: 'Q3 Marketing Plan',
            href: '/pages/marketing-plan',
        },
        { kind: 'date', id: '2026-06-16', accessible: true, label: '2026-06-16', href: null },
    ],
);

check(
    66,
    'resolveInlineMentions',
    'Reopening the paragraph as viewer 99 without access to page 701 masks the private page title and link while resolving person and date mentions.',
    {
        viewerId: 99,
        mentions: [
            { kind: 'person', id: 21 },
            { kind: 'page', id: 701 },
            { kind: 'date', isoDate: '2026-06-16' },
        ],
        people: [{ id: 21, name: 'Marco Silva', handle: 'marco' }],
        pages: [{ id: 701, title: 'Q3 Marketing Plan', slug: 'marketing-plan', allowedUserIds: [11, 21] }],
    },
    [
        { kind: 'person', id: 21, accessible: true, label: 'Marco Silva', href: '/users/marco' },
        { kind: 'page', id: 701, accessible: false, label: 'Restricted page', href: null },
        { kind: 'date', id: '2026-06-16', accessible: true, label: '2026-06-16', href: null },
    ],
);

check(
    66,
    'extractInlineMentionTrigger',
    'Typing a multiword relative date keeps the inline mention trigger open through supported spaces.',
    'Ship by @next monday',
    { query: 'next monday', start: 8, end: 20 },
);

check(
    66,
    'extractInlineMentionTrigger',
    'Typing an in-progress spaced date prefix keeps the inline trigger open for suggestions.',
    'Ship by @next ',
    { query: 'next ', start: 8, end: 14 },
);

check(
    66,
    'extractInlineMentionTrigger',
    'Typing ordinary prose after a space closes the inline mention trigger.',
    'Ask @marco please',
    null,
);

check(
    66,
    'suggestMentionDates',
    'Querying next week on 2026-12-21 suggests canonical calendar date 2026-12-28.',
    { query: 'next week', today: '2026-12-21' },
    [{ kind: 'date', id: '2026-12-28', label: '2026-12-28', value: '2026-12-28', hint: 'Next week' }],
);

check(
    66,
    'suggestInlineMentions',
    'Private-note mention suggestions exclude ineligible readers and include editors only.',
    {
        viewerId: 11,
        today: '2026-12-21',
        query: '',
        scope: 'note',
        people: [
            { id: 21, name: 'Marco Silva', handle: 'marco', canEdit: true },
            { id: 22, name: 'Riley Reader', handle: 'riley', canEdit: false },
        ],
        pages: [],
    },
    [{ kind: 'person', id: 21, label: 'Marco Silva', value: '@marco' }],
);

check(
    66,
    'resolveInlineMentions',
    'Granting viewer 99 access to private page 701 resolves its title and link consistently with discussion mentions.',
    {
        viewerId: 99,
        mentions: [{ kind: 'page', id: 701 }],
        people: [],
        pages: [{ id: 701, title: 'Q3 Marketing Plan', slug: 'marketing-plan', allowedUserIds: [11], grantedUserIds: [99] }],
    },
    [{ kind: 'page', id: 701, accessible: true, label: 'Q3 Marketing Plan', href: '/pages/marketing-plan' }],
);

check(
    66,
    'planBodyMentionNotifications',
    'New body person mentions notify eligible recipients once while skipping self, ineligible readers and duplicate saves.',
    {
        actorId: 1,
        currentMentionIds: [1, 2, 2, 3, 4],
        previouslyNotifiedIds: [4],
        eligibleReaderIds: [1, 2, 4],
    },
    {
        notifyUserIds: [2],
        nextNotifiedIds: [4, 2],
    },
);

// #67 – Extend mention and reply notifications to thread participants
check(
    67,
    'planThreadNotifications',
    'Priya replying to thread 40 and mentioning participant Devon notifies Maya of the reply and sends Devon one deduplicated mention alert without notifying Priya.',
    {
        page: { id: 801, slug: 'q3-roadmap', title: 'Q3 Roadmap', allowedUserIds: [11, 12, 13] },
        thread: { id: 'th-40', participantIds: [11, 12] },
        event: {
            id: 'evt-901',
            type: 'reply',
            actorId: 13,
            mentionedUserIds: [12],
            excerpt: 'Can @devon confirm the launch window?',
        },
    },
    [
        {
            recipientId: 11,
            pageId: 801,
            threadId: 'th-40',
            reason: 'reply',
            href: '/pages/q3-roadmap#thread-th-40',
            excerpt: 'Can @devon confirm the launch window?',
        },
        {
            recipientId: 12,
            pageId: 801,
            threadId: 'th-40',
            reason: 'mention',
            href: '/pages/q3-roadmap#thread-th-40',
            excerpt: 'Can @devon confirm the launch window?',
        },
    ],
);

check(
    67,
    'planThreadNotifications',
    'Mentioning Devon twice in a new comment by Maya produces a single mention alert pointing directly to thread 41.',
    {
        page: { id: 801, slug: 'q3-roadmap', title: 'Q3 Roadmap', allowedUserIds: [11, 12] },
        thread: { id: 'th-41', participantIds: [11] },
        event: {
            id: 'evt-902',
            type: 'comment',
            actorId: 11,
            mentionedUserIds: [12, 12],
            excerpt: 'Looping in @devon for dates and @devon for owners.',
        },
    },
    [
        {
            recipientId: 12,
            pageId: 801,
            threadId: 'th-41',
            reason: 'mention',
            href: '/pages/q3-roadmap#thread-th-41',
            excerpt: 'Looping in @devon for dates and @devon for owners.',
        },
    ],
);

check(
    67,
    'planThreadNotifications',
    'Former thread participant Maya who lost access to Q3 Roadmap receives no alert or private excerpt when Priya replies and mentions her.',
    {
        page: { id: 801, slug: 'q3-roadmap', title: 'Q3 Roadmap', allowedUserIds: [12, 13] },
        thread: { id: 'th-40', participantIds: [11, 12] },
        event: {
            id: 'evt-903',
            type: 'reply',
            actorId: 13,
            mentionedUserIds: [11],
            excerpt: 'Updated private budget notes for @maya.',
        },
    },
    [
        {
            recipientId: 12,
            pageId: 801,
            threadId: 'th-40',
            reason: 'reply',
            href: '/pages/q3-roadmap#thread-th-40',
            excerpt: 'Updated private budget notes for @maya.',
        },
    ],
);

// #68 – Add a personal inbox for updates across pages
check(
    68,
    'buildPersonalInbox',
    "Maya's personal inbox combines her mention on Q3 Roadmap and reply on Support Runbook newest first, flags unread status and excludes Devon's updates.",
    {
        viewerId: 11,
        accessiblePageIds: [801, 802],
        readUpdateIds: ['upd-1'],
        updates: [
            {
                id: 'upd-1',
                recipientId: 11,
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-1',
                reason: 'mention',
                excerpt: 'Please review the timeline.',
                href: '/pages/q3-roadmap#thread-th-1',
                createdAt: '2026-06-15T08:00:00Z',
            },
            {
                id: 'upd-2',
                recipientId: 11,
                pageId: 802,
                pageTitle: 'Support Runbook',
                threadId: 'th-9',
                reason: 'reply',
                excerpt: 'Escalation rota is updated.',
                href: '/pages/support-runbook#thread-th-9',
                createdAt: '2026-06-15T09:30:00Z',
            },
            {
                id: 'upd-3',
                recipientId: 12,
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-2',
                reason: 'mention',
                excerpt: 'Devon private note.',
                href: '/pages/q3-roadmap#thread-th-2',
                createdAt: '2026-06-15T09:45:00Z',
            },
        ],
    },
    {
        viewerId: 11,
        unreadCount: 1,
        items: [
            {
                id: 'upd-2',
                pageId: 802,
                pageTitle: 'Support Runbook',
                threadId: 'th-9',
                reason: 'reply',
                excerpt: 'Escalation rota is updated.',
                href: '/pages/support-runbook#thread-th-9',
                createdAt: '2026-06-15T09:30:00Z',
                read: false,
            },
            {
                id: 'upd-1',
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-1',
                reason: 'mention',
                excerpt: 'Please review the timeline.',
                href: '/pages/q3-roadmap#thread-th-1',
                createdAt: '2026-06-15T08:00:00Z',
                read: true,
            },
        ],
    },
);

check(
    68,
    'buildPersonalInbox',
    "Revoking Maya's access to Support Runbook removes that page update from her personal inbox and drops her unread count to zero.",
    {
        viewerId: 11,
        accessiblePageIds: [801],
        readUpdateIds: ['upd-1'],
        updates: [
            {
                id: 'upd-1',
                recipientId: 11,
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-1',
                reason: 'mention',
                excerpt: 'Please review the timeline.',
                href: '/pages/q3-roadmap#thread-th-1',
                createdAt: '2026-06-15T08:00:00Z',
            },
            {
                id: 'upd-2',
                recipientId: 11,
                pageId: 802,
                pageTitle: 'Support Runbook',
                threadId: 'th-9',
                reason: 'reply',
                excerpt: 'Escalation rota is updated.',
                href: '/pages/support-runbook#thread-th-9',
                createdAt: '2026-06-15T09:30:00Z',
            },
        ],
    },
    {
        viewerId: 11,
        unreadCount: 0,
        items: [
            {
                id: 'upd-1',
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-1',
                reason: 'mention',
                excerpt: 'Please review the timeline.',
                href: '/pages/q3-roadmap#thread-th-1',
                createdAt: '2026-06-15T08:00:00Z',
                read: true,
            },
        ],
    },
);

check(
    68,
    'buildPersonalInbox',
    "Devon's personal inbox shows only his own Q3 Roadmap mention and hides Maya's updates on shared pages.",
    {
        viewerId: 12,
        accessiblePageIds: [801, 802],
        readUpdateIds: [],
        updates: [
            {
                id: 'upd-1',
                recipientId: 11,
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-1',
                reason: 'mention',
                excerpt: 'Please review the timeline.',
                href: '/pages/q3-roadmap#thread-th-1',
                createdAt: '2026-06-15T08:00:00Z',
            },
            {
                id: 'upd-3',
                recipientId: 12,
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-2',
                reason: 'mention',
                excerpt: 'Devon private note.',
                href: '/pages/q3-roadmap#thread-th-2',
                createdAt: '2026-06-15T09:45:00Z',
            },
        ],
    },
    {
        viewerId: 12,
        unreadCount: 1,
        items: [
            {
                id: 'upd-3',
                pageId: 801,
                pageTitle: 'Q3 Roadmap',
                threadId: 'th-2',
                reason: 'mention',
                excerpt: 'Devon private note.',
                href: '/pages/q3-roadmap#thread-th-2',
                createdAt: '2026-06-15T09:45:00Z',
                read: false,
            },
        ],
    },
);

check(
    68,
    'markInboxUpdateRead',
    'Opening unread Support Runbook update for Maya persists its read state and returns the source thread link.',
    {
        viewerId: 11,
        updateId: 'upd-2',
        updates: [
            { id: 'upd-1', recipientId: 11, pageId: 801, href: '/pages/q3-roadmap#thread-th-1' },
            { id: 'upd-2', recipientId: 11, pageId: 802, href: '/pages/support-runbook#thread-th-9' },
        ],
        readUpdateIds: ['upd-1'],
    },
    { readUpdateIds: ['upd-1', 'upd-2'], openedHref: '/pages/support-runbook#thread-th-9' },
);

check(
    68,
    'markInboxUpdateRead',
    "Devon attempting to open Maya's Support Runbook update leaves his read list unchanged and returns no link.",
    {
        viewerId: 12,
        updateId: 'upd-2',
        updates: [{ id: 'upd-2', recipientId: 11, pageId: 802, href: '/pages/support-runbook#thread-th-9' }],
        readUpdateIds: [],
    },
    { readUpdateIds: [], openedHref: null },
);

// #69 – Verify email delivery for important discussion alerts
const mailRecipients = [
    { id: 11, name: 'Maya Lin', email: 'maya@example.com', role: 'editor', emailOptIn: true },
    { id: 12, name: 'Devon Brooks', email: 'devon@example.com', role: 'editor', emailOptIn: true },
    { id: 13, name: 'Priya Nair', email: 'priya@example.com', role: 'editor', emailOptIn: true },
];

check(
    69,
    'buildDiscussionEmails',
    "Adding a note to Maya's public page and mentioning eligible editor Priya queues emails with thread links and previews for Maya and Priya only.",
    {
        baseUrl: 'https://docs.example.org',
        settings: {
            emailDeliveryEnabled: true,
            notifyAuthorOnNewNote: true,
            notifyOnMention: true,
            notifyParticipantsOnReply: true,
        },
        page: {
            id: 901,
            title: 'Release Handbook',
            slug: 'release-handbook',
            authorId: 11,
            visibility: 'public',
            allowedUserIds: [11, 12, 13],
        },
        users: mailRecipients,
        event: {
            type: 'new_note',
            threadId: 'th-55',
            actorId: 12,
            mentionedUserIds: [13],
            participantIds: [12],
            body: 'Please verify the rollout checklist before Friday.',
        },
    },
    [
        {
            recipientId: 11,
            to: 'maya@example.com',
            reason: 'page_author',
            threadUrl: 'https://docs.example.org/pages/release-handbook#thread-th-55',
            bodyPreview: 'Please verify the rollout checklist before Friday.',
        },
        {
            recipientId: 13,
            to: 'priya@example.com',
            reason: 'mention',
            threadUrl: 'https://docs.example.org/pages/release-handbook#thread-th-55',
            bodyPreview: 'Please verify the rollout checklist before Friday.',
        },
    ],
);

check(
    69,
    'buildDiscussionEmails',
    'Replying on private page Security Review emails eligible Maya and mentioned Devon without restricted body text and excludes unauthorized Samira.',
    {
        baseUrl: 'https://docs.example.org',
        settings: {
            emailDeliveryEnabled: true,
            notifyAuthorOnNewNote: true,
            notifyOnMention: true,
            notifyParticipantsOnReply: true,
        },
        page: {
            id: 902,
            title: 'Security Review',
            slug: 'security-review',
            authorId: 11,
            visibility: 'private',
            allowedUserIds: [11, 12, 13],
        },
        users: [
            { id: 11, name: 'Maya Lin', email: 'maya@example.com', role: 'editor', emailOptIn: true },
            { id: 12, name: 'Devon Brooks', email: 'devon@example.com', role: 'editor', emailOptIn: true },
            { id: 13, name: 'Priya Nair', email: 'priya@example.com', role: 'editor', emailOptIn: true },
            { id: 14, name: 'Samira Cho', email: 'samira@example.com', role: 'subscriber', emailOptIn: true },
        ],
        event: {
            type: 'reply',
            threadId: 'th-56',
            actorId: 13,
            mentionedUserIds: [12, 14],
            participantIds: [11, 12],
            body: 'Rotate the production signing key after the audit.',
        },
    },
    [
        {
            recipientId: 11,
            to: 'maya@example.com',
            reason: 'reply',
            threadUrl: 'https://docs.example.org/pages/security-review#thread-th-56',
            bodyPreview: null,
        },
        {
            recipientId: 12,
            to: 'devon@example.com',
            reason: 'mention',
            threadUrl: 'https://docs.example.org/pages/security-review#thread-th-56',
            bodyPreview: null,
        },
    ],
);

check(
    69,
    'buildDiscussionEmails',
    'Replying without mentions when reply notifications are turned off sends no emails to thread participants.',
    {
        baseUrl: 'https://docs.example.org',
        settings: {
            emailDeliveryEnabled: true,
            notifyAuthorOnNewNote: true,
            notifyOnMention: true,
            notifyParticipantsOnReply: false,
        },
        page: {
            id: 901,
            title: 'Release Handbook',
            slug: 'release-handbook',
            authorId: 11,
            visibility: 'public',
            allowedUserIds: [11, 12, 13],
        },
        users: mailRecipients,
        event: {
            type: 'reply',
            threadId: 'th-55',
            actorId: 13,
            mentionedUserIds: [],
            participantIds: [11, 12],
            body: 'Updated the staging verification step.',
        },
    },
    [],
);

check(
    69,
    'buildDiscussionEmails',
    'Disabling email delivery globally suppresses alert emails even when a new note mentions an eligible editor.',
    {
        baseUrl: 'https://docs.example.org',
        settings: {
            emailDeliveryEnabled: false,
            notifyAuthorOnNewNote: true,
            notifyOnMention: true,
            notifyParticipantsOnReply: true,
        },
        page: {
            id: 901,
            title: 'Release Handbook',
            slug: 'release-handbook',
            authorId: 11,
            visibility: 'public',
            allowedUserIds: [11, 12, 13],
        },
        users: mailRecipients,
        event: {
            type: 'new_note',
            threadId: 'th-55',
            actorId: 12,
            mentionedUserIds: [13],
            participantIds: [12],
            body: 'Please verify the rollout checklist before Friday.',
        },
    },
    [],
);
