import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));
const recordIndexPhp = fileURLToPath(new URL('../includes/record-index.php', import.meta.url));

test('#568 PHP REST version token parser requires positive integers and rejects omitted or malformed values', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function __( $text ) { return $text; }
                class WP_Error {
                    public $code; public $message; public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                require $argv[1];
                $check = function($params, $key) {
                    $r = wp_mem_databases_require_version_token($params, $key, $key . '_required', 'missing', 'invalid_' . $key, 'invalid');
                    return is_wp_error($r) ? ['err' => $r->code, 'status' => $r->data['status'] ?? 0] : ['ok' => $r];
                };
                echo json_encode([
                    'intValid' => $check(['schemaVersion' => 5], 'schemaVersion'),
                    'strValid' => $check(['revision' => '12'], 'revision'),
                    'omitted' => $check(['fields' => []], 'schemaVersion'),
                    'nullVal' => $check(['revision' => null], 'revision'),
                    'emptyStr' => $check(['revision' => ''], 'revision'),
                    'zero' => $check(['schemaVersion' => 0], 'schemaVersion'),
                    'negative' => $check(['revision' => -3], 'revision'),
                    'floatVal' => $check(['schemaVersion' => 2.5], 'schemaVersion'),
                    'boolTrue' => $check(['revision' => true], 'revision'),
                    'alpha' => $check(['revision' => 'abc'], 'revision'),
                    'padded' => $check(['schemaVersion' => ' 3 '], 'schemaVersion'),
                    'leadingZero' => $check(['revision' => '01'], 'revision'),
                    'arrayVal' => $check(['schemaVersion' => [1]], 'schemaVersion'),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        intValid: { ok: 5 },
        strValid: { ok: 12 },
        omitted: { err: 'schemaVersion_required', status: 422 },
        nullVal: { err: 'revision_required', status: 422 },
        emptyStr: { err: 'revision_required', status: 422 },
        zero: { err: 'invalid_schemaVersion', status: 422 },
        negative: { err: 'invalid_revision', status: 422 },
        floatVal: { err: 'invalid_schemaVersion', status: 422 },
        boolTrue: { err: 'invalid_revision', status: 422 },
        alpha: { err: 'invalid_revision', status: 422 },
        padded: { err: 'invalid_schemaVersion', status: 422 },
        leadingZero: { err: 'invalid_revision', status: 422 },
        arrayVal: { err: 'invalid_schemaVersion', status: 422 },
    });
});

