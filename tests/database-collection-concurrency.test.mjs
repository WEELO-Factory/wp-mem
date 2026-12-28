import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));
const sharingLivePhp = fileURLToPath(new URL('../includes/sharing-live.php', import.meta.url));

function runPhpHarness(scriptBody, { includeSharingLive = true } = {}) {
    const requireSharing = includeSharingLive ? 'require $argv[2];' : '';
    const harness = `
define('ABSPATH', dirname($argv[1]) . '/');

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = []) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class WP_Post {
    public $ID;
    public $post_type;
    public $post_status;
    public $post_author;
    public $post_title;
    public $post_content;
    public $post_name;
    public function __construct(array $props) {
        foreach ($props as $k => $v) {
            $this->$k = $v;
        }
    }
}

class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data = null, $status = 200) {
        $this->data = $data;
        $this->status = $status;
    }
}

class WP_REST_Request {
    private $params;
    private $json;
    public function __construct(array $params = [], $json = null) {
        $this->params = $params;
        $this->json = $json;
    }
    public function get_param($key) { return $this->params[$key] ?? null; }
    public function get_url_params() { return $this->params; }
    public function get_params() { return $this->params; }
    public function get_json_params() { return is_array($this->json) ? $this->json : $this->params; }
}

function home_url($path = '/') { return 'https://example.test' . $path; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function wp_mem_entry_workspace_url($hash = '') {
    return 'https://example.test/wp-admin/admin.php?page=wp-mem' . ($hash ? '#/' . ltrim($hash, '#/') : '');
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function rest_ensure_response($data) {
    return $data instanceof WP_REST_Response ? $data : new WP_REST_Response($data, 200);
}
function __($text) { return $text; }
function absint($v) { return abs((int) $v); }
function sanitize_text_field($str) { return trim(strip_tags((string) $str)); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $key)); }
function sanitize_textarea_field($str) { return trim(strip_tags((string) $str)); }
function wp_kses_post($str) { return (string) $str; }

$GLOBALS['hooks'] = [];
function add_action($tag, $cb, $prio = 10, $args = 1) {
    $GLOBALS['hooks'][$tag][] = $cb;
}
function add_filter($tag, $cb, $prio = 10, $args = 1) {
    $GLOBALS['hooks'][$tag][] = $cb;
}
function do_action($tag, ...$args) {
    foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) {
        $cb(...$args);
    }
}
function apply_filters($tag, $value, ...$args) {
    foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) {
        $value = $cb($value, ...$args);
    }
    return $value;
}

$GLOBALS['uid'] = 1;
$GLOBALS['caps'] = [
    1 => ['edit_post' => true, 'read_post' => true, 'read' => true],
    2 => ['edit_post' => true, 'read_post' => true, 'read' => true],
    3 => ['edit_post' => false, 'read_post' => true, 'read' => true],
    4 => ['edit_post' => false, 'read_post' => false, 'read' => true],
];
function get_current_user_id() { return $GLOBALS['uid']; }
function is_user_logged_in() { return $GLOBALS['uid'] > 0; }
function current_user_can($cap, ...$args) {
    $u = $GLOBALS['uid'];
    if ($cap === 'manage_options') return $u === 1;
    if ($cap === 'edit_others_pages' || $cap === 'read_private_pages') return $u === 1 || $u === 2;
    return (bool) ($GLOBALS['caps'][$u][$cap] ?? false);
}

$GLOBALS['id_seq'] = 0;
$GLOBALS['next_passwords'] = [];
function wp_generate_password($len = 8) {
    if (!empty($GLOBALS['next_passwords'])) {
        return array_shift($GLOBALS['next_passwords']);
    }
    $GLOBALS['id_seq']++;
    return 'gen' . str_pad((string) $GLOBALS['id_seq'], 5, '0', STR_PAD_LEFT);
}

$GLOBALS['posts_db'] = [
    10 => new WP_Post([
        'ID' => 10,
        'post_type' => 'wp_mem_db',
        'post_status' => 'publish',
        'post_author' => 1,
        'post_title' => 'Roadmap DB',
        'post_content' => '',
        'post_name' => 'roadmap-db',
    ]),
    11 => new WP_Post([
        'ID' => 11,
        'post_type' => 'wp_mem_db',
        'post_status' => 'publish',
        'post_author' => 1,
        'post_title' => 'Other DB',
        'post_content' => '',
        'post_name' => 'other-db',
    ]),
    12 => new WP_Post([
        'ID' => 12,
        'post_type' => 'wp_mem_db',
        'post_status' => 'trash',
        'post_author' => 1,
        'post_title' => 'Trashed DB',
        'post_content' => '',
        'post_name' => 'trashed-db',
    ]),
];

// Backing database store vs in-request WordPress object cache.
$GLOBALS['meta_db'] = [
    10 => [
        '_wp_mem_db_schema' => [
            ['id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => ['To do', 'In progress', 'Done'], 'default' => 'To do', 'required' => false],
            ['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'default' => '', 'required' => false],
        ],
        '_wp_mem_db_views' => [
            ['id' => 'view_table', 'name' => 'Table', 'layout' => 'table', 'visibility' => 'shared', 'ownerId' => 1, 'groupBy' => '', 'statusField' => '', 'dateField' => '', 'sort' => [], 'filters' => [], 'visibleFields' => ['status', 'notes'], 'pageSize' => 25],
            ['id' => 'view_board', 'name' => 'Board', 'layout' => 'board', 'visibility' => 'shared', 'ownerId' => 1, 'groupBy' => '', 'statusField' => 'status', 'dateField' => '', 'sort' => [], 'filters' => [], 'visibleFields' => ['status', 'notes'], 'pageSize' => 25],
            ['id' => 'view_priv_u1', 'name' => 'U1 Private', 'layout' => 'table', 'visibility' => 'private', 'ownerId' => 1, 'groupBy' => '', 'statusField' => '', 'dateField' => '', 'sort' => [], 'filters' => [], 'visibleFields' => ['status'], 'pageSize' => 25],
            ['id' => 'view_priv_u3', 'name' => 'U3 Private', 'layout' => 'table', 'visibility' => 'private', 'ownerId' => 3, 'groupBy' => '', 'statusField' => '', 'dateField' => '', 'sort' => [], 'filters' => [], 'visibleFields' => ['status'], 'pageSize' => 25],
        ],
        '_wp_mem_db_default_view' => 'view_table',
        '_wp_mem_db_presets' => [
            ['id' => 'preset_open', 'name' => 'Open', 'visibility' => 'shared', 'ownerId' => 1, 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'To do']]],
            ['id' => 'preset_priv_u1', 'name' => 'U1 Private Preset', 'visibility' => 'private', 'ownerId' => 1, 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'Done']]],
            ['id' => 'preset_priv_u3', 'name' => 'U3 Private Preset', 'visibility' => 'private', 'ownerId' => 3, 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'In progress']]],
        ],
        '_wp_mem_db_templates' => [
            ['id' => 'tpl_bug', 'dbId' => 10, 'name' => 'Bug', 'description' => 'Initial bug', 'fields' => ['status' => 'To do'], 'content' => '<p>Steps</p>'],
            ['id' => 'tpl_spec', 'dbId' => 10, 'name' => 'Spec', 'description' => 'Initial spec', 'fields' => ['status' => 'In progress'], 'content' => '<p>Spec</p>'],
        ],
    ],
    11 => [
        '_wp_mem_db_schema' => [
            ['id' => 'status', 'name' => 'Status', 'type' => 'status', 'options' => ['To do', 'Done'], 'default' => 'To do', 'required' => false],
        ],
        '_wp_mem_db_views' => [
            ['id' => 'view_table', 'name' => 'Table', 'layout' => 'table', 'visibility' => 'shared', 'ownerId' => 1, 'groupBy' => '', 'statusField' => '', 'dateField' => '', 'sort' => [], 'filters' => [], 'visibleFields' => ['status'], 'pageSize' => 25],
        ],
        '_wp_mem_db_default_view' => 'view_table',
        '_wp_mem_db_presets' => [],
        '_wp_mem_db_templates' => [],
    ],
];
$GLOBALS['post_meta_cache'] = [];
$GLOBALS['posts_cache'] = [];
$GLOBALS['options_db'] = [];
$GLOBALS['meta_writes'] = 0;
$GLOBALS['on_get_meta'] = null;

function wp_cache_delete($key, $group = '') {
    if ($group === 'post_meta') {
        unset($GLOBALS['post_meta_cache'][(int) $key]);
    } elseif ($group === 'posts') {
        unset($GLOBALS['posts_cache'][(int) $key]);
    }
    return true;
}

function get_post($id) {
    $id = (int) $id;
    if (!array_key_exists($id, $GLOBALS['posts_cache'])) {
        $GLOBALS['posts_cache'][$id] = $GLOBALS['posts_db'][$id] ?? null;
    }
    return $GLOBALS['posts_cache'][$id];
}

function get_post_meta($id, $key = '', $single = false) {
    $id = (int) $id;
    if (!array_key_exists($id, $GLOBALS['post_meta_cache'])) {
        // WordPress primes the entire post_meta cache for $id on first meta read.
        $GLOBALS['post_meta_cache'][$id] = $GLOBALS['meta_db'][$id] ?? [];
    }
    if (is_callable($GLOBALS['on_get_meta'])) {
        ($GLOBALS['on_get_meta'])($id, $key);
    }
    if ($key === '') {
        return $GLOBALS['post_meta_cache'][$id];
    }
    return $GLOBALS['post_meta_cache'][$id][$key] ?? '';
}

function update_post_meta($id, $key, $value) {
    $id = (int) $id;
    $GLOBALS['meta_writes']++;
    $GLOBALS['meta_db'][$id][$key] = $value;
    $GLOBALS['post_meta_cache'][$id][$key] = $value;
    return true;
}

function get_option($name, $default = false) { return $GLOBALS['options_db'][$name] ?? $default; }
function add_option($name, $value, $dep = '', $autoload = false) {
    if (array_key_exists($name, $GLOBALS['options_db'])) return false;
    $GLOBALS['options_db'][$name] = (string) $value;
    return true;
}
function delete_option($name) { unset($GLOBALS['options_db'][$name]); return true; }

class MockWpdb {
    public $options = 'wp_options';
    public $queries = 0;
    public function prepare($sql, ...$args) {
        return ['sql' => $sql, 'args' => $args];
    }
    public function get_var($q) {
        $name = $q['args'][0] ?? '';
        return $GLOBALS['options_db'][$name] ?? null;
    }
    public function query($q) {
        $this->queries++;
        $sql = $q['sql'];
        $args = $q['args'];
        if (str_starts_with($sql, 'INSERT IGNORE')) {
            [$name, $value] = $args;
            if (isset($GLOBALS['options_db'][$name])) return 0;
            $GLOBALS['options_db'][$name] = $value;
            return 1;
        }
        if (str_starts_with($sql, 'UPDATE')) {
            [$newVal, $name, $expected] = $args;
            if (($GLOBALS['options_db'][$name] ?? null) === $expected) {
                $GLOBALS['options_db'][$name] = $newVal;
                return 1;
            }
            return 0;
        }
        if (str_starts_with($sql, 'DELETE')) {
            [$name, $expected] = $args;
            if (($GLOBALS['options_db'][$name] ?? null) === $expected) {
                unset($GLOBALS['options_db'][$name]);
                return 1;
            }
            return 0;
        }
        return 0;
    }
}
$wpdb = new MockWpdb();
$GLOBALS['wpdb'] = $wpdb;

${requireSharing}
require $argv[1];

${scriptBody}
`;

    const out = execFileSync('php', ['-r', harness, databasesPhp, sharingLivePhp], { encoding: 'utf8' });
    return JSON.parse(out);
}

