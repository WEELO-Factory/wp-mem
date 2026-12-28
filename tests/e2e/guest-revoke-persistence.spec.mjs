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
