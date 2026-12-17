<?php
// Keep real recipients, subjects and bodies, but never contact a mail server.
defined( 'ABSPATH' ) || exit;
add_filter( 'pre_wp_mail', function ( $result, $mail ) {
    file_put_contents( getenv( 'WP_MEM_E2E_STATE' ) . '/mail.jsonl', wp_json_encode( $mail ) . "\n", FILE_APPEND | LOCK_EX );
    return true;
}, 10, 2 );
