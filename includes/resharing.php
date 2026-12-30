<?php
/**
 * Per-document resharing policy and delegated sharing controls.
 *
 * Separates distribution rights from read, comment, and edit rights so that
 * reading or editing a private document does not automatically confer the
 * right to redistribute it. Control of the resharing policy stays with the
 * document owner or an authorized site administrator.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_RESHARING_META_KEY' ) ) {
	define( 'WP_MEM_RESHARING_META_KEY', '_wp_mem_resharing_policy' );
}

/**
 * Valid per-document resharing policy modes.
 *
 * - owner_only: Only the document owner and site administrators may share (default).
 * - editors:    Eligible document editors (core editors and active scoped editors)
 *               may share up to editorMaxLevel.
 * - delegates:  Only specifically delegated eligible editors may share, each up
 *               to their individual maxLevel.
 *
 * @return string[]
 */
function wp_mem_resharing_modes(): array {
	return array( 'owner_only', 'editors', 'delegates' );
}

/**
 * Normalize a resharing policy mode string.
 *
 * @param mixed $mode Raw mode input.
 * @return string Empty string if invalid.
 */
function wp_mem_resharing_normalize_mode( mixed $mode ): string {
	$normalized = strtolower( trim( (string) $mode ) );
	return in_array( $normalized, wp_mem_resharing_modes(), true ) ? $normalized : '';
}

/**
 * Normalize a grant level ('view', 'comment', 'edit') for resharing policy caps.
 *
 * @return string Empty string if invalid.
 */
function wp_mem_resharing_normalize_level( mixed $level ): string {
	if ( function_exists( 'wp_mem_sharing_normalize_level' ) ) {
		return wp_mem_sharing_normalize_level( $level );
	}
	$normalized = strtolower( trim( (string) $level ) );
	if ( 'read' === $normalized || 'view' === $normalized ) {
		return 'view';
	}
	if ( 'comment' === $normalized || 'edit' === $normalized ) {
		return $normalized;
	}
	return '';
}

/**
 * Default fail-closed resharing policy for any document without explicit meta.
 *
 * @return array<string, mixed>
 */
function wp_mem_resharing_default_policy(): array {
	return array(
		'mode'       => 'owner_only',
		'max_level'  => 'view',
		'delegates'  => array(),
		'updated_by' => 0,
		'updated_at' => 0,
	);
}

/**
 * Read and normalize the persisted resharing policy for a document.
 * Always fails closed to owner_only if metadata is missing or malformed.
 *
 * @param int $page_id Document post ID.
 * @return array<string, mixed>
 */
