<?php
require __DIR__ . '/hooks.php';
if ( ! class_exists( 'WP_Post' ) ) {
	require_once ABSPATH . 'wp-includes/class-wp-post.php';
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	require_once ABSPATH . 'wp-includes/rest-api/class-wp-rest-request.php';
}
if ( ! class_exists( 'WP_REST_Server' ) ) {
	require_once ABSPATH . 'wp-includes/rest-api/class-wp-rest-server.php';
}
if ( ! class_exists( 'WP_Block' ) ) {
	class WP_Block {
	}
}

$plugin_root  = dirname( __DIR__, 2 );
$filter_hooks = array();
$scan_files   = array_merge( array( $plugin_root . '/wp-mem.php' ), glob( $plugin_root . '/includes/*.php' ) ?: array(), glob( $plugin_root . '/includes/*/*.php' ) ?: array() );
foreach ( $scan_files as $scan_file ) {
	$source = file_get_contents( $scan_file );
	if ( ! is_string( $source ) ) {
		continue;
	}
	$tokens = token_get_all( $source );
	$count  = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 'add_filter' !== $tokens[ $i ][1] ) {
			continue;
		}
		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( $j >= $count || '(' !== $tokens[ $j ] ) {
			continue;
		}
		++$j;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( $j < $count && is_array( $tokens[ $j ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $j ][0] ) {
			$filter_hooks[ trim( $tokens[ $j ][1], "'\"" ) ] = true;
		}
	}
}

$checked  = 0;
$failures = array();

foreach ( $wp_filter as $hook_name => $hook ) {
	if ( empty( $filter_hooks[ $hook_name ] ) || ! $hook instanceof WP_Hook ) {
		continue;
	}
	foreach ( $hook->callbacks as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$callback = $entry['function'];
			if ( ! is_callable( $callback ) ) {
				continue;
			}
			try {
				$reflection = is_array( $callback )
					? new ReflectionMethod( $callback[0], $callback[1] )
					: new ReflectionFunction( $callback );
			} catch ( ReflectionException $exception ) {
				continue;
			}
			$file = (string) $reflection->getFileName();
			if ( '' === $file || ! str_starts_with( $file, $plugin_root ) ) {
				continue;
			}
			$args   = array( null );
			$params = $reflection->getParameters();
			$needed = max( 1, (int) $entry['accepted_args'] );
			for ( $i = 1; $i < $needed; $i++ ) {
				$param = $params[ $i ] ?? null;
				$type  = $param && $param->hasType() ? (string) $param->getType() : '';
				if ( str_contains( $type, 'int' ) ) {
					$args[] = 0;
				} elseif ( str_contains( $type, 'string' ) ) {
					$args[] = '';
				} elseif ( str_contains( $type, 'array' ) ) {
					$args[] = array();
				} elseif ( str_contains( $type, 'bool' ) ) {
					$args[] = false;
				} elseif ( str_contains( $type, 'WP_REST_Request' ) ) {
					$args[] = new WP_REST_Request();
				} elseif ( str_contains( $type, 'WP_REST_Server' ) ) {
					$args[] = new WP_REST_Server();
				} elseif ( str_contains( $type, 'WP_Post' ) ) {
					$args[] = new WP_Post( (object) array( 'ID' => 0 ) );
				} elseif ( str_contains( $type, 'WP_Block' ) ) {
					$args[] = new WP_Block();
				} elseif ( $param && $param->allowsNull() ) {
					$args[] = null;
				} else {
					$args[] = null;
				}
			}
			++$checked;
			try {
				$callback( ...$args );
			} catch ( TypeError $error ) {
				$failures[] = $hook_name . ': ' . $error->getMessage();
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
	}
}

if ( $checked < 1 ) {
	fwrite( STDERR, "No plugin filter callbacks were registered.\n" );
	exit( 1 );
}

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'Called ' . $checked . " plugin filter callbacks with null and saw no TypeError.\n";
