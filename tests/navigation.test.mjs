import assert from 'node:assert/strict';
import { test } from 'node:test';
import { casesFor } from './support/unit.mjs';

const check = casesFor('navigation');

// #29 – Persistent workspace sidebar
check(
    29,
    'buildWorkspaceSidebar',
    'Collapsing Engineering while reading Design Brief hides Engineering children, keeps Design expanded, and preserves Design Brief as the active page.',
    {
        viewerId: 'alice',
        activePageId: 'page-design-brief',
        togglePageId: 'page-eng',
        pages: [
            { id: 'page-eng', title: 'Engineering', parentId: null, readers: ['alice', 'ben'] },
            { id: 'page-api', title: 'API Guide', parentId: 'page-eng', readers: ['alice', 'ben'] },
            { id: 'page-design', title: 'Design', parentId: null, readers: ['alice', 'ben'] },
            {
                id: 'page-design-brief',
                title: 'Design Brief',
                parentId: 'page-design',
                readers: ['alice', 'ben'],
            },
        ],
        savedStates: {
            alice: { expandedIds: ['page-eng', 'page-design'] },
            ben: { expandedIds: ['page-eng'] },
        },
    },
    {
        activePageId: 'page-design-brief',
        expandedIds: ['page-design'],
        nodes: [
            {
                id: 'page-eng',
                title: 'Engineering',
                active: false,
                expanded: false,
                hasChildren: true,
                children: [],
            },
            {
                id: 'page-design',
                title: 'Design',
                active: false,
                expanded: true,
                hasChildren: true,
                children: [
                    {
                        id: 'page-design-brief',
                        title: 'Design Brief',
                        active: true,
                        expanded: false,
                        hasChildren: false,
                        children: [],
                    },
                ],
            },
        ],
    },
);

check(
    29,
    'buildWorkspaceSidebar',
    'Navigating to nested page Rollout Checklist expands its collapsed ancestors Engineering and Q2 Launch so the active page remains visible in the tree.',
    {
        viewerId: 'alice',
        activePageId: 'page-rollout',
        togglePageId: null,
        pages: [
            { id: 'page-eng', title: 'Engineering', parentId: null, readers: ['alice', 'ben'] },
            { id: 'page-q2', title: 'Q2 Launch', parentId: 'page-eng', readers: ['alice', 'ben'] },
            {
                id: 'page-rollout',
                title: 'Rollout Checklist',
                parentId: 'page-q2',
                readers: ['alice', 'ben'],
            },
        ],
        savedStates: { alice: { expandedIds: [] } },
    },
    {
        activePageId: 'page-rollout',
        expandedIds: ['page-eng', 'page-q2'],
        nodes: [
            {
                id: 'page-eng',
                title: 'Engineering',
                active: false,
                expanded: true,
                hasChildren: true,
                children: [
                    {
                        id: 'page-q2',
                        title: 'Q2 Launch',
                        active: false,
                        expanded: true,
                        hasChildren: true,
                        children: [
                            {
                                id: 'page-rollout',
                                title: 'Rollout Checklist',
                                active: true,
                                expanded: false,
                                hasChildren: false,
                                children: [],
                            },
                        ],
                    },
                ],
            },
        ],
    },
);

check(
    29,
    'buildWorkspaceSidebar',
    'Ben’s saved tree opens Operations, collapses Engineering and hides Executive Plan and Alice’s private notes.',
    {
        viewerId: 'ben',
        activePageId: null,
        togglePageId: null,
        pages: [
            { id: 'page-eng', title: 'Engineering', parentId: null, readers: ['alice', 'ben'] },
            { id: 'page-api', title: 'API Guide', parentId: 'page-eng', readers: ['alice', 'ben'] },
            { id: 'page-ops', title: 'Operations', parentId: null, readers: ['alice', 'ben'] },
            { id: 'page-runbook', title: 'Runbook', parentId: 'page-ops', readers: ['alice', 'ben'] },
            {
                id: 'page-alice-notes',
                title: 'Alice Private Notes',
                parentId: 'page-ops',
                readers: ['alice'],
            },
            { id: 'page-exec', title: 'Executive Plan', parentId: null, readers: ['alice'] },
        ],
        savedStates: {
            alice: { expandedIds: ['page-eng', 'page-exec'] },
            ben: { expandedIds: ['page-ops', 'page-exec'] },
        },
    },
    {
        activePageId: null,
        expandedIds: ['page-ops'],
        nodes: [
            {
                id: 'page-eng',
                title: 'Engineering',
                active: false,
                expanded: false,
                hasChildren: true,
                children: [],
            },
            {
                id: 'page-ops',
                title: 'Operations',
                active: false,
                expanded: true,
                hasChildren: true,
                children: [
                    {
                        id: 'page-runbook',
                        title: 'Runbook',
                        active: false,
                        expanded: false,
                        hasChildren: false,
                        children: [],
                    },
                ],
            },
        ],
    },
);

// #30 – Separate personal and shared sidebar sections
check(
    30,
    'partitionSidebarSections',
    'Partitioning the sidebar for Alice places her private Draft Memo in the personal section, places Q3 Launch in the shared section, and omits Ben Scratchpad.',
    {
        viewerId: 'alice',
        pages: [
            { id: 'page-draft', title: 'Draft Memo', ownerId: 'alice', sharedWith: [] },
            { id: 'page-launch', title: 'Q3 Launch', ownerId: 'alice', sharedWith: ['ben'] },
            { id: 'page-scratch', title: 'Ben Scratchpad', ownerId: 'ben', sharedWith: [] },
        ],
    },
    {
        personal: [{ id: 'page-draft', title: 'Draft Memo' }],
        shared: [{ id: 'page-launch', title: 'Q3 Launch' }],
    },
);

check(
    30,
    'partitionSidebarSections',
    'After Alice shares Draft Memo with Ben, Alice sees Draft Memo move out of her personal section and into her shared section beside Q3 Launch.',
    {
        viewerId: 'alice',
        pages: [
            { id: 'page-draft', title: 'Draft Memo', ownerId: 'alice', sharedWith: ['ben'] },
            { id: 'page-launch', title: 'Q3 Launch', ownerId: 'alice', sharedWith: ['ben'] },
            { id: 'page-scratch', title: 'Ben Scratchpad', ownerId: 'ben', sharedWith: [] },
        ],
    },
    {
        personal: [],
        shared: [
            { id: 'page-draft', title: 'Draft Memo' },
            { id: 'page-launch', title: 'Q3 Launch' },
        ],
    },
);

check(
    30,
    'partitionSidebarSections',
    'After Alice shares Draft Memo with Ben, Ben sees Draft Memo and Q3 Launch in his shared section while keeping Ben Scratchpad in his personal section.',
    {
        viewerId: 'ben',
        pages: [
            { id: 'page-draft', title: 'Draft Memo', ownerId: 'alice', sharedWith: ['ben'] },
            { id: 'page-launch', title: 'Q3 Launch', ownerId: 'alice', sharedWith: ['ben'] },
            { id: 'page-scratch', title: 'Ben Scratchpad', ownerId: 'ben', sharedWith: [] },
        ],
    },
    {
        personal: [{ id: 'page-scratch', title: 'Ben Scratchpad' }],
        shared: [
            { id: 'page-draft', title: 'Draft Memo' },
            { id: 'page-launch', title: 'Q3 Launch' },
        ],
    },
);

check(
    30,
    'partitionSidebarSections',
    'After Alice revokes access to Draft Memo for Ben, Ben no longer sees Draft Memo in either section while Q3 Launch remains shared and Ben Scratchpad remains personal.',
    {
        viewerId: 'ben',
        pages: [
            { id: 'page-draft', title: 'Draft Memo', ownerId: 'alice', sharedWith: [] },
            { id: 'page-launch', title: 'Q3 Launch', ownerId: 'alice', sharedWith: ['ben'] },
            { id: 'page-scratch', title: 'Ben Scratchpad', ownerId: 'ben', sharedWith: [] },
        ],
    },
    {
        personal: [{ id: 'page-scratch', title: 'Ben Scratchpad' }],
        shared: [{ id: 'page-launch', title: 'Q3 Launch' }],
    },
);

// #31 – Personal page favorites in the sidebar
const favoriteCandidates = [
    { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false },
    { id: 'page-roadmap', title: 'Q2 Roadmap', readers: ['alice', 'ben'], deleted: false },
];

check(
    31,
    'setPageFavorite',
    'Pinning Team Handbook for Alice adds it to her favorites, returns Team Handbook ready to open, and leaves the pin on Q2 Roadmap for Ben unchanged.',
    {
        viewerId: 'alice',
        pageId: 'page-handbook',
        pinned: true,
        pages: favoriteCandidates,
        favoritesByUser: { alice: [], ben: ['page-roadmap'] },
    },
    {
        favoritesByUser: { alice: ['page-handbook'], ben: ['page-roadmap'] },
        viewerFavorites: [{ id: 'page-handbook', title: 'Team Handbook' }],
    },
);

check(
    31,
    'setPageFavorite',
    'Unpinning Team Handbook for Alice removes it from her favorites while leaving Q2 Roadmap pinned for Alice and keeping Team Handbook pinned for Ben.',
    {
        viewerId: 'alice',
        pageId: 'page-handbook',
        pinned: false,
        pages: favoriteCandidates,
        favoritesByUser: { alice: ['page-handbook', 'page-roadmap'], ben: ['page-handbook'] },
    },
    {
        favoritesByUser: { alice: ['page-roadmap'], ben: ['page-handbook'] },
        viewerFavorites: [{ id: 'page-roadmap', title: 'Q2 Roadmap' }],
    },
);

