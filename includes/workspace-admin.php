<?php
/**
 * Workspace administration: site defaults and safe member management (#352).
 *
 * Builds on WordPress core Settings, Users, capabilities and the existing
 * wp-mem default dashboard setting. Role transitions belong to #356,
 * content ownership transfer belongs to #359, and individual account
 * preferences belong to #347.
 *
 * Loads safely in isolation under CLI unit tests without WordPress bootstrapped.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_MEM_DEFAULT_MODE_OPTION' ) ) {
	define( 'WP_MEM_DEFAULT_MODE_OPTION', 'wp_mem_default_admin_mode' );
}

/**
 * Evaluate each workspace administration capability independently.
 *
 * Pure helper exercised by unit tests and runtime capability checks.
 *
 * @param array $caps         Map of WordPress capability name => bool.
 * @param bool  $is_multisite Whether the installation is multisite.
 * @return array{manageSettings:bool,listUsers:bool,createUsers:bool,removeUsers:bool,editUsers:bool,canAccess:bool}
 */
function wp_mem_admin_evaluate_permissions( array $caps, bool $is_multisite = false ): array {
	$manage = ! empty( $caps['manage_options'] );
	$list   = ! empty( $caps['list_users'] );
	$create = ! empty( $caps['create_users'] );
	$remove = $is_multisite ? ! empty( $caps['remove_users'] ) : ! empty( $caps['delete_users'] );
	$edit   = ! empty( $caps['edit_users'] );

	return array(
		'manageSettings' => $manage,
		'listUsers'      => $list,
		'createUsers'    => $create,
		'removeUsers'    => $remove,
		'editUsers'      => $edit,
		'canAccess'      => $manage || $list || $create || $remove,
	);
}

/**
 * Normalize member search, role filter and pagination parameters.
 *
 * @param array $params Raw query parameters.
 * @return array{search:string,role:string,page:int,perPage:int,offset:int}
 */
