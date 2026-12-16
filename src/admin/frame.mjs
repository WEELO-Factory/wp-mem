const SVG_NS = 'http://www.w3.org/2000/svg';

const VALID_DESTINATIONS = new Set([
    'home',
    'inbox',
    'search',
    'read',
    'edit',
    'new',
    'databases',
    'database',
]);

/**
 * Computes normalized frame navigation state from route, capabilities and unread count.
 * Pure and Node-safe.
 */
export function frameState(input = {}) {
    const data = input && typeof input === 'object' ? input : {};
    const showNew = Boolean(data.canCreate);

    const rawActive = typeof data.active === 'string' ? data.active.trim().toLowerCase() : '';
    let active = VALID_DESTINATIONS.has(rawActive) ? rawActive : 'home';
    if (active === 'new' && !showNew) {
        active = 'home';
    }

    const numericUnread = Number(data.unread);
    const unread = Number.isFinite(numericUnread) && numericUnread > 0
        ? Math.floor(numericUnread)
        : 0;

    return {
        active,
        showNew,
        unread,
        showAdmin: true,
    };
}

const ICON_PATHS = {
    sidebar: [
        { tag: 'rect', attrs: { x: '2', y: '2.5', width: '12', height: '11', rx: '2' } },
        { tag: 'line', attrs: { x1: '6', y1: '2.5', x2: '6', y2: '13.5' } },
    ],
    search: [
        { tag: 'circle', attrs: { cx: '7.25', cy: '7.25', r: '4.5' } },
        { tag: 'path', attrs: { d: 'M10.7 10.7 L13.75 13.75' } },
    ],
    home: [
        { tag: 'path', attrs: { d: 'M2.25 7.4 L8 2.5 L13.75 7.4' } },
        { tag: 'path', attrs: { d: 'M3.75 6.2 V13 A0.75 0.75 0 0 0 4.5 13.75 H11.5 A0.75 0.75 0 0 0 12.25 13 V6.2' } },
    ],
    inbox: [
        { tag: 'path', attrs: { d: 'M3.4 3.25 H12.6 L13.75 9.25 V12.5 A1 1 0 0 1 12.75 13.5 H3.25 A1 1 0 0 1 2.25 12.5 V9.25 Z' } },
        { tag: 'path', attrs: { d: 'M2.4 9.25 H5.5 L6.5 11 H9.5 L10.5 9.25 H13.6' } },
    ],
    new: [
        { tag: 'path', attrs: { d: 'M9.25 2.75 H4 A1.5 1.5 0 0 0 2.5 4.25 V12 A1.5 1.5 0 0 0 4 13.5 H11.75 A1.5 1.5 0 0 0 13.25 12 V6.75' } },
        { tag: 'path', attrs: { d: 'M12.5 2.5 L13.5 3.5 L8.25 8.75 L6.75 9.25 L7.25 7.75 Z' } },
    ],
    capture: [
        { tag: 'path', attrs: { d: 'M8.75 2.25 L3.5 8.75 H8 L7.25 13.75 L12.5 7.25 H8 Z' } },
    ],
    help: [
        { tag: 'circle', attrs: { cx: '8', cy: '8', r: '5.75' } },
        { tag: 'path', attrs: { d: 'M6.35 6.35 A1.75 1.75 0 0 1 9.65 7.1 C9.65 8.2 8 8.45 8 9.45' } },
        { tag: 'line', attrs: { x1: '8', y1: '11.4', x2: '8.01', y2: '11.4' } },
    ],
    doc: [
        { tag: 'path', attrs: { d: 'M4 2.25 H9.4 L12.5 5.35 V13 A0.75 0.75 0 0 1 11.75 13.75 H4 A0.75 0.75 0 0 1 3.25 13 V3 A0.75 0.75 0 0 1 4 2.25 Z' } },
        { tag: 'path', attrs: { d: 'M9.25 2.25 V5.5 H12.5' } },
    ],
    clock: [
        { tag: 'circle', attrs: { cx: '8', cy: '8', r: '5.75' } },
        { tag: 'path', attrs: { d: 'M8 4.75 V8 L10.25 9.35' } },
    ],
    star: [
        { tag: 'path', attrs: { d: 'M8 2.4 L9.7 5.85 L13.5 6.4 L10.75 9.05 L11.4 12.85 L8 11.05 L4.6 12.85 L5.25 9.05 L2.5 6.4 L6.3 5.85 Z' } },
    ],
    database: [
        { tag: 'rect', attrs: { x: '2.25', y: '3', width: '11.5', height: '10', rx: '1.5' } },
        { tag: 'line', attrs: { x1: '2.25', y1: '6.5', x2: '13.75', y2: '6.5' } },
        { tag: 'line', attrs: { x1: '6.25', y1: '6.5', x2: '6.25', y2: '13' } },
    ],
    external: [
        { tag: 'path', attrs: { d: 'M6.5 3.25 H3.75 A1.25 1.25 0 0 0 2.5 4.5 V12.25 A1.25 1.25 0 0 0 3.75 13.5 H11.5 A1.25 1.25 0 0 0 12.75 12.25 V9.5' } },
        { tag: 'path', attrs: { d: 'M9.25 2.5 H13.5 V6.75' } },
        { tag: 'path', attrs: { d: 'M13.5 2.5 L7.5 8.5' } },
    ],
};

