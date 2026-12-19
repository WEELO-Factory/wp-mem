import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    applyRevokeResult,
    formatSessionTime,
    isValidSessionHandle,
    normalizeSessionList,
    sessionMetadataSummary,
} from '../src/admin/sessions.mjs';

const sessionsPhp = fileURLToPath(new URL('../includes/sessions.php', import.meta.url));
const TEST_SECRET = 'unit-test-hmac-secret-key-350';
const NOW = 1_790_000_000;

function sha256(value) {
    return createHash('sha256').update(value).digest('hex');
}

function runPhp(code, payload) {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            require $argv[1];
            $payload = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
            sessionsPhp,
            JSON.stringify(payload),
        ],
        { encoding: 'utf8' }
    );
    return JSON.parse(output);
}

test('#350 excludes expired sessions, supports legacy integer entries, identifies current browser, and redacts tokens and verifiers', () => {
    const currentToken = 'raw-current-token-ABCDEFGHIJKLMNOPQRSTUVWXYZ12345';
    const otherToken = 'raw-other-token-ZYXWVUTSRQPONMLKJIHGFEDCBA987654';
    const expiredToken = 'raw-expired-token-0123456789abcdef0123456789abcd';
    const currentVerifier = sha256(currentToken);
    const otherVerifier = sha256(otherToken);
    const expiredVerifier = sha256(expiredToken);
    const legacyVerifier = sha256('legacy-int-token-abcdef1234567890');

    const rawSessions = {
        [currentVerifier]: {
            expiration: NOW + 7200,
            login: NOW - 300,
            ip: '203.0.113.10',
            ua: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            token: currentToken,
            verifier: currentVerifier,
            secret_meta: 'must-not-leak',
        },
        [otherVerifier]: {
            expiration: NOW + 3600,
            login: NOW - 1200,
            ip: '198.51.100.42',
            ua: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
            raw_token: otherToken,
        },
        [expiredVerifier]: {
            expiration: NOW - 1,
            login: NOW - 9000,
            ip: '192.0.2.99',
            ua: 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0',
        },
        [legacyVerifier]: NOW + 1800,
    };

    const list = runPhp(
        'echo json_encode(wp_mem_sessions_build_list($payload["userId"], $payload["sessions"], $payload["currentToken"], $payload["now"], $payload["secret"], true));',
        { userId: 7, sessions: rawSessions, currentToken, now: NOW, secret: TEST_SECRET }
    );

    assert.equal(list.callerContext, 'browser');
    assert.equal(list.hasCurrentSession, true);
    assert.equal(list.totalCount, 3);
    assert.equal(list.otherCount, 2);
    assert.equal(list.canRevokeOthers, true);
    assert.equal(list.sessions.length, 3);
    assert.equal(list.sessions[0].isCurrent, true);
    assert.equal(list.sessions[0].id, list.currentSessionId);
    assert.equal(list.sessions[0].deviceLabel, 'Chrome on macOS');
    assert.equal(list.sessions[0].deviceType, 'desktop');
    assert.equal(list.sessions[1].deviceLabel, 'Safari on iPhone');
    assert.equal(list.sessions[1].deviceType, 'mobile');
    assert.equal(list.sessions[2].deviceLabel, 'Unknown device');
    assert.equal(list.sessions[2].loginAt, null);
    assert.equal(list.sessions[2].loginTimestamp, 0);

    for (const item of list.sessions) {
        assert.ok(isValidSessionHandle(item.id), 'Expected non-secret handle format');
    }

    const serialized = JSON.stringify(list);
    for (const secret of [
        currentToken,
        otherToken,
        expiredToken,
        currentVerifier,
        otherVerifier,
        expiredVerifier,
        legacyVerifier,
        'must-not-leak',
        '192.0.2.99',
    ]) {
        assert.ok(!serialized.includes(secret), `Output must not expose ${secret}`);
    }
});

