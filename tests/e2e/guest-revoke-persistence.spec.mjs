import { test, expect, openAccountMenu } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function openGuests(page) {
    await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Guests', exact: true }).click();
    await expect(page.locator('[data-wm-view="guests"]')).toBeVisible();
    await expect(page.locator('[data-wm-view="guests"] h1')).toHaveText('Guest access');
}

test('#358 concurrent guest revokes on the same page remove both guests without restoring access', async ({
    page,
    site,
}) => {
    const sharedPage = await site.createPage('Concurrent Revoke Doc', BLOCK('Top secret project notes.'), {
        status: 'private',
    });

    const guestTwoEmail = 'concurrent-guest-2@example.test';
    const invOne = await site.post(`/wp-mem/v1/sharing/pages/${sharedPage}/invites`, {
        email: 'reader@example.test',
        level: 'view',
        expires_in_days: 7,
    });
    const invTwo = await site.post(`/wp-mem/v1/sharing/pages/${sharedPage}/invites`, {
        email: guestTwoEmail,
        level: 'view',
        expires_in_days: 7,
    });

    // Guest 1 (existing reader account) redeems their invite.
    const guestOne = await site.login('reader');
    await guestOne.goto(invOne.url);
    await expect(guestOne.locator('article h1')).toHaveText('Concurrent Revoke Doc');
    await expect(guestOne.locator('.wm-doc-body')).toContainText('Top secret project notes.');

    // Guest 2 (fresh external guest) onboards and opens the same page.
    const guestTwo = await site.visitor();
    await guestTwo.goto(invTwo.url);
    await expect(guestTwo.locator('#wp-mem-guest-form')).toBeVisible();
    await guestTwo.getByLabel('Your name').fill('Concurrent Guest Two');
    await guestTwo.getByLabel('Choose a password').fill('ConcurrentPass!2026');
    await guestTwo.getByRole('button', { name: 'Create guest account' }).click();
    await expect(guestTwo.locator('article h1')).toHaveText('Concurrent Revoke Doc');
    await expect(guestTwo.locator('.wm-doc-body')).toContainText('Top secret project notes.');

    // Open two concurrent owner sessions viewing the same initial Guests inventory.
    await site.open(page, 'home');
    await openGuests(page);
    const ownerTwo = await site.login('admin');
    await site.open(ownerTwo, 'home');
    await openGuests(ownerTwo);

    const guestOneCard = page.locator('[data-guest-key="user:3"]');
    const guestTwoCard = ownerTwo.locator('[data-guest-key]').filter({ hasText: guestTwoEmail });
    await expect(guestOneCard).toBeVisible();
    await expect(guestTwoCard).toBeVisible();

    const rowOne = guestOneCard.locator('[data-entry-id^="grant:' + sharedPage + ':"]');
    const rowTwo = guestTwoCard.locator('[data-entry-id^="grant:' + sharedPage + ':"]');
    await expect(rowOne).toContainText('Active');
    await expect(rowTwo).toContainText('Active');

    // Trigger both single-item revokes in parallel against the same page's grants meta.
    await Promise.all([
        rowOne.getByRole('button', { name: /^Revoke / }).click(),
        rowTwo.getByRole('button', { name: /^Revoke / }).click(),
    ]);

    await expect(page.locator('.wm-notifications')).toContainText(/Revoked/i);
    await expect(ownerTwo.locator('.wm-notifications')).toContainText(/Revoked/i);

    // Reload Guests inventory and confirm BOTH grants are Ended (revoked), neither restored.
    await page.reload();
    await expect(page.locator('[data-wm-view="guests"]')).toBeVisible();
    const reloadedOne = page.locator('[data-guest-key="user:3"] [data-entry-id^="grant:' + sharedPage + ':"]');
    const reloadedTwo = page
        .locator('[data-guest-key]')
        .filter({ hasText: guestTwoEmail })
        .locator('[data-entry-id^="grant:' + sharedPage + ':"]');
    await expect(reloadedOne).toContainText('Ended (revoked)');
    await expect(reloadedTwo).toContainText('Ended (revoked)');

    // Reload both guests' open browser sessions -> neither keeps or regains access.
    await guestOne.reload();
    await expect(guestOne.locator('#wm-sidebar')).toBeVisible();
    await expect(guestOne.locator('#wm-content')).not.toContainText('Top secret project notes.');
    await expect(guestOne.locator('#wm-content')).toContainText(/not available|permission|failed/i);

    await guestTwo.reload();
    await expect(guestTwo.locator('#wm-sidebar')).toBeVisible();
    await expect(guestTwo.locator('#wm-content')).not.toContainText('Top secret project notes.');
    await expect(guestTwo.locator('#wm-content')).toContainText(/not available|permission|failed/i);
});

test('#60 concurrent cross-page invitations and revocation keep invite lookup and shared-with-me index accurate', async ({
    site,
}) => {
    const [pageA, pageB] = await Promise.all([
        site.createPage('Concurrent Invite Page A', BLOCK('Alpha secret body.'), { status: 'private' }),
        site.createPage('Concurrent Invite Page B', BLOCK('Beta kept body.'), { status: 'private' }),
    ]);

    // Create invitations concurrently on two separate pages (exercises first-write postmeta + site-wide invite index lock).
    const [invA, invB] = await Promise.all([
        site.post(`/wp-mem/v1/sharing/pages/${pageA}/invites`, {
            email: 'reader@example.test',
            level: 'view',
            expires_in_days: 7,
        }),
        site.post(`/wp-mem/v1/sharing/pages/${pageB}/invites`, {
            email: 'reader@example.test',
            level: 'view',
            expires_in_days: 7,
        }),
    ]);

    // Both invites must resolve through wp_mem_sharing_invite_index and grant access.
    const reader = await site.login('reader');
    await reader.goto(invA.url);
    await expect(reader.locator('article h1')).toHaveText('Concurrent Invite Page A');
    await expect(reader.locator('.wm-doc-body')).toContainText('Alpha secret body.');

    await reader.goto(invB.url);
    await expect(reader.locator('article h1')).toHaveText('Concurrent Invite Page B');
    await expect(reader.locator('.wm-doc-body')).toContainText('Beta kept body.');

    // Revoke Page A while keeping Page B active; verify shared-with-me index reconciles accurately.
    await site.api('DELETE', `/wp-mem/v1/sharing/pages/${pageA}/invites/${invA.invite.id}`);

    const readerNonceRes = await reader.context().request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    await expect(readerNonceRes).toBeOK();
    const readerNonce = await readerNonceRes.text();

    const sharedRes = await reader.context().request.get('/', {
        params: { rest_route: '/wp-mem/v1/sharing/shared-with-me' },
        headers: { 'X-WP-Nonce': readerNonce },
    });
    await expect(sharedRes).toBeOK();
    const sharedAfter = await sharedRes.json();
    const sharedIds = (sharedAfter.pages || []).map((p) => Number(p.id));
    expect(sharedIds).not.toContain(pageA);
    expect(sharedIds).toContain(pageB);

    // Navigating back to revoked Page A fails closed; Page B stays readable.
    await site.open(reader, `read/${pageA}`);
    await expect(reader.locator('#wm-content')).not.toContainText('Alpha secret body.');
    await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);

    await site.open(reader, `read/${pageB}`);
    await expect(reader.locator('article h1')).toHaveText('Concurrent Invite Page B');
    await expect(reader.locator('.wm-doc-body')).toContainText('Beta kept body.');
});
