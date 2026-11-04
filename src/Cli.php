<?php
/**
 * `wp memory <verb>`: one WP-CLI command per registered ability.
 *
 * The commands are generated from `Abilities::definitions()`, so the verb
 * list exists once (eng review A5), and they run the ability itself through
 * `wp_get_ability()->execute()`, never its callback. Every agent verb needs
 * WP-CLI's global `--user` (eng review D16): without a WordPress user there
 * is no principal for the permission check or the provenance.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use WP_CLI;
use WP_Error;

final class Cli {

	private const PREFIX = 'memory/';

	public static function register(): void {
		foreach ( Abilities::definitions() as $name => $definition ) {
			$verb = substr( $name, strlen( self::PREFIX ) );
			WP_CLI::add_command(
				'memory ' . $verb,
				static function ( array $args, array $assoc_args ) use ( $name, $definition ): void {
					unset( $args );
					self::run( $name, $definition, $assoc_args, static fn (): string => (string) stream_get_contents( STDIN ) );
				},
				array(
					'shortdesc' => self::first_sentence( (string) $definition['description'] ),
					'synopsis'  => self::synopsis( $definition ),
				)
			);
		}
	}

	/**
	 * @param array<string, mixed> $definition
	 * @param array<string, mixed> $assoc_args
	 * @param callable(): string   $read_stdin
	 */
	public static function run( string $name, array $definition, array $assoc_args, callable $read_stdin ): void {
		$verb = substr( $name, strlen( self::PREFIX ) );
		if ( get_current_user_id() < 1 ) {
			WP_CLI::error( "wp memory {$verb} needs --user=<agent user>: every agent verb runs as a named WordPress user." );
		}

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : null;
		unset( $assoc_args['format'] );
		$input = self::input( $verb, $definition, $assoc_args, $read_stdin );

		$ability = wp_get_ability( $name );
		if ( null === $ability ) {
			WP_CLI::error( "The ability {$name} is not registered. Is the Abilities API available (WordPress 6.9+)?" );
		}
		$result = $ability->execute( isset( $definition['input_schema'] ) ? $input : null );
		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
		}

		if ( is_string( $result ) && 'json' !== $format ) {
			WP_CLI::line( $result );
			return;
		}
		WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Builds the WP-CLI synopsis from the ability's input schema.
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array<string, mixed>>
	 */
	public static function synopsis( array $definition ): array {
		$schema   = (array) ( $definition['input_schema'] ?? array() );
		$required = (array) ( $schema['required'] ?? array() );
		$synopsis = array();
		foreach ( (array) ( $schema['properties'] ?? array() ) as $property => $spec ) {
			$entry = array(
				'type'        => 'assoc',
				'name'        => (string) $property,
				// `content` may also come from stdin with --content=-.
				'optional'    => 'content' === $property || ! in_array( $property, $required, true ),
				'description' => (string) ( $spec['description'] ?? $property ),
			);
			if ( isset( $spec['enum'] ) ) {
				$entry['options'] = array_values( (array) $spec['enum'] );
			}
			$synopsis[] = $entry;
		}
		$synopsis[] = array(
			'type'        => 'assoc',
			'name'        => 'format',
			'optional'    => true,
			'options'     => array( 'json', 'text' ),
			'description' => 'json for structured replies (the default), text for the raw skill.',
		);
		return $synopsis;
	}

	/**
	 * @param array<string, mixed> $definition
	 * @param array<string, mixed> $assoc_args
	 * @param callable(): string   $read_stdin
	 * @return array<string, mixed>
	 */
	private static function input( string $verb, array $definition, array $assoc_args, callable $read_stdin ): array {
		$properties = (array) ( $definition['input_schema']['properties'] ?? array() );
		$input      = array();
		foreach ( $assoc_args as $key => $value ) {
			if ( ! isset( $properties[ $key ] ) ) {
				WP_CLI::error( "wp memory {$verb} has no --{$key} option." );
			}
			$input[ $key ] = self::coerce( (string) ( $properties[ $key ]['type'] ?? 'string' ), $value );
		}
		if ( isset( $input['content'] ) && '-' === $input['content'] ) {
			$input['content'] = $read_stdin();
		}
		return $input;
	}

	private static function coerce( string $type, mixed $value ): mixed {
		switch ( $type ) {
			case 'integer':
				return false !== filter_var( $value, FILTER_VALIDATE_INT ) ? (int) $value : $value;
			case 'number':
				return is_numeric( $value ) ? (float) $value : $value;
			case 'boolean':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? $value;
			default:
				return is_string( $value ) ? $value : (string) $value;
		}
	}

	private static function first_sentence( string $text ): string {
		$end = strpos( $text, '. ' );
		return false === $end ? $text : substr( $text, 0, $end + 1 );
	}
}