test('#350 handles missing, malformed, and unusual user agents safely without echoing raw headers or tokens', () => {
    const rawToken = 'raw-secret-token-should-never-appear-in-ua-label';
    const verifier = sha256(rawToken);
    const inputs = {
        empty: '',
        nullVal: null,
        whitespace: '   \t\r\n  ',
        script: '<script>alert(1)</script>',
        curl: 'curl/8.7.1',
        custom: 'SyncAgent/2.4.1 (custom build)',
        hexLike: verifier,
        rawTokenInUa: rawToken,
        edgeWin:
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0',
        ipadSafari:
            'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
        firefoxLinux: 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0',
        androidChrome:
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36',
    };

    const parsed = runPhp(
        `
        $out = [];
        foreach ($payload as $key => $ua) {
            $out[$key] = wp_mem_sessions_parse_device($ua);
        }
        echo json_encode($out);
        `,
        inputs
    );

    assert.equal(parsed.empty.label, 'Unknown device');
    assert.equal(parsed.nullVal.label, 'Unknown device');
    assert.equal(parsed.whitespace.label, 'Unknown device');
    assert.equal(parsed.script.label, 'Unknown device');
    assert.equal(parsed.hexLike.label, 'Unknown device');
    assert.equal(parsed.rawTokenInUa.label, 'Unknown device');
    assert.equal(parsed.curl.label, 'curl 8.7.1');
    assert.equal(parsed.custom.label, 'SyncAgent 2.4.1');
    assert.equal(parsed.edgeWin.label, 'Edge on Windows');
    assert.equal(parsed.ipadSafari.label, 'Safari on iPad');
    assert.equal(parsed.ipadSafari.deviceType, 'tablet');
    assert.equal(parsed.firefoxLinux.label, 'Firefox on Linux');
    assert.equal(parsed.androidChrome.label, 'Chrome on Android');
    assert.equal(parsed.androidChrome.deviceType, 'mobile');

    const serialized = JSON.stringify(parsed);
    assert.ok(!serialized.includes('<script>'));
    assert.ok(!serialized.includes(rawToken));
    assert.ok(!serialized.includes(verifier));
});

test('#350 handles non-browser callers and invalid cookies explicitly without misidentifying current sessions', () => {
    const tokenA = 'browser-session-token-A';
    const verifierA = sha256(tokenA);
    const sessions = {
        [verifierA]: {
            expiration: NOW + 3600,
            login: NOW - 100,
            ip: '127.0.0.1',
            ua: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) Chrome/126.0.0.0 Safari/537.36',
        },
    };

    const nonBrowser = runPhp(
        'echo json_encode(wp_mem_sessions_build_list(5, $payload["sessions"], "", $payload["now"], $payload["secret"], false));',
        { sessions, now: NOW, secret: TEST_SECRET }
    );
    assert.equal(nonBrowser.callerContext, 'non-browser');
    assert.equal(nonBrowser.hasCurrentSession, false);
    assert.equal(nonBrowser.currentSessionId, null);
    assert.equal(nonBrowser.canRevokeOthers, false);
    assert.equal(nonBrowser.totalCount, 1);
    assert.equal(nonBrowser.sessions[0].isCurrent, false);

    // A cookie belonging to another user (current_cookie_valid = false) must never mark a session as current.
    const invalidCookie = runPhp(
        'echo json_encode(wp_mem_sessions_build_list(5, $payload["sessions"], $payload["token"], $payload["now"], $payload["secret"], false));',
        { sessions, token: tokenA, now: NOW, secret: TEST_SECRET }
    );
    assert.equal(invalidCookie.callerContext, 'non-browser');
    assert.equal(invalidCookie.hasCurrentSession, false);
    assert.equal(invalidCookie.currentSessionId, null);

    // Calling revoke-others with no browser session and no keepSessionId must be rejected and change nothing.
    const rejectedBulk = runPhp(
        'echo json_encode(wp_mem_sessions_apply_revoke_others(5, $payload["sessions"], "", null, $payload["now"], $payload["secret"], false));',
        { sessions, now: NOW, secret: TEST_SECRET }
    );
    assert.equal(rejectedBulk.ok, false);
    assert.equal(rejectedBulk.httpStatus, 409);
    assert.equal(rejectedBulk.errorCode, 'wp_mem_no_browser_session');
});

