import { casesFor } from './support/unit.mjs';

const check = casesFor('views');

const SHARED_TASKS = Object.freeze([
    Object.freeze({
        id: 'task-1',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Fix billing webhook',
            status: 'In Progress',
            priority: 2,
            owner: 'Maya',
            dueDate: '2026-05-12',
        }),
    }),
    Object.freeze({
        id: 'task-2',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Audit login tokens',
            status: 'Todo',
            priority: 3,
            owner: 'Leo',
            dueDate: '2026-05-08',
        }),
    }),
    Object.freeze({
        id: 'task-3',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Write release notes',
            status: 'In Progress',
            priority: 1,
            owner: 'Maya',
            dueDate: '2026-05-15',
        }),
    }),
]);

const FILTER_SCHEMA = Object.freeze({
    dueDate: 'date',
    ownerId: 'person',
    points: 'number',
    status: 'status',
    lifecycle: 'status',
});

const FILTER_RECORDS = Object.freeze([
    Object.freeze({
        id: 'rec-10',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Migrate invoice cron',
            dueDate: '2026-05-08',
            ownerId: 'user-maya',
            points: 8,
            status: 'In Progress',
            lifecycle: 'Active',
        }),
    }),
    Object.freeze({
        id: 'rec-11',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Verify webhook signature',
            dueDate: '2026-05-10',
            ownerId: 'user-leo',
            points: 5,
            status: 'In Progress',
            lifecycle: 'Active',
        }),
    }),
    Object.freeze({
        id: 'rec-12',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Update API changelog',
            dueDate: '2026-05-14',
            ownerId: 'user-maya',
            points: 3,
            status: 'Done',
            lifecycle: 'Active',
        }),
    }),
    Object.freeze({
        id: 'rec-13',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Draft onboarding checklist',
            dueDate: null,
            ownerId: null,
            points: null,
            status: null,
            lifecycle: 'Active',
        }),
    }),
]);

const PRESET_RECORDS = Object.freeze([
    Object.freeze({
        id: 'rec-20',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Ship billing banner',
            ownerId: 'user-maya',
            status: 'In Progress',
            lifecycle: 'Active',
            points: 5,
        }),
    }),
    Object.freeze({
        id: 'rec-21',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Close Q1 audit',
            ownerId: 'user-maya',
            status: 'Done',
            lifecycle: 'Active',
            points: 2,
        }),
    }),
    Object.freeze({
        id: 'rec-22',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Rotate staging keys',
            ownerId: 'user-leo',
            status: 'Todo',
            lifecycle: 'Active',
            points: 8,
        }),
    }),
    Object.freeze({
        id: 'rec-23',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Legacy migration note',
            ownerId: 'user-maya',
            status: 'Todo',
            lifecycle: 'Archived',
            points: 1,
        }),
    }),
]);

const FIELD_VISIBILITY_RECORDS = Object.freeze([
    Object.freeze({
        id: 'rec-30',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Fix billing webhook',
            status: 'In Progress',
            owner: 'Maya',
            points: 5,
            dueDate: '2026-05-12',
        }),
    }),
    Object.freeze({
        id: 'rec-31',
        databaseId: 'db-tasks',
        fields: Object.freeze({
            title: 'Audit login tokens',
            status: 'Todo',
            owner: 'Leo',
            points: 3,
            dueDate: '2026-05-08',
        }),
    }),
]);

const SEARCH_ITEMS = Object.freeze([
    Object.freeze({
        id: 'task-40',
        kind: 'record',
        databaseId: 'db-tasks',
        allowedViewerIds: null,
        fields: Object.freeze({
            title: 'Verify aurora-canary rollout',
            status: 'In Progress',
            lifecycle: 'Active',
        }),
        body: 'Run smoke checks before promoting the release.',
    }),
    Object.freeze({
        id: 'task-41',
        kind: 'record',
        databaseId: 'db-tasks',
        allowedViewerIds: Object.freeze(['user-maya']),
        fields: Object.freeze({ title: 'Private incident follow-up', status: 'Todo', lifecycle: 'Active' }),
        body: 'Review aurora-canary latency spike with security.',
    }),
    Object.freeze({
        id: 'task-42',
        kind: 'record',
        databaseId: 'db-tasks',
        allowedViewerIds: null,
        fields: Object.freeze({ title: 'Refresh staging fixtures', status: 'Todo', lifecycle: 'Active' }),
        body: 'Reset sample billing accounts.',
    }),
    Object.freeze({
        id: 'task-43',
        kind: 'record',
        databaseId: 'db-tasks',
        allowedViewerIds: null,
        fields: Object.freeze({
            title: 'Archived aurora-canary checklist',
            status: 'Done',
            lifecycle: 'Archived',
        }),
        body: 'Old release notes.',
    }),
    Object.freeze({
        id: 'bug-44',
        kind: 'record',
        databaseId: 'db-bugs',
        allowedViewerIds: null,
        fields: Object.freeze({
            title: 'Crash in aurora-canary worker',
            status: 'Open',
            lifecycle: 'Active',
        }),
        body: 'Stack trace from worker pool.',
    }),
    Object.freeze({
        id: 'page-45',
        kind: 'page',
        databaseId: null,
        allowedViewerIds: null,
        fields: Object.freeze({ title: 'Q2 Launch Handbook' }),
        body: 'Track aurora-canary metrics during launch week.',
    }),
]);

