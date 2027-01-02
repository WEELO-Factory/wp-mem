import { JSDOM } from 'jsdom';
import { strict as assert } from 'node:assert';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { setImmediate } from 'node:timers/promises';
// Mount the same modules as the plugin. Only REST and platform APIs absent from jsdom are simulated.
const dom = new JSDOM(
    '<!doctype html><html data-wp-mem-appearance="system"><body class="wp-mem-workspace wp-core-ui"><div id="wp-mem-root"></div><div id="wp-mem-switch"><form id="wp-mem-native-form" method="post"><button>WordPress admin</button></form></div></body></html>',
    { url: 'https://demo.invalid/notes/review/', pretendToBeVisual: true }
);
const w = dom.window;
const mq = Object.assign(new w.EventTarget(), { matches: false, addListener() {}, removeListener() {} });
w.matchMedia = () => mq;
w.HTMLElement.prototype.scrollIntoView = function () {};
w.HTMLElement.prototype.scrollTo = function () {};
w.scrollTo = function () {};
w.HTMLDialogElement.prototype.showModal = function () {
    this.open = true;
};
w.HTMLDialogElement.prototype.close = function () {
    this.open = false;
    this.dispatchEvent(new w.Event('close'));
};
w.CSS ||= {};
w.CSS.escape ||= String;
w.ResizeObserver = class {
    observe() {}
    disconnect() {}
    unobserve() {}
};
for (const k of [
    'window',
    'document',
    'location',
    'history',
    'navigator',
    'HTMLElement',
    'HTMLIFrameElement',
    'SVGElement',
    'Document',
    'File',
    'MouseEvent',
    'FocusEvent',
    'EventTarget',
    'HTMLInputElement',
    'HTMLButtonElement',
    'Node',
    'NodeFilter',
    'CSS',
    'Element',
    'Event',
    'CustomEvent',
    'MutationObserver',
    'DOMParser',
    'AbortController',
    'AbortSignal',
    'localStorage',
    'requestAnimationFrame',
    'cancelAnimationFrame',
    'getComputedStyle',
    'matchMedia',
    'ResizeObserver',
    'KeyboardEvent',
])
    Object.defineProperty(globalThis, k, { value: w[k], configurable: true });
// Use the same components and React as the bundle, with wp.* supplied by
// the build dependencies in place of wp-admin's script loader.
const require = createRequire(new URL('../../scripts/dataviews/package.json', import.meta.url));
w.React = require('react');
w.ReactDOM = require('react-dom');
w.wp = Object.fromEntries(
    ['components', 'element', 'i18n', 'primitives'].map((name) => [name, require('@wordpress/' + name)])
);
const bundle = readFileSync(new URL('../../assets/admin/workspace.js', import.meta.url), 'utf8');
w.wpMemWorkspace = new Function(bundle + '\nreturn wpMemWorkspace;')();
const recentPage = {
    id: 12,
    title: 'Release checklist for the international customer support and operations teams',
    status: 'draft', hasShares: true, isEmptyDraft: false,
    parentId: 0, section: 'shared', canEdit: false,
};
const emptyDraftPage = {
    id: 14,
    title: 'Workshop delivery follow-up',
    status: 'draft', hasShares: false, isEmptyDraft: true,
    parentId: 0, section: 'personal', canEdit: true,
};
const pages = [
    { id: 2, title: 'Plans', status: 'draft', isEmptyDraft: false, parentId: 0, section: 'personal', canEdit: true },
    { id: 9, title: 'Review', parentId: 2, section: 'personal', canEdit: true },
    recentPage,
    emptyDraftPage,
];
const requests = [],
    failed = [],
    errors = [];
