<?php
/**
 * Stand-ins for the WordPress classes the plugin uses, with the behaviour the
 * unit tests rely on. They are loaded only when WordPress is absent.
 *
 * @package WpMem
 */

declare(strict_types=1);

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal WP_Error: one code, one message, optional data.
	 */
	class WP_Error {
		/** @var array<string, array<int, string>> */
		public array $errors = array();
		/** @var array<string, mixed> */
		public array $error_data = array();

		public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
			if ( '' === $code ) {
				return;
			}
			$this->errors[ $code ][] = $message;
			if ( '' !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}

		public function get_error_code(): string {
			$codes = array_keys( $this->errors );
			return (string) ( $codes[0] ?? '' );
		}

		public function get_error_message(): string {
			$code = $this->get_error_code();
			return (string) ( $this->errors[ $code ][0] ?? '' );
		}

		public function get_error_data(): mixed {
			return $this->error_data[ $this->get_error_code() ] ?? null;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	/**
	 * Minimal WP_Post with the fields the plugin reads.
	 */
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'post';
		public string $post_status = 'publish';
		public string $post_title = '';
		public string $post_content = '';
		public string $post_content_filtered = '';
		public string $post_author = '0';
		public int $post_parent = 0;
		public string $post_date = '0000-00-00 00:00:00';
		public string $post_date_gmt = '0000-00-00 00:00:00';
		public string $post_modified_gmt = '0000-00-00 00:00:00';

		/**
		 * @param array<string, mixed> $fields
		 */
		public function __construct( array $fields = array() ) {
			foreach ( $fields as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_Application_Passwords' ) ) {
	/**
	 * Minimal WP_Application_Passwords: tests put passwords in $passwords.
	 */
	class WP_Application_Passwords {
		/** @var array<int, array<string, array<string, mixed>>> user id => uuid => password */
		public static array $passwords = array();

		/**
		 * @return array<string, mixed>|null
		 */
		public static function get_user_application_password( int $user_id, string $uuid ): ?array {
			return self::$passwords[ $user_id ][ $uuid ] ?? null;
		}
	}
}

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * Minimal WP_CLI: records commands and lines; error() throws instead of exiting.
	 */
	class WP_CLI {
		/** @var array<string, array{callable, array<string, mixed>}> */
		public static array $commands = array();
		/** @var list<string> */
		public static array $lines = array();

		/**
		 * @param array<string, mixed> $args
		 */
		public static function add_command( string $name, callable $callable, array $args = array() ): bool {
			self::$commands[ $name ] = array( $callable, $args );
			return true;
		}

		public static function line( string $message = '' ): void {
			self::$lines[] = $message;
		}

		public static function error( string $message ): never {
			throw new RuntimeException( $message );
		}

		public static function reset(): void {
			self::$commands = array();
			self::$lines    = array();
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Minimal WP_REST_Request: headers are canonicalized as core does.
	 */
	class WP_REST_Request {
		/** @var array<string, string> */
		private array $headers = array();

		private string $body = '';

		/**
		 * @param array<string, string> $headers
		 */
		public function __construct( array $headers = array(), string $body = '' ) {
			foreach ( $headers as $name => $value ) {
				$this->headers[ strtolower( str_replace( '-', '_', $name ) ) ] = $value;
			}
			$this->body = $body;
		}

		public function get_header( string $key ): ?string {
			return $this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] ?? null;
		}

		public function get_body(): string {
			return $this->body;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Minimal WP_REST_Response: data, status and headers.
	 */
	class WP_REST_Response {
		/** @var array<string, string> */
		public array $headers = array();

		public function __construct( public mixed $data = null, public int $status = 200 ) {}

		public function header( string $key, string $value ): void {
			$this->headers[ $key ] = $value;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function get_data(): mixed {
			return $this->data;
		}
	}
}
