import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
	countAnyAnnotationsInSource,
	repositoryAnyAnnotationViolations,
} from './support/any-annotations.mjs';
import {
	listTsconfigTestsFiles,
	listUnitTestFiles,
	missingUnitTestsFromTypecheck,
} from './support/tsconfig-tests-files.mjs';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));

test('#658 every unit test file is included by tsconfig.tests.json', () => {
	const missing = missingUnitTestsFromTypecheck(listTsconfigTestsFiles(), listUnitTestFiles());
	assert.deepEqual(missing, [], 'tsconfig.tests.json must type-check every tests/**/*.test.{mjs,mts} outside e2e and integration');
});

test('#658 a glob exclude drops unit tests from the effective typecheck file list', () => {
	const tsconfig = JSON.parse(readFileSync(join(repoRoot, 'tsconfig.tests.json'), 'utf8'));
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-tsconfig-658-'));
	const configPath = join(dir, 'tsconfig.tests.json');
	try {
		writeFileSync(
			configPath,
			JSON.stringify({
				...tsconfig,
				compilerOptions: {
					...tsconfig.compilerOptions,
					typeRoots: [join(repoRoot, 'scripts/dataviews/node_modules/@types')],
				},
				include: tsconfig.include.map((pattern) => join(repoRoot, pattern)),
				exclude: [...(tsconfig.exclude || []), join(repoRoot, 'tests/wp-admin-*.mjs')],
			}),
		);
		const missing = missingUnitTestsFromTypecheck(
			listTsconfigTestsFiles(configPath, repoRoot),
			listUnitTestFiles(),
		);
		assert.equal(missing.includes('tests/wp-admin-commands.test.mjs'), true);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
});

test('#658 any annotation counts in src and tests stay at or below the main baseline', async () => {
	assert.deepEqual(await repositoryAnyAnnotationViolations(), []);
});

test('#658 a temporary any cast increases the counted any annotations', async () => {
	const withoutCast = await countAnyAnnotationsInSource('const value = 1;\n', 'sample.mjs');
	const withCast = await countAnyAnnotationsInSource(
		'const value = /** @type {any} */ (1);\n',
		'sample.mjs',
	);
	assert.equal(withoutCast, 0);
	assert.equal(withCast, 1);
});
