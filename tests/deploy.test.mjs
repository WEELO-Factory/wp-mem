import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));

function collectPhpFiles(dir, out = []) {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = join(dir, entry.name);
        if (entry.isDirectory()) {
            collectPhpFiles(full, out);
        } else if (entry.isFile() && entry.name.endsWith('.php')) {
            out.push(full);
        }
    }
    return out;
}

/**
 * Strip PHP comments while preserving string literals and line numbers so
 * static checks only inspect executable PHP code.
 */
function stripPhpComments(source) {
    let out = '';
    let i = 0;
    const len = source.length;
    while (i < len) {
        const ch = source[i];
        const next = source[i + 1];
        if (ch === "'" || ch === '"') {
            const quote = ch;
            out += ch;
            i++;
            while (i < len) {
                const c = source[i];
                out += c;
                if (c === '\\' && i + 1 < len) {
                    out += source[i + 1];
                    i += 2;
                    continue;
                }
                i++;
                if (c === quote) {
                    break;
                }
            }
            continue;
        }
        if ((ch === '/' && next === '/') || ch === '#') {
            while (i < len && source[i] !== '\n') {
                out += ' ';
                i++;
            }
            continue;
        }
        if (ch === '/' && next === '*') {
            out += '  ';
            i += 2;
            while (i < len && !(source[i] === '*' && source[i + 1] === '/')) {
                out += source[i] === '\n' ? '\n' : ' ';
                i++;
            }
            if (i < len) {
                out += '  ';
                i += 2;
            }
            continue;
        }
        out += ch;
        i++;
    }
    return out;
}

const phpSrcReferencePattern =
    /\b(?:is_file|file_exists|require|require_once|include|include_once)\b[^;]*?['"](?:[^'"]*\/)?src\/[^'"]*['"]/g;

function findPhpSrcReferences(source) {
    const code = stripPhpComments(source);
    const hits = [];
    for (const match of code.matchAll(phpSrcReferencePattern)) {
        const line = code.slice(0, match.index).split('\n').length;
        hits.push({ line, snippet: match[0].replace(/\s+/g, ' ').trim() });
    }
    return hits;
}

test('#469 .deployignore excludes sources and test tooling while keeping compiled assets/admin/workspace.js', () => {
    const deployIgnore = readFileSync(join(root, '.deployignore'), 'utf8');
    const rules = deployIgnore
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line.length > 0 && !line.startsWith('#'));

    assert.ok(rules.includes('/src'), '.deployignore must exclude /src');
    assert.ok(rules.includes('/src/**'), '.deployignore must exclude /src/**');
    for (const file of [
        'tsconfig.json',
        'tsconfig.assets.json',
        'tsconfig.tests.json',
        'assets/checkjs-globals.d.ts',
        'phpstan.neon.dist',
        'phpstan-baseline.neon',
        'phpstan-tests.neon.dist',
        'phpstan-tests-baseline.neon',
    ]) {
        assert.ok(rules.includes('/' + file), `.deployignore must exclude ${file}`);
    }
    assert.equal(
        /keep\s+src\//i.test(deployIgnore),
        false,
        '.deployignore must not contain stale comments claiming src/ is kept in deployments',
    );

    assert.equal(
        existsSync(join(root, 'assets/admin/workspace.js')),
        true,
        'compiled assets/admin/workspace.js must exist for production deploys',
    );
    const forbiddenAssetRules = new Set([
        '/assets',
        '/assets/**',
        '/assets/admin',
        '/assets/admin/**',
        '/assets/admin/workspace.js',
        'assets/admin/workspace.js',
    ]);
    for (const rule of rules) {
        assert.equal(
            forbiddenAssetRules.has(rule),
            false,
            `.deployignore must not exclude compiled workspace assets (found ${rule})`,
        );
    }
});

test('#469 runtime PHP files in includes/ and wp-mem.php never reference src/ paths', () => {
    const synthetic = [
        '<?php',
        '// Mirrors src/admin/commands.mjs in a comment.',
        "/* Docblock mentioning is_file( WP_MEM_DIR . 'src/collaboration/61.mjs' ) */",
        "$a = is_file( WP_MEM_DIR . 'src/collaboration/61.mjs' );",
        "$b = file_exists( __DIR__ . '/src/foo.mjs' );",
        "require WP_MEM_DIR . 'src/a.php';",
        "require_once __DIR__ . '/src/b.php';",
        "include 'src/c.php';",
        'include_once WP_MEM_DIR . "src/d.php";',
    ].join('\n');
    const syntheticHits = findPhpSrcReferences(synthetic);
    assert.deepEqual(
        syntheticHits.map((hit) => hit.line),
        [4, 5, 6, 7, 8, 9],
        'Verify the detector catches every filesystem/include primitive referencing src/ and ignores comments. detector must flag is_file/file_exists/require/include references to src/ and ignore comments'
    );

    const runtimeFiles = [join(root, 'wp-mem.php'), ...collectPhpFiles(join(root, 'includes')).sort()];
    const violations = [];
    for (const file of runtimeFiles) {
        const hits = findPhpSrcReferences(readFileSync(file, 'utf8'));
        for (const hit of hits) {
            violations.push(`${relative(root, file)}:${hit.line}: ${hit.snippet}`);
        }
    }
    assert.deepEqual(
        violations,
        [],
        `Runtime PHP files must not depend on src/ paths:\n${violations.join('\n')}`,
    );
});

