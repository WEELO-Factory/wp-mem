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

function wp_mem_read_helpers_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_read_helpers_token_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}

function wp_mem_read_helpers_string_value( mixed $token ): ?string {
	if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
		return null;
	}
	$raw = $token[1];
	if ( strlen( $raw ) < 2 ) {
		return null;
	}
	return stripcslashes( substr( $raw, 1, -1 ) );
}

function wp_mem_read_helpers_call_args( array $tokens, int $open ): array {
	$args  = array();
	$depth = 0;
	$start = $open + 1;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_read_helpers_token_text( $tokens[ $i ] );
		if ( '(' === $text || '[' === $text || '{' === $text ) {
			++$depth;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			--$depth;
			if ( 0 === $depth ) {
				$args[] = array_slice( $tokens, $start, $i - $start );
				return $args;
			}
			continue;
		}
		if ( ',' === $text && 1 === $depth ) {
			$args[] = array_slice( $tokens, $start, $i - $start );
			$start  = $i + 1;
		}
	}
	return $args;
}

function wp_mem_read_helpers_arg_string( array $arg_tokens ): ?string {
	foreach ( $arg_tokens as $token ) {
		if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return wp_mem_read_helpers_string_value( $token );
	}
	return null;
}

function wp_mem_read_helpers_is_read_cap( ?string $cap ): bool {
	return in_array( $cap, array( 'read_post', 'read_private_pages', 'read_private_posts' ), true );
}

function wp_mem_read_helpers_is_read_level( ?string $level, bool $missing_ok ): bool {
	if ( null === $level ) {
		return $missing_ok;
	}
	return 'read' === $level;
}

function wp_mem_read_helpers_relative( string $file, string $root ): string {
	$real_file = realpath( $file );
	$real_root = realpath( $root );
	if ( false !== $real_file && false !== $real_root && str_starts_with( $real_file, $real_root . DIRECTORY_SEPARATOR ) ) {
		return str_replace( DIRECTORY_SEPARATOR, '/', substr( $real_file, strlen( $real_root ) + 1 ) );
	}
	return $file;
}

function wp_mem_read_helpers_scan_file( string $file ): array {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		return array(
			'names'      => array(
				array(
					'line' => 1,
					'name' => '',
				),
			),
			'primitives' => array(),
			'zero_args'  => array(),
		);
	}
	$tokens     = token_get_all( $source );
	$count      = count( $tokens );
	$names      = array();
	$primitives = array();
	$pattern    = '/^wp_mem_.+_can_read_(page|document|post|target|source_page)$/';

	for ( $i = 0; $i < $count; $i++ ) {
		if ( is_array( $tokens[ $i ] ) && T_FUNCTION === $tokens[ $i ][0] ) {
			$line = (int) $tokens[ $i ][2];
			$j    = wp_mem_read_helpers_skip_ignored( $tokens, $i + 1 );
			if ( $j < $count && '&' === $tokens[ $j ] ) {
				$j = wp_mem_read_helpers_skip_ignored( $tokens, $j + 1 );
			}
			if ( $j < $count && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] && 1 === preg_match( $pattern, $tokens[ $j ][1] ) ) {
				$names[] = array(
					'line' => $line,
					'name' => $tokens[ $j ][1],
				);
			}
		}

		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] ) {
			continue;
		}
		$name = $tokens[ $i ][1];
		$open = wp_mem_read_helpers_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== $tokens[ $open ] ) {
			continue;
		}
		$prev = $i - 1;
		while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			--$prev;
		}
		if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_FUNCTION === $tokens[ $prev ][0] ) {
			continue;
		}

		$args = wp_mem_read_helpers_call_args( $tokens, $open );
		$hit  = false;
		if ( 'current_user_can' === $name ) {
			$hit = wp_mem_read_helpers_is_read_cap( wp_mem_read_helpers_arg_string( $args[0] ?? array() ) );
		} elseif ( 'user_can' === $name ) {
			$hit = wp_mem_read_helpers_is_read_cap( wp_mem_read_helpers_arg_string( $args[1] ?? array() ) );
		} elseif ( in_array( $name, array( 'post_password_required', 'wp_mem_record_has_parent_access' ), true ) ) {
			$hit = true;
		} elseif ( in_array( $name, array( 'wp_mem_sharing_can', 'wp_mem_document_has_sharing_grant', 'wp_mem_databases_sharing_allows', 'wp_mem_transfer_sharing_can' ), true ) ) {
			$level_index = 'wp_mem_sharing_can' === $name ? 1 : 1;
			$missing     = ! isset( $args[ $level_index ] ) || '' === trim( implode( '', array_map( 'wp_mem_read_helpers_token_text', $args[ $level_index ] ) ) );
			$hit         = wp_mem_read_helpers_is_read_level( wp_mem_read_helpers_arg_string( $args[ $level_index ] ?? array() ), $missing );
		}
		if ( $hit ) {
			$primitives[] = array(
				'line' => (int) $tokens[ $i ][2],
				'name' => $name,
			);
		}
	}

	$zero_args = array();
	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 'wp_mem_permissions_can_read_document' !== $tokens[ $i ][1] ) {
			continue;
		}
		$open = wp_mem_read_helpers_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== $tokens[ $open ] ) {
			continue;
		}
		$prev = $i - 1;
		while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			--$prev;
		}
		if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_FUNCTION === $tokens[ $prev ][0] ) {
			continue;
		}
		$args = wp_mem_read_helpers_call_args( $tokens, $open );
		if ( ! isset( $args[1] ) ) {
			continue;
		}
		$arg_text = '';
		foreach ( $args[1] as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$arg_text .= wp_mem_read_helpers_token_text( $token );
		}
		if ( '0' === $arg_text ) {
			$zero_args[] = array(
				'line' => (int) $tokens[ $i ][2],
			);
		}
	}

	return array(
		'names'      => $names,
		'primitives' => $primitives,
		'zero_args'  => $zero_args,
	);
}

