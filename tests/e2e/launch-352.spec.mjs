import { execFileSync } from 'node:child_process';
import { test, expect, fillFreshLogin } from './fixtures.mjs';

async function standaloneLogin(page, username) {
    await page.goto('/wp-login.php');
    await fillFreshLogin(page, username);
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

test('#352 Settings → wp-mem and workspace administration both preserve explicit owner and member preferences', async ({ site, page }) => {
    // Give both owner (admin) and editor explicit personal workspace preferences in Profile (#347).
    await page.goto('/wp-admin/profile.php#wp-mem-account-profile');
    await page.locator('input[name="wp_mem_opening_preference"][value="workspace"]').check();
    await page.locator('#submit').click();
    await expect(page.locator('#message')).toBeVisible();

    const editorPage = await site.login('editor');
    await editorPage.goto('/wp-admin/profile.php#wp-mem-account-profile');
    await editorPage.locator('input[name="wp_mem_opening_preference"][value="workspace"]').check();
    await editorPage.locator('#submit').click();
    await expect(editorPage.locator('#message')).toBeVisible();

    // 1. Change site default to WordPress admin via Workspace Administration -> both explicit workspace choices remain.
    await site.open(page, 'admin');
    await page.getByLabel('Open wp-mem after login').uncheck();
    await page.getByRole('button', { name: 'Save defaults' }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Saved workspace defaults.');

    await page.goto('/wp-admin/profile.php#wp-mem-account-profile');
    await expect(page.locator('input[name="wp_mem_opening_preference"][value="workspace"]')).toBeChecked();

    // 2. Re-save the SAME default (WordPress admin) under Settings → wp-mem -> owner & editor choices MUST stay workspace!
    await page.goto('/wp-admin/options-general.php?page=wp-mem-settings');
    const wpAdminToggle = page.getByLabel('Open wp-mem after login');
    await expect(wpAdminToggle).not.toBeChecked();
    await page.getByRole('button', { name: 'Save Changes' }).click();
    await expect(page.locator('.notice-success, #message')).toContainText('Settings saved.');

    await page.goto('/wp-admin/profile.php#wp-mem-account-profile');
    await expect(page.locator('input[name="wp_mem_opening_preference"][value="workspace"]')).toBeChecked();
    await editorPage.goto('/wp-admin/profile.php#wp-mem-account-profile');
    await expect(editorPage.locator('input[name="wp_mem_opening_preference"][value="workspace"]')).toBeChecked();

    // Ordinary sign-in confirms admin & editor still open workspace, while reader (Site default) opens wp-admin.
    const adminVisitor1 = await site.visitor();
    await standaloneLogin(adminVisitor1, 'admin');
    await expect(adminVisitor1.locator('#wm-sidebar')).toBeVisible();

    const editorVisitor1 = await site.visitor();
    await standaloneLogin(editorVisitor1, 'editor');
    await expect(editorVisitor1.locator('#wm-sidebar')).toBeVisible();

    const readerVisitor1 = await site.visitor();
    await standaloneLogin(readerVisitor1, 'reader');
    await expect(readerVisitor1).toHaveURL(/\/wp-admin\//);

    // 3. Switch owner personal preference to WordPress admin, then save a NEW site default (workspace) under Settings → wp-mem.
    await page.goto('/wp-admin/profile.php#wp-mem-account-profile');
    await page.locator('input[name="wp_mem_opening_preference"][value="native"]').check();
    await page.locator('#submit').click();
    await expect(page.locator('#message')).toBeVisible();

    await page.goto('/wp-admin/options-general.php?page=wp-mem-settings');
    await page.getByLabel('Open wp-mem after login').check();
    await page.getByRole('button', { name: 'Save Changes' }).click();
    await expect(page.locator('.notice-success, #message')).toContainText('Settings saved.');

    // Owner's explicit WordPress admin preference survives; follow the documented Profile link from Settings → wp-mem (#417).
    await page.locator('#wpbody-content').getByRole('link', { name: 'Profile', exact: true }).click();
    await expect(page).toHaveURL(/\/wp-admin\/profile\.php#wp-mem-account-profile$/);
    await expect(page.locator('input[name="wp_mem_opening_preference"][value="native"]')).toBeChecked();

    const adminVisitor2 = await site.visitor();
    await standaloneLogin(adminVisitor2, 'admin');
    await expect(adminVisitor2).toHaveURL(/\/wp-admin\//);

    const readerVisitor2 = await site.visitor();
    await standaloneLogin(readerVisitor2, 'reader');
    await expect(readerVisitor2.locator('#wm-sidebar')).toBeVisible();

    // 4. Opt owner back into Site default via Profile (#417) -> standalone login follows site default again.
    const profileDefaultRadio = page.getByRole('radio', { name: 'Site default (wp-mem workspace)', exact: true });
    await profileDefaultRadio.check();
    await page.getByRole('button', { name: 'Update Profile', exact: true }).click();
    await expect(page.locator('#message')).toBeVisible();
    await expect(profileDefaultRadio).toBeChecked();

    const adminVisitor3 = await site.visitor();
    await standaloneLogin(adminVisitor3, 'admin');
    await expect(adminVisitor3.locator('#wm-sidebar')).toBeVisible();

    // 5. Switch site default back to WordPress admin via Workspace administration; owner follows Site default while editor keeps explicit workspace override (#417).
    await adminVisitor3.locator('#wm-sidebar [data-wm-action="admin"]').click();
    await expect(adminVisitor3.locator('#wm-content h1')).toHaveText('Workspace administration');
    await adminVisitor3.getByLabel('Open wp-mem after login').uncheck();
    await adminVisitor3.getByRole('button', { name: 'Save defaults' }).click();
    await expect(adminVisitor3.locator('.wm-notifications')).toContainText('Saved workspace defaults.');

    await adminVisitor3.locator('#wm-sidebar').getByRole('button', { name: 'Account', exact: true }).click();
    const accountDialog = adminVisitor3.getByRole('dialog', { name: 'Account' });
    await expect(accountDialog.getByRole('radio', { name: 'Site default (WordPress admin)', exact: true })).toBeChecked();
    await accountDialog.locator('form').getByRole('button', { name: 'Close', exact: true }).click();

    const adminVisitor4 = await site.visitor();
    await standaloneLogin(adminVisitor4, 'admin');
    await expect(adminVisitor4).toHaveURL(/\/wp-admin\//);

    const editorVisitor2 = await site.visitor();
    await standaloneLogin(editorVisitor2, 'editor');
    await expect(editorVisitor2.locator('#wm-sidebar')).toBeVisible();

    // 6. Admin bar "Open wp-mem" sets an explicit workspace override; Account dialog opts back into Site default (#417).
    await adminVisitor4.getByRole('button', { name: 'Open wp-mem', exact: true }).click();
    await expect(adminVisitor4.locator('#wm-sidebar')).toBeVisible();
    await adminVisitor4.locator('#wm-sidebar').getByRole('button', { name: 'Account', exact: true }).click();
    const returnDialog = adminVisitor4.getByRole('dialog', { name: 'Account' });
    await expect(returnDialog.getByRole('radio', { name: 'wp-mem workspace', exact: true })).toBeChecked();
    await returnDialog.getByRole('radio', { name: 'Site default (WordPress admin)', exact: true }).check();
    await returnDialog.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect(returnDialog).toContainText('Account settings saved.');

    const adminVisitor5 = await site.visitor();
    await standaloneLogin(adminVisitor5, 'admin');
    await expect(adminVisitor5).toHaveURL(/\/wp-admin\//);
});

test('#352 narrow custom roles see useful administration destinations without extra access', async ({ site, server }) => {
    const seedScript = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REQUEST_URI'] = '/';
        require getcwd() . '/wordpress/wp-load.php';
        $pass = getenv('WP_MEM_E2E_PASSWORD');
        add_role('remove_only_352', 'Remove only 352', ['read' => true, 'delete_users' => true]);
        add_role('settings_only_352', 'Settings only 352', ['read' => true, 'manage_options' => true]);
        add_role('list_only_352', 'List only 352', ['read' => true, 'list_users' => true]);
        foreach ([
            ['removeonly352', 'remove_only_352'],
            ['settingsonly352', 'settings_only_352'],
            ['listonly352', 'list_only_352'],
        ] as [$login, $role]) {
            $id = wp_insert_user([
                'user_login' => $login,
                'user_email' => $login . '@example.test',
                'user_pass'  => $pass,
                'role'       => $role,
            ]);
            if (is_wp_error($id)) {
                fwrite(STDERR, $id->get_error_message());
                exit(1);
            }
        }
    `;
    execFileSync('php', ['-r', seedScript], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: server.state },
        stdio: 'pipe',
    });

    // 1. Remove-only role: Administration opens an explanatory panel (never heading-only) with zero extra access.
    const removeOnly = await site.login('removeonly352');
    await site.open(removeOnly, 'home');
    const adminNav = removeOnly.locator('#wm-sidebar [data-wm-action="admin"]');
    await expect(adminNav).toBeVisible();
    await adminNav.click();
    await expect(removeOnly.locator('#wm-content h1')).toHaveText('Workspace administration');
    const guidance = removeOnly.locator('[data-wm-admin-panel="remove-only-guidance"]');
    await expect(guidance).toBeVisible();
    await expect(guidance).toContainText('list_users');
    await expect(removeOnly.getByLabel('Open wp-mem after login')).toHaveCount(0);
    await expect(removeOnly.getByPlaceholder('Search by name, username or email')).toHaveCount(0);
    await expect(removeOnly.getByRole('button', { name: 'Add member' })).toHaveCount(0);
    // Its Review roles & access link leads to a working screen.
    await guidance.getByRole('button', { name: /Review roles & access/i }).click();
    await expect(removeOnly.locator('#wm-content h1')).toHaveText('Roles & access');

    // Direct admin settings & member list endpoints stay forbidden (403).
    const rNonce = await (await removeOnly.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    expect((await removeOnly.request.get('/?rest_route=/wp-mem/v1/admin/settings', { headers: { 'X-WP-Nonce': rNonce } })).status()).toBe(403);
    expect((await removeOnly.request.get('/?rest_route=/wp-mem/v1/admin/members', { headers: { 'X-WP-Nonce': rNonce } })).status()).toBe(403);

    // 2. Settings-only role: sees Site defaults only, no Members card.
    const settingsOnly = await site.login('settingsonly352');
    await site.open(settingsOnly, 'admin');
    await expect(settingsOnly.getByLabel('Open wp-mem after login')).toBeVisible();
    await expect(settingsOnly.getByPlaceholder('Search by name, username or email')).toHaveCount(0);

    // 3. List-only role: sees Members directory only, no Site defaults and no Add/Remove buttons.
    const listOnly = await site.login('listonly352');
    await site.open(listOnly, 'admin');
    await expect(listOnly.getByPlaceholder('Search by name, username or email')).toBeVisible();
    await expect(listOnly.getByLabel('Open wp-mem after login')).toHaveCount(0);
    await expect(listOnly.getByRole('button', { name: 'Add member' })).toHaveCount(0);
    await expect(listOnly.getByRole('button', { name: 'Remove' })).toHaveCount(0);
});