test('#350 revokes a single selected session, preserves unrelated sessions, and handles stale, foreign, and malformed handles safely', () => {
    const token1 = 'device-one-token-111111111111111111111';
    const token2 = 'device-two-token-222222222222222222222';
    const token3 = 'device-three-token-3333333333333333333';
    const v1 = sha256(token1);
    const v2 = sha256(token2);
    const v3 = sha256(token3);

    const sessions = {
        [v1]: { expiration: NOW + 7200, login: NOW - 60, ip: '203.0.113.1', ua: 'Mozilla/5.0 (Macintosh) Chrome/126.0.0.0' },
        [v2]: { expiration: NOW + 7200, login: NOW - 120, ip: '203.0.113.2', ua: 'Mozilla/5.0 (iPhone) Version/17.5 Safari/604.1' },
        [v3]: { expiration: NOW + 7200, login: NOW - 180, ip: '203.0.113.3', ua: 'Mozilla/5.0 (X11; Linux x86_64) Firefox/128.0' },
    };

    const result = runPhp(
        `
        $h2_user1 = wp_mem_sessions_handle(1, $payload['v2'], $payload['secret']);
        $h2_user2 = wp_mem_sessions_handle(2, $payload['v2'], $payload['secret']);

        $malformed = wp_mem_sessions_apply_revoke(1, $payload['sessions'], 'not-a-handle', $payload['token1'], $payload['now'], $payload['secret'], true);
        $rawVerifierAttempt = wp_mem_sessions_apply_revoke(1, $payload['sessions'], $payload['v2'], $payload['token1'], $payload['now'], $payload['secret'], true);
        $foreign = wp_mem_sessions_apply_revoke(1, $payload['sessions'], $h2_user2, $payload['token1'], $payload['now'], $payload['secret'], true);
        $revokeOne = wp_mem_sessions_apply_revoke(1, $payload['sessions'], $h2_user1, $payload['token1'], $payload['now'], $payload['secret'], true);
        $retryStale = wp_mem_sessions_apply_revoke(1, $revokeOne['nextSessions'], $h2_user1, $payload['token1'], $payload['now'], $payload['secret'], true);

        echo json_encode([
            'sameVerifierDifferentUsers' => $h2_user1 !== $h2_user2,
            'malformed' => $malformed,
            'rawVerifierAttempt' => $rawVerifierAttempt,
            'foreign' => $foreign,
            'revokeOne' => $revokeOne,
            'retryStale' => $retryStale,
        ]);
        `,
        { sessions, v1, v2, v3, token1, now: NOW, secret: TEST_SECRET }
    );

    assert.equal(result.sameVerifierDifferentUsers, true);
    assert.equal(result.malformed.ok, false);
    assert.equal(result.malformed.httpStatus, 400);
    assert.equal(result.rawVerifierAttempt.ok, false);
    assert.equal(result.rawVerifierAttempt.httpStatus, 400);

    // Foreign handle is a safe no-op leaving all 3 sessions intact.
    assert.equal(result.foreign.ok, true);
    assert.equal(result.foreign.changed, false);
    assert.equal(result.foreign.response.status, 'noop');
    assert.equal(result.foreign.response.revoked, false);
    assert.equal(Object.keys(result.foreign.nextSessions).length, 3);

    // Revoking device 2 removes ONLY v2 and keeps v1 (current) and v3 untouched.
    assert.equal(result.revokeOne.ok, true);
    assert.equal(result.revokeOne.changed, true);
    assert.equal(result.revokeOne.currentSessionEnded, false);
    assert.equal(result.revokeOne.response.status, 'revoked');
    assert.equal(result.revokeOne.response.revokedCount, 1);
    assert.match(result.revokeOne.response.message, /Safari on iPhone/);
    assert.deepEqual(Object.keys(result.revokeOne.nextSessions).sort(), [v1, v3].sort());
    assert.equal(result.revokeOne.response.totalCount, 2);
    assert.equal(result.revokeOne.response.hasCurrentSession, true);

    // Retrying the stale handle is idempotent and changes nothing.
    assert.equal(result.retryStale.ok, true);
    assert.equal(result.retryStale.changed, false);
    assert.equal(result.retryStale.response.status, 'noop');
    assert.equal(result.retryStale.response.revoked, false);
    assert.deepEqual(Object.keys(result.retryStale.nextSessions).sort(), [v1, v3].sort());
});

