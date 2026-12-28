import { execFileSync } from 'node:child_process';
import { test, expect, fillFreshLogin, openAccountMenu } from './fixtures.mjs';
import { PDF_BYTES } from './media.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function openShareDialog(page, title = 'Share page') {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: title });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function getNonce(sessionPage) {
    const res = await sessionPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    expect(res.ok(), 'Fetch REST nonce for user session').toBe(true);
    return res.text();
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
    await (await openAccountMenu(guest)).getByRole('menuitem', { name: 'Log out' }).click();
    await expect(guest.locator('#loginform')).toBeVisible();
    await fillFreshLogin(guest, guestEmail, guestPass);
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

    // Attach one PDF to the shared page and one to the private sibling to verify media lookup parity.
    const adminNonce = await getNonce(page);
    const attachPdf = async (targetPageId, filename, title) => {
        const res = await page.request.post('/', {
            headers: { 'X-WP-Nonce': adminNonce },
            params: { rest_route: '/wp-abilities/v1/abilities/wp-mem/attach-file/run' },
            data: {
                input: {
                    pageId: targetPageId,
                    upload: { filename, contentBase64: PDF_BYTES.toString('base64'), title },
                    label: title,
                },
            },
        });
        expect(res.ok(), 'Attach PDF fixture to ' + title).toBe(true);
        return (await res.json()).attachment;
    };
    const sharedAtt = await attachPdf(sharedId, 'shared-357.pdf', 'Shared357 Attachment');
    const siblingAtt = await attachPdf(siblingId, 'sibling-357.pdf', 'Sibling357 Secret Attachment');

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

    // Authorized attachment lookup succeeds for scoped guest; edit context and sibling attachment stay 403.
    const guestNonce = await getNonce(guest);
    const sharedMediaRes = await guest.request.get('/', {
        headers: { 'X-WP-Nonce': guestNonce },
        params: { rest_route: '/wp/v2/media/' + sharedAtt.id },
    });
    expect(sharedMediaRes.status()).toBe(200);
    expect((await sharedMediaRes.json()).id).toBe(sharedAtt.id);
    const sharedMediaEditRes = await guest.request.get('/', {
        headers: { 'X-WP-Nonce': guestNonce },
        params: { rest_route: '/wp/v2/media/' + sharedAtt.id, context: 'edit' },
    });
    expect(sharedMediaEditRes.status()).toBe(403);
    const siblingMediaRes = await guest.request.get('/', {
        headers: { 'X-WP-Nonce': guestNonce },
        params: { rest_route: '/wp/v2/media/' + siblingAtt.id },
    });
    expect(siblingMediaRes.status()).toBe(403);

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

    await fillFreshLogin(readerBrowser, 'reader');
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