const LARGE_TRACKER_RECORDS = Object.freeze(
    Array.from({ length: 60 }, (_, index) => {
        const number = index + 1;
        return Object.freeze({
            id: `trk-${String(number).padStart(3, '0')}`,
            databaseId: 'db-tracker',
            fields: Object.freeze({
                title: `Imported task ${number}`,
                status: number % 3 === 0 ? 'Blocked' : 'Open',
                priority: number,
            }),
        });
    }),
);

// #49 – Named database views with layouts, sorting and grouping
check(
    49,
    'saveDatabaseView',
    'Saving a Backlog Table view with table layout, due date sort and owner grouping alongside Sprint Board retains both view configurations on the tasks database.',
    {
        views: [
            {
                id: 'view-board',
                databaseId: 'db-tasks',
                name: 'Sprint Board',
                layout: 'board',
                sort: { field: 'priority', direction: 'asc' },
                groupBy: 'status',
                shared: true,
                ownerId: 'user-maya',
            },
        ],
        view: {
            id: 'view-table',
            databaseId: 'db-tasks',
            name: 'Backlog Table',
            layout: 'table',
            sort: { field: 'dueDate', direction: 'asc' },
            groupBy: 'owner',
            shared: true,
            ownerId: 'user-maya',
        },
        viewerId: 'user-maya',
    },
    {
        ok: true,
        views: [
            {
                id: 'view-board',
                databaseId: 'db-tasks',
                name: 'Sprint Board',
                layout: 'board',
                sort: { field: 'priority', direction: 'asc' },
                groupBy: 'status',
                shared: true,
                ownerId: 'user-maya',
            },
            {
                id: 'view-table',
                databaseId: 'db-tasks',
                name: 'Backlog Table',
                layout: 'table',
                sort: { field: 'dueDate', direction: 'asc' },
                groupBy: 'owner',
                shared: true,
                ownerId: 'user-maya',
            },
        ],
    },
);

const savedViews = [
    {
        id: 'view-board',
        databaseId: 'db-tasks',
        name: 'Sprint Board',
        layout: 'board',
        sort: { field: 'priority', direction: 'asc' },
        groupBy: 'status',
        shared: true,
        ownerId: 'user-maya',
    },
    {
        id: 'view-table',
        databaseId: 'db-tasks',
        name: 'Backlog Table',
        layout: 'table',
        sort: { field: 'dueDate', direction: 'asc' },
        groupBy: 'owner',
        shared: true,
        ownerId: 'user-maya',
    },
];

check(
    49,
    'renderDatabaseView',
    'Rendering the Sprint Board view for Maya groups the three tasks by status and sorts each group by ascending priority.',
    { views: savedViews, viewId: 'view-board', records: SHARED_TASKS, viewerId: 'user-maya' },
    {
        ok: true,
        view: {
            id: 'view-board',
            name: 'Sprint Board',
            layout: 'board',
            sort: { field: 'priority', direction: 'asc' },
            groupBy: 'status',
        },
        groups: [
            { key: 'In Progress', records: [SHARED_TASKS[2], SHARED_TASKS[0]] },
            { key: 'Todo', records: [SHARED_TASKS[1]] },
        ],
    },
);

check(
    49,
    'renderDatabaseView',
    'Rendering the shared Backlog Table view as Leo over the same three tasks switches to the table layout grouped by owner and sorted by ascending due date.',
    { views: savedViews, viewId: 'view-table', records: SHARED_TASKS, viewerId: 'user-leo' },
    {
        ok: true,
        view: {
            id: 'view-table',
            name: 'Backlog Table',
            layout: 'table',
            sort: { field: 'dueDate', direction: 'asc' },
            groupBy: 'owner',
        },
        groups: [
            { key: 'Leo', records: [SHARED_TASKS[1]] },
            { key: 'Maya', records: [SHARED_TASKS[0], SHARED_TASKS[2]] },
        ],
    },
);

check(
    49,
    'saveDatabaseView',
    'Updating the shared Sprint Board view to sort by descending priority as Leo leaves the Backlog Table view configuration unchanged.',
    {
        views: savedViews,
        view: {
            id: 'view-board',
            databaseId: 'db-tasks',
            name: 'Sprint Board',
            layout: 'board',
            sort: { field: 'priority', direction: 'desc' },
            groupBy: 'status',
            shared: true,
            ownerId: 'user-maya',
        },
        viewerId: 'user-leo',
    },
    {
        ok: true,
        views: [
            {
                id: 'view-board',
                databaseId: 'db-tasks',
                name: 'Sprint Board',
                layout: 'board',
                sort: { field: 'priority', direction: 'desc' },
                groupBy: 'status',
                shared: true,
                ownerId: 'user-maya',
            },
            {
                id: 'view-table',
                databaseId: 'db-tasks',
                name: 'Backlog Table',
                layout: 'table',
                sort: { field: 'dueDate', direction: 'asc' },
                groupBy: 'owner',
                shared: true,
                ownerId: 'user-maya',
            },
        ],
    },
);

check(
    49,
    'renderDatabaseView',
    'Opening the private Personal Queue view owned by Maya as teammate Leo is denied with a forbidden access result.',
    {
        views: [
            {
                id: 'view-private',
                databaseId: 'db-tasks',
                name: 'Personal Queue',
                layout: 'list',
                sort: { field: 'priority', direction: 'asc' },
                groupBy: 'status',
                shared: false,
                ownerId: 'user-maya',
            },
        ],
        viewId: 'view-private',
        records: SHARED_TASKS,
        viewerId: 'user-leo',
    },
    { ok: false, error: 'forbidden' },
);

