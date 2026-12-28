const VALID_POSITIONS = new Set(['before', 'after', 'inside']);

const HTML_ENTITIES = {
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&#39;': "'",
    '&#x27;': "'",
    '&apos;': "'",
    '&nbsp;': ' ',
};

function decodeHtml(value) {
    return String(value ?? '').replace(
        /&(?:amp|lt|gt|quot|apos|nbsp|#39|#x27|#(\d+)|#x([0-9a-fA-F]+));/g,
        (match, dec, hex) => {
            if (dec) {
                return String.fromCodePoint(Number.parseInt(dec, 10));
            }
            if (hex) {
                return String.fromCodePoint(Number.parseInt(hex, 16));
            }
            return HTML_ENTITIES[match] ?? match;
        },
    );
}

function stripTags(html) {
    return decodeHtml(String(html ?? '').replace(/<[^>]*>/g, '')).trim();
}

function findNodeLocation(nodes, targetId) {
    for (let i = 0; i < nodes.length; i += 1) {
        const node = nodes[i];
        if (node.id === targetId) {
            return { list: nodes, index: i, node };
        }
        if (Array.isArray(node.children) && node.children.length > 0) {
            const nested = findNodeLocation(node.children, targetId);
            if (nested) {
                return nested;
            }
        }
    }
    return null;
}

function containsNodeId(node, targetId) {
    if (!node) {
        return false;
    }
    if (node.id === targetId) {
        return true;
    }
    if (Array.isArray(node.children)) {
        return node.children.some((child) => containsNodeId(child, targetId));
    }
    return false;
}

/**
 * Reorder blocks across canvas or List View, supporting top-level and nested
 * trees while rejecting circular moves of a container into its own descendant.
 */
export function reorderBlocks({
    blocks = [],
    sourceId,
    targetId,
    position = 'before',
    surface = 'canvas',
} = /** @type {any} */ ({})) {
    const original = structuredClone(blocks);

    if (!VALID_POSITIONS.has(position)) {
        return {
            ok: false,
            error: 'invalid_position',
            blocks: original,
        };
    }

    const working = structuredClone(blocks);
    const sourceLocation = findNodeLocation(working, sourceId);
    if (!sourceLocation) {
        return {
            ok: false,
            error: 'source_not_found',
            blocks: original,
        };
    }

    const targetLocation = findNodeLocation(working, targetId);
    if (!targetLocation) {
        return {
            ok: false,
            error: 'target_not_found',
            blocks: original,
        };
    }

    if (sourceId === targetId || containsNodeId(sourceLocation.node, targetId)) {
        return {
            ok: false,
            error: 'cannot_nest_into_descendant',
            blocks: original,
        };
    }

    const [movedNode] = sourceLocation.list.splice(sourceLocation.index, 1);

    const refreshedTarget = findNodeLocation(working, targetId);
    if (!refreshedTarget) {
        return {
            ok: false,
            error: 'target_not_found',
            blocks: original,
        };
    }

    if (position === 'inside') {
        if (!Array.isArray(refreshedTarget.node.children)) {
            refreshedTarget.node.children = [];
        }
        refreshedTarget.node.children.push(movedNode);
    } else if (position === 'before') {
        refreshedTarget.list.splice(refreshedTarget.index, 0, movedNode);
    } else {
        refreshedTarget.list.splice(refreshedTarget.index + 1, 0, movedNode);
    }

    // Surface ('canvas' | 'list_view') is accepted for caller context; tree semantics are unified.
    void surface;

    return {
        ok: true,
        error: null,
        blocks: working,
    };
}

function scanWordPressComments(markup) {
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
            try {
                attrs = JSON.parse(markup.slice(jsonStart, cursor));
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

function parseBlockForest(markup) {
    const tokens = scanWordPressComments(markup);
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
                const parent = stack[stack.length - 1];
                parent.outerHtmlParts.push(markup.slice(parent.cursor, token.start));
                parent.cursor = token.end;
                parent.node.innerBlocks.push(node);
            } else {
                root.push(node);
            }
        } else if (!token.isClosing) {
            if (stack.length > 0) {
                const parent = stack[stack.length - 1];
                parent.outerHtmlParts.push(markup.slice(parent.cursor, token.start));
            }
            const node = {
                name: token.name,
                attrs: token.attrs,
                innerHtml: '',
                innerBlocks: [],
            };
            stack.push({
                node,
                outerHtmlParts: [],
                cursor: token.end,
            });
        } else {
            for (let i = stack.length - 1; i >= 0; i -= 1) {
                if (stack[i].node.name === token.name) {
                    const entry = stack.splice(i)[0];
                    entry.outerHtmlParts.push(markup.slice(entry.cursor, token.start));
                    entry.node.innerHtml = entry.outerHtmlParts.join('');
                    if (stack.length > 0) {
                        const parent = stack[stack.length - 1];
                        parent.cursor = token.end;
                        parent.node.innerBlocks.push(entry.node);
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

function parseImgAttributes(html) {
    const imgMatch = String(html ?? '').match(/<img\b([^>]*)>/i);
    if (!imgMatch) {
        return { url: '', alt: '' };
    }
    const attrs = {};
    const attrPattern = /([a-zA-Z0-9:-]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`/]+))/g;
    let match = attrPattern.exec(imgMatch[1]);
    while (match !== null) {
        attrs[match[1].toLowerCase()] = decodeHtml(match[2] ?? match[3] ?? match[4] ?? '');
        match = attrPattern.exec(imgMatch[1]);
    }
    return {
        url: attrs.src ?? '',
        alt: attrs.alt ?? '',
    };
}

function mapRawBlockToTreeNode(rawBlock) {
    const name = rawBlock.name.startsWith('core/') ? rawBlock.name.slice(5) : rawBlock.name;
    const attrs = rawBlock.attrs ?? {};

    if (name === 'paragraph') {
        return {
            type: 'paragraph',
            text: stripTags(rawBlock.innerHtml),
            children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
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
            level,
            text: stripTags(rawBlock.innerHtml),
            children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
        };
    }

    if (name === 'details') {
        const summaryMatch = rawBlock.innerHtml.match(/<summary\b[^>]*>([\s\S]*?)<\/summary>/i);
        return {
            type: 'toggle',
            summary: summaryMatch ? stripTags(summaryMatch[1]) : '',
            children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
        };
    }

    if (name === 'image') {
        const imgAttrs = parseImgAttributes(rawBlock.innerHtml);
        return {
            type: 'image',
            url: attrs.url ?? imgAttrs.url,
            alt: attrs.alt ?? imgAttrs.alt,
            children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
        };
    }

    if (name === 'list') {
        const ordered = Boolean(attrs.ordered) || /<ol\b/i.test(rawBlock.innerHtml);
        const listItemBlocks = rawBlock.innerBlocks.filter((child) => {
            const childName = child.name.startsWith('core/') ? child.name.slice(5) : child.name;
            return childName === 'list-item';
        });
        const items =
            listItemBlocks.length > 0
                ? listItemBlocks.map((item) => stripTags(item.innerHtml))
                : Array.from(rawBlock.innerHtml.matchAll(/<li\b[^>]*>([\s\S]*?)<\/li>/gi), (m) =>
                      stripTags(m[1]),
                  );
        const remainingChildren = rawBlock.innerBlocks
            .filter((child) => {
                const childName = child.name.startsWith('core/')
                    ? child.name.slice(5)
                    : child.name;
                return childName !== 'list-item';
            })
            .map(mapRawBlockToTreeNode);
        return {
            type: 'list',
            ordered,
            items,
            children: remainingChildren,
        };
    }

    if (name === 'quote') {
        const citeMatch = rawBlock.innerHtml.match(/<cite\b[^>]*>([\s\S]*?)<\/cite>/i);
        const bodyHtml = citeMatch
            ? rawBlock.innerHtml.replace(citeMatch[0], '')
            : rawBlock.innerHtml;
        const node = {
            type: 'quote',
            text: stripTags(bodyHtml),
            children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
        };
        if (citeMatch) {
            node.citation = stripTags(citeMatch[1]);
        }
        return node;
    }

    if (name === 'separator') {
        return {
            type: 'divider',
            children: [],
        };
    }

    if (name === 'wp-mem/checklist' || name === 'checklist') {
        const items = Array.isArray(attrs.items)
            ? attrs.items.map((item) => ({
                  ...(item.id !== undefined ? { id: item.id } : {}),
                  text: item.text ?? '',
                  checked: Boolean(item.checked),
              }))
            : [];
        return {
            type: 'checklist',
            items,
            children: [],
        };
    }

    if (name === 'wp-mem/callout' || name === 'callout') {
        const tone = attrs.tone ?? 'info';
        return {
            type: 'callout',
            tone,
            icon: attrs.icon ?? tone,
            text: attrs.text ?? stripTags(rawBlock.innerHtml),
            children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
        };
    }

    return {
        type: name,
        text: stripTags(rawBlock.innerHtml),
        children: rawBlock.innerBlocks.map(mapRawBlockToTreeNode),
    };
}

function collectReadingOrder(nodes, result = []) {
    for (const node of nodes) {
        result.push(node.type);
        if (Array.isArray(node.children) && node.children.length > 0) {
            collectReadingOrder(node.children, result);
        }
    }
    return result;
}

/**
 * Reopen serialized WordPress block markup into a nested block tree and
 * pre-order reading order list.
 */
export function reopenBlockTree({ savedMarkup = '' } = /** @type {any} */ ({})) {
    const forest = parseBlockForest(String(savedMarkup ?? ''));
    const blocks = forest.map(mapRawBlockToTreeNode);
    return {
        blocks,
        readingOrder: collectReadingOrder(blocks),
    };
}
