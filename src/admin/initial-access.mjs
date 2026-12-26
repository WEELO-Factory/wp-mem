/**
 * Pure state and validation helpers for parent initial-access policies (#354).
 *
 * Safe to import under Node with zero top-level DOM/window access.
 */

export const AUDIENCE_OPTIONS = [
    { value: 'private', label: 'Private (default)' },
    { value: 'members', label: 'Specific members' },
    { value: 'parent_collaborators', label: 'Parent collaborators' },
];

export const LEVEL_OPTIONS = [
    { value: 'view', label: 'Can view' },
    { value: 'comment', label: 'Can comment' },
    { value: 'edit', label: 'Can edit' },
];

export const PARENT_LEVEL_OPTIONS = [
    { value: 'match', label: 'Match parent access' },
    { value: 'view', label: 'Can view' },
    { value: 'comment', label: 'Can comment' },
    { value: 'edit', label: 'Can edit' },
];

const VALID_AUDIENCES = new Set(['private', 'members', 'parent_collaborators']);
const VALID_LEVELS = new Set(['view', 'comment', 'edit']);
const VALID_PARENT_LEVELS = new Set(['match', 'view', 'comment', 'edit']);

/**
 * Validate a parent policy draft before sending it to the REST API.
 *
 * @param {{ audience?: string, grants?: Array<{ userId?: number, level?: string }>, defaultLevel?: string } | null | undefined} draft
 * @returns {{ ok: boolean, error: string }}
 */
export function validatePolicyDraft(draft) {
    if (!draft || typeof draft !== 'object') {
        return { ok: false, error: 'Policy configuration is required.' };
    }
    const audience = String(draft.audience || '').trim().toLowerCase();
    if (!VALID_AUDIENCES.has(audience)) {
        return {
            ok: false,
            error: 'Choose Private, Specific members, or Parent collaborators.',
        };
    }
    if (audience === 'members') {
        const grants = Array.isArray(draft.grants) ? draft.grants : [];
        if (grants.length === 0) {
            return { ok: false, error: 'Add at least one workspace member.' };
        }
        const seen = new Set();
        for (const entry of grants) {
            const uid = Number(entry?.userId);
            const level = String(entry?.level || '').trim().toLowerCase();
            if (!Number.isInteger(uid) || uid <= 0) {
                return { ok: false, error: 'Select a valid workspace member.' };
            }
            if (seen.has(uid)) {
                return { ok: false, error: 'Each member may appear only once.' };
            }
            if (!VALID_LEVELS.has(level)) {
                return { ok: false, error: 'Choose view, comment, or edit access.' };
            }
            seen.add(uid);
        }
    }
    if (audience === 'parent_collaborators') {
        const cap = String(draft.defaultLevel || 'match').trim().toLowerCase();
        if (!VALID_PARENT_LEVELS.has(cap)) {
            return { ok: false, error: 'Choose a valid collaborator access level.' };
        }
    }
    return { ok: true, error: '' };
}

/**
 * Convert a validated UI policy draft into the exact REST API request payload.
 *
 * @param {{ audience: string, grants?: Array<{ userId: number, level: string }>, defaultLevel?: string }} draft
 * @returns {Record<string, unknown>}
 */
export function buildPolicyPayload(draft) {
    const audience = String(draft?.audience || 'private').trim().toLowerCase();
    if (audience === 'members') {
        return {
            audience: 'members',
            grants: (Array.isArray(draft.grants) ? draft.grants : []).map((g) => ({
                userId: Number(g.userId),
                level: String(g.level || 'view').trim().toLowerCase(),
            })),
        };
    }
    if (audience === 'parent_collaborators') {
        return {
            audience: 'parent_collaborators',
            defaultLevel: String(draft.defaultLevel || 'match').trim().toLowerCase(),
        };
    }
    return { audience: 'private' };
}

/**
 * Compute the effective creation-time audience preview when the creator toggles
 * the explicit private override before saving a new page.
 *
 * @param {{ applied?: boolean, canOverridePrivate?: boolean, parentTitle?: string, effectiveAudience?: string, grants?: Array<Record<string, any>>, summary?: string } | null | undefined} preview Server preview payload.
 * @param {boolean} keepPrivate Whether the creator selected a private exception.
 * @returns {{ effectiveAudience: string, applied: boolean, canOverridePrivate: boolean, grants: Array<Record<string, any>>, summary: string }}
 */
export function effectiveCreationPreview(preview, keepPrivate = false) {
    const fallback = {
        effectiveAudience: 'private',
        applied: false,
        canOverridePrivate: false,
        grants: [],
        summary: 'Private draft — only you and workspace editors can see this page until shared or published.',
    };
    if (!preview || typeof preview !== 'object') {
        return fallback;
    }
    const baseApplied = Boolean(preview.applied);
    const canOverride = Boolean(preview.canOverridePrivate || baseApplied);
    if (keepPrivate && canOverride) {
        const parentTitle = String(preview.parentTitle || '').trim();
        return {
            effectiveAudience: 'private',
            applied: false,
            canOverridePrivate: true,
            grants: [],
            summary: parentTitle
                ? `Private exception — parent sharing from "${parentTitle}" will not be applied.`
                : 'Private exception — parent sharing will not be applied.',
        };
    }
    return {
        effectiveAudience: String(preview.effectiveAudience || 'private'),
        applied: baseApplied,
        canOverridePrivate: canOverride,
        grants: Array.isArray(preview.grants) ? preview.grants : [],
        summary: String(preview.summary || fallback.summary),
    };
}
