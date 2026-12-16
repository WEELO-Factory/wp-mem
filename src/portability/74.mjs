import { slugifySegment } from './70.mjs';

function formatCsvCell(value) {
    if (value === null || value === undefined) {
        return '';
    }
    const str = String(value);
    if (/[",\r\n]/.test(str)) {
        return `"${str.replace(/"/g, '""')}"`;
    }
    return str;
}

function canViewerReadRecord(record, viewer) {
    if (!record || typeof record !== 'object') {
        return false;
    }
    if (Array.isArray(record.allowedRoles)) {
        if (!viewer || typeof viewer !== 'object') {
            return false;
        }
        const roleAllowed = typeof viewer.role === 'string' && record.allowedRoles.includes(viewer.role);
        const userAllowed =
            Array.isArray(record.allowedUserIds) &&
            typeof viewer.id === 'string' &&
            record.allowedUserIds.includes(viewer.id);
        return roleAllowed || userAllowed;
    }
    if (Array.isArray(record.allowedUserIds)) {
        return Boolean(viewer && typeof viewer.id === 'string' && record.allowedUserIds.includes(viewer.id));
    }
    return Boolean(viewer);
}

function matchesFilter(record, filter) {
    if (!filter || typeof filter !== 'object' || typeof filter.column !== 'string') {
        return true;
    }
    const values = record.values && typeof record.values === 'object' ? record.values : {};
    const cell = values[filter.column];
    const target = filter.value;

    switch (filter.operator) {
        case 'equals':
        case 'eq':
            return cell === target;
        case 'not_equals':
        case 'neq':
            return cell !== target;
        case 'contains':
            return typeof cell === 'string' && typeof target === 'string' && cell.includes(target);
        case 'not_contains':
            return typeof cell !== 'string' || typeof target !== 'string' || !cell.includes(target);
        case 'starts_with':
            return typeof cell === 'string' && typeof target === 'string' && cell.startsWith(target);
        case 'ends_with':
            return typeof cell === 'string' && typeof target === 'string' && cell.endsWith(target);
        case 'gt':
            return cell !== null && cell !== undefined && cell > target;
        case 'gte':
            return cell !== null && cell !== undefined && cell >= target;
        case 'lt':
            return cell !== null && cell !== undefined && cell < target;
        case 'lte':
            return cell !== null && cell !== undefined && cell <= target;
        case 'is_empty':
            return cell === null || cell === undefined || cell === '';
        case 'is_not_empty':
            return cell !== null && cell !== undefined && cell !== '';
        case 'in':
            return Array.isArray(target) && target.includes(cell);
        default:
            return false;
    }
}

function compareValues(a, b) {
    if (a === b) {
        return 0;
    }
    if (a === null || a === undefined) {
        return 1;
    }
    if (b === null || b === undefined) {
        return -1;
    }
    if (typeof a === 'number' && typeof b === 'number') {
        return a - b;
    }
    return String(a).localeCompare(String(b));
}

function applyViewSorts(records, view) {
    const rawSorts = Array.isArray(view?.sorts)
        ? view.sorts
        : view?.sort && typeof view.sort === 'object'
          ? [view.sort]
          : [];
    if (rawSorts.length === 0) {
        return records;
    }
    return [...records].sort((left, right) => {
        for (const sortSpec of rawSorts) {
            if (!sortSpec || typeof sortSpec.column !== 'string') {
                continue;
            }
            const a = left.values?.[sortSpec.column];
            const b = right.values?.[sortSpec.column];
            const cmp = compareValues(a, b);
            if (cmp !== 0) {
                return sortSpec.direction === 'desc' ? -cmp : cmp;
            }
        }
        return 0;
    });
}

/**
 * Export an entire database or a filtered/sorted view as RFC 4180 UTF-8 CSV.
 * Enforces record-level viewer permissions and returns a header-only CSV if zero records are accessible.
 */
export function exportDatabaseCsv(input) {
    const database = input?.database && typeof input.database === 'object' ? input.database : {};
    const viewer = input?.viewer ?? null;
    const view = input?.view && typeof input.view === 'object' ? input.view : null;

    const allColumns = Array.isArray(database.columns) ? database.columns : [];
    const allowedColumnSet = new Set(allColumns);
    const selectedColumns =
        view && Array.isArray(view.columns) && view.columns.length > 0
            ? allColumns.length > 0
                ? view.columns.filter((col) => allowedColumnSet.has(col))
                : [...view.columns]
            : [...allColumns];

    const records = Array.isArray(database.records) ? database.records : [];
    const filters = view && Array.isArray(view.filters) ? view.filters : [];

    const authorizedRecords = records.filter((record) => canViewerReadRecord(record, viewer));
    const filteredRecords = authorizedRecords.filter((record) =>
        filters.every((filter) => matchesFilter(record, filter)),
    );
    const orderedRecords = applyViewSorts(filteredRecords, view);

    const lines = [selectedColumns.map(formatCsvCell).join(',')];
    for (const record of orderedRecords) {
        const values = record.values && typeof record.values === 'object' ? record.values : {};
        lines.push(selectedColumns.map((col) => formatCsvCell(values[col])).join(','));
    }

    const dbSlug = slugifySegment(database.name, 'database');
    const viewSlug = view && typeof view.name === 'string' && view.name.trim() ? slugifySegment(view.name, '') : '';
    const fileName = viewSlug ? `${dbSlug}-${viewSlug}.csv` : `${dbSlug}.csv`;

    return {
        fileName,
        mimeType: 'text/csv; charset=utf-8',
        rowCount: orderedRecords.length,
        csv: `${lines.join('\r\n')}\r\n`,
    };
}
