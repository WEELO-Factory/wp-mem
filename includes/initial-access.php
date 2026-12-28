<?php
/**
 * Predictable initial access policies for newly created child pages.
 *
 * Extends WordPress draft and private defaults with an explicit, per-parent
 * location policy. Policies apply only once at new-page creation time, never
 * publish publicly, never copy or reuse share links or invitation tokens,
 * never propagate transitively to grandchildren, and never modify existing
 * pages, siblings, moves, copies, or retries.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_INITIAL_ACCESS_POLICY_META' ) ) {
	define( 'WP_MEM_INITIAL_ACCESS_POLICY_META', '_wp_mem_initial_access_policy' );
}
if ( ! defined( 'WP_MEM_INITIAL_ACCESS_APPLIED_META' ) ) {
	define( 'WP_MEM_INITIAL_ACCESS_APPLIED_META', '_wp_mem_initial_access_applied' );
}
if ( ! defined( 'WP_MEM_INITIAL_ACCESS_PRIVATE_META' ) ) {
	define( 'WP_MEM_INITIAL_ACCESS_PRIVATE_META', '_wp_mem_initial_access_private' );
}
if ( ! defined( 'WP_MEM_INITIAL_ACCESS_MAX_GRANTS' ) ) {
	define( 'WP_MEM_INITIAL_ACCESS_MAX_GRANTS', 50 );
}

/**
 * Allowed audience modes for a parent page's initial-access policy.
 *
 * Never includes public publishing; new child pages remain governed by
 * WordPress draft/private defaults unless explicitly published publicly.
 *
 * @return string[]
 */
function wp_mem_initial_access_audiences(): array {
	return array( 'private', 'members', 'parent_collaborators' );
}

/**
 * Allowed page-scoped collaborator levels for policy grants.
 *
 * @return string[]
 */
function wp_mem_initial_access_levels(): array {
	return array( 'view', 'comment', 'edit' );
}

/**
 * Allowed level cap modes when inheriting active parent collaborators.
 *
 * @return string[]
 */
function wp_mem_initial_access_parent_levels(): array {
	return array( 'match', 'view', 'comment', 'edit' );
}

/**
 * Privilege rank for page-scoped access levels.
 *
 * @return array<string, int>
 */
function wp_mem_initial_access_level_ranks(): array {
	return array(
		'view'    => 1,
		'comment' => 2,
		'edit'    => 3,
	);
}

/**
 * Normalize a page-scoped access level ('view', 'comment', 'edit').
 *
 * Rejects 'share', 'admin', 'publish', and unknown values.
 *
 * @param mixed $level Raw level input.
 * @return string Empty string when invalid.
 */
function wp_mem_initial_access_normalize_level( $level ): string {
	if ( ! is_string( $level ) ) {
		return '';
	}
	$normalized = strtolower( trim( $level ) );
	if ( 'read' === $normalized ) {
		return 'view';
	}
	return in_array( $normalized, wp_mem_initial_access_levels(), true ) ? $normalized : '';
}

/**
 * Cap a collaborator's parent grant level by a policy defaultLevel without escalating.
 *
 * @param string $parent_level  Collaborator's active level on the parent ('view'|'comment'|'edit').
 * @param string $default_level Policy cap ('match'|'view'|'comment'|'edit').
 * @return string Effective level ('view'|'comment'|'edit') or empty string if invalid.
 */
function wp_mem_initial_access_cap_level( string $parent_level, string $default_level ): string {
	$ranks = wp_mem_initial_access_level_ranks();
	$base  = wp_mem_initial_access_normalize_level( $parent_level );
	if ( '' === $base || ! isset( $ranks[ $base ] ) ) {
		return '';
	}
	if ( '' === $default_level || 'match' === $default_level ) {
		return $base;
	}
	$cap = wp_mem_initial_access_normalize_level( $default_level );
	if ( '' === $cap || ! isset( $ranks[ $cap ] ) ) {
		return '';
	}
	return $ranks[ $base ] <= $ranks[ $cap ] ? $base : $cap;
}

/**
 * Validate and normalize an initial-access policy payload (pure, CLI-testable).
 *
 * Returns either:
 *   ['ok' => true, 'policy' => ['audience' => ..., 'defaultLevel' => ..., 'grants' => [...]]]
 * or:
 *   ['ok' => false, 'code' => ..., 'message' => ..., 'status' => 400]
 *
 * @param mixed         $input         Raw policy input array.
 * @param callable|null $user_resolver Optional callback(int $user_id): ?array{id:int,name:string,canRead:bool}.
 * @return array<string, mixed>
 */
