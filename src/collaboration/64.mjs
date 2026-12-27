const EDITORIAL_ROLES = new Set(['editor', 'administrator', 'admin']);

function canAccessAnchoredNotes(viewerRole) {
    return typeof viewerRole === 'string' && EDITORIAL_ROLES.has(viewerRole.trim().toLowerCase());
}

function applyRangeEdit(range, edit) {
    if (range.orphaned || !edit || typeof edit !== 'object') {
        return range;
    }

    if (edit.type === 'insert') {
        if (!Number.isInteger(edit.index) || edit.index < 0 || typeof edit.text !== 'string') {
            return range;
        }
        const delta = edit.text.length;
        if (delta === 0) {
            return range;
        }
        if (edit.index <= range.start) {
            return { ...range, start: range.start + delta, end: range.end + delta };
        }
        if (edit.index < range.end) {
            return { ...range, end: range.end + delta, modifiedInside: true };
        }
        return range;
    }

    if (edit.type === 'delete') {
        if (!Number.isInteger(edit.index) || edit.index < 0 || !Number.isInteger(edit.length) || edit.length < 0) {
            return range;
        }
        if (edit.length === 0) {
            return range;
        }
        const delStart = edit.index;
        const delEnd = delStart + edit.length;

        let nextStart = range.start;
        let nextEnd = range.end;
        let modifiedInside = range.modifiedInside;

        if (delEnd <= range.start) {
            nextStart -= edit.length;
            nextEnd -= edit.length;
        } else if (delStart < range.end) {
            modifiedInside = true;
            if (delStart < range.start) {
                nextStart = delStart;
            }
            if (delEnd < range.end) {
                nextEnd -= edit.length;
            } else {
                nextEnd = delStart;
            }
        }

        if (nextStart >= nextEnd) {
            return { start: null, end: null, orphaned: true, modifiedInside: true };
        }

        return { start: nextStart, end: nextEnd, orphaned: false, modifiedInside };
    }

    if (edit.type === 'replace') {
        const afterDelete = applyRangeEdit(range, {
            type: 'delete',
            index: edit.index,
            length: edit.length,
        });
        return applyRangeEdit(afterDelete, {
            type: 'insert',
            index: edit.index,
            text: edit.text,
        });
    }

    return range;
}

/**
 * Resolve text-anchored editorial notes for a block after subsequent text edits.
 * Readers receive no editorial notes; deleted or mismatched anchors become orphaned.
 */
export function resolveAnchoredNotes(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { viewerRole = 'reader', block, editsSinceAnchor = [], notes = [] } = input;

    if (!canAccessAnchoredNotes(viewerRole) || !block || typeof block.text !== 'string') {
        return [];
    }

    const edits = Array.isArray(editsSinceAnchor) ? editsSinceAnchor : [];
    const noteList = Array.isArray(notes) ? notes : [];
    const resolved = [];

    for (const note of noteList) {
        if (!note || note.blockId !== block.id) {
            continue;
        }

        const validInitialOffsets =
            Number.isInteger(note.start) &&
            Number.isInteger(note.end) &&
            note.start >= 0 &&
            note.end > note.start;

        let range = validInitialOffsets
            ? { start: note.start, end: note.end, orphaned: false, modifiedInside: false }
            : { start: null, end: null, orphaned: true, modifiedInside: false };

        for (const edit of edits) {
            if (edit && edit.blockId != null && edit.blockId !== block.id) {
                continue;
            }
            range = applyRangeEdit(range, edit);
            if (range.orphaned) {
                break;
            }
        }

        let isAnchored =
            !range.orphaned &&
            range.start >= 0 &&
            range.end <= block.text.length &&
            range.start < range.end;

        let selectedText = isAnchored ? block.text.slice(range.start, range.end) : null;

        if (isAnchored && typeof note.quote === 'string' && note.quote.length > 0 && selectedText !== note.quote) {
            if (!range.modifiedInside) {
                isAnchored = false;
                selectedText = null;
            }
        }

        resolved.push({
            id: note.id,
            blockId: note.blockId,
            status: isAnchored ? 'anchored' : 'orphaned',
            start: isAnchored ? range.start : null,
            end: isAnchored ? range.end : null,
            selectedText: isAnchored ? selectedText : null,
            authorId: note.authorId,
            body: note.body,
        });
    }

    return resolved;
}

const DEFAULT_ANCHOR_CONTEXT_LENGTH = 64;
const WORD_CHAR_RE = /[\p{L}\p{N}_]/u;

function normalizeQuoteWhitespace(value) {
    return String(value ?? '')
        .replace(/[\s\u00A0]+/g, ' ')
        .trim();
}

