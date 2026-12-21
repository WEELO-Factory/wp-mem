<?php
/**
 * Workspace roles, effective capability inspection, role changes, and last-owner
 * protection backed by WordPress core roles and capability checks (#356).
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translate a string when WordPress l10n is loaded, or return it verbatim in CLI tests.
 *
 * @param string $text Source text.
 * @return string
 */
function wp_mem_roles_text( string $text ): string {
	return function_exists( '__' ) ? __( $text, 'wp-mem' ) : $text;
}

/**
 * Structured catalog of WordPress capabilities surfaced for workspace roles.
 *
 * Every entry maps directly to a WordPress core capability.
 *
 * @return array<int, array<string, string>>
 */
function wp_mem_roles_capability_catalog(): array {
	return array(
		array(
			'key'         => 'manageSettings',
			'capability'  => 'manage_options',
			'group'       => 'administration',
			'label'       => wp_mem_roles_text( 'Manage workspace settings' ),
			'description' => wp_mem_roles_text( 'Change site-wide workspace settings and administrative options.' ),
		),
		array(
			'key'         => 'manageRoles',
			'capability'  => 'promote_users',
			'group'       => 'administration',
			'label'       => wp_mem_roles_text( 'Change member roles' ),
			'description' => wp_mem_roles_text( 'Assign editable WordPress site roles to members of this site.' ),
		),
		array(
			'key'         => 'reviewMembers',
			'capability'  => 'list_users',
			'group'       => 'administration',
			'label'       => wp_mem_roles_text( 'Review member directory' ),
			'description' => wp_mem_roles_text( 'View the list of site members and their effective roles.' ),
		),
		array(
			'key'         => 'readPrivateContent',
			'capability'  => 'read_private_pages',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Read private workspace pages' ),
			'description' => wp_mem_roles_text( 'Read private pages authored by other workspace members.' ),
		),
		array(
			'key'         => 'editOthersPages',
			'capability'  => 'edit_others_pages',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Edit other members’ pages' ),
			'description' => wp_mem_roles_text( 'Edit pages created by other workspace members.' ),
		),
		array(
			'key'         => 'publishPages',
			'capability'  => 'publish_pages',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Publish pages' ),
			'description' => wp_mem_roles_text( 'Publish pages and share new databases or records with the workspace.' ),
		),
		array(
			'key'         => 'createPages',
			'capability'  => 'edit_pages',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Create and edit own pages' ),
			'description' => wp_mem_roles_text( 'Create draft pages and edit pages you authored.' ),
		),
		array(
			'key'         => 'publishPosts',
			'capability'  => 'publish_posts',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Publish posts' ),
			'description' => wp_mem_roles_text( 'Publish posts in the workspace.' ),
		),
		array(
			'key'         => 'createPosts',
			'capability'  => 'edit_posts',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Create and edit own posts' ),
			'description' => wp_mem_roles_text( 'Create draft posts and edit posts you authored.' ),
		),
		array(
			'key'         => 'accessWorkspace',
			'capability'  => 'read',
			'group'       => 'content',
			'label'       => wp_mem_roles_text( 'Open workspace' ),
			'description' => wp_mem_roles_text( 'Sign in and open the workspace and pages shared with you.' ),
		),
	);
}

/**
 * Administrative capabilities that cannot be granted by an actor who does not hold them.
 *
 * @return string[]
 */
function wp_mem_roles_privileged_capabilities(): array {
	return array(
		'manage_options',
		'promote_users',
		'delete_users',
		'edit_users',
		'create_users',
		'remove_users',
		'unfiltered_html',
		'manage_network',
		'manage_sites',
	);
}

/**
 * Resolve effective capabilities for one or more roles plus optional per-user overrides.
 *
 * Pure helper mirroring WP_User::get_role_caps(): combines role capabilities in order,
 * applies explicit non-role user capability overrides (including explicit false denials),
 * and honors multisite super-admin elevation unless do_not_allow is set.
 *
 * @param string[]             $role_slugs       Assigned role slugs.
 * @param array<string, array> $role_definitions Map of role slug => [ 'name' => ..., 'capabilities' => [...] ].
 * @param array<string, mixed> $user_caps        Optional per-user capability map (role slugs ignored).
 * @param bool                 $is_super_admin   Whether the user is a network super admin.
 * @return array<string, bool>
 */
function wp_mem_roles_resolve_effective_caps(
	array $role_slugs,
	array $role_definitions,
	array $user_caps = array(),
	bool $is_super_admin = false
): array {
	$effective = array();

	foreach ( $role_slugs as $slug ) {
		if ( ! is_string( $slug ) || ! isset( $role_definitions[ $slug ] ) ) {
			continue;
		}
		$role_caps = $role_definitions[ $slug ]['capabilities'] ?? array();
		if ( ! is_array( $role_caps ) ) {
			continue;
		}
		foreach ( $role_caps as $cap => $grant ) {
			if ( is_string( $cap ) && '' !== $cap ) {
				$effective[ $cap ] = (bool) $grant;
			}
		}
	}

	foreach ( $user_caps as $cap => $grant ) {
		if ( ! is_string( $cap ) || '' === $cap ) {
			continue;
		}
		// Skip role slug entries stored alongside direct caps in WP_User::$caps.
		if ( isset( $role_definitions[ $cap ] ) ) {
			continue;
		}
		$effective[ $cap ] = (bool) $grant;
	}

	if ( $is_super_admin && empty( $effective['do_not_allow'] ) ) {
		foreach ( wp_mem_roles_capability_catalog() as $entry ) {
			$effective[ $entry['capability'] ] = true;
		}
		foreach ( wp_mem_roles_privileged_capabilities() as $cap ) {
			$effective[ $cap ] = true;
		}
	}

	return $effective;
}

