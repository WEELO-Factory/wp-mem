<?php
declare( strict_types=1 );

require_once dirname( __DIR__, 2 ) . '/scripts/php-cli-argv.php';

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

$cli_argv = wp_mem_cli_argv();
$root     = $cli_argv[1] ?? dirname( __DIR__, 2 );
if ( ! is_dir( $root ) ) {
	fwrite( STDERR, "Pass the repository root.\n" );
	exit( 2 );
}

function wp_mem_min_wp_skip_dir( string $name ): bool {
	return in_array( $name, array( '.git', 'node_modules', 'vendor' ), true );
}

function wp_mem_min_wp_walk( string $dir, array $skip_prefixes, callable $accept ): array {
	$files = array();
	if ( ! is_dir( $dir ) ) {
		return $files;
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
	);
	foreach ( $iterator as $info ) {
		if ( ! $info->isFile() ) {
			continue;
		}
		$path = $info->getPathname();
		$rel  = str_replace( '\\', '/', substr( $path, strlen( $dir ) + 1 ) );
		$skip = false;
		foreach ( explode( '/', $rel ) as $part ) {
			if ( wp_mem_min_wp_skip_dir( $part ) ) {
				$skip = true;
				break;
			}
		}
		if ( $skip ) {
			continue;
		}
		foreach ( $skip_prefixes as $prefix ) {
			if ( $rel === $prefix || str_starts_with( $rel, $prefix . '/' ) ) {
				$skip = true;
				break;
			}
		}
		if ( $skip || ! $accept( $path, $rel ) ) {
			continue;
		}
		$files[] = $path;
	}
	sort( $files, SORT_STRING );
	return $files;
}

function wp_mem_min_wp_header_requires( string $source ): ?string {
	$tokens = token_get_all( $source );
	foreach ( $tokens as $token ) {
		if ( ! is_array( $token ) ) {
			continue;
		}
		if ( ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			if ( T_WHITESPACE === $token[0] || T_OPEN_TAG === $token[0] ) {
				continue;
			}
			break;
		}
		foreach ( preg_split( "/\r\n|\n|\r/", $token[1] ) as $line ) {
			$trimmed = trim( $line );
			$trimmed = ltrim( $trimmed, "/* \t" );
			$trimmed = rtrim( $trimmed, "/* \t" );
			if ( str_starts_with( $trimmed, '*' ) ) {
				$trimmed = trim( substr( $trimmed, 1 ) );
			}
			if ( str_starts_with( strtolower( $trimmed ), 'requires at least:' ) ) {
				return trim( substr( $trimmed, strlen( 'requires at least:' ) ) );
			}
		}
	}
	return null;
}

function wp_mem_min_wp_readme_requires( string $source ): ?string {
	foreach ( preg_split( "/\r\n|\n|\r/", $source ) as $line ) {
		$trimmed = trim( $line );
		if ( str_starts_with( strtolower( $trimmed ), 'requires at least:' ) ) {
			return trim( substr( $trimmed, strlen( 'requires at least:' ) ) );
		}
	}
	return null;
}

function wp_mem_min_wp_phpcs_minimum( string $file ): ?string {
	$dom      = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$loaded   = $dom->load( $file );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	if ( ! $loaded ) {
		return null;
	}
	foreach ( $dom->getElementsByTagName( 'config' ) as $config ) {
		if ( 'minimum_wp_version' === $config->getAttribute( 'name' ) ) {
			return $config->getAttribute( 'value' );
		}
	}
	return null;
}

function wp_mem_min_wp_is_version( string $value ): bool {
	$parts = explode( '.', $value );
	if ( count( $parts ) < 2 ) {
		return false;
	}
	foreach ( $parts as $part ) {
		if ( '' === $part || ! ctype_digit( $part ) ) {
			return false;
		}
	}
	return true;
}

function wp_mem_min_wp_extract_flag_versions( string $source ): array {
	$found  = array();
	$length = strlen( $source );
	foreach ( array( '--wp=' => '', 'wordpress-' => '.zip' ) as $needle => $suffix ) {
		$offset = 0;
		while ( false !== ( $pos = strpos( $source, $needle, $offset ) ) ) {
			$start = $pos + strlen( $needle );
			$end   = $start;
			while ( $end < $length && ( ctype_digit( $source[ $end ] ) || '.' === $source[ $end ] ) ) {
				++$end;
			}
			$version = substr( $source, $start, $end - $start );
			$after   = substr( $source, $end, strlen( $suffix ) );
			if ( wp_mem_min_wp_is_version( $version ) && ( '' === $suffix || $suffix === $after ) ) {
				$found[] = $version;
			}
			$offset = $start;
		}
	}
	return $found;
}

