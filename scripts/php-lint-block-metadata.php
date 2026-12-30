#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_block_metadata_collect_php_files( array $targets ): array {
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

function wp_mem_block_metadata_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_block_metadata_token_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}

function wp_mem_block_metadata_token_id( mixed $token ): ?int {
	return is_array( $token ) ? (int) $token[0] : null;
}

function wp_mem_block_metadata_token_line( mixed $token, int $fallback = 1 ): int {
	return is_array( $token ) ? (int) $token[2] : $fallback;
}

function wp_mem_block_metadata_string_value( mixed $token ): ?string {
	if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
		return null;
	}
	$raw = $token[1];
	if ( strlen( $raw ) < 2 ) {
		return null;
	}
	return stripcslashes( substr( $raw, 1, -1 ) );
}

function wp_mem_block_metadata_relative( string $file, string $root ): string {
	$real_file = realpath( $file );
	$real_root = realpath( $root );
	if ( false !== $real_file && false !== $real_root && str_starts_with( $real_file, $real_root . DIRECTORY_SEPARATOR ) ) {
		return str_replace( DIRECTORY_SEPARATOR, '/', substr( $real_file, strlen( $real_root ) + 1 ) );
	}
	return $file;
}

function wp_mem_block_metadata_is_block_name( string $value ): bool {
	return 1 === preg_match( '/^[a-z0-9_-]+\/[a-z0-9_-]+$/', $value );
}

