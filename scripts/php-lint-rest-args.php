#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_rest_args_collect_php_files( array $targets ): array {
	$files = array();
	foreach ( $targets as $target ) {
		$target = trim( (string) $target );
		if ( '' === $target ) {
			continue;
		}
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

function wp_mem_rest_args_token_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}

function wp_mem_rest_args_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_rest_args_string_value( mixed $token ): ?string {
	if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
		return null;
	}
	$raw = $token[1];
	if ( strlen( $raw ) < 2 ) {
		return null;
	}
	$quote = $raw[0];
	$inner = substr( $raw, 1, -1 );
	if ( "'" === $quote ) {
		return str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner );
	}
	return stripcslashes( $inner );
}

function wp_mem_rest_args_call_arguments( array $tokens, int $open ): array {
	$args  = array();
	$depth = 0;
	$start = $open + 1;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_rest_args_token_text( $tokens[ $i ] );
		if ( '(' === $text || '[' === $text || '{' === $text ) {
			++$depth;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			--$depth;
			if ( 0 === $depth ) {
				if ( $i > $start ) {
					$args[] = array_slice( $tokens, $start, $i - $start );
				} elseif ( array() !== $args || $i > $open + 1 ) {
					$trimmed = array_slice( $tokens, $start, max( 0, $i - $start ) );
					if ( array() !== $trimmed || array() !== $args ) {
						$args[] = $trimmed;
					}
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

function wp_mem_rest_args_concat_strings( array $tokens ): string {
	$out = '';
	foreach ( $tokens as $token ) {
		$value = wp_mem_rest_args_string_value( $token );
		if ( null !== $value ) {
			$out .= $value;
		}
	}
	return $out;
}

function wp_mem_rest_args_array_bounds( array $tokens ): ?array {
	$count = count( $tokens );
	$i     = wp_mem_rest_args_skip_ignored( $tokens, 0 );
	if ( $i >= $count ) {
		return null;
	}
	if ( '[' === $tokens[ $i ] ) {
		return array( $i, $count );
	}
	if ( is_array( $tokens[ $i ] ) && T_ARRAY === $tokens[ $i ][0] ) {
		$j = wp_mem_rest_args_skip_ignored( $tokens, $i + 1 );
		if ( $j < $count && '(' === $tokens[ $j ] ) {
			return array( $j, $count );
		}
	}
	return null;
}

function wp_mem_rest_args_split_array_items( array $tokens ): array {
	$bounds = wp_mem_rest_args_array_bounds( $tokens );
	if ( null === $bounds ) {
		return array();
	}
	$open  = $bounds[0];
	$count = count( $tokens );
	$items = array();
	$depth = 0;
	$start = $open + 1;
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_rest_args_token_text( $tokens[ $i ] );
		if ( '(' === $text || '[' === $text || '{' === $text ) {
			++$depth;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			--$depth;
			if ( 0 === $depth ) {
				$chunk = array_slice( $tokens, $start, $i - $start );
				if ( array() !== $chunk && wp_mem_rest_args_skip_ignored( $chunk, 0 ) < count( $chunk ) ) {
					$items[] = $chunk;
				}
				return $items;
			}
			continue;
		}
		if ( ',' === $text && 1 === $depth ) {
			$chunk = array_slice( $tokens, $start, $i - $start );
			if ( array() !== $chunk && wp_mem_rest_args_skip_ignored( $chunk, 0 ) < count( $chunk ) ) {
				$items[] = $chunk;
			}
			$start = $i + 1;
		}
	}
	return $items;
}

function wp_mem_rest_args_item_key( array $item ): ?string {
	$count = count( $item );
	$i     = wp_mem_rest_args_skip_ignored( $item, 0 );
	if ( $i >= $count ) {
		return null;
	}
	$key = wp_mem_rest_args_string_value( $item[ $i ] );
	if ( null === $key ) {
		return null;
	}
	$j = wp_mem_rest_args_skip_ignored( $item, $i + 1 );
	if ( $j < $count && is_array( $item[ $j ] ) && T_DOUBLE_ARROW === $item[ $j ][0] ) {
		return $key;
	}
	return null;
}

function wp_mem_rest_args_item_value_tokens( array $item ): array {
	$count = count( $item );
	$i     = wp_mem_rest_args_skip_ignored( $item, 0 );
	if ( $i >= $count ) {
		return $item;
	}
	$key = wp_mem_rest_args_string_value( $item[ $i ] );
	if ( null !== $key ) {
		$j = wp_mem_rest_args_skip_ignored( $item, $i + 1 );
		if ( $j < $count && is_array( $item[ $j ] ) && T_DOUBLE_ARROW === $item[ $j ][0] ) {
			return array_slice( $item, $j + 1 );
		}
	}
	return $item;
}

function wp_mem_rest_args_methods_are_write( array $tokens ): bool {
	$write_constants = array( 'CREATABLE', 'EDITABLE', 'DELETABLE', 'ALLMETHODS' );
	$write_verbs     = array( 'POST', 'PUT', 'PATCH', 'DELETE' );
	foreach ( $tokens as $token ) {
		if ( is_array( $token ) && T_STRING === $token[0] && in_array( strtoupper( $token[1] ), $write_constants, true ) ) {
			return true;
		}
		$value = wp_mem_rest_args_string_value( $token );
		if ( null === $value ) {
			continue;
		}
		$parts = preg_split( '/[\s,]+/', strtoupper( $value ) );
		if ( ! is_array( $parts ) ) {
			continue;
		}
		foreach ( $parts as $part ) {
			if ( in_array( $part, $write_verbs, true ) ) {
				return true;
			}
		}
	}
	return false;
}

function wp_mem_rest_args_handler_report( array $handler_tokens, bool $route_has_path_params ): ?array {
	$items      = wp_mem_rest_args_split_array_items( $handler_tokens );
	$has_args   = false;
	$is_write   = false;
	$saw_method = false;
	foreach ( $items as $item ) {
		$key = wp_mem_rest_args_item_key( $item );
		if ( 'args' === $key ) {
			$has_args = true;
		}
		if ( 'methods' === $key ) {
			$saw_method = true;
			if ( wp_mem_rest_args_methods_are_write( wp_mem_rest_args_item_value_tokens( $item ) ) ) {
				$is_write = true;
			}
		}
	}
	if ( ! $saw_method && wp_mem_rest_args_methods_are_write( $handler_tokens ) ) {
		$is_write = true;
	}
	if ( ( $route_has_path_params || $is_write ) && ! $has_args ) {
		return array(
			'needs_args' => true,
		);
	}
	return null;
}

function wp_mem_rest_args_check_source( string $source, string $display_path ): array {
	$tokens     = token_get_all( $source );
	$count      = count( $tokens );
	$violations = array();

	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 'register_rest_route' !== $tokens[ $i ][1] ) {
			continue;
		}
		$open = wp_mem_rest_args_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== $tokens[ $open ] ) {
			continue;
		}
		$line = (int) $tokens[ $i ][2];
		$args = wp_mem_rest_args_call_arguments( $tokens, $open );
		if ( count( $args ) < 3 ) {
			continue;
		}
		$route                 = wp_mem_rest_args_concat_strings( $args[1] );
		$route_has_path_params = str_contains( $route, '(?P<' );
		$route_label           = '' !== $route ? $route : '{dynamic}';
		$handlers_arg          = $args[2];
		$top_items             = wp_mem_rest_args_split_array_items( $handlers_arg );
		$handlers              = array();
		$looks_like_handler    = false;
		foreach ( $top_items as $item ) {
			$key = wp_mem_rest_args_item_key( $item );
			if ( in_array( $key, array( 'methods', 'callback', 'permission_callback', 'args' ), true ) ) {
				$looks_like_handler = true;
				break;
			}
		}
		if ( $looks_like_handler || array() === $top_items ) {
			$handlers[] = $handlers_arg;
		} else {
			foreach ( $top_items as $item ) {
				$handlers[] = wp_mem_rest_args_item_value_tokens( $item );
			}
		}
		foreach ( $handlers as $handler ) {
			$report = wp_mem_rest_args_handler_report( $handler, $route_has_path_params );
			if ( null === $report ) {
				continue;
			}
			$violations[] = array(
				'file'    => $display_path,
				'line'    => $line,
				'route'   => $route_label,
				'message' => sprintf(
					'Route %s must declare a WordPress REST args schema.',
					$route_label
				),
			);
		}
	}

	return $violations;
}

$cli_args = array_slice( wp_mem_cli_argv(), 1 );
$root     = dirname( __DIR__ );
$targets  = array() === $cli_args ? array( $root . '/includes' ) : $cli_args;
$files    = wp_mem_rest_args_collect_php_files( $targets );
$failed   = 0;

foreach ( $files as $file ) {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		fwrite( STDERR, "Could not read file: {$file}\n" );
		exit( 2 );
	}
	$display = $file;
	if ( str_starts_with( $file, $root . '/' ) ) {
		$display = substr( $file, strlen( $root ) + 1 );
	}
	foreach ( wp_mem_rest_args_check_source( $source, $display ) as $violation ) {
		fwrite(
			STDERR,
			sprintf(
				"%s:%d: %s\n",
				$violation['file'],
				$violation['line'],
				$violation['message']
			)
		);
		++$failed;
	}
}

if ( $failed > 0 ) {
	fwrite( STDERR, "REST args lint failed. Declare a WordPress REST args schema on every register_rest_route() call that has path parameters or write methods.\n" );
	exit( 1 );
}

fwrite( STDOUT, 'REST args lint passed (' . count( $files ) . " files).\n" );
exit( 0 );
