import { casesFor } from './support/unit.mjs';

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
