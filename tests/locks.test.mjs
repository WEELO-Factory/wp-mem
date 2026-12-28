import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('..', import.meta.url));

function runLockPhp(body) {
    const script = `
define('ABSPATH', ${JSON.stringify(ROOT + '/')});
function add_action() {}
function wp_cache_delete($k, $g = '') {}

$GLOBALS['options_db'] = [];
$GLOBALS['postmeta_db'] = [];

class WP_Mem_Test_Wpdb {
    public $options = 'wp_options';
    public $postmeta = 'wp_postmeta';
    public $insert_id = 0;
    public function prepare($sql, ...$args) { return ['sql' => $sql, 'args' => $args]; }
    public function get_var($q) {
        $name = $q['args'][0];
        return $GLOBALS['options_db'][$name] ?? null;
    }
    public function get_results($q) {
        [$post_id, $meta_key] = $q['args'];
        $rows = [];
        foreach ($GLOBALS['postmeta_db'] as $index => $row) {
            if ((int) $row['post_id'] === (int) $post_id && $row['meta_key'] === $meta_key) {
                $rows[] = (object) ['meta_id' => $row['meta_id'] ?? ( $index + 1 ), 'meta_value' => $row['meta_value']];
            }
        }
        return $rows;
    }
    public function query($q) {
        $sql = $q['sql'];
        $args = $q['args'];
        if (str_contains($sql, 'INSERT IGNORE INTO')) {
            [$name, $value] = $args;
            if (isset($GLOBALS['options_db'][$name])) return 0;
            $GLOBALS['options_db'][$name] = (string) $value;
            return 1;
        }
        if (str_contains($sql, 'INSERT INTO') && str_contains($sql, 'postmeta')) {
            [$post_id, $meta_key, $value] = $args;
            $meta_id = 1;
            foreach ($GLOBALS['postmeta_db'] as $existing) {
                $meta_id = max($meta_id, (int) ( $existing['meta_id'] ?? 0 ) + 1);
            }
            $GLOBALS['postmeta_db'][] = [
                'meta_id' => $meta_id,
                'post_id' => (int) $post_id,
                'meta_key' => $meta_key,
                'meta_value' => (string) $value,
            ];
            $this->insert_id = $meta_id;
            return 1;
        }
        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'options')) {
            [$next, $name, $expected] = $args; // Extra NULL-match placeholders are ignored.
            $stored = array_key_exists($name, $GLOBALS['options_db']) ? $GLOBALS['options_db'][$name] : false;
            $matches = $stored === $expected || ('' === $expected && null === $stored && array_key_exists($name, $GLOBALS['options_db']));
            if ($matches) {
                $GLOBALS['options_db'][$name] = (string) $next;
                return 1;
            }
            return 0;
        }
        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'postmeta')) {
            [$next, $meta_id, $expected_hex, $expected] = $args;
            $updated = 0;
            foreach ($GLOBALS['postmeta_db'] as $index => &$row) {
                $stored = $row['meta_value'];
                $hexMatches = null !== $stored && strtoupper(bin2hex((string) $stored)) === (string) $expected_hex;
                $nullMatches = null === $stored && '' === (string) $expected;
                $row_id = (int) ( $row['meta_id'] ?? ( $index + 1 ) );
                if ($row_id === (int) $meta_id && ($hexMatches || $nullMatches)) {
                    $row['meta_value'] = (string) $next;
                    $updated++;
                }
            }
            unset($row);
            return $updated;
        }
        if (str_starts_with($sql, 'DELETE') && str_contains($sql, 'postmeta')) {
            [$meta_id, $post_id, $meta_key] = $args;
            foreach ($GLOBALS['postmeta_db'] as $index => $row) {
                $row_id = (int) ( $row['meta_id'] ?? ( $index + 1 ) );
                if ($row_id === (int) $meta_id && (int) $row['post_id'] === (int) $post_id && $row['meta_key'] === $meta_key) {
                    unset($GLOBALS['postmeta_db'][$index]);
                    $GLOBALS['postmeta_db'] = array_values($GLOBALS['postmeta_db']);
                    return 1;
                }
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

require ${JSON.stringify(ROOT + '/includes/locks.php')};
require ${JSON.stringify(ROOT + '/includes/meta-cas.php')};

${body}
`;
    const out = execFileSync('php', ['-r', script], { encoding: 'utf8' });
    return JSON.parse(out);
}

