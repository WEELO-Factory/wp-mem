import { execFileSync } from 'node:child_process';
import { test, expect, openAccountDialog } from './fixtures.mjs';

function paragraphBlock(text) {
    return `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
}

function runWpPhp(server, code, args = []) {
    const wrapped = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/';
        require 'wordpress/wp-load.php';
        ${code}
    `;
    return execFileSync('php', ['-d', 'sendmail_path=/usr/bin/false', '-r', wrapped, ...args], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: server.state },
        encoding: 'utf8',
    }).trim();
}

test('#535 a new child page in the embedded editor keeps the configured parent', async ({ page, site }) => {
    const parentId = await site.createPage('Rule parent 535', paragraphBlock('Parent.'));
    await site.open(page, `read/${parentId}`);
    await page.locator('#wm-page-actions').getByRole('button', { name: 'New subpage', exact: true }).click();
    const editor = page.frameLocator('iframe.wm-editor');
    const canvas = editor.frameLocator('iframe[name="editor-canvas"]');
    await expect(canvas.getByRole('textbox', { name: 'Add title' })).toBeVisible({ timeout: 20_000 });
    const parent = await editor.locator('body').evaluate(() => window.wp?.data?.select('core/editor')?.getEditedPostAttribute('parent'));
    expect(Number(parent)).toBe(parentId);
});

test('#535 Tab from the last table cell leaves the table', async ({ page, site }) => {
    const id = await site.createPage('Rule table 535', paragraphBlock('Table host.'));
    const canvas = await site.editor(page, id);
    await page.getByRole('button', { name: 'Block Inserter', exact: true }).click();
    await page.getByRole('searchbox', { name: /Search/i }).first().fill('Table');
    await page.locator('button.editor-block-list-item-table').click();
    await canvas.getByRole('button', { name: 'Create Table' }).click();
    const cells = canvas.locator('figure.wp-block-table td, figure.wp-block-table th');
    await cells.last().click();
    await page.keyboard.press('Tab');
    await expect(cells.last()).not.toBeFocused();
});

test('#535 checklist editing keeps a caret in the item after focus', async ({ page, site }) => {
    const id = await site.createPage('Rule checklist 535', paragraphBlock('Checklist host.'));
    const canvas = await site.editor(page, id);
    await page.getByRole('button', { name: 'Block Inserter', exact: true }).click();
    await page.getByRole('searchbox', { name: 'Search' }).fill('Checklist');
    await page.getByRole('listbox', { name: 'Blocks' }).getByRole('option', { name: /Checklist/ }).first().click();
    const text = canvas.locator('.wp-mem-checklist__text').first();
    await text.click();
    await page.keyboard.type('Caret stays here');
    await expect(text).toContainText('Caret stays here');
});

test('#535 the account dialog stays open after the account menu closes', async ({ page, site }) => {
    await site.open(page, 'home');
    const dialog = await openAccountDialog(page);
    await expect(dialog).toBeVisible();
    await expect(page.getByRole('menu', { name: 'Account menu' })).toHaveCount(0);
    await expect(dialog.getByLabel('Display name')).toBeVisible();
});

test('#535 a signed-in reader cannot open a password-protected database', async ({ site, server }) => {
    const created = await site.post('/wp-mem/v1/databases', { title: 'Locked ledger 535', visibility: 'workspace' });
    const dbId = created.database.id;
    runWpPhp(
        server,
        `
        wp_set_current_user(1);
        wp_update_post(['ID' => (int) $argv[1], 'post_password' => 'secret-535']);
        echo (string) get_post((int) $argv[1])->post_password;
        `,
        [String(dbId)],
    );
    const reader = await site.login('reader');
    const response = await reader.request.get(`/?rest_route=/wp-mem/v1/databases/${dbId}`);
    expect([401, 403, 404]).toContain(response.status());
    expect(await response.text()).not.toContain('Locked ledger 535');
});

test('#535 a visitor cannot read a private attachment permalink title', async ({ page, site }) => {
    const pageId = await site.createPage('Private media host 535', paragraphBlock('Host.'), {
        status: 'private',
        meta: { _wp_mem_explicit_public: false },
    });
    await site.open(page, 'home');
    const uploaded = await page.evaluate(async (parentId) => {
        const form = new FormData();
        form.append('file', new File(['secret-bytes'], 'secret-535.txt', { type: 'text/plain' }));
        form.append('post', String(parentId));
        return window.wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body: form });
    }, pageId);
    const visitor = await site.visitor();
    const response = await visitor.request.get(`/?attachment_id=${uploaded.id}`);
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(await response.text()).not.toContain('secret-535');
});

test('#535 roles/me returns the signed-in user without a member directory', async ({ page, site }) => {
    await site.open(page, 'home');
    const payload = await site.api('GET', '/wp-mem/v1/roles/me');
    expect(payload.user).toBeTruthy();
    expect(payload.members).toBeUndefined();
    expect(payload.ownerCount).toBeUndefined();
    expect(JSON.stringify(payload)).not.toContain('reader@example.test');
});

test('#535 useEvent retries with the handler from the latest render', async ({ page, site }) => {
    const id = await site.createPage('Rule event 535', paragraphBlock('First body.'));
    await site.open(page, `read/${id}`);
    await expect(page.locator('#wm-content')).toContainText('First body.');
    await site.post(`/wp/v2/pages/${id}`, { content: paragraphBlock('Second body.') });
    const emitted = await page.evaluate(() => {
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
                app.emit('document-changed');
                return true;
            }
            if (node.child) stack.push(node.child);
            if (node.sibling) stack.push(node.sibling);
        }
        return false;
    });
    expect(emitted).toBe(true);
    await expect(page.locator('#wm-content')).toContainText('Second body.');
});
