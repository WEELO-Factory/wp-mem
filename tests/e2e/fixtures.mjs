import { test as base, expect } from '@playwright/test';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { copyFileSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { createInterface } from 'node:readline';

export { expect };

export async function emitWorkspaceEvent(page, name, detail) {
    await page.evaluate(({ name, detail }) => {
        const root = document.getElementById('wp-mem-root');
        const fiberKey = Object.keys(root || {}).find(
            (key) => key.startsWith('__reactContainer') || key.startsWith('__reactFiber'),
        );
        const seen = new Set();
        const stack = fiberKey ? [root[fiberKey]] : [];
        while (stack.length) {
            const node = stack.pop();
            if (!node || seen.has(node)) continue;
            seen.add(node);
            const app = node.memoizedProps?.value?.app;
            if (app && typeof app.emit === 'function') {
                window.wp.element.flushSync(() => app.emit(name, detail));
                return;
            }
            if (node.child) stack.push(node.child);
            if (node.sibling) stack.push(node.sibling);
        }
        throw new Error('Workspace event handler not found for ' + name);
    }, { name, detail });
}

// Core Modal and Command Palette can become visible a frame before
// useFocusOnMount() moves focus inside the dialog. Wait for focus to enter
// before returning so immediate keyboard input or Escape is deterministic.
export async function openAndFocusDialog(page, trigger, { name, exact, focus } = {}) {
    await trigger();
    const dialog = name === undefined ? page.getByRole('dialog') : page.getByRole('dialog', { name, exact });
    await expect(dialog).toBeVisible();
    if (focus) {
        await expect(typeof focus === 'function' ? focus(dialog) : focus).toBeFocused();
    } else {
        await expect(dialog.and(page.locator(':focus-within'))).toBeVisible();
    }
    return dialog;
}

export async function openAccountMenu(page) {
    await page.locator('#wm-sidebar #wp-mem-account-control').click();
    const menu = page.getByRole('menu', { name: 'Account menu' });
    await expect(menu).toBeVisible();
    return menu;
}

export async function openAccountDialog(page) {
    const menu = await openAccountMenu(page);
    return openAndFocusDialog(
        page,
        () => menu.getByRole('menuitem', { name: 'Account', exact: true }).click(),
        { name: 'Account' }
    );
}

// Core delays wp_attempt_focus() and focuses #user_pass (clearing it) whenever
// #user_login is already populated (failed retries and post-reset screens).
// Wait for the active target field before Playwright types.
export async function fillFreshLogin(page, username, password = process.env.WP_MEM_E2E_PASSWORD) {
    const field = page.locator('#user_login');
    const secret = page.locator('#user_pass');
    await expect((await field.inputValue()) ? secret : field).toBeFocused();
    await field.fill(username);
    await secret.fill(password);
}

// Core also delays wp_attempt_focus() on wp-login.php?action=lostpassword,
// which renders #user_login without a password field.
export async function fillLostPassword(page, login) {
    const field = page.locator('#user_login');
    await expect(field).toBeFocused();
    await field.fill(login);
}

// On wp-login.php?action=rp/resetpass, core's user-profile.js invokes
// generatePassword() twice on DOM ready (from bindPass1() via data-reveal="1"
// and from the synthetic .wp-generate-pw click), spawning two 50ms polling
// loops while zxcvbn loads asynchronously and fetching a second password via
// admin-ajax.php (action=generate-password). Because .wp-pwd keeps .is-open,
// the second loop unconditionally overwrites #pass1 even after Playwright
// fills it. Wait for zxcvbn, the AJAX request, and any pending 50ms timer to
// finish before filling #pass1.
export async function fillResetPassword(page, password) {
    const form = page.locator('#resetpassform');
    const pass1 = form.locator('#pass1');
    const pass2 = form.locator('#pass2');
    await expect(form).toBeVisible();
    await expect(form.locator('.wp-pwd.is-open')).toBeVisible();
    await expect(pass1).toHaveAttribute('type', 'text');
    await expect(pass1).not.toHaveValue('');
    await page.waitForFunction(
        () => typeof window.zxcvbn === 'function' && (!window.jQuery || window.jQuery.active === 0)
    );
    await page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 75)));
    await pass1.fill(password);
    await expect(pass1).toHaveValue(password);
    if (await pass2.isVisible()) {
        await pass2.fill(password);
    }
}

// Wait for Gutenberg to confirm a successful write before leaving the editor.
// A disabled Save button alone also occurs while WordPress is still saving.
export async function saveEditor(page) {
    const button = page.locator('button.editor-post-publish-button, button.editor-post-save-draft').first();
    await expect(button).toBeEnabled();
    await button.click();
    const confirmation = page.locator('.components-snackbar').filter({ hasText: /updated|saved|published/i });
    await expect(confirmation.first()).toBeVisible();
}

