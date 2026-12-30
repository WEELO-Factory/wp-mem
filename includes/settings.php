<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WP_MEM_DEFAULT_MODE_OPTION = 'wp_mem_default_admin_mode';

function wp_mem_default_admin_mode(): mixed {
	return 'native' === get_option( WP_MEM_DEFAULT_MODE_OPTION, 'workspace' ) ? 'native' : 'workspace';
}

/**
 * Persist the site-scoped default post-login opening mode without altering any
 * user's explicit personal opening preference.
 *
 * Shared by Settings → wp-mem and Workspace Administration.
 *
 * @param mixed $mode Requested site default ('workspace' or 'native').
 * @return array{ok:bool,mode?:string,status?:int,code?:string,message?:string}
 */
function wp_mem_settings_update_default_mode( mixed $mode ): array {
	if ( ! is_string( $mode ) || ! in_array( $mode, array( 'native', 'workspace' ), true ) ) {
		return array(
			'ok'      => false,
			'status'  => 400,
			'code'    => 'wp_mem_invalid_default_mode',
			'message' => __( 'Choose wp-mem or wp-admin.', 'wp-mem' ),
		);
	}

	update_option( WP_MEM_DEFAULT_MODE_OPTION, $mode );
	if ( $mode !== get_option( WP_MEM_DEFAULT_MODE_OPTION ) ) {
		return array(
			'ok'      => false,
			'status'  => 500,
			'code'    => 'wp_mem_default_mode_save_failed',
			'message' => __( 'The default dashboard could not be saved.', 'wp-mem' ),
		);
	}

	return array(
		'ok'   => true,
		'mode' => $mode,
	);
}

function wp_mem_sanitize_default_admin_mode( mixed $value ): string {
	if ( is_string( $value ) && in_array( $value, array( 'native', 'workspace' ), true ) ) {
		return $value;
	}

	if ( function_exists( 'add_settings_error' ) ) {
		add_settings_error(
			WP_MEM_DEFAULT_MODE_OPTION,
			'wp_mem_invalid_default_mode',
			__( 'Choose wp-mem or wp-admin.', 'wp-mem' )
		);
	}

	return wp_mem_default_admin_mode();
}

function wp_mem_sanitize_sharing_email_flag( mixed $value, string $option, string $code, string $message ): string {
	if ( true === $value || 1 === $value || '1' === $value ) {
		return '1';
	}
	if ( false === $value || 0 === $value || '0' === $value ) {
		return '0';
	}

	if ( function_exists( 'add_settings_error' ) ) {
		add_settings_error( $option, $code, $message );
	}

	$stored = get_option( $option, true );
	return ( false === $stored || 0 === $stored || '0' === $stored ) ? '0' : '1';
}

function wp_mem_sanitize_sharing_email_enabled( mixed $value ): string {
	return wp_mem_sanitize_sharing_email_flag(
		$value,
		'wp_mem_sharing_email_enabled',
		'wp_mem_invalid_workspace_emails',
		__( 'Choose an enabled or disabled email alert setting.', 'wp-mem' )
	);
}

function wp_mem_sanitize_sharing_reply_emails( mixed $value ): string {
	return wp_mem_sanitize_sharing_email_flag(
		$value,
		'wp_mem_sharing_reply_emails',
		'wp_mem_invalid_workspace_reply_emails',
		__( 'Choose an enabled or disabled reply email setting.', 'wp-mem' )
	);
}

function wp_mem_settings_register(): void {
	static $registered = false;
	if ( ! $registered ) {
		$registered = true;

		register_setting(
			'wp_mem',
			WP_MEM_DEFAULT_MODE_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_mem_sanitize_default_admin_mode',
				'default'           => 'workspace',
				'show_in_rest'      => false,
			)
		);
		register_setting(
			'wp_mem',
			'wp_mem_sharing_email_enabled',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_mem_sanitize_sharing_email_enabled',
				'default'           => '1',
				'show_in_rest'      => false,
			)
		);
		register_setting(
			'wp_mem',
			'wp_mem_sharing_reply_emails',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_mem_sanitize_sharing_reply_emails',
				'default'           => '1',
				'show_in_rest'      => false,
			)
		);
	}

	static $sectioned = false;
	if ( $sectioned || ! function_exists( 'add_settings_section' ) ) {
		return;
	}
	$sectioned = true;

	add_settings_section( 'wp_mem_main', '', 'wp_mem_settings_section', 'wp-mem-settings' );
	add_settings_field(
		WP_MEM_DEFAULT_MODE_OPTION,
		__( 'After login', 'wp-mem' ),
		'wp_mem_settings_field_default_mode',
		'wp-mem-settings',
		'wp_mem_main'
	);
	add_settings_field(
		'wp_mem_sharing_email_alerts',
		__( 'Email alerts', 'wp-mem' ),
		'wp_mem_settings_field_email_alerts',
		'wp-mem-settings',
		'wp_mem_main'
	);
}

