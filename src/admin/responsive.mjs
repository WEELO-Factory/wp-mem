export const COMPACT_BREAKPOINT = 900;

const STORAGE_PREFIX = 'wp-mem:sidebar-collapsed:';

const FOCUSABLE_SELECTOR = [
    'a[href]',
    'area[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    'summary',
    'iframe',
    '[contenteditable]:not([contenteditable="false"])',
    '[tabindex]:not([tabindex="-1"])',
].join(', ');

const ROW_NAV_SELECTOR = [
    '.wm-row:not([disabled])',
    '[role="treeitem"]:not([aria-disabled="true"])',
    '#wm-admin button:not([disabled])',
    '#wm-admin a[href]',
].join(', ');

const PANEL_TRIGGER_ACTIONS = new Set(['search', 'capture', 'help']);
const NAV_ACTIONS = new Set(['home', 'inbox', 'new', 'databases']);

/**
 * Pure check for whether a viewport width falls inside the compact breakpoint.
 */
export function isCompactWidth(width, breakpoint = COMPACT_BREAKPOINT) {
    const numericWidth = Number(width);
    const numericBreakpoint = Number(breakpoint);
    if (!Number.isFinite(numericWidth) || numericWidth <= 0) {
        return false;
    }
    const threshold = Number.isFinite(numericBreakpoint) && numericBreakpoint > 0
        ? numericBreakpoint
        : COMPACT_BREAKPOINT;
    return numericWidth <= threshold;
}

/**
 * Build a stable localStorage key scoped to the signed-in account and current site.
 */
export function preferenceKey(config = {}) {
    const rawSite = config?.workspaceUrl || config?.adminUrl || config?.restRoot || config?.siteName || 'default';
    let sitePart = String(rawSite).trim().toLowerCase();
    try {
        const parsed = new URL(String(rawSite));
        sitePart = `${parsed.origin}${parsed.pathname}`.replace(/\/+$/, '').toLowerCase();
    } catch {
        sitePart = sitePart.replace(/\/+$/, '');
    }
    if (!sitePart) {
        sitePart = 'default';
    }

    const hasUserId = config?.userId !== undefined && config?.userId !== null && String(config.userId).trim() !== '';
    const userPart = hasUserId
        ? String(config.userId).trim()
        : String(config?.userName || 'anon').trim().toLowerCase() || 'anon';

    return `${STORAGE_PREFIX}${sitePart}:${userPart}`;
}

/**
 * Pure state machine for the desktop collapsible rail and compact modal drawer.
 */
