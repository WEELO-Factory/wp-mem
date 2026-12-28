import assert from 'node:assert/strict';
import { test } from 'node:test';
import { casesFor } from './support/unit.mjs';
import {
    collectCsvPreservationWarnings,
    isSafePreviewUrl,
    parseCsvPreview,
    validateCsvCells,
} from '../src/admin/transfer.mjs';

const check = casesFor('admin/transfer');

check(
    87,
    'availableDownloads',
    "Opening the page menu offers Markdown and HTML for a readable page.",
    {
        "kind": "page",
        "canRead": true
    },
    [
        "markdown",
        "html"
    ],
);

check(
    87,
    'availableDownloads',
    "The database view menu offers a CSV download.",
    {
        "kind": "view",
        "canRead": true
    },
    [
        "csv"
    ],
);

check(
    87,
    'availableDownloads',
    "Inaccessible content offers no downloads.",
    {
        "kind": "page",
        "canRead": false
    },
    [],
);

check(
    87,
    'importKind',
    "A mixed-case archive name selects the ZIP importer.",
    {
        "filename": "Team Export.ZIP"
    },
    "zip",
);

check(
    87,
    'importKind',
    "An unsupported filename cannot trigger an import.",
    {
        "filename": "notes.md.exe"
    },
    null,
);

test('#72 CSV preview helpers report all cell errors past ten and flag values whose formatting changes under number or boolean types', () => {
    const lines = [
        'Code,Amount,Flag',
        '001,1.50,yes',
        '10,2,true',
    ];
    for (let i = 1; i <= 12; i++) {
        lines.push(`bad-${i},3,false`);
    }
    const parsed = parseCsvPreview(lines.join('\n'), 10);
    assert.equal(parsed.totalRows, 14);

    const types = { Code: 'number', Amount: 'number', Flag: 'boolean' };
    const errors = validateCsvCells(parsed.headers, parsed.rows, types);
    assert.equal(errors.length, 12);
    assert.equal(errors[0].row, 4);
    assert.equal(errors[11].row, 15);

    const warnings = collectCsvPreservationWarnings(parsed.headers, parsed.rows, types);
    assert.deepStrictEqual(
        warnings.map((w) => [w.row, w.column, w.value, w.expectedType]),
        [
            [2, 'Code', '001', 'number'],
            [2, 'Amount', '1.50', 'number'],
            [2, 'Flag', 'yes', 'boolean'],
        ],
    );
});

test('#551 import preview isSafePreviewUrl blocks protocol-relative, backslash, control-char, and unsafe link/image URLs while preserving safe URLs', () => {
    const safeLinkUrls = [
        '/docs/guide',
        '/wp-content/uploads/report.pdf',
        '#highlights',
        'https://wordpress.org/documentation/',
        'http://example.org/spec',
        'mailto:team@example.org',
    ];
    const safeImageUrls = [
        '/wp-content/uploads/chart.png',
        'https://example.org/chart.png',
        'http://example.org/chart.png',
    ];
    const unsafeBoth = [
        '',
        '//evil.example',
        '//evil.example/x.png',
        '///evil.example/x.png',
        '/\\evil.example',
        '/\\evil.example/x.png',
        '\\/evil.example/x.png',
        '\\\\evil.example/x.png',
        '\\evil.example/x.png',
        '/\t/evil.example',
        '/\n/evil.example/x.png',
        '/\r\\evil.example/x.png',
        'https:/\\evil.example/x.png',
        'https:///evil.example/x.png',
        'http:evil.example/x.png',
        'javascript:alert(1)',
        'data:image/png;base64,AAAA',
        'vbscript:msgbox(1)',
        'file:///etc/passwd',
    ];

    for (const url of safeLinkUrls) {
        assert.equal(isSafePreviewUrl(url, { allowMailto: true, allowHash: true }), true, `Expected safe preview link: ${JSON.stringify(url)}`);
    }
    for (const url of safeImageUrls) {
        assert.equal(isSafePreviewUrl(url, { allowMailto: false, allowHash: false }), true, `Expected safe preview image: ${JSON.stringify(url)}`);
    }
    for (const url of unsafeBoth) {
        assert.equal(isSafePreviewUrl(url, { allowMailto: true, allowHash: true }), false, `Expected unsafe preview link: ${JSON.stringify(url)}`);
        assert.equal(isSafePreviewUrl(url, { allowMailto: false, allowHash: false }), false, `Expected unsafe preview image: ${JSON.stringify(url)}`);
    }
    assert.equal(isSafePreviewUrl('mailto:team@example.org', { allowMailto: false, allowHash: false }), false);
    assert.equal(isSafePreviewUrl('#section', { allowMailto: false, allowHash: false }), false);
    assert.equal(isSafePreviewUrl('tel:+15551234567', { allowMailto: true, allowHash: true }), false);
    assert.equal(isSafePreviewUrl('/&#47;evil.example', { allowMailto: true, allowHash: true }), false);
    assert.equal(isSafePreviewUrl('/&#92;evil.example', { allowMailto: true, allowHash: true }), false);
    assert.equal(isSafePreviewUrl('/docs/a\u007fb', { allowMailto: true, allowHash: true }), false);
});
