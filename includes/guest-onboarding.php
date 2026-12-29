<?php
/**
 * Page-scoped guest onboarding and least-privilege isolation for wp-mem.
 *
 * Extends the existing per-page invitation and grant records in includes/sharing.php
 * so an invited email recipient without a workspace account can establish their own
 * least-privilege WordPress identity (`subscriber` + site-scoped guest marker) through
 * WordPress core's wp-login.php without enabling broad public registration.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_GUEST_ACCOUNT_OPTION' ) ) {
	define( 'WP_MEM_GUEST_ACCOUNT_OPTION', 'wp_mem_guest_account' );
}

if ( ! defined( 'WP_MEM_GUEST_LOGIN_ACTION' ) ) {
	define( 'WP_MEM_GUEST_LOGIN_ACTION', 'wp_mem_invite' );
}

if ( ! defined( 'WP_MEM_GUEST_MIN_PASSWORD_LEN' ) ) {
	define( 'WP_MEM_GUEST_MIN_PASSWORD_LEN', 8 );
}

/**
 * Return workspace object post types supported by scoped guest invitations.
 *
 * Shares the same supported object types as the per-object permission model
 * (pages, posts, database records, and databases).
 *
 * @return string[]
 */
function wp_mem_guest_supported_object_types(): array {
	if ( function_exists( 'wp_mem_permissions_object_types' ) ) {
		return wp_mem_permissions_object_types();
	}
	$doc_types = ( defined( 'WP_MEM_DOCUMENT_TYPES' ) && is_array( WP_MEM_DOCUMENT_TYPES ) )
		? WP_MEM_DOCUMENT_TYPES
		: array( 'page', 'post', 'wp_mem_record' );
	return array_values( array_unique( array_merge( $doc_types, array( 'wp_mem_db' ) ) ) );
}

/**
 * Pure check for whether a candidate target post type and status are valid for
 * issuing, inspecting, or redeeming a scoped guest invitation.
 *
 * @param mixed $post_type   WordPress post type.
 * @param mixed $post_status WordPress post status.
 */
function wp_mem_guest_is_supported_target( mixed $post_type, mixed $post_status ): bool {
	if ( ! is_string( $post_type ) || ! is_string( $post_status ) ) {
		return false;
	}
	if ( ! in_array( $post_type, wp_mem_guest_supported_object_types(), true ) ) {
		return false;
	}
	if ( in_array( $post_status, array( 'trash', 'auto-draft', 'inherit', '' ), true ) ) {
		return false;
	}
	return true;
}

/**
 * Return the workspace hash route for a redeemed invitation target.
 *
 * @param string $post_type Target object post type.
 * @param int    $object_id Target object post ID.
 */
function wp_mem_guest_target_route( string $post_type, int $object_id ): string {
	$object_id = abs( (int) $object_id );
	return ( 'wp_mem_db' === (string) $post_type ? '#/database/' : '#/read/' ) . $object_id;
}

/**
 * Shared, scoped object resolver for issuing, inspecting, and redeeming invitations
 * across all supported workspace types (pages, posts, database records, and databases).
 *
 * @param int|WP_Post $object_or_id Candidate post object or ID.
 */
function wp_mem_guest_resolve_target_object( mixed $object_or_id ): ?object {
	if ( function_exists( 'wp_mem_permissions_get_object' ) ) {
		return wp_mem_permissions_get_object( $object_or_id );
	}
	if ( ! function_exists( 'get_post' ) ) {
		return null;
	}
	$id   = is_object( $object_or_id ) && isset( $object_or_id->ID ) ? abs( (int) $object_or_id->ID ) : abs( (int) $object_or_id );
	$post = is_object( $object_or_id ) ? $object_or_id : get_post( $id );
	if ( ! is_object( $post ) ) {
		return null;
	}
	if ( class_exists( 'WP_Post' ) && ! ( $post instanceof WP_Post ) ) {
		return null;
	}
	if ( isset( $post->post_type ) || isset( $post->post_status ) ) {
		return wp_mem_guest_is_supported_target( (string) ( $post->post_type ?? '' ), (string) ( $post->post_status ?? '' ) ) ? $post : null;
	}
	return class_exists( 'WP_Post' ) ? null : $post;
}

/**
 * Normalize an email address for strict case-insensitive recipient binding.
 *
 * @param mixed $email Raw email string.
 * @return string Lowercase normalized email or empty string when invalid.
 */
function wp_mem_guest_normalize_email( mixed $email ): string {
	$raw = strtolower( trim( (string) $email ) );
	if ( '' === $raw ) {
		return '';
	}
	if ( function_exists( 'sanitize_email' ) && function_exists( 'is_email' ) ) {
		$clean = strtolower( sanitize_email( $raw ) );
		return ( '' !== $clean && is_email( $clean ) ) ? $clean : '';
	}
	return filter_var( $raw, FILTER_VALIDATE_EMAIL ) ? $raw : '';
}

/**
 * Validate a guest onboarding password against basic safety constraints.
 *
 * @param mixed $password Raw password candidate.
 * @return array{valid: bool, code: string, message: string}
 */
function wp_mem_guest_validate_password( mixed $password ): array {
	if ( ! is_string( $password ) ) {
		return array(
			'valid'   => false,
			'code'    => 'wp_mem_invalid_password',
			'message' => 'Choose a password with at least 8 characters.',
		);
	}
	if ( false !== strpos( $password, "\0" ) ) {
		return array(
			'valid'   => false,
			'code'    => 'wp_mem_invalid_password',
			'message' => 'Password contains unsupported characters.',
		);
	}
	$len = strlen( $password );
	if ( '' === trim( $password ) || $len < WP_MEM_GUEST_MIN_PASSWORD_LEN ) {
		return array(
			'valid'   => false,
			'code'    => 'wp_mem_invalid_password',
			'message' => 'Choose a password with at least 8 characters.',
		);
	}
	if ( $len > 4096 ) {
		return array(
			'valid'   => false,
			'code'    => 'wp_mem_invalid_password',
			'message' => 'Password is too long.',
		);
	}
	return array(
		'valid'   => true,
		'code'    => 'ok',
		'message' => '',
	);
}

/**
 * Derive a unique, safe WordPress user_login from an invited email address.
 *
 * @param string        $email  Normalized email address.
 * @param callable|null $exists Optional predicate fn(string $login): bool.
 */
