function isReadablePage(page, viewerId) {
    return Boolean(page) && !page.deleted && Array.isArray(page.readers) && page.readers.includes(viewerId);
}

function isPaletteShortcut(key) {
    if (typeof key !== 'string') {
        return false;
    }
    const normalized = key.trim().toLowerCase();
    return normalized === 'mod+k' || normalized === 'ctrl+k' || normalized === 'meta+k' || normalized === 'cmd+k';
}

/**
 * Simulate keyboard-driven command palette navigation across accessible pages.
 *
 * @param {object} [input]
 * @param {string} [input.viewerId]
 * @param {string|null} [input.currentPageId]
 * @param {Array<{id: string, title: string, readers?: string[], deleted?: boolean}>} [input.pages]
 * @param {Array<{type: 'shortcut'|'input'|'key', key?: string, text?: string}>} [input.keys]
 */
export function navigateCommandPalette({ viewerId, currentPageId = null, pages = [], keys = [] } = /** @type {any} */ ({})) {
    const accessiblePages = pages.filter((page) => isReadablePage(page, viewerId));

    let paletteOpen = false;
    let activePageId = currentPageId;
    let query = '';
    let matches = [];
    let selectedIndex = -1;

    const updateMatches = (nextQuery) => {
        const normalized = nextQuery.trim().toLowerCase();
        matches = accessiblePages
            .filter((page) => !normalized || page.title.toLowerCase().includes(normalized))
            .map((page) => ({ id: page.id, title: page.title }));
        selectedIndex = matches.length > 0 ? 0 : -1;
    };

    const closePalette = () => {
        paletteOpen = false;
        query = '';
        matches = [];
        selectedIndex = -1;
    };

    for (const event of keys) {
        if (!event) {
            continue;
        }

        if (event.type === 'shortcut' && isPaletteShortcut(event.key)) {
            if (paletteOpen) {
                closePalette();
            } else {
                paletteOpen = true;
                query = '';
                updateMatches(query);
            }
            continue;
        }

        if (!paletteOpen) {
            continue;
        }

        if (event.type === 'input') {
            query = typeof event.text === 'string' ? event.text : '';
            updateMatches(query);
            continue;
        }

        if (event.type === 'key') {
            if (event.key === 'ArrowDown') {
                if (matches.length > 0) {
                    selectedIndex = selectedIndex < 0 ? 0 : (selectedIndex + 1) % matches.length;
                }
            } else if (event.key === 'ArrowUp') {
                if (matches.length > 0) {
                    selectedIndex = selectedIndex <= 0 ? matches.length - 1 : selectedIndex - 1;
                }
            } else if (event.key === 'Enter') {
                if (selectedIndex >= 0 && selectedIndex < matches.length) {
                    activePageId = matches[selectedIndex].id;
                    closePalette();
                }
            } else if (event.key === 'Escape') {
                closePalette();
            }
        }
    }

    return {
        paletteOpen,
        activePageId,
        query,
        selectedPageId: paletteOpen && selectedIndex >= 0 && selectedIndex < matches.length ? matches[selectedIndex].id : null,
        matches,
    };
}
