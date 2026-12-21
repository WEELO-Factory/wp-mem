import { parseDocumentAnchor } from './document.mjs';

const SAVED_VIEW = /^[a-zA-Z0-9_-]{1,64}$/;

export function parseRoute(hash) {
    const database = /^#\/database\/([1-9]\d*)\/([a-zA-Z0-9_-]{1,64})$/.exec(hash);
    if (database) {
        const id = Number(database[1]);
        return Number.isSafeInteger(id)
            ? { view: 'database', id, savedView: database[2] }
            : { view: 'home', id: 0 };
    }
    const match = /^#\/([a-z][a-z-]*)(?:\/([1-9]\d*))?$/.exec(hash);
    const id = Number(match?.[2] || 0);
    return match && Number.isSafeInteger(id) ? { view: match[1], id } : { view: 'home', id: 0 };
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

function fragment({ view, id, savedView }) {
    const base = '#/' + view + (id ? '/' + id : '');
    return view === 'database' && id && typeof savedView === 'string' && SAVED_VIEW.test(savedView)
        ? base + '/' + savedView
        : base;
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
        if (
            config.initialId &&
            !hash.startsWith('#/') &&
            win.location.pathname + win.location.search === initialPermalink
        ) {
            const anchor = parseDocumentAnchor(hash);
            return anchor ? { view: 'read', id: config.initialId, anchor } : { view: 'read', id: config.initialId };
        }
        const parsed = parseRoute(hash);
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
                if (active && serial === navigation) win.history.replaceState(null, '', routeHash(active));
                return false;
            }
            if (serial !== navigation) return false;
        }

        const render = views.get(next.view);
        if (!render) {
            notice('This view is unavailable.', 'error');
            if (active) {
                win.history.replaceState(null, '', routeHash(active));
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
                null,
                '',
                target.origin === win.location.origin ? target.href : fragment(next)
            );
        } else if (historyMode && !(historyMode === 'replaceState' && next.anchor) && fragment(next) !== win.location.hash) {
            // Keep the original permalink in browser history. Later views
            // belong to the workspace root, even on a subdirectory install.
            const home = historyMode === 'pushState' && config.initialId && config.workspaceUrl;
            const target = new URL(fragment(next), home || win.location.href);
            win.history[historyMode](
                null,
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
            active = { view: 'edit', id: nextId };
            win.history.replaceState(null, '', fragment(active));
            emit('saved', active);
            emit('route', active);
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
            const next = parseRoute(fragment({ view, id, savedView }));
            if (next.view === 'read' && next.id > 0) {
                const discussion = normalizeDiscussionTarget(target);
                if (discussion) next.discussion = discussion;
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
