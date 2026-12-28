import { canAccessDatabaseRecord, cloneValue, isSafeFieldName } from './49.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function hasUnsafeFields(fields) {
    if (!isPlainObject(fields)) {
        return false;
    }
    return Object.keys(fields).some((field) => !isSafeFieldName(field));
}

function hasUnknownSchemaFields(fields, schema) {
    if (!isPlainObject(schema) || !isPlainObject(fields)) {
        return false;
    }
    return Object.keys(fields).some((field) => !Object.hasOwn(schema, field));
}

function getSchemaDef(schema, field) {
    if (!isPlainObject(schema) || !Object.hasOwn(schema, field)) {
        return null;
    }
    const def = schema[field];
    return isPlainObject(def) ? def : { type: typeof def === 'string' ? def : 'text' };
}

function indexRecordsById(records) {
    const byId = new Map();
    if (!Array.isArray(records)) {
        return byId;
    }
    for (const record of records) {
        if (isPlainObject(record) && isNonEmptyString(record.id)) {
            byId.set(record.id, record);
        }
    }
    return byId;
}

export function reconcileTemplateDefaults({
    defaultFields,
    schema,
    records,
    viewerId,
    filterAccess = true,
} = /** @type {any} */ ({})) {
    if (!isPlainObject(defaultFields)) {
        return {};
    }

    const byId = indexRecordsById(records);
    const reconciled = {};

    for (const [field, rawValue] of Object.entries(defaultFields)) {
        if (!isSafeFieldName(field)) {
            continue;
        }
        if (isPlainObject(schema) && !Object.hasOwn(schema, field)) {
            continue;
        }

        const def = getSchemaDef(schema, field);
        if (def?.type === 'relation') {
            if (!Array.isArray(rawValue)) {
                continue;
            }
            const seen = new Set();
            const kept = [];
            for (const targetId of rawValue) {
                if (!isNonEmptyString(targetId) || seen.has(targetId)) {
                    continue;
                }
                if (byId.size > 0) {
                    const target = byId.get(targetId);
                    if (!target) {
                        continue;
                    }
                    if (isNonEmptyString(def.targetDb) && target.databaseId !== def.targetDb) {
                        continue;
                    }
                    if (filterAccess && !canAccessDatabaseRecord(target, viewerId)) {
                        continue;
                    }
                }
                seen.add(targetId);
                kept.push(targetId);
            }
            reconciled[field] = kept;
            continue;
        }

        if (def?.type === 'status' && Array.isArray(def.options) && def.options.length > 0) {
            if (typeof rawValue !== 'string' || !def.options.includes(rawValue)) {
                continue;
            }
        }

        if (def?.type === 'tags' && Array.isArray(def.options) && def.options.length > 0) {
            if (!Array.isArray(rawValue)) {
                continue;
            }
            reconciled[field] = [...new Set(rawValue.filter((tag) => def.options.includes(tag)))];
            continue;
        }

        reconciled[field] = cloneValue(rawValue);
    }

    return reconciled;
}

export function projectEntryTemplate({ template, schema, records, viewerId } = /** @type {any} */ ({})) {
    if (!isPlainObject(template)) {
        return null;
    }
    const copy = cloneValue(template);
    copy.defaultFields = reconcileTemplateDefaults({
        defaultFields: template.defaultFields,
        schema,
        records,
        viewerId,
        filterAccess: true,
    });
    copy.body = Array.isArray(template.body) ? cloneValue(template.body) : [];
    return copy;
}

