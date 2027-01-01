<?php
// Installed outside the temporary document root by setup.mjs.
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( ! $state || ! defined( 'ABSPATH' ) ) {
    exit( 1 );
}
$table_prefix = 'wp_';
define( 'DB_PATH', $state . '/site.sqlite' );
// Each disposable site can emulate WordPress.com on Atomic without changing the host URL.
if ( is_file( $state . '/wordpress.com' ) ) {
    define( 'ATOMIC_SITE_ID', 1 );
    define( 'ATOMIC_CLIENT_ID', 2 );
    define( 'WPCOMSH__PLUGIN_FILE', '/mu-plugins/wpcomsh.php' );
} else {
    define( 'WP_MEM_PRIVATE_MEDIA_DIR', $state . '/protected-uploads' );
}
if ( is_file( $state . '/public-temp' ) ) {
    define( 'WP_TEMP_DIR', ABSPATH . 'wp-content/' );
}
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', 'wordpress' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
$site_origin = 'http://127.0.0.1:' . (int) $_SERVER['SERVER_PORT'];
$site_uploads = 'wp-content/uploads/' . basename( $state );
define( 'WP_HOME', $site_origin );
define( 'WP_SITEURL', WP_HOME );
define( 'UPLOADS', $site_uploads );
if ( is_file( $state . '/installer' ) ) {
    define( 'WP_PLUGIN_DIR', ABSPATH . $site_uploads . '/plugins' );
    define( 'WP_PLUGIN_URL', $site_origin . '/' . $site_uploads . '/plugins' );
}
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_CACHE', false );
require_once ABSPATH . 'wp-settings.php';
