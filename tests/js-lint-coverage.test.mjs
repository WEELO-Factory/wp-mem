import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const biome = JSON.parse(readFileSync(join(rootDir, 'biome.json'), 'utf8'));
const tsconfig = JSON.parse(readFileSync(join(rootDir, 'tsconfig.json'), 'utf8'));
const testsTsconfig = JSON.parse(readFileSync(join(rootDir, 'tsconfig.tests.json'), 'utf8'));
const generatedBundles = new Set([
	'assets/admin/workspace.js',
	'assets/admin/dataviews.js',
	'assets/admin/dataviews.mjs',
	'assets/admin/helpers.js',
	'assets/admin/helpers.mjs',
]);

function walk(dir, acc = []) {
	for (const name of readdirSync(dir)) {
		if (name === 'node_modules') continue;
		const path = join(dir, name);
		if (statSync(path).isDirectory()) walk(path, acc);
		else acc.push(path);
	}
	return acc;
}

function matchesInclude(file, patterns) {
	const rel = relative(rootDir, file).replaceAll('\\', '/');
	return patterns.some((pattern) => {
		if (pattern.startsWith('!')) return false;
		const escaped = pattern
			.replaceAll('.', '\\.')
			.replaceAll('**/', '<<<GLOBSTAR>>>')
			.replaceAll('*', '[^/]*')
			.replaceAll('<<<GLOBSTAR>>>', '(?:.*/)?');
		return new RegExp(`^${escaped}$`).test(rel);
	});
}

test('#603 Biome covers src, scripts, and tests while excluding generated admin bundles', () => {
	const includes = biome.files.includes;
	assert.ok(includes.includes('src/**/*.mjs'));
	assert.ok(includes.includes('src/**/*.ts'));
	assert.ok(includes.includes('src/**/*.mts'));
	assert.ok(includes.includes('src/**/*.cts'));
	assert.ok(includes.includes('src/**/*.d.ts'));
	assert.ok(includes.includes('scripts/**/*.ts'));
	assert.ok(includes.includes('tests/**/*.mjs'));
	assert.ok(includes.includes('!assets/admin/workspace.js'));
	assert.ok(includes.includes('!assets/admin/helpers.mjs'));

	const sources = ['src', 'scripts', 'tests'].flatMap((dir) => walk(join(rootDir, dir)));
	const lintable = sources.filter((file) => /\.(mjs|js|jsx|ts|mts|cts)$/.test(file));
	assert.ok(lintable.length > 200, 'expected the expanded lint set to cover the JS/TS tree');
	for (const file of lintable) {
		assert.equal(matchesInclude(file, includes), true, relative(rootDir, file));
	}

	const srcTypescript = sources.filter(
		(file) => file.startsWith(join(rootDir, 'src')) && /\.(ts|mts|cts)$/.test(file),
	);
	assert.ok(
		srcTypescript.some((file) => relative(rootDir, file) === 'src/admin/globals.d.ts'),
		'expected src/admin/globals.d.ts in the source TypeScript set',
	);
	for (const file of srcTypescript) {
		assert.equal(matchesInclude(file, includes), true, relative(rootDir, file));
	}
	assert.equal(matchesInclude(join(rootDir, 'src/admin/globals.d.ts'), includes), true);
	for (const bundle of generatedBundles) {
		assert.equal(includes.includes(`!${bundle}`), true, bundle);
	}
});

test('#603 checkJs covers src modules and admin JSX', () => {
	assert.equal(tsconfig.compilerOptions.checkJs, true);
	assert.equal(tsconfig.compilerOptions.allowJs, true);
	assert.deepEqual(tsconfig.include, ['src/**/*.mjs', 'src/admin/*.jsx', 'src/admin/*.d.ts']);
	assert.equal(tsconfig.compilerOptions.jsx, 'react-jsx');
});

test('#635 checkJs covers test modules that currently type-check', () => {
	assert.equal(testsTsconfig.compilerOptions.checkJs, true);
	assert.equal(testsTsconfig.compilerOptions.allowJs, true);
	assert.deepEqual(testsTsconfig.compilerOptions.types, ['node']);
	assert.deepEqual(testsTsconfig.include, [
		'src/**/*.mjs',
		'src/admin/*.d.ts',
		'tests/**/*.mjs',
		'tests/**/*.mts',
	]);
	assert.ok(testsTsconfig.exclude.includes('tests/e2e'));
	assert.ok(testsTsconfig.exclude.includes('tests/integration'));
	assert.equal(testsTsconfig.compilerOptions.allowImportingTsExtensions, true);
});
