function matchCatalog(catalog, query) {
    const normalized = query.trim().toLowerCase();
    if (!normalized) {
        return [...catalog];
    }

    const prefixMatches = [];
    const substringMatches = [];

    for (const entry of catalog) {
        const fields = [
            entry.type ?? '',
            entry.title ?? '',
            ...(Array.isArray(entry.keywords) ? entry.keywords : []),
        ].map((field) => String(field).toLowerCase());

        if (fields.some((field) => field.startsWith(normalized))) {
            prefixMatches.push(entry);
        } else if (fields.some((field) => field.includes(normalized))) {
            substringMatches.push(entry);
        }
    }

    return [...prefixMatches, ...substringMatches];
}

function createInsertedBlock(blockId, entry) {
    switch (entry.type) {
        case 'checklist':
            return {
                id: blockId,
                type: 'checklist',
                items: [{ text: '', checked: false }],
            };
        case 'list':
            return {
                id: blockId,
                type: 'list',
                ordered: Boolean(entry.ordered),
                items: [''],
            };
        case 'heading':
            return {
                id: blockId,
                type: 'heading',
                level: Number.isInteger(entry.level) ? entry.level : 2,
                text: '',
            };
        case 'quote':
            return {
                id: blockId,
                type: 'quote',
                text: '',
            };
        case 'callout':
            return {
                id: blockId,
                type: 'callout',
                tone: entry.tone ?? 'info',
                icon: entry.icon ?? 'info',
                text: '',
            };
        case 'toggle':
            return {
                id: blockId,
                type: 'toggle',
                summary: '',
                body: '',
                open: false,
            };
        case 'divider':
            return {
                id: blockId,
                type: 'divider',
            };
        default:
            return {
                id: blockId,
                type: entry.type,
                text: '',
            };
    }
}

/**
 * Handle slash-menu block insertion or cancellation on the active paragraph block.
 * Only triggers when the active block is a paragraph whose text begins with a slash query.
 */
export function applySlashCommand({
    blocks = [],
    activeBlockId,
    catalog = [],
    action = 'select',
    selectedIndex = 0,
} = /** @type {any} */ ({})) {
    const nextBlocks = structuredClone(blocks);
    const activeIndex = nextBlocks.findIndex((block) => block.id === activeBlockId);

    if (activeIndex === -1) {
        return {
            blocks: nextBlocks,
            focusedBlockId: activeBlockId ?? null,
            caretOffset: 0,
            menuOpen: false,
            readyForInput: true,
        };
    }

    const activeBlock = nextBlocks[activeIndex];
    const currentText = typeof activeBlock.text === 'string' ? activeBlock.text : '';
    const isSlashTrigger =
        activeBlock.type === 'paragraph' && /^\/[^\s]*$/.test(currentText);

    if (!isSlashTrigger) {
        return {
            blocks: nextBlocks,
            focusedBlockId: activeBlock.id,
            caretOffset: currentText.length,
            menuOpen: false,
            readyForInput: true,
        };
    }

    if (action === 'cancel') {
        nextBlocks[activeIndex] = {
            ...activeBlock,
            text: '',
        };
        return {
            blocks: nextBlocks,
            focusedBlockId: activeBlock.id,
            caretOffset: 0,
            menuOpen: false,
            readyForInput: true,
        };
    }

    const query = currentText.slice(1);
    const matches = matchCatalog(catalog, query);
    const chosen =
        Number.isInteger(selectedIndex) && selectedIndex >= 0 && selectedIndex < matches.length
            ? matches[selectedIndex]
            : null;

    if (action === 'select' && chosen) {
        nextBlocks[activeIndex] = createInsertedBlock(activeBlock.id, chosen);
        return {
            blocks: nextBlocks,
            focusedBlockId: activeBlock.id,
            caretOffset: 0,
            menuOpen: false,
            readyForInput: true,
        };
    }

    return {
        blocks: nextBlocks,
        focusedBlockId: activeBlock.id,
        caretOffset: currentText.length,
        menuOpen: false,
        readyForInput: true,
    };
}
