<?php
/** #349 — Optional second verification step at sign-in (REST + MCP + real Two-Factor provider). */
defined( 'ABSPATH' ) || exit;

mcp_feature( 349 );

// 1. Verify discovery, metadata and schema on both abilities.
foreach ( array( 'get-two-factor-status', 'start-two-factor-flow' ) as $slug ) {
	$ability = wp_get_ability( 'wp-mem/' . $slug );
	mcp_assert( null !== $ability, "Missing wp-mem/$slug ability." );
	mcp_assert( in_array( 349, (array) $ability->get_meta_item( 'wp_mem_features' ), true ), "$slug must map feature #349." );
	$schema = $ability->get_input_schema();
	mcp_assert( false === ( $schema['additionalProperties'] ?? true ), "$slug must reject extra inputs." );
	mcp_assert( ! isset( $schema['properties']['userId'] ), "$slug must stay strictly self-only." );
}

// 2. Verify real maintained Two-Factor plugin is active and initial status is disabled.
mcp_assert( class_exists( 'Two_Factor_Core' ) && class_exists( 'Two_Factor_Totp' ) && class_exists( 'Two_Factor_Backup_Codes' ),
	'The Two-Factor provider plugin must be active in the disposable fixture.' );

$initial = mcp_call( 'get-two-factor-status' );
mcp_assert( 1 === $initial['userId'], 'Status must target the connected user.' );
mcp_assert( true === $initial['providerPlugin']['active'] && 'two-factor' === $initial['providerPlugin']['slug'], 'Provider plugin metadata missing.' );
mcp_assert( 'disabled' === $initial['status'] && false === $initial['enabled'] && false === $initial['required'], 'Initial account should not have 2FA enabled.' );
mcp_assert( 0 === $initial['recoveryCodesRemaining'], 'Initial account should have 0 recovery codes.' );
mcp_assert( is_string( $initial['manageUrl'] ) && str_contains( $initial['manageUrl'], 'profile.php#two-factor-options' ), 'Self-service manageUrl missing.' );

// 3. Starting enroll/manage/recovery handoff succeeds without mutating protection.
$enroll_flow = mcp_call( 'start-two-factor-flow', array( 'action' => 'enroll' ) );
mcp_assert( 'enroll' === $enroll_flow['action'] && false === $enroll_flow['completed'] && true === $enroll_flow['requiresBrowserProof'],
	'Enroll flow must require browser proof and never complete automatically.' );
mcp_assert( str_contains( $enroll_flow['handoffUrl'], 'profile.php#two-factor-options' ), 'Enroll handoff must point to profile two-factor options.' );
mcp_assert( str_contains( (string) ( $enroll_flow['recoveryRevalidateUrl'] ?? '' ), 'action=revalidate_2fa' ) && str_contains( (string) ( $enroll_flow['recoveryRevalidateUrl'] ?? '' ), 'two-factor-backup-codes' ),
	'Enroll handoff must include safe recovery revalidation URL.' );
mcp_assert( false !== stripos( implode( ' ', $enroll_flow['steps'] ), 'revalidate' ),
	'Enroll instructions must explicitly explain revalidating before generating recovery codes.' );
mcp_assert( ! Two_Factor_Core::is_user_using_two_factor( 1 ), 'Starting enroll flow must not enable 2FA without proof.' );

$recovery_flow = mcp_call( 'start-two-factor-flow', array( 'action' => 'recovery' ) );
mcp_assert( 'recovery' === $recovery_flow['action'] && str_contains( $recovery_flow['handoffUrl'], 'profile.php#two-factor-backup-codes' ),
	'Recovery flow must point to backup codes.' );

// 4. Denied calls in both transports before enrollment.
mcp_denied( 'start-two-factor-flow', array( 'action' => 'disable' ), 409 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'revalidate' ), 409 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'force-disable' ), 400 );
mcp_denied( 'get-two-factor-status', array( 'userId' => 2 ), 400 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'enroll', 'userId' => 2 ), 400 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'disable', 'bypass' => true ), 400 );