check(
    31,
    'setPageFavorite',
    'Attempting to pin restricted page Budget 2026 for Alice leaves her favorites unchanged with only Team Handbook.',
    {
        viewerId: 'alice',
        pageId: 'page-budget',
        pinned: true,
        pages: [
            { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-budget', title: 'Budget 2026', readers: ['ben'], deleted: false },
        ],
        favoritesByUser: { alice: ['page-handbook'], ben: ['page-budget'] },
    },
    {
        favoritesByUser: { alice: ['page-handbook'], ben: ['page-budget'] },
        viewerFavorites: [{ id: 'page-handbook', title: 'Team Handbook' }],
    },
);

check(
    31,
    'listFavoritePages',
    'Reopening the workspace for Alice lists her accessible pinned pages Team Handbook and Q2 Roadmap in pinned order while omitting revoked Budget 2026 and deleted Old Spec.',
    {
        viewerId: 'alice',
        pages: [
            { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-budget', title: 'Budget 2026', readers: ['ben'], deleted: false },
            { id: 'page-old', title: 'Old Spec', readers: ['alice'], deleted: true },
            { id: 'page-roadmap', title: 'Q2 Roadmap', readers: ['alice', 'ben'], deleted: false },
        ],
        favoritesByUser: {
            alice: ['page-handbook', 'page-budget', 'page-old', 'page-roadmap'],
            ben: ['page-budget'],
        },
    },
    [
        { id: 'page-handbook', title: 'Team Handbook' },
        { id: 'page-roadmap', title: 'Q2 Roadmap' },
    ],
);

check(
    31,
    'setPageFavorite',
    'Pinning readable database record Queue Row outside the page hierarchy for Alice preserves mixed favorite order, deduplicates repeats, and leaves Ben unchanged (#414).',
    {
        viewerId: 'alice',
        pageId: 'record-queue-1',
        pinned: true,
        pages: [{ id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false }],
        databases: [{ id: 'db-queue', title: 'Queue', readers: ['alice', 'ben'], deleted: false }],
        records: [
            {
                id: 'record-queue-1',
                title: 'Queue Row',
                databaseId: 'db-queue',
                readers: ['alice', 'ben'],
                deleted: false,
            },
        ],
        favoritesByUser: {
            alice: ['page-handbook', 'page-handbook'],
            ben: ['record-queue-1'],
        },
    },
    {
        favoritesByUser: {
            alice: ['page-handbook', 'record-queue-1'],
            ben: ['record-queue-1'],
        },
        viewerFavorites: [
            { id: 'page-handbook', title: 'Team Handbook' },
            { id: 'record-queue-1', title: 'Queue Row' },
        ],
    },
);

check(
    31,
    'setPageFavorite',
    'Attempting to pin a database record when parent database access is denied leaves Alice favorites unchanged (#414).',
    {
        viewerId: 'alice',
        pageId: 'record-db-denied',
        pinned: true,
        pages: [{ id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false }],
        databases: [{ id: 'db-private', title: 'Private Queue', readers: ['ben'], deleted: false }],
        records: [
            {
                id: 'record-db-denied',
                title: 'Restricted DB Row',
                databaseId: 'db-private',
                readers: ['alice', 'ben'],
                deleted: false,
            },
        ],
        favoritesByUser: {
            alice: ['page-handbook'],
            ben: ['record-db-denied'],
        },
    },
    {
        favoritesByUser: {
            alice: ['page-handbook'],
            ben: ['record-db-denied'],
        },
        viewerFavorites: [{ id: 'page-handbook', title: 'Team Handbook' }],
    },
);

check(
    31,
    'listFavoritePages',
    'Reopening the workspace for Alice resolves mixed pages and database records in pinned order while omitting duplicates, deleted records, record revocations, and database revocations (#414).',
    {
        viewerId: 'alice',
        pages: [
            { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-roadmap', title: 'Q2 Roadmap', readers: ['alice', 'ben'], deleted: false },
        ],
        databases: [
            { id: 'db-open', title: 'Shared Queue', readers: ['alice', 'ben'], deleted: false },
            { id: 'db-revoked', title: 'Revoked Queue', readers: ['ben'], deleted: false },
            { id: 'db-deleted', title: 'Deleted Queue', readers: ['alice', 'ben'], deleted: true },
        ],
        records: [
            {
                id: 'rec-ok',
                title: 'Open Ticket',
                databaseId: 'db-open',
                readers: ['alice', 'ben'],
                deleted: false,
            },
            {
                id: 'rec-revoked',
                title: 'Revoked Record Secret',
                databaseId: 'db-open',
                readers: ['ben'],
                deleted: false,
            },
            {
                id: 'rec-db-revoked',
                title: 'Revoked Database Secret',
                databaseId: 'db-revoked',
                readers: ['alice', 'ben'],
                deleted: false,
            },
            {
                id: 'rec-deleted',
                title: 'Deleted Ticket',
                databaseId: 'db-open',
                readers: ['alice', 'ben'],
                deleted: true,
            },
            {
                id: 'rec-db-deleted',
                title: 'Deleted Database Ticket',
                databaseId: 'db-deleted',
                readers: ['alice', 'ben'],
                deleted: false,
            },
        ],
        favoritesByUser: {
            alice: [
                'page-handbook',
                'rec-ok',
                'rec-ok',
                'rec-revoked',
                'rec-db-revoked',
                'rec-deleted',
                'rec-db-deleted',
                'page-roadmap',
            ],
            ben: ['rec-revoked', 'rec-db-revoked'],
        },
    },
    [
        { id: 'page-handbook', title: 'Team Handbook' },
        { id: 'rec-ok', title: 'Open Ticket' },
        { id: 'page-roadmap', title: 'Q2 Roadmap' },
    ],
);

// #32 – Personal list of recently visited pages
check(
    32,
    'recordPageVisit',
    'Revisiting Team Handbook moves it to the top of the visit history for Alice with the new timestamp without duplicating it and leaves the history for Ben untouched.',
    {
        viewerId: 'alice',
        pageId: 'page-handbook',
        visitedAt: '2026-04-10T10:15:00Z',
        maxItems: 5,
        historyByUser: {
            alice: [
                { pageId: 'page-roadmap', visitedAt: '2026-04-10T10:00:00Z' },
                { pageId: 'page-handbook', visitedAt: '2026-04-10T09:00:00Z' },
                { pageId: 'page-notes', visitedAt: '2026-04-10T08:30:00Z' },
            ],
            ben: [{ pageId: 'page-budget', visitedAt: '2026-04-10T09:45:00Z' }],
        },
    },
    {
        alice: [
            { pageId: 'page-handbook', visitedAt: '2026-04-10T10:15:00Z' },
            { pageId: 'page-roadmap', visitedAt: '2026-04-10T10:00:00Z' },
            { pageId: 'page-notes', visitedAt: '2026-04-10T08:30:00Z' },
        ],
        ben: [{ pageId: 'page-budget', visitedAt: '2026-04-10T09:45:00Z' }],
    },
);

check(
    32,
    'listRecentPages',
    'Reopening the workspace for Alice shows each of her visited pages once in most-recent-first order and excludes the separate visit history for Ben.',
    {
        viewerId: 'alice',
        pages: [
            { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-roadmap', title: 'Q2 Roadmap', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-notes', title: 'Sprint Notes', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-budget', title: 'Budget 2026', readers: ['alice', 'ben'], deleted: false },
        ],
        historyByUser: {
            alice: [
                { pageId: 'page-notes', visitedAt: '2026-04-10T08:30:00Z' },
                { pageId: 'page-handbook', visitedAt: '2026-04-10T09:00:00Z' },
                { pageId: 'page-roadmap', visitedAt: '2026-04-10T10:00:00Z' },
                { pageId: 'page-handbook', visitedAt: '2026-04-10T10:15:00Z' },
            ],
            ben: [{ pageId: 'page-budget', visitedAt: '2026-04-10T11:00:00Z' }],
        },
    },
    [
        { id: 'page-handbook', title: 'Team Handbook', visitedAt: '2026-04-10T10:15:00Z' },
        { id: 'page-roadmap', title: 'Q2 Roadmap', visitedAt: '2026-04-10T10:00:00Z' },
        { id: 'page-notes', title: 'Sprint Notes', visitedAt: '2026-04-10T08:30:00Z' },
    ],
);

check(
    32,
    'listRecentPages',
    'Listing recent pages for Alice omits deleted page Draft Spec and restricted page Board Deck while keeping readable Team Handbook and Q2 Roadmap.',
    {
        viewerId: 'alice',
        pages: [
            { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'], deleted: false },
            { id: 'page-roadmap', title: 'Q2 Roadmap', readers: ['alice'], deleted: false },
            { id: 'page-board', title: 'Board Deck', readers: ['ben'], deleted: false },
            { id: 'page-draft', title: 'Draft Spec', readers: ['alice'], deleted: true },
        ],
        historyByUser: {
            alice: [
                { pageId: 'page-handbook', visitedAt: '2026-04-10T10:15:00Z' },
                { pageId: 'page-board', visitedAt: '2026-04-10T10:10:00Z' },
                { pageId: 'page-draft', visitedAt: '2026-04-10T10:05:00Z' },
                { pageId: 'page-roadmap', visitedAt: '2026-04-10T09:00:00Z' },
            ],
        },
    },
    [
        { id: 'page-handbook', title: 'Team Handbook', visitedAt: '2026-04-10T10:15:00Z' },
        { id: 'page-roadmap', title: 'Q2 Roadmap', visitedAt: '2026-04-10T09:00:00Z' },
    ],
);

// #33 – Quick capture for notes and project tasks
check(
    33,
    'quickCaptureItem',
    'Capturing a quick note without choosing a destination saves it to the inbox while leaving draft page API Spec and project Q2 Launch untouched.',
    {
        actorId: 'alice',
        capturedAt: '2026-04-10T11:00:00Z',
        nextId: 'cap-101',
        currentPage: {
            id: 'page-spec',
            title: 'API Spec',
            draftText: 'Endpoint authentication draft',
            cursorOffset: 29,
        },
        capture: { kind: 'note', text: 'Follow up with design on empty states', projectId: null },
        inboxNotes: [
            {
                id: 'cap-100',
                text: 'Check staging logs',
                authorId: 'alice',
                createdAt: '2026-04-10T09:00:00Z',
            },
        ],
        projects: [
            {
                id: 'proj-launch',
                name: 'Q2 Launch',
                members: ['alice', 'ben'],
                tasks: [
                    {
                        id: 'task-1',
                        text: 'Publish changelog',
                        authorId: 'ben',
                        createdAt: '2026-04-09T14:00:00Z',
                    },
                ],
            },
        ],
    },
    {
        ok: true,
        error: null,
        created: {
            id: 'cap-101',
            kind: 'note',
            text: 'Follow up with design on empty states',
            projectId: null,
            authorId: 'alice',
            createdAt: '2026-04-10T11:00:00Z',
        },
        currentPage: {
            id: 'page-spec',
            title: 'API Spec',
            draftText: 'Endpoint authentication draft',
            cursorOffset: 29,
        },
        inboxNotes: [
            {
                id: 'cap-100',
                text: 'Check staging logs',
                authorId: 'alice',
                createdAt: '2026-04-10T09:00:00Z',
            },
            {
                id: 'cap-101',
                text: 'Follow up with design on empty states',
                authorId: 'alice',
                createdAt: '2026-04-10T11:00:00Z',
            },
        ],
        projects: [
            {
                id: 'proj-launch',
                name: 'Q2 Launch',
                members: ['alice', 'ben'],
                tasks: [
                    {
                        id: 'task-1',
                        text: 'Publish changelog',
                        authorId: 'ben',
                        createdAt: '2026-04-09T14:00:00Z',
                    },
                ],
            },
        ],
    },
);

check(
    33,
    'quickCaptureItem',
    'Capturing a task for project Q2 Launch appends Finalize DNS cutover once to Q2 Launch while preserving Onboarding tasks, inbox notes, and active draft page API Spec.',
    {
        actorId: 'alice',
        capturedAt: '2026-04-10T11:05:00Z',
        nextId: 'cap-102',
        currentPage: {
            id: 'page-spec',
            title: 'API Spec',
            draftText: 'Endpoint authentication draft',
            cursorOffset: 29,
        },
        capture: { kind: 'task', text: 'Finalize DNS cutover', projectId: 'proj-launch' },
        inboxNotes: [
            {
                id: 'cap-100',
                text: 'Check staging logs',
                authorId: 'alice',
                createdAt: '2026-04-10T09:00:00Z',
            },
        ],
        projects: [
            {
                id: 'proj-launch',
                name: 'Q2 Launch',
                members: ['alice', 'ben'],
                tasks: [
                    {
                        id: 'task-1',
                        text: 'Publish changelog',
                        authorId: 'ben',
                        createdAt: '2026-04-09T14:00:00Z',
                    },
                ],
            },
            { id: 'proj-onboarding', name: 'Onboarding', members: ['alice', 'clara'], tasks: [] },
        ],
    },
    {
        ok: true,
        error: null,
        created: {
            id: 'cap-102',
            kind: 'task',
            text: 'Finalize DNS cutover',
            projectId: 'proj-launch',
            authorId: 'alice',
            createdAt: '2026-04-10T11:05:00Z',
        },
        currentPage: {
            id: 'page-spec',
            title: 'API Spec',
            draftText: 'Endpoint authentication draft',
            cursorOffset: 29,
        },
        inboxNotes: [
            {
                id: 'cap-100',
                text: 'Check staging logs',
                authorId: 'alice',
                createdAt: '2026-04-10T09:00:00Z',
            },
        ],
        projects: [
            {
                id: 'proj-launch',
                name: 'Q2 Launch',
                members: ['alice', 'ben'],
                tasks: [
                    {
                        id: 'task-1',
                        text: 'Publish changelog',
                        authorId: 'ben',
                        createdAt: '2026-04-09T14:00:00Z',
                    },
                    {
                        id: 'cap-102',
                        text: 'Finalize DNS cutover',
                        authorId: 'alice',
                        createdAt: '2026-04-10T11:05:00Z',
                    },
                ],
            },
            { id: 'proj-onboarding', name: 'Onboarding', members: ['alice', 'clara'], tasks: [] },
        ],
    },
);

check(
    33,
    'quickCaptureItem',
    'Attempting to capture a task into restricted project Finance Close where Alice is not a member fails without modifying Finance Close, inbox notes, or draft page API Spec.',
    {
        actorId: 'alice',
        capturedAt: '2026-04-10T11:10:00Z',
        nextId: 'cap-103',
        currentPage: {
            id: 'page-spec',
            title: 'API Spec',
            draftText: 'Endpoint authentication draft',
            cursorOffset: 29,
        },
        capture: { kind: 'task', text: 'Approve vendor invoice', projectId: 'proj-finance' },
        inboxNotes: [
            {
                id: 'cap-100',
                text: 'Check staging logs',
                authorId: 'alice',
                createdAt: '2026-04-10T09:00:00Z',
            },
        ],
        projects: [{ id: 'proj-finance', name: 'Finance Close', members: ['ben'], tasks: [] }],
    },
    {
        ok: false,
        error: 'project_not_accessible',
        created: null,
        currentPage: {
            id: 'page-spec',
            title: 'API Spec',
            draftText: 'Endpoint authentication draft',
            cursorOffset: 29,
        },
        inboxNotes: [
            {
                id: 'cap-100',
                text: 'Check staging logs',
                authorId: 'alice',
                createdAt: '2026-04-10T09:00:00Z',
            },
        ],
        projects: [{ id: 'proj-finance', name: 'Finance Close', members: ['ben'], tasks: [] }],
    },
);

// #34 – Document-wide find with next and previous matches
const searchableBlocks = [
    { id: 'b-1', type: 'heading', text: 'Release checklist' },
    { id: 'b-2', type: 'paragraph', text: 'Confirm the release notes and release date.' },
    { id: 'b-3', type: 'listItem', text: 'Publish release announcement to customers' },
];

check(
    34,
    'findInDocument',
    'Searching for release across a heading, a paragraph with two occurrences, and a list item highlights all four matches in order and activates the heading match.',
    {
        blocks: searchableBlocks,
        selection: { blockId: 'b-2', offset: 12 },
        findState: { open: true, query: 'release', activeIndex: null },
        action: 'search',
    },
    {
        open: true,
        query: 'release',
        status: 'matches_found',
        totalMatches: 4,
        activeIndex: 0,
        activeMatch: { blockId: 'b-1', blockType: 'heading', start: 0, end: 7, text: 'Release' },
        matches: [
            { blockId: 'b-1', blockType: 'heading', start: 0, end: 7, text: 'Release' },
            { blockId: 'b-2', blockType: 'paragraph', start: 12, end: 19, text: 'release' },
            { blockId: 'b-2', blockType: 'paragraph', start: 30, end: 37, text: 'release' },
            { blockId: 'b-3', blockType: 'listItem', start: 8, end: 15, text: 'release' },
        ],
        blocks: [
            { id: 'b-1', type: 'heading', text: 'Release checklist' },
            { id: 'b-2', type: 'paragraph', text: 'Confirm the release notes and release date.' },
            { id: 'b-3', type: 'listItem', text: 'Publish release announcement to customers' },
        ],
        selection: { blockId: 'b-2', offset: 12 },
    },
);

check(
    34,
    'findInDocument',
    'Moving to the next match from the first match advances the active highlight to the first release occurrence inside the paragraph.',
    {
        blocks: searchableBlocks,
        selection: { blockId: 'b-2', offset: 12 },
        findState: { open: true, query: 'release', activeIndex: 0 },
        action: 'next',
    },
    {
        open: true,
        query: 'release',
        status: 'matches_found',
        totalMatches: 4,
        activeIndex: 1,
        activeMatch: { blockId: 'b-2', blockType: 'paragraph', start: 12, end: 19, text: 'release' },
        matches: [
            { blockId: 'b-1', blockType: 'heading', start: 0, end: 7, text: 'Release' },
            { blockId: 'b-2', blockType: 'paragraph', start: 12, end: 19, text: 'release' },
            { blockId: 'b-2', blockType: 'paragraph', start: 30, end: 37, text: 'release' },
            { blockId: 'b-3', blockType: 'listItem', start: 8, end: 15, text: 'release' },
        ],
        blocks: [
            { id: 'b-1', type: 'heading', text: 'Release checklist' },
            { id: 'b-2', type: 'paragraph', text: 'Confirm the release notes and release date.' },
            { id: 'b-3', type: 'listItem', text: 'Publish release announcement to customers' },
        ],
        selection: { blockId: 'b-2', offset: 12 },
    },
);

check(
    34,
    'findInDocument',
    'Moving to the previous match from the first match wraps backward to the fourth match inside the list item.',
    {
        blocks: searchableBlocks,
        selection: { blockId: 'b-2', offset: 12 },
        findState: { open: true, query: 'release', activeIndex: 0 },
        action: 'previous',
    },
    {
        open: true,
        query: 'release',
        status: 'matches_found',
        totalMatches: 4,
        activeIndex: 3,
        activeMatch: { blockId: 'b-3', blockType: 'listItem', start: 8, end: 15, text: 'release' },
        matches: [
            { blockId: 'b-1', blockType: 'heading', start: 0, end: 7, text: 'Release' },
            { blockId: 'b-2', blockType: 'paragraph', start: 12, end: 19, text: 'release' },
            { blockId: 'b-2', blockType: 'paragraph', start: 30, end: 37, text: 'release' },
            { blockId: 'b-3', blockType: 'listItem', start: 8, end: 15, text: 'release' },
        ],
        blocks: [
            { id: 'b-1', type: 'heading', text: 'Release checklist' },
            { id: 'b-2', type: 'paragraph', text: 'Confirm the release notes and release date.' },
            { id: 'b-3', type: 'listItem', text: 'Publish release announcement to customers' },
        ],
        selection: { blockId: 'b-2', offset: 12 },
    },
);

check(
    34,
    'findInDocument',
    'Searching for an absent phrase quarterly reports zero matches with no active highlight while keeping the document and cursor position intact.',
    {
        blocks: searchableBlocks,
        selection: { blockId: 'b-2', offset: 12 },
        findState: { open: true, query: 'quarterly', activeIndex: 0 },
        action: 'search',
    },
    {
        open: true,
        query: 'quarterly',
        status: 'no_matches',
        totalMatches: 0,
        activeIndex: null,
        activeMatch: null,
        matches: [],
        blocks: [
            { id: 'b-1', type: 'heading', text: 'Release checklist' },
            { id: 'b-2', type: 'paragraph', text: 'Confirm the release notes and release date.' },
            { id: 'b-3', type: 'listItem', text: 'Publish release announcement to customers' },
        ],
        selection: { blockId: 'b-2', offset: 12 },
    },
);

check(
    34,
    'findInDocument',
    'Closing document find clears the query and all highlights without altering the document blocks or moving the editing cursor.',
    {
        blocks: searchableBlocks,
        selection: { blockId: 'b-2', offset: 12 },
        findState: { open: true, query: 'release', activeIndex: 2 },
        action: 'close',
    },
    {
        open: false,
        query: '',
        status: 'closed',
        totalMatches: 0,
        activeIndex: null,
        activeMatch: null,
        matches: [],
        blocks: [
            { id: 'b-1', type: 'heading', text: 'Release checklist' },
            { id: 'b-2', type: 'paragraph', text: 'Confirm the release notes and release date.' },
            { id: 'b-3', type: 'listItem', text: 'Publish release announcement to customers' },
        ],
        selection: { blockId: 'b-2', offset: 12 },
    },
);

// #35 – Workspace search across pages, comments and records
check(
    35,
    'searchWorkspace',
    'Alice’s “migration” search returns three matches ordered newest first, with links to the page, comment and record.',
    {
        viewerId: 'alice',
        query: 'migration',
        filters: { authorId: null, dateRange: null, types: [] },
        items: [
            {
                id: 'page-10',
                type: 'page',
                title: 'Storage Migration Guide',
                body: 'Run the storage migration script before cutover.',
                authorId: 'alice',
                updatedAt: '2026-04-12T10:00:00Z',
                context: { pageId: 'page-10', targetType: 'page', targetId: 'page-10' },
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'comment-22',
                type: 'comment',
                title: 'Comment on Storage Migration Guide',
                body: 'Has the migration dry run finished on staging?',
                authorId: 'ben',
                updatedAt: '2026-04-11T15:30:00Z',
                context: { pageId: 'page-10', targetType: 'comment', targetId: 'comment-22' },
                readers: ['alice', 'ben'],
            },
            {
                id: 'record-35',
                type: 'record',
                title: 'Migrate legacy attachments',
                body: 'Database migration task assigned to backend team.',
                authorId: 'clara',
                updatedAt: '2026-04-10T09:00:00Z',
                context: { databaseId: 'db-ops', targetType: 'record', targetId: 'record-35' },
                readers: ['alice', 'ben'],
            },
        ],
    },
    {
        query: 'migration',
        totalCount: 3,
        results: [
            {
                id: 'page-10',
                type: 'page',
                title: 'Storage Migration Guide',
                excerpt: 'Run the storage migration script before cutover.',
                authorId: 'alice',
                updatedAt: '2026-04-12T10:00:00Z',
                context: { pageId: 'page-10', targetType: 'page', targetId: 'page-10' },
            },
            {
                id: 'comment-22',
                type: 'comment',
                title: 'Comment on Storage Migration Guide',
                excerpt: 'Has the migration dry run finished on staging?',
                authorId: 'ben',
                updatedAt: '2026-04-11T15:30:00Z',
                context: { pageId: 'page-10', targetType: 'comment', targetId: 'comment-22' },
            },
            {
                id: 'record-35',
                type: 'record',
                title: 'Migrate legacy attachments',
                excerpt: 'Database migration task assigned to backend team.',
                authorId: 'clara',
                updatedAt: '2026-04-10T09:00:00Z',
                context: { databaseId: 'db-ops', targetType: 'record', targetId: 'record-35' },
            },
        ],
    },
);

check(
    35,
    'searchWorkspace',
    'Searching for migration as Clara returns only the readable page Storage Migration Guide and reports a total count of one without leaking restricted comments or records.',
    {
        viewerId: 'clara',
        query: 'migration',
        filters: { authorId: null, dateRange: null, types: [] },
        items: [
            {
                id: 'page-10',
                type: 'page',
                title: 'Storage Migration Guide',
                body: 'Run the storage migration script before cutover.',
                authorId: 'alice',
                updatedAt: '2026-04-12T10:00:00Z',
                context: { pageId: 'page-10', targetType: 'page', targetId: 'page-10' },
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'comment-22',
                type: 'comment',
                title: 'Comment on Storage Migration Guide',
                body: 'Has the migration dry run finished on staging?',
                authorId: 'ben',
                updatedAt: '2026-04-11T15:30:00Z',
                context: { pageId: 'page-10', targetType: 'comment', targetId: 'comment-22' },
                readers: ['alice', 'ben'],
            },
            {
                id: 'record-35',
                type: 'record',
                title: 'Migrate legacy attachments',
                body: 'Database migration task assigned to backend team.',
                authorId: 'alice',
                updatedAt: '2026-04-10T09:00:00Z',
                context: { databaseId: 'db-ops', targetType: 'record', targetId: 'record-35' },
                readers: ['alice', 'ben'],
            },
        ],
    },
    {
        query: 'migration',
        totalCount: 1,
        results: [
            {
                id: 'page-10',
                type: 'page',
                title: 'Storage Migration Guide',
                excerpt: 'Run the storage migration script before cutover.',
                authorId: 'alice',
                updatedAt: '2026-04-12T10:00:00Z',
                context: { pageId: 'page-10', targetType: 'page', targetId: 'page-10' },
            },
        ],
    },
);

check(
    35,
    'searchWorkspace',
    'Searching for payroll as Clara when all matching items are restricted to Ben returns an empty result list and a count of zero.',
    {
        viewerId: 'clara',
        query: 'payroll',
        filters: { authorId: null, dateRange: null, types: [] },
        items: [
            {
                id: 'page-99',
                type: 'page',
                title: 'April Payroll Schedule',
                body: 'Finalize April payroll export by Friday.',
                authorId: 'ben',
                updatedAt: '2026-04-12T08:00:00Z',
                context: { pageId: 'page-99', targetType: 'page', targetId: 'page-99' },
                readers: ['ben'],
            },
            {
                id: 'comment-99',
                type: 'comment',
                title: 'Comment on April Payroll Schedule',
                body: 'Double check contractor payroll rates.',
                authorId: 'ben',
                updatedAt: '2026-04-12T08:30:00Z',
                context: { pageId: 'page-99', targetType: 'comment', targetId: 'comment-99' },
                readers: ['ben'],
            },
        ],
    },
    { query: 'payroll', totalCount: 0, results: [] },
);

// #36 – Workspace search filters by person, date and content type
const filterCandidates = [
    {
        id: 'page-1',
        type: 'page',
        title: 'April Release Plan',
        body: 'Key release milestones for April.',
        authorId: 'ben',
        updatedAt: '2026-04-14T09:00:00Z',
        context: { pageId: 'page-1', targetType: 'page', targetId: 'page-1' },
        readers: ['alice', 'ben', 'clara'],
    },
    {
        id: 'comment-2',
        type: 'comment',
        title: 'Comment on April Release Plan',
        body: 'Release notes are ready for final sign-off.',
        authorId: 'alice',
        updatedAt: '2026-04-10T12:00:00Z',
        context: { pageId: 'page-1', targetType: 'comment', targetId: 'comment-2' },
        readers: ['alice', 'ben', 'clara'],
    },
    {
        id: 'record-3',
        type: 'record',
        title: 'Release sign-off tracker',
        body: 'Verify release checklist before deploy.',
        authorId: 'alice',
        updatedAt: '2026-04-06T16:00:00Z',
        context: { databaseId: 'db-rel', targetType: 'record', targetId: 'record-3' },
        readers: ['alice', 'ben', 'clara'],
    },
    {
        id: 'page-4',
        type: 'page',
        title: 'March Release Retro',
        body: 'Lessons learned from the March release.',
        authorId: 'clara',
        updatedAt: '2026-03-28T11:00:00Z',
        context: { pageId: 'page-4', targetType: 'page', targetId: 'page-4' },
        readers: ['alice', 'ben', 'clara'],
    },
];

check(
    36,
    'searchWorkspace',
    'Filtering workspace search for release by author Ben returns only the matching page authored by Ben.',
    {
        viewerId: 'alice',
        query: 'release',
        filters: { authorId: 'ben', dateRange: null, types: [] },
        items: filterCandidates,
    },
    {
        query: 'release',
        totalCount: 1,
        results: [
            {
                id: 'page-1',
                type: 'page',
                title: 'April Release Plan',
                excerpt: 'Key release milestones for April.',
                authorId: 'ben',
                updatedAt: '2026-04-14T09:00:00Z',
                context: { pageId: 'page-1', targetType: 'page', targetId: 'page-1' },
            },
        ],
    },
);

check(
    36,
    'searchWorkspace',
    'Filtering workspace search for release to dates between April 5 and April 12, 2026 keeps only the two items updated in that window.',
    {
        viewerId: 'alice',
        query: 'release',
        filters: {
            authorId: null,
            dateRange: { from: '2026-04-05T00:00:00Z', to: '2026-04-12T23:59:59Z' },
            types: [],
        },
        items: filterCandidates,
    },
    {
        query: 'release',
        totalCount: 2,
        results: [
            {
                id: 'comment-2',
                type: 'comment',
                title: 'Comment on April Release Plan',
                excerpt: 'Release notes are ready for final sign-off.',
                authorId: 'alice',
                updatedAt: '2026-04-10T12:00:00Z',
                context: { pageId: 'page-1', targetType: 'comment', targetId: 'comment-2' },
            },
            {
                id: 'record-3',
                type: 'record',
                title: 'Release sign-off tracker',
                excerpt: 'Verify release checklist before deploy.',
                authorId: 'alice',
                updatedAt: '2026-04-06T16:00:00Z',
                context: { databaseId: 'db-rel', targetType: 'record', targetId: 'record-3' },
            },
        ],
    },
);

check(
    36,
    'searchWorkspace',
    'Filtering workspace search for release by content type record returns only the database record Release sign-off tracker.',
    {
        viewerId: 'alice',
        query: 'release',
        filters: { authorId: null, dateRange: null, types: ['record'] },
        items: filterCandidates,
    },
    {
        query: 'release',
        totalCount: 1,
        results: [
            {
                id: 'record-3',
                type: 'record',
                title: 'Release sign-off tracker',
                excerpt: 'Verify release checklist before deploy.',
                authorId: 'alice',
                updatedAt: '2026-04-06T16:00:00Z',
                context: { databaseId: 'db-rel', targetType: 'record', targetId: 'record-3' },
            },
        ],
    },
);

check(
    36,
    'searchWorkspace',
    'Combining author Alice, dates between April 5 and April 12, 2026, and content type comment returns only the single comment satisfying all three filters.',
    {
        viewerId: 'alice',
        query: 'release',
        filters: {
            authorId: 'alice',
            dateRange: { from: '2026-04-05T00:00:00Z', to: '2026-04-12T23:59:59Z' },
            types: ['comment'],
        },
        items: filterCandidates,
    },
    {
        query: 'release',
        totalCount: 1,
        results: [
            {
                id: 'comment-2',
                type: 'comment',
                title: 'Comment on April Release Plan',
                excerpt: 'Release notes are ready for final sign-off.',
                authorId: 'alice',
                updatedAt: '2026-04-10T12:00:00Z',
                context: { pageId: 'page-1', targetType: 'comment', targetId: 'comment-2' },
            },
        ],
    },
);

check(
    36,
    'searchWorkspace',
    'Removing all active filters on the release search restores all four matching items across pages, comments, and records in newest-first order.',
    {
        viewerId: 'alice',
        query: 'release',
        filters: { authorId: null, dateRange: null, types: [] },
        items: filterCandidates,
    },
    {
        query: 'release',
        totalCount: 4,
        results: [
            {
                id: 'page-1',
                type: 'page',
                title: 'April Release Plan',
                excerpt: 'Key release milestones for April.',
                authorId: 'ben',
                updatedAt: '2026-04-14T09:00:00Z',
                context: { pageId: 'page-1', targetType: 'page', targetId: 'page-1' },
            },
            {
                id: 'comment-2',
                type: 'comment',
                title: 'Comment on April Release Plan',
                excerpt: 'Release notes are ready for final sign-off.',
                authorId: 'alice',
                updatedAt: '2026-04-10T12:00:00Z',
                context: { pageId: 'page-1', targetType: 'comment', targetId: 'comment-2' },
            },
            {
                id: 'record-3',
                type: 'record',
                title: 'Release sign-off tracker',
                excerpt: 'Verify release checklist before deploy.',
                authorId: 'alice',
                updatedAt: '2026-04-06T16:00:00Z',
                context: { databaseId: 'db-rel', targetType: 'record', targetId: 'record-3' },
            },
            {
                id: 'page-4',
                type: 'page',
                title: 'March Release Retro',
                excerpt: 'Lessons learned from the March release.',
                authorId: 'clara',
                updatedAt: '2026-03-28T11:00:00Z',
                context: { pageId: 'page-4', targetType: 'page', targetId: 'page-4' },
            },
        ],
    },
);

// #37 – Keyboard navigation to a page by title
check(
    37,
    'navigateCommandPalette',
    'Opening the command palette with the keyboard shortcut, typing handbook, and pressing Enter opens Team Handbook and closes the palette.',
    {
        viewerId: 'alice',
        currentPageId: 'page-home',
        pages: [
            { id: 'page-home', title: 'Workspace Home', readers: ['alice', 'ben'] },
            { id: 'page-handbook', title: 'Team Handbook', readers: ['alice', 'ben'] },
            { id: 'page-q2-plan', title: 'Q2 Launch Plan', readers: ['alice', 'ben'] },
        ],
        keys: [
            { type: 'shortcut', key: 'Mod+K' },
            { type: 'input', text: 'handbook' },
            { type: 'key', key: 'Enter' },
        ],
    },
    { paletteOpen: false, activePageId: 'page-handbook', query: '', selectedPageId: null, matches: [] },
);

check(
    37,
    'navigateCommandPalette',
    'Typing q2 launch across similar titles, stepping down once, and pressing Enter opens Q2 Launch Retrospective while skipping restricted Q2 Launch Budget.',
    {
        viewerId: 'alice',
        currentPageId: 'page-home',
        pages: [
            { id: 'page-home', title: 'Workspace Home', readers: ['alice', 'ben'] },
            { id: 'page-q2-plan', title: 'Q2 Launch Plan', readers: ['alice', 'ben'] },
            { id: 'page-q2-budget', title: 'Q2 Launch Budget', readers: ['ben'] },
            { id: 'page-q2-retro', title: 'Q2 Launch Retrospective', readers: ['alice', 'ben'] },
        ],
        keys: [
            { type: 'shortcut', key: 'Mod+K' },
            { type: 'input', text: 'q2 launch' },
            { type: 'key', key: 'ArrowDown' },
            { type: 'key', key: 'Enter' },
        ],
    },
    { paletteOpen: false, activePageId: 'page-q2-retro', query: '', selectedPageId: null, matches: [] },
);

check(
    37,
    'navigateCommandPalette',
    'Cancelling the command palette with Escape after typing q2 launch closes the palette and leaves Workspace Home as the active page.',
    {
        viewerId: 'alice',
        currentPageId: 'page-home',
        pages: [
            { id: 'page-home', title: 'Workspace Home', readers: ['alice', 'ben'] },
            { id: 'page-q2-plan', title: 'Q2 Launch Plan', readers: ['alice', 'ben'] },
            { id: 'page-q2-retro', title: 'Q2 Launch Retrospective', readers: ['alice', 'ben'] },
        ],
        keys: [
            { type: 'shortcut', key: 'Mod+K' },
            { type: 'input', text: 'q2 launch' },
            { type: 'key', key: 'Escape' },
        ],
    },
    { paletteOpen: false, activePageId: 'page-home', query: '', selectedPageId: null, matches: [] },
);

// #38 – Shared wiki with review status
check(
    38,
    'buildWikiIndex',
    'Alice’s wiki index shows the deployment guide, policy and nested decision with their paths and counts but omits Scratchpad.',
    {
        viewerId: 'alice',
        rootPageId: 'wiki-root',
        pages: [
            {
                id: 'wiki-root',
                title: 'Team Wiki',
                parentId: null,
                wikiCategory: null,
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'wiki-deploy',
                title: 'Deployment Guide',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-10T12:00:00Z',
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'wiki-sec',
                title: 'Security Policy',
                parentId: 'wiki-root',
                wikiCategory: 'policy',
                reviewStatus: 'needs_review',
                reviewedBy: 'ben',
                reviewedAt: '2026-03-15T10:00:00Z',
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'wiki-adr',
                title: 'Storage Engine ADR',
                parentId: 'wiki-deploy',
                wikiCategory: 'decision',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-02T14:00:00Z',
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'page-scratch',
                title: 'Scratchpad',
                parentId: null,
                wikiCategory: null,
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                readers: ['alice'],
            },
        ],
    },
    {
        rootPageId: 'wiki-root',
        rootTitle: 'Team Wiki',
        totalPages: 3,
        countsByStatus: { verified: 2, needs_review: 1 },
        sections: {
            guides: [
                {
                    id: 'wiki-deploy',
                    title: 'Deployment Guide',
                    path: ['Team Wiki', 'Deployment Guide'],
                    reviewStatus: 'verified',
                    reviewedBy: 'alice',
                    reviewedAt: '2026-04-10T12:00:00Z',
                },
            ],
            policies: [
                {
                    id: 'wiki-sec',
                    title: 'Security Policy',
                    path: ['Team Wiki', 'Security Policy'],
                    reviewStatus: 'needs_review',
                    reviewedBy: 'ben',
                    reviewedAt: '2026-03-15T10:00:00Z',
                },
            ],
            decisions: [
                {
                    id: 'wiki-adr',
                    title: 'Storage Engine ADR',
                    path: ['Team Wiki', 'Deployment Guide', 'Storage Engine ADR'],
                    reviewStatus: 'verified',
                    reviewedBy: 'alice',
                    reviewedAt: '2026-04-02T14:00:00Z',
                },
            ],
        },
    },
);

check(
    38,
    'setWikiReviewStatus',
    'Marking Deployment Guide as verified by editor Alice updates its review status, reviewer, timestamp, and review note.',
    {
        actorId: 'alice',
        pageId: 'wiki-deploy',
        status: 'verified',
        reviewedAt: '2026-04-10T12:00:00Z',
        note: 'Confirmed against WordPress 7.2 release.',
        pages: [
            {
                id: 'wiki-deploy',
                title: 'Deployment Guide',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                reviewStatus: 'needs_review',
                reviewedBy: 'ben',
                reviewedAt: '2026-03-01T09:00:00Z',
                reviewNote: 'Verify staging steps.',
                readers: ['alice', 'ben', 'clara'],
                editors: ['alice', 'ben'],
            },
        ],
    },
    {
        ok: true,
        error: null,
        page: {
            id: 'wiki-deploy',
            title: 'Deployment Guide',
            parentId: 'wiki-root',
            wikiCategory: 'guide',
            reviewStatus: 'verified',
            reviewedBy: 'alice',
            reviewedAt: '2026-04-10T12:00:00Z',
            reviewNote: 'Confirmed against WordPress 7.2 release.',
            readers: ['alice', 'ben', 'clara'],
            editors: ['alice', 'ben'],
        },
    },
);

check(
    38,
    'setWikiReviewStatus',
    'Attempting to mark Deployment Guide as needing review by read-only viewer Clara is rejected as forbidden and leaves the guide verified.',
    {
        actorId: 'clara',
        pageId: 'wiki-deploy',
        status: 'needs_review',
        reviewedAt: '2026-04-11T09:00:00Z',
        note: 'Needs fresh screenshots.',
        pages: [
            {
                id: 'wiki-deploy',
                title: 'Deployment Guide',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-10T12:00:00Z',
                reviewNote: 'Confirmed against WordPress 7.2 release.',
                readers: ['alice', 'ben', 'clara'],
                editors: ['alice', 'ben'],
            },
        ],
    },
    {
        ok: false,
        error: 'forbidden',
        page: {
            id: 'wiki-deploy',
            title: 'Deployment Guide',
            parentId: 'wiki-root',
            wikiCategory: 'guide',
            reviewStatus: 'verified',
            reviewedBy: 'alice',
            reviewedAt: '2026-04-10T12:00:00Z',
            reviewNote: 'Confirmed against WordPress 7.2 release.',
            readers: ['alice', 'ben', 'clara'],
            editors: ['alice', 'ben'],
        },
    },
);

check(
    38,
    'buildWikiIndex',
    'Building the Team Wiki index for Clara excludes restricted Compensation Policy from policies and from the verified count while showing Security Policy as needing review.',
    {
        viewerId: 'clara',
        rootPageId: 'wiki-root',
        pages: [
            {
                id: 'wiki-root',
                title: 'Team Wiki',
                parentId: null,
                wikiCategory: null,
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'wiki-deploy',
                title: 'Deployment Guide',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-10T12:00:00Z',
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'wiki-sec',
                title: 'Security Policy',
                parentId: 'wiki-root',
                wikiCategory: 'policy',
                reviewStatus: 'needs_review',
                reviewedBy: 'ben',
                reviewedAt: '2026-03-15T10:00:00Z',
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'wiki-comp',
                title: 'Compensation Policy',
                parentId: 'wiki-root',
                wikiCategory: 'policy',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-05T11:00:00Z',
                readers: ['alice'],
            },
        ],
    },
    {
        rootPageId: 'wiki-root',
        rootTitle: 'Team Wiki',
        totalPages: 2,
        countsByStatus: { verified: 1, needs_review: 1 },
        sections: {
            guides: [
                {
                    id: 'wiki-deploy',
                    title: 'Deployment Guide',
                    path: ['Team Wiki', 'Deployment Guide'],
                    reviewStatus: 'verified',
                    reviewedBy: 'alice',
                    reviewedAt: '2026-04-10T12:00:00Z',
                },
            ],
            policies: [
                {
                    id: 'wiki-sec',
                    title: 'Security Policy',
                    path: ['Team Wiki', 'Security Policy'],
                    reviewStatus: 'needs_review',
                    reviewedBy: 'ben',
                    reviewedAt: '2026-03-15T10:00:00Z',
                },
            ],
            decisions: [],
        },
    },
);

check(
    38,
    'buildWikiIndex',
    'Building the Team Wiki index for Clara honors active named page grants, excludes revoked grants and password-protected pages, and derives counts from visible pages only.',
    {
        viewerId: 'clara',
        rootPageId: 'wiki-root',
        pages: [
            {
                id: 'wiki-root',
                title: 'Team Wiki',
                parentId: null,
                wikiCategory: null,
                readers: ['alice', 'clara'],
            },
            {
                id: 'wiki-granted',
                title: 'Incident Runbook',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-12T10:00:00Z',
                readers: ['alice'],
                grants: [{ userId: 'clara', level: 'read', revoked: false }],
            },
            {
                id: 'wiki-revoked',
                title: 'Revoked Policy',
                parentId: 'wiki-root',
                wikiCategory: 'policy',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-12T10:00:00Z',
                readers: ['alice'],
                grants: [{ userId: 'clara', level: 'read', revoked: true }],
            },
            {
                id: 'wiki-locked',
                title: 'Protected Architecture ADR',
                parentId: 'wiki-root',
                wikiCategory: 'decision',
                reviewStatus: 'needs_review',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-12T10:00:00Z',
                readers: ['alice', 'clara'],
                editors: ['alice'],
                passwordProtected: true,
            },
        ],
    },
    {
        rootPageId: 'wiki-root',
        rootTitle: 'Team Wiki',
        totalPages: 1,
        countsByStatus: { verified: 1, needs_review: 0 },
        sections: {
            guides: [
                {
                    id: 'wiki-granted',
                    title: 'Incident Runbook',
                    path: ['Team Wiki', 'Incident Runbook'],
                    reviewStatus: 'verified',
                    reviewedBy: 'alice',
                    reviewedAt: '2026-04-12T10:00:00Z',
                },
            ],
            policies: [],
            decisions: [],
        },
    },
);

check(
    38,
    'buildWikiIndex',
    'Building the Team Wiki index with an inaccessible private root discloses neither rootPageId nor entries or counts.',
    {
        viewerId: 'clara',
        rootPageId: 'wiki-private-root',
        pages: [
            {
                id: 'wiki-private-root',
                title: 'Private Root',
                parentId: null,
                wikiCategory: null,
                readers: ['alice'],
            },
            {
                id: 'wiki-child',
                title: 'Public Guide Under Private Root',
                parentId: 'wiki-private-root',
                wikiCategory: 'guide',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-12T10:00:00Z',
                readers: ['alice', 'clara'],
            },
        ],
    },
    {
        rootPageId: null,
        rootTitle: null,
        totalPages: 0,
        countsByStatus: { verified: 0, needs_review: 0 },
        sections: { guides: [], policies: [], decisions: [] },
    },
);

check(
    38,
    'buildWikiIndex',
    'An opted-in wiki home preserves legacy categories, supports custom sections, and keeps uncategorized descendants discoverable (#498).',
    {
        viewerId: 'alice',
        rootPageId: 'support-home',
        pages: [
            {
                id: 'support-home',
                title: 'Support Handbook',
                parentId: null,
                wikiHome: true,
                wikiSections: [
                    { key: 'guides', label: 'How-Tos' },
                    { key: 'troubleshooting', label: 'Troubleshooting' },
                ],
                readers: ['alice', 'clara'],
                editors: ['alice'],
            },
            {
                id: 'support-legacy',
                title: 'Escalation Guide',
                parentId: 'support-home',
                wikiCategory: 'guide',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-05-01T10:00:00Z',
                readers: ['alice', 'clara'],
            },
            {
                id: 'support-triage',
                title: 'Login Errors',
                parentId: 'support-home',
                wikiCategory: 'troubleshooting',
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                readers: ['alice', 'clara'],
            },
            {
                id: 'support-uncat',
                title: 'On-Call Checklist',
                parentId: 'support-home',
                wikiCategory: null,
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                readers: ['alice', 'clara'],
            },
        ],
    },
    {
        rootPageId: 'support-home',
        rootTitle: 'Support Handbook',
        totalPages: 3,
        countsByStatus: { verified: 1, needs_review: 0 },
        sectionDefinitions: [
            { key: 'guides', label: 'How-Tos', count: 1 },
            { key: 'troubleshooting', label: 'Troubleshooting', count: 1 },
        ],
        sections: {
            guides: [
                {
                    id: 'support-legacy',
                    title: 'Escalation Guide',
                    path: ['Support Handbook', 'Escalation Guide'],
                    reviewStatus: 'verified',
                    reviewedBy: 'alice',
                    reviewedAt: '2026-05-01T10:00:00Z',
                },
            ],
            troubleshooting: [
                {
                    id: 'support-triage',
                    title: 'Login Errors',
                    path: ['Support Handbook', 'Login Errors'],
                    reviewStatus: null,
                    reviewedBy: null,
                    reviewedAt: null,
                },
            ],
            uncategorized: [
                {
                    id: 'support-uncat',
                    title: 'On-Call Checklist',
                    path: ['Support Handbook', 'On-Call Checklist'],
                    reviewStatus: null,
                    reviewedBy: null,
                    reviewedAt: null,
                },
            ],
        },
    },
);

test('#38 per-handbook custom sections validate names, isolate handbooks, preserve review metadata on assignment/removal, and clear mismatched sections on move (#498)', async () => {
    const wiki = await import('../src/navigation/38.mjs');
    const basePages = [
        {
            id: 'support-home',
            title: 'Support Handbook',
            parentId: null,
            wikiHome: true,
            readers: ['alice', 'clara'],
            editors: ['alice'],
        },
        {
            id: 'eng-home',
            title: 'Engineering Handbook',
            parentId: null,
            wikiHome: true,
            readers: ['alice', 'clara'],
            editors: ['alice'],
        },
        {
            id: 'support-faq',
            title: 'Password FAQ',
            parentId: 'support-home',
            wikiCategory: null,
            reviewStatus: 'verified',
            reviewedBy: 'ben',
            reviewedAt: '2026-05-01T09:00:00Z',
            reviewNote: 'Verified by Ben',
            readers: ['alice', 'clara'],
            editors: ['alice'],
        },
        {
            id: 'support-private',
            title: 'Internal Runbook',
            parentId: 'support-home',
            wikiCategory: 'guide',
            reviewStatus: null,
            readers: ['alice'],
            editors: ['alice'],
        },
        {
            id: 'eng-guide',
            title: 'Deploy Guide',
            parentId: 'eng-home',
            wikiCategory: 'guide',
            reviewStatus: 'verified',
            reviewedBy: 'ben',
            reviewedAt: '2026-05-02T09:00:00Z',
            readers: ['alice', 'clara'],
            editors: ['alice'],
        },
    ];

    // Reject empty, overly long, reserved, duplicate names and reader writes.
    assert.equal(wiki.manageWikiSections({ actorId: 'clara', rootPageId: 'support-home', action: 'add', label: 'FAQs', pages: basePages }).error, 'forbidden');
    assert.equal(wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'add', label: '   ', pages: basePages }).error, 'invalid_section_name');
    assert.equal(wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'add', label: 'x'.repeat(81), pages: basePages }).error, 'invalid_section_name');
    assert.equal(wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'add', label: 'Uncategorized', pages: basePages }).error, 'reserved_section_name');
    assert.equal(wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'add', label: 'All', pages: basePages }).error, 'reserved_section_name');
    assert.equal(wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'add', label: 'guides', pages: basePages }).error, 'duplicate_section_name');

    // Add FAQs to Support Handbook and rename Guides -> Escalations on Support Handbook only.
    const added = wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'add', label: 'FAQs', pages: basePages });
    assert.equal(added.ok, true);
    assert.equal(added.section.key, 'faqs');

    const renamed = wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'rename', sectionKey: 'guides', label: 'Escalations', pages: added.pages });
    assert.equal(renamed.ok, true);
    assert.deepStrictEqual(renamed.section, { key: 'guides', label: 'Escalations' });

    // Engineering Handbook stays on default Guides / Policies / Decisions unchanged.
    const engIndex = wiki.buildWikiIndex({ viewerId: 'alice', rootPageId: 'eng-home', pages: renamed.pages });
    assert.deepStrictEqual(Object.keys(engIndex.sections), ['guides', 'policies', 'decisions', 'uncategorized']);
    assert.equal(engIndex.sectionDefinitions[0].label, 'Guides');

    // Assign FAQs to Password FAQ without changing review metadata; reject reader and cross-handbook section.
    assert.equal(wiki.setWikiPageSection({ actorId: 'clara', pageId: 'support-faq', section: 'faqs', pages: renamed.pages }).error, 'forbidden');
    assert.equal(wiki.setWikiPageSection({ actorId: 'alice', pageId: 'eng-guide', section: 'faqs', pages: renamed.pages }).error, 'invalid_section');

    const assigned = wiki.setWikiPageSection({ actorId: 'alice', pageId: 'support-faq', section: 'faqs', pages: renamed.pages });
    assert.equal(assigned.ok, true);
    assert.equal(assigned.page.wikiCategory, 'faqs');
    assert.equal(assigned.page.reviewStatus, 'verified');
    assert.equal(assigned.page.reviewedBy, 'ben');
    assert.equal(assigned.page.reviewedAt, '2026-05-01T09:00:00Z');
    assert.equal(assigned.page.reviewNote, 'Verified by Ben');

    const pagesWithAssigned = renamed.pages.map((p) => (p.id === 'support-faq' ? assigned.page : p));

    // Moving Password FAQ (section: faqs) to Engineering Handbook clears the unrelated section while keeping review state.
    const movedFaq = wiki.moveWikiPage({ pageId: 'support-faq', newParentId: 'eng-home', pages: pagesWithAssigned });
    assert.equal(movedFaq.ok, true);
    assert.equal(movedFaq.page.wikiCategory, null);
    assert.equal(movedFaq.page.reviewStatus, 'verified');
    assert.equal(movedFaq.page.reviewedBy, 'ben');

    // Moving Deploy Guide (guides='Guides') from Engineering to Support (guides='Escalations') clears it instead of silently filing under Escalations!
    const movedGuide = wiki.moveWikiPage({ pageId: 'eng-guide', newParentId: 'support-home', pages: pagesWithAssigned });
    assert.equal(movedGuide.ok, true);
    assert.equal(movedGuide.page.wikiCategory, null);
    assert.equal(movedGuide.page.reviewStatus, 'verified');

    // Removing FAQs from Support Handbook leaves Password FAQ uncategorized and discoverable while preserving review metadata and leaving Engineering unchanged.
    const removed = wiki.manageWikiSections({ actorId: 'alice', rootPageId: 'support-home', action: 'remove', sectionKey: 'faqs', pages: pagesWithAssigned });
    assert.equal(removed.ok, true);
    assert.equal(removed.affectedCount, 1);
    const faqAfterRemove = removed.pages.find((p) => p.id === 'support-faq');
    assert.equal(faqAfterRemove.wikiCategory, null);
    assert.equal(faqAfterRemove.reviewStatus, 'verified');
    assert.equal(faqAfterRemove.reviewedBy, 'ben');
    const supportAfterRemove = wiki.buildWikiIndex({ viewerId: 'clara', rootPageId: 'support-home', pages: removed.pages });
    assert.equal(supportAfterRemove.totalPages, 1);
    assert.deepStrictEqual(supportAfterRemove.sections.uncategorized.map((e) => e.id), ['support-faq']);
    assert.equal(supportAfterRemove.sectionDefinitions.find((d) => d.key === 'guides').count, 0);
});