function wp_mem_admin_normalize_member_query( array $params ): array {
	$search = '';
	if ( isset( $params['search'] ) && is_string( $params['search'] ) ) {
		$search = trim( $params['search'] );
		if ( strlen( $search ) > 100 ) {
			$search = substr( $search, 0, 100 );
		}
	}

	$role = '';
	if ( isset( $params['role'] ) && is_string( $params['role'] ) ) {
		$candidate = strtolower( trim( $params['role'] ) );
		if ( preg_match( '/^[a-z0-9_-]{1,64}$/D', $candidate ) ) {
			$role = $candidate;
		}
	}

	$page = isset( $params['page'] ) && is_numeric( $params['page'] ) ? (int) $params['page'] : 1;
	if ( $page < 1 ) {
		$page = 1;
	}

	$per_page = isset( $params['perPage'] ) && is_numeric( $params['perPage'] ) ? (int) $params['perPage'] : 20;
	if ( $per_page < 1 ) {
		$per_page = 1;
	} elseif ( $per_page > 50 ) {
		$per_page = 50;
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
 * Build a consistent paginated collection response.
 *
 * @param array $items    Page items.
 * @param int   $total    Total matching rows.
 * @param int   $page     Current 1-based page number.
 * @param int   $per_page Page size (1..50).
 * @return array{items:array,total:int,totalPages:int,page:int,perPage:int}
 */
function wp_mem_admin_paginate_result( array $items, int $total, int $page, int $per_page ): array {
	$total       = max( 0, $total );
	$per_page    = max( 1, min( 50, $per_page ) );
	$page        = max( 1, $page );
	$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 1;

	return array(
		'items'      => array_values( $items ),
		'total'      => $total,
		'totalPages' => $total_pages,
		'page'       => $page,
		'perPage'    => $per_page,
	);
}

/**
 * Project a raw user record onto the safe workspace member allowlist.
 *
 * Never passes password hashes, activation keys, session tokens, application
 * passwords or arbitrary user metadata into API or ability responses.
 *
 * @param array $raw     Raw user fields.
 * @param array $context {
 *     Formatting context.
 *
 *     @type int    $currentUserId Signed-in actor ID.
 *     @type bool   $canRemove     Whether the actor may remove this member.
 *     @type bool   $canEdit       Whether the actor may open the core user editor.
 *     @type string $editUrl       Core edit-user URL when permitted.
 *     @type array  $roleLabels    Map of role slug => human-readable label.
 * }
 * @return array<string, mixed>
 */
function wp_mem_admin_select_member_fields( array $raw, array $context = array() ): array {
	$id    = isset( $raw['id'] ) ? (int) $raw['id'] : ( isset( $raw['ID'] ) ? (int) $raw['ID'] : 0 );
	$login = '';
	if ( isset( $raw['login'] ) && is_string( $raw['login'] ) ) {
		$login = trim( $raw['login'] );
	} elseif ( isset( $raw['user_login'] ) && is_string( $raw['user_login'] ) ) {
		$login = trim( $raw['user_login'] );
	}

	$display_name = '';
	if ( isset( $raw['displayName'] ) && is_string( $raw['displayName'] ) ) {
		$display_name = trim( $raw['displayName'] );
	} elseif ( isset( $raw['display_name'] ) && is_string( $raw['display_name'] ) ) {
		$display_name = trim( $raw['display_name'] );
	}
	if ( '' === $display_name ) {
		$display_name = $login;
	}

	$email = '';
	if ( isset( $raw['email'] ) && is_string( $raw['email'] ) ) {
		$email = trim( $raw['email'] );
	} elseif ( isset( $raw['user_email'] ) && is_string( $raw['user_email'] ) ) {
		$email = trim( $raw['user_email'] );
	}

	$roles = array();
	if ( isset( $raw['roles'] ) && is_array( $raw['roles'] ) ) {
		foreach ( $raw['roles'] as $role ) {
			if ( is_string( $role ) && '' !== trim( $role ) ) {
				$roles[] = trim( $role );
			}
		}
	}
	$roles = array_values( array_unique( $roles ) );

	$label_map   = isset( $context['roleLabels'] ) && is_array( $context['roleLabels'] ) ? $context['roleLabels'] : array();
	$role_labels = array();
	foreach ( $roles as $slug ) {
		$role_labels[] = isset( $label_map[ $slug ] ) && is_string( $label_map[ $slug ] ) && '' !== $label_map[ $slug ]
			? $label_map[ $slug ]
			: ucfirst( str_replace( '_', ' ', $slug ) );
	}

	$registered = '';
	if ( isset( $raw['registeredAt'] ) && is_string( $raw['registeredAt'] ) ) {
		$registered = trim( $raw['registeredAt'] );
	} elseif ( isset( $raw['user_registered'] ) && is_string( $raw['user_registered'] ) ) {
		$registered = trim( $raw['user_registered'] );
	}

	$current_user_id = isset( $context['currentUserId'] ) ? (int) $context['currentUserId'] : 0;
	$is_current      = $id > 0 && $id === $current_user_id;
	$can_remove      = ! empty( $context['canRemove'] ) && ! $is_current;
	$edit_url        = ! empty( $context['canEdit'] ) && isset( $context['editUrl'] ) && is_string( $context['editUrl'] )
		? $context['editUrl']
		: '';

	return array(
		'id'            => $id,
		'login'         => $login,
		'displayName'   => $display_name,
		'email'         => $email,
		'roles'         => $roles,
		'roleLabels'    => $role_labels,
		'registeredAt'  => $registered,
		'isCurrentUser' => $is_current,
		'canRemove'     => $can_remove,
		'editUrl'       => $edit_url,
	);
}

/**
 * Validate a workspace settings update before writing any option.
 *
 * @param array $input   Caller-supplied setting keys and values.
 * @param array $context {
 *     Validation context.
 *
 *     @type bool     $canManageSettings   Whether the actor has manage_options.
 *     @type bool     $nonceValid          Optional explicit nonce check result.
 *     @type string   $method              Optional HTTP method check (POST/PUT/PATCH).
 *     @type int      $siteId              Current site ID.
 *     @type bool     $isMultisite         Whether the install is multisite.
 *     @type string[] $allowedDefaultRoles Non-administrative editable role slugs.
 * }
 * @return array{ok:bool,status?:int,code?:string,message?:string,siteId?:int,changes?:array<string,mixed>}
 */
function wp_mem_admin_validate_settings_update( array $input, array $context ): array {
	if ( isset( $context['method'] ) && is_string( $context['method'] ) ) {
		$method = strtoupper( $context['method'] );
		if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			return array(
				'ok'      => false,
				'status'  => 405,
				'code'    => 'wp_mem_method_not_allowed',
				'message' => 'This action requires a write request.',
			);
		}
	}

	if ( empty( $context['canManageSettings'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_forbidden',
			'message' => 'You do not have permission to change workspace settings.',
		);
	}

	if ( array_key_exists( 'nonceValid', $context ) && empty( $context['nonceValid'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_invalid_nonce',
			'message' => 'Your session token is invalid or expired. Reload and try again.',
		);
	}

	$site_id = array_key_exists( 'siteId', $context ) ? (int) $context['siteId'] : 1;
	if ( $site_id <= 0 ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_site',
			'message' => 'Invalid site context.',
		);
	}

	$allowed_keys = array(
		'defaultMode',
		'verificationChangeThreshold',
		'siteTitle',
		'siteTagline',
		'defaultRole',
		'membershipOpen',
		'workspaceEmailsEnabled',
		'workspaceReplyEmailsEnabled',
		'commentsNotify',
		'notesNotify',
	);
	$unknown      = array_diff( array_keys( $input ), $allowed_keys );
	if ( ! empty( $unknown ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_unknown_setting',
			'message' => 'Unsupported workspace setting: ' . implode( ', ', $unknown ) . '.',
		);
	}

	if ( empty( $input ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_empty_settings_update',
			'message' => 'Provide at least one workspace setting to update.',
		);
	}

	$changes = array();

	if ( array_key_exists( 'defaultMode', $input ) ) {
		$mode = $input['defaultMode'];
		if ( ! is_string( $mode ) || ! in_array( $mode, array( 'workspace', 'native' ), true ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_default_mode',
				'message' => 'Default opening behavior must be workspace or native.',
			);
		}
		$changes['defaultMode'] = $mode;
	}

	if ( array_key_exists( 'verificationChangeThreshold', $input ) ) {
		$value = $input['verificationChangeThreshold'];
		if ( ! is_int( $value ) || $value < 0 || $value > 100 ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_verification_threshold',
				'message' => 'The verification change threshold must be a whole percentage from 0 to 100.',
			);
		}
		$changes['verificationChangeThreshold'] = $value;
	}

	if ( array_key_exists( 'siteTitle', $input ) ) {
		if ( ! is_string( $input['siteTitle'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_site_title',
				'message' => 'Site title must be a non-empty string.',
			);
		}
		$title = trim( strip_tags( $input['siteTitle'] ) );
		if ( '' === $title || strlen( $title ) > 200 ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_site_title',
				'message' => 'Site title must be between 1 and 200 characters.',
			);
		}
		$changes['siteTitle'] = $title;
	}

	if ( array_key_exists( 'siteTagline', $input ) ) {
		if ( ! is_string( $input['siteTagline'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_site_tagline',
				'message' => 'Tagline must be text.',
			);
		}
		$tagline = trim( strip_tags( $input['siteTagline'] ) );
		if ( strlen( $tagline ) > 300 ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_site_tagline',
				'message' => 'Tagline must be 300 characters or fewer.',
			);
		}
		$changes['siteTagline'] = $tagline;
	}

	if ( array_key_exists( 'defaultRole', $input ) ) {
		$allowed_roles = isset( $context['allowedDefaultRoles'] ) && is_array( $context['allowedDefaultRoles'] )
			? $context['allowedDefaultRoles']
			: array();
		if ( ! is_string( $input['defaultRole'] ) || ! in_array( $input['defaultRole'], $allowed_roles, true ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_default_role',
				'message' => 'Choose a supported non-administrative default role for this site.',
			);
		}
		$changes['defaultRole'] = $input['defaultRole'];
	}

	if ( array_key_exists( 'membershipOpen', $input ) ) {
		if ( ! empty( $context['isMultisite'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_multisite_registration_managed',
				'message' => 'Self-registration is managed at the network level on multisite.',
			);
		}
		if ( ! is_bool( $input['membershipOpen'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_membership_open',
				'message' => 'Open registration must be true or false.',
			);
		}
		$changes['membershipOpen'] = $input['membershipOpen'];
	}

	foreach (
		array(
			'workspaceEmailsEnabled'      => array( 'wp_mem_invalid_workspace_emails', 'Workspace email delivery must be true or false.' ),
			'workspaceReplyEmailsEnabled' => array( 'wp_mem_invalid_workspace_reply_emails', 'Workspace reply emails must be true or false.' ),
			'commentsNotify'              => array( 'wp_mem_invalid_comments_notify', 'Comment email notifications must be true or false.' ),
			'notesNotify'                 => array( 'wp_mem_invalid_notes_notify', 'Note email notifications must be true or false.' ),
		) as $bool_key => $meta
	) {
		if ( array_key_exists( $bool_key, $input ) ) {
			if ( ! is_bool( $input[ $bool_key ] ) ) {
				return array(
					'ok'      => false,
					'status'  => 400,
					'code'    => $meta[0],
					'message' => $meta[1],
				);
			}
			$changes[ $bool_key ] = $input[ $bool_key ];
		}
	}

	return array(
		'ok'      => true,
		'siteId'  => $site_id,
		'changes' => $changes,
	);
}

/**
 * Resolve effective login opening mode with user-override precedence and site isolation.
 *
 * Pure model matching wp_mem_switch_get_mode() and per-site option isolation.
 *
 * @param array $state {
 *     @type int   $siteId        Current site ID.
 *     @type int   $userId        Current user ID.
 *     @type array $siteDefaults  Map of siteId => 'workspace'|'native'.
 *     @type array $userOverrides Map of siteId => [ userId => 'workspace'|'native' ].
 * }
 * @return string 'workspace' or 'native'.
 */
function wp_mem_admin_resolve_opening_mode( array $state ): string {
	$site_id   = isset( $state['siteId'] ) ? (int) $state['siteId'] : 0;
	$user_id   = isset( $state['userId'] ) ? (int) $state['userId'] : 0;
	$overrides = isset( $state['userOverrides'] ) && is_array( $state['userOverrides'] ) ? $state['userOverrides'] : array();
	$defaults  = isset( $state['siteDefaults'] ) && is_array( $state['siteDefaults'] ) ? $state['siteDefaults'] : array();

	if ( $site_id > 0 && $user_id > 0 ) {
		$site_overrides = $overrides[ $site_id ] ?? ( $overrides[ (string) $site_id ] ?? null );
		if ( is_array( $site_overrides ) ) {
			$override = $site_overrides[ $user_id ] ?? ( $site_overrides[ (string) $user_id ] ?? null );
			if ( 'workspace' === $override || 'native' === $override ) {
				return $override;
			}
		}
	}

	if ( $site_id > 0 ) {
		$site_default = $defaults[ $site_id ] ?? ( $defaults[ (string) $site_id ] ?? null );
		if ( 'workspace' === $site_default || 'native' === $site_default ) {
			return $site_default;
		}
	}

	return 'workspace';
}

/**
 * Model saving the site default opening mode for a site without modifying any
 * user's explicit personal opening override (including the saving owner's).
 *
 * Pure helper shared by unit tests to verify parity between Settings → wp-mem
 * and Workspace Administration.
 *
 * @param array  $state       { siteDefaults: array, userOverrides: array }
 * @param int    $site_id     Target site ID.
 * @param int    $actor_id    Saving administrator user ID.
 * @param string $new_default New site default ('workspace' or 'native').
 * @return array{siteDefaults:array,userOverrides:array}
 */
function wp_mem_admin_apply_site_default( array $state, int $site_id, int $actor_id, string $new_default ): array {
	$defaults  = isset( $state['siteDefaults'] ) && is_array( $state['siteDefaults'] ) ? $state['siteDefaults'] : array();
	$overrides = isset( $state['userOverrides'] ) && is_array( $state['userOverrides'] ) ? $state['userOverrides'] : array();

	if ( $site_id > 0 && in_array( $new_default, array( 'workspace', 'native' ), true ) ) {
		$defaults[ $site_id ] = $new_default;
	}

	// Explicitly preserve all user overrides on every site (including $actor_id).
	return array(
		'siteDefaults'  => $defaults,
		'userOverrides' => $overrides,
	);
}

/**
 * Determine which workspace administration panels are available for a permission set.
 *
 * Ensures every role that receives an Administration entry gets at least one
 * informative panel without granting additional capabilities.
 *
 * @param array $perms Output of wp_mem_admin_evaluate_permissions().
 * @return array{showSettings:bool,showMemberDirectory:bool,showAddMember:bool,showRemoveGuidance:bool,showMembersCard:bool,hasPanel:bool}
 */
function wp_mem_admin_visible_panels( array $perms ): array {
	$settings   = ! empty( $perms['manageSettings'] );
	$directory  = ! empty( $perms['listUsers'] );
	$add_member = ! empty( $perms['createUsers'] );
	$remove     = ! empty( $perms['removeUsers'] );
	$guidance   = $remove && ! $directory && ! $add_member;
	$members    = $directory || $add_member || $remove;

	return array(
		'showSettings'        => $settings,
		'showMemberDirectory' => $directory,
		'showAddMember'       => $add_member,
		'showRemoveGuidance'  => $guidance,
		'showMembersCard'     => $members,
		'hasPanel'            => $settings || $members,
	);
}

/**
 * Validate creation of a new workspace member using the site's default role.
 *
 * Caller-supplied role or credential fields are rejected (role transitions
 * belong to #356; WordPress generates and manages account credentials).
 *
 * @param array $input   Caller input.
 * @param array $context {
 *     @type bool     $canCreateUsers      Whether actor has create_users.
 *     @type bool     $nonceValid          Optional explicit nonce check result.
 *     @type string   $defaultRole         Current site default_role.
 *     @type string[] $allowedDefaultRoles Allowed non-admin default roles.
 *     @type string[] $existingLogins      Optional lowercase existing logins for pure checks.
 *     @type string[] $existingEmails      Optional lowercase existing emails for pure checks.
 * }
 * @return array{ok:bool,status?:int,code?:string,message?:string,member?:array<string,mixed>}
 */
function wp_mem_admin_validate_member_creation( array $input, array $context ): array {
	if ( empty( $context['canCreateUsers'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_forbidden',
			'message' => 'You do not have permission to add workspace members.',
		);
	}

	if ( array_key_exists( 'nonceValid', $context ) && empty( $context['nonceValid'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_invalid_nonce',
			'message' => 'Your session token is invalid or expired. Reload and try again.',
		);
	}

	$allowed_keys = array( 'login', 'email', 'displayName', 'sendNotification' );
	$unknown      = array_diff( array_keys( $input ), $allowed_keys );
	if ( ! empty( $unknown ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_unknown_member_field',
			'message' => 'Unsupported member field: ' . implode( ', ', $unknown ) . '.',
		);
	}

	$login = isset( $input['login'] ) && is_string( $input['login'] ) ? trim( $input['login'] ) : '';
	if ( '' === $login || strlen( $login ) > 60 || ! preg_match( '/^[a-zA-Z0-9._@-]+$/D', $login ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_login',
			'message' => 'Enter a valid username using letters, numbers, dots, underscores, hyphens or @.',
		);
	}
	if ( function_exists( 'validate_username' ) && ! validate_username( $login ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_login',
			'message' => 'That username is not allowed by WordPress.',
		);
	}

	$existing_logins = array_map( 'strtolower', (array) ( $context['existingLogins'] ?? array() ) );
	if ( in_array( strtolower( $login ), $existing_logins, true ) ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_login_exists',
			'message' => 'That username is already in use.',
		);
	}

	$email = isset( $input['email'] ) && is_string( $input['email'] ) ? trim( $input['email'] ) : '';
	$valid_email = function_exists( 'is_email' )
		? (bool) is_email( $email )
		: ( false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) );
	if ( '' === $email || strlen( $email ) > 100 || ! $valid_email ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_email',
			'message' => 'Enter a valid email address.',
		);
	}

	$existing_emails = array_map( 'strtolower', (array) ( $context['existingEmails'] ?? array() ) );
	if ( in_array( strtolower( $email ), $existing_emails, true ) ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_email_exists',
			'message' => 'That email address is already registered.',
		);
	}

	$display_name = $login;
	if ( array_key_exists( 'displayName', $input ) ) {
		if ( ! is_string( $input['displayName'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_display_name',
				'message' => 'Display name must be text.',
			);
		}
		$trimmed = trim( strip_tags( $input['displayName'] ) );
		if ( strlen( $trimmed ) > 100 ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_display_name',
				'message' => 'Display name must be 100 characters or fewer.',
			);
		}
		if ( '' !== $trimmed ) {
			$display_name = $trimmed;
		}
	}

	$send_notification = true;
	if ( array_key_exists( 'sendNotification', $input ) ) {
		if ( ! is_bool( $input['sendNotification'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 400,
				'code'    => 'wp_mem_invalid_notification_flag',
				'message' => 'sendNotification must be true or false.',
			);
		}
		$send_notification = $input['sendNotification'];
	}

	$allowed_roles = isset( $context['allowedDefaultRoles'] ) && is_array( $context['allowedDefaultRoles'] )
		? $context['allowedDefaultRoles']
		: array( 'subscriber' );
	$default_role  = isset( $context['defaultRole'] ) && is_string( $context['defaultRole'] ) ? $context['defaultRole'] : 'subscriber';
	$role          = in_array( $default_role, $allowed_roles, true ) ? $default_role : 'subscriber';

	return array(
		'ok'     => true,
		'member' => array(
			'login'            => $login,
			'email'            => $email,
			'displayName'      => $display_name,
			'role'             => $role,
			'sendNotification' => $send_notification,
		),
	);
}

/**
 * Validate safe removal of a workspace member from the current site.
 *
 * Blocks self-removal, cross-site targets, removing the last administrator,
 * and deleting a single-site account that still owns workspace content
 * (ownership transfer belongs to #359).
 *
 * @param array $context {
 *     @type bool $canRemoveUsers       Actor has remove_users (multisite) or delete_users (single site).
 *     @type bool $canRemoveTarget      Actor has remove_user / delete_user for targetId.
 *     @type bool $nonceValid           Optional explicit nonce check result.
 *     @type int  $actorId              Current user ID.
 *     @type int  $targetId             Target user ID.
 *     @type bool $targetExists         Whether the target user exists.
 *     @type bool $sameSite             Whether the target user belongs to the current site.
 *     @type bool $targetIsAdmin        Whether the target user has manage_options on this site.
 *     @type int  $adminCount           Number of administrators on this site.
 *     @type bool $isMultisite          Whether the installation is multisite.
 *     @type int  $authoredContentCount Authored posts/pages/databases/records/media on this site.
 * }
 * @return array{ok:bool,status?:int,code?:string,message?:string}
 */
function wp_mem_admin_validate_member_removal( array $context ): array {
	if ( empty( $context['canRemoveUsers'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_forbidden',
			'message' => 'You do not have permission to remove workspace members.',
		);
	}

	if ( array_key_exists( 'nonceValid', $context ) && empty( $context['nonceValid'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_invalid_nonce',
			'message' => 'Your session token is invalid or expired. Reload and try again.',
		);
	}

	$actor_id  = isset( $context['actorId'] ) ? (int) $context['actorId'] : 0;
	$target_id = isset( $context['targetId'] ) ? (int) $context['targetId'] : 0;
	if ( $target_id <= 0 ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_member_id',
			'message' => 'Choose a valid member ID.',
		);
	}

	if ( $actor_id > 0 && $actor_id === $target_id ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_cannot_remove_self',
			'message' => 'You cannot remove your own account from the workspace.',
		);
	}

	if ( empty( $context['targetExists'] ) || empty( $context['sameSite'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 404,
			'code'    => 'wp_mem_member_not_found',
			'message' => 'That user is not a member of this workspace.',
		);
	}

	if ( empty( $context['canRemoveTarget'] ) ) {
		return array(
			'ok'      => false,
			'status'  => 403,
			'code'    => 'wp_mem_forbidden',
			'message' => 'You do not have permission to remove this member.',
		);
	}

	if ( ! empty( $context['targetIsAdmin'] ) && (int) ( $context['adminCount'] ?? 0 ) <= 1 ) {
		return array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_last_admin',
			'message' => 'You cannot remove the last administrator of this workspace.',
		);
	}

	$blockers = isset( $context['blockers'] ) && is_array( $context['blockers'] ) ? $context['blockers'] : null;
	$authored = max(
		(int) ( $context['authoredContentCount'] ?? 0 ),
		is_array( $blockers ) ? (int) ( $blockers['total'] ?? 0 ) : 0
	);

	if ( empty( $context['isMultisite'] ) && $authored > 0 ) {
		$message = is_array( $blockers ) && ! empty( $blockers['guidance'] ) && is_string( $blockers['guidance'] )
			? $blockers['guidance']
			: 'This member owns authored content on this site. Transfer workspace content or reassign all content in WordPress Users (“Attribute all content to”) before deleting the account.';

		$result = array(
			'ok'      => false,
			'status'  => 409,
			'code'    => 'wp_mem_member_has_content',
			'message' => $message,
		);
		if ( null !== $blockers ) {
			$result['blockers'] = $blockers;
		}
		return $result;
	}

	return array( 'ok' => true );
}

/* ============================================================================
 * WordPress runtime capability helpers
 * ========================================================================== */

function wp_mem_admin_user_has_cap( string $cap, int $user_id = 0, ...$args ): bool {
	if ( $user_id > 0 ) {
		return function_exists( 'user_can' ) && user_can( $user_id, $cap, ...$args );
	}
	return function_exists( 'is_user_logged_in' ) && is_user_logged_in()
		&& function_exists( 'current_user_can' ) && current_user_can( $cap, ...$args );
}

function wp_mem_admin_can_manage_settings( int $user_id = 0 ): bool {
	return wp_mem_admin_user_has_cap( 'manage_options', $user_id );
}

function wp_mem_admin_can_list_users( int $user_id = 0 ): bool {
	return wp_mem_admin_user_has_cap( 'list_users', $user_id );
}

function wp_mem_admin_can_create_users( int $user_id = 0 ): bool {
	return wp_mem_admin_user_has_cap( 'create_users', $user_id );
}

function wp_mem_admin_can_remove_users( int $user_id = 0, int $target_user_id = 0 ): bool {
	$multisite = function_exists( 'is_multisite' ) && is_multisite();
	$base_cap  = $multisite ? 'remove_users' : 'delete_users';
	if ( ! wp_mem_admin_user_has_cap( $base_cap, $user_id ) ) {
		return false;
	}
	if ( $target_user_id > 0 ) {
		$actor_id = $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( $actor_id > 0 && $actor_id === $target_user_id ) {
			return false;
		}
		$object_cap = $multisite ? 'remove_user' : 'delete_user';
		return wp_mem_admin_user_has_cap( $object_cap, $user_id, $target_user_id );
	}
	return true;
}

function wp_mem_admin_current_permissions( int $user_id = 0 ): array {
	$multisite = function_exists( 'is_multisite' ) && is_multisite();
	return wp_mem_admin_evaluate_permissions(
		array(
			'manage_options' => wp_mem_admin_user_has_cap( 'manage_options', $user_id ),
			'list_users'     => wp_mem_admin_user_has_cap( 'list_users', $user_id ),
			'create_users'   => wp_mem_admin_user_has_cap( 'create_users', $user_id ),
			'delete_users'   => wp_mem_admin_user_has_cap( 'delete_users', $user_id ),
			'remove_users'   => wp_mem_admin_user_has_cap( 'remove_users', $user_id ),
			'edit_users'     => wp_mem_admin_user_has_cap( 'edit_users', $user_id ),
		),
		$multisite
	);
}

/**
 * Expose boolean workspace administration capability flags in window.wpMemConfig.
 *
 * Ordinary members receive all-false flags and no admin data.
 *
 * @param array $config Existing workspace boot config.
 * @return array
 */
function wp_mem_admin_extend_config( array $config ): array {
	$perms           = wp_mem_admin_current_permissions();
	$config['admin'] = array(
		'canManageSettings' => $perms['manageSettings'],
		'canListUsers'      => $perms['listUsers'],
		'canCreateUsers'    => $perms['createUsers'],
		'canRemoveUsers'    => $perms['removeUsers'],
		'canAccess'         => $perms['canAccess'],
	);
	return $config;
}

/* ============================================================================
 * WordPress core data helpers
 * ========================================================================== */

/**
 * Load wp-admin/includes/user.php when REST requests call core user helpers.
 */
function wp_mem_admin_load_user_includes(): void {
	if ( ( ! function_exists( 'get_editable_roles' ) || ! function_exists( 'wp_delete_user' ) )
		&& defined( 'ABSPATH' )
		&& is_file( ABSPATH . 'wp-admin/includes/user.php' )
	) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
}

/**
 * Return human-readable role labels for this site.
 *
 * @return array<string, string>
 */
function wp_mem_admin_role_label_map(): array {
	$labels = array();
	if ( function_exists( 'wp_roles' ) ) {
		$wp_roles = wp_roles();
		if ( $wp_roles && is_array( $wp_roles->roles ) ) {
			foreach ( $wp_roles->roles as $slug => $details ) {
				$name            = isset( $details['name'] ) && is_string( $details['name'] ) ? $details['name'] : $slug;
				$labels[ $slug ] = function_exists( 'translate_user_role' ) ? translate_user_role( $name ) : $name;
			}
		}
	}
	return $labels;
}

/**
 * Return non-administrative editable roles valid as the site's default_role.
 *
 * Excludes roles carrying manage_options so default membership never silently
 * grants site administration.
 *
 * @return array<int, array{slug:string,name:string}>
 */
function wp_mem_admin_editable_default_roles(): array {
	wp_mem_admin_load_user_includes();
	$raw_roles = function_exists( 'get_editable_roles' ) ? get_editable_roles() : ( function_exists( 'wp_roles' ) ? wp_roles()->roles : array() );
	$result    = array();

	foreach ( (array) $raw_roles as $slug => $details ) {
		if ( ! is_string( $slug ) || '' === $slug ) {
			continue;
		}
		$caps = isset( $details['capabilities'] ) && is_array( $details['capabilities'] ) ? $details['capabilities'] : array();
		if ( ! empty( $caps['manage_options'] ) ) {
			continue;
		}
		$name     = isset( $details['name'] ) && is_string( $details['name'] ) ? $details['name'] : $slug;
		$result[] = array(
			'slug' => $slug,
			'name' => function_exists( 'translate_user_role' ) ? translate_user_role( $name ) : $name,
		);
	}

	return $result;
}

/**
 * Core WordPress admin URLs relevant to workspace administration.
 *
 * @return array<string, string>
 */
function wp_mem_admin_core_urls(): array {
	return array(
		'generalSettings'    => esc_url_raw( admin_url( 'options-general.php' ) ),
		'discussionSettings' => esc_url_raw( admin_url( 'options-discussion.php' ) ),
		'wpMemSettings'      => esc_url_raw( admin_url( 'options-general.php?page=wp-mem-settings' ) ),
		'users'              => esc_url_raw( admin_url( 'users.php' ) ),
		'addUser'            => esc_url_raw( admin_url( 'user-new.php' ) ),
	);
}

/**
 * Read current site-scoped workspace defaults.
 *
 * @return array<string, mixed>
 */
function wp_mem_admin_get_settings_payload(): array {
	$default_mode = function_exists( 'wp_mem_default_admin_mode' )
		? wp_mem_default_admin_mode()
		: ( 'native' === get_option( WP_MEM_DEFAULT_MODE_OPTION, 'workspace' ) ? 'native' : 'workspace' );

	$site_title = (string) get_option( 'blogname', '' );
	$tagline    = (string) get_option( 'blogdescription', '' );
	if ( function_exists( 'wp_specialchars_decode' ) ) {
		$site_title = wp_specialchars_decode( $site_title, ENT_QUOTES );
		$tagline    = wp_specialchars_decode( $tagline, ENT_QUOTES );
	}

	return array(
		'siteId'                      => (int) get_current_blog_id(),
		'siteTitle'                   => $site_title,
		'verificationChangeThreshold' => wp_mem_wiki_change_threshold(),
		'siteTagline'                 => $tagline,
		'defaultMode'                 => $default_mode,
		'defaultRole'                 => (string) get_option( 'default_role', 'subscriber' ),
		'membershipOpen'              => (bool) get_option( 'users_can_register', false ),
		'workspaceEmailsEnabled'      => (bool) get_option( 'wp_mem_sharing_email_enabled', true ),
		'workspaceReplyEmailsEnabled' => (bool) get_option( 'wp_mem_sharing_reply_emails', true ),
		'commentsNotify'              => (bool) get_option( 'comments_notify', true ),
		'notesNotify'                 => (bool) get_option( 'wp_notes_notify', true ),
		'isMultisite'                 => is_multisite(),
		'editableRoles'               => wp_mem_admin_editable_default_roles(),
		'urls'                        => wp_mem_admin_core_urls(),
	);
}

/**
 * Count administrators (manage_options) on the current site.
 */
function wp_mem_admin_count_administrators( int $site_id ): int {
	$query = new WP_User_Query(
		array(
			'blog_id'     => $site_id,
			'capability'  => array( 'manage_options' ),
			'fields'      => 'ID',
			'count_total' => true,
			'number'      => 2,
		)
	);
	return (int) $query->get_total();
}

/**
 * Count authored workspace content on the current site for a user.
 */
function wp_mem_admin_count_authored_content( int $user_id ): int {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
		return 0;
	}
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_author = %d AND post_type IN (%s, %s, %s, %s, %s) AND post_status <> 'auto-draft'",
			$user_id,
			'post',
			'page',
			'wp_mem_db',
			'wp_mem_record',
			'attachment'
		)
	);
}

