const ISO_DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Validates that a value is a strict YYYY-MM-DD calendar date (e.g., rejects 2026-02-30 and 2026-06-31).
 */
export function isValidDateString(value) {
    if (typeof value !== 'string') {
        return false;
    }
    const match = ISO_DATE_PATTERN.exec(value);
    if (!match) {
        return false;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);

    if (month < 1 || month > 12 || day < 1 || day > 31) {
        return false;
    }

    const date = new Date(Date.UTC(year, month - 1, day));
    return (
        date.getUTCFullYear() === year &&
        date.getUTCMonth() === month - 1 &&
        date.getUTCDate() === day
    );
}

/**
 * Validates a single typed value against a schema field definition.
 * Returns null when valid, or a structured field error `{ field, code, message }`.
 */
export function validateTypedFieldValue(fieldDef, value) {
    const key = fieldDef.key;

    if (value === null || value === undefined) {
        if (fieldDef.required) {
            return {
                field: key,
                code: 'REQUIRED_FIELD',
                message: `Field ${key} is required.`,
            };
        }
        return null;
    }

    switch (fieldDef.type) {
        case 'date': {
            if (!isValidDateString(value)) {
                return {
                    field: key,
                    code: 'INVALID_DATE',
                    message: `Field ${key} must be a valid YYYY-MM-DD date.`,
                };
            }
            return null;
        }
        case 'number': {
            if (typeof value !== 'number' || !Number.isFinite(value)) {
                return {
                    field: key,
                    code: 'INVALID_NUMBER',
                    message: `Field ${key} must be a finite number.`,
                };
            }
            return null;
        }
        case 'text': {
            if (typeof value !== 'string') {
                return {
                    field: key,
                    code: 'INVALID_TEXT',
                    message: `Field ${key} must be a string.`,
                };
            }
            return null;
        }
        case 'status': {
            const options = Array.isArray(fieldDef.options) ? fieldDef.options : null;
            if (typeof value !== 'string' || (options && !options.includes(value))) {
                return {
                    field: key,
                    code: 'INVALID_STATUS',
                    message: options
                        ? `Field ${key} must be one of ${options.join(', ')}.`
                        : `Field ${key} must be a valid status.`,
                };
            }
            return null;
        }
        case 'person': {
            const members = Array.isArray(fieldDef.members) ? fieldDef.members : null;
            if (
                typeof value !== 'string' ||
                value.trim().length === 0 ||
                (members && !members.includes(value))
            ) {
                return {
                    field: key,
                    code: 'INVALID_PERSON',
                    message: `Field ${key} must be a valid workspace member.`,
                };
            }
            return null;
        }
        case 'tag':
        case 'tags': {
            const options = Array.isArray(fieldDef.options) ? fieldDef.options : null;
            if (
                !Array.isArray(value) ||
                value.some((tag) => typeof tag !== 'string' || (options && !options.includes(tag)))
            ) {
                return {
                    field: key,
                    code: 'INVALID_TAG',
                    message: `Field ${key} contains an unknown tag.`,
                };
            }
            return null;
        }
        default: {
            return {
                field: key,
                code: 'UNSUPPORTED_FIELD_TYPE',
                message: `Field ${key} has unsupported type ${String(fieldDef.type)}.`,
            };
        }
    }
}

/**
 * Validates typed record values against a schema and stamps creator / editor metadata.
 * Preserves existing records unchanged when any validation error occurs.
 */
export function saveTypedRecord({
    schema,
    existingRecord = null,
    recordId,
    values,
    actorId,
    timestamp,
} = /** @type {any} */ ({})) {
    const preservedRecord = existingRecord ? structuredClone(existingRecord) : null;
    const schemaList = Array.isArray(schema) ? schema : [];
    const schemaByKey = new Map(schemaList.map((field) => [field.key, field]));
    const errors = [];

    if (!isPlainObject(values)) {
        return {
            ok: false,
            record: preservedRecord,
            errors: [
                {
                    field: '_record',
                    code: 'INVALID_VALUES',
                    message: 'Record values must be an object.',
                },
            ],
        };
    }

    for (const [key, value] of Object.entries(values)) {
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

    if (!preservedRecord) {
        for (const fieldDef of schemaList) {
            if (
                fieldDef.required === true &&
                !Object.hasOwn(values, fieldDef.key) &&
                !Object.hasOwn(fieldDef, 'default')
            ) {
                errors.push({
                    field: fieldDef.key,
                    code: 'REQUIRED_FIELD',
                    message: `Field ${fieldDef.key} is required.`,
                });
            }
        }
    }

    if (errors.length > 0) {
        return {
            ok: false,
            record: preservedRecord,
            errors,
        };
    }

    const effectiveTimestamp =
        typeof timestamp === 'string' && timestamp.length > 0
            ? timestamp
            : new Date().toISOString();

    const baseFields = preservedRecord && isPlainObject(preservedRecord.fields)
        ? structuredClone(preservedRecord.fields)
        : {};

    if (!preservedRecord) {
        for (const fieldDef of schemaList) {
            if (Object.hasOwn(fieldDef, 'default') && !Object.hasOwn(values, fieldDef.key)) {
                baseFields[fieldDef.key] = structuredClone(fieldDef.default);
            }
        }
    }

    const mergedFields = { ...baseFields };
    for (const [key, value] of Object.entries(values)) {
        if (value !== undefined) {
            mergedFields[key] = structuredClone(value);
        }
    }

    const nextRecord = preservedRecord
        ? {
              ...preservedRecord,
              id: preservedRecord.id ?? recordId,
              fields: mergedFields,
              createdBy: preservedRecord.createdBy ?? actorId,
              createdAt: preservedRecord.createdAt ?? effectiveTimestamp,
              updatedBy: actorId,
              updatedAt: effectiveTimestamp,
          }
        : {
              id: recordId,
              fields: mergedFields,
              createdBy: actorId,
              createdAt: effectiveTimestamp,
              updatedBy: actorId,
              updatedAt: effectiveTimestamp,
          };

    return {
        ok: true,
        record: nextRecord,
    };
}
