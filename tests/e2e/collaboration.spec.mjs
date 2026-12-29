import { test, expect, fillFreshLogin } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

async function reloadWorkspace(page) {
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
}

async function openShareDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share page' });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function openDiscussDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    const dialog = page.getByRole('dialog', { name: 'Discuss' });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function typeComposerMention(dialog, label, prefix, query, suggestionName) {
    const box = dialog.getByRole('textbox', { name: label });
    await box.click();
    if (prefix) {
        await box.pressSequentially(prefix);
    }
    await box.pressSequentially('@' + query);
    const menu = dialog.getByLabel('Mention suggestions');
    await expect(menu).toBeVisible();
    const option = menu.getByRole('menuitem', { name: suggestionName });
    await expect(option).toBeVisible();
    await option.click();
    await expect(dialog.getByRole('button', { name: new RegExp(`Remove mention · ${escapeRegExp(suggestionName)}`) })).toBeVisible();
}

function escapeRegExp(value) {
    return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

async function selectPhraseInDocBody(page, phrase) {
    await expect(page.locator('.wm-doc-body')).toContainText(phrase);
    const selected = await page.evaluate((target) => {
        const root = document.querySelector('.wm-doc-body');
        if (!root) return false;
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            const index = node.data.indexOf(target);
            if (index >= 0) {
                const range = document.createRange();
                range.setStart(node, index);
                range.setEnd(node, index + target.length);
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
                return sel.toString().trim() === target;
            }
        }
        return false;
    }, phrase);
    expect(selected, `Select "${phrase}" inside .wm-doc-body`).toBe(true);
}

// #59 — Share a page through a permission-aware link

test('#59 permission-aware view and comment links enforce scoped access', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Quarterly Forecast',
        BLOCK('Confidential Q4 forecast numbers.'),
        { status: 'private', comment_status: 'open' }
    );

    const reader = await site.login('reader');
    await site.open(reader, 'read/' + pageId);
    await expect(reader.locator('#wm-content')).not.toContainText('Confidential Q4 forecast numbers.');
    await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);

    // Admin creates a view-only share link.
    await site.open(page, 'read/' + pageId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Link label (optional)').fill('Stakeholder read-only');
    await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
    const viewUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();
    expect(viewUrl).toContain('wp_mem_share=');
    await expect(shareDialog).toContainText('Stakeholder read-only · view');

    let commentUrl;
    await test.step('Reader redeems view-only link: can read, cannot comment/edit/share.', async () => {
        await reader.goto(viewUrl);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('article h1')).toHaveText('Quarterly Forecast');
        await expect(reader.locator('.wm-doc-body')).toContainText('Confidential Q4 forecast numbers.');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);

        // Admin creates a comment link on the same private page.
        await shareDialog.getByLabel('Access', { exact: true }).selectOption('comment');
        await shareDialog.getByLabel('Link label (optional)').fill('Reviewer comments');
        await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
        await expect(shareDialog).toContainText('Reviewer comments · comment');
        const urlInput = shareDialog.getByLabel('Copy this link before closing');
        await expect(urlInput).not.toHaveValue(viewUrl);
        commentUrl = await urlInput.inputValue();
        expect(commentUrl).toContain('wp_mem_share=');

    });
    let discuss;
    await test.step('Reader redeems comment link: gains Discuss (Comments only), still no Edit or Share.', async () => {
        await reader.goto(commentUrl);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);

        discuss = await openDiscussDialog(reader);
        await expect(discuss.getByRole('tab', { name: 'Comments' })).toBeVisible();
        await expect(discuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Clear summary, one minor question.');
        await discuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(discuss).toContainText('Clear summary, one minor question.');

        await reloadWorkspace(reader);
        const discussAfterReload = await openDiscussDialog(reader);
        await expect(discussAfterReload).toContainText('Clear summary, one minor question.');
    });
});

test('#59 revoking a share link removes edit access and rejects reuse', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Partner Draft',
        BLOCK('Initial draft body.'),
        { status: 'private' }
    );

    await site.open(page, 'read/' + pageId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('edit');
    await shareDialog.getByLabel('Link label (optional)').fill('Contractor edit link');
    await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
    const editUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();

    let reader;
    await test.step('Reader redeems edit link, edits via workspace editor, still cannot Share.', async () => {
        reader = await site.login('reader');
        await reader.goto(editUrl);
        await expect(reader.locator('article h1')).toHaveText('Partner Draft');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);
        await reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true }).click();
        await expect(reader.getByLabel('Content')).toBeVisible();
        await reader.getByLabel('Content').fill(BLOCK('Updated by external contractor.'));
        await reader.locator('#wm-page-actions').getByRole('button', { name: 'Save', exact: true }).click();
        await expect(reader.locator('.wm-notifications')).toContainText('Page saved.');
        await reader.locator('#wm-page-actions').getByRole('button', { name: 'Read', exact: true }).click();
        await expect(reader.locator('.wm-doc-body')).toContainText('Updated by external contractor.');

        // Admin revokes the link in Share dialog.
        const linkRow = shareDialog.locator('span', { hasText: 'Contractor edit link · edit' }).locator('..');
        await linkRow.getByRole('button', { name: 'Revoke' }).click();
        await expect(shareDialog).not.toContainText('Contractor edit link');

    });
    await test.step('Reader loses access immediately on reload and cannot reuse the revoked URL.', async () => {
        await reloadWorkspace(reader);
        await expect(reader.locator('#wm-content')).not.toContainText('Updated by external contractor.');
        await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);

        await reader.goto(editUrl);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('.wm-notifications')).toContainText(/revoked/i);
        await expect(reader.locator('#wm-content')).not.toContainText('Updated by external contractor.');
    });
});

test('#59 fresh private page explains closed discussion, enforces every link level after enabling comments, and preserves independent access on revocation', async ({ page, site }) => {
    const freshId = await site.createPage(
        'Fresh Launch Brief 59',
        BLOCK('Initial fresh private brief.'),
        { status: 'private' }
    );
    const unrelatedId = await site.createPage(
        'Unrelated Vault 59',
        BLOCK('Secret unrelated private content.'),
        { status: 'private' }
    );

    const adminNonce = await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();

    await test.step('Direct REST & Abilities calls for a comment link fail 409 without silently opening comments.', async () => {
        const restDenied = await page.request.post('/', {
            headers: { 'X-WP-Nonce': adminNonce },
            params: { rest_route: `/wp-mem/v1/sharing/pages/${freshId}/links` },
            data: { level: 'comment', label: 'Blocked closed link' },
        });
        expect(restDenied.status()).toBe(409);

        const abilityDenied = await page.request.post('/', {
            headers: { 'X-WP-Nonce': adminNonce },
            params: { rest_route: '/wp-abilities/v1/abilities/wp-mem/create-share-link/run' },
            data: { input: { pageId: freshId, level: 'comment' } },
        });
        expect(abilityDenied.status()).toBe(409);

    });
    let shareDialog;
    let viewUrl;
    let editUrl;
    let commentUrl;
    await test.step('Owner opens Share on the fresh private page: sees closed-discussion warning, limited Access options, and explicit toggle.', async () => {
        await site.open(page, 'read/' + freshId);
        shareDialog = await openShareDialog(page);
        await expect(shareDialog).toContainText(/Comments are closed on this page/i);
        await expect(shareDialog.getByLabel('Access', { exact: true }).locator('option')).toHaveText(['Can view', 'Can edit']);

        // Create a view link while comments are closed.
        await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
        await shareDialog.getByLabel('Link label (optional)').fill('Fresh view link');
        await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
        viewUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();

        // Create an edit link while comments are closed.
        await shareDialog.getByLabel('Access', { exact: true }).selectOption('edit');
        await shareDialog.getByLabel('Link label (optional)').fill('Fresh edit link');
        await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
        await expect(shareDialog.getByLabel('Copy this link before closing')).not.toHaveValue(viewUrl);
        editUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();

        // Explicitly enable comments via the toggle in Share -> Can comment becomes available.
        const enableToggle = shareDialog.getByRole('checkbox', { name: 'Allow comments on this page' });
        await expect(enableToggle).toBeVisible();
        await enableToggle.click();
        await expect(page.locator('.wm-notifications')).toContainText('Comments enabled on this page.');
        await expect(shareDialog.getByLabel('Access', { exact: true }).locator('option')).toHaveText(['Can view', 'Can comment', 'Can edit']);

        await shareDialog.getByLabel('Access', { exact: true }).selectOption('comment');
        await shareDialog.getByLabel('Link label (optional)').fill('Fresh comment link');
        await shareDialog.getByRole('button', { name: 'Create link', exact: true }).click();
        await expect(shareDialog.getByLabel('Copy this link before closing')).not.toHaveValue(editUrl);
        commentUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();

    });
    let reader;
    let readerNonce;
    let discuss;
    await test.step('Reader exercises view -> comment -> edit links in turn on the fresh page.', async () => {
        reader = await site.login('reader');
        readerNonce = await (await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();

        await reader.goto(viewUrl);
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Read');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);

        await reader.goto(commentUrl);
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Comment');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);

        discuss = await openDiscussDialog(reader);
        await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Comment works after explicit enable.');
        await discuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(discuss).toContainText('Comment works after explicit enable.');
        await discuss.getByRole('button', { name: 'Close' }).click();

    });
    await test.step('Closing comments immediately degrades effective rights to Read (no empty Discuss promised).', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${freshId}/discussion-settings`, { commentsOpen: false });
        await reloadWorkspace(reader);
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Read');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        const blockedComment = await reader.request.post('/', {
            headers: { 'X-WP-Nonce': readerNonce },
            params: { rest_route: `/wp-mem/v1/sharing/pages/${freshId}/comments` },
            data: { content: 'Should fail while closed' },
        });
        expect(blockedComment.status()).toBe(403);

    });
    await test.step('Edit link grants editing while keeping unrelated private page inaccessible.', async () => {
        await reader.goto(editUrl);
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Can edit');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toBeVisible();
        await site.open(reader, 'read/' + unrelatedId);
        await expect(reader.locator('#wm-content')).not.toContainText('Secret unrelated private content.');

    });
    await test.step('Grant independent direct view access, then revoke all 3 links: direct read survives while edit/reuse fail!', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${freshId}/grants`, { user_id: 3, level: 'view' });
        await reloadWorkspace(page);
        const revokeDialog = await openShareDialog(page);
        for (const label of ['Fresh edit link · edit', 'Fresh comment link · comment', 'Fresh view link · view']) {
            const row = revokeDialog.locator('span', { hasText: label }).locator('..');
            await row.getByRole('button', { name: 'Revoke' }).click();
            await expect(revokeDialog).not.toContainText(label);
        }

        await site.open(reader, 'read/' + freshId);
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Read');
        await expect(reader.locator('.wm-doc-body')).toContainText('Initial fresh private brief.');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
        await reader.goto(editUrl);
        await expect(reader.locator('.wm-notifications')).toContainText(/revoked/i);
    });
});

// #60 — Invite an outside collaborator to one page

test('#60 inviting a collaborator grants access strictly to one page and binds to invited email', async ({ page, site }) => {
    const invitedId = await site.createPage(
        'Client Proposal',
        BLOCK('Scope agreed for phase one.'),
        { status: 'private' }
    );
    const siblingId = await site.createPage(
        'Internal Margin Notes',
        BLOCK('Do not share margin calculations.'),
        { status: 'private' }
    );
    const childId = await site.createPage(
        'Proposal Subpage Secret',
        BLOCK('Internal subpage notes.'),
        { status: 'private', parent: invitedId }
    );

    await site.open(page, 'read/' + invitedId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    await expect(shareDialog).toContainText('reader@example.test · pending');
    const inviteUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();
    expect(inviteUrl).toContain('wp_mem_invite=');

    let editor;
    let reader;
    await test.step('Wrong signed-in account cannot redeem an invitation issued to reader@example.test.', async () => {
        editor = await site.login('editor');
        await editor.goto(inviteUrl);
        await expect(editor.locator('#wm-sidebar')).toBeVisible();
        await expect(editor.locator('.wm-notifications')).toContainText('different email address');

        // Invited user redeems the invitation and sees only the invited page.
        reader = await site.login('reader');
        await reader.goto(inviteUrl);
        await expect(reader.locator('#wm-sidebar')).toBeVisible();
        await expect(reader.locator('article h1')).toHaveText('Client Proposal');
        await expect(reader.locator('.wm-doc-body')).toContainText('Scope agreed for phase one.');
        await expect(reader.locator('#wm-tree')).toContainText('Client Proposal');
        await expect(reader.locator('#wm-tree')).not.toContainText('Internal Margin Notes');
        await expect(reader.locator('#wm-tree')).not.toContainText('Proposal Subpage Secret');

        // Neither a sibling private page nor a private child page is accessible.
        await site.open(reader, 'read/' + siblingId);
        await expect(reader.locator('#wm-content')).not.toContainText('Do not share margin calculations.');
        await site.open(reader, 'read/' + childId);
        await expect(reader.locator('#wm-content')).not.toContainText('Internal subpage notes.');
    });
});

test('#60 changing and revoking an invited collaborator grant updates and removes access', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Design Spec Review',
        BLOCK('Header layout draft for client sign-off.'),
        { status: 'private', comment_status: 'open' }
    );

    await site.open(page, 'read/' + pageId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
    const inviteUrl = await shareDialog.getByLabel('Copy this link before closing').inputValue();

    // Reader accepts view-only invitation.
    const reader = await site.login('reader');
    await reader.goto(inviteUrl);
    await expect(reader.locator('article h1')).toHaveText('Design Spec Review');
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);

    // Admin reloads Share modal and upgrades reader's grant from view to comment.
    await reloadWorkspace(page);
    const refreshedShare = await openShareDialog(page);
    await expect(refreshedShare).toContainText('reader · view');
    await refreshedShare.getByLabel('Access for reader').selectOption('comment');
    await expect(refreshedShare).toContainText('reader · comment');

    // Reader reloads and can now comment.
    await reloadWorkspace(reader);
    const discuss = await openDiscussDialog(reader);
    await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Looks great, approved!');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss).toContainText('Looks great, approved!');

    await test.step('Admin revokes the invitation, which revokes the redeemed grant too.', async () => {
        const inviteRow = refreshedShare.locator('span', { hasText: 'reader@example.test · accepted' }).locator('..');
        await inviteRow.getByRole('button', { name: 'Revoke' }).click();
        await expect(refreshedShare).not.toContainText('reader@example.test');
        await expect(refreshedShare).not.toContainText('reader · comment');

        // Reader immediately loses access and cannot re-redeem the revoked invitation.
        await reloadWorkspace(reader);
        await expect(reader.locator('#wm-content')).not.toContainText('Header layout draft for client sign-off.');
        await reader.goto(inviteUrl);
        await expect(reader.locator('.wm-notifications')).toContainText(/revoked/i);
    });
});

test('#60 fresh private page requires enabling discussion for comment invitations, captures guest reply without edit rights, and revokes cleanly', async ({ page, site }) => {
    const freshId = await site.createPage(
        'Fresh Press Kit 60',
        BLOCK('Embargoed press kit copy.'),
        { status: 'private' }
    );
    const siblingId = await site.createPage(
        'Private Sibling 60',
        BLOCK('Hidden sibling budget.'),
        { status: 'private' }
    );

    const guestEmail = 'outside-reviewer-60@example.test';
    const adminNonce = await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();

    let mailBefore;
    await test.step('Direct comment invitation on fresh closed page is denied 409 without sending mail or opening comments.', async () => {
        mailBefore = site.mail().length;
        const deniedInvite = await page.request.post('/', {
            headers: { 'X-WP-Nonce': adminNonce },
            params: { rest_route: '/wp-abilities/v1/abilities/wp-mem/create-page-invite/run' },
            data: { input: { pageId: freshId, email: guestEmail, level: 'comment' } },
        });
        expect(deniedInvite.status()).toBe(409);
        expect(site.mail().length).toBe(mailBefore);

    });
    let shareDialog;
    await test.step('Owner opens Share, sees closed-discussion warning, explicitly enables comments, and sends the Comment invitation.', async () => {
        await site.open(page, 'read/' + freshId);
        shareDialog = await openShareDialog(page);
        await expect(shareDialog).toContainText(/Comments are closed on this page/i);
        await expect(shareDialog.getByLabel('Access', { exact: true }).locator('option')).toHaveText(['Can view', 'Can edit']);

        await shareDialog.getByRole('checkbox', { name: 'Allow comments on this page' }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Comments enabled on this page.');
        await shareDialog.getByLabel('Access', { exact: true }).selectOption('comment');
        await shareDialog.getByLabel('Email address').fill(guestEmail);
        await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
        await expect(shareDialog).toContainText(guestEmail + ' · pending');

    });
    let inviteMail;
    let inviteUrl;
    let guest;
    await test.step('Capture the invitation URL from mail (verifying private title redaction) and onboard as a fresh outside guest.', async () => {
        inviteMail = site.mail().slice(mailBefore).find((m) => m.to === guestEmail);
        expect(inviteMail, 'Captured guest invitation email').toBeTruthy();
        expect(inviteMail.message).not.toContain('Fresh Press Kit 60');
        const urlMatch = String(inviteMail.message).match(/https?:\/\/[^\s]+wp_mem_invite=[^\s]+/);
        expect(urlMatch).toBeTruthy();
        inviteUrl = urlMatch[0];

        guest = await site.visitor();
        await guest.goto(inviteUrl);
        await expect(guest.locator('#wp-mem-guest-form')).toBeVisible();
        await guest.getByLabel('Your name').fill('Nora Outside');
        await guest.getByLabel('Choose a password').fill('NoraOutside!2026');
        await guest.getByRole('button', { name: 'Create guest account' }).click();

    });
    await test.step('Guest lands on the single page with Comment rights, posts a reply, has no Edit/Share, and cannot read private sibling.', async () => {
        await expect(guest.locator('article h1')).toHaveText('Fresh Press Kit 60');
        await expect(guest.locator('#wm-page-actions .wm-access-level')).toHaveText('Comment');
        await expect(guest.locator('#wm-page-actions').getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
        await expect(guest.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true })).toHaveCount(0);

        const guestDiscuss = await openDiscussDialog(guest);
        await expect(guestDiscuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await guestDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Press quote looks accurate.');
        await guestDiscuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(guestDiscuss).toContainText('Press quote looks accurate.');
        await guestDiscuss.getByRole('button', { name: 'Close' }).click();

        // Direct edit REST/ability attempt by guest fails 403 and sibling stays hidden.
        const guestNonce = await (await guest.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const blockedEdit = await guest.request.post('/', {
            headers: { 'X-WP-Nonce': guestNonce },
            params: { rest_route: `/wp-mem/v1/document/${freshId}` },
            data: { content: BLOCK('Unauthorized guest edit') },
        });
        expect(blockedEdit.status()).toBe(403);
        await site.open(guest, 'read/' + siblingId);
        await expect(guest.locator('#wm-content')).not.toContainText('Hidden sibling budget.');

        // Owner revokes the invitation -> guest immediately loses access and cannot reuse the link.
        await reloadWorkspace(page);
        const refreshedShare = await openShareDialog(page);
        const invRow = refreshedShare.locator('span', { hasText: guestEmail + ' · accepted' }).locator('..');
        await invRow.getByRole('button', { name: 'Revoke' }).click();
        await expect(refreshedShare).not.toContainText(guestEmail);

        await site.open(guest, 'read/' + freshId);
        await expect(guest.locator('#wm-content')).not.toContainText('Embargoed press kit copy.');
        await guest.goto(inviteUrl);
        await expect(guest.locator('.wm-notifications')).toContainText(/revoked/i);
    });
});

// #61 — Edit the same page together in real time

test('#61 two editors edit the same page together in real time without overwriting each other', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Meeting Minutes',
        BLOCK('Agenda item one') + '\n\n' + BLOCK('Action items list')
    );

    const editor = await site.login('editor');
    await Promise.all([
        site.open(page, 'read/' + pageId),
        site.open(editor, 'read/' + pageId),
    ]);

    const adminLiveBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Edit together' });
    const editorLiveBtn = editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together' });
    await expect(adminLiveBtn).toBeVisible();
    await expect(editorLiveBtn).toBeVisible();

    await Promise.all([adminLiveBtn.click(), editorLiveBtn.click()]);

    const adminModal = page.getByRole('dialog', { name: 'Edit together' });
    const editorModal = editor.getByRole('dialog', { name: 'Edit together' });
    await expect(adminModal.getByRole('status')).toContainText('Up to date');
    await expect(editorModal.getByRole('status')).toContainText('Up to date');

    // Concurrent edits to separate blocks converge in both browsers.
    await Promise.all([
        adminModal.getByLabel('Block 1').fill('Agenda item one — finalized by admin'),
        editorModal.getByLabel('Block 2').fill('Action items list — owned by editor'),
    ]);

    await expect(adminModal.getByLabel('Block 2')).toHaveValue('Action items list — owned by editor');
    await expect(editorModal.getByLabel('Block 1')).toHaveValue('Agenda item one — finalized by admin');
    await expect(adminModal.getByRole('status')).toContainText('Up to date');
    await expect(editorModal.getByRole('status')).toContainText('Up to date');

    // Close live sessions and verify merged content persists across reload.
    await adminModal.getByRole('button', { name: 'Done' }).click();
    await editorModal.getByRole('button', { name: 'Done' }).click();
    await expect(page.locator('.wm-doc-body')).toContainText('Agenda item one — finalized by admin');
    await expect(page.locator('.wm-doc-body')).toContainText('Action items list — owned by editor');

    await reloadWorkspace(page);
    await expect(page.locator('.wm-doc-body')).toContainText('Agenda item one — finalized by admin');
    await expect(page.locator('.wm-doc-body')).toContainText('Action items list — owned by editor');
});