/**
 * Summarize effective capabilities into workspace capability flags and owner/member/guest tier.
 *
 * Classification relies strictly on effective capabilities and existing guest
 * scope markers, never on role slugs or names and without altering WordPress roles.
 *
 * @param array<string, mixed> $effective_caps  Resolved capability map.
 * @param bool                 $is_scoped_guest Whether the account is currently a page-only guest.
 * @return array<string, mixed>
 */
function wp_mem_roles_summarize_capabilities( array $effective_caps, bool $is_scoped_guest = false ): array {
	$capabilities = array();
	foreach ( wp_mem_roles_capability_catalog() as $entry ) {
		$capabilities[ $entry['key'] ] = ! empty( $effective_caps[ $entry['capability'] ] );
	}

	$is_owner = $capabilities['manageSettings'] && $capabilities['manageRoles'];
	$is_guest = ! $is_owner && $is_scoped_guest;

	if ( $is_owner ) {
		$tier        = 'owner';
		$tier_label  = wp_mem_roles_text( 'Owner' );
		$description = wp_mem_roles_text( 'Workspace owner with site-wide administration and role-management capabilities.' );
	} elseif ( $is_guest ) {
		$tier        = 'guest';
		$tier_label  = wp_mem_roles_text( 'Guest' );
		$description = wp_mem_roles_text( 'Page-only guest using the WordPress Subscriber role. Access is limited to explicitly shared pages; workspace administration and unshared workspace content remain restricted.' );
	} else {
		$tier        = 'member';
		$tier_label  = wp_mem_roles_text( 'Member' );
		$description = wp_mem_roles_text( 'Workspace member whose access is determined by effective WordPress capabilities.' );
	}

	return array(
		'tier'            => $tier,
		'tierLabel'       => $tier_label,
		'isOwner'         => $is_owner,
		'isGuest'         => $is_guest,
		'roleDescription' => $description,
		'capabilities'    => $capabilities,
	);
}

/**
 * Normalize member-role search, role filter, and pagination bounds.
 *
 * Pure helper shared by unit tests and GET /wp-mem/v1/roles/members.
 *
 * @param array<string, mixed> $params Raw query parameters.
 * @return array{search: string, role: string, page: int, perPage: int, offset: int}
 */
function wp_mem_roles_normalize_member_query( array $params ): array {
	$search = '';
	if ( isset( $params['search'] ) && is_string( $params['search'] ) ) {
		$search = trim( $params['search'] );
		if ( strlen( $search ) > 100 ) {
			$search = substr( $search, 0, 100 );
		}
	}

	$role = '';
	if ( isset( $params['role'] ) && is_string( $params['role'] ) ) {
		$role = trim( $params['role'] );
	}

	$page = isset( $params['page'] ) && is_numeric( $params['page'] ) ? (int) $params['page'] : 1;
	if ( $page < 1 ) {
		$page = 1;
	}

	$raw_per_page = null;
	if ( isset( $params['per_page'] ) && is_numeric( $params['per_page'] ) ) {
		$raw_per_page = (int) $params['per_page'];
	} elseif ( isset( $params['perPage'] ) && is_numeric( $params['perPage'] ) ) {
		$raw_per_page = (int) $params['perPage'];
	}
	$per_page = null !== $raw_per_page ? $raw_per_page : 50;
	if ( $per_page < 1 ) {
		$per_page = 1;
	} elseif ( $per_page > 100 ) {
		$per_page = 100;
	}

	return array(
		'search'  => $search,
		'role'    => $role,
		'page'    => $page,
		'perPage' => $per_page,
		'offset'  => ( $page - 1 ) * $per_page,
	);
}

/**
 * Compute total page count for a paginated member-role query.
 *
 * @param int $total    Total matching accounts.
 * @param int $per_page Page size (1..100).
 * @return int
 */
function wp_mem_roles_total_pages( int $total, int $per_page ): int {
	$total    = max( 0, $total );
	$per_page = max( 1, min( 100, $per_page ) );
	return $total > 0 ? (int) ceil( $total / $per_page ) : 1;
}

/**
 * Pure search, role-filter, and pagination helper over a list of member records.
 *
 * Mirrors the server-side WP_User_Query filtering and page boundaries so unit
 * tests can exercise >50 accounts deterministically without a database.
 *
 * @param array<int, array<string, mixed>> $members Candidate site member records.
 * @param array<string, mixed>             $params  Query parameters (`search`, `role`, `page`, `perPage`/`per_page`).
 * @return array{total: int, totalPages: int, page: int, perPage: int, members: array<int, array<string, mixed>>}
 */
function wp_mem_roles_paginate_members( array $members, array $params = array() ): array {
	$query    = wp_mem_roles_normalize_member_query( $params );
	$term     = strtolower( $query['search'] );
	$role     = $query['role'];
	$filtered = array();

	foreach ( $members as $member ) {
		if ( ! is_array( $member ) ) {
			continue;
		}
		if ( '' !== $role ) {
			$assigned = array();
			if ( isset( $member['roles'] ) && is_array( $member['roles'] ) ) {
				foreach ( $member['roles'] as $entry ) {
					if ( is_string( $entry ) ) {
						$assigned[] = $entry;
					} elseif ( is_array( $entry ) && isset( $entry['slug'] ) && is_string( $entry['slug'] ) ) {
						$assigned[] = $entry['slug'];
					}
				}
			}
			if ( ! in_array( $role, $assigned, true ) ) {
				continue;
			}
		}
		if ( '' !== $term ) {
			$haystack = strtolower(
				implode(
					' ',
					array_filter(
						array(
							(string) ( $member['login'] ?? $member['user_login'] ?? '' ),
							(string) ( $member['displayName'] ?? $member['display_name'] ?? '' ),
							(string) ( $member['nicename'] ?? $member['user_nicename'] ?? '' ),
						)
					)
				)
			);
			if ( false === strpos( $haystack, $term ) ) {
				continue;
			}
		}
		$filtered[] = $member;
	}

	$total       = count( $filtered );
	$total_pages = wp_mem_roles_total_pages( $total, $query['perPage'] );
	$slice       = array_slice( $filtered, $query['offset'], $query['perPage'] );

	return array(
		'total'      => $total,
		'totalPages' => $total_pages,
		'page'       => $query['page'],
		'perPage'    => $query['perPage'],
		'members'    => array_values( $slice ),
	);
}

