/**
 * wp-mem Workspace Sharing, Discussions, Mentions, Presence & Conflict UI (#86).
 *
 * Exports pure testable logic (`pageControls`, `acceptRevision`).
 * Safe to import under Node with zero top-level DOM/window access and zero
 * cross-module imports.
 */

export const HEARTBEAT_INTERVAL_MS = 10_000;
const PRESENCE_TTL_SECONDS = 30;
export const MAX_BACKOFF_MS = 30_000;

/**
 * Determine which page-header collaboration controls may be rendered for the
 * current user's verified capabilities on a page.
 *
 * Fails closed whenever read access is absent: losing read access immediately
 * removes all stale controls (discuss, edit, share, presence).
 *
 * @param {{ read?: boolean, comment?: boolean, edit?: boolean, share?: boolean } | null | undefined} capabilities
 * @returns {{ discuss: boolean, edit: boolean, share: boolean, presence: boolean }}
 */
export function pageControls(capabilities) {
	if (!capabilities || typeof capabilities !== 'object' || !capabilities.read) {
		return {
			discuss: false,
			edit: false,
			share: false,
			presence: false,
		};
	}

	const canEdit = Boolean(capabilities.edit);
	const canComment = Boolean(capabilities.comment);
	const canShare = Boolean(capabilities.manage || capabilities.share);

	return {
		discuss: canComment || canEdit,
		edit: canEdit,
		share: canShare,
		presence: canEdit,
	};
}

/**
 * Decide whether an incoming server revision may automatically replace the
 * local editor state.
 *
 * - A stale or equal server revision (`remoteRevision <= localRevision`) is
 *   NEVER accepted.
 * - A dirty local draft (`draftDirty === true`) is NEVER silently replaced;
 *   callers must surface the explicit conflict resolution UI instead.
 *
 * @param {{ draftDirty?: boolean, localRevision?: number, remoteRevision?: number } | null | undefined} state
 * @returns {boolean}
 */
export function acceptRevision(state) {
	if (!state || typeof state !== 'object') {
		return false;
	}
	const localRevision = Number(state.localRevision);
	const remoteRevision = Number(state.remoteRevision);
	if (!Number.isFinite(localRevision) || !Number.isFinite(remoteRevision)) {
		return false;
	}
	if (Boolean(state.draftDirty)) {
		return false;
	}
	return remoteRevision > localRevision;
}

/**
 * Filter active presence entries against a controlled clock (seconds).
 *
 * @param {Array<{ sessionId?: string, userId?: number, lastSeen?: number }>} participants
 * @param {number} nowSeconds
 * @param {number} ttlSeconds
 */
export function filterActivePresence(participants, nowSeconds, ttlSeconds = PRESENCE_TTL_SECONDS) {
	if (!Array.isArray(participants)) {
		return [];
	}
	return participants.filter((entry) => {
		if (!entry || typeof entry !== 'object') {
			return false;
		}
		const lastSeen = Number(entry.lastSeen || 0);
		return Number.isFinite(lastSeen) && nowSeconds - lastSeen <= ttlSeconds;
	});
}

/**
 * Extract active `@query` mention token immediately preceding caret position.
 *
 * @param {string} text
 * @param {number} caretIndex
 * @returns {{ start: number, end: number, query: string } | null}
 */
export function extractMentionQuery(text, caretIndex) {
	const value = String(text || '');
	const pos = Math.max(0, Math.min(Number(caretIndex || 0), value.length));
	const before = value.slice(0, pos);
	const match = /(^|[\s([{"'])@([a-zA-Z0-9._-]{0,32})$/.exec(before);
	if (!match) {
		return null;
	}
	const query = match[2];
	const atIndex = pos - query.length - 1;
	return {
		start: atIndex,
		end: pos,
		query,
	};
}

export function encodePageMentions(content, mentions) {
	let text = String(content || '');
	if (!text || !Array.isArray(mentions) || mentions.length === 0) {
		return text;
	}
	const pages = mentions
		.filter((m) => m && m.type === 'page' && Number(m.id) > 0 && typeof m.label === 'string' && m.label.trim())
		.sort((a, b) => b.label.length - a.label.length);
	for (const page of pages) {
		const label = page.label.trim();
		const token = `[[page:${Number(page.id)}]]`;
		text = text.split('@' + label).join(token).split(label).join(token);
	}
	return text;
}

export function randomSessionId(userId) {
	const rand = Math.random().toString(36).slice(2, 10);
	return `wm_${Number(userId || 0)}_${Date.now().toString(36)}_${rand}`;
}