function createIcon(doc, name, className = 'wm-icon') {
    const svg = doc.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.5');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.setAttribute('class', className);

    const shapes = ICON_PATHS[name] || ICON_PATHS.doc;
    for (const shape of shapes) {
        const el = doc.createElementNS(SVG_NS, shape.tag);
        for (const [k, v] of Object.entries(shape.attrs)) {
            el.setAttribute(k, v);
        }
        svg.appendChild(el);
    }
    return svg;
}

function el(doc, tag, attrs = {}, children = []) {
    const node = doc.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
        if (v === null || v === undefined || v === false) continue;
        if (k === 'className') {
            node.className = v;
        } else if (k === 'textContent') {
            node.textContent = v;
        } else if (k === 'hidden') {
            node.hidden = Boolean(v);
        } else {
            node.setAttribute(k, String(v));
        }
    }
    for (const child of children) {
        if (child === null || child === undefined || child === false) continue;
        if (typeof child === 'string') {
            node.appendChild(doc.createTextNode(child));
        } else {
            node.appendChild(child);
        }
    }
    return node;
}

function isSafeUrl(url) {
    if (typeof url !== 'string' || !url.trim()) return false;
    const trimmed = url.trim();
    return trimmed.startsWith('/') || trimmed.startsWith('http://') || trimmed.startsWith('https://');
}

function isMacPlatform() {
    if (typeof navigator === 'undefined') return false;
    const platform = navigator.userAgentData?.platform || navigator.platform || navigator.userAgent || '';
    return /mac|iphone|ipad|ipod/i.test(platform);
}

function formatGreeting(userName) {
    const hour = new Date().getHours();
    let prefix = 'Good evening';
    if (hour >= 5 && hour < 12) {
        prefix = 'Good morning';
    } else if (hour >= 12 && hour < 18) {
        prefix = 'Good afternoon';
    }
    const cleanName = typeof userName === 'string' ? userName.trim() : '';
    if (!cleanName) return prefix;
    const firstName = cleanName.split(/\s+/)[0];
    return `${prefix}, ${firstName}`;
}

function formatTodayDate() {
    try {
        return new Intl.DateTimeFormat(undefined, {
            weekday: 'long',
            month: 'long',
            day: 'numeric',
        }).format(new Date());
    } catch {
        return '';
    }
}

function formatShortDate(iso) {
    if (!iso || typeof iso !== 'string') return '';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    try {
        return new Intl.DateTimeFormat(undefined, {
            month: 'short',
            day: 'numeric',
        }).format(date);
    } catch {
        return '';
    }
}

function decodeHtmlText(doc, value) {
    if (typeof value !== 'string') return '';
    if (!value.includes('&') && !value.includes('<')) return value.trim();
    if (typeof DOMParser !== 'undefined') {
        const parsed = new DOMParser().parseFromString(value, 'text/html');
        return (parsed.body?.textContent || '').trim();
    }
    return value.replace(/<[^>]*>/g, '').trim();
}

function siteInitial(siteName) {
    const clean = typeof siteName === 'string' ? siteName.trim() : '';
    return clean ? clean.charAt(0).toUpperCase() : 'W';
}

function extractNavItems(container, kind = 'read') {
    if (!container) return [];
    const seen = new Set();
    const items = [];
    const candidates = container.querySelectorAll('a, button');
    const routePattern = kind === 'database' ? /#\/database\/(\d+)/ : /#\/(?:read|edit)\/(\d+)/;

    for (const node of candidates) {
        const action = node.getAttribute('data-wm-action') || '';
        if (action === 'toggle' || action === 'expand' || action === 'collapse' || action === 'new' || action === 'pin' || action === 'favorite') {
            continue;
        }
        if (kind === 'read' && action && action !== 'read' && action !== 'edit' && action !== 'tree-open') {
            continue;
        }
        if (kind === 'database' && action && action !== 'database') {
            continue;
        }
        if (node.hasAttribute('aria-expanded') && action !== 'read' && action !== 'tree-open' && action !== 'database') {
            continue;
        }

        let id = Number(
            node.getAttribute('data-id')
            || node.getAttribute(kind === 'database' ? 'data-db-id' : 'data-page-id')
            || node.getAttribute('data-page')
            || node.getAttribute('data-post-id')
            || 0
        );
        if (!Number.isInteger(id) || id <= 0) {
            const href = node.getAttribute('href') || '';
            const match = href.match(routePattern);
            if (match) {
                id = Number(match[1]);
            }
        }
        if (!Number.isInteger(id) || id <= 0 || seen.has(id)) continue;

        const labelNode = node.querySelector('[data-wm-title], .wm-tree-title, .wm-db-nav-label, .wm-row-label, .wm-title, .wm-label');
        const rawTitle = (labelNode ? labelNode.textContent : node.textContent) || node.getAttribute('title') || '';
        const title = rawTitle.replace(/\s+/g, ' ').trim();
        if (!title || title.length === 1 && /^[▸▾▸▶▼+×★☆]$/.test(title)) continue;

        seen.add(id);
        items.push({ id, title, action: kind });
    }
    return items;
}

