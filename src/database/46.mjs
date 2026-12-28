import { canEditDatabase, canViewDatabase, canViewRecord } from './40.mjs';

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Projects a user-defined database into a compact list layout showing only titles and
 * selected fields (capped to `maxVisibleFields`), omitting page bodies and unselected fields
 * while retaining rows whose selected fields are unset.
 */
export function buildCompactListView({
    database,
    selectedFields,
    maxVisibleFields,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const requestedFields = Array.isArray(selectedFields) ? selectedFields : [];
    const limit =
        typeof maxVisibleFields === 'number' && Number.isFinite(maxVisibleFields)
            ? Math.max(0, Math.floor(maxVisibleFields))
            : requestedFields.length;
    const visibleFields = requestedFields.slice(0, limit);

    const canViewDb = canViewDatabase(database, viewerId);
    const records = canViewDb && Array.isArray(database.records) ? database.records : [];

    const items = records
        .filter((record) => canViewRecord(record, viewerId))
        .map((record) => {
            const recordFields = isPlainObject(record.fields) ? record.fields : {};
            return {
                recordId: record.id,
                title: record.title,
                fields: visibleFields.map((key) => ({
                    key,
                    value:
                        Object.hasOwn(recordFields, key) && recordFields[key] !== undefined
                            ? structuredClone(recordFields[key])
                            : null,
                })),
            };
        });

    return {
        databaseId: database.id,
        layout: 'compact-list',
        items,
    };
}

/**
 * Renames a record opened from a compact list, updating the source database and
 * returning the refreshed compact list with row order preserved.
 */
export function renameRecordInCompactList({
    database,
    selectedFields,
    maxVisibleFields,
    recordId,
    newTitle,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const nextDatabase = structuredClone(database);
    const hasValidTitle = typeof newTitle === 'string' && newTitle.trim().length > 0;
    const canEdit = canEditDatabase(nextDatabase, viewerId);

    if (hasValidTitle && canEdit && Array.isArray(nextDatabase.records)) {
        const index = nextDatabase.records.findIndex((record) => record && record.id === recordId);
        if (
            index !== -1 &&
            (canViewRecord(nextDatabase.records[index], viewerId))
        ) {
            nextDatabase.records[index] = {
                ...nextDatabase.records[index],
                title: newTitle,
            };
        }
    }

    return {
        database: nextDatabase,
        list: buildCompactListView({
            database: nextDatabase,
            selectedFields,
            maxVisibleFields,
            viewerId,
        }),
    };
}