function wp_mem_initial_access_validate_policy_input( $input, ?callable $user_resolver = null ): array {
	if ( ! is_array( $input ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_policy',
			'message' => 'Initial access policy must be an object.',
			'status'  => 400,
		);
	}

	$raw_audience = $input['audience'] ?? null;
	if ( ! is_string( $raw_audience ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_audience',
			'message' => 'Audience must be one of private, members, or parent_collaborators.',
			'status'  => 400,
		);
	}

	$audience = strtolower( trim( $raw_audience ) );
	if ( ! in_array( $audience, wp_mem_initial_access_audiences(), true ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_audience',
			'message' => 'Audience must be one of private, members, or parent_collaborators. Automatic public publishing is not allowed.',
			'status'  => 400,
		);
	}

	$has_grants = array_key_exists( 'grants', $input ) && null !== $input['grants'];
	$raw_grants = $has_grants ? $input['grants'] : array();
	if ( $has_grants && ! is_array( $raw_grants ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_grants',
			'message' => 'Grants must be an array of member access entries.',
			'status'  => 400,
		);
	}

	$has_default_level = array_key_exists( 'defaultLevel', $input ) && null !== $input['defaultLevel'] && '' !== $input['defaultLevel'];
	$default_level     = '';
	if ( $has_default_level ) {
		if ( ! is_string( $input['defaultLevel'] ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_level',
				'message' => 'Default level must be match, view, comment, or edit.',
				'status'  => 400,
			);
		}
		$default_level = strtolower( trim( $input['defaultLevel'] ) );
		if ( ! in_array( $default_level, wp_mem_initial_access_parent_levels(), true ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_level',
				'message' => 'Default level must be match, view, comment, or edit.',
				'status'  => 400,
			);
		}
	}

	if ( 'private' === $audience ) {
		if ( ! empty( $raw_grants ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_grants',
				'message' => 'A private policy cannot include member grants.',
				'status'  => 400,
			);
		}
		if ( '' !== $default_level ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_level',
				'message' => 'defaultLevel applies only to the parent_collaborators audience.',
				'status'  => 400,
			);
		}
		return array(
			'ok'     => true,
			'policy' => array(
				'audience'     => 'private',
				'defaultLevel' => '',
				'grants'       => array(),
			),
		);
	}

	if ( 'parent_collaborators' === $audience ) {
		if ( ! empty( $raw_grants ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_grants',
				'message' => 'Use audience "members" to specify individual member grants.',
				'status'  => 400,
			);
		}
		return array(
			'ok'     => true,
			'policy' => array(
				'audience'     => 'parent_collaborators',
				'defaultLevel' => '' !== $default_level ? $default_level : 'match',
				'grants'       => array(),
			),
		);
	}

	// audience === 'members'.
	if ( '' !== $default_level ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_level',
			'message' => 'defaultLevel applies only to the parent_collaborators audience.',
			'status'  => 400,
		);
	}

	if ( empty( $raw_grants ) ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_grants',
			'message' => 'Choose at least one workspace member for the members audience.',
			'status'  => 400,
		);
	}

	if ( count( $raw_grants ) > WP_MEM_INITIAL_ACCESS_MAX_GRANTS ) {
		return array(
			'ok'      => false,
			'code'    => 'wp_mem_invalid_grants',
			'message' => 'Too many member entries in initial access policy.',
			'status'  => 400,
		);
	}

	$normalized_grants = array();
	$seen_users        = array();

	foreach ( $raw_grants as $entry ) {
		if ( ! is_array( $entry ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_grants',
				'message' => 'Each grant must specify userId and level.',
				'status'  => 400,
			);
		}

		$raw_uid = $entry['userId'] ?? null;
		if ( ! is_int( $raw_uid ) && ! ( is_string( $raw_uid ) && preg_match( '/^[1-9]\d*$/', $raw_uid ) ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_grant_user',
				'message' => 'Each grant must reference a valid positive userId.',
				'status'  => 400,
			);
		}
		$uid = (int) $raw_uid;
		if ( $uid <= 0 ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_grant_user',
				'message' => 'Each grant must reference a valid positive userId.',
				'status'  => 400,
			);
		}
		if ( isset( $seen_users[ $uid ] ) ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_duplicate_grant_user',
				'message' => 'Each user may appear only once in an initial access policy.',
				'status'  => 400,
			);
		}

		$level = wp_mem_initial_access_normalize_level( $entry['level'] ?? '' );
		if ( '' === $level ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_mem_invalid_level',
				'message' => 'Grant level must be view, comment, or edit.',
				'status'  => 400,
			);
		}

		if ( null !== $user_resolver ) {
			$user = $user_resolver( $uid );
			if ( ! is_array( $user ) || empty( $user['canRead'] ) ) {
				return array(
					'ok'      => false,
					'code'    => 'wp_mem_invalid_grant_user',
					'message' => 'Each policy member must be an existing site user with workspace read access.',
					'status'  => 400,
				);
			}
		}

		$seen_users[ $uid ]  = true;
		$normalized_grants[] = array(
			'userId' => $uid,
			'level'  => $level,
		);
	}

	return array(
		'ok'     => true,
		'policy' => array(
			'audience'     => 'members',
			'defaultLevel' => '',
			'grants'       => $normalized_grants,
		),
	);
}

/**
 * Validate a creation-time initialAccess mode ('inherit' or 'private').
 *
 * @param mixed $value Raw input value.
 * @return string Normalized value ('inherit'|'private') or empty string when invalid.
 */
function wp_mem_initial_access_normalize_choice( $value ): string {
	if ( null === $value ) {
		return 'inherit';
	}
	if ( ! is_string( $value ) ) {
		return '';
	}
	$normalized = strtolower( trim( $value ) );
	return in_array( $normalized, array( 'inherit', 'private' ), true ) ? $normalized : '';
}

/**
 * Resolve the effective initial-access plan for creating a page (pure, CLI-testable).
 *
 * Enforces:
 * - Creation-only behavior (updates, moves, copies, and retries never apply a policy).
 * - Explicit private override always takes precedence over any parent policy.
 * - Root creation (parentId = 0) and missing/inaccessible parents always stay private.
 * - Direct parent policy only (never transitive from ancestors).
 * - Creator rights: requires page creation and page publishing capability to share automatically.
 * - Stale, revoked, expired, invalid, and self grants are skipped cleanly without escalating.
 * - Never triggers public publishing or reuses link/invitation tokens.
 *
 * @param array<string, mixed> $context Resolution inputs.
 * @return array<string, mixed>
 */