function wp_mem_settings_section(): void {}

function wp_mem_settings_field_default_mode(): void {
	?>
	<div id="wp-mem-dashboard-setting">
		<input type="hidden" name="<?php echo esc_attr( WP_MEM_DEFAULT_MODE_OPTION ); ?>" value="native">
		<label>
			<input type="checkbox" role="switch" id="wp-mem-default-mode" name="<?php echo esc_attr( WP_MEM_DEFAULT_MODE_OPTION ); ?>" value="workspace"
				aria-describedby="wp-mem-default-help" <?php checked( wp_mem_default_admin_mode(), 'workspace' ); ?>>
			<?php esc_html_e( 'Open wp-mem after login', 'wp-mem' ); ?>
		</label>
		<p class="description" id="wp-mem-default-help">
			<?php esc_html_e( 'Choose the default destination for sign-ins without a return link. Existing personal preferences remain unchanged. The site homepage always opens wp-mem for signed-in users. Direct wp-admin links always open WordPress.', 'wp-mem' ); ?>
		</p>
	</div>
	<?php
}

function wp_mem_settings_field_email_alerts(): void {
	?>
	<fieldset>
		<input type="hidden" name="wp_mem_sharing_email_enabled" value="0">
		<label for="wp-mem-workspace-email-enabled">
			<input type="checkbox" id="wp-mem-workspace-email-enabled" name="wp_mem_sharing_email_enabled" value="1"
				<?php checked( (bool) get_option( 'wp_mem_sharing_email_enabled', true ) ); ?>>
			<?php esc_html_e( 'Send workspace discussion and invitation emails', 'wp-mem' ); ?>
		</label>
		<br>
		<input type="hidden" name="wp_mem_sharing_reply_emails" value="0">
		<label for="wp-mem-workspace-reply-emails">
			<input type="checkbox" id="wp-mem-workspace-reply-emails" name="wp_mem_sharing_reply_emails" value="1"
				<?php checked( (bool) get_option( 'wp_mem_sharing_reply_emails', true ) ); ?>>
			<?php esc_html_e( 'Send email alerts for discussion replies', 'wp-mem' ); ?>
		</label>
		<p class="description">
			<?php
			printf(
				/* translators: %s: link to WordPress Discussion settings */
				esc_html__( 'Workspace comment and private note emails also respect WordPress %s email switches (Anyone posts a comment / Anyone posts a note).', 'wp-mem' ),
				'<a href="' . esc_url( admin_url( 'options-discussion.php' ) ) . '">' . esc_html__( 'Settings → Discussion', 'wp-mem' ) . '</a>'
			);
			?>
		</p>
	</fieldset>
	<?php
}

function wp_mem_settings_menu(): void {
	$hook = add_options_page(
		__( 'wp-mem Settings', 'wp-mem' ),
		__( 'wp-mem', 'wp-mem' ),
		'manage_options',
		'wp-mem-settings',
		'wp_mem_settings_render'
	);
	if ( $hook ) {
		add_action( 'load-' . $hook, 'wp_mem_settings_assets' );
	}
}

function wp_mem_settings_assets(): void {
	wp_enqueue_style( 'wp-components' );
	wp_enqueue_script( 'wp-mem-settings', WP_MEM_URL . 'assets/admin/settings.js', array( 'wp-element', 'wp-components' ), WP_MEM_VERSION, true );
}

function wp_mem_settings_render(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot change settings for this site.', 'wp-mem' ), '', array( 'response' => 403 ) );
	}
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php
			settings_fields( 'wp_mem' );
			do_settings_sections( 'wp-mem-settings' );
			?>
			<p class="description">
				<?php esc_html_e( 'To change your own opening preference or follow the site default, update your personal setting in', 'wp-mem' ); ?>
				<a href="<?php echo esc_url( admin_url( 'profile.php#wp-mem-account-profile' ) ); ?>"><?php esc_html_e( 'Profile', 'wp-mem' ); ?></a>.
			</p>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

add_action( 'admin_menu', 'wp_mem_settings_menu' );
add_action( 'admin_init', 'wp_mem_settings_register' );
add_action( 'rest_api_init', 'wp_mem_settings_register' );