/**
 * Mounts the wp-mem Notion-style workspace shell inside app.root.
 */
export function mount(app) {
    if (typeof document === 'undefined') return null;

    const doc = document;
    const root = app?.root || doc.getElementById('wp-mem-root');
    if (!root) return null;

    const config = app?.config && typeof app.config === 'object' ? app.config : {};
    const modules = Array.isArray(config.modules) ? config.modules : [];
    const hasTreeModule = modules.includes('tree');
    const siteName = (typeof config.siteName === 'string' && config.siteName.trim()) ? config.siteName.trim() : 'Workspace';
    const userName = typeof config.userName === 'string' ? config.userName.trim() : '';
    const canCreate = Boolean(config.canCreate);
    const shortcutLabel = isMacPlatform() ? '⌘K' : 'Ctrl K';

    let currentRoute = { view: app?.route?.view || 'home', id: Number(app?.route?.id) || 0 };
    let currentUnread = 0;
    let routeEntityLoaded = false;
    let homeActive = false;
    let homeSidebarObserver = null;
    let homeWaitTimer = null;
    let homeSettled = false;
    let standalonePages = null;
    let standaloneError = false;
    let standaloneFetching = false;

    const initialState = frameState({
        active: currentRoute.view,
        canCreate,
        unread: currentUnread,
    });

    // Clear root cleanly before mounting the stable shell.
    root.textContent = '';
    root.classList.add('wm-shell');

    // --- Sidebar (<aside id="wm-sidebar">) ---
    const workspaceBadge = el(doc, 'span', {
        className: 'wm-workspace-badge',
        'aria-hidden': 'true',
        textContent: siteInitial(siteName),
    });

    const workspaceTitle = el(doc, 'span', {
        className: 'wm-workspace-name',
        textContent: siteName,
        title: siteName,
    });

    const workspaceIdentity = el(doc, 'button', {
        type: 'button',
        className: 'wm-workspace-identity',
        'aria-label': `${siteName} workspace home`,
    }, [workspaceBadge, workspaceTitle]);

    workspaceIdentity.addEventListener('click', () => {
        if (typeof app?.go === 'function') {
            app.go('home', 0);
        }
    });

    const workspaceHeader = el(doc, 'div', { className: 'wm-workspace-header' }, [
        workspaceIdentity,
    ]);

    function createNavRow({ action, label, icon, trailing = null, extraClass = '' }) {
        const labelEl = el(doc, 'span', {
            className: 'wm-row-label',
            textContent: label,
        });
        const children = [createIcon(doc, icon, 'wm-row-icon'), labelEl];
        if (trailing) children.push(trailing);

        return el(doc, 'button', {
            type: 'button',
            className: extraClass ? `wm-row ${extraClass}` : 'wm-row',
            'data-wm-action': action,
        }, children);
    }

    const searchBtn = createNavRow({
        action: 'search',
        label: 'Search',
        icon: 'search',
        trailing: el(doc, 'kbd', { className: 'wm-kbd', textContent: shortcutLabel }),
    });

    const homeBtn = createNavRow({
        action: 'home',
        label: 'Home',
        icon: 'home',
    });

    const unreadEl = el(doc, 'span', {
        id: 'wm-unread',
        className: 'wm-badge',
        hidden: true,
        'data-count': '0',
    });

    const inboxBtn = createNavRow({
        action: 'inbox',
        label: 'Inbox',
        icon: 'inbox',
        trailing: unreadEl,
    });

    const newBtn = initialState.showNew
        ? createNavRow({
            action: 'new',
            label: 'New page',
            icon: 'new',
        })
        : null;

    const captureBtn = createNavRow({
        action: 'capture',
        label: 'Quick capture',
        icon: 'capture',
    });

    const primaryNav = el(doc, 'nav', {
        className: 'wm-primary-nav',
        'aria-label': 'Workspace navigation',
    }, [searchBtn, homeBtn, inboxBtn, newBtn, captureBtn]);

    // Tree (#81) owns headings inside #wm-favorites, #wm-recent, #wm-tree.
    const favoritesSlot = el(doc, 'div', { id: 'wm-favorites', className: 'wm-rail-section' });
    const recentSlot = el(doc, 'div', { id: 'wm-recent', className: 'wm-rail-section' });
    const treeSlot = el(doc, 'div', { id: 'wm-tree', className: 'wm-rail-section' });
    const collectionsSlot = el(doc, 'div', { id: 'wm-collections', className: 'wm-rail-section' });
    const toolsSlot = el(doc, 'div', { id: 'wm-tools', className: 'wm-rail-section' });

    const railScroll = el(doc, 'div', { className: 'wm-rail-scroll' }, [
        favoritesSlot,
        recentSlot,
        treeSlot,
        collectionsSlot,
        toolsSlot,
    ]);

    const helpBtn = createNavRow({
        action: 'help',
        label: 'Help',
        icon: 'help',
        extraClass: 'wm-row-muted',
    });

    const adminSlot = el(doc, 'div', { id: 'wm-admin', className: 'wm-admin-slot' });

    // Move server-rendered native WordPress switch (#79) into bottom rail.
    const existingSwitch = doc.getElementById('wp-mem-switch');
    if (existingSwitch) {
        adminSlot.appendChild(existingSwitch);
    } else if (isSafeUrl(config.nativeUrl)) {
        const fallbackLink = el(doc, 'a', {
            className: 'wm-row wm-row-muted wm-admin-fallback',
            href: config.nativeUrl,
        }, [
            createIcon(doc, 'external', 'wm-row-icon'),
            el(doc, 'span', { className: 'wm-row-label', textContent: 'WordPress admin' }),
        ]);
        adminSlot.appendChild(fallbackLink);
    }

    const railFooter = el(doc, 'div', { className: 'wm-rail-footer' }, [
        helpBtn,
        adminSlot,
    ]);

    const sidebar = el(doc, 'aside', {
        id: 'wm-sidebar',
        className: 'wm-sidebar',
        'aria-label': 'Workspace sidebar',
    }, [
        workspaceHeader,
        primaryNav,
        railScroll,
        railFooter,
    ]);

    // --- Main Column (<main id="wm-main">) ---
    // #wm-toggle MUST sit in the topbar OUTSIDE <aside id="wm-sidebar">.
    const toggleBtn = el(doc, 'button', {
        id: 'wm-toggle',
        type: 'button',
        className: 'wm-button wm-icon-button',
        'data-wm-action': 'toggle',
        'aria-controls': 'wm-sidebar',
        'aria-expanded': 'true',
        'aria-label': 'Toggle sidebar',
        title: 'Toggle sidebar',
    }, [createIcon(doc, 'sidebar', 'wm-icon')]);

    const breadcrumbsEl = el(doc, 'nav', {
        id: 'wm-breadcrumbs',
        className: 'wm-breadcrumbs',
        'aria-label': 'Breadcrumb',
    });

    const topbarLeft = el(doc, 'div', { className: 'wm-topbar-left' }, [
        toggleBtn,
        breadcrumbsEl,
    ]);

    // #wm-toolbar owned by #82 document; #wm-context-actions persistent for #86, #87.
    const toolbarEl = el(doc, 'div', { id: 'wm-toolbar', className: 'wm-toolbar' });
    const contextActionsEl = el(doc, 'div', { id: 'wm-context-actions', className: 'wm-context-actions' });

    const topbarRight = el(doc, 'div', { className: 'wm-topbar-right' }, [
        toolbarEl,
        contextActionsEl,
    ]);

    const topbar = el(doc, 'header', { className: 'wm-topbar' }, [
        topbarLeft,
        topbarRight,
    ]);

    const contentEl = el(doc, 'div', { id: 'wm-content', className: 'wm-content' });
    const canvasEl = el(doc, 'div', { className: 'wm-canvas' }, [contentEl]);

    const main = el(doc, 'main', { id: 'wm-main', className: 'wm-main' }, [
        topbar,
        canvasEl,
    ]);

    // Dialog / command palette host (#83, #86, #87).
    const panelsEl = el(doc, 'div', { id: 'wm-panels', className: 'wm-panels' });

    root.appendChild(sidebar);
    root.appendChild(main);
    root.appendChild(panelsEl);

    // --- Active Nav & Unread Sync ---
    const primaryNavButtons = {
        home: homeBtn,
        inbox: inboxBtn,
        search: searchBtn,
        new: newBtn,
    };

    function applyFrameState(routeView, unreadValue) {
        const state = frameState({
            active: routeView,
            canCreate,
            unread: unreadValue,
        });

        for (const [key, btn] of Object.entries(primaryNavButtons)) {
            if (!btn) continue;
            const isActive = state.active === key;
            btn.classList.toggle('is-active', isActive);
            if (isActive) {
                btn.setAttribute('aria-current', 'page');
            } else {
                btn.removeAttribute('aria-current');
            }
        }

        currentUnread = state.unread;
        if (state.unread > 0) {
            unreadEl.textContent = String(state.unread);
            unreadEl.hidden = false;
            unreadEl.setAttribute('data-count', String(state.unread));
            unreadEl.setAttribute('aria-label', `${state.unread} unread`);
        } else {
            unreadEl.textContent = '';
            unreadEl.hidden = true;
            unreadEl.setAttribute('data-count', '0');
            unreadEl.removeAttribute('aria-label');
        }

        if (homeActive) {
            updateHomeUnreadPill();
        }
    }

    // --- Breadcrumbs Rendering ---
    function renderBreadcrumbs(trail) {
        breadcrumbsEl.textContent = '';
        if (!Array.isArray(trail) || trail.length === 0) return;

        const list = el(doc, 'ol', { className: 'wm-crumb-list' });
        trail.forEach((crumb, index) => {
            const isLast = index === trail.length - 1;
            const li = el(doc, 'li', { className: 'wm-crumb-item' });

            if (index > 0) {
                li.appendChild(el(doc, 'span', {
                    className: 'wm-crumb-sep',
                    'aria-hidden': 'true',
                    textContent: '/',
                }));
            }

            const title = (typeof crumb.title === 'string' && crumb.title.trim())
                ? crumb.title.trim()
                : 'Untitled';

            if (!isLast && crumb.action) {
                const btnAttrs = {
                    type: 'button',
                    className: 'wm-crumb-link',
                    'data-wm-action': crumb.action,
                    title,
                };
                if (crumb.id) btnAttrs['data-id'] = String(crumb.id);
                const children = [];
                if (crumb.icon) children.push(createIcon(doc, crumb.icon, 'wm-crumb-icon'));
                children.push(el(doc, 'span', { className: 'wm-crumb-text', textContent: title }));
                li.appendChild(el(doc, 'button', btnAttrs, children));
            } else {
                const children = [];
                if (crumb.icon) children.push(createIcon(doc, crumb.icon, 'wm-crumb-icon'));
                children.push(el(doc, 'span', { className: 'wm-crumb-text', textContent: title }));
                li.appendChild(el(doc, 'span', {
                    className: 'wm-crumb-current',
                    'aria-current': isLast ? 'page' : null,
                    title,
                }, children));
            }

            list.appendChild(li);
        });

        breadcrumbsEl.appendChild(list);
    }

    function renderRouteBreadcrumbs(route) {
        const view = route?.view || 'home';
        if (view === 'home') {
            renderBreadcrumbs([{ title: 'Home', icon: 'home' }]);
        } else if (view === 'inbox') {
            renderBreadcrumbs([
                { title: 'Home', action: 'home', id: 0 },
                { title: 'Inbox', icon: 'inbox' },
            ]);
        } else if (view === 'new') {
            renderBreadcrumbs([
                { title: 'Home', action: 'home', id: 0 },
                { title: 'New page', icon: 'new' },
            ]);
        } else if (view === 'databases') {
            renderBreadcrumbs([
                { title: 'Home', action: 'home', id: 0 },
                { title: 'Databases', icon: 'database' },
            ]);
        } else if (view === 'database') {
            renderBreadcrumbs([
                { title: 'Databases', action: 'databases', id: 0 },
                { title: 'Loading…', icon: 'database' },
            ]);
        } else if (view === 'read' || view === 'edit') {
            renderBreadcrumbs([
                { title: 'Home', action: 'home', id: 0 },
                { title: 'Loading…', icon: 'doc' },
            ]);
        } else {
            renderBreadcrumbs([{ title: 'Home', icon: 'home' }]);
        }
    }

    // --- Home View (Page-like, calm, zero fake data) ---
    let homeUnreadBadgeEl = null;

    function updateHomeUnreadPill() {
        if (!homeUnreadBadgeEl) return;
        if (currentUnread > 0) {
            homeUnreadBadgeEl.textContent = String(currentUnread);
            homeUnreadBadgeEl.hidden = false;
        } else {
            homeUnreadBadgeEl.textContent = '';
            homeUnreadBadgeEl.hidden = true;
        }
    }

    function stopHomeObserver() {
        if (homeSidebarObserver) {
            homeSidebarObserver.disconnect();
            homeSidebarObserver = null;
        }
        if (homeWaitTimer !== null) {
            clearTimeout(homeWaitTimer);
            homeWaitTimer = null;
        }
    }

    function collectHomeDataFromSidebar() {
        return {
            recents: extractNavItems(recentSlot, 'read'),
            favorites: extractNavItems(favoritesSlot, 'read'),
            pages: extractNavItems(treeSlot, 'read'),
            collections: extractNavItems(collectionsSlot, 'database'),
        };
    }

    async function fetchStandalonePages() {
        if (standaloneFetching) return;
        const apiFetch = typeof window !== 'undefined' ? window.wp?.apiFetch : null;
        if (typeof apiFetch !== 'function') {
            standalonePages = [];
            standaloneError = false;
            homeSettled = true;
            if (homeActive) renderHomeSections();
            return;
        }
        standaloneFetching = true;
        standaloneError = false;
        try {
            const response = await apiFetch({
                path: '/wp/v2/pages?per_page=10&orderby=modified&order=desc&_fields=id,title,modified,status',
            });
            if (Array.isArray(response)) {
                standalonePages = response
                    .filter((item) => item && Number.isInteger(Number(item.id)) && Number(item.id) > 0)
                    .map((item) => ({
                        id: Number(item.id),
                        title: decodeHtmlText(doc, item.title?.rendered || '') || 'Untitled',
                        meta: formatShortDate(item.modified),
                        action: 'read',
                    }));
            } else {
                standalonePages = [];
            }
        } catch {
            standalonePages = [];
            standaloneError = true;
        } finally {
            standaloneFetching = false;
            homeSettled = true;
            if (homeActive) renderHomeSections();
        }
    }

    function buildRecentCard(item) {
        return el(doc, 'button', {
            type: 'button',
            className: 'wm-recent-card',
            'data-wm-action': item.action || 'read',
            'data-id': String(item.id),
        }, [
            createIcon(doc, item.action === 'database' ? 'database' : 'doc', 'wm-recent-card-icon'),
            el(doc, 'span', { className: 'wm-recent-card-title', textContent: item.title }),
            item.meta ? el(doc, 'span', { className: 'wm-recent-card-meta', textContent: item.meta }) : null,
        ]);
    }

    function buildPageListRow(item) {
        const iconName = item.action === 'database' ? 'database' : 'doc';
        return el(doc, 'button', {
            type: 'button',
            className: 'wm-home-list-row',
            'data-wm-action': item.action || 'read',
            'data-id': String(item.id),
        }, [
            createIcon(doc, iconName, 'wm-home-list-icon'),
            el(doc, 'span', { className: 'wm-home-list-title', textContent: item.title }),
            item.meta ? el(doc, 'span', { className: 'wm-home-list-meta', textContent: item.meta }) : null,
        ]);
    }

    function renderHomeSections() {
        const sectionsHost = contentEl.querySelector('.wm-home-sections');
        if (!sectionsHost) return;
        sectionsHost.textContent = '';

        const sidebarData = collectHomeDataFromSidebar();
        const hasSidebarContent = (
            sidebarData.recents.length > 0
            || sidebarData.favorites.length > 0
            || sidebarData.pages.length > 0
            || sidebarData.collections.length > 0
        );

        const recents = sidebarData.recents;
        const favorites = sidebarData.favorites;
        const pages = sidebarData.pages.length > 0
            ? sidebarData.pages
            : (Array.isArray(standalonePages) ? standalonePages : []);
        const collections = sidebarData.collections;

        if (!hasSidebarContent && pages.length === 0 && !homeSettled) {
            const skeleton = el(doc, 'section', {
                className: 'wm-home-section',
                'aria-busy': 'true',
                'aria-label': 'Loading workspace pages',
            }, [
                el(doc, 'div', { className: 'wm-home-section-head' }, [
                    createIcon(doc, 'clock', 'wm-section-icon'),
                    el(doc, 'span', { textContent: 'Recently visited' }),
                ]),
                el(doc, 'div', { className: 'wm-skeleton-list' }, [
                    el(doc, 'div', { className: 'wm-skeleton-row' }),
                    el(doc, 'div', { className: 'wm-skeleton-row wm-skeleton-row-short' }),
                    el(doc, 'div', { className: 'wm-skeleton-row wm-skeleton-row-med' }),
                ]),
            ]);
            sectionsHost.appendChild(skeleton);
            return;
        }

        // 1. Recently visited (prefer real recents, or show compact top pages if standalone)
        const recentCardsSource = recents.length > 0 ? recents.slice(0, 6) : [];
        if (recentCardsSource.length > 0) {
            sectionsHost.appendChild(el(doc, 'section', { className: 'wm-home-section' }, [
                el(doc, 'h2', { className: 'wm-home-section-head' }, [
                    createIcon(doc, 'clock', 'wm-section-icon'),
                    el(doc, 'span', { textContent: 'Recently visited' }),
                ]),
                el(doc, 'div', { className: 'wm-recent-grid' }, recentCardsSource.map(buildRecentCard)),
            ]));
        }

        // 2. Favorites (only if real favorites exist)
        if (favorites.length > 0) {
            sectionsHost.appendChild(el(doc, 'section', { className: 'wm-home-section' }, [
                el(doc, 'h2', { className: 'wm-home-section-head' }, [
                    createIcon(doc, 'star', 'wm-section-icon'),
                    el(doc, 'span', { textContent: 'Favorites' }),
                ]),
                el(doc, 'div', { className: 'wm-home-list' }, favorites.slice(0, 8).map(buildPageListRow)),
            ]));
        }

        // 3. Pages (real accessible pages)
        if (pages.length > 0) {
            sectionsHost.appendChild(el(doc, 'section', { className: 'wm-home-section' }, [
                el(doc, 'h2', { className: 'wm-home-section-head' }, [
                    createIcon(doc, 'doc', 'wm-section-icon'),
                    el(doc, 'span', { textContent: recents.length > 0 ? 'Pages' : 'Recent pages' }),
                ]),
                el(doc, 'div', { className: 'wm-home-list' }, pages.slice(0, 12).map(buildPageListRow)),
            ]));
        }

        // 4. Databases (only if real databases exist)
        if (collections.length > 0) {
            sectionsHost.appendChild(el(doc, 'section', { className: 'wm-home-section' }, [
                el(doc, 'h2', { className: 'wm-home-section-head' }, [
                    createIcon(doc, 'database', 'wm-section-icon'),
                    el(doc, 'span', { textContent: 'Databases' }),
                ]),
                el(doc, 'div', { className: 'wm-home-list' }, collections.slice(0, 8).map(buildPageListRow)),
            ]));
        }

        // 5. Honest empty or unavailable state when no real items exist
        if (recentCardsSource.length === 0 && favorites.length === 0 && pages.length === 0 && collections.length === 0) {
            if (standaloneError) {
                const retryBtn = el(doc, 'button', {
                    type: 'button',
                    className: 'wm-home-pill',
                    textContent: 'Try again',
                });
                retryBtn.addEventListener('click', () => {
                    homeSettled = false;
                    renderHomeSections();
                    fetchStandalonePages();
                });

                sectionsHost.appendChild(el(doc, 'section', { className: 'wm-home-empty', role: 'status' }, [
                    createIcon(doc, 'doc', 'wm-home-empty-icon'),
                    el(doc, 'p', {
                        className: 'wm-home-empty-title',
                        textContent: 'Pages could not be loaded right now.',
                    }),
                    el(doc, 'p', {
                        className: 'wm-home-empty-copy',
                        textContent: 'You can try again or switch to WordPress admin from the bottom of the sidebar.',
                    }),
                    retryBtn,
                ]));
            } else {
                const emptyChildren = [
                    createIcon(doc, 'doc', 'wm-home-empty-icon'),
                    el(doc, 'p', {
                        className: 'wm-home-empty-title',
                        textContent: canCreate
                            ? 'No pages in this workspace yet.'
                            : 'No pages are shared with you yet.',
                    }),
                ];

                if (canCreate) {
                    emptyChildren.push(el(doc, 'button', {
                        type: 'button',
                        className: 'wm-home-pill',
                        'data-wm-action': 'new',
                    }, [
                        createIcon(doc, 'new', 'wm-home-pill-icon'),
                        el(doc, 'span', { textContent: 'Create a page' }),
                    ]));
                }

                sectionsHost.appendChild(el(doc, 'section', { className: 'wm-home-empty' }, emptyChildren));
            }
        }
    }

    function renderHomeView() {
        homeActive = true;
        stopHomeObserver();
        toolbarEl.textContent = '';
        contentEl.textContent = '';

        const today = formatTodayDate();
        const kickerText = today ? `${today} · ${siteName}` : siteName;

        homeUnreadBadgeEl = el(doc, 'span', {
            className: 'wm-badge wm-badge-inline',
            hidden: currentUnread <= 0,
            textContent: currentUnread > 0 ? String(currentUnread) : '',
        });

        const quickActions = el(doc, 'div', { className: 'wm-home-actions' }, [
            el(doc, 'button', {
                type: 'button',
                className: 'wm-home-pill',
                'data-wm-action': 'search',
            }, [
                createIcon(doc, 'search', 'wm-home-pill-icon'),
                el(doc, 'span', { textContent: 'Search' }),
                el(doc, 'kbd', { className: 'wm-kbd', textContent: shortcutLabel }),
            ]),
            canCreate
                ? el(doc, 'button', {
                    type: 'button',
                    className: 'wm-home-pill',
                    'data-wm-action': 'new',
                }, [
                    createIcon(doc, 'new', 'wm-home-pill-icon'),
                    el(doc, 'span', { textContent: 'New page' }),
                ])
                : null,
            el(doc, 'button', {
                type: 'button',
                className: 'wm-home-pill',
                'data-wm-action': 'capture',
            }, [
                createIcon(doc, 'capture', 'wm-home-pill-icon'),
                el(doc, 'span', { textContent: 'Quick capture' }),
            ]),
            el(doc, 'button', {
                type: 'button',
                className: 'wm-home-pill',
                'data-wm-action': 'inbox',
            }, [
                createIcon(doc, 'inbox', 'wm-home-pill-icon'),
                el(doc, 'span', { textContent: 'Inbox' }),
                homeUnreadBadgeEl,
            ]),
        ]);

        const homeHeader = el(doc, 'header', { className: 'wm-home-header' }, [
            el(doc, 'p', { className: 'wm-home-kicker', textContent: kickerText }),
            el(doc, 'h1', { className: 'wm-home-greeting', textContent: formatGreeting(userName) }),
            quickActions,
        ]);

        const sectionsHost = el(doc, 'div', { className: 'wm-home-sections' });

        const homeArticle = el(doc, 'article', { className: 'wm-home' }, [
            homeHeader,
            sectionsHost,
        ]);

        contentEl.appendChild(homeArticle);

        const sidebarData = collectHomeDataFromSidebar();
        const hasAnySidebarItem = (
            sidebarData.recents.length > 0
            || sidebarData.favorites.length > 0
            || sidebarData.pages.length > 0
            || sidebarData.collections.length > 0
        );

        if (hasAnySidebarItem) {
            homeSettled = true;
            renderHomeSections();
        } else if (!hasTreeModule) {
            if (standalonePages !== null) {
                homeSettled = true;
                renderHomeSections();
            } else {
                homeSettled = false;
                renderHomeSections();
                fetchStandalonePages();
            }
        } else {
            homeSettled = false;
            renderHomeSections();
            homeWaitTimer = setTimeout(() => {
                homeSettled = true;
                if (homeActive) renderHomeSections();
            }, 900);
        }

        if (typeof MutationObserver !== 'undefined') {
            let queued = false;
            homeSidebarObserver = new MutationObserver(() => {
                if (!homeActive || queued) return;
                queued = true;
                queueMicrotask(() => {
                    queued = false;
                    if (!homeActive) return;
                    const live = collectHomeDataFromSidebar();
                    if (
                        live.recents.length > 0
                        || live.favorites.length > 0
                        || live.pages.length > 0
                        || live.collections.length > 0
                    ) {
                        homeSettled = true;
                        if (homeWaitTimer !== null) {
                            clearTimeout(homeWaitTimer);
                            homeWaitTimer = null;
                        }
                    }
                    renderHomeSections();
                });
            });
            homeSidebarObserver.observe(railScroll, { childList: true, subtree: true });
        }
    }

    // --- Register Home View & Subscribe to App Events ---
    if (typeof app?.register === 'function') {
        app.register('home', async () => {
            renderHomeView();
        });
    }

    const unsubscribers = [];
    if (typeof app?.on === 'function') {
        unsubscribers.push(app.on('route', (route) => {
            const nextView = route?.view || 'home';
            const nextId = Number(route?.id) || 0;
            currentRoute = { view: nextView, id: nextId };
            routeEntityLoaded = false;
            if (nextView !== 'home') {
                homeActive = false;
                stopHomeObserver();
            }
            applyFrameState(nextView, currentUnread);
            renderRouteBreadcrumbs(currentRoute);
        }));

        unsubscribers.push(app.on('rendered', (route) => {
            if (routeEntityLoaded) return;
            const view = route?.view || currentRoute.view;
            if (view === 'read' || view === 'edit') {
                renderBreadcrumbs([
                    { title: 'Home', action: 'home', id: 0 },
                    { title: 'Page', icon: 'doc' },
                ]);
            } else if (view === 'database') {
                renderBreadcrumbs([
                    { title: 'Databases', action: 'databases', id: 0 },
                    { title: 'Database', icon: 'database' },
                ]);
            }
        }));

        unsubscribers.push(app.on('page', (page) => {
            if (!page || typeof page !== 'object') return;
            routeEntityLoaded = true;
            const ancestors = Array.isArray(page.ancestors) ? page.ancestors : [];
            const trail = [];
            for (const anc of ancestors) {
                if (!anc || !Number.isInteger(Number(anc.id)) || Number(anc.id) <= 0) continue;
                trail.push({
                    title: typeof anc.title === 'string' && anc.title.trim() ? anc.title.trim() : 'Untitled',
                    action: 'read',
                    id: Number(anc.id),
                });
            }
            trail.push({
                title: typeof page.title === 'string' && page.title.trim() ? page.title.trim() : 'Untitled',
                icon: trail.length === 0 ? 'doc' : null,
            });
            renderBreadcrumbs(trail);
        }));

        unsubscribers.push(app.on('database', (database) => {
            if (!database || typeof database !== 'object') return;
            routeEntityLoaded = true;
            const title = typeof database.title === 'string' && database.title.trim()
                ? database.title.trim()
                : 'Untitled database';
            renderBreadcrumbs([
                { title: 'Databases', action: 'databases', id: 0 },
                { title, icon: 'database' },
            ]);
        }));

        unsubscribers.push(app.on('unread', (count) => {
            applyFrameState(currentRoute.view, count);
        }));

        unsubscribers.push(app.on('pages-changed', () => {
            if (!homeActive) return;
            if (!hasTreeModule) {
                fetchStandalonePages();
            } else {
                renderHomeSections();
            }
        }));
    }

    // Apply initial active nav state and breadcrumbs immediately.
    applyFrameState(currentRoute.view, currentUnread);
    renderRouteBreadcrumbs(currentRoute);

    // Reveal the workspace shell and hide native wp-admin chrome ONLY after successful mount.
    if (doc.body) {
        doc.body.classList.add('wp-mem-ready');
    }

    return {
        destroy() {
            stopHomeObserver();
            for (const off of unsubscribers) {
                if (typeof off === 'function') off();
            }
        },
    };
}
