import { execFileSync } from 'node:child_process';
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

test('#351 top-level mention of page author honors mention email opt-out separately from threaded replies and rejects account selectors', async ({
    page,
    site,
}) => {
    // Editor owns the page so we can distinguish top-level mentions from real thread replies.
    const pageId = await site.createPage('Author Channel Classification 351', BLOCK('Authored by editor.'), {
        comment_status: 'open',
        author: 2,
    });

    const editor = await site.login('editor');
    await site.open(editor, 'inbox');
    await saveNotificationPreferences(editor, {
        mentions: { inbox: true, email: false },
        replies: { inbox: false, email: true },
    });

    // 1. Collaborator posts a new TOP-LEVEL comment mentioning the page author (no parent comment).
    const mailBeforeTop = site.mail().length;
    await site.open(page, 'read/' + pageId);
    const adminDiscuss = await openDiscussDialog(page);
    await typeComposerMention(adminDiscuss, 'Post comment', 'Top-level mention for ', 'editor', 'editor');
    await adminDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(adminDiscuss.locator('p', { hasText: 'Top-level mention for @editor' })).toBeVisible();

    // Editor gets 1 mention alert in inbox, and ZERO emails (never misclassified as "New reply").
    await site.open(editor, 'inbox');
    const topCards = editor.locator('#wm-content .components-card');
    await expect(topCards).toHaveCount(1);
    await expect(topCards.first()).toContainText('admin mentioned you: Top-level mention for @editor');
    const topMails = site
        .mail()
        .slice(mailBeforeTop)
        .filter((m) => m.to === 'editor@example.test');
    expect(topMails).toHaveLength(0);

    // 2. Editor starts a genuine thread, then collaborator replies mentioning editor ->
    // inbox gets mention (mentions.inbox=true), email gets reply (replies.email=true).
    await site.open(editor, 'read/' + pageId);
    const editorDiscuss = await openDiscussDialog(editor);
    await editorDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Editor real thread root.');
    await editorDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(editorDiscuss.locator('p', { hasText: 'Editor real thread root.' })).toBeVisible();

    const mailBeforeReply = site.mail().length;
    await site.open(page, 'read/' + pageId);
    const adminDiscussReply = await openDiscussDialog(page);
    const rootBlock = adminDiscussReply.locator('p', { hasText: 'Editor real thread root.' }).locator('..');
    await rootBlock.getByRole('button', { name: 'Reply', exact: true }).click();
    await typeComposerMention(adminDiscussReply, 'Send reply', 'Threaded reply for ', 'editor', 'editor');
    await adminDiscussReply.getByRole('button', { name: 'Send reply' }).click();
    await expect(adminDiscussReply.locator('blockquote')).toContainText('Threaded reply for @editor');

    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content .components-card')).toHaveCount(2);
    await expect(editor.locator('#wm-content .components-card').first()).toContainText(
        'admin mentioned you: Threaded reply for @editor'
    );
    const replyMails = site
        .mail()
        .slice(mailBeforeReply)
        .filter((m) => m.to === 'editor@example.test');
    expect(replyMails).toHaveLength(1);
    expect(replyMails[0].subject).toMatch(/New reply/);
    expect(replyMails[0].message).toContain('wp_mem_scope=comment');

    // 3. Explicit page-owner opt-out in Notification settings takes effect immediately for unmentioned comments.
    const prefsDialog = await openNotificationSettings(editor);
    await setToggle(prefsDialog, 'New activity on authored pages by email', false);
    await prefsDialog.getByRole('button', { name: 'Save preferences' }).click();
    await expect(prefsDialog).toBeHidden();

    const mailBeforeUnmentioned = site.mail().length;
    await site.post('/wp-mem/v1/sharing/pages/' + pageId + '/comments', {
        content: 'Unmentioned comment after pageOwner email opt-out.',
    });
    const unmentionedMails = site
        .mail()
        .slice(mailBeforeUnmentioned)
        .filter((m) => m.to === 'editor@example.test');
    expect(unmentionedMails).toHaveLength(0);

    // 4. Direct REST rejects unsupported account selectors on BOTH POST preferences and GET account,
    // and rejects string booleans while Abilities REST normalizes string booleans via core schema.
    const restChecks = await editor.evaluate(async () => {
        const headers = {
            'Content-Type': 'application/json',
            'X-WP-Nonce': window.wpMemConfig?.nonce || '',
        };
        const postSelector = await fetch('/?rest_route=/wp-mem/v1/notifications/preferences&userId=1', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify({ mentions: { email: false } }),
        });
        const getAccountSelector = await fetch('/?rest_route=/wp-mem/v1/account&userId=1', {
            credentials: 'same-origin',
            headers,
        });
        const directBoolString = await fetch('/?rest_route=/wp-mem/v1/notifications/preferences', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify({ mentions: { email: 'false' } }),
        });
        const abilityBoolString = await fetch(
            '/?rest_route=/wp-abilities/v1/abilities/wp-mem/set-notification-preferences/run',
            {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ input: { mentions: { email: 'false' } } }),
            }
        );
        const abilityData = await abilityBoolString.json();
        return {
            postSelector: postSelector.status,
            getAccountSelector: getAccountSelector.status,
            directBoolString: directBoolString.status,
            abilityBoolString: abilityBoolString.status,
            normalizedEmail: abilityData?.preferences?.mentions?.email,
        };
    });
    expect(restChecks.postSelector).toBe(400);
    expect(restChecks.getAccountSelector).toBe(400);
    expect(restChecks.directBoolString).toBe(400);
    expect(restChecks.abilityBoolString).toBe(200);
    expect(restChecks.normalizedEmail).toBe(false);
});

