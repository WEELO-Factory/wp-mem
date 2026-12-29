import { test, expect, openAccountMenu } from './fixtures.mjs';

const UA_MAC_CHROME =
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const UA_IPHONE_SAFARI =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const UA_LINUX_FIREFOX =
    'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';
const UA_WIN_EDGE =
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0';

async function openDeviceContext(browser, baseURL, user, userAgent) {
    const context = await browser.newContext({ baseURL, userAgent });
    const response = await context.request.post('/wp-login.php', {
        form: { log: user, pwd: process.env.WP_MEM_E2E_PASSWORD },
        maxRedirects: 0,
    });
    expect(response.status(), `WordPress login for ${user}`).toBe(302);
    const page = await context.newPage();
    return { context, page };
}

async function openSessionsDialog(site, page) {
    await site.open(page, 'home');
    await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Devices & sessions', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Devices & sessions' });
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('[data-wm-session]').first()).toBeVisible();
    return dialog;
}

async function restNonce(context) {
    const res = await context.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    await expect(res).toBeOK();
    return res.text();
}

test('#350 revokes another signed-in device immediately while keeping the current browser active', async ({
    browser,
    baseURL,
    site,
}) => {
    const contexts = [];
    try {
        const desktop = await openDeviceContext(browser, baseURL, 'admin', UA_MAC_CHROME);
        contexts.push(desktop.context);
        const mobile = await openDeviceContext(browser, baseURL, 'admin', UA_IPHONE_SAFARI);
        contexts.push(mobile.context);

        // Confirm both independent contexts are initially signed in to the workspace.
        await site.open(mobile.page, 'home');
        const dialog = await openSessionsDialog(site, desktop.page);

        await expect(dialog).toContainText('Chrome on macOS · This browser');
        await expect(dialog).toContainText('Safari on iPhone');

        await test.step('Confirm raw cookie tokens and 64-char hex verifiers are never shown in the dialog.', async () => {
            const desktopCookies = await desktop.context.cookies();
            const mobileCookies = await mobile.context.cookies();
            const dialogText = await dialog.innerText();
            for (const cookie of [...desktopCookies, ...mobileCookies]) {
                if (cookie.name.startsWith('wordpress_logged_in_')) {
                    const rawToken = decodeURIComponent(cookie.value).split('|')[2];
                    expect(rawToken).toBeTruthy();
                    expect(dialogText).not.toContain(rawToken);
                }
            }
            expect(dialogText).not.toMatch(/\b[0-9a-f]{64}\b/i);

            // Revoke only the iPhone session from the macOS desktop session.
            await dialog.getByRole('button', { name: 'End session for Safari on iPhone' }).click();
            await expect(dialog).toContainText('Ended session for Safari on iPhone.');
            await expect(dialog.locator('[data-wm-session]', { hasText: 'Safari on iPhone' })).toHaveCount(0);
            await expect(dialog.locator('[data-wm-session]', { hasText: 'Chrome on macOS · This browser' })).toHaveCount(1);

        });
        await test.step('The revoked mobile device must require sign-in on its next authenticated request.', async () => {
            await mobile.page.goto('/');
            await expect(mobile.page).toHaveURL(/wp-login\.php/);

            const revokedRest = await mobile.context.request.get('/?rest_route=/wp-mem/v1/sessions');
            expect([401, 403]).toContain(revokedRest.status());

            // The desktop browser remains signed in and functional after reload.
            await desktop.page.reload();
            await expect(desktop.page.locator('#wm-sidebar')).toBeVisible();
        });
    } finally {
        await Promise.all(contexts.map((ctx) => ctx.close()));
    }
});

