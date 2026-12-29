function compareOperationOrder(a, b) {
    const aMs = typeof a.timestamp === 'string' ? Date.parse(a.timestamp) : Number.NaN;
    const bMs = typeof b.timestamp === 'string' ? Date.parse(b.timestamp) : Number.NaN;

    if (!Number.isNaN(aMs) && !Number.isNaN(bMs) && aMs !== bMs) {
        return aMs - bMs;
    }

    const aTs = String(a.timestamp ?? '');
    const bTs = String(b.timestamp ?? '');
    if (aTs !== bTs) {
        return aTs < bTs ? -1 : 1;
    }

    const aSession = String(a.sessionId ?? '');
    const bSession = String(b.sessionId ?? '');
    if (aSession !== bSession) {
        return aSession < bSession ? -1 : 1;
    }

    const aId = String(a.id ?? '');
    const bId = String(b.id ?? '');
    if (aId !== bId) {
        return aId < bId ? -1 : 1;
    }

    return 0;
}

function transformAtomAgainstCommitted(atom, committed) {
    if (atom.blockId !== committed.blockId) {
        return [atom];
    }

    if (committed.type === 'insert') {
        const pIdx = committed.index;
        const pLen = committed.text.length;
        if (pLen === 0) {
            return [atom];
        }

        if (atom.type === 'insert') {
            if (pIdx < atom.index || (pIdx === atom.index && compareOperationOrder(committed, atom) < 0)) {
                return [{ ...atom, index: atom.index + pLen }];
            }
            return [atom];
        }

        if (atom.type === 'delete') {
            if (atom.length <= 0) {
                return [];
            }
            if (pIdx <= atom.index) {
                return [{ ...atom, index: atom.index + pLen }];
            }
            if (pIdx >= atom.index + atom.length) {
                return [atom];
            }
            // Split around concurrent insertion; order right-to-left so indices stay valid when applied sequentially.
            const leftLength = pIdx - atom.index;
            const rightLength = atom.index + atom.length - pIdx;
            return [
                { ...atom, index: pIdx + pLen, length: rightLength },
                { ...atom, index: atom.index, length: leftLength },
            ];
        }
    }

    if (committed.type === 'delete') {
        const pIdx = committed.index;
        const pLen = committed.length;
        const pEnd = pIdx + pLen;
        if (pLen <= 0) {
            return [atom];
        }

        if (atom.type === 'insert') {
            if (atom.index <= pIdx) {
                return [atom];
            }
            if (atom.index >= pEnd) {
                return [{ ...atom, index: atom.index - pLen }];
            }
            return [{ ...atom, index: pIdx }];
        }

        if (atom.type === 'delete') {
            const oIdx = atom.index;
            const oEnd = oIdx + atom.length;
            if (oEnd <= pIdx) {
                return [atom];
            }
            if (oIdx >= pEnd) {
                return [{ ...atom, index: oIdx - pLen }];
            }

            const overlap = Math.min(oEnd, pEnd) - Math.max(oIdx, pIdx);
            const remaining = atom.length - overlap;
            if (remaining <= 0) {
                return [];
            }
            const nextIndex = oIdx < pIdx ? oIdx : pIdx;
            return [{ ...atom, index: nextIndex, length: remaining }];
        }
    }

    return [atom];
}

