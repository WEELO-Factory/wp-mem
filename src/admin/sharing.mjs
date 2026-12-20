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
 * Stable scoped DOM identifier for a rendered discussion message or reply.
 *
 * @param {'comment'|'note'} scope
 * @param {string|number} id
 * @returns {string}
 */
export function discussionItemKey(scope, id) {
	const value = id === null || id === undefined ? '' : String(id).trim();
	if (!value) {
		return '';
	}
	return `${scope === 'note' ? 'note' : 'comment'}:${value}`;
}

/**
 * Recheck whether the viewer's resolved page access permits opening Discuss
 * for an ephemeral read-route discussion target.
 *
 * Fails closed whenever read access is absent, on databases, or when a
 * non-editor targets private editorial notes.
 *
 * @param {{ read?: boolean, comment?: boolean, edit?: boolean } | null | undefined} access
 * @param {{ scope?: string, threadId?: string, messageId?: string, eventId?: string } | null | undefined} target
 * @param {boolean} [isDatabase]
 * @returns {boolean}
 */
export function canOpenDiscussionTarget(access, target, isDatabase = false) {
	if (isDatabase || !access || typeof access !== 'object' || !access.read) {
		return false;
	}
	if (!target || typeof target !== 'object') {
		return false;
	}
	if (target.scope === 'note') {
		return Boolean(access.edit);
	}
	if (target.scope === 'comment') {
		return Boolean(access.read);
	}
	return false;
}

function normalizeCommentLookupId(raw) {
	const text = raw === null || raw === undefined ? '' : String(raw).trim();
	if (!text) {
		return '';
	}
	const prefixed = /^(?:comment-|c-)(\d+)$/.exec(text);
	if (prefixed) {
		return String(Number(prefixed[1]));
	}
	if (/^\d+$/.test(text)) {
		return String(Number(text));
	}
	return text;
}

function normalizeNoteLookupId(raw) {
	const text = raw === null || raw === undefined ? '' : String(raw).trim();
	if (!text) {
		return '';
	}
	if (/^(?:n-|nr-)/.test(text)) {
		return text.replace(/^(?:n-|nr-)/, '');
	}
	return text;
}

function findCommentNode(nodes, lookupId) {
	if (!Array.isArray(nodes) || !lookupId) {
		return null;
	}
	for (const node of nodes) {
		if (!node || typeof node !== 'object') {
			continue;
		}
		if (normalizeCommentLookupId(node.id) === lookupId) {
			return node;
		}
		const nested = findCommentNode(node.replies, lookupId);
		if (nested) {
			return nested;
		}
	}
	return null;
}

function findNoteNode(notes, lookupId) {
	if (!Array.isArray(notes) || !lookupId) {
		return null;
	}
	for (const note of notes) {
		if (!note || typeof note !== 'object') {
			continue;
		}
		const showResolved = note.status === 'resolved';
		if (Array.isArray(note.replies)) {
			for (const reply of note.replies) {
				if (reply && typeof reply === 'object' && normalizeNoteLookupId(reply.id) === lookupId) {
					return { item: reply, showResolved };
				}
			}
		}
		if (normalizeNoteLookupId(note.id) === lookupId) {
			return { item: note, showResolved };
		}
	}
	return null;
}

/**
 * Resolve an ephemeral discussion target against the loaded `/discussions` payload.
 *
 * Locates top-level comments, nested replies, open/resolved editorial notes, and
 * note replies while enforcing editor-only note boundaries and reporting deleted
 * targets safely.
 *
 * @param {{ canEdit?: boolean, comments?: Array<object>, notes?: Array<object> } | null | undefined} data
 * @param {{ scope?: string, threadId?: string, messageId?: string, eventId?: string } | null | undefined} target
 * @returns {{ allowed: boolean, tab: 'comments'|'notes', found: boolean, showResolved: boolean, targetKey: string|null, missing: boolean }}
 */
export function resolveDiscussionTarget(data, target) {
	const denied = {
		allowed: false,
		tab: 'comments',
		found: false,
		showResolved: false,
		targetKey: null,
		missing: false,
	};
	if (!data || typeof data !== 'object' || !target || typeof target !== 'object') {
		return denied;
	}

	if (target.scope === 'note') {
		if (!data.canEdit) {
			return denied;
		}
		const candidates = [target.messageId, target.eventId, target.threadId]
			.map(normalizeNoteLookupId)
			.filter(Boolean);
		if (!candidates.length) {
			return {
				allowed: true,
				tab: 'notes',
				found: false,
				showResolved: false,
				targetKey: null,
				missing: false,
			};
		}
		for (const candidate of candidates) {
			const match = findNoteNode(data.notes, candidate);
			if (match) {
				return {
					allowed: true,
					tab: 'notes',
					found: true,
					showResolved: match.showResolved,
					targetKey: discussionItemKey('note', match.item.id),
					missing: false,
				};
			}
		}
		return {
			allowed: true,
			tab: 'notes',
			found: false,
			showResolved: false,
			targetKey: null,
			missing: true,
		};
	}

	if (target.scope === 'comment') {
		const candidates = [target.messageId, target.eventId, target.threadId]
			.map(normalizeCommentLookupId)
			.filter(Boolean);
		if (!candidates.length) {
			return {
				allowed: true,
				tab: 'comments',
				found: false,
				showResolved: false,
				targetKey: null,
				missing: false,
			};
		}
		for (const candidate of candidates) {
			const match = findCommentNode(data.comments, candidate);
			if (match) {
				return {
					allowed: true,
					tab: 'comments',
					found: true,
					showResolved: false,
					targetKey: discussionItemKey('comment', match.id),
					missing: false,
				};
			}
		}
		return {
			allowed: true,
			tab: 'comments',
			found: false,
			showResolved: false,
			targetKey: null,
			missing: true,
		};
	}

	return denied;
}

/**
 * Scoped Discuss focus helper: locates the exact comment/reply/note node inside
 * the Discuss container, scrolls it into view, and applies accessible focus.
 *
 * @param {Element | null | undefined} container Scoped Discuss container element.
 * @param {string | null | undefined} targetKey Matching `data-wm-discussion-item` key.
 * @returns {boolean} True when the target element was found and focused.
 */
export function focusDiscussionItem(container, targetKey) {
	if (!container || typeof container.querySelectorAll !== 'function' || !targetKey) {
		return false;
	}
	const key = String(targetKey);
	let target = null;
	for (const node of container.querySelectorAll('[data-wm-discussion-item]')) {
		if (node && typeof node.getAttribute === 'function' && node.getAttribute('data-wm-discussion-item') === key) {
			target = node;
			break;
		}
	}
	if (!target) {
		return false;
	}
	if (typeof target.hasAttribute === 'function' && !target.hasAttribute('tabindex')) {
		target.setAttribute?.('tabindex', '-1');
	}
	target.scrollIntoView?.({ block: 'center', inline: 'nearest' });
	if (typeof target.focus === 'function') {
		try {
			target.focus({ preventScroll: true });
		} catch {
			target.focus();
		}
	}
	return true;
}
