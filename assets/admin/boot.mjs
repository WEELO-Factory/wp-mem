// Only load modules installed by the plugin. Each area owns its REST calls and UI.
const areas = ['frame', 'tree', 'document', 'commands', 'responsive', 'databases', 'sharing', 'transfer'];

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
    const actions = new Map();
    const views = new Map();
    const listeners = new Map();
    const guards = new Set();
    let active = null;
    let navigation = 0;
    let noticeTimeout;

    function notice(message, type = 'info') {
        let output = root.querySelector('#wm-notice');
        if (!output) {
            output = doc.createElement('div');
            output.id = 'wm-notice';
            root.append(output);
        }
        win.clearTimeout(noticeTimeout);
        output.setAttribute('role', type === 'error' ? 'alert' : 'status');
        output.textContent = message;
        output.hidden = false;
        noticeTimeout = win.setTimeout(() => { output.hidden = true; }, 7000);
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
            try { Promise.resolve(handler(detail)).catch(report); }
            catch (error) { report(error); }
        }
    }

    async function navigate(next, historyMode) {
        const serial = ++navigation;
        for (const canLeave of guards) {
            if (!await canLeave(next)) {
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
        const content = root.querySelector('#wm-content');
        content.setAttribute('aria-busy', 'true');
        for (const slot of ['#wm-toolbar', '#wm-breadcrumbs']) root.querySelector(slot)?.replaceChildren();
        emit('route', next);
        try {
            await render(next);
            if (serial === navigation) emit('rendered', next);
            return serial === navigation;
        } catch (error) {
            if (serial === navigation) {
                content.textContent = 'This view could not be opened.';
                report(error);
            }
            return false;
        } finally {
            if (serial === navigation) content.removeAttribute('aria-busy');
        }
    }

    const app = {
        root, config, notice, on, emit,
        get route() { return active || parseRoute(win.location.hash); },
        api(path, options = {}) {
            if (!/^\/(?!\/)/.test(path)) throw new TypeError('Expected a workspace REST path.');
            return apiFetch({ ...options, path: '/wp-mem/v1' + path });
        },
        guard(handler) {
            guards.add(handler);
            return () => guards.delete(handler);
        },
        action(name, handler) { actions.set(name, handler); },
        register(view, render) { views.set(view, render); },
        go(view, id = 0) { return navigate(parseRoute(fragment({ view, id })), 'pushState'); },
        start() {
            root.addEventListener('click', async (event) => {
                const trigger = event.target.closest('[data-wm-action]');
                if (!trigger || event.defaultPrevented || trigger.disabled) return;
                if (trigger.tagName === 'A' && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)) return;
                event.preventDefault();
                const action = trigger.dataset.wmAction;
                try {
                    if (actions.has(action)) await actions.get(action)(trigger);
                    else await app.go(action, Number(trigger.dataset.id) || 0);
                } catch (error) { report(error); }
            });
            win.addEventListener('hashchange', () => navigate(parseRoute(win.location.hash)).catch(report));
            return navigate(parseRoute(win.location.hash), 'replaceState');
        },
    };
    return app;
}

export async function boot(root, config, apiFetch) {
    const app = createWorkspace(root, config, apiFetch);
    const failures = [];
    for (const area of areas) {
        if (!config.modules.includes(area)) continue;
        try {
            const module = await import(new URL('../../src/admin/' + area + '.mjs', import.meta.url));
            await module.mount(app);
        } catch (error) {
            if (area === 'frame') throw error;
            failures.push(area);
            console.error('wp-mem could not load ' + area, error);
        }
    }
    if (!root.querySelector('#wm-content')) throw new Error('Missing workspace frame.');
    await app.start();
    if (failures.length) app.notice('Unavailable workspace tools: ' + failures.join(', '), 'error');
    return app;
}

if (typeof window !== 'undefined' && window.wpMemConfig) {
    const root = document.getElementById('wp-mem-root');
    const escape = document.getElementById('wp-mem-switch');
    boot(root, window.wpMemConfig, window.wp.apiFetch).catch((error) => {
        document.body.classList.remove('wp-mem-ready');
        if (escape) root.after(escape);
        root.textContent = 'The workspace could not load. You can still open WordPress admin.';
        console.error(error);
    });
}