test('#357 database invitations and share links open the database route for new guests and existing members while enforcing scope and revocation', async ({
    page,
    site,
}) => {
    // Seed target private database with 1 workspace row and 1 private row, plus unshared private controls.
    const { database: db } = await site.post('/wp-mem/v1/databases', {
        title: 'Client Tracker 357',
        visibility: 'private',
    });
    await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'Shared Row 357',
        visibility: 'workspace',
        fields: { status: 'To do', notes: 'Visible to invited database collaborator.' },
    });
    await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'Secret Row 357',
        visibility: 'private',
        fields: { status: 'Review', notes: 'Hidden owner-only row.' },
    });
    const { database: unsharedDb } = await site.post('/wp-mem/v1/databases', {
        title: 'Unshared Vault 357',
        visibility: 'private',
    });
    const unsharedPageId = await site.createPage('Unshared Brief 357', BLOCK('SecretUnsharedPage357'), {
        status: 'private',
    });

    const freshGuestEmail = 'db-guest-357@example.test';
    const freshGuestPass = 'DbGuestPass!2026';

    // Owner opens Share database dialog, confirms database options, invites fresh guest & existing member, and creates share link.
    await site.open(page, 'database/' + db.id);
    await expect(page.getByRole('heading', { name: 'Client Tracker 357', level: 1 })).toBeVisible();
    const shareDialog = await openShareDialog(page, 'Share database');
    await expect(shareDialog).toContainText('scoped to this database');
    await expect(shareDialog.getByLabel('Access', { exact: true }).locator('option[value="comment"]')).toHaveCount(0);

    await shareDialog.getByLabel('Access', { exact: true }).selectOption('edit');
    await shareDialog.getByLabel('Email address').fill(freshGuestEmail);
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText(freshGuestEmail + ' · pending');

    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText('reader@example.test · pending');

    await shareDialog.getByLabel('Link label (optional)').fill('DB Link 357');
    await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
    const linkInput = shareDialog.getByLabel('Copy this link before closing');
    await expect(linkInput).toHaveValue(/wp_mem_share=/);
    const dbLinkUrl = await linkInput.inputValue();
    expect(dbLinkUrl).toContain('wp_mem_share=');
    expect(dbLinkUrl).toContain('wp_mem_page=' + db.id);

    const freshMail = site.mail().find((m) => m.to === freshGuestEmail && String(m.message).includes('wp_mem_invite='));
    expect(freshMail, 'Captured database invitation email').toBeTruthy();
    expect(freshMail.message).not.toContain('Client Tracker 357');
    const freshInviteUrl = extractInviteUrl(freshMail);

    const readerMail = site.mail().find((m) => m.to === 'reader@example.test' && String(m.message).includes('wp_mem_invite='));
    expect(readerMail, 'Captured existing-member database invite').toBeTruthy();
    const readerInviteUrl = extractInviteUrl(readerMail);

    // Wrong signed-in account cannot redeem the fresh guest's database invitation.
    const editor = await site.login('editor');
    await editor.goto(freshInviteUrl);
    await expect(editor.locator('#wm-sidebar')).toBeVisible();
    await expect(editor.locator('.wm-notifications')).toContainText('different email address');

    // Fresh guest completes onboarding and lands directly on #/database/{id} with scoped edit rights.
    const guest = await site.visitor();
    await guest.goto(freshInviteUrl);
    await expect(guest.locator('#wp-mem-guest-form')).toBeVisible();
    await expect(guest.locator('#wp-mem-guest-form')).toContainText('Edit one shared database');
    await guest.getByLabel('Your name').fill('Dana DB Guest');
    await guest.getByLabel('Choose a password').fill(freshGuestPass);
    await guest.getByRole('button', { name: 'Create guest account' }).click();

    await expect(guest.locator('#wm-sidebar')).toBeVisible();
    await expect(guest).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(guest.getByRole('heading', { name: 'Client Tracker 357', level: 1 })).toBeVisible();
    await expect(guest.locator('#wm-content')).toContainText('Shared Row 357');
    await expect(guest.locator('#wm-content')).not.toContainText('Secret Row 357');

    // Database guest creates and reopens their own draft record inside the invited database.
    await guest.getByRole('button', { name: 'New record' }).click();
    const newRecDialog = guest.getByRole('dialog', { name: 'New record' });
    await expect(newRecDialog).toBeVisible();
    await newRecDialog.getByLabel('Title', { exact: true }).fill('Guest Draft Row 357');
    await newRecDialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(newRecDialog).toBeHidden();
    await expect(guest.locator('#wm-content')).toContainText('Guest Draft Row 357');
    await guest.locator('#wm-content').getByRole('button', { name: 'Guest Draft Row 357', exact: true }).click();
    await expect(guest.locator('article h1')).toHaveText('Guest Draft Row 357');

    // Scoped database guest cannot see unshared databases, pages, site member directory, or user admin.
    const guestNonce = await getNonce(guest);
    const guestDbRes = await guest.request.get('/', {
        headers: { 'X-WP-Nonce': guestNonce },
        params: { rest_route: `/wp-mem/v1/databases/${db.id}` },
    });
    expect(guestDbRes.ok()).toBe(true);
    const guestDbData = await guestDbRes.json();
    expect(guestDbData.people.map((p) => p.name)).toEqual(['Dana DB Guest']);

    expect(
        (await guest.request.get('/', {
            headers: { 'X-WP-Nonce': guestNonce },
            params: { rest_route: `/wp-mem/v1/databases/${unsharedDb.id}` },
        })).status()
    ).toBe(403);
    expect(
        (await guest.request.get('/', {
            headers: { 'X-WP-Nonce': guestNonce },
            params: { rest_route: `/wp-mem/v1/document/${unsharedPageId}` },
        })).status()
    ).toBe(403);
    const usersAdmin = await guest.goto('/wp-admin/users.php');
    expect(usersAdmin.status()).toBe(403);

    // Replaying the redeemed database invite URL is rejected.
    const replayVisitor = await site.visitor();
    const replayRes = await replayVisitor.goto(freshInviteUrl);
    expect(replayRes.status()).toBe(403);
    await expect(replayVisitor.locator('#wp-mem-guest-form')).toHaveCount(0);

    // Existing member follows database invite -> standard sign-in (no guest signup) -> opens #/database/{id}.
    const readerBrowser = await site.visitor();
    await readerBrowser.goto(readerInviteUrl);
    await expect(readerBrowser.locator('#loginform')).toBeVisible();
    await expect(readerBrowser.locator('#wp-mem-guest-form')).toHaveCount(0);
    await fillFreshLogin(readerBrowser, 'reader');
    await readerBrowser.locator('#wp-submit').click();

    await expect(readerBrowser.locator('#wm-sidebar')).toBeVisible();
    await expect(readerBrowser).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(readerBrowser.getByRole('heading', { name: 'Client Tracker 357', level: 1 })).toBeVisible();
    await expect(readerBrowser.locator('#wm-content')).toContainText('Shared Row 357');
    await expect(readerBrowser.locator('#wm-content')).not.toContainText('Secret Row 357');
    await expect(readerBrowser.getByRole('button', { name: 'New record' })).toHaveCount(0);

    // Revoke reader's invite grant, then verify the database share link ALSO redeems and opens #/database/{id}.
    await shareDialog.getByRole('button', { name: 'Close' }).click();
    await site.open(page, 'database/' + db.id);
    const shareDialog2 = await openShareDialog(page, 'Share database');
    const readerGrantRow = shareDialog2.locator('span', { hasText: 'reader · view' }).locator('..');
    await readerGrantRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(shareDialog2).not.toContainText('reader · view');

    await site.open(readerBrowser, 'home');
    await readerBrowser.goto(dbLinkUrl);
    await expect(readerBrowser).toHaveURL(new RegExp(`#/database/${db.id}$`));
    await expect(readerBrowser.getByRole('heading', { name: 'Client Tracker 357', level: 1 })).toBeVisible();
    await expect(readerBrowser.locator('#wm-content')).toContainText('Shared Row 357');

    // Revoke the fresh guest's grant and share link -> both immediately lose database access.
    const guestGrantRow = shareDialog2.locator('span', { hasText: 'Dana DB Guest · edit' }).locator('..');
    await guestGrantRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(shareDialog2).not.toContainText('Dana DB Guest · edit');
    const linkRow = shareDialog2.locator('span', { hasText: 'DB Link 357 · view' }).locator('..');
    await linkRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(shareDialog2).not.toContainText('DB Link 357 · view');

    await site.open(guest, 'database/' + db.id);
    await expect(guest.locator('#wm-content')).not.toContainText('Shared Row 357');
    await expect(guest.locator('#wm-content')).not.toContainText('Guest Draft Row 357');
    expect(
        (await guest.request.get('/', {
            headers: { 'X-WP-Nonce': guestNonce },
            params: { rest_route: `/wp-mem/v1/databases/${db.id}` },
        })).status()
    ).toBe(403);
});

