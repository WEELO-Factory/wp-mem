#!/usr/bin/env php
<?php
declare( strict_types=1 );

$root     = dirname( __DIR__ );
$phpcs    = $root . '/vendor/bin/phpcs';
$standard = $root . '/phpcs.xml.dist';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

if ( ! is_file( $phpcs ) ) {
	fwrite( STDERR, "vendor/bin/phpcs is missing. Run composer install before proving WordPress.WP.EnqueuedResources.\n" );
	exit( 1 );
}

function wp_mem_enqueued_run_phpcs( string $phpcs, string $standard, string $file ): array {
	$command = escapeshellarg( $phpcs ) . ' --standard=' . escapeshellarg( $standard ) . ' ' . escapeshellarg( $file ) . ' 2>&1';
	$output  = array();
	$status  = 0;
	exec( $command, $output, $status );
	return array(
		'status' => $status,
		'output' => implode( "\n", $output ),
	);
}

$tmpdir = sys_get_temp_dir() . '/wp-mem-enqueued-' . bin2hex( random_bytes( 4 ) );
if ( ! mkdir( $tmpdir ) && ! is_dir( $tmpdir ) ) {
	fwrite( STDERR, "Could not create a temporary directory for the EnqueuedResources proof.\n" );
	exit( 1 );
}

$raw_file = $tmpdir . '/raw-script.php';
$raw_php  = "<?php\nfunction wp_mem_raw_enqueued_script_sample() {\n\techo '<script src=\"https://example.test/app.js\"></script>';\n}\n";
if ( false === file_put_contents( $raw_file, $raw_php ) ) {
	fwrite( STDERR, "Could not write the raw script fixture.\n" );
	exit( 1 );
}

$raw = wp_mem_enqueued_run_phpcs( $phpcs, $standard, $raw_file );
unlink( $raw_file );
rmdir( $tmpdir );

if ( 0 === $raw['status'] ) {
	fwrite( STDERR, "Expected PHPCS EnqueuedResources to reject a raw <script> tag.\n" );
	exit( 1 );
}
if ( ! str_contains( $raw['output'], 'WordPress.WP.EnqueuedResources' ) ) {
	fwrite( STDERR, $raw['output'] . "\n" );
	fwrite( STDERR, "PHPCS output did not name WordPress.WP.EnqueuedResources.\n" );
	exit( 1 );
}
if ( ! str_contains( $raw['output'], 'Scripts must be registered/enqueued via wp_enqueue_script()' ) ) {
	fwrite( STDERR, $raw['output'] . "\n" );
	fwrite( STDERR, "PHPCS error must name the fix: register/enqueue via wp_enqueue_script().\n" );
	exit( 1 );
}

$fixed_files = array(
	$root . '/includes/features/18.php',
	$root . '/includes/templates/workspace.php',
);
foreach ( $fixed_files as $fixed_file ) {
	$fixed = wp_mem_enqueued_run_phpcs( $phpcs, $standard, $fixed_file );
	if ( 0 !== $fixed['status'] ) {
		fwrite( STDERR, $fixed['output'] . "\n" );
		fwrite( STDERR, "Expected PHPCS EnqueuedResources to pass on {$fixed_file}.\n" );
		exit( 1 );
	}
}

fwrite( STDOUT, "EnqueuedResources proof passed.\n" );
exit( 0 );
