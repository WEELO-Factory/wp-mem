import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint.php');
const phpcsBin = join(rootDir, 'vendor', 'bin', 'phpcs');
const phpcsStandard = join(rootDir, 'phpcs.xml.dist');

// Documented suppression ceiling. Raise only when a new ignore is justified;
// lower it in the same change that removes suppressions.
const PHPCS_IGNORE_BUDGET = 82;
const BIOME_IGNORE_BUDGET = 1;
const SKIP_DIR_NAMES = new Set(['.git', 'vendor', 'node_modules']);
const LINTED_JS_TREES = ['src', 'scripts', 'tests'];
const LINTED_JS_FILE = /\.(mjs|jsx|js|ts|mts)$/;

function runPhpLint(args) {
	return spawnSync('php', [lintScript, ...args], {
		cwd: rootDir,
		encoding: 'utf8',
	});
}

function withTempPhpFile(contents, fn) {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-php-lint-'));
	const file = join(dir, 'sample.php');
	writeFileSync(file, contents, 'utf8');
	try {
		return fn(file);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
}

function walkFiles(dir, files = []) {
	for (const entry of readdirSync(dir)) {
		if (SKIP_DIR_NAMES.has(entry)) {
			continue;
		}
		const path = join(dir, entry);
		const stats = statSync(path);
		if (stats.isDirectory()) {
			walkFiles(path, files);
			continue;
		}
		if (stats.isFile()) {
			files.push(path);
		}
	}
	return files;
}

function countOccurrences(contents, needle) {
	let count = 0;
	let index = 0;
	while (true) {
		index = contents.indexOf(needle, index);
		if (index === -1) {
			return count;
		}
		count += 1;
		index += needle.length;
	}
}

const JS_REGEX_PREFIX_KEYWORDS = new Set([
	'return',
	'throw',
	'case',
	'typeof',
	'void',
	'delete',
	'new',
	'in',
	'of',
	'instanceof',
	'yield',
	'await',
	'else',
	'do',
]);

function skipJsString(contents, start) {
	const quote = contents[start];
	let index = start + 1;
	while (index < contents.length) {
		if (contents[index] === '\\') {
			index += 2;
			continue;
		}
		if (contents[index] === quote) {
			return index + 1;
		}
		index += 1;
	}
	return contents.length;
}

function previousJsToken(contents, index) {
	let cursor = index - 1;
	while (cursor >= 0 && /\s/.test(contents[cursor])) {
		cursor -= 1;
	}
	if (cursor < 0) {
		return '';
	}
	if (/[A-Za-z0-9_$]/.test(contents[cursor])) {
		let start = cursor;
		while (start >= 0 && /[A-Za-z0-9_$]/.test(contents[start])) {
			start -= 1;
		}
		return contents.slice(start + 1, cursor + 1);
	}
	return contents[cursor];
}

function isJsRegexStart(contents, index) {
	const token = previousJsToken(contents, index);
	if (!token) {
		return true;
	}
	if (JS_REGEX_PREFIX_KEYWORDS.has(token)) {
		return true;
	}
	return token.length === 1 && !/[A-Za-z0-9_$)\]]/.test(token);
}

function skipJsRegex(contents, start) {
	let index = start + 1;
	let inClass = false;
	while (index < contents.length) {
		const char = contents[index];
		if (char === '\\') {
			index += 2;
			continue;
		}
		if (char === '[') {
			inClass = true;
		} else if (char === ']') {
			inClass = false;
		} else if (char === '/' && !inClass) {
			return index + 1;
		} else if (char === '\n') {
			return index;
		}
		index += 1;
	}
	return contents.length;
}

