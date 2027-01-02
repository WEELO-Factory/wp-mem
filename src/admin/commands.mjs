/**
 * Workspace commands: keyboard shortcuts, search palette, quick capture, inbox, and help (#83).
 *
 * Pure functions are exported for unit testing and import safely under Node without DOM globals.
 */

import { isFormInputTarget } from './dom-guards.mjs';
import { HELP_GUIDANCE, buildSharedHelpTopics, platformMods } from './shared.mjs';
import { emptyDraftLabel, publicationLabel, sharingLabel, titleOf } from './tree.mjs';
import { visibleWikiShortcuts } from './wiki.mjs';

export { isFormInputTarget, platformMods };

const EDITABLE_TAGS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const EDITABLE_ROLES = new Set(['textbox', 'combobox', 'searchbox', 'spinbutton']);
export const workspaceSearchTypes = ['all', 'page', 'post', 'comment'];
export const searchLabels = { workspace: 'Search workspace', records: 'Search records' };
const VALID_SEARCH_TYPES = new Set([...workspaceSearchTypes, 'record']);

export const sharedPageGuidance = HELP_GUIDANCE.sharedPage;

export const databaseAccessGuidance = HELP_GUIDANCE.databaseAccess;

const wikiUnavailableGuidance = 'Team Wiki is unavailable because you have no wiki pages to browse.';

export const noteGuidance = HELP_GUIDANCE.note;

export const taskGuidance = HELP_GUIDANCE.task;

export function canSaveCapture(draft, destinations) {
    if (destinations?.canCreate === false || (!draft.title.trim() && !draft.text.trim())) return false;
    if (Number(draft.targetId) > 0) return draft.targetCanEdit !== false;
    if (draft.kind === 'note') return true;
    // A draft survives closing the dialog, but its selected database may no longer be writable.
    return Boolean(destinations?.databases.some((db) => db.id === Number(draft.databaseId)));
}

export function captureMatchQuery(draft) {
    if (!draft || typeof draft !== 'object') return null;
    const title = typeof draft.title === 'string' ? draft.title.trim() : '';
    const text = typeof draft.text === 'string' ? draft.text.trim() : '';
    if (title.length < 2 && text.length < 2) return null;
    return {
        title,
        text,
        kind: draft.kind === 'task' ? 'task' : 'note',
        databaseId: draft.kind === 'task' ? Number(draft.databaseId) || 0 : 0,
    };
}

export function captureMatchMeta(item) {
    const record = item.type === 'record';
    const status = record ? 'Record' : emptyDraftLabel(item) || publicationLabel(item);
    const sharing = !record && sharingLabel(item, { detail: item.status === 'publish' && item.passwordProtected === false });
    return [item.context, status, sharing, !item.canEdit && 'Read-only']
        .filter(Boolean)
        .join(' · ');
}

export function captureSubmitLabel(draft) {
    return Number(draft?.targetId) > 0 ? 'Update existing' : 'Save';
}

export function canCreateCaptureDatabase(destinations) {
    if (!destinations || destinations.canCreate === false) return false;
    return destinations.canCreateDatabase !== undefined ? Boolean(destinations.canCreateDatabase) : Boolean(destinations.canCreate);
}

export function canRequestCaptureAccess(destinations) {
    return Boolean(destinations && destinations.canCreate !== false && destinations.canRequestAccess);
}

export function hasTaskDraftContent(draft) {
    if (!draft || typeof draft !== 'object') return false;
    const title = typeof draft.title === 'string' ? draft.title.trim() : '';
    const text = typeof draft.text === 'string' ? draft.text.trim() : '';
    const ownerId = Number(draft.ownerId) || 0;
    const dueDate = typeof draft.dueDate === 'string' ? draft.dueDate.trim() : '';
    return Boolean(title || text || ownerId > 0 || dueDate);
}

export function buildCaptureDraftPayload(draft, requestedDatabaseId = 0) {
    if (!hasTaskDraftContent(draft)) return null;
    const dbId = Number(requestedDatabaseId) > 0 ? Number(requestedDatabaseId) : Number(draft.databaseId) || 0;
    return {
        title: typeof draft.title === 'string' ? draft.title.trim() : '',
        text: typeof draft.text === 'string' ? draft.text.trim() : '',
        ownerId: Number(draft.ownerId) > 0 ? Number(draft.ownerId) : 0,
        dueDate: typeof draft.dueDate === 'string' ? draft.dueDate.trim() : '',
        databaseId: dbId > 0 ? dbId : 0,
    };
}

export function applyPendingTaskDraft(currentDraft, pendingDraft) {
    if (!pendingDraft || typeof pendingDraft !== 'object' || !hasTaskDraftContent(pendingDraft)) {
        return currentDraft;
    }
    return {
        ...currentDraft,
        kind: 'task',
        title: typeof pendingDraft.title === 'string' ? pendingDraft.title : '',
        text: typeof pendingDraft.text === 'string' ? pendingDraft.text : '',
        ownerId: Number(pendingDraft.ownerId) > 0 ? Number(pendingDraft.ownerId) : 0,
        dueDate: typeof pendingDraft.dueDate === 'string' ? pendingDraft.dueDate : '',
        databaseId: Number(pendingDraft.databaseId) > 0 ? Number(pendingDraft.databaseId) : 0,
        targetId: 0,
        targetTitle: '',
        targetCanEdit: false,
        baseVersion: '',
    };
}

