/**
 * wp-mem Workspace Sharing, Discussions, Mentions, Presence & Conflict UI (#86).
 *
 * Exports pure testable logic (`pageControls`, `acceptRevision`, presence helpers).
 * Safe to import under Node without DOM or window access.
 */

import { describeCommentAvailability } from '../collaboration/63.mjs';

export const HEARTBEAT_INTERVAL_MS = 10_000;
export const ROSTER_POLL_INTERVAL_MS = 2_500;
export const PRESENCE_TTL_SECONDS = 30;
export const MAX_BACKOFF_MS = 30_000;

function normalizeSelection(selection) {
	if (!selection || typeof selection !== 'object') {
		return null;
	}
	const rawStart = Number(selection.start);
	const rawEnd = Number(selection.end);
	if (!Number.isFinite(rawStart) || !Number.isFinite(rawEnd)) {
		return null;
	}
	const start = Math.max(0, Math.floor(rawStart));
	const end = Math.max(0, Math.floor(rawEnd));
	return {
		start: Math.min(start, end),
		end: Math.max(start, end),
	};
}

/**
 * Resolve the active editor presence mode from workspace route and modal state.
 *
 * Opening "Edit together" (`dialog === 'live'`) from reading view is an active
 * editing session just like the block editor route (`routeView === 'edit'`).
 * Readers without an active editor retain `'viewing'`.
 *
 * @param {{ routeView?: string, dialog?: string | null } | null | undefined} state
 * @returns {'editing' | 'viewing'}
 */
export function presenceMode(state) {
	if (!state || typeof state !== 'object') {
		return 'viewing';
	}
	return state.routeView === 'edit' || state.dialog === 'live' ? 'editing' : 'viewing';
}

/**
 * Build the presence heartbeat request payload from workspace state and cursor.
 *
 * Readers in `'viewing'` mode always clear block cursor and selection fields so
 * stale positions never leak after closing an editor.
 *
 * @param {{ routeView?: string, dialog?: string | null, sessionId?: string, cursor?: { blockId?: string, blockLabel?: string, selection?: { start: number, end: number } | null } }} state
 * @returns {{ session_id: string, mode: 'editing' | 'viewing', block_id: string, block_label: string, selection: { start: number, end: number } | null }}
 */
export function buildPresencePayload(state) {
	const input = state && typeof state === 'object' ? state : {};
	const mode = presenceMode(input);
	const cursor = input.cursor && typeof input.cursor === 'object' ? input.cursor : {};
	const isEditing = mode === 'editing';

	return {
		session_id: String(input.sessionId || ''),
		mode,
		block_id: isEditing ? String(cursor.blockId || '') : '',
		block_label: isEditing ? String(cursor.blockLabel || '') : '',
		selection: isEditing ? normalizeSelection(cursor.selection) : null,
	};
}

/**
 * Filter, deduplicate, and normalize active presence entries against a
 * server-anchored clock so stale peers expire cleanly without clock-skew bugs
 * and viewing readers never display stale editing cursors.
 *
 * @param {{ participants?: Array<Record<string, any>>, serverTime?: number | null, requestedAtMs?: number | null, receivedAtMs?: number | null, nowMs?: number, ttlSeconds?: number }} state
 * @returns {Array<Record<string, any>>}
 */
export function activePresenceRoster(state) {
	if (!state || typeof state !== 'object' || !Array.isArray(state.participants)) {
		return [];
	}
	const ttlSeconds = Number.isFinite(Number(state.ttlSeconds)) ? Number(state.ttlSeconds) : PRESENCE_TTL_SECONDS;
	const hasServerTime =
		state.serverTime !== null && state.serverTime !== undefined && Number.isFinite(Number(state.serverTime));
	// A delayed response must not grant an old roster another full TTL on delivery.
	const sampledAtMs = state.requestedAtMs ?? state.receivedAtMs;
	const hasSampleTime = sampledAtMs != null && Number.isFinite(Number(sampledAtMs));
	const nowMs =
		state.nowMs !== null && state.nowMs !== undefined && Number.isFinite(Number(state.nowMs))
			? Number(state.nowMs)
			: Date.now();

	const effectiveNowSeconds =
		hasServerTime && hasSampleTime
			? Number(state.serverTime) + Math.max(0, (nowMs - Number(sampledAtMs)) / 1000)
			: hasServerTime
				? Number(state.serverTime)
				: Math.floor(nowMs / 1000);

	const active = filterActivePresence(state.participants, effectiveNowSeconds, ttlSeconds);
	const bySession = new Map();
	for (const entry of active) {
		const sessionId = String(entry.sessionId || '');
		if (!sessionId) {
			continue;
		}
		const mode = entry.mode === 'editing' ? 'editing' : 'viewing';
		const isEditing = mode === 'editing';
		bySession.set(sessionId, {
			...entry,
			mode,
			blockId: isEditing ? String(entry.blockId || '') : '',
			blockLabel: isEditing ? String(entry.blockLabel || '') : '',
			selection: isEditing ? normalizeSelection(entry.selection) : null,
		});
	}
	return Array.from(bySession.values());
}

