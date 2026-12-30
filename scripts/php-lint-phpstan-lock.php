#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

$cli_argv = wp_mem_cli_argv();
$root     = $cli_argv[1] ?? dirname( __DIR__ );
$lock     = $root . '/composer.lock';
$installed = $root . '/vendor/composer/installed.php';

if ( ! is_file( $lock ) || ! is_file( $installed ) ) {
	fwrite( STDERR, "composer.lock and vendor/composer/installed.php are required.\n" );
	exit( 1 );
}

$lock_data = json_decode( (string) file_get_contents( $lock ), true );
if ( ! is_array( $lock_data ) ) {
	fwrite( STDERR, "composer.lock could not be parsed.\n" );
	exit( 1 );
}

$locked = null;
foreach ( array_merge( $lock_data['packages'] ?? array(), $lock_data['packages-dev'] ?? array() ) as $package ) {
	if ( is_array( $package ) && ( $package['name'] ?? '' ) === 'phpstan/phpstan' ) {
		$locked = (string) ( $package['version'] ?? '' );
		break;
	}
}

if ( ! is_string( $locked ) || '' === $locked ) {
	fwrite( STDERR, "composer.lock does not pin phpstan/phpstan.\n" );
	exit( 1 );
}

$installed_data = require $installed;
$installed_version = $installed_data['versions']['phpstan/phpstan']['pretty_version'] ?? null;
if ( ! is_string( $installed_version ) || '' === $installed_version ) {
	fwrite( STDERR, "Installed phpstan/phpstan version is missing.\n" );
	exit( 1 );
}

if ( $installed_version !== $locked ) {
	fwrite( STDERR, 'Installed PHPStan ' . $installed_version . ' does not match composer.lock ' . $locked . ".\n" );
	exit( 1 );
}

fwrite( STDOUT, 'PHPStan ' . $installed_version . " matches composer.lock.\n" );
exit( 0 );
