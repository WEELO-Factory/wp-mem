import { cloneValue } from './49.mjs';
import { filterDatabaseRecords, validateFilterRules } from './50.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

function canAccessPreset(preset, viewerId) {
    if (preset.shared !== false) {
        return true;
    }
    return isNonEmptyString(viewerId) && preset.ownerId === viewerId;
}

export function saveQuickFilterPreset({
    presets,
    preset,
    schema,
    viewerId,
    canEditDatabase = true,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(presets)) {
        return { ok: false, error: 'invalid_presets' };
    }
    if (
        !isPlainObject(preset) ||
        !isNonEmptyString(preset.id) ||
        !isNonEmptyString(preset.databaseId) ||
        !isNonEmptyString(preset.name) ||
        !Array.isArray(preset.filters)
    ) {
        return { ok: false, error: 'invalid_preset' };
    }

    const filterValidation = validateFilterRules(preset.filters, schema);
    if (!filterValidation.ok) {
        return filterValidation;
    }

    const existingIndex = presets.findIndex((item) => item && item.id === preset.id);
    if (existingIndex !== -1) {
        const existing = presets[existingIndex];
        if (existing.databaseId && existing.databaseId !== preset.databaseId) {
            return { ok: false, error: 'database_mismatch' };
        }
        if (isNonEmptyString(viewerId)) {
            if (existing.shared === false) {
                if (existing.ownerId !== viewerId) {
                    return { ok: false, error: 'forbidden' };
                }
                if (preset.shared === true && !canEditDatabase) {
                    return { ok: false, error: 'forbidden' };
                }
            } else {
                if (!canEditDatabase) {
                    return { ok: false, error: 'forbidden' };
                }
                if (
                    preset.shared === false &&
                    (!isNonEmptyString(existing.ownerId) || existing.ownerId !== viewerId)
                ) {
                    return { ok: false, error: 'forbidden' };
                }
            }
        }
        const nextPreset = cloneValue(preset);
        if (existing.ownerId && !nextPreset.ownerId) {
            nextPreset.ownerId = existing.ownerId;
        }
        const nextPresets = presets.map((item, idx) =>
            idx === existingIndex ? nextPreset : cloneValue(item),
        );
        return { ok: true, presets: nextPresets };
    }

    if (isNonEmptyString(viewerId)) {
        if (preset.shared !== false && !canEditDatabase) {
            return { ok: false, error: 'forbidden' };
        }
        if (
            preset.shared === false &&
            isNonEmptyString(preset.ownerId) &&
            preset.ownerId !== viewerId
        ) {
            return { ok: false, error: 'forbidden' };
        }
    }

    const nextPresets = [...presets.map((item) => cloneValue(item)), cloneValue(preset)];
    return { ok: true, presets: nextPresets };
}

export function deleteQuickFilterPreset({
    presets,
    presetId,
    viewerId,
    canEditDatabase = true,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(presets)) {
        return { ok: false, error: 'invalid_presets' };
    }
    if (!isNonEmptyString(presetId)) {
        return { ok: false, error: 'invalid_preset' };
    }
    const existing = presets.find((item) => item && item.id === presetId);
    if (!existing) {
        return { ok: false, error: 'preset_not_found' };
    }
    if (existing.shared === false) {
        if (!isNonEmptyString(viewerId) || existing.ownerId !== viewerId) {
            return { ok: false, error: 'forbidden' };
        }
    } else if (!canEditDatabase) {
        return { ok: false, error: 'forbidden' };
    }
    return {
        ok: true,
        presets: presets
            .filter((item) => !item || item.id !== presetId)
            .map((item) => cloneValue(item)),
    };
}

export function applyQuickFilterPreset({
    schema,
    baseFilters = [],
    presets = [],
    activePresetId = null,
    records,
    viewerId,
} = /** @type {any} */ ({})) {
    if (!Array.isArray(records)) {
        return { ok: false, error: 'invalid_records' };
    }
    if (!Array.isArray(baseFilters)) {
        return { ok: false, error: 'invalid_filters' };
    }
    if (!Array.isArray(presets)) {
        return { ok: false, error: 'invalid_presets' };
    }

    const hasPreset = isNonEmptyString(activePresetId);
    let preset = null;
    if (hasPreset) {
        preset = presets.find((item) => item && item.id === activePresetId);
        if (!preset) {
            return { ok: false, error: 'preset_not_found' };
        }
        if (!canAccessPreset(preset, viewerId)) {
            return { ok: false, error: 'forbidden' };
        }
        if (!Array.isArray(preset.filters)) {
            return { ok: false, error: 'invalid_preset' };
        }
    }

    const scopedRecords =
        preset && isNonEmptyString(preset.databaseId)
            ? records.filter(
                  (record) => !record?.databaseId || record.databaseId === preset.databaseId,
              )
            : records;

    const activePresetFilters = preset
        ? isPlainObject(schema)
            ? preset.filters.filter(
                  (rule) => isPlainObject(rule) && Object.hasOwn(schema, rule.field),
              )
            : preset.filters
        : [];

    const combinedFilters = [...baseFilters, ...activePresetFilters];
    const filtered = filterDatabaseRecords({
        schema,
        records: scopedRecords,
        filters: combinedFilters,
        viewerId,
    });

    if (!filtered.ok) {
        return filtered;
    }

    return {
        activePresetId: preset ? preset.id : null,
        records: filtered.records,
    };
}
