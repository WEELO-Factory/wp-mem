import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const testsDir = join(repoRoot, 'tests');
const e2eDir = join(testsDir, 'e2e');
const PREFIX = /^#\d+ /;

// Infrastructure, lint, coverage and formal suites are not roadmap feature tests.
const NON_ROADMAP_UNIT_FILES = new Set([
    'blue-finch-formal.test.mjs',
    'comment-hygiene.test.mjs',
    'deploy.test.mjs',
    'e2e-coverage.test.mjs',
    'formal-live-editing.test.mjs',
    'launch-coverage.test.mjs',
    'mcp-feature-index.test.mjs',
    'php-js-parity.test.mjs',
    'php-lint.test.mjs',
    'roadmap-test-prefix.test.mjs',
    'shared-helpers.test.mjs',
    'version-and-links.test.mjs',
]);

export function roadmapUnitTestFiles(directory = testsDir) {
    return readdirSync(directory)
        .filter((name) => name.endsWith('.test.mjs') && !NON_ROADMAP_UNIT_FILES.has(name))
        .sort();
}

export function e2eSpecFiles(directory = e2eDir) {
    return readdirSync(directory)
        .filter((name) => name.endsWith('.spec.mjs'))
        .sort();
}

export function unprefixedTestTitles(source) {
    const titles = [];
    for (const match of source.matchAll(/^\s*test(?:\.(?:only|skip|fixme))?\(\s*(['"`])((?:\\.|(?!\1).)*)\1/gm)) {
        if (!PREFIX.test(match[2])) titles.push(match[2]);
    }
    return titles;
}

export function roadmapPrefixViolations({
    unitDir = testsDir,
    specDir = e2eDir,
} = {}) {
    const violations = [];
    for (const name of roadmapUnitTestFiles(unitDir)) {
        for (const title of unprefixedTestTitles(readFileSync(join(unitDir, name), 'utf8'))) {
            violations.push(`${name}: ${title}`);
        }
    }
    for (const name of e2eSpecFiles(specDir)) {
        for (const title of unprefixedTestTitles(readFileSync(join(specDir, name), 'utf8'))) {
            violations.push(`e2e/${name}: ${title}`);
        }
    }
    return violations;
}

test('#605 roadmap unit and browser tests keep the #N issue-number prefix', () => {
    assert.ok(roadmapUnitTestFiles().length > 0);
    assert.ok(e2eSpecFiles().length > 0);
    assert.deepEqual(roadmapPrefixViolations(), []);
});

test('#605 roadmap prefix check ignores non-roadmap suites and flags missing prefixes', () => {
    assert.equal(NON_ROADMAP_UNIT_FILES.has('version-and-links.test.mjs'), true);
    assert.equal(roadmapUnitTestFiles().includes('editing.test.mjs'), true);
    assert.equal(roadmapUnitTestFiles().includes('launch-347.test.mjs'), true);
    assert.equal(roadmapUnitTestFiles().includes('php-lint.test.mjs'), false);
    assert.deepEqual(
        unprefixedTestTitles("test('#4 creates a page', () => {});\ntest('missing prefix', () => {});"),
        ['missing prefix'],
    );
    assert.deepEqual(
        unprefixedTestTitles("test('#5 #6 keeps a dual original-issue prefix', () => {});"),
        [],
    );
});
