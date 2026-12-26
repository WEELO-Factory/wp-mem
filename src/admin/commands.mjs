/**
 * Workspace commands: keyboard shortcuts, search palette, quick capture, inbox, and help (#83).
 *
 * Pure functions are exported for unit testing and import safely under Node without DOM globals.
 */

import { sharingLabel, titleOf } from './tree.mjs';

const EDITABLE_TAGS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const EDITABLE_ROLES = new Set(['textbox', 'combobox', 'searchbox', 'spinbutton']);
const VALID_SEARCH_TYPES = new Set(['all', 'page', 'post', 'comment', 'record']);

export const sharedPageGuidance =
    'Pages shared with you appear under Shared in the sidebar. Ask the page owner to invite you using the email address for this account, then open the invitation link.';

export const databaseAccessGuidance = 'If you’re missing a database, ask a site administrator for access.';

const wikiUnavailableGuidance = 'Team Wiki is unavailable because you have no wiki pages to browse.';

export const noteGuidance =
    'Your note will be saved as a draft page under Personal. You and anyone who can edit the draft can read it. To give others access, open the saved page and choose Share.';

export const taskGuidance =
    'Tasks need a database you can edit. Choose New database in Quick capture or the sidebar, or request access from a site administrator.';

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
 * @param {object} event Keyboard event or plain descriptor.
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
 * Detect whether a DOM event target is a native form input or combobox/searchbox
 * where keyboard shortcuts should not be hijacked (#17).
 *
 * Distinct from isEditableTarget(): Gutenberg contenteditable blocks inside the
 * embedded editor canvas still allow the scoped workspace sidebar shortcut.
 *
 * @param {any} target DOM event target.
 * @returns {boolean}
 */
export function isFormInputTarget(target) {
    if (!target || typeof target !== 'object') {
        return false;
    }

    const tag = typeof target.tagName === 'string' ? target.tagName.toUpperCase() : '';
    if (EDITABLE_TAGS.has(tag)) {
        return true;
    }

    if (typeof target.getAttribute === 'function') {
        const role = target.getAttribute('role');
        if (role && ['combobox', 'searchbox', 'spinbutton'].includes(role.toLowerCase())) {
            return true;
        }
    }

    if (typeof target.closest === 'function') {
        if (target.closest('input, textarea, select, [role="combobox"], [role="searchbox"], [role="spinbutton"]')) {
            return true;
        }
    }

    return false;
}

/**
 * Decide whether a keyboard event should trigger or bridge the workspace sidebar toggle
 * (Ctrl/Cmd + \) without interfering with ordinary text input, IME composition,
 * Gutenberg editing shortcuts, or open menus/dialogs (#17).
 *
 * @param {object} event Keyboard event or plain descriptor.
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
 * @param {{ scope?: string, threadId?: string|number } | null | undefined} item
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
 * @param {object|null|undefined} item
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
 * @param {object|null|undefined} item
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
 * Build a concise, screen-reader-friendly metadata summary for an Inbox follow-up item (#397).
 *
 * @param {object|null|undefined} item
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
 * @param {{ followUps?: Array<object>, followUpCount?: number, followUpPagination?: object } | null | undefined} data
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
 * @param {object} item Search result payload.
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
 * Format the compact sharing status for a workspace search result, matching Recently visited (#454).
 *
 * Applies only to readable page and post results that carry server-evaluated sharing metadata.
 *
 * @param {object|null|undefined} item Search result payload.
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
 * Build title, sharing suffix, and secondary info for a workspace search result row (#454).
 *
 * Keeps the full title separate from the sharing suffix (matching Recently visited)
 * while preserving the empty-draft marker and permission-filtered snippet.
 *
 * @param {object|null|undefined} item Search result payload.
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
 * @param {object|null|undefined} result Search result payload.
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
 * @param {object} raw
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
 * @param {Array<{ id: string, title: string, keywords?: string[] }>} commands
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

/**
 * Map one server search-recovery suggestion to a valid, permission-checked workspace action (#385, #418).
 *
 * Returns null for unrecognized or disallowed destinations so Search never renders unavailable actions.
 *
 * @param {object|null|undefined} suggestion
 * @param {{ hasFilters?: boolean, hasQuery?: boolean, canCreate?: boolean, canBrowseDatabases?: boolean, canBrowseWiki?: boolean }} options
 * @returns {{ id: string, label: string } | null}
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
 * Build permission-safe empty-search recovery options for workspace search (#385, #418, #457).
 *
 * Uses permission-filtered server recovery suggestions when available, maps them to safe
 * workspace destinations without duplicates, omits Team Wiki browsing when no wiki pages
 * are accessible, and preserves local recovery when the server payload is unavailable.
 * Never discloses restricted titles or alters Quick capture / notifications.
 *
 * @param {{ query?: string, filters?: object, accessiblePages?: Array<object>, accessibleDatabases?: Array<object>, canCreate?: boolean, canBrowseDatabases?: boolean, canBrowseWiki?: boolean, workspaceEmpty?: boolean, serverRecovery?: object|null, existingActionIds?: Iterable<string> }} input
 * @returns {{ reason: 'workspace_empty'|'filters_active'|'query_no_match', message: string, actions: Array<{ id: string, label: string }>, suggestedPages: Array<object> }}
 */
export function buildSearchRecovery({
    query = '',
    filters = {},
    accessiblePages = [],
    accessibleDatabases = [],
    canCreate = false,
    canBrowseDatabases = true,
    canBrowseWiki = true,
    workspaceEmpty = false,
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
    const serverEmpty = hasServerRecovery && serverRecovery.reason === 'workspace_empty';
    const empty =
        Boolean(workspaceEmpty) ||
        serverEmpty ||
        (!hasServerRecovery && pages.length === 0 && databases.length === 0);

    const seen = new Set();
    if (existingActionIds && typeof existingActionIds[Symbol.iterator] === 'function') {
        for (const id of existingActionIds) {
            if (typeof id === 'string' && id.trim()) {
                seen.add(id.trim());
            }
        }
    }

    const actions = [];
    const pushUnique = (action) => {
        if (!action || !action.id || seen.has(action.id)) {
            return;
        }
        seen.add(action.id);
        actions.push(action);
    };

    let wikiAvailable = false;
    if (hasServerRecovery) {
        const options = {
            hasFilters,
            hasQuery: Boolean(normalizedQuery),
            canCreate: Boolean(canCreate),
            canBrowseDatabases: Boolean(canBrowseDatabases),
            canBrowseWiki: Boolean(canBrowseWiki) && !empty,
        };
        for (const suggestion of serverRecovery.suggestions) {
            const action = mapSearchRecoverySuggestion(suggestion, options);
            if (action?.id === 'wiki') wikiAvailable = true;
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
        if (canCreate) {
            pushUnique({ id: 'new', label: 'Start a new page' });
        }
        pushUnique({ id: 'help', label: 'Open Workspace help' });
    }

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

    const suggestedPages = !empty && (normalizedQuery || hasFilters) ? pages.slice(0, 3) : [];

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
 * @param {Array<object>} topics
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
 * @param {{ route?: { view?: string } | null, header?: { page?: object | null, database?: object | null } | null, pageAccess?: { hasPage?: boolean, isDatabase?: boolean, isRecord?: boolean, loaded?: boolean, controls?: { edit?: boolean, discuss?: boolean, share?: boolean } | null } | null }} state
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
 * Build in-product help topics accurately describing visible workspace controls (#39, #416).
 *
 * @param {{ canCreate?: boolean, canCreatePost?: boolean, canEditPages?: boolean, modules?: string[], isMac?: boolean, pageContext?: { objectType?: 'page'|'post'|'record'|'database', isDatabase?: boolean, isRecord?: boolean, mode?: 'read'|'edit'|'create'|'view', canEdit?: boolean, canCreateRecord?: boolean, canDiscuss?: boolean, canShare?: boolean } | null }} options
 */
export function buildHelpTopics(options = {}) {
    const canCreate = Boolean(options.canCreate);
    const canCreatePost = Boolean(options.canCreatePost);
    const canEditPages = options.canEditPages !== undefined ? Boolean(options.canEditPages) : canCreate;
    const modules = Array.isArray(options.modules) ? options.modules : [];
    const mod = options.isMac ? '⌘' : 'Ctrl+';
    const shiftMod = options.isMac ? '⌘⇧' : 'Ctrl+Shift+';
    const pageContext = options.pageContext && typeof options.pageContext === 'object' ? options.pageContext : null;

    const isDatabase = Boolean(pageContext && (pageContext.isDatabase || pageContext.objectType === 'database'));
    const isRecord = Boolean(pageContext && !isDatabase && (pageContext.isRecord || pageContext.objectType === 'record'));
    const objectType = pageContext
        ? isDatabase
            ? 'database'
            : isRecord
              ? 'record'
              : pageContext.objectType === 'post'
                ? 'post'
                : 'page'
        : null;
    const mode = pageContext
        ? pageContext.mode === 'edit' || pageContext.mode === 'create'
            ? pageContext.mode
            : isDatabase
              ? 'view'
              : 'read'
        : null;

    const canEditCurrent = pageContext ? Boolean(pageContext.canEdit) : canEditPages;
    const canCreateRecordCurrent = isDatabase
        ? pageContext.canCreateRecord !== undefined
            ? Boolean(pageContext.canCreateRecord)
            : canEditCurrent
        : false;
    const canDiscussCurrent = pageContext ? !isDatabase && Boolean(pageContext.canDiscuss) : canEditPages;
    const canShareCurrent = pageContext ? Boolean(pageContext.canShare) : canEditPages;

    const hasDatabases = modules.length === 0 || modules.includes('databases');
    const hasSharing = modules.length === 0 || modules.includes('sharing');
    const hasTransfer = modules.length === 0 || modules.includes('transfer');

    const screenEditingSteps = [];
    if (pageContext) {
        if (isDatabase) {
            if (canEditCurrent) {
                screenEditingSteps.push(
                    'To edit content from a database, open an editable record first—the record header includes Edit for the block editor, and Edit properties updates its fields.'
                );
                if (canCreateRecordCurrent) {
                    screenEditingSteps.push(
                        'Use New record on this database to add a row, or open Database options for settings and templates.'
                    );
                }
            } else {
                screenEditingSteps.push(
                    'This database is view-only for your account. Open a record to read it; when you have permission to change a record, its header includes Edit.'
                );
            }
        } else if (mode === 'create') {
            screenEditingSteps.push(
                `You are creating a new ${objectType === 'post' ? 'post' : 'page'} in the block editor. Choose Save in the page header when you are ready to save it.`
            );
        } else if (mode === 'edit') {
            screenEditingSteps.push(
                `You are editing this ${objectType} in the block editor. Choose Save in the page header to save your changes, or Read to return to reading view.`
            );
        } else if (canEditCurrent) {
            if (isRecord) {
                screenEditingSteps.push(
                    'Choose Edit in the page header to update this record in the block editor, or Edit properties to change its database fields.'
                );
            } else {
                screenEditingSteps.push(
                    `Choose Edit in the page header to update this ${objectType} in the block editor.`
                );
            }
        } else {
            screenEditingSteps.push(
                `This ${objectType} is view-only for your account. When you have permission to change an item, its page header includes Edit.`
            );
        }
    } else if (canEditPages) {
        screenEditingSteps.push(
            'Open a page, post, or database record to work on it. When you have permission to change an item, its page header includes Edit.'
        );
    } else {
        screenEditingSteps.push(
            'You have read-only access by default. When you have permission to change an item, its page header includes Edit.'
        );
    }

    const editingSteps = [
        'Open a page or post from the sidebar, Favorites, Recent, or Search.',
        ...(options.canSetAppearance ? ['Choose Appearance in the center of the sidebar footer to switch between Light, Dark, and System.'] : []),
        ...(canCreate ? ['Choose New page to start a page in the block editor.'] : []),
        ...(canCreatePost ? ['Choose New post to start a post in the block editor.'] : []),
        ...screenEditingSteps,
        ...(canCreate || canCreatePost || canEditPages
            ? [
                  'New posts and pages publish privately. Choose Public in the WordPress visibility settings to let visitors read them.',
              ]
            : []),
    ];

    const topics = [
        {
            id: 'editing',
            title: 'Editing pages and posts',
            summary: isDatabase
                ? canEditCurrent
                    ? 'Work with database records, pages, and posts without leaving the workspace.'
                    : 'Read accessible databases, records, pages, and posts in the workspace.'
                : canCreate || canCreatePost || canEditCurrent
                  ? 'Work with pages and posts without leaving the workspace.'
                  : 'Read accessible pages and posts in the workspace.',
            keywords: [
                'edit',
                'write',
                'draft',
                'publish',
                'block',
                'page',
                'post',
                'record',
                'database',
                'create',
                'new',
                'read',
                ...(options.canSetAppearance ? ['appearance', 'theme', 'dark', 'light'] : []),
            ],
            steps: editingSteps,
        },
        {
            id: 'search',
            title: 'Search and filters',
            summary: 'Jump straight to pages, posts, comments, and database records.',
            keywords: ['search', 'find', 'filter', 'author', 'person', 'date', 'comment', 'record', 'palette'],
            steps: [
                `Press ${mod}K to open the command palette, or choose Search in the sidebar for filters.`,
                'Type a title or phrase to search permitted pages, posts, comments, and records.',
                'Narrow matches by content type, person, or date range, then press ↑ / ↓ and Enter to open.',
            ],
        },
        {
            id: 'capture',
            title: 'Quick capture and Inbox',
            summary: canCreate
                ? 'Save notes or tasks in place and track updates on pages you can read.'
                : 'Track updates on pages you can read in Inbox.',
            keywords: ['capture', 'note', 'task', 'todo', 'inbox', 'unread', 'notifications'],
            steps: canCreate
                ? [
                      `Press ${shiftMod}K (or click Quick capture) to jot down a note or task without losing your current page.`,
                      'Review matching existing notes shown while typing to append follow-up details intentionally without overwriting existing content.',
                      noteGuidance,
                      ...(hasDatabases
                          ? ['Choose Task and select a database, owner, and due date to save a To do item.', taskGuidance]
                          : []),
                      `Press ${shiftMod}U (or click Inbox) to review permitted updates and mark them read.`,
                  ]
                : [
                      `Press ${shiftMod}U (or click Inbox) to review updates on pages you can read and mark them read.`,
                      'Quick capture requires page creation permissions.',
                  ],
        },
    ];

    if (hasSharing) {
        const sharingSteps = [
            sharedPageGuidance,
            ...(hasDatabases ? ['Check All databases in the sidebar. ' + databaseAccessGuidance] : []),
            ...(canShareCurrent && canDiscussCurrent
                ? [
                      'Open a page and use the header actions to open Share or Discuss.',
                      'If you manage the page, use Share to grant or revoke access.',
                  ]
                : canShareCurrent
                  ? ['Use Share in the header to grant or revoke access.']
                  : canDiscussCurrent
                    ? ['Use Discuss in the page header to read and post comments on this page.']
                    : []),
            'Mentions and page updates appear in Inbox for users with access to that page.',
        ];
        topics.push({
            id: 'sharing',
            title: 'Sharing and discussions',
            summary: canShareCurrent
                ? isDatabase
                    ? 'Manage database access and guest links.'
                    : 'Manage page access, guest links, and page discussions.'
                : canDiscussCurrent
                  ? 'Find pages sent to you and join page discussions.'
                  : 'Find pages and databases you can access and review updates in Inbox.',
            keywords: [
                'share',
                'shared',
                'sharing',
                'permissions',
                'access',
                'invite',
                'guest',
                'discussion',
                'mention',
                'collaborate',
            ],
            steps: sharingSteps,
        });
    }

    topics.push({
        id: 'wiki',
        title: 'Team wiki',
        summary: 'Check when your team last reviewed a guide, policy, or decision.',
        keywords: ['wiki', 'knowledge', 'handbook', 'guide', 'policy', 'decision', 'verified', 'review'],
        steps: [
            'Choose Team Wiki below Inbox in the sidebar to browse guides, policies, and decisions you can read.',
            'Each entry shows its path and verification status (Unreviewed, Verified, or Needs review).',
            ...(canEditPages
                ? [
                      'Choose a wiki root page on Team Wiki to scope the index to that page hierarchy.',
                      'Mark editable wiki pages as Verified or Needs review with an optional review note from Team Wiki or the page editor.',
                  ]
                : []),
        ],
    });

    if (hasTransfer) {
        const footerSteps = [
            'Choose Trash next to Help at the bottom of the sidebar to see deleted items you can access.',
            'Choose the WordPress logo next to the profile icon to open the dashboard (wp-admin).',
        ];
        topics.push(
            canCreate
                ? {
                      id: 'imports',
                      title: 'Imports, exports, and recovery',
                      summary: 'Bring existing content into the workspace, export pages, or recover trash.',
                      keywords: [
                          'import',
                          'export',
                          'upload',
                          'markdown',
                          'html',
                          'csv',
                          'zip',
                          'trash',
                          'recover',
                          'tools',
                      ],
                      steps: [
                          'Open the account menu using the profile icon and choose Import.',
                          'Import accepts Markdown (.md), plain text (.txt), CSV files (into databases with column type mapping), and Notion ZIP archives.',
                          'Use the page header actions to export an individual page or database view.',
                          ...footerSteps,
                      ],
                  }
                : {
                      id: 'imports',
                      title: 'Exports and recovery',
                      summary: 'Download readable pages or databases and open native WordPress tools.',
                      keywords: ['export', 'download', 'markdown', 'html', 'csv', 'trash', 'recover', 'tools'],
                      steps: [
                          'Use Export and history in the page header (or Export on a database) to download readable pages or database views.',
                          ...footerSteps,
                      ],
                  }
        );
    }

    topics.push({
        id: 'shortcuts',
        title: 'Keyboard shortcuts',
        summary: 'Navigate quickly without stealing shortcuts while typing in an editor.',
        keywords: ['keyboard', 'shortcut', 'hotkey', 'escape', 'keys', 'sidebar', 'table'],
        shortcuts: [
            { keys: `${mod}K`, label: 'Open workspace search & command palette' },
            { keys: `${mod}\\`, label: 'Toggle workspace sidebar (works in the embedded editor too)' },
            ...(canCreate ? [{ keys: `${shiftMod}K`, label: 'Open Quick capture (note or task)' }] : []),
            { keys: `${shiftMod}U`, label: 'Open Inbox' },
            { keys: '?', label: 'Open Workspace help' },
            {
                keys: 'Tab / Shift+Tab',
                label: 'Move between Table cells (Tab past the last cell, Shift+Tab before the first cell, or Esc to leave the table)',
            },
            { keys: '↑ / ↓', label: 'Move through search results' },
            { keys: 'Enter', label: 'Open selected result or run command' },
            { keys: 'Esc', label: 'Close open dialog and restore focus' },
        ],
    });

    return topics;
}

export const SEARCH_DEBOUNCE_MS = 200;

/**
 * Build the workspace search REST path for normalized filters and pagination offset (#455).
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
    }).filter(([, value]) => value !== '' && value != null);
    return '/search' + (entries.length ? '?' + new URLSearchParams(entries) : '');
}

function searchErrorMessage(error) {
    if (typeof error === 'string' && error.trim()) {
        return error.trim();
    }
    if (error && typeof error === 'object' && typeof error.message === 'string' && error.message.trim()) {
        return error.message.trim();
    }
    return 'Could not load search results.';
}

function mergeUniqueSearchItems(previous, batch) {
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

/**
 * Create the initial workspace search state with immediate loading feedback on open/reopen (#455).
 */
export function createWorkspaceSearchState() {
    const params = normalizeSearchFilters({});
    return {
        q: '',
        filters: {},
        params,
        dateError: '',
        offset: 0,
        path: '/search',
        delay: 0,
        requestId: 1,
        status: 'loading',
        loadingMore: false,
        items: [],
        total: 0,
        hasMore: false,
        authors: [],
        recovery: null,
        error: '',
    };
}

function transitionSearchQuery(state, nextQ, nextFilters, { debounce = false, forceReload = false } = {}) {
    const params = normalizeSearchFilters({ q: nextQ, ...nextFilters });
    const dateError = searchDateRangeError(params);
    if (dateError) {
        return {
            ...state,
            q: nextQ,
            filters: nextFilters,
            params,
            dateError,
            offset: 0,
            path: null,
            delay: 0,
            requestId: state.path !== null ? state.requestId + 1 : state.requestId,
            status: 'invalid',
            loadingMore: false,
            items: [],
            total: 0,
            hasMore: false,
            recovery: null,
            error: '',
        };
    }

    const nextPath = buildSearchRequestPath(params, 0);
    const sameCriteria =
        !forceReload &&
        params.q === state.params.q &&
        params.type === state.params.type &&
        params.author === state.params.author &&
        params.from === state.params.from &&
        params.to === state.params.to &&
        state.path !== null;

    if (sameCriteria) {
        return {
            ...state,
            q: nextQ,
            filters: nextFilters,
            params,
            dateError: '',
        };
    }

    return {
        ...state,
        q: nextQ,
        filters: nextFilters,
        params,
        dateError: '',
        offset: 0,
        path: nextPath,
        delay: debounce && params.q ? SEARCH_DEBOUNCE_MS : 0,
        requestId: state.requestId + 1,
        status: 'loading',
        loadingMore: false,
        items: [],
        total: 0,
        hasMore: false,
        recovery: null,
        error: '',
    };
}

/**
 * Pure state reducer for workspace search loading, debouncing, pagination, stale-response
 * rejection, clear, and error recovery (#455).
 *
 * @param {ReturnType<typeof createWorkspaceSearchState>} state
 * @param {object} action
 */
export function reduceWorkspaceSearch(state, action) {
    if (!action || typeof action !== 'object') {
        return state;
    }

    switch (action.type) {
        case 'set-query': {
            const nextQ = typeof action.value === 'string' ? action.value : '';
            return transitionSearchQuery(state, nextQ, state.filters, { debounce: true });
        }

        case 'set-filter': {
            if (!action.key) return state;
            const nextFilters = { ...state.filters, [action.key]: action.value };
            return transitionSearchQuery(state, state.q, nextFilters, { debounce: false });
        }

        case 'remove-filter': {
            if (!action.key || !(action.key in state.filters)) return state;
            const nextFilters = { ...state.filters };
            delete nextFilters[action.key];
            return transitionSearchQuery(state, state.q, nextFilters, { debounce: false });
        }

        case 'clear-filters': {
            return transitionSearchQuery(state, state.q, {}, { debounce: false });
        }

        case 'clear-all': {
            return transitionSearchQuery(state, '', {}, { debounce: false, forceReload: state.status === 'error' });
        }

        case 'load-more': {
            if (
                state.dateError ||
                !state.hasMore ||
                state.status === 'loading' ||
                state.loadingMore ||
                state.items.length === 0
            ) {
                return state;
            }
            const nextOffset = state.items.length;
            const nextPath = buildSearchRequestPath(state.params, nextOffset);
            if (!nextPath) return state;
            return {
                ...state,
                offset: nextOffset,
                path: nextPath,
                delay: 0,
                requestId: state.requestId + 1,
                loadingMore: true,
                error: '',
            };
        }

        case 'retry': {
            if (state.dateError || !state.path || state.status === 'loading' || state.loadingMore) {
                return state;
            }
            const isPagingRetry = state.offset > 0 && state.items.length > 0;
            return {
                ...state,
                delay: 0,
                requestId: state.requestId + 1,
                status: isPagingRetry ? 'ready' : 'loading',
                loadingMore: isPagingRetry,
                items: isPagingRetry ? state.items : [],
                total: isPagingRetry ? state.total : 0,
                hasMore: isPagingRetry ? state.hasMore : false,
                recovery: isPagingRetry ? state.recovery : null,
                error: '',
            };
        }

        case 'succeed': {
            if (action.requestId !== state.requestId) {
                return state;
            }
            const data = action.data && typeof action.data === 'object' ? action.data : {};
            const batch = Array.isArray(data.results) ? data.results : [];
            const rawOffset = data.offset;
            const batchOffset =
                rawOffset !== undefined && rawOffset !== null && Number.isFinite(Number(rawOffset))
                    ? Number(rawOffset)
                    : state.offset;
            const items = batchOffset === 0 ? batch : mergeUniqueSearchItems(state.items, batch);
            const rawTotal = data.total;
            const total =
                rawTotal !== undefined && rawTotal !== null && Number.isFinite(Number(rawTotal))
                    ? Number(rawTotal)
                    : items.length;
            return {
                ...state,
                status: items.length > 0 ? 'ready' : 'empty',
                loadingMore: false,
                items,
                total,
                hasMore: Boolean(data.hasMore),
                authors: Array.isArray(data.authors) ? data.authors : state.authors,
                recovery: data.recovery ?? null,
                error: '',
            };
        }

        case 'fail': {
            if (action.requestId !== state.requestId) {
                return state;
            }
            const preserveLoaded = state.offset > 0 && state.items.length > 0;
            return {
                ...state,
                status: preserveLoaded ? 'ready' : 'error',
                loadingMore: false,
                recovery: preserveLoaded ? state.recovery : null,
                error: searchErrorMessage(action.error),
            };
        }

        default:
            return state;
    }
}

/**
 * Format accessible status text for workspace search loading and result counts (#455).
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