/**
 * Format a WP_User through the safe field allowlist.
 */
function wp_mem_admin_format_wp_user( WP_User $user, array $role_labels, int $actor_id, bool $can_remove_base, int $admin_count ): array {
	$multisite   = is_multisite();
	$can_edit    = current_user_can( 'edit_user', $user->ID );
	$is_admin    = user_can( $user->ID, 'manage_options' );
	$can_remove  = $can_remove_base
		&& $user->ID !== $actor_id
		&& current_user_can( $multisite ? 'remove_user' : 'delete_user', $user->ID )
		&& ( ! $is_admin || $admin_count > 1 );

	return wp_mem_admin_select_member_fields(
		array(
			'id'              => (int) $user->ID,
			'user_login'      => (string) $user->user_login,
			'display_name'    => (string) $user->display_name,
			'user_email'      => (string) $user->user_email,
			'roles'           => is_array( $user->roles ) ? array_values( $user->roles ) : array(),
			'user_registered' => (string) $user->user_registered,
		),
		array(
			'currentUserId' => $actor_id,
			'canRemove'     => $can_remove,
			'canEdit'       => $can_edit,
			'editUrl'       => $can_edit ? esc_url_raw( get_edit_user_link( $user->ID ) ) : '',
			'roleLabels'    => $role_labels,
		)
	);
}