check(
    38,
    'queryWikiInventory',
    'All pages includes unreviewed and uncategorized readable members, keeps owner and reviewer distinct, filters owner choices by permission, and paginates deterministically (#497).',
    {
        viewerId: 'clara',
        rootPageId: 'wiki-root',
        view: 'all_pages',
        sortBy: 'title',
        sortDirection: 'asc',
        page: 1,
        perPage: 2,
        pages: [
            { id: 'wiki-root', title: 'Handbook', parentId: null, readers: ['alice', 'ben', 'clara'] },
            {
                id: 'p-guide',
                title: 'Alpha Guide',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                ownerId: 'alice',
                ownerName: 'Alice',
                reviewStatus: 'verified',
                reviewedBy: 'ben',
                reviewedAt: '2026-04-12T10:00:00Z',
                readers: ['alice', 'ben', 'clara'],
                editors: ['alice', 'ben'],
            },
            {
                id: 'p-uncat',
                title: 'Beta Notes',
                parentId: 'wiki-root',
                wikiCategory: null,
                ownerId: 'ben',
                ownerName: 'Ben',
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                readers: ['alice', 'ben', 'clara'],
                editors: ['alice', 'ben'],
            },
            {
                id: 'p-needs',
                title: 'Gamma Policy',
                parentId: 'p-guide',
                wikiCategory: 'policy',
                ownerId: 'alice',
                ownerName: 'Alice',
                reviewStatus: 'needs_review',
                reviewedBy: 'ben',
                reviewedAt: '2026-04-10T09:00:00Z',
                readers: ['alice', 'ben', 'clara'],
                editors: ['alice', 'ben'],
            },
            {
                id: 'p-revoked',
                title: 'Delta Secret',
                parentId: 'wiki-root',
                wikiCategory: 'decision',
                ownerId: 'dora',
                ownerName: 'Dora',
                reviewStatus: 'verified',
                reviewedBy: 'dora',
                reviewedAt: '2026-04-11T09:00:00Z',
                readers: ['dora'],
                grants: [{ userId: 'clara', level: 'read', revoked: true }],
            },
        ],
    },
    {
        rootPageId: 'wiki-root',
        rootTitle: 'Handbook',
        view: 'all_pages',
        totalPages: 3,
        unreviewedCount: 1,
        countsByStatus: { verified: 1, needs_review: 1 },
        owners: [
            { id: 'alice', name: 'Alice' },
            { id: 'ben', name: 'Ben' },
        ],
        items: [
            {
                id: 'p-guide',
                title: 'Alpha Guide',
                path: ['Handbook', 'Alpha Guide'],
                ownerId: 'alice',
                ownerName: 'Alice',
                section: 'guides',
                reviewStatus: 'verified',
                reviewedBy: 'ben',
                reviewedAt: '2026-04-12T10:00:00Z',
                canReview: false,
            },
            {
                id: 'p-uncat',
                title: 'Beta Notes',
                path: ['Handbook', 'Beta Notes'],
                ownerId: 'ben',
                ownerName: 'Ben',
                section: 'uncategorized',
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                canReview: false,
            },
        ],
        pagination: {
            page: 1,
            perPage: 2,
            totalItems: 3,
            totalPages: 2,
            hasMore: true,
        },
    },
);

