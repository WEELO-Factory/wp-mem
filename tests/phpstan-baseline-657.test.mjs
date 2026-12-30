import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { parseNeon } from './support/neon.mjs';
import {
	forbiddenIdentifierViolations,
	parseBaselineDocument,
	ratchetViolations,
	readBaselineFile,
	readMainBaseline,
	repositoryBaselineViolations,
	summarizeBaseline,
} from './support/phpstan-baseline.mjs';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const literalCallScan = join(repoRoot, 'tests', 'support', 'literal-call-user-func.php');

function scanLiteralCallUserFunc(root = repoRoot) {
	return spawnSync('php', [literalCallScan, root], {
		cwd: repoRoot,
		encoding: 'utf8',
	});
}

test('#657 neon parser reads phpstan baseline mappings as structured data', () => {
	const source = readFileSync(join(repoRoot, 'phpstan-baseline.neon'), 'utf8');
	const document = parseNeon(source);
	assert.equal(Array.isArray(document.parameters.ignoreErrors), true);
	const entries = parseBaselineDocument(source);
	assert.equal(entries.length > 0, true);
	assert.equal(typeof entries[0].identifier, 'string');
	assert.equal(typeof entries[0].path, 'string');
	assert.equal(Number.isInteger(entries[0].count), true);
});

test('#657 phpstan baselines contain no argument.type or return.type identifiers', () => {
	assert.deepEqual(repositoryBaselineViolations().filter((item) => item.includes('forbidden identifier') || item.includes('Two_Factor')), []);
});

test('#657 phpstan baseline counts stay at or below main per identifier and per file', () => {
	assert.deepEqual(repositoryBaselineViolations(), []);
	for (const file of ['phpstan-baseline.neon', 'phpstan-tests-baseline.neon']) {
		const current = readBaselineFile(join(repoRoot, file));
		const previous = readMainBaseline(file);
		assert.equal(current.total <= previous.total, true);
	}
});

test('#657 adding an argument.type baseline entry fails the ratchet', () => {
	const current = readBaselineFile(join(repoRoot, 'phpstan-baseline.neon'));
	const mutated = summarizeBaseline([
		...current.entries,
		{
			message: 'Parameter type mismatch',
			identifier: 'argument.type',
			path: 'includes/transfer.php',
			count: 1,
		},
	]);
	const forbidden = forbiddenIdentifierViolations(mutated, 'phpstan-baseline.neon');
	assert.equal(forbidden.some((item) => item.includes('argument.type')), true);
	const growth = ratchetViolations(mutated, current, 'phpstan-baseline.neon');
	assert.equal(growth.some((item) => item.includes('grew')), true);
});

test('#657 adding a net-new baseline error fails the per-identifier and per-file ratchet', () => {
	const current = readBaselineFile(join(repoRoot, 'phpstan-baseline.neon'));
	const mutated = summarizeBaseline([
		...current.entries,
		{
			message: 'New ignored error',
			identifier: 'variable.undefined',
			path: 'includes/new-file.php',
			count: 1,
		},
	]);
	const growth = ratchetViolations(mutated, current, 'phpstan-baseline.neon');
	assert.equal(growth.some((item) => item.includes('variable.undefined')), true);
	assert.equal(growth.some((item) => item.includes('includes/new-file.php')), true);
	assert.equal(growth.some((item) => item.includes('total ignored errors grew')), true);
});

test('#657 includes/ has no call_user_func literals that hide typed calls', () => {
	const result = scanLiteralCallUserFunc();
	assert.equal(result.status, 0, result.stdout + result.stderr);
});

test('#657 a literal call_user_func class-and-method array fails the scan', () => {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-call-user-func-657-'));
	try {
		const includes = join(dir, 'includes');
		spawnSync('mkdir', ['-p', includes]);
		writeFileSync(
			join(includes, 'hidden.php'),
			"<?php\n$revalidate_base = (string) call_user_func( array( 'Two_Factor_Core', 'get_user_two_factor_revalidate_url' ) );\n",
		);
		const result = scanLiteralCallUserFunc(dir);
		assert.equal(result.status, 1);
		assert.match(result.stdout, /includes\/hidden\.php:2: call_user_func uses a literal callable/);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
});

test('#657 a temporary baseline file with an extra ignoreErrors entry is parsed and rejected', () => {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-phpstan-657-'));
	const file = join(dir, 'phpstan-baseline.neon');
	try {
		const original = readFileSync(join(repoRoot, 'phpstan-baseline.neon'), 'utf8');
		writeFileSync(
			file,
			`${original.trimEnd()}\n\n\t\t-\n\t\t\tmessage: '#^Temporary argument type.$#'\n\t\t\tidentifier: argument.type\n\t\t\tcount: 1\n\t\t\tpath: includes/transfer.php\n`,
		);
		const mutated = readBaselineFile(file);
		const current = readBaselineFile(join(repoRoot, 'phpstan-baseline.neon'));
		assert.equal(mutated.byIdentifier['argument.type'] > (current.byIdentifier['argument.type'] || 0), true);
		assert.equal(forbiddenIdentifierViolations(mutated, 'phpstan-baseline.neon').length > 0, true);
		assert.equal(ratchetViolations(mutated, current, 'phpstan-baseline.neon').length > 0, true);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
});
