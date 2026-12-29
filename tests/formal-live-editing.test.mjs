import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { openLiveSession } from '../src/admin/sharing-live.mjs';
import {
    FIXED_PROTOCOL,
    ORIGINAL_PROTOCOL,
    buildScenarios,
    runModelCheck,
} from './formal/live-editing-model.mjs';

function createStubWindow() {
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const ticks = [];
    const listeners = new Map();
    const stubWindow = {
        setTimeout(cb) {
            ticks.push(cb);
            return ticks.length;
        },
        clearTimeout() {},
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        dispatch(type) {
            for (const fn of listeners.get(type) || []) fn();
        },
    };
    const stubDocument = { hidden: false };
    globalThis.window = stubWindow;
    globalThis.document = stubDocument;
    return {
        ticks,
        stubWindow,
        stubDocument,
        restore() {
            globalThis.window = prevWindow;
            globalThis.document = prevDocument;
        },
    };
}

test('#472 formal model detects composing-mid-request, lock-expiry, and content-hash ABA counterexamples on pre-fix protocol', () => {
    const scenarios = buildScenarios();

    const composeAck = runModelCheck(scenarios.composingMidRequest, ORIGINAL_PROTOCOL);
    assert.equal(composeAck.ok, false);
    assert.equal(composeAck.violation?.invariant, 'NoOrphanedPendingOnComposingAck');
    assert.ok(composeAck.violation.trace.length > 0);

    const composeCorrupt = runModelCheck(scenarios.composingMidRequestEndToEndCorruption, ORIGINAL_PROTOCOL);
    assert.equal(composeCorrupt.ok, false);
    assert.equal(composeCorrupt.violation?.invariant, 'NoTextDuplicationOrCorruption');
    assert.match(composeCorrupt.violation.detail, /Team Team Plan!/);

    const lockToctou = runModelCheck(scenarios.lockExpiryStaleToctou, ORIGINAL_PROTOCOL);
    assert.equal(lockToctou.ok, false);
    assert.equal(lockToctou.violation?.invariant, 'NoWrongLockRelease');

    const lockWriteLoss = runModelCheck(scenarios.lockExpirySilentWriteLoss, ORIGINAL_PROTOCOL);
    assert.equal(lockWriteLoss.ok, false);
    assert.equal(lockWriteLoss.violation?.invariant, 'NoSilentServerWriteLoss');

    const lockSlowWriter = runModelCheck(scenarios.lockExpirySlowWriter, ORIGINAL_PROTOCOL);
    assert.equal(lockSlowWriter.ok, false);
    assert.equal(lockSlowWriter.violation?.invariant, 'NoDualLockOwnership');

    const aba = runModelCheck(scenarios.contentHashAba, ORIGINAL_PROTOCOL);
    assert.equal(aba.ok, false);
    assert.equal(aba.violation?.invariant, 'EventualConvergence');
});

test('#472 formal model verifies fixed live collaborative editing protocol with zero invariant violations', () => {
    const scenarios = buildScenarios();
    const checked = [
        scenarios.composingMidRequest,
        scenarios.composingMidRequestEndToEndCorruption,
        scenarios.lockExpiryStaleToctou,
        scenarios.lockExpirySlowWriter,
        scenarios.contentHashAba,
        scenarios.combinedDisjointOtAndReconnect,
        scenarios.conflictingOverlappingEdits,
        scenarios.ackWindowEvictionBoundary(2),
    ];

    for (const scenario of checked) {
        const result = runModelCheck(scenario, FIXED_PROTOCOL);
        assert.equal(
            result.ok,
            true,
            `Expected zero violations for ${scenario.name}, got ${result.violation?.invariant}: ${result.violation?.detail}`,
        );
        assert.equal(result.truncated, false, `State space truncated for ${scenario.name}`);
        assert.equal(result.violation, null);
        assert.ok(result.statesExplored > 0);
    }
});

test('#472 formal model characterizes bounded _wp_mem_live_acks eviction boundary on dropped replies', () => {
    const scenarios = buildScenarios();

    const withinWindow = runModelCheck(scenarios.ackWindowEvictionBoundary(2), FIXED_PROTOCOL);
    assert.equal(withinWindow.ok, true, 'When intervening commits fit inside the ack window, retry is idempotent and safe.');

    const evicted = runModelCheck(scenarios.ackWindowEvictionBoundary(1), FIXED_PROTOCOL);
    assert.equal(evicted.ok, false, 'When intervening commits exceed the ack window while a reply is lost, the model reproduces the bounded-window eviction counterexample.');
    assert.equal(evicted.violation?.invariant, 'NoTextDuplicationOrCorruption');
});

