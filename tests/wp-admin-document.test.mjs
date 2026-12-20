import assert from 'node:assert/strict';
import { test } from 'node:test';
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
