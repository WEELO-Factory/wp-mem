<?php
if ( 'cli' !== PHP_SAPI || getcwd() !== realpath( getenv( 'WP_MEM_E2E_ROOT' ) ) ) {
    exit( 1 );
}
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['SERVER_PORT'] = 80;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
define( 'WP_INSTALLING', true );
require getcwd() . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$password = getenv( 'WP_MEM_E2E_PASSWORD' );
wp_install( 'Test workspace', 'admin', 'admin@example.test', false, '', $password );
wp_installing( false );
wp_set_current_user( 1 );
update_option( 'permalink_structure', '' );
update_option( 'show_avatars', 0 );
// A page creator without publish_pages for the draft-only database workflow.
add_role( 'page_writer', 'Page writer', array( 'read' => true, 'edit_pages' => true ) );
foreach ( array( 'editor' => 'editor', 'reader' => 'subscriber' ) as $name => $role ) {
    $id = wp_insert_user( array(
        'user_login' => $name, 'user_email' => $name . '@example.test',
        'user_pass' => $password, 'role' => $role,
    ) );
    if ( is_wp_error( $id ) ) {
        throw new RuntimeException( $id->get_error_message() );
    }
}
foreach ( array( 1, 2 ) as $id ) {
    update_user_meta( $id, 'wp_persisted_preferences', array(
        'core/edit-post' => array( 'welcomeGuide' => false ),
        'core' => array( 'enableChoosePatternModal' => false ),
    ) );
}
$snapshot = new PDO( 'sqlite:' . DB_PATH );
$snapshot->exec( 'VACUUM INTO ' . $snapshot->quote( getcwd() . '/core.sqlite' ) );

foreach ( array( 'sqlite-database-integration/load.php', 'two-factor/two-factor.php', 'wp-mem/wp-mem.php' ) as $plugin ) {
    // The SQLite drop-in is already installed. Suppress its setup redirect.
    $error = activate_plugin( $plugin, '', false, 'sqlite-database-integration/load.php' === $plugin );
    if ( is_wp_error( $error ) ) {
        throw new RuntimeException( $error->get_error_message() );
    }
}
