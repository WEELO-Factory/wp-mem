import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/databases');

check(
    85,
    'chooseLayout',
    "A status field enables a saved board layout.",
    {
        "layout": "board",
        "types": [
            "status",
            "text"
        ]
    },
    "board",
);

check(
    85,
    'chooseLayout',
    "A calendar falls back to the table after its last date field is removed.",
    {
        "layout": "calendar",
        "types": [
            "text"
        ]
    },
    "table",
);

check(
    85,
    'chooseLayout',
    "An unknown layout falls back to the table.",
    {
        "layout": "unknown",
        "types": []
    },
    "table",
);

check(
    85,
    'applySavedRecord',
    "A rejected card move leaves the prior status intact.",
    {
        "records": [
            {
                "id": 2,
                "status": "Todo"
            }
        ],
        "result": {
            "ok": false,
            "record": {
                "id": 2,
                "status": "Done"
            }
        }
    },
    [
        {
            "id": 2,
            "status": "Todo"
        }
    ],
);

check(
    85,
    'applySavedRecord',
    "A saved edit updates the source row exactly once and preserves its neighbors.",
    {
        "records": [
            {
                "id": 2,
                "status": "Todo"
            },
            {
                "id": 3,
                "status": "Done"
            }
        ],
        "result": {
            "ok": true,
            "record": {
                "id": 2,
                "status": "Review"
            }
        }
    },
    [
        {
            "id": 2,
            "status": "Review"
        },
        {
            "id": 3,
            "status": "Done"
        }
    ],
);