function toAtomicOperations(operation) {
    if (!operation || typeof operation !== 'object') {
        throw new TypeError('Each collaborative operation must be an object.');
    }

    const { id, sessionId, timestamp, blockId, type, index } = operation;

    if (typeof blockId !== 'string' || blockId === '') {
        throw new TypeError('Collaborative operation requires a non-empty blockId.');
    }
    if (!Number.isInteger(index) || index < 0) {
        throw new RangeError(`Collaborative operation "${id ?? ''}" has an invalid index: ${index}`);
    }

    if (type === 'insert') {
        if (typeof operation.text !== 'string') {
            throw new TypeError(`Insert operation "${id ?? ''}" requires string text.`);
        }
        return [{ id, sessionId, timestamp, blockId, type: 'insert', index, text: operation.text }];
    }

    if (type === 'delete') {
        if (!Number.isInteger(operation.length) || operation.length < 0) {
            throw new RangeError(`Delete operation "${id ?? ''}" requires a non-negative integer length.`);
        }
        return [{ id, sessionId, timestamp, blockId, type: 'delete', index, length: operation.length }];
    }

    if (type === 'replace') {
        if (!Number.isInteger(operation.length) || operation.length < 0) {
            throw new RangeError(`Replace operation "${id ?? ''}" requires a non-negative integer length.`);
        }
        if (typeof operation.text !== 'string') {
            throw new TypeError(`Replace operation "${id ?? ''}" requires string text.`);
        }
        const atoms = [];
        if (operation.length > 0) {
            atoms.push({ id, sessionId, timestamp, blockId, type: 'delete', index, length: operation.length });
        }
        if (operation.text.length > 0) {
            atoms.push({ id, sessionId, timestamp, blockId, type: 'insert', index, text: operation.text });
        }
        return atoms;
    }

    throw new TypeError(`Unsupported collaborative operation type: ${String(type)}`);
}

/**
 * Transform an incoming collaborative operation against a sequence of already-committed atomic operations.
 */
export function transformCollaborativeOperation(operation, committedAtoms) {
    let atoms = toAtomicOperations(operation);
    const history = Array.isArray(committedAtoms) ? committedAtoms : [];

    for (const committed of history) {
        const nextAtoms = [];
        for (const atom of atoms) {
            nextAtoms.push(...transformAtomAgainstCommitted(atom, committed));
        }
        atoms = nextAtoms;
    }

    return atoms;
}

function applyAtomToBlock(block, atom) {
    if (atom.type === 'insert') {
        if (atom.index < 0 || atom.index > block.text.length) {
            throw new RangeError(
                `Insert index ${atom.index} out of bounds for block "${block.id}" (length ${block.text.length}).`,
            );
        }
        block.text = block.text.slice(0, atom.index) + atom.text + block.text.slice(atom.index);
        return;
    }

    if (atom.type === 'delete') {
        if (atom.index < 0 || atom.index + atom.length > block.text.length) {
            throw new RangeError(
                `Delete range [${atom.index}, ${atom.index + atom.length}) out of bounds for block "${block.id}" (length ${block.text.length}).`,
            );
        }
        block.text = block.text.slice(0, atom.index) + block.text.slice(atom.index + atom.length);
    }
}

/**
 * Merge concurrent and replayed offline block-text operations using Operational Transformation.
 */
