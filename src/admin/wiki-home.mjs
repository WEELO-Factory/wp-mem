/**
 * Pure helpers for reversible multi-home wiki pages (#38, #492).
 * Safe to import in Node unit tests without a DOM.
 */

import { WIKI_SECTIONS } from './wiki.mjs';

/**
 * Return the ordered list of wiki sections to display for an index payload.
 *
 * Legacy curated roots render guides, policies, and decisions. Opted-in wiki homes
 * also include uncategorized readable descendants under Pages.
 *
 * @param {{ includeUncategorized?: boolean, sections?: Record<string, unknown[]> }|null|undefined} index
 * @returns {Array<{ key: string, label: string }>}
 */
export function visibleWikiSections(index) {
	const sections = [...WIKI_SECTIONS];
	if (index?.includeUncategorized || (index?.sections?.uncategorized?.length ?? 0) > 0) {
		sections.push({ key: 'uncategorized', label: 'Pages' });
	}
	return sections;
}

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
 * @param {{ isRoot?: boolean, inWiki?: boolean, category?: string|null, reviewStatus?: string|null }|null|undefined} wiki
 * @returns {boolean}
 */
export function shouldShowWikiStatusBar(wiki) {
	return Boolean(wiki && (wiki.isRoot || wiki.inWiki || wiki.category || wiki.reviewStatus));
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