/**
 * Evaluate whether an actor may change a target member's site role.
 *
 * Pure policy engine shared by unit tests, REST routes, and MCP abilities.
 * Enforces site scoping, core promotion checks, editable-role checks,
 * self-escalation and privilege-escalation prevention, and last-owner protection.
 *
 * @param array<string, mixed> $context Transition context.
 * @return array<string, mixed>
 */
function wp_mem_roles_evaluate_transition( array $context ): array {
	$deny = static function ( string $code, string $message, int $status ): array {
		return array(
			'allowed' => false,
			'code'    => $code,
			'message' => $message,
			'status'  => $status,
		);
	};

	$site_id           = (int) ( $context['siteId'] ?? 0 );
	$requested_site_id = isset( $context['requestedSiteId'] ) && null !== $context['requestedSiteId']
		? (int) $context['requestedSiteId']
		: null;
	$actor             = is_array( $context['actor'] ?? null ) ? $context['actor'] : array();
	$target            = is_array( $context['target'] ?? null ) ? $context['target'] : array();
	$target_role       = is_string( $context['targetRole'] ?? null ) ? trim( $context['targetRole'] ) : '';
	$all_roles         = is_array( $context['allRoles'] ?? null ) ? $context['allRoles'] : array();
	$editable_roles    = is_array( $context['editableRoles'] ?? null ) ? $context['editableRoles'] : array();
	$other_owner_count = max( 0, (int) ( $context['otherOwnerCount'] ?? 0 ) );

	$actor_id         = (int) ( $actor['id'] ?? 0 );
	$actor_logged_in  = $actor_id > 0;
	$actor_member     = ! empty( $actor['isSiteMember'] ) || ! empty( $actor['isSuperAdmin'] );
	$can_promote      = ! empty( $actor['canPromoteUsers'] );
	$can_promote_user = ! empty( $actor['canPromoteTarget'] );
	$actor_caps       = is_array( $actor['effectiveCaps'] ?? null ) ? $actor['effectiveCaps'] : array();
	$actor_super      = ! empty( $actor['isSuperAdmin'] );

	if ( ! $actor_logged_in ) {
		return $deny( 'wp_mem_unauthenticated', wp_mem_roles_text( 'Sign in to manage workspace roles.' ), 401 );
	}
	if ( ! $actor_member || ! $can_promote ) {
		return $deny( 'wp_mem_forbidden', wp_mem_roles_text( 'You do not have permission to change member roles.' ), 403 );
	}
	if ( null !== $requested_site_id && $requested_site_id !== $site_id ) {
		return $deny( 'wp_mem_wrong_site', wp_mem_roles_text( 'Role changes are scoped to the current site.' ), 403 );
	}

	$target_id = (int) ( $target['id'] ?? 0 );
	if ( $target_id <= 0 || empty( $target['exists'] ) ) {
		return $deny( 'wp_mem_user_not_found', wp_mem_roles_text( 'The requested user could not be found.' ), 404 );
	}
	if ( empty( $target['isSiteMember'] ) ) {
		return $deny( 'wp_mem_foreign_user', wp_mem_roles_text( 'That account is not a member of this site.' ), 403 );
	}
	if ( ! $can_promote_user ) {
		return $deny( 'wp_mem_cannot_promote_user', wp_mem_roles_text( 'You do not have permission to change this member’s role.' ), 403 );
	}
	if ( '' === $target_role || ! isset( $all_roles[ $target_role ] ) ) {
		return $deny( 'wp_mem_invalid_role', wp_mem_roles_text( 'Choose a valid WordPress role for this site.' ), 400 );
	}
	if ( ! in_array( $target_role, $editable_roles, true ) ) {
		return $deny( 'wp_mem_role_not_editable', wp_mem_roles_text( 'You are not allowed to assign that role.' ), 403 );
	}

	$target_current_caps = is_array( $target['effectiveCaps'] ?? null ) ? $target['effectiveCaps'] : array();
	$target_user_caps    = is_array( $target['userCaps'] ?? null ) ? $target['userCaps'] : array();
	$target_super        = ! empty( $target['isSuperAdmin'] );

	$role_only_caps = wp_mem_roles_resolve_effective_caps( array( $target_role ), $all_roles );
	$resulting_caps = wp_mem_roles_resolve_effective_caps( array( $target_role ), $all_roles, $target_user_caps, $target_super );

	// Prevent self-escalation: an actor cannot assign themselves any capability they do not already hold.
	if ( $actor_id === $target_id && ! $actor_super ) {
		foreach ( array_merge( $role_only_caps, $resulting_caps ) as $cap => $granted ) {
			if ( $granted && empty( $actor_caps[ $cap ] ) ) {
				return $deny(
					'wp_mem_self_escalation',
					wp_mem_roles_text( 'You cannot assign yourself a role with capabilities you do not already hold.' ),
					403
				);
			}
		}
	}

	// Prevent privilege escalation: a non-super-admin cannot grant administrative capabilities they lack.
	if ( ! $actor_super ) {
		foreach ( wp_mem_roles_privileged_capabilities() as $privileged_cap ) {
			if ( ! empty( $role_only_caps[ $privileged_cap ] ) && empty( $actor_caps[ $privileged_cap ] ) ) {
				return $deny(
					'wp_mem_privilege_escalation',
					wp_mem_roles_text( 'You cannot assign a role with administrative capabilities you do not hold.' ),
					403
				);
			}
		}
	}

	// Prevent removing the last workspace owner on this site.
	$was_owner     = wp_mem_roles_summarize_capabilities( $target_current_caps )['isOwner'];
	$will_be_owner = wp_mem_roles_summarize_capabilities( $resulting_caps )['isOwner'];

	if ( $was_owner && ! $will_be_owner && $other_owner_count < 1 ) {
		return $deny(
			'wp_mem_last_owner',
			wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' ),
			409
		);
	}

	return array(
		'allowed'          => true,
		'role'             => $target_role,
		'resultingCaps'    => $resulting_caps,
		'resultingSummary' => wp_mem_roles_summarize_capabilities( $resulting_caps ),
	);
}