function wp_mem_resharing_get_policy( int $page_id ): array {
	$page_id = absint( $page_id );
	$default = wp_mem_resharing_default_policy();
	if ( $page_id <= 0 ) {
		return $default;
	}

	$raw = get_post_meta( $page_id, WP_MEM_RESHARING_META_KEY, true );
	if ( ! is_array( $raw ) ) {
		return $default;
	}

	$mode      = wp_mem_resharing_normalize_mode( $raw['mode'] ?? '' );
	$max_level = wp_mem_resharing_normalize_level( $raw['max_level'] ?? 'view' );
	if ( '' === $mode ) {
		return $default;
	}
	if ( '' === $max_level ) {
		$max_level = 'view';
	}

	$delegates = array();
	$seen      = array();
	if ( 'delegates' === $mode && is_array( $raw['delegates'] ?? null ) ) {
		foreach ( $raw['delegates'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$uid        = absint( $entry['user_id'] ?? 0 );
			$entry_page = absint( $entry['page_id'] ?? $page_id );
			$cap        = wp_mem_resharing_normalize_level( $entry['max_level'] ?? '' );
			if ( $uid <= 0 || $entry_page !== $page_id || '' === $cap || isset( $seen[ $uid ] ) ) {
				continue;
			}
			$seen[ $uid ] = true;
			$delegates[]  = array(
				'page_id'    => $page_id,
				'user_id'    => $uid,
				'max_level'  => $cap,
				'granted_by' => absint( $entry['granted_by'] ?? 0 ),
				'granted_at' => absint( $entry['granted_at'] ?? 0 ),
			);
		}
	}

	return array(
		'mode'       => $mode,
		'max_level'  => $max_level,
		'delegates'  => $delegates,
		'updated_by' => absint( $raw['updated_by'] ?? 0 ),
		'updated_at' => absint( $raw['updated_at'] ?? 0 ),
	);
}

/**
 * Persist a normalized resharing policy on a document.
 *
 * @param int                  $page_id Document post ID.
 * @param array<string, mixed> $policy  Normalized policy array.
 */
function wp_mem_resharing_save_policy( int $page_id, array $policy ): void {
	update_post_meta( absint( $page_id ), WP_MEM_RESHARING_META_KEY, $policy );
}

/**
 * Resolve a post object from a WP_Post instance or numeric ID.
 *
 * @param WP_Post|int $post_or_id Document post object or ID.
 */
function wp_mem_resharing_resolve_post( mixed $post_or_id ): ?WP_Post {
	$page_id = ( $post_or_id instanceof WP_Post ) ? (int) $post_or_id->ID : absint( $post_or_id );
	if ( $page_id <= 0 ) {
		return null;
	}
	// Follow the same object and lifecycle checks as the permission model.
	if ( function_exists( 'wp_mem_permissions_get_object' ) ) {
		return wp_mem_permissions_get_object( $page_id );
	}
	if ( function_exists( 'wp_mem_sharing_get_valid_page' ) ) {
		return wp_mem_sharing_get_valid_page( $page_id );
	}
	$post = ( $post_or_id instanceof WP_Post ) ? $post_or_id : get_post( $page_id );
	return ( $post instanceof WP_Post ) ? $post : null;
}

/**
 * Determine whether a user is the document owner or an authorized policy manager.
 *
 * Only the document author (with edit_post) or a site administrator (manage_options
 * plus edit_post) can manage the per-document resharing policy or delegate sharing.
 * Core editors editing someone else's document and scoped collaborators are NOT
 * policy managers.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    User ID (defaults to current user).
 */
function wp_mem_resharing_can_manage_policy( WP_Post|int $post_or_id, int $user_id = 0 ): bool {
	$post = wp_mem_resharing_resolve_post( $post_or_id );
	if ( ! $post ) {
		return false;
	}

	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}

	if ( 'wp_mem_record' === $post->post_type && function_exists( 'wp_mem_record_has_parent_access' ) && ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) {
		return false;
	}

	if ( ! user_can( $user_id, 'edit_post', $post->ID ) ) {
		return false;
	}

	if ( (int) $post->post_author === $user_id ) {
		return true;
	}

	return user_can( $user_id, 'manage_options' );
}

/**
 * Determine whether a non-manager user is currently an eligible collaborator
 * who may hold delegated resharing rights on this exact document.
 *
 * Only active editors (core editors with edit_post, or active non-expired
 * non-revoked scoped editors who are not password-blocked) are eligible.
 * Viewers, commenters, outsiders, and users whose access expired or was revoked
 * are never eligible.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    Candidate collaborator user ID.
 */
function wp_mem_resharing_is_eligible_collaborator( WP_Post|int $post_or_id, int $user_id ): bool {
	$post    = wp_mem_resharing_resolve_post( $post_or_id );
	$user_id = absint( $user_id );
	if ( ! $post || $user_id <= 0 ) {
		return false;
	}

	if ( wp_mem_resharing_can_manage_policy( $post, $user_id ) ) {
		return false;
	}

	if ( 'wp_mem_record' === $post->post_type && function_exists( 'wp_mem_record_has_parent_access' ) && ! wp_mem_record_has_parent_access( $post->ID, $user_id ) ) {
		return false;
	}

	if ( user_can( $user_id, 'edit_post', $post->ID ) ) {
		return true;
	}

	if ( function_exists( 'wp_mem_sharing_is_password_blocked' ) && wp_mem_sharing_is_password_blocked( $post, $user_id ) ) {
		return false;
	}

	if ( ! function_exists( 'wp_mem_sharing_active_grant_level' ) ) {
		return false;
	}

	return 'edit' === wp_mem_sharing_active_grant_level( $post->ID, $user_id );
}

/**
 * Compute the highest access level ('view', 'comment', 'edit') a user is
 * currently permitted to grant when sharing this document, or '' if denied.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    User ID (defaults to current user).
 * @return string '' | 'view' | 'comment' | 'edit'
 */