test('#61 embedded editor detects concurrent revision changes and offers conflict review', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Release Notes',
        BLOCK('Initial release summary.')
    );

    let canvas;
    let editor;
    await test.step('Advance the observer\'s clock to the next presence check once the remote edit is saved.', async () => {
        await page.clock.install();
        await site.open(page, 'edit/' + pageId);
        const embedFrame = page.frameLocator('iframe.wm-editor');
        canvas = embedFrame.frameLocator('iframe[name="editor-canvas"]');
        const firstParagraph = canvas.locator('p').filter({ hasText: 'Initial release summary.' });
        await expect(firstParagraph).toBeVisible({ timeout: 15_000 });
        await firstParagraph.click();
        await page.keyboard.press('End');
        await page.keyboard.type(' Admin unsaved draft.');
        await expect(page.locator('#wm-breadcrumbs')).toContainText('*');

        // Meanwhile, editor saves a newer version of the same page via Edit together.
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageId);
        await editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together' }).click();
        const editorLive = editor.getByRole('dialog', { name: 'Edit together' });
        await expect(editorLive.getByRole('status')).toContainText('Up to date');
        await editorLive.getByLabel('Block 1').fill('Initial release summary. Editor published update.');
        await expect(editorLive.getByRole('status')).toContainText('Up to date');
        await editorLive.getByRole('button', { name: 'Done' }).click();
        await expect(editor.locator('.wm-doc-body')).toContainText('Editor published update.');

    });
    await test.step('Admin\'s presence heartbeat detects the newer revision without overwriting the dirty draft.', async () => {
        await page.clock.fastForward(10_000);
        const conflictBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' });
        await expect(conflictBtn).toContainText('Review conflict', { timeout: 20_000 });
        await conflictBtn.click();

        const conflictDialog = page.getByRole('dialog', { name: 'Review conflict' });
        await expect(conflictDialog).toBeVisible();
        await expect(conflictDialog).toContainText('Editor published update.');
        await expect(conflictDialog).toContainText('Admin unsaved draft.');

        // Admin chooses to load the latest server version cleanly.
        await conflictDialog.getByRole('button', { name: 'Load latest version' }).click();
        await expect(conflictDialog).toHaveCount(0);
        await expect(canvas.locator('p').filter({ hasText: 'Editor published update.' })).toBeVisible({ timeout: 15_000 });
    });
});

test('#61 structured rich blocks edit jointly while preserving formatting, explaining unsupported blocks, and keeping post lock protection', async ({ page, site }) => {
    const richContent = [
        '<!-- wp:paragraph --><p>Launch plan with a <strong>bold</strong> word and <a href="https://example.test/brief">brief</a>.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>First <em>priority</em> item</li><!-- /wp:list-item --><!-- wp:list-item --><li>Second rollout item</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:wp-mem/checklist {"items":[{"id":"t1","text":"Verify <code>backup</code>","checked":true}]} /-->',
        '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>Metric</td><td>Green</td></tr></tbody></table></figure><!-- /wp:table -->',
        '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->',
    ].join('\n\n');
    const pageId = await site.createPage('Structured Rich Plan', richContent);

    const editor = await site.login('editor');
    await Promise.all([
        site.open(page, 'read/' + pageId),
        site.open(editor, 'read/' + pageId),
    ]);

    await Promise.all([
        page.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click(),
        editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click(),
    ]);

    const adminModal = page.getByRole('dialog', { name: 'Edit together' });
    const editorModal = editor.getByRole('dialog', { name: 'Edit together' });
    await expect(adminModal.getByRole('status')).toContainText('Up to date');
    await expect(editorModal.getByRole('status')).toContainText('Up to date');

    await test.step('Structured blocks are editable (no empty-page fallback error), formatting hints appear,', async () => {
        // and unsupported blocks (Table, Divider) are explicitly explained.
        await expect(adminModal).toContainText('Formatting preserved: bold, link.');
        await expect(adminModal).toContainText('2 blocks cannot be edited here and stay unchanged:');
        await expect(adminModal).toContainText('Table');
        await expect(adminModal).toContainText('Divider');

        // Two editors concurrently update around bold/link formatting and independent list items.
        await Promise.all([
            adminModal.getByLabel('Block 1 · Paragraph').fill('Q4 Launch plan with a bold word and brief.'),
            editorModal.getByLabel('Block 3 · List item 2').fill('Second rollout item confirmed by editor'),
        ]);
        await expect(adminModal.getByLabel('Block 3 · List item 2')).toHaveValue('Second rollout item confirmed by editor');
        await expect(editorModal.getByLabel('Block 1 · Paragraph')).toHaveValue('Q4 Launch plan with a bold word and brief.');

        await Promise.all([
            editorModal.getByLabel('Block 1 · Paragraph').fill('Q4 Launch plan with a bold word and brief ready.'),
            adminModal.getByLabel('Block 2 · List item 1').fill('First priority item owned by admin'),
        ]);
        await expect(adminModal.getByLabel('Block 1 · Paragraph')).toHaveValue('Q4 Launch plan with a bold word and brief ready.');
        await expect(editorModal.getByLabel('Block 2 · List item 1')).toHaveValue('First priority item owned by admin');
        await expect(adminModal.getByRole('status')).toContainText('Up to date');
        await expect(editorModal.getByRole('status')).toContainText('Up to date');

        await adminModal.getByRole('button', { name: 'Done', exact: true }).click();
        await editorModal.getByRole('button', { name: 'Done', exact: true }).click();

        // Reload both browsers and verify formatted HTML, list items, checklist, and untouched table agree.
        await Promise.all([reloadWorkspace(page), reloadWorkspace(editor)]);
        for (const session of [page, editor]) {
            const body = session.locator('.wm-doc-body');
            await expect(body.locator('strong', { hasText: 'bold' })).toBeVisible();
            await expect(body.locator('a[href="https://example.test/brief"]', { hasText: 'brief' })).toBeVisible();
            await expect(body.locator('em', { hasText: 'priority' })).toBeVisible();
            await expect(body).toContainText('Q4 Launch plan with a bold word and brief ready.');
            await expect(body).toContainText('First priority item owned by admin');
            await expect(body).toContainText('Second rollout item confirmed by editor');
            await expect(body.locator('input[type="checkbox"]')).toBeChecked();
            await expect(body.locator('table')).toContainText('Metric');
        }

    });
    await test.step('Preserve WordPress post lock protection in the normal block editor while Edit together', async () => {
        // saves without taking over that lock.
        await site.open(page, 'edit/' + pageId);
        const adminEmbed = page.frameLocator('iframe.wm-editor');
        await expect(adminEmbed.frameLocator('iframe[name="editor-canvas"]').locator('strong', { hasText: 'bold' })).toBeVisible({
            timeout: 15_000,
        });

        await editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click();
        const lockAwareModal = editor.getByRole('dialog', { name: 'Edit together' });
        await expect(lockAwareModal).toContainText('currently has the block editor open');
        await expect(lockAwareModal).toContainText('without taking over their post lock');
        await lockAwareModal.getByRole('button', { name: 'Done', exact: true }).click();

        // Opening the normal block editor in the second browser still shows WordPress's native post lock dialog.
        await site.open(editor, 'edit/' + pageId);
        const editorEmbed = editor.frameLocator('iframe.wm-editor');
        await expect(editorEmbed.getByText(/currently editing|take over/i).first()).toBeVisible({ timeout: 15_000 });
    });
});

test('#61 disconnected editor edits structured blocks offline, reconnects, and agrees on saved blocks and revisions', async ({ page, site }) => {
    const richContent = [
        '<!-- wp:paragraph --><p>Release notes with a <strong>bold</strong> summary.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Item alpha</li><!-- /wp:list-item --><!-- wp:list-item --><li>Item beta</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
    ].join('\n\n');
    const pageId = await site.createPage('Offline Rich Sync', richContent);

    const editor = await site.login('editor');
    await Promise.all([
        site.open(page, 'read/' + pageId),
        site.open(editor, 'read/' + pageId),
    ]);

    await Promise.all([
        page.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click(),
        editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click(),
    ]);

    const adminModal = page.getByRole('dialog', { name: 'Edit together' });
    const editorModal = editor.getByRole('dialog', { name: 'Edit together' });
    await expect(adminModal.getByRole('status')).toContainText('Up to date');
    await expect(editorModal.getByRole('status')).toContainText('Up to date');

    // Disconnect Editor and make offline edits to the formatted paragraph (end) and List item 2.
    await editor.context().setOffline(true);
    try {
        await editorModal.getByLabel('Block 1 · Paragraph').fill('Release notes with a bold summary offline.');
        await editorModal.getByLabel('Block 3 · List item 2').fill('Item beta updated offline');
        await expect(editorModal.getByRole('status')).toContainText('Connection interrupted', { timeout: 10_000 });

        // Meanwhile online Admin edits the formatted paragraph (start) and List item 1.
        await adminModal.getByLabel('Block 1 · Paragraph').fill('Final Release notes with a bold summary.');
        await adminModal.getByLabel('Block 2 · List item 1').fill('Item alpha updated online');
        await expect(adminModal.getByRole('status')).toContainText('Up to date');
    } finally {
        await editor.context().setOffline(false);
    }

    await test.step('Reconnected Editor replays and merges around bold formatting and list items.', async () => {
        const expectedParagraph = 'Final Release notes with a bold summary offline.';
        await expect(editorModal.getByLabel('Block 1 · Paragraph')).toHaveValue(expectedParagraph, { timeout: 15_000 });
        await expect(editorModal.getByLabel('Block 2 · List item 1')).toHaveValue('Item alpha updated online');
        await expect(editorModal.getByLabel('Block 3 · List item 2')).toHaveValue('Item beta updated offline');
        await expect(editorModal.getByRole('status')).toContainText('Up to date');

        await expect(adminModal.getByLabel('Block 1 · Paragraph')).toHaveValue(expectedParagraph, { timeout: 15_000 });
        await expect(adminModal.getByLabel('Block 3 · List item 2')).toHaveValue('Item beta updated offline');
        await expect(adminModal.getByRole('status')).toContainText('Up to date');

        await adminModal.getByRole('button', { name: 'Done', exact: true }).click();
        await editorModal.getByRole('button', { name: 'Done', exact: true }).click();

        // Reopen saved page in both browsers and compare saved blocks + revision data via REST.
        await Promise.all([reloadWorkspace(page), reloadWorkspace(editor)]);
        const readSnapshot = async (session) =>
            session.evaluate(async (id) => {
                const headers = { 'X-WP-Nonce': window.wpMemConfig?.nonce || '' };
                const syncRes = await fetch('/?rest_route=' + encodeURIComponent('/wp-mem/v1/sharing/pages/' + id + '/sync'), { headers });
                const revRes = await fetch('/?rest_route=' + encodeURIComponent('/wp-mem/v1/transfer/revisions/' + id), { headers });
                return {
                    syncStatus: syncRes.status,
                    sync: await syncRes.json(),
                    revStatus: revRes.status,
                    revisions: await revRes.json(),
                };
            }, pageId);

        const [adminData, editorData] = await Promise.all([readSnapshot(page), readSnapshot(editor)]);
        expect(adminData.syncStatus).toBe(200);
        expect(editorData.syncStatus).toBe(200);
        expect(adminData.sync.revision).toBe(editorData.sync.revision);
        expect(adminData.sync.content).toBe(editorData.sync.content);
        expect(adminData.sync.content).toContain('Final Release notes with a <strong>bold</strong> summary offline.');
        expect(adminData.sync.content).toContain('<li>Item alpha updated online</li>');
        expect(adminData.sync.content).toContain('<li>Item beta updated offline</li>');
        expect(adminData.revStatus).toBe(200);
        expect(editorData.revStatus).toBe(200);
        expect(adminData.revisions.revisions.length).toBeGreaterThanOrEqual(2);
        expect(adminData.revisions.revisions[0].id).toBe(editorData.revisions.revisions[0].id);
    });
});

test('#61 revoked edit access halts live coediting and denies REST access while conflicting formatted edits stop safely', async ({ page, site }) => {
    const richContent = [
        '<!-- wp:paragraph --><p>Launch a <strong>bold</strong> brief.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Confirm scope</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
    ].join('\n\n');
    const pageId = await site.createPage('Permission & Conflict Guard', richContent, { status: 'private' });

    // Grant reader temporary edit access to this private rich page.
    await site.open(page, 'read/' + pageId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('edit');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Grant access', exact: true }).click();
    await expect(shareDialog).toContainText('reader · edit');
    await shareDialog.getByRole('button', { name: 'Close' }).click();

    let reader;
    let readerModal;
    await test.step('Scoped guest editor opens Edit together and saves a list item edit while preserving bold paragraph.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        await reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click();
        readerModal = reader.getByRole('dialog', { name: 'Edit together' });
        await expect(readerModal.getByRole('status')).toContainText('Up to date');
        await readerModal.getByLabel('Block 2 · List item 1').fill('Confirm scope with guest');
        await expect(readerModal.getByRole('status')).toContainText('Up to date');

    });
    let shareAgain;
    await test.step('Admin downgrades reader from edit to view; reader\'s open live session closes and loses edit controls.', async () => {
        shareAgain = await openShareDialog(page);
        await shareAgain.getByLabel('Access for reader').selectOption('view');
        await expect(shareAgain).toContainText('reader · view');
        await shareAgain.getByRole('button', { name: 'Close' }).click();

        await expect(readerModal).toHaveCount(0, { timeout: 10_000 });
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit together' })).toHaveCount(0);

        // Direct REST live read, live write, and sync read from the downgraded reader all return 403.
        const deniedChecks = await reader.evaluate(async (id) => {
            const headers = {
                'Content-Type': 'application/json',
                'X-WP-Nonce': window.wpMemConfig?.nonce || '',
            };
            const liveGet = await fetch('/?rest_route=' + encodeURIComponent('/wp-mem/v1/sharing/pages/' + id + '/live'), { headers });
            const livePost = await fetch('/?rest_route=' + encodeURIComponent('/wp-mem/v1/sharing/pages/' + id + '/live'), {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    version: '0'.repeat(64),
                    operation: 'op_revoked_browser_01',
                    changes: { 'position-0': 'Unauthorized overwrite' },
                }),
            });
            const syncGet = await fetch('/?rest_route=' + encodeURIComponent('/wp-mem/v1/sharing/pages/' + id + '/sync'), { headers });
            return {
                liveGet: liveGet.status,
                livePost: livePost.status,
                syncGet: syncGet.status,
                liveGetText: await liveGet.text(),
            };
        }, pageId);
        expect(deniedChecks.liveGet).toBe(403);
        expect(deniedChecks.livePost).toBe(403);
        expect(deniedChecks.syncGet).toBe(403);
        expect(deniedChecks.liveGetText).not.toContain('Launch a');

    });
    let editor;
    await test.step('Conflicting overlapping replacement on the same bold word halts safely instead of silently overwriting.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageId);
        await Promise.all([
            page.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click(),
            editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click(),
        ]);
        const adminModal = page.getByRole('dialog', { name: 'Edit together' });
        const editorModal = editor.getByRole('dialog', { name: 'Edit together' });
        await expect(adminModal.getByRole('status')).toContainText('Up to date');
        await expect(editorModal.getByRole('status')).toContainText('Up to date');

        await editor.context().setOffline(true);
        try {
            await editorModal.getByLabel('Block 1 · Paragraph').fill('Launch a sharp brief.');
            await expect(editorModal.getByRole('status')).toContainText('Connection interrupted', { timeout: 10_000 });

            await adminModal.getByLabel('Block 1 · Paragraph').fill('Launch a vivid brief.');
            await expect(adminModal.getByRole('status')).toContainText('Up to date');
        } finally {
            await editor.context().setOffline(false);
        }

        await expect(editorModal.getByRole('status')).toContainText('Another editor changed the same text', {
            timeout: 15_000,
        });
        // Admin's formatted save remains intact on the server without being silently overwritten.
        await adminModal.getByRole('button', { name: 'Done', exact: true }).click();
        await reloadWorkspace(page);
        await expect(page.locator('.wm-doc-body strong')).toHaveText('vivid');
        await expect(page.locator('.wm-doc-body')).toContainText('Launch a vivid brief.');
        await expect(page.locator('.wm-doc-body')).toContainText('Confirm scope with guest');
    });
});

// #62 — Show other editors' presence on the page

test('#62 editors see active collaborators and editing mode in presence roster and remove on leave', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Architecture RFC',
        BLOCK('System overview paragraph.')
    );

    // Editor opens the page in edit mode first so their presence heartbeat is active.
    const editor = await site.login('editor');
    await site.open(editor, 'edit/' + pageId);
    const editorPresenceBtn = editor.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' });
    await expect(editorPresenceBtn).toBeVisible();
    await expect(editorPresenceBtn).toContainText('1');

    // Keep this session open throughout. A reload would add a second presence session.
    await page.clock.install();
    await site.open(page, 'read/' + pageId);
    const adminPresenceBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' });
    await expect(adminPresenceBtn).toContainText('2');

    await adminPresenceBtn.click();
    const roster = page.getByRole('dialog', { name: 'Active collaborators' });
    await expect(roster).toBeVisible();
    await expect(roster).toContainText('admin · viewing');
    await expect(roster).toContainText('editor · editing');
    await roster.getByRole('button', { name: 'Close' }).click();

    // Editor leaves the page via workspace navigation; Admin's live presence drops back to 1 automatically.
    await Promise.all([
        editor.waitForResponse((res) => decodeURIComponent(res.url()).includes('/presence/leave') && res.ok()),
        editor.locator('#wm-sidebar [data-wm-action="home"]').click(),
    ]);
    await page.clock.fastForward(10_000);
    await expect(adminPresenceBtn).toContainText('1');
    await adminPresenceBtn.click();
    const updatedRoster = page.getByRole('dialog', { name: 'Active collaborators' });
    await expect(updatedRoster).toContainText('admin · viewing');
    await expect(updatedRoster).not.toContainText('editor · editing');
});

