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
 * Determine whether a stored WordPress capabilities meta array grants effective owner status.
 *
 * Pure helper shared by isolated unit tests and live user-meta write guards.
 *
 * @param mixed                $caps_map       Proposed or stored capabilities array.
 * @param array<string, array> $all_roles      Registered role definitions.
 * @param bool                 $is_super_admin Whether the target is a network super admin.
 * @return bool
 */
function wp_mem_roles_caps_map_is_owner( $caps_map, array $all_roles, bool $is_super_admin = false ): bool {
	$caps_array = is_array( $caps_map ) ? $caps_map : array();
	$role_slugs = array();

	foreach ( $caps_array as $key => $grant ) {
		if ( is_string( $key ) && ! empty( $grant ) && isset( $all_roles[ $key ] ) ) {
			$role_slugs[] = $key;
		}
	}

	$effective = wp_mem_roles_resolve_effective_caps( $role_slugs, $all_roles, $caps_array, $is_super_admin );
	return (bool) wp_mem_roles_summarize_capabilities( $effective )['isOwner'];
}

/**
 * Return the per-site wp_options key used to serialize owner-role mutations.
 *
 * @param int|null $blog_id Optional site ID.
 * @return string
 */
function wp_mem_roles_owner_lock_option_name( ?int $blog_id = null ): string {
	$site_id = null !== $blog_id ? $blog_id : ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 );
	return 'wp_mem_roles_owner_lock_' . max( 1, $site_id );
}

/**
 * Parse a serialized owner-lock lease value (`<expires_unix>:<token>`).
 *
 * @param mixed $raw Raw option_value stored in wp_options.
 * @return array{expires: int, token: string}|null
 */
function wp_mem_roles_parse_owner_lock_lease( $raw ): ?array {
	if ( ! is_string( $raw ) ) {
		return null;
	}
	$raw = trim( $raw );
	if ( '' === $raw || ! preg_match( '/^(?P<expires>\d+):(?P<token>[A-Za-z0-9_-]{8,128})$/', $raw, $matches ) ) {
		return null;
	}

	return array(
		'expires' => (int) $matches['expires'],
		'token'   => (string) $matches['token'],
	);
}

/**
 * Return process-local state for reentrant owner locks and verified role writes.
 *
 * @return array<string, mixed>
 */
function &wp_mem_roles_lock_state(): array {
	static $state = array(
		'held'                => array(),
		'verified'            => array(),
		'profile_locks'       => array(),
		'blocked_meta'        => array(),
		'shutdown_registered' => false,
	);
	return $state;
}

/**
 * Mark or unmark a user's capability write as already verified under the active site owner lock.
 *
 * @param int  $site_id Site ID.
 * @param int  $user_id User ID.
 * @param bool $active  True to mark verified, false to unmark.
 * @return void
 */
function wp_mem_roles_mark_verified_write( int $site_id, int $user_id, bool $active ): void {
	$state = &wp_mem_roles_lock_state();
	$key   = max( 1, $site_id ) . ':' . max( 0, $user_id );
	if ( $active ) {
		$state['verified'][ $key ] = (int) ( $state['verified'][ $key ] ?? 0 ) + 1;
		return;
	}
	$remaining = (int) ( $state['verified'][ $key ] ?? 0 ) - 1;
	if ( $remaining <= 0 ) {
		unset( $state['verified'][ $key ] );
	} else {
		$state['verified'][ $key ] = $remaining;
	}
}

/**
 * Check whether the current process holds the site owner lock and has verified a write for a user.
 *
 * @param int $site_id Site ID.
 * @param int $user_id User ID.
 * @return bool
 */
function wp_mem_roles_has_verified_write( int $site_id, int $user_id ): bool {
	$state  = &wp_mem_roles_lock_state();
	$option = wp_mem_roles_owner_lock_option_name( $site_id );
	$key    = max( 1, $site_id ) . ':' . max( 0, $user_id );
	return ! empty( $state['held'][ $option ] ) && ! empty( $state['verified'][ $key ] );
}

/**
 * Build a lock-contention error object (WP_Error under WordPress, structured array in isolated CLI).
 *
 * @return WP_Error|array<string, mixed>
 */
function wp_mem_roles_lock_busy_error() {
	$message = wp_mem_roles_text( 'Another workspace owner role change is in progress. Try again in a moment.' );
	if ( class_exists( 'WP_Error' ) ) {
		return new WP_Error( 'wp_mem_role_change_busy', $message, array( 'status' => 409 ) );
	}
	return array(
		'allowed' => false,
		'code'    => 'wp_mem_role_change_busy',
		'message' => $message,
		'status'  => 409,
	);
}

/**
 * Release any owner locks still held by this PHP process during unexpected shutdown.
 *
 * @return void
 */
