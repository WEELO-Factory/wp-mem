import { canAccessDatabaseRecord } from './49.mjs';
import { filterDatabaseRecords } from './50.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function collectSearchableStrings(value, output) {
    if (typeof value === 'string') {
        if (value.length > 0) {
            output.push(value);
        }
        return;
    }
    if (Array.isArray(value)) {
        for (const entry of value) {
            collectSearchableStrings(entry, output);
        }
        return;
    }
    if (isPlainObject(value)) {
        if (typeof value.text === 'string') {
            output.push(value.text);
        }
        if (Array.isArray(value.children)) {
            collectSearchableStrings(value.children, output);
        }
    }
}

function recordMatchesQuery(record, normalizedNeedle) {
    const texts = [];
    if (isPlainObject(record.fields)) {
        for (const fieldValue of Object.values(record.fields)) {
            if (typeof fieldValue === 'string') {
                texts.push(fieldValue);
            } else if (Array.isArray(fieldValue)) {
                for (const item of fieldValue) {
                    if (typeof item === 'string') {
                        texts.push(item);
                    }
                }
            }
        }
    }
    collectSearchableStrings(record.body, texts);
    return texts.some((segment) => segment.toLowerCase().includes(normalizedNeedle));
}

export function searchDatabaseRecords({
    databaseId,
    query = '',
    viewerId,
    baseFilters = [],
    schema,
    items,
} = {}) {
    if (!isNonEmptyString(databaseId)) {
        return { ok: false, error: 'invalid_database_id' };
    }
    if (!Array.isArray(items)) {
        return { ok: false, error: 'invalid_items' };
    }

    const normalizedQuery = typeof query === 'string' ? query.trim() : '';

    const databaseRecords = items.filter((item) => {
        if (!isPlainObject(item)) {
            return false;
        }
        if (item.kind !== undefined && item.kind !== 'record') {
            return false;
        }
        if (item.databaseId !== databaseId) {
            return false;
        }
        return canAccessDatabaseRecord(item, viewerId);
    });

    const filtered = filterDatabaseRecords({
        schema,
        records: databaseRecords,
        filters: baseFilters,
        viewerId,
    });
    if (!filtered.ok) {
        return filtered;
    }

    if (normalizedQuery.length === 0) {
        return {
            query: '',
            records: filtered.records,
        };
    }

    const needle = normalizedQuery.toLowerCase();
    const matched = filtered.records.filter((record) => recordMatchesQuery(record, needle));

    return {
        query: normalizedQuery,
        records: matched,
    };
}