test('#357 extra guest capabilities keep Internal pages isolated and mention discovery never enumerates site users (#547, #554)', async ({
    page,
    site,
    server,
}) => {
    const sharedId = await site.createPage(
        'External Brief 547',
        BLOCK('Granted private brief content 547.'),
        { status: 'private', comment_status: 'open' }
    );
    const internalId = await site.createPage(
        'Internal Handbook 547',
        BLOCK('InternalOnlySecret547'),
        { status: 'private', comment_status: 'open', meta: { _wp_mem_audience: 'internal' } }
    );
    const { database: db } = await site.post('/wp-mem/v1/databases', {
        title: 'Guest Mentions DB 554',
        visibility: 'private',
    });

    // Confirm ordinary subscriber (reader) CAN read the Internal page.
    const reader = await site.login('reader');
    await site.open(reader, 'read/' + internalId);
    await expect(reader.locator('article h1')).toHaveText('Internal Handbook 547');
    await expect(reader.locator('.wm-doc-body')).toContainText('InternalOnlySecret547');

    // Invite a view-only guest to the private page, complete onboarding, and also grant view access on the database.
    const viewGuestEmail = 'view-guest-547@example.test';
    await site.open(page, 'read/' + sharedId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill(viewGuestEmail);
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText(viewGuestEmail + ' · pending');
    const viewMail = site.mail().find((m) => m.to === viewGuestEmail && String(m.message).includes('wp_mem_invite='));
    const viewInviteUrl = extractInviteUrl(viewMail);

    const viewGuest = await site.visitor();
    await viewGuest.goto(viewInviteUrl);
    await expect(viewGuest.locator('#wp-mem-guest-form')).toBeVisible();
    await viewGuest.getByLabel('Your name').fill('View Guest 547');
    await viewGuest.getByLabel('Choose a password').fill('ViewGuestPass!547');
    await viewGuest.getByRole('button', { name: 'Create guest account' }).click();
    await expect(viewGuest.locator('article h1')).toHaveText('External Brief 547');

    // Add upload_files directly to the guest account while keeping the guest marker intact (#547).
    const viewGuestInfo = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                `
                    $_SERVER['HTTP_HOST'] = '127.0.0.1';
                    $_SERVER['SERVER_PORT'] = 80;
                    $_SERVER['REQUEST_URI'] = '/';
                    require getcwd() . '/wordpress/wp-load.php';
                    $user = get_user_by('email', $argv[1]);
                    if (!$user) { fwrite(STDERR, "missing guest\\n"); exit(1); }
                    $user->add_cap('upload_files');
                    clean_user_cache($user->ID);
                    echo json_encode([
                        'id' => (int) $user->ID,
                        'hasUpload' => user_can($user->ID, 'upload_files'),
                        'isScopedGuest' => wp_mem_guest_is_scoped_guest($user->ID),
                    ]);
                `,
                viewGuestEmail,
            ],
            {
                cwd: process.env.WP_MEM_E2E_ROOT,
                env: { ...process.env, WP_MEM_E2E_STATE: server.state },
                encoding: 'utf8',
            }
        )
    );
    expect(viewGuestInfo.hasUpload).toBe(true);
    expect(viewGuestInfo.isScopedGuest).toBe(true);

    // Grant view access on the database so we can verify database mention discovery denial too (#554).
    await site.post(`/wp-mem/v1/sharing/pages/${db.id}/grants`, {
        user_id: viewGuestInfo.id,
        level: 'view',
    });

    // #547: Guest with upload_files STILL cannot read the ungranted Internal page (workspace, direct URL, or REST).
    await site.open(viewGuest, 'read/' + internalId);
    await expect(viewGuest.locator('#wm-content')).not.toContainText('InternalOnlySecret547');
    await expect(viewGuest.locator('#wm-content')).toContainText(/not available|permission|failed/i);

    const directInternal = await viewGuest.goto('/?page_id=' + internalId);
    expect(directInternal.status()).toBe(404);
    await expect(viewGuest.locator('body')).not.toContainText('InternalOnlySecret547');

    // #554: View-only guest gets 403 on /wp/v2/users, /sharing/mentions, /mentions/suggest, and MCP suggest-mentions.
    await site.open(viewGuest, 'read/' + sharedId);
    await expect(viewGuest.locator('article h1')).toHaveText('External Brief 547');
    const viewNonce = await getNonce(viewGuest);
    for (const [route, extra] of [
        ['/wp/v2/users', {}],
        ['/wp-mem/v1/sharing/mentions', { page_id: String(sharedId) }],
        ['/wp-mem/v1/sharing/mentions', { page_id: String(db.id) }],
        ['/wp-mem/v1/mentions/suggest', { page_id: String(sharedId), scope: 'comment' }],
        ['/wp-mem/v1/mentions/suggest', { page_id: String(db.id), scope: 'comment' }],
        ['/wp-mem/v1/mentions/suggest', {}],
        ['/wp-abilities/v1/abilities/wp-mem/suggest-mentions/run', { 'input[pageId]': String(sharedId) }],
        ['/wp-abilities/v1/abilities/wp-mem/suggest-mentions/run', { 'input[pageId]': String(db.id) }],
    ]) {
        const res = await viewGuest.request.get('/', {
            headers: { 'X-WP-Nonce': viewNonce },
            params: { rest_route: route, ...extra },
        });
        expect(res.status(), `Expected 403 for view guest on ${route}`).toBe(403);
    }

    // #554: Comment-level guest on the granted Internal page uses Discuss @mentions without seeing any other site users.
    const commentGuestEmail = 'comment-guest-554@example.test';
    await site.open(page, 'read/' + internalId);
    const intShareDialog = await openShareDialog(page);
    await intShareDialog.getByLabel('Access', { exact: true }).selectOption('comment');
    await intShareDialog.getByLabel('Email address').fill(commentGuestEmail);
    await intShareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(intShareDialog).toContainText(commentGuestEmail + ' · pending');
    const commentMail = site.mail().find((m) => m.to === commentGuestEmail && String(m.message).includes('wp_mem_invite='));
    const commentInviteUrl = extractInviteUrl(commentMail);

    const commentGuest = await site.visitor();
    await commentGuest.goto(commentInviteUrl);
    await expect(commentGuest.locator('#wp-mem-guest-form')).toBeVisible();
    await commentGuest.getByLabel('Your name').fill('Guest Commenter 554');
    await commentGuest.getByLabel('Choose a password').fill('CommentGuest!554');
    await commentGuest.getByRole('button', { name: 'Create guest account' }).click();
    await expect(commentGuest.locator('article h1')).toHaveText('Internal Handbook 547');

    // Open Discuss composer and type "@" — mention menu shows self/page/dates, NEVER admin, editor, or reader.
    await commentGuest.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    const discuss = commentGuest.getByRole('dialog', { name: 'Discuss' });
    await expect(discuss).toBeVisible();
    const textbox = discuss.getByRole('textbox', { name: 'Post comment' });
    await textbox.fill('@');
    const menu = discuss.getByLabel('Mention suggestions');
    await expect(menu).toBeVisible();
    await expect(menu).toContainText('Guest Commenter 554');
    await expect(menu).toContainText('Internal Handbook 547');
    await expect(menu).not.toContainText(/\badmin\b/i);
    await expect(menu).not.toContainText(/\beditor\b/i);
    await expect(menu).not.toContainText(/\breader\b/i);

    // Direct REST call on granted Internal page confirms self-only people[] and zero other users.
    const commentNonce = await getNonce(commentGuest);
    const commentMentionsRes = await commentGuest.request.get('/', {
        headers: { 'X-WP-Nonce': commentNonce },
        params: { rest_route: '/wp-mem/v1/sharing/mentions', page_id: String(internalId), scope: 'comment', q: '' },
    });
    expect(commentMentionsRes.status()).toBe(200);
    const commentMentionsData = await commentMentionsRes.json();
    expect(commentMentionsData.people.map((p) => p.label)).toEqual(['Guest Commenter 554']);
});
