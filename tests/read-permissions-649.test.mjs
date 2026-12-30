import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import setup from './e2e/setup.mjs';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const matrixPhp = fileURLToPath(new URL('./integration/read-matrix-649.php', import.meta.url));
const snapshotPath = fileURLToPath(new URL('./support/read-matrix-649.json', import.meta.url));
const permissionsPhp = fileURLToPath(new URL('../includes/permissions.php', import.meta.url));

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
            for (const post of ['publish', 'private', 'internal', 'draft', 'pending', 'future', 'password', 'shared', 'record', 'author_draft', 'author_private', 'author_password', 'author_publish', 'author_pending', 'author_future', 'password_view_share', 'password_edit_share', 'password_draft', 'legacy_visibility', 'legacy_allowed']) {
                assert.ok(snapshot[user][post], `missing ${user}/${post}`);
            }
        }
        assert.equal(snapshot.reader_password_cookie.password, false);
        assert.equal(snapshot.reassignment.old_author_draft, false);
        assert.equal(snapshot.reassignment.new_author_draft, true);
        assert.equal(snapshot.reader.author_draft.document, true);
        assert.equal(snapshot.editor.draft.document, false);
        assert.equal(snapshot.editor.password.document, true);
        assert.equal(snapshot.editor.password_draft.document, false);
        assert.equal(snapshot.reader.password_view_share.document, false);
        assert.equal(snapshot.reader.password_edit_share.document, true);
        assert.equal(snapshot.reader.password_draft.document, true);
        assert.equal(snapshot.anonymous.publish.document, false);
        assert.equal(snapshot.anonymous.publish.mentions, false);
        assert.equal(snapshot.anonymous.publish.feature22, false);
        assert.equal(snapshot.reader.legacy_visibility.document, true);
        assert.equal(snapshot.reader.legacy_allowed.document, false);
        assert.equal(snapshot.reader.legacy_allowed.feature23, false);
        assert.equal(snapshot.admin.record.document, false);
        assert.equal(snapshot.admin.record.databases, true);
    } finally {
        clean();
    }
});

test('#677 a new document read policy without a matrix row fails', () => {
    const source = readFileSync(permissionsPhp, 'utf8');
    const enumBody = source.match(/enum WP_Mem_Document_Read_Policy: string \{([\s\S]*?)\}/);
    assert.ok(enumBody, 'missing WP_Mem_Document_Read_Policy');
    const cases = [...enumBody[1].matchAll(/case\s+(\w+)\s*=/g)].map((match) => match[1]);
    assert.deepEqual(cases, ['Document', 'DatabaseView']);
    const matrix = readFileSync(matrixPhp, 'utf8');
    for (const policy of cases) {
        assert.match(matrix, new RegExp(`WP_Mem_Document_Read_Policy::${policy}`));
        assert.match(matrix, /has no matrix row/);
    }
});
