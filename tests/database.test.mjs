import { casesFor } from './support/unit.mjs';

const check = casesFor('database');

// #40 – User-defined databases with editable record pages
check(
    40,
    'createDatabaseRecord',
    'Adding “Finalize pricing page” saves its fields and both blocks and keeps the existing press release intact.',
    {
        database: {
            id: 'db-launch',
            title: 'Product Launch',
            fields: [
                { key: 'owner', type: 'person' },
                { key: 'status', type: 'status' },
            ],
            records: [
                {
                    id: 'rec-1',
                    title: 'Draft press release',
                    fields: { owner: 'user-nina', status: 'In Progress' },
                    blocks: [{ id: 'blk-1', type: 'paragraph', text: 'Outline the core launch message.' }],
                },
            ],
        },
        record: {
            id: 'rec-2',
            title: 'Finalize pricing page',
            fields: { owner: 'user-omar', status: 'Todo' },
            blocks: [
                { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
                { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
            ],
        },
    },
    {
        id: 'db-launch',
        title: 'Product Launch',
        fields: [
            { key: 'owner', type: 'person' },
            { key: 'status', type: 'status' },
        ],
        records: [
            {
                id: 'rec-1',
                title: 'Draft press release',
                fields: { owner: 'user-nina', status: 'In Progress' },
                blocks: [{ id: 'blk-1', type: 'paragraph', text: 'Outline the core launch message.' }],
            },
            {
                id: 'rec-2',
                title: 'Finalize pricing page',
                fields: { owner: 'user-omar', status: 'Todo' },
                blocks: [
                    { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
                    { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
                ],
            },
        ],
    },
);

check(
    40,
    'updateRecordPage',
    'Updating the pricing record saves Review and all three blocks together, preserving the owner and other records.',
    {
        database: {
            id: 'db-launch',
            title: 'Product Launch',
            fields: [
                { key: 'owner', type: 'person' },
                { key: 'status', type: 'status' },
            ],
            records: [
                {
                    id: 'rec-1',
                    title: 'Draft press release',
                    fields: { owner: 'user-nina', status: 'In Progress' },
                    blocks: [{ id: 'blk-1', type: 'paragraph', text: 'Outline the core launch message.' }],
                },
                {
                    id: 'rec-2',
                    title: 'Finalize pricing page',
                    fields: { owner: 'user-omar', status: 'Todo' },
                    blocks: [
                        { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
                        { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
                    ],
                },
            ],
        },
        recordId: 'rec-2',
        fieldUpdates: { status: 'Review' },
        blocks: [
            { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
            { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
            { id: 'blk-4', type: 'checklist', text: 'Confirm annual billing discount.' },
        ],
    },
    {
        id: 'db-launch',
        title: 'Product Launch',
        fields: [
            { key: 'owner', type: 'person' },
            { key: 'status', type: 'status' },
        ],
        records: [
            {
                id: 'rec-1',
                title: 'Draft press release',
                fields: { owner: 'user-nina', status: 'In Progress' },
                blocks: [{ id: 'blk-1', type: 'paragraph', text: 'Outline the core launch message.' }],
            },
            {
                id: 'rec-2',
                title: 'Finalize pricing page',
                fields: { owner: 'user-omar', status: 'Review' },
                blocks: [
                    { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
                    { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
                    { id: 'blk-4', type: 'checklist', text: 'Confirm annual billing discount.' },
                ],
            },
        ],
    },
);

check(
    40,
    'openRecordPage',
    'Reopening record Finalize pricing page from the Product Launch database returns its saved owner and Review status together with all three page blocks.',
    {
        database: {
            id: 'db-launch',
            title: 'Product Launch',
            fields: [
                { key: 'owner', type: 'person' },
                { key: 'status', type: 'status' },
            ],
            records: [
                {
                    id: 'rec-2',
                    title: 'Finalize pricing page',
                    fields: { owner: 'user-omar', status: 'Review' },
                    blocks: [
                        { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
                        { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
                        { id: 'blk-4', type: 'checklist', text: 'Confirm annual billing discount.' },
                    ],
                },
            ],
        },
        recordId: 'rec-2',
    },
    {
        ok: true,
        databaseId: 'db-launch',
        databaseTitle: 'Product Launch',
        record: {
            id: 'rec-2',
            title: 'Finalize pricing page',
            fields: { owner: 'user-omar', status: 'Review' },
            blocks: [
                { id: 'blk-2', type: 'heading', text: 'Pricing tiers' },
                { id: 'blk-3', type: 'paragraph', text: 'Compare starter and team plans.' },
                { id: 'blk-4', type: 'checklist', text: 'Confirm annual billing discount.' },
            ],
        },
    },
);

check(
    40,
    'openRecordPage',
    'Reopening a record identifier that does not exist in the Product Launch database reports that the record was not found.',
    {
        database: {
            id: 'db-launch',
            title: 'Product Launch',
            fields: [{ key: 'status', type: 'status' }],
            records: [
                { id: 'rec-1', title: 'Draft press release', fields: { status: 'In Progress' }, blocks: [] },
            ],
        },
        recordId: 'rec-999',
    },
    { ok: false, code: 'RECORD_NOT_FOUND', databaseId: 'db-launch', recordId: 'rec-999' },
);

// #41 – Typed record fields and automatic metadata
const recordSchema = [
    { key: 'dueDate', type: 'date' },
    { key: 'owner', type: 'person', members: ['user-alice', 'user-ben'] },
    { key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] },
    { key: 'labels', type: 'tag', options: ['Launch', 'Legal', 'Design'] },
    { key: 'budget', type: 'number' },
    { key: 'summary', type: 'text' },
];

check(
    41,
    'saveTypedRecord',
    'Creating a record with valid date, person, status, tag, number and text values as Alice on 2026-05-10 saves all six fields and records Alice as both creator and last editor.',
    {
        schema: recordSchema,
        existingRecord: null,
        recordId: 'rec-410',
        values: {
            dueDate: '2026-06-01',
            owner: 'user-alice',
            status: 'In Progress',
            labels: ['Launch', 'Design'],
            budget: 4500,
            summary: 'Prepare summer campaign assets.',
        },
        actorId: 'user-alice',
        timestamp: '2026-05-10T09:00:00Z',
    },
    {
        ok: true,
        record: {
            id: 'rec-410',
            fields: {
                dueDate: '2026-06-01',
                owner: 'user-alice',
                status: 'In Progress',
                labels: ['Launch', 'Design'],
                budget: 4500,
                summary: 'Prepare summer campaign assets.',
            },
            createdBy: 'user-alice',
            createdAt: '2026-05-10T09:00:00Z',
            updatedBy: 'user-alice',
            updatedAt: '2026-05-10T09:00:00Z',
        },
    },
);

check(
    41,
    'saveTypedRecord',
    'Ben’s budget and status edit records him as last editor while keeping Alice’s creation details.',
    {
        schema: recordSchema,
        existingRecord: {
            id: 'rec-410',
            fields: {
                dueDate: '2026-06-01',
                owner: 'user-alice',
                status: 'In Progress',
                labels: ['Launch', 'Design'],
                budget: 4500,
                summary: 'Prepare summer campaign assets.',
            },
            createdBy: 'user-alice',
            createdAt: '2026-05-10T09:00:00Z',
            updatedBy: 'user-alice',
            updatedAt: '2026-05-10T09:00:00Z',
        },
        recordId: 'rec-410',
        values: { status: 'Done', budget: 5200 },
        actorId: 'user-ben',
        timestamp: '2026-05-12T14:30:00Z',
    },
    {
        ok: true,
        record: {
            id: 'rec-410',
            fields: {
                dueDate: '2026-06-01',
                owner: 'user-alice',
                status: 'Done',
                labels: ['Launch', 'Design'],
                budget: 5200,
                summary: 'Prepare summer campaign assets.',
            },
            createdBy: 'user-alice',
            createdAt: '2026-05-10T09:00:00Z',
            updatedBy: 'user-ben',
            updatedAt: '2026-05-12T14:30:00Z',
        },
    },
);

check(
    41,
    'saveTypedRecord',
    'Invalid date, status and budget values each produce a field error and leave the stored record unchanged.',
    {
        schema: [
            { key: 'dueDate', type: 'date' },
            { key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] },
            { key: 'budget', type: 'number' },
        ],
        existingRecord: {
            id: 'rec-410',
            fields: { dueDate: '2026-06-01', status: 'In Progress', budget: 4500 },
            createdBy: 'user-alice',
            createdAt: '2026-05-10T09:00:00Z',
            updatedBy: 'user-alice',
            updatedAt: '2026-05-10T09:00:00Z',
        },
        recordId: 'rec-410',
        values: { dueDate: '2026-02-30', status: 'Archived', budget: 'five thousand' },
        actorId: 'user-ben',
        timestamp: '2026-05-12T15:00:00Z',
    },
    {
        ok: false,
        record: {
            id: 'rec-410',
            fields: { dueDate: '2026-06-01', status: 'In Progress', budget: 4500 },
            createdBy: 'user-alice',
            createdAt: '2026-05-10T09:00:00Z',
            updatedBy: 'user-alice',
            updatedAt: '2026-05-10T09:00:00Z',
        },
        errors: [
            {
                field: 'dueDate',
                code: 'INVALID_DATE',
                message: 'Field dueDate must be a valid YYYY-MM-DD date.',
            },
            {
                field: 'status',
                code: 'INVALID_STATUS',
                message: 'Field status must be one of Todo, In Progress, Done.',
            },
            { field: 'budget', code: 'INVALID_NUMBER', message: 'Field budget must be a finite number.' },
        ],
    },
);

check(
    41,
    'saveTypedRecord',
    'Creating a record with an unknown person identifier and an unlisted tag rejects the save with errors for the owner and labels fields.',
    {
        schema: [
            { key: 'owner', type: 'person', members: ['user-alice', 'user-ben'] },
            { key: 'labels', type: 'tag', options: ['Launch', 'Legal', 'Design'] },
            { key: 'summary', type: 'text' },
        ],
        existingRecord: null,
        recordId: 'rec-411',
        values: { owner: 'user-unknown', labels: ['Launch', 'Secret'], summary: 'Check contract terms.' },
        actorId: 'user-alice',
        timestamp: '2026-05-13T11:00:00Z',
    },
    {
        ok: false,
        record: null,
        errors: [
            {
                field: 'owner',
                code: 'INVALID_PERSON',
                message: 'Field owner must be a valid workspace member.',
            },
            { field: 'labels', code: 'INVALID_TAG', message: 'Field labels contains an unknown tag.' },
        ],
    },
);

// #42 – Full-page databases with stable links and access checks
check(
    42,
    'configureFullPageDatabase',
    'Saving Release Tracker as a board retains its Open filter, descending priority order and /db/release-tracker link.',
    {
        page: {
            id: 'page-release',
            slug: 'release-tracker',
            databaseId: 'db-release',
            viewConfig: { layout: 'table', filter: null, sortBy: 'title', sortDirection: 'asc' },
            allowedViewerIds: ['user-maya', 'user-devon'],
        },
        viewConfigUpdates: {
            layout: 'board',
            filter: { field: 'status', equals: 'Open' },
            sortBy: 'priority',
            sortDirection: 'desc',
        },
    },
    {
        id: 'page-release',
        slug: 'release-tracker',
        url: '/db/release-tracker',
        databaseId: 'db-release',
        viewConfig: {
            layout: 'board',
            filter: { field: 'status', equals: 'Open' },
            sortBy: 'priority',
            sortDirection: 'desc',
        },
        allowedViewerIds: ['user-maya', 'user-devon'],
    },
);

const databasePages = [
    {
        id: 'page-release',
        slug: 'release-tracker',
        url: '/db/release-tracker',
        databaseId: 'db-release',
        viewConfig: {
            layout: 'board',
            filter: { field: 'status', equals: 'Open' },
            sortBy: 'priority',
            sortDirection: 'desc',
        },
        allowedViewerIds: ['user-maya', 'user-devon'],
    },
];

check(
    42,
    'resolveFullPageDatabase',
    'Maya opens the saved Release Tracker link and sees only Open cards in descending priority order.',
    {
        url: '/db/release-tracker',
        viewerId: 'user-maya',
        pages: databasePages,
        databases: [
            {
                id: 'db-release',
                title: 'Release Tracker',
                records: [
                    { id: 'rec-20', title: 'Cut beta tag', fields: { status: 'Open', priority: 1 } },
                    { id: 'rec-21', title: 'Publish changelog', fields: { status: 'Open', priority: 2 } },
                    { id: 'rec-22', title: 'Freeze strings', fields: { status: 'Closed', priority: 3 } },
                ],
            },
        ],
    },
    {
        ok: true,
        pageId: 'page-release',
        url: '/db/release-tracker',
        databaseId: 'db-release',
        title: 'Release Tracker',
        viewConfig: {
            layout: 'board',
            filter: { field: 'status', equals: 'Open' },
            sortBy: 'priority',
            sortDirection: 'desc',
        },
        records: [
            { id: 'rec-21', title: 'Publish changelog', fields: { status: 'Open', priority: 2 } },
            { id: 'rec-20', title: 'Cut beta tag', fields: { status: 'Open', priority: 1 } },
        ],
    },
);

check(
    42,
    'resolveFullPageDatabase',
    'Opening the copied Release Tracker link as unauthorized user Liam denies access and exposes no database records.',
    {
        url: '/db/release-tracker',
        viewerId: 'user-liam',
        pages: databasePages,
        databases: [
            {
                id: 'db-release',
                title: 'Release Tracker',
                records: [{ id: 'rec-20', title: 'Cut beta tag', fields: { status: 'Open', priority: 1 } }],
            },
        ],
    },
    { ok: false, code: 'ACCESS_DENIED', url: '/db/release-tracker', records: [] },
);

check(
    42,
    'resolveFullPageDatabase',
    'Opening a full-page database link that does not match any saved page reports not found with no records.',
    {
        url: '/db/retired-roadmap',
        viewerId: 'user-maya',
        pages: [
            {
                id: 'page-release',
                slug: 'release-tracker',
                url: '/db/release-tracker',
                databaseId: 'db-release',
                viewConfig: { layout: 'table', filter: null, sortBy: 'title', sortDirection: 'asc' },
                allowedViewerIds: ['user-maya'],
            },
        ],
        databases: [{ id: 'db-release', title: 'Release Tracker', records: [] }],
    },
    { ok: false, code: 'NOT_FOUND', url: '/db/retired-roadmap', records: [] },
);

// #43 – Embedded databases with in-place editing
const embeddedDatabases = [
    {
        id: 'db-sprint',
        title: 'Sprint Tasks',
        permissions: { editors: ['user-clara'], viewers: ['user-sam'] },
        records: [
            { id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Todo' } },
            { id: 'rec-31', title: 'Audit welcome email', fields: { status: 'In Progress' } },
        ],
    },
];

const sprintBrief = {
    id: 'doc-q3',
    title: 'Q3 Project Brief',
    blocks: [
        { id: 'b-1', type: 'paragraph', text: 'This quarter focuses on onboarding speed.' },
        { id: 'b-2', type: 'databaseEmbed', databaseId: 'db-sprint' },
        { id: 'b-3', type: 'paragraph', text: 'Review metrics every Friday afternoon.' },
    ],
};

check(
    43,
    'renderDocumentWithEmbeddedDatabase',
    'Rendering the Q3 Project Brief for editor Clara displays the embedded Sprint Tasks records in editable mode between the opening overview and closing timeline paragraphs.',
    { document: sprintBrief, databases: embeddedDatabases, viewerId: 'user-clara' },
    {
        id: 'doc-q3',
        title: 'Q3 Project Brief',
        blocks: [
            { id: 'b-1', type: 'paragraph', text: 'This quarter focuses on onboarding speed.' },
            {
                id: 'b-2',
                type: 'databaseEmbed',
                databaseId: 'db-sprint',
                editable: true,
                records: [
                    { id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Todo' } },
                    { id: 'rec-31', title: 'Audit welcome email', fields: { status: 'In Progress' } },
                ],
            },
            { id: 'b-3', type: 'paragraph', text: 'Review metrics every Friday afternoon.' },
        ],
    },
);

check(
    43,
    'renderDocumentWithEmbeddedDatabase',
    'Rendering the Q3 Project Brief for read-only viewer Sam displays only permitted Sprint Tasks records in non-editable mode and omits the restricted security task.',
    {
        document: sprintBrief,
        databases: [
            {
                id: 'db-sprint',
                title: 'Sprint Tasks',
                permissions: { editors: ['user-clara'], viewers: ['user-sam'] },
                records: [
                    { id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Todo' } },
                    {
                        id: 'rec-32',
                        title: 'Rotate billing keys',
                        fields: { status: 'Todo' },
                        allowedViewerIds: ['user-clara'],
                    },
                ],
            },
        ],
        viewerId: 'user-sam',
    },
    {
        id: 'doc-q3',
        title: 'Q3 Project Brief',
        blocks: [
            { id: 'b-1', type: 'paragraph', text: 'This quarter focuses on onboarding speed.' },
            {
                id: 'b-2',
                type: 'databaseEmbed',
                databaseId: 'db-sprint',
                editable: false,
                records: [{ id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Todo' } }],
            },
            { id: 'b-3', type: 'paragraph', text: 'Review metrics every Friday afternoon.' },
        ],
    },
);

check(
    43,
    'editEmbeddedDatabaseRecord',
    'Clara marks “Simplify signup form” Done in the embedded view. The source updates and both surrounding paragraphs stay intact.',
    {
        document: sprintBrief,
        databases: embeddedDatabases,
        embedBlockId: 'b-2',
        recordId: 'rec-30',
        fieldUpdates: { status: 'Done' },
        viewerId: 'user-clara',
    },
    {
        ok: true,
        document: {
            id: 'doc-q3',
            title: 'Q3 Project Brief',
            blocks: [
                { id: 'b-1', type: 'paragraph', text: 'This quarter focuses on onboarding speed.' },
                { id: 'b-2', type: 'databaseEmbed', databaseId: 'db-sprint' },
                { id: 'b-3', type: 'paragraph', text: 'Review metrics every Friday afternoon.' },
            ],
        },
        databases: [
            {
                id: 'db-sprint',
                title: 'Sprint Tasks',
                permissions: { editors: ['user-clara'], viewers: ['user-sam'] },
                records: [
                    { id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Done' } },
                    { id: 'rec-31', title: 'Audit welcome email', fields: { status: 'In Progress' } },
                ],
            },
        ],
    },
);

check(
    43,
    'editEmbeddedDatabaseRecord',
    'Attempting to edit Simplify signup form inside Q3 Project Brief as read-only viewer Sam rejects the change and leaves the source database and surrounding paragraphs unchanged.',
    {
        document: sprintBrief,
        databases: [
            {
                id: 'db-sprint',
                title: 'Sprint Tasks',
                permissions: { editors: ['user-clara'], viewers: ['user-sam'] },
                records: [{ id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Todo' } }],
            },
        ],
        embedBlockId: 'b-2',
        recordId: 'rec-30',
        fieldUpdates: { status: 'Done' },
        viewerId: 'user-sam',
    },
    {
        ok: false,
        code: 'READ_ONLY',
        document: {
            id: 'doc-q3',
            title: 'Q3 Project Brief',
            blocks: [
                { id: 'b-1', type: 'paragraph', text: 'This quarter focuses on onboarding speed.' },
                { id: 'b-2', type: 'databaseEmbed', databaseId: 'db-sprint' },
                { id: 'b-3', type: 'paragraph', text: 'Review metrics every Friday afternoon.' },
            ],
        },
        databases: [
            {
                id: 'db-sprint',
                title: 'Sprint Tasks',
                permissions: { editors: ['user-clara'], viewers: ['user-sam'] },
                records: [{ id: 'rec-30', title: 'Simplify signup form', fields: { status: 'Todo' } }],
            },
        ],
    },
);

// #44 – Linked views referencing an existing database
const workItemViews = [
    {
        viewId: 'view-design',
        pageId: 'page-design-hub',
        name: 'Design Tasks',
        filter: { field: 'team', equals: 'Design' },
    },
    {
        viewId: 'view-high',
        pageId: 'page-launch-ready',
        name: 'High Priority',
        filter: { field: 'priority', equals: 'High' },
    },
];

check(
    44,
    'resolveLinkedDatabaseViews',
    'Design Hub and Launch Readiness show different filtered subsets of the same Work Items records.',
    {
        database: {
            id: 'db-work',
            title: 'Work Items',
            records: [
                {
                    id: 'rec-40',
                    title: 'Redesign hero banner',
                    fields: { team: 'Design', priority: 'High', status: 'In Progress' },
                },
                {
                    id: 'rec-41',
                    title: 'Refresh icon grid',
                    fields: { team: 'Design', priority: 'Low', status: 'Todo' },
                },
                {
                    id: 'rec-42',
                    title: 'Load test checkout',
                    fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
                },
            ],
        },
        views: workItemViews,
    },
    [
        {
            viewId: 'view-design',
            pageId: 'page-design-hub',
            name: 'Design Tasks',
            databaseId: 'db-work',
            records: [
                {
                    id: 'rec-40',
                    title: 'Redesign hero banner',
                    fields: { team: 'Design', priority: 'High', status: 'In Progress' },
                },
                {
                    id: 'rec-41',
                    title: 'Refresh icon grid',
                    fields: { team: 'Design', priority: 'Low', status: 'Todo' },
                },
            ],
        },
        {
            viewId: 'view-high',
            pageId: 'page-launch-ready',
            name: 'High Priority',
            databaseId: 'db-work',
            records: [
                {
                    id: 'rec-40',
                    title: 'Redesign hero banner',
                    fields: { team: 'Design', priority: 'High', status: 'In Progress' },
                },
                {
                    id: 'rec-42',
                    title: 'Load test checkout',
                    fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
                },
            ],
        },
    ],
);

const workItems = {
    id: 'db-work',
    title: 'Work Items',
    records: [
        {
            id: 'rec-40',
            title: 'Redesign hero banner',
            fields: { team: 'Design', priority: 'High', status: 'In Progress' },
        },
        {
            id: 'rec-42',
            title: 'Load test checkout',
            fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
        },
    ],
};

check(
    44,
    'updateRecordViaLinkedView',
    'Marking Redesign hero banner as Done from the Design Tasks linked view updates the source Work Items database and reflects Done in both the Design Tasks and High Priority views.',
    {
        database: workItems,
        views: workItemViews,
        sourceViewId: 'view-design',
        recordId: 'rec-40',
        fieldUpdates: { status: 'Done' },
    },
    {
        database: {
            id: 'db-work',
            title: 'Work Items',
            records: [
                {
                    id: 'rec-40',
                    title: 'Redesign hero banner',
                    fields: { team: 'Design', priority: 'High', status: 'Done' },
                },
                {
                    id: 'rec-42',
                    title: 'Load test checkout',
                    fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
                },
            ],
        },
        views: [
            {
                viewId: 'view-design',
                pageId: 'page-design-hub',
                name: 'Design Tasks',
                databaseId: 'db-work',
                records: [
                    {
                        id: 'rec-40',
                        title: 'Redesign hero banner',
                        fields: { team: 'Design', priority: 'High', status: 'Done' },
                    },
                ],
            },
            {
                viewId: 'view-high',
                pageId: 'page-launch-ready',
                name: 'High Priority',
                databaseId: 'db-work',
                records: [
                    {
                        id: 'rec-40',
                        title: 'Redesign hero banner',
                        fields: { team: 'Design', priority: 'High', status: 'Done' },
                    },
                    {
                        id: 'rec-42',
                        title: 'Load test checkout',
                        fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
                    },
                ],
            },
        ],
    },
);

check(
    44,
    'updateRecordViaLinkedView',
    'Lowering the banner task’s priority removes it from High Priority and keeps it in Design Tasks.',
    {
        database: workItems,
        views: workItemViews,
        sourceViewId: 'view-design',
        recordId: 'rec-40',
        fieldUpdates: { priority: 'Low' },
    },
    {
        database: {
            id: 'db-work',
            title: 'Work Items',
            records: [
                {
                    id: 'rec-40',
                    title: 'Redesign hero banner',
                    fields: { team: 'Design', priority: 'Low', status: 'In Progress' },
                },
                {
                    id: 'rec-42',
                    title: 'Load test checkout',
                    fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
                },
            ],
        },
        views: [
            {
                viewId: 'view-design',
                pageId: 'page-design-hub',
                name: 'Design Tasks',
                databaseId: 'db-work',
                records: [
                    {
                        id: 'rec-40',
                        title: 'Redesign hero banner',
                        fields: { team: 'Design', priority: 'Low', status: 'In Progress' },
                    },
                ],
            },
            {
                viewId: 'view-high',
                pageId: 'page-launch-ready',
                name: 'High Priority',
                databaseId: 'db-work',
                records: [
                    {
                        id: 'rec-42',
                        title: 'Load test checkout',
                        fields: { team: 'Engineering', priority: 'High', status: 'Todo' },
                    },
                ],
            },
        ],
    },
);

check(
    44,
    'removeEmbeddedView',
    'Removing the High Priority linked view block from the Launch Readiness page deletes only that embed while leaving the Design Hub page and all Work Items records intact.',
    {
        pages: [
            {
                id: 'page-design-hub',
                blocks: [
                    {
                        id: 'blk-d1',
                        type: 'linkedDatabaseView',
                        databaseId: 'db-work',
                        viewId: 'view-design',
                    },
                ],
            },
            {
                id: 'page-launch-ready',
                blocks: [
                    { id: 'blk-l1', type: 'paragraph', text: 'Launch checklist summary.' },
                    { id: 'blk-l2', type: 'linkedDatabaseView', databaseId: 'db-work', viewId: 'view-high' },
                ],
            },
        ],
        databases: [
            {
                id: 'db-work',
                title: 'Work Items',
                records: [
                    {
                        id: 'rec-40',
                        title: 'Redesign hero banner',
                        fields: { team: 'Design', priority: 'High' },
                    },
                    {
                        id: 'rec-42',
                        title: 'Load test checkout',
                        fields: { team: 'Engineering', priority: 'High' },
                    },
                ],
            },
        ],
        pageId: 'page-launch-ready',
        embedBlockId: 'blk-l2',
    },
    {
        pages: [
            {
                id: 'page-design-hub',
                blocks: [
                    {
                        id: 'blk-d1',
                        type: 'linkedDatabaseView',
                        databaseId: 'db-work',
                        viewId: 'view-design',
                    },
                ],
            },
            {
                id: 'page-launch-ready',
                blocks: [{ id: 'blk-l1', type: 'paragraph', text: 'Launch checklist summary.' }],
            },
        ],
        databases: [
            {
                id: 'db-work',
                title: 'Work Items',
                records: [
                    {
                        id: 'rec-40',
                        title: 'Redesign hero banner',
                        fields: { team: 'Design', priority: 'High' },
                    },
                    {
                        id: 'rec-42',
                        title: 'Load test checkout',
                        fields: { team: 'Engineering', priority: 'High' },
                    },
                ],
            },
        ],
    },
);

// #45 – Table views with inline cell editing
check(
    45,
    'applyTableCellEdits',
    'Editing text, date, number and status cells inline across two rows in the Backlog table updates those underlying records while preserving each record page body.',
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            schema: [
                { key: 'notes', type: 'text' },
                { key: 'dueDate', type: 'date' },
                { key: 'estimate', type: 'number' },
                { key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] },
            ],
            records: [
                {
                    id: 'rec-50',
                    title: 'Add CSV import',
                    fields: { notes: 'Initial scope', dueDate: '2026-07-01', estimate: 3, status: 'Todo' },
                    blocks: [{ id: 'blk-50', type: 'paragraph', text: 'Support UTF-8 headers.' }],
                },
                {
                    id: 'rec-51',
                    title: 'Improve table search',
                    fields: { notes: 'Pending spec', dueDate: '2026-07-05', estimate: 5, status: 'Todo' },
                    blocks: [{ id: 'blk-51', type: 'paragraph', text: 'Match partial words.' }],
                },
            ],
        },
        edits: [
            { recordId: 'rec-50', field: 'notes', value: 'Handles quoted commas' },
            { recordId: 'rec-50', field: 'dueDate', value: '2026-07-10' },
            { recordId: 'rec-51', field: 'estimate', value: 8 },
            { recordId: 'rec-51', field: 'status', value: 'In Progress' },
        ],
    },
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            schema: [
                { key: 'notes', type: 'text' },
                { key: 'dueDate', type: 'date' },
                { key: 'estimate', type: 'number' },
                { key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] },
            ],
            records: [
                {
                    id: 'rec-50',
                    title: 'Add CSV import',
                    fields: {
                        notes: 'Handles quoted commas',
                        dueDate: '2026-07-10',
                        estimate: 3,
                        status: 'Todo',
                    },
                    blocks: [{ id: 'blk-50', type: 'paragraph', text: 'Support UTF-8 headers.' }],
                },
                {
                    id: 'rec-51',
                    title: 'Improve table search',
                    fields: {
                        notes: 'Pending spec',
                        dueDate: '2026-07-05',
                        estimate: 8,
                        status: 'In Progress',
                    },
                    blocks: [{ id: 'blk-51', type: 'paragraph', text: 'Match partial words.' }],
                },
            ],
        },
        applied: [
            { recordId: 'rec-50', field: 'notes', value: 'Handles quoted commas' },
            { recordId: 'rec-50', field: 'dueDate', value: '2026-07-10' },
            { recordId: 'rec-51', field: 'estimate', value: 8 },
            { recordId: 'rec-51', field: 'status', value: 'In Progress' },
        ],
        rejected: [],
    },
);

check(
    45,
    'applyTableCellEdits',
    'A mixed edit saves Done, reports both invalid cells and retains the prior due date and estimate.',
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            schema: [
                { key: 'dueDate', type: 'date' },
                { key: 'estimate', type: 'number' },
                { key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] },
            ],
            records: [
                {
                    id: 'rec-50',
                    title: 'Add CSV import',
                    fields: { dueDate: '2026-07-01', estimate: 3, status: 'In Progress' },
                    blocks: [],
                },
            ],
        },
        edits: [
            { recordId: 'rec-50', field: 'dueDate', value: '2026-13-40' },
            { recordId: 'rec-50', field: 'estimate', value: 'large' },
            { recordId: 'rec-50', field: 'status', value: 'Done' },
        ],
    },
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            schema: [
                { key: 'dueDate', type: 'date' },
                { key: 'estimate', type: 'number' },
                { key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] },
            ],
            records: [
                {
                    id: 'rec-50',
                    title: 'Add CSV import',
                    fields: { dueDate: '2026-07-01', estimate: 3, status: 'Done' },
                    blocks: [],
                },
            ],
        },
        applied: [{ recordId: 'rec-50', field: 'status', value: 'Done' }],
        rejected: [
            {
                recordId: 'rec-50',
                field: 'dueDate',
                code: 'INVALID_DATE',
                message: 'Field dueDate must be a valid YYYY-MM-DD date.',
            },
            {
                recordId: 'rec-50',
                field: 'estimate',
                code: 'INVALID_NUMBER',
                message: 'Field estimate must be a finite number.',
            },
        ],
    },
);

check(
    45,
    'applyTableCellEdits',
    'Submitting inline table edits for a nonexistent row and an undefined column rejects both edits and leaves all stored records untouched.',
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            schema: [{ key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] }],
            records: [{ id: 'rec-50', title: 'Add CSV import', fields: { status: 'Todo' }, blocks: [] }],
        },
        edits: [
            { recordId: 'rec-999', field: 'status', value: 'Done' },
            { recordId: 'rec-50', field: 'priority', value: 'High' },
        ],
    },
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            schema: [{ key: 'status', type: 'status', options: ['Todo', 'In Progress', 'Done'] }],
            records: [{ id: 'rec-50', title: 'Add CSV import', fields: { status: 'Todo' }, blocks: [] }],
        },
        applied: [],
        rejected: [
            {
                recordId: 'rec-999',
                field: 'status',
                code: 'UNKNOWN_RECORD',
                message: 'Record rec-999 does not exist.',
            },
            {
                recordId: 'rec-50',
                field: 'priority',
                code: 'UNKNOWN_FIELD',
                message: 'Field priority is not defined in schema.',
            },
        ],
    },
);

check(
    45,
    'buildTableView',
    'Reopening the Backlog table for columns status, due date and estimate renders each row directly from the saved underlying record values.',
    {
        database: {
            id: 'db-backlog',
            title: 'Backlog',
            records: [
                {
                    id: 'rec-50',
                    title: 'Add CSV import',
                    fields: {
                        notes: 'Handles quoted commas',
                        dueDate: '2026-07-10',
                        estimate: 3,
                        status: 'Done',
                    },
                },
                {
                    id: 'rec-51',
                    title: 'Improve table search',
                    fields: {
                        notes: 'Pending spec',
                        dueDate: '2026-07-05',
                        estimate: 8,
                        status: 'In Progress',
                    },
                },
            ],
        },
        columns: ['status', 'dueDate', 'estimate'],
    },
    {
        databaseId: 'db-backlog',
        columns: ['status', 'dueDate', 'estimate'],
        rows: [
            {
                recordId: 'rec-50',
                title: 'Add CSV import',
                cells: { status: 'Done', dueDate: '2026-07-10', estimate: 3 },
            },
            {
                recordId: 'rec-51',
                title: 'Improve table search',
                cells: { status: 'In Progress', dueDate: '2026-07-05', estimate: 8 },
            },
        ],
    },
);

// #46 – Compact list layout for user-defined databases
check(
    46,
    'buildCompactListView',
    'The compact Reading Queue shows only titles, statuses and due dates, omitting page bodies and unselected fields.',
    {
        database: {
            id: 'db-reading',
            title: 'Reading Queue',
            records: [
                {
                    id: 'rec-60',
                    title: 'Draft caching RFC',
                    fields: {
                        status: 'Unread',
                        dueDate: '2026-08-03',
                        author: 'Nadia',
                        notes: 'Long review',
                    },
                    blocks: [{ id: 'blk-60', type: 'paragraph', text: 'Detailed benchmarks.' }],
                },
                {
                    id: 'rec-61',
                    title: 'Design system audit',
                    fields: {
                        status: 'Reading',
                        dueDate: '2026-08-07',
                        author: 'Theo',
                        notes: 'Check contrast',
                    },
                    blocks: [{ id: 'blk-61', type: 'paragraph', text: 'Color token table.' }],
                },
            ],
        },
        selectedFields: ['status', 'dueDate'],
        maxVisibleFields: 3,
    },
    {
        databaseId: 'db-reading',
        layout: 'compact-list',
        items: [
            {
                recordId: 'rec-60',
                title: 'Draft caching RFC',
                fields: [
                    { key: 'status', value: 'Unread' },
                    { key: 'dueDate', value: '2026-08-03' },
                ],
            },
            {
                recordId: 'rec-61',
                title: 'Design system audit',
                fields: [
                    { key: 'status', value: 'Reading' },
                    { key: 'dueDate', value: '2026-08-07' },
                ],
            },
        ],
    },
);

check(
    46,
    'buildCompactListView',
    'Rendering the Reading Queue compact list on a narrow screen limited to two visible fields displays only the first two selected fields and keeps a record whose due date is unset.',
    {
        database: {
            id: 'db-reading',
            title: 'Reading Queue',
            records: [
                { id: 'rec-60', title: 'Draft caching RFC', fields: { status: 'Unread', author: 'Nadia' } },
            ],
        },
        selectedFields: ['status', 'dueDate', 'author'],
        maxVisibleFields: 2,
    },
    {
        databaseId: 'db-reading',
        layout: 'compact-list',
        items: [
            {
                recordId: 'rec-60',
                title: 'Draft caching RFC',
                fields: [
                    { key: 'status', value: 'Unread' },
                    { key: 'dueDate', value: null },
                ],
            },
        ],
    },
);

check(
    46,
    'renameRecordInCompactList',
    'Renaming the caching RFC in the narrow list updates its source record and the refreshed title.',
    {
        database: {
            id: 'db-reading',
            title: 'Reading Queue',
            records: [
                {
                    id: 'rec-60',
                    title: 'Draft caching RFC',
                    fields: { status: 'Unread', dueDate: '2026-08-03', author: 'Nadia' },
                },
                {
                    id: 'rec-61',
                    title: 'Design system audit',
                    fields: { status: 'Reading', dueDate: '2026-08-07', author: 'Theo' },
                },
            ],
        },
        selectedFields: ['status', 'dueDate', 'author'],
        maxVisibleFields: 2,
        recordId: 'rec-60',
        newTitle: 'Final caching RFC',
    },
    {
        database: {
            id: 'db-reading',
            title: 'Reading Queue',
            records: [
                {
                    id: 'rec-60',
                    title: 'Final caching RFC',
                    fields: { status: 'Unread', dueDate: '2026-08-03', author: 'Nadia' },
                },
                {
                    id: 'rec-61',
                    title: 'Design system audit',
                    fields: { status: 'Reading', dueDate: '2026-08-07', author: 'Theo' },
                },
            ],
        },
        list: {
            databaseId: 'db-reading',
            layout: 'compact-list',
            items: [
                {
                    recordId: 'rec-60',
                    title: 'Final caching RFC',
                    fields: [
                        { key: 'status', value: 'Unread' },
                        { key: 'dueDate', value: '2026-08-03' },
                    ],
                },
                {
                    recordId: 'rec-61',
                    title: 'Design system audit',
                    fields: [
                        { key: 'status', value: 'Reading' },
                        { key: 'dueDate', value: '2026-08-07' },
                    ],
                },
            ],
        },
    },
);

// #47 – Kanban board grouped by status
check(
    47,
    'projectKanbanBoard',
    'Grouping three tasks into ordered Todo, In Progress, Review and Done lanes displays each task once in its matching lane and retains the empty Review lane.',
    {
        statusField: 'status',
        laneOrder: ['Todo', 'In Progress', 'Review', 'Done'],
        records: [
            { id: 'rec-70', title: 'Build importer', fields: { status: 'Todo', owner: 'user-nina' } },
            {
                id: 'rec-71',
                title: 'Write migration guide',
                fields: { status: 'In Progress', owner: 'user-omar' },
            },
            {
                id: 'rec-72',
                title: 'Archive legacy endpoints',
                fields: { status: 'Done', owner: 'user-nina' },
            },
        ],
    },
    {
        statusField: 'status',
        lanes: [
            {
                status: 'Todo',
                cards: [
                    { id: 'rec-70', title: 'Build importer', fields: { status: 'Todo', owner: 'user-nina' } },
                ],
            },
            {
                status: 'In Progress',
                cards: [
                    {
                        id: 'rec-71',
                        title: 'Write migration guide',
                        fields: { status: 'In Progress', owner: 'user-omar' },
                    },
                ],
            },
            { status: 'Review', cards: [] },
            {
                status: 'Done',
                cards: [
                    {
                        id: 'rec-72',
                        title: 'Archive legacy endpoints',
                        fields: { status: 'Done', owner: 'user-nina' },
                    },
                ],
            },
        ],
    },
);

check(
    47,
    'moveKanbanCard',
    'Moving “Build importer” to In Progress updates the record and places the card in a single lane.',
    {
        statusField: 'status',
        laneOrder: ['Todo', 'In Progress', 'Done'],
        records: [
            { id: 'rec-70', title: 'Build importer', fields: { status: 'Todo', owner: 'user-nina' } },
            {
                id: 'rec-71',
                title: 'Write migration guide',
                fields: { status: 'In Progress', owner: 'user-omar' },
            },
        ],
        recordId: 'rec-70',
        targetStatus: 'In Progress',
    },
    {
        ok: true,
        records: [
            { id: 'rec-70', title: 'Build importer', fields: { status: 'In Progress', owner: 'user-nina' } },
            {
                id: 'rec-71',
                title: 'Write migration guide',
                fields: { status: 'In Progress', owner: 'user-omar' },
            },
        ],
        lanes: [
            { status: 'Todo', cards: [] },
            {
                status: 'In Progress',
                cards: [
                    {
                        id: 'rec-70',
                        title: 'Build importer',
                        fields: { status: 'In Progress', owner: 'user-nina' },
                    },
                    {
                        id: 'rec-71',
                        title: 'Write migration guide',
                        fields: { status: 'In Progress', owner: 'user-omar' },
                    },
                ],
            },
            { status: 'Done', cards: [] },
        ],
    },
);

check(
    47,
    'moveKanbanCard',
    'Attempting to move task Build importer into an undefined Blocked lane rejects the move and leaves the underlying task status and board lanes unchanged.',
    {
        statusField: 'status',
        laneOrder: ['Todo', 'In Progress', 'Done'],
        records: [{ id: 'rec-70', title: 'Build importer', fields: { status: 'Todo', owner: 'user-nina' } }],
        recordId: 'rec-70',
        targetStatus: 'Blocked',
    },
    {
        ok: false,
        code: 'INVALID_STATUS',
        records: [{ id: 'rec-70', title: 'Build importer', fields: { status: 'Todo', owner: 'user-nina' } }],
        lanes: [
            {
                status: 'Todo',
                cards: [
                    { id: 'rec-70', title: 'Build importer', fields: { status: 'Todo', owner: 'user-nina' } },
                ],
            },
            { status: 'In Progress', cards: [] },
            { status: 'Done', cards: [] },
        ],
    },
);

check(
    47,
    'projectKanbanBoard',
    'After a table edit, the board shows “Build importer” in Done and the task with no status in Unassigned.',
    {
        statusField: 'status',
        laneOrder: ['Todo', 'In Progress', 'Done'],
        records: [
            { id: 'rec-70', title: 'Build importer', fields: { status: 'Done', owner: 'user-nina' } },
            { id: 'rec-73', title: 'Draft release notes', fields: { status: null, owner: 'user-omar' } },
        ],
    },
    {
        statusField: 'status',
        lanes: [
            { status: 'Todo', cards: [] },
            { status: 'In Progress', cards: [] },
            {
                status: 'Done',
                cards: [
                    { id: 'rec-70', title: 'Build importer', fields: { status: 'Done', owner: 'user-nina' } },
                ],
            },
            {
                status: 'Unassigned',
                cards: [
                    {
                        id: 'rec-73',
                        title: 'Draft release notes',
                        fields: { status: null, owner: 'user-omar' },
                    },
                ],
            },
        ],
    },
);

// #48 – Calendar view for dated database records
check(
    48,
    'buildCalendarMonth',
    'The June 2026 calendar places tasks on their due dates and excludes a task published in June that is due in July.',
    {
        dateField: 'dueDate',
        year: 2026,
        month: 6,
        records: [
            {
                id: 'rec-80',
                title: 'Ship beta',
                publishedAt: '2026-05-01',
                fields: { dueDate: '2026-06-10' },
            },
            {
                id: 'rec-81',
                title: 'Publish docs',
                publishedAt: '2026-06-02',
                fields: { dueDate: '2026-06-10' },
            },
            {
                id: 'rec-82',
                title: 'Send customer recap',
                publishedAt: '2026-06-05',
                fields: { dueDate: '2026-07-02' },
            },
        ],
    },
    {
        year: 2026,
        month: 6,
        dateField: 'dueDate',
        days: {
            '2026-06-10': [
                { id: 'rec-80', title: 'Ship beta', date: '2026-06-10' },
                { id: 'rec-81', title: 'Publish docs', date: '2026-06-10' },
            ],
        },
        undatedIds: [],
    },
);

check(
    48,
    'buildCalendarMonth',
    'Plotting tasks for June 2026 when Plan Q4 offsite has no due date keeps it off all calendar days and records it as undated.',
    {
        dateField: 'dueDate',
        year: 2026,
        month: 6,
        records: [
            {
                id: 'rec-80',
                title: 'Ship beta',
                publishedAt: '2026-05-01',
                fields: { dueDate: '2026-06-10' },
            },
            { id: 'rec-83', title: 'Plan Q4 offsite', publishedAt: '2026-06-04', fields: { dueDate: null } },
        ],
    },
    {
        year: 2026,
        month: 6,
        dateField: 'dueDate',
        days: { '2026-06-10': [{ id: 'rec-80', title: 'Ship beta', date: '2026-06-10' }] },
        undatedIds: ['rec-83'],
    },
);

check(
    48,
    'rescheduleCalendarRecord',
    'Moving “Ship beta” from June 10 to June 18 updates the due date and calendar while preserving the publication date.',
    {
        dateField: 'dueDate',
        year: 2026,
        month: 6,
        records: [
            {
                id: 'rec-80',
                title: 'Ship beta',
                publishedAt: '2026-05-01',
                fields: { dueDate: '2026-06-10' },
            },
            {
                id: 'rec-81',
                title: 'Publish docs',
                publishedAt: '2026-06-02',
                fields: { dueDate: '2026-06-10' },
            },
        ],
        recordId: 'rec-80',
        newDate: '2026-06-18',
    },
    {
        ok: true,
        records: [
            {
                id: 'rec-80',
                title: 'Ship beta',
                publishedAt: '2026-05-01',
                fields: { dueDate: '2026-06-18' },
            },
            {
                id: 'rec-81',
                title: 'Publish docs',
                publishedAt: '2026-06-02',
                fields: { dueDate: '2026-06-10' },
            },
        ],
        calendar: {
            year: 2026,
            month: 6,
            dateField: 'dueDate',
            days: {
                '2026-06-10': [{ id: 'rec-81', title: 'Publish docs', date: '2026-06-10' }],
                '2026-06-18': [{ id: 'rec-80', title: 'Ship beta', date: '2026-06-18' }],
            },
            undatedIds: [],
        },
    },
);

check(
    48,
    'rescheduleCalendarRecord',
    'Attempting to reschedule Ship beta to invalid date 2026-06-31 rejects the change and keeps Ship beta on 2026-06-10 in both the record list and June 2026 calendar.',
    {
        dateField: 'dueDate',
        year: 2026,
        month: 6,
        records: [
            {
                id: 'rec-80',
                title: 'Ship beta',
                publishedAt: '2026-05-01',
                fields: { dueDate: '2026-06-10' },
            },
        ],
        recordId: 'rec-80',
        newDate: '2026-06-31',
    },
    {
        ok: false,
        code: 'INVALID_DATE',
        records: [
            {
                id: 'rec-80',
                title: 'Ship beta',
                publishedAt: '2026-05-01',
                fields: { dueDate: '2026-06-10' },
            },
        ],
        calendar: {
            year: 2026,
            month: 6,
            dateField: 'dueDate',
            days: { '2026-06-10': [{ id: 'rec-80', title: 'Ship beta', date: '2026-06-10' }] },
            undatedIds: [],
        },
    },
);

check(
    40,
    'openRecordPage',
    'A missing viewer identity cannot open a restricted database record.',
    { database: { id: 'notes', records: [{ id: 'private', allowedViewerIds: ['author'] }] }, recordId: 'private' },
    { ok: false, code: 'ACCESS_DENIED', databaseId: 'notes', recordId: 'private' },
);
