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

export function clampGrantLevel(level, resharing) {
    const allowed = allowedGrantLevels(resharing);
    if (!allowed.length) return 'view';
    return allowed.includes(level) ? level : allowed[0];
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
        return 'Sharing: Page editors (up to ' + grantLevelLabel(resharing.editorMaxLevel || 'view') + ')';
    }
    if (resharing.mode === 'delegates') {
        const count = Array.isArray(resharing.delegates) ? resharing.delegates.length : 0;
        return count > 0
            ? 'Sharing: Selected editors (' + count + ')'
            : 'Sharing: Selected editors (none allowed)';
    }
    return 'Sharing: Owner only';
}

export function delegateLimitNotice(resharing) {
    if (!resharing || typeof resharing !== 'object' || !resharing.canShare || resharing.canManagePolicy) {
        return '';
    }
    return (
        'You can share this page with up to ' +
        grantLevelLabel(resharing.maxGrantLevel || 'view') +
        ' access. Only the page owner or a site administrator can change who can reshare.'
    );
}
