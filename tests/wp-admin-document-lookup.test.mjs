import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

test('#20 document lookup returns identical unavailable error for password-protected, private, and nonexistent IDs (#560)', () => {
    const docFile = fileURLToPath(new URL('../includes/document.php', import.meta.url));
    const abilitiesFile = fileURLToPath(new URL('../includes/abilities/pages.php', import.meta.url));
    const php = `
        define('ABSPATH', '/');
        class WP_Post {
            public $ID = 0;
            public $post_type = 'page';
            public $post_status = 'publish';
            public $post_parent = 0;
            public $post_title = '';
            public $post_content = '';
            public $post_password = '';
            public $post_author = 1;
            public $post_modified = '2026-12-28 00:00:00';
            public $post_modified_gmt = '2026-12-28 00:00:00';
            public function __construct($props = []) {
                foreach ($props as $k => $v) { $this->$k = $v; }
            }
        }
        class WP_Error {
            public $code;
            public $message;
            public $data;
            public function __construct($code, $message = '', $data = []) {
                $this->code = $code;
                $this->message = $message;
                $this->data = $data;
            }
            public function get_error_code() { return $this->code; }
            public function get_error_message() { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
        class WP_Query {
            public $posts = [];
            public function __construct($args) { $this->posts = get_posts($args); }
        }
        class WP_REST_Request implements ArrayAccess {
            private $params;
            public function __construct($params = []) { $this->params = $params; }
            public function offsetExists($k): bool { return array_key_exists($k, $this->params); }
            #[\\ReturnTypeWillChange]
            public function offsetGet($k) { return $this->params[$k] ?? null; }
            public function offsetSet($k, $v): void { $this->params[$k] = $v; }
            public function offsetUnset($k): void { unset($this->params[$k]); }
        }
        $GLOBALS['posts'] = [
            10 => new WP_Post(['ID' => 10, 'post_status' => 'private', 'post_password' => 'vault-priv', 'post_title' => 'Private Locked']),
            11 => new WP_Post(['ID' => 11, 'post_status' => 'publish', 'post_password' => 'vault-pub', 'post_title' => 'Public Locked']),
            12 => new WP_Post(['ID' => 12, 'post_status' => 'private', 'post_password' => '', 'post_title' => 'Private Unshared']),
            13 => new WP_Post(['ID' => 13, 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Public Open']),
        ];
        $GLOBALS['role'] = 'subscriber';
        $GLOBALS['pw_unlocked'] = false;

        function is_wp_error($v) { return $v instanceof WP_Error; }
        function absint($v) { return abs((int) $v); }
        function __($text) { return $text; }
        function is_user_logged_in() { return true; }
        function get_current_user_id() { return $GLOBALS['role'] === 'editor' ? 1 : 3; }
        function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
        function get_post_ancestors($id) { return []; }
        function get_posts($args) { return []; }
        function get_post_meta($id, $key, $single = false) { return ''; }
        function get_permalink($post) { return 'https://demo.invalid/?page_id=' . $post->ID; }
        function get_option($k, $d = '') { return $k === 'date_format' ? 'Y-m-d' : $d; }
        function wp_date($fmt, $ts) { return gmdate($fmt, $ts); }
        function home_url($path = '') { return 'https://demo.invalid' . $path; }
        function admin_url($path = '') { return 'https://demo.invalid/wp-admin/' . $path; }
        function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
        function wp_strip_all_tags($s) { return strip_tags((string) $s); }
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
        function rest_ensure_response($data) {
            if ($data instanceof WP_Error || $data instanceof WP_REST_Response) { return $data; }
            return new WP_REST_Response(['ok' => true, 'data' => $data]);
        }
        function get_userdata($id) { return (object) ['display_name' => 'Author']; }
        function is_multisite() { return false; }
        function is_user_member_of_blog($uid) { return true; }
        function wp_mem_tree_is_record($id) { return false; }
        function wp_mem_permissions_record_db_id($post) { return 0; }
        function current_user_can($cap, $post_id = 0) {
            if ($cap === 'read') return true;
            if ($GLOBALS['role'] === 'editor') return true;
            $post = get_post($post_id);
            if ($cap === 'read_post' && $post && $post->post_status === 'publish') return true;
            return false;
        }
        function user_can($user_id, $cap, $post_id = 0) {
            return current_user_can($cap, $post_id);
        }
        function post_password_required($post) {
            return !empty($post->post_password) && empty($GLOBALS['pw_unlocked']);
        }
        function wp_mem_mcp_register() {}
        function wp_mem_mcp_id($d = '') { return []; }
        function wp_mem_mcp_string($d = '', $e = []) { return []; }
        function wp_mem_mcp_list($i) { return []; }
        function wp_mem_mcp_object($p, $r = []) { return []; }

        require dirname($argv[1]) . '/permissions.php';
        require $argv[1];
        require $argv[2];

        $describe = static function ($res) {
            if (is_wp_error($res)) {
                return [
                    'error' => true,
                    'code' => $res->get_error_code(),
                    'message' => $res->get_error_message(),
                    'status' => $res->get_error_data()['status'] ?? null,
                ];
            }
            if (is_bool($res)) {
                return ['error' => false, 'allowed' => $res];
            }
            $payload = $res instanceof WP_REST_Response ? $res->get_data() : $res;
            return ['error' => false, 'passwordProtected' => $payload['data']['passwordProtected'] ?? null];
        };

        $out = [];
        foreach ([10 => 'private_locked', 11 => 'public_locked', 12 => 'private_unshared', 999999 => 'missing'] as $id => $label) {
            $out['sub_rest'][$label] = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => $id])));
            $out['sub_mcp'][$label]  = $describe(wp_mem_mcp_pages_unavailable_document_error($id));
        }

        // Subscriber with password cookie unlocked can read published password page, but still not private password page.
        $GLOBALS['pw_unlocked'] = true;
        $out['sub_unlocked_rest_public']  = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => 11])));
        $out['sub_unlocked_mcp_public']   = $describe(wp_mem_mcp_pages_unavailable_document_error(11));
        $out['sub_unlocked_rest_private'] = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => 10])));
        $out['sub_unlocked_mcp_private']  = $describe(wp_mem_mcp_pages_unavailable_document_error(10));

        // Editor with edit_post retains access to private password-protected page.
        $GLOBALS['pw_unlocked'] = false;
        $GLOBALS['role'] = 'editor';
        $out['editor_rest_private'] = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => 10])));
        $out['editor_mcp_private']  = $describe(wp_mem_mcp_pages_unavailable_document_error(10));

        echo json_encode($out, JSON_THROW_ON_ERROR);
    `;
    const result = JSON.parse(execFileSync('php', ['-r', php, docFile, abilitiesFile], { encoding: 'utf8' }));
    const expectedDenied = {
        error: true,
        code: 'wp_mem_document_unavailable',
        message: 'This page is not available.',
        status: 403,
    };
    for (const label of ['private_locked', 'public_locked', 'private_unshared', 'missing']) {
        assert.deepEqual(result.sub_rest[label], expectedDenied, `REST mismatch for ${label}`);
        assert.deepEqual(result.sub_mcp[label], expectedDenied, `MCP mismatch for ${label}`);
    }
    assert.deepEqual(result.sub_unlocked_rest_public, { error: false, passwordProtected: true });
    assert.deepEqual(result.sub_unlocked_mcp_public, { error: false, allowed: true });
    assert.deepEqual(result.sub_unlocked_rest_private, expectedDenied);
    assert.deepEqual(result.sub_unlocked_mcp_private, expectedDenied);
    assert.deepEqual(result.editor_rest_private, { error: false, passwordProtected: true });
    assert.deepEqual(result.editor_mcp_private, { error: false, allowed: true });
});

