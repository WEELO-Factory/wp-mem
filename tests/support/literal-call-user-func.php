<?php

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

$root = isset( $argv[1] ) ? $argv[1] : dirname( __DIR__, 2 );
$includes = rtrim( $root, '/\\' ) . '/includes';
$violations = wp_mem_literal_call_user_func_violations( $includes );
if ( array() !== $violations ) {
	fwrite( STDOUT, implode( "\n", $violations ) . "\n" );
	exit( 1 );
}

fwrite( STDOUT, "No literal call_user_func targets in includes/.\n" );
exit( 0 );

function wp_mem_literal_call_user_func_violations( string $directory ): array {
	$violations = array();
	$iterator   = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS )
	);
	$files      = array();
	foreach ( $iterator as $info ) {
		if ( $info->isFile() && 'php' === strtolower( $info->getExtension() ) ) {
			$files[] = $info->getPathname();
		}
	}
	sort( $files, SORT_STRING );
	foreach ( $files as $file ) {
		$source = file_get_contents( $file );
		if ( ! is_string( $source ) ) {
			continue;
		}
		foreach ( wp_mem_literal_call_user_func_in_source( $source ) as $hit ) {
			$relative     = substr( $file, strlen( dirname( $directory ) ) + 1 );
			$violations[] = $relative . ':' . $hit['line'] . ': ' . $hit['call'] . ' uses a literal callable';
		}
	}
	return $violations;
}

function wp_mem_literal_call_user_func_in_source( string $source ): array {
	$tokens = token_get_all( $source );
	$count  = count( $tokens );
	$hits   = array();
	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] ) {
			continue;
		}
		$name = strtolower( $tokens[ $i ][1] );
		if ( 'call_user_func' !== $name && 'call_user_func_array' !== $name ) {
			continue;
		}
		$open = wp_mem_literal_call_user_func_skip( $tokens, $i + 1 );
		if ( $open >= $count || '(' !== wp_mem_literal_call_user_func_text( $tokens[ $open ] ) ) {
			continue;
		}
		$arg = wp_mem_literal_call_user_func_skip( $tokens, $open + 1 );
		if ( wp_mem_literal_call_user_func_is_literal_callable( $tokens, $arg ) ) {
			$hits[] = array(
				'line' => (int) $tokens[ $i ][2],
				'call' => $tokens[ $i ][1],
			);
		}
	}
	return $hits;
}

function wp_mem_literal_call_user_func_is_literal_callable( array $tokens, int $index ): bool {
	$count = count( $tokens );
	if ( $index >= $count ) {
		return false;
	}
	if ( is_array( $tokens[ $index ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $index ][0] ) {
		return true;
	}
	$text = wp_mem_literal_call_user_func_text( $tokens[ $index ] );
	if ( '[' === $text ) {
		return wp_mem_literal_call_user_func_is_literal_pair( $tokens, $index + 1, ']' );
	}
	if ( is_array( $tokens[ $index ] ) && T_ARRAY === $tokens[ $index ][0] ) {
		$open = wp_mem_literal_call_user_func_skip( $tokens, $index + 1 );
		if ( $open < $count && '(' === wp_mem_literal_call_user_func_text( $tokens[ $open ] ) ) {
			return wp_mem_literal_call_user_func_is_literal_pair( $tokens, $open + 1, ')' );
		}
	}
	return false;
}

function wp_mem_literal_call_user_func_is_literal_pair( array $tokens, int $index, string $close ): bool {
	$count = count( $tokens );
	$first = wp_mem_literal_call_user_func_skip( $tokens, $index );
	if ( $first >= $count || ! is_array( $tokens[ $first ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $first ][0] ) {
		return false;
	}
	$comma = wp_mem_literal_call_user_func_skip( $tokens, $first + 1 );
	if ( $comma >= $count || ',' !== wp_mem_literal_call_user_func_text( $tokens[ $comma ] ) ) {
		return false;
	}
	$second = wp_mem_literal_call_user_func_skip( $tokens, $comma + 1 );
	if ( $second >= $count || ! is_array( $tokens[ $second ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $second ][0] ) {
		return false;
	}
	$end = wp_mem_literal_call_user_func_skip( $tokens, $second + 1 );
	return $end < $count && $close === wp_mem_literal_call_user_func_text( $tokens[ $end ] );
}

function wp_mem_literal_call_user_func_skip( array $tokens, int $index ): int {
	$count = count( $tokens );
	while ( $index < $count && is_array( $tokens[ $index ] ) && in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
		++$index;
	}
	return $index;
}

function wp_mem_literal_call_user_func_text( mixed $token ): string {
	return is_array( $token ) ? (string) $token[1] : (string) $token;
}
