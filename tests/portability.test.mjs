import { casesFor } from './support/unit.mjs';

const check = casesFor('portability');

// #70 – Notion ZIP importer
check(
    70,
    'importNotionZip',
    'The Launch ZIP restores the nested brief, rewrites links and imports both task rows, the hero image and press kit without warnings.',
    {
        archiveName: 'Launch-Export.zip',
        entries: [
            {
                path: 'Launch a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4.md',
                type: 'markdown',
                content:
                    '# Launch\n\nSee [Launch Brief](Launch%20a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Launch%20Brief%2011112222333344445555666677778888.md).',
            },
            {
                path: 'Launch a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Launch Brief 11112222333344445555666677778888.md',
                type: 'markdown',
                content:
                    '# Launch Brief\n\nBack to [Launch](../Launch%20a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4.md).\n\n![Hero](Launch%20Brief%2011112222333344445555666677778888/hero.png)\n\n[Press Kit](Launch%20Brief%2011112222333344445555666677778888/press-kit.pdf)',
            },
            {
                path: 'Launch a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Tasks 9999aaaabbbbccccddddeeeeffff0000.csv',
                type: 'csv',
                content: 'Task,Owner,Status\nDraft FAQ,Maya,Done\nPublish post,Liam,In progress',
            },
            {
                path: 'Launch a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Launch Brief 11112222333344445555666677778888/hero.png',
                type: 'asset',
                mimeType: 'image/png',
                sizeBytes: 42000,
            },
            {
                path: 'Launch a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Launch Brief 11112222333344445555666677778888/press-kit.pdf',
                type: 'asset',
                mimeType: 'application/pdf',
                sizeBytes: 128000,
            },
        ],
    },
    {
        pages: [
            {
                slug: 'launch',
                title: 'Launch',
                parentSlug: null,
                content: '# Launch\n\nSee [Launch Brief](/pages/launch/launch-brief).',
            },
            {
                slug: 'launch/launch-brief',
                title: 'Launch Brief',
                parentSlug: 'launch',
                content:
                    '# Launch Brief\n\nBack to [Launch](/pages/launch).\n\n![Hero](/assets/launch/launch-brief/hero.png)\n\n[Press Kit](/assets/launch/launch-brief/press-kit.pdf)',
            },
        ],
        databases: [
            {
                slug: 'launch/tasks',
                title: 'Tasks',
                parentSlug: 'launch',
                columns: ['Task', 'Owner', 'Status'],
                records: [
                    { Task: 'Draft FAQ', Owner: 'Maya', Status: 'Done' },
                    { Task: 'Publish post', Owner: 'Liam', Status: 'In progress' },
                ],
            },
        ],
        assets: [
            {
                path: '/assets/launch/launch-brief/hero.png',
                fileName: 'hero.png',
                mimeType: 'image/png',
                sizeBytes: 42000,
                ownerSlug: 'launch/launch-brief',
            },
            {
                path: '/assets/launch/launch-brief/press-kit.pdf',
                fileName: 'press-kit.pdf',
                mimeType: 'application/pdf',
                sizeBytes: 128000,
                ownerSlug: 'launch/launch-brief',
            },
        ],
        warnings: [],
    },
);