/**
 * Resolve a keyboard event descriptor to a workspace command action, or null.
 *
 * Ignores IME composition and never steals shortcuts while typing in an editable surface.
 *
 * @param {{ isComposing?: boolean, key?: string, keyCode?: number, editable?: boolean, metaKey?: boolean, ctrlKey?: boolean, altKey?: boolean, shiftKey?: boolean } | null | undefined} event Keyboard event or plain descriptor.
 * @returns {'search'|'capture'|'inbox'|'help'|null}
 */
export function shortcut(event) {
    if (!event || typeof event !== 'object') {
        return null;
    }

    if (event.isComposing || event.key === 'Process' || event.keyCode === 229) {
        return null;
    }

    if (event.editable) {
        return null;
    }

    const key = typeof event.key === 'string' ? event.key : '';
    if (!key) {
        return null;
    }

    const lower = key.toLowerCase();
    const hasPrimary = Boolean(event.metaKey || event.ctrlKey);
    const hasAlt = Boolean(event.altKey);
    const hasShift = Boolean(event.shiftKey);

    if (hasPrimary && !hasAlt && !hasShift && lower === 'k') {
        return 'search';
    }

    if (hasPrimary && !hasAlt && hasShift && lower === 'k') {
        return 'capture';
    }

    if (hasPrimary && !hasAlt && hasShift && lower === 'u') {
        return 'inbox';
    }

    if (!hasPrimary && !hasAlt && key === '?') {
        return 'help';
    }

    return null;
}

/**
 * Decide whether a keyboard event should trigger or bridge the workspace sidebar toggle
 * (Ctrl/Cmd + \) without interfering with ordinary text input, IME composition,
 * Gutenberg editing shortcuts, or open menus/dialogs (#17).
 *
 * @param {{ defaultPrevented?: boolean, isComposing?: boolean, key?: string, code?: string, keyCode?: number, metaKey?: boolean, ctrlKey?: boolean, altKey?: boolean, shiftKey?: boolean, hasOpenOverlay?: boolean, formInput?: boolean, target?: any } | null | undefined} event Keyboard event or plain descriptor.
 * @returns {boolean}
 */
export function shouldRouteSidebarToggle(event) {
    if (!event || typeof event !== 'object') {
        return false;
    }
    if (event.defaultPrevented || event.isComposing || event.key === 'Process' || event.keyCode === 229) {
        return false;
    }
    const hasPrimary = Boolean(event.metaKey || event.ctrlKey);
    if (!hasPrimary || event.altKey || event.shiftKey) {
        return false;
    }
    const isBackslash = event.key === '\\' || event.code === 'Backslash';
    if (!isBackslash) {
        return false;
    }
    if (event.hasOpenOverlay || event.formInput) {
        return false;
    }
    if (event.target && isFormInputTarget(event.target)) {
        return false;
    }
    return true;
}

/**
 * Count unread inbox notifications on pages the current user is permitted to read.
 *
 * @param {{ items?: Array<{ pageId?: number|string, read?: boolean }>, visible?: Iterable<number|string> }} input
 * @returns {number}
 */
export function inboxCount(input) {
    if (!input || typeof input !== 'object') {
        return 0;
    }

    const items = Array.isArray(input.items) ? input.items : [];
    const visibleSet = new Set();

    if (input.visible && typeof input.visible[Symbol.iterator] === 'function') {
        for (const id of input.visible) {
            if (id !== null && id !== undefined) {
                visibleSet.add(id);
            }
        }
    }

    if (visibleSet.size === 0 || items.length === 0) {
        return 0;
    }

    let count = 0;
    for (const item of items) {
        if (!item || typeof item !== 'object') {
            continue;
        }
        if (item.read) {
            continue;
        }
        if (item.pageId === null || item.pageId === undefined) {
            continue;
        }
        if (visibleSet.has(item.pageId)) {
            count += 1;
        }
    }

    return count;
}

/**
 * Extract an allowed read-route discussion target from a permitted inbox item, or null.
 *
 * @param {{ pageId?: number|string, scope?: string, threadId?: string|number } | null | undefined} item
 * @returns {{ scope: 'comment'|'note', threadId: string } | null}
 */
export function inboxTarget(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }
    const scope = item.scope === 'comment' || item.scope === 'note' ? item.scope : '';
    const threadId = item.threadId === null || item.threadId === undefined ? '' : String(item.threadId).trim();
    if (!scope || !threadId) {
        return null;
    }
    return { scope, threadId };
}

/**
 * Resolve workspace navigation for an inbox notification item (#67, #68, #386).
 *
 * @param {{ route?: { view?: string, id?: number|string } | null, pageId?: number|string, scope?: string, threadId?: string|number } | null | undefined} item
 * @returns {{ view: 'database', id: number } | { view: 'databases' } | { view: 'read', id: number, options?: { scope: 'comment'|'note', threadId: string } } | null}
 */
export function inboxNavigation(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }
    const route = item.route && typeof item.route === 'object' ? item.route : null;
    if (route?.view === 'database') {
        const dbId = Number(route.id ?? item.pageId);
        if (Number.isSafeInteger(dbId) && dbId > 0) {
            return { view: 'database', id: dbId };
        }
    }
    if (route?.view === 'databases') {
        return { view: 'databases' };
    }
    const pageId = Number(item.pageId ?? route?.id);
    if (!Number.isSafeInteger(pageId) || pageId <= 0) {
        return null;
    }
    const target = inboxTarget(item);
    return target ? { view: 'read', id: pageId, options: target } : { view: 'read', id: pageId };
}

