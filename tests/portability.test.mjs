import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { casesFor } from './support/unit.mjs';

import notionSample from './support/notion-export.json' with { type: 'json' };

const check = casesFor('portability');
const transferPhp = fileURLToPath(new URL('../includes/transfer.php', import.meta.url));

function runTransferPhp(snippet, payload = {}) {
    const script = `
        define('ABSPATH', dirname($argv[1]) . '/');
        if (!defined('DAY_IN_SECONDS')) define('DAY_IN_SECONDS', 86400);
        if (!defined('WP_MEM_DOCUMENT_TYPES')) define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        if (!defined('UPLOAD_ERR_OK')) define('UPLOAD_ERR_OK', 0);
        if (!defined('UPLOAD_ERR_NO_FILE')) define('UPLOAD_ERR_NO_FILE', 4);
        if (!defined('UPLOAD_ERR_INI_SIZE')) define('UPLOAD_ERR_INI_SIZE', 1);
        if (!defined('UPLOAD_ERR_FORM_SIZE')) define('UPLOAD_ERR_FORM_SIZE', 2);

        class WP_Error {
            public string $code;
            public string $message;
            public $data;
            public function __construct($code = '', $message = '', $data = '') {
                $this->code = (string) $code;
                $this->message = (string) $message;
                $this->data = $data;
            }
            public function get_error_code() { return $this->code; }
            public function get_error_message() { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
        class WP_Post {
            public int $ID = 0;
            public string $post_type = 'page';
            public string $post_title = '';
            public string $post_content = '';
            public string $post_status = 'draft';
            public int $post_parent = 0;
            public int $menu_order = 0;
            public int $post_author = 1;
            public string $post_password = '';
            public function __construct(array $props = []) {
                foreach ($props as $k => $v) {
                    $this->$k = $v;
                }
            }
        }
        class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; }
        class WP_REST_Request {
            private array $params;
            private array $files;
            public function __construct(array $params = [], array $files = []) {
                $this->params = $params;
                $this->files = $files;
            }
            public function get_param($key) { return $this->params[$key] ?? null; }
            public function get_file_params() { return $this->files; }
        }

        $GLOBALS['wp_mem_test_user_id'] = 1;
        $GLOBALS['wp_mem_test_caps'] = ['read', 'edit_pages', 'publish_pages', 'upload_files', 'edit_post'];
        $GLOBALS['wp_mem_test_posts'] = [];
        $GLOBALS['wp_mem_test_meta'] = [];
        $GLOBALS['wp_mem_test_attachments'] = [];
        $GLOBALS['wp_mem_test_next_id'] = 100;

        function add_action() {}
        function add_filter() {}
        function register_rest_route() {}
        function post_type_exists() { return true; }
        function __($text) { return (string) $text; }
        function is_wp_error($v) { return $v instanceof WP_Error; }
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
        function is_user_logged_in() { return $GLOBALS['wp_mem_test_user_id'] > 0; }
        function get_current_user_id() { return (int) $GLOBALS['wp_mem_test_user_id']; }
        function current_user_can($cap, ...$args) {
            if ($cap === 'edit_post' && isset($args[0])) {
                $denied = $GLOBALS['wp_mem_test_denied_edit_posts'] ?? [];
                if (in_array((int) $args[0], $denied, true)) return false;
            }
            return in_array($cap, $GLOBALS['wp_mem_test_caps'], true);
        }
        function wp_basename($path) { return basename((string) $path); }
        function sanitize_file_name($name) { return preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $name); }
        function sanitize_key($key) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $key)); }
        function sanitize_text_field($str) { return trim(preg_replace('/[\\r\\n\\t ]+/', ' ', strip_tags((string) $str))); }
        function sanitize_textarea_field($str) { return trim(strip_tags((string) $str)); }
        function wp_strip_all_tags($str) { return strip_tags((string) $str); }
        function wp_kses_post($html) { return (string) $html; }
        function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
        function esc_url($url, $protocols = null) {
            $url = trim((string) $url);
            if ($url === '') return '';
            if (is_array($protocols)) {
                $scheme = parse_url($url, PHP_URL_SCHEME);
                if ($scheme !== null && !in_array(strtolower($scheme), $protocols, true)) return '';
            }
            return $url;
        }
        function wp_parse_url($url, $component = -1) { return parse_url((string) $url, $component); }
        function size_format($bytes) { return (string) $bytes . ' B'; }
        function wp_slash($value) {
            if (is_array($value)) return array_map('wp_slash', $value);
            return is_string($value) ? addslashes($value) : $value;
        }
        function wp_unslash($value) {
            if (is_array($value)) return array_map('wp_unslash', $value);
            return is_string($value) ? stripslashes($value) : $value;
        }
        function wp_mem_entry_workspace_url() { return 'http://example.test/workspace/'; }
        function wp_tempnam($filename = '') { return tempnam(sys_get_temp_dir(), 'wpmem-u-'); }
        function wp_delete_file($file) { if (file_exists($file)) @unlink($file); }
        function media_handle_sideload($file_array, $post_id = 0) {
            $id = ++$GLOBALS['wp_mem_test_next_id'];
            $url = 'http://example.test/wp-content/uploads/' . $id . '-' . $file_array['name'];
            $GLOBALS['wp_mem_test_attachments'][$id] = [
                'id' => $id,
                'parent' => (int) $post_id,
                'name' => $file_array['name'],
                'type' => $file_array['type'],
                'bytes_b64' => base64_encode((string) file_get_contents($file_array['tmp_name'])),
                'url' => $url,
            ];
            return $id;
        }
        function wp_get_attachment_url($id) { return $GLOBALS['wp_mem_test_attachments'][$id]['url'] ?? ''; }
        function wp_insert_post($data, $wp_error = false) {
            $data = wp_unslash($data);
            $id = ++$GLOBALS['wp_mem_test_next_id'];
            $data['ID'] = $id;
            $GLOBALS['wp_mem_test_posts'][$id] = new WP_Post($data);
            return $id;
        }
        function wp_update_post($data) {
            $data = wp_unslash($data);
            $id = (int) ($data['ID'] ?? 0);
            if (!isset($GLOBALS['wp_mem_test_posts'][$id])) return 0;
            foreach ($data as $k => $v) {
                if ($k !== 'ID') $GLOBALS['wp_mem_test_posts'][$id]->$k = $v;
            }
            return $id;
        }
        function get_post($post) {
            if ($post instanceof WP_Post) return $post;
            return $GLOBALS['wp_mem_test_posts'][(int) $post] ?? null;
        }
        function update_post_meta($id, $key, $value) { $GLOBALS['wp_mem_test_meta'][(int) $id][$key] = wp_unslash($value); return true; }
        function get_post_meta($id, $key, $single = false) { return $GLOBALS['wp_mem_test_meta'][(int) $id][$key] ?? ''; }
        function delete_post_meta($id, $key) { unset($GLOBALS['wp_mem_test_meta'][(int) $id][$key]); return true; }
        function wp_check_invalid_utf8($s) { return (string) $s; }
        function wp_json_encode($data) { return json_encode($data); }
        function sanitize_title($title) {
            $slug = strtolower(trim((string) $title));
            $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
            return trim((string) $slug, '-');
        }

        function build_test_zip(array $entries): string {
            $tmp = tempnam(sys_get_temp_dir(), 'wpmem-zip-unit-');
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Failed to create zip');
            }
            foreach ($entries as $entry) {
                $raw = isset($entry['base64']) ? base64_decode($entry['base64']) : (string) ($entry['content'] ?? '');
                $zip->addFromString($entry['path'], $raw);
                if (!empty($entry['symlink']) && method_exists($zip, 'setExternalAttributesName')) {
                    $zip->setExternalAttributesName($entry['path'], ZipArchive::OPSYS_UNIX, 0120777 << 16);
                }
            }
            $zip->close();
            return $tmp;
        }

        $payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (!empty($payload['defineLimits'])) {
            define('WP_MEM_TRANSFER_MAX_ZIP_ENTRY_BYTES', 500);
            define('WP_MEM_TRANSFER_MAX_ZIP_UNCOMPRESSED', 1000);
        }
        require dirname($argv[1]) . '/../tests/support/core-serialize-block.php';
        require $argv[1];
        ${snippet}
    `;
    const out = execFileSync('php', ['-r', script, transferPhp], {
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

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

check(
    70,
    'importNotionZip',
    'Importing a modern Notion export with stripped companion folders, _all CSV duplicate, and database row pages preserves three nested pages, one database, and both assets without warnings.',
    {
        archiveName: 'atlas.zip',
        entries: [
            {
                path: 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md',
                type: 'markdown',
                content:
                    '# WMQA19 Atlas\n\nProject briefing and decisions\n\n# Release plan\n\n[Atlas Tasks](WMQA19%20Atlas/Atlas%20Tasks%20feed0000000000000000000000000006.csv)\n\n[WMQA19 Review](WMQA19%20Atlas/WMQA19%20Review%20feed0000000000000000000000000004.md)',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006.csv',
                type: 'csv',
                content: '\uFEFFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006_all.csv',
                type: 'csv',
                content: '\uFEFFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md',
                type: 'markdown',
                content:
                    '# WMQA19 Review\n\nAtlas launch review and open questions.\n\n[WMQA19 Schedule](WMQA19%20Review/WMQA19%20Schedule%20feed0000000000000000000000000005.md)',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links feed0000000000000000000000000001.md',
                type: 'markdown',
                content: '# Verify links\n\nStatus: Not started\nStatus 1: Not started',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Check permissions feed0000000000000000000000000002.md',
                type: 'markdown',
                content: '# Check permissions\n\nStatus: Not started\nStatus 1: Not started',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule feed0000000000000000000000000005.md',
                type: 'markdown',
                content:
                    '# WMQA19 Schedule\n\nMilestones and links\n\n![atlas.png](WMQA19%20Schedule/atlas.png)\n\n[brief.pdf](WMQA19%20Schedule/brief.pdf)',
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/atlas.png',
                type: 'asset',
                mimeType: 'image/png',
                sizeBytes: 68,
            },
            {
                path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/brief.pdf',
                type: 'asset',
                mimeType: 'application/pdf',
                sizeBytes: 303,
            },
        ],
    },
    {
        pages: [
            {
                slug: 'private-shared/wmqa19-atlas',
                title: 'WMQA19 Atlas',
                parentSlug: 'private-shared',
                content:
                    '# WMQA19 Atlas\n\nProject briefing and decisions\n\n# Release plan\n\n[Atlas Tasks](/databases/private-shared/wmqa19-atlas/atlas-tasks)\n\n[WMQA19 Review](/pages/private-shared/wmqa19-atlas/wmqa19-review)',
            },
            {
                slug: 'private-shared/wmqa19-atlas/wmqa19-review',
                title: 'WMQA19 Review',
                parentSlug: 'private-shared/wmqa19-atlas',
                content:
                    '# WMQA19 Review\n\nAtlas launch review and open questions.\n\n[WMQA19 Schedule](/pages/private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule)',
            },
            {
                slug: 'private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule',
                title: 'WMQA19 Schedule',
                parentSlug: 'private-shared/wmqa19-atlas/wmqa19-review',
                content:
                    '# WMQA19 Schedule\n\nMilestones and links\n\n![atlas.png](/assets/private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule/atlas.png)\n\n[brief.pdf](/assets/private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule/brief.pdf)',
            },
        ],
        databases: [
            {
                slug: 'private-shared/wmqa19-atlas/atlas-tasks',
                title: 'Atlas Tasks',
                parentSlug: 'private-shared/wmqa19-atlas',
                columns: ['Name', 'Status', 'Status 1'],
                records: [
                    { Name: 'Check permissions', Status: 'Not started', 'Status 1': 'Not started' },
                    { Name: 'Verify links', Status: 'Not started', 'Status 1': 'Not started' },
                ],
            },
        ],
        assets: [
            {
                path: '/assets/private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule/atlas.png',
                fileName: 'atlas.png',
                mimeType: 'image/png',
                sizeBytes: 68,
                ownerSlug: 'private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule',
            },
            {
                path: '/assets/private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule/brief.pdf',
                fileName: 'brief.pdf',
                mimeType: 'application/pdf',
                sizeBytes: 303,
                ownerSlug: 'private-shared/wmqa19-atlas/wmqa19-review/wmqa19-schedule',
            },
        ],
        warnings: [],
    },
);

const UNIT_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=';
const UNIT_PDF_B64 = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n170\n%%EOF\n',
).toString('base64');

test('#70 WordPress importer restores real Notion export hierarchy, deduplicates _all CSV and task rows, strips duplicate title H1s, and attaches assets consistently across preview and import', () => {
    const entries = [
        {
            path: 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md',
            content:
                '# WMQA19 Atlas\n\nProject briefing and decisions\n\n# Release plan\n\n[Atlas Tasks](WMQA19%20Atlas/Atlas%20Tasks%20feed0000000000000000000000000006.csv)\n\n[WMQA19 Review](WMQA19%20Atlas/WMQA19%20Review%20feed0000000000000000000000000004.md)',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006.csv',
            content: '\uFEFFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006_all.csv',
            content: '\uFEFFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md',
            content:
                '# WMQA19 Review\n\nAtlas launch review and open questions.\n\n[WMQA19 Schedule](WMQA19%20Review/WMQA19%20Schedule%20feed0000000000000000000000000005.md)',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links feed0000000000000000000000000001.md',
            content: '# Verify links\n\nStatus: Not started\nStatus 1: Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Check permissions feed0000000000000000000000000002.md',
            content: '# Check permissions\n\nStatus: Not started\nStatus 1: Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule feed0000000000000000000000000005.md',
            content:
                '# WMQA19 Schedule\n\nMilestones and links\n\n![atlas.png](WMQA19%20Schedule/atlas.png)\n\n[brief.pdf](WMQA19%20Schedule/brief.pdf)',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/atlas.png',
            base64: UNIT_PNG_B64,
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/brief.pdf',
            base64: UNIT_PDF_B64,
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'atlas.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($req);
            $imported = wp_mem_transfer_rest_import($req);
            $posts = [];
            foreach ($GLOBALS['wp_mem_test_posts'] as $id => $post) {
                $posts[$id] = [
                    'id' => $post->ID,
                    'type' => $post->post_type,
                    'title' => $post->post_title,
                    'parent' => (int) $post->post_parent,
                    'content' => $post->post_content,
                    'db' => (int) get_post_meta($id, '_wp_mem_db', true),
                ];
            }
            echo json_encode([
                'preview' => $preview,
                'imported' => $imported,
                'posts' => $posts,
                'attachments' => $GLOBALS['wp_mem_test_attachments'],
            ]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    assert.equal(out.preview.pages.length, 3);
    assert.equal(out.preview.databases.length, 1);
    assert.equal(out.preview.databases[0].title, 'Atlas Tasks');
    assert.equal(out.preview.databases[0].rowCount, 2);
    assert.equal(out.preview.assets.length, 2);
    assert.deepStrictEqual(out.preview.warnings, []);
    assert.deepStrictEqual(
        out.preview.pages.map((p) => [p.title, p.parentPath]),
        [
            ['WMQA19 Atlas', null],
            ['WMQA19 Review', 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md'],
            ['WMQA19 Schedule', 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md'],
        ],
    );

    assert.equal(out.imported.pages.length, 3);
    assert.equal(out.imported.databases.length, 1);
    assert.equal(out.imported.databases[0].title, 'Atlas Tasks');
    assert.equal(out.imported.databases[0].importedCount, 2);
    assert.equal(out.imported.assets.length, 2);
    assert.deepStrictEqual(out.imported.warnings, []);

    const byTitle = Object.fromEntries(out.imported.pages.map((p) => [p.title, p]));
    const atlas = out.posts[byTitle['WMQA19 Atlas'].id];
    const review = out.posts[byTitle['WMQA19 Review'].id];
    const schedule = out.posts[byTitle['WMQA19 Schedule'].id];
    const dbId = out.imported.databases[0].id;

    assert.deepStrictEqual([atlas.parent, review.parent, schedule.parent], [0, atlas.id, review.id]);
    assert.equal(out.posts[dbId].parent, atlas.id);

    const recordTitles = Object.values(out.posts)
        .filter((p) => p.type === 'wp_mem_record' && p.db === dbId)
        .map((p) => p.title)
        .sort();
    assert.deepStrictEqual(recordTitles, ['Check permissions', 'Verify links']);

    assert.ok(!atlas.content.includes('>WMQA19 Atlas</h1>'), 'Atlas must not duplicate its page title H1');
    assert.ok(atlas.content.includes('>Release plan</h1>'), 'Atlas must keep secondary H1 heading');
    assert.ok(atlas.content.includes('#/database/' + dbId), 'Atlas links to Atlas Tasks database');
    assert.ok(atlas.content.includes('#/read/' + review.id), 'Atlas links to WMQA19 Review');
    assert.ok(!review.content.includes('>WMQA19 Review</h1>'), 'Review must not duplicate its page title H1');
    assert.ok(review.content.includes('#/read/' + schedule.id), 'Review links to WMQA19 Schedule');
    assert.ok(!schedule.content.includes('>WMQA19 Schedule</h1>'), 'Schedule must not duplicate its page title H1');

    const attParents = Object.values(out.attachments).map((a) => a.parent);
    assert.deepStrictEqual(attParents, [schedule.id, schedule.id]);
    for (const asset of out.imported.assets) {
        assert.ok(schedule.content.includes(asset.url), `Schedule references sideloaded asset ${asset.fileName}`);
    }
});

test('#70 WordPress importer uses fuller _all CSV rows, preserves task row body content, and resolves links to _all CSV and row pages', () => {
    const entries = [
        {
            path: 'Hub aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md',
            content:
                '# Hub\n\nSee [All Tasks](Hub/Tasks%20bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb_all.csv) and [Task B](Hub/Tasks/Task%20B%20dddddddddddddddddddddddddddddddd.md).',
        },
        {
            path: 'Hub/Tasks bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.csv',
            content: 'Name,Status\nTask A,Open\n',
        },
        {
            path: 'Hub/Tasks bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb_all.csv',
            content: 'Name,Status,Priority\nTask A,Open,High\nTask B,Done,Low\n',
        },
        {
            path: 'Hub/Tasks/Task A cccccccccccccccccccccccccccccccc.md',
            content: '# Task A\n\nStatus: Open\nPriority: High\n',
        },
        {
            path: 'Hub/Tasks/Task B dddddddddddddddddddddddddddddddd.md',
            content: '# Task B\n\nStatus: Done\nPriority: Low\n\nFollow up on [Hub](../../Hub%20aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md).\n',
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'filtered.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($req);
            $imported = wp_mem_transfer_rest_import($req);
            $posts = [];
            foreach ($GLOBALS['wp_mem_test_posts'] as $id => $post) {
                $posts[$id] = [
                    'id' => $post->ID,
                    'type' => $post->post_type,
                    'title' => $post->post_title,
                    'content' => $post->post_content,
                    'db' => (int) get_post_meta($id, '_wp_mem_db', true),
                ];
            }
            echo json_encode(['preview' => $preview, 'imported' => $imported, 'posts' => $posts]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    assert.equal(out.preview.pages.length, 1);
    assert.equal(out.preview.databases.length, 1);
    assert.equal(out.preview.databases[0].rowCount, 2);
    assert.deepStrictEqual(out.preview.databases[0].columns, ['Name', 'Status', 'Priority']);
    assert.deepStrictEqual(out.preview.warnings, []);

    assert.equal(out.imported.pages.length, 1);
    assert.equal(out.imported.databases.length, 1);
    assert.equal(out.imported.databases[0].importedCount, 2);
    assert.deepStrictEqual(out.imported.warnings, []);

    const hub = out.posts[out.imported.pages[0].id];
    const dbId = out.imported.databases[0].id;
    const records = Object.values(out.posts).filter((p) => p.type === 'wp_mem_record' && p.db === dbId);
    const taskA = records.find((r) => r.title === 'Task A');
    const taskB = records.find((r) => r.title === 'Task B');

    assert.ok(taskA && taskB, 'Both records from _all.csv must be imported');
    assert.equal(taskA.content, '', 'Property-only task row should not duplicate metadata into body');
    assert.ok(taskB.content.includes('Follow up on'), 'Task B body text must be preserved');
    assert.ok(taskB.content.includes('#/read/' + hub.id), 'Task B link to Hub must be rewritten');
    assert.ok(!taskB.content.includes('Status: Done'), 'Task B property lines should not duplicate into body');
    assert.ok(hub.content.includes('#/database/' + dbId), 'Link to _all.csv resolves to database');
    assert.ok(hub.content.includes('#/read/' + taskB.id), 'Link to row Markdown resolves to record page');
});

test('#70 WordPress importer keeps same-name sibling pages distinct, disambiguates linked children, and warns on ambiguous folders without breaking external links', () => {
    const entries = [
        {
            path: 'Notes 11111111111111111111111111111111.md',
            content: '# Notes\n\nAlpha notes with [Linked Child](Notes/Linked%20Child%2044444444444444444444444444444444.md).',
        },
        {
            path: 'Notes 22222222222222222222222222222222.md',
            content: '# Notes\n\nBeta notes.',
        },
        {
            path: 'Notes/Linked Child 44444444444444444444444444444444.md',
            content: '# Linked Child\n\nBelongs to Alpha.',
        },
        {
            path: 'Notes/Orphan Child 55555555555555555555555555555555.md',
            content: '# Orphan Child\n\nNot linked by either sibling.',
        },
        {
            path: 'Index 33333333333333333333333333333333.md',
            content:
                '# Index\n\n- [Alpha](Notes%2011111111111111111111111111111111.md)\n- [Beta](Notes%2022222222222222222222222222222222.md)\n- [Docs](https://wordpress.org/documentation/)',
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'siblings.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($req);
            $imported = wp_mem_transfer_rest_import($req);
            $posts = [];
            foreach ($GLOBALS['wp_mem_test_posts'] as $id => $post) {
                $posts[$id] = ['id' => $post->ID, 'parent' => (int) $post->post_parent, 'content' => $post->post_content];
            }
            echo json_encode(['preview' => $preview, 'imported' => $imported, 'posts' => $posts]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    assert.equal(out.preview.pages.length, 5);
    assert.equal(out.imported.pages.length, 5);
    assert.deepStrictEqual(
        out.preview.warnings.map((w) => [w.code, w.path]),
        [['ambiguous_parent', 'Notes/Orphan Child 55555555555555555555555555555555.md']],
    );
    assert.deepStrictEqual(
        out.imported.warnings.map((w) => [w.code, w.path]),
        [['ambiguous_parent', 'Notes/Orphan Child 55555555555555555555555555555555.md']],
    );

    const byPath = Object.fromEntries(out.imported.pages.map((p) => [p.path, p]));
    const alpha = byPath['Notes 11111111111111111111111111111111.md'];
    const beta = byPath['Notes 22222222222222222222222222222222.md'];
    const linkedChild = byPath['Notes/Linked Child 44444444444444444444444444444444.md'];
    const orphanChild = byPath['Notes/Orphan Child 55555555555555555555555555555555.md'];
    const indexPost = out.posts[byPath['Index 33333333333333333333333333333333.md'].id];

    assert.notEqual(alpha.id, beta.id);
    assert.equal(linkedChild.parentId, alpha.id);
    assert.equal(orphanChild.parentId, 0);
    assert.ok(indexPost.content.includes('#/read/' + alpha.id));
    assert.ok(indexPost.content.includes('#/read/' + beta.id));
    assert.ok(indexPost.content.includes('https://wordpress.org/documentation/'));
});

test('#70 WordPress importer enforces preview/import warning consistency, path and size safety, unmatched row warnings, and permission boundaries', () => {
    const entries = [
        {
            path: 'Safe 11111111111111111111111111111111.md',
            content:
                '# Safe\n\nCode `[not-a-link](ignored.md)` and:\n\n```\n[also-ignored](ignored-block.md)\n```\n\nReal [Missing](missing-doc.md) and [External](https://example.org/docs).\n\n![Pic](Safe/pic.png)',
        },
        {
            path: 'Safe/pic.png',
            base64: UNIT_PNG_B64,
        },
        {
            path: 'Safe/Tasks 22222222222222222222222222222222.csv',
            content: 'Name,Status\nKnown task,Open\n',
        },
        {
            path: 'Safe/Tasks/Extra Row 33333333333333333333333333333333.md',
            content: '# Extra Row\n\nStatus: Archived\n',
        },
        {
            path: '../escape.md',
            content: '# Escape\n',
        },
        {
            path: 'link.md',
            content: '/etc/passwd',
            symlink: true,
        },
        {
            path: 'wireframe.sketch',
            content: 'sketch-binary',
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'edge.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($req);
            $imported = wp_mem_transfer_rest_import($req);

            // Trashed parent is rejected with 403.
            $trashed = wp_insert_post(['post_type' => 'page', 'post_title' => 'Trashed', 'post_status' => 'trash']);
            $trash_res = wp_mem_transfer_rest_import(new WP_REST_Request(['parentId' => $trashed], ['file' => ['name' => 'edge.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]));

            // Uneditable parent is rejected with 403.
            $locked = wp_insert_post(['post_type' => 'page', 'post_title' => 'Locked', 'post_status' => 'private']);
            $GLOBALS['wp_mem_test_denied_edit_posts'] = [$locked];
            $locked_res = wp_mem_transfer_rest_import(new WP_REST_Request(['parentId' => $locked], ['file' => ['name' => 'edge.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]));

            // User without upload_files imports pages/db and reports upload_permission_denied.
            $GLOBALS['wp_mem_test_caps'] = ['read', 'edit_pages', 'edit_post'];
            $no_upload_preview = wp_mem_transfer_rest_preview($req);
            $no_upload = wp_mem_transfer_rest_import($req);

            // User without edit_pages cannot import at all.
            $GLOBALS['wp_mem_test_caps'] = ['read'];
            $can_subscriber_import = wp_mem_transfer_can_import();

            echo json_encode([
                'previewWarnings' => $preview['warnings'],
                'importWarnings' => $imported['warnings'],
                'previewPageCount' => count($preview['pages']),
                'importPageCount' => count($imported['pages']),
                'trashErr' => is_wp_error($trash_res) ? [$trash_res->get_error_code(), $trash_res->get_error_data()['status'] ?? null] : null,
                'lockedErr' => is_wp_error($locked_res) ? [$locked_res->get_error_code(), $locked_res->get_error_data()['status'] ?? null] : null,
                'noUploadAssets' => count($no_upload['assets']),
                'noUploadPreview' => $no_upload_preview,
                'noUploadResult' => $no_upload,
                'noUploadCodes' => array_column($no_upload['warnings'], 'code'),
                'canSubscriberImport' => $can_subscriber_import,
            ]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    assert.equal(out.previewPageCount, 1);
    assert.equal(out.importPageCount, 1);
    const summarize = (ws) => ws.map((w) => [w.code, w.path, w.target ?? null]).sort();
    assert.deepStrictEqual(summarize(out.previewWarnings), summarize(out.importWarnings));
    assert.ok(
        out.previewWarnings.some((w) => w.code === 'missing_target' && w.target === 'missing-doc.md'),
        'Real missing link must be reported',
    );
    assert.ok(
        !out.previewWarnings.some((w) => w.target === 'ignored.md' || w.target === 'ignored-block.md'),
        'Code-span and fenced-code pseudo-links must not emit warnings',
    );
    assert.ok(
        out.previewWarnings.some(
            (w) => w.code === 'unmatched_database_row' && w.path === 'Safe/Tasks/Extra Row 33333333333333333333333333333333.md',
        ),
        'Unmatched Notion database row must emit an actionable warning with path',
    );
    assert.ok(out.previewWarnings.some((w) => w.code === 'unsafe_path' && w.path === '../escape.md'));
    assert.ok(out.previewWarnings.some((w) => w.code === 'unsafe_path' && w.path === 'link.md'));
    assert.ok(out.previewWarnings.some((w) => w.code === 'unsupported_file' && w.path === 'wireframe.sketch'));

    assert.deepStrictEqual(out.trashErr, ['wp_mem_invalid_parent', 403]);
    assert.deepStrictEqual(out.lockedErr, ['wp_mem_invalid_parent', 403]);
    assert.equal(out.noUploadAssets, 0);
    assert.ok(out.noUploadCodes.includes('upload_permission_denied'));
    assert.equal(out.noUploadPreview.canUploadFiles, false);
    assert.deepEqual(out.noUploadPreview.assets, []);
    assert.deepEqual(out.noUploadPreview.totals, out.noUploadResult.totals);
    assert.deepEqual(out.noUploadPreview.warnings, out.noUploadResult.warnings);
    assert.deepEqual(out.noUploadPreview.warnings.filter(w => w.code === 'upload_permission_denied').map(w => w.path), ['Safe/pic.png']);
    assert.ok(!out.noUploadCodes.includes('public_media_url'));
    assert.ok(!out.noUploadPreview.warnings.some(w => w.target === 'Safe/pic.png'));
    assert.equal(out.canSubscriberImport, false);

    const sizeOut = runTransferPhp(
        `
        $small_zip = build_test_zip([
            ['path' => 'Keep.md', 'content' => "# Keep\n\nOk."],
            ['path' => 'Huge.md', 'content' => str_repeat('A', 600)],
        ]);
        $bomb_zip = build_test_zip([
            ['path' => 'A.md', 'content' => str_repeat('B', 400)],
            ['path' => 'B.md', 'content' => str_repeat('C', 400)],
            ['path' => 'C.md', 'content' => str_repeat('D', 400)],
        ]);
        try {
            $one = wp_mem_transfer_inspect_zip($small_zip, false);
            $two = wp_mem_transfer_inspect_zip($bomb_zip, false);
            echo json_encode([
                'onePages' => count($one['pages']),
                'oneWarnings' => array_map(fn($w) => [$w['code'], $w['path']], $one['warnings']),
                'twoErr' => is_wp_error($two) ? [$two->get_error_code(), $two->get_error_data()['status'] ?? null] : null,
            ]);
        } finally {
            if (file_exists($small_zip)) unlink($small_zip);
            if (file_exists($bomb_zip)) unlink($bomb_zip);
        }
        `,
        {
            defineLimits: true,
        },
    );
    assert.equal(sizeOut.onePages, 1, 'Bounded size safety: oversized entry is skipped with entry_too_large; excessive total uncompressed bytes returns 413.');
    assert.deepStrictEqual(sizeOut.oneWarnings, [['entry_too_large', 'Huge.md']]);
    assert.deepStrictEqual(sizeOut.twoErr, ['wp_mem_zip_uncompressed_limit', 413]);
});

test('#70 (#412) WordPress importer reports unsupported database record parents consistently across preview and import while preserving links, grandchild pages, and _all.csv aliases', () => {
    const instructionsPath = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links/Instructions.md';
    const checklistPath = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links/Instructions/Checklist.md';
    const aliasChildPath =
        'Private & Shared/WMQA19 Atlas/Alias Tasks feed0000000000000000000000000008_all/Follow up/Alias Steps.md';
    const entries = [
        {
            path: 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md',
            content:
                '# WMQA19 Atlas\n\nProject briefing.\n\n[Atlas Tasks](WMQA19%20Atlas/Atlas%20Tasks%20feed0000000000000000000000000006.csv)\n\n[WMQA19 Review](WMQA19%20Atlas/WMQA19%20Review%20feed0000000000000000000000000004.md)\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006.csv',
            content: '\uFEFFName,Status\r\nCheck permissions,Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006_all.csv',
            content: '\uFEFFName,Status\r\nCheck permissions,Not started\r\nVerify links,Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links feed0000000000000000000000000001.md',
            content:
                '# Verify links\n\nStatus: Not started\n\nFollow [Instructions](Verify%20links/Instructions.md) before launch.\n',
        },
        {
            path: instructionsPath,
            content:
                '# Instructions\n\nBack to [Verify links](../Verify%20links%20feed0000000000000000000000000001.md) and [All Tasks](../../Atlas%20Tasks%20feed0000000000000000000000000006_all.csv).\n\nSee [Checklist](Instructions/Checklist.md).\n',
        },
        {
            path: checklistPath,
            content: '# Checklist\n\nVerify every rewritten workspace link.\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Check permissions feed0000000000000000000000000002.md',
            content: '# Check permissions\n\nStatus: Not started\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Alias Tasks feed0000000000000000000000000008_all.csv',
            content: '\uFEFFName,Status\r\nFollow up,Open',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Alias Tasks feed0000000000000000000000000008_all/Follow up feed0000000000000000000000000009.md',
            content: '# Follow up\n\nStatus: Open\n\nRead [Alias Steps](Follow%20up/Alias%20Steps.md).\n',
        },
        {
            path: aliasChildPath,
            content: '# Alias Steps\n\nStored beneath an _all companion folder.\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md',
            content:
                '# WMQA19 Review\n\nReview notes.\n\n[WMQA19 Schedule](WMQA19%20Review/WMQA19%20Schedule%20feed0000000000000000000000000005.md)\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule feed0000000000000000000000000005.md',
            content: '# WMQA19 Schedule\n\n![atlas.png](WMQA19%20Schedule/atlas.png)\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/atlas.png',
            base64: UNIT_PNG_B64,
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'atlas-412.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($req);
            $imported = wp_mem_transfer_rest_import($req);
            $posts = [];
            foreach ($GLOBALS['wp_mem_test_posts'] as $id => $post) {
                $posts[$id] = [
                    'id' => $post->ID,
                    'type' => $post->post_type,
                    'title' => $post->post_title,
                    'parent' => (int) $post->post_parent,
                    'content' => $post->post_content,
                    'db' => (int) get_post_meta($id, '_wp_mem_db', true),
                ];
            }
            echo json_encode([
                'preview' => $preview,
                'imported' => $imported,
                'posts' => $posts,
                'attachments' => $GLOBALS['wp_mem_test_attachments'],
            ]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    assert.equal(out.preview.pages.length, 6);
    assert.equal(out.imported.pages.length, 6);
    assert.equal(out.preview.databases.length, 2);
    assert.equal(out.imported.databases.length, 2);
    assert.equal(out.preview.assets.length, 1);
    assert.equal(out.imported.assets.length, 1);

    assert.deepStrictEqual(out.imported.warnings, out.preview.warnings);
    assert.deepStrictEqual(
        out.preview.warnings.map((w) => [w.code, w.path]),
        [
            ['unsupported_parent', aliasChildPath],
            ['unsupported_parent', instructionsPath],
        ],
    );
    assert.match(out.preview.warnings[0].message, /Follow up/);
    assert.match(out.preview.warnings[0].message, /Alias Tasks/);
    assert.match(out.preview.warnings[1].message, /Verify links/);
    assert.match(out.preview.warnings[1].message, /Atlas Tasks/);

    const previewByPath = Object.fromEntries(out.preview.pages.map((p) => [p.path, p]));
    assert.equal(previewByPath[instructionsPath].parentPath, null);
    assert.equal(previewByPath[checklistPath].parentPath, instructionsPath);
    assert.equal(previewByPath[aliasChildPath].parentPath, null);

    const byPath = Object.fromEntries(out.imported.pages.map((p) => [p.path, p]));
    const atlasId = byPath['Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md'].id;
    const reviewId = byPath['Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md'].id;
    const scheduleId =
        byPath['Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule feed0000000000000000000000000005.md'].id;
    const instructionsId = byPath[instructionsPath].id;
    const checklistId = byPath[checklistPath].id;
    const aliasStepsId = byPath[aliasChildPath].id;

    assert.equal(out.posts[atlasId].parent, 0);
    assert.equal(out.posts[reviewId].parent, atlasId);
    assert.equal(out.posts[scheduleId].parent, reviewId);
    assert.equal(out.posts[instructionsId].parent, 0);
    assert.equal(out.posts[checklistId].parent, instructionsId);
    assert.equal(out.posts[aliasStepsId].parent, 0);

    const atlasDb = out.imported.databases.find((d) => d.title === 'Atlas Tasks');
    const aliasDb = out.imported.databases.find((d) => d.title === 'Alias Tasks');
    const verifyRecord = Object.values(out.posts).find(
        (p) => p.type === 'wp_mem_record' && p.db === atlasDb.id && p.title === 'Verify links',
    );
    const followUpRecord = Object.values(out.posts).find(
        (p) => p.type === 'wp_mem_record' && p.db === aliasDb.id && p.title === 'Follow up',
    );
    assert.ok(verifyRecord, 'Verify links row from _all.csv must be imported as a record');
    assert.ok(followUpRecord, 'Follow up row from _all folder must be imported as a record, not duplicated as a page');
    assert.ok(verifyRecord.content.includes('#/read/' + instructionsId), 'Verify links record links to Instructions');
    assert.ok(followUpRecord.content.includes('#/read/' + aliasStepsId), 'Follow up record links to Alias Steps');
    assert.ok(out.posts[instructionsId].content.includes('#/read/' + verifyRecord.id), 'Instructions links back to Verify links');
    assert.ok(out.posts[instructionsId].content.includes('#/database/' + atlasDb.id), 'Instructions links to _all.csv alias');
    assert.ok(out.posts[instructionsId].content.includes('#/read/' + checklistId), 'Instructions links to Checklist');
    assert.deepStrictEqual(Object.values(out.attachments).map((a) => a.parent), [scheduleId]);
});

test('#412 WordPress importer isolates identically named rows across databases, reports missing and ambiguous record parents, and rejects record parentId destinations', () => {
    const alphaChild = 'Alpha Tasks/Verify links/Alpha Steps.md';
    const betaChild = 'Beta Tasks/Verify links/Beta Steps.md';
    const csvOnlyChild = 'Beta Tasks/Check permissions/Csv Only.md';
    const directDbChild = 'Beta Tasks/Loose Note.md';
    const wrongIdChild = 'Alpha Tasks/Verify links 99999999999999999999999999999999/Wrong Id.md';
    const ghostRowChild = 'Alpha Tasks/Ghost Row/Orphan.md';
    const unmatchedRow = 'Alpha Tasks/Extra Row eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.md';
    const unmatchedRowChild = 'Alpha Tasks/Extra Row/Skipped Child.md';
    const missingSubChild = 'Alpha Tasks/Verify links/Missing Sub/Deep Orphan.md';
    const ghostTopChild = 'Ghost Hub ffff0000000000000000000000000000/Top Orphan.md';
    const sameDbLinkedChild = 'Shared Tasks/Verify links/Linked Open.md';
    const sameDbUnlinkedChild = 'Shared Tasks/Verify links/Unlinked Ambiguous.md';
    const sameDbAmbigAsset = 'Shared Tasks/Verify links/ambig.png';
    const dupDbChild = 'Dup/Verify links/Cross Db.md';

    const entries = [
        {
            path: 'Alpha Tasks 11111111111111111111111111111111.csv',
            content: 'Name,Status\nVerify links,Open\n',
        },
        {
            path: 'Alpha Tasks/Verify links aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md',
            content: '# Verify links\n\nStatus: Open\n\nSee [Alpha Steps](Verify%20links/Alpha%20Steps.md).\n',
        },
        {
            path: alphaChild,
            content: '# Alpha Steps\n\nOnly for Alpha Tasks.\n',
        },
        {
            path: wrongIdChild,
            content: '# Wrong Id\n\nMismatched Notion ID folder.\n',
        },
        {
            path: ghostRowChild,
            content: '# Orphan\n\nNo matching row in Alpha Tasks.\n',
        },
        {
            path: unmatchedRow,
            content: '# Extra Row\n\nStatus: Archived\n',
        },
        {
            path: unmatchedRowChild,
            content: '# Skipped Child\n\nChild of unmatched row.\n',
        },
        {
            path: missingSubChild,
            content: '# Deep Orphan\n\nMissing intermediate folder.\n',
        },
        {
            path: ghostTopChild,
            content: '# Top Orphan\n\nMissing top-level Notion page.\n',
        },
        {
            path: 'Beta Tasks 22222222222222222222222222222222.csv',
            content: 'Name,Status\nVerify links,Done\nCheck permissions,Open\n',
        },
        {
            path: 'Beta Tasks/Verify links bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.md',
            content: '# Verify links\n\nStatus: Done\n\nSee [Beta Steps](Verify%20links/Beta%20Steps.md).\n',
        },
        {
            path: betaChild,
            content: '# Beta Steps\n\nOnly for Beta Tasks.\n',
        },
        {
            path: csvOnlyChild,
            content: '# Csv Only\n\nParent row exists only in CSV.\n',
        },
        {
            path: directDbChild,
            content: '# Loose Note\n\nDirectly inside Beta Tasks folder.\n',
        },
        {
            path: 'Shared Tasks 33333333333333333333333333333333.csv',
            content: 'Name,Status\nVerify links,Open\nVerify links,Done\n',
        },
        {
            path: 'Shared Tasks/Verify links cccccccccccccccccccccccccccccccc.md',
            content: '# Verify links\n\nStatus: Open\n\nSee [Linked Open](Verify%20links/Linked%20Open.md).\n',
        },
        {
            path: 'Shared Tasks/Verify links dddddddddddddddddddddddddddddddd.md',
            content: '# Verify links\n\nStatus: Done\n',
        },
        {
            path: sameDbLinkedChild,
            content: '# Linked Open\n\nLinked from Open row.\n',
        },
        {
            path: sameDbUnlinkedChild,
            content: '# Unlinked Ambiguous\n\nLinked from neither row.\n',
        },
        {
            path: sameDbAmbigAsset,
            base64: UNIT_PNG_B64,
        },
        {
            path: 'Dup 44444444444444444444444444444444.csv',
            content: 'Name,Status\nVerify links,Open\n',
        },
        {
            path: 'Dup 55555555555555555555555555555555.csv',
            content: 'Name,Status\nVerify links,Done\n',
        },
        {
            path: dupDbChild,
            content: '# Cross Db\n\nAmbiguous stripped database folder.\n',
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'edge-412.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($req);
            $imported = wp_mem_transfer_rest_import($req);
            $posts = [];
            $record_id = 0;
            foreach ($GLOBALS['wp_mem_test_posts'] as $id => $post) {
                $posts[$id] = [
                    'id' => $post->ID,
                    'type' => $post->post_type,
                    'title' => $post->post_title,
                    'parent' => (int) $post->post_parent,
                    'content' => $post->post_content,
                    'db' => (int) get_post_meta($id, '_wp_mem_db', true),
                ];
                if ($post->post_type === 'wp_mem_record' && $record_id === 0) {
                    $record_id = $id;
                }
            }
            $legacy_rec = wp_insert_post(['post_type' => 'page', 'post_title' => 'Legacy Record', 'post_status' => 'private']);
            update_post_meta($legacy_rec, '_wp_mem_db', 999);
            $rec_parent_err = wp_mem_transfer_rest_import(new WP_REST_Request(['parentId' => $record_id], ['file' => ['name' => 'edge-412.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]));
            $legacy_parent_err = wp_mem_transfer_rest_import(new WP_REST_Request(['parentId' => $legacy_rec], ['file' => ['name' => 'edge-412.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]));
            echo json_encode([
                'preview' => $preview,
                'imported' => $imported,
                'posts' => $posts,
                'attachments' => $GLOBALS['wp_mem_test_attachments'],
                'recParentErr' => is_wp_error($rec_parent_err) ? [$rec_parent_err->get_error_code(), $rec_parent_err->get_error_data()['status'] ?? null] : null,
                'legacyParentErr' => is_wp_error($legacy_parent_err) ? [$legacy_parent_err->get_error_code(), $legacy_parent_err->get_error_data()['status'] ?? null] : null,
            ]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    assert.deepStrictEqual(out.imported.warnings, out.preview.warnings);

    const warnMap = new Map(out.preview.warnings.map((w) => [w.path, w]));
    assert.equal(warnMap.get(alphaChild)?.code, 'unsupported_parent');
    assert.match(warnMap.get(alphaChild)?.message ?? '', /Alpha Tasks/);
    assert.equal(warnMap.get(betaChild)?.code, 'unsupported_parent');
    assert.match(warnMap.get(betaChild)?.message ?? '', /Beta Tasks/);
    assert.equal(warnMap.get(csvOnlyChild)?.code, 'unsupported_parent');
    assert.match(warnMap.get(csvOnlyChild)?.message ?? '', /Check permissions.*Beta Tasks/);
    assert.equal(warnMap.get(directDbChild)?.code, 'unsupported_parent');
    assert.match(warnMap.get(directDbChild)?.message ?? '', /database "Beta Tasks"/);
    assert.equal(warnMap.get(wrongIdChild)?.code, 'missing_parent');
    assert.equal(warnMap.get(ghostRowChild)?.code, 'missing_parent');
    assert.equal(warnMap.get(unmatchedRow)?.code, 'unmatched_database_row');
    assert.equal(warnMap.get(unmatchedRowChild)?.code, 'missing_parent');
    assert.equal(warnMap.get(missingSubChild)?.code, 'missing_parent');
    assert.equal(warnMap.get(ghostTopChild)?.code, 'missing_parent');
    assert.equal(warnMap.get(sameDbLinkedChild)?.code, 'unsupported_parent');
    assert.match(warnMap.get(sameDbLinkedChild)?.message ?? '', /Shared Tasks/);
    assert.equal(warnMap.get(sameDbUnlinkedChild)?.code, 'ambiguous_parent');
    assert.equal(warnMap.get(dupDbChild)?.code, 'ambiguous_parent');

    for (const p of out.imported.pages) {
        assert.equal(p.parentId, 0, `${p.path} must remain top-level. Every unsupported/missing/ambiguous child stays cleanly at post_parent = 0 and never attaches to an unrelated record.`);
        assert.equal(out.posts[p.id].parent, 0, `${p.path} saved post_parent must be 0`);
    }

    const byPath = Object.fromEntries(out.imported.pages.map((p) => [p.path, p]));
    const alphaDb = out.imported.databases.find((d) => d.title === 'Alpha Tasks');
    const betaDb = out.imported.databases.find((d) => d.title === 'Beta Tasks');
    const alphaVerify = Object.values(out.posts).find(
        (p) => p.type === 'wp_mem_record' && p.db === alphaDb.id && p.title === 'Verify links',
    );
    const betaVerify = Object.values(out.posts).find(
        (p) => p.type === 'wp_mem_record' && p.db === betaDb.id && p.title === 'Verify links',
    );
    assert.ok(alphaVerify.content.includes('#/read/' + byPath[alphaChild].id), 'Identically named rows in Alpha Tasks and Beta Tasks each link only to their own child page.');
    assert.ok(!alphaVerify.content.includes('#/read/' + byPath[betaChild].id));
    assert.ok(betaVerify.content.includes('#/read/' + byPath[betaChild].id));
    assert.ok(!betaVerify.content.includes('#/read/' + byPath[alphaChild].id));

    assert.deepStrictEqual(Object.values(out.attachments).map((a) => a.parent), [0]);

    assert.deepStrictEqual(out.recParentErr, ['wp_mem_invalid_parent', 403]);
    assert.deepStrictEqual(out.legacyParentErr, ['wp_mem_invalid_parent', 403]);
});

test('#70 (#558) WordPress ZIP importer infers single-referrer asset ownership, forces private storage for unowned assets, avoids public parent fallback, and fails closed when private storage is unavailable', () => {
    const entries = [
        {
            path: 'Notes.md',
            content: [
                '# Notes',
                '',
                '![Secret](secret.png)',
                '',
                '![Angle](<my secret.png>)',
                '',
                '![Parens](diagram(1).png)',
                '',
                '![Fig [1]](bracketed.png)',
                '',
                '[![Badge](badge.png)](https://example.com)',
                '',
                '[```code``` ![Inline](inline-badge.png)](https://example.com)',
            ].join('\n'),
        },
        { path: 'PageA.md', content: '# Page A\n\n![Shared](shared.png)\n' },
        { path: 'PageB.md', content: '# Page B\n\n![Shared](shared.png)\n' },
        { path: 'Tasks.csv', content: 'Task,Status\nFix bug,Open\n' },
        { path: 'Tasks/Fix bug.md', content: '# Fix bug\n\nStatus: Open\n\n![Shot](../bug.png)\n' },
        { path: 'secret.png', base64: UNIT_PNG_B64 },
        { path: 'my secret.png', base64: UNIT_PNG_B64 },
        { path: 'diagram(1).png', base64: UNIT_PNG_B64 },
        { path: 'bracketed.png', base64: UNIT_PNG_B64 },
        { path: 'badge.png', base64: UNIT_PNG_B64 },
        { path: 'inline-badge.png', base64: UNIT_PNG_B64 },
        { path: 'shared.png', base64: UNIT_PNG_B64 },
        { path: 'orphan.png', base64: UNIT_PNG_B64 },
        { path: 'bug.png', base64: UNIT_PNG_B64 },
    ];

    const out = runTransferPhp(
        `
        $GLOBALS['wp_mem_test_private_calls'] = [];
        $GLOBALS['wp_mem_test_wpcom_uploads'] = false;
        $GLOBALS['wp_mem_test_fail_private'] = false;
        function wp_mem_media_uses_wpcom_uploads(): bool {
            return !empty($GLOBALS['wp_mem_test_wpcom_uploads']);
        }
        function wp_mem_media_upload_warning(): string {
            return 'Anyone with the file URL can open it on a public site.';
        }
        function wp_mem_media_is_public_document($post): bool {
            $p = get_post($post);
            return ($p instanceof WP_Post) && $p->post_type === 'page' && $p->post_status === 'publish' && $p->post_password === '';
        }
        function wp_mem_media_with_private_upload(int $parent_id, callable $callback, bool $force_private = false) {
            $is_nonpublic = $parent_id > 0 && !wp_mem_media_is_public_document($parent_id);
            $needs_private = $force_private || ($is_nonpublic && !wp_mem_media_uses_wpcom_uploads());
            $GLOBALS['wp_mem_test_private_calls'][] = [
                'parent_id' => $parent_id,
                'force_private' => $force_private,
                'needs_private' => $needs_private,
            ];
            if ($needs_private && !empty($GLOBALS['wp_mem_test_fail_private'])) {
                return new WP_Error('wp_mem_private_media_unconfigured', 'Private media unavailable.', ['status' => 503]);
            }
            $id = $callback();
            if (!is_wp_error($id) && $needs_private && isset($GLOBALS['wp_mem_test_attachments'][$id])) {
                $GLOBALS['wp_mem_test_attachments'][$id]['url'] = 'http://example.test/?wp_mem_media=' . $id;
                $GLOBALS['wp_mem_test_attachments'][$id]['private'] = true;
            }
            return $id;
        }

        $zip = build_test_zip($payload['entries']);
        try {
            // 1. Self-hosted import with parentId = 0.
            $req0 = new WP_REST_Request([], ['file' => ['name' => 'root-assets.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $res0 = wp_mem_transfer_rest_import($req0);
            $calls0 = $GLOBALS['wp_mem_test_private_calls'];
            $atts0 = $GLOBALS['wp_mem_test_attachments'];

            // 2. Self-hosted import under a PUBLIC parentId must never attach unowned assets to the public page.
            $public_parent = wp_insert_post(wp_slash([
                'post_type' => 'page',
                'post_title' => 'Public Hub',
                'post_status' => 'publish',
                'post_author' => 1,
            ]));
            $GLOBALS['wp_mem_test_private_calls'] = [];
            $GLOBALS['wp_mem_test_attachments'] = [];
            $reqPub = new WP_REST_Request(['parentId' => $public_parent], ['file' => ['name' => 'root-assets.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $resPub = wp_mem_transfer_rest_import($reqPub);
            $callsPub = $GLOBALS['wp_mem_test_private_calls'];
            $attsPub = $GLOBALS['wp_mem_test_attachments'];

            // 3. Self-hosted import under a PRIVATE parentId attaches unowned assets to that private parent.
            $private_parent = wp_insert_post(wp_slash([
                'post_type' => 'page',
                'post_title' => 'Private Hub',
                'post_status' => 'private',
                'post_author' => 1,
            ]));
            $GLOBALS['wp_mem_test_private_calls'] = [];
            $GLOBALS['wp_mem_test_attachments'] = [];
            $reqPriv = new WP_REST_Request(['parentId' => $private_parent], ['file' => ['name' => 'root-assets.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $resPriv = wp_mem_transfer_rest_import($reqPriv);
            $callsPriv = $GLOBALS['wp_mem_test_private_calls'];

            // 4. Fail-closed when private media storage is unavailable.
            $GLOBALS['wp_mem_test_fail_private'] = true;
            $GLOBALS['wp_mem_test_private_calls'] = [];
            $GLOBALS['wp_mem_test_attachments'] = [];
            $resFail = wp_mem_transfer_rest_import($req0);
            $attsFail = $GLOBALS['wp_mem_test_attachments'];

            // 5. WordPress.com hosted mode does not force private storage and emits public_media_url warning.
            $GLOBALS['wp_mem_test_fail_private'] = false;
            $GLOBALS['wp_mem_test_wpcom_uploads'] = true;
            $GLOBALS['wp_mem_test_private_calls'] = [];
            $GLOBALS['wp_mem_test_attachments'] = [];
            $resWpcom = wp_mem_transfer_rest_import($req0);
            $callsWpcom = $GLOBALS['wp_mem_test_private_calls'];

            $record_ids = [];
            foreach ($GLOBALS['wp_mem_test_posts'] as $pid => $p) {
                if ($p->post_type === 'wp_mem_record' && $p->post_title === 'Fix bug') {
                    $record_ids[] = $pid;
                }
            }

            echo json_encode([
                'res0' => $res0,
                'calls0' => $calls0,
                'atts0' => $atts0,
                'publicParent' => $public_parent,
                'resPub' => $resPub,
                'callsPub' => $callsPub,
                'attsPub' => $attsPub,
                'privateParent' => $private_parent,
                'resPriv' => $resPriv,
                'callsPriv' => $callsPriv,
                'resFail' => $resFail,
                'attsFail' => $attsFail,
                'resWpcom' => $resWpcom,
                'callsWpcom' => $callsWpcom,
                'firstRecordId' => $record_ids[0] ?? 0,
            ]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    const pages0 = Object.fromEntries(out.res0.pages.map((p) => [p.path, p.id]));
    const assets0 = Object.fromEntries(out.res0.assets.map((a) => [a.path, a]));
    assert.equal(out.res0.assets.length, 9);
    for (const ownedPath of ['secret.png', 'my secret.png', 'diagram(1).png', 'bracketed.png', 'badge.png', 'inline-badge.png']) {
        assert.equal(out.atts0[assets0[ownedPath].id].parent, pages0['Notes.md'], `${ownedPath} must attach to Notes.md`);
    }
    assert.equal(out.atts0[assets0['bug.png'].id].parent, out.firstRecordId);
    assert.equal(out.atts0[assets0['shared.png'].id].parent, 0);
    assert.equal(out.atts0[assets0['orphan.png'].id].parent, 0);
    for (const asset of out.res0.assets) {
        assert.match(asset.url, /\?wp_mem_media=\d+$/, `${asset.path} must use protected URL`);
        assert.ok(!asset.url.includes('/wp-content/uploads/'), `${asset.path} must never use public uploads URL`);
    }
    assert.equal(out.calls0.every((c) => c.needs_private === true), true);
    assert.equal(out.calls0.filter((c) => c.parent_id === 0 && c.force_private === true).length, 2);

    // Public parentId must not receive unowned assets; all 9 remain private.
    assert.equal(out.resPub.assets.length, 9);
    assert.equal(out.callsPub.every((c) => c.needs_private === true), true);
    assert.equal(out.callsPub.some((c) => c.parent_id === out.publicParent), false);
    for (const asset of out.resPub.assets) {
        assert.match(asset.url, /\?wp_mem_media=\d+$/);
    }

    // Private parentId owns the unreferenced/multi-referenced assets and keeps all 9 private.
    assert.equal(out.callsPriv.filter((c) => c.parent_id === out.privateParent).length, 2);
    assert.equal(out.callsPriv.every((c) => c.needs_private === true), true);

    // Fail-closed when private storage is unavailable: zero attachments created, warnings reported.
    assert.equal(out.resFail.assets.length, 0);
    assert.deepStrictEqual(out.attsFail, []);
    assert.equal(out.resFail.warnings.filter((w) => w.code === 'asset_upload_failed').length, 9);

    // WordPress.com hosted mode keeps force_private false and warns once.
    assert.equal(out.callsWpcom.every((c) => c.force_private === false && c.needs_private === false), true);
    assert.equal(out.resWpcom.warnings.filter((w) => w.code === 'public_media_url').length, 1);
});

test('#70 (#566) WordPress ZIP importer slashes titles and content so backslashes survive wp_insert_post and wp_update_post', () => {
    const entries = [
        {
            path: 'Windows Path.md',
            content: [
                '# C:\\notes',
                '',
                'Directory is C:\\notes and UNC is \\\\server\\share.',
                '',
                'Inline code: `C:\\notes\\readme.md`',
                '',
                '- [ ] Verify C:\\notes\\draft',
            ].join('\n'),
        },
        {
            path: 'Tasks.csv',
            content: 'Task,Status\nInspect C:\\notes,Open\n',
        },
        {
            path: 'Tasks/Inspect Cnotes.md',
            content: '# Inspect C:\\notes\n\nStatus: Open\n\nOpen C:\\notes\\row-file.txt next.\n',
        },
    ];

    const out = runTransferPhp(
        `
        $zip = build_test_zip($payload['entries']);
        try {
            $req = new WP_REST_Request([], ['file' => ['name' => 'backslashes.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $imported = wp_mem_transfer_rest_import($req);
            $posts = [];
            foreach ($GLOBALS['wp_mem_test_posts'] as $id => $post) {
                $posts[$id] = [
                    'type' => $post->post_type,
                    'title' => $post->post_title,
                    'content' => $post->post_content,
                ];
            }
            echo json_encode(['imported' => $imported, 'posts' => $posts]);
        } finally {
            if (file_exists($zip)) unlink($zip);
        }
        `,
        { entries },
    );

    const page = out.imported.pages.find((p) => p.path === 'Windows Path.md');
    assert.ok(page, 'ZIP page must be created');
    const savedPage = out.posts[page.id];
    assert.equal(savedPage.title, 'C:\\notes');
    assert.ok(savedPage.content.includes('Directory is C:\\notes'), 'Paragraph backslash must survive wp_update_post');
    assert.ok(savedPage.content.includes('<code>C:\\notes\\readme.md</code>'), 'Inline code backslashes must survive');
    assert.ok(savedPage.content.includes('\\u005cnotes\\u005cdraft'), 'Checklist block JSON unicode backslash escape must survive');

    const record = Object.values(out.posts).find((p) => p.type === 'wp_mem_record');
    assert.ok(record, 'ZIP database record must be created');
    assert.equal(record.title, 'Inspect C:\\notes');
    assert.ok(record.content.includes('C:\\notes\\row-file.txt'), 'Record companion Markdown backslashes must survive');
});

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

test('#71 WordPress Markdown importer keeps intraword underscores literal, parses formatted links, combined emphasis, nested lists, checklists, GFM tables, and warns on unsupported content', () => {
    const markdown = [
        '# Mixed Spec',
        '',
        'Keep snake_case_identifier and foo__bar__baz literal with [**Bold Link**](https://example.org/docs), ***bold italic***, **bold *inner* text**, and ~~strike~~.',
        '',
        '- Parent bullet',
        '  - Nested bullet',
        '    1. Deep ordered item',
        '',
        '- [ ] Open task',
        '- [x] Done **task** with snake_case_item',
        '',
        '| Name | Rule |',
        '| :--- | ---: |',
        '| Alpha | a \\| b |',
        '',
        '<div>raw block</div>',
        '',
        '$$',
        'x + y',
        '$$',
        '',
        '[^1]: Footnote body',
        '',
        '[Unsafe](javascript:alert(1))',
    ].join('\n');

    const out = runTransferPhp(
        `
        $body = wp_mem_transfer_strip_leading_md_title($payload['markdown']);
        $title = wp_mem_transfer_extract_md_title($payload['markdown'], 'fallback.md');
        $converted = wp_mem_transfer_markdown_to_blocks($body);
        echo json_encode([
            'title' => $title,
            'blocks' => $converted['blocks'],
            'blockCount' => $converted['blockCount'],
            'warnings' => $converted['warnings'],
        ]);
        `,
        { markdown },
    );

    assert.equal(out.title, 'Mixed Spec');
    assert.ok(out.blocks.includes('snake_case_identifier'), 'Preserves snake_case_identifier literally');
    assert.ok(out.blocks.includes('foo__bar__baz'), 'Preserves foo__bar__baz literally');
    assert.ok(!out.blocks.includes('<em>case</em>'), 'Does not italicize intraword underscores');
    assert.ok(out.blocks.includes('<a href="https://example.org/docs"><strong>Bold Link</strong></a>'), 'Preserves formatted link label');
    assert.ok(
        out.blocks.includes('<strong><em>bold italic</em></strong>') || out.blocks.includes('<em><strong>bold italic</strong></em>'),
        'Preserves combined bold and italic',
    );
    assert.ok(out.blocks.includes('<strong>bold <em>inner</em> text</strong>'), 'Preserves nested italic inside bold');
    assert.ok(out.blocks.includes('<s>strike</s>'), 'Preserves strikethrough');
    assert.ok(out.blocks.includes('<!-- wp:list-item -->'), 'Uses core/list-item hierarchy for nested lists');
    assert.ok(out.blocks.includes('<!-- wp:list {"ordered":true} -->'), 'Preserves nested ordered sublist');
    assert.ok(out.blocks.includes('<!-- wp:wp-mem/checklist '), 'Creates wp-mem/checklist for task lists');
    assert.ok(out.blocks.includes('"checked":false') && out.blocks.includes('"checked":true'), 'Preserves unchecked and checked task states');
    assert.ok(out.blocks.includes('snake_case_item'), 'Preserves snake_case inside checklist item');
    assert.ok(out.blocks.includes('<!-- wp:table -->') && out.blocks.includes('Pipe') === false && out.blocks.includes('a | b'), 'Creates core/table with unescaped pipe cell');
    assert.ok(out.blocks.includes('&lt;div&gt;raw block&lt;/div&gt;'), 'Escapes unsupported raw HTML safely');
    assert.ok(!out.blocks.includes('javascript:'), 'Strips unsafe URL scheme');
    const codes = out.warnings.map((w) => w.code);
    assert.ok(codes.includes('unsupported_markdown'), 'Warns on unsupported Markdown constructs');
    assert.ok(codes.includes('unsafe_url'), 'Warns on unsafe URL');
});

test('#72 WordPress CSV importer keeps numeric first column unambiguous, preserves literal angle brackets and quoted newlines, and reports preservation warnings and full errors', () => {
    const rows = [
        'Code,Notes,Flag',
        '"001","Line 1\n<v1> & ""quoted""\n日本語",yes',
        '"1.50","Plain <b>tag</b>",no',
    ];
    for (let i = 1; i <= 12; i++) {
        rows.push(`"bad-${i}","Bad row ${i}",true`);
    }
    const csv = rows.join('\n');

    const out = runTransferPhp(
        `
        $parsed = wp_mem_transfer_parse_csv($payload['csv']);
        $types = wp_mem_transfer_resolve_csv_column_types($parsed['headers'], $parsed['rows'], [
            'Code' => 'number',
            'Flag' => 'boolean',
        ]);
        $eval = wp_mem_transfer_evaluate_csv($parsed['headers'], $parsed['rows'], $types);
        $created = wp_mem_transfer_create_csv_database('Codes DB', $parsed['headers'], $parsed['rows'], $types, 0, 'private');
        $dbId = $created['database']['id'];
        $schema = get_post_meta($dbId, '_wp_mem_db_schema', true);
        $titleFieldId = get_post_meta($dbId, '_wp_mem_title_field_id', true);
        $titleColumn = get_post_meta($dbId, '_wp_mem_title_column', true);
        $records = [];
        foreach ($created['records'] as $rec) {
            $post = get_post($rec['id']);
            $records[] = [
                'id' => $rec['id'],
                'title' => $post->post_title,
                'fields' => get_post_meta($rec['id'], '_wp_mem_fields', true),
                'resolvedRelations' => [],
            ];
        }
        $exported = wp_mem_transfer_build_database_csv($schema, $records, [
            'title_column' => $titleColumn,
            'title_field_id' => $titleFieldId,
        ]);
        echo json_encode([
            'eval' => $eval,
            'created' => $created,
            'titleFieldId' => $titleFieldId,
            'exported' => $exported,
        ]);
        `,
        { csv },
    );

    assert.equal(out.eval.errors.length, 12);
    assert.equal(out.eval.errors[0].row, 4);
    assert.equal(out.eval.errors[11].row, 15);
    assert.ok(out.eval.warnings.length >= 4, 'Reports preservation warnings for 001, 1.50, yes, no');
    assert.ok(out.eval.warnings.every((w) => w.code === 'value_not_preserved'));
    assert.equal(out.created.importedCount, 2);
    assert.equal(out.created.rejectedCount, 12);
    assert.equal(out.created.errorCount, 12);
    assert.ok(out.titleFieldId !== '', 'Records unambiguous titleFieldId for numeric first column');
    assert.deepStrictEqual(out.exported.columns, ['Code', 'Notes', 'Flag'], 'Does not duplicate Code header on export');
    assert.ok(out.exported.content.includes('"Line 1\n<v1> & ""quoted""\n日本語"'), 'Preserves multiline literal angle brackets, quotes, &, and Unicode');
    assert.ok(out.exported.content.includes('Plain <b>tag</b>'), 'Preserves literal <b>tag</b>');
});

test('#73 WordPress page exporter uses canonical stored title without Private prefix and preserves nested list depth, GFM table delimiters, escaped pipes, and checklists', () => {
    const out = runTransferPhp(
        `
        $post = new WP_Post([
            'ID' => 42,
            'post_type' => 'page',
            'post_title' => 'Quarterly Plan & Review',
            'post_status' => 'private',
        ]);
        $canonicalTitle = wp_mem_transfer_canonical_post_title($post);

        $nestedListBlock = [
            'blockName' => 'core/list',
            'attrs' => [],
            'innerHTML' => '<ul class="wp-block-list"></ul>',
            'innerContent' => ['<ul class="wp-block-list">', null, '</ul>'],
            'innerBlocks' => [
                [
                    'blockName' => 'core/list-item',
                    'attrs' => [],
                    'innerHTML' => '<li>[ ] Parent item</li>',
                    'innerContent' => ['<li>[ ] Parent item', null, '</li>'],
                    'innerBlocks' => [
                        [
                            'blockName' => 'core/list',
                            'attrs' => ['ordered' => true],
                            'innerHTML' => '<ol class="wp-block-list"></ol>',
                            'innerContent' => ['<ol class="wp-block-list">', null, '</ol>'],
                            'innerBlocks' => [
                                [
                                    'blockName' => 'core/list-item',
                                    'attrs' => [],
                                    'innerHTML' => '<li>Nested ordered child</li>',
                                    'innerContent' => ['<li>Nested ordered child</li>'],
                                    'innerBlocks' => [],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $checklistBlock = [
            'blockName' => 'wp-mem/checklist',
            'attrs' => [
                'items' => [
                    ['id' => 't1', 'text' => 'Open task', 'checked' => false],
                    ['id' => 't2', 'text' => 'Done <strong>task</strong>', 'checked' => true],
                ],
            ],
            'innerHTML' => '',
            'innerContent' => [],
            'innerBlocks' => [],
        ];
        $tableBlock = [
            'blockName' => 'core/table',
            'attrs' => [],
            'innerHTML' => '<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th class="has-text-align-left" data-align="left">Col A</th><th class="has-text-align-right" data-align="right">Col B</th></tr></thead><tbody><tr><td class="has-text-align-left" data-align="left">x | y</td><td class="has-text-align-right" data-align="right"><strong>bold</strong></td></tr></tbody></table></figure>',
            'innerContent' => [],
            'innerBlocks' => [],
        ];

        $mdParts = [
            wp_mem_transfer_block_to_markdown($nestedListBlock),
            wp_mem_transfer_block_to_markdown($checklistBlock),
            wp_mem_transfer_block_to_markdown($tableBlock),
        ];
        $roundtripped = wp_mem_transfer_markdown_to_blocks(implode("\\n\\n", $mdParts));
        echo json_encode([
            'title' => $canonicalTitle,
            'listMd' => $mdParts[0],
            'checklistMd' => $mdParts[1],
            'tableMd' => $mdParts[2],
            'roundtripped' => $roundtripped['blocks'],
        ]);
        `,
    );

    assert.equal(out.title, 'Quarterly Plan & Review');
    assert.ok(!out.title.startsWith('Private:'));
    assert.equal(out.listMd, '- \\[ ] Parent item\n  1. Nested ordered child');
    assert.ok(out.roundtripped.includes('[ ] Parent item'), 'Ordinary bullets must not turn into tasks');
    assert.equal(out.checklistMd, '- [ ] Open task\n- [x] Done **task**');
    assert.equal(out.tableMd, '| Col A | Col B |\n| :--- | ---: |\n| x \\| y | **bold** |');
    assert.ok(out.roundtripped.includes('"checked":false') && out.roundtripped.includes('"checked":true'));
    assert.ok(out.roundtripped.includes('x | y'));
    assert.ok(out.roundtripped.includes('<!-- wp:list {"ordered":true} -->'));
});

test('#74 WordPress database CSV exporter formats person, permission-filtered relations, tags, empty booleans, multiline text, and unique headers cleanly', () => {
    const out = runTransferPhp(
        `
        $built = wp_mem_transfer_build_database_csv($payload['schema'], $payload['records'], [
            'title_column' => 'Item',
            'person_resolver' => static fn($uid) => 7 === (int) $uid ? 'Nadia Patel' : null,
        ]);
        echo json_encode($built);
        `,
        {
            schema: [
                { id: 'owner', name: 'Owner', type: 'person' },
                { id: 'rel', name: 'Related', type: 'relation' },
                { id: 'tags', name: 'Tags', type: 'tags' },
                { id: 'notes', name: 'Notes', type: 'text' },
                { id: 'done', name: 'Done', type: 'boolean' },
            ],
            records: [
                {
                    id: 11,
                    title: 'Alpha\n<v1>',
                    fields: {
                        owner: 7,
                        rel: [101, 102],
                        tags: ['api', 'urgent'],
                        notes: 'Line 1\nLine 2 & "q"',
                        done: null,
                    },
                    // Only record 101 is accessible to viewer; restricted 102 is already omitted by resolvedRelations.
                    resolvedRelations: {
                        rel: [{ id: 101, title: 'Public Target' }],
                    },
                },
                {
                    id: 12,
                    title: 'Beta',
                    fields: {
                        owner: null,
                        rel: [],
                        tags: [],
                        notes: 'Single line',
                        done: true,
                    },
                    resolvedRelations: {},
                },
            ],
        },
    );

    assert.deepStrictEqual(out.columns, ['Item', 'Owner', 'Related', 'Tags', 'Notes', 'Done']);
    assert.equal(out.rowCount, 2);
    assert.ok(out.content.includes('Nadia Patel'), 'Person exports readable display name');
    assert.ok(out.content.includes('Public Target (#101)'), 'Accessible relation formats as Title (#ID)');
    assert.ok(!out.content.includes('102'), 'Restricted relation target is excluded');
    assert.ok(out.content.includes('"api, urgent"'), 'Tags export as comma-separated string, not JSON');
    assert.ok(out.content.includes('"Alpha\n<v1>"'), 'Multiline literal title preserved in CSV');
    assert.ok(out.content.includes('"Line 1\nLine 2 & ""q"""'), 'Multiline text with quotes preserved in CSV');
    assert.ok(out.content.includes('"Line 1\nLine 2 & ""q""",\n'), 'Empty boolean stays empty rather than false');
    assert.ok(out.content.includes('Beta,,,,Single line,true\n'), 'True boolean exports as true');
});

test('#551 WordPress Markdown preview and import strip protocol-relative and backslash links and images while keeping visible text and safe URLs', async () => {
    const { isSafeUrl } = await import('../src/portability/71.mjs');
    assert.equal(isSafeUrl('//evil.example'), false);
    assert.equal(isSafeUrl('/\\evil.example/phish'), false);
    assert.equal(isSafeUrl('\\/evil.example/phish'), false);
    assert.equal(isSafeUrl('\\\\evil.example/phish'), false);
    assert.equal(isSafeUrl('\\evil.example/phish'), false);
    assert.equal(isSafeUrl('https:/\\evil.example/phish'), false);
    assert.equal(isSafeUrl('/docs/guide'), true);
    assert.equal(isSafeUrl('https://wordpress.org/documentation/'), true);

    const markdown = [
        '# Payroll Links',
        '',
        'Check [Payroll](//evil.example) and [Backslash](/\\evil.example/phish) and [Mixed](\\\\/evil.example/phish) and [Double](\\\\\\\\evil.example/phish).',
        '',
        '![RemoteLogo](//evil.example/x.png)',
        '',
        'Inline ![BackslashLogo](/\\evil.example/y.png) and ![MailLogo](mailto:team@example.org).',
        '',
        'Keep [Safe Path](/docs/payroll), [Safe External](https://example.org/spec), [Safe Anchor](#details), [Safe Mail](mailto:team@example.org), and ![Safe Local](/wp-content/uploads/chart.png).',
    ].join('\n');

    const out = runTransferPhp(
        `
        $direct = [];
        foreach ([
            '//evil.example',
            '/\\\\evil.example/phish',
            '\\\\/evil.example/phish',
            '\\\\\\\\evil.example/phish',
            '\\\\evil.example/phish',
            "/\\t/evil.example",
            '/&#92;evil.example/phish',
            'https:/\\\\evil.example',
            'http:evil.example',
            '/docs/payroll',
            'https://example.org/spec',
            '#details',
        ] as $candidate) {
            $direct[$candidate] = wp_mem_transfer_sanitize_link_url($candidate);
        }
        $directImageMailto = wp_mem_transfer_sanitize_link_url('mailto:team@example.org', false);

        $req = new WP_REST_Request(['filename' => 'payroll.md', 'content' => $payload['markdown']]);
        $preview = wp_mem_transfer_rest_preview($req);
        $imported = wp_mem_transfer_rest_import($req);
        $post = $GLOBALS['wp_mem_test_posts'][$imported['page']['id']];

        echo json_encode([
            'direct' => $direct,
            'directImageMailto' => $directImageMailto,
            'preview' => $preview,
            'imported' => $imported,
            'content' => $post->post_content,
        ]);
        `,
        { markdown },
    );

    for (const bad of [
        '//evil.example',
        '/\\evil.example/phish',
        '\\/evil.example/phish',
        '\\\\evil.example/phish',
        '\\evil.example/phish',
        '/\t/evil.example',
        '/&#92;evil.example/phish',
        'https:/\\evil.example',
        'http:evil.example',
    ]) {
        assert.equal(out.direct[bad], '', `Expected wp_mem_transfer_sanitize_link_url to reject ${JSON.stringify(bad)}`);
    }
    assert.equal(out.direct['/docs/payroll'], '/docs/payroll');
    assert.equal(out.direct['https://example.org/spec'], 'https://example.org/spec');
    assert.equal(out.direct['#details'], '#details');
    assert.equal(out.directImageMailto, '');

    for (const html of [out.preview.previewHtml, out.content]) {
        assert.ok(!html.includes('evil.example'), 'Rendered preview/import must not retain evil.example URLs');
        assert.ok(html.includes('Payroll'), 'Keeps link label text after stripping protocol-relative URL');
        assert.ok(html.includes('Backslash'), 'Keeps link label text after stripping backslash URL');
        assert.ok(html.includes('RemoteLogo'), 'Keeps image alt text after stripping protocol-relative src');
        assert.ok(html.includes('BackslashLogo'), 'Keeps image alt text after stripping backslash src');
        assert.ok(!html.includes('src="mailto:'), 'Strips mailto: from image src');
        assert.ok(html.includes('href="/docs/payroll"'), 'Preserves safe single-slash path');
        assert.ok(html.includes('href="https://example.org/spec"'), 'Preserves safe HTTPS link');
        assert.ok(html.includes('href="#details"'), 'Preserves safe hash anchor');
        assert.ok(html.includes('href="mailto:team@example.org"'), 'Preserves safe mailto link');
        assert.ok(html.includes('src="/wp-content/uploads/chart.png"'), 'Preserves safe local image path');
    }

    assert.ok(out.preview.warnings.some((w) => w.code === 'unsafe_url'), 'Preview emits unsafe_url warning');
    assert.ok(out.imported.warnings.some((w) => w.code === 'unsafe_url'), 'Import emits unsafe_url warning');
});

test('#551 transfer tel: and unsafe HTML URL policy is identical regardless of PHP file load order', () => {
    const transferPhp = fileURLToPath(new URL('../includes/transfer.php', import.meta.url));
    const documentPhp = fileURLToPath(new URL('../includes/document.php', import.meta.url));
    const runWithLoadOrder = (loadDocumentFirst) => {
        const script = `
            define('ABSPATH', '/');
            function add_action() {}
            function add_filter() {}
            function remove_filter() {}
            function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
            function esc_url($u, $protocols = null) { return $u; }
            class WP_HTML_Tag_Processor {
                private string $html;
                private array $tags = [];
                private int $idx = -1;
                public function __construct(string $html) {
                    $this->html = $html;
                    preg_match_all('/<([a-zA-Z0-9]+)([^>]*)>/', $html, $m, PREG_OFFSET_CAPTURE);
                    foreach ($m[0] as $i => $full) {
                        $attrs = [];
                        if (preg_match_all('/\\b([a-zA-Z0-9_-]+)\\s*=\\s*"([^"]*)"/', $m[2][$i][0], $am)) {
                            foreach ($am[1] as $k => $name) {
                                $attrs[strtolower($name)] = html_entity_decode($am[2][$k], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            }
                        }
                        $this->tags[] = ['tag' => $m[1][$i][0], 'raw' => $full[0], 'attrs' => $attrs, 'removed' => []];
                    }
                }
                public function next_tag(): bool {
                    $this->idx++;
                    return $this->idx < count($this->tags);
                }
                public function get_attribute(string $name) {
                    return $this->tags[$this->idx]['attrs'][strtolower($name)] ?? null;
                }
                public function remove_attribute(string $name): void {
                    $this->tags[$this->idx]['removed'][] = strtolower($name);
                }
                public function get_updated_html(): string {
                    $out = $this->html;
                    foreach ($this->tags as $t) {
                        $updated = $t['raw'];
                        foreach ($t['removed'] as $attr) {
                            $updated = preg_replace('/\\s+' . preg_quote($attr, '/') . '\\s*=\\s*"[^"]*"/i', '', $updated);
                        }
                        $out = preg_replace('/' . preg_quote($t['raw'], '/') . '/', $updated, $out, 1);
                    }
                    return $out;
                }
            }
            if ($argv[3] === '1') {
                require $argv[2];
            }
            require $argv[1];
            $sample = '<p><a href="tel:+15551234567">Call</a> <a href="//evil.example">Proto</a> <a href="/\\\\evil.example">Slash</a> <img src="mailto:team@example.org" alt="MailImg" /> <a href="/docs/guide">Safe</a></p>';
            echo json_encode([
                'linkTel' => wp_mem_transfer_sanitize_link_url('tel:+15551234567'),
                'strippedHtml' => wp_mem_transfer_strip_unsafe_html_urls($sample),
            ], JSON_THROW_ON_ERROR);
        `;
        return JSON.parse(
            execFileSync('php', ['-r', script, transferPhp, documentPhp, loadDocumentFirst ? '1' : '0'], {
                encoding: 'utf8',
            }),
        );
    };

    const transferOnly = runWithLoadOrder(false);
    const documentFirst = runWithLoadOrder(true);
    assert.deepStrictEqual(transferOnly, documentFirst);
    assert.equal(transferOnly.linkTel, '');
    assert.ok(!transferOnly.strippedHtml.includes('tel:+15551234567'), 'Strips tel: regardless of load order');
    assert.ok(!transferOnly.strippedHtml.includes('evil.example'), 'Strips protocol-relative and backslash URLs');
    assert.ok(!transferOnly.strippedHtml.includes('mailto:team@example.org'), 'Strips mailto: from image src');
    assert.ok(transferOnly.strippedHtml.includes('href="/docs/guide"'), 'Preserves safe root-relative link');
});

function inspectNotion(entries, options = {}) {
    return runTransferPhp(`
        $zip = build_test_zip($payload['entries']);
        try {
            $request = new WP_REST_Request(['notionOptions' => json_encode($payload['options'])],
                ['file' => ['name' => 'example.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]]);
            $preview = wp_mem_transfer_rest_preview($request);
            $before = count($GLOBALS['wp_mem_test_posts']);
            $result = wp_mem_transfer_rest_import($request);
            echo json_encode([$preview, $result, $before, array_values($GLOBALS['wp_mem_test_posts']), $GLOBALS['wp_mem_test_meta']]);
        } finally {
            unlink($zip);
        }
    `, { entries, options });
}

test('#70 Notion selection retains shared and unowned attachments without importing excluded branches (#701, #720)', () => {
    const first = 'First ' + '1'.repeat(32) + '.md';
    const entries = [
        { path: first, content: '# First\n\n![Shared](shared.png)' },
        { path: 'Other.md', content: '# Other\n\n![Shared](shared.png)\n\n![Other](other.png)' },
        ...['shared.png', 'other.png', 'unlinked.png'].map(path => ({ path, base64: UNIT_PNG_B64 })),
    ];
    const all = ['other.png', 'shared.png', 'unlinked.png'];
    for (const [options, expected] of [
        [{ roots: [first, 'Other.md'] }, all],
        [{ inventory: { ['1'.repeat(32)]: 'expected' } }, all],
        [{ roots: [first] }, ['shared.png']],
        [{ inventory: { ['1'.repeat(32)]: 'excluded' } }, ['other.png', 'shared.png']],
        [{ roots: [] }, []],
    ]) {
        const [preview, result, before] = inspectNotion(entries, options);
        assert.equal(before, 0);
        assert.deepEqual(preview.assets.map(a => a.path).sort(), expected);
        assert.deepEqual(result.assets.map(a => a.path).sort(), expected);
        assert.deepEqual(preview.totals, result.totals);
        assert.ok(!result.warnings.some(w => w.code === 'missing_target'));
    }
    const sample = structuredClone(notionSample);
    sample[5].content += '\n\n![Shared](../../shared.png)';
    const [preview, result, , posts] = inspectNotion([...sample, ...entries.slice(1)], { roots: [sample[0].path] });
    assert.deepEqual(preview.assets.map(a => a.path), ['shared.png']);
    assert.deepEqual(preview.warnings, result.warnings);
    assert.ok(posts.find(p => p.post_title === 'Task').post_content.includes(result.assets[0].url));
});

test('#70 confirmed mentions in pages and record bodies resolve only unique selected references (#716)', () => {
    const sample = structuredClone(notionSample);
    const mentions = [{ text: '@Work', page: '4'.repeat(32) }, { text: '@Item', page: '5'.repeat(32) }];
    const metadata = { ['2'.repeat(32)]: { mentions }, ['5'.repeat(32)]: { mentions } };
    for (const index of [1, 5]) sample[index].content += '\n\nSee @Work and @Item.';
    const [preview, result, , posts] = inspectNotion(sample, { metadata });
    assert.ok(!preview.warnings.some(w => w.code.endsWith('_mention')));
    assert.deepEqual(preview.warnings, result.warnings);
    const post = title => posts.find(p => p.post_title === title);
    for (const source of ['Zulu', 'Task']) {
        for (const destination of ['Jobs', 'Task']) {
            assert.ok(post(source).post_content.includes('data-wp-mem-mention-id="' + post(destination).ID + '"'));
        }
    }
    const excluded = inspectNotion(sample, { metadata, inventory: { ['4'.repeat(32)]: 'excluded' } });
    assert.equal(excluded[0].warnings.find(w => w.code === 'excluded_mention').count, 2);
    assert.deepEqual(excluded[0].warnings, excluded[1].warnings);
    const copy = excluded[3].find(p => p.post_title === 'Zulu').post_content;
    assert.match(copy, /See @Work and @Item/);
    assert.doesNotMatch(copy, /data-wp-mem-mention-id/);
    const duplicate = [...sample, {path: 'Duplicate ' + '5'.repeat(32) + '.md', content: '# Duplicate'}];
    const ambiguous = inspectNotion(duplicate, { metadata });
    assert.ok(ambiguous[0].warnings.some(w => w.code === 'missing_mention'));
    assert.match(ambiguous[3].find(p => p.post_title === 'Zulu').post_content, /and @Item/);
});

test('#70 Notion wrappers, row properties, source order and grouped conversion warnings (#701–704, #707–713)', () => {
    const [preview, result, before, posts, meta] = inspectNotion(notionSample);
    assert.equal(before, 0);
    assert.equal(preview.pages.length, 3);
    assert.equal(result.pages.length, 3);
    assert.equal(result.databases.length, 1);
    assert.deepEqual(preview.totals, { pages: 3, databases: 1, records: 1, attachments: 0, rejected: 0 });
    assert.deepEqual(preview.totals, result.totals);
    assert.deepEqual(preview.warnings, result.warnings);
    const losses = preview.warnings.filter(w => w.code === 'unsupported_markdown');
    assert.deepEqual(losses.map(w => [w.path, w.count]), [[notionSample[2].path, 2], [notionSample[5].path, 1]]);
    const get = title => posts.find(p => p.post_title === title);
    const hub = get('Hub').post_content;
    assert.match(hub, /wp:wp-mem\/callout/);
    assert.match(hub, /💡[\s\S]*Try <strong>this<\/strong>/);
    assert.match(hub, /<u>Shift<\/u>/);
    assert.match(hub, /wp:heading[\s\S]*Scope[\s\S]*wp:wp-mem\/checklist/);
    assert.match(hub, /language-json/);
    assert.match(hub, /#\/database\//);
    assert.ok(get('Zulu').menu_order < get('Alpha').menu_order);
    assert.equal(get('Jobs').post_parent, get('Hub').ID);
    assert.match(get('Task').post_content, /wp:wp-mem\/callout/);
    assert.doesNotMatch(get('Task').post_content, /Owner:/);
    const fields = meta[get('Task').ID]._wp_mem_fields;
    assert.equal(fields.csv_2, 'Sample user');
    assert.equal(fields.csv_3, '2026-12-01');
    assert.equal(fields.csv_4, 9500);
    assert.equal(preview.databases[0].fields.Cost.format, 'EUR');
    assert.equal(preview.databases[0].view.sort.field, 'csv_3');
});

test('#70 inline formats, bounded callouts, nested tasks and safe code languages (#708–711)', () => {
    const input = [
        '<u>First **word**</u> [link](https://example.org) ``<u>sample</u>`` <u>open',
        '<u>outer <u>inner</u></u> <u onclick="alert(1)">Unsafe</u>',
        '<aside onclick="bad()">\nBad\n</aside>',
        '- Ordinary\n    - Sublist\n\n    indented code',
        ...['json','bash','jsx','css','custom-label','','bad" onclick="bad'].map(lang =>
            '````' + lang + '\n\n "```" > text\n\n````'),
    ].join('\n\n');
    const [body, exported] = runTransferPhp(`
        $out = wp_mem_transfer_markdown_to_blocks($payload['input']);
        $export = wp_mem_transfer_block_to_markdown(['blockName'=>'core/code','attrs'=>['className'=>'language-css'],
            'innerHTML'=>'<pre><code>' . "\\n" . 'a &gt; b' . "\\n" . '</code></pre>']);
        echo json_encode([$out['blocks'], $export]);
    `, { input });
    assert.match(body, /<u>First <strong>word<\/strong><\/u>/);
    assert.match(body, /<code>&lt;u&gt;sample&lt;\/u&gt;<\/code>/);
    assert.match(body, /outer .*inner/);
    assert.match(body, /open/);
    assert.doesNotMatch(body, /<u onclick|<aside onclick|language-bad/);
    assert.match(body, /wp:list-item/);
    for (const language of ['json','bash','jsx','css','custom-label']) assert.ok(body.includes('language-' + language));
    assert.equal(exported, '```css\n\na > b\n\n```');
});

test('#70 keeps similarly named roots independent and filters unavailable descendants before creation (#718–720)', () => {
    const duplicate = { path: 'Directory aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md', content: '# Directory\n\nMy notes.' };
    const source = [...notionSample, duplicate, {path: 'Directory.md', content: '# Directory\n\nStatic copy.'}];
    const [preview, result, before, posts] = inspectNotion(source, {
        audience: 'draft',
        roots: [source[0].path, 'Directory.md'],
        inventory: {
            ['a'.repeat(32)]: 'directory', ['3'.repeat(32)]: 'deleted',
            ['5'.repeat(32)]: 'inaccessible', ['b'.repeat(32)]: 'expected', ['1'.repeat(32)]: 'expected',
        },
        metadata: { ['2'.repeat(32)]: { path: 'Old.md', icon: '😶' } },
    });
    assert.equal(before, 0);
    assert.deepEqual(preview.report.coverage, {
        ['a'.repeat(32)]: 'excluded', ['3'.repeat(32)]: 'excluded',
        ['5'.repeat(32)]: 'inaccessible', ['b'.repeat(32)]: 'absent', ['1'.repeat(32)]: 'present',
    });
    assert.deepEqual(preview.totals, result.totals);
    assert.equal(result.totals.records, 0);
    assert.equal(posts.filter(p => p.post_title === 'Directory').length, 1);
    assert.ok(posts.every(p => p.post_status === 'draft'));
    assert.ok(posts.every(p => !['Alpha','Task'].includes(p.post_title)));
    assert.ok(preview.warnings.some(w => w.code === 'metadata_mismatch'));
    const [denied, refused, , none] = inspectNotion(source, { roots: ['unknown.md'] });
    assert.equal(denied.code, 'wp_mem_invalid_notion_options');
    assert.equal(refused.code, denied.code);
    assert.deepEqual(none, []);
});

test('#70 maps fields independently and keeps ambiguous or late exceptions intact (#703–705, #707)', () => {
    const root = 'Queue 11111111111111111111111111111111';
    const csv = root + '_all.csv';
    const entries = [
        { path: root + '.md', content: '# Queue\n\n[Queue](' + csv.replace(' ', '%20') + ')\n\nfilter:\nStatus' },
        { path: root + '.csv', content: 'Name,Status,Due,Total,Code\n001,Ready,2026-01-02,€5.00,007' },
        { path: csv, content: 'Name,Status,Due,Total,Code\n'
            + Array.from({length: 55}, (_, i) => '00' + i + ',Ready,2026-01-02,€5.00,007\n').join('')
            + 'Late,Ready,01/02/03,$5.00,123\n' },
        { path: 'Empty.csv', content: 'Name,Status\n' },
    ];
    const [preview, result, , posts, meta] = inspectNotion(entries, {
        databases: { 'Empty.csv': { fields: { Status: { type: 'status', options: ['A', 'B'] } } } },
    });
    assert.deepEqual(preview.totals, {pages:0, databases:2, records:56, attachments:0, rejected:0});
    assert.deepEqual(result.totals, preview.totals);
    assert.equal(preview.report.records.length, 56);
    const queue = preview.databases.find(db => db.title === 'Queue');
    assert.equal(queue.fields.Status.type, 'text');
    assert.equal(queue.view.origin, 'generated');
    const combined = structuredClone(entries);
    combined[0].content += '\n\nsort:\nStatus: ascending';
    const [sorted] = inspectNotion(combined);
    const sortedQueue = sorted.databases.find(db => db.title === 'Queue');
    assert.deepEqual(sortedQueue.view.sort, {field:'csv_2',direction:'asc'});
    assert.deepEqual(sortedQueue.view.filters, []);
    assert.ok(sorted.warnings.some(w => w.code === 'unresolved_view'));
    assert.ok(queue.aliases.includes(root + '.md'));
    assert.ok(queue.aliases.includes(root + '.csv'));
    assert.deepEqual(preview.databases.find(db => db.title === 'Empty').fields.Status.options, ['A','B']);
    assert.ok(preview.warnings.some(w => w.code === 'unresolved_view'));
    assert.ok(preview.warnings.some(w => w.code === 'ambiguous_format' && w.column === 'Total'));
    const last = meta[posts.find(p => p.post_title === 'Late').ID]._wp_mem_fields;
    assert.equal(last.csv_3, '01/02/03');
    assert.equal(last.csv_4, '$5.00');
    assert.equal(meta[posts.find(p => p.post_title === '000').ID]._wp_mem_fields.csv_5, '007');
    const [invalid, refused, , none] = inspectNotion(entries, { databases: { [csv]: { fields: { Total: 'number' } } } });
    assert.equal(invalid.code, 'wp_mem_invalid_notion_options');
    assert.equal(refused.code, invalid.code);
    assert.deepEqual(none, []);
});

test('#70 leaves authored prose and conflicting CSV zero and false intact (#702 #703 #709)', () => {
    const entries = structuredClone(notionSample);
    entries[3].content = entries[3].content.split('sort:')[0] + 'My instructions.';
    entries[4].content = entries[4].content.replace('"€9,500.00",Yes', '0,No');
    const [preview, , , posts, meta] = inspectNotion(entries);
    assert.equal(preview.pages.length, 4);
    assert.ok(posts.some(p => p.post_content.includes('My instructions.')));
    const row = meta[posts.find(p => p.post_title === 'Task').ID]._wp_mem_fields;
    assert.equal(row.csv_4, 0);
    assert.equal(row.csv_5, false);
    assert.deepEqual(preview.warnings.filter(w => w.code === 'property_conflict').map(w => w.column), ['Cost','Done']);
    const blocks = runTransferPhp(`echo json_encode(wp_mem_transfer_markdown_to_blocks($payload['input'])['blocks']);`,
        {input:'A paragraph.\n\n    <aside>\n    ### literal\n    </aside>'});
    assert.match(blocks, /wp:code[\s\S]*&lt;aside&gt;[\s\S]*### literal/);
    assert.doesNotMatch(blocks, /wp-mem\/callout/);
});
