<?php
/**
 * The secrets deny-list (plan principle 10).
 *
 * One list for every write door: captures redact matches before storing a
 * transcript chunk; `memory/remember` and stage 1 quarantine a memory whose
 * text still matches. Patterns are anchored on credential shapes, not on
 * entropy, so ordinary prose and hashes stay untouched.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

final class Secrets {

	/**
	 * Pattern name => PCRE. A named group `keep` is preserved in front of the
	 * redaction marker, so a reader still sees which header or URL it was.
	 * Order matters: more specific shapes run first.
	 *
	 * @var array<string, string>
	 */
	private const PATTERNS = array(
		'private_key_block'       => '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----(?:[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----|(?:\s*[A-Za-z0-9+\/=]{16,})*)/',
		'anthropic_key'           => '/\bsk-ant-[A-Za-z0-9_\-]{20,}/',
		'openai_key'              => '/\bsk-(?!ant-)(?:proj-|svcacct-|admin-)?[A-Za-z0-9_\-]{20,}/',
		'github_token'            => '/\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{40,})/',
		'slack_token'             => '/\bxox[abposr]-[A-Za-z0-9\-]{10,}/',
		'aws_access_key'          => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
		'google_api_key'          => '/\bAIza[0-9A-Za-z_\-]{35}\b/',
		'stripe_key'              => '/\b(?:sk|rk)_(?:live|test)_[0-9A-Za-z]{16,}/',
		'jwt'                     => '/\beyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}/',
		'authorization_header'    => '/(?<keep>\b(?:proxy-)?authorization\s*[:=]\s*["\']?(?:bearer|basic|token)\s+)[A-Za-z0-9._~+\/=\-]{8,}/i',
		'bearer_token'            => '/(?<keep>\bbearer\s+)[A-Za-z0-9._~+\/\-]{20,}=*/i',
		'url_credentials'         => '/(?<keep>\b[a-z][a-z0-9+.\-]*:\/\/)[^\/\s:@]+:[^\/\s@]+@/i',
		'application_password'    => '/\b[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}\b/',
		'env_assignment'          => '/(?<keep>^[ \t]*(?:export[ \t]+)?[A-Z][A-Z0-9_]*(?:KEY|TOKEN|SECRET|PASSWORD|PASSWD|CREDENTIALS?)[A-Z0-9_]*[ \t]*=[ \t]*["\']?)[^\s"\']{8,}/m',
		'json_secret_field'       => '/(?<keep>["\']?(?:api[_-]?key|client[_-]?secret|access[_-]?token|refresh[_-]?token|secret|password|passwd)["\']?\s*:\s*["\'])[^"\'\s]{8,}(?=["\'])/i',
	);

	/**
	 * Replaces every match with `[REDACTED:<pattern>]`.
	 *
	 * @return array{text: string, counts: array<string, int>, total: int}
	 */
	public static function redact( string $text ): array {
		$counts = array();
		foreach ( self::PATTERNS as $name => $pattern ) {
			$count = 0;
			$text  = (string) preg_replace_callback(
				$pattern,
				static function ( array $match ) use ( $name, &$count ): string {
					if ( ! self::is_credential( $name, $match[0] ) ) {
						return $match[0];
					}
					++$count;
					return ( $match['keep'] ?? '' ) . '[REDACTED:' . $name . ']';
				},
				$text
			);
			if ( $count > 0 ) {
				$counts[ $name ] = $count;
			}
		}

		return array(
			'text'   => $text,
			'counts' => $counts,
			'total'  => array_sum( $counts ),
		);
	}

	/**
	 * Names of the patterns that match, in list order; empty when clean.
	 *
	 * @return list<string>
	 */
	public static function find( string $text ): array {
		$found = array();
		foreach ( self::PATTERNS as $name => $pattern ) {
			if ( preg_match_all( $pattern, $text, $matches ) < 1 ) {
				continue;
			}
			foreach ( $matches[0] as $candidate ) {
				if ( self::is_credential( $name, $candidate ) ) {
					$found[] = $name;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Second look for the two shapes that also occur in ordinary text.
	 * Application Passwords are 24 random characters from [A-Za-z0-9], so a
	 * real one mixes classes; six four-letter words in a row do not. An
	 * `sk-` key carries digits and capitals; a kebab-case name does not.
	 */
	private static function is_credential( string $name, string $candidate ): bool {
		if ( 'application_password' === $name ) {
			$chars = str_replace( ' ', '', $candidate );
			return preg_match_all( '/\d/', $chars ) >= 1
				&& preg_match_all( '/[A-Z]/', $chars ) >= 2
				&& preg_match_all( '/[a-z]/', $chars ) >= 2;
		}
		if ( 'openai_key' === $name ) {
			return 1 === preg_match( '/\d/', $candidate ) && 1 === preg_match( '/[A-Z]/', $candidate );
		}
		return true;
	}

	/**
	 * @return list<string>
	 */
	public static function pattern_names(): array {
		return array_keys( self::PATTERNS );
	}
}