test('#350 executes bulk revoke-others for browser and non-browser keepSessionId callers and rejects stale or foreign keep targets', () => {
    const token1 = 'bulk-one-token-111111111111111111111';
    const token2 = 'bulk-two-token-222222222222222222222';
    const token3 = 'bulk-three-token-3333333333333333333';
    const v1 = sha256(token1);
    const v2 = sha256(token2);
    const v3 = sha256(token3);

    const sessions = {
        [v1]: { expiration: NOW + 7200, login: NOW - 60, ua: 'Mozilla/5.0 (Macintosh) Chrome/126.0.0.0' },
        [v2]: { expiration: NOW + 7200, login: NOW - 120, ua: 'Mozilla/5.0 (iPhone) Version/17.5 Safari/604.1' },
        [v3]: { expiration: NOW + 7200, login: NOW - 180, ua: 'Mozilla/5.0 (X11; Linux x86_64) Firefox/128.0' },
    };

    const result = runPhp(
        `
        $h1 = wp_mem_sessions_handle(1, $payload['v1'], $payload['secret']);
        $h2 = wp_mem_sessions_handle(1, $payload['v2'], $payload['secret']);
        $foreign = wp_mem_sessions_handle(9, $payload['v1'], $payload['secret']);

        $browserBulk = wp_mem_sessions_apply_revoke_others(1, $payload['sessions'], $payload['token1'], null, $payload['now'], $payload['secret'], true);
        $browserNoop = wp_mem_sessions_apply_revoke_others(1, $browserBulk['nextSessions'], $payload['token1'], null, $payload['now'], $payload['secret'], true);
        $nonBrowserKeep = wp_mem_sessions_apply_revoke_others(1, $payload['sessions'], '', $h2, $payload['now'], $payload['secret'], false);
        $staleKeep = wp_mem_sessions_apply_revoke_others(1, $payload['sessions'], '', $foreign, $payload['now'], $payload['secret'], false);
        $selfRevoke = wp_mem_sessions_apply_revoke(1, $browserBulk['nextSessions'], $h1, $payload['token1'], $payload['now'], $payload['secret'], true);

        echo json_encode([
            'browserBulk' => $browserBulk,
            'browserNoop' => $browserNoop,
            'nonBrowserKeep' => $nonBrowserKeep,
            'staleKeep' => $staleKeep,
            'selfRevoke' => $selfRevoke,
        ]);
        `,
        { sessions, v1, v2, v3, token1, now: NOW, secret: TEST_SECRET }
    );

    assert.equal(result.browserBulk.ok, true);
    assert.equal(result.browserBulk.changed, true);
    assert.equal(result.browserBulk.usedCurrentBrowserSession, true);
    assert.equal(result.browserBulk.response.revokedCount, 2);
    assert.deepEqual(Object.keys(result.browserBulk.nextSessions), [v1]);

    // Second bulk revoke with only current session left is a safe no-op.
    assert.equal(result.browserNoop.ok, true);
    assert.equal(result.browserNoop.changed, false);
    assert.equal(result.browserNoop.response.status, 'noop');
    assert.equal(result.browserNoop.response.revokedCount, 0);
    assert.deepEqual(Object.keys(result.browserNoop.nextSessions), [v1]);

    // Non-browser caller supplying explicit keepSessionId keeps ONLY v2.
    assert.equal(result.nonBrowserKeep.ok, true);
    assert.equal(result.nonBrowserKeep.changed, true);
    assert.equal(result.nonBrowserKeep.response.revokedCount, 2);
    assert.deepEqual(Object.keys(result.nonBrowserKeep.nextSessions), [v2]);

    // Foreign/stale keepSessionId is rejected with 409 and changes nothing.
    assert.equal(result.staleKeep.ok, false);
    assert.equal(result.staleKeep.httpStatus, 409);
    assert.equal(result.staleKeep.errorCode, 'wp_mem_session_not_found');

    // Revoking the current browser session explicitly marks currentSessionEnded.
    assert.equal(result.selfRevoke.ok, true);
    assert.equal(result.selfRevoke.currentSessionEnded, true);
    assert.equal(result.selfRevoke.response.currentSessionEnded, true);
    assert.equal(result.selfRevoke.response.totalCount, 0);
});