// biome-ignore lint/correctness/noEmptyPattern: Playwright fixture functions must use object destructuring even when no fixtures are needed
async function serve({}, use, info) {
    const root = process.env.WP_MEM_E2E_ROOT;
    const state = mkdtempSync(join(root, 'test-'));
    copyFileSync(join(root, 'site.sqlite'), join(state, 'site.sqlite'));
    const php = spawn('php', ['-d', 'sendmail_path=/usr/bin/false', '-S', '127.0.0.1:0', '-t', 'wordpress'], {
        cwd: root,
        env: { ...process.env, WP_MEM_E2E_STATE: state },
        stdio: ['ignore', 'ignore', 'pipe'],
    });
    const closed = once(php, 'close');
    const log = [];
    const lines = createInterface({ input: php.stderr });
    lines.on('line', (line) => log.push(line));
    try {
        const [banner] = await Promise.race([once(lines, 'line'), closed]);
        const url = String(banner).match(/http:\/\/127\.0\.0\.1:\d+/)?.[0];
        if (!url) throw new Error('PHP server failed to start: ' + log.join('\n'));
        await use({
            url,
            state,
            emulateWordPressCom: () => writeFileSync(join(state, 'wordpress.com'), ''),
            splitPageCreateCapability: () => writeFileSync(join(state, 'split-page-create'), ''),
            denySelfEdit: () => writeFileSync(join(state, 'deny-self-edit'), ''),
            enableClassicEditor: () => writeFileSync(join(state, 'classic-editor'), ''),
        });
    } finally {
        php.kill();
        await closed;
        if (info.status !== info.expectedStatus) {
            await info.attach('php.log', { body: log.join('\n'), contentType: 'text/plain' });
        }
        rmSync(state, { recursive: true, force: true });
    }
}

async function signIn(context, user) {
    const response = await context.request.post('/wp-login.php', {
        form: { log: user, pwd: process.env.WP_MEM_E2E_PASSWORD },
        maxRedirects: 0,
    });
    expect(response.status(), 'WordPress login for ' + user).toBe(302);
}

export const test = base.extend({
    server: serve,
    baseURL: async ({ server }, use) => use(server.url),
    context: async ({ context }, use) => {
        await signIn(context, 'admin');
        await use(context);
    },
    site: async ({ browser, context, server }, use) => {
        const sessions = [];
        const mailbox = join(server.state, 'mail.jsonl');
        const nonceResponse = await context.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
        await expect(nonceResponse).toBeOK();
        const nonce = await nonceResponse.text();

        async function newPage(user) {
            const session = await browser.newContext({ baseURL: server.url });
            sessions.push(session);
            if (user) await signIn(session, user);
            return session.newPage();
        }

        async function api(method, path, data = {}) {
            const [route, query] = path.split('?');
            const params = { rest_route: route, ...Object.fromEntries(new URLSearchParams(query)) };
            const response = await context.request.fetch('/', {
                method,
                headers: { 'X-WP-Nonce': nonce },
                ...(method === 'GET' ? { params: { ...params, ...data } } : { params, data }),
            });
            if (!response.ok()) throw new Error(method + ' ' + path + ': ' + (await response.text()).slice(0, 1000));
            return response.json();
        }
        const post = (path, data) => api('POST', path, data);
        try {
            await use({
                api, post,
                async createPage(title, content = '', extra = {}) {
                    const data = { title, content, status: 'publish', ...extra };
                    if (data.status === 'publish') {
                        // Public fixtures deliberately opt in on private-by-default sites.
                        data.meta = { _wp_mem_explicit_public: true, ...extra.meta };
                    }
                    const result = await post('/wp/v2/pages', data);
                    expect(result.status, 'Fixture visibility for ' + title).toBe(data.status);
                    return result.id;
                },
                login: newPage,
                visitor: () => newPage(),
                async open(page, route = 'home') {
                    // Reopening the same hash can otherwise reuse unsaved UI state.
                    const path = '/wp-admin/admin.php?page=wp-mem#/' + route;
                    if (page.url() === server.url + path) await page.reload();
                    else await page.goto(path);
                    await expect(page.locator('#wm-sidebar')).toBeVisible();
                    // The shell mounts before the permission-checked document arrives.
                    if (route.startsWith('read/')) {
                        const result = page.locator('#wm-content > article, #wm-content .components-notice.is-error');
                        await expect(result).toBeVisible();
                    }
                },
                async editor(page, id) {
                    await page.goto('/wp-admin/post.php?post=' + id + '&action=edit');
                    const canvas = page.frameLocator('iframe[name="editor-canvas"]');
                    await expect(canvas.locator('.block-editor-block-list__layout.is-root-container')).toBeVisible();
                    return canvas;
                },
                mail() {
                    if (!existsSync(mailbox)) return [];
                    return readFileSync(mailbox, 'utf8').trim().split('\n').map(line => JSON.parse(line));
                },
            });
        } finally {
            await Promise.all(sessions.map(session => session.close()));
        }
    },
});
