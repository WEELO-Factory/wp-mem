#!/usr/bin/env php
<?php
/**
 * PHP syntax check (`php -l`), PHPCS suppression-reason enforcement, and raw script-tag rejection for wp-mem.
 *
 * Usage:
 *   php scripts/php-lint.php [--syntax] [--ignores] [--scripts] [path ...]
 *
 * When neither --syntax nor --ignores nor --scripts is passed, runs all three checks.
 * When no paths are passed, checks `wp-mem.php`, `includes/`, `scripts/`, and `tests/`.
 * The raw script-tag check defaults to `includes/` and skips HTML export builders.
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
function wp_mem_lint_collect_php_files( array $targets ): array {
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

/**
 * Run `php -l` across all target PHP files.
 *
 * @param array<int, string> $files PHP file paths.
 * @return int Number of files with syntax errors.
 */
function wp_mem_lint_check_syntax( array $files ): int {
	$failures = 0;
	$php_bin  = PHP_BINARY;

	foreach ( $files as $file ) {
		$command = escapeshellarg( $php_bin ) . ' -l ' . escapeshellarg( $file ) . ' 2>&1';
		$output  = array();
		$status  = 0;
		exec( $command, $output, $status );
		if ( 0 !== $status ) {
			++$failures;
			fwrite( STDERR, implode( "\n", $output ) . "\n" );
		}
	}

	return $failures;
}

/**
 * Inspect PHP comments for PHPCS suppression directives lacking a `-- reason`.
 *
 * Uses `token_get_all()` so string literals containing PHPCS ignore directives are skipped.
 *
 * @param array<int, string> $files PHP file paths.
 * @return array<int, array{file: string, line: int, directive: string, text: string}>
 */
function wp_mem_lint_check_ignores( array $files ): array {
	$violations = array();
	$pattern    = '/\b(phpcs:(?:ignoreFile|ignore|disable)|@codingStandardsIgnore(?:File|Start|Line))\b(.*)/i';

	foreach ( $files as $file ) {
		$source = file_get_contents( $file );
		if ( false === $source ) {
			$violations[] = array(
				'file'      => $file,
				'line'      => 1,
				'directive' => 'read',
				'text'      => 'Could not read file.',
			);
			continue;
		}

		$tokens = token_get_all( $source );
		foreach ( $tokens as $token ) {
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( T_COMMENT !== $token[0] && T_DOC_COMMENT !== $token[0] ) {
				continue;
			}

			$comment    = $token[1];
			$start_line = (int) $token[2];
			$lines      = preg_split( '/\r\n|\r|\n/', $comment );
			if ( ! is_array( $lines ) ) {
				continue;
			}

			foreach ( $lines as $offset => $line_text ) {
				if ( 1 !== preg_match( $pattern, $line_text, $matches ) ) {
					continue;
				}

				$directive = $matches[1];
				$rest      = $matches[2];
				$rest = preg_replace( '/\s*(?:\*\/|\?>)\s*$/', '', $rest );
				$rest = is_string( $rest ) ? trim( $rest ) : '';

				$has_reason = false;
				if ( 1 === preg_match( '/(?:^|\s)--\s+(.+)$/', $rest, $reason_match ) ) {
					$reason = trim( $reason_match[1] );
					if ( '' !== $reason && 1 === preg_match( '/[A-Za-z0-9]/', $reason ) ) {
						$has_reason = true;
					}
				}

				if ( ! $has_reason ) {
					$violations[] = array(
						'file'      => $file,
						'line'      => $start_line + $offset,
						'directive' => $directive,
						'text'      => trim( $line_text ),
					);
				}
			}
		}
	}

	return $violations;
}

function wp_mem_lint_is_export_builder( string $file, string $root ): bool {
	$relative = str_starts_with( $file, $root . '/' ) ? substr( $file, strlen( $root ) + 1 ) : $file;
	$relative = str_replace( '\\', '/', $relative );
	return in_array( $relative, array( 'includes/transfer.php', 'includes/workspace-export.php' ), true );
}

function wp_mem_lint_is_script_output_token( array|string $token ): bool {
	if ( ! is_array( $token ) ) {
		return false;
	}

	return in_array(
		$token[0],
		array( T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ),
		true
	);
}

/**
 * @return array<int, int>
 */
function wp_mem_lint_raw_script_offsets( string $text ): array {
	$offsets = array();
	$length  = strlen( $text );
	$lower   = strtolower( $text );
	$pos     = 0;

	while ( $pos < $length ) {
		$lt = strpos( $lower, '<', $pos );
		if ( false === $lt ) {
			break;
		}

		$cursor = $lt + 1;
		while ( $cursor < $length && ctype_space( $text[ $cursor ] ) ) {
			++$cursor;
		}

		if ( $cursor + 6 <= $length && 'script' === substr( $lower, $cursor, 6 ) ) {
			$after = $cursor + 6;
			$next  = $after < $length ? $lower[ $after ] : '';
			if ( '' === $next || ( ! ctype_alnum( $next ) && '_' !== $next ) ) {
				$offsets[] = $lt;
			}
		}

		$pos = $lt + 1;
	}

	return $offsets;
}