/**
 * Ensure WordPress core's get_editable_roles() is available during REST and ability requests.
 *
 * @return void
 */
function wp_mem_roles_ensure_user_admin_loaded(): void {
	if ( ! function_exists( 'get_editable_roles' ) && defined( 'ABSPATH' ) ) {
		$user_admin = ABSPATH . 'wp-admin/includes/user.php';
		if ( is_file( $user_admin ) ) {
			require_once $user_admin;
		}
	}
}

/**
 * Collect all registered WordPress role definitions for the current site.
 *
 * @return array<string, array{name: string, capabilities: array<string, bool>}>
 */
function wp_mem_roles_all_role_definitions(): array {
	if ( ! function_exists( 'wp_roles' ) ) {
		return array();
	}
	$wp_roles = wp_roles();
	$roles    = is_object( $wp_roles ) && is_array( $wp_roles->roles ) ? $wp_roles->roles : array();
	$out      = array();

	foreach ( $roles as $slug => $details ) {
		if ( ! is_string( $slug ) || ! is_array( $details ) ) {
			continue;
		}
		$caps = array();
		if ( isset( $details['capabilities'] ) && is_array( $details['capabilities'] ) ) {
			foreach ( $details['capabilities'] as $cap => $grant ) {
				if ( is_string( $cap ) && '' !== $cap ) {
					$caps[ $cap ] = (bool) $grant;
				}
			}
		}
		$out[ $slug ] = array(
			'name'         => isset( $details['name'] ) ? (string) $details['name'] : $slug,
			'capabilities' => $caps,
		);
	}

	return $out;
}

/**
 * Return the editable role slugs for the current user using WordPress core's get_editable_roles().
 *
 * @return string[]
 */
function wp_mem_roles_editable_role_slugs(): array {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'promote_users' ) ) {
		return array();
	}
	wp_mem_roles_ensure_user_admin_loaded();
	if ( ! function_exists( 'get_editable_roles' ) ) {
		return array();
	}
	$editable = get_editable_roles();
	return is_array( $editable ) ? array_values( array_filter( array_keys( $editable ), 'is_string' ) ) : array();
}

/**
 * Check whether a user belongs to the specified site (current site by default).
 *
 * Matches WordPress multisite's site-capability meta membership check on both
 * single-site and multisite installs.
 *
 * @param int      $user_id User ID.
 * @param int|null $blog_id Optional site ID.
 * @return bool
 */
function wp_mem_roles_is_site_member( int $user_id, ?int $blog_id = null ): bool {
	if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
		return false;
	}
	$user = get_userdata( $user_id );
	if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) {
		return false;
	}

	$blog_id = null !== $blog_id ? $blog_id : ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 );

	if ( function_exists( 'is_multisite' ) && is_multisite() ) {
		return function_exists( 'is_user_member_of_blog' ) && is_user_member_of_blog( $user_id, $blog_id );
	}

	global $wpdb;
	if ( isset( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) && function_exists( 'metadata_exists' ) ) {
		$cap_key = $wpdb->get_blog_prefix( $blog_id ) . 'capabilities';
		if ( ! metadata_exists( 'user', $user_id, $cap_key ) ) {
			return false;
		}
		$raw = get_user_meta( $user_id, $cap_key, true );
		return is_array( $raw ) && ! empty( $raw );
	}

	return ! empty( $user->roles ) || ! empty( $user->caps );
}

/**
 * Read a live WP_User's effective capabilities via WordPress core user_can().
 *
 * @param WP_User $user WordPress user object.
 * @return array<string, bool>
 */
function wp_mem_roles_user_effective_caps( WP_User $user ): array {
	$caps = array();

	if ( is_array( $user->allcaps ) ) {
		foreach ( $user->allcaps as $cap => $grant ) {
			if ( is_string( $cap ) && '' !== $cap ) {
				$caps[ $cap ] = (bool) $grant;
			}
		}
	}

	$tracked = array_merge(
		array_column( wp_mem_roles_capability_catalog(), 'capability' ),
		wp_mem_roles_privileged_capabilities()
	);

	foreach ( array_unique( $tracked ) as $cap ) {
		$caps[ $cap ] = function_exists( 'user_can' ) ? (bool) user_can( $user, $cap ) : ! empty( $caps[ $cap ] );
	}

	return $caps;
}

/**
 * Check whether a user is a multisite network super admin.
 *
 * On single-site WordPress, is_super_admin() aliases has_cap('delete_users'), so it must
 * only be treated as network-level elevation when multisite is actually active.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function wp_mem_roles_is_network_super_admin( int $user_id ): bool {
	return $user_id > 0
		&& function_exists( 'is_multisite' )
		&& is_multisite()
		&& function_exists( 'is_super_admin' )
		&& is_super_admin( $user_id );
}

/**
 * Determine whether a WordPress user is an effective workspace owner on the current site.
 *
 * @param int|WP_User $user User ID or object.
 * @return bool
 */
function wp_mem_roles_is_effective_owner( $user ): bool {
	if ( is_int( $user ) || is_numeric( $user ) ) {
		$user = function_exists( 'get_userdata' ) ? get_userdata( (int) $user ) : null;
	}
	if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) {
		return false;
	}
	return (bool) user_can( $user, 'manage_options' ) && (bool) user_can( $user, 'promote_users' );
}

