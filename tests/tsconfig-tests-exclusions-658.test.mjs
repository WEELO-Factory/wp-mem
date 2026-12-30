import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const tsconfigPath = join(repoRoot, 'tsconfig.tests.json');

function readTestsTsconfig(path = tsconfigPath) {
	return JSON.parse(readFileSync(path, 'utf8'));
}

function unitTestExcludeEntries(tsconfig) {
	const exclude = Array.isArray(tsconfig?.exclude) ? tsconfig.exclude : [];
	return exclude.filter((entry) => {
		if (typeof entry !== 'string') return false;
		const normalized = entry.replaceAll('\\', '/');
		const base = normalized.split('/').pop() || '';
		return base.endsWith('.test.mjs') || base.endsWith('.test.mts');
	});
}

test('#658 tsconfig.tests.json exclude omits unit test files', () => {
	const tsconfig = readTestsTsconfig();
	assert.deepEqual(
		unitTestExcludeEntries(tsconfig),
		[],
		'tsconfig.tests.json exclude must not list *.test.mjs or *.test.mts files',
	);
});

test('#658 adding a *.test.mjs path to exclude fails the guard', () => {
	const tsconfig = readTestsTsconfig();
	const mutated = {
		...tsconfig,
		exclude: [...(Array.isArray(tsconfig.exclude) ? tsconfig.exclude : []), 'tests/example.test.mjs'],
	};
	assert.equal(unitTestExcludeEntries(mutated).includes('tests/example.test.mjs'), true);
});

test('#658 adding a *.test.mts path to exclude fails the guard', () => {
	const tsconfig = readTestsTsconfig();
	const mutated = {
		...tsconfig,
		exclude: [...(Array.isArray(tsconfig.exclude) ? tsconfig.exclude : []), 'tests/example.test.mts'],
	};
	assert.equal(unitTestExcludeEntries(mutated).includes('tests/example.test.mts'), true);
});