function normalizeAnchorContext(value, side, maxLength = DEFAULT_ANCHOR_CONTEXT_LENGTH) {
    const collapsed = String(value ?? '').replace(/[\s\u00A0]+/g, ' ');
    const limit = Number.isInteger(maxLength) && maxLength > 0 ? maxLength : DEFAULT_ANCHOR_CONTEXT_LENGTH;
    if (side === 'prefix') {
        const trimmed = collapsed.replace(/^ +/, '');
        return trimmed.length > limit ? trimmed.slice(trimmed.length - limit) : trimmed;
    }
    const trimmed = collapsed.replace(/ +$/, '');
    return trimmed.length > limit ? trimmed.slice(0, limit) : trimmed;
}

function normalizeTypographicChar(ch) {
    if (ch === '\u2018' || ch === '\u2019') return "'";
    if (ch === '\u201C' || ch === '\u201D') return '"';
    return ch;
}

function buildNormalizedProjection(text) {
    let norm = '';
    const mapStart = [];
    const mapEnd = [];
    let i = 0;

    while (i < text.length) {
        const ch = text[i];
        if (/[\s\u00A0]/.test(ch)) {
            const start = i;
            while (i < text.length && /[\s\u00A0]/.test(text[i])) {
                i += 1;
            }
            norm += ' ';
            mapStart.push(start);
            mapEnd.push(i);
            continue;
        }
        norm += normalizeTypographicChar(ch);
        mapStart.push(i);
        mapEnd.push(i + 1);
        i += 1;
    }

    return { norm, mapStart, mapEnd };
}

function findExactOccurrences(text, quote) {
    const matches = [];
    let offset = 0;
    while (offset <= text.length - quote.length) {
        const index = text.indexOf(quote, offset);
        if (index === -1) {
            break;
        }
        matches.push({ start: index, end: index + quote.length });
        offset = index + 1;
    }
    return matches;
}

function findNormalizedOccurrences(text, quote) {
    const normalizedQuote = normalizeQuoteWhitespace(quote)
        .replace(/[\u2018\u2019]/g, "'")
        .replace(/[\u201C\u201D]/g, '"');
    if (!normalizedQuote) {
        return [];
    }
    const { norm, mapStart, mapEnd } = buildNormalizedProjection(text);
    const matches = [];
    let offset = 0;
    while (offset <= norm.length - normalizedQuote.length) {
        const index = norm.indexOf(normalizedQuote, offset);
        if (index === -1) {
            break;
        }
        const rawStart = mapStart[index];
        const rawEnd = mapEnd[index + normalizedQuote.length - 1];
        matches.push({ start: rawStart, end: rawEnd });
        offset = index + 1;
    }
    return matches;
}

function boundaryAwareCommonSuffixScore(candidate, anchorPrefix, contextLimit) {
    const maxLen = Math.min(candidate.length, anchorPrefix.length);
    let len = 0;
    while (len < maxLen && candidate[candidate.length - 1 - len] === anchorPrefix[anchorPrefix.length - 1 - len]) {
        len += 1;
    }
    if (len === 0) {
        return 0;
    }

    let common = anchorPrefix.slice(anchorPrefix.length - len);
    const cHasWordBefore = candidate.length - len > 0 && WORD_CHAR_RE.test(candidate[candidate.length - len - 1]);
    const aHasWordBefore =
        anchorPrefix.length - len > 0 && WORD_CHAR_RE.test(anchorPrefix[anchorPrefix.length - len - 1]);

    if (WORD_CHAR_RE.test(common[0]) && cHasWordBefore && (aHasWordBefore || len < contextLimit)) {
        common = common.replace(/^[\p{L}\p{N}_]+/u, '');
    }

    return /\S/.test(common) ? common.length : 0;
}

function boundaryAwareCommonPrefixScore(candidate, anchorSuffix, contextLimit) {
    const maxLen = Math.min(candidate.length, anchorSuffix.length);
    let len = 0;
    while (len < maxLen && candidate[len] === anchorSuffix[len]) {
        len += 1;
    }
    if (len === 0) {
        return 0;
    }

    let common = anchorSuffix.slice(0, len);
    const cHasWordAfter = candidate.length > len && WORD_CHAR_RE.test(candidate[len]);
    const aHasWordAfter = anchorSuffix.length > len && WORD_CHAR_RE.test(anchorSuffix[len]);

    if (WORD_CHAR_RE.test(common[common.length - 1]) && cHasWordAfter && (aHasWordAfter || len < contextLimit)) {
        common = common.replace(/[\p{L}\p{N}_]+$/u, '');
    }

    return /\S/.test(common) ? common.length : 0;
}