check(
    70,
    'importNotionZip',
    'Importing the Design ZIP keeps Review and identifies the missing Budget page, missing deck and unsupported Sketch file by path.',
    {
        archiveName: 'Design-Export.zip',
        entries: [
            { path: 'Design a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4.md', type: 'markdown', content: '# Design' },
            {
                path: 'Design a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Review 22223333444455556666777788889999.md',
                type: 'markdown',
                content:
                    '# Review\n\nCheck [Budget](Budget%203333444455556666777788889999aaaa.md) and [Deck](Review%2022223333444455556666777788889999/deck.pdf).',
            },
            {
                path: 'Design a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/wireframe.sketch',
                type: 'asset',
                mimeType: 'application/octet-stream',
                sizeBytes: 95000,
            },
        ],
    },
    {
        pages: [
            { slug: 'design', title: 'Design', parentSlug: null, content: '# Design' },
            {
                slug: 'design/review',
                title: 'Review',
                parentSlug: 'design',
                content:
                    '# Review\n\nCheck [Budget](Budget%203333444455556666777788889999aaaa.md) and [Deck](Review%2022223333444455556666777788889999/deck.pdf).',
            },
        ],
        databases: [],
        assets: [],
        warnings: [
            {
                code: 'unresolved_link',
                sourcePath:
                    'Design a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Review 22223333444455556666777788889999.md',
                reference: 'Budget%203333444455556666777788889999aaaa.md',
                reason: 'Target page not found in archive',
            },
            {
                code: 'unresolved_asset',
                sourcePath:
                    'Design a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/Review 22223333444455556666777788889999.md',
                reference: 'Review%2022223333444455556666777788889999/deck.pdf',
                reason: 'Referenced attachment not found in archive',
            },
            {
                code: 'unsupported_file',
                sourcePath: 'Design a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4/wireframe.sketch',
                reference: null,
                reason: 'Unsupported file type .sketch',
            },
        ],
    },
);

check(
    70,
    'importNotionZip',
    'Importing sibling Notes pages with distinct IDs creates unique paths and resolves each local reference without changing external links.',
    {
        archiveName: 'Notes-Export.zip',
        entries: [
            {
                path: 'Notes 11111111111111111111111111111111.md',
                type: 'markdown',
                content: '# Notes\n\nAlpha notes.',
            },
            {
                path: 'Notes 22222222222222222222222222222222.md',
                type: 'markdown',
                content: '# Notes\n\nBeta notes.',
            },
            {
                path: 'Index 33333333333333333333333333333333.md',
                type: 'markdown',
                content:
                    '# Index\n\n- [Alpha](Notes%2011111111111111111111111111111111.md)\n- [Beta](Notes%2022222222222222222222222222222222.md)\n- [Docs](https://wordpress.org/documentation/)',
            },
        ],
    },
    {
        pages: [
            { slug: 'notes', title: 'Notes', parentSlug: null, content: '# Notes\n\nAlpha notes.' },
            { slug: 'notes-2', title: 'Notes', parentSlug: null, content: '# Notes\n\nBeta notes.' },
            {
                slug: 'index',
                title: 'Index',
                parentSlug: null,
                content:
                    '# Index\n\n- [Alpha](/pages/notes)\n- [Beta](/pages/notes-2)\n- [Docs](https://wordpress.org/documentation/)',
            },
        ],
        databases: [],
        assets: [],
        warnings: [],
    },
);

// #71 – Markdown and plain-text file import
check(
    71,
    'importDocumentFile',
    'Importing the Launch Plan Markdown file preserves its title, heading, emphasis, links and both list types as editable blocks.',
    {
        fileName: 'launch-plan.md',
        mimeType: 'text/markdown',
        content:
            '# Launch Plan\n\nShip **v2.0** with *fast* search and read [the roadmap](https://example.com/roadmap).\n\n- Audit backups\n- Verify links\n\n## Next Steps\n\n1. Tag release\n2. Notify team\n',
    },
    {
        title: 'Launch Plan',
        format: 'markdown',
        editable: true,
        blocks: [
            {
                type: 'paragraph',
                runs: [
                    { text: 'Ship ' },
                    { text: 'v2.0', bold: true },
                    { text: ' with ' },
                    { text: 'fast', italic: true },
                    { text: ' search and read ' },
                    { text: 'the roadmap', href: 'https://example.com/roadmap' },
                    { text: '.' },
                ],
            },
            {
                type: 'list',
                ordered: false,
                items: [[{ text: 'Audit backups' }], [{ text: 'Verify links' }]],
            },
            { type: 'heading', level: 2, text: 'Next Steps' },
            { type: 'list', ordered: true, items: [[{ text: 'Tag release' }], [{ text: 'Notify team' }]] },
        ],
        error: null,
    },
);

