import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const modulePath = fileURLToPath(new URL('../includes/ownership-transfer.php', import.meta.url));
const adminModulePath = fileURLToPath(new URL('../includes/workspace-admin.php', import.meta.url));

/**
 * Execute real includes/ownership-transfer.php functions in PHP CLI against an
 * isolated, in-memory WordPress fixture store so unit tests verify actual
 * selection, authorization, preview tokens, partial failures, retries, and
 * metadata/relationship preservation without touching any external state.
 */
function runPhpScenario(scenario) {
    const script = String.raw`
        define('ABSPATH', dirname($argv[1]) . '/');
        $fixture = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);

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
        class WP_User {
            public int $ID;
            public string $user_login;
            public string $display_name;
            public array $roles;
            public function __construct(array $row) {
                $this->ID = (int) $row['ID'];
                $this->user_login = (string) $row['user_login'];
                $this->display_name = (string) ($row['display_name'] ?? $row['user_login']);
                $this->roles = (array) ($row['roles'] ?? []);
            }
        }
        class WP_Post {
            public int $ID;
            public int $post_author;
            public string $post_type;
            public string $post_status;
            public string $post_title;
            public string $post_content;
            public int $post_parent;
            public int $menu_order;
            public string $post_password;
            public function __construct(array $row) {
                $this->ID = (int) $row['ID'];
                $this->post_author = (int) $row['post_author'];
                $this->post_type = (string) $row['post_type'];
                $this->post_status = (string) ($row['post_status'] ?? 'private');
                $this->post_title = (string) ($row['post_title'] ?? '');
                $this->post_content = (string) ($row['post_content'] ?? '');
                $this->post_parent = (int) ($row['post_parent'] ?? 0);
                $this->menu_order = (int) ($row['menu_order'] ?? 0);
                $this->post_password = (string) ($row['post_password'] ?? '');
            }
        }

        $STATE = [
            'site_id' => (int) ($fixture['siteId'] ?? 1),
            'is_multisite' => (bool) ($fixture['isMultisite'] ?? false),
            'current_user' => (int) ($fixture['actorId'] ?? 1),
            'users' => [],
            'posts' => [],
            'meta' => $fixture['meta'] ?? [],
            'post_types' => $fixture['postTypes'] ?? ['page', 'post', 'wp_mem_db', 'wp_mem_record', 'attachment', 'revision', 'nav_menu_item', 'custom_widget'],
            'denied_edit_posts' => array_map('intval', $fixture['deniedEditPosts'] ?? []),
            'denied_user_targets' => array_map('intval', $fixture['deniedUserTargets'] ?? []),
            'fail_post_ids' => array_map('intval', $fixture['failPostIds'] ?? []),
            'update_calls' => [],
            'deleted_users' => [],
        ];
        foreach (($fixture['users'] ?? []) as $u) {
            $STATE['users'][(int) $u['ID']] = $u;
        }
        foreach (($fixture['posts'] ?? []) as $p) {
            $STATE['posts'][(int) $p['ID']] = $p;
        }

        function absint($v) { return abs((int) $v); }
        function __($text) { return (string) $text; }
        function is_wp_error($v) { return $v instanceof WP_Error; }
        function wp_json_encode($v) { return json_encode($v); }
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        function is_multisite() { global $STATE; return $STATE['is_multisite']; }
        function get_current_blog_id() { global $STATE; return $STATE['site_id']; }
        function get_current_user_id() { global $STATE; return $STATE['current_user']; }
        function admin_url($path = '') { return 'http://example.test/wp-admin/' . ltrim((string) $path, '/'); }
        function add_query_arg($key, $val, $url) { return $url . '?' . $key . '=' . $val; }
        function get_userdata($id) {
            global $STATE;
            $id = (int) $id;
            return isset($STATE['users'][$id]) ? new WP_User($STATE['users'][$id]) : false;
        }
        function is_user_member_of_blog($user_id, $site_id = 0) {
            global $STATE;
            $user_id = (int) $user_id;
            $site_id = $site_id > 0 ? (int) $site_id : $STATE['site_id'];
            if (!isset($STATE['users'][$user_id])) return false;
            $sites = $STATE['users'][$user_id]['sites'] ?? [1];
            return in_array($site_id, array_map('intval', $sites), true);
        }
        function user_can($user_id, $cap, ...$args) {
            global $STATE;
            $user_id = (int) $user_id;
            if (!isset($STATE['users'][$user_id])) return false;
            $caps = (array) ($STATE['users'][$user_id]['caps'] ?? []);
            if ($cap === 'edit_post') {
                $post_id = (int) ($args[0] ?? 0);
                if (in_array($post_id, $STATE['denied_edit_posts'], true)) return false;
                if (!isset($STATE['posts'][$post_id])) return false;
                $post = $STATE['posts'][$post_id];
                if ((int) $post['post_author'] === $user_id) {
                    return in_array('edit_pages', $caps, true) || in_array('edit_posts', $caps, true);
                }
                return in_array('edit_others_pages', $caps, true) || in_array('edit_others_posts', $caps, true);
            }
            if ($cap === 'delete_user' || $cap === 'remove_user') {
                $target_id = (int) ($args[0] ?? 0);
                if ($target_id === $user_id) return false;
                if (in_array($target_id, $STATE['denied_user_targets'], true)) return false;
                return in_array($cap === 'delete_user' ? 'delete_users' : 'remove_users', $caps, true);
            }
            return in_array($cap, $caps, true);
        }
        function get_users($args = []) {
            global $STATE;
            $site = (int) ($args['blog_id'] ?? $STATE['site_id']);
            $out = [];
            foreach ($STATE['users'] as $u) {
                if (is_user_member_of_blog((int) $u['ID'], $site)) {
                    $out[] = new WP_User($u);
                }
            }
            return $out;
        }
        function get_post_types($args = [], $output = 'names') {
            global $STATE;
            return $STATE['post_types'];
        }
        function get_post($id) {
            global $STATE;
            $id = (int) $id;
            return isset($STATE['posts'][$id]) ? new WP_Post($STATE['posts'][$id]) : null;
        }
        function get_posts($args = []) {
            global $STATE;
            $author = (int) ($args['author'] ?? 0);
            $types = (array) ($args['post_type'] ?? []);
            $statuses = (array) ($args['post_status'] ?? []);
            $out = [];
            foreach ($STATE['posts'] as $row) {
                if ($author > 0 && (int) $row['post_author'] !== $author) continue;
                if ($types && !in_array($row['post_type'], $types, true)) continue;
                if ($statuses && !in_array($row['post_status'], $statuses, true)) continue;
                $out[] = new WP_Post($row);
            }
            usort($out, fn($a, $b) => $a->ID <=> $b->ID);
            return $out;
        }
        function get_post_meta($id, $key = '', $single = false) {
            global $STATE;
            $bag = $STATE['meta'][(string) $id] ?? $STATE['meta'][(int) $id] ?? [];
            if ($key === '') return $bag;
            if (!array_key_exists($key, $bag)) return $single ? '' : [];
            return $single ? $bag[$key] : [$bag[$key]];
        }
        function wp_get_attachment_url($id) {
            return 'http://example.test/wp-content/uploads/file-' . (int) $id . '.png';
        }
        function wp_update_post($postarr, $wp_error = false) {
            global $STATE;
            $id = (int) ($postarr['ID'] ?? 0);
            $STATE['update_calls'][] = $postarr;
            if (in_array($id, $STATE['fail_post_ids'], true)) {
                return $wp_error ? new WP_Error('db_write_failed', 'Simulated write error for post ' . $id) : 0;
            }
            if (!isset($STATE['posts'][$id])) {
                return $wp_error ? new WP_Error('missing_post', 'Post missing') : 0;
            }
            foreach ($postarr as $k => $v) {
                if ($k !== 'ID') {
                    $STATE['posts'][$id][$k] = $v;
                }
            }
            return $id;
        }

        require $argv[1];

        $format = function ($val) {
            if ($val instanceof WP_Error) {
                return [
                    'isError' => true,
                    'code' => $val->get_error_code(),
                    'message' => $val->get_error_message(),
                    'data' => $val->get_error_data(),
                ];
            }
            return ['isError' => false, 'value' => $val];
        };

        $results = [];
        $last_preview_token = '';
        $last_retry_token = '';
        foreach (($fixture['steps'] ?? []) as $step) {
            $op = $step['op'];
            if ($op === 'members') {
                $results[] = $format(wp_mem_ownership_list_members($step['actorId'] ?? 0));
            } elseif ($op === 'preview') {
                $res = $format(wp_mem_ownership_preview_transfer($step['from'], $step['to'], $step['actorId'] ?? 0));
                if (!$res['isError'] && isset($res['value']['previewToken'])) {
                    $last_preview_token = (string) $res['value']['previewToken'];
                }
                $results[] = $res;
            } elseif ($op === 'confirm') {
                $token = $step['token'] ?? '';
                if ($token === '@lastPreview') {
                    $token = $last_preview_token;
                } elseif ($token === '@lastRetry') {
                    $token = $last_retry_token;
                }
                $res = $format(wp_mem_ownership_confirm_transfer($step['from'], $step['to'], $token, $step['confirm'], $step['actorId'] ?? 0));
                if (!$res['isError'] && !empty($res['value']['retryPreviewToken'])) {
                    $last_retry_token = (string) $res['value']['retryPreviewToken'];
                }
                $results[] = $res;
            } elseif ($op === 'addPost') {
                $p = $step['post'];
                $STATE['posts'][(int) $p['ID']] = $p;
                $results[] = ['isError' => false, 'value' => 'added'];
            } elseif ($op === 'clearFailures') {
                $STATE['fail_post_ids'] = [];
                $results[] = ['isError' => false, 'value' => 'cleared'];
            } elseif ($op === 'blockers') {
                $results[] = ['isError' => false, 'value' => wp_mem_ownership_get_removal_blockers($step['user'], $step['actorId'] ?? 0)];
            }
        }

        echo json_encode([
            'results' => $results,
            'posts' => $STATE['posts'],
            'meta' => $STATE['meta'],
            'updateCalls' => $STATE['update_calls'],
            'usersRemaining' => array_keys($STATE['users']),
        ]);
    `;

    const raw = execFileSync('php', ['-r', script, modulePath, JSON.stringify(scenario)], {
        encoding: 'utf8',
    });
    return JSON.parse(raw);
}