test('#600 canonical lock acquire, renew, release, TTL reclaim, and malformed rows', () => {
    const result = runLockPhp(`
$wpdb = new WP_Mem_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$first = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 100]);
$busy = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 105]);
$renewed = wp_mem_lock_renew($first, ['ttl' => 10, 'now' => 105]);
$stillBusy = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 110]);
$stolen = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 126]);
$staleRenew = is_array($renewed) ? wp_mem_lock_renew($renewed, ['ttl' => 10, 'now' => 126]) : false;
if (is_array($renewed)) {
    wp_mem_lock_release($renewed);
}
$winnerOwns = is_array($stolen) ? wp_mem_lock_owns($stolen) : false;
if (is_array($stolen)) {
    wp_mem_lock_release($stolen);
}

$GLOBALS['options_db']['alpha'] = '0:ffffffffffffffffffffffffffffffff';
$zero = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 200]);
if (is_array($zero)) {
    wp_mem_lock_release($zero);
}
$GLOBALS['options_db']['alpha'] = 'not-a-lock';
$malformed = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 200]);
if (is_array($malformed)) {
    wp_mem_lock_release($malformed);
}
$GLOBALS['options_db']['alpha'] = '200';
$numericBusy = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 200]);
$GLOBALS['options_db']['alpha'] = '189';
$numericStale = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 200]);
if (is_array($numericStale)) {
    wp_mem_lock_release($numericStale);
}
$GLOBALS['options_db']['alpha'] = '195:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$legacyBusy = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 200]);
$GLOBALS['options_db']['empty'] = '';
$emptyReclaimed = wp_mem_lock_acquire('empty', ['ttl' => 10, 'now' => 200]);
if (is_array($emptyReclaimed)) {
    wp_mem_lock_release($emptyReclaimed);
}

echo json_encode([
    'acquired' => is_array($first) && str_starts_with($first['value'], '110:'),
    'busy' => $busy === false,
    'renewed' => is_array($renewed) && $renewed['value'] !== $first['value'] && str_starts_with($renewed['value'], '115:'),
    'stillBusy' => $stillBusy === false,
    'stolen' => is_array($stolen) && str_starts_with($stolen['value'], '136:'),
    'staleRenew' => $staleRenew === false,
    'winnerOwns' => $winnerOwns === true,
    'zeroReclaimed' => is_array($zero),
    'malformedReclaimed' => is_array($malformed),
    'numericBusy' => $numericBusy === false,
    'numericStale' => is_array($numericStale),
    'legacyBusy' => $legacyBusy === false,
    'emptyReclaimed' => is_array($emptyReclaimed),
    'released' => ($GLOBALS['options_db']['alpha'] ?? '') === '195:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
]);
`);

    assert.deepEqual(result, {
        acquired: true,
        busy: true,
        renewed: true,
        stillBusy: true,
        stolen: true,
        staleRenew: true,
        winnerOwns: true,
        zeroReclaimed: true,
        malformedReclaimed: true,
        numericBusy: true,
        numericStale: true,
        legacyBusy: true,
        emptyReclaimed: true,
        released: true,
    });
});