check(
    71,
    'importDocumentFile',
    'Importing field notes as plain text splits paragraphs at blank lines and preserves Markdown punctuation literally.',
    {
        fileName: 'field-notes.txt',
        mimeType: 'text/plain',
        content: '# Not a heading *keep* [brackets](literal)\r\n\r\nR&D <draft> "quoted" — 100% ready.\r\n',
    },
    {
        title: 'field-notes',
        format: 'plain_text',
        editable: true,
        blocks: [
            { type: 'paragraph', runs: [{ text: '# Not a heading *keep* [brackets](literal)' }] },
            { type: 'paragraph', runs: [{ text: 'R&D <draft> "quoted" — 100% ready.' }] },
        ],
        error: null,
    },
);

check(
    71,
    'importDocumentFile',
    'Importing an unsupported handbook PDF file is rejected with a clear error and creates no editable blocks.',
    { fileName: 'handbook.pdf', mimeType: 'application/pdf', content: '%PDF-1.7' },
    { title: null, format: null, editable: false, blocks: [], error: 'Unsupported file format .pdf' },
);

// #72 – CSV import with column mapping and typed fields
check(
    72,
    'importCsvDatabase',
    'Importing the Sprint Tracker CSV with text, number, date, and boolean column mappings creates the typed schema and converts both rows into typed records with no errors.',
    {
        name: 'Sprint Tracker',
        csv: 'Title,Points,Due Date,Done\nAudit exports,3,2026-05-01,true\nShip importer,8,2026-05-12,false\n',
        columnTypes: { Title: 'text', Points: 'number', 'Due Date': 'date', Done: 'boolean' },
    },
    {
        name: 'Sprint Tracker',
        schema: [
            { name: 'Title', type: 'text' },
            { name: 'Points', type: 'number' },
            { name: 'Due Date', type: 'date' },
            { name: 'Done', type: 'boolean' },
        ],
        records: [
            { row: 2, values: { Title: 'Audit exports', Points: 3, 'Due Date': '2026-05-01', Done: true } },
            { row: 3, values: { Title: 'Ship importer', Points: 8, 'Due Date': '2026-05-12', Done: false } },
        ],
        errors: [],
    },
);

check(
    72,
    'importCsvDatabase',
    'Importing a Venues CSV with quoted commas, an embedded line break, escaped quotation marks, and empty cells keeps every record intact and preserves missing values.',
    {
        name: 'Venues',
        csv: 'Site,Capacity,Notes\n"Redwood, North",120,"Line one\nLine ""two"""\n"Cedar Hall",,\n',
        columnTypes: { Site: 'text', Capacity: 'number', Notes: 'text' },
    },
    {
        name: 'Venues',
        schema: [
            { name: 'Site', type: 'text' },
            { name: 'Capacity', type: 'number' },
            { name: 'Notes', type: 'text' },
        ],
        records: [
            { row: 2, values: { Site: 'Redwood, North', Capacity: 120, Notes: 'Line one\nLine "two"' } },
            { row: 3, values: { Site: 'Cedar Hall', Capacity: null, Notes: null } },
        ],
        errors: [],
    },
);

check(
    72,
    'importCsvDatabase',
    'Invalid points and an impossible date on row three produce two cell errors while valid Sprint Tracker rows import.',
    {
        name: 'Sprint Tracker',
        csv: 'Title,Points,Due Date,Done\nAudit exports,3,2026-05-01,true\nDraft guide,TBD,2026-02-30,false\nShip beta,5,2026-05-15,false\n',
        columnTypes: { Title: 'text', Points: 'number', 'Due Date': 'date', Done: 'boolean' },
    },
    {
        name: 'Sprint Tracker',
        schema: [
            { name: 'Title', type: 'text' },
            { name: 'Points', type: 'number' },
            { name: 'Due Date', type: 'date' },
            { name: 'Done', type: 'boolean' },
        ],
        records: [
            { row: 2, values: { Title: 'Audit exports', Points: 3, 'Due Date': '2026-05-01', Done: true } },
            { row: 4, values: { Title: 'Ship beta', Points: 5, 'Due Date': '2026-05-15', Done: false } },
        ],
        errors: [
            { row: 3, column: 'Points', expectedType: 'number', value: 'TBD' },
            { row: 3, column: 'Due Date', expectedType: 'date', value: '2026-02-30' },
        ],
    },
);