test('#571 and #572 PHP schema CAS allows a single winner, avoids double bumps, and rolls back multi-target reciprocal conflicts', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function __( $text ) { return $text; }
                function sanitize_key( $s ) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $s)); }
                function sanitize_text_field( $s ) { return trim((string) $s); }
                function is_user_logged_in() { return true; }
                function current_user_can( $cap, $id = 0 ) {
                    if ($cap === 'read' || $cap === 'read_post') return true;
                    return !in_array((int) $id, $GLOBALS['denied_edit_ids'] ?? [], true);
                }
                class WP_Post {
                    public $ID; public $post_type = 'wp_mem_db'; public $post_status = 'publish'; public $post_password = '';
                    public function __construct($id) { $this->ID = $id; }
                }
                class WP_Error {
                    public $code; public $message; public $data;
                    public function __construct($c, $m, $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
                    public function get_error_code() { return $this->code; }
                    public function get_error_data() { return $this->data; }
                }
                function is_wp_error($v) { return $v instanceof WP_Error; }
                $GLOBALS['posts'] = [10 => new WP_Post(10), 20 => new WP_Post(20), 30 => new WP_Post(30), 40 => new WP_Post(40)];
                $GLOBALS['denied_edit_ids'] = [40];
                function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
                $GLOBALS['meta'] = [
                    10 => ['_wp_mem_db_schema' => [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 5],
                    20 => ['_wp_mem_db_schema' => [['id' => 'status', 'name' => 'Status', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 1],
                    30 => ['_wp_mem_db_schema' => [['id' => 'summary', 'name' => 'Summary', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 1],
                    40 => ['_wp_mem_db_schema' => [['id' => 'locked', 'name' => 'Locked', 'type' => 'text', 'options' => [], 'default' => '']], '_wp_mem_db_schema_version' => 1],
                    50 => ['_wp_mem_db_schema' => [['id' => 'legacy', 'name' => 'Legacy', 'type' => 'text', 'options' => [], 'default' => '']]],
                ];
                $GLOBALS['lock_store'] = [];
                $GLOBALS['lock_order'] = [];
                $GLOBALS['rebuilds'] = [];
                $GLOBALS['wpdb'] = new class {
                    public $posts = 'wp_posts';
                    public $postmeta = 'wp_postmeta';
                    public $last_error = '';
                    public function prepare($sql, ...$args) { return $sql; }
                    public function get_col($sql) { return []; }
                };
                function get_option($k, $d = false) { return $k === 'wp_mem_index_version' ? 1 : $d; }
                function wp_next_scheduled() { return true; }
                function wp_schedule_single_event() {}
                function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][(int) $id][$key] ?? ''; }
                function update_post_meta($id, $key, $val) {
                    $id = (int) $id;
                    $prev = $GLOBALS['meta'][$id][$key] ?? null;
                    if ($prev === $val) return false;
                    $GLOBALS['meta'][$id][$key] = $val;
                    if ($key === '_wp_mem_db_schema') {
                        wp_mem_index_on_meta(1, $id, $key);
                    }
                    if ($key === '_wp_mem_index_cursor') {
                        $GLOBALS['rebuilds'][] = $id;
                    }
                    return true;
                }
                function delete_post_meta($id, $key) { unset($GLOBALS['meta'][(int) $id][$key]); return true; }
                function current_filter() { return 'updated_post_meta'; }
                require $argv[2];
                require $argv[1];

                // Fail closed when neither $wpdb nor test backend is installed.
                $failClosedLock = wp_mem_databases_lock_schemas([10]);
                $failClosedCas  = wp_mem_schema_version_cas(10, 5);

                // Install canonical lock and postmeta CAS test backends.
                wp_mem_lock_set_test_backend([
                    'read' => static function($key) {
                        return $GLOBALS['lock_store'][$key] ?? '';
                    },
                    'insert' => static function($key, $value) {
                        if (array_key_exists($key, $GLOBALS['lock_store'])) {
                            return 0;
                        }
                        $GLOBALS['lock_store'][$key] = $value;
                        $GLOBALS['lock_order'][] = $key;
                        return 1;
                    },
                    'cas' => static function($key, $expected, $next) {
                        if (($GLOBALS['lock_store'][$key] ?? null) !== $expected) {
                            return false;
                        }
                        $GLOBALS['lock_store'][$key] = $next;
                        return true;
                    },
                    'delete' => static function($key, $expected) {
                        if (($GLOBALS['lock_store'][$key] ?? null) !== $expected) {
                            return false;
                        }
                        unset($GLOBALS['lock_store'][$key]);
                        return true;
                    },
                ]);
                wp_mem_meta_cas_set_test_backend([
                    'read' => static function($post_id, $meta_key) {
                        if (!array_key_exists($meta_key, $GLOBALS['meta'][$post_id] ?? [])) {
                            return [];
                        }
                        return [['meta_id' => ($post_id * 100) + 1, 'meta_value' => (string) $GLOBALS['meta'][$post_id][$meta_key]]];
                    },
                    'insert' => static function($post_id, $meta_key, $value) {
                        $GLOBALS['meta'][$post_id][$meta_key] = $value;
                        return ($post_id * 100) + 1;
                    },
                    'cas' => static function($post_id, $meta_key, $expected, $next) {
                        if (!array_key_exists($meta_key, $GLOBALS['meta'][$post_id] ?? [])) {
                            return false;
                        }
                        if ((string) $GLOBALS['meta'][$post_id][$meta_key] !== (string) $expected) {
                            return false;
                        }
                        $GLOBALS['meta'][$post_id][$meta_key] = $next;
                        return true;
                    },
                    'delete' => static function($post_id, $meta_key, $meta_id) {
                        unset($GLOBALS['meta'][$post_id][$meta_key]);
                        return true;
                    },
                ]);

                // Canonical multi-DB schema locks acquire in ascending numeric ID order and reject contention.
                $heldLocks = wp_mem_databases_lock_schemas([30, 10, 20, 10]);
                $acquiredOrder = $GLOBALS['lock_order'];
                $contendedLock = wp_mem_databases_lock_schemas([20]);
                $ownsHeld = is_array($heldLocks) && wp_mem_databases_owns_schema_locks($heldLocks);
                wp_mem_databases_unlock_schemas(is_array($heldLocks) ? $heldLocks : []);
                $reacquiredAfterUnlock = wp_mem_databases_lock_schemas([20]);
                $reacquiredOk = is_array($reacquiredAfterUnlock) && isset($reacquiredAfterUnlock[20]);
                wp_mem_databases_unlock_schemas(is_array($reacquiredAfterUnlock) ? $reacquiredAfterUnlock : []);

                // Legacy DB without _wp_mem_db_schema_version initializes atomically from implicit version 1 -> 2.
                $legacyFirst  = wp_mem_schema_version_cas(50, 1);
                $legacySecond = wp_mem_schema_version_cas(50, 1);

                // #571: Two commits with the same expected schemaVersion=5 -> strictly one succeeds (5->6), no double bump, index rebuilt.
                $schemaA = [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''], ['id' => 'alpha', 'name' => 'Alpha', 'type' => 'text', 'options' => [], 'default' => '']];
                $schemaB = [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''], ['id' => 'beta', 'name' => 'Beta', 'type' => 'text', 'options' => [], 'default' => '']];
                $first  = wp_mem_schema_commit(10, 5, $schemaA);
                $second = wp_mem_schema_commit(10, 5, $schemaB);

                // #572: Plan reciprocal relations to DB 20 and DB 30, then advance DB 30 concurrently before commit.
                $plan = wp_mem_databases_plan_reciprocal_schema([
                    ['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''],
                    ['id' => 'rel20', 'name' => 'Rel20', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 20, 'reciprocalName' => 'Back 20'],
                    ['id' => 'rel30', 'name' => 'Rel30', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 30, 'reciprocalName' => 'Back 30'],
                ], 10);
                // Concurrent Editor A updates DB 30 (version 1 -> 2, adds concurrent_field).
                $db30Concurrent = [
                    ['id' => 'summary', 'name' => 'Summary', 'type' => 'text', 'options' => [], 'default' => ''],
                    ['id' => 'concurrent_field', 'name' => 'Concurrent', 'type' => 'text', 'options' => [], 'default' => ''],
                ];
                wp_mem_schema_commit(30, 1, $db30Concurrent);
                $commitConflict = wp_mem_databases_commit_reciprocal_schema($plan['target_updates'], 10);

                // Unauthorized reciprocal target (DB 40) is rejected with 403 before acquiring any locks.
                $unauthLock = wp_mem_databases_collect_reciprocal_lock_ids([
                    ['id' => 'rel40', 'name' => 'Rel40', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 40, 'reciprocalName' => 'Denied'],
                ], 10);
                $sortedLocks = wp_mem_databases_collect_reciprocal_lock_ids([
                    ['id' => 'rel30', 'name' => 'Rel30', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 30, 'reciprocalName' => 'B30'],
                    ['id' => 'rel20', 'name' => 'Rel20', 'type' => 'relation', 'options' => [], 'default' => [], 'targetDb' => 20, 'reciprocalName' => 'B20'],
                ], 10);

                // Target lock guard rejects any writable target missing from the acquired lock map.
                $missingTargetLock = wp_mem_databases_target_updates_locked($plan['target_updates'], [10 => ['key' => 'l10', 'token' => 't10'], 20 => ['key' => 'l20', 'token' => 't20']]);
                $allTargetsLocked  = wp_mem_databases_target_updates_locked($plan['target_updates'], [20 => ['key' => 'l20', 'token' => 't20'], 30 => ['key' => 'l30', 'token' => 't30']]);

                // Rollback must never overwrite a newer concurrent schema commit.
                $laterCommit = wp_mem_schema_commit(10, 6, [['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => [], 'default' => ''], ['id' => 'newer', 'name' => 'Newer', 'type' => 'text', 'options' => [], 'default' => '']]);
                $staleRollbackApplied = wp_mem_schema_rollback_entry($first);

                echo json_encode([
                    'failClosedLock' => $failClosedLock,
                    'failClosedCas' => $failClosedCas,
                    'acquiredOrder' => $acquiredOrder,
                    'contendedLock' => $contendedLock,
                    'ownsHeld' => $ownsHeld,
                    'reacquiredOk' => $reacquiredOk,
                    'legacyFirst' => $legacyFirst,
                    'legacySecond' => $legacySecond,
                    'firstOk' => !is_wp_error($first) && $first['next_version'] === 6,
                    'secondCode' => is_wp_error($second) ? $second->get_error_code() : null,
                    'secondStatus' => is_wp_error($second) ? ($second->get_error_data()['status'] ?? 0) : 0,
                    'db10Version' => wp_mem_schema_version(10),
                    'db10Fields' => array_column(wp_mem_databases_get_schema(10), 'id'),
                    'rebuiltDb10' => in_array(10, $GLOBALS['rebuilds'], true),
                    'commitConflictCode' => is_wp_error($commitConflict) ? $commitConflict->get_error_code() : null,
                    'commitConflictStatus' => is_wp_error($commitConflict) ? ($commitConflict->get_error_data()['status'] ?? 0) : 0,
                    'db20RolledBackVersion' => wp_mem_schema_version(20),
                    'db20RolledBackFields' => array_column(wp_mem_databases_get_schema(20), 'id'),
                    'db30PreservedVersion' => wp_mem_schema_version(30),
                    'db30PreservedFields' => array_column(wp_mem_databases_get_schema(30), 'id'),
                    'unauthLockCode' => is_wp_error($unauthLock) ? $unauthLock->get_error_code() : null,
                    'unauthLockStatus' => is_wp_error($unauthLock) ? ($unauthLock->get_error_data()['status'] ?? 0) : 0,
                    'sortedLocks' => $sortedLocks,
                    'missingTargetLock' => $missingTargetLock,
                    'allTargetsLocked' => $allTargetsLocked,
                    'laterCommitOk' => !is_wp_error($laterCommit) && $laterCommit['next_version'] === 7,
                    'staleRollbackApplied' => $staleRollbackApplied,
                ]);
            `,
            databasesPhp,
            recordIndexPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        failClosedLock: false,
        failClosedCas: false,
        acquiredOrder: [
            'wp_mem_db_schema_lock_10',
            'wp_mem_db_schema_lock_20',
            'wp_mem_db_schema_lock_30',
        ],
        contendedLock: false,
        ownsHeld: true,
        reacquiredOk: true,
        legacyFirst: 2,
        legacySecond: false,
        firstOk: true,
        secondCode: 'stale_schema',
        secondStatus: 409,
        db10Version: 7,
        db10Fields: ['notes', 'newer'],
        rebuiltDb10: true,
        commitConflictCode: 'stale_schema',
        commitConflictStatus: 409,
        db20RolledBackVersion: 1,
        db20RolledBackFields: ['status'],
        db30PreservedVersion: 2,
        db30PreservedFields: ['summary', 'concurrent_field'],
        unauthLockCode: 'wp_mem_reciprocal_forbidden',
        unauthLockStatus: 403,
        sortedLocks: [20, 30],
        missingTargetLock: false,
        allTargetsLocked: true,
        laterCommitOk: true,
        staleRollbackApplied: false,
    });
});
