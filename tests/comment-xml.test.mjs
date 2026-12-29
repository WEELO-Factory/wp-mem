import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';

import {
    classifyComments,
    extractXmlComments,
    isAllowedComment,
    listScanFiles,
    repositoryCommentViolations,
} from './support/comment-allowlist.mjs';

function withTempRoot(files, run) {
    const directory = mkdtempSync(join(tmpdir(), 'wp-mem-comment-xml-'));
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

test('#533 XML parser reads comments with DOMDocument and ignores markers in attributes', () => {
    withTempRoot(
        {
            'sample.xml.dist': [
                '<?xml version="1.0"?>',
                '<ruleset name="demo">',
                '    <!-- real xml comment -->',
                '    <rule ref="WordPress.Security" message="not a &lt;!-- comment --&gt;"/>',
                '    <description><![CDATA[<!-- also not a comment -->]]></description>',
                '</ruleset>',
                '',
            ].join('\n'),
        },
        (root) => {
            const file = join(root, 'sample.xml.dist');
            const comments = extractXmlComments([file])[file];
            assert.deepEqual(
                comments.map((comment) => comment.text),
                ['<!-- real xml comment -->'],
            );
            assert.equal(comments[0].line, 3);
        },
    );
});

test('#533 XML allowlist keeps deliberate exclusion notes and counts restatements', () => {
    assert.equal(
        isAllowedComment('<!-- Direct $wpdb queries stay in dedicated storage and lock modules. -->', {
            language: 'xml',
        }),
        true,
    );
    assert.equal(
        isAllowedComment('<!-- WordPress security sniffs: escaping and nonces. -->', { language: 'xml' }),
        true,
    );
    assert.equal(
        isAllowedComment('<!-- High-signal PHP and WordPress correctness/safety sniffs. -->', {
            language: 'xml',
        }),
        false,
    );

    const classified = classifyComments(
        'phpcs.xml.dist',
        'xml',
        [
            { line: 15, text: '<!-- PHP 8.1+ compatibility accounting for WordPress core polyfills. -->' },
            { line: 27, text: '<!-- Direct $wpdb queries stay in dedicated storage and lock modules. -->' },
        ],
    );
    assert.equal(classified.disallowed.length, 1);
    assert.equal(classified.allowed.length, 1);
});

test('#533 comment scan includes tooling XML and fails when a restating XML comment is added', async () => {
    assert.equal(
        listScanFiles().some((file) => file.endsWith('phpcs.xml.dist')),
        true,
    );

    await withTempRoot(
        {
            'phpcs.xml.dist': [
                '<?xml version="1.0"?>',
                '<ruleset name="demo">',
                '    <!-- High-signal PHP and WordPress correctness/safety sniffs. -->',
                '    <rule ref="WordPress.PHP.IniSet"/>',
                '</ruleset>',
                '',
            ].join('\n'),
        },
        async (root) => {
            const violations = await repositoryCommentViolations(root, {});
            assert.match(violations.join('\n'), /phpcs\.xml\.dist: non-allowed comments increased from 0 to 1/);
        },
    );
});
