<?php
/**
 * Optional second verification step at sign-in (#349).
 *
 * Integrates with the maintained WordPress Two-Factor feature plugin
 * (WordPress/two-factor) and core authentication hooks while supplying
 * deterministic policy checks, fail-closed guards when a configured provider
 * disappears, a workspace self-service entry point, and secret-free REST
 * endpoints backing the WordPress Abilities API.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WP_MEM_TWO_FACTOR_PLUGIN_SLUG          = 'two-factor';
const WP_MEM_TWO_FACTOR_DEFAULT_TTL          = 600;
const WP_MEM_TWO_FACTOR_DEFAULT_MAX_ATTEMPTS = 5;
const WP_MEM_TWO_FACTOR_DEFAULT_BASE_BACKOFF = 1;
const WP_MEM_TWO_FACTOR_DEFAULT_MAX_BACKOFF  = 900;
const WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW    = 600;
const WP_MEM_TWO_FACTOR_ENABLED_META         = '_two_factor_enabled_providers';
const WP_MEM_TWO_FACTOR_PRIMARY_META         = '_two_factor_provider';
const WP_MEM_TWO_FACTOR_BACKUP_META          = '_two_factor_backup_codes';

/**
 * Normalize a user-entered verification or recovery code by stripping spaces and hyphens.
 *
 * @param mixed $code Raw code value.
 * @return string
 */
function wp_mem_two_factor_normalize_code( $code ): string {
	if ( ! is_scalar( $code ) ) {
		return '';
	}
	return trim( (string) preg_replace( '/[\s-]+/', '', (string) $code ) );
}

/**
 * Compute a deterministic SHA-256 hash representation for recovery codes in pure checks.
 *
 * @param string $code Plain recovery code.
 * @param string $salt Optional per-user or site salt.
 * @return string
 */
function wp_mem_two_factor_hash_recovery_code( string $code, string $salt = '' ): string {
	$normalized = wp_mem_two_factor_normalize_code( $code );
	return 'sha256:' . hash( 'sha256', $salt . '|' . $normalized );
}

/**
 * Verify a submitted recovery code against a stored hash (never plaintext).
 *
 * @param string $code        Submitted recovery code.
 * @param string $stored_hash Stored hash string.
 * @param int    $user_id     Optional WordPress user ID for wp_check_password().
 * @param string $salt        Optional salt used for sha256: hashes.
 * @return bool
 */
function wp_mem_two_factor_verify_recovery_hash( string $code, string $stored_hash, int $user_id = 0, string $salt = '' ): bool {
	$normalized = wp_mem_two_factor_normalize_code( $code );
	if ( '' === $normalized || '' === $stored_hash ) {
		return false;
	}
	if ( str_starts_with( $stored_hash, 'sha256:' ) ) {
		return hash_equals( $stored_hash, wp_mem_two_factor_hash_recovery_code( $normalized, $salt ) );
	}
	if ( function_exists( 'wp_check_password' ) ) {
		return (bool) wp_check_password( $normalized, $stored_hash, $user_id );
	}
	return false;
}

/**
 * Defense-in-depth scrub ensuring no secret fields can leak into REST or ability output.
 *
 * @param array $payload Output array.
 * @return array
 */
function wp_mem_two_factor_sanitize_output( array $payload ): array {
	static $forbidden = array(
		'secret',
		'secretkey',
		'totpkey',
		'totp_key',
		'key',
		'otpauth',
		'otpauthurl',
		'qrurl',
		'qrcode',
		'codes',
		'backupcodes',
		'backup_codes',
		'recoverycodes',
		'recovery_codes',
		'token',
		'emailtoken',
		'nonce',
		'loginnonce',
		'password',
		'authcode',
	);

	$clean = array();
	foreach ( $payload as $k => $value ) {
		if ( is_string( $k ) ) {
			$lower = strtolower( str_replace( '-', '_', $k ) );
			if ( in_array( $lower, $forbidden, true ) && 'provider' !== $lower ) {
				// Allow provider key identifier inside supportedProviders entries (`key` -> provider class name).
				if ( 'key' === $lower && is_string( $value ) && str_starts_with( $value, 'Two_Factor_' ) ) {
					$clean[ $k ] = $value;
				}
				continue;
			}
		}
		$clean[ $k ] = is_array( $value ) ? wp_mem_two_factor_sanitize_output( $value ) : $value;
	}
	return $clean;
}

/**
 * Pure state machine for second-factor enrollment with proof of possession.
 *
 * Transitions:
 * - start:  creates a pending challenge; leaves protection disabled until proof succeeds.
 * - verify: enforces user isolation, provider availability, TTL, attempt limit, exact-once
 *           consumption, and valid proof before enabling protection.
 * - cancel: clears a pending enrollment and leaves protection disabled.
 *
 * @param array $state Current enrollment state.
 * @param array $event Transition event (`action`, `userId`, `now`, `provider`, `challengeId`, `proofValid`, ...).
 * @return array{ok: bool, reason: string, state: array}
 */
