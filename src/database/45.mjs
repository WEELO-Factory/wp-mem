import { canEditDatabase, canViewDatabase, canViewRecord } from './40.mjs';
import { validateTypedFieldValue } from './41.mjs';

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Applies inline table cell edits identified by recordId and field key.
 * Valid edits are saved directly to the underlying records while invalid, unknown,
 * or unauthorized edits are rejected without overwriting prior values or record bodies.
 */
export function applyTableCellEdits({ database, edits, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const nextDatabase = structuredClone(database);
    const editList = Array.isArray(edits) ? edits : [];
    const schemaList = Array.isArray(nextDatabase.schema)
        ? nextDatabase.schema
        : Array.isArray(nextDatabase.fields)
          ? nextDatabase.fields
          : [];
    const schemaByKey = new Map(schemaList.map((field) => [field.key, field]));
    const records = Array.isArray(nextDatabase.records) ? nextDatabase.records : [];
    const recordById = new Map(records.map((record) => [record.id, record]));

    const applied = [];
    const rejected = [];

    const hasEditPermission = canEditDatabase(nextDatabase, viewerId);

    for (const edit of editList) {
        if (!isPlainObject(edit)) {
            continue;
        }
        const { recordId, field, value } = edit;

        if (!hasEditPermission) {
            const code = canViewDatabase(nextDatabase, viewerId) ? 'READ_ONLY' : 'ACCESS_DENIED';
            rejected.push({
                recordId,
                field,
                code,
                message: `Viewer does not have permission to edit field ${field} on record ${recordId}.`,
            });
            continue;
        }

        const targetRecord = recordById.get(recordId);
        if (!targetRecord) {
            rejected.push({
                recordId,
                field,
                code: 'UNKNOWN_RECORD',
                message: `Record ${recordId} does not exist.`,
            });
            continue;
        }

        if (!canViewRecord(targetRecord, viewerId)) {
            rejected.push({
                recordId,
                field,
                code: 'ACCESS_DENIED',
                message: `Viewer does not have permission to edit record ${recordId}.`,
            });
            continue;
        }

        const fieldDef = schemaByKey.get(field);
        if (!fieldDef) {
            rejected.push({
                recordId,
                field,
                code: 'UNKNOWN_FIELD',
                message: `Field ${field} is not defined in schema.`,
            });
            continue;
        }

        const validationError = validateTypedFieldValue(fieldDef, value);
        if (validationError) {
            rejected.push({
                recordId,
                field,
                code: validationError.code,
                message: validationError.message,
            });
            continue;
        }

        if (!isPlainObject(targetRecord.fields)) {
            targetRecord.fields = {};
        }
        const clonedValue = structuredClone(value);
        targetRecord.fields[field] = clonedValue;
        applied.push({
            recordId,
            field,
            value: structuredClone(clonedValue),
        });
    }

    return {
        database: nextDatabase,
        applied,
        rejected,
    };
}

/**
 * Projects a database into a table view for the requested columns directly from saved records.
 */
export function buildTableView({ database, columns, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const schemaFallback = Array.isArray(database.schema)
        ? database.schema.map((field) => field.key)
        : Array.isArray(database.fields)
          ? database.fields.map((field) => field.key)
          : [];
    const columnList = Array.isArray(columns) ? [...columns] : schemaFallback;

    const canViewDb = canViewDatabase(database, viewerId);
    const records = canViewDb && Array.isArray(database.records) ? database.records : [];

    const rows = records
        .filter((record) => canViewRecord(record, viewerId))
        .map((record) => {
            const cells = {};
            const recordFields = isPlainObject(record.fields) ? record.fields : {};
            for (const col of columnList) {
                cells[col] =
                    Object.hasOwn(recordFields, col) && recordFields[col] !== undefined
                        ? structuredClone(recordFields[col])
                        : null;
            }
            return {
                recordId: record.id,
                title: record.title,
                cells,
            };
        });

    return {
        databaseId: database.id,
        columns: columnList,
        rows,
    };
}