// #50 – Typed field filter operators
check(
    50,
    'filterDatabaseRecords',
    'Filtering tasks with a due date before 2026-05-10 includes a task due on 2026-05-08 and excludes tasks due on the 2026-05-10 boundary, due on 2026-05-14 or missing a due date.',
    {
        schema: FILTER_SCHEMA,
        records: FILTER_RECORDS,
        filters: [{ field: 'dueDate', operator: 'before', value: '2026-05-10' }],
        viewerId: 'user-maya',
    },
    { ok: true, records: [FILTER_RECORDS[0]] },
);

check(
    50,
    'filterDatabaseRecords',
    'Applying “owner is me” and “In Progress” as Maya returns only her active task, excluding Leo’s and unassigned tasks.',
    {
        schema: FILTER_SCHEMA,
        records: FILTER_RECORDS,
        filters: [
            { field: 'ownerId', operator: 'isCurrentUser', value: null },
            { field: 'status', operator: 'is', value: 'In Progress' },
        ],
        viewerId: 'user-maya',
    },
    { ok: true, records: [FILTER_RECORDS[0]] },
);

check(
    50,
    'filterDatabaseRecords',
    'Filtering tasks with story points greater than or equal to 5 includes tasks with 5 and 8 points and excludes a task with 3 points and a task with no estimate.',
    {
        schema: FILTER_SCHEMA,
        records: FILTER_RECORDS,
        filters: [{ field: 'points', operator: 'gte', value: 5 }],
        viewerId: 'user-maya',
    },
    { ok: true, records: [FILTER_RECORDS[0], FILTER_RECORDS[1]] },
);

check(
    50,
    'filterDatabaseRecords',
    'Filtering a status field with the numeric greater than operator rejects the rule as an invalid operator.',
    {
        schema: FILTER_SCHEMA,
        records: FILTER_RECORDS,
        filters: [{ field: 'status', operator: 'gt', value: 5 }],
        viewerId: 'user-maya',
    },
    { ok: false, error: 'invalid_operator' },
);

check(
    50,
    'listFieldFilterOperators',
    'Listing filter operators for date, person, number and status fields returns only the operators valid for each field type.',
    { fieldTypes: ['date', 'person', 'number', 'status'] },
    {
        date: ['before', 'onOrBefore', 'on', 'onOrAfter', 'after', 'isEmpty'],
        person: ['is', 'isNot', 'isCurrentUser', 'isEmpty'],
        number: ['eq', 'gt', 'gte', 'lt', 'lte', 'isEmpty'],
        status: ['is', 'isNot', 'isEmpty'],
    },
);

// #51 – Reusable quick filter presets
check(
    51,
    'saveQuickFilterPreset',
    'Saving the My Open Tasks quick filter preset stores its dynamic rules alongside the existing High Priority preset.',
    {
        presets: [
            {
                id: 'preset-high',
                databaseId: 'db-tasks',
                name: 'High Priority',
                filters: [{ field: 'points', operator: 'gte', value: 5 }],
            },
        ],
        preset: {
            id: 'preset-my-open',
            databaseId: 'db-tasks',
            name: 'My Open Tasks',
            filters: [
                { field: 'ownerId', operator: 'isCurrentUser', value: null },
                { field: 'status', operator: 'isNot', value: 'Done' },
            ],
        },
    },
    {
        ok: true,
        presets: [
            {
                id: 'preset-high',
                databaseId: 'db-tasks',
                name: 'High Priority',
                filters: [{ field: 'points', operator: 'gte', value: 5 }],
            },
            {
                id: 'preset-my-open',
                databaseId: 'db-tasks',
                name: 'My Open Tasks',
                filters: [
                    { field: 'ownerId', operator: 'isCurrentUser', value: null },
                    { field: 'status', operator: 'isNot', value: 'Done' },
                ],
            },
        ],
    },
);

const quickFilters = [
    {
        id: 'preset-my-open',
        databaseId: 'db-tasks',
        name: 'My Open Tasks',
        filters: [
            { field: 'ownerId', operator: 'isCurrentUser', value: null },
            { field: 'status', operator: 'isNot', value: 'Done' },
        ],
    },
];

check(
    51,
    'applyQuickFilterPreset',
    "Applying the My Open Tasks preset as Maya narrows the active task list to only Maya's open tasks while excluding archived and completed items.",
    {
        schema: FILTER_SCHEMA,
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        presets: quickFilters,
        activePresetId: 'preset-my-open',
        records: PRESET_RECORDS,
        viewerId: 'user-maya',
    },
    { activePresetId: 'preset-my-open', records: [PRESET_RECORDS[0]] },
);

check(
    51,
    'applyQuickFilterPreset',
    "Applying the same My Open Tasks preset as Leo narrows the active task list to only Leo's open task.",
    {
        schema: FILTER_SCHEMA,
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        presets: quickFilters,
        activePresetId: 'preset-my-open',
        records: PRESET_RECORDS,
        viewerId: 'user-leo',
    },
    { activePresetId: 'preset-my-open', records: [PRESET_RECORDS[2]] },
);