function wp_mem_two_factor_enrollment_transition( array $state, array $event ): array {
	$action             = isset( $event['action'] ) && is_string( $event['action'] ) ? $event['action'] : '';
	$event_user         = isset( $event['userId'] ) ? (int) $event['userId'] : 0;
	$now                = isset( $event['now'] ) ? (int) $event['now'] : time();
	$provider_available = array_key_exists( 'providerAvailable', $event )
		? (bool) $event['providerAvailable']
		: ( ! array_key_exists( 'providerAvailable', $state ) || (bool) $state['providerAvailable'] );

	$current = array(
		'userId'              => isset( $state['userId'] ) ? (int) $state['userId'] : 0,
		'status'              => isset( $state['status'] ) && is_string( $state['status'] ) ? $state['status'] : 'disabled',
		'enabled'             => ! empty( $state['enabled'] ),
		'provider'            => isset( $state['provider'] ) && is_string( $state['provider'] ) ? $state['provider'] : null,
		'pending'             => isset( $state['pending'] ) && is_array( $state['pending'] ) ? $state['pending'] : null,
		'enrolledAt'          => isset( $state['enrolledAt'] ) ? (int) $state['enrolledAt'] : null,
		'consumedChallengeId' => isset( $state['consumedChallengeId'] ) && is_string( $state['consumedChallengeId'] ) ? $state['consumedChallengeId'] : null,
	);

	if ( $event_user <= 0 ) {
		return array( 'ok' => false, 'reason' => 'unauthenticated', 'state' => $current );
	}

	if ( $current['userId'] > 0 && $current['userId'] !== $event_user ) {
		return array( 'ok' => false, 'reason' => 'user_mismatch', 'state' => $current );
	}

	if ( 'start' === $action ) {
		if ( ! $provider_available ) {
			return array( 'ok' => false, 'reason' => 'provider_unavailable', 'state' => $current );
		}
		if ( $current['enabled'] ) {
			return array( 'ok' => false, 'reason' => 'already_enabled', 'state' => $current );
		}
		$provider     = isset( $event['provider'] ) && is_string( $event['provider'] ) ? trim( $event['provider'] ) : '';
		$challenge_id = isset( $event['challengeId'] ) && is_string( $event['challengeId'] ) ? trim( $event['challengeId'] ) : '';
		if ( '' === $provider || '' === $challenge_id ) {
			return array( 'ok' => false, 'reason' => 'invalid_enrollment', 'state' => $current );
		}
		$ttl          = isset( $event['ttl'] ) && (int) $event['ttl'] > 0 ? (int) $event['ttl'] : WP_MEM_TWO_FACTOR_DEFAULT_TTL;
		$max_attempts = isset( $event['maxAttempts'] ) && (int) $event['maxAttempts'] > 0 ? (int) $event['maxAttempts'] : WP_MEM_TWO_FACTOR_DEFAULT_MAX_ATTEMPTS;

		$next = array(
			'userId'              => $event_user,
			'status'              => 'pending',
			'enabled'             => false,
			'provider'            => null,
			'pending'             => array(
				'challengeId' => $challenge_id,
				'provider'    => $provider,
				'issuedAt'    => $now,
				'expiresAt'   => $now + $ttl,
				'attempts'    => 0,
				'maxAttempts' => $max_attempts,
			),
			'enrolledAt'          => null,
			'consumedChallengeId' => $current['consumedChallengeId'],
		);
		return array( 'ok' => true, 'reason' => 'pending_proof', 'state' => $next );
	}

	if ( 'cancel' === $action ) {
		if ( null === $current['pending'] ) {
			return array( 'ok' => false, 'reason' => 'no_pending_enrollment', 'state' => $current );
		}
		$next            = $current;
		$next['status']  = 'cancelled';
		$next['enabled'] = false;
		$next['pending'] = null;
		return array( 'ok' => true, 'reason' => 'cancelled', 'state' => $next );
	}

	if ( 'verify' === $action ) {
		$challenge_id = isset( $event['challengeId'] ) && is_string( $event['challengeId'] ) ? trim( $event['challengeId'] ) : '';
		if ( '' !== $challenge_id && $current['consumedChallengeId'] === $challenge_id ) {
			return array( 'ok' => false, 'reason' => 'challenge_reused', 'state' => $current );
		}
		if ( null === $current['pending'] ) {
			return array( 'ok' => false, 'reason' => 'no_pending_enrollment', 'state' => $current );
		}
		if ( ! $provider_available ) {
			return array( 'ok' => false, 'reason' => 'provider_unavailable', 'state' => $current );
		}

		$pending = $current['pending'];
		if ( '' === $challenge_id || $challenge_id !== ( $pending['challengeId'] ?? '' ) ) {
			return array( 'ok' => false, 'reason' => 'challenge_mismatch', 'state' => $current );
		}
		if ( $now >= (int) $pending['expiresAt'] ) {
			$next            = $current;
			$next['status']  = 'expired';
			$next['enabled'] = false;
			$next['pending'] = null;
			return array( 'ok' => false, 'reason' => 'challenge_expired', 'state' => $next );
		}
		if ( (int) $pending['attempts'] >= (int) $pending['maxAttempts'] ) {
			$next            = $current;
			$next['status']  = 'locked';
			$next['enabled'] = false;
			return array( 'ok' => false, 'reason' => 'attempt_limit_exceeded', 'state' => $next );
		}

		if ( empty( $event['proofValid'] ) ) {
			$next                        = $current;
			$next['pending']['attempts'] = (int) $pending['attempts'] + 1;
			$next['enabled']             = false;
			if ( $next['pending']['attempts'] >= (int) $pending['maxAttempts'] ) {
				$next['status'] = 'locked';
				return array( 'ok' => false, 'reason' => 'attempt_limit_exceeded', 'state' => $next );
			}
			return array( 'ok' => false, 'reason' => 'invalid_proof', 'state' => $next );
		}

		$next = array(
			'userId'              => $current['userId'] > 0 ? $current['userId'] : $event_user,
			'status'              => 'enabled',
			'enabled'             => true,
			'provider'            => $pending['provider'],
			'pending'             => null,
			'enrolledAt'          => $now,
			'consumedChallengeId' => $challenge_id,
		);
		return array( 'ok' => true, 'reason' => 'enrolled', 'state' => $next );
	}

	return array( 'ok' => false, 'reason' => 'invalid_action', 'state' => $current );
}

/**
 * Evaluate a second-factor challenge attempt with controlled time, backoff,
 * attempt limits, replay prevention, user isolation and fail-closed provider checks.
 *
 * @param array $challenge Challenge state.
 * @param array $attempt   Submitted verification attempt (`userId`, `now`, `codeValid`, `timeStep`).
 * @return array{allowed: bool, reason: string, retryAfter: int, challenge: array}
 */
function wp_mem_two_factor_evaluate_challenge( array $challenge, array $attempt ): array {
	$owner_id           = isset( $challenge['userId'] ) ? (int) $challenge['userId'] : 0;
	$attempt_user       = isset( $attempt['userId'] ) ? (int) $attempt['userId'] : 0;
	$now                = isset( $attempt['now'] ) ? (int) $attempt['now'] : time();
	$provider_available = ! array_key_exists( 'providerAvailable', $challenge ) || (bool) $challenge['providerAvailable'];

	$state = array(
		'userId'            => $owner_id,
		'issuedAt'          => isset( $challenge['issuedAt'] ) ? (int) $challenge['issuedAt'] : 0,
		'expiresAt'         => isset( $challenge['expiresAt'] ) ? (int) $challenge['expiresAt'] : 0,
		'attempts'          => isset( $challenge['attempts'] ) ? max( 0, (int) $challenge['attempts'] ) : 0,
		'maxAttempts'       => isset( $challenge['maxAttempts'] ) && (int) $challenge['maxAttempts'] > 0 ? (int) $challenge['maxAttempts'] : WP_MEM_TWO_FACTOR_DEFAULT_MAX_ATTEMPTS,
		'lastFailedAt'      => isset( $challenge['lastFailedAt'] ) ? (int) $challenge['lastFailedAt'] : 0,
		'baseBackoff'       => isset( $challenge['baseBackoff'] ) && (int) $challenge['baseBackoff'] >= 0 ? (int) $challenge['baseBackoff'] : WP_MEM_TWO_FACTOR_DEFAULT_BASE_BACKOFF,
		'maxBackoff'        => isset( $challenge['maxBackoff'] ) && (int) $challenge['maxBackoff'] >= 0 ? (int) $challenge['maxBackoff'] : WP_MEM_TWO_FACTOR_DEFAULT_MAX_BACKOFF,
		'consumed'          => ! empty( $challenge['consumed'] ),
		'lastUsedStep'      => array_key_exists( 'lastUsedStep', $challenge ) && null !== $challenge['lastUsedStep'] ? (int) $challenge['lastUsedStep'] : null,
		'providerAvailable' => $provider_available,
		'verifiedAt'        => isset( $challenge['verifiedAt'] ) ? (int) $challenge['verifiedAt'] : null,
	);

	if ( $owner_id <= 0 || $attempt_user <= 0 || $owner_id !== $attempt_user ) {
		return array( 'allowed' => false, 'reason' => 'user_mismatch', 'retryAfter' => 0, 'challenge' => $state );
	}
	if ( ! $provider_available ) {
		return array( 'allowed' => false, 'reason' => 'provider_unavailable', 'retryAfter' => 0, 'challenge' => $state );
	}
	if ( $state['consumed'] ) {
		return array( 'allowed' => false, 'reason' => 'challenge_reused', 'retryAfter' => 0, 'challenge' => $state );
	}
	if ( $now >= $state['expiresAt'] ) {
		return array( 'allowed' => false, 'reason' => 'challenge_expired', 'retryAfter' => 0, 'challenge' => $state );
	}
	if ( $state['attempts'] >= $state['maxAttempts'] ) {
		return array( 'allowed' => false, 'reason' => 'attempt_limit_exceeded', 'retryAfter' => 0, 'challenge' => $state );
	}

	if ( $state['attempts'] > 0 && $state['lastFailedAt'] > 0 && $state['baseBackoff'] > 0 ) {
		$delay = min( $state['maxBackoff'], (int) ( $state['baseBackoff'] * pow( 2, $state['attempts'] ) ) );
		$until = $state['lastFailedAt'] + $delay;
		if ( $now < $until ) {
			return array(
				'allowed'    => false,
				'reason'     => 'rate_limited',
				'retryAfter' => $until - $now,
				'challenge'  => $state,
			);
		}
	}

	$time_step = array_key_exists( 'timeStep', $attempt ) && null !== $attempt['timeStep'] ? (int) $attempt['timeStep'] : null;
	if ( null !== $time_step && null !== $state['lastUsedStep'] && $time_step <= $state['lastUsedStep'] ) {
		return array( 'allowed' => false, 'reason' => 'code_reused', 'retryAfter' => 0, 'challenge' => $state );
	}

	if ( empty( $attempt['codeValid'] ) ) {
		$next                 = $state;
		$next['attempts']     = $state['attempts'] + 1;
		$next['lastFailedAt'] = $now;
		$reason               = $next['attempts'] >= $next['maxAttempts'] ? 'attempt_limit_exceeded' : 'invalid_code';
		return array( 'allowed' => false, 'reason' => $reason, 'retryAfter' => 0, 'challenge' => $next );
	}

	$next               = $state;
	$next['consumed']   = true;
	$next['attempts']   = 0;
	$next['verifiedAt'] = $now;
	if ( null !== $time_step ) {
		$next['lastUsedStep'] = $time_step;
	}
	return array( 'allowed' => true, 'reason' => 'verified', 'retryAfter' => 0, 'challenge' => $next );
}