test('#62 non-editors never see live editor presence controls', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Company Handbook',
        BLOCK('Welcome to the team.'),
        { comment_status: 'open' }
    );

    // Admin is actively editing the page.
    await site.open(page, 'edit/' + pageId);
    await expect(page.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' })).toBeVisible();

    let reader;
    await test.step('Reader can view and discuss the published page, but sees no presence roster button.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        await expect(reader.locator('article h1')).toHaveText('Company Handbook');
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' })).toHaveCount(0);
    });
});

test('#62 Edit together reports active writer as editing across saves, block moves, transitions and departure', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Two writers',
        BLOCK('Alpha') + '\n' + BLOCK('Beta')
    );

    let editor;
    let adminPresenceBtn;
    let roster;
    await test.step('Both editors start in reading view and appear as viewing without block cursors.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageId);
        await expect(editor.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' })).toContainText('1');

        await site.open(page, 'read/' + pageId);
        adminPresenceBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' });
        await expect(adminPresenceBtn).toContainText('2');
        await adminPresenceBtn.click();
        roster = page.getByRole('dialog', { name: 'Active collaborators' });
        await expect(roster).toContainText('admin · viewing');
        await expect(roster).toContainText('editor · viewing');
        await expect(roster).not.toContainText('editor · editing');
        await expect(roster).not.toContainText('Block 1');

    });
    let editDialog;
    await test.step('Editor opens Edit together, edits and saves Block 1: roster labels writer as editing on Block 1.', async () => {
        await editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click();
        editDialog = editor.getByRole('dialog', { name: 'Edit together' });
        await expect(editDialog.getByRole('status')).toContainText('Up to date');
        await editDialog.getByLabel('Block 1').fill('Alpha revised');
        await expect(editDialog.getByRole('status')).toContainText('Up to date');

        await expect(roster).toContainText('editor · editing · Block 1', { timeout: 15_000 });
        await expect(roster).toContainText('admin · viewing');
        await expect(roster).not.toContainText('editor · viewing');

        // Moving to Block 2 updates the editing cursor in place while keeping admin viewing.
        await editDialog.getByLabel('Block 2').focus();
        await expect(roster).toContainText('editor · editing · Block 2', { timeout: 15_000 });
        await expect(roster).not.toContainText('Block 1');
        await expect(roster).not.toContainText('editor · viewing');
        await expect(roster).toContainText('admin · viewing');

        // Closing Edit together returns editor to true viewing state without a stale block cursor.
        await editDialog.getByRole('button', { name: 'Done', exact: true }).click();
        await expect(editDialog).toHaveCount(0);
        await expect(roster).toContainText('editor · viewing', { timeout: 15_000 });
        await expect(roster).not.toContainText('editor · editing');
        await expect(roster).not.toContainText('Block 2');

        // Leaving the page removes the departed editor immediately while keeping admin active.
        await roster.getByRole('button', { name: 'Close' }).click();
        await Promise.all([
            editor.waitForResponse((res) => decodeURIComponent(res.url()).includes('/presence/leave') && res.ok()),
            editor.locator('#wm-sidebar [data-wm-action="home"]').click(),
        ]);
        await adminPresenceBtn.click();
        const afterLeave = page.getByRole('dialog', { name: 'Active collaborators' });
        await expect(afterLeave).toContainText('admin · viewing');
        await expect(afterLeave).not.toContainText('editor');
        await afterLeave.getByRole('button', { name: 'Close' }).click();
        await expect(adminPresenceBtn).toContainText('1');
    });
});

test('#62 idle presence expires after silent disconnect and on stale offline snapshots', async ({ page, site }) => {
    test.setTimeout(60_000);
    const pageId = await site.createPage(
        'Idle Presence Check',
        BLOCK('Paragraph one') + '\n' + BLOCK('Paragraph two')
    );

    const editor = await site.login('editor');
    await site.open(editor, 'read/' + pageId);
    await editor.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click();
    const editDialog = editor.getByRole('dialog', { name: 'Edit together' });
    await expect(editDialog.getByRole('status')).toContainText('Up to date');
    await editDialog.getByLabel('Block 1').focus();

    await site.open(page, 'read/' + pageId);
    const adminPresenceBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' });
    await expect(adminPresenceBtn).toContainText('2');
    await adminPresenceBtn.click();
    const roster = page.getByRole('dialog', { name: 'Active collaborators' });
    await expect(roster).toContainText('editor · editing · Block 1', { timeout: 15_000 });

    // Keep the offline tab open until fixture teardown. Closing it fires pagehide
    // and can deliver /presence/leave before the observer samples the roster.
    await editor.context().setOffline(true);

    let release;
    let actions;
    await test.step('Verify controlled-clock client expiry when an observer loses connectivity past the 30s TTL.', async () => {
        const offlineObserver = await site.login('admin');
        await offlineObserver.clock.install();
        // Hold a real response past expiry. Opening the roster queues another refresh,
        // which fails offline after the first response has been processed.
        release = Promise.withResolvers();
        let captured;
        await offlineObserver.route(
            (url) => {
                const decoded = decodeURIComponent(url.href);
                return decoded.includes('/presence') && !decoded.includes('/presence/leave');
            },
            async (route) => {
                if (captured) return route.abort('internetdisconnected');
                captured = await route.fetch();
                await release.promise;
                await route.fulfill({ response: captured });
            }
        );

        actions = offlineObserver.locator('#wm-page-actions');
        const offlineRoster = offlineObserver.getByRole('dialog', { name: 'Active collaborators' });
        try {
            await site.open(offlineObserver, 'read/' + pageId);
            await expect.poll(() => captured?.ok()).toBe(true);
            const { participants } = await captured.json();
            expect(participants.find((peer) => peer.name === 'editor')?.mode).toBe('editing');
            await actions.getByRole('button', { name: 'Active collaborators' }).click();
            await expect(offlineRoster).toContainText('editor · editing · Block 1');
            await offlineObserver.clock.fastForward(35_000);
            await expect(offlineRoster).not.toContainText('editor · editing · Block 1');
        } finally {
            release.resolve();
        }
        await expect(actions).toContainText('Reconnecting');
        await expect(offlineRoster).not.toContainText('editor · editing · Block 1');
        await offlineObserver.unrouteAll({ behavior: 'ignoreErrors' });
        await offlineRoster.getByRole('button', { name: 'Close' }).click();
        await Promise.all([
            offlineObserver.waitForResponse((res) => decodeURIComponent(res.url()).includes('/presence/leave') && res.ok()),
            offlineObserver.locator('#wm-sidebar [data-wm-action="home"]').click(),
        ]);
        await offlineObserver.close();

        // Confirm editor is still present before the 30s server TTL elapses, then expires automatically.
        await expect(roster).toContainText('editor · editing · Block 1');
        await expect(roster).not.toContainText('editor', { timeout: 40_000 });
        await expect(roster).toContainText('admin · viewing');
        await roster.getByRole('button', { name: 'Close' }).click();
        await expect(adminPresenceBtn).toContainText('1');
    });
});

test('#62 revoking edit access purges active presence immediately without leaking peer state', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Confidential Presence Spec',
        BLOCK('Sensitive draft paragraph.'),
        { status: 'private' }
    );

    // Grant reader temporary edit access on this private page.
    await site.open(page, 'read/' + pageId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Access', { exact: true }).selectOption('edit');
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Grant access', exact: true }).click();
    await expect(shareDialog).toContainText('reader · edit');
    await shareDialog.getByRole('button', { name: 'Close' }).click();

    // Reader opens Edit together and focuses Block 1; Admin sees reader as actively editing.
    const reader = await site.login('reader');
    await reader.clock.install();
    await site.open(reader, 'read/' + pageId);
    await reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit together', exact: true }).click();
    const readerLive = reader.getByRole('dialog', { name: 'Edit together' });
    await expect(readerLive.getByRole('status')).toContainText('Up to date');
    await readerLive.getByLabel('Block 1').focus();

    const adminPresenceBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' });
    await adminPresenceBtn.click();
    const roster = page.getByRole('dialog', { name: 'Active collaborators' });
    await expect(roster).toContainText('reader · editing · Block 1', { timeout: 15_000 });
    await expect(roster).toContainText('admin · viewing');
    await roster.getByRole('button', { name: 'Close' }).click();

    await test.step('Admin downgrades reader from edit to view; reader\'s presence disappears immediately from Admin\'s roster.', async () => {
        const shareAgain = await openShareDialog(page);
        await shareAgain.getByLabel('Access for reader').selectOption('view');
        await expect(shareAgain).toContainText('reader · view');
        await shareAgain.getByRole('button', { name: 'Close' }).click();

        await adminPresenceBtn.click();
        const rosterAfterDowngrade = page.getByRole('dialog', { name: 'Active collaborators' });
        await expect(rosterAfterDowngrade).toContainText('admin · viewing');
        await expect(rosterAfterDowngrade).not.toContainText('reader');
        await rosterAfterDowngrade.getByRole('button', { name: 'Close' }).click();
        await expect(adminPresenceBtn).toContainText('1');

    });
    await test.step('Reader\'s active session loses presence/editing controls on next heartbeat without leaking peer presence.', async () => {
        await reader.clock.fastForward(10_000);
        await expect(readerLive).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Active collaborators' })).toHaveCount(0);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: 'Edit together' })).toHaveCount(0);

    });
    await test.step('Direct REST presence request from downgraded reader is denied (403) and leaks no participants.', async () => {
        const presenceStatus = await reader.evaluate(async (id) => {
            const res = await fetch('/?rest_route=' + encodeURIComponent('/wp-mem/v1/sharing/pages/' + id + '/presence'), {
                headers: { 'X-WP-Nonce': window.wpMemConfig?.nonce || '' },
            });
            const text = await res.text();
            return { status: res.status, text };
        }, pageId);
        expect(presenceStatus.status).toBe(403);
        expect(presenceStatus.text).not.toContain('admin');
    });
});

// #63 — Discuss a page in comments

test('#63 collaborators discuss a page in threaded comments that persist across reloads', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Product Launch Plan',
        BLOCK('Key milestones for launch week.'),
        { comment_status: 'open' }
    );

    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await adminDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Should we include Q3 metrics here?');
    await adminDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(adminDiscuss).toContainText('Should we include Q3 metrics here?');
    await expect(adminDiscuss).toContainText('admin');
    await adminDiscuss.getByRole('button', { name: 'Close' }).click();
    await expect(page.locator('#wm-page-actions').getByRole('button', { name: 'Discuss (1)' })).toBeVisible();

    let reader;
    let readerDiscuss;
    await test.step('Reader opens the discussion, sees only public Comments tab, and posts a threaded reply.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        readerDiscuss = await openDiscussDialog(reader);
        await expect(readerDiscuss.getByRole('tab', { name: 'Comments' })).toBeVisible();
        await expect(readerDiscuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await expect(readerDiscuss).toContainText('Should we include Q3 metrics here?');

        await readerDiscuss.getByRole('button', { name: 'Reply', exact: true }).click();
        await readerDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Yes, let us add revenue and churn.');
        await readerDiscuss.getByRole('button', { name: 'Send reply' }).click();
        await expect(readerDiscuss.locator('blockquote')).toContainText('Yes, let us add revenue and churn.');
        await expect(readerDiscuss.locator('blockquote')).toContainText('reader');

        // Persistence check across full reload for both users.
        await reloadWorkspace(page);
        const reloadedDiscuss = await openDiscussDialog(page);
        await expect(reloadedDiscuss).toContainText('Should we include Q3 metrics here?');
        await expect(reloadedDiscuss.locator('blockquote')).toContainText('Yes, let us add revenue and churn.');
    });
});

test('#63 closing comments disables new replies while preserving existing discussion', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Security Policy',
        BLOCK('Annual security guidelines.'),
        { comment_status: 'open' }
    );

    await site.open(page, 'read/' + pageId);
    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('textbox', { name: 'Post comment' }).fill('Finalized policy text.');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss).toContainText('Finalized policy text.');

    // Close comments via the Allow comments toggle.
    const allowToggle = discuss.getByRole('checkbox', { name: 'Allow comments' });
    await expect(allowToggle).toBeChecked();
    await allowToggle.click();
    await expect(allowToggle).not.toBeChecked();
    await expect(discuss.getByRole('textbox', { name: 'Post comment' })).toHaveCount(0);
    await expect(discuss.getByRole('button', { name: 'Reply', exact: true })).toHaveCount(0);
    await expect(discuss).toContainText('Finalized policy text.');

    // Reader sees no Discuss control while comments are closed.
    const reader = await site.login('reader');
    await site.open(reader, 'read/' + pageId);
    await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);

    let editor;
    let editorDiscuss;
    await test.step('Another editor still sees existing comments in read-only mode until comments reopen.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'read/' + pageId);
        editorDiscuss = await openDiscussDialog(editor);
        await expect(editorDiscuss).toContainText('Finalized policy text.');
        await expect(editorDiscuss.getByRole('textbox', { name: 'Post comment' })).toHaveCount(0);

        // Reopening comments restores posting for readers.
        await allowToggle.click();
        await expect(allowToggle).toBeChecked();
        await expect(discuss.getByRole('textbox', { name: 'Post comment' })).toBeVisible();
        await reloadWorkspace(reader);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
    });
});

