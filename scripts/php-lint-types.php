#!/usr/bin/env php
<?php
/**
 * Enforce native types and reject redundant @param/@return docblock lines.
 *
 * Usage:
 *   php scripts/php-lint-types.php [path ...]
 *
 * When no paths are passed, checks `includes/`.
 *
 * @package wp-mem
 */

declare( strict_types=1 );

require_once __DIR__ . '/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

/**
 * Collect PHP files from one or more file/directory paths in deterministic order.
 *
 * @param array<int, string> $targets Paths to files or directories.
 * @return array<int, string>
 */
function wp_mem_types_collect_php_files( array $targets ): array {
	$files = array();
	foreach ( $targets as $target ) {
		$target = trim( $target );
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
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				$files[] = $file->getPathname();
			}
		}
	}
	sort( $files, SORT_STRING );
	return array_values( array_unique( $files ) );
}

/**
 * Return the text of one tokenizer token.
 *
 * @param array{0:int,1:string,2:int}|string $token Tokenizer token.
 */
function wp_mem_types_token_text( array|string $token ): string {
	return is_array( $token ) ? $token[1] : $token;
}

/**
 * Advance past whitespace and comments.
 *
 * @param array<int, array{0:int,1:string,2:int}|string> $tokens Tokens.
 */
function wp_mem_types_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_types_normalize( string $type ): string {
	$type = strtolower( trim( $type ) );
	$type = str_replace( ' ', '', $type );
	if ( str_starts_with( $type, '?' ) ) {
		$type = substr( $type, 1 ) . '|null';
	}
	$parts = explode( '|', $type );
	$parts = array_values( array_unique( array_filter( $parts, static fn( string $part ): bool => '' !== $part ) ) );
	sort( $parts, SORT_STRING );
	return implode( '|', $parts );
}

function wp_mem_types_doc_is_richer( string $type ): bool {
	return str_contains( $type, '{' ) || str_contains( $type, '<' ) || str_contains( $type, 'callable' );
}