function wp_mem_initial_access_resolve_plan( array $context ): array {
	$operation        = isset( $context['operation'] ) ? (string) $context['operation'] : 'create';
	$already_applied  = ! empty( $context['alreadyEvaluated'] );
	$parent_id        = max( 0, (int) ( $context['parentId'] ?? 0 ) );
	$parent_title     = isset( $context['parentTitle'] ) ? (string) $context['parentTitle'] : '';
	$parent_readable  = ! empty( $context['parentAccessible'] );
	$parent_policy    = isset( $context['parentPolicy'] ) && is_array( $context['parentPolicy'] ) ? $context['parentPolicy'] : null;
	$parent_grants    = isset( $context['parentCollaborators'] ) && is_array( $context['parentCollaborators'] ) ? $context['parentCollaborators'] : array();
	$creator_id       = max( 0, (int) ( $context['creatorId'] ?? 0 ) );
	$can_create       = array_key_exists( 'creatorCanCreate', $context ) ? (bool) $context['creatorCanCreate'] : true;
	$can_publish      = array_key_exists( 'creatorCanPublishPages', $context ) ? (bool) $context['creatorCanPublishPages'] : false;
	$explicit_private = ! empty( $context['explicitPrivate'] );
	$user_lookup      = isset( $context['userLookup'] ) && is_callable( $context['userLookup'] ) ? $context['userLookup'] : null;
	$now              = isset( $context['now'] ) ? (int) $context['now'] : time();

	$build = static function (
		string $audience,
		bool $applied,
		string $reason,
		int $source_parent_id,
		array $grants,
		array $skipped,
		string $summary
	) use ( $parent_id, $parent_title, $can_publish ): array {
		return array(
			'parentId'           => $parent_id,
			'parentTitle'        => $parent_title,
			'effectiveAudience'  => $audience,
			'applied'            => $applied,
			'reason'             => $reason,
			'sourceParentId'     => $source_parent_id,
			'canOverridePrivate' => $applied && $can_publish,
			'grants'             => array_values( $grants ),
			'skipped'            => array_values( $skipped ),
			'skippedCount'       => count( $skipped ),
			'summary'            => $summary,
		);
	};

	if ( 'create' !== $operation ) {
		return $build(
			'private',
			false,
			'non_create_operation',
			0,
			array(),
			array(),
			'Existing pages keep their current audience.'
		);
	}

	if ( $already_applied ) {
		return $build(
			'private',
			false,
			'already_evaluated',
			0,
			array(),
			array(),
			'Initial access was already applied at creation.'
		);
	}

	if ( ! $can_create || $creator_id <= 0 ) {
		return $build(
			'private',
			false,
			'creator_cannot_create',
			0,
			array(),
			array(),
			'Private by default.'
		);
	}

	if ( $explicit_private ) {
		$summary = $parent_id > 0 && '' !== $parent_title
			? sprintf( 'Private exception — parent sharing from "%s" will not be applied.', $parent_title )
			: 'Private exception — only you and workspace editors can see this page.';
		return $build(
			'private',
			false,
			'explicit_private_override',
			0,
			array(),
			array(),
			$summary
		);
	}

	if ( $parent_id <= 0 ) {
		return $build(
			'private',
			false,
			'no_parent',
			0,
			array(),
			array(),
			'Private draft — only you and workspace editors can see new top-level pages until shared or published.'
		);
	}

	if ( ! $parent_readable ) {
		return $build(
			'private',
			false,
			'parent_unavailable',
			0,
			array(),
			array(),
			'Private draft — parent policy is unavailable.'
		);
	}

	if ( null === $parent_policy || empty( $parent_policy['audience'] ) ) {
		return $build(
			'private',
			false,
			'no_policy',
			0,
			array(),
			array(),
			'Private draft — no initial access policy is set on this parent.'
		);
	}

	$policy_audience = strtolower( trim( (string) $parent_policy['audience'] ) );
	if ( ! in_array( $policy_audience, wp_mem_initial_access_audiences(), true ) ) {
		return $build(
			'private',
			false,
			'invalid_policy',
			0,
			array(),
			array(),
			'Private draft — parent policy could not be applied.'
		);
	}

	if ( 'private' === $policy_audience ) {
		return $build(
			'private',
			false,
			'policy_private',
			$parent_id,
			array(),
			array(),
			'Private draft — parent policy keeps new child pages private.'
		);
	}

	if ( ! $can_publish ) {
		return $build(
			'private',
			false,
			'creator_lacks_publish_pages',
			0,
			array(),
			array(),
			'Private draft — your account cannot automatically share new pages.'
		);
	}

	$resolved = array();
	$skipped  = array();
	$ranks    = wp_mem_initial_access_level_ranks();

	$resolve_user = static function ( int $uid ) use ( $user_lookup ): ?array {
		if ( $uid <= 0 ) {
			return null;
		}
		if ( null !== $user_lookup ) {
			$u = $user_lookup( $uid );
			return is_array( $u ) ? $u : null;
		}
		return null;
	};

	if ( 'members' === $policy_audience ) {
		$entries = isset( $parent_policy['grants'] ) && is_array( $parent_policy['grants'] ) ? $parent_policy['grants'] : array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				$skipped[] = array( 'userId' => 0, 'reason' => 'invalid_entry' );
				continue;
			}
			$uid   = max( 0, (int) ( $entry['userId'] ?? 0 ) );
			$level = wp_mem_initial_access_normalize_level( $entry['level'] ?? '' );
			if ( $uid <= 0 || '' === $level ) {
				$skipped[] = array( 'userId' => $uid, 'reason' => 'invalid_entry' );
				continue;
			}
			if ( $uid === $creator_id ) {
				$skipped[] = array( 'userId' => $uid, 'reason' => 'creator_self' );
				continue;
			}
			$user = $resolve_user( $uid );
			if ( null === $user || empty( $user['canRead'] ) ) {
				$skipped[] = array( 'userId' => $uid, 'reason' => 'stale_user' );
				continue;
			}
			if ( ! isset( $resolved[ $uid ] ) || $ranks[ $level ] > $ranks[ $resolved[ $uid ]['level'] ] ) {
				$resolved[ $uid ] = array(
					'userId' => $uid,
					'name'   => (string) ( $user['name'] ?? ( 'User #' . $uid ) ),
					'level'  => $level,
				);
			}
		}
	} elseif ( 'parent_collaborators' === $policy_audience ) {
		$cap_mode    = isset( $parent_policy['defaultLevel'] ) ? (string) $parent_policy['defaultLevel'] : 'match';
		$best_active = array();
		$seen_stale  = array();

		foreach ( $parent_grants as $grant ) {
			if ( ! is_array( $grant ) ) {
				continue;
			}
			$grant_page = (int) ( $grant['page_id'] ?? $parent_id );
			if ( $grant_page !== $parent_id ) {
				continue;
			}
			$uid = max( 0, (int) ( $grant['user_id'] ?? ( $grant['userId'] ?? 0 ) ) );
			if ( $uid <= 0 ) {
				continue;
			}
			if ( ! empty( $grant['revoked_at'] ) || ! empty( $grant['revoked'] ) ) {
				$seen_stale[ $uid ] = 'revoked_grant';
				continue;
			}
			$expires_at = (int) ( $grant['expires_at'] ?? 0 );
			if ( ( $expires_at > 0 && $expires_at <= $now ) || ! empty( $grant['expired'] ) ) {
				$seen_stale[ $uid ] = 'expired_grant';
				continue;
			}
			$effective_level = wp_mem_initial_access_cap_level( (string) ( $grant['level'] ?? '' ), $cap_mode );
			if ( '' === $effective_level ) {
				$seen_stale[ $uid ] = 'invalid_level';
				continue;
			}
			if ( ! isset( $best_active[ $uid ] ) || $ranks[ $effective_level ] > $ranks[ $best_active[ $uid ] ] ) {
				$best_active[ $uid ] = $effective_level;
			}
		}

		foreach ( $seen_stale as $uid => $stale_reason ) {
			if ( ! isset( $best_active[ $uid ] ) ) {
				$skipped[] = array( 'userId' => (int) $uid, 'reason' => $stale_reason );
			}
		}

		foreach ( $best_active as $uid => $level ) {
			if ( (int) $uid === $creator_id ) {
				$skipped[] = array( 'userId' => (int) $uid, 'reason' => 'creator_self' );
				continue;
			}
			$user = $resolve_user( (int) $uid );
			if ( null === $user || empty( $user['canRead'] ) ) {
				$skipped[] = array( 'userId' => (int) $uid, 'reason' => 'stale_user' );
				continue;
			}
			$resolved[ (int) $uid ] = array(
				'userId' => (int) $uid,
				'name'   => (string) ( $user['name'] ?? ( 'User #' . $uid ) ),
				'level'  => $level,
			);
		}
	}

	ksort( $resolved, SORT_NUMERIC );
	$grants_list = array_values( $resolved );

	if ( empty( $grants_list ) ) {
		return $build(
			'private',
			false,
			'no_eligible_grants',
			$parent_id,
			array(),
			$skipped,
			'Private draft — parent policy has no eligible collaborators to share with.'
		);
	}

	$parts = array();
	foreach ( $grants_list as $item ) {
		$parts[] = $item['name'] . ' (' . $item['level'] . ')';
	}
	$label_prefix = '' !== $parent_title
		? sprintf( 'Inherited from "%s": ', $parent_title )
		: '';
	$summary      = $label_prefix . 'New child starts as a private draft shared with ' . implode( ', ', $parts ) . '. Never published publicly.';

	return $build(
		$policy_audience,
		true,
		'members' === $policy_audience ? 'policy_members' : 'policy_parent_collaborators',
		$parent_id,
		$grants_list,
		$skipped,
		$summary
	);
}

