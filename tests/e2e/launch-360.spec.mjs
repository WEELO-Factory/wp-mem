import { readFileSync } from 'node:fs';
import { test, expect } from './fixtures.mjs';
import { PNG_BYTES } from './media.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';
const callAbility = (site, slug, input = {}) => site.post(abilityRoute(slug), { input });

async function openBackupDialog(page) {
    await page.locator('#wm-sidebar button[data-wm-action="backup"]').click();
    const dialog = page.getByRole('dialog', { name: 'Backup & restore' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Create & download snapshot' })).toBeVisible();
    return dialog;
}

async function captureBinaryDownload(page, trigger) {
    const [download] = await Promise.all([page.waitForEvent('download'), trigger()]);
    const filePath = await download.path();
    return {
        filename: download.suggestedFilename(),
        buffer: readFileSync(filePath),
    };
}

async function chooseSnapshotFile(page, dialog, file) {
    const [chooser] = await Promise.all([
        page.waitForEvent('filechooser'),
        dialog.getByRole('button', { name: 'Choose snapshot archive (.zip)' }).click(),
    ]);
    await chooser.setFiles(file);
}

test('#360 backs up a populated workspace, simulates loss on the disposable install, restores via UI, and verifies pages, records, media bytes, and restricted access', async ({
    page,
    site,
}) => {
    // 1. Populate workspace with nested pages, private & shared access, databases with relations, and media bytes.
    const { id: parentId } = await callAbility(site, 'create-document', {
        title: 'Recovery Root 360',
        status: 'publish',
        public: true,
    });
    const { id: privateChildId } = await callAbility(site, 'create-document', {
        title: 'Confidential Runbook 360',
        status: 'private',
        parentId,
    });
    const { id: sharedChildId } = await callAbility(site, 'create-document', {
        title: 'Shared Checklist 360',
        status: 'private',
        parentId,
    });

    const uploaded = await callAbility(site, 'upload-media', {
        pageId: parentId,
        filename: 'diagram-360.png',
        contentBase64: PNG_BYTES.toString('base64'),
    });
    await callAbility(site, 'insert-media', {
        pageId: parentId,
        kind: 'image',
        attachmentId: uploaded.id,
        caption: 'Recovery diagram',
    });

    // Grant reader view access ONLY to Shared Checklist 360 (Confidential Runbook 360 remains restricted).
    const users = await site.api('GET', '/wp/v2/users?context=edit');
    const readerUser = users.find((u) => u.username === 'reader');
    expect(readerUser, 'Fixture reader user').toBeTruthy();
    await callAbility(site, 'grant-page-access', {
        pageId: sharedChildId,
        userId: readerUser.id,
        level: 'view',
    });

    const { database: projDb } = await callAbility(site, 'create-database', {
        title: 'Projects 360',
        visibility: 'workspace',
    });
    const { database: taskDb } = await callAbility(site, 'create-database', {
        title: 'Recovery Tasks 360',
        visibility: 'private',
        fields: [
            { id: 'points', name: 'Points', type: 'number' },
            { id: 'project', name: 'Project', type: 'relation', targetDb: projDb.id },
        ],
    });
    const { record: projRec } = await callAbility(site, 'create-record', {
        databaseId: projDb.id,
        title: 'Core Restore Initiative',
        visibility: 'workspace',
    });
    await callAbility(site, 'create-record', {
        databaseId: taskDb.id,
        title: 'Check media checksums',
        visibility: 'private',
        fields: { points: 5, project: [projRec.id] },
    });

    // 2. Create and download a recoverable snapshot through the operator UI.
    await site.open(page);
    let dialog = await openBackupDialog(page);
    await dialog.getByLabel('Snapshot label (optional)').fill('Before simulated outage');
    const downloaded = await captureBinaryDownload(page, () =>
        dialog.getByRole('button', { name: 'Create & download snapshot' }).click()
    );
    expect(downloaded.filename).toMatch(/^wp-mem-snapshot-.*\.zip$/);
    expect(downloaded.buffer.subarray(0, 2).toString('utf8')).toBe('PK');
    await expect(dialog.getByText(/Stored privately outside the public webroot/i)).toBeVisible();
    await dialog.getByRole('button', { name: 'Close' }).click();

    // 3. Simulate catastrophic workspace loss on this disposable install.
    for (const id of [privateChildId, sharedChildId, parentId]) {
        await site.api('DELETE', `/wp/v2/pages/${id}?force=true`);
    }
    await site.api('DELETE', `/wp/v2/media/${uploaded.id}?force=true`);
    await site.api('DELETE', abilityRoute('delete-database') + '?input[databaseId]=' + taskDb.id);
    await site.api('DELETE', abilityRoute('delete-database') + '?input[databaseId]=' + projDb.id);

    // Confirm data is actually gone before restoring.
    await site.open(page);
    await expect(page.locator('#wm-sidebar')).not.toContainText('Recovery Root 360');
    await expect(page.locator('#wm-sidebar')).not.toContainText('Recovery Tasks 360');

    // 4. Validate, explicitly confirm, and restore from the downloaded snapshot in the UI.
    dialog = await openBackupDialog(page);
    await chooseSnapshotFile(page, dialog, {
        name: downloaded.filename,
        mimeType: 'application/zip',
        buffer: downloaded.buffer,
    });
    await expect(dialog.getByText(/Integrity verified/i)).toBeVisible();
    await expect(dialog.getByText(/No data has been written yet/i)).toBeVisible();

    const phraseLabel = await dialog.locator('label', { hasText: /Type RESTORE / }).textContent();
    const phrase = phraseLabel.match(/RESTORE [A-F0-9]{8}/)?.[0];
    expect(phrase, 'Confirmation phrase shown in dialog').toBeTruthy();

    await dialog.getByRole('checkbox', { name: /I reviewed the impact preview/i }).check();
    await dialog.getByLabel(new RegExp(`Type ${phrase}`)).fill(phrase);
    await dialog.getByRole('button', { name: 'Restore workspace' }).click();

    await expect(dialog.getByText(/Restore completed:/i)).toBeVisible();
    await expect(dialog.getByText(/Media verified: 1\/1/i)).toBeVisible();
    await dialog.getByRole('button', { name: 'Close' }).click();

    // 5. Reopen restored pages, verify hierarchy & compare downloaded media bytes bit-for-bit.
    await site.open(page);
    await expect(page.locator('#wm-sidebar')).toContainText('Recovery Root 360');
    await page.locator('#wm-sidebar button', { hasText: 'Recovery Root 360' }).first().click();
    await expect(page.locator('#wm-content > article > h1')).toHaveText('Recovery Root 360');

    const img = page.locator('.wm-doc-body img').first();
    await expect(img).toBeVisible();
    const imgSrc = await img.getAttribute('src');
    expect(imgSrc).toBeTruthy();
    const imgResponse = await page.request.get(imgSrc);
    expect(imgResponse.ok()).toBe(true);
    const restoredBytes = await imgResponse.body();
    expect(Buffer.compare(restoredBytes, PNG_BYTES)).toBe(0);

    // Verify restored database and record relation.
    await page.locator('#wm-sidebar button', { hasText: 'Recovery Tasks 360' }).first().click();
    await expect(page.locator('#wm-content')).toContainText('Check media checksums');
    await expect(page.locator('#wm-content')).toContainText('Core Restore Initiative');

    // 6. Verify restricted user remains denied on Confidential Runbook 360 but can open Shared Checklist 360.
    const treeData = await site.api('GET', '/wp-mem/v1/tree');
    const restoredRoot = treeData.pages.find((p) => p.title === 'Recovery Root 360');
    const restoredPrivate = treeData.pages.find((p) => p.title === 'Confidential Runbook 360');
    const restoredShared = treeData.pages.find((p) => p.title === 'Shared Checklist 360');
    expect(restoredRoot && restoredPrivate && restoredShared).toBeTruthy();
    expect(restoredPrivate.parent).toBe(restoredRoot.id);
    expect(restoredShared.parent).toBe(restoredRoot.id);

    const reader = await site.login('reader');
    await site.open(reader, 'read/' + restoredPrivate.id);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(reader.locator('#wm-content')).not.toContainText('Confidential Runbook 360');

    await site.open(reader, 'read/' + restoredShared.id);
    await expect(reader.locator('#wm-content > article > h1')).toHaveText('Shared Checklist 360');
});

test('#360 rejects a corrupted archive with an actionable error without mutating existing data and keeps backups private from non-owners', async ({
    page,
    site,
}) => {
    const sentinelId = await site.createPage('Sentinel Page 360', '<p>Must stay unchanged.</p>', { status: 'private' });

    await site.open(page);
    const dialog = await openBackupDialog(page);
    const downloaded = await captureBinaryDownload(page, () =>
        dialog.getByRole('button', { name: 'Create & download snapshot' }).click()
    );

    // Corrupt bytes inside the ZIP payload and attempt to validate.
    const corrupted = Buffer.from(downloaded.buffer);
    corrupted[corrupted.length - 12] ^= 0xff;
    corrupted[corrupted.length - 11] ^= 0xff;

    await chooseSnapshotFile(page, dialog, {
        name: 'corrupted-snapshot.zip',
        mimeType: 'application/zip',
        buffer: corrupted,
    });
    await expect(dialog.locator('.components-notice.is-error')).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Restore workspace' })).toHaveCount(0);
    await dialog.getByRole('button', { name: 'Close' }).click();

    // Confirm existing workspace data is unchanged.
    await site.open(page, 'read/' + sentinelId);
    await expect(page.locator('#wm-content > article > h1')).toHaveText('Sentinel Page 360');
    await expect(page.locator('.wm-doc-body')).toContainText('Must stay unchanged.');

    // Non-owner (editor) must not see Backup & restore and must be denied via REST.
    const editor = await site.login('editor');
    await site.open(editor);
    await expect(editor.locator('#wm-sidebar button[data-wm-action="backup"]')).toHaveCount(0);
    const editorNonce = await (await editor.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    for (const [method, route] of [
        ['GET', '/wp-mem/v1/backup/status'],
        ['POST', '/wp-mem/v1/backup/create'],
        ['POST', '/wp-mem/v1/backup/validate'],
        ['POST', '/wp-mem/v1/backup/restore'],
    ]) {
        const res = await editor.request.fetch('/?rest_route=' + encodeURIComponent(route), {
            method,
            headers: { 'X-WP-Nonce': editorNonce },
            data: {},
        });
        expect(res.status(), `Editor ${method} ${route}`).toBe(403);
    }

    // Anonymous visitor must be denied REST access and cannot fetch any public backup file.
    const visitor = await site.visitor();
    const anonStatus = await visitor.request.get('/?rest_route=' + encodeURIComponent('/wp-mem/v1/backup/status'));
    expect(anonStatus.status()).toBe(401);
    const publicProbe = await visitor.request.get('/wp-content/uploads/' + downloaded.filename);
    expect([403, 404]).toContain(publicProbe.status());
});

test('#360 enforces explicit confirmation before restore and skips duplicates safely on retry', async ({
    page,
    site,
}) => {
    await callAbility(site, 'create-document', { title: 'Retry Safety Page 360', status: 'private' });
    await callAbility(site, 'create-database', { title: 'Retry Safety DB 360', visibility: 'private' });

    await site.open(page);
    const dialog = await openBackupDialog(page);
    const downloaded = await captureBinaryDownload(page, () =>
        dialog.getByRole('button', { name: 'Create & download snapshot' }).click()
    );

    // Upload the snapshot and verify confirmation controls gate the Restore button.
    await chooseSnapshotFile(page, dialog, {
        name: downloaded.filename,
        mimeType: 'application/zip',
        buffer: downloaded.buffer,
    });
    await expect(dialog.getByText(/Integrity verified/i)).toBeVisible();

    const restoreBtn = dialog.getByRole('button', { name: 'Restore workspace' });
    await expect(restoreBtn).toBeDisabled();

    const phraseLabel = await dialog.locator('label', { hasText: /Type RESTORE / }).textContent();
    const phrase = phraseLabel.match(/RESTORE [A-F0-9]{8}/)?.[0];
    expect(phrase).toBeTruthy();

    await dialog.getByRole('checkbox', { name: /I reviewed the impact preview/i }).check();
    await dialog.getByLabel(new RegExp(`Type ${phrase}`)).fill('RESTORE WRONG000');
    await expect(restoreBtn).toBeDisabled();

    await dialog.getByLabel(new RegExp(`Type ${phrase}`)).fill(phrase);
    await expect(restoreBtn).toBeEnabled();
    await restoreBtn.click();
    await expect(dialog.getByText(/Restore completed:/i)).toBeVisible();

    const countAfterFirst = (await site.api('GET', '/wp-mem/v1/tree')).pages.filter(
        (p) => p.title === 'Retry Safety Page 360'
    ).length;

    // Re-validate the exact same archive with default duplicateHandling='skip' and retry.
    await chooseSnapshotFile(page, dialog, {
        name: downloaded.filename,
        mimeType: 'application/zip',
        buffer: downloaded.buffer,
    });
    await expect(dialog.getByText(/to skip/i)).toBeVisible();
    await dialog.getByRole('checkbox', { name: /I reviewed the impact preview/i }).check();
    await dialog.getByLabel(new RegExp(`Type ${phrase}`)).fill(phrase);
    await dialog.getByRole('button', { name: 'Restore workspace' }).click();
    await expect(dialog.getByText(/Restore completed:/i)).toBeVisible();

    const countAfterRetry = (await site.api('GET', '/wp-mem/v1/tree')).pages.filter(
        (p) => p.title === 'Retry Safety Page 360'
    ).length;
    expect(countAfterRetry).toBe(countAfterFirst);
});
