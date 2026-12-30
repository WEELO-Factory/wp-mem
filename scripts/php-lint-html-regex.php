#!/usr/bin/env php
<?php
declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

function wp_mem_html_regex_collect_php_files( array $targets ): array {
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

function wp_mem_html_regex_token_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}

function wp_mem_html_regex_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_html_regex_prev_significant( array $tokens, int $index ): int {
	$index = $index - 1;
	while ( $index >= 0 && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		--$index;
	}
	return $index;
}

function wp_mem_html_regex_string_value( mixed $token ): ?string {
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

function wp_mem_html_regex_call_args( array $tokens, int $open ): array {
	$args  = array();
	$depth = 0;
	$start = $open + 1;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_html_regex_token_text( $tokens[ $i ] );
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

function wp_mem_html_regex_compile_time_string( array $arg_tokens, array $variables ): ?string {
	$parts = array();
	$count = count( $arg_tokens );
	$i     = 0;
	while ( $i < $count ) {
		$i = wp_mem_html_regex_skip_ignored( $arg_tokens, $i );
		if ( $i >= $count ) {
			break;
		}
		$value = wp_mem_html_regex_string_value( $arg_tokens[ $i ] );
		if ( null === $value && is_array( $arg_tokens[ $i ] ) && T_VARIABLE === $arg_tokens[ $i ][0] ) {
			$name = $arg_tokens[ $i ][1];
			if ( isset( $variables[ $name ] ) && is_string( $variables[ $name ] ) ) {
				$value = $variables[ $name ];
			}
		}
		if ( null === $value ) {
			return null;
		}
		$parts[] = $value;
		$i       = wp_mem_html_regex_skip_ignored( $arg_tokens, $i + 1 );
		if ( $i >= $count ) {
			break;
		}
		if ( '.' !== wp_mem_html_regex_token_text( $arg_tokens[ $i ] ) ) {
			return null;
		}
		++$i;
	}
	if ( array() === $parts ) {
		return null;
	}
	return implode( '', $parts );
}

function wp_mem_html_regex_pattern_targets_html_tag( string $pattern ): bool {
	$length = strlen( $pattern );
	for ( $i = 0; $i < $length - 1; $i++ ) {
		if ( '<' !== $pattern[ $i ] ) {
			continue;
		}
		if ( $i >= 1 && '?' === $pattern[ $i - 1 ] ) {
			continue;
		}
		if ( $i >= 2 && 'P' === $pattern[ $i - 1 ] && '?' === $pattern[ $i - 2 ] ) {
			continue;
		}
		$next = $pattern[ $i + 1 ];
		if ( ( $next >= 'a' && $next <= 'z' ) || ( $next >= 'A' && $next <= 'Z' ) ) {
			return true;
		}
	}
	return false;
}

function wp_mem_html_regex_relative( string $file, string $root ): string {
	$real_file = realpath( $file );
	$real_root = realpath( $root );
	if ( false !== $real_file && false !== $real_root && str_starts_with( $real_file, $real_root . DIRECTORY_SEPARATOR ) ) {
		return str_replace( DIRECTORY_SEPARATOR, '/', substr( $real_file, strlen( $real_root ) + 1 ) );
	}
	return $file;
}

function wp_mem_html_regex_preg_functions(): array {
	return array(
		'preg_match',
		'preg_match_all',
		'preg_replace',
		'preg_replace_callback',
		'preg_replace_callback_array',
		'preg_split',
		'preg_filter',
		'preg_grep',
	);
}

function wp_mem_html_regex_scan_file( string $file ): array {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		return array(
			array(
				'line'    => 1,
				'message' => 'Could not read file.',
			),
		);
	}

	$tokens     = token_get_all( $source );
	$count      = count( $tokens );
	$hits       = array();
	$aliases    = array();
	$variables  = array();
	$functions  = wp_mem_html_regex_preg_functions();
	$line       = 1;

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[ $i ];
		if ( is_array( $token ) ) {
			$line = (int) $token[2];
		}

		if ( is_array( $token ) && T_FUNCTION === $token[0] ) {
			$variables = array();
		}

		if ( is_array( $token ) && T_USE === $token[0] ) {
			$j = wp_mem_html_regex_skip_ignored( $tokens, $i + 1 );
			if ( $j < $count && is_array( $tokens[ $j ] ) && T_FUNCTION === $tokens[ $j ][0] ) {
				$j = wp_mem_html_regex_skip_ignored( $tokens, $j + 1 );
				$imported = '';
				while ( $j < $count ) {
					$text = wp_mem_html_regex_token_text( $tokens[ $j ] );
					if ( ';' === $text ) {
						break;
					}
					if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
						$imported = ltrim( $tokens[ $j ][1], '\\' );
					}
					if ( is_array( $tokens[ $j ] ) && T_AS === $tokens[ $j ][0] ) {
						$j = wp_mem_html_regex_skip_ignored( $tokens, $j + 1 );
						if ( $j < $count && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] && in_array( $imported, $functions, true ) ) {
							$aliases[ $tokens[ $j ][1] ] = $imported;
						}
					}
					++$j;
				}
			}
		}

		if ( is_array( $token ) && T_VARIABLE === $token[0] ) {
			$eq = wp_mem_html_regex_skip_ignored( $tokens, $i + 1 );
			if ( $eq < $count && '=' === wp_mem_html_regex_token_text( $tokens[ $eq ] ) ) {
				$end = $eq + 1;
				$depth = 0;
				while ( $end < $count ) {
					$text = wp_mem_html_regex_token_text( $tokens[ $end ] );
					if ( '(' === $text || '[' === $text || '{' === $text ) {
						++$depth;
					} elseif ( ')' === $text || ']' === $text || '}' === $text ) {
						--$depth;
					} elseif ( ';' === $text && 0 === $depth ) {
						break;
					}
					++$end;
				}
				$compiled = wp_mem_html_regex_compile_time_string( array_slice( $tokens, $eq + 1, $end - $eq - 1 ), $variables );
				if ( null !== $compiled ) {
					$variables[ $token[1] ] = $compiled;
				} else {
					unset( $variables[ $token[1] ] );
				}
			}
		}

		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
			continue;
		}

		$name = ltrim( $token[1], '\\' );
		if ( isset( $aliases[ $name ] ) ) {
			$name = $aliases[ $name ];
		}
		if ( ! in_array( $name, $functions, true ) ) {
			continue;
		}
		$open = wp_mem_html_regex_skip_ignored( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== $tokens[ $open ] ) {
			continue;
		}
		$prev = wp_mem_html_regex_prev_significant( $tokens, $i );
		if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_FUNCTION === $tokens[ $prev ][0] ) {
			continue;
		}

		$args    = wp_mem_html_regex_call_args( $tokens, $open );
		$pattern = wp_mem_html_regex_compile_time_string( $args[0] ?? array(), $variables );
		if ( null === $pattern || ! wp_mem_html_regex_pattern_targets_html_tag( $pattern ) ) {
			continue;
		}
		$hits[] = array(
			'line'    => $line,
			'message' => 'HTML tag regex in ' . $name . '(); parse HTML with WP_HTML_Tag_Processor instead.',
		);
	}

	return $hits;
}

