import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/document');

check(
    82,
    'documentRoute',
    "A reader requesting edit access to page 12 gets its reading view.",
    {
        "pageId": 12,
        "canRead": true,
        "canEdit": false,
        "mode": "edit"
    },
    {
        "view": "read",
        "pageId": 12
    },
);

check(
    82,
    'documentRoute',
    "An inaccessible deep link exposes neither a page ID nor an editor.",
    {
        "pageId": 99,
        "canRead": false,
        "canEdit": false,
        "mode": "read"
    },
    {
        "view": "unavailable",
        "pageId": null
    },
);

check(
    82,
    'documentRoute',
    "An authorized editor can open page 12 in the workspace editor.",
    {
        "pageId": 12,
        "canRead": true,
        "canEdit": true,
        "mode": "edit"
    },
    {
        "view": "edit",
        "pageId": 12
    },
);

check(
    82,
    'canNavigate',
    "Leaving an unsaved draft requires explicit confirmation.",
    {
        "dirty": true,
        "confirmed": false
    },
    false,
);

check(
    82,
    'canNavigate',
    "A saved document can navigate without a confirmation step.",
    {
        "dirty": false,
        "confirmed": false
    },
    true,
);