function wp_mem_block_metadata_call_args( array $tokens, int $open ): array {
	$args  = array();
	$depth = 0;
	$start = $open + 1;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_block_metadata_token_text( $tokens[ $i ] );
		if ( '(' === $text || '[' === $text || '{' === $text ) {
			++$depth;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			--$depth;
			if ( 0 === $depth ) {
				$slice = array_slice( $tokens, $start, $i - $start );
				if ( array() !== $slice || array() !== $args ) {
					$args[] = $slice;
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

function wp_mem_block_metadata_significant( array $tokens ): array {
	$out = array();
	foreach ( $tokens as $token ) {
		if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$out[] = $token;
	}
	return $out;
}

function wp_mem_block_metadata_concat_strings( array $tokens ): ?string {
	$significant = wp_mem_block_metadata_significant( $tokens );
	if ( array() === $significant ) {
		return null;
	}
	$parts = array();
	$expect_string = true;
	foreach ( $significant as $token ) {
		if ( $expect_string ) {
			$value = wp_mem_block_metadata_string_value( $token );
			if ( null === $value ) {
				return null;
			}
			$parts[]       = $value;
			$expect_string = false;
			continue;
		}
		if ( '.' !== wp_mem_block_metadata_token_text( $token ) ) {
			return null;
		}
		$expect_string = true;
	}
	if ( $expect_string ) {
		return null;
	}
	return implode( '', $parts );
}

function wp_mem_block_metadata_first_strings( array $tokens ): array {
	$values = array();
	foreach ( $tokens as $token ) {
		$value = wp_mem_block_metadata_string_value( $token );
		if ( null !== $value ) {
			$values[] = $value;
		}
	}
	return $values;
}

function wp_mem_block_metadata_is_path_argument( array $tokens ): bool {
	$significant = wp_mem_block_metadata_significant( $tokens );
	if ( array() === $significant ) {
		return false;
	}

	$concat = wp_mem_block_metadata_concat_strings( $tokens );
	if ( null !== $concat ) {
		if ( wp_mem_block_metadata_is_block_name( $concat ) ) {
			return false;
		}
		return str_ends_with( $concat, 'block.json' ) || str_contains( $concat, '/' ) || str_contains( $concat, '\\' );
	}

	$has_dir_marker = false;
	$has_path_piece = false;
	foreach ( $significant as $token ) {
		$id   = wp_mem_block_metadata_token_id( $token );
		$text = wp_mem_block_metadata_token_text( $token );
		if ( T_DIR === $id ) {
			$has_dir_marker = true;
		}
		if ( T_STRING === $id && ( str_ends_with( $text, '_DIR' ) || in_array( $text, array( 'plugin_dir_path', 'plugin_dir_url' ), true ) ) ) {
			$has_dir_marker = true;
		}
		$value = wp_mem_block_metadata_string_value( $token );
		if ( null === $value ) {
			continue;
		}
		if ( str_ends_with( $value, 'block.json' ) || str_contains( $value, '/' ) || str_contains( $value, '\\' ) ) {
			$has_path_piece = true;
		}
	}

	return $has_path_piece || $has_dir_marker;
}

function wp_mem_block_metadata_array_has_key( array $tokens, string $wanted ): bool {
	$significant = wp_mem_block_metadata_significant( $tokens );
	$count       = count( $significant );
	if ( 0 === $count ) {
		return false;
	}

	$start = 0;
	$first = wp_mem_block_metadata_token_text( $significant[0] );
	$id    = wp_mem_block_metadata_token_id( $significant[0] );
	if ( '[' === $first ) {
		$start = 1;
	} elseif ( T_ARRAY === $id ) {
		$start = 1;
		if ( $start < $count && '(' === wp_mem_block_metadata_token_text( $significant[ $start ] ) ) {
			++$start;
		}
	} else {
		return false;
	}

	$depth = 0;
	for ( $i = $start; $i < $count; $i++ ) {
		$text = wp_mem_block_metadata_token_text( $significant[ $i ] );
		if ( '(' === $text || '[' === $text || '{' === $text ) {
			++$depth;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			--$depth;
			continue;
		}
		if ( 0 !== $depth ) {
			continue;
		}
		$key = wp_mem_block_metadata_string_value( $significant[ $i ] );
		if ( null === $key ) {
			continue;
		}
		$next = $i + 1;
		if ( $next < $count && T_DOUBLE_ARROW === wp_mem_block_metadata_token_id( $significant[ $next ] ) && $wanted === $key ) {
			return true;
		}
	}

	return false;
}

function wp_mem_block_metadata_variable_name( array $tokens ): ?string {
	$significant = wp_mem_block_metadata_significant( $tokens );
	if ( 1 !== count( $significant ) ) {
		return null;
	}
	if ( T_VARIABLE !== wp_mem_block_metadata_token_id( $significant[0] ) ) {
		return null;
	}
	return wp_mem_block_metadata_token_text( $significant[0] );
}

function wp_mem_block_metadata_assigned_arrays( array $tokens ): array {
	$assigned = array();
	$count    = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		if ( T_VARIABLE !== wp_mem_block_metadata_token_id( $tokens[ $i ] ) ) {
			continue;
		}
		$name = wp_mem_block_metadata_token_text( $tokens[ $i ] );
		$eq   = wp_mem_block_metadata_skip_ignored( $tokens, $i + 1 );
		if ( $eq >= $count || '=' !== wp_mem_block_metadata_token_text( $tokens[ $eq ] ) ) {
			continue;
		}
		$rhs = wp_mem_block_metadata_skip_ignored( $tokens, $eq + 1 );
		if ( $rhs >= $count ) {
			continue;
		}
		$rhs_text = wp_mem_block_metadata_token_text( $tokens[ $rhs ] );
		$rhs_id   = wp_mem_block_metadata_token_id( $tokens[ $rhs ] );
		if ( '[' !== $rhs_text && T_ARRAY !== $rhs_id ) {
			continue;
		}
		$depth = 0;
		$end   = $rhs;
		for ( $j = $rhs; $j < $count; $j++ ) {
			$text = wp_mem_block_metadata_token_text( $tokens[ $j ] );
			if ( '(' === $text || '[' === $text || '{' === $text ) {
				++$depth;
			} elseif ( ')' === $text || ']' === $text || '}' === $text ) {
				--$depth;
				if ( 0 === $depth ) {
					$end = $j;
					break;
				}
			}
		}
		$assigned[ $name ][] = array_slice( $tokens, $rhs, $end - $rhs + 1 );
	}
	return $assigned;
}

function wp_mem_block_metadata_previous_significant( array $tokens, int $index ): int {
	$prev = $index - 1;
	while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		--$prev;
	}
	return $prev;
}

function wp_mem_block_metadata_collect_aliases( array $tokens ): array {
	$aliases = array(
		'register_block_type' => true,
	);
	$count   = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		if ( T_USE !== wp_mem_block_metadata_token_id( $tokens[ $i ] ) ) {
			continue;
		}
		$j = wp_mem_block_metadata_skip_ignored( $tokens, $i + 1 );
		if ( $j >= $count || T_FUNCTION !== wp_mem_block_metadata_token_id( $tokens[ $j ] ) ) {
			continue;
		}
		$j = wp_mem_block_metadata_skip_ignored( $tokens, $j + 1 );
		if ( $j < $count && T_NS_SEPARATOR === wp_mem_block_metadata_token_id( $tokens[ $j ] ) ) {
			$j = wp_mem_block_metadata_skip_ignored( $tokens, $j + 1 );
		}
		if ( $j >= $count || T_STRING !== wp_mem_block_metadata_token_id( $tokens[ $j ] ) ) {
			continue;
		}
		if ( 'register_block_type' !== strtolower( wp_mem_block_metadata_token_text( $tokens[ $j ] ) ) ) {
			continue;
		}
		$alias = 'register_block_type';
		$k     = wp_mem_block_metadata_skip_ignored( $tokens, $j + 1 );
		if ( $k < $count && T_AS === wp_mem_block_metadata_token_id( $tokens[ $k ] ) ) {
			$k = wp_mem_block_metadata_skip_ignored( $tokens, $k + 1 );
			if ( $k < $count && T_STRING === wp_mem_block_metadata_token_id( $tokens[ $k ] ) ) {
				$alias = strtolower( wp_mem_block_metadata_token_text( $tokens[ $k ] ) );
			}
		}
		$aliases[ $alias ] = true;
	}

	for ( $i = 0; $i < $count; $i++ ) {
		if ( T_VARIABLE !== wp_mem_block_metadata_token_id( $tokens[ $i ] ) ) {
			continue;
		}
		$eq = wp_mem_block_metadata_skip_ignored( $tokens, $i + 1 );
		if ( $eq >= $count || '=' !== wp_mem_block_metadata_token_text( $tokens[ $eq ] ) ) {
			continue;
		}
		$rhs = wp_mem_block_metadata_skip_ignored( $tokens, $eq + 1 );
		$val = wp_mem_block_metadata_string_value( $tokens[ $rhs ] ?? null );
		if ( null !== $val && 'register_block_type' === strtolower( $val ) ) {
			$aliases[ wp_mem_block_metadata_token_text( $tokens[ $i ] ) ] = true;
		}
	}

	return $aliases;
}

function wp_mem_block_metadata_scan_file( string $file ): array {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		return array(
			array(
				'line'    => 1,
				'message' => 'Could not read file.',
			),
		);
	}

	$tokens   = token_get_all( $source );
	$count    = count( $tokens );
	$aliases  = wp_mem_block_metadata_collect_aliases( $tokens );
	$assigned = wp_mem_block_metadata_assigned_arrays( $tokens );
	$hits     = array();

	for ( $i = 0; $i < $count; $i++ ) {
		$id   = wp_mem_block_metadata_token_id( $tokens[ $i ] );
		$text = wp_mem_block_metadata_token_text( $tokens[ $i ] );
		$name = null;

		if ( T_STRING === $id || T_VARIABLE === $id ) {
			$candidate = T_STRING === $id ? strtolower( $text ) : $text;
			if ( isset( $aliases[ $candidate ] ) ) {
				$name = $candidate;
			}
		} elseif ( in_array( $id, array( T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NAME_RELATIVE ), true ) ) {
			$normalized = strtolower( ltrim( $text, '\\' ) );
			if ( str_starts_with( $normalized, 'namespace\\' ) ) {
				$normalized = substr( $normalized, strlen( 'namespace\\' ) );
			}
			if ( isset( $aliases[ $normalized ] ) || 'register_block_type' === $normalized ) {
				$name = 'register_block_type';
			}
		}

		if ( null === $name ) {
			continue;
		}

		$prev = wp_mem_block_metadata_previous_significant( $tokens, $i );
		if ( $prev >= 0 ) {
			$prev_id = wp_mem_block_metadata_token_id( $tokens[ $prev ] );
			if ( in_array( $prev_id, array( T_FUNCTION, T_AS, T_USE, T_NS_SEPARATOR, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
				continue;
			}
		}

		$open = wp_mem_block_metadata_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== wp_mem_block_metadata_token_text( $tokens[ $open ] ) ) {
			continue;
		}

		$args = wp_mem_block_metadata_call_args( $tokens, $open );
		$line = wp_mem_block_metadata_token_line( $tokens[ $i ] );

		if ( in_array( $name, array( 'call_user_func', 'call_user_func_array' ), true ) ) {
			continue;
		}

		$first  = $args[0] ?? array();
		$second = $args[1] ?? array();
		$concat = wp_mem_block_metadata_concat_strings( $first );
		$is_name = ( null !== $concat && wp_mem_block_metadata_is_block_name( $concat ) );
		if ( ! $is_name && null === $concat ) {
			foreach ( wp_mem_block_metadata_first_strings( $first ) as $piece ) {
				if ( str_starts_with( $piece, 'wp-mem/' ) ) {
					$is_name = true;
					break;
				}
			}
		}

		if ( $is_name || ! wp_mem_block_metadata_is_path_argument( $first ) ) {
			$hits[] = array(
				'line'    => $line,
				'message' => 'register_block_type() must receive a block.json directory or file path instead of a hardcoded block name.',
			);
		}

		$has_attributes = wp_mem_block_metadata_array_has_key( $second, 'attributes' );
		$var_name       = wp_mem_block_metadata_variable_name( $second );
		if ( ! $has_attributes && null !== $var_name && isset( $assigned[ $var_name ] ) ) {
			foreach ( $assigned[ $var_name ] as $array_tokens ) {
				if ( wp_mem_block_metadata_array_has_key( $array_tokens, 'attributes' ) ) {
					$has_attributes = true;
					break;
				}
			}
		}
		if ( $has_attributes ) {
			$hits[] = array(
				'line'    => $line,
				'message' => 'register_block_type() must not pass an inline attributes array; declare attributes in block.json.',
			);
		}
	}

	for ( $i = 0; $i < $count; $i++ ) {
		if ( T_STRING !== wp_mem_block_metadata_token_id( $tokens[ $i ] ) ) {
			continue;
		}
		$fn = strtolower( wp_mem_block_metadata_token_text( $tokens[ $i ] ) );
		if ( ! in_array( $fn, array( 'call_user_func', 'call_user_func_array' ), true ) ) {
			continue;
		}
		$prev = wp_mem_block_metadata_previous_significant( $tokens, $i );
		if ( $prev >= 0 && T_FUNCTION === wp_mem_block_metadata_token_id( $tokens[ $prev ] ) ) {
			continue;
		}
		$open = wp_mem_block_metadata_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== wp_mem_block_metadata_token_text( $tokens[ $open ] ) ) {
			continue;
		}
		$args  = wp_mem_block_metadata_call_args( $tokens, $open );
		$first = wp_mem_block_metadata_concat_strings( $args[0] ?? array() );
		if ( null === $first || 'register_block_type' !== strtolower( $first ) ) {
			continue;
		}
		$line        = wp_mem_block_metadata_token_line( $tokens[ $i ] );
		$target      = $args[1] ?? array();
		$target_name = wp_mem_block_metadata_concat_strings( $target );
		$is_name     = ( null !== $target_name && wp_mem_block_metadata_is_block_name( $target_name ) );
		if ( ! $is_name && null === $target_name ) {
			foreach ( wp_mem_block_metadata_first_strings( $target ) as $piece ) {
				if ( str_starts_with( $piece, 'wp-mem/' ) ) {
					$is_name = true;
					break;
				}
			}
		}
		if ( $is_name || ! wp_mem_block_metadata_is_path_argument( $target ) ) {
			$hits[] = array(
				'line'    => $line,
				'message' => 'register_block_type() must receive a block.json directory or file path instead of a hardcoded block name.',
			);
		}
		$settings = $args[2] ?? array();
		if ( 'call_user_func_array' === $fn ) {
			$settings = $args[1] ?? array();
			if ( wp_mem_block_metadata_array_has_key( $settings, 'attributes' ) ) {
				$hits[] = array(
					'line'    => $line,
					'message' => 'register_block_type() must not pass an inline attributes array; declare attributes in block.json.',
				);
			}
			continue;
		}
		if ( wp_mem_block_metadata_array_has_key( $settings, 'attributes' ) ) {
			$hits[] = array(
				'line'    => $line,
				'message' => 'register_block_type() must not pass an inline attributes array; declare attributes in block.json.',
			);
		}
	}

	return $hits;
}

$args = array_slice( wp_mem_cli_argv(), 1 );
$root = dirname( __DIR__ );
$paths = array() === $args ? array( $root . '/includes' ) : $args;
$files = wp_mem_block_metadata_collect_php_files( $paths );
$violations = array();

foreach ( $files as $file ) {
	$display = wp_mem_block_metadata_relative( $file, $root );
	foreach ( wp_mem_block_metadata_scan_file( $file ) as $hit ) {
		$violations[] = sprintf( '%s:%d: %s', $display, $hit['line'], $hit['message'] );
	}
}

if ( ! empty( $violations ) ) {
	foreach ( $violations as $violation ) {
		fwrite( STDERR, $violation . "\n" );
	}
	fwrite( STDERR, "Block metadata lint failed. Register blocks from block.json with register_block_type( \$path ).\n" );
	exit( 1 );
}

fwrite( STDOUT, 'Block metadata lint passed (' . count( $files ) . " files).\n" );
exit( 0 );