test('#472 openLiveSession buffers response received while composing mid-request without dropping ack or duplicating text', async () => {
    const env = createStubWindow();
    try {
        let serverBlocks = [
            { id: 'b1', kind: 'p', label: 'Paragraph', text: 'Plan' },
            { id: 'b2', kind: 'p', label: 'Paragraph', text: 'Notes' },
        ];
        let version = 'v0';
        const acks = [];
        const ACK_WINDOW = 1;
        let postCount = 0;
        let holdPostResolve = null;

        const app = {
            config: { userId: 1 },
            api(_path, { method, data } = {}) {
                if (method === 'POST') {
                    postCount += 1;
                    const op = data.operation;
                    if (!acks.includes(op) && data.version === version) {
                        serverBlocks = serverBlocks.map((b) =>
                            Object.hasOwn(data.changes, b.id) ? { ...b, text: data.changes[b.id] } : b
                        );
                        version = `v${postCount}`;
                        acks.push(op);
                        while (acks.length > ACK_WINDOW) acks.shift();
                    }
                    const payload = {
                        version,
                        revision: postCount,
                        blocks: serverBlocks.map((b) => ({ ...b })),
                        unsupportedBlocks: [],
                        accepted: acks.includes(op),
                    };
                    if (postCount === 1) {
                        return new Promise((resolve) => {
                            holdPostResolve = () => resolve(payload);
                        });
                    }
                    return Promise.resolve(payload);
                }
                return Promise.resolve({
                    version,
                    revision: postCount,
                    blocks: serverBlocks.map((b) => ({ ...b })),
                    unsupportedBlocks: [],
                    accepted: false,
                });
            },
        };

        let renderCalls = 0;
        let latest = null;
        const session = openLiveSession(app, 42, (snap) => {
            renderCalls += 1;
            latest = snap;
        });
        await session.ready;
        assert.equal(latest.blocks[0].text, 'Plan');

        // Edit b1 and kick off POST #1 (held in flight).
        session.edit('b1', 'Team Plan');
        const syncPromise = env.ticks.shift()();
        assert.equal(postCount, 1);
        assert.equal(typeof holdPostResolve, 'function');

        session.compose(true);
        session.edit('b1', 'Team Plan!');
        const rendersBeforeResolve = renderCalls;

        // Server reply for POST #1 (accepted=true) arrives mid-composition.
        holdPostResolve();
        await syncPromise;

        assert.equal(renderCalls, rendersBeforeResolve, 'Active IME textarea must NOT be disrupted while composing is true. User begins IME composition and types \'!\' while POST #1 is still in flight.');

        serverBlocks = serverBlocks.map((b) => (b.id === 'b2' ? { ...b, text: 'Notes updated' } : b));
        version = 'v-other';
        acks.push('u2:other-op');
        while (acks.length > ACK_WINDOW) acks.shift();

        session.compose(false);
        assert.equal(latest.blocks.find((b) => b.id === 'b1').text, 'Team Plan!');
        assert.equal(latest.status, 'Saving…');

        await env.ticks.shift()();
        await env.ticks.shift()();
        assert.equal(serverBlocks.find((b) => b.id === 'b1').text, 'Team Plan!');
        assert.equal(latest.blocks.find((b) => b.id === 'b1').text, 'Team Plan!');
        assert.equal(latest.blocks.find((b) => b.id === 'b2').text, 'Notes updated');
        assert.equal(session.dirty(), false);
        assert.equal(latest.status, 'Up to date');
        session.close();
    } finally {
        env.restore();
    }
});

