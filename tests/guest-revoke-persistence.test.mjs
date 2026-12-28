import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const sharingFile = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));
const guestsFile = fileURLToPath(new URL('../includes/guests.php', import.meta.url));
const locksFile = fileURLToPath(new URL('../includes/locks.php', import.meta.url));
const metaCasFile = fileURLToPath(new URL('../includes/meta-cas.php', import.meta.url));

function runPhp(code, payload = {}) {
    const harness = `
        define('ABSPATH', dirname($argv[1]) . '/');
        define('WP_MEM_DOCUMENT_TYPES', ['page', 'post', 'wp_mem_record']);
        $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $GLOBALS['__meta'] = $input['meta'] ?? [];
        $GLOBALS['__options'] = $input['options'] ?? [];
        $GLOBALS['__user_options'] = $input['userOptions'] ?? [];
        $GLOBALS['__fail_keys'] = $input['failKeys'] ?? [];
        $GLOBALS['__can_manage'] = $input['canManage'] ?? true;
        $GLOBALS['__actions'] = [];
        $GLOBALS['__presence_removed'] = [];
        $GLOBALS['__cache_deletes'] = [];
        $GLOBALS['__update_hook'] = null;
        $GLOBALS['__option_read_hook'] = null;
        $GLOBALS['__user_option_read_hook'] = null;
        $GLOBALS['__fail_options'] = $input['failOptions'] ?? [];
        $GLOBALS['__fail_user_options'] = $input['failUserOptions'] ?? [];
        $GLOBALS['__postmeta_rows'] = [];

        function absint($v) { return abs((int) $v); }
        function add_action(...$a) {}
        function add_filter(...$a) {}
        function do_action($tag, ...$args) { $GLOBALS['__actions'][] = [$tag, $args]; }
        function wp_cache_delete($key, $group = '') { $GLOBALS['__cache_deletes'][] = [$key, $group]; return true; }
        function maybe_serialize($data) { return is_array($data) || is_object($data) ? serialize($data) : $data; }
        function maybe_unserialize($data) {
            if (!is_string($data) || $data === '') { return $data; }
            $un = @unserialize($data);
            return ($un !== false || $data === 'b:0;') ? $un : $data;
        }
        function get_post_meta($id, $key, $single = false) {
            $id = (int) $id;
            if (!empty($GLOBALS['__use_wpdb_postmeta'])) {
                $matches = [];
                foreach ($GLOBALS['__postmeta_rows'] as $row) {
                    if ((int) $row['post_id'] === $id && $row['meta_key'] === $key) {
                        $matches[] = maybe_unserialize($row['meta_value']);
                    }
                }
                if (empty($matches)) {
                    return $single ? '' : [];
                }
                return $single ? $matches[0] : $matches;
            }
            if (!array_key_exists($key, $GLOBALS['__meta'][$id] ?? [])) {
                return $single ? '' : [];
            }
            $val = $GLOBALS['__meta'][$id][$key];
            return $single ? $val : [$val];
        }
        function add_post_meta($id, $key, $value, $unique = false) {
            $id = (int) $id;
            if (!empty($GLOBALS['__fail_keys'][$key])) {
                return false;
            }
            if ($unique && array_key_exists($key, $GLOBALS['__meta'][$id] ?? [])) {
                return false;
            }
            $GLOBALS['__meta'][$id][$key] = $value;
            return 1;
        }
        function update_post_meta($id, $key, $value, $prev_value = '') {
            $id = (int) $id;
            if (is_callable($GLOBALS['__update_hook'])) {
                ($GLOBALS['__update_hook'])($id, $key, $value, $prev_value);
            }
            if (!empty($GLOBALS['__fail_keys'][$key])) {
                return false;
            }
            $exists = array_key_exists($key, $GLOBALS['__meta'][$id] ?? []);
            if (!$exists) {
                $GLOBALS['__meta'][$id][$key] = $value;
                return 1;
            }
            if (!empty($prev_value) && $GLOBALS['__meta'][$id][$key] !== $prev_value) {
                return false;
            }
            if (empty($prev_value) && $GLOBALS['__meta'][$id][$key] === $value) {
                return false;
            }
            $GLOBALS['__meta'][$id][$key] = $value;
            return true;
        }
        function get_option($key, $default = false) {
            if (is_callable($GLOBALS['__option_read_hook'])) {
                ($GLOBALS['__option_read_hook'])($key);
            }
            return array_key_exists($key, $GLOBALS['__options']) ? $GLOBALS['__options'][$key] : $default;
        }
        function update_option($key, $value, $autoload = null) {
            if (!empty($GLOBALS['__fail_options'][$key])) {
                return false;
            }
            $GLOBALS['__options'][$key] = $value;
            return true;
        }
        function get_user_option($key, $user_id) {
            if (is_callable($GLOBALS['__user_option_read_hook'])) {
                ($GLOBALS['__user_option_read_hook'])((int) $user_id, $key);
            }
            return $GLOBALS['__user_options'][(int) $user_id][$key] ?? [];
        }
        function update_user_option($user_id, $key, $value) {
            if (!empty($GLOBALS['__fail_user_options'][$key])) {
                return false;
            }
            $GLOBALS['__user_options'][(int) $user_id][$key] = $value;
            return true;
        }
        function get_transient($key) { return false; }
        function set_transient($key, $value, $exp = 0) { return true; }
        function delete_transient($key) { return true; }
        function get_current_user_id() { return 1; }
        class WP_Post {
            public $ID = 10;
            public $post_type = 'page';
            public $post_status = 'private';
            public $post_author = 1;
            public $comment_status = 'open';
            public $post_password = '';
        }
        function get_post($id) { $p = new WP_Post(); $p->ID = (int) $id; return $p; }
        function user_can($u, $cap, ...$args) { return $GLOBALS['__can_manage'] && (int) $u === 1; }
        function wp_mem_resharing_can_manage_policy($post, $user_id) { return $GLOBALS['__can_manage'] && (int) $user_id === 1; }
        function __($text) { return $text; }
        class WP_Error {
            public $code;
            public $message;
            public $data;
            public function __construct($code, $message = '', $data = '') {
                $this->code = $code;
                $this->message = $message;
                $this->data = $data;
            }
            public function get_error_code() { return $this->code; }
            public function get_error_message() { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
        function is_wp_error($thing) { return $thing instanceof WP_Error; }

        class WP_Mem_Sharing_Test_Wpdb {
            public $options = 'wp_options';
            public $postmeta = 'wp_postmeta';
            public $insert_id = 0;
            public $last_error = '';
            public $onInsertPostmeta = null;
            public function prepare($sql, ...$args) { return ['sql' => $sql, 'args' => $args]; }
            public function get_var($q) {
                $name = $q['args'][0];
                return $GLOBALS['__options'][$name] ?? null;
            }
            public function get_results($q) {
                [$post_id, $meta_key] = $q['args'];
                $rows = [];
                foreach ($GLOBALS['__postmeta_rows'] as $row) {
                    if ((int) $row['post_id'] === (int) $post_id && $row['meta_key'] === $meta_key) {
                        $rows[] = (object) ['meta_id' => (int) $row['meta_id'], 'meta_value' => $row['meta_value']];
                    }
                }
                return $rows;
            }
            public function query($q) {
                $sql = $q['sql'];
                $args = $q['args'];
                if (str_contains($sql, 'INSERT IGNORE INTO')) {
                    [$name, $value] = $args;
                    if (array_key_exists($name, $GLOBALS['__options'])) {
                        return 0;
                    }
                    $GLOBALS['__options'][$name] = (string) $value;
                    return 1;
                }
                if (str_contains($sql, 'INSERT INTO') && str_contains($sql, 'postmeta')) {
                    [$post_id, $meta_key, $value] = $args;
                    if (is_callable($this->onInsertPostmeta)) {
                        ($this->onInsertPostmeta)((int) $post_id, (string) $meta_key, (string) $value);
                    }
                    $meta_id = 1;
                    foreach ($GLOBALS['__postmeta_rows'] as $existing) {
                        $meta_id = max($meta_id, (int) $existing['meta_id'] + 1);
                    }
                    $GLOBALS['__postmeta_rows'][] = [
                        'meta_id' => $meta_id,
                        'post_id' => (int) $post_id,
                        'meta_key' => (string) $meta_key,
                        'meta_value' => (string) $value,
                    ];
                    $this->insert_id = $meta_id;
                    return 1;
                }
                if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'options')) {
                    [$next, $name, $expected] = $args;
                    $stored = array_key_exists($name, $GLOBALS['__options']) ? $GLOBALS['__options'][$name] : false;
                    $matches = $stored === $expected || ('' === $expected && null === $stored && array_key_exists($name, $GLOBALS['__options']));
                    if ($matches) {
                        $GLOBALS['__options'][$name] = (string) $next;
                        return 1;
                    }
                    return 0;
                }
                if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'postmeta')) {
                    [$next, $meta_id, $expected_hex, $expected] = $args;
                    $updated = 0;
                    foreach ($GLOBALS['__postmeta_rows'] as &$row) {
                        $stored = $row['meta_value'];
                        $hexMatches = null !== $stored && strtoupper(bin2hex((string) $stored)) === (string) $expected_hex;
                        $nullMatches = null === $stored && '' === (string) $expected;
                        if ((int) $row['meta_id'] === (int) $meta_id && ($hexMatches || $nullMatches)) {
                            $row['meta_value'] = (string) $next;
                            $updated++;
                        }
                    }
                    unset($row);
                    return $updated;
                }
                if (str_starts_with($sql, 'DELETE') && str_contains($sql, 'postmeta')) {
                    [$meta_id, $post_id, $meta_key] = $args;
                    foreach ($GLOBALS['__postmeta_rows'] as $idx => $row) {
                        if ((int) $row['meta_id'] === (int) $meta_id && (int) $row['post_id'] === (int) $post_id && $row['meta_key'] === $meta_key) {
                            unset($GLOBALS['__postmeta_rows'][$idx]);
                            $GLOBALS['__postmeta_rows'] = array_values($GLOBALS['__postmeta_rows']);
                            return 1;
                        }
                    }
                    return 0;
                }
                if (str_starts_with($sql, 'DELETE')) {
                    [$name, $expected] = $args;
                    if (($GLOBALS['__options'][$name] ?? null) === $expected) {
                        unset($GLOBALS['__options'][$name]);
                        return 1;
                    }
                    return 0;
                }
                return 0;
            }
        }

        if (!empty($input['useWpdb'])) {
            $GLOBALS['__use_wpdb_postmeta'] = true;
            $GLOBALS['wpdb'] = new WP_Mem_Sharing_Test_Wpdb();
            $nextMetaId = 1;
            foreach ($GLOBALS['__meta'] as $pid => $keys) {
                foreach ($keys as $mk => $mv) {
                    $GLOBALS['__postmeta_rows'][] = [
                        'meta_id' => $nextMetaId++,
                        'post_id' => (int) $pid,
                        'meta_key' => (string) $mk,
                        'meta_value' => (string) maybe_serialize($mv),
                    ];
                }
            }
        }

        require $argv[3];
        require $argv[4];
        require $argv[1];
        require $argv[2];
        ${code}
    `;
    const out = execFileSync('php', ['-r', harness, sharingFile, guestsFile, locksFile, metaCasFile], {
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

const NOW = 1_760_000_000;

test('#552 wp_mem_sharing_save_grants enforces previous-value CAS and skips action on failure', () => {
    const g1 = { id: 'g1', page_id: 10, user_id: 3, email: 'a@example.test', level: 'view', source: 'direct', revoked_at: 0 };
    const g2 = { id: 'g2', page_id: 10, user_id: 4, email: 'b@example.test', level: 'view', source: 'direct', revoked_at: 0 };
    const initial = [g1, g2];
    const aRevoked = [{ ...g1, revoked_at: NOW }, g2];
    const bRevoked = [g1, { ...g2, revoked_at: NOW + 1 }];

    const res = runPhp(
        `
        $savedA = wp_mem_sharing_save_grants(10, $input['aRevoked'], $input['initial']);
        $savedBStale = wp_mem_sharing_save_grants(10, $input['bRevoked'], $input['initial']);
        $afterStale = wp_mem_sharing_get_grants(10);

        // Saving with the current snapshot succeeds and preserves G1 revoked.
        $bothRevoked = $afterStale;
        $bothRevoked[1]['revoked_at'] = $input['now'] + 2;
        $savedBFresh = wp_mem_sharing_save_grants(10, $bothRevoked, $afterStale);
        $final = wp_mem_sharing_get_grants(10);

        // Empty previous-value CAS rejects overwrite once a record exists.
        $emptyPrevRejected = wp_mem_sharing_save_grants(10, [$input['initial'][0]], []);

        // First insert with empty previous snapshot succeeds on a new page.
        $firstInsert = wp_mem_sharing_save_grants(11, [$input['initial'][0]], []);
        $duplicateFirstInsert = wp_mem_sharing_save_grants(11, [$input['initial'][1]], []);

        echo json_encode([
            'savedA' => $savedA,
            'savedBStale' => $savedBStale,
            'afterStale' => $afterStale,
            'savedBFresh' => $savedBFresh,
            'final' => $final,
            'emptyPrevRejected' => $emptyPrevRejected,
            'firstInsert' => $firstInsert,
            'duplicateFirstInsert' => $duplicateFirstInsert,
            'page11' => wp_mem_sharing_get_grants(11),
            'actionCount' => count(array_filter($GLOBALS['__actions'], static fn($a) => $a[0] === 'wp_mem_sharing_grants_updated')),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            meta: { 10: { _wp_mem_sharing_grants: initial } },
            initial,
            aRevoked,
            bRevoked,
            now: NOW,
        }
    );

    assert.equal(res.savedA, true);
    assert.equal(res.savedBStale, false, 'Stale CAS write must be rejected');
    assert.equal(res.afterStale[0].revoked_at, NOW, 'G1 must remain revoked after stale B write');
    assert.equal(res.afterStale[1].revoked_at, 0);
    assert.equal(res.savedBFresh, true);
    assert.equal(res.final[0].revoked_at, NOW);
    assert.equal(res.final[1].revoked_at, NOW + 2);
    assert.equal(res.emptyPrevRejected, false, 'Empty prev snapshot must not clobber existing grants');
    assert.equal(res.firstInsert, true);
    assert.equal(res.duplicateFirstInsert, false, 'Second writer with empty prev must not clobber first insert');
    assert.equal(res.page11.length, 1);
    assert.equal(res.page11[0].id, 'g1');
    assert.equal(res.actionCount, 3, 'wp_mem_sharing_grants_updated fires only for the 3 successful saves');
});

test('#552 overlapping guest revokes cannot restore a revoked grant back to active', () => {
    const initialGrants = [
        { id: 'g1', page_id: 10, user_id: 3, email: 'a@example.test', level: 'view', source: 'direct', invite_id: '', revoked_at: 0 },
        { id: 'g2', page_id: 10, user_id: 4, email: 'b@example.test', level: 'edit', source: 'direct', invite_id: '', revoked_at: 0 },
    ];

    const res = runPhp(
        `
        $snapshot = [
            'id' => 10,
            'title' => 'Shared Doc',
            'postType' => 'page',
            'status' => 'private',
            'exists' => true,
            'canManage' => true,
            'grants' => wp_mem_sharing_get_grants(10),
            'invites' => [],
        ];
        // Both managers read [G1 active, G2 active].
        $changeA = wp_mem_guests_revoke_single($snapshot, 'grant', 'g1', $input['now']);
        $changeB = wp_mem_guests_revoke_single($snapshot, 'grant', 'g2', $input['now'] + 1);

        // Manager A persists first, then Manager B tries to persist stale snapshot.
        $resA = wp_mem_guests_persist_wp_change(1, 10, $changeA);
        $resBStale = wp_mem_guests_persist_wp_change(1, 10, $changeB);
        $afterConflict = wp_mem_sharing_get_grants(10);

        // Manager B retries from fresh state -> both G1 and G2 end up revoked.
        $freshSnapshot = $snapshot;
        $freshSnapshot['grants'] = $afterConflict;
        $changeBFresh = wp_mem_guests_revoke_single($freshSnapshot, 'grant', 'g2', $input['now'] + 2);
        $resBFresh = wp_mem_guests_persist_wp_change(1, 10, $changeBFresh);
        $finalGrants = wp_mem_sharing_get_grants(10);

        echo json_encode([
            'resA' => $resA,
            'resBStaleCode' => is_wp_error($resBStale) ? $resBStale->get_error_code() : null,
            'resBStaleStatus' => is_wp_error($resBStale) ? ($resBStale->get_error_data()['status'] ?? null) : null,
            'resBStaleConflict' => is_wp_error($resBStale) ? ($resBStale->get_error_data()['conflict'] ?? null) : null,
            'afterConflict' => $afterConflict,
            'resBFresh' => $resBFresh,
            'finalGrants' => $finalGrants,
            'user3Shared' => $GLOBALS['__user_options'][3]['wp_mem_shared_pages'] ?? [],
            'user4Shared' => $GLOBALS['__user_options'][4]['wp_mem_shared_pages'] ?? [],
        ], JSON_THROW_ON_ERROR);
        `,
        {
            meta: { 10: { _wp_mem_sharing_grants: initialGrants, _wp_mem_sharing_invites: [] } },
            userOptions: {
                3: { wp_mem_shared_pages: [10] },
                4: { wp_mem_shared_pages: [10] },
            },
            now: NOW,
        }
    );

    assert.equal(res.resA, true);
    assert.equal(res.resBStaleCode, 'wp_mem_persist_conflict');
    assert.equal(res.resBStaleStatus, 409);
    assert.equal(res.resBStaleConflict, true);
    assert.equal(res.afterConflict[0].revoked_at, NOW, 'G1 must not be restored to active');
    assert.equal(res.afterConflict[1].revoked_at, 0);
    assert.equal(res.resBFresh, true);
    assert.equal(res.finalGrants[0].revoked_at, NOW);
    assert.equal(res.finalGrants[1].revoked_at, NOW + 2);
    assert.deepEqual(res.user3Shared, []);
    assert.deepEqual(res.user4Shared, []);
});

test('#578 invite revoke does not commit invite cancellation when matching grant write fails', () => {
    const initialGrants = [
        { id: 'g1', page_id: 10, user_id: 3, email: 'guest@example.test', level: 'edit', source: 'invite', invite_id: 'inv1', revoked_at: 0 },
    ];
    const initialInvites = [
        { id: 'inv1', page_id: 10, email: 'guest@example.test', token_hash: 'hash_inv1', level: 'edit', status: 'accepted', accepted_by: 3, revoked_at: 0 },
    ];

    const res = runPhp(
        `
        $snapshot = [
            'id' => 10,
            'title' => 'Client Brief',
            'postType' => 'page',
            'status' => 'private',
            'exists' => true,
            'canManage' => true,
            'grants' => wp_mem_sharing_get_grants(10),
            'invites' => wp_mem_sharing_get_invites(10),
        ];
        $change = wp_mem_guests_revoke_single($snapshot, 'invite', 'inv1', $input['now']);

        // 1. Simulate grant write failure -> must return 409 and leave invite + index untouched.
        $GLOBALS['__fail_keys'] = ['_wp_mem_sharing_grants' => true];
        $failed = wp_mem_guests_persist_wp_change(1, 10, $change);
        $afterGrantFail = [
            'code' => is_wp_error($failed) ? $failed->get_error_code() : null,
            'status' => is_wp_error($failed) ? ($failed->get_error_data()['status'] ?? null) : null,
            'grantsSaved' => is_wp_error($failed) ? ($failed->get_error_data()['grantsSaved'] ?? null) : null,
            'invite' => wp_mem_sharing_get_invites(10)[0],
            'grant' => wp_mem_sharing_get_grants(10)[0],
            'indexHasHash' => isset($GLOBALS['__options']['wp_mem_sharing_invite_index']['hash_inv1']),
        ];

        // 2. Now simulate grants succeeding while invites write fails -> access MUST fail closed!
        $GLOBALS['__fail_keys'] = ['_wp_mem_sharing_invites' => true];
        $inviteFailed = wp_mem_guests_persist_wp_change(1, 10, $change);
        $afterInviteFail = [
            'code' => is_wp_error($inviteFailed) ? $inviteFailed->get_error_code() : null,
            'status' => is_wp_error($inviteFailed) ? ($inviteFailed->get_error_data()['status'] ?? null) : null,
            'grantsSaved' => is_wp_error($inviteFailed) ? ($inviteFailed->get_error_data()['grantsSaved'] ?? null) : null,
            'invite' => wp_mem_sharing_get_invites(10)[0],
            'grant' => wp_mem_sharing_get_grants(10)[0],
            'user3Shared' => $GLOBALS['__user_options'][3]['wp_mem_shared_pages'] ?? [],
        ];

        // 3. Clearing the failure and retrying grant or invite revocation finishes marking invite revoked.
        $GLOBALS['__fail_keys'] = [];
        $retrySnapshot = $snapshot;
        $retrySnapshot['grants'] = wp_mem_sharing_get_grants(10);
        $retrySnapshot['invites'] = wp_mem_sharing_get_invites(10);
        $retryChange = wp_mem_guests_revoke_single($retrySnapshot, 'grant', 'g1', $input['now'] + 5);
        $retryOutcome = wp_mem_guests_persist_wp_change(1, 10, $retryChange);

        echo json_encode([
            'afterGrantFail' => $afterGrantFail,
            'afterInviteFail' => $afterInviteFail,
            'retryChangeInvitesChanged' => $retryChange['invitesChanged'],
            'retryChangeGrantsChanged' => $retryChange['grantsChanged'],
            'retryOutcome' => $retryOutcome,
            'finalInvite' => wp_mem_sharing_get_invites(10)[0],
            'finalGrant' => wp_mem_sharing_get_grants(10)[0],
            'finalIndexHasHash' => isset($GLOBALS['__options']['wp_mem_sharing_invite_index']['hash_inv1']),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            meta: {
                10: {
                    _wp_mem_sharing_grants: initialGrants,
                    _wp_mem_sharing_invites: initialInvites,
                },
            },
            options: {
                wp_mem_sharing_invite_index: { hash_inv1: 10 },
            },
            userOptions: {
                3: { wp_mem_shared_pages: [10] },
            },
            now: NOW,
        }
    );

    // 1. Grant write failure leaves invite accepted and index intact.
    assert.equal(res.afterGrantFail.code, 'wp_mem_persist_failed');
    assert.equal(res.afterGrantFail.status, 409);
    assert.equal(res.afterGrantFail.grantsSaved, false);
    assert.equal(res.afterGrantFail.invite.status, 'accepted', 'Invite must NOT be revoked when grant write fails');
    assert.equal(res.afterGrantFail.invite.revoked_at, 0);
    assert.equal(res.afterGrantFail.grant.revoked_at, 0);
    assert.equal(res.afterGrantFail.indexHasHash, true);

    // 2. Invite write failure after grant write still fails closed on access and cleans up shared index.
    assert.equal(res.afterInviteFail.code, 'wp_mem_persist_failed');
    assert.equal(res.afterInviteFail.status, 409);
    assert.equal(res.afterInviteFail.grantsSaved, true);
    assert.equal(res.afterInviteFail.grant.revoked_at, NOW, 'Grant remains revoked (fail-closed)');
    assert.equal(res.afterInviteFail.invite.status, 'accepted');
    assert.deepEqual(res.afterInviteFail.user3Shared, [], 'Shared index cleaned up once grant is revoked');

    // 3. Retry finishes revoking the originating invite and cleans up index hash.
    assert.equal(res.retryChangeGrantsChanged, false);
    assert.equal(res.retryChangeInvitesChanged, true);
    assert.equal(res.retryOutcome, true);
    assert.equal(res.finalInvite.status, 'revoked');
    assert.equal(res.finalInvite.revoked_at, NOW + 5);
    assert.equal(res.finalGrant.revoked_at, NOW);
    assert.equal(res.finalIndexHasHash, false);
});

test('#552 #578 permission boundary blocks unauthorized persistence without mutating grants or invites', () => {
    const initialGrants = [
        { id: 'g1', page_id: 10, user_id: 3, email: 'guest@example.test', level: 'view', source: 'invite', invite_id: 'inv1', revoked_at: 0 },
    ];
    const initialInvites = [
        { id: 'inv1', page_id: 10, email: 'guest@example.test', token_hash: 'hash_inv1', level: 'view', status: 'accepted', accepted_by: 3, revoked_at: 0 },
    ];

    const res = runPhp(
        `
        $snapshot = [
            'id' => 10,
            'title' => 'Private Doc',
            'postType' => 'page',
            'status' => 'private',
            'exists' => true,
            'canManage' => true,
            'grants' => wp_mem_sharing_get_grants(10),
            'invites' => wp_mem_sharing_get_invites(10),
        ];
        $change = wp_mem_guests_revoke_single($snapshot, 'invite', 'inv1', $input['now']);
        $denied = wp_mem_guests_persist_wp_change(2, 10, $change);
        echo json_encode([
            'code' => is_wp_error($denied) ? $denied->get_error_code() : null,
            'status' => is_wp_error($denied) ? ($denied->get_error_data()['status'] ?? null) : null,
            'grants' => wp_mem_sharing_get_grants(10),
            'invites' => wp_mem_sharing_get_invites(10),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            meta: {
                10: {
                    _wp_mem_sharing_grants: initialGrants,
                    _wp_mem_sharing_invites: initialInvites,
                },
            },
            now: NOW,
        }
    );

    assert.equal(res.code, 'wp_mem_forbidden');
    assert.equal(res.status, 403);
    assert.equal(res.grants[0].revoked_at, 0);
    assert.equal(res.invites[0].status, 'accepted');
});

test('#552 #578 first-write sharing metadata serialization prevents duplicate postmeta rows and retries cleanly', () => {
    const g1 = { id: 'g1', page_id: 20, user_id: 3, email: 'a@example.test', level: 'view', source: 'direct', revoked_at: 0 };
    const g2 = { id: 'g2', page_id: 20, user_id: 4, email: 'b@example.test', level: 'edit', source: 'direct', revoked_at: 0 };

    const res = runPhp(
        `
        $raceSeeded = false;
        $GLOBALS['wpdb']->onInsertPostmeta = static function ($postId, $metaKey) use (&$raceSeeded, $input) {
            if (!$raceSeeded && $postId === 20 && $metaKey === '_wp_mem_sharing_grants') {
                $raceSeeded = true;
                // Simulate a racing first-write row winning meta_id = 1 before this insert lands.
                $GLOBALS['__postmeta_rows'][] = [
                    'meta_id' => 1,
                    'post_id' => 20,
                    'meta_key' => '_wp_mem_sharing_grants',
                    'meta_value' => serialize([$input['g1']]),
                ];
            }
        };

        $attempts = 0;
        $mutation = wp_mem_sharing_mutate_meta(
            20,
            'grants',
            static function (array $current) use (&$attempts, $input) {
                $attempts++;
                $current[] = $input['g2'];
                return ['changed' => true, 'values' => $current];
            }
        );

        $page20Rows = array_values(array_filter(
            $GLOBALS['__postmeta_rows'],
            static fn($r) => (int) $r['post_id'] === 20 && $r['meta_key'] === '_wp_mem_sharing_grants'
        ));

        // Busy first-write lock fails closed without inserting any row.
        $lockKey = wp_mem_meta_cas_lock_key(21, '_wp_mem_sharing_invites');
        $GLOBALS['__options'][$lockKey] = (time() + 60) . ':aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $busySaved = wp_mem_sharing_save_invites(21, [['id' => 'inv_busy', 'page_id' => 21]], []);
        $page21Rows = array_values(array_filter(
            $GLOBALS['__postmeta_rows'],
            static fn($r) => (int) $r['post_id'] === 21 && $r['meta_key'] === '_wp_mem_sharing_invites'
        ));

        echo json_encode([
            'raceSeeded' => $raceSeeded,
            'attempts' => $attempts,
            'saved' => !is_wp_error($mutation) && !empty($mutation['saved']),
            'rowCount20' => count($page20Rows),
            'grantIds20' => array_column(wp_mem_sharing_get_grants(20), 'id'),
            'busySaved' => $busySaved,
            'rowCount21' => count($page21Rows),
        ], JSON_THROW_ON_ERROR);
        `,
        {
            useWpdb: true,
            g1,
            g2,
        }
    );

    assert.equal(res.raceSeeded, true);
    assert.equal(res.attempts, 2, 'Loser must retry after first-write race cleans up duplicate row');
    assert.equal(res.saved, true);
    assert.equal(res.rowCount20, 1, 'Only one wp_postmeta row may exist after concurrent first writes');
    assert.deepEqual(res.grantIds20, ['g1', 'g2'], 'Both concurrent grants must be preserved');
    assert.equal(res.busySaved, false, 'Busy first-write lock must fail closed');
    assert.equal(res.rowCount21, 0, 'No row may be inserted when first-write lock is busy');
});

test('#552 #578 site-wide invite index lock serializes cross-page updates and fails closed when busy', () => {
    const res = runPhp(
        `
        $lockSeenDuringRead = false;
        $GLOBALS['__option_read_hook'] = static function ($key) use (&$lockSeenDuringRead) {
            if ($key === 'wp_mem_sharing_invite_index' && !empty($GLOBALS['__options']['wp_mem_sharing_invite_index_lock'])) {
                $lockSeenDuringRead = true;
            }
        };

        $okAddA = wp_mem_sharing_update_invite_index(['hash_a' => 101]);
        $okAddBRemoveC = wp_mem_sharing_update_invite_index(['hash_b' => 202], ['hash_c']);
        $lockClearedAfter = !array_key_exists('wp_mem_sharing_invite_index_lock', $GLOBALS['__options']);

        // Pre-hold the site-wide invite index lock and confirm updates fail closed without mutating the option.
        $GLOBALS['__options']['wp_mem_sharing_invite_index_lock'] = (time() + 60) . ':bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $busyResult = wp_mem_sharing_update_invite_index(['hash_d' => 303], ['hash_a']);

        echo json_encode([
            'lockSeenDuringRead' => $lockSeenDuringRead,
            'okAddA' => $okAddA,
            'okAddBRemoveC' => $okAddBRemoveC,
            'lockClearedAfter' => $lockClearedAfter,
            'busyResult' => $busyResult,
            'index' => $GLOBALS['__options']['wp_mem_sharing_invite_index'] ?? [],
        ], JSON_THROW_ON_ERROR);
        `,
        {
            useWpdb: true,
            options: {
                wp_mem_sharing_invite_index: { hash_c: 300 },
            },
        }
    );

    assert.equal(res.lockSeenDuringRead, true, 'Invite index read/modify/write must run inside the lease lock');
    assert.equal(res.okAddA, true);
    assert.equal(res.okAddBRemoveC, true);
    assert.equal(res.lockClearedAfter, true, 'Invite index lease lock must be released after update');
    assert.equal(res.busyResult, false, 'Busy invite index lock must fail closed');
    assert.deepEqual(res.index, { hash_a: 101, hash_b: 202 });
});

test('#552 per-user shared-pages index reconciles against committed grants under per-user lock', () => {
    const res = runPhp(
        `
        $lockSeenDuringUserRead = false;
        $GLOBALS['__user_option_read_hook'] = static function ($uid, $key) use (&$lockSeenDuringUserRead) {
            if ($uid === 3 && $key === 'wp_mem_shared_pages' && !empty($GLOBALS['__options']['wp_mem_sharing_user_index_lock_3'])) {
                $lockSeenDuringUserRead = true;
            }
        };

        // Case A: Page 10 grant was already revoked in committed postmeta before a delayed redeem reconciles.
        $okA = wp_mem_sharing_reconcile_user_shared_index(3, 10);
        $afterA = $GLOBALS['__user_options'][3]['wp_mem_shared_pages'] ?? [];

        // Case B: Page 11 has an unrevoked grant tied to a revoked originating invite -> defense-in-depth drops 11.
        $okB = wp_mem_sharing_reconcile_user_shared_index(3, 11);
        $afterB = $GLOBALS['__user_options'][3]['wp_mem_shared_pages'] ?? [];

        // Case C: Page 12 has one revoked grant + one active grant -> keeps 12 and unrelated 99.
        $okC = wp_mem_sharing_reconcile_user_shared_index(3, 12);
        $afterC = $GLOBALS['__user_options'][3]['wp_mem_shared_pages'] ?? [];
        $lockClearedAfter = !array_key_exists('wp_mem_sharing_user_index_lock_3', $GLOBALS['__options']);

        // Case D: Busy per-user lock fails closed without clobbering wp_mem_shared_pages.
        $GLOBALS['__options']['wp_mem_sharing_user_index_lock_3'] = (time() + 60) . ':cccccccccccccccccccccccccccccccc';
        $busyReconcile = wp_mem_sharing_reconcile_user_shared_index(3, 99);
        $afterBusy = $GLOBALS['__user_options'][3]['wp_mem_shared_pages'] ?? [];

        echo json_encode([
            'lockSeenDuringUserRead' => $lockSeenDuringUserRead,
            'okA' => $okA,
            'afterA' => $afterA,
            'okB' => $okB,
            'afterB' => $afterB,
            'okC' => $okC,
            'afterC' => $afterC,
            'lockClearedAfter' => $lockClearedAfter,
            'busyReconcile' => $busyReconcile,
            'afterBusy' => $afterBusy,
        ], JSON_THROW_ON_ERROR);
        `,
        {
            useWpdb: true,
            meta: {
                10: {
                    _wp_mem_sharing_grants: [
                        { id: 'g10', page_id: 10, user_id: 3, level: 'view', source: 'direct', revoked_at: NOW },
                    ],
                },
                11: {
                    _wp_mem_sharing_invites: [
                        { id: 'inv11', page_id: 11, status: 'revoked', revoked_at: NOW },
                    ],
                    _wp_mem_sharing_grants: [
                        { id: 'g11', page_id: 11, user_id: 3, level: 'view', source: 'invite', invite_id: 'inv11', revoked_at: 0 },
                    ],
                },
                12: {
                    _wp_mem_sharing_grants: [
                        { id: 'g12a', page_id: 12, user_id: 3, level: 'view', source: 'direct', revoked_at: NOW },
                        { id: 'g12b', page_id: 12, user_id: 3, level: 'edit', source: 'direct', revoked_at: 0 },
                    ],
                },
            },
            userOptions: {
                3: { wp_mem_shared_pages: [10, 11, 99] },
            },
        }
    );

    assert.equal(res.lockSeenDuringUserRead, true, 'User shared-pages index reconciliation must hold per-user lock');
    assert.equal(res.okA, true);
    assert.deepEqual(res.afterA, [11, 99], 'Revoked page 10 removed while preserving unrelated pages');
    assert.equal(res.okB, true);
    assert.deepEqual(res.afterB, [99], 'Grant from revoked originating invite dropped from shared-pages index');
    assert.equal(res.okC, true);
    assert.deepEqual(res.afterC, [99, 12], 'Active grant on page 12 added without losing unrelated page 99');
    assert.equal(res.lockClearedAfter, true, 'Per-user lock must be released after reconciliation');
    assert.equal(res.busyReconcile, false, 'Busy per-user lock must fail closed');
    assert.deepEqual(res.afterBusy, [99, 12], 'Busy lock must not corrupt wp_mem_shared_pages');
});

test('#552 #578 legacy duplicate sharing postmeta rows consolidate fail-closed and option write failures propagate', () => {
    const g1Active = { id: 'g1', page_id: 30, user_id: 3, level: 'view', source: 'direct', revoked_at: 0 };
    const g1Revoked = { id: 'g1', page_id: 30, user_id: 3, level: 'view', source: 'direct', revoked_at: NOW };
    const g2Active = { id: 'g2', page_id: 30, user_id: 4, level: 'edit', source: 'direct', revoked_at: 0 };

    const res = runPhp(
        `
        // Seed two legacy duplicate wp_postmeta rows for page 30 grants.
        $GLOBALS['__postmeta_rows'][] = [
            'meta_id' => 10,
            'post_id' => 30,
            'meta_key' => '_wp_mem_sharing_grants',
            'meta_value' => serialize([$input['g1Active']]),
        ];
        $GLOBALS['__postmeta_rows'][] = [
            'meta_id' => 11,
            'post_id' => 30,
            'meta_key' => '_wp_mem_sharing_grants',
            'meta_value' => serialize([$input['g1Revoked'], $input['g2Active']]),
        ];

        $mutation = wp_mem_sharing_mutate_meta(
            30,
            'grants',
            static function (array $grants) use ($input) {
                $changed = false;
                foreach ($grants as &$g) {
                    if (($g['id'] ?? '') === 'g2' && empty($g['revoked_at'])) {
                        $g['revoked_at'] = $input['now'] + 5;
                        $changed = true;
                    }
                }
                unset($g);
                return ['changed' => $changed, 'values' => $grants];
            }
        );

        $rows30 = array_values(array_filter(
            $GLOBALS['__postmeta_rows'],
            static fn($r) => (int) $r['post_id'] === 30 && $r['meta_key'] === '_wp_mem_sharing_grants'
        ));

        // Option write failure on invite index must return false, never true.
        $GLOBALS['__fail_options'] = ['wp_mem_sharing_invite_index' => true];
        $indexWriteFailed = wp_mem_sharing_update_invite_index(['hash_fail' => 30]);

        // User-option write failure on shared-pages index must return false, never true.
        $GLOBALS['__fail_user_options'] = ['wp_mem_shared_pages' => true];
        $userIndexWriteFailed = wp_mem_sharing_reconcile_user_shared_index(3, 30);

        echo json_encode([
            'saved' => !is_wp_error($mutation) && !empty($mutation['saved']),
            'rowCount30' => count($rows30),
            'grants30' => wp_mem_sharing_get_grants(30),
            'indexWriteFailed' => $indexWriteFailed,
            'userIndexWriteFailed' => $userIndexWriteFailed,
        ], JSON_THROW_ON_ERROR);
        `,
        {
            useWpdb: true,
            g1Active,
            g1Revoked,
            g2Active,
            now: NOW,
            userOptions: {
                3: { wp_mem_shared_pages: [30] },
            },
        }
    );

    assert.equal(res.saved, true, 'Duplicate legacy rows must consolidate so revocation succeeds');
    assert.equal(res.rowCount30, 1, 'Duplicate rows must be collapsed to one surviving row');
    assert.equal(res.grants30.length, 2);
    assert.equal(res.grants30[0].revoked_at, NOW, 'Consolidation must preserve revoked state fail-closed');
    assert.equal(res.grants30[1].revoked_at, NOW + 5, 'Target grant g2 must be revoked');
    assert.equal(res.indexWriteFailed, false, 'Failed invite index update_option must return false');
    assert.equal(res.userIndexWriteFailed, false, 'Failed user shared-pages update_user_option must return false');
});
