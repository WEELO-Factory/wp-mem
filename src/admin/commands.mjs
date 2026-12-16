/**
 * Workspace commands: keyboard shortcuts, search palette, quick capture, inbox, and help (#83).
 *
 * Pure functions are exported for unit testing and import safely under Node without DOM globals.
 */

const EDITABLE_TAGS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const EDITABLE_ROLES = new Set(['textbox', 'combobox', 'searchbox', 'spinbutton']);
const VALID_SEARCH_TYPES = new Set(['all', 'page', 'comment', 'record']);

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
 * @param {{ canCreate?: boolean, modules?: string[], isMac?: boolean }} options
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
            title: 'Editing pages',
            summary: 'Read, create, and update pages without leaving the workspace.',
            keywords: ['edit', 'write', 'draft', 'publish', 'block', 'page', 'create', 'new'],
            steps: canCreate
                ? [
                      'Open any page from the sidebar tree, Favorites, Recent, or Search.',
                      'Click New page in the sidebar to start a fresh page in the block editor.',
                      'Use Edit in the page toolbar to modify blocks, save drafts, or publish changes.',
                  ]
                : [
                      'Open any readable page from the sidebar tree, Favorites, Recent, or Search.',
                      'Your account has read-only access, so creation and editing controls stay hidden.',
                  ],
        },
        {
            id: 'search',
            title: 'Search and filters',
            summary: 'Jump straight to pages, comments, and database records.',
            keywords: ['search', 'find', 'filter', 'author', 'person', 'date', 'comment', 'record', 'palette'],
            steps: [
                `Press ${mod}K (or click Search in the sidebar) to open the command palette.`,
                'Type a title or phrase to search permitted pages, comments, and records.',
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
                      hasDatabases
                          ? 'Switch to Task to file an item with status To do into any database you can edit.'
                          : 'Switch to Task to save a task with status To do.',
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
            keywords: ['share', 'sharing', 'permissions', 'access', 'guest', 'discussion', 'mention', 'collaborate'],
            steps: [
                'Open a page and use the header actions to open Share or Discussions.',
                'Grant or revoke read, comment, or edit access per page without leaving the workspace.',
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
                'Open the Tools section in the sidebar to import files or review trashed items.',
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

/* -------------------------------------------------------------------------- */
/* DOM Helpers & Icons (only executed inside mount())                         */
/* -------------------------------------------------------------------------- */

function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, val] of Object.entries(attrs)) {
        if (val === undefined || val === null || val === false) {
            continue;
        }
        if (key === 'className') {
            node.className = val;
        } else if (key === 'text') {
            node.textContent = String(val);
        } else if (key === 'dataset' && typeof val === 'object') {
            for (const [dk, dv] of Object.entries(val)) {
                if (dv !== undefined && dv !== null) {
                    node.dataset[dk] = String(dv);
                }
            }
        } else if (key.startsWith('on') && typeof val === 'function') {
            node.addEventListener(key.slice(2).toLowerCase(), val);
        } else if (val === true) {
            node.setAttribute(key, '');
        } else {
            node.setAttribute(key, String(val));
        }
    }
    for (const child of Array.isArray(children) ? children : [children]) {
        if (child === null || child === undefined || child === false) {
            continue;
        }
        node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
    }
    return node;
}

const SVG_NS = 'http://www.w3.org/2000/svg';

function iconSvg(kind) {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.5');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('wm-cmd-icon');

    const paths = {
        search: ['M7 12A5 5 0 1 0 7 2a5 5 0 0 0 0 10Z', 'M14 14l-3.2-3.2'],
        page: ['M4 2.5h5.5L13 6v7.5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-10a1 1 0 0 1 1-1Z', 'M9.5 2.5V6H13'],
        comment: ['M3 3.5h10a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1H6.5L3 14v-2.5H3a1 1 0 0 1-1-1v-6a1 1 0 0 1 1-1Z'],
        record: ['M2.5 4h11v8.5h-11Z', 'M2.5 7h11', 'M6.5 7v5.5'],
        command: ['M3 5l3 3-3 3', 'M8 11h5'],
        capture: ['M8 3v10', 'M3 8h10'],
        inbox: ['M2.5 9.5L4.2 3.5h7.6l1.7 6v3a1 1 0 0 1-1 1h-9a1 1 0 0 1-1-1v-3Z', 'M2.5 9.5h3.2l1 1.7h2.6l1-1.7h3.2'],
        help: ['M8 14A6 6 0 1 0 8 2a6 6 0 0 0 0 12Z', 'M6.3 6.2a1.8 1.8 0 0 1 3.4.6c0 1.2-1.7 1.5-1.7 2.4', 'M8 11.6h.01'],
        close: ['M4 4l8 8', 'M12 4l-8 8'],
        check: ['M3.2 8.5l3 3 6.6-7'],
        refresh: ['M13.5 8a5.5 5.5 0 1 1-1.3-3.6', 'M13.5 2.5v2.8h-2.8'],
    };

    for (const d of paths[kind] || paths.page) {
        const p = document.createElementNS(SVG_NS, 'path');
        p.setAttribute('d', d);
        svg.appendChild(p);
    }

    return svg;
}

/**
 * Append text to a parent element with safe <mark> highlighting for query matches.
 */
function appendHighlighted(parent, text, query) {
    const str = String(text || '');
    const needle = typeof query === 'string' ? query.trim() : '';
    if (!needle) {
        parent.appendChild(document.createTextNode(str));
        return;
    }

    const lowerText = str.toLowerCase();
    const lowerNeedle = needle.toLowerCase();
    let offset = 0;

    while (offset < str.length) {
        const idx = lowerText.indexOf(lowerNeedle, offset);
        if (idx === -1) {
            parent.appendChild(document.createTextNode(str.slice(offset)));
            break;
        }
        if (idx > offset) {
            parent.appendChild(document.createTextNode(str.slice(offset, idx)));
        }
        parent.appendChild(el('mark', { className: 'wm-cmd-mark', text: str.slice(idx, idx + needle.length) }));
        offset = idx + needle.length;
    }
}

function formatDisplayDate(isoOrYmd) {
    if (!isoOrYmd || typeof isoOrYmd !== 'string') {
        return '';
    }
    const parsed = new Date(isoOrYmd);
    if (Number.isNaN(parsed.getTime())) {
        return isoOrYmd.slice(0, 10);
    }
    try {
        return parsed.toLocaleDateString(undefined, {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
        });
    } catch {
        return isoOrYmd.slice(0, 10);
    }
}

function formatRelativeTime(iso) {
    if (!iso || typeof iso !== 'string') {
        return '';
    }
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }
    const diffSec = Math.round((Date.now() - parsed.getTime()) / 1000);
    if (diffSec < 60) {
        return 'Just now';
    }
    if (diffSec < 3600) {
        return `${Math.floor(diffSec / 60)}m ago`;
    }
    if (diffSec < 86400) {
        return `${Math.floor(diffSec / 3600)}h ago`;
    }
    if (diffSec < 7 * 86400) {
        return `${Math.floor(diffSec / 86400)}d ago`;
    }
    return formatDisplayDate(iso);
}

function makeClientRequestId() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return `cap_${crypto.randomUUID().replace(/-/g, '')}`;
    }
    return `cap_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 10)}`;
}

function getFocusableElements(container) {
    if (!container) {
        return [];
    }
    return Array.from(
        container.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ),
    ).filter((node) => node.offsetParent !== null || node === document.activeElement);
}

