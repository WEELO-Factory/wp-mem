import assert from 'node:assert/strict';
import { test } from 'node:test';
import { casesFor } from './support/unit.mjs';
import { createWorkspace } from '../src/admin/boot.mjs';
import * as documentModule from '../src/admin/document.mjs';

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

function createMockWorkspaceEnv(initialUrl, config = {}) {
    const entries = [new URL(initialUrl)];
    let index = 0;
    const listeners = new Map();

    const current = () => entries[index];
    const location = {
        get href() {
            return current().href;
        },
        get origin() {
            return current().origin;
        },
        get pathname() {
            return current().pathname;
        },
        get search() {
            return current().search;
        },
        get hash() {
            return current().hash;
        },
    };

    const emitPopstate = () => {
        for (const handler of listeners.get('popstate') || []) {
            handler();
        }
    };

    const win = {
        location,
        history: {
            replaceState(_state, _title, url) {
                entries[index] = new URL(url, current().href);
            },
            pushState(_state, _title, url) {
                entries.splice(index + 1);
                entries.push(new URL(url, current().href));
                index = entries.length - 1;
            },
        },
        addEventListener(event, handler) {
            if (!listeners.has(event)) listeners.set(event, new Set());
            listeners.get(event).add(handler);
        },
        navigateHash(hash) {
            const next = new URL(current().href);
            next.hash = hash;
            entries.splice(index + 1);
            entries.push(next);
            index = entries.length - 1;
            emitPopstate();
        },
        back() {
            assert.ok(index > 0, 'Cannot go back past first history entry');
            index -= 1;
            emitPopstate();
        },
        forward() {
            assert.ok(index < entries.length - 1, 'Cannot go forward past last history entry');
            index += 1;
            emitPopstate();
        },
    };

    const root = { ownerDocument: { defaultView: win } };
    const seen = [];
    const app = createWorkspace(
        root,
        {
            initialId: 42,
            workspaceUrl: 'https://demo.invalid/notes/',
            ...config,
        },
        async () => ({})
    );
    app.register('home', (route) => {
        seen.push(route);
    });
    app.register('read', (route) => {
        seen.push(route);
    });
    app.register('edit', (route) => {
        seen.push(route);
    });
    return { app, win, seen };
}

test('#27 initial permalink with generated block fragment preserves fragment and passes anchor to reader route', async () => {
    const { app, win, seen } = createMockWorkspaceEnv(
        'https://demo.invalid/notes/pricing/#block-b-42abcdef01'
    );

    await app.start();

    assert.equal(win.location.href, 'https://demo.invalid/notes/pricing/#block-b-42abcdef01');
    assert.deepStrictEqual(seen.at(-1), {
        view: 'read',
        id: 42,
        anchor: 'block-b-42abcdef01',
    });
    assert.deepStrictEqual(app.route, {
        view: 'read',
        id: 42,
        anchor: 'block-b-42abcdef01',
    });
});

