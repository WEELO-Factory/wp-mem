import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rolesPhp = fileURLToPath(new URL('../includes/roles.php', import.meta.url));

function runPhp(code, payload = {}) {
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            require $argv[1];
            $input = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
            rolesPhp,
            JSON.stringify(payload),
        ],
        { encoding: 'utf8' }
    );
    return JSON.parse(out);
}

const ROLE_DEFS = {
    administrator: {
        name: 'Administrator',
        capabilities: {
            read: true,
            list_users: true,
            edit_users: true,
            promote_users: true,
            delete_users: true,
            manage_options: true,
        },
    },
    editor: {
        name: 'Editor',
        capabilities: {
            read: true,
            edit_pages: true,
            publish_pages: true,
        },
    },
    subscriber: {
        name: 'Subscriber',
        capabilities: {
            read: true,
        },
    },
    settings_only: {
        name: 'Settings Helper',
        capabilities: {
            read: true,
            manage_options: true,
        },
    },
    user_manager: {
        name: 'User Manager',
        capabilities: {
            read: true,
            list_users: true,
            promote_users: true,
        },
    },
    fake_owner: {
        name: 'Workspace Owner',
        capabilities: {
            read: true,
        },
    },
};

const TEST_BACKEND_HELPER = `
$rows = [];
$simulateCasRace = false;
wp_mem_lock_set_test_backend([
    'read' => static function ($key) use (&$rows) {
        return array_key_exists($key, $rows) ? $rows[$key] : null;
    },
    'insert' => static function ($key, $value) use (&$rows) {
        if (array_key_exists($key, $rows)) {
            return 0;
        }
        $rows[$key] = (string) $value;
        return 1;
    },
    'cas' => static function ($key, $expected, $next) use (&$rows, &$simulateCasRace) {
        if ($simulateCasRace) {
            $simulateCasRace = false;
            $rows[$key] = '9999999999:' . str_repeat('c', 32);
            return false;
        }
        if (($rows[$key] ?? null) === $expected) {
            $rows[$key] = (string) $next;
            return true;
        }
        return false;
    },
    'delete' => static function ($key, $expected) use (&$rows) {
        if (($rows[$key] ?? null) === $expected) {
            unset($rows[$key]);
            return true;
        }
        return false;
    },
]);
`;

test('#553 classifies capability meta maps and per-site lock keys accurately', () => {
    const result = runPhp(
        `
        $defs = $input['defs'];
        echo json_encode([
            'validLease'      => wp_mem_lock_parse_value('1800000015:' . str_repeat('a', 32)),
            'emptyLease'      => wp_mem_lock_parse_value(''),
            'shortToken'      => wp_mem_lock_parse_value('1800000015:short'),
            'malformed'       => wp_mem_lock_parse_value('not-a-lease'),
            'adminOwner'      => wp_mem_roles_caps_map_is_owner(['administrator' => true], $defs),
            'multiRoleOwner'  => wp_mem_roles_caps_map_is_owner(['settings_only' => true, 'user_manager' => true], $defs),
            'deniedAdmin'     => wp_mem_roles_caps_map_is_owner(['administrator' => true, 'promote_users' => false], $defs),
            'directCapsOwner' => wp_mem_roles_caps_map_is_owner(['subscriber' => true, 'manage_options' => true, 'promote_users' => true], $defs),
            'editorNonOwner'  => wp_mem_roles_caps_map_is_owner(['editor' => true], $defs),
            'fakeOwner'       => wp_mem_roles_caps_map_is_owner(['fake_owner' => true], $defs),
            'emptyCaps'       => wp_mem_roles_caps_map_is_owner([], $defs),
            'superAdmin'      => wp_mem_roles_caps_map_is_owner(['subscriber' => true], $defs, true),
            'deniedSuper'     => wp_mem_roles_caps_map_is_owner(['subscriber' => true, 'do_not_allow' => true], $defs, true),
            'optionSite1'     => wp_mem_roles_owner_lock_option_name(1),
            'optionSite7'     => wp_mem_roles_owner_lock_option_name(7),
        ], JSON_THROW_ON_ERROR);
        `,
        { defs: ROLE_DEFS }
    );

    assert.equal(result.validLease.format, 'token');
    assert.equal(result.validLease.expires, 1800000015);
    assert.equal(result.validLease.token, 'a'.repeat(32));
    assert.equal(result.emptyLease.format, 'malformed');
    assert.equal(result.shortToken.format, 'malformed');
    assert.equal(result.malformed.format, 'malformed');
    assert.equal(result.adminOwner, true);
    assert.equal(result.multiRoleOwner, true);
    assert.equal(result.deniedAdmin, false);
    assert.equal(result.directCapsOwner, true);
    assert.equal(result.editorNonOwner, false);
    assert.equal(result.fakeOwner, false);
    assert.equal(result.emptyCaps, false);
    assert.equal(result.superAdmin, true);
    assert.equal(result.deniedSuper, false);
    assert.equal(result.optionSite1, 'wp_mem_roles_owner_lock_1');
    assert.equal(result.optionSite7, 'wp_mem_roles_owner_lock_7');
});

