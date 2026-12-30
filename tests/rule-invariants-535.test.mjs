import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import { updateRecordPage } from '../src/database/40.mjs';
import { buildCalendarMonth } from '../src/database/48.mjs';
import { evaluateGuestPageAccess } from '../src/collaboration/60.mjs';
import { resolvePagePath } from '../src/pages/22.mjs';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const backupPhp = fileURLToPath(new URL('../includes/backup.php', import.meta.url));
const sharingPhp = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));
const wikiChangesPhp = fileURLToPath(new URL('../includes/wiki-changes.php', import.meta.url));
const abilitiesPhp = fileURLToPath(new URL('../includes/abilities.php', import.meta.url));
const documentPhp = fileURLToPath(new URL('../includes/document.php', import.meta.url));
const transferPhp = fileURLToPath(new URL('../includes/transfer.php', import.meta.url));
const mentionsPhp = fileURLToPath(new URL('../includes/features/66.php', import.meta.url));
const pageOwnerPhp = fileURLToPath(new URL('../includes/page-owner.php', import.meta.url));
const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));
const permissionsPhp = fileURLToPath(new URL('../includes/permissions.php', import.meta.url));
const loginPhp = fileURLToPath(new URL('../includes/login.php', import.meta.url));
const guestsPhp = fileURLToPath(new URL('../includes/guests.php', import.meta.url));
const feature22Php = fileURLToPath(new URL('../includes/features/22.php', import.meta.url));
const mediaPhp = fileURLToPath(new URL('../includes/media.php', import.meta.url));
const rolesPhp = fileURLToPath(new URL('../includes/roles.php', import.meta.url));

/**
 * @param {string} code
 * @param {Record<string, unknown>} [payload]
 */
