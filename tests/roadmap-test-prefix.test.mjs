import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const testsDir = join(repoRoot, 'tests');
const e2eDir = join(testsDir, 'e2e');
const titleCollector = join(testsDir, 'support', 'collect-emitted-titles.mjs');
const unitHelper = join(testsDir, 'support', 'unit.mjs');
const PREFIX = /^#\d+ /;
const CASES_FOR_TITLE = '`#' + '$' + '{issue} ' + '$' + '{description}`';
const MUTATED_CASES_FOR_TITLE = '`' + '$' + '{description} (#' + '$' + '{issue})`';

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

export function emittedUnitTestTitles(unitDir = testsDir) {
    const files = roadmapUnitTestFiles(unitDir).map((name) => join(unitDir, name));
    const result = spawnSync(process.execPath, [titleCollector, ...files], {
        cwd: repoRoot,
        encoding: 'utf8',
    });
    if (result.status !== 0) {
        throw new Error(result.stderr || result.stdout || 'Failed to collect emitted roadmap test titles');
    }
    return JSON.parse(result.stdout);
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
    for (const title of emittedUnitTestTitles(unitDir)) {
        if (!PREFIX.test(title)) violations.push(`emitted: ${title}`);
    }
    for (const name of e2eSpecFiles(specDir)) {
        for (const title of unprefixedTestTitles(readFileSync(join(specDir, name), 'utf8'))) {
            violations.push(`e2e/${name}: ${title}`);
        }
    }
    return violations;
}

function withHelperFixture(helperSource, run) {
    const directory = mkdtempSync(join(tmpdir(), 'wp-mem-roadmap-prefix-'));
    try {
        mkdirSync(join(directory, 'support'));
        mkdirSync(join(directory, 'e2e'));
        writeFileSync(join(directory, 'support', 'unit.mjs'), helperSource);
        writeFileSync(
            join(directory, 'cases.test.mjs'),
            [
                "import { casesFor } from './support/unit.mjs';",
                "const check = casesFor('editing');",
                "check(4, 'createPage', 'Creating Sprint Retro', {}, {});",
                '',
            ].join('\n'),
        );
        return run(directory);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
}

test('#605 roadmap unit and browser tests keep the #N issue-number prefix', () => {
    const files = roadmapUnitTestFiles();
    const emitted = emittedUnitTestTitles();
    const literalTitles = files.flatMap((name) => [
        ...readFileSync(join(testsDir, name), 'utf8').matchAll(/^\s*test(?:\.(?:only|skip|fixme))?\(\s*(['"`])/gm),
    ]);
    assert.ok(files.length > 0);
    assert.ok(e2eSpecFiles().length > 0);
    assert.ok(emitted.length > literalTitles.length);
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

test('#605 prefix check fails when casesFor drops the leading issue number', () => {
    const helperSource = readFileSync(unitHelper, 'utf8');
    assert.equal(helperSource.includes(CASES_FOR_TITLE), true);

    withHelperFixture(helperSource, (directory) => {
        assert.deepEqual(emittedUnitTestTitles(directory), ['#4 Creating Sprint Retro']);
        assert.deepEqual(roadmapPrefixViolations({ unitDir: directory, specDir: join(directory, 'e2e') }), []);
    });

    const mutated = helperSource.replace(CASES_FOR_TITLE, MUTATED_CASES_FOR_TITLE);
    assert.notEqual(mutated, helperSource);

    withHelperFixture(mutated, (directory) => {
        assert.deepEqual(emittedUnitTestTitles(directory), ['Creating Sprint Retro (#4)']);
        assert.deepEqual(roadmapPrefixViolations({ unitDir: directory, specDir: join(directory, 'e2e') }), [
            'emitted: Creating Sprint Retro (#4)',
        ]);
    });
});