/**
 * Return user IDs of all effective workspace owners who are members of the current site.
 *
 * Queries candidates by WordPress's manage_options capability and verifies live
 * effective owner capabilities (manage_options + promote_users) on each member.
 *
 * @param int|null $blog_id Optional site ID.
 * @return int[]
 */
function wp_mem_roles_site_owner_ids( ?int $blog_id = null ): array {
	if ( ! function_exists( 'get_users' ) ) {
		return array();
	}
	$blog_id    = null !== $blog_id ? $blog_id : (int) get_current_blog_id();
	$candidates = get_users(
		array(
			'blog_id'    => $blog_id,
			'capability' => 'manage_options',
			'orderby'    => 'ID',
			'order'      => 'ASC',
		)
	);

	$owner_ids = array();
	foreach ( $candidates as $candidate ) {
		if ( ! ( $candidate instanceof WP_User ) ) {
			continue;
		}
		if ( ! wp_mem_roles_is_site_member( (int) $candidate->ID, $blog_id ) ) {
			continue;
		}
		if ( wp_mem_roles_is_effective_owner( $candidate ) ) {
			$owner_ids[] = (int) $candidate->ID;
		}
	}

	$owner_ids = array_values( array_unique( $owner_ids ) );
	sort( $owner_ids, SORT_NUMERIC );
	return $owner_ids;
}

/**
 * Format role definitions with effective capability summaries for UI and API responses.
 *
 * @param bool $only_editable Return only editable roles when true.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_roles_format_role_definitions( bool $only_editable = false ): array {
	$all_roles      = wp_mem_roles_all_role_definitions();
	$editable_slugs = wp_mem_roles_editable_role_slugs();
	$out            = array();

	foreach ( $all_roles as $slug => $details ) {
		$is_editable = in_array( $slug, $editable_slugs, true );
		if ( $only_editable && ! $is_editable ) {
			continue;
		}
		$effective = wp_mem_roles_resolve_effective_caps( array( $slug ), $all_roles );
		$summary   = wp_mem_roles_summarize_capabilities( $effective );
		$label     = function_exists( 'translate_user_role' ) ? translate_user_role( $details['name'] ) : $details['name'];

		$out[] = array(
			'slug'         => $slug,
			'name'         => $label,
			'tier'         => $summary['tier'],
			'tierLabel'    => $summary['tierLabel'],
			'isOwner'      => $summary['isOwner'],
			'editable'     => $is_editable,
			'capabilities' => $summary['capabilities'],
		);
	}

	return $out;
}

/**
 * Format a site member's role and effective capability summary.
 *
 * Admin-only fields (login, isLastOwner, canChangeRole, assignableRoles) are included
 * only when explicitly requested for callers who passed list_users permission checks.
 *
 * @param WP_User $user                 Member user object.
 * @param int[]   $owner_ids            Effective owner IDs on the current site.
 * @param bool    $include_admin_fields Include member-management metadata for authorized reviewers.
 * @return array<string, mixed>
 */
function wp_mem_roles_format_member( WP_User $user, array $owner_ids = array(), bool $include_admin_fields = false ): array {
	$all_roles       = wp_mem_roles_all_role_definitions();
	$effective_caps  = wp_mem_roles_user_effective_caps( $user );
	$is_scoped_guest = function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( (int) $user->ID );
	$summary         = wp_mem_roles_summarize_capabilities( $effective_caps, $is_scoped_guest );
	$assigned_roles  = array();

	foreach ( (array) $user->roles as $slug ) {
		if ( ! is_string( $slug ) || '' === $slug ) {
			continue;
		}
		$raw_name         = isset( $all_roles[ $slug ]['name'] ) ? $all_roles[ $slug ]['name'] : $slug;
		$assigned_roles[] = array(
			'slug' => $slug,
			'name' => function_exists( 'translate_user_role' ) ? translate_user_role( $raw_name ) : $raw_name,
		);
	}

	$display_name = '' !== trim( (string) $user->display_name ) ? (string) $user->display_name : (string) $user->user_login;

	$record = array(
		'id'               => (int) $user->ID,
		'displayName'      => $display_name,
		'roles'            => $assigned_roles,
		'primaryRole'      => isset( $assigned_roles[0]['slug'] ) ? $assigned_roles[0]['slug'] : '',
		'hasMultipleRoles' => count( $assigned_roles ) > 1,
		'tier'             => $summary['tier'],
		'tierLabel'        => $summary['tierLabel'],
		'isOwner'          => $summary['isOwner'],
		'isGuest'          => $summary['isGuest'],
		'roleDescription'  => $summary['roleDescription'],
		'capabilities'     => $summary['capabilities'],
		'isCurrentUser'    => (int) $user->ID === (int) get_current_user_id(),
	);

	if ( $include_admin_fields ) {
		$other_owners      = array_values( array_diff( $owner_ids, array( (int) $user->ID ) ) );
		$other_owner_count = count( $other_owners );
		$is_last_owner     = $summary['isOwner'] && 0 === $other_owner_count;
		$editable_slugs    = wp_mem_roles_editable_role_slugs();
		$actor             = wp_get_current_user();
		$actor_caps        = $actor instanceof WP_User ? wp_mem_roles_user_effective_caps( $actor ) : array();
		$actor_super       = $actor instanceof WP_User && wp_mem_roles_is_network_super_admin( (int) $actor->ID );
		$can_promote_user  = current_user_can( 'promote_users' ) && current_user_can( 'promote_user', (int) $user->ID );
		$assignable        = array();

		if ( $can_promote_user ) {
			foreach ( $editable_slugs as $candidate_role ) {
				$check = wp_mem_roles_evaluate_transition(
					array(
						'siteId'          => (int) get_current_blog_id(),
						'actor'           => array(
							'id'               => (int) $actor->ID,
							'isSiteMember'     => wp_mem_roles_is_site_member( (int) $actor->ID ),
							'isSuperAdmin'     => $actor_super,
							'canPromoteUsers'  => true,
							'canPromoteTarget' => true,
							'effectiveCaps'    => $actor_caps,
						),
						'target'          => array(
							'id'            => (int) $user->ID,
							'exists'        => true,
							'isSiteMember'  => true,
							'isSuperAdmin'  => wp_mem_roles_is_network_super_admin( (int) $user->ID ),
							'roles'         => (array) $user->roles,
							'effectiveCaps' => $effective_caps,
							'userCaps'      => is_array( $user->caps ) ? $user->caps : array(),
						),
						'targetRole'      => $candidate_role,
						'allRoles'        => $all_roles,
						'editableRoles'   => $editable_slugs,
						'otherOwnerCount' => $other_owner_count,
					)
				);
				if ( ! empty( $check['allowed'] ) ) {
					$assignable[] = $candidate_role;
				}
			}
		}

		$record['login']           = (string) $user->user_login;
		$record['isLastOwner']     = $is_last_owner;
		$record['canChangeRole']   = $can_promote_user && ! empty( $assignable );
		$record['assignableRoles'] = $assignable;
	}

	return $record;
}

