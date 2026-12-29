import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';

import {
    classifyComments,
    commentCitesLineNumber,
    extractCssComments,
    extractJsComments,
    extractPhpComments,
    repositoryCommentViolations,
} from './support/comment-allowlist.mjs';

const LINE_CITATION_ERROR = /comment cites a line number; refer to the function, class or test by name/;

function withTempRoot(files, run) {
    const directory = mkdtempSync(join(tmpdir(), 'wp-mem-comment-line-refs-'));
    try {
        for (const [name, contents] of Object.entries(files)) {
            const file = join(directory, name);
            mkdirSync(dirname(file), { recursive: true });
            writeFileSync(file, contents);
        }
        return run(directory);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
}

test('#636 comment check fails on a reintroduced runtime.ts:156 citation', async () => {
    assert.equal(commentCitesLineNumber('// see runtime.ts:156'), true);
    const comments = await extractJsComments('export function processQueue() {}\n// see runtime.ts:156\n');
    const classified = classifyComments('runtime.ts', 'js', comments);
    assert.equal(classified.lineCitations.length, 1);
    assert.match(classified.lineCitations[0], LINE_CITATION_ERROR);

    await withTempRoot(
        {
            'runtime.ts': 'export function processQueue() {}\n// see runtime.ts:156\n',
        },
        async (root) => {
            const violations = await repositoryCommentViolations(root, {});
            assert.equal(violations.some((entry) => LINE_CITATION_ERROR.test(entry)), true);
            assert.match(violations.join('\n'), /runtime\.ts:2: comment cites a line number/);
        },
    );
});

test('#636 comment check passes when the comment names processQueue()', async () => {
    assert.equal(commentCitesLineNumber('// Drain pending jobs in processQueue().'), false);
    const comments = await extractJsComments(
        'export function processQueue() {}\n// Drain pending jobs in processQueue().\n',
    );
    const classified = classifyComments('runtime.ts', 'js', comments);
    assert.deepEqual(classified.lineCitations, []);

    await withTempRoot(
        {
            'runtime.ts': 'export function processQueue() {}\n// Drain pending jobs in processQueue().\n',
        },
        async (root) => {
            const violations = await repositoryCommentViolations(root, { 'runtime.ts': 1 });
            assert.deepEqual(
                violations.filter((entry) => LINE_CITATION_ERROR.test(entry)),
                [],
            );
        },
    );
});

test('#636 comment check rejects path, line, lines and L-number citations', () => {
    const rejected = [
        '// see runtime.ts:156',
        '// mirrors budget.ts:12-34',
        '// see includes/sharing-live.php:1439',
        '// early return at line 123',
        '// float round-trip at lines 12-34',
        '// GitHub blob L123',
        '/* see runtime.ts:156 */',
        '/** @see runtime.ts:156 */',
        '// see sample.ts:123',
        '// see /src/runtime.ts:156',
        '// see C:\\src\\runtime.ts:156',
        '// see https://github.com/WEELO-Factory/wp-mem/blob/main/runtime.ts:156',
    ];
    for (const comment of rejected) {
        assert.equal(commentCitesLineNumber(comment), true, comment);
    }
});

test('#636 comment check ignores version numbers, times, URL ports and translators notes', async () => {
    const allowed = [
        '// Requires WordPress 6.7 and PHP 8.4.',
        '// Package version 1.2.3 stays compatible.',
        '// Retry after 12:34 local time.',
        '// Window closes at 2026-12-29T11:00:01Z.',
        '// Dev server listens on https://example.test:443/wp-admin/.',
        '// Preview uses https://user@example.test:443/wp-admin/.',
        '// Preview uses https://user:pass@example.test:443/.',
        '//cdn.example:8080',
        '// Load assets from //cdn.example:8080/app.js.',
        '// Local Playground uses http://127.0.0.1:9400/.',
        '// Bind the preview to localhost:8080.',
        '/* translators: %s: page title */',
        '/* translators: 1: opening tag, 2: closing tag */',
        '// Drain pending jobs in processQueue().',
        '// Keep CSS line-height at 1.5.',
        '// The pipeline 12 retry budget is unchanged.',
    ];
    for (const comment of allowed) {
        assert.equal(commentCitesLineNumber(comment), false, comment);
    }

    const css = extractCssComments('/* translators: %s: page title */\n.icon { color: red; }\n');
    assert.equal(commentCitesLineNumber(css[0].text), false);

    const js = await extractJsComments(
        [
            'const url = "https://example.test:443/runtime.ts:156";',
            '// Requires WordPress 6.7 and PHP 8.4.',
            '// Retry after 12:34 local time.',
            '// Dev server listens on https://example.test:443/wp-admin/.',
            '// Preview uses https://user@example.test:443/wp-admin/.',
            '// Load assets from //cdn.example:8080/app.js.',
            '/* translators: %s: page title */',
            '// Drain pending jobs in processQueue().',
            '',
        ].join('\n'),
    );
    assert.deepEqual(
        js.map((comment) => commentCitesLineNumber(comment.text)),
        [false, false, false, false, false, false, false],
    );
});

test('#636 PHP comments that cite line numbers fail the same check', () => {
    withTempRoot(
        {
            'sample.php': ['<?php', '// see runtime.ts:156', '/* translators: %s: page title */', ''].join('\n'),
        },
        (root) => {
            const file = join(root, 'sample.php');
            const comments = extractPhpComments([file])[file];
            assert.equal(commentCitesLineNumber(comments[0].text), true);
            assert.equal(commentCitesLineNumber(comments[1].text), false);
            const classified = classifyComments('sample.php', 'php', comments);
            assert.equal(classified.lineCitations.length, 1);
            assert.match(classified.lineCitations[0], LINE_CITATION_ERROR);
        },
    );
});

test('#636 repository comments no longer cite source line numbers', async () => {
    const violations = await repositoryCommentViolations();
    assert.deepEqual(
        violations.filter((entry) => LINE_CITATION_ERROR.test(entry)),
        [],
    );
});
