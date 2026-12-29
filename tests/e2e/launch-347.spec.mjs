import { test, expect, fillFreshLogin, openAccountDialog, openAccountMenu } from './fixtures.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

async function checkIdentity(page, identity) {
    const menu = await openAccountMenu(page);
    await expect(menu.getByText(identity, { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
}

async function signInViaForm(page, username) {
    await page.goto('/wp-login.php');
    await fillFreshLogin(page, username);
    await Promise.all([
        page.waitForURL((url) => !url.pathname.endsWith('/wp-login.php')),
        page.locator('#wp-submit').click(),
    ]);
}

test('#347 saves display name and opening preference from the workspace and syncs core Profile and sign-in destination', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');
    await checkIdentity(page, 'admin - @admin');

    const dialog = await openAccountDialog(page);
    await expect(dialog.locator('[data-wp-mem-account-modal-username]')).toHaveText('admin');
    await expect(dialog.locator('[data-wp-mem-account-modal-email]')).toHaveText('admin@example.test');
    await expect(dialog.getByRole('radio', { name: /Site default \(wp-mem workspace\)/ })).toBeChecked();

    const contrast = dialog.getByRole('button', { name: 'High contrast' });
    await dialog.getByLabel('Display name').fill('New name');
    await expect(contrast).toBeDisabled();
    await dialog.getByLabel('Display name').fill('admin');
    await expect(contrast).toBeEnabled();
    await dialog.getByLabel('Display name').fill('  Alex Rivera  ');
    await dialog.getByRole('radio', { name: 'WordPress admin', exact: true }).check();
    const save = dialog.getByRole('button', { name: 'Save changes', exact: true });
    await save.press('Enter');

    await expect(dialog).toContainText('Account settings saved.');
    await expect(dialog.getByLabel('Display name')).toHaveValue('Alex Rivera');
    await expect(contrast).toBeEnabled();
    await expect(save).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('button', { name: 'Account menu' })).toBeFocused();
    await checkIdentity(page, 'Alex Rivera - @admin');
    await expect(page.locator('#wm-content h1')).toContainText('Alex');

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#wm-content h1')).toContainText('Alex');
    await checkIdentity(page, 'Alex Rivera - @admin');

    const reopened = await openAccountDialog(page);
    await expect(reopened.getByLabel('Display name')).toHaveValue('Alex Rivera');
    await expect(reopened.getByRole('radio', { name: 'WordPress admin', exact: true })).toBeChecked();

    await test.step('Verify core WordPress Profile reflects both the display name and personal opening preference.', async () => {
        await reopened.getByRole('link', { name: 'Open WordPress Profile', exact: true }).click();
        await expect(page).toHaveURL(/\/wp-admin\/profile\.php/);
        await expect(page.locator('#display_name')).toHaveValue('Alex Rivera');
        await expect(page.locator('input[name="wp_mem_opening_preference"][value="native"]')).toBeChecked();

        // Fresh standalone sign-in follows the personal WordPress admin preference.
        const freshAdmin = await site.visitor();
        await signInViaForm(freshAdmin, 'admin');
        await expect(freshAdmin).toHaveURL(/\/wp-admin\/$/);

    });
    await test.step('Switching back to Site default on core Profile restores workspace sign-in destination.', async () => {
        await page.locator('input[name="wp_mem_opening_preference"][value="default"]').check();
        await Promise.all([page.waitForLoadState('networkidle'), page.locator('#submit').click()]);
        await expect(page.locator('input[name="wp_mem_opening_preference"][value="default"]')).toBeChecked();

        const workspaceAgain = await site.visitor();
        await signInViaForm(workspaceAgain, 'admin');
        await expect(workspaceAgain.locator('#wm-sidebar')).toBeVisible();

        const finalDialog = await openAccountDialog(workspaceAgain);
        await expect(finalDialog.getByRole('radio', { name: /Site default \(wp-mem workspace\)/ })).toBeChecked();
    });
});

test('#347 Account can clear the personal workspace override set by the admin bar (#417)', async ({ site }) => {
    await site.post('/wp-mem/v1/admin/settings', { defaultMode: 'native' });
    const owner = await site.visitor();
    await signInViaForm(owner, 'admin');
    await expect(owner).toHaveURL(/\/wp-admin\//);
    await owner.getByRole('button', { name: 'Open wp-mem', exact: true }).click();
    await expect(owner.locator('#wm-sidebar')).toBeVisible();

    const fresh = await site.visitor();
    await signInViaForm(fresh, 'admin');
    await expect(fresh.locator('#wm-sidebar')).toBeVisible();
    const dialog = await openAccountDialog(fresh);
    await expect(dialog.getByRole('radio', { name: 'wp-mem workspace', exact: true })).toBeChecked();
    await dialog.getByRole('radio', { name: 'Site default (WordPress admin)', exact: true }).check();
    await dialog.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect(dialog).toContainText('Account settings saved.');

    const inherited = await site.visitor();
    await signInViaForm(inherited, 'admin');
    await expect(inherited).toHaveURL(/\/wp-admin\//);
});

test('#347 isolates personal account settings per user and shows actionable errors on invalid edits', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');
    const adminDialog = await openAccountDialog(page);
    await adminDialog.getByLabel('Display name').fill('Admin Lead');
    await adminDialog.getByRole('radio', { name: 'WordPress admin', exact: true }).check();
    await adminDialog.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect(adminDialog).toContainText('Account settings saved.');

    let readerPage;
    let readerDialog;
    await test.step('A second account (subscriber) sees only their own identity and site default preference.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage, 'home');
        await checkIdentity(readerPage, 'reader - @reader');

        readerDialog = await openAccountDialog(readerPage);
        await expect(readerDialog.locator('[data-wp-mem-account-modal-username]')).toHaveText('reader');
        await expect(readerDialog.locator('[data-wp-mem-account-modal-email]')).toHaveText('reader@example.test');
        await expect(readerDialog).not.toContainText('admin@example.test');
        await expect(readerDialog.getByRole('radio', { name: /Site default \(wp-mem workspace\)/ })).toBeChecked();

        await readerDialog.getByLabel('Display name').fill('Reader One');
        await readerDialog.getByRole('radio', { name: 'wp-mem workspace', exact: true }).check();
        await readerDialog.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(readerDialog).toContainText('Account settings saved.');

    });
    await test.step('Invalid edits show actionable errors and keep the previously saved values intact.', async () => {
        await readerDialog.getByLabel('Display name').fill('   ');
        await readerDialog.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(readerDialog.locator('.components-notice.is-error')).toContainText('Display name cannot be empty.');

        await readerDialog.getByLabel('Display name').fill('<script>alert(1)</script>');
        await readerDialog.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(readerDialog.locator('.components-notice.is-error')).toContainText(
            'Display name cannot contain HTML markup.'
        );

        await readerPage.reload();
        await checkIdentity(readerPage, 'Reader One - @reader');

    });
    await test.step('Admin\'s settings stay intact and isolated from reader\'s edits.', async () => {
        await page.reload();
        await checkIdentity(page, 'Admin Lead - @admin');
        const adminRecheck = await openAccountDialog(page);
        await expect(adminRecheck.getByRole('radio', { name: 'WordPress admin', exact: true })).toBeChecked();
    });
});

test('#347 hands off email and password changes to core Profile and preserves email confirmation with captured mail', async ({
    site,
}) => {
    const editorPage = await site.login('editor');
    await site.open(editorPage, 'home');

    const dialog = await openAccountDialog(editorPage);
    await expect(dialog.getByRole('link', { name: 'Change password', exact: true })).toHaveAttribute(
        'href',
        /\/wp-admin\/profile\.php#password$/
    );

    const changeEmailLink = dialog.getByRole('link', { name: 'Change email', exact: true });
    await expect(changeEmailLink).toHaveAttribute('href', /\/wp-admin\/profile\.php#email$/);
    await changeEmailLink.click();
    await expect(editorPage).toHaveURL(/\/wp-admin\/profile\.php#email$/);

    let confirmUrl;
    await test.step('Submit a new email on WordPress core Profile; core holds the change until confirmed via mail.', async () => {
        await editorPage.locator('#email').fill('editor-confirmed@example.test');
        await Promise.all([editorPage.waitForLoadState('networkidle'), editorPage.locator('#submit').click()]);
        await expect(editorPage.locator('#email')).toHaveValue('editor@example.test');

        const confirmationMail = site
            .mail()
            .find((entry) => String(entry.to).includes('editor-confirmed@example.test') && /newuseremail=/.test(entry.message));
        expect(confirmationMail, 'Expected WordPress email confirmation mail').toBeTruthy();
        confirmUrl = confirmationMail.message.match(/https?:\/\/[^\s"'<>]+newuseremail=[^\s"'<>]+/)?.[0];
        expect(confirmUrl, 'Expected confirmation URL in captured mail').toBeTruthy();

    });
    await test.step('Workspace shows the pending email notice without exposing confirmation tokens or links.', async () => {
        await site.open(editorPage, 'home');
        const pendingDialog = await openAccountDialog(editorPage);
        await expect(pendingDialog.locator('[data-wp-mem-account-modal-email]')).toHaveText('editor@example.test');
        await expect(pendingDialog).toContainText('Pending email change to editor-confirmed@example.test');
        const pendingText = await pendingDialog.textContent();
        expect(pendingText).not.toContain('newuseremail=');

        // Follow core's confirmation link from captured mail and verify the confirmed address.
        await editorPage.goto(confirmUrl);
        await expect(editorPage.locator('#email')).toHaveValue('editor-confirmed@example.test');

        await site.open(editorPage, 'home');
        const confirmedDialog = await openAccountDialog(editorPage);
        await expect(confirmedDialog.locator('[data-wp-mem-account-modal-email]')).toHaveText(
            'editor-confirmed@example.test'
        );
        await expect(confirmedDialog).not.toContainText('Pending email change');
    });
});

test('#347 discovers and runs personal account abilities over REST with least privilege and no secret leakage', async ({
    site,
}) => {
    const readerPage = await site.login('reader');
    const nonceResp = await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    await expect(nonceResp).toBeOK();
    const readerNonce = await nonceResp.text();

    const catalogResp = await readerPage.request.get('/', {
        headers: { 'X-WP-Nonce': readerNonce },
        params: { rest_route: '/wp-abilities/v1/abilities', category: 'wp-mem', per_page: 100 },
    });
    await expect(catalogResp).toBeOK();
    const names = (await catalogResp.json()).map((item) => item.name);
    expect(names).toContain('wp-mem/get-account');
    expect(names).toContain('wp-mem/update-account');

    const updateResp = await readerPage.request.post('/?rest_route=' + encodeURIComponent(abilityRoute('update-account')), {
        headers: { 'X-WP-Nonce': readerNonce },
        data: { input: { displayName: 'Reader Via Ability', openingPreference: 'native' } },
    });
    await expect(updateResp).toBeOK();
    const updated = await updateResp.json();
    expect(updated).toMatchObject({
        displayName: 'Reader Via Ability',
        username: 'reader',
        email: 'reader@example.test',
        openingPreference: 'native',
        effectiveMode: 'native',
        usesSiteDefault: false,
    });
    const serialized = JSON.stringify(updated);
    expect(serialized).not.toMatch(/user_pass|user_activation_key|newuseremail=|admin@example\.test/);

    await test.step('Disallowed fields (cross-user ID, role, sensitive fields) are denied with 400 and preserve state.', async () => {
        for (const badInput of [
            { userId: 1, displayName: 'Hijacked Admin' },
            { role: 'administrator' },
            { email: 'hijack@example.test' },
            { password: 'NewPassword123!' },
        ]) {
            const denied = await readerPage.request.post(
                '/?rest_route=' + encodeURIComponent(abilityRoute('update-account')),
                {
                    headers: { 'X-WP-Nonce': readerNonce },
                    data: { input: badInput },
                }
            );
            expect(denied.status()).toBe(400);
        }

        // Anonymous caller is denied.
        const visitor = await site.visitor();
        const anonGet = await visitor.request.get('/', {
            params: { rest_route: abilityRoute('get-account') },
        });
        expect([401, 403]).toContain(anonGet.status());

        // Workspace reflects the ability-persisted profile change on load.
        await site.open(readerPage, 'home');
        await checkIdentity(readerPage, 'Reader Via Ability - @reader');
    });
});
