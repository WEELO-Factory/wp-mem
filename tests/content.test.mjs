import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { casesFor } from './support/unit.mjs';
import { phpCasesFor } from './support/admin-php.mjs';

const check = casesFor('content');
const checkMediaPhp = phpCasesFor('media');
const mediaPhpFile = fileURLToPath(new URL('../includes/media.php', import.meta.url));

function runMediaPhp(code, input = null) {
    const out = execFileSync(
        'php',
        ['-r', `define('ABSPATH', dirname($argv[1]) . '/'); require $argv[1]; ${code}`, mediaPhpFile],
        { input: input === null ? '' : JSON.stringify(input), encoding: 'utf8' },
    );
    return JSON.parse(out);
}

test('#15 only WordPress.com hosting enables the warning and standard upload exception', () => {
    for (const [constants, expected] of [
        [{}, false],
        [{ IS_WPCOM: true }, true],
        [{ IS_WPCOM: false, JETPACK__PLUGIN_DIR: '/plugins/jetpack' }, false],
        [{ ATOMIC_SITE_ID: 1, ATOMIC_CLIENT_ID: 2 }, false],
        [{ WPCOMSH__PLUGIN_FILE: '/mu-plugins/wpcomsh.php' }, false],
        [{ ATOMIC_SITE_ID: 1, ATOMIC_CLIENT_ID: 2, WPCOMSH__PLUGIN_FILE: '/mu-plugins/wpcomsh.php' }, true],
        [{ IS_WPCOM: true, WP_MEM_PRIVATE_MEDIA_DIR: '/configured/private' }, false],
    ]) {
        const hosted = runMediaPhp(`
            foreach (json_decode(stream_get_contents(STDIN), true) as $key => $value) define($key, $value);
            $_SERVER['HTTP_HOST'] = 'example.wpcomstaging.com';
            echo json_encode(wp_mem_media_uses_wpcom_uploads());
        `, constants);
        assert.equal(hosted, expected, JSON.stringify(constants));
    }
});

test('#15 a hosted upload can use ordinary storage but a required private restore never can', () => {
    const policy = (extra) => runMediaPhp(
        'echo json_encode(wp_mem_media_evaluate_policy(json_decode(stream_get_contents(STDIN), true)));',
        { action: 'upload', parentId: 7, parentType: 'page', parentStatus: 'private', ...extra },
    );
    assert.equal(policy({}).status, 503);
    assert.equal(policy({ protectedStorageAvailable: true }).storage, 'protected');
    assert.equal(policy({ wpcomUploads: true }).storage, 'public');
    assert.equal(policy({ wpcomUploads: true, explicitPrivate: true }).status, 503);
});

// #12 – Multi-block selection and editing
const sectionBlocks = [
    { id: 1, type: 'paragraph', text: 'Intro' },
    { id: 2, type: 'heading', text: 'Goals' },
    { id: 3, type: 'paragraph', text: 'Ship v1' },
    { id: 4, type: 'list', items: ['Alpha', 'Beta'] },
    { id: 5, type: 'paragraph', text: 'Next steps' },
];

check(
    12,
    'editBlockSelection',
    'Moving the selected section from the Goals heading through the Alpha and Beta list after Next steps moves all three blocks together while keeping Intro first.',
    { blocks: sectionBlocks, selection: { startId: 2, endId: 4 }, action: 'move', afterId: 5 },
    [
        { id: 1, type: 'paragraph', text: 'Intro' },
        { id: 5, type: 'paragraph', text: 'Next steps' },
        { id: 2, type: 'heading', text: 'Goals' },
        { id: 3, type: 'paragraph', text: 'Ship v1' },
        { id: 4, type: 'list', items: ['Alpha', 'Beta'] },
    ],
);

check(
    12,
    'editBlockSelection',
    'Duplicating blocks 2–4 puts copies 6–8 immediately after the selection and preserves all originals.',
    { blocks: sectionBlocks, selection: { startId: 2, endId: 4 }, action: 'duplicate' },
    [
        { id: 1, type: 'paragraph', text: 'Intro' },
        { id: 2, type: 'heading', text: 'Goals' },
        { id: 3, type: 'paragraph', text: 'Ship v1' },
        { id: 4, type: 'list', items: ['Alpha', 'Beta'] },
        { id: 6, type: 'heading', text: 'Goals' },
        { id: 7, type: 'paragraph', text: 'Ship v1' },
        { id: 8, type: 'list', items: ['Alpha', 'Beta'] },
        { id: 5, type: 'paragraph', text: 'Next steps' },
    ],
);

check(
    12,
    'editBlockSelection',
    'Deleting the selected section from block 2 through block 4 removes the heading, paragraph, and list together while leaving Intro and Next steps in order.',
    { blocks: sectionBlocks, selection: { startId: 2, endId: 4 }, action: 'delete' },
    [
        { id: 1, type: 'paragraph', text: 'Intro' },
        { id: 5, type: 'paragraph', text: 'Next steps' },
    ],
);

check(
    12,
    'editBlockSelection',
    'Deleting a reverse selection started at block 4 and ended at block 2 removes blocks 2 through 4 together and leaves Intro and Next steps intact.',
    { blocks: sectionBlocks, selection: { startId: 4, endId: 2 }, action: 'delete' },
    [
        { id: 1, type: 'paragraph', text: 'Intro' },
        { id: 5, type: 'paragraph', text: 'Next steps' },
    ],
);

// #13 – Code snippets preserve indentation and literal text
check(
    13,
    'renderCodeBlock',
    'Rendering a function escapes angle brackets and ampersands and preserves two-space indentation and blank lines.',
    { code: 'function ok(a, b) {\n  if (a < b && b > 0) {\n\n    return true;\n  }\n}' },
    '<pre class="wp-block-code"><code>function ok(a, b) {\n  if (a &lt; b &amp;&amp; b &gt; 0) {\n\n    return true;\n  }\n}</code></pre>',
);

check(
    13,
    'renderCodeBlock',
    'Rendering a tab-indented XML snippet with Windows line endings normalizes line breaks to Unix newlines and escapes angle brackets and ampersands without stripping tabs.',
    { code: '\t<config>\r\n\t\t<flag>a & b</flag>\r\n\r\n\t</config>' },
    '<pre class="wp-block-code"><code>\t&lt;config&gt;\n\t\t&lt;flag&gt;a &amp; b&lt;/flag&gt;\n\n\t&lt;/config&gt;</code></pre>',
);

check(
    13,
    'extractCodeFromBlock',
    'Copying displayed code from a saved code block decodes escaped angle brackets and ampersands while preserving indentation and blank lines.',
    {
        html: '<pre class="wp-block-code"><code>function ok(a, b) {\n  if (a &lt; b &amp;&amp; b &gt; 0) {\n\n    return true;\n  }\n}</code></pre>',
    },
    'function ok(a, b) {\n  if (a < b && b > 0) {\n\n    return true;\n  }\n}',
);