test('#63 draft discussion explains closed comments, enables commenting cleanly and preserves non-editor permissions (#378)', async ({
    page,
    site,
}) => {
    // WordPress defaults newly created pages/drafts to comment_status = 'closed'.
    const draftId = await site.createPage(
        'Workshop Planning Draft',
        BLOCK('Follow up on overdue participant questions.'),
        { status: 'draft', comment_status: 'closed' }
    );

    await site.open(page, 'read/' + draftId);
    const discuss = await openDiscussDialog(page);
    await expect(discuss).toContainText('Comments are turned off on this draft.');
    const enableButton = discuss.getByRole('button', { name: 'Enable comments', exact: true });
    const notesButton = discuss.getByRole('button', { name: 'Open private notes', exact: true });
    await expect(enableButton).toBeVisible();
    await expect(notesButton).toBeVisible();
    await expect(discuss.getByRole('textbox', { name: 'Post comment' })).toHaveCount(0);

    let editor;
    let editorDiscuss;
    await test.step('Editor can switch directly to Private notes from the empty draft state.', async () => {
        await notesButton.click();
        await expect(discuss.getByRole('textbox', { name: 'Add note' })).toBeVisible();

        // Returning to Comments and clicking Enable comments opens and focuses the composer.
        await discuss.getByRole('tab', { name: 'Comments' }).click();
        await discuss.getByRole('button', { name: 'Enable comments', exact: true }).click();
        const commentBox = discuss.getByRole('textbox', { name: 'Post comment' });
        await expect(commentBox).toBeVisible();
        await expect(commentBox).toBeFocused();
        await commentBox.fill('Did every participant receive the venue map?');
        await discuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(discuss).toContainText('Did every participant receive the venue map?');

        // Second editor replies in the same draft thread.
        editor = await site.login('editor');
        await site.open(editor, 'read/' + draftId);
        editorDiscuss = await openDiscussDialog(editor);
        await editorDiscuss.getByRole('button', { name: 'Reply', exact: true }).click();
        await editorDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Yes, sent to all attendees.');
        await editorDiscuss.getByRole('button', { name: 'Send reply' }).click();
        await expect(editorDiscuss.locator('blockquote')).toContainText('Yes, sent to all attendees.');

    });
    let reader;
    await test.step('Close discussion after granting access. A commenter can still read the', async () => {
        // draft, but cannot re-enable comments or see private notes.
        const closedDraftId = await site.createPage(
            'Participant Follow-up Draft',
            BLOCK('Pending workshop logistics.'),
            { status: 'draft', comment_status: 'open' }
        );
        await site.post(`/wp-mem/v1/sharing/pages/${closedDraftId}/grants`, {
            email: 'reader@example.test',
            level: 'comment',
        });
        await site.post(`/wp-mem/v1/sharing/pages/${closedDraftId}/discussion-settings`, { commentsOpen: false });

        reader = await site.login('reader');
        await site.open(reader, 'read/' + closedDraftId);
        const readerActions = reader.locator('#wm-page-actions');
        await expect(readerActions.locator('.wm-access-level')).toHaveText('Read');
        await expect(readerActions.getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        await readerActions.getByText('Comments off', { exact: true }).focus();
        await expect(reader.getByRole('tooltip')).toContainText('Comments are turned off on this draft. You have read access. Ask an editor to enable comments.');
        await expect(reader.getByRole('checkbox', { name: 'Allow comments' })).toHaveCount(0);
        await expect(reader.getByRole('button', { name: 'Enable comments' })).toHaveCount(0);
        await expect(reader.getByRole('button', { name: 'Open private notes' })).toHaveCount(0);
        await expect(reader.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await expect(reader.getByRole('textbox', { name: 'Post comment' })).toHaveCount(0);
    });
});

test('#63 public theme comments require a Comments block while workspace discussion and moderation keep Notes separate', async ({
    page,
    site,
}) => {
    // Page A: standard public Page without a Comments block (default WP 7.2 ipsum Pages template).
    const plainPageId = await site.createPage(
        'Public FAQ Without Comments Block',
        BLOCK('Answers to common participant questions.'),
        { status: 'publish', comment_status: 'open' }
    );
    await site.post(`/wp-mem/v1/sharing/pages/${plainPageId}/comments`, {
        content: 'Approved comment on template-only page.',
    });

    // Page B: standard public Page including the core WordPress Comments block.
    const commentsBlockPageId = await site.createPage(
        'Public FAQ With Comments Block',
        BLOCK('Open discussion guide.') +
            '\n<!-- wp:comments --><div class="wp-block-comments"><!-- wp:comments-title /--><!-- wp:comment-template --><!-- wp:comment-author-name /--><!-- wp:comment-content /--><!-- /wp:comment-template --><!-- wp:post-comments-form /--></div><!-- /wp:comments -->',
        { status: 'publish', comment_status: 'open' }
    );
    await site.post(`/wp-mem/v1/sharing/pages/${commentsBlockPageId}/comments`, {
        content: 'Approved public comment rendered via Comments block.',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${commentsBlockPageId}/notes`, {
        content: 'Private editor-only note never shown publicly.',
    });

    // Logged-out visitor sees the active theme on both pages:
    // Page A omits comments (bundled ipsum Pages template gap), while Page B renders the
    // standard Comments block and form while keeping private Notes completely hidden.
    const visitor = await site.visitor();
    await visitor.goto('/?page_id=' + plainPageId);
    await expect(visitor.locator('body')).toContainText('Answers to common participant questions.');
    await expect(visitor.locator('body')).not.toContainText('Approved comment on template-only page.');
    await expect(visitor.locator('#commentform, form.comment-form')).toHaveCount(0);

    await visitor.goto('/?page_id=' + commentsBlockPageId);
    await expect(visitor.locator('body')).toContainText('Approved public comment rendered via Comments block.');
    await expect(visitor.locator('#commentform, form.comment-form')).toBeVisible();
    await expect(visitor.locator('body')).not.toContainText('Private editor-only note never shown publicly.');

    let adminDiscuss;
    let reader;
    let readerDiscuss;
    let reloaded;
    await test.step('Meanwhile in the wp-mem workspace, two signed-in accounts can reply on Page A regardless of theme template.', async () => {
        await site.open(page, 'read/' + plainPageId);
        adminDiscuss = await openDiscussDialog(page);
        await expect(adminDiscuss).toContainText('Approved comment on template-only page.');
        await adminDiscuss.getByRole('button', { name: 'Close' }).click();

        reader = await site.login('reader');
        await site.open(reader, 'read/' + plainPageId);
        readerDiscuss = await openDiscussDialog(reader);
        await expect(readerDiscuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await readerDiscuss.getByRole('button', { name: 'Reply', exact: true }).click();
        await readerDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Workspace reply works on any theme.');
        await readerDiscuss.getByRole('button', { name: 'Send reply' }).click();
        await expect(readerDiscuss.locator('blockquote')).toContainText('Workspace reply works on any theme.');

        await reloadWorkspace(page);
        reloaded = await openDiscussDialog(page);
        await expect(reloaded.locator('blockquote')).toContainText('Workspace reply works on any theme.');
    });
});

test('#63 toggling discussion or enabling comments while sharing preserves stored HTML for users without unfiltered_html (#579)', async ({
    site,
}) => {
    const ksesMarkup =
        '<!-- wp:html --><iframe src="https://example.test/embed" title="Quarterly chart"></iframe><!-- /wp:html -->\n\n' +
        BLOCK('Keep this block intact.');

    // 1. Admin creates a private page with KSES-sensitive block HTML and grants edit to subscriber (no unfiltered_html).
    const pageId = await site.createPage('Embed Discussion Page', ksesMarkup, {
        status: 'private',
        comment_status: 'closed',
    });
    const beforePage = await site.api('GET', `/wp/v2/pages/${pageId}`, { context: 'edit' });
    const initialPageRaw = beforePage.content.raw;
    expect(initialPageRaw).toContain('<iframe src="https://example.test/embed"');

    const grantRes = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/grants`, {
        email: 'reader@example.test',
        level: 'edit',
    });
    const readerGrantId = grantRes.grants.find((g) => g.email === 'reader@example.test').id;

    // Scoped editor (subscriber) opens and closes comments through the workspace Discuss UI.
    const reader = await site.login('reader');
    const readerNonce = await (await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    await site.open(reader, 'read/' + pageId);
    const readerDiscuss = await openDiscussDialog(reader);
    await readerDiscuss.getByRole('button', { name: 'Enable comments', exact: true }).click();
    const allowToggle = readerDiscuss.getByRole('checkbox', { name: 'Allow comments' });
    await expect(allowToggle).toBeChecked();

    const afterOpenPage = await site.api('GET', `/wp/v2/pages/${pageId}`, { context: 'edit' });
    expect(afterOpenPage.comment_status).toBe('open');
    expect(afterOpenPage.content.raw).toBe(initialPageRaw);

    await allowToggle.click();
    await expect(allowToggle).not.toBeChecked();

    const afterClosePage = await site.api('GET', `/wp/v2/pages/${pageId}`, { context: 'edit' });
    expect(afterClosePage.comment_status).toBe('closed');
    expect(afterClosePage.content.raw).toBe(initialPageRaw);

    // Downgrading the scoped editor to view denies discussion-settings writes.
    await site.api('PATCH', `/wp-mem/v1/sharing/pages/${pageId}/grants/${readerGrantId}`, { level: 'view' });
    const deniedToggle = await reader.request.post('/', {
        headers: { 'X-WP-Nonce': readerNonce },
        params: { rest_route: `/wp-mem/v1/sharing/pages/${pageId}/discussion-settings` },
        data: { commentsOpen: true },
    });
    expect(deniedToggle.status()).toBe(403);

    // 2. Author owner (no unfiltered_html) enables comments via Share dialog and via enable_comments while sharing.
    const authorUser = await site.post('/wp/v2/users', {
        username: 'author579',
        email: 'author579@example.test',
        password: process.env.WP_MEM_E2E_PASSWORD,
        roles: ['author'],
    });
    const postRes = await site.post('/wp/v2/posts', {
        title: 'Author Embed Post',
        content: ksesMarkup,
        status: 'private',
        author: authorUser.id,
        comment_status: 'closed',
    });
    const postId = postRes.id;
    const beforePost = await site.api('GET', `/wp/v2/posts/${postId}`, { context: 'edit' });
    const initialPostRaw = beforePost.content.raw;
    expect(initialPostRaw).toContain('<iframe src="https://example.test/embed"');

    const author = await site.login('author579');
    const authorNonce = await (await author.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    await site.open(author, 'read/' + postId);
    await author.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const shareDialog = author.getByRole('dialog', { name: 'Share post' });
    await expect(shareDialog).toBeVisible();
    const shareEnableToggle = shareDialog.getByRole('checkbox', { name: 'Allow comments on this page' });
    await expect(shareEnableToggle).toBeVisible();
    await shareEnableToggle.click();
    await expect(author.locator('.wm-notifications')).toContainText('Comments enabled on this page.');

    const afterShareToggle = await site.api('GET', `/wp/v2/posts/${postId}`, { context: 'edit' });
    expect(afterShareToggle.comment_status).toBe('open');
    expect(afterShareToggle.content.raw).toBe(initialPostRaw);

    // Close comments, then exercise enable_comments=true directly on share-link creation as the Author owner.
    await site.post(`/wp-mem/v1/sharing/pages/${postId}/discussion-settings`, { commentsOpen: false });
    const enableViaLink = await author.request.post('/', {
        headers: { 'X-WP-Nonce': authorNonce },
        params: { rest_route: `/wp-mem/v1/sharing/pages/${postId}/links` },
        data: { level: 'comment', label: 'Author enabled link', enable_comments: true },
    });
    expect(enableViaLink.status()).toBe(200);

    const afterShareLink = await site.api('GET', `/wp/v2/posts/${postId}`, { context: 'edit' });
    expect(afterShareLink.comment_status).toBe('open');
    expect(afterShareLink.content.raw).toBe(initialPostRaw);
});

// #64 — Attach comments to selected text

test('#64 editor attaches a private note to selected page text and keeps it hidden from non-editors', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Annual Revenue Report',
        BLOCK('Revenue grew 42 percent year over year in the autumn quarter.'),
        { comment_status: 'open' }
    );

    await site.open(page, 'read/' + pageId);
    await expect(page.locator('.wm-doc-body')).toContainText('42 percent year over year');
    await selectPhraseInDocBody(page, '42 percent year over year');

    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    const attachCheckbox = discuss.getByRole('checkbox', { name: 'Attach to “42 percent year over year”' });
    await expect(attachCheckbox).toBeVisible();
    await expect(attachCheckbox).toBeChecked();

    await discuss.getByRole('textbox', { name: 'Add note' }).fill('Verify this figure against finance spreadsheet.');
    await discuss.getByRole('button', { name: 'Add note' }).click();
    await expect(discuss.locator('blockquote')).toContainText('42 percent year over year');
    await expect(discuss).toContainText('Verify this figure against finance spreadsheet.');

    // Persists across reload for editors.
    await reloadWorkspace(page);
    const reloaded = await openDiscussDialog(page);
    await reloaded.getByRole('tab', { name: 'Private notes' }).click();
    await expect(reloaded.locator('blockquote')).toContainText('42 percent year over year');
    await expect(reloaded).toContainText('Verify this figure against finance spreadsheet.');

    // Non-editor reader cannot see Private notes tab or anchored note text.
    const reader = await site.login('reader');
    await site.open(reader, 'read/' + pageId);
    const readerDiscuss = await openDiscussDialog(reader);
    await expect(readerDiscuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
    await expect(readerDiscuss).not.toContainText('Verify this figure against finance spreadsheet.');
});

test('#64 anchored note indicates when the quoted text has changed on the page', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Budget Proposal',
        BLOCK('Original claim about budget allocation for infrastructure.')
    );

    await site.open(page, 'read/' + pageId);
    await selectPhraseInDocBody(page, 'Original claim about budget allocation');

    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(discuss.getByRole('checkbox', { name: 'Attach to “Original claim about budget allocation”' })).toBeChecked();
    await discuss.getByRole('textbox', { name: 'Add note' }).fill('Needs CFO citation.');
    await discuss.getByRole('button', { name: 'Add note' }).click();
    await expect(discuss.locator('blockquote')).toContainText('Original claim about budget allocation');
    await expect(discuss.locator('blockquote')).not.toContainText('(text changed)');
    await discuss.getByRole('button', { name: 'Close' }).click();

    // Edit the page in Gutenberg so the quoted passage no longer exists.
    const canvas = await site.editor(page, pageId);
    const para = canvas.locator('p').filter({ hasText: 'Original claim about budget allocation' });
    await para.click({ clickCount: 3 });
    await page.keyboard.press('Backspace');
    await page.keyboard.type('Audited budget summary approved by finance.');
    await expect(canvas.locator('p', { hasText: 'Audited budget summary approved by finance.' })).toBeVisible();
    await expect(para).toHaveCount(0);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('.components-snackbar')).toContainText(/updated|saved/i);

    await test.step('Reopen Discuss -> Private notes: anchor is preserved and flagged as (text changed).', async () => {
        await site.open(page, 'read/' + pageId);
        const discussAfterEdit = await openDiscussDialog(page);
        await discussAfterEdit.getByRole('tab', { name: 'Private notes' }).click();
        await expect(discussAfterEdit.locator('blockquote')).toContainText('Original claim about budget allocation (text changed)');
        await expect(discussAfterEdit).toContainText('Needs CFO citation.');
    });
});

test('#64 saved reading note navigates back to its quote after another editor replies, nearby words change and the page reloads', async ({
    page,
    site,
}) => {
    const filler = Array.from({ length: 18 }, (_, i) => BLOCK(`Background section ${i + 1} with quarterly context.`)).join('\n');
    const pageId = await site.createPage(
        'Draft Budget Review',
        filler + '\n' + BLOCK('Before the budget forecast.'),
        { comment_status: 'open' }
    );

    await site.open(page, 'read/' + pageId);
    await selectPhraseInDocBody(page, 'budget');

    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(discuss.getByRole('checkbox', { name: /Attach to.*budget/ })).toBeChecked();
    await discuss.getByRole('textbox', { name: 'Add note', exact: true }).fill('Confirm totals');
    await discuss.getByRole('button', { name: 'Add note', exact: true }).click();
    await expect(discuss.locator('blockquote').first()).toContainText('budget');
    await discuss.getByRole('button', { name: 'Close', exact: true }).click();

    // Another editor reads the saved note and replies.
    const editor = await site.login('editor');
    await site.open(editor, 'read/' + pageId);
    const editorDiscuss = await openDiscussDialog(editor);
    await editorDiscuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(editorDiscuss).toContainText('Confirm totals');
    await editorDiscuss.getByRole('button', { name: 'Reply', exact: true }).click();
    await editorDiscuss.getByRole('textbox', { name: 'Send reply', exact: true }).fill('Confirmed by team');
    await editorDiscuss.getByRole('button', { name: 'Send reply', exact: true }).click();
    await expect(editorDiscuss).toContainText('Confirmed by team');
    await editorDiscuss.getByRole('button', { name: 'Close', exact: true }).click();

    let fresh;
    let reader;
    let readerDiscuss;
    await test.step('Nearby words change before the quoted word, then the reading view reloads at the top.', async () => {
        await site.post('/wp/v2/pages/' + pageId, {
            content: filler + '\n' + BLOCK('Revised. Before the budget forecast.'),
        });
        await reloadWorkspace(page);
        await page.evaluate(() => {
            const scroller = document.querySelector('#wm-content');
            if (scroller) scroller.scrollTop = 0;
            window.getSelection()?.removeAllRanges();
        });

        fresh = await openDiscussDialog(page);
        await fresh.getByRole('tab', { name: 'Private notes' }).click();
        await expect(fresh).toContainText('Confirmed by team');
        await expect(fresh.locator('blockquote').first()).toHaveText(/budget/);
        await expect(fresh).not.toContainText('text changed');

        const locate = fresh
            .locator('blockquote')
            .first()
            .getByRole('button')
            .or(fresh.locator('blockquote').first().getByRole('link'));
        await expect(locate).toBeVisible();
        await locate.click();

        await expect(page.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
        await expect.poll(() => page.evaluate(() => String(window.getSelection()))).toBe('budget');
        const inView = await page.evaluate(() => {
            const sel = window.getSelection();
            if (!sel || !sel.rangeCount) return false;
            const rect = sel.getRangeAt(0).getBoundingClientRect();
            const scroller = document.querySelector('#wm-content')?.getBoundingClientRect();
            if (!scroller) return rect.top >= 0 && rect.bottom <= window.innerHeight;
            return rect.height > 0 && rect.top >= scroller.top - 2 && rect.bottom <= scroller.bottom + 2;
        });
        expect(inView, 'Located quote should be scrolled into view').toBe(true);

        // Non-editor reader still sees no private notes or anchor controls.
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        readerDiscuss = await openDiscussDialog(reader);
        await expect(readerDiscuss.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
        await expect(readerDiscuss).not.toContainText('Confirm totals');
        await expect(readerDiscuss).not.toContainText('Confirmed by team');
    });
});

test('#64 reading note disambiguates repeated quotes and handles ambiguous and orphaned anchors safely', async ({
    page,
    site,
}) => {
    const filler = Array.from({ length: 16 }, (_, i) => BLOCK(`Spacer paragraph ${i + 1} between sections.`)).join('\n');
    const pageId = await site.createPage(
        'Repeated Budget Notes',
        BLOCK('Draft budget overview for Q1.') + '\n' + filler + '\n' + BLOCK('Final budget forecast for Q2.')
    );

    await site.open(page, 'read/' + pageId);
    // Select the SECOND occurrence of "budget" in the lower paragraph.
    const selectedSecond = await page.evaluate(() => {
        const target = Array.from(document.querySelectorAll('.wm-doc-body p')).find((el) =>
            el.textContent.includes('Final budget forecast for Q2.')
        );
        if (!target || !target.firstChild) return false;
        const idx = target.firstChild.data.indexOf('budget');
        if (idx < 0) return false;
        const range = document.createRange();
        range.setStart(target.firstChild, idx);
        range.setEnd(target.firstChild, idx + 6);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        return sel.toString() === 'budget';
    });
    expect(selectedSecond).toBe(true);

    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    await discuss.getByRole('textbox', { name: 'Add note', exact: true }).fill('Verify Q2 numbers');
    await discuss.getByRole('button', { name: 'Add note', exact: true }).click();
    await expect(discuss).toContainText('Verify Q2 numbers');
    await discuss.getByRole('button', { name: 'Close', exact: true }).click();

    await test.step('Seed an uncontextualized note whose quote appears twice (genuinely ambiguous).', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
            content: 'Unscoped note without context',
            anchor: { quote: 'budget' },
        });

    });
    let reopened;
    await test.step('Nearby words change before both sections, then reload at the top.', async () => {
        await site.post('/wp/v2/pages/' + pageId, {
            content:
                BLOCK('Intro update. Draft budget overview for Q1.') +
                '\n' +
                filler +
                '\n' +
                BLOCK('Updated budget forecast for Q2.'),
        });
        await reloadWorkspace(page);
        await page.evaluate(() => {
            const scroller = document.querySelector('#wm-content');
            if (scroller) scroller.scrollTop = 0;
            window.getSelection()?.removeAllRanges();
        });

        reopened = await openDiscussDialog(page);
        await reopened.getByRole('tab', { name: 'Private notes' }).click();

    });
    await test.step('Ambiguous note must not offer a jump control that guesses an occurrence.', async () => {
        const ambiguousCard = reopened
            .getByText('Unscoped note without context', { exact: true })
            .locator('xpath=ancestor::div[blockquote][1]');
        await expect(ambiguousCard.locator('blockquote').first()).toContainText('budget (multiple matches)');
        await expect(
            ambiguousCard.locator('blockquote').first().getByRole('button').or(ambiguousCard.locator('blockquote').first().getByRole('link'))
        ).toHaveCount(0);

    });
    await test.step('Contextualized note resolves cleanly to the second occurrence and scrolls it into view.', async () => {
        const contextualCard = reopened
            .getByText('Verify Q2 numbers', { exact: true })
            .locator('xpath=ancestor::div[blockquote][1]');
        const locateSecond = contextualCard
            .locator('blockquote')
            .first()
            .getByRole('button')
            .or(contextualCard.locator('blockquote').first().getByRole('link'));
        await expect(locateSecond).toBeVisible();
        await locateSecond.click();

        await expect(page.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
        const located = await page.evaluate(() => {
            const sel = window.getSelection();
            if (!sel || !sel.rangeCount) return { text: '', paragraph: '' };
            const range = sel.getRangeAt(0);
            const p =
                range.startContainer.nodeType === Node.TEXT_NODE
                    ? range.startContainer.parentElement?.closest('p')
                    : range.startContainer.closest?.('p');
            return { text: String(sel), paragraph: p?.textContent || '' };
        });
        expect(located.text).toBe('budget');
        expect(located.paragraph).toContain('Updated budget forecast for Q2.');

    });
    await test.step('Delete all occurrences of "budget": both notes become orphaned with no jump control.', async () => {
        await site.post('/wp/v2/pages/' + pageId, {
            content: BLOCK('Audited summary approved by finance.'),
        });
        await reloadWorkspace(page);
        const afterDelete = await openDiscussDialog(page);
        await afterDelete.getByRole('tab', { name: 'Private notes' }).click();
        await expect(afterDelete.locator('blockquote')).toHaveCount(2);
        for (let i = 0; i < 2; i++) {
            const quoteEl = afterDelete.locator('blockquote').nth(i);
            await expect(quoteEl).toContainText('budget (text changed)');
            await expect(quoteEl.getByRole('button').or(quoteEl.getByRole('link'))).toHaveCount(0);
        }
    });
});

test('#64 preserves Show in editor in the block editor while reading view navigates back to the quote', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage('Editor And Reader Anchor', BLOCK('Before the budget forecast.'));

    await site.open(page, 'edit/' + pageId);
    const editorFrame = page.frameLocator('iframe.wm-editor');
    const canvas = editorFrame.frameLocator('iframe[name="editor-canvas"]');
    await expect(canvas.locator('p', { hasText: 'Before the budget forecast.' })).toBeVisible();

    // Read the live Gutenberg block clientId and create an editor-anchored note.
    const blockId = await page.evaluate(() => {
        const frame = document.querySelector('iframe.wm-editor');
        const blocks = frame?.contentWindow?.wp?.data?.select('core/block-editor')?.getBlocks?.() || [];
        return blocks[0]?.clientId || '';
    });
    expect(blockId).not.toBe('');

    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
        content: 'Check this paragraph in both views.',
        anchor: {
            quote: 'budget',
            blockId,
            prefix: 'Before the ',
            suffix: ' forecast.',
        },
    });

    await test.step('In edit view, native "Show in editor" is preserved and focuses the block.', async () => {
        const editDiscuss = await openDiscussDialog(page);
        await editDiscuss.getByRole('tab', { name: 'Private notes' }).click();
        const showInEditor = editDiscuss.locator('blockquote').first().getByRole('button', { name: 'Show in editor', exact: true });
        await expect(showInEditor).toBeVisible();
        await showInEditor.click();
        await expect
            .poll(() =>
                page.evaluate(() => {
                    const frame = document.querySelector('iframe.wm-editor');
                    return frame?.contentWindow?.wp?.data?.select('core/block-editor')?.getSelectedBlockClientId?.() || '';
                })
            )
            .toBe(blockId);
        await editDiscuss.getByRole('button', { name: 'Close', exact: true }).click();

        // Switch to reading view and verify the quote navigates back and selects "budget".
        await page.locator('#wm-page-actions').getByRole('button', { name: 'Read', exact: true }).click();
        await expect(page.locator('.wm-doc-body')).toContainText('Before the budget forecast.');
        const readDiscuss = await openDiscussDialog(page);
        await readDiscuss.getByRole('tab', { name: 'Private notes' }).click();
        const locateInPage = readDiscuss
            .locator('blockquote')
            .first()
            .getByRole('button')
            .or(readDiscuss.locator('blockquote').first().getByRole('link'));
        await expect(locateInPage).toBeVisible();
        await expect(locateInPage).not.toHaveText('Show in editor');
        await locateInPage.click();

        await expect(page.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
        await expect.poll(() => page.evaluate(() => String(window.getSelection()))).toBe('budget');
    });
});