function scanJs(contents, start = 0, stopAtUnmatchedBrace = false) {
	let count = 0;
	let index = start;
	let braceDepth = 0;
	while (index < contents.length) {
		const char = contents[index];
		if (stopAtUnmatchedBrace && char === '}' && braceDepth === 0) {
			return { count, index };
		}
		if (char === "'" || char === '"') {
			index = skipJsString(contents, index);
			continue;
		}
		if (char === '`') {
			const nested = scanJsTemplate(contents, index);
			count += nested.count;
			index = nested.index;
			continue;
		}
		if (char === '/' && contents[index + 1] === '/') {
			const lineEnd = contents.indexOf('\n', index);
			const line = contents.slice(index, lineEnd === -1 ? contents.length : lineEnd);
			if (/^\/\/\s*biome-ignore(?:-all|-start|-end)?\b/.test(line)) {
				count += 1;
			}
			index = lineEnd === -1 ? contents.length : lineEnd + 1;
			continue;
		}
		if (char === '/' && contents[index + 1] === '*') {
			const end = contents.indexOf('*/', index + 2);
			const comment = contents.slice(index, end === -1 ? contents.length : end + 2);
			if (/^\/\*\s*biome-ignore(?:-all|-start|-end)?\b/.test(comment)) {
				count += 1;
			}
			index = end === -1 ? contents.length : end + 2;
			continue;
		}
		if (char === '/' && isJsRegexStart(contents, index)) {
			index = skipJsRegex(contents, index);
			continue;
		}
		if (char === '{') {
			braceDepth += 1;
		} else if (char === '}') {
			braceDepth -= 1;
		}
		index += 1;
	}
	return { count, index };
}

function scanJsTemplate(contents, start) {
	let count = 0;
	let index = start + 1;
	while (index < contents.length) {
		if (contents[index] === '\\') {
			index += 2;
			continue;
		}
		if (contents[index] === '`') {
			return { count, index: index + 1 };
		}
		if (contents[index] === '$' && contents[index + 1] === '{') {
			const nested = scanJs(contents, index + 2, true);
			count += nested.count;
			index = nested.index + 1;
			continue;
		}
		index += 1;
	}
	return { count, index };
}

function countBiomeIgnoreDirectives(contents) {
	return scanJs(contents).count;
}

function countSuppressions(baseDir = rootDir) {
	let phpcsIgnore = 0;
	let biomeIgnore = 0;
	for (const file of walkFiles(baseDir)) {
		if (file.endsWith('.php')) {
			phpcsIgnore += countOccurrences(readFileSync(file, 'utf8'), 'phpcs:ignore');
		}
	}
	for (const tree of LINTED_JS_TREES) {
		const treeDir = join(baseDir, tree);
		if (!existsSync(treeDir)) {
			continue;
		}
		for (const file of walkFiles(treeDir)) {
			if (!LINTED_JS_FILE.test(file)) {
				continue;
			}
			biomeIgnore += countBiomeIgnoreDirectives(readFileSync(file, 'utf8'));
		}
	}
	return { phpcsIgnore, biomeIgnore };
}

function assertSuppressionBudget(kind, count, budget) {
	assert.ok(
		count <= budget,
		`${kind} count ${count} exceeds budget ${budget}. Remove the new suppression or raise the documented budget in tests/php-lint.test.mjs.`,
	);
	assert.ok(
		count >= budget,
		`${kind} count ${count} is below budget ${budget}. Tighten the documented budget in tests/php-lint.test.mjs to ${count}.`,
	);
}

