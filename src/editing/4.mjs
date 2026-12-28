const HTML_ENTITY_MAP = {
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&#39;': "'",
    '&#x27;': "'",
    '&apos;': "'",
    '&nbsp;': ' ',
};

function decodeHtmlEntities(value) {
    return String(value ?? '').replace(
        /&(?:amp|lt|gt|quot|apos|nbsp|#39|#x27|#(\d+)|#x([0-9a-fA-F]+));/g,
        (match, dec, hex) => {
            if (dec) {
                return String.fromCodePoint(Number.parseInt(dec, 10));
            }
            if (hex) {
                return String.fromCodePoint(Number.parseInt(hex, 16));
            }
            return HTML_ENTITY_MAP[match] ?? match;
        },
    );
}

function stripTags(html) {
    return decodeHtmlEntities(String(html ?? '').replace(/<[^>]*>/g, '')).trim();
}

function parseMarkupToBlocks(markup) {
    const source = String(markup ?? '').trim();
    if (!source) {
        return [];
    }

    const blocks = [];
    const blockPattern =
        /<!--\s+wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(?:\s+(\{[\s\S]*?\}))?\s+(?:\/-->|-->([\s\S]*?)<!--\s+\/wp:\1\s+-->)/g;

    let match = blockPattern.exec(source);
    while (match !== null) {
        const [, rawName, rawAttrs, innerHtml = ''] = match;
        const name = rawName.startsWith('core/') ? rawName.slice(5) : rawName;
        let attrs = {};
        if (rawAttrs) {
            try {
                attrs = JSON.parse(rawAttrs);
            } catch {
                attrs = {};
            }
        }

        if (name === 'paragraph') {
            blocks.push({ type: 'paragraph', text: stripTags(innerHtml) });
        } else if (name === 'heading') {
            const headingMatch = innerHtml.match(/<h([1-6])\b/i);
            const level = Number.isInteger(attrs.level)
                ? attrs.level
                : headingMatch
                  ? Number.parseInt(headingMatch[1], 10)
                  : 2;
            blocks.push({ type: 'heading', level, text: stripTags(innerHtml) });
        } else if (name === 'list') {
            const ordered = Boolean(attrs.ordered) || /<ol\b/i.test(innerHtml);
            const items = [];
            const itemPattern = /<li\b[^>]*>([\s\S]*?)<\/li>/gi;
            let itemMatch = itemPattern.exec(innerHtml);
            while (itemMatch !== null) {
                items.push(stripTags(itemMatch[1]));
                itemMatch = itemPattern.exec(innerHtml);
            }
            blocks.push({ type: 'list', ordered, items });
        } else if (name === 'quote') {
            const citeMatch = innerHtml.match(/<cite\b[^>]*>([\s\S]*?)<\/cite>/i);
            const bodyHtml = citeMatch ? innerHtml.replace(citeMatch[0], '') : innerHtml;
            const quote = { type: 'quote', text: stripTags(bodyHtml) };
            if (citeMatch) {
                quote.citation = stripTags(citeMatch[1]);
            }
            blocks.push(quote);
        } else if (name === 'separator') {
            blocks.push({ type: 'divider' });
        } else if (name === 'details') {
            const summaryMatch = innerHtml.match(/<summary\b[^>]*>([\s\S]*?)<\/summary>/i);
            const bodyHtml = summaryMatch ? innerHtml.replace(summaryMatch[0], '') : innerHtml;
            blocks.push({
                type: 'toggle',
                summary: summaryMatch ? stripTags(summaryMatch[1]) : '',
                body: stripTags(bodyHtml),
            });
        } else {
            blocks.push({ type: name, text: stripTags(innerHtml) });
        }
        match = blockPattern.exec(source);
    }

    if (blocks.length === 0) {
        blocks.push({ type: 'paragraph', text: stripTags(source) });
    }

    return blocks;
}

/**
 * Create a new page, optionally attaching it to a user-defined collection.
 * Validates collection existence and permissions before committing either the page
 * or collection membership so failures never leave an orphaned page.
 */
export function createPage({
    pages = [],
    collections = [],
    title,
    content = '',
    collectionId = null,
    nextId,
    createdAt,
    canAdd = true,
} = /** @type {any} */ ({})) {
    const existingPages = structuredClone(pages);
    const existingCollections = structuredClone(collections);

    const normalizedCollectionId =
        collectionId === undefined || collectionId === '' ? null : collectionId;

    if (typeof title !== 'string' || title.trim() === '') {
        return {
            ok: false,
            error: 'invalid_title',
            page: null,
            pages: existingPages,
            collections: existingCollections,
        };
    }

    let targetCollectionIndex = -1;
    if (normalizedCollectionId !== null) {
        targetCollectionIndex = existingCollections.findIndex(
            (collection) => collection.id === normalizedCollectionId,
        );
        if (targetCollectionIndex === -1) {
            return {
                ok: false,
                error: 'collection_not_found',
                page: null,
                pages: existingPages,
                collections: existingCollections,
            };
        }

        const targetCollection = existingCollections[targetCollectionIndex];
        if (canAdd === false || targetCollection.canAdd === false) {
            return {
                ok: false,
                error: 'forbidden',
                page: null,
                pages: existingPages,
                collections: existingCollections,
            };
        }
    }

    const resolvedId =
        nextId !== undefined && nextId !== null
            ? nextId
            : existingPages.reduce(
                  (maxId, item) => (typeof item.id === 'number' && item.id > maxId ? item.id : maxId),
                  0,
              ) + 1;

    const newPage = {
        id: resolvedId,
        title,
        content,
        collectionId: normalizedCollectionId,
        createdAt: createdAt ?? new Date().toISOString(),
    };

    const nextPages = [...existingPages, structuredClone(newPage)];
    const nextCollections = existingCollections.map((collection, index) => {
        if (index !== targetCollectionIndex) {
            return collection;
        }
        const currentIds = Array.isArray(collection.pageIds) ? collection.pageIds : [];
        const updatedIds = currentIds.includes(newPage.id)
            ? currentIds
            : [...currentIds, newPage.id];
        return {
            ...collection,
            pageIds: updatedIds,
        };
    });

    return {
        ok: true,
        error: null,
        page: newPage,
        pages: nextPages,
        collections: nextCollections,
    };
}

/**
 * Reopen a stored page by ID, restoring its parsed block content and collection membership.
 */
export function reopenPage({ pageId, storedPages = [], collections = [] } = /** @type {any} */ ({})) {
    const storedPage = storedPages.find((page) => page.id === pageId);
    if (!storedPage) {
        return null;
    }

    let collection = null;
    if (storedPage.collectionId !== null && storedPage.collectionId !== undefined) {
        collection = collections.find((entry) => entry.id === storedPage.collectionId) ?? null;
    } else {
        collection =
            collections.find(
                (entry) => Array.isArray(entry.pageIds) && entry.pageIds.includes(storedPage.id),
            ) ?? null;
    }

    const resolvedCollectionId = storedPage.collectionId ?? (collection ? collection.id : null);
    const markup = storedPage.markup ?? storedPage.content ?? '';

    return {
        id: storedPage.id,
        title: storedPage.title,
        collectionId: resolvedCollectionId,
        collectionName: collection ? collection.name : null,
        blocks: parseMarkupToBlocks(markup),
    };
}