const realErr = console.error;
console.error = (...args) => {
    realErr(...args);
    errors.push(args);
};
w.addEventListener('error', (e) => {
    errors.push(e.message);
    realErr(e.error);
});
const config = {
    modules: [],
    userId: 1,
    userName: 'Test Person',
    siteName: 'Working Notes',
    canCreate: true,
    canCreatePost: true,
    initialId: 9,
    restRoot: 'https://demo.invalid/wp-json/',
    adminUrl: 'https://demo.invalid/wp-admin/',
    workspaceUrl: 'https://demo.invalid/notes/',
    nativeUrl: 'https://demo.invalid/wp-admin/index.php',
};
config.modules = ['frame', 'tree', 'document', 'commands', 'responsive', 'databases', 'sharing', 'transfer'];
let templateSaved = false;
let nativeCollabActive = false;
let accountHandler = null;
const searchPayload = {
    results: [
        {
            id: 'page:12',
            objectId: 12,
            pageId: 12,
            type: 'page',
            title: recentPage.title,
            snippet: 'Verify handoff access with support.',
            isEmptyDraft: false,
            status: 'draft',
            visibility: 'private',
            hasShares: true,
            route: { view: 'read', id: 12 },
        },
        {
            id: 'page:2',
            objectId: 2,
            pageId: 2,
            type: 'page',
            title: 'Plans',
            snippet: '',
            isEmptyDraft: true,
            status: 'draft',
            visibility: 'private',
            hasShares: false,
            route: { view: 'read', id: 2 },
        },
        {
            id: 'page:15',
            objectId: 15,
            pageId: 15,
            type: 'page',
            title: 'Team guide',
            snippet: 'Internal publication.',
            isEmptyDraft: false,
            status: 'private',
            visibility: 'internal',
            hasShares: false,
            route: { view: 'read', id: 15 },
        },
        {
            id: 'comment:44',
            objectId: 44,
            commentId: 44,
            pageId: 9,
            type: 'comment',
            title: 'Review',
            snippet: 'Confirm rollback plan in Discuss.',
            route: { view: 'read', id: 9, discussion: { scope: 'comment', threadId: '44' } },
        },
    ],
    authors: [],
};
let searchHandler = null;
let treeHandler = null;
let directoryHandler = null;
let pinHandler = null;
let wikiHomesState = [];
let pinsState = [];
let pinItemsState = [];
const accountPayloads = [];
const fetch = async ({ path, method = 'GET', data, signal }) => {
    requests.push(path);
    const route = path.split('?')[0].replace(/^\/wp-mem\/v1/, '');
    if (route === '/account' && method === 'POST') {
        accountPayloads.push(data);
        if (accountHandler) return accountHandler(data);
        return { appearance: data?.appearance || 'system' };
    }
    if (route === '/section-order' && method === 'POST') {
        return {
            home: data?.home || ['assignments', 'recents', 'favorites', 'pages', 'posts', 'databases'],
            sidebar: data?.sidebar || ['wikis', 'create', 'favorites', 'recents', 'personal', 'shared', 'databases'],
            scope: 'self-site',
        };
    }
    if (route === '/wiki/index') return { rootPageId: 0, totalPages: 0, sections: {}, wikiHomes: wikiHomesState };
    if (route === '/tree' && treeHandler) return treeHandler(signal);
    if (route === '/tree')
        return {
            pages,
            expanded: [2],
            pins: pinsState,
            pinItems: pinItemsState,
            recents: [recentPage, emptyDraftPage],
            lastPageId: 0,
            wikiHomes: wikiHomesState,
        };
    if (route === '/tree/visit') return { recents: [{ id: 9, title: 'Review', isEmptyDraft: false }, recentPage, emptyDraftPage] };
    if (route === '/tree/expanded') return { expanded: [2] };
    if (route === '/tree/pin') {
        if (pinHandler) return pinHandler();
        const pageId = Number(data?.pageId || 0);
        const pinned = Boolean(data?.pinned);
        if (pageId > 0) {
            pinsState = pinned
                ? pinsState.includes(pageId)
                    ? pinsState
                    : [...pinsState, pageId]
                : pinsState.filter((id) => id !== pageId);
            pinItemsState = pinsState.map((id) => pages.find((p) => p.id === id)).filter(Boolean);
        }
        return { pins: pinsState, pinItems: pinItemsState };
    }
    if (route === '/inbox') return { items: [], unread: 0 };
    if (route === '/search') {
        if (searchHandler) return searchHandler({ path, signal });
        return searchPayload;
    }
    if (route === '/document/9')
        return {
            ...pages[1],
            canNativeEdit: true,
            ancestors: [pages[0]],
            editUrl: 'https://demo.invalid/wp-admin/post.php?post=9&action=edit&wp_mem_embed=1',
            html: '<p id="a">Working document.</p><script>window.injected=true;</script><a data-wm-action="new" href="#">Safe</a><div data-post-id="9" data-wp-mem-checklist="true"><input type="checkbox" class="wp-mem-checklist__checkbox"></div>',
        };
    if (route === '/document/new')
        return {
            editUrl: 'https://demo.invalid/wp-admin/post-new.php?post_type=page&wp_mem_embed=1',
            canEdit: true,
        };
    if (route === '/databases' && directoryHandler) return directoryHandler();
    if (route === '/databases')
        return {
            databases: [{ id: 17, title: 'Projects', recordCount: 3, schema: [], views: [] }],
            canCreate: true,
        };
    if (route === '/databases/17') {
        // Hold the refetch so the next dialog must use the acknowledged write.
        if (templateSaved) return new Promise(() => {});
        const view = { id: 'list', name: 'List', layout: 'list', visibility: 'shared' };
        return {
            database: {
                id: 17,
                title: 'Projects',
                fields: [],
                views: [view],
                templates: [],
                canEdit: true,
                canCreateRecord: true,
            },
            activeView: view,
            records: [],
            people: [],
            pagination: { page: 1, total: 0 },
        };
    }
    if (route === '/databases/17/templates' && method === 'POST') {
        templateSaved = true;
        return { templates: [{ id: 'review', name: data.name, fields: {} }] };
    }
    if (route === '/records/9/context') return { isRecord: false };
    if (route === '/sharing/pages/17' && method === 'GET')
        return {
            page: { id: 17, title: 'Projects', postType: 'wp_mem_db' },
            level: 'manage',
            access: { read: true, comment: false, edit: true, manage: true, share: true },
            counts: {},
            links: [],
            invites: [],
            grants: [],
            presence: [],
        };
    if (route === '/sharing/pages/9')
        return {
            page: { id: 9, title: 'Review', revision: 1, liveEditing: true },
            access: { read: true, comment: true, edit: true, share: true },
            counts: { comments: 2 },
            nativeCollab: { supported: nativeCollabActive, active: nativeCollabActive, notesSupported: true, wpVersion: '7.2' },
            links: [],
            invites: [],
            grants: [],
            presence: [],
        };
    if (route === '/sharing/pages/9/discussions')
        return {
            pageId: 9,
            commentsOpen: true,
            canComment: true,
            canEdit: true,
            comments: [
                {
                    id: 41,
                    parentId: 0,
                    authorId: 1,
                    authorName: 'Test Person',
                    content: 'Initial review thread.',
                    mentions: [],
                    createdAt: '2026-04-12T10:00:00Z',
                    replies: [
                        {
                            id: 44,
                            parentId: 41,
                            authorId: 1,
                            authorName: 'Test Person',
                            content: 'Confirm rollback plan in Discuss.',
                            mentions: [],
                            createdAt: '2026-04-12T10:05:00Z',
                            replies: [],
                        },
                    ],
                },
            ],
            notes: [],
        };
    if (route === '/sharing/pages/9/presence' || route === '/sharing/pages/9/presence/leave')
        return { participants: [], revision: 1 };
    failed.push(path);
    throw new Error('Unexpected request ' + path);
};
const root = document.querySelector('#wp-mem-root');
const q = (s) => root.querySelector(s);
const settle = async () => {
    await setImmediate();
    await new Promise((resolve) => w.requestAnimationFrame(resolve));
    await setImmediate();
};
try {
    const app = await w.wpMemWorkspace.boot(root, config, fetch);
    await settle();
    assert.equal(location.href, 'https://demo.invalid/notes/review/#/read/9');
    assert.match(q('#wm-content').textContent, /Working document/);
    assert.match(q('#wm-sidebar').textContent, /New post/);
    await app.go('home');
    await settle();
    assert.equal(location.href, 'https://demo.invalid/notes/#/home');
    assert(document.body.classList.contains('wp-mem-ready'));
    assert.equal(q('#wm-admin [data-wm-switch="native"]').form, document.querySelector('#wp-mem-switch form'));
    assert.equal(q('#wm-sidebar > .wm-site strong').textContent, config.siteName);
    assert.equal(q('#wm-sidebar [data-wm-action="wiki"]'), null, '#496 With no configured or accessible wiki, sidebar omits empty wiki shortcuts.');
    assert.equal(q('#wm-sidebar [data-wm-action="wiki-home"]'), null);
    wikiHomesState = [{ id: 9, title: 'Review Handbook', kind: 'home', route: { view: 'read', id: 9 } }];
    app.emit('pages-changed');
    await settle();
    const singleWikiBtn = q('#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="9"]');
    assert(singleWikiBtn, 'Single readable handbook must appear in sidebar');
    assert.equal(singleWikiBtn.previousElementSibling, q('#wm-sidebar [data-wm-action="search"]'));
    singleWikiBtn.focus();
    assert.equal(document.activeElement, singleWikiBtn);
    wikiHomesState = [];
    app.emit('pages-changed');
    await settle();
    assert.equal(q('#wm-sidebar [data-wm-action="wiki-home"]'), null);
    assert.equal(
        document.activeElement,
        q('#wm-sidebar [data-wm-action="inbox"]'),
        'Focus must move to a usable sidebar control when a focused wiki shortcut disappears'
    );
    wikiHomesState = [
        { id: 2, title: 'Plans', kind: 'home', route: { view: 'read', id: 2 } },
        { id: 9, title: 'Review', kind: 'home', route: { view: 'read', id: 9 } },
    ];
    app.emit('pages-changed');
    await settle();
    assert.equal(root.querySelectorAll('#wm-sidebar [data-wm-action="wiki-home"]').length, 2, 'Two readable handbooks group under Wikis; pinning one moves it to Favorites without duplicating the shortcut.');
    const handbook = () => q('#wm-sidebar [data-wm-action="wiki-home"][data-wiki-home-id="9"]');
    const oldButton = handbook();
    oldButton.focus();
    // Simulate a browser that reports the detached button until focus is reassigned.
    const activeElement = Object.getOwnPropertyDescriptor(w.Document.prototype, 'activeElement').get;
    Object.defineProperty(document, 'activeElement', {
        configurable: true,
        get() {
            const active = activeElement.call(document);
            return active === document.body && !oldButton.isConnected ? oldButton : active;
        },
    });
    pinsState = [2];
    pinItemsState = [pages[0]];
    app.emit('pages-changed');
    await settle();
    delete document.activeElement;
    assert.equal(oldButton.isConnected, false);
    assert.equal(root.querySelectorAll('#wm-sidebar [data-wm-action="wiki-home"]').length, 1);
    assert.ok(document.activeElement === handbook(), 'Focus follows the handbook out of the Wikis panel');
    pinsState = [];
    pinItemsState = [];
    app.emit('pages-changed');
    await settle();
    assert.ok(document.activeElement === handbook(), 'Focus follows the handbook back into the Wikis panel');
    q('#wm-toggle').focus();
    wikiHomesState = [];
    app.emit('pages-changed');
    await settle();
    assert.ok(document.activeElement === q('#wm-toggle'), 'Tree updates leave toolbar focus alone');

    const obsoleteTree = Promise.withResolvers();
    let treeSignal;
    treeHandler = (signal) => {
        treeSignal = signal;
        return obsoleteTree.promise;
    };
    await app.go('wiki');
    await settle();
    assert.equal(treeSignal.aborted, false, 'Leaving the wiki cancels the read even when the transport ignores cancellation.');
    await app.go('home');
    await settle();
    assert.equal(treeSignal.aborted, true);
    obsoleteTree.resolve({ pages: [] });
    await settle();
    const plansRow = '#wm-tree [data-wm-action="tree-open"][data-id="2"]';
    assert(q(plansRow), 'A response from a previous wiki visit must not remove pages');

    const closedTree = { pages, expanded: [], pins: [], pinItems: [], recents: [], wikiHomes: [] };
    const delayedRead = Promise.withResolvers();
    treeHandler = () => delayedRead.promise;
    app.emit('pages-changed');
    await settle();
    q('#wm-tree [aria-label="Add to favorites — Plans"]').click();
    await settle();
    const favorite = '#wm-sidebar [aria-label="Unpin Plans"]';
    assert(q(favorite), 'A saved pin must appear while the tree is still refreshing. Keep an acknowledged favorite across a page refresh, then let an unpin started before the next refresh finish against the newly loaded tree.');
    delayedRead.resolve(closedTree);
    await settle();
    assert(q(favorite), 'The delayed tree must not undo the pin');
    assert.equal(q('#wm-tree [data-wm-action="tree-open"][data-id="9"]'), null, 'The tree still updates untouched branches');

    const delayedUnpin = Promise.withResolvers();
    pinHandler = () => delayedUnpin.promise;
    q(favorite).click();
    await settle();
    treeHandler = null;
    app.emit('pages-changed');
    await settle();
    assert(q('#wm-tree [data-wm-action="tree-open"][data-id="9"]'));
    assert(q(favorite));
    pinsState = [];
    pinItemsState = [];
    delayedUnpin.resolve({ pins: pinsState, pinItems: pinItemsState });
    await settle();
    assert.equal(q(favorite), null, 'The saved unpin must apply to the refreshed sidebar');

    const deniedTree = Promise.withResolvers();
    const latePin = Promise.withResolvers();
    treeHandler = () => deniedTree.promise;
    pinHandler = () => latePin.promise;
    await app.go('wiki');
    await settle();
    q('#wm-tree [aria-label="Add to favorites — Plans"]').click();
    await settle();
    deniedTree.reject({ data: { status: 403 }, message: 'Sidebar access denied.' });
    await settle();
    assert.match(q('#wm-sidebar').textContent, /Sidebar access denied/, 'A pin acknowledged after access was denied must not recreate the sidebar.');
    latePin.resolve({ pins: [2], pinItems: [pages[0]] });
    await settle();
    assert.doesNotMatch(q('#wm-sidebar').textContent, /Plans/);
    assert.match(q('#wm-sidebar').textContent, /Sidebar access denied/);
    treeHandler = null;
    pinHandler = null;
    app.emit('pages-changed');
    await app.go('home');
    await settle();
    assert(q(plansRow));
    assert(q('#wm-admin [data-wm-switch="native"] svg'));
    assert(q('#wm-admin [data-wm-action="appearance"] svg'));
    assert.equal(q('#wm-admin #wp-mem-appearance-control').textContent, '');
    assert.equal(q('#wm-admin #wp-mem-appearance-control').getAttribute('aria-label'), 'Appearance: System');
    assert.equal(document.documentElement.dataset.wpMemScheme, undefined);
    assert(q('#wm-admin [data-wm-action="trash"] .dashicons-trash'));
    assert(q('#wm-content').textContent.includes('Test'));
    assert(q('#wm-sidebar .components-button'));
    assert(q('#wm-content .components-card'));
    // Older WordPress versions supply the menu font without the SVG registry.
    assert(q('#wm-sidebar [data-wm-action="new"] .dashicons-admin-page[aria-hidden="true"]'));
    assert(q('#wm-sidebar [data-wm-action="new-post"] .dashicons-admin-post[aria-hidden="true"]'));
    const recentToggle = [...root.querySelectorAll('#wm-sidebar .components-panel__body-toggle')].find(
        (button) => button.textContent === 'Recent'
    );
    recentToggle.click();
    await settle();
    const recentRow = q(`#wm-sidebar [data-wm-action="read-${recentPage.id}"]`);
    assert(recentRow.classList.contains('has-text'), 'Core should align the title as a labeled button');
    const homeRecent = q(`#wm-content .wm-home-item[data-id="${recentPage.id}"]`);
    for (const row of [recentRow, homeRecent]) {
        assert.equal(row.title, recentPage.title);
        assert.equal(row.querySelector('.wm-item-title').textContent, recentPage.title);
        assert.equal(row.textContent, recentPage.title + ' · Shared');
    }
    const homeCard = (heading) =>
        [...root.querySelectorAll('#wm-content .components-card')].find(
            (card) => card.querySelector('.components-card__header strong')?.textContent === heading
        );
    const homeRecentEmpty = homeCard('Recently visited').querySelector(`.wm-home-item[data-id="${emptyDraftPage.id}"]`);
    assert.equal(homeRecentEmpty.title, emptyDraftPage.title);
    assert.equal(homeRecentEmpty.querySelector('.wm-item-title').textContent, emptyDraftPage.title);
    assert.equal(homeRecentEmpty.textContent, emptyDraftPage.title + ' · Empty draft · Not shared');
    const homePagesEmpty = homeCard('Pages').querySelector(`.wm-home-item[data-id="${emptyDraftPage.id}"]`);
    assert.equal(homePagesEmpty.title, emptyDraftPage.title);
    assert.equal(homePagesEmpty.querySelector('.wm-item-title').textContent, emptyDraftPage.title);
    assert.equal(homePagesEmpty.textContent, emptyDraftPage.title + ' · Empty draft');
    assert.equal(
        q(`#wm-sidebar [data-wm-action="read-${emptyDraftPage.id}"]`).textContent,
        emptyDraftPage.title + ' · Not shared',
        'Narrow sidebar Recent keeps the title legible without repeating Empty draft'
    );
    assert.equal(
        q(`#wm-tree [data-wm-action="tree-open"][data-id="${emptyDraftPage.id}"]`).textContent,
        emptyDraftPage.title,
        'Sidebar Personal tree stays title-only'
    );
    const homeTitle = (id) => q(`#wm-content .components-menu-item__button[data-id="${id}"]`).textContent;
    assert.equal(homeTitle(2), 'Plans', 'Draft badges stay out of Home titles');
    assert.equal(homeTitle(17), 'Projects', 'Record counts stay out of Home titles');
    const row = q('#wm-tree [data-wm-action="tree-open"][data-id="9"]');
    assert(row, 'Missing nested page');
    row.click();
    await settle();
    assert.equal(location.hash, '#/read/9');
    assert.match(q('#wm-content').textContent, /Working document/);
    assert.equal(q('.wm-doc-body script'), null);
    assert.equal(q('.wm-doc-body [data-wm-action]'), null);
    assert(q('.wm-doc-body input[type="checkbox"]'));
    assert.match(q('#wm-breadcrumbs').textContent, /Plans/);
    const readerPara = q('.wm-doc-body #a');
    const readerRange = document.createRange();
    readerRange.setStart(readerPara.firstChild, 8);
    readerRange.setEnd(readerPara.firstChild, 16);
    w.getSelection().removeAllRanges();
    w.getSelection().addRange(readerRange);
    assert.equal(w.getSelection().toString(), 'document');
    q('#wm-content').scrollTop = 180;
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'f', ctrlKey: true, bubbles: true, cancelable: true }));
    await settle();
    const findInput = q('.wm-find input');
    assert(findInput, 'Ctrl+F must open reader Find');
    Object.getOwnPropertyDescriptor(w.HTMLInputElement.prototype, 'value').set.call(findInput, 'document');
    findInput.dispatchEvent(new w.Event('input', { bubbles: true }));
    await settle();
    assert.equal(q('.wm-doc-body mark')?.textContent, 'document');
    q('#wm-content').scrollTop = 420;
    Object.getOwnPropertyDescriptor(w.HTMLInputElement.prototype, 'value').set.call(findInput, 'missing');
    findInput.dispatchEvent(new w.Event('input', { bubbles: true }));
    await settle();
    assert.equal(q('.wm-doc-body mark'), null);
    assert.equal(q('.wm-find [role="status"]').textContent, '0 / 0');
    findInput.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true, cancelable: true })
    );
    await settle();
    assert.equal(q('.wm-find'), null);
    assert.equal(readerPara.textContent, 'Working document.');
    assert.equal(w.getSelection().toString(), 'document', 'Escape must restore the reader selection after highlights');
    assert.equal(q('#wm-content').scrollTop, 180, 'Escape must restore the reader scroll position');
    const appearanceControl = () => q('#wm-admin #wp-mem-appearance-control');
    const pendingAppearance = Promise.withResolvers();
    accountHandler = () => pendingAppearance.promise;
    appearanceControl().focus();
    appearanceControl().click();
    await settle();
    const appearanceMenu = document.querySelector('[role="menu"][aria-label="Appearance"]');
    assert(appearanceMenu, 'Appearance menu must open. #452 Appearance picker updates data-wp-mem-appearance, posts only {appearance}, stays focusable while busy, preserves selection across sidebar unmount and active route, and rolls back cleanly on save failure.');
    const appearanceChoices = [...appearanceMenu.querySelectorAll('[role="menuitemradio"]')];
    assert.deepEqual(
        appearanceChoices.map((item) => item.textContent.trim()),
        ['Light', 'Dark', 'System']
    );
    assert.equal(appearanceChoices[2].getAttribute('aria-checked'), 'true');
    appearanceChoices[1].click();
    await settle();
    assert.equal(location.hash, '#/read/9', 'Changing appearance must preserve the active route');
    assert.deepEqual(accountPayloads, [{ appearance: 'dark' }]);
    assert.deepEqual(Object.keys(accountPayloads[0]), ['appearance']);
    assert.equal(document.documentElement.dataset.wpMemAppearance, 'dark');
    assert.equal(document.documentElement.dataset.wpMemScheme, undefined);
    assert.equal(appearanceControl().getAttribute('aria-disabled'), 'true');
    assert.equal(appearanceControl().disabled, false);
    assert.equal(document.activeElement, appearanceControl());
    appearanceControl().click();
    await settle();
    assert.equal(document.querySelector('[role="menu"][aria-label="Appearance"]'), null, 'Busy control must not reopen');
    assert.equal(accountPayloads.length, 1);
    pendingAppearance.resolve({ appearance: 'dark' });
    await settle();
    assert.equal(appearanceControl().hasAttribute('aria-disabled'), false);
    assert.equal(appearanceControl().getAttribute('aria-label'), 'Appearance: Dark');
    assert.equal(document.activeElement, appearanceControl());
    accountHandler = () => Promise.reject(new Error('Could not save appearance.'));
    appearanceControl().click();
    await settle();
    document.querySelector('[role="menu"][aria-label="Appearance"] [data-wm-appearance-option="light"]').click();
    await settle();
    assert.deepEqual(accountPayloads[1], { appearance: 'light' }, 'Save failure rolls back both React state and data-wp-mem-appearance and surfaces an error notice.');
    assert.equal(document.documentElement.dataset.wpMemAppearance, 'dark');
    assert.equal(document.documentElement.dataset.wpMemScheme, undefined);
    assert.equal(appearanceControl().getAttribute('aria-label'), 'Appearance: Dark');
    assert.equal(appearanceControl().hasAttribute('aria-disabled'), false);
    assert.match(q('.wm-notifications').textContent, /Could not save appearance/);
    accountHandler = null;
    q('#wm-toggle').focus();
    q('#wm-toggle').click();
    await settle();
    assert(root.classList.contains('wm-collapsed'));
    q('#wm-toggle').focus();
    q('#wm-toggle').click();
    await settle();
    assert.equal(appearanceControl().getAttribute('aria-label'), 'Appearance: Dark', 'Collapsing the sidebar preserves appearance');
    mq.matches = true;
    mq.dispatchEvent(new Event('change'));
    await settle();
    const options = q('#wm-page-options');
    options.focus();
    options.click();
    await settle();
    assert.equal(options.getAttribute('aria-expanded'), 'true');
    assert(document.querySelector('#wm-page-actions .components-button'));
    document.querySelector('#wm-page-actions button').focus();
    document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true })
    );
    await settle();
    assert.equal(options.getAttribute('aria-expanded'), 'false');
    assert.equal(document.activeElement, options);
    q('#wm-toggle').focus();
    q('#wm-toggle').click();
    await settle();
    assert(root.classList.contains('wm-drawer-open'));
    assert.equal(
        document.querySelector('#wm-admin #wp-mem-appearance-control')?.getAttribute('aria-label'),
        'Appearance: Dark',
        'Compact drawer preserves appearance'
    );
    document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true })
    );
    await settle();
    assert(!root.classList.contains('wm-drawer-open'));
    assert.equal(document.activeElement, q('#wm-toggle'));
    mq.matches = false;
    mq.dispatchEvent(new Event('change'));
    await settle();
    const firstSearch = Promise.withResolvers();
    let firstSearchSignal = null;
    searchHandler = ({ signal }) => {
        firstSearchSignal = signal;
        return firstSearch.promise;
    };
    q('[data-wm-action="search"]').click();
    await settle();
    const initialSearchDialog = document.querySelector('.components-modal__frame');
    assert(initialSearchDialog.querySelector('.components-search-control input'), '#455 Workspace search shows immediate accessible loading feedback on open and reopen, aborts/ignores stale responses on close, and recovers cleanly from failures via Retry.');
    assert.equal(initialSearchDialog.querySelector('[role="status"]')?.textContent, 'Loading accessible results…');
    assert(initialSearchDialog.querySelector('.components-spinner'));
    assert(initialSearchDialog.querySelector('[aria-busy="true"]'));
    assert.doesNotMatch(initialSearchDialog.textContent, /No matching results/);

    initialSearchDialog.querySelector('input').focus();
    document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true })
    );
    await settle();
    assert.equal(document.querySelector('.components-modal__frame'), null);
    assert.equal(firstSearchSignal?.aborted, true, 'Closing search must abort in-flight request');
    firstSearch.resolve({ results: [{ id: 'page:99', type: 'page', title: 'Stale after close' }], authors: [] });
    await settle();

    const reopenFail = Promise.withResolvers();
    searchHandler = () => reopenFail.promise;
    q('[data-wm-action="search"]').click();
    await settle();
    const reopenedDialog = document.querySelector('.components-modal__frame');
    assert.equal(reopenedDialog.querySelector('[role="status"]')?.textContent, 'Loading accessible results…');
    assert(reopenedDialog.querySelector('[aria-busy="true"]'));
    reopenFail.reject(new Error('Search temporarily unavailable.'));
    await settle();
    assert.equal(reopenedDialog.querySelector('.components-spinner'), null);
    assert(reopenedDialog.querySelector('[aria-busy="false"]'));
    assert.match(reopenedDialog.querySelector('.components-notice.is-error')?.textContent || '', /Search temporarily unavailable/);
    assert.doesNotMatch(reopenedDialog.textContent, /No matching results/);

    const retrySearch = Promise.withResolvers();
    searchHandler = () => retrySearch.promise;
    const retryButton = [...reopenedDialog.querySelectorAll('.components-notice.is-error button')].find(
        (btn) => btn.textContent.trim() === 'Retry'
    );
    assert(retryButton, 'Search failure notice must expose Retry');
    retryButton.click();
    await settle();
    assert.equal(reopenedDialog.querySelector('.components-notice.is-error'), null);
    assert.equal(reopenedDialog.querySelector('[role="status"]')?.textContent, 'Loading accessible results…');
    assert(reopenedDialog.querySelector('[aria-busy="true"]'));
    assert.equal(document.activeElement, reopenedDialog.querySelector('.components-search-control input'));

    retrySearch.resolve(searchPayload);
    await settle();
    assert.equal(reopenedDialog.querySelector('[role="status"]')?.textContent, 'Showing 4 of 4 results');
    assert.equal(reopenedDialog.querySelector('.components-spinner'), null);
    assert(reopenedDialog.querySelector('[aria-busy="false"]'));
    assert.match(reopenedDialog.textContent, /Confirm rollback plan in Discuss/);

    const searchRows = [...document.querySelectorAll('.components-modal__frame .wm-search-item')];
    assert.equal(searchRows.length, 4);
    assert.equal(searchRows[0].title, recentPage.title);
    assert.equal(searchRows[0].querySelector('.wm-item-title').textContent, recentPage.title);
    assert.equal(
        searchRows[0].querySelector('.components-menu-item__info-wrapper > .components-menu-item__item').textContent,
        recentPage.title + ' · Shared'
    );
    assert.equal(searchRows[0].querySelector('.components-menu-item__info').textContent, 'Verify handoff access with support.');
    assert.equal(
        searchRows[1].querySelector('.components-menu-item__info-wrapper > .components-menu-item__item').textContent,
        'Plans · Not shared'
    );
    assert.equal(searchRows[1].querySelector('.components-menu-item__info').textContent, 'Empty draft');
    assert.equal(
        searchRows[2].querySelector('.components-menu-item__info-wrapper > .components-menu-item__item').textContent,
        'Team guide · Internal'
    );
    assert.equal(
        searchRows[3].querySelector('.components-menu-item__info-wrapper > .components-menu-item__item').textContent,
        'Review'
    );

    searchHandler = null;
    reopenedDialog.querySelector('input').focus();
    document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true })
    );
    await settle();
    assert.equal(document.querySelector('.components-modal__frame'), null);
    await settle();
    assert(requests.some((path) => path.endsWith('/inbox?summary=1')), 'Sidebar requests the unread count only');
    assert(!requests.some((path) => path.endsWith('/inbox')), 'Follow-ups wait until Inbox opens');
    await app.go('inbox');
    await settle();
    assert.equal(app.route.view, 'inbox');
    assert.equal(requests.filter((path) => path.endsWith('/inbox')).length, 1, 'Opening Inbox fetches follow-ups once');
    await app.go('read', 9, { scope: 'comment', threadId: '44' });
    for (let i = 0; i < 6 && !document.querySelector('[data-wm-discussion-item="comment:44"]'); i += 1) {
        await settle();
    }
    assert.equal(location.hash, '#/read/9');
    const focusedReply = document.querySelector('[data-wm-discussion-item="comment:44"]');
    assert(focusedReply, 'Discuss must open and render the targeted reply');
    assert.equal(focusedReply.getAttribute('aria-current'), 'true');
    assert.equal(document.activeElement, focusedReply);
    document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true })
    );
    await settle();
    assert.equal(document.querySelector('.components-modal__frame'), null);
    await app.go('edit', 9);
    await settle();
    assert.match(q('#wm-content iframe')?.src || '', /wp_mem_embed=1/);
    const frame = q('#wm-content iframe');
    const editorMessage = (dirty, origin) =>
        w.dispatchEvent(
            new w.MessageEvent('message', {
                origin,
                source: frame.contentWindow,
                data: { type: 'wp-mem:editor', event: 'state', postId: 9, isDirty: dirty },
            })
        );
    editorMessage(true, location.origin);
    await settle();
    editorMessage(false, 'https://other.invalid');
    await settle();
    const leaving = app.go('home');
    await settle();
    const modal = document.querySelector('.components-modal__frame');
    assert.match(modal.textContent, /Discard unsaved changes/);
    modal.querySelector('.components-button.is-tertiary').click();
    assert.equal(await leaving, false, 'Cancel must preserve the open editor');
    assert.equal(q('#wm-content iframe'), frame);
    editorMessage(false, location.origin);
    await settle();
    assert(await app.go('home'));
    await settle();
    assert(!q('#wm-content iframe'));
    q('[data-wm-action="new-database"]').click();
    await settle();
    const database = document.querySelector('.components-modal__frame');
    assert(database.querySelector('.components-text-control__input'));
    assert(database.querySelector('.components-select-control__input'));
    assert(database.querySelector('button.is-primary').disabled);
    database.querySelector('button.is-tertiary').click();
    await settle();

    const directoryRead = Promise.withResolvers();
    directoryHandler = () => directoryRead.promise;
    await app.go('databases');
    await settle();
    assert.doesNotMatch(q('#wm-content').textContent, /Projects/, '#688 Hide the old count while refreshing');
    directoryRead.reject(new Error('Directory unavailable'));
    await settle();
    assert.match(q('#wm-content').textContent, /Directory unavailable/);
    assert.doesNotMatch(q('#wm-content').textContent, /Projects/, '#688 A failed request must not restore stale rows');
    assert.match(q('#wm-sidebar').textContent, /Projects/, '#688 A failed refresh keeps database navigation');
    await app.go('home');
    await settle();
    assert.equal(homeTitle(17), 'Projects', '#688 Home keeps the last successful destination');
    searchHandler = () => ({ results: [], authors: [] });
    q('[data-wm-action="search"]').click();
    await settle();
    assert.match(
        document.querySelector('.components-modal__frame').textContent,
        /Try broader terms/,
        '#688 Search still sees a reachable database instead of reporting an empty workspace'
    );
    searchHandler = null;
    await app.go('databases');
    await settle();

    const retryRead = Promise.withResolvers();
    directoryHandler = () => retryRead.promise;
    q('#wm-content .components-notice button').click();
    await settle();
    assert.match(q('#wm-sidebar').textContent, /Projects/, '#688 Retry keeps database navigation');
    assert.doesNotMatch(q('#wm-content').textContent, /Projects|Directory unavailable/);
    retryRead.resolve({ databases: [], canCreate: false });
    await settle();
    assert.doesNotMatch(q('#wm-sidebar').textContent, /Projects/, '#688 An empty list replaces old destinations');

    directoryHandler = null;
    await app.go('home');
    await app.go('databases');
    await settle();
    assert.match(q('#wm-sidebar').textContent, /Projects/);
    directoryHandler = () => Promise.reject({ message: 'Access denied', data: { status: 403 } });
    await app.go('home');
    await app.go('databases');
    await settle();
    assert.match(q('#wm-content').textContent, /Access denied/);
    assert.doesNotMatch(q('#wm-sidebar').textContent, /Projects/, '#688 Denied access clears navigation');
    directoryHandler = () => Promise.reject(new Error('Offline'));
    q('#wm-content .components-notice button').click();
    await settle();
    assert.match(q('#wm-content').textContent, /Offline/);
    assert.doesNotMatch(q('#wm-sidebar').textContent, /Projects/, '#688 Retry cannot revive revoked links');
    directoryHandler = null;
    q('#wm-content .components-notice button').click();
    await settle();
    assert.match(q('#wm-content').textContent, /Projects3/, '#688 Retry displays the current directory count');

    await app.go('database', 17);
    const optionsMenu = '#wm-content button[aria-label="Database options"]';
    await new Promise((resolve, reject) => {
        if (q(optionsMenu)) return resolve();
        const timeout = setTimeout(() => {
            observer.disconnect();
            reject(new Error('Database options did not load'));
        }, 3000);
        const observer = new w.MutationObserver(() => {
            if (!q(optionsMenu)) return;
            clearTimeout(timeout);
            observer.disconnect();
            resolve();
        });
        observer.observe(root, { childList: true, subtree: true });
    });
    await settle();
    const databaseActions = q('#wm-page-actions');
    assert.match(databaseActions.textContent, /Share/, 'Database managers can share');
    assert.doesNotMatch(databaseActions.textContent, /Discuss/, 'Databases have no discussion thread');
    q(optionsMenu).click();
    await settle();
    const action = (label) => [...document.querySelectorAll('button')].find((b) => b.textContent === label);
    action('Templates').click();
    await settle();
    const name = document.querySelector('.components-modal__frame input[type="text"]');
    Object.getOwnPropertyDescriptor(w.HTMLInputElement.prototype, 'value').set.call(name, 'Review ticket');
    name.dispatchEvent(new w.Event('input', { bubbles: true }));
    await settle();
    action('Save template').click();
    await settle();
    assert(templateSaved);
    action('New record').click();
    await settle();
    assert.equal(
        document.querySelector('.components-modal__frame option[value="review"]')?.textContent,
        'Review ticket',
        'New record must show a just-saved template without waiting for another read'
    );
    document.querySelector('.components-modal__frame button.is-tertiary').click();
    await settle();

    nativeCollabActive = true;
    await app.go('read', 9);
    await settle();
    const editTogether = Array.from(q('#wm-page-actions').querySelectorAll('button')).find(
        (btn) => btn.textContent.trim() === 'Edit together'
    );
    assert(editTogether, 'Expected Edit together button on readable editable page');
    editTogether.click();
    await settle();
    assert.equal(location.hash, '#/edit/9', 'Active native collaboration should open the native block editor');
    assert(q('iframe.wm-editor'), 'Native block editor iframe should mount for active native collaboration');
    assert.equal(document.querySelector('.components-modal__frame'), null, 'Fallback live modal must not open when native collaboration is active');
    nativeCollabActive = false;
    await app.go('home');
    await settle();

    const settings = document.createElement('form');
    settings.innerHTML =
        '<div id="wp-mem-dashboard-setting"><input type="hidden" name="wp_mem_default_admin_mode" value="native">' +
        '<label><input name="wp_mem_default_admin_mode" type="checkbox" value="workspace" checked>Open wp-mem</label>' +
        '<p class="description">Choose a dashboard</p></div>';
    document.body.append(settings);
    const mode = () => new w.FormData(settings).getAll('wp_mem_default_admin_mode').at(-1);
    assert.equal(mode(), 'workspace', 'The checkbox remains a native POST when JavaScript is unavailable. The enhanced switch must submit exactly the same two option values.');
    new Function(readFileSync(new URL('../../assets/admin/settings.js', import.meta.url), 'utf8'))();
    await settle();
    assert.equal(mode(), 'workspace');
    const toggle = settings.querySelector('.components-toggle-control input[type=checkbox]');
    toggle.click();
    await settle();
    assert.equal(mode(), 'native');
    toggle.click();
    await settle();
    assert.equal(mode(), 'workspace');

    const account = { initial: { displayName: 'Test Person', openingPreference: 'default' } };
    const pending = Promise.withResolvers();
    let saves = 0;
    const apiFetch = async ({ method }) => {
        if (method !== 'POST') return account.initial;
        saves++;
        return pending.promise;
    };
    new Function('window', readFileSync(new URL('../../assets/features/347.js', import.meta.url), 'utf8'))({
        wp: { ...w.wp, apiFetch }, wpMemAccountConfig: account,
    });
    const accountRoot = w.wp.element.createRoot(document.createElement('div'));
    accountRoot.render(w.React.createElement(account.Dialog, { onClose() {}, onNameChange() {} }));
    await settle();
    const save = document.querySelector('[role="dialog"] form button[type="submit"]');
    save.focus();
    save.click();
    await settle();
    assert.equal(save.getAttribute('aria-disabled'), 'true');
    assert.equal(save.disabled, false);
    save.click();
    assert.equal(saves, 1);
    pending.resolve(account.initial);
    await settle();
    assert.equal(save.hasAttribute('aria-disabled'), false);
    assert.equal(document.activeElement, save);
    accountRoot.unmount();

    // Use real React effects with a small stand-in for the editor data store.
    // Gutenberg's Public radio changes the temporary Private status to Draft.
    const key = '_wp_mem_explicit_public';
    const draft = { status: 'auto-draft', meta: { [key]: false } };
    const edits = { ...draft };
    let checking = false;
    let checksEnabled = true;
    const editor = {
        getCurrentPostId: () => 99,
        getCurrentPostAttribute: (name) => draft[name],
        getEditedPostAttribute: (name) => edits[name],
        isPublishSidebarOpened: () => checking,
        isPublishSidebarEnabled: () => checksEnabled,
        isSavingPost: () => false,
        editPost: (changes) => Object.assign(edits, changes),
    };
    const panel = document.createElement('div');
    const renderer = w.wp.element.createRoot(panel);
    let Visibility;
    const wp = {
        ...w.wp,
        editor: { PluginPostStatusInfo: 'div' },
        plugins: { registerPlugin: (_, plugin) => (Visibility = plugin.render) },
        data: { useSelect: (select) => select(() => editor), useDispatch: () => editor },
    };
    new Function('window', readFileSync(new URL('../../assets/admin/visibility.js', import.meta.url), 'utf8'))({
        wp,
    });
    const renderCheck = async (open) => {
        checking = open;
        renderer.render(w.React.createElement(Visibility));
        await settle();
    };
    await renderCheck(false);
    assert.deepEqual(edits, draft);
    await renderCheck(true);
    assert.equal(edits.status, 'private');
    await renderCheck(false);
    assert.deepEqual(edits, draft, 'Cancelling must restore Save draft');
    await renderCheck(true);
    editor.editPost({ status: 'draft' });
    await renderCheck(true);
    assert.equal(edits.meta[key], true, 'An explicit Public choice must reach the server');
    await renderCheck(false);
    assert.deepEqual(edits, draft, 'Cancelling a Public choice must restore private defaults');
    checksEnabled = false;
    await renderCheck(false);
    const optIn = panel.querySelector('select');
    assert.equal(optIn.value, 'private');
    optIn.value = 'internal';
    optIn.dispatchEvent(new w.Event('change', { bubbles: true }));
    await renderCheck(false);
    assert.equal(edits.meta._wp_mem_audience, 'internal');
    assert.equal(edits.meta[key], false);
    assert.equal(edits.status, 'auto-draft', 'Choosing a future audience cannot publish a draft');
    await renderCheck(true);
    await renderCheck(false);
    assert.equal(edits.meta._wp_mem_audience, 'internal', 'Cancelling preserves a previously chosen audience');
    optIn.value = 'public';
    optIn.dispatchEvent(new w.Event('change', { bubbles: true }));
    await renderCheck(false);
    assert.equal(edits.meta[key], true, 'Editors who skip publish checks can still opt in');
    renderer.unmount();

    // Regression #549: checklist editor parses and sanitizes HTML only in inert documents
    // while preserving all supported inline formatting across render and transforms.
    {
        const feat5Dom = new JSDOM('<!doctype html><html><body></body></html>', {
            url: 'http://127.0.0.1/',
        });
        const activeWrites = [];
        const origCreate = feat5Dom.window.document.createElement.bind(feat5Dom.window.document);
        const innerHtmlDesc = Object.getOwnPropertyDescriptor(
            feat5Dom.window.Element.prototype,
            'innerHTML'
        );
        feat5Dom.window.document.createElement = function (tag) {
            const el = origCreate(tag);
            Object.defineProperty(el, 'innerHTML', {
                get() {
                    return innerHtmlDesc.get.call(this);
                },
                set(v) {
                    activeWrites.push({ tag, v });
                    return innerHtmlDesc.set.call(this, v);
                },
            });
            return el;
        };

        const helpersBundle = readFileSync(new URL('../../assets/admin/helpers.js', import.meta.url), 'utf8');
        const feat5Script = readFileSync(new URL('../../assets/features/5.js', import.meta.url), 'utf8');

        const runChecklistScenario = (includeWpDom, includeHelpers = true) => {
            const blocks = {};
            const richTexts = [];
            const checkboxes = [];
            if (includeHelpers) {
                feat5Dom.window.wpMemHelpers = new Function(
                    `${helpersBundle}\nreturn wpMemHelpers;`
                )();
            } else {
                delete feat5Dom.window.wpMemHelpers;
            }
            feat5Dom.window.wp = {
                dom: includeWpDom
                    ? {
                          safeHTML(html) {
                              const inert = feat5Dom.window.document.implementation.createHTMLDocument('');
                              inert.body.innerHTML = html;
                              for (const el of Array.from(inert.body.getElementsByTagName('*'))) {
                                  if (el.tagName === 'SCRIPT') el.remove();
                                  else {
                                      for (const a of Array.from(el.attributes)) {
                                          if (a.name.startsWith('on')) el.removeAttribute(a.name);
                                      }
                                  }
                              }
                              return inert.body.innerHTML;
                          },
                      }
                    : undefined,
                blocks: {
                    registerBlockType(name, cfg) {
                        blocks[name] = cfg;
                    },
                    createBlock(name, attrs, inner) {
                        return { name, attributes: attrs, innerBlocks: inner || [] };
                    },
                },
                element: {
                    createElement(type, props, ...children) {
                        if (type === 'RichText') richTexts.push(props);
                        if (type === 'CheckboxControl') checkboxes.push(props);
                        return { type, props, children };
                    },
                    Fragment: 'Fragment',
                    useEffect() {},
                    useLayoutEffect() {},
                    useRef(v) {
                        return { current: v };
                    },
                },
                blockEditor: {
                    useBlockProps(p) {
                        return p;
                    },
                    useInnerBlocksProps(p) {
                        return p;
                    },
                    InnerBlocks: { Content: 'InnerBlocksContent' },
                    RichText: 'RichText',
                    InspectorControls: 'InspectorControls',
                    BlockControls: 'BlockControls',
                },
                components: {
                    PanelBody: 'PanelBody',
                    SelectControl: 'SelectControl',
                    Button: 'Button',
                    Fill: 'Fill',
                    ToolbarGroup: 'ToolbarGroup',
                    ToolbarDropdownMenu: 'ToolbarDropdownMenu',
                    CheckboxControl: 'CheckboxControl',
                },
                i18n: {
                    __(s) {
                        return s;
                    },
                    sprintf(fmt, ...args) {
                        return fmt.replace(/%[sd]/g, () => args.shift());
                    },
                },
            };

            new Function('window', 'document', feat5Script)(feat5Dom.window, feat5Dom.window.document);

            const checklist = blocks['wp-mem/checklist'];
            const callout = blocks['wp-mem/callout'];
            checklist.edit({
                attributes: {
                    items: [
                        {
                            id: 't1',
                            text:
                                '<img src=x onerror="window.__m=1">Ship <strong>bold</strong>, <em>italic</em>, ' +
                                '<code>wp eval</code>, <s>old</s>, ' +
                                '<mark style="background-color:#ffe082;position:fixed" class="has-inline-color">hi</mark>, ' +
                                '<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color has-vivid-red-color">ink</mark>, ' +
                                '<a href="https://docs.example.com/spec" target="_blank" data-type="URL" data-id="https://docs.example.com/spec" onclick="window.__m=2">Spec</a>, ' +
                                '<a href="mailto:team@example.com">Mail</a>, ' +
                                '<a href="tel:+15551212">Call</a>, ' +
                                '<a href="docs/setup">Setup</a>, ' +
                                '<a href="notes.html">Notes</a>, ' +
                                '<a href="/docs/guide">RootRel</a>, ' +
                                '<a href="./sub">DotRel</a>, ' +
                                '<a href="../up">UpRel</a>, ' +
                                '<a href="#sec">Hash</a>, ' +
                                '<a href="?page_id=5">Query</a>, ' +
                                '<a href="https://">Hostless</a>, ' +
                                '<a href="https:///evil.example">TripleSlash</a>, ' +
                                '<a href="http:evil.example">NoSlashes</a>, ' +
                                '<a href="https://\\evil.example">BackslashHost</a>, ' +
                                '<a href="https://[invalid">BadIpv6</a>, ' +
                                '<a href="//evil.example/x">ProtoRel</a>, ' +
                                '<a href="/\\evil.example/x">FwdBack</a>, ' +
                                '<a href="\\/evil.example/x">BackFwd</a>, ' +
                                '<a href="\\\\evil.example/x">SlashRel</a>, ' +
                                '<a href="/&#47;evil.example">EntSlash</a>, ' +
                                '<a href="/&#92;evil.example">EntBack</a>, ' +
                                '<a href="docs\\setup">BackPath</a>, ' +
                                '<a href="javascript://example.com/%0aalert(1)">JsComment</a>, ' +
                                '<a href="javascript\u00a0:alert(1)">NbspJs</a>, ' +
                                '<a href="data:text/html,hi">DataLink</a>, ' +
                                '<a href="file:///etc/passwd">FileLink</a>, ' +
                                '<a href="java&#x09;script:alert(1)">BadLink</a> &lt;img&gt;',
                            checked: false,
                        },
                        {
                            id: 't2',
                            text: '<svg onload="window.__m=3"><script>window.__m=4</script></svg><iframe srcdoc="<script>1</script>"></iframe><style>body{display:none}</style>',
                            checked: true,
                        },
                    ],
                },
                setAttributes() {},
                isSelected: false,
                clientId: 'c1',
            });

            if (!includeHelpers) {
                // Fail-closed: without window.wpMemHelpers, no link href or inline color style is admitted.
                assert.equal(richTexts[0].value.includes('<a '), false);
                assert.equal(richTexts[0].value.includes('style='), false);
                assert.equal(richTexts[1].value, '');
                return;
            }

            assert.equal(
                richTexts[0].value,
                'Ship <strong>bold</strong>, <em>italic</em>, <code>wp eval</code>, <s>old</s>, ' +
                    '<mark style="background-color:#ffe082" class="has-inline-color">hi</mark>, ' +
                    '<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color has-vivid-red-color">ink</mark>, ' +
                    '<a href="https://docs.example.com/spec" target="_blank" data-type="URL" data-id="https://docs.example.com/spec" rel="noopener noreferrer">Spec</a>, ' +
                    '<a href="mailto:team@example.com">Mail</a>, ' +
                    '<a href="tel:+15551212">Call</a>, ' +
                    '<a href="docs/setup">Setup</a>, ' +
                    '<a href="notes.html">Notes</a>, ' +
                    '<a href="/docs/guide">RootRel</a>, ' +
                    '<a href="./sub">DotRel</a>, ' +
                    '<a href="../up">UpRel</a>, ' +
                    '<a href="#sec">Hash</a>, ' +
                    '<a href="?page_id=5">Query</a>, ' +
                    'Hostless, TripleSlash, NoSlashes, BackslashHost, BadIpv6, ' +
                    'ProtoRel, FwdBack, BackFwd, SlashRel, EntSlash, EntBack, BackPath, ' +
                    'JsComment, NbspJs, DataLink, FileLink, BadLink &lt;img&gt;'
            );
            assert.equal(richTexts[1].value, '');
            assert.equal(
                checkboxes[0]['aria-label'],
                'Toggle completion for Ship bold, italic, wp eval, old, hi, ink, Spec, Mail, Call, Setup, Notes, RootRel, DotRel, UpRel, Hash, Query, Hostless, TripleSlash, NoSlashes, BackslashHost, BadIpv6, ProtoRel, FwdBack, BackFwd, SlashRel, EntSlash, EntBack, BackPath, JsComment, NbspJs, DataLink, FileLink, BadLink <img>'
            );
            assert.equal(checkboxes[1]['aria-label'], 'Toggle completion for Task 2');

            const fromList = checklist.transforms.from[0].transform(
                {
                    ordered: false,
                    values:
                        '<li><img src=x onerror="window.__m=5">Top <strong>task</strong>' +
                        '<ul><li><script>window.__m=6</script>Sub <a href="https://docs.example.com/sub">link</a> and <a href="https:///evil.example">bad</a></li></ul></li>',
                },
                []
            );
            assert.deepEqual(fromList.attributes.items, [
                { id: 't1', text: 'Top <strong>task</strong>', checked: false },
                { id: 't2', text: 'Sub <a href="https://docs.example.com/sub">link</a> and bad', checked: false, depth: 1 },
            ]);

            const fromQuote = callout.transforms.from[1].transform(
                {
                    value:
                        '<p><img src=x onerror="window.__m=7">First <em>para</em></p>' +
                        '<p><a href="https://\\evil.example">Second</a></p>',
                },
                []
            );
            assert.deepEqual(
                fromQuote.innerBlocks.map((b) => b.attributes.content),
                ['First <em>para</em>', 'Second']
            );
        };

        try {
            runChecklistScenario(true, true);
            runChecklistScenario(false, true);
            runChecklistScenario(true, false);
            assert.deepEqual(activeWrites, []);
        } finally {
            feat5Dom.window.close();
        }
    }

    assert.deepEqual(failed, []);
    assert.deepEqual(errors, []);
    console.log(
        'Workspace navigation passed with ' +
            config.modules.length +
            ' modules and ' +
            requests.length +
            ' simulated requests.'
    );
} finally {
    dom.window.close();
    console.error = realErr;
}