/**
 * Apply an authorized site role change using core checks and last-owner protection.
 *
 * Updates only the user's WordPress site role; individual page sharing grants in post meta
 * are never modified.
 *
 * @param int      $target_user_id    Target WordPress user ID.
 * @param string   $new_role          Target editable role slug.
 * @param int|null $requested_site_id Optional site ID guard.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_roles_change_user_role( int $target_user_id, string $new_role, ?int $requested_site_id = null ) {
	$actor_id = (int) get_current_user_id();
	$site_id  = (int) get_current_blog_id();
	$actor    = $actor_id > 0 ? get_userdata( $actor_id ) : null;
	$target   = $target_user_id > 0 ? get_userdata( $target_user_id ) : null;

	$all_roles      = wp_mem_roles_all_role_definitions();
	$editable_slugs = wp_mem_roles_editable_role_slugs();
	$owner_ids      = wp_mem_roles_site_owner_ids( $site_id );
	$other_owners   = array_values( array_diff( $owner_ids, array( $target_user_id ) ) );

	$actor_is_super  = $actor instanceof WP_User && wp_mem_roles_is_network_super_admin( (int) $actor->ID );
	$target_is_super = $target instanceof WP_User && wp_mem_roles_is_network_super_admin( (int) $target->ID );

	$decision = wp_mem_roles_evaluate_transition(
		array(
			'siteId'          => $site_id,
			'requestedSiteId' => $requested_site_id,
			'actor'           => array(
				'id'               => $actor_id,
				'isSiteMember'     => wp_mem_roles_is_site_member( $actor_id, $site_id ),
				'isSuperAdmin'     => $actor_is_super,
				'canPromoteUsers'  => current_user_can( 'promote_users' ),
				'canPromoteTarget' => $target instanceof WP_User && current_user_can( 'promote_user', $target_user_id ),
				'effectiveCaps'    => $actor instanceof WP_User ? wp_mem_roles_user_effective_caps( $actor ) : array(),
			),
			'target'          => array(
				'id'            => $target_user_id,
				'exists'        => $target instanceof WP_User && $target->exists(),
				'isSiteMember'  => wp_mem_roles_is_site_member( $target_user_id, $site_id ),
				'isSuperAdmin'  => $target_is_super,
				'roles'         => $target instanceof WP_User ? array_values( (array) $target->roles ) : array(),
				'effectiveCaps' => $target instanceof WP_User ? wp_mem_roles_user_effective_caps( $target ) : array(),
				'userCaps'      => $target instanceof WP_User && is_array( $target->caps ) ? $target->caps : array(),
			),
			'targetRole'      => $new_role,
			'allRoles'        => $all_roles,
			'editableRoles'   => $editable_slugs,
			'otherOwnerCount' => count( $other_owners ),
		)
	);

	if ( empty( $decision['allowed'] ) ) {
		return new WP_Error(
			(string) $decision['code'],
			(string) $decision['message'],
			array( 'status' => (int) $decision['status'] )
		);
	}

	$previous_roles = array_values( (array) $target->roles );
	$role_slug      = (string) $decision['role'];
	$changed        = array( $role_slug ) !== $previous_roles;

	if ( $changed ) {
		// WordPress core role change: updates only site capabilities meta, leaving page grants untouched.
		$target->set_role( $role_slug );
		if ( function_exists( 'clean_user_cache' ) ) {
			clean_user_cache( $target_user_id );
		}
	}

	$refreshed   = new WP_User( $target_user_id );
	$after_ids   = wp_mem_roles_site_owner_ids( $site_id );
	$can_inspect = current_user_can( 'list_users' );

	return array(
		'siteId'              => $site_id,
		'changed'             => $changed,
		'previousRoles'       => $previous_roles,
		'member'              => wp_mem_roles_format_member( $refreshed, $after_ids, $can_inspect ),
		'ownerCount'          => count( $after_ids ),
		'pageGrantsPreserved' => true,
	);
}

/**
 * WordPress core hook: prevent deleting or removing the last workspace owner on the current site.
 *
 * @param string[] $caps    Primitive capabilities required.
 * @param string   $cap     Capability being checked.
 * @param int      $user_id Acting user ID.
 * @param array    $args    Additional context arguments (target user ID in $args[0]).
 * @return string[]
 */
