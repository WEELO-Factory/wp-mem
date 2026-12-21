import { test, expect } from './fixtures.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

test('#348 signs in to the private workspace by username and by email after a failed retry', async ({ site }) => {
    await site.createPage('Admin only brief', '<p>Private draft</p>', { status: 'private' });

    const visitor = await site.visitor();
    await visitor.goto('/');
    await expect(visitor).toHaveURL(/\/wp-login\.php/);
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue(/127\.0\.0\.1/);

    // Invalid credentials grant no access and allow retry on the same form.
    await visitor.fill('#user_login', 'reader');
    await visitor.fill('#user_pass', 'wrong-password-348');
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#login_error')).toBeVisible();
    await visitor.goto('/');
    await expect(visitor).toHaveURL(/\/wp-login\.php/);

    // Retry with valid username reaches the workspace and shows the discoverable recovery link.
    await visitor.fill('#user_login', 'reader');
    await visitor.fill('#user_pass', process.env.WP_MEM_E2E_PASSWORD);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();
    await expect(visitor.locator('#wm-admin a', { hasText: 'Reset password' })).toHaveAttribute('href', /action=lostpassword/);
    await expect(visitor.locator('#wm-tree')).not.toContainText('Admin only brief');

    // Log out and sign in by email address.
    await visitor.locator('#wm-admin a', { hasText: 'Log out' }).click();
    await expect(visitor).toHaveURL(/\/wp-login\.php/);

    // Off-site redirect_to must be ignored on the login form and never leave the site.
    await visitor.goto('/wp-login.php?redirect_to=' + encodeURIComponent('https://evil.example/phish'));
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue('');
    await visitor.fill('#user_login', 'editor@example.test');
    await visitor.fill('#user_pass', process.env.WP_MEM_E2E_PASSWORD);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();
    expect(new URL(visitor.url()).hostname).toBe('127.0.0.1');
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

    // Failed sign-in attempt keeps the scoped invitation context for retry.
    await visitor.fill('#user_login', 'reader@example.test');
    await visitor.fill('#user_pass', 'bad-invite-pass');
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#login_error')).toBeVisible();
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue(/wp_mem_invite=/);
    // WordPress core's wp_attempt_focus() clears and focuses #user_pass 200ms after a failed login.
    await expect(visitor.locator('#user_pass')).toBeFocused();

    // Retry with valid email credentials lands in the workspace and redeems the scoped page.
    await visitor.fill('#user_login', 'reader@example.test');
    await visitor.fill('#user_pass', process.env.WP_MEM_E2E_PASSWORD);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();
    await expect(visitor.locator('#wm-content')).toContainText('Invitation launch brief');
    await expect(visitor.locator('#wm-content')).toContainText('Scoped collaborator instructions 348');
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
    await visitor.fill('#user_login', 'reader@example.test');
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
    await expect(visitor.locator('#resetpassform')).toBeVisible();
    await expect(visitor.locator('#pass1')).toHaveAttribute('type', 'text');
    await expect(visitor.locator('#pass1')).not.toHaveValue('');
    await visitor.locator('#pass1').fill(newPassword);
    await expect(visitor.locator('#pass1')).toHaveValue(newPassword);
    if (await visitor.locator('#pass2').isVisible()) {
        await visitor.locator('#pass2').fill(newPassword);
    }
    await visitor.click('#wp-submit');
    await expect(visitor.locator('.message.reset-pass')).toContainText(/password has been reset/i);

    // Follow the post-reset Log in link.
    await visitor.locator('.message.reset-pass a', { hasText: 'Log in' }).click();
    await expect(visitor).toHaveURL(/\/wp-login\.php/);

    // Verify the previous password no longer works.
    await visitor.fill('#user_login', 'reader');
    await visitor.fill('#user_pass', process.env.WP_MEM_E2E_PASSWORD);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#login_error')).toBeVisible();
    // Wait for WordPress core's wp_attempt_focus() to finish clearing and focusing #user_pass.
    await expect(visitor.locator('#user_pass')).toBeFocused();

    // Sign in with the new password and return to the workspace.
    await visitor.fill('#user_login', 'reader');
    await visitor.fill('#user_pass', newPassword);
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();

    // Reusing the spent reset link fails safely and grants no access.
    const reuseVisitor = await site.visitor();
    await reuseVisitor.goto(resetLink);
    await expect(reuseVisitor).toHaveURL(/action=lostpassword&error=(?:invalidkey|expiredkey)/);
    await expect(reuseVisitor.locator('#login_error')).toBeVisible();
    await expect(reuseVisitor.locator('#lostpasswordform')).toBeVisible();
});

test('#348 discovers and runs sign-in and recovery abilities over Abilities REST with permission boundaries', async ({ site }) => {
    // Discovery includes both #348 abilities.
    const catalog = await site.api('GET', '/wp-abilities/v1/abilities', { category: 'wp-mem', per_page: 100 });
    const names = catalog.map((item) => item.name);
    expect(names).toContain('wp-mem/get-sign-in-options');
    expect(names).toContain('wp-mem/request-password-reset');

    // Authorized read returns safe local destinations and core sign-in methods.
    const options = await site.api('GET', abilityRoute('get-sign-in-options'));
    expect(options.methods).toEqual(expect.arrayContaining(['username', 'email']));
    expect(options.recoveryEnabled).toBe(true);
    expect(options.destination.surface).toBe('workspace');
    expect(options.loginUrl).toContain('/wp-login.php');
    expect(options.recoveryUrl).toContain('action=lostpassword');
    expect(JSON.stringify(options)).not.toMatch(/wp_mem_invite|wp_mem_share|rp_key|pass1|pwd=/);

    // Reader session: can query options and trigger self recovery, denied for admin user and off-site redirects.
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

    const beforeMail = site.mail().length;
    const selfReset = await readerPage.request.post('/?rest_route=' + encodeURIComponent(abilityRoute('request-password-reset')), {
        headers: { 'X-WP-Nonce': readerNonce },
        data: { input: {} },
    });
    expect(selfReset.status()).toBe(200);
    const selfBody = await selfReset.json();
    expect(selfBody.sent).toBe(true);
    const resetMail = site.mail().slice(beforeMail).find((m) => m.to === 'reader@example.test');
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
