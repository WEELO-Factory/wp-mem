function cloneBlocks(blocks) {
    return Array.isArray(blocks) ? blocks.map((block) => ({ ...block })) : [];
}

function cloneSelection(selection) {
    return selection ? { ...selection } : null;
}

/**
 * Perform document-wide find across text blocks with next/previous wraparound navigation
 * without mutating document content or moving the editing selection.
 *
 * @param {object} [input]
 * @param {Array<{id: string, type: string, text: string}>} [input.blocks]
 * @param {{blockId: string, offset: number}|null} [input.selection]
 * @param {{open?: boolean, query?: string, activeIndex?: number|null}} [input.findState]
 * @param {'search'|'next'|'previous'|'close'} [input.action]
 */
export function findInDocument({ blocks = [], selection = null, findState = /** @type {any} */ ({}), action = 'search' } = /** @type {any} */ ({})) {
    const preservedBlocks = cloneBlocks(blocks);
    const preservedSelection = cloneSelection(selection);

    if (action === 'close') {
        return {
            open: false,
            query: '',
            status: 'closed',
            totalMatches: 0,
            activeIndex: null,
            activeMatch: null,
            matches: [],
            blocks: preservedBlocks,
            selection: preservedSelection,
        };
    }

    const query = typeof findState?.query === 'string' ? findState.query : '';
    const matches = [];

    if (query.length > 0) {
        const needle = query.toLowerCase();

        for (const block of preservedBlocks) {
            const text = typeof block?.text === 'string' ? block.text : '';
            const haystack = text.toLowerCase();
            let offset = 0;

            while (offset <= haystack.length - needle.length) {
                const matchIndex = haystack.indexOf(needle, offset);
                if (matchIndex === -1) {
                    break;
                }

                const end = matchIndex + query.length;
                matches.push({
                    blockId: block.id,
                    blockType: block.type,
                    start: matchIndex,
                    end,
                    text: text.slice(matchIndex, end),
                });
                offset = matchIndex + needle.length;
            }
        }
    }

    if (matches.length === 0) {
        return {
            open: true,
            query,
            status: 'no_matches',
            totalMatches: 0,
            activeIndex: null,
            activeMatch: null,
            matches: [],
            blocks: preservedBlocks,
            selection: preservedSelection,
        };
    }

    const currentIndex = Number.isInteger(findState?.activeIndex) ? findState.activeIndex : null;
    let activeIndex = 0;

    if (action === 'next') {
        activeIndex = currentIndex === null ? 0 : (currentIndex + 1) % matches.length;
    } else if (action === 'previous') {
        activeIndex = currentIndex === null ? matches.length - 1 : (currentIndex - 1 + matches.length) % matches.length;
    } else {
        activeIndex = 0;
    }

    return {
        open: true,
        query,
        status: 'matches_found',
        totalMatches: matches.length,
        activeIndex,
        activeMatch: matches[activeIndex],
        matches,
        blocks: preservedBlocks,
        selection: preservedSelection,
    };
}