function runPhp(code, payload = {}) {
    const out = execFileSync('php', ['-r', code], {
        cwd: repoRoot,
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

const phpPrelude = `
define('ABSPATH', ${JSON.stringify(repoRoot + '/')});
function add_action() {}
function add_filter() {}
function register_rest_route() {}
function __($text) { return (string) $text; }
function is_wp_error($value) { return $value instanceof WP_Error; }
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
    public function get_error_data() { return $this->data; }
}
class WP_User {
    public int $ID;
    public string $user_login;
    public string $user_email;
    public string $display_name;
    public array $roles;
    public string $user_pass;
    public string $user_activation_key;
    public array $allcaps = [];
    public function __construct(array $props) {
        foreach ($props as $key => $value) {
            $this->$key = $value;
        }
    }
    public function exists() { return $this->ID > 0; }
}
class WP_Post {
    public int $ID = 0;
    public string $post_type = 'page';
    public string $post_status = 'publish';
    public int $post_author = 1;
    public string $post_password = '';
    public function __construct(array $props = []) {
        foreach ($props as $key => $value) {
            $this->$key = $value;
        }
    }
}
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
`;

test('#535 backup user records omit password hashes, activation keys, session tokens and application passwords', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_userdata($id) {
            return new WP_User([
                'ID' => (int) $id,
                'user_login' => 'ada',
                'user_email' => 'ada@example.test',
                'display_name' => 'Ada',
                'roles' => ['editor'],
                'user_pass' => '$P$secrethash',
                'user_activation_key' => 'activate-me',
            ]);
        }
        require $input['backup'];
        $users = wp_mem_backup_collect_users([7]);
        echo json_encode([
            'keys' => array_keys($users[0] ?? []),
            'encoded' => json_encode($users),
        ], JSON_THROW_ON_ERROR);
        `,
        { backup: backupPhp },
    );
    assert.deepEqual(result.keys, ['id', 'login', 'email', 'displayName', 'roles']);
    assert.equal(result.encoded.includes('user_pass'), false);
    assert.equal(result.encoded.includes('secrethash'), false);
    assert.equal(result.encoded.includes('user_activation_key'), false);
    assert.equal(result.encoded.includes('activate-me'), false);
    assert.equal(result.encoded.includes('session_tokens'), false);
    assert.equal(result.encoded.includes('application_passwords'), false);
});

test('#535 backup remapping leaves external page_id and hash URLs unchanged', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        require $input['backup'];
        $maps = [
            'posts' => [12 => 99],
            'sourceBases' => [[
                'scheme' => 'https',
                'host' => 'old.test',
                'port' => 443,
                'path' => '/',
            ]],
            'targetUrls' => [
                'home' => 'https://new.test/',
                'workspace' => 'https://new.test/workspace/',
                'admin' => 'https://new.test/wp-admin/',
            ],
        ];
        $external = 'See https://cdn.example.test/file?page_id=12 and https://cdn.example.test/#/read/12';
        $internal = 'See https://old.test/?page_id=12';
        echo json_encode([
            'external' => wp_mem_backup_remap_string_references($external, $maps),
            'internal' => wp_mem_backup_remap_string_references($internal, $maps),
        ], JSON_THROW_ON_ERROR);
        `,
        { backup: backupPhp },
    );
    assert.equal(
        result.external,
        'See https://cdn.example.test/file?page_id=12 and https://cdn.example.test/#/read/12',
    );
    assert.match(result.internal, /page_id=99/);
});

test('#535 workspace documents reject attachments, revisions and unrelated post types', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_post_meta() { return ''; }
        function is_user_logged_in() { return true; }
        function current_user_can() { return true; }
        function user_can() { return true; }
        function get_current_user_id() { return 1; }
        require $input['permissions'];
        require $input['document'];
        $attachment = new WP_Post(['ID' => 3, 'post_type' => 'attachment']);
        $revision = new WP_Post(['ID' => 4, 'post_type' => 'revision']);
        $shop = new WP_Post(['ID' => 5, 'post_type' => 'product']);
        $page = new WP_Post(['ID' => 6, 'post_type' => 'page']);
        echo json_encode([
            'types' => WP_MEM_DOCUMENT_TYPES,
            'attachment' => wp_mem_permissions_can_read_document( $attachment, 0, WP_Mem_Document_Read_Policy::LoginLockedPassword ),
            'revision' => wp_mem_permissions_can_read_document( $revision, 0, WP_Mem_Document_Read_Policy::LoginLockedPassword ),
            'product' => wp_mem_permissions_can_read_document( $shop, 0, WP_Mem_Document_Read_Policy::LoginLockedPassword ),
            'pageTypeAllowed' => in_array($page->post_type, WP_MEM_DOCUMENT_TYPES, true),
        ], JSON_THROW_ON_ERROR);
        `,
        { document: documentPhp, permissions: permissionsPhp },
    );
    assert.deepEqual(result.types, ['page', 'post', 'wp_mem_record']);
    assert.equal(result.attachment, false);
    assert.equal(result.revision, false);
    assert.equal(result.product, false);
    assert.equal(result.pageTypeAllowed, true);
});

test('#535 scoped sharing grants never satisfy manage or share', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        require $input['sharing'];
        echo json_encode([
            'editManage' => wp_mem_sharing_level_satisfies('edit', 'manage'),
            'editShare' => wp_mem_sharing_level_satisfies('edit', 'share'),
            'editEdit' => wp_mem_sharing_level_satisfies('edit', 'edit'),
            'hash' => wp_mem_sharing_hash_token('raw-share-token'),
        ], JSON_THROW_ON_ERROR);
        `,
        { sharing: sharingPhp },
    );
    assert.equal(result.editManage, false);
    assert.equal(result.editShare, false);
    assert.equal(result.editEdit, true);
    assert.equal(result.hash.includes('raw-share-token'), false);
    assert.match(result.hash, /^[a-f0-9]{64}$/);
});