// #65 — Resolve and reopen discussion threads

test('#65 editor resolves a private note thread and reviews it under resolved notes', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Contract Addendum',
        BLOCK('Clause 4 indemnification terms.')
    );

    await site.open(page, 'read/' + pageId);
    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    await discuss.getByRole('textbox', { name: 'Add note' }).fill('Check legal wording before launch.');
    await discuss.getByRole('button', { name: 'Add note' }).click();
    await expect(discuss).toContainText('Check legal wording before launch.');

    await discuss.getByRole('button', { name: 'Reply', exact: true }).click();
    await discuss.getByRole('textbox', { name: 'Send reply' }).fill('Legal signed off.');
    await discuss.getByRole('button', { name: 'Send reply' }).click();
    await expect(discuss.locator('blockquote')).toContainText('Legal signed off.');
    await discuss.getByRole('button', { name: 'Close' }).click();
    await expect(page.locator('#wm-page-actions').getByRole('button', { name: 'Discuss (1)' })).toBeVisible();

    // Resolve the thread.
    const discussToResolve = await openDiscussDialog(page);
    await discussToResolve.getByRole('tab', { name: 'Private notes' }).click();
    await discussToResolve.getByRole('button', { name: 'Resolve', exact: true }).click();
    await expect(discussToResolve).toContainText('No notes yet.');

    // Toggle Show resolved notes ON to review resolved threads.
    await discussToResolve.getByRole('checkbox', { name: 'Show resolved notes' }).check();
    await expect(discussToResolve).toContainText('Check legal wording before launch.');
    await expect(discussToResolve.locator('blockquote')).toContainText('Legal signed off.');
    await expect(discussToResolve.getByRole('button', { name: 'Reopen', exact: true })).toBeVisible();
    await discussToResolve.getByRole('button', { name: 'Close' }).click();
    await expect(page.locator('#wm-page-actions').getByRole('button', { name: 'Discuss', exact: true })).toBeVisible();

    // Resolved state persists across reload.
    await reloadWorkspace(page);
    const reloaded = await openDiscussDialog(page);
    await reloaded.getByRole('tab', { name: 'Private notes' }).click();
    await expect(reloaded).toContainText('No notes yet.');
    await reloaded.getByRole('checkbox', { name: 'Show resolved notes' }).check();
    await expect(reloaded).toContainText('Check legal wording before launch.');
});

test('#65 another editor reopens a resolved thread and restores open status', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Pricing Sheet',
        BLOCK('Enterprise tier pricing.')
    );

    // Seed an already-resolved private note as precondition.
    const created = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
        content: 'Confirm pricing table currency.',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes/${created.noteId}/status`, {
        status: 'resolved',
    });

    // Editor opens resolved notes and reopens the thread.
    const editor = await site.login('editor');
    await site.open(editor, 'read/' + pageId);
    const editorDiscuss = await openDiscussDialog(editor);
    await editorDiscuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(editorDiscuss).toContainText('No notes yet.');
    await editorDiscuss.getByRole('checkbox', { name: 'Show resolved notes' }).check();
    await expect(editorDiscuss).toContainText('Confirm pricing table currency.');

    await editorDiscuss.getByRole('button', { name: 'Reopen', exact: true }).click();
    await expect(editorDiscuss).toContainText('No notes yet.');
    await editorDiscuss.getByRole('checkbox', { name: 'Show resolved notes' }).uncheck();
    await expect(editorDiscuss).toContainText('Confirm pricing table currency.');
    await expect(editorDiscuss.getByRole('button', { name: 'Resolve', exact: true })).toBeVisible();
    await editorDiscuss.getByRole('button', { name: 'Close' }).click();
    await expect(editor.locator('#wm-page-actions').getByRole('button', { name: 'Discuss (1)' })).toBeVisible();

    // Admin sees the reopened thread in open notes.
    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await adminDiscuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(adminDiscuss).toContainText('Confirm pricing table currency.');
});

test('#65 core Notes preserve inline selection across resolve, reload and second-editor reopen without reattaching edited text', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage(
        'Launch Readiness Signoff',
        BLOCK('Confirm deadline with operations.') + '\n' + BLOCK('Verify budget with finance.')
    );

    // Create two native WordPress core Note threads anchored to single words via core Notes REST + block markup.
    const note1 = await site.post('/wp/v2/comments', {
        post: pageId,
        content: 'Double check deadline before sending invites.',
        type: 'note',
        status: 'hold',
    });
    const note2 = await site.post('/wp/v2/comments', {
        post: pageId,
        content: 'Confirm budget totals remain current.',
        type: 'note',
        status: 'hold',
    });
    await site.post('/wp/v2/pages/' + pageId, {
        content:
            `<!-- wp:paragraph {"metadata":{"noteId":${note1.id}}} --><p>Confirm <mark class="wp-note" data-id="${note1.id}">deadline</mark> with operations.</p><!-- /wp:paragraph -->\n` +
            `<!-- wp:paragraph {"metadata":{"noteId":${note2.id}}} --><p>Verify <mark class="wp-note" data-id="${note2.id}">budget</mark> with finance.</p><!-- /wp:paragraph -->`,
    });

    // Session 1 (admin): reply to thread 1 via wp-mem Discuss, then resolve thread 1 in native WordPress editor
    // (which strips mark.wp-note[data-id=note1.id] while leaving note2 highlighted), and save.
    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await adminDiscuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(adminDiscuss).toContainText('Double check deadline before sending invites.');
    await expect(adminDiscuss).toContainText('Confirm budget totals remain current.');
    await adminDiscuss.getByRole('button', { name: 'Reply', exact: true }).first().click();
    await adminDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Operations confirmed Friday.');
    await adminDiscuss.getByRole('button', { name: 'Send reply' }).click();
    await expect(adminDiscuss).toContainText('Operations confirmed Friday.');
    await adminDiscuss.getByRole('button', { name: 'Close' }).click();

    const adminCanvas = await site.editor(page, pageId);
    await expect(adminCanvas.locator(`mark.wp-note[data-id="${note1.id}"]`)).toHaveText('deadline');
    await expect(adminCanvas.locator(`mark.wp-note[data-id="${note2.id}"]`)).toHaveText('budget');

    // Open the native WordPress Notes sidebar, select thread 1 to reveal actions, resolve it, and save.
    const notesToggle = page.getByRole('button', { name: /^All notes|^Notes/i }).first();
    await expect(notesToggle).toBeVisible();
    await notesToggle.click();
    const note1Card = page.getByRole('treeitem', { name: /Double check deadline before sending invites\./ });
    await expect(note1Card).toBeVisible();
    await note1Card.click();
    await note1Card.getByRole('button', { name: /Resolve/i }).first().click();
    await expect(adminCanvas.locator(`mark.wp-note[data-id="${note1.id}"]`)).toHaveCount(0);
    await expect(adminCanvas.locator(`mark.wp-note[data-id="${note2.id}"]`)).toHaveText('budget');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('.components-snackbar')).toContainText(/updated|saved/i);
    await site.open(page, 'read/' + pageId);

    let editor;
    await test.step('Session 2 (editor): open editor fresh, take over post lock if present, verify thread 2 is still highlighted,', async () => {
        // filter Resolved, reopen thread 1, and confirm wp-mem restores the exact mark.wp-note highlight on "deadline".
        editor = await site.login('editor');
        let editorCanvas = await site.editor(editor, pageId);
        const takeOver = editor.getByRole('link', { name: 'Take over' });
        if (await takeOver.isVisible().catch(() => false)) {
            await takeOver.click();
            editorCanvas = editor.frameLocator('iframe[name="editor-canvas"]');
            await expect(editorCanvas.locator('.block-editor-block-list__layout.is-root-container')).toBeVisible();
        }
        await expect(editorCanvas.locator(`mark.wp-note[data-id="${note1.id}"]`)).toHaveCount(0);
        await expect(editorCanvas.locator(`mark.wp-note[data-id="${note2.id}"]`)).toHaveText('budget');

        await editor.getByRole('button', { name: /^All notes|^Notes/i }).first().click();
        const filterButton = editor.getByRole('button', { name: /^Filter/i }).first();
        await expect(filterButton).toBeVisible();
        await filterButton.click();
        await editor.getByRole('menuitemradio', { name: 'Resolved' }).or(editor.getByRole('menuitem', { name: 'Resolved' })).first().click();
        await editor.keyboard.press('Escape');

        const resolvedCard = editor.getByRole('treeitem', { name: /Double check deadline before sending invites\./ });
        await expect(resolvedCard).toBeVisible();
        await resolvedCard.click();
        await expect(resolvedCard).toContainText('Operations confirmed Friday.');
        await resolvedCard.getByRole('button', { name: 'Actions' }).first().click();
        await editor.getByRole('menuitem', { name: 'Reopen' }).click();

        // Exact highlight returns on "deadline" while thread 2 stays untouched.
        await expect(editorCanvas.locator(`mark.wp-note[data-id="${note1.id}"]`)).toHaveText('deadline');
        await expect(editorCanvas.locator(`mark.wp-note[data-id="${note2.id}"]`)).toHaveText('budget');
        await editor.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(editor.locator('.components-snackbar')).toContainText(/updated|saved/i);

        // Reload editor and check workspace Discuss: both quote, highlight, and reply survived reload.
        await editor.reload();
        const reloadedCanvas = editor.frameLocator('iframe[name="editor-canvas"]');
        await expect(reloadedCanvas.locator(`mark.wp-note[data-id="${note1.id}"]`)).toHaveText('deadline');
        await expect(reloadedCanvas.locator(`mark.wp-note[data-id="${note2.id}"]`)).toHaveText('budget');

    });
    await test.step('Now simulate resolving thread 1, editing the source word from "deadline" to "schedule"', async () => {
        // (with "deadline" placed in an unrelated third paragraph), and reopening: never reattach to unrelated words!
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes/note_core_${note1.id}/status`, { status: 'resolved' });
        await site.post('/wp/v2/pages/' + pageId, {
            content:
                `<!-- wp:paragraph {"metadata":{"noteId":${note1.id}}} --><p>Confirm schedule with operations.</p><!-- /wp:paragraph -->\n` +
                `<!-- wp:paragraph {"metadata":{"noteId":${note2.id}}} --><p>Verify <mark class="wp-note" data-id="${note2.id}">budget</mark> with finance.</p><!-- /wp:paragraph -->\n` +
                BLOCK('Unrelated archive deadline reference.'),
        });
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes/note_core_${note1.id}/status`, { status: 'open' });

        const afterEditCanvas = await site.editor(editor, pageId);
        await expect(afterEditCanvas.locator(`mark.wp-note[data-id="${note2.id}"]`)).toHaveText('budget');
        await expect(afterEditCanvas.locator(`mark.wp-note[data-id="${note1.id}"]`)).toHaveCount(0);

        await site.open(editor, 'read/' + pageId);
        const afterEditDiscuss = await openDiscussDialog(editor);
        await afterEditDiscuss.getByRole('tab', { name: 'Private notes' }).click();
        await expect(afterEditDiscuss).toContainText('deadline (text changed)');
        await expect(afterEditDiscuss).toContainText('Operations confirmed Friday.');
        await expect(afterEditDiscuss).toContainText('budget');

    });
    let reader;
    let readerNonce;
    await test.step('Reader cannot view or mutate editorial notes in UI or REST.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        await expect(reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toHaveCount(0);
        readerNonce = await (await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const readerMutate = await reader.request.post('/', {
            params: { rest_route: `/wp-mem/v1/sharing/pages/${pageId}/notes/note_core_${note1.id}/status` },
            headers: { 'X-WP-Nonce': readerNonce },
            data: { status: 'resolved' },
        });
        expect(readerMutate.status()).toBe(403);
    });
});

// #66 — Mention people, pages and dates in text

test('#66 block editor inline mention picker inserts person, page and date mentions that render on frontend', async ({ page, site }) => {
    const targetPageId = await site.createPage('Roadmap Q4', BLOCK('Quarterly roadmap targets.'));
    const hostPageId = await site.createPage('Kickoff Notes', BLOCK('Owner:'));

    const canvas = await site.editor(page, hostPageId);
    const paragraph = canvas.locator('p').filter({ hasText: 'Owner:' });
    await expect(paragraph).toBeVisible();
    await paragraph.click();
    await page.keyboard.press('End');

    const listbox = page.getByRole('listbox', { name: 'Inline mention suggestions' });

    await test.step('Person mention via inline @ trigger.', async () => {
        await page.keyboard.type(' @editor');
        await expect(listbox).toBeVisible();
        await listbox.getByRole('option', { name: /editor/i }).first().click();

    });
    await test.step('Page mention via inline @ trigger.', async () => {
        await page.keyboard.type('see @Roadmap');
        await expect(listbox).toBeVisible();
        await listbox.getByRole('option', { name: /Roadmap Q4/ }).first().click();

    });
    await test.step('Explicit ISO date mention via inline @ trigger.', async () => {
        await page.keyboard.type('due @2027-05-01');
        await expect(listbox).toBeVisible();
        await listbox.getByRole('option', { name: /2027-05-01/ }).first().click();

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.locator('.components-snackbar')).toContainText(/updated|saved/i);

        // Visit frontend page and verify resolved person, page, and date mention chips.
        await page.goto('/?page_id=' + hostPageId);
        const personMention = page.locator('a.wp-mem-mention--person');
        await expect(personMention).toHaveText('@editor');

        const pageMention = page.locator('a.wp-mem-mention--page');
        await expect(pageMention).toHaveText('Roadmap Q4');
        await expect(pageMention).toHaveAttribute('href', new RegExp(`page_id=${targetPageId}`));

        const dateMention = page.locator('time.wp-mem-mention--date');
        await expect(dateMention).toHaveText('2027-05-01');
        await expect(dateMention).toHaveAttribute('datetime', '2027-05-01');
    });
});

test('#66 private page mention is masked on frontend for readers without access', async ({ page, site }) => {
    const privateId = await site.createPage(
        'Secret Merger Plan',
        BLOCK('Confidential acquisition details.'),
        { status: 'private' }
    );
    const publicId = await site.createPage('Company Status', BLOCK('Reference:'));

    const canvas = await site.editor(page, publicId);
    const paragraph = canvas.locator('p').filter({ hasText: 'Reference:' });
    await paragraph.click();
    await page.keyboard.press('End');

    const listbox = page.getByRole('listbox', { name: 'Inline mention suggestions' });
    await page.keyboard.type(' @Secret');
    await expect(listbox).toBeVisible();
    await listbox.getByRole('option', { name: /Secret Merger Plan/ }).first().click();

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('.components-snackbar')).toContainText(/updated|saved/i);

    // Admin sees the resolved private page title link on frontend.
    await page.goto('/?page_id=' + publicId);
    await expect(page.locator('a.wp-mem-mention--page')).toContainText('Secret Merger Plan');
    await expect(page.locator('a.wp-mem-mention--page')).toHaveAttribute('href', new RegExp(`page_id=${privateId}`));

    // Subscriber without access sees masked "Restricted page" without leaking the title.
    const reader = await site.login('reader');
    await reader.goto('/?page_id=' + publicId);
    await expect(reader.locator('.wp-mem-mention--restricted')).toHaveText('Restricted page');
    await expect(reader.locator('body')).not.toContainText('Secret Merger Plan');

    // #545: Anonymous REST page excerpt and public core search never leak the private mention title.
    const visitor = await site.visitor();
    const anonPageRes = await visitor.request.get('/index.php', {
        params: { rest_route: `/wp/v2/pages/${publicId}` },
    });
    expect(anonPageRes.status()).toBe(200);
    const anonPage = await anonPageRes.json();
    expect(anonPage.content.rendered).not.toContain('Secret Merger Plan');
    expect(anonPage.content.rendered).toContain('Restricted page');
    expect(anonPage.excerpt.rendered).not.toContain('Secret Merger Plan');
    expect(anonPage.excerpt.rendered).toContain('Restricted page');
    const anonSearchRes = await visitor.request.get('/index.php', {
        params: { rest_route: '/wp/v2/search', search: 'Secret Merger Plan' },
    });
    expect(anonSearchRes.status()).toBe(200);
    expect((await anonSearchRes.json()).map((item) => item.id)).not.toContain(publicId);

    // #544 & #546: Internal page mentioning the private page stays masked in document ?context=edit,
    // workspace search, and capture matching for a Subscriber.
    const internalId = await site.createPage(
        'Internal Mention Status',
        `<!-- wp:paragraph --><p>Internal review: <span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="${privateId}">Secret Merger Plan</span></p><!-- /wp:paragraph -->`,
        { status: 'private', meta: { _wp_mem_audience: 'internal' } }
    );
    const readerNonce = await (await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    const editCtxDocRes = await reader.request.get('/index.php', {
        headers: { 'X-WP-Nonce': readerNonce },
        params: { rest_route: `/wp-mem/v1/document/${internalId}`, context: 'edit' },
    });
    expect(editCtxDocRes.status()).toBe(200);
    const editCtxDoc = await editCtxDocRes.json();
    expect(editCtxDoc.html).toContain('Restricted page');
    expect(editCtxDoc.html).not.toContain('Secret Merger Plan');

    const readerSearchSecretRes = await reader.request.get('/index.php', {
        headers: { 'X-WP-Nonce': readerNonce },
        params: { rest_route: '/wp-mem/v1/search', q: 'Secret Merger Plan' },
    });
    expect(readerSearchSecretRes.status()).toBe(200);
    expect((await readerSearchSecretRes.json()).total).toBe(0);

    const readerSearchHostRes = await reader.request.get('/index.php', {
        headers: { 'X-WP-Nonce': readerNonce },
        params: { rest_route: '/wp-mem/v1/search', q: 'Internal Mention Status' },
    });
    expect(readerSearchHostRes.status()).toBe(200);
    const readerSearchHost = await readerSearchHostRes.json();
    expect(readerSearchHost.total).toBe(1);
    expect(readerSearchHost.results[0].snippet).toContain('Restricted page');
    expect(readerSearchHost.results[0].snippet).not.toContain('Secret Merger Plan');

    const readerCaptureSecretRes = await reader.request.post('/index.php?rest_route=%2Fwp-mem%2Fv1%2Fcapture%2Fmatches', {
        headers: { 'X-WP-Nonce': readerNonce },
        data: { title: 'Secret Merger Plan', text: 'Secret Merger Plan' },
    });
    expect(readerCaptureSecretRes.status()).toBe(200);
    expect((await readerCaptureSecretRes.json()).total).toBe(0);

    // Workspace search UI for Subscriber also masks the snippet in the browser.
    await site.open(reader, 'home');
    await reader.locator('#wm-sidebar [data-wm-action="search"]').click();
    const searchDialog = reader.getByRole('dialog', { name: 'Search workspace' });
    await expect(searchDialog).toBeVisible();
    await searchDialog.getByRole('searchbox', { name: 'Search' }).fill('Internal Mention Status');
    const searchResults = searchDialog.getByRole('menu', { name: 'Results and actions' });
    await expect(searchResults).toContainText('Internal Mention Status');
    await expect(searchResults).toContainText('Restricted page');
    await expect(searchResults).not.toContainText('Secret Merger Plan');
});

test('#66 discussion composer mentions people, pages and dates and hides inaccessible pages from suggestions', async ({ page, site }) => {
    await site.createPage('Executive Compensation', BLOCK('Private figures.'), { status: 'private' });
    await site.createPage('Executive Summary', BLOCK('Project overview.'));
    const sprintId = await site.createPage('Sprint Review', BLOCK('Weekly sprint notes.'), { comment_status: 'open' });

    await site.open(page, 'read/' + sprintId);
    const discuss = await openDiscussDialog(page);

    await typeComposerMention(discuss, 'Post comment', 'Review with ', 'editor', 'editor');
    await typeComposerMention(discuss, 'Post comment', 'about ', 'Executive', 'Executive Summary');
    await typeComposerMention(discuss, 'Post comment', 'by ', '2027-06-15', '2027-06-15');
    await discuss.getByRole('button', { name: 'Post comment' }).click();

    await expect(discuss.locator('p', { hasText: 'Review with @editor' })).toContainText('2027-06-15');
    await expect(discuss.locator('span', { hasText: 'Executive Summary' })).toBeVisible();

    const reader = await site.login('reader');
    await site.open(reader, 'read/' + sprintId);
    const readerDiscuss = await openDiscussDialog(reader);
    await expect(readerDiscuss.locator('span', { hasText: 'Executive Summary' })).toBeVisible();

    // Both titles match the same query. Wait for the permitted hit before checking exclusion.
    const readerBox = readerDiscuss.getByRole('textbox', { name: 'Post comment' });
    await readerBox.click();
    await readerBox.pressSequentially('@Executive');
    const suggestions = readerDiscuss.getByLabel('Mention suggestions');
    await expect(suggestions.getByRole('menuitem', { name: 'Executive Summary' })).toBeVisible();
    await expect(suggestions).not.toContainText('Executive Compensation');
});

test('#66 conceals a private page title in both the mention tag and the shared comment text', async ({ page, site }) => {
    await site.createPage('Executive Compensation', BLOCK('Private figures.'), { status: 'private' });
    const host = await site.createPage('Weekly update', BLOCK('Status.'), { comment_status: 'open' });
    await site.open(page, 'read/' + host);
    const discuss = await openDiscussDialog(page);
    await typeComposerMention(discuss, 'Post comment', 'Please review ', 'Executive', 'Executive Compensation');
    await typeComposerMention(discuss, 'Post comment', 'with ', 'reader', 'reader');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss.locator('span', { hasText: 'Executive Compensation' })).toBeVisible();

    let reader;
    let readerDiscuss;
    let search;
    let readerMail;
    await test.step('Stored raw comment text does not persist the restricted page title in plain text.', async () => {
        const storedComments = await site.api('GET', `/wp/v2/comments?post=${host}&context=edit`);
        expect(storedComments.length).toBeGreaterThan(0);
        expect(storedComments[0].content.raw).not.toContain('Executive Compensation');

        reader = await site.login('reader');
        await site.open(reader, 'read/' + host);
        readerDiscuss = await openDiscussDialog(reader);
        await expect(readerDiscuss.locator('span', { hasText: 'Private page' })).toBeVisible();
        await expect(readerDiscuss.locator('p', { hasText: 'Please review' })).toBeVisible();
        await expect(readerDiscuss).not.toContainText('Executive Compensation');

        // Inbox and email notifications also conceal the private page title.
        await site.open(reader, 'inbox');
        await expect(reader.locator('#wm-content')).toContainText('Private page');
        await expect(reader.locator('#wm-content')).not.toContainText('Executive Compensation');

        await reader.locator('#wm-sidebar [data-wm-action="search"]').click();
        search = reader.getByRole('dialog', { name: 'Search workspace' });
        await search.getByRole('searchbox', { name: 'Search' }).fill('Please review');
        const results = search.getByRole('menu', { name: 'Results and actions' });
        await expect(results).toContainText('Please review Private page with @reader');
        await expect(results).not.toContainText('Executive Compensation');

        readerMail = site.mail().find((m) => m.to === 'reader@example.test' && /mentioned you/.test(m.subject));
        expect(readerMail, 'Mention email delivered to reader').toBeTruthy();
        expect(readerMail.message).toContain('Private page');
        expect(readerMail.message).not.toContain('Executive Compensation');
    });
});

test('#66 spaced relative dates, granted private page mentions, private-note scope and body mention notifications work end to end', async ({
    page,
    site,
}) => {
    const privateTargetId = await site.createPage(
        'Board Forecast Private',
        BLOCK('Confidential quarterly forecast.'),
        { status: 'private' }
    );
    const hostId = await site.createPage('Release Coordination', BLOCK('Owner:'), { comment_status: 'open' });
    const unsharedPrivateHostId = await site.createPage(
        'Executive Private Draft',
        BLOCK('Internal review:'),
        { status: 'private' }
    );

    const canvas = await site.editor(page, hostId);
    const paragraph = canvas.locator('p').filter({ hasText: 'Owner:' });
    await paragraph.click();
    await page.keyboard.press('End');

    const listbox = page.getByRole('listbox', { name: 'Inline mention suggestions' });

    await test.step('Multiword relative date typed directly in the paragraph stays open past the space!', async () => {
        await page.keyboard.type(' @next week');
        await expect(listbox).toBeVisible();
        const dateOption = listbox.getByRole('option', { name: /Next week|\d{4}-\d{2}-\d{2}/i }).first();
        await expect(dateOption).toBeVisible();
        await dateOption.click();

    });
    await test.step('Person mention and private page mention in the same paragraph.', async () => {
        await page.keyboard.type('with @editor');
        await expect(listbox).toBeVisible();
        await listbox.getByRole('option', { name: /editor/i }).first().click();

        await page.keyboard.type('see @Board');
        await expect(listbox).toBeVisible();
        await listbox.getByRole('option', { name: /Board Forecast Private/ }).first().click();

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.locator('.components-snackbar')).toContainText(/updated|saved/i);

    });
    let editor;
    await test.step('Editor receives 1 inbox event and 1 intercepted email for the new body person mention.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'inbox');
        await expect(editor.locator('#wm-content')).toContainText('Release Coordination');
        const firstEditorMails = site.mail().filter(
            (m) => m.to === 'editor@example.test' && /Release Coordination/.test(m.subject)
        );
        expect(firstEditorMails.length).toBe(1);

    });
    await test.step('Saving the page a second time with unrelated edits must NOT duplicate inbox or email alerts.', async () => {
        await paragraph.click();
        await page.keyboard.press('End');
        await page.keyboard.type(' confirmed.');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.locator('.components-snackbar')).toContainText(/updated|saved/i);
        const afterResaveMails = site.mail().filter(
            (m) => m.to === 'editor@example.test' && /Release Coordination/.test(m.subject)
        );
        expect(afterResaveMails.length).toBe(1);

    });
    await test.step('Mentioning an ineligible reader on an unshared private page body delivers ZERO inbox or email alerts.', async () => {
        await site.post('/wp/v2/pages/' + unsharedPrivateHostId, {
            content: '<!-- wp:paragraph --><p>Internal review: <span class="wp-mem-mention--person" data-wp-mem-mention-kind="person" data-wp-mem-mention-id="3">@reader</span></p><!-- /wp:paragraph -->',
        });
        const readerPrivMails = site.mail().filter(
            (m) => m.to === 'reader@example.test' && /Executive Private Draft/.test(m.subject)
        );
        expect(readerPrivMails.length).toBe(0);

    });
    let reader;
    let grantRes;
    let grantId;
    await test.step('Reopen Release Coordination as reader: masked before grant, resolved under grant, masked after revoke.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'read/' + hostId);
        await expect(reader.locator('time.wp-mem-mention--date')).toHaveAttribute('datetime', /^\d{4}-\d{2}-\d{2}$/);
        await expect(reader.locator('a.wp-mem-mention--person')).toHaveText('@editor');
        await expect(reader.locator('.wp-mem-mention--restricted')).toHaveText('Restricted page');
        await expect(reader.locator('.wm-doc-body')).not.toContainText('Board Forecast Private');

        grantRes = await site.post(`/wp-mem/v1/sharing/pages/${privateTargetId}/grants`, {
            email: 'reader@example.test',
            level: 'view',
        });
        grantId = grantRes.grants.find((g) => g.email === 'reader@example.test')?.id;
        expect(grantId).toBeTruthy();

        await reloadWorkspace(reader);
        await expect(reader.locator('a.wp-mem-mention--page')).toContainText('Board Forecast Private');
        await expect(reader.locator('a.wp-mem-mention--page')).toHaveAttribute('href', new RegExp(`page_id=${privateTargetId}`));

        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateTargetId}/grants/${grantId}`);
        await reloadWorkspace(reader);
        await expect(reader.locator('.wp-mem-mention--restricted')).toHaveText('Restricted page');
        await expect(reader.locator('.wm-doc-body')).not.toContainText('Board Forecast Private');

    });
    let discuss;
    let noteBox;
    await test.step('Private-note composer suggestions exclude ineligible readers and only suggest editors.', async () => {
        await site.open(page, 'read/' + hostId);
        discuss = await openDiscussDialog(page);
        await discuss.getByRole('tab', { name: 'Private notes' }).click();
        noteBox = discuss.getByRole('textbox', { name: 'Add note' });
        await noteBox.click();
        await noteBox.pressSequentially('@');
        const noteSuggestions = discuss.getByLabel('Mention suggestions');
        await expect(noteSuggestions.getByRole('menuitem', { name: 'editor' })).toBeVisible();
        await expect(noteSuggestions).not.toContainText('reader');
    });
});