function wp_mem_min_wp_token_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}

function wp_mem_min_wp_skip_ignored( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_min_wp_prev_significant( array $tokens, int $index ): int {
	$index = $index - 1;
	while ( $index >= 0 && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		--$index;
	}
	return $index;
}

function wp_mem_min_wp_string_value( mixed $token ): ?string {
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

function wp_mem_min_wp_call_args( array $tokens, int $open ): array {
	$args  = array();
	$depth = 0;
	$start = $open + 1;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$text = wp_mem_min_wp_token_text( $tokens[ $i ] );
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

function wp_mem_min_wp_compile_string( array $arg_tokens, array $variables ): ?string {
	$parts = array();
	$count = count( $arg_tokens );
	$i     = 0;
	while ( $i < $count ) {
		$i = wp_mem_min_wp_skip_ignored( $arg_tokens, $i );
		if ( $i >= $count ) {
			break;
		}
		$value = wp_mem_min_wp_string_value( $arg_tokens[ $i ] );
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
		$i       = wp_mem_min_wp_skip_ignored( $arg_tokens, $i + 1 );
		if ( $i >= $count ) {
			break;
		}
		if ( '.' !== wp_mem_min_wp_token_text( $arg_tokens[ $i ] ) ) {
			return null;
		}
		++$i;
	}
	if ( array() === $parts ) {
		return null;
	}
	return implode( '', $parts );
}

function wp_mem_min_wp_is_version_source( array $arg_tokens, array $version_vars ): bool {
	$significant = array();
	foreach ( $arg_tokens as $token ) {
		if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$significant[] = $token;
	}
	if ( 1 === count( $significant ) && is_array( $significant[0] ) && T_VARIABLE === $significant[0][0] ) {
		return isset( $version_vars[ $significant[0][1] ] );
	}
	if ( count( $significant ) >= 3 && is_array( $significant[0] ) && T_VARIABLE === $significant[0][0] && '$GLOBALS' === $significant[0][1] ) {
		$key = wp_mem_min_wp_string_value( $significant[2] ?? null );
		return 'wp_version' === $key;
	}
	$texts = array();
	foreach ( $significant as $token ) {
		$texts[] = strtolower( wp_mem_min_wp_token_text( $token ) );
	}
	$joined = implode( '', $texts );
	if ( str_contains( $joined, 'wp_version' ) ) {
		return true;
	}
	if ( str_contains( $joined, 'get_bloginfo' ) && str_contains( $joined, 'version' ) ) {
		return true;
	}
	return false;
}

function wp_mem_min_wp_collect_aliases( array $tokens ): array {
	$aliases = array( 'version_compare' => true );
	$count   = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_USE !== $tokens[ $i ][0] ) {
			continue;
		}
		$j = wp_mem_min_wp_skip_ignored( $tokens, $i + 1 );
		if ( $j < $count && is_array( $tokens[ $j ] ) && T_FUNCTION === $tokens[ $j ][0] ) {
			$j = wp_mem_min_wp_skip_ignored( $tokens, $j + 1 );
		}
		$name = '';
		while ( $j < $count ) {
			$text = wp_mem_min_wp_token_text( $tokens[ $j ] );
			if ( ';' === $text || '{' === $text ) {
				break;
			}
			if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NS_SEPARATOR ), true ) ) {
				$name .= $text;
			} elseif ( is_array( $tokens[ $j ] ) && T_AS === $tokens[ $j ][0] ) {
				$j     = wp_mem_min_wp_skip_ignored( $tokens, $j + 1 );
				$alias = '';
				if ( $j < $count && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
					$alias = $tokens[ $j ][1];
				}
				$normalized = strtolower( ltrim( $name, '\\' ) );
				if ( 'version_compare' === $normalized && '' !== $alias ) {
					$aliases[ strtolower( $alias ) ] = true;
				}
				$name = '';
			} elseif ( ',' === $text ) {
				$name = '';
			}
			++$j;
		}
	}
	return $aliases;
}