test('#350 logs out everywhere else, preserves another user session, and ignores invalid or foreign selections', async ({
    browser,
    baseURL,
    site,
}) => {
    const contexts = [];
    try {
        const adminMac = await openDeviceContext(browser, baseURL, 'admin', UA_MAC_CHROME);
        contexts.push(adminMac.context);
        const adminPhone = await openDeviceContext(browser, baseURL, 'admin', UA_IPHONE_SAFARI);
        contexts.push(adminPhone.context);
        const adminLinux = await openDeviceContext(browser, baseURL, 'admin', UA_LINUX_FIREFOX);
        contexts.push(adminLinux.context);
        const readerEdge = await openDeviceContext(browser, baseURL, 'reader', UA_WIN_EDGE);
        contexts.push(readerEdge.context);

        const adminNonce = await restNonce(adminMac.context);
        const readerNonce = await restNonce(readerEdge.context);

        // Fetch reader's valid-format session handle to verify cross-user isolation.
        const readerListRes = await readerEdge.context.request.get('/?rest_route=/wp-mem/v1/sessions', {
            headers: { 'X-WP-Nonce': readerNonce },
        });
        await expect(readerListRes).toBeOK();
        const readerList = await readerListRes.json();
        expect(readerList.sessions).toHaveLength(1);
        const readerHandle = readerList.sessions[0].id;

        // Invalid handle format returns 400 and changes nothing.
        const invalidRes = await adminMac.context.request.post('/?rest_route=/wp-mem/v1/sessions/revoke', {
            headers: { 'X-WP-Nonce': adminNonce },
            data: { sessionId: 'not-a-valid-handle' },
        });
        expect(invalidRes.status()).toBe(400);

        let dialog;
        await test.step('Foreign handle (reader\'s session) from admin is a safe no-op and changes nothing.', async () => {
            const foreignRes = await adminMac.context.request.post('/?rest_route=/wp-mem/v1/sessions/revoke', {
                headers: { 'X-WP-Nonce': adminNonce },
                data: { sessionId: readerHandle },
            });
            await expect(foreignRes).toBeOK();
            const foreignData = await foreignRes.json();
            expect(foreignData.status).toBe('noop');
            expect(foreignData.revoked).toBe(false);

            dialog = await openSessionsDialog(site, adminMac.page);
            await expect(dialog).toContainText('Chrome on macOS · This browser');
            await expect(dialog).toContainText('Safari on iPhone');
            await expect(dialog).toContainText('Firefox on Linux');
            await expect(dialog).not.toContainText('Edge on Windows');

            // Log out everywhere else from adminMac.
            const bulkButton = dialog.getByRole('button', { name: 'Log out everywhere else' });
            await expect(bulkButton).toBeEnabled();
            await bulkButton.click();

            await expect(dialog).toContainText(/Ended \d+ other sessions?\. This browser remains signed in\./);
            await expect(dialog.locator('[data-wm-session]')).toHaveCount(1);
            await expect(dialog.locator('[data-wm-session]', { hasText: 'Chrome on macOS · This browser' })).toHaveCount(1);
            await expect(dialog.locator('[data-wm-session]', { hasText: 'Safari on iPhone' })).toHaveCount(0);
            await expect(dialog.locator('[data-wm-session]', { hasText: 'Firefox on Linux' })).toHaveCount(0);
            await expect(bulkButton).toBeDisabled();

            // Re-open after reload to confirm persisted state.
            const reopened = await openSessionsDialog(site, adminMac.page);
            await expect(reopened).toContainText('1 active session');
            await expect(reopened).toContainText('Chrome on macOS · This browser');

            // Admin's other devices must sign in again.
            await adminPhone.page.goto('/');
            await expect(adminPhone.page).toHaveURL(/wp-login\.php/);
            await adminLinux.page.goto('/');
            await expect(adminLinux.page).toHaveURL(/wp-login\.php/);

        });
        await test.step('Reader\'s separate user session must remain active.', async () => {
            await site.open(readerEdge.page, 'home');
            await expect(readerEdge.page.locator('#wm-sidebar')).toBeVisible();
        });
    } finally {
        await Promise.all(contexts.map((ctx) => ctx.close()));
    }
});

test('#350 keeps the device visible on a write conflict and lets the user retry', async ({ browser, baseURL, site, page }) => {
    const phone = await openDeviceContext(browser, baseURL, 'admin', UA_IPHONE_SAFARI);
    try {
        const dialog = await openSessionsDialog(site, page);
        const end = dialog.getByRole('button', { name: 'End session for Safari on iPhone' });
        const message = 'The session list changed. Refresh it and try again.';
        await page.route(url => decodeURIComponent(url.href).includes('/sessions/revoke'), route =>
            route.fulfill({ status: 409, json: { code: 'wp_mem_sessions_changed', message, data: { status: 409 } } }),
            { times: 1 });
        await end.click();
        await expect(dialog).toContainText(message);
        await expect(end).toBeEnabled();
        await site.open(phone.page, 'home');
        const refreshed = page.waitForResponse(response => response.request().method() === 'GET'
            && decodeURIComponent(response.url()).includes('/wp-mem/v1/sessions'));
        await dialog.getByRole('button', { name: 'Refresh' }).click();
        expect((await refreshed).ok()).toBe(true);
        await end.click();
        await expect(dialog).toContainText('Ended session for Safari on iPhone.');
        await phone.page.goto('/');
        await expect(phone.page).toHaveURL(/wp-login\.php/);
    } finally {
        await phone.context.close();
    }
});

