import { captureQuoteAnchor, resolveQuoteAnchor } from '../collaboration/64.mjs';

const EXCLUDED_SELECTOR = '[data-wp-mem-embed-db], .wp-mem-backlinks, button, input, textarea, select, script, style';
const BLOCK_SELECTOR = 'p, div, li, h1, h2, h3, h4, h5, h6, blockquote, pre, tr, td, th, dt, dd, figcaption, section, article, aside, header, footer';

function closestBlock(node, root) {
    const el = node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    const block = el?.closest?.(BLOCK_SELECTOR);
    return block && root.contains(block) && block !== root ? block : root;
}

/**
 * Walk visible document text nodes inside a reading-view root and map each node
 * to offsets in a unified block-separated text string.
 *
 * @param {Element | null | undefined} root
 * @returns {{ text: string, segments: Array<{ node: Text, start: number, end: number }> }}
 */
export function collectDocumentText(root) {
    if (!root || !root.ownerDocument) {
        return { text: '', segments: [] };
    }

    const doc = root.ownerDocument;
    const walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
        acceptNode: (node) => {
            const textNode = /** @type {Text} */ (node);
            if (!textNode.data || textNode.parentElement?.closest(EXCLUDED_SELECTOR)) {
                return NodeFilter.FILTER_REJECT;
            }
            return NodeFilter.FILTER_ACCEPT;
        },
    });

    const segments = [];
    let text = '';
    let prevBlock = null;

    while (walker.nextNode()) {
        const node = /** @type {Text} */ (walker.currentNode);
        const block = closestBlock(node, root);
        if (prevBlock && block !== prevBlock && text && !/\s$/.test(text) && !/^\s/.test(node.data)) {
            text += '\n';
        }
        const start = text.length;
        text += node.data;
        segments.push({ node, start, end: text.length });
        prevBlock = block;
    }

    return { text, segments };
}

function resolveBoundaryOffset(segments, container, offset, isEnd) {
    if (!segments.length || !container) {
        return null;
    }

    if (container.nodeType === Node.TEXT_NODE) {
        const match = segments.find((seg) => seg.node === container);
        if (!match) {
            return null;
        }
        return match.start + Math.max(0, Math.min(offset, container.data.length));
    }

    if (container.nodeType !== Node.ELEMENT_NODE) {
        return null;
    }

    const children = container.childNodes;
    if (offset < children.length) {
        const refNode = children[offset];
        if (!isEnd) {
            for (const seg of segments) {
                if (seg.node === refNode || refNode.contains(seg.node)) {
                    return seg.start;
                }
                const pos = refNode.compareDocumentPosition(seg.node);
                if (pos & Node.DOCUMENT_POSITION_FOLLOWING) {
                    return seg.start;
                }
            }
            return segments[segments.length - 1].end;
        }

        let lastBefore = null;
        for (const seg of segments) {
            if (seg.node === refNode || refNode.contains(seg.node)) {
                break;
            }
            const pos = refNode.compareDocumentPosition(seg.node);
            if (pos & Node.DOCUMENT_POSITION_PRECEDING) {
                lastBefore = seg.end;
            }
        }
        return lastBefore;
    }

    if (!isEnd) {
        for (const seg of segments) {
            const pos = container.compareDocumentPosition(seg.node);
            if ((pos & Node.DOCUMENT_POSITION_FOLLOWING) && !(pos & Node.DOCUMENT_POSITION_CONTAINED_BY)) {
                return seg.start;
            }
        }
        return null;
    }

    let lastInside = null;
    for (const seg of segments) {
        if (container.contains(seg.node)) {
            lastInside = seg.end;
        } else {
            const pos = container.compareDocumentPosition(seg.node);
            if (pos & Node.DOCUMENT_POSITION_PRECEDING) {
                lastInside = seg.end;
            }
        }
    }
    return lastInside;
}

/**
 * Capture a reading-view quote anchor with bounded surrounding context from the
 * active browser Selection inside `.wm-doc-body`.
 *
 * @param {Element | null | undefined} root
 * @param {Selection | null | undefined} selection
 * @returns {{ quote: string, prefix: string, suffix: string, blockId: string } | null}
 */