function wp_mem_min_wp_scan_php_versions( string $file, string $minimum ): array {
	$source = file_get_contents( $file );
	if ( false === $source ) {
		return array( $file . ': could not read file' );
	}
	$tokens       = token_get_all( $source );
	$aliases      = wp_mem_min_wp_collect_aliases( $tokens );
	$variables    = array();
	$version_vars = array( '$wp_version' => true );
	$violations   = array();
	$count        = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		if ( is_array( $tokens[ $i ] ) && T_VARIABLE === $tokens[ $i ][0] ) {
			$next = wp_mem_min_wp_skip_ignored( $tokens, $i + 1 );
			if ( $next < $count && '=' === wp_mem_min_wp_token_text( $tokens[ $next ] ) && '=' !== wp_mem_min_wp_token_text( $tokens[ wp_mem_min_wp_skip_ignored( $tokens, $next + 1 ) ] ?? '' ) ) {
				$end   = $next + 1;
				$depth = 0;
				while ( $end < $count ) {
					$text = wp_mem_min_wp_token_text( $tokens[ $end ] );
					if ( '(' === $text || '[' === $text ) {
						++$depth;
					} elseif ( ')' === $text || ']' === $text ) {
						--$depth;
					} elseif ( 0 === $depth && ( ';' === $text || ',' === $text ) ) {
						break;
					}
					++$end;
				}
				$rhs      = array_slice( $tokens, $next + 1, $end - $next - 1 );
				$compiled = wp_mem_min_wp_compile_string( $rhs, $variables );
				if ( null !== $compiled ) {
					$variables[ $tokens[ $i ][1] ] = $compiled;
					if ( 'version_compare' === strtolower( $compiled ) ) {
						$aliases[ strtolower( $tokens[ $i ][1] ) ] = true;
					}
				}
				if ( wp_mem_min_wp_is_version_source( $rhs, $version_vars ) ) {
					$version_vars[ $tokens[ $i ][1] ] = true;
				}
			}
		}

		$name = null;
		if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
			$name = strtolower( ltrim( $tokens[ $i ][1], '\\' ) );
		} elseif ( is_array( $tokens[ $i ] ) && T_VARIABLE === $tokens[ $i ][0] && isset( $aliases[ strtolower( $tokens[ $i ][1] ) ] ) ) {
			$name = 'version_compare';
		}
		if ( null !== $name && ( isset( $aliases[ $name ] ) || 'version_compare' === $name ) ) {
			$open = wp_mem_min_wp_skip_ignored( $tokens, $i + 1 );
			if ( $open < $count && '(' === wp_mem_min_wp_token_text( $tokens[ $open ] ) ) {
				$args = wp_mem_min_wp_call_args( $tokens, $open );
				if ( count( $args ) >= 3 ) {
					$left_is_version  = wp_mem_min_wp_is_version_source( $args[0], $version_vars );
					$right_is_version = wp_mem_min_wp_is_version_source( $args[1], $version_vars );
					$op               = wp_mem_min_wp_compile_string( $args[2], $variables );
					$compared         = null;
					$below            = false;
					if ( $left_is_version ) {
						$compared = wp_mem_min_wp_compile_string( $args[1], $variables );
						$below    = in_array( $op, array( '<', '<=' ), true );
					} elseif ( $right_is_version ) {
						$compared = wp_mem_min_wp_compile_string( $args[0], $variables );
						$below    = in_array( $op, array( '>', '>=' ), true );
					}
					if ( $below && is_string( $compared ) && wp_mem_min_wp_is_version( $compared ) && version_compare( $compared, $minimum, '<' ) ) {
						$line         = (int) $tokens[ $i ][2];
						$violations[] = $file . ':' . $line . ': version_compare checks WordPress ' . $compared . ' below Requires at least ' . $minimum;
					}
				}
			}
		}

		$text = wp_mem_min_wp_token_text( $tokens[ $i ] );
		if ( '<' === $text || ( is_array( $tokens[ $i ] ) && T_IS_SMALLER_OR_EQUAL === $tokens[ $i ][0] ) ) {
			$prev = wp_mem_min_wp_prev_significant( $tokens, $i );
			$next = wp_mem_min_wp_skip_ignored( $tokens, $i + 1 );
			$op   = '<' === $text ? '<' : '<=';
			if ( $prev >= 0 && $next < $count ) {
				$left             = array( $tokens[ $prev ] );
				$right            = array( $tokens[ $next ] );
				$left_is_version  = wp_mem_min_wp_is_version_source( $left, $version_vars );
				$right_is_version = wp_mem_min_wp_is_version_source( $right, $version_vars );
				$compared         = null;
				if ( $left_is_version ) {
					$compared = wp_mem_min_wp_compile_string( $right, $variables );
				} elseif ( $right_is_version && '<' === $op ) {
					$compared = wp_mem_min_wp_compile_string( $left, $variables );
				}
				if ( is_string( $compared ) && wp_mem_min_wp_is_version( $compared ) && version_compare( $compared, $minimum, '<' ) ) {
					$line         = is_array( $tokens[ $prev ] ) ? (int) $tokens[ $prev ][2] : 0;
					$violations[] = $file . ':' . $line . ': comparison checks WordPress ' . $compared . ' below Requires at least ' . $minimum;
				}
			}
		}
	}
	return $violations;
}

