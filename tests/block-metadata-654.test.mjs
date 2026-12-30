import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint-block-metadata.php');
const blocksDir = join(rootDir, 'blocks');
const expectedBlocks = ['backlinks', 'callout', 'checklist', 'database'];

function runLint(args = []) {
	return spawnSync('php', [lintScript, ...args], {
		cwd: rootDir,
		encoding: 'utf8',
	});
}

function withTempPhpFile(contents, fn) {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-block-metadata-'));
	const file = join(dir, 'sample.php');
	writeFileSync(file, contents, 'utf8');
	try {
		return fn(file);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
}

test('#654 every blocks/*/block.json is valid metadata with apiVersion 3 and textdomain wp-mem', () => {
	const dirs = readdirSync(blocksDir, { withFileTypes: true })
		.filter((entry) => entry.isDirectory())
		.map((entry) => entry.name)
		.sort();
	assert.deepEqual(dirs, expectedBlocks);

	for (const name of dirs) {
		const file = join(blocksDir, name, 'block.json');
		const raw = readFileSync(file, 'utf8');
		const metadata = JSON.parse(raw);
		assert.equal(metadata.apiVersion, 3, `${name} apiVersion`);
		assert.equal(metadata.textdomain, 'wp-mem', `${name} textdomain`);
		assert.equal(typeof metadata.name, 'string', `${name} name`);
		assert.equal(metadata.name.startsWith('wp-mem/'), true, `${name} name prefix`);
		assert.equal(metadata.name, `wp-mem/${name}`, `${name} directory matches block name`);
	}
});

test('#654 block metadata lint fails on a hardcoded register_block_type name with inline attributes', () => {
	const source = [
		'<?php',
		'register_block_type(',
		"\t'wp-mem/checklist',",
		'\tarray(',
		"\t\t'attributes' => array(",
		"\t\t\t'items' => array( 'type' => 'array' ),",
		'\t\t),',
		'\t)',
		');',
		'',
	].join('\n');

	withTempPhpFile(source, (file) => {
		const res = runLint([file]);
		assert.notEqual(res.status, 0, res.stdout);
		assert.match(res.stderr, /block\.json directory or file path/);
		assert.match(res.stderr, /inline attributes array/);
	});
});

test('#654 block metadata lint fails when the block name or attributes array is renamed or concatenated', () => {
	const cases = [
		[
			'concatenated name',
			"<?php\nregister_block_type( 'wp-mem/' . 'callout', array( 'title' => 'Callout' ) );\n",
		],
		[
			'aliased function',
			"<?php\nuse function register_block_type as register_wp_mem_block;\nregister_wp_mem_block( 'wp-mem/database', array( 'attributes' => array() ) );\n",
		],
		[
			'fully qualified call',
			"<?php\n\\register_block_type( 'wp-mem/backlinks', array( 'title' => 'Page Backlinks' ) );\n",
		],
		[
			'variable function name',
			"<?php\n$register = 'register_block_type';\n$register( 'wp-mem/checklist', array( 'attributes' => array() ) );\n",
		],
		[
			'call_user_func',
			"<?php\ncall_user_func( 'register_block_type', 'wp-mem/checklist', array( 'attributes' => array() ) );\n",
		],
		[
			'attributes via variable',
			"<?php\n$settings = array( 'attributes' => array( 'id' => array( 'type' => 'integer' ) ) );\nregister_block_type( WP_MEM_DIR . 'blocks/checklist', $settings );\n",
		],
	];

	for (const [label, source] of cases) {
		withTempPhpFile(source, (file) => {
			const res = runLint([file]);
			assert.notEqual(res.status, 0, `Expected failure for ${label}: ${res.stdout}`);
			assert.match(res.stderr, /register_block_type\(\)/);
		});
	}
});

test('#654 block metadata lint ignores comments and strings that mention register_block_type', () => {
	const source = [
		'<?php',
		"// register_block_type( 'wp-mem/checklist', array( 'attributes' => array() ) );",
		'$doc = "register_block_type( \'wp-mem/callout\', array( \'attributes\' => array() ) )";',
		"register_block_type( WP_MEM_DIR . 'blocks/checklist', array( 'render_callback' => 'wp_mem_feature_5_render_checklist' ) );",
		'',
	].join('\n');

	withTempPhpFile(source, (file) => {
		const res = runLint([file]);
		assert.equal(res.status, 0, res.stderr);
		assert.match(res.stdout, /Block metadata lint passed/);
	});
});

test('#654 block metadata lint passes on path registration and on the includes tree', () => {
	const source = [
		'<?php',
		"register_block_type( WP_MEM_DIR . 'blocks/database', array( 'render_callback' => 'wp_mem_databases_render_block' ) );",
		"register_block_type( __DIR__ . '/blocks/backlinks/block.json' );",
		'',
	].join('\n');

	withTempPhpFile(source, (file) => {
		const res = runLint([file]);
		assert.equal(res.status, 0, res.stderr);
	});

	const repo = runLint([]);
	assert.equal(repo.status, 0, repo.stderr);
	assert.match(repo.stdout, /Block metadata lint passed/);
});

test('#654 editor scripts register client behavior without duplicating block.json metadata', () => {
	const feature5 = readFileSync(join(rootDir, 'assets/features/5.js'), 'utf8');
	const database = readFileSync(join(rootDir, 'assets/admin/databases-block.js'), 'utf8');

	assert.match(feature5, /registerBlockType\('wp-mem\/checklist', \{\s*transforms:/);
	assert.match(feature5, /registerBlockType\('wp-mem\/callout', \{\s*deprecated:/);
	assert.match(database, /registerBlockType\('wp-mem\/database', \{\s*edit:/);
	assert.doesNotMatch(feature5, /registerBlockType\('wp-mem\/checklist', \{\s*apiVersion:/);
	assert.doesNotMatch(feature5, /registerBlockType\('wp-mem\/callout', \{\s*apiVersion:/);
	assert.doesNotMatch(database, /registerBlockType\('wp-mem\/database', \{\s*apiVersion:/);
	assert.doesNotMatch(database, /attributes:\s*\{\s*databaseId:/);
});