check(
    38,
    'queryWikiInventory',
    'Pages I own combined with Needs review reflects post_author reassignment without altering reviewer metadata (#497).',
    {
        viewerId: 'ben',
        rootPageId: 'wiki-root',
        view: 'owned',
        reviewStatus: 'needs_review',
        sortBy: 'reviewedAt',
        sortDirection: 'desc',
        page: 1,
        perPage: 10,
        pages: [
            { id: 'wiki-root', title: 'Handbook', parentId: null, readers: ['alice', 'ben'] },
            {
                id: 'p-reassigned',
                title: 'Runbook Reassigned to Ben',
                parentId: 'wiki-root',
                wikiCategory: 'guide',
                ownerId: 'ben',
                ownerName: 'Ben',
                reviewStatus: 'needs_review',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-15T12:00:00Z',
                readers: ['alice', 'ben'],
                editors: ['alice', 'ben'],
            },
            {
                id: 'p-alice-needs',
                title: 'Alice Policy',
                parentId: 'wiki-root',
                wikiCategory: 'policy',
                ownerId: 'alice',
                ownerName: 'Alice',
                reviewStatus: 'needs_review',
                reviewedBy: 'ben',
                reviewedAt: '2026-04-16T12:00:00Z',
                readers: ['alice', 'ben'],
                editors: ['alice', 'ben'],
            },
            {
                id: 'p-ben-verified',
                title: 'Ben Verified Note',
                parentId: 'wiki-root',
                wikiCategory: null,
                ownerId: 'ben',
                ownerName: 'Ben',
                reviewStatus: 'verified',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-14T12:00:00Z',
                readers: ['alice', 'ben'],
                editors: ['alice', 'ben'],
            },
        ],
    },
    {
        rootPageId: 'wiki-root',
        rootTitle: 'Handbook',
        view: 'owned',
        totalPages: 1,
        unreviewedCount: 0,
        countsByStatus: { verified: 0, needs_review: 1 },
        owners: [
            { id: 'alice', name: 'Alice' },
            { id: 'ben', name: 'Ben' },
        ],
        items: [
            {
                id: 'p-reassigned',
                title: 'Runbook Reassigned to Ben',
                path: ['Handbook', 'Runbook Reassigned to Ben'],
                ownerId: 'ben',
                ownerName: 'Ben',
                section: 'guides',
                reviewStatus: 'needs_review',
                reviewedBy: 'alice',
                reviewedAt: '2026-04-15T12:00:00Z',
                canReview: true,
            },
        ],
        pagination: {
            page: 1,
            perPage: 10,
            totalItems: 1,
            totalPages: 1,
            hasMore: false,
        },
    },
);

