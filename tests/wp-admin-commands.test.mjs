import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/commands');

check(
    83,
    'shortcut',
    "Command K opens search from the workspace.",
    {
        "key": "k",
        "metaKey": true
    },
    "search",
);

check(
    83,
    'shortcut',
    "Ctrl K opens search on a non-Mac keyboard.",
    {
        "key": "K",
        "ctrlKey": true
    },
    "search",
);

check(
    83,
    'shortcut',
    "Typing in the document leaves Ctrl K available to the link editor.",
    {
        "key": "k",
        "ctrlKey": true,
        "editable": true
    },
    null,
);

check(
    83,
    'shortcut',
    "Keyboard composition cannot trigger a workspace action.",
    {
        "key": "k",
        "metaKey": true,
        "isComposing": true
    },
    null,
);

check(
    83,
    'inboxCount',
    "The unread badge counts only unread updates on pages this user may read.",
    {
        "items": [
            {
                "pageId": 1,
                "read": false
            },
            {
                "pageId": 1,
                "read": true
            },
            {
                "pageId": 2,
                "read": false
            }
        ],
        "visible": [
            1
        ]
    },
    1,
);
