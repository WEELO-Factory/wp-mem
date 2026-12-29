import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const biome = JSON.parse(readFileSync(join(rootDir, 'biome.json'), 'utf8'));
const assetsTsconfig = JSON.parse(readFileSync(join(rootDir, 'tsconfig.assets.json'), 'utf8'));
const packageJson = JSON.parse(readFileSync(join(rootDir, 'scripts/dataviews/package.json'), 'utf8'));
const generatedBundles = new Set([
	'assets/admin/workspace.js',
	'assets/admin/dataviews.js',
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

function globToRegExp(pattern) {
	const escaped = pattern
		.replaceAll('.', '\\.')
		.replaceAll('**/', '<<<GLOBSTAR>>>')
		.replaceAll('*', '[^/]*')
		.replaceAll('<<<GLOBSTAR>>>', '(?:.*/)?');
	return new RegExp(`^${escaped}$`);
}

function matchesAny(rel, patterns) {
	return patterns.some((pattern) => globToRegExp(pattern).test(rel));
}

function biomeCovers(rel, includes) {
	const positive = includes.filter((pattern) => !pattern.startsWith('!'));
	const negative = includes.filter((pattern) => pattern.startsWith('!')).map((pattern) => pattern.slice(1));
	return matchesAny(rel, positive) && !matchesAny(rel, negative);
}

function tsconfigCovers(rel, tsconfig) {
	const includes = tsconfig.include || [];
	const excludes = tsconfig.exclude || [];
	return matchesAny(rel, includes) && !matchesAny(rel, excludes);
}

function handwrittenAssetScripts() {
	return walk(join(rootDir, 'assets'))
		.map((file) => relative(rootDir, file).replaceAll('\\', '/'))
		.filter((rel) => /\.(js|mjs)$/.test(rel) && !generatedBundles.has(rel))
		.sort();
}

test('#651 Biome and checkJs cover every hand-written assets script', () => {
	assert.equal(assetsTsconfig.compilerOptions.checkJs, true);
	assert.equal(assetsTsconfig.compilerOptions.allowJs, true);
	assert.match(packageJson.scripts.typecheck, /tsconfig\.assets\.json/);
	assert.ok(biome.files.includes.includes('assets/features/**/*.js'));
	assert.ok(biome.files.includes.includes('assets/features/**/*.mjs'));
	assert.ok(biome.files.includes.includes('assets/admin/**/*.js'));
	assert.ok(biome.files.includes.includes('assets/admin/**/*.mjs'));

	const files = handwrittenAssetScripts();
	assert.ok(files.length >= 20, 'expected the hand-written assets script set');
	const uncovered = [];
	for (const rel of files) {
		if (!biomeCovers(rel, biome.files.includes) || !tsconfigCovers(rel, assetsTsconfig)) {
			uncovered.push(rel);
		}
	}
	assert.deepEqual(
		uncovered,
		[],
		uncovered
			.map(
				(rel) =>
					`${rel} is not covered; add it to biome.json files.includes and tsconfig.assets.json include`,
			)
			.join('\n'),
	);
});

test('#651 a new unbundled assets script is covered by the asset globs', () => {
	const rel = 'assets/features/651-new-script.js';
	assert.equal(
		biomeCovers(rel, biome.files.includes),
		true,
		`${rel} is not covered; add it to biome.json files.includes and tsconfig.assets.json include`,
	);
	assert.equal(
		tsconfigCovers(rel, assetsTsconfig),
		true,
		`${rel} is not covered; add it to biome.json files.includes and tsconfig.assets.json include`,
	);
});

test('#651 excluding a hand-written assets script fails coverage', () => {
	const rel = 'assets/features/5.js';
	const biomeWithout = biome.files.includes.concat(`!${rel}`);
	const tsconfigWithout = {
		...assetsTsconfig,
		exclude: [...(assetsTsconfig.exclude || []), rel],
	};
	assert.equal(biomeCovers(rel, biomeWithout), false);
	assert.equal(tsconfigCovers(rel, tsconfigWithout), false);
	assert.equal(
		biomeCovers(rel, biome.files.includes) && tsconfigCovers(rel, assetsTsconfig),
		true,
		`${rel} is not covered; add it to biome.json files.includes and tsconfig.assets.json include`,
	);
});
