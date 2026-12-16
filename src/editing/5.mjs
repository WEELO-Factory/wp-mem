const CALLOUT_TONE_ICONS = {
    info: 'info',
    warning: 'alert',
    success: 'check',
    danger: 'alert',
    error: 'alert',
    neutral: 'note',
};

const ENTITY_REPLACEMENTS = {
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&#39;': "'",
    '&#x27;': "'",
    '&apos;': "'",
    '&nbsp;': ' ',
};

function decodeEntities(value) {
    return String(value ?? '').replace(
        /&(?:amp|lt|gt|quot|apos|nbsp|#39|#x27|#(\d+)|#x([0-9a-fA-F]+));/g,
        (match, dec, hex) => {
            if (dec) {
                return String.fromCodePoint(Number.parseInt(dec, 10));
            }
            if (hex) {
                return String.fromCodePoint(Number.parseInt(hex, 16));
            }
            return ENTITY_REPLACEMENTS[match] ?? match;
        },
    );
}

function stripMarkup(html) {
    return decodeEntities(String(html ?? '').replace(/<[^>]*>/g, '')).trim();
}

function defaultIconForTone(tone) {
    return CALLOUT_TONE_ICONS[tone] ?? tone ?? 'info';
}

function normalizeAddedBlock(addition, assignedId) {
    const id = addition.id ?? assignedId;
    switch (addition.type) {
        case 'heading':
            return {
                id,
                type: 'heading',
                level: Number.isInteger(addition.level) ? addition.level : 2,
                text: addition.text ?? '',
            };
        case 'paragraph':
            return {
                id,
                type: 'paragraph',
                text: addition.text ?? '',
            };
        case 'list':
            return {
                id,
                type: 'list',
                ordered: Boolean(addition.ordered),
                items: Array.isArray(addition.items) ? structuredClone(addition.items) : [],
            };
        case 'toggle':
            return {
                id,
                type: 'toggle',
                summary: addition.summary ?? '',
                body: addition.body ?? '',
                open: Boolean(addition.open),
            };
        case 'quote':
            return {
                id,
                type: 'quote',
                text: addition.text ?? '',
                citation: addition.citation ?? '',
            };
        case 'divider':
            return {
                id,
                type: 'divider',
            };
        case 'callout': {
            const tone = addition.tone ?? 'info';
            return {
                id,
                type: 'callout',
                tone,
                icon: addition.icon ?? defaultIconForTone(tone),
                text: addition.text ?? '',
            };
        }
        case 'checklist': {
            const items = Array.isArray(addition.items)
                ? addition.items.map((item, idx) =>
                      typeof item === 'string'
                          ? { id: `t${idx + 1}`, text: item, checked: false }
                          : {
                                id: item.id ?? `t${idx + 1}`,
                                text: item.text ?? '',
                                checked: Boolean(item.checked),
                            },
                  )
                : [];
            return {
                id,
                type: 'checklist',
                items,
            };
        }
        default:
            return {
                id,
                ...structuredClone(addition),
            };
    }
}

/**
 * Append structured blocks to an existing document, assigning sequential IDs
 * and consistent default properties per block type.
 */
export function buildBlockDocument({ existingBlocks = [], nextBlockNumber, additions = [] } = {}) {
    const documentBlocks = structuredClone(existingBlocks);
    let blockCounter = Number.isInteger(nextBlockNumber)
        ? nextBlockNumber
        : documentBlocks.length + 1;

    for (const addition of additions) {
        const assignedId = `b${blockCounter}`;
        if (!addition.id) {
            blockCounter += 1;
        }
        documentBlocks.push(normalizeAddedBlock(addition, assignedId));
    }

    return documentBlocks;
}

/**
 * Toggle a single checklist item's checked state without modifying neighboring
 * items, item text, or adjacent blocks.
 */
export function toggleChecklistItem({ blocks = [], blockId, itemId } = {}) {
    return structuredClone(blocks).map((block) => {
        if (block.id !== blockId || block.type !== 'checklist' || !Array.isArray(block.items)) {
            return block;
        }
        return {
            ...block,
            items: block.items.map((item) =>
                item.id === itemId ? { ...item, checked: !item.checked } : item,
            ),
        };
    });
}

function scanBlockTokens(markup) {
    const tokens = [];
    const len = markup.length;
    let pos = 0;

    while (pos < len) {
        const start = markup.indexOf('<!--', pos);
        if (start === -1) {
            break;
        }

        const headerMatch = markup
            .slice(start)
            .match(/^<!--\s+(\/)?wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)/);
        if (!headerMatch) {
            pos = start + 4;
            continue;
        }

        const isClosing = Boolean(headerMatch[1]);
        const name = headerMatch[2];
        let cursor = start + headerMatch[0].length;

        while (cursor < len && /\s/.test(markup[cursor])) {
            cursor += 1;
        }

        let attrs = {};
        if (!isClosing && markup[cursor] === '{') {
            const jsonStart = cursor;
            let depth = 0;
            let inString = false;
            let escaped = false;
            while (cursor < len) {
                const ch = markup[cursor];
                if (inString) {
                    if (escaped) {
                        escaped = false;
                    } else if (ch === '\\') {
                        escaped = true;
                    } else if (ch === '"') {
                        inString = false;
                    }
                } else if (ch === '"') {
                    inString = true;
                } else if (ch === '{') {
                    depth += 1;
                } else if (ch === '}') {
                    depth -= 1;
                    if (depth === 0) {
                        cursor += 1;
                        break;
                    }
                }
                cursor += 1;
            }
            const rawJson = markup.slice(jsonStart, cursor);
            try {
                attrs = JSON.parse(rawJson);
            } catch {
                attrs = {};
            }
            while (cursor < len && /\s/.test(markup[cursor])) {
                cursor += 1;
            }
        }

        let isSelfClosing = false;
        if (!isClosing && markup.slice(cursor, cursor + 4) === '/-->') {
            isSelfClosing = true;
            cursor += 4;
        } else if (markup.slice(cursor, cursor + 3) === '-->') {
            cursor += 3;
        } else {
            pos = start + 4;
            continue;
        }

        tokens.push({
            start,
            end: cursor,
            name,
            attrs,
            isClosing,
            isSelfClosing,
        });
        pos = cursor;
    }

    return tokens;
}

