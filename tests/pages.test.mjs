import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { casesFor } from './support/unit.mjs';

const check = casesFor('pages');

// #20 – Page lifecycle from draft to trash
check(
    20,
    'transitionPageStatus',
    'Publishing draft page Onboarding Guide under Handbook sets its status to published with the current UTC timestamp and leaves sibling Draft Notes untouched.',
    {
        pages: [
            {
                id: 101,
                title: 'Handbook',
                slug: 'handbook',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-01T09:00:00Z',
                trashedAt: null,
                updatedAt: '2026-03-01T09:00:00Z',
            },
            {
                id: 102,
                title: 'Onboarding Guide',
                slug: 'onboarding-guide',
                parentId: 101,
                status: 'draft',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: null,
                trashedAt: null,
                updatedAt: '2026-03-09T14:00:00Z',
            },
            {
                id: 103,
                title: 'Draft Notes',
                slug: 'draft-notes',
                parentId: 101,
                status: 'draft',
                visibility: 'public',
                authorId: 'bob',
                publishedAt: null,
                trashedAt: null,
                updatedAt: '2026-03-09T16:00:00Z',
            },
        ],
        pageId: 102,
        nextStatus: 'published',
        actor: { id: 'alice', role: 'editor' },
        now: '2026-03-10T10:00:00Z',
    },
    {
        ok: true,
        pages: [
            {
                id: 101,
                title: 'Handbook',
                slug: 'handbook',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-01T09:00:00Z',
                trashedAt: null,
                updatedAt: '2026-03-01T09:00:00Z',
            },
            {
                id: 102,
                title: 'Onboarding Guide',
                slug: 'onboarding-guide',
                parentId: 101,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-10T10:00:00Z',
                trashedAt: null,
                updatedAt: '2026-03-10T10:00:00Z',
            },
            {
                id: 103,
                title: 'Draft Notes',
                slug: 'draft-notes',
                parentId: 101,
                status: 'draft',
                visibility: 'public',
                authorId: 'bob',
                publishedAt: null,
                trashedAt: null,
                updatedAt: '2026-03-09T16:00:00Z',
            },
        ],
    },
);

check(
    20,
    'transitionPageStatus',
    'Moving published page Onboarding Guide to trash sets its status to trash with a deletion timestamp while leaving parent page Handbook published.',
    {
        pages: [
            {
                id: 101,
                title: 'Handbook',
                slug: 'handbook',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-01T09:00:00Z',
                trashedAt: null,
                updatedAt: '2026-03-01T09:00:00Z',
            },
            {
                id: 102,
                title: 'Onboarding Guide',
                slug: 'onboarding-guide',
                parentId: 101,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-10T10:00:00Z',
                trashedAt: null,
                updatedAt: '2026-03-10T10:00:00Z',
            },
        ],
        pageId: 102,
        nextStatus: 'trash',
        actor: { id: 'alice', role: 'editor' },
        now: '2026-03-11T15:30:00Z',
    },
    {
        ok: true,
        pages: [
            {
                id: 101,
                title: 'Handbook',
                slug: 'handbook',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-01T09:00:00Z',
                trashedAt: null,
                updatedAt: '2026-03-01T09:00:00Z',
            },
            {
                id: 102,
                title: 'Onboarding Guide',
                slug: 'onboarding-guide',
                parentId: 101,
                status: 'trash',
                visibility: 'public',
                authorId: 'alice',
                publishedAt: '2026-03-10T10:00:00Z',
                trashedAt: '2026-03-11T15:30:00Z',
                updatedAt: '2026-03-11T15:30:00Z',
            },
        ],
    },
);

const launchPages = [
    {
        id: 110,
        title: 'Launch Checklist',
        slug: 'launch-checklist',
        parentId: null,
        status: 'published',
        visibility: 'public',
        authorId: 'maya',
        allowedUserIds: [],
    },
    {
        id: 111,
        title: 'Launch Draft',
        slug: 'launch-draft',
        parentId: null,
        status: 'draft',
        visibility: 'public',
        authorId: 'maya',
        allowedUserIds: [],
    },
    {
        id: 112,
        title: 'Launch Budget',
        slug: 'launch-budget',
        parentId: null,
        status: 'published',
        visibility: 'private',
        authorId: 'bob',
        allowedUserIds: ['bob'],
    },
    {
        id: 113,
        title: 'Old Launch Plan',
        slug: 'old-launch-plan',
        parentId: null,
        status: 'trash',
        visibility: 'public',
        authorId: 'maya',
        allowedUserIds: [],
    },
];

check(
    20,
    'listVisiblePages',
    'Searching the page list for Launch as a reader returns only published page Launch Checklist and hides draft, private and trashed matches.',
    { pages: launchPages, query: 'Launch', viewer: { id: null, role: 'reader' } },
    [{ id: 110, title: 'Launch Checklist', slug: 'launch-checklist', parentId: null, status: 'published' }],
);

check(
    20,
    'listVisiblePages',
    'Maya’s Launch search shows the published checklist and her own draft, excluding the private budget and trashed plan.',
    { pages: launchPages, query: 'Launch', viewer: { id: 'maya', role: 'author' } },
    [
        { id: 110, title: 'Launch Checklist', slug: 'launch-checklist', parentId: null, status: 'published' },
        { id: 111, title: 'Launch Draft', slug: 'launch-draft', parentId: null, status: 'draft' },
    ],
);

// #21 – Nested page hierarchies
check(
    21,
    'buildPageTree',
    'Nesting Kickoff Notes under Atlas Brief and Atlas Brief under Atlas Project builds a three-level navigation tree with nested paths and depths.',
    {
        pages: [
            {
                id: 203,
                title: 'Kickoff Notes',
                slug: 'kickoff-notes',
                parentId: 202,
                menuOrder: 1,
                status: 'published',
            },
            {
                id: 201,
                title: 'Atlas Project',
                slug: 'atlas-project',
                parentId: null,
                menuOrder: 1,
                status: 'published',
            },
            {
                id: 202,
                title: 'Atlas Brief',
                slug: 'atlas-brief',
                parentId: 201,
                menuOrder: 1,
                status: 'published',
            },
        ],
    },
    [
        {
            id: 201,
            title: 'Atlas Project',
            slug: 'atlas-project',
            parentId: null,
            path: '/atlas-project',
            depth: 0,
            children: [
                {
                    id: 202,
                    title: 'Atlas Brief',
                    slug: 'atlas-brief',
                    parentId: 201,
                    path: '/atlas-project/atlas-brief',
                    depth: 1,
                    children: [
                        {
                            id: 203,
                            title: 'Kickoff Notes',
                            slug: 'kickoff-notes',
                            parentId: 202,
                            path: '/atlas-project/atlas-brief/kickoff-notes',
                            depth: 2,
                            children: [],
                        },
                    ],
                },
            ],
        },
    ],
);

check(
    21,
    'buildPageTree',
    'Building the navigation tree under Atlas Project orders sibling pages by menu order first and then alphabetically by title when orders tie.',
    {
        pages: [
            {
                id: 201,
                title: 'Atlas Project',
                slug: 'atlas-project',
                parentId: null,
                menuOrder: 1,
                status: 'published',
            },
            {
                id: 204,
                title: 'Meeting Notes',
                slug: 'meeting-notes',
                parentId: 201,
                menuOrder: 2,
                status: 'published',
            },
            {
                id: 205,
                title: 'Decisions',
                slug: 'decisions',
                parentId: 201,
                menuOrder: 2,
                status: 'published',
            },
            {
                id: 202,
                title: 'Atlas Brief',
                slug: 'atlas-brief',
                parentId: 201,
                menuOrder: 1,
                status: 'published',
            },
        ],
    },
    [
        {
            id: 201,
            title: 'Atlas Project',
            slug: 'atlas-project',
            parentId: null,
            path: '/atlas-project',
            depth: 0,
            children: [
                {
                    id: 202,
                    title: 'Atlas Brief',
                    slug: 'atlas-brief',
                    parentId: 201,
                    path: '/atlas-project/atlas-brief',
                    depth: 1,
                    children: [],
                },
                {
                    id: 205,
                    title: 'Decisions',
                    slug: 'decisions',
                    parentId: 201,
                    path: '/atlas-project/decisions',
                    depth: 1,
                    children: [],
                },
                {
                    id: 204,
                    title: 'Meeting Notes',
                    slug: 'meeting-notes',
                    parentId: 201,
                    path: '/atlas-project/meeting-notes',
                    depth: 1,
                    children: [],
                },
            ],
        },
    ],
);

check(
    21,
    'buildPageTree',
    'Building a hierarchy across root pages Atlas and Beacon keeps each project branch separate and omits trashed child Retired Spec from navigation.',
    {
        pages: [
            { id: 210, title: 'Atlas', slug: 'atlas', parentId: null, menuOrder: 1, status: 'published' },
            { id: 211, title: 'Beacon', slug: 'beacon', parentId: null, menuOrder: 2, status: 'published' },
            {
                id: 212,
                title: 'Atlas Brief',
                slug: 'atlas-brief',
                parentId: 210,
                menuOrder: 1,
                status: 'published',
            },
            {
                id: 213,
                title: 'Retired Spec',
                slug: 'retired-spec',
                parentId: 210,
                menuOrder: 2,
                status: 'trash',
            },
            {
                id: 214,
                title: 'Beacon Brief',
                slug: 'beacon-brief',
                parentId: 211,
                menuOrder: 1,
                status: 'published',
            },
        ],
    },
    [
        {
            id: 210,
            title: 'Atlas',
            slug: 'atlas',
            parentId: null,
            path: '/atlas',
            depth: 0,
            children: [
                {
                    id: 212,
                    title: 'Atlas Brief',
                    slug: 'atlas-brief',
                    parentId: 210,
                    path: '/atlas/atlas-brief',
                    depth: 1,
                    children: [],
                },
            ],
        },
        {
            id: 211,
            title: 'Beacon',
            slug: 'beacon',
            parentId: null,
            path: '/beacon',
            depth: 0,
            children: [
                {
                    id: 214,
                    title: 'Beacon Brief',
                    slug: 'beacon-brief',
                    parentId: 211,
                    path: '/beacon/beacon-brief',
                    depth: 1,
                    children: [],
                },
            ],
        },
    ],
);

// #22 – Moving a page to a new parent
check(
    22,
    'movePage',
    'Moving API Spec from parent Product to parent Engineering updates its path to /engineering/api-spec and records a redirect from /product/api-spec.',
    {
        pages: [
            { id: 10, title: 'Product', slug: 'product', parentId: null, path: '/product' },
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: 10, path: '/product/api-spec' },
        ],
        redirects: [],
        pageId: 12,
        newParentId: 11,
    },
    {
        ok: true,
        pages: [
            { id: 10, title: 'Product', slug: 'product', parentId: null, path: '/product' },
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: 11, path: '/engineering/api-spec' },
        ],
        redirects: [{ fromPath: '/product/api-spec', toPath: '/engineering/api-spec', pageId: 12 }],
    },
);