// #73 – Markdown and HTML downloads for individual pages
check(
    73,
    'exportPage',
    'The Markdown download for Launch Brief preserves headings, links, lists and the press kit and omits private comments and unrelated pages.',
    {
        pages: [
            {
                id: 'page-10',
                slug: 'launch-brief',
                title: 'Launch Brief',
                blocks: [
                    { type: 'heading', level: 2, text: 'Goals' },
                    {
                        type: 'paragraph',
                        runs: [
                            { text: 'Review ' },
                            { text: 'pricing', href: 'https://example.com/pricing' },
                            { text: ' before Friday.' },
                        ],
                    },
                    {
                        type: 'list',
                        ordered: false,
                        items: [[{ text: 'Check assets' }], [{ text: 'Confirm dates' }]],
                    },
                    { type: 'attachment', label: 'Press Kit', href: '/assets/launch/press-kit.pdf' },
                ],
                privateComments: [
                    { id: 'comment-1', author: 'Maya', body: 'Do not share the draft budget externally.' },
                ],
            },
            {
                id: 'page-11',
                slug: 'internal-notes',
                title: 'Internal Notes',
                blocks: [{ type: 'paragraph', runs: [{ text: 'Unrelated draft.' }] }],
                privateComments: [],
            },
        ],
        pageId: 'page-10',
        format: 'markdown',
    },
    {
        fileName: 'launch-brief.md',
        mimeType: 'text/markdown; charset=utf-8',
        content:
            '# Launch Brief\n\n## Goals\n\nReview [pricing](https://example.com/pricing) before Friday.\n\n- Check assets\n- Confirm dates\n\n[Press Kit](/assets/launch/press-kit.pdf)\n',
        error: null,
    },
);

check(
    73,
    'exportPage',
    'The Q&A Draft HTML file escapes special characters, preserves links, lists and attachments and excludes private discussions.',
    {
        pages: [
            {
                id: 'page-12',
                slug: 'qa-draft',
                title: 'Q&A <Draft>',
                blocks: [
                    { type: 'heading', level: 2, text: 'Checklist' },
                    {
                        type: 'paragraph',
                        runs: [
                            { text: 'Use 2 < 3 & "verified" links like ' },
                            { text: 'Guide', href: 'https://example.com/guide' },
                            { text: '.' },
                        ],
                    },
                    {
                        type: 'list',
                        ordered: true,
                        items: [[{ text: 'Open file' }], [{ text: 'Check links' }]],
                    },
                    { type: 'attachment', label: 'Spec & Notes', href: '/assets/spec.pdf' },
                ],
                privateComments: [{ id: 'comment-2', author: 'Liam', body: 'Keep budget secret.' }],
            },
            {
                id: 'page-13',
                slug: 'team-roster',
                title: 'Team Roster',
                blocks: [{ type: 'paragraph', runs: [{ text: 'Directory list.' }] }],
                privateComments: [],
            },
        ],
        pageId: 'page-12',
        format: 'html',
    },
    {
        fileName: 'qa-draft.html',
        mimeType: 'text/html; charset=utf-8',
        content:
            '<!DOCTYPE html>\n<html lang="en">\n<head><meta charset="utf-8"><title>Q&amp;A &lt;Draft&gt;</title></head>\n<body>\n<h1>Q&amp;A &lt;Draft&gt;</h1>\n<h2>Checklist</h2>\n<p>Use 2 &lt; 3 &amp; &quot;verified&quot; links like <a href="https://example.com/guide">Guide</a>.</p>\n<ol><li>Open file</li><li>Check links</li></ol>\n<p><a href="/assets/spec.pdf">Spec &amp; Notes</a></p>\n</body>\n</html>\n',
        error: null,
    },
);