check(
    38,
    'queryWikiInventory',
    'Pagination clamps safely when active filters or revoked access shrink results below the requested page (#497).',
    {
        viewerId: 'clara',
        rootPageId: 'wiki-root',
        view: 'all_pages',
        section: 'uncategorized',
        page: 3,
        perPage: 1,
        pages: [
            { id: 'wiki-root', title: 'Handbook', parentId: null, readers: ['alice', 'clara'] },
            {
                id: 'p-uncat-1',
                title: 'Onboarding Checklist',
                parentId: 'wiki-root',
                wikiCategory: null,
                ownerId: 'alice',
                ownerName: 'Alice',
                readers: ['alice', 'clara'],
            },
            {
                id: 'p-uncat-hidden',
                title: 'Private Draft',
                parentId: 'wiki-root',
                wikiCategory: null,
                ownerId: 'alice',
                ownerName: 'Alice',
                readers: ['alice'],
            },
        ],
    },
    {
        rootPageId: 'wiki-root',
        rootTitle: 'Handbook',
        view: 'all_pages',
        totalPages: 1,
        unreviewedCount: 1,
        countsByStatus: { verified: 0, needs_review: 0 },
        owners: [{ id: 'alice', name: 'Alice' }],
        items: [
            {
                id: 'p-uncat-1',
                title: 'Onboarding Checklist',
                path: ['Handbook', 'Onboarding Checklist'],
                ownerId: 'alice',
                ownerName: 'Alice',
                section: 'uncategorized',
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                canReview: false,
            },
        ],
        pagination: {
            page: 1,
            perPage: 1,
            totalItems: 1,
            totalPages: 1,
            hasMore: false,
        },
    },
);

