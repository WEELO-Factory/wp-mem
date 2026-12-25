import { test as base, expect } from '@playwright/test';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { copyFileSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { createInterface } from 'node:readline';

export { expect };

export async function openAccountMenu(page) {
    await page.locator('#wm-sidebar #wp-mem-account-control').click();
    const menu = page.getByRole('menu', { name: 'Account menu' });
    await expect(menu).toBeVisible();
    return menu;
}

export async function openAccountDialog(page) {
    const menu = await openAccountMenu(page);
    await menu.getByRole('menuitem', { name: 'Account', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Account' });
    await expect(dialog).toBeVisible();
    return dialog;
}

// Core delays focus and preselects the password field after a password
// reset. Wait for the correct field before Playwright types.
export async function fillFreshLogin(page, username, password = process.env.WP_MEM_E2E_PASSWORD) {
    const field = page.locator('#user_login');
    const secret = page.locator('#user_pass');
    await expect((await field.inputValue()) ? secret : field).toBeFocused();
    await field.fill(username);
    await secret.fill(password);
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