/* ============================================================================
 * REST API registration and callbacks
 * ========================================================================== */

function wp_mem_admin_rest_error( string $code, string $message, int $status ): WP_Error {
	return new WP_Error( $code, $message, array( 'status' => $status ) );
}

function wp_mem_admin_rest_require_cap( callable $check, string $message ) {
	if ( ! is_user_logged_in() ) {
		return wp_mem_admin_rest_error( 'wp_mem_unauthorized', __( 'You must be signed in to access workspace administration.', 'wp-mem' ), 401 );
	}
	if ( ! $check() ) {
		return wp_mem_admin_rest_error( 'wp_mem_forbidden', $message, 403 );
	}
	return true;
}

function wp_mem_admin_rest_can_manage_settings() {
	return wp_mem_admin_rest_require_cap(
		'wp_mem_admin_can_manage_settings',
		__( 'You do not have permission to manage workspace settings.', 'wp-mem' )
	);
}

function wp_mem_admin_rest_can_list_users() {
	return wp_mem_admin_rest_require_cap(
		'wp_mem_admin_can_list_users',
		__( 'You do not have permission to list workspace members.', 'wp-mem' )
	);
}

function wp_mem_admin_rest_can_create_users() {
	return wp_mem_admin_rest_require_cap(
		'wp_mem_admin_can_create_users',
		__( 'You do not have permission to add workspace members.', 'wp-mem' )
	);
}