check(
    13,
    'extractCodeFromBlock',
    'Copying a saved code block that contains literal HTML entity strings decodes only one escaping layer so the entity text remains unchanged.',
    {
        html: '<pre class="wp-block-code"><code>const amp = &amp;amp;\n  const tag = &amp;lt;br&amp;gt;</code></pre>',
    },
    'const amp = &amp;\n  const tag = &lt;br&gt;',
);

check(
    13,
    'extractCodeFromBlock',
    'Copying a Gutenberg-escaped code block with numeric entities, <br> line breaks, and long lines restores exact literal text without inserting extra breaks.',
    {
        html: '<pre class="wp-block-code"><code>const url = "https:&#47;&#47;example.test&#91;0&#93;";<br>  const longLine = "' + 'x'.repeat(160) + '";</code></pre>',
    },
    'const url = "https://example.test[0]";\n  const longLine = "' + 'x'.repeat(160) + '";',
);

// #14 – Simple tables inside documents
check(
    14,
    'editTable',
    'Inserting the Pro row at index 2 of the pricing table places it between Team and Business while keeping the header and footer intact.',
    {
        table: {
            headers: ['Plan', 'Storage', 'Price'],
            rows: [
                ['Starter', '10 GB', '$0'],
                ['Team', '100 GB', '$12'],
                ['Business', '1 TB', '$25'],
            ],
            footer: ['Summary', '3 tiers', '$37'],
        },
        action: 'insertRow',
        index: 2,
        cells: ['Pro', '250 GB', '$18'],
    },
    {
        headers: ['Plan', 'Storage', 'Price'],
        rows: [
            ['Starter', '10 GB', '$0'],
            ['Team', '100 GB', '$12'],
            ['Pro', '250 GB', '$18'],
            ['Business', '1 TB', '$25'],
        ],
        footer: ['Summary', '3 tiers', '$37'],
    },
);

check(
    14,
    'editTable',
    'Removing row 1 from the pricing table deletes the Team row while keeping Starter, Business, the header, and the footer aligned.',
    {
        table: {
            headers: ['Plan', 'Storage', 'Price'],
            rows: [
                ['Starter', '10 GB', '$0'],
                ['Team', '100 GB', '$12'],
                ['Business', '1 TB', '$25'],
            ],
            footer: ['Summary', '3 tiers', '$37'],
        },
        action: 'removeRow',
        index: 1,
    },
    {
        headers: ['Plan', 'Storage', 'Price'],
        rows: [
            ['Starter', '10 GB', '$0'],
            ['Business', '1 TB', '$25'],
        ],
        footer: ['Summary', '3 tiers', '$37'],
    },
);

check(
    14,
    'editTable',
    'Inserting a Support column at index 2 adds the new heading and inserts an empty cell at index 2 of every body row and the footer.',
    {
        table: {
            headers: ['Plan', 'Storage', 'Price'],
            rows: [
                ['Starter', '10 GB', '$0'],
                ['Team', '100 GB', '$12'],
                ['Business', '1 TB', '$25'],
            ],
            footer: ['Summary', '3 tiers', '$37'],
        },
        action: 'insertColumn',
        index: 2,
        header: 'Support',
    },
    {
        headers: ['Plan', 'Storage', 'Support', 'Price'],
        rows: [
            ['Starter', '10 GB', '', '$0'],
            ['Team', '100 GB', '', '$12'],
            ['Business', '1 TB', '', '$25'],
        ],
        footer: ['Summary', '3 tiers', '', '$37'],
    },
);

check(
    14,
    'editTable',
    'Removing column 1 from the pricing table deletes Storage from the header, every body row, and the footer so remaining prices stay aligned with their plans.',
    {
        table: {
            headers: ['Plan', 'Storage', 'Price'],
            rows: [
                ['Starter', '10 GB', '$0'],
                ['Team', '100 GB', '$12'],
                ['Business', '1 TB', '$25'],
            ],
            footer: ['Summary', '3 tiers', '$37'],
        },
        action: 'removeColumn',
        index: 1,
    },
    {
        headers: ['Plan', 'Price'],
        rows: [
            ['Starter', '$0'],
            ['Team', '$12'],
            ['Business', '$25'],
        ],
        footer: ['Summary', '$37'],
    },
);

check(
    14,
    'tableCellOrder',
    'Flattening table cells after inserting a row and removing a column preserves header, body, and footer traversal order.',
    {
        headers: ['Plan', 'Price'],
        rows: [
            ['Starter', '$0'],
            ['Pro', '$18'],
        ],
        footer: ['Summary', '$18'],
    },
    [
        { section: 'head', rowIndex: 0, columnIndex: 0, text: 'Plan' },
        { section: 'head', rowIndex: 0, columnIndex: 1, text: 'Price' },
        { section: 'body', rowIndex: 0, columnIndex: 0, text: 'Starter' },
        { section: 'body', rowIndex: 0, columnIndex: 1, text: '$0' },
        { section: 'body', rowIndex: 1, columnIndex: 0, text: 'Pro' },
        { section: 'body', rowIndex: 1, columnIndex: 1, text: '$18' },
        { section: 'foot', rowIndex: 0, columnIndex: 0, text: 'Summary' },
        { section: 'foot', rowIndex: 0, columnIndex: 1, text: '$18' },
    ],
);

check(
    14,
    'resolveTableTabNavigation',
    'Pressing Tab in a header cell moves to the next cell in the same row.',
    { cellCount: 8, currentIndex: 0, shiftKey: false },
    { action: 'focus-cell', targetIndex: 1 },
);

check(
    14,
    'resolveTableTabNavigation',
    'Pressing Tab on the last table cell exits forward cleanly without trapping focus.',
    { cellCount: 8, currentIndex: 7, shiftKey: false },
    { action: 'exit-after', targetIndex: null },
);

check(
    14,
    'resolveTableTabNavigation',
    'Pressing Shift+Tab on the first table cell exits backward cleanly without trapping focus.',
    { cellCount: 8, currentIndex: 0, shiftKey: true },
    { action: 'exit-before', targetIndex: null },
);

check(
    14,
    'resolveTableTabNavigation',
    'Pressing Tab while a popover or IME composition is open leaves focus untouched.',
    { cellCount: 8, currentIndex: 2, shiftKey: false, hasOpenPopover: true },
    { action: 'ignore', targetIndex: null },
);