test('#600 reentrant acquire keeps the outer lock, multi-key order is sorted, and missing wpdb fails closed', () => {
    const result = runLockPhp(`
$wpdb = new WP_Mem_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$outer = wp_mem_lock_acquire('page', ['ttl' => 30, 'now' => 50, 'reentrant' => true]);
$inner = wp_mem_lock_acquire('page', ['ttl' => 30, 'now' => 50, 'reentrant' => true]);
wp_mem_lock_release($inner);
$outerStillOwns = wp_mem_lock_owns($outer);
$depthAfterInner = $outerStillOwns ? 1 : 0;
$rowAfterInner = $GLOBALS['options_db']['page'] ?? '';
wp_mem_lock_release($outer);

$order = [];
$with = wp_mem_with_lock(['zeta', 'alpha', 'mu'], function () use (&$order) {
    $order = array_keys($GLOBALS['options_db']);
    sort($order);
    return 'ok';
}, ['ttl' => 10, 'now' => 9]);

unset($GLOBALS['wpdb']);
$closed = wp_mem_lock_acquire('alpha', ['ttl' => 10, 'now' => 1]);

echo json_encode([
    'reentered' => is_array($inner) && $inner['depth'] === 2,
    'outerStillOwns' => $outerStillOwns === true,
    'rowKept' => $rowAfterInner !== '',
    'released' => ($GLOBALS['options_db']['page'] ?? '') === '',
    'with' => $with === 'ok',
    'sorted' => $order === ['alpha', 'mu', 'zeta'],
    'locksCleared' => $GLOBALS['options_db'] === [],
    'failClosed' => $closed === false,
    'depthAfterInner' => $depthAfterInner,
]);
`);

    assert.equal(result.reentered, true);
    assert.equal(result.outerStillOwns, true);
    assert.equal(result.rowKept, true);
    assert.equal(result.released, true);
    assert.equal(result.with, true);
    assert.equal(result.sorted, true);
    assert.equal(result.locksCleared, true);
    assert.equal(result.failClosed, true);
});

function waitForFile(path, timeoutMs = 5000) {
    const start = Date.now();
    while (!existsSync(path)) {
        if (Date.now() - start > timeoutMs) {
            throw new Error(`Timed out waiting for ${path}`);
        }
        Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 20);
    }
}

function sharedLockPhpPrelude(storePath) {
    return `
define('ABSPATH', ${JSON.stringify(ROOT + '/')});
function add_action() {}
function wp_cache_delete($k, $g = '') {}
require ${JSON.stringify(ROOT + '/includes/locks.php')};

function wp_mem_lock_store_mutate($fn) {
    $path = ${JSON.stringify(storePath)};
    $fh = fopen($path, 'c+');
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $rows = $raw ? json_decode($raw, true) : [];
    if (!is_array($rows)) {
        $rows = [];
    }
    $result = $fn($rows);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($rows));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

wp_mem_lock_set_test_backend([
    'read' => function ($key) {
        return wp_mem_lock_store_mutate(function (&$rows) use ($key) {
            return $rows[$key] ?? '';
        });
    },
    'insert' => function ($key, $value) {
        return wp_mem_lock_store_mutate(function (&$rows) use ($key, $value) {
            if (isset($rows[$key])) {
                return 0;
            }
            $rows[$key] = (string) $value;
            return 1;
        });
    },
    'cas' => function ($key, $expected, $next) {
        return wp_mem_lock_store_mutate(function (&$rows) use ($key, $expected, $next) {
            if (($rows[$key] ?? null) !== $expected) {
                return false;
            }
            $rows[$key] = (string) $next;
            return true;
        });
    },
    'delete' => function ($key, $expected) {
        return wp_mem_lock_store_mutate(function (&$rows) use ($key, $expected) {
            if (($rows[$key] ?? null) !== $expected) {
                return false;
            }
            unset($rows[$key]);
            return true;
        });
    },
]);
`;
}

