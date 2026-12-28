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

function fieldTypeOf(schema, field) {
    if (!isPlainObject(schema) || !Object.hasOwn(schema, field)) {
        return null;
    }
    const entry = schema[field];
    if (typeof entry === 'string') {
        return entry;
    }
    if (isPlainObject(entry) && typeof entry.type === 'string') {
        return entry.type;
    }
    return null;
}

function resolvePersonName(people, id) {
    if (id === null || id === undefined || id === '') {
        return '';
    }
    if (Array.isArray(people)) {
        const match = people.find((person) => person && String(person.id) === String(id));
        return match?.name ? String(match.name) : '';
    }
    if (isPlainObject(people) && Object.hasOwn(people, String(id))) {
        return String(people[String(id)]);
    }
    return '';
}

function recordMatchesQuery(record, normalizedNeedle, { schema, accessibleItems, people } = /** @type {any} */ ({})) {
    const texts = [];
    if (isPlainObject(record.fields)) {
        for (const [fieldName, fieldValue] of Object.entries(record.fields)) {
            const type = fieldTypeOf(schema, fieldName);
            if (type === 'relation') {
                const ids = Array.isArray(fieldValue) ? fieldValue : [];
                for (const targetId of ids) {
                    const target = accessibleItems?.get(targetId);
                    const title = target?.fields?.title ?? target?.title;
                    if (typeof title === 'string' && title.length > 0) {
                        texts.push(title);
                    }
                }
                continue;
            }
            if (type === 'person') {
                const ids = Array.isArray(fieldValue) ? fieldValue : [fieldValue];
                for (const pid of ids) {
                    const name = resolvePersonName(people, pid);
                    if (name.length > 0) {
                        texts.push(name);
                    }
                }
                continue;
            }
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
    people,
} = /** @type {any} */ ({})) {
    if (!isNonEmptyString(databaseId)) {
        return { ok: false, error: 'invalid_database_id' };
    }
    if (!Array.isArray(items)) {
        return { ok: false, error: 'invalid_items' };
    }

    const normalizedQuery = typeof query === 'string' ? query.trim() : '';
    const accessibleItems = new Map();
    for (const item of items) {
        if (isPlainObject(item) && item.id !== undefined && canAccessDatabaseRecord(item, viewerId)) {
            accessibleItems.set(item.id, item);
        }
    }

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
    const matched = filtered.records.filter((record) =>
        recordMatchesQuery(record, needle, { schema, accessibleItems, people }),
    );

    return {
        query: normalizedQuery,
        records: matched,
    };
}
