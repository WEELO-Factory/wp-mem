/**
 * wp-mem Workspace Sharing, Discussions, Mentions, Presence & Conflict UI (#86).
 *
 * Exports pure testable logic (`pageControls`, `acceptRevision`) and `mount(app)`.
 * Safe to import under Node with zero top-level DOM/window access and zero
 * cross-module imports.
 */

const HEARTBEAT_INTERVAL_MS = 10_000;
const PRESENCE_TTL_SECONDS = 30;
const MAX_BACKOFF_MS = 30_000;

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
	const canShare = Boolean(capabilities.share);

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

function initialsFor(name) {
	const parts = String(name || '?')
		.trim()
		.split(/\s+/)
		.filter(Boolean);
	if (parts.length === 0) {
		return '?';
	}
	if (parts.length === 1) {
		return parts[0].slice(0, 2).toUpperCase();
	}
	return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

function formatShortTime(iso) {
	if (!iso) {
		return '';
	}
	const date = new Date(iso);
	if (Number.isNaN(date.getTime())) {
		return '';
	}
	try {
		return date.toLocaleString(undefined, {
			month: 'short',
			day: 'numeric',
			hour: '2-digit',
			minute: '2-digit',
		});
	} catch (_err) {
		return iso;
	}
}

function levelLabel(level) {
	if (level === 'edit') return 'Can edit';
	if (level === 'comment') return 'Can comment';
	return 'Can view';
}

function createSvgIcon(pathD, extraAttr = {}) {
	const ns = 'http://www.w3.org/2000/svg';
	const svg = document.createElementNS(ns, 'svg');
	svg.setAttribute('viewBox', '0 0 16 16');
	svg.setAttribute('width', '15');
	svg.setAttribute('height', '15');
	svg.setAttribute('fill', 'none');
	svg.setAttribute('stroke', 'currentColor');
	svg.setAttribute('stroke-width', '1.4');
	svg.setAttribute('stroke-linecap', 'round');
	svg.setAttribute('stroke-linejoin', 'round');
	svg.setAttribute('aria-hidden', 'true');
	Object.entries(extraAttr).forEach(([k, v]) => svg.setAttribute(k, v));
	const paths = Array.isArray(pathD) ? pathD : [pathD];
	for (const d of paths) {
		const p = document.createElementNS(ns, 'path');
		p.setAttribute('d', d);
		svg.appendChild(p);
	}
	return svg;
}

function el(tag, attrs = {}, children = []) {
	const node = document.createElement(tag);
	for (const [k, v] of Object.entries(attrs)) {
		if (v === null || v === undefined || v === false) {
			continue;
		}
		if (k === 'className') {
			node.className = String(v);
		} else if (k === 'text') {
			node.textContent = String(v);
		} else if (k === 'dataset' && typeof v === 'object') {
			for (const [dk, dv] of Object.entries(v)) {
				node.dataset[dk] = String(dv);
			}
		} else if (k.startsWith('on') && typeof v === 'function') {
			node.addEventListener(k.slice(2).toLowerCase(), v);
		} else if (v === true) {
			node.setAttribute(k, '');
		} else {
			node.setAttribute(k, String(v));
		}
	}
	const list = Array.isArray(children) ? children : [children];
	for (const child of list) {
		if (child === null || child === undefined || child === false) {
			continue;
		}
		if (typeof child === 'string' || typeof child === 'number') {
			node.appendChild(document.createTextNode(String(child)));
		} else {
			node.appendChild(child);
		}
	}
	return node;
}

function isAuthFailure(err) {
	const status = Number(err?.data?.status || err?.status || 0);
	const code = String(err?.code || '');
	return status === 401 || status === 403 || code === 'wp_mem_forbidden' || code === 'wp_mem_unauthorized' || code === 'rest_cookie_invalid_nonce';
}

function isConflictFailure(err) {
	const status = Number(err?.data?.status || err?.status || 0);
	return status === 409 || err?.status === 'conflict';
}

function randomSessionId(userId) {
	const rand = Math.random().toString(36).slice(2, 10);
	return `wm_${Number(userId || 0)}_${Date.now().toString(36)}_${rand}`;
}

/**
 * Mount wp-mem sharing, discussions, mentions, live presence, and conflict UI.
 *
 * @param {{
 *   root: HTMLElement | null,
 *   config?: Record<string, any>,
 *   api: (path: string, opts?: Record<string, any>) => Promise<any>,
 *   on: (event: string, fn: (detail: any) => void) => () => void,
 *   emit: (event: string, detail?: any) => void,
 *   go: (view: string, id?: number) => void,
 *   route?: { view: string, id: number },
 *   notice?: (msg: string, type?: string) => void,
 *   action?: (name: string, fn: (trigger?: HTMLElement) => void) => void
 * }} app
 */
export function mount(app) {
	if (!app || typeof document === 'undefined' || typeof window === 'undefined') {
		return;
	}

	const root = app.root || document.querySelector('#wp-mem-root');
	if (!root) {
		return;
	}

	const currentUserId = Number(app.config?.userId || 0);
	const sessionId = randomSessionId(currentUserId);

	const state = {
		pageId: 0,
		pageTitle: '',
		view: 'home',
		requestSeq: 0,
		access: { read: false, comment: false, edit: false, share: false },
		controls: pageControls(null),
		pageMeta: null,
		counts: { comments: 0, openNotes: 0, resolvedNotes: 0, activeCollaborators: 0 },
		links: [],
		invites: [],
		grants: [],
		lastCreatedLinkUrl: '',
		lastCreatedInviteUrl: '',
		discussions: {
			loaded: false,
			commentsOpen: true,
			canComment: false,
			canEdit: false,
			comments: [],
			notes: [],
		},
		activeDiscussionTab: 'comments', // 'comments' | 'notes'
		noteFilter: 'open', // 'open' | 'resolved'
		replyingToCommentId: 0,
		replyingToNoteId: '',
		pendingAnchor: null, // { blockId, quote }
		presence: [],
		lock: { locked: false, userId: 0, userName: '' },
		nativeCollab: { supported: false, active: false, notesSupported: false, wpVersion: '' },
		connectionState: 'idle', // 'idle' | 'live' | 'reconnecting' | 'expired' | 'conflict'
		backoffMs: 3000,
		localRevision: 0,
		draftDirty: false,
		cursor: { blockId: '', blockLabel: '', selection: null, selectedQuote: '' },
		conflict: null, // { remoteRevision, remoteUpdatedBy, remoteUpdatedAt, remoteTitle, remoteContent, localDraft }
		openPanel: null, // null | 'share' | 'discussions' | 'presence' | 'conflict'
		lastOpener: null,
		heartbeatTimer: null,
	};

	let headerHost = null;
	let overlayHost = null;
	let statusBarHost = null;

	function notify(message, type = 'info') {
		if (typeof app.notice === 'function') {
			app.notice(message, type);
		}
	}

	function ensureHosts() {
		const contextActions = root.querySelector('#wm-context-actions');
		if (contextActions && (!headerHost || !contextActions.contains(headerHost))) {
			headerHost = contextActions.querySelector('#wm-sharing-header');
			if (!headerHost) {
				headerHost = el('div', { id: 'wm-sharing-header', className: 'wm-sharing-header' });
				contextActions.prepend(headerHost);
			}
		}

		const panels = root.querySelector('#wm-panels') || root;
		if (panels && (!overlayHost || !panels.contains(overlayHost))) {
			overlayHost = panels.querySelector('#wm-sharing-overlays');
			if (!overlayHost) {
				overlayHost = el('div', { id: 'wm-sharing-overlays', className: 'wm-sharing-overlays' });
				panels.appendChild(overlayHost);
			}
		}

		const main = root.querySelector('#wm-main') || root;
		if (main && (!statusBarHost || !main.contains(statusBarHost))) {
			statusBarHost = main.querySelector('#wm-sharing-status-bar');
			if (!statusBarHost) {
				statusBarHost = el('div', {
					id: 'wm-sharing-status-bar',
					className: 'wm-sharing-status-bar',
					role: 'status',
					'aria-live': 'polite',
				});
				const content = main.querySelector('#wm-content');
				if (content && content.parentNode === main) {
					main.insertBefore(statusBarHost, content);
				} else {
					main.prepend(statusBarHost);
				}
			}
		}
	}

	function stopHeartbeat() {
		if (state.heartbeatTimer) {
			window.clearTimeout(state.heartbeatTimer);
			state.heartbeatTimer = null;
		}
	}

	function leavePresence(pageId) {
		if (!pageId || !state.controls.presence) {
			return;
		}
		app.api(`/sharing/pages/${pageId}/presence/leave`, {
			method: 'POST',
			data: { session_id: sessionId },
		}).catch(() => {
			// Best effort on navigation/unload.
		});
	}

	function clearStalePageState(reason = 'reset') {
		const prevPageId = state.pageId;
		stopHeartbeat();
		if (prevPageId && reason !== 'expired') {
			leavePresence(prevPageId);
		}
		state.access = { read: false, comment: false, edit: false, share: false };
		state.controls = pageControls(state.access);
		state.pageMeta = null;
		state.counts = { comments: 0, openNotes: 0, resolvedNotes: 0, activeCollaborators: 0 };
		state.links = [];
		state.invites = [];
		state.grants = [];
		state.presence = [];
		state.lock = { locked: false, userId: 0, userName: '' };
		state.discussions = {
			loaded: false,
			commentsOpen: true,
			canComment: false,
			canEdit: false,
			comments: [],
			notes: [],
		};
		state.conflict = null;
		state.draftDirty = false;
		state.pendingAnchor = null;
		state.lastCreatedLinkUrl = '';
		state.lastCreatedInviteUrl = '';
		if (reason === 'expired') {
			state.connectionState = 'expired';
			state.openPanel = null;
		} else {
			state.connectionState = 'idle';
			state.openPanel = null;
			state.pageId = 0;
			state.pageTitle = '';
			state.localRevision = 0;
		}
		renderAll();
	}

	function scheduleNextHeartbeat(delayMs = HEARTBEAT_INTERVAL_MS) {
		stopHeartbeat();
		if (!state.pageId || !state.controls.presence) {
			return;
		}
		state.heartbeatTimer = window.setTimeout(() => {
			if (document.visibilityState === 'hidden') {
				scheduleNextHeartbeat(HEARTBEAT_INTERVAL_MS);
				return;
			}
			sendPresenceHeartbeat();
		}, delayMs);
	}

	async function sendPresenceHeartbeat() {
		const targetPageId = state.pageId;
		if (!targetPageId || !state.controls.presence) {
			return;
		}
		try {
			const res = await app.api(`/sharing/pages/${targetPageId}/presence`, {
				method: 'POST',
				data: {
					session_id: sessionId,
					block_id: state.cursor.blockId || '',
					block_label: state.cursor.blockLabel || '',
					selection: state.cursor.selection || null,
					mode: state.view === 'edit' ? 'editing' : 'viewing',
				},
			});
			if (targetPageId !== state.pageId) {
				return;
			}
			state.presence = Array.isArray(res.participants) ? res.participants : [];
			state.counts.activeCollaborators = state.presence.length;
			state.lock = res.lock || state.lock;
			if (res.nativeCollab) {
				state.nativeCollab = { ...state.nativeCollab, ...res.nativeCollab };
			}
			state.backoffMs = 3000;

			const remoteRevision = Number(res.revision || 0);
			if (remoteRevision > 0 && state.localRevision > 0 && remoteRevision !== state.localRevision) {
				const canAutoAccept = acceptRevision({
					draftDirty: state.draftDirty,
					localRevision: state.localRevision,
					remoteRevision,
				});
				if (canAutoAccept) {
					state.localRevision = remoteRevision;
					if (state.connectionState === 'conflict') {
						state.conflict = null;
						state.connectionState = 'live';
					}
				} else if (remoteRevision > state.localRevision && state.draftDirty) {
					state.connectionState = 'conflict';
					state.conflict = {
						...(state.conflict || {}),
						remoteRevision,
						remoteUpdatedAt: res.updatedAt || '',
					};
				}
			} else if (state.connectionState !== 'conflict') {
				state.connectionState = 'live';
			}

			renderHeader();
			renderStatusBar();
			if (state.openPanel === 'presence') {
				renderOverlay();
			}
			scheduleNextHeartbeat(HEARTBEAT_INTERVAL_MS);
		} catch (err) {
			if (targetPageId !== state.pageId) {
				return;
			}
			if (isAuthFailure(err)) {
				clearStalePageState('expired');
				notify('Access revoked or session expired for this page.', 'error');
				return;
			}
			state.connectionState = 'reconnecting';
			const delay = state.backoffMs;
			state.backoffMs = Math.min(MAX_BACKOFF_MS, state.backoffMs * 2);
			renderHeader();
			renderStatusBar();
			scheduleNextHeartbeat(delay);
		}
	}

	async function loadPageSharing(pageId, fallbackTitle = '') {
		const pid = Number(pageId || 0);
		if (pid <= 0) {
			clearStalePageState('reset');
			return;
		}

		const seq = ++state.requestSeq;
		const previousPageId = state.pageId;
		if (previousPageId && previousPageId !== pid) {
			stopHeartbeat();
			leavePresence(previousPageId);
			state.openPanel = null;
			state.conflict = null;
			state.draftDirty = false;
			state.pendingAnchor = null;
		}

		state.pageId = pid;
		state.pageTitle = fallbackTitle || state.pageTitle;

		try {
			const data = await app.api(`/sharing/pages/${pid}`);
			if (seq !== state.requestSeq) {
				return;
			}
			state.access = data.access || { read: false, comment: false, edit: false, share: false };
			state.controls = pageControls(state.access);

			if (!state.access.read) {
				clearStalePageState('expired');
				return;
			}

			state.pageMeta = data.page || null;
			state.pageTitle = data.page?.title || fallbackTitle || 'Untitled page';
			state.localRevision = Number(data.page?.revision || 1);
			state.counts = data.counts || state.counts;
			state.links = Array.isArray(data.links) ? data.links : [];
			state.invites = Array.isArray(data.invites) ? data.invites : [];
			state.grants = Array.isArray(data.grants) ? data.grants : [];
			state.presence = state.controls.presence && Array.isArray(data.presence) ? data.presence : [];
			state.lock = state.controls.presence && data.lock ? data.lock : { locked: false, userId: 0, userName: '' };
			state.nativeCollab = data.nativeCollab || state.nativeCollab;
			state.connectionState = state.controls.presence ? 'live' : 'idle';
			state.discussions.loaded = false;
			if (!state.controls.edit && state.activeDiscussionTab === 'notes') {
				state.activeDiscussionTab = 'comments';
			}

			renderAll();

			if (state.controls.presence) {
				sendPresenceHeartbeat();
			} else {
				stopHeartbeat();
			}
		} catch (err) {
			if (seq !== state.requestSeq) {
				return;
			}
			if (isAuthFailure(err)) {
				clearStalePageState('expired');
			} else {
				// Fail closed on controls if verification failed, show reconnect banner.
				state.access = { read: false, comment: false, edit: false, share: false };
				state.controls = pageControls(state.access);
				state.connectionState = 'reconnecting';
				renderAll();
			}
		}
	}

	async function loadDiscussions() {
		const pid = state.pageId;
		if (!pid || !state.controls.discuss) {
			return;
		}
		try {
			const data = await app.api(`/sharing/pages/${pid}/discussions`);
			if (pid !== state.pageId) {
				return;
			}
			state.discussions = {
				loaded: true,
				commentsOpen: Boolean(data.commentsOpen),
				canComment: Boolean(data.canComment),
				canEdit: Boolean(data.canEdit),
				comments: Array.isArray(data.comments) ? data.comments : [],
				notes: state.controls.edit && Array.isArray(data.notes) ? data.notes : [],
			};
			const countComments = (list) =>
				list.reduce((sum, item) => sum + 1 + countComments(item.replies || []), 0);
			state.counts.comments = countComments(state.discussions.comments);
			state.counts.openNotes = state.discussions.notes.filter((n) => n.status !== 'resolved').length;
			state.counts.resolvedNotes = state.discussions.notes.filter((n) => n.status === 'resolved').length;
			renderHeader();
			if (state.openPanel === 'discussions') {
				renderOverlay();
			}
		} catch (err) {
			if (isAuthFailure(err)) {
				clearStalePageState('expired');
				notify('Your access to this page has changed.', 'error');
			} else {
				notify(err?.message || 'Could not load discussions.', 'error');
			}
		}
	}

	function closePanel(restoreFocus = true) {
		const opener = state.lastOpener;
		state.openPanel = null;
		state.replyingToCommentId = 0;
		state.replyingToNoteId = '';
		renderHeader();
		renderOverlay();
		if (restoreFocus && opener && typeof opener.focus === 'function' && document.contains(opener)) {
			opener.focus();
		}
	}

	function openPanel(panelName, trigger = null) {
		if (panelName === 'share' && !state.controls.share) {
			return;
		}
		if (panelName === 'discussions' && !state.controls.discuss) {
			return;
		}
		if (panelName === 'presence' && !state.controls.presence) {
			return;
		}
		if (state.openPanel === panelName) {
			closePanel(true);
			return;
		}
		state.lastOpener = trigger || document.activeElement;
		state.openPanel = panelName;
		renderHeader();
		renderOverlay();
		if (panelName === 'discussions' && !state.discussions.loaded) {
			loadDiscussions();
		}
		if (panelName === 'conflict') {
			fetchConflictDetails();
		}
	}

	async function fetchConflictDetails() {
		if (!state.pageId || !state.controls.edit) {
			return;
		}
		// Request local draft snapshot from embedded editor iframe if present.
		postToEditorIframe('request-draft-snapshot', {});
		try {
			const snap = await app.api(`/sharing/pages/${state.pageId}/sync`);
			state.conflict = {
				...(state.conflict || {}),
				remoteRevision: Number(snap.revision || state.conflict?.remoteRevision || 0),
				remoteTitle: snap.title || '',
				remoteContent: snap.content || '',
				remoteUpdatedAt: snap.updatedAt || '',
				remoteUpdatedBy: snap.updatedBy || '',
			};
			if (state.openPanel === 'conflict') {
				renderOverlay();
			}
		} catch (err) {
			if (isAuthFailure(err)) {
				clearStalePageState('expired');
			}
		}
	}

	function postToEditorIframe(type, data) {
		const iframe = root.querySelector('#wm-content iframe');
		if (!iframe || !iframe.contentWindow) {
			return;
		}
		try {
			iframe.contentWindow.postMessage(
				{
					source: 'wp-mem-sharing-workspace',
					type,
					data,
				},
				window.location.origin
			);
		} catch (_err) {
			// Ignore if iframe not ready.
		}
	}

	async function copyText(text, label = 'Link') {
		if (!text) return;
		try {
			if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
				await navigator.clipboard.writeText(text);
				notify(`${label} copied to clipboard.`);
				return;
			}
		} catch (_err) {
			// Fallback below.
		}
		const area = el('textarea', { className: 'wm-sr-only' });
		area.value = text;
		document.body.appendChild(area);
		area.select();
		try {
			document.execCommand('copy');
			notify(`${label} copied to clipboard.`);
		} catch (_err) {
			notify(`Copy failed. Select and copy manually.`, 'error');
		}
		area.remove();
	}

	// ---- Header Rendering ----

	function renderHeader() {
		ensureHosts();
		if (!headerHost) {
			return;
		}
		headerHost.textContent = '';

		const c = state.controls;
		if (!state.pageId || (!c.discuss && !c.share && !c.presence)) {
			headerHost.hidden = true;
			return;
		}
		headerHost.hidden = false;

		// 1. Live Presence Avatars & Status Pill (Editors only)
		if (c.presence) {
			const others = state.presence.filter((p) => p.sessionId !== sessionId);
			const visible = state.presence.slice(0, 4);
			const overflow = Math.max(0, state.presence.length - visible.length);

			const avatarStack = el('span', { className: 'wm-presence-avatars' });
			if (visible.length === 0) {
				avatarStack.appendChild(
					el('span', {
						className: 'wm-presence-dot',
						dataset: { status: state.connectionState },
					})
				);
			} else {
				for (const person of visible) {
					const av = el('span', {
						className: 'wm-presence-avatar',
						text: initialsFor(person.name),
						title: person.blockLabel ? `${person.name} · ${person.blockLabel}` : person.name,
					});
					av.style.backgroundColor = person.color || '#4f46e5';
					avatarStack.appendChild(av);
				}
				if (overflow > 0) {
					avatarStack.appendChild(
						el('span', { className: 'wm-presence-avatar wm-presence-more', text: `+${overflow}` })
					);
				}
			}

			let statusText = 'Live';
			if (state.connectionState === 'conflict') statusText = 'Conflict';
			else if (state.connectionState === 'reconnecting') statusText = 'Reconnecting…';
			else if (state.nativeCollab?.active) statusText = 'Core live';
			else if (others.length > 0) statusText = `${state.presence.length} active`;

			const presenceBtn = el(
				'button',
				{
					type: 'button',
					className: `wm-button wm-sharing-btn wm-presence-trigger wm-status-${state.connectionState}`,
					'aria-expanded': state.openPanel === 'presence' ? 'true' : 'false',
					'aria-label': 'Live collaborators and sync status',
					dataset: { wmAction: 'presence' },
				},
				[
					avatarStack,
					el('span', { className: 'wm-presence-label', text: statusText }),
				]
			);
			headerHost.appendChild(presenceBtn);
			if (state.view === 'read' && state.pageMeta?.liveEditing && c.edit) {
				headerHost.appendChild(el('button', {
					type: 'button', className: 'wm-button wm-sharing-btn',
					text: 'Edit together', dataset: { wmAction: 'edit-together' },
				}));
			}
		}

		// 2. Discussions button (Commenters & Editors)
		if (c.discuss) {
			const totalCount =
				Number(state.counts.comments || 0) +
				(c.edit ? Number(state.counts.openNotes || 0) : 0);

			const discussBtn = el(
				'button',
				{
					type: 'button',
					className: 'wm-button wm-sharing-btn',
					'aria-expanded': state.openPanel === 'discussions' ? 'true' : 'false',
					'aria-label': 'Open page discussions',
					dataset: { wmAction: 'discussions' },
				},
				[
					createSvgIcon('M2.5 3.5h11v7.5H6.5L3.5 13.5V11h-1V3.5z'),
					el('span', { text: 'Discuss' }),
					totalCount > 0 ? el('span', { className: 'wm-sharing-badge', text: String(totalCount) }) : null,
				]
			);
			headerHost.appendChild(discussBtn);
		}

		// 3. Share button (Authorized Owners / Core Editors only)
		if (c.share) {
			const shareBtn = el(
				'button',
				{
					type: 'button',
					className: 'wm-button wm-sharing-btn wm-sharing-btn-primary',
					'aria-expanded': state.openPanel === 'share' ? 'true' : 'false',
					'aria-label': 'Share this page',
					dataset: { wmAction: 'share' },
				},
				[
					createSvgIcon(['M10.5 3.5a2 2 0 1 1 0 4 2 2 0 0 1 0-4z', 'M3.5 6.5a2 2 0 1 1 0 4 2 2 0 0 1 0-4z', 'M10.5 9.5a2 2 0 1 1 0 4 2 2 0 0 1 0-4z', 'M5.2 7.5l3.6-1.5', 'M5.2 9.2l3.6 1.6']),
					el('span', { text: 'Share' }),
				]
			);
			headerHost.appendChild(shareBtn);
		}
	}

	// ---- Status Bar (Conflicts / Reconnects / Session Expiry) ----

	function renderStatusBar() {
		ensureHosts();
		if (!statusBarHost) {
			return;
		}
		statusBarHost.textContent = '';

		if (state.connectionState === 'conflict' && state.conflict) {
			statusBarHost.hidden = false;
			statusBarHost.appendChild(
				el('div', { className: 'wm-status-banner wm-status-banner-warning' }, [
					el('span', {
						className: 'wm-status-banner-text',
						text: `Revision conflict: server is at rev ${state.conflict.remoteRevision} while your local draft (rev ${state.localRevision}) has unsaved edits. Your draft was preserved.`,
					}),
					el('div', { className: 'wm-status-banner-actions' }, [
						el('button', {
							type: 'button',
							className: 'wm-button wm-sharing-btn-primary',
							text: 'Review conflict',
							dataset: { wmAction: 'conflict-resolve' },
						}),
					]),
				])
			);
			return;
		}

		if (state.connectionState === 'reconnecting') {
			statusBarHost.hidden = false;
			statusBarHost.appendChild(
				el('div', { className: 'wm-status-banner wm-status-banner-muted' }, [
					el('span', {
						className: 'wm-status-banner-text',
						text: 'Connection interrupted — local changes are kept safe. Reconnecting automatically…',
					}),
					el('div', { className: 'wm-status-banner-actions' }, [
						el('button', {
							type: 'button',
							className: 'wm-button',
							text: 'Retry now',
							onClick: () => {
								state.backoffMs = 3000;
								if (state.controls.presence) {
									sendPresenceHeartbeat();
								} else if (state.pageId) {
									loadPageSharing(state.pageId, state.pageTitle);
								}
							},
						}),
					]),
				])
			);
			return;
		}

		if (state.connectionState === 'expired') {
			statusBarHost.hidden = false;
			statusBarHost.appendChild(
				el('div', { className: 'wm-status-banner wm-status-banner-danger' }, [
					el('span', {
						className: 'wm-status-banner-text',
						text: 'Access to this page was revoked or your session expired. Editing and sharing controls have been removed.',
					}),
					el('div', { className: 'wm-status-banner-actions' }, [
						el('button', {
							type: 'button',
							className: 'wm-button',
							text: 'Go home',
							onClick: () => {
								state.connectionState = 'idle';
								renderStatusBar();
								app.go('home', 0);
							},
						}),
					]),
				])
			);
			return;
		}

		if (state.controls.presence && state.lock?.locked && state.lock.userId && state.lock.userId !== currentUserId) {
			statusBarHost.hidden = false;
			statusBarHost.appendChild(
				el('div', { className: 'wm-status-banner wm-status-banner-info' }, [
					el('span', {
						className: 'wm-status-banner-text',
						text: `${state.lock.userName} currently holds a native WordPress editor lock on this page. Save carefully to avoid conflicts.`,
					}),
				])
			);
			return;
		}

		statusBarHost.hidden = true;
	}

	// ---- Mention Picker Composer Widget ----

	function buildMentionComposer({ placeholder, submitLabel, onSubmit, extraLeft = null, initialText = '' }) {
		const selectedMentions = [];
		let pickerResults = [];
		let activeIndex = 0;
		let activeQuery = null;
		let fetchTimer = null;

		const textarea = el('textarea', {
			className: 'wm-sharing-textarea',
			rows: '3',
			placeholder,
		});
		textarea.value = initialText;

		const chipsRow = el('div', { className: 'wm-mention-chips', hidden: true });
		const picker = el('div', { className: 'wm-mention-picker', role: 'listbox', hidden: true });

		function renderChips() {
			chipsRow.textContent = '';
			if (selectedMentions.length === 0) {
				chipsRow.hidden = true;
				return;
			}
			chipsRow.hidden = false;
			selectedMentions.forEach((m, idx) => {
				const prefix = m.type === 'person' ? '@' : m.type === 'page' ? '↗ ' : '📅 ';
				chipsRow.appendChild(
					el('span', { className: `wm-mention-chip wm-mention-${m.type}` }, [
						el('span', { text: `${prefix}${m.label}` }),
						el('button', {
							type: 'button',
							className: 'wm-mention-chip-remove',
							'aria-label': `Remove ${m.label}`,
							text: '×',
							onClick: () => {
								selectedMentions.splice(idx, 1);
								renderChips();
							},
						}),
					])
				);
			});
		}

		function closePicker() {
			picker.hidden = true;
			picker.textContent = '';
			pickerResults = [];
			activeQuery = null;
		}

		function applySuggestion(item) {
			if (!item || !activeQuery) {
				return;
			}
			const before = textarea.value.slice(0, activeQuery.start);
			const after = textarea.value.slice(activeQuery.end);
			const token = item.type === 'person' ? `@${item.label} ` : `${item.label} `;
			textarea.value = before + token + after;
			const nextPos = before.length + token.length;
			textarea.setSelectionRange(nextPos, nextPos);
			textarea.focus();

			const already = selectedMentions.some(
				(m) => m.type === item.type && ((item.id && m.id === item.id) || (item.value && m.value === item.value))
			);
			if (!already) {
				selectedMentions.push({
					type: item.type,
					id: item.id || 0,
					value: item.value || '',
					label: item.label,
				});
				renderChips();
			}
			closePicker();
		}

		function renderPicker() {
			picker.textContent = '';
			if (pickerResults.length === 0) {
				picker.hidden = true;
				return;
			}
			picker.hidden = false;
			pickerResults.forEach((item, idx) => {
				const kindTag = item.type === 'person' ? 'Person' : item.type === 'page' ? 'Page' : item.hint || 'Date';
				const btn = el(
					'button',
					{
						type: 'button',
						role: 'option',
						'aria-selected': idx === activeIndex ? 'true' : 'false',
						className: `wm-mention-option${idx === activeIndex ? ' is-active' : ''}`,
						onMouseDown: (e) => {
							e.preventDefault();
							applySuggestion(item);
						},
					},
					[
						el('span', { className: 'wm-mention-option-label', text: item.label }),
						el('span', { className: 'wm-mention-option-kind', text: kindTag }),
					]
				);
				picker.appendChild(btn);
			});
		}

		async function queryMentions(q) {
			try {
				const res = await app.api(
					`/sharing/mentions?page_id=${encodeURIComponent(state.pageId)}&q=${encodeURIComponent(q)}`
				);
				const list = [
					...(Array.isArray(res.people) ? res.people : []),
					...(Array.isArray(res.pages) ? res.pages : []),
					...(Array.isArray(res.dates) ? res.dates : []),
				];
				pickerResults = list;
				activeIndex = 0;
				renderPicker();
			} catch (_err) {
				closePicker();
			}
		}

		textarea.addEventListener('input', () => {
			const match = extractMentionQuery(textarea.value, textarea.selectionStart);
			if (!match) {
				closePicker();
				return;
			}
			activeQuery = match;
			if (fetchTimer) window.clearTimeout(fetchTimer);
			fetchTimer = window.setTimeout(() => queryMentions(match.query), 120);
		});

		textarea.addEventListener('keydown', (e) => {
			if (e.isComposing) return;
			if (!picker.hidden && pickerResults.length > 0) {
				if (e.key === 'ArrowDown') {
					e.preventDefault();
					activeIndex = (activeIndex + 1) % pickerResults.length;
					renderPicker();
					return;
				}
				if (e.key === 'ArrowUp') {
					e.preventDefault();
					activeIndex = (activeIndex - 1 + pickerResults.length) % pickerResults.length;
					renderPicker();
					return;
				}
				if (e.key === 'Enter' || e.key === 'Tab') {
					e.preventDefault();
					applySuggestion(pickerResults[activeIndex]);
					return;
				}
				if (e.key === 'Escape') {
					e.preventDefault();
					e.stopPropagation();
					closePicker();
					return;
				}
			}
			if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
				e.preventDefault();
				submitForm();
			}
		});

		const submitBtn = el('button', {
			type: 'submit',
			className: 'wm-button wm-sharing-btn-primary',
			text: submitLabel,
		});

		async function submitForm() {
			const content = textarea.value.trim();
			if (!content) {
				textarea.focus();
				return;
			}
			submitBtn.disabled = true;
			try {
				await onSubmit({ content, mentions: [...selectedMentions] });
				textarea.value = '';
				selectedMentions.length = 0;
				renderChips();
				closePicker();
			} finally {
				submitBtn.disabled = false;
			}
		}

		const form = el(
			'form',
			{
				className: 'wm-composer',
				onSubmit: (e) => {
					e.preventDefault();
					submitForm();
				},
			},
			[
				textarea,
				picker,
				chipsRow,
				el('div', { className: 'wm-composer-footer' }, [
					extraLeft || el('span', { className: 'wm-composer-hint', text: 'Type @ to mention people, pages, or dates' }),
					submitBtn,
				]),
			]
		);

		return { form, textarea };
	}

	function renderMentionBadges(mentions) {
		if (!Array.isArray(mentions) || mentions.length === 0) {
			return null;
		}
		const row = el('div', { className: 'wm-inline-mentions' });
		for (const m of mentions) {
			if (m.type === 'page') {
				if (m.accessible && m.id > 0) {
					row.appendChild(
						el('button', {
							type: 'button',
							className: 'wm-mention-pill wm-mention-page',
							text: `↗ ${m.label}`,
							onClick: () => {
								closePanel(false);
								app.go('read', Number(m.id));
							},
						})
					);
				} else {
					row.appendChild(
						el('span', {
							className: 'wm-mention-pill wm-mention-masked',
							text: '🔒 Private page',
						})
					);
				}
			} else if (m.type === 'person') {
				row.appendChild(
					el('span', { className: 'wm-mention-pill wm-mention-person', text: `@${m.label}` })
				);
			} else if (m.type === 'date') {
				row.appendChild(
					el('span', { className: 'wm-mention-pill wm-mention-date', text: `📅 ${m.value || m.label}` })
				);
			}
		}
		return row;
	}

	// ---- Overlay Panels (Share Modal, Discussions Drawer, Presence Popover, Conflict Dialog) ----

	function renderShareModal() {
		const inviteEmailInput = el('input', {
			type: 'email',
			className: 'wm-sharing-input',
			placeholder: 'reviewer@example.com',
			required: true,
			'aria-label': 'Collaborator email address',
		});
		const inviteLevelSelect = el(
			'select',
			{ className: 'wm-sharing-select', 'aria-label': 'Invitation access level' },
			[
				el('option', { value: 'view', text: 'Can view' }),
				el('option', { value: 'comment', text: 'Can comment', selected: true }),
				el('option', { value: 'edit', text: 'Can edit' }),
			]
		);
		const inviteBtn = el('button', {
			type: 'submit',
			className: 'wm-button wm-sharing-btn-primary',
			text: 'Invite',
		});

		const inviteForm = el(
			'form',
			{
				className: 'wm-share-form-row',
				onSubmit: async (e) => {
					e.preventDefault();
					const email = inviteEmailInput.value.trim();
					if (!email) return;
					inviteBtn.disabled = true;
					try {
						const res = await app.api(`/sharing/pages/${state.pageId}/invites`, {
							method: 'POST',
							data: { email, level: inviteLevelSelect.value, expires_in_days: 7 },
						});
						state.invites = Array.isArray(res.invites) ? res.invites : state.invites;
						state.lastCreatedInviteUrl = res.url || '';
						inviteEmailInput.value = '';
						notify(`Invitation created for ${email}.`);
						renderOverlay();
					} catch (err) {
						notify(err?.message || 'Could not create invitation.', 'error');
					} finally {
						inviteBtn.disabled = false;
					}
				},
			},
			[inviteEmailInput, inviteLevelSelect, inviteBtn]
		);

		const linkLevelSelect = el(
			'select',
			{ className: 'wm-sharing-select', 'aria-label': 'Share link access level' },
			[
				el('option', { value: 'view', text: 'Can view' }),
				el('option', { value: 'comment', text: 'Can comment' }),
				el('option', { value: 'edit', text: 'Can edit' }),
			]
		);
		const linkLabelInput = el('input', {
			type: 'text',
			className: 'wm-sharing-input',
			placeholder: 'Optional label (e.g. Client review)',
			'aria-label': 'Share link label',
		});
		const linkBtn = el('button', {
			type: 'submit',
			className: 'wm-button',
			text: 'Create link',
		});

		const linkForm = el(
			'form',
			{
				className: 'wm-share-form-row',
				onSubmit: async (e) => {
					e.preventDefault();
					linkBtn.disabled = true;
					try {
						const res = await app.api(`/sharing/pages/${state.pageId}/links`, {
							method: 'POST',
							data: { level: linkLevelSelect.value, label: linkLabelInput.value.trim() },
						});
						state.links = Array.isArray(res.links) ? res.links : state.links;
						state.lastCreatedLinkUrl = res.url || '';
						linkLabelInput.value = '';
						notify('Revocable share link created.');
						renderOverlay();
					} catch (err) {
						notify(err?.message || 'Could not create share link.', 'error');
					} finally {
						linkBtn.disabled = false;
					}
				},
			},
			[linkLabelInput, linkLevelSelect, linkBtn]
		);

		const grantsList = el('ul', { className: 'wm-share-list' });
		if (state.grants.length === 0) {
			grantsList.appendChild(
				el('li', { className: 'wm-share-empty', text: 'No single-page collaborator grants yet.' })
			);
		} else {
			for (const grant of state.grants) {
				const sel = el(
					'select',
					{
						className: 'wm-sharing-select wm-sharing-select-sm',
						'aria-label': `Access level for ${grant.name}`,
						onChange: async (e) => {
							try {
								const res = await app.api(`/sharing/pages/${state.pageId}/grants/${grant.id}`, {
									method: 'PATCH',
									data: { level: e.target.value },
								});
								state.grants = Array.isArray(res.grants) ? res.grants : state.grants;
								notify(`Updated ${grant.name} to ${levelLabel(e.target.value)}.`);
								renderOverlay();
							} catch (err) {
								notify(err?.message || 'Could not update access.', 'error');
							}
						},
					},
					[
						el('option', { value: 'view', text: 'Can view', selected: grant.level === 'view' }),
						el('option', { value: 'comment', text: 'Can comment', selected: grant.level === 'comment' }),
						el('option', { value: 'edit', text: 'Can edit', selected: grant.level === 'edit' }),
					]
				);
				grantsList.appendChild(
					el('li', { className: 'wm-share-item' }, [
						el('div', { className: 'wm-share-item-meta' }, [
							el('strong', { text: grant.name || grant.email }),
							el('span', { className: 'wm-share-sub', text: `${grant.email} · ${grant.source}` }),
						]),
						el('div', { className: 'wm-share-item-actions' }, [
							sel,
							el('button', {
								type: 'button',
								className: 'wm-button wm-sharing-btn-danger',
								text: 'Revoke',
								onClick: async () => {
									try {
										const res = await app.api(`/sharing/pages/${state.pageId}/grants/${grant.id}`, {
											method: 'DELETE',
										});
										state.grants = Array.isArray(res.grants) ? res.grants : [];
										notify(`Revoked access for ${grant.name || grant.email}.`);
										renderOverlay();
									} catch (err) {
										notify(err?.message || 'Could not revoke grant.', 'error');
									}
								},
							}),
						]),
					])
				);
			}
		}

		const invitesList = el('ul', { className: 'wm-share-list' });
		for (const inv of state.invites) {
			invitesList.appendChild(
				el('li', { className: 'wm-share-item' }, [
					el('div', { className: 'wm-share-item-meta' }, [
						el('strong', { text: inv.email }),
						el('span', {
							className: 'wm-share-sub',
							text: `${levelLabel(inv.level)} · ${inv.status}`,
						}),
					]),
					el('div', { className: 'wm-share-item-actions' }, [
						el('button', {
							type: 'button',
							className: 'wm-button wm-sharing-btn-danger',
							text: 'Revoke',
							onClick: async () => {
								try {
									const res = await app.api(`/sharing/pages/${state.pageId}/invites/${inv.id}`, {
										method: 'DELETE',
									});
									state.invites = Array.isArray(res.invites) ? res.invites : [];
									state.grants = Array.isArray(res.grants) ? res.grants : state.grants;
									notify(`Revoked invitation for ${inv.email}.`);
									renderOverlay();
								} catch (err) {
									notify(err?.message || 'Could not revoke invitation.', 'error');
								}
							},
						}),
					]),
				])
			);
		}

		const linksList = el('ul', { className: 'wm-share-list' });
		if (state.links.length === 0) {
			linksList.appendChild(
				el('li', { className: 'wm-share-empty', text: 'No active share links for this page.' })
			);
		} else {
			for (const lnk of state.links) {
				linksList.appendChild(
					el('li', { className: 'wm-share-item' }, [
						el('div', { className: 'wm-share-item-meta' }, [
							el('strong', { text: lnk.label || `Link #${lnk.tokenPrefix}…` }),
							el('span', {
								className: 'wm-share-sub',
								text: `${levelLabel(lnk.level)} · token ${lnk.tokenPrefix}… · ${formatShortTime(lnk.createdAt)}`,
							}),
						]),
						el('div', { className: 'wm-share-item-actions' }, [
							el('button', {
								type: 'button',
								className: 'wm-button wm-sharing-btn-danger',
								text: 'Revoke',
								onClick: async () => {
									try {
										const res = await app.api(`/sharing/pages/${state.pageId}/links/${lnk.id}`, {
											method: 'DELETE',
										});
										state.links = Array.isArray(res.links) ? res.links : [];
										state.grants = Array.isArray(res.grants) ? res.grants : state.grants;
										notify('Share link revoked immediately.');
										renderOverlay();
									} catch (err) {
										notify(err?.message || 'Could not revoke link.', 'error');
									}
								},
							}),
						]),
					])
				);
			}
		}

		const copyBox = (url, heading) =>
			url
				? el('div', { className: 'wm-token-callout' }, [
						el('div', { className: 'wm-token-callout-label', text: `${heading} (shown once):` }),
						el('div', { className: 'wm-token-callout-row' }, [
							el('input', {
								type: 'text',
								readonly: true,
								className: 'wm-sharing-input wm-token-input',
								value: url,
							}),
							el('button', {
								type: 'button',
								className: 'wm-button',
								text: 'Copy',
								onClick: () => copyText(url, heading),
							}),
						]),
				  ])
				: null;

		const dialog = el(
			'div',
			{
				className: 'wm-sharing-modal',
				role: 'dialog',
				'aria-modal': 'true',
				'aria-labelledby': 'wm-share-modal-title',
			},
			[
				el('div', { className: 'wm-sharing-modal-header' }, [
					el('div', {}, [
						el('h2', { id: 'wm-share-modal-title', text: `Share “${state.pageTitle}”` }),
						el('p', {
							className: 'wm-sharing-subtitle',
							text: 'Grants apply to this page only. Private parent, sibling, and child pages stay hidden.',
						}),
					]),
					el('button', {
						type: 'button',
						className: 'wm-button wm-sharing-close',
						'aria-label': 'Close share dialog',
						text: '×',
						onClick: () => closePanel(true),
					}),
				]),
				el('div', { className: 'wm-sharing-modal-body' }, [
					el('section', { className: 'wm-share-section' }, [
						el('h3', { text: 'Invite outside collaborator' }),
						inviteForm,
						copyBox(state.lastCreatedInviteUrl, 'Invitation link'),
						state.invites.length > 0 ? invitesList : null,
					]),
					el('section', { className: 'wm-share-section' }, [
						el('h3', { text: 'People with page access' }),
						grantsList,
					]),
					el('section', { className: 'wm-share-section' }, [
						el('h3', { text: 'Revocable page links' }),
						linkForm,
						copyBox(state.lastCreatedLinkUrl, 'Share link'),
						linksList,
					]),
				]),
			]
		);

		return el(
			'div',
			{
				className: 'wm-sharing-backdrop',
				onClick: (e) => {
					if (e.target === e.currentTarget) closePanel(true);
				},
			},
			[dialog]
		);
	}

	function renderCommentsSection() {
		const container = el('div', { className: 'wm-discussion-body' });

		// Editor toggle for public comments open/closed
		if (state.controls.edit) {
			container.appendChild(
				el('div', { className: 'wm-discussion-settings-bar' }, [
					el('span', {
						text: state.discussions.commentsOpen ? 'Page comments are open' : 'Page comments are closed',
					}),
					el('button', {
						type: 'button',
						className: 'wm-button wm-button-sm',
						text: state.discussions.commentsOpen ? 'Close comments' : 'Reopen comments',
						onClick: async () => {
							try {
								const res = await app.api(`/sharing/pages/${state.pageId}/discussion-settings`, {
									method: 'POST',
									data: { commentsOpen: !state.discussions.commentsOpen },
								});
								state.discussions.commentsOpen = Boolean(res.commentsOpen);
								renderOverlay();
							} catch (err) {
								notify(err?.message || 'Could not update discussion setting.', 'error');
							}
						},
					}),
				])
			);
		}

		// New comment composer
		if (state.discussions.commentsOpen && state.discussions.canComment) {
			const { form } = buildMentionComposer({
				placeholder: 'Add a comment…',
				submitLabel: 'Comment',
				onSubmit: async ({ content, mentions }) => {
					try {
						const res = await app.api(`/sharing/pages/${state.pageId}/comments`, {
							method: 'POST',
							data: { content, parent_id: 0, mentions },
						});
						state.discussions.comments = Array.isArray(res.comments) ? res.comments : state.discussions.comments;
						notify('Comment posted.');
						await loadDiscussions();
					} catch (err) {
						notify(err?.message || 'Could not post comment.', 'error');
					}
				},
			});
			container.appendChild(form);
		} else if (!state.discussions.commentsOpen) {
			container.appendChild(
				el('p', { className: 'wm-share-empty', text: 'Commenting is turned off for this page.' })
			);
		}

		// Threaded comments list
		if (state.discussions.comments.length === 0) {
			container.appendChild(el('p', { className: 'wm-share-empty', text: 'No comments yet.' }));
			return container;
		}

		const list = el('div', { className: 'wm-thread-list' });
		for (const comment of state.discussions.comments) {
			const card = el('article', { className: 'wm-thread-card' }, [
				el('div', { className: 'wm-thread-meta' }, [
					el('strong', { text: comment.authorName }),
					el('span', { className: 'wm-thread-time', text: formatShortTime(comment.createdAt) }),
				]),
				el('p', { className: 'wm-thread-text', text: comment.content }),
				renderMentionBadges(comment.mentions),
			]);

			if (Array.isArray(comment.replies) && comment.replies.length > 0) {
				const repliesWrap = el('div', { className: 'wm-thread-replies' });
				for (const rep of comment.replies) {
					repliesWrap.appendChild(
						el('div', { className: 'wm-thread-reply' }, [
							el('div', { className: 'wm-thread-meta' }, [
								el('strong', { text: rep.authorName }),
								el('span', { className: 'wm-thread-time', text: formatShortTime(rep.createdAt) }),
							]),
							el('p', { className: 'wm-thread-text', text: rep.content }),
							renderMentionBadges(rep.mentions),
						])
					);
				}
				card.appendChild(repliesWrap);
			}

			if (state.discussions.commentsOpen && state.discussions.canComment) {
				if (state.replyingToCommentId === comment.id) {
					const { form } = buildMentionComposer({
						placeholder: `Reply to ${comment.authorName}…`,
						submitLabel: 'Reply',
						extraLeft: el('button', {
							type: 'button',
							className: 'wm-button wm-button-sm',
							text: 'Cancel',
							onClick: () => {
								state.replyingToCommentId = 0;
								renderOverlay();
							},
						}),
						onSubmit: async ({ content, mentions }) => {
							try {
								await app.api(`/sharing/pages/${state.pageId}/comments`, {
									method: 'POST',
									data: { content, parent_id: comment.id, mentions },
								});
								state.replyingToCommentId = 0;
								notify('Reply posted.');
								await loadDiscussions();
							} catch (err) {
								notify(err?.message || 'Could not post reply.', 'error');
							}
						},
					});
					card.appendChild(form);
				} else {
					card.appendChild(
						el('div', { className: 'wm-thread-actions' }, [
							el('button', {
								type: 'button',
								className: 'wm-link-btn',
								text: 'Reply',
								onClick: () => {
									state.replyingToCommentId = comment.id;
									renderOverlay();
								},
							}),
						])
					);
				}
			}
			list.appendChild(card);
		}
		container.appendChild(list);
		return container;
	}

	function captureCurrentSelectionAnchor() {
		if (state.cursor.selectedQuote) {
			return { blockId: state.cursor.blockId || '', quote: state.cursor.selectedQuote };
		}
		const sel = window.getSelection ? window.getSelection() : null;
		if (sel && !sel.isCollapsed) {
			const quote = String(sel.toString() || '').trim();
			if (quote) {
				return { blockId: '', quote: quote.slice(0, 240) };
			}
		}
		return null;
	}

	function renderNotesSection() {
		// Fail closed: editorial notes are strictly editors-only.
		if (!state.controls.edit) {
			return el('div', { className: 'wm-discussion-body' });
		}

		const container = el('div', { className: 'wm-discussion-body' });

		container.appendChild(
			el('div', { className: 'wm-private-notes-banner' }, [
				el('span', { text: 'Private to page editors — never shown publicly or to commenters.' }),
			])
		);

		// Anchor capture chip + new note composer
		const anchorRow = el('div', { className: 'wm-anchor-bar' });
		if (state.pendingAnchor) {
			anchorRow.appendChild(
				el('span', { className: 'wm-anchor-quote', text: `“${state.pendingAnchor.quote}”` })
			);
			anchorRow.appendChild(
				el('button', {
					type: 'button',
					className: 'wm-link-btn',
					text: 'Clear quote',
					onClick: () => {
						state.pendingAnchor = null;
						renderOverlay();
					},
				})
			);
		} else {
			anchorRow.appendChild(
				el('button', {
					type: 'button',
					className: 'wm-link-btn',
					text: '+ Attach selected text',
					onClick: () => {
						const captured = captureCurrentSelectionAnchor();
						if (!captured) {
							notify('Select a phrase in the page first to anchor a note.');
							return;
						}
						state.pendingAnchor = captured;
						renderOverlay();
					},
				})
			);
		}
		container.appendChild(anchorRow);

		const { form } = buildMentionComposer({
			placeholder: 'Add a private editorial note…',
			submitLabel: 'Add note',
			onSubmit: async ({ content, mentions }) => {
				try {
					await app.api(`/sharing/pages/${state.pageId}/notes`, {
						method: 'POST',
						data: {
							content,
							mentions,
							anchor: state.pendingAnchor,
						},
					});
					state.pendingAnchor = null;
					notify('Editorial note saved.');
					await loadDiscussions();
				} catch (err) {
					notify(err?.message || 'Could not save editorial note.', 'error');
				}
			},
		});
		container.appendChild(form);

		// Open / Resolved filter pills
		const openCount = state.discussions.notes.filter((n) => n.status !== 'resolved').length;
		const resolvedCount = state.discussions.notes.filter((n) => n.status === 'resolved').length;

		container.appendChild(
			el('div', { className: 'wm-filter-pills', role: 'tablist' }, [
				el('button', {
					type: 'button',
					role: 'tab',
					'aria-selected': state.noteFilter === 'open' ? 'true' : 'false',
					className: `wm-pill${state.noteFilter === 'open' ? ' is-active' : ''}`,
					text: `Open (${openCount})`,
					onClick: () => {
						state.noteFilter = 'open';
						renderOverlay();
					},
				}),
				el('button', {
					type: 'button',
					role: 'tab',
					'aria-selected': state.noteFilter === 'resolved' ? 'true' : 'false',
					className: `wm-pill${state.noteFilter === 'resolved' ? ' is-active' : ''}`,
					text: `Resolved (${resolvedCount})`,
					onClick: () => {
						state.noteFilter = 'resolved';
						renderOverlay();
					},
				}),
			])
		);

		const filtered = state.discussions.notes.filter((n) =>
			state.noteFilter === 'resolved' ? n.status === 'resolved' : n.status !== 'resolved'
		);

		if (filtered.length === 0) {
			container.appendChild(
				el('p', {
					className: 'wm-share-empty',
					text: state.noteFilter === 'resolved' ? 'No resolved notes.' : 'No open editorial notes.',
				})
			);
			return container;
		}

		const list = el('div', { className: 'wm-thread-list' });
		for (const note of filtered) {
			const anchorEl = note.anchor
				? el('div', { className: `wm-note-anchor${note.anchor.orphaned ? ' is-orphaned' : ''}` }, [
						el('span', { className: 'wm-anchor-quote', text: `“${note.anchor.quote}”` }),
						note.anchor.orphaned
							? el('span', { className: 'wm-anchor-badge', text: 'Orphaned text' })
							: note.anchor.blockId
							? el('button', {
									type: 'button',
									className: 'wm-link-btn',
									text: 'Jump',
									onClick: () => postToEditorIframe('focus-block', { blockId: note.anchor.blockId, quote: note.anchor.quote }),
							  })
							: null,
				  ])
				: null;

			const card = el('article', { className: 'wm-thread-card wm-note-card' }, [
				el('div', { className: 'wm-thread-meta' }, [
					el('strong', { text: note.authorName }),
					el('span', { className: 'wm-thread-time', text: formatShortTime(note.createdAt) }),
				]),
				anchorEl,
				el('p', { className: 'wm-thread-text', text: note.content }),
				renderMentionBadges(note.mentions),
			]);

			if (Array.isArray(note.replies) && note.replies.length > 0) {
				const repliesWrap = el('div', { className: 'wm-thread-replies' });
				for (const rep of note.replies) {
					repliesWrap.appendChild(
						el('div', { className: 'wm-thread-reply' }, [
							el('div', { className: 'wm-thread-meta' }, [
								el('strong', { text: rep.authorName }),
								el('span', { className: 'wm-thread-time', text: formatShortTime(rep.createdAt) }),
							]),
							el('p', { className: 'wm-thread-text', text: rep.content }),
							renderMentionBadges(rep.mentions),
						])
					);
				}
				card.appendChild(repliesWrap);
			}

			if (state.replyingToNoteId === note.id) {
				const { form: replyForm } = buildMentionComposer({
					placeholder: 'Reply to note…',
					submitLabel: 'Reply',
					extraLeft: el('button', {
						type: 'button',
						className: 'wm-button wm-button-sm',
						text: 'Cancel',
						onClick: () => {
							state.replyingToNoteId = '';
							renderOverlay();
						},
					}),
					onSubmit: async ({ content, mentions }) => {
						try {
							await app.api(`/sharing/pages/${state.pageId}/notes/${note.id}/replies`, {
								method: 'POST',
								data: { content, mentions },
							});
							state.replyingToNoteId = '';
							notify('Note reply saved.');
							await loadDiscussions();
						} catch (err) {
							notify(err?.message || 'Could not reply to note.', 'error');
						}
					},
				});
				card.appendChild(replyForm);
			} else {
				const nextStatus = note.status === 'resolved' ? 'open' : 'resolved';
				card.appendChild(
					el('div', { className: 'wm-thread-actions' }, [
						el('button', {
							type: 'button',
							className: 'wm-link-btn',
							text: 'Reply',
							onClick: () => {
								state.replyingToNoteId = note.id;
								renderOverlay();
							},
						}),
						el('button', {
							type: 'button',
							className: 'wm-link-btn',
							text: nextStatus === 'resolved' ? 'Resolve' : 'Reopen',
							onClick: async () => {
								try {
									await app.api(`/sharing/pages/${state.pageId}/notes/${note.id}/status`, {
										method: 'POST',
										data: { status: nextStatus },
									});
									notify(nextStatus === 'resolved' ? 'Note resolved.' : 'Note reopened.');
									await loadDiscussions();
								} catch (err) {
									notify(err?.message || 'Could not update note status.', 'error');
								}
							},
						}),
					])
				);
			}
			list.appendChild(card);
		}
		container.appendChild(list);
		return container;
	}

	function renderDiscussionsDrawer() {
		const tabs = el('div', { className: 'wm-drawer-tabs', role: 'tablist' }, [
			el('button', {
				type: 'button',
				role: 'tab',
				'aria-selected': state.activeDiscussionTab === 'comments' ? 'true' : 'false',
				className: `wm-drawer-tab${state.activeDiscussionTab === 'comments' ? ' is-active' : ''}`,
				text: `Comments (${state.counts.comments || 0})`,
				onClick: () => {
					state.activeDiscussionTab = 'comments';
					renderOverlay();
				},
			}),
			state.controls.edit
				? el('button', {
						type: 'button',
						role: 'tab',
						'aria-selected': state.activeDiscussionTab === 'notes' ? 'true' : 'false',
						className: `wm-drawer-tab${state.activeDiscussionTab === 'notes' ? ' is-active' : ''}`,
						text: `Editorial Notes (${state.counts.openNotes || 0})`,
						onClick: () => {
							state.activeDiscussionTab = 'notes';
							renderOverlay();
						},
				  })
				: null,
		]);

		const body = !state.discussions.loaded
			? el('div', { className: 'wm-discussion-body' }, [
					el('p', { className: 'wm-share-empty', text: 'Loading discussions…' }),
			  ])
			: state.activeDiscussionTab === 'notes' && state.controls.edit
			? renderNotesSection()
			: renderCommentsSection();

		return el(
			'aside',
			{
				id: 'wm-discussions-drawer',
				className: 'wm-discussions-drawer',
				role: 'dialog',
				'aria-modal': 'false',
				'aria-labelledby': 'wm-discussions-title',
			},
			[
				el('div', { className: 'wm-sharing-modal-header' }, [
					el('h2', { id: 'wm-discussions-title', text: 'Discussions' }),
					el('button', {
						type: 'button',
						className: 'wm-button wm-sharing-close',
						'aria-label': 'Close discussions',
						text: '×',
						onClick: () => closePanel(true),
					}),
				]),
				tabs,
				body,
			]
		);
	}

	function renderPresencePopover() {
		const modeSummary = state.nativeCollab?.active
			? 'Native WordPress live editing active'
			: state.nativeCollab?.supported
			? 'Workspace presence active (core live sync available)'
			: 'Workspace presence & revision guard active';

		const list = el('ul', { className: 'wm-presence-list' });
		if (state.presence.length === 0) {
			list.appendChild(el('li', { className: 'wm-share-empty', text: 'Only you are currently active.' }));
		} else {
			for (const p of state.presence) {
				const av = el('span', {
					className: 'wm-presence-avatar',
					text: initialsFor(p.name),
				});
				av.style.backgroundColor = p.color || '#4f46e5';
				const isSelf = p.sessionId === sessionId;
				list.appendChild(
					el('li', { className: 'wm-presence-row' }, [
						av,
						el('div', { className: 'wm-presence-row-meta' }, [
							el('strong', { text: isSelf ? `${p.name} (You)` : p.name }),
							el('span', {
								className: 'wm-share-sub',
								text: p.blockLabel || (p.mode === 'editing' ? 'Editing page' : 'Viewing page'),
							}),
						]),
					])
				);
			}
		}

		return el(
			'div',
			{
				className: 'wm-presence-popover',
				role: 'dialog',
				'aria-label': 'Active collaborators',
			},
			[
				el('div', { className: 'wm-sharing-modal-header' }, [
					el('div', {}, [
						el('h3', { text: 'Live collaborators' }),
						el('p', { className: 'wm-sharing-subtitle', text: modeSummary }),
					]),
					el('button', {
						type: 'button',
						className: 'wm-button wm-sharing-close',
						'aria-label': 'Close collaborators popover',
						text: '×',
						onClick: () => closePanel(true),
					}),
				]),
				el('div', { className: 'wm-presence-meta-strip' }, [
					el('span', { text: `Revision ${state.localRevision}` }),
					el('span', { text: state.draftDirty ? 'Unsaved local edits' : 'Synced' }),
				]),
				list,
			]
		);
	}

	function renderConflictModal() {
		const conflict = state.conflict || {};
		const dialog = el(
			'div',
			{
				className: 'wm-sharing-modal wm-conflict-modal',
				role: 'dialog',
				'aria-modal': 'true',
				'aria-labelledby': 'wm-conflict-title',
			},
			[
				el('div', { className: 'wm-sharing-modal-header' }, [
					el('div', {}, [
						el('h2', { id: 'wm-conflict-title', text: 'Resolve revision conflict' }),
						el('p', {
							className: 'wm-sharing-subtitle',
							text: `Your local draft is based on revision ${state.localRevision}. Server is at revision ${conflict.remoteRevision || '?'}${conflict.remoteUpdatedBy ? ` by ${conflict.remoteUpdatedBy}` : ''}.`,
						}),
					]),
					el('button', {
						type: 'button',
						className: 'wm-button wm-sharing-close',
						'aria-label': 'Close conflict dialog',
						text: '×',
						onClick: () => closePanel(true),
					}),
				]),
				el('div', { className: 'wm-sharing-modal-body' }, [
					el('div', { className: 'wm-conflict-compare' }, [
						el('div', { className: 'wm-conflict-pane' }, [
							el('h3', { text: `Server version (rev ${conflict.remoteRevision || '?'})` }),
							el('pre', {
								className: 'wm-conflict-preview',
								text: conflict.remoteContent || '(Loading server snapshot…)',
							}),
						]),
						el('div', { className: 'wm-conflict-pane' }, [
							el('h3', { text: `Your local draft (rev ${state.localRevision})` }),
							el('pre', {
								className: 'wm-conflict-preview',
								text: conflict.localDraft?.content || '(Local draft is open in the editor)',
							}),
						]),
					]),
					el('div', { className: 'wm-conflict-actions' }, [
						el('button', {
							type: 'button',
							className: 'wm-button',
							text: 'Copy local draft',
							onClick: () => copyText(conflict.localDraft?.content || '', 'Local draft'),
						}),
						el('button', {
							type: 'button',
							className: 'wm-button',
							text: 'Load server version',
							onClick: () => {
								state.localRevision = Number(conflict.remoteRevision || state.localRevision);
								state.draftDirty = false;
								state.conflict = null;
								state.connectionState = 'live';
								postToEditorIframe('apply-server-revision', {
									title: conflict.remoteTitle,
									content: conflict.remoteContent,
									reload: true,
								});
								notify('Loaded latest server revision.');
								closePanel(true);
								renderStatusBar();
							},
						}),
						el('button', {
							type: 'button',
							className: 'wm-button wm-sharing-btn-primary',
							text: 'Keep my draft & save',
							onClick: async () => {
								if (!conflict.localDraft) {
									notify('Save directly in the editor to keep your local draft.');
									closePanel(true);
									return;
								}
								try {
									const res = await app.api(`/sharing/pages/${state.pageId}/sync`, {
										method: 'POST',
										data: {
											base_revision: state.localRevision,
											title: conflict.localDraft.title,
											content: conflict.localDraft.content,
											force: true,
											session_id: sessionId,
										},
									});
									state.localRevision = Number(res.revision || state.localRevision + 1);
									state.draftDirty = false;
									state.conflict = null;
									state.connectionState = 'live';
									notify('Saved your local draft as the latest revision.');
									app.emit('pages-changed', { pageId: state.pageId });
									closePanel(true);
									renderStatusBar();
								} catch (err) {
									if (isConflictFailure(err)) {
										notify('Another save happened simultaneously. Refreshing conflict.', 'error');
										fetchConflictDetails();
									} else {
										notify(err?.message || 'Could not save draft.', 'error');
									}
								}
							},
						}),
					]),
				]),
			]
		);

		return el(
			'div',
			{
				className: 'wm-sharing-backdrop',
				onClick: (e) => {
					if (e.target === e.currentTarget) closePanel(true);
				},
			},
			[dialog]
		);
	}

	function renderOverlay() {
		ensureHosts();
		if (!overlayHost) {
			return;
		}
		overlayHost.textContent = '';

		if (!state.openPanel) {
			return;
		}
		if (state.openPanel === 'share' && state.controls.share) {
			overlayHost.appendChild(renderShareModal());
		} else if (state.openPanel === 'discussions' && state.controls.discuss) {
			overlayHost.appendChild(renderDiscussionsDrawer());
		} else if (state.openPanel === 'presence' && state.controls.presence) {
			overlayHost.appendChild(renderPresencePopover());
		} else if (state.openPanel === 'conflict' && state.conflict) {
			overlayHost.appendChild(renderConflictModal());
		}
	}

	function renderAll() {
		renderHeader();
		renderStatusBar();
		renderOverlay();
	}

	// ---- URL Share / Invitation Token Redemption ----

	async function redeemFromUrlIfPresent() {
		let params;
		try {
			params = new URLSearchParams(window.location.search);
		} catch (_err) {
			return;
		}
		const inviteToken = params.get('wp_mem_invite');
		const shareToken = params.get('wp_mem_share');
		const targetPageId = Number(params.get('wp_mem_page') || 0);

		if (!inviteToken && !shareToken) {
			return;
		}

		// Strip sensitive tokens from browser URL immediately.
		try {
			params.delete('wp_mem_invite');
			params.delete('wp_mem_share');
			params.delete('wp_mem_page');
			const cleanSearch = params.toString();
			const cleanUrl = `${window.location.pathname}${cleanSearch ? `?${cleanSearch}` : ''}${window.location.hash}`;
			window.history.replaceState(null, '', cleanUrl);
		} catch (_err) {
			// Ignore history API restrictions.
		}

		try {
			const res = await app.api('/sharing/redeem', {
				method: 'POST',
				data: {
					type: inviteToken ? 'invite' : 'link',
					token: inviteToken || shareToken,
					page_id: targetPageId,
				},
			});
			if (res && res.pageId) {
				notify(`Access granted (${levelLabel(res.level)}).`);
				app.emit('pages-changed', { pageId: res.pageId });
				app.go('read', Number(res.pageId));
			}
		} catch (err) {
			notify(err?.message || 'This share link or invitation is invalid or has been revoked.', 'error');
		}
	}

	// ---- Embedded Editor Bridge Messaging ----

	window.addEventListener('message', (event) => {
		if (event.origin !== window.location.origin) {
			return;
		}
		const msg = event.data;
		if (!msg || msg.source !== 'wp-mem-sharing-editor') {
			return;
		}
		if (msg.type === 'editor-state' && msg.data) {
			if (state.pageId && Number(msg.data.postId || 0) === state.pageId) {
				state.draftDirty = Boolean(msg.data.isDirty);
				state.cursor = {
					blockId: String(msg.data.blockId || ''),
					blockLabel: String(msg.data.blockLabel || ''),
					selection: msg.data.selection || null,
					selectedQuote: String(msg.data.selectedQuote || ''),
				};
				if (msg.data.nativeCollab) {
					state.nativeCollab = { ...state.nativeCollab, ...msg.data.nativeCollab };
				}
				if (state.controls.presence) {
					sendPresenceHeartbeat();
				}
			}
		} else if (msg.type === 'draft-snapshot' && msg.data) {
			if (state.conflict) {
				state.conflict.localDraft = {
					title: String(msg.data.title || ''),
					content: String(msg.data.content || ''),
					isDirty: Boolean(msg.data.isDirty),
				};
				if (state.openPanel === 'conflict') {
					renderOverlay();
				}
			}
		}
	});

	// ---- Global Keyboard & Lifecycle Hooks ----

	document.addEventListener('keydown', (e) => {
		if (e.key === 'Escape' && state.openPanel) {
			e.preventDefault();
			closePanel(true);
		}
	});

	window.addEventListener('online', () => {
		if (state.connectionState === 'reconnecting' && state.pageId) {
			state.backoffMs = 3000;
			if (state.controls.presence) {
				sendPresenceHeartbeat();
			} else {
				loadPageSharing(state.pageId, state.pageTitle);
			}
		}
	});

	window.addEventListener('offline', () => {
		if (state.pageId && state.controls.presence) {
			state.connectionState = 'reconnecting';
			renderHeader();
			renderStatusBar();
		}
	});

	window.addEventListener('pagehide', () => {
		leavePresence(state.pageId);
	});

	// ---- Workspace Event & Action Bindings ----

	if (typeof app.action === 'function') {
		app.action('edit-together', async () => {
			const id = state.pageId;
			const { openLiveSession } = await import('./sharing-live.mjs');
			if (state.pageId !== id || !state.controls.edit || app.route.view !== 'read') return;
			await openLiveSession(app, id, (blockId, blockLabel) => {
				if (state.pageId !== id) return;
				state.cursor = { blockId, blockLabel };
				sendPresenceHeartbeat();
			});
		});
		app.action('share', (trigger) => openPanel('share', trigger));
		app.action('discussions', (trigger) => openPanel('discussions', trigger));
		app.action('presence', (trigger) => openPanel('presence', trigger));
		app.action('conflict-resolve', (trigger) => openPanel('conflict', trigger));
	}

	app.on('route', (route) => {
		const view = String(route?.view || 'home');
		const id = Number(route?.id || 0);
		state.view = view;
		const isPageView = (view === 'read' || view === 'edit') && id > 0;
		if (!isPageView) {
			clearStalePageState('reset');
		} else if (id !== state.pageId) {
			// Clear previous page's controls immediately before loading new page.
			clearStalePageState('reset');
			loadPageSharing(id);
		} else if (state.controls.presence) {
			sendPresenceHeartbeat();
		}
	});

	app.on('page', (detail) => {
		const id = Number(detail?.id || 0);
		if (id <= 0) {
			clearStalePageState('reset');
			return;
		}
		if (id !== state.pageId || !state.access.read) {
			loadPageSharing(id, detail?.title || '');
		} else {
			state.pageTitle = detail?.title || state.pageTitle;
			renderHeader();
		}
	});

	app.on('pages-changed', () => {
		if (state.pageId && state.access.read) {
			loadPageSharing(state.pageId, state.pageTitle);
		}
	});

	ensureHosts();
	renderAll();

	// Non-blocking check for share/invite tokens in URL.
	redeemFromUrlIfPresent();
}