$plugin        = $root . '/wp-mem.php';
$plugin_source = is_file( $plugin ) ? (string) file_get_contents( $plugin ) : '';
$minimum       = wp_mem_min_wp_header_requires( $plugin_source );
$violations    = array();
if ( ! is_string( $minimum ) || ! wp_mem_min_wp_is_version( $minimum ) ) {
	fwrite( STDERR, "wp-mem.php is missing a structured Requires at least header.\n" );
	exit( 1 );
}

$phpcs = $root . '/phpcs.xml.dist';
if ( is_file( $phpcs ) ) {
	$phpcs_min = wp_mem_min_wp_phpcs_minimum( $phpcs );
	if ( ! is_string( $phpcs_min ) || ! wp_mem_min_wp_is_version( $phpcs_min ) ) {
		$violations[] = 'phpcs.xml.dist: missing minimum_wp_version';
	} elseif ( version_compare( $phpcs_min, $minimum, '<' ) ) {
		$violations[] = 'phpcs.xml.dist: minimum_wp_version ' . $phpcs_min . ' is below Requires at least ' . $minimum;
	}
}

$readme = $root . '/readme.txt';
if ( is_file( $readme ) ) {
	$readme_min = wp_mem_min_wp_readme_requires( (string) file_get_contents( $readme ) );
	if ( ! is_string( $readme_min ) || ! wp_mem_min_wp_is_version( $readme_min ) ) {
		$violations[] = 'readme.txt: missing Requires at least';
	} elseif ( version_compare( $readme_min, $minimum, '<' ) ) {
		$violations[] = 'readme.txt: Requires at least ' . $readme_min . ' is below plugin header ' . $minimum;
	}
}

$scan_files = array();
foreach ( array( 'docs/wp-admin.md', 'docs/databases.md', 'README.md', 'DEVELOPMENT.md' ) as $rel ) {
	$path = $root . '/' . $rel;
	if ( is_file( $path ) ) {
		$scan_files[] = $path;
	}
}
foreach ( array( $root . '/.github', $root . '/docs', $root . '/tests', $root . '/scripts' ) as $dir ) {
	$skip       = ( $root . '/docs' === $dir ) ? array( 'qa' ) : array();
	$scan_files = array_merge(
		$scan_files,
		wp_mem_min_wp_walk(
			$dir,
			$skip,
			static function ( string $path ): bool {
				$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				return in_array( $ext, array( 'yml', 'yaml', 'md', 'mjs', 'js', 'json', 'php', 'xml', 'txt' ), true );
			}
		)
	);
}
$scan_files = array_values( array_unique( $scan_files ) );
foreach ( $scan_files as $file ) {
	$rel = str_replace( '\\', '/', substr( $file, strlen( $root ) + 1 ) );
	if ( str_starts_with( $rel, 'docs/qa/' ) || 'tests/minimum-wp-655.test.mjs' === $rel || 'tests/support/minimum-wp-655.php' === $rel ) {
		continue;
	}
	$source = (string) file_get_contents( $file );
	foreach ( wp_mem_min_wp_extract_flag_versions( $source ) as $version ) {
		if ( version_compare( $version, $minimum, '<' ) ) {
			$violations[] = $rel . ': Playground/CI WordPress ' . $version . ' is below Requires at least ' . $minimum;
		}
	}
}

foreach ( wp_mem_min_wp_walk( $root . '/includes', array(), static fn( string $path ): bool => 'php' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) as $file ) {
	foreach ( wp_mem_min_wp_scan_php_versions( $file, $minimum ) as $violation ) {
		$violations[] = str_replace( $root . '/', '', $violation );
	}
}

if ( array() !== $violations ) {
	foreach ( $violations as $violation ) {
		fwrite( STDERR, $violation . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, 'Minimum WordPress version check passed (' . $minimum . ").\n" );
exit( 0 );