function wp_mem_roles_release_all_held_locks(): void {
	$state = &wp_mem_roles_lock_state();
	foreach ( array_keys( $state['held'] ) as $option_name ) {
		$entry = $state['held'][ $option_name ];
		$state['held'][ $option_name ]['depth'] = 1;
		wp_mem_roles_release_owner_lock(
			array(
				'option' => $option_name,
				'value'  => $entry['value'],
				'db'     => $entry['db'] ?? null,
			)
		);
	}
	$state['profile_locks'] = array();
	$state['verified']      = array();
}

/**
 * Acquire the per-site atomic database lease lock for owner-role changes.
 *
 * Uses an atomic UNIQUE(option_name) INSERT IGNORE row in wp_options with
 * bounded wait, compare-and-swap takeover of expired leases, and reentrant
 * reference counting within the same PHP request.
 *
 * @param int|null             $blog_id Optional site ID.
 * @param object|null          $db      Optional wpdb-compatible database adapter (used in unit tests).
 * @param array<string, mixed> $options Optional overrides: ttl, wait_ms, retry_delay_us, now, sleep, token.
 * @return array<string, mixed>|WP_Error Lock handle on success, or busy error on timeout.
 */
function wp_mem_roles_acquire_owner_lock( ?int $blog_id = null, $db = null, array $options = array() ) {
	if ( null === $db && function_exists( 'wp_installing' ) && wp_installing() ) {
		return array(
			'option' => wp_mem_roles_owner_lock_option_name( $blog_id ),
			'value'  => '',
			'noop'   => true,
		);
	}

	if ( null === $db ) {
		global $wpdb;
		$db = isset( $wpdb ) ? $wpdb : null;
	}

	if ( ! is_object( $db ) || empty( $db->options ) || ! method_exists( $db, 'prepare' ) || ! method_exists( $db, 'query' ) || ! method_exists( $db, 'get_var' ) ) {
		return wp_mem_roles_lock_busy_error();
	}

	$option_name = wp_mem_roles_owner_lock_option_name( $blog_id );
	$state       = &wp_mem_roles_lock_state();

	if ( isset( $state['held'][ $option_name ] ) ) {
		$state['held'][ $option_name ]['depth'] = (int) $state['held'][ $option_name ]['depth'] + 1;
		return array(
			'option'    => $option_name,
			'value'     => $state['held'][ $option_name ]['value'],
			'reentrant' => true,
			'db'        => $db,
		);
	}

	$ttl = isset( $options['ttl'] ) ? (int) $options['ttl'] : 15;
	if ( function_exists( 'apply_filters' ) ) {
		$ttl = (int) apply_filters( 'wp_mem_roles_owner_lock_ttl', $ttl, $blog_id );
	}
	$ttl = max( 1, min( 60, $ttl ) );

	$wait_ms = isset( $options['wait_ms'] ) ? (int) $options['wait_ms'] : 4000;
	if ( function_exists( 'apply_filters' ) ) {
		$wait_ms = (int) apply_filters( 'wp_mem_roles_owner_lock_wait_ms', $wait_ms, $blog_id );
	}
	$wait_ms = max( 0, min( 15000, $wait_ms ) );

	$retry_delay_us = isset( $options['retry_delay_us'] ) ? (int) $options['retry_delay_us'] : 20000;
	if ( function_exists( 'apply_filters' ) ) {
		$retry_delay_us = (int) apply_filters( 'wp_mem_roles_owner_lock_retry_delay_us', $retry_delay_us, $blog_id );
	}
	$retry_delay_us = max( 0, min( 250000, $retry_delay_us ) );

	$now_fn   = isset( $options['now'] ) && is_callable( $options['now'] ) ? $options['now'] : static fn (): int => time();
	$sleep_fn = isset( $options['sleep'] ) && is_callable( $options['sleep'] )
		? $options['sleep']
		: static function ( int $delay_us ): void {
			if ( $delay_us > 0 ) {
				usleep( $delay_us );
			}
		};

	if ( isset( $options['token'] ) && is_string( $options['token'] ) && preg_match( '/^[A-Za-z0-9_-]{8,128}$/', $options['token'] ) ) {
		$token = $options['token'];
	} elseif ( function_exists( 'wp_generate_password' ) ) {
		$token = wp_generate_password( 24, false, false );
	} else {
		$token = bin2hex( random_bytes( 12 ) );
	}

	$max_attempts = isset( $options['max_attempts'] ) ? max( 1, (int) $options['max_attempts'] ) : null;
	$deadline     = microtime( true ) + ( $wait_ms / 1000.0 );
	$attempt      = 0;

	// Bind local $wpdb reference so prepared SQL uses standard $wpdb->options table interpolation.
	$wpdb = $db;

	while ( true ) {
		++$attempt;
		$now        = (int) $now_fn();
		$lock_value = ( $now + $ttl ) . ':' . $token;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic UNIQUE(option_name) lock; WordPress core has no cross-request mutex primitive for role changes.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
				$option_name,
				$lock_value,
				'off'
			)
		);

		$acquired = ( 1 === (int) $inserted );

		if ( ! $acquired && false !== $inserted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live lock lease directly from database to detect stale leases.
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
					$option_name
				)
			);

			if ( is_string( $existing ) && '' !== $existing ) {
				$parsed = wp_mem_roles_parse_owner_lock_lease( $existing );
				if ( null === $parsed || $parsed['expires'] < $now ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap takeover of an expired owner-role lock lease.
					$taken    = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
							$lock_value,
							$option_name,
							$existing
						)
					);
					$acquired = ( 1 === (int) $taken );
				}
			}
		}

		if ( $acquired ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option_name, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
			$state['held'][ $option_name ] = array(
				'value' => $lock_value,
				'depth' => 1,
				'db'    => $db,
			);
			if ( ! $state['shutdown_registered'] && function_exists( 'register_shutdown_function' ) ) {
				$state['shutdown_registered'] = true;
				register_shutdown_function( 'wp_mem_roles_release_all_held_locks' );
			}
			return array(
				'option'    => $option_name,
				'value'     => $lock_value,
				'reentrant' => false,
				'db'        => $db,
			);
		}

		if ( null !== $max_attempts ) {
			if ( $attempt >= $max_attempts ) {
				break;
			}
		} elseif ( microtime( true ) >= $deadline ) {
			break;
		}

		$jitter = $retry_delay_us > 0 ? random_int( 0, max( 1, (int) floor( $retry_delay_us / 2 ) ) ) : 0;
		$sleep_fn( $retry_delay_us + $jitter );
	}

	return wp_mem_roles_lock_busy_error();
}

