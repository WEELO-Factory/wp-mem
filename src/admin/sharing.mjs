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

/**
 * Determine whether the current viewer's resolved permissions allow opening
 * Discuss directly to a requested discussion target (`comment` or `note`).
 *
 * Separate note permissions: private editorial notes strictly require `edit`
 * access; public page comments require `read` access on a non-database page.
 *
 * @param {{ read?: boolean, comment?: boolean, edit?: boolean } | null | undefined} access
 * @param {{ scope?: string, threadId?: string|number } | null | undefined} target
 * @param {boolean} isDatabase
 * @returns {boolean}
 */
export function canOpenDiscussionTarget(access, target, isDatabase = false) {
	if (isDatabase || !access || typeof access !== 'object' || !access.read) {
		return false;
	}
	if (!target || typeof target !== 'object') {
		return false;
	}
	const rawId = target.threadId === null || target.threadId === undefined ? '' : String(target.threadId).trim();
	if (!rawId) {
		return false;
	}
	if (target.scope === 'note') {
		return Boolean(access.edit);
	}
	if (target.scope === 'comment') {
		return true;
	}
	return false;
}

function findCommentNode(comments, targetId) {
	if (!Array.isArray(comments)) {
		return null;
	}
	for (const item of comments) {
		if (!item || typeof item !== 'object') {
			continue;
		}
		if (String(item.id) === targetId) {
			return item;
		}
		const nested = findCommentNode(item.replies, targetId);
		if (nested) {
			return nested;
		}
	}
	return null;
}

/**
 * Resolve which Discuss tab, resolved-notes filter, and exact thread ID should
 * be focused for a loaded `/discussions` response and ephemeral target.
 *
 * @param {{ canEdit?: boolean, comments?: Array<object>, notes?: Array<object> } | null | undefined} data
 * @param {{ scope?: string, threadId?: string|number } | null | undefined} target
 * @returns {{ tab: 'comments'|'notes', showResolved: boolean, found: boolean, scope: 'comment'|'note'|null, threadId: string|null }}
 */
export function resolveDiscussionFocusPlan(data, target) {
	const fallback = {
		tab: 'comments',
		showResolved: false,
		found: false,
		scope: null,
		threadId: null,
	};
	if (!data || typeof data !== 'object' || !target || typeof target !== 'object') {
		return fallback;
	}
	const rawId = target.threadId === null || target.threadId === undefined ? '' : String(target.threadId).trim();
	if (!rawId) {
		return fallback;
	}

	if (target.scope === 'note') {
		if (!data.canEdit) {
			return fallback;
		}
		const notes = Array.isArray(data.notes) ? data.notes : [];
		for (const note of notes) {
			if (!note || typeof note !== 'object') {
				continue;
			}
			const isResolved = note.status === 'resolved';
			if (String(note.id) === rawId) {
				return {
					tab: 'notes',
					showResolved: isResolved,
					found: true,
					scope: 'note',
					threadId: String(note.id),
				};
			}
			const reply = Array.isArray(note.replies)
				? note.replies.find((r) => r && String(r.id) === rawId)
				: null;
			if (reply) {
				return {
					tab: 'notes',
					showResolved: isResolved,
					found: true,
					scope: 'note',
					threadId: String(reply.id),
				};
			}
		}
		return {
			tab: 'notes',
			showResolved: false,
			found: false,
			scope: null,
			threadId: null,
		};
	}

	if (target.scope === 'comment') {
		const match = /^(?:comment-)?([1-9]\d*)$/.exec(rawId);
		if (!match) {
			return fallback;
		}
		const normalizedId = match[1];
		const found = findCommentNode(data.comments, normalizedId);
		if (!found) {
			return fallback;
		}
		return {
			tab: 'comments',
			showResolved: false,
			found: true,
			scope: 'comment',
			threadId: String(found.id),
		};
	}

	return fallback;
}

/**
 * Scroll and focus the matching discussion thread element strictly inside the
 * Discuss modal container.
 *
 * @param {ParentNode | null | undefined} container
 * @param {'comment'|'note'|null} scope
 * @param {string|number|null} threadId
 * @returns {Element | null}
 */
export function focusDiscussionElement(container, scope, threadId) {
	if (!container || typeof container.querySelectorAll !== 'function' || !scope || !threadId) {
		return null;
	}
	const wantScope = String(scope);
	const wantId = String(threadId);
	const candidates = Array.from(container.querySelectorAll('[data-wm-discussion-scope][data-wm-thread-id]'));
	const element = candidates.find(
		(el) => el?.dataset?.wmDiscussionScope === wantScope && el?.dataset?.wmThreadId === wantId
	);
	if (!element) {
		return null;
	}
	element.scrollIntoView?.({ block: 'center' });
	element.focus?.({ preventScroll: true });
	return element;
}
