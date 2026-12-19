import { test, expect } from './fixtures.mjs';

async function standaloneLogin(page, username) {
    await page.goto('/wp-login.php');
    await page.fill('#user_login', username);
    await page.fill('#user_pass', process.env.WP_MEM_E2E_PASSWORD);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.click('#wp-submit'),
    ]);
}

test('#352 owner changes site defaults and preserves personal overrides on standalone login', async ({ site, page }) => {
    // Establish a personal workspace override for editor via the real two-way switch,
    // while leaving reader with no personal override.
    const editorSetup = await site.login('editor');
    await site.open(editorSetup, 'home');
    await editorSetup.locator('[data-wm-switch="native"]').click();
    await expect(editorSetup).toHaveURL(/\/wp-admin\/index\.php/);
    await editorSetup.locator('[data-wm-switch="workspace"]').click();
    await expect(editorSetup.locator('#wm-sidebar')).toBeVisible();

    // Owner opens Workspace administration and changes default opening mode + site title.
    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="admin"]').click();
    await expect(page.locator('#wm-content h1')).toHaveText('Workspace administration');

    const toggle = page.getByLabel('Open wp-mem after login');
    await expect(toggle).toBeChecked();
    await expect(page.getByRole('link', { name: 'Settings → General' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Settings → wp-mem' })).toBeVisible();

    await toggle.uncheck();
    await page.getByLabel('Site title').fill('Team Launch Workspace');
    await page.getByRole('button', { name: 'Save defaults' }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Saved workspace defaults.');

    // Reload and verify persisted defaults in UI.
    await page.reload();
    await expect(page.locator('#wm-content h1')).toHaveText('Workspace administration');
    await expect(page.getByLabel('Open wp-mem after login')).not.toBeChecked();
    await expect(page.getByLabel('Site title')).toHaveValue('Team Launch Workspace');

    // Reader has no personal override -> standalone login opens native wp-admin.
    const readerVisitor = await site.visitor();
    await standaloneLogin(readerVisitor, 'reader');
    await expect(readerVisitor).toHaveURL(/\/wp-admin\//);

    // Editor has a personal workspace override -> standalone login still opens wp-mem.
    const editorVisitor = await site.visitor();
    await standaloneLogin(editorVisitor, 'editor');
    await expect(editorVisitor.locator('#wm-sidebar')).toBeVisible();
});

test('#352 owner adds, finds and safely removes a fixture member from workspace administration', async ({ site, page }) => {
    await site.open(page, 'admin');
    await expect(page.locator('#wm-content h1')).toHaveText('Workspace administration');
    await expect(page.getByRole('link', { name: 'WordPress Users' })).toBeVisible();

    await page.getByRole('button', { name: 'Add member' }).click();
    const modal = page.locator('.components-modal__frame');
    await expect(modal).toBeVisible();
    await modal.getByLabel('Username', { exact: true }).fill('fixturemember352');
    await modal.getByLabel('Email', { exact: true }).fill('fixturemember352@example.test');
    await modal.getByLabel('Display name (optional)', { exact: true }).fill('Fixture Member 352');
    await modal.getByRole('button', { name: 'Add member' }).click();
    await expect(modal).toBeHidden();
    await expect(page.locator('.wm-notifications')).toContainText('Added member');

    // Welcome email was dispatched through WordPress core without exposing credentials in UI.
    expect(site.mail().some((entry) => String(entry.to).includes('fixturemember352@example.test'))).toBe(true);

    // Search finds the fixture member, including after a full reload.
    await page.reload();
    await expect(page.locator('#wm-content h1')).toHaveText('Workspace administration');
    await page.getByPlaceholder('Search by name, username or email').fill('fixturemember352');
    const row = page.locator('[data-member-login="fixturemember352"]');
    await expect(row).toBeVisible();
    await expect(row).toContainText('Fixture Member 352');
    await expect(row).toContainText('Subscriber');

    // Remove the fixture member and confirm it stays gone after reload.
    await row.getByRole('button', { name: 'Remove' }).click();
    const confirmModal = page.locator('.components-modal__frame');
    await expect(confirmModal).toContainText('Remove Fixture Member 352');
    await confirmModal.getByRole('button', { name: 'Remove member' }).click();
    await expect(confirmModal).toBeHidden();
    await expect(page.locator('.wm-notifications')).toContainText('Removed member');

    await page.reload();
    await page.getByPlaceholder('Search by name, username or email').fill('fixturemember352');
    await expect(page.locator('#wm-content')).toContainText('No members match the current filter.');
});

test('#352 ordinary member cannot see admin controls or invoke admin REST and ability endpoints', async ({ site, page }) => {
    const reader = await site.login('reader');
    await site.open(reader, 'home');
    await expect(reader.locator('#wm-sidebar [data-wm-action="admin"]')).toHaveCount(0);

    // Direct navigation to #/admin shows permission error and no admin controls.
    await site.open(reader, 'admin');
    await expect(reader.locator('#wm-content .components-notice.is-error')).toContainText(/permission/i);
    await expect(reader.getByLabel('Open wp-mem after login')).toHaveCount(0);
    await expect(reader.getByRole('button', { name: 'Add member' })).toHaveCount(0);

    // Direct REST and WordPress Abilities REST calls as ordinary member are denied (403).
    const nonceRes = await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    await expect(nonceRes).toBeOK();
    const readerNonce = await nonceRes.text();
    const headers = { 'X-WP-Nonce': readerNonce };

    for (const check of [
        ['GET', '/?rest_route=/wp-mem/v1/admin/settings'],
        ['POST', '/?rest_route=/wp-mem/v1/admin/settings', { defaultMode: 'native', siteTitle: 'Hijacked' }],
        ['GET', '/?rest_route=/wp-mem/v1/admin/members'],
        ['POST', '/?rest_route=/wp-mem/v1/admin/members', { login: 'unauth352', email: 'unauth352@example.test' }],
        ['GET', '/?rest_route=/wp-abilities/v1/abilities/wp-mem/get-workspace-settings/run'],
        ['POST', '/?rest_route=/wp-abilities/v1/abilities/wp-mem/update-workspace-settings/run', { input: { defaultMode: 'native' } }],
        ['GET', '/?rest_route=/wp-abilities/v1/abilities/wp-mem/list-workspace-members/run'],
    ]) {
        const [method, url, data] = check;
        const response = await reader.request.fetch(url, { method, headers, ...(data ? { data } : {}) });
        expect(response.status(), `${method} ${url} should deny ordinary member`).toBe(403);
    }

    // Reopen as owner and verify Abilities discovery across pages + unchanged settings state.
    const names = [];
    for (let p = 1; p <= 2; p += 1) {
        const batch = await site.api('GET', '/wp-abilities/v1/abilities', { category: 'wp-mem', per_page: 100, page: p });
        names.push(...batch.map((item) => item.name));
    }
    for (const slug of [
        'wp-mem/get-workspace-settings',
        'wp-mem/update-workspace-settings',
        'wp-mem/list-workspace-members',
        'wp-mem/add-workspace-member',
        'wp-mem/remove-workspace-member',
    ]) {
        expect(names).toContain(slug);
    }

    await site.open(page, 'admin');
    await expect(page.getByLabel('Open wp-mem after login')).toBeChecked();
    await expect(page.getByLabel('Site title')).toHaveValue('Test workspace');
});