// #15 – File attachments and downloads on pages
check(
    15,
    'attachFileToPage',
    'Uploading release-notes.pdf to page 12 adds the file to the media library and attaches its download link and checksum to the page.',
    {
        page: { id: 'page-12', attachments: [] },
        mediaLibrary: [
            {
                id: 'media-1',
                filename: 'q3-budget.xlsx',
                mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                size: 24576,
                sha256: 'e3b0c442',
            },
        ],
        source: {
            kind: 'upload',
            id: 'media-2',
            filename: 'release-notes.pdf',
            mimeType: 'application/pdf',
            size: 18432,
            sha256: '9f86d081',
        },
    },
    {
        page: {
            id: 'page-12',
            attachments: [
                {
                    mediaId: 'media-2',
                    filename: 'release-notes.pdf',
                    downloadUrl: '/media/media-2/release-notes.pdf',
                    sha256: '9f86d081',
                },
            ],
        },
        mediaLibrary: [
            {
                id: 'media-1',
                filename: 'q3-budget.xlsx',
                mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                size: 24576,
                sha256: 'e3b0c442',
            },
            {
                id: 'media-2',
                filename: 'release-notes.pdf',
                mimeType: 'application/pdf',
                size: 18432,
                sha256: '9f86d081',
            },
        ],
    },
);

check(
    15,
    'attachFileToPage',
    'Attaching existing media item q3-budget.xlsx from the media library appends its download link to page 12 without duplicating the library entry.',
    {
        page: {
            id: 'page-12',
            attachments: [
                {
                    mediaId: 'media-2',
                    filename: 'release-notes.pdf',
                    downloadUrl: '/media/media-2/release-notes.pdf',
                    sha256: '9f86d081',
                },
            ],
        },
        mediaLibrary: [
            {
                id: 'media-1',
                filename: 'q3-budget.xlsx',
                mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                size: 24576,
                sha256: 'e3b0c442',
            },
            {
                id: 'media-2',
                filename: 'release-notes.pdf',
                mimeType: 'application/pdf',
                size: 18432,
                sha256: '9f86d081',
            },
        ],
        source: { kind: 'library', mediaId: 'media-1' },
    },
    {
        page: {
            id: 'page-12',
            attachments: [
                {
                    mediaId: 'media-2',
                    filename: 'release-notes.pdf',
                    downloadUrl: '/media/media-2/release-notes.pdf',
                    sha256: '9f86d081',
                },
                {
                    mediaId: 'media-1',
                    filename: 'q3-budget.xlsx',
                    downloadUrl: '/media/media-1/q3-budget.xlsx',
                    sha256: 'e3b0c442',
                },
            ],
        },
        mediaLibrary: [
            {
                id: 'media-1',
                filename: 'q3-budget.xlsx',
                mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                size: 24576,
                sha256: 'e3b0c442',
            },
            {
                id: 'media-2',
                filename: 'release-notes.pdf',
                mimeType: 'application/pdf',
                size: 18432,
                sha256: '9f86d081',
            },
        ],
    },
);

check(
    15,
    'resolveAttachmentDownload',
    'Downloading release-notes.pdf from private page 12 as authorized reader Ada succeeds with status 200 and preserves the original filename, MIME type, size, and checksum.',
    {
        page: {
            id: 'page-12',
            visibility: 'private',
            allowedUsers: ['ada', 'linus'],
            attachments: [{ mediaId: 'media-2', filename: 'release-notes.pdf' }],
        },
        mediaLibrary: [
            {
                id: 'media-2',
                filename: 'release-notes.pdf',
                mimeType: 'application/pdf',
                size: 18432,
                sha256: '9f86d081',
            },
        ],
        mediaId: 'media-2',
        viewer: { id: 'ada', role: 'reader' },
    },
    {
        allowed: true,
        status: 200,
        filename: 'release-notes.pdf',
        mimeType: 'application/pdf',
        size: 18432,
        sha256: '9f86d081',
        contentDisposition: 'attachment; filename="release-notes.pdf"',
    },
);

check(
    15,
    'resolveAttachmentDownload',
    'Downloading release-notes.pdf from private page 12 as unauthorized reader Grace is denied with status 403 and no file metadata.',
    {
        page: {
            id: 'page-12',
            visibility: 'private',
            allowedUsers: ['ada', 'linus'],
            attachments: [{ mediaId: 'media-2', filename: 'release-notes.pdf' }],
        },
        mediaLibrary: [
            {
                id: 'media-2',
                filename: 'release-notes.pdf',
                mimeType: 'application/pdf',
                size: 18432,
                sha256: '9f86d081',
            },
        ],
        mediaId: 'media-2',
        viewer: { id: 'grace', role: 'reader' },
    },
    {
        allowed: false,
        status: 403,
        filename: null,
        mimeType: null,
        size: null,
        sha256: null,
        contentDisposition: null,
    },
);

// #16 – Inline images, files, audio, and video
check(
    16,
    'resolveInlineMedia',
    'Inline media keeps its position between paragraphs, previews the PDF and supplies audio and video controls.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', text: 'Overview' },
            { id: 'b2', type: 'image', mediaId: 'm1' },
            { id: 'b3', type: 'gallery', mediaIds: ['m2', 'm3'] },
            { id: 'b4', type: 'file', mediaId: 'm4' },
            { id: 'b5', type: 'audio', mediaId: 'm5' },
            { id: 'b6', type: 'video', mediaId: 'm6' },
            { id: 'b7', type: 'paragraph', text: 'Summary' },
        ],
        assets: {
            m1: { url: '/media/arch.png', mimeType: 'image/png', alt: 'System diagram' },
            m2: { url: '/media/step1.png', mimeType: 'image/png', alt: 'Step one' },
            m3: { url: '/media/step2.png', mimeType: 'image/png', alt: 'Step two' },
            m4: { url: '/media/spec.pdf', mimeType: 'application/pdf', filename: 'spec.pdf' },
            m5: { url: '/media/briefing.mp3', mimeType: 'audio/mpeg', filename: 'briefing.mp3' },
            m6: { url: '/media/demo.mp4', mimeType: 'video/mp4', filename: 'demo.mp4' },
        },
        capabilities: { inlinePdf: true },
    },
    [
        { id: 'b1', type: 'paragraph', display: 'text', text: 'Overview' },
        {
            id: 'b2',
            type: 'image',
            display: 'inline-image',
            url: '/media/arch.png',
            alt: 'System diagram',
            controls: false,
            downloadable: false,
        },
        {
            id: 'b3',
            type: 'gallery',
            display: 'image-grid',
            items: [
                { url: '/media/step1.png', alt: 'Step one' },
                { url: '/media/step2.png', alt: 'Step two' },
            ],
            controls: false,
            downloadable: false,
        },
        {
            id: 'b4',
            type: 'file',
            display: 'inline-pdf',
            url: '/media/spec.pdf',
            filename: 'spec.pdf',
            controls: false,
            downloadable: true,
        },
        {
            id: 'b5',
            type: 'audio',
            display: 'audio-player',
            url: '/media/briefing.mp3',
            filename: 'briefing.mp3',
            controls: true,
            downloadable: false,
        },
        {
            id: 'b6',
            type: 'video',
            display: 'video-player',
            url: '/media/demo.mp4',
            filename: 'demo.mp4',
            controls: true,
            downloadable: false,
        },
        { id: 'b7', type: 'paragraph', display: 'text', text: 'Summary' },
    ],
);

