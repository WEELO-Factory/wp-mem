import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const moduleFile = fileURLToPath(new URL('../includes/two-factor.php', import.meta.url));

function callPhp(fn, ...args) {
    const output = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        require $argv[1];
        $args = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        echo json_encode(($argv[2])(...$args), JSON_THROW_ON_ERROR);
    `, moduleFile, fn], { input: JSON.stringify(args), encoding: 'utf8' });
    return JSON.parse(output);
}

test('#349 enrollment requires proof of possession, succeeds once, and rejects wrong or expired proof', () => {
    const start = callPhp('wp_mem_two_factor_enrollment_transition', {}, {
        action: 'start',
        userId: 7,
        provider: 'Two_Factor_Totp',
        challengeId: 'enroll-1',
        now: 1000,
        ttl: 300,
        maxAttempts: 3,
    });
    assert.equal(start.ok, true);
    assert.equal(start.state.status, 'pending');
    assert.equal(start.state.enabled, false);
    assert.equal(start.state.pending.expiresAt, 1300);

    // Wrong proof leaves protection disabled and increments attempt count.
    const wrong = callPhp('wp_mem_two_factor_enrollment_transition', start.state, {
        action: 'verify',
        userId: 7,
        challengeId: 'enroll-1',
        proofValid: false,
        now: 1020,
    });
    assert.equal(wrong.ok, false);
    assert.equal(wrong.reason, 'invalid_proof');
    assert.equal(wrong.state.enabled, false);
    assert.equal(wrong.state.pending.attempts, 1);

    // Expired proof fails and leaves protection disabled.
    const expired = callPhp('wp_mem_two_factor_enrollment_transition', wrong.state, {
        action: 'verify',
        userId: 7,
        challengeId: 'enroll-1',
        proofValid: true,
        now: 1300,
    });
    assert.equal(expired.ok, false);
    assert.equal(expired.reason, 'challenge_expired');
    assert.equal(expired.state.enabled, false);
    assert.equal(expired.state.pending, null);

    // Valid proof within lifetime enables protection exactly once.
    const verified = callPhp('wp_mem_two_factor_enrollment_transition', wrong.state, {
        action: 'verify',
        userId: 7,
        challengeId: 'enroll-1',
        proofValid: true,
        now: 1299,
    });
    assert.equal(verified.ok, true);
    assert.equal(verified.reason, 'enrolled');
    assert.equal(verified.state.status, 'enabled');
    assert.equal(verified.state.enabled, true);
    assert.equal(verified.state.provider, 'Two_Factor_Totp');
    assert.equal(verified.state.pending, null);

    // Replaying the same enrollment challenge is rejected.
    const replay = callPhp('wp_mem_two_factor_enrollment_transition', verified.state, {
        action: 'verify',
        userId: 7,
        challengeId: 'enroll-1',
        proofValid: true,
        now: 1299,
    });
    assert.equal(replay.ok, false);
    assert.equal(replay.reason, 'challenge_reused');
});

test('#349 cancelled or attempt-exhausted enrollment leaves protection disabled', () => {
    const start = callPhp('wp_mem_two_factor_enrollment_transition', {}, {
        action: 'start',
        userId: 9,
        provider: 'Two_Factor_Totp',
        challengeId: 'enroll-cancel',
        now: 2000,
        ttl: 300,
        maxAttempts: 2,
    });
    assert.equal(start.ok, true);

    const cancelled = callPhp('wp_mem_two_factor_enrollment_transition', start.state, {
        action: 'cancel',
        userId: 9,
        now: 2010,
    });
    assert.equal(cancelled.ok, true);
    assert.equal(cancelled.reason, 'cancelled');
    assert.equal(cancelled.state.enabled, false);
    assert.equal(cancelled.state.pending, null);

    // Verification after cancellation cannot succeed.
    const afterCancel = callPhp('wp_mem_two_factor_enrollment_transition', cancelled.state, {
        action: 'verify',
        userId: 9,
        challengeId: 'enroll-cancel',
        proofValid: true,
        now: 2020,
    });
    assert.equal(afterCancel.ok, false);
    assert.equal(afterCancel.reason, 'no_pending_enrollment');
    assert.equal(afterCancel.state.enabled, false);

    // Exhausting attempt limit locks the pending enrollment even if a valid code follows.
    const fail1 = callPhp('wp_mem_two_factor_enrollment_transition', start.state, {
        action: 'verify', userId: 9, challengeId: 'enroll-cancel', proofValid: false, now: 2010,
    });
    assert.equal(fail1.reason, 'invalid_proof');
    const fail2 = callPhp('wp_mem_two_factor_enrollment_transition', fail1.state, {
        action: 'verify', userId: 9, challengeId: 'enroll-cancel', proofValid: false, now: 2020,
    });
    assert.equal(fail2.ok, false);
    assert.equal(fail2.reason, 'attempt_limit_exceeded');
    assert.equal(fail2.state.status, 'locked');
    assert.equal(fail2.state.enabled, false);

    const afterLock = callPhp('wp_mem_two_factor_enrollment_transition', fail2.state, {
        action: 'verify', userId: 9, challengeId: 'enroll-cancel', proofValid: true, now: 2030,
    });
    assert.equal(afterLock.ok, false);
    assert.equal(afterLock.reason, 'attempt_limit_exceeded');
    assert.equal(afterLock.state.enabled, false);
});

test('#349 challenge lifetime, rate-limit backoff, attempt limits and single-use replay with controlled time', () => {
    const challenge = {
        userId: 12,
        issuedAt: 5000,
        expiresAt: 5600,
        attempts: 0,
        maxAttempts: 3,
        baseBackoff: 2,
        maxBackoff: 60,
        consumed: false,
        lastUsedStep: 100,
        providerAvailable: true,
    };

    // Wrong code records attempt 1 and sets backoff (2 * 2^1 = 4s).
    const miss1 = callPhp('wp_mem_two_factor_evaluate_challenge', challenge, {
        userId: 12, now: 5010, codeValid: false,
    });
    assert.equal(miss1.allowed, false);
    assert.equal(miss1.reason, 'invalid_code');
    assert.equal(miss1.challenge.attempts, 1);

    // Immediate retry before backoff elapses is rate-limited without consuming another attempt.
    const throttled = callPhp('wp_mem_two_factor_evaluate_challenge', miss1.challenge, {
        userId: 12, now: 5012, codeValid: true, timeStep: 101,
    });
    assert.equal(throttled.allowed, false);
    assert.equal(throttled.reason, 'rate_limited');
    assert.equal(throttled.retryAfter, 2);
    assert.equal(throttled.challenge.attempts, 1);

    // Replaying an already-used TOTP time step is rejected even after backoff.
    const oldStep = callPhp('wp_mem_two_factor_evaluate_challenge', miss1.challenge, {
        userId: 12, now: 5014, codeValid: true, timeStep: 100,
    });
    assert.equal(oldStep.allowed, false);
    assert.equal(oldStep.reason, 'code_reused');

    // Valid code with a newer time step after backoff succeeds exactly once.
    const pass = callPhp('wp_mem_two_factor_evaluate_challenge', miss1.challenge, {
        userId: 12, now: 5014, codeValid: true, timeStep: 101,
    });
    assert.equal(pass.allowed, true);
    assert.equal(pass.reason, 'verified');
    assert.equal(pass.challenge.consumed, true);
    assert.equal(pass.challenge.lastUsedStep, 101);

    // Reusing the same consumed challenge is rejected.
    const replay = callPhp('wp_mem_two_factor_evaluate_challenge', pass.challenge, {
        userId: 12, now: 5020, codeValid: true, timeStep: 102,
    });
    assert.equal(replay.allowed, false);
    assert.equal(replay.reason, 'challenge_reused');

    // Expired challenge at or past expiresAt is rejected.
    const expired = callPhp('wp_mem_two_factor_evaluate_challenge', challenge, {
        userId: 12, now: 5600, codeValid: true, timeStep: 105,
    });
    assert.equal(expired.allowed, false);
    assert.equal(expired.reason, 'challenge_expired');

    // Exceeding max attempts locks the challenge.
    const miss2 = callPhp('wp_mem_two_factor_evaluate_challenge', miss1.challenge, {
        userId: 12, now: 5020, codeValid: false,
    });
    assert.equal(miss2.reason, 'invalid_code');
    const miss3 = callPhp('wp_mem_two_factor_evaluate_challenge', miss2.challenge, {
        userId: 12, now: 5040, codeValid: false,
    });
    assert.equal(miss3.allowed, false);
    assert.equal(miss3.reason, 'attempt_limit_exceeded');
    const lockedOut = callPhp('wp_mem_two_factor_evaluate_challenge', miss3.challenge, {
        userId: 12, now: 5100, codeValid: true, timeStep: 104,
    });
    assert.equal(lockedOut.allowed, false);
    assert.equal(lockedOut.reason, 'attempt_limit_exceeded');
});

test('#349 recovery codes succeed once, reject replay, and enforce user isolation', () => {
    const hash1 = callPhp('wp_mem_two_factor_hash_recovery_code', '11112222', 'user-4');
    const hash2 = callPhp('wp_mem_two_factor_hash_recovery_code', '33334444', 'user-4');
    const initial = {
        userId: 4,
        hashes: [hash1, hash2],
        usedCount: 0,
        providerAvailable: true,
        salt: 'user-4',
    };

    // Another user cannot consume user 4's recovery code.
    const otherUser = callPhp('wp_mem_two_factor_consume_recovery_code', initial, {
        userId: 5, code: '1111 2222',
    });
    assert.equal(otherUser.allowed, false);
    assert.equal(otherUser.reason, 'user_mismatch');
    assert.equal(otherUser.remaining, 2);

    // Wrong code leaves remaining count intact.
    const wrong = callPhp('wp_mem_two_factor_consume_recovery_code', initial, {
        userId: 4, code: '99999999',
    });
    assert.equal(wrong.allowed, false);
    assert.equal(wrong.reason, 'invalid_recovery_code');
    assert.equal(wrong.remaining, 2);

    // Valid code (with whitespace/hyphen normalization) succeeds once and is removed.
    const first = callPhp('wp_mem_two_factor_consume_recovery_code', initial, {
        userId: 4, code: '1111-2222',
    });
    assert.equal(first.allowed, true);
    assert.equal(first.reason, 'recovered');
    assert.equal(first.remaining, 1);
    assert.equal(first.state.usedCount, 1);

    // Replaying the consumed recovery code fails.
    const replay = callPhp('wp_mem_two_factor_consume_recovery_code', first.state, {
        userId: 4, code: '11112222',
    });
    assert.equal(replay.allowed, false);
    assert.equal(replay.reason, 'invalid_recovery_code');
    assert.equal(replay.remaining, 1);

    // The remaining unused code still works.
    const second = callPhp('wp_mem_two_factor_consume_recovery_code', first.state, {
        userId: 4, code: '33334444',
    });
    assert.equal(second.allowed, true);
    assert.equal(second.remaining, 0);
});

test('#349 protected disablement rejects agent bypasses, stale proof, wrong user and missing nonces', () => {
    const base = {
        method: 'POST',
        authenticated: true,
        actorUserId: 10,
        targetUserId: 10,
        canEditTarget: true,
        nonceValid: true,
        twoFactorEnabled: true,
        providerAvailable: true,
        sessionTwoFactorAt: 9000,
        now: 9300,
        revalidateWindow: 600,
        viaAgent: false,
    };

    assert.deepStrictEqual(callPhp('wp_mem_two_factor_authorize_disable', base), {
        allowed: true,
        reason: 'authorized',
        requiresFreshProof: false,
    });

    // Agent calls can never disable protection directly.
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, viaAgent: true }).reason, 'agent_bypass_forbidden');
    // Unauthenticated or non-POST/DELETE or bad nonce rejected.
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, authenticated: false }).reason, 'unauthenticated');
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, method: 'GET' }).reason, 'invalid_method');
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, nonceValid: false }).reason, 'invalid_nonce');
    // User isolation: another user without edit_user cannot disable user 10.
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, actorUserId: 11, canEditTarget: false }).reason, 'forbidden_user');
    // Missing or expired revalidation requires fresh proof.
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, sessionTwoFactorAt: 0 }).reason, 'revalidation_required');
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, now: 9601 }).reason, 'revalidation_expired');
    // Inline fresh proof authorizes even if session timestamp is old.
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, now: 9999, freshProofValid: true }).allowed, true);
    // Unavailable provider rejects self-disablement.
    assert.equal(callPhp('wp_mem_two_factor_authorize_disable', { ...base, providerAvailable: false }).reason, 'provider_unavailable');
});

test('#349 user isolation and fail-closed handling when a configured provider is unavailable', () => {
    // User isolation on enrollment and challenge.
    const start = callPhp('wp_mem_two_factor_enrollment_transition', {}, {
        action: 'start', userId: 21, provider: 'Two_Factor_Totp', challengeId: 'c21', now: 100,
    });
    const crossEnroll = callPhp('wp_mem_two_factor_enrollment_transition', start.state, {
        action: 'verify', userId: 22, challengeId: 'c21', proofValid: true, now: 110,
    });
    assert.equal(crossEnroll.ok, false);
    assert.equal(crossEnroll.reason, 'user_mismatch');
    assert.equal(crossEnroll.state.enabled, false);

    const crossChallenge = callPhp('wp_mem_two_factor_evaluate_challenge', {
        userId: 21, issuedAt: 100, expiresAt: 700, providerAvailable: true,
    }, { userId: 22, now: 120, codeValid: true });
    assert.equal(crossChallenge.allowed, false);
    assert.equal(crossChallenge.reason, 'user_mismatch');

    // Configured provider disappears while plugin is active -> fail closed.
    const missingProviderStatus = callPhp('wp_mem_two_factor_resolve_status', {
        userId: 21,
        pluginActive: true,
        pluginVersion: '0.17.0',
        storedProviders: ['Two_Factor_Totp'],
        availableProviders: [],
        providerError: true,
        now: 1000,
        profileUrl: 'http://example.test/wp-admin/profile.php#two-factor-options',
    });
    assert.equal(missingProviderStatus.status, 'provider_unavailable');
    assert.equal(missingProviderStatus.enabled, false);
    assert.equal(missingProviderStatus.required, true);
    assert.equal(missingProviderStatus.failClosed, true);

    // Two-Factor plugin itself is deactivated while user has stored providers -> fail closed.
    const inactivePluginEnrolled = callPhp('wp_mem_two_factor_resolve_status', {
        userId: 21,
        pluginActive: false,
        storedProviders: ['Two_Factor_Totp'],
        availableProviders: [],
        now: 1000,
    });
    assert.equal(inactivePluginEnrolled.status, 'provider_unavailable');
    assert.equal(inactivePluginEnrolled.required, true);
    assert.equal(inactivePluginEnrolled.failClosed, true);

    // Challenge and recovery fail closed when provider is unavailable.
    assert.equal(callPhp('wp_mem_two_factor_evaluate_challenge', {
        userId: 21, issuedAt: 100, expiresAt: 700, providerAvailable: false,
    }, { userId: 21, now: 120, codeValid: true }).reason, 'provider_unavailable');
    assert.equal(callPhp('wp_mem_two_factor_consume_recovery_code', {
        userId: 21, hashes: ['sha256:abc'], providerAvailable: false,
    }, { userId: 21, code: '12345678' }).reason, 'provider_unavailable');

    // Handoff refuses disable or enroll while fail-closed, and never leaks secrets.
    const blockedPlan = callPhp('wp_mem_two_factor_plan_handoff', missingProviderStatus, 'disable', {
        profileUrl: 'http://example.test/wp-admin/profile.php#two-factor-options',
        revalidateProfileUrl: 'http://example.test/wp-login.php?action=revalidate_2fa',
    });
    assert.equal(blockedPlan.ok, false);
    assert.equal(blockedPlan.status, 409);
    assert.equal(blockedPlan.code, 'wp_mem_two_factor_provider_unavailable');

    // Secret scrubber strips sensitive keys while keeping safe metadata.
    const scrubbed = callPhp('wp_mem_two_factor_sanitize_output', {
        userId: 21,
        secret: 'JBSWY3DPEHPK3PXP',
        otpauthUrl: 'otpauth://totp/x?secret=abc',
        codes: ['11112222'],
        supportedProviders: [{ key: 'Two_Factor_Totp', label: 'Authenticator App', token: 'drop-me' }],
    });
    assert.deepStrictEqual(scrubbed, {
        userId: 21,
        supportedProviders: [{ key: 'Two_Factor_Totp', label: 'Authenticator App' }],
    });
});

test('#349 handoff sequence makes post-enrollment revalidation explicit and maps generation failures safely', () => {
    const urls = {
        profileUrl: 'http://example.test/wp-admin/profile.php#two-factor-options',
        backupCodesUrl: 'http://example.test/wp-admin/profile.php#two-factor-backup-codes',
        revalidateProfileUrl: 'http://example.test/wp-login.php?action=revalidate_2fa&redirect_to=http%3A%2F%2Fexample.test%2Fwp-admin%2Fprofile.php%23two-factor-options',
        revalidateBackupCodesUrl: 'http://example.test/wp-login.php?action=revalidate_2fa&redirect_to=http%3A%2F%2Fexample.test%2Fwp-admin%2Fprofile.php%23two-factor-backup-codes',
    };

    const disabledStatus = callPhp('wp_mem_two_factor_resolve_status', {
        userId: 7,
        pluginActive: true,
        pluginVersion: '0.17.0',
        storedProviders: [],
        availableProviders: [],
        supportedProviders: [
            { key: 'Two_Factor_Totp', label: 'Authenticator App', configured: false, enabled: false },
            { key: 'Two_Factor_Backup_Codes', label: 'Recovery Codes', configured: false, enabled: false },
        ],
        sessionTwoFactorAt: 0,
        now: 1000,
        profileUrl: urls.profileUrl,
    });

    // Enrolling from a password-only session must tell the caller to revalidate before generating recovery codes.
    const enrollPlan = callPhp('wp_mem_two_factor_plan_handoff', disabledStatus, 'enroll', urls);
    assert.equal(enrollPlan.ok, true);
    assert.equal(enrollPlan.data.handoffUrl, urls.profileUrl);
    assert.equal(enrollPlan.data.recoveryRevalidateUrl, urls.revalidateBackupCodesUrl);
    assert.equal(enrollPlan.data.requiresFreshProof, false);
    assert.match(enrollPlan.data.steps.join(' '), /Verify/i);
    assert.match(enrollPlan.data.steps.join(' '), /revalidate.*recovery codes/i);

    // After TOTP Verify succeeds in a password-only session, recovery handoff MUST route through revalidate_2fa first.
    const enrolledUnverifiedStatus = callPhp('wp_mem_two_factor_resolve_status', {
        userId: 7,
        pluginActive: true,
        pluginVersion: '0.17.0',
        storedProviders: ['Two_Factor_Totp'],
        availableProviders: ['Two_Factor_Totp'],
        primaryProvider: 'Two_Factor_Totp',
        supportedProviders: [
            { key: 'Two_Factor_Totp', label: 'Authenticator App', configured: true, enabled: true },
            { key: 'Two_Factor_Backup_Codes', label: 'Recovery Codes', configured: false, enabled: false },
        ],
        sessionTwoFactorAt: 0,
        now: 1000,
        profileUrl: urls.profileUrl,
    });
    const recoveryAfterEnroll = callPhp('wp_mem_two_factor_plan_handoff', enrolledUnverifiedStatus, 'recovery', urls);
    assert.equal(recoveryAfterEnroll.ok, true);
    assert.equal(recoveryAfterEnroll.data.requiresFreshProof, true);
    assert.equal(recoveryAfterEnroll.data.handoffUrl, urls.revalidateBackupCodesUrl);
    assert.equal(recoveryAfterEnroll.data.destinationUrl, urls.backupCodesUrl);
    assert.match(recoveryAfterEnroll.data.steps[0], /revalidation link/i);

    // Once freshly revalidated, recovery handoff targets backup codes directly.
    const enrolledFreshStatus = callPhp('wp_mem_two_factor_resolve_status', {
        userId: 7,
        pluginActive: true,
        pluginVersion: '0.17.0',
        storedProviders: ['Two_Factor_Totp'],
        availableProviders: ['Two_Factor_Totp'],
        primaryProvider: 'Two_Factor_Totp',
        supportedProviders: [
            { key: 'Two_Factor_Totp', label: 'Authenticator App', configured: true, enabled: true },
            { key: 'Two_Factor_Backup_Codes', label: 'Recovery Codes', configured: false, enabled: false },
        ],
        sessionTwoFactorAt: 950,
        now: 1000,
        profileUrl: urls.profileUrl,
    });
    const recoveryFresh = callPhp('wp_mem_two_factor_plan_handoff', enrolledFreshStatus, 'recovery', urls);
    assert.equal(recoveryFresh.ok, true);
    assert.equal(recoveryFresh.data.requiresFreshProof, false);
    assert.equal(recoveryFresh.data.handoffUrl, urls.backupCodesUrl);

    // Error mapping covers revalidation_required, nonce expiry, forbidden, network failure, db_error, and unsafe URLs.
    const revalErr = callPhp('wp_mem_two_factor_map_generation_error', {
        code: 'revalidation_required',
        status: 403,
        message: 'Two Factor Revalidation required.',
    }, urls.revalidateBackupCodesUrl);
    assert.equal(revalErr.code, 'revalidation_required');
    assert.equal(revalErr.requiresRevalidation, true);
    assert.equal(revalErr.actionLabel, 'Revalidate now');
    assert.equal(revalErr.actionUrl, urls.revalidateBackupCodesUrl);

    const revalByMsg = callPhp('wp_mem_two_factor_map_generation_error', {
        code: '',
        status: 403,
        message: 'Session revalidation needed',
    }, 'javascript:alert(1)');
    assert.equal(revalByMsg.requiresRevalidation, true);
    assert.equal(revalByMsg.actionUrl, '');
    assert.equal(revalByMsg.actionLabel, '');

    assert.equal(
        callPhp('wp_mem_two_factor_map_generation_error', { code: 'rest_cookie_invalid_nonce', status: 403 }, urls.revalidateBackupCodesUrl).code,
        'session_expired'
    );
    assert.equal(
        callPhp('wp_mem_two_factor_map_generation_error', { code: 'rest_forbidden', status: 403 }, urls.revalidateBackupCodesUrl).code,
        'forbidden'
    );
    assert.equal(
        callPhp('wp_mem_two_factor_map_generation_error', { code: '', status: 0 }, urls.revalidateBackupCodesUrl).code,
        'network_error'
    );
    const dbErr = callPhp('wp_mem_two_factor_map_generation_error', { code: 'db_error', status: 500, message: 'secret leak?' }, urls.revalidateBackupCodesUrl);
    assert.equal(dbErr.code, 'db_error');
    assert.equal(dbErr.requiresRevalidation, false);
    assert.doesNotMatch(dbErr.message, /secret leak/);
});