function wp_mem_admin_rest_can_remove_users() {
	return wp_mem_admin_rest_require_cap(
		'wp_mem_admin_can_remove_users',
		__( 'You do not have permission to remove workspace members.', 'wp-mem' )
	);
}

function wp_mem_admin_register_routes(): void {
	register_rest_route(
		'wp-mem/v1',
		'/admin/settings',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_admin_rest_get_settings',
				'permission_callback' => 'wp_mem_admin_rest_can_manage_settings',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_admin_rest_update_settings',
				'permission_callback' => 'wp_mem_admin_rest_can_manage_settings',
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/admin/members',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_admin_rest_list_members',
				'permission_callback' => 'wp_mem_admin_rest_can_list_users',
				'args'                => array(
					'search'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'role'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'page'    => array(
						'type'    => 'integer',
						'default' => 1,
					),
					'perPage' => array(
						'type'    => 'integer',
						'default' => 20,
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_admin_rest_add_member',
				'permission_callback' => 'wp_mem_admin_rest_can_create_users',
			),
		)
	);

	register_rest_route(
		'wp-mem/v1',
		'/admin/members/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => 'wp_mem_admin_rest_remove_member',
			'permission_callback' => 'wp_mem_admin_rest_can_remove_users',
			'args'                => array(
				'id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
		)
	);
}

