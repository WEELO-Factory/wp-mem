const TEXT_BLOCK_TYPES = new Set(['paragraph', 'heading', 'quote', 'callout']);
const LIST_BLOCK_TYPES = new Set(['list', 'checklist']);

const DEFAULT_CALLOUT_ICONS = {
    info: 'info',
    warning: 'alert',
    success: 'check',
    danger: 'alert',
    error: 'alert',
    neutral: 'note',
};

function clampHeadingLevel(level) {
    if (!Number.isInteger(level)) {
        return 2;
    }
    return Math.min(6, Math.max(1, level));
}

function normalizeListItemForChecklist(item) {
    if (typeof item === 'string') {
        return { text: item, links: [], checked: false };
    }
    const result = {
        text: item.text ?? '',
    };
    if (item.id !== undefined) {
        result.id = item.id;
    }
    if (Array.isArray(item.links)) {
        result.links = structuredClone(item.links);
    }
    if (Number.isInteger(item.depth) && item.depth > 0) {
        result.depth = item.depth;
    }
    if (item.listOrdered) {
        result.listOrdered = true;
    }
    if (Array.isArray(item.children) && item.children.length > 0) {
        result.children = item.children.map((child) => normalizeListItemForChecklist(child));
    }
    result.checked = Boolean(item.checked);
    return result;
}

function normalizeChecklistItemForList(item) {
    if (typeof item === 'string') {
        return { text: item, links: [] };
    }
    const result = {
        text: item.text ?? '',
    };
    if (Array.isArray(item.links)) {
        result.links = structuredClone(item.links);
    }
    if (Number.isInteger(item.depth) && item.depth > 0) {
        result.depth = item.depth;
    }
    if (item.listOrdered) {
        result.listOrdered = true;
    }
    if (Array.isArray(item.children) && item.children.length > 0) {
        result.children = item.children.map((child) => normalizeChecklistItemForList(child));
    }
    return result;
}

function buildTextTarget(source, targetType, options) {
    const base = {
        id: source.id,
        type: targetType,
    };

    if (targetType === 'heading') {
        base.level = clampHeadingLevel(options.level ?? source.level ?? 2);
    } else if (targetType === 'callout') {
        const tone = options.tone ?? source.tone ?? (source.type === 'quote' ? 'neutral' : 'info');
        base.tone = tone;
        base.icon = options.icon ?? source.icon ?? DEFAULT_CALLOUT_ICONS[tone] ?? 'info';
    }

    base.text = source.text ?? '';

    if (
        (targetType === 'quote' || targetType === 'callout') &&
        (options.citation !== undefined || source.citation !== undefined)
    ) {
        base.citation = options.citation ?? source.citation;
    }

    if (Array.isArray(source.paragraphs) && (targetType === 'callout' || targetType === 'quote')) {
        base.paragraphs = structuredClone(source.paragraphs);
    }

    if (Array.isArray(source.links)) {
        base.links = structuredClone(source.links);
    }

    return base;
}

function flattenListItemsToTextBlock(source, targetType, options) {
    const items = Array.isArray(source.items) ? source.items : [];
    const texts = [];
    const links = [];
    let offset = 0;

    for (let i = 0; i < items.length; i += 1) {
        const item = items[i];
        const itemText = typeof item === 'string' ? item : (item.text ?? '');
        const itemLinks = typeof item === 'object' && Array.isArray(item.links) ? item.links : [];

        for (const link of itemLinks) {
            links.push({
                ...structuredClone(link),
                start: link.start + offset,
                end: link.end + offset,
            });
        }

        texts.push(itemText);
        offset += itemText.length + 1;
    }

    const syntheticSource = {
        id: source.id,
        text: texts.join('\n'),
        links,
    };
    return buildTextTarget(syntheticSource, targetType, options);
}

/**
 * Convert a block to a compatible target block type while preserving text,
 * link ranges, link targets, and item ordering. Rejects unsupported conversions
 * without modifying the original block.
 */
export function convertBlock({ block, targetType, options = {} } = /** @type {any} */ ({})) {
    const original = structuredClone(block);
    if (!original || typeof original.type !== 'string' || typeof targetType !== 'string') {
        return {
            ok: false,
            error: 'unsupported_conversion',
            block: original,
        };
    }

    if (original.type === targetType) {
        if (targetType === 'heading' && options.level !== undefined) {
            return {
                ok: true,
                error: null,
                block: { ...original, level: clampHeadingLevel(options.level) },
            };
        }
        if (targetType === 'list' && options.ordered !== undefined) {
            return {
                ok: true,
                error: null,
                block: { ...original, ordered: Boolean(options.ordered) },
            };
        }
        return {
            ok: true,
            error: null,
            block: original,
        };
    }

    if (TEXT_BLOCK_TYPES.has(original.type) && TEXT_BLOCK_TYPES.has(targetType)) {
        return {
            ok: true,
            error: null,
            block: buildTextTarget(original, targetType, options),
        };
    }

    if (TEXT_BLOCK_TYPES.has(original.type) && LIST_BLOCK_TYPES.has(targetType)) {
        const item = {
            text: original.text ?? '',
            ...(Array.isArray(original.links) ? { links: structuredClone(original.links) } : {}),
        };
        if (targetType === 'checklist') {
            return {
                ok: true,
                error: null,
                block: {
                    id: original.id,
                    type: 'checklist',
                    items: [{ ...item, checked: false }],
                },
            };
        }
        return {
            ok: true,
            error: null,
            block: {
                id: original.id,
                type: 'list',
                ordered: Boolean(options.ordered),
                items: [item],
            },
        };
    }

    if (original.type === 'list' && targetType === 'checklist') {
        const items = Array.isArray(original.items)
            ? original.items.map((item) => normalizeListItemForChecklist(item))
            : [];
        const converted = {
            id: original.id,
            type: 'checklist',
            items,
        };
        if (original.ordered) {
            converted.ordered = true;
        }
        return {
            ok: true,
            error: null,
            block: converted,
        };
    }

    if (original.type === 'checklist' && targetType === 'list') {
        const items = Array.isArray(original.items)
            ? original.items.map((item) => normalizeChecklistItemForList(item))
            : [];
        const ordered =
            options.ordered !== undefined ? Boolean(options.ordered) : Boolean(original.ordered);
        return {
            ok: true,
            error: null,
            block: {
                id: original.id,
                type: 'list',
                ordered,
                items,
            },
        };
    }

    if (LIST_BLOCK_TYPES.has(original.type) && TEXT_BLOCK_TYPES.has(targetType)) {
        return {
            ok: true,
            error: null,
            block: flattenListItemsToTextBlock(original, targetType, options),
        };
    }

    return {
        ok: false,
        error: 'unsupported_conversion',
        block: original,
    };
}