check(
    16,
    'resolveInlineMedia',
    'Rendering a PDF and a ZIP attachment when inline PDF preview is unavailable shows both files as download links while keeping file access enabled.',
    {
        blocks: [
            { id: 'b1', type: 'file', mediaId: 'm4' },
            { id: 'b2', type: 'file', mediaId: 'm7' },
        ],
        assets: {
            m4: { url: '/media/spec.pdf', mimeType: 'application/pdf', filename: 'spec.pdf' },
            m7: { url: '/media/notes.zip', mimeType: 'application/zip', filename: 'notes.zip' },
        },
        capabilities: { inlinePdf: false },
    },
    [
        {
            id: 'b1',
            type: 'file',
            display: 'download-link',
            url: '/media/spec.pdf',
            filename: 'spec.pdf',
            controls: false,
            downloadable: true,
        },
        {
            id: 'b2',
            type: 'file',
            display: 'download-link',
            url: '/media/notes.zip',
            filename: 'notes.zip',
            controls: false,
            downloadable: true,
        },
    ],
);

check(
    16,
    'resolveInlineMedia',
    'Rendering a page where a referenced video asset is missing marks the video block unavailable without dropping the valid image or surrounding paragraphs.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', text: 'Intro' },
            { id: 'b2', type: 'image', mediaId: 'm1' },
            { id: 'b3', type: 'video', mediaId: 'm9' },
            { id: 'b4', type: 'paragraph', text: 'Closing' },
        ],
        assets: { m1: { url: '/media/arch.png', mimeType: 'image/png', alt: 'System diagram' } },
        capabilities: { inlinePdf: true },
    },
    [
        { id: 'b1', type: 'paragraph', display: 'text', text: 'Intro' },
        {
            id: 'b2',
            type: 'image',
            display: 'inline-image',
            url: '/media/arch.png',
            alt: 'System diagram',
            controls: false,
            downloadable: false,
        },
        {
            id: 'b3',
            type: 'video',
            display: 'unavailable',
            url: null,
            filename: null,
            controls: false,
            downloadable: false,
        },
        { id: 'b4', type: 'paragraph', display: 'text', text: 'Closing' },
    ],
);

// #17 – Keyboard-only navigation and editing
check(
    17,
    'runKeyboardCommands',
    'Pressing Escape while the inserter menu is open closes the menu and returns visible focus to block 1 in the canvas.',
    {
        state: {
            region: 'menu',
            activeBlockIndex: 0,
            blocks: [
                { id: 1, type: 'paragraph', text: 'Release checklist', marks: [] },
                { id: 2, type: 'paragraph', text: 'Verify backups', marks: [] },
            ],
            selection: null,
            openMenu: { name: 'inserter', returnFocus: { region: 'canvas', blockIndex: 1 } },
            focusVisible: true,
            dirty: false,
        },
        commands: ['Escape'],
    },
    {
        region: 'canvas',
        activeBlockIndex: 1,
        blocks: [
            { id: 1, type: 'paragraph', text: 'Release checklist', marks: [] },
            { id: 2, type: 'paragraph', text: 'Verify backups', marks: [] },
        ],
        selection: null,
        openMenu: null,
        focusVisible: true,
        dirty: false,
    },
);

check(
    17,
    'runKeyboardCommands',
    'Pressing Shift+Alt+N twice from the canvas moves visible focus to the top bar.',
    {
        state: {
            region: 'canvas',
            activeBlockIndex: 0,
            blocks: [
                { id: 1, type: 'paragraph', text: 'Release checklist', marks: [] },
                { id: 2, type: 'paragraph', text: 'Verify backups', marks: [] },
            ],
            selection: null,
            openMenu: null,
            focusVisible: true,
            dirty: false,
        },
        commands: ['Shift+Alt+N', 'Shift+Alt+N'],
    },
    {
        region: 'top-bar',
        activeBlockIndex: 0,
        blocks: [
            { id: 1, type: 'paragraph', text: 'Release checklist', marks: [] },
            { id: 2, type: 'paragraph', text: 'Verify backups', marks: [] },
        ],
        selection: null,
        openMenu: null,
        focusVisible: true,
        dirty: false,
    },
);

const initialKeyboardState = {
    region: 'canvas',
    activeBlockIndex: 0,
    blocks: [
        { id: 1, type: 'paragraph', text: 'Launch plan', marks: [] },
        { id: 2, type: 'paragraph', text: 'Check metrics', marks: [] },
    ],
    selection: null,
    openMenu: null,
    focusVisible: true,
    dirty: false,
};

check(
    17,
    'runKeyboardCommands',
    'Bolding “Launch plan” with the keyboard and inserting a paragraph after block 2 puts focus in the new block.',
    { state: initialKeyboardState, commands: ['Ctrl+A', 'Ctrl+B', 'ArrowDown', 'End', 'Enter'] },
    {
        region: 'canvas',
        activeBlockIndex: 2,
        blocks: [
            { id: 1, type: 'paragraph', text: 'Launch plan', marks: [{ type: 'bold', start: 0, end: 11 }] },
            { id: 2, type: 'paragraph', text: 'Check metrics', marks: [] },
            { id: 3, type: 'paragraph', text: '', marks: [] },
        ],
        selection: null,
        openMenu: null,
        focusVisible: true,
        dirty: true,
    },
);

check(
    17,
    'runKeyboardCommands',
    'Pressing Ctrl+Z after inserting a block and then pressing Ctrl+S removes the undone block, keeps the earlier bold formatting on Launch plan, and saves the page.',
    {
        state: initialKeyboardState,
        commands: ['Ctrl+A', 'Ctrl+B', 'ArrowDown', 'End', 'Enter', 'Ctrl+Z', 'Ctrl+S'],
    },
    {
        region: 'canvas',
        activeBlockIndex: 1,
        blocks: [
            { id: 1, type: 'paragraph', text: 'Launch plan', marks: [{ type: 'bold', start: 0, end: 11 }] },
            { id: 2, type: 'paragraph', text: 'Check metrics', marks: [] },
        ],
        selection: null,
        openMenu: null,
        focusVisible: true,
        dirty: false,
    },
);

