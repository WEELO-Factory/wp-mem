function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Checks whether a viewer is permitted to view a database definition and its records.
 * Fails closed when access controls are configured on the database.
 */
export function canViewDatabase(database, viewerId) {
    if (!isPlainObject(database)) {
        return false;
    }

    const hasAllowedViewers = Array.isArray(database.allowedViewerIds);
    const hasPermissions = isPlainObject(database.permissions);

    if (!hasAllowedViewers && !hasPermissions) {
        return true;
    }

    if (typeof viewerId !== 'string' || viewerId.length === 0) {
        return false;
    }

    if (hasAllowedViewers && !database.allowedViewerIds.includes(viewerId)) {
        return false;
    }

    if (hasPermissions) {
        const editors = Array.isArray(database.permissions.editors) ? database.permissions.editors : [];
        const viewers = Array.isArray(database.permissions.viewers) ? database.permissions.viewers : [];
        if (!editors.includes(viewerId) && !viewers.includes(viewerId)) {
            return false;
        }
    }

    return true;
}

/**
 * Checks whether a viewer is permitted to edit records in a database.
 * Fails closed when edit permissions are configured on the database.
 */
export function canEditDatabase(database, viewerId) {
    if (!isPlainObject(database)) {
        return false;
    }

    if (!canViewDatabase(database, viewerId)) return false;

    if (isPlainObject(database.permissions)) {
        if (typeof viewerId !== 'string' || viewerId.length === 0) {
            return false;
        }
        const editors = Array.isArray(database.permissions.editors) ? database.permissions.editors : [];
        return editors.includes(viewerId);
    }

    if (Array.isArray(database.allowedEditorIds)) {
        if (typeof viewerId !== 'string' || viewerId.length === 0) {
            return false;
        }
        return database.allowedEditorIds.includes(viewerId);
    }

    // A list of readers alone does not grant write access.
    return !Array.isArray(database.allowedViewerIds);
}

/**
 * Checks whether a viewer is permitted to access an individual record.
 */
export function canViewRecord(record, viewerId) {
    if (!isPlainObject(record)) {
        return false;
    }

    if (Array.isArray(record.allowedViewerIds)) {
        if (typeof viewerId !== 'string' || viewerId.length === 0) {
            return false;
        }
        return record.allowedViewerIds.includes(viewerId);
    }

    return true;
}

/**
 * Adds a new record with structured fields and editable page blocks to a database.
 */
export function createDatabaseRecord({ database, record, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }
    if (!isPlainObject(record) || typeof record.id !== 'string' || record.id.trim().length === 0) {
        throw new TypeError('record must be an object with a non-empty string id.');
    }
    if (!canEditDatabase(database, viewerId)) {
        throw new Error('Viewer does not have permission to create records in this database.');
    }

    const existingRecords = Array.isArray(database.records) ? database.records : [];
    if (existingRecords.some((existing) => existing && existing.id === record.id)) {
        throw new Error(`Record ${record.id} already exists in database ${database.id}.`);
    }

    if (record.fields !== undefined && !isPlainObject(record.fields)) {
        throw new TypeError('record.fields must be an object when provided.');
    }
    if (record.blocks !== undefined && !Array.isArray(record.blocks)) {
        throw new TypeError('record.blocks must be an array when provided.');
    }

    const nextDatabase = structuredClone(database);
    const nextRecord = structuredClone(record);
    if (nextRecord.fields === undefined) {
        nextRecord.fields = {};
    }
    if (nextRecord.blocks === undefined) {
        nextRecord.blocks = [];
    }

    nextDatabase.records = Array.isArray(nextDatabase.records)
        ? [...nextDatabase.records, nextRecord]
        : [nextRecord];

    return nextDatabase;
}

/**
 * Updates a record's structured fields and/or page body blocks together inside its database.
 * Missing records are never created; optional revision and edit permissions are enforced.
 */
export function updateRecordPage({
    database,
    recordId,
    fieldUpdates,
    blocks,
    title,
    expectedRevision,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        throw new TypeError('database must be an object.');
    }

    const nextDatabase = structuredClone(database);
    if (!Array.isArray(nextDatabase.records) || typeof recordId !== 'string') {
        return nextDatabase;
    }

    if (!canEditDatabase(database, viewerId)) {
        return nextDatabase;
    }

    const index = nextDatabase.records.findIndex((item) => item && item.id === recordId);
    if (index === -1) {
        return nextDatabase;
    }

    const existing = nextDatabase.records[index];
    if (!canViewRecord(existing, viewerId)) {
        return nextDatabase;
    }

    if (
        expectedRevision !== undefined &&
        existing.revision !== undefined &&
        existing.revision !== expectedRevision
    ) {
        return nextDatabase;
    }

    if (fieldUpdates !== undefined && !isPlainObject(fieldUpdates)) {
        throw new TypeError('fieldUpdates must be an object when provided.');
    }
    if (blocks !== undefined && !Array.isArray(blocks)) {
        throw new TypeError('blocks must be an array when provided.');
    }
    if (title !== undefined && (typeof title !== 'string' || title.trim().length === 0)) {
        throw new TypeError('title must be a non-empty string when provided.');
    }

    const updatedRecord = {
        ...existing,
        fields: {
            ...(isPlainObject(existing.fields) ? existing.fields : {}),
            ...(fieldUpdates ? structuredClone(fieldUpdates) : {}),
        },
    };

    if (title !== undefined) {
        updatedRecord.title = title;
    }
    if (blocks !== undefined) {
        updatedRecord.blocks = structuredClone(blocks);
    }
    if (typeof existing.revision === 'number') {
        updatedRecord.revision = existing.revision + 1;
    }

    nextDatabase.records[index] = updatedRecord;
    return nextDatabase;
}

/**
 * Opens a single record as an editable page together with its database identity,
 * checking access even when the viewer identity is missing.
 */
export function openRecordPage({ database, recordId, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(database)) {
        return {
            ok: false,
            code: 'DATABASE_NOT_FOUND',
            databaseId: null,
            recordId: recordId ?? null,
        };
    }

    if (!canViewDatabase(database, viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            databaseId: database.id,
            recordId,
        };
    }

    const records = Array.isArray(database.records) ? database.records : [];
    const found = records.find((item) => item && item.id === recordId);

    if (!found) {
        return {
            ok: false,
            code: 'RECORD_NOT_FOUND',
            databaseId: database.id,
            recordId,
        };
    }

    if (!canViewRecord(found, viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            databaseId: database.id,
            recordId,
        };
    }

    return {
        ok: true,
        databaseId: database.id,
        databaseTitle: database.title,
        record: structuredClone(found),
    };
}