function wp_mem_resharing_max_grant_level( WP_Post|int $post_or_id, int $user_id = 0 ): string {
	$post = wp_mem_resharing_resolve_post( $post_or_id );
	if ( ! $post ) {
		return '';
	}

	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( $user_id <= 0 ) {
		return '';
	}

	if ( wp_mem_resharing_can_manage_policy( $post, $user_id ) ) {
		return 'edit';
	}

	if ( ! wp_mem_resharing_is_eligible_collaborator( $post, $user_id ) ) {
		return '';
	}

	$policy = wp_mem_resharing_get_policy( $post->ID );
	if ( 'editors' === $policy['mode'] ) {
		return wp_mem_resharing_normalize_level( $policy['max_level'] ?? 'view' );
	}

	if ( 'delegates' === $policy['mode'] ) {
		foreach ( $policy['delegates'] as $entry ) {
			if (
				is_array( $entry )
				&& absint( $entry['user_id'] ?? 0 ) === $user_id
				&& absint( $entry['page_id'] ?? $post->ID ) === (int) $post->ID
			) {
				return wp_mem_resharing_normalize_level( $entry['max_level'] ?? '' );
			}
		}
	}

	return '';
}

/**
 * Determine whether a user currently has sharing rights on a document under its
 * per-document resharing policy.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    User ID (defaults to current user).
 */
function wp_mem_resharing_can_share( WP_Post|int $post_or_id, int $user_id = 0 ): bool {
	return '' !== wp_mem_resharing_max_grant_level( $post_or_id, $user_id );
}

/**
 * Return the ordered list of access levels permitted by the document's resharing
 * policy ceiling alone (independent of current WordPress discussion status).
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    User ID (defaults to current user).
 * @return string[]
 */
function wp_mem_resharing_policy_allowed_levels( WP_Post|int $post_or_id, int $user_id = 0 ): array {
	$max = wp_mem_resharing_max_grant_level( $post_or_id, $user_id );
	if ( 'edit' === $max ) {
		return array( 'view', 'comment', 'edit' );
	}
	if ( 'comment' === $max ) {
		return array( 'view', 'comment' );
	}
	if ( 'view' === $max ) {
		return array( 'view' );
	}
	return array();
}

/**
 * Check whether the resharing policy ceiling alone permits a specific level.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param string      $level      Access level ('view', 'comment', 'edit').
 * @param int         $user_id    User ID (defaults to current user).
 */
function wp_mem_resharing_policy_can_grant_level( WP_Post|int $post_or_id, string $level, int $user_id = 0 ): bool {
	$normalized = wp_mem_resharing_normalize_level( $level );
	if ( '' === $normalized ) {
		return false;
	}
	return in_array( $normalized, wp_mem_resharing_policy_allowed_levels( $post_or_id, $user_id ), true );
}

/**
 * Return the ordered list of access levels a user may currently grant on this
 * document, intersecting the resharing policy ceiling with object capabilities
 * (databases and documents with closed comments cannot grant 'comment').
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    User ID (defaults to current user).
 * @return string[]
 */
function wp_mem_resharing_allowed_grant_levels( WP_Post|int $post_or_id, int $user_id = 0 ): array {
	$levels = wp_mem_resharing_policy_allowed_levels( $post_or_id, $user_id );
	if ( empty( $levels ) ) {
		return array();
	}

	$post = wp_mem_resharing_resolve_post( $post_or_id );
	if ( ! $post ) {
		return array();
	}

	$comments_available = 'wp_mem_db' !== $post->post_type;
	if ( $comments_available ) {
		if ( function_exists( 'wp_mem_sharing_comments_open' ) ) {
			$comments_available = wp_mem_sharing_comments_open( $post );
		} elseif ( function_exists( 'comments_open' ) ) {
			$comments_available = (bool) comments_open( $post->ID );
		}
	}

	if ( ! $comments_available ) {
		$levels = array_values(
			array_filter(
				$levels,
				static function ( mixed $lvl ): mixed {
					return 'comment' !== $lvl;
				}
			)
		);
	}

	return $levels;
}

/**
 * Check whether a user may grant a specific access level on a document.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param string      $level      Requested access level ('view', 'comment', 'edit').
 * @param int         $user_id    User ID (defaults to current user).
 */
function wp_mem_resharing_can_grant_level( WP_Post|int $post_or_id, string $level, int $user_id = 0 ): bool {
	$normalized = wp_mem_resharing_normalize_level( $level );
	if ( '' === $normalized ) {
		return false;
	}
	return in_array( $normalized, wp_mem_resharing_allowed_grant_levels( $post_or_id, $user_id ), true );
}