test('#600 nested renewal inside reentrant with_lock releases so a second process can acquire', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-lock-'));
    const store = join(dir, 'options.json');
    const ready = join(dir, 'ready.json');
    const done = join(dir, 'done.json');
    writeFileSync(store, '{}');

    const owner = spawn('php', ['-r', `${sharedLockPhpPrelude(store)}
$key = 'wp_mem_qa_nested';
$opts = ['reentrant' => true, 'ttl' => 30, 'now' => 100];
wp_mem_with_lock($key, function () use ($key, $opts) {
    $inner = wp_mem_lock_acquire($key, $opts);
    $inner = wp_mem_lock_renew($inner, ['ttl' => 30, 'now' => 101]);
    wp_mem_lock_release($inner);
}, $opts);
$row = wp_mem_lock_store_mutate(function (&$rows) use ($key) {
    return $rows[$key] ?? '';
});
$held = wp_mem_lock_held_map();
file_put_contents(${JSON.stringify(ready)}, json_encode([
    'row' => $row,
    'depth' => $held[$key]['depth'] ?? 0,
]));
$deadline = microtime(true) + 5;
while (!file_exists(${JSON.stringify(done)}) && microtime(true) < $deadline) {
    usleep(20000);
}
`], { stdio: ['ignore', 'pipe', 'pipe'] });

    waitForFile(ready);
    const afterWrapper = JSON.parse(readFileSync(ready, 'utf8'));

    const challenger = execFileSync('php', ['-r', `${sharedLockPhpPrelude(store)}
$key = 'wp_mem_qa_nested';
$handle = wp_mem_lock_acquire($key, ['ttl' => 30, 'now' => 102]);
echo json_encode([
    'acquired' => is_array($handle),
    'row' => wp_mem_lock_store_mutate(function (&$rows) use ($key) {
        return $rows[$key] ?? '';
    }),
]);
`], { encoding: 'utf8' });
    writeFileSync(done, '1');

    const ownerExit = await new Promise((resolve, reject) => {
        owner.on('error', reject);
        owner.on('close', (code) => resolve(code));
    });
    const second = JSON.parse(challenger);

    assert.equal(ownerExit, 0);
    assert.equal(afterWrapper.row, '');
    assert.equal(afterWrapper.depth, 0);
    assert.equal(second.acquired, true);
    assert.notEqual(second.row, '');
});

test('#600 stale handle from a lost and re-acquired lock cannot release the new hold', () => {
    const result = runLockPhp(`
$wpdb = new WP_Mem_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$first = wp_mem_lock_acquire('stale', ['ttl' => 10, 'now' => 100]);
$old = $first;
$reacquired = wp_mem_lock_acquire('stale', ['ttl' => 10, 'now' => 121]);
wp_mem_lock_release($old);
$stillOwned = is_array($reacquired) ? wp_mem_lock_owns($reacquired) : false;
$rowAfterStale = $GLOBALS['options_db']['stale'] ?? '';
if (is_array($reacquired)) {
    wp_mem_lock_release($reacquired);
}

echo json_encode([
    'first' => is_array($first),
    'reacquired' => is_array($reacquired) && $reacquired['hold'] !== $old['hold'],
    'staleRejected' => $stillOwned === true && $rowAfterStale !== '',
    'released' => ($GLOBALS['options_db']['stale'] ?? '') === '',
]);
`);

    assert.deepEqual(result, {
        first: true,
        reacquired: true,
        staleRejected: true,
        released: true,
    });
});