test('#21 document child and sibling retrieval paginates past 50 children and 30 siblings with permission filtering and bounded batches (#580)', () => {
    const docFile = fileURLToPath(new URL('../includes/document.php', import.meta.url));
    const php = `
        define('ABSPATH', '/');
        class WP_Post {
            public $ID = 0;
            public $post_type = 'page';
            public $post_status = 'publish';
            public $post_parent = 0;
            public $post_title = '';
            public $post_content = '';
            public $post_password = '';
            public $menu_order = 0;
            public function __construct($props = []) {
                foreach ($props as $k => $v) { $this->$k = $v; }
            }
        }
        class WP_Query {
            public $posts = [];
            public function __construct($args) {
                $this->posts = get_posts($args);
            }
        }
        $GLOBALS['posts'] = [];
        $GLOBALS['queries'] = [];
        $GLOBALS['records'] = [];
        $GLOBALS['role'] = 'subscriber';

        // Readable parent (1) with:
        // - 35 private children (IDs 101..135, menu_order 1) sorting BEFORE readable children
        // - 55 readable public children (IDs 201..255, menu_order 2)
        // - 1 database record child (ID 301, menu_order 0) that must be excluded
        $GLOBALS['posts'][1] = new WP_Post(['ID' => 1, 'post_status' => 'publish', 'post_title' => 'Readable Parent']);
        for ($i = 1; $i <= 35; $i++) {
            $id = 100 + $i;
            $GLOBALS['posts'][$id] = new WP_Post([
                'ID' => $id, 'post_parent' => 1, 'post_status' => 'private',
                'menu_order' => 1, 'post_title' => sprintf('Hidden %02d', $i),
            ]);
        }
        for ($i = 1; $i <= 55; $i++) {
            $id = 200 + $i;
            $GLOBALS['posts'][$id] = new WP_Post([
                'ID' => $id, 'post_parent' => 1, 'post_status' => 'publish',
                'menu_order' => 2, 'post_title' => sprintf('Child %02d', $i),
            ]);
        }
        $GLOBALS['posts'][301] = new WP_Post([
            'ID' => 301, 'post_parent' => 1, 'post_status' => 'publish',
            'menu_order' => 0, 'post_title' => 'Legacy Record',
        ]);
        $GLOBALS['records'][301] = true;

        // Private parent (2) with 2 public children (401, 402): reader must never see siblings under unreadable parent.
        $GLOBALS['posts'][2] = new WP_Post(['ID' => 2, 'post_status' => 'private', 'post_title' => 'Private Parent']);
        $GLOBALS['posts'][401] = new WP_Post(['ID' => 401, 'post_parent' => 2, 'post_status' => 'publish', 'post_title' => 'Shared Under Private']);
        $GLOBALS['posts'][402] = new WP_Post(['ID' => 402, 'post_parent' => 2, 'post_status' => 'publish', 'post_title' => 'Hidden Sibling']);

        // Multi-batch parent (3) with 265 readable children (IDs 1001..1265) to prove >250 spans batches.
        $GLOBALS['posts'][3] = new WP_Post(['ID' => 3, 'post_status' => 'publish', 'post_title' => 'Large Parent']);
        for ($i = 1; $i <= 265; $i++) {
            $id = 1000 + $i;
            $GLOBALS['posts'][$id] = new WP_Post([
                'ID' => $id, 'post_parent' => 3, 'post_status' => 'publish',
                'menu_order' => $i, 'post_title' => sprintf('Bulk %03d', $i),
            ]);
        }

        // Citing hub (5) links to 201 and 25 co-referenced pages (2001..2025) to verify also_linked stays capped at 20 without dropping siblings.
        $GLOBALS['posts'][5] = new WP_Post(['ID' => 5, 'post_status' => 'publish', 'post_title' => 'Planning Hub']);
        $hub_targets = [201];
        for ($i = 1; $i <= 25; $i++) {
            $id = 2000 + $i;
            $GLOBALS['posts'][$id] = new WP_Post(['ID' => $id, 'post_status' => 'publish', 'post_title' => sprintf('Peer %02d', $i)]);
            $hub_targets[] = $id;
        }
        $GLOBALS['meta'] = [5 => ['_wp_mem_outgoing_links' => $hub_targets]];

        function absint($v) { return abs((int) $v); }
        function __($text) { return $text; }
        function is_user_logged_in() { return true; }
        function get_current_user_id() { return $GLOBALS['role'] === 'editor' ? 1 : 3; }
        function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
        function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][(int) $id][$key] ?? ''; }
        function wp_mem_feature_26_get_visible_backlinks($id) {
            return $id === 201 ? [['id' => 5, 'title' => 'Planning Hub']] : [];
        }
        function home_url($path = '') { return 'https://demo.invalid' . $path; }
        function wp_strip_all_tags($s) { return strip_tags((string) $s); }
        function wp_mem_tree_is_record($id) { return !empty($GLOBALS['records'][(int) $id]); }
        function current_user_can($cap, $post_id = 0) {
            if ($cap === 'read') return true;
            if ($GLOBALS['role'] === 'editor') return true;
            $post = get_post($post_id);
            return $cap === 'read_post' && $post && $post->post_status === 'publish';
        }
        function user_can($user_id, $cap, $post_id = 0) {
            return current_user_can($cap, $post_id);
        }
        function get_posts($args) {
            $GLOBALS['queries'][] = [
                'post_parent' => $args['post_parent'] ?? null,
                'posts_per_page' => $args['posts_per_page'] ?? null,
                'paged' => $args['paged'] ?? 1,
                'orderby' => $args['orderby'] ?? null,
            ];
            $parent = (int) ($args['post_parent'] ?? 0);
            $matched = array_values(array_filter(
                $GLOBALS['posts'],
                static fn($p) => (int) $p->post_parent === $parent && $p->post_type === 'page'
            ));
            usort($matched, static function ($a, $b) {
                return ($a->menu_order <=> $b->menu_order)
                    ?: strcmp($a->post_title, $b->post_title)
                    ?: ($a->ID <=> $b->ID);
            });
            $per_page = (int) ($args['posts_per_page'] ?? 5);
            if ($per_page < 0) {
                return $matched;
            }
            $paged = max(1, (int) ($args['paged'] ?? 1));
            return array_slice($matched, ($paged - 1) * $per_page, $per_page);
        }

        require dirname($argv[1]) . '/permissions.php';
        require $argv[1];

        $sub_children = wp_mem_document_get_children($GLOBALS['posts'][1]);
        $sub_related  = wp_mem_document_get_related_pages($GLOBALS['posts'][201]);

        $queries_before_private_parent = count($GLOBALS['queries']);
        $private_parent_related = wp_mem_document_get_related_pages($GLOBALS['posts'][401]);
        $private_parent_queries = count($GLOBALS['queries']) - $queries_before_private_parent;

        $large_children = wp_mem_document_get_children($GLOBALS['posts'][3]);
        $bounded_iter   = iterator_to_array(wp_mem_document_iter_child_pages(3, 50, 2), false);

        $GLOBALS['role'] = 'editor';
        $ed_children = wp_mem_document_get_children($GLOBALS['posts'][1]);
        $ed_related  = wp_mem_document_get_related_pages($GLOBALS['posts'][201]);

        $by_relation = static function ($items, $rel) {
            return array_values(array_map(
                static fn($r) => $r['id'],
                array_filter($items, static fn($r) => ($r['relation'] ?? '') === $rel)
            ));
        };

        echo json_encode([
            'sub_children_ids' => array_column($sub_children, 'id'),
            'sub_sibling_ids' => $by_relation($sub_related, 'sibling'),
            'sub_also_linked_count' => count($by_relation($sub_related, 'also_linked')),
            'private_parent_related' => $private_parent_related,
            'private_parent_queries' => $private_parent_queries,
            'large_children_count' => count($large_children),
            'large_children_last' => end($large_children)['id'] ?? null,
            'bounded_iter_count' => count($bounded_iter),
            'ed_children_count' => count($ed_children),
            'ed_sibling_count' => count($by_relation($ed_related, 'sibling')),
            'queries' => $GLOBALS['queries'],
        ], JSON_THROW_ON_ERROR);
    `;
    const result = JSON.parse(execFileSync('php', ['-r', php, docFile], { encoding: 'utf8' }));
    const expectedSubChildren = Array.from({ length: 55 }, (_, i) => 201 + i);
    const expectedSubSiblings = Array.from({ length: 54 }, (_, i) => 202 + i);
    assert.deepEqual(result.sub_children_ids, expectedSubChildren);
    assert.deepEqual(result.sub_sibling_ids, expectedSubSiblings);
    assert.equal(result.sub_also_linked_count, 20);
    assert.deepEqual(result.private_parent_related, []);
    assert.equal(result.private_parent_queries, 0);
    assert.equal(result.large_children_count, 265);
    assert.equal(result.large_children_last, 1265);
    assert.equal(result.bounded_iter_count, 100);
    assert.equal(result.ed_children_count, 90);
    assert.equal(result.ed_sibling_count, 89);
    for (const q of result.queries) {
        assert.ok(q.posts_per_page > 0 && q.posts_per_page <= 250, `Unbounded query size: ${JSON.stringify(q)}`);
        assert.deepEqual(q.orderby, { menu_order: 'ASC', title: 'ASC', ID: 'ASC' });
    }
});