test('#576 concurrent view, preset, and template creates serialize via lock and preserve both objects after cache refresh', () => {
    const res = runPhpHarness(`
        add_filter('wp_mem_databases_lock_retry_delay_us', static fn() => 0);

        // --- Views: prime stale cache, hold lock while Editor A commits View A, release on retry 1 ---
        get_post_meta(10, '_wp_mem_db_views', true);
        $viewLock = 'wp_mem_db_views_lock_10';
        $viewClaim = wp_mem_live_acquire_lock($viewLock, time(), 60);
        add_action('wp_mem_databases_lock_retry', static function ($dbId, $collection, $attempt) use (&$viewClaim, $viewLock) {
            if ($dbId === 10 && $collection === 'views' && $attempt === 1 && $viewClaim) {
                $GLOBALS['meta_db'][10]['_wp_mem_db_views'][] = [
                    'id' => 'view_editor_a',
                    'name' => 'Editor A View',
                    'layout' => 'table',
                    'visibility' => 'shared',
                    'ownerId' => 1,
                    'groupBy' => '',
                    'statusField' => '',
                    'dateField' => '',
                    'sort' => [],
                    'filters' => [],
                    'visibleFields' => ['status', 'notes'],
                    'pageSize' => 25,
                ];
                wp_mem_live_release_lock($viewLock, $viewClaim);
                $viewClaim = false;
            }
        }, 10, 3);

        $GLOBALS['uid'] = 2;
        $viewRes = wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'Editor B View', 'visibility' => 'shared']));
        if ($viewClaim) wp_mem_live_release_lock($viewLock, $viewClaim);

        // --- Presets: prime stale cache, hold lock while Editor A commits Preset A, release on retry 1 ---
        get_post_meta(10, '_wp_mem_db_presets', true);
        $presetLock = 'wp_mem_db_presets_lock_10';
        $presetClaim = wp_mem_live_acquire_lock($presetLock, time(), 60);
        add_action('wp_mem_databases_lock_retry', static function ($dbId, $collection, $attempt) use (&$presetClaim, $presetLock) {
            if ($dbId === 10 && $collection === 'presets' && $attempt === 1 && $presetClaim) {
                $GLOBALS['meta_db'][10]['_wp_mem_db_presets'][] = [
                    'id' => 'preset_editor_a',
                    'name' => 'Editor A Preset',
                    'visibility' => 'shared',
                    'ownerId' => 1,
                    'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'Done']],
                ];
                wp_mem_live_release_lock($presetLock, $presetClaim);
                $presetClaim = false;
            }
        }, 10, 3);

        $presetRes = wp_mem_databases_rest_create_preset(new WP_REST_Request(
            ['id' => 10],
            ['name' => 'Editor B Preset', 'visibility' => 'shared', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'In progress']]]
        ));
        if ($presetClaim) wp_mem_live_release_lock($presetLock, $presetClaim);

        // --- Templates: prime stale cache, hold lock while Editor A commits Template A, release on retry 1 ---
        get_post_meta(10, '_wp_mem_db_templates', true);
        $tplLock = 'wp_mem_db_templates_lock_10';
        $tplClaim = wp_mem_live_acquire_lock($tplLock, time(), 60);
        add_action('wp_mem_databases_lock_retry', static function ($dbId, $collection, $attempt) use (&$tplClaim, $tplLock) {
            if ($dbId === 10 && $collection === 'templates' && $attempt === 1 && $tplClaim) {
                $GLOBALS['meta_db'][10]['_wp_mem_db_templates'][] = [
                    'id' => 'tpl_editor_a',
                    'dbId' => 10,
                    'name' => 'Editor A Template',
                    'description' => '',
                    'fields' => ['status' => 'Done'],
                    'content' => '<p>A</p>',
                ];
                wp_mem_live_release_lock($tplLock, $tplClaim);
                $tplClaim = false;
            }
        }, 10, 3);

        $tplRes = wp_mem_databases_rest_create_template(new WP_REST_Request(
            ['id' => 10],
            ['name' => 'Editor B Template', 'fields' => ['status' => 'In progress'], 'content' => '<p>B</p>']
        ));
        if ($tplClaim) wp_mem_live_release_lock($tplLock, $tplClaim);

        echo json_encode([
            'viewStatus' => $viewRes instanceof WP_REST_Response ? $viewRes->status : $viewRes->code,
            'viewNames' => array_column($GLOBALS['meta_db'][10]['_wp_mem_db_views'], 'name'),
            'presetStatus' => $presetRes instanceof WP_REST_Response ? $presetRes->status : $presetRes->code,
            'presetNames' => array_column($GLOBALS['meta_db'][10]['_wp_mem_db_presets'], 'name'),
            'tplStatus' => $tplRes instanceof WP_REST_Response ? $tplRes->status : $tplRes->code,
            'tplNames' => array_column($GLOBALS['meta_db'][10]['_wp_mem_db_templates'], 'name'),
            'locksLeft' => array_keys($GLOBALS['options_db']),
        ]);
    `);

    assert.equal(res.viewStatus, 201);
    assert.ok(res.viewNames.includes('Editor A View'), 'Concurrent Editor A view must not be dropped');
    assert.ok(res.viewNames.includes('Editor B View'), 'Concurrent Editor B view must be persisted');

    assert.equal(res.presetStatus, 201);
    assert.ok(res.presetNames.includes('Editor A Preset'), 'Concurrent Editor A preset must not be dropped');
    assert.ok(res.presetNames.includes('Editor B Preset'), 'Concurrent Editor B preset must be persisted');

    assert.equal(res.tplStatus, 201);
    assert.ok(res.tplNames.includes('Editor A Template'), 'Concurrent Editor A template must not be dropped');
    assert.ok(res.tplNames.includes('Editor B Template'), 'Concurrent Editor B template must be persisted');

    assert.deepEqual(res.locksLeft, []);
});

