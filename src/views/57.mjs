import { cloneValue, isSafeFieldName } from './49.mjs';
import { createRecordFromTemplate } from './56.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function canAccessTemplate(template, viewerId) {
    if (!isPlainObject(template)) {
        return false;
    }
    if (Array.isArray(template.allowedViewerIds)) {
        return isNonEmptyString(viewerId) && template.allowedViewerIds.includes(viewerId);
    }
    if (template.shared === false && isNonEmptyString(template.ownerId)) {
        return isNonEmptyString(viewerId) && template.ownerId === viewerId;
    }
    return true;
}

export function listRowTemplateOptions({ databaseId, templates = [], viewerId } = /** @type {any} */ ({})) {
    const options = [{ id: null, name: 'Blank page', isBlank: true }];
    if (!isNonEmptyString(databaseId) || !Array.isArray(templates)) {
        return options;
    }

    for (const template of templates) {
        if (
            !isPlainObject(template) ||
            !isNonEmptyString(template.id) ||
            !isNonEmptyString(template.name) ||
            template.databaseId !== databaseId
        ) {
            continue;
        }
        if (!canAccessTemplate(template, viewerId)) {
            continue;
        }
        options.push({
            id: template.id,
            name: template.name,
            isBlank: false,
        });
    }

    return options;
}

export function addDatabaseRow({
    databaseId,
    records,
    templates = [],
    templateId = null,
    newRecordId,
    title,
    overrides = /** @type {any} */ ({}),
    viewerId,
    schema,
} = /** @type {any} */ ({})) {
    if (!isNonEmptyString(databaseId)) {
        return { ok: false, error: 'invalid_database_id' };
    }
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!Array.isArray(templates)) {
        return { ok: false, error: 'invalid_templates' };
    }
    if (!isNonEmptyString(newRecordId)) {
        return { ok: false, error: 'invalid_record_id' };
    }
    if (overrides !== null && overrides !== undefined && !isPlainObject(overrides)) {
        return { ok: false, error: 'invalid_overrides' };
    }
    if (
        isPlainObject(overrides) &&
        Object.keys(overrides).some((field) => !isSafeFieldName(field))
    ) {
        return { ok: false, error: 'invalid_overrides' };
    }
    if (records.some((record) => record && record.id === newRecordId)) {
        return { ok: false, error: 'duplicate_record_id' };
    }

    const fieldOverrides = {
        ...(isPlainObject(overrides) ? cloneValue(overrides) : {}),
        ...(title !== undefined ? { title } : {}),
    };

    let newRecord;
    if (templateId === null || templateId === undefined) {
        newRecord = {
            id: newRecordId,
            databaseId,
            templateId: null,
            fields: fieldOverrides,
            body: [],
        };
    } else {
        const template = templates.find((item) => item && item.id === templateId);
        if (template && !canAccessTemplate(template, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
        const created = createRecordFromTemplate({
            databaseId,
            templates,
            templateId,
            recordId: newRecordId,
            overrides: fieldOverrides,
            schema,
        });
        if (!created.ok) {
            return created;
        }
        newRecord = created.record;
    }

    const nextRecords = [...records.map((record) => cloneValue(record)), newRecord];
    return { ok: true, records: nextRecords };
}