check(
    38,
    'queryWikiInventory',
    'Outer wiki inventory includes a readable nested home itself while excluding its descendants and never crossing a restricted ancestor or hidden nested home (#492, #497).',
    {
        viewerId: 'clara',
        rootPageId: 'outer-home',
        view: 'all_pages',
        sortBy: 'title',
        sortDirection: 'asc',
        page: 1,
        perPage: 10,
        pages: [
            { id: 'outer-home', title: 'Company Wiki', parentId: null, isWikiHome: true, readers: ['alice', 'clara'] },
            {
                id: 'nested-home',
                title: 'Support Wiki',
                parentId: 'outer-home',
                isWikiHome: true,
                ownerId: 'alice',
                ownerName: 'Alice',
                readers: ['alice', 'clara'],
            },
            {
                id: 'nested-child',
                title: 'Support Escalation',
                parentId: 'nested-home',
                ownerId: 'ben',
                ownerName: 'Ben',
                readers: ['alice', 'ben', 'clara'],
            },
            {
                id: 'hidden-nested-home',
                title: 'Exec Wiki',
                parentId: 'outer-home',
                isWikiHome: true,
                ownerId: 'dora',
                ownerName: 'Dora',
                readers: ['dora'],
            },
            {
                id: 'granted-under-hidden-home',
                title: 'Board Summary',
                parentId: 'hidden-nested-home',
                ownerId: 'dora',
                ownerName: 'Dora',
                readers: ['dora'],
                grants: [{ userId: 'clara', level: 'read', revoked: false }],
            },
            {
                id: 'private-folder',
                title: 'Restricted Folder',
                parentId: 'outer-home',
                ownerId: 'dora',
                ownerName: 'Dora',
                readers: ['dora'],
            },
            {
                id: 'granted-under-private-folder',
                title: 'Granted Subpage',
                parentId: 'private-folder',
                ownerId: 'dora',
                ownerName: 'Dora',
                readers: ['dora'],
                grants: [{ userId: 'clara', level: 'read', revoked: false }],
            },
        ],
    },
    {
        rootPageId: 'outer-home',
        rootTitle: 'Company Wiki',
        view: 'all_pages',
        totalPages: 1,
        unreviewedCount: 1,
        countsByStatus: { verified: 0, needs_review: 0 },
        owners: [{ id: 'alice', name: 'Alice' }],
        items: [
            {
                id: 'nested-home',
                title: 'Support Wiki',
                path: ['Company Wiki', 'Support Wiki'],
                ownerId: 'alice',
                ownerName: 'Alice',
                section: 'uncategorized',
                reviewStatus: null,
                reviewedBy: null,
                reviewedAt: null,
                canReview: false,
            },
        ],
        pagination: {
            page: 1,
            perPage: 10,
            totalItems: 1,
            totalPages: 1,
            hasMore: false,
        },
    },
);