// 5. Real provider enrollment with proof via Two-Factor REST API + recovery codes + intercepted email.
$totp_secret = Two_Factor_Totp::generate_key();
$bad_setup   = new WP_REST_Request( 'POST', '/two-factor/1.0/totp' );
$bad_setup->set_header( 'Content-Type', 'application/json' );
$bad_setup->set_body( wp_json_encode( array( 'user_id' => 1, 'key' => $totp_secret, 'code' => '000000', 'enable_provider' => true ) ) );
$bad_res = rest_do_request( $bad_setup );
mcp_assert( 400 === $bad_res->get_status() && ! Two_Factor_Core::is_user_using_two_factor( 1 ), 'Wrong TOTP proof must not enroll the user.' );

$backup_req = new WP_REST_Request( 'POST', '/two-factor/1.0/generate-backup-codes' );
$backup_req->set_header( 'Content-Type', 'application/json' );
$backup_req->set_body( wp_json_encode( array( 'user_id' => 1, 'enable_provider' => true ) ) );
$backup_res = rest_do_request( $backup_req );
mcp_assert( 200 === $backup_res->get_status(), 'Backup code generation failed.' );
$recovery_codes = $backup_res->get_data()['codes'];
mcp_assert( 10 === count( $recovery_codes ), 'Expected 10 recovery codes.' );

