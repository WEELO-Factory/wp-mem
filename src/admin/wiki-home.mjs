/**
 * Pure helpers for reversible multi-home wiki pages (#38, #492).
 * Safe to import in Node unit tests without a DOM.
 */

export { resolveWikiSections as visibleWikiSections } from './wiki.mjs';

/**
 * Determine whether the Turn into wiki / Undo wiki action should be shown on a page.
 *
 * @param {{ postType?: string, wiki?: { isHome?: boolean, canManageHome?: boolean }|null }|null|undefined} page
 * @returns {{ visible: boolean, enabled: boolean, label: string, action: 'enable'|'disable' }}
 */
export function wikiHomeToggleSpec(page) {
	const visible = page?.postType === 'page' && Boolean(page?.wiki?.canManageHome);
	const enabled = Boolean(page?.wiki?.isHome);
	return {
		visible,
		enabled,
		label: enabled ? 'Undo wiki' : 'Turn into wiki',
		action: enabled ? 'disable' : 'enable',
	};
}

/**
 * Determine whether the workspace reader should render the generated wiki home index
 * alongside a page's authored content.
 *
 * Skips rendering when the page already embeds `[wp_mem_wiki_index]` to prevent
 * displaying two indexes on the same page.
 *
 * @param {{ postType?: string, wiki?: { isHome?: boolean, hasEmbeddedIndex?: boolean }|null }|null|undefined} page
 * @returns {boolean}
 */
export function shouldRenderWikiHomeIndex(page) {
	return (
		page?.postType === 'page' &&
		Boolean(page?.wiki?.isHome) &&
		!page?.wiki?.hasEmbeddedIndex
	);
}

/**
 * Determine whether the document WikiStatusBar should render on a page.
 *
 * Ordinary pages that only carry `canManageHome` (so editors see Turn into wiki)
 * do not render an empty review status bar.
 *
 * @param {{ canManageHome?: boolean, isRoot?: boolean, inWiki?: boolean, rootPageId?: number, category?: string|null, section?: string|null, reviewStatus?: string|null }|null|undefined} wiki
 * @param {{ rootPageId?: number, tab?: string }|null} [origin] Inventory from which the reader opened the page.
 * @returns {boolean}
 */
export function shouldShowWikiStatusBar(wiki, origin) {
	if (!wiki) return false;
	if (wiki.isRoot || wiki.inWiki || wiki.category || wiki.section || wiki.reviewStatus) return true;
	// Legacy Home omits uncategorized pages. Their inventory rows still open
	// the original document, where editors can make the first review.
	return Boolean(wiki.rootPageId && wiki.rootPageId === origin?.rootPageId &&
		(origin.tab === 'all_pages' || origin.tab === 'owned'));
}

/**
 * Build SelectControl options for switching between readable wiki homes.
 *
 * @param {Array<{ id?: number, title?: string }>|null|undefined} homes
 * @returns {Array<{ label: string, value: string }>}
 */
export function wikiHomeOptions(homes) {
	if (!Array.isArray(homes)) {
		return [];
	}
	return homes
		.filter((home) => Number(home?.id) > 0)
		.map((home) => ({
			label: String(home.title || '').trim() || '(Untitled)',
			value: String(home.id),
		}));
}
