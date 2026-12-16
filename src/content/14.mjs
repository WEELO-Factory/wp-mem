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

export function editTable({ table, action, index, cells, header = '', footerCell = '' } = {}) {
    const headers = Array.isArray(table?.headers) ? [...table.headers] : [];
    const rows = Array.isArray(table?.rows) ? table.rows.map((row) => [...row]) : [];
    const hasFooter = Object.prototype.hasOwnProperty.call(table ?? {}, 'footer');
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
