#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_settings_lint_source( string $source, string $display_path ): array {
	$violations = array();
	$lines      = preg_split( "/\r\n|\n|\r/", $source );
	if ( ! is_array( $lines ) ) {
		return $violations;
	}

	foreach ( $lines as $index => $line_text ) {
		$line = $index + 1;
		$code = $line_text;
		if ( preg_match( '/admin_post_[A-Za-z0-9_]*settings[A-Za-z0-9_]*/', $code ) ) {
			$violations[] = array(
				'file'    => $display_path,
				'line'    => $line,
				'message' => 'Replace the admin_post_*settings* handler with register_setting() and submit the form to options.php.',
			);
		}
		if ( preg_match( '/admin-post\.php/', $code ) ) {
			$violations[] = array(
				'file'    => $display_path,
				'line'    => $line,
				'message' => 'Point the Settings form at options.php and register options with register_setting() instead of admin-post.php.',
			);
		}
	}

	return $violations;
}

$args = array_slice( wp_mem_cli_argv(), 1 );
$root = dirname( __DIR__ );
$path = $args[0] ?? ( $root . '/includes/settings.php' );
if ( ! is_file( $path ) ) {
	fwrite( STDERR, "Path not found: {$path}\n" );
	exit( 2 );
}

$source = file_get_contents( $path );
if ( false === $source ) {
	fwrite( STDERR, "Could not read file: {$path}\n" );
	exit( 2 );
}

$display = $path;
if ( str_starts_with( $path, $root . '/' ) ) {
	$display = substr( $path, strlen( $root ) + 1 );
}

$violations = wp_mem_settings_lint_source( $source, $display );
if ( ! empty( $violations ) ) {
	foreach ( $violations as $violation ) {
		fwrite(
			STDERR,
			sprintf(
				"%s:%d: %s\n",
				$violation['file'],
				$violation['line'],
				$violation['message']
			)
		);
	}
	fwrite( STDERR, "Settings API lint failed. Use register_setting() and options.php.\n" );
	exit( 1 );
}

fwrite( STDOUT, "Settings API lint passed ({$display}).\n" );
exit( 0 );