export function mergeCollaborativeEdits(input) {
    if (!input || typeof input !== 'object') {
        throw new TypeError('mergeCollaborativeEdits requires an input object.');
    }

    const { baseRevision, blocks, operations, acknowledgedOperationIds = [] } = input;

    if (!Number.isInteger(baseRevision) || baseRevision < 0) {
        throw new RangeError('baseRevision must be a non-negative integer.');
    }
    if (!Array.isArray(blocks)) {
        throw new TypeError('blocks must be an array.');
    }
    if (!Array.isArray(operations)) {
        throw new TypeError('operations must be an array.');
    }

    const nextBlocks = blocks.map((block) => {
        if (!block || typeof block.id !== 'string' || typeof block.text !== 'string') {
            throw new TypeError('Each block must have string id and text fields.');
        }
        return { ...block };
    });

    const blockMap = new Map(nextBlocks.map((block) => [block.id, block]));
    const seenIds = new Set(Array.isArray(acknowledgedOperationIds) ? acknowledgedOperationIds : []);
    const committedHistory = [];
    const appliedOperationIds = [];
    let revision = baseRevision;

    for (const operation of operations) {
        if (!operation || typeof operation !== 'object') {
            throw new TypeError('Each operation must be an object.');
        }

        if (operation.id != null && seenIds.has(operation.id)) {
            continue;
        }

        const opBaseRevision = operation.baseRevision ?? baseRevision;
        if (!Number.isInteger(opBaseRevision) || opBaseRevision < baseRevision || opBaseRevision > revision) {
            throw new RangeError(
                `Operation "${operation.id ?? ''}" has baseRevision ${opBaseRevision} outside valid window [${baseRevision}, ${revision}].`,
            );
        }

        const targetBlock = blockMap.get(operation.blockId);
        if (!targetBlock) {
            throw new Error(`Unknown blockId "${operation.blockId}" in operation "${operation.id ?? ''}".`);
        }

        const missedAtoms = [];
        for (let i = opBaseRevision - baseRevision; i < committedHistory.length; i += 1) {
            missedAtoms.push(...committedHistory[i]);
        }

        const transformedAtoms = transformCollaborativeOperation(operation, missedAtoms);
        for (const atom of transformedAtoms) {
            applyAtomToBlock(targetBlock, atom);
        }

        committedHistory.push(transformedAtoms);
        revision += 1;

        if (operation.id != null) {
            seenIds.add(operation.id);
            appliedOperationIds.push(operation.id);
        }
    }

    return {
        revision,
        blocks: nextBlocks,
        appliedOperationIds,
    };
}

const INLINE_FORMAT_TAGS = new Set([
    'strong',
    'b',
    'em',
    'i',
    'a',
    'code',
    's',
    'del',
    'ins',
    'u',
    'sub',
    'sup',
    'mark',
    'kbd',
    'small',
    'abbr',
    'cite',
    'q',
    'span',
    'time',
]);

const INLINE_FORMAT_LABELS = {
    strong: 'bold',
    b: 'bold',
    em: 'italic',
    i: 'italic',
    a: 'link',
    code: 'code',
    s: 'strikethrough',
    del: 'strikethrough',
    ins: 'inserted',
    u: 'underline',
    sub: 'subscript',
    sup: 'superscript',
    mark: 'highlight',
    kbd: 'keyboard',
    small: 'small',
    abbr: 'abbreviation',
    cite: 'citation',
    q: 'quote',
    span: 'styled text',
    time: 'date',
};

const NAMED_HTML_ENTITIES = {
    amp: '&',
    lt: '<',
    gt: '>',
    quot: '"',
    apos: "'",
    nbsp: '\u00A0',
    ndash: '\u2013',
    mdash: '\u2014',
    lsquo: '\u2018',
    rsquo: '\u2019',
    ldquo: '\u201C',
    rdquo: '\u201D',
    hellip: '\u2026',
    copy: '\u00A9',
    reg: '\u00AE',
    trade: '\u2122',
};

function decodeHtmlEntities(raw) {
    return String(raw).replace(/&(?:#(\d+)|#x([0-9a-fA-F]+)|([a-zA-Z]+));/g, (match, dec, hex, named) => {
        if (dec !== undefined) {
            const code = Number.parseInt(dec, 10);
            if (code >= 0 && code <= 0x10ffff && !(code >= 0xd800 && code <= 0xdfff)) {
                return String.fromCodePoint(code);
            }
            return match;
        }
        if (hex !== undefined) {
            const code = Number.parseInt(hex, 16);
            if (code >= 0 && code <= 0x10ffff && !(code >= 0xd800 && code <= 0xdfff)) {
                return String.fromCodePoint(code);
            }
            return match;
        }
        if (named && Object.hasOwn(NAMED_HTML_ENTITIES, named)) {
            return NAMED_HTML_ENTITIES[named];
        }
        return match;
    });
}

function escapeInlineText(text, convertNewlines = true) {
    const escaped = String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/\[/g, '&#91;')
        .replace(/\]/g, '&#93;');
    return convertNewlines ? escaped.replace(/\n/g, '<br>') : escaped;
}

function isWordCharacter(char) {
    return Boolean(char && /[\p{L}\p{N}_]/u.test(char));
}

