import { test, expect, fillFreshLogin, fillLostPassword, fillResetPassword, openAccountMenu } from './fixtures.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

test('#348 signs in to the private workspace by username and by email after a failed retry', async ({ site }) => {
    await site.createPage('Admin only brief', '<p>Private draft</p>', { status: 'private' });

    const visitor = await site.visitor();
    await visitor.goto('/');
    await expect(visitor).toHaveURL(/\/wp-login\.php/);
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue(/127\.0\.0\.1/);

    await test.step('Invalid credentials grant no access and allow retry on the same form.', async () => {
        await fillFreshLogin(visitor, 'reader', 'wrong-password-348');
        await visitor.click('#wp-submit');
        await expect(visitor.locator('#login_error')).toBeVisible();
        await visitor.goto('/');
        await expect(visitor).toHaveURL(/\/wp-login\.php/);

        // Retry with valid username reaches the workspace and shows the discoverable recovery link.
        await fillFreshLogin(visitor, 'reader');
        await visitor.click('#wp-submit');
        await expect(visitor.locator('#wm-sidebar')).toBeVisible();
        const menu = await openAccountMenu(visitor);
        await expect(menu.getByRole('menuitem', { name: 'Reset password' })).toHaveAttribute('href', /action=lostpassword/);
        await expect(visitor.locator('#wm-tree')).not.toContainText('Admin only brief');

        // Log out and sign in by email address.
        await menu.getByRole('menuitem', { name: 'Log out' }).click();
        await expect(visitor).toHaveURL(/\/wp-login\.php/);

    });
    await test.step('Off-site redirect_to must be ignored on the login form and never leave the site.', async () => {
        await visitor.goto('/wp-login.php?redirect_to=' + encodeURIComponent('https://evil.example/phish'));
        await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue('');
        await fillFreshLogin(visitor, 'editor@example.test');
        await visitor.click('#wp-submit');
        await expect(visitor.locator('#wm-sidebar')).toBeVisible();
        expect(new URL(visitor.url()).hostname).toBe('127.0.0.1');
    });
});

