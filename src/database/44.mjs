import { canEditDatabase, canViewDatabase, canViewRecord } from './40.mjs';
import { validateTypedFieldValue } from './41.mjs';
import { matchesRecordFilter, sortDatabaseRecords } from './42.mjs';

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Resolves multiple linked views against a single source database without duplicating records.
 */
export function resolveLinkedDatabaseViews({ database, views, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const viewList = Array.isArray(views) ? views : [];
    const canViewDb = canViewDatabase(database, viewerId);
    const sourceRecords = canViewDb && Array.isArray(database.records) ? database.records : [];

    return viewList.map((view) => {
        const matchingRecords = sourceRecords.filter(
            (record) =>
                (canViewRecord(record, viewerId)) &&
                matchesRecordFilter(record, view.filter),
        );
        const orderedRecords = sortDatabaseRecords(
            matchingRecords,
            view.sortBy,
            view.sortDirection ?? 'asc',
        );

        return {
            viewId: view.viewId,
            pageId: view.pageId,
            name: view.name,
            databaseId: database.id,
            records: structuredClone(orderedRecords),
        };
    });
}

/**
 * Updates a record in the source database from a linked view and re-evaluates all linked views
 * so filter membership updates immediately across every page referencing that database.
 */
export function updateRecordViaLinkedView({
    database,
    views,
    sourceViewId,
    recordId,
    fieldUpdates,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const nextDatabase = structuredClone(database);
    const viewList = Array.isArray(views) ? views : [];
    const sourceView = viewList.find((view) => view && view.viewId === sourceViewId);

    const canEdit = canEditDatabase(nextDatabase, viewerId);
    const records = Array.isArray(nextDatabase.records) ? nextDatabase.records : [];
    const recordIndex = records.findIndex((record) => record && record.id === recordId);

    if (
        sourceView &&
        canEdit &&
        recordIndex !== -1 &&
        isPlainObject(fieldUpdates) &&
        (canViewRecord(records[recordIndex], viewerId)) &&
        matchesRecordFilter(records[recordIndex], sourceView.filter)
    ) {
        const schemaList = Array.isArray(nextDatabase.schema)
            ? nextDatabase.schema
            : Array.isArray(nextDatabase.fields)
              ? nextDatabase.fields
              : null;
        let isValid = true;
        if (schemaList) {
            const schemaByKey = new Map(schemaList.map((field) => [field.key, field]));
            for (const [key, value] of Object.entries(fieldUpdates)) {
                const fieldDef = schemaByKey.get(key);
                if (!fieldDef || validateTypedFieldValue(fieldDef, value) !== null) {
                    isValid = false;
                    break;
                }
            }
        }

        if (isValid) {
            const current = records[recordIndex];
            records[recordIndex] = {
                ...current,
                fields: {
                    ...(isPlainObject(current.fields) ? current.fields : {}),
                    ...structuredClone(fieldUpdates),
                },
            };
        }
    }

    return {
        database: nextDatabase,
        views: resolveLinkedDatabaseViews({
            database: nextDatabase,
            views: viewList,
            viewerId,
        }),
    };
}

/**
 * Detaches an embedded/linked database view block from a specific page without touching
 * other pages or the underlying source databases.
 */
export function removeEmbeddedView({ pages, databases, pageId, embedBlockId } = /** @type {any} */ ({})) {
    const nextPages = Array.isArray(pages) ? structuredClone(pages) : [];
    const nextDatabases = Array.isArray(databases) ? structuredClone(databases) : [];

    for (const page of nextPages) {
        if (!page || page.id !== pageId || !Array.isArray(page.blocks)) {
            continue;
        }

        page.blocks = page.blocks.filter((block) => {
            if (!block || block.id !== embedBlockId) {
                return true;
            }
            const isEmbedBlock =
                block.type === 'linkedDatabaseView' || block.type === 'databaseEmbed';
            return !isEmbedBlock;
        });
    }

    return {
        pages: nextPages,
        databases: nextDatabases,
    };
}