// ============================================================================
// WordPress integration helpers, persistence, hooks, and REST routes
// ============================================================================

/**
 * Look up a WordPress user eligible to receive a page-scoped sharing grant.
 *
 * @param int $user_id WordPress user ID.
 * @return array{id: int, name: string, email: string, canRead: bool}|null
 */
function wp_mem_initial_access_resolve_wp_user( int $user_id ): ?array {
	if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
		return null;
	}
	$user = get_userdata( $user_id );
	if ( ! ( $user instanceof WP_User ) ) {
		return null;
	}
	if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_user_member_of_blog' ) ) {
		if ( ! is_user_member_of_blog( $user->ID, get_current_blog_id() ) ) {
			return null;
		}
	}
	$can_read = function_exists( 'user_can' ) && user_can( $user->ID, 'read' );
	$name     = '' !== trim( (string) $user->display_name )
		? wp_strip_all_tags( (string) $user->display_name )
		: (string) $user->user_login;

	return array(
		'id'      => (int) $user->ID,
		'name'    => $name,
		'email'   => strtolower( (string) $user->user_email ),
		'canRead' => (bool) $can_read,
	);
}

/**
 * Validate that a post ID refers to a real, non-trashed, non-record WordPress page.
 *
 * @param int $page_id Candidate post ID.
 * @return WP_Post|null
 */
function wp_mem_initial_access_get_valid_parent_page( int $page_id ): ?WP_Post {
	if ( $page_id <= 0 || ! function_exists( 'get_post' ) ) {
		return null;
	}
	$post = get_post( $page_id );
	if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
		return null;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return null;
	}
	if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post->ID ) ) {
		return null;
	}
	return $post;
}

/**
 * Check whether a user can manage (set or clear) the initial-access policy on a page.
 *
 * Changing the audience for future pages requires owner or administrator
 * authority. Editing or resharing an existing page is insufficient.
 *
 * @param int $page_id Page ID.
 * @param int $user_id Optional user ID (defaults to current user).
 * @return bool
 */
function wp_mem_initial_access_can_manage( int $page_id, int $user_id = 0 ): bool {
	$user_id = $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	if ( $user_id <= 0 ) {
		return false;
	}
	$post = wp_mem_initial_access_get_valid_parent_page( $page_id );
	if ( null === $post ) {
		return false;
	}
	if ( function_exists( 'wp_mem_resharing_can_manage_policy' ) ) {
		return wp_mem_sharing_can( $page_id, 'manage_sharing', $user_id );
	}
	return user_can( $user_id, 'edit_post', $page_id )
		&& ( (int) $post->post_author === $user_id || user_can( $user_id, 'manage_options' ) );
}

/**
 * Check whether a user can read a parent page.
 *
 * @param WP_Post $post    Parent page post object.
 * @param int     $user_id User ID.
 * @return bool
 */
function wp_mem_initial_access_can_read_parent( WP_Post $post, int $user_id ): bool {
	if ( $user_id <= 0 ) {
		return false;
	}
	if ( function_exists( 'wp_mem_tree_can_read_page' ) ) {
		return (bool) wp_mem_tree_can_read_page( $post, $user_id );
	}
	if ( $user_id === (int) get_current_user_id() && function_exists( 'wp_mem_document_can_read' ) ) {
		return (bool) wp_mem_document_can_read( $post );
	}
	return function_exists( 'wp_mem_sharing_can' ) && (bool) wp_mem_sharing_can( (int) $post->ID, 'read', $user_id );
}

/**
 * Check whether a user can create pages in WordPress.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function wp_mem_initial_access_can_create_pages( int $user_id ): bool {
	if ( $user_id <= 0 || ! function_exists( 'get_post_type_object' ) ) {
		return false;
	}
	$type = get_post_type_object( 'page' );
	return $type && ! empty( $type->cap->create_posts ) && user_can( $user_id, $type->cap->create_posts );
}

/**
 * Check whether a user can inspect a parent page's initial-access policy.
 *
 * Allowed only for users who can read the parent page AND can either manage
 * its policy or create child pages. Read-only viewers cannot inspect policies.
 *
 * @param int $page_id Page ID.
 * @param int $user_id Optional user ID.
 * @return bool
 */
function wp_mem_initial_access_can_inspect( int $page_id, int $user_id = 0 ): bool {
	$user_id = $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	if ( $user_id <= 0 ) {
		return false;
	}
	$post = wp_mem_initial_access_get_valid_parent_page( $page_id );
	if ( null === $post || ! wp_mem_initial_access_can_read_parent( $post, $user_id ) ) {
		return false;
	}
	return wp_mem_initial_access_can_manage( (int) $post->ID, $user_id )
		|| wp_mem_initial_access_can_create_pages( $user_id );
}

/**
 * Read the raw stored initial-access policy for a parent page.
 *
 * @param int $page_id Parent page ID.
 * @return array<string, mixed>|null
 */