/**
 * Verify and consume a single-use recovery code against stored hashes.
 *
 * Each valid recovery code succeeds exactly once and is removed from the stored
 * hash list so any subsequent replay is rejected.
 *
 * @param array $state   Recovery state (`userId`, `hashes`, `usedCount`, `providerAvailable`, `salt`).
 * @param array $attempt Attempt (`userId`, `code`).
 * @return array{allowed: bool, reason: string, remaining: int, state: array}
 */
function wp_mem_two_factor_consume_recovery_code( array $state, array $attempt ): array {
	$owner_id           = isset( $state['userId'] ) ? (int) $state['userId'] : 0;
	$attempt_user       = isset( $attempt['userId'] ) ? (int) $attempt['userId'] : 0;
	$hashes             = isset( $state['hashes'] ) && is_array( $state['hashes'] ) ? array_values( array_filter( $state['hashes'], 'is_string' ) ) : array();
	$used_count         = isset( $state['usedCount'] ) ? max( 0, (int) $state['usedCount'] ) : 0;
	$provider_available = ! array_key_exists( 'providerAvailable', $state ) || (bool) $state['providerAvailable'];
	$salt               = isset( $state['salt'] ) && is_string( $state['salt'] ) ? $state['salt'] : '';

	$current = array(
		'userId'            => $owner_id,
		'hashes'            => $hashes,
		'usedCount'         => $used_count,
		'providerAvailable' => $provider_available,
		'salt'              => $salt,
	);

	if ( $owner_id <= 0 || $attempt_user <= 0 || $owner_id !== $attempt_user ) {
		return array( 'allowed' => false, 'reason' => 'user_mismatch', 'remaining' => count( $hashes ), 'state' => $current );
	}
	if ( ! $provider_available ) {
		return array( 'allowed' => false, 'reason' => 'provider_unavailable', 'remaining' => count( $hashes ), 'state' => $current );
	}

	$code = wp_mem_two_factor_normalize_code( $attempt['code'] ?? '' );
	if ( '' === $code || empty( $hashes ) ) {
		return array( 'allowed' => false, 'reason' => 'invalid_recovery_code', 'remaining' => count( $hashes ), 'state' => $current );
	}

	foreach ( $hashes as $index => $hash ) {
		if ( wp_mem_two_factor_verify_recovery_hash( $code, $hash, $owner_id, $salt ) ) {
			unset( $hashes[ $index ] );
			$remaining = array_values( $hashes );
			$next      = array(
				'userId'            => $owner_id,
				'hashes'            => $remaining,
				'usedCount'         => $used_count + 1,
				'providerAvailable' => true,
				'salt'              => $salt,
			);
			return array( 'allowed' => true, 'reason' => 'recovered', 'remaining' => count( $remaining ), 'state' => $next );
		}
	}

	return array( 'allowed' => false, 'reason' => 'invalid_recovery_code', 'remaining' => count( $hashes ), 'state' => $current );
}

/**
 * Decide whether a request is authorized to disable or weaken second-factor protection.
 *
 * Agents can never bypass browser proof. Self-service disablement requires an
 * authenticated POST/DELETE request with a valid nonce, user authorization, an
 * enabled available provider, and fresh second-factor proof within the grace window.
 *
 * @param array $request Authorization context.
 * @return array{allowed: bool, reason: string, requiresFreshProof: bool}
 */
function wp_mem_two_factor_authorize_disable( array $request ): array {
	if ( ! empty( $request['viaAgent'] ) ) {
		return array( 'allowed' => false, 'reason' => 'agent_bypass_forbidden', 'requiresFreshProof' => true );
	}
	if ( empty( $request['authenticated'] ) ) {
		return array( 'allowed' => false, 'reason' => 'unauthenticated', 'requiresFreshProof' => true );
	}

	$actor_id  = isset( $request['actorUserId'] ) ? (int) $request['actorUserId'] : 0;
	$target_id = isset( $request['targetUserId'] ) ? (int) $request['targetUserId'] : 0;
	if ( $actor_id <= 0 || $target_id <= 0 ) {
		return array( 'allowed' => false, 'reason' => 'unauthenticated', 'requiresFreshProof' => true );
	}

	$method = isset( $request['method'] ) && is_string( $request['method'] ) ? strtoupper( $request['method'] ) : '';
	if ( ! in_array( $method, array( 'POST', 'DELETE' ), true ) ) {
		return array( 'allowed' => false, 'reason' => 'invalid_method', 'requiresFreshProof' => true );
	}
	if ( empty( $request['nonceValid'] ) ) {
		return array( 'allowed' => false, 'reason' => 'invalid_nonce', 'requiresFreshProof' => true );
	}

	$is_self         = ( $actor_id === $target_id );
	$can_edit_target = ! empty( $request['canEditTarget'] );
	if ( ! $is_self && ! $can_edit_target ) {
		return array( 'allowed' => false, 'reason' => 'forbidden_user', 'requiresFreshProof' => true );
	}

	if ( empty( $request['twoFactorEnabled'] ) ) {
		return array( 'allowed' => false, 'reason' => 'not_enabled', 'requiresFreshProof' => false );
	}

	$provider_available = ! array_key_exists( 'providerAvailable', $request ) || (bool) $request['providerAvailable'];
	if ( ! $provider_available && $is_self ) {
		return array( 'allowed' => false, 'reason' => 'provider_unavailable', 'requiresFreshProof' => true );
	}

	if ( $is_self && empty( $request['freshProofValid'] ) ) {
		$session_at = isset( $request['sessionTwoFactorAt'] ) ? (int) $request['sessionTwoFactorAt'] : 0;
		$now        = isset( $request['now'] ) ? (int) $request['now'] : time();
		$window     = isset( $request['revalidateWindow'] ) && (int) $request['revalidateWindow'] > 0
			? (int) $request['revalidateWindow']
			: WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW;

		if ( $session_at <= 0 ) {
			return array( 'allowed' => false, 'reason' => 'revalidation_required', 'requiresFreshProof' => true );
		}
		if ( $now < $session_at || ( $now - $session_at ) > $window ) {
			return array( 'allowed' => false, 'reason' => 'revalidation_expired', 'requiresFreshProof' => true );
		}
	}

	return array( 'allowed' => true, 'reason' => 'authorized', 'requiresFreshProof' => false );
}