function wp_mem_guest_generate_username( string $email, ?callable $exists = null ): string {
	$clean = wp_mem_guest_normalize_email( $email );
	$local = '' !== $clean ? (string) strstr( $clean, '@', true ) : '';
	if ( function_exists( 'sanitize_user' ) ) {
		$base = sanitize_user( $local, true );
	} else {
		$base = preg_replace( '/[^a-z0-9._-]/', '', strtolower( $local ) );
	}
	$base = trim( (string) $base, '._-' );
	if ( '' === $base ) {
		$base = 'guest';
	}
	if ( strlen( $base ) > 48 ) {
		$base = substr( $base, 0, 48 );
	}

	if ( null === $exists && function_exists( 'username_exists' ) ) {
		$exists = static function ( $candidate ) {
			return (bool) username_exists( $candidate );
		};
	}

	$candidate = $base;
	if ( ! is_callable( $exists ) || ! $exists( $candidate ) ) {
		return $candidate;
	}

	for ( $i = 2; $i <= 50; $i++ ) {
		$next = substr( $base, 0, 58 - strlen( (string) $i ) ) . '-' . $i;
		if ( ! $exists( $next ) ) {
			return $next;
		}
	}

	$suffix = substr( hash( 'sha256', $clean . '|' . microtime( true ) ), 0, 10 );
	return substr( $base, 0, 49 ) . '-' . $suffix;
}

/**
 * Evaluate an invitation state for onboarding, sign-in handoff, or redemption.
 *
 * Pure decision function shared by unit tests, wp-login.php onboarding, and
 * authenticated REST / Abilities redemption.
 *
 * @param array<string, mixed> $context {
 *     @type array|null $invite           Stored invitation record or null.
 *     @type int        $now              Current Unix timestamp.
 *     @type int        $targetPageId     Requested page ID (0 if resolved from index).
 *     @type bool       $targetPageValid  Whether the target page exists and is shareable.
 *     @type int        $existingUserId   Existing WP user ID matching invite email (0 if none).
 *     @type int        $currentUserId    Signed-in WP user ID (0 if anonymous).
 *     @type string     $currentUserEmail Signed-in WP user email (empty if anonymous).
 *     @type bool       $hasActiveGrant   Whether accepting user still has an active grant from this invite.
 * }
 * @return array{allowed: bool, action: string, code: string, status: int, message: string, level: string}
 */
function wp_mem_guest_evaluate_invite( array $context ): array {
	$invite      = isset( $context['invite'] ) && is_array( $context['invite'] ) ? $context['invite'] : null;
	$now         = isset( $context['now'] ) ? (int) $context['now'] : time();
	$page_valid  = ! empty( $context['targetPageValid'] );
	$target_page = isset( $context['targetPageId'] ) ? (int) $context['targetPageId'] : 0;
	$target_type = isset( $context['targetPostType'] ) ? strtolower( trim( (string) $context['targetPostType'] ) ) : '';

	if ( '' !== $target_type && ! in_array( $target_type, wp_mem_guest_supported_object_types(), true ) ) {
		$page_valid = false;
	}

	if ( ! $page_valid || null === $invite ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_invalid',
			'status'  => 403,
			'message' => 'This invitation is invalid or has been revoked.',
			'level'   => '',
		);
	}

	$invite_page_id = (int) ( $invite['page_id'] ?? 0 );
	if ( $invite_page_id <= 0 || ( $target_page > 0 && $target_page !== $invite_page_id ) ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_invalid',
			'status'  => 403,
			'message' => 'This invitation is not valid for this page.',
			'level'   => '',
		);
	}

	$status = strtolower( trim( (string) ( $invite['status'] ?? 'pending' ) ) );
	if ( ! empty( $invite['revoked_at'] ) || 'revoked' === $status ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_revoked',
			'status'  => 403,
			'message' => 'This invitation has been revoked.',
			'level'   => '',
		);
	}

	$expires_at = (int) ( $invite['expires_at'] ?? 0 );
	if ( $expires_at > 0 && $expires_at <= $now ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_expired',
			'status'  => 403,
			'message' => 'This invitation has expired.',
			'level'   => '',
		);
	}

	$invited_email = wp_mem_guest_normalize_email( $invite['email'] ?? '' );
	if ( '' === $invited_email ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_invalid',
			'status'  => 403,
			'message' => 'This invitation is no longer valid.',
			'level'   => '',
		);
	}

	$raw_level = strtolower( trim( (string) ( $invite['level'] ?? 'view' ) ) );
	if ( 'read' === $raw_level ) {
		$raw_level = 'view';
	}
	if ( ! in_array( $raw_level, array( 'view', 'comment', 'edit' ), true ) ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_invalid',
			'status'  => 403,
			'message' => 'This invitation is no longer valid.',
			'level'   => '',
		);
	}
	if ( 'wp_mem_db' === $target_type && 'comment' === $raw_level ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_invalid',
			'status'  => 403,
			'message' => 'This database invitation has an unsupported access level.',
			'level'   => '',
		);
	}

	$comments_open   = ! array_key_exists( 'commentsOpen', $context ) || ! empty( $context['commentsOpen'] );
	$effective_level = ( 'comment' === $raw_level && ! $comments_open ) ? 'view' : $raw_level;

	$current_uid   = isset( $context['currentUserId'] ) ? (int) $context['currentUserId'] : 0;
	$current_email = wp_mem_guest_normalize_email( $context['currentUserEmail'] ?? '' );
	$existing_uid  = isset( $context['existingUserId'] ) ? (int) $context['existingUserId'] : 0;
	$accepted_by   = (int) ( $invite['accepted_by'] ?? 0 );

	if ( 'accepted' === $status ) {
		// Unauthenticated visitors can never replay an already-accepted invitation.
		if ( $current_uid <= 0 || $accepted_by <= 0 || $accepted_by !== $current_uid ) {
			return array(
				'allowed' => false,
				'action'  => 'reject',
				'code'    => 'wp_mem_invite_used',
				'status'  => 403,
				'message' => 'This invitation has already been used.',
				'level'   => '',
			);
		}
		if ( $current_email !== $invited_email ) {
			return array(
				'allowed' => false,
				'action'  => 'reject',
				'code'    => 'wp_mem_invite_wrong_email',
				'status'  => 403,
				'message' => 'This invitation was issued for a different email address.',
				'level'   => '',
			);
		}
		// Reject replay if the grant issued from this invitation was subsequently revoked.
		if ( empty( $context['hasActiveGrant'] ) ) {
			return array(
				'allowed' => false,
				'action'  => 'reject',
				'code'    => 'wp_mem_invite_revoked',
				'status'  => 403,
				'message' => 'Access from this invitation is no longer active.',
				'level'   => '',
			);
		}
		return array(
			'allowed' => true,
			'action'  => 'already_redeemed',
			'code'    => 'ok',
			'status'  => 200,
			'message' => '',
			'level'   => $effective_level,
		);
	}

	if ( 'pending' !== $status ) {
		return array(
			'allowed' => false,
			'action'  => 'reject',
			'code'    => 'wp_mem_invite_invalid',
			'status'  => 403,
			'message' => 'This invitation is no longer valid.',
			'level'   => '',
		);
	}

	if ( $current_uid > 0 ) {
		if ( '' === $current_email || $current_email !== $invited_email ) {
			return array(
				'allowed' => false,
				'action'  => 'reject',
				'code'    => 'wp_mem_invite_wrong_email',
				'status'  => 403,
				'message' => 'This invitation was issued for a different email address.',
				'level'   => '',
			);
		}
		return array(
			'allowed' => true,
			'action'  => 'redeem_existing',
			'code'    => 'ok',
			'status'  => 200,
			'message' => '',
			'level'   => $effective_level,
		);
	}

	if ( $existing_uid > 0 ) {
		return array(
			'allowed' => true,
			'action'  => 'sign_in_existing',
			'code'    => 'existing_account',
			'status'  => 200,
			'message' => 'An account already exists for this email address. Sign in to accept the invitation.',
			'level'   => $effective_level,
		);
	}

	return array(
		'allowed' => true,
		'action'  => 'onboard_new_guest',
		'code'    => 'new_guest',
		'status'  => 200,
		'message' => '',
		'level'   => $effective_level,
	);
}