function wp_mem_initial_access_get_policy( int $page_id ): ?array {
	if ( $page_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
		return null;
	}
	$raw = get_post_meta( $page_id, WP_MEM_INITIAL_ACCESS_POLICY_META, true );
	if ( ! is_array( $raw ) || empty( $raw['audience'] ) ) {
		return null;
	}
	$audience = strtolower( trim( (string) $raw['audience'] ) );
	if ( ! in_array( $audience, wp_mem_initial_access_audiences(), true ) ) {
		return null;
	}
	$grants = array();
	if ( 'members' === $audience && isset( $raw['grants'] ) && is_array( $raw['grants'] ) ) {
		foreach ( $raw['grants'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$uid   = max( 0, (int) ( $entry['userId'] ?? 0 ) );
			$level = wp_mem_initial_access_normalize_level( $entry['level'] ?? '' );
			if ( $uid > 0 && '' !== $level ) {
				$grants[] = array(
					'userId' => $uid,
					'level'  => $level,
				);
			}
		}
	}
	$default_level = '';
	if ( 'parent_collaborators' === $audience ) {
		$candidate     = strtolower( trim( (string) ( $raw['defaultLevel'] ?? 'match' ) ) );
		$default_level = in_array( $candidate, wp_mem_initial_access_parent_levels(), true ) ? $candidate : 'match';
	}

	return array(
		'audience'     => $audience,
		'defaultLevel' => $default_level,
		'grants'       => $grants,
		'updatedAt'    => isset( $raw['updatedAt'] ) ? (string) $raw['updatedAt'] : '',
		'updatedBy'    => isset( $raw['updatedBy'] ) ? max( 0, (int) $raw['updatedBy'] ) : 0,
	);
}

/**
 * Format a stored policy for REST/ability responses (no emails or secrets).
 *
 * @param array<string, mixed>|null $policy Stored policy.
 * @return array<string, mixed>|null
 */
function wp_mem_initial_access_format_policy( ?array $policy ): ?array {
	if ( null === $policy ) {
		return null;
	}
	$formatted_grants = array();
	foreach ( $policy['grants'] as $entry ) {
		$uid   = (int) $entry['userId'];
		$user  = wp_mem_initial_access_resolve_wp_user( $uid );
		$stale = null === $user || empty( $user['canRead'] );
		$formatted_grants[] = array(
			'userId' => $uid,
			'name'   => $user ? $user['name'] : sprintf( 'User #%d', $uid ),
			'level'  => (string) $entry['level'],
			'stale'  => $stale,
		);
	}
	return array(
		'audience'     => (string) $policy['audience'],
		'defaultLevel' => (string) ( $policy['defaultLevel'] ?? '' ),
		'grants'       => $formatted_grants,
		'updatedAt'    => (string) ( $policy['updatedAt'] ?? '' ),
		'updatedBy'    => (int) ( $policy['updatedBy'] ?? 0 ),
	);
}

/**
 * List workspace members a manager may select for an initial-access policy.
 *
 * Exposes only ID and display name (never email addresses).
 *
 * @param int $exclude_user_id Optional current user ID to exclude or keep.
 * @return array<int, array{userId: int, name: string}>
 */
function wp_mem_initial_access_list_candidates( int $exclude_user_id = 0 ): array {
	if ( ! function_exists( 'get_users' ) ) {
		return array();
	}
	$users = get_users(
		array(
			'orderby' => 'display_name',
			'order'   => 'ASC',
			'number'  => 100,
		)
	);
	$out = array();
	foreach ( $users as $user ) {
		if ( ! ( $user instanceof WP_User ) ) {
			continue;
		}
		if ( $exclude_user_id > 0 && (int) $user->ID === $exclude_user_id ) {
			continue;
		}
		if ( ! user_can( $user->ID, 'read' ) ) {
			continue;
		}
		$name  = '' !== trim( (string) $user->display_name )
			? wp_strip_all_tags( (string) $user->display_name )
			: (string) $user->user_login;
		$out[] = array(
			'userId' => (int) $user->ID,
			'name'   => $name,
		);
	}
	return $out;
}

/**
 * Compute the effective initial-access preview for creating a new page under a parent.
 *
 * @param int  $parent_id        Direct parent page ID (0 for root).
 * @param int  $creator_id       Creating user ID.
 * @param bool $explicit_private Whether the creator chose an explicit private exception.
 * @return array<string, mixed>
 */
function wp_mem_initial_access_preview_for_parent( int $parent_id, int $creator_id = 0, bool $explicit_private = false ): array {
	$creator_id       = $creator_id > 0 ? $creator_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	$can_create       = wp_mem_initial_access_can_create_pages( $creator_id );
	$can_publish      = $creator_id > 0 && function_exists( 'user_can' ) && user_can( $creator_id, 'publish_pages' );
	$parent_post      = $parent_id > 0 ? wp_mem_initial_access_get_valid_parent_page( $parent_id ) : null;
	$parent_readable  = null !== $parent_post && wp_mem_initial_access_can_read_parent( $parent_post, $creator_id );
	$parent_title     = ( $parent_readable && null !== $parent_post )
		? ( function_exists( 'wp_mem_document_safe_title' ) ? wp_mem_document_safe_title( $parent_post ) : (string) $parent_post->post_title )
		: '';
	$parent_policy    = $parent_readable ? wp_mem_initial_access_get_policy( $parent_id ) : null;
	$parent_grants    = ( $parent_readable && function_exists( 'wp_mem_sharing_get_grants' ) )
		? wp_mem_sharing_get_grants( $parent_id )
		: array();

	$plan = wp_mem_initial_access_resolve_plan(
		array(
			'operation'              => 'create',
			'alreadyEvaluated'       => false,
			'parentId'               => $parent_readable ? $parent_id : 0,
			'parentTitle'            => $parent_title,
			'parentAccessible'       => $parent_readable,
			'parentPolicy'           => $parent_policy,
			'parentCollaborators'    => $parent_grants,
			'creatorId'              => $creator_id,
			'creatorCanCreate'       => $can_create,
			'creatorCanPublishPages' => $can_publish,
			'explicitPrivate'        => $explicit_private,
			'userLookup'             => 'wp_mem_initial_access_resolve_wp_user',
			'now'                    => time(),
		)
	);

	// Keep the response focused on effective preview fields without exposing internal skipped user IDs.
	return array(
		'parentId'           => (int) $plan['parentId'],
		'parentTitle'        => (string) $plan['parentTitle'],
		'effectiveAudience'  => (string) $plan['effectiveAudience'],
		'applied'            => (bool) $plan['applied'],
		'reason'             => (string) $plan['reason'],
		'canOverridePrivate' => (bool) $plan['canOverridePrivate'],
		'grants'             => $plan['grants'],
		'skippedCount'       => (int) $plan['skippedCount'],
		'summary'            => (string) $plan['summary'],
	);
}

/**
 * Build the policy inspection response for a parent page.
 *
 * @param WP_Post $post    Verified readable parent page.
 * @param int     $user_id Current user ID.
 * @return array<string, mixed>
 */
function wp_mem_initial_access_build_page_payload( WP_Post $post, int $user_id ): array {
	$page_id    = (int) $post->ID;
	$can_manage = wp_mem_initial_access_can_manage( $page_id, $user_id );
	$stored     = wp_mem_initial_access_get_policy( $page_id );
	$preview    = wp_mem_initial_access_preview_for_parent( $page_id, $user_id, false );

	return array(
		'pageId'     => $page_id,
		'pageTitle'  => function_exists( 'wp_mem_document_safe_title' ) ? wp_mem_document_safe_title( $post ) : (string) $post->post_title,
		'canManage'  => $can_manage,
		'configured' => null !== $stored,
		'policy'     => $can_manage ? wp_mem_initial_access_format_policy( $stored ) : null,
		'preview'    => $preview,
		'candidates' => $can_manage ? wp_mem_initial_access_list_candidates( $user_id ) : array(),
	);
}

/**
 * Persist a validated initial-access policy on a parent page (does not touch existing children).
 *
 * @param int                  $page_id Parent page ID.
 * @param array<string, mixed> $input   Policy input.
 * @param int                  $user_id Acting user ID.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_initial_access_set_policy( int $page_id, array $input, int $user_id = 0 ) {
	$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
	if ( ! wp_mem_initial_access_can_manage( $page_id, $user_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to manage initial access on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$validated = wp_mem_initial_access_validate_policy_input( $input, 'wp_mem_initial_access_resolve_wp_user' );
	if ( empty( $validated['ok'] ) ) {
		return new WP_Error(
			(string) $validated['code'],
			(string) $validated['message'],
			array( 'status' => (int) $validated['status'] )
		);
	}

	$policy              = $validated['policy'];
	$policy['updatedAt'] = gmdate( 'c' );
	$policy['updatedBy'] = $user_id;

	update_post_meta( $page_id, WP_MEM_INITIAL_ACCESS_POLICY_META, $policy );
	if ( get_post_meta( $page_id, WP_MEM_INITIAL_ACCESS_POLICY_META, true ) !== $policy ) {
		return new WP_Error(
			'wp_mem_initial_access_conflict',
			__( 'The initial access change could not be confirmed. Refresh and retry.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$post = wp_mem_initial_access_get_valid_parent_page( $page_id );
	return wp_mem_initial_access_build_page_payload( $post, $user_id );
}

/**
 * Clear a parent page's initial-access policy (leaves existing children untouched).
 *
 * @param int $page_id Parent page ID.
 * @param int $user_id Acting user ID.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_initial_access_clear_policy( int $page_id, int $user_id = 0 ) {
	$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
	if ( ! wp_mem_initial_access_can_manage( $page_id, $user_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to manage initial access on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	delete_post_meta( $page_id, WP_MEM_INITIAL_ACCESS_POLICY_META );
	if ( metadata_exists( 'post', $page_id, WP_MEM_INITIAL_ACCESS_POLICY_META ) ) {
		return new WP_Error(
			'wp_mem_initial_access_conflict',
			__( 'The initial access change could not be confirmed. Refresh and retry.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$post = wp_mem_initial_access_get_valid_parent_page( $page_id );
	return wp_mem_initial_access_build_page_payload( $post, $user_id );
}

/**
 * Run a page creation callback with a request-scoped explicit private override flag.
 *
 * @param bool     $explicit_private True to suppress parent policy for this creation.
 * @param callable $callback         Creation callback.
 * @return mixed
 */
function wp_mem_initial_access_with_create_override( bool $explicit_private, callable $callback ) {
	$previous                                        = $GLOBALS['wp_mem_initial_access_create_override'] ?? null;
	$GLOBALS['wp_mem_initial_access_create_override'] = $explicit_private;
	try {
		return $callback();
	} finally {
		if ( null === $previous ) {
			unset( $GLOBALS['wp_mem_initial_access_create_override'] );
		} else {
			$GLOBALS['wp_mem_initial_access_create_override'] = $previous;
		}
	}
}

/**
 * Apply the direct parent's initial-access policy once for a newly created page.
 *
 * Strictly creation-only and idempotent: writes _wp_mem_initial_access_applied
 * so retries, updates, moves, and later saves never re-evaluate or re-grant.
 *
 * @param WP_Post $post             Newly persisted page post object.
 * @param int     $creator_id       Creating user ID.
 * @param bool    $explicit_private Whether the creator opted into a private exception.
 * @return array<string, mixed> Plan outcome.
 */
function wp_mem_initial_access_apply_for_new_page( WP_Post $post, int $creator_id, bool $explicit_private = false ): array {
	$post_id = (int) $post->ID;

	$existing_marker = get_post_meta( $post_id, WP_MEM_INITIAL_ACCESS_APPLIED_META, true );
	if ( ! empty( $existing_marker ) ) {
		return wp_mem_initial_access_resolve_plan(
			array(
				'operation'        => 'create',
				'alreadyEvaluated' => true,
			)
		);
	}

	$parent_id       = (int) $post->post_parent;
	$parent_post     = $parent_id > 0 ? wp_mem_initial_access_get_valid_parent_page( $parent_id ) : null;
	$parent_readable = null !== $parent_post && wp_mem_initial_access_can_read_parent( $parent_post, $creator_id );
	$parent_title    = ( $parent_readable && null !== $parent_post && function_exists( 'wp_mem_document_safe_title' ) )
		? wp_mem_document_safe_title( $parent_post )
		: '';
	$parent_policy   = $parent_readable ? wp_mem_initial_access_get_policy( $parent_id ) : null;
	$parent_grants   = ( $parent_readable && function_exists( 'wp_mem_sharing_get_grants' ) )
		? wp_mem_sharing_get_grants( $parent_id )
		: array();

	$can_create   = wp_mem_initial_access_can_create_pages( $creator_id );
	$can_publish  = $creator_id > 0 && user_can( $creator_id, 'publish_pages' );
	$can_share    = $creator_id > 0 && user_can( $creator_id, 'edit_post', $post_id );

	$plan = wp_mem_initial_access_resolve_plan(
		array(
			'operation'              => 'create',
			'alreadyEvaluated'       => false,
			'parentId'               => $parent_readable ? $parent_id : 0,
			'parentTitle'            => $parent_title,
			'parentAccessible'       => $parent_readable,
			'parentPolicy'           => $parent_policy,
			'parentCollaborators'    => $parent_grants,
			'creatorId'              => $creator_id,
			'creatorCanCreate'       => $can_create,
			'creatorCanPublishPages' => $can_publish && $can_share,
			'explicitPrivate'        => $explicit_private,
			'userLookup'             => 'wp_mem_initial_access_resolve_wp_user',
			'now'                    => time(),
		)
	);

	$applied_user_ids = array();
	$now              = time();

	if ( ! empty( $plan['applied'] ) && ! empty( $plan['grants'] )
		&& function_exists( 'wp_mem_sharing_get_grants' )
		&& function_exists( 'wp_mem_sharing_save_grants' )
		&& function_exists( 'wp_mem_sharing_update_user_shared_index' )
		&& function_exists( 'wp_mem_sharing_generate_id' ) ) {

		$planned_entries = array();
		foreach ( $plan['grants'] as $entry ) {
			$uid   = (int) $entry['userId'];
			$level = wp_mem_initial_access_normalize_level( $entry['level'] );
			$user  = wp_mem_initial_access_resolve_wp_user( $uid );
			if ( null === $user || empty( $user['canRead'] ) || '' === $level || $uid === $creator_id ) {
				continue;
			}
			$planned_entries[] = array(
				'uid'   => $uid,
				'email' => $user['email'],
				'level' => $level,
			);
		}

		if ( ! empty( $planned_entries ) ) {
			$grants_persisted = false;
			if ( function_exists( 'wp_mem_sharing_mutate_meta' ) ) {
				$mutation = wp_mem_sharing_mutate_meta(
					$post_id,
					'grants',
					static function ( array $current_grants ) use ( $planned_entries, $post_id, $creator_id, $now ) {
						$added_uids = array();
						foreach ( $planned_entries as $item ) {
							$uid         = (int) $item['uid'];
							$already_has = false;
							foreach ( $current_grants as $existing ) {
								if ( absint( $existing['user_id'] ?? 0 ) === $uid && empty( $existing['revoked_at'] ) ) {
									$already_has = true;
									break;
								}
							}
							if ( $already_has ) {
								continue;
							}
							// Issue an independent direct page grant — never reuse link_id or invite_id.
							$current_grants[] = array(
								'id'         => wp_mem_sharing_generate_id( 'grt' ),
								'page_id'    => $post_id,
								'user_id'    => $uid,
								'email'      => $item['email'],
								'level'      => $item['level'],
								'source'     => 'direct',
								'invite_id'  => '',
								'link_id'    => '',
								'granted_by' => $creator_id,
								'granted_at' => $now,
								'expires_at' => 0,
								'revoked_at' => 0,
							);
							$added_uids[] = $uid;
						}
						return array(
							'changed'    => ! empty( $added_uids ),
							'values'     => $current_grants,
							'added_uids' => $added_uids,
						);
					}
				);
				if ( ! is_wp_error( $mutation ) ) {
					$grants_persisted = true;
					$applied_user_ids = is_array( $mutation['added_uids'] ?? null ) ? $mutation['added_uids'] : array();
				}
			} else {
				$grants     = wp_mem_sharing_get_grants( $post_id );
				$added_uids = array();
				foreach ( $planned_entries as $item ) {
					$uid         = (int) $item['uid'];
					$already_has = false;
					foreach ( $grants as $existing ) {
						if ( is_array( $existing ) && absint( $existing['user_id'] ?? 0 ) === $uid && empty( $existing['revoked_at'] ) ) {
							$already_has = true;
							break;
						}
					}
					if ( $already_has ) {
						continue;
					}
					// Issue an independent direct page grant — never reuse link_id or invite_id.
					$grants[]     = array(
						'id'         => wp_mem_sharing_generate_id( 'grt' ),
						'page_id'    => $post_id,
						'user_id'    => $uid,
						'email'      => $item['email'],
						'level'      => $item['level'],
						'source'     => 'direct',
						'invite_id'  => '',
						'link_id'    => '',
						'granted_by' => $creator_id,
						'granted_at' => $now,
						'expires_at' => 0,
						'revoked_at' => 0,
					);
					$added_uids[] = $uid;
				}
				if ( ! empty( $added_uids ) && wp_mem_sharing_save_grants( $post_id, $grants ) ) {
					$grants_persisted = true;
					$applied_user_ids = $added_uids;
				}
			}

			if ( $grants_persisted ) {
				foreach ( $applied_user_ids as $uid ) {
					if ( function_exists( 'wp_mem_sharing_reconcile_user_shared_index' ) ) {
						wp_mem_sharing_reconcile_user_shared_index( $uid, $post_id );
					} else {
						wp_mem_sharing_update_user_shared_index( $uid, $post_id, true );
					}
				}
			}
		}
	}

	update_post_meta(
		$post_id,
		WP_MEM_INITIAL_ACCESS_APPLIED_META,
		array(
			'evaluatedAt'       => gmdate( 'c', $now ),
			'sourceParentId'    => (int) $plan['sourceParentId'],
			'effectiveAudience' => ! empty( $applied_user_ids ) ? (string) $plan['effectiveAudience'] : 'private',
			'reason'            => (string) $plan['reason'],
			'appliedUserIds'    => $applied_user_ids,
		)
	);

	return $plan;
}

/**
 * Register the creation-time explicit private override post meta on pages so
 * Gutenberg and /wp/v2/pages can send it before first persistence.
 *
 * @return void
 */
function wp_mem_initial_access_register_meta() {
	register_post_meta(
		'page',
		WP_MEM_INITIAL_ACCESS_PRIVATE_META,
		array(
			'type'          => 'boolean',
			'single'        => true,
			'show_in_rest'  => array( 'schema' => array( 'context' => array( 'edit' ) ) ),
			'auth_callback' => static function ( $allowed, $key, $post_id, $user_id ) {
				return $user_id > 0 && user_can( $user_id, 'edit_post', $post_id );
			},
		)
	);
}

/**
 * Capture REST-supplied _wp_mem_initial_access_private before wp_after_insert_post runs,
 * because WordPress REST updates post meta after wp_insert_post/wp_update_post.
 *
 * @param stdClass|WP_Error $prepared Prepared post object.
 * @param WP_REST_Request   $request  REST request.
 * @return stdClass|WP_Error
 */
function wp_mem_initial_access_rest_pre_insert( $prepared, $request ) {
	if ( is_wp_error( $prepared ) || ! ( $request instanceof WP_REST_Request ) ) {
		return $prepared;
	}
	$meta = $request->get_param( 'meta' );
	if ( is_array( $meta ) && array_key_exists( WP_MEM_INITIAL_ACCESS_PRIVATE_META, $meta ) ) {
		$key = ! empty( $prepared->ID ) ? (int) $prepared->ID : 0;
		$GLOBALS['wp_mem_initial_access_rest_private'][ $key ] = ( true === $meta[ WP_MEM_INITIAL_ACCESS_PRIVATE_META ] );
	}
	return $prepared;
}

/**
 * Clear transient REST private-override capture after insertion completes.
 *
 * @param WP_Post $post Inserted or updated post.
 * @return void
 */
function wp_mem_initial_access_rest_after_insert( $post ) {
	if ( $post instanceof WP_Post ) {
		unset( $GLOBALS['wp_mem_initial_access_rest_private'][ (int) $post->ID ] );
	}
	unset( $GLOBALS['wp_mem_initial_access_rest_private'][0] );
}

/**
 * Hook wp_after_insert_post to apply a direct parent's initial-access policy
 * strictly once when a new page is first persisted.
 *
 * @param int          $post_id     Post ID.
 * @param WP_Post      $post        Post object.
 * @param bool         $update      Whether this was an update.
 * @param WP_Post|null $post_before Post object prior to update, or null on insert.
 * @return void
 */
function wp_mem_initial_access_on_after_insert( $post_id, $post, $update, $post_before ) {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
		|| wp_is_post_revision( $post_id )
		|| wp_is_post_autosave( $post_id ) ) {
		return;
	}
	if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
		return;
	}
	if ( in_array( $post->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
		return;
	}
	if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post_id ) ) {
		return;
	}
	if ( ! empty( $GLOBALS['wp_mem_duplicating_page'] ) ) {
		return;
	}

	// Only evaluate on initial creation: fresh insert OR first save out of auto-draft.
	$is_first_save = ! $update || ( $post_before instanceof WP_Post && 'auto-draft' === $post_before->post_status );
	if ( ! $is_first_save ) {
		return;
	}

	$creator_id = (int) get_current_user_id();
	if ( $creator_id <= 0 ) {
		$creator_id = (int) $post->post_author;
	}

	$explicit_private = false;
	if ( array_key_exists( 'wp_mem_initial_access_create_override', $GLOBALS ) ) {
		$explicit_private = (bool) $GLOBALS['wp_mem_initial_access_create_override'];
	} elseif ( isset( $GLOBALS['wp_mem_initial_access_rest_private'][ (int) $post_id ] ) ) {
		$explicit_private = (bool) $GLOBALS['wp_mem_initial_access_rest_private'][ (int) $post_id ];
		unset( $GLOBALS['wp_mem_initial_access_rest_private'][ (int) $post_id ] );
	} elseif ( isset( $GLOBALS['wp_mem_initial_access_rest_private'][0] ) ) {
		$explicit_private = (bool) $GLOBALS['wp_mem_initial_access_rest_private'][0];
		unset( $GLOBALS['wp_mem_initial_access_rest_private'][0] );
	} elseif ( '1' === (string) get_post_meta( $post_id, WP_MEM_INITIAL_ACCESS_PRIVATE_META, true ) ) {
		$explicit_private = true;
	} elseif ( isset( $_POST['wp_mem_initial_access_private_nonce'] )
		&& is_string( $_POST['wp_mem_initial_access_private_nonce'] )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_mem_initial_access_private_nonce'] ) ), 'wp_mem_initial_access_private_' . $post_id ) ) {
		$explicit_private = isset( $_POST['wp_mem_initial_access_private'] ) && '1' === $_POST['wp_mem_initial_access_private'];
	}

	wp_mem_initial_access_apply_for_new_page( $post, $creator_id, $explicit_private );
}