check(
    51,
    'applyQuickFilterPreset',
    'Clearing the active quick filter preset restores the original unarchived task list for both Maya and Leo.',
    {
        schema: FILTER_SCHEMA,
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        presets: quickFilters,
        activePresetId: null,
        records: PRESET_RECORDS,
        viewerId: 'user-maya',
    },
    { activePresetId: null, records: [PRESET_RECORDS[0], PRESET_RECORDS[1], PRESET_RECORDS[2]] },
);

// #52 – Per-view field visibility controls
check(
    52,
    'setViewVisibleFields',
    'Hiding the points field on the Sprint Board view removes points from the board configuration while leaving the Detailed Table view unchanged.',
    {
        views: [
            {
                id: 'view-board',
                name: 'Sprint Board',
                layout: 'board',
                visibleFields: ['title', 'status', 'owner', 'points'],
            },
            {
                id: 'view-table',
                name: 'Detailed Table',
                layout: 'table',
                visibleFields: ['title', 'status', 'owner', 'points', 'dueDate'],
            },
        ],
        viewId: 'view-board',
        visibleFields: ['title', 'status', 'owner'],
        availableFields: ['title', 'status', 'owner', 'points', 'dueDate'],
    },
    {
        ok: true,
        views: [
            {
                id: 'view-board',
                name: 'Sprint Board',
                layout: 'board',
                visibleFields: ['title', 'status', 'owner'],
            },
            {
                id: 'view-table',
                name: 'Detailed Table',
                layout: 'table',
                visibleFields: ['title', 'status', 'owner', 'points', 'dueDate'],
            },
        ],
    },
);

const columnLayouts = [
    { id: 'view-board', name: 'Sprint Board', layout: 'board', visibleFields: ['title', 'status', 'owner'] },
    {
        id: 'view-table',
        name: 'Detailed Table',
        layout: 'table',
        visibleFields: ['title', 'status', 'owner', 'points', 'dueDate'],
    },
];

check(
    52,
    'projectViewRecords',
    'Projecting tasks for the Sprint Board view after hiding points and due date returns only title, status and owner fields.',
    { views: columnLayouts, viewId: 'view-board', records: FIELD_VISIBILITY_RECORDS },
    [
        { id: 'rec-30', fields: { title: 'Fix billing webhook', status: 'In Progress', owner: 'Maya' } },
        { id: 'rec-31', fields: { title: 'Audit login tokens', status: 'Todo', owner: 'Leo' } },
    ],
);

check(
    52,
    'projectViewRecords',
    'Projecting the same stored tasks for the Detailed Table view still includes the original points and due date values.',
    { views: columnLayouts, viewId: 'view-table', records: FIELD_VISIBILITY_RECORDS },
    [
        {
            id: 'rec-30',
            fields: {
                title: 'Fix billing webhook',
                status: 'In Progress',
                owner: 'Maya',
                points: 5,
                dueDate: '2026-05-12',
            },
        },
        {
            id: 'rec-31',
            fields: {
                title: 'Audit login tokens',
                status: 'Todo',
                owner: 'Leo',
                points: 3,
                dueDate: '2026-05-08',
            },
        },
    ],
);

check(
    52,
    'setViewVisibleFields',
    'Attempting to enable an unknown budget field on the Sprint Board view returns an unknown field error.',
    {
        views: [
            {
                id: 'view-board',
                name: 'Sprint Board',
                layout: 'board',
                visibleFields: ['title', 'status', 'owner'],
            },
        ],
        viewId: 'view-board',
        visibleFields: ['title', 'budget'],
        availableFields: ['title', 'status', 'owner', 'points', 'dueDate'],
    },
    { ok: false, error: 'unknown_field' },
);

// #53 – Single-database record search
check(
    53,
    'searchDatabaseRecords',
    'Searching for aurora-canary in the Tasks database as Maya returns only matching Tasks records and excludes matching records in the Bugs database and standalone pages.',
    {
        databaseId: 'db-tasks',
        query: 'aurora-canary',
        viewerId: 'user-maya',
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        items: SEARCH_ITEMS,
    },
    { query: 'aurora-canary', records: [SEARCH_ITEMS[0], SEARCH_ITEMS[1]] },
);

check(
    53,
    'searchDatabaseRecords',
    'Searching for aurora-canary in the Tasks database as Leo excludes a restricted task visible only to Maya while returning the shared matching task.',
    {
        databaseId: 'db-tasks',
        query: 'aurora-canary',
        viewerId: 'user-leo',
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        items: SEARCH_ITEMS,
    },
    { query: 'aurora-canary', records: [SEARCH_ITEMS[0]] },
);

check(
    53,
    'searchDatabaseRecords',
    'Searching for AURORA-CANARY in uppercase in the Tasks database matches a lowercase aurora-canary phrase in a task body.',
    {
        databaseId: 'db-tasks',
        query: 'AURORA-CANARY',
        viewerId: 'user-maya',
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        items: SEARCH_ITEMS,
    },
    { query: 'AURORA-CANARY', records: [SEARCH_ITEMS[0], SEARCH_ITEMS[1]] },
);

check(
    53,
    'searchDatabaseRecords',
    'Clearing the search query with blank spaces in the Tasks database restores the previous active Tasks view without archived tasks or records from other databases.',
    {
        databaseId: 'db-tasks',
        query: '   ',
        viewerId: 'user-maya',
        baseFilters: [{ field: 'lifecycle', operator: 'isNot', value: 'Archived' }],
        items: SEARCH_ITEMS,
    },
    { query: '', records: [SEARCH_ITEMS[0], SEARCH_ITEMS[1], SEARCH_ITEMS[2]] },
);