/**
 * Resolve navigation arguments for an outstanding follow-up surfaced from Inbox (#397, #68).
 *
 * Open editorial notes navigate straight to Discuss focused on that note thread, while
 * database tasks, open checklists, and pending pages open the target document directly.
 *
 * @param {{ pageId?: number|string, databaseId?: number|string, kind?: string, scope?: string, threadId?: string|number } | null | undefined} item
 * @returns {{ view: 'read', id: number, options?: { scope: 'note', threadId: string } } | null}
 */
export function inboxFollowUpTarget(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }
    const pageId = Number(item.pageId);
    if (!Number.isSafeInteger(pageId) || pageId <= 0) {
        return null;
    }
    if (item.kind === 'note' && item.scope === 'note') {
        const threadId = item.threadId === null || item.threadId === undefined ? '' : String(item.threadId).trim();
        if (threadId) {
            return { view: 'read', id: pageId, options: { scope: 'note', threadId } };
        }
    }
    return { view: 'read', id: pageId };
}

/**
 * Build a concise, screen-reader-friendly metadata summary for an Inbox follow-up item.
 *
 * @param {{ overdue?: boolean, dueDate?: string, kind?: string, openCount?: number, status?: string, databaseId?: number, databaseName?: string, assignedToMe?: boolean } | null | undefined} item
 * @returns {string}
 */
export function formatFollowUpMeta(item) {
    if (!item || typeof item !== 'object') {
        return '';
    }
    const parts = [];
    if (item.overdue) {
        parts.push('Overdue');
    }
    if (typeof item.dueDate === 'string' && item.dueDate.trim()) {
        parts.push('Due ' + item.dueDate.trim());
    }
    if (item.kind === 'note') {
        const n = Number(item.openCount) || 1;
        parts.push(n === 1 ? '1 open note' : `${n} open notes`);
    } else if (item.kind === 'checklist') {
        const n = Number(item.openCount) || 1;
        parts.push(n === 1 ? '1 open checklist item' : `${n} open checklist items`);
    } else if (typeof item.status === 'string' && item.status.trim()) {
        parts.push(item.status.trim());
    }
    if (typeof item.databaseName === 'string' && item.databaseName.trim()) {
        parts.push(item.databaseName.trim());
    }
    if (item.assignedToMe && item.kind === 'task') {
        parts.push('Assigned to you');
    }
    return parts.join(' · ');
}

/**
 * Normalize follow-up pagination metadata from an Inbox response (#68, #421).
 *
 * Keeps page bounds, total count, visible item range, and Previous/Next availability
 * consistent even when an older response omits followUpPagination or access shrinks.
 *
 * @param {{ followUps?: Array<Record<string, any>>, followUpCount?: number, followUpPagination?: { perPage?: number, total?: number, totalPages?: number, page?: number, hasMore?: boolean } | null } | null | undefined} data
 * @returns {{ page: number, perPage: number, total: number, totalPages: number, hasMore: boolean, hasPrevious: boolean, start: number, end: number }}
 */
export function followUpPaginationState(data) {
    const items = Array.isArray(data?.followUps) ? data.followUps : [];
    const raw =
        data?.followUpPagination && typeof data.followUpPagination === 'object' ? data.followUpPagination : null;
    const perPageRaw = Number(raw?.perPage);
    const perPage = Number.isInteger(perPageRaw) && perPageRaw >= 1 ? Math.min(25, perPageRaw) : 12;
    const totalRaw = Number(raw?.total ?? data?.followUpCount ?? items.length);
    const total = Number.isFinite(totalRaw) && totalRaw >= 0 ? Math.max(items.length, Math.trunc(totalRaw)) : items.length;
    const totalPages = Math.max(1, Math.ceil(total / perPage));
    const pageRaw = Number(raw?.page);
    const page = Number.isInteger(pageRaw) && pageRaw >= 1 ? Math.min(pageRaw, totalPages) : 1;
    const hasMore = typeof raw?.hasMore === 'boolean' ? raw.hasMore && page < totalPages : page < totalPages;
    const hasPrevious = page > 1;
    const start = items.length > 0 ? (page - 1) * perPage + 1 : 0;
    const end = items.length > 0 ? start + items.length - 1 : 0;
    return { page, perPage, total, totalPages, hasMore, hasPrevious, start, end };
}

/**
 * Detect whether a DOM event target is an editable control or editor writing area.
 *
 * @param {any} target DOM event target.
 * @returns {boolean}
 */
