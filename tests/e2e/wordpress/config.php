<?php
// Installed outside the temporary document root by setup.mjs.
$state = getenv( 'WP_MEM_E2E_STATE' );
if ( ! $state || ! defined( 'ABSPATH' ) ) {
    exit( 1 );
}
$table_prefix = 'wp_';
define( 'DB_PATH', $state . '/site.sqlite' );
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', 'wordpress' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_HOME', 'http://127.0.0.1:' . (int) $_SERVER['SERVER_PORT'] );
define( 'WP_SITEURL', WP_HOME );
define( 'UPLOADS', 'wp-content/uploads/' . basename( $state ) );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_CACHE', false );
require_once ABSPATH . 'wp-settings.php';