/**
 * Register wp-mem/v1 initial-access REST endpoints.
 *
 * @return void
 */
function wp_mem_initial_access_register_routes() {
	register_rest_route(
		'wp-mem/v1',
		'/initial-access/preview',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_initial_access_rest_preview',
			'permission_callback' => 'wp_mem_initial_access_rest_auth_check',
			'args'                => array(
				'parentId'      => array(
					'default' => 0,
				),
				'initialAccess' => array(
					'default' => 'inherit',
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/initial-access/pages/(?P<id>\d+)',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_initial_access_rest_get',
				'permission_callback' => 'wp_mem_initial_access_rest_auth_check',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE . ',' . WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_initial_access_rest_set',
				'permission_callback' => 'wp_mem_initial_access_rest_auth_check',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_initial_access_rest_clear',
				'permission_callback' => 'wp_mem_initial_access_rest_auth_check',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			),
		)
	);
}

/**
 * Base authentication check for initial-access REST routes.
 *
 * @return bool|WP_Error
 */
function wp_mem_initial_access_rest_auth_check() {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_initial_access_unauthorized',
			__( 'Authentication required.', 'wp-mem' ),
			array( 'status' => 401 )
		);
	}
	return true;
}

/**
 * GET /wp-mem/v1/initial-access/preview
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_initial_access_rest_preview( WP_REST_Request $request ) {
	$user_id = (int) get_current_user_id();
	if ( ! wp_mem_initial_access_can_create_pages( $user_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to create pages.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$raw_parent = $request->get_param( 'parentId' );
	if ( is_string( $raw_parent ) && '' !== $raw_parent && ! preg_match( '/^\d+$/', $raw_parent ) ) {
		return new WP_Error(
			'wp_mem_invalid_parent',
			__( 'Parent page ID must be zero or a positive integer.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	if ( is_int( $raw_parent ) && $raw_parent < 0 ) {
		return new WP_Error(
			'wp_mem_invalid_parent',
			__( 'Parent page ID must be zero or a positive integer.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	$parent_id = (int) $raw_parent;

	$choice = wp_mem_initial_access_normalize_choice( $request->get_param( 'initialAccess' ) );
	if ( '' === $choice ) {
		return new WP_Error(
			'wp_mem_invalid_initial_access',
			__( 'initialAccess must be inherit or private.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $parent_id > 0 ) {
		$parent_post = wp_mem_initial_access_get_valid_parent_page( $parent_id );
		if ( null === $parent_post || ! wp_mem_initial_access_can_read_parent( $parent_post, $user_id ) ) {
			return new WP_Error(
				'wp_mem_invalid_parent',
				__( 'The selected parent page is unavailable.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	return rest_ensure_response(
		wp_mem_initial_access_preview_for_parent( $parent_id, $user_id, 'private' === $choice )
	);
}

/**
 * GET /wp-mem/v1/initial-access/pages/{id}
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_initial_access_rest_get( WP_REST_Request $request ) {
	$page_id = absint( $request['id'] );
	$user_id = (int) get_current_user_id();

	if ( ! wp_mem_initial_access_can_inspect( $page_id, $user_id ) ) {
		return new WP_Error(
			'wp_mem_initial_access_forbidden',
			__( 'You do not have permission to inspect initial access on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$post = wp_mem_initial_access_get_valid_parent_page( $page_id );
	return rest_ensure_response( wp_mem_initial_access_build_page_payload( $post, $user_id ) );
}

/**
 * POST / PUT /wp-mem/v1/initial-access/pages/{id}
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_initial_access_rest_set( WP_REST_Request $request ) {
	$page_id = absint( $request['id'] );
	$params  = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_params();
	}

	$result = wp_mem_initial_access_set_policy( $page_id, is_array( $params ) ? $params : array(), (int) get_current_user_id() );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response( $result );
}

/**
 * DELETE /wp-mem/v1/initial-access/pages/{id}
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_initial_access_rest_clear( WP_REST_Request $request ) {
	$page_id = absint( $request['id'] );
	$result  = wp_mem_initial_access_clear_policy( $page_id, (int) get_current_user_id() );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return rest_ensure_response( $result );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'init', 'wp_mem_initial_access_register_meta' );
	add_action( 'rest_api_init', 'wp_mem_initial_access_register_routes' );
	add_filter( 'rest_pre_insert_page', 'wp_mem_initial_access_rest_pre_insert', 10, 2 );
	add_action( 'rest_after_insert_page', 'wp_mem_initial_access_rest_after_insert', 10, 1 );
	add_action( 'wp_after_insert_post', 'wp_mem_initial_access_on_after_insert', 20, 4 );
}
