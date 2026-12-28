import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { extname, join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('..', import.meta.url));
const PRODUCTION_EXTENSIONS = new Set(['.php', '.js', '.mjs', '.jsx']);
const ISSUE_BREADCRUMB = /\(#\d{3,}\)/;
const NUMBERED_STEP = /\/\/ \d+\.\s/;

function walkProductionFiles(root = repoRoot) {
    const files = [join(root, 'wp-mem.php')];
    for (const directory of ['includes', 'src']) {
        walk(join(root, directory), files);
    }
    return files.sort();
}

function walk(directory, files) {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
        const full = join(directory, entry.name);
        if (entry.isDirectory()) {
            walk(full, files);
            continue;
        }
        if (entry.isFile() && PRODUCTION_EXTENSIONS.has(extname(entry.name))) {
            files.push(full);
        }
    }
}

export function commentSpans(source, language) {
    const spans = [];
    let i = 0;
    let state = 'code';
    let start = 0;
    const hashComments = language === 'php';

    while (i < source.length) {
        const ch = source[i];
        const next = source[i + 1];
        if (state === 'code') {
            if (ch === '/' && next === '/') {
                state = 'line';
                start = i;
                i += 2;
                continue;
            }
            if (ch === '/' && next === '*') {
                state = 'block';
                start = i;
                i += 2;
                continue;
            }
            if (hashComments && ch === '#') {
                state = 'line';
                start = i;
                i += 1;
                continue;
            }
            if (ch === "'" || ch === '"' || (language !== 'php' && ch === '`')) {
                state = ch;
                i += 1;
                continue;
            }
            i += 1;
            continue;
        }
        if (state === 'line') {
            if (ch === '\n') {
                spans.push({ start, end: i });
                state = 'code';
            }
            i += 1;
            continue;
        }
        if (state === 'block') {
            if (ch === '*' && next === '/') {
                spans.push({ start, end: i + 2 });
                state = 'code';
                i += 2;
                continue;
            }
            i += 1;
            continue;
        }
        if (ch === '\\') {
            i += 2;
            continue;
        }
        if (ch === state) state = 'code';
        i += 1;
    }
    if (state === 'line' || state === 'block') spans.push({ start, end: source.length });
    return spans;
}

function languageFor(file) {
    return file.endsWith('.php') ? 'php' : 'js';
}

function lineNumberAt(source, offset) {
    return source.slice(0, offset).split('\n').length;
}

export function findCommentHygieneViolationsInSource(source, language, label = 'source') {
    const violations = [];
    for (const span of commentSpans(source, language)) {
        const comment = source.slice(span.start, span.end);
        const line = lineNumberAt(source, span.start);
        if (ISSUE_BREADCRUMB.test(comment)) {
            violations.push(`${label}:${line}: issue-number breadcrumb in comment`);
        }
        if (NUMBERED_STEP.test(comment)) {
            violations.push(`${label}:${line}: numbered step-narration comment`);
        }
    }
    return violations;
}

export function findCommentHygieneViolations(files = walkProductionFiles(), root = repoRoot) {
    const violations = [];
    for (const file of files) {
        violations.push(
            ...findCommentHygieneViolationsInSource(
                readFileSync(file, 'utf8'),
                languageFor(file),
                relative(root, file),
            ),
        );
    }
    return violations;
}

test('#605 production comments omit issue-number breadcrumbs and numbered step narration', () => {
    assert.deepEqual(findCommentHygieneViolations(), []);
});

test('#605 comment hygiene flags breadcrumbs and numbered steps only inside comments', () => {
    const php = [
        '<?php',
        '// Keep (#576) out of comments.',
        '// 1. Narrate the next step.',
        "$label = 'Visible copy (#361) stays allowed.';",
        '// Roadmap (#15) is below the three-digit breadcrumb pattern.',
        '/* Block comment (#420) is also a breadcrumb. */',
        '',
    ].join('\n');
    assert.deepEqual(findCommentHygieneViolationsInSource(php, 'php', 'sample.php'), [
        'sample.php:2: issue-number breadcrumb in comment',
        'sample.php:3: numbered step-narration comment',
        'sample.php:6: issue-number breadcrumb in comment',
    ]);
});