/**
 * @param array<int, string> $files PHP file paths.
 * @param string             $root  Repository root.
 * @return array<int, array{file: string, line: int, text: string}>
 */
function wp_mem_lint_check_raw_scripts( array $files, string $root ): array {
	$violations = array();

	foreach ( $files as $file ) {
		if ( wp_mem_lint_is_export_builder( $file, $root ) ) {
			continue;
		}

		$source = file_get_contents( $file );
		if ( false === $source ) {
			$violations[] = array(
				'file' => $file,
				'line' => 1,
				'text' => 'Could not read file.',
			);
			continue;
		}

		foreach ( token_get_all( $source ) as $token ) {
			if ( ! wp_mem_lint_is_script_output_token( $token ) ) {
				continue;
			}

			$text = $token[1];
			foreach ( wp_mem_lint_raw_script_offsets( $text ) as $offset ) {
				$violations[] = array(
					'file' => $file,
					'line' => (int) $token[2] + substr_count( substr( $text, 0, $offset ), "\n" ),
					'text' => '<script',
				);
			}
		}
	}

	return $violations;
}

$args         = array_slice( wp_mem_cli_argv(), 1 );
$run_syntax   = false;
$run_ignores  = false;
$run_scripts  = false;
$target_paths = array();

foreach ( $args as $arg ) {
	if ( '--syntax' === $arg ) {
		$run_syntax = true;
	} elseif ( '--ignores' === $arg ) {
		$run_ignores = true;
	} elseif ( '--scripts' === $arg ) {
		$run_scripts = true;
	} else {
		$target_paths[] = $arg;
	}
}

if ( ! $run_syntax && ! $run_ignores && ! $run_scripts ) {
	$run_syntax  = true;
	$run_ignores = true;
	$run_scripts = true;
}

$root              = dirname( __DIR__ );
$user_passed_paths = ! empty( $target_paths );
if ( empty( $target_paths ) ) {
	$target_paths = array(
		$root . '/wp-mem.php',
		$root . '/includes',
		$root . '/scripts',
		$root . '/tests',
	);
}

$files = wp_mem_lint_collect_php_files( $target_paths );
if ( empty( $files ) ) {
	fwrite( STDERR, "No PHP files found to check.\n" );
	exit( 2 );
}

$exit_code = 0;

if ( $run_syntax ) {
	$syntax_errors = wp_mem_lint_check_syntax( $files );
	if ( $syntax_errors > 0 ) {
		fwrite( STDERR, "PHP syntax check failed in {$syntax_errors} file(s).\n" );
		$exit_code = 1;
	} else {
		fwrite( STDOUT, 'PHP syntax check passed (' . count( $files ) . " files).\n" );
	}
}

if ( $run_ignores ) {
	$ignore_violations = wp_mem_lint_check_ignores( $files );
	if ( ! empty( $ignore_violations ) ) {
		foreach ( $ignore_violations as $violation ) {
			$display_path = str_starts_with( $violation['file'], $root . '/' )
				? substr( $violation['file'], strlen( $root ) + 1 )
				: $violation['file'];
			fwrite(
				STDERR,
				sprintf(
					"%s:%d: %s requires a `-- <reason>` explanation: %s\n",
					$display_path,
					$violation['line'],
					$violation['directive'],
					$violation['text']
				)
			);
		}
		fwrite(
			STDERR,
			sprintf(
				"Found %d undocumented phpcs suppression comment(s). Add `-- <reason>` or remove the suppression.\n",
				count( $ignore_violations )
			)
		);
		$exit_code = 1;
	} else {
		fwrite( STDOUT, 'PHPCS suppression reason check passed (' . count( $files ) . " files).\n" );
	}
}

if ( $run_scripts ) {
	$script_files = $user_passed_paths
		? $files
		: wp_mem_lint_collect_php_files( array( $root . '/includes' ) );

	$script_violations = wp_mem_lint_check_raw_scripts( $script_files, $root );
	if ( ! empty( $script_violations ) ) {
		foreach ( $script_violations as $violation ) {
			$display_path = str_starts_with( $violation['file'], $root . '/' )
				? substr( $violation['file'], strlen( $root ) + 1 )
				: $violation['file'];
			fwrite(
				STDERR,
				sprintf(
					"%s:%d: raw <script tag is not allowed. Load the script with wp_enqueue_script() or print inline JavaScript with wp_print_inline_script_tag().\n",
					$display_path,
					$violation['line']
				)
			);
		}
		fwrite(
			STDERR,
			sprintf(
				"Found %d raw <script tag(s). Load scripts with wp_enqueue_script() or print inline JavaScript with wp_print_inline_script_tag().\n",
				count( $script_violations )
			)
		);
		$exit_code = 1;
	} else {
		fwrite( STDOUT, 'Raw script tag check passed (' . count( $script_files ) . " files).\n" );
	}
}

exit( $exit_code );