function isWordContinuation(text) {
    return Boolean(text && /^[\p{L}\p{N}_-]+$/u.test(text));
}

function scanHtmlTagEnd(html, start) {
    let quote = '';
    for (let i = start + 1; i < html.length; i += 1) {
        const ch = html[i];
        if (quote) {
            if (ch === quote) quote = '';
            continue;
        }
        if (ch === '"' || ch === "'") {
            quote = ch;
            continue;
        }
        if (ch === '<') {
            return -1;
        }
        if (ch === '>') {
            return i;
        }
    }
    return -1;
}

/**
 * Parse an inline HTML fragment into plain text and formatting spans.
 * Rejects unsafe or non-inline elements, comments, and unbalanced markup.
 */
export function parseFormattedInlineHtml(html) {
    if (typeof html !== 'string') {
        return { supported: false, reason: 'Inline HTML must be a string.' };
    }

    let text = '';
    const stack = [];
    const spans = [];
    const formatSet = new Set();
    let order = 0;
    let pos = 0;

    while (pos < html.length) {
        const lt = html.indexOf('<', pos);
        if (lt === -1) {
            text += decodeHtmlEntities(html.slice(pos));
            break;
        }
        if (lt > pos) {
            text += decodeHtmlEntities(html.slice(pos, lt));
        }
        if (html.startsWith('<!--', lt)) {
            return { supported: false, reason: 'Contains inline HTML comments.' };
        }
        const gt = scanHtmlTagEnd(html, lt);
        if (gt === -1) {
            return { supported: false, reason: 'Contains malformed inline HTML.' };
        }
        const rawTag = html.slice(lt, gt + 1);
        pos = gt + 1;

        const closeMatch = /^<\/([a-zA-Z][a-zA-Z0-9]*)\s*>$/.exec(rawTag);
        if (closeMatch) {
            const closeName = closeMatch[1].toLowerCase();
            if (!stack.length || stack[stack.length - 1].tag !== closeName) {
                return { supported: false, reason: 'Contains unbalanced inline HTML tags.' };
            }
            const opened = stack.pop();
            opened.end = text.length;
            opened.closeTag = rawTag;
            if (opened.end > opened.start) {
                spans.push(opened);
                if (INLINE_FORMAT_LABELS[opened.tag]) {
                    formatSet.add(INLINE_FORMAT_LABELS[opened.tag]);
                }
            }
            continue;
        }

        const openMatch = /^<([a-zA-Z][a-zA-Z0-9]*)((?:\s[\s\S]*?)?)(\/?)>$/.exec(rawTag);
        if (!openMatch) {
            return { supported: false, reason: 'Contains unsupported inline HTML syntax.' };
        }
        const tag = openMatch[1].toLowerCase();
        const selfClosing = openMatch[3] === '/';
        if (tag === 'br') {
            text += '\n';
            continue;
        }
        if (selfClosing || !INLINE_FORMAT_TAGS.has(tag)) {
            return { supported: false, reason: `Contains unsupported inline <${tag}> markup.` };
        }
        stack.push({
            tag,
            openTag: rawTag,
            closeTag: `</${openMatch[1]}>`,
            start: text.length,
            end: text.length,
            order: order++,
        });
    }

    if (stack.length > 0) {
        return { supported: false, reason: 'Contains unclosed inline HTML tags.' };
    }

    spans.sort((a, b) => a.order - b.order);
    return {
        supported: true,
        text,
        spans,
        formats: Array.from(formatSet),
    };
}