test('#27 plain permalink with manual anchor preserves anchor across workspace navigation and back/forward history', async () => {
    const { app, win, seen } = createMockWorkspaceEnv(
        'https://demo.invalid/?page_id=42#pricing-faq',
        { workspaceUrl: 'https://demo.invalid/' }
    );

    await app.start();
    assert.equal(win.location.href, 'https://demo.invalid/?page_id=42#pricing-faq');
    assert.deepStrictEqual(seen.at(-1), { view: 'read', id: 42, anchor: 'pricing-faq' });

    // Same-document hash jump to another block anchor stays on the document instead of falling back to home.
    win.navigateHash('#block-b-9988776655');
    await Promise.resolve();
    assert.deepStrictEqual(seen.at(-1), { view: 'read', id: 42, anchor: 'block-b-9988776655' });

    // Navigate away to Home on workspace root.
    await app.go('home');
    assert.equal(win.location.href, 'https://demo.invalid/#/home');
    assert.deepStrictEqual(seen.at(-1), { view: 'home', id: 0 });

    // Back -> second anchor -> first manual anchor, then Forward -> second anchor -> Home.
    win.back();
    await Promise.resolve();
    assert.equal(win.location.href, 'https://demo.invalid/?page_id=42#block-b-9988776655');
    assert.deepStrictEqual(seen.at(-1), { view: 'read', id: 42, anchor: 'block-b-9988776655' });

    win.back();
    await Promise.resolve();
    assert.equal(win.location.href, 'https://demo.invalid/?page_id=42#pricing-faq');
    assert.deepStrictEqual(seen.at(-1), { view: 'read', id: 42, anchor: 'pricing-faq' });

    win.forward();
    await Promise.resolve();
    assert.deepStrictEqual(seen.at(-1), { view: 'read', id: 42, anchor: 'block-b-9988776655' });

    win.forward();
    await Promise.resolve();
    assert.equal(win.location.href, 'https://demo.invalid/#/home');
    assert.deepStrictEqual(seen.at(-1), { view: 'home', id: 0 });
});

test('#27 permalink without fragment still normalizes to #/read/<id> and workspace root ignores non-route fragments', async () => {
    const plain = createMockWorkspaceEnv('https://demo.invalid/notes/pricing/');
    await plain.app.start();
    assert.equal(plain.win.location.href, 'https://demo.invalid/notes/pricing/#/read/42');
    assert.deepStrictEqual(plain.seen.at(-1), { view: 'read', id: 42 });

    const bare = createMockWorkspaceEnv('https://demo.invalid/notes/pricing/#');
    await bare.app.start();
    assert.equal(bare.win.location.href, 'https://demo.invalid/notes/pricing/#/read/42');
    assert.deepStrictEqual(bare.seen.at(-1), { view: 'read', id: 42 });

    const rootOnly = createMockWorkspaceEnv('https://demo.invalid/notes/#block-b-42abcdef01', {
        initialId: 0,
    });
    await rootOnly.app.start();
    assert.equal(rootOnly.win.location.href, 'https://demo.invalid/notes/#/home');
    assert.deepStrictEqual(rootOnly.seen.at(-1), { view: 'home', id: 0 });
});

test('#27 parseDocumentAnchor and findAnchorTarget handle encoded, malformed, missing, and scoped anchors safely', () => {
    assert.equal(typeof documentModule.parseDocumentAnchor, 'function');
    assert.equal(typeof documentModule.findAnchorTarget, 'function');

    assert.equal(documentModule.parseDocumentAnchor('#block-b-a1b2c3d4e5'), 'block-b-a1b2c3d4e5');
    assert.equal(documentModule.parseDocumentAnchor('#pricing-faq'), 'pricing-faq');
    assert.equal(documentModule.parseDocumentAnchor('#section%202'), 'section 2');
    assert.equal(documentModule.parseDocumentAnchor('#%E0%A4%A'), '%E0%A4%A');
    assert.equal(documentModule.parseDocumentAnchor('#/read/42'), '');
    assert.equal(documentModule.parseDocumentAnchor('#'), '');
    assert.equal(documentModule.parseDocumentAnchor(''), '');

    const target = { getAttribute: (name) => (name === 'id' ? 'block-b-123' : null) };
    const special = { getAttribute: (name) => (name === 'id' ? '123:special' : null) };
    const container = {
        querySelector(selector) {
            if (selector === '#block-b-123') return target;
            throw new SyntaxError('invalid selector');
        },
        querySelectorAll() {
            return [target, special];
        },
    };

    assert.equal(documentModule.findAnchorTarget(container, 'block-b-123'), target);
    assert.equal(documentModule.findAnchorTarget(container, '123:special'), special);
    assert.equal(documentModule.findAnchorTarget(container, 'missing-anchor'), null);
    assert.equal(documentModule.findAnchorTarget(container, ''), null);
    assert.equal(documentModule.findAnchorTarget(null, 'block-b-123'), null);
});