/**
 * Resolve a user's non-secret second-factor status from provider and session state.
 *
 * Explicitly preserves fail-closed semantics when stored providers are no longer
 * registered or when the Two-Factor plugin is unavailable for an enrolled account.
 *
 * @param array $context Status inputs.
 * @return array
 */
function wp_mem_two_factor_resolve_status( array $context ): array {
	$user_id            = isset( $context['userId'] ) ? (int) $context['userId'] : 0;
	$plugin_active      = ! empty( $context['pluginActive'] );
	$plugin_version     = isset( $context['pluginVersion'] ) && is_string( $context['pluginVersion'] ) && '' !== $context['pluginVersion']
		? $context['pluginVersion']
		: null;
	$stored_providers   = isset( $context['storedProviders'] ) && is_array( $context['storedProviders'] )
		? array_values( array_unique( array_filter( $context['storedProviders'], 'is_string' ) ) )
		: array();
	$available_keys     = isset( $context['availableProviders'] ) && is_array( $context['availableProviders'] )
		? array_values( array_unique( array_filter( $context['availableProviders'], 'is_string' ) ) )
		: array();
	$provider_error     = ! empty( $context['providerError'] );
	$primary_provider   = isset( $context['primaryProvider'] ) && is_string( $context['primaryProvider'] ) && '' !== $context['primaryProvider']
		? $context['primaryProvider']
		: null;
	$recovery_remaining = isset( $context['recoveryCodesRemaining'] ) ? max( 0, (int) $context['recoveryCodesRemaining'] ) : 0;
	$session_2fa_at     = isset( $context['sessionTwoFactorAt'] ) ? (int) $context['sessionTwoFactorAt'] : 0;
	$now                = isset( $context['now'] ) ? (int) $context['now'] : time();
	$window             = isset( $context['revalidateWindow'] ) && (int) $context['revalidateWindow'] > 0
		? (int) $context['revalidateWindow']
		: WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW;

	$supported = array();
	if ( isset( $context['supportedProviders'] ) && is_array( $context['supportedProviders'] ) ) {
		foreach ( $context['supportedProviders'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['key'] ) || ! is_string( $item['key'] ) ) {
				continue;
			}
			$supported[] = array(
				'key'        => $item['key'],
				'label'      => isset( $item['label'] ) && is_string( $item['label'] ) ? $item['label'] : $item['key'],
				'configured' => ! empty( $item['configured'] ),
				'enabled'    => ! empty( $item['enabled'] ),
			);
		}
	}

	if ( ! $plugin_active ) {
		$has_stored = ! empty( $stored_providers );
		$status     = $has_stored ? 'provider_unavailable' : 'plugin_unavailable';
		$enabled    = false;
		$required   = $has_stored;
		$fail_close = $has_stored;
		$primary    = null;
		$active     = array();
	} elseif ( $provider_error || ( ! empty( $stored_providers ) && empty( $available_keys ) ) ) {
		$status     = 'provider_unavailable';
		$enabled    = false;
		$required   = true;
		$fail_close = true;
		$primary    = null;
		$active     = array();
	} elseif ( ! empty( $available_keys ) ) {
		$status     = 'enabled';
		$enabled    = true;
		$required   = true;
		$fail_close = false;
		$primary    = ( null !== $primary_provider && in_array( $primary_provider, $available_keys, true ) )
			? $primary_provider
			: $available_keys[0];
		$active     = $available_keys;
	} else {
		$status     = 'disabled';
		$enabled    = false;
		$required   = false;
		$fail_close = false;
		$primary    = null;
		$active     = array();
	}

	$fresh_session = $session_2fa_at > 0 && $now >= $session_2fa_at && ( $now - $session_2fa_at ) <= $window;
	$can_manage    = $plugin_active && ! $fail_close && ( ! $required || $fresh_session );
	$needs_reval   = $plugin_active && $required && ! $fail_close && ! $fresh_session;

	$manage_url = $plugin_active && isset( $context['profileUrl'] ) && is_string( $context['profileUrl'] ) && '' !== $context['profileUrl']
		? $context['profileUrl']
		: null;

	return wp_mem_two_factor_sanitize_output(
		array(
			'userId'                       => $user_id,
			'providerPlugin'               => array(
				'slug'    => WP_MEM_TWO_FACTOR_PLUGIN_SLUG,
				'active'  => $plugin_active,
				'version' => $plugin_version,
			),
			'status'                       => $status,
			'enabled'                      => $enabled,
			'required'                     => $required,
			'failClosed'                   => $fail_close,
			'primaryProvider'              => $primary,
			'enabledProviders'             => $active,
			'supportedProviders'           => $supported,
			'recoveryCodesRemaining'       => $recovery_remaining,
			'canManageWithoutRevalidation' => $can_manage,
			'revalidationRequired'         => $needs_reval,
			'supportsApplicationPasswords' => ! empty( $context['supportsApplicationPasswords'] ),
			'manageUrl'                    => $manage_url,
		)
	);
}

/**
 * Plan a protected self-service browser handoff for an authenticated caller.
 *
 * Never mutates two-factor state, never exposes secrets, and always routes
 * sensitive actions through fresh browser proof when revalidation is required.
 *
 * @param array  $status Resolved status from wp_mem_two_factor_resolve_status().
 * @param string $action Requested flow: enroll, manage, recovery, disable, or revalidate.
 * @param array  $urls   Locally derived WordPress URLs (`profileUrl`, `backupCodesUrl`, `revalidateProfileUrl`, `revalidateBackupCodesUrl`).
 * @return array{ok: bool, status: int, code?: string, message?: string, data?: array}
 */