function trimCodePointDiff(before, after, baseOffset) {
    if (before === after) {
        return [];
    }
    const a = Array.from(before);
    const b = Array.from(after);
    let start = 0;
    let end = 0;
    while (start < a.length && start < b.length && a[start] === b[start]) start += 1;
    while (end < Math.min(a.length, b.length) - start && a[a.length - 1 - end] === b[b.length - 1 - end]) end += 1;

    const index = baseOffset + a.slice(0, start).join('').length;
    const removed = a.slice(start, a.length - end).join('');
    const inserted = b.slice(start, b.length - end).join('');
    if (!removed.length && !inserted.length) {
        return [];
    }
    if (!removed.length) {
        return [{ type: 'insert', index, text: inserted }];
    }
    if (!inserted.length) {
        return [{ type: 'delete', index, length: removed.length }];
    }
    return [{ type: 'replace', index, length: removed.length, text: inserted }];
}

function tokenizeForDiff(text) {
    const tokens = [];
    const regex = /[\p{L}\p{N}]+|\s+|[^\p{L}\p{N}\s]/gu;
    let match = regex.exec(text);
    while (match !== null) {
        tokens.push({ value: match[0], offset: match.index });
        match = regex.exec(text);
    }
    return tokens;
}

/**
 * Compute minimal token-aware collaborative edit operations from `before` to `after`
 * in UTF-16 offsets (aligned to full Unicode code point boundaries).
 */
export function diffCollaborativeText(before, after, meta = /** @type {any} */ ({})) {
    if (typeof before !== 'string' || typeof after !== 'string') {
        throw new TypeError('diffCollaborativeText requires string inputs.');
    }
    if (before === after) {
        return [];
    }

    const a = Array.from(before);
    const b = Array.from(after);
    let pre = 0;
    let suf = 0;
    while (pre < a.length && pre < b.length && a[pre] === b[pre]) pre += 1;
    while (suf < Math.min(a.length, b.length) - pre && a[a.length - 1 - suf] === b[b.length - 1 - suf]) suf += 1;

    const baseOffset = a.slice(0, pre).join('').length;
    const aMid = a.slice(pre, a.length - suf).join('');
    const bMid = b.slice(pre, b.length - suf).join('');

    let rawOps;
    if (!aMid.length) {
        rawOps = [{ type: 'insert', index: baseOffset, text: bMid }];
    } else if (!bMid.length) {
        rawOps = [{ type: 'delete', index: baseOffset, length: aMid.length }];
    } else {
        const aTokens = tokenizeForDiff(aMid);
        const bTokens = tokenizeForDiff(bMid);
        const m = aTokens.length;
        const n = bTokens.length;
        if (m * n > 160000) {
            rawOps = [{ type: 'replace', index: baseOffset, length: aMid.length, text: bMid }];
        } else {
            const width = n + 1;
            const dp = new Uint32Array((m + 1) * width);
            for (let i = m - 1; i >= 0; i -= 1) {
                for (let j = n - 1; j >= 0; j -= 1) {
                    if (aTokens[i].value === bTokens[j].value) {
                        dp[i * width + j] = dp[(i + 1) * width + (j + 1)] + 1;
                    } else {
                        const down = dp[(i + 1) * width + j];
                        const right = dp[i * width + (j + 1)];
                        dp[i * width + j] = down >= right ? down : right;
                    }
                }
            }

            rawOps = [];
            let i = 0;
            let j = 0;
            while (i < m || j < n) {
                if (i < m && j < n && aTokens[i].value === bTokens[j].value) {
                    i += 1;
                    j += 1;
                    continue;
                }
                const startI = i;
                const startJ = j;
                while (i < m || j < n) {
                    if (i < m && j < n && aTokens[i].value === bTokens[j].value) {
                        break;
                    }
                    if (i < m && (j === n || dp[(i + 1) * width + j] >= dp[i * width + (j + 1)])) {
                        i += 1;
                    } else {
                        j += 1;
                    }
                }
                const chunkOffset =
                    baseOffset + (startI < m ? aTokens[startI].offset : aMid.length);
                const removed = aTokens
                    .slice(startI, i)
                    .map((t) => t.value)
                    .join('');
                const inserted = bTokens
                    .slice(startJ, j)
                    .map((t) => t.value)
                    .join('');
                rawOps.push(...trimCodePointDiff(removed, inserted, chunkOffset));
            }
        }
    }

    const baseId = meta.id ? String(meta.id) : '';
    return rawOps.map((op, idx) => ({
        ...meta,
        ...(baseId ? { id: rawOps.length === 1 ? baseId : `${baseId}:${idx}` } : {}),
        ...op,
    }));
}

