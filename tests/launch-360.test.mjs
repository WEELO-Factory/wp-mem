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
        define('WP_MEM_VERSION', '0.0.6');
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
            update_post_meta($parentId, '_my_api_secret_token', 'SHOULD_NEVER_EXPORT');
            update_post_meta($parentId, '_wp_mem_sharing_links', [['id' => 'lnk_1', 'tokenHash' => 'secret_hash_123']]);
            update_post_meta($parentId, '_wp_mem_sharing_invites', [['id' => 'inv_1', 'tokenHash' => 'secret_inv_456']]);

            $childId = wp_insert_post([
                'post_type' => 'page', 'post_title' => 'Incident Runbook', 'post_name' => 'incident-runbook',
                'post_status' => 'private', 'post_parent' => $parentId, 'post_author' => 3,
                'post_content' => 'Private recovery steps with link #/read/' . $parentId,
            ]);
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

            $projectsDb = wp_insert_post(['post_type' => 'wp_mem_db', 'post_title' => 'Projects', 'post_status' => 'publish', 'post_author' => 1]);
            $tasksDb = wp_insert_post(['post_type' => 'wp_mem_db', 'post_title' => 'Tasks', 'post_status' => 'private', 'post_author' => 1]);

            update_post_meta($projectsDb, '_wp_mem_db_schema', [
                ['id' => 'owner', 'name' => 'Owner', 'type' => 'person'],
            ]);
            update_post_meta($tasksDb, '_wp_mem_db_schema', [
                ['id' => 'points', 'name' => 'Points', 'type' => 'number'],
                ['id' => 'project', 'name' => 'Project', 'type' => 'relation', 'targetDb' => $projectsDb],
                ['id' => 'assignee', 'name' => 'Assignee', 'type' => 'person'],
            ]);
            update_post_meta($tasksDb, '_wp_mem_db_views', [
                ['id' => 'view_board', 'name' => 'Board', 'layout' => 'board'],
            ]);
            update_post_meta($tasksDb, '_wp_mem_db_default_view', 'view_board');

            $projRec = wp_insert_post(['post_type' => 'wp_mem_record', 'post_title' => 'Reliability Q4', 'post_status' => 'publish', 'post_author' => 1]);
            update_post_meta($projRec, '_wp_mem_db', $projectsDb);
            update_post_meta($projRec, '_wp_mem_fields', ['owner' => 2]);

            $taskRec = wp_insert_post(['post_type' => 'wp_mem_record', 'post_title' => 'Verify restore', 'post_status' => 'private', 'post_author' => 1]);
            update_post_meta($taskRec, '_wp_mem_db', $tasksDb);
            update_post_meta($taskRec, '_wp_mem_fields', ['points' => 8, 'project' => [$projRec], 'assignee' => 3]);

            $cmt1 = wp_insert_comment(['comment_post_ID' => $childId, 'user_id' => 2, 'comment_author' => 'Editor', 'comment_content' => 'Reviewed runbook.']);
            wp_insert_comment(['comment_post_ID' => $childId, 'comment_parent' => $cmt1, 'user_id' => 3, 'comment_author' => 'Former Member', 'comment_content' => 'Follow up.']);

            update_option('wp_mem_default_admin_mode', 'native');
            update_option('wp_mem_wiki_root_page_id', $parentId);
            update_user_option(2, 'wp_mem_tree_pins', [$childId]);

            return compact('attId', 'parentId', 'childId', 'pwPageId', 'projectsDb', 'tasksDb', 'projRec', 'taskRec');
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
                    foreach (['SHOULD_NEVER_EXPORT', 'secret_hash_123', 'secret_inv_456', 'top-secret-pass'] as $needle) {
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

                $taskSchema = get_post_meta($newTaskDb, '_wp_mem_db_schema', true);
                $taskFields = get_post_meta($newTaskR, '_wp_mem_fields', true);
                $childGrants = get_post_meta($newChild, '_wp_mem_sharing_grants', true);
                $attDiskBytes = file_get_contents(get_attached_file($newAtt));
                $settingsRestored = get_option('wp_mem_default_admin_mode') === 'native' && (int) get_option('wp_mem_wiki_root_page_id') === $newParent;
                $editorPinsRemapped = get_user_option('wp_mem_tree_pins', 20) === [$newChild];

                // Test duplicate handling: skip vs update vs duplicate.
                $previewSkip = wp_mem_backup_validate_archive_file($zipFile, 'skip');
                $retrySkip = wp_mem_backup_restore_archive_file($zipFile, [
                    'confirm' => true,
                    'confirmationToken' => $previewSkip['confirmationToken'],
                    'duplicateHandling' => 'skip',
                ]);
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
                    'unresolvedCount' => count($preview['unresolvedIdentities']),
                    'status' => $restored['status'],
                    'parentMatches' => get_post($newChild)->post_parent === $newParent,
                    'parentPublic' => get_post($newParent)->post_status === 'publish' && get_post_meta($newParent, '_wp_mem_explicit_public', true) === '1',
                    'pwPageDowngradedPrivate' => get_post($newPwPage)->post_status === 'private' && '' === get_post_meta($newPwPage, '_wp_mem_explicit_public', true),
                    'customMetaPreserved' => get_post_meta($newParent, '_custom_tag', true) === 'core-ops',
                    'childAuthorFallbackToOperator' => (int) get_post($newChild)->post_author === 1,
                    'childContentLinkRemapped' => strpos(get_post($newChild)->post_content, '#/read/' . $newParent) !== false,
                    'parentAttachmentRemapped' => strpos(get_post($newParent)->post_content, 'wp-image-' . $newAtt) !== false
                        && strpos(get_post($newParent)->post_content, wp_get_attachment_url($newAtt)) !== false,
                    'mediaBytesExact' => $attDiskBytes === $pngBytes,
                    'mediaVerified' => $restored['verification']['attachmentsVerified'],
                    'schemaTargetDbRemapped' => (int) $taskSchema[1]['targetDb'] === $newProjDb,
                    'recordRelationRemapped' => $taskFields['project'] === [$newProjR],
                    'recordNumberPreserved' => $taskFields['points'] === 8,
                    'missingPersonCleared' => $taskFields['assignee'] === null,
                    'resolvedOwnerRemapped' => (int) get_post_meta($newProjR, '_wp_mem_fields', true)['owner'] === 20,
                    'grantsFailClosedOnlyEditor' => count($childGrants) === 1 && (int) $childGrants[0]['user_id'] === 20 && $childGrants[0]['level'] === 'edit',
                    'recordsIndexed' => !empty($GLOBALS['state']['indexed'][$newTaskR]) && !empty($GLOBALS['state']['indexed'][$newProjR]),
                    'settingsRestored' => $settingsRestored,
                    'editorPinsRemapped' => $editorPinsRemapped,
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

                // 7. Oversized input (via wp_mem_backup_limits filter).
                $resetTarget(false);
                $beforeCount = count($GLOBALS['state']['posts']);

                $resVersion  = wp_mem_backup_validate_archive_file($badVersion);
                $resCorrupt  = wp_mem_backup_validate_archive_file($corruptEntry);
                $resMissing  = wp_mem_backup_validate_archive_file($missingEntry);
                $resUnsafe   = wp_mem_backup_validate_archive_file($unsafePath);
                $resSymlink  = wp_mem_backup_validate_archive_file($symlinkZip);
                $resUnlisted = wp_mem_backup_validate_archive_file($unlistedZip);

                add_filter('wp_mem_backup_limits', static fn($l) => array_merge($l, ['maxZipBytes' => 100]));
                $resOversize = wp_mem_backup_validate_archive_file($goodZip);
                $GLOBALS['state']['filters'] = [];

                // 8. Missing confirmation rejected before mutation.
                $resNoConfirm = wp_mem_backup_restore_archive_file($goodZip, ['confirm' => false, 'confirmationToken' => '']);

                // 9. Denied callers (editor & anonymous).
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
    assert.equal(result.unresolvedCount, 1);
    assert.equal(result.status, 'completed');
    assert.equal(result.parentMatches, true);
    assert.equal(result.parentPublic, true);
    assert.equal(result.pwPageDowngradedPrivate, true);
    assert.equal(result.customMetaPreserved, true);
    assert.equal(result.childAuthorFallbackToOperator, true);
    assert.equal(result.childContentLinkRemapped, true);
    assert.equal(result.parentAttachmentRemapped, true);
    assert.equal(result.mediaBytesExact, true);
    assert.equal(result.mediaVerified, 1);
    assert.equal(result.schemaTargetDbRemapped, true);
    assert.equal(result.recordRelationRemapped, true);
    assert.equal(result.recordNumberPreserved, true);
    assert.equal(result.missingPersonCleared, true);
    assert.equal(result.resolvedOwnerRemapped, true);
    assert.equal(result.grantsFailClosedOnlyEditor, true);
    assert.equal(result.recordsIndexed, true);
    assert.equal(result.settingsRestored, true);
    assert.equal(result.editorPinsRemapped, true);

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
        confirmationToken: 'cfm_0123456789abcdef',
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