test('#535 wiki verification ignores autosaves and revisions from another page', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        $GLOBALS['meta'] = $input['meta'];
        $GLOBALS['revs'] = [];
        foreach ($input['revs'] as $id => $rev) {
            $GLOBALS['revs'][(int) $id] = (object) $rev;
        }
        function get_post_meta($id, $key, $single = false) {
            return $GLOBALS['meta'][$id][$key] ?? '';
        }
        function wp_get_post_revision($id) {
            return $GLOBALS['revs'][(int) $id] ?? null;
        }
        function wp_is_post_autosave($revision) {
            return ! empty($revision->autosave);
        }
        function get_option($key, $default = false) { return $default; }
        require $input['wiki'];
        echo json_encode([
            'autosave' => wp_mem_wiki_verified_revision(10),
            'otherPage' => wp_mem_wiki_verified_revision(11),
            'ok' => wp_mem_wiki_verified_revision(12),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            wiki: wikiChangesPhp,
            meta: {
                10: { _wp_mem_verified_revision: 99 },
                11: { _wp_mem_verified_revision: 88 },
                12: { _wp_mem_verified_revision: 77 },
            },
            revs: {
                99: { ID: 99, post_parent: 10, autosave: true },
                88: { ID: 88, post_parent: 99, autosave: false },
                77: { ID: 77, post_parent: 12, autosave: false },
            },
        },
    );
    assert.equal(result.autosave, null);
    assert.equal(result.otherPage, null);
    assert.equal(result.ok.ID, 77);
});

test('#535 MCP dispatch rejects caller-supplied URLs and path traversal', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        class WP_REST_Request {
            public function __construct($method, $route) {}
            public function set_query_params($params) {}
            public function set_file_params($files) {}
            public function set_body_params($params) {}
            public function set_header($key, $value) {}
            public function set_body($body) {}
        }
        function rest_do_request($request) {
            throw new RuntimeException('dispatch must not run for an invalid path');
        }
        function wp_register_ability_category() {}
        function wp_register_ability() {}
        require $input['abilities'];
        $url = wp_mem_mcp_request('GET', 'https://evil.test/wp-mem/v1/pages');
        $dot = wp_mem_mcp_request('GET', '/pages/../secrets');
        echo json_encode([
            'urlCode' => $url->get_error_code(),
            'urlStatus' => $url->get_error_data()['status'] ?? null,
            'dotCode' => $dot->get_error_code(),
        ], JSON_THROW_ON_ERROR);
        `,
        { abilities: abilitiesPhp },
    );
    assert.equal(result.urlCode, 'wp_mem_invalid_path');
    assert.equal(result.urlStatus, 400);
    assert.equal(result.dotCode, 'wp_mem_invalid_path');
});

test('#535 mention search drops user_email even after a filter injects it', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function apply_filters($name, $value) {
            if ('wp_mem_mention_user_query_args' === $name && is_array($value)) {
                $value['search_columns'] = ['display_name', 'user_email', 'user_nicename'];
            }
            return $value;
        }
        require $input['mentions'];
        $args = wp_mem_mentions_query_args_without_email([
            'search' => '*ada*',
            'search_columns' => ['display_name', 'user_nicename'],
        ], 'ada');
        echo json_encode($args, JSON_THROW_ON_ERROR);
        `,
        { mentions: mentionsPhp },
    );
    assert.deepEqual(result.search_columns, ['display_name', 'user_nicename']);
    assert.equal(result.search_columns.includes('user_email'), false);
});