function editStartsAfterSpan(opStart, spanEnd) {
    return opStart >= spanEnd;
}

function replacementSpansBeyondBothBoundaries(opStart, opEnd, spanStart, spanEnd) {
    return opStart <= spanStart && opEnd >= spanEnd;
}

function transformSpansForEdit(spans, currentText, edit) {
    const opStart = edit.index;
    const delLen = edit.length ?? 0;
    const opEnd = opStart + delLen;
    const insertText = edit.text ?? '';
    const insLen = insertText.length;
    const delta = insLen - delLen;

    const prevChars = opStart > 0 ? Array.from(currentText.slice(0, opStart)) : [];
    const prevChar = prevChars.length ? prevChars[prevChars.length - 1] : '';
    const canExtendWord = delLen === 0 && isWordCharacter(prevChar) && isWordContinuation(insertText);

    // Track whether enclosing spans at a shared end boundary extended so inner
    // spans never outgrow an enclosing link or outer formatting tag.
    const nextSpans = [];
    const parentExtended = new Map();

    for (const span of spans) {
        const s = span.start;
        const e = span.end;
        let nextStart = s;
        let nextEnd = e;
        let extendedAtEnd = false;

        if (delLen === 0) {
            if (opStart < s || opStart === s) {
                nextStart = s + insLen;
                nextEnd = e + insLen;
            } else if (opStart > s && opStart < e) {
                nextEnd = e + insLen;
            } else if (opStart === e) {
                let blockedByOuter = false;
                for (const [outer, didExtend] of parentExtended.entries()) {
                    if (outer.start <= s && outer.end === e && !didExtend) {
                        blockedByOuter = true;
                        break;
                    }
                }
                if (!blockedByOuter && canExtendWord && span.tag !== 'a') {
                    nextEnd = e + insLen;
                    extendedAtEnd = true;
                }
            }
        } else if (opEnd <= s) {
            nextStart = s + delta;
            nextEnd = e + delta;
        } else if (editStartsAfterSpan(opStart, e)) {
            nextStart = s;
            nextEnd = e;
        } else if (opStart >= s && opEnd <= e) {
            nextStart = s;
            nextEnd = e + delta;
        } else if (replacementSpansBeyondBothBoundaries(opStart, opEnd, s, e)) {
            nextStart = opStart + insLen;
            nextEnd = nextStart;
        } else if (opStart < s && opEnd > s && opEnd < e) {
            nextStart = opStart + insLen;
            nextEnd = e + delta;
        } else if (opStart > s && opStart < e && opEnd > e) {
            nextStart = s;
            nextEnd = opStart;
        }

        parentExtended.set(span, extendedAtEnd);
        if (nextEnd > nextStart) {
            nextSpans.push({ ...span, start: nextStart, end: nextEnd });
        }
    }

    return nextSpans;
}

function serializeInlineSpans(text, spans, convertNewlines = true) {
    const clean = spans
        .map((span) => ({
            ...span,
            start: Math.max(0, Math.min(text.length, span.start)),
            end: Math.max(0, Math.min(text.length, span.end)),
        }))
        .filter((span) => span.end > span.start)
        .sort((a, b) => a.start - b.start || b.end - a.end || a.order - b.order);

    const root = { start: 0, end: text.length, openTag: '', closeTag: '', children: [] };
    const stack = [root];

    for (const span of clean) {
        while (stack.length > 1 && stack[stack.length - 1].end <= span.start) {
            stack.pop();
        }
        const parent = stack[stack.length - 1];
        const clampedEnd = Math.min(span.end, parent.end);
        if (clampedEnd <= span.start) {
            continue;
        }
        const node = {
            start: span.start,
            end: clampedEnd,
            openTag: span.openTag,
            closeTag: span.closeTag,
            children: [],
        };
        parent.children.push(node);
        stack.push(node);
    }

    const render = (node) => {
        let out = '';
        let cursor = node.start;
        for (const child of node.children) {
            if (child.start > cursor) {
                out += escapeInlineText(text.slice(cursor, child.start), convertNewlines);
            }
            out += child.openTag + render(child) + child.closeTag;
            cursor = child.end;
        }
        if (node.end > cursor) {
            out += escapeInlineText(text.slice(cursor, node.end), convertNewlines);
        }
        return out;
    };

    return render(root);
}

