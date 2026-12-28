#!/usr/bin/env php
<?php
/**
 * PHP syntax check (`php -l`) and PHPCS suppression-reason enforcement for wp-mem.
 *
 * Usage:
 *   php scripts/php-lint.php [--syntax] [--ignores] [path ...]
 *
 * When neither --syntax nor --ignores is passed, runs both checks.
 * When no paths are passed, checks `wp-mem.php`, `includes/`, `scripts/`, and `tests/`.
 *
 * @package wp-mem
 */

declare( strict_types=1 );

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
	$php_bin  = PHP_BINARY ?: 'php';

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
				// Strip trailing block-comment or PHP closing tags from the remainder.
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

$args         = array_slice( $argv, 1 );
$run_syntax   = false;
$run_ignores  = false;
$target_paths = array();

foreach ( $args as $arg ) {
	if ( '--syntax' === $arg ) {
		$run_syntax = true;
	} elseif ( '--ignores' === $arg ) {
		$run_ignores = true;
	} else {
		$target_paths[] = $arg;
	}
}

if ( ! $run_syntax && ! $run_ignores ) {
	$run_syntax  = true;
	$run_ignores = true;
}

$root = dirname( __DIR__ );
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

exit( $exit_code );