test('#535 leading Markdown H1 that contains a link or image is kept', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
        function esc_url($url) { return (string) $url; }
        require $input['transfer'];
        echo json_encode([
            'plain' => wp_mem_transfer_strip_leading_md_title("# Handbook\\n\\nBody"),
            'link' => wp_mem_transfer_strip_leading_md_title("# [Handbook](https://example.test/handbook)\\n\\nBody"),
            'image' => wp_mem_transfer_strip_leading_md_title("# ![Cover](cover.png)\\n\\nBody"),
        ], JSON_THROW_ON_ERROR);
        `,
        { transfer: transferPhp },
    );
    assert.equal(result.plain.includes('# Handbook'), false);
    assert.equal(result.link.startsWith('# [Handbook](https://example.test/handbook)'), true);
    assert.equal(result.image.startsWith('# ![Cover](cover.png)'), true);
});

test('#535 page owner resolution reports the credited author and does not invent one', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_userdata($id) {
            if (7 === (int) $id) {
                return new WP_User([
                    'ID' => 7,
                    'user_login' => 'ada',
                    'user_email' => 'ada@example.test',
                    'display_name' => 'Ada',
                    'roles' => ['editor'],
                    'user_pass' => 'x',
                    'user_activation_key' => '',
                ]);
            }
            return false;
        }
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        require $input['owner'];
        $owned = new WP_Post(['ID' => 1, 'post_author' => 7]);
        $missing = new WP_Post(['ID' => 2, 'post_author' => 99]);
        echo json_encode([
            'owned' => wp_mem_page_owner_unchecked($owned),
            'missing' => wp_mem_page_owner_unchecked($missing),
            'authorAfter' => $owned->post_author,
        ], JSON_THROW_ON_ERROR);
        `,
        { owner: pageOwnerPhp },
    );
    assert.deepEqual(result.owned, { ownerId: 7, ownerName: 'Ada' });
    assert.deepEqual(result.missing, { ownerId: 0, ownerName: null });
    assert.equal(result.authorAfter, 7);
});

test('#535 updating a missing record never creates it', () => {
    const database = {
        id: 'db-launch',
        title: 'Product Launch',
        editors: ['nina'],
        fields: [{ key: 'status', type: 'status' }],
        records: [
            {
                id: 'rec-1',
                title: 'Draft press release',
                fields: { status: 'Todo' },
                blocks: [],
            },
        ],
    };
    const next = updateRecordPage({
        database,
        recordId: 'rec-missing',
        fieldUpdates: { status: 'Review' },
        viewerId: 'nina',
    });
    assert.deepEqual(
        next.records.map((record) => record.id),
        ['rec-1'],
    );
    assert.equal(next.records[0].fields.status, 'Todo');
});

test('#535 calendar placement uses the selected date field and ignores publication dates', () => {
    const month = buildCalendarMonth({
        dateField: 'due',
        year: 2026,
        month: 6,
        viewerId: 'nina',
        records: [
            {
                id: 'rec-due-july',
                title: 'Published in June',
                publishedAt: '2026-06-10',
                fields: { due: '2026-07-02' },
            },
            {
                id: 'rec-due-june',
                title: 'Due in June',
                publishedAt: '2026-05-01',
                fields: { due: '2026-06-15' },
            },
        ],
    });
    const placed = Object.values(month.days).flatMap((records) => records.map((record) => record.id));
    assert.deepEqual(placed, ['rec-due-june']);
    assert.equal(placed.includes('rec-due-july'), false);
});

test('#535 guest invitations stay scoped to the invited page', () => {
    const pages = [
        { id: 'parent', parentId: null, visibility: 'private' },
        { id: 'child', parentId: 'parent', visibility: 'private' },
    ];
    const invitations = [
        {
            email: 'guest@example.test',
            pageId: 'parent',
            role: 'viewer',
            status: 'active',
        },
    ];
    const parent = evaluateGuestPageAccess({
        invitations,
        pages,
        guestEmail: 'guest@example.test',
        requestedPageId: 'parent',
    });
    const child = evaluateGuestPageAccess({
        invitations,
        pages,
        guestEmail: 'guest@example.test',
        requestedPageId: 'child',
    });
    assert.equal(parent.allowed, true);
    assert.equal(child.allowed, false);
});