// #67 — Notify people about mentions and replies

test('#67 mentioning a page author notifies them once without notifying the sender', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Launch Checklist',
        BLOCK('Pre-launch tasks.'),
        { comment_status: 'open', author: 2 }
    );

    await site.open(page, 'read/' + pageId);
    const discuss = await openDiscussDialog(page);
    await typeComposerMention(discuss, 'Post comment', 'Please review ', 'editor', 'editor');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss.locator('p', { hasText: 'Please review @editor' })).toBeVisible();

    await test.step('Sender (admin) does not receive a self-notification.', async () => {
        await site.open(page, 'inbox');
        await expect(page.locator('#wm-content')).toContainText('No updates yet.');

    });
    let editor;
    let cards;
    await test.step('Editor qualifies as both page author and mentioned user -> deduplicated into 1 mention notification.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'inbox');
        await expect(editor.locator('#wm-sidebar')).toContainText('Inbox (1)');
        cards = editor.locator('#wm-content .components-card');
        await expect(cards).toHaveCount(1);
        await expect(cards.first()).toContainText('Launch Checklist');
        await expect(cards.first()).toContainText('admin mentioned you:');
    });
});

test('#67 replying notifies prior thread participants and skips non-editors for private notes', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Design Critique',
        BLOCK('Typography and spacing notes.'),
        { comment_status: 'open' }
    );

    // Reader starts a comment thread.
    const reader = await site.login('reader');
    await site.open(reader, 'read/' + pageId);
    const readerDiscuss = await openDiscussDialog(reader);
    await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Can we adjust the header spacing?');
    await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(readerDiscuss.locator('p', { hasText: 'Can we adjust the header spacing?' })).toBeVisible();

    let adminDiscuss;
    await test.step('Admin replies without an explicit @mention -> reader is notified as a thread participant.', async () => {
        await site.open(page, 'read/' + pageId);
        adminDiscuss = await openDiscussDialog(page);
        await adminDiscuss.getByRole('button', { name: 'Reply', exact: true }).click();
        await adminDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Good catch, updated spacing.');
        await adminDiscuss.getByRole('button', { name: 'Send reply' }).click();
        await expect(adminDiscuss.locator('blockquote')).toContainText('Good catch, updated spacing.');

    });
    let noteBox;
    let cards;
    await test.step('Admin also tries to mention non-editor reader in a private editorial note:', async () => {
        // Private-note suggestions exclude ineligible readers (#66), and even a crafted
        // direct mention payload must NOT notify non-editor reader.
        await adminDiscuss.getByRole('tab', { name: 'Private notes' }).click();
        noteBox = adminDiscuss.getByRole('textbox', { name: 'Add note' });
        await noteBox.click();
        await noteBox.pressSequentially('Internal follow-up about @reader');
        await expect(adminDiscuss.getByLabel('Mention suggestions')).toHaveCount(0);
        await adminDiscuss.getByRole('button', { name: 'Add note' }).click();
        await expect(adminDiscuss.locator('p', { hasText: 'Internal follow-up about @reader' })).toBeVisible();
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
            content: 'Internal follow-up direct mention @reader',
            mentions: [{ type: 'person', id: 3 }],
        });

        await site.open(reader, 'inbox');
        await expect(reader.locator('#wm-sidebar')).toContainText('Inbox (1)');
        cards = reader.locator('#wm-content .components-card');
        await expect(cards).toHaveCount(1);
        await expect(cards.first()).toContainText('Design Critique');
        await expect(cards.first()).toContainText('admin replied: Good catch, updated spacing.');
        await expect(reader.locator('#wm-content')).not.toContainText('Internal follow-up');
    });
});

test('#67 clicking a second thread mention in inbox opens Discuss focused on that comment, marks read and handles deleted targets', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Review',
        BLOCK('Multiple threads'),
        { comment_status: 'open' }
    );

    // Seed several earlier threads so the target comment sits below the initial fold inside Discuss.
    for (let i = 1; i <= 6; i += 1) {
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/comments`, {
            content: `Earlier thread ${i} covering routine checklist items for the release review.`,
        });
    }

    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await adminDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('First thread');
    await adminDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(adminDiscuss).toContainText('First thread');
    await expect(adminDiscuss.getByRole('textbox', { name: 'Post comment' })).toHaveValue('');

    // Mention editor twice in the second thread to verify deduplication alongside direct thread navigation.
    await typeComposerMention(adminDiscuss, 'Post comment', 'Second thread for ', 'editor', 'editor');
    await adminDiscuss.getByRole('textbox', { name: 'Post comment' }).pressSequentially('and follow-up @editor');
    await adminDiscuss.getByLabel('Mention suggestions').getByRole('menuitem', { name: 'editor' }).click();
    await adminDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(adminDiscuss).toContainText('Second thread for @editor');

    const editor = await site.login('editor');
    await site.open(editor, 'home');
    const inboxNav = editor.locator('#wm-sidebar [data-wm-action="inbox"]');
    await expect(inboxNav).toHaveText('Inbox (1)');
    await inboxNav.click();

    const cards = editor.locator('#wm-content .components-card');
    await expect(cards).toHaveCount(1);
    await cards.first().getByRole('button', { name: 'Review', exact: true }).click();

    let editorDiscuss;
    await test.step('Opens the page, marks the inbox item read, and opens Discuss scrolled and focused on the second thread.', async () => {
        await expect(editor.locator('article h1')).toHaveText('Review');
        await expect(inboxNav).toHaveText('Inbox');
        editorDiscuss = editor.getByRole('dialog', { name: 'Discuss' });
        await expect(editorDiscuss).toBeVisible({ timeout: 3000 });
        const targetThread = editorDiscuss.locator('[data-wm-discussion-scope="comment"][data-wm-thread-id]', {
            hasText: 'Second thread for @editor',
        });
        await expect(targetThread).toBeVisible();
        await expect(targetThread).toBeInViewport();
        await expect(targetThread).toBeFocused();

    });
    await test.step('Closing Discuss does not reopen it, and reloading the page keeps Discuss closed (ephemeral route.discussion).', async () => {
        await editorDiscuss.getByRole('button', { name: 'Close' }).click();
        await expect(editorDiscuss).toHaveCount(0);
        await reloadWorkspace(editor);
        await expect(editor.locator('article h1')).toHaveText('Review');
        await expect(editor.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);

    });
    let comments;
    let mentioned;
    await test.step('Deleting the target comment omits target metadata and clicking the inbox card safely opens only the page.', async () => {
        comments = await site.api('GET', `/wp/v2/comments?post=${pageId}&per_page=50`);
        mentioned = comments.find((c) => /Second thread for @editor/.test(c.content?.rendered || ''));
        expect(mentioned?.id, 'Locate mentioned comment ID').toBeTruthy();
        await site.api('DELETE', `/wp/v2/comments/${mentioned.id}?force=true`);

        await inboxNav.click();
        await expect(editor.locator('#wm-content .components-card')).toHaveCount(1);
        await editor.locator('#wm-content .components-card').first().getByRole('button', { name: 'Review', exact: true }).click();
        await expect(editor.locator('article h1')).toHaveText('Review');
        await expect(editor.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ })).toBeVisible();
        await expect(editor.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
    });
});

test('#67 private note inbox alert opens Private notes focused on the target note and hides content after downgrade or revocation', async ({ site }) => {
    const pageId = await site.createPage(
        'Editorial Draft',
        BLOCK('Confidential launch draft.'),
        { status: 'private', comment_status: 'open' }
    );

    // Grant reader temporary edit access so they participate in private editorial notes.
    const grantRes = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/grants`, {
        user_id: 3,
        level: 'edit',
    });
    const readerGrant = grantRes.grants.find((g) => g.userId === 3);
    expect(readerGrant?.id, 'Reader edit grant created').toBeTruthy();

    // Admin adds an earlier note, then a second private note mentioning reader, and resolves it.
    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
        content: 'Earlier open note.',
    });
    const secondNote = await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
        content: 'Urgent private review for @reader',
        mentions: [{ type: 'person', id: 3, label: 'reader' }],
    });
    expect(secondNote.noteId, 'Second private note created').toBeTruthy();
    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes/${secondNote.noteId}/status`, {
        status: 'resolved',
    });

    let reader;
    let inboxNav;
    let readerDiscuss;
    let targetNote;
    await test.step('Reader sees a redacted private alert in Inbox; clicking opens Private notes (with resolved shown) focused on that note.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'inbox');
        inboxNav = reader.locator('#wm-sidebar [data-wm-action="inbox"]');
        await expect(inboxNav).toHaveText('Inbox (1)');
        const firstCard = reader.locator('#wm-content .components-card').first();
        await expect(firstCard).toContainText('Editorial Draft');
        await expect(firstCard).toContainText('private discussion');
        await expect(firstCard).not.toContainText('Urgent private review');

        await firstCard.getByRole('button', { name: 'Editorial Draft', exact: true }).click();
        await expect(reader.locator('article h1')).toHaveText('Editorial Draft');
        await expect(inboxNav).toHaveText('Inbox');
        readerDiscuss = reader.getByRole('dialog', { name: 'Discuss' });
        await expect(readerDiscuss).toBeVisible({ timeout: 3000 });
        await expect(readerDiscuss.getByRole('tab', { name: 'Private notes', selected: true })).toBeVisible();
        await expect(readerDiscuss.getByRole('checkbox', { name: 'Show resolved notes' })).toBeChecked();
        targetNote = readerDiscuss.locator(`[data-wm-discussion-scope="note"][data-wm-thread-id="${secondNote.noteId}"]`);
        await expect(targetNote).toContainText('Urgent private review for @reader');
        await expect(targetNote).toBeFocused();
        await readerDiscuss.getByRole('button', { name: 'Close' }).click();

    });
    await test.step('Admin adds another private note mentioning reader, reader opens Inbox, then Admin downgrades reader to comment.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
            content: 'Secret budget cut 44123 for @reader',
            mentions: [{ type: 'person', id: 3, label: 'reader' }],
        });
        await site.open(reader, 'inbox');
        await expect(inboxNav).toHaveText('Inbox (1)');

        // Downgrade reader from edit to comment BEFORE reader clicks the stale inbox card.
        await site.api('PATCH', `/wp-mem/v1/sharing/pages/${pageId}/grants/${readerGrant.id}`, {
            level: 'comment',
        });
        await reader.locator('#wm-content .components-card').first().getByRole('button', { name: 'Editorial Draft', exact: true }).click();
        await expect(reader.locator('article h1')).toHaveText('Editorial Draft');
        await expect(reader.locator('#wm-page-actions .wm-access-level')).toHaveText('Comment');
        await expect(reader.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
        await expect(reader.locator('body')).not.toContainText('Secret budget cut 44123');

    });
    await test.step('Reloading Inbox immediately drops all private-note items after losing edit permission.', async () => {
        await site.open(reader, 'inbox');
        await expect(inboxNav).toHaveText('Inbox');
        await expect(reader.locator('#wm-content')).toContainText('No updates yet.');

    });
    await test.step('Mention reader in a comment while they hold comment access, then revoke access completely.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/comments`, {
            content: 'Comment alert before full revocation for @reader',
            mentions: [{ type: 'person', id: 3, label: 'reader' }],
        });
        await site.open(reader, 'inbox');
        await expect(inboxNav).toHaveText('Inbox (1)');

        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${pageId}/grants/${readerGrant.id}`);
        await reader.locator('#wm-content .components-card').first().getByRole('button', { name: 'Editorial Draft', exact: true }).click();
        await expect(reader.locator('#wm-content')).not.toContainText('Confidential launch draft.');
        await expect(reader.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);

        await site.open(reader, 'inbox');
        await expect(inboxNav).toHaveText('Inbox');
        await expect(reader.locator('#wm-content')).toContainText('No updates yet.');
        await expect(reader.locator('#wm-content')).not.toContainText('Editorial Draft');
    });
});

// #68 — One inbox for updates

test('#68 inbox aggregates updates across pages with read state and direct navigation', async ({ page, site }) => {
    const alphaId = await site.createPage('Alpha Spec', BLOCK('Alpha body.'), { comment_status: 'open' });
    const betaId = await site.createPage('Beta Spec', BLOCK('Beta body.'), { comment_status: 'open' });

    // Mention editor on Alpha Spec, then on Beta Spec.
    await site.open(page, 'read/' + alphaId);
    let discuss = await openDiscussDialog(page);
    await typeComposerMention(discuss, 'Post comment', 'First update for ', 'editor', 'editor');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss.locator('p', { hasText: 'First update for @editor' })).toBeVisible();

    await site.open(page, 'read/' + betaId);
    discuss = await openDiscussDialog(page);
    await typeComposerMention(discuss, 'Post comment', 'Second update for ', 'editor', 'editor');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss.locator('p', { hasText: 'Second update for @editor' })).toBeVisible();

    // Editor sees unread badge and both items ordered newest-first.
    const editor = await site.login('editor');
    await site.open(editor, 'home');
    const inboxNav = editor.locator('#wm-sidebar [data-wm-action="inbox"]');
    await expect(inboxNav).toHaveText('Inbox (2)');
    await inboxNav.click();

    await expect(editor.locator('#wm-content h1')).toHaveText('Inbox');
    const cards = editor.locator('#wm-content .components-card');
    await expect(cards).toHaveCount(2);
    await expect(cards.nth(0)).toContainText('Beta Spec');
    await expect(cards.nth(1)).toContainText('Alpha Spec');

    // Mark newest item read and verify persistence across reload.
    await cards.nth(0).getByRole('button', { name: 'Mark read' }).click();
    await expect(cards.nth(0).getByRole('button', { name: 'Mark unread' })).toBeVisible();
    await expect(inboxNav).toHaveText('Inbox (1)');

    await reloadWorkspace(editor);
    await expect(inboxNav).toHaveText('Inbox (1)');
    await expect(editor.locator('#wm-content .components-card').nth(0).getByRole('button', { name: 'Mark unread' })).toBeVisible();

    // Toggle back to unread, then open Alpha Spec directly from the inbox card.
    await editor.locator('#wm-content .components-card').nth(0).getByRole('button', { name: 'Mark unread' }).click();
    await expect(inboxNav).toHaveText('Inbox (2)');

    await editor.locator('#wm-content .components-card').nth(1).getByRole('button', { name: 'Alpha Spec' }).click();
    await expect(editor.locator('article h1')).toHaveText('Alpha Spec');
    await expect(inboxNav).toHaveText('Inbox (1)');
    const alphaDiscuss = editor.getByRole('dialog', { name: 'Discuss' });
    await expect(alphaDiscuss).toContainText('First update for @editor');
    await alphaDiscuss.getByRole('button', { name: 'Close' }).click();

    // Return to Inbox and clear remaining unread items with Mark all read.
    await inboxNav.click();
    const markAll = editor.getByRole('button', { name: 'Mark all read' });
    await expect(markAll).toBeEnabled();
    await markAll.click();
    await expect(markAll).toBeDisabled();
    await expect(inboxNav).toHaveText('Inbox');

    await reloadWorkspace(editor);
    await expect(inboxNav).toHaveText('Inbox');
    await expect(editor.getByRole('button', { name: 'Mark all read' })).toBeDisabled();
});

test('#68 inbox removes notifications immediately when access to a private page is revoked', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Board Strategy',
        BLOCK('Confidential annual plan.'),
        { status: 'private', comment_status: 'open' }
    );

    // Grant reader comment access as precondition.
    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/grants`, {
        user_id: 3,
        level: 'comment',
    });

    // Admin mentions reader in a comment on the private page.
    await site.open(page, 'read/' + pageId);
    const discuss = await openDiscussDialog(page);
    await typeComposerMention(discuss, 'Post comment', 'Please check ', 'reader', 'reader');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss.locator('p', { hasText: 'Please check @reader' })).toBeVisible();
    await discuss.getByRole('button', { name: 'Close' }).click();

    // Reader sees the inbox item with a redacted private preview.
    const reader = await site.login('reader');
    await site.open(reader, 'inbox');
    await expect(reader.locator('#wm-sidebar [data-wm-action="inbox"]')).toHaveText('Inbox (1)');
    await expect(reader.locator('#wm-content')).toContainText('Board Strategy');
    await expect(reader.locator('#wm-content')).toContainText('private discussion');

    // Admin revokes reader's grant in Share modal.
    const shareDialog = await openShareDialog(page);
    const grantRow = shareDialog.locator('span', { hasText: 'reader · comment' }).locator('..');
    await grantRow.getByRole('button', { name: 'Revoke' }).click();
    await expect(shareDialog).not.toContainText('reader · comment');

    // Reader's inbox immediately drops the notification for the revoked page.
    await reloadWorkspace(reader);
    await expect(reader.locator('#wm-sidebar [data-wm-action="inbox"]')).toHaveText('Inbox');
    await expect(reader.locator('#wm-content')).toContainText('No updates yet.');
    await expect(reader.locator('#wm-content')).not.toContainText('Board Strategy');
});

