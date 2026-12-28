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

const MOCK_DB_CLASS = `
class MockOptionsDb {
    public string $options = 'wp_options';
    public array $rows = [];
    public array $log = [];
    public bool $simulateCasRace = false;
    public int $failNextDeletes = 0;

    public function prepare(string $query, ...$args): array {
        return ['sql' => $query, 'args' => $args];
    }

    public function query($prepared) {
        $sql = $prepared['sql'];
        $args = $prepared['args'];
        $this->log[] = ['op' => 'query', 'sql' => $sql, 'args' => $args];

        if (str_starts_with($sql, 'INSERT IGNORE INTO wp_options')) {
            [$name, $value] = $args;
            if (array_key_exists($name, $this->rows)) {
                return 0;
            }
            $this->rows[$name] = $value;
            return 1;
        }

        if (str_starts_with($sql, 'UPDATE wp_options SET option_value = %s WHERE option_name = %s AND option_value = %s')) {
            [$newValue, $name, $expectedOld] = $args;
            if ($this->simulateCasRace) {
                $this->simulateCasRace = false;
                $this->rows[$name] = '9999999999:peer_won_cas_token';
                return 0;
            }
            if (($this->rows[$name] ?? null) === $expectedOld) {
                $this->rows[$name] = $newValue;
                return 1;
            }
            return 0;
        }

        if (str_starts_with($sql, 'DELETE FROM wp_options WHERE option_name = %s AND option_value = %s')) {
            if ($this->failNextDeletes > 0) {
                $this->failNextDeletes--;
                return false;
            }
            [$name, $expectedValue] = $args;
            if (($this->rows[$name] ?? null) === $expectedValue) {
                unset($this->rows[$name]);
                return 1;
            }
            return 0;
        }

        throw new RuntimeException('Unexpected SQL: ' . $sql);
    }

    public function get_var($prepared) {
        $sql = $prepared['sql'];
        $args = $prepared['args'];
        $this->log[] = ['op' => 'get_var', 'sql' => $sql, 'args' => $args];
        if (str_starts_with($sql, 'SELECT option_value FROM wp_options WHERE option_name = %s')) {
            $name = $args[0];
            return $this->rows[$name] ?? null;
        }
        throw new RuntimeException('Unexpected get_var SQL: ' . $sql);
    }
}
`;