test('#553 enters, nests, releases on exceptions, checks live token ownership, and refuses contended site locks', () => {
    const result = runPhp(
        `
        ${TEST_BACKEND_HELPER}
        $now = 1700000000;
        $opts = [
            'ttl' => 15,
            'wait_ms' => 0,
            'retry_ms' => 1,
            'now' => $now,
        ];

        // 1. Enter and reenter within the same process using shared includes/locks.php.
        $outer = wp_mem_roles_enter_owner_lock(1, $opts);
        $inner = wp_mem_roles_enter_owner_lock(1, $opts);
        $rowWhileHeld = $rows['wp_mem_roles_owner_lock_1'] ?? null;

        // Verified write check succeeds only while the request still owns the live token (including bulk sentinel 0).
        wp_mem_roles_mark_verified_write(1, 42, true);
        wp_mem_roles_mark_verified_write(1, 0, true);
        $verifiedWhileOwned = wp_mem_roles_has_verified_write(1, 42) && wp_mem_roles_has_verified_write(1, 0);

        // Per-site isolation: site 2 can enter its own lock independently of site 1.
        $site2 = wp_mem_roles_enter_owner_lock(2, $opts);
        $site2Owned = is_array($site2) && wp_mem_roles_owner_lock_is_live($site2);
        wp_mem_roles_leave_owner_lock($site2);

        // Balanced nested release: inner release keeps DB lock row intact, outer release deletes it.
        wp_mem_roles_leave_owner_lock($inner);
        $rowAfterInnerRelease = $rows['wp_mem_roles_owner_lock_1'] ?? null;
        $liveAfterInnerRelease = wp_mem_roles_owner_lock_is_live($outer);

        wp_mem_roles_leave_owner_lock($outer);
        $rowAfterOuterRelease = $rows['wp_mem_roles_owner_lock_1'] ?? null;
        $verifiedAfterRelease = wp_mem_roles_has_verified_write(1, 42) || wp_mem_roles_has_verified_write(1, 0);
        wp_mem_roles_mark_verified_write(1, 42, false);
        wp_mem_roles_mark_verified_write(1, 0, false);

        // 2. Active lock held by another worker causes busy rejection without disturbing the row.
        $peerRow = ($now + 10) . ':' . str_repeat('b', 32);
        $rows['wp_mem_roles_owner_lock_1'] = $peerRow;
        $busy = wp_mem_roles_enter_owner_lock(1, $opts);
        $rowAfterBusy = $rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 3. Exception inside wp_mem_roles_with_owner_lock still releases the lock.
        unset($rows['wp_mem_roles_owner_lock_1']);
        $caught = null;
        try {
            wp_mem_roles_with_owner_lock(1, static function () {
                throw new RuntimeException('boom');
            }, $opts);
        } catch (RuntimeException $e) {
            $caught = $e->getMessage();
        }
        $rowAfterException = $rows['wp_mem_roles_owner_lock_1'] ?? null;

        wp_mem_lock_set_test_backend(null);

        echo json_encode([
            'outerDepth'            => $outer['depth'] ?? 0,
            'innerDepth'            => $inner['depth'] ?? 0,
            'rowWhileHeld'          => is_string($rowWhileHeld) && str_starts_with($rowWhileHeld, '1700000015:'),
            'verifiedWhileOwned'    => $verifiedWhileOwned,
            'site2Owned'            => $site2Owned,
            'rowAfterInnerRelease'  => $rowAfterInnerRelease === $rowWhileHeld,
            'liveAfterInnerRelease' => $liveAfterInnerRelease,
            'rowAfterOuterRelease'  => $rowAfterOuterRelease,
            'verifiedAfterRelease'  => $verifiedAfterRelease,
            'busy'                  => $busy,
            'rowAfterBusy'          => $rowAfterBusy === $peerRow,
            'caught'                => $caught,
            'rowAfterException'     => $rowAfterException,
        ], JSON_THROW_ON_ERROR);
        `
    );

    assert.equal(result.outerDepth, 1);
    assert.equal(result.innerDepth, 2);
    assert.equal(result.rowWhileHeld, true);
    assert.equal(result.verifiedWhileOwned, true);
    assert.equal(result.site2Owned, true);
    assert.equal(result.rowAfterInnerRelease, true);
    assert.equal(result.liveAfterInnerRelease, true);
    assert.equal(result.rowAfterOuterRelease, null);
    assert.equal(result.verifiedAfterRelease, false);
    assert.equal(result.busy.allowed, false);
    assert.equal(result.busy.code, 'wp_mem_role_change_busy');
    assert.equal(result.busy.status, 409);
    assert.equal(result.rowAfterBusy, true);
    assert.equal(result.caught, 'boom');
    assert.equal(result.rowAfterException, null);
});