test('#576 concurrent updates and deletes preserve sibling changes, reject stale missing targets with 404, and protect last shared view', () => {
    const res = runPhpHarness(`
        add_filter('wp_mem_databases_lock_retry_delay_us', static fn() => 0);
        $GLOBALS['uid'] = 1;

        // 1. Update view_table while Editor A concurrently adds view_sibling.
        get_post_meta(10, '_wp_mem_db_views', true);
        $vLock = 'wp_mem_db_views_lock_10';
        $vClaim = wp_mem_live_acquire_lock($vLock, time(), 60);
        $step = 'update_view';
        add_action('wp_mem_databases_lock_retry', static function ($dbId, $collection, $attempt) use (&$vClaim, &$step, $vLock) {
            if ($attempt !== 1 || !$vClaim) return;
            if ($collection === 'views' && $step === 'update_view') {
                $GLOBALS['meta_db'][10]['_wp_mem_db_views'][] = [
                    'id' => 'view_sibling',
                    'name' => 'Sibling View',
                    'layout' => 'table',
                    'visibility' => 'shared',
                    'ownerId' => 2,
                    'groupBy' => '',
                    'statusField' => '',
                    'dateField' => '',
                    'sort' => [],
                    'filters' => [],
                    'visibleFields' => ['status'],
                    'pageSize' => 25,
                ];
                wp_mem_live_release_lock($vLock, $vClaim);
                $vClaim = false;
            } elseif ($collection === 'views' && $step === 'delete_last_shared') {
                // Remove view_board and view_sibling so only view_table remains as shared view.
                $GLOBALS['meta_db'][10]['_wp_mem_db_views'] = array_values(array_filter(
                    $GLOBALS['meta_db'][10]['_wp_mem_db_views'],
                    static fn($v) => !in_array($v['id'], ['view_board', 'view_sibling'], true)
                ));
                wp_mem_live_release_lock($vLock, $vClaim);
                $vClaim = false;
            } elseif ($collection === 'views' && $step === 'update_deleted') {
                $GLOBALS['meta_db'][10]['_wp_mem_db_views'] = array_values(array_filter(
                    $GLOBALS['meta_db'][10]['_wp_mem_db_views'],
                    static fn($v) => $v['id'] !== 'view_priv_u1'
                ));
                wp_mem_live_release_lock($vLock, $vClaim);
                $vClaim = false;
            }
        }, 10, 3);

        $updViewRes = wp_mem_databases_rest_update_view(new WP_REST_Request(
            ['id' => 10, 'viewId' => 'view_table'],
            ['name' => 'Renamed Table']
        ));
        $viewIdsAfterUpd = array_column($GLOBALS['meta_db'][10]['_wp_mem_db_views'], 'id');
        $tableNameAfterUpd = '';
        foreach ($GLOBALS['meta_db'][10]['_wp_mem_db_views'] as $v) {
            if ($v['id'] === 'view_table') $tableNameAfterUpd = $v['name'];
        }

        // 2. Delete view_table while concurrent delete already removed other shared views -> 422 wp_mem_last_view.
        $step = 'delete_last_shared';
        $vClaim = wp_mem_live_acquire_lock($vLock, time(), 60);
        $delLastRes = wp_mem_databases_rest_delete_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_table']));
        if ($vClaim) wp_mem_live_release_lock($vLock, $vClaim);

        // 3. Update view_priv_u1 while concurrent delete removes it -> 404 wp_mem_view_not_found.
        $step = 'update_deleted';
        $vClaim = wp_mem_live_acquire_lock($vLock, time(), 60);
        $updGoneRes = wp_mem_databases_rest_update_view(new WP_REST_Request(
            ['id' => 10, 'viewId' => 'view_priv_u1'],
            ['name' => 'Resurrect Attempt']
        ));
        if ($vClaim) wp_mem_live_release_lock($vLock, $vClaim);

        // 4. Delete tpl_bug while Editor B concurrently creates tpl_concurrent -> tpl_concurrent preserved.
        get_post_meta(10, '_wp_mem_db_templates', true);
        $tLock = 'wp_mem_db_templates_lock_10';
        $tClaim = wp_mem_live_acquire_lock($tLock, time(), 60);
        add_action('wp_mem_databases_lock_retry', static function ($dbId, $collection, $attempt) use (&$tClaim, $tLock) {
            if ($collection === 'templates' && $attempt === 1 && $tClaim) {
                $GLOBALS['meta_db'][10]['_wp_mem_db_templates'][] = [
                    'id' => 'tpl_concurrent',
                    'dbId' => 10,
                    'name' => 'Concurrent Template',
                    'description' => '',
                    'fields' => ['status' => 'Done'],
                    'content' => '<p>Kept</p>',
                ];
                wp_mem_live_release_lock($tLock, $tClaim);
                $tClaim = false;
            }
        }, 10, 3);

        $delTplRes = wp_mem_databases_rest_delete_template(new WP_REST_Request(['id' => 10, 'templateId' => 'tpl_bug']));
        if ($tClaim) wp_mem_live_release_lock($tLock, $tClaim);

        // 5. Update preset_open while Editor B concurrently deletes preset_open -> 404 wp_mem_preset_not_found.
        get_post_meta(10, '_wp_mem_db_presets', true);
        $pLock = 'wp_mem_db_presets_lock_10';
        $pClaim = wp_mem_live_acquire_lock($pLock, time(), 60);
        add_action('wp_mem_databases_lock_retry', static function ($dbId, $collection, $attempt) use (&$pClaim, $pLock) {
            if ($collection === 'presets' && $attempt === 1 && $pClaim) {
                $GLOBALS['meta_db'][10]['_wp_mem_db_presets'] = array_values(array_filter(
                    $GLOBALS['meta_db'][10]['_wp_mem_db_presets'],
                    static fn($p) => $p['id'] !== 'preset_open'
                ));
                wp_mem_live_release_lock($pLock, $pClaim);
                $pClaim = false;
            }
        }, 10, 3);

        $updGonePreset = wp_mem_databases_rest_update_preset(new WP_REST_Request(
            ['id' => 10, 'presetId' => 'preset_open'],
            ['name' => 'Resurrect Preset']
        ));
        if ($pClaim) wp_mem_live_release_lock($pLock, $pClaim);

        echo json_encode([
            'updViewStatus' => $updViewRes instanceof WP_REST_Response ? $updViewRes->status : $updViewRes->code,
            'viewIdsAfterUpd' => $viewIdsAfterUpd,
            'tableNameAfterUpd' => $tableNameAfterUpd,
            'delLastCode' => $delLastRes instanceof WP_Error ? $delLastRes->code : 'ok',
            'delLastStatus' => $delLastRes instanceof WP_Error ? ($delLastRes->data['status'] ?? 0) : 200,
            'remainingViewIds' => array_column($GLOBALS['meta_db'][10]['_wp_mem_db_views'], 'id'),
            'updGoneViewCode' => $updGoneRes instanceof WP_Error ? $updGoneRes->code : 'ok',
            'updGoneViewStatus' => $updGoneRes instanceof WP_Error ? ($updGoneRes->data['status'] ?? 0) : 200,
            'delTplStatus' => $delTplRes instanceof WP_REST_Response ? $delTplRes->status : $delTplRes->code,
            'tplIdsAfterDel' => array_column($GLOBALS['meta_db'][10]['_wp_mem_db_templates'], 'id'),
            'updGonePresetCode' => $updGonePreset instanceof WP_Error ? $updGonePreset->code : 'ok',
            'updGonePresetStatus' => $updGonePreset instanceof WP_Error ? ($updGonePreset->data['status'] ?? 0) : 200,
            'presetIdsAfterGone' => array_column($GLOBALS['meta_db'][10]['_wp_mem_db_presets'], 'id'),
        ]);
    `);

    assert.equal(res.updViewStatus, 200);
    assert.ok(res.viewIdsAfterUpd.includes('view_sibling'));
    assert.equal(res.tableNameAfterUpd, 'Renamed Table');

    assert.equal(res.delLastCode, 'wp_mem_last_view');
    assert.equal(res.delLastStatus, 422);
    assert.ok(res.remainingViewIds.includes('view_table'));

    assert.equal(res.updGoneViewCode, 'wp_mem_view_not_found');
    assert.equal(res.updGoneViewStatus, 404);
    assert.ok(!res.remainingViewIds.includes('view_priv_u1'));

    assert.equal(res.delTplStatus, 200);
    assert.deepEqual(res.tplIdsAfterDel, ['tpl_spec', 'tpl_concurrent']);

    assert.equal(res.updGonePresetCode, 'wp_mem_preset_not_found');
    assert.equal(res.updGonePresetStatus, 404);
    assert.ok(!res.presetIdsAfterGone.includes('preset_open'));
});

