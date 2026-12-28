function clampIndex(index, max) {
    if (typeof index !== 'number' || Number.isNaN(index)) {
        return max;
    }
    return Math.max(0, Math.min(index, max));
}

function normalizeRow(cells, columnCount) {
    const row = Array.isArray(cells) ? cells.slice(0, columnCount).map((cell) => String(cell ?? '')) : [];
    while (row.length < columnCount) {
        row.push('');
    }
    return row;
}

export function editTable({ table, action, index, cells, header = '', footerCell = '' } = /** @type {any} */ ({})) {
    const headers = Array.isArray(table?.headers) ? [...table.headers] : [];
    const rows = Array.isArray(table?.rows) ? table.rows.map((row) => [...row]) : [];
    const hasFooter = Object.hasOwn(table ?? {}, 'footer');
    const footer = Array.isArray(table?.footer) ? [...table.footer] : table?.footer;

    const columnCount = headers.length || (rows[0]?.length ?? 0);

    if (action === 'insertRow') {
        const insertAt = clampIndex(index, rows.length);
        const newRow = normalizeRow(cells, columnCount || (Array.isArray(cells) ? cells.length : 0));
        rows.splice(insertAt, 0, newRow);
    } else if (action === 'removeRow') {
        if (typeof index === 'number' && index >= 0 && index < rows.length) {
            rows.splice(index, 1);
        }
    } else if (action === 'insertColumn') {
        const insertAt = clampIndex(index, headers.length);
        headers.splice(insertAt, 0, String(header ?? ''));
        for (let rowIndex = 0; rowIndex < rows.length; rowIndex += 1) {
            const value = Array.isArray(cells) ? String(cells[rowIndex] ?? '') : '';
            rows[rowIndex].splice(Math.min(insertAt, rows[rowIndex].length), 0, value);
        }
        if (Array.isArray(footer)) {
            footer.splice(Math.min(insertAt, footer.length), 0, String(footerCell ?? ''));
        }
    } else if (action === 'removeColumn') {
        if (typeof index === 'number' && index >= 0 && index < headers.length) {
            headers.splice(index, 1);
            for (const row of rows) {
                if (index < row.length) {
                    row.splice(index, 1);
                }
            }
            if (Array.isArray(footer) && index < footer.length) {
                footer.splice(index, 1);
            }
        }
    }

    return hasFooter ? { headers, rows, footer } : { headers, rows };
}

/**
 * Flatten a table structure into ordered keyboard traversal cell descriptors
 * (header row, body rows, footer row) preserving row-major order (#14).
 *
 * @param {{ headers?: string[], rows?: string[][], footer?: string[] }} table
 * @returns {Array<{ section: 'head'|'body'|'foot', rowIndex: number, columnIndex: number, text: string }>}
 */
export function tableCellOrder(table = /** @type {any} */ ({})) {
    const ordered = [];
    if (Array.isArray(table?.headers) && table.headers.length > 0) {
        table.headers.forEach((cell, columnIndex) => {
            ordered.push({ section: 'head', rowIndex: 0, columnIndex, text: String(cell ?? '') });
        });
    }
    if (Array.isArray(table?.rows)) {
        table.rows.forEach((row, rowIndex) => {
            if (!Array.isArray(row)) {
                return;
            }
            row.forEach((cell, columnIndex) => {
                ordered.push({ section: 'body', rowIndex, columnIndex, text: String(cell ?? '') });
            });
        });
    }
    if (Array.isArray(table?.footer) && table.footer.length > 0) {
        table.footer.forEach((cell, columnIndex) => {
            ordered.push({ section: 'foot', rowIndex: 0, columnIndex, text: String(cell ?? '') });
        });
    }
    return ordered;
}

/**
 * Decide how Tab / Shift+Tab inside a core/table cell should move focus (#14).
 *
 * Moves between adjacent cells in row-major order without creating a keyboard trap:
 * Shift+Tab on the first cell exits backward and Tab on the last cell exits forward.
 *
 * @param {{ cellCount?: number, currentIndex?: number, shiftKey?: boolean, isComposing?: boolean, hasModifier?: boolean, hasOpenPopover?: boolean }} input
 * @returns {{ action: 'focus-cell'|'exit-before'|'exit-after'|'ignore', targetIndex: number|null }}
 */
export function resolveTableTabNavigation({
    cellCount = 0,
    currentIndex = -1,
    shiftKey = false,
    isComposing = false,
    hasModifier = false,
    hasOpenPopover = false,
} = /** @type {any} */ ({})) {
    if (
        isComposing ||
        hasModifier ||
        hasOpenPopover ||
        !Number.isInteger(cellCount) ||
        cellCount <= 0 ||
        !Number.isInteger(currentIndex) ||
        currentIndex < 0 ||
        currentIndex >= cellCount
    ) {
        return { action: 'ignore', targetIndex: null };
    }

    const nextIndex = shiftKey ? currentIndex - 1 : currentIndex + 1;
    if (nextIndex < 0) {
        return { action: 'exit-before', targetIndex: null };
    }
    if (nextIndex >= cellCount) {
        return { action: 'exit-after', targetIndex: null };
    }
    return { action: 'focus-cell', targetIndex: nextIndex };
}