$root         = dirname( __DIR__ );
$target_paths = array_slice( wp_mem_cli_argv(), 1 );
$explicit     = ! empty( $target_paths );
if ( ! $explicit ) {
	$target_paths = array(
		$root . '/wp-mem.php',
		$root . '/includes',
		$root . '/scripts',
		$root . '/tests',
	);
}

$files          = wp_mem_read_helpers_collect_php_files( $target_paths );
$allowed        = realpath( $root . '/includes/permissions.php' );
$baseline_path  = $root . '/tests/support/read-primitives-baseline.json';
$baseline       = is_file( $baseline_path ) ? json_decode( (string) file_get_contents( $baseline_path ), true ) : array();
if ( ! is_array( $baseline ) ) {
	fwrite( STDERR, "Invalid read-primitives baseline.\n" );
	exit( 2 );
}
$zero_baseline_path = $root . '/tests/support/read-user-zero-baseline.json';
$zero_baseline      = is_file( $zero_baseline_path ) ? json_decode( (string) file_get_contents( $zero_baseline_path ), true ) : array();
if ( ! is_array( $zero_baseline ) ) {
	fwrite( STDERR, "Invalid read-user-zero baseline.\n" );
	exit( 2 );
}

$violations  = array();
$counts      = array();
$zero_counts = array();
foreach ( $files as $file ) {
	$real = realpath( $file );
	if ( false !== $allowed && false !== $real && $real === $allowed ) {
		continue;
	}
	$scan    = wp_mem_read_helpers_scan_file( $file );
	$display = wp_mem_read_helpers_relative( $file, $root );
	$zero_count = count( $scan['zero_args'] );
	if ( $zero_count > 0 ) {
		$zero_counts[ $display ] = $zero_count;
	}
	$zero_allowed = (int) ( $zero_baseline[ $display ] ?? 0 );
	if ( $zero_count > $zero_allowed ) {
		foreach ( $scan['zero_args'] as $zero_hit ) {
			$violations[] = sprintf(
				'%s:%d: wp_mem_permissions_can_read_document() literal 0 means anonymous; pass null for the current user.',
				$display,
				$zero_hit['line']
			);
		}
	}
	foreach ( $scan['names'] as $name_hit ) {
		$violations[] = sprintf(
			'%s:%d: duplicate read helper %s(); use wp_mem_permissions_can_read_document() instead.',
			$display,
			$name_hit['line'],
			$name_hit['name']
		);
	}

	$in_includes = str_starts_with( $display, 'includes/' ) || 'wp-mem.php' === $display;
	if ( ! $in_includes && ! $explicit ) {
		continue;
	}
	$count = count( $scan['primitives'] );
	if ( $in_includes ) {
		$counts[ $display ] = $count;
	}
	$allowed_count = $explicit && ! $in_includes ? 0 : (int) ( $baseline[ $display ] ?? 0 );
	if ( $count > $allowed_count ) {
		foreach ( $scan['primitives'] as $primitive ) {
			$violations[] = sprintf(
				'%s:%d: document read primitive %s(); use wp_mem_permissions_can_read_document() instead.',
				$display,
				$primitive['line'],
				$primitive['name']
			);
		}
	}
}

if ( ! $explicit ) {
	$fileset = array_unique( array_merge( array_keys( $counts ), array_keys( $baseline ) ) );
	sort( $fileset, SORT_STRING );
	foreach ( $fileset as $display ) {
		$count   = (int) ( $counts[ $display ] ?? 0 );
		$allowed_count = (int) ( $baseline[ $display ] ?? 0 );
		if ( $count < $allowed_count ) {
			$violations[] = sprintf(
				'%s: document read primitives dropped from %d to %d; lower the baseline in tests/support/read-primitives-baseline.json. Use wp_mem_permissions_can_read_document().',
				$display,
				$allowed_count,
				$count
			);
		}
	}
	$zero_fileset = array_unique( array_merge( array_keys( $zero_counts ), array_keys( $zero_baseline ) ) );
	sort( $zero_fileset, SORT_STRING );
	foreach ( $zero_fileset as $display ) {
		$zero_count   = (int) ( $zero_counts[ $display ] ?? 0 );
		$zero_allowed = (int) ( $zero_baseline[ $display ] ?? 0 );
		if ( $zero_count < $zero_allowed ) {
			$violations[] = sprintf(
				'%s: anonymous literal-0 read checks dropped from %d to %d; lower the baseline in tests/support/read-user-zero-baseline.json.',
				$display,
				$zero_allowed,
				$zero_count
			);
		}
	}
}

if ( ! empty( $violations ) ) {
	foreach ( $violations as $violation ) {
		fwrite( STDERR, $violation . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, 'Duplicate read-helper check passed (' . count( $files ) . " files).\n" );
exit( 0 );
