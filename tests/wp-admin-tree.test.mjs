import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/tree');

check(
    81,
    'sidebarRows',
    "Opening Brief expands Project and displays its child one level below it.",
    {
        "pages": [
            {
                "id": 1,
                "title": "Project",
                "parent": 0
            },
            {
                "id": 2,
                "title": "Brief",
                "parent": 1
            }
        ],
        "current": 2,
        "expanded": []
    },
    [
        {
            "id": 1,
            "depth": 0,
            "active": false,
            "expanded": true
        },
        {
            "id": 2,
            "depth": 1,
            "active": true,
            "expanded": false
        }
    ],
);

check(
    81,
    'sidebarRows',
    "A readable page whose parent is absent stays reachable at the top level.",
    {
        "pages": [
            {
                "id": 3,
                "title": "Public",
                "parent": 9
            }
        ],
        "current": 3,
        "expanded": []
    },
    [
        {
            "id": 3,
            "depth": 0,
            "active": true,
            "expanded": false
        }
    ],
);

check(
    81,
    'sidebarRows',
    "A collapsed branch hides descendants when a different root is active.",
    {
        "pages": [
            {
                "id": 1,
                "parent": 0
            },
            {
                "id": 2,
                "parent": 1
            },
            {
                "id": 3,
                "parent": 0
            }
        ],
        "current": 3,
        "expanded": []
    },
    [
        {
            "id": 1,
            "depth": 0,
            "active": false,
            "expanded": false
        },
        {
            "id": 3,
            "depth": 0,
            "active": true,
            "expanded": false
        }
    ],
);

check(
    81,
    'visiblePins',
    "Stale and duplicate favorites disappear without changing pin order.",
    {
        "pins": [
            7,
            2,
            7,
            5
        ],
        "visible": [
            2,
            7
        ]
    },
    [
        7,
        2
    ],
);
