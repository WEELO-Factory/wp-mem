import { test, expect, openAccountMenu } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

function sidebarPanel(page, title) {
    return page
        .locator('#wm-sidebar .components-panel__body')
        .filter({ has: page.locator('.components-panel__body-toggle', { hasText: title }) });
}

async function openGuests(page) {
    await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Guests', exact: true }).click();
    await expect(page.locator('[data-wm-view="guests"]')).toBeVisible();
    await expect(page.locator('[data-wm-view="guests"] h1')).toHaveText('Guest access');
}

test('#358 revoking one accepted page from guest inventory removes it on refresh while keeping the second page usable', async ({
    page,
    site,
}) => {
    const pageA = await site.createPage('Client Alpha', BLOCK('Alpha confidential notes.'), { status: 'private' });
    const pageB = await site.createPage('Client Beta', BLOCK('Beta working notes.'), { status: 'private' });

    const invA = await site.post(`/wp-mem/v1/sharing/pages/${pageA}/invites`, {
        email: 'reader@example.test',
        level: 'view',
        expires_in_days: 7,
    });
    const invB = await site.post(`/wp-mem/v1/sharing/pages/${pageB}/invites`, {
        email: 'reader@example.test',
        level: 'edit',
        expires_in_days: 7,
    });

    // Reader accepts both invitations in their existing browser session.
    const reader = await site.login('reader');
    await reader.goto(invB.url);
    await expect(reader.locator('article h1')).toHaveText('Client Beta');
    await reader.goto(invA.url);
    await expect(reader.locator('article h1')).toHaveText('Client Alpha');
    await expect(sidebarPanel(reader, 'Shared')).toContainText('Client Alpha');
    await expect(sidebarPanel(reader, 'Shared')).toContainText('Client Beta');

    // Owner opens Guests inventory and revokes ONLY Client Alpha.
    await site.open(page, 'home');
    await openGuests(page);
    const guestCard = page.locator('[data-guest-key="user:3"]');
    await expect(guestCard).toBeVisible();
    await expect(guestCard).toContainText('Client Alpha');
    await expect(guestCard).toContainText('Client Beta');

    const alphaRow = guestCard.locator('[data-entry-id^="grant:' + pageA + ':"]');
    await expect(alphaRow).toContainText('Can view · Invited · Active');
    await alphaRow.getByRole('button', { name: /Revoke/ }).click();
    await expect(page.locator('.wm-notifications')).toContainText(/Revoked/i);
    await expect(alphaRow).toContainText('Ended (revoked)');

    await test.step('Refresh the guest\'s existing session on Client Alpha: page disappears and access is denied.', async () => {
        await reader.reload();
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('#wm-content')).not.toContainText('Alpha confidential notes.');
        await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);
        await expect(sidebarPanel(reader, 'Shared')).not.toContainText('Client Alpha');

        // Second page (Client Beta) remains visible and usable in the guest's session.
        await expect(sidebarPanel(reader, 'Shared')).toContainText('Client Beta');
        await sidebarPanel(reader, 'Shared').getByRole('button', { name: 'Client Beta', exact: true }).click();
        await expect(reader.locator('article h1')).toHaveText('Client Beta');
        await expect(reader.locator('.wm-doc-body')).toContainText('Beta working notes.');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toBeVisible();
    });
});