test('#68 resumes accessible recently visited pages from the empty Inbox and drops revoked visits (#442)', async ({ site }) => {
    const id = await site.createPage('Support handoff', BLOCK('Next steps'), { status: 'draft' });
    const grants = `/wp-mem/v1/sharing/pages/${id}/grants`;
    const grant = await site.post(grants, { user_id: 3, level: 'view' });
    const reader = await site.login('reader');
    await site.open(reader, 'inbox');
    const content = reader.locator('#wm-content');
    const recent = content.getByRole('button', { name: 'Recently visited' });
    await expect(content).toContainText('No updates yet.');
    await expect(recent).toHaveCount(0);
    await site.open(reader, 'read/' + id);
    await expect(reader.locator('#wm-sidebar').getByRole('button', { name: 'Recent', exact: true })).toBeVisible();
    await reader.locator('#wm-sidebar [data-wm-action="home"]').click();
    await reader.locator('#wm-sidebar [data-wm-action="inbox"]').click();
    await expect(content).toContainText('ask a site administrator for access');
    await expect(content.getByRole('button', { name: 'Browse databases' })).toHaveCount(0);
    await expect(content.getByRole('button', { name: 'New database' })).toHaveCount(0);
    await expect(content.getByRole('button', { name: 'Search workspace' })).toBeVisible();
    await recent.press('Enter');
    const visit = reader.waitForResponse(response => decodeURIComponent(response.url()).includes('/wp-mem/v1/tree/visit'));
    await reader.getByRole('menuitem', { name: /Support handoff/ }).press('Enter');
    await expect(reader.locator('article h1')).toHaveText('Support handoff');
    await visit;
    await site.api('DELETE', grants + '/' + grant.grants[0].id);
    const refreshed = reader.waitForResponse(response => /\/wp-mem\/v1\/tree(?:[?&]|$)/.test(decodeURIComponent(response.url())));
    await reader.locator('#wm-sidebar [data-wm-action="inbox"]').click();
    expect((await (await refreshed).json()).recents).toEqual([]);
    await expect(content).toContainText('No updates yet.');
    await expect(recent).toHaveCount(0);
    await expect(reader.locator('#wm-sidebar')).not.toContainText('Support handoff');
});

test('#68 empty inbox distinguishes notification activity from outstanding follow-ups and opens them directly (#397)', async ({
    site,
}) => {
    let overdueId;
    let noteRes;
    await test.step('Seed a shared database with an overdue open task assigned to editor, a completed Done task,', async () => {
        // and a private task that non-editors cannot see.
        const dbRes = await site.post('/wp-mem/v1/databases', {
            title: 'Follow-up Tracker',
            visibility: 'workspace',
        });
        const dbId = dbRes.database.id;

        const overdueRes = await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
            title: 'Confirm attendee accessibility notes',
            visibility: 'workspace',
            fields: { status: 'In progress', due_date: '2026-01-10', owner: 2 },
        });
        overdueId = overdueRes.record.id;

        await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
            title: 'Archived finished task',
            visibility: 'workspace',
            fields: { status: 'Done', owner: 2 },
        });

        await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
            title: 'Private manager escalation',
            visibility: 'private',
            fields: { status: 'To do' },
        });

        // Seed an open editorial note on a page and an unrelated ordinary draft.
        const notePageId = await site.createPage('Session Handoff Notes', BLOCK('Open editorial checklist.'), {
            comment_status: 'open',
        });
        noteRes = await site.post(`/wp-mem/v1/sharing/pages/${notePageId}/notes`, {
            content: 'Verify slide deck links before opening registration.',
        });
        expect(noteRes.noteId).toBeTruthy();

        await site.createPage('Unrelated Scratch Draft', BLOCK('Temporary scratchpad.'), {
            status: 'draft',
            author: 2,
        });

    });
    let editor;
    let followUps;
    await test.step('Editor opens empty Inbox: distinguishes notification activity from outstanding work and shows real follow-ups.', async () => {
        editor = await site.login('editor');
        await site.open(editor, 'inbox');
        await expect(editor.locator('#wm-content')).toContainText('No updates yet.');
        await expect(editor.locator('#wm-content')).toContainText(
            'Inbox shows mentions and replies, separate from outstanding work'
        );

        followUps = editor.getByRole('region', { name: 'Outstanding follow-ups' });
        await expect(followUps).toBeVisible();
        await expect(followUps).toContainText('Confirm attendee accessibility notes');
        await expect(followUps).toContainText('Overdue');
        await expect(followUps).toContainText('Follow-up Tracker');
        await expect(followUps).toContainText('Assigned to you');
        await expect(followUps).toContainText('Session Handoff Notes');
        await expect(followUps).not.toContainText('Archived finished task');
        await expect(followUps).not.toContainText('Unrelated Scratch Draft');

    });
    let discuss;
    await test.step('Clicking the open editorial note follow-up opens the page directly in Discuss -> Private notes focused on that note.', async () => {
        await followUps.locator(`[data-wm-followup-kind="note"]`).getByRole('button', { name: 'Open note' }).click();
        await expect(editor.locator('article h1')).toHaveText('Session Handoff Notes');
        discuss = editor.getByRole('dialog', { name: 'Discuss' });
        await expect(discuss).toBeVisible();
        await expect(discuss.getByRole('tab', { name: 'Private notes', selected: true })).toBeVisible();
        const targetNote = discuss.locator(`[data-wm-discussion-scope="note"][data-wm-thread-id="${noteRes.noteId}"]`);
        await expect(targetNote).toContainText('Verify slide deck links');
        await expect(targetNote).toBeFocused();
        await discuss.getByRole('button', { name: 'Close' }).click();

        // Returning to Inbox lets editor open the overdue task record or its parent database directly.
        await site.open(editor, 'inbox');
        const overdueRow = editor.locator(`[data-wm-followup-id="task-${overdueId}"]`);
        await expect(overdueRow).toBeVisible();
        await overdueRow.getByRole('button', { name: 'Review' }).click();
        await expect(editor.locator('article h1')).toHaveText('Confirm attendee accessibility notes');

        await site.open(editor, 'inbox');
        await editor.locator(`[data-wm-followup-id="task-${overdueId}"]`).getByRole('button', { name: 'Open database' }).click();
        await expect(editor.locator('#wm-content')).toContainText('Follow-up Tracker');

    });
    let reader;
    await test.step('Reader (subscriber) opens empty Inbox: sees shared workspace task, NEVER private task or editor-only private note.', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'inbox');
        const readerFollowUps = reader.getByRole('region', { name: 'Outstanding follow-ups' });
        await expect(readerFollowUps).toBeVisible();
        await expect(readerFollowUps).toContainText('Confirm attendee accessibility notes');
        await expect(readerFollowUps).not.toContainText('Private manager escalation');
        await expect(readerFollowUps).not.toContainText('Session Handoff Notes');
    });
});

test('#68 inbox paginates 13 follow-ups via keyboard, opens overdue standalone tasks, and refreshes counts after revocation (#421)', async ({
    page,
    site,
}) => {
    // 1. Seed 13 readable pages with open Notes plus an overdue unassigned standalone task (no database),
    // an overdue assigned standalone task, and an unrelated draft.
    const notePages = [];
    for (let i = 1; i <= 13; i++) {
        const label = 'Handoff ' + String(i).padStart(2, '0');
        const id = await site.createPage(label, BLOCK('Review checklist for ' + label), {
            comment_status: 'open',
        });
        const note = await site.post(`/wp-mem/v1/sharing/pages/${id}/notes`, {
            content: 'Follow up on ' + label,
        });
        notePages.push({ id, label, noteId: note.noteId });
    }

    const overdueStandalone = await site.post('/wp-abilities/v1/abilities/wp-mem/quick-capture/run', {
        input: { kind: 'task', title: 'Collect overdue invoices', dueDate: '2025-01-01' },
    });
    expect(overdueStandalone.id).toBeTruthy();
    expect(overdueStandalone.databaseId).toBe(0);

    const assignedStandalone = await site.post('/wp-abilities/v1/abilities/wp-mem/quick-capture/run', {
        input: { kind: 'task', title: 'Confirm presenter contracts', dueDate: '2025-01-02', ownerId: 1 },
    });
    expect(assignedStandalone.id).toBeTruthy();

    await site.createPage('Ordinary Scratchpad Draft', BLOCK('Not a follow-up.'), { status: 'draft' });

    let region;
    let page1Ids;
    await test.step('Open Inbox as admin: 15 accessible follow-ups (2 standalone tasks + 13 open Notes).', async () => {
        await site.open(page, 'inbox');
        region = page.getByRole('region', { name: 'Outstanding follow-ups' });
        await expect(region).toBeVisible();
        await expect(region.getByRole('heading', { name: 'Outstanding follow-ups (15)' })).toBeVisible();
        await expect(region).not.toContainText('Ordinary Scratchpad Draft');

        page1Ids = await region
            .locator('[data-wm-followup-id]')
            .evaluateAll((nodes) => nodes.map((n) => n.getAttribute('data-wm-followup-id')));
        expect(page1Ids).toHaveLength(12);

    });
    let pager;
    let page2Ids;
    await test.step('Assigned overdue standalone task ranks first, unassigned overdue standalone task second; neither shows Open database.', async () => {
        expect(page1Ids[0]).toBe(`task-${assignedStandalone.id}`);
        expect(page1Ids[1]).toBe(`task-${overdueStandalone.id}`);
        const unassignedRow = region.locator(`[data-wm-followup-id="task-${overdueStandalone.id}"]`);
        await expect(unassignedRow).toContainText('Overdue · Due 2025-01-01 · To do');
        await expect(unassignedRow).not.toContainText('Assigned to you');
        await expect(unassignedRow.getByRole('button', { name: 'Open database' })).toHaveCount(0);

        const assignedRow = region.locator(`[data-wm-followup-id="task-${assignedStandalone.id}"]`);
        await expect(assignedRow).toContainText('Overdue · Due 2025-01-02 · To do · Assigned to you');

        // Open the overdue standalone task directly from Inbox.
        await unassignedRow.getByRole('button', { name: 'Review' }).click();
        await expect(page.locator('#wm-content article h1')).toHaveText('Collect overdue invoices');

        // Return to Inbox and traverse to Page 2 using the keyboard only.
        await site.open(page, 'inbox');
        await expect(region.getByRole('heading', { name: 'Outstanding follow-ups (15)' })).toBeVisible();
        pager = region.getByRole('navigation', { name: 'Follow-up pages' });
        await expect(pager).toContainText('Showing 1–12 of 15 · Page 1 of 2');
        await expect(pager.getByRole('button', { name: 'Previous page' })).toBeDisabled();
        const nextButton = pager.getByRole('button', { name: 'Next page' });
        await expect(nextButton).toBeEnabled();

        // Tab from the last item on Page 1 to Next page and activate it with Enter.
        const lastPage1Action = region.locator('[data-wm-followup-id]').last().getByRole('button', { name: 'Open note' });
        await lastPage1Action.focus();
        await page.keyboard.press('Tab');
        await expect(nextButton).toBeFocused();
        await page.keyboard.press('Enter');

        await expect(pager).toContainText('Showing 13–15 of 15 · Page 2 of 2');
        page2Ids = await region
            .locator('[data-wm-followup-id]')
            .evaluateAll((nodes) => nodes.map((n) => n.getAttribute('data-wm-followup-id')));
        expect(page2Ids).toHaveLength(3);
        const allIds = [...page1Ids, ...page2Ids];
        expect(new Set(allIds).size).toBe(15);

    });
    let discuss;
    let privateNotes;
    let reader;
    let readerRegion;
    await test.step('Focus landed cleanly inside Page 2\'s follow-up list; navigate with keyboard to the last Note (15th item) and open it.', async () => {
        const firstPage2Title = region.locator('[data-wm-followup-id]').first().getByRole('button').first();
        await expect(firstPage2Title).toBeFocused();
        const lastPage2Id = page2Ids[page2Ids.length - 1];
        const lastNote = notePages.find((item) => `note-${item.id}-${item.noteId}` === lastPage2Id);
        expect(lastNote).toBeTruthy();

        // Tab forward to the last item's Open note button and activate via Enter.
        const lastNoteButton = region.locator(`[data-wm-followup-id="${lastPage2Id}"]`).getByRole('button', {
            name: 'Open note',
        });
        for (let step = 0; step < 12; step++) {
            if (await lastNoteButton.evaluate((el) => el === document.activeElement)) break;
            await page.keyboard.press('Tab');
        }
        await expect(lastNoteButton).toBeFocused();
        await page.keyboard.press('Enter');

        await expect(page.locator('#wm-content article h1')).toHaveText(lastNote.label);
        discuss = page.getByRole('dialog', { name: 'Discuss' });
        await expect(discuss).toBeVisible();
        await expect(discuss.getByRole('tab', { name: 'Private notes', selected: true })).toBeVisible();
        await expect(
            discuss.locator(`[data-wm-discussion-scope="note"][data-wm-thread-id="${lastNote.noteId}"]`)
        ).toBeFocused();
        await discuss.getByRole('button', { name: 'Close' }).click();

        // 2. Revoke access between pages for a restricted account (reader) and verify refreshed counts and hidden private titles.
        privateNotes = [];
        for (let i = 1; i <= 13; i++) {
            const label = 'Confidential Brief ' + String(i).padStart(2, '0');
            const id = await site.createPage(label, BLOCK('Restricted plan ' + i), {
                status: 'private',
                comment_status: 'open',
            });
            await site.post(`/wp-mem/v1/sharing/pages/${id}/notes`, { content: 'Private review ' + i });
            const granted = await site.post(`/wp-mem/v1/sharing/pages/${id}/grants`, {
                user_id: 3,
                level: 'edit',
            });
            const grantId = granted.grants.find((g) => g.userId === 3)?.id;
            expect(grantId).toBeTruthy();
            privateNotes.push({ id, label, grantId });
        }

        reader = await site.login('reader');
        await site.open(reader, 'inbox');
        readerRegion = reader.getByRole('region', { name: 'Outstanding follow-ups' });
        await expect(readerRegion.getByRole('heading', { name: 'Outstanding follow-ups (13)' })).toBeVisible();
    });
    let readerNext;
    await test.step('Unshared draft standalone tasks and public-page editor-only notes remain strictly hidden from reader.', async () => {
        await expect(readerRegion).not.toContainText('Collect overdue invoices');
        await expect(readerRegion).not.toContainText('Confirm presenter contracts');
        await expect(readerRegion).not.toContainText('Handoff 01');

        const readerPager = readerRegion.getByRole('navigation', { name: 'Follow-up pages' });
        await expect(readerPager).toContainText('Showing 1–12 of 13 · Page 1 of 2');
        readerNext = readerPager.getByRole('button', { name: 'Next page' });
        await expect(readerNext).toBeEnabled();

    });
    await test.step('Admin revokes reader\'s access to 2 private pages (one on page 1 and the 13th on page 2) before reader advances.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateNotes[12].id}/grants/${privateNotes[12].grantId}`);
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateNotes[0].id}/grants/${privateNotes[0].grantId}`);

        await readerNext.focus();
        await reader.keyboard.press('Enter');

    });
    await test.step('Fresh access check shrinks total from 13 to 11, clamps back to Page 1 of 1, hides pager, and removes both revoked titles.', async () => {
        await expect(readerRegion.getByRole('heading', { name: 'Outstanding follow-ups (11)' })).toBeVisible();
        await expect(readerRegion.locator('[data-wm-followup-id]')).toHaveCount(11);
        await expect(readerRegion.getByRole('navigation', { name: 'Follow-up pages' })).toHaveCount(0);
        await expect(reader.locator('#wm-content')).not.toContainText(privateNotes[12].label);
        await expect(reader.locator('#wm-content')).not.toContainText(privateNotes[0].label);
        await expect(reader.locator('#wm-content')).not.toContainText('Collect overdue invoices');
    });
});

// #69 — Deliver important alerts by email

test('#69 mentions, replies and collaborator invitations deliver email alerts with workspace links', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Release Schedule',
        BLOCK('Target launch timeline.'),
        { comment_status: 'open' }
    );

    let discuss;
    await test.step('Mention email to editor.', async () => {
        await site.open(page, 'read/' + pageId);
        discuss = await openDiscussDialog(page);
        await typeComposerMention(discuss, 'Post comment', 'Timeline check for ', 'editor', 'editor');
        await discuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(discuss.locator('p', { hasText: 'Timeline check for @editor' })).toBeVisible();

        const mailsAfterMention = site.mail();
        const mentionMail = mailsAfterMention.find((m) => m.to === 'editor@example.test' && /mentioned you/.test(m.subject));
        expect(mentionMail, 'Mention email captured for editor').toBeTruthy();
        expect(mentionMail.subject).toContain('Release Schedule');
        expect(mentionMail.message).toContain('Timeline check for @editor');
        expect(mentionMail.message).toContain(`#/read/${pageId}`);

    });
    let reader;
    let readerDiscuss;
    await test.step('Reply email to thread participant (reader).', async () => {
        reader = await site.login('reader');
        await site.open(reader, 'read/' + pageId);
        readerDiscuss = await openDiscussDialog(reader);
        await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Is the freeze date confirmed?');
        await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(readerDiscuss.locator('p', { hasText: 'Is the freeze date confirmed?' })).toBeVisible();

        await reloadWorkspace(page);
        const adminDiscuss = await openDiscussDialog(page);
        const readerCommentReplyBtn = adminDiscuss.getByRole('button', { name: 'Reply', exact: true }).last();
        await readerCommentReplyBtn.click();
        await adminDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Freeze is confirmed for Friday.');
        await adminDiscuss.getByRole('button', { name: 'Send reply' }).click();
        await expect(adminDiscuss.locator('blockquote')).toContainText('Freeze is confirmed for Friday.');
        await adminDiscuss.getByRole('button', { name: 'Close' }).click();

        const mailsAfterReply = site.mail();
        const replyMail = mailsAfterReply.find((m) => m.to === 'reader@example.test' && /New reply/.test(m.subject));
        expect(replyMail, 'Reply email captured for reader').toBeTruthy();
        expect(replyMail.subject).toContain('Release Schedule');
        expect(replyMail.message).toContain('Freeze is confirmed for Friday.');
        expect(replyMail.message).toContain(`#/read/${pageId}`);

    });
    await test.step('Invitation email to an outside collaborator.', async () => {
        const shareDialog = await openShareDialog(page);
        await shareDialog.getByLabel('Access', { exact: true }).selectOption('view');
        await shareDialog.getByLabel('Email address').fill('external-reviewer@example.test');
        await shareDialog.getByRole('button', { name: 'Invite', exact: true }).click();
        await expect(shareDialog).toContainText('external-reviewer@example.test · pending');

        const mailsAfterInvite = site.mail();
        const inviteMail = mailsAfterInvite.find((m) => m.to === 'external-reviewer@example.test');
        expect(inviteMail, 'Invitation email captured for outside reviewer').toBeTruthy();
        expect(inviteMail.subject).toMatch(/invited you/i);
        expect(inviteMail.message).toContain('wp_mem_invite=');
        expect(inviteMail.message).toContain(`wp_mem_page=${pageId}`);
    });
});