export function drawerState(input = {}) {
    const compact = Boolean(input?.compact);
    const prevCollapsed = Boolean(input?.collapsed);
    const prevOpen = Boolean(input?.open);
    const event = typeof input?.event === 'string' ? input.event.trim().toLowerCase() : '';

    if (event === 'resize') {
        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'toggle') {
        if (compact) {
            const nextOpen = !prevOpen;
            return {
                collapsed: prevCollapsed,
                open: nextOpen,
                trap: nextOpen,
                focus: nextOpen ? 'drawer' : 'toggle',
            };
        }

        return {
            collapsed: !prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'open') {
        if (compact) {
            return {
                collapsed: prevCollapsed,
                open: true,
                trap: true,
                focus: 'drawer',
            };
        }

        return {
            collapsed: false,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'escape' || event === 'close' || event === 'dismiss' || event === 'backdrop' || event === 'swipe') {
        if (compact && prevOpen) {
            return {
                collapsed: prevCollapsed,
                open: false,
                trap: false,
                focus: 'toggle',
            };
        }

        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'navigate') {
        if (compact && prevOpen) {
            return {
                collapsed: prevCollapsed,
                open: false,
                trap: false,
                focus: 'main',
            };
        }

        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    if (event === 'panel') {
        return {
            collapsed: prevCollapsed,
            open: false,
            trap: false,
            focus: null,
        };
    }

    const open = compact ? prevOpen : false;
    return {
        collapsed: prevCollapsed,
        open,
        trap: compact && open,
        focus: null,
    };
}

function readCollapsedPreference(storage, key) {
    if (!storage || typeof storage.getItem !== 'function') {
        return false;
    }
    try {
        const value = storage.getItem(key);
        return value === '1' || value === 'true';
    } catch {
        return false;
    }
}

function writeCollapsedPreference(storage, key, collapsed) {
    if (!storage || typeof storage.setItem !== 'function') {
        return;
    }
    try {
        storage.setItem(key, collapsed ? '1' : '0');
    } catch {
        // Ignore quota or storage restriction errors (e.g. private browsing).
    }
}

function isEditableTarget(target) {
    if (!target || typeof target !== 'object') {
        return false;
    }
    const tag = typeof target.tagName === 'string' ? target.tagName.toUpperCase() : '';
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
        return true;
    }
    if (target.isContentEditable) {
        return true;
    }
    if (typeof target.closest === 'function') {
        return Boolean(target.closest('input, textarea, select, [contenteditable="true"], [contenteditable=""]'));
    }
    return false;
}

function isElementVisible(el, boundary, win) {
    if (!el) {
        return false;
    }
    const getStyle = win && typeof win.getComputedStyle === 'function' ? win.getComputedStyle.bind(win) : null;
    let current = el;
    while (current && current !== boundary) {
        if (current.hidden || current.inert || current.getAttribute?.('aria-hidden') === 'true') {
            return false;
        }
        if (getStyle) {
            const style = getStyle(current);
            if (style && (style.display === 'none' || style.visibility === 'hidden')) {
                return false;
            }
        }
        current = current.parentElement;
    }
    return true;
}

function getFocusableElements(container, win) {
    if (!container || typeof container.querySelectorAll !== 'function') {
        return [];
    }
    return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter((el) =>
        isElementVisible(el, container, win),
    );
}

function safeFocus(el) {
    if (!el || typeof el.focus !== 'function') {
        return false;
    }
    try {
        el.focus({ preventScroll: false });
    } catch {
        try {
            el.focus();
        } catch {
            return false;
        }
    }
    return true;
}

function prefersReducedMotion(win) {
    try {
        return Boolean(win?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);
    } catch {
        return false;
    }
}

function isRtl(doc, root) {
    const dir = root?.getAttribute?.('dir') || doc?.documentElement?.getAttribute?.('dir') || doc?.dir || '';
    if (dir) {
        return dir.toLowerCase() === 'rtl';
    }
    try {
        return doc?.defaultView?.getComputedStyle?.(root || doc.documentElement)?.direction === 'rtl';
    } catch {
        return false;
    }
}

function createCloseIcon(doc) {
    const ns = 'http://www.w3.org/2000/svg';
    if (typeof doc.createElementNS !== 'function') {
        const span = doc.createElement('span');
        span.setAttribute('aria-hidden', 'true');
        span.textContent = '×';
        return span;
    }
    const svg = doc.createElementNS(ns, 'svg');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');

    const path = doc.createElementNS(ns, 'path');
    path.setAttribute('d', 'M4 4L12 12M12 4L4 12');
    path.setAttribute('stroke', 'currentColor');
    path.setAttribute('stroke-width', '1.6');
    path.setAttribute('stroke-linecap', 'round');
    svg.appendChild(path);
    return svg;
}

function hasActivePanelDialog(panels, doc) {
    if (!panels) {
        return false;
    }
    if (doc?.activeElement && panels.contains(doc.activeElement)) {
        return true;
    }
    const dialog = panels.querySelector('[role="dialog"], [role="alertdialog"], dialog[open]');
    if (!dialog) {
        return false;
    }
    return !dialog.hidden && dialog.getAttribute('aria-hidden') !== 'true';
}

/**
 * Mount responsive drawer, collapsible desktop rail, keyboard navigation,
 * focus containment/restoration, and accessibility enhancements.
 */
export function mount(app) {
    const root = app?.root;
    if (!root || typeof root.querySelector !== 'function') {
        return () => {};
    }

    const doc = root.ownerDocument || (typeof document !== 'undefined' ? document : null);
    const win = doc?.defaultView || (typeof window !== 'undefined' ? window : null);
    if (!doc || !win) {
        return () => {};
    }

    const sidebar = root.querySelector('#wm-sidebar');
    const main = root.querySelector('#wm-main');
    const panels = root.querySelector('#wm-panels');
    const getToggle = () => root.querySelector('#wm-toggle');

    // A long page toolbar must never cover the sidebar trigger. Keep the
    // existing controls mounted so focus, editor events and menus stay intact.
    const options = root.querySelector('.wm-topbar-right');
    const more = doc.createElement('button');
    more.type = 'button';
    more.id = 'wm-page-options';
    more.className = 'wm-button';
    more.textContent = '•••';
    more.setAttribute('aria-label', 'Page actions');
    more.setAttribute('aria-expanded', 'false');
    more.setAttribute('aria-controls', 'wm-page-actions');
    if (options) {
        options.id = 'wm-page-actions';
        options.before(more);
    }
    function showOptions(open) {
        more.setAttribute('aria-expanded', String(open));
        options?.classList.toggle('wm-options-open', open);
    }
    function closeOutside(event) {
        if (more.contains(event.target)) return;
        if (!options?.contains(event.target) || (
            event.type === 'click' && event.target.closest('button') &&
            !event.target.closest('.wm-transfer-trigger')
        )) showOptions(false);
    }
    function escapeOptions(event) {
        if (event.key === 'Escape' && !event.defaultPrevented && options?.classList.contains('wm-options-open')) {
            showOptions(false);
            more.focus();
        }
    }
    more.addEventListener('click', () => showOptions(more.getAttribute('aria-expanded') !== 'true'));
    doc.addEventListener('click', closeOutside);
    doc.addEventListener('focusin', closeOutside);
    doc.addEventListener('keydown', escapeOptions);
    const offOptions = app.on('route', () => showOptions(false));

    const storage = (() => {
        try {
            return win.localStorage;
        } catch {
            return null;
        }
    })();

    const key = preferenceKey(app.config || {});
    const mediaQuery = typeof win.matchMedia === 'function'
        ? win.matchMedia(`(max-width: ${COMPACT_BREAKPOINT}px)`)
        : null;

    const readCompact = () => {
        if (mediaQuery && typeof mediaQuery.matches === 'boolean') {
            return mediaQuery.matches;
        }
        return isCompactWidth(win.innerWidth, COMPACT_BREAKPOINT);
    };

    // Preserve any existing sidebar role/aria-label set by #80 frame.
    const originalSidebarRole = sidebar ? sidebar.getAttribute('role') : null;
    const originalSidebarLabel = sidebar ? sidebar.getAttribute('aria-label') : null;

    if (sidebar && !sidebar.hasAttribute('tabindex')) {
        sidebar.setAttribute('tabindex', '-1');
    }
    if (main && !main.hasAttribute('tabindex')) {
        main.setAttribute('tabindex', '-1');
    }

    // Create skip-to-main link inside #wp-mem-root (idempotent).
    let skipLink = root.querySelector('#wm-skip-link');
    let createdSkipLink = false;
    if (!skipLink && main) {
        skipLink = doc.createElement('a');
        skipLink.id = 'wm-skip-link';
        skipLink.className = 'wm-skip-link';
        skipLink.href = '#wm-main';
        skipLink.textContent = 'Skip to main content';
        root.prepend(skipLink);
        createdSkipLink = true;
    }

    // Create drawer backdrop scrim (idempotent).
    let backdrop = root.querySelector('#wm-drawer-backdrop');
    let createdBackdrop = false;
    if (!backdrop && sidebar) {
        backdrop = doc.createElement('div');
        backdrop.id = 'wm-drawer-backdrop';
        backdrop.className = 'wm-drawer-backdrop';
        backdrop.setAttribute('aria-hidden', 'true');
        sidebar.parentNode?.insertBefore(backdrop, sidebar);
        createdBackdrop = true;
    }

    // Create visible compact drawer header with dismiss button inside #wm-sidebar (idempotent).
    let drawerBar = sidebar ? sidebar.querySelector('#wm-drawer-bar') : null;
    let dismissBtn = sidebar ? sidebar.querySelector('#wm-drawer-close') : null;
    let createdDrawerBar = false;
    if (sidebar && !drawerBar) {
        drawerBar = doc.createElement('div');
        drawerBar.id = 'wm-drawer-bar';
        drawerBar.className = 'wm-drawer-bar';

        const title = doc.createElement('span');
        title.className = 'wm-drawer-title';
        title.textContent = 'Navigation';

        dismissBtn = doc.createElement('button');
        dismissBtn.type = 'button';
        dismissBtn.id = 'wm-drawer-close';
        dismissBtn.className = 'wm-drawer-close';
        dismissBtn.setAttribute('aria-label', 'Close navigation');
        dismissBtn.setAttribute('data-wm-drawer-dismiss', '1');
        dismissBtn.appendChild(createCloseIcon(doc));

        const dismissLabel = doc.createElement('span');
        dismissLabel.className = 'wm-drawer-close-label';
        dismissLabel.textContent = 'Close';
        dismissBtn.appendChild(dismissLabel);

        drawerBar.appendChild(title);
        drawerBar.appendChild(dismissBtn);
        sidebar.prepend(drawerBar);
        createdDrawerBar = true;
    }

    const state = {
        compact: readCompact(),
        collapsed: readCollapsedPreference(storage, key),
        open: false,
        trap: false,
    };

    let lastOpener = null;
    let pendingMainFocus = false;
    const savedBackgroundState = new Map();

    function collectBackgroundNodes() {
        const nodes = new Set();
        if (main && (!sidebar || !sidebar.contains(main))) {
            nodes.add(main);
        }
        if (sidebar) {
            let current = sidebar;
            while (current && current !== root && current.parentElement) {
                const parent = current.parentElement;
                for (const sibling of Array.from(parent.children)) {
                    if (
                        sibling === current ||
                        sibling === backdrop ||
                        sibling === panels ||
                        sibling === skipLink ||
                        (panels && sibling.contains(panels))
                    ) {
                        continue;
                    }
                    nodes.add(sibling);
                }
                current = parent;
            }
        }
        return Array.from(nodes);
    }

    function setBackgroundInert(makeInert) {
        if (makeInert) {
            for (const el of collectBackgroundNodes()) {
                if (!savedBackgroundState.has(el)) {
                    savedBackgroundState.set(el, {
                        ariaHidden: el.getAttribute('aria-hidden'),
                        inert: Boolean(el.inert),
                    });
                }
                el.setAttribute('aria-hidden', 'true');
                try {
                    el.inert = true;
                } catch {
                    // Older environments without inert property still respect aria-hidden + JS trap.
                }
            }
            return;
        }

        for (const [el, prev] of savedBackgroundState.entries()) {
            if (prev.ariaHidden === null) {
                el.removeAttribute('aria-hidden');
            } else {
                el.setAttribute('aria-hidden', prev.ariaHidden);
            }
            try {
                el.inert = prev.inert;
            } catch {
                // Ignore if inert is unsupported.
            }
        }
        savedBackgroundState.clear();
    }

    function setSidebarInert(makeInert) {
        if (!sidebar) {
            return;
        }
        if (makeInert) {
            sidebar.setAttribute('aria-hidden', 'true');
            try {
                sidebar.inert = true;
            } catch {
                // Ignore if inert is unsupported.
            }
        } else {
            sidebar.removeAttribute('aria-hidden');
            try {
                sidebar.inert = false;
            } catch {
                // Ignore if inert is unsupported.
            }
        }
    }

    function syncToggleAttributes() {
        const toggle = getToggle();
        if (!toggle) {
            return;
        }
        toggle.setAttribute('aria-controls', 'wm-sidebar');
        if (state.compact) {
            toggle.setAttribute('aria-expanded', String(state.open));
            const label = state.open ? 'Close navigation' : 'Open navigation';
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
        } else {
            toggle.setAttribute('aria-expanded', String(!state.collapsed));
            const label = state.collapsed ? 'Expand sidebar' : 'Collapse sidebar';
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
        }
    }

    function syncSidebarAttributes() {
        if (!sidebar) {
            return;
        }
        if (state.compact && state.open) {
            sidebar.setAttribute('role', 'dialog');
            sidebar.setAttribute('aria-modal', 'true');
            if (!originalSidebarLabel) {
                sidebar.setAttribute('aria-label', 'Workspace navigation');
            }
            if (drawerBar) {
                drawerBar.hidden = false;
            }
        } else {
            if (originalSidebarRole) {
                sidebar.setAttribute('role', originalSidebarRole);
            } else {
                sidebar.removeAttribute('role');
            }
            sidebar.removeAttribute('aria-modal');
            if (originalSidebarLabel) {
                sidebar.setAttribute('aria-label', originalSidebarLabel);
            } else {
                sidebar.setAttribute('aria-label', 'Workspace navigation');
            }
            if (drawerBar) {
                drawerBar.hidden = !state.compact;
            }
        }
    }

    function clearInlineDragStyles() {
        if (sidebar) {
            sidebar.style.removeProperty('transform');
            sidebar.style.removeProperty('transition');
        }
        if (backdrop) {
            backdrop.style.removeProperty('opacity');
            backdrop.style.removeProperty('transition');
        }
    }

    function applyDom(focusTarget) {
        clearInlineDragStyles();

        root.classList.toggle('wm-compact', state.compact);
        root.classList.toggle('wm-drawer-open', state.compact && state.open);
        root.classList.toggle('wm-collapsed', state.collapsed);

        const sidebarHidden = state.compact ? !state.open : state.collapsed;

        // Apply inert/ARIA in safe order before shifting focus.
        if (state.trap) {
            syncSidebarAttributes();
            setSidebarInert(false);
            setBackgroundInert(true);
        } else {
            setBackgroundInert(false);
            syncSidebarAttributes();
            setSidebarInert(sidebarHidden);
        }

        syncToggleAttributes();

        if (focusTarget === 'drawer' && sidebar) {
            const focusables = getFocusableElements(sidebar, win);
            const firstTarget = focusables[0] || sidebar;
            safeFocus(firstTarget);
        } else if (focusTarget === 'toggle') {
            const toggle = getToggle();
            const restoreTarget = (toggle && root.contains(toggle))
                ? toggle
                : (lastOpener && doc.contains(lastOpener) ? lastOpener : null);
            if (restoreTarget) {
                safeFocus(restoreTarget);
            }
            lastOpener = null;
        } else if (focusTarget === 'main' && main) {
            const active = doc.activeElement;
            if (!active || active === doc.body || (sidebar && sidebar.contains(active))) {
                safeFocus(main);
            }
            lastOpener = null;
        }
    }

    function dispatch(eventName, { opener = null, persistDesktop = false } = {}) {
        const prevCollapsed = state.collapsed;
        const wasOpen = state.open;

        if (eventName === 'toggle' && state.compact && !wasOpen) {
            const candidate = opener || getToggle() || doc.activeElement;
            if (candidate && (!sidebar || !sidebar.contains(candidate))) {
                lastOpener = candidate;
            }
        }

        const next = drawerState({
            compact: state.compact,
            collapsed: state.collapsed,
            open: state.open,
            event: eventName,
        });

        state.collapsed = next.collapsed;
        state.open = next.open;
        state.trap = next.trap;

        if (persistDesktop && !state.compact && state.collapsed !== prevCollapsed) {
            writeCollapsedPreference(storage, key, state.collapsed);
        }

        applyDom(next.focus);
        return next;
    }

    function handleBreakpointChange() {
        const nextCompact = readCompact();
        if (nextCompact === state.compact) {
            return;
        }
        state.compact = nextCompact;
        dispatch('resize');
    }

    // Initial sync without stealing focus.
    applyDom(null);

    // Register toggle action via parent boot.mjs contract.
    const handleToggleAction = (triggerElement) => {
        dispatch('toggle', { opener: triggerElement, persistDesktop: true });
    };

    let removeFallbackToggleClick = null;
    if (typeof app.action === 'function') {
        app.action('toggle', handleToggleAction);
    } else {
        const toggle = getToggle();
        if (toggle) {
            const onToggleClick = () => handleToggleAction(toggle);
            toggle.addEventListener('click', onToggleClick);
            removeFallbackToggleClick = () => toggle.removeEventListener('click', onToggleClick);
        }
    }

    // Dismiss button inside the compact drawer.
    const onDismissClick = (event) => {
        event.preventDefault();
        dispatch('close');
    };
    if (dismissBtn) {
        dismissBtn.addEventListener('click', onDismissClick);
    }

    // Backdrop click dismisses compact drawer.
    const onBackdropClick = () => {
        if (state.compact && state.open) {
            dispatch('backdrop');
        }
    };
    if (backdrop) {
        backdrop.addEventListener('click', onBackdropClick);
    }

    // Skip-to-main link focuses #wm-main and dismisses compact drawer if open.
    const onSkipClick = (event) => {
        if (!main) {
            return;
        }
        event.preventDefault();
        if (state.compact && state.open) {
            dispatch('navigate');
        } else {
            safeFocus(main);
        }
    };
    if (skipLink) {
        skipLink.addEventListener('click', onSkipClick);
    }

    // Close compact drawer on navigation via app events.
    const unsubRoute = typeof app.on === 'function'
        ? app.on('route', () => {
            if (state.compact && state.open) {
                pendingMainFocus = true;
                dispatch('navigate');
            }
        })
        : null;

    const unsubRendered = typeof app.on === 'function'
        ? app.on('rendered', () => {
            if (!pendingMainFocus) {
                return;
            }
            pendingMainFocus = false;
            if (main) {
                const active = doc.activeElement;
                if (!active || active === doc.body || (sidebar && sidebar.contains(active))) {
                    safeFocus(main);
                }
            }
        })
        : null;

    // Close compact drawer cleanly when a modal/panel receives focus inside #wm-panels.
    const onDocumentFocusIn = (event) => {
        if (!state.trap || !sidebar) {
            return;
        }
        const target = event.target;
        if (sidebar.contains(target)) {
            return;
        }
        if (panels && panels.contains(target)) {
            dispatch('panel');
            return;
        }
        // Contain focus inside the open drawer.
        const focusables = getFocusableElements(sidebar, win);
        safeFocus(focusables[0] || sidebar);
    };
    doc.addEventListener('focusin', onDocumentFocusIn);

    // Handle clicking sidebar actions on mobile that open modals or re-select current route.
    const onSidebarClick = (event) => {
        if (!state.compact || !state.open || !sidebar) {
            return;
        }
        const target = event.target && typeof event.target.closest === 'function'
            ? event.target
            : event.target?.parentElement || null;
        if (!target) {
            return;
        }
        // Let dismiss button and native switch form/links work undisturbed.
        if (target.closest('[data-wm-drawer-dismiss], #wm-admin, #wp-mem-switch')) {
            return;
        }
        // Keep drawer open when toggling tree branch expansion or pinning/starring.
        if (target.closest('[aria-expanded], [data-wm-tree-toggle], [data-wm-pin], [data-wm-favorite]')) {
            return;
        }

        const actionEl = target.closest('[data-wm-action]');
        const actionName = actionEl?.getAttribute('data-wm-action')?.trim().toLowerCase() || '';
        if (PANEL_TRIGGER_ACTIONS.has(actionName)) {
            // Release trap right away so the panel dialog can take focus cleanly.
            dispatch('panel');
            return;
        }

        const currentRow = target.closest('.wm-row[aria-current="page"], [role="treeitem"][aria-current="page"]');
        if (NAV_ACTIONS.has(actionName) || currentRow) {
            win.setTimeout(() => {
                if (state.compact && state.open) {
                    dispatch('navigate');
                }
            }, 0);
        }
    };
    if (sidebar) {
        sidebar.addEventListener('click', onSidebarClick);
    }

    // Keyboard navigation inside #wm-sidebar (ArrowUp/Down/Left/Right, Home/End)
    // without interfering with normal Tab order or sibling module handlers.
    const onSidebarKeyDown = (event) => {
        if (!sidebar || event.defaultPrevented || event.isComposing || event.keyCode === 229) {
            return;
        }
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const target = event.target;
        if (isEditableTarget(target)) {
            return;
        }

        const keyName = event.key;
        if (keyName === 'ArrowDown' || keyName === 'ArrowUp' || keyName === 'Home' || keyName === 'End') {
            const row = target?.closest?.(ROW_NAV_SELECTOR);
            if (!row || !sidebar.contains(row)) {
                return;
            }
            const rows = Array.from(sidebar.querySelectorAll(ROW_NAV_SELECTOR)).filter((el) =>
                isElementVisible(el, sidebar, win),
            );
            const idx = rows.indexOf(row);
            if (idx === -1 || rows.length === 0) {
                return;
            }

            let nextIndex = idx;
            if (keyName === 'ArrowDown') {
                nextIndex = (idx + 1) % rows.length;
            } else if (keyName === 'ArrowUp') {
                nextIndex = (idx - 1 + rows.length) % rows.length;
            } else if (keyName === 'Home') {
                nextIndex = 0;
            } else if (keyName === 'End') {
                nextIndex = rows.length - 1;
            }

            if (nextIndex !== idx) {
                event.preventDefault();
                safeFocus(rows[nextIndex]);
            }
            return;
        }

        if (keyName === 'ArrowRight' || keyName === 'ArrowLeft') {
            const container = target?.closest?.('[role="treeitem"], li, .wm-tree-item, .wm-tree-row');
            const expander = target?.hasAttribute?.('aria-expanded')
                ? target
                : container?.querySelector?.(':scope > button[aria-expanded], :scope > .wm-tree-row > button[aria-expanded]');
            if (!expander || !sidebar.contains(expander)) {
                return;
            }
            const expanded = expander.getAttribute('aria-expanded') === 'true';
            const rtl = isRtl(doc, root);
            const wantsExpand = rtl ? keyName === 'ArrowLeft' : keyName === 'ArrowRight';
            const wantsCollapse = rtl ? keyName === 'ArrowRight' : keyName === 'ArrowLeft';

            if (wantsExpand && !expanded) {
                event.preventDefault();
                expander.click();
            } else if (wantsCollapse && expanded) {
                event.preventDefault();
                expander.click();
            }
        }
    };
    if (sidebar) {
        sidebar.addEventListener('keydown', onSidebarKeyDown);
    }

    // Global keyboard handler: focus trap Tab wrapping, Escape to close drawer, Cmd/Ctrl+\ sidebar toggle.
    const onDocumentKeyDown = (event) => {
        if (event.isComposing || event.keyCode === 229) {
            return;
        }

        // Escape closes open compact drawer and restores focus to #wm-toggle.
        if (event.key === 'Escape' && state.compact && state.open) {
            if (hasActivePanelDialog(panels, doc)) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            dispatch('escape');
            return;
        }

        // Focus containment while compact drawer is open.
        if (event.key === 'Tab' && state.trap && sidebar) {
            if (hasActivePanelDialog(panels, doc)) {
                return;
            }
            const focusables = getFocusableElements(sidebar, win);
            if (focusables.length === 0) {
                event.preventDefault();
                safeFocus(sidebar);
                return;
            }
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            const active = doc.activeElement;

            if (event.shiftKey) {
                if (active === first || active === sidebar || !sidebar.contains(active)) {
                    event.preventDefault();
                    safeFocus(last);
                }
            } else if (active === last || !sidebar.contains(active)) {
                event.preventDefault();
                safeFocus(first);
            }
            return;
        }

        // Cmd/Ctrl + \ toggles sidebar (matching common workspace shortcut) outside text editing and panels.
        if (
            (event.metaKey || event.ctrlKey) &&
            !event.altKey &&
            !event.shiftKey &&
            event.key === '\\' &&
            !event.defaultPrevented &&
            !isEditableTarget(event.target) &&
            !hasActivePanelDialog(panels, doc)
        ) {
            event.preventDefault();
            dispatch('toggle', { opener: getToggle(), persistDesktop: true });
        }
    };
    doc.addEventListener('keydown', onDocumentKeyDown);

    // Touch swipe-to-dismiss gesture on open compact drawer.
    let swipe = null;
    const SWIPE_SLOP = 12;
    const SWIPE_DISTANCE_THRESHOLD = 64;
    const SWIPE_VELOCITY_THRESHOLD = 0.4;

    const onTouchStart = (event) => {
        if (!state.compact || !state.open || !sidebar || event.touches.length !== 1) {
            swipe = null;
            return;
        }
        const touch = event.touches[0];
        swipe = {
            startX: touch.clientX,
            startY: touch.clientY,
            lastX: touch.clientX,
            startTime: Date.now(),
            dragging: false,
            rtl: isRtl(doc, root),
            width: sidebar.getBoundingClientRect?.().width || 280,
            reducedMotion: prefersReducedMotion(win),
        };
    };

    const onTouchMove = (event) => {
        if (!swipe || !state.compact || !state.open || event.touches.length !== 1) {
            return;
        }
        const touch = event.touches[0];
        const dx = touch.clientX - swipe.startX;
        const dy = touch.clientY - swipe.startY;
        swipe.lastX = touch.clientX;

        if (!swipe.dragging) {
            if (Math.abs(dy) > Math.abs(dx) && Math.abs(dy) > SWIPE_SLOP) {
                swipe = null;
                return;
            }
            const towardClose = swipe.rtl ? dx > SWIPE_SLOP : dx < -SWIPE_SLOP;
            if (!towardClose) {
                return;
            }
            swipe.dragging = true;
            if (!swipe.reducedMotion && sidebar) {
                sidebar.style.transition = 'none';
                if (backdrop) {
                    backdrop.style.transition = 'none';
                }
            }
        }

        if (swipe.dragging && !swipe.reducedMotion && sidebar) {
            const clampedOffset = swipe.rtl
                ? Math.max(0, Math.min(swipe.width, dx))
                : Math.min(0, Math.max(-swipe.width, dx));
            sidebar.style.transform = `translateX(${clampedOffset}px)`;
            if (backdrop) {
                const progress = Math.abs(clampedOffset) / Math.max(1, swipe.width);
                backdrop.style.opacity = String(Math.max(0, 1 - progress));
            }
        }
    };

    const finishSwipe = () => {
        if (!swipe) {
            return;
        }
        const current = swipe;
        swipe = null;

        if (!current.dragging) {
            clearInlineDragStyles();
            return;
        }

        const dx = current.lastX - current.startX;
        const closeDistance = current.rtl ? dx : -dx;
        const elapsed = Math.max(1, Date.now() - current.startTime);
        const velocity = closeDistance / elapsed;

        if (closeDistance >= SWIPE_DISTANCE_THRESHOLD || velocity >= SWIPE_VELOCITY_THRESHOLD) {
            dispatch('swipe');
        } else {
            clearInlineDragStyles();
        }
    };

    if (sidebar) {
        sidebar.addEventListener('touchstart', onTouchStart, { passive: true });
        sidebar.addEventListener('touchmove', onTouchMove, { passive: true });
        sidebar.addEventListener('touchend', finishSwipe, { passive: true });
        sidebar.addEventListener('touchcancel', finishSwipe, { passive: true });
    }

    // Listen to breakpoint transitions via matchMedia + resize fallback.
    let resizeRaf = 0;
    const onWindowResize = () => {
        if (typeof win.requestAnimationFrame === 'function') {
            if (resizeRaf) {
                return;
            }
            resizeRaf = win.requestAnimationFrame(() => {
                resizeRaf = 0;
                handleBreakpointChange();
            });
        } else {
            handleBreakpointChange();
        }
    };

    if (mediaQuery) {
        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', handleBreakpointChange);
        } else if (typeof mediaQuery.addListener === 'function') {
            mediaQuery.addListener(handleBreakpointChange);
        }
    }
    win.addEventListener('resize', onWindowResize, { passive: true });

    // Return cleanup function for safe teardown.
    return function destroy() {
        setBackgroundInert(false);
        setSidebarInert(false);
        clearInlineDragStyles();

        if (removeFallbackToggleClick) {
            removeFallbackToggleClick();
        }
        if (dismissBtn) {
            dismissBtn.removeEventListener('click', onDismissClick);
        }
        if (backdrop) {
            backdrop.removeEventListener('click', onBackdropClick);
        }
        if (skipLink) {
            skipLink.removeEventListener('click', onSkipClick);
        }
        if (unsubRoute) {
            unsubRoute();
        }
        if (unsubRendered) {
            unsubRendered();
        }
        doc.removeEventListener('focusin', closeOutside);
        doc.removeEventListener('click', closeOutside);
        doc.removeEventListener('keydown', escapeOptions);
        more.remove();
        offOptions();
        doc.removeEventListener('focusin', onDocumentFocusIn);
        doc.removeEventListener('keydown', onDocumentKeyDown);
        if (sidebar) {
            sidebar.removeEventListener('click', onSidebarClick);
            sidebar.removeEventListener('keydown', onSidebarKeyDown);
            sidebar.removeEventListener('touchstart', onTouchStart);
            sidebar.removeEventListener('touchmove', onTouchMove);
            sidebar.removeEventListener('touchend', finishSwipe);
            sidebar.removeEventListener('touchcancel', finishSwipe);
        }
        if (mediaQuery) {
            if (typeof mediaQuery.removeEventListener === 'function') {
                mediaQuery.removeEventListener('change', handleBreakpointChange);
            } else if (typeof mediaQuery.removeListener === 'function') {
                mediaQuery.removeListener(handleBreakpointChange);
            }
        }
        win.removeEventListener('resize', onWindowResize);
        if (resizeRaf && typeof win.cancelAnimationFrame === 'function') {
            win.cancelAnimationFrame(resizeRaf);
        }

        if (createdSkipLink && skipLink?.parentNode) {
            skipLink.parentNode.removeChild(skipLink);
        }
        if (createdBackdrop && backdrop?.parentNode) {
            backdrop.parentNode.removeChild(backdrop);
        }
        if (createdDrawerBar && drawerBar?.parentNode) {
            drawerBar.parentNode.removeChild(drawerBar);
        }
    };
}
