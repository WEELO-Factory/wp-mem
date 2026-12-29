#!/usr/bin/env php
<?php
/**
 * Extract PHP comments with token_get_all() so comment markers inside strings are ignored.
 *
 * Usage:
 *   php scripts/php-comments.php [path ...]
 *
 * When no paths are passed, reads file paths from stdin, one per line.
 *
 * @package wp-mem
 *
 * @return void
 */

declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

/**
 * Collect PHP files from one or more file paths in deterministic order.
 *
 * @param array<int, string> $targets Paths to PHP files.
 * @return array<int, string>
 */
function wp_mem_comments_collect_php_files( array $targets ): array {
	$files = array();
	foreach ( $targets as $target ) {
		$target = trim( $target );
		if ( '' === $target ) {
			continue;
		}
		if ( ! is_file( $target ) ) {
			fwrite( STDERR, "Path not found: {$target}\n" );
			exit( 2 );
		}
		if ( 'php' === strtolower( pathinfo( $target, PATHINFO_EXTENSION ) ) ) {
			$files[] = $target;
		}
	}

	sort( $files, SORT_STRING );
	return array_values( array_unique( $files ) );
}

/**
 * Extract comments from one PHP source string.
 *
 * @param string $source PHP source.
 * @return array<int, array{line: int, text: string, kind: string}>
 */
function wp_mem_comments_extract_from_source( string $source ): array {
	$comments = array();
	foreach ( token_get_all( $source ) as $token ) {
		if ( ! is_array( $token ) ) {
			continue;
		}
		if ( T_COMMENT !== $token[0] && T_DOC_COMMENT !== $token[0] ) {
			continue;
		}
		$comments[] = array(
			'line' => (int) $token[2],
			'text' => $token[1],
			'kind' => T_DOC_COMMENT === $token[0] ? 'doc' : 'comment',
		);
	}
	return $comments;
}

$args = array_slice( wp_mem_cli_argv(), 1 );
if ( empty( $args ) ) {
	$stdin = stream_get_contents( STDIN );
	$args  = is_string( $stdin ) ? preg_split( '/\r\n|\r|\n/', $stdin ) : array();
	if ( ! is_array( $args ) ) {
		$args = array();
	}
}

$files  = wp_mem_comments_collect_php_files( $args );
$result = array();
foreach ( $files as $file ) {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		fwrite( STDERR, "Could not read file: {$file}\n" );
		exit( 2 );
	}
	$result[ $file ] = wp_mem_comments_extract_from_source( $source );
}

echo json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