test('#553 parses owner-lock leases and classifies capability meta maps accurately', () => {
    const result = runPhp(
        `
        $defs = $input['defs'];
        echo json_encode([
            'validLease'      => wp_mem_roles_parse_owner_lock_lease('1800000015:example-lease-id'),
            'emptyLease'      => wp_mem_roles_parse_owner_lock_lease(''),
            'shortToken'      => wp_mem_roles_parse_owner_lock_lease('1800000015:short'),
            'malformed'       => wp_mem_roles_parse_owner_lock_lease('not-a-lease'),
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

    assert.deepEqual(result.validLease, { expires: 1800000015, token: 'example-lease-id' });
    assert.equal(result.emptyLease, null);
    assert.equal(result.shortToken, null);
    assert.equal(result.malformed, null);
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

test('#553 acquires, reenters, releases on exceptions, and refuses contended active owner locks', () => {
    const result = runPhp(
        `
        ${MOCK_DB_CLASS}
        $db = new MockOptionsDb();
        $now = 1700000000;
        $sleeps = 0;
        $opts = [
            'ttl' => 15,
            'max_attempts' => 3,
            'retry_delay_us' => 1000,
            'now' => static function () use (&$now): int { return $now; },
            'sleep' => static function () use (&$sleeps): void { $sleeps++; },
            'token' => 'holder_token_001',
        ];

        // 1. Acquire and reenter within the same process.
        $outer = wp_mem_roles_acquire_owner_lock(1, $db, $opts);
        $inner = wp_mem_roles_acquire_owner_lock(1, $db, $opts);
        $rowWhileHeld = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // Releasing inner handle keeps DB lock row intact.
        wp_mem_roles_release_owner_lock($inner);
        $rowAfterInnerRelease = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // Releasing outer handle removes DB lock row (even after transient DELETE failure).
        $db->failNextDeletes = 1;
        $releasedOuter = wp_mem_roles_release_owner_lock($outer);
        $rowAfterOuterRelease = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 2. Active lock held by another process causes bounded busy rejection.
        $db->rows['wp_mem_roles_owner_lock_1'] = ($now + 10) . ':other_worker_token';
        $busy = wp_mem_roles_acquire_owner_lock(1, $db, array_merge($opts, ['token' => 'waiter_token_002']));
        $rowAfterBusy = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 3. Exception inside wp_mem_roles_with_owner_lock still releases the lock.
        unset($db->rows['wp_mem_roles_owner_lock_1']);
        $caught = null;
        try {
            wp_mem_roles_with_owner_lock(1, static function () {
                throw new RuntimeException('boom');
            }, $db, array_merge($opts, ['token' => 'thrower_token_003']));
        } catch (RuntimeException $e) {
            $caught = $e->getMessage();
        }
        $rowAfterException = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        echo json_encode([
            'outerReentrant'       => $outer['reentrant'],
            'innerReentrant'       => $inner['reentrant'],
            'rowWhileHeld'         => $rowWhileHeld,
            'rowAfterInnerRelease' => $rowAfterInnerRelease,
            'releasedOuter'        => $releasedOuter,
            'rowAfterOuterRelease' => $rowAfterOuterRelease,
            'busy'                 => $busy,
            'rowAfterBusy'         => $rowAfterBusy,
            'sleeps'               => $sleeps,
            'caught'               => $caught,
            'rowAfterException'    => $rowAfterException,
        ], JSON_THROW_ON_ERROR);
        `
    );

    assert.equal(result.outerReentrant, false);
    assert.equal(result.innerReentrant, true);
    assert.equal(result.rowWhileHeld, '1700000015:holder_token_001');
    assert.equal(result.rowAfterInnerRelease, '1700000015:holder_token_001');
    assert.equal(result.releasedOuter, true);
    assert.equal(result.rowAfterOuterRelease, null);
    assert.equal(result.busy.allowed, false);
    assert.equal(result.busy.code, 'wp_mem_role_change_busy');
    assert.equal(result.busy.status, 409);
    assert.equal(result.rowAfterBusy, '1700000010:other_worker_token');
    assert.equal(result.sleeps, 2);
    assert.equal(result.caught, 'boom');
    assert.equal(result.rowAfterException, null);
});

test('#553 takes over expired or corrupt leases via atomic CAS and guards token-checked release', () => {
    const result = runPhp(
        `
        ${MOCK_DB_CLASS}
        $db = new MockOptionsDb();
        $now = 1700000100;
        $opts = [
            'ttl' => 15,
            'max_attempts' => 2,
            'retry_delay_us' => 0,
            'now' => static function () use (&$now): int { return $now; },
            'sleep' => static function (): void {},
        ];

        // 1. Expired lease is atomically taken over via CAS.
        $db->rows['wp_mem_roles_owner_lock_1'] = ($now - 5) . ':crashed_worker_001';
        $takeover = wp_mem_roles_acquire_owner_lock(1, $db, array_merge($opts, ['token' => 'fresh_worker_002']));
        $rowAfterTakeover = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // If another peer somehow replaced the DB row after expiry, stale holder release must NOT delete peer row.
        $db->rows['wp_mem_roles_owner_lock_1'] = ($now + 30) . ':newer_worker_003';
        wp_mem_roles_release_owner_lock($takeover);
        $rowAfterStaleRelease = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 2. Lost CAS race during stale takeover fails closed instead of falsely acquiring lock.
        $db->rows['wp_mem_roles_owner_lock_1'] = ($now - 10) . ':crashed_worker_004';
        $db->simulateCasRace = true;
        $lostRace = wp_mem_roles_acquire_owner_lock(1, $db, array_merge($opts, ['token' => 'loser_worker_005']));
        $rowAfterLostRace = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;

        // 3. Corrupt/unparseable lock value is also cleaned up via CAS takeover.
        $db->rows['wp_mem_roles_owner_lock_1'] = 'corrupt-value';
        $corruptTakeover = wp_mem_roles_acquire_owner_lock(1, $db, array_merge($opts, ['token' => 'repair_worker_006']));
        $rowAfterCorrupt = $db->rows['wp_mem_roles_owner_lock_1'] ?? null;
        wp_mem_roles_release_owner_lock($corruptTakeover);

        echo json_encode([
            'rowAfterTakeover'     => $rowAfterTakeover,
            'rowAfterStaleRelease' => $rowAfterStaleRelease,
            'lostRace'             => $lostRace,
            'rowAfterLostRace'     => $rowAfterLostRace,
            'rowAfterCorrupt'      => $rowAfterCorrupt,
            'finalRows'            => array_keys($db->rows),
        ], JSON_THROW_ON_ERROR);
        `
    );

    assert.equal(result.rowAfterTakeover, '1700000115:fresh_worker_002');
    assert.equal(result.rowAfterStaleRelease, '1700000130:newer_worker_003');
    assert.equal(result.lostRace.allowed, false);
    assert.equal(result.lostRace.code, 'wp_mem_role_change_busy');
    assert.equal(result.rowAfterLostRace, '9999999999:peer_won_cas_token');
    assert.equal(result.rowAfterCorrupt, '1700000115:repair_worker_006');
    assert.deepEqual(result.finalRows, []);
});
