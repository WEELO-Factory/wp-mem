import { execFileSync } from 'node:child_process';
import { test, expect, fillFreshLogin, openAccountMenu, openAccountDialog } from './fixtures.mjs';

async function standaloneLogin(site, username) {
    const page = await site.visitor();
    await page.goto('/wp-login.php');
    await fillFreshLogin(page, username);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.click('#wp-submit'),
    ]);
    return page;
}

async function setProfilePreference(page, mode) {
    await page.goto('/wp-admin/profile.php#wp-mem-account-profile');
    const preference = page.locator(`input[name="wp_mem_opening_preference"][value="${mode}"]`);
    await preference.check();
    await page.getByRole('button', { name: 'Update Profile', exact: true }).click();
    await expect(page.locator('#message')).toBeVisible();
    await expect(preference).toBeChecked();
}

test('#352 Settings → wp-mem and workspace administration both preserve explicit owner and member preferences (#417)', async ({ site, page }) => {
    await setProfilePreference(page, 'workspace');
    let editor;
    let toggle;
    let preference;
    await test.step('The editor chooses the same preference via the two-way switch. The reader inherits the site default.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'home');
        await editor.locator('[data-wm-switch="native"]').click();
        await expect(editor).toHaveURL(/\/wp-admin\/index\.php/);
        await editor.locator('[data-wm-switch="workspace"]').click();
        await expect(editor.locator('#wm-sidebar')).toBeVisible();

        await site.open(page, 'home');
        await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Administration', exact: true }).click();
        await expect(page.locator('#wm-content h1')).toHaveText('Workspace administration');

        toggle = page.getByLabel('Open wp-mem after login');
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

        preference = 'input[name="wp_mem_opening_preference"][value="workspace"]';
        await page.goto('/wp-admin/profile.php#wp-mem-account-profile');
        await expect(page.locator(preference)).toBeChecked();

    });
    let reader;
    await test.step('Saving the same site default in WordPress must also preserve both overrides.', async () => {
        await page.goto('/wp-admin/options-general.php?page=wp-mem-settings');
        await expect(page.getByLabel('Open wp-mem after login')).not.toBeChecked();
        await page.getByRole('button', { name: 'Save Changes' }).click();
        await expect(page.locator('.notice-success, #message')).toContainText('Settings saved.');

        for (const profile of [page, editor]) {
            await profile.goto('/wp-admin/profile.php#wp-mem-account-profile');
            await expect(profile.locator(preference)).toBeChecked();
        }
        for (const username of ['admin', 'editor']) {
            const visitor = await standaloneLogin(site, username);
            await expect(visitor.locator('#wm-sidebar')).toBeVisible();
        }
        reader = await standaloneLogin(site, 'reader');
        await expect(reader).toHaveURL(/\/wp-admin\//);
    });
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

    await test.step('Welcome email was dispatched through WordPress core without exposing credentials in UI.', async () => {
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
});

test('#352 ordinary member cannot see admin controls or invoke admin REST and ability endpoints', async ({ site, page }) => {
    const reader = await site.login('reader');
    await site.open(reader, 'home');
    await expect((await openAccountMenu(reader)).getByRole('menuitem', { name: 'Administration', exact: true })).toHaveCount(0);

    let headers;
    await test.step('Direct navigation to #/admin shows permission error and no admin controls.', async () => {
        await site.open(reader, 'admin');
        await expect(reader.locator('#wm-content .components-notice.is-error')).toContainText(/permission/i);
        await expect(reader.getByLabel('Open wp-mem after login')).toHaveCount(0);
        await expect(reader.getByRole('button', { name: 'Add member' })).toHaveCount(0);

        // Direct REST and WordPress Abilities REST calls as ordinary member are denied (403).
        const nonceRes = await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
        await expect(nonceRes).toBeOK();
        const readerNonce = await nonceRes.text();
        headers = { 'X-WP-Nonce': readerNonce };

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

    });
    await test.step('Reopen as owner and verify Abilities discovery across pages + unchanged settings state.', async () => {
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
});

test('#352 an owner can follow the Profile link in Settings and resume using the site default (#417)', async ({ site, page }) => {
    await site.post('/wp-mem/v1/admin/settings', { defaultMode: 'native' });
    await setProfilePreference(await site.login('editor'), 'workspace');
    await setProfilePreference(page, 'native');
    await page.goto('/wp-admin/options-general.php?page=wp-mem-settings');
    const toggle = page.getByLabel('Open wp-mem after login');
    await expect(toggle).not.toBeChecked();
    await toggle.check();
    await page.getByRole('button', { name: 'Save Changes' }).click();
    await expect(page.locator('.notice-success, #message')).toContainText('Settings saved.');

    await page.locator('#wpbody-content').getByRole('link', { name: 'Profile', exact: true }).click();
    await expect(page).toHaveURL(/\/wp-admin\/profile\.php#wp-mem-account-profile$/);
    await expect(page.locator('input[name="wp_mem_opening_preference"][value="native"]')).toBeChecked();

    const owner = await standaloneLogin(site, 'admin');
    await expect(owner).toHaveURL(/\/wp-admin\//);
    const reader = await standaloneLogin(site, 'reader');
    await expect(reader.locator('#wm-sidebar')).toBeVisible();

    const followDefault = page.getByRole('radio', { name: 'Site default (wp-mem workspace)', exact: true });
    await followDefault.check();
    await page.getByRole('button', { name: 'Update Profile', exact: true }).click();
    await expect(page.locator('#message')).toBeVisible();
    await expect(followDefault).toBeChecked();
    const inherited = await standaloneLogin(site, 'admin');
    await expect(inherited.locator('#wm-sidebar')).toBeVisible();

    await test.step('Changing the site again distinguishes inheritance from saving a workspace override.', async () => {
        await (await openAccountMenu(inherited)).getByRole('menuitem', { name: 'Administration', exact: true }).click();
        await expect(inherited.locator('#wm-content h1')).toHaveText('Workspace administration');
        await inherited.getByLabel('Open wp-mem after login').uncheck();
        await inherited.getByRole('button', { name: 'Save defaults' }).click();
        await expect(inherited.locator('.wm-notifications')).toContainText('Saved workspace defaults.');

        const account = await openAccountDialog(inherited);
        await expect(account.getByRole('radio', { name: 'Site default (WordPress admin)', exact: true })).toBeChecked();
        await account.locator('form').getByRole('button', { name: 'Close', exact: true }).click();

        const updated = await standaloneLogin(site, 'admin');
        await expect(updated).toHaveURL(/\/wp-admin\//);
        const editor = await standaloneLogin(site, 'editor');
        await expect(editor.locator('#wm-sidebar')).toBeVisible();
    });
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

    await test.step('Remove-only role: Administration opens an explanatory panel (never heading-only) with zero extra access.', async () => {
        const removeOnly = await site.login('removeonly352');
        await site.open(removeOnly, 'home');
        const adminNav = (await openAccountMenu(removeOnly)).getByRole('menuitem', { name: 'Administration', exact: true });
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

    });
    await test.step('Settings-only role: sees Site defaults only, no Members card.', async () => {
        const settingsOnly = await site.login('settingsonly352');
        await site.open(settingsOnly, 'admin');
        await expect(settingsOnly.getByLabel('Open wp-mem after login')).toBeVisible();
        await expect(settingsOnly.getByPlaceholder('Search by name, username or email')).toHaveCount(0);

    });
    await test.step('List-only role: sees Members directory only, no Site defaults and no Add/Remove buttons.', async () => {
        const listOnly = await site.login('listonly352');
        await site.open(listOnly, 'admin');
        await expect(listOnly.getByPlaceholder('Search by name, username or email')).toBeVisible();
        await expect(listOnly.getByLabel('Open wp-mem after login')).toHaveCount(0);
        await expect(listOnly.getByRole('button', { name: 'Add member' })).toHaveCount(0);
        await expect(listOnly.getByRole('button', { name: 'Remove' })).toHaveCount(0);
    });
});
