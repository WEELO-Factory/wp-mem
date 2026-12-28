import { canViewDatabase, canViewRecord } from './40.mjs';

const VALID_SORT_DIRECTIONS = new Set(['asc', 'desc']);

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function normalizeUrl(url) {
    if (typeof url !== 'string') {
        return '';
    }
    const trimmed = url.trim();
    if (trimmed.length > 1 && trimmed.endsWith('/')) {
        return trimmed.slice(0, -1);
    }
    return trimmed;
}

function buildDatabasePageUrl(slug) {
    const cleanSlug = String(slug ?? '').trim().replace(/^\/+|\/+$/g, '');
    return `/db/${cleanSlug}`;
}

function getRecordFieldValue(record, field) {
    if (isPlainObject(record?.fields) && Object.hasOwn(record.fields, field)) {
        return record.fields[field];
    }
    if (field === 'title' || field === 'id') {
        return record?.[field];
    }
    return undefined;
}

/**
 * Evaluates a structured filter (or array of AND filters) against a database record.
 */
export function matchesRecordFilter(record, filter) {
    if (!filter) {
        return true;
    }

    if (Array.isArray(filter)) {
        return filter.every((clause) => matchesRecordFilter(record, clause));
    }

    if (!isPlainObject(filter) || typeof filter.field !== 'string') {
        return true;
    }

    const value = getRecordFieldValue(record, filter.field);

    if (Object.hasOwn(filter, 'equals')) {
        if (Array.isArray(value)) {
            return Array.isArray(filter.equals)
                ? value.length === filter.equals.length &&
                      value.every((entry, idx) => entry === filter.equals[idx])
                : value.includes(filter.equals);
        }
        return value === filter.equals;
    }

    if (Object.hasOwn(filter, 'notEquals')) {
        return value !== filter.notEquals;
    }

    if (Array.isArray(filter.in)) {
        return filter.in.includes(value);
    }

    if (Object.hasOwn(filter, 'contains')) {
        if (Array.isArray(value)) {
            return value.includes(filter.contains);
        }
        if (typeof value === 'string' && typeof filter.contains === 'string') {
            return value.toLowerCase().includes(filter.contains.toLowerCase());
        }
        return false;
    }

    if (filter.isEmpty === true) {
        return value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0);
    }

    if (filter.isNotEmpty === true) {
        return value !== null && value !== undefined && value !== '' && (!Array.isArray(value) || value.length > 0);
    }

    return true;
}

/**
 * Returns a new array of records sorted by the specified field and direction ('asc' | 'desc').
 */
export function sortDatabaseRecords(records, sortBy, sortDirection = 'asc') {
    const list = Array.isArray(records) ? [...records] : [];
    if (typeof sortBy !== 'string' || sortBy.length === 0) {
        return list;
    }

    const direction = sortDirection === 'desc' ? -1 : 1;

    return list.sort((left, right) => {
        const a = getRecordFieldValue(left, sortBy);
        const b = getRecordFieldValue(right, sortBy);

        const aEmpty = a === null || a === undefined;
        const bEmpty = b === null || b === undefined;
        if (aEmpty && bEmpty) {
            return 0;
        }
        if (aEmpty) {
            return 1;
        }
        if (bEmpty) {
            return -1;
        }

        if (typeof a === 'number' && typeof b === 'number') {
            return (a - b) * direction;
        }

        const aStr = String(a);
        const bStr = String(b);
        if (aStr < bStr) {
            return -1 * direction;
        }
        if (aStr > bStr) {
            return 1 * direction;
        }
        return 0;
    });
}

/**
 * Updates a full-page database's saved view configuration and ensures its stable `/db/<slug>` link.
 */
export function configureFullPageDatabase({ page, viewConfigUpdates } = /** @type {any} */ ({})) {
    if (!isPlainObject(page)) {
        throw new TypeError('page must be an object.');
    }
    if (typeof page.slug !== 'string' || page.slug.trim().length === 0) {
        throw new TypeError('page.slug must be a non-empty string.');
    }
    if (viewConfigUpdates !== undefined && !isPlainObject(viewConfigUpdates)) {
        throw new TypeError('viewConfigUpdates must be an object when provided.');
    }
    if (
        viewConfigUpdates?.sortDirection !== undefined &&
        !VALID_SORT_DIRECTIONS.has(viewConfigUpdates.sortDirection)
    ) {
        throw new RangeError('sortDirection must be "asc" or "desc".');
    }

    const clonedPage = structuredClone(page);
    const mergedViewConfig = {
        ...(isPlainObject(clonedPage.viewConfig) ? clonedPage.viewConfig : {}),
        ...(viewConfigUpdates ? structuredClone(viewConfigUpdates) : {}),
    };

    const result = {
        id: clonedPage.id,
        slug: clonedPage.slug,
        url: buildDatabasePageUrl(clonedPage.slug),
        databaseId: clonedPage.databaseId,
        viewConfig: mergedViewConfig,
    };

    for (const [key, value] of Object.entries(clonedPage)) {
        if (!Object.hasOwn(result, key)) {
            result[key] = value;
        }
    }

    return result;
}

/**
 * Resolves a full-page database route, enforces viewer access before exposing records,
 * and returns the saved view configuration with filtered and sorted records.
 */
export function resolveFullPageDatabase({ url, viewerId, pages, databases } = /** @type {any} */ ({})) {
    const normalizedTarget = normalizeUrl(url);
    const pageList = Array.isArray(pages) ? pages : [];
    const databaseList = Array.isArray(databases) ? databases : [];

    const matchedPage = pageList.find((candidate) => {
        if (!isPlainObject(candidate)) {
            return false;
        }
        const candidateUrl = candidate.url
            ? normalizeUrl(candidate.url)
            : buildDatabasePageUrl(candidate.slug);
        return candidateUrl === normalizedTarget;
    });

    if (!matchedPage) {
        return {
            ok: false,
            code: 'NOT_FOUND',
            url,
            records: [],
        };
    }

    if (
        Array.isArray(matchedPage.allowedViewerIds) &&
        (typeof viewerId !== 'string' || !matchedPage.allowedViewerIds.includes(viewerId))
    ) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            url,
            records: [],
        };
    }

    const database = databaseList.find((candidate) => candidate && candidate.id === matchedPage.databaseId);
    if (!database) {
        return {
            ok: false,
            code: 'NOT_FOUND',
            url,
            records: [],
        };
    }

    if (!canViewDatabase(database, viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            url,
            records: [],
        };
    }

    const viewConfig = isPlainObject(matchedPage.viewConfig)
        ? structuredClone(matchedPage.viewConfig)
        : {};
    const rawRecords = Array.isArray(database.records) ? database.records : [];

    const filteredRecords = rawRecords.filter(
        (record) =>
            canViewRecord(record, viewerId) && matchesRecordFilter(record, viewConfig.filter),
    );
    const sortedRecords = sortDatabaseRecords(
        filteredRecords,
        viewConfig.sortBy,
        viewConfig.sortDirection,
    );

    return {
        ok: true,
        pageId: matchedPage.id,
        url: matchedPage.url ?? buildDatabasePageUrl(matchedPage.slug),
        databaseId: database.id,
        title: database.title,
        viewConfig,
        records: structuredClone(sortedRecords),
    };
}