test('#576 sustained lock contention returns 409 without mutating storage and isolates locks per collection and database', () => {
    const res = runPhpHarness(`
        add_filter('wp_mem_databases_lock_max_attempts', static fn() => 2);
        add_filter('wp_mem_databases_lock_retry_delay_us', static fn() => 0);
        $GLOBALS['uid'] = 1;

        $vLock = 'wp_mem_db_views_lock_10';
        $pLock = 'wp_mem_db_presets_lock_10';
        $tLock = 'wp_mem_db_templates_lock_10';

        $vClaim = wp_mem_live_acquire_lock($vLock, time(), 60);
        $pClaim = wp_mem_live_acquire_lock($pLock, time(), 60);
        $tClaim = wp_mem_live_acquire_lock($tLock, time(), 60);

        $beforeWrites = $GLOBALS['meta_writes'];
        $fmt = static fn($r) => $r instanceof WP_Error
            ? ['code' => $r->code, 'status' => $r->data['status'] ?? 0]
            : ['status' => $r->status];

        $busy = [
            'createView' => $fmt(wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'Blocked View']))),
            'updateView' => $fmt(wp_mem_databases_rest_update_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_table'], ['name' => 'Blocked']))),
            'deleteView' => $fmt(wp_mem_databases_rest_delete_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_board']))),
            'createPreset' => $fmt(wp_mem_databases_rest_create_preset(new WP_REST_Request(['id' => 10], ['name' => 'Blocked Preset', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'Done']]]))),
            'updatePreset' => $fmt(wp_mem_databases_rest_update_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_open'], ['name' => 'Blocked']))),
            'deletePreset' => $fmt(wp_mem_databases_rest_delete_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_open']))),
            'createTpl' => $fmt(wp_mem_databases_rest_create_template(new WP_REST_Request(['id' => 10], ['name' => 'Blocked Tpl']))),
            'updateTpl' => $fmt(wp_mem_databases_rest_update_template(new WP_REST_Request(['id' => 10, 'templateId' => 'tpl_bug'], ['name' => 'Blocked']))),
            'deleteTpl' => $fmt(wp_mem_databases_rest_delete_template(new WP_REST_Request(['id' => 10, 'templateId' => 'tpl_bug']))),
        ];
        $writesWhileLocked = $GLOBALS['meta_writes'] - $beforeWrites;

        // Locks are isolated per database and per collection: DB 11 views still succeed while DB 10 views are locked.
        $otherDbView = $fmt(wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 11], ['name' => 'Other DB View'])));

        // Releasing presets lock allows preset creation on DB 10 even while views and templates locks remain held.
        wp_mem_live_release_lock($pLock, $pClaim);
        $presetWhileViewsLocked = $fmt(wp_mem_databases_rest_create_preset(new WP_REST_Request(
            ['id' => 10],
            ['name' => 'Independent Preset', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'Done']]]
        )));

        $ownersIntact = wp_mem_live_owns_lock($vLock, $vClaim) && wp_mem_live_owns_lock($tLock, $tClaim);
        wp_mem_live_release_lock($vLock, $vClaim);
        wp_mem_live_release_lock($tLock, $tClaim);

        echo json_encode([
            'busy' => $busy,
            'writesWhileLocked' => $writesWhileLocked,
            'otherDbView' => $otherDbView,
            'presetWhileViewsLocked' => $presetWhileViewsLocked,
            'ownersIntact' => $ownersIntact,
        ]);
    `);

    for (const op of ['createView', 'updateView', 'deleteView']) {
        assert.deepEqual(res.busy[op], { code: 'wp_mem_view_busy', status: 409 }, op);
    }
    for (const op of ['createPreset', 'updatePreset', 'deletePreset']) {
        assert.deepEqual(res.busy[op], { code: 'wp_mem_preset_busy', status: 409 }, op);
    }
    for (const op of ['createTpl', 'updateTpl', 'deleteTpl']) {
        assert.deepEqual(res.busy[op], { code: 'wp_mem_template_busy', status: 409 }, op);
    }
    assert.equal(res.writesWhileLocked, 0);
    assert.deepEqual(res.otherDbView, { status: 201 });
    assert.deepEqual(res.presetWhileViewsLocked, { status: 201 });
    assert.equal(res.ownersIntact, true);
});