/**
 * Project a plain-text update onto an inline HTML fragment while preserving
 * formatting spans around edits. Returns null if the base HTML is unsupported.
 */
export function applyFormattedTextUpdate(baseHtml, nextText, { convertNewlines = true } = /** @type {any} */ ({})) {
    const parsed = parseFormattedInlineHtml(baseHtml);
    if (!parsed.supported) {
        return null;
    }
    if (parsed.text === nextText) {
        return baseHtml;
    }
    const ops = diffCollaborativeText(parsed.text, nextText);
    let currentText = parsed.text;
    let spans = parsed.spans;
    let shift = 0;

    for (const op of ops) {
        const index = op.index + shift;
        const length = op.length ?? 0;
        const text = op.text ?? '';
        spans = transformSpansForEdit(spans, currentText, { index, length, text });
        currentText = currentText.slice(0, index) + text + currentText.slice(index + length);
        shift += text.length - length;
    }

    return serializeInlineSpans(currentText, spans, convertNewlines);
}

function rangesOverlap(aStart, aLen, bStart, bLen) {
    return aLen > 0 && bLen > 0 && aStart < bStart + bLen && bStart < aStart + aLen;
}

function combineBlockEdits(atoms) {
    const edits = [];
    for (let i = 0; i < atoms.length; i += 1) {
        const current = atoms[i];
        const next = atoms[i + 1];
        if (
            current.type === 'delete' &&
            next &&
            next.type === 'insert' &&
            current.index === next.index &&
            current.blockId === next.blockId
        ) {
            edits.push({ index: current.index, length: current.length, text: next.text });
            i += 1;
            continue;
        }
        if (current.type === 'delete') {
            edits.push({ index: current.index, length: current.length, text: '' });
        } else if (current.type === 'insert') {
            edits.push({ index: current.index, length: 0, text: current.text });
        }
    }
    return edits;
}

/**
 * Merge concurrent and replayed offline operations across structured blocks
 * (including inline-formatted paragraphs and independent list items), preserving
 * inline formatting spans and surfacing conflicting overlapping replacements.
 */