function wp_mem_two_factor_plan_handoff( array $status, string $action, array $urls ): array {
	$allowed_actions = array( 'enroll', 'manage', 'recovery', 'disable', 'revalidate' );
	if ( ! in_array( $action, $allowed_actions, true ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_two_factor_invalid_action',
			'message' => 'Choose one of enroll, manage, recovery, disable, or revalidate.',
		);
	}

	$state = isset( $status['status'] ) && is_string( $status['status'] ) ? $status['status'] : 'plugin_unavailable';
	if ( 'plugin_unavailable' === $state ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_two_factor_unavailable',
			'message' => 'The WordPress Two-Factor provider plugin is not active on this site.',
		);
	}
	if ( 'provider_unavailable' === $state ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_two_factor_provider_unavailable',
			'message' => 'Your configured two-factor provider is unavailable. The account remains fail-closed pending administrator recovery.',
		);
	}

	$is_enabled = ! empty( $status['enabled'] );
	if ( in_array( $action, array( 'disable', 'revalidate' ), true ) && ! $is_enabled ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_two_factor_not_enabled',
			'message' => 'Second-factor verification is not enabled for this account.',
		);
	}

	$supported_keys = array();
	if ( isset( $status['supportedProviders'] ) && is_array( $status['supportedProviders'] ) ) {
		foreach ( $status['supportedProviders'] as $provider ) {
			if ( isset( $provider['key'] ) && is_string( $provider['key'] ) ) {
				$supported_keys[] = $provider['key'];
			}
		}
	}

	if ( 'recovery' === $action && ! in_array( 'Two_Factor_Backup_Codes', $supported_keys, true ) ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_two_factor_provider_unavailable',
			'message' => 'Recovery codes are not enabled on this site.',
		);
	}

	$profile_url            = isset( $urls['profileUrl'] ) && is_string( $urls['profileUrl'] ) ? $urls['profileUrl'] : '';
	$backup_url             = isset( $urls['backupCodesUrl'] ) && is_string( $urls['backupCodesUrl'] ) ? $urls['backupCodesUrl'] : $profile_url;
	$revalidate_profile_url = isset( $urls['revalidateProfileUrl'] ) && is_string( $urls['revalidateProfileUrl'] ) ? $urls['revalidateProfileUrl'] : $profile_url;
	$revalidate_backup_url  = isset( $urls['revalidateBackupCodesUrl'] ) && is_string( $urls['revalidateBackupCodesUrl'] ) ? $urls['revalidateBackupCodesUrl'] : $revalidate_profile_url;

	$needs_fresh_proof     = ( 'revalidate' === $action ) || ( $is_enabled && ! empty( $status['revalidationRequired'] ) );
	$supports_backup_codes = in_array( 'Two_Factor_Backup_Codes', $supported_keys, true );
	$recovery_reval_url    = $supports_backup_codes ? $revalidate_backup_url : '';

	if ( 'recovery' === $action ) {
		$destination = $backup_url;
		$handoff     = $needs_fresh_proof ? $revalidate_backup_url : $backup_url;
		$steps       = $needs_fresh_proof
			? array(
				'Open the revalidation link in your browser and enter a fresh second-factor code.',
				'After returning to Recovery Codes under Two-Factor Options, click Generate new recovery codes and store them offline.',
				'Check Recovery Codes to enable them and save your profile.',
			)
			: ( $is_enabled
				? array(
					'Open Recovery Codes under Two-Factor Options in your WordPress profile.',
					'Click Generate new recovery codes and store them offline.',
					'Check Recovery Codes to enable them and save your profile.',
				)
				: array(
					'Open your WordPress profile under Two-Factor Options.',
					'Generate single-use recovery codes and store them offline. If you enroll another second-factor method first from a password-only session, revalidate with a fresh second-factor code before generating recovery codes.',
					'Check Recovery Codes to enable them and save your profile.',
				) );
	} elseif ( 'disable' === $action ) {
		$destination = $profile_url;
		$handoff     = $needs_fresh_proof ? $revalidate_profile_url : $profile_url;
		$steps       = array(
			'Open the protected link in your browser and confirm a fresh second-factor verification code.',
			'Reset or disable your configured two-factor methods under Two-Factor Options.',
			'Save your profile to finish disabling second-factor verification.',
		);
	} elseif ( 'revalidate' === $action ) {
		$destination = $profile_url;
		$handoff     = $revalidate_profile_url;
		$steps       = array(
			'Open the revalidation link in your browser.',
			'Complete a fresh second-factor challenge to unlock Two-Factor Options for this session.',
		);
	} elseif ( 'enroll' === $action ) {
		$destination = $profile_url;
		$handoff     = $needs_fresh_proof ? $revalidate_profile_url : $profile_url;
		$steps       = $needs_fresh_proof
			? array(
				'Revalidate your current session with a fresh second-factor code.',
				'Configure an additional method (such as Authenticator App or Recovery Codes) under Two-Factor Options.',
				'Verify a live code before saving your profile.',
			)
			: array(
				'Open Two-Factor Options in your WordPress profile.',
				'Scan the authenticator QR code or enter the setup key in your authenticator app.',
				'Enter a live 6-digit verification code and click Verify to enable your second factor.',
				'Because this session started with a password only, revalidate your session with a fresh second-factor code before generating recovery codes (follow the Revalidate link shown in WordPress or start the recovery flow), then generate single-use recovery codes, enable Recovery Codes, and save your profile.',
			);
	} else {
		$destination = $profile_url;
		$handoff     = $needs_fresh_proof ? $revalidate_profile_url : $profile_url;
		$steps       = $needs_fresh_proof
			? array(
				'Open the revalidation link in your browser and verify a fresh second-factor code.',
				'Review or update your methods under Two-Factor Options.',
			)
			: array(
				'Open Two-Factor Options in your WordPress profile to review or update your methods.',
			);
	}

	return array(
		'ok'     => true,
		'status' => 200,
		'data'   => wp_mem_two_factor_sanitize_output(
			array(
				'action'                => $action,
				'userId'                => (int) ( $status['userId'] ?? 0 ),
				'status'                => $state,
				'completed'             => false,
				'requiresBrowserProof'  => true,
				'requiresFreshProof'    => $needs_fresh_proof,
				'handoffUrl'            => $handoff,
				'destinationUrl'        => $destination,
				'recoveryRevalidateUrl' => $recovery_reval_url,
				'steps'                 => $steps,
				'note'                  => 'Agents cannot view verification secrets, generate codes, or bypass proof of possession. Complete this step directly in WordPress.',
			)
		),
	);
}

/**
 * Map a Two-Factor recovery-code generation failure to an actionable,
 * secret-free UI error object.
 *
 * Pure helper shared by unit tests and the WordPress profile companion script.
 *
 * @param array  $error          Raw REST/network failure details (`code`, `status`, `message`).
 * @param string $revalidate_url Safe local WordPress revalidation URL targeting backup codes.
 * @return array{code: string, requiresRevalidation: bool, message: string, actionLabel: string, actionUrl: string}
 */