function wp_mem_admin_rest_get_settings(): WP_REST_Response {
	return new WP_REST_Response( wp_mem_admin_get_settings_payload(), 200 );
}

function wp_mem_admin_rest_update_settings( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_body_params();
	}
	if ( ! is_array( $params ) ) {
		$params = array();
	}

	$allowed_roles = array_column( wp_mem_admin_editable_default_roles(), 'slug' );
	$validated     = wp_mem_admin_validate_settings_update(
		$params,
		array(
			'canManageSettings'   => wp_mem_admin_can_manage_settings(),
			'method'              => $request->get_method(),
			'siteId'              => (int) get_current_blog_id(),
			'isMultisite'         => is_multisite(),
			'allowedDefaultRoles' => $allowed_roles,
		)
	);

	if ( empty( $validated['ok'] ) ) {
		return wp_mem_admin_rest_error(
			(string) $validated['code'],
			(string) $validated['message'],
			(int) $validated['status']
		);
	}

	$changes = $validated['changes'];
	$updated = array();

	if ( array_key_exists( 'defaultMode', $changes ) ) {
		if ( function_exists( 'wp_mem_settings_update_default_mode' ) ) {
			$saved = wp_mem_settings_update_default_mode( $changes['defaultMode'] );
			if ( empty( $saved['ok'] ) ) {
				return wp_mem_admin_rest_error(
					(string) ( $saved['code'] ?? 'wp_mem_default_mode_save_failed' ),
					(string) ( $saved['message'] ?? __( 'The default dashboard could not be saved.', 'wp-mem' ) ),
					(int) ( $saved['status'] ?? 500 )
				);
			}
		} else {
			update_option( WP_MEM_DEFAULT_MODE_OPTION, $changes['defaultMode'] );
		}
		$updated[] = 'defaultMode';
	}
	if ( array_key_exists( 'verificationChangeThreshold', $changes ) ) {
		update_option( 'wp_mem_verification_change_threshold', $changes['verificationChangeThreshold'] );
		$updated[] = 'verificationChangeThreshold';
	}
	if ( array_key_exists( 'siteTitle', $changes ) ) {
		update_option( 'blogname', sanitize_text_field( $changes['siteTitle'] ) );
		$updated[] = 'siteTitle';
	}
	if ( array_key_exists( 'siteTagline', $changes ) ) {
		update_option( 'blogdescription', sanitize_text_field( $changes['siteTagline'] ) );
		$updated[] = 'siteTagline';
	}
	if ( array_key_exists( 'defaultRole', $changes ) ) {
		update_option( 'default_role', $changes['defaultRole'] );
		$updated[] = 'defaultRole';
	}
	if ( array_key_exists( 'membershipOpen', $changes ) ) {
		update_option( 'users_can_register', $changes['membershipOpen'] ? '1' : '0' );
		$updated[] = 'membershipOpen';
	}
	if ( array_key_exists( 'workspaceEmailsEnabled', $changes ) ) {
		update_option( 'wp_mem_sharing_email_enabled', $changes['workspaceEmailsEnabled'] ? '1' : '0' );
		$updated[] = 'workspaceEmailsEnabled';
	}
	if ( array_key_exists( 'workspaceReplyEmailsEnabled', $changes ) ) {
		update_option( 'wp_mem_sharing_reply_emails', $changes['workspaceReplyEmailsEnabled'] ? '1' : '0' );
		$updated[] = 'workspaceReplyEmailsEnabled';
	}
	if ( array_key_exists( 'commentsNotify', $changes ) ) {
		update_option( 'comments_notify', $changes['commentsNotify'] ? '1' : '' );
		$updated[] = 'commentsNotify';
	}
	if ( array_key_exists( 'notesNotify', $changes ) ) {
		update_option( 'wp_notes_notify', $changes['notesNotify'] ? '1' : '0' );
		$updated[] = 'notesNotify';
	}

	$payload            = wp_mem_admin_get_settings_payload();
	$payload['updated'] = $updated;
	return new WP_REST_Response( $payload, 200 );
}

