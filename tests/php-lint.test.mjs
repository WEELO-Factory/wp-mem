import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint.php');
const phpcsBin = join(rootDir, 'vendor', 'bin', 'phpcs');
const phpcsStandard = join(rootDir, 'phpcs.xml.dist');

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
	});
});