check(
    22,
    'movePage',
    'Moving API Spec to Engineering updates both parent and child paths and redirects while Roadmap stays under Product.',
    {
        pages: [
            { id: 10, title: 'Product', slug: 'product', parentId: null, path: '/product' },
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: 10, path: '/product/api-spec' },
            {
                id: 13,
                title: 'Auth Flow',
                slug: 'auth-flow',
                parentId: 12,
                path: '/product/api-spec/auth-flow',
            },
            { id: 14, title: 'Roadmap', slug: 'roadmap', parentId: 10, path: '/product/roadmap' },
        ],
        redirects: [],
        pageId: 12,
        newParentId: 11,
    },
    {
        ok: true,
        pages: [
            { id: 10, title: 'Product', slug: 'product', parentId: null, path: '/product' },
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: 11, path: '/engineering/api-spec' },
            {
                id: 13,
                title: 'Auth Flow',
                slug: 'auth-flow',
                parentId: 12,
                path: '/engineering/api-spec/auth-flow',
            },
            { id: 14, title: 'Roadmap', slug: 'roadmap', parentId: 10, path: '/product/roadmap' },
        ],
        redirects: [
            { fromPath: '/product/api-spec', toPath: '/engineering/api-spec', pageId: 12 },
            {
                fromPath: '/product/api-spec/auth-flow',
                toPath: '/engineering/api-spec/auth-flow',
                pageId: 13,
            },
        ],
    },
);

check(
    22,
    'movePage',
    'Moving API Spec to the root retargets the old Product link directly to /api-spec.',
    {
        pages: [
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: 11, path: '/engineering/api-spec' },
        ],
        redirects: [{ fromPath: '/product/api-spec', toPath: '/engineering/api-spec', pageId: 12 }],
        pageId: 12,
        newParentId: null,
    },
    {
        ok: true,
        pages: [
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: null, path: '/api-spec' },
        ],
        redirects: [
            { fromPath: '/product/api-spec', toPath: '/api-spec', pageId: 12 },
            { fromPath: '/engineering/api-spec', toPath: '/api-spec', pageId: 12 },
        ],
    },
);

check(
    22,
    'movePage',
    'Attempting to move parent page Product underneath its own descendant Auth Flow returns a circular parent error.',
    {
        pages: [
            { id: 10, title: 'Product', slug: 'product', parentId: null, path: '/product' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: 10, path: '/product/api-spec' },
            {
                id: 13,
                title: 'Auth Flow',
                slug: 'auth-flow',
                parentId: 12,
                path: '/product/api-spec/auth-flow',
            },
        ],
        redirects: [],
        pageId: 10,
        newParentId: 13,
    },
    { ok: false, error: 'circular_parent' },
);

// #23 – One-action page duplication
check(
    23,
    'duplicatePage',
    'Duplicating Q3 Brief creates a sibling draft with the same nested blocks, image and settings. The original stays published.',
    {
        pages: [
            {
                id: 301,
                title: 'Q3 Brief',
                slug: 'q3-brief',
                parentId: 300,
                status: 'published',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'alice',
                createdAt: '2026-02-01T09:00:00Z',
                updatedAt: '2026-02-10T11:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: 901,
                    allowComments: false,
                },
                blocks: [
                    { type: 'paragraph', text: 'Deliver the onboarding refresh by August.' },
                    {
                        type: 'group',
                        innerBlocks: [
                            { type: 'heading', text: 'Milestones' },
                            { type: 'paragraph', text: 'Beta opens July 15.' },
                        ],
                    },
                    { type: 'image', mediaId: 902, alt: 'Q3 timeline chart' },
                ],
            },
        ],
        sourcePageId: 301,
        newPageId: 302,
        actor: { id: 'maya', role: 'editor' },
        now: '2026-03-15T14:00:00Z',
    },
    {
        ok: true,
        pages: [
            {
                id: 301,
                title: 'Q3 Brief',
                slug: 'q3-brief',
                parentId: 300,
                status: 'published',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'alice',
                createdAt: '2026-02-01T09:00:00Z',
                updatedAt: '2026-02-10T11:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: 901,
                    allowComments: false,
                },
                blocks: [
                    { type: 'paragraph', text: 'Deliver the onboarding refresh by August.' },
                    {
                        type: 'group',
                        innerBlocks: [
                            { type: 'heading', text: 'Milestones' },
                            { type: 'paragraph', text: 'Beta opens July 15.' },
                        ],
                    },
                    { type: 'image', mediaId: 902, alt: 'Q3 timeline chart' },
                ],
            },
            {
                id: 302,
                title: 'Copy of Q3 Brief',
                slug: 'q3-brief-copy',
                parentId: 300,
                status: 'draft',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'maya',
                createdAt: '2026-03-15T14:00:00Z',
                updatedAt: '2026-03-15T14:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: 901,
                    allowComments: false,
                },
                blocks: [
                    { type: 'paragraph', text: 'Deliver the onboarding refresh by August.' },
                    {
                        type: 'group',
                        innerBlocks: [
                            { type: 'heading', text: 'Milestones' },
                            { type: 'paragraph', text: 'Beta opens July 15.' },
                        ],
                    },
                    { type: 'image', mediaId: 902, alt: 'Q3 timeline chart' },
                ],
            },
        ],
    },
);

const privatePages = [
    {
        id: 310,
        title: 'Salary Bands',
        slug: 'salary-bands',
        parentId: 305,
        status: 'published',
        visibility: 'private',
        allowedUserIds: ['alice', 'maya'],
        authorId: 'alice',
        createdAt: '2026-01-20T08:00:00Z',
        updatedAt: '2026-01-25T12:00:00Z',
        settings: {
            template: 'default',
            excerpt: 'Compensation bands for 2026.',
            featuredMediaId: null,
            allowComments: false,
        },
        blocks: [{ type: 'paragraph', text: 'Confidential compensation bands.' }],
    },
];

check(
    23,
    'duplicatePage',
    'Copying Salary Bands preserves its private visibility and limits access to Alice and Maya.',
    {
        pages: privatePages,
        sourcePageId: 310,
        newPageId: 311,
        actor: { id: 'maya', role: 'editor' },
        now: '2026-03-16T09:00:00Z',
    },
    {
        ok: true,
        pages: [
            {
                id: 310,
                title: 'Salary Bands',
                slug: 'salary-bands',
                parentId: 305,
                status: 'published',
                visibility: 'private',
                allowedUserIds: ['alice', 'maya'],
                authorId: 'alice',
                createdAt: '2026-01-20T08:00:00Z',
                updatedAt: '2026-01-25T12:00:00Z',
                settings: {
                    template: 'default',
                    excerpt: 'Compensation bands for 2026.',
                    featuredMediaId: null,
                    allowComments: false,
                },
                blocks: [{ type: 'paragraph', text: 'Confidential compensation bands.' }],
            },
            {
                id: 311,
                title: 'Copy of Salary Bands',
                slug: 'salary-bands-copy',
                parentId: 305,
                status: 'draft',
                visibility: 'private',
                allowedUserIds: ['alice', 'maya'],
                authorId: 'maya',
                createdAt: '2026-03-16T09:00:00Z',
                updatedAt: '2026-03-16T09:00:00Z',
                settings: {
                    template: 'default',
                    excerpt: 'Compensation bands for 2026.',
                    featuredMediaId: null,
                    allowComments: false,
                },
                blocks: [{ type: 'paragraph', text: 'Confidential compensation bands.' }],
            },
        ],
    },
);

check(
    23,
    'duplicatePage',
    'Attempting to duplicate private page Salary Bands as author Sam who lacks read access returns a forbidden error.',
    {
        pages: privatePages,
        sourcePageId: 310,
        newPageId: 312,
        actor: { id: 'sam', role: 'author' },
        now: '2026-03-16T09:30:00Z',
    },
    { ok: false, error: 'forbidden' },
);

check(
    23,
    'duplicatePage',
    'Duplicating Q3 Brief when slug q3-brief-copy is already taken assigns unique slug q3-brief-copy-2 to the new draft.',
    {
        pages: [
            {
                id: 301,
                title: 'Q3 Brief',
                slug: 'q3-brief',
                parentId: 300,
                status: 'published',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'alice',
                createdAt: '2026-02-01T09:00:00Z',
                updatedAt: '2026-02-10T11:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: null,
                    allowComments: true,
                },
                blocks: [{ type: 'paragraph', text: 'Deliver the onboarding refresh by August.' }],
            },
            {
                id: 302,
                title: 'Copy of Q3 Brief',
                slug: 'q3-brief-copy',
                parentId: 300,
                status: 'draft',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'maya',
                createdAt: '2026-03-15T14:00:00Z',
                updatedAt: '2026-03-15T14:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: null,
                    allowComments: true,
                },
                blocks: [{ type: 'paragraph', text: 'Deliver the onboarding refresh by August.' }],
            },
        ],
        sourcePageId: 301,
        newPageId: 303,
        actor: { id: 'maya', role: 'editor' },
        now: '2026-03-17T10:00:00Z',
    },
    {
        ok: true,
        pages: [
            {
                id: 301,
                title: 'Q3 Brief',
                slug: 'q3-brief',
                parentId: 300,
                status: 'published',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'alice',
                createdAt: '2026-02-01T09:00:00Z',
                updatedAt: '2026-02-10T11:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: null,
                    allowComments: true,
                },
                blocks: [{ type: 'paragraph', text: 'Deliver the onboarding refresh by August.' }],
            },
            {
                id: 302,
                title: 'Copy of Q3 Brief',
                slug: 'q3-brief-copy',
                parentId: 300,
                status: 'draft',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'maya',
                createdAt: '2026-03-15T14:00:00Z',
                updatedAt: '2026-03-15T14:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: null,
                    allowComments: true,
                },
                blocks: [{ type: 'paragraph', text: 'Deliver the onboarding refresh by August.' }],
            },
            {
                id: 303,
                title: 'Copy of Q3 Brief',
                slug: 'q3-brief-copy-2',
                parentId: 300,
                status: 'draft',
                visibility: 'public',
                allowedUserIds: [],
                authorId: 'maya',
                createdAt: '2026-03-17T10:00:00Z',
                updatedAt: '2026-03-17T10:00:00Z',
                settings: {
                    template: 'project-brief',
                    excerpt: 'Scope and timeline for the Q3 launch.',
                    featuredMediaId: null,
                    allowComments: true,
                },
                blocks: [{ type: 'paragraph', text: 'Deliver the onboarding refresh by August.' }],
            },
        ],
    },
);