const OWNER_CAPS = [
    'read',
    'delete_users',
    'remove_users',
    'list_users',
    'edit_pages',
    'edit_posts',
    'edit_others_pages',
    'edit_others_posts',
    'edit_private_pages',
    'edit_private_posts',
];

const SUCCESSOR_CAPS = [
    'read',
    'edit_pages',
    'edit_posts',
    'edit_private_pages',
    'edit_private_posts',
];

function baseUsers() {
    return [
        { ID: 1, user_login: 'owner', display_name: 'Workspace Owner', roles: ['administrator'], caps: OWNER_CAPS, sites: [1] },
        { ID: 2, user_login: 'departing', display_name: 'Departing Member', roles: ['editor'], caps: [...SUCCESSOR_CAPS, 'edit_others_pages', 'edit_others_posts'], sites: [1] },
        { ID: 3, user_login: 'successor', display_name: 'Successor Member', roles: ['editor'], caps: SUCCESSOR_CAPS, sites: [1] },
        { ID: 4, user_login: 'reader', display_name: 'Read Only', roles: ['subscriber'], caps: ['read'], sites: [1] },
        { ID: 5, user_login: 'other', display_name: 'Other Author', roles: ['editor'], caps: SUCCESSOR_CAPS, sites: [1] },
        { ID: 6, user_login: 'offsite', display_name: 'Other Site Admin', roles: ['administrator'], caps: OWNER_CAPS, sites: [2] },
        { ID: 7, user_login: 'no_private', display_name: 'Draft Writer', roles: ['custom'], caps: ['read', 'edit_pages', 'edit_posts'], sites: [1] },
    ];
}

