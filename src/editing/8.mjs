function matchMarkdownTransform(block) {
    if (!block || block.type !== 'paragraph' || typeof block.text !== 'string') {
        return null;
    }

    const text = block.text;

    const headingMatch = text.match(/^(#{1,6}) (.*)$/);
    if (headingMatch) {
        return {
            id: block.id,
            type: 'heading',
            level: headingMatch[1].length,
            text: headingMatch[2],
        };
    }

    // Escaped task markers (e.g. \[] Task, \[ ] Task, \[x] Task, \- [ ] Task) never transform.
    if (/^\\/.test(text)) {
        return null;
    }

    const checklistMatch = text.match(/^(?:[-*+] )?\[([ xX]?)\] (.*)$/);
    if (checklistMatch) {
        return {
            id: block.id,
            type: 'checklist',
            items: [
                {
                    text: checklistMatch[2],
                    checked: checklistMatch[1].toLowerCase() === 'x',
                },
            ],
        };
    }

    const unorderedListMatch = text.match(/^[-*+] (.*)$/);
    if (unorderedListMatch) {
        return {
            id: block.id,
            type: 'list',
            ordered: false,
            items: [unorderedListMatch[1]],
        };
    }

    const orderedListMatch = text.match(/^\d+[.)] (.*)$/);
    if (orderedListMatch) {
        return {
            id: block.id,
            type: 'list',
            ordered: true,
            items: [orderedListMatch[1]],
        };
    }

    const quoteMatch = text.match(/^> (.*)$/);
    if (quoteMatch) {
        return {
            id: block.id,
            type: 'quote',
            text: quoteMatch[1],
        };
    }

    if (/^(?:---|___|\*\*\*) $/.test(text)) {
        return {
            id: block.id,
            type: 'divider',
        };
    }

    return null;
}

/**
 * Transform a paragraph block when its leading text matches a Markdown block
 * shortcut followed by a space, recording the prior block state for undo.
 */
export function applyMarkdownShortcut({ blocks = [], activeBlockId, history = [] } = /** @type {any} */ ({})) {
    const nextBlocks = structuredClone(blocks);
    const nextHistory = structuredClone(history);
    const activeIndex = nextBlocks.findIndex((block) => block.id === activeBlockId);

    if (activeIndex === -1) {
        return {
            blocks: nextBlocks,
            history: nextHistory,
            transformed: false,
        };
    }

    const activeBlock = nextBlocks[activeIndex];
    const transformedBlock = matchMarkdownTransform(activeBlock);
    if (!transformedBlock) {
        return {
            blocks: nextBlocks,
            history: nextHistory,
            transformed: false,
        };
    }

    nextHistory.push({
        blockId: activeBlock.id,
        previous: structuredClone(activeBlock),
    });
    nextBlocks[activeIndex] = transformedBlock;

    return {
        blocks: nextBlocks,
        history: nextHistory,
        transformed: true,
    };
}

/**
 * Revert the most recent Markdown block transformation recorded in history.
 */
export function undoLastTransform({ blocks = [], history = [] } = /** @type {any} */ ({})) {
    const nextBlocks = structuredClone(blocks);
    const nextHistory = structuredClone(history);

    if (nextHistory.length === 0) {
        return {
            blocks: nextBlocks,
            history: nextHistory,
            undone: false,
        };
    }

    const entry = nextHistory[nextHistory.length - 1];
    const targetIndex = nextBlocks.findIndex((block) => block.id === entry.blockId);
    if (targetIndex === -1) {
        return {
            blocks: nextBlocks,
            history: nextHistory,
            undone: false,
        };
    }

    nextHistory.pop();
    nextBlocks[targetIndex] = structuredClone(entry.previous);

    return {
        blocks: nextBlocks,
        history: nextHistory,
        undone: true,
    };
}
