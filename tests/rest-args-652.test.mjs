import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint-rest-args.php');

function runLint(args = []) {
	return spawnSync('php', [lintScript, ...args], {
		cwd: rootDir,
		encoding: 'utf8',
	});
}

function withTempPhp(contents, fn) {
	const dir = mkdtempSync(join(tmpdir(), 'wp-mem-rest-args-'));
	const file = join(dir, 'routes.php');
	writeFileSync(file, contents, 'utf8');
	try {
		return fn(file);
	} finally {
		rmSync(dir, { recursive: true, force: true });
	}
}

test('#652 REST args lint passes on includes after schemas are declared', () => {
	const result = runLint([]);
	assert.equal(result.status, 0, result.stderr);
	assert.match(result.stdout, /REST args lint passed/);
});

test('#652 REST args lint fails when a write route omits the args schema', () => {
	withTempPhp(
		`<?php
register_rest_route(
	'wp-mem/v1',
	'/capture',
	array(
		'methods'             => WP_REST_Server::CREATABLE,
		'callback'            => 'wp_mem_commands_rest_capture',
		'permission_callback' => 'wp_mem_commands_rest_can_read',
	)
);
`,
		(file) => {
			const result = runLint([file]);
			assert.notEqual(result.status, 0, result.stdout);
			assert.match(result.stderr, /\/capture/);
			assert.match(result.stderr, /WordPress REST args schema/);
		}
	);
});

test('#652 REST args lint fails when a path-parameter route omits the args schema', () => {
	withTempPhp(
		`<?php
register_rest_route(
	'wp-mem/v1',
	'/sharing/pages/(?P<id>\\d+)',
	array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => 'wp_mem_sharing_rest_get_page',
		'permission_callback' => 'wp_mem_sharing_perm_logged_in',
	)
);
`,
		(file) => {
			const result = runLint([file]);
			assert.notEqual(result.status, 0, result.stdout);
			assert.match(result.stderr, /sharing\/pages/);
			assert.match(result.stderr, /WordPress REST args schema/);
		}
	);
});

test('#652 REST args lint ignores args mentioned only in comments or unrelated keys', () => {
	withTempPhp(
		`<?php
register_rest_route(
	'wp-mem/v1',
	'/inbox/read',
	array(
		'methods'             => 'POST',
		'callback'            => 'wp_mem_commands_rest_inbox_read',
		'permission_callback' => 'wp_mem_commands_rest_can_read',
		'callback_args'       => array( 'args' => true ),
	)
);
`,
		(file) => {
			const result = runLint([file]);
			assert.notEqual(result.status, 0, result.stdout);
			assert.match(result.stderr, /\/inbox\/read/);
		}
	);
});

test('#652 REST args lint allows a read route without path parameters to omit args', () => {
	withTempPhp(
		`<?php
register_rest_route(
	'wp-mem/v1',
	'/tree',
	array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => 'wp_mem_tree_rest_get',
		'permission_callback' => 'wp_mem_tree_rest_permission',
		'args'                => array(),
	)
);
register_rest_route(
	'wp-mem/v1',
	'/sessions',
	array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => 'wp_mem_sessions_rest_list',
		'permission_callback' => 'wp_mem_sessions_rest_can_manage',
	)
);
`,
		(file) => {
			const result = runLint([file]);
			assert.equal(result.status, 0, result.stderr);
		}
	);
});