test('#359 selects only supported workspace types and associated media for the departing author and reports exclusions', () => {
    const out = runPhpScenario({
        siteId: 1,
        actorId: 1,
        users: baseUsers(),
        posts: [
            { ID: 10, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Parent doc', post_content: 'Links to [child] and media wp-image-16', post_parent: 0, menu_order: 2 },
            { ID: 11, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Child doc', post_content: 'Child body', post_parent: 10, menu_order: 1 },
            { ID: 12, post_author: 2, post_type: 'post', post_status: 'publish', post_title: 'Public note', post_content: 'Note body', post_parent: 0 },
            { ID: 13, post_author: 2, post_type: 'wp_mem_db', post_status: 'private', post_title: 'Roadmap DB', post_content: '', post_parent: 0 },
            { ID: 14, post_author: 2, post_type: 'wp_mem_record', post_status: 'private', post_title: 'Task Alpha', post_content: 'Task details', post_parent: 0 },
            { ID: 15, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Attached Diagram', post_parent: 10 },
            { ID: 16, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Referenced Screenshot', post_parent: 0 },
            { ID: 17, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Unused Upload', post_parent: 0 },
            { ID: 18, post_author: 2, post_type: 'custom_widget', post_status: 'publish', post_title: 'Unrelated Plugin Item', post_parent: 0 },
            { ID: 19, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Widget Image', post_parent: 18 },
            { ID: 20, post_author: 2, post_type: 'revision', post_status: 'inherit', post_title: 'Old Revision', post_parent: 10 },
            { ID: 21, post_author: 2, post_type: 'page', post_status: 'auto-draft', post_title: 'Temp Draft', post_parent: 0 },
            { ID: 22, post_author: 5, post_type: 'page', post_status: 'private', post_title: 'Other Author Page', post_content: 'Untouched', post_parent: 0 },
        ],
        meta: {
            14: { _wp_mem_db: 13, _wp_mem_fields: { status: 'In Progress' } },
        },
        steps: [{ op: 'preview', from: 2, to: 3 }],
    });

    const preview = out.results[0].value;
    assert.equal(out.results[0].isError, false);
    assert.equal(preview.siteId, 1);
    assert.equal(preview.fromUser.id, 2);
    assert.equal(preview.toUser.id, 3);
    assert.deepEqual(preview.counts, { documents: 3, databases: 1, records: 1, media: 2 });
    assert.equal(preview.total, 7);
    assert.deepEqual(preview.items.map((item) => item.id), [13, 10, 11, 12, 14, 15, 16]);
    assert.equal(preview.excluded.unrelatedTypes, 1);
    assert.equal(preview.excluded.unassociatedMedia, 2);
    assert.equal(preview.excluded.internal, 2);
    assert.equal(preview.excluded.unauthorizedObjects, 0);
    assert.equal(preview.coreRemoval.deletesAccount, false);
    assert.equal(preview.coreRemoval.scopedToSite, true);
    assert.equal(out.updateCalls.length, 0);
});

test('#359 enforces user-level, site-level, successor-eligibility and object-level authorization', () => {
    const basePosts = [
        { ID: 30, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Editable Doc', post_parent: 0 },
        { ID: 31, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Protected Doc', post_parent: 0 },
    ];

    const out = runPhpScenario({
        siteId: 1,
        actorId: 1,
        users: baseUsers(),
        posts: basePosts,
        deniedEditPosts: [31],
        steps: [
            // Non-owner (editor without delete_users/remove_users) is forbidden.
            { op: 'preview', actorId: 3, from: 2, to: 1 },
            // Subscriber is forbidden.
            { op: 'preview', actorId: 4, from: 2, to: 3 },
            // Off-site admin is forbidden on site 1.
            { op: 'preview', actorId: 6, from: 2, to: 3 },
            // Identical source and target rejected.
            { op: 'preview', actorId: 1, from: 2, to: 2 },
            // Missing source or target rejected.
            { op: 'preview', actorId: 1, from: 0, to: 3 },
            { op: 'preview', actorId: 1, from: 2, to: 999 },
            // Off-site successor rejected (scoped to current site).
            { op: 'preview', actorId: 1, from: 2, to: 6 },
            // Ineligible subscriber successor rejected.
            { op: 'preview', actorId: 1, from: 2, to: 4 },
            // Successor lacking edit_private_pages rejected when private pages exist.
            { op: 'preview', actorId: 1, from: 2, to: 7 },
            // Authorized owner sees object 30 included and object 31 excluded as unauthorized.
            { op: 'preview', actorId: 1, from: 2, to: 3 },
        ],
    });

    assert.equal(out.results[0].code, 'wp_mem_ownership_forbidden');
    assert.equal(out.results[1].code, 'wp_mem_ownership_forbidden');
    assert.equal(out.results[2].code, 'wp_mem_ownership_forbidden');
    assert.equal(out.results[3].code, 'wp_mem_ownership_same_user');
    assert.equal(out.results[4].code, 'wp_mem_ownership_missing_source');
    assert.equal(out.results[5].code, 'wp_mem_ownership_invalid_target');
    assert.equal(out.results[6].code, 'wp_mem_ownership_invalid_target');
    assert.equal(out.results[7].code, 'wp_mem_ownership_ineligible_target');
    assert.equal(out.results[8].code, 'wp_mem_ownership_ineligible_target');

    const ok = out.results[9].value;
    assert.equal(out.results[9].isError, false);
    assert.deepEqual(ok.items.map((item) => item.id), [30]);
    assert.equal(ok.excluded.unauthorizedObjects, 1);
    assert.equal(ok.excludedItems[0].id, 31);
    assert.equal(ok.excludedItems[0].reason, 'unauthorized');
});

test('#359 rejects unconfirmed requests and changed previews without modifying any posts', () => {
    const out = runPhpScenario({
        siteId: 1,
        actorId: 1,
        users: baseUsers(),
        posts: [
            { ID: 40, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Initial Doc', post_parent: 0 },
        ],
        steps: [
            { op: 'preview', from: 2, to: 3 },
            // Cancellation / unconfirmed request writes nothing.
            { op: 'confirm', from: 2, to: 3, token: '@lastPreview', confirm: false },
            // Mutate departing user's content after preview.
            { op: 'addPost', post: { ID: 41, post_author: 2, post_type: 'page', post_status: 'draft', post_title: 'Late Draft', post_parent: 0 } },
            // Preview again after the content change; the stale-token confirm runs below.
            { op: 'preview', from: 2, to: 3 },
        ],
    });

    const firstToken = out.results[0].value.previewToken;
    assert.equal(out.results[1].isError, true);
    assert.equal(out.results[1].code, 'wp_mem_ownership_confirmation_required');

    // Run explicit stale-token confirm directly.
    const conflict = runPhpScenario({
        siteId: 1,
        actorId: 1,
        users: baseUsers(),
        posts: [
            { ID: 40, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Initial Doc', post_parent: 0 },
            { ID: 41, post_author: 2, post_type: 'page', post_status: 'draft', post_title: 'Late Draft', post_parent: 0 },
        ],
        steps: [
            { op: 'confirm', from: 2, to: 3, token: firstToken, confirm: true },
        ],
    });

    assert.equal(conflict.results[0].isError, true);
    assert.equal(conflict.results[0].code, 'wp_mem_ownership_preview_changed');
    assert.equal(conflict.results[0].data.status, 409);
    assert.equal(conflict.results[0].data.preview.total, 2);
    assert.equal(conflict.updateCalls.length, 0);
    assert.equal(conflict.posts[40].post_author, 2);
    assert.equal(conflict.posts[41].post_author, 2);
});

test('#359 surfaces partial write failures, allows safe retry, and preserves hierarchy, grants, private status and other authors', () => {
    const grants = [{ id: 'grt_1', page_id: 50, user_id: 4, level: 'view', revoked_at: 0, expires_at: 0 }];
    const out = runPhpScenario({
        siteId: 1,
        actorId: 1,
        users: baseUsers(),
        posts: [
            { ID: 50, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Private Root', post_content: 'Root with link to 51', post_parent: 0, menu_order: 3 },
            { ID: 51, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Nested Child', post_content: 'Child content', post_parent: 50, menu_order: 4 },
            { ID: 52, post_author: 2, post_type: 'wp_mem_db', post_status: 'private', post_title: 'Client DB', post_content: '', post_parent: 0 },
            { ID: 53, post_author: 2, post_type: 'wp_mem_record', post_status: 'private', post_title: 'Client Row', post_content: 'Row body', post_parent: 0 },
            { ID: 54, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Spec PDF', post_parent: 50 },
            { ID: 55, post_author: 5, post_type: 'page', post_status: 'private', post_title: 'Unaffected Author Page', post_content: 'Stay put', post_parent: 0 },
        ],
        meta: {
            50: { _wp_mem_sharing_grants: grants },
            53: { _wp_mem_db: 52, _wp_mem_fields: { priority: 'High' } },
        },
        failPostIds: [51],
        steps: [
            { op: 'preview', from: 2, to: 3 },
            { op: 'confirm', from: 2, to: 3, token: '@lastPreview', confirm: true },
            { op: 'clearFailures' },
            { op: 'confirm', from: 2, to: 3, token: '@lastRetry', confirm: true },
        ],
    });

    const partial = out.results[1].value;
    assert.equal(out.results[1].isError, false);
    assert.equal(partial.completed, false);
    assert.equal(partial.status, 'partial');
    assert.equal(partial.transferredCount, 4);
    assert.equal(partial.failedCount, 1);
    assert.equal(partial.failed[0].id, 51);
    assert.equal(partial.failed[0].code, 'db_write_failed');
    assert.equal(partial.remainingCount, 1);
    assert.ok(partial.retryPreviewToken.length > 0);

    // Retry transfers only the remaining failed item (51).
    const retry = out.results[3].value;
    assert.equal(out.results[3].isError, false);
    assert.equal(retry.completed, true);
    assert.equal(retry.status, 'completed');
    assert.equal(retry.transferredCount, 1);
    assert.deepEqual(retry.transferredIds, [51]);
    assert.equal(retry.failedCount, 0);
    assert.equal(retry.remainingCount, 0);

    // Verify all 5 items now belong to successor (3) with preserved state.
    for (const id of [50, 51, 52, 53, 54]) {
        assert.equal(out.posts[id].post_author, 3, 'Post ' + id + ' reassigned to successor');
    }
    assert.equal(out.posts[50].post_status, 'private');
    assert.equal(out.posts[50].menu_order, 3);
    assert.equal(out.posts[51].post_parent, 50);
    assert.equal(out.posts[51].post_status, 'private');
    assert.equal(out.posts[54].post_parent, 50);
    assert.deepEqual(out.meta[50]._wp_mem_sharing_grants, grants);
    assert.equal(out.meta[53]._wp_mem_db, 52);
    assert.deepEqual(out.meta[53]._wp_mem_fields, { priority: 'High' });

    // Other author untouched and departing account NOT deleted.
    assert.equal(out.posts[55].post_author, 5);
    assert.ok(out.usersRemaining.includes(2));
});

test('#359 lists only current-site members with accurate counts, supports remove_users owners, and rejects empty transfers', () => {
    const multisiteOwner = {
        ID: 10,
        user_login: 'site_admin',
        display_name: 'Site Admin',
        roles: ['administrator'],
        caps: ['read', 'remove_users', 'list_users', 'edit_pages', 'edit_posts', 'edit_others_pages', 'edit_others_posts', 'edit_private_pages', 'edit_private_posts'],
        sites: [1],
    };
    const out = runPhpScenario({
        siteId: 1,
        isMultisite: true,
        actorId: 10,
        users: [...baseUsers(), multisiteOwner],
        posts: [
            { ID: 60, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Single Page', post_parent: 0 },
        ],
        steps: [
            { op: 'members', actorId: 10 },
            // Member 5 has zero workspace items: preview shows canConfirm=false and confirm rejects cleanly.
            { op: 'preview', actorId: 10, from: 5, to: 3 },
            { op: 'confirm', actorId: 10, from: 5, to: 3, token: '@lastPreview', confirm: true },
        ],
    });

    const list = out.results[0].value;
    assert.equal(out.results[0].isError, false);
    assert.equal(list.siteId, 1);
    assert.equal(list.coreRemoval.isMultisite, true);
    assert.equal(list.coreRemoval.deletesAccount, false);
    // Off-site user (ID 6) is excluded from members and successors.
    assert.equal(list.members.some((m) => m.id === 6), false);
    assert.equal(list.successors.some((s) => s.id === 6), false);
    // Subscriber (ID 4) is in members but NOT eligible successors.
    assert.equal(list.members.some((m) => m.id === 4), true);
    assert.equal(list.successors.some((s) => s.id === 4), false);
    const departing = list.members.find((m) => m.id === 2);
    assert.equal(departing.counts.total, 1);
    assert.equal(departing.counts.documents, 1);

    // Empty transfer preview cannot be confirmed.
    assert.equal(out.results[1].value.total, 0);
    assert.equal(out.results[1].value.canConfirm, false);
    assert.equal(out.results[2].isError, true);
    assert.equal(out.results[2].code, 'wp_mem_ownership_nothing_to_transfer');
});

test('#359 reconciles mixed inventory removal blockers across preview, partial failure, retry, and #352 member removal', () => {
    const out = runPhpScenario({
        siteId: 1,
        actorId: 1,
        users: baseUsers(),
        posts: [
            { ID: 70, post_author: 2, post_type: 'page', post_status: 'private', post_title: 'Mixed Page', post_parent: 0 },
            { ID: 71, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Attached Asset', post_parent: 70 },
            { ID: 72, post_author: 2, post_type: 'attachment', post_status: 'inherit', post_title: 'Unattached Upload', post_parent: 0 },
            { ID: 73, post_author: 2, post_type: 'custom_widget', post_status: 'publish', post_title: 'Unrelated Widget', post_parent: 0 },
        ],
        failPostIds: [71],
        steps: [
            { op: 'preview', from: 2, to: 3 },
            { op: 'confirm', from: 2, to: 3, token: '@lastPreview', confirm: true },
            { op: 'clearFailures' },
            { op: 'confirm', from: 2, to: 3, token: '@lastRetry', confirm: true },
            { op: 'preview', from: 2, to: 3 },
            { op: 'blockers', user: 2 },
        ],
    });

    // 1. Initial preview projects the 2 non-workspace blockers that will remain after transfer.
    const initialPreview = out.results[0].value;
    assert.equal(initialPreview.total, 2);
    assert.equal(initialPreview.removalBlockers.total, 2);
    assert.equal(initialPreview.removalBlockers.workspaceCount, 0);
    assert.equal(initialPreview.removalBlockers.unassociatedMedia, 1);
    assert.equal(initialPreview.removalBlockers.unrelatedTypes, 1);
    assert.equal(initialPreview.removalBlockers.canRemoveDirectly, false);
    assert.equal(initialPreview.removalBlockers.requiresCoreReassignment, true);
    assert.deepEqual(initialPreview.removalBlockers.items.map((item) => item.id), [72, 73]);
    assert.match(initialPreview.removalBlockers.guidance, /Attribute all content to/i);

    // 2. Partial failure reports the 1 failed workspace item PLUS the 2 non-workspace items.
    const partial = out.results[1].value;
    assert.equal(partial.status, 'partial');
    assert.equal(partial.removalBlockers.workspaceCount, 1);
    assert.equal(partial.removalBlockers.nonWorkspaceTotal, 2);
    assert.equal(partial.removalBlockers.total, 3);

    // 3. Retry finishes the workspace item; unattached upload and unrelated CPT stay untouched and surfaced.
    const retried = out.results[3].value;
    assert.equal(retried.completed, true);
    assert.equal(retried.transferredCount, 1);
    assert.equal(retried.removalBlockers.workspaceCount, 0);
    assert.equal(retried.removalBlockers.unassociatedMedia, 1);
    assert.equal(retried.removalBlockers.unrelatedTypes, 1);
    assert.equal(retried.removalBlockers.total, 2);
    assert.equal(retried.removalBlockers.canRemoveDirectly, false);
    assert.equal(retried.removalBlockers.requiresCoreReassignment, true);
    assert.equal(out.posts[70].post_author, 3);
    assert.equal(out.posts[71].post_author, 3);
    assert.equal(out.posts[72].post_author, 2);
    assert.equal(out.posts[73].post_author, 2);

    // 4. Repeat preview and live blocker scan agree 100% with post-retry blockers.
    const repeatPreview = out.results[4].value;
    const liveBlockers = out.results[5].value;
    assert.equal(repeatPreview.total, 0);
    assert.equal(repeatPreview.canConfirm, false);
    assert.deepEqual(repeatPreview.removalBlockers, liveBlockers);
    assert.deepEqual(retried.removalBlockers, liveBlockers);

    // 5. #352 member removal validation surfaces the exact reconciled blockers and guidance.
    const adminRemovalCheck = JSON.parse(execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        require $argv[1];
        $blockers = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        echo json_encode([
            'blocked' => wp_mem_admin_validate_member_removal([
                'canRemoveUsers' => true,
                'canRemoveTarget' => true,
                'actorId' => 1,
                'targetId' => 2,
                'targetExists' => true,
                'sameSite' => true,
                'targetIsAdmin' => false,
                'adminCount' => 1,
                'isMultisite' => false,
                'authoredContentCount' => $blockers['total'],
                'blockers' => $blockers,
            ]),
            'clean' => wp_mem_admin_validate_member_removal([
                'canRemoveUsers' => true,
                'canRemoveTarget' => true,
                'actorId' => 1,
                'targetId' => 2,
                'targetExists' => true,
                'sameSite' => true,
                'targetIsAdmin' => false,
                'adminCount' => 1,
                'isMultisite' => false,
                'authoredContentCount' => 0,
                'blockers' => ['total' => 0, 'workspaceCount' => 0, 'nonWorkspaceTotal' => 0, 'canRemoveDirectly' => true],
            ]),
        ], JSON_THROW_ON_ERROR);
    `, adminModulePath, JSON.stringify(liveBlockers)], { encoding: 'utf8' }));

    assert.equal(adminRemovalCheck.blocked.ok, false);
    assert.equal(adminRemovalCheck.blocked.status, 409);
    assert.equal(adminRemovalCheck.blocked.message, liveBlockers.guidance);
    assert.deepEqual(adminRemovalCheck.blocked.blockers, liveBlockers);
    assert.deepEqual(adminRemovalCheck.clean, { ok: true });
});