// #54 – Cross-database relation fields
check(
    54,
    'linkRelatedRecords',
    'Linking the Website Relaunch project to two existing tasks in the Tasks database stores both task references on the project relation field.',
    {
        records: [
            { id: 'proj-1', databaseId: 'db-projects', fields: { title: 'Website Relaunch', taskIds: [] } },
            { id: 'task-101', databaseId: 'db-tasks', fields: { title: 'Build header nav' } },
            { id: 'task-102', databaseId: 'db-tasks', fields: { title: 'QA checkout flow' } },
        ],
        sourceRecordId: 'proj-1',
        relationField: 'taskIds',
        targetDatabaseId: 'db-tasks',
        targetRecordIds: ['task-101', 'task-102'],
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-101', 'task-102'] },
            },
            { id: 'task-101', databaseId: 'db-tasks', fields: { title: 'Build header nav' } },
            { id: 'task-102', databaseId: 'db-tasks', fields: { title: 'QA checkout flow' } },
        ],
    },
);

const relatedTasks = [
    {
        id: 'proj-1',
        databaseId: 'db-projects',
        fields: { title: 'Website Relaunch', taskIds: ['task-101', 'task-102'] },
    },
    { id: 'task-101', databaseId: 'db-tasks', fields: { title: 'Ship New Navigation' } },
    { id: 'task-102', databaseId: 'db-tasks', fields: { title: 'QA checkout flow' } },
];

check(
    54,
    'resolveRelatedRecords',
    'Resolving the Website Relaunch project relation after task 101 is renamed to Ship New Navigation still returns task 101 with its updated title alongside task 102.',
    { records: relatedTasks, sourceRecordId: 'proj-1', relationField: 'taskIds' },
    [
        { id: 'task-101', databaseId: 'db-tasks', title: 'Ship New Navigation' },
        { id: 'task-102', databaseId: 'db-tasks', title: 'QA checkout flow' },
    ],
);

check(
    54,
    'unlinkRelatedRecords',
    'Removing task 101 from the Website Relaunch project relation leaves only task 102 linked while keeping the project and both task records intact.',
    {
        records: relatedTasks,
        sourceRecordId: 'proj-1',
        relationField: 'taskIds',
        targetRecordIds: ['task-101'],
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-102'] },
            },
            { id: 'task-101', databaseId: 'db-tasks', fields: { title: 'Ship New Navigation' } },
            { id: 'task-102', databaseId: 'db-tasks', fields: { title: 'QA checkout flow' } },
        ],
    },
);

check(
    54,
    'linkRelatedRecords',
    'Linking a record from the Notes database into a project relation targeting the Tasks database returns an invalid target record error.',
    {
        records: [
            { id: 'proj-1', databaseId: 'db-projects', fields: { title: 'Website Relaunch', taskIds: [] } },
            { id: 'note-301', databaseId: 'db-notes', fields: { title: 'Design kickoff notes' } },
        ],
        sourceRecordId: 'proj-1',
        relationField: 'taskIds',
        targetDatabaseId: 'db-tasks',
        targetRecordIds: ['note-301'],
    },
    { ok: false, error: 'invalid_target_record' },
);

// #55 – Reciprocal links between related records
check(
    55,
    'syncReciprocalRelation',
    'Linking task 101 to the Website Relaunch project automatically adds task 101 to the project side of the relation.',
    {
        records: [
            { id: 'proj-1', databaseId: 'db-projects', fields: { title: 'Website Relaunch', taskIds: [] } },
            { id: 'task-101', databaseId: 'db-tasks', fields: { title: 'Build header nav', projectIds: [] } },
        ],
        relation: {
            sourceDatabaseId: 'db-tasks',
            sourceField: 'projectIds',
            targetDatabaseId: 'db-projects',
            targetField: 'taskIds',
        },
        recordId: 'task-101',
        field: 'projectIds',
        nextLinkedIds: ['proj-1'],
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-101'] },
            },
            {
                id: 'task-101',
                databaseId: 'db-tasks',
                fields: { title: 'Build header nav', projectIds: ['proj-1'] },
            },
        ],
    },
);

check(
    55,
    'syncReciprocalRelation',
    'Reassigning task 101 from Website Relaunch to Billing Revamp removes the stale link from Website Relaunch while adding task 101 to Billing Revamp.',
    {
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-101', 'task-102'] },
            },
            { id: 'proj-2', databaseId: 'db-projects', fields: { title: 'Billing Revamp', taskIds: [] } },
            {
                id: 'task-101',
                databaseId: 'db-tasks',
                fields: { title: 'Build header nav', projectIds: ['proj-1'] },
            },
            {
                id: 'task-102',
                databaseId: 'db-tasks',
                fields: { title: 'QA checkout flow', projectIds: ['proj-1'] },
            },
        ],
        relation: {
            sourceDatabaseId: 'db-tasks',
            sourceField: 'projectIds',
            targetDatabaseId: 'db-projects',
            targetField: 'taskIds',
        },
        recordId: 'task-101',
        field: 'projectIds',
        nextLinkedIds: ['proj-2'],
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-102'] },
            },
            {
                id: 'proj-2',
                databaseId: 'db-projects',
                fields: { title: 'Billing Revamp', taskIds: ['task-101'] },
            },
            {
                id: 'task-101',
                databaseId: 'db-tasks',
                fields: { title: 'Build header nav', projectIds: ['proj-2'] },
            },
            {
                id: 'task-102',
                databaseId: 'db-tasks',
                fields: { title: 'QA checkout flow', projectIds: ['proj-1'] },
            },
        ],
    },
);

