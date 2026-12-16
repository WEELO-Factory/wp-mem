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

export function saveEntryTemplate({ templates, template, schema } = {}) {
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
        const nextTemplates = templates.map((item, idx) =>
            idx === existingIndex ? cloneValue(template) : cloneValue(item),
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
    overrides = {},
    schema,
} = {}) {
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

    const defaultFields = isPlainObject(template.defaultFields) ? template.defaultFields : {};
    const overrideFields = isPlainObject(overrides) ? overrides : {};
    const mergedFields = {
        ...cloneValue(defaultFields),
        ...cloneValue(overrideFields),
    };

    if (hasUnknownSchemaFields(mergedFields, schema)) {
        return { ok: false, error: 'unknown_field' };
    }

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
} = {}) {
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