// #39 – In-product help for editing, sharing and imports
check(
    39,
    'resolveHelpGuidance',
    'Resolving in-product help for editing when Add block, Heading, and Save draft are visible returns the editing guide with all steps confirmed accurate.',
    {
        topic: 'editing',
        visibleControls: ['Add block', 'Heading', 'Save draft', 'Publish'],
        helpTopics: [
            {
                id: 'help-editing',
                topic: 'editing',
                title: 'Edit a page',
                docUrl: 'https://wordpress.org/documentation/article/wordpress-block-editor/',
                steps: [
                    { instruction: 'Open the block inserter with Add block.', control: 'Add block' },
                    { instruction: 'Choose Heading to structure sections.', control: 'Heading' },
                    { instruction: 'Select Save draft to keep changes.', control: 'Save draft' },
                ],
            },
            {
                id: 'help-sharing',
                topic: 'sharing',
                title: 'Share a page',
                docUrl: 'https://wordpress.org/documentation/article/site-editor-pages/',
                steps: [
                    { instruction: 'Open Share settings in the toolbar.', control: 'Share' },
                    { instruction: 'Invite collaborators and select Save.', control: 'Save' },
                ],
            },
            {
                id: 'help-imports',
                topic: 'imports',
                title: 'Import existing content',
                docUrl: 'https://wordpress.org/documentation/article/tools-import-screen/',
                steps: [
                    { instruction: 'Open Tools and select Import.', control: 'Import' },
                    { instruction: 'Choose Upload file to bring in existing pages.', control: 'Upload file' },
                ],
            },
        ],
    },
    {
        found: true,
        topic: 'editing',
        title: 'Edit a page',
        docUrl: 'https://wordpress.org/documentation/article/wordpress-block-editor/',
        steps: [
            {
                instruction: 'Open the block inserter with Add block.',
                control: 'Add block',
                controlVisible: true,
            },
            {
                instruction: 'Choose Heading to structure sections.',
                control: 'Heading',
                controlVisible: true,
            },
            {
                instruction: 'Select Save draft to keep changes.',
                control: 'Save draft',
                controlVisible: true,
            },
        ],
        missingControls: [],
        guidanceAccurate: true,
    },
);

