import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import setup from './e2e/setup.mjs';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const matrixPhp = fileURLToPath(new URL('./integration/read-matrix-649.php', import.meta.url));
const snapshotPath = fileURLToPath(new URL('./support/read-matrix-649.json', import.meta.url));

test('#649 read-permission matrix pins publish private internal draft password shared guest and record posts', () => {
    const clean = setup();
    try {
        const output = execFileSync('php', [matrixPhp], {
            cwd: repoRoot,
            env: {
                ...process.env,
                WP_MEM_E2E_STATE: process.env.WP_MEM_E2E_ROOT,
                WP_MEM_READ_MATRIX_SNAPSHOT: snapshotPath,
            },
            encoding: 'utf8',
        });
        assert.match(output, /Read matrix matches pinned snapshot|Wrote read-matrix snapshot/);
        const snapshot = JSON.parse(readFileSync(snapshotPath, 'utf8'));
        for (const user of ['admin', 'editor', 'reader', 'guest', 'anonymous']) {
            assert.ok(snapshot[user], `missing user ${user}`);
            for (const post of ['publish', 'private', 'internal', 'draft', 'password', 'shared', 'record']) {
                assert.ok(snapshot[user][post], `missing ${user}/${post}`);
            }
        }
    } finally {
        clean();
    }
});
