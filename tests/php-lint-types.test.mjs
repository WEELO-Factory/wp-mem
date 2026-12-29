import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint-types.php');

function runTypes(args) {
    return spawnSync('php', [lintScript, ...args], {
        cwd: rootDir,
        encoding: 'utf8',
    });
}

function withTempPhpFile(contents, fn) {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-php-types-'));
    const file = join(dir, 'sample.php');
    writeFileSync(file, contents);
    try {
        return fn(file);
    } finally {
        rmSync(dir, { force: true, recursive: true });
    }
}

test('#534 type lint accepts typed includes signatures', () => {
    const result = runTypes([]);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /Native type and docblock check passed/);
});

test('#534 type lint fails on an untyped parameter and a missing return type', () => {
    withTempPhpFile(`<?php
function wp_mem_sample_untyped( $value ) {
    return $value;
}
`, (file) => {
        const result = runTypes([file]);
        assert.equal(result.status, 1);
        assert.match(result.stderr, /parameter \$value is missing a native type/);
        assert.match(result.stderr, /missing a native return type/);
    });
});

test('#534 type lint fails on a redundant @param that only restates the native type', () => {
    withTempPhpFile(`<?php
/**
 * @param int $page_id Page ID.
 */
function wp_mem_sample_page( int $page_id ): int {
    return $page_id;
}
`, (file) => {
        const result = runTypes([file]);
        assert.equal(result.status, 1);
        assert.match(result.stderr, /redundant @param for \$page_id/);
    });
});

test('#534 type lint keeps array-shape docblocks and hook-safe mixed parameters', () => {
    withTempPhpFile(`<?php
/**
 * @param array{id:int} $row Record row.
 * @return list<int>
 */
function wp_mem_sample_shape( array $row ): array {
    return array( (int) $row['id'] );
}

function wp_mem_sample_filter( mixed $content ): mixed {
    return $content;
}
`, (file) => {
        const result = runTypes([file]);
        assert.equal(result.status, 0, result.stderr);
    });
});