function withTempLintTree(relativePath, contents, fn) {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-biome-budget-'));
	try {
		for (const tree of LINTED_JS_TREES) {
			mkdirSync(join(dir, tree), { recursive: true });
		}
		const file = join(dir, relativePath);
		mkdirSync(join(file, '..'), { recursive: true });
		writeFileSync(file, contents, 'utf8');
		return fn(dir);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
}

test('#465 PHP syntax check passes on valid PHP and fails on a syntax error', () => {
	withTempPhpFile("<?php\nfunction wp_mem_valid_fn(): int {\n\treturn 42;\n}\n", (file) => {
		const res = runPhpLint(['--syntax', file]);
		assert.equal(res.status, 0, res.stderr);
	});

	withTempPhpFile("<?php\nfunction wp_mem_broken_fn( {\n\treturn 42;\n}\n", (file) => {
		const res = runPhpLint(['--syntax', file]);
		assert.notEqual(res.status, 0, 'Expected php -l check to reject syntax errors');
		assert.match(res.stderr, /Parse error|syntax error/i);
	});
});

test('#465 phpcs:ignore check accepts documented suppressions and ignores string literals', () => {
	const validPhp = [
		'<?php',
		'// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display filter.',
		'/* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static verified HTML. */',
		'// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Pre-prepared clauses assembled below.',
		'// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared',
		"$doc = 'Example comment: // phpcs:ignore WordPress.Security.NonceVerification.Recommended';",
		'',
	].join('\n');

	withTempPhpFile(validPhp, (file) => {
		const res = runPhpLint(['--ignores', file]);
		assert.equal(res.status, 0, res.stderr);
	});
});

test('#465 phpcs:ignore check rejects undocumented suppressions across comment forms', () => {
	const cases = [
		['missing reason', "<?php\n// phpcs:ignore WordPress.Security.NonceVerification.Recommended\n"],
		['bare phpcs:ignore', "<?php\n// phpcs:ignore\n"],
		['empty reason after --', "<?php\n// phpcs:ignore WordPress.Security.NonceVerification.Recommended --   \n"],
		['block comment without reason', "<?php\n/* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped */\n"],
		['phpcs:disable without reason', "<?php\n// phpcs:disable WordPress.Security.NonceVerification.Recommended\n"],
		['phpcs:ignoreFile without reason', "<?php\n// phpcs:ignoreFile\n"],
	];

	for (const [label, source] of cases) {
		withTempPhpFile(source, (file) => {
			const res = runPhpLint(['--ignores', file]);
			assert.notEqual(res.status, 0, `Expected failure for case: ${label}`);
			assert.match(res.stderr, /requires a `-- <reason>` explanation/);
		});
	}
});

test('#465 repository PHP files pass syntax and phpcs:ignore reason checks', () => {
	const res = runPhpLint(['--syntax', '--ignores']);
	assert.equal(res.status, 0, res.stderr);
});

test('#649 duplicate read-helper lint fails on a reintroduced helper and names the canonical fix', () => {
	const lint = join(rootDir, 'scripts', 'php-lint-read-helpers.php');
	withTempPhpFile("<?php\nfunction wp_mem_example_can_read_page( $post ): bool {\n\treturn false;\n}\n", (file) => {
		const res = spawnSync('php', [lint, file], { cwd: rootDir, encoding: 'utf8' });
		assert.notEqual(res.status, 0, res.stdout);
		assert.match(res.stderr, /wp_mem_permissions_can_read_document\(\)/);
		assert.match(res.stderr, /wp_mem_example_can_read_page/);
	});
	withTempPhpFile("<?php\nfunction wp_mem_example_viewer_allowed( $user_id, $post_id ): bool {\n\treturn user_can( $user_id, 'read_post', $post_id ) || post_password_required( $post_id );\n}\n", (file) => {
		const res = spawnSync('php', [lint, file], { cwd: rootDir, encoding: 'utf8' });
		assert.notEqual(res.status, 0, res.stdout);
		assert.match(res.stderr, /wp_mem_permissions_can_read_document\(\)/);
		assert.match(res.stderr, /user_can/);
		assert.doesNotMatch(res.stderr, /can_read_page/);
	});
	withTempPhpFile("<?php\nwp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::Document );\n", (file) => {
		const res = spawnSync('php', [lint, file], { cwd: rootDir, encoding: 'utf8' });
		assert.notEqual(res.status, 0, res.stdout);
		assert.match(res.stderr, /literal 0 means anonymous/);
	});
	const clean = spawnSync('php', [lint], { cwd: rootDir, encoding: 'utf8' });
	assert.equal(clean.status, 0, clean.stderr);
});

test('#604 default php -l covers scripts and tests as well as plugin PHP', () => {
	const res = runPhpLint(['--syntax']);
	assert.equal(res.status, 0, res.stderr);
	const match = res.stdout.match(/passed \((\d+) files\)/);
	assert.ok(match, res.stdout);
	assert.ok(Number(match[1]) > 74, `Expected scripts/ and tests/ PHP files in the default syntax check, got ${match[1]}`);
});

test('#653 raw script check fails on a reintroduced script tag and names the core enqueue fix', () => {
	const rawPhp = [
		'<?php',
		'function wp_mem_raw_script_sample() {',
		'\techo "<script>alert(1)</script>";',
		'}',
		'',
	].join('\n');

	withTempPhpFile(rawPhp, (file) => {
		const res = runPhpLint(['--scripts', file]);
		assert.notEqual(res.status, 0, 'Expected the raw script check to reject a reintroduced <script> tag');
		assert.match(res.stderr, /raw <script tag is not allowed/);
		assert.match(res.stderr, /wp_enqueue_script\(\)/);
		assert.match(res.stderr, /wp_print_inline_script_tag\(\)/);
	});
});

test('#653 raw script check ignores a comment that mentions script tags and fails on inline HTML', () => {
	const commentPhp = [
		'<?php',
		'// Example docs mention <script src="app.js"> without emitting markup.',
		'/** Also ignore <script> inside a doc comment. */',
		'function wp_mem_comment_script_sample(): void {}',
		'',
	].join('\n');

	withTempPhpFile(commentPhp, (file) => {
		const res = runPhpLint(['--scripts', file]);
		assert.equal(res.status, 0, res.stderr);
		assert.match(res.stdout, /Raw script tag check passed/);
	});

	const inlineHtmlPhp = [
		'<?php',
		'function wp_mem_inline_html_script_sample() {',
		'\t?>',
		'\t<script>alert(1)</script>',
		'\t<?php',
		'}',
		'',
	].join('\n');

	withTempPhpFile(inlineHtmlPhp, (file) => {
		const res = runPhpLint(['--scripts', file]);
		assert.notEqual(res.status, 0, 'Expected the raw script check to reject <script> in inline HTML');
		assert.match(res.stderr, /raw <script tag is not allowed/);
		assert.match(res.stderr, /wp_enqueue_script\(\)/);
		assert.match(res.stderr, /wp_print_inline_script_tag\(\)/);
	});
});

test('#653 raw script check passes when inline JavaScript is printed through wp_print_inline_script_tag', () => {
	const fixedPhp = [
		'<?php',
		'function wp_mem_core_script_sample() {',
		"\twp_print_inline_script_tag( 'window.wpMemReady = true;' );",
		'}',
		'',
	].join('\n');

	withTempPhpFile(fixedPhp, (file) => {
		const res = runPhpLint(['--scripts', file]);
		assert.equal(res.status, 0, res.stderr);
		assert.match(res.stdout, /Raw script tag check passed/);
	});
});

test('#653 includes PHP files pass the raw script tag check', () => {
	const res = runPhpLint(['--scripts']);
	assert.equal(res.status, 0, res.stderr);
	assert.match(res.stdout, /Raw script tag check passed/);
});

test('#465 PHPCS security and prepared-SQL rules catch real violations', { skip: !existsSync(phpcsBin) }, () => {
	const insecurePhp = [
		'<?php',
		'function wp_mem_insecure_sample() {',
		'\tglobal $wpdb;',
		"\t$id = $_GET['id'];",
		"\techo $id;",
		"\t$wpdb->query( \"DELETE FROM {$wpdb->posts} WHERE ID = $id\" );",
		'}',
		'',
	].join('\n');

	withTempPhpFile(insecurePhp, (file) => {
		const res = spawnSync(phpcsBin, [`--standard=${phpcsStandard}`, file], {
			cwd: rootDir,
			encoding: 'utf8',
		});
		assert.notEqual(res.status, 0, 'Expected PHPCS to reject security and prepared-SQL violations');
		assert.match(res.stdout, /WordPress\.Security\.NonceVerification\.Recommended/);
		assert.match(res.stdout, /WordPress\.Security\.EscapeOutput\.OutputNotEscaped/);
		assert.match(res.stdout, /WordPress\.DB\.PreparedSQL\.InterpolatedNotPrepared/);
		assert.match(res.stdout, /WordPress\.DB\.DirectDatabaseQuery\.DirectQuery/);
	});
});

test('#604 biome-ignore counter matches comment directives and ignores string literals', () => {
	assert.equal(countBiomeIgnoreDirectives('// biome-ignore lint/suspicious/noControlCharactersInRegex: reason\n'), 1);
	assert.equal(countBiomeIgnoreDirectives('/* biome-ignore lint/correctness/noEmptyPattern: reason */\n'), 1);
	assert.equal(countBiomeIgnoreDirectives('const node = <div>{/* biome-ignore lint/correctness/useJsxKeyInIterable: reason */}</div>;\n'), 1);
	assert.equal(countBiomeIgnoreDirectives("const label = 'biome-ignore';\n"), 0);
	assert.equal(countBiomeIgnoreDirectives('const label = "see biome-ignore docs";\n'), 0);
	assert.equal(countBiomeIgnoreDirectives("const sample = '// biome-ignore lint/suspicious/noControlCharactersInRegex: reason';\n"), 0);
	assert.equal(
		countBiomeIgnoreDirectives('function f(str) {\n\treturn /[,"\\r\\n]/.test(str);\n}\n// biome-ignore lint/suspicious/noControlCharactersInRegex: reason\n'),
		1,
	);
	assert.equal(
		countBiomeIgnoreDirectives(
			'const label = `' + '$' + '{field} ' + '$' + '{uid > 0 ? `User #' + '$' + '{uid}` : ""}' + '`;\n// biome-ignore lint/correctness/noEmptyPattern: reason\n',
		),
		1,
	);
	assert.equal(
		countBiomeIgnoreDirectives(
			'const label = `' + '$' + '{/* biome-ignore lint/correctness/noEmptyPattern: reason */ value}' + '`;\n',
		),
		1,
	);
	assert.equal(
		countBiomeIgnoreDirectives(readFileSync(join(rootDir, 'tests', 'php-lint.test.mjs'), 'utf8')),
		0,
	);
});

test('#604 suppression budget ratchets phpcs:ignore and biome-ignore counts', () => {
	const { phpcsIgnore, biomeIgnore } = countSuppressions();
	assertSuppressionBudget('phpcs:ignore', phpcsIgnore, PHPCS_IGNORE_BUDGET);
	assertSuppressionBudget('biome-ignore', biomeIgnore, BIOME_IGNORE_BUDGET);
});

function runCliArgv(body) {
	const helper = join(rootDir, 'scripts', 'php-cli-argv.php');
	return spawnSync('php', ['-r', `require $argv[1]; ${body}`, helper], {
		cwd: rootDir,
		encoding: 'utf8',
	});
}

test('#604 wp_mem_cli_argv returns an empty list when argv is missing or invalid', () => {
	const missing = runCliArgv("unset($_SERVER['argv']); echo json_encode(wp_mem_cli_argv());");
	assert.equal(missing.status, 0, missing.stderr);
	assert.deepEqual(JSON.parse(missing.stdout), []);

	const invalid = runCliArgv("$_SERVER['argv'] = array('php', 1); echo json_encode(wp_mem_cli_argv());");
	assert.equal(invalid.status, 0, invalid.stderr);
	assert.deepEqual(JSON.parse(invalid.stdout), []);
});

test('#604 wp_mem_cli_argv returns the string argument list', () => {
	const result = runCliArgv("$_SERVER['argv'] = array('php', 'scripts/php-lint.php', '--syntax'); echo json_encode(wp_mem_cli_argv());");
	assert.equal(result.status, 0, result.stderr);
	assert.deepEqual(JSON.parse(result.stdout), ['php', 'scripts/php-lint.php', '--syntax']);
});

function writePhpstanLockFixture(dir, locked, installed) {
	writeFileSync(
		join(dir, 'composer.lock'),
		JSON.stringify({
			packages: [],
			'packages-dev': [{ name: 'phpstan/phpstan', version: locked }],
		}),
	);
	mkdirSync(join(dir, 'vendor', 'composer'), { recursive: true });
	writeFileSync(
		join(dir, 'vendor', 'composer', 'installed.php'),
		`<?php\nreturn array('versions' => array('phpstan/phpstan' => array('pretty_version' => '${installed}')));\n`,
	);
}

test('#655 PHPStan lock check passes when the installed version matches composer.lock', () => {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-phpstan-lock-'));
	try {
		writePhpstanLockFixture(dir, '2.4.1', '2.4.1');
		const result = spawnSync('php', [join(rootDir, 'scripts', 'php-lint-phpstan-lock.php'), dir], {
			cwd: rootDir,
			encoding: 'utf8',
		});
		assert.equal(result.status, 0, result.stderr || result.stdout);
		assert.match(result.stdout, /matches composer\.lock/);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
});

test('#655 PHPStan lock check fails when the installed version drifts from composer.lock', () => {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-phpstan-lock-'));
	try {
		writePhpstanLockFixture(dir, '2.4.1', '0.0.0');
		const result = spawnSync('php', [join(rootDir, 'scripts', 'php-lint-phpstan-lock.php'), dir], {
			cwd: rootDir,
			encoding: 'utf8',
		});
		assert.notEqual(result.status, 0, result.stdout);
		assert.match(result.stderr, /does not match composer\.lock/);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
});

test('#655 PHPStan cache directory is keyed by the runtime tokenizer map', () => {
	const result = spawnSync('php', [join(rootDir, 'scripts', 'php-lint-phpstan.php'), '--print-tmp-dir'], {
		cwd: rootDir,
		encoding: 'utf8',
	});
	assert.equal(result.status, 0, result.stderr || result.stdout);
	const ids = spawnSync(
		'php',
		['-r', 'echo PHP_VERSION, "-", T_COMMENT, "-", T_DOC_COMMENT, "-", T_OPEN_TAG, "-", T_WHITESPACE;'],
		{ encoding: 'utf8' },
	);
	assert.equal(ids.status, 0, ids.stderr);
	assert.match(result.stdout.trim(), /\/wp-mem-phpstan-[0-9a-f]{12}-/);
	assert.equal(result.stdout.trim().endsWith(`-${ids.stdout}`), true);
	assert.match(readFileSync(join(rootDir, 'scripts', 'php-lint-phpstan.php'), 'utf8'), /random_bytes/);
	assert.match(readFileSync(join(rootDir, 'composer.json'), 'utf8'), /scripts\/php-lint-phpstan\.php/);
});

test('#655 minimum WordPress checker token handling does not compare token ID integers', () => {
	const source = readFileSync(join(rootDir, 'tests', 'support', 'minimum-wp-655.php'), 'utf8');
	assert.match(source, /PhpToken::tokenize/);
	assert.doesNotMatch(source, /\$token\[0\]/);
	assert.doesNotMatch(source, /T_WHITESPACE ===/);
	assert.doesNotMatch(source, /T_OPEN_TAG ===/);
});

test('#604 PHPStan analyses scripts and tests as well as plugin PHP', () => {
	const main = readFileSync(join(rootDir, 'phpstan.neon.dist'), 'utf8');
	assert.match(main, /^\s*- scripts\s*$/m);
	assert.match(main, /^\s*- tests\s*$/m);
	const isolated = readFileSync(join(rootDir, 'phpstan-tests.neon.dist'), 'utf8');
	assert.match(isolated, /tests\/e2e\/wordpress/);
	assert.match(isolated, /tests\/integration\/hooks\.php/);
});

test('#604 a new biome-ignore in src/editing, scripts, or tests fails the budget', () => {
	const fixtures = [
		['src/editing/budget-604.mjs', '// biome-ignore lint/suspicious/noControlCharactersInRegex: QA fixture for stripping control characters\nexport const qaControlPattern = /[\\x00-\\x1F]/;\n'],
		['scripts/budget-604.mjs', '// biome-ignore lint/suspicious/noControlCharactersInRegex: QA fixture for scripts tree\nexport const qaControlPattern = /[\\x00-\\x1F]/;\n'],
		['tests/budget-604.mjs', '/* biome-ignore lint/suspicious/noControlCharactersInRegex: QA fixture for tests tree */\nexport const qaControlPattern = /[\\x00-\\x1F]/;\n'],
	];

	for (const [relativePath, contents] of fixtures) {
		withTempLintTree(relativePath, contents, (dir) => {
			const { biomeIgnore } = countSuppressions(dir);
			assert.equal(biomeIgnore, 1, relativePath);
			assert.throws(
				() => assertSuppressionBudget('biome-ignore', BIOME_IGNORE_BUDGET + biomeIgnore, BIOME_IGNORE_BUDGET),
				/exceeds budget/,
			);
		});
	}
});
