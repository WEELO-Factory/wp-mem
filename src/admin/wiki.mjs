/**
 * Pure helpers for the workspace Team Wiki view and document review badge (#38).
 * Safe to import in Node unit tests without a DOM.
 */

export const WIKI_SECTIONS = Object.freeze([
	{ key: 'guides', label: 'Guides' },
	{ key: 'policies', label: 'Policies' },
	{ key: 'decisions', label: 'Decisions' },
]);

/**
 * Return a human-readable review status badge label.
 *
 * @param {string|null|undefined} status
 * @returns {string}
 */
export function wikiStatusLabel(status) {
	if (status === 'verified') {
		return 'Verified';
	}
	if (status === 'needs_review') {
		return 'Needs review';
	}
	return 'Unreviewed';
}

/**
 * Format reviewer attribution metadata cleanly.
 *
 * @param {{ reviewedByName?: string|null, reviewedAt?: string|null }|null|undefined} item
 * @returns {string}
 */
export function wikiReviewedSummary(item) {
	if (item?.reviewedByName && item?.reviewedAt) {
		return `Last reviewed by ${item.reviewedByName} on ${item.reviewedAt}`;
	}
	return 'Not yet reviewed.';
}

/**
 * Build an accessible label for a row's review note field.
 *
 * @param {string|null|undefined} title
 * @returns {string}
 */
export function wikiNoteLabel(title) {
	const clean = String(title || '').trim() || '(Untitled)';
	return `Review note for ${clean}`;
}

/**
 * Determine whether the signed-in workspace user can configure the team wiki root (#38, #415).
 *
 * Uses the existing `canEditPages` value so the workspace control matches server `edit_pages`
 * authorization even when page creation (`canCreate`) is controlled by a separate capability.
 *
 * @param {{ canEditPages?: boolean, canCreate?: boolean }|null|undefined} config
 * @returns {boolean}
 */
export function canConfigureWikiRoot(config) {
	return Boolean(config?.canEditPages);
}
