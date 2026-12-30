#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_core_alignment_collect_php_files( array $targets ): array {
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

function wp_mem_core_alignment_token_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}

function wp_mem_core_alignment_token_line( mixed $token, int $fallback ): int {
	return is_array( $token ) ? (int) $token[2] : $fallback;
}

function wp_mem_core_alignment_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_core_alignment_prev_significant( array $tokens, int $index ): int {
	$index = $index - 1;
	while ( $index >= 0 && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		--$index;
	}
	return $index;
}

function wp_mem_core_alignment_string_value( mixed $token ): ?string {
	if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
		return null;
	}
	$raw = $token[1];
	if ( strlen( $raw ) < 2 ) {
		return null;
	}
	$quote = $raw[0];
	if ( 'b' === $quote || 'B' === $quote ) {
		$raw   = substr( $raw, 1 );
		$quote = $raw[0] ?? '';
	}
	if ( strlen( $raw ) < 2 ) {
		return null;
	}
	$inner = substr( $raw, 1, -1 );
	if ( "'" === $quote ) {
		return str_replace( array( '\\\\', '\\\'' ), array( '\\', '\'' ), $inner );
	}
	return stripcslashes( $inner );
}

function wp_mem_core_alignment_call_args( array $tokens, int $open ): array {
	$args  = array();
	$depth = 0;
	$start = $open + 1;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_core_alignment_token_text( $tokens[ $i ] );
		if ( '(' === $text || '[' === $text || '{' === $text ) {
			++$depth;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			--$depth;
			if ( 0 === $depth ) {
				$chunk = array_slice( $tokens, $start, $i - $start );
				if ( array() !== $chunk || array() !== $args ) {
					$args[] = $chunk;
				}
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

function wp_mem_core_alignment_compile_time_string( array $arg_tokens ): ?string {
	$parts = array();
	$count = count( $arg_tokens );
	$i     = 0;
	while ( $i < $count ) {
		$i = wp_mem_core_alignment_skip_ignored( $arg_tokens, $i );
		if ( $i >= $count ) {
			break;
		}
		$value = wp_mem_core_alignment_string_value( $arg_tokens[ $i ] );
		if ( null === $value ) {
			return null;
		}
		$parts[] = $value;
		$i       = wp_mem_core_alignment_skip_ignored( $arg_tokens, $i + 1 );
		if ( $i >= $count ) {
			break;
		}
		if ( '.' !== wp_mem_core_alignment_token_text( $arg_tokens[ $i ] ) ) {
			return null;
		}
		++$i;
	}
	if ( array() === $parts ) {
		return null;
	}
	return implode( '', $parts );
}

function wp_mem_core_alignment_has_delimiter_marker( string $text ): bool {
	return str_contains( $text, '<!-- wp:' ) || str_contains( $text, '<!-- /wp:' );
}

function wp_mem_core_alignment_is_complete_delimiter_literal( string $text ): bool {
	return wp_mem_core_alignment_has_delimiter_marker( $text ) && str_contains( $text, '-->' );
}

function wp_mem_core_alignment_adjacent_concat( array $tokens, int $index ): bool {
	$prev = wp_mem_core_alignment_prev_significant( $tokens, $index );
	if ( $prev >= 0 && '.' === wp_mem_core_alignment_token_text( $tokens[ $prev ] ) ) {
		return true;
	}
	$next = wp_mem_core_alignment_skip_ignored( $tokens, $index + 1 );
	return $next < count( $tokens ) && '.' === wp_mem_core_alignment_token_text( $tokens[ $next ] );
}

function wp_mem_core_alignment_lookahead_line( array $tokens, int $index, int $fallback ): int {
	$count = count( $tokens );
	for ( $i = $index; $i < $count; $i++ ) {
		if ( is_array( $tokens[ $i ] ) ) {
			return (int) $tokens[ $i ][2];
		}
	}
	return $fallback;
}

function wp_mem_core_alignment_scan_interpolated( array $tokens, int $start ): array {
	$count         = count( $tokens );
	$literal       = '';
	$interpolated  = false;
	$i             = $start + 1;
	$depth         = 0;
	$opener        = wp_mem_core_alignment_token_text( $tokens[ $start ] );
	$is_heredoc    = is_array( $tokens[ $start ] ) && T_START_HEREDOC === $tokens[ $start ][0];
	while ( $i < $count ) {
		$token = $tokens[ $i ];
		if ( $is_heredoc && is_array( $token ) && T_END_HEREDOC === $token[0] ) {
			return array( $i, $interpolated, $literal );
		}
		if ( ! $is_heredoc && '"' === $token && 0 === $depth ) {
			return array( $i, $interpolated, $literal );
		}
		if ( is_array( $token ) && T_ENCAPSED_AND_WHITESPACE === $token[0] ) {
			$literal .= $token[1];
			++$i;
			continue;
		}
		if ( is_array( $token ) && in_array( $token[0], array( T_VARIABLE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_STRING_VARNAME, T_NUM_STRING ), true ) ) {
			$interpolated = true;
			++$i;
			continue;
		}
		$text = wp_mem_core_alignment_token_text( $token );
		if ( '{' === $text || '[' === $text || '(' === $text ) {
			++$depth;
			$interpolated = true;
			++$i;
			continue;
		}
		if ( '}' === $text || ']' === $text || ')' === $text ) {
			if ( $depth > 0 ) {
				--$depth;
			}
			++$i;
			continue;
		}
		if ( '"' === $opener || $is_heredoc ) {
			$interpolated = true;
		}
		++$i;
	}
	return array( $count - 1, $interpolated, $literal );
}

function wp_mem_core_alignment_relative( string $file, string $root ): string {
	$real_file = realpath( $file );
	$real_root = realpath( $root );
	if ( false !== $real_file && false !== $real_root && str_starts_with( $real_file, $real_root . DIRECTORY_SEPARATOR ) ) {
		return str_replace( DIRECTORY_SEPARATOR, '/', substr( $real_file, strlen( $real_root ) + 1 ) );
	}
	return $file;
}

function wp_mem_core_alignment_scan_file( string $file ): array {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		return array(
			'slugs'      => array(),
			'delimiters' => array(
				array(
					'line'    => 1,
					'message' => 'Could not read file.',
				),
			),
		);
	}

	$tokens     = token_get_all( $source );
	$count      = count( $tokens );
	$slugs      = array();
	$delimiters = array();
	$line       = 1;

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[ $i ];
		if ( is_array( $token ) ) {
			$line = (int) $token[2];
		}

		if ( '"' === $token || ( is_array( $token ) && T_START_HEREDOC === $token[0] ) ) {
			$open_line = wp_mem_core_alignment_lookahead_line( $tokens, $i, $line );
			$scan      = wp_mem_core_alignment_scan_interpolated( $tokens, $i );
			if ( $scan[1] && wp_mem_core_alignment_has_delimiter_marker( $scan[2] ) ) {
				$delimiters[] = array(
					'line'    => $open_line,
					'message' => 'Construct Gutenberg block markup with serialize_block() instead of interpolating block delimiters.',
				);
			}
			$i = $scan[0];
			continue;
		}

		$string_value = wp_mem_core_alignment_string_value( $token );
		if (
			null !== $string_value
			&& wp_mem_core_alignment_has_delimiter_marker( $string_value )
			&& ! wp_mem_core_alignment_is_complete_delimiter_literal( $string_value )
			&& wp_mem_core_alignment_adjacent_concat( $tokens, $i )
		) {
			$delimiters[] = array(
				'line'    => wp_mem_core_alignment_token_line( $token, $line ),
				'message' => 'Construct Gutenberg block markup with serialize_block() instead of assembling block delimiter fragments.',
			);
		}

		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
			continue;
		}

		$name = ltrim( $token[1], '\\' );
		$open = wp_mem_core_alignment_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== $tokens[ $open ] ) {
			continue;
		}
		$prev = wp_mem_core_alignment_prev_significant( $tokens, $i );
		if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_FUNCTION === $tokens[ $prev ][0] ) {
			continue;
		}

		if ( 'register_post_type' !== $name ) {
			continue;
		}
		$args = wp_mem_core_alignment_call_args( $tokens, $open );
		$slug = wp_mem_core_alignment_compile_time_string( $args[0] ?? array() );
		if ( null === $slug ) {
			$slugs[] = array(
				'line' => $line,
				'slug' => '',
			);
			continue;
		}
		$slugs[] = array(
			'line' => $line,
			'slug' => $slug,
		);
	}

	return array(
		'slugs'      => $slugs,
		'delimiters' => $delimiters,
	);
}