test('#358 cancelling a pending invite stops its link and removing all access clears remaining pages while keeping the account', async ({
    page,
    site,
}) => {
    const pendingPage = await site.createPage('Pending Proposal', BLOCK('Pending proposal text.'), { status: 'private' });
    const activePage = await site.createPage('Active Proposal', BLOCK('Active proposal text.'), {
        status: 'private',
        comment_status: 'open',
    });
    const secondPending = await site.createPage('Second Pending', BLOCK('Second pending text.'), { status: 'private' });

    const invPending = await site.post(`/wp-mem/v1/sharing/pages/${pendingPage}/invites`, {
        email: 'reader@example.test',
        level: 'view',
        expires_in_days: 7,
    });
    const invActive = await site.post(`/wp-mem/v1/sharing/pages/${activePage}/invites`, {
        email: 'reader@example.test',
        level: 'comment',
        expires_in_days: 7,
    });
    const invSecond = await site.post(`/wp-mem/v1/sharing/pages/${secondPending}/invites`, {
        email: 'reader@example.test',
        level: 'view',
        expires_in_days: 7,
    });

    const pendingToken = new URL(invPending.url).searchParams.get('wp_mem_invite');
    expect(pendingToken).toBeTruthy();

    // Reader redeems only Active Proposal.
    const reader = await site.login('reader');
    await reader.goto(invActive.url);
    await expect(reader.locator('article h1')).toHaveText('Active Proposal');

    let guestCard;
    let confirmModal;
    await test.step('Owner opens Guests inventory, confirms pending & active states and zero secret exposure.', async () => {
        await site.open(page, 'home');
        await openGuests(page);
        guestCard = page.locator('[data-guest-key="user:3"]');
        await expect(guestCard).toBeVisible();
        await expect(guestCard).toContainText('Pending Proposal');
        await expect(guestCard).toContainText('Active Proposal');
        await expect(guestCard).toContainText('Second Pending');
        expect(await page.locator('[data-wm-view="guests"]').innerHTML()).not.toContain(pendingToken);

        // Cancel the pending invitation on Pending Proposal.
        const pendingRow = guestCard.locator('[data-entry-id^="invite:' + pendingPage + ':"]');
        await expect(pendingRow).toContainText('Pending');
        await pendingRow.getByRole('button', { name: /Cancel invite/ }).click();
        await expect(pendingRow).toContainText('Ended (revoked)');

        // Guest attempts to open the cancelled invite URL -> rejected.
        await reader.goto(invPending.url);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('.wm-notifications')).toContainText(/revoked|invalid/i);
        await expect(reader.locator('#wm-content')).not.toContainText('Pending proposal text.');

        // Owner removes all remaining access for reader via the confirmation dialog.
        await guestCard.getByRole('button', { name: 'Remove all access', exact: true }).click();
        confirmModal = page.getByRole('dialog', { name: /Remove all access/i });
        await expect(confirmModal).toBeVisible();
        await confirmModal.getByRole('button', { name: 'Confirm removal', exact: true }).click();
        await expect(confirmModal).toBeHidden();
        await expect(page.locator('.wm-notifications')).toContainText(/Removed remaining access/i);
        await expect(guestCard.getByRole('button', { name: 'Remove all access', exact: true })).toHaveCount(0);

    });
    await test.step('Reader loses Active Proposal, cannot redeem Second Pending, and still retains their WordPress account/session.', async () => {
        await site.open(reader, 'read/' + activePage);
        await expect(reader.locator('#wm-content')).not.toContainText('Active proposal text.');
        await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);

        await reader.goto(invSecond.url);
        await expect(reader.locator('.wm-notifications')).toContainText(/revoked|invalid/i);

        await site.open(reader, 'home');
        await expect(reader.locator('#wm-content h1')).toContainText(/Good /);
    });
});