function scoreContextCandidate(text, start, end, anchorPrefix, anchorSuffix, contextLimit) {
    const normAnchorPrefix = normalizeAnchorContext(anchorPrefix, 'prefix', contextLimit)
        .replace(/[\u2018\u2019]/g, "'")
        .replace(/[\u201C\u201D]/g, '"');
    const normAnchorSuffix = normalizeAnchorContext(anchorSuffix, 'suffix', contextLimit)
        .replace(/[\u2018\u2019]/g, "'")
        .replace(/[\u201C\u201D]/g, '"');

    let prefixScore = 0;
    if (normAnchorPrefix) {
        const beforeWindow = text.slice(Math.max(0, start - contextLimit * 2), start);
        const normBefore = normalizeAnchorContext(beforeWindow, 'prefix', contextLimit * 2)
            .replace(/[\u2018\u2019]/g, "'")
            .replace(/[\u201C\u201D]/g, '"');
        prefixScore = boundaryAwareCommonSuffixScore(normBefore, normAnchorPrefix, contextLimit);
        if (!normAnchorPrefix.endsWith(' ') && normBefore.endsWith(' ')) {
            prefixScore = Math.max(
                prefixScore,
                boundaryAwareCommonSuffixScore(normBefore.replace(/ +$/, ''), normAnchorPrefix, contextLimit)
            );
        }
    }

    let suffixScore = 0;
    if (normAnchorSuffix) {
        const afterWindow = text.slice(end, Math.min(text.length, end + contextLimit * 2));
        const normAfter = normalizeAnchorContext(afterWindow, 'suffix', contextLimit * 2)
            .replace(/[\u2018\u2019]/g, "'")
            .replace(/[\u201C\u201D]/g, '"');
        suffixScore = boundaryAwareCommonPrefixScore(normAfter, normAnchorSuffix, contextLimit);
        if (!normAnchorSuffix.startsWith(' ') && normAfter.startsWith(' ')) {
            suffixScore = Math.max(
                suffixScore,
                boundaryAwareCommonPrefixScore(normAfter.replace(/^ +/, ''), normAnchorSuffix, contextLimit)
            );
        }
    }

    return prefixScore + suffixScore;
}

/**
 * Capture a text-quote anchor with bounded surrounding context from a selection range.
 *
 * @param {{ text?: string, start?: number, end?: number, blockId?: string, contextLength?: number }} input
 * @returns {{ quote: string, prefix: string, suffix: string, blockId: string } | null}
 */
export function captureQuoteAnchor(input) {
    if (!input || typeof input !== 'object' || typeof input.text !== 'string') {
        return null;
    }

    const { text, blockId = '', contextLength = DEFAULT_ANCHOR_CONTEXT_LENGTH } = input;
    let start = Number.isInteger(input.start) ? Math.max(0, Math.min(input.start, text.length)) : 0;
    let end = Number.isInteger(input.end) ? Math.max(0, Math.min(input.end, text.length)) : 0;

    if (end < start) {
        [start, end] = [end, start];
    }

    while (start < end && /[\s\u00A0]/.test(text[start])) {
        start += 1;
    }
    while (end > start && /[\s\u00A0]/.test(text[end - 1])) {
        end -= 1;
    }

    if (start >= end) {
        return null;
    }

    const quote = normalizeQuoteWhitespace(text.slice(start, end));
    if (!quote) {
        return null;
    }

    const limit = Number.isInteger(contextLength) && contextLength > 0 ? contextLength : DEFAULT_ANCHOR_CONTEXT_LENGTH;
    const rawPrefix = text.slice(Math.max(0, start - limit * 2), start);
    const rawSuffix = text.slice(end, Math.min(text.length, end + limit * 2));

    return {
        quote,
        prefix: normalizeAnchorContext(rawPrefix, 'prefix', limit),
        suffix: normalizeAnchorContext(rawSuffix, 'suffix', limit),
        blockId: typeof blockId === 'string' ? blockId : '',
    };
}

/**
 * Resolve a saved quote anchor against up-to-date document text.
 * Disambiguates repeated quotes with bounded prefix/suffix context and marks
 * genuinely ambiguous or missing quotes safely without guessing unrelated text.
 *
 * @param {{ text?: string, anchor?: { quote?: string, prefix?: string, suffix?: string } | null, contextLength?: number }} input
 * @returns {{ status: 'anchored' | 'ambiguous' | 'orphaned', start: number | null, end: number | null, selectedText: string | null, matchCount: number, orphaned: boolean, ambiguous: boolean }}
 */