test('#576 expired lock recovers cleanly, lost lease before commit aborts with 409 without writing, and colliding IDs are regenerated', () => {
    const res = runPhpHarness(`
        add_filter('wp_mem_databases_lock_retry_delay_us', static fn() => 0);
        $GLOBALS['uid'] = 1;

        // 1. Expired lock is CAS-replaced and write succeeds; colliding generated ID is avoided.
        $vLock = 'wp_mem_db_views_lock_10';
        $GLOBALS['options_db'][$vLock] = (time() - 120) . ':expiredtoken';
        $GLOBALS['next_passwords'] = ['table', 'fresh999']; // 'view_table' already exists!
        $recovered = wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'Recovered View']));

        // 2. Simulate lease stolen during critical section before commit -> renew fails -> 409, zero meta writes, thief keeps lock.
        $thiefToken = time() . ':thief0001';
        $stolen = false;
        $GLOBALS['on_get_meta'] = static function ($id, $key) use (&$stolen, $vLock, $thiefToken) {
            if (!$stolen && $id === 10 && $key === '_wp_mem_db_views' && isset($GLOBALS['options_db'][$vLock])) {
                $GLOBALS['options_db'][$vLock] = $thiefToken;
                $stolen = true;
            }
        };
        $writesBeforeSteal = $GLOBALS['meta_writes'];
        $aborted = wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'Should Abort']));
        $writesAfterSteal = $GLOBALS['meta_writes'];
        $thiefStillOwns = ($GLOBALS['options_db'][$vLock] ?? '') === $thiefToken;

        echo json_encode([
            'recoveredStatus' => $recovered instanceof WP_REST_Response ? $recovered->status : $recovered->code,
            'recoveredId' => $recovered instanceof WP_REST_Response ? ($recovered->data['view']['id'] ?? '') : '',
            'abortedCode' => $aborted instanceof WP_Error ? $aborted->code : 'ok',
            'abortedStatus' => $aborted instanceof WP_Error ? ($aborted->data['status'] ?? 0) : 200,
            'writesDuringSteal' => $writesAfterSteal - $writesBeforeSteal,
            'thiefStillOwns' => $thiefStillOwns,
            'abortedViewPresent' => in_array('Should Abort', array_column($GLOBALS['meta_db'][10]['_wp_mem_db_views'], 'name'), true),
        ]);
    `);

    assert.equal(res.recoveredStatus, 201);
    assert.equal(res.recoveredId, 'view_fresh999');
    assert.equal(res.abortedCode, 'wp_mem_view_busy');
    assert.equal(res.abortedStatus, 409);
    assert.equal(res.writesDuringSteal, 0);
    assert.equal(res.thiefStillOwns, true);
    assert.equal(res.abortedViewPresent, false);
});

