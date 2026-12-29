import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    assertArityViolationsInSource,
    repositoryAssertArityViolations,
} from './support/assert-arity.mjs';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const tsc = join(repoRoot, 'scripts', 'dataviews', 'node_modules', '.bin', 'tsc');

test('#635 repository tests keep assert calls within each method’s argument count', async () => {
    assert.deepEqual(await repositoryAssertArityViolations(), []);
});

test('#635 assert arity check fails on a reintroduced assert(x, msg, extra)', async () => {
    const source = [
        "import assert from 'node:assert/strict';",
        "assert(true, 'msg', 'extra');",
        '',
    ].join('\n');
    assert.deepEqual(await assertArityViolationsInSource(source, 'reintroduced.mjs'), [
        { file: 'reintroduced.mjs', line: 2, method: 'assert', args: 3, maxArgs: 2 },
    ]);
});

test('#635 assert arity check fails on extra arguments to assert.equal and named strict imports', async () => {
    const equalSource = [
        "import assert from 'node:assert/strict';",
        "assert.equal(1, 1, 'msg', 'extra');",
        '',
    ].join('\n');
    assert.deepEqual(await assertArityViolationsInSource(equalSource, 'equal.mjs'), [
        { file: 'equal.mjs', line: 2, method: 'equal', args: 4, maxArgs: 3 },
    ]);

    const namedSource = [
        "import { strict as assert } from 'node:assert';",
        "assert.ok(true, 'msg', 'extra');",
        '',
    ].join('\n');
    assert.deepEqual(await assertArityViolationsInSource(namedSource, 'named.mjs'), [
        { file: 'named.mjs', line: 2, method: 'ok', args: 3, maxArgs: 2 },
    ]);
});

test('#635 assert arity check accepts legal assert calls and ignores unrelated functions', async () => {
    const unrelated = [
        'function assert(value, message, extra) { return extra; }',
        "assert(true, 'msg', 'extra');",
        '',
    ].join('\n');
    assert.deepEqual(await assertArityViolationsInSource(unrelated, 'local.mjs'), []);
    const imported = [
        "import assert from 'node:assert/strict';",
        'assert(true);',
        "assert(true, 'msg');",
        'assert.equal(1, 1);',
        "assert.equal(1, 1, 'msg');",
        "assert.throws(() => {}, /x/, 'msg');",
        '',
    ].join('\n');
    assert.deepEqual(await assertArityViolationsInSource(imported, 'legal.mjs'), []);
});

test('#635 checkJs reports TS2554 for assert(x, msg, extra)', () => {
    const directory = mkdtempSync(join(tmpdir(), 'wp-mem-assert-arity-'));
    try {
        const file = join(directory, 'extra-assert.mjs');
        writeFileSync(
            file,
            ["import assert from 'node:assert/strict';", "assert(true, 'msg', 'extra');", ''].join('\n'),
        );
        const config = join(directory, 'tsconfig.json');
        writeFileSync(
            config,
            JSON.stringify({
                compilerOptions: {
                    target: 'es2024',
                    module: 'esnext',
                    moduleResolution: 'bundler',
                    typeRoots: [join(repoRoot, 'scripts', 'dataviews', 'node_modules', '@types')],
                    types: ['node'],
                    allowJs: true,
                    checkJs: true,
                    noEmit: true,
                    strict: false,
                    skipLibCheck: true,
                },
                include: [file],
            }),
        );
        const result = spawnSync(tsc, ['-p', config, '--pretty', 'false'], {
            encoding: 'utf8',
        });
        assert.equal(result.error, undefined);
        assert.notEqual(result.status, 0);
        assert.match(`${result.stdout}${result.stderr}`, /error TS2554: Expected 1-2 arguments, but got 3/);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
});
