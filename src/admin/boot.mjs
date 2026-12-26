import { parseDocumentAnchor } from './document.mjs';

const SAVED_VIEW = /^[a-zA-Z0-9_-]{1,64}$/;
const CALENDAR_MONTH = /^(\d{4})-(0[1-9]|1[0-2])$/;

export function normalizeCalendarMonth(raw) {
    if (typeof raw !== 'string') return '';
    const trimmed = raw.trim();
    const match = CALENDAR_MONTH.exec(trimmed);
    if (!match || Number(match[1]) < 1) return '';
    return trimmed;
}

function parseMonthParam(query) {
    if (!query) return '';
    const params = new URLSearchParams(query);
    return normalizeCalendarMonth(params.get('month') || '');
}

export function normalizeRecordOrigin(raw) {
    if (!raw || typeof raw !== 'object') return null;
    const dbId = Number(raw.dbId);
    if (!Number.isSafeInteger(dbId) || dbId <= 0) return null;
    const savedView = typeof raw.savedView === 'string' && SAVED_VIEW.test(raw.savedView) ? raw.savedView : '';
    const month = normalizeCalendarMonth(raw.month);
    return {
        dbId,
        ...(savedView ? { savedView } : {}),
        ...(month ? { month } : {}),
    };
}

export function parseRoute(hash) {
    const raw = typeof hash === 'string' ? hash : '';
    const qIndex = raw.indexOf('?');
    const path = qIndex >= 0 ? raw.slice(0, qIndex) : raw;
    const query = qIndex >= 0 ? raw.slice(qIndex + 1) : '';

    const database = /^#\/database\/([1-9]\d*)\/([a-zA-Z0-9_-]{1,64})$/.exec(path);
    if (database) {
        const id = Number(database[1]);
        if (!Number.isSafeInteger(id)) return { view: 'home', id: 0 };
        const month = parseMonthParam(query);
        return month
            ? { view: 'database', id, savedView: database[2], month }
            : { view: 'database', id, savedView: database[2] };
    }
    const match = /^#\/([a-z][a-z-]*)(?:\/([1-9]\d*))?$/.exec(path);
    const id = Number(match?.[2] || 0);
    if (!match || !Number.isSafeInteger(id)) return { view: 'home', id: 0 };
    if (match[1] === 'database' && id > 0) {
        const month = parseMonthParam(query);
        return month ? { view: 'database', id, month } : { view: 'database', id };
    }
    if (qIndex >= 0) return { view: 'home', id: 0 };
    return { view: match[1], id };
}

export function normalizeDiscussionTarget(target) {
    if (!target || typeof target !== 'object') return null;
    const raw = target.discussion && typeof target.discussion === 'object' ? target.discussion : target;
    const scope = raw.scope === 'note' ? 'note' : raw.scope === 'comment' ? 'comment' : '';
    if (!scope) return null;
    const normalized = { scope };
    for (const key of ['threadId', 'messageId', 'eventId']) {
        const value = String(raw[key] ?? '').trim();
        if (!value) continue;
        if (scope === 'comment') {
            const match = /^(?:comment-|c-)?([1-9]\d*)$/.exec(value);
            if (!match) return null;
            normalized[key] = match[1];
        } else {
            if (!/^[a-zA-Z0-9_-]{1,64}$/.test(value)) return null;
            normalized[key] = value;
        }
    }
    return normalized.threadId || normalized.messageId || normalized.eventId ? normalized : null;
}

const DISCUSSION_QUERY_KEYS = ['wp_mem_page', 'wp_mem_scope', 'wp_mem_thread', 'wp_mem_message'];

export function parseDiscussionLinkParams(search) {
    if (typeof search !== 'string' || !search) return null;
    const params = new URLSearchParams(search);
    const scope = params.get('wp_mem_scope');
    const threadId = params.get('wp_mem_thread');
    const messageId = params.get('wp_mem_message');
    if (!scope || !threadId) return null;
    const discussion = normalizeDiscussionTarget({
        scope,
        threadId,
        ...(messageId ? { messageId } : {}),
    });
    if (!discussion) return null;
    const rawPage = params.get('wp_mem_page') || '';
    const pageId = /^[1-9]\d*$/.test(rawPage) ? Number(rawPage) : 0;
    return {
        pageId: Number.isSafeInteger(pageId) ? pageId : 0,
        discussion,
    };
}