// #18 – High-contrast support across reading and editing
const standardTheme = {
    text: '#222222',
    background: '#fafafa',
    link: '#2b6cb0',
    linkUnderline: false,
    selectionText: '#222222',
    selectionBackground: '#bee3f8',
    focusOutline: '1px solid #90cdf4',
    menuBorder: '1px solid #e2e8f0',
    controlBorder: '1px solid #cbd5e0',
};

check(
    18,
    'resolveContrastMode',
    'Enabling system forced colors in the editor view activates high-contrast tokens for text, links, selection, focus, menus, and controls without altering saved page content.',
    {
        view: 'editor',
        forcedColors: true,
        highContrast: false,
        baseTheme: standardTheme,
        page: {
            id: 'page-7',
            title: 'Runbook',
            blocks: [{ id: 1, type: 'paragraph', text: 'Check service logs.' }],
        },
    },
    {
        view: 'editor',
        mode: 'high-contrast',
        tokens: {
            text: '#000000',
            background: '#ffffff',
            link: '#0000cc',
            linkUnderline: true,
            selectionText: '#ffffff',
            selectionBackground: '#000000',
            focusOutline: '3px solid #000000',
            menuBorder: '2px solid #000000',
            controlBorder: '2px solid #000000',
        },
        page: {
            id: 'page-7',
            title: 'Runbook',
            blocks: [{ id: 1, type: 'paragraph', text: 'Check service logs.' }],
        },
    },
);

check(
    18,
    'resolveContrastMode',
    'Enabling high contrast in the reading view applies the same unified high-contrast tokens across reading surfaces without altering saved page content.',
    {
        view: 'reading',
        forcedColors: false,
        highContrast: true,
        baseTheme: standardTheme,
        page: {
            id: 'page-7',
            title: 'Runbook',
            blocks: [{ id: 1, type: 'paragraph', text: 'Check service logs.' }],
        },
    },
    {
        view: 'reading',
        mode: 'high-contrast',
        tokens: {
            text: '#000000',
            background: '#ffffff',
            link: '#0000cc',
            linkUnderline: true,
            selectionText: '#ffffff',
            selectionBackground: '#000000',
            focusOutline: '3px solid #000000',
            menuBorder: '2px solid #000000',
            controlBorder: '2px solid #000000',
        },
        page: {
            id: 'page-7',
            title: 'Runbook',
            blocks: [{ id: 1, type: 'paragraph', text: 'Check service logs.' }],
        },
    },
);

check(
    18,
    'resolveContrastMode',
    'Turning off system forced colors and high contrast restores the standard theme appearance in the reading view without changing saved page content.',
    {
        view: 'reading',
        forcedColors: false,
        highContrast: false,
        baseTheme: standardTheme,
        page: {
            id: 'page-7',
            title: 'Runbook',
            blocks: [{ id: 1, type: 'paragraph', text: 'Check service logs.' }],
        },
    },
    {
        view: 'reading',
        mode: 'standard',
        tokens: {
            text: '#222222',
            background: '#fafafa',
            link: '#2b6cb0',
            linkUnderline: false,
            selectionText: '#222222',
            selectionBackground: '#bee3f8',
            focusOutline: '1px solid #90cdf4',
            menuBorder: '1px solid #e2e8f0',
            controlBorder: '1px solid #cbd5e0',
        },
        page: {
            id: 'page-7',
            title: 'Runbook',
            blocks: [{ id: 1, type: 'paragraph', text: 'Check service logs.' }],
        },
    },
);

check(
    18,
    'auditContrastTokens',
    'The text, links, selection, focus ring, menu and control colors all meet the supplied 7 to 1 contrast threshold.',
    {
        minRatio: 7,
        pairs: {
            text: ['#000000', '#ffffff'],
            link: ['#0000cc', '#ffffff'],
            selection: ['#ffffff', '#000000'],
            focusIndicator: ['#000000', '#ffffff'],
            menuBorder: ['#000000', '#ffffff'],
            controlBorder: ['#000000', '#ffffff'],
        },
    },
    { passes: true, failingPairs: [] },
);

check(
    18,
    'auditContrastTokens',
    'At a 7 to 1 threshold, only the light gray focus ring and menu border on white fail the contrast check.',
    {
        minRatio: 7,
        pairs: {
            text: ['#000000', '#ffffff'],
            link: ['#0000cc', '#ffffff'],
            selection: ['#ffffff', '#000000'],
            focusIndicator: ['#cccccc', '#ffffff'],
            menuBorder: ['#d9d9d9', '#ffffff'],
            controlBorder: ['#000000', '#ffffff'],
        },
    },
    { passes: false, failingPairs: ['focusIndicator', 'menuBorder'] },
);

check(
    18,
    'resolveSelectedContrastPairs',
    'Multi-selected blocks, nested list items, nested quotes, and links inside a selection all pair selection foreground with selection background.',
    {
        selectionText: '#ffffff',
        selectionBackground: '#000000',
    },
    {
        selectedBlock: ['#ffffff', '#000000'],
        selectedNestedList: ['#ffffff', '#000000'],
        selectedNestedQuote: ['#ffffff', '#000000'],
        selectedLink: ['#ffffff', '#000000'],
    },
);

check(
    18,
    'resolveContrastReturnUrl',
    'Saving high contrast from an open reader or editor route preserves the active document hash instead of returning to Home.',
    {
        referer: 'https://example.test/',
        returnHash: '#/edit/42',
        fallbackUrl: 'https://example.test/',
        origin: 'https://example.test',
    },
    'https://example.test/#/edit/42',
);

check(
    18,
    'resolveContrastReturnUrl',
    'Saving high contrast rejects cross-origin referers and malformed or script hashes.',
    {
        referer: 'https://evil.invalid/phish',
        returnHash: '#<script>alert(1)</script>',
        fallbackUrl: 'https://example.test/',
        origin: 'https://example.test',
    },
    'https://example.test/',
);

check(
    18,
    'resolveContrastReturnUrl',
    'Saving high contrast from a saved database calendar month keeps the database, saved view and month (#413).',
    {
        referer: 'https://example.test/',
        returnHash: '#/database/4/view_calendar?month=2027-01',
        fallbackUrl: 'https://example.test/',
        origin: 'https://example.test',
    },
    'https://example.test/#/database/4/view_calendar?month=2027-01',
);

check(
    18,
    'resolveContrastReturnUrl',
    'Saving high contrast rejects malformed calendar months instead of echoing invalid query state (#413).',
    {
        referer: 'https://example.test/',
        returnHash: '#/database/4/view_calendar?month=2027-13',
        fallbackUrl: 'https://example.test/',
        origin: 'https://example.test',
    },
    'https://example.test/',
);

