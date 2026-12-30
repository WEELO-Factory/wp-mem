#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_phpstan_tmp_dir( string $root ): string {
	$parts = array( substr( hash( 'sha256', $root ), 0, 12 ), PHP_VERSION );
	foreach ( array( 'T_COMMENT', 'T_DOC_COMMENT', 'T_OPEN_TAG', 'T_WHITESPACE' ) as $name ) {
		$parts[] = defined( $name ) ? (string) constant( $name ) : 'undef';
	}

	return rtrim( sys_get_temp_dir(), '/\\' ) . '/wp-mem-phpstan-' . implode( '-', $parts );
}

function wp_mem_phpstan_write_config( string $source, string $tmp_dir ): string {
	if ( ! is_dir( $tmp_dir ) && ! mkdir( $tmp_dir, 0777, true ) && ! is_dir( $tmp_dir ) ) {
		fwrite( STDERR, "Could not create PHPStan cache directory.\n" );
		exit( 1 );
	}

	$overlay = $tmp_dir . '/' . basename( $source, '.neon.dist' ) . '.neon';
	$neon    = "includes:\n\t- " . $source . "\nparameters:\n\ttmpDir: " . $tmp_dir . "\n";
	if ( false === file_put_contents( $overlay, $neon ) ) {
		fwrite( STDERR, "Could not write PHPStan cache configuration.\n" );
		exit( 1 );
	}

	return $overlay;
}

function wp_mem_phpstan_run( string $phpstan, array $arguments ): int {
	$command = array_merge( array( PHP_BINARY, $phpstan ), $arguments );
	$process = proc_open( $command, array( 0 => STDIN, 1 => STDOUT, 2 => STDERR ), $pipes );
	if ( ! is_resource( $process ) ) {
		fwrite( STDERR, "Could not start PHPStan.\n" );
		return 1;
	}

	return proc_close( $process );
}

$cli_argv = wp_mem_cli_argv();
$root     = dirname( __DIR__ );
$resolved = realpath( $root );
if ( is_string( $resolved ) ) {
	$root = $resolved;
}
$tmp_dir = wp_mem_phpstan_tmp_dir( $root );
if ( in_array( '--print-tmp-dir', $cli_argv, true ) ) {
	fwrite( STDOUT, $tmp_dir . "\n" );
	exit( 0 );
}

$phpstan = $root . '/vendor/bin/phpstan';
if ( ! is_file( $phpstan ) ) {
	fwrite( STDERR, "vendor/bin/phpstan is required.\n" );
	exit( 1 );
}

if ( ! is_dir( $tmp_dir ) && ! mkdir( $tmp_dir, 0777, true ) && ! is_dir( $tmp_dir ) ) {
	fwrite( STDERR, "Could not create PHPStan cache directory.\n" );
	exit( 1 );
}

$lock = fopen( $tmp_dir . '/lint.lock', 'c' );
if ( false === $lock || ! flock( $lock, LOCK_EX ) ) {
	fwrite( STDERR, "Could not lock the PHPStan cache directory.\n" );
	exit( 1 );
}

$main_config  = wp_mem_phpstan_write_config( $root . '/phpstan.neon.dist', $tmp_dir );
$tests_config = wp_mem_phpstan_write_config( $root . '/phpstan-tests.neon.dist', $tmp_dir );

$main_status = wp_mem_phpstan_run(
	$phpstan,
	array( 'analyse', '-c', $main_config, '--memory-limit=1G' )
);
$tests_status = 1;
if ( 0 === $main_status ) {
	$tests_status = wp_mem_phpstan_run(
		$phpstan,
		array( 'analyse', '-c', $tests_config, '--memory-limit=1G' )
	);
}

unlink( $main_config );
unlink( $tests_config );
flock( $lock, LOCK_UN );
fclose( $lock );

exit( 0 === $main_status ? $tests_status : $main_status );