function wp_mem_admin_rest_list_members( WP_REST_Request $request ): WP_REST_Response {
	$query   = wp_mem_admin_normalize_member_query( $request->get_params() );
	$site_id = (int) get_current_blog_id();

	$args = array(
		'blog_id'     => $site_id,
		'number'      => $query['perPage'],
		'offset'      => $query['offset'],
		'orderby'     => 'display_name',
		'order'       => 'ASC',
		'count_total' => true,
		'fields'      => 'all',
	);

	if ( '' !== $query['search'] ) {
		$args['search']         = '*' . $query['search'] . '*';
		$args['search_columns'] = array( 'user_login', 'user_nicename', 'user_email', 'display_name' );
	}
	if ( '' !== $query['role'] ) {
		$args['role'] = $query['role'];
	}

	$user_query      = new WP_User_Query( $args );
	$users           = $user_query->get_results();
	$total           = (int) $user_query->get_total();
	$role_labels     = wp_mem_admin_role_label_map();
	$actor_id        = (int) get_current_user_id();
	$can_remove_base = wp_mem_admin_can_remove_users();
	$admin_count     = $can_remove_base ? wp_mem_admin_count_administrators( $site_id ) : 0;

	$items = array();
	foreach ( $users as $user ) {
		if ( $user instanceof WP_User ) {
			$items[] = wp_mem_admin_format_wp_user( $user, $role_labels, $actor_id, $can_remove_base, $admin_count );
		}
	}

	$roles = array();
	foreach ( $role_labels as $slug => $name ) {
		$roles[] = array(
			'slug' => $slug,
			'name' => $name,
		);
	}

	$paginated                   = wp_mem_admin_paginate_result( $items, $total, $query['page'], $query['perPage'] );
	$paginated['siteId']         = $site_id;
	$paginated['roles']          = $roles;
	$paginated['canCreateUsers'] = wp_mem_admin_can_create_users();
	$paginated['canRemoveUsers'] = $can_remove_base;
	$paginated['urls']           = array(
		'users'   => esc_url_raw( admin_url( 'users.php' ) ),
		'addUser' => esc_url_raw( admin_url( 'user-new.php' ) ),
	);

	return new WP_REST_Response( $paginated, 200 );
}