/**
 * Authorize a link, invitation, or grant mutation against the document's
 * resharing policy, enforcing delegation limits and anti-escalation rules.
 *
 * - Policy managers have full sharing authority.
 * - Delegates can only create/update/revoke items within their maxGrantLevel.
 * - Delegates cannot invite, grant, promote, or modify themselves or policy managers.
 * - Delegates can only modify or revoke links, invitations, and grants they created.
 *
 * @param WP_Post|int          $post_or_id Document post or ID.
 * @param int                  $user_id    Acting user ID.
 * @param string               $action     Mutation kind: create_link, revoke_link, create_invite, revoke_invite, create_grant, update_grant, revoke_grant.
 * @param array<string, mixed> $context    Mutation-specific parameters (level, email, target_user_id, record).
 * @return true|WP_Error
 */
function wp_mem_resharing_authorize_mutation( WP_Post|int $post_or_id, int $user_id, string $action, array $context = array() ): bool|WP_Error {
	$post    = wp_mem_resharing_resolve_post( $post_or_id );
	$user_id = absint( $user_id );
	if ( ! $post || $user_id <= 0 ) {
		return new WP_Error( 'wp_mem_forbidden', __( 'You do not have permission to share this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	if ( ! wp_mem_sharing_can( $post->ID, 'share', $user_id ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'Resharing is restricted on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	if ( wp_mem_resharing_can_manage_policy( $post, $user_id ) ) {
		return true;
	}

	$max_level = wp_mem_resharing_max_grant_level( $post, $user_id );
	if ( '' === $max_level ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'Resharing is restricted on this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	// Validate requested level ceiling on create/update actions against policy ceiling
	// (before consulting discussion status so lower-ceiling delegates never probe commentsOpen).
	if ( isset( $context['level'] ) ) {
		$requested_level = wp_mem_resharing_normalize_level( $context['level'] );
		if ( '' === $requested_level || ! wp_mem_resharing_policy_can_grant_level( $post, $requested_level, $user_id ) ) {
			return new WP_Error(
				'wp_mem_resharing_level_exceeded',
				sprintf(
					/* translators: %s: maximum allowed access level (view, comment, or edit). */
					__( 'You can only share this page with up to %s access.', 'wp-mem' ),
					$max_level
				),
				array( 'status' => 403 )
			);
		}
	}

	// Prevent self-invitation or inviting a policy manager.
	if ( 'create_invite' === $action && isset( $context['email'] ) ) {
		$email = strtolower( sanitize_email( (string) $context['email'] ) );
		$actor = get_userdata( $user_id );
		if ( $actor instanceof WP_User && strtolower( sanitize_email( (string) $actor->user_email ) ) === $email ) {
			return new WP_Error(
				'wp_mem_resharing_self_target',
				__( 'You cannot invite or promote yourself on this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		$existing_user = '' !== $email ? get_user_by( 'email', $email ) : false;
		if ( $existing_user instanceof WP_User && wp_mem_resharing_can_manage_policy( $post, (int) $existing_user->ID ) ) {
			return new WP_Error(
				'wp_mem_resharing_manager_target',
				__( 'You cannot change sharing access for a page owner or administrator.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	// Prevent self-granting or targeting a policy manager.
	if ( in_array( $action, array( 'create_grant', 'update_grant', 'revoke_grant' ), true ) ) {
		$target_uid = absint( $context['target_user_id'] ?? ( $context['record']['user_id'] ?? 0 ) );
		if ( $target_uid === $user_id ) {
			return new WP_Error(
				'wp_mem_resharing_self_target',
				__( 'You cannot grant, promote, or modify your own access on this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		if ( $target_uid > 0 && wp_mem_resharing_can_manage_policy( $post, $target_uid ) ) {
			return new WP_Error(
				'wp_mem_resharing_manager_target',
				__( 'You cannot change sharing access for a page owner or administrator.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	}

	// For mutations on existing records, delegates may only manage items they created within their allowed ceiling.
	$record = is_array( $context['record'] ?? null ) ? $context['record'] : null;
	if ( null !== $record ) {
		$owner_key = 'revoke_link' === $action ? 'created_by' : ( 'revoke_invite' === $action ? 'invited_by' : 'granted_by' );
		$owner_id  = absint( $record[ $owner_key ] ?? 0 );
		$cur_level = wp_mem_resharing_normalize_level( $record['level'] ?? '' );
		if ( $owner_id !== $user_id ) {
			return new WP_Error(
				'wp_mem_resharing_not_owner',
				__( 'Delegates can only update or revoke sharing items they created within their allowed access limit.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		if ( '' !== $cur_level && ! wp_mem_resharing_policy_can_grant_level( $post, $cur_level, $user_id ) ) {
			return new WP_Error(
				'wp_mem_resharing_level_exceeded',
				sprintf(
					/* translators: 1: current access level on the existing item, 2: delegate's maximum allowed sharing level. */
					__( 'This %1$s access exceeds your current %2$s sharing limit. Contact the page owner or a site administrator to change or revoke it.', 'wp-mem' ),
					$cur_level,
					$max_level
				),
				array( 'status' => 403 )
			);
		}
	}

	return true;
}

/**
 * Derive available per-record actions for the Share UI and API responses from
 * the exact same authorization rules enforced on write mutations.
 *
 * Ensures Share never offers an update or revoke control that the server would
 * reject (for example after an owner lowers a delegate's maximum sharing level),
 * and supplies a clear explanation naming who can retract or modify the item.
 *
 * @param WP_Post|int          $post_or_id Document post or ID.
 * @param int                  $user_id    Acting user ID.
 * @param string               $kind       Record kind: 'link', 'invite', or 'grant'.
 * @param array<string, mixed> $record     Raw stored record.
 * @return array<string, mixed>
 */
function wp_mem_resharing_item_actions( WP_Post|int $post_or_id, int $user_id, string $kind, array $record ): array {
	$post    = wp_mem_resharing_resolve_post( $post_or_id );
	$user_id = absint( $user_id );
	$kind    = strtolower( trim( (string) $kind ) );
	$is_grant = 'grant' === $kind;

	if ( ! $post || $user_id <= 0 ) {
		$denied = array(
			'canRevoke' => false,
			'managedBy' => 'owner',
			'reason'    => __( 'Contact the page owner or a site administrator to change or revoke this access.', 'wp-mem' ),
		);
		if ( $is_grant ) {
			$denied['canUpdate']     = false;
			$denied['allowedLevels'] = array();
		}
		return $denied;
	}

	$is_manager    = wp_mem_resharing_can_manage_policy( $post, $user_id );
	$revoke_action = 'link' === $kind ? 'revoke_link' : ( 'invite' === $kind ? 'revoke_invite' : 'revoke_grant' );
	$revoke_auth   = wp_mem_resharing_authorize_mutation(
		$post,
		$user_id,
		$revoke_action,
		array( 'record' => $record )
	);
	$can_revoke = ( true === $revoke_auth );
	$reason     = $can_revoke ? '' : ( is_wp_error( $revoke_auth ) ? (string) $revoke_auth->get_error_message() : '' );

	if ( ! $is_grant ) {
		return array(
			'canRevoke' => $can_revoke,
			'managedBy' => $can_revoke ? ( $is_manager ? 'manager' : 'delegate' ) : 'owner',
			'reason'    => $reason,
		);
	}

	$allowed_levels = array();
	$effective_pool = wp_mem_resharing_allowed_grant_levels( $post, $user_id );
	foreach ( $effective_pool as $candidate_level ) {
		$update_auth = wp_mem_resharing_authorize_mutation(
			$post,
			$user_id,
			'update_grant',
			array(
				'level'  => $candidate_level,
				'record' => $record,
			)
		);
		if ( true === $update_auth ) {
			$allowed_levels[] = $candidate_level;
		}
	}

	$can_update = ! empty( $allowed_levels );
	if ( '' === $reason && ! $can_update && ! $can_revoke ) {
		$reason = __( 'Contact the page owner or a site administrator to change or revoke this access.', 'wp-mem' );
	}

	return array(
		'canRevoke'     => $can_revoke,
		'canUpdate'     => $can_update,
		'allowedLevels' => $allowed_levels,
		'managedBy'     => ( $can_revoke || $can_update ) ? ( $is_manager ? 'manager' : 'delegate' ) : 'owner',
		'reason'        => $reason,
	);
}

/**
 * Filter raw links, invites, or grants visible to the acting user.
 * Policy managers see all items; delegates see only items they created;
 * users without share access see none.
 *
 * @param WP_Post|int                      $post_or_id  Document post or ID.
 * @param int                              $user_id     Acting user ID.
 * @param array<int, array<string, mixed>> $items       Raw stored records.
 * @param string                           $owner_field Record creator field ('created_by', 'invited_by', 'granted_by').
 * @return array<int, array<string, mixed>>
 */
function wp_mem_resharing_filter_items_for_actor( WP_Post|int $post_or_id, int $user_id, array $items, string $owner_field ): array {
	$post    = wp_mem_resharing_resolve_post( $post_or_id );
	$user_id = absint( $user_id );
	if ( ! $post || $user_id <= 0 || ! wp_mem_sharing_can( $post->ID, 'share', $user_id ) ) {
		return array();
	}

	if ( wp_mem_resharing_can_manage_policy( $post, $user_id ) ) {
		return $items;
	}

	return array_values(
		array_filter(
			$items,
			static function ( mixed $item ) use ( $owner_field, $user_id ): mixed {
				return is_array( $item ) && absint( $item[ $owner_field ] ?? 0 ) === $user_id;
			}
		)
	);
}

/**
 * List collaborators on a document who are currently eligible for delegated
 * resharing (core editors and active scoped editors who are not policy managers).
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_resharing_eligible_collaborators( WP_Post|int $post_or_id ): array {
	$post = wp_mem_resharing_resolve_post( $post_or_id );
	if ( ! $post ) {
		return array();
	}

	$by_id = array();

	// Active scoped editors on this exact page.
	if ( function_exists( 'wp_mem_sharing_get_grants' ) ) {
		$now = time();
		foreach ( wp_mem_sharing_get_grants( $post->ID ) as $grant ) {
			if ( ! is_array( $grant ) || ! empty( $grant['revoked_at'] ) ) {
				continue;
			}
			$expires_at = absint( $grant['expires_at'] ?? 0 );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				continue;
			}
			if ( 'edit' !== wp_mem_resharing_normalize_level( $grant['level'] ?? '' ) ) {
				continue;
			}
			$uid = absint( $grant['user_id'] ?? 0 );
			if ( $uid <= 0 || isset( $by_id[ $uid ] ) || ! wp_mem_resharing_is_eligible_collaborator( $post, $uid ) ) {
				continue;
			}
			$user = get_userdata( $uid );
			if ( $user instanceof WP_User ) {
				$by_id[ $uid ] = array(
					'userId'     => $uid,
					'name'       => (string) $user->display_name,
					'email'      => (string) $user->user_email,
					'accessType' => user_can( $uid, 'edit_post', $post->ID ) ? 'core_editor' : 'scoped_editor',
				);
			}
		}
	}

	// Site users with core edit_post capability on this page (excluding managers).
	if ( function_exists( 'get_users' ) ) {
		$users = get_users(
			array(
				'number'  => 100,
				'orderby' => 'display_name',
				'order'   => 'ASC',
			)
		);
		foreach ( $users as $user ) {
			if ( ! ( $user instanceof WP_User ) ) {
				continue;
			}
			$uid = (int) $user->ID;
			if ( isset( $by_id[ $uid ] ) || ! user_can( $uid, 'edit_post', $post->ID ) ) {
				continue;
			}
			if ( ! wp_mem_resharing_is_eligible_collaborator( $post, $uid ) ) {
				continue;
			}
			$by_id[ $uid ] = array(
				'userId'     => $uid,
				'name'       => (string) $user->display_name,
				'email'      => (string) $user->user_email,
				'accessType' => 'core_editor',
			);
		}
	}

	$list = array_values( $by_id );
	usort(
		$list,
		static function ( mixed $a, mixed $b ): mixed {
			return strcasecmp( $a['name'], $b['name'] );
		}
	);
	return $list;
}

/**
 * Format delegated resharing entries for policy managers.
 *
 * @param WP_Post $post   Document post object.
 * @param array   $policy Normalized policy array.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_resharing_format_delegates( WP_Post $post, array $policy ): array {
	$out = array();
	$now = time();
	foreach ( (array) ( $policy['delegates'] ?? array() ) as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$uid       = absint( $entry['user_id'] ?? 0 );
		$max_level = wp_mem_resharing_normalize_level( $entry['max_level'] ?? '' );
		if ( $uid <= 0 || '' === $max_level ) {
			continue;
		}
		$user    = get_userdata( $uid );
		$granter = absint( $entry['granted_by'] ?? 0 );
		$actor   = $granter > 0 ? get_userdata( $granter ) : false;
		$out[]   = array(
			'userId'    => $uid,
			'name'      => $user instanceof WP_User ? (string) $user->display_name : '',
			'email'     => $user instanceof WP_User ? (string) $user->user_email : '',
			'maxLevel'  => $max_level,
			'eligible'  => wp_mem_resharing_is_eligible_collaborator( $post, $uid ),
			'grantedBy' => $actor instanceof WP_User ? (string) $actor->display_name : '',
			'grantedAt' => gmdate( 'c', absint( $entry['granted_at'] ?? $now ) ),
		);
	}
	return $out;
}

/**
 * Build the resharing policy & capability summary for a readable document.
 *
 * Non-managers see the active policy mode and their own effective sharing
 * rights/limits, never the list of other delegates or site editors.
 *
 * @param WP_Post|int $post_or_id Document post or ID.
 * @param int         $user_id    Viewing user ID (defaults to current user).
 * @return array<string, mixed>
 */
function wp_mem_resharing_get_summary( WP_Post|int $post_or_id, int $user_id = 0 ): array {
	$post    = wp_mem_resharing_resolve_post( $post_or_id );
	$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
	if ( ! $post || $user_id <= 0 ) {
		return array(
			'mode'                  => 'owner_only',
			'editorMaxLevel'        => 'view',
			'canShare'              => false,
			'canManagePolicy'       => false,
			'canEnableComments'     => false,
			'maxGrantLevel'         => '',
			'allowedGrantLevels'    => array(),
			'existingGrantsPolicy'  => 'preserved',
			'delegates'             => array(),
			'eligibleCollaborators' => array(),
		);
	}

	$policy              = wp_mem_resharing_get_policy( $post->ID );
	$can_manage_policy   = wp_mem_resharing_can_manage_policy( $post, $user_id );
	$can_enable_comments = $can_manage_policy && 'wp_mem_db' !== $post->post_type;
	$max_grant_level     = wp_mem_resharing_max_grant_level( $post, $user_id );
	$allowed_levels      = wp_mem_resharing_allowed_grant_levels( $post, $user_id );

	return array(
		'mode'                  => (string) $policy['mode'],
		'editorMaxLevel'        => (string) $policy['max_level'],
		'canShare'              => '' !== $max_grant_level,
		'canManagePolicy'       => $can_manage_policy,
		'canEnableComments'     => $can_enable_comments,
		'maxGrantLevel'         => $max_grant_level,
		'allowedGrantLevels'    => $allowed_levels,
		'existingGrantsPolicy'  => 'preserved',
		'delegates'             => $can_manage_policy ? wp_mem_resharing_format_delegates( $post, $policy ) : array(),
		'eligibleCollaborators' => $can_manage_policy ? wp_mem_resharing_eligible_collaborators( $post ) : array(),
	);
}

/**
 * Validate and persist a resharing policy update from an authorized manager.
 *
 * @param WP_Post|int          $post_or_id Document post or ID.
 * @param int                  $actor_id   Acting user ID.
 * @param array<string, mixed> $input      Raw policy update input (mode, editorMaxLevel, delegates).
 * @return array<string, mixed>|WP_Error Updated summary or error.
 */
function wp_mem_resharing_update_policy( WP_Post|int $post_or_id, int $actor_id, array $input ): array|WP_Error {
	$post     = wp_mem_resharing_resolve_post( $post_or_id );
	$actor_id = absint( $actor_id );

	if ( ! $post || ! wp_mem_sharing_can( $post->ID, 'manage_sharing', $actor_id ) ) {
		return new WP_Error(
			'wp_mem_forbidden',
			__( 'Only the page owner or a site administrator can change the resharing policy.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$mode = wp_mem_resharing_normalize_mode( $input['mode'] ?? '' );
	if ( '' === $mode ) {
		return new WP_Error(
			'wp_mem_invalid_policy_mode',
			__( 'Choose owner_only, editors, or delegates for the resharing policy.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$current   = wp_mem_resharing_get_policy( $post->ID );
	$max_level = $current['max_level'];
	if ( array_key_exists( 'editorMaxLevel', $input ) && null !== $input['editorMaxLevel'] ) {
		$max_level = wp_mem_resharing_normalize_level( $input['editorMaxLevel'] );
		if ( '' === $max_level ) {
			return new WP_Error(
				'wp_mem_invalid_level',
				__( 'Choose view, comment, or edit for editorMaxLevel.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	}

	$has_delegates = array_key_exists( 'delegates', $input ) && null !== $input['delegates'];
	if ( $has_delegates && ! is_array( $input['delegates'] ) ) {
		return new WP_Error(
			'wp_mem_invalid_delegate',
			__( 'Delegates must be a list of collaborator assignments.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 'delegates' !== $mode && $has_delegates && ! empty( $input['delegates'] ) ) {
		return new WP_Error(
			'wp_mem_invalid_delegate',
			__( 'Specific delegates can only be assigned when mode is delegates.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$clean_delegates = array();
	$now             = time();
	if ( 'delegates' === $mode ) {
		$raw_list = $has_delegates ? $input['delegates'] : $current['delegates'];
		$seen     = array();
		foreach ( $raw_list as $entry ) {
			if ( ! is_array( $entry ) ) {
				return new WP_Error(
					'wp_mem_invalid_delegate',
					__( 'Each delegate entry must specify a userId and maxLevel.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$uid = absint( $entry['userId'] ?? ( $entry['user_id'] ?? 0 ) );
			$cap = wp_mem_resharing_normalize_level( $entry['maxLevel'] ?? ( $entry['max_level'] ?? '' ) );
			if ( $uid <= 0 || '' === $cap ) {
				return new WP_Error(
					'wp_mem_invalid_delegate',
					__( 'Each delegate must have a valid userId and maxLevel (view, comment, or edit).', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			if ( isset( $seen[ $uid ] ) ) {
				return new WP_Error(
					'wp_mem_duplicate_delegate',
					__( 'Each collaborator may appear only once in delegates.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$user = get_userdata( $uid );
			if ( ! ( $user instanceof WP_User ) ) {
				return new WP_Error(
					'wp_mem_invalid_delegate',
					__( 'Delegate user account does not exist.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			if ( wp_mem_resharing_can_manage_policy( $post, $uid ) ) {
				return new WP_Error(
					'wp_mem_invalid_delegate',
					__( 'Page owners and administrators already manage sharing and cannot be added as delegates.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			if ( ! wp_mem_resharing_is_eligible_collaborator( $post, $uid ) ) {
				return new WP_Error(
					'wp_mem_ineligible_delegate',
					__( 'Only collaborators with active edit access to this page can be delegated resharing.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$seen[ $uid ]      = true;
			$clean_delegates[] = array(
				'page_id'    => (int) $post->ID,
				'user_id'    => $uid,
				'max_level'  => $cap,
				'granted_by' => $actor_id,
				'granted_at' => $now,
			);
		}
	}

	$updated = array(
		'mode'       => $mode,
		'max_level'  => $max_level,
		'delegates'  => $clean_delegates,
		'updated_by' => $actor_id,
		'updated_at' => $now,
	);

	wp_mem_resharing_save_policy( $post->ID, $updated );

	return wp_mem_resharing_get_summary( $post, $actor_id );
}


function wp_mem_resharing_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/sharing/pages/(?P<id>\d+)/resharing-policy',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_resharing_rest_get_policy',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_resharing_rest_set_policy',
				'permission_callback' => 'wp_mem_sharing_perm_logged_in',
				'args'                => array(
					'id'             => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'mode'           => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'editorMaxLevel' => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'delegates'      => array(
						'type' => 'array',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			),
		)
	);
}
if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_resharing_register_routes' );
}


function wp_mem_resharing_rest_get_policy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	if ( ! wp_mem_sharing_can( $page_id, 'read', $user_id ) ) {
		return wp_mem_sharing_forbidden();
	}

	$summary = wp_mem_resharing_get_summary( $page_id, $user_id );
	return rest_ensure_response( array_merge( array( 'pageId' => $page_id ), $summary ) );
}


function wp_mem_resharing_rest_set_policy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = absint( $request['id'] );
	$user_id = get_current_user_id();

	$input = array(
		'mode' => $request->get_param( 'mode' ),
	);
	if ( null !== $request->get_param( 'editorMaxLevel' ) ) {
		$input['editorMaxLevel'] = $request->get_param( 'editorMaxLevel' );
	}
	if ( null !== $request->get_param( 'delegates' ) ) {
		$input['delegates'] = $request->get_param( 'delegates' );
	}

	$summary = wp_mem_resharing_update_policy( $page_id, $user_id, $input );
	if ( is_wp_error( $summary ) ) {
		return $summary;
	}

	return rest_ensure_response( array_merge( array( 'pageId' => $page_id ), $summary ) );
}
