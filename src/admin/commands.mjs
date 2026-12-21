/**
 * Workspace commands: keyboard shortcuts, search palette, quick capture, inbox, and help (#83).
 *
 * Pure functions are exported for unit testing and import safely under Node without DOM globals.
 */

const EDITABLE_TAGS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const EDITABLE_ROLES = new Set(['textbox', 'combobox', 'searchbox', 'spinbutton']);
const VALID_SEARCH_TYPES = new Set(['all', 'page', 'post', 'comment', 'record']);

export const sharedPageGuidance =
    'Pages shared with you appear under Shared in the sidebar. Ask the page owner to invite you using the email address for this account, then open the invitation link.';

export const databaseAccessGuidance = 'If you’re missing a database, ask a site administrator for access.';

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
 * Build in-product help topics accurately describing visible workspace controls (#39).
 *
 * @param {{ canCreate?: boolean, canCreatePost?: boolean, modules?: string[], isMac?: boolean }} options
 */
export function buildHelpTopics(options = {}) {
    const canCreate = Boolean(options.canCreate);
    const modules = Array.isArray(options.modules) ? options.modules : [];
    const mod = options.isMac ? '⌘' : 'Ctrl+';
    const shiftMod = options.isMac ? '⌘⇧' : 'Ctrl+Shift+';

    const hasDatabases = modules.length === 0 || modules.includes('databases');
    const hasSharing = modules.length === 0 || modules.includes('sharing');
    const hasTransfer = modules.length === 0 || modules.includes('transfer');

    const topics = [
        {
            id: 'editing',
            title: 'Editing pages and posts',
            summary: 'Work with pages and posts without leaving the workspace.',
            keywords: ['edit', 'write', 'draft', 'publish', 'block', 'page', 'post', 'create', 'new'],
            steps: [
                'Open a page or post from the sidebar, Favorites, Recent, or Search.',
                ...(canCreate ? ['Choose New page to start a page in the block editor.'] : []),
                ...(options.canCreatePost ? ['Choose New post to start a post in the block editor.'] : []),
                'When you have permission to change an item, its toolbar includes Edit.',
                'New posts and pages publish privately. Choose Public in the WordPress visibility settings to let visitors read them.',
            ],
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
            summary: 'Save notes or tasks in place and track updates on pages you can read.',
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
        topics.push({
            id: 'sharing',
            title: 'Sharing and discussions',
            summary: 'Manage page access, guest links, and page discussions.',
            keywords: [
                'share', 'shared', 'sharing', 'permissions', 'access', 'invite', 'guest', 'discussion', 'mention', 'collaborate',
            ],
            steps: [
                sharedPageGuidance,
                ...(hasDatabases ? ['Check All databases in the sidebar. ' + databaseAccessGuidance] : []),
                'Open a page and use the header actions to open Share or Discuss.',
                'If you manage the page, use Share to grant or revoke access.',
                'Mentions and page updates appear in Inbox for users with access to that page.',
            ],
        });
    }

    if (hasTransfer) {
        topics.push({
            id: 'imports',
            title: 'Imports, exports, and recovery',
            summary: 'Bring existing content into the workspace, export pages, or recover trash.',
            keywords: ['import', 'export', 'upload', 'markdown', 'html', 'trash', 'recover', 'tools'],
            steps: [
                'Choose Import or Trash from the sidebar.',
                'Use the page header actions to export an individual page or database view.',
                'Use WordPress admin at the bottom of the sidebar whenever you need native wp-admin tools.',
            ],
        });
    }

    topics.push({
        id: 'shortcuts',
        title: 'Keyboard shortcuts',
        summary: 'Navigate quickly without stealing shortcuts while typing in an editor.',
        keywords: ['keyboard', 'shortcut', 'hotkey', 'escape', 'keys'],
        shortcuts: [
            { keys: `${mod}K`, label: 'Open workspace search & command palette' },
            { keys: `${shiftMod}K`, label: 'Open Quick capture (note or task)' },
            { keys: `${shiftMod}U`, label: 'Open Inbox' },
            { keys: '?', label: 'Open Workspace help' },
            { keys: '↑ / ↓', label: 'Move through search results' },
            { keys: 'Enter', label: 'Open selected result or run command' },
            { keys: 'Esc', label: 'Close open dialog and restore focus' },
        ],
    });

    return topics;
}