test('#350 ends the current browser session and returns to sign-in', async ({ site, page }) => {
    const dialog = await openSessionsDialog(site, page);
    await dialog.getByRole('button', { name: /^End this session for / }).click();
    await expect(dialog).toContainText('Ended this browser session');
    await dialog.getByRole('button', { name: 'Sign in again' }).click();
    await expect(page).toHaveURL(/wp-login\.php/);
});

test('#350 discovers and executes session abilities with user permissions and enforces denials', async ({
    browser,
    baseURL,
    site,
}) => {
    const contexts = [];
    try {
        const readerMac = await openDeviceContext(browser, baseURL, 'reader', UA_MAC_CHROME);
        contexts.push(readerMac.context);
        const readerLinux = await openDeviceContext(browser, baseURL, 'reader', UA_LINUX_FIREFOX);
        contexts.push(readerLinux.context);

        const readerNonce = await restNonce(readerMac.context);

        // Verify ability discovery includes all three #350 session abilities (paginating across all pages).
        const names = [];
        for (let pageNum = 1; ; pageNum++) {
            const catalogRes = await readerMac.context.request.get('/?rest_route=/wp-abilities/v1/abilities', {
                headers: { 'X-WP-Nonce': readerNonce },
                params: { category: 'wp-mem', per_page: 100, page: pageNum },
            });
            await expect(catalogRes).toBeOK();
            const batch = await catalogRes.json();
            names.push(...batch.map((item) => item.name));
            const totalPages = Number(catalogRes.headers()['x-wp-totalpages'] || 1);
            if (pageNum >= totalPages) break;
        }
        expect(names).toEqual(
            expect.arrayContaining([
                'wp-mem/list-sessions',
                'wp-mem/revoke-session',
                'wp-mem/revoke-other-sessions',
            ])
        );

        // Reader lists own sessions through the Abilities REST endpoint.
        const listRes = await readerMac.context.request.get(
            '/?rest_route=/wp-abilities/v1/abilities/wp-mem/list-sessions/run',
            { headers: { 'X-WP-Nonce': readerNonce } }
        );
        await expect(listRes).toBeOK();
        const listData = await listRes.json();
        expect(listData.callerContext).toBe('browser');
        expect(listData.hasCurrentSession).toBe(true);
        expect(listData.totalCount).toBe(2);

        const linuxSession = listData.sessions.find((s) => s.deviceLabel === 'Firefox on Linux');
        expect(linuxSession?.id).toMatch(/^sess_[0-9a-f]{24}$/);

        // Reader revokes only their Linux session via wp-mem/revoke-session (DELETE).
        const revokeRes = await readerMac.context.request.delete(
            '/?rest_route=/wp-abilities/v1/abilities/wp-mem/revoke-session/run',
            {
                headers: { 'X-WP-Nonce': readerNonce },
                params: { 'input[sessionId]': linuxSession.id },
            }
        );
        await expect(revokeRes).toBeOK();
        const revokeData = await revokeRes.json();
        expect(revokeData.status).toBe('revoked');
        expect(revokeData.revoked).toBe(true);
        expect(revokeData.totalCount).toBe(1);

        await test.step('Retrying the stale handle is a safe no-op.', async () => {
            const retryRes = await readerMac.context.request.delete(
                '/?rest_route=/wp-abilities/v1/abilities/wp-mem/revoke-session/run',
                {
                    headers: { 'X-WP-Nonce': readerNonce },
                    params: { 'input[sessionId]': linuxSession.id },
                }
            );
            await expect(retryRes).toBeOK();
            const retryData = await retryRes.json();
            expect(retryData.status).toBe('noop');
            expect(retryData.revoked).toBe(false);

        });
        await test.step('Revoked Linux context now requires login while readerMac and default admin remain signed in.', async () => {
            await readerLinux.page.goto('/');
            await expect(readerLinux.page).toHaveURL(/wp-login\.php/);
            await site.open(readerMac.page, 'home');

            const adminCheck = await site.api('GET', '/wp-abilities/v1/abilities/wp-mem/list-sessions/run');
            expect(adminCheck.hasCurrentSession).toBe(true);

            // Anonymous visitor is denied access to session abilities.
            const visitor = await site.visitor();
            const anonList = await visitor.request.get('/?rest_route=/wp-abilities/v1/abilities/wp-mem/list-sessions/run');
            expect(anonList.status()).toBe(401);
            const anonRevoke = await visitor.request.delete(
                '/?rest_route=/wp-abilities/v1/abilities/wp-mem/revoke-session/run',
                { params: { 'input[sessionId]': linuxSession.id } }
            );
            expect(anonRevoke.status()).toBe(401);
        });
    } finally {
        await Promise.all(contexts.map((ctx) => ctx.close()));
    }
});