check(
    73,
    'exportPage',
    'Requesting a PDF download for Launch Brief returns an unsupported format error and produces no file content.',
    {
        pages: [
            {
                id: 'page-10',
                slug: 'launch-brief',
                title: 'Launch Brief',
                blocks: [{ type: 'paragraph', runs: [{ text: 'Ready for launch.' }] }],
                privateComments: [],
            },
        ],
        pageId: 'page-10',
        format: 'pdf',
    },
    { fileName: null, mimeType: null, content: null, error: 'Unsupported export format pdf' },
);

// #74 – CSV export for a database or filtered view
const customerIssues = {
    name: 'Customer Issues',
    columns: ['Title', 'Owner', 'Status', 'Notes'],
    records: [
        {
            id: 'rec-1',
            allowedRoles: ['editor', 'viewer'],
            values: { Title: 'Fix login', Owner: 'Maya', Status: 'Open', Notes: 'Affects Safari' },
        },
        {
            id: 'rec-2',
            allowedRoles: ['admin'],
            values: { Title: 'Rotate keys', Owner: 'Priya', Status: 'Open', Notes: 'Confidential' },
        },
        {
            id: 'rec-3',
            allowedRoles: ['editor', 'viewer'],
            values: { Title: 'Update copy', Owner: 'Liam', Status: 'Done', Notes: null },
        },
    ],
};

check(
    74,
    'exportDatabaseCsv',
    'Exporting the full Customer Issues database for viewer Nadia outputs all columns and both accessible records while omitting the admin-only Rotate keys record.',
    { database: customerIssues, viewer: { id: 'user-2', name: 'Nadia', role: 'viewer' }, view: null },
    {
        fileName: 'customer-issues.csv',
        mimeType: 'text/csv; charset=utf-8',
        rowCount: 2,
        csv: 'Title,Owner,Status,Notes\r\nFix login,Maya,Open,Affects Safari\r\nUpdate copy,Liam,Done,\r\n',
    },
);

check(
    74,
    'exportDatabaseCsv',
    'Exporting the Open Issues filtered view for viewer Nadia limits the CSV to the selected columns and only the open record she can access.',
    {
        database: customerIssues,
        viewer: { id: 'user-2', name: 'Nadia', role: 'viewer' },
        view: {
            name: 'Open Issues',
            columns: ['Title', 'Owner', 'Status'],
            filters: [{ column: 'Status', operator: 'equals', value: 'Open' }],
        },
    },
    {
        fileName: 'customer-issues-open-issues.csv',
        mimeType: 'text/csv; charset=utf-8',
        rowCount: 1,
        csv: 'Title,Owner,Status\r\nFix login,Maya,Open\r\n',
    },
);

check(
    74,
    'exportDatabaseCsv',
    'Contacts CSV preserves quoted commas, embedded newlines, quotes, accented characters, Japanese text and an empty cell.',
    {
        database: {
            name: 'Contacts',
            columns: ['Name', 'City', 'Notes'],
            records: [
                {
                    id: 'rec-10',
                    allowedRoles: ['editor', 'viewer'],
                    values: { Name: 'Renée', City: 'Zürich, CH', Notes: 'Said "hello"\nFollow up' },
                },
                {
                    id: 'rec-11',
                    allowedRoles: ['editor', 'viewer'],
                    values: { Name: 'Kenji', City: '東京', Notes: null },
                },
            ],
        },
        viewer: { id: 'user-1', name: 'Maya', role: 'editor' },
        view: null,
    },
    {
        fileName: 'contacts.csv',
        mimeType: 'text/csv; charset=utf-8',
        rowCount: 2,
        csv: 'Name,City,Notes\r\nRenée,"Zürich, CH","Said ""hello""\nFollow up"\r\nKenji,東京,\r\n',
    },
);