test('#553 takes over expired or corrupt leases via canonical CAS and guards token ownership and release', () => {
    const result = runPhp(
        `
        ${TEST_BACKEND_HELPER}
        $now = 1700000100;
        $opts = [
            'ttl' => 15,
            'wait_ms' => 0,
            'retry_ms' => 1,
            'now' => $now,
        ];

        // 1. Expired canonical lease (past now - ttl) is atomically taken over via CAS.
        $rows['wp_mem_roles_owner_lock_1'] = ($now - 20) . ':' . str_repeat('d', 32);
        $takeover = wp_mem_roles_enter_owner_lock(1, $opts);
        $rowAfterTakeover = $rows['wp_mem_roles_owner_lock_1'] ?? null;

        // If another peer replaced the DB row, live ownership fails and stale release must NOT delete peer row.
        $newerPeer = ($now + 30) . ':' . str_repeat('e', 32);
        $rows['wp_mem_roles_owner_lock_1'] = $newerPeer;
        $liveAfterTakeover = wp_mem_roles_owner_lock_is_live($takeover);
        wp_mem_roles_mark_verified_write(1, 9, true);
        $verifiedAfterSteal = wp_mem_roles_has_verified_write(1, 9);
        wp_mem_roles_mark_verified_write(1, 9, false);
        wp_mem_roles_leave_owner_lock($takeover);
        $rowAfterStaleRelease = $rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 2. Lost CAS race during stale takeover fails closed instead of falsely acquiring lock.
        $rows['wp_mem_roles_owner_lock_1'] = ($now - 25) . ':' . str_repeat('f', 32);
        $simulateCasRace = true;
        $lostRace = wp_mem_roles_enter_owner_lock(1, $opts);
        $rowAfterLostRace = $rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 3. Corrupt/unparseable lock value is also reclaimed via CAS takeover.
        $rows['wp_mem_roles_owner_lock_1'] = 'corrupt-value';
        $corruptTakeover = wp_mem_roles_enter_owner_lock(1, $opts);
        $rowAfterCorrupt = $rows['wp_mem_roles_owner_lock_1'] ?? null;
        wp_mem_roles_leave_owner_lock($corruptTakeover);

        wp_mem_lock_set_test_backend(null);

        echo json_encode([
            'takeoverSucceeded'    => is_array($takeover) && str_starts_with((string) $rowAfterTakeover, '1700000115:'),
            'liveAfterTakeover'    => $liveAfterTakeover,
            'verifiedAfterSteal'   => $verifiedAfterSteal,
            'rowAfterStaleRelease' => $rowAfterStaleRelease === $newerPeer,
            'lostRace'             => $lostRace,
            'rowAfterLostRace'     => $rowAfterLostRace === '9999999999:' . str_repeat('c', 32),
            'corruptSucceeded'     => is_array($corruptTakeover) && str_starts_with((string) $rowAfterCorrupt, '1700000115:'),
            'finalRows'            => array_keys($rows),
        ], JSON_THROW_ON_ERROR);
        `
    );

    assert.equal(result.takeoverSucceeded, true);
    assert.equal(result.liveAfterTakeover, false);
    assert.equal(result.verifiedAfterSteal, false);
    assert.equal(result.rowAfterStaleRelease, true);
    assert.equal(result.lostRace.allowed, false);
    assert.equal(result.lostRace.code, 'wp_mem_role_change_busy');
    assert.equal(result.rowAfterLostRace, true);
    assert.equal(result.corruptSucceeded, true);
    assert.deepEqual(result.finalRows, []);
});