function wp_mem_two_factor_map_generation_error( array $error, string $revalidate_url = '' ): array {
	$raw_code = isset( $error['code'] ) && is_string( $error['code'] ) ? strtolower( trim( $error['code'] ) ) : '';
	$status   = isset( $error['status'] ) ? (int) $error['status'] : 0;
	$raw_msg  = isset( $error['message'] ) && is_string( $error['message'] ) ? trim( $error['message'] ) : '';

	$safe_url = '';
	if ( '' !== trim( $revalidate_url ) ) {
		$parsed = parse_url( trim( $revalidate_url ) );
		if ( is_array( $parsed ) && ( empty( $parsed['scheme'] ) || in_array( strtolower( $parsed['scheme'] ), array( 'http', 'https' ), true ) ) ) {
			$safe_url = trim( $revalidate_url );
		}
	}

	$is_revalidation = ( 'revalidation_required' === $raw_code )
		|| ( 403 === $status && false !== stripos( $raw_msg, 'revalidat' ) );

	if ( $is_revalidation ) {
		return wp_mem_two_factor_sanitize_output(
			array(
				'code'                 => 'revalidation_required',
				'requiresRevalidation' => true,
				'message'              => 'Revalidate your session with a fresh second-factor verification code before generating recovery codes.',
				'actionLabel'          => '' !== $safe_url ? 'Revalidate now' : '',
				'actionUrl'            => $safe_url,
			)
		);
	}

	if ( 'rest_cookie_invalid_nonce' === $raw_code || 401 === $status ) {
		return wp_mem_two_factor_sanitize_output(
			array(
				'code'                 => 'session_expired',
				'requiresRevalidation' => false,
				'message'              => 'Your WordPress session or security token expired. Reload this page and sign in again before generating recovery codes.',
				'actionLabel'          => '',
				'actionUrl'            => '',
			)
		);
	}

	if ( 403 === $status || 'rest_forbidden' === $raw_code ) {
		return wp_mem_two_factor_sanitize_output(
			array(
				'code'                 => 'forbidden',
				'requiresRevalidation' => false,
				'message'              => 'You do not have permission to generate recovery codes for this account.',
				'actionLabel'          => '',
				'actionUrl'            => '',
			)
		);
	}

	if ( 0 === $status || 'network_error' === $raw_code ) {
		return wp_mem_two_factor_sanitize_output(
			array(
				'code'                 => 'network_error',
				'requiresRevalidation' => false,
				'message'              => 'Could not reach WordPress to generate recovery codes. Check your connection and try again.',
				'actionLabel'          => '',
				'actionUrl'            => '',
			)
		);
	}

	$mapped_code = ( '' !== $raw_code && preg_match( '/^[a-z0-9_-]{1,64}$/D', $raw_code ) )
		? $raw_code
		: 'generation_failed';

	return wp_mem_two_factor_sanitize_output(
		array(
			'code'                 => $mapped_code,
			'requiresRevalidation' => false,
			'message'              => 'Could not generate recovery codes right now. Reload the page and try again.',
			'actionLabel'          => '',
			'actionUrl'            => '',
		)
	);
}

/**
 * Whether the maintained WordPress Two-Factor plugin is active.
 *
 * @return bool
 */
function wp_mem_two_factor_is_plugin_active(): bool {
	return class_exists( 'Two_Factor_Core' );
}

/**
 * Track application-password authenticated user IDs for the current request.
 *
 * @param WP_User|mixed $user Authenticated user.
 * @return void
 */
function wp_mem_two_factor_track_app_password_auth( $user ): void {
	if ( $user instanceof WP_User ) {
		if ( ! isset( $GLOBALS['wp_mem_two_factor_app_pass_users'] ) || ! is_array( $GLOBALS['wp_mem_two_factor_app_pass_users'] ) ) {
			$GLOBALS['wp_mem_two_factor_app_pass_users'] = array();
		}
		$GLOBALS['wp_mem_two_factor_app_pass_users'][] = (int) $user->ID;
	}
}

/**
 * Fail closed at authentication if a user has stored two-factor providers
 * while the Two-Factor plugin itself is inactive or removed.
 *
 * Leaves unenrolled users, active Two-Factor sessions, and WordPress
 * Application Passwords completely unaffected.
 *
 * @param WP_User|WP_Error|null $user Authenticated user or error.
 * @return WP_User|WP_Error|null
 */
function wp_mem_two_factor_fail_closed_authenticate( $user ) {
	if ( wp_mem_two_factor_is_plugin_active() || ! ( $user instanceof WP_User ) ) {
		return $user;
	}

	$app_pass_users = isset( $GLOBALS['wp_mem_two_factor_app_pass_users'] ) && is_array( $GLOBALS['wp_mem_two_factor_app_pass_users'] )
		? $GLOBALS['wp_mem_two_factor_app_pass_users']
		: array();
	if ( in_array( (int) $user->ID, $app_pass_users, true ) ) {
		return $user;
	}

	$stored = get_user_meta( $user->ID, WP_MEM_TWO_FACTOR_ENABLED_META, true );
	if ( is_array( $stored ) && ! empty( array_filter( $stored, 'is_string' ) ) ) {
		return new WP_Error(
			'wp_mem_two_factor_provider_unavailable',
			__( 'Two-factor verification is required for this account, but the Two-Factor provider plugin is currently unavailable. Please contact a site administrator.', 'wp-mem' )
		);
	}

	return $user;
}

/**
 * Enforce protected self-disablement through wp_mem_two_factor_authorize_disable()
 * on Two-Factor REST DELETE requests.
 *
 * @param bool|WP_Error $can_edit Current permission result from Two_Factor_Core.
 * @param int           $user_id  Target user ID.
 * @return bool|WP_Error
 */