check(
    74,
    'exportDatabaseCsv',
    'Exporting a Secrets database for guest viewer Owen who cannot access any record returns a header-only CSV with zero exported rows.',
    {
        database: {
            name: 'Secrets',
            columns: ['Key', 'Owner'],
            records: [
                { id: 'rec-20', allowedRoles: ['admin'], values: { Key: 'Signing token', Owner: 'Priya' } },
            ],
        },
        viewer: { id: 'user-9', name: 'Owen', role: 'guest' },
        view: null,
    },
    { fileName: 'secrets.csv', mimeType: 'text/csv; charset=utf-8', rowCount: 0, csv: 'Key,Owner\r\n' },
);

// #75 – Restore deleted pages from the trash
check(
    75,
    'trashPage',
    'When Maya trashes Launch Brief, its blocks and attachments stay recoverable and Roadmap remains in the active list.',
    {
        pages: [
            {
                id: 'page-10',
                title: 'Launch Brief',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'private',
                blocks: [
                    {
                        type: 'section',
                        title: 'Rollout',
                        children: [{ type: 'paragraph', text: 'Coordinate launch checklist.' }],
                    },
                ],
                links: ['/pages/roadmap'],
                attachments: ['/assets/launch/press-kit.pdf'],
                trashedAt: null,
                trashedBy: null,
            },
            {
                id: 'page-11',
                title: 'Roadmap',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'public',
                blocks: [{ type: 'paragraph', text: 'Quarterly milestones.' }],
                links: [],
                attachments: [],
                trashedAt: null,
                trashedBy: null,
            },
        ],
        pageId: 'page-10',
        actor: { id: 'user-2', name: 'Maya', role: 'editor' },
        now: '2026-06-01T10:00:00Z',
    },
    {
        pages: [
            {
                id: 'page-10',
                title: 'Launch Brief',
                parentId: 'page-1',
                status: 'trash',
                previousStatus: 'published',
                visibility: 'private',
                blocks: [
                    {
                        type: 'section',
                        title: 'Rollout',
                        children: [{ type: 'paragraph', text: 'Coordinate launch checklist.' }],
                    },
                ],
                links: ['/pages/roadmap'],
                attachments: ['/assets/launch/press-kit.pdf'],
                trashedAt: '2026-06-01T10:00:00Z',
                trashedBy: 'user-2',
            },
            {
                id: 'page-11',
                title: 'Roadmap',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'public',
                blocks: [{ type: 'paragraph', text: 'Quarterly milestones.' }],
                links: [],
                attachments: [],
                trashedAt: null,
                trashedBy: null,
            },
        ],
        activePageIds: ['page-11'],
        error: null,
    },
);

check(
    75,
    'trashPage',
    'Attempting to move Launch Brief to the trash as read-only viewer Sam is denied and leaves the page published in the active page list.',
    {
        pages: [
            {
                id: 'page-10',
                title: 'Launch Brief',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'private',
                blocks: [{ type: 'paragraph', text: 'Coordinate launch checklist.' }],
                links: ['/pages/roadmap'],
                attachments: ['/assets/launch/press-kit.pdf'],
                trashedAt: null,
                trashedBy: null,
            },
        ],
        pageId: 'page-10',
        actor: { id: 'user-5', name: 'Sam', role: 'viewer' },
        now: '2026-06-01T10:05:00Z',
    },
    {
        pages: [
            {
                id: 'page-10',
                title: 'Launch Brief',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'private',
                blocks: [{ type: 'paragraph', text: 'Coordinate launch checklist.' }],
                links: ['/pages/roadmap'],
                attachments: ['/assets/launch/press-kit.pdf'],
                trashedAt: null,
                trashedBy: null,
            },
        ],
        activePageIds: ['page-10'],
        error: 'Viewer is not allowed to trash pages',
    },
);