test('#535 password-protected pages stay hidden from signed-in non-editors', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        $GLOBALS['can_edit'] = ! empty($input['canEdit']);
        function get_post($id) { return $id; }
        function get_current_user_id() { return 2; }
        function is_user_logged_in() { return true; }
        function user_can($user_id, $cap, $post_id = 0) {
            if ('edit_post' === $cap) {
                return ! empty($GLOBALS['can_edit']);
            }
            return 'read' === $cap || 'read_post' === $cap;
        }
        function current_user_can($cap, $post_id = 0) {
            return user_can(2, $cap, $post_id);
        }
        function get_post_meta() { return ''; }
        if (!defined('WP_MEM_DOCUMENT_TYPES')) define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        require $input['permissions'];
        require $input['databases'];
        $page = new WP_Post(['ID' => 21, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret']);
        echo json_encode(['allowed' => wp_mem_permissions_can_read_document($page, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord)], JSON_THROW_ON_ERROR);
        `,
        { databases: databasesPhp, permissions: permissionsPhp, canEdit: false },
    );
    assert.equal(result.allowed, false);

    const editor = runPhp(
        `
        ${phpPrelude}
        $GLOBALS['can_edit'] = ! empty($input['canEdit']);
        function get_post($id) { return $id; }
        function get_current_user_id() { return 2; }
        function is_user_logged_in() { return true; }
        function user_can($user_id, $cap, $post_id = 0) {
            if ('edit_post' === $cap) {
                return ! empty($GLOBALS['can_edit']);
            }
            return 'read' === $cap || 'read_post' === $cap;
        }
        function current_user_can($cap, $post_id = 0) {
            return user_can(2, $cap, $post_id);
        }
        function get_post_meta() { return ''; }
        if (!defined('WP_MEM_DOCUMENT_TYPES')) define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        require $input['permissions'];
        require $input['databases'];
        $page = new WP_Post(['ID' => 21, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret']);
        echo json_encode(['allowed' => wp_mem_permissions_can_read_document($page, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord)], JSON_THROW_ON_ERROR);
        `,
        { databases: databasesPhp, permissions: permissionsPhp, canEdit: true },
    );
    assert.equal(editor.allowed, true);
});

test('#535 scoped guests see only themselves in the database people list', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function wp_mem_guest_is_scoped_guest() { return true; }
        function wp_get_current_user() {
            return new WP_User([
                'ID' => 44,
                'user_login' => 'guest',
                'user_email' => 'guest@example.test',
                'display_name' => 'Guest',
                'roles' => ['subscriber'],
                'user_pass' => 'x',
                'user_activation_key' => '',
            ]);
        }
        function get_users() {
            throw new RuntimeException('guest people list must not load the member directory');
        }
        require $input['databases'];
        echo json_encode(wp_mem_databases_list_people(), JSON_THROW_ON_ERROR);
        `,
        { databases: databasesPhp },
    );
    assert.deepEqual(result, [{ id: 44, name: 'Guest' }]);
});

test('#535 a logged-out visitor gets no database embed markup', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function is_user_logged_in() { return false; }
        require $input['databases'];
        echo json_encode(['html' => wp_mem_databases_render_block(['databaseId' => 9])], JSON_THROW_ON_ERROR);
        `,
        { databases: databasesPhp },
    );
    assert.equal(result.html, '');
});

test('#535 the login form drops an off-site redirect_to for signed-out visitors', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        require $input['login'];
        echo json_encode([
            'redirect' => wp_mem_login_resolve_login_redirect([
                'destination' => 'https://evil.example/phish',
                'requested' => 'https://evil.example/phish',
                'authenticated' => false,
                'canRead' => false,
                'homeUrl' => 'https://workspace.example/',
                'adminUrl' => 'https://workspace.example/wp-admin/',
                'siteUrl' => 'https://workspace.example/',
            ]),
        ], JSON_THROW_ON_ERROR);
        `,
        { login: loginPhp },
    );
    assert.equal(result.redirect, '');
});

