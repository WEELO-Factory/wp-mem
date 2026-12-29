#!/usr/bin/env php
<?php

declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_read_helpers_collect_php_files( array $targets ): array {
	$files = array();
	foreach ( $targets as $target ) {
		if ( is_file( $target ) ) {
			if ( 'php' === strtolower( pathinfo( $target, PATHINFO_EXTENSION ) ) ) {
				$files[] = $target;
			}
			continue;
		}
		if ( ! is_dir( $target ) ) {
			fwrite( STDERR, "Path not found: {$target}\n" );
			exit( 2 );
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $target, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $info ) {
			if ( $info->isFile() && 'php' === strtolower( $info->getExtension() ) ) {
				$files[] = $info->getPathname();
			}
		}
	}
	sort( $files, SORT_STRING );
	return array_values( array_unique( $files ) );
}

function wp_mem_read_helpers_violations( array $files, string $root ): array {
	$violations = array();
	$pattern    = '/^wp_mem_.+_can_read_(page|document|post|target|source_page)$/';
	$allowed    = realpath( $root . '/includes/permissions.php' );

	foreach ( $files as $file ) {
		$real = realpath( $file );
		if ( false !== $allowed && false !== $real && $real === $allowed ) {
			continue;
		}
		$source = file_get_contents( $file );
		if ( false === $source ) {
			$violations[] = array(
				'file' => $file,
				'line' => 1,
				'name' => '',
			);
			continue;
		}
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
				continue;
			}
			$line = (int) $tokens[ $i ][2];
			$j    = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				++$j;
			}
			if ( $j < $count && '&' === $tokens[ $j ] ) {
				++$j;
				while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
					++$j;
				}
			}
			if ( $j >= $count || ! is_array( $tokens[ $j ] ) || T_STRING !== $tokens[ $j ][0] ) {
				continue;
			}
			$name = $tokens[ $j ][1];
			if ( 1 === preg_match( $pattern, $name ) ) {
				$violations[] = array(
					'file' => $file,
					'line' => $line,
					'name' => $name,
				);
			}
		}
	}

	return $violations;
}

$root         = dirname( __DIR__ );
$target_paths = array_slice( wp_mem_cli_argv(), 1 );
if ( empty( $target_paths ) ) {
	$target_paths = array(
		$root . '/wp-mem.php',
		$root . '/includes',
		$root . '/scripts',
		$root . '/tests',
	);
}

$files      = wp_mem_read_helpers_collect_php_files( $target_paths );
$violations = wp_mem_read_helpers_violations( $files, $root );
if ( ! empty( $violations ) ) {
	foreach ( $violations as $violation ) {
		$display = str_starts_with( $violation['file'], $root . '/' )
			? substr( $violation['file'], strlen( $root ) + 1 )
			: $violation['file'];
		fwrite(
			STDERR,
			sprintf(
				"%s:%d: duplicate read helper %s(); use wp_mem_permissions_can_read_document() instead.\n",
				$display,
				$violation['line'],
				$violation['name']
			)
		);
	}
	exit( 1 );
}

fwrite( STDOUT, 'Duplicate read-helper check passed (' . count( $files ) . " files).\n" );
exit( 0 );