test('#358 non-owner cannot list or revoke guest access while authorized owner abilities update inventory state', async ({
    page,
    site,
}) => {
    const vaultPage = await site.createPage('Owner Vault', BLOCK('Vault secret body.'), { status: 'private' });

    let reader;
    let editor;
    let editorNonce;
    await test.step('Grant reader edit access on Owner Vault (page edit must never confer guest inventory rights).', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${vaultPage}/grants`, {
            email: 'reader@example.test',
            level: 'edit',
        });

        reader = await site.login('reader');
        await site.open(reader, 'home');
        await expect((await openAccountMenu(reader)).getByRole('menuitem', { name: 'Guests', exact: true })).toHaveCount(0);

        // Direct navigation to #/guests fails closed for reader.
        await site.open(reader, 'guests');
        await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
        await expect(reader.locator('#wm-content')).not.toContainText('Owner Vault');

        // Reader's REST Abilities calls are denied with 403.
        const readerNonce = await (await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const deniedList = await reader.request.get('/', {
            headers: { 'X-WP-Nonce': readerNonce },
            params: { rest_route: abilityRoute('list-guest-access') },
        });
        expect(deniedList.status()).toBe(403);

        const deniedRevoke = await reader.request.fetch('/', {
            method: 'DELETE',
            headers: { 'X-WP-Nonce': readerNonce },
            params: { rest_route: abilityRoute('revoke-guest-access'), 'input[email]': 'reader@example.test' },
        });
        expect(deniedRevoke.status()).toBe(403);

        editor = await site.login('editor');
        await site.open(editor, 'guests');
        editorNonce = await (await editor.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const editorList = await editor.request.get('/', {
            headers: { 'X-WP-Nonce': editorNonce },
            params: { rest_route: abilityRoute('list-guest-access'), 'input[pageId]': vaultPage },
        });
        expect(editorList.status()).toBe(403);
        await expect(editor.locator('#wm-content')).not.toContainText('Owner Vault');

    });
    let revoked;
    await test.step('Authorized owner lists and revokes via Abilities REST, reflected immediately in Guests UI and reader session.', async () => {
        const listed = await site.api('GET', abilityRoute('list-guest-access'));
        expect(listed.items.some((item) => item.pageId === vaultPage && item.state === 'active')).toBe(true);

        revoked = await site.api(
            'DELETE',
            abilityRoute('revoke-guest-access') + '?input[email]=' + encodeURIComponent('reader@example.test')
        );
        expect(revoked.complete).toBe(true);
        expect(revoked.revokedGrants).toBe(1);

        await site.open(page, 'guests');
        await expect(page.locator('[data-guest-key="user:3"]')).toContainText('Ended (revoked)');

        await site.open(reader, 'read/' + vaultPage);
        await expect(reader.locator('#wm-content')).not.toContainText('Vault secret body.');
        await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);
    });
});

test('#358 guest inventory lists and revokes mixed page and database access across owner and guest sessions', async ({
    page,
    site,
}) => {
    const sharedPageId = await site.createPage('Mixed358 Page', BLOCK('Mixed358 page content.'), {
        status: 'private',
    });
    const { database: activeDb } = await site.post('/wp-mem/v1/databases', {
        title: 'Mixed358 Active DB',
        visibility: 'private',
    });
    await site.post(`/wp-mem/v1/databases/${activeDb.id}/records`, {
        title: 'Mixed358 DB Row',
        visibility: 'workspace',
        fields: { status: 'To do', notes: 'Active DB row for external guest.' },
    });
    const { database: pendingDb } = await site.post('/wp-mem/v1/databases', {
        title: 'Mixed358 Pending DB',
        visibility: 'private',
    });

    const guestEmail = 'mixed-guest-358@example.test';
    const invPage = await site.post(`/wp-mem/v1/sharing/pages/${sharedPageId}/invites`, {
        email: guestEmail,
        level: 'view',
        expires_in_days: 7,
    });
    const invActiveDb = await site.post(`/wp-mem/v1/sharing/pages/${activeDb.id}/invites`, {
        email: guestEmail,
        level: 'edit',
        expires_in_days: 7,
    });
    const invPendingDb = await site.post(`/wp-mem/v1/sharing/pages/${pendingDb.id}/invites`, {
        email: guestEmail,
        level: 'view',
        expires_in_days: 7,
    });
    const pendingDbToken = new URL(invPendingDb.url).searchParams.get('wp_mem_invite');
    expect(pendingDbToken).toBeTruthy();

    let guest;
    await test.step('Fresh external guest onboards via page invite, then accepts the active database invite (leaving Pending DB pending).', async () => {
        guest = await site.visitor();
        await guest.goto(invPage.url);
        await expect(guest.locator('#wp-mem-guest-form')).toBeVisible();
        await guest.getByLabel('Your name').fill('Morgan Mixed Guest');
        await guest.getByLabel('Choose a password').fill('MixedGuestPass!2026');
        await guest.getByRole('button', { name: 'Create guest account' }).click();
        await expect(guest.locator('article h1')).toHaveText('Mixed358 Page');

        await guest.goto(invActiveDb.url);
        await expect(guest).toHaveURL(new RegExp(`#/database/${activeDb.id}$`));
        await expect(guest.getByRole('heading', { name: 'Mixed358 Active DB', level: 1 })).toBeVisible();
        await expect(guest.locator('#wm-content')).toContainText('Mixed358 DB Row');

    });
    let guestCard2;
    await test.step('Owner opens Guest access inventory: distinguishes Guest account and lists page + active DB + pending DB with no secret leak.', async () => {
        await site.open(page, 'home');
        await openGuests(page);
        const guestCard = page.locator('[data-guest-key]').filter({ hasText: guestEmail });
        await expect(guestCard).toBeVisible();
        await expect(guestCard).toContainText('Guest account');
        await expect(page.locator('[data-wm-view="guests"]')).not.toContainText(pendingDbToken);

        const pageRow = guestCard.locator('[data-entry-id^="grant:' + sharedPageId + ':"]');
        const activeDbRow = guestCard.locator('[data-entry-id^="grant:' + activeDb.id + ':"]');
        const pendingDbRow = guestCard.locator('[data-entry-id^="invite:' + pendingDb.id + ':"]');
        await expect(pageRow).toContainText('Page · Can view · Invited · Active');
        await expect(activeDbRow).toContainText('Database · Can edit · Invited · Active');
        await expect(pendingDbRow).toContainText('Database · Can view · Invited · Pending');

        // Clicking the database item in the guest inventory routes to #/database/{id}.
        await activeDbRow.getByRole('button', { name: 'Mixed358 Active DB', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`#/database/${activeDb.id}$`));
        await expect(page.getByRole('heading', { name: 'Mixed358 Active DB', level: 1 })).toBeVisible();

        // Return to Guests inventory and revoke ONLY the active database grant.
        await openGuests(page);
        guestCard2 = page.locator('[data-guest-key]').filter({ hasText: guestEmail });
        const activeDbRow2 = guestCard2.locator('[data-entry-id^="grant:' + activeDb.id + ':"]');
        await activeDbRow2.getByRole('button', { name: /Revoke/ }).click();
        await expect(page.locator('.wm-notifications')).toContainText(/Revoked/i);
        await expect(activeDbRow2).toContainText('Ended (revoked)');

    });
    await test.step('Guest\'s open database session immediately loses DB access on reload, while the shared page stays usable.', async () => {
        await guest.reload();
        await expect(guest.locator('#wm-sidebar')).toBeVisible();
        await expect(guest.locator('#wm-content')).not.toContainText('Mixed358 DB Row');
        await expect(guest.locator('#wm-content')).toContainText(/not available|permission|do not have access|failed/i);

        await site.open(guest, 'read/' + sharedPageId);
        await expect(guest.locator('article h1')).toHaveText('Mixed358 Page');
        await expect(guest.locator('.wm-doc-body')).toContainText('Mixed358 page content.');

    });
    await test.step('Owner clicks Remove all access -> revokes remaining page grant + pending DB invite while preserving guest\'s WP account.', async () => {
        await guestCard2.getByRole('button', { name: 'Remove all access', exact: true }).click();
        const confirmModal = page.getByRole('dialog', { name: /Remove all access/i });
        await expect(confirmModal).toBeVisible();
        await confirmModal.getByRole('button', { name: 'Confirm removal', exact: true }).click();
        await expect(confirmModal).toBeHidden();
        await expect(page.locator('.wm-notifications')).toContainText(/Removed remaining access/i);
        await expect(guestCard2.getByRole('button', { name: 'Remove all access', exact: true })).toHaveCount(0);

        // Verify guest loses the remaining page, cannot redeem pending DB invite, and retains their WP account/session.
        await guest.reload();
        await expect(guest.locator('#wm-content')).not.toContainText('Mixed358 page content.');
        await expect(guest.locator('#wm-content')).toContainText(/not available|permission|failed/i);

        await guest.goto(invPendingDb.url);
        await expect(guest.locator('#wm-sidebar')).toBeVisible();
        await expect(guest.locator('.wm-notifications')).toContainText(/revoked|invalid/i);

        await site.open(guest, 'home');
        await expect(guest.locator('#wm-content h1')).toContainText(/Good /);

    });
    await test.step('Owner Abilities REST confirms zero open access remaining for this guest across all types.', async () => {
        const ownerInventory = await site.api('GET', abilityRoute('list-guest-access') + '?input[guest]=' + encodeURIComponent(guestEmail));
        const remainingOpen = ownerInventory.items.filter((i) => i.state === 'active' || i.state === 'pending');
        expect(remainingOpen).toEqual([]);

    });
    await test.step('Non-owner manager (editor) cannot list or revoke Admin\'s database guest access.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${activeDb.id}/grants`, {
            email: 'reader@example.test',
            level: 'view',
        });
        const editor = await site.login('editor');
        const editorNonce = await (await editor.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const editorDbList = await editor.request.get('/', {
            headers: { 'X-WP-Nonce': editorNonce },
            params: { rest_route: abilityRoute('list-guest-access'), 'input[pageId]': String(activeDb.id) },
        });
        expect(editorDbList.status()).toBe(403);
        const editorRevoke = await editor.request.fetch('/', {
            method: 'DELETE',
            headers: { 'X-WP-Nonce': editorNonce },
            params: { rest_route: abilityRoute('revoke-guest-access'), 'input[email]': 'reader@example.test' },
        });
        expect(editorRevoke.ok()).toBe(true);
        expect((await editorRevoke.json()).revokedCount).toBe(0);
        const ownerDbInventory = await site.api('GET', abilityRoute('list-guest-access') + '?input[pageId]=' + activeDb.id);
        expect(ownerDbInventory.items.some((i) => i.guestEmail === 'reader@example.test' && i.state === 'active')).toBe(true);
    });
});
