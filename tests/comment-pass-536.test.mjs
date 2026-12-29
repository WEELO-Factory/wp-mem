import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

import { sidebarRows } from '../src/admin/tree.mjs';
import { applyFormattedTextUpdate, mergeFormattedCollaborativeEdits } from '../src/collaboration/61.mjs';
import { applyMarkdownShortcut } from '../src/editing/8.mjs';
import { buildWorkspaceSidebar } from '../src/navigation/29.mjs';
import { manageWikiSections, setWikiPageSection } from '../src/navigation/38.mjs';
import { resolvePagePath } from '../src/pages/22.mjs';
import { getBacklinks } from '../src/pages/26.mjs';
import { importNotionZip } from '../src/portability/70.mjs';
import { importDocumentFile, parseInlineRuns } from '../src/portability/71.mjs';

const documentPhp = fileURLToPath(new URL('../includes/document.php', import.meta.url));
const mentionsPhp = fileURLToPath(new URL('../includes/features/66.php', import.meta.url));
const documentEditorJs = fileURLToPath(new URL('../assets/admin/document-editor.js', import.meta.url));

function runPhp(code, payload = {}) {
    const out = execFileSync('php', ['-r', code], {
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

test('#536 escaped task markers stay literal and never become checklist items', () => {
    const escaped = ['\\[] Task', '\\[ ] Task', '\\[x] Task', '\\- [ ] Task'];
    for (const text of escaped) {
        const result = applyMarkdownShortcut({
            blocks: [{ id: 'b1', type: 'paragraph', text }],
            activeBlockId: 'b1',
            history: [],
        });
        assert.equal(result.transformed, false, text);
        assert.deepEqual(result.blocks, [{ id: 'b1', type: 'paragraph', text }]);
        assert.deepEqual(result.history, []);
    }

    const transformed = applyMarkdownShortcut({
        blocks: [{ id: 'b1', type: 'paragraph', text: '- [ ] Task' }],
        activeBlockId: 'b1',
        history: [],
    });
    assert.equal(transformed.transformed, true);
    assert.equal(transformed.blocks[0].type, 'checklist');
});

test('#536 workspace hash routes create backlinks for reader and editor URLs', () => {
    const pages = [
        {
            id: 42,
            title: 'Target',
            path: '/target',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [],
        },
        {
            id: 43,
            title: 'Bare reader',
            path: '/bare-reader',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [{ id: 'b1', type: 'paragraph', segments: [{ type: 'link', text: 'Open', href: '#/read/42' }] }],
        },
        {
            id: 44,
            title: 'Slash reader',
            path: '/slash-reader',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [{ id: 'b2', type: 'paragraph', segments: [{ type: 'link', text: 'Open', href: '/#/read/42' }] }],
        },
        {
            id: 45,
            title: 'Admin editor',
            path: '/admin-editor',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [{
                id: 'b3',
                type: 'paragraph',
                segments: [{ type: 'link', text: 'Open', href: '/wp-admin/admin.php?page=wp-mem#/edit/42' }],
            }],
        },
        {
            id: 46,
            title: 'External hash',
            path: '/external-hash',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [{
                id: 'b4',
                type: 'paragraph',
                segments: [{ type: 'link', text: 'Open', href: 'https://example.org/#/read/42' }],
            }],
        },
    ];

    const backlinks = getBacklinks({
        targetPageId: 42,
        pages,
        viewer: { id: 'alice', role: 'editor' },
    });
    assert.deepEqual(
        backlinks.map((item) => item.pageId).sort((a, b) => a - b),
        [43, 44, 45],
    );
});

test('#536 unambiguous moved paths still create backlinks and ambiguous paths do not', () => {
    const pages = [
        {
            id: 12,
            title: 'API Spec',
            path: '/engineering/api-spec',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [],
        },
        {
            id: 13,
            title: 'Citation',
            path: '/notes/citation',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [{
                id: 'b1',
                type: 'paragraph',
                segments: [{ type: 'link', text: 'Old path', href: '/product/api-spec' }],
            }],
        },
        {
            id: 14,
            title: 'Ambiguous citation',
            path: '/notes/ambiguous',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [{
                id: 'b2',
                type: 'paragraph',
                segments: [{ type: 'link', text: 'Old path', href: '/product/overview' }],
            }],
        },
        {
            id: 15,
            title: 'Other overview',
            path: '/archive/overview',
            status: 'published',
            visibility: 'public',
            authorId: 'alice',
            allowedUserIds: [],
            blocks: [],
        },
    ];

    assert.deepEqual(
        getBacklinks({
            targetPageId: 12,
            pages,
            redirects: [{ fromPath: '/product/api-spec', toPath: '/engineering/api-spec', pageId: 12 }],
            viewer: { id: 'alice', role: 'editor' },
        }).map((item) => item.pageId),
        [13],
    );
    assert.deepEqual(
        getBacklinks({
            targetPageId: 12,
            pages,
            redirects: [
                { fromPath: '/product/overview', toPath: '/engineering/api-spec', pageId: 12 },
                { fromPath: '/product/overview', toPath: '/archive/overview', pageId: 15 },
            ],
            viewer: { id: 'alice', role: 'editor' },
        }).map((item) => item.pageId),
        [],
    );
});

test('#536 a live path wins over a recorded move of another page', () => {
    const result = resolvePagePath({
        pages: [
            { id: 20, title: 'Current Overview', slug: 'overview', parentId: null, path: '/product/overview', status: 'published' },
            { id: 22, title: 'Moved Overview', slug: 'overview', parentId: 21, path: '/archive/overview', status: 'published' },
        ],
        redirects: [{ fromPath: '/product/overview', toPath: '/archive/overview', pageId: 22 }],
        path: '/product/overview',
        viewer: { id: null, role: 'reader' },
    });
    assert.deepEqual(result, {
        ok: true,
        status: 200,
        redirected: false,
        pageId: 20,
        path: '/product/overview',
    });
});

test('#536 an unambiguous recorded move redirects in a single hop to the current path', () => {
    const result = resolvePagePath({
        pages: [
            { id: 22, title: 'Moved Overview', slug: 'overview', parentId: 21, path: '/archive/overview', status: 'published' },
        ],
        redirects: [{ fromPath: '/product/overview', toPath: '/archive/overview', pageId: 22 }],
        path: '/product/overview',
        viewer: { id: null, role: 'reader' },
    });
    assert.deepEqual(result, {
        ok: true,
        status: 301,
        redirected: true,
        hops: 1,
        pageId: 22,
        path: '/archive/overview',
    });
});

test('#536 saved expanded IDs drop pages the viewer can no longer read', () => {
    const sidebar = buildWorkspaceSidebar({
        viewerId: 'ben',
        activePageId: null,
        togglePageId: null,
        pages: [
            { id: 'page-ops', title: 'Operations', parentId: null, readers: ['ben'] },
            { id: 'page-runbook', title: 'Runbook', parentId: 'page-ops', readers: ['ben'] },
            { id: 'page-exec', title: 'Executive Plan', parentId: null, readers: ['alice'] },
        ],
        savedStates: { ben: { expandedIds: ['page-ops', 'page-exec'] } },
    });
    assert.deepEqual(sidebar.expandedIds, ['page-ops']);
});

test('#536 opening a nested page expands collapsed ancestors so the page stays visible', () => {
    const sidebar = buildWorkspaceSidebar({
        viewerId: 'alice',
        activePageId: 'page-rollout',
        togglePageId: null,
        pages: [
            { id: 'page-eng', title: 'Engineering', parentId: null, readers: ['alice'] },
            { id: 'page-q2', title: 'Q2 Launch', parentId: 'page-eng', readers: ['alice'] },
            { id: 'page-rollout', title: 'Rollout Checklist', parentId: 'page-q2', readers: ['alice'] },
        ],
        savedStates: { alice: { expandedIds: [] } },
    });
    assert.deepEqual(sidebar.expandedIds, ['page-eng', 'page-q2']);
    assert.equal(sidebar.nodes[0].expanded, true);
    assert.equal(sidebar.nodes[0].children[0].expanded, true);
    assert.equal(sidebar.nodes[0].children[0].children[0].id, 'page-rollout');
});

test('#536 an explicit expand or collapse toggle updates the saved tree', () => {
    const pages = [
        { id: 'page-eng', title: 'Engineering', parentId: null, readers: ['alice'] },
        { id: 'page-api', title: 'API Guide', parentId: 'page-eng', readers: ['alice'] },
    ];
    const collapsed = buildWorkspaceSidebar({
        viewerId: 'alice',
        activePageId: null,
        togglePageId: 'page-eng',
        pages,
        savedStates: { alice: { expandedIds: ['page-eng'] } },
    });
    assert.deepEqual(collapsed.expandedIds, []);
    assert.equal(collapsed.nodes[0].expanded, false);

    const expanded = buildWorkspaceSidebar({
        viewerId: 'alice',
        activePageId: null,
        togglePageId: 'page-eng',
        pages,
        savedStates: { alice: { expandedIds: [] } },
    });
    assert.deepEqual(expanded.expandedIds, ['page-eng']);
    assert.equal(expanded.nodes[0].children[0].id, 'page-api');
});

test('#536 parent cycles stay reachable as top-level sidebar rows', () => {
    const rows = sidebarRows({
        pages: [
            { id: 1, title: 'A', parent: 2 },
            { id: 2, title: 'B', parent: 1 },
            { id: 3, title: 'C', parent: 3 },
        ],
        current: null,
        expanded: [1, 2, 3],
    });
    assert.deepEqual(
        rows.map((row) => row.id).sort((a, b) => Number(a) - Number(b)),
        [1, 2, 3],
    );
});

test('#536 removing a wiki section leaves nested wiki homes untouched', () => {
    const pages = [
        {
            id: 'handbook',
            title: 'Handbook',
            parentId: null,
            wikiHome: true,
            wikiSections: [{ key: 'guides', label: 'Guides' }],
            wikiCategory: null,
            readers: ['alice'],
            editors: ['alice'],
        },
        {
            id: 'outer-guide',
            title: 'Outer Guide',
            parentId: 'handbook',
            wikiCategory: 'guide',
            wikiSectionHome: 'handbook',
            readers: ['alice'],
            editors: ['alice'],
        },
        {
            id: 'nested-home',
            title: 'Nested Wiki',
            parentId: 'handbook',
            wikiHome: true,
            wikiSections: [{ key: 'guides', label: 'Guides' }],
            readers: ['alice'],
            editors: ['alice'],
        },
        {
            id: 'nested-guide',
            title: 'Nested Guide',
            parentId: 'nested-home',
            wikiCategory: 'guide',
            wikiSectionHome: 'nested-home',
            readers: ['alice'],
            editors: ['alice'],
        },
    ];

    const removed = manageWikiSections({
        actorId: 'alice',
        rootPageId: 'handbook',
        action: 'remove',
        sectionKey: 'guides',
        pages,
    });
    assert.equal(removed.ok, true);
    const byId = new Map(removed.pages.map((page) => [page.id, page]));
    assert.equal(byId.get('outer-guide').wikiCategory, null);
    assert.equal(byId.get('nested-guide').wikiCategory, 'guide');
    assert.equal(byId.get('nested-guide').wikiSectionHome, 'nested-home');
});

test('#536 assigning a wiki section uses the nearest owning wiki home', () => {
    const pages = [
        {
            id: 'handbook',
            title: 'Handbook',
            parentId: null,
            wikiHome: true,
            wikiSections: [{ key: 'guides', label: 'Guides' }],
            readers: ['alice'],
            editors: ['alice'],
        },
        {
            id: 'nested-home',
            title: 'Nested Wiki',
            parentId: 'handbook',
            wikiHome: true,
            wikiSections: [{ key: 'policies', label: 'Policies' }],
            readers: ['alice'],
            editors: ['alice'],
        },
        {
            id: 'nested-page',
            title: 'Nested Page',
            parentId: 'nested-home',
            readers: ['alice'],
            editors: ['alice'],
        },
    ];

    const assigned = setWikiPageSection({
        actorId: 'alice',
        pageId: 'nested-page',
        section: 'policies',
        pages,
    });
    assert.equal(assigned.ok, true);
    assert.equal(assigned.page.wikiSectionHome, 'nested-home');
    assert.equal(assigned.page.wikiCategory, 'policy');

    const rejected = setWikiPageSection({
        actorId: 'alice',
        pageId: 'nested-page',
        section: 'guides',
        pages,
    });
    assert.equal(rejected.ok, false);
    assert.equal(rejected.error, 'invalid_section');
});

test('#536 escaped Markdown punctuation stays literal in imported runs', () => {
    assert.deepEqual(parseInlineRuns('\\*not italic\\* and \\[not a link\\]'), [
        { text: '*not italic* and [not a link]' },
    ]);
});

test('#536 Markdown paragraphs gather consecutive lines until a blank line or block opener', () => {
    const imported = importDocumentFile({
        fileName: 'notes.md',
        mimeType: 'text/markdown',
        content: 'First line\nstill the same paragraph\n\n# Heading\nAfter heading',
    });
    assert.equal(imported.error, null);
    assert.deepEqual(imported.blocks, [
        { type: 'paragraph', runs: [{ text: 'First line still the same paragraph' }] },
        { type: 'heading', level: 1, text: 'Heading' },
        { type: 'paragraph', runs: [{ text: 'After heading' }] },
    ]);
});

test('#536 Notion import leaves links inside fenced blocks and inline code unchanged', () => {
    const imported = importNotionZip({
        archiveName: 'code-examples.zip',
        entries: [
            {
                path: 'Guide.md',
                type: 'markdown',
                content: [
                    'See [Guide](Guide.md).',
                    '',
                    '```',
                    'See [Guide](Guide.md).',
                    '```',
                    '',
                    'Inline `[Guide](Guide.md)` stays literal.',
                ].join('\n'),
            },
        ],
    });
    assert.equal(imported.pages.length, 1);
    const content = imported.pages[0].content;
    assert.match(content, /See \[Guide\]\(\/pages\/guide\)/);
    assert.match(content, /```\nSee \[Guide\]\(Guide\.md\)\.\n```/);
    assert.match(content, /`\[Guide\]\(Guide\.md\)`/);
});

test('#536 an edit strictly after a formatted span leaves that span unchanged', () => {
    const html = applyFormattedTextUpdate(
        'Launch <strong>plan</strong> today',
        'Launch plan today!',
    );
    assert.equal(html, 'Launch <strong>plan</strong> today!');
});

test('#536 replacing text across both edges of a formatted span drops that formatting', () => {
    const html = applyFormattedTextUpdate(
        'Launch <strong>plan</strong> today',
        'LaunchXdraftYtoday',
    );
    assert.equal(html, 'LaunchXdraftYtoday');
});

test('#536 concurrent edits on opposite sides of inline formatting keep the formatted span', () => {
    const merged = mergeFormattedCollaborativeEdits({
        baseRevision: 1,
        blocks: [{ id: 'blk', kind: 'p', html: 'Launch <strong>plan</strong> today' }],
        operations: [
            {
                id: 'op-1',
                sessionId: 'sess-a',
                baseRevision: 1,
                timestamp: '2026-06-14T11:00:01Z',
                blockId: 'blk',
                type: 'insert',
                index: 0,
                text: 'Q4 ',
            },
            {
                id: 'op-2',
                sessionId: 'sess-b',
                baseRevision: 1,
                timestamp: '2026-06-14T11:00:02Z',
                blockId: 'blk',
                type: 'insert',
                index: 17,
                text: '!',
            },
        ],
    });
    assert.equal(merged.blocks[0].html, 'Q4 Launch <strong>plan</strong> today!');
    assert.deepEqual(merged.conflicts, []);
});

test('#536 safe document colors accept hex, preset variables, bounded rgb/hsl, and named colors', () => {
    const result = runPhp(`
        define('ABSPATH', '/tmp/');
        function add_action() {}
        function add_filter() {}
        require ${JSON.stringify(documentPhp)};
        $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($input['values'] as $value) {
            $out[$value] = wp_mem_document_is_safe_color_value($value);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
    `, {
        values: [
            '#0af',
            '#0af8',
            '#00aaff',
            '#00aaff80',
            'var(--wp--preset--color--vivid-red)',
            'rgb(12, 34, 56)',
            'rgba(12, 34, 56, 0.5)',
            'rgb(12 34 56 / 50%)',
            'hsl(120, 50%, 40%)',
            'hsla(120, 50%, 40%, 0.4)',
            'rebeccapurple',
            'transparent',
            'var(--wp--preset--color--vivid-red, #fff)',
            'rgb(12, 34)',
            'expression(alert(1))',
            'url(https://evil.invalid)',
        ],
    });

    for (const value of [
        '#0af',
        '#0af8',
        '#00aaff',
        '#00aaff80',
        'var(--wp--preset--color--vivid-red)',
        'rgb(12, 34, 56)',
        'rgba(12, 34, 56, 0.5)',
        'rgb(12 34 56 / 50%)',
        'hsl(120, 50%, 40%)',
        'hsla(120, 50%, 40%, 0.4)',
        'rebeccapurple',
        'transparent',
    ]) {
        assert.equal(result[value], true, value);
    }
    for (const value of [
        'var(--wp--preset--color--vivid-red, #fff)',
        'rgb(12, 34)',
        'expression(alert(1))',
        'url(https://evil.invalid)',
    ]) {
        assert.equal(result[value], false, value);
    }
});

test('#536 a partial date prefix with a trailing space still suggests matching multiword dates', () => {
    const result = runPhp(`
        define('ABSPATH', '/tmp/');
        function add_action() {}
        function add_filter() {}
        function apply_filters($tag, $value) { return $value; }
        function __($text) { return $text; }
        function sanitize_text_field($text) { return trim(preg_replace('/[\r\n\t ]+/', ' ', (string) $text)); }
        function sanitize_key($text) { return strtolower(preg_replace('/[^a-z0-9_\\-]/', '', (string) $text)); }
        function absint($value) { return abs((int) $value); }
        function get_current_user_id() { return 1; }
        function user_can($id, $cap) { return true; }
        function current_user_can($cap) { return true; }
        function get_current_blog_id() { return 1; }
        function wp_date($format) { return '2026-12-21'; }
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
        class WP_REST_Request {
            public function __construct(public array $params) {}
            public function get_param($key) { return $this->params[$key] ?? null; }
        }
        class WP_User_Query {
            public function __construct($args) {}
            public function get_results() { return []; }
        }
        class WP_Query {
            public $posts = [];
            public function __construct($args) {}
        }
        class WP_User {}
        class WP_Post {}
        require ${JSON.stringify(mentionsPhp)};
        $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $hints = [];
        foreach ($input['queries'] as $query) {
            $response = wp_mem_mentions_rest_suggest(new WP_REST_Request([
                'q' => $query,
                'today' => $input['today'],
            ]));
            $hints[$query] = array_values(array_filter(array_column($response['suggestions'], 'hint')));
        }
        echo json_encode($hints, JSON_THROW_ON_ERROR);
    `, { queries: ['next ', 'next m', 'next m '], today: '2026-12-21' });

    assert.ok(result['next '].includes('Next week'));
    assert.ok(result['next '].includes('Next Monday'));
    assert.deepEqual(result['next m'], ['Next Monday']);
    assert.deepEqual(result['next m '], []);
});

test('#536 confirming discard suppresses a duplicate native beforeunload prompt', () => {
    const listeners = { beforeunload: [], message: [] };
    const posted = [];
    const ctx = {
        URLSearchParams,
        WeakSet,
        document: {
            readyState: 'complete',
            body: {},
            documentElement: {},
            addEventListener() {},
            querySelectorAll() { return []; },
            getElementById() { return null; },
        },
        location: { origin: 'https://workspace.invalid', search: '?post=7&wp_mem_embed=1' },
        parent: {
            postMessage(msg) { posted.push(msg); },
        },
        addEventListener(type, fn) {
            if (!listeners[type]) listeners[type] = [];
            listeners[type].push(fn);
        },
        setInterval: () => 1,
        clearInterval() {},
        onbeforeunload: () => {},
    };
    ctx.window = ctx;
    ctx.document.defaultView = ctx;
    runInNewContext(readFileSync(documentEditorJs, 'utf8'), ctx);

    assert.equal(listeners.beforeunload.length, 1);
    let stopped = false;
    listeners.beforeunload[0]({
        stopImmediatePropagation() { stopped = true; },
    });
    assert.equal(stopped, false);

    listeners.message[0]({
        origin: 'https://workspace.invalid',
        source: ctx.parent,
        data: { type: 'wp-mem:workspace', command: 'allow-unload' },
    });
    listeners.beforeunload[0]({
        stopImmediatePropagation() { stopped = true; },
    });
    assert.equal(stopped, true);
    assert.equal(ctx.onbeforeunload, null);
});

function bootClassicEditor({ search, postId }) {
    const posted = [];
    const timers = [];
    const form = {
        querySelector() { return {}; },
        appendChild() {},
        addEventListener() {},
    };
    const elements = {
        post: form,
        title: { value: 'Launch notes', addEventListener() {} },
        content: { value: '', addEventListener() {} },
        post_ID: { value: String(postId) },
    };
    const ctx = {
        URLSearchParams,
        WeakSet,
        document: {
            readyState: 'complete',
            body: {},
            documentElement: {},
            addEventListener() {},
            querySelectorAll() { return []; },
            getElementById(id) { return elements[id] || null; },
            createElement() { return { type: '', name: '', value: '' }; },
        },
        location: { origin: 'https://workspace.invalid', search },
        parent: {
            postMessage(msg) { posted.push(msg); },
        },
        addEventListener() {},
        setInterval(fn) { timers.push(fn); return timers.length; },
        clearInterval() {},
        wpMemHelpers: {
            postToParent(msg) {
                posted.push(msg);
                return true;
            },
        },
    };
    ctx.window = ctx;
    ctx.document.defaultView = ctx;
    runInNewContext(readFileSync(documentEditorJs, 'utf8'), ctx);
    for (let i = 0; i < 30; i += 1) {
        timers[0]();
    }
    return posted.filter((msg) => msg.event === 'saved');
}

test('#536 a classic editor reload with any message query reports the page as saved', () => {
    const saved = {
        type: 'wp-mem:editor',
        event: 'saved',
        postId: 7,
        title: 'Launch notes',
        status: '',
        isDirty: false,
        isSaving: false,
    };
    assert.deepEqual(
        JSON.parse(JSON.stringify(bootClassicEditor({ search: '?post=7&message=1', postId: 7 }))),
        [saved],
    );
    assert.deepEqual(
        JSON.parse(JSON.stringify(bootClassicEditor({ search: '?post=7&message=99', postId: 7 }))),
        [saved],
    );
    assert.deepEqual(bootClassicEditor({ search: '?post=7', postId: 7 }), []);
    assert.deepEqual(bootClassicEditor({ search: '?message=1', postId: 0 }), []);
});