test('#469 wp_mem_sharing_rest_get_page checks wp_mem_live_session instead of src/ on disk', () => {
    const emptyPluginDir = mkdtempSync(join(tmpdir(), 'wp-mem-no-src-'));
    try {
        const permissionsPhp = join(root, 'includes/permissions.php');
        const sharingPhp = join(root, 'includes/sharing.php');
        const sharingLivePhp = join(root, 'includes/sharing-live.php');
        const output = execFileSync(
            'php',
            [
                '-r',
                `
                define('ABSPATH', $argv[1] . '/');
                define('WP_MEM_DIR', $argv[1] . '/');
                define('DAY_IN_SECONDS', 86400);
                define('WP_MEM_DOCUMENT_TYPES', array('page', 'post', 'wp_mem_record'));

                class WP_Post {
                    public int $ID;
                    public string $post_type = 'page';
                    public string $post_status = 'private';
                    public int $post_author = 1;
                    public string $post_title = 'Shared Notes';
                    public string $post_content = '';
                    public string $post_password = '';
                    public string $post_modified_gmt = '2026-12-26 00:00:00';
                    public string $comment_status = 'open';
                    public function __construct(array $props) {
                        foreach ($props as $k => $v) { $this->$k = $v; }
                    }
                }
                class WP_User {
                    public int $ID;
                    public string $display_name;
                    public function __construct(int $id, string $name) {
                        $this->ID = $id;
                        $this->display_name = $name;
                    }
                }
                class WP_REST_Request extends ArrayObject {
                    public function get_param($name) { return $this[$name] ?? null; }
                }
                class WP_Error {
                    public string $code;
                    public string $message;
                    public $data;
                    public function __construct(string $code, string $message = '', $data = array()) {
                        $this->code = $code; $this->message = $message; $this->data = $data;
                    }
                }
                function is_wp_error($v): bool { return $v instanceof WP_Error; }
                function absint($v): int { return abs((int) $v); }
                function __(string $t): string { return $t; }
                function add_action() {}
                function add_filter() {}
                function apply_filters(string $tag, $value) { return $value; }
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
                function get_current_user_id(): int { return $GLOBALS['__uid']; }
                function get_post($id) { return $GLOBALS['__posts'][(int) $id] ?? null; }
                function get_userdata($id) { return $GLOBALS['__users'][(int) $id] ?? false; }
                function get_post_meta($id, $key = '', $single = false) { return $single ? '' : array(); }
                function update_post_meta($id, $key, $value) { return true; }
                function get_option($key, $default = false) { return $default; }
                function get_transient($key) { return false; }
                function wp_count_comments($id) { return (object) array('approved' => 0); }
                function comments_open($id): bool { return true; }
                function get_comments($args) { return array(); }
                function user_can($uid, $cap, $post_id = null): bool {
                    return in_array($cap, $GLOBALS['__caps'][(int) $uid] ?? array(), true);
                }

                $GLOBALS['__posts'] = array(
                    10 => new WP_Post(array('ID' => 10, 'post_type' => 'page', 'post_author' => 1)),
                    20 => new WP_Post(array('ID' => 20, 'post_type' => 'wp_mem_db', 'post_author' => 1)),
                );
                $GLOBALS['__users'] = array(
                    1 => new WP_User(1, 'Editor'),
                    2 => new WP_User(2, 'Viewer'),
                );
                $GLOBALS['__caps'] = array(
                    1 => array('read', 'edit_post', 'edit_pages', 'read_post'),
                    2 => array('read', 'read_post'),
                );

                require $argv[2];
                require $argv[3];

                $GLOBALS['__uid'] = 1;
                $before_live = wp_mem_sharing_rest_get_page(new WP_REST_Request(array('id' => 10)));

                require $argv[4];

                $editor_page = wp_mem_sharing_rest_get_page(new WP_REST_Request(array('id' => 10)));
                $editor_db   = wp_mem_sharing_rest_get_page(new WP_REST_Request(array('id' => 20)));
                $GLOBALS['__uid'] = 2;
                $GLOBALS['__posts'][10]->post_status = 'publish';
                $viewer_page = wp_mem_sharing_rest_get_page(new WP_REST_Request(array('id' => 10)));

                echo json_encode(array(
                    'srcExists'   => is_file(WP_MEM_DIR . 'src/collaboration/61.mjs'),
                    'beforeLive'  => $before_live['page']['liveEditing'],
                    'editorPage'  => $editor_page['page']['liveEditing'],
                    'editorDb'    => $editor_db['page']['liveEditing'],
                    'viewerPage'  => $viewer_page['page']['liveEditing'],
                ));
                `,
                emptyPluginDir,
                permissionsPhp,
                sharingPhp,
                sharingLivePhp,
            ],
            { encoding: 'utf8' },
        );

        const result = JSON.parse(output);
        assert.deepEqual(result, {
            srcExists: false,
            beforeLive: false,
            editorPage: true,
            editorDb: false,
            viewerPage: false,
        });
    } finally {
        rmSync(emptyPluginDir, { recursive: true, force: true });
    }
});
