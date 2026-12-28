import { canAccessDatabaseRecord, cloneValue, isSafeFieldName } from './49.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function dedupeIds(ids) {
    const seen = new Set();
    const result = [];
    for (const id of ids) {
        if (isNonEmptyString(id) && !seen.has(id)) {
            seen.add(id);
            result.push(id);
        }
    }
    return result;
}

export function syncReciprocalRelation({
    records,
    relation,
    recordId,
    field,
    nextLinkedIds,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (
        !isPlainObject(relation) ||
        !isNonEmptyString(relation.sourceDatabaseId) ||
        !isSafeFieldName(relation.sourceField) ||
        !isNonEmptyString(relation.targetDatabaseId) ||
        !isSafeFieldName(relation.targetField)
    ) {
        return { ok: false, error: 'invalid_relation' };
    }
    if (!isNonEmptyString(recordId) || !isSafeFieldName(field)) {
        return { ok: false, error: 'invalid_record_reference' };
    }
    if (!Array.isArray(nextLinkedIds)) {
        return { ok: false, error: 'invalid_linked_ids' };
    }

    const byId = new Map();
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }

    const activeRecord = byId.get(recordId);
    if (!activeRecord) {
        return { ok: false, error: 'record_not_found' };
    }

    let oppositeDatabaseId;
    let oppositeField;
    if (
        activeRecord.databaseId === relation.sourceDatabaseId &&
        field === relation.sourceField
    ) {
        oppositeDatabaseId = relation.targetDatabaseId;
        oppositeField = relation.targetField;
    } else if (
        activeRecord.databaseId === relation.targetDatabaseId &&
        field === relation.targetField
    ) {
        oppositeDatabaseId = relation.sourceDatabaseId;
        oppositeField = relation.sourceField;
    } else {
        return { ok: false, error: 'invalid_relation' };
    }

    if (!canAccessDatabaseRecord(activeRecord, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }

    for (const rawId of nextLinkedIds) {
        if (!isNonEmptyString(rawId)) {
            return { ok: false, error: 'invalid_target_record' };
        }
        const target = byId.get(rawId);
        if (!target || target.databaseId !== oppositeDatabaseId) {
            return { ok: false, error: 'invalid_target_record' };
        }
        if (!canAccessDatabaseRecord(target, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const normalizedNextIds = dedupeIds(nextLinkedIds);
    const nextSet = new Set(normalizedNextIds);

    // Check permissions on any previously linked opposite records that would be modified.
    for (const record of records) {
        if (!isPlainObject(record) || record.databaseId !== oppositeDatabaseId) {
            continue;
        }
        if (record.id === recordId && field === oppositeField) {
            continue;
        }
        const oppositeLinks = record.fields?.[oppositeField];
        const currentlyPointsBack =
            Array.isArray(oppositeLinks) && oppositeLinks.includes(recordId);
        const shouldPointBack = nextSet.has(record.id);
        if (currentlyPointsBack !== shouldPointBack && !canAccessDatabaseRecord(record, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const nextRecords = records.map((record) => {
        const copy = cloneValue(record);

        if (copy.id === recordId) {
            copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
            copy.fields[field] = [...normalizedNextIds];
            if (oppositeDatabaseId !== copy.databaseId || oppositeField === field) {
                return copy;
            }
        }

        if (copy.databaseId === oppositeDatabaseId) {
            if (copy.id === recordId && oppositeField === field) {
                return copy;
            }
            const existingRaw = copy.fields?.[oppositeField];
            const existingLinks = Array.isArray(existingRaw) ? dedupeIds(existingRaw) : [];
            const hasBacklink = existingLinks.includes(recordId);
            const shouldHaveBacklink = nextSet.has(copy.id);

            if (shouldHaveBacklink) {
                copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
                copy.fields[oppositeField] = hasBacklink
                    ? existingLinks
                    : [...existingLinks, recordId];
            } else if (hasBacklink) {
                copy.fields = isPlainObject(copy.fields) ? copy.fields : {};
                copy.fields[oppositeField] = existingLinks.filter((id) => id !== recordId);
            }
        }

        return copy;
    });

    return { ok: true, records: nextRecords };
}

function canEditDatabase(database, editorId) {
    if (!isPlainObject(database)) {
        return false;
    }
    const editors = database.editableBy;
    if (editors === null || editors === undefined) {
        return true;
    }
    if (!Array.isArray(editors) || !isNonEmptyString(editorId)) {
        return false;
    }
    return editors.includes(editorId);
}

function canReadDatabase(database, viewerId) {
    if (!isPlainObject(database)) {
        return false;
    }
    if (canEditDatabase(database, viewerId)) {
        return true;
    }
    const readers = database.readableBy;
    if (readers === null || readers === undefined) {
        return true;
    }
    if (!Array.isArray(readers) || !isNonEmptyString(viewerId)) {
        return false;
    }
    return readers.includes(viewerId);
}

function sanitizeFieldId(raw) {
    return String(raw || '')
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9_-]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 64);
}

export function configureReciprocalRelationSchema({
    databases,
    sourceDatabaseId,
    fields,
    editorId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(databases)) {
        return { ok: false, error: 'invalid_databases' };
    }
    if (!isNonEmptyString(sourceDatabaseId)) {
        return { ok: false, error: 'invalid_source_database_id' };
    }
    if (!Array.isArray(fields)) {
        return { ok: false, error: 'invalid_schema' };
    }

    const byId = new Map();
    for (const db of databases) {
        if (isPlainObject(db) && isNonEmptyString(db.id)) {
            byId.set(db.id, db);
        }
    }

    const sourceDb = byId.get(sourceDatabaseId);
    if (!sourceDb) {
        return { ok: false, error: 'database_not_found' };
    }
    if (!canEditDatabase(sourceDb, editorId)) {
        return { ok: false, error: 'forbidden' };
    }

    const plannedSourceFields = [];
    const targetSchemas = new Map();
    const seenSourceIds = new Set();

    for (const rawField of fields) {
        if (!isPlainObject(rawField) || !isNonEmptyString(rawField.name)) {
            return { ok: false, error: 'invalid_field' };
        }
        const fieldId = sanitizeFieldId(rawField.id || rawField.name);
        if (!isSafeFieldName(fieldId) || seenSourceIds.has(fieldId)) {
            return { ok: false, error: 'invalid_field' };
        }
        seenSourceIds.add(fieldId);

        const nextField = cloneValue(rawField);
        nextField.id = fieldId;

        if (nextField.type === 'relation') {
            const targetDb = byId.get(nextField.targetDb);
            if (!targetDb || !canReadDatabase(targetDb, editorId)) {
                return { ok: false, error: 'invalid_relation_target' };
            }

            const reciprocalName = typeof nextField.reciprocalName === 'string' ? nextField.reciprocalName.trim() : '';
            const reciprocalId = sanitizeFieldId(nextField.reciprocalFieldId || '');

            if (reciprocalName && !reciprocalId) {
                if (!canEditDatabase(targetDb, editorId)) {
                    return { ok: false, error: 'forbidden' };
                }

                if (!targetSchemas.has(targetDb.id)) {
                    targetSchemas.set(
                        targetDb.id,
                        Array.isArray(targetDb.fields) ? cloneValue(targetDb.fields) : [],
                    );
                }
                const targetList = targetSchemas.get(targetDb.id);
                const taken = new Set(targetList.map((item) => item.id));
                let candidateId = sanitizeFieldId(reciprocalName) || `rel_${sanitizeFieldId(sourceDatabaseId)}`;
                const baseId = candidateId;
                let suffix = 2;
                while (taken.has(candidateId)) {
                    candidateId = `${baseId}_${suffix}`;
                    suffix += 1;
                }
                targetList.push({
                    id: candidateId,
                    name: reciprocalName,
                    type: 'relation',
                    targetDb: sourceDatabaseId,
                    reciprocalFieldId: fieldId,
                });
                nextField.reciprocalFieldId = candidateId;
                delete nextField.reciprocalName;
            } else if (reciprocalId) {
                const targetList = targetSchemas.has(targetDb.id)
                    ? targetSchemas.get(targetDb.id)
                    : Array.isArray(targetDb.fields)
                      ? targetDb.fields
                      : [];
                const targetField = targetList.find((item) => item && item.id === reciprocalId);
                if (!targetField || targetField.type !== 'relation' || targetField.targetDb !== sourceDatabaseId) {
                    return { ok: false, error: 'invalid_reciprocal_field' };
                }
                if (targetField.reciprocalFieldId && targetField.reciprocalFieldId !== fieldId) {
                    return { ok: false, error: 'invalid_reciprocal_field' };
                }
                if (!targetField.reciprocalFieldId) {
                    if (!canEditDatabase(targetDb, editorId)) {
                        return { ok: false, error: 'forbidden' };
                    }
                    if (!targetSchemas.has(targetDb.id)) {
                        targetSchemas.set(
                            targetDb.id,
                            Array.isArray(targetDb.fields) ? cloneValue(targetDb.fields) : [],
                        );
                    }
                    const mutableTarget = targetSchemas.get(targetDb.id).find((item) => item.id === reciprocalId);
                    mutableTarget.reciprocalFieldId = fieldId;
                }
                delete nextField.reciprocalName;
            } else {
                delete nextField.reciprocalName;
            }
        }

        plannedSourceFields.push(nextField);
    }

    const nextDatabases = databases.map((db) => {
        const copy = cloneValue(db);
        if (copy.id === sourceDatabaseId) {
            copy.fields = plannedSourceFields;
        } else if (targetSchemas.has(copy.id)) {
            copy.fields = targetSchemas.get(copy.id);
        }
        return copy;
    });

    return { ok: true, databases: nextDatabases };
}
