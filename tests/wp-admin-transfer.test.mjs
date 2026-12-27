import assert from 'node:assert/strict';
import { test } from 'node:test';
import { casesFor } from './support/unit.mjs';
import { collectCsvPreservationWarnings, parseCsvPreview, validateCsvCells } from '../src/admin/transfer.mjs';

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
