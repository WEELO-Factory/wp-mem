import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import { extractSrcsetUrls, isSafeLinkUrl, isSafeUrl } from '../src/shared/url.mjs';

const sharedPhp = fileURLToPath(new URL('../includes/shared.php', import.meta.url));

/**
 * Shared PHP/JS URL-safety fixture (#601).
 *
 * @type {Array<{ url: string, allowEmpty?: boolean, allowTel?: boolean, allowMailto?: boolean, allowHash?: boolean, expected: boolean }>}
 */
const FIXTURES = [
	{ url: '/docs/guide', expected: true },
	{ url: './relative', expected: true },
	{ url: '../up', expected: true },
	{ url: '#section', expected: true },
	{ url: '?page_id=12', expected: true },
	{ url: 'https://example.com/path', expected: true },
	{ url: 'http://example.com', expected: true },
	{ url: 'https://my_host.example.com', expected: true },
	{ url: 'https://example.com.', expected: true },
	{ url: 'https://exämple.com', expected: true },
	{ url: 'https://İstanbul.com', expected: true },
	{ url: `https://${'ä'.repeat(32)}.com`, expected: true },
	{ url: 'https://faß.example', expected: true },
	{ url: `https://${'ß'.repeat(32)}.com`, expected: true },
	{ url: 'https://ab--cd.com', expected: true },
	{ url: 'https://xn--exmple-cua.com', expected: true },
	{ url: 'mailto:editor@example.com', expected: true },
	{ url: 'mailto:editor@example.com', allowMailto: false, expected: false },
	{ url: '#section', allowHash: false, expected: false },
	{ url: 'tel:+15551212', allowTel: false, expected: false },
	{ url: 'tel:+15551212', allowTel: true, expected: true },
	{ url: '', allowEmpty: false, expected: false },
	{ url: '', allowEmpty: true, expected: true },
	{ url: 'https://', expected: false },
	{ url: 'https:///evil.com', expected: false },
	{ url: 'http:evil.com', expected: false },
	{ url: 'https://\\evil.com', expected: false },
	{ url: '/&#47;evil.com', expected: false },
	{ url: '/&#92;evil.com', expected: false },
	{ url: '/&#x2f;evil.com', expected: false },
	{ url: '/&#x5c;evil.com', expected: false },
	{ url: '/&sol;evil.com', expected: false },
	{ url: '/&bsol;evil.com', expected: false },
	{ url: 'javascript:alert(1)', expected: false },
	{ url: 'javascript&nbsp;:alert(1)', expected: false },
	{ url: 'javascript\u00a0:alert(1)', expected: false },
	{ url: 'java&nbsp;script:alert(1)', expected: false },
	{ url: '\u00a0javascript:alert(1)', expected: false },
	{ url: 'java\u007fscript:alert(1)', expected: false },
	{ url: '/docs/a\u007fb', expected: false },
	{ url: '/docs/guide&constructor;x', expected: true },
	{ url: 'https://example.com/path&constructor;x', expected: true },
	{ url: 'foo bar:baz', expected: false },
	{ url: 'https://[invalid', expected: false },
	{ url: '//evil.com', expected: false },
	{ url: 'data:text/html,hi', expected: false },
];

function runPhp(cases) {
	const code = `
		define('ABSPATH', dirname($argv[1]) . '/');
		require $argv[1];
		$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		$out = array();
		foreach ($cases as $case) {
			$policy = array(
				'allow_empty' => ! empty($case['allowEmpty']),
				'allow_tel' => ! empty($case['allowTel']),
				'allow_mailto' => ! array_key_exists('allowMailto', $case) || ! empty($case['allowMailto']),
				'allow_hash' => ! array_key_exists('allowHash', $case) || ! empty($case['allowHash']),
			);
			$out[] = wp_mem_is_safe_url((string) $case['url'], $policy);
		}
		echo json_encode($out, JSON_THROW_ON_ERROR);
	`;
	const raw = execFileSync('php', ['-r', code, sharedPhp], {
		input: JSON.stringify(cases),
		encoding: 'utf8',
	});
	return JSON.parse(raw);
}

test('#601 PHP and JS URL safety validators agree on the shared fixture', () => {
	const phpResults = runPhp(FIXTURES);
	assert.equal(phpResults.length, FIXTURES.length);

	for (let i = 0; i < FIXTURES.length; i += 1) {
		const fixture = FIXTURES[i];
		const policy = {
			allowEmpty: fixture.allowEmpty === true,
			allowTel: fixture.allowTel === true,
			allowMailto: fixture.allowMailto !== false,
			allowHash: fixture.allowHash !== false,
		};
		const js = isSafeUrl(fixture.url, policy);
		const php = phpResults[i];
		assert.equal(
			js,
			fixture.expected,
			`JS verdict mismatch for ${JSON.stringify(fixture)}`
		);
		assert.equal(
			php,
			fixture.expected,
			`PHP verdict mismatch for ${JSON.stringify(fixture)}`
		);
		assert.equal(js, php, `PHP/JS divergence for ${JSON.stringify(fixture)}`);
	}
});

test('#601 PHP rejects invalid UTF-8 URLs that hide obfuscated javascript schemes', () => {
	const phpSafe = execFileSync(
		'php',
		[
			'-r',
			`
			define('ABSPATH', dirname($argv[1]) . '/');
			require $argv[1];
			$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
			$out = array();
			foreach ($cases as $b64) {
				$out[] = wp_mem_is_safe_url(base64_decode($b64), array('allow_empty' => false, 'allow_tel' => false));
			}
			echo json_encode($out, JSON_THROW_ON_ERROR);
			`,
			sharedPhp,
		],
		{
			encoding: 'utf8',
			input: JSON.stringify([
				Buffer.from('javascript\u00a0:alert(1)', 'utf8').toString('base64'),
				Buffer.concat([Buffer.from('javascript\u00a0:alert(1)', 'utf8'), Buffer.from([0xff])]).toString('base64'),
				Buffer.concat([Buffer.from('java\u00a0script:alert(1)', 'utf8'), Buffer.from([0xff])]).toString('base64'),
				Buffer.concat([Buffer.from('/docs/guide', 'utf8'), Buffer.from([0xff])]).toString('base64'),
			]),
		}
	);
	assert.deepEqual(JSON.parse(phpSafe), [false, false, false, false]);
});

test('#601 isSafeLinkUrl allows tel by default and extractSrcsetUrls parses WHATWG candidates', () => {
	assert.equal(isSafeLinkUrl('tel:+15551212'), true);
	assert.equal(isSafeUrl('tel:+15551212'), false);
	const srcsetSample =
		'https://cdn.example.invalid/img.jpg?resize=800,600 800w, a.png 1x, /b.png 2x, /\\evil.example/x.png 3x';
	const expectedSrcset = [
		'https://cdn.example.invalid/img.jpg?resize=800,600',
		'a.png',
		'/b.png',
		'/\\evil.example/x.png',
	];
	assert.deepEqual(extractSrcsetUrls(srcsetSample), expectedSrcset);

	const phpSrcset = execFileSync(
		'php',
		[
			'-r',
			`
			define('ABSPATH', dirname($argv[1]) . '/');
			require $argv[1];
			echo json_encode(wp_mem_extract_srcset_urls($argv[2]), JSON_THROW_ON_ERROR);
			`,
			sharedPhp,
			srcsetSample,
		],
		{ encoding: 'utf8' }
	);
	assert.deepEqual(JSON.parse(phpSrcset), expectedSrcset);
});