test('#69 restricted private notes redact sensitive text in email and never email unauthorized users', async ({ page, site }) => {
    const pageId = await site.createPage(
        'Compensation Review',
        BLOCK('Sensitive HR review notes.'),
        { comment_status: 'open' }
    );

    await site.open(page, 'read/' + pageId);
    const discuss = await openDiscussDialog(page);
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    await typeComposerMention(discuss, 'Add note', 'Confidential bonus 987654 for ', 'editor', 'editor');
    const noteBox = discuss.getByRole('textbox', { name: 'Add note' });
    await noteBox.pressSequentially('and cc @reader');
    await expect(discuss.getByLabel('Mention suggestions')).toHaveCount(0);
    await discuss.getByRole('button', { name: 'Add note' }).click();
    await expect(discuss.locator('p', { hasText: 'Confidential bonus 987654' })).toBeVisible();
    let mails;
    await test.step('Even if a crafted direct request mentions an unauthorized reader, no email is sent.', async () => {
        await site.post(`/wp-mem/v1/sharing/pages/${pageId}/notes`, {
            content: 'Confidential bonus 987654 direct cc @reader',
            mentions: [{ type: 'person', id: 3 }],
        });

        mails = site.mail();

        // Editor receives a privacy-redacted alert without the private note body.
        const editorMail = mails.find((m) => m.to === 'editor@example.test');
        expect(editorMail, 'Editor receives alert email for private note mention').toBeTruthy();
        expect(editorMail.subject).toContain('Compensation Review');
        expect(editorMail.message).toContain('Open the workspace to view this update.');
        expect(editorMail.message).not.toContain('Confidential bonus 987654');

    });
    await test.step('Reader lacks edit permission for private notes -> receives NO email at all.', async () => {
        const readerMail = mails.find((m) => m.to === 'reader@example.test');
        expect(readerMail).toBeUndefined();
    });
});

test('#69 a native Note mentioning the page author sends one redacted email that opens the authorized thread', async ({ site }) => {
    const id = await site.createPage('Editorial review', BLOCK('Review the budget.'), { status: 'private', author: 2 });
    const before = site.mail().length;
    const note = await site.post('/wp/v2/comments', {
        post: id,
        type: 'note',
        status: 'hold',
        content: 'Private native note <span class="wp-note-mention user-2">@editor</span>',
    });
    const delivered = site.mail().slice(before);
    expect(delivered.map((mail) => mail.to)).toEqual(['editor@example.test']);
    expect(delivered[0].message).not.toContain('Private native note');
    const url = delivered[0].message.match(/https?:\/\/\S+/)[0];
    expect(new URL(url).searchParams.get('wp_mem_thread')).toBe('note_core_' + note.id);
    const editor = await site.login('editor');
    await editor.goto(url);
    const target = editor.locator('[data-wm-discussion-scope="note"][aria-current="true"]');
    await expect(target).toContainText('Private native note');
    await expect(target).toBeFocused();
    const reader = await site.login('reader');
    await reader.goto(url);
    await expect(reader.locator('#wm-content')).toContainText(/not available|permission|failed/i);
    await expect(reader.locator('body')).not.toContainText('Private native note');
    await expect(reader.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
});

test('#69 private editorial threads respect core Discussion switches, workspace email toggles, redaction and authorized thread links', async ({
    page,
    site,
}) => {
    const extractUrl = (text) => {
        const match = String(text || '').match(/https?:\/\/\S+/);
        return match ? match[0] : '';
    };

    // Private page authored by admin (1), shared with reader (3, comment) and editable by editor (2).
    const privateId = await site.createPage('Private Launch Strategy 69', BLOCK('Confidential executive roadmap.'), {
        status: 'private',
        comment_status: 'open',
    });
    const grantRes = await site.post(`/wp-mem/v1/sharing/pages/${privateId}/grants`, {
        user_id: 3,
        level: 'comment',
    });
    const readerGrantId = grantRes.grants.find((g) => g.userId === 3)?.id;
    expect(readerGrantId).toBeTruthy();

    let editor;
    let adminNoteMails;
    await test.step('Editor (different from page author admin) starts a private editorial note without mentioning admin.', async () => {
        const mailBeforeNote = site.mail().length;
        editor = await site.login('editor');
        await site.open(editor, 'read/' + privateId);
        const editorDiscuss = await openDiscussDialog(editor);
        await editorDiscuss.getByRole('tab', { name: 'Private notes' }).click();
        await editorDiscuss.getByRole('textbox', { name: 'Add note' }).fill('PrivateStarterToken69 checking dates.');
        await editorDiscuss.getByRole('button', { name: 'Add note' }).click();
        await expect(editorDiscuss.locator('p', { hasText: 'PrivateStarterToken69' })).toBeVisible();
        await editorDiscuss.getByRole('button', { name: 'Close' }).click();

        const mailsAfterNote = site.mail().slice(mailBeforeNote);
        adminNoteMails = mailsAfterNote.filter((m) => m.to === 'admin@example.test');
        expect(adminNoteMails).toHaveLength(1);
        expect(adminNoteMails[0].subject).toMatch(/New note/);
        expect(adminNoteMails[0].message).toContain('Open the workspace to view this update.');
        expect(adminNoteMails[0].message).not.toContain('PrivateStarterToken69');
        expect(adminNoteMails[0].message).toContain('wp_mem_scope=note');
        expect(mailsAfterNote.filter((m) => m.to === 'reader@example.test')).toHaveLength(0);

    });
    let editorReplyMails;
    await test.step('Admin (page author) follows the email link and replies WITHOUT another mention ->', async () => {
        // thread starter (editor) receives exactly 1 redacted reply email linking directly to that note reply.
        const adminNoteUrl = extractUrl(adminNoteMails[0].message);
        expect(adminNoteUrl).toContain(`#/read/${privateId}`);
        await page.goto(adminNoteUrl);
        await expect(page.locator('article h1')).toHaveText('Private Launch Strategy 69');
        const adminNoteDialog = page.getByRole('dialog', { name: 'Discuss' });
        await expect(adminNoteDialog).toBeVisible();
        await expect(adminNoteDialog.getByRole('tab', { name: 'Private notes', selected: true })).toBeVisible();
        await expect(adminNoteDialog).toContainText('PrivateStarterToken69');

        const mailBeforeNoteReply = site.mail().length;
        await adminNoteDialog.getByRole('button', { name: 'Reply', exact: true }).click();
        await adminNoteDialog.getByRole('textbox', { name: 'Send reply' }).fill('PrivateReplyToken69 approved.');
        await adminNoteDialog.getByRole('button', { name: 'Send reply' }).click();
        await expect(adminNoteDialog.locator('blockquote')).toContainText('PrivateReplyToken69 approved.');
        await adminNoteDialog.getByRole('button', { name: 'Close' }).click();

        const mailsAfterNoteReply = site.mail().slice(mailBeforeNoteReply);
        editorReplyMails = mailsAfterNoteReply.filter((m) => m.to === 'editor@example.test');
        expect(editorReplyMails).toHaveLength(1);
        expect(editorReplyMails[0].subject).toMatch(/New reply/);
        expect(editorReplyMails[0].message).toContain('Open the workspace to view this update.');
        expect(editorReplyMails[0].message).not.toContain('PrivateReplyToken69');
        expect(editorReplyMails[0].message).toContain('wp_mem_scope=note');
        expect(mailsAfterNoteReply.filter((m) => m.to === 'reader@example.test')).toHaveLength(0);

    });
    await test.step('Away (logged-out) editor follows the exact intercepted note-reply email URL, signs in,', async () => {
        // lands directly on Discuss -> Private notes focused on the reply, and reloading keeps Discuss closed.
        const editorReplyUrl = extractUrl(editorReplyMails[0].message);
        const awayEditor = await site.visitor();
        await awayEditor.goto(editorReplyUrl);
        await expect(awayEditor).toHaveURL(/wp-login\.php/);
        await fillFreshLogin(awayEditor, 'editor');
        await Promise.all([
            awayEditor.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            awayEditor.click('#wp-submit'),
        ]);
        await expect(awayEditor.locator('article h1')).toHaveText('Private Launch Strategy 69');
        const awayDiscuss = awayEditor.getByRole('dialog', { name: 'Discuss' });
        await expect(awayDiscuss).toBeVisible();
        await expect(awayDiscuss.getByRole('tab', { name: 'Private notes', selected: true })).toBeVisible();
        const focusedReply = awayDiscuss.locator('[data-wm-discussion-scope="note"][aria-current="true"]');
        await expect(focusedReply).toContainText('PrivateReplyToken69 approved.');
        await expect(focusedReply).toBeFocused();
        expect(awayEditor.url()).not.toContain('wp_mem_thread=');

        await awayDiscuss.getByRole('button', { name: 'Close' }).click();
        await reloadWorkspace(awayEditor);
        await expect(awayEditor.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);

    });
    let reader;
    let readerReplyUrl;
    await test.step('Commenter (reader) starts a comment thread and admin replies -> reader follows the intercepted', async () => {
        // reply email link directly to Discuss -> Comments focused on the reply.
        reader = await site.login('reader');
        await site.open(reader, 'read/' + privateId);
        const readerDiscuss = await openDiscussDialog(reader);
        await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('PrivateCommentQuestion69');
        await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
        await expect(readerDiscuss).toContainText('PrivateCommentQuestion69');
        await readerDiscuss.getByRole('button', { name: 'Close' }).click();

        const mailBeforeCommentReply = site.mail().length;
        await site.open(page, 'read/' + privateId);
        const adminCommentDialog = await openDiscussDialog(page);
        const commentBlock = adminCommentDialog.locator('p', { hasText: 'PrivateCommentQuestion69' }).locator('..');
        await commentBlock.getByRole('button', { name: 'Reply', exact: true }).click();
        await adminCommentDialog.getByRole('textbox', { name: 'Send reply' }).fill('PrivateCommentAnswer69');
        await adminCommentDialog.getByRole('button', { name: 'Send reply' }).click();
        await expect(adminCommentDialog.locator('blockquote')).toContainText('PrivateCommentAnswer69');
        await adminCommentDialog.getByRole('button', { name: 'Close' }).click();

        const readerReplyMails = site
            .mail()
            .slice(mailBeforeCommentReply)
            .filter((m) => m.to === 'reader@example.test');
        expect(readerReplyMails).toHaveLength(1);
        expect(readerReplyMails[0].message).toContain('Open the workspace to view this update.');
        expect(readerReplyMails[0].message).not.toContain('PrivateCommentAnswer69');
        readerReplyUrl = extractUrl(readerReplyMails[0].message);
        expect(readerReplyUrl).toContain('wp_mem_scope=comment');

        await reader.goto(readerReplyUrl);
        await expect(reader.locator('article h1')).toHaveText('Private Launch Strategy 69');
        const readerFocusedDiscuss = reader.getByRole('dialog', { name: 'Discuss' });
        await expect(readerFocusedDiscuss).toBeVisible();
        await expect(readerFocusedDiscuss.locator('[data-wm-discussion-scope="comment"][aria-current="true"]')).toContainText(
            'PrivateCommentAnswer69'
        );
        await readerFocusedDiscuss.getByRole('button', { name: 'Close' }).click();

    });
    await test.step('Revoke reader\'s access: following the old email link fails closed and future mentions send 0 emails.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${privateId}/grants/${readerGrantId}`);
        await reader.goto(readerReplyUrl);
        await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
        await expect(reader.getByRole('dialog', { name: 'Discuss' })).toHaveCount(0);
        await expect(reader.locator('#wm-content')).not.toContainText('Confidential executive roadmap.');

    });
    await test.step('Disabling WordPress core Discussion switches in Workspace administration suppresses workspace comment & note emails.', async () => {
        await site.open(page, 'admin');
        await expect(page.getByRole('link', { name: 'Settings → Discussion' })).toBeVisible();
        await page.getByLabel('Email when anyone posts a comment').uncheck();
        await page.getByLabel('Email when anyone posts a note').uncheck();
        await page.getByRole('button', { name: 'Save defaults' }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Saved workspace defaults.');

        const mailWhileSwitchesOff = site.mail().length;
        await site.post(`/wp-mem/v1/sharing/pages/${privateId}/comments`, {
            content: 'Suppressed comment @editor while comments_notify is off.',
            mentions: [{ type: 'person', id: 2, label: 'editor' }],
        });
        await site.post(`/wp-mem/v1/sharing/pages/${privateId}/notes`, {
            content: 'Suppressed note @editor while wp_notes_notify is off.',
            mentions: [{ type: 'person', id: 2, label: 'editor' }],
        });
        expect(site.mail().slice(mailWhileSwitchesOff)).toHaveLength(0);

    });
    await test.step('Re-enabling comments_notify and disabling the independent workspace email switch also suppresses emails.', async () => {
        await page.getByLabel('Email when anyone posts a comment').check();
        await page.getByLabel('Send workspace discussion and invitation emails').uncheck();
        await page.getByRole('button', { name: 'Save defaults' }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Saved workspace defaults.');

        const mailWhileWorkspaceOff = site.mail().length;
        await site.post(`/wp-mem/v1/sharing/pages/${privateId}/comments`, {
            content: 'Suppressed comment @editor while workspace email switch is off.',
            mentions: [{ type: 'person', id: 2, label: 'editor' }],
        });
        expect(site.mail().slice(mailWhileWorkspaceOff)).toHaveLength(0);
    });
});

test('#485 empty Inbox separates database creation from browsing readable databases (#68)', async ({ page, site }) => {
    await site.open(page, 'inbox');
    const content = page.locator('#wm-content');
    await expect(content.getByRole('button', { name: 'New database' })).toBeVisible();
    await expect(content.getByRole('button', { name: 'Browse databases' })).toHaveCount(0);
    await site.post('/wp-mem/v1/databases', { title: 'Assignments', visibility: 'workspace' });
    await page.reload();
    await content.getByRole('button', { name: 'Browse databases' }).click();
    await expect(content).toContainText('Assignments');
    await site.open(page, 'home');
    await expect(content).not.toContainText('Looking for shared work?');
    await content.getByRole('button', { name: 'View all', exact: true }).click();
    await expect(content).toContainText('Assignments');
});

test('#485 empty Inbox keeps search available if database discovery fails (#68)', async ({ page, site }) => {
    await page.route(url => (url.searchParams.get('rest_route') || url.pathname).endsWith('/wp-mem/v1/databases'),
        route => route.fulfill({ status: 503, json: { message: 'Unavailable' } }));
    await site.open(page, 'inbox');
    const content = page.locator('#wm-content');
    await expect(content.getByRole('button', { name: 'Search workspace' })).toBeVisible();
    await expect(content.getByRole('button', { name: /Browse databases|New database/ })).toHaveCount(0);
    await expect(content).not.toContainText('ask a site administrator for access');
});