check(
    55,
    'syncReciprocalRelation',
    'Removing task 101 from the Website Relaunch project side automatically removes Website Relaunch from task 101 while keeping task 102 linked.',
    {
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-101', 'task-102'] },
            },
            {
                id: 'task-101',
                databaseId: 'db-tasks',
                fields: { title: 'Build header nav', projectIds: ['proj-1'] },
            },
            {
                id: 'task-102',
                databaseId: 'db-tasks',
                fields: { title: 'QA checkout flow', projectIds: ['proj-1'] },
            },
        ],
        relation: {
            sourceDatabaseId: 'db-tasks',
            sourceField: 'projectIds',
            targetDatabaseId: 'db-projects',
            targetField: 'taskIds',
        },
        recordId: 'proj-1',
        field: 'taskIds',
        nextLinkedIds: ['task-102'],
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-102'] },
            },
            { id: 'task-101', databaseId: 'db-tasks', fields: { title: 'Build header nav', projectIds: [] } },
            {
                id: 'task-102',
                databaseId: 'db-tasks',
                fields: { title: 'QA checkout flow', projectIds: ['proj-1'] },
            },
        ],
    },
);

check(
    55,
    'syncReciprocalRelation',
    'Linking task 101 to Website Relaunch twice when the project already lists task 101 keeps a single deduplicated link on both records.',
    {
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-101'] },
            },
            {
                id: 'task-101',
                databaseId: 'db-tasks',
                fields: { title: 'Build header nav', projectIds: ['proj-1'] },
            },
        ],
        relation: {
            sourceDatabaseId: 'db-tasks',
            sourceField: 'projectIds',
            targetDatabaseId: 'db-projects',
            targetField: 'taskIds',
        },
        recordId: 'task-101',
        field: 'projectIds',
        nextLinkedIds: ['proj-1', 'proj-1'],
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-1',
                databaseId: 'db-projects',
                fields: { title: 'Website Relaunch', taskIds: ['task-101'] },
            },
            {
                id: 'task-101',
                databaseId: 'db-tasks',
                fields: { title: 'Build header nav', projectIds: ['proj-1'] },
            },
        ],
    },
);

// #56 – Reusable database entry templates with field defaults
check(
    56,
    'saveEntryTemplate',
    'Saving a Bug Report template for the Issues database stores its default fields and reproduction checklist alongside the existing Feature Request template.',
    {
        templates: [
            {
                id: 'tpl-feature',
                databaseId: 'db-issues',
                name: 'Feature Request',
                defaultFields: { status: 'Proposed', priority: 'Normal', tags: ['roadmap'] },
                body: [{ type: 'heading', text: 'Problem Statement' }],
            },
        ],
        template: {
            id: 'tpl-bug',
            databaseId: 'db-issues',
            name: 'Bug Report',
            defaultFields: { status: 'Open', severity: 'Medium', tags: ['triage'] },
            body: [
                { type: 'heading', text: 'Steps to Reproduce' },
                { type: 'checklist', text: 'Attach failing request trace', checked: false },
            ],
        },
    },
    {
        ok: true,
        templates: [
            {
                id: 'tpl-feature',
                databaseId: 'db-issues',
                name: 'Feature Request',
                defaultFields: { status: 'Proposed', priority: 'Normal', tags: ['roadmap'] },
                body: [{ type: 'heading', text: 'Problem Statement' }],
            },
            {
                id: 'tpl-bug',
                databaseId: 'db-issues',
                name: 'Bug Report',
                defaultFields: { status: 'Open', severity: 'Medium', tags: ['triage'] },
                body: [
                    { type: 'heading', text: 'Steps to Reproduce' },
                    { type: 'checklist', text: 'Attach failing request trace', checked: false },
                ],
            },
        ],
    },
);

check(
    56,
    'createRecordFromTemplate',
    'Creating an issue from the Bug Report template with a custom title applies the default Open status, Medium severity, triage tag and structured reproduction body.',
    {
        databaseId: 'db-issues',
        templates: [
            {
                id: 'tpl-bug',
                databaseId: 'db-issues',
                name: 'Bug Report',
                defaultFields: { status: 'Open', severity: 'Medium', tags: ['triage'] },
                body: [
                    { type: 'heading', text: 'Steps to Reproduce' },
                    { type: 'checklist', text: 'Attach failing request trace', checked: false },
                ],
            },
        ],
        templateId: 'tpl-bug',
        recordId: 'issue-201',
        overrides: { title: 'Checkout spinner hangs' },
    },
    {
        ok: true,
        record: {
            id: 'issue-201',
            databaseId: 'db-issues',
            templateId: 'tpl-bug',
            fields: { title: 'Checkout spinner hangs', status: 'Open', severity: 'Medium', tags: ['triage'] },
            body: [
                { type: 'heading', text: 'Steps to Reproduce' },
                { type: 'checklist', text: 'Attach failing request trace', checked: false },
            ],
        },
    },
);

