<?php

if ( ! class_exists( 'Two_Factor_Core' ) ) {
	class Two_Factor_Core {
		public const PROVIDER_USER_META_KEY = '_two_factor_provider';

		public static function is_user_using_two_factor( mixed $user = null ): bool {
			return false;
		}

		public static function is_current_user_session_two_factor(): int|false {
			return false;
		}

		public static function get_available_providers_for_user( mixed $user = null ): array|WP_Error {
			return array();
		}

		public static function get_supported_providers_for_user( mixed $user = null ): array {
			return array();
		}

		public static function get_primary_provider_for_user( mixed $user = null ): object|null {
			return null;
		}

		public static function get_user_two_factor_revalidate_url( bool $interim = false ): string {
			return '';
		}

		public static function enable_provider_for_user( int $user_id, string $new_provider ): bool {
			return false;
		}

		public static function is_user_api_login_enabled( int $user_id ): bool {
			return false;
		}
	}
}

if ( ! class_exists( 'Two_Factor_Provider' ) ) {
	abstract class Two_Factor_Provider {
		public static function get_instance(): static {
			return new static();
		}

		public function get_key(): string {
			return static::class;
		}

		public function get_label(): string {
			return '';
		}

		public function is_available_for_user( WP_User $user ): bool {
			return false;
		}
	}
}

if ( ! class_exists( 'Two_Factor_Totp' ) ) {
	class Two_Factor_Totp extends Two_Factor_Provider {
		public static function generate_key( int $bitsize = 160 ): string {
			return '';
		}

		public static function calc_totp( string $key, mixed $step_count = false, int $digits = 6, string $hash = 'sha1', int $time_step = 30 ): string {
			return '';
		}

		public static function is_valid_authcode( string $key, string $authcode, string $hash = 'sha1', int $time_step = 30 ): bool {
			return false;
		}

		public function set_user_totp_key( int $user_id, string $key ): bool {
			return false;
		}

		public function validate_code_for_user( WP_User $user, string $code ): bool {
			return false;
		}
	}
}

if ( ! class_exists( 'Two_Factor_Email' ) ) {
	class Two_Factor_Email extends Two_Factor_Provider {
		public function generate_and_email_token( WP_User $user ): bool {
			return false;
		}

		public function validate_token( int $user_id, string $token ): bool {
			return false;
		}
	}
}

if ( ! class_exists( 'Two_Factor_Backup_Codes' ) ) {
	class Two_Factor_Backup_Codes extends Two_Factor_Provider {
		public static function codes_remaining_for_user( WP_User $user ): int {
			return 0;
		}

		public function validate_code( WP_User $user, string $code ): bool {
			return false;
		}
	}
}
