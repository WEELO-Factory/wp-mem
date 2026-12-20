import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createWorkspace, parseRoute } from '../src/admin/boot.mjs';
import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/databases');
const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));

function mockWorkspaceEnv(initialUrl = 'https://example.test/#/home') {
    const entries = [new URL(initialUrl)];
    let index = 0;
    const listeners = new Map();
    const location = {
        get href() {
            return entries[index].href;
        },
        get origin() {
            return entries[index].origin;
        },
        get hash() {
            return entries[index].hash;
        },
    };
    const win = {
        location,
        history: {
            pushState(_state, _title, url) {
                entries.splice(index + 1);
                entries.push(new URL(url, location.href));
                index = entries.length - 1;
            },
            replaceState(_state, _title, url) {
                entries[index] = new URL(url, location.href);
            },
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
    };
    const popTo = async (nextIndex) => {
        index = nextIndex;
        for (const fn of listeners.get('popstate') || []) {
            await fn();
        }
    };
    const root = { ownerDocument: { defaultView: win } };
    return { root, win, entries, getIndex: () => index, popTo };
}

test('#42 parseRoute round-trips safe database saved view identifiers while keeping default and non-database routes intact', () => {
    assert.deepEqual(parseRoute('#/database/42'), { view: 'database', id: 42 });
    assert.deepEqual(parseRoute('#/database/42/view_board'), {
        view: 'database',
        id: 42,
        savedView: 'view_board',
    });
    assert.deepEqual(parseRoute('#/database/42/view_Ab3xK9pQ'), {
        view: 'database',
        id: 42,
        savedView: 'view_Ab3xK9pQ',
    });
    assert.deepEqual(parseRoute('#/database/42/custom-view_1'), {
        view: 'database',
        id: 42,
        savedView: 'custom-view_1',
    });

    // Reject malformed, overly long, traversal or non-database 3-segment hashes.
    for (const invalid of [
        '#/database/42/',
        '#/database/42/..%2Fsecret',
        '#/database/42/bad.view',
        '#/database/42/<script>',
        '#/database/42/a/b',
        '#/database/42/' + 'v'.repeat(65),
        '#/database/0/view_board',
        '#/database/99999999999999999999/view_board',
        '#/read/12/view_board',
        '#/edit/12/view_board',
    ]) {
        assert.deepEqual(parseRoute(invalid), { view: 'home', id: 0 }, `Expected fallback for ${invalid}`);
    }

    assert.deepEqual(parseRoute('#/read/12'), { view: 'read', id: 12 });
    assert.deepEqual(parseRoute('#/home'), { view: 'home', id: 0 });
});

test('#42 createWorkspace round-trips saved database views across direct entry, navigation, history and replace', async () => {
    const env = mockWorkspaceEnv('https://example.test/#/database/42/view_Priv99');
    const rendered = [];
    const app = createWorkspace(env.root, { workspaceUrl: 'https://example.test/' }, async () => ({}));
    app.register('home', (route) => rendered.push(route));
    app.register('database', (route) => rendered.push(route));

    await app.start();
    assert.equal(env.win.location.hash, '#/database/42/view_Priv99');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Priv99' });

    // Normal default database route stays free of a savedView suffix.
    await app.go('database', 42);
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });

    // Selecting a saved view pushes a new history entry.
    await app.go('database', 42, 'view_Board77');
    assert.equal(env.win.location.hash, '#/database/42/view_Board77');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Board77' });
    assert.equal(env.entries.length, 3);

    // Browser Back and Forward restore the exact database view state.
    await env.popTo(1);
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });
    await env.popTo(2);
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42, savedView: 'view_Board77' });

    // Replacing a deleted or invalid view cleans the current entry without growing history.
    const countBeforeReplace = env.entries.length;
    await app.go('database', 42, '', { replace: true });
    assert.equal(env.entries.length, countBeforeReplace);
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });

    // Unsafe savedView values are stripped before touching URL or state.
    await app.go('database', 42, '../evil');
    assert.equal(env.win.location.hash, '#/database/42');
    assert.deepEqual(rendered.at(-1), { view: 'database', id: 42 });
});

test('#42 PHP view link helper formats safe saved-view links and falls back to the default database link', () => {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                function add_action() {}
                function wp_mem_entry_workspace_url() { return 'https://example.test/'; }
                require $argv[1];
                echo json_encode([
                    'default' => wp_mem_databases_view_link(42),
                    'saved' => wp_mem_databases_view_link(42, 'view_Ab3xK9pQ'),
                    'traversal' => wp_mem_databases_view_link(42, '../secret'),
                    'slash' => wp_mem_databases_view_link(42, 'a/b'),
                    'long' => wp_mem_databases_view_link(42, str_repeat('a', 65)),
                ]);
            `,
            databasesPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.deepEqual(JSON.parse(output), {
        default: 'https://example.test/#/database/42',
        saved: 'https://example.test/#/database/42/view_Ab3xK9pQ',
        traversal: 'https://example.test/#/database/42',
        slash: 'https://example.test/#/database/42',
        long: 'https://example.test/#/database/42',
    });
});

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