test('#348 preserves a scoped invitation across logged-out sign-in and failed retry', async ({ site }) => {
    const pageId = await site.createPage(
        'Invitation launch brief',
        '<p>Scoped collaborator instructions 348</p>',
        { status: 'private', comment_status: 'open' }
    );

    const beforeMail = site.mail().length;
    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/invites`, {
        email: 'reader@example.test',
        level: 'comment',
    });

    const inviteMail = site.mail().slice(beforeMail).find((m) => m.to === 'reader@example.test');
    expect(inviteMail, 'Invitation email should be captured').toBeTruthy();
    const inviteUrlMatch = inviteMail.message.match(/http:\/\/127\.0\.0\.1:\d+\/\?[^\s]+/);
    expect(inviteUrlMatch, 'Invitation URL should appear in email').toBeTruthy();
    const inviteUrl = inviteUrlMatch[0];
    expect(inviteUrl).toContain('wp_mem_invite=');
    expect(inviteUrl).toContain(`wp_mem_page=${pageId}`);

    const visitor = await site.visitor();
    await visitor.goto(inviteUrl);
    await expect(visitor).toHaveURL(/\/wp-login\.php/);
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue(/wp_mem_invite=/);

    await test.step('Failed sign-in attempt keeps the scoped invitation context for retry.', async () => {
        await fillFreshLogin(visitor, 'reader@example.test', 'bad-invite-pass');
        await visitor.click('#wp-submit');
        await expect(visitor.locator('#login_error')).toBeVisible();
        await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue(/wp_mem_invite=/);

        // Retry with valid email credentials lands in the workspace and redeems the scoped page.
        await fillFreshLogin(visitor, 'reader@example.test');
        await visitor.click('#wp-submit');
        await expect(visitor.locator('#wm-sidebar')).toBeVisible();
        await expect(visitor.locator('#wm-content')).toContainText('Invitation launch brief');
        await expect(visitor.locator('#wm-content')).toContainText('Scoped collaborator instructions 348');
    });
});

test('#348 recovers access through WordPress mail, invalidates the previous password and rejects reused reset links', async ({ site }) => {
    const visitor = await site.visitor();
    await visitor.goto('/');
    await expect(visitor).toHaveURL(/\/wp-login\.php/);

    // Follow the discoverable recovery action from wp-login.php.
    const lostLink = visitor.locator('a.wp-login-lost-password');
    await expect(lostLink).toBeVisible();
    await lostLink.click();
    await expect(visitor).toHaveURL(/action=lostpassword/);

    const beforeMail = site.mail().length;
    await fillLostPassword(visitor, 'reader@example.test');
    await visitor.click('#wp-submit');
    await expect(visitor).toHaveURL(/checkemail=confirm/);
    await expect(visitor.locator('.message')).toContainText(/check your email/i);

    const resetMail = site.mail().slice(beforeMail).find((m) => m.to === 'reader@example.test');
    expect(resetMail, 'Password reset email should be captured').toBeTruthy();
    const resetLinkMatch = resetMail.message.match(/http:\/\/127\.0\.0\.1:\d+\/wp-login\.php\?[^\s>]+/);
    expect(resetLinkMatch, 'Reset link should appear in email').toBeTruthy();
    const resetLink = resetLinkMatch[0];
    expect(resetLink).toContain('action=rp');
    expect(resetLink).toContain('key=');

    // Complete password reset with a new strong password once WordPress finishes initializing #pass1.
    const newPassword = 'Recovered-Workspace-Pass-348!#';
    await visitor.goto(resetLink);
    await fillResetPassword(visitor, newPassword);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('.message.reset-pass')).toContainText(/password has been reset/i);

    // Follow the post-reset Log in link.
    await visitor.locator('.message.reset-pass a', { hasText: 'Log in' }).click();
    await expect(visitor).toHaveURL(/\/wp-login\.php$/);

    // Verify the previous password no longer works.
    await fillFreshLogin(visitor, 'reader');
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#login_error')).toBeVisible();

    // Sign in with the new password and return to the workspace.
    await fillFreshLogin(visitor, 'reader', newPassword);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();

    await test.step('Reusing the spent reset link fails safely and grants no access.', async () => {
        const reuseVisitor = await site.visitor();
        await reuseVisitor.goto(resetLink);
        await expect(reuseVisitor).toHaveURL(/action=lostpassword&error=(?:invalidkey|expiredkey)/);
        await expect(reuseVisitor.locator('#login_error')).toBeVisible();
        await expect(reuseVisitor.locator('#lostpasswordform')).toBeVisible();
    });
});

test('#348 discovers and runs sign-in and recovery abilities over Abilities REST with permission boundaries', async ({ site }) => {
    // Discovery includes both #348 abilities.
    const catalog = await site.api('GET', '/wp-abilities/v1/abilities', { category: 'wp-mem', per_page: 100 });
    const names = catalog.map((item) => item.name);
    expect(names).toContain('wp-mem/get-sign-in-options');
    expect(names).toContain('wp-mem/request-password-reset');

    let options;
    await test.step('Authorized read returns safe local destinations and core sign-in methods.', async () => {
        options = await site.api('GET', abilityRoute('get-sign-in-options'));
        expect(options.methods).toEqual(expect.arrayContaining(['username', 'email']));
        expect(options.recoveryEnabled).toBe(true);
        expect(options.destination.surface).toBe('workspace');
        expect(options.loginUrl).toContain('/wp-login.php');
        expect(options.recoveryUrl).toContain('action=lostpassword');
        expect(JSON.stringify(options)).not.toMatch(/wp_mem_invite|wp_mem_share|rp_key|pass1|pwd=/);

    });
    let beforeMail;
    let resetMail;
    await test.step('Reader session: can query options and trigger self recovery, denied for admin user and off-site redirects.', async () => {
        const readerPage = await site.login('reader');
        const nonceRes = await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
        const readerNonce = await nonceRes.text();

        const badRedirect = await readerPage.request.get('/', {
            headers: { 'X-WP-Nonce': readerNonce },
            params: {
                rest_route: abilityRoute('get-sign-in-options'),
                'input[redirect]': 'https://evil.example/phish',
            },
        });
        expect(badRedirect.status()).toBe(400);

        beforeMail = site.mail().length;
        const selfReset = await readerPage.request.post('/?rest_route=' + encodeURIComponent(abilityRoute('request-password-reset')), {
            headers: { 'X-WP-Nonce': readerNonce },
            data: { input: {} },
        });
        expect(selfReset.status()).toBe(200);
        const selfBody = await selfReset.json();
        expect(selfBody.sent).toBe(true);
        resetMail = site.mail().slice(beforeMail).find((m) => m.to === 'reader@example.test');
        expect(resetMail).toBeTruthy();
        const keyMatch = resetMail.message.match(/[?&]key=([^&\s]+)/);
        expect(keyMatch).toBeTruthy();
        expect(JSON.stringify(selfBody)).not.toContain(keyMatch[1]);

        const otherReset = await readerPage.request.post('/?rest_route=' + encodeURIComponent(abilityRoute('request-password-reset')), {
            headers: { 'X-WP-Nonce': readerNonce },
            data: { input: { userId: 1 } },
        });
        expect(otherReset.status()).toBe(403);

        // Logged-out visitor is denied access to ability execution.
        const anon = await site.visitor();
        const anonRun = await anon.request.get('/', {
            params: { rest_route: abilityRoute('get-sign-in-options') },
        });
        expect(anonRun.status()).toBe(401);
    });
});

test('#348 password reset login honors saved personal opening preferences (WordPress admin, workspace, and site default)', async ({ site }) => {
    async function completeResetAndSignIn(username, email, nextPassword) {
        const visitor = await site.visitor();
        await visitor.goto('/wp-login.php?action=lostpassword');

        const beforeMail = site.mail().length;
        await fillLostPassword(visitor, email);
        await visitor.click('#wp-submit');
        await expect(visitor).toHaveURL(/checkemail=confirm/);

        const resetMail = site.mail().slice(beforeMail).find((m) => m.to === email);
        expect(resetMail, 'Reset email must be captured for ' + email).toBeTruthy();
        const linkMatch = resetMail.message.match(/http:\/\/127\.0\.0\.1:\d+\/wp-login\.php\?[^\s>]+/);
        expect(linkMatch, 'Reset link must be present').toBeTruthy();

        await visitor.goto(linkMatch[0]);
        await fillResetPassword(visitor, nextPassword);
        await visitor.click('#wp-submit');
        await expect(visitor.locator('.message.reset-pass')).toContainText(/password has been reset/i);

        await test.step('Confirmation Log in link must not force workspace redirect_to when no explicit return target exists.', async () => {
            const loginLink = visitor.locator('.message.reset-pass a', { hasText: 'Log in' });
            await expect(loginLink).not.toHaveAttribute('href', /redirect_to=/);
            await loginLink.click();
            await expect(visitor).toHaveURL(/\/wp-login\.php$/);

            await fillFreshLogin(visitor, username, nextPassword);
            await Promise.all([
                visitor.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                visitor.click('#wp-submit'),
            ]);
            return visitor;
        });
    }

    let afterNative;
    await test.step('Save WordPress admin as personal preference for editor (#347) -> post-reset Log in opens wp-admin.', async () => {
        const editorSession = await site.login('editor');
        const editorNonce = await (await editorSession.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const setNative = await editorSession.request.post('/?rest_route=/wp-mem/v1/account', {
            headers: { 'X-WP-Nonce': editorNonce },
            data: { openingPreference: 'native' },
        });
        expect(setNative.status()).toBe(200);

        afterNative = await completeResetAndSignIn('editor', 'editor@example.test', 'Reset-Native-Choice-348!');
        await expect(afterNative).toHaveURL(/\/wp-admin\//);
        const prefStillNative = await (await afterNative.request.get('/?rest_route=/wp-mem/v1/account', {
            headers: { 'X-WP-Nonce': await (await afterNative.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text() },
        })).json();
        expect(prefStillNative.openingPreference).toBe('native');

    });
    let afterWorkspace;
    await test.step('Set site default to native, but save explicit wp-mem workspace personal preference -> post-reset Log in opens workspace.', async () => {
        await site.post('/wp-mem/v1/admin/settings', { defaultMode: 'native' });
        const afterNativeNonce = await (await afterNative.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const setWorkspace = await afterNative.request.post('/?rest_route=/wp-mem/v1/account', {
            headers: { 'X-WP-Nonce': afterNativeNonce },
            data: { openingPreference: 'workspace' },
        });
        expect(setWorkspace.status()).toBe(200);

        afterWorkspace = await completeResetAndSignIn('editor', 'editor@example.test', 'Reset-Workspace-Choice-348!');
        await expect(afterWorkspace.locator('#wm-sidebar')).toBeVisible();

    });
    await test.step('Switch personal preference to Site default (while site default is native) -> post-reset Log in opens wp-admin.', async () => {
        const afterWsNonce = await (await afterWorkspace.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const setDefault = await afterWorkspace.request.post('/?rest_route=/wp-mem/v1/account', {
            headers: { 'X-WP-Nonce': afterWsNonce },
            data: { openingPreference: 'default' },
        });
        expect(setDefault.status()).toBe(200);

        const afterSiteDefault = await completeResetAndSignIn('editor', 'editor@example.test', 'Reset-Default-Choice-348!');
        await expect(afterSiteDefault).toHaveURL(/\/wp-admin\//);
    });
});