function wp_mem_admin_rest_add_member( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		$params = $request->get_body_params();
	}
	if ( ! is_array( $params ) ) {
		$params = array();
	}

	$allowed_roles = array_column( wp_mem_admin_editable_default_roles(), 'slug' );
	$login_check   = isset( $params['login'] ) && is_string( $params['login'] ) ? trim( $params['login'] ) : '';
	$email_check   = isset( $params['email'] ) && is_string( $params['email'] ) ? trim( $params['email'] ) : '';

	$validated = wp_mem_admin_validate_member_creation(
		$params,
		array(
			'canCreateUsers'      => wp_mem_admin_can_create_users(),
			'defaultRole'         => (string) get_option( 'default_role', 'subscriber' ),
			'allowedDefaultRoles' => $allowed_roles,
			'existingLogins'      => ( '' !== $login_check && username_exists( $login_check ) ) ? array( $login_check ) : array(),
			'existingEmails'      => ( '' !== $email_check && email_exists( $email_check ) ) ? array( $email_check ) : array(),
		)
	);

	if ( empty( $validated['ok'] ) ) {
		return wp_mem_admin_rest_error(
			(string) $validated['code'],
			(string) $validated['message'],
			(int) $validated['status']
		);
	}

	$data     = $validated['member'];
	$password = wp_generate_password( 24, true, true );
	$site_id  = (int) get_current_blog_id();

	if ( is_multisite() ) {
		$user_id = wpmu_create_user( $data['login'], $password, $data['email'] );
		if ( ! $user_id ) {
			return wp_mem_admin_rest_error( 'wp_mem_member_create_failed', __( 'Could not create the workspace member.', 'wp-mem' ), 500 );
		}
		wp_update_user(
			array(
				'ID'           => (int) $user_id,
				'display_name' => $data['displayName'],
			)
		);
		$added = add_user_to_blog( $site_id, (int) $user_id, $data['role'] );
		if ( is_wp_error( $added ) ) {
			return wp_mem_admin_rest_error( 'wp_mem_member_create_failed', $added->get_error_message(), 500 );
		}
	} else {
		$user_id = wp_insert_user(
			array(
				'user_login'   => $data['login'],
				'user_email'   => $data['email'],
				'display_name' => $data['displayName'],
				'user_pass'    => $password,
				'role'         => $data['role'],
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return wp_mem_admin_rest_error( 'wp_mem_member_create_failed', $user_id->get_error_message(), 400 );
		}
	}

	$notification_sent = false;
	if ( ! empty( $data['sendNotification'] ) && function_exists( 'wp_send_new_user_notifications' ) ) {
		wp_send_new_user_notifications( (int) $user_id, 'user' );
		$notification_sent = true;
	}

	$created         = get_userdata( (int) $user_id );
	$role_labels     = wp_mem_admin_role_label_map();
	$actor_id        = (int) get_current_user_id();
	$can_remove_base = wp_mem_admin_can_remove_users();
	$admin_count     = $can_remove_base ? wp_mem_admin_count_administrators( $site_id ) : 0;

	return new WP_REST_Response(
		array(
			'siteId'           => $site_id,
			'member'           => $created instanceof WP_User
				? wp_mem_admin_format_wp_user( $created, $role_labels, $actor_id, $can_remove_base, $admin_count )
				: array(),
			'notificationSent' => $notification_sent,
		),
		201
	);
}

function wp_mem_admin_rest_remove_member( WP_REST_Request $request ) {
	$target_id = (int) $request->get_param( 'id' );
	$actor_id  = (int) get_current_user_id();
	$site_id   = (int) get_current_blog_id();
	$multisite = is_multisite();

	$target       = $target_id > 0 ? get_userdata( $target_id ) : false;
	$exists       = $target instanceof WP_User;
	$same_site    = $exists && ( ! $multisite || is_user_member_of_blog( $target_id, $site_id ) );
	$can_target   = $exists && current_user_can( $multisite ? 'remove_user' : 'delete_user', $target_id );
	$target_admin = $same_site && user_can( $target_id, 'manage_options' );
	$admin_count  = $target_admin ? wp_mem_admin_count_administrators( $site_id ) : 0;
	$blockers     = null;
	$content      = 0;
	if ( $same_site && ! $multisite ) {
		if ( function_exists( 'wp_mem_ownership_get_removal_blockers' ) ) {
			$blockers = wp_mem_ownership_get_removal_blockers( $target_id, $actor_id );
			$content  = (int) ( $blockers['total'] ?? 0 );
		} else {
			$content = wp_mem_admin_count_authored_content( $target_id );
		}
	}

	$validated = wp_mem_admin_validate_member_removal(
		array(
			'canRemoveUsers'       => wp_mem_admin_can_remove_users(),
			'canRemoveTarget'      => $can_target,
			'actorId'              => $actor_id,
			'targetId'             => $target_id,
			'targetExists'         => $exists,
			'sameSite'             => $same_site,
			'targetIsAdmin'        => $target_admin,
			'adminCount'           => $admin_count,
			'isMultisite'          => $multisite,
			'authoredContentCount' => $content,
			'blockers'             => $blockers,
		)
	);

	if ( empty( $validated['ok'] ) ) {
		$error_data = array( 'status' => (int) $validated['status'] );
		if ( ! empty( $validated['blockers'] ) && is_array( $validated['blockers'] ) ) {
			$error_data['blockers'] = $validated['blockers'];
		}
		return new WP_Error(
			(string) $validated['code'],
			(string) $validated['message'],
			$error_data
		);
	}

	wp_mem_admin_load_user_includes();

	if ( $multisite ) {
		$removed = remove_user_from_blog( $target_id, $site_id );
		if ( is_wp_error( $removed ) ) {
			return wp_mem_admin_rest_error( 'wp_mem_member_remove_failed', $removed->get_error_message(), 500 );
		}
	} else {
		$deleted = wp_delete_user( $target_id );
		if ( ! $deleted ) {
			return wp_mem_admin_rest_error( 'wp_mem_member_remove_failed', __( 'Could not remove this workspace member.', 'wp-mem' ), 500 );
		}
	}

	return new WP_REST_Response(
		array(
			'siteId'  => $site_id,
			'removed' => true,
			'userId'  => $target_id,
		),
		200
	);
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'wp_mem_admin_register_routes' );
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_mem_entry_config', 'wp_mem_admin_extend_config' );
}
