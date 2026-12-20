/**
 * wp-mem Workspace Sharing, Discussions, Mentions, Presence & Conflict UI (#86).
 *
 * Exports pure testable logic (`pageControls`, `acceptRevision`, presence helpers).
 * Safe to import under Node with zero top-level DOM/window access and zero
 * cross-module imports.
 */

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
		return Number.isFinite(lastSeen) && lastSeen > 0 && nowSeconds - lastSeen <= ttlSeconds;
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