/**
 * Release a previously acquired owner-role lock handle using token-checked DELETE.
 *
 * @param mixed $handle Lock handle returned by wp_mem_roles_acquire_owner_lock().
 * @return bool
 */
function wp_mem_roles_release_owner_lock( $handle ): bool {
	if ( ! is_array( $handle ) || empty( $handle['option'] ) ) {
		return false;
	}
	if ( ! empty( $handle['noop'] ) ) {
		return true;
	}

	$option_name = (string) $handle['option'];
	$state       = &wp_mem_roles_lock_state();
	if ( ! isset( $state['held'][ $option_name ] ) ) {
		return false;
	}

	$depth = (int) $state['held'][ $option_name ]['depth'] - 1;
	if ( $depth > 0 ) {
		$state['held'][ $option_name ]['depth'] = $depth;
		return true;
	}

	$lock_value = (string) $state['held'][ $option_name ]['value'];
	$db         = $handle['db'] ?? $state['held'][ $option_name ]['db'] ?? null;
	unset( $state['held'][ $option_name ] );

	if ( null === $db ) {
		global $wpdb;
		$db = isset( $wpdb ) ? $wpdb : null;
	}

	if ( ! is_object( $db ) || empty( $db->options ) || ! method_exists( $db, 'prepare' ) || ! method_exists( $db, 'query' ) ) {
		return false;
	}

	$wpdb    = $db;
	$deleted = false;
	for ( $try = 0; $try < 5; $try++ ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-checked release ensures a request never deletes another holder's lock lease.
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$option_name,
				$lock_value
			)
		);
		if ( false !== $result ) {
			$deleted = true;
			break;
		}
		usleep( 10000 );
	}

	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $option_name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	return $deleted;
}

/**
 * Execute a callback while holding the per-site owner-role lock.
 *
 * @param int|null             $blog_id  Optional site ID.
 * @param callable             $callback Critical section callback.
 * @param object|null          $db       Optional wpdb-compatible database adapter.
 * @param array<string, mixed> $options  Optional lock acquisition options.
 * @return mixed Callback result or lock-busy error.
 */
function wp_mem_roles_with_owner_lock( ?int $blog_id, callable $callback, $db = null, array $options = array() ) {
	$handle = wp_mem_roles_acquire_owner_lock( $blog_id, $db, $options );
	if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $handle ) ) || ( is_array( $handle ) && isset( $handle['allowed'] ) && false === $handle['allowed'] ) ) {
		return $handle;
	}

	try {
		return $callback();
	} finally {
		wp_mem_roles_release_owner_lock( $handle );
	}
}

/**
 * Load a fresh WP_User directly from the database, bypassing in-process user and meta caches.
 *
 * @param int      $user_id User ID.
 * @param int|null $blog_id Optional site ID.
 * @return WP_User|null
 */