function wp_mem_types_description_is_trivial( string $description, string $name, string $type ): bool {
	$description = strtolower( trim( $description ) );
	$description = rtrim( $description, '.' );
	$description = trim( $description );
	if ( '' === $description ) {
		return true;
	}

	$name_words = strtolower( str_replace( array( '$', '_' ), array( '', ' ' ), $name ) );
	if ( $description === $name_words ) {
		return true;
	}

	$normalized_type = strtolower( str_replace( array( '?', '|' ), array( '', ' ' ), $type ) );
	if ( $description === $normalized_type || $description === $normalized_type . ' value' ) {
		return true;
	}

	$allowed = array_fill_keys(
		array_merge(
			preg_split( '/\s+/', $name_words ) ?: array(),
			preg_split( '/[^a-z0-9]+/', $normalized_type ) ?: array(),
			array( 'the', 'a', 'an', 'current', 'optional', 'wordpress', 'existing', 'new', 'raw', 'given', 'this', 'for', 'of', 'to', 'and', 'or', 'object', 'id', 'ids', 'value', 'values' )
		),
		true
	);
	$words = preg_split( '/[^a-z0-9]+/', $description ) ?: array();
	$words = array_values( array_filter( $words, static fn( string $word ): bool => '' !== $word ) );
	if ( array() === $words ) {
		return true;
	}
	foreach ( $words as $word ) {
		if ( ! isset( $allowed[ $word ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Parse one docblock line into an optional tag payload.
 *
 * @return array{tag:string,type:string,name:string,description:string}|null
 */
function wp_mem_types_parse_doc_line( string $line ): ?array {
	$line = trim( $line );
	if ( str_starts_with( $line, '/**' ) ) {
		$line = trim( substr( $line, 3 ) );
	}
	if ( str_ends_with( $line, '*/' ) ) {
		$line = trim( substr( $line, 0, -2 ) );
	}
	if ( str_starts_with( $line, '*' ) ) {
		$line = trim( substr( $line, 1 ) );
	}
	if ( ! str_starts_with( $line, '@param' ) && ! str_starts_with( $line, '@return' ) ) {
		return null;
	}

	$tag  = str_starts_with( $line, '@param' ) ? 'param' : 'return';
	$rest = trim( substr( $line, strlen( '@' . $tag ) ) );
	if ( '' === $rest ) {
		return array(
			'tag'         => $tag,
			'type'        => '',
			'name'        => '',
			'description' => '',
		);
	}

	$depth = 0;
	$type  = '';
	$after = $rest;
	$length = strlen( $rest );
	for ( $i = 0; $i < $length; $i++ ) {
		$char = $rest[ $i ];
		if ( '{' === $char || '<' === $char || '(' === $char ) {
			++$depth;
		} elseif ( '}' === $char || '>' === $char || ')' === $char ) {
			--$depth;
		} elseif ( 0 === $depth && ctype_space( $char ) ) {
			$type  = substr( $rest, 0, $i );
			$after = trim( substr( $rest, $i ) );
			break;
		}
	}
	if ( '' === $type ) {
		$type  = $rest;
		$after = '';
	}

	$name = '';
	$description = $after;
	if ( 'param' === $tag && str_starts_with( $after, '$' ) ) {
		$end = 1;
		$after_length = strlen( $after );
		while ( $end < $after_length && ( ctype_alnum( $after[ $end ] ) || '_' === $after[ $end ] ) ) {
			++$end;
		}
		$name        = substr( $after, 0, $end );
		$description = trim( substr( $after, $end ) );
	}

	return array(
		'tag'         => $tag,
		'type'        => $type,
		'name'        => $name,
		'description' => $description,
	);
}

/**
 * Inspect one PHP source string.
 *
 * @return array<int, array{line:int,message:string}>
 */
function wp_mem_types_check_source( string $source, string $file ): array {
	$tokens  = token_get_all( $source );
	$count   = count( $tokens );
	$issues  = array();
	$allow_untyped = array(
		'check_read_permission' => array( '$post' ),
	);

	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
			continue;
		}

		$line = (int) $tokens[ $i ][2];
		$j    = wp_mem_types_skip_ignored( $tokens, $i + 1 );
		if ( $j < $count && '&' === $tokens[ $j ] ) {
			$j = wp_mem_types_skip_ignored( $tokens, $j + 1 );
		}
		$name = '{closure}';
		if ( $j < $count && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
			$name = $tokens[ $j ][1];
			$j    = wp_mem_types_skip_ignored( $tokens, $j + 1 );
		}
		if ( $j >= $count || '(' !== $tokens[ $j ] ) {
			continue;
		}

		$open  = $j;
		$depth = 0;
		$close = $open;
		for ( $k = $open; $k < $count; $k++ ) {
			$text = wp_mem_types_token_text( $tokens[ $k ] );
			if ( '(' === $text ) {
				++$depth;
			} elseif ( ')' === $text ) {
				--$depth;
				if ( 0 === $depth ) {
					$close = $k;
					break;
				}
			}
		}

		$params     = array();
		$param_depth = 0;
		$start      = $open + 1;
		for ( $k = $open + 1; $k <= $close; $k++ ) {
			$text = wp_mem_types_token_text( $tokens[ $k ] );
			if ( '(' === $text || '[' === $text || '{' === $text ) {
				++$param_depth;
			} elseif ( ')' === $text || ']' === $text || '}' === $text ) {
				--$param_depth;
			}
			if ( ( ',' === $text && 0 === $param_depth ) || $k === $close ) {
				$end = $k === $close ? $k - 1 : $k - 1;
				if ( $end >= $start ) {
					$var_name = '';
					$type     = '';
					for ( $p = $start; $p <= $end; $p++ ) {
						if ( is_array( $tokens[ $p ] ) && T_VARIABLE === $tokens[ $p ][0] ) {
							$var_name = $tokens[ $p ][1];
							break;
						}
						if ( is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
							continue;
						}
						if ( '&' === $tokens[ $p ] || ( is_array( $tokens[ $p ] ) && T_ELLIPSIS === $tokens[ $p ][0] ) ) {
							continue;
						}
						$type .= wp_mem_types_token_text( $tokens[ $p ] );
					}
					if ( '' !== $var_name ) {
						$params[ $var_name ] = $type;
						$allowed = $allow_untyped[ $name ] ?? array();
						if ( '' === $type && ! in_array( $var_name, $allowed, true ) ) {
							$issues[] = array(
								'line'    => $line,
								'message' => "{$name} parameter {$var_name} is missing a native type",
							);
						}
					}
				}
				$start = $k + 1;
			}
		}

		$after = wp_mem_types_skip_ignored( $tokens, $close + 1 );
		if ( $after < $count && is_array( $tokens[ $after ] ) && T_USE === $tokens[ $after ][0] ) {
			$after = wp_mem_types_skip_ignored( $tokens, $after + 1 );
			if ( $after < $count && '(' === $tokens[ $after ] ) {
				$use_depth = 0;
				for ( ; $after < $count; $after++ ) {
					$text = wp_mem_types_token_text( $tokens[ $after ] );
					if ( '(' === $text ) {
						++$use_depth;
					} elseif ( ')' === $text ) {
						--$use_depth;
						if ( 0 === $use_depth ) {
							++$after;
							break;
						}
					}
				}
			}
			$after = wp_mem_types_skip_ignored( $tokens, $after );
		}

		$return = '';
		if ( $after < $count && ':' === $tokens[ $after ] ) {
			$after = wp_mem_types_skip_ignored( $tokens, $after + 1 );
			while ( $after < $count ) {
				$text = wp_mem_types_token_text( $tokens[ $after ] );
				if ( '{' === $text || ';' === $text ) {
					break;
				}
				if ( ! ( is_array( $tokens[ $after ] ) && T_WHITESPACE === $tokens[ $after ][0] ) ) {
					$return .= $text;
				}
				++$after;
			}
		}

		$needs_return = ! in_array( $name, array( '__construct', '__destruct', '__clone' ), true );
		if ( $needs_return && '' === $return ) {
			$issues[] = array(
				'line'    => $line,
				'message' => "{$name} is missing a native return type",
			);
		}

		$doc = '';
		$doc_line = $line;
		for ( $d = $i - 1; $d >= 0; $d-- ) {
			if ( is_array( $tokens[ $d ] ) && in_array( $tokens[ $d ][0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
				continue;
			}
			if ( is_array( $tokens[ $d ] ) && in_array( $tokens[ $d ][0], array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL ), true ) ) {
				continue;
			}
			if ( is_array( $tokens[ $d ] ) && T_DOC_COMMENT === $tokens[ $d ][0] ) {
				$doc      = $tokens[ $d ][1];
				$doc_line = (int) $tokens[ $d ][2];
			}
			break;
		}

		if ( '' === $doc ) {
			continue;
		}

		$doc_lines = preg_split( "/\r\n|\n|\r/", $doc );
		if ( ! is_array( $doc_lines ) ) {
			continue;
		}
		foreach ( $doc_lines as $offset => $doc_text ) {
			$parsed = wp_mem_types_parse_doc_line( $doc_text );
			if ( null === $parsed ) {
				continue;
			}
			if ( wp_mem_types_doc_is_richer( $parsed['type'] ) ) {
				continue;
			}
			$native = 'return' === $parsed['tag'] ? $return : ( $params[ $parsed['name'] ] ?? '' );
			if ( '' === $native || '' === $parsed['type'] ) {
				continue;
			}
			if ( wp_mem_types_normalize( $parsed['type'] ) !== wp_mem_types_normalize( $native ) ) {
				continue;
			}
			$label = 'return' === $parsed['tag'] ? $name : $parsed['name'];
			if ( wp_mem_types_description_is_trivial( $parsed['description'], $label, $parsed['type'] ) ) {
				$issues[] = array(
					'line'    => $doc_line + (int) $offset,
					'message' => "redundant @{$parsed['tag']} for {$label}; native type already declares {$native}",
				);
			}
		}
	}

	unset( $file );
	return $issues;
}

$args = array_slice( wp_mem_cli_argv(), 1 );
if ( array() === $args ) {
	$args = array( dirname( __DIR__ ) . '/includes' );
}

$files  = wp_mem_types_collect_php_files( $args );
$failed = 0;
foreach ( $files as $file ) {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		fwrite( STDERR, "Could not read file: {$file}\n" );
		exit( 2 );
	}
	$display = $file;
	$root    = dirname( __DIR__ ) . '/';
	if ( str_starts_with( $file, $root ) ) {
		$display = substr( $file, strlen( $root ) );
	}
	foreach ( wp_mem_types_check_source( $source, $file ) as $issue ) {
		fwrite( STDERR, $display . ':' . $issue['line'] . ': ' . $issue['message'] . "\n" );
		++$failed;
	}
}

if ( $failed > 0 ) {
	fwrite( STDERR, "Found {$failed} native-type or redundant-docblock issue(s).\n" );
	exit( 1 );
}

fwrite( STDOUT, 'Native type and docblock check passed (' . count( $files ) . " files).\n" );
exit( 0 );
