import { test, expect } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

function escapeRegExp(value) {
    return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

async function openDiscussDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    const dialog = page.getByRole('dialog', { name: 'Discuss' });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function openShareDialog(page) {
    await page.locator('#wm-page-actions').getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share page' });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function openNotificationSettings(page) {
    await page.locator('#wm-content').getByRole('button', { name: 'Notification settings' }).click();
    const dialog = page.getByRole('dialog', { name: 'Notification settings' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Mentions in inbox')).toBeVisible();
    return dialog;
}

async function setToggle(dialog, label, desired) {
    const control = dialog.getByLabel(label);
    if ((await control.isChecked()) !== desired) {
        await control.click();
    }
    if (desired) await expect(control).toBeChecked();
    else await expect(control).not.toBeChecked();
}

async function saveNotificationPreferences(page, settings) {
    const dialog = await openNotificationSettings(page);
    await setToggle(dialog, 'Mentions in inbox', settings.mentions.inbox);
    await setToggle(dialog, 'Mentions by email', settings.mentions.email);
    await setToggle(dialog, 'Replies in inbox', settings.replies.inbox);
    await setToggle(dialog, 'Replies by email', settings.replies.email);
    await dialog.getByRole('button', { name: 'Save preferences' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.wm-notifications')).toContainText('Notification preferences saved.');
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
    await expect(
        dialog.getByRole('button', { name: new RegExp(`Remove mention · ${escapeRegExp(suggestionName)}`) })
    ).toBeVisible();
}

test('#351 recipient sets opposite mention and reply channels, reloads, and verifies inbox and intercepted email', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage('Channel Matrix Spec', BLOCK('Shared discussion page.'), {
        comment_status: 'open',
    });

    // Reader starts a thread so reader is a participant for subsequent replies.
    const reader = await site.login('reader');
    await site.open(reader, 'read/' + pageId);
    const readerDiscuss = await openDiscussDialog(reader);
    await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Starting a thread for channel testing.');
    await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(readerDiscuss.locator('p', { hasText: 'Starting a thread for channel testing.' })).toBeVisible();

    // Reader chooses opposite channels: mentions -> inbox only; replies -> email only.
    await site.open(reader, 'inbox');
    await saveNotificationPreferences(reader, {
        mentions: { inbox: true, email: false },
        replies: { inbox: false, email: true },
    });

    // Reload browser and confirm persisted toggles.
    await reader.reload();
    await expect(reader.locator('#wm-sidebar')).toBeVisible();
    const reloadedDialog = await openNotificationSettings(reader);
    await expect(reloadedDialog.getByLabel('Mentions in inbox')).toBeChecked();
    await expect(reloadedDialog.getByLabel('Mentions by email')).not.toBeChecked();
    await expect(reloadedDialog.getByLabel('Replies in inbox')).not.toBeChecked();
    await expect(reloadedDialog.getByLabel('Replies by email')).toBeChecked();
    await reloadedDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(reloadedDialog).toBeHidden();

    const mailBefore = site.mail().length;

    // Collaborator (admin) triggers a mention-only comment and a reply-only thread reply.
    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await typeComposerMention(adminDiscuss, 'Post comment', 'Mention check for ', 'reader', 'reader');
    await adminDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(adminDiscuss.locator('p', { hasText: 'Mention check for @reader' })).toBeVisible();

    // Reply to reader's original root comment without mentioning reader.
    const threadBlock = adminDiscuss.locator('p', { hasText: 'Starting a thread for channel testing.' }).locator('..');
    await threadBlock.getByRole('button', { name: 'Reply', exact: true }).click();
    await adminDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Reply check without mention.');
    await adminDiscuss.getByRole('button', { name: 'Send reply' }).click();
    await expect(adminDiscuss.locator('blockquote')).toContainText('Reply check without mention.');

    // Reader's workspace inbox receives ONLY the mention alert, never the reply alert.
    await site.open(reader, 'inbox');
    const cards = reader.locator('#wm-content .components-card');
    await expect(cards).toHaveCount(1);
    await expect(cards.first()).toContainText('admin mentioned you: Mention check for @reader');
    await expect(reader.locator('#wm-content')).not.toContainText('Reply check without mention.');

    // Intercepted mail receives ONLY the reply email to reader, never the mention email.
    const readerMails = site
        .mail()
        .slice(mailBefore)
        .filter((m) => m.to === 'reader@example.test');
    expect(readerMails).toHaveLength(1);
    expect(readerMails[0].subject).toMatch(/New reply/);
    expect(readerMails[0].message).toContain('Reply check without mention.');
});

test('#351 changing preferences applies to subsequent events without affecting another recipient or invitation emails', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage('Channel Flip Spec', BLOCK('Updated preferences verification.'), {
        comment_status: 'open',
    });
    const invitePageId = await site.createPage('Invite Preservation Spec', BLOCK('Invite check page.'));

    const reader = await site.login('reader');
    await site.open(reader, 'read/' + pageId);
    const readerDiscuss = await openDiscussDialog(reader);
    await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Initial reader thread for flip test.');
    await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(readerDiscuss.locator('p', { hasText: 'Initial reader thread for flip test.' })).toBeVisible();

    // Flip reader to: mentions -> email only; replies -> inbox only.
    await site.open(reader, 'inbox');
    await saveNotificationPreferences(reader, {
        mentions: { inbox: false, email: true },
        replies: { inbox: true, email: false },
    });

    const mailBefore = site.mail().length;

    // Admin mentions BOTH reader and editor (second recipient with default prefs), and replies to reader's thread.
    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await typeComposerMention(adminDiscuss, 'Post comment', 'Flipped mention for ', 'reader', 'reader');
    await typeComposerMention(adminDiscuss, 'Post comment', 'and ', 'editor', 'editor');
    await adminDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(adminDiscuss.locator('p', { hasText: 'Flipped mention for @reader' })).toBeVisible();

    const threadBlock = adminDiscuss.locator('p', { hasText: 'Initial reader thread for flip test.' }).locator('..');
    await threadBlock.getByRole('button', { name: 'Reply', exact: true }).click();
    await adminDiscuss.getByRole('textbox', { name: 'Send reply' }).fill('Flipped reply alert text.');
    await adminDiscuss.getByRole('button', { name: 'Send reply' }).click();
    await expect(adminDiscuss.locator('blockquote')).toContainText('Flipped reply alert text.');

    // Reader inbox gets only the reply; reader intercepted mail gets only the mention.
    await site.open(reader, 'inbox');
    const readerCards = reader.locator('#wm-content .components-card');
    await expect(readerCards).toHaveCount(1);
    await expect(readerCards.first()).toContainText('admin replied: Flipped reply alert text.');
    await expect(reader.locator('#wm-content')).not.toContainText('Flipped mention for @reader');

    const mailsAfterFlip = site.mail().slice(mailBefore);
    const readerFlipMails = mailsAfterFlip.filter((m) => m.to === 'reader@example.test');
    expect(readerFlipMails).toHaveLength(1);
    expect(readerFlipMails[0].subject).toMatch(/mentioned you/);

    // Second recipient (editor) is completely unaffected: gets BOTH inbox alert and mention email.
    const editorFlipMails = mailsAfterFlip.filter((m) => m.to === 'editor@example.test');
    expect(editorFlipMails).toHaveLength(1);
    expect(editorFlipMails[0].subject).toMatch(/mentioned you/);

    const editor = await site.login('editor');
    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content .components-card')).toHaveCount(1);
    await expect(editor.locator('#wm-content')).toContainText('Flipped mention for @reader');

    // Reader turns OFF both discussion email channels; invitation email must still arrive.
    await site.open(reader, 'inbox');
    await saveNotificationPreferences(reader, {
        mentions: { inbox: false, email: false },
        replies: { inbox: false, email: false },
    });

    const mailBeforeInvite = site.mail().length;
    await site.open(page, 'read/' + invitePageId);
    const shareDialog = await openShareDialog(page);
    await shareDialog.getByLabel('Email address').fill('reader@example.test');
    await shareDialog.getByRole('button', { name: 'Invite' }).click();
    await expect(shareDialog.getByLabel('Copy this link before closing')).toBeVisible();

    const inviteMails = site
        .mail()
        .slice(mailBeforeInvite)
        .filter((m) => m.to === 'reader@example.test');
    expect(inviteMails).toHaveLength(1);
    expect(inviteMails[0].subject).toMatch(/invited you/);
});

test('#351 revoked recipient receives no private inbox or email alert and preferences stay self-only', async ({
    page,
    site,
}) => {
    const privateId = await site.createPage('Private Board Memo 351', BLOCK('Confidential memo body.'), {
        status: 'private',
        comment_status: 'open',
    });

    // Grant reader comment access to the private page.
    const grantResponse = await site.post('/wp-mem/v1/sharing/pages/' + privateId + '/grants', {
        user_id: 3,
        level: 'comment',
    });
    const grantId = grantResponse.grants.find((g) => g.userId === 3)?.id;
    expect(grantId).toBeTruthy();

    const reader = await site.login('reader');
    await site.open(reader, 'inbox');
    await saveNotificationPreferences(reader, {
        mentions: { inbox: true, email: true },
        replies: { inbox: true, email: true },
    });

    // Reader starts a thread on the private page while granted, and admin also mentions reader.
    await site.open(reader, 'read/' + privateId);
    const readerDiscuss = await openDiscussDialog(reader);
    await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Reader thread before revoke.');
    await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(readerDiscuss.locator('p', { hasText: 'Reader thread before revoke.' })).toBeVisible();

    // Mention reader while granted -> redacted inbox + redacted email.
    const mailBeforeGranted = site.mail().length;
    await site.open(page, 'read/' + privateId);
    const discuss = await openDiscussDialog(page);
    await typeComposerMention(discuss, 'Post comment', 'SecretBeforeRevoke351 ', 'reader', 'reader');
    await discuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(discuss.locator('p', { hasText: 'SecretBeforeRevoke351 @reader' })).toBeVisible();

    await site.open(reader, 'inbox');
    await expect(reader.locator('#wm-content .components-card')).toHaveCount(1);
    await expect(reader.locator('#wm-content')).toContainText('private discussion');
    await expect(reader.locator('#wm-content')).not.toContainText('SecretBeforeRevoke351');

    const grantedMails = site
        .mail()
        .slice(mailBeforeGranted)
        .filter((m) => m.to === 'reader@example.test');
    expect(grantedMails).toHaveLength(1);
    expect(grantedMails[0].message).toContain('Open the workspace to view this update.');
    expect(grantedMails[0].message).not.toContain('SecretBeforeRevoke351');

    // Revoke reader's access, then reply to reader's private thread and attempt a direct mention -> no alert or email.
    await site.api('DELETE', '/wp-mem/v1/sharing/pages/' + privateId + '/grants/' + grantId);

    const mailBeforeRevoked = site.mail().length;
    const threadBlock = discuss.locator('p', { hasText: 'Reader thread before revoke.' }).locator('..');
    await threadBlock.getByRole('button', { name: 'Reply', exact: true }).click();
    await discuss.getByRole('textbox', { name: 'Send reply' }).fill('SecretAfterRevokeReply351');
    await discuss.getByRole('button', { name: 'Send reply' }).click();
    await expect(discuss.locator('blockquote')).toContainText('SecretAfterRevokeReply351');

    await site.post('/wp-mem/v1/sharing/pages/' + privateId + '/comments', {
        content: 'SecretAfterRevokeMention351',
        mentions: [{ type: 'person', id: 3, label: 'reader' }],
    });

    await site.open(reader, 'inbox');
    await expect(reader.locator('#wm-content')).toContainText('No updates yet.');
    await expect(reader.locator('#wm-content')).not.toContainText('Private Board Memo 351');
    await expect(reader.locator('#wm-content')).not.toContainText('SecretAfterRevokeReply351');
    await expect(reader.locator('#wm-content')).not.toContainText('SecretAfterRevokeMention351');

    const revokedMails = site
        .mail()
        .slice(mailBeforeRevoked)
        .filter((m) => m.to === 'reader@example.test');
    expect(revokedMails).toHaveLength(0);

    // Self-only guard: reader cannot inspect another user's preferences via REST.
    const selfOnlyStatus = await reader.evaluate(async () => {
        const res = await fetch('/?rest_route=/wp-mem/v1/notifications/preferences&userId=1', {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': window.wpMemConfig?.nonce || '' },
        });
        return res.status;
    });
    expect(selfOnlyStatus).toBe(400);
});
