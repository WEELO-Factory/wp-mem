/**
 * Pure four-level object permission helpers for the wp-mem workspace UI (#353).
 *
 * Safe to import under Node with zero DOM/window dependencies.
 */

export const EFFECTIVE_LEVELS = Object.freeze(['read', 'comment', 'edit', 'manage']);
export const GRANT_LEVELS = Object.freeze(['view', 'comment', 'edit']);

const ACTION_RANKS = Object.freeze({
	read: 1,
	view: 1,
	comment: 2,
	edit: 3,
	manage: 4,
	share: 4,
});

const LABELS = Object.freeze({
	none: 'No access',
	read: 'Read',
	comment: 'Comment',
	edit: 'Can edit',
	manage: 'Manage',
});

/**
 * Normalize a storable content grant level ('view', 'comment', 'edit').
 * A content grant can never confer management rights.
 *
 * @param {unknown} level
 * @returns {'view' | 'comment' | 'edit' | ''}
 */
export function normalizeGrantLevel(level) {
	if (typeof level !== 'string') {
		return '';
	}
	const value = level.trim().toLowerCase();
	if (value === 'read' || value === 'view') {
		return 'view';
	}
	if (value === 'comment' || value === 'edit') {
		return value;
	}
	return '';
}

/**
 * Resolve the single effective level for an object from verified access flags.
 * Fails closed whenever read access is absent.
 *
 * @param {{ read?: boolean, comment?: boolean, edit?: boolean, manage?: boolean, share?: boolean } | null | undefined} access
 * @returns {'none' | 'read' | 'comment' | 'edit' | 'manage'}
 */
export function effectiveAccessLevel(access) {
	if (!access || typeof access !== 'object' || !access.read) {
		return 'none';
	}
	if (access.manage ?? access.share) {
		return 'manage';
	}
	if (access.edit) {
		return 'edit';
	}
	if (access.comment) {
		return 'comment';
	}
	return 'read';
}

/**
 * Human-readable label for an effective access level.
 *
 * @param {string} level
 * @returns {string}
 */
export function accessLevelLabel(level) {
	return LABELS[level] || LABELS.none;
}

/**
 * Check whether an access flags object authorizes a requested action.
 *
 * @param {{ read?: boolean, comment?: boolean, edit?: boolean, manage?: boolean, share?: boolean } | null | undefined} access
 * @param {string} action
 * @returns {boolean}
 */
export function canPerformAction(access, action) {
	if (!access || typeof access !== 'object' || !access.read || typeof action !== 'string') {
		return false;
	}
	const normalized = action.trim().toLowerCase();
	if (!Object.hasOwn(ACTION_RANKS, normalized)) {
		return false;
	}
	if (normalized === 'read' || normalized === 'view') {
		return true;
	}
	if (normalized === 'comment') {
		return Boolean(access.comment);
	}
	if (normalized === 'edit') {
		return Boolean(access.edit);
	}
	if (normalized === 'share') {
		return Boolean(access.share ?? access.manage);
	}
	return Boolean(access.manage ?? access.share);
}