function wp_mem_roles_refresh_user( int $user_id, ?int $blog_id = null ): ?WP_User {
	if ( $user_id <= 0 || ! class_exists( 'WP_User' ) ) {
		return null;
	}
	if ( function_exists( 'clean_user_cache' ) ) {
		clean_user_cache( $user_id );
	}
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $user_id, 'user_meta' );
	}
	$user = new WP_User( $user_id, '', null !== $blog_id ? $blog_id : '' );
	return $user->exists() ? $user : null;
}

/**
 * Return user IDs of all effective workspace owners who are members of the current site.
 *
 * Queries candidates by WordPress's manage_options capability and verifies live
 * effective owner capabilities (manage_options + promote_users) on each member.
 * When $fresh is true, bypasses WP_User_Query and user_meta caches so concurrent
 * requests see committed role updates immediately after acquiring the owner lock.
 *
 * @param int|null $blog_id Optional site ID.
 * @param bool     $fresh   Whether to bypass cached user query and user meta state.
 * @return int[]
 */
function wp_mem_roles_site_owner_ids( ?int $blog_id = null, bool $fresh = false ): array {
	if ( ! function_exists( 'get_users' ) ) {
		return array();
	}
	$blog_id    = null !== $blog_id ? $blog_id : (int) get_current_blog_id();
	$query_args = array(
		'blog_id'    => $blog_id,
		'capability' => 'manage_options',
		'orderby'    => 'ID',
		'order'      => 'ASC',
	);
	if ( $fresh ) {
		$query_args['cache_results'] = false;
		$query_args['fields']        = 'ID';
	}
	$candidates = get_users( $query_args );

	$owner_ids = array();
	foreach ( $candidates as $candidate ) {
		if ( $fresh ) {
			$candidate_id = (int) $candidate;
			$user         = wp_mem_roles_refresh_user( $candidate_id, $blog_id );
		} else {
			$user         = $candidate instanceof WP_User ? $candidate : null;
			$candidate_id = $user instanceof WP_User ? (int) $user->ID : 0;
		}
		if ( ! ( $user instanceof WP_User ) || $candidate_id <= 0 ) {
			continue;
		}
		if ( ! wp_mem_roles_is_site_member( $candidate_id, $blog_id ) ) {
			continue;
		}
		if ( wp_mem_roles_is_effective_owner( $user ) ) {
			$owner_ids[] = $candidate_id;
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

	// Fast-path pre-lock rejection for unauthenticated, unauthorized, or wrong-site callers.
	if ( $actor_id <= 0 ) {
		return new WP_Error( 'wp_mem_unauthenticated', wp_mem_roles_text( 'Sign in to manage workspace roles.' ), array( 'status' => 401 ) );
	}
	if ( ! current_user_can( 'promote_users' ) ) {
		return new WP_Error( 'wp_mem_forbidden', wp_mem_roles_text( 'You do not have permission to change member roles.' ), array( 'status' => 403 ) );
	}
	if ( null !== $requested_site_id && $requested_site_id !== $site_id ) {
		return new WP_Error( 'wp_mem_wrong_site', wp_mem_roles_text( 'Role changes are scoped to the current site.' ), array( 'status' => 403 ) );
	}

	return wp_mem_roles_with_owner_lock(
		$site_id,
		static function () use ( $actor_id, $target_user_id, $new_role, $requested_site_id, $site_id ) {
			$actor  = wp_mem_roles_refresh_user( $actor_id, $site_id );
			$target = wp_mem_roles_refresh_user( $target_user_id, $site_id );

			$actor_can_promote        = $actor instanceof WP_User && user_can( $actor, 'promote_users' );
			$actor_can_promote_target = $actor_can_promote && $target instanceof WP_User && user_can( $actor, 'promote_user', $target_user_id );

			$all_roles      = wp_mem_roles_all_role_definitions();
			$editable_slugs = $actor_can_promote ? wp_mem_roles_editable_role_slugs() : array();
			$owner_ids      = wp_mem_roles_site_owner_ids( $site_id, true );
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
						'canPromoteUsers'  => $actor_can_promote,
						'canPromoteTarget' => $actor_can_promote_target,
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
				wp_mem_roles_mark_verified_write( $site_id, $target_user_id, true );
				try {
					$target->set_role( $role_slug );
				} finally {
					wp_mem_roles_mark_verified_write( $site_id, $target_user_id, false );
				}
				if ( function_exists( 'clean_user_cache' ) ) {
					clean_user_cache( $target_user_id );
				}
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $target_user_id, 'user_meta' );
				}
			}

			$refreshed   = wp_mem_roles_refresh_user( $target_user_id, $site_id ) ?? new WP_User( $target_user_id );
			$after_ids   = wp_mem_roles_site_owner_ids( $site_id, true );
			$can_inspect = $actor instanceof WP_User && user_can( $actor, 'list_users' );

			return array(
				'siteId'              => $site_id,
				'changed'             => $changed,
				'previousRoles'       => $previous_roles,
				'member'              => wp_mem_roles_format_member( $refreshed, $after_ids, $can_inspect ),
				'ownerCount'          => count( $after_ids ),
				'pageGrantsPreserved' => true,
			);
		}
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
 * WordPress core hook: acquire the site owner lock before wp-admin user profile updates
 * that can change site roles (or target an effective owner) so overlapping profile
 * submissions serialize cleanly and surface lock contention as a validation error.
 *
 * @param int $user_id Target user ID being edited.
 * @return void
 */
function wp_mem_roles_profile_lock_begin( int $user_id ): void {
	if ( $user_id <= 0 ) {
		return;
	}
	$site_id      = (int) get_current_blog_id();
	$can_change   = function_exists( 'current_user_can' ) && current_user_can( 'promote_users' ) && current_user_can( 'promote_user', $user_id );
	$target       = wp_mem_roles_refresh_user( $user_id, $site_id );
	$target_owner = $target instanceof WP_User && wp_mem_roles_is_site_member( $user_id, $site_id ) && wp_mem_roles_is_effective_owner( $target );
	if ( ! $can_change && ! $target_owner ) {
		return;
	}

	$state  = &wp_mem_roles_lock_state();
	$handle = wp_mem_roles_acquire_owner_lock( $site_id );
	if ( is_wp_error( $handle ) ) {
		$state['profile_locks'][ $user_id ] = array(
			'handle' => null,
			'busy'   => $handle,
		);
		return;
	}

	$state['profile_locks'][ $user_id ] = array(
		'handle' => $handle,
		'busy'   => null,
	);
}

/**
 * Release any owner lock acquired for a wp-admin profile update.
 *
 * @param int $user_id Target user ID.
 * @return void
 */
function wp_mem_roles_profile_lock_end( int $user_id ): void {
	if ( $user_id <= 0 ) {
		return;
	}
	$state = &wp_mem_roles_lock_state();
	if ( ! isset( $state['profile_locks'][ $user_id ] ) ) {
		return;
	}
	$entry = $state['profile_locks'][ $user_id ];
	unset( $state['profile_locks'][ $user_id ] );
	if ( is_array( $entry['handle'] ?? null ) ) {
		wp_mem_roles_release_owner_lock( $entry['handle'] );
	}
}

/**
 * WordPress core hook: prevent demoting the last workspace owner via wp-admin user profile forms.
 *
 * Reads fresh owner state from the database so concurrent profile saves cannot both pass validation.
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
	$site_id   = (int) get_current_blog_id();
	$existing  = wp_mem_roles_refresh_user( $target_id, $site_id );
	$next_role = (string) $user->role;

	// WordPress user-edit.php submits the current role even when only email, password, or
	// display name changed; WP_User::set_role() is a no-op when the single role is unchanged.
	// Keep any acquired profile lock until profile_update (or error release) so a concurrent
	// role change cannot interleave before wp_update_user() finishes.
	if ( $existing instanceof WP_User && 1 === count( (array) $existing->roles ) && current( $existing->roles ) === $next_role ) {
		return;
	}

	$state = &wp_mem_roles_lock_state();
	$busy  = $state['profile_locks'][ $target_id ]['busy'] ?? null;
	if ( $busy instanceof WP_Error ) {
		$errors->add( $busy->get_error_code(), $busy->get_error_message() );
		return;
	}

	if ( ! ( $existing instanceof WP_User ) || ! wp_mem_roles_is_site_member( $target_id, $site_id ) || ! wp_mem_roles_is_effective_owner( $existing ) ) {
		return;
	}

	$all_roles  = wp_mem_roles_all_role_definitions();
	$next_roles = '' !== $next_role ? array( $next_role ) : array();
	$next_caps  = wp_mem_roles_resolve_effective_caps(
		$next_roles,
		$all_roles,
		is_array( $existing->caps ) ? $existing->caps : array(),
		wp_mem_roles_is_network_super_admin( $target_id )
	);

	if ( wp_mem_roles_summarize_capabilities( $next_caps )['isOwner'] ) {
		return;
	}

	$other_owners = array_diff( wp_mem_roles_site_owner_ids( $site_id, true ), array( $target_id ) );
	if ( empty( $other_owners ) ) {
		$errors->add(
			'wp_mem_last_owner',
			wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' )
		);
	}
}

/**
 * Release any profile lock immediately if profile validation failed and edit_user() will not save.
 *
 * @param WP_Error $errors Validation error bag.
 * @param bool     $update Whether updating an existing user.
 * @param stdClass $user   Incoming user data.
 * @return void
 */
function wp_mem_roles_profile_lock_release_on_errors( $errors, bool $update, $user ): void {
	if ( ! $update || empty( $user->ID ) ) {
		return;
	}
	if ( $errors instanceof WP_Error && $errors->has_errors() ) {
		wp_mem_roles_profile_lock_end( (int) $user->ID );
	}
}

/**
 * WordPress core hook: serialize and guard core /wp/v2/users role updates and deletions
 * under the per-site owner lock so concurrent core REST requests cannot leave zero owners.
 *
 * Runs on rest_dispatch_request (after core permission_callback) and wraps the matched
 * handler callback inside the lock so check + write execute atomically across processes.
 *
 * @param mixed           $dispatch_result Current dispatch result (null to continue).
 * @param WP_REST_Request $request         REST request.
 * @param string          $route           Matched REST route pattern.
 * @param array           $handler         Matched route handler.
 * @return mixed
 */
function wp_mem_roles_protect_last_owner_rest_dispatch( $dispatch_result, $request, string $route, array $handler ) {
	if ( null !== $dispatch_result || ! ( $request instanceof WP_REST_Request ) ) {
		return $dispatch_result;
	}

	$method        = strtoupper( (string) $request->get_method() );
	$is_role_write = in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) && $request->has_param( 'roles' );
	$is_delete     = 'DELETE' === $method;
	if ( ! $is_role_write && ! $is_delete ) {
		return $dispatch_result;
	}

	$request_route = (string) $request->get_route();
	$pattern       = '#^/wp/v2/users/(?:(?P<id>\d+)|me)$#D';
	if ( ! preg_match( $pattern, $request_route, $matches ) ) {
		return $dispatch_result;
	}

	if ( empty( $handler['callback'] ) || ! is_callable( $handler['callback'] ) ) {
		return $dispatch_result;
	}

	$actor_id  = (int) get_current_user_id();
	$target_id = isset( $matches['id'] ) && '' !== $matches['id'] ? (int) $matches['id'] : $actor_id;
	if ( $target_id <= 0 ) {
		return $dispatch_result;
	}

	$site_id = (int) get_current_blog_id();

	return wp_mem_roles_with_owner_lock(
		$site_id,
		static function () use ( $actor_id, $target_id, $site_id, $is_delete, $request, $handler ) {
			$actor  = wp_mem_roles_refresh_user( $actor_id, $site_id );
			$target = wp_mem_roles_refresh_user( $target_id, $site_id );

			if ( $actor_id > 0 ) {
				if ( $is_delete ) {
					if ( ! ( $actor instanceof WP_User ) || ! user_can( $actor, 'delete_user', $target_id ) ) {
						return new WP_Error(
							'rest_user_cannot_delete',
							wp_mem_roles_text( 'Sorry, you are not allowed to delete this user.' ),
							array( 'status' => 403 )
						);
					}
				} elseif ( ! ( $actor instanceof WP_User ) || ! user_can( $actor, 'promote_users' ) || ( $target instanceof WP_User && ! user_can( $actor, 'promote_user', $target_id ) ) ) {
					return new WP_Error(
						'rest_user_cannot_edit_roles',
						wp_mem_roles_text( 'You do not have permission to change member roles.' ),
						array( 'status' => 403 )
					);
				}
			}

			$was_owner     = $target instanceof WP_User && wp_mem_roles_is_site_member( $target_id, $site_id ) && wp_mem_roles_is_effective_owner( $target );
			$previous_caps = $target instanceof WP_User && is_array( $target->caps ) ? $target->caps : null;

			if ( $was_owner ) {
				if ( $is_delete ) {
					$other_owners = array_diff( wp_mem_roles_site_owner_ids( $site_id, true ), array( $target_id ) );
					if ( empty( $other_owners ) ) {
						return new WP_Error(
							'wp_mem_last_owner',
							wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' ),
							array( 'status' => 403 )
						);
					}
				} else {
					$incoming   = $request->get_param( 'roles' );
					$next_roles = is_array( $incoming ) ? array_values( array_filter( $incoming, 'is_string' ) ) : array();
					$all_roles  = wp_mem_roles_all_role_definitions();
					$next_caps  = wp_mem_roles_resolve_effective_caps(
						$next_roles,
						$all_roles,
						is_array( $target->caps ) ? $target->caps : array(),
						wp_mem_roles_is_network_super_admin( $target_id )
					);

					if ( ! wp_mem_roles_summarize_capabilities( $next_caps )['isOwner'] ) {
						$other_owners = array_diff( wp_mem_roles_site_owner_ids( $site_id, true ), array( $target_id ) );
						if ( empty( $other_owners ) ) {
							return new WP_Error(
								'wp_mem_last_owner',
								wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' ),
								array( 'status' => 409 )
							);
						}
					}
				}
			}

			wp_mem_roles_mark_verified_write( $site_id, $target_id, true );
			try {
				$result = call_user_func( $handler['callback'], $request );
			} finally {
				wp_mem_roles_mark_verified_write( $site_id, $target_id, false );
			}

			if ( $was_owner && ! $is_delete && ! is_wp_error( $result ) && is_array( $previous_caps ) ) {
				$after_owners = wp_mem_roles_site_owner_ids( $site_id, true );
				if ( empty( $after_owners ) ) {
					global $wpdb;
					$cap_key = isset( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' )
						? $wpdb->get_blog_prefix( $site_id ) . 'capabilities'
						: '';
					if ( '' !== $cap_key ) {
						wp_mem_roles_mark_verified_write( $site_id, $target_id, true );
						try {
							update_user_meta( $target_id, $cap_key, wp_slash( $previous_caps ) );
							if ( function_exists( 'clean_user_cache' ) ) {
								clean_user_cache( $target_id );
							}
							if ( function_exists( 'wp_cache_delete' ) ) {
								wp_cache_delete( $target_id, 'user_meta' );
							}
						} finally {
							wp_mem_roles_mark_verified_write( $site_id, $target_id, false );
						}
					}
					return new WP_Error(
						'wp_mem_last_owner',
						wp_mem_roles_text( 'This site must keep at least one workspace owner. Promote another member to an owner role first.' ),
						array( 'status' => 409 )
					);
				}
			}

			return $result;
		}
	);
}

/**
 * Low-level WordPress user_meta write barrier: serialize and enforce last-owner protection
 * for direct set_role(), wp_update_user(), bulk role changes, or update_user_meta() calls
 * that modify the current site's capabilities metadata.
 *
 * @param null|bool $check      Existing short-circuit decision.
 * @param int       $object_id  Target user ID.
 * @param string    $meta_key   User meta key.
 * @param mixed     $meta_value Proposed unslashed meta value.
 * @param mixed     $prev_value Previous value constraint.
 * @return null|bool
 */
function wp_mem_roles_protect_last_owner_cap_meta_update( $check, int $object_id, string $meta_key, $meta_value, $prev_value ) {
	if ( null !== $check || $object_id <= 0 ) {
		return $check;
	}
	if ( function_exists( 'wp_installing' ) && wp_installing() ) {
		return $check;
	}

	global $wpdb;
	$site_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	$cap_key = isset( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' )
		? $wpdb->get_blog_prefix( $site_id ) . 'capabilities'
		: '';
	if ( '' === $cap_key || $meta_key !== $cap_key ) {
		return $check;
	}

	if ( wp_mem_roles_has_verified_write( $site_id, $object_id ) ) {
		return $check;
	}

	$all_roles     = wp_mem_roles_all_role_definitions();
	$will_be_owner = wp_mem_roles_caps_map_is_owner( $meta_value, $all_roles, wp_mem_roles_is_network_super_admin( $object_id ) );

	$state  = &wp_mem_roles_lock_state();
	$locked = wp_mem_roles_with_owner_lock(
		$site_id,
		static function () use ( $object_id, $site_id, $meta_key, $meta_value, $prev_value, $will_be_owner, &$state ) {
			if ( ! $will_be_owner ) {
				$target = wp_mem_roles_refresh_user( $object_id, $site_id );
				if ( $target instanceof WP_User && wp_mem_roles_is_site_member( $object_id, $site_id ) && wp_mem_roles_is_effective_owner( $target ) ) {
					$other_owners = array_diff( wp_mem_roles_site_owner_ids( $site_id, true ), array( $object_id ) );
					if ( empty( $other_owners ) ) {
						$state['blocked_meta'][ $object_id ] = true;
						if ( function_exists( 'clean_user_cache' ) ) {
							clean_user_cache( $object_id );
						}
						if ( function_exists( 'wp_cache_delete' ) ) {
							wp_cache_delete( $object_id, 'user_meta' );
						}
						return false;
					}
				}
			}

			wp_mem_roles_mark_verified_write( $site_id, $object_id, true );
			try {
				$slashed_value = function_exists( 'wp_slash' ) ? wp_slash( $meta_value ) : $meta_value;
				$slashed_prev  = '' !== $prev_value && null !== $prev_value && function_exists( 'wp_slash' )
					? wp_slash( $prev_value )
					: $prev_value;
				$updated       = update_user_meta( $object_id, $meta_key, $slashed_value, $slashed_prev );
			} finally {
				wp_mem_roles_mark_verified_write( $site_id, $object_id, false );
			}

			return (bool) $updated;
		}
	);

	if ( is_wp_error( $locked ) ) {
		$state['blocked_meta'][ $object_id ] = true;
		if ( function_exists( 'clean_user_cache' ) ) {
			clean_user_cache( $object_id );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $object_id, 'user_meta' );
		}
		return false;
	}

	return (bool) $locked;
}

/**
 * Low-level WordPress user_meta delete barrier: prevent deleting the last workspace owner's
 * site capabilities metadata under concurrent requests.
 *
 * @param null|bool $check      Existing short-circuit decision.
 * @param int       $object_id  Target user ID.
 * @param string    $meta_key   User meta key.
 * @param mixed     $meta_value Optional value filter.
 * @param bool      $delete_all Whether deleting across all users.
 * @return null|bool
 */
function wp_mem_roles_protect_last_owner_cap_meta_delete( $check, int $object_id, string $meta_key, $meta_value, bool $delete_all ) {
	if ( null !== $check ) {
		return $check;
	}
	if ( function_exists( 'wp_installing' ) && wp_installing() ) {
		return $check;
	}

	global $wpdb;
	$site_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	$cap_key = isset( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' )
		? $wpdb->get_blog_prefix( $site_id ) . 'capabilities'
		: '';
	if ( '' === $cap_key || $meta_key !== $cap_key ) {
		return $check;
	}

	if ( ! $delete_all && $object_id > 0 && wp_mem_roles_has_verified_write( $site_id, $object_id ) ) {
		return $check;
	}

	$locked = wp_mem_roles_with_owner_lock(
		$site_id,
		static function () use ( $object_id, $site_id, $meta_key, $meta_value, $delete_all ) {
			if ( $delete_all ) {
				if ( ! empty( wp_mem_roles_site_owner_ids( $site_id, true ) ) ) {
					return false;
				}
			} elseif ( $object_id > 0 ) {
				$target = wp_mem_roles_refresh_user( $object_id, $site_id );
				if ( $target instanceof WP_User && wp_mem_roles_is_site_member( $object_id, $site_id ) && wp_mem_roles_is_effective_owner( $target ) ) {
					$other_owners = array_diff( wp_mem_roles_site_owner_ids( $site_id, true ), array( $object_id ) );
					if ( empty( $other_owners ) ) {
						return false;
					}
				}
			}

			wp_mem_roles_mark_verified_write( $site_id, $object_id, true );
			try {
				$deleted = delete_metadata( 'user', $object_id, $meta_key, $meta_value, $delete_all );
			} finally {
				wp_mem_roles_mark_verified_write( $site_id, $object_id, false );
			}

			return (bool) $deleted;
		}
	);

	return is_wp_error( $locked ) ? false : (bool) $locked;
}

/**
 * Re-sync user_level and user caches when a direct WP_User::set_role() call was blocked
 * by the low-level last-owner write barrier.
 *
 * @param int $user_id Target user ID.
 * @return void
 */
function wp_mem_roles_restore_blocked_role_sync( int $user_id ): void {
	if ( $user_id <= 0 ) {
		return;
	}
	$state = &wp_mem_roles_lock_state();
	if ( empty( $state['blocked_meta'][ $user_id ] ) ) {
		return;
	}
	unset( $state['blocked_meta'][ $user_id ] );
	$preserved = wp_mem_roles_refresh_user( $user_id );
	if ( $preserved instanceof WP_User ) {
		$preserved->update_user_level_from_caps();
	}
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
	add_action( 'edit_user_profile_update', 'wp_mem_roles_profile_lock_begin', 1, 1 );
	add_action( 'personal_options_update', 'wp_mem_roles_profile_lock_begin', 1, 1 );
	add_action( 'user_profile_update_errors', 'wp_mem_roles_protect_last_owner_profile', 10, 3 );
	add_action( 'user_profile_update_errors', 'wp_mem_roles_profile_lock_release_on_errors', PHP_INT_MAX, 3 );
	add_action( 'profile_update', 'wp_mem_roles_profile_lock_end', 10, 1 );
	add_action( 'set_user_role', 'wp_mem_roles_restore_blocked_role_sync', 1, 1 );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'map_meta_cap', 'wp_mem_roles_protect_last_owner_cap', 10, 4 );
	add_filter( 'rest_dispatch_request', 'wp_mem_roles_protect_last_owner_rest_dispatch', 10, 4 );
	add_filter( 'update_user_metadata', 'wp_mem_roles_protect_last_owner_cap_meta_update', 10, 5 );
	add_filter( 'delete_user_metadata', 'wp_mem_roles_protect_last_owner_cap_meta_delete', 10, 5 );
}