/**
 * Format one participant entry for the live collaborators roster or status line.
 *
 * @param {{ name?: string, mode?: string, blockLabel?: string } | null | undefined} participant
 * @returns {string}
 */
export function formatPresenceParticipant(participant) {
	if (!participant || typeof participant !== 'object') {
		return '';
	}
	const name = String(participant.name || '').trim();
	const mode = participant.mode === 'editing' ? 'editing' : participant.mode === 'viewing' ? 'viewing' : '';
	const blockLabel = mode === 'editing' ? String(participant.blockLabel || '').trim() : '';
	return [name, mode, blockLabel].filter(Boolean).join(' · ');
}

/**
 * Determine which page-header collaboration controls may be rendered for the
 * current user's verified capabilities on a page.
 *
 * Fails closed whenever read access is absent: losing read access immediately
 * removes all stale controls (discuss, edit, share, presence).
 *
 * @param {{ read?: boolean, comment?: boolean, edit?: boolean, manage?: boolean, share?: boolean } | null | undefined} capabilities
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
 * @param {Array<{ sessionId?: string, userId?: number, lastSeen?: number, mode?: string, blockId?: string, blockLabel?: string, selection?: { start?: number, end?: number } | null } & Record<string, any>>} participants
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
		return Number.isFinite(lastSeen) && lastSeen > 0 && nowSeconds - lastSeen <= ttlSeconds;
	});
}

const SUPPORTED_SPACED_DATE_PHRASES = [
	'next week',
	'last week',
	'next sunday',
	'next monday',
	'next tuesday',
	'next wednesday',
	'next thursday',
	'next friday',
	'next saturday',
];

/**
 * Check whether a query containing spaces is a supported relative date phrase
 * or an in-progress prefix of one (e.g. "next ", "next week", "next monday",
 * "last week", "in 3 days").
 *
 * @param {string} query
 * @returns {boolean}
 */
export function isSupportedSpacedDateQuery(query) {
	const lower = String(query || '').toLowerCase();
	if (!lower.includes(' ') || /[\r\n]/.test(lower) || /\s{2,}/.test(lower)) {
		return false;
	}
	if (SUPPORTED_SPACED_DATE_PHRASES.some((phrase) => phrase.startsWith(lower))) {
		return true;
	}
	return /^in (?:(\d{1,3})(?: (d(?:a(?:y(?:s)?)?)?)?)?)?$/.test(lower);
}

/**
 * Extract active `@query` mention token immediately preceding caret position.
 * Keeps supported spaced relative date queries open while closing on unrelated spaces.
 *
 * @param {string} text
 * @param {number} caretIndex
 * @returns {{ start: number, end: number, query: string } | null}
 */
export function extractMentionQuery(text, caretIndex) {
	const value = String(text || '');
	const pos = Math.max(0, Math.min(Number(caretIndex || 0), value.length));
	const before = value.slice(0, pos);
	const single = /(^|[\s([{"'])@([a-zA-Z0-9._-]{0,32})$/.exec(before);
	if (single) {
		const query = single[2];
		return {
			start: pos - query.length - 1,
			end: pos,
			query,
		};
	}

	const spaced = /(^|[\s([{"'])@([a-zA-Z0-9 ]{2,24})$/.exec(before);
	if (spaced && isSupportedSpacedDateQuery(spaced[2])) {
		const query = spaced[2];
		return {
			start: pos - query.length - 1,
			end: pos,
			query,
		};
	}

	return null;
}

/**
 * Describe comment availability and permitted recovery actions for the Discuss
 * panel's Comments tab. Keeps controls consistent with existing permissions.
 *
 * @param {{ commentsOpen?: boolean, canComment?: boolean, canEdit?: boolean, postStatus?: string, hasComments?: boolean } | null | undefined} state
 * @returns {{ state: string, canPost: boolean, canEnableComments: boolean, canSwitchToNotes: boolean, reason: string }}
 */
export function commentAvailability(state) {
	const { hasComments, ...availability } = describeCommentAvailability(state);
	return availability;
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
	/** @type {{ allowed: boolean, tab: 'comments'|'notes', found: boolean, showResolved: boolean, targetKey: string|null, missing: boolean }} */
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