test('#576 permission boundaries return 403 or 404 before lock contention while authorized private writers still serialize', () => {
    const res = runPhpHarness(`
        add_filter('wp_mem_databases_lock_max_attempts', static fn() => 1);
        add_filter('wp_mem_databases_lock_retry_delay_us', static fn() => 0);

        $vClaim = wp_mem_live_acquire_lock('wp_mem_db_views_lock_10', time(), 60);
        $pClaim = wp_mem_live_acquire_lock('wp_mem_db_presets_lock_10', time(), 60);
        $tClaim = wp_mem_live_acquire_lock('wp_mem_db_templates_lock_10', time(), 60);
        $fmt = static fn($r) => $r instanceof WP_Error
            ? ['code' => $r->code, 'status' => $r->data['status'] ?? 0]
            : ['status' => $r->status];

        // User 4 has no read access on DB 10 -> 403 before lock.
        $GLOBALS['uid'] = 4;
        $queriesBefore = $GLOBALS['wpdb']->queries;
        $u4View = $fmt(wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'No Read', 'visibility' => 'private'])));
        $u4Preset = $fmt(wp_mem_databases_rest_create_preset(new WP_REST_Request(['id' => 10], ['name' => 'No Read', 'visibility' => 'private', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'To do']]])));
        $u4Tpl = $fmt(wp_mem_databases_rest_create_template(new WP_REST_Request(['id' => 10], ['name' => 'No Read'])));

        // User 3 (reader) cannot mutate shared views/presets, other users' private items, or any templates -> 403 before lock.
        $GLOBALS['uid'] = 3;
        $u3SharedViewCreate = $fmt(wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'Shared', 'visibility' => 'shared'])));
        $u3SharedViewUpdate = $fmt(wp_mem_databases_rest_update_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_table'], ['name' => 'Hack'])));
        $u3SharedViewDelete = $fmt(wp_mem_databases_rest_delete_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_board'])));
        $u3OtherPrivView = $fmt(wp_mem_databases_rest_update_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_priv_u1'], ['name' => 'Steal'])));
        $u3PromotePrivView = $fmt(wp_mem_databases_rest_update_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_priv_u3'], ['visibility' => 'shared'])));
        $u3SharedPresetCreate = $fmt(wp_mem_databases_rest_create_preset(new WP_REST_Request(['id' => 10], ['name' => 'Shared', 'visibility' => 'shared', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'To do']]])));
        $u3SharedPresetUpdate = $fmt(wp_mem_databases_rest_update_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_open'], ['name' => 'Hack'])));
        $u3SharedPresetDelete = $fmt(wp_mem_databases_rest_delete_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_open'])));
        $u3OtherPrivPreset = $fmt(wp_mem_databases_rest_delete_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_priv_u1'])));
        $u3PromotePrivPreset = $fmt(wp_mem_databases_rest_update_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_priv_u3'], ['visibility' => 'shared'])));
        $u3CreateTpl = $fmt(wp_mem_databases_rest_create_template(new WP_REST_Request(['id' => 10], ['name' => 'Hack Tpl'])));
        $u3UpdateTpl = $fmt(wp_mem_databases_rest_update_template(new WP_REST_Request(['id' => 10, 'templateId' => 'tpl_bug'], ['name' => 'Hack Tpl'])));
        $u3DeleteTpl = $fmt(wp_mem_databases_rest_delete_template(new WP_REST_Request(['id' => 10, 'templateId' => 'tpl_bug'])));

        // Editor 2 cannot demote Editor 1's shared view/preset to private or touch Editor 1's private items -> 403 before lock.
        $GLOBALS['uid'] = 2;
        $u2DemoteView = $fmt(wp_mem_databases_rest_update_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_table'], ['visibility' => 'private'])));
        $u2DemotePreset = $fmt(wp_mem_databases_rest_update_preset(new WP_REST_Request(['id' => 10, 'presetId' => 'preset_open'], ['visibility' => 'private'])));
        $u2OtherPrivView = $fmt(wp_mem_databases_rest_delete_view(new WP_REST_Request(['id' => 10, 'viewId' => 'view_priv_u1'])));

        // Trashed DB 12 returns 404 before lock.
        $GLOBALS['uid'] = 1;
        $trashedView = $fmt(wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 12], ['name' => 'Trashed'])));
        $queriesAfterDenied = $GLOBALS['wpdb']->queries;

        // Authorized reader creating own private view while lock is held hits 409 lock contention.
        $GLOBALS['uid'] = 3;
        $u3OwnPrivBusy = $fmt(wp_mem_databases_rest_create_view(new WP_REST_Request(['id' => 10], ['name' => 'My Priv', 'visibility' => 'private'])));

        wp_mem_live_release_lock('wp_mem_db_views_lock_10', $vClaim);
        wp_mem_live_release_lock('wp_mem_db_presets_lock_10', $pClaim);
        wp_mem_live_release_lock('wp_mem_db_templates_lock_10', $tClaim);

        echo json_encode([
            'denied' => [
                $u4View, $u4Preset, $u4Tpl,
                $u3SharedViewCreate, $u3SharedViewUpdate, $u3SharedViewDelete, $u3OtherPrivView, $u3PromotePrivView,
                $u3SharedPresetCreate, $u3SharedPresetUpdate, $u3SharedPresetDelete, $u3OtherPrivPreset, $u3PromotePrivPreset,
                $u3CreateTpl, $u3UpdateTpl, $u3DeleteTpl,
                $u2DemoteView, $u2DemotePreset, $u2OtherPrivView,
            ],
            'trashedView' => $trashedView,
            'lockQueriesDuringDenied' => $queriesAfterDenied - $queriesBefore,
            'u3OwnPrivBusy' => $u3OwnPrivBusy,
        ]);
    `);

    for (const entry of res.denied) {
        assert.equal(entry.status, 403, `Expected 403, got ${JSON.stringify(entry)}`);
    }
    assert.equal(res.trashedView.status, 404);
    assert.equal(res.lockQueriesDuringDenied, 0, 'Unauthorized requests must not touch collection locks');
    assert.deepEqual(res.u3OwnPrivBusy, { code: 'wp_mem_view_busy', status: 409 });
});