check(
    413,
    'resolveContrastReturnUrl',
    'Saving high contrast preserves a noncurrent saved calendar month on the local workspace URL.',
    {
        referer: 'https://example.test/wp-admin/admin.php?page=wp-mem',
        returnHash: '#/database/4/view_calendar?month=2027-01',
        fallbackUrl: 'https://example.test/',
        origin: 'https://example.test',
    },
    'https://example.test/wp-admin/admin.php?page=wp-mem#/database/4/view_calendar?month=2027-01',
);

// #19 – Reusable page templates produce independent documents
check(
    19,
    'saveUnsyncedTemplate',
    'Saving a Weekly Meeting Agenda as an unsynced pattern stores its heading, placeholder paragraph, list, and sidebar-doc page layout as a reusable template.',
    {
        templates: [],
        id: 'weekly-agenda',
        name: 'Weekly Meeting Agenda',
        pageTemplate: 'sidebar-doc',
        blocks: [
            { type: 'heading', text: 'Agenda' },
            { type: 'paragraph', text: 'Add discussion topics here.' },
            { type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
        ],
    },
    [
        {
            id: 'weekly-agenda',
            name: 'Weekly Meeting Agenda',
            synced: false,
            pageTemplate: 'sidebar-doc',
            blocks: [
                { type: 'heading', text: 'Agenda' },
                { type: 'paragraph', text: 'Add discussion topics here.' },
                { type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
            ],
        },
    ],
);

const agendaPages = [
    {
        id: 'sprint-14',
        title: 'Sprint 14 Agenda',
        pageTemplate: 'sidebar-doc',
        blocks: [
            { id: 'sprint-14-b1', type: 'heading', text: 'Agenda' },
            { id: 'sprint-14-b2', type: 'paragraph', text: 'Add discussion topics here.' },
            { id: 'sprint-14-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
        ],
    },
];

const agendaTemplates = [
    {
        id: 'weekly-agenda',
        name: 'Weekly Meeting Agenda',
        synced: false,
        pageTemplate: 'sidebar-doc',
        blocks: [
            { type: 'heading', text: 'Agenda' },
            { type: 'paragraph', text: 'Add discussion topics here.' },
            { type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
        ],
    },
];

check(
    19,
    'createPageFromTemplate',
    'Starting Sprint 15 Agenda from the weekly-agenda template creates an independent page with sidebar-doc layout and fresh block IDs alongside Sprint 14 Agenda.',
    {
        templates: agendaTemplates,
        pages: agendaPages,
        templateId: 'weekly-agenda',
        pageId: 'sprint-15',
        title: 'Sprint 15 Agenda',
    },
    {
        ok: true,
        error: null,
        templates: [
            {
                id: 'weekly-agenda',
                name: 'Weekly Meeting Agenda',
                synced: false,
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { type: 'heading', text: 'Agenda' },
                    { type: 'paragraph', text: 'Add discussion topics here.' },
                    { type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
        pages: [
            {
                id: 'sprint-14',
                title: 'Sprint 14 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-14-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-14-b2', type: 'paragraph', text: 'Add discussion topics here.' },
                    { id: 'sprint-14-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
            {
                id: 'sprint-15',
                title: 'Sprint 15 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-15-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-15-b2', type: 'paragraph', text: 'Add discussion topics here.' },
                    { id: 'sprint-15-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
    },
);

check(
    19,
    'editPageContent',
    'Updating the discussion paragraph on Sprint 14 Agenda changes only Sprint 14 Agenda while leaving Sprint 15 Agenda and the weekly-agenda template unchanged.',
    {
        templates: agendaTemplates,
        pages: [
            {
                id: 'sprint-14',
                title: 'Sprint 14 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-14-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-14-b2', type: 'paragraph', text: 'Add discussion topics here.' },
                    { id: 'sprint-14-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
            {
                id: 'sprint-15',
                title: 'Sprint 15 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-15-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-15-b2', type: 'paragraph', text: 'Add discussion topics here.' },
                    { id: 'sprint-15-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
        pageId: 'sprint-14',
        blockIndex: 1,
        text: 'Review Q4 launch readiness.',
    },
    {
        templates: [
            {
                id: 'weekly-agenda',
                name: 'Weekly Meeting Agenda',
                synced: false,
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { type: 'heading', text: 'Agenda' },
                    { type: 'paragraph', text: 'Add discussion topics here.' },
                    { type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
        pages: [
            {
                id: 'sprint-14',
                title: 'Sprint 14 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-14-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-14-b2', type: 'paragraph', text: 'Review Q4 launch readiness.' },
                    { id: 'sprint-14-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
            {
                id: 'sprint-15',
                title: 'Sprint 15 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-15-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-15-b2', type: 'paragraph', text: 'Add discussion topics here.' },
                    { id: 'sprint-15-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
    },
);

check(
    19,
    'createPageFromTemplate',
    'Starting a page from missing template quarterly-review fails with a template-not-found error and leaves existing pages unchanged.',
    {
        templates: agendaTemplates,
        pages: agendaPages,
        templateId: 'quarterly-review',
        pageId: 'q4-review',
        title: 'Q4 Review',
    },
    {
        ok: false,
        error: 'template-not-found',
        templates: [
            {
                id: 'weekly-agenda',
                name: 'Weekly Meeting Agenda',
                synced: false,
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { type: 'heading', text: 'Agenda' },
                    { type: 'paragraph', text: 'Add discussion topics here.' },
                    { type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
        pages: [
            {
                id: 'sprint-14',
                title: 'Sprint 14 Agenda',
                pageTemplate: 'sidebar-doc',
                blocks: [
                    { id: 'sprint-14-b1', type: 'heading', text: 'Agenda' },
                    { id: 'sprint-14-b2', type: 'paragraph', text: 'Add discussion topics here.' },
                    { id: 'sprint-14-b3', type: 'list', items: ['Wins', 'Blockers', 'Action items'] },
                ],
            },
        ],
    },
);

// #15 – Protected private media storage, delivery, sharing, revocation, and public reuse policy (PHP)
checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Uploading a file to a private page routes to protected storage outside the webroot when configured.',
    {
        action: 'upload',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'private',
        protectedStorageAvailable: true,
    },
    {
        allowed: true,
        status: 200,
        storage: 'protected',
        requiresProtectedStorage: true,
        isPrivate: true,
        publiclyRetrievable: false,
        errorCode: '',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Uploading a file to a private page fails closed with 503 when protected storage cannot be enforced.',
    {
        action: 'upload',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'private',
        protectedStorageAvailable: false,
    },
    {
        allowed: false,
        status: 503,
        storage: 'none',
        requiresProtectedStorage: true,
        isPrivate: false,
        publiclyRetrievable: false,
        errorCode: 'wp_mem_private_media_storage_unavailable',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Uploading a file to a workspace database or record requires protected storage even when workspace-shared.',
    {
        action: 'upload',
        parentId: 40,
        parentType: 'wp_mem_record',
        parentStatus: 'publish',
        protectedStorageAvailable: true,
    },
    {
        allowed: true,
        status: 200,
        storage: 'protected',
        requiresProtectedStorage: true,
        isPrivate: true,
        publiclyRetrievable: false,
        errorCode: '',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Uploading to an explicitly public password-free page stays in standard public uploads to preserve public reuse.',
    {
        action: 'upload',
        parentId: 15,
        parentType: 'page',
        parentStatus: 'publish',
        parentPassword: '',
        protectedStorageAvailable: false,
    },
    {
        allowed: true,
        status: 200,
        storage: 'public',
        requiresProtectedStorage: false,
        isPrivate: false,
        publiclyRetrievable: true,
        errorCode: '',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Unrelated unattached Media Library uploads and non-workspace post types are left untouched in public uploads.',
    {
        action: 'upload',
        parentId: 0,
        parentType: '',
        protectedStorageAvailable: true,
    },
    {
        allowed: true,
        status: 200,
        storage: 'public',
        requiresProtectedStorage: false,
        isPrivate: false,
        publiclyRetrievable: true,
        errorCode: '',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Delivering a private page PDF to an authorized owner or shared reader succeeds with no-store caching and inline PDF disposition.',
    {
        action: 'deliver',
        userId: 3,
        attachmentStatus: 'inherit',
        storedPrivately: true,
        mimeType: 'application/pdf',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'private',
        canAccessAttachment: true,
    },
    {
        allowed: true,
        status: 200,
        storage: 'protected',
        isPrivate: true,
        publiclyRetrievable: false,
        exposeMetadata: true,
        disposition: 'inline',
        cacheControl: 'private, no-store, no-cache, must-revalidate',
        reason: 'authorized_member',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Delivering a private page file to a revoked or unrelated signed-in account is denied with 403 and no metadata.',
    {
        action: 'deliver',
        userId: 4,
        attachmentStatus: 'inherit',
        storedPrivately: true,
        mimeType: 'application/pdf',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'private',
        canAccessAttachment: false,
    },
    {
        allowed: false,
        status: 403,
        storage: 'protected',
        isPrivate: true,
        publiclyRetrievable: false,
        exposeMetadata: false,
        disposition: null,
        cacheControl: 'private, no-store, no-cache, must-revalidate',
        reason: 'forbidden',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Delivering a private page file to a signed-out visitor is denied with 401 and no metadata.',
    {
        action: 'deliver',
        userId: 0,
        attachmentStatus: 'inherit',
        storedPrivately: true,
        mimeType: 'application/pdf',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'private',
        canAccessAttachment: false,
    },
    {
        allowed: false,
        status: 401,
        storage: 'protected',
        isPrivate: true,
        publiclyRetrievable: false,
        exposeMetadata: false,
        disposition: null,
        cacheControl: 'private, no-store, no-cache, must-revalidate',
        reason: 'authentication_required',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Delivering a protected-storage attachment whose parent page was explicitly published public allows signed-out visitors with revalidating cache headers.',
    {
        action: 'deliver',
        userId: 0,
        attachmentStatus: 'inherit',
        storedPrivately: true,
        mimeType: 'application/pdf',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'publish',
        parentPassword: '',
        canAccessAttachment: false,
    },
    {
        allowed: true,
        status: 200,
        storage: 'protected',
        isPrivate: false,
        publiclyRetrievable: true,
        exposeMetadata: true,
        disposition: 'inline',
        cacheControl: 'private, no-cache, must-revalidate',
        reason: 'public_document',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Delivering a password-protected page attachment to a signed-out visitor or unauthorized reader is denied.',
    {
        action: 'deliver',
        userId: 0,
        attachmentStatus: 'inherit',
        storedPrivately: true,
        mimeType: 'application/pdf',
        parentId: 18,
        parentType: 'page',
        parentStatus: 'publish',
        parentPassword: 'secret',
        canAccessAttachment: false,
    },
    {
        allowed: false,
        status: 401,
        storage: 'protected',
        isPrivate: true,
        publiclyRetrievable: false,
        exposeMetadata: false,
        disposition: null,
        cacheControl: 'private, no-store, no-cache, must-revalidate',
        reason: 'authentication_required',
    },
);

checkMediaPhp(
    15,
    'wp_mem_media_evaluate_policy',
    'Non-inlineable spreadsheets and forced downloads always use attachment Content-Disposition.',
    {
        action: 'deliver',
        userId: 1,
        attachmentStatus: 'inherit',
        storedPrivately: true,
        mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        parentId: 12,
        parentType: 'page',
        parentStatus: 'private',
        canAccessAttachment: true,
    },
    {
        allowed: true,
        status: 200,
        storage: 'protected',
        isPrivate: true,
        publiclyRetrievable: false,
        exposeMetadata: true,
        disposition: 'attachment',
        cacheControl: 'private, no-store, no-cache, must-revalidate',
        reason: 'authorized_member',
    },
);

test('#15 includes core originals, image edit backups and thumbnails once and ignores non-local names', () => {
    const files = runMediaPhp(`
        echo json_encode(wp_mem_media_related_filenames(
            array(
                'original_image' => 'original.jpg',
                'sizes' => array(
                    array('file' => 'small.jpg'),
                    array('file' => '../unrelated.jpg'),
                    array('file' => 'other/path.jpg')
                )
            ),
            array(array('file' => 'original.jpg'), array('file' => 'edited.jpg'))
        ));
    `);
    assert.deepEqual(files.sort(), ['edited.jpg', 'original.jpg', 'small.jpg']);
});

test('#15 validates private relative paths, webroot isolation, HTTP byte ranges, and safe Content-Disposition headers', () => {
    const result = runMediaPhp(`
        echo json_encode([
            'validRel'   => wp_mem_media_validate_relative_path('2026/12/a1b2c3d4/release-notes.pdf'),
            'dotdot'     => wp_mem_media_validate_relative_path('../secret.pdf'),
            'leadingSl'  => wp_mem_media_validate_relative_path('/etc/passwd'),
            'backslash'  => wp_mem_media_validate_relative_path('2026\\\\secret.pdf'),
            'outsideOk'  => wp_mem_media_is_outside_webroot('/srv/private/media', ['/srv/www/wordpress', '/srv/www/wordpress/wp-content']),
            'insideBad'  => wp_mem_media_is_outside_webroot('/srv/www/wordpress/wp-content/uploads/private', ['/srv/www/wordpress']),
            'sameBad'    => wp_mem_media_is_outside_webroot('/srv/www/wordpress', ['/srv/www/wordpress']),
            'travBad'    => wp_mem_media_is_outside_webroot('/srv/www/wordpress/../private', ['/srv/www/wordpress']),
            'rangeSlice' => wp_mem_media_parse_range_header('bytes=0-15', 100),
            'rangeTail'  => wp_mem_media_parse_range_header('bytes=-10', 100),
            'rangeOob'   => wp_mem_media_parse_range_header('bytes=200-250', 100),
            'dispSafe'   => wp_mem_media_content_disposition("report\\r\\n\\"injected\\".pdf", 'attachment'),
        ]);
    `);

    assert.equal(result.validRel, '2026/12/a1b2c3d4/release-notes.pdf');
    assert.equal(result.dotdot, null);
    assert.equal(result.leadingSl, null);
    assert.equal(result.backslash, null);
    assert.equal(result.outsideOk, true);
    assert.equal(result.insideBad, false);
    assert.equal(result.sameBad, false);
    assert.equal(result.travBad, false);
    assert.deepStrictEqual(result.rangeSlice, { unsatisfiable: false, start: 0, end: 15, length: 16 });
    assert.deepStrictEqual(result.rangeTail, { unsatisfiable: false, start: 90, end: 99, length: 10 });
    assert.deepStrictEqual(result.rangeOob, { unsatisfiable: true });
    assert.equal(result.dispSafe.includes('\r'), false);
    assert.equal(result.dispSafe.includes('\n'), false);
    assert.match(result.dispSafe, /^attachment; filename="report_injected_\.pdf"; filename\*=UTF-8''/);
});

// #16 – Validated core File attachment PDF preview policy (PHP)
checkMediaPhp(
    16,
    'wp_mem_media_evaluate_pdf_preview',
    'Valid core File PDF attachment with preview enabled, verified signature, and same-origin URL allows safe inline PDF preview.',
    {
        blockName: 'core/file',
        displayPreview: true,
        hasNativeEmbed: true,
        attachmentId: 42,
        isAttachment: true,
        canAccess: true,
        mimeType: 'application/pdf',
        fileExists: true,
        validPdfSignature: true,
        isSameOriginUrl: true,
        previewHeight: 720,
    },
    {
        allowed: true,
        display: 'inline-pdf',
        height: 720,
        reason: 'validated_pdf_attachment',
    },
);

checkMediaPhp(
    16,
    'wp_mem_media_evaluate_pdf_preview',
    'Disabling displayPreview keeps the PDF as a download link without an inline preview.',
    {
        blockName: 'core/file',
        displayPreview: false,
        hasNativeEmbed: false,
        attachmentId: 42,
        isAttachment: true,
        canAccess: true,
        mimeType: 'application/pdf',
        fileExists: true,
        validPdfSignature: true,
        isSameOriginUrl: true,
        previewHeight: 600,
    },
    {
        allowed: false,
        display: 'download-link',
        height: 600,
        reason: 'preview_disabled',
    },
);

checkMediaPhp(
    16,
    'wp_mem_media_evaluate_pdf_preview',
    'Unsupported non-PDF attachments (such as ZIP archives) are never promoted to inline previews.',
    {
        blockName: 'core/file',
        displayPreview: true,
        hasNativeEmbed: true,
        attachmentId: 43,
        isAttachment: true,
        canAccess: true,
        mimeType: 'application/zip',
        fileExists: true,
        validPdfSignature: false,
        isSameOriginUrl: true,
    },
    {
        allowed: false,
        display: 'download-link',
        height: 600,
        reason: 'unsupported_mime',
    },
);

checkMediaPhp(
    16,
    'wp_mem_media_evaluate_pdf_preview',
    'Denied private attachments are rejected from inline PDF preview.',
    {
        blockName: 'core/file',
        displayPreview: true,
        hasNativeEmbed: true,
        attachmentId: 44,
        isAttachment: true,
        canAccess: false,
        mimeType: 'application/pdf',
        fileExists: true,
        validPdfSignature: true,
        isSameOriginUrl: true,
    },
    {
        allowed: false,
        display: 'download-link',
        height: 600,
        reason: 'attachment_forbidden',
    },
);

checkMediaPhp(
    16,
    'wp_mem_media_evaluate_pdf_preview',
    'Arbitrary raw embeds, unvalidated external File URLs, and spoofed PDF files are rejected from inline preview.',
    {
        blockName: 'core/file',
        displayPreview: true,
        hasNativeEmbed: true,
        attachmentId: 0,
        isAttachment: false,
        canAccess: true,
        mimeType: 'application/pdf',
        fileExists: true,
        validPdfSignature: true,
        isSameOriginUrl: false,
    },
    {
        allowed: false,
        display: 'download-link',
        height: 600,
        reason: 'unvalidated_attachment',
    },
);

check(
    19,
    'validateTemplateFileBlock',
    'A core PDF File block with its default inline preview backed by an accessible PDF attachment passes template validation.',
    {
        block: {
            blockName: 'core/file',
            attrs: { id: 12, href: 'https://example.test/uploads/spec.pdf', displayPreview: true },
            innerHTML: '<div class="wp-block-file"><object class="wp-block-file__embed" data="https://example.test/uploads/spec.pdf" type="application/pdf" style="width:100%;height:600px" aria-label="Spec"></object><a href="https://example.test/uploads/spec.pdf">Spec</a></div>',
        },
        attachments: {
            12: { accessible: true, mimeType: 'application/pdf', url: 'https://example.test/uploads/spec.pdf' },
        },
    },
    { ok: true, error: null, displayPreview: true },
);

check(
    19,
    'validateTemplateFileBlock',
    'A PDF File block referencing an unavailable or unauthorized attachment fails with media-forbidden.',
    {
        block: {
            blockName: 'core/file',
            attrs: { id: 99, href: 'https://example.test/uploads/secret.pdf', displayPreview: true },
            innerHTML: '<div class="wp-block-file"><object class="wp-block-file__embed" data="https://example.test/uploads/secret.pdf" type="application/pdf"></object></div>',
        },
        attachments: {
            99: { accessible: false, mimeType: 'application/pdf', url: 'https://example.test/uploads/secret.pdf' },
        },
    },
    { ok: false, error: 'media-forbidden', displayPreview: false },
);

check(
    19,
    'validateTemplateFileBlock',
    'An arbitrary object embed pointing to an external URL or inside a non-file block fails with unsafe-markup.',
    {
        block: {
            blockName: 'core/file',
            attrs: { id: 12, href: 'https://example.test/uploads/spec.pdf', displayPreview: true },
            innerHTML: '<div class="wp-block-file"><object class="wp-block-file__embed" data="https://evil.invalid/payload.pdf" type="application/pdf"></object></div>',
        },
        attachments: {
            12: { accessible: true, mimeType: 'application/pdf', url: 'https://example.test/uploads/spec.pdf' },
        },
    },
    { ok: false, error: 'unsafe-markup', displayPreview: false },
);