test('#535 hierarchical request paths never guess a flat same-slug page', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        require $input['feature'];
        echo json_encode([
            'hierarchical' => wp_mem_feature_22_should_block_404_guess('handbook/overview'),
            'flat' => wp_mem_feature_22_should_block_404_guess('overview'),
        ], JSON_THROW_ON_ERROR);
        `,
        { feature: fileURLToPath(new URL('../includes/features/22.php', import.meta.url)) },
    );
    assert.equal(result.hierarchical, true);
    assert.equal(result.flat, false);
});

test('#535 unresolved moved paths 404 instead of guessing a same-slug page', () => {
    const result = resolvePagePath({
        path: '/handbook/overview',
        viewer: { id: 'reader', role: 'reader' },
        pages: [
            {
                id: 1,
                title: 'Other overview',
                slug: 'overview',
                path: '/other/overview',
                status: 'published',
                visibility: 'public',
                authorId: 'alice',
            },
        ],
        redirects: [],
    });
    assert.equal(result.ok, false);
    assert.equal(result.status, 404);
    assert.equal(result.error, 'not_found');
});

test('#535 a shared guest viewing a document still sees the owner', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_userdata($id) {
            return new WP_User([
                'ID' => 7,
                'user_login' => 'ada',
                'user_email' => 'ada@example.test',
                'display_name' => 'Ada',
                'roles' => ['editor'],
                'user_pass' => 'x',
                'user_activation_key' => '',
            ]);
        }
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        enum WP_Mem_Document_Read_Policy: string { case LoginLockedPassword = 'login_locked_password'; }
        function wp_mem_permissions_can_read_document($post, $user_id = 0, $policy = null) { return true; }
        class WP_Mem_Feature_38_Wiki {
            public static function can_read_page($page, $user_id = 0) { return false; }
        }
        require $input['owner'];
        $page = new WP_Post(['ID' => 12, 'post_type' => 'page', 'post_author' => 7]);
        echo json_encode(wp_mem_page_owner_for_document($page), JSON_THROW_ON_ERROR);
        `,
        { owner: pageOwnerPhp },
    );
    assert.deepEqual(result, { ownerId: 7, ownerName: 'Ada' });
});

test('#535 a wiki viewer still sees the owner', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_userdata($id) {
            return new WP_User([
                'ID' => 7,
                'user_login' => 'ada',
                'user_email' => 'ada@example.test',
                'display_name' => 'Ada',
                'roles' => ['editor'],
                'user_pass' => 'x',
                'user_activation_key' => '',
            ]);
        }
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        enum WP_Mem_Document_Read_Policy: string { case LoginLockedPassword = 'login_locked_password'; }
        function wp_mem_permissions_can_read_document($post, $user_id = 0, $policy = null) { return false; }
        class WP_Mem_Feature_38_Wiki {
            public static function can_read_page($page, $user_id = 0) {
                return 9 === (int) $user_id;
            }
        }
        require $input['owner'];
        $page = new WP_Post(['ID' => 12, 'post_type' => 'page', 'post_author' => 7]);
        echo json_encode(wp_mem_page_owner_for_wiki($page, 9), JSON_THROW_ON_ERROR);
        `,
        { owner: pageOwnerPhp },
    );
    assert.deepEqual(result, { ownerId: 7, ownerName: 'Ada' });
});

test('#535 a denied user does not see the page owner', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_userdata($id) {
            return new WP_User([
                'ID' => 7,
                'user_login' => 'ada',
                'user_email' => 'ada@example.test',
                'display_name' => 'Ada',
                'roles' => ['editor'],
                'user_pass' => 'x',
                'user_activation_key' => '',
            ]);
        }
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        enum WP_Mem_Document_Read_Policy: string { case LoginLockedPassword = 'login_locked_password'; }
        function wp_mem_permissions_can_read_document($post, $user_id = 0, $policy = null) { return false; }
        class WP_Mem_Feature_38_Wiki {
            public static function can_read_page($page, $user_id = 0) { return false; }
        }
        require $input['owner'];
        $page = new WP_Post(['ID' => 12, 'post_type' => 'page', 'post_author' => 7]);
        echo json_encode([
            'document' => wp_mem_page_owner_for_document($page),
            'wiki' => wp_mem_page_owner_for_wiki($page, 3),
            'unchecked' => wp_mem_page_owner_unchecked($page),
        ], JSON_THROW_ON_ERROR);
        `,
        { owner: pageOwnerPhp },
    );
    assert.deepEqual(result.document, { ownerId: 0, ownerName: null });
    assert.deepEqual(result.wiki, { ownerId: 0, ownerName: null });
    assert.deepEqual(result.unchecked, { ownerId: 7, ownerName: 'Ada' });
});

