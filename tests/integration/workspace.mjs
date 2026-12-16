import { JSDOM } from 'jsdom';
import { strict as assert } from 'node:assert';
import { boot } from '../../assets/admin/boot.mjs';
import { existsSync } from 'node:fs';
import { setImmediate } from 'node:timers/promises';
// Mount the same modules as the plugin. Only REST and platform APIs absent from jsdom are simulated.
const dom = new JSDOM(
    '<!doctype html><html><body class="wp-admin toplevel_page_wp-mem"><div id="wp-mem-root"></div><div id="wp-mem-switch"><form method="post"><button>WordPress admin</button></form></div></body></html>',
    { url: 'https://demo.invalid/wp-admin/admin.php?page=wp-mem', pretendToBeVisual: true },
);
const w = dom.window;
const mq = Object.assign(new w.EventTarget(), { matches: false, addListener() {}, removeListener() {} });
w.matchMedia = () => mq;
w.HTMLElement.prototype.scrollIntoView = function () {};
w.HTMLElement.prototype.scrollTo = function () {};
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
const pages = [
    { id: 2, title: 'Plans', status: 'draft', parentId: 0, section: 'personal', canEdit: true },
    { id: 9, title: 'Review', parentId: 2, section: 'personal', canEdit: true },
    { id: 12, title: 'Public', parentId: 0, section: 'shared', canEdit: false },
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
    restRoot: 'https://demo.invalid/wp-json/',
    adminUrl: 'https://demo.invalid/wp-admin/',
    workspaceUrl: w.location.href,
    nativeUrl: 'https://demo.invalid/wp-admin/index.php?wp_mem_native=1',
};
config.modules = [
    'frame',
    'tree',
    'document',
    'commands',
    'responsive',
    'databases',
    'sharing',
    'transfer',
].filter((area) => existsSync(new URL('../../src/admin/' + area + '.mjs', import.meta.url)));
const fetch = async ({ path, method = 'GET', data }) => {
    requests.push(path);
    const route = path.split('?')[0].replace(/^\/wp-mem\/v1/, '');
    if (route === '/tree')
        return { pages, expanded: [2], pins: [], pinItems: [], recents: [], lastPageId: 0 };
    if (route === '/tree/visit') return { recents: [{ id: 9, title: 'Review' }] };
    if (route === '/tree/expanded') return { expanded: [2] };
    if (route === '/tree/pin') return { pins: [9], pinItems: [pages[1]] };
    if (route === '/inbox') return { items: [], unread: 0 };
    if (route === '/search') return { results: [], authors: [] };
    if (route === '/document/9')
        return {
            ...pages[1],
            ancestors: [pages[0]],
            editUrl: 'https://demo.invalid/wp-admin/post.php?post=9&action=edit&wp_mem_embed=1',
            html: '<p id="a">Working document.</p><script>window.injected=true;</script><a data-wm-action="new" href="#">Safe</a><div data-post-id="9" data-wp-mem-checklist="true"><input type="checkbox" class="wp-mem-checklist__checkbox"></div>',
        };
    if (route === '/document/new')
        return {
            editUrl: 'https://demo.invalid/wp-admin/post-new.php?post_type=page&wp_mem_embed=1',
            canEdit: true,
        };
    if (route === '/databases')
        return { databases: [{ id: 17, title: 'Projects', recordCount: 3, schema: [], views: [] }], canCreate: true };
    if (route === '/records/9/context') return { isRecord: false };
    if (route === '/sharing/pages/9')
        return {
            page: { id: 9, title: 'Review', revision: 1 },
            access: { read: true, comment: true, edit: true, share: true },
            counts: {},
            links: [],
            invites: [],
            grants: [],
            presence: [],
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
    await setImmediate();
};
try {
    const app = await boot(root, config, fetch);
    await settle();
    assert(document.body.classList.contains('wp-mem-ready'));
    assert(q('#wm-admin #wp-mem-switch form button'));
    assert(q('#wm-content').textContent.includes('Test'));
    const homeTitle = (id) => q(`.wm-home-list-row[data-id="${id}"] .wm-home-list-title`).textContent;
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
    q('#wm-toggle').click();
    await settle();
    assert(root.classList.contains('wm-collapsed'));
    q('#wm-toggle').click();
    await settle();
    mq.matches = true;
    mq.dispatchEvent(new Event('change'));
    const options = q('#wm-page-options');
    options.click();
    assert.equal(options.getAttribute('aria-expanded'), 'true');
    assert(q('#wm-page-actions').classList.contains('wm-options-open'));
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.equal(options.getAttribute('aria-expanded'), 'false');
    assert.equal(document.activeElement, options);
    q('#wm-toggle').click();
    await settle();
    assert(root.classList.contains('wm-drawer-open'));
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    assert(!root.classList.contains('wm-drawer-open'));
    assert.equal(document.activeElement, q('#wm-toggle'));
    mq.matches = false;
    mq.dispatchEvent(new Event('change'));
    q('[data-wm-action="search"]').click();
    await settle();
    assert(q('#wm-panels input'));
    document.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    await app.go('inbox');
    await settle();
    assert.equal(app.route.view, 'inbox');
    await app.go('edit', 9);
    await settle();
    assert.match(q('#wm-content iframe')?.src || '', /wp_mem_embed=1/);
    await app.go('home');
    await settle();
    assert(!q('#wm-content iframe'));
    assert.deepEqual(failed, []);
    assert.deepEqual(errors, []);
    console.log(
        'Workspace navigation passed with ' +
            config.modules.length +
            ' modules and ' +
            requests.length +
            ' simulated requests.',
    );
} finally {
    dom.window.close();
    console.error = realErr;
}