function wp_mem_roles_protect_last_owner_cap( array $caps, string $cap, int $user_id, array $args ): array {
	static $checking = false;

	if ( $checking || ! in_array( $cap, array( 'delete_user', 'remove_user' ), true ) ) {
		return $caps;
	}

	$target_id = isset( $args[0] ) ? (int) $args[0] : 0;
	if ( $target_id <= 0 ) {
		return $caps;
	}

	$checking = true;
	try {
		if ( wp_mem_roles_is_site_member( $target_id ) && wp_mem_roles_is_effective_owner( $target_id ) ) {
			$other_owners = array_diff( wp_mem_roles_site_owner_ids(), array( $target_id ) );
			if ( empty( $other_owners ) ) {
				$caps[] = 'do_not_allow';
			}
		}
	} finally {
		$checking = false;
	}

	return $caps;
}

/**
 * WordPress core hook: prevent demoting the last workspace owner via wp-admin user profile forms.
 *
 * @param WP_Error $errors Validation error bag.
 * @param bool     $update Whether updating an existing user.
 * @param stdClass $user   Incoming user data.
 * @return void
 */
function wp_mem_roles_protect_last_owner_profile( $errors, bool $update, $user ): void {
	if ( ! $update || ! ( $errors instanceof WP_Error ) || empty( $user->ID ) || ! isset( $user->role ) ) {
		return;
	}

	$target_id = (int) $user->ID;
	if ( ! wp_mem_roles_is_site_member( $target_id ) || ! wp_mem_roles_is_effective_owner( $target_id ) ) {
		return;
	}

	$existing = get_userdata( $target_id );
	if ( ! ( $existing instanceof WP_User ) ) {
		return;
	}

	$all_roles  = wp_mem_roles_all_role_definitions();
	$next_roles = '' !== (string) $user->role ? array( (string) $user->role ) : array();
	$next_caps  = wp_mem_roles_resolve_effective_caps(
		$next_roles,
		$all_roles,
		is_array( $existing->caps ) ? $existing->caps : array(),
		wp_mem_roles_is_network_super_admin( $target_id )
	);

	if ( wp_mem_roles_summarize_capabilities( $next_caps )['isOwner'] ) {
		return;
	}

	$other_owners = array_diff( wp_mem_roles_site_owner_ids(), array( $target_id ) );
	if ( empty( $other_owners ) ) {
		$errors->add(
			'wp_mem_last_owner',
			wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' )
		);
	}
}

/**
 * WordPress core hook: prevent demoting the last workspace owner via core /wp/v2/users REST updates.
 *
 * @param mixed           $response Current callback response.
 * @param array           $handler  Matched route handler.
 * @param WP_REST_Request $request  REST request.
 * @return mixed
 */
function wp_mem_roles_protect_last_owner_rest( $response, array $handler, $request ) {
	if ( is_wp_error( $response ) || ! ( $request instanceof WP_REST_Request ) ) {
		return $response;
	}
	if ( ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
		return $response;
	}
	if ( ! $request->has_param( 'roles' ) ) {
		return $response;
	}

	$route = (string) $request->get_route();
	if ( ! preg_match( '#^/wp/v2/users/(?:(?P<id>\d+)|me)$#D', $route, $matches ) ) {
		return $response;
	}

	$target_id = isset( $matches['id'] ) && '' !== $matches['id'] ? (int) $matches['id'] : (int) get_current_user_id();
	if ( $target_id <= 0 || ! wp_mem_roles_is_site_member( $target_id ) || ! wp_mem_roles_is_effective_owner( $target_id ) ) {
		return $response;
	}

	$existing = get_userdata( $target_id );
	if ( ! ( $existing instanceof WP_User ) ) {
		return $response;
	}

	$incoming   = $request->get_param( 'roles' );
	$next_roles = is_array( $incoming ) ? array_values( array_filter( $incoming, 'is_string' ) ) : array();
	$all_roles  = wp_mem_roles_all_role_definitions();
	$next_caps  = wp_mem_roles_resolve_effective_caps(
		$next_roles,
		$all_roles,
		is_array( $existing->caps ) ? $existing->caps : array(),
		wp_mem_roles_is_network_super_admin( $target_id )
	);

	if ( wp_mem_roles_summarize_capabilities( $next_caps )['isOwner'] ) {
		return $response;
	}

	$other_owners = array_diff( wp_mem_roles_site_owner_ids(), array( $target_id ) );
	if ( empty( $other_owners ) ) {
		return new WP_Error(
			'wp_mem_last_owner',
			wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' ),
			array( 'status' => 409 )
		);
	}

	return $response;
}

