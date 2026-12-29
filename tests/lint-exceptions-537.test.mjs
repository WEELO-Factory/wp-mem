import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import { sanitizeContrastReturnHash, resolveContrastReturnUrl } from '../src/content/18.mjs';
import { importNotionZip } from '../src/portability/70.mjs';

const treePhp = fileURLToPath(new URL('../includes/tree.php', import.meta.url));
const mediaPhp = fileURLToPath(new URL('../includes/media.php', import.meta.url));
const wikiPhp = fileURLToPath(new URL('../includes/features/38.php', import.meta.url));
const privacyPhp = fileURLToPath(new URL('../includes/privacy-activation.php', import.meta.url));
const recordIndexPhp = fileURLToPath(new URL('../includes/record-index.php', import.meta.url));
const feature22Php = fileURLToPath(new URL('../includes/features/22.php', import.meta.url));

function runPhp(code, payload = {}) {
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', '/');
            function absint($v) { return abs((int) $v); }
            function apply_filters($name, $value) { return $value; }
            function add_action() {}
            function add_filter() {}
            class WP_Post {
                public function __construct(object $props) {
                    foreach ($props as $key => $value) {
                        $this->$key = $value;
                    }
                }
            }
            $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
        ],
        { input: JSON.stringify(payload), encoding: 'utf8' }
    );
    return JSON.parse(out);
}