function parseSerializedBlocks(markup) {
    const tokens = scanBlockTokens(markup);
    const root = [];
    const stack = [];

    for (const token of tokens) {
        if (token.isSelfClosing) {
            const node = {
                name: token.name,
                attrs: token.attrs,
                innerHtml: '',
                innerBlocks: [],
            };
            if (stack.length > 0) {
                stack[stack.length - 1].node.innerBlocks.push(node);
            } else {
                root.push(node);
            }
        } else if (!token.isClosing) {
            const node = {
                name: token.name,
                attrs: token.attrs,
                innerHtml: '',
                innerBlocks: [],
            };
            stack.push({ node, contentStart: token.end });
        } else {
            for (let i = stack.length - 1; i >= 0; i -= 1) {
                if (stack[i].node.name === token.name) {
                    const entry = stack.splice(i)[0];
                    entry.node.innerHtml = markup.slice(entry.contentStart, token.start);
                    if (stack.length > 0) {
                        stack[stack.length - 1].node.innerBlocks.push(entry.node);
                    } else {
                        root.push(entry.node);
                    }
                    break;
                }
            }
        }
    }

    return root;
}

function toStructuredBlock(rawBlock, editable) {
    const name = rawBlock.name.startsWith('core/') ? rawBlock.name.slice(5) : rawBlock.name;
    const attrs = rawBlock.attrs ?? {};

    if (name === 'wp-mem/checklist' || name === 'checklist') {
        let items = [];
        if (Array.isArray(attrs.items)) {
            items = attrs.items.map((item) => {
                const entry = {
                    text: item.text ?? '',
                    checked: Boolean(item.checked),
                };
                if (item.id !== undefined) {
                    entry.id = item.id;
                }
                return entry;
            });
        } else if (rawBlock.innerHtml) {
            const liPattern = /<li\b[^>]*>([\s\S]*?)<\/li>/gi;
            let liMatch;
            while ((liMatch = liPattern.exec(rawBlock.innerHtml)) !== null) {
                const liContent = liMatch[1];
                const checked = /\bchecked\b/i.test(liContent);
                items.push({ text: stripMarkup(liContent), checked });
            }
        }
        return {
            type: 'checklist',
            editable,
            items,
        };
    }

    if (name === 'wp-mem/callout' || name === 'callout') {
        const tone = attrs.tone ?? 'info';
        const icon = attrs.icon ?? defaultIconForTone(tone);
        const text =
            typeof attrs.text === 'string' && attrs.text.length > 0
                ? attrs.text
                : stripMarkup(rawBlock.innerHtml);
        return {
            type: 'callout',
            editable,
            tone,
            icon,
            text,
        };
    }

    if (name === 'heading') {
        const headingMatch = rawBlock.innerHtml.match(/<h([1-6])\b/i);
        const level = Number.isInteger(attrs.level)
            ? attrs.level
            : headingMatch
              ? Number.parseInt(headingMatch[1], 10)
              : 2;
        return {
            type: 'heading',
            editable,
            level,
            text: stripMarkup(rawBlock.innerHtml),
        };
    }

    if (name === 'list') {
        const ordered = Boolean(attrs.ordered) || /<ol\b/i.test(rawBlock.innerHtml);
        const items =
            rawBlock.innerBlocks.length > 0
                ? rawBlock.innerBlocks.map((child) => stripMarkup(child.innerHtml))
                : Array.from(rawBlock.innerHtml.matchAll(/<li\b[^>]*>([\s\S]*?)<\/li>/gi), (m) =>
                      stripMarkup(m[1]),
                  );
        return {
            type: 'list',
            editable,
            ordered,
            items,
        };
    }

    if (name === 'details') {
        const summaryMatch = rawBlock.innerHtml.match(/<summary\b[^>]*>([\s\S]*?)<\/summary>/i);
        const bodyHtml = summaryMatch
            ? rawBlock.innerHtml.replace(summaryMatch[0], '')
            : rawBlock.innerHtml;
        return {
            type: 'toggle',
            editable,
            summary: summaryMatch ? stripMarkup(summaryMatch[1]) : '',
            body: stripMarkup(bodyHtml),
            open: Boolean(attrs.showContent),
        };
    }

    if (name === 'quote') {
        const citeMatch = rawBlock.innerHtml.match(/<cite\b[^>]*>([\s\S]*?)<\/cite>/i);
        const bodyHtml = citeMatch
            ? rawBlock.innerHtml.replace(citeMatch[0], '')
            : rawBlock.innerHtml;
        return {
            type: 'quote',
            editable,
            text: stripMarkup(bodyHtml),
            citation: citeMatch ? stripMarkup(citeMatch[1]) : '',
        };
    }

    if (name === 'separator') {
        return {
            type: 'divider',
            editable,
        };
    }

    return {
        type: name === 'paragraph' ? 'paragraph' : name,
        editable,
        text: stripMarkup(rawBlock.innerHtml),
    };
}

/**
 * Reopen serialized WordPress block markup containing structured blocks
 * (checklists, callouts, and core blocks) for both editing and reading views.
 */
export function reopenStructuredDocument({ savedMarkup = '' } = {}) {
    const parsed = parseSerializedBlocks(String(savedMarkup ?? ''));
    return {
        editingView: parsed.map((block) => toStructuredBlock(block, true)),
        readingView: parsed.map((block) => toStructuredBlock(block, false)),
    };
}