check(
    56,
    'updateDatabaseRecord',
    'Editing the severity, tags and body on the first bug entry leaves a second bug entry created from the same Bug Report template unchanged.',
    {
        records: [
            {
                id: 'issue-201',
                databaseId: 'db-issues',
                templateId: 'tpl-bug',
                fields: {
                    title: 'Checkout spinner hangs',
                    status: 'Open',
                    severity: 'Medium',
                    tags: ['triage'],
                },
                body: [
                    { type: 'heading', text: 'Steps to Reproduce' },
                    { type: 'checklist', text: 'Attach failing request trace', checked: false },
                ],
            },
            {
                id: 'issue-202',
                databaseId: 'db-issues',
                templateId: 'tpl-bug',
                fields: {
                    title: 'Invoice PDF clips footer',
                    status: 'Open',
                    severity: 'Medium',
                    tags: ['triage'],
                },
                body: [
                    { type: 'heading', text: 'Steps to Reproduce' },
                    { type: 'checklist', text: 'Attach failing request trace', checked: false },
                ],
            },
        ],
        recordId: 'issue-201',
        fieldPatch: { severity: 'Critical', tags: ['triage', 'payments'] },
        body: [
            { type: 'heading', text: 'Steps to Reproduce' },
            { type: 'checklist', text: 'Attach failing request trace', checked: true },
        ],
    },
    {
        ok: true,
        records: [
            {
                id: 'issue-201',
                databaseId: 'db-issues',
                templateId: 'tpl-bug',
                fields: {
                    title: 'Checkout spinner hangs',
                    status: 'Open',
                    severity: 'Critical',
                    tags: ['triage', 'payments'],
                },
                body: [
                    { type: 'heading', text: 'Steps to Reproduce' },
                    { type: 'checklist', text: 'Attach failing request trace', checked: true },
                ],
            },
            {
                id: 'issue-202',
                databaseId: 'db-issues',
                templateId: 'tpl-bug',
                fields: {
                    title: 'Invoice PDF clips footer',
                    status: 'Open',
                    severity: 'Medium',
                    tags: ['triage'],
                },
                body: [
                    { type: 'heading', text: 'Steps to Reproduce' },
                    { type: 'checklist', text: 'Attach failing request trace', checked: false },
                ],
            },
        ],
    },
);

check(
    56,
    'createRecordFromTemplate',
    'Creating a record in the Projects database using the Issues database Bug Report template returns a template database mismatch error.',
    {
        databaseId: 'db-projects',
        templates: [
            {
                id: 'tpl-bug',
                databaseId: 'db-issues',
                name: 'Bug Report',
                defaultFields: { status: 'Open', severity: 'Medium', tags: ['triage'] },
                body: [{ type: 'heading', text: 'Steps to Reproduce' }],
            },
        ],
        templateId: 'tpl-bug',
        recordId: 'proj-99',
        overrides: { title: 'Wrong database target' },
    },
    { ok: false, error: 'template_not_in_database' },
);

// #57 – Template picker for creating a record page
check(
    57,
    'listRowTemplateOptions',
    'Listing row template options for the Projects database shows Blank page first followed by Launch Brief and Sprint Retro while excluding the Issues database Bug Report template.',
    {
        databaseId: 'db-projects',
        templates: [
            {
                id: 'tpl-launch',
                databaseId: 'db-projects',
                name: 'Launch Brief',
                defaultFields: { phase: 'Planning' },
                body: [{ type: 'checklist', text: 'Confirm rollback plan', checked: false }],
            },
            {
                id: 'tpl-bug',
                databaseId: 'db-issues',
                name: 'Bug Report',
                defaultFields: { status: 'Open' },
                body: [{ type: 'heading', text: 'Steps to Reproduce' }],
            },
            {
                id: 'tpl-retro',
                databaseId: 'db-projects',
                name: 'Sprint Retro',
                defaultFields: { phase: 'Review' },
                body: [{ type: 'heading', text: 'What Went Well' }],
            },
        ],
    },
    [
        { id: null, name: 'Blank page', isBlank: true },
        { id: 'tpl-launch', name: 'Launch Brief', isBlank: false },
        { id: 'tpl-retro', name: 'Sprint Retro', isBlank: false },
    ],
);

const rowTemplates = [
    {
        id: 'tpl-launch',
        databaseId: 'db-projects',
        name: 'Launch Brief',
        defaultFields: { phase: 'Planning' },
        body: [
            { type: 'heading', text: 'Launch Checklist' },
            { type: 'checklist', text: 'Confirm rollback plan', checked: false },
        ],
    },
];

check(
    57,
    'addDatabaseRow',
    'Adding the Q3 Mobile Launch row with the Launch Brief template populates its default Planning phase and launch checklist page body.',
    {
        databaseId: 'db-projects',
        records: [],
        templates: rowTemplates,
        templateId: 'tpl-launch',
        newRecordId: 'proj-501',
        title: 'Q3 Mobile Launch',
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-501',
                databaseId: 'db-projects',
                templateId: 'tpl-launch',
                fields: { title: 'Q3 Mobile Launch', phase: 'Planning' },
                body: [
                    { type: 'heading', text: 'Launch Checklist' },
                    { type: 'checklist', text: 'Confirm rollback plan', checked: false },
                ],
            },
        ],
    },
);

