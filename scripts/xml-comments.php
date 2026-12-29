#!/usr/bin/env php
<?php
/**
 * Extract XML comments with DOMDocument so comment markers inside attributes and text are ignored.
 *
 * Usage:
 *   php scripts/xml-comments.php [path ...]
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
 * Collect XML files from one or more file paths in deterministic order.
 *
 * @param array<int, string> $targets Paths to XML files.
 * @return array<int, string>
 */
function wp_mem_xml_comments_collect_files( array $targets ): array {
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
		$name = strtolower( basename( $target ) );
		if ( str_ends_with( $name, '.xml' ) || str_ends_with( $name, '.xml.dist' ) ) {
			$files[] = $target;
		}
	}

	sort( $files, SORT_STRING );
	return array_values( array_unique( $files ) );
}

/**
 * Extract comments from one XML source string.
 *
 * @param string $source XML source.
 * @return array<int, array{line: int, text: string, kind: string}>
 */
function wp_mem_xml_comments_extract_from_source( string $source ): array {
	$previous = libxml_use_internal_errors( true );
	$document = new DOMDocument();
	$loaded   = $document->loadXML( $source, LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	if ( ! $loaded ) {
		fwrite( STDERR, "Could not parse XML comments.\n" );
		exit( 2 );
	}

	$xpath    = new DOMXPath( $document );
	$comments = array();
	$nodes    = $xpath->query( '//comment()' );
	if ( false === $nodes ) {
		return $comments;
	}

	$offset = 0;
	foreach ( $nodes as $node ) {
		$text  = '<!--' . $node->nodeValue . '-->';
		$found = strpos( $source, $text, $offset );
		if ( false === $found ) {
			$found = strpos( $source, $text );
		}
		$line = 1;
		if ( false !== $found ) {
			$line   = substr_count( substr( $source, 0, $found ), "\n" ) + 1;
			$offset = $found + strlen( $text );
		}
		$comments[] = array(
			'line' => $line,
			'text' => $text,
			'kind' => 'comment',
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

$files  = wp_mem_xml_comments_collect_files( $args );
$result = array();
foreach ( $files as $file ) {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		fwrite( STDERR, "Could not read file: {$file}\n" );
		exit( 2 );
	}
	$result[ $file ] = wp_mem_xml_comments_extract_from_source( $source );
}

echo json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