check(
    75,
    'restoreTrashedPage',
    'Restoring Launch Brief within the retention window recovers its parent, blocks, links, attachments and private visibility.',
    {
        pages: [
            {
                id: 'page-10',
                title: 'Launch Brief',
                parentId: 'page-1',
                status: 'trash',
                previousStatus: 'published',
                visibility: 'private',
                blocks: [
                    {
                        type: 'section',
                        title: 'Rollout',
                        children: [{ type: 'paragraph', text: 'Coordinate launch checklist.' }],
                    },
                ],
                links: ['/pages/roadmap'],
                attachments: ['/assets/launch/press-kit.pdf'],
                trashedAt: '2026-06-01T10:00:00Z',
                trashedBy: 'user-2',
            },
            {
                id: 'page-11',
                title: 'Roadmap',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'public',
                blocks: [{ type: 'paragraph', text: 'Quarterly milestones.' }],
                links: [],
                attachments: [],
                trashedAt: null,
                trashedBy: null,
            },
        ],
        pageId: 'page-10',
        actor: { id: 'user-2', name: 'Maya', role: 'editor' },
        now: '2026-06-15T10:00:00Z',
        retentionDays: 30,
    },
    {
        pages: [
            {
                id: 'page-10',
                title: 'Launch Brief',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'private',
                blocks: [
                    {
                        type: 'section',
                        title: 'Rollout',
                        children: [{ type: 'paragraph', text: 'Coordinate launch checklist.' }],
                    },
                ],
                links: ['/pages/roadmap'],
                attachments: ['/assets/launch/press-kit.pdf'],
                trashedAt: null,
                trashedBy: null,
            },
            {
                id: 'page-11',
                title: 'Roadmap',
                parentId: 'page-1',
                status: 'published',
                previousStatus: null,
                visibility: 'public',
                blocks: [{ type: 'paragraph', text: 'Quarterly milestones.' }],
                links: [],
                attachments: [],
                trashedAt: null,
                trashedBy: null,
            },
        ],
        activePageIds: ['page-10', 'page-11'],
        error: null,
    },
);

check(
    75,
    'restoreTrashedPage',
    'Attempting to restore Expired Draft after thirty-four days in the trash with a thirty-day retention limit is rejected and keeps it out of the active page list.',
    {
        pages: [
            {
                id: 'page-12',
                title: 'Expired Draft',
                parentId: null,
                status: 'trash',
                previousStatus: 'draft',
                visibility: 'private',
                blocks: [{ type: 'paragraph', text: 'Old scratch notes.' }],
                links: [],
                attachments: [],
                trashedAt: '2026-06-01T10:00:00Z',
                trashedBy: 'user-2',
            },
        ],
        pageId: 'page-12',
        actor: { id: 'user-2', name: 'Maya', role: 'editor' },
        now: '2026-07-05T10:00:00Z',
        retentionDays: 30,
    },
    {
        pages: [
            {
                id: 'page-12',
                title: 'Expired Draft',
                parentId: null,
                status: 'trash',
                previousStatus: 'draft',
                visibility: 'private',
                blocks: [{ type: 'paragraph', text: 'Old scratch notes.' }],
                links: [],
                attachments: [],
                trashedAt: '2026-06-01T10:00:00Z',
                trashedBy: 'user-2',
            },
        ],
        activePageIds: [],
        error: 'Trashed page has passed the retention period and cannot be restored',
    },
);

// #76 – Comparison and restoration of page revisions
check(
    76,
    'comparePageRevisions',
    'Comparing revision one by Maya against revision two by Liam identifies both authors, detects the unchanged title, and lists unchanged, removed, and added lines in order.',
    {
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team', 'Confirm launch date'],
            },
        ],
        fromRevisionId: 'rev-1',
        toRevisionId: 'rev-2',
    },
    {
        from: { id: 'rev-1', author: 'Maya', savedAt: '2026-06-01T09:00:00Z' },
        to: { id: 'rev-2', author: 'Liam', savedAt: '2026-06-01T11:30:00Z' },
        titleChanged: false,
        changes: [
            { type: 'unchanged', line: 'Prepare checklist' },
            { type: 'removed', line: 'Share draft with team' },
            { type: 'added', line: 'Share final brief with team' },
            { type: 'added', line: 'Confirm launch date' },
        ],
        error: null,
    },
);

