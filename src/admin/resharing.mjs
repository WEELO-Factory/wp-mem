/**
 * Pure presentation and option-clamping helpers for per-document resharing policy (#355).
 *
 * Safe to import under Node with zero DOM/window dependencies.
 */

export const ALL_GRANT_LEVELS = ['view', 'comment', 'edit'];

export const RESHARING_MODES = [
    { value: 'owner_only', label: 'Owner and administrators only' },
    { value: 'editors', label: 'Page editors' },
    { value: 'delegates', label: 'Selected editors' },
];

export function grantLevelLabel(level) {
    if (level === 'comment') return 'Can comment';
    if (level === 'edit') return 'Can edit';
    return 'Can view';
}

export function allowedGrantLevels(resharing) {
    if (!resharing || typeof resharing !== 'object') {
        return [...ALL_GRANT_LEVELS];
    }
    if (!Array.isArray(resharing.allowedGrantLevels)) {
        return [];
    }
    return ALL_GRANT_LEVELS.filter((level) => resharing.allowedGrantLevels.includes(level));
}

export function allowedGrantOptions(resharing) {
    return allowedGrantLevels(resharing).map((value) => ({
        value,
        label: grantLevelLabel(value),
    }));
}

/**
 * Resolve available grant options for the Share dialog, excluding `comment`
 * on databases and on documents whose WordPress discussion setting is closed (#59, #60).
 *
 * @param {{ resharing?: object | null, isDatabase?: boolean, commentsOpen?: boolean }} state
 * @returns {Array<{ value: string, label: string }>}
 */
export function grantOptionsForShare({ resharing = null, isDatabase = false, commentsOpen = true } = {}) {
    const levels = allowedGrantLevels(resharing).filter(
        (value) => !(value === 'comment' && (isDatabase || commentsOpen === false))
    );
    return levels.map((value) => ({
        value,
        label: grantLevelLabel(value),
    }));
}

export function clampGrantLevel(level, resharing, { isDatabase = false, commentsOpen = true } = {}) {
    const allowed = grantOptionsForShare({ resharing, isDatabase, commentsOpen }).map(({ value }) => value);
    if (!allowed.length) return 'view';
    return allowed.includes(level) ? level : allowed[0];
}

/**
 * Explain why `Can comment` is currently unavailable in the Share dialog when
 * comments are closed on a document, without disclosing discussion settings to
 * callers whose policy ceiling cannot grant comments anyway (#59, #60).
 *
 * @param {{ resharing?: { canManagePolicy?: boolean, canShare?: boolean, maxGrantLevel?: string, allowedGrantLevels?: string[] } | null, isDatabase?: boolean, commentsOpen?: boolean }} [state]
 * @returns {string}
 */
export function closedCommentsShareNotice({ resharing = null, isDatabase = false, commentsOpen = true } = {}) {
    if (isDatabase || commentsOpen !== false) {
        return '';
    }
    if (!resharing || typeof resharing !== 'object') {
        return '';
    }
    if (resharing.canManagePolicy) {
        return 'Comments are closed on this page, so Can comment is unavailable until you enable comments.';
    }
    if (resharing.canShare && (resharing.maxGrantLevel === 'comment' || resharing.maxGrantLevel === 'edit')) {
        return 'Comments are closed on this page, so Can comment is unavailable until a page owner or site administrator enables comments.';
    }
    return '';
}

/**
 * Format the readable label for a grant, invite, or link row in Share,
 * surfacing when a stored `comment` item is temporarily view-only due to closed comments.
 *
 * @param {Record<string, any>} item
 * @returns {string}
 */
export function formatShareItemSummary(item) {
    if (!item || typeof item !== 'object') {
        return '';
    }
    const name = item.name || item.email || item.label || 'Link ' + (item.tokenPrefix || '');
    const baseState = item.status || item.level || 'view';
    const commentsDegraded = item.level === 'comment' && item.effectiveLevel === 'view';
    if (!commentsDegraded) {
        return `${name} · ${baseState}`;
    }
    return item.status
        ? `${name} · ${baseState} · view only while comments are closed`
        : `${name} · ${baseState} (view only while comments are closed)`;
}