test('#472 openLiveSession reflects remote revert when server content hash returns to snapshot version (ABA)', async () => {
    const env = createStubWindow();
    try {
        let content = 'Draft';
        const versionFor = (text) => `hash:${text}`;
        const acks = new Set();
        let dropNextReply = true;
        let postsSeen = 0;

        const app = {
            config: { userId: 1 },
            async api(_path, { method, data } = {}) {
                if (method === 'POST') {
                    postsSeen += 1;
                    const op = data.operation;
                    if (!acks.has(op) && data.version === versionFor(content)) {
                        acks.add(op);
                        content = data.changes.b1;
                        if (dropNextReply) {
                            dropNextReply = false;
                            throw new Error('Dropped reply');
                        }
                    }
                    return {
                        version: versionFor(content),
                        revision: postsSeen,
                        blocks: [{ id: 'b1', kind: 'p', label: 'Paragraph', text: content }],
                        unsupportedBlocks: [],
                        accepted: acks.has(op),
                    };
                }
                return {
                    version: versionFor(content),
                    revision: postsSeen,
                    blocks: [{ id: 'b1', kind: 'p', label: 'Paragraph', text: content }],
                    unsupportedBlocks: [],
                    accepted: false,
                };
            },
        };

        let latest = null;
        const session = openLiveSession(app, 42, (snap) => {
            latest = snap;
        });
        await session.ready;

        // Client 1 changes 'Draft' -> 'Edited'; server commits it, reply drops.
        session.edit('b1', 'Edited');
        await env.ticks.shift()();
        assert.equal(content, 'Edited');
        assert.equal(session.dirty(), true);

        content = 'Draft';

        // Client 1 retries its pending op and gets { version: 'hash:Draft', blocks: ['Draft'], accepted: true }.
        await env.ticks.shift()();
        assert.equal(latest.blocks[0].text, 'Draft', 'Client 2 intentionally reverts \'Edited\' -> \'Draft\' (hash returns to hash:Draft === snapshot.version!).');
        assert.equal(session.dirty(), false);

        await env.ticks.shift()();
        assert.equal(content, 'Draft');
        assert.equal(latest.blocks[0].text, 'Draft');
        session.close();
    } finally {
        env.restore();
    }
});