test('#350 reports a failed write, scopes the insert guard and removes it before retrying', () => {
    const result = runPhp(`
        class WP_Error {
            public function __construct(public $code, $message, $data) {}
        }
        function __($text) { return $text; }
        function add_filter($hook, $fn) { $GLOBALS['guard'] = $fn; }
        function remove_filter($hook, $fn) { unset($GLOBALS['guard']); }
        function wp_slash($value) { return $value; }
        function wp_cache_delete() {}
        function update_user_meta($id, $key, $next, $previous) {
            $guard = $GLOBALS['guard'];
            if ($guard(null, $id, $key) !== false || $guard(null, $id + 1, $key) !== null ||
                $guard(null, $id, 'other') !== null) throw new Exception('Guard scope');
            if ($previous !== $GLOBALS['stored'] || $GLOBALS['blocked']) return false;
            $GLOBALS['stored'] = $next;
            return true;
        }
        function get_user_meta() { return $GLOBALS['stored']; }
        $stored = $original = ['one' => ['expiration' => 9999999999]];
        $change = ['ok' => true, 'changed' => true, 'currentSessionEnded' => true,
            'nextSessions' => [], 'response' => ['revoked' => true]];
        $blocked = true;
        $failure = wp_mem_sessions_commit_change(1, $original, $change);
        $blocked = false;
        $clean = !isset($guard);
        $retry = wp_mem_sessions_commit_change(1, $original, $change);
        echo json_encode([$failure->code, $clean, $retry['revoked'], $stored, isset($guard)]);
    `, {});
    assert.deepEqual(result, ['wp_mem_session_write_failed', true, true, [], false]);
});

test('#350 frontend session helpers normalize responses, format metadata, and produce clear notice states', () => {
    const validHandle = 'sess_0123456789abcdef01234567';
    assert.equal(isValidSessionHandle(validHandle), true);
    assert.equal(isValidSessionHandle('sess_short'), false);
    assert.equal(isValidSessionHandle('not-a-handle'), false);

    const normalized = normalizeSessionList({
        callerContext: 'browser',
        hasCurrentSession: true,
        sessions: [
            {
                id: validHandle,
                isCurrent: true,
                deviceLabel: 'Chrome on macOS',
                browser: 'Chrome',
                platform: 'macOS',
                deviceType: 'desktop',
                ip: '203.0.113.10',
                loginAt: '2026-12-19T05:00:00Z',
                loginTimestamp: 1797656400,
                expiresAt: '2026-12-21T05:00:00Z',
                expiresTimestamp: 1797829200,
            },
            { id: 'invalid-entry', deviceLabel: 'Dropped' },
        ],
    });
    assert.equal(normalized.totalCount, 1);
    assert.equal(normalized.hasCurrentSession, true);
    assert.equal(normalized.currentSessionId, validHandle);
    assert.equal(normalized.canRevokeOthers, false);

    assert.equal(formatSessionTime('2026-12-19T05:00:00Z'), '2026-12-19 05:00:00 UTC');
    assert.equal(formatSessionTime('invalid'), 'Unknown time');
    assert.equal(
        sessionMetadataSummary(normalized.sessions[0]),
        'Signed in 2026-12-19 05:00:00 UTC · Expires 2026-12-21 05:00:00 UTC · IP 203.0.113.10'
    );

    const revokedOutcome = applyRevokeResult({
        revoked: true,
        revokedCount: 1,
        currentSessionEnded: false,
        message: 'Ended session for Safari on iPhone.',
        hasCurrentSession: true,
        sessions: normalized.sessions,
    });
    assert.equal(revokedOutcome.noticeStatus, 'success');
    assert.equal(revokedOutcome.noticeMessage, 'Ended session for Safari on iPhone.');

    const noopOutcome = applyRevokeResult({
        revoked: false,
        revokedCount: 0,
        currentSessionEnded: false,
        message: 'Already ended.',
        hasCurrentSession: true,
        sessions: normalized.sessions,
    });
    assert.equal(noopOutcome.noticeStatus, 'info');

    const selfOutcome = applyRevokeResult({
        revoked: true,
        revokedCount: 1,
        currentSessionEnded: true,
        sessions: [],
    });
    assert.equal(selfOutcome.noticeStatus, 'warning');
    assert.equal(selfOutcome.currentSessionEnded, true);
});
