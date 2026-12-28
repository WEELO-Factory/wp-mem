import { createContext, useContext, useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { Button, Flex, Modal, Notice, Spinner } from '@wordpress/components';

/** @type {import('react').Context<Record<string, any> | null>} */
export const Workspace = createContext(null);
/** @returns {Record<string, any>} */
export const useWorkspace = () => useContext(Workspace);

// Subscribe once. Always call the handler from the last committed render.
export function useEvent(name, fn) {
    const { app } = useWorkspace();
    const latest = useRef(fn);
    useLayoutEffect(() => {
        latest.current = fn;
    });
    useLayoutEffect(() => app.on(name, (...args) => latest.current(...args)), [app, name]);
}

/**
 * @typedef {{
 *   path?: unknown,
 *   refresh?: number,
 *   serial?: number,
 *   data?: Record<string, any>,
 *   error?: { message?: string, code?: string, data?: { errors?: Record<string, unknown> } },
 *   pending: boolean,
 *   retry: () => void,
 *   update: (change: (data: any) => any) => void,
 * }} WpMemResource
 */

/**
 * @param {unknown} path
 * @param {unknown} [refresh]
 * @param {number} [delay]
 * @param {boolean} [keepPrevious]
 * @returns {WpMemResource}
 */
export function useResource(path, refresh = 0, delay = 0, keepPrevious = false) {
    return useRequest(useWorkspace().app, path, refresh, delay, keepPrevious);
}

// Command loaders run under the WordPress command palette's own React root.
/**
 * @param {Record<string, any>} app
 * @param {unknown} path
 * @param {unknown} [refresh]
 * @param {number} [delay]
 * @param {boolean} [keepPrevious]
 * @returns {WpMemResource}
 */
export function useRequest(app, path, refresh = 0, delay = 0, keepPrevious = false) {
    const [state, set] = useState(
        /** @type {{ path?: unknown, refresh?: unknown, serial?: number, data?: Record<string, any>, error?: { message?: string, code?: string, data?: { errors?: Record<string, unknown> } } }} */ (
            {}
        )
    );
    const [serial, reload] = useState(0);
    useEffect(() => {
        if (!path) {
            set((previous) => (previous.path || previous.data || previous.error ? {} : previous));
            return;
        }
        const controller = new AbortController();
        const { signal } = controller;
        // A memoized loader lets read-only queries carry private inputs in a request body.
        const read = () =>
            (typeof path === 'function' ? path(signal) : app.api(path, { signal })).then(
                (data) => {
                    if (!signal.aborted) set({ path, refresh, serial, data });
                },
                (error) => {
                    if (!signal.aborted) set({ path, refresh, serial, error });
                }
            );
        let timer;
        if (delay) timer = setTimeout(read, delay);
        else read();
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [app, path, refresh, serial, delay]);
    return /** @type {WpMemResource} */ ({
        ...((state.path === path || keepPrevious) && path ? state : {}),
        pending: !path || state.path !== path || state.refresh !== refresh || state.serial !== serial,
        retry: () => {
            set({});
            reload((n) => n + 1);
        },
        update: (change) => set((previous) => ({ path, refresh, serial, data: change(previous.data) })),
    });
}

export function Loading({ resource }) {
    return resource.error ? (
        <Notice status="error" isDismissible={false} actions={[{ label: 'Retry', onClick: resource.retry }]}>
            {resource.error.message || 'Could not load this content.'}
        </Notice>
    ) : (
        <Spinner />
    );
}

export function post(app, path, data = {}) {
    return app.api(path, { method: 'POST', data });
}

export function query(path, params) {
    const values = Object.entries(params).filter(([, v]) => v !== '' && v != null);
    return path + (values.length ? '?' + new URLSearchParams(values) : '');
}

export function useSubmit() {
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const pending = useRef(false);
    const run = async (action) => {
        if (pending.current) return;
        pending.current = true;
        setBusy(true);
        setError(null);
        try {
            return await action();
        } catch (e) {
            const fieldErrors =
                e?.data?.errors && typeof e.data.errors === 'object'
                    ? Object.values(e.data.errors).filter(Boolean).join(' ')
                    : '';
            setError(fieldErrors || e.message || 'The change could not be saved.');
        } finally {
            pending.current = false;
            setBusy(false);
        }
    };
    return { run, busy, error };
}

// Keep the form mounted on errors so people can correct and retry their input.
/**
 * @param {{ title: any, children?: any, submit: any, close: any, save: any, disabled?: any, destructive?: any, size?: any }} props
 */
export function FormDialog({ title, children, submit, close, save, disabled, destructive, size }) {
    const { run, busy, error } = useSubmit();
    return (
        <Modal
            title={title}
            size={size}
            onRequestClose={() => !busy && close()}
            isDismissible={!busy}
            shouldCloseOnClickOutside={false}
        >
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!disabled) run(save);
                }}
            >
                <Flex direction="column" expanded={false} justify="flex-start" gap={4} align="stretch">
                    {children}
                    {error && (
                        <Notice status="error" isDismissible={false}>
                            {error}
                        </Notice>
                    )}
                    <Flex justify="flex-end">
                        <Button
                            variant="tertiary"
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={close}
                            disabled={busy}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            isDestructive={destructive}
                            variant="primary"
                            disabled={busy || disabled}
                            isBusy={busy}
                        >
                            {submit}
                        </Button>
                    </Flex>
                </Flex>
            </form>
        </Modal>
    );
}