test('#472 PHP live writer lock uses atomic CAS on expired locks, verifies ownership before write, and releases conditionally', () => {
    const source = fileURLToPath(new URL('../includes/sharing-live.php', import.meta.url));
    const output = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            function add_action() {}
            function __($s) { return $s; }
            class WP_Error {
                public $code; public $message; public $data;
                public function __construct($c, $m = '', $d = []) { $this->code = $c; $this->message = $m; $this->data = $d; }
            }
            function is_wp_error($v) { return $v instanceof WP_Error; }
            function absint($v) { return abs((int) $v); }
            if (!class_exists('WP_REST_Response')) {
            class WP_REST_Response implements ArrayAccess, JsonSerializable {
                private $data;
                public function __construct($data = null, $status = 200) { $this->data = $data; }
                public function get_data() { return $this->data; }
                public function jsonSerialize(): mixed { return $this->data; }
                public function offsetExists($offset): bool { return is_array($this->data) && array_key_exists($offset, $this->data); }
                public function offsetGet($offset): mixed { return $this->data[$offset]; }
                public function offsetSet($offset, $value): void { $this->data[$offset] = $value; }
                public function offsetUnset($offset): void { unset($this->data[$offset]); }
            }
        }
        function rest_ensure_response($value) {
            if ((class_exists('WP_Error') && $value instanceof WP_Error) || $value instanceof WP_REST_Response) { return $value; }
            return new WP_REST_Response($value);
        }
            function wp_slash($v) { return $v; }
            function wp_cache_delete($k, $g = '') {}
            function clean_post_cache($id) {}
            function get_current_user_id() { return 1; }
            function wp_mem_sharing_can($id, $cap) { return true; }
            function wp_mem_sharing_get_active_presence($id) { return []; }
            function wp_mem_sharing_forbidden() { return new WP_Error('forbidden', '', ['status' => 403]); }
            function parse_blocks($content) {
                return [[
                    'blockName' => 'core/paragraph',
                    'attrs' => ['wpMemBlockId' => 'b1'],
                    'innerBlocks' => [],
                    'innerHTML' => $content,
                    'innerContent' => [$content],
                ]];
            }
            function serialize_blocks($blocks) { return $blocks[0]['innerHTML']; }

            $GLOBALS['options_db'] = [];
            if (!class_exists('WP_Post')) {
                class WP_Post {
                    public $ID;
                    public $post_type;
                    public $post_status;
                    public $post_content;
                    public function __construct($props) {
                        foreach ((array) $props as $key => $value) { $this->$key = $value; }
                    }
                }
            }
            $GLOBALS['post'] = new WP_Post(['ID' => 9, 'post_type' => 'page', 'post_status' => 'private', 'post_content' => '<p>Start</p>']);
            $GLOBALS['meta'] = [];
            $GLOBALS['writes'] = 0;

            class MockWpdb {
                public $options = 'wp_options';
                public function prepare($sql, ...$args) {
                    return ['sql' => $sql, 'args' => $args];
                }
                public function get_var($q) {
                    $name = $q['args'][0];
                    return $GLOBALS['options_db'][$name] ?? null;
                }
                public function query($q) {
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

            function add_option($k, $v, $dep = '', $auto = false) {
                if (array_key_exists($k, $GLOBALS['options_db'])) return false;
                $GLOBALS['options_db'][$k] = (string) $v;
                return true;
            }
            function get_option($k, $default = false) {
                return $GLOBALS['options_db'][$k] ?? $default;
            }
            function delete_option($k) { unset($GLOBALS['options_db'][$k]); }
            function get_post($id) { return $GLOBALS['post']; }
            function get_post_meta($id, $k, $single = false) { return $GLOBALS['meta'][$id][$k] ?? ''; }
            function update_post_meta($id, $k, $v) { $GLOBALS['meta'][$id][$k] = $v; }
            function wp_update_post($data, $wp_error = false) {
                $GLOBALS['writes']++;
                $GLOBALS['post']->post_content = $data['post_content'];
                return $data['ID'];
            }

            require dirname($argv[1]) . '/locks.php';
            require $argv[1];

            $lock = 'wp_mem_live_lock_9';
            // 1. Fresh lock cannot be stolen.
            $first = wp_mem_lock_acquire($lock, ['ttl' => 60, 'now' => 1000]);
            $contenderFresh = wp_mem_lock_acquire($lock, ['ttl' => 60, 'now' => 1030]);

            // 2. Active owner can atomically renew its lease; stolen holder cannot renew or release winner lock.
            $renewedFirst = wp_mem_lock_renew($first, ['ttl' => 60, 'now' => 1000]);
            $winner = wp_mem_lock_acquire($lock, ['ttl' => 60, 'now' => 1121]);
            $firstStillOwns = wp_mem_lock_owns($renewedFirst);
            $firstRenewAfterSteal = wp_mem_lock_renew($renewedFirst, ['ttl' => 60, 'now' => 1122]);
            $winnerOwns = wp_mem_lock_owns($winner);
            wp_mem_lock_release($renewedFirst); // Must be a no-op!
            $winnerOwnsAfterStaleRelease = wp_mem_lock_owns($winner);
            wp_mem_lock_release($winner);
            $emptyAfterWinnerRelease = wp_mem_lock_read_value($lock);

            // 3. Legacy numeric stale timestamp is also safely CAS-replaced.
            $GLOBALS['options_db'][$lock] = '100';
            $legacySteal = wp_mem_lock_acquire($lock, ['ttl' => 60, 'now' => 200]);
            wp_mem_lock_release($legacySteal);

            // 4. Normal session write cleanly initializes _wp_mem_live_acks without an empty string entry.
            $req = new class([
                'id' => 9,
                'operation' => 'op-clean-ack-1234',
                'version' => hash('sha256', '<p>Start</p>'),
                'changes' => ['b1' => 'Updated'],
            ]) extends ArrayObject {
                public function get_method() { return 'POST'; }
                public function get_param($k) { return $this[$k] ?? null; }
            };
            $res = wp_mem_live_session($req);

            echo json_encode([
                'firstAcquired' => is_array($first) && str_starts_with($first['value'], '1060:'),
                'renewedSameSecond' => is_array($renewedFirst) && str_starts_with($renewedFirst['value'], '1060:') && $renewedFirst['value'] !== $first['value'],
                'contenderFreshBlocked' => $contenderFresh === false,
                'winnerStoleExpired' => is_array($winner) && str_starts_with($winner['value'], '1181:') && $winner['value'] !== $renewedFirst['value'],
                'firstLostOwnership' => $firstStillOwns === false,
                'firstRenewAfterStealBlocked' => $firstRenewAfterSteal === false,
                'winnerOwns' => $winnerOwns === true,
                'winnerSurvivesStaleRelease' => $winnerOwnsAfterStaleRelease === true,
                'emptyAfterWinnerRelease' => $emptyAfterWinnerRelease === '',
                'legacyStealOk' => is_array($legacySteal) && str_starts_with($legacySteal['value'], '260:'),
                'sessionAccepted' => $res['accepted'] === true,
                'acks' => $GLOBALS['meta'][9]['_wp_mem_live_acks'],
            ]);
            `,
            source,
        ],
        { encoding: 'utf8' },
    );

    const r = JSON.parse(output);
    assert.equal(r.firstAcquired, true);
    assert.equal(r.renewedSameSecond, true);
    assert.equal(r.contenderFreshBlocked, true);
    assert.equal(r.winnerStoleExpired, true);
    assert.equal(r.firstLostOwnership, true);
    assert.equal(r.firstRenewAfterStealBlocked, true);
    assert.equal(r.winnerOwns, true);
    assert.equal(r.winnerSurvivesStaleRelease, true);
    assert.equal(r.emptyAfterWinnerRelease, true);
    assert.equal(r.legacyStealOk, true);
    assert.equal(r.sessionAccepted, true);
    assert.deepEqual(r.acks, ['1:op-clean-ack-1234']);
});