test('#535 moving a page forgets its current path so the live URL does not self-redirect', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        $GLOBALS['history'] = ['handbook/overview', 'handbook/notes'];
        function delete_post_meta($id, $key, $value) {
            $GLOBALS['history'] = array_values(array_filter(
                $GLOBALS['history'],
                static fn($path) => $path !== $value
            ));
            return true;
        }
        function get_post_meta($id, $key, $single = false) {
            return $GLOBALS['history'];
        }
        require $input['feature'];
        wp_mem_feature_22_forget_current_path(9, 'handbook/notes');
        echo json_encode(['history' => get_post_meta(9, '_wp_mem_old_page_path')], JSON_THROW_ON_ERROR);
        `,
        { feature: feature22Php },
    );
    assert.deepEqual(result.history, ['handbook/overview']);
    assert.equal(result.history.includes('handbook/notes'), false);
});

test('#535 a blank line continues a Markdown list only when the next item keeps the list', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function wp_strip_all_tags($text) { return strip_tags((string) $text); }
        function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
        function esc_url($url) { return (string) $url; }
        function wp_kses_post($html) { return (string) $html; }
        require $input['serialize'];
        require $input['transfer'];
        echo json_encode([
            'continued' => wp_mem_transfer_list_index_after_blank_lines(['- One', '', '- Two'], 1, 0, false),
            'ended' => wp_mem_transfer_list_index_after_blank_lines(['- One', '', 'After'], 1, 0, false),
            'blocks' => wp_mem_transfer_markdown_to_blocks("- One\\n\\n- Two")['blocks'],
        ], JSON_THROW_ON_ERROR);
        `,
        {
            transfer: transferPhp,
            serialize: fileURLToPath(new URL('./support/core-serialize-block.php', import.meta.url)),
        },
    );
    assert.equal(result.continued, 2);
    assert.equal(result.ended, null);
    assert.match(result.blocks, /One/);
    assert.match(result.blocks, /Two/);
});

test('#535 a password-protected database stays hidden from a signed-in non-editor', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        function get_post($id) {
            return new WP_Post([
                'ID' => 31,
                'post_type' => 'wp_mem_db',
                'post_status' => 'publish',
                'post_password' => 'secret',
                'post_author' => 1,
            ]);
        }
        function get_current_user_id() { return 8; }
        function get_post_meta() { return ''; }
        function user_can($user_id, $cap, $post_id = 0) {
            return 'read' === $cap;
        }
        function get_user_option() { return []; }
        function post_password_required() { return false; }
        function absint($value) { return abs((int) $value); }
        function wp_mem_permissions_get_object($id) { return get_post($id); }
        require $input['sharing'];
        echo json_encode([
            'reader' => wp_mem_sharing_can(31, 'read', 8),
        ], JSON_THROW_ON_ERROR);
        `,
        { sharing: sharingPhp },
    );
    assert.equal(result.reader, false);
});

test('#535 an accepted invitation without a grant does not stay active', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        require $input['guests'];
        $inventory = wp_mem_guests_build_inventory([
            [
                'id' => 15,
                'exists' => true,
                'canManage' => true,
                'postType' => 'page',
                'status' => 'publish',
                'title' => 'Handbook',
                'grants' => [],
                'invites' => [[
                    'id' => 'inv_orphan',
                    'page_id' => 15,
                    'email' => 'guest@example.test',
                    'level' => 'view',
                    'status' => 'accepted',
                    'accepted_by' => 44,
                    'accepted_at' => 100,
                    'created_at' => 90,
                ]],
            ],
        ], ['now' => 200, 'state' => 'all']);
        echo json_encode($inventory, JSON_THROW_ON_ERROR);
        `,
        { guests: guestsPhp },
    );
    const entries = result.entries || result.items || result.guests || [];
    const orphan = entries.find((entry) => entry.recordId === 'inv_orphan' || entry.guestEmail === 'guest@example.test');
    assert.ok(orphan, JSON.stringify(result));
    assert.notEqual(orphan.state, 'active');
});

