import { isSafeColorValue } from '../admin/document.mjs';

const SUPPORTED_MARKS = new Set(['bold', 'italic', 'highlight', 'link', 'code']);
const SAFE_LINK_PROTOCOLS = new Set(['http:', 'https:', 'mailto:', 'tel:']);
const PALETTE_SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

function isSafeHighlightColor(value) {
    if (typeof value !== 'string' || !value.trim()) return false;
    return isSafeColorValue(value.trim());
}

function isSafePaletteSlug(value) {
    return typeof value === 'string' && PALETTE_SLUG_RE.test(value.trim());
}

const MARK_ORDER = {
    link: 1,
    highlight: 2,
    bold: 3,
    italic: 4,
    code: 5,
};

function escapeHtml(text) {
    return String(text ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function escapeAttr(value) {
    return escapeHtml(value).replace(/"/g, '&quot;');
}

function decodeHtml(value) {
    const entities = {
        '&amp;': '&',
        '&lt;': '<',
        '&gt;': '>',
        '&quot;': '"',
        '&#39;': "'",
        '&#x27;': "'",
        '&apos;': "'",
        '&nbsp;': ' ',
    };
    return String(value ?? '').replace(
        /&(?:amp|lt|gt|quot|apos|nbsp|#39|#x27|#(\d+)|#x([0-9a-fA-F]+));/g,
        (match, dec, hex) => {
            if (dec) {
                return String.fromCodePoint(Number.parseInt(dec, 10));
            }
            if (hex) {
                return String.fromCodePoint(Number.parseInt(hex, 16));
            }
            return entities[match] ?? match;
        },
    );
}

function isSafeLinkUrl(rawHref) {
    if (typeof rawHref !== 'string') {
        return false;
    }
    const trimmed = rawHref.trim();
    if (!trimmed) {
        return false;
    }
    // Reject ASCII control characters that browsers strip when parsing schemes.
    for (let i = 0; i < trimmed.length; i += 1) {
        if (trimmed.charCodeAt(i) <= 0x1f) {
            return false;
        }
    }
    if (trimmed.startsWith('\\') || /^[/\\]{2}/.test(trimmed)) {
        return false;
    }
    if (
        trimmed.startsWith('#') ||
        trimmed.startsWith('?') ||
        trimmed.startsWith('./') ||
        trimmed.startsWith('../') ||
        trimmed.startsWith('/')
    ) {
        return true;
    }
    try {
        const parsed = new URL(trimmed);
        const protocol = parsed.protocol.toLowerCase();
        if (!SAFE_LINK_PROTOCOLS.has(protocol)) {
            return false;
        }
        if ((protocol === 'http:' || protocol === 'https:') && !/^https?:\/\/[^/\\]/i.test(trimmed)) {
            return false;
        }
        return true;
    } catch {
        return false;
    }
}

function openingTag(mark) {
    switch (mark.type) {
        case 'bold':
            return '<strong>';
        case 'italic':
            return '<em>';
        case 'highlight': {
            const attrs = [];
            const classes = [];
            const styles = [];
            if (mark.textColorSlug) {
                classes.push('has-inline-color', `has-${mark.textColorSlug}-color`);
            }
            if (mark.backgroundColor) {
                styles.push(`background-color:${mark.backgroundColor}`);
            } else if (mark.textColor || mark.textColorSlug) {
                styles.push('background-color:rgba(0, 0, 0, 0)');
            }
            if (mark.textColor) {
                styles.push(`color:${mark.textColor}`);
            }
            if (classes.length) {
                attrs.push(`class="${escapeAttr(classes.join(' '))}"`);
            }
            if (styles.length) {
                attrs.push(`style="${escapeAttr(styles.join(';'))}"`);
            }
            if (mark.color) {
                attrs.push(`data-color="${escapeAttr(mark.color)}"`);
            }
            return attrs.length ? `<mark ${attrs.join(' ')}>` : '<mark>';
        }
        case 'link':
            return `<a href="${escapeAttr(mark.href)}">`;
        case 'code':
            return '<code>';
        default:
            return '';
    }
}

function closingTag(mark) {
    switch (mark.type) {
        case 'bold':
            return '</strong>';
        case 'italic':
            return '</em>';
        case 'highlight':
            return '</mark>';
        case 'link':
            return '</a>';
        case 'code':
            return '</code>';
        default:
            return '';
    }
}

function renderInlineHtml(text, marks) {
    if (!marks.length) {
        return escapeHtml(text);
    }

    const boundarySet = new Set([0, text.length]);
    for (const mark of marks) {
        boundarySet.add(mark.start);
        boundarySet.add(mark.end);
    }
    const boundaries = Array.from(boundarySet).sort((a, b) => a - b);

    let html = '';
    for (let i = 0; i < boundaries.length - 1; i += 1) {
        const segStart = boundaries[i];
        const segEnd = boundaries[i + 1];
        if (segEnd <= segStart) {
            continue;
        }

        const active = marks
            .filter((mark) => mark.start <= segStart && mark.end >= segEnd)
            .sort((a, b) => (MARK_ORDER[a.type] ?? 99) - (MARK_ORDER[b.type] ?? 99));

        const slice = escapeHtml(text.slice(segStart, segEnd));
        const prefix = active.map(openingTag).join('');
        const suffix = [...active].reverse().map(closingTag).join('');
        html += `${prefix}${slice}${suffix}`;
    }

    return html;
}

function normalizeMark(op) {
    const base = {
        type: op.type,
        start: op.start,
        end: op.end,
    };
    if (op.type === 'highlight') {
        if (op.color !== undefined) base.color = op.color.trim();
        if (op.backgroundColor !== undefined) base.backgroundColor = op.backgroundColor.trim();
        if (op.textColor !== undefined) base.textColor = op.textColor.trim();
        if (op.textColorSlug !== undefined) base.textColorSlug = op.textColorSlug.trim();
    }
    if (op.type === 'link') {
        base.href = op.href.trim();
    }
    return base;
}

function sortMarks(marks) {
    return [...marks].sort((a, b) => {
        if (a.start !== b.start) {
            return a.start - b.start;
        }
        if (a.end !== b.end) {
            return a.end - b.end;
        }
        return (MARK_ORDER[a.type] ?? 99) - (MARK_ORDER[b.type] ?? 99);
    });
}

/**
 * Apply inline formatting operations (bold, italic, highlight, link, code)
 * to ranges of a paragraph, rejecting unsafe links or invalid ranges atomically.
 */
export function applyInlineFormats({ text = '', marks = [], operations = [] } = {}) {
    const existingMarks = sortMarks(structuredClone(marks));
    const stagedMarks = structuredClone(existingMarks);

    for (const op of operations) {
        if (!op || !SUPPORTED_MARKS.has(op.type)) {
            return {
                ok: false,
                error: 'unsupported_format',
                text,
                html: renderInlineHtml(text, existingMarks),
                marks: existingMarks,
            };
        }

        if (
            !Number.isInteger(op.start) ||
            !Number.isInteger(op.end) ||
            op.start < 0 ||
            op.end > text.length ||
            op.start >= op.end
        ) {
            return {
                ok: false,
                error: 'invalid_range',
                text,
                html: renderInlineHtml(text, existingMarks),
                marks: existingMarks,
            };
        }

        if (op.type === 'link' && !isSafeLinkUrl(op.href)) {
            return {
                ok: false,
                error: 'invalid_link_url',
                text,
                html: renderInlineHtml(text, existingMarks),
                marks: existingMarks,
            };
        }

        if (op.type === 'highlight') {
            if (op.color !== undefined && !isSafeHighlightColor(op.color)) {
                return {
                    ok: false,
                    error: 'invalid_color',
                    text,
                    html: renderInlineHtml(text, existingMarks),
                    marks: existingMarks,
                };
            }
            if (op.backgroundColor !== undefined && !isSafeHighlightColor(op.backgroundColor)) {
                return {
                    ok: false,
                    error: 'invalid_color',
                    text,
                    html: renderInlineHtml(text, existingMarks),
                    marks: existingMarks,
                };
            }
            if (op.textColor !== undefined && !isSafeHighlightColor(op.textColor)) {
                return {
                    ok: false,
                    error: 'invalid_color',
                    text,
                    html: renderInlineHtml(text, existingMarks),
                    marks: existingMarks,
                };
            }
            if (op.textColorSlug !== undefined && !isSafePaletteSlug(op.textColorSlug)) {
                return {
                    ok: false,
                    error: 'invalid_color',
                    text,
                    html: renderInlineHtml(text, existingMarks),
                    marks: existingMarks,
                };
            }
        }

        const normalized = normalizeMark(op);
        const duplicateIdx = stagedMarks.findIndex(
            (existing) =>
                existing.type === normalized.type &&
                existing.start === normalized.start &&
                existing.end === normalized.end,
        );
        if (duplicateIdx !== -1) {
            stagedMarks[duplicateIdx] = normalized;
        } else {
            stagedMarks.push(normalized);
        }
    }

    const finalMarks = sortMarks(stagedMarks);
    return {
        ok: true,
        error: null,
        text,
        html: renderInlineHtml(text, finalMarks),
        marks: finalMarks,
    };
}

function parseAttributes(attrString) {
    const attrs = {};
    const attrPattern = /([a-zA-Z0-9:-]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+))/g;
    let match;
    while ((match = attrPattern.exec(attrString)) !== null) {
        const name = match[1].toLowerCase();
        const rawValue = match[2] ?? match[3] ?? match[4] ?? '';
        attrs[name] = decodeHtml(rawValue);
    }
    return attrs;
}

/**
 * Parse inline-formatted paragraph HTML back into plain text and range-based marks.
 */
export function parseInlineParagraph({ html = '' } = {}) {
    const source = String(html ?? '');
    const tokenPattern = /(<\/?[a-zA-Z][a-zA-Z0-9]*(?:\s[^>]*)?\/?>)/g;
    const parts = source.split(tokenPattern);

    let text = '';
    const stack = [];
    const marks = [];

    for (const part of parts) {
        if (!part) {
            continue;
        }
        if (!part.startsWith('<')) {
            text += decodeHtml(part);
            continue;
        }

        const closingMatch = part.match(/^<\/([a-zA-Z][a-zA-Z0-9]*)\s*>$/);
        if (closingMatch) {
            const tag = closingMatch[1].toLowerCase();
            for (let i = stack.length - 1; i >= 0; i -= 1) {
                if (stack[i].tag === tag) {
                    const entry = stack.splice(i, 1)[0];
                    entry.mark.end = text.length;
                    if (entry.mark.end > entry.mark.start) {
                        marks.push(entry.mark);
                    }
                    break;
                }
            }
            continue;
        }

        const openMatch = part.match(/^<([a-zA-Z][a-zA-Z0-9]*)(\s[^>]*)?(\/)?>$/);
        if (!openMatch || openMatch[3]) {
            continue;
        }

        const tag = openMatch[1].toLowerCase();
        const attrs = parseAttributes(openMatch[2] ?? '');

        let mark = null;
        if (tag === 'strong' || tag === 'b') {
            mark = { type: 'bold', start: text.length, end: text.length };
        } else if (tag === 'em' || tag === 'i') {
            mark = { type: 'italic', start: text.length, end: text.length };
        } else if (tag === 'mark') {
            mark = { type: 'highlight', start: text.length, end: text.length };
            if (attrs['data-color']) {
                mark.color = attrs['data-color'];
            }
            if (attrs.style) {
                for (const decl of attrs.style.split(';')) {
                    const colon = decl.indexOf(':');
                    if (colon === -1) continue;
                    const prop = decl.slice(0, colon).trim().toLowerCase();
                    const val = decl.slice(colon + 1).trim();
                    if (prop === 'background-color' && val !== 'rgba(0, 0, 0, 0)' && isSafeHighlightColor(val)) {
                        mark.backgroundColor = val;
                    } else if (prop === 'color' && isSafeHighlightColor(val)) {
                        mark.textColor = val;
                    }
                }
            }
            if (attrs.class) {
                for (const cls of attrs.class.split(/\s+/)) {
                    const m = cls.match(/^has-([a-z0-9-]+)-color$/);
                    if (m && cls !== 'has-inline-color' && cls !== 'has-text-color') {
                        mark.textColorSlug = m[1];
                    }
                }
            }
        } else if (tag === 'a') {
            mark = { type: 'link', start: text.length, end: text.length, href: attrs.href ?? '' };
        } else if (tag === 'code') {
            mark = { type: 'code', start: text.length, end: text.length };
        }

        if (mark) {
            stack.push({ tag, mark });
        }
    }

    return {
        text,
        marks: sortMarks(marks),
    };
}