check(
    76,
    'restorePageRevision',
    'Restoring revision two of Launch Guide as editor Maya reverts the live page to revision two and records revision four while keeping revision three available for recovery.',
    {
        page: {
            id: 'page-20',
            title: 'Launch Guide v2',
            lines: ['Prepare checklist', 'Accidental blank draft'],
            currentRevisionId: 'rev-3',
        },
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team', 'Confirm launch date'],
            },
            {
                id: 'rev-3',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T12:00:00Z',
                title: 'Launch Guide v2',
                lines: ['Prepare checklist', 'Accidental blank draft'],
            },
        ],
        targetRevisionId: 'rev-2',
        actor: { id: 'user-2', name: 'Maya', role: 'editor' },
        now: '2026-06-01T13:00:00Z',
    },
    {
        page: {
            id: 'page-20',
            title: 'Launch Guide',
            lines: ['Prepare checklist', 'Share final brief with team', 'Confirm launch date'],
            currentRevisionId: 'rev-4',
        },
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team', 'Confirm launch date'],
            },
            {
                id: 'rev-3',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T12:00:00Z',
                title: 'Launch Guide v2',
                lines: ['Prepare checklist', 'Accidental blank draft'],
            },
            {
                id: 'rev-4',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T13:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team', 'Confirm launch date'],
                restoredFromId: 'rev-2',
            },
        ],
        error: null,
    },
);

check(
    76,
    'restorePageRevision',
    'Attempting to restore revision one of Launch Guide as read-only viewer Sam is denied and leaves both the live page and revision history unchanged.',
    {
        page: {
            id: 'page-20',
            title: 'Launch Guide',
            lines: ['Prepare checklist', 'Share final brief with team'],
            currentRevisionId: 'rev-2',
        },
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team'],
            },
        ],
        targetRevisionId: 'rev-1',
        actor: { id: 'user-5', name: 'Sam', role: 'viewer' },
        now: '2026-06-01T14:00:00Z',
    },
    {
        page: {
            id: 'page-20',
            title: 'Launch Guide',
            lines: ['Prepare checklist', 'Share final brief with team'],
            currentRevisionId: 'rev-2',
        },
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team'],
            },
        ],
        error: 'Viewer is not allowed to restore page revisions',
    },
);

check(
    76,
    'restorePageRevision',
    'Attempting to restore revision nine belonging to Billing Policy onto Launch Guide is rejected so revisions remain isolated per page.',
    {
        page: {
            id: 'page-20',
            title: 'Launch Guide',
            lines: ['Prepare checklist', 'Share final brief with team'],
            currentRevisionId: 'rev-2',
        },
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team'],
            },
            {
                id: 'rev-9',
                pageId: 'page-99',
                author: 'Priya',
                savedAt: '2026-06-01T08:00:00Z',
                title: 'Billing Policy',
                lines: ['Net 30 invoices'],
            },
        ],
        targetRevisionId: 'rev-9',
        actor: { id: 'user-2', name: 'Maya', role: 'editor' },
        now: '2026-06-01T15:00:00Z',
    },
    {
        page: {
            id: 'page-20',
            title: 'Launch Guide',
            lines: ['Prepare checklist', 'Share final brief with team'],
            currentRevisionId: 'rev-2',
        },
        revisions: [
            {
                id: 'rev-1',
                pageId: 'page-20',
                author: 'Maya',
                savedAt: '2026-06-01T09:00:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share draft with team'],
            },
            {
                id: 'rev-2',
                pageId: 'page-20',
                author: 'Liam',
                savedAt: '2026-06-01T11:30:00Z',
                title: 'Launch Guide',
                lines: ['Prepare checklist', 'Share final brief with team'],
            },
            {
                id: 'rev-9',
                pageId: 'page-99',
                author: 'Priya',
                savedAt: '2026-06-01T08:00:00Z',
                title: 'Billing Policy',
                lines: ['Net 30 invoices'],
            },
        ],
        error: 'Revision rev-9 does not belong to page page-20',
    },
);