test('#351 (#419) 0.0.9 preferences without pageOwner inherit reply channels across partial saves, overrides, published and private pages, and revocation', async ({
    page,
    site,
    server,
}) => {
    // Seed a 0.0.9-shaped per-site option (no pageOwner) for editor: replies inbox OFF, email ON.
    const seedLegacy = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REQUEST_URI'] = '/';
        require getcwd() . '/wordpress/wp-load.php';
        update_user_option(
            2,
            'wp_mem_notification_preferences',
            array(
                'mentions' => array( 'inbox' => false, 'email' => false ),
                'replies'  => array( 'inbox' => false, 'email' => true ),
            ),
            false
        );
    `;
    execFileSync('php', ['-r', seedLegacy], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: server.state },
        stdio: 'pipe',
    });

    const publicId = await site.createPage('Legacy 009 Public 419', BLOCK('Published page authored by editor.'), {
        comment_status: 'open',
        author: 2,
    });
    const privateId = await site.createPage('Legacy 009 Private 419', BLOCK('Private page authored by editor.'), {
        status: 'private',
        comment_status: 'open',
        author: 2,
    });

    // 1. Fresh second account (reader) retains fresh-account defaults and stays isolated.
    const reader = await site.login('reader');
    await site.open(reader, 'inbox');
    const readerDialog = await openNotificationSettings(reader);
    await expect(readerDialog.getByLabel('New activity on authored pages in inbox')).toBeChecked();
    await expect(readerDialog.getByLabel('New activity on authored pages by email')).toBeChecked();
    await readerDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(readerDialog).toBeHidden();

    // 2. Editor inherits 0.0.9 saved reply channels per channel (inbox OFF, email ON),
    //    and preserves them across an unrelated partial save and reload.
    const editor = await site.login('editor');
    await site.open(editor, 'inbox');
    const initialDialog = await openNotificationSettings(editor);
    await expect(initialDialog.getByLabel('New activity on authored pages in inbox')).not.toBeChecked();
    await expect(initialDialog.getByLabel('New activity on authored pages by email')).toBeChecked();
    await initialDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(initialDialog).toBeHidden();

    const partialResult = await editor.evaluate(async () => {
        const headers = {
            'Content-Type': 'application/json',
            'X-WP-Nonce': window.wpMemConfig?.nonce || '',
        };
        const res = await fetch('/?rest_route=/wp-mem/v1/notifications/preferences', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify({ mentions: { inbox: true } }),
        });
        const crossAccount = await fetch('/?rest_route=/wp-mem/v1/notifications/preferences&userId=3', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify({ pageOwner: { inbox: false, email: false } }),
        });
        return { status: res.status, body: await res.json(), crossAccountStatus: crossAccount.status };
    });
    expect(partialResult.status).toBe(200);
    expect(partialResult.crossAccountStatus).toBe(400);
    expect(partialResult.body.pageOwner.inbox).toBe(false);
    expect(partialResult.body.pageOwner.email).toBe(true);

    await editor.reload();
    await expect(editor.locator('#wm-sidebar')).toBeVisible();
    const afterPartialDialog = await openNotificationSettings(editor);
    await expect(afterPartialDialog.getByLabel('Mentions in inbox')).toBeChecked();
    await expect(afterPartialDialog.getByLabel('New activity on authored pages in inbox')).not.toBeChecked();
    await expect(afterPartialDialog.getByLabel('New activity on authored pages by email')).toBeChecked();
    await afterPartialDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(afterPartialDialog).toBeHidden();

    // 3. Published page: unmentioned top-level comment (0 inbox, 1 mail), mention (1 inbox, 0 mail),
    //    and real threaded reply with mention overlap (1 inbox, 1 mail).
    const mailBeforePublic = site.mail().length;
    await site.post('/wp-mem/v1/sharing/pages/' + publicId + '/comments', {
        content: 'UnmentionedPublic419',
    });
    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content')).toContainText('No updates yet.');
    const publicOwnerMails = site
        .mail()
        .slice(mailBeforePublic)
        .filter((m) => m.to === 'editor@example.test');
    expect(publicOwnerMails).toHaveLength(1);
    expect(publicOwnerMails[0].subject).toMatch(/New comment/);
    expect(publicOwnerMails[0].message).toContain('UnmentionedPublic419');

    const mailBeforeMention = site.mail().length;
    await site.post('/wp-mem/v1/sharing/pages/' + publicId + '/comments', {
        content: 'TopMention419 @editor',
        mentions: [{ type: 'person', id: 2, label: 'editor' }],
    });
    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content .components-card')).toHaveCount(1);
    await expect(editor.locator('#wm-content .components-card').first()).toContainText('mentioned you: TopMention419');
    expect(
        site
            .mail()
            .slice(mailBeforeMention)
            .filter((m) => m.to === 'editor@example.test')
    ).toHaveLength(0);

    await site.open(editor, 'read/' + publicId);
    const editorDiscuss = await openDiscussDialog(editor);
    await editorDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Editor thread root 419.');
    await editorDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(editorDiscuss.locator('p', { hasText: 'Editor thread root 419.' })).toBeVisible();

    const mailBeforeReply = site.mail().length;
    await site.open(page, 'read/' + publicId);
    const adminDiscuss = await openDiscussDialog(page);
    const rootBlock = adminDiscuss.locator('p', { hasText: 'Editor thread root 419.' }).locator('..');
    await rootBlock.getByRole('button', { name: 'Reply', exact: true }).click();
    await typeComposerMention(adminDiscuss, 'Send reply', 'ThreadedOverlap419 ', 'editor', 'editor');
    await adminDiscuss.getByRole('button', { name: 'Send reply' }).click();
    await expect(adminDiscuss.locator('blockquote')).toContainText('ThreadedOverlap419 @editor');

    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content .components-card')).toHaveCount(2);
    const overlapMails = site
        .mail()
        .slice(mailBeforeReply)
        .filter((m) => m.to === 'editor@example.test');
    expect(overlapMails).toHaveLength(1);
    expect(overlapMails[0].subject).toMatch(/New reply/);

    // 4. Private page: unmentioned top-level comment inherits inbox=false, email=true (redacted).
    const mailBeforePrivate = site.mail().length;
    await site.post('/wp-mem/v1/sharing/pages/' + privateId + '/comments', {
        content: 'PrivateOwnerSecret419',
    });
    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content .components-card')).toHaveCount(2);
    const privateOwnerMails = site
        .mail()
        .slice(mailBeforePrivate)
        .filter((m) => m.to === 'editor@example.test');
    expect(privateOwnerMails).toHaveLength(1);
    expect(privateOwnerMails[0].subject).toMatch(/New comment/);
    expect(privateOwnerMails[0].message).toContain('Open the workspace to view this update.');
    expect(privateOwnerMails[0].message).not.toContain('PrivateOwnerSecret419');

    // 5. Explicit pageOwner override in UI wins on both channels and survives reload.
    const overrideDialog = await openNotificationSettings(editor);
    await setToggle(overrideDialog, 'New activity on authored pages in inbox', true);
    await setToggle(overrideDialog, 'New activity on authored pages by email', false);
    await overrideDialog.getByRole('button', { name: 'Save preferences' }).click();
    await expect(overrideDialog).toBeHidden();

    await editor.reload();
    await expect(editor.locator('#wm-sidebar')).toBeVisible();
    const verifyOverrideDialog = await openNotificationSettings(editor);
    await expect(verifyOverrideDialog.getByLabel('New activity on authored pages in inbox')).toBeChecked();
    await expect(verifyOverrideDialog.getByLabel('New activity on authored pages by email')).not.toBeChecked();
    await verifyOverrideDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(verifyOverrideDialog).toBeHidden();

    const mailBeforeOverride = site.mail().length;
    await site.post('/wp-mem/v1/sharing/pages/' + publicId + '/comments', {
        content: 'AfterExplicitOverride419',
    });
    await site.open(editor, 'inbox');
    await expect(editor.locator('#wm-content .components-card')).toHaveCount(3);
    await expect(editor.locator('#wm-content .components-card').first()).toContainText(
        'admin commented: AfterExplicitOverride419'
    );
    expect(
        site
            .mail()
            .slice(mailBeforeOverride)
            .filter((m) => m.to === 'editor@example.test')
    ).toHaveLength(0);

    // 6. Account isolation & revocation on a private page: revoked reader receives 0 inbox and 0 mail.
    const adminPrivateId = await site.createPage('Revocation Target 419', BLOCK('Restricted body.'), {
        status: 'private',
        comment_status: 'open',
    });
    const grantRes = await site.post('/wp-mem/v1/sharing/pages/' + adminPrivateId + '/grants', {
        user_id: 3,
        level: 'comment',
    });
    const grantId = grantRes.grants.find((g) => g.userId === 3)?.id;
    expect(grantId).toBeTruthy();

    await site.open(reader, 'read/' + adminPrivateId);
    const readerDiscuss = await openDiscussDialog(reader);
    await readerDiscuss.getByRole('textbox', { name: 'Post comment' }).fill('Reader private thread 419.');
    await readerDiscuss.getByRole('button', { name: 'Post comment' }).click();
    await expect(readerDiscuss.locator('p', { hasText: 'Reader private thread 419.' })).toBeVisible();

    const readerThreadRoot = await site.api('GET', '/wp-mem/v1/sharing/pages/' + adminPrivateId + '/discussions');
    const readerRootId = readerThreadRoot.comments?.[0]?.id;
    expect(readerRootId).toBeTruthy();

    await site.api('DELETE', '/wp-mem/v1/sharing/pages/' + adminPrivateId + '/grants/' + grantId);
    const mailBeforeRevoke = site.mail().length;
    await site.post('/wp-mem/v1/sharing/pages/' + adminPrivateId + '/comments', {
        content: 'PostRevokeTop419',
    });
    await site.post('/wp-mem/v1/sharing/pages/' + adminPrivateId + '/comments', {
        content: 'PostRevokeMention419 @reader',
        mentions: [{ type: 'person', id: 3, label: 'reader' }],
    });
    await site.post('/wp-mem/v1/sharing/pages/' + adminPrivateId + '/comments', {
        parentId: readerRootId,
        content: 'PostRevokeReply419',
    });

    await site.open(reader, 'inbox');
    await expect(reader.locator('#wm-content')).toContainText('No updates yet.');
    expect(
        site
            .mail()
            .slice(mailBeforeRevoke)
            .filter((m) => m.to === 'reader@example.test')
    ).toHaveLength(0);
});