const launchRecords = [
    {
        id: 'proj-501',
        databaseId: 'db-projects',
        templateId: 'tpl-launch',
        fields: { title: 'Q3 Mobile Launch', phase: 'Planning' },
        body: [
            { type: 'heading', text: 'Launch Checklist' },
            { type: 'checklist', text: 'Confirm rollback plan', checked: false },
        ],
    },
];

check(
    57,
    'addDatabaseRow',
    'Adding the Q3 Retrospective row with the Sprint Retro template appends its retrospective page body while leaving the Q3 Mobile Launch row unchanged.',
    {
        databaseId: 'db-projects',
        records: launchRecords,
        templates: [
            {
                id: 'tpl-launch',
                databaseId: 'db-projects',
                name: 'Launch Brief',
                defaultFields: { phase: 'Planning' },
                body: [
                    { type: 'heading', text: 'Launch Checklist' },
                    { type: 'checklist', text: 'Confirm rollback plan', checked: false },
                ],
            },
            {
                id: 'tpl-retro',
                databaseId: 'db-projects',
                name: 'Sprint Retro',
                defaultFields: { phase: 'Review' },
                body: [{ type: 'heading', text: 'What Went Well' }],
            },
        ],
        templateId: 'tpl-retro',
        newRecordId: 'proj-502',
        title: 'Q3 Retrospective',
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-501',
                databaseId: 'db-projects',
                templateId: 'tpl-launch',
                fields: { title: 'Q3 Mobile Launch', phase: 'Planning' },
                body: [
                    { type: 'heading', text: 'Launch Checklist' },
                    { type: 'checklist', text: 'Confirm rollback plan', checked: false },
                ],
            },
            {
                id: 'proj-502',
                databaseId: 'db-projects',
                templateId: 'tpl-retro',
                fields: { title: 'Q3 Retrospective', phase: 'Review' },
                body: [{ type: 'heading', text: 'What Went Well' }],
            },
        ],
    },
);

check(
    57,
    'addDatabaseRow',
    'Adding the Quick Note row with Blank page selected creates a row with an empty page body while leaving existing template rows unchanged.',
    {
        databaseId: 'db-projects',
        records: launchRecords,
        templates: rowTemplates,
        templateId: null,
        newRecordId: 'proj-503',
        title: 'Quick Note',
    },
    {
        ok: true,
        records: [
            {
                id: 'proj-501',
                databaseId: 'db-projects',
                templateId: 'tpl-launch',
                fields: { title: 'Q3 Mobile Launch', phase: 'Planning' },
                body: [
                    { type: 'heading', text: 'Launch Checklist' },
                    { type: 'checklist', text: 'Confirm rollback plan', checked: false },
                ],
            },
            {
                id: 'proj-503',
                databaseId: 'db-projects',
                templateId: null,
                fields: { title: 'Quick Note' },
                body: [],
            },
        ],
    },
);

// #58 – Paginated loading for large database views
check(
    58,
    'loadDatabaseViewPage',
    'Opening the 60-record imported tracker with no explicit page size loads the first 25 records in ascending priority order and reports a total count of 60 with more pages available.',
    {
        records: LARGE_TRACKER_RECORDS,
        sort: { field: 'priority', direction: 'asc' },
        filters: [],
        offset: 0,
        pageSize: null,
    },
    {
        records: LARGE_TRACKER_RECORDS.slice(0, 25),
        totalCount: 60,
        loadedCount: 25,
        offset: 0,
        pageSize: 25,
        nextOffset: 25,
        hasMore: true,
    },
);

check(
    58,
    'loadDatabaseViewPage',
    'Loading the second page of 25 records starting at offset 25 returns imported tasks 26 through 50 without skipping or repeating any records.',
    {
        records: LARGE_TRACKER_RECORDS,
        sort: { field: 'priority', direction: 'asc' },
        filters: [],
        offset: 25,
        pageSize: 25,
    },
    {
        records: LARGE_TRACKER_RECORDS.slice(25, 50),
        totalCount: 60,
        loadedCount: 25,
        offset: 25,
        pageSize: 25,
        nextOffset: 50,
        hasMore: true,
    },
);

check(
    58,
    'loadDatabaseViewPage',
    'Loading the final page starting at offset 50 with page size 25 returns the remaining 10 records and marks no further pages available.',
    {
        records: LARGE_TRACKER_RECORDS,
        sort: { field: 'priority', direction: 'asc' },
        filters: [],
        offset: 50,
        pageSize: 25,
    },
    {
        records: LARGE_TRACKER_RECORDS.slice(50, 60),
        totalCount: 60,
        loadedCount: 10,
        offset: 50,
        pageSize: 25,
        nextOffset: null,
        hasMore: false,
    },
);

check(
    58,
    'loadDatabaseViewPage',
    'Filtering the 60-record tracker to Blocked status and sorting by descending priority returns imported tasks 60, 57 and 54 on the first page of size 3 with a filtered total of 20.',
    {
        records: LARGE_TRACKER_RECORDS,
        sort: { field: 'priority', direction: 'desc' },
        filters: [{ field: 'status', operator: 'is', value: 'Blocked' }],
        offset: 0,
        pageSize: 3,
    },
    {
        records: [LARGE_TRACKER_RECORDS[59], LARGE_TRACKER_RECORDS[56], LARGE_TRACKER_RECORDS[53]],
        totalCount: 20,
        loadedCount: 3,
        offset: 0,
        pageSize: 3,
        nextOffset: 3,
        hasMore: true,
    },
);