test('#535 a visitor cannot read a private attachment permalink', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        class GuardStop extends Exception {
            public int $status;
            public function __construct(string $message, int $status) {
                parent::__construct($message);
                $this->status = $status;
            }
        }
        function is_attachment() { return true; }
        function get_queried_object() {
            return new WP_Post([
                'ID' => 41,
                'post_type' => 'attachment',
                'post_status' => 'private',
                'post_parent' => 12,
            ]);
        }
        function get_post_meta() { return ''; }
        function get_post_mime_type() { return 'text/plain'; }
        function get_current_user_id() { return 0; }
        function is_user_logged_in() { return false; }
        function user_can() { return false; }
        function nocache_headers() {}
        function wp_die($message, $title = '', $args = []) {
            throw new GuardStop((string) $message, (int) ($args['response'] ?? 0));
        }
        function absint($value) { return abs((int) $value); }
        function esc_html__($text) { return (string) $text; }
        require $input['media'];
        try {
            wp_mem_media_guard_attachment_template();
            echo json_encode(['blocked' => false], JSON_THROW_ON_ERROR);
        } catch (GuardStop $stop) {
            echo json_encode(['blocked' => true, 'status' => $stop->status], JSON_THROW_ON_ERROR);
        }
        `,
        { media: mediaPhp },
    );
    assert.equal(result.blocked, true);
    assert.equal(result.status, 401);
});

test('#535 roles/me returns the signed-in user without a member directory', () => {
    const result = runPhp(
        `
        ${phpPrelude}
        class WP_REST_Request {
            public function get_param($key) { return null; }
        }
        class WP_REST_Response {
            public $data;
            public function __construct($data, $status = 200) { $this->data = $data; }
            public function get_data() { return $this->data; }
        }
        function wp_get_current_user() {
            $user = new WP_User([
                'ID' => 3,
                'user_login' => 'reader',
                'user_email' => 'reader@example.test',
                'display_name' => 'Reader',
                'roles' => ['subscriber'],
                'user_pass' => 'x',
                'user_activation_key' => '',
            ]);
            $user->allcaps = ['read' => true];
            return $user;
        }
        function get_current_blog_id() { return 1; }
        function get_current_user_id() { return 3; }
        function current_user_can() { return false; }
        function wp_roles() {
            return (object) ['roles' => [
                'subscriber' => ['name' => 'Subscriber', 'capabilities' => ['read' => true]],
            ]];
        }
        function get_editable_roles() { return wp_roles()->roles; }
        require $input['roles'];
        $response = wp_mem_roles_rest_me(new WP_REST_Request());
        echo json_encode($response->get_data(), JSON_THROW_ON_ERROR);
        `,
        { roles: rolesPhp },
    );
    assert.equal(result.user.id, 3);
    assert.equal(result.members, undefined);
    assert.equal(result.ownerCount, undefined);
    assert.equal(JSON.stringify(result).includes('admin@example.test'), false);
});
