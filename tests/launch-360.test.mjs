import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    decodeBase64Bytes,
    formatSnapshotBytes,
    formatSnapshotCounts,
    isRestoreConfirmationReady,
    validateSnapshotFileSelection,
} from '../src/admin/backup.mjs';

const backupPhp = fileURLToPath(new URL('../includes/backup.php', import.meta.url));

/**
 * Run an isolated PHP scenario against includes/backup.php using an in-memory
 * WordPress test harness with real ZipArchive and disposable temp directories.
 */
function runBackupPhp(scenario, payload = {}) {
    const script = String.raw`
        $backupFile = $argv[1];
        $scenario   = $argv[2];
        $input      = json_decode(stream_get_contents(STDIN), true) ?: [];

        $tmpRoot = sys_get_temp_dir() . '/wpmem-u360-' . bin2hex(random_bytes(6));
        mkdir($tmpRoot . '/webroot/wp-admin/includes', 0700, true);
        mkdir($tmpRoot . '/webroot/wp-content/uploads', 0700, true);
        mkdir($tmpRoot . '/private-backups', 0700, true);
        foreach (['image.php', 'file.php', 'media.php'] as $inc) {
            file_put_contents($tmpRoot . '/webroot/wp-admin/includes/' . $inc, "<?php\n");
        }

        define('ABSPATH', $tmpRoot . '/webroot/');
        define('WP_CONTENT_DIR', $tmpRoot . '/webroot/wp-content');
        define('WP_MEM_BACKUP_DIR', $tmpRoot . '/private-backups');

        class WP_Error {
            public $code;
            public $message;
            public $data;
            public function __construct($code = '', $message = '', $data = '') {
                $this->code = $code; $this->message = $message; $this->data = $data;
            }
            public function get_error_code() { return $this->code; }
            public function get_error_message() { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
        #[AllowDynamicProperties]
        class WP_Post {
            public $ID = 0; public $post_type = 'page'; public $post_title = '';
            public $post_name = ''; public $post_content = ''; public $post_excerpt = '';
            public $post_status = 'private'; public $post_parent = 0; public $menu_order = 0;
            public $post_author = 1; public $post_date = '2026-12-19 00:00:00';
            public $post_date_gmt = '2026-12-19 00:00:00';
            public $post_modified_gmt = '2026-12-19 00:00:00'; public $comment_status = 'open';
            public $ping_status = 'closed'; public $post_password = ''; public $post_mime_type = '';
            public function __construct($data = []) { foreach ($data as $k => $v) $this->$k = $v; }
        }
        class WP_User {
            public $ID = 0; public $user_login = ''; public $user_email = '';
            public $display_name = ''; public $roles = []; public $caps = [];
            public function __construct($data = []) { foreach ($data as $k => $v) $this->$k = $v; }
        }
        class WP_Comment {
            public $comment_ID = 0; public $comment_post_ID = 0; public $comment_parent = 0;
            public $user_id = 0; public $comment_author = ''; public $comment_author_email = '';
            public $comment_content = ''; public $comment_approved = '1'; public $comment_type = 'comment';
            public $comment_date_gmt = '2026-12-19 00:00:00';
            public function __construct($data = []) { foreach ($data as $k => $v) $this->$k = $v; }
        }

        $GLOBALS['state'] = [
            'siteUrl' => 'http://source.example.test',
            'siteName' => 'Source Workspace',
            'currentUser' => 1,
            'users' => [],
            'posts' => [],
            'meta' => [],
            'attached' => [],
            'comments' => [],
            'commentMeta' => [],
            'options' => [],
            'userOptions' => [],
            'transients' => [],
            'filters' => [],
            'indexed' => [],
            'nextPostId' => 10,
            'nextCommentId' => 100,
            'uploadDir' => $tmpRoot . '/webroot/wp-content/uploads',
        ];

        function is_wp_error($v) { return $v instanceof WP_Error; }
        function add_action() {}
        function add_filter($tag, $fn) { $GLOBALS['state']['filters'][$tag][] = $fn; }
        function apply_filters($tag, $value, ...$args) {
            foreach ($GLOBALS['state']['filters'][$tag] ?? [] as $fn) {
                $value = $fn($value, ...$args);
            }
            return $value;
        }
        function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
        function wp_slash($v) { return $v; }
        function maybe_unserialize($v) { return $v; }
        function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0700, true); }
        function get_temp_dir() { return sys_get_temp_dir() . '/'; }
        function get_current_blog_id() { return 1; }
        function get_bloginfo($show = '') { return 'name' === $show ? $GLOBALS['state']['siteName'] : '7.2'; }
        function home_url($path = '/') { return rtrim($GLOBALS['state']['siteUrl'], '/') . $path; }
        function site_url($path = '/') { return home_url($path); }
        function admin_url($path = '/') { return rtrim($GLOBALS['state']['siteUrl'], '/') . '/wp-admin/' . ltrim($path, '/'); }
        function wp_mem_entry_workspace_url() { return home_url('/'); }
        function wp_upload_dir() {
            return [
                'basedir' => $GLOBALS['state']['uploadDir'],
                'baseurl' => home_url('/wp-content/uploads'),
            ];
        }
        function get_current_user_id() { return (int) $GLOBALS['state']['currentUser']; }
        function is_user_logged_in() { return get_current_user_id() > 0; }
        function wp_get_current_user() { return $GLOBALS['state']['users'][get_current_user_id()] ?? new WP_User(); }
        function get_userdata($id) { return $GLOBALS['state']['users'][(int) $id] ?? false; }
        function get_user_by($field, $value) {
            foreach ($GLOBALS['state']['users'] as $u) {
                if ('login' === $field && $u->user_login === $value) return $u;
                if ('email' === $field && $u->user_email === $value) return $u;
            }
            return false;
        }
        function current_user_can($cap) {
            $u = wp_get_current_user();
            return in_array($cap, $u->caps, true);
        }
        function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
        function sanitize_email($s) { return filter_var((string) $s, FILTER_SANITIZE_EMAIL); }
        function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
        function sanitize_title($s) { return trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) $s)), '-'); }
        function sanitize_file_name($s) { return preg_replace('/[^a-zA-Z0-9._-]/', '-', basename((string) $s)); }
        function get_date_from_gmt($d) { return $d; }
        function wp_rand() { return random_int(1, 999999); }
        function get_option($k, $default = false) { return array_key_exists($k, $GLOBALS['state']['options']) ? $GLOBALS['state']['options'][$k] : $default; }
        function update_option($k, $v) { $GLOBALS['state']['options'][$k] = $v; return true; }
        function get_user_option($k, $uid) { return $GLOBALS['state']['userOptions'][$uid][$k] ?? false; }
        function update_user_option($uid, $k, $v) { $GLOBALS['state']['userOptions'][$uid][$k] = $v; return true; }
        function set_transient($k, $v) { $GLOBALS['state']['transients'][$k] = $v; return true; }
        function get_transient($k) { return $GLOBALS['state']['transients'][$k] ?? false; }
        function delete_transient($k) { unset($GLOBALS['state']['transients'][$k]); return true; }

        function get_post($id) { return $GLOBALS['state']['posts'][(int) $id] ?? null; }
        function get_permalink($id) { return home_url('/?page_id=' . (int) $id); }
        function wp_get_attachment_url($id) {
            $f = $GLOBALS['state']['attached'][(int) $id] ?? '';
            return '' !== $f ? home_url('/wp-content/uploads/' . basename($f)) : '';
        }
        function get_attached_file($id) { return $GLOBALS['state']['attached'][(int) $id] ?? ''; }
        function get_post_meta($id, $key = '', $single = false) {
            $all = $GLOBALS['state']['meta'][(int) $id] ?? [];
            if ('' === $key) {
                $out = [];
                foreach ($all as $k => $v) $out[$k] = [$v];
                return $out;
            }
            if (!array_key_exists($key, $all)) return $single ? '' : [];
            return $single ? $all[$key] : [$all[$key]];
        }
        function update_post_meta($id, $key, $value) {
            $GLOBALS['state']['meta'][(int) $id][$key] = $value;
            return true;
        }
        function delete_post_meta($id, $key) {
            unset($GLOBALS['state']['meta'][(int) $id][$key]);
            return true;
        }
        function get_posts($args = []) {
            $types = (array) ($args['post_type'] ?? ['post']);
            $statuses = (array) ($args['post_status'] ?? ['publish']);
            $meta_key = $args['meta_key'] ?? '';
            $meta_val = $args['meta_value'] ?? null;
            $out = [];
            foreach ($GLOBALS['state']['posts'] as $p) {
                if (!in_array($p->post_type, $types, true)) continue;
                if (!in_array($p->post_status, $statuses, true)) continue;
                if ('' !== $meta_key && (string) get_post_meta($p->ID, $meta_key, true) !== (string) $meta_val) continue;
                $out[] = ('ids' === ($args['fields'] ?? '')) ? $p->ID : $p;
            }
            if (!empty($args['posts_per_page']) && $args['posts_per_page'] > 0) {
                $out = array_slice($out, 0, (int) $args['posts_per_page']);
            }
            return $out;
        }
        function wp_insert_post($arr) {
            $id = $GLOBALS['state']['nextPostId']++;
            $arr['ID'] = $id;
            $GLOBALS['state']['posts'][$id] = new WP_Post($arr);
            return $id;
        }
        function wp_update_post($arr) {
            $id = (int) ($arr['ID'] ?? 0);
            if (!isset($GLOBALS['state']['posts'][$id])) return new WP_Error('missing', 'Missing post');
            foreach ($arr as $k => $v) $GLOBALS['state']['posts'][$id]->$k = $v;
            return $id;
        }
        function wp_upload_bits($name, $deprecated, $bits) {
            $dir = $GLOBALS['state']['uploadDir'];
            if (!is_dir($dir)) mkdir($dir, 0700, true);
            $safe = sanitize_file_name($name);
            $dest = $dir . '/' . $safe;
            $n = 1;
            while (file_exists($dest)) {
                $dest = $dir . '/' . ($n++) . '-' . $safe;
            }
            file_put_contents($dest, $bits);
            return ['file' => $dest, 'url' => home_url('/wp-content/uploads/' . basename($dest)), 'error' => false];
        }
        function wp_insert_attachment($arr, $file) {
            $arr['post_type'] = 'attachment';
            $arr['post_status'] = 'inherit';
            $id = wp_insert_post($arr);
            $GLOBALS['state']['attached'][$id] = $file;
            return $id;
        }
        function wp_generate_attachment_metadata($id, $file) { return ['file' => basename($file)]; }
        function wp_update_attachment_metadata($id, $meta) { update_post_meta($id, '_wp_attachment_metadata', $meta); return true; }
        function get_comments($args = []) {
            $out = [];
            foreach ($GLOBALS['state']['comments'] as $c) {
                if ($c->comment_type === 'note' && !in_array($args['type'] ?? '', ['all', 'note'], true)) continue;
                if (!empty($args['post__in']) && !in_array($c->comment_post_ID, $args['post__in'], true)) continue;
                if (!empty($args['post_id']) && (int) $c->comment_post_ID !== (int) $args['post_id']) continue;
                if (!empty($args['meta_key']) && (string) get_comment_meta($c->comment_ID, $args['meta_key'], true) !== (string) $args['meta_value']) continue;
                $out[] = $c;
            }
            if (!empty($args['count'])) return count($out);
            return $out;
        }
        function wp_insert_comment($arr) {
            $id = $GLOBALS['state']['nextCommentId']++;
            $arr['comment_ID'] = $id;
            $GLOBALS['state']['comments'][$id] = new WP_Comment($arr);
            return $id;
        }
        function get_comment_meta($id, $key, $single = false) {
            $val = $GLOBALS['state']['commentMeta'][(int) $id][$key] ?? '';
            return $single ? $val : [$val];
        }
        function update_comment_meta($id, $key, $val) {
            $GLOBALS['state']['commentMeta'][(int) $id][$key] = $val;
            return true;
        }
        function wp_mem_databases_get_schema($db_id) {
            $s = get_post_meta((int) $db_id, '_wp_mem_db_schema', true);
            return is_array($s) ? $s : [];
        }
        function wp_mem_index_installed() { return true; }
        function wp_mem_index_record($id) { $GLOBALS['state']['indexed'][$id] = true; return true; }

        require_once dirname($backupFile) . '/../wp-mem.php';
        require $backupFile;

        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=');

        $resetTarget = static function ($includeMissingUser = false) use ($tmpRoot) {
            $targetUploads = $tmpRoot . '/webroot/wp-content/uploads-target';
            @mkdir($targetUploads, 0700, true);
            $GLOBALS['state']['siteUrl'] = 'http://target.example.test';
            $GLOBALS['state']['siteName'] = 'Recovered Workspace';
            $GLOBALS['state']['posts'] = [];
            $GLOBALS['state']['meta'] = [];
            $GLOBALS['state']['attached'] = [];
            $GLOBALS['state']['comments'] = [];
            $GLOBALS['state']['commentMeta'] = [];
            $GLOBALS['state']['options'] = [];
            $GLOBALS['state']['userOptions'] = [];
            $GLOBALS['state']['transients'] = [];
            $GLOBALS['state']['indexed'] = [];
            $GLOBALS['state']['nextPostId'] = 500;
            $GLOBALS['state']['nextCommentId'] = 900;
            $GLOBALS['state']['uploadDir'] = $targetUploads;
            $GLOBALS['state']['users'] = [
                1 => new WP_User(['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'display_name' => 'Admin', 'roles' => ['administrator'], 'caps' => ['read', 'manage_options', 'edit_pages', 'upload_files']]),
                20 => new WP_User(['ID' => 20, 'user_login' => 'editor', 'user_email' => 'editor@example.test', 'display_name' => 'Editor', 'roles' => ['editor'], 'caps' => ['read', 'edit_pages']]),
            ];
            if ($includeMissingUser) {
                $GLOBALS['state']['users'][30] = new WP_User(['ID' => 30, 'user_login' => 'former_member', 'user_email' => 'former@example.test', 'display_name' => 'Former Member', 'roles' => ['subscriber'], 'caps' => ['read']]);
            }
            $GLOBALS['state']['currentUser'] = 1;
        };

        $seedSource = static function () use ($pngBytes) {
            $GLOBALS['state']['users'] = [
                1 => new WP_User(['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'display_name' => 'Admin', 'roles' => ['administrator'], 'caps' => ['read', 'manage_options', 'edit_pages', 'upload_files']]),
                2 => new WP_User(['ID' => 2, 'user_login' => 'editor', 'user_email' => 'editor@example.test', 'display_name' => 'Editor', 'roles' => ['editor'], 'caps' => ['read', 'edit_pages']]),
                3 => new WP_User(['ID' => 3, 'user_login' => 'former_member', 'user_email' => 'former@example.test', 'display_name' => 'Former Member', 'roles' => ['subscriber'], 'caps' => ['read']]),
            ];
            $GLOBALS['state']['currentUser'] = 1;

            $up = wp_upload_bits('architecture.png', null, $pngBytes);
            $attId = wp_insert_attachment(['post_title' => 'Architecture diagram', 'post_mime_type' => 'image/png', 'post_author' => 1], $up['file']);
            update_post_meta($attId, '_wp_attachment_image_alt', 'System topology');

            $parentId = wp_insert_post([
                'post_type' => 'page', 'post_title' => 'Engineering Handbook', 'post_name' => 'engineering-handbook',
                'post_status' => 'publish', 'post_author' => 1,
                'post_content' => '<p>See <a href="http://source.example.test/?page_id=12">Runbook</a></p><img class="wp-image-' . $attId . '" src="' . wp_get_attachment_url($attId) . '" />',
            ]);
            update_post_meta($parentId, '_wp_mem_explicit_public', '1');
            update_post_meta($parentId, '_custom_tag', 'core-ops');
            update_post_meta($parentId, '_my_api_secret_token', 'omit-meta');
            update_post_meta($parentId, '_wp_mem_sharing_links', [['id' => 'lnk_1', 'tokenHash' => 'omit-link']]);
            update_post_meta($parentId, '_wp_mem_sharing_invites', [['id' => 'inv_1', 'tokenHash' => 'omit-invite']]);

            $childId = wp_insert_post([
                'post_type' => 'page', 'post_title' => 'Incident Runbook', 'post_name' => 'incident-runbook',
                'post_status' => 'private', 'post_parent' => $parentId, 'post_author' => 3,
                'post_content' => 'Private recovery steps with link #/read/' . $parentId,
            ]);
            update_post_meta($parentId, '_wp_mem_wiki_home', '1');
            update_post_meta($parentId, '_wp_mem_wiki_sections', [
                ['key' => 'troubleshooting', 'label' => 'Troubleshooting'],
                ['key' => 'faqs', 'label' => 'FAQs'],
            ]);
            update_post_meta($childId, '_wp_mem_wiki_category', 'troubleshooting');
            update_post_meta($childId, '_wp_mem_wiki_section_home', $parentId);
            update_post_meta($childId, '_wp_mem_wiki_review_status', 'verified');
            update_post_meta($childId, '_wp_mem_wiki_reviewed_by', 2);
            update_post_meta($childId, '_wp_mem_sharing_grants', [
                ['id' => 'grt_ed', 'page_id' => $childId, 'user_id' => 2, 'email' => 'editor@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0],
                ['id' => 'grt_missing', 'page_id' => $childId, 'user_id' => 3, 'email' => 'former@example.test', 'level' => 'view', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0],
            ]);

            $pwPageId = wp_insert_post([
                'post_type' => 'page', 'post_title' => 'Protected Spec', 'post_name' => 'protected-spec',
                'post_status' => 'publish', 'post_password' => 'top-secret-pass', 'post_author' => 1,
                'post_content' => 'Protected content',
            ]);
            update_post_meta($pwPageId, '_wp_mem_explicit_public', '1');
            // Legacy backups have a category but no origin handbook.
            update_post_meta($pwPageId, '_wp_mem_wiki_category', 'guide');

            $projectsDb = wp_insert_post(['post_type' => 'wp_mem_db', 'post_title' => 'Projects', 'post_status' => 'publish', 'post_author' => 1]);
            $tasksDb = wp_insert_post(['post_type' => 'wp_mem_db', 'post_title' => 'Tasks', 'post_status' => 'private', 'post_author' => 1]);
            update_post_meta($tasksDb, '_wp_mem_title_column', 'Task Item');
            update_post_meta($tasksDb, '_custom_db_flag', 'ops-tracker');
            update_post_meta($tasksDb, '_wp_mem_sharing_grants', [
                ['id' => 'grt_db_ed', 'page_id' => $tasksDb, 'user_id' => 2, 'email' => 'editor@example.test', 'level' => 'view', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0],
                ['id' => 'grt_db_missing', 'page_id' => $tasksDb, 'user_id' => 3, 'email' => 'former@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0],
            ]);
            update_post_meta($parentId, '_wp_mem_resharing_policy', [
                'mode' => 'delegates',
                'max_level' => 'edit',
                'delegates' => [
                    ['page_id' => $parentId, 'user_id' => 2, 'max_level' => 'edit', 'granted_by' => 1, 'granted_at' => time()],
                    ['page_id' => $parentId, 'user_id' => 3, 'max_level' => 'view', 'granted_by' => 1, 'granted_at' => time()],
                ],
                'updated_by' => 1,
                'updated_at' => time(),
            ]);
            update_post_meta($parentId, '_wp_mem_initial_access_policy', [
                'audience' => 'members',
                'defaultLevel' => 'view',
                'grants' => [
                    ['userId' => 2, 'level' => 'edit'],
                    ['userId' => 3, 'level' => 'view'],
                ],
                'updatedBy' => 1,
                'updatedAt' => '2026-12-19T00:00:00Z',
            ]);

            update_post_meta($projectsDb, '_wp_mem_db_schema', [
                ['id' => 'owner', 'name' => 'Owner', 'type' => 'person'],
            ]);
            update_post_meta($tasksDb, '_wp_mem_db_schema', [
                ['id' => 'points', 'name' => 'Points', 'type' => 'number'],
                ['id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => $projectsDb],
                ['id' => 'assignee', 'name' => 'Assignee', 'type' => 'person'],
                ['id' => 'runbookUrl', 'name' => 'Runbook URL', 'type' => 'url'],
            ]);
            update_post_meta($tasksDb, '_wp_mem_db_views', [
                ['id' => 'view_board', 'name' => 'Board', 'layout' => 'board', 'visibility' => 'shared', 'ownerId' => 2],
                ['id' => 'view_ed_priv', 'name' => 'Editor Private', 'layout' => 'table', 'visibility' => 'private', 'ownerId' => 2],
                ['id' => 'view_missing_priv', 'name' => 'Missing Private', 'layout' => 'table', 'visibility' => 'private', 'ownerId' => 3],
            ]);
            update_post_meta($tasksDb, '_wp_mem_db_default_view', 'view_board');

            // Include cross-site workspace page, admin, database and external links on parentId.
            $GLOBALS['state']['posts'][$parentId]->post_content .=
                ' <a href="http://source.example.test/#/read/' . $childId . '">WS Child</a>' .
                ' <a href="http://source.example.test/wp-admin/admin.php?page=wp-mem#/database/' . $tasksDb . '/view_board">WS DB Admin</a>' .
                ' <a href="http://source.example.test/#/database/' . $tasksDb . '">WS DB</a>' .
                ' <a href="https://external.example.org/#/read/' . $childId . '">Ext Hash</a>' .
                ' <a href="https://external.example.org/?page_id=' . $childId . '">Ext Query</a>' .
                ' <a href="http://source.example.test.evil.com/#/database/' . $tasksDb . '">Evil Subdomain</a>';

            $projRec = wp_insert_post(['post_type' => 'wp_mem_record', 'post_title' => 'Reliability Q4', 'post_status' => 'publish', 'post_author' => 1]);
            update_post_meta($projRec, '_wp_mem_db', $projectsDb);
            update_post_meta($projRec, '_wp_mem_fields', ['owner' => 2]);

            $taskRec = wp_insert_post(['post_type' => 'wp_mem_record', 'post_title' => 'Verify restore', 'post_status' => 'private', 'post_author' => 1]);
            update_post_meta($taskRec, '_wp_mem_db', $tasksDb);
            update_post_meta($taskRec, '_wp_mem_fields', [
                'points' => 8,
                'project' => [$projRec],
                'assignee' => 3,
                'runbookUrl' => 'http://source.example.test/#/read/' . $childId,
            ]);
            update_post_meta($taskRec, '_custom_rec_meta', 'verified-meta');
            update_post_meta($taskRec, '_thumbnail_id', $attId);
            update_post_meta($taskRec, '_wp_mem_sharing_grants', [
                ['id' => 'grt_rec_ed', 'page_id' => $taskRec, 'user_id' => 2, 'email' => 'editor@example.test', 'level' => 'edit', 'source' => 'direct', 'granted_by' => 1, 'granted_at' => time(), 'expires_at' => 0, 'revoked_at' => 0],
            ]);

            $cmt1 = wp_insert_comment(['comment_post_ID' => $childId, 'user_id' => 2, 'comment_author' => 'Editor', 'comment_content' => 'Reviewed runbook.']);
            wp_insert_comment(['comment_post_ID' => $childId, 'comment_parent' => $cmt1, 'user_id' => 3, 'comment_author' => 'Former Member', 'comment_content' => 'Follow up.']);
            $noteId = wp_insert_comment(['comment_post_ID' => $childId, 'comment_type' => 'note', 'user_id' => 2, 'comment_content' => 'Check schedule.']);
            update_comment_meta($noteId, '_wp_mem_note_anchor', ['coreNoteId' => $noteId, 'quote' => 'Orchard', 'other' => 'exclude']);
            $auditId = wp_insert_comment(['comment_post_ID' => $childId, 'comment_type' => 'note', 'comment_parent' => $noteId, 'user_id' => 2, 'comment_content' => '']);
            update_comment_meta($auditId, '_wp_note_status', 'resolved');

            update_option('wp_mem_default_admin_mode', 'native');
            update_option('wp_mem_wiki_root_page_id', $parentId);
            update_user_option(2, 'wp_mem_tree_pins', [$childId]);

            return compact('attId', 'parentId', 'childId', 'pwPageId', 'projectsDb', 'tasksDb', 'projRec', 'taskRec', 'noteId', 'auditId');
        };

        $output = null;
        try {
            if ('round_trip' === $scenario) {
                $src = $seedSource();
                $created = wp_mem_backup_create_snapshot(['label' => 'Pre-failure', 'storePrivate' => true, 'includeArchiveBase64' => true]);
                $zipBytes = base64_decode($created['archiveBase64']);

                // Verify secrets are completely absent from every ZIP entry.
                $zipFile = $tmpRoot . '/exported.zip';
                file_put_contents($zipFile, $zipBytes);
                $z = new ZipArchive();
                $z->open($zipFile, ZipArchive::RDONLY);
                $leaked = [];
                for ($i = 0; $i < $z->numFiles; $i++) {
                    $txt = $z->getFromIndex($i);
                    foreach (['omit-meta', 'omit-link', 'omit-invite', 'top-secret-pass'] as $needle) {
                        if (false !== strpos($txt, $needle)) $leaked[] = $needle;
                    }
                }
                $z->close();

                // Restore onto clean target WITHOUT former_member (tests conservative missing-user defaults).
                $resetTarget(false);
                $preview = wp_mem_backup_validate_archive_file($zipFile, 'skip');
                $restored = wp_mem_backup_restore_archive_file($zipFile, [
                    'confirm' => true,
                    'confirmationToken' => $preview['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);

                $newParent = $restored['idMap']['pages'][$src['parentId']];
                $newChild  = $restored['idMap']['pages'][$src['childId']];
                $newPwPage = $restored['idMap']['pages'][$src['pwPageId']];
                $newProjDb = $restored['idMap']['databases'][$src['projectsDb']];
                $newTaskDb = $restored['idMap']['databases'][$src['tasksDb']];
                $newProjR  = $restored['idMap']['records'][$src['projRec']];
                $newTaskR  = $restored['idMap']['records'][$src['taskRec']];
                $newAtt    = $restored['idMap']['attachments'][$src['attId']];
                $newNote   = $restored['idMap']['comments'][$src['noteId']] ?? 0;
                $newAudit  = $restored['idMap']['comments'][$src['auditId']] ?? 0;
                $anchor    = get_comment_meta($newNote, '_wp_mem_note_anchor', true);

                $taskSchema = get_post_meta($newTaskDb, '_wp_mem_db_schema', true);
                $taskViews  = get_post_meta($newTaskDb, '_wp_mem_db_views', true);
                $taskFields = get_post_meta($newTaskR, '_wp_mem_fields', true);
                $childGrants = get_post_meta($newChild, '_wp_mem_sharing_grants', true);
                $taskDbGrants = get_post_meta($newTaskDb, '_wp_mem_sharing_grants', true);
                $taskRecGrants = get_post_meta($newTaskR, '_wp_mem_sharing_grants', true);
                $parentReshare = get_post_meta($newParent, '_wp_mem_resharing_policy', true);
                $parentInitial = get_post_meta($newParent, '_wp_mem_initial_access_policy', true);
                $parentContent = get_post($newParent)->post_content;
                $attDiskBytes = file_get_contents(get_attached_file($newAtt));
                $settingsRestored = get_option('wp_mem_default_admin_mode') === 'native' && (int) get_option('wp_mem_wiki_root_page_id') === $newParent;
                $editorPinsRemapped = get_user_option('wp_mem_tree_pins', 20) === [$newChild];
                $wikiSectionsRestored = get_post_meta($newParent, '_wp_mem_wiki_home', true) === '1'
                    && get_post_meta($newParent, '_wp_mem_wiki_sections', true) === [
                        ['key' => 'troubleshooting', 'label' => 'Troubleshooting'],
                        ['key' => 'faqs', 'label' => 'FAQs'],
                    ]
                    && get_post_meta($newChild, '_wp_mem_wiki_category', true) === 'troubleshooting'
                    && (int) get_post_meta($newChild, '_wp_mem_wiki_section_home', true) === $newParent
                    && (int) get_post_meta($newChild, '_wp_mem_wiki_reviewed_by', true) === 20;

                // Test duplicate handling: skip vs update vs duplicate.
                update_post_meta($newChild, '_wp_mem_wiki_category', 'policy');
                update_post_meta($newChild, '_wp_mem_wiki_section_home', $newPwPage);
                update_post_meta($newPwPage, '_wp_mem_wiki_section_home', $newParent);
                $previewSkip = wp_mem_backup_validate_archive_file($zipFile, 'skip');
                $retrySkip = wp_mem_backup_restore_archive_file($zipFile, [
                    'confirm' => true,
                    'confirmationToken' => $previewSkip['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
                $skippedSection = [get_post_meta($newChild, '_wp_mem_wiki_category', true), (int) get_post_meta($newChild, '_wp_mem_wiki_section_home', true) === $newPwPage];
                $previewUpd = wp_mem_backup_validate_archive_file($zipFile, 'update');
                $retryUpd = wp_mem_backup_restore_archive_file($zipFile, [
                    'confirm' => true,
                    'confirmationToken' => $previewUpd['confirmationToken'],
                    'duplicateHandling' => 'update',
                ]);
                $previewDup = wp_mem_backup_validate_archive_file($zipFile, 'duplicate');
                $retryDup = wp_mem_backup_restore_archive_file($zipFile, [
                    'confirm' => true,
                    'confirmationToken' => $previewDup['confirmationToken'],
                    'duplicateHandling' => 'duplicate',
                ]);

                $output = [
                    'storageProtected' => $created['storageProtected'],
                    'leakedSecrets' => $leaked,
                    'previewValid' => $preview['valid'],
                    'previewOmitted' => $preview['omittedState'],
                    'unresolvedCount' => count($preview['unresolvedIdentities']),
                    'status' => $restored['status'],
                    'parentMatches' => get_post($newChild)->post_parent === $newParent,
                    'noteRestored' => $newNote > 0 && $newNote !== $src['noteId'] && ($anchor['coreNoteId'] ?? null) === $newNote
                        && $anchor['quote'] === 'Orchard' && !isset($anchor['other'])
                        && get_comment_meta($newAudit, '_wp_note_status', true) === 'resolved'
                        && $GLOBALS['state']['comments'][$newAudit]->comment_parent === $newNote,
                    'parentPublic' => get_post($newParent)->post_status === 'publish' && get_post_meta($newParent, '_wp_mem_explicit_public', true) === '1',
                    'pwPageDowngradedPrivate' => get_post($newPwPage)->post_status === 'private' && '' === get_post_meta($newPwPage, '_wp_mem_explicit_public', true),
                    'customMetaPreserved' => get_post_meta($newParent, '_custom_tag', true) === 'core-ops',
                    'dbTitleColumnPreserved' => get_post_meta($newTaskDb, '_wp_mem_title_column', true) === 'Task Item',
                    'dbCustomMetaPreserved' => get_post_meta($newTaskDb, '_custom_db_flag', true) === 'ops-tracker',
                    'recCustomMetaPreserved' => get_post_meta($newTaskR, '_custom_rec_meta', true) === 'verified-meta',
                    'recThumbRemapped' => (int) get_post_meta($newTaskR, '_thumbnail_id', true) === $newAtt,
                    'childAuthorFallbackToOperator' => (int) get_post($newChild)->post_author === 1,
                    'childContentLinkRemapped' => strpos(get_post($newChild)->post_content, '#/read/' . $newParent) !== false,
                    'parentAttachmentRemapped' => strpos($parentContent, 'wp-image-' . $newAtt) !== false
                        && strpos($parentContent, wp_get_attachment_url($newAtt)) !== false,
                    'wsPageOriginRemapped' => strpos($parentContent, 'http://target.example.test/#/read/' . $newChild) !== false
                        && strpos($parentContent, 'http://source.example.test/#/read/') === false,
                    'wsDbOriginRemapped' => strpos($parentContent, 'http://target.example.test/#/database/' . $newTaskDb) !== false
                        && strpos($parentContent, 'http://target.example.test/wp-admin/admin.php?page=wp-mem#/database/' . $newTaskDb . '/view_board') !== false
                        && strpos($parentContent, 'http://source.example.test/#/database/') === false,
                    'externalLinksPreserved' => strpos($parentContent, 'https://external.example.org/#/read/' . $src['childId']) !== false
                        && strpos($parentContent, 'https://external.example.org/?page_id=' . $src['childId']) !== false
                        && strpos($parentContent, 'http://source.example.test.evil.com/#/database/' . $src['tasksDb']) !== false,
                    'recordUrlFieldRemapped' => ($taskFields['runbookUrl'] ?? '') === 'http://target.example.test/#/read/' . $newChild,
                    'mediaBytesExact' => $attDiskBytes === $pngBytes,
                    'mediaVerified' => $restored['verification']['attachmentsVerified'],
                    'schemaTargetDbRemapped' => (int) $taskSchema[1]['targetDb'] === $newProjDb,
                    'viewsOwnerRemappedAndUnresolvedPrivateOmitted' => count($taskViews) === 2
                        && (int) $taskViews[0]['ownerId'] === 20
                        && (int) $taskViews[1]['ownerId'] === 20
                        && $taskViews[1]['id'] === 'view_ed_priv',
                    'recordRelationRemapped' => $taskFields['project'] === [$newProjR],
                    'recordNumberPreserved' => $taskFields['points'] === 8,
                    'missingPersonCleared' => $taskFields['assignee'] === null,
                    'resolvedOwnerRemapped' => (int) get_post_meta($newProjR, '_wp_mem_fields', true)['owner'] === 20,
                    'grantsFailClosedOnlyEditor' => count($childGrants) === 1 && (int) $childGrants[0]['user_id'] === 20 && $childGrants[0]['level'] === 'edit',
                    'dbGrantsFailClosedOnlyEditor' => count($taskDbGrants) === 1 && (int) $taskDbGrants[0]['user_id'] === 20 && (int) $taskDbGrants[0]['page_id'] === $newTaskDb && $taskDbGrants[0]['level'] === 'view',
                    'recGrantsRestored' => count($taskRecGrants) === 1 && (int) $taskRecGrants[0]['user_id'] === 20 && (int) $taskRecGrants[0]['page_id'] === $newTaskR && $taskRecGrants[0]['level'] === 'edit',
                    'resharingPolicyRemappedFailClosed' => is_array($parentReshare)
                        && count($parentReshare['delegates']) === 1
                        && (int) $parentReshare['delegates'][0]['user_id'] === 20
                        && (int) $parentReshare['delegates'][0]['page_id'] === $newParent,
                    'initialAccessPolicyRemappedFailClosed' => is_array($parentInitial)
                        && count($parentInitial['grants']) === 1
                        && (int) $parentInitial['grants'][0]['userId'] === 20,
                    'recordsIndexed' => !empty($GLOBALS['state']['indexed'][$newTaskR]) && !empty($GLOBALS['state']['indexed'][$newProjR]),
                    'settingsRestored' => $settingsRestored,
                    'editorPinsRemapped' => $editorPinsRemapped,
                    'wikiSectionsRestored' => $wikiSectionsRestored,
                    'skippedSection' => $skippedSection,
                    'updatedLegacySection' => [get_post_meta($newPwPage, '_wp_mem_wiki_category', true), get_post_meta($newPwPage, '_wp_mem_wiki_section_home', true)],
                    'updatedOriginRemapped' => (int) get_post_meta($newChild, '_wp_mem_wiki_section_home', true) === $newParent,
                    'skipCounts' => $retrySkip['skipped'],
                    'skipRestoredPages' => $retrySkip['restored']['pages'],
                    'updateCounts' => $retryUpd['updated'],
                    'duplicateRestoredPages' => $retryDup['restored']['pages'],
                ];
            } elseif ('rejections' === $scenario) {
                $src = $seedSource();
                $created = wp_mem_backup_create_snapshot(['storePrivate' => false, 'includeArchiveBase64' => true]);
                $goodZip = $tmpRoot . '/good.zip';
                file_put_contents($goodZip, base64_decode($created['archiveBase64']));

                $makeModifiedZip = static function ($name, $mutator) use ($goodZip, $tmpRoot) {
                    $dest = $tmpRoot . '/' . $name;
                    copy($goodZip, $dest);
                    $z = new ZipArchive();
                    $z->open($dest);
                    $mutator($z);
                    $z->close();
                    return $dest;
                };

                // 1. Unsupported schema version.
                $badVersion = $makeModifiedZip('bad-ver.zip', static function ($z) {
                    $m = json_decode($z->getFromName('manifest.json'), true);
                    $m['schemaVersion'] = 99;
                    $z->addFromString('manifest.json', json_encode($m));
                });

                // 2. Corrupted entry (tampered data/documents.json).
                $corruptEntry = $makeModifiedZip('corrupt.zip', static function ($z) {
                    $z->addFromString('data/documents.json', '[{"tampered":true}]');
                });

                // 3. Missing required entry.
                $missingEntry = $makeModifiedZip('missing.zip', static function ($z) {
                    $z->deleteName('data/records.json');
                });

                // 4. Unsafe path traversal entry.
                $unsafePath = $makeModifiedZip('traversal.zip', static function ($z) {
                    $z->addFromString('../escape.json', '{}');
                });

                // 5. Symlink entry.
                $symlinkZip = $makeModifiedZip('symlink.zip', static function ($z) {
                    $z->addFromString('data/evil.json', '/etc/passwd');
                    if (method_exists($z, 'setExternalAttributesName')) {
                        $z->setExternalAttributesName('data/evil.json', ZipArchive::OPSYS_UNIX, 0120777 << 16);
                    }
                });

                // 6. Unlisted extra entry.
                $unlistedZip = $makeModifiedZip('unlisted.zip', static function ($z) {
                    $z->addFromString('data/extra.json', '{}');
                });

                // 7. Portable workspace export (#361) and Notion ZIP get explicit format mismatch errors.
                $portableExportZip = $tmpRoot . '/portable-export.zip';
                $zp = new ZipArchive();
                $zp->open($portableExportZip, ZipArchive::OVERWRITE | ZipArchive::CREATE);
                $zp->addFromString('attachments/diagram.png', $pngBytes);
                $zp->addFromString('pages/Handbook.md', "# Handbook\n");
                $zp->addFromString('databases/Tasks/records/Task 1.md', "# Task 1\n");
                $zp->addFromString('manifest.json', json_encode(['format' => 'wp-mem-workspace-export', 'schemaVersion' => '1.0']));
                $zp->close();

                $notionZip = $tmpRoot . '/notion-export.zip';
                $zn = new ZipArchive();
                $zn->open($notionZip, ZipArchive::OVERWRITE | ZipArchive::CREATE);
                $zn->addFromString('Handbook 0123456789abcdef0123456789abcdef.md', "# Handbook\n");
                $zn->addFromString('Tasks 0123456789abcdef0123456789abcdef.csv', "Name,Status\nTask 1,Open\n");
                $zn->close();

                // Malicious portable-looking archive with path traversal MUST still fail with unsafe path error.
                $evilPortableZip = $tmpRoot . '/evil-portable.zip';
                $ze = new ZipArchive();
                $ze->open($evilPortableZip, ZipArchive::OVERWRITE | ZipArchive::CREATE);
                $ze->addFromString('../escape.txt', 'nope');
                $ze->addFromString('manifest.json', json_encode(['format' => 'wp-mem-workspace-export', 'schemaVersion' => '1.0']));
                $ze->close();

                // 8. Oversized input (via wp_mem_backup_limits filter).
                $resetTarget(false);
                $beforeCount = count($GLOBALS['state']['posts']);

                $resVersion  = wp_mem_backup_validate_archive_file($badVersion);
                $resCorrupt  = wp_mem_backup_validate_archive_file($corruptEntry);
                $resMissing  = wp_mem_backup_validate_archive_file($missingEntry);
                $resUnsafe   = wp_mem_backup_validate_archive_file($unsafePath);
                $resSymlink  = wp_mem_backup_validate_archive_file($symlinkZip);
                $resUnlisted = wp_mem_backup_validate_archive_file($unlistedZip);
                $resPortable = wp_mem_backup_validate_archive_file($portableExportZip);
                $resNotion   = wp_mem_backup_validate_archive_file($notionZip);
                $resEvilPort = wp_mem_backup_validate_archive_file($evilPortableZip);

                add_filter('wp_mem_backup_limits', static fn($l) => array_merge($l, ['maxZipBytes' => 100]));
                $resOversize = wp_mem_backup_validate_archive_file($goodZip);
                $GLOBALS['state']['filters'] = [];

                // 9. Missing confirmation rejected before mutation.
                $resNoConfirm = wp_mem_backup_restore_archive_file($goodZip, ['confirm' => false, 'confirmationToken' => '']);

                // 10. Denied callers (editor & anonymous).
                $GLOBALS['state']['currentUser'] = 20; // editor without manage_options
                $resEditorPerm = wp_mem_backup_rest_permission();
                $resEditorRestore = wp_mem_backup_restore_archive_file($goodZip, ['confirm' => true, 'confirmationToken' => 'cfm_fake']);
                $GLOBALS['state']['currentUser'] = 0; // anonymous
                $resAnonPerm = wp_mem_backup_rest_permission();

                $output = [
                    'mutationsOccurred' => count($GLOBALS['state']['posts']) !== $beforeCount,
                    'badVersionCode'    => $resVersion->get_error_code(),
                    'corruptCode'       => $resCorrupt->get_error_code(),
                    'missingCode'       => $resMissing->get_error_code(),
                    'unsafePathCode'    => $resUnsafe->get_error_code(),
                    'symlinkCode'       => $resSymlink->get_error_code(),
                    'unlistedCode'      => $resUnlisted->get_error_code(),
                    'portableCode'      => $resPortable->get_error_code(),
                    'portableMessage'   => $resPortable->get_error_message(),
                    'notionCode'        => $resNotion->get_error_code(),
                    'notionMessage'     => $resNotion->get_error_message(),
                    'evilPortableCode'  => $resEvilPort->get_error_code(),
                    'oversizeCode'      => $resOversize->get_error_code(),
                    'noConfirmCode'     => $resNoConfirm->get_error_code(),
                    'editorStatus'      => $resEditorPerm->get_error_data()['status'],
                    'editorRestoreCode' => $resEditorRestore->get_error_code(),
                    'anonStatus'        => $resAnonPerm->get_error_data()['status'],
                ];
            } elseif ('interrupted_retry' === $scenario) {
                $src = $seedSource();
                $created = wp_mem_backup_create_snapshot(['storePrivate' => false, 'includeArchiveBase64' => true]);
                $goodZip = $tmpRoot . '/retry.zip';
                file_put_contents($goodZip, base64_decode($created['archiveBase64']));

                $resetTarget(true);

                // Fail halfway through documents phase on childId.
                $failOnce = true;
                add_filter('wp_mem_backup_restore_step_error', static function ($err, $phase, $sourceId) use (&$failOnce, $src) {
                    if ($failOnce && 'documents' === $phase && $sourceId === $src['childId']) {
                        $failOnce = false;
                        return new WP_Error('simulated_crash', 'Simulated storage outage mid-restore.');
                    }
                    return $err;
                }, 10, 3);

                $preview1 = wp_mem_backup_validate_archive_file($goodZip, 'skip');
                $firstRun = wp_mem_backup_restore_archive_file($goodZip, [
                    'confirm' => true,
                    'confirmationToken' => $preview1['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);

                // Now retry cleanly with duplicateHandling='skip'.
                $preview2 = wp_mem_backup_validate_archive_file($goodZip, 'skip');
                $retryRun = wp_mem_backup_restore_archive_file($goodZip, [
                    'confirm' => true,
                    'confirmationToken' => $preview2['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);

                $pagesAfter = get_posts(['post_type' => 'page', 'post_status' => ['publish', 'private', 'draft']]);
                $dbsAfter   = get_posts(['post_type' => 'wp_mem_db', 'post_status' => ['publish', 'private']]);
                $recsAfter  = get_posts(['post_type' => 'wp_mem_record', 'post_status' => ['publish', 'private']]);
                $newParent  = $retryRun['idMap']['pages'][$src['parentId']];
                $newChild   = $retryRun['idMap']['pages'][$src['childId']];

                $output = [
                    'firstStatus'         => $firstRun['status'],
                    'firstPartialCount'   => count($firstRun['partialFailures']),
                    'firstRestoredPages'  => $firstRun['restored']['pages'],
                    'preview2WouldSkip'   => $preview2['impact']['wouldSkip'],
                    'retryStatus'         => $retryRun['status'],
                    'retryPartialCount'   => count($retryRun['partialFailures']),
                    'retrySkippedPages'   => $retryRun['skipped']['pages'],
                    'retrySkippedAtts'    => $retryRun['skipped']['attachments'],
                    'totalPagesAfter'     => count($pagesAfter),
                    'totalDbsAfter'       => count($dbsAfter),
                    'totalRecsAfter'      => count($recsAfter),
                    'hierarchyIntact'     => get_post($newChild)->post_parent === $newParent,
                ];
            } elseif ('security_562_563_567' === $scenario) {
                // Helper to rewrite one or more data/*.json entries in a snapshot ZIP and recompute manifest digests.
                $rewriteSnapshot = static function ($sourceZip, $destName, callable $mutator) use ($tmpRoot) {
                    $dest = $tmpRoot . '/' . $destName;
                    copy($sourceZip, $dest);
                    $z = new ZipArchive();
                    $z->open($dest);
                    $manifest = json_decode($z->getFromName('manifest.json'), true);
                    $mutator($z, $manifest);
                    $z->close();

                    $z2 = new ZipArchive();
                    $z2->open($dest);
                    $entries = [];
                    foreach ($manifest['entries'] as $path => $info) {
                        $raw = $z2->getFromName($path);
                        $entries[$path] = [
                            'sha256' => hash('sha256', $raw),
                            'bytes'  => strlen($raw),
                        ];
                    }
                    $manifest['entries'] = $entries;
                    $manifest['integrity']['entriesDigest'] = wp_mem_backup_compute_entries_digest($entries);
                    $z2->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                    $z2->close();
                    return $dest;
                };

                // Seed a source site with a public page + public attachment AND a private page + attachment.
                $GLOBALS['state']['users'] = [
                    1 => new WP_User(['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'display_name' => 'Admin', 'roles' => ['administrator'], 'caps' => ['read', 'manage_options', 'edit_pages', 'upload_files']]),
                ];
                $GLOBALS['state']['currentUser'] = 1;

                $pubPage = wp_insert_post([
                    'post_type' => 'page', 'post_title' => 'Public Page 562', 'post_status' => 'publish', 'post_author' => 1,
                ]);
                update_post_meta($pubPage, '_wp_mem_explicit_public', '1');
                $pubUp  = wp_upload_bits('public-doc.png', null, $pngBytes);
                $pubAtt = wp_insert_attachment(['post_title' => 'Public Image', 'post_mime_type' => 'image/png', 'post_author' => 1, 'post_parent' => $pubPage], $pubUp['file']);

                $privPage = wp_insert_post([
                    'post_type' => 'page', 'post_title' => 'Private Page 562', 'post_status' => 'private', 'post_author' => 1,
                ]);
                $privUp  = wp_upload_bits('secret-doc.png', null, $pngBytes);
                $privAtt = wp_insert_attachment(['post_title' => 'Private Image', 'post_mime_type' => 'image/png', 'post_author' => 1, 'post_parent' => $privPage], $privUp['file']);
                // Pre-existing serialized meta on source must be omitted when creating snapshots (#563),
                // while ordinary colon/brace metadata prose must be preserved.
                update_post_meta($privPage, 'preexisting_serialized', 'O:8:"stdClass":0:{}');
                update_post_meta($privPage, 'safe_label', 'Note: normal value');
                update_post_meta($privPage, 'prose_brace', 'a:1:{draft}');
                update_post_meta($privPage, 'prose_revision', 'O:2: draft; revised');

                $created = wp_mem_backup_create_snapshot(['storePrivate' => false, 'includeArchiveBase64' => true]);
                $baseZip = $tmpRoot . '/base-562.zip';
                file_put_contents($baseZip, base64_decode($created['archiveBase64']));

                // Check that create_snapshot omitted preexisting_serialized while keeping safe_label.
                $zCheck = new ZipArchive();
                $zCheck->open($baseZip, ZipArchive::RDONLY);
                $docsInZip = json_decode($zCheck->getFromName('data/documents.json'), true);
                $zCheck->close();
                $privDocInZip = null;
                foreach ($docsInZip as $d) {
                    if ((int) $d['id'] === $privPage) $privDocInZip = $d;
                }

                // 1. Unit checks for #562 attachment privacy helpers.
                $sampleData = [
                    'documents' => [
                        ['id' => 10, 'postType' => 'page', 'status' => 'publish', 'explicitPublic' => true, 'internal' => false],
                        ['id' => 11, 'postType' => 'page', 'status' => 'private', 'explicitPublic' => false, 'internal' => false],
                        ['id' => 12, 'postType' => 'page', 'status' => 'draft', 'explicitPublic' => false, 'internal' => false],
                        ['id' => 13, 'postType' => 'page', 'status' => 'publish', 'explicitPublic' => false, 'internal' => false],
                        ['id' => 14, 'postType' => 'page', 'status' => 'publish', 'explicitPublic' => true, 'internal' => true],
                    ],
                    'databases' => [['id' => 20]],
                    'records'   => [['id' => 30]],
                ];
                $privacyHelpers = [
                    'publicPagePublic'       => wp_mem_backup_attachment_requires_private_storage(['parentId' => 10, 'isPrivate' => false], $sampleData),
                    'privatePagePrivate'     => wp_mem_backup_attachment_requires_private_storage(['parentId' => 11, 'isPrivate' => false], $sampleData),
                    'draftPagePrivate'       => wp_mem_backup_attachment_requires_private_storage(['parentId' => 12, 'isPrivate' => false], $sampleData),
                    'unmarkedPublishPrivate' => wp_mem_backup_attachment_requires_private_storage(['parentId' => 13, 'isPrivate' => false], $sampleData),
                    'internalPagePrivate'    => wp_mem_backup_attachment_requires_private_storage(['parentId' => 14, 'isPrivate' => false], $sampleData),
                    'databasePrivate'        => wp_mem_backup_attachment_requires_private_storage(['parentId' => 20, 'isPrivate' => false], $sampleData),
                    'recordPrivate'          => wp_mem_backup_attachment_requires_private_storage(['parentId' => 30, 'isPrivate' => false], $sampleData),
                    'unknownParentPrivate'   => wp_mem_backup_attachment_requires_private_storage(['parentId' => 999, 'isPrivate' => false], $sampleData),
                    'unattachedPublic'       => wp_mem_backup_attachment_requires_private_storage(['parentId' => 0, 'isPrivate' => false, 'originalUrl' => 'http://source.example.test/wp-content/uploads/a.png'], $sampleData),
                    'unattachedPrivateFlag'  => wp_mem_backup_attachment_requires_private_storage(['parentId' => 0, 'isPrivate' => true], $sampleData),
                    'unattachedProtectedUrl' => wp_mem_backup_attachment_requires_private_storage(['parentId' => 0, 'isPrivate' => false, 'originalUrl' => 'http://source.example.test/?wp_mem_media=7'], $sampleData),
                ];

                // 2. #562 crafted snapshot: isPrivate=false on private page attachment -> fail closed when private storage unavailable!
                $crafted562 = $rewriteSnapshot($baseZip, 'crafted-562.zip', static function ($z) use ($privAtt) {
                    $atts = json_decode($z->getFromName('data/attachments.json'), true);
                    foreach ($atts as &$a) {
                        if ((int) $a['id'] === $privAtt) {
                            $a['isPrivate'] = false;
                            $a['originalUrl'] = 'http://source.example.test/wp-content/uploads/secret-doc.png';
                        }
                    }
                    unset($a);
                    $z->addFromString('data/attachments.json', json_encode($atts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });

                $resetTarget(false);
                $val562 = wp_mem_backup_validate_archive_file($crafted562, 'skip');
                $hasPrivacyWarning = false;
                foreach ($val562['warnings'] ?? [] as $w) {
                    if (($w['code'] ?? '') === 'attachment_privacy_enforced') $hasPrivacyWarning = true;
                }
                // Without wp_mem_media_with_private_upload available, private attachment fails closed and is NOT written to public uploads.
                $res562FailClosed = wp_mem_backup_restore_archive_file($crafted562, [
                    'confirm' => true,
                    'confirmationToken' => $val562['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
                $secretInPublicUploads = !empty(glob($GLOBALS['state']['uploadDir'] . '/*secret-doc*'));
                $publicDocRestored = !empty(glob($GLOBALS['state']['uploadDir'] . '/*public-doc*'));

                // 3. #563 serialized meta rejection (inspect + direct defense in depth).
                $serializedChecks = [
                    'stdClass'        => wp_mem_backup_is_serialized_string('O:8:"stdClass":0:{}'),
                    'paddedStdClass'  => wp_mem_backup_is_serialized_string('  O:8:"stdClass":0:{}  '),
                    'plusLenObj'      => wp_mem_backup_is_serialized_string('O:+8:"stdClass":0:{}'),
                    'trailingObj'     => wp_mem_backup_is_serialized_string('O:8:"stdClass":0:{}tail'),
                    'customObj'       => wp_mem_backup_is_serialized_string('C:8:"stdClass":0:{}'),
                    'arrayObj'        => wp_mem_backup_is_serialized_string('a:1:{i:0;O:8:"stdClass":0:{}}'),
                    'stringSerialized'=> wp_mem_backup_is_serialized_string('s:4:"test";'),
                    'nullSerialized'  => wp_mem_backup_is_serialized_string('N;'),
                    'enumSerialized'  => wp_mem_backup_is_serialized_string('E:10:"Enum:Case1";'),
                    'nestedArray'     => wp_mem_backup_contains_serialized_string(['ok', ['deep' => 'O:8:"stdClass":0:{}']]),
                    'plainText'       => wp_mem_backup_is_serialized_string('core-ops'),
                    'urlText'         => wp_mem_backup_is_serialized_string('https://example.test/page'),
                    'colonLabel'      => wp_mem_backup_is_serialized_string('a: normal label'),
                    'proseBrace'      => wp_mem_backup_is_serialized_string('a:1:{draft}'),
                    'proseRevision'   => wp_mem_backup_is_serialized_string('O:2: draft; revised'),
                    'proseBoolPrefix' => wp_mem_backup_is_serialized_string('b:1; revised'),
                    'badStrLen'       => wp_mem_backup_is_serialized_string('s:99:"short";'),
                    'safeNested'      => wp_mem_backup_contains_serialized_string([['key' => 'faq', 'label' => 'FAQs']]),
                ];

                $crafted563Doc = $rewriteSnapshot($baseZip, 'crafted-563-doc.zip', static function ($z) use ($privPage) {
                    $docs = json_decode($z->getFromName('data/documents.json'), true);
                    foreach ($docs as &$d) {
                        if ((int) $d['id'] === $privPage) {
                            $d['meta']['custom_payload'] = 'O:8:"stdClass":0:{}';
                        }
                    }
                    unset($d);
                    $z->addFromString('data/documents.json', json_encode($docs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });
                $crafted563Nested = $rewriteSnapshot($baseZip, 'crafted-563-nested.zip', static function ($z) use ($privPage) {
                    $docs = json_decode($z->getFromName('data/documents.json'), true);
                    foreach ($docs as &$d) {
                        if ((int) $d['id'] === $privPage) {
                            $d['meta']['nested_payload'] = ['inner' => 'C:8:"stdClass":0:{}'];
                        }
                    }
                    unset($d);
                    $z->addFromString('data/documents.json', json_encode($docs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });
                $crafted563Alt = $rewriteSnapshot($baseZip, 'crafted-563-alt.zip', static function ($z) use ($pubAtt) {
                    $atts = json_decode($z->getFromName('data/attachments.json'), true);
                    foreach ($atts as &$a) {
                        if ((int) $a['id'] === $pubAtt) {
                            $a['altText'] = 'O:8:"stdClass":0:{}';
                        }
                    }
                    unset($a);
                    $z->addFromString('data/attachments.json', json_encode($atts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });

                $resetTarget(false);
                $postsBefore563 = count($GLOBALS['state']['posts']);
                $res563DocVal    = wp_mem_backup_validate_archive_file($crafted563Doc, 'skip');
                $res563DocRest   = wp_mem_backup_restore_archive_file($crafted563Doc, ['confirm' => true, 'confirmationToken' => 'cfm_fake', 'duplicateHandling' => 'skip']);
                $res563NestedVal = wp_mem_backup_validate_archive_file($crafted563Nested, 'skip');
                $res563AltVal    = wp_mem_backup_validate_archive_file($crafted563Alt, 'skip');
                $postsAfter563   = count($GLOBALS['state']['posts']);

                // Direct defense-in-depth check on wp_mem_backup_restore_safe_post_meta().
                $directPost = wp_insert_post(['post_type' => 'page', 'post_title' => 'Direct Meta Check', 'post_status' => 'private']);
                wp_mem_backup_restore_safe_post_meta(
                    $directPost,
                    [
                        'custom_payload' => 'O:8:"stdClass":0:{}',
                        'nested_payload' => ['O:8:"stdClass":0:{}'],
                        'safe_key'       => 'safe-value',
                    ],
                    [],
                    [],
                    1
                );
                $directMetaBlocked = '' === get_post_meta($directPost, 'custom_payload', true)
                    && '' === get_post_meta($directPost, 'nested_payload', true)
                    && 'safe-value' === get_post_meta($directPost, 'safe_key', true);

                // 4. #567 confirmation token bound to duplicateHandling.
                $resetTarget(false);
                // Create a clean public-only snapshot so restore succeeds without needing media.php in this harness.
                $pubOnlyZip = $rewriteSnapshot($baseZip, 'pub-only-567.zip', static function ($z, &$manifest) use ($privAtt) {
                    $atts = json_decode($z->getFromName('data/attachments.json'), true);
                    $kept = [];
                    foreach ($atts as $a) {
                        if ((int) $a['id'] === $privAtt) {
                            $z->deleteName($a['archivePath']);
                            unset($manifest['entries'][$a['archivePath']]);
                            continue;
                        }
                        $kept[] = $a;
                    }
                    $z->addFromString('data/attachments.json', json_encode($kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });

                $valFirst = wp_mem_backup_validate_archive_file($pubOnlyZip, 'skip');
                $restFirst = wp_mem_backup_restore_archive_file($pubOnlyZip, [
                    'confirm' => true,
                    'confirmationToken' => $valFirst['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
                $restoredPubId = $restFirst['idMap']['pages'][$pubPage];
                wp_update_post(['ID' => $restoredPubId, 'post_title' => 'Locally Edited Title']);

                // Issue a 'skip' token and try to misuse it with 'update' and 'duplicate'.
                $valSkip567 = wp_mem_backup_validate_archive_file($pubOnlyZip, 'skip');
                $misuseUpdate = wp_mem_backup_restore_archive_file($pubOnlyZip, [
                    'confirm' => true,
                    'confirmationToken' => $valSkip567['confirmationToken'],
                    'duplicateHandling' => 'update',
                ]);
                $misuseDuplicate = wp_mem_backup_restore_archive_file($pubOnlyZip, [
                    'confirm' => true,
                    'confirmationToken' => $valSkip567['confirmationToken'],
                    'duplicateHandling' => 'duplicate',
                ]);
                $titleAfterMisuse = get_post($restoredPubId)->post_title;
                $pagesAfterMisuse = count(get_posts(['post_type' => 'page', 'post_status' => ['publish', 'private']]));

                // Issue an 'update' token and try to misuse it with default ('skip').
                $valUpdate567 = wp_mem_backup_validate_archive_file($pubOnlyZip, 'update');
                $misuseDefaultSkip = wp_mem_backup_restore_archive_file($pubOnlyZip, [
                    'confirm' => true,
                    'confirmationToken' => $valUpdate567['confirmationToken'],
                ]);

                // Matching 'update' token succeeds and updates the title.
                $validUpdate = wp_mem_backup_restore_archive_file($pubOnlyZip, [
                    'confirm' => true,
                    'confirmationToken' => $valUpdate567['confirmationToken'],
                    'duplicateHandling' => 'update',
                ]);
                $titleAfterValidUpdate = get_post($restoredPubId)->post_title;

                $output = [
                    'sourceOmittedSerialized' => !isset($privDocInZip['meta']['preexisting_serialized'])
                        && ($privDocInZip['meta']['safe_label'] ?? '') === 'Note: normal value'
                        && ($privDocInZip['meta']['prose_brace'] ?? '') === 'a:1:{draft}'
                        && ($privDocInZip['meta']['prose_revision'] ?? '') === 'O:2: draft; revised',
                    'privacyHelpers'          => $privacyHelpers,
                    'hasPrivacyWarning'       => $hasPrivacyWarning,
                    'failClosedStatus'        => $res562FailClosed['status'],
                    'failClosedCode'          => $res562FailClosed['partialFailures'][0]['code'] ?? '',
                    'secretInPublicUploads'   => $secretInPublicUploads,
                    'publicDocRestored'       => $publicDocRestored,
                    'serializedChecks'        => $serializedChecks,
                    'doc563ValCode'           => is_wp_error($res563DocVal) ? $res563DocVal->get_error_code() : '',
                    'doc563RestCode'          => is_wp_error($res563DocRest) ? $res563DocRest->get_error_code() : '',
                    'nested563ValCode'        => is_wp_error($res563NestedVal) ? $res563NestedVal->get_error_code() : '',
                    'alt563ValCode'           => is_wp_error($res563AltVal) ? $res563AltVal->get_error_code() : '',
                    'noMutationsOn563'        => $postsBefore563 === $postsAfter563,
                    'directMetaBlocked'       => $directMetaBlocked,
                    'misuseUpdateCode'        => is_wp_error($misuseUpdate) ? $misuseUpdate->get_error_code() : '',
                    'misuseDuplicateCode'     => is_wp_error($misuseDuplicate) ? $misuseDuplicate->get_error_code() : '',
                    'misuseDefaultSkipCode'   => is_wp_error($misuseDefaultSkip) ? $misuseDefaultSkip->get_error_code() : '',
                    'titlePreservedOnMisuse'  => $titleAfterMisuse === 'Locally Edited Title',
                    'pagesNotDuplicated'      => $pagesAfterMisuse === 2,
                    'validUpdateStatus'       => $validUpdate['status'] ?? '',
                    'titleUpdatedOnValid'     => $titleAfterValidUpdate === 'Public Page 562',
                ];
            } elseif ('hosted_media_562' === $scenario) {
                // Local-only simulation of WordPress.com hosted upload policy without WP_MEM_PRIVATE_MEDIA_DIR.
                function wp_mem_media_uses_wpcom_uploads(): bool { return true; }
                function wp_mem_media_upload_warning(): string {
                    return 'Anyone with the file URL can open it on a public site, even if the page is private. Avoid uploading confidential files.';
                }
                function wp_mem_media_private_storage_status(): array {
                    return ['configured' => false, 'protected' => false, 'dir' => '', 'errorCode' => 'wp_mem_private_media_unconfigured'];
                }
                function wp_mem_media_with_private_upload(int $parent_id, callable $callback, bool $force_private = false) {
                    if ($force_private) {
                        return new WP_Error('wp_mem_private_media_unconfigured', 'Protected private media storage is not configured.', ['status' => 503]);
                    }
                    return $callback();
                }

                $rewriteSnapshot = static function ($sourceZip, $destName, callable $mutator) use ($tmpRoot) {
                    $dest = $tmpRoot . '/' . $destName;
                    copy($sourceZip, $dest);
                    $z = new ZipArchive();
                    $z->open($dest);
                    $manifest = json_decode($z->getFromName('manifest.json'), true);
                    $mutator($z, $manifest);
                    $z->close();

                    $z2 = new ZipArchive();
                    $z2->open($dest);
                    $entries = [];
                    foreach ($manifest['entries'] as $path => $info) {
                        $raw = $z2->getFromName($path);
                        $entries[$path] = ['sha256' => hash('sha256', $raw), 'bytes' => strlen($raw)];
                    }
                    $manifest['entries'] = $entries;
                    $manifest['integrity']['entriesDigest'] = wp_mem_backup_compute_entries_digest($entries);
                    $z2->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                    $z2->close();
                    return $dest;
                };

                $GLOBALS['state']['users'] = [
                    1 => new WP_User(['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'display_name' => 'Admin', 'roles' => ['administrator'], 'caps' => ['read', 'manage_options', 'edit_pages', 'upload_files']]),
                ];
                $GLOBALS['state']['currentUser'] = 1;
                $privPage = wp_insert_post(['post_type' => 'page', 'post_title' => 'Hosted Private Page', 'post_status' => 'private', 'post_author' => 1]);
                $up       = wp_upload_bits('hosted-note.png', null, $pngBytes);
                $attId    = wp_insert_attachment(['post_title' => 'Hosted Image', 'post_mime_type' => 'image/png', 'post_author' => 1, 'post_parent' => $privPage], $up['file']);

                $created = wp_mem_backup_create_snapshot(['storePrivate' => false, 'includeArchiveBase64' => true]);
                $hostedZip = $tmpRoot . '/hosted-nonprivate.zip';
                file_put_contents($hostedZip, base64_decode($created['archiveBase64']));

                // 1. Hosted exception: non-private-marked attachment on a private page restores to standard uploads with public_media_url warning.
                $resetTarget(false);
                // Verify validation checks private media availability read-only without creating missing directories,
                // and rejects malformed paths, regular files, and symlinked candidates or ancestors.
                $missingPrivDir = $tmpRoot . '/missing-private-media-dir/nested';
                add_filter('wp_mem_private_media_dir', static fn() => $missingPrivDir);
                $missingDirProtected = wp_mem_backup_private_media_storage_is_protected();
                $missingDirCreated   = is_dir($missingPrivDir) || is_dir($tmpRoot . '/missing-private-media-dir');

                $GLOBALS['state']['filters'] = [];
                add_filter('wp_mem_private_media_dir', static fn() => $tmpRoot . "/bad\0path");
                $nullByteProtected = wp_mem_backup_private_media_storage_is_protected();

                $GLOBALS['state']['filters'] = [];
                add_filter('wp_mem_private_media_dir', static fn() => 'relative-only');
                $relativeProtected = wp_mem_backup_private_media_storage_is_protected();

                $fileCandidate = $tmpRoot . '/regular-file-not-dir';
                file_put_contents($fileCandidate, 'x');
                $GLOBALS['state']['filters'] = [];
                add_filter('wp_mem_private_media_dir', static fn() => $fileCandidate);
                $regularFileProtected = wp_mem_backup_private_media_storage_is_protected();

                $symlinkDir = $tmpRoot . '/symlink-dir';
                @symlink($tmpRoot . '/private-backups', $symlinkDir);
                $GLOBALS['state']['filters'] = [];
                add_filter('wp_mem_private_media_dir', static fn() => $symlinkDir);
                $symlinkCandidateProtected = wp_mem_backup_private_media_storage_is_protected();

                $GLOBALS['state']['filters'] = [];
                add_filter('wp_mem_private_media_dir', static fn() => $symlinkDir . '/nested/leaf');
                $symlinkAncestorProtected = wp_mem_backup_private_media_storage_is_protected();

                $danglingLink = $tmpRoot . '/dangling-link';
                @symlink($tmpRoot . '/does-not-exist-target', $danglingLink);
                $GLOBALS['state']['filters'] = [];
                add_filter('wp_mem_private_media_dir', static fn() => $danglingLink . '/nested');
                $danglingAncestorProtected = wp_mem_backup_private_media_storage_is_protected();

                @unlink($symlinkDir);
                @unlink($danglingLink);
                $GLOBALS['state']['filters'] = [];

                $valHosted = wp_mem_backup_validate_archive_file($hostedZip, 'skip');
                $valHostedCodes = array_column($valHosted['warnings'] ?? [], 'code');
                $restHosted = wp_mem_backup_restore_archive_file($hostedZip, [
                    'confirm' => true,
                    'confirmationToken' => $valHosted['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
                $restHostedCodes = array_column($restHosted['warnings'] ?? [], 'code');
                $hostedUploaded = !empty(glob($GLOBALS['state']['uploadDir'] . '/*hosted-note*'));

                // 2. Explicitly private attachment (isPrivate=true) on WordPress.com STILL fails closed with zero public upload writes.
                $explicitPrivateZip = $rewriteSnapshot($hostedZip, 'hosted-explicit-private.zip', static function ($z) use ($attId) {
                    $atts = json_decode($z->getFromName('data/attachments.json'), true);
                    foreach ($atts as &$a) {
                        if ((int) $a['id'] === $attId) {
                            $a['isPrivate'] = true;
                        }
                    }
                    unset($a);
                    $z->addFromString('data/attachments.json', json_encode($atts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });

                $resetTarget(false);
                foreach (glob($GLOBALS['state']['uploadDir'] . '/*') ?: [] as $f) {
                    if (is_file($f)) @unlink($f);
                }
                $valPrivate = wp_mem_backup_validate_archive_file($explicitPrivateZip, 'skip');
                $valPrivateCodes = array_column($valPrivate['warnings'] ?? [], 'code');
                $restPrivate = wp_mem_backup_restore_archive_file($explicitPrivateZip, [
                    'confirm' => true,
                    'confirmationToken' => $valPrivate['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
                $privateLeaked = !empty(glob($GLOBALS['state']['uploadDir'] . '/*hosted-note*'));

                // 3. Protected URL (wp_mem_media=) even with isPrivate=false STILL fails closed on WordPress.com.
                $protectedUrlZip = $rewriteSnapshot($hostedZip, 'hosted-protected-url.zip', static function ($z) use ($attId) {
                    $atts = json_decode($z->getFromName('data/attachments.json'), true);
                    foreach ($atts as &$a) {
                        if ((int) $a['id'] === $attId) {
                            $a['isPrivate'] = false;
                            $a['originalUrl'] = 'http://source.example.test/?wp_mem_media=' . $attId;
                        }
                    }
                    unset($a);
                    $z->addFromString('data/attachments.json', json_encode($atts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                });

                $resetTarget(false);
                foreach (glob($GLOBALS['state']['uploadDir'] . '/*') ?: [] as $f) {
                    if (is_file($f)) @unlink($f);
                }
                $valUrl = wp_mem_backup_validate_archive_file($protectedUrlZip, 'skip');
                $restUrl = wp_mem_backup_restore_archive_file($protectedUrlZip, [
                    'confirm' => true,
                    'confirmationToken' => $valUrl['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
                $urlLeaked = !empty(glob($GLOBALS['state']['uploadDir'] . '/*hosted-note*'));

                $output = [
                    'missingDirProtected'            => $missingDirProtected,
                    'missingDirCreated'              => $missingDirCreated,
                    'nullByteProtected'              => $nullByteProtected,
                    'relativeProtected'              => $relativeProtected,
                    'regularFileProtected'           => $regularFileProtected,
                    'symlinkCandidateProtected'      => $symlinkCandidateProtected,
                    'symlinkAncestorProtected'       => $symlinkAncestorProtected,
                    'danglingAncestorProtected'      => $danglingAncestorProtected,
                    'valHostedHasPublicWarning'      => in_array('public_media_url', $valHostedCodes, true),
                    'valHostedNoPrivateUnavailable'  => !in_array('private_media_storage_unavailable', $valHostedCodes, true),
                    'restHostedStatus'               => $restHosted['status'] ?? '',
                    'restHostedHasPublicWarning'     => in_array('public_media_url', $restHostedCodes, true),
                    'hostedUploaded'                 => $hostedUploaded,
                    'valPrivateWarnsUnavailable'     => in_array('private_media_storage_unavailable', $valPrivateCodes, true),
                    'restPrivateStatus'              => $restPrivate['status'] ?? '',
                    'restPrivateFailureCode'         => $restPrivate['partialFailures'][0]['code'] ?? '',
                    'privateLeaked'                  => $privateLeaked,
                    'restUrlStatus'                  => $restUrl['status'] ?? '',
                    'restUrlFailureCode'             => $restUrl['partialFailures'][0]['code'] ?? '',
                    'urlLeaked'                      => $urlLeaked,
                ];
            }
        } finally {
            $rm = static function ($dir) use (&$rm) {
                if (!is_dir($dir)) return;
                foreach (scandir($dir) as $item) {
                    if ('.' === $item || '..' === $item) continue;
                    $p = $dir . '/' . $item;
                    is_dir($p) ? $rm($p) : @unlink($p);
                }
                @rmdir($dir);
            };
            $rm($tmpRoot);
        }

        echo json_encode($output);
    `;

    const raw = execFileSync('php', ['-r', script, backupPhp, scenario], {
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(raw);
}

test('#360 round-trips nested documents, custom metadata, database schema, record relations, media bytes, access grants and duplicate modes while excluding secrets', () => {
    const result = runBackupPhp('round_trip');
    assert.equal(result.storageProtected, true);
    assert.deepEqual(result.leakedSecrets, []);
    assert.equal(result.previewValid, true);
    assert.equal(result.previewOmitted.excludedShareLinks, 1);
    assert.equal(result.previewOmitted.excludedShareInvites, 1);
    assert.equal(result.previewOmitted.downgradedPostPasswords, 1);
    assert.equal(result.previewOmitted.grantsForUnresolvedUsers, 2);
    assert.equal(result.previewOmitted.resharingDelegatesForUnresolvedUsers, 1);
    assert.equal(result.previewOmitted.initialAccessGrantsForUnresolvedUsers, 1);
    assert.equal(result.previewOmitted.privateViewsForUnresolvedUsers, 1);
    assert.equal(result.previewOmitted.personFieldsForUnresolvedUsers, 1);
    assert.equal(result.unresolvedCount, 1);
    assert.equal(result.status, 'completed');
    assert.equal(result.parentMatches, true);
    assert.equal(result.noteRestored, true);
    assert.equal(result.parentPublic, true);
    assert.equal(result.pwPageDowngradedPrivate, true);
    assert.equal(result.customMetaPreserved, true);
    assert.equal(result.dbTitleColumnPreserved, true);
    assert.equal(result.dbCustomMetaPreserved, true);
    assert.equal(result.recCustomMetaPreserved, true);
    assert.equal(result.recThumbRemapped, true);
    assert.equal(result.childAuthorFallbackToOperator, true);
    assert.equal(result.childContentLinkRemapped, true);
    assert.equal(result.parentAttachmentRemapped, true);
    assert.equal(result.wsPageOriginRemapped, true);
    assert.equal(result.wsDbOriginRemapped, true);
    assert.equal(result.externalLinksPreserved, true);
    assert.equal(result.recordUrlFieldRemapped, true);
    assert.equal(result.mediaBytesExact, true);
    assert.equal(result.mediaVerified, 1);
    assert.equal(result.schemaTargetDbRemapped, true);
    assert.equal(result.viewsOwnerRemappedAndUnresolvedPrivateOmitted, true);
    assert.equal(result.recordRelationRemapped, true);
    assert.equal(result.recordNumberPreserved, true);
    assert.equal(result.missingPersonCleared, true);
    assert.equal(result.resolvedOwnerRemapped, true);
    assert.equal(result.grantsFailClosedOnlyEditor, true);
    assert.equal(result.dbGrantsFailClosedOnlyEditor, true);
    assert.equal(result.recGrantsRestored, true);
    assert.equal(result.resharingPolicyRemappedFailClosed, true);
    assert.equal(result.initialAccessPolicyRemappedFailClosed, true);
    assert.equal(result.recordsIndexed, true);
    assert.equal(result.settingsRestored, true);
    assert.equal(result.editorPinsRemapped, true);
    assert.equal(result.wikiSectionsRestored, true);
    assert.deepEqual(result.skippedSection, ['policy', true]);
    assert.deepEqual(result.updatedLegacySection, ['guide', '']);
    assert.equal(result.updatedOriginRemapped, true);

    // Duplicate handling verification.
    assert.equal(result.skipCounts.pages, 3);
    assert.equal(result.skipCounts.databases, 2);
    assert.equal(result.skipCounts.records, 2);
    assert.equal(result.skipCounts.attachments, 1);
    assert.equal(result.skipRestoredPages, 0);
    assert.equal(result.updateCounts.pages, 3);
    assert.equal(result.duplicateRestoredPages, 3);
});

test('#360 rejects unsupported versions, corrupt or missing entries, unsafe paths, symlinks, unlisted files, oversized archives, missing confirmation and denied callers before mutation', () => {
    const result = runBackupPhp('rejections');
    assert.equal(result.mutationsOccurred, false);
    assert.equal(result.badVersionCode, 'wp_mem_unsupported_snapshot_version');
    assert.equal(result.corruptCode, 'wp_mem_integrity_mismatch');
    assert.equal(result.missingCode, 'wp_mem_missing_entry');
    assert.equal(result.unsafePathCode, 'wp_mem_unsafe_archive_path');
    assert.equal(result.symlinkCode, 'wp_mem_unsafe_archive_path');
    assert.equal(result.unlistedCode, 'wp_mem_unlisted_entry');
    assert.equal(result.portableCode, 'wp_mem_unsupported_snapshot_format');
    assert.match(result.portableMessage, /wp-mem-workspace-export/i);
    assert.match(result.portableMessage, /wp-mem-workspace-snapshot/i);
    assert.equal(result.notionCode, 'wp_mem_unsupported_snapshot_format');
    assert.match(result.notionMessage, /Import flow/i);
    assert.equal(result.evilPortableCode, 'wp_mem_unsafe_archive_path');
    assert.equal(result.oversizeCode, 'wp_mem_archive_too_large');
    assert.equal(result.noConfirmCode, 'wp_mem_confirmation_required');
    assert.equal(result.editorStatus, 403);
    assert.equal(result.editorRestoreCode, 'wp_mem_backup_forbidden');
    assert.equal(result.anonStatus, 401);
});

test('#360 recovers cleanly from an interrupted restore on safe retry without duplicating existing objects', () => {
    const result = runBackupPhp('interrupted_retry');
    assert.equal(result.firstStatus, 'partial');
    assert.equal(result.firstPartialCount, 1);
    assert.equal(result.firstRestoredPages, 1);
    assert.ok(result.preview2WouldSkip >= 2);
    assert.equal(result.retryStatus, 'completed');
    assert.equal(result.retryPartialCount, 0);
    assert.equal(result.retrySkippedPages, 1);
    assert.equal(result.retrySkippedAtts, 1);
    assert.equal(result.totalPagesAfter, 3);
    assert.equal(result.totalDbsAfter, 2);
    assert.equal(result.totalRecsAfter, 2);
    assert.equal(result.hierarchyIntact, true);
});

test('#360 validates client file selection, explicit confirmation phrase and binary download helpers', () => {
    assert.deepEqual(validateSnapshotFileSelection({ name: 'notes.md', size: 100 }), {
        ok: false,
        error: 'Workspace snapshots must be .zip archives.',
    });
    assert.deepEqual(validateSnapshotFileSelection({ name: 'empty.zip', size: 0 }), {
        ok: false,
        error: 'The selected snapshot file is empty.',
    });
    assert.equal(validateSnapshotFileSelection({ name: 'huge.zip', size: 500 }, { maxZipBytes: 100 }).ok, false);
    assert.deepEqual(validateSnapshotFileSelection({ name: 'snapshot.zip', size: 1024 }, { maxZipBytes: 4096 }), {
        ok: true,
    });

    const preview = {
        valid: true,
        confirmationToken: 'cfm_example',
        confirmationPhrase: 'RESTORE 1234ABCD',
    };
    assert.equal(isRestoreConfirmationReady(preview, false, 'RESTORE 1234ABCD'), false);
    assert.equal(isRestoreConfirmationReady(preview, true, 'RESTORE WRONG'), false);
    assert.equal(isRestoreConfirmationReady(preview, true, 'restore 1234abcd'), true);

    assert.equal(formatSnapshotBytes(1536), '1.5 KB');
    assert.equal(
        formatSnapshotCounts({ pages: 2, posts: 1, databases: 1, records: 3, attachments: 1, comments: 2, grants: 1 }),
        '2 pages · 1 posts · 1 databases · 3 records · 1 attachments · 2 comments · 1 grants'
    );
    assert.deepEqual(Array.from(decodeBase64Bytes(Buffer.from('PK\x03\x04').toString('base64'))), [80, 75, 3, 4]);
});

test('#360 enforces attachment privacy defaults (#562), rejects serialized meta strings (#563), and binds confirmation tokens to duplicateHandling (#567)', () => {
    const result = runBackupPhp('security_562_563_567');

    // #562 attachment privacy defaults and fail-closed restore.
    assert.deepEqual(result.privacyHelpers, {
        publicPagePublic: false,
        privatePagePrivate: true,
        draftPagePrivate: true,
        unmarkedPublishPrivate: true,
        internalPagePrivate: true,
        databasePrivate: true,
        recordPrivate: true,
        unknownParentPrivate: true,
        unattachedPublic: false,
        unattachedPrivateFlag: true,
        unattachedProtectedUrl: true,
    });
    assert.equal(result.hasPrivacyWarning, true);
    assert.equal(result.failClosedStatus, 'partial');
    assert.equal(result.failClosedCode, 'wp_mem_private_media_storage_unavailable');
    assert.equal(result.secretInPublicUploads, false);
    assert.equal(result.publicDocRestored, true);

    // #563 serialized meta detection, snapshot omission, inspect rejection and direct defense in depth.
    assert.equal(result.sourceOmittedSerialized, true);
    assert.deepEqual(result.serializedChecks, {
        stdClass: true,
        paddedStdClass: true,
        plusLenObj: true,
        trailingObj: true,
        customObj: true,
        arrayObj: true,
        stringSerialized: true,
        nullSerialized: true,
        enumSerialized: true,
        nestedArray: true,
        plainText: false,
        urlText: false,
        colonLabel: false,
        proseBrace: false,
        proseRevision: false,
        proseBoolPrefix: false,
        badStrLen: false,
        safeNested: false,
    });
    assert.equal(result.doc563ValCode, 'wp_mem_unsafe_meta_value');
    assert.equal(result.doc563RestCode, 'wp_mem_unsafe_meta_value');
    assert.equal(result.nested563ValCode, 'wp_mem_unsafe_meta_value');
    assert.equal(result.alt563ValCode, 'wp_mem_unsafe_meta_value');
    assert.equal(result.noMutationsOn563, true);
    assert.equal(result.directMetaBlocked, true);

    // #567 confirmation token bound to duplicateHandling.
    assert.equal(result.misuseUpdateCode, 'wp_mem_confirmation_mismatch');
    assert.equal(result.misuseDuplicateCode, 'wp_mem_confirmation_mismatch');
    assert.equal(result.misuseDefaultSkipCode, 'wp_mem_confirmation_mismatch');
    assert.equal(result.titlePreservedOnMisuse, true);
    assert.equal(result.pagesNotDuplicated, true);
    assert.equal(result.validUpdateStatus, 'completed');
    assert.equal(result.titleUpdatedOnValid, true);
});

test('#360 warns on WordPress.com hosted restore exception while keeping explicitly private snapshot attachments fail-closed (#562)', () => {
    const result = runBackupPhp('hosted_media_562');
    assert.equal(result.missingDirProtected, true);
    assert.equal(result.missingDirCreated, false);
    assert.equal(result.nullByteProtected, false);
    assert.equal(result.relativeProtected, false);
    assert.equal(result.regularFileProtected, false);
    assert.equal(result.symlinkCandidateProtected, false);
    assert.equal(result.symlinkAncestorProtected, false);
    assert.equal(result.danglingAncestorProtected, false);
    assert.equal(result.valHostedHasPublicWarning, true);
    assert.equal(result.valHostedNoPrivateUnavailable, true);
    assert.equal(result.restHostedStatus, 'completed');
    assert.equal(result.restHostedHasPublicWarning, true);
    assert.equal(result.hostedUploaded, true);

    assert.equal(result.valPrivateWarnsUnavailable, true);
    assert.equal(result.restPrivateStatus, 'partial');
    assert.equal(result.restPrivateFailureCode, 'wp_mem_private_media_unconfigured');
    assert.equal(result.privateLeaked, false);

    assert.equal(result.restUrlStatus, 'partial');
    assert.equal(result.restUrlFailureCode, 'wp_mem_private_media_unconfigured');
    assert.equal(result.urlLeaked, false);
});