export function captureDomSelectionAnchor(root, selection) {
    if (!root || !selection || selection.isCollapsed || selection.rangeCount === 0) {
        return null;
    }

    const range = selection.getRangeAt(0);
    if (!root.contains(range.startContainer) || !root.contains(range.endContainer)) {
        return null;
    }

    const startEl =
        range.startContainer.nodeType === Node.TEXT_NODE
            ? range.startContainer.parentElement
            : range.startContainer.nodeType === Node.ELEMENT_NODE
              ? /** @type {Element} */ (range.startContainer)
              : null;
    const endEl =
        range.endContainer.nodeType === Node.TEXT_NODE
            ? range.endContainer.parentElement
            : range.endContainer.nodeType === Node.ELEMENT_NODE
              ? /** @type {Element} */ (range.endContainer)
              : null;
    if (startEl?.closest?.(EXCLUDED_SELECTOR) || endEl?.closest?.(EXCLUDED_SELECTOR)) {
        return null;
    }

    const { text, segments } = collectDocumentText(root);
    const start = resolveBoundaryOffset(segments, range.startContainer, range.startOffset, false);
    const end = resolveBoundaryOffset(segments, range.endContainer, range.endOffset, true);
    if (start === null || end === null || end <= start) {
        return null;
    }

    return captureQuoteAnchor({ text, start, end, blockId: '' });
}

/**
 * Resolve a saved quote anchor against the live DOM text inside `.wm-doc-body`.
 *
 * @param {Element | null | undefined} root
 * @param {{ quote?: string, prefix?: string, suffix?: string } | null | undefined} anchor
 */
export function resolveAnchorInElement(root, anchor) {
    const docMap = collectDocumentText(root);
    return {
        ...docMap,
        resolution: resolveQuoteAnchor({ text: docMap.text, anchor }),
    };
}

function createRangeForOffsets(doc, segments, start, end) {
    let startSeg = null;
    let endSeg = null;

    for (const seg of segments) {
        if (!startSeg && start >= seg.start && start < seg.end) {
            startSeg = seg;
        }
        if (end > seg.start && end <= seg.end) {
            endSeg = seg;
            break;
        }
    }

    if (!startSeg || !endSeg) {
        return null;
    }

    const range = doc.createRange();
    range.setStart(startSeg.node, start - startSeg.start);
    range.setEnd(endSeg.node, end - endSeg.start);
    return range;
}

function scrollRangeIntoView(range, root) {
    const startEl =
        range.startContainer.nodeType === Node.TEXT_NODE ? range.startContainer.parentElement : range.startContainer;
    if (startEl && typeof startEl.scrollIntoView === 'function') {
        startEl.scrollIntoView({ block: 'center', inline: 'nearest' });
    }

    const scroller = root?.closest?.('#wm-content');
    if (scroller && typeof range.getBoundingClientRect === 'function') {
        const rangeRect = range.getBoundingClientRect();
        const scrollerRect = scroller.getBoundingClientRect();
        if (rangeRect.height > 0 && scrollerRect.height > 0) {
            const outside = rangeRect.top < scrollerRect.top || rangeRect.bottom > scrollerRect.bottom;
            if (outside) {
                const delta = rangeRect.top - scrollerRect.top - (scrollerRect.height - rangeRect.height) / 2;
                scroller.scrollTop += delta;
            }
        }
    }
}

/**
 * Locate, scroll into view, and select an anchored quote in the live reading DOM.
 * Never selects unrelated or ambiguous text.
 *
 * @param {Element | null | undefined} root
 * @param {{ quote?: string, prefix?: string, suffix?: string } | null | undefined} anchor
 */
export function selectAnchorInElement(root, anchor) {
    const { resolution, segments } = resolveAnchorInElement(root, anchor);
    if (resolution.status !== 'anchored' || !root?.ownerDocument) {
        return resolution;
    }

    const doc = root.ownerDocument;
    const range = createRangeForOffsets(doc, segments, resolution.start, resolution.end);
    if (!range) {
        return {
            status: 'orphaned',
            start: null,
            end: null,
            selectedText: null,
            matchCount: 0,
            orphaned: true,
            ambiguous: false,
        };
    }

    scrollRangeIntoView(range, root);

    const view = doc.defaultView;
    const selection = view?.getSelection?.();
    if (selection) {
        selection.removeAllRanges();
        selection.addRange(range);
    }

    /** @type {any} */ (view)?.wp?.a11y?.speak?.(`Selected quoted text: ${anchor.quote}`, 'polite');
    return resolution;
}