check(
    39,
    'resolveHelpGuidance',
    'Resolving in-product help for sharing when only Settings and Publish are visible flags Share and Save as missing controls and marks the guidance inaccurate.',
    {
        topic: 'sharing',
        visibleControls: ['Settings', 'Publish'],
        helpTopics: [
            {
                id: 'help-editing',
                topic: 'editing',
                title: 'Edit a page',
                docUrl: 'https://wordpress.org/documentation/article/wordpress-block-editor/',
                steps: [{ instruction: 'Open the block inserter with Add block.', control: 'Add block' }],
            },
            {
                id: 'help-sharing',
                topic: 'sharing',
                title: 'Share a page',
                docUrl: 'https://wordpress.org/documentation/article/site-editor-pages/',
                steps: [
                    { instruction: 'Open Share settings in the toolbar.', control: 'Share' },
                    { instruction: 'Invite collaborators and select Save.', control: 'Save' },
                ],
            },
        ],
    },
    {
        found: true,
        topic: 'sharing',
        title: 'Share a page',
        docUrl: 'https://wordpress.org/documentation/article/site-editor-pages/',
        steps: [
            { instruction: 'Open Share settings in the toolbar.', control: 'Share', controlVisible: false },
            { instruction: 'Invite collaborators and select Save.', control: 'Save', controlVisible: false },
        ],
        missingControls: ['Share', 'Save'],
        guidanceAccurate: false,
    },
);

check(
    39,
    'resolveHelpGuidance',
    'Resolving in-product help for imports when Import and Upload file are visible returns the import workflow and confirms both controls match the screen.',
    {
        topic: 'imports',
        visibleControls: ['Import', 'Upload file', 'Run Importer'],
        helpTopics: [
            {
                id: 'help-imports',
                topic: 'imports',
                title: 'Import existing content',
                docUrl: 'https://wordpress.org/documentation/article/tools-import-screen/',
                steps: [
                    { instruction: 'Open Tools and select Import.', control: 'Import' },
                    { instruction: 'Choose Upload file to bring in existing pages.', control: 'Upload file' },
                ],
            },
        ],
    },
    {
        found: true,
        topic: 'imports',
        title: 'Import existing content',
        docUrl: 'https://wordpress.org/documentation/article/tools-import-screen/',
        steps: [
            { instruction: 'Open Tools and select Import.', control: 'Import', controlVisible: true },
            {
                instruction: 'Choose Upload file to bring in existing pages.',
                control: 'Upload file',
                controlVisible: true,
            },
        ],
        missingControls: [],
        guidanceAccurate: true,
    },
);

check(
    39,
    'resolveHelpGuidance',
    'Resolving in-product help for an undocumented topic billing returns a not-found result with empty steps and no documentation link.',
    {
        topic: 'billing',
        visibleControls: ['Settings', 'Import'],
        helpTopics: [
            {
                id: 'help-editing',
                topic: 'editing',
                title: 'Edit a page',
                docUrl: 'https://wordpress.org/documentation/article/wordpress-block-editor/',
                steps: [{ instruction: 'Open the block inserter with Add block.', control: 'Add block' }],
            },
        ],
    },
    {
        found: false,
        topic: 'billing',
        title: null,
        docUrl: null,
        steps: [],
        missingControls: [],
        guidanceAccurate: false,
    },
);