/**
 * Derive Share row UI controls from the server-computed per-record `actions`
 * object (falling back cleanly for legacy payloads without `actions`) (#355).
 *
 * @param {Record<string, any>} item
 * @param {{ group?: string, resharing?: object | null, isDatabase?: boolean, commentsOpen?: boolean }} options
 * @returns {{ canRevoke: boolean, canUpdate: boolean, showLevelSelect: boolean, selectOptions: Array<{ value: string, label: string, disabled?: boolean }>, reason: string }}
 */
export function shareItemActions(item, { group = 'grants', resharing = null, isDatabase = false, commentsOpen = true } = {}) {
    const actions = item && typeof item.actions === 'object' && item.actions !== null ? item.actions : null;
    const canRevoke = actions ? Boolean(actions.canRevoke) : true;
    const reason = actions && typeof actions.reason === 'string' ? actions.reason : '';

    if (group !== 'grants') {
        return {
            canRevoke,
            canUpdate: false,
            showLevelSelect: false,
            selectOptions: [],
            reason,
        };
    }

    const fallbackLevels = grantOptionsForShare({ resharing, isDatabase, commentsOpen }).map(({ value }) => value);
    const allowedLevels = actions && Array.isArray(actions.allowedLevels)
        ? ALL_GRANT_LEVELS.filter((lvl) => actions.allowedLevels.includes(lvl))
        : fallbackLevels;
    const canUpdate = actions ? Boolean(actions.canUpdate) && allowedLevels.length > 0 : allowedLevels.length > 0;
    const currentLevel = typeof item?.level === 'string' ? item.level : 'view';
    const showLevelSelect = canUpdate && allowedLevels.some((lvl) => lvl !== currentLevel);

    const selectOptions = [];
    if (showLevelSelect) {
        if (!allowedLevels.includes(currentLevel)) {
            selectOptions.push({
                value: currentLevel,
                label:
                    currentLevel === 'comment' && commentsOpen === false
                        ? grantLevelLabel(currentLevel) + ' (comments closed)'
                        : grantLevelLabel(currentLevel),
                disabled: true,
            });
        }
        for (const value of allowedLevels) {
            selectOptions.push({ value, label: grantLevelLabel(value) });
        }
    }

    return {
        canRevoke,
        canUpdate,
        showLevelSelect,
        selectOptions,
        reason,
    };
}

export function resharingStatusText(resharing) {
    if (!resharing || typeof resharing !== 'object') {
        return '';
    }
    if (!resharing.canShare) {
        return 'Resharing restricted to the page owner';
    }
    if (!resharing.canManagePolicy) {
        return 'You can share up to ' + grantLevelLabel(resharing.maxGrantLevel || 'view');
    }
    if (resharing.mode === 'editors') {
        return 'Resharing: Page editors (up to ' + grantLevelLabel(resharing.editorMaxLevel || 'view') + ')';
    }
    if (resharing.mode === 'delegates') {
        const count = Array.isArray(resharing.delegates) ? resharing.delegates.length : 0;
        return count > 0
            ? 'Resharing: Selected editors (' + count + ')'
            : 'Resharing: Selected editors (none allowed)';
    }
    return 'Resharing: Owner only';
}

export function delegateLimitNotice(resharing) {
    if (!resharing || typeof resharing !== 'object' || !resharing.canShare || resharing.canManagePolicy) {
        return '';
    }
    return (
        'You can share this page with up to ' +
        grantLevelLabel(resharing.maxGrantLevel || 'view') +
        ' access. You can change or revoke items you created within that limit; only the page owner or a site administrator can change who can reshare or modify higher-level access.'
    );
}