test('#600 postmeta CAS updates matching rows and serializes first writes', () => {
    const result = runLockPhp(`
$wpdb = new WP_Mem_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$init = wp_mem_meta_cas_int(7, '_rev', null, 1);
$dup = wp_mem_meta_cas_int(7, '_rev', null, 1);
$cas = wp_mem_meta_cas_int(7, '_rev', 1, 2);
$stale = wp_mem_meta_cas_int(7, '_rev', 1, 3);
$blobInit = wp_mem_meta_cas_blob(8, '_blob', null, 'one');
$blobCas = wp_mem_meta_cas_blob(8, '_blob', 'one', 'two');
$blobStale = wp_mem_meta_cas_blob(8, '_blob', 'one', 'three');
$blobCase = wp_mem_meta_cas_blob(8, '_blob', 'TWO', 'four');
$noop = wp_mem_meta_cas_blob(8, '_blob', 'two', 'two');
$wonRace = wp_mem_meta_cas_blob(8, '_blob', 'two', 'winner');
$lostRace = wp_mem_meta_cas_blob(8, '_blob', 'two', 'winner');
$noopAfterChange = wp_mem_meta_cas_blob(8, '_blob', 'two', 'two');

$GLOBALS['postmeta_db'][] = ['post_id' => 9, 'meta_key' => '_dup', 'meta_value' => 'a'];
$GLOBALS['postmeta_db'][] = ['post_id' => 9, 'meta_key' => '_dup', 'meta_value' => 'a'];
$dupRows = wp_mem_meta_cas_blob(9, '_dup', 'a', 'b');

$GLOBALS['postmeta_db'][] = ['post_id' => 10, 'meta_key' => '_null', 'meta_value' => null];
$nullInit = wp_mem_meta_cas_blob(10, '_null', null, 'fresh');
$nullCas = wp_mem_meta_cas_blob(10, '_null', '', 'filled');
$nullRows = array_values(array_filter($GLOBALS['postmeta_db'], fn($row) => (int) $row['post_id'] === 10));

$raceDb = new class extends WP_Mem_Test_Wpdb {
    public function query($q) {
        $sql = $q['sql'];
        if (str_contains($sql, 'INSERT INTO') && str_contains($sql, 'postmeta') && empty($GLOBALS['race_seeded'])) {
            $GLOBALS['race_seeded'] = true;
            $GLOBALS['postmeta_db'][] = [
                'meta_id' => 1,
                'post_id' => 11,
                'meta_key' => '_race',
                'meta_value' => 'other',
            ];
        }
        return parent::query($q);
    }
};
$GLOBALS['wpdb'] = $raceDb;
$race = wp_mem_meta_cas_blob(11, '_race', null, 'mine');
$raceRows = array_values(array_filter($GLOBALS['postmeta_db'], fn($row) => (int) $row['post_id'] === 11));

$winDb = new class extends WP_Mem_Test_Wpdb {
    public function query($q) {
        $result = parent::query($q);
        $sql = $q['sql'];
        if (str_contains($sql, 'INSERT INTO') && str_contains($sql, 'postmeta') && empty($GLOBALS['win_seeded'])) {
            $GLOBALS['win_seeded'] = true;
            $GLOBALS['postmeta_db'][] = [
                'meta_id' => $this->insert_id + 1,
                'post_id' => 12,
                'meta_key' => '_win',
                'meta_value' => 'late',
            ];
        }
        return $result;
    }
};
$GLOBALS['wpdb'] = $winDb;
$win = wp_mem_meta_cas_blob(12, '_win', null, 'first');
$winRows = array_values(array_filter($GLOBALS['postmeta_db'], fn($row) => (int) $row['post_id'] === 12));
$winValues = array_map(fn($row) => $row['meta_value'], $winRows);
sort($winValues);

$backendRows = [];
$GLOBALS['wpdb'] = new WP_Mem_Test_Wpdb();
$GLOBALS['wpdb']->insert_id = 99;
wp_mem_meta_cas_set_test_backend([
    'read' => function ($post_id, $meta_key) use (&$backendRows) {
        return array_values(array_filter($backendRows, fn($row) => (int) $row['post_id'] === (int) $post_id && $row['meta_key'] === $meta_key));
    },
    'insert' => function ($post_id, $meta_key, $value) use (&$backendRows) {
        $meta_id = count($backendRows) + 1;
        $backendRows[] = ['meta_id' => $meta_id, 'post_id' => (int) $post_id, 'meta_key' => $meta_key, 'meta_value' => $value];
        return $meta_id;
    },
    'delete' => function ($post_id, $meta_key, $meta_id) use (&$backendRows) {
        $backendRows = array_values(array_filter($backendRows, fn($row) => (int) $row['meta_id'] !== (int) $meta_id));
        return true;
    },
    'cas' => function () { return false; },
]);
$backendInit = wp_mem_meta_cas_blob(13, '_backend', null, 'stored');

$unknownRows = [];
$unknownReads = 0;
wp_mem_meta_cas_set_test_backend([
    'read' => function () use (&$unknownRows, &$unknownReads) {
        $unknownReads++;
        return $unknownReads < 3 ? [] : $unknownRows;
    },
    'insert' => function () use (&$unknownRows) {
        $unknownRows = [
            ['meta_id' => 4, 'post_id' => 14, 'meta_key' => '_unknown', 'meta_value' => 'kept'],
            ['meta_id' => 5, 'post_id' => 14, 'meta_key' => '_unknown', 'meta_value' => 'mine'],
        ];
        return true;
    },
    'delete' => function ($post_id, $meta_key, $meta_id) use (&$unknownRows) {
        $unknownRows = array_values(array_filter($unknownRows, fn($row) => (int) $row['meta_id'] !== (int) $meta_id));
        return true;
    },
]);
$unknownInit = wp_mem_meta_cas_blob(14, '_unknown', null, 'mine');
$unknownKept = $unknownRows[0]['meta_value'] ?? null;
$unknownCount = count($unknownRows);

$firstIdRows = [];
$firstIdReads = 0;
wp_mem_meta_cas_set_test_backend([
    'read' => function () use (&$firstIdRows, &$firstIdReads) {
        $firstIdReads++;
        return $firstIdReads < 3 ? [] : $firstIdRows;
    },
    'insert' => function () use (&$firstIdRows) {
        $firstIdRows = [
            ['meta_id' => 1, 'post_id' => 15, 'meta_key' => '_first', 'meta_value' => 'kept'],
            ['meta_id' => 2, 'post_id' => 15, 'meta_key' => '_first', 'meta_value' => 'late'],
        ];
        return 1;
    },
    'delete' => function ($post_id, $meta_key, $meta_id) use (&$firstIdRows) {
        $firstIdRows = array_values(array_filter($firstIdRows, fn($row) => (int) $row['meta_id'] !== (int) $meta_id));
        return true;
    },
]);
$firstIdInit = wp_mem_meta_cas_blob(15, '_first', null, 'kept');
$firstIdCount = count($firstIdRows);
$firstIdValues = array_map(fn($row) => $row['meta_value'], $firstIdRows);
sort($firstIdValues);
wp_mem_meta_cas_set_test_backend(null);

echo json_encode([
    'init' => $init === true,
    'dup' => $dup === false,
    'cas' => $cas === true,
    'stale' => $stale === false,
    'rev' => $GLOBALS['postmeta_db'][0]['meta_value'] ?? '',
    'revRows' => count(array_filter($GLOBALS['postmeta_db'], fn($row) => (int) $row['post_id'] === 7)),
    'blobInit' => $blobInit === true,
    'blobCas' => $blobCas === true,
    'blobStale' => $blobStale === false,
    'blobCase' => $blobCase === false,
    'noop' => $noop === true,
    'wonRace' => $wonRace === true,
    'lostRace' => $lostRace === false,
    'noopAfterChange' => $noopAfterChange === false,
    'dupRowsRejected' => $dupRows === false,
    'nullInitRejected' => $nullInit === false,
    'nullCas' => $nullCas === true,
    'nullRowCount' => count($nullRows),
    'nullValue' => $nullRows[0]['meta_value'] ?? null,
    'raceRejected' => $race === false,
    'raceRowCount' => count($raceRows),
    'raceValue' => $raceRows[0]['meta_value'] ?? null,
    'winRejected' => $win === false,
    'winRowCount' => count($winRows),
    'winValues' => $winValues,
    'backendInit' => $backendInit === true,
    'backendValue' => $backendRows[0]['meta_value'] ?? null,
    'unknownRejected' => $unknownInit === false,
    'unknownKept' => $unknownKept === 'kept',
    'unknownCount' => $unknownCount,
    'firstIdRejected' => $firstIdInit === false,
    'firstIdCount' => $firstIdCount,
    'firstIdValues' => $firstIdValues,
]);
`);

    assert.deepEqual(result, {
        init: true,
        dup: true,
        cas: true,
        stale: true,
        rev: '2',
        revRows: 1,
        blobInit: true,
        blobCas: true,
        blobStale: true,
        blobCase: true,
        noop: true,
        wonRace: true,
        lostRace: true,
        noopAfterChange: true,
        dupRowsRejected: true,
        nullInitRejected: true,
        nullCas: true,
        nullRowCount: 1,
        nullValue: 'filled',
        raceRejected: true,
        raceRowCount: 1,
        raceValue: 'other',
        winRejected: true,
        winRowCount: 2,
        winValues: ['first', 'late'],
        backendInit: true,
        backendValue: 'stored',
        unknownRejected: true,
        unknownKept: true,
        unknownCount: 2,
        firstIdRejected: true,
        firstIdCount: 2,
        firstIdValues: ['kept', 'late'],
    });
});
