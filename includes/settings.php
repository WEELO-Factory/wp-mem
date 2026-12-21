<?php
/**
 * Site dashboard preference under Settings → wp-mem.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WP_MEM_DEFAULT_MODE_OPTION = 'wp_mem_default_admin_mode';

function wp_mem_default_admin_mode() {
	return 'native' === get_option( WP_MEM_DEFAULT_MODE_OPTION, 'workspace' ) ? 'native' : 'workspace';
}

function wp_mem_settings_menu() {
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

function wp_mem_settings_assets() {
	wp_enqueue_style( 'wp-components' );
	wp_enqueue_script( 'wp-mem-settings', WP_MEM_URL . 'assets/admin/settings.js', array( 'wp-element', 'wp-components' ), WP_MEM_VERSION, true );
}

function wp_mem_settings_render() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot change settings for this site.', 'wp-mem' ), '', array( 'response' => 403 ) );
	}
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wp_mem_save_settings">
			<?php wp_nonce_field( 'wp_mem_save_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'After login', 'wp-mem' ); ?></th>
					<td id="wp-mem-dashboard-setting">
						<input type="hidden" name="default_mode" value="native">
						<label>
							<input type="checkbox" role="switch" id="wp-mem-default-mode" name="default_mode" value="workspace"
								aria-describedby="wp-mem-default-help" <?php checked( wp_mem_default_admin_mode(), 'workspace' ); ?>>
							<?php esc_html_e( 'Open wp-mem after login', 'wp-mem' ); ?>
						</label>
						<p class="description" id="wp-mem-default-help">
							<?php esc_html_e( 'Choose the default destination for sign-ins without a return link. The site homepage always opens wp-mem for signed-in users. Direct wp-admin links always open WordPress.', 'wp-mem' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email alerts', 'wp-mem' ); ?></th>
					<td>
						<fieldset>
							<input type="hidden" name="workspace_email_enabled" value="0">
							<label for="wp-mem-workspace-email-enabled">
								<input type="checkbox" id="wp-mem-workspace-email-enabled" name="workspace_email_enabled" value="1"
									<?php checked( (bool) get_option( 'wp_mem_sharing_email_enabled', true ) ); ?>>
								<?php esc_html_e( 'Send workspace discussion and invitation emails', 'wp-mem' ); ?>
							</label>
							<br>
							<input type="hidden" name="workspace_reply_emails" value="0">
							<label for="wp-mem-workspace-reply-emails">
								<input type="checkbox" id="wp-mem-workspace-reply-emails" name="workspace_reply_emails" value="1"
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
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/** Save both the site default and the administrator's return to that default. */
function wp_mem_settings_save() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( esc_html__( 'This action requires a POST request.', 'wp-mem' ), '', array( 'response' => 405 ) );
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot change settings for this site.', 'wp-mem' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'wp_mem_save_settings' );
	$mode = wp_unslash( $_POST['default_mode'] ?? '' );
	if ( ! in_array( $mode, array( 'native', 'workspace' ), true ) ) {
		wp_die( esc_html__( 'Choose wp-mem or wp-admin.', 'wp-mem' ), '', array( 'response' => 400 ) );
	}

	$has_email_switch = array_key_exists( 'workspace_email_enabled', $_POST );
	$email_switch     = $has_email_switch ? wp_unslash( $_POST['workspace_email_enabled'] ) : null;
	if ( $has_email_switch && ! in_array( $email_switch, array( '0', '1' ), true ) ) {
		wp_die( esc_html__( 'Choose an enabled or disabled email alert setting.', 'wp-mem' ), '', array( 'response' => 400 ) );
	}

	$has_reply_switch = array_key_exists( 'workspace_reply_emails', $_POST );
	$reply_switch     = $has_reply_switch ? wp_unslash( $_POST['workspace_reply_emails'] ) : null;
	if ( $has_reply_switch && ! in_array( $reply_switch, array( '0', '1' ), true ) ) {
		wp_die( esc_html__( 'Choose an enabled or disabled reply email setting.', 'wp-mem' ), '', array( 'response' => 400 ) );
	}

	update_option( WP_MEM_DEFAULT_MODE_OPTION, $mode );
	if ( $mode !== get_option( WP_MEM_DEFAULT_MODE_OPTION ) ) {
		wp_die( esc_html__( 'The default dashboard could not be saved.', 'wp-mem' ), '', array( 'response' => 500 ) );
	}

	if ( $has_email_switch ) {
		update_option( 'wp_mem_sharing_email_enabled', '1' === $email_switch ? '1' : '0' );
	}
	if ( $has_reply_switch ) {
		update_option( 'wp_mem_sharing_reply_emails', '1' === $reply_switch ? '1' : '0' );
	}

	// Reaching Settings via the sidebar switch may have just saved a native override.
	delete_user_option( get_current_user_id(), WP_MEM_MODE_OPTION, false );
	wp_safe_redirect( admin_url( 'options-general.php?page=wp-mem-settings&updated=1' ) );
	exit;
}

add_action( 'admin_menu', 'wp_mem_settings_menu' );
add_action( 'admin_post_wp_mem_save_settings', 'wp_mem_settings_save' );
