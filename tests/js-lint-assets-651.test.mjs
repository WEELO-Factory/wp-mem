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

test('#651 asset Biome overrides disable only noRedundantUseStrict on classic scripts', () => {
	const assetOverrides = (biome.overrides || []).filter((override) =>
		(override.includes || []).some((pattern) => pattern.startsWith('assets/')),
	);
	assert.equal(assetOverrides.length, 1, 'expected one asset override for classic-script false positives');
	const override = assetOverrides[0];
	assert.deepEqual(override.includes, [
		'assets/admin/document-editor.js',
		'assets/admin/media-warning.js',
		'assets/admin/ownership-transfer.js',
		'assets/admin/sharing-editor.js',
		'assets/admin/two-factor-profile.js',
		'assets/features/14.js',
		'assets/features/347.js',
		'assets/features/38.js',
		'assets/features/5.js',
		'assets/features/65.js',
		'assets/features/66.js',
	]);
	assert.equal(
		override.includes.some((pattern) => pattern.includes('*')),
		false,
		'asset rule overrides must list exact files, not globs',
	);
	assert.deepEqual(override.linter?.rules, {
		suspicious: {
			noRedundantUseStrict: 'off',
		},
	});
	for (const rel of override.includes) {
		const source = readFileSync(join(rootDir, rel), 'utf8');
		assert.match(source, /['"]use strict['"]/, `${rel} must keep a meaningful classic-script 'use strict' directive`);
		assert.equal(/\b(?:import|export)\b/.test(source), false, `${rel} must stay a classic script`);
	}
});

test('#651 Biome globals and assets checkJs declarations stay aligned', () => {
	const declared = [...readFileSync(join(rootDir, 'assets/checkjs-globals.d.ts'), 'utf8').matchAll(/^declare var ([A-Za-z_$][\w$]*):/gm)]
		.map((match) => match[1])
		.sort();
	const biomeGlobals = [...(biome.javascript?.globals || [])].sort();
	assert.deepEqual(
		declared,
		biomeGlobals,
		'assets/checkjs-globals.d.ts declare var names must match biome.json javascript.globals',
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