// Now verify TOTP directly through the real provider (valid code enables TOTP; wrong code fails).
$totp_provider = Two_Factor_Totp::get_instance();
$valid_code    = Two_Factor_Totp::calc_totp( $totp_secret );
mcp_assert( Two_Factor_Totp::is_valid_authcode( $totp_secret, $valid_code ), 'Generated TOTP code must validate.' );
mcp_assert( (bool) $totp_provider->set_user_totp_key( 1, $totp_secret ), 'Could not save TOTP key.' );
mcp_assert( Two_Factor_Core::enable_provider_for_user( 1, 'Two_Factor_Totp' ), 'Could not enable TOTP provider.' );
update_user_meta( 1, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Totp' );

// Verify TOTP replay rejection in real provider.
$admin_user = get_user_by( 'id', 1 );
mcp_assert( $totp_provider->validate_code_for_user( $admin_user, $valid_code ), 'First use of valid TOTP code must succeed.' );
mcp_assert( ! $totp_provider->validate_code_for_user( $admin_user, $valid_code ), 'Replaying the same TOTP code must be rejected.' );

// Verify recovery code single-use and replay rejection in real provider.
$backup_provider = Two_Factor_Backup_Codes::get_instance();
$first_recovery  = $recovery_codes[0];
mcp_assert( $backup_provider->validate_code( $admin_user, $first_recovery ), 'First use of recovery code must succeed.' );
mcp_assert( ! $backup_provider->validate_code( $admin_user, $first_recovery ), 'Replaying consumed recovery code must be rejected.' );
mcp_assert( 9 === Two_Factor_Backup_Codes::codes_remaining_for_user( $admin_user ), 'Consumed recovery code must decrement remaining count.' );

// Verify real Email provider writes verification code to intercepted mail fixture and is single-use.
$email_provider = Two_Factor_Email::get_instance();
mcp_assert( $email_provider->generate_and_email_token( $admin_user ), 'Email provider must dispatch through wp_mail.' );
$mailbox = getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl';
mcp_assert( is_file( $mailbox ), 'Intercepted mail log was not written.' );
$mail_lines = file( $mailbox, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
$last_mail  = json_decode( end( $mail_lines ), true, 512, JSON_THROW_ON_ERROR );
preg_match( '/\b([0-9]{8})\b/', (string) ( $last_mail['message'] ?? '' ), $email_match );
$email_code = $email_match[1] ?? '';
mcp_assert( '' !== $email_code, 'Intercepted email did not contain an 8-digit verification code.' );
mcp_assert( $email_provider->validate_token( 1, $email_code ), 'Emailed verification code must succeed once.' );
mcp_assert( ! $email_provider->validate_token( 1, $email_code ), 'Replaying emailed verification code must fail.' );

// 6. Verify enrolled status & protected disable handoff through abilities — zero secrets leaked, no bypass.
$enrolled = mcp_call( 'get-two-factor-status' );
mcp_assert( 'enabled' === $enrolled['status'] && true === $enrolled['enabled'] && true === $enrolled['required'], 'Enrolled status mismatch.' );
mcp_assert( 'Two_Factor_Totp' === $enrolled['primaryProvider'], 'Primary provider should be Two_Factor_Totp.' );
mcp_assert( 9 === $enrolled['recoveryCodesRemaining'], 'Remaining recovery code count mismatch.' );
mcp_assert( true === $enrolled['revalidationRequired'] && false === $enrolled['canManageWithoutRevalidation'],
	'Non-2FA session must require fresh proof before changing protection.' );

$disable_flow = mcp_call( 'start-two-factor-flow', array( 'action' => 'disable' ) );
mcp_assert( 'disable' === $disable_flow['action'] && false === $disable_flow['completed'] && true === $disable_flow['requiresFreshProof'],
	'Disable flow must require fresh proof and never disable protection.' );
mcp_assert( str_contains( $disable_flow['handoffUrl'], 'action=revalidate_2fa' ), 'Disable handoff must route through revalidation first.' );
mcp_assert( ! str_contains( $disable_flow['handoffUrl'], 'wp-auth-nonce' ), 'Handoff URL must not embed challenge nonces.' );
mcp_assert( Two_Factor_Core::is_user_using_two_factor( 1 ), 'Calling start-two-factor-flow(disable) must leave 2FA enabled.' );

$revalidate_flow = mcp_call( 'start-two-factor-flow', array( 'action' => 'revalidate' ) );
mcp_assert( str_contains( $revalidate_flow['handoffUrl'], 'action=revalidate_2fa' ) && true === $revalidate_flow['requiresFreshProof'],
	'Revalidate handoff must point to revalidate_2fa.' );

$manage_flow = mcp_call( 'start-two-factor-flow', array( 'action' => 'manage' ) );
mcp_assert( str_contains( $manage_flow['handoffUrl'], 'action=revalidate_2fa' ), 'Manage handoff must require revalidation when session lacks fresh 2FA.' );

$recovery_after_enroll = mcp_call( 'start-two-factor-flow', array( 'action' => 'recovery' ) );
mcp_assert(
	'recovery' === $recovery_after_enroll['action']
		&& true === $recovery_after_enroll['requiresFreshProof']
		&& str_contains( $recovery_after_enroll['handoffUrl'], 'action=revalidate_2fa' )
		&& str_contains( rawurldecode( $recovery_after_enroll['handoffUrl'] ), 'profile.php#two-factor-backup-codes' ),
	'Recovery handoff after enrollment in a password-only session must require revalidation before generating codes.'
);

// Direct Two-Factor backup-code generation fails closed with revalidation_required when 2FA is active without fresh proof.
$unreval_backup = new WP_REST_Request( 'POST', '/two-factor/1.0/generate-backup-codes' );
$unreval_backup->set_header( 'Content-Type', 'application/json' );
$unreval_backup->set_body( wp_json_encode( array( 'user_id' => 1 ) ) );
$unreval_backup_res = rest_do_request( $unreval_backup );
mcp_assert(
	$unreval_backup_res->is_error() && 'revalidation_required' === ( $unreval_backup_res->get_data()['code'] ?? '' ),
	'Backup code generation must fail with revalidation_required before fresh 2FA revalidation.'
);

// Confirm ZERO verification secrets appear in any ability output.
$serialized = wp_json_encode( array( $enrolled, $disable_flow, $revalidate_flow, $manage_flow, $recovery_after_enroll ) );
mcp_assert( ! str_contains( $serialized, $totp_secret ), 'TOTP secret leaked in ability output.' );
mcp_assert( ! str_contains( $serialized, 'otpauth://' ), 'otpauth URI leaked in ability output.' );
mcp_assert( ! str_contains( $serialized, $email_code ), 'Email code leaked in ability output.' );
foreach ( $recovery_codes as $code ) {
	mcp_assert( ! str_contains( $serialized, $code ), 'Recovery code leaked in ability output.' );
}

// 7. Verify direct Two-Factor REST DELETE is blocked without fresh revalidation.
$delete_req = new WP_REST_Request( 'DELETE', '/two-factor/1.0/totp' );
$delete_req->set_query_params( array( 'user_id' => 1 ) );
$delete_res = rest_do_request( $delete_req );
mcp_assert(
	$delete_res->is_error()
		&& 'revalidation_required' === ( $delete_res->get_data()['code'] ?? '' )
		&& Two_Factor_Core::is_user_using_two_factor( 1 ),
	'DELETE /two-factor/1.0/totp must be rejected without fresh 2FA revalidation.'
);

// 8. Verify WordPress Application Passwords remain usable for non-interactive integrations.
$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
mcp_assert( ! Two_Factor_Core::is_user_api_login_enabled( 1 ), 'Regular API password auth must be disabled for 2FA user before app-password auth.' );
add_filter( 'wp_is_application_passwords_available', '__return_true' );
add_filter( 'application_password_is_api_request', '__return_true' );
$created_app = WP_Application_Passwords::create_new_application_password( 1, array( 'name' => 'Launch 349 check' ) );
mcp_assert( ! is_wp_error( $created_app ), 'Could not create Application Password.' );
$app_password = $created_app[0];
$auth_user    = wp_authenticate_application_password( null, 'admin', $app_password );
mcp_assert( $auth_user instanceof WP_User && 1 === (int) $auth_user->ID, 'Application Password authentication failed for 2FA user.' );
mcp_assert( Two_Factor_Core::is_user_api_login_enabled( 1 ), 'Application Password must keep API login enabled for 2FA user.' );
remove_filter( 'application_password_is_api_request', '__return_true' );
remove_filter( 'wp_is_application_passwords_available', '__return_true' );

// 9. Verify configured provider unavailable fails closed in both transports.
add_filter( 'two_factor_providers', '__return_empty_array', 999 );
$unavailable = mcp_call( 'get-two-factor-status' );
mcp_assert( 'provider_unavailable' === $unavailable['status'] && true === $unavailable['failClosed'] && true === $unavailable['required'],
	'Unavailable configured provider must fail closed.' );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'disable' ), 409 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'enroll' ), 409 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'recovery' ), 409 );