/**
 * REST handler: GET /wp-mem/v1/roles/me
 *
 * Returns the signed-in user's own effective role/capabilities and role capability definitions.
 * Never returns member directories, other users' data, or owner counts.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_roles_rest_me( WP_REST_Request $request ) {
	$user = wp_get_current_user();
	if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) {
		return new WP_Error( 'wp_mem_unauthenticated', wp_mem_roles_text( 'Sign in to view your workspace role.' ), array( 'status' => 401 ) );
	}

	$definitions   = wp_mem_roles_format_role_definitions( false );
	$selected_slug = trim( (string) $request->get_param( 'role' ) );
	$selected_role = null;

	if ( '' !== $selected_slug ) {
		foreach ( $definitions as $definition ) {
			if ( $definition['slug'] === $selected_slug ) {
				$selected_role = $definition;
				break;
			}
		}
		if ( null === $selected_role ) {
			return new WP_Error( 'wp_mem_invalid_role', wp_mem_roles_text( 'Unknown WordPress role for this site.' ), array( 'status' => 400 ) );
		}
	}

	$payload = array(
		'siteId'            => (int) get_current_blog_id(),
		'user'              => wp_mem_roles_format_member( $user, array(), false ),
		'permissions'       => array(
			'canReviewMembers' => current_user_can( 'list_users' ),
			'canManageRoles'   => current_user_can( 'promote_users' ),
		),
		'roleDefinitions'   => $definitions,
		'capabilityCatalog' => wp_mem_roles_capability_catalog(),
		'pageGrantsNote'    => wp_mem_roles_text( 'Site roles control workspace-wide capabilities. Individual page sharing grants are managed separately on each page and are preserved when a site role changes.' ),
	);

	if ( null !== $selected_role ) {
		$payload['selectedRole'] = $selected_role;
	}

	return new WP_REST_Response( $payload, 200 );
}

/**
 * REST handler: GET /wp-mem/v1/roles/members
 *
 * Returns site members with effective roles/capabilities and editable roles.
 * Strictly requires WordPress core list_users capability.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_roles_rest_list_members( WP_REST_Request $request ) {
	if ( ! current_user_can( 'list_users' ) ) {
		return new WP_Error( 'wp_mem_forbidden', wp_mem_roles_text( 'You do not have permission to review site members.' ), array( 'status' => 403 ) );
	}

	$site_id    = (int) get_current_blog_id();
	$normalized = wp_mem_roles_normalize_member_query(
		array(
			'search'   => $request->get_param( 'search' ),
			'role'     => $request->get_param( 'role' ),
			'page'     => $request->get_param( 'page' ),
			'per_page' => $request->get_param( 'per_page' ) ?? $request->get_param( 'perPage' ),
		)
	);
	$search     = $normalized['search'];
	$role       = $normalized['role'];
	$page       = $normalized['page'];
	$per_page   = $normalized['perPage'];

	if ( '' !== $role ) {
		$all_roles = wp_mem_roles_all_role_definitions();
		if ( ! isset( $all_roles[ $role ] ) ) {
			return new WP_Error( 'wp_mem_invalid_role', wp_mem_roles_text( 'Unknown WordPress role filter.' ), array( 'status' => 400 ) );
		}
	}

	$query_args = array(
		'blog_id'     => $site_id,
		'number'      => $per_page,
		'paged'       => $page,
		'orderby'     => 'ID',
		'order'       => 'ASC',
		'count_total' => true,
	);
	global $wpdb;
	if ( ! is_multisite() && isset( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ) {
		$cap_key                  = $wpdb->get_blog_prefix( $site_id ) . 'capabilities';
		$query_args['meta_query'] = array(
			'relation' => 'AND',
			array(
				'key'     => $cap_key,
				'compare' => 'EXISTS',
			),
			array(
				'key'     => $cap_key,
				'value'   => array( '', 'a:0:{}' ),
				'compare' => 'NOT IN',
			),
		);
	}
	if ( '' !== $search ) {
		$query_args['search']         = '*' . $search . '*';
		$query_args['search_columns'] = array( 'user_login', 'display_name', 'user_nicename' );
	}
	if ( '' !== $role ) {
		$query_args['role'] = $role;
	}

	$query       = new WP_User_Query( $query_args );
	$users       = $query->get_results();
	$total       = (int) $query->get_total();
	$total_pages = wp_mem_roles_total_pages( $total, $per_page );
	$owner_ids   = wp_mem_roles_site_owner_ids( $site_id );
	$members     = array();

	foreach ( $users as $user ) {
		if ( ! ( $user instanceof WP_User ) || ! wp_mem_roles_is_site_member( (int) $user->ID, $site_id ) ) {
			continue;
		}
		$members[] = wp_mem_roles_format_member( $user, $owner_ids, true );
	}

	return new WP_REST_Response(
		array(
			'siteId'         => $site_id,
			'ownerCount'     => count( $owner_ids ),
			'total'          => $total,
			'totalPages'     => $total_pages,
			'page'           => $page,
			'perPage'        => $per_page,
			'canManageRoles' => current_user_can( 'promote_users' ),
			'editableRoles'  => wp_mem_roles_format_role_definitions( true ),
			'members'        => $members,
		),
		200
	);
}

/**
 * REST handler: POST /wp-mem/v1/roles/members/(?P<user_id>\d+)
 *
 * Updates a site member's WordPress role using core promotion and editable-role checks.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_roles_rest_change_member( WP_REST_Request $request ) {
	if ( ! current_user_can( 'promote_users' ) ) {
		return new WP_Error( 'wp_mem_forbidden', wp_mem_roles_text( 'You do not have permission to change member roles.' ), array( 'status' => 403 ) );
	}

	$target_id = (int) $request->get_param( 'user_id' );
	$role      = trim( (string) $request->get_param( 'role' ) );
	$raw_site  = $request->get_param( 'siteId' );
	$site_id   = null !== $raw_site && '' !== $raw_site ? (int) $raw_site : null;

	$result = wp_mem_roles_change_user_role( $target_id, $role, $site_id );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return new WP_REST_Response( $result, 200 );
}

/**
 * Register REST routes for workspace role inspection and role management.
 *
 * @return void
 */
function wp_mem_roles_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/roles/me',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_roles_rest_me',
			'permission_callback' => static function (): bool {
				return is_user_logged_in() && current_user_can( 'read' );
			},
			'args'                => array(
				'role' => array(
					'type'     => 'string',
					'required' => false,
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/roles/members',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wp_mem_roles_rest_list_members',
			'permission_callback' => static function (): bool {
				return is_user_logged_in() && current_user_can( 'list_users' );
			},
			'args'                => array(
				'search'   => array(
					'type'              => 'string',
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'role'     => array(
					'type'     => 'string',
					'required' => false,
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 50,
				),
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/roles/members/(?P<user_id>\d+)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_roles_rest_change_member',
			'permission_callback' => static function (): bool {
				return is_user_logged_in() && current_user_can( 'promote_users' );
			},
			'args'                => array(
				'user_id' => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
				'role'    => array(
					'type'     => 'string',
					'required' => true,
				),
				'siteId'  => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => false,
				),
			),
		)
	);
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_roles_register_routes' );
	add_action( 'user_profile_update_errors', 'wp_mem_roles_protect_last_owner_profile', 10, 3 );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'map_meta_cap', 'wp_mem_roles_protect_last_owner_cap', 10, 4 );
	add_filter( 'rest_request_before_callbacks', 'wp_mem_roles_protect_last_owner_rest', 10, 3 );
}
