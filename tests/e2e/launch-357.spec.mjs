import { test, expect } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function openShareDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share page' });
    await expect(dialog).toBeVisible();
    return dialog;
}

function extractInviteUrl(mail) {
    const match = String(mail?.message || '').match(/https?:\/\/[^\s]+wp_mem_invite=[^\s]+/);
    expect(match, 'Invite URL inside captured email').toBeTruthy();
    return match[0];
}

test('#357 fresh email recipient completes guest onboarding from captured mail, comments, signs out and returns', async ({
    page,
    site,
}) => {
    const sharedId = await site.createPage(
        'Client Review Brief 357',
        BLOCK('Shared brief body for external reviewer.'),
        { status: 'private', comment_status: 'open' }
    );

    const guestEmail = 'fresh-guest-357@example.test';
    const guestPass = 'GuestReviewPass!2026';

    await site.open(page, 'read/' + sharedId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('comment');
    await shareDialog.getByLabel('Email address').fill(guestEmail);
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText(guestEmail + ' · pending');

    // Follow the captured invitation email in a new logged-out browser session.
    const inviteMail = site.mail().find((m) => m.to === guestEmail && String(m.message).includes('wp_mem_invite='));
    expect(inviteMail, 'Captured invitation mail').toBeTruthy();
    expect(inviteMail.message).not.toContain('Client Review Brief 357');
    const inviteUrl = extractInviteUrl(inviteMail);

    const guest = await site.visitor();
    await guest.goto(inviteUrl);
    await expect(guest.locator('#wp-mem-guest-form')).toBeVisible();
    await expect(guest.locator('#wp_mem_invited_email')).toHaveValue(guestEmail);

    await guest.getByLabel('Your name').fill('Casey Reviewer');
    await guest.getByLabel('Choose a password').fill(guestPass);
    await guest.getByRole('button', { name: 'Create guest account' }).click();

    // Guest lands on the granted page and can perform only the granted comment action.
    await expect(guest.locator('#wm-sidebar')).toBeVisible();
    await expect(guest.locator('article h1')).toHaveText('Client Review Brief 357');
    await expect(guest.locator('.wm-doc-body')).toContainText('Shared brief body for external reviewer.');
    await expect(guest.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
    await expect(guest.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);

    await guest.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    const discuss = guest.getByRole('dialog', { name: 'Discuss' });
    await expect(discuss).toBeVisible();
    await expect(discuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
    await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Looks great from external review.');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss).toContainText('Looks great from external review.');
    await discuss.getByRole('button', { name: 'Close' }).click();

    // Sign out and return later using the newly established guest credentials.
    await guest.locator('#wp-mem-switch').getByRole('link', { name: 'Log out' }).click();
    await expect(guest.locator('#loginform')).toBeVisible();
    await guest.locator('#user_login').fill(guestEmail);
    await guest.locator('#user_pass').fill(guestPass);
    await guest.locator('#wp-submit').click();

    await expect(guest.locator('#wm-sidebar')).toBeVisible();
    await expect(guest.locator('#wm-tree')).toContainText('Client Review Brief 357');
    await guest.locator('#wm-tree').getByRole('button', { name: 'Client Review Brief 357', exact: true }).click();
    await expect(guest.locator('article h1')).toHaveText('Client Review Brief 357');
    await guest.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    await expect(guest.getByRole('dialog', { name: 'Discuss' })).toContainText('Looks great from external review.');
});

test('#357 guest is isolated from private parent, child, sibling, search, sidebar and member admin while wrong accounts cannot redeem', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage('Private Parent 357', BLOCK('SecretParentBody357'), { status: 'private' });
    const sharedId = await site.createPage('Shared Proposal 357', BLOCK('SharedProposalBody357'), {
        status: 'private',
        parent: parentId,
    });
    const childId = await site.createPage('Private Child 357', BLOCK('SecretChildBody357'), {
        status: 'private',
        parent: sharedId,
    });
    const siblingId = await site.createPage('Private Sibling 357', BLOCK('SecretSiblingBody357'), {
        status: 'private',
        parent: parentId,
    });

    const guestEmail = 'scoped-guest-357@example.test';

    await site.open(page, 'read/' + sharedId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill(guestEmail);
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText(guestEmail + ' · pending');

    const inviteMail = site.mail().find((m) => m.to === guestEmail && String(m.message).includes('wp_mem_invite='));
    const inviteUrl = extractInviteUrl(inviteMail);

    // Another signed-in account cannot redeem an invitation bound to scoped-guest-357@example.test.
    const editor = await site.login('editor');
    await editor.goto(inviteUrl);
    await expect(editor.locator('#wm-sidebar')).toBeVisible();
    await expect(editor.locator('.wm-notifications')).toContainText('different email address');
    const state = await site.api('GET', '/wp-mem/v1/sharing/pages/' + sharedId);
    const invite = state.invites.find(({ email }) => email === guestEmail);
    expect(invite).toBeTruthy();
    const editorNonce = await (await editor.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    const inspect = await editor.request.get('/', {
        headers: { 'X-WP-Nonce': editorNonce },
        params: { rest_route: '/wp-mem/v1/sharing/pages/' + sharedId + '/invites/' + invite.id },
    });
    expect(inspect.status()).toBe(403);
    expect(await inspect.text()).not.toContain(guestEmail);


    // Fresh guest completes onboarding and sees strictly the shared page.
    const guest = await site.visitor();
    await guest.goto(inviteUrl);
    await expect(guest.locator('#wp-mem-guest-form')).toBeVisible();
    await guest.getByLabel('Your name').fill('Scoped Reviewer');
    await guest.getByLabel('Choose a password').fill('ScopedGuestPass!2026');
    await guest.getByRole('button', { name: 'Create guest account' }).click();

    await expect(guest.locator('#wm-sidebar')).toBeVisible();
    await expect(guest.locator('article h1')).toHaveText('Shared Proposal 357');
    await expect(guest.locator('#wm-breadcrumbs')).not.toContainText('Private Parent 357');
    await expect(guest.locator('#wm-tree')).toContainText('Shared Proposal 357');
    await expect(guest.locator('#wm-tree')).not.toContainText('Private Parent 357');
    await expect(guest.locator('#wm-tree')).not.toContainText('Private Child 357');
    await expect(guest.locator('#wm-tree')).not.toContainText('Private Sibling 357');

    // Direct workspace URL and direct WordPress URL to unshared private pages stay closed.
    await site.open(guest, 'read/' + siblingId);
    await expect(guest.locator('#wm-content')).not.toContainText('SecretSiblingBody357');
    await expect(guest.locator('#wm-content')).toContainText(/not available|permission|failed/i);

    await site.open(guest, 'read/' + childId);
    await expect(guest.locator('#wm-content')).not.toContainText('SecretChildBody357');

    const directSibling = await guest.goto('/?page_id=' + siblingId);
    expect(directSibling.status()).toBe(404);
    await expect(guest.locator('body')).not.toContainText('SecretSiblingBody357');

    // Search does not leak private siblings, parents, or children.
    await site.open(guest, 'read/' + sharedId);
    await guest.locator('#wm-sidebar').getByRole('button', { name: 'Search', exact: true }).click();
    const searchDialog = guest.getByRole('dialog', { name: /search/i });
    await expect(searchDialog).toBeVisible();
    await searchDialog.getByRole('searchbox').fill('SecretSiblingBody357');
    await expect(searchDialog).not.toContainText('Private Sibling 357');
    await searchDialog.getByRole('button', { name: 'Close' }).click();

    // Member administration is denied.
    const usersAdmin = await guest.goto('/wp-admin/users.php');
    expect(usersAdmin.status()).toBe(403);
    await expect(guest.locator('body')).toContainText(/not allowed/i);
});

test('#357 existing account signs in without duplicate onboarding and revoked invitation is rejected', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage('Existing & Revoked Test 357', BLOCK('Controlled page body 357.'), {
        status: 'private',
    });

    await site.open(page, 'read/' + pageId);
    const shareDialog = await openShareDialog(page);

    // 1. Invite an existing workspace account (reader@example.test).
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText('reader@example.test · pending');

    const existingMail = site
        .mail()
        .find((m) => m.to === 'reader@example.test' && String(m.message).includes('wp_mem_invite='));
    const existingInviteUrl = extractInviteUrl(existingMail);

    // Logged-out visitor following an existing user's invite is sent to standard sign-in (no guest signup form).
    const readerBrowser = await site.visitor();
    await readerBrowser.goto(existingInviteUrl);
    await expect(readerBrowser.locator('#loginform')).toBeVisible();
    await expect(readerBrowser.locator('#wp-mem-guest-form')).toHaveCount(0);
    await expect(readerBrowser.locator('.message')).toContainText(/already exists/i);

    await readerBrowser.locator('#user_login').fill('reader');
    await readerBrowser.locator('#user_pass').fill(process.env.WP_MEM_E2E_PASSWORD);
    await readerBrowser.locator('#wp-submit').click();

    await expect(readerBrowser.locator('#wm-sidebar')).toBeVisible();
    await expect(readerBrowser.locator('article h1')).toHaveText('Existing & Revoked Test 357');
    await expect(readerBrowser.locator('.wm-doc-body')).toContainText('Controlled page body 357.');

    // 2. Invite a fresh address, then revoke the pending invitation before onboarding.
    const revokedEmail = 'revoked-guest-357@example.test';
    await shareDialog.getByLabel('Email address').fill(revokedEmail);
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText(revokedEmail + ' · pending');

    const revokedMail = site
        .mail()
        .find((m) => m.to === revokedEmail && String(m.message).includes('wp_mem_invite='));
    const revokedUrl = extractInviteUrl(revokedMail);

    const revokedRow = shareDialog.locator('span', { hasText: revokedEmail + ' · pending' }).locator('..');
    await revokedRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(shareDialog).not.toContainText(revokedEmail);

    const visitor = await site.visitor();
    const response = await visitor.goto(revokedUrl);
    expect(response.status()).toBe(403);
    await expect(visitor.locator('#wp-mem-guest-form')).toHaveCount(0);
    await expect(visitor.locator('#login_error')).toContainText(/revoked|invalid/i);
});