/**
 * Determine whether a user's roles and capabilities remain strictly least-privilege guest scope.
 *
 * @param string[]            $roles Assigned WordPress roles.
 * @param array<string, bool> $caps  Effective capabilities map.
 */
function wp_mem_guest_is_least_privilege( array $roles, array $caps = array() ): bool {
	$normalized_roles = array_values( array_filter( array_map( 'strval', $roles ) ) );
	if ( array( 'subscriber' ) !== $normalized_roles ) {
		return false;
	}

	$elevated_caps = array(
		'edit_posts',
		'edit_pages',
		'publish_posts',
		'publish_pages',
		'delete_posts',
		'delete_pages',
		'read_private_pages',
		'read_private_posts',
		'upload_files',
		'list_users',
		'create_users',
		'edit_users',
		'delete_users',
		'promote_users',
		'manage_options',
		'moderate_comments',
	);
	foreach ( $elevated_caps as $cap ) {
		if ( ! empty( $caps[ $cap ] ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Decide account role and guest-marker assignment when redeeming an invitation.
 *
 * Existing accounts always preserve their existing roles and membership and are
 * never downgraded or elevated. Only newly created invitation accounts receive
 * the least-privilege `subscriber` role and site-scoped guest marker.
 *
 * @param array{existingUser: bool, existingRoles?: string[]} $context Decision inputs.
 * @return array{createUser: bool, assignedRole: string, markGuestOnly: bool, preservedRoles: string[]}
 */
function wp_mem_guest_role_plan( array $context ): array {
	if ( ! empty( $context['existingUser'] ) ) {
		$roles = isset( $context['existingRoles'] ) && is_array( $context['existingRoles'] )
			? array_values( array_map( 'strval', $context['existingRoles'] ) )
			: array();
		return array(
			'createUser'     => false,
			'assignedRole'   => '',
			'markGuestOnly'  => false,
			'preservedRoles' => $roles,
		);
	}

	return array(
		'createUser'     => true,
		'assignedRole'   => 'subscriber',
		'markGuestOnly'  => true,
		'preservedRoles' => array( 'subscriber' ),
	);
}

/**
 * Pure resource-scoping policy check for a page-scoped guest account.
 *
 * Verifies that a guest sees only explicitly granted pages and attachments on
 * those pages—never unshared parents, children, siblings, databases, records,
 * unattached media, or member administration.
 *
 * @param array<string, mixed> $context {
 *     @type bool     $isScopedGuest    Whether the user is a page-scoped guest account.
 *     @type string   $resourceType     'page'|'post'|'wp_mem_db'|'wp_mem_record'|'attachment'|'users'.
 *     @type int      $resourceId       Resource post ID (or 0 for collection/admin).
 *     @type int      $parentId         Parent post ID (used for attachments).
 *     @type string   $requestedAction  'read'|'comment'|'edit'|'share'|'manage_users'.
 *     @type array    $grantedPages     Map of pageId => 'view'|'comment'|'edit'.
 * }
 */
function wp_mem_guest_resource_allowed( array $context ): bool {
	if ( empty( $context['isScopedGuest'] ) ) {
		return false;
	}

	$type   = strtolower( trim( (string) ( $context['resourceType'] ?? '' ) ) );
	$action = strtolower( trim( (string) ( $context['requestedAction'] ?? 'read' ) ) );
	$id     = (int) ( $context['resourceId'] ?? 0 );
	$parent = (int) ( $context['parentId'] ?? 0 );
	$grants = isset( $context['grantedPages'] ) && is_array( $context['grantedPages'] )
		? $context['grantedPages']
		: array();

	if ( 'users' === $type || 'manage_users' === $action || 'share' === $action ) {
		return false;
	}

	$ranks = array(
		'read'    => 1,
		'view'    => 1,
		'comment' => 2,
		'edit'    => 3,
	);
	if ( ! isset( $ranks[ $action ] ) ) {
		return false;
	}

	if ( 'wp_mem_db' === $type ) {
		if ( 'comment' === $action || $id <= 0 || ! isset( $grants[ $id ] ) ) {
			return false;
		}
		$granted_level = strtolower( trim( (string) $grants[ $id ] ) );
		if ( 'comment' === $granted_level ) {
			$granted_level = 'view';
		}
		return isset( $ranks[ $granted_level ] ) && $ranks[ $granted_level ] >= $ranks[ $action ];
	}

	if ( 'wp_mem_record' === $type ) {
		if ( $id <= 0 || $parent <= 0 || ! isset( $grants[ $parent ] ) ) {
			return false;
		}
		$parent_level = strtolower( trim( (string) $grants[ $parent ] ) );
		if ( ! isset( $ranks[ $parent_level ] ) || $ranks[ $parent_level ] < $ranks['read'] ) {
			return false;
		}
		// Narrower object restrictions (private records or another user's draft) stay hidden unless directly granted.
		if ( ! empty( $context['isRestricted'] ) ) {
			if ( ! isset( $grants[ $id ] ) ) {
				return false;
			}
			$direct_level = strtolower( trim( (string) $grants[ $id ] ) );
			return isset( $ranks[ $direct_level ] ) && $ranks[ $direct_level ] >= $ranks[ $action ];
		}
		// Creator's own draft record requires edit permission on the parent database.
		if ( ! empty( $context['isOwnDraft'] ) ) {
			return 'edit' === $parent_level;
		}
		if ( 'edit' === $parent_level ) {
			return true;
		}
		return 'read' === $action || 'view' === $action;
	}

	if ( 'attachment' === $type ) {
		if ( 'read' !== $action && 'view' !== $action ) {
			return false;
		}
		if ( $parent <= 0 ) {
			return false;
		}
		if ( ! empty( $context['parentReadable'] ) ) {
			return true;
		}
		if ( ! isset( $grants[ $parent ] ) ) {
			return false;
		}
		$parent_level = strtolower( trim( (string) $grants[ $parent ] ) );
		return isset( $ranks[ $parent_level ] ) && $ranks[ $parent_level ] >= $ranks['read'];
	}

	if ( ! in_array( $type, array( 'page', 'post' ), true ) || $id <= 0 ) {
		return false;
	}

	if ( ! isset( $grants[ $id ] ) ) {
		return false;
	}

	$granted_level = strtolower( trim( (string) $grants[ $id ] ) );
	return isset( $ranks[ $granted_level ] ) && $ranks[ $granted_level ] >= $ranks[ $action ];
}

/**
 * Determine whether an account remains a scoped guest based on its site-scoped
 * guest marker and WordPress roles.
 *
 * Extra individual capabilities (such as `upload_files` added by a plugin or
 * administrator) never drop scoped-guest isolation while the guest marker stays
 * in place. Only explicit promotion to a non-subscriber site role or network
 * super-admin status converts a guest into a regular site member.
 *
 * @param bool     $has_guest_marker Whether WP_MEM_GUEST_ACCOUNT_OPTION is set for this site.
 * @param string[] $roles            Assigned WordPress roles on this site.
 * @param bool     $is_super_admin   Whether the user is a multisite network super admin.
 */
function wp_mem_guest_is_scoped_account( bool $has_guest_marker, array $roles, bool $is_super_admin = false ): bool {
	if ( ! $has_guest_marker || $is_super_admin ) {
		return false;
	}
	foreach ( $roles as $role ) {
		$slug = trim( (string) $role );
		if ( '' !== $slug && 'subscriber' !== $slug ) {
			return false;
		}
	}
	return true;
}

/**
 * Determine whether a WordPress user is currently a scoped guest account on this site.
 *
 * Returns false if the user is not flagged as a guest or if an administrator later
 * promoted them to a non-subscriber site role or network super-admin status.
 * Extra capabilities on a guest-marked subscriber account never lift isolation.
 *
 * @param int $user_id Optional user ID (defaults to current user).
 */
function wp_mem_guest_is_scoped_guest( int $user_id = 0 ): bool {
	if ( ! function_exists( 'get_user_option' ) || ! function_exists( 'get_userdata' ) ) {
		return false;
	}
	$user_id = $user_id > 0 ? absint( $user_id ) : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
	if ( $user_id <= 0 ) {
		return false;
	}
	$has_marker = (bool) get_user_option( WP_MEM_GUEST_ACCOUNT_OPTION, $user_id );
	if ( ! $has_marker ) {
		return false;
	}
	$user = get_userdata( $user_id );
	if ( ! ( $user instanceof WP_User ) ) {
		return false;
	}
	$roles          = is_array( $user->roles ) ? $user->roles : array();
	$is_super_admin = function_exists( 'is_multisite' ) && is_multisite()
		&& function_exists( 'is_super_admin' ) && is_super_admin( $user_id );
	return wp_mem_guest_is_scoped_account( $has_marker, $roles, $is_super_admin );
}

/**
 * Build the core wp-login.php onboarding URL for an email invitation.
 *
 * @param int    $page_id   Target page ID (0 when omitted).
 * @param string $raw_token Raw invitation token.
 */
function wp_mem_guest_login_url( int $page_id, string $raw_token ): string {
	$args = array(
		'action'        => WP_MEM_GUEST_LOGIN_ACTION,
		'wp_mem_invite' => rawurlencode( trim( (string) $raw_token ) ),
	);
	$page_id = absint( $page_id );
	if ( $page_id > 0 ) {
		$args['wp_mem_page'] = $page_id;
	}
	return add_query_arg( $args, site_url( 'wp-login.php', 'login' ) );
}

/**
 * Resolve an invitation record and target workspace object from a raw opaque token.
 *
 * @param string $raw_token Raw invitation token.
 * @param int    $page_id   Optional target object ID.
 * @return array{pageId: int, post: WP_Post|null, postType: string, invites: array, index: int, invite: array|null}
 */
function wp_mem_guest_find_invite_by_token( string $raw_token, int $page_id = 0 ): array {
	$raw_token = trim( sanitize_text_field( (string) $raw_token ) );
	$page_id   = absint( $page_id );

	if ( '' === $raw_token || ! function_exists( 'wp_mem_sharing_hash_token' ) ) {
		return array(
			'pageId'   => 0,
			'post'     => null,
			'postType' => '',
			'invites'  => array(),
			'index'    => -1,
			'invite'   => null,
		);
	}

	$token_hash = wp_mem_sharing_hash_token( $raw_token );
	if ( $page_id <= 0 ) {
		$index   = get_option( 'wp_mem_sharing_invite_index', array() );
		$page_id = is_array( $index ) && isset( $index[ $token_hash ] ) ? absint( $index[ $token_hash ] ) : 0;
	}

	$post = $page_id > 0 ? wp_mem_guest_resolve_target_object( $page_id ) : null;
	if ( ! ( $post instanceof WP_Post ) ) {
		return array(
			'pageId'   => $page_id,
			'post'     => null,
			'postType' => '',
			'invites'  => array(),
			'index'    => -1,
			'invite'   => null,
		);
	}

	$invites = wp_mem_sharing_get_invites( $page_id );
	$matched = null;
	$idx     = -1;
	foreach ( $invites as $i => $invite ) {
		if ( ! is_array( $invite ) ) {
			continue;
		}
		$stored_hash = (string) ( $invite['token_hash'] ?? '' );
		if ( '' !== $stored_hash && hash_equals( $stored_hash, $token_hash ) ) {
			$matched = $invite;
			$idx     = $i;
			break;
		}
	}

	return array(
		'pageId'   => $page_id,
		'post'     => $post,
		'postType' => (string) $post->post_type,
		'invites'  => $invites,
		'index'    => $idx,
		'invite'   => $matched,
	);
}

/**
 * Check whether an invite has an active, non-revoked, non-expired grant for a specific user.
 *
 * @param int    $page_id   Page ID.
 * @param string $invite_id Invitation ID.
 * @param int    $user_id   User ID.
 */
function wp_mem_guest_has_active_invite_grant( int $page_id, string $invite_id, int $user_id ): bool {
	$page_id   = absint( $page_id );
	$user_id   = absint( $user_id );
	$invite_id = (string) $invite_id;
	if ( $page_id <= 0 || $user_id <= 0 || '' === $invite_id ) {
		return false;
	}

	$now    = time();
	$grants = wp_mem_sharing_get_grants( $page_id );
	foreach ( $grants as $grant ) {
		if ( ! is_array( $grant ) ) {
			continue;
		}
		if ( absint( $grant['page_id'] ?? 0 ) !== $page_id ) {
			continue;
		}
		if ( absint( $grant['user_id'] ?? 0 ) !== $user_id ) {
			continue;
		}
		if ( (string) ( $grant['invite_id'] ?? '' ) !== $invite_id ) {
			continue;
		}
		if ( ! empty( $grant['revoked_at'] ) ) {
			continue;
		}
		$expires_at = absint( $grant['expires_at'] ?? 0 );
		if ( $expires_at > 0 && $expires_at <= $now ) {
			continue;
		}
		return true;
	}

	return false;
}

/**
 * Complete self-service guest account onboarding from a valid pending invitation.
 *
 * Strictly scoped to a valid pending invitation without enabling broad site
 * registration. Creates a least-privilege `subscriber` user bound to the invited
 * email address, tags it as a site-scoped guest account, and redeems the page
 * invitation using the shared page-specific invite and grant records.
 *
 * @param string $raw_token    Raw opaque invitation token.
 * @param int    $page_id      Optional page ID (resolved from invite index when 0).
 * @param string $display_name Guest display name (defaults to local email part).
 * @param string $password     Password chosen by the guest.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_guest_complete_onboarding( string $raw_token, int $page_id, string $display_name, string $password ): array|WP_Error {
	if ( is_user_logged_in() ) {
		return new WP_Error(
			'wp_mem_guest_already_signed_in',
			__( 'Sign out before creating a guest account for a different invitation.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$found = wp_mem_guest_find_invite_by_token( $raw_token, $page_id );
	$email = is_array( $found['invite'] ) ? wp_mem_guest_normalize_email( $found['invite']['email'] ?? '' ) : '';

	$existing_user = '' !== $email ? get_user_by( 'email', $email ) : false;
	$comments_open = ( $found['post'] instanceof WP_Post )
		&& ( function_exists( 'wp_mem_sharing_comments_open' ) ? wp_mem_sharing_comments_open( $found['post'] ) : (bool) comments_open( $found['post']->ID ) );
	$decision      = wp_mem_guest_evaluate_invite(
		array(
			'invite'           => $found['invite'],
			'now'              => time(),
			'targetPageId'     => absint( $page_id ),
			'targetPageValid'  => ( $found['post'] instanceof WP_Post ),
			'targetPostType'   => (string) ( $found['postType'] ?? '' ),
			'commentsOpen'     => $comments_open,
			'existingUserId'   => ( $existing_user instanceof WP_User ) ? (int) $existing_user->ID : 0,
			'currentUserId'    => 0,
			'currentUserEmail' => '',
			'hasActiveGrant'   => false,
		)
	);

	if ( ! $decision['allowed'] ) {
		return new WP_Error( $decision['code'], $decision['message'], array( 'status' => $decision['status'] ) );
	}

	if ( 'sign_in_existing' === $decision['action'] ) {
		return new WP_Error(
			'wp_mem_guest_account_exists',
			__( 'An account already exists for this email address. Sign in with that account to accept the invitation.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$pw_check = wp_mem_guest_validate_password( $password );
	if ( ! $pw_check['valid'] ) {
		return new WP_Error( $pw_check['code'], $pw_check['message'], array( 'status' => 400 ) );
	}

	$plan        = wp_mem_guest_role_plan( array( 'existingUser' => false ) );
	$user_login  = wp_mem_guest_generate_username( $email );
	$clean_name  = trim( sanitize_text_field( (string) $display_name ) );
	if ( '' === $clean_name ) {
		$clean_name = $user_login;
	}

	$user_id = wp_insert_user(
		array(
			'user_login'   => $user_login,
			'user_email'   => $email,
			'user_pass'    => $password,
			'display_name' => $clean_name,
			'role'         => $plan['assignedRole'],
		)
	);

	if ( is_wp_error( $user_id ) || ! is_int( $user_id ) || $user_id <= 0 ) {
		return is_wp_error( $user_id )
			? new WP_Error( 'wp_mem_guest_create_failed', $user_id->get_error_message(), array( 'status' => 500 ) )
			: new WP_Error( 'wp_mem_guest_create_failed', __( 'Could not create guest account.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	if ( $plan['markGuestOnly'] ) {
		update_user_option( $user_id, WP_MEM_GUEST_ACCOUNT_OPTION, 1, false );
	}
	if ( function_exists( 'wp_mem_switch_set_mode' ) ) {
		wp_mem_switch_set_mode( $user_id, 'workspace' );
	}

	$redeemed = wp_mem_sharing_redeem_invite_for_user( $raw_token, $found['pageId'], $user_id );
	if ( is_wp_error( $redeemed ) ) {
		// Roll back an orphaned newly created account so failed onboarding leaves no dangling user.
		if ( ! function_exists( 'wp_delete_user' ) && defined( 'ABSPATH' ) ) {
			$admin_user_file = ABSPATH . 'wp-admin/includes/user.php';
			if ( file_exists( $admin_user_file ) ) {
				require_once $admin_user_file;
			}
		}
		if ( function_exists( 'wp_delete_user' ) ) {
			wp_delete_user( $user_id );
		}
		return $redeemed;
	}

	return array(
		'userId'    => $user_id,
		'userLogin' => $user_login,
		'email'     => $email,
		'pageId'    => (int) $redeemed['pageId'],
		'postType'  => (string) ( $redeemed['postType'] ?? $found['postType'] ?? 'page' ),
		'level'     => (string) $redeemed['level'],
		'access'    => $redeemed['access'],
		'created'   => true,
	);
}

/**
 * Format a human-readable access level description for the guest onboarding form.
 *
 * @param string $level     Access level ('view', 'comment', 'edit').
 * @param string $post_type Target object post type.
 */
function wp_mem_guest_level_description( string $level, string $post_type = 'page' ): string {
	if ( 'wp_mem_db' === (string) $post_type ) {
		if ( 'edit' === $level ) {
			return __( 'Edit one shared database', 'wp-mem' );
		}
		return __( 'View one shared database', 'wp-mem' );
	}
	if ( 'edit' === $level ) {
		return __( 'Edit one shared page', 'wp-mem' );
	}
	if ( 'comment' === $level ) {
		return __( 'Read and comment on one shared page', 'wp-mem' );
	}
	return __( 'View one shared page', 'wp-mem' );
}

/**
 * Handle WordPress core wp-login.php?action=wp_mem_invite for page-scoped guest onboarding.
 *
 * Uses core's login_header() and login_footer() so styling, accessibility, and
 * security defaults match native WordPress sign-in without enabling open registration.
 */
function wp_mem_guest_handle_login_action(): void {
	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET validates token read-only; POST verifies wp_mem_guest_nonce below.
	$raw_token = 'POST' === $method
		? trim( sanitize_text_field( wp_unslash( (string) ( $_POST['wp_mem_invite'] ?? '' ) ) ) )
		: trim( sanitize_text_field( wp_unslash( (string) ( $_GET['wp_mem_invite'] ?? '' ) ) ) );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Page ID validated against stored invite hash.
	$page_id = 'POST' === $method
		? absint( $_POST['wp_mem_page'] ?? 0 )
		: absint( $_GET['wp_mem_page'] ?? 0 );

	// Signed-in users go through the authenticated workspace redemption path.
	if ( is_user_logged_in() ) {
		$target = '' !== $raw_token
			? wp_mem_sharing_build_token_url( $page_id, 'wp_mem_invite', $raw_token )
			: wp_mem_entry_workspace_url();
		wp_safe_redirect( $target );
		exit;
	}

	$found    = wp_mem_guest_find_invite_by_token( $raw_token, $page_id );
	$email    = is_array( $found['invite'] ) ? wp_mem_guest_normalize_email( $found['invite']['email'] ?? '' ) : '';
	$existing = '' !== $email ? get_user_by( 'email', $email ) : false;
	$comments_open = ( $found['post'] instanceof WP_Post )
		&& ( function_exists( 'wp_mem_sharing_comments_open' ) ? wp_mem_sharing_comments_open( $found['post'] ) : (bool) comments_open( $found['post']->ID ) );
	$decision = wp_mem_guest_evaluate_invite(
		array(
			'invite'           => $found['invite'],
			'now'              => time(),
			'targetPageId'     => $page_id,
			'targetPageValid'  => ( $found['post'] instanceof WP_Post ),
			'targetPostType'   => (string) ( $found['postType'] ?? '' ),
			'commentsOpen'     => $comments_open,
			'existingUserId'   => ( $existing instanceof WP_User ) ? (int) $existing->ID : 0,
			'currentUserId'    => 0,
			'currentUserEmail' => '',
			'hasActiveGrant'   => false,
		)
	);

	// Existing account holders must authenticate with their existing credentials.
	if ( $decision['allowed'] && 'sign_in_existing' === $decision['action'] ) {
		$redirect_back = wp_mem_sharing_build_token_url( $found['pageId'], 'wp_mem_invite', $raw_token );
		$login_target  = add_query_arg( 'wp_mem_invite_notice', 'existing', wp_login_url( $redirect_back ) );
		wp_safe_redirect( $login_target );
		exit;
	}

	$errors       = new WP_Error();
	$display_name = '';
	$http_status  = 200;

	if ( ! $decision['allowed'] ) {
		$errors->add( $decision['code'], $decision['message'] );
		$http_status = (int) $decision['status'];
	} elseif ( 'POST' === $method ) {
		$nonce        = isset( $_POST['wp_mem_guest_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['wp_mem_guest_nonce'] ) ) : '';
		$display_name = isset( $_POST['display_name'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['display_name'] ) ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must not be altered by text sanitization before hashing.
		$password     = isset( $_POST['user_pass'] ) ? (string) wp_unslash( $_POST['user_pass'] ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, 'wp_mem_guest_onboard' ) ) {
			$errors->add( 'wp_mem_invalid_nonce', __( 'Your session expired. Refresh this page and try again.', 'wp-mem' ) );
			$http_status = 403;
		} else {
			$result = wp_mem_guest_complete_onboarding( $raw_token, $found['pageId'], $display_name, $password );
			if ( is_wp_error( $result ) ) {
				$err_data    = $result->get_error_data();
				$http_status = is_array( $err_data ) && ! empty( $err_data['status'] ) ? (int) $err_data['status'] : 400;
				$errors->add( $result->get_error_code(), $result->get_error_message() );
			} else {
				wp_clear_auth_cookie();
				wp_set_current_user( (int) $result['userId'] );
				wp_set_auth_cookie( (int) $result['userId'], false );
				$user_obj = get_userdata( (int) $result['userId'] );
				if ( $user_obj instanceof WP_User ) {
					do_action( 'wp_login', $user_obj->user_login, $user_obj );
				}
				wp_safe_redirect(
					wp_mem_entry_workspace_url() . wp_mem_guest_target_route(
						(string) ( $result['postType'] ?? $found['postType'] ?? 'page' ),
						(int) $result['pageId']
					)
				);
				exit;
			}
		}
	}

	if ( $http_status >= 400 ) {
		status_header( $http_status );
	}

	$is_db         = 'wp_mem_db' === (string) ( $found['postType'] ?? '' );
	$can_show_form = $decision['allowed'] && 'onboard_new_guest' === $decision['action'];
	$intro         = $can_show_form
		? '<p class="message">' . esc_html(
			$is_db
				? __( 'Set up a guest account to accept this database invitation.', 'wp-mem' )
				: __( 'Set up a guest account to accept this single-page invitation.', 'wp-mem' )
		) . '</p>'
		: '';

	login_header(
		$is_db ? __( 'Accept database invitation', 'wp-mem' ) : __( 'Accept page invitation', 'wp-mem' ),
		$intro,
		$errors
	);

	if ( $can_show_form ) {
		$form_action = add_query_arg( 'action', WP_MEM_GUEST_LOGIN_ACTION, site_url( 'wp-login.php', 'login' ) );
		$sign_in_url = wp_login_url( wp_mem_sharing_build_token_url( $found['pageId'], 'wp_mem_invite', $raw_token ) );
		?>
		<form name="wp_mem_guest_onboard" id="wp-mem-guest-form" action="<?php echo esc_url( $form_action ); ?>" method="post">
			<p>
				<label for="wp_mem_invited_email"><?php esc_html_e( 'Invited email address', 'wp-mem' ); ?></label>
				<input type="email" id="wp_mem_invited_email" class="input" value="<?php echo esc_attr( $email ); ?>" readonly disabled />
			</p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: access level description */
						__( 'Access scope: %s. Other private workspace pages and administration stay restricted.', 'wp-mem' ),
						wp_mem_guest_level_description( $decision['level'], (string) ( $found['postType'] ?? 'page' ) )
					)
				);
				?>
			</p>
			<p>
				<label for="wp_mem_display_name"><?php esc_html_e( 'Your name', 'wp-mem' ); ?></label>
				<input type="text" name="display_name" id="wp_mem_display_name" class="input" value="<?php echo esc_attr( $display_name ); ?>" autocomplete="name" required />
			</p>
			<p>
				<label for="wp_mem_password"><?php esc_html_e( 'Choose a password', 'wp-mem' ); ?></label>
				<input type="password" name="user_pass" id="wp_mem_password" class="input password-input" value="" autocomplete="new-password" minlength="<?php echo (int) WP_MEM_GUEST_MIN_PASSWORD_LEN; ?>" required />
			</p>
			<p class="description"><?php esc_html_e( 'Use at least 8 characters. You can sign back in later with your email and password.', 'wp-mem' ); ?></p>
			<input type="hidden" name="wp_mem_invite" value="<?php echo esc_attr( $raw_token ); ?>" />
			<input type="hidden" name="wp_mem_page" value="<?php echo (int) $found['pageId']; ?>" />
			<?php wp_nonce_field( 'wp_mem_guest_onboard', 'wp_mem_guest_nonce' ); ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Create guest account', 'wp-mem' ); ?>" />
			</p>
		</form>
		<p id="nav">
			<a href="<?php echo esc_url( $sign_in_url ); ?>"><?php esc_html_e( 'Already have an account? Sign in', 'wp-mem' ); ?></a>
		</p>
		<?php
	} else {
		?>
		<p id="nav">
			<a href="<?php echo esc_url( wp_login_url( wp_mem_entry_workspace_url() ) ); ?>"><?php esc_html_e( 'Go to sign in', 'wp-mem' ); ?></a>
		</p>
		<?php
	}

	login_footer();
	exit;
}

/**
 * Show a helpful sign-in prompt on wp-login.php when an existing account opens an invitation.
 *
 * @param string $message Existing login message HTML.
 */
function wp_mem_guest_login_message( string $message ): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only hint flag.
	$notice = isset( $_GET['wp_mem_invite_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['wp_mem_invite_notice'] ) ) : '';
	if ( 'existing' === $notice ) {
		$hint = '<p class="message">' . esc_html__( 'An account already exists for this invitation. Sign in with that account to open the shared page.', 'wp-mem' ) . '</p>';
		return $hint . $message;
	}
	return $message;
}

/**
 * Check whether a scoped guest can read an attachment through the unified
 * attachment permission model (falling back to parent grant lookup when loaded standalone).
 *
 * @param WP_Post $attachment Attachment post object.
 * @param int     $user_id    Guest user ID.
 */
function wp_mem_guest_can_access_attachment( WP_Post $attachment, int $user_id ): bool {
	if ( function_exists( 'wp_mem_permissions_can_access_attachment' ) ) {
		return wp_mem_permissions_can_access_attachment( $attachment, (int) $user_id );
	}
	return $attachment->post_parent > 0
		&& function_exists( 'wp_mem_sharing_active_grant_level' )
		&& '' !== wp_mem_sharing_active_grant_level( (int) $attachment->post_parent, (int) $user_id );
}

/**
 * Limit scoped guest accounts via WordPress core map_meta_cap so they cannot
 * read unshared workspace objects or unauthorized media.
 *
 * Explicit per-object grants in wp_mem_sharing_can() still grant exact requested access.
 *
 * @param string[] $caps    Mapped primitive capabilities.
 * @param string   $cap     Capability being checked.
 * @param int      $user_id User ID.
 * @param array    $args    Additional context arguments (e.g. post ID).
 * @return string[]
 */
function wp_mem_guest_map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
	static $checking = array();

	if ( ! in_array( $cap, array( 'read_post', 'read_page' ), true ) || empty( $args[0] ) ) {
		return $caps;
	}
	if ( ! wp_mem_guest_is_scoped_guest( (int) $user_id ) ) {
		return $caps;
	}

	$post_id = (int) $args[0];
	$post    = get_post( $post_id );
	if ( ! ( $post instanceof WP_Post ) ) {
		return $caps;
	}

	if ( in_array( $post->post_type, wp_mem_guest_supported_object_types(), true ) ) {
		return array( 'do_not_allow' );
	}

	if ( 'attachment' === $post->post_type ) {
		if ( 'private' === $post->post_status ) {
			return array( 'do_not_allow' );
		}
		$guard = $post_id . ':' . (int) $user_id;
		if ( isset( $checking[ $guard ] ) ) {
			return array( 'do_not_allow' );
		}
		$checking[ $guard ] = true;
		try {
			$allowed = wp_mem_guest_can_access_attachment( $post, (int) $user_id );
		} finally {
			unset( $checking[ $guard ] );
		}
		return $allowed ? array( 'read' ) : array( 'do_not_allow' );
	}

	return $caps;
}

/**
 * Block WordPress core REST directory/collection routes for page-scoped guest accounts
 * so unshared pages, files, comments, and member lists cannot be enumerated.
 *
 * @param mixed           $response Existing response or error.
 * @param array           $handler  Matched route handler.
 * @param WP_REST_Request $request  REST request.
 */
function wp_mem_guest_rest_guard( mixed $response, array $handler, WP_REST_Request $request ): mixed {
	if ( is_wp_error( $response ) || 'OPTIONS' === $request->get_method() ) {
		return $response;
	}
	$user_id = get_current_user_id();
	if ( $user_id <= 0 || ! wp_mem_guest_is_scoped_guest( $user_id ) ) {
		return $response;
	}

	$route = (string) $request->get_route();

	// Block member administration / user enumeration (allow /wp/v2/users/me for own profile).
	if ( preg_match( '#^/wp/v2/users(?:/(.+))?$#i', $route, $match ) ) {
		$segment = $match[1] ?? '';
		if ( 'me' !== strtolower( $segment ) ) {
			return new WP_Error(
				'wp_mem_guest_forbidden',
				__( 'Guest accounts cannot access workspace member administration.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		return $response;
	}

	// Block global or unauthorized mention/user discovery routes for scoped guests.
	if ( preg_match( '#^/wp-mem/v1/(?:sharing/mentions|mentions/suggest)(?:/|$)#i', $route ) ) {
		$default_scope = false !== stripos( $route, '/sharing/mentions' ) ? 'comment' : 'body';
		$page_id       = absint( $request->get_param( 'page_id' ) );
		$scope         = function_exists( 'wp_mem_mentions_normalize_scope' )
			? wp_mem_mentions_normalize_scope( $request->get_param( 'scope' ), $default_scope )
			: $default_scope;
		if ( ! function_exists( 'wp_mem_mentions_can_suggest' ) || ! wp_mem_mentions_can_suggest( $page_id, $scope, $user_id ) ) {
			return new WP_Error(
				'wp_mem_guest_forbidden',
				__( 'Guest accounts cannot enumerate workspace users.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		return $response;
	}

	// Block core collection/item endpoints for unshared pages, posts, comments, and media.
	if ( preg_match( '#^/wp/v2/(pages|posts|comments)(?:/|$)#i', $route ) ) {
		return new WP_Error(
			'wp_mem_guest_forbidden',
			__( 'Use your shared workspace page to access invited content.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( preg_match( '#^/wp/v2/media(?:/(\d+))?(?:/|$)#i', $route, $match ) ) {
		$media_id = isset( $match[1] ) ? absint( $match[1] ) : 0;
		if ( $media_id > 0 ) {
			$attachment = get_post( $media_id );
			if ( $attachment instanceof WP_Post && 'attachment' === $attachment->post_type
				&& wp_mem_guest_can_access_attachment( $attachment, $user_id ) ) {
				return $response;
			}
		}
		return new WP_Error(
			'wp_mem_guest_forbidden',
			__( 'Guest accounts can only access files attached to shared pages.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	return $response;
}

/**
 * Only page managers can inspect other people's invitations. A collaborator
 * can inspect their own invitations while they retain permission to share.
 */
function wp_mem_guest_can_inspect_invite( int $page_id, int $user_id, string $invite_id ): bool {
	if ( $page_id <= 0 || $user_id <= 0 || '' === $invite_id || ! wp_mem_sharing_can( $page_id, 'share', $user_id ) ) {
		return false;
	}
	$post = wp_mem_guest_resolve_target_object( $page_id );
	if ( ! $post ) {
		return false;
	}
	if ( (int) $post->post_author === $user_id || user_can( $user_id, 'manage_options' ) ) {
		return true;
	}
	foreach ( wp_mem_sharing_get_invites( $page_id ) as $invite ) {
		if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $invite_id ) {
			return (int) ( $invite['invited_by'] ?? 0 ) === $user_id;
		}
	}
	return false;
}

/**
 * Inspect a single page or database invitation's lifecycle and onboarding state for an authorized owner.
 *
 * Never exposes raw tokens or stored token hashes.
 *
 * @param WP_REST_Request $request REST request.
 */
function wp_mem_guest_rest_inspect_invite( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id   = absint( $request['id'] );
	$invite_id = sanitize_text_field( (string) $request['invite_id'] );
	$user_id   = get_current_user_id();

	$post = wp_mem_guest_resolve_target_object( $page_id );
	if ( ! $post || ! wp_mem_guest_can_inspect_invite( $page_id, $user_id, $invite_id ) ) {
		return wp_mem_sharing_forbidden( __( 'You cannot inspect this invitation.', 'wp-mem' ) );
	}

	$invites = wp_mem_sharing_get_invites( $page_id );
	$matched = null;
	foreach ( $invites as $invite ) {
		if ( is_array( $invite ) && (string) ( $invite['id'] ?? '' ) === $invite_id ) {
			$matched = $invite;
			break;
		}
	}

	if ( null === $matched ) {
		return new WP_Error( 'wp_mem_not_found', __( 'Invitation not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	$now        = time();
	$status     = (string) ( $matched['status'] ?? 'pending' );
	$expires_at = absint( $matched['expires_at'] ?? 0 );
	$revoked_at = absint( $matched['revoked_at'] ?? 0 );
	if ( $revoked_at > 0 || 'revoked' === $status ) {
		$status = 'revoked';
	} elseif ( 'pending' === $status && $expires_at > 0 && $expires_at <= $now ) {
		$status = 'expired';
	}

	$accepted_by     = absint( $matched['accepted_by'] ?? 0 );
	$accepted_at     = absint( $matched['accepted_at'] ?? 0 );
	$email           = wp_mem_guest_normalize_email( $matched['email'] ?? '' );
	$inviter         = get_userdata( absint( $matched['invited_by'] ?? 0 ) );
	$has_grant       = $accepted_by > 0 && wp_mem_guest_has_active_invite_grant( $page_id, $invite_id, $accepted_by );
	$is_guest        = $accepted_by > 0 && wp_mem_guest_is_scoped_guest( $accepted_by );
	$account_scope   = 'pending';
	if ( $accepted_by > 0 ) {
		$account_scope = $is_guest ? 'guest' : 'member';
	} elseif ( 'pending' === $status && '' !== $email ) {
		$existing      = get_user_by( 'email', $email );
		$account_scope = ( $existing instanceof WP_User ) ? 'existing_account' : 'new_guest';
	}

	return rest_ensure_response(
		array(
			'invite' => array(
				'id'             => (string) ( $matched['id'] ?? '' ),
				'pageId'         => $page_id,
				'postType'       => (string) $post->post_type,
				'email'          => $email,
				'level'          => wp_mem_sharing_normalize_level( $matched['level'] ?? 'view' ),
				'status'         => $status,
				'invitedBy'      => $inviter ? $inviter->display_name : '',
				'createdAt'      => gmdate( 'c', absint( $matched['created_at'] ?? $now ) ),
				'expiresAt'      => $expires_at > 0 ? gmdate( 'c', $expires_at ) : null,
				'acceptedBy'     => $accepted_by,
				'acceptedAt'     => $accepted_at > 0 ? gmdate( 'c', $accepted_at ) : null,
				'revokedAt'      => $revoked_at > 0 ? gmdate( 'c', $revoked_at ) : null,
				'accountScope'   => $account_scope,
				'isGuestAccount' => $is_guest,
				'hasActiveGrant' => $has_grant,
			),
		)
	);
}

/**
 * Register the invitation inspection REST route under wp-mem/v1.
 */
function wp_mem_guest_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/sharing/pages/(?P<id>\d+)/invites/(?P<invite_id>[a-zA-Z0-9_-]+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_guest_rest_inspect_invite',
			'permission_callback' => 'wp_mem_sharing_perm_logged_in',
		)
	);
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'login_form_' . WP_MEM_GUEST_LOGIN_ACTION, 'wp_mem_guest_handle_login_action' );
	add_filter( 'login_message', 'wp_mem_guest_login_message' );
	add_filter( 'map_meta_cap', 'wp_mem_guest_map_meta_cap', 20, 4 );
	add_filter( 'rest_request_before_callbacks', 'wp_mem_guest_rest_guard', 10, 3 );
	add_action( 'rest_api_init', 'wp_mem_guest_register_routes' );
}