$root         = dirname( __DIR__ );
$target_paths = array_slice( wp_mem_cli_argv(), 1 );
if ( empty( $target_paths ) ) {
	$target_paths = array( $root . '/includes' );
}

$files      = wp_mem_core_alignment_collect_php_files( $target_paths );
$violations = array();
$slug_hits  = array();

foreach ( $files as $file ) {
	$display = wp_mem_core_alignment_relative( $file, $root );
	$scan    = wp_mem_core_alignment_scan_file( $file );
	foreach ( $scan['delimiters'] as $hit ) {
		$violations[] = sprintf( '%s:%d: %s', $display, $hit['line'], $hit['message'] );
	}
	foreach ( $scan['slugs'] as $hit ) {
		if ( '' === $hit['slug'] ) {
			$violations[] = sprintf(
				'%s:%d: register_post_type() slug must be a compile-time string so duplicate registrations can be detected.',
				$display,
				$hit['line']
			);
			continue;
		}
		$slug_hits[ $hit['slug'] ][] = array(
			'file' => $display,
			'line' => $hit['line'],
		);
	}
}

foreach ( $slug_hits as $slug => $hits ) {
	if ( count( $hits ) < 2 ) {
		continue;
	}
	foreach ( $hits as $hit ) {
		$violations[] = sprintf(
			'%s:%d: register_post_type( \'%s\' ) is registered more than once; keep a single register_post_type() definition.',
			$hit['file'],
			$hit['line'],
			$slug
		);
	}
}

if ( ! empty( $violations ) ) {
	foreach ( $violations as $violation ) {
		fwrite( STDERR, $violation . "\n" );
	}
	fwrite( STDERR, "Core alignment lint failed. Register each post type once and serialize blocks with serialize_block().\n" );
	exit( 1 );
}

fwrite( STDOUT, 'Core alignment lint passed (' . count( $files ) . " files).\n" );
exit( 0 );