$root         = dirname( __DIR__ );
$baseline_path = $root . '/tests/support/html-regex-baseline.json';
$target_paths = array_slice( wp_mem_cli_argv(), 1 );
$explicit     = ! empty( $target_paths );
if ( empty( $target_paths ) ) {
	$target_paths = array( $root . '/includes' );
}

$baseline = array();
if ( is_file( $baseline_path ) ) {
	$decoded = json_decode( (string) file_get_contents( $baseline_path ), true );
	if ( ! is_array( $decoded ) ) {
		fwrite( STDERR, "HTML regex baseline is not valid JSON.\n" );
		exit( 1 );
	}
	$baseline = $decoded;
}

$files      = wp_mem_html_regex_collect_php_files( $target_paths );
$violations = array();
$counts     = array();

foreach ( $files as $file ) {
	$display = wp_mem_html_regex_relative( $file, $root );
	$hits    = wp_mem_html_regex_scan_file( $file );
	$counts[ $display ] = count( $hits );
	$allowed = 0;
	if ( isset( $baseline[ $display ] ) && is_int( $baseline[ $display ] ) ) {
		$allowed = $baseline[ $display ];
	} elseif ( isset( $baseline[ $display ] ) && is_numeric( $baseline[ $display ] ) ) {
		$allowed = (int) $baseline[ $display ];
	}
	if ( count( $hits ) > $allowed ) {
		foreach ( $hits as $hit ) {
			$violations[] = sprintf( '%s:%d: %s', $display, $hit['line'], $hit['message'] );
		}
		$violations[] = sprintf(
			'%s: HTML regex count %d exceeds ratchet baseline %d. Use WP_HTML_Tag_Processor and lower tests/support/html-regex-baseline.json only when a count decreases.',
			$display,
			count( $hits ),
			$allowed
		);
	} elseif ( ! $explicit && count( $hits ) < $allowed ) {
		$violations[] = sprintf(
			'%s: HTML regex count dropped from %d to %d; lower the baseline in tests/support/html-regex-baseline.json.',
			$display,
			$allowed,
			count( $hits )
		);
	}
}

if ( ! $explicit ) {
	foreach ( $baseline as $path => $allowed ) {
		if ( ! is_string( $path ) ) {
			continue;
		}
		if ( ! isset( $counts[ $path ] ) ) {
			$violations[] = sprintf(
				'%s: HTML regex baseline entry is stale; remove it from tests/support/html-regex-baseline.json.',
				$path
			);
		}
	}
}

if ( ! empty( $violations ) ) {
	foreach ( $violations as $violation ) {
		fwrite( STDERR, $violation . "\n" );
	}
	fwrite( STDERR, "HTML regex lint failed. Inspect and rewrite HTML with WP_HTML_Tag_Processor.\n" );
	exit( 1 );
}

fwrite( STDOUT, 'HTML regex lint passed (' . count( $files ) . " files).\n" );
exit( 0 );