remove_filter( 'two_factor_providers', '__return_empty_array', 999 );

// 10. Verify user isolation (reader sees only own unenrolled status, cannot touch admin).
wp_set_current_user( 3 );
$reader_status = mcp_call( 'get-two-factor-status' );
mcp_assert( 3 === $reader_status['userId'] && 'disabled' === $reader_status['status'] && 0 === $reader_status['recoveryCodesRemaining'],
	'Reader must see only their own unenrolled status.' );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'disable' ), 409 );
$reader_delete = new WP_REST_Request( 'DELETE', '/two-factor/1.0/totp' );
$reader_delete->set_query_params( array( 'user_id' => 1 ) );
mcp_assert( 403 === rest_do_request( $reader_delete )->get_status(), 'Reader must not be able to disable admin 2FA.' );

// 11. Verify a user without `read` capability is denied in both REST and MCP transports.
$no_read = wp_insert_user( array( 'user_login' => 'no_read_349', 'user_pass' => wp_generate_password(), 'role' => '' ) );
wp_set_current_user( $no_read );
mcp_assert( 403 === mcp_response( 'get-two-factor-status', array() )->get_status(), 'No-read user must get 403 on get-two-factor-status.' );
mcp_assert( 403 === mcp_response( 'start-two-factor-flow', array( 'action' => 'enroll' ) )->get_status(), 'No-read user must get 403 on start-two-factor-flow.' );
if ( function_exists( 'mcp_adapter_execute' ) ) {
	$mcp_init = new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server' );
	$mcp_init->set_header( 'Content-Type', 'application/json' );
	$mcp_init->set_header( 'Accept', 'application/json, text/event-stream' );
	$mcp_init->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 999, 'method' => 'initialize', 'params' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => (object) array(), 'clientInfo' => array( 'name' => 'no-read-check', 'version' => '1.0' ) ) ) ) );
	mcp_assert( 403 === rest_do_request( $mcp_init )->get_status(), 'No-read user must be denied at MCP session initialization.' );
}

// 12. Verify anonymous access is denied.
wp_set_current_user( 0 );
mcp_denied( 'get-two-factor-status', array(), 401 );
mcp_denied( 'start-two-factor-flow', array( 'action' => 'enroll' ), 401 );
