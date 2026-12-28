import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { casesFor } from './support/unit.mjs';
import { createWorkspace } from '../src/admin/boot.mjs';
import * as documentModule from '../src/admin/document.mjs';
import * as wikiModule from '../src/admin/wiki.mjs';
import * as wikiInventoryModule from '../src/admin/wiki-inventory.mjs';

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

// Minimal zero-dependency DOM harness for pure #34 selection/caret/focus/scroll unit tests.
function createFakeDom() {
    class FakeNode {
        constructor(nodeType) {
            this.nodeType = nodeType;
            this.parentNode = null;
            this.childNodes = [];
            this.ownerDocument = null;
        }
        get parentElement() {
            return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null;
        }
        get isConnected() {
            let cur = this;
            while (cur) {
                if (cur === doc.documentElement) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        get firstChild() {
            return this.childNodes[0] || null;
        }
        contains(other) {
            let cur = other;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        replaceWith(...nodes) {
            const parent = this.parentNode;
            if (!parent) return;
            const index = parent.childNodes.indexOf(this);
            if (index === -1) return;
            const expanded = [];
            for (const item of nodes) {
                if (typeof item === 'string') {
                    expanded.push(doc.createTextNode(item));
                } else if (item && item.nodeType === 11) {
                    expanded.push(...item.childNodes);
                    item.childNodes = [];
                } else if (item) {
                    expanded.push(item);
                }
            }
            this.parentNode = null;
            for (const item of expanded) {
                if (item.parentNode) {
                    const prevIdx = item.parentNode.childNodes.indexOf(item);
                    if (prevIdx !== -1) item.parentNode.childNodes.splice(prevIdx, 1);
                }
                item.parentNode = parent;
                item.ownerDocument = doc;
            }
            parent.childNodes.splice(index, 1, ...expanded);
        }
    }

    class FakeText extends FakeNode {
        constructor(data) {
            super(3);
            this.data = String(data);
        }
        get textContent() {
            return this.data;
        }
        set textContent(value) {
            this.data = String(value);
        }
    }

    class FakeElement extends FakeNode {
        constructor(tagName) {
            super(1);
            this.tagName = tagName.toUpperCase();
            this.className = '';
            this.scrollTop = 0;
            this.scrollLeft = 0;
            this.focusCalls = [];
        }
        get children() {
            return this.childNodes.filter((n) => n.nodeType === 1);
        }
        get previousElementSibling() {
            if (!this.parentNode) return null;
            const siblings = this.parentNode.childNodes;
            for (let i = siblings.indexOf(this) - 1; i >= 0; i -= 1) {
                if (siblings[i].nodeType === 1) return siblings[i];
            }
            return null;
        }
        get textContent() {
            return this.childNodes.map((c) => c.textContent).join('');
        }
        set textContent(value) {
            for (const c of this.childNodes) c.parentNode = null;
            this.childNodes = [];
            if (value !== '') this.append(doc.createTextNode(value));
        }
        append(...nodes) {
            for (const item of nodes) {
                const node = typeof item === 'string' ? doc.createTextNode(item) : item;
                if (node.nodeType === 11) {
                    const children = [...node.childNodes];
                    node.childNodes = [];
                    this.append(...children);
                    continue;
                }
                if (node.parentNode) {
                    const idx = node.parentNode.childNodes.indexOf(node);
                    if (idx !== -1) node.parentNode.childNodes.splice(idx, 1);
                }
                node.parentNode = this;
                node.ownerDocument = doc;
                this.childNodes.push(node);
            }
        }
        normalize() {
            const next = [];
            for (const child of this.childNodes) {
                if (child.nodeType === 3) {
                    if (child.data === '') {
                        child.parentNode = null;
                        continue;
                    }
                    const prev = next[next.length - 1];
                    if (prev && prev.nodeType === 3) {
                        prev.data += child.data;
                        child.parentNode = null;
                        continue;
                    }
                }
                next.push(child);
            }
            this.childNodes = next;
        }
        closest(selector) {
            const parts = selector.split(',').map((s) => s.trim());
            let cur = this;
            while (cur && cur.nodeType === 1) {
                for (const part of parts) {
                    if (part.startsWith('.')) {
                        if (cur.className.split(/\s+/).includes(part.slice(1))) return cur;
                    } else if (cur.tagName === part.toUpperCase()) {
                        return cur;
                    }
                }
                cur = cur.parentElement;
            }
            return null;
        }
        focus(options) {
            this.focusCalls.push(options);
            doc.activeElement = this;
        }
    }

    class FakeFragment extends FakeNode {
        constructor() {
            super(11);
        }
        append(...nodes) {
            for (const item of nodes) {
                const node = typeof item === 'string' ? doc.createTextNode(item) : item;
                node.parentNode = this;
                node.ownerDocument = doc;
                this.childNodes.push(node);
            }
        }
    }

    function textBetween(root, aNode, aOffset, bNode, bOffset) {
        const order = [];
        const walk = (n) => {
            if (n.nodeType === 3) order.push(n);
            for (const c of n.childNodes) walk(c);
        };
        walk(root);
        const pointOffset = (node, offset) => {
            if (node.nodeType === 3) {
                let total = 0;
                for (const t of order) {
                    if (t === node) return total + offset;
                    total += t.data.length;
                }
            }
            return 0;
        };
        const full = order.map((t) => t.data).join('');
        const start = pointOffset(aNode, aOffset);
        const end = pointOffset(bNode, bOffset);
        return full.slice(Math.min(start, end), Math.max(start, end));
    }

    const selection = {
        anchorNode: null,
        anchorOffset: 0,
        focusNode: null,
        focusOffset: 0,
        rangeCount: 0,
        get isCollapsed() {
            return this.rangeCount > 0 && this.anchorNode === this.focusNode && this.anchorOffset === this.focusOffset;
        },
        setBaseAndExtent(anchorNode, anchorOffset, focusNode, focusOffset) {
            this.anchorNode = anchorNode;
            this.anchorOffset = anchorOffset;
            this.focusNode = focusNode;
            this.focusOffset = focusOffset;
            this.rangeCount = 1;
        },
        removeAllRanges() {
            this.anchorNode = null;
            this.anchorOffset = 0;
            this.focusNode = null;
            this.focusOffset = 0;
            this.rangeCount = 0;
        },
        toString() {
            if (!this.rangeCount || !this.anchorNode || !this.focusNode) return '';
            return textBetween(doc.body, this.anchorNode, this.anchorOffset, this.focusNode, this.focusOffset);
        },
    };

    const win = {
        scrollX: 0,
        scrollY: 0,
        getSelection: () => selection,
        scrollTo(x, y) {
            this.scrollX = x;
            this.scrollY = y;
        },
    };

    const doc = {
        defaultView: win,
        documentElement: null,
        body: null,
        activeElement: null,
        createElement(tag) {
            const el = new FakeElement(tag);
            el.ownerDocument = doc;
            return el;
        },
        createTextNode(text) {
            const t = new FakeText(text);
            t.ownerDocument = doc;
            return t;
        },
        createDocumentFragment() {
            const f = new FakeFragment();
            f.ownerDocument = doc;
            return f;
        },
        createTreeWalker(root, _whatToShow, filter) {
            const nodes = [];
            const walk = (node) => {
                for (const child of [...node.childNodes]) {
                    if (child.nodeType === 3) {
                        const res = filter?.acceptNode ? filter.acceptNode(child) : 1;
                        if (res === 1) nodes.push(child);
                    } else if (child.nodeType === 1) {
                        walk(child);
                    }
                }
            };
            walk(root);
            let idx = -1;
            return {
                currentNode: null,
                nextNode() {
                    idx += 1;
                    if (idx >= nodes.length) return null;
                    this.currentNode = nodes[idx];
                    return this.currentNode;
                },
            };
        },
    };
    doc.documentElement = doc.createElement('html');
    doc.body = doc.createElement('body');
    doc.documentElement.append(doc.body);
    doc.activeElement = doc.body;
    return { doc, win, selection };
}

test('#34 captureFindContext and restoreFindContext restore a reader text selection and scroll position after overlapping highlights and normalization', async () => {
    const mod = await import('../src/admin/document.mjs');
    assert.equal(typeof mod.captureFindContext, 'function', 'Missing export captureFindContext()');
    assert.equal(typeof mod.restoreFindContext, 'function', 'Missing export restoreFindContext()');
    assert.equal(typeof mod.highlightMatches, 'function', 'Missing export highlightMatches()');
    assert.equal(typeof mod.clearHighlights, 'function', 'Missing export clearHighlights()');

    const { doc, win, selection } = createFakeDom();
    const scroller = doc.createElement('div');
    const article = doc.createElement('article');
    const body = doc.createElement('div');
    const p1 = doc.createElement('p');
    const p2 = doc.createElement('p');
    p1.append('Look here first.');
    p2.append('Second target.');
    body.append(p1, p2);
    article.append(body);
    scroller.append(article);
    doc.body.append(scroller);

    scroller.scrollTop = 320;
    win.scrollY = 40;
    selection.setBaseAndExtent(p1.firstChild, 5, p1.firstChild, 9);
    assert.equal(selection.toString(), 'here');

    const snapshot = mod.captureFindContext({ root: body, scope: article, doc, win, pageId: 10 });

    // Simulate Find focusing input (clearing reader selection), scrolling away, and highlighting both target and here.
    selection.removeAllRanges();
    scroller.scrollTop = 1400;
    win.scrollY = 0;

    const firstMarks = mod.highlightMatches(body, 'target');
    assert.equal(firstMarks.length, 1);
    mod.clearHighlights(firstMarks);

    const overlappingMarks = mod.highlightMatches(body, 'here');
    assert.equal(overlappingMarks.length, 1);
    assert.equal(p1.children.length, 1);
    mod.clearHighlights(overlappingMarks);

    assert.equal(p1.children.length, 0);
    assert.equal(p1.textContent, 'Look here first.');

    const restored = mod.restoreFindContext(snapshot, { root: body, scope: article, doc, win, pageId: 10 });
    assert.equal(restored, true);
    assert.equal(selection.toString(), 'here');
    assert.equal(selection.anchorNode, p1.firstChild);
    assert.equal(selection.anchorOffset, 5);
    assert.equal(selection.focusOffset, 9);
    assert.equal(scroller.scrollTop, 320);
    assert.equal(win.scrollY, 40);
});

test('#34 restoreFindContext preserves collapsed carets, backward selections, and formatted multi-node selections across highlights', async () => {
    const mod = await import('../src/admin/document.mjs');
    assert.equal(typeof mod.captureFindContext, 'function', 'Missing export captureFindContext()');
    assert.equal(typeof mod.restoreFindContext, 'function', 'Missing export restoreFindContext()');

    const { doc, win, selection } = createFakeDom();
    const article = doc.createElement('article');
    const body = doc.createElement('div');
    const p = doc.createElement('p');
    const strong = doc.createElement('strong');
    strong.append('right here');
    p.append('Look ', strong, ' now.');
    body.append(p);
    article.append(body);
    doc.body.append(article);

    // 1. Collapsed caret inside a text node later split by highlights.
    selection.setBaseAndExtent(p.firstChild, 2, p.firstChild, 2);
    const caretSnap = mod.captureFindContext({ root: body, scope: article, doc, win, pageId: 11 });
    selection.removeAllRanges();
    const marks1 = mod.highlightMatches(body, 'Look');
    mod.clearHighlights(marks1);
    assert.equal(mod.restoreFindContext(caretSnap, { root: body, scope: article, doc, win, pageId: 11 }), true);
    assert.equal(selection.isCollapsed, true);
    assert.equal(selection.anchorNode, p.firstChild);
    assert.equal(selection.anchorOffset, 2);

    // 2. Backward selection across inline formatting.
    const trailingText = p.childNodes[2];
    selection.setBaseAndExtent(trailingText, 4, p.firstChild, 3);
    const backwardSnap = mod.captureFindContext({ root: body, scope: article, doc, win, pageId: 11 });
    selection.removeAllRanges();
    const marks2 = mod.highlightMatches(body, 'here');
    mod.clearHighlights(marks2);
    assert.equal(mod.restoreFindContext(backwardSnap, { root: body, scope: article, doc, win, pageId: 11 }), true);
    assert.equal(selection.toString(), 'k right here now');
    assert.equal(selection.anchorNode, p.childNodes[2]);
    assert.equal(selection.anchorOffset, 4);
    assert.equal(selection.focusNode, p.firstChild);
    assert.equal(selection.focusOffset, 3);
});

test('#34 restoreFindContext restores focus, text input caret, and compact trigger fallback without scrolling', async () => {
    const mod = await import('../src/admin/document.mjs');
    assert.equal(typeof mod.captureFindContext, 'function', 'Missing export captureFindContext()');
    assert.equal(typeof mod.restoreFindContext, 'function', 'Missing export restoreFindContext()');

    const { doc, win } = createFakeDom();
    const article = doc.createElement('article');
    const body = doc.createElement('div');
    const link = doc.createElement('a');
    link.append('Jump section');
    const input = doc.createElement('input');
    input.selectionStart = 2;
    input.selectionEnd = 5;
    input.selectionDirection = 'forward';
    let restoredRange = null;
    input.setSelectionRange = (start, end, direction) => {
        restoredRange = { start, end, direction };
    };
    const trigger = doc.createElement('button');
    const compactMenu = doc.createElement('button');
    body.append(link, input);
    article.append(body);
    doc.body.append(article, trigger, compactMenu);

    // 1. Focus on an in-document link restores with preventScroll.
    link.focus();
    const linkSnap = mod.captureFindContext({ root: body, scope: article, doc, win, pageId: 12 });
    doc.activeElement = doc.body;
    assert.equal(mod.restoreFindContext(linkSnap, { root: body, scope: article, doc, win, pageId: 12 }), true);
    assert.equal(doc.activeElement, link);
    assert.deepEqual(link.focusCalls.at(-1), { preventScroll: true });

    // 2. Focus on a text input restores focus and selectionStart/selectionEnd.
    input.focus();
    const inputSnap = mod.captureFindContext({ root: body, scope: article, doc, win, pageId: 12 });
    doc.activeElement = doc.body;
    assert.equal(mod.restoreFindContext(inputSnap, { root: body, scope: article, doc, win, pageId: 12 }), true);
    assert.equal(doc.activeElement, input);
    assert.deepEqual(restoredRange, { start: 2, end: 5, direction: 'forward' });

    // 3. Disconnected trigger button falls back to compact menu button.
    doc.activeElement = doc.body;
    const triggerSnap = mod.captureFindContext({
        root: body,
        scope: article,
        doc,
        win,
        pageId: 12,
        trigger,
        fallbackFocus: compactMenu,
    });
    trigger.replaceWith(); // Disconnect trigger as compact dropdown closes.
    assert.equal(mod.restoreFindContext(triggerSnap, { root: body, scope: article, doc, win, pageId: 12 }), true);
    assert.equal(doc.activeElement, compactMenu);
});

test('#34 restoreFindContext never carries selection, focus, or scroll across pages or detached DOM', async () => {
    const mod = await import('../src/admin/document.mjs');
    assert.equal(typeof mod.captureFindContext, 'function', 'Missing export captureFindContext()');
    assert.equal(typeof mod.restoreFindContext, 'function', 'Missing export restoreFindContext()');

    const { doc, win, selection } = createFakeDom();
    const scroller = doc.createElement('div');
    const articleA = doc.createElement('article');
    const bodyA = doc.createElement('div');
    const pA = doc.createElement('p');
    pA.append('Look here first.');
    bodyA.append(pA);
    articleA.append(bodyA);
    scroller.append(articleA);
    doc.body.append(scroller);

    scroller.scrollTop = 500;
    selection.setBaseAndExtent(pA.firstChild, 5, pA.firstChild, 9);
    const snapA = mod.captureFindContext({ root: bodyA, scope: articleA, doc, win, pageId: 20 });

    // Navigate to Page B: replace articleA with articleB and clear selection.
    const articleB = doc.createElement('article');
    const bodyB = doc.createElement('div');
    const pB = doc.createElement('p');
    pB.append('Another page entirely.');
    bodyB.append(pB);
    articleB.append(bodyB);
    articleA.replaceWith(articleB);
    scroller.scrollTop = 0;
    selection.removeAllRanges();

    // Must refuse to restore across different pageId.
    assert.equal(mod.restoreFindContext(snapA, { root: bodyB, scope: articleB, doc, win, pageId: 21 }), false);
    assert.equal(selection.toString(), '');
    assert.equal(scroller.scrollTop, 0);

    // Must also refuse if pageId matches or is omitted when original root/element is detached.
    assert.equal(mod.restoreFindContext(snapA, { root: bodyA, scope: articleA, doc, win, pageId: 20 }), false);
    assert.equal(selection.toString(), '');
    assert.equal(scroller.scrollTop, 0);
});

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

test('#23 resolveDuplicateDestination routes embedded workspace editors into workspace and native editors to editUrl', () => {
    const response = {
        id: 88,
        editUrl: 'https://demo.invalid/wp-admin/post.php?post=88&action=edit',
        embedEditUrl: 'https://demo.invalid/wp-admin/post.php?post=88&action=edit&wp_mem_embed=1',
    };

    assert.deepStrictEqual(
        documentModule.resolveDuplicateDestination({
            embedded: true,
            hasParent: true,
            response,
            origin: 'https://demo.invalid',
        }),
        { mode: 'workspace', pageId: 88 }
    );

    assert.deepStrictEqual(
        documentModule.resolveDuplicateDestination({
            embedded: true,
            hasParent: false,
            response,
            origin: 'https://demo.invalid',
        }),
        { mode: 'location', url: response.embedEditUrl }
    );

    assert.deepStrictEqual(
        documentModule.resolveDuplicateDestination({
            embedded: false,
            hasParent: false,
            response,
            origin: 'https://demo.invalid',
        }),
        { mode: 'location', url: response.editUrl }
    );

    assert.deepStrictEqual(
        documentModule.resolveDuplicateDestination({
            embedded: false,
            hasParent: false,
            response: { id: 88, editUrl: 'https://evil.invalid/wp-admin/post.php?post=88' },
            origin: 'https://demo.invalid',
        }),
        { mode: 'none' }
    );
});

test('#23 PHP duplicate metadata filter strictly allowlists eligible page settings and drops collaboration state', () => {
    const file = fileURLToPath(new URL('../includes/features/23.php', import.meta.url));
    const sampleMeta = {
        _wp_page_template: ['brief.php'],
        _thumbnail_id: ['901'],
        footnotes: ['[]'],
        _wp_mem_icon: ['page'],
        _wp_mem_visibility: ['private'],
        _wp_mem_sharing_grants: ['a:1:{i:0;a:1:{s:7:"user_id";i:3;}}'],
        _wp_mem_sharing_links: ['a:0:{}'],
        _wp_mem_sharing_invites: ['a:0:{}'],
        _wp_mem_editorial_notes: ['a:1:{i:0;s:4:"note";}'],
        _wp_mem_collab_revision: ['4'],
        _wp_mem_resharing_policy: ['owner_only'],
        _wp_mem_explicit_public: ['1'],
        _wp_mem_wiki_review_status: ['verified'],
        _wp_mem_old_page_path: ['product/brief'],
    };
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            require $argv[1];
            $meta = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            echo json_encode(wp_mem_feature_23_filter_duplicate_meta($meta), JSON_THROW_ON_ERROR);
            `,
            file,
        ],
        { input: JSON.stringify(sampleMeta), encoding: 'utf8' }
    );
    assert.deepStrictEqual(JSON.parse(out), {
        _wp_page_template: ['brief.php'],
        _thumbnail_id: ['901'],
        footnotes: ['[]'],
        _wp_mem_icon: ['page'],
        _wp_mem_visibility: ['private'],
    });
});

test('#22 PHP path normalization handles nested paths, PATHINFO index.php prefixes, and subdirectory home URLs', () => {
    const file = fileURLToPath(new URL('../includes/features/22.php', import.meta.url));
    const out = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            require $argv[1];
            echo json_encode([
                'nested' => wp_mem_feature_22_normalize_path('/Product/API-Spec/Auth-Flow/?ref=1#sec'),
                'pathinfo' => wp_mem_feature_22_normalize_path('/index.php/Engineering/Overview/'),
                'subdir' => wp_mem_feature_22_extract_request_path('/team/product/overview/?x=1', 'https://demo.invalid/team/'),
            ], JSON_THROW_ON_ERROR);
            `,
            file,
        ],
        { encoding: 'utf8' }
    );
    assert.deepStrictEqual(JSON.parse(out), {
        nested: 'product/api-spec/auth-flow',
        pathinfo: 'engineering/overview',
        subdir: 'product/overview',
    });
});

test('#38 workspace wiki helpers format status badges, reviewer metadata, and accessible note labels', () => {
    assert.equal(wikiModule.wikiStatusLabel('verified'), 'Verified');
    assert.equal(wikiModule.wikiStatusLabel('needs_review'), 'Needs review');
    assert.equal(wikiModule.wikiStatusLabel(null), 'Unreviewed');
    assert.equal(wikiModule.wikiNoteLabel('Deployment Guide'), 'Review note for Deployment Guide');
    assert.equal(wikiModule.wikiNoteLabel(''), 'Review note for (Untitled)');
    assert.equal(
        wikiModule.wikiReviewedSummary({ reviewedByName: 'Alice', reviewedAt: '2026-04-12T10:00:00Z' }),
        'Last reviewed by Alice on 2026-04-12T10:00:00Z'
    );
    assert.equal(wikiModule.wikiReviewedSummary({}), 'Not yet reviewed.');
});

test('#38 wiki inventory state, query params, DataViews mapping, dynamic sections, and keyboard tab helpers (#497)', () => {
    const normalized = wikiInventoryModule.normalizeWikiState({
        rootPageId: 42,
        tab: 'owned',
        owner: 9,
        section: 'Troubleshooting',
        reviewStatus: 'needs_review',
        sortBy: 'reviewedAt',
        sortDirection: 'desc',
        page: 2,
        perPage: 10,
    });
    assert.deepEqual(normalized, {
        rootPageId: 42,
        tab: 'owned',
        search: '',
        owner: 0, // owned tab clears conflicting explicit owner filter
        section: 'troubleshooting',
        reviewStatus: 'needs_review',
        sortBy: 'reviewedAt',
        sortDirection: 'desc',
        page: 2,
        perPage: 10,
        layout: '',
    });

    const params = wikiInventoryModule.wikiInventoryQueryParams(normalized);
    assert.deepEqual(params, {
        view: 'owned',
        page: 2,
        per_page: 10,
        root_page_id: 42,
        include_uncategorized: '1',
        sort_by: 'reviewedAt',
        sort_direction: 'desc',
        owned_by_me: '1',
        section: 'troubleshooting',
        review_status: 'needs_review',
    });

    // DataViews view uses list layout on narrow screens and table on desktop unless overridden.
    const compactView = wikiInventoryModule.wikiInventoryViewFromState(
        { tab: 'all_pages', owner: 5, reviewStatus: 'needs_review' },
        { compact: true }
    );
    assert.equal(compactView.type, 'list');
    assert.deepEqual(compactView.filters, [
        { field: 'owner', operator: 'is', value: '5' },
        { field: 'reviewStatus', operator: 'is', value: 'needs_review' },
    ]);

    // Changing search, filter, sort, or perPage resets page to 1.
    const next = wikiInventoryModule.nextWikiInventoryState(
        { tab: 'all_pages', page: 3, perPage: 20, sortBy: 'title', sortDirection: 'asc' },
        { search: 'deploy', page: 3, perPage: 20, sort: { field: 'owner', direction: 'desc' }, filters: [] }
    );
    assert.equal(next.page, 1);
    assert.equal(next.search, 'deploy');
    assert.equal(next.sortBy, 'owner');
    assert.equal(next.sortDirection, 'desc');

    // Consumes dynamic section definitions (#498) via availableSections or sectionDefinitions and readable homes (#492).
    assert.deepEqual(
        wikiInventoryModule.wikiSectionChoices({
            availableSections: [
                { key: 'troubleshooting', label: 'Troubleshooting', count: 3 },
                { key: 'uncategorized', label: 'Uncategorized', count: 2 },
            ],
        }),
        [
            { key: 'troubleshooting', label: 'Troubleshooting', count: 3 },
            { key: 'uncategorized', label: 'Uncategorized', count: 2 },
        ]
    );
    assert.deepEqual(
        wikiInventoryModule.wikiSectionChoices({
            sectionDefinitions: [
                { key: 'faqs', label: 'FAQs', count: 4, legacyCategory: null },
            ],
            sections: {
                faqs: [],
                uncategorized: [{ id: 1 }],
            },
        }),
        [
            { key: 'faqs', label: 'FAQs', count: 4 },
            { key: 'uncategorized', label: 'Uncategorized', count: 1 },
        ]
    );

    // Clamped pagination reconciles client wikiState.page to server pagination.page without mutating Home tab.
    const staleState = wikiInventoryModule.normalizeWikiState({ tab: 'all_pages', page: 3, perPage: 10 });
    const reconciled = wikiInventoryModule.reconcileWikiPagination(staleState, { pagination: { page: 1, totalPages: 1 } });
    assert.equal(reconciled.page, 1);
    assert.equal(wikiInventoryModule.reconcileWikiPagination(reconciled, { pagination: { page: 1 } }), reconciled);
    const homeState = wikiInventoryModule.normalizeWikiState({ tab: 'home', page: 2 });
    assert.equal(wikiInventoryModule.reconcileWikiPagination(homeState, { pagination: { page: 1 } }), homeState);
    assert.deepEqual(
        wikiInventoryModule.wikiHomeChoices({
            homes: [{ id: 10, title: 'Support Wiki' }, { id: 0, title: 'Invalid' }],
        }),
        [{ id: 10, title: 'Support Wiki' }]
    );

    // Owner and reviewer formatting stay distinct.
    assert.equal(wikiInventoryModule.wikiOwnerLabel({ ownerName: 'Maya' }), 'Maya');
    assert.equal(wikiInventoryModule.wikiOwnerLabel({ ownerName: null, reviewedByName: 'Bob' }), 'Unassigned');
    assert.equal(wikiInventoryModule.wikiReviewerLabel({ ownerName: 'Maya', reviewedByName: null }), '—');
    assert.equal(wikiInventoryModule.wikiReviewedDateLabel({ reviewedAt: '2026-04-12T10:00:00Z' }), '2026-04-12');
    assert.equal(
        wikiInventoryModule.wikiReturnLabel({ tab: 'owned', reviewStatus: 'needs_review' }),
        'Back to Pages I own (Needs review)'
    );

    // Keyboard tab navigation supports LTR and RTL.
    assert.equal(wikiInventoryModule.nextWikiTabForKey('home', 'ArrowRight', 'ltr'), 'all_pages');
    assert.equal(wikiInventoryModule.nextWikiTabForKey('home', 'ArrowLeft', 'ltr'), 'owned');
    assert.equal(wikiInventoryModule.nextWikiTabForKey('home', 'ArrowRight', 'rtl'), 'owned');
    assert.equal(wikiInventoryModule.nextWikiTabForKey('all_pages', 'End', 'ltr'), 'owned');
    assert.equal(wikiInventoryModule.nextWikiTabForKey('owned', 'Home', 'ltr'), 'home');
});

test('#38 workspace router preserves wiki view state and origin across read and browser back navigation (#497)', async () => {
    const historyStack = [{ state: null, url: 'https://demo.invalid/#/wiki' }];
    let historyIndex = 0;
    const listeners = new Map();
    const win = {
        location: new URL('https://demo.invalid/#/wiki'),
        history: {
            get state() {
                return historyStack[historyIndex].state;
            },
            replaceState(state, _title, url) {
                const resolved = new URL(url, win.location.href);
                win.location = resolved;
                historyStack[historyIndex] = { state, url: resolved.href };
            },
            pushState(state, _title, url) {
                const resolved = new URL(url, win.location.href);
                win.location = resolved;
                historyStack.splice(historyIndex + 1);
                historyStack.push({ state, url: resolved.href });
                historyIndex = historyStack.length - 1;
            },
        },
        addEventListener(type, fn) {
            listeners.set(type, fn);
        },
    };
    const root = { ownerDocument: { defaultView: win } };
    const app = createWorkspace(root, { workspaceUrl: 'https://demo.invalid/' }, async () => ({}));
    const seen = [];
    app.register('wiki', (route) => seen.push(route));
    app.register('read', (route) => seen.push(route));
    app.register('edit', (route) => seen.push(route));

    await app.start();
    const ownedNeedsReview = { rootPageId: 12, tab: 'owned', reviewStatus: 'needs_review', page: 2, perPage: 10 };
    app.syncWikiState(ownedNeedsReview);
    await app.go('read', 77, { wikiOrigin: ownedNeedsReview });
    assert.equal(seen.at(-1).view, 'read');
    assert.equal(seen.at(-1).wikiOrigin.tab, 'owned');
    assert.equal(seen.at(-1).wikiOrigin.reviewStatus, 'needs_review');

    // Editing the same page carries wikiOrigin forward.
    await app.go('edit', 77);
    assert.equal(seen.at(-1).view, 'edit');
    assert.equal(seen.at(-1).wikiOrigin.tab, 'owned');

    // Browser back from read returns to #/wiki with the saved wikiState intact.
    historyIndex = 0;
    win.location = new URL(historyStack[0].url);
    listeners.get('popstate')();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(seen.at(-1).view, 'wiki');
    assert.equal(seen.at(-1).wikiState.tab, 'owned');
    assert.equal(seen.at(-1).wikiState.reviewStatus, 'needs_review');
    assert.equal(seen.at(-1).wikiState.page, 2);

    // Saving a new default from a scoped URL must not reinstate the old home on reload.
    await app.go('wiki', 12);
    app.syncWikiState({ rootPageId: 0, tab: 'home' });
    assert.equal(win.location.hash, '#/wiki');
    assert.equal(win.history.state.wpMemWikiState.rootPageId, 0);
});

test('#38 empty wiki offers search without requiring a root or a configuration change (#437)', () => {
    const dialogs = [];
    const open = name => dialogs.push(name);
    const notice = wikiModule.wikiEmptyNotice({ rootPageId: 0, rootTitle: null, totalPages: 0 }, open);
    assert.equal(notice.actions[0].label, 'Search workspace');
    assert.deepEqual(dialogs, []);
    notice.actions[0].onClick();
    assert.deepEqual(dialogs, ['search']);
    assert.equal(wikiModule.wikiEmptyNotice({ rootPageId: 12, totalPages: 2 }, open), null);
    assert.doesNotMatch(wikiModule.wikiEmptyNotice({ rootPageId: 12, totalPages: 0 }, open).message, /no accessible wiki root/i);
});

test('#38 workspace wiki root control visibility follows canEditPages across all creation and editing combinations (#415)', () => {
    assert.equal(typeof wikiModule.canConfigureWikiRoot, 'function', 'Missing export canConfigureWikiRoot()');

    const matrix = [
        { canCreate: true, canEditPages: true, expected: true },
        { canCreate: false, canEditPages: true, expected: true },
        { canCreate: true, canEditPages: false, expected: false },
        { canCreate: false, canEditPages: false, expected: false },
    ];
    for (const { canCreate, canEditPages, expected } of matrix) {
        assert.equal(
            wikiModule.canConfigureWikiRoot({ canCreate, canEditPages }),
            expected,
            `Expected canConfigureWikiRoot({ canCreate: ${canCreate}, canEditPages: ${canEditPages} }) === ${expected}`
        );
    }

    assert.equal(wikiModule.canConfigureWikiRoot({}), false);
    assert.equal(wikiModule.canConfigureWikiRoot(null), false);
    assert.equal(wikiModule.canConfigureWikiRoot(undefined), false);
});

test('#38 classic saves skip stale or unavailable section fields and ordinary saves cannot submit section definitions (#498)', () => {
    const file = fileURLToPath(new URL('../includes/features/38.php', import.meta.url));
    const php = `
        define('ABSPATH', '/');
        class WP_Post {
            public $post_type = 'page', $post_status = 'publish', $post_password = '';
            function __construct(public $ID, public $post_parent = 0) {}
        }
        class WP_Error {}
        function add_action() {}
        function add_filter() {}
        function do_action() {}
        function register_post_meta($type, $key, $args) { $GLOBALS['registered'][$key] = $args['show_in_rest'] ?? false; }
        function get_current_user_id() { return 1; }
        function user_can() { return true; }
        function apply_filters($tag, $value, $id) { return $tag === 'wp_mem_user_can_read_page' && $id === 30 ? false : $value; }
        function wp_verify_nonce() { return true; }
        function wp_is_post_revision() { return false; }
        function wp_unslash($value) { return $value; }
        function sanitize_text_field($value) { return trim($value); }
        function sanitize_key($value) { return strtolower($value); }
        function absint($value) { return abs((int) $value); }
        function __($text) { return $text; }
        function get_option() { return 0; }
        function get_post($id) { return $GLOBALS['posts'][$id]; }
        function get_post_status($id) { return $id === 30 ? 'private' : 'publish'; }
        function wp_get_post_parent_id($id) { return get_post($id)->post_parent; }
        function get_post_meta($id, $key) { return $GLOBALS['meta'][$id][$key] ?? ''; }
        function metadata_exists($type, $id, $key) { return isset($GLOBALS['meta'][$id][$key]); }
        function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$id][$key]); }
        function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
        function get_the_title() { return 'Note'; }
        function get_permalink() { return '/'; }
        function get_edit_post_link() { return '/edit'; }
        require $argv[1];
        WP_Mem_Feature_38_Wiki::register_meta();
        $page = new WP_Post(1, 20);
        $posts = [1 => $page, 20 => new WP_Post(20), 30 => new WP_Post(30)];
        $meta = [20 => ['_wp_mem_wiki_home' => 1], 30 => ['_wp_mem_wiki_home' => 1]];
        $_POST = ['wp_mem_wiki_meta_box_nonce' => 'ok', 'wp_mem_wiki_section_home' => '10', 'wp_mem_wiki_category' => 'guide'];
        WP_Mem_Feature_38_Wiki::save_meta_box(1, $page);
        $stale = get_post_meta(1, '_wp_mem_wiki_category');
        $_POST['wp_mem_wiki_section_home'] = '20';
        WP_Mem_Feature_38_Wiki::save_meta_box(1, $page);
        $changed = $meta[1];
        $_POST['wp_mem_wiki_original_category'] = 'guide';
        update_post_meta(1, '_wp_mem_wiki_category', 'policy');
        WP_Mem_Feature_38_Wiki::save_meta_box(1, $page);
        $concurrent = $meta[1];
        $_POST['wp_mem_wiki_original_category'] = 'policy';
        WP_Mem_Feature_38_Wiki::save_meta_box(1, $page);
        unset($_POST['wp_mem_wiki_category']);
        WP_Mem_Feature_38_Wiki::save_meta_box(1, $page);
        $missing = $meta[1];
        $page->post_parent = 30;
        $meta[1] = ['_wp_mem_wiki_category' => 'triage', '_wp_mem_wiki_section_home' => 30];
        $_POST['wp_mem_wiki_section_home'] = '30';
        $_POST['wp_mem_wiki_category'] = '';
        WP_Mem_Feature_38_Wiki::save_meta_box(1, $page);
        $picker = WP_Mem_Feature_38_Wiki::include_current_parent_choice([], $page);
        $parent = WP_Mem_Feature_38_Wiki::resolve_current_parent_choice(-1, 1, ['post_type' => 'page']);
        $clear = WP_Mem_Feature_38_Wiki::resolve_current_parent_choice(0, 1, ['post_type' => 'page']);
        echo json_encode([
            'internal' => [$registered['_wp_mem_wiki_sections'], $registered['_wp_mem_wiki_section_home']],
            'stale' => $stale, 'changed' => $changed, 'concurrent' => $concurrent, 'missing' => $missing, 'hidden' => $meta[1],
            'picker' => $picker['show_option_no_change'], 'parent' => $parent, 'clear' => $clear,
            'aliases' => array_map([WP_Mem_Feature_38_Wiki::class, 'canonical_section_key'], ['guide', 'guides', 'policy', 'decision', 'triage', '']),
        ]);
    `;
    const result = JSON.parse(execFileSync('php', ['-r', php, file], { encoding: 'utf8' }));
    const assigned = { _wp_mem_wiki_category: 'guide', _wp_mem_wiki_section_home: 20 };
    assert.deepEqual(result.internal, [false, false]);
    assert.equal(result.stale, '');
    assert.deepEqual(result.changed, assigned);
    assert.deepEqual(result.concurrent, { ...assigned, _wp_mem_wiki_category: 'policy' });
    assert.deepEqual(result.missing, assigned);
    assert.deepEqual(result.hidden, { _wp_mem_wiki_category: 'triage', _wp_mem_wiki_section_home: 30 });
    assert.equal(result.picker, 'Keep current parent');
    assert.equal(result.parent, 30);
    assert.equal(result.clear, 0);
    assert.deepEqual(result.aliases, ['guides', 'guides', 'policies', 'decisions', 'triage', '']);
});

test('#38 workspace wiki section helpers resolve dynamic definitions, filter options, removal impact, and management capability (#498)', () => {
    const optedInIndex = {
        rootPageId: 12,
        includeUncategorized: true,
        canManageSections: true,
        sectionDefinitions: [
            { key: 'troubleshooting', label: 'Troubleshooting', count: 2 },
            { key: 'faqs', label: 'FAQs', count: 1 },
        ],
        sections: {
            troubleshooting: [{ id: 21 }, { id: 22 }],
            faqs: [{ id: 23 }],
            uncategorized: [{ id: 24 }],
        },
    };

    assert.deepStrictEqual(
        wikiModule.resolveWikiSections(optedInIndex).map((s) => [s.key, s.label]),
        [
            ['troubleshooting', 'Troubleshooting'],
            ['faqs', 'FAQs'],
            ['uncategorized', 'Uncategorized'],
        ]
    );

    assert.deepStrictEqual(wikiModule.wikiSectionSelectOptions(optedInIndex.sectionDefinitions), [
        { label: 'Uncategorized', value: '' },
        { label: 'Troubleshooting', value: 'troubleshooting' },
        { label: 'FAQs', value: 'faqs' },
    ]);

    assert.deepStrictEqual(wikiModule.wikiSectionFilterOptions(optedInIndex), [
        { label: 'All sections', value: 'all' },
        { label: 'Troubleshooting', value: 'troubleshooting' },
        { label: 'FAQs', value: 'faqs' },
        { label: 'Uncategorized', value: 'uncategorized' },
    ]);

    const impact = wikiModule.wikiRemoveSectionImpact({ key: 'troubleshooting', label: 'Troubleshooting', count: 2 }, optedInIndex);
    assert.match(impact, /2 visible pages/);
    assert.match(impact, /will not delete, move, or unpublish/i);
    assert.match(impact, /Uncategorized/);
    assert.match(impact, /Other handbooks will not be changed/);

    assert.equal(wikiModule.wikiSectionLabelForPage('Login Errors'), 'Section for Login Errors');
    assert.equal(wikiModule.canManageWikiSections(optedInIndex), true);
    assert.equal(wikiModule.canManageWikiSections({ ...optedInIndex, canManageSections: false }), false);
    assert.equal(wikiModule.canManageWikiSections({ ...optedInIndex, rootPageId: 0 }), false);

    assert.deepStrictEqual(
        wikiModule.resolveWikiSections({
            rootPageId: 12,
            includeUncategorized: true,
            sectionDefinitions: [],
            sections: { uncategorized: [{ id: 24 }] },
        }).map((s) => s.key),
        ['uncategorized']
    );
});

test('#415 Save wiki root delegates to canConfigureWikiRoot using entry config canEditPages rather than canCreate', () => {
    assert.equal(typeof wikiModule.canConfigureWikiRoot, 'function', 'Missing export canConfigureWikiRoot()');

    const wikiViewSource = readFileSync(new URL('../src/admin/wiki.jsx', import.meta.url), 'utf8');
    assert.match(wikiViewSource, /\bcanConfigureWikiRoot\(\s*app\.config\s*\)/);
    assert.doesNotMatch(wikiViewSource, /\bcanCreate\b/);

    const entryFile = fileURLToPath(new URL('../includes/entry.php', import.meta.url));
    const phpScript = `
        define('ABSPATH', dirname($argv[1]) . '/');
        require dirname($argv[1], 2) . '/wp-mem.php';
        $GLOBALS['__caps'] = [];
        function get_current_blog_id() { return 1; }
        function get_post_type_object($type) {
            return (object) ['cap' => (object) ['create_posts' => 'page' === $type ? 'wp_mem_test_create_pages' : 'edit_posts']];
        }
        function current_user_can($cap) { return !empty($GLOBALS['__caps'][$cap]); }
        function home_url($path = '') { return 'https://demo.invalid' . $path; }
        function admin_url($path = '') { return 'https://demo.invalid/wp-admin/' . $path; }
        require $argv[1];
        $results = [];
        foreach ([
            ['create' => true,  'edit' => true],
            ['create' => false, 'edit' => true],
            ['create' => true,  'edit' => false],
            ['create' => false, 'edit' => false],
        ] as $case) {
            $GLOBALS['__caps'] = [
                'wp_mem_test_create_pages' => $case['create'],
                'edit_pages' => $case['edit'],
                'publish_pages' => false,
                'edit_posts' => false,
            ];
            $cfg = wp_mem_entry_build_config();
            $results[] = [
                'expectedCreate' => $case['create'],
                'expectedEdit'   => $case['edit'],
                'config'         => ['canCreate' => $cfg['canCreate'], 'canEditPages' => $cfg['canEditPages']],
            ];
        }
        echo json_encode($results, JSON_THROW_ON_ERROR);
    `;
    const configs = JSON.parse(execFileSync('php', ['-r', phpScript, entryFile], { encoding: 'utf8' }));
    assert.equal(configs.length, 4);
    for (const row of configs) {
        assert.equal(row.config.canCreate, row.expectedCreate);
        assert.equal(row.config.canEditPages, row.expectedEdit);
        assert.equal(wikiModule.canConfigureWikiRoot(row.config), row.expectedEdit);
    }
});

test('#25 parseWorkspaceReadLink and formatRelatedPageInfo support contextual planning navigation (#379)', () => {
    assert.equal(documentModule.parseWorkspaceReadLink('#/read/42', 'https://demo.invalid'), 42);
    assert.equal(
        documentModule.parseWorkspaceReadLink('https://demo.invalid/#/read/91', 'https://demo.invalid'),
        91
    );
    assert.equal(
        documentModule.parseWorkspaceReadLink('https://demo.invalid/wp-admin/admin.php?page=wp-mem#/read/77', 'https://demo.invalid'),
        77
    );
    assert.equal(
        documentModule.parseWorkspaceReadLink('https://external.invalid/#/read/42', 'https://demo.invalid'),
        null
    );
    assert.equal(documentModule.parseWorkspaceReadLink('/product/api-spec/', 'https://demo.invalid'), null);
    assert.equal(
        documentModule.formatRelatedPageInfo({ status: 'draft', statusLabel: 'Draft', relationLabel: 'Under Workshop Plan' }),
        'Draft · Under Workshop Plan'
    );
    assert.equal(
        documentModule.formatRelatedPageInfo({ status: 'publish', statusLabel: 'Published', relationLabel: 'Links here' }),
        'Links here'
    );
});
test('#16 browserSupportsPdfPreview and resolveSafePdfPreview enforce browser capability, same-origin PDFs, and height bounds', () => {
    assert.equal(documentModule.browserSupportsPdfPreview({ pdfViewerEnabled: true }), true);
    assert.equal(
        documentModule.browserSupportsPdfPreview({ pdfViewerEnabled: false, userAgent: 'Mozilla/5.0 (Linux; Android 14; Mobile)' }),
        false
    );
    assert.equal(
        documentModule.browserSupportsPdfPreview({ pdfViewerEnabled: false, userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X)', maxTouchPoints: 5 }),
        false
    );
    assert.equal(
        documentModule.browserSupportsPdfPreview({ pdfViewerEnabled: false, userAgent: 'Mozilla/5.0 (X11; Linux x86_64)' }),
        true
    );
    assert.equal(documentModule.browserSupportsPdfPreview(null), false);

    const origin = 'https://workspace.example';
    assert.deepStrictEqual(
        documentModule.resolveSafePdfPreview(
            {
                slotId: 'pdf-42-a1b2c3d4e5f6',
                attachmentId: 42,
                url: 'https://workspace.example/?wp_mem_media=42',
                mimeType: 'application/pdf',
                title: 'Release Spec',
                height: 750,
            },
            origin
        ),
        {
            slotId: 'pdf-42-a1b2c3d4e5f6',
            attachmentId: 42,
            url: 'https://workspace.example/?wp_mem_media=42',
            height: 750,
            ariaLabel: 'Embed of Release Spec.',
        }
    );

    // Reject cross-origin, scriptable URLs, non-PDF MIME, invalid slot IDs, and missing attachment IDs.
    assert.equal(
        documentModule.resolveSafePdfPreview(
            { slotId: 'pdf-42-a1b2c3d4e5f6', attachmentId: 42, url: 'https://evil.example/spec.pdf', mimeType: 'application/pdf' },
            origin
        ),
        null
    );
    assert.equal(
        documentModule.resolveSafePdfPreview(
            { slotId: 'pdf-42-a1b2c3d4e5f6', attachmentId: 42, url: 'javascript:alert(1)', mimeType: 'application/pdf' },
            origin
        ),
        null
    );
    assert.equal(
        documentModule.resolveSafePdfPreview(
            { slotId: 'pdf-42-a1b2c3d4e5f6', attachmentId: 42, url: 'https://workspace.example/?wp_mem_media=42', mimeType: 'text/html' },
            origin
        ),
        null
    );
    assert.equal(
        documentModule.resolveSafePdfPreview(
            { slotId: 'forged-slot', attachmentId: 42, url: 'https://workspace.example/?wp_mem_media=42', mimeType: 'application/pdf' },
            origin
        ),
        null
    );
    assert.equal(
        documentModule.resolveSafePdfPreview(
            { slotId: 'pdf-0-a1b2c3d4e5f6', attachmentId: 0, url: 'https://workspace.example/spec.pdf', mimeType: 'application/pdf' },
            origin
        ),
        null
    );
});

test('#16 mountPdfPreviews mounts only server-validated PDF slots once, removes forged slots, and falls back when preview is unsupported', () => {
    const createSlotContainer = () => {
        const createdObjects = [];
        const makeEl = (tag, attrs = {}) => {
            const el = {
                tagName: tag.toUpperCase(),
                attrs: { ...attrs },
                style: {},
                removed: false,
                replacedWith: null,
                getAttribute(name) {
                    return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
                },
                setAttribute(name, val) {
                    this.attrs[name] = String(val);
                },
                remove() {
                    this.removed = true;
                },
                replaceWith(other) {
                    this.replacedWith = other;
                },
            };
            return el;
        };
        const validSlot = makeEl('div', { 'data-wp-mem-pdf-preview': 'pdf-42-a1b2c3d4e5f6' });
        const replaySlot = makeEl('div', { 'data-wp-mem-pdf-preview': 'pdf-42-a1b2c3d4e5f6' });
        const forgedSlot = makeEl('div', { 'data-wp-mem-pdf-preview': 'pdf-99-deadbeef0000' });
        const doc = {
            createElement(tag) {
                const el = makeEl(tag);
                createdObjects.push(el);
                return el;
            },
        };
        const container = {
            ownerDocument: doc,
            querySelectorAll(sel) {
                return sel === '[data-wp-mem-pdf-preview]' ? [validSlot, replaySlot, forgedSlot] : [];
            },
        };
        return { container, doc, validSlot, replaySlot, forgedSlot, createdObjects };
    };

    const previewEntry = {
        slotId: 'pdf-42-a1b2c3d4e5f6',
        attachmentId: 42,
        url: 'https://workspace.example/?wp_mem_media=42',
        mimeType: 'application/pdf',
        title: 'Protected Brief',
        height: 640,
    };

    // Supported browser mounts ONLY the first matching server slot and removes forged & replayed slots.
    const supported = createSlotContainer();
    const count = documentModule.mountPdfPreviews(supported.container, [previewEntry], {
        origin: 'https://workspace.example',
        navigator: { pdfViewerEnabled: true },
        doc: supported.doc,
    });
    assert.equal(count, 1);
    assert.equal(supported.createdObjects.length, 1);
    assert.equal(supported.validSlot.replacedWith, supported.createdObjects[0]);
    assert.equal(supported.createdObjects[0].tagName, 'OBJECT');
    assert.equal(supported.createdObjects[0].attrs.class, 'wp-block-file__embed');
    assert.equal(supported.createdObjects[0].attrs.type, 'application/pdf');
    assert.equal(supported.createdObjects[0].attrs.data, 'https://workspace.example/?wp_mem_media=42');
    assert.equal(supported.createdObjects[0].attrs['aria-label'], 'Embed of Protected Brief.');
    assert.equal(supported.createdObjects[0].style.height, '640px');
    assert.equal(supported.replaySlot.removed, true);
    assert.equal(supported.forgedSlot.removed, true);

    // Unsupported browser (e.g. mobile without PDF viewer) removes all preview slots cleanly, leaving download links intact.
    const unsupported = createSlotContainer();
    const fallbackCount = documentModule.mountPdfPreviews(unsupported.container, [previewEntry], {
        origin: 'https://workspace.example',
        navigator: { pdfViewerEnabled: false, userAgent: 'Mozilla/5.0 (Linux; Android 14; Mobile)' },
        doc: unsupported.doc,
    });
    assert.equal(fallbackCount, 0);
    assert.equal(unsupported.createdObjects.length, 0);
    assert.equal(unsupported.validSlot.removed, true);
    assert.equal(unsupported.replaySlot.removed, true);
    assert.equal(unsupported.forgedSlot.removed, true);
});

test('#5 #6 reader color allowlist preserves safe palette/custom colors and rejects arbitrary CSS', () => {
    assert.equal(typeof documentModule.isSafeColorValue, 'function');
    assert.equal(typeof documentModule.sanitizeSafeColorStyle, 'function');
    assert.equal(typeof documentModule.resolveCalloutIcon, 'function');

    // Allowed safe color values: hex, bounded rgb/rgba, hsl/hsla, WP preset color vars, named colors.
    assert.equal(documentModule.isSafeColorValue('#fcb900'), true);
    assert.equal(documentModule.isSafeColorValue('#14532d'), true);
    assert.equal(documentModule.isSafeColorValue('rgba(0, 0, 0, 0)'), true);
    assert.equal(documentModule.isSafeColorValue('rgb(207, 46, 46)'), true);
    assert.equal(documentModule.isSafeColorValue('hsl(120, 60%, 35%)'), true);
    assert.equal(documentModule.isSafeColorValue('var(--wp--preset--color--vivid-red)'), true);
    assert.equal(documentModule.isSafeColorValue('transparent'), true);
    assert.equal(documentModule.isSafeColorValue('crimson'), true);

    // Rejected unsafe CSS values and arbitrary properties.
    assert.equal(documentModule.isSafeColorValue('url(https://evil.invalid/x.png)'), false);
    assert.equal(documentModule.isSafeColorValue('expression(alert(1))'), false);
    assert.equal(documentModule.isSafeColorValue('var(--custom-evil)'), false);
    assert.equal(documentModule.isSafeColorValue('var(--wp--preset--color--red, url(x))'), false);
    assert.equal(documentModule.isSafeColorValue('rgb(999, 0, 0)'), false);
    assert.equal(documentModule.isSafeColorValue('#fcb900 !important'), false);

    assert.equal(
        documentModule.sanitizeSafeColorStyle(
            'background-color: rgba(0, 0, 0, 0); color: #cf2e2e; position: fixed; background-image: url(https://evil.invalid); font-size: 99px',
        ),
        'background-color:rgba(0, 0, 0, 0);color:#cf2e2e',
    );
    assert.equal(
        documentModule.sanitizeSafeColorStyle('position: fixed; z-index: 9999; background: url(x)'),
        '',
    );

    // Trusted callout icon mapping rejects unknown/injected identifiers.
    assert.equal(documentModule.resolveCalloutIcon('warning', 'alert'), 'alert');
    assert.equal(documentModule.resolveCalloutIcon('warning', 'javascript:evil'), 'alert');
    assert.equal(documentModule.resolveCalloutIcon('success', ''), 'check');
    assert.equal(documentModule.resolveCalloutIcon('unknown', '<svg>'), 'info');
});

test('#13 extractCodeElementText and copyCodeText preserve literal code across highlights and fall back to selection on denied clipboard', async () => {
    const { doc, win, selection } = createFakeDom();
    const pre = doc.createElement('pre');
    const code = doc.createElement('code');
    const mark = doc.createElement('mark');
    mark.append('a < b && c > 0');
    const br = doc.createElement('br');
    code.append('\tif (', mark, ') {\r\n', br, '\t\treturn "&amp;";\n\t}');
    pre.append(code);
    doc.body.append(pre);

    const extracted = documentModule.extractCodeElementText(code);
    assert.equal(extracted, '\tif (a < b && c > 0) {\n\n\t\treturn "&amp;";\n\t}');

    // 1. Clipboard API success writes verbatim text.
    let copied = '';
    const okResult = await documentModule.copyCodeText({
        text: extracted,
        codeElement: code,
        nav: { clipboard: { async writeText(v) { copied = v; } } },
        doc,
        win,
    });
    assert.deepEqual(okResult, { ok: true, method: 'clipboard', fallbackSelected: false, reason: null });
    assert.equal(copied, extracted);

    // 2. Denied clipboard access falls back to selecting the <code> contents.
    doc.createRange = () => ({
        startNode: null,
        selectNodeContents(el) {
            this.startNode = el;
        },
    });
    let selectedElement = null;
    selection.addRange = (range) => {
        selectedElement = range.startNode;
    };
    const deniedResult = await documentModule.copyCodeText({
        text: extracted,
        codeElement: code,
        nav: {
            clipboard: {
                async writeText() {
                    throw new Error('NotAllowedError');
                },
            },
        },
        doc,
        win,
    });
    assert.deepEqual(deniedResult, {
        ok: false,
        method: 'fallback',
        fallbackSelected: true,
        reason: 'clipboard-denied',
    });
    assert.equal(selectedElement, code);

    // 3. Highlight walker ignores .wm-code-block__bar so Find never highlights toolbar labels.
    const wrapper = doc.createElement('div');
    wrapper.className = 'wm-code-block';
    const bar = doc.createElement('div');
    bar.className = 'wm-code-block__bar';
    const status = doc.createElement('span');
    status.append('Copy status');
    bar.append(status);
    const body = doc.createElement('div');
    const p = doc.createElement('p');
    p.append('Copy this line');
    wrapper.append(bar);
    body.append(wrapper, p);
    doc.body.append(body);
    const marks = documentModule.highlightMatches(body, 'Copy');
    assert.equal(marks.length, 1);
    assert.equal(marks[0].parentElement, p);
    documentModule.clearHighlights(marks);
});

test('#497 register_meta keeps internal section fields out of REST and filter_rest_page_meta withholds blocked section keys', () => {
    const featurePath = fileURLToPath(new URL('../includes/features/38.php', import.meta.url));
    const result = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            class WP_Post {
                public $ID = 0;
                public $post_type = 'page';
                public $post_status = 'publish';
                public $post_parent = 0;
                public $post_title = '';
                public function __construct($props = []) {
                    foreach ($props as $k => $v) { $this->$k = $v; }
                }
            }
            class WP_REST_Response {
                private $data;
                public function __construct($data) { $this->data = $data; }
                public function get_data() { return $this->data; }
                public function set_data($data) { $this->data = $data; }
            }
            class WP_REST_Request {
                private $params;
                public function __construct($params = []) { $this->params = $params; }
                public function get_param($key) { return $this->params[$key] ?? null; }
                public function set_param($key, $value) { $this->params[$key] = $value; }
            }
            class WP_Error {
                public $code;
                public $message;
                public $data;
                public function __construct($code, $message = '', $data = []) {
                    $this->code = $code;
                    $this->message = $message;
                    $this->data = $data;
                }
            }
            function is_wp_error($v) { return $v instanceof WP_Error; }
            function __($text) { return $text; }
            $GLOBALS['registered_meta'] = [];
            $GLOBALS['posts'] = [
                10 => new WP_Post(['ID' => 10, 'post_status' => 'publish', 'post_title' => 'Public Wiki']),
                11 => new WP_Post(['ID' => 11, 'post_status' => 'publish', 'post_parent' => 10, 'post_title' => 'Public Child']),
                12 => new WP_Post(['ID' => 12, 'post_status' => 'private', 'post_parent' => 10, 'post_title' => 'Private Folder']),
                13 => new WP_Post(['ID' => 13, 'post_status' => 'publish', 'post_parent' => 12, 'post_title' => 'Behind Private Folder']),
                20 => new WP_Post(['ID' => 20, 'post_status' => 'private', 'post_title' => 'Hidden Wiki']),
                21 => new WP_Post(['ID' => 21, 'post_status' => 'publish', 'post_parent' => 20, 'post_title' => 'Under Hidden Wiki']),
            ];
            $GLOBALS['meta'] = [
                10 => ['_wp_mem_wiki_home' => '1'],
                20 => ['_wp_mem_wiki_home' => '1'],
            ];
            $GLOBALS['readable'] = [10 => true, 11 => true, 12 => false, 13 => true, 20 => false, 21 => true];
            $GLOBALS['editable'] = [11 => true, 13 => true, 21 => true];
            function add_action() {}
            function add_filter($tag, $callback, $priority = 10) {
                if ($tag === 'rest_pre_insert_page') $GLOBALS['page_filters'][$priority][] = $callback;
            }
            function apply_filters($tag, $val) { return $val; }
            function absint($v) { return abs((int) $v); }
            function get_option($k, $d = 0) { return $d; }
            function get_current_user_id() { return 7; }
            function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
            function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][(int) $id][$key] ?? ''; }
            function get_the_title($post) { return is_object($post) ? $post->post_title : ''; }
            function wp_strip_all_tags($s) { return strip_tags((string) $s); }
            function user_can($uid, $cap, $post_id = 0) {
                if ($cap === 'read') { return true; }
                if ($cap === 'read_post') { return !empty($GLOBALS['readable'][(int) $post_id]); }
                if ($cap === 'edit_post') { return !empty($GLOBALS['editable'][(int) $post_id]); }
                return false;
            }
            function current_user_can($cap, $post_id = 0) { return user_can(7, $cap, $post_id); }
            function register_post_meta($type, $key, $args) { $GLOBALS['registered_meta'][$key] = $args; }
            require $argv[1];

            WP_Mem_Feature_38_Wiki::register_meta();
            $cat_auth = $GLOBALS['registered_meta']['_wp_mem_wiki_category']['auth_callback'];

            $filter = static function($post_id, $meta) {
                $resp = WP_Mem_Feature_38_Wiki::filter_rest_page_meta(
                    new WP_REST_Response(['id' => $post_id, 'meta' => $meta]),
                    get_post($post_id)
                );
                return $resp->get_data()['meta'];
            };

            ksort($GLOBALS['page_filters']);
            $save = static function($post, $meta) {
                $request = new WP_REST_Request(['meta' => $meta]);
                $prepared = (object) $post;
                foreach ($GLOBALS['page_filters'] as $callbacks) {
                    foreach ($callbacks as $callback) $prepared = $callback($prepared, $request);
                }
                return is_wp_error($prepared) ? $prepared->data['status'] : $request->get_param('meta');
            };
            $category = ['_wp_mem_wiki_category' => 'policy'];

            echo json_encode([
                'sections_rest' => $GLOBALS['registered_meta']['_wp_mem_wiki_sections']['show_in_rest'],
                'section_home_rest' => $GLOBALS['registered_meta']['_wp_mem_wiki_section_home']['show_in_rest'],
                'category_rest_context' => $GLOBALS['registered_meta']['_wp_mem_wiki_category']['show_in_rest']['schema']['context'],
                'auth_public_child' => (bool) $cat_auth(true, '_wp_mem_wiki_category', 11),
                'auth_hidden_home_child' => (bool) $cat_auth(true, '_wp_mem_wiki_category', 21),
                'auth_restricted_ancestor_child' => (bool) $cat_auth(true, '_wp_mem_wiki_category', 13),
                'guard_public_write' => $save(['ID' => 11], $category),
                'guard_hidden_title_only' => $save(['ID' => 21, 'post_title' => 'Edited'], null),
                'guard_hidden_probe_same' => $save(['ID' => 21], ['_wp_mem_wiki_category' => 'secret_ops']),
                'guard_ancestor_probe_same' => $save(['ID' => 13], ['_wp_mem_wiki_category' => 'troubleshooting']),
                'guard_hidden_create' => $save(['post_parent' => 12, 'post_title' => 'New'], $category),
                'guard_move' => $save(['ID' => 11, 'post_parent' => 12], $category + ['other' => 'keep']),
                'guard_content' => $save(['ID' => 13, 'post_content' => 'Changed'], $category),
                'meta_public_child' => $filter(11, [
                    '_wp_mem_wiki_category' => 'policy',
                    '_wp_mem_wiki_section_home' => 10,
                    '_wp_mem_wiki_sections' => [],
                    '_other_meta' => 'keep',
                ]),
                'meta_hidden_home_child' => $filter(21, [
                    '_wp_mem_wiki_category' => 'secret_ops',
                    '_wp_mem_wiki_section_home' => 20,
                    '_wp_mem_wiki_sections' => [],
                    '_other_meta' => 'keep',
                ]),
                'meta_restricted_ancestor_child' => $filter(13, [
                    '_wp_mem_wiki_category' => 'troubleshooting',
                    '_wp_mem_wiki_section_home' => 10,
                    '_wp_mem_wiki_sections' => [],
                    '_other_meta' => 'keep',
                ]),
            ]);
            `,
            featurePath,
        ],
        { encoding: 'utf8' }
    );
    const parsed = JSON.parse(result);
    assert.equal(parsed.sections_rest, false);
    assert.equal(parsed.section_home_rest, false);
    assert.deepEqual(parsed.category_rest_context, ['edit']);
    assert.equal(parsed.auth_public_child, true);
    assert.equal(parsed.auth_hidden_home_child, false);
    assert.equal(parsed.auth_restricted_ancestor_child, false);
    assert.deepEqual(parsed.guard_public_write, { _wp_mem_wiki_category: 'policy' });
    assert.equal(parsed.guard_hidden_title_only, null);
    assert.equal(parsed.guard_hidden_probe_same, 403);
    assert.equal(parsed.guard_ancestor_probe_same, 403);
    assert.equal(parsed.guard_hidden_create, 403);
    assert.deepEqual(parsed.guard_move, { other: 'keep' });
    assert.deepEqual(parsed.guard_content, []);
    assert.deepEqual(parsed.meta_public_child, { _wp_mem_wiki_category: 'policy', _other_meta: 'keep' });
    assert.deepEqual(parsed.meta_hidden_home_child, { _other_meta: 'keep' });
    assert.deepEqual(parsed.meta_restricted_ancestor_child, { _other_meta: 'keep' });
});

test('#38 inventory trims the request without changing what the editor is typing (#497)', () => {
    for (const tab of ['all_pages', 'owned']) {
        const state = wikiInventoryModule.nextWikiInventoryState({ tab, page: 2 }, { search: 'Zebra ' });
        assert.equal(wikiInventoryModule.wikiInventoryViewFromState(state).search, 'Zebra ');
        assert.equal(wikiInventoryModule.wikiInventoryQueryParams(state).search, 'Zebra');
        assert.equal(wikiInventoryModule.wikiInventoryQueryParams({ tab, search: ' ' }).search, undefined);
    }
});

test('#38 a pending wiki search or clear resets the return page while a settled query keeps its place (#497)', () => {
    const data = { rootPageId: 12, pagination: { page: 2 } };
    for (const tab of ['all_pages', 'owned']) {
        const state = wikiInventoryModule.normalizeWikiState({
            tab,
            search: 'Zebra ',
            page: 3,
            owner: 9,
            reviewStatus: 'needs_review',
            sortDirection: 'desc',
        });
        const settled = { ...state, rootPageId: 12, page: 2 };
        for (const search of ['Zebra Report', '']) {
            assert.deepEqual(wikiInventoryModule.wikiPageOrigin(state, data, search), {
                ...settled,
                search,
                page: 1,
            });
        }
        assert.deepEqual(wikiInventoryModule.wikiPageOrigin(state, data, state.search), settled);
        assert.deepEqual(wikiInventoryModule.wikiPageOrigin(state, data), settled);
    }
    const home = wikiInventoryModule.normalizeWikiState({ rootPageId: 4, tab: 'home' });
    assert.deepEqual(wikiInventoryModule.wikiPageOrigin(home, data, 'Other search'), home);
});

test('#20 #38 preserve a credited network super admin without accepting other nonmembers (#494)', () => {
    const source = fileURLToPath(new URL('../includes/page-owner.php', import.meta.url));
    const owners = execFileSync('php', ['-r', `
        define('ABSPATH', '/');
        class WP_User { public $display_name = 'An <b>editor</b>'; }
        function get_userdata($id) { return $id <= 4 ? new WP_User() : false; }
        function is_user_member_of_blog($id) { return $id === 2; }
        function is_multisite() { return $GLOBALS['network']; }
        function is_super_admin($id) { return $id === 4; }
        function wp_strip_all_tags($name) { return strip_tags($name); }
        require dirname(${JSON.stringify(source)}) . '/roles.php';
        require ${JSON.stringify(source)};
        $network = true;
        foreach ([2, 4, 0, -2, 3, 42] as $author) {
            $post = (object) ['post_author' => $author, 'reviewedBy' => 1];
            $values[] = wp_mem_page_owner($post);
            if ($post->post_author !== $author) exit(1);
        }
        $network = false;
        $values[] = wp_mem_page_owner((object) ['post_author' => 4]);
        echo json_encode($values);
    `], { encoding: 'utf8' });
    const [valid, networkAdmin, ...missing] = JSON.parse(owners);
    assert.deepEqual(valid, { ownerId: 2, ownerName: 'An editor' });
    assert.deepEqual(networkAdmin, { ownerId: 4, ownerName: 'An editor' });
    for (const owner of missing) assert.deepEqual(owner, { ownerId: 0, ownerName: null });
});

test('#20 document lookup returns identical unavailable error for password-protected, private, and nonexistent IDs (#560)', () => {
    const docFile = fileURLToPath(new URL('../includes/document.php', import.meta.url));
    const abilitiesFile = fileURLToPath(new URL('../includes/abilities/pages.php', import.meta.url));
    const php = `
        define('ABSPATH', '/');
        class WP_Post {
            public $ID = 0;
            public $post_type = 'page';
            public $post_status = 'publish';
            public $post_parent = 0;
            public $post_title = '';
            public $post_content = '';
            public $post_password = '';
            public $post_author = 1;
            public $post_modified = '2026-12-28 00:00:00';
            public $post_modified_gmt = '2026-12-28 00:00:00';
            public function __construct($props = []) {
                foreach ($props as $k => $v) { $this->$k = $v; }
            }
        }
        class WP_Error {
            public $code;
            public $message;
            public $data;
            public function __construct($code, $message = '', $data = []) {
                $this->code = $code;
                $this->message = $message;
                $this->data = $data;
            }
            public function get_error_code() { return $this->code; }
            public function get_error_message() { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
        class WP_Query {
            public $posts = [];
            public function __construct($args) { $this->posts = get_posts($args); }
        }
        class WP_REST_Request implements ArrayAccess {
            private $params;
            public function __construct($params = []) { $this->params = $params; }
            public function offsetExists($k): bool { return array_key_exists($k, $this->params); }
            #[\ReturnTypeWillChange]
            public function offsetGet($k) { return $this->params[$k] ?? null; }
            public function offsetSet($k, $v): void { $this->params[$k] = $v; }
            public function offsetUnset($k): void { unset($this->params[$k]); }
        }
        $GLOBALS['posts'] = [
            10 => new WP_Post(['ID' => 10, 'post_status' => 'private', 'post_password' => 'vault-priv', 'post_title' => 'Private Locked']),
            11 => new WP_Post(['ID' => 11, 'post_status' => 'publish', 'post_password' => 'vault-pub', 'post_title' => 'Public Locked']),
            12 => new WP_Post(['ID' => 12, 'post_status' => 'private', 'post_password' => '', 'post_title' => 'Private Unshared']),
            13 => new WP_Post(['ID' => 13, 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Public Open']),
        ];
        $GLOBALS['role'] = 'subscriber';
        $GLOBALS['pw_unlocked'] = false;

        function is_wp_error($v) { return $v instanceof WP_Error; }
        function absint($v) { return abs((int) $v); }
        function __($text) { return $text; }
        function is_user_logged_in() { return true; }
        function get_current_user_id() { return $GLOBALS['role'] === 'editor' ? 1 : 3; }
        function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
        function get_post_ancestors($id) { return []; }
        function get_posts($args) { return []; }
        function get_post_meta($id, $key, $single = false) { return ''; }
        function get_permalink($post) { return 'https://demo.invalid/?page_id=' . $post->ID; }
        function get_option($k, $d = '') { return $k === 'date_format' ? 'Y-m-d' : $d; }
        function wp_date($fmt, $ts) { return gmdate($fmt, $ts); }
        function home_url($path = '') { return 'https://demo.invalid' . $path; }
        function admin_url($path = '') { return 'https://demo.invalid/wp-admin/' . $path; }
        function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
        function wp_strip_all_tags($s) { return strip_tags((string) $s); }
        function rest_ensure_response($data) { return ['ok' => true, 'data' => $data]; }
        function get_userdata($id) { return (object) ['display_name' => 'Author']; }
        function is_multisite() { return false; }
        function is_user_member_of_blog($uid) { return true; }
        function wp_mem_tree_is_record($id) { return false; }
        function wp_mem_permissions_record_db_id($post) { return 0; }
        function current_user_can($cap, $post_id = 0) {
            if ($cap === 'read') return true;
            if ($GLOBALS['role'] === 'editor') return true;
            $post = get_post($post_id);
            if ($cap === 'read_post' && $post && $post->post_status === 'publish') return true;
            return false;
        }
        function post_password_required($post) {
            return !empty($post->post_password) && empty($GLOBALS['pw_unlocked']);
        }
        function wp_mem_mcp_register() {}
        function wp_mem_mcp_id($d = '') { return []; }
        function wp_mem_mcp_string($d = '', $e = []) { return []; }
        function wp_mem_mcp_list($i) { return []; }
        function wp_mem_mcp_object($p, $r = []) { return []; }

        require $argv[1];
        require $argv[2];

        $describe = static function ($res) {
            if (is_wp_error($res)) {
                return [
                    'error' => true,
                    'code' => $res->get_error_code(),
                    'message' => $res->get_error_message(),
                    'status' => $res->get_error_data()['status'] ?? null,
                ];
            }
            if (is_bool($res)) {
                return ['error' => false, 'allowed' => $res];
            }
            return ['error' => false, 'passwordProtected' => $res['data']['passwordProtected'] ?? null];
        };

        $out = [];
        foreach ([10 => 'private_locked', 11 => 'public_locked', 12 => 'private_unshared', 999999 => 'missing'] as $id => $label) {
            $out['sub_rest'][$label] = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => $id])));
            $out['sub_mcp'][$label]  = $describe(wp_mem_mcp_pages_can_read_document($id));
        }

        // Subscriber with password cookie unlocked can read published password page, but still not private password page.
        $GLOBALS['pw_unlocked'] = true;
        $out['sub_unlocked_rest_public']  = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => 11])));
        $out['sub_unlocked_mcp_public']   = $describe(wp_mem_mcp_pages_can_read_document(11));
        $out['sub_unlocked_rest_private'] = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => 10])));
        $out['sub_unlocked_mcp_private']  = $describe(wp_mem_mcp_pages_can_read_document(10));

        // Editor with edit_post retains access to private password-protected page.
        $GLOBALS['pw_unlocked'] = false;
        $GLOBALS['role'] = 'editor';
        $out['editor_rest_private'] = $describe(wp_mem_document_rest_get(new WP_REST_Request(['id' => 10])));
        $out['editor_mcp_private']  = $describe(wp_mem_mcp_pages_can_read_document(10));

        echo json_encode($out, JSON_THROW_ON_ERROR);
    `;
    const result = JSON.parse(execFileSync('php', ['-r', php, docFile, abilitiesFile], { encoding: 'utf8' }));
    const expectedDenied = {
        error: true,
        code: 'wp_mem_document_unavailable',
        message: 'This page is not available.',
        status: 403,
    };
    for (const label of ['private_locked', 'public_locked', 'private_unshared', 'missing']) {
        assert.deepEqual(result.sub_rest[label], expectedDenied, `REST mismatch for ${label}`);
        assert.deepEqual(result.sub_mcp[label], expectedDenied, `MCP mismatch for ${label}`);
    }
    assert.deepEqual(result.sub_unlocked_rest_public, { error: false, passwordProtected: true });
    assert.deepEqual(result.sub_unlocked_mcp_public, { error: false, allowed: true });
    assert.deepEqual(result.sub_unlocked_rest_private, expectedDenied);
    assert.deepEqual(result.sub_unlocked_mcp_private, expectedDenied);
    assert.deepEqual(result.editor_rest_private, { error: false, passwordProtected: true });
    assert.deepEqual(result.editor_mcp_private, { error: false, allowed: true });
});

test('#21 document child and sibling retrieval paginates past 50 children and 30 siblings with permission filtering and bounded batches (#580)', () => {
    const docFile = fileURLToPath(new URL('../includes/document.php', import.meta.url));
    const php = `
        define('ABSPATH', '/');
        class WP_Post {
            public $ID = 0;
            public $post_type = 'page';
            public $post_status = 'publish';
            public $post_parent = 0;
            public $post_title = '';
            public $post_content = '';
            public $post_password = '';
            public $menu_order = 0;
            public function __construct($props = []) {
                foreach ($props as $k => $v) { $this->$k = $v; }
            }
        }
        class WP_Query {
            public $posts = [];
            public function __construct($args) {
                $this->posts = get_posts($args);
            }
        }
        $GLOBALS['posts'] = [];
        $GLOBALS['queries'] = [];
        $GLOBALS['records'] = [];
        $GLOBALS['role'] = 'subscriber';

        // Readable parent (1) with:
        // - 35 private children (IDs 101..135, menu_order 1) sorting BEFORE readable children
        // - 55 readable public children (IDs 201..255, menu_order 2)
        // - 1 database record child (ID 301, menu_order 0) that must be excluded
        $GLOBALS['posts'][1] = new WP_Post(['ID' => 1, 'post_status' => 'publish', 'post_title' => 'Readable Parent']);
        for ($i = 1; $i <= 35; $i++) {
            $id = 100 + $i;
            $GLOBALS['posts'][$id] = new WP_Post([
                'ID' => $id, 'post_parent' => 1, 'post_status' => 'private',
                'menu_order' => 1, 'post_title' => sprintf('Hidden %02d', $i),
            ]);
        }
        for ($i = 1; $i <= 55; $i++) {
            $id = 200 + $i;
            $GLOBALS['posts'][$id] = new WP_Post([
                'ID' => $id, 'post_parent' => 1, 'post_status' => 'publish',
                'menu_order' => 2, 'post_title' => sprintf('Child %02d', $i),
            ]);
        }
        $GLOBALS['posts'][301] = new WP_Post([
            'ID' => 301, 'post_parent' => 1, 'post_status' => 'publish',
            'menu_order' => 0, 'post_title' => 'Legacy Record',
        ]);
        $GLOBALS['records'][301] = true;

        // Private parent (2) with 2 public children (401, 402): reader must never see siblings under unreadable parent.
        $GLOBALS['posts'][2] = new WP_Post(['ID' => 2, 'post_status' => 'private', 'post_title' => 'Private Parent']);
        $GLOBALS['posts'][401] = new WP_Post(['ID' => 401, 'post_parent' => 2, 'post_status' => 'publish', 'post_title' => 'Shared Under Private']);
        $GLOBALS['posts'][402] = new WP_Post(['ID' => 402, 'post_parent' => 2, 'post_status' => 'publish', 'post_title' => 'Hidden Sibling']);

        // Multi-batch parent (3) with 265 readable children (IDs 1001..1265) to prove >250 spans batches.
        $GLOBALS['posts'][3] = new WP_Post(['ID' => 3, 'post_status' => 'publish', 'post_title' => 'Large Parent']);
        for ($i = 1; $i <= 265; $i++) {
            $id = 1000 + $i;
            $GLOBALS['posts'][$id] = new WP_Post([
                'ID' => $id, 'post_parent' => 3, 'post_status' => 'publish',
                'menu_order' => $i, 'post_title' => sprintf('Bulk %03d', $i),
            ]);
        }

        // Citing hub (5) links to 201 and 25 co-referenced pages (2001..2025) to verify also_linked stays capped at 20 without dropping siblings.
        $GLOBALS['posts'][5] = new WP_Post(['ID' => 5, 'post_status' => 'publish', 'post_title' => 'Planning Hub']);
        $hub_targets = [201];
        for ($i = 1; $i <= 25; $i++) {
            $id = 2000 + $i;
            $GLOBALS['posts'][$id] = new WP_Post(['ID' => $id, 'post_status' => 'publish', 'post_title' => sprintf('Peer %02d', $i)]);
            $hub_targets[] = $id;
        }
        $GLOBALS['meta'] = [5 => ['_wp_mem_outgoing_links' => $hub_targets]];

        function absint($v) { return abs((int) $v); }
        function __($text) { return $text; }
        function is_user_logged_in() { return true; }
        function get_current_user_id() { return $GLOBALS['role'] === 'editor' ? 1 : 3; }
        function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
        function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][(int) $id][$key] ?? ''; }
        function wp_mem_feature_26_get_visible_backlinks($id) {
            return $id === 201 ? [['id' => 5, 'title' => 'Planning Hub']] : [];
        }
        function home_url($path = '') { return 'https://demo.invalid' . $path; }
        function wp_strip_all_tags($s) { return strip_tags((string) $s); }
        function wp_mem_tree_is_record($id) { return !empty($GLOBALS['records'][(int) $id]); }
        function current_user_can($cap, $post_id = 0) {
            if ($cap === 'read') return true;
            if ($GLOBALS['role'] === 'editor') return true;
            $post = get_post($post_id);
            return $cap === 'read_post' && $post && $post->post_status === 'publish';
        }
        function get_posts($args) {
            $GLOBALS['queries'][] = [
                'post_parent' => $args['post_parent'] ?? null,
                'posts_per_page' => $args['posts_per_page'] ?? null,
                'paged' => $args['paged'] ?? 1,
                'orderby' => $args['orderby'] ?? null,
            ];
            $parent = (int) ($args['post_parent'] ?? 0);
            $matched = array_values(array_filter(
                $GLOBALS['posts'],
                static fn($p) => (int) $p->post_parent === $parent && $p->post_type === 'page'
            ));
            usort($matched, static function ($a, $b) {
                return ($a->menu_order <=> $b->menu_order)
                    ?: strcmp($a->post_title, $b->post_title)
                    ?: ($a->ID <=> $b->ID);
            });
            $per_page = (int) ($args['posts_per_page'] ?? 5);
            if ($per_page < 0) {
                return $matched;
            }
            $paged = max(1, (int) ($args['paged'] ?? 1));
            return array_slice($matched, ($paged - 1) * $per_page, $per_page);
        }

        require $argv[1];

        $sub_children = wp_mem_document_get_children($GLOBALS['posts'][1]);
        $sub_related  = wp_mem_document_get_related_pages($GLOBALS['posts'][201]);

        $queries_before_private_parent = count($GLOBALS['queries']);
        $private_parent_related = wp_mem_document_get_related_pages($GLOBALS['posts'][401]);
        $private_parent_queries = count($GLOBALS['queries']) - $queries_before_private_parent;

        $large_children = wp_mem_document_get_children($GLOBALS['posts'][3]);
        $bounded_iter   = iterator_to_array(wp_mem_document_iter_child_pages(3, 50, 2), false);

        $GLOBALS['role'] = 'editor';
        $ed_children = wp_mem_document_get_children($GLOBALS['posts'][1]);
        $ed_related  = wp_mem_document_get_related_pages($GLOBALS['posts'][201]);

        $by_relation = static function ($items, $rel) {
            return array_values(array_map(
                static fn($r) => $r['id'],
                array_filter($items, static fn($r) => ($r['relation'] ?? '') === $rel)
            ));
        };

        echo json_encode([
            'sub_children_ids' => array_column($sub_children, 'id'),
            'sub_sibling_ids' => $by_relation($sub_related, 'sibling'),
            'sub_also_linked_count' => count($by_relation($sub_related, 'also_linked')),
            'private_parent_related' => $private_parent_related,
            'private_parent_queries' => $private_parent_queries,
            'large_children_count' => count($large_children),
            'large_children_last' => end($large_children)['id'] ?? null,
            'bounded_iter_count' => count($bounded_iter),
            'ed_children_count' => count($ed_children),
            'ed_sibling_count' => count($by_relation($ed_related, 'sibling')),
            'queries' => $GLOBALS['queries'],
        ], JSON_THROW_ON_ERROR);
    `;
    const result = JSON.parse(execFileSync('php', ['-r', php, docFile], { encoding: 'utf8' }));
    const expectedSubChildren = Array.from({ length: 55 }, (_, i) => 201 + i);
    const expectedSubSiblings = Array.from({ length: 54 }, (_, i) => 202 + i);
    assert.deepEqual(result.sub_children_ids, expectedSubChildren);
    assert.deepEqual(result.sub_sibling_ids, expectedSubSiblings);
    assert.equal(result.sub_also_linked_count, 20);
    assert.deepEqual(result.private_parent_related, []);
    assert.equal(result.private_parent_queries, 0);
    assert.equal(result.large_children_count, 265);
    assert.equal(result.large_children_last, 1265);
    assert.equal(result.bounded_iter_count, 100);
    assert.equal(result.ed_children_count, 90);
    assert.equal(result.ed_sibling_count, 89);
    for (const q of result.queries) {
        assert.ok(q.posts_per_page > 0 && q.posts_per_page <= 250, `Unbounded query size: ${JSON.stringify(q)}`);
        assert.deepEqual(q.orderby, { menu_order: 'ASC', title: 'ASC', ID: 'ASC' });
    }
});