export function resolveQuoteAnchor(input) {
    /** @type {{ status: 'anchored' | 'ambiguous' | 'orphaned', start: number | null, end: number | null, selectedText: string | null, matchCount: number, orphaned: boolean, ambiguous: boolean }} */
    const empty = {
        status: 'orphaned',
        start: null,
        end: null,
        selectedText: null,
        matchCount: 0,
        orphaned: true,
        ambiguous: false,
    };

    if (!input || typeof input !== 'object' || typeof input.text !== 'string' || !input.anchor || typeof input.anchor !== 'object') {
        return empty;
    }

    const quote = normalizeQuoteWhitespace(input.anchor.quote);
    if (!quote) {
        return empty;
    }

    const text = input.text;
    let matches = findExactOccurrences(text, quote);
    if (matches.length === 0) {
        matches = findNormalizedOccurrences(text, quote);
    }

    if (matches.length === 0) {
        return empty;
    }

    if (matches.length === 1) {
        const [{ start, end }] = matches;
        return {
            status: 'anchored',
            start,
            end,
            selectedText: text.slice(start, end),
            matchCount: 1,
            orphaned: false,
            ambiguous: false,
        };
    }

    const limit =
        Number.isInteger(input.contextLength) && input.contextLength > 0
            ? input.contextLength
            : DEFAULT_ANCHOR_CONTEXT_LENGTH;
    const prefix = typeof input.anchor.prefix === 'string' ? input.anchor.prefix : '';
    const suffix = typeof input.anchor.suffix === 'string' ? input.anchor.suffix : '';

    let bestScore = 0;
    let bestMatches = [];

    for (const candidate of matches) {
        const score = scoreContextCandidate(text, candidate.start, candidate.end, prefix, suffix, limit);
        if (score > bestScore) {
            bestScore = score;
            bestMatches = [candidate];
        } else if (score === bestScore && score > 0) {
            bestMatches.push(candidate);
        }
    }

    if (bestScore > 0 && bestMatches.length === 1) {
        const [{ start, end }] = bestMatches;
        return {
            status: 'anchored',
            start,
            end,
            selectedText: text.slice(start, end),
            matchCount: matches.length,
            orphaned: false,
            ambiguous: false,
        };
    }

    return {
        status: 'ambiguous',
        start: null,
        end: null,
        selectedText: null,
        matchCount: matches.length,
        orphaned: false,
        ambiguous: true,
    };
}

/**
 * Determine the safe navigation action or status label to display inside a note's quote.
 * Fails closed for non-editors and preserves native "Show in editor" in edit view.
 *
 * @param {{ view?: string, canEdit?: boolean, anchor?: { quote?: string, blockId?: string, orphaned?: boolean, ambiguous?: boolean } | null, liveResolution?: { status?: string } | null }} input
 * @returns {{ kind: 'reader' | 'editor' | 'ambiguous' | 'orphaned' | 'none', label: string, ariaLabel: string } | null}
 */
export function describeAnchorAction(input) {
    if (!input || typeof input !== 'object' || !input.canEdit || !input.anchor || !input.anchor.quote) {
        return null;
    }

    const { view = 'read', anchor, liveResolution = null } = input;
    const quote = normalizeQuoteWhitespace(anchor.quote);
    if (!quote) {
        return null;
    }

    const liveStatus = liveResolution && typeof liveResolution === 'object' ? liveResolution.status : null;

    if (anchor.orphaned || (view === 'read' && liveStatus === 'orphaned')) {
        return {
            kind: 'orphaned',
            label: ' (text changed)',
            ariaLabel: '',
        };
    }

    if (view === 'edit') {
        if (anchor.blockId) {
            return {
                kind: 'editor',
                label: 'Show in editor',
                ariaLabel: 'Show in editor',
            };
        }
        if (anchor.ambiguous) {
            return {
                kind: 'ambiguous',
                label: ' (multiple matches)',
                ariaLabel: '',
            };
        }
        return {
            kind: 'none',
            label: '',
            ariaLabel: '',
        };
    }

    if (anchor.ambiguous || liveStatus === 'ambiguous') {
        return {
            kind: 'ambiguous',
            label: ' (multiple matches)',
            ariaLabel: '',
        };
    }

    if (liveStatus === 'anchored') {
        const shortQuote = quote.length > 80 ? quote.slice(0, 77) + '…' : quote;
        return {
            kind: 'reader',
            label: 'Show in page',
            ariaLabel: `Show in page: “${shortQuote}”`,
        };
    }

    return {
        kind: 'orphaned',
        label: ' (text changed)',
        ariaLabel: '',
    };
}