export function saveEntryTemplate({ templates, template, schema, records, viewerId } = /** @type {any} */ ({})) {
    if (!Array.isArray(templates)) {
        return { ok: false, error: 'invalid_templates' };
    }
    if (
        !isPlainObject(template) ||
        !isNonEmptyString(template.id) ||
        !isNonEmptyString(template.databaseId) ||
        !isNonEmptyString(template.name)
    ) {
        return { ok: false, error: 'invalid_template' };
    }
    if (template.defaultFields !== undefined && !isPlainObject(template.defaultFields)) {
        return { ok: false, error: 'invalid_default_fields' };
    }
    if (hasUnsafeFields(template.defaultFields)) {
        return { ok: false, error: 'invalid_default_fields' };
    }
    if (template.body !== undefined && !Array.isArray(template.body)) {
        return { ok: false, error: 'invalid_body' };
    }
    if (hasUnknownSchemaFields(template.defaultFields, schema)) {
        return { ok: false, error: 'unknown_field' };
    }

    const existingIndex = templates.findIndex((item) => item && item.id === template.id);
    if (existingIndex !== -1) {
        const existing = templates[existingIndex];
        if (existing.databaseId && existing.databaseId !== template.databaseId) {
            return { ok: false, error: 'database_mismatch' };
        }
        const existingReconciled = reconcileTemplateDefaults({
            defaultFields: existing.defaultFields,
            schema,
            records,
            viewerId,
            filterAccess: false,
        });
        const nextDefaults =
            template.defaultFields !== undefined ? cloneValue(template.defaultFields) : existingReconciled;
        if (isPlainObject(schema) && Array.isArray(records) && template.defaultFields !== undefined) {
            const byId = indexRecordsById(records);
            for (const field of Object.keys(schema)) {
                const def = getSchemaDef(schema, field);
                if (def?.type !== 'relation') {
                    continue;
                }
                const priorIds = Array.isArray(existingReconciled[field]) ? existingReconciled[field] : [];
                const submitted = Array.isArray(nextDefaults[field]) ? nextDefaults[field] : [];
                const submittedSet = new Set(submitted);
                const hidden = priorIds.filter((id) => {
                    if (submittedSet.has(id)) return false;
                    const target = byId.get(id);
                    return (
                        target &&
                        (!isNonEmptyString(def.targetDb) || target.databaseId === def.targetDb) &&
                        !canAccessDatabaseRecord(target, viewerId)
                    );
                });
                if (Object.hasOwn(nextDefaults, field) || hidden.length > 0) {
                    nextDefaults[field] = [...new Set([...submitted, ...hidden])];
                }
            }
        }
        const mergedTemplate = cloneValue({
            ...existing,
            ...template,
            defaultFields: nextDefaults,
            body: template.body !== undefined ? template.body : (existing.body ?? []),
        });
        const nextTemplates = templates.map((item, idx) =>
            idx === existingIndex ? mergedTemplate : cloneValue(item),
        );
        return { ok: true, templates: nextTemplates };
    }

    const normalizedTemplate = cloneValue({
        ...template,
        defaultFields: template.defaultFields ?? {},
        body: template.body ?? [],
    });
    const nextTemplates = [...templates.map((item) => cloneValue(item)), normalizedTemplate];
    return { ok: true, templates: nextTemplates };
}

export function createRecordFromTemplate({
    databaseId,
    templates,
    templateId,
    recordId,
    overrides = /** @type {any} */ ({}),
    schema,
    records,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!isNonEmptyString(databaseId)) {
        return { ok: false, error: 'invalid_database_id' };
    }
    if (!Array.isArray(templates)) {
        return { ok: false, error: 'invalid_templates' };
    }
    if (!isNonEmptyString(templateId)) {
        return { ok: false, error: 'invalid_template_id' };
    }
    if (!isNonEmptyString(recordId)) {
        return { ok: false, error: 'invalid_record_id' };
    }
    if (overrides !== null && overrides !== undefined && !isPlainObject(overrides)) {
        return { ok: false, error: 'invalid_overrides' };
    }
    if (hasUnsafeFields(overrides)) {
        return { ok: false, error: 'invalid_overrides' };
    }

    const template = templates.find((item) => item && item.id === templateId);
    if (!template) {
        return { ok: false, error: 'template_not_found' };
    }
    if (template.databaseId !== databaseId) {
        return { ok: false, error: 'template_not_in_database' };
    }

    const overrideFields = isPlainObject(overrides) ? overrides : {};
    if (hasUnknownSchemaFields(overrideFields, schema)) {
        return { ok: false, error: 'unknown_field' };
    }

    const defaultFields = reconcileTemplateDefaults({
        defaultFields: template.defaultFields,
        schema,
        records,
        viewerId,
        filterAccess: true,
    });
    const mergedFields = {
        ...cloneValue(defaultFields),
        ...cloneValue(overrideFields),
    };

    const body = Array.isArray(template.body) ? cloneValue(template.body) : [];

    return {
        ok: true,
        record: {
            id: recordId,
            databaseId,
            templateId: template.id,
            fields: mergedFields,
            body,
        },
    };
}

export function updateDatabaseRecord({
    records,
    recordId,
    fieldPatch,
    body,
    viewerId,
    schema,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!isNonEmptyString(recordId)) {
        return { ok: false, error: 'invalid_record_id' };
    }
    if (fieldPatch !== undefined && !isPlainObject(fieldPatch)) {
        return { ok: false, error: 'invalid_field_patch' };
    }
    if (hasUnsafeFields(fieldPatch)) {
        return { ok: false, error: 'invalid_field_patch' };
    }
    if (body !== undefined && !Array.isArray(body)) {
        return { ok: false, error: 'invalid_body' };
    }
    if (hasUnknownSchemaFields(fieldPatch, schema)) {
        return { ok: false, error: 'unknown_field' };
    }

    const targetIndex = records.findIndex((item) => item && item.id === recordId);
    if (targetIndex === -1) {
        return { ok: false, error: 'record_not_found' };
    }

    const target = records[targetIndex];
    if (!canAccessDatabaseRecord(target, viewerId)) {
        return { ok: false, error: 'forbidden' };
    }

    const nextRecords = records.map((record, idx) => {
        const copy = cloneValue(record);
        if (idx === targetIndex) {
            if (fieldPatch !== undefined) {
                copy.fields = {
                    ...(isPlainObject(copy.fields) ? copy.fields : {}),
                    ...cloneValue(fieldPatch),
                };
            }
            if (body !== undefined) {
                copy.body = cloneValue(body);
            }
        }
        return copy;
    });

    return { ok: true, records: nextRecords };
}
