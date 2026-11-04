<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use WpMem\Secrets;
use WpMem\Tests\TestCase;

/**
 * Credential-shaped fixtures are assembled at runtime so that no file in the
 * repository contains a string a secret scanner would flag.
 */
final class SecretsTest extends TestCase {

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function shapes(): array {
		$alnum = str_repeat( 'a1B2', 12 );
		return array(
			'anthropic key'        => array( 'key: sk' . '-ant-api03-' . $alnum, 'anthropic_key', 'key: [REDACTED:anthropic_key]' ),
			'openai key'           => array( 'OPENAI sk' . '-proj-' . $alnum . ' end', 'openai_key', 'OPENAI [REDACTED:openai_key] end' ),
			'github token'         => array( 'token gh' . 'p_' . substr( $alnum, 0, 36 ), 'github_token', 'token [REDACTED:github_token]' ),
			'github fine-grained'  => array( 'github' . '_pat_' . $alnum, 'github_token', '[REDACTED:github_token]' ),
			'slack token'          => array( 'xo' . 'xb-1234567890-abcdefghij', 'slack_token', '[REDACTED:slack_token]' ),
			'aws access key'       => array( 'id AK' . 'IA' . 'ABCDEFGHIJKLMNOP', 'aws_access_key', 'id [REDACTED:aws_access_key]' ),
			'google api key'       => array( 'AI' . 'za' . str_repeat( 'Q', 35 ), 'google_api_key', '[REDACTED:google_api_key]' ),
			'stripe key'           => array( 'sk' . '_live_' . substr( $alnum, 0, 24 ), 'stripe_key', '[REDACTED:stripe_key]' ),
			'authorization header' => array( 'Authorization: Bearer ' . $alnum, 'authorization_header', 'Authorization: Bearer [REDACTED:authorization_header]' ),
			'bare bearer token'    => array( 'curl -H "x: Bearer ' . $alnum . '"', 'bearer_token', 'curl -H "x: Bearer [REDACTED:bearer_token]"' ),
			'url credentials'      => array( 'git clone https://paolo:hunter2hunter2@github.com/x/y.git', 'url_credentials', 'git clone https://[REDACTED:url_credentials]github.com/x/y.git' ),
			'application password' => array( 'app pw abcd EFGH 1234 ijkl MNOP 5678 ok', 'application_password', 'app pw [REDACTED:application_password] ok' ),
			'env assignment'       => array( "PATH=/usr/bin\nexport OPENAI_API_KEY_BACKUP=" . 'x9y8' . 'z7w6v5u4' . "\n", 'env_assignment', "PATH=/usr/bin\nexport OPENAI_API_KEY_BACKUP=[REDACTED:env_assignment]\n" ),
			'json secret field'    => array( '{"client_secret": "' . 'abcd' . 'efgh1234"}', 'json_secret_field', '{"client_secret": "[REDACTED:json_secret_field]"}' ),
		);
	}

	#[DataProvider( 'shapes' )]
	public function test_each_credential_shape_is_redacted_with_its_pattern_name( string $input, string $pattern, string $expected ): void {
		$result = Secrets::redact( $input );

		$this->assertSame( $expected, $result['text'] );
		$this->assertSame( 1, $result['counts'][ $pattern ] ?? 0 );
		$this->assertContains( $pattern, Secrets::find( $input ) );
	}

	public function test_a_private_key_block_is_removed_whole(): void {
		$block = '-----BEGIN OPENSSH ' . "PRIVATE KEY-----\n" . str_repeat( 'b3BlbnNzaC1rZXktdjEAAAAA', 3 ) . "\n-----END OPENSSH PRIVATE KEY-----";

		$result = Secrets::redact( "before\n" . $block . "\nafter" );

		$this->assertSame( "before\n[REDACTED:private_key_block]\nafter", $result['text'] );
	}

	public function test_a_truncated_private_key_block_still_loses_its_body(): void {
		$result = Secrets::redact( '-----BEGIN RSA ' . "PRIVATE KEY-----\n" . str_repeat( 'MIIEowIBAAKCAQEA', 2 ) . "\n(truncated)" );

		$this->assertStringNotContainsString( 'MIIEowIBAAKCAQEA', $result['text'] );
		$this->assertStringContainsString( '(truncated)', $result['text'] );
	}

	public function test_clean_text_comes_back_byte_for_byte(): void {
		$text = "Decided: deploy to staging only. Commit 1962ec159b25cd50416a3f148346af4c7db7fb73 ✅\n\n```php\n\$key = getenv( 'KEY' );\n```\n";

		$result = Secrets::redact( $text );

		$this->assertSame( $text, $result['text'] );
		$this->assertSame( 0, $result['total'] );
		$this->assertSame( array(), Secrets::find( $text ) );
	}

	public function test_ordinary_text_with_credential_like_shapes_is_left_alone(): void {
		$text = "Six words: this that with some more text.\nSee sk-plugin-architecture-review-notes for the branch.";

		$result = Secrets::redact( $text );

		$this->assertSame( $text, $result['text'] );
		$this->assertSame( array(), Secrets::find( $text ) );
	}

	public function test_an_anthropic_key_is_reported_once_not_also_as_an_openai_key(): void {
		$text = 'sk' . '-ant-api03-' . str_repeat( 'Q7', 20 );

		$this->assertSame( array( 'anthropic_key' ), Secrets::find( $text ) );
		$this->assertSame( array( 'anthropic_key' => 1 ), Secrets::redact( $text )['counts'] );
	}

	public function test_counts_add_up_across_patterns(): void {
		$text = 'gh' . 'p_' . str_repeat( 'Z', 36 ) . ' and gh' . 'o_' . str_repeat( 'Y', 36 ) . ' and AK' . 'IA' . 'QRSTUVWXYZ234567';

		$result = Secrets::redact( $text );

		$this->assertSame( array( 'github_token' => 2, 'aws_access_key' => 1 ), $result['counts'] );
		$this->assertSame( 3, $result['total'] );
	}
}
