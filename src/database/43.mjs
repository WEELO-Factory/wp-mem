import { canEditDatabase, canViewDatabase, canViewRecord } from './40.mjs';
import { validateTypedFieldValue } from './41.mjs';
import { matchesRecordFilter, sortDatabaseRecords } from './42.mjs';

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Renders a document with any embedded database blocks hydrated for the current viewer.
 * Enforces database-level edit/view permissions and record-level visibility while keeping
 * surrounding content blocks intact.
 */
export function renderDocumentWithEmbeddedDatabase({ document, databases, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(document)) {
        throw new TypeError('document must be an object.');
    }

    const databaseList = Array.isArray(databases) ? databases : [];
    const databaseById = new Map(databaseList.map((db) => [db.id, db]));
    const clonedDoc = structuredClone(document);

    const blocks = Array.isArray(clonedDoc.blocks) ? clonedDoc.blocks : [];
    clonedDoc.blocks = blocks.map((block) => {
        if (!isPlainObject(block) || block.type !== 'databaseEmbed') {
            return block;
        }

        const database = databaseById.get(block.databaseId);
        if (!database || !canViewDatabase(database, viewerId)) {
            return {
                ...block,
                editable: false,
                records: [],
            };
        }

        const editable = canEditDatabase(database, viewerId);
        const rawRecords = Array.isArray(database.records) ? database.records : [];
        const filter = block.filter ?? block.viewConfig?.filter ?? null;
        const sortBy = block.sortBy ?? block.viewConfig?.sortBy;
        const sortDirection = block.sortDirection ?? block.viewConfig?.sortDirection ?? 'asc';

        const visibleRecords = rawRecords.filter(
            (record) => canViewRecord(record, viewerId) && matchesRecordFilter(record, filter),
        );
        const orderedRecords = sortDatabaseRecords(visibleRecords, sortBy, sortDirection);

        return {
            ...block,
            editable,
            records: structuredClone(orderedRecords),
        };
    });

    return clonedDoc;
}

/**
 * Applies an in-place field edit to a record referenced by an embedded database block.
 * Rechecks permissions on every write and leaves both the surrounding document and
 * source database untouched when rejected.
 */
export function editEmbeddedDatabaseRecord({
    document,
    databases,
    embedBlockId,
    recordId,
    fieldUpdates,
    viewerId,
} = /** @type {any} */ ({})) {
    const clonedDoc = isPlainObject(document) ? structuredClone(document) : document;
    const clonedDatabases = Array.isArray(databases) ? structuredClone(databases) : [];

    const blocks = Array.isArray(clonedDoc?.blocks) ? clonedDoc.blocks : [];
    const embedBlock = blocks.find(
        (block) => block && block.id === embedBlockId && block.type === 'databaseEmbed',
    );

    if (!embedBlock) {
        return {
            ok: false,
            code: 'EMBED_NOT_FOUND',
            document: clonedDoc,
            databases: clonedDatabases,
        };
    }

    const databaseIndex = clonedDatabases.findIndex(
        (candidate) => candidate && candidate.id === embedBlock.databaseId,
    );
    if (databaseIndex === -1) {
        return {
            ok: false,
            code: 'DATABASE_NOT_FOUND',
            document: clonedDoc,
            databases: clonedDatabases,
        };
    }

    const database = clonedDatabases[databaseIndex];
    if (!canEditDatabase(database, viewerId)) {
        return {
            ok: false,
            code: canViewDatabase(database, viewerId) ? 'READ_ONLY' : 'ACCESS_DENIED',
            document: clonedDoc,
            databases: clonedDatabases,
        };
    }

    const records = Array.isArray(database.records) ? database.records : [];
    const recordIndex = records.findIndex((candidate) => candidate && candidate.id === recordId);
    if (recordIndex === -1) {
        return {
            ok: false,
            code: 'RECORD_NOT_FOUND',
            document: clonedDoc,
            databases: clonedDatabases,
        };
    }

    const targetRecord = records[recordIndex];
    if (!canViewRecord(targetRecord, viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            document: clonedDoc,
            databases: clonedDatabases,
        };
    }

    if (!isPlainObject(fieldUpdates)) {
        return {
            ok: false,
            code: 'INVALID_UPDATES',
            document: clonedDoc,
            databases: clonedDatabases,
        };
    }

    const schemaList = Array.isArray(database.schema)
        ? database.schema
        : Array.isArray(database.fields)
          ? database.fields
          : null;
    if (schemaList) {
        const schemaByKey = new Map(schemaList.map((field) => [field.key, field]));
        const errors = [];
        for (const [key, value] of Object.entries(fieldUpdates)) {
            const fieldDef = schemaByKey.get(key);
            if (!fieldDef) {
                errors.push({
                    field: key,
                    code: 'UNKNOWN_FIELD',
                    message: `Field ${key} is not defined in schema.`,
                });
                continue;
            }
            const error = validateTypedFieldValue(fieldDef, value);
            if (error) {
                errors.push(error);
            }
        }
        if (errors.length > 0) {
            return {
                ok: false,
                code: 'VALIDATION_FAILED',
                errors,
                document: clonedDoc,
                databases: clonedDatabases,
            };
        }
    }

    records[recordIndex] = {
        ...targetRecord,
        fields: {
            ...(isPlainObject(targetRecord.fields) ? targetRecord.fields : {}),
            ...structuredClone(fieldUpdates),
        },
    };

    return {
        ok: true,
        document: clonedDoc,
        databases: clonedDatabases,
    };
}
