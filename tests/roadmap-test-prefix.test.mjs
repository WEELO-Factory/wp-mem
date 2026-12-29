import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    BUILT_BUNDLES,
    commentRatchetViolations,
    extractCssComments,
    extractHtmlComments,
    extractJsComments,
    extractPhpComments,
    extractYamlComments,
    isAllowedComment,
    listScanFiles,
    repositoryCommentViolations,
} from './support/comment-allowlist.mjs';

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

function withTempFile(name, contents, run) {
    const directory = mkdtempSync(join(tmpdir(), 'wp-mem-comment-allowlist-'));
    const file = join(directory, name);
    writeFileSync(file, contents);
    try {
        return run(file, directory);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
}

test('#539 repository comments stay within the per-file allowlist ratchet', () => {
    assert.deepEqual(repositoryCommentViolations(), []);
    assert.equal(roadmapPrefixViolations().length, 0);
});

test('#539 parsers ignore comment markers inside PHP, JavaScript, TypeScript and CSS strings', () => {
    withTempFile(
        'sample.php',
        [
            '<?php',
            '$url = "https://example.test/path";',
            "$slash = '// not a comment';",
            "$block = '/* not a comment */';",
            "$hash = '# not a comment';",
            '// real php comment',
            '',
        ].join('\n'),
        (file) => {
            const comments = extractPhpComments([file])[file];
            assert.deepEqual(
                comments.map((comment) => comment.text),
                ['// real php comment'],
            );
        },
    );

    assert.deepEqual(
        extractJsComments('const url = "https://example.test//path"; const re = /\\/\\//;\n// real js\n').comments.map(
            (comment) => comment.text,
        ),
        ['// real js'],
    );
    assert.deepEqual(
        extractJsComments('const label = `value $' + '{/* inner */ "/* no */"}`;\n').comments.map((comment) => comment.text),
        ['/* inner */'],
    );
    assert.deepEqual(
        extractJsComments('type Pair = { left: string; right: string };\n// ts comment\nconst n: number = 1;\n').comments.map(
            (comment) => comment.text,
        ),
        ['// ts comment'],
    );
    assert.deepEqual(
        extractCssComments('.icon::before { content: "/* not a comment */"; }\n/* real css */\n').map((comment) => comment.text),
        ['/* real css */'],
    );
    assert.deepEqual(
        extractYamlComments('title: "value # not a comment"\n# real yaml\n').map((comment) => comment.text),
        ['# real yaml'],
    );
    assert.deepEqual(
        extractHtmlComments('<p>text</p>\n<!-- html -->\n<script>const x = "// no";\n// html js\n</script>\n').map(
            (comment) => comment.text,
        ),
        ['<!-- html -->', '// html js'],
    );
    assert.deepEqual(
        extractHtmlComments('<div title="<!-- not a comment -->"></div>\n<!-- real html -->\n').map((comment) => comment.text),
        ['<!-- real html -->'],
    );
    assert.deepEqual(
        extractHtmlComments("<p>Don't hide this</p>\n<!-- real html after apostrophe -->\n").map((comment) => comment.text),
        ['<!-- real html after apostrophe -->'],
    );
    assert.deepEqual(
        extractJsComments('const view = <p>Don\'t treat // as a comment</p>;\n// real jsx\n', 0, false, true).comments.map(
            (comment) => comment.text,
        ),
        ['// real jsx'],
    );
    assert.deepEqual(
        extractJsComments('const view = <p /* tag comment */ title="x">ok</p>;\n', 0, false, true).comments.map(
            (comment) => comment.text,
        ),
        ['/* tag comment */'],
    );
    assert.deepEqual(
        extractJsComments('const n = total / count; // after division\n').comments.map((comment) => comment.text),
        ['// after division'],
    );
    assert.deepEqual(
        extractJsComments('const n = value++ / 2; // after postfix\n').comments.map((comment) => comment.text),
        ['// after postfix'],
    );
    assert.deepEqual(
        extractJsComments('if (ok) /["\']/.test(value); // after control regex\n').comments.map((comment) => comment.text),
        ['// after control regex'],
    );
    assert.deepEqual(
        extractJsComments('if (label === ")") total / count; /* after paren string */\n').comments.map(
            (comment) => comment.text,
        ),
        ['/* after paren string */'],
    );
    assert.deepEqual(
        extractJsComments('if (ok === "\\"") /["\']/.test(value); // after escaped quote\n').comments.map(
            (comment) => comment.text,
        ),
        ['// after escaped quote'],
    );
    assert.deepEqual(
        extractJsComments('const quote = /["\']/; if (ok) /foo/.test(value); // after regex quote\n').comments.map(
            (comment) => comment.text,
        ),
        ['// after regex quote'],
    );
    assert.deepEqual(
        extractJsComments('if (ok) /* " */ /["\']/.test(value); // after comment quote\n').comments.map(
            (comment) => comment.text,
        ),
        ['/* " */', '// after comment quote'],
    );
    assert.deepEqual(
        extractJsComments(
            'const view = <p title=\'"\'>quote</p>; if (ok) /foo/.test(value); // after jsx quote\n',
            0,
            false,
            true,
        ).comments.map((comment) => comment.text),
        ['// after jsx quote'],
    );
    assert.deepEqual(
        extractJsComments('const n = total() / count; // after call division\n').comments.map((comment) => comment.text),
        ['// after call division'],
    );
    assert.deepEqual(
        extractJsComments('() => /["\']/.test(value); // after arrow regex\n').comments.map((comment) => comment.text),
        ['// after arrow regex'],
    );
    assert.deepEqual(
        extractYamlComments("run: echo Don't hide this\n# real yaml after apostrophe\n").map((comment) => comment.text),
        ['# real yaml after apostrophe'],
    );
    assert.deepEqual(
        extractYamlComments('run: |\n  # shell comment in block\n  echo hi\n# real yaml after block\n').map(
            (comment) => comment.text,
        ),
        ['# real yaml after block'],
    );
    assert.deepEqual(
        extractYamlComments("title: 'Don''t use # here'\n# real yaml after doubled quote\n").map((comment) => comment.text),
        ['# real yaml after doubled quote'],
    );
});

test('#539 allowlist accepts tool-read comments and rejects ordinary prose', () => {
    assert.equal(isAllowedComment('/* translators: %s: page title */'), true);
    assert.equal(
        isAllowedComment(
            '/**\n * Plugin Name: wp-mem\n * License: GPL-2.0-or-later\n *\n * @package wp-mem\n */',
            { file: 'wp-mem.php' },
        ),
        true,
    );
    assert.equal(isAllowedComment('/** @license React */'), true);
    assert.equal(
        isAllowedComment('/**\n * Copyright Example\n * @license MIT\n */'),
        true,
    );
    assert.equal(isAllowedComment('// This file is GPL-2.0 and needs a rewrite.'), false);
    assert.equal(isAllowedComment('/* REPORT */'), true);
    assert.equal(isAllowedComment('# v6.1.0', { file: '.github/workflows/js-lint.yml', language: 'yaml' }), true);
    assert.equal(isAllowedComment('/**\n * @param string $html Raw HTML.\n * @return string\n */'), true);
    assert.equal(isAllowedComment('/** @type {Record<string, string>} */'), true);
    assert.equal(
        isAllowedComment('/** @param {{ id: number, title: string }} props */'),
        true,
    );
    assert.equal(
        isAllowedComment('// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display filter.'),
        true,
    );
    assert.equal(
        isAllowedComment(
            '// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display filter. Keep this next to the query.',
        ),
        true,
    );
    assert.equal(
        isAllowedComment('// biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII controls in archive entry paths'),
        true,
    );
    assert.equal(isAllowedComment('// Never expose a private title in REST search results.'), true);
    assert.equal(isAllowedComment('// Increment the retry counter.'), false);
    assert.equal(isAllowedComment('/**\n * Helper for the wiki view.\n *\n * @package wp-mem\n */'), false);
});

test('#539 suppressions without reasons fail even when the ratchet count is unchanged', () => {
    assert.equal(isAllowedComment('// phpcs:ignore WordPress.Security.NonceVerification.Recommended'), false);
    assert.equal(
        isAllowedComment(
            '/* phpcs:ignore WordPress.Security.NonceVerification.Recommended\n * phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static verified HTML. */',
        ),
        false,
    );
    assert.equal(isAllowedComment('// biome-ignore lint/correctness/noEmptyPattern'), false);
    assert.equal(isAllowedComment('// biome-ignore-end lint/correctness/noEmptyPattern'), true);
    const violations = commentRatchetViolations(
        { 'sample.php': 0 },
        { 'sample.php': 0 },
        {},
        ['sample.php:2: suppression comment requires a reason'],
    );
    assert.deepEqual(violations, ['sample.php:2: suppression comment requires a reason']);
});

test('#539 per-file ratchet fails on increases, new files, and unrecorded decreases', () => {
    assert.deepEqual(commentRatchetViolations({ 'a.php': 2 }, { 'a.php': 2 }), []);
    assert.match(
        commentRatchetViolations(
            { 'a.php': 3 },
            { 'a.php': 2 },
            { 'a.php': [{ line: 9, text: '// extra' }] },
        )[0],
        /a\.php: non-allowed comments increased from 2 to 3/,
    );
    assert.match(
        commentRatchetViolations({ 'new.mjs': 1 }, {}, { 'new.mjs': [{ line: 1, text: '// fresh' }] })[0],
        /new\.mjs: non-allowed comments increased from 0 to 1/,
    );
    assert.match(
        commentRatchetViolations({ 'a.php': 1 }, { 'a.php': 2 })[0],
        /a\.php: non-allowed comments dropped from 2 to 1; lower the baseline/,
    );
    assert.match(
        commentRatchetViolations(
            { 'a.php': 3 },
            { 'a.php': 2 },
            { 'a.php': [{ line: 4, text: '// one' }, { line: 8, text: '// two' }, { line: 12, text: '// three' }] },
        ).join('\n'),
        /a\.php:12: non-allowed comment/,
    );
});

test('#539 scan excludes built admin bundles', () => {
    const files = listScanFiles().map((file) => file.slice(repoRoot.length));
    for (const bundle of BUILT_BUNDLES) {
        assert.equal(files.includes(bundle), false, bundle);
    }
    assert.equal(files.includes('src/admin/wiki.mjs'), true);
    assert.equal(files.includes('assets/admin/appearance.css'), true);
});
