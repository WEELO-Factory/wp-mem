export function parseRoute(hash) {
    const match = /^#\/([a-z][a-z-]*)(?:\/([1-9]\d*))?$/.exec(hash);
    const id = Number(match?.[2] || 0);
    return match && Number.isSafeInteger(id) ? { view: match[1], id } : { view: 'home', id: 0 };
}

function fragment({ view, id }) {
    return '#/' + view + (id ? '/' + id : '');
}

export function createWorkspace(root, config, apiFetch) {
    const doc = root.ownerDocument;
    const win = doc.defaultView;
    const views = new Map();
    const listeners = new Map();
    const guards = new Set();
    let active = null;
    let navigation = 0;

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
                if (active && serial === navigation) win.history.replaceState(null, '', fragment(active));
                return false;
            }
            if (serial !== navigation) return false;
        }

        const render = views.get(next.view);
        if (!render) {
            notice('This view is unavailable.', 'error');
            if (active) {
                win.history.replaceState(null, '', fragment(active));
                return false;
            }
            if (next.view !== 'home') return navigate({ view: 'home', id: 0 }, 'replaceState');
            return false;
        }
        if (historyMode && fragment(next) !== win.location.hash) {
            win.history[historyMode](null, '', fragment(next));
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
            return active || parseRoute(win.location.hash);
        },
        api(path, options = {}) {
            if (!/^\/(?!\/)/.test(path)) throw new TypeError('Expected a workspace REST path.');
            return apiFetch({ ...options, path: '/wp-mem/v1' + path });
        },
        // Saving a new document assigns an ID without remounting Gutenberg.
        saved(id) {
            active = { view: 'edit', id };
            win.history.replaceState(null, '', fragment(active));
        },
        guard(handler) {
            guards.add(handler);
            return () => guards.delete(handler);
        },
        register(view, render) {
            views.set(view, render);
        },
        go(view, id = 0, savedView) {
            const next = parseRoute(fragment({ view, id }));
            if (next.view === 'database' && savedView) next.savedView = savedView;
            return navigate(next, 'pushState');
        },
        start() {
            win.addEventListener('hashchange', () => navigate(parseRoute(win.location.hash)).catch(report));
            return navigate(parseRoute(win.location.hash), 'replaceState');
        },
    };
    return app;
}
