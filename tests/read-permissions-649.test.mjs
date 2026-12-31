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
            for (const post of ['publish', 'private', 'internal', 'draft', 'pending', 'future', 'password', 'shared', 'record', 'author_draft', 'author_private', 'author_password', 'author_publish', 'author_pending', 'author_future', 'author_password_draft', 'password_view_share', 'password_edit_share', 'password_draft', 'legacy_visibility', 'legacy_allowed']) {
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
        assert.equal(snapshot.reader.author_password_draft.document, true);
        assert.equal(snapshot.author_record_without_parent.database_view, true);
        assert.equal(snapshot.author_record_without_parent.document, false);
        assert.equal(snapshot.logged_in_literal_zero.publish, false);
    } finally {
        clean();
    }
});

test('#677 a literal 0 current-user argument fails the read-helper scan', () => {
    const lint = fileURLToPath(new URL('../scripts/php-lint-read-helpers.php', import.meta.url));
    const baseline = JSON.parse(readFileSync(fileURLToPath(new URL('./support/read-user-zero-baseline.json', import.meta.url)), 'utf8'));
    const clean = execFileSync('php', [lint], { cwd: repoRoot, encoding: 'utf8' });
    assert.match(clean, /Duplicate read-helper check passed/);
    assert.equal(baseline['tests/integration/read-matrix-649.php'], 1);
    const sources = [];
    const walk = (dir) => {
        for (const entry of execFileSync('find', [dir, '-type', 'f', '(', '-name', '*.php', '-o', '-name', '*.mjs', ')'], { encoding: 'utf8' }).trim().split('\n')) {
            if (entry) sources.push(entry);
        }
    };
    walk(fileURLToPath(new URL('../includes', import.meta.url)));
    walk(fileURLToPath(new URL('../tests', import.meta.url)));
    const literalZero = /wp_mem_permissions_can_read_document\s*\(\s*[^,\n]+,\s*0\s*,/g;
    for (const file of sources) {
        const text = readFileSync(file, 'utf8');
        const hits = text.match(literalZero) ?? [];
        const relative = file.slice(repoRoot.length);
        if (relative === 'tests/php-lint.test.mjs') {
            continue;
        }
        const allowed = baseline[relative] ?? 0;
        assert.ok(hits.length <= allowed, `${relative} passes literal 0 where it may mean the current user`);
        if (relative.endsWith('.mjs')) {
            assert.equal(hits.length, 0, `${relative} must not pass literal 0 to wp_mem_permissions_can_read_document()`);
        }
    }
});

test('#677 legacy page-backed records are marked isRecord for workspace visits', () => {
    const documentPhp = readFileSync(fileURLToPath(new URL('../includes/document.php', import.meta.url)), 'utf8');
    const workspace = readFileSync(fileURLToPath(new URL('../src/admin/workspace.jsx', import.meta.url)), 'utf8');
    assert.match(documentPhp, /'isRecord'\s*=>\s*function_exists\(\s*'wp_mem_permissions_record_db_id'\s*\)\s*&&\s*0\s*!==\s*wp_mem_permissions_record_db_id\(\s*\$post\s*\)/);
    assert.match(workspace, /header\.page\.postType === 'wp_mem_record' \|\| header\.page\.isRecord/);
});

test('#677 a new document read policy without a matrix row fails', () => {
    const source = readFileSync(permissionsPhp, 'utf8');
    const enumBody = source.match(/enum WP_Mem_Document_Read_Policy: string \{([\s\S]*?)\}/);
    assert.ok(enumBody, 'missing WP_Mem_Document_Read_Policy');
    const cases = [...enumBody[1].matchAll(/case\s+(\w+)\s*=/g)].map((match) => match[1]);
    assert.deepEqual(cases, ['Document', 'DatabaseView', 'BacklinkSource']);
    const matrix = readFileSync(matrixPhp, 'utf8');
    for (const policy of cases) {
        assert.match(matrix, new RegExp(`WP_Mem_Document_Read_Policy::${policy}`));
        assert.match(matrix, /has no matrix row/);
    }
});