export function mergeFormattedCollaborativeEdits(input) {
    if (!input || typeof input !== 'object') {
        throw new TypeError('mergeFormattedCollaborativeEdits requires an input object.');
    }

    const {
        baseRevision,
        blocks,
        operations,
        acknowledgedOperationIds = [],
        detectConflicts = true,
    } = input;

    if (!Number.isInteger(baseRevision) || baseRevision < 0) {
        throw new RangeError('baseRevision must be a non-negative integer.');
    }
    if (!Array.isArray(blocks)) {
        throw new TypeError('blocks must be an array.');
    }
    if (!Array.isArray(operations)) {
        throw new TypeError('operations must be an array.');
    }

    const workingBlocks = blocks.map((block) => {
        if (!block || typeof block.id !== 'string') {
            throw new TypeError('Each block must have a string id.');
        }
        if (typeof block.html === 'string') {
            const parsed = parseFormattedInlineHtml(block.html);
            if (!parsed.supported) {
                throw new Error(`Unsupported inline HTML in block "${block.id}": ${parsed.reason}`);
            }
            return {
                ...block,
                text: parsed.text,
                spans: parsed.spans,
                hasHtml: true,
            };
        }
        if (typeof block.text !== 'string') {
            throw new TypeError('Each block must provide string html or text.');
        }
        return {
            ...block,
            text: block.text,
            spans: [],
            hasHtml: false,
        };
    });

    const blockMap = new Map(workingBlocks.map((block) => [block.id, block]));
    const seenIds = new Set(Array.isArray(acknowledgedOperationIds) ? acknowledgedOperationIds : []);
    const committedHistory = [];
    const appliedOperationIds = [];
    const conflicts = [];
    let revision = baseRevision;

    for (const operation of operations) {
        if (!operation || typeof operation !== 'object') {
            throw new TypeError('Each operation must be an object.');
        }
        if (operation.id != null && seenIds.has(operation.id)) {
            continue;
        }

        const opBaseRevision = operation.baseRevision ?? baseRevision;
        if (!Number.isInteger(opBaseRevision) || opBaseRevision < baseRevision || opBaseRevision > revision) {
            throw new RangeError(
                `Operation "${operation.id ?? ''}" has baseRevision ${opBaseRevision} outside valid window [${baseRevision}, ${revision}].`,
            );
        }

        const targetBlock = blockMap.get(operation.blockId);
        if (!targetBlock) {
            throw new Error(`Unknown blockId "${operation.blockId}" in operation "${operation.id ?? ''}".`);
        }

        let atoms = toAtomicOperations(operation);
        let conflicted = false;

        for (let i = opBaseRevision - baseRevision; i < committedHistory.length; i += 1) {
            const committedAtoms = committedHistory[i];
            if (detectConflicts) {
                for (const atom of atoms) {
                    if (atom.type !== 'delete' || atom.length <= 0) continue;
                    for (const committed of committedAtoms) {
                        if (
                            committed.blockId === atom.blockId &&
                            committed.type === 'delete' &&
                            rangesOverlap(atom.index, atom.length, committed.index, committed.length)
                        ) {
                            conflicted = true;
                            break;
                        }
                    }
                    if (conflicted) break;
                }
            }
            if (conflicted) break;

            for (const committed of committedAtoms) {
                const nextAtoms = [];
                for (const atom of atoms) {
                    nextAtoms.push(...transformAtomAgainstCommitted(atom, committed));
                }
                atoms = nextAtoms;
            }
        }

        if (conflicted) {
            conflicts.push({
                operationId: operation.id ?? null,
                blockId: operation.blockId,
                reason: 'overlapping_edit',
            });
            continue;
        }

        const edits = combineBlockEdits(atoms);
        for (const edit of edits) {
            if (targetBlock.hasHtml) {
                targetBlock.spans = transformSpansForEdit(targetBlock.spans, targetBlock.text, edit);
            }
            if (edit.length > 0) {
                applyAtomToBlock(targetBlock, {
                    blockId: targetBlock.id,
                    type: 'delete',
                    index: edit.index,
                    length: edit.length,
                });
            }
            if (edit.text.length > 0) {
                applyAtomToBlock(targetBlock, {
                    blockId: targetBlock.id,
                    type: 'insert',
                    index: edit.index,
                    text: edit.text,
                });
            }
        }

        committedHistory.push(atoms);
        revision += 1;
        if (operation.id != null) {
            seenIds.add(operation.id);
            appliedOperationIds.push(operation.id);
        }
    }

    return {
        revision,
        blocks: workingBlocks.map((block) => {
            const out = {
                id: block.id,
                text: block.text,
            };
            if (block.kind !== undefined) {
                out.kind = block.kind;
            }
            if (block.hasHtml) {
                out.html = serializeInlineSpans(block.text, block.spans);
                out.formats = Array.from(
                    new Set(block.spans.map((s) => INLINE_FORMAT_LABELS[s.tag]).filter(Boolean)),
                );
            }
            return out;
        }),
        appliedOperationIds,
        conflicts,
    };
}
