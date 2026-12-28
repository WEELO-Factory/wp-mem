import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const sharingFile = fileURLToPath(new URL('../includes/sharing.php', import.meta.url));
const guestsFile = fileURLToPath(new URL('../includes/guests.php', import.meta.url));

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

        function absint($v) { return abs((int) $v); }
        function add_action(...$a) {}
        function add_filter(...$a) {}
        function do_action($tag, ...$args) { $GLOBALS['__actions'][] = [$tag, $args]; }
        function wp_cache_delete($key, $group = '') { $GLOBALS['__cache_deletes'][] = [$key, $group]; return true; }
        function get_post_meta($id, $key, $single = false) {
            $id = (int) $id;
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
            return array_key_exists($key, $GLOBALS['__options']) ? $GLOBALS['__options'][$key] : $default;
        }
        function update_option($key, $value, $autoload = null) {
            $GLOBALS['__options'][$key] = $value;
            return true;
        }
        function get_user_option($key, $user_id) {
            return $GLOBALS['__user_options'][(int) $user_id][$key] ?? [];
        }
        function update_user_option($user_id, $key, $value) {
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

        require $argv[1];
        require $argv[2];
        ${code}
    `;
    const out = execFileSync('php', ['-r', harness, sharingFile, guestsFile], {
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