test('#576 standalone fallback lock works cleanly when sharing-live.php is not loaded', () => {
    const res = runPhpHarness(`
        add_filter('wp_mem_databases_lock_max_attempts', static fn() => 1);
        add_filter('wp_mem_databases_lock_retry_delay_us', static fn() => 0);
        $GLOBALS['uid'] = 1;

        $lock = wp_mem_databases_collection_lock_name(10, 'templates');
        $held = wp_mem_databases_acquire_lock($lock, time(), 60);
        $blocked = wp_mem_databases_rest_create_template(new WP_REST_Request(['id' => 10], ['name' => 'Blocked']));
        wp_mem_databases_release_lock($lock, $held);
        $created = wp_mem_databases_rest_create_template(new WP_REST_Request(['id' => 10], ['name' => 'Created']));

        echo json_encode([
            'liveLoaded' => function_exists('wp_mem_live_acquire_lock'),
            'blockedCode' => $blocked instanceof WP_Error ? $blocked->code : 'ok',
            'blockedStatus' => $blocked instanceof WP_Error ? ($blocked->data['status'] ?? 0) : 200,
            'createdStatus' => $created instanceof WP_REST_Response ? $created->status : $created->code,
            'locksLeft' => array_keys($GLOBALS['options_db']),
        ]);
    `, { includeSharingLive: false });

    assert.equal(res.liveLoaded, false);
    assert.equal(res.blockedCode, 'wp_mem_template_busy');
    assert.equal(res.blockedStatus, 409);
    assert.equal(res.createdStatus, 201);
    assert.deepEqual(res.locksLeft, []);
});
