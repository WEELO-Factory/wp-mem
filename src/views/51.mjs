import { cloneValue } from './49.mjs';
import { filterDatabaseRecords, validateFilterRules } from './50.mjs';

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim().length > 0;
}

export function saveQuickFilterPreset({ presets, preset, schema } = {}) {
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
        const nextPresets = presets.map((item, idx) =>
            idx === existingIndex ? cloneValue(preset) : cloneValue(item),
        );
        return { ok: true, presets: nextPresets };
    }

    const nextPresets = [...presets.map((item) => cloneValue(item)), cloneValue(preset)];
    return { ok: true, presets: nextPresets };
}

export function applyQuickFilterPreset({
    schema,
    baseFilters = [],
    presets = [],
    activePresetId = null,
    records,
    viewerId,
} = {}) {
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

    const combinedFilters = preset ? [...baseFilters, ...preset.filters] : [...baseFilters];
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