function wp_mem_two_factor_guard_rest_disable( $can_edit, $user_id ) {
	if ( ! $can_edit || is_wp_error( $can_edit ) ) {
		return $can_edit;
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	if ( 'DELETE' !== $method ) {
		return $can_edit;
	}

	$actor_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$target_id = (int) $user_id;
	if ( ! wp_mem_two_factor_is_plugin_active() || ! Two_Factor_Core::is_user_using_two_factor( $target_id ) ) {
		return $can_edit;
	}

	$session_2fa = ( $actor_id === $target_id ) ? Two_Factor_Core::is_current_user_session_two_factor() : 0;
	$window      = (int) apply_filters( 'two_factor_revalidate_time', WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW, $actor_id, 'save' );
	$window      = $window > 0 ? $window * 2 : WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW * 2;

	$decision = wp_mem_two_factor_authorize_disable(
		array(
			'method'             => 'DELETE',
			'authenticated'      => $actor_id > 0,
			'actorUserId'        => $actor_id,
			'targetUserId'       => $target_id,
			'canEditTarget'      => current_user_can( 'edit_user', $target_id ),
			'nonceValid'         => true,
			'twoFactorEnabled'   => true,
			'providerAvailable'  => ! is_wp_error( Two_Factor_Core::get_available_providers_for_user( $target_id ) ),
			'sessionTwoFactorAt' => is_int( $session_2fa ) ? $session_2fa : 0,
			'now'                => time(),
			'revalidateWindow'   => $window,
			'viaAgent'           => false,
		)
	);

	if ( empty( $decision['allowed'] ) ) {
		return new WP_Error(
			$decision['reason'],
			__( 'Fresh second-factor verification is required before disabling protection.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return $can_edit;
}

/**
 * Inspect the connected user's live second-factor status in WordPress.
 *
 * Strictly self-only unless an explicit user ID is passed by internal PHP callers.
 * Never returns secrets, codes, keys, URIs, or login nonces.
 *
 * @param int      $user_id Optional user ID. Defaults to current user.
 * @param int|null $now     Optional timestamp override for deterministic checks.
 * @return array
 */
function wp_mem_two_factor_get_user_status( int $user_id = 0, ?int $now = null ): array {
	if ( $user_id <= 0 && function_exists( 'get_current_user_id' ) ) {
		$user_id = (int) get_current_user_id();
	}
	$now ??= time();

	$user = ( $user_id > 0 && function_exists( 'get_user_by' ) ) ? get_user_by( 'id', $user_id ) : false;
	if ( ! ( $user instanceof WP_User ) ) {
		return wp_mem_two_factor_resolve_status(
			array(
				'userId'       => 0,
				'pluginActive' => wp_mem_two_factor_is_plugin_active(),
				'now'          => $now,
			)
		);
	}

	$plugin_active   = wp_mem_two_factor_is_plugin_active();
	$plugin_version  = defined( 'TWO_FACTOR_VERSION' ) ? (string) TWO_FACTOR_VERSION : null;
	$stored_raw      = get_user_meta( $user->ID, WP_MEM_TWO_FACTOR_ENABLED_META, true );
	$stored          = is_array( $stored_raw ) ? array_values( array_filter( $stored_raw, 'is_string' ) ) : array();
	$supported_list  = array();
	$available_keys  = array();
	$provider_error  = false;
	$primary_key     = null;
	$recovery_count  = 0;
	$session_2fa_at  = 0;
	$revalidate_time = WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW;

	if ( $plugin_active ) {
		$supported = Two_Factor_Core::get_supported_providers_for_user( $user );
		$available = Two_Factor_Core::get_available_providers_for_user( $user );
		if ( is_wp_error( $available ) ) {
			$provider_error = true;
			$available_keys = array();
		} else {
			$available_keys = array_keys( $available );
		}

		$primary = Two_Factor_Core::get_primary_provider_for_user( $user );
		if ( is_wp_error( $primary ) ) {
			$provider_error = true;
		} elseif ( is_object( $primary ) && method_exists( $primary, 'get_key' ) ) {
			$primary_key = (string) $primary->get_key();
		}

		foreach ( $supported as $key => $provider ) {
			$supported_list[] = array(
				'key'        => (string) $key,
				'label'      => method_exists( $provider, 'get_label' ) ? (string) $provider->get_label() : (string) $key,
				'configured' => method_exists( $provider, 'is_available_for_user' ) ? (bool) $provider->is_available_for_user( $user ) : false,
				'enabled'    => in_array( $key, $available_keys, true ),
			);
		}

		if ( class_exists( 'Two_Factor_Backup_Codes' ) ) {
			$recovery_count = (int) Two_Factor_Backup_Codes::codes_remaining_for_user( $user );
		}

		if ( get_current_user_id() === (int) $user->ID ) {
			$session_val    = Two_Factor_Core::is_current_user_session_two_factor();
			$session_2fa_at = is_int( $session_val ) ? $session_val : 0;
		}

		$filtered_window = (int) apply_filters( 'two_factor_revalidate_time', WP_MEM_TWO_FACTOR_REVALIDATE_WINDOW, $user->ID, 'display' );
		if ( $filtered_window > 0 ) {
			$revalidate_time = $filtered_window;
		}
	} else {
		$backup_meta = get_user_meta( $user->ID, WP_MEM_TWO_FACTOR_BACKUP_META, true );
		if ( is_array( $backup_meta ) ) {
			$recovery_count = count( $backup_meta );
		}
	}

	$supports_app_pass = function_exists( 'wp_is_application_passwords_available_for_user' )
		? (bool) wp_is_application_passwords_available_for_user( $user )
		: false;

	$profile_url = function_exists( 'admin_url' ) ? esc_url_raw( admin_url( 'profile.php#two-factor-options' ) ) : '';

	return wp_mem_two_factor_resolve_status(
		array(
			'userId'                       => (int) $user->ID,
			'pluginActive'                 => $plugin_active,
			'pluginVersion'                => $plugin_version,
			'storedProviders'              => $stored,
			'supportedProviders'           => $supported_list,
			'availableProviders'           => $available_keys,
			'providerError'                => $provider_error,
			'primaryProvider'              => $primary_key,
			'recoveryCodesRemaining'       => $recovery_count,
			'sessionTwoFactorAt'           => $session_2fa_at,
			'now'                          => $now,
			'revalidateWindow'             => $revalidate_time,
			'supportsApplicationPasswords' => $supports_app_pass,
			'profileUrl'                   => $profile_url,
		)
	);
}

/**
 * Build safe locally derived WordPress URLs for self-service two-factor flows.
 *
 * @return array<string, string>
 */
function wp_mem_two_factor_self_service_urls(): array {
	$profile_url = function_exists( 'admin_url' ) ? esc_url_raw( admin_url( 'profile.php#two-factor-options' ) ) : '';
	$backup_url  = function_exists( 'admin_url' ) ? esc_url_raw( admin_url( 'profile.php#two-factor-backup-codes' ) ) : '';

	if ( wp_mem_two_factor_is_plugin_active() && method_exists( 'Two_Factor_Core', 'get_user_two_factor_revalidate_url' ) ) {
		$revalidate_base = Two_Factor_Core::get_user_two_factor_revalidate_url();
	} elseif ( function_exists( 'site_url' ) ) {
		$revalidate_base = site_url( 'wp-login.php?action=revalidate_2fa', 'login' );
	} else {
		$revalidate_base = '';
	}

	$revalidate_profile = ( '' !== $revalidate_base && '' !== $profile_url )
		? esc_url_raw( add_query_arg( 'redirect_to', rawurlencode( $profile_url ), $revalidate_base ) )
		: $profile_url;
	$revalidate_backup  = ( '' !== $revalidate_base && '' !== $backup_url )
		? esc_url_raw( add_query_arg( 'redirect_to', rawurlencode( $backup_url ), $revalidate_base ) )
		: $backup_url;

	return array(
		'profileUrl'               => $profile_url,
		'backupCodesUrl'           => $backup_url,
		'revalidateProfileUrl'     => $revalidate_profile,
		'revalidateBackupCodesUrl' => $revalidate_backup,
	);
}

/**
 * Initiate the protected self-service flow for the connected user.
 *
 * Never mutates two-factor state, returns secrets, or bypasses proof of possession.
 *
 * @param int    $user_id Connected user ID.
 * @param string $action  Flow action (enroll, manage, recovery, disable, revalidate).
 * @return array|WP_Error
 */
function wp_mem_two_factor_start_flow( int $user_id, string $action ) {
	if ( $user_id <= 0 ) {
		return new WP_Error(
			'wp_mem_two_factor_unauthenticated',
			__( 'You must be signed in to manage two-factor verification.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}

	$status = wp_mem_two_factor_get_user_status( $user_id );

	// Explicitly confirm agents can never directly disable protection.
	if ( 'disable' === $action ) {
		$agent_check = wp_mem_two_factor_authorize_disable(
			array(
				'viaAgent'         => true,
				'authenticated'    => true,
				'actorUserId'      => $user_id,
				'targetUserId'     => $user_id,
				'twoFactorEnabled' => ! empty( $status['enabled'] ),
			)
		);
		if ( ! empty( $agent_check['allowed'] ) ) {
			return new WP_Error(
				'wp_mem_two_factor_agent_forbidden',
				__( 'Second-factor verification cannot be disabled automatically.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	$plan = wp_mem_two_factor_plan_handoff( $status, $action, wp_mem_two_factor_self_service_urls() );
	if ( empty( $plan['ok'] ) ) {
		return new WP_Error(
			$plan['code'] ?? 'wp_mem_two_factor_error',
			$plan['message'] ?? __( 'Unable to start the two-factor self-service flow.', 'wp-mem' ),
			array( 'status' => (int) ( $plan['status'] ?? 400 ) )
		);
	}

	return $plan['data'];
}

/**
 * Share the two-factor status and optional Profile link with the account menu
 * and the server-rendered fallback.
 *
 * @return void
 */
function wp_mem_two_factor_render_workspace_control(): void {
	if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}

	$status = wp_mem_two_factor_get_user_status( get_current_user_id() );
	$state  = $status['status'];

	if ( 'enabled' === $state ) {
		$label = __( 'Two-factor sign-in (On)', 'wp-mem' );
	} elseif ( 'disabled' === $state ) {
		$label = __( 'Two-factor sign-in (Off)', 'wp-mem' );
	} elseif ( 'provider_unavailable' === $state ) {
		$label = __( 'Two-factor sign-in (Action needed)', 'wp-mem' );
	} else {
		$label = __( 'Two-factor sign-in (Unavailable)', 'wp-mem' );
	}

	$url = $status['manageUrl'];
	if ( ! $url && 'plugin_unavailable' === $state && current_user_can( 'activate_plugins' ) ) {
		$url = admin_url( 'plugins.php' );
	}

	echo '<p class="wp-mem-two-factor-control">';
	if ( is_string( $url ) && '' !== $url ) {
		echo '<a data-wm-account-link="two-factor" href="' . esc_url( $url ) . '" data-wm-two-factor-status="' . esc_attr( $state ) . '">'
			. esc_html( $label )
			. '</a>';
	} else {
		echo '<span data-wm-account-link="two-factor" data-wm-two-factor-status="' . esc_attr( $state ) . '">'
			. esc_html( $label )
			. '</span>';
	}
	echo '</p>';
}

/**
 * Permission callback for self-only wp-mem two-factor REST routes.
 *
 * @return bool
 */
function wp_mem_two_factor_rest_permission(): bool {
	return is_user_logged_in() && current_user_can( 'read' );
}

/**
 * Register self-only REST routes backing both workspace clients and WP Abilities.
 *
 * @return void
 */
function wp_mem_two_factor_register_rest_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/two-factor/status',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => static function () {
				return wp_mem_two_factor_get_user_status( get_current_user_id() );
			},
			'permission_callback' => 'wp_mem_two_factor_rest_permission',
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/two-factor/flow',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => static function ( WP_REST_Request $request ) {
				$action = $request->get_param( 'action' );
				$action = is_string( $action ) ? sanitize_key( $action ) : '';
				return wp_mem_two_factor_start_flow( get_current_user_id(), $action );
			},
			'permission_callback' => 'wp_mem_two_factor_rest_permission',
			'args'                => array(
				'action' => array(
					'required' => true,
					'type'     => 'string',
					'enum'     => array( 'enroll', 'manage', 'recovery', 'disable', 'revalidate' ),
				),
			),
		)
	);
}

/**
 * Enqueue the lightweight profile companion script on profile.php so Two-Factor
 * recovery-code generation failures surface an actionable error and password-only
 * enrollment guides the user through required session revalidation.
 *
 * Keeps all verification secrets strictly inside the Two-Factor provider UI.
 *
 * @param string $hook_suffix Current wp-admin screen hook.
 * @return void
 */
function wp_mem_two_factor_enqueue_profile_assets( string $hook_suffix ): void {
	if ( 'profile.php' !== $hook_suffix ) {
		return;
	}
	if ( ! wp_mem_two_factor_is_plugin_active() || ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}

	$dir    = function_exists( 'wp_mem_entry_plugin_dir' ) ? wp_mem_entry_plugin_dir() : rtrim( dirname( __DIR__ ), '/\\' ) . '/';
	$url    = function_exists( 'wp_mem_entry_plugin_url' ) ? wp_mem_entry_plugin_url() : '';
	$script = $dir . 'assets/admin/two-factor-profile.js';
	if ( '' === $url || ! is_file( $script ) ) {
		return;
	}

	$urls            = wp_mem_two_factor_self_service_urls();
	$session_val     = Two_Factor_Core::is_current_user_session_two_factor();
	$session_2fa_ok  = is_int( $session_val ) && $session_val > 0;
	$reval_backup    = $urls['revalidateBackupCodesUrl'];

	wp_enqueue_script(
		'wp-mem-two-factor-profile',
		$url . 'assets/admin/two-factor-profile.js',
		array( 'jquery', 'wp-api-request' ),
		(string) filemtime( $script ),
		true
	);

	$config = wp_mem_two_factor_sanitize_output(
		array(
			'sessionVerified'          => $session_2fa_ok,
			'revalidateBackupCodesUrl' => $reval_backup,
			'revalidateProfileUrl'     => $urls['revalidateProfileUrl'],
			'generatePath'             => 'two-factor/1.0/generate-backup-codes',
			'totpPath'                 => 'two-factor/1.0/totp',
			'postVerifyNotice'         => array(
				'message'     => __( 'Two-factor sign-in is now active. Because this session started with a password only, revalidate your session with a fresh verification code before generating recovery codes.', 'wp-mem' ),
				'actionLabel' => __( 'Revalidate to generate recovery codes', 'wp-mem' ),
				'actionUrl'   => $reval_backup,
			),
			'errors'                   => array(
				'revalidationRequired' => wp_mem_two_factor_map_generation_error(
					array( 'code' => 'revalidation_required', 'status' => 403 ),
					$reval_backup
				),
				'sessionExpired'       => wp_mem_two_factor_map_generation_error(
					array( 'code' => 'rest_cookie_invalid_nonce', 'status' => 403 ),
					$reval_backup
				),
				'forbidden'            => wp_mem_two_factor_map_generation_error(
					array( 'code' => 'rest_forbidden', 'status' => 403 ),
					$reval_backup
				),
				'networkError'         => wp_mem_two_factor_map_generation_error(
					array( 'code' => 'network_error', 'status' => 0 ),
					$reval_backup
				),
				'generic'              => wp_mem_two_factor_map_generation_error(
					array( 'code' => 'generation_failed', 'status' => 500 ),
					$reval_backup
				),
			),
		)
	);

	$json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	wp_add_inline_script(
		'wp-mem-two-factor-profile',
		'window.wpMemTwoFactorProfile = ' . ( $json ?: '{}' ) . ';',
		'before'
	);
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'application_password_did_authenticate', 'wp_mem_two_factor_track_app_password_auth', 10, 1 );
	add_filter( 'authenticate', 'wp_mem_two_factor_fail_closed_authenticate', 31 );
	add_filter( 'two_factor_rest_api_can_edit_user', 'wp_mem_two_factor_guard_rest_disable', 10, 2 );
	add_action( 'wp_mem_entry_switch_controls', 'wp_mem_two_factor_render_workspace_control', 20 );
	add_action( 'admin_enqueue_scripts', 'wp_mem_two_factor_enqueue_profile_assets', 20, 1 );
	add_action( 'rest_api_init', 'wp_mem_two_factor_register_rest_routes' );
}