function extractErrorMessage(err, fallback) {
    if (err && typeof err === 'object') {
        if (typeof err.message === 'string' && err.message.trim()) {
            return err.message.trim();
        }
        if (err.data && typeof err.data.message === 'string' && err.data.message.trim()) {
            return err.data.message.trim();
        }
    }
    return fallback;
}

/* -------------------------------------------------------------------------- */
/* Workspace Mount                                                            */
/* -------------------------------------------------------------------------- */

/**
 * Mount workspace commands (#83): search palette, quick capture, inbox view, help, and shortcuts.
 *
 * @param {object} app Shared workspace application controller provided by boot.mjs.
 */
export function mount(app) {
    if (!app || typeof document === 'undefined') {
        return;
    }

    const root = app.root || document.querySelector('#wp-mem-root');
    const config = app.config || {};
    const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad|iPod/i.test(navigator.platform || navigator.userAgent || '');

    let activePanel = null; // { kind, backdrop, dialog, opener, cleanup }
    let toastTimer = null;
    let toastNode = null;

    // Preserved Quick Capture draft across rejections or accidental closes until successfully saved.
    let captureDraft = {
        kind: 'note',
        title: '',
        text: '',
        databaseId: 0,
        dueDate: '',
        clientRequestId: makeClientRequestId(),
    };

    // Cached inbox state for view + badge synchronization.
    const inboxState = {
        items: [],
        visiblePageIds: [],
        unread: 0,
        filter: 'all', // 'all' | 'unread'
        loading: false,
        error: null,
        loaded: false,
    };

    function getPanelsHost() {
        return (root && root.querySelector('#wm-panels')) || document.querySelector('#wm-panels') || root || document.body;
    }

    function updateUnreadBadge(count) {
        const safeCount = Number.isFinite(count) && count > 0 ? Math.floor(count) : 0;
        inboxState.unread = safeCount;

        const badge = (root && root.querySelector('#wm-unread')) || document.querySelector('#wm-unread');
        if (badge) {
            badge.textContent = safeCount > 0 ? String(safeCount) : '';
            badge.hidden = safeCount === 0;
            badge.setAttribute('aria-label', safeCount === 1 ? '1 unread notification' : `${safeCount} unread notifications`);
        }

        if (typeof app.emit === 'function') {
            app.emit('unread', safeCount);
        }
    }

    function applyInboxResponse(data) {
        const items = Array.isArray(data?.items) ? data.items : [];
        const visiblePageIds = Array.isArray(data?.visiblePageIds)
            ? data.visiblePageIds
            : Array.from(new Set(items.map((it) => it.pageId).filter((id) => id > 0)));
        inboxState.items = items;
        inboxState.visiblePageIds = visiblePageIds;
        inboxState.loaded = true;
        inboxState.error = null;

        const computed = inboxCount({ items, visible: visiblePageIds });
        updateUnreadBadge(computed);
    }

    async function fetchInbox(silent = false) {
        inboxState.loading = true;
        try {
            const data = await app.api('/inbox');
            applyInboxResponse(data);
            return data;
        } catch (err) {
            const msg = extractErrorMessage(err, 'Could not load inbox updates.');
            inboxState.error = msg;
            if (!silent && typeof app.notice === 'function') {
                app.notice(msg, 'error');
            }
            return null;
        } finally {
            inboxState.loading = false;
        }
    }

    /* ---------------------------------------------------------------------- */
    /* Modal Panel Host & Focus Restoration                                   */
    /* ---------------------------------------------------------------------- */

    function closePanel(restoreFocus = true) {
        if (!activePanel) {
            return;
        }
        const closing = activePanel;
        activePanel = null;

        if (typeof closing.cleanup === 'function') {
            closing.cleanup();
        }
        if (closing.backdrop && closing.backdrop.parentNode) {
            closing.backdrop.parentNode.removeChild(closing.backdrop);
        }

        if (restoreFocus && closing.opener && closing.opener.isConnected && typeof closing.opener.focus === 'function') {
            try {
                closing.opener.focus({ preventScroll: true });
            } catch {
                closing.opener.focus();
            }
        }
    }

    function openPanel({ kind, titleId, ariaLabel, opener, dialogClass, build }) {
        const previousOpener =
            (activePanel && activePanel.opener) ||
            (opener && opener.nodeType === 1 ? opener : null) ||
            (document.activeElement && document.activeElement !== document.body ? document.activeElement : null);

        if (activePanel) {
            closePanel(false);
        }

        const host = getPanelsHost();
        const dialog = el('div', {
            className: `wm-cmd-dialog ${dialogClass || ''}`.trim(),
            role: 'dialog',
            'aria-modal': 'true',
            'aria-labelledby': titleId || undefined,
            'aria-label': titleId ? undefined : ariaLabel,
            tabindex: '-1',
        });

        const backdrop = el(
            'div',
            {
                className: 'wm-cmd-backdrop',
                dataset: { wmPanel: kind },
                onClick: (event) => {
                    if (event.target === backdrop) {
                        closePanel(true);
                    }
                },
            },
            [dialog],
        );

        const onPanelKeyDown = (event) => {
            if (event.isComposing || event.keyCode === 229) {
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                closePanel(true);
                return;
            }
            if (event.key === 'Tab') {
                const focusables = getFocusableElements(dialog);
                if (focusables.length === 0) {
                    event.preventDefault();
                    dialog.focus();
                    return;
                }
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (event.shiftKey) {
                    if (document.activeElement === first || !dialog.contains(document.activeElement)) {
                        event.preventDefault();
                        last.focus();
                    }
                } else if (document.activeElement === last || !dialog.contains(document.activeElement)) {
                    event.preventDefault();
                    first.focus();
                }
            }
        };

        dialog.addEventListener('keydown', onPanelKeyDown);

        let extraCleanup = null;
        activePanel = {
            kind,
            backdrop,
            dialog,
            opener: previousOpener,
            cleanup: () => {
                dialog.removeEventListener('keydown', onPanelKeyDown);
                if (typeof extraCleanup === 'function') {
                    extraCleanup();
                }
            },
        };

        extraCleanup = build(dialog, () => closePanel(true)) || null;
        host.appendChild(backdrop);
    }

    function showCaptureToast(saved) {
        if (toastTimer) {
            clearTimeout(toastTimer);
            toastTimer = null;
        }
        if (toastNode && toastNode.parentNode) {
            toastNode.parentNode.removeChild(toastNode);
            toastNode = null;
        }

        const host = getPanelsHost();
        const label =
            saved.kind === 'task' && saved.database
                ? `Task saved to ${saved.database}: “${saved.title}”`
                : saved.kind === 'task'
                  ? `Task saved: “${saved.title}”`
                  : `Note saved: “${saved.title}”`;

        const dismiss = () => {
            if (toastTimer) {
                clearTimeout(toastTimer);
                toastTimer = null;
            }
            if (toastNode && toastNode.parentNode) {
                toastNode.parentNode.removeChild(toastNode);
            }
            toastNode = null;
        };

        const actions = [
            el('button', {
                type: 'button',
                className: 'wm-cmd-toast-link',
                text: saved.kind === 'task' ? 'Open task' : 'Open note',
                onClick: () => {
                    dismiss();
                    app.go('read', saved.id);
                },
            }),
        ];

        if (saved.databaseId > 0) {
            actions.push(
                el('button', {
                    type: 'button',
                    className: 'wm-cmd-toast-link',
                    text: 'Open database',
                    onClick: () => {
                        dismiss();
                        app.go('database', saved.databaseId);
                    },
                }),
            );
        }

        actions.push(
            el(
                'button',
                {
                    type: 'button',
                    className: 'wm-cmd-toast-close',
                    'aria-label': 'Dismiss confirmation',
                    onClick: dismiss,
                },
                [iconSvg('close')],
            ),
        );

        toastNode = el(
            'div',
            {
                className: 'wm-cmd-toast',
                role: 'status',
                'aria-live': 'polite',
            },
            [
                el('span', { className: 'wm-cmd-toast-text', text: label }),
                el('div', { className: 'wm-cmd-toast-actions' }, actions),
            ],
        );

        host.appendChild(toastNode);
        toastTimer = setTimeout(dismiss, 8000);
    }

    /* ---------------------------------------------------------------------- */
    /* 1. Search & Command Palette (#35, #36, #37, #83)                       */
    /* ---------------------------------------------------------------------- */

    function getBuiltInCommands() {
        const modules = Array.isArray(config.modules) ? config.modules : [];
        const cmds = [
            {
                id: 'cmd:home',
                type: 'command',
                title: 'Go to Home',
                context: 'Workspace overview',
                keywords: ['home', 'landing', 'start', 'dashboard'],
                run: () => app.go('home', 0),
            },
            {
                id: 'cmd:inbox',
                type: 'command',
                title: 'Open Inbox',
                context: inboxState.unread > 0 ? `${inboxState.unread} unread` : 'Notifications and updates',
                keywords: ['inbox', 'notifications', 'unread', 'updates', 'mentions'],
                run: () => app.go('inbox', 0),
            },
            {
                id: 'cmd:capture',
                type: 'command',
                title: 'Quick capture note or task',
                context: 'Save without leaving your page',
                keywords: ['capture', 'quick', 'note', 'task', 'todo', 'add'],
                keepFocusFlow: true,
                run: (opener) => openCapturePanel(opener),
            },
        ];

        if (config.canCreate) {
            cmds.push({
                id: 'cmd:new',
                type: 'command',
                title: 'New page',
                context: 'Create a blank page in the editor',
                keywords: ['new', 'create', 'page', 'document', 'blank'],
                run: () => app.go('new', 0),
            });
        }

        if (modules.length === 0 || modules.includes('databases')) {
            cmds.push({
                id: 'cmd:databases',
                type: 'command',
                title: 'Open Databases',
                context: 'Browse tables, boards, and calendars',
                keywords: ['database', 'databases', 'table', 'board', 'tasks', 'collections'],
                run: () => app.go('databases', 0),
            });
        }

        cmds.push({
            id: 'cmd:help',
            type: 'command',
            title: 'Workspace help & shortcuts',
            context: 'Guides for editing, sharing, and imports',
            keywords: ['help', 'docs', 'documentation', 'shortcuts', 'guide', 'keyboard'],
            keepFocusFlow: true,
            run: (opener) => openHelpPanel(opener),
        });

        return cmds;
    }

    function openSearchPanel(opener) {
        const state = {
            q: '',
            type: 'all',
            author: 0,
            from: '',
            to: '',
            results: [],
            authors: [],
            total: 0,
            loading: false,
            error: null,
            activeIndex: 0,
            flatItems: [],
            seq: 0,
            debounceTimer: null,
        };

        openPanel({
            kind: 'search',
            ariaLabel: 'Search workspace',
            opener,
            dialogClass: 'wm-cmd-palette',
            build: (dialog, close) => {
                const listId = 'wm-cmd-search-listbox';

                const input = el('input', {
                    type: 'search',
                    className: 'wm-cmd-search-input',
                    placeholder: 'Search pages, comments, records, or jump to a command…',
                    'aria-label': 'Search workspace',
                    'aria-controls': listId,
                    'aria-autocomplete': 'list',
                    autocomplete: 'off',
                    spellcheck: 'false',
                });

                const clearInputBtn = el(
                    'button',
                    {
                        type: 'button',
                        className: 'wm-cmd-clear-input',
                        'aria-label': 'Clear search text',
                        hidden: true,
                        onClick: () => {
                            input.value = '';
                            state.q = '';
                            clearInputBtn.hidden = true;
                            scheduleSearch(true);
                            input.focus();
                        },
                    },
                    [iconSvg('close')],
                );

                const searchHeader = el('div', { className: 'wm-cmd-search-header' }, [
                    iconSvg('search'),
                    input,
                    clearInputBtn,
                    el('kbd', { className: 'wm-cmd-kbd', text: 'Esc' }),
                ]);

                // Type filter pills (#36)
                const typeOptions = [
                    { value: 'all', label: 'All' },
                    { value: 'page', label: 'Pages' },
                    { value: 'comment', label: 'Comments' },
                    { value: 'record', label: 'Records' },
                ];

                const typeButtons = new Map();
                const typeGroup = el(
                    'div',
                    { className: 'wm-cmd-segmented', role: 'group', 'aria-label': 'Filter by content type' },
                    typeOptions.map((opt) => {
                        const btn = el('button', {
                            type: 'button',
                            className: `wm-cmd-seg-btn${opt.value === 'all' ? ' is-active' : ''}`,
                            'aria-pressed': opt.value === 'all' ? 'true' : 'false',
                            text: opt.label,
                            onClick: () => {
                                state.type = opt.value;
                                updateFilterControls();
                                scheduleSearch(true);
                            },
                        });
                        typeButtons.set(opt.value, btn);
                        return btn;
                    }),
                );

                // Author select (#36)
                const authorSelect = el(
                    'select',
                    {
                        className: 'wm-cmd-filter-select',
                        'aria-label': 'Filter by person',
                        onChange: () => {
                            state.author = Number.parseInt(authorSelect.value, 10) || 0;
                            updateFilterControls();
                            scheduleSearch(true);
                        },
                    },
                    [el('option', { value: '0', text: 'All people' })],
                );

                // Date range inputs (#36)
                const fromInput = el('input', {
                    type: 'date',
                    className: 'wm-cmd-filter-date',
                    'aria-label': 'Updated from date',
                    onChange: () => {
                        state.from = fromInput.value || '';
                        updateFilterControls();
                        scheduleSearch(true);
                    },
                });

                const toInput = el('input', {
                    type: 'date',
                    className: 'wm-cmd-filter-date',
                    'aria-label': 'Updated to date',
                    onChange: () => {
                        state.to = toInput.value || '';
                        updateFilterControls();
                        scheduleSearch(true);
                    },
                });

                const dateRange = el('div', { className: 'wm-cmd-date-group' }, [
                    el('label', { className: 'wm-cmd-date-label' }, [
                        el('span', { text: 'From' }),
                        fromInput,
                    ]),
                    el('label', { className: 'wm-cmd-date-label' }, [
                        el('span', { text: 'To' }),
                        toInput,
                    ]),
                ]);

                const filterBar = el('div', { className: 'wm-cmd-filters' }, [
                    typeGroup,
                    authorSelect,
                    dateRange,
                ]);

                const activeChipsBar = el('div', {
                    className: 'wm-cmd-active-filters',
                    hidden: true,
                });

                const resultsHost = el('div', {
                    id: listId,
                    className: 'wm-cmd-results',
                    role: 'listbox',
                    'aria-label': 'Search results',
                });

                const footerCount = el('span', { className: 'wm-cmd-footer-count', text: '' });
                const footer = el('div', { className: 'wm-cmd-footer' }, [
                    el('div', { className: 'wm-cmd-footer-hints' }, [
                        el('span', {}, [el('kbd', { className: 'wm-cmd-kbd', text: '↑↓' }), ' Navigate']),
                        el('span', {}, [el('kbd', { className: 'wm-cmd-kbd', text: '↵' }), ' Open']),
                        el('span', {}, [el('kbd', { className: 'wm-cmd-kbd', text: 'Esc' }), ' Close']),
                    ]),
                    footerCount,
                ]);

                dialog.appendChild(searchHeader);
                dialog.appendChild(filterBar);
                dialog.appendChild(activeChipsBar);
                dialog.appendChild(resultsHost);
                dialog.appendChild(footer);

                function hasActiveFilters() {
                    return state.type !== 'all' || state.author > 0 || state.from !== '' || state.to !== '';
                }

                function clearAllFilters() {
                    state.type = 'all';
                    state.author = 0;
                    state.from = '';
                    state.to = '';
                    authorSelect.value = '0';
                    fromInput.value = '';
                    toInput.value = '';
                    updateFilterControls();
                    scheduleSearch(true);
                }

                function syncAuthorsSelect() {
                    const current = String(state.author);
                    authorSelect.textContent = '';
                    authorSelect.appendChild(el('option', { value: '0', text: 'All people' }));
                    for (const person of state.authors) {
                        authorSelect.appendChild(
                            el('option', {
                                value: String(person.id),
                                text: person.name,
                            }),
                        );
                    }
                    authorSelect.value = current;
                }

                function updateFilterControls() {
                    for (const [val, btn] of typeButtons.entries()) {
                        const active = state.type === val;
                        btn.classList.toggle('is-active', active);
                        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                    }

                    activeChipsBar.textContent = '';
                    const chips = [];

                    if (state.type !== 'all') {
                        const label = typeOptions.find((t) => t.value === state.type)?.label || state.type;
                        chips.push({
                            text: `Type: ${label}`,
                            onRemove: () => {
                                state.type = 'all';
                                updateFilterControls();
                                scheduleSearch(true);
                            },
                        });
                    }

                    if (state.author > 0) {
                        const person = state.authors.find((a) => a.id === state.author);
                        chips.push({
                            text: `Person: ${person ? person.name : `#${state.author}`}`,
                            onRemove: () => {
                                state.author = 0;
                                authorSelect.value = '0';
                                updateFilterControls();
                                scheduleSearch(true);
                            },
                        });
                    }

                    if (state.from) {
                        chips.push({
                            text: `From: ${state.from}`,
                            onRemove: () => {
                                state.from = '';
                                fromInput.value = '';
                                updateFilterControls();
                                scheduleSearch(true);
                            },
                        });
                    }

                    if (state.to) {
                        chips.push({
                            text: `To: ${state.to}`,
                            onRemove: () => {
                                state.to = '';
                                toInput.value = '';
                                updateFilterControls();
                                scheduleSearch(true);
                            },
                        });
                    }

                    if (chips.length === 0) {
                        activeChipsBar.hidden = true;
                        return;
                    }

                    activeChipsBar.hidden = false;
                    for (const chip of chips) {
                        activeChipsBar.appendChild(
                            el('span', { className: 'wm-cmd-chip' }, [
                                el('span', { text: chip.text }),
                                el(
                                    'button',
                                    {
                                        type: 'button',
                                        className: 'wm-cmd-chip-remove',
                                        'aria-label': `Remove filter ${chip.text}`,
                                        onClick: chip.onRemove,
                                    },
                                    [iconSvg('close')],
                                ),
                            ]),
                        );
                    }

                    activeChipsBar.appendChild(
                        el('button', {
                            type: 'button',
                            className: 'wm-cmd-clear-filters',
                            text: 'Clear filters',
                            onClick: clearAllFilters,
                        }),
                    );
                }

                function activateItem(item) {
                    if (!item) {
                        return;
                    }
                    if (item.type === 'command') {
                        const savedOpener = activePanel ? activePanel.opener : opener;
                        if (item.keepFocusFlow) {
                            item.run(savedOpener);
                        } else {
                            closePanel(false);
                            item.run(savedOpener);
                        }
                        return;
                    }

                    closePanel(false);
                    if (item.route && item.route.view) {
                        app.go(item.route.view, item.route.id || 0);
                    } else if (item.pageId) {
                        app.go('read', item.pageId);
                    }
                }

                function updateActiveHighlight() {
                    const rows = resultsHost.querySelectorAll('.wm-cmd-item');
                    rows.forEach((row, idx) => {
                        const selected = idx === state.activeIndex;
                        row.classList.toggle('is-active', selected);
                        row.setAttribute('aria-selected', selected ? 'true' : 'false');
                        if (selected) {
                            input.setAttribute('aria-activedescendant', row.id);
                            if (typeof row.scrollIntoView === 'function') {
                                row.scrollIntoView({ block: 'nearest' });
                            }
                        }
                    });
                    if (rows.length === 0) {
                        input.removeAttribute('aria-activedescendant');
                    }
                }

                function renderResults() {
                    resultsHost.textContent = '';
                    state.flatItems = [];

                    const filtersOn = hasActiveFilters();
                    const matchingCommands = filtersOn ? [] : filterCommands(getBuiltInCommands(), state.q);

                    if (state.error) {
                        resultsHost.appendChild(
                            el('div', { className: 'wm-cmd-empty wm-cmd-error-state', role: 'alert' }, [
                                el('p', { text: state.error }),
                                el('button', {
                                    type: 'button',
                                    className: 'wm-cmd-btn',
                                    text: 'Retry search',
                                    onClick: () => runSearch(),
                                }),
                            ]),
                        );
                        footerCount.textContent = '';
                        return;
                    }

                    const appendOption = (item) => {
                        const index = state.flatItems.length;
                        state.flatItems.push(item);

                        const optionId = `wm-cmd-opt-${index}`;
                        const titleEl = el('span', { className: 'wm-cmd-item-title' });
                        appendHighlighted(titleEl, item.title, state.q);

                        const metaParts = [];
                        if (item.type !== 'command') {
                            const typeLabel =
                                item.type === 'comment'
                                    ? 'Comment'
                                    : item.type === 'record'
                                      ? 'Record'
                                      : 'Page';
                            metaParts.push(
                                el('span', {
                                    className: `wm-cmd-badge wm-cmd-badge-${item.type}`,
                                    text: typeLabel,
                                }),
                            );
                        }
                        if (item.type === 'record' && item.fields && item.fields.status) {
                            metaParts.push(
                                el('span', {
                                    className: 'wm-cmd-badge wm-cmd-badge-status',
                                    text: item.fields.status,
                                }),
                            );
                        }
                        if (item.context) {
                            metaParts.push(el('span', { className: 'wm-cmd-meta-sep', text: item.context }));
                        }
                        if (item.author) {
                            metaParts.push(el('span', { className: 'wm-cmd-meta-sep', text: item.author }));
                        }
                        if (item.date) {
                            metaParts.push(
                                el('span', { className: 'wm-cmd-meta-sep', text: formatDisplayDate(item.date) }),
                            );
                        }

                        const textStack = [
                            el('div', { className: 'wm-cmd-item-top' }, [titleEl]),
                        ];

                        if (item.snippet) {
                            const snippetEl = el('div', { className: 'wm-cmd-item-snippet' });
                            appendHighlighted(snippetEl, item.snippet, state.q);
                            textStack.push(snippetEl);
                        }

                        if (metaParts.length > 0) {
                            textStack.push(el('div', { className: 'wm-cmd-item-meta' }, metaParts));
                        }

                        const rowChildren = [
                            iconSvg(item.type || 'page'),
                            el('div', { className: 'wm-cmd-item-body' }, textStack),
                        ];

                        if (item.type === 'record' && item.databaseId > 0) {
                            rowChildren.push(
                                el('button', {
                                    type: 'button',
                                    className: 'wm-cmd-item-secondary',
                                    text: 'Database',
                                    'aria-label': `Open database ${item.databaseName || ''}`,
                                    onClick: (ev) => {
                                        ev.stopPropagation();
                                        closePanel(false);
                                        app.go('database', item.databaseId);
                                    },
                                }),
                            );
                        }

                        const row = el(
                            'div',
                            {
                                id: optionId,
                                className: 'wm-cmd-item',
                                role: 'option',
                                'aria-selected': 'false',
                                onMouseEnter: () => {
                                    state.activeIndex = index;
                                    updateActiveHighlight();
                                },
                                onClick: () => activateItem(item),
                            },
                            rowChildren,
                        );

                        resultsHost.appendChild(row);
                    };

                    if (state.results.length > 0) {
                        const heading =
                            state.q || filtersOn
                                ? `Results (${state.total})`
                                : 'Recent pages';
                        resultsHost.appendChild(el('div', { className: 'wm-cmd-section-label', text: heading }));
                        for (const item of state.results) {
                            appendOption(item);
                        }
                    }

                    if (matchingCommands.length > 0) {
                        resultsHost.appendChild(
                            el('div', { className: 'wm-cmd-section-label', text: 'Quick actions' }),
                        );
                        for (const cmd of matchingCommands) {
                            appendOption(cmd);
                        }
                    }

                    if (state.loading && state.flatItems.length === 0) {
                        resultsHost.appendChild(
                            el('div', { className: 'wm-cmd-empty', text: 'Searching workspace…' }),
                        );
                    } else if (!state.loading && state.flatItems.length === 0) {
                        const emptyChildren = [
                            el('p', {
                                text: state.q || filtersOn
                                    ? 'No matching pages, comments, or records.'
                                    : 'No accessible pages yet.',
                            }),
                        ];
                        if (filtersOn) {
                            emptyChildren.push(
                                el('button', {
                                    type: 'button',
                                    className: 'wm-cmd-btn',
                                    text: 'Clear filters',
                                    onClick: clearAllFilters,
                                }),
                            );
                        }
                        resultsHost.appendChild(el('div', { className: 'wm-cmd-empty' }, emptyChildren));
                    }

                    if (state.activeIndex >= state.flatItems.length) {
                        state.activeIndex = 0;
                    }
                    updateActiveHighlight();

                    if (state.loading) {
                        footerCount.textContent = 'Searching…';
                    } else if (state.q || filtersOn) {
                        footerCount.textContent = state.total === 1 ? '1 match' : `${state.total} matches`;
                    } else {
                        footerCount.textContent = `${state.total} accessible`;
                    }
                }

                async function runSearch() {
                    const reqSeq = ++state.seq;
                    state.loading = true;
                    state.error = null;
                    renderResults();

                    const normalized = normalizeSearchFilters({
                        q: state.q,
                        type: state.type,
                        author: state.author,
                        from: state.from,
                        to: state.to,
                    });

                    const params = new URLSearchParams();
                    if (normalized.q) params.set('q', normalized.q);
                    if (normalized.type !== 'all') params.set('type', normalized.type);
                    if (normalized.author > 0) params.set('author', String(normalized.author));
                    if (normalized.from) params.set('from', normalized.from);
                    if (normalized.to) params.set('to', normalized.to);

                    const path = params.toString() ? `/search?${params.toString()}` : '/search';

                    try {
                        const data = await app.api(path);
                        if (reqSeq !== state.seq) {
                            return;
                        }
                        state.results = Array.isArray(data?.results) ? data.results : [];
                        state.total = typeof data?.total === 'number' ? data.total : state.results.length;
                        if (Array.isArray(data?.authors)) {
                            state.authors = data.authors;
                            syncAuthorsSelect();
                            updateFilterControls();
                        }
                        state.activeIndex = 0;
                    } catch (err) {
                        if (reqSeq !== state.seq) {
                            return;
                        }
                        state.error = extractErrorMessage(err, 'Search could not be completed.');
                    } finally {
                        if (reqSeq === state.seq) {
                            state.loading = false;
                            renderResults();
                        }
                    }
                }

                function scheduleSearch(immediate = false) {
                    if (state.debounceTimer) {
                        clearTimeout(state.debounceTimer);
                        state.debounceTimer = null;
                    }
                    if (immediate) {
                        runSearch();
                    } else {
                        state.debounceTimer = setTimeout(runSearch, 140);
                    }
                }

                input.addEventListener('input', () => {
                    state.q = input.value;
                    clearInputBtn.hidden = state.q.length === 0;
                    scheduleSearch(false);
                });

                input.addEventListener('keydown', (event) => {
                    if (event.isComposing || event.keyCode === 229) {
                        return;
                    }
                    if (event.key === 'ArrowDown') {
                        event.preventDefault();
                        if (state.flatItems.length > 0) {
                            state.activeIndex = (state.activeIndex + 1) % state.flatItems.length;
                            updateActiveHighlight();
                        }
                    } else if (event.key === 'ArrowUp') {
                        event.preventDefault();
                        if (state.flatItems.length > 0) {
                            state.activeIndex =
                                (state.activeIndex - 1 + state.flatItems.length) % state.flatItems.length;
                            updateActiveHighlight();
                        }
                    } else if (event.key === 'Enter') {
                        if (state.flatItems.length > 0) {
                            event.preventDefault();
                            activateItem(state.flatItems[state.activeIndex]);
                        }
                    }
                });

                // Initial load & focus
                renderResults();
                runSearch();
                requestAnimationFrame(() => input.focus());

                return () => {
                    if (state.debounceTimer) {
                        clearTimeout(state.debounceTimer);
                        state.debounceTimer = null;
                    }
                    state.seq += 1;
                };
            },
        });
    }

    /* ---------------------------------------------------------------------- */
    /* 2. Quick Capture Dialog (#33, #83)                                     */
    /* ---------------------------------------------------------------------- */

    function openCapturePanel(opener) {
        let submitting = false;
        let destinations = [];

        openPanel({
            kind: 'capture',
            titleId: 'wm-cmd-capture-title',
            opener,
            dialogClass: 'wm-cmd-capture',
            build: (dialog, close) => {
                const heading = el('h2', {
                    id: 'wm-cmd-capture-title',
                    className: 'wm-cmd-dialog-title',
                    text: 'Quick capture',
                });

                const closeBtn = el(
                    'button',
                    {
                        type: 'button',
                        className: 'wm-cmd-icon-btn',
                        'aria-label': 'Close quick capture',
                        onClick: close,
                    },
                    [iconSvg('close')],
                );

                const header = el('div', { className: 'wm-cmd-dialog-header' }, [
                    el('div', { className: 'wm-cmd-dialog-heading' }, [
                        heading,
                        el('p', {
                            className: 'wm-cmd-dialog-sub',
                            text: 'Save a note or task without leaving your current page.',
                        }),
                    ]),
                    closeBtn,
                ]);

                const errorBanner = el('div', {
                    className: 'wm-cmd-alert',
                    role: 'alert',
                    hidden: true,
                });

                const noteModeBtn = el('button', {
                    type: 'button',
                    className: `wm-cmd-seg-btn${captureDraft.kind === 'note' ? ' is-active' : ''}`,
                    'aria-pressed': captureDraft.kind === 'note' ? 'true' : 'false',
                    text: 'Note',
                });

                const taskModeBtn = el('button', {
                    type: 'button',
                    className: `wm-cmd-seg-btn${captureDraft.kind === 'task' ? ' is-active' : ''}`,
                    'aria-pressed': captureDraft.kind === 'task' ? 'true' : 'false',
                    text: 'Task',
                });

                const modeGroup = el(
                    'div',
                    { className: 'wm-cmd-segmented wm-cmd-capture-mode', role: 'group', 'aria-label': 'Capture type' },
                    [noteModeBtn, taskModeBtn],
                );

                const titleInput = el('input', {
                    id: 'wm-capture-title',
                    type: 'text',
                    className: 'wm-cmd-input',
                    placeholder: captureDraft.kind === 'task' ? 'Task summary…' : 'Note title (optional)…',
                    value: captureDraft.title,
                    autocomplete: 'off',
                });

                const textArea = el('textarea', {
                    id: 'wm-capture-body',
                    className: 'wm-cmd-textarea',
                    rows: '4',
                    placeholder:
                        captureDraft.kind === 'task'
                            ? 'Details, links, or acceptance notes…'
                            : 'Capture a thought, meeting note, or snippet…',
                });
                textArea.value = captureDraft.text;

                const dbSelect = el(
                    'select',
                    {
                        id: 'wm-capture-db',
                        className: 'wm-cmd-select',
                    },
                    [el('option', { value: '0', text: 'Personal task (no database)' })],
                );

                const dueDateInput = el('input', {
                    id: 'wm-capture-due',
                    type: 'date',
                    className: 'wm-cmd-input',
                    value: captureDraft.dueDate,
                });

                const taskOptionsRow = el(
                    'div',
                    { className: 'wm-cmd-task-options', hidden: captureDraft.kind !== 'task' },
                    [
                        el('div', { className: 'wm-cmd-field' }, [
                            el('label', { className: 'wm-cmd-label', for: 'wm-capture-db', text: 'Project / Database' }),
                            dbSelect,
                        ]),
                        el('div', { className: 'wm-cmd-field' }, [
                            el('label', { className: 'wm-cmd-label', for: 'wm-capture-due', text: 'Due date' }),
                            dueDateInput,
                        ]),
                        el('div', { className: 'wm-cmd-status-hint' }, [
                            el('span', { className: 'wm-cmd-badge wm-cmd-badge-status', text: 'Status: To do' }),
                        ]),
                    ],
                );

                const submitBtn = el('button', {
                    type: 'submit',
                    className: 'wm-cmd-btn wm-cmd-btn-primary',
                    text: captureDraft.kind === 'task' ? 'Save task' : 'Save note',
                });

                const cancelBtn = el('button', {
                    type: 'button',
                    className: 'wm-cmd-btn',
                    text: 'Cancel',
                    onClick: close,
                });

                const setMode = (nextKind) => {
                    captureDraft.kind = nextKind;
                    const isTask = nextKind === 'task';
                    noteModeBtn.classList.toggle('is-active', !isTask);
                    noteModeBtn.setAttribute('aria-pressed', !isTask ? 'true' : 'false');
                    taskModeBtn.classList.toggle('is-active', isTask);
                    taskModeBtn.setAttribute('aria-pressed', isTask ? 'true' : 'false');
                    taskOptionsRow.hidden = !isTask;
                    titleInput.placeholder = isTask ? 'Task summary…' : 'Note title (optional)…';
                    textArea.placeholder = isTask
                        ? 'Details, links, or acceptance notes…'
                        : 'Capture a thought, meeting note, or snippet…';
                    submitBtn.textContent = isTask ? 'Save task' : 'Save note';
                };

                noteModeBtn.addEventListener('click', () => setMode('note'));
                taskModeBtn.addEventListener('click', () => setMode('task'));

                titleInput.addEventListener('input', () => {
                    captureDraft.title = titleInput.value;
                    errorBanner.hidden = true;
                });

                textArea.addEventListener('input', () => {
                    captureDraft.text = textArea.value;
                    errorBanner.hidden = true;
                });

                dbSelect.addEventListener('change', () => {
                    captureDraft.databaseId = Number.parseInt(dbSelect.value, 10) || 0;
                    errorBanner.hidden = true;
                });

                dueDateInput.addEventListener('change', () => {
                    captureDraft.dueDate = dueDateInput.value || '';
                });

                const form = el(
                    'form',
                    {
                        className: 'wm-cmd-capture-form',
                        onSubmit: async (event) => {
                            event.preventDefault();
                            if (submitting) {
                                return;
                            }

                            const title = titleInput.value.trim();
                            const text = textArea.value.trim();
                            if (!title && !text) {
                                errorBanner.textContent = 'Enter a title or note before saving.';
                                errorBanner.hidden = false;
                                titleInput.focus();
                                return;
                            }

                            submitting = true;
                            submitBtn.disabled = true;
                            submitBtn.setAttribute('aria-busy', 'true');
                            submitBtn.textContent = 'Saving…';
                            errorBanner.hidden = true;

                            try {
                                const saved = await app.api('/capture', {
                                    method: 'POST',
                                    data: {
                                        kind: captureDraft.kind,
                                        title,
                                        text,
                                        databaseId: captureDraft.kind === 'task' ? captureDraft.databaseId : 0,
                                        dueDate: captureDraft.kind === 'task' ? captureDraft.dueDate : '',
                                        clientRequestId: captureDraft.clientRequestId,
                                    },
                                });

                                // Clear draft only after server confirms persistence.
                                captureDraft = {
                                    kind: 'note',
                                    title: '',
                                    text: '',
                                    databaseId: 0,
                                    dueDate: '',
                                    clientRequestId: makeClientRequestId(),
                                };

                                if (typeof app.emit === 'function') {
                                    app.emit('pages-changed');
                                }

                                closePanel(true);

                                if (typeof app.notice === 'function') {
                                    app.notice(
                                        saved.kind === 'task'
                                            ? `Saved task “${saved.title}”.`
                                            : `Saved note “${saved.title}”.`,
                                        'info',
                                    );
                                }
                                showCaptureToast(saved);
                            } catch (err) {
                                // Keep the rejected draft intact so the user never loses text.
                                const msg = extractErrorMessage(
                                    err,
                                    'Could not save item. Your draft has been kept.',
                                );
                                errorBanner.textContent = msg;
                                errorBanner.hidden = false;
                                if (typeof app.notice === 'function') {
                                    app.notice(msg, 'error');
                                }
                            } finally {
                                submitting = false;
                                if (submitBtn.isConnected) {
                                    submitBtn.disabled = false;
                                    submitBtn.removeAttribute('aria-busy');
                                    submitBtn.textContent =
                                        captureDraft.kind === 'task' ? 'Save task' : 'Save note';
                                }
                            }
                        },
                    },
                    [
                        modeGroup,
                        errorBanner,
                        el('div', { className: 'wm-cmd-field' }, [
                            el('label', { className: 'wm-cmd-label', for: 'wm-capture-title', text: 'Title' }),
                            titleInput,
                        ]),
                        el('div', { className: 'wm-cmd-field' }, [
                            el('label', { className: 'wm-cmd-label', for: 'wm-capture-body', text: 'Notes' }),
                            textArea,
                        ]),
                        taskOptionsRow,
                        el('div', { className: 'wm-cmd-dialog-actions' }, [
                            el('span', {
                                className: 'wm-cmd-shortcut-hint',
                                text: isMac ? '⌘↵ to save' : 'Ctrl+↵ to save',
                            }),
                            el('div', { className: 'wm-cmd-btn-group' }, [cancelBtn, submitBtn]),
                        ]),
                    ],
                );

                // Cmd/Ctrl+Enter inside capture inputs submits cleanly.
                form.addEventListener('keydown', (event) => {
                    if ((event.metaKey || event.ctrlKey) && event.key === 'Enter' && !event.isComposing) {
                        event.preventDefault();
                        if (typeof form.requestSubmit === 'function') {
                            form.requestSubmit();
                        } else {
                            submitBtn.click();
                        }
                    }
                });

                dialog.appendChild(header);
                dialog.appendChild(form);

                // Load permitted databases asynchronously without blocking dialog open.
                let cancelled = false;
                app.api('/capture/destinations')
                    .then((data) => {
                        if (cancelled || !dbSelect.isConnected) {
                            return;
                        }
                        if (data && data.canCreate === false) {
                            errorBanner.textContent =
                                'You have read-only access in this workspace. Saving will be rejected, though your draft stays here.';
                            errorBanner.hidden = false;
                        }
                        destinations = Array.isArray(data?.databases) ? data.databases : [];
                        dbSelect.textContent = '';
                        dbSelect.appendChild(
                            el('option', { value: '0', text: 'Personal task (no database)' }),
                        );
                        for (const db of destinations) {
                            dbSelect.appendChild(
                                el('option', {
                                    value: String(db.id),
                                    text: db.title,
                                }),
                            );
                        }
                        if (captureDraft.databaseId > 0) {
                            dbSelect.value = String(captureDraft.databaseId);
                        }
                    })
                    .catch(() => {
                        // Destination list is optional; personal note/task capture remains available.
                    });

                requestAnimationFrame(() => titleInput.focus());

                return () => {
                    cancelled = true;
                };
            },
        });
    }

    /* ---------------------------------------------------------------------- */
    /* 3. In-Product Help Dialog (#39, #83)                                   */
    /* ---------------------------------------------------------------------- */

    function openHelpPanel(opener) {
        const topics = buildHelpTopics({
            canCreate: Boolean(config.canCreate),
            modules: config.modules,
            isMac,
        });

        openPanel({
            kind: 'help',
            titleId: 'wm-cmd-help-title',
            opener,
            dialogClass: 'wm-cmd-help',
            build: (dialog, close) => {
                const filterInput = el('input', {
                    type: 'search',
                    className: 'wm-cmd-input wm-cmd-help-search',
                    placeholder: 'Filter help topics (editing, sharing, imports, shortcuts)…',
                    'aria-label': 'Filter help topics',
                    autocomplete: 'off',
                });

                const header = el('div', { className: 'wm-cmd-dialog-header' }, [
                    el('div', { className: 'wm-cmd-dialog-heading' }, [
                        el('h2', {
                            id: 'wm-cmd-help-title',
                            className: 'wm-cmd-dialog-title',
                            text: 'Workspace help',
                        }),
                        el('p', {
                            className: 'wm-cmd-dialog-sub',
                            text: 'Workflows matched to the controls available for your account.',
                        }),
                    ]),
                    el(
                        'button',
                        {
                            type: 'button',
                            className: 'wm-cmd-icon-btn',
                            'aria-label': 'Close help',
                            onClick: close,
                        },
                        [iconSvg('close')],
                    ),
                ]);

                const body = el('div', { className: 'wm-cmd-help-body' });

                function renderTopics(query) {
                    body.textContent = '';
                    const needle = (query || '').trim().toLowerCase();
                    const visible = needle
                        ? topics.filter((topic) => {
                              if (topic.title.toLowerCase().includes(needle)) return true;
                              if (topic.summary.toLowerCase().includes(needle)) return true;
                              if (topic.keywords.some((kw) => kw.includes(needle))) return true;
                              if (Array.isArray(topic.steps) && topic.steps.some((s) => s.toLowerCase().includes(needle))) {
                                  return true;
                              }
                              return false;
                          })
                        : topics;

                    if (visible.length === 0) {
                        body.appendChild(
                            el('div', { className: 'wm-cmd-empty' }, [
                                el('p', { text: `No help guide matches “${query.trim()}”.` }),
                            ]),
                        );
                        return;
                    }

                    for (const topic of visible) {
                        const cardChildren = [
                            el('h3', { className: 'wm-cmd-help-topic-title', text: topic.title }),
                            el('p', { className: 'wm-cmd-help-topic-summary', text: topic.summary }),
                        ];

                        if (Array.isArray(topic.steps) && topic.steps.length > 0) {
                            cardChildren.push(
                                el(
                                    'ol',
                                    { className: 'wm-cmd-help-steps' },
                                    topic.steps.map((step) => el('li', { text: step })),
                                ),
                            );
                        }

                        if (Array.isArray(topic.shortcuts) && topic.shortcuts.length > 0) {
                            cardChildren.push(
                                el(
                                    'ul',
                                    { className: 'wm-cmd-shortcut-list' },
                                    topic.shortcuts.map((row) =>
                                        el('li', { className: 'wm-cmd-shortcut-row' }, [
                                            el('span', { text: row.label }),
                                            el('kbd', { className: 'wm-cmd-kbd', text: row.keys }),
                                        ]),
                                    ),
                                ),
                            );
                        }

                        body.appendChild(el('section', { className: 'wm-cmd-help-card' }, cardChildren));
                    }
                }

                filterInput.addEventListener('input', () => renderTopics(filterInput.value));

                dialog.appendChild(header);
                dialog.appendChild(el('div', { className: 'wm-cmd-help-filter-wrap' }, [filterInput]));
                dialog.appendChild(body);

                renderTopics('');
                requestAnimationFrame(() => filterInput.focus());
            },
        });
    }

    /* ---------------------------------------------------------------------- */
    /* 4. Inbox View (#83)                                                    */
    /* ---------------------------------------------------------------------- */

    async function markInboxRead(payload) {
        try {
            const data = await app.api('/inbox/read', {
                method: 'POST',
                data: payload,
            });
            applyInboxResponse(data);
            return true;
        } catch (err) {
            const msg = extractErrorMessage(err, 'Could not update inbox status.');
            if (typeof app.notice === 'function') {
                app.notice(msg, 'error');
            }
            return false;
        }
    }

    function renderInboxView() {
        const content = (root && root.querySelector('#wm-content')) || document.querySelector('#wm-content');
        if (!content) {
            return;
        }

        const breadcrumbs = (root && root.querySelector('#wm-breadcrumbs')) || document.querySelector('#wm-breadcrumbs');
        if (breadcrumbs) {
            breadcrumbs.textContent = '';
            breadcrumbs.appendChild(el('span', { className: 'wm-inbox-crumb', text: 'Inbox' }));
        }

        content.textContent = '';

        const filteredItems =
            inboxState.filter === 'unread'
                ? inboxState.items.filter((item) => !item.read)
                : inboxState.items;

        const allBtn = el('button', {
            type: 'button',
            className: `wm-cmd-seg-btn${inboxState.filter === 'all' ? ' is-active' : ''}`,
            'aria-pressed': inboxState.filter === 'all' ? 'true' : 'false',
            text: `All (${inboxState.items.length})`,
            onClick: () => {
                inboxState.filter = 'all';
                renderInboxView();
            },
        });

        const unreadBtn = el('button', {
            type: 'button',
            className: `wm-cmd-seg-btn${inboxState.filter === 'unread' ? ' is-active' : ''}`,
            'aria-pressed': inboxState.filter === 'unread' ? 'true' : 'false',
            text: `Unread (${inboxState.unread})`,
            onClick: () => {
                inboxState.filter = 'unread';
                renderInboxView();
            },
        });

        const markAllBtn = el(
            'button',
            {
                type: 'button',
                className: 'wm-cmd-btn',
                disabled: inboxState.unread === 0 || inboxState.loading,
                onClick: async () => {
                    markAllBtn.disabled = true;
                    const ok = await markInboxRead({ all: true, read: true });
                    if (ok && typeof app.notice === 'function') {
                        app.notice('Marked all inbox updates as read.', 'info');
                    }
                    if (app.route && app.route.view === 'inbox') {
                        renderInboxView();
                    }
                },
            },
            [iconSvg('check'), el('span', { text: 'Mark all read' })],
        );

        const refreshBtn = el(
            'button',
            {
                type: 'button',
                className: 'wm-cmd-btn',
                'aria-label': 'Refresh inbox',
                disabled: inboxState.loading,
                onClick: async () => {
                    await fetchInbox(false);
                    if (app.route && app.route.view === 'inbox') {
                        renderInboxView();
                    }
                },
            },
            [iconSvg('refresh'), el('span', { text: 'Refresh' })],
        );

        const header = el('header', { className: 'wm-inbox-header' }, [
            el('div', { className: 'wm-inbox-title-wrap' }, [
                el('h1', { className: 'wm-inbox-title', text: 'Inbox' }),
                el('span', {
                    className: `wm-inbox-pill${inboxState.unread > 0 ? ' has-unread' : ''}`,
                    text: inboxState.unread > 0 ? `${inboxState.unread} unread` : 'All caught up',
                }),
            ]),
            el('div', { className: 'wm-inbox-controls' }, [
                el('div', { className: 'wm-cmd-segmented', role: 'group', 'aria-label': 'Filter notifications' }, [
                    allBtn,
                    unreadBtn,
                ]),
                markAllBtn,
                refreshBtn,
            ]),
        ]);

        const body = el('div', { className: 'wm-inbox-body' });

        if (inboxState.loading && !inboxState.loaded) {
            body.appendChild(el('div', { className: 'wm-inbox-empty', text: 'Loading updates…' }));
        } else if (inboxState.error && !inboxState.loaded) {
            body.appendChild(
                el('div', { className: 'wm-inbox-empty wm-cmd-error-state', role: 'alert' }, [
                    el('p', { text: inboxState.error }),
                    el('button', {
                        type: 'button',
                        className: 'wm-cmd-btn',
                        text: 'Try again',
                        onClick: async () => {
                            await fetchInbox(false);
                            if (app.route && app.route.view === 'inbox') {
                                renderInboxView();
                            }
                        },
                    }),
                ]),
            );
        } else if (filteredItems.length === 0) {
            body.appendChild(
                el('div', { className: 'wm-inbox-empty' }, [
                    iconSvg('inbox'),
                    el('p', {
                        className: 'wm-inbox-empty-title',
                        text: inboxState.filter === 'unread' ? 'No unread updates' : 'Your inbox is quiet',
                    }),
                    el('p', {
                        className: 'wm-inbox-empty-sub',
                        text: 'Mentions, shares, and updates on pages you can read will appear here.',
                    }),
                ]),
            );
        } else {
            const list = el(
                'ul',
                { className: 'wm-inbox-list', 'aria-label': 'Inbox notifications' },
                filteredItems.map((item) => {
                    const openBtn = el(
                        'button',
                        {
                            type: 'button',
                            className: 'wm-inbox-row-main',
                            onClick: async () => {
                                if (!item.read) {
                                    await markInboxRead({ id: item.id, read: true });
                                }
                                app.go('read', item.pageId);
                            },
                        },
                        [
                            el('span', {
                                className: `wm-inbox-dot${item.read ? ' is-read' : ''}`,
                                'aria-hidden': 'true',
                            }),
                            el('span', { className: 'wm-inbox-row-content' }, [
                                el('span', { className: 'wm-inbox-row-head' }, [
                                    el('span', { className: 'wm-inbox-row-title', text: item.title || 'Untitled' }),
                                    item.created
                                        ? el('time', {
                                              className: 'wm-inbox-row-time',
                                              datetime: item.created,
                                              text: formatRelativeTime(item.created),
                                          })
                                        : null,
                                ]),
                                item.message
                                    ? el('span', { className: 'wm-inbox-row-msg', text: item.message })
                                    : null,
                            ]),
                        ],
                    );

                    const toggleReadBtn = el('button', {
                        type: 'button',
                        className: 'wm-inbox-toggle-btn',
                        text: item.read ? 'Mark unread' : 'Mark read',
                        onClick: async (ev) => {
                            ev.stopPropagation();
                            toggleReadBtn.disabled = true;
                            await markInboxRead({ id: item.id, read: !item.read });
                            if (app.route && app.route.view === 'inbox') {
                                renderInboxView();
                            }
                        },
                    });

                    return el(
                        'li',
                        {
                            className: `wm-inbox-item${item.read ? ' is-read' : ' is-unread'}`,
                        },
                        [openBtn, toggleReadBtn],
                    );
                }),
            );
            body.appendChild(list);
        }

        content.appendChild(el('section', { className: 'wm-inbox-view', 'aria-label': 'Inbox' }, [header, body]));
    }

    /* ---------------------------------------------------------------------- */
    /* Wire Actions, View, Events, and Global Keyboard Shortcuts              */
    /* ---------------------------------------------------------------------- */

    if (typeof app.action === 'function') {
        app.action('search', (trigger) => openSearchPanel(trigger));
        app.action('capture', (trigger) => openCapturePanel(trigger));
        app.action('help', (trigger) => openHelpPanel(trigger));
    }

    if (typeof app.register === 'function') {
        app.register('inbox', async () => {
            renderInboxView();
            await fetchInbox(false);
            if (app.route && app.route.view === 'inbox') {
                renderInboxView();
            }
        });
    }

    const onKeyDown = (event) => {
        const action = shortcut({
            key: event.key,
            keyCode: event.keyCode,
            metaKey: event.metaKey,
            ctrlKey: event.ctrlKey,
            altKey: event.altKey,
            shiftKey: event.shiftKey,
            isComposing: event.isComposing,
            editable: isEditableTarget(event.target),
        });

        if (!action) {
            return;
        }

        event.preventDefault();

        if (action === 'search') {
            if (activePanel && activePanel.kind === 'search') {
                const input = activePanel.dialog.querySelector('.wm-cmd-search-input');
                if (input) input.focus();
            } else {
                openSearchPanel(document.activeElement);
            }
        } else if (action === 'capture') {
            openCapturePanel(document.activeElement);
        } else if (action === 'inbox') {
            closePanel(false);
            app.go('inbox', 0);
        } else if (action === 'help') {
            openHelpPanel(document.activeElement);
        }
    };

    document.addEventListener('keydown', onKeyDown);

    if (typeof app.on === 'function') {
        app.on('route', () => {
            if (activePanel) {
                closePanel(false);
            }
        });

        app.on('pages-changed', () => {
            fetchInbox(true).then(() => {
                if (app.route && app.route.view === 'inbox') {
                    renderInboxView();
                }
            });
        });

        app.on('inbox-changed', () => {
            fetchInbox(true).then(() => {
                if (app.route && app.route.view === 'inbox') {
                    renderInboxView();
                }
            });
        });
    }

    // Non-blocking initial unread sync.
    fetchInbox(true);
}