// #24 – Internal links between pages
check(
    24,
    'searchLinkTargets',
    'Maya’s “release” search returns Release Checklist and Release Notes in title order and omits the trashed plan.',
    {
        pages: [
            {
                id: 402,
                title: 'Release Notes',
                path: '/docs/release-notes',
                status: 'draft',
                visibility: 'public',
                authorId: 'maya',
                allowedUserIds: [],
            },
            {
                id: 401,
                title: 'Release Checklist',
                path: '/docs/release-checklist',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 403,
                title: 'Old Release Plan',
                path: '/docs/old-release-plan',
                status: 'trash',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 404,
                title: 'Team Roster',
                path: '/team/roster',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        query: 'release',
        viewer: { id: 'maya', role: 'editor' },
    },
    [
        { id: 401, title: 'Release Checklist', path: '/docs/release-checklist', status: 'published' },
        { id: 402, title: 'Release Notes', path: '/docs/release-notes', status: 'draft' },
    ],
);

const linkTargets = [
    { id: 401, title: 'Release Checklist', path: '/docs/release-checklist', status: 'published' },
    { id: 405, title: 'Hotfix Runbook', path: '/docs/hotfix-runbook', status: 'published' },
];

check(
    24,
    'applyInternalLink',
    'Linking the selected phrase release guide inside a paragraph to Release Checklist creates an internal link to /docs/release-checklist while keeping surrounding text intact.',
    {
        segments: [{ type: 'text', text: 'Read the release guide before shipping.' }],
        selection: { start: 9, end: 22 },
        targetPageId: 401,
        pages: linkTargets,
    },
    {
        ok: true,
        segments: [
            { type: 'text', text: 'Read the ' },
            { type: 'link', text: 'release guide', targetPageId: 401, href: '/docs/release-checklist' },
            { type: 'text', text: ' before shipping.' },
        ],
    },
);

check(
    24,
    'applyInternalLink',
    'Retargeting “release guide” to Hotfix Runbook changes the link destination and preserves its visible text.',
    {
        segments: [
            { type: 'text', text: 'Read the ' },
            { type: 'link', text: 'release guide', targetPageId: 401, href: '/docs/release-checklist' },
            { type: 'text', text: ' before shipping.' },
        ],
        selection: { start: 9, end: 22 },
        targetPageId: 405,
        pages: linkTargets,
    },
    {
        ok: true,
        segments: [
            { type: 'text', text: 'Read the ' },
            { type: 'link', text: 'release guide', targetPageId: 405, href: '/docs/hotfix-runbook' },
            { type: 'text', text: ' before shipping.' },
        ],
    },
);

check(
    24,
    'applyInternalLink',
    'Attempting to link the selected phrase release guide to trashed page Old Release Plan returns a target-unavailable error.',
    {
        segments: [{ type: 'text', text: 'Read the release guide before shipping.' }],
        selection: { start: 9, end: 22 },
        targetPageId: 403,
        pages: [{ id: 403, title: 'Old Release Plan', path: '/docs/old-release-plan', status: 'trash' }],
    },
    { ok: false, error: 'target_unavailable' },
);

// #25 – Standalone page references in a document
check(
    25,
    'resolvePageReferences',
    'The index returns keyboard-focusable links to Architecture Overview and Rollout Plan in document order.',
    {
        blocks: [
            { id: 'blk-1', type: 'heading', text: 'Atlas Index' },
            { id: 'blk-2', type: 'page-link', targetPageId: 502, label: null },
            { id: 'blk-3', type: 'button-link', targetPageId: 503, label: 'Open Rollout Plan' },
        ],
        pages: [
            {
                id: 502,
                title: 'Architecture Overview',
                path: '/atlas/architecture-overview',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 503,
                title: 'Rollout Plan',
                path: '/atlas/rollout-plan',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [
        {
            blockId: 'blk-2',
            blockType: 'page-link',
            targetPageId: 502,
            label: 'Architecture Overview',
            href: '/atlas/architecture-overview',
            tabIndex: 0,
        },
        {
            blockId: 'blk-3',
            blockType: 'button-link',
            targetPageId: 503,
            label: 'Open Rollout Plan',
            href: '/atlas/rollout-plan',
            tabIndex: 0,
        },
    ],
);

check(
    25,
    'resolvePageReferences',
    'Renaming and moving Architecture Overview updates its label and target while preserving the custom button text.',
    {
        blocks: [
            { id: 'blk-2', type: 'page-link', targetPageId: 502, label: null },
            { id: 'blk-3', type: 'button-link', targetPageId: 503, label: 'Open Rollout Plan' },
        ],
        pages: [
            {
                id: 502,
                title: 'System Architecture',
                path: '/atlas/system-architecture',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 503,
                title: 'Rollout Plan',
                path: '/atlas/launch/rollout-plan',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [
        {
            blockId: 'blk-2',
            blockType: 'page-link',
            targetPageId: 502,
            label: 'System Architecture',
            href: '/atlas/system-architecture',
            tabIndex: 0,
        },
        {
            blockId: 'blk-3',
            blockType: 'button-link',
            targetPageId: 503,
            label: 'Open Rollout Plan',
            href: '/atlas/launch/rollout-plan',
            tabIndex: 0,
        },
    ],
);

check(
    25,
    'resolvePageReferences',
    'Resolving standalone references for a reader includes published Architecture Overview and omits references to draft Secret Metrics and trashed Legacy Notes.',
    {
        blocks: [
            { id: 'blk-2', type: 'page-link', targetPageId: 502, label: null },
            { id: 'blk-4', type: 'page-link', targetPageId: 504, label: null },
            { id: 'blk-5', type: 'button-link', targetPageId: 505, label: 'Read Legacy Notes' },
        ],
        pages: [
            {
                id: 502,
                title: 'Architecture Overview',
                path: '/atlas/architecture-overview',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 504,
                title: 'Secret Metrics',
                path: '/atlas/secret-metrics',
                status: 'draft',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 505,
                title: 'Legacy Notes',
                path: '/atlas/legacy-notes',
                status: 'trash',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [
        {
            blockId: 'blk-2',
            blockType: 'page-link',
            targetPageId: 502,
            label: 'Architecture Overview',
            href: '/atlas/architecture-overview',
            tabIndex: 0,
        },
    ],
);

// #26 – Automatic backlinks for incoming page references
check(
    26,
    'getBacklinks',
    'Computing backlinks for ADR 014 Caching returns both Checkout Brief and Perf Review once each even when Checkout Brief cites it twice.',
    {
        targetPageId: 600,
        pages: [
            {
                id: 600,
                title: 'ADR 014 Caching',
                path: '/engineering/adr-014-caching',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [],
            },
            {
                id: 601,
                title: 'Checkout Brief',
                path: '/product/checkout-brief',
                status: 'published',
                visibility: 'public',
                authorId: 'maya',
                allowedUserIds: [],
                blocks: [
                    {
                        id: 'b-1',
                        type: 'paragraph',
                        segments: [
                            { type: 'text', text: 'Follow ' },
                            {
                                type: 'link',
                                text: 'the caching decision',
                                targetPageId: 600,
                                href: '/engineering/adr-014-caching',
                            },
                            { type: 'text', text: ' during checkout.' },
                        ],
                    },
                    { id: 'b-2', type: 'page-link', targetPageId: 600, label: null },
                ],
            },
            {
                id: 602,
                title: 'Perf Review',
                path: '/engineering/perf-review',
                status: 'published',
                visibility: 'public',
                authorId: 'bob',
                allowedUserIds: [],
                blocks: [{ id: 'b-3', type: 'button-link', targetPageId: 600, label: 'See Caching ADR' }],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [
        { pageId: 601, title: 'Checkout Brief', path: '/product/checkout-brief' },
        { pageId: 602, title: 'Perf Review', path: '/engineering/perf-review' },
    ],
);

check(
    26,
    'getBacklinks',
    'Computing backlinks for ADR 014 Caching after removing the link from Perf Review and trashing Old Migration Note returns only active source Checkout Brief.',
    {
        targetPageId: 600,
        pages: [
            {
                id: 600,
                title: 'ADR 014 Caching',
                path: '/engineering/adr-014-caching',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [],
            },
            {
                id: 601,
                title: 'Checkout Brief',
                path: '/product/checkout-brief',
                status: 'published',
                visibility: 'public',
                authorId: 'maya',
                allowedUserIds: [],
                blocks: [{ id: 'b-2', type: 'page-link', targetPageId: 600, label: null }],
            },
            {
                id: 602,
                title: 'Perf Review',
                path: '/engineering/perf-review',
                status: 'published',
                visibility: 'public',
                authorId: 'bob',
                allowedUserIds: [],
                blocks: [
                    {
                        id: 'b-3',
                        type: 'paragraph',
                        segments: [{ type: 'text', text: 'Updated after cache removal.' }],
                    },
                ],
            },
            {
                id: 603,
                title: 'Old Migration Note',
                path: '/engineering/old-migration-note',
                status: 'trash',
                visibility: 'public',
                authorId: 'bob',
                allowedUserIds: [],
                blocks: [{ id: 'b-4', type: 'page-link', targetPageId: 600, label: null }],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [{ pageId: 601, title: 'Checkout Brief', path: '/product/checkout-brief' }],
);

check(
    26,
    'getBacklinks',
    'Computing backlinks for ADR 014 Caching for a reader hides private source Executive Budget and draft source Draft Postmortem so their titles and paths are never disclosed.',
    {
        targetPageId: 600,
        pages: [
            {
                id: 600,
                title: 'ADR 014 Caching',
                path: '/engineering/adr-014-caching',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [],
            },
            {
                id: 601,
                title: 'Checkout Brief',
                path: '/product/checkout-brief',
                status: 'published',
                visibility: 'public',
                authorId: 'maya',
                allowedUserIds: [],
                blocks: [{ id: 'b-2', type: 'page-link', targetPageId: 600, label: null }],
            },
            {
                id: 604,
                title: 'Executive Budget',
                path: '/finance/executive-budget',
                status: 'published',
                visibility: 'private',
                authorId: 'alice',
                allowedUserIds: ['alice'],
                blocks: [{ id: 'b-5', type: 'page-link', targetPageId: 600, label: null }],
            },
            {
                id: 605,
                title: 'Draft Postmortem',
                path: '/engineering/draft-postmortem',
                status: 'draft',
                visibility: 'public',
                authorId: 'bob',
                allowedUserIds: [],
                blocks: [{ id: 'b-6', type: 'page-link', targetPageId: 600, label: null }],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [{ pageId: 601, title: 'Checkout Brief', path: '/product/checkout-brief' }],
);

check(
    26,
    'getBacklinks',
    'Computing backlinks for ADR 014 Caching when the page only links to itself excludes the self-reference and returns an empty list.',
    {
        targetPageId: 600,
        pages: [
            {
                id: 600,
                title: 'ADR 014 Caching',
                path: '/engineering/adr-014-caching',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [
                    {
                        id: 'b-7',
                        type: 'paragraph',
                        segments: [
                            {
                                type: 'link',
                                text: 'Top of this document',
                                targetPageId: 600,
                                href: '/engineering/adr-014-caching',
                            },
                        ],
                    },
                ],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [],
);

// #27 – Stable block anchors and deep links
const pricingPage = {
    id: 701,
    path: '/handbook/pricing',
    blocks: [
        { id: 'h-10', type: 'heading', text: 'Pricing FAQ', anchor: 'pricing-faq' },
        { id: 'p-42', type: 'paragraph', text: 'Annual plans include a 20 percent discount.', anchor: null },
    ],
};

check(
    27,
    'buildBlockDeepLink',
    'Copying a direct link to paragraph p-42 with no manual anchor on /handbook/pricing generates stable deep link /handbook/pricing#block-p-42.',
    { page: pricingPage, blockId: 'p-42' },
    { ok: true, anchor: 'block-p-42', href: '/handbook/pricing#block-p-42' },
);

check(
    27,
    'buildBlockDeepLink',
    'Copying a direct link to heading h-10 with manual anchor pricing-faq on /handbook/pricing preserves the existing anchor in /handbook/pricing#pricing-faq.',
    { page: pricingPage, blockId: 'h-10' },
    { ok: true, anchor: 'pricing-faq', href: '/handbook/pricing#pricing-faq' },
);

check(
    27,
    'resolveBlockDeepLink',
    'Opening /handbook/pricing#block-p-42 after paragraph p-42 is moved below newly inserted blocks still resolves to paragraph p-42 at its updated position.',
    {
        href: '/handbook/pricing#block-p-42',
        pages: [
            {
                id: 701,
                path: '/handbook/pricing',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [
                    {
                        id: 'p-50',
                        type: 'paragraph',
                        text: 'Updated pricing takes effect in April.',
                        anchor: null,
                    },
                    { id: 'h-10', type: 'heading', text: 'Pricing FAQ', anchor: 'pricing-faq' },
                    {
                        id: 'p-42',
                        type: 'paragraph',
                        text: 'Annual plans include a 20 percent discount.',
                        anchor: null,
                    },
                ],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    { ok: true, pageId: 701, blockId: 'p-42', blockIndex: 2, blockType: 'paragraph' },
);

check(
    27,
    'resolveBlockDeepLink',
    'Opening /handbook/salary-bands#block-p-99 on a private page as a reader without access returns a forbidden error instead of locating the block.',
    {
        href: '/handbook/salary-bands#block-p-99',
        pages: [
            {
                id: 702,
                path: '/handbook/salary-bands',
                status: 'published',
                visibility: 'private',
                authorId: 'alice',
                allowedUserIds: ['alice'],
                blocks: [
                    { id: 'p-99', type: 'paragraph', text: 'Senior band starts at level 5.', anchor: null },
                ],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    { ok: false, error: 'forbidden' },
);

// #28 – Breadcrumbs showing the path to parent pages
check(
    28,
    'buildBreadcrumbs',
    'Opening deeply nested page Cache Design builds a four-step breadcrumb trail from Workspace through Engineering and RFCs with only Cache Design marked as current.',
    {
        pageId: 804,
        pages: [
            {
                id: 801,
                title: 'Workspace',
                path: '/workspace',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 802,
                title: 'Engineering',
                path: '/workspace/engineering',
                parentId: 801,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 803,
                title: 'RFCs',
                path: '/workspace/engineering/rfcs',
                parentId: 802,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 804,
                title: 'Cache Design',
                path: '/workspace/engineering/rfcs/cache-design',
                parentId: 803,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [
        { pageId: 801, title: 'Workspace', href: '/workspace', isCurrent: false },
        { pageId: 802, title: 'Engineering', href: '/workspace/engineering', isCurrent: false },
        { pageId: 803, title: 'RFCs', href: '/workspace/engineering/rfcs', isCurrent: false },
        {
            pageId: 804,
            title: 'Cache Design',
            href: '/workspace/engineering/rfcs/cache-design',
            isCurrent: true,
        },
    ],
);

check(
    28,
    'buildBreadcrumbs',
    'Building breadcrumbs for Cache Design after it is moved under Product and Specs reflects the new branch trail through /workspace/product/specs.',
    {
        pageId: 804,
        pages: [
            {
                id: 801,
                title: 'Workspace',
                path: '/workspace',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 802,
                title: 'Engineering',
                path: '/workspace/engineering',
                parentId: 801,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 805,
                title: 'Product',
                path: '/workspace/product',
                parentId: 801,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 806,
                title: 'Specs',
                path: '/workspace/product/specs',
                parentId: 805,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 804,
                title: 'Cache Design',
                path: '/workspace/product/specs/cache-design',
                parentId: 806,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [
        { pageId: 801, title: 'Workspace', href: '/workspace', isCurrent: false },
        { pageId: 805, title: 'Product', href: '/workspace/product', isCurrent: false },
        { pageId: 806, title: 'Specs', href: '/workspace/product/specs', isCurrent: false },
        {
            pageId: 804,
            title: 'Cache Design',
            href: '/workspace/product/specs/cache-design',
            isCurrent: true,
        },
    ],
);

check(
    28,
    'buildBreadcrumbs',
    'Building breadcrumbs for top-level page Workspace with no parent returns a single current-page entry.',
    {
        pageId: 801,
        pages: [
            {
                id: 801,
                title: 'Workspace',
                path: '/workspace',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [{ pageId: 801, title: 'Workspace', href: '/workspace', isCurrent: true }],
);

check(
    28,
    'buildBreadcrumbs',
    'Building breadcrumbs for draft page Unreleased Roadmap as a reader returns an empty trail so the restricted page and its parent path are not exposed.',
    {
        pageId: 807,
        pages: [
            {
                id: 801,
                title: 'Workspace',
                path: '/workspace',
                parentId: null,
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 807,
                title: 'Unreleased Roadmap',
                path: '/workspace/unreleased-roadmap',
                parentId: 801,
                status: 'draft',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
        ],
        viewer: { id: null, role: 'reader' },
    },
    [],
);

// #22 – Regression cases: descendant paths, duplicate slugs, successive moves, and access changes
check(
    22,
    'resolvePagePath',
    'Resolving an old descendant path after successive moves returns a single-hop 301 directly to the current path.',
    {
        pages: [
            { id: 10, title: 'Product', slug: 'product', parentId: null, path: '/product', status: 'published' },
            { id: 11, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering', status: 'published' },
            { id: 12, title: 'API Spec', slug: 'api-spec', parentId: null, path: '/api-spec', status: 'published' },
            { id: 13, title: 'Auth Flow', slug: 'auth-flow', parentId: 12, path: '/api-spec/auth-flow', status: 'published' },
        ],
        redirects: [
            { fromPath: '/product/api-spec', toPath: '/api-spec', pageId: 12 },
            { fromPath: '/product/api-spec/auth-flow', toPath: '/api-spec/auth-flow', pageId: 13 },
            { fromPath: '/engineering/api-spec/auth-flow', toPath: '/api-spec/auth-flow', pageId: 13 },
        ],
        path: '/product/api-spec/auth-flow',
        viewer: { id: null, role: 'reader' },
    },
    { ok: true, status: 301, redirected: true, hops: 1, pageId: 13, path: '/api-spec/auth-flow' },
);

check(
    22,
    'resolvePagePath',
    'With duplicate overview slugs under separate parents, an old moved path redirects to the moved page and never guesses another same-slug page.',
    {
        pages: [
            { id: 20, title: 'Archive', slug: 'archive', parentId: null, path: '/archive', status: 'published' },
            { id: 21, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering', status: 'published' },
            { id: 22, title: 'Product Overview', slug: 'overview', parentId: 20, path: '/archive/overview', status: 'published' },
            { id: 23, title: 'Engineering Overview', slug: 'overview', parentId: 21, path: '/engineering/overview', status: 'published' },
        ],
        redirects: [{ fromPath: '/product/overview', toPath: '/archive/overview', pageId: 22 }],
        path: '/product/overview',
        viewer: { id: null, role: 'reader' },
    },
    { ok: true, status: 301, redirected: true, hops: 1, pageId: 22, path: '/archive/overview' },
);

check(
    22,
    'resolvePagePath',
    'Requesting an unrecorded hierarchical path with a duplicate slug returns 404 instead of guessing a sibling parent page.',
    {
        pages: [
            { id: 21, title: 'Engineering', slug: 'engineering', parentId: null, path: '/engineering', status: 'published' },
            { id: 23, title: 'Engineering Overview', slug: 'overview', parentId: 21, path: '/engineering/overview', status: 'published' },
        ],
        redirects: [],
        path: '/product/overview',
        viewer: { id: null, role: 'reader' },
    },
    { ok: false, status: 404, error: 'not_found' },
);

check(
    22,
    'resolvePagePath',
    'An old moved path whose target became private denies unauthorized readers with 404 while redirecting granted readers.',
    {
        pages: [
            {
                id: 22,
                title: 'Moved Secret',
                slug: 'overview',
                parentId: 20,
                path: '/archive/overview',
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'clara', level: 'read', revoked: true }],
            },
        ],
        redirects: [{ fromPath: '/product/overview', toPath: '/archive/overview', pageId: 22 }],
        path: '/product/overview',
        viewer: { id: 'clara', role: 'reader' },
    },
    { ok: false, status: 404, error: 'denied' },
);

check(
    22,
    'resolvePagePath',
    'An ambiguous old path claimed by two distinct moved pages returns 404 instead of picking one arbitrarily.',
    {
        pages: [
            { id: 22, title: 'Overview A', slug: 'overview', parentId: 20, path: '/archive/overview', status: 'published' },
            { id: 24, title: 'Overview B', slug: 'overview', parentId: 21, path: '/engineering/overview', status: 'published' },
        ],
        redirects: [
            { fromPath: '/product/overview', toPath: '/archive/overview', pageId: 22 },
            { fromPath: '/product/overview', toPath: '/engineering/overview', pageId: 24 },
        ],
        path: '/product/overview',
        viewer: { id: null, role: 'reader' },
    },
    { ok: false, status: 404, error: 'ambiguous' },
);

// #23 – Regression cases: metadata allowlist, fresh nested block IDs, and isolated collaboration state
check(
    23,
    'filterDuplicateMeta',
    'Allowlisting duplicate metadata keeps template, thumbnail, icon, and visibility while dropping sharing grants, editorial notes, and wiki review state.',
    {
        _wp_page_template: 'brief.php',
        _thumbnail_id: 901,
        footnotes: '[]',
        _wp_mem_icon: 'doc',
        _wp_mem_visibility: 'private',
        _wp_mem_sharing_grants: [{ user_id: 3, level: 'view', revoked_at: 1700000000 }],
        _wp_mem_sharing_links: [{ id: 'lnk_1' }],
        _wp_mem_sharing_invites: [{ id: 'inv_1' }],
        _wp_mem_editorial_notes: [{ id: 'note_1', text: 'Private review note' }],
        _wp_mem_collab_revision: 7,
        _wp_mem_resharing_policy: 'owner_only',
        _wp_mem_explicit_public: true,
        _wp_mem_wiki_review_status: 'verified',
        _wp_mem_old_page_path: 'product/brief',
    },
    {
        _wp_page_template: 'brief.php',
        _thumbnail_id: 901,
        footnotes: '[]',
        _wp_mem_icon: 'doc',
        _wp_mem_visibility: 'private',
    },
);

check(
    23,
    'duplicatePage',
    'Duplicating a shared page with block IDs and collaboration metadata regenerates nested block IDs and starts with clean sharing and discussion metadata.',
    {
        pages: [
            {
                id: 320,
                title: 'Agenda',
                slug: 'agenda',
                parentId: 300,
                status: 'published',
                visibility: 'private',
                allowedUserIds: ['alice'],
                authorId: 'alice',
                createdAt: '2026-03-01T09:00:00Z',
                updatedAt: '2026-03-01T09:00:00Z',
                settings: { template: 'default', excerpt: 'Weekly agenda.', featuredMediaId: 901, allowComments: true },
                meta: {
                    _thumbnail_id: 901,
                    _wp_mem_visibility: 'private',
                    _wp_mem_sharing_grants: [{ user_id: 3, level: 'edit', revoked_at: 1700000000 }],
                    _wp_mem_editorial_notes: [{ id: 'n1', body: 'Do not copy this note.' }],
                },
                blocks: [
                    { type: 'paragraph', wpMemBlockId: 'b-src-1', text: 'Callout summary.' },
                    {
                        type: 'group',
                        innerBlocks: [{ type: 'paragraph', wpMemBlockId: 'b-src-2', text: 'Nested item.' }],
                    },
                ],
            },
        ],
        sourcePageId: 320,
        newPageId: 321,
        actor: { id: 'alice', role: 'editor' },
        now: '2026-03-20T10:00:00Z',
    },
    {
        ok: true,
        pages: [
            {
                id: 320,
                title: 'Agenda',
                slug: 'agenda',
                parentId: 300,
                status: 'published',
                visibility: 'private',
                allowedUserIds: ['alice'],
                authorId: 'alice',
                createdAt: '2026-03-01T09:00:00Z',
                updatedAt: '2026-03-01T09:00:00Z',
                settings: { template: 'default', excerpt: 'Weekly agenda.', featuredMediaId: 901, allowComments: true },
                meta: {
                    _thumbnail_id: 901,
                    _wp_mem_visibility: 'private',
                    _wp_mem_sharing_grants: [{ user_id: 3, level: 'edit', revoked_at: 1700000000 }],
                    _wp_mem_editorial_notes: [{ id: 'n1', body: 'Do not copy this note.' }],
                },
                blocks: [
                    { type: 'paragraph', wpMemBlockId: 'b-src-1', text: 'Callout summary.' },
                    {
                        type: 'group',
                        innerBlocks: [{ type: 'paragraph', wpMemBlockId: 'b-src-2', text: 'Nested item.' }],
                    },
                ],
            },
            {
                id: 321,
                title: 'Copy of Agenda',
                slug: 'agenda-copy',
                parentId: 300,
                status: 'draft',
                visibility: 'private',
                allowedUserIds: ['alice'],
                authorId: 'alice',
                createdAt: '2026-03-20T10:00:00Z',
                updatedAt: '2026-03-20T10:00:00Z',
                settings: { template: 'default', excerpt: 'Weekly agenda.', featuredMediaId: 901, allowComments: true },
                meta: {
                    _thumbnail_id: 901,
                    _wp_mem_visibility: 'private',
                },
                blocks: [
                    { type: 'paragraph', wpMemBlockId: 'b-copy-1', text: 'Callout summary.' },
                    {
                        type: 'group',
                        innerBlocks: [{ type: 'paragraph', wpMemBlockId: 'b-copy-2', text: 'Nested item.' }],
                    },
                ],
            },
        ],
    },
);

// #25 – Regression cases: default vs custom labels after rename, revoked access, and external button URLs
check(
    25,
    'resolvePageReferences',
    'Saved default labels matching a previous target title update on rename while deliberate button text and external URLs stay intact, and revoked private targets are omitted.',
    {
        blocks: [
            { id: 'blk-1', type: 'page-link', targetPageId: 510, label: 'Architecture Overview' },
            { id: 'blk-2', type: 'button-link', targetPageId: 510, label: 'Open Architecture' },
            { id: 'blk-3', type: 'button-link', targetPageId: 511, label: 'Private Brief' },
            { id: 'blk-4', type: 'button-link', targetPageId: null, label: 'External Docs', href: 'https://example.test/docs' },
        ],
        pages: [
            {
                id: 510,
                title: 'Platform Architecture',
                previousTitles: ['Architecture Overview'],
                path: '/engineering/platform-architecture',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 511,
                title: 'Private Brief',
                path: '/finance/private-brief',
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'clara', level: 'read', revoked: true }],
            },
        ],
        viewer: { id: 'clara', role: 'reader' },
    },
    [
        {
            blockId: 'blk-1',
            blockType: 'page-link',
            targetPageId: 510,
            label: 'Platform Architecture',
            href: '/engineering/platform-architecture',
            tabIndex: 0,
        },
        {
            blockId: 'blk-2',
            blockType: 'button-link',
            targetPageId: 510,
            label: 'Open Architecture',
            href: '/engineering/platform-architecture',
            tabIndex: 0,
        },
        {
            blockId: 'blk-4',
            blockType: 'button-link',
            targetPageId: null,
            label: 'External Docs',
            href: 'https://example.test/docs',
            tabIndex: 0,
        },
    ],
);

// #26 – Regression cases: moved post-name paths, workspace reader links, and explicit page grants
check(
    26,
    'getBacklinks',
    'Backlinks survive target moves via old paths, index workspace reader links once, and include explicitly shared private sources until their grant is revoked.',
    {
        targetPageId: 620,
        pages: [
            {
                id: 620,
                title: 'Cache Spec',
                path: '/engineering/cache-spec',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [],
            },
            {
                id: 621,
                title: 'Moved Citation',
                path: '/product/moved-citation',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                allowedUserIds: [],
                blocks: [
                    {
                        id: 'b-old',
                        type: 'paragraph',
                        segments: [{ type: 'link', text: 'Old path', href: '/product/cache-spec' }],
                    },
                    {
                        id: 'b-ws',
                        type: 'paragraph',
                        segments: [{ type: 'link', text: 'Workspace link', href: '#/read/620' }],
                    },
                ],
            },
            {
                id: 622,
                title: 'Shared Private Notes',
                path: '/ops/shared-private-notes',
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'clara', level: 'read', revoked: false }],
                blocks: [
                    {
                        id: 'b-shared',
                        type: 'paragraph',
                        segments: [{ type: 'link', text: 'Workspace link', href: '/wp-admin/admin.php?page=wp-mem#/read/620' }],
                    },
                ],
            },
            {
                id: 623,
                title: 'Revoked Private Notes',
                path: '/ops/revoked-private-notes',
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'clara', level: 'read', revoked: true }],
                blocks: [{ id: 'b-revoked', type: 'page-link', targetPageId: 620, label: null }],
            },
        ],
        redirects: [{ fromPath: '/product/cache-spec', toPath: '/engineering/cache-spec', pageId: 620 }],
        viewer: { id: 'clara', role: 'reader' },
    },
    [
        { pageId: 621, title: 'Moved Citation', path: '/product/moved-citation' },
        { pageId: 622, title: 'Shared Private Notes', path: '/ops/shared-private-notes' },
    ],
);

// #24 – Regression #491: internal, private, draft, granted, password-locked, revoked, and many inaccessible matches before a readable one
check(
    24,
    'searchLinkTargets',
    'Link target search returns readable Public, Internal, and granted pages for a site member, excludes locked/revoked/trashed pages, and finds a readable match ordered after more than 100 inaccessible matches.',
    {
        pages: [
            ...Array.from({ length: 110 }, (_, i) => ({
                id: 7000 + i,
                title: `A${String(i).padStart(3, '0')} Scope Secret`,
                path: `/private/a${i}`,
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                allowedUserIds: [],
            })),
            {
                id: 7201,
                title: 'Scope Internal Guide',
                path: '/docs/scope-internal-guide',
                status: 'private',
                visibility: 'internal',
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 7202,
                title: 'Scope Locked Public',
                path: '/docs/scope-locked-public',
                status: 'published',
                visibility: 'public',
                passwordProtected: true,
                authorId: 'alice',
                allowedUserIds: [],
            },
            {
                id: 7203,
                title: 'Scope Granted Draft',
                path: '/docs/scope-granted-draft',
                status: 'draft',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'clara', level: 'read', revoked: false }],
            },
            {
                id: 7204,
                title: 'Scope Revoked Private',
                path: '/docs/scope-revoked-private',
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'clara', level: 'read', revoked: true }],
            },
            {
                id: 7205,
                title: 'Scope Trashed Page',
                path: '/docs/scope-trashed-page',
                status: 'trash',
                visibility: 'public',
                authorId: 'alice',
            },
            {
                id: 7206,
                title: 'Z999 Scope Public',
                path: '/docs/z999-scope-public',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
            },
        ],
        query: 'Scope',
        limit: 10,
        viewer: { id: 'clara', role: 'reader' },
    },
    [
        { id: 7203, title: 'Scope Granted Draft', path: '/docs/scope-granted-draft', status: 'draft' },
        { id: 7201, title: 'Scope Internal Guide', path: '/docs/scope-internal-guide', status: 'private' },
        { id: 7206, title: 'Z999 Scope Public', path: '/docs/z999-scope-public', status: 'published' },
    ],
);

check(
    24,
    'searchLinkTargets',
    'A page-only guest cannot discover Internal pages without an explicit grant.',
    {
        pages: [
            {
                id: 7301,
                title: 'Scope Internal Guide',
                path: '/docs/scope-internal-guide',
                status: 'private',
                visibility: 'internal',
                authorId: 'alice',
            },
            {
                id: 7302,
                title: 'Scope Guest Granted',
                path: '/docs/scope-guest-granted',
                status: 'private',
                visibility: 'private',
                authorId: 'alice',
                grants: [{ userId: 'guest-1', level: 'read', revoked: false }],
            },
        ],
        query: 'Scope',
        viewer: { id: 'guest-1', role: 'reader', accountScope: 'guest' },
    },
    [
        { id: 7302, title: 'Scope Guest Granted', path: '/docs/scope-guest-granted', status: 'private' },
    ],
);

// #25 – Regression #491: internal page references visible to site members and hidden from scoped guests
check(
    25,
    'resolvePageReferences',
    'Standalone reference to an Internal page resolves for a site member and is omitted for an ungranted page-only guest.',
    {
        blocks: [{ id: 'blk-int', type: 'page-link', targetPageId: 7401, label: 'Restricted page' }],
        pages: [
            {
                id: 7401,
                title: 'Internal Handbook',
                path: '/docs/internal-handbook',
                status: 'private',
                visibility: 'internal',
                authorId: 'alice',
            },
        ],
        viewer: { id: 'clara', role: 'reader' },
    },
    [
        {
            blockId: 'blk-int',
            blockType: 'page-link',
            targetPageId: 7401,
            label: 'Internal Handbook',
            href: '/docs/internal-handbook',
            tabIndex: 0,
        },
    ],
);

// #26 – Regression #491: Internal citing page appears in backlinks for site member and stays hidden from ungranted page-only guest
check(
    26,
    'getBacklinks',
    'Backlinks include an Internal citing page for a site member and deduplicate repeated references.',
    {
        targetPageId: 7501,
        pages: [
            {
                id: 7501,
                title: 'Shared Target',
                path: '/docs/shared-target',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
                blocks: [],
            },
            {
                id: 7502,
                title: 'Internal Referrer',
                path: '/docs/internal-referrer',
                status: 'private',
                visibility: 'internal',
                authorId: 'alice',
                blocks: [
                    {
                        id: 'b-1',
                        type: 'paragraph',
                        segments: [
                            { type: 'link', text: 'First link', href: '/?page_id=7501' },
                            { type: 'link', text: 'Second link', href: '/docs/shared-target' },
                        ],
                    },
                ],
            },
        ],
        viewer: { id: 'clara', role: 'reader' },
    },
    [
        { pageId: 7502, title: 'Internal Referrer', path: '/docs/internal-referrer' },
    ],
);

// Exercise the CLI scanner without WordPress. The Abilities tests use the core tag processor.
function renderPrivateLinkAsVisitor(html) {
    return execFileSync('php', ['-r', `
        define('ABSPATH', __DIR__ . '/');
        class WP_Post {
            public $ID = 7, $post_type = 'page', $post_status = 'private';
            public $post_title = 'Budget plan', $post_name = 'budget-491';
        }
        function get_post($id) { return 7 === $id ? new WP_Post() : null; }
        function absint($value) { return abs((int) $value); }
        function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        function esc_html__($label) { return $label; }
        function wp_strip_all_tags($text) { return strip_tags($text); }
        require 'includes/features/24.php';
        echo wp_mem_feature_24_resolve_inline_links_html(stream_get_contents(STDIN), 0);
    `], { input: html, encoding: 'utf8' });
}

test('#24 an unclosed link stops before surrounding markup and later links (#491)', () => {
    const open = '<a title="a > b" href="/budget-491/" data-type="page" data-id="7">';
    const masked = '<span class="wp-mem-restricted-link" aria-disabled="true">Restricted page</span>';
    const between = '</p><!-- /wp:paragraph -->\n<p><strong>Keep this</strong> ';
    assert.equal(
        renderPrivateLinkAsVisitor(`<p>${open}Budget plan${between}${open}Budget plan</a></p>`),
        `<p>${masked}${between}${masked}</p>`
    );
    assert.equal(renderPrivateLinkAsVisitor(`${open}Budget plan <em>Later</em>`), `${masked} <em>Later</em>`);
    assert.equal(renderPrivateLinkAsVisitor(`${open} <strong><em>Budget plan</em></strong></p><hr>`), `${masked}</p><hr>`);
    assert.equal(renderPrivateLinkAsVisitor(`${open}\n  Budget plan</p><hr>`), `${masked}</p><hr>`);
    assert.equal(renderPrivateLinkAsVisitor(`${open}<img src="keep.jpg"><br>`), `${masked}<img src="keep.jpg"><br>`);
    assert.equal(renderPrivateLinkAsVisitor(`${open}<strong>custom</strong></a>`), masked.replace('Restricted page', '<strong>custom</strong>'));
    assert.equal(renderPrivateLinkAsVisitor(`${open}Budget plan\nLater`), `${masked}\nLater`);
    assert.equal(renderPrivateLinkAsVisitor(`${open}Budget plan</p><hr>`), `${masked}</p><hr>`);
});

test('#24 stray inline closing tags do not truncate a restricted label (#491)', () => {
    const open = '<a data-type="page" data-id="7">';
    for (const label of ['</span>Budget plan', 'Bud</em>get plan', '<strong>Budget</i> plan</strong>', 'budget-</s>491']) {
        const html = renderPrivateLinkAsVisitor(`<p>${open}${label}</p><p>Keep this</p>`);
        assert.equal(html.replace(/<[^>]+>/g, ''), 'Restricted pageKeep this');
    }
});

test('#24 markup kept after masking never carries private labels in attributes (#491)', () => {
    const open = '<a data-type="page" data-id="7">';
    const image = '<img src="keep.jpg" alt="Budget plan" title="budget-491" aria-label="Budget&#32;plan">';
    const tail = 'Budget <em title="Budget plan" data-note="budget-491" aria-label="Budget plan">plan, more</em>';
    const html = renderPrivateLinkAsVisitor(`<p>${open}${image}${tail}</p>`);
    assert.doesNotMatch(html, /budget|491/i);
    assert.match(html, /src="keep.jpg"/);
    assert.match(html, /<em>, more<\/em>/);
    assert.doesNotMatch(renderPrivateLinkAsVisitor(`${open}${image}</p>`), /budget|491/i);
    const descriptive = renderPrivateLinkAsVisitor(`${open}<img src="graph.jpg" alt="Quarterly trend">Budget plan</p>`);
    assert.match(descriptive, /alt="Quarterly trend"/);
});

test('#24 malformed UTF-8 cannot bypass restricted label recovery or shift later markup (#491)', () => {
    const open = '<a data-type="page" data-id="7">';
    const invalid = Buffer.from([0xff]);
    const input = Buffer.concat([
        Buffer.from(open + 'Budget plan '), invalid, Buffer.from(' <em>Keep</em></p><p>' + open + 'Bud'),
        invalid, Buffer.from('get plan</p><p>' + open), invalid, Buffer.from('budget-491</p><p>Café</p>'),
    ]);
    const rendered = renderPrivateLinkAsVisitor(input);
    assert.doesNotMatch(rendered, /budget|plan|491|warning/i);
    assert.equal(rendered.match(/Restricted page/g)?.length, 3);
    assert.ok(rendered.includes('<em>Keep</em>'));
    assert.ok(rendered.endsWith('<p>Café</p>'));
});

test('#24 Unicode spaces delimit private titles without changing the following bytes (#491)', () => {
    const open = '<a data-type="page" data-id="7">';
    for (const space of ['\u2003', '\u202f', '\u3000', '\u00a0', '&emsp;', '&#x2003;']) {
        const tail = ',' + space + 'résumé</p>';
        const rendered = renderPrivateLinkAsVisitor(open + 'Budget' + space + 'plan' + tail);
        assert.ok(rendered.endsWith('Restricted page</span>' + tail), rendered);
    }
    const mixed = Buffer.concat([Buffer.from(open + 'Bud'), Buffer.from([0xff]), Buffer.from('get\u202fplan\u2003more')]);
    assert.ok(renderPrivateLinkAsVisitor(mixed).endsWith('Restricted page</span>\u2003more'));
    assert.ok(renderPrivateLinkAsVisitor(open + 'Budget\u3000plan</a>').endsWith('Restricted page</span>'));
});

test('#24 recovered images distinguish relative paths and queries from unsafe schemes (#491)', () => {
    const render = src => renderPrivateLinkAsVisitor('<a data-type="page" data-id="7"><img src="' + src + '">Budget plan');
    for (const src of ['icons/chart:small.png', '/trend.jpg?time=10:45', '../chart:small.png', '//cdn.example:8080/a.jpg', 'HTTPS://example.org/a.jpg']) {
        const output = render(src);
        assert.ok(output.includes('Restricted page</span><img'), output);
        const actual = output.match(/src="([^"]+)"/)[1];
        const resolved = value => decodeURIComponent(new URL(value, 'https://example.org/wiki/').href);
        assert.equal(resolved(actual), resolved(src));
    }
    for (const src of ['javascript:alert(1)', 'data:text/html,test', 'java&#x09;script&colon;alert(1)', '/budget-491.png']) {
        assert.doesNotMatch(render(src), /<img/i, src);
    }
});

function matchingPrivateAttributes(labels, values) {
    const matches = execFileSync('php', ['-r', [
        "define('ABSPATH', __DIR__ . '/');",
        "require 'includes/features/24.php';",
        '[$labels, $values] = json_decode(stream_get_contents(STDIN), true);',
        'echo json_encode(array_map(fn($v) => wp_mem_feature_24_attribute_has_label($v, $labels), $values));',
    ].join('\n')], { input: JSON.stringify([labels, values]), encoding: 'utf8' });
    return JSON.parse(matches);
}

test('#24 private attribute matching checks encoded slugs and query text inside URLs (#491)', () => {
    const values = ['chart.jpg 1x, /Budget%20plan.jpg 2x', '/?title=Budget+plan', '/caf%C3%A9.jpg', 'budget planner'];
    assert.deepEqual(matchingPrivateAttributes(['Budget plan', 'caf%c3%a9'], values), [true, true, true, false]);
});

test('#24 literal percent escapes in titles survive URL encoding when matching attributes (#491)', () => {
    const labels = ['Ops%2Fplan', 'Q1%20notes', 'C++', 'Budget report'];
    const values = ['Ops%2Fplan', '/Ops%252Fplan.jpg', '/?q=Q1%2520notes', 'C%2B%2B', 'Budget+report', 'Ops%252Fplanner', 'ordinary.jpg'];
    assert.deepEqual(matchingPrivateAttributes(labels, values), [true, true, true, true, true, false, false]);
    assert.deepEqual(matchingPrivateAttributes(['%2F'], ['https://example.org/a.jpg', '/%252F.jpg']), [false, true]);
});

function savePrivateLinkUrls(hrefs, title = 'Read', slug = 'edit') {
    const markup = hrefs.map(href => `<a data-type="page" data-id="7" href="${href}">pointer</a>`).join(' ');
    const saved = execFileSync('php', ['-r', `
        define('ABSPATH', __DIR__ . '/');
        class WP_Post {
            public $ID = 7, $post_type = 'page', $post_status = 'private', $post_author = 1, $post_password = '';
            public $post_title, $post_name;
        }
        $target = new WP_Post();
        [$target->post_title, $target->post_name, $markup] = json_decode(stream_get_contents(STDIN), true);
        function get_post($id) { global $target; return 7 === $id ? $target : null; }
        function wp_mem_feature_24_source_has_wider_audience() { return true; }
        function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
        function home_url($path) { return 'https://example.org' . $path; }
        function admin_url($path) { return 'https://example.org/team/wp-admin/' . $path; }
        function wp_make_link_relative($url) { return substr($url, strlen('https://example.org')); }
        function add_query_arg($key, $id, $url) { return $url . '?' . $key . '=' . $id; }
        function wp_strip_all_tags($text) { return strip_tags($text); }
        function absint($value) { return abs((int) $value); }
        function esc_url($url) { return $url; }
        require 'includes/features/24.php';
        $data = ['post_type' => 'page', 'post_status' => 'publish', 'post_content' => $markup];
        echo wp_mem_feature_24_protect_saved_links($data, [])['post_content'];
    `], { input: JSON.stringify([title, slug, markup]), encoding: 'utf8' });
    return [...saved.matchAll(/href="([^"]+)"/g)].map(match => match[1]);
}

test('#24 saving a restricted page link separates workspace route syntax from its private text (#491)', () => {
    const urls = ['#/read/7', '/wp-admin/admin.php?page=wp-mem#/edit/7', '/edit/#/read/7', '#/edit/7?title=Read', '/edit/#notes'];
    assert.deepEqual(savePrivateLinkUrls(urls), [
        '#/read/7', '/wp-admin/admin.php?page=wp-mem#/edit/7', '#/read/7', '#/edit/7', 'https://example.org/?page_id=7#notes',
    ]);
});

test('#24 the configured workspace address survives title collisions in a subdirectory install (#491)', () => {
    const relative = '/team/wp-admin/admin.php?page=wp-mem';
    const absolute = 'https://example.org' + relative;
    const links = [absolute + '#/read/7', relative + '#/edit/7', 'admin.php?page=wp-mem#/read/7'];
    for (const [title, slug] of [['Page', 'other'], ['Admin', 'other'], ['Notes', 'wp-mem'], ['Team', 'team']]) {
        assert.deepEqual(savePrivateLinkUrls(links, title, slug), links);
    }
    assert.deepEqual(savePrivateLinkUrls([
        absolute + '&tab=summary&caption=Admin#/read/7?title=Admin',
        '/private/wp-admin/admin.php?page=wp-mem#/edit/7',
        'https://example.org/#/read/7',
    ], 'Admin', 'example'), [
        absolute + '&tab=summary#/read/7', '#/edit/7', 'https://example.org/#/read/7',
    ]);
    assert.deepEqual(savePrivateLinkUrls([
        relative + '&caption=R&D#/read/7',
        relative + '&caption=R%26D#/read/7',
    ], 'R&D', 'research'), [relative + '#/read/7', relative + '#/read/7']);
});

test('#24 saved URLs mask private text crossing the path, admin selector, query and route (#491)', () => {
    const path = '/team/wp-admin/admin.php';
    const admin = path + '?page=wp-mem';
    const route = '#/read/7';
    const canonical = admin + route;
    for (const [title, address, expected, slug = 'wp-mem'] of [
        ['wp-mem&caption=Atlas', admin + '&caption=Atlas' + route, canonical],
        ['wp-mem&caption=Team notes', admin + '&caption=Team+notes' + route, canonical],
        ['caption=Atlas&page=wp-mem', path + '?caption=Atlas&page=wp-mem' + route, canonical],
        ['&page=wp-mem', path + '?caption=Atlas&page=wp-mem' + route, canonical, 'unrelated'],
        ['&page=wp-mem', admin + '&page=wp-mem' + route, canonical, 'unrelated'],
        ['admin.php?caption=Atlas', path + '?caption=%41tlas&page=wp-mem' + route, canonical],
        ['example.org/?caption=Atlas', 'https://example.org/?caption=Atlas' + route, 'https://example.org/' + route],
        ['wp-mem&tag=Atlas', admin + '&drop=secret&tag=Atlas' + route, canonical, 'secret'],
        ['tag=Atlas#/read/7', admin + '&tag=Atlas' + route, canonical],
        ['read/7?tag=Atlas', canonical + '?tag=Atlas', canonical],
        ['page_id=7#Atlas', '/private/#Atlas', 'https://example.org/?page_id=7'],
    ]) {
        assert.deepEqual(savePrivateLinkUrls([address], title, slug), [expected], title);
    }
    const harmless = admin + '&tab=summary' + route + '?view=grid';
    const reordered = path + '?tab=summary&page=wp-mem' + route;
    assert.deepEqual(savePrivateLinkUrls([harmless, reordered], 'Admin', 'wp-mem'), [harmless, reordered]);
});

test('#24 only the saved outer link can retain a private page destination (#491)', () => {
    // Supply tag attributes directly. The Abilities tests exercise core's HTML parser.
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', __DIR__ . '/');
        class WP_Post {
            public $ID = 7, $post_name = 'budget-491', $post_title = 'Budget plan';
        }
        function wp_strip_all_tags($text) { return strip_tags($text); }
        class WP_HTML_Tag_Processor {
            private $index = -1;
            private $tags = [
                ['href' => '/?page_id=7'],
                ['href' => '/files/Budget%20plan.pdf'],
                ['href' => 'index.php?page_id=7'],
                ['href' => './index.php?view=full&page_id=7#notes'],
                ['href' => '../index.php?wp_mem_page=7'],
                ['href' => 'index.php?filter=two words&page_id=7'],
                ['href' => 'admin.php?page=wp-mem#/read/7'],
                ['href' => 'index.php?page_id=71'],
                ['href' => 'https://elsewhere.example/index.php?page_id=7'],
                ['href' => '/guide/'],
            ];
            function next_tag() { return isset($this->tags[++$this->index]); }
            function get_tag() { return 'A'; }
            function get_attribute($name) { return $this->tags[$this->index][$name] ?? null; }
            function get_attribute_names_with_prefix($prefix) { return array_keys($this->tags[$this->index]); }
            function remove_attribute($name) { unset($this->tags[$this->index][$name]); }
            function get_updated_html() { return array_column($this->tags, 'href'); }
        }
        require 'includes/features/24.php';
        $target = new WP_Post();
        echo json_encode([
            wp_mem_feature_24_protect_link_attributes('<a>', $target, true),
            wp_mem_feature_24_protect_link_attributes('<a>', $target),
        ]);
    `], { encoding: 'utf8' });
    const safe = ['index.php?page_id=71', 'https://elsewhere.example/index.php?page_id=7', '/guide/'];
    assert.deepEqual(JSON.parse(result), [['/?page_id=7', ...safe], safe]);
});

test('#24 a bare target slug is masked while custom prose mentioning it stays readable (#491)', () => {
    const open = '<a data-type="page" data-id="7">';
    const rendered = renderPrivateLinkAsVisitor(`${open}BUDGET-491</a> ${open}Compare /budget-491 options</a>`);
    assert.equal(rendered.replace(/<[^>]+>/g, ''), 'Restricted page Compare /budget-491 options');
    assert.match(renderPrivateLinkAsVisitor(open + 'Compare index.php?page_id=7 options</a>'), /Compare index\.php\?page_id=7 options/);
    assert.match(renderPrivateLinkAsVisitor(open + 'index.php?page_id=7</a>'), /Restricted page/);
});

test('#24 an unclosed private link masks the entire label across inline markup (#491)', () => {
    const open = '<a data-type="page" data-id="7">';
    const labels = [
        '<span>Budget <em>plan</em></span>',
        '<strong>Budget</strong> plan',
        'Budget <strong title="a > b">plan</strong>',
        '<em>Budget</em> <b>plan</b>',
        '<strong>Budget plan',
        '<span></span><!--editor marker-->Budget plan',
        '<img src="keep.jpg" alt="">Budget plan',
        '<br>budget-491',
        'budget-<em>491</em>',
        'Budget<br>plan',
        'Budget\nplan',
        'Bud<!--marker-->get plan',
    ];
    const source = labels.map(label => `<p>${open}${label} <em>Keep</em></p>`).join('');
    const rendered = renderPrivateLinkAsVisitor(source);
    assert.deepEqual(
        rendered.match(/<p>.*?<\/p>/gs).map(p => p.replace(/<[^>]*>/g, '')),
        labels.map(() => 'Restricted page Keep')
    );
    assert.equal(rendered.match(/<em>Keep<\/em>/g).length, labels.length);
    assert.ok(rendered.includes('<img src="keep.jpg" alt="">'));
    const later = renderPrivateLinkAsVisitor(`${open}<strong>Budget</strong> plan and more`);
    assert.equal(later.replace(/<[^>]+>/g, ''), 'Restricted page and more');
    const punctuation = renderPrivateLinkAsVisitor(`${open}<strong>Budget</strong> plan. More text`);
    assert.equal(punctuation.replace(/<[^>]+>/g, ''), 'Restricted page. More text');
    const crossing = renderPrivateLinkAsVisitor(`${open}Budget <em>plan, more text</em></p>`);
    assert.ok(crossing.endsWith('Restricted page</span><em>, more text</em></p>'));
    const prose = renderPrivateLinkAsVisitor(`${open}<em>See <strong>this</strong> note</em></p>`);
    assert.ok(prose.endsWith('<em>See <strong>this</strong> note</em></span></p>'));
});

// #24 – Regression #491: block editor script (assets/features/24.js) mixed merge, fallback vs empty/denial, exclusions, counts, and AbortSignal
function loadFeature24EditorScript({ sourcePostId = 42 } = {}) {
    const source = readFileSync(new URL('../assets/features/24.js', import.meta.url), 'utf8');
    let middleware = null;
    const filters = {};
    const wp = {
        apiFetch: {
            use(fn) {
                middleware = fn;
            },
        },
        hooks: {
            addFilter(hook, _ns, fn) {
                filters[hook] = fn;
            },
        },
        element: {
            createElement(tag, props, children) {
                return { tag, props, children };
            },
        },
        url: {
            addQueryArgs(path, args) {
                const params = new URLSearchParams();
                for (const [k, v] of Object.entries(args || {})) {
                    if (v !== undefined && v !== null) {
                        params.set(k, String(v));
                    }
                }
                const qs = params.toString();
                return qs ? `${path}?${qs}` : path;
            },
        },
        data: {
            select(store) {
                if (store === 'core/editor') {
                    return { getCurrentPostId: () => sourcePostId };
                }
                return null;
            },
        },
    };
    const run = new Function('window', source);
    run({ wp });
    return { middleware, filters };
}

test('#24 editor middleware merges mixed pages and posts without crowding out non-page suggestions and respects exclusions and per_page (#491)', async () => {
    const { middleware } = loadFeature24EditorScript({ sourcePostId: 99 });
    assert.equal(typeof middleware, 'function');

    const seenWorkspacePaths = [];
    const workspacePages = Array.from({ length: 10 }, (_, i) => ({
        id: 100 + i,
        title: `Page ${i + 1}`,
        url: `/?page_id=${100 + i}`,
        status: 'private',
        visibility: 'internal',
        completionLabel: `Page ${i + 1}`,
    }));
    const coreMixed = [
        { id: 100, title: 'Page 1', url: '/page-1/', type: 'post', subtype: 'page' },
        { id: 501, title: 'Release Post 1', url: '/post-1/', type: 'post', subtype: 'post' },
        { id: 502, title: 'Release Post 2', url: '/post-2/', type: 'post', subtype: 'post' },
        { id: 503, title: 'Release Post 3', url: '/post-3/', type: 'post', subtype: 'post' },
    ];

    const results = await middleware(
        { path: '/wp/v2/search?search=Release&per_page=10&type=post&exclude=101,502', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                seenWorkspacePaths.push(opts.path);
                return { pages: workspacePages };
            }
            return coreMixed;
        }
    );

    assert.equal(seenWorkspacePaths.length, 1);
    assert.match(seenWorkspacePaths[0], /exclude=101%2C502/);
    assert.match(seenWorkspacePaths[0], /source_id=99/);
    assert.equal(results.length, 10);
    const postIds = results.filter((r) => r.subtype === 'post').map((r) => r.id);
    const pageIds = results.filter((r) => r.subtype === 'page').map((r) => r.id);
    assert.deepEqual(postIds, [501, 503], 'non-page post suggestions must not be crowded out and excluded post stays out');
    assert.equal(pageIds.includes(101), false, 'excluded page ID must not appear');
    assert.equal(pageIds.length, 8, 'remaining slots filled by workspace pages up to per_page');
});

test('#24 editor middleware distinguishes workspace failures from authoritative empty results and denials, and propagates AbortSignal (#491)', async () => {
    const { middleware } = loadFeature24EditorScript();

    const corePublicPages = [
        { id: 201, title: 'Public Page A', url: '/public-a/', type: 'post', subtype: 'page' },
        { id: 202, title: 'Public Page B', url: '/public-b/', type: 'post', subtype: 'page' },
    ];
    const coreMixed = [
        ...corePublicPages,
        { id: 601, title: 'Blog Post', url: '/blog-post/', type: 'post', subtype: 'post' },
        { id: 701, title: 'Custom Book', url: '/book/custom-book/', type: 'post', subtype: 'book' },
    ];

    // 1. Authoritative empty workspace result (e.g. password-locked pages/posts excluded): drops covered workspace subtypes while preserving non-workspace CPTs.
    const mixedAuthEmpty = await middleware(
        { path: '/wp/v2/search?search=Locked&per_page=10&type=post', method: 'GET' },
        async (opts) => (opts.path.startsWith('/wp-mem/v1/link-targets') ? { pages: [], subtypes: ['page', 'post'] } : coreMixed)
    );
    assert.deepEqual(
        mixedAuthEmpty.map((r) => `${r.subtype}:${r.id}`),
        ['book:701'],
        'authoritative empty workspace response keeps locked/denied core pages and posts excluded while preserving non-workspace CPTs'
    );

    let coreCalledForPagesOnlyOk = false;
    const pagesOnlyAuthEmpty = await middleware(
        { path: '/wp/v2/search?search=Locked&per_page=10&type=post&subtype=page', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                return { pages: [], subtypes: ['page'] };
            }
            coreCalledForPagesOnlyOk = true;
            return corePublicPages;
        }
    );
    assert.deepEqual(pagesOnlyAuthEmpty, []);
    assert.equal(coreCalledForPagesOnlyOk, false);

    // 2. Workspace 500 failure: preserves safe core public results for BOTH mixed and pages-only searches.
    const serverError = Object.assign(new Error('Server error'), { data: { status: 500 } });
    const mixedFallback = await middleware(
        { path: '/wp/v2/search?search=Public&per_page=2&type=post&exclude=202', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                throw serverError;
            }
            return coreMixed;
        }
    );
    assert.deepEqual(
        mixedFallback.map((r) => `${r.subtype}:${r.id}`),
        ['page:201', 'post:601'],
        'mixed search preserves safe core public results when workspace lookup fails'
    );

    const pagesOnlyFallback = await middleware(
        { path: '/wp/v2/search?search=Public&per_page=1&type=post&subtype=page', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                throw serverError;
            }
            return corePublicPages;
        }
    );
    assert.deepEqual(
        pagesOnlyFallback.map((r) => r.id),
        [201],
        'pages-only search falls back to safe core public pages on workspace failure respecting per_page'
    );

    // 3. Explicit 401/403 denial: respects denial without leaking core page or post results, preserving non-workspace CPTs.
    const deniedError = Object.assign(new Error('Forbidden'), { code: 'rest_forbidden', data: { status: 403 } });
    const pagesOnlyDenied = await middleware(
        { path: '/wp/v2/search?search=Public&per_page=10&type=post&subtype=page', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                throw deniedError;
            }
            return corePublicPages;
        }
    );
    assert.deepEqual(pagesOnlyDenied, [], 'explicit 403 denial does not bypass workspace checks');

    const mixedDenied = await middleware(
        { path: '/wp/v2/search?search=Public&per_page=10&type=post', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                throw deniedError;
            }
            return coreMixed;
        }
    );
    assert.deepEqual(
        mixedDenied.map((r) => `${r.subtype}:${r.id}`),
        ['book:701'],
        'explicit 403 denial suppresses core pages and posts while preserving non-workspace CPT results'
    );

    // 4. AbortSignal is forwarded and AbortError propagates instead of falling back or returning [].
    const controller = new AbortController();
    let forwardedSignal = null;
    controller.abort();
    await assert.rejects(
        () =>
            middleware(
                { path: '/wp/v2/search?search=Abort&per_page=10&type=post&subtype=page', method: 'GET', signal: controller.signal },
                async (opts) => {
                    forwardedSignal = opts.signal;
                    const err = new Error('The operation was aborted.');
                    err.name = 'AbortError';
                    throw err;
                }
            ),
        (err) => err && err.name === 'AbortError'
    );
    assert.equal(forwardedSignal, controller.signal, 'AbortSignal must be forwarded to /wp-mem/v1/link-targets');

    // 5. parse: false passes straight through untouched.
    const rawResponse = { ok: true, status: 200 };
    const passthrough = await middleware(
        { path: '/wp/v2/search?search=Raw&type=post', method: 'GET', parse: false },
        async () => rawResponse
    );
    assert.equal(passthrough, rawResponse);
});

test('#24 editor middleware and [[ completer handle private post link targets safely (#548)', async () => {
    const { middleware, filters } = loadFeature24EditorScript({ sourcePostId: 42 });
    const seenPaths = [];
    let coreCalledForPostOnly = false;

    const postOnly = await middleware(
        { path: '/wp/v2/search?search=Staff&per_page=10&type=post&subtype=post', method: 'GET' },
        async (opts) => {
            if (opts.path.startsWith('/wp-mem/v1/link-targets')) {
                seenPaths.push(opts.path);
                return {
                    subtypes: ['post'],
                    pages: [
                        {
                            id: 88,
                            title: 'Staff only post',
                            url: '/?p=88',
                            status: 'private',
                            visibility: 'private',
                            subtype: 'post',
                            completionLabel: 'Restricted page',
                        },
                    ],
                };
            }
            coreCalledForPostOnly = true;
            return [];
        }
    );

    assert.equal(coreCalledForPostOnly, false, 'post-only lookup stays on /wp-mem/v1/link-targets');
    assert.equal(seenPaths.length, 1);
    assert.match(seenPaths[0], /subtype=post/);
    assert.match(seenPaths[0], /source_id=42/);
    assert.equal(postOnly.length, 1);
    assert.equal(postOnly[0].subtype, 'post');
    assert.equal(postOnly[0].wpMemCompletionLabel, 'Restricted page');

    const filterFn = filters['editor.Autocomplete.completers'];
    assert.equal(typeof filterFn, 'function');
    const [enhanced] = filterFn([
        {
            name: 'links',
            triggerPrefix: '[[',
            getOptionKeywords: () => [],
            getOptionCompletion: (item) => ({ tag: 'a', props: { href: item.url }, children: item.title }),
        },
    ]);
    const completion = enhanced.getOptionCompletion(postOnly[0]);
    assert.equal(completion.tag, 'a');
    assert.equal(completion.props.href, '/?p=88');
    assert.equal(completion.props['data-type'], 'post');
    assert.equal(completion.props['data-id'], '88');
    assert.equal(completion.children, 'Restricted page');
});

test('#24 and #66 keep viewer masking active on REST context=edit, excerpts, snippets, and private post links (#544, #545, #546, #548)', () => {
    const feature24Path = JSON.stringify(new URL('../includes/features/24.php', import.meta.url).pathname);
    const feature66Path = JSON.stringify(new URL('../includes/features/66.php', import.meta.url).pathname);
    const commandsPath = JSON.stringify(new URL('../includes/commands.php', import.meta.url).pathname);

    const output = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', '/');
            define('REST_REQUEST', true);
            $_GET['context'] = 'edit';
            class WP_Post {
                public $ID = 0;
                public $post_type = 'page';
                public $post_status = 'publish';
                public $post_title = '';
                public $post_name = '';
                public $post_password = '';
                public $post_author = 1;
                public function __construct($obj = null) {}
            }
            $GLOBALS['test_posts'] = [];
            $GLOBALS['test_logged_in'] = true;
            $GLOBALS['test_user_id'] = 3;
            $GLOBALS['test_readable_ids'] = [];
            function is_admin() { return false; }
            function is_user_logged_in() { return $GLOBALS['test_logged_in']; }
            function get_current_user_id() { return $GLOBALS['test_user_id']; }
            function absint($v) { return abs((int)$v); }
            function sanitize_key($v) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$v)); }
            function __($text) { return $text; }
            function esc_html($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
            function esc_html__($text) { return esc_html($text); }
            function esc_attr($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
            function esc_attr__($text) { return esc_attr($text); }
            function esc_url($url) { return (string)$url; }
            function wp_strip_all_tags($text) { return strip_tags((string)$text); }
            function wp_unslash($v) { return $v; }
            function wp_slash($v) { return $v; }
            function home_url($path = '/') { return 'https://example.test' . $path; }
            function add_query_arg($k, $v, $url) { return $url . '?' . $k . '=' . $v; }
            function has_blocks($content) { return str_contains((string)$content, '<!-- wp:'); }
            function doing_filter($hook = null) { return false; }
            function add_action() {}
            function add_filter() {}
            function get_post($id) { return $GLOBALS['test_posts'][(int)$id] ?? null; }
            function get_post_meta() { return ''; }
            function get_the_title($p) { return $p->post_title; }
            function get_permalink($p) { return 'https://example.test/' . $p->post_name . '/'; }
            function post_password_required() { return false; }
            function is_post_publicly_viewable($p) { return $p->post_status === 'publish' && $p->post_password === ''; }
            function wp_mem_sharing_can($id, $level, $uid = 0) { return in_array((int)$id, $GLOBALS['test_readable_ids'], true); }
            function wp_mem_feature_25_resolve_url_to_page_info($url) {
                if (preg_match('/[?&]p=(\\d+)/', $url, $m)) return ['is_internal_page' => true, 'page_id' => (int)$m[1]];
                if (preg_match('/[?&]page_id=(\\d+)/', $url, $m)) return ['is_internal_page' => true, 'page_id' => (int)$m[1]];
                if (preg_match('#/staff-only-post/?$#', $url)) return ['is_internal_page' => true, 'page_id' => 20];
                return ['is_internal_page' => false, 'page_id' => 0];
            }
            require ${feature24Path};
            require ${feature66Path};
            require ${commandsPath};

            $privPage = new WP_Post();
            $privPage->ID = 10; $privPage->post_type = 'page'; $privPage->post_status = 'private';
            $privPage->post_title = 'Staff only'; $privPage->post_name = 'staff-only';
            $privPost = new WP_Post();
            $privPost->ID = 20; $privPost->post_type = 'post'; $privPost->post_status = 'private';
            $privPost->post_title = 'Staff only post'; $privPost->post_name = 'staff-only-post';
            $GLOBALS['test_posts'][10] = $privPage;
            $GLOBALS['test_posts'][20] = $privPost;

            $mentionHtml = '<p>See <span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="10">Staff only</span></p>';
            $postLinkHtml = '<p>Read <a href="https://example.test/staff-only-post/" data-type="post" data-id="20">Staff only post</a> and <a href="https://example.test/?p=20">custom note</a></p>';

            $res = [
                'mention_rest_edit' => wp_mem_mentions_filter_render_block($mentionHtml),
                'mention_content' => wp_mem_mentions_filter_content($mentionHtml),
                'mention_excerpt' => wp_mem_mentions_filter_excerpt($mentionHtml),
                'mention_saved_public' => wp_mem_mentions_protect_saved_mentions([
                    'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $mentionHtml,
                ], ['ID' => 30])['post_content'],
                'post_link_rest_edit' => wp_mem_feature_24_filter_rendered_block($postLinkHtml, ['blockName' => 'core/paragraph']),
                'post_link_classic_edit' => wp_mem_feature_24_filter_classic_content($postLinkHtml),
                'post_link_saved_public' => wp_mem_feature_24_protect_saved_links([
                    'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $postLinkHtml,
                ], ['ID' => 30])['post_content'],
                'snippet_subscriber' => wp_mem_commands_viewer_plain_body($mentionHtml . ' ' . $postLinkHtml),
            ];

            $GLOBALS['test_readable_ids'] = [10, 20];
            $res['snippet_editor'] = wp_mem_commands_viewer_plain_body($res['mention_saved_public'] . ' ' . $res['post_link_saved_public']);
            $res['post_link_editor'] = wp_mem_feature_24_filter_rendered_block($res['post_link_saved_public'], ['blockName' => 'core/paragraph']);

            echo json_encode($res);
            `,
        ],
        { encoding: 'utf8' }
    );

    const parsed = JSON.parse(output);
    // #544: context=edit never bypasses mention or link masking for unauthorized readers.
    assert.equal(parsed.mention_rest_edit.includes('Staff only'), false);
    assert.equal(parsed.mention_rest_edit.includes('Restricted page'), true);
    assert.equal(parsed.post_link_rest_edit.includes('Staff only post'), false);
    assert.equal(parsed.post_link_rest_edit.includes('href='), false);
    assert.equal(parsed.post_link_rest_edit.includes('Restricted page'), true);
    assert.equal(parsed.post_link_rest_edit.includes('custom note'), true);
    assert.equal(parsed.post_link_classic_edit.includes('Staff only post'), false);

    // #545: content, excerpt, and saved-on-wider-audience mention protection all mask private titles.
    assert.equal(parsed.mention_content.includes('Staff only'), false);
    assert.equal(parsed.mention_content.includes('Restricted page'), true);
    assert.equal(parsed.mention_excerpt.includes('Staff only'), false);
    assert.equal(parsed.mention_excerpt.includes('Restricted page'), true);
    assert.equal(parsed.mention_saved_public.includes('Staff only'), false);
    assert.equal(parsed.mention_saved_public.includes('Restricted page'), true);

    // #548: saved private post links use ?p=20, mask generated titles, and resolve live for authorized viewers.
    assert.equal(parsed.post_link_saved_public.includes('Staff only post'), false);
    assert.equal(parsed.post_link_saved_public.includes('staff-only-post'), false);
    assert.equal(parsed.post_link_saved_public.includes('?p=20'), true);
    assert.equal(parsed.post_link_saved_public.includes('custom note'), true);
    assert.equal(parsed.post_link_editor.includes('Staff only post'), true);
    assert.equal(parsed.post_link_editor.includes('https://example.test/staff-only-post/'), true);

    // #546: viewer plain body masks private mentions and post links for subscribers and resolves live titles for editors.
    assert.equal(parsed.snippet_subscriber.includes('Staff only'), false);
    assert.equal(parsed.snippet_subscriber.includes('Restricted page'), true);
    assert.equal(parsed.snippet_subscriber.includes('custom note'), true);
    assert.equal(parsed.snippet_editor.includes('Staff only'), true);
    assert.equal(parsed.snippet_editor.includes('Staff only post'), true);
});