test('#537 unused grant keys do not classify an owner draft as shared', () => {
    const result = runPhp(
        `
        $meta = $input['meta'];
        function get_post_meta($id, $key, $single = false) {
            global $meta;
            return $meta[$key] ?? '';
        }
        require $input['tree'];
        $post = new WP_Post((object) ['ID' => 24, 'post_author' => 7, 'post_status' => 'draft', 'post_type' => 'page']);
        echo json_encode([
            'legacyGrants' => wp_mem_tree_page_has_other_grants($post, 7),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            tree: treePhp,
            meta: {
                _wp_mem_grants: [{ user_id: 9, level: 'edit' }],
                _wp_mem_shares: [{ userId: 9, level: 'view' }],
            },
        }
    );
    assert.equal(result.legacyGrants, false);
});

test('#537 canonical sharing grants still classify an owner draft as shared', () => {
    const result = runPhp(
        `
        $meta = $input['meta'];
        function get_post_meta($id, $key, $single = false) {
            global $meta;
            return $meta[$key] ?? '';
        }
        require $input['tree'];
        $post = new WP_Post((object) ['ID' => 24, 'post_author' => 7, 'post_status' => 'draft', 'post_type' => 'page']);
        echo json_encode([
            'canonical' => wp_mem_tree_page_has_other_grants($post, 7),
            'selfOnly' => (function () use ($post) {
                global $meta;
                $meta['_wp_mem_sharing_grants'] = [['user_id' => 7, 'level' => 'edit']];
                return wp_mem_tree_page_has_other_grants($post, 7);
            })(),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            tree: treePhp,
            meta: {
                _wp_mem_sharing_grants: [{ user_id: 9, level: 'edit' }],
            },
        }
    );
    assert.equal(result.canonical, true);
    assert.equal(result.selfOnly, false);
});

test('#537 contrast return hashes and referers still reject ASCII controls without a control-character regex', () => {
    assert.equal(sanitizeContrastReturnHash('#/read/42'), '#/read/42');
    assert.equal(sanitizeContrastReturnHash('#/read/42\n'), '');
    assert.equal(sanitizeContrastReturnHash('#/read/42\u007F'), '');
    assert.equal(
        resolveContrastReturnUrl({
            referer: 'https://example.test/work\nspace',
            fallbackUrl: 'https://example.test/',
            origin: 'https://example.test',
        }),
        'https://example.test/'
    );
});

test('#537 archive import still rejects control characters in entry paths', () => {
    const result = importNotionZip({
        entries: [{ path: 'Folder/\u0001note.md', content: '# Note\n' }],
    });
    assert.equal(result.pages.length, 0);
    assert.match(result.warnings.map((warning) => warning.reason).join('\n'), /control characters/i);
});

test('#537 media delivery reads registered query vars instead of raw $_GET', () => {
    const source = readFileSync(mediaPhp, 'utf8');
    assert.match(source, /function wp_mem_media_register_query_vars/);
    assert.match(source, /add_filter\(\s*'query_vars',\s*'wp_mem_media_register_query_vars'/);
    assert.doesNotMatch(source, /\$_GET\[\s*WP_MEM_MEDIA_QUERY_VAR\s*\]/);
});

test('#537 wiki admin notices travel through a user transient rather than redirect query flags', () => {
    const source = readFileSync(wikiPhp, 'utf8');
    assert.match(source, /store_admin_notice/);
    assert.match(source, /consume_admin_notice/);
    assert.doesNotMatch(source, /\$_GET\['wp_mem_wiki_updated'\]/);
    assert.doesNotMatch(source, /_wp_mem_grants/);
});

test('#537 privacy migration keeps an explicit-public post that appears in the selected rows', () => {
    const result = runPhp(
        `
        function wp_mem_migrate_record_pages() { return true; }
        function get_option($key) {
            if ('show_on_front' === $key) {
                return 'posts';
            }
            if ('wp_mem_privacy_version' === $key) {
                return $GLOBALS['privacy_version'];
            }
            return '';
        }
        function update_option($key, $value) {
            if ('wp_mem_privacy_version' === $key) {
                $GLOBALS['privacy_version'] = $value;
            }
            return true;
        }
        function get_post($id) {
            return (object) [
                'ID' => $id,
                'post_type' => 'post',
                'post_status' => $GLOBALS['status'][$id],
                'post_password' => '',
                'post_date_gmt' => '2026-01-01 00:00:00',
            ];
        }
        function update_post_meta() {}
        function get_post_meta($id, $key) {
            if ('_wp_mem_explicit_public' === $key) {
                return ! empty($GLOBALS['explicit'][$id]) ? '1' : '';
            }
            return '';
        }
        function wp_list_pluck($list, $field) {
            $out = [];
            foreach ($list as $row) {
                $out[] = $row->$field;
            }
            return $out;
        }
        function clean_post_cache() {}
        function wp_transition_post_status() {}
        function wp_clear_scheduled_hook() { return 0; }
        function wp_next_scheduled() { return false; }
        function wp_schedule_single_event() { return true; }

        class WpMemPrivacyWpdb {
            public $posts = 'wp_posts';
            public $postmeta = 'wp_postmeta';
            public $last_error = '';
            public $scan = 0;
            public $updateSql = '';
            public function prepare($sql, ...$args) {
                if (1 === count($args) && is_array($args[0])) {
                    $args = $args[0];
                }
                foreach ($args as $arg) {
                    $sql = preg_replace('/%d/', (string) (int) $arg, $sql, 1);
                }
                return $sql;
            }
            public function get_results($sql) {
                $this->scan++;
                if ($this->scan > 1) {
                    return [];
                }
                $GLOBALS['explicit'][12] = true;
                return [
                    (object) ['ID' => 11, 'post_status' => 'publish'],
                    (object) ['ID' => 12, 'post_status' => 'publish'],
                ];
            }
            public function query($sql) {
                $this->updateSql = $sql;
                if (! preg_match('/ID IN \\(([0-9,]+)\\)/', $sql, $match)) {
                    return 0;
                }
                $guarded = str_contains($sql, "_wp_mem_explicit_public")
                    && str_contains($sql, "post_type IN ('page', 'post')")
                    && str_contains($sql, "post_status IN ('publish', 'future')");
                $updated = 0;
                foreach (array_map('intval', explode(',', $match[1])) as $id) {
                    if ($guarded && ! empty($GLOBALS['explicit'][$id])) {
                        continue;
                    }
                    if (! in_array($GLOBALS['status'][$id], ['publish', 'future'], true)) {
                        continue;
                    }
                    $GLOBALS['status'][$id] = 'private';
                    $updated++;
                }
                return $updated;
            }
            public function update($table, $data, $where) {
                $id = (int) ($where['ID'] ?? 0);
                if ($id && isset($GLOBALS['status'][$id])) {
                    $GLOBALS['status'][$id] = $data['post_status'] ?? $GLOBALS['status'][$id];
                    return 1;
                }
                return 0;
            }
        }

        $GLOBALS['wpdb'] = new WpMemPrivacyWpdb();
        $GLOBALS['status'] = [11 => 'publish', 12 => 'publish'];
        $GLOBALS['explicit'] = [];
        $GLOBALS['privacy_version'] = 0;
        require $input['privacy'];
        $ok = wp_mem_privacy_migrate_site();
        echo json_encode([
            'ok' => $ok,
            'ordinary' => $GLOBALS['status'][11],
            'explicitPublic' => $GLOBALS['status'][12],
            'guarded' => str_contains($GLOBALS['wpdb']->updateSql, "_wp_mem_explicit_public"),
        ], JSON_THROW_ON_ERROR);
        `,
        { privacy: privacyPhp }
    );
    assert.equal(result.ok, true);
    assert.equal(result.ordinary, 'private');
    assert.equal(result.explicitPublic, 'publish');
    assert.equal(result.guarded, true);
});

test('#537 record page migration updates matching pages in one guarded query', () => {
    const result = runPhp(
        `
        class WpMemRecordMigrateWpdb {
            public $posts = 'wp_posts';
            public $postmeta = 'wp_postmeta';
            public $last_error = '';
            public $scan = 0;
            public $queries = [];
            public $types = [21 => 'page', 22 => 'post'];
            public function prepare($sql, ...$args) {
                if (1 === count($args) && is_array($args[0])) {
                    $args = $args[0];
                }
                foreach ($args as $arg) {
                    $sql = preg_replace('/%d/', (string) (int) $arg, $sql, 1);
                }
                return $sql;
            }
            public function get_col($sql) {
                $this->scan++;
                return $this->scan > 1 ? [] : [21, 22];
            }
            public function query($sql) {
                $this->queries[] = $sql;
                if (! preg_match('/ID IN \\(([0-9,]+)\\)/', $sql, $match)) {
                    return 0;
                }
                $updated = 0;
                foreach (array_map('intval', explode(',', $match[1])) as $id) {
                    if (($this->types[$id] ?? '') === 'page') {
                        $this->types[$id] = 'wp_mem_record';
                        $updated++;
                    }
                }
                return $updated;
            }
            public function update($table, $data, $where) {
                $id = (int) ($where['ID'] ?? 0);
                $this->queries[] = 'update:' . $id;
                if ($id && ($this->types[$id] ?? '') === ($where['post_type'] ?? $this->types[$id])) {
                    $this->types[$id] = $data['post_type'] ?? $this->types[$id];
                    return 1;
                }
                return 0;
            }
        }
        function clean_post_cache() {}
        $GLOBALS['wpdb'] = new WpMemRecordMigrateWpdb();
        require $input['recordIndex'];
        $ok = wp_mem_migrate_record_pages();
        echo json_encode([
            'ok' => $ok,
            'page' => $GLOBALS['wpdb']->types[21],
            'post' => $GLOBALS['wpdb']->types[22],
            'queryCount' => count($GLOBALS['wpdb']->queries),
            'guarded' => str_contains($GLOBALS['wpdb']->queries[0] ?? '', "post_type='page'"),
        ], JSON_THROW_ON_ERROR);
        `,
        { recordIndex: recordIndexPhp }
    );
    assert.equal(result.ok, true);
    assert.equal(result.page, 'wp_mem_record');
    assert.equal(result.post, 'post');
    assert.equal(result.queryCount, 1);
    assert.equal(result.guarded, true);
});

test('#537 encoded request paths keep percent-encoded octets for old-path matching', () => {
    const result = runPhp(
        `
        function wp_unslash($value) { return $value; }
        $_SERVER['REQUEST_URI'] = '/caf%C3%A9/notes/?x=1';
        require $input['feature22'];
        echo json_encode([
            'encoded' => wp_mem_feature_22_extract_request_path('', 'https://demo.invalid/'),
        ], JSON_THROW_ON_ERROR);
        `,
        { feature22: feature22Php }
    );
    assert.equal(result.encoded, 'café/notes');
});
