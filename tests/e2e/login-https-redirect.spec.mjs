import { test, expect, fillFreshLogin, fillLostPassword } from './fixtures.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

test('#637 signs in to a local redirect_to and never leaves the site', async ({ site, baseURL }) => {
    const localTarget = baseURL + '/';
    const visitor = await site.visitor();

    await visitor.goto('/wp-login.php?redirect_to=' + encodeURIComponent(localTarget));
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue(localTarget);
    await fillFreshLogin(visitor, 'reader');
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();
    expect(new URL(visitor.url()).origin).toBe(new URL(baseURL).origin);
});

test('#637 rejects scheme-relative and off-site login redirects in the browser', async ({ site, baseURL }) => {
    const visitor = await site.visitor();

    await visitor.goto('/wp-login.php?redirect_to=' + encodeURIComponent('//evil.example/phish'));
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue('');
    await fillFreshLogin(visitor, 'reader');
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();
    expect(new URL(visitor.url()).origin).toBe(new URL(baseURL).origin);

    await visitor.goto('/wp-login.php?redirect_to=' + encodeURIComponent('https://evil.example/phish'));
    await expect(visitor.locator('#loginform input[name="redirect_to"]')).toHaveValue('');
    await fillFreshLogin(visitor, 'editor@example.test');
    await visitor.click('#wp-submit');
    await expect(visitor.locator('#wm-sidebar')).toBeVisible();
    expect(new URL(visitor.url()).hostname).toBe('127.0.0.1');
});

test('#637 lost-password confirmation keeps a local return target and drops off-site ones', async ({ site, baseURL }) => {
    const visitor = await site.visitor();
    const localTarget = baseURL + '/';

    await visitor.goto('/wp-login.php?action=lostpassword&redirect_to=' + encodeURIComponent(localTarget));
    await fillLostPassword(visitor, 'reader@example.test');
    await visitor.click('#wp-submit');
    await expect(visitor).toHaveURL(/checkemail=confirm/);
    await expect(visitor).toHaveURL(new RegExp(encodeURIComponent(localTarget).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
    expect(new URL(visitor.url()).origin).toBe(new URL(baseURL).origin);

    const attacker = await site.visitor();
    await attacker.goto('/wp-login.php?action=lostpassword&redirect_to=' + encodeURIComponent('https://evil.example/phish'));
    await fillLostPassword(attacker, 'reader@example.test');
    await attacker.click('#wp-submit');
    await expect(attacker).toHaveURL(/checkemail=confirm/);
    expect(attacker.url()).not.toContain('evil.example');
    expect(new URL(attacker.url()).origin).toBe(new URL(baseURL).origin);
});

test('#637 sign-in options accept a local redirect and deny scheme-relative targets', async ({ site, baseURL }) => {
    const local = await site.api('GET', abilityRoute('get-sign-in-options'), {
        'input[redirect]': baseURL + '/',
    });
    expect(local.destination.url.startsWith(baseURL)).toBe(true);
    expect(local.loginUrl).toContain('/wp-login.php');

    const readerPage = await site.login('reader');
    const nonceRes = await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    const readerNonce = await nonceRes.text();
    const denied = await readerPage.request.get('/', {
        headers: { 'X-WP-Nonce': readerNonce },
        params: {
            rest_route: abilityRoute('get-sign-in-options'),
            'input[redirect]': '//evil.example/phish',
        },
    });
    expect(denied.status()).toBe(400);

    const anon = await site.visitor();
    const anonRun = await anon.request.get('/', {
        params: { rest_route: abilityRoute('get-sign-in-options') },
    });
    expect(anonRun.status()).toBe(401);
});