function stripDiscussionQuery(href, nextHash) {
    try {
        const url = new URL(href);
        for (const key of DISCUSSION_QUERY_KEYS) {
            url.searchParams.delete(key);
        }
        url.hash = nextHash;
        return url.href;
    } catch {
        return nextHash;
    }
}

function fragment({ view, id, savedView = '', month = '' }) {
    const base = '#/' + view + (id ? '/' + id : '');
    if (view !== 'database' || !id) return base;
    const withView = typeof savedView === 'string' && SAVED_VIEW.test(savedView) ? base + '/' + savedView : base;
    const validMonth = normalizeCalendarMonth(month);
    return validMonth ? withView + '?month=' + validMonth : withView;
}

export function createWorkspace(root, config, apiFetch) {
    const doc = root.ownerDocument;
    const win = doc.defaultView;
    const initialPermalink = config.initialId ? win.location.pathname + win.location.search : '';
    const views = new Map();
    const listeners = new Map();
    const guards = new Set();
    let active = null;
    let navigation = 0;

    function resolveLocation() {
        const hash = win.location.hash;
        const origin = normalizeRecordOrigin(win.history?.state?.wpMemOrigin);
        if (
            config.initialId &&
            !hash.startsWith('#/') &&
            win.location.pathname + win.location.search === initialPermalink
        ) {
            const anchor = parseDocumentAnchor(hash);
            return {
                view: 'read',
                id: config.initialId,
                ...(anchor ? { anchor } : {}),
                ...(origin ? { origin } : {}),
            };
        }
        const parsed = parseRoute(hash);
        if ((parsed.view === 'read' || parsed.view === 'edit') && parsed.id > 0 && origin) {
            parsed.origin = origin;
        }
        const linked = parseDiscussionLinkParams(win.location.search || '');
        if (linked) {
            if (parsed.view === 'read' && parsed.id > 0 && (!linked.pageId || linked.pageId === parsed.id)) {
                return { ...parsed, discussion: linked.discussion, _stripDiscussionParams: true };
            }
            if (!hash.startsWith('#/') && linked.pageId > 0) {
                return { view: 'read', id: linked.pageId, discussion: linked.discussion, _stripDiscussionParams: true };
            }
        }
        return parsed;
    }

    function routeHash(route) {
        return route.anchor ? '#' + encodeURIComponent(route.anchor) : fragment(route);
    }

    function routeState(route) {
        return route?.origin ? { wpMemOrigin: route.origin } : null;
    }

    function notice(message, type = 'info', actions = []) {
        emit('notice', { message, type, actions });
    }

    function report(error) {
        notice(error?.message || 'The workspace could not complete that action.', 'error');
    }

    function on(event, handler) {
        if (!listeners.has(event)) listeners.set(event, new Set());
        const group = listeners.get(event);
        group.add(handler);
        return () => group.delete(handler);
    }

    function emit(event, detail) {
        for (const handler of listeners.get(event) || []) {
            try {
                Promise.resolve(handler(detail)).catch(report);
            } catch (error) {
                report(error);
            }
        }
    }

    async function navigate(next, historyMode) {
        const serial = ++navigation;
        for (const canLeave of guards) {
            if (!(await canLeave(next))) {
                if (active && serial === navigation)
                    win.history.replaceState(routeState(active), '', routeHash(active));
                return false;
            }
            if (serial !== navigation) return false;
        }

        const render = views.get(next.view);
        if (!render) {
            notice('This view is unavailable.', 'error');
            if (active) {
                win.history.replaceState(routeState(active), '', routeHash(active));
                return false;
            }
            if (next.view !== 'home') return navigate({ view: 'home', id: 0 }, 'replaceState');
            return false;
        }
        const stripDiscussionParams = Boolean(next._stripDiscussionParams);
        if (stripDiscussionParams) {
            const clean = { ...next };
            delete clean._stripDiscussionParams;
            next = clean;
        }
        if (historyMode && stripDiscussionParams) {
            const target = new URL(stripDiscussionQuery(win.location.href, fragment(next)), win.location.href);
            win.history.replaceState(
                routeState(next),
                '',
                target.origin === win.location.origin ? target.href : fragment(next)
            );
        } else if (
            historyMode &&
            !(historyMode === 'replaceState' && next.anchor) &&
            (fragment(next) !== win.location.hash || Boolean(next.origin))
        ) {
            // Keep the original permalink in browser history. Later views
            // belong to the workspace root, even on a subdirectory install.
            const home = historyMode === 'pushState' && config.initialId && config.workspaceUrl;
            const target = new URL(fragment(next), home || win.location.href);
            win.history[historyMode](
                routeState(next),
                '',
                target.origin === win.location.origin ? target.href : fragment(next)
            );
        }
        active = next;
        emit('route', next);
        try {
            await render(next);
            if (serial === navigation) emit('rendered', next);
            return serial === navigation;
        } catch (error) {
            if (serial === navigation) {
                report(error);
            }
            return false;
        }
    }

    const app = {
        root,
        config,
        notice,
        on,
        emit,
        get route() {
            return active || resolveLocation();
        },
        api(path, options = {}) {
            if (!/^\/(?!\/)/.test(path)) throw new TypeError('Expected a workspace REST path.');
            return apiFetch({ ...options, path: '/wp-mem/v1' + path });
        },
        // Saving a new document assigns an ID without remounting Gutenberg.
        saved(id) {
            const nextId = Number(id);
            if (!Number.isSafeInteger(nextId) || nextId <= 0) return;
            const origin = active?.origin ? normalizeRecordOrigin(active.origin) : null;
            active = { view: 'edit', id: nextId, ...(origin ? { origin } : {}) };
            win.history.replaceState(routeState(active), '', fragment(active));
            emit('saved', active);
            emit('route', active);
        },
        // Update validated database route parameters (e.g. calendar month) in place without remounting.
        syncRoute(patch = {}) {
            if (!active || active.view !== 'database' || !active.id) return;
            const savedView =
                patch.savedView !== undefined
                    ? typeof patch.savedView === 'string' && SAVED_VIEW.test(patch.savedView)
                        ? patch.savedView
                        : ''
                    : active.savedView || '';
            const month =
                patch.month !== undefined ? normalizeCalendarMonth(patch.month) : normalizeCalendarMonth(active.month);
            const next = parseRoute(fragment({ view: 'database', id: active.id, savedView, month }));
            active = next;
            const target = new URL(fragment(next), win.location.href);
            win.history.replaceState(
                routeState(next),
                '',
                target.origin === win.location.origin ? target.href : fragment(next)
            );
        },
        guard(handler) {
            guards.add(handler);
            return () => guards.delete(handler);
        },
        register(view, render) {
            views.set(view, render);
        },
        go(view, id = 0, target, options = {}) {
            const savedView = typeof target === 'string' ? target : target?.savedView;
            const month = typeof target === 'object' && target !== null ? normalizeCalendarMonth(target.month) : '';
            const next = parseRoute(fragment({ view, id, savedView, month }));
            if (next.view === 'read' && next.id > 0) {
                const discussion = normalizeDiscussionTarget(target);
                if (discussion) next.discussion = discussion;
            }
            if ((next.view === 'read' || next.view === 'edit') && next.id > 0) {
                const explicitOrigin =
                    typeof target === 'object' && target !== null && target.origin
                        ? normalizeRecordOrigin(target.origin)
                        : null;
                const carriedOrigin =
                    !explicitOrigin &&
                    active &&
                    (active.view === 'read' || active.view === 'edit') &&
                    active.id === next.id &&
                    active.origin
                        ? normalizeRecordOrigin(active.origin)
                        : null;
                const origin = explicitOrigin || carriedOrigin;
                if (origin) next.origin = origin;
            }
            const mode = next.view === 'database' && options?.replace ? 'replaceState' : 'pushState';
            return navigate(next, mode);
        },
        start() {
            // Back and Forward may cross from a workspace URL to a permalink.
            // Those entries have different paths, so hashchange alone misses them.
            win.addEventListener('popstate', () => navigate(resolveLocation()).catch(report));
            // A permalink opens its document inside the same authenticated app.
            return navigate(resolveLocation(), 'replaceState');
        },
    };
    return app;
}