export function isEditableTarget(target) {
    if (!target || typeof target !== 'object') {
        return false;
    }

    if (target.isContentEditable) {
        return true;
    }

    const tag = typeof target.tagName === 'string' ? target.tagName.toUpperCase() : '';
    if (EDITABLE_TAGS.has(tag)) {
        return true;
    }

    if (typeof target.getAttribute === 'function') {
        const ce = target.getAttribute('contenteditable');
        if (ce !== null && ce !== 'false') {
            return true;
        }
        const role = target.getAttribute('role');
        if (role && EDITABLE_ROLES.has(role.toLowerCase())) {
            return true;
        }
    }

    if (typeof target.closest === 'function') {
        if (
            target.closest(
                'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], .block-editor-writing-flow, .mce-content-body',
            )
        ) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve navigation arguments for a workspace search result (#35).
 *
 * Comment results pass an ephemeral discussion target on the read route while
 * keeping page, post, and record navigation on plain `#/read/<id>`.
 *
 * @param {{ route?: { view?: string, id?: number|string, discussion?: { scope?: string, threadId?: string|number } | null } | null, pageId?: number|string, databaseId?: number|string, type?: string, objectId?: number|string, id?: number|string, commentId?: number|string } | null | undefined} item Search result payload.
 * @returns {{ view: 'read', id: number, options?: { scope: 'comment'|'note', threadId: string } } | null}
 */
export function searchResultNavigation(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }

    const route = item.route && typeof item.route === 'object' ? item.route : null;
    const rawPageId =
        item.pageId ?? route?.id ?? (item.type === 'comment' ? 0 : (item.objectId ?? item.id));
    const pageId = Number(rawPageId);
    if (!Number.isSafeInteger(pageId) || pageId <= 0) {
        return null;
    }

    if (item.type === 'comment') {
        const discussion = route?.discussion && typeof route.discussion === 'object' ? route.discussion : null;
        const fromTypedId =
            typeof item.id === 'string' && /^comment:(\d+)$/.test(item.id) ? item.id.slice(8) : '';
        const rawThreadId = discussion?.threadId ?? item.commentId ?? item.objectId ?? fromTypedId;
        const threadId = rawThreadId === null || rawThreadId === undefined ? '' : String(rawThreadId).trim();
        const scope = discussion?.scope === 'note' ? 'note' : 'comment';
        if (threadId) {
            return { view: 'read', id: pageId, options: { scope, threadId } };
        }
    }

    return { view: 'read', id: pageId };
}

/**
 * Format the compact sharing status for a workspace search result, matching Recently visited.
 *
 * Applies only to readable page and post results that carry server-evaluated sharing metadata.
 *
 * @param {Record<string, any> | null | undefined} item Search result payload.
 * @returns {string}
 */
export function searchResultSharingLabel(item) {
    if (!item || typeof item !== 'object') {
        return '';
    }
    if (item.type !== 'page' && item.type !== 'post') {
        return '';
    }
    return sharingLabel(item);
}

/**
 * Build title, sharing suffix, and secondary info for a workspace search result row.
 *
 * Keeps the full title separate from the sharing suffix (matching Recently visited)
 * while preserving the empty-draft marker and permission-filtered snippet.
 *
 * @param {Record<string, any> | null | undefined} item Search result payload.
 * @returns {{ title: string, suffix: string, info: string }}
 */
export function searchResultRowParts(item) {
    const title = item && typeof item === 'object' ? titleOf(item) : '(Untitled)';
    const status = searchResultSharingLabel(item);
    const info = item?.isEmptyDraft ? 'Empty draft' : typeof item?.snippet === 'string' ? item.snippet : '';
    return {
        title,
        suffix: status ? ' · ' + status : '',
        info,
    };
}

/**
 * Format a WordPress command palette label for a workspace search result (#37, #446, #454).
 *
 * Preserves title and empty-draft/type markers, appending compact sharing status when present.
 *
 * @param {Record<string, any> | null | undefined} result Search result payload.
 * @returns {string}
 */
export function commandPaletteResultLabel(result) {
    if (!result || typeof result !== 'object') {
        return '';
    }
    const title = titleOf(result);
    const kind = result.isEmptyDraft ? 'Empty draft' : result.type || '';
    const sharing = searchResultSharingLabel(result);
    return [title, kind, sharing].filter(Boolean).join(' · ');
}

/**
 * Normalize workspace search filter state.
 *
 * @param {{ q?: string, type?: string, author?: number|string, from?: string, to?: string }} [raw]
 * @returns {{ q: string, type: string, author: number, from: string, to: string }}
 */
export function normalizeSearchFilters(raw = {}) {
    const q = typeof raw.q === 'string' ? raw.q.trim() : '';
    const type = typeof raw.type === 'string' && VALID_SEARCH_TYPES.has(raw.type) ? raw.type : 'all';
    const authorNum = Number.parseInt(String(raw.author ?? 0), 10);
    const author = Number.isFinite(authorNum) && authorNum > 0 ? authorNum : 0;
    const from = typeof raw.from === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(raw.from) ? raw.from : '';
    const to = typeof raw.to === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(raw.to) ? raw.to : '';
    return { q, type, author, from, to };
}

/**
 * Filter palette quick actions by query string.
 *
 * @param {Array<{ id: string, title: string, keywords?: string[], steps?: string[] }>} commands
 * @param {string} query
 */
export function filterCommands(commands, query) {
    const list = Array.isArray(commands) ? commands : [];
    const needle = typeof query === 'string' ? query.trim().toLowerCase() : '';
    if (!needle) {
        return list;
    }
    return list.filter((cmd) => {
        if (!cmd || typeof cmd.title !== 'string') {
            return false;
        }
        if (cmd.title.toLowerCase().includes(needle)) {
            return true;
        }
        if (Array.isArray(cmd.keywords)) {
            return cmd.keywords.some((kw) => String(kw).toLowerCase().includes(needle));
        }
        return false;
    });
}

/**
 * Validate inclusive search date bounds without silently swapping (#36).
 *
 * @param {{ from?: string, to?: string }} filters
 * @returns {string} Validation error message or empty string.
 */
export function searchDateRangeError({ from = '', to = '' } = {}) {
    if (from && to && from > to) {
        return 'The From date must be on or before the To date.';
    }
    return '';
}

/**
 * Describe active non-default workspace search filters so they remain visible when Filters is collapsed (#36).
 *
 * @param {{ type?: string, author?: number, from?: string, to?: string }} params
 * @param {Array<{ id: number, name: string }>} authors
 * @returns {Array<{ key: 'type'|'author'|'from'|'to', label: string }>}
 */
export function activeSearchFilters(params = {}, authors = []) {
    const active = [];
    if (params.type && params.type !== 'all') {
        active.push({
            key: 'type',
            label: 'Content: ' + params.type[0].toUpperCase() + params.type.slice(1),
        });
    }
    if (params.author > 0) {
        const match = Array.isArray(authors) ? authors.find((a) => Number(a.id) === Number(params.author)) : null;
        active.push({
            key: 'author',
            label: 'Author: ' + (match?.name || '#' + params.author),
        });
    }
    if (params.from) {
        active.push({ key: 'from', label: 'From: ' + params.from });
    }
    if (params.to) {
        active.push({ key: 'to', label: 'To: ' + params.to });
    }
    return active;
}

export const SEARCH_DEBOUNCE_MS = 200;

/**
 * Build the workspace search REST path for normalized filters and pagination offset.
 *
 * Returns null when the date range is invalid so no network request is scheduled.
 *
 * @param {{ q?: string, type?: string, author?: number, from?: string, to?: string }} params
 * @param {number} [offset=0]
 * @returns {string | null}
 */
export function buildSearchRequestPath(params = {}, offset = 0) {
    const normalized = normalizeSearchFilters(params);
    if (searchDateRangeError(normalized)) {
        return null;
    }
    const cleanOffset = Number.isInteger(Number(offset)) && Number(offset) > 0 ? Number(offset) : 0;
    const entries = Object.entries({
        ...normalized,
        type: normalized.type === 'all' ? '' : normalized.type,
        author: normalized.author || '',
        offset: cleanOffset || '',
    })
        .filter(([, value]) => value !== '' && value != null)
        .map(([key, value]) => [key, String(value)]);
    return '/search' + (entries.length ? '?' + new URLSearchParams(entries) : '');
}

// Opening, changing criteria and clearing all start from the same empty result set.
function startSearch(q, filters, previous, debounce = false) {
    const params = normalizeSearchFilters({ q, ...filters });
    const dateError = searchDateRangeError(params);
    return {
        q, filters, params, dateError,
        path: buildSearchRequestPath(params),
        delay: !dateError && debounce && params.q ? SEARCH_DEBOUNCE_MS : 0,
        requestId: (previous?.requestId ?? 0) + 1,
        status: dateError ? 'invalid' : 'loading',
        offset: 0,
        loadingMore: false,
        items: [],
        total: 0,
        hasMore: false,
        authors: previous?.authors ?? [],
        recovery: null,
        error: '',
    };
}

export function createWorkspaceSearchState() {
    return startSearch('', {});
}

function changeSearch(state, q, filters, debounce = false) {
    const next = startSearch(q, filters, state, debounce);
    // Keep in-flight requests and paginated results when only surrounding whitespace changed.
    if (state.status !== 'error' && Object.keys(next.params).every((key) => next.params[key] === state.params[key])) {
        return { ...state, q, filters };
    }
    return next;
}

function appendSearchResults(previous, batch) {
    const seen = new Set(previous.map((item) => item.type + '-' + item.id));
    const next = [...previous];
    for (const item of batch) {
        const key = item.type + '-' + item.id;
        if (!seen.has(key)) {
            seen.add(key);
            next.push(item);
        }
    }
    return next;
}

/** Preserve loaded pages through retries and ignore results for previous searches. */
export function reduceWorkspaceSearch(state, action) {
    if (action?.requestId != null && action.requestId !== state.requestId) return state;
    switch (action?.type) {
        case 'set-query':
            return changeSearch(state, typeof action.value === 'string' ? action.value : '', state.filters, true);
        case 'set-filter':
            return changeSearch(state, state.q, { ...state.filters, [action.key]: action.value });
        case 'remove-filter': {
            const filters = { ...state.filters };
            delete filters[action.key];
            return changeSearch(state, state.q, filters);
        }
        case 'clear-filters':
            return changeSearch(state, state.q, {});
        case 'clear-all':
            return changeSearch(state, '', {});
        case 'load-more':
        case 'retry': {
            if (!state.path || state.status === 'loading' || state.loadingMore) return state;
            const more = action.type === 'load-more';
            if (more && (!state.hasMore || !state.items.length)) return state;
            if (!more && !state.error) return state;
            const offset = more ? state.items.length : state.offset;
            return {
                ...state,
                offset,
                path: buildSearchRequestPath(state.params, offset),
                delay: 0,
                requestId: state.requestId + 1,
                status: offset ? 'ready' : 'loading',
                loadingMore: offset > 0,
                error: '',
            };
        }
        case 'succeed': {
            const data = action.data;
            const batch = Array.isArray(data.results) ? data.results : [];
            const items = state.offset ? appendSearchResults(state.items, batch) : batch;
            return {
                ...state,
                items,
                total: data.total ?? items.length,
                hasMore: Boolean(data.hasMore),
                authors: Array.isArray(data.authors) ? data.authors : state.authors,
                status: items.length ? 'ready' : 'empty',
                recovery: data.recovery ?? null,
                loadingMore: false,
                error: '',
            };
        }
        case 'fail': {
            const message = typeof action.error === 'string' ? action.error : action.error?.message;
            return {
                ...state,
                status: state.items.length ? 'ready' : 'error',
                loadingMore: false,
                error: (typeof message === 'string' && message.trim()) || 'Could not load search results.',
            };
        }
        default:
            return state;
    }
}

/**
 * Format accessible status text for workspace search loading and result counts.
 *
 * @param {ReturnType<typeof createWorkspaceSearchState>} state
 * @returns {string}
 */
export function searchStatusMessage(state) {
    if (!state || state.status === 'invalid' || state.status === 'error' || state.status === 'empty') {
        return '';
    }
    if (state.status === 'loading') {
        const hasCriteria = Boolean(state.params?.q) || activeSearchFilters(state.params).length > 0;
        return hasCriteria ? 'Searching accessible results…' : 'Loading accessible results…';
    }
    const countLabel = `Showing ${state.items.length} of ${state.total} ${state.total === 1 ? 'result' : 'results'}`;
    if (state.loadingMore) {
        return `${countLabel} · Loading more results…`;
    }
    return state.items.length > 0 ? countLabel : '';
}

/**
 * Map one server search-recovery suggestion to a valid, permission-checked workspace action (#385, #418, #496).
 *
 * Returns null for unrecognized or disallowed destinations so Search never renders unavailable actions.
 *
 * @param {{ id?: string, label?: string, pageId?: number|string } | null | undefined} suggestion
 * @param {{ hasFilters?: boolean, hasQuery?: boolean, canCreate?: boolean, canBrowseDatabases?: boolean, canBrowseWiki?: boolean }} [options]
 * @returns {{ id: string, label: string, view?: 'read', pageId?: number } | null}
 */
export function mapSearchRecoverySuggestion(
    suggestion,
    {
        hasFilters = false,
        hasQuery = false,
        canCreate = false,
        canBrowseDatabases = true,
        canBrowseWiki = true,
    } = {}
) {
    if (!suggestion || typeof suggestion !== 'object') {
        return null;
    }

    const id = typeof suggestion.id === 'string' ? suggestion.id.trim() : '';
    if (id.startsWith('browse-wiki-home:')) {
        if (!canBrowseWiki) {
            return null;
        }
        const pageId = Number(suggestion.pageId ?? id.slice('browse-wiki-home:'.length));
        if (!Number.isSafeInteger(pageId) || pageId <= 0) {
            return null;
        }
        const label =
            typeof suggestion.label === 'string' && suggestion.label.trim()
                ? suggestion.label.trim()
                : 'Open handbook';
        return { id: `read:${pageId}`, view: 'read', pageId, label };
    }

    switch (id) {
        case 'clear-filters':
            return hasFilters ? { id: 'clear-filters', label: 'Search without filters' } : null;
        case 'clear-query':
            return hasQuery ? { id: 'clear-query', label: 'Show all accessible items' } : null;
        case 'browse-pages':
            return { id: 'home', label: 'Browse Home' };
        case 'browse-databases':
            return canBrowseDatabases ? { id: 'databases', label: 'Browse databases' } : null;
        case 'browse-wiki':
            return canBrowseWiki ? { id: 'wiki', label: 'Browse Team Wiki' } : null;
        case 'create-page':
            return canCreate ? { id: 'new', label: 'Start a new page' } : null;
        case 'help':
            return { id: 'help', label: 'Open Workspace help' };
        default:
            return null;
    }
}

/**
 * Build permission-safe empty-search recovery options for workspace search (#385, #418, #457, #496).
 *
 * Uses permission-filtered server recovery suggestions when available, maps them to safe
 * workspace destinations without duplicates, omits Team Wiki browsing when no wiki pages
 * are accessible, and preserves local recovery when the server payload is unavailable.
 * Never discloses restricted titles or alters Quick capture / notifications.
 *
 * @param {{ query?: string, filters?: { type?: string, author?: number|string, from?: string, to?: string }, accessiblePages?: Array<{ id?: number|string } & Record<string, any>>, accessibleDatabases?: Array<{ id?: number|string } & Record<string, any>>, wikiHomes?: Array<{ id?: number|string, title?: string, kind?: string }>, canCreate?: boolean, canBrowseDatabases?: boolean, canBrowseWiki?: boolean, workspaceEmpty?: boolean, serverRecovery?: { reason?: string, accessibleCount?: number, message?: string, suggestions?: Array<{ id?: string, label?: string, pageId?: number|string, ability?: string }>, suggestedPages?: Array<{ id?: number|string } & Record<string, any>>, wikiHomes?: Array<{ id?: number|string, title?: string, kind?: string }> } | null, existingActionIds?: Iterable<string> }} [input]
 * @returns {{ reason: 'workspace_empty'|'filters_active'|'query_no_match', message: string, actions: Array<{ id: string, label: string, view?: 'read', pageId?: number }>, suggestedPages: Array<Record<string, any>> }}
 */
export function buildSearchRecovery({
    query = '',
    filters = {},
    accessiblePages = [],
    accessibleDatabases = [],
    wikiHomes = [],
    canCreate = false,
    canBrowseDatabases = true,
    canBrowseWiki = true,
    workspaceEmpty,
    serverRecovery = null,
    existingActionIds = [],
} = {}) {
    const normalizedQuery = typeof query === 'string' ? query.trim() : '';
    const hasFilters = Boolean(
        (filters?.type && filters.type !== 'all') ||
            Number(filters?.author) > 0 ||
            Boolean(filters?.from) ||
            Boolean(filters?.to)
    );
    const databases = Array.isArray(accessibleDatabases) ? accessibleDatabases.filter((d) => d && d.id) : [];
    const hasServerRecovery = Boolean(
        serverRecovery && typeof serverRecovery === 'object' && Array.isArray(serverRecovery.suggestions)
    );
    // The local tree can include titles whose grants were revoked after the workspace opened.
    const source = hasServerRecovery ? serverRecovery.suggestedPages : accessiblePages;
    const pages = Array.isArray(source) ? source.filter((p) => p && p.id) : [];
    // The workspace can also gain its first readable document while Search is open.
    const empty = hasServerRecovery
        ? serverRecovery.reason === 'workspace_empty'
        : workspaceEmpty ?? (pages.length === 0 && databases.length === 0);

    const seen = new Set();
    if (existingActionIds && typeof existingActionIds[Symbol.iterator] === 'function') {
        for (const id of existingActionIds) {
            if (typeof id === 'string' && id.trim()) {
                seen.add(id.trim());
            }
        }
    }

    const actions = [];
    const wikiActionPageIds = new Set();
    const pushUnique = (action) => {
        if (!action || !action.id || seen.has(action.id)) {
            return;
        }
        seen.add(action.id);
        actions.push(action);
    };

    let wikiAvailable = false;
    if (hasServerRecovery) {
        // A fresh search can add or revoke access independently of the cached sidebar.
        // When the server lists destinations, use its current IDs and titles.
        const currentHomes = Array.isArray(serverRecovery.wikiHomes)
            ? new Map(visibleWikiShortcuts({ wikiHomes: serverRecovery.wikiHomes }).map((home) => [home.key, home]))
            : null;
        const options = {
            hasFilters,
            hasQuery: Boolean(normalizedQuery),
            canCreate: Boolean(canCreate),
            canBrowseDatabases: Boolean(canBrowseDatabases),
            canBrowseWiki: Boolean(canBrowseWiki) && !empty,
        };
        for (const suggestion of serverRecovery.suggestions) {
            const action = mapSearchRecoverySuggestion(suggestion, options);
            if (action?.id === 'wiki' || action?.view === 'read') {
                if (currentHomes) {
                    const home = currentHomes.get(action.id);
                    if (!home) continue;
                    if (home.kind === 'home') action.label = `Open ${home.title}`;
                }
                wikiAvailable = true;
                if (action.pageId) {
                    wikiActionPageIds.add(Number(action.pageId));
                }
            }
            pushUnique(action);
        }
    } else {
        if (hasFilters) {
            pushUnique({ id: 'clear-filters', label: 'Search without filters' });
        }
        if (normalizedQuery) {
            pushUnique({ id: 'clear-query', label: 'Show all accessible items' });
        }
        pushUnique({ id: 'home', label: 'Browse Home' });
        if (canBrowseDatabases && databases.length > 0) {
            pushUnique({ id: 'databases', label: 'Browse databases' });
        }
        if (canBrowseWiki && !empty) {
            for (const home of visibleWikiShortcuts({ wikiHomes })) {
                wikiAvailable = true;
                if (home.kind === 'legacy') {
                    pushUnique({ id: 'wiki', label: 'Browse Team Wiki' });
                } else {
                    wikiActionPageIds.add(home.id);
                    pushUnique({ id: home.key, view: 'read', pageId: home.id, label: `Open ${home.title}` });
                }
            }
        }
        if (canCreate) {
            pushUnique({ id: 'new', label: 'Start a new page' });
        }
        pushUnique({ id: 'help', label: 'Open Workspace help' });
    }

    /** @type {'workspace_empty'|'filters_active'|'query_no_match'} */
    let reason = 'query_no_match';
    const destinations = wikiAvailable ? 'accessible pages or Team Wiki' : 'accessible pages';
    let message = `Try broader terms, browse ${destinations}, or ask the page owner or a site administrator for access.`;

    if (empty) {
        reason = 'workspace_empty';
        message = sharedPageGuidance + ' ' + databaseAccessGuidance;
    } else if (hasFilters || (hasServerRecovery && serverRecovery.reason === 'filters_active')) {
        reason = 'filters_active';
        message = 'Active filters may be hiding matches. Broaden the search or browse accessible pages below.';
    }
    if (!wikiAvailable && (empty || hasServerRecovery || !canBrowseWiki)) {
        message += ' ' + wikiUnavailableGuidance;
    }

    const suggestedPages =
        !empty && (normalizedQuery || hasFilters)
            ? pages.filter((p) => !wikiActionPageIds.has(Number(p.id))).slice(0, 3)
            : [];

    return {
        reason,
        message,
        actions,
        suggestedPages,
    };
}

/**
 * Filter help topics across title, summary, keywords, step text, and shortcut labels (#39).
 *
 * @param {Array<{ id?: string, title?: string, summary?: string, keywords?: string[], steps?: string[], shortcuts?: Array<{ keys?: string, label?: string }> }>} topics
 * @param {string} query
 */
export function filterHelpTopics(topics, query) {
    const list = Array.isArray(topics) ? topics : [];
    const needle = typeof query === 'string' ? query.trim().toLowerCase() : '';
    if (!needle) {
        return list;
    }
    return list.filter((topic) => {
        if (!topic || typeof topic !== 'object') {
            return false;
        }
        if (typeof topic.title === 'string' && topic.title.toLowerCase().includes(needle)) {
            return true;
        }
        if (typeof topic.summary === 'string' && topic.summary.toLowerCase().includes(needle)) {
            return true;
        }
        if (Array.isArray(topic.keywords) && topic.keywords.some((kw) => String(kw).toLowerCase().includes(needle))) {
            return true;
        }
        if (Array.isArray(topic.steps) && topic.steps.some((step) => String(step).toLowerCase().includes(needle))) {
            return true;
        }
        if (
            Array.isArray(topic.shortcuts) &&
            topic.shortcuts.some(
                (item) =>
                    String(item?.keys || '').toLowerCase().includes(needle) ||
                    String(item?.label || '').toLowerCase().includes(needle)
            )
        ) {
            return true;
        }
        return false;
    });
}

/**
 * Derive screen- and permission-aware Help context from the active workspace
 * route, header object, and loaded sharing controls (#39, #416).
 *
 * @param {{ route?: { view?: string, id?: number|string } | null, header?: { title?: string, page?: { id?: number|string, title?: string, isRecord?: boolean, postType?: string, canEdit?: boolean } | null, database?: { id?: number|string, title?: string, canEdit?: boolean, canCreateRecord?: boolean } | null } | null, pageAccess?: { hasPage?: boolean, isDatabase?: boolean, isRecord?: boolean, loaded?: boolean, controls?: { edit?: boolean, discuss?: boolean, share?: boolean } | null } | null }} [state]
 */
export function buildHelpPageContext({ route = null, header = null, pageAccess = null } = {}) {
    const view = typeof route?.view === 'string' ? route.view : '';
    const page = header?.page && typeof header.page === 'object' ? header.page : null;
    const database = !page && header?.database && typeof header.database === 'object' ? header.database : null;
    const accessLoaded = Boolean(pageAccess?.loaded);
    const controls = pageAccess?.controls || null;

    if (view === 'database' || database || pageAccess?.isDatabase) {
        const canEdit =
            accessLoaded && controls
                ? Boolean(controls.edit) && (database ? Boolean(database.canEdit) : true)
                : Boolean(database?.canEdit ?? controls?.edit);
        const canCreateRecord =
            database && database.canCreateRecord !== undefined ? Boolean(database.canCreateRecord) && canEdit : canEdit;
        return {
            objectType: 'database',
            isDatabase: true,
            isRecord: false,
            mode: 'view',
            canEdit,
            canCreateRecord,
            canDiscuss: false,
            canShare: Boolean(controls?.share),
        };
    }

    if (view === 'new' || view === 'new-post') {
        return {
            objectType: view === 'new-post' ? 'post' : 'page',
            isDatabase: false,
            isRecord: false,
            mode: 'create',
            canEdit: true,
            canCreateRecord: false,
            canDiscuss: false,
            canShare: false,
        };
    }

    if (page || pageAccess?.hasPage) {
        const isRecord = Boolean(page?.isRecord || page?.postType === 'wp_mem_record' || pageAccess?.isRecord);
        const objectType = isRecord ? 'record' : page?.postType === 'post' ? 'post' : 'page';
        const mode = view === 'edit' ? 'edit' : 'read';
        const canEdit =
            mode === 'edit'
                ? true
                : accessLoaded && controls
                  ? Boolean(controls.edit) && page?.canEdit !== false
                  : Boolean(page?.canEdit ?? controls?.edit);
        return {
            objectType,
            isDatabase: false,
            isRecord,
            mode,
            canEdit,
            canCreateRecord: false,
            canDiscuss: Boolean(controls?.discuss),
            canShare: Boolean(controls?.share),
        };
    }

    return null;
}

/**
 * Build in-product help topics accurately describing visible workspace controls (#39, #416, #471).
 *
 * Driven by includes/workspace-manifest.json via src/admin/shared.mjs so UI help
 * and the PHP MCP help ability stay identical.
 *
 * @param {{ canCreate?: boolean, canCreatePost?: boolean, canEditPages?: boolean, canSetAppearance?: boolean, hasAccessibleWiki?: boolean, modules?: string[], isMac?: boolean, platform?: 'mac'|'standard', pageContext?: { objectType?: 'page'|'post'|'record'|'database', isDatabase?: boolean, isRecord?: boolean, mode?: 'read'|'edit'|'create'|'view', canEdit?: boolean, canCreateRecord?: boolean, canDiscuss?: boolean, canShare?: boolean } | null }} [options]
 * @returns {Array<{ id: string, title: string, summary: string, keywords: string[], steps?: string[], shortcuts?: Array<{ keys: string, label: string }> }>}
 */
export function buildHelpTopics(options = {}) {
    return buildSharedHelpTopics(options);
}
