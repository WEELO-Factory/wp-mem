import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { copyFileSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { createInterface } from 'node:readline';
import { test, expect, openAccountMenu } from './fixtures.mjs';
import { PNG_BYTES } from './media.mjs';
import { checkSectionRestore } from './wiki-sections-498.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';
const callAbility = (site, slug, input = {}) => site.post(abilityRoute(slug), { input });

async function openBackupDialog(page) {
    await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Backup & restore', exact: true }).click();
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

    const note = await callAbility(site, 'add-note', { pageId: sharedChildId, content: 'Private review rehearsal.' });
    await callAbility(site, 'reply-note', { pageId: sharedChildId, noteId: note.noteId, content: 'Run the drill before lunch.' });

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
    const privateUploaded = await callAbility(site, 'upload-media', {
        pageId: privateChildId,
        filename: 'vault-diagram-562.png',
        contentBase64: PNG_BYTES.toString('base64'),
    });
    await callAbility(site, 'insert-media', {
        pageId: privateChildId,
        kind: 'image',
        attachmentId: privateUploaded.id,
        caption: 'Private vault diagram',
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
    await site.api('DELETE', `/wp/v2/media/${privateUploaded.id}?force=true`);
    await site.api('DELETE', abilityRoute('delete-database') + '?input[databaseId]=' + taskDb.id);
    await site.api('DELETE', abilityRoute('delete-database') + '?input[databaseId]=' + projDb.id);

    // #562: Tamper data/attachments.json so the private page's image claims isPrivate=false (with valid digest).
    const restoreBuffer = rewriteSnapshotZip(
        downloaded.buffer,
        `
        $atts = json_decode($z->getFromName('data/attachments.json'), true);
        foreach ($atts as &$a) {
            if ((int) ($a['id'] ?? 0) === ${privateUploaded.id}) {
                $a['isPrivate'] = false;
            }
        }
        unset($a);
        $z->addFromString('data/attachments.json', json_encode($atts, JSON_UNESCAPED_SLASHES));
        `
    );

    // Confirm data is actually gone before restoring.
    await site.open(page);
    await expect(page.locator('#wm-sidebar')).not.toContainText('Recovery Root 360');
    await expect(page.locator('#wm-sidebar')).not.toContainText('Recovery Tasks 360');

    // 4. Validate, explicitly confirm, and restore from the snapshot in the UI.
    dialog = await openBackupDialog(page);
    await chooseSnapshotFile(page, dialog, {
        name: downloaded.filename,
        mimeType: 'application/zip',
        buffer: restoreBuffer,
    });
    await expect(dialog.getByText(/Integrity verified/i)).toBeVisible();
    await expect(dialog.getByText(/No data has been written yet/i)).toBeVisible();
    await expect(dialog.getByText(/protected private media storage/i)).toBeVisible();

    const phraseLabel = await dialog.locator('label', { hasText: /Type RESTORE / }).textContent();
    const phrase = phraseLabel.match(/RESTORE [A-F0-9]{8}/)?.[0];
    expect(phrase, 'Confirmation phrase shown in dialog').toBeTruthy();

    await dialog.getByRole('checkbox', { name: /I reviewed the impact preview/i }).check();
    await dialog.getByLabel(new RegExp(`Type ${phrase}`)).fill(phrase);
    await dialog.getByRole('button', { name: 'Restore workspace' }).click();

    await expect(dialog.getByText(/Restore completed:/i)).toBeVisible();
    await expect(dialog.getByText(/Media verified: 2\/2/i)).toBeVisible();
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

    await site.open(page, 'read/' + restoredPrivate.id);
    await expect(page.locator('#wm-content > article > h1')).toHaveText('Confidential Runbook 360');
    const privateImg = page.locator('.wm-doc-body img').first();
    await expect(privateImg).toBeVisible();
    const privateImgSrc = await privateImg.getAttribute('src');
    expect(privateImgSrc).toContain('wp_mem_media=');
    expect(privateImgSrc).not.toContain('/wp-content/uploads/');
    const adminPrivImgRes = await page.request.get(privateImgSrc);
    expect(adminPrivImgRes.status()).toBe(200);
    expect(Buffer.compare(await adminPrivImgRes.body(), PNG_BYTES)).toBe(0);

    const visitor = await site.visitor();
    expect((await visitor.request.get(privateImgSrc)).status()).toBe(401);
    const now = new Date();
    const ym = `${now.getUTCFullYear()}/${String(now.getUTCMonth() + 1).padStart(2, '0')}`;
    expect([403, 404]).toContain((await visitor.request.get(`/wp-content/uploads/${ym}/vault-diagram-562.png`)).status());

    await site.open(page, 'read/' + restoredShared.id);
    await page.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click();
    const discuss = page.getByRole('dialog', { name: 'Discuss' });
    await discuss.getByRole('tab', { name: 'Private notes' }).click();
    await expect(discuss).toContainText('Private review rehearsal.');
    await expect(discuss).toContainText('Run the drill before lunch.');

    const reader = await site.login('reader');
    expect((await reader.request.get(privateImgSrc)).status()).toBe(403);
    await site.open(reader, 'read/' + restoredPrivate.id);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(reader.locator('#wm-content')).not.toContainText('Confidential Runbook 360');

    await site.open(reader, 'read/' + restoredShared.id);
    await expect(reader.locator('#wm-content > article > h1')).toHaveText('Shared Checklist 360');
    await expect(reader.locator('body')).not.toContainText('Private review rehearsal.');
    await expect(reader.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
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

    // #563: Also reject a valid-digest snapshot containing a serialized meta payload string before writes.
    const serializedMetaZip = rewriteSnapshotZip(
        downloaded.buffer,
        `
        $docs = json_decode($z->getFromName('data/documents.json'), true);
        foreach ($docs as &$d) {
            if ((int) ($d['id'] ?? 0) === ${sentinelId}) {
                $d['meta']['custom_payload'] = 'O:8:"stdClass":0:{}';
            }
        }
        unset($d);
        $z->addFromString('data/documents.json', json_encode($docs, JSON_UNESCAPED_SLASHES));
        `
    );
    await chooseSnapshotFile(page, dialog, {
        name: 'serialized-meta-563.zip',
        mimeType: 'application/zip',
        buffer: serializedMetaZip,
    });
    await expect(dialog.locator('.components-notice.is-error')).toContainText(/serialized PHP value/i);
    await expect(dialog.getByRole('button', { name: 'Restore workspace' })).toHaveCount(0);
    await dialog.getByRole('button', { name: 'Close' }).click();

    // Confirm existing workspace data is unchanged.
    await site.open(page, 'read/' + sentinelId);
    await expect(page.locator('#wm-content > article > h1')).toHaveText('Sentinel Page 360');
    await expect(page.locator('.wm-doc-body')).toContainText('Must stay unchanged.');

    // Non-owner (editor) must not see Backup & restore and must be denied via REST.
    const editor = await site.login('editor');
    await site.open(editor);
    await expect((await openAccountMenu(editor)).getByRole('menuitem', { name: 'Backup & restore', exact: true })).toHaveCount(0);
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

    // #567: REST confirmation token issued for duplicateHandling=skip must be rejected for update without mutating restored posts.
    const restoredRetryPage = (await site.api('GET', '/wp-mem/v1/tree')).pages.find(
        (p) => p.title === 'Retry Safety Page 360'
    );
    expect(restoredRetryPage).toBeTruthy();
    await site.post(`/wp/v2/pages/${restoredRetryPage.id}`, { title: 'Retry Safety Page 360 Edited' });

    const adminNonce = await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    const validateSkipRes = await page.request.post('/?rest_route=' + encodeURIComponent('/wp-mem/v1/backup/validate'), {
        headers: { 'X-WP-Nonce': adminNonce },
        data: {
            archiveBase64: downloaded.buffer.toString('base64'),
            duplicateHandling: 'skip',
        },
    });
    expect(validateSkipRes.ok()).toBe(true);
    const validateSkipJson = await validateSkipRes.json();

    const mismatchRestoreRes = await page.request.post('/?rest_route=' + encodeURIComponent('/wp-mem/v1/backup/restore'), {
        headers: { 'X-WP-Nonce': adminNonce },
        data: {
            archiveBase64: downloaded.buffer.toString('base64'),
            confirm: true,
            confirmationToken: validateSkipJson.confirmationToken,
            duplicateHandling: 'update',
        },
    });
    expect(mismatchRestoreRes.status()).toBe(400);
    expect((await mismatchRestoreRes.json()).code).toBe('wp_mem_confirmation_mismatch');
    const afterMismatch = await site.api('GET', `/wp/v2/pages/${restoredRetryPage.id}`);
    expect(afterMismatch.title.rendered).toBe('Retry Safety Page 360 Edited');
});

test('#360 restores wiki sections on update and retains local assignments on skip (#498)', checkSectionRestore);

async function startSecondFreshSite() {
    const root = process.env.WP_MEM_E2E_ROOT;
    const state = mkdtempSync(join(root, 'target-'));
    copyFileSync(join(root, 'site.sqlite'), join(state, 'site.sqlite'));
    const php = spawn('php', ['-d', 'sendmail_path=/usr/bin/false', '-S', '127.0.0.1:0', '-t', 'wordpress'], {
        cwd: root,
        env: { ...process.env, WP_MEM_E2E_STATE: state },
        stdio: ['ignore', 'ignore', 'pipe'],
    });
    const closed = once(php, 'close');
    const log = [];
    const lines = createInterface({ input: php.stderr });
    lines.on('line', (line) => log.push(line));
    const [banner] = await Promise.race([once(lines, 'line'), closed]);
    const url = String(banner).match(/http:\/\/127\.0\.0\.1:\d+/)?.[0];
    if (!url) {
        php.kill();
        await closed;
        rmSync(state, { recursive: true, force: true });
        throw new Error('Second PHP server failed to start: ' + log.join('\n'));
    }
    return {
        url,
        state,
        async stop() {
            php.kill();
            await closed;
            rmSync(state, { recursive: true, force: true });
        },
    };
}

async function loginToSite(browser, baseURL, user) {
    const ctx = await browser.newContext({ baseURL });
    const res = await ctx.request.post('/wp-login.php', {
        form: { log: user, pwd: process.env.WP_MEM_E2E_PASSWORD },
        maxRedirects: 0,
    });
    expect(res.status(), `Login ${user} on ${baseURL}`).toBe(302);
    return ctx;
}

test('#360 restores onto a second fresh site with remapped internal links, preserved external links, database grant, custom column label, and portable export format rejection', async ({
    browser,
    page,
    server,
    site,
}) => {
    // 1. Seed Site A with a private linked page, a CSV-imported database with custom first-column label
    //    and a database grant for reader, an ungranted private database, and a hub page with internal + external links.
    const users = await site.api('GET', '/wp/v2/users?context=edit');
    const readerUser = users.find((u) => u.username === 'reader');
    expect(readerUser, 'Fixture reader user').toBeTruthy();

    const { id: runbookId } = await callAbility(site, 'create-document', {
        title: 'Linked Runbook 360',
        status: 'private',
    });
    await callAbility(site, 'grant-page-access', {
        pageId: runbookId,
        userId: readerUser.id,
        level: 'view',
    });

    const importedDb = await callAbility(site, 'import-content', {
        filename: 'components-360.csv',
        title: 'Components 360',
        content: 'Component,Priority\nAuth Proxy,1\n',
        status: 'private',
    });
    const componentsDbId = importedDb.database.id;
    const dbDetail = await site.api('GET', `/wp-mem/v1/databases/${componentsDbId}`);
    const priorityField = dbDetail.database.fields.find((f) => f.name === 'Priority');
    expect(priorityField, 'Imported Priority column').toBeTruthy();

    await callAbility(site, 'create-record', {
        databaseId: componentsDbId,
        title: 'Primary Router',
        visibility: 'workspace',
        fields: { [priorityField.id]: 2 },
    });
    await callAbility(site, 'grant-page-access', {
        pageId: componentsDbId,
        userId: readerUser.id,
        level: 'view',
    });

    const { database: restrictedDb } = await callAbility(site, 'create-database', {
        title: 'Restricted Vault 360',
        visibility: 'private',
    });

    const externalHref = `https://external.example.org/#/read/${runbookId}`;
    const hubId = await site.createPage(
        'Cross-Site Hub 360',
        `<!-- wp:paragraph --><p>` +
            `<a href="${server.url}/#/read/${runbookId}">Open Runbook 360</a> · ` +
            `<a href="${server.url}/#/database/${componentsDbId}">Open Components DB</a> · ` +
            `<a href="${externalHref}">External Docs</a>` +
            `</p><!-- /wp:paragraph -->`,
        { status: 'publish' }
    );
    expect(hubId).toBeGreaterThan(0);

    // Create both a recoverable snapshot (#360) and a portable export (#361) on Site A.
    await site.open(page);
    const dialogA = await openBackupDialog(page);
    const snapshot = await captureBinaryDownload(page, () =>
        dialogA.getByRole('button', { name: 'Create & download snapshot' }).click()
    );
    await dialogA.getByRole('button', { name: 'Close' }).click();

    const portableExport = await callAbility(site, 'export-workspace', {
        includeDrafts: true,
        includePrivate: true,
        includeArchiveBase64: true,
    });
    const portableBuffer = Buffer.from(portableExport.archiveBase64, 'base64');
    await site.api('DELETE', `/wp-mem/v1/workspace-export/${portableExport.exportId}`);

    // 2. Boot a second, completely fresh disposable WordPress install on a different origin/port.
    const siteB = await startSecondFreshSite();
    expect(siteB.url).not.toBe(server.url);
    const contexts = [];
    try {
        const adminCtxB = await loginToSite(browser, siteB.url, 'admin');
        contexts.push(adminCtxB);
        const adminNonceB = await (await adminCtxB.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const apiB = async (method, route, data = {}) => {
            const res = await adminCtxB.request.fetch('/?rest_route=' + encodeURIComponent(route), {
                method,
                headers: { 'X-WP-Nonce': adminNonceB },
                ...(method === 'GET' ? {} : { data }),
            });
            expect(res.ok(), `Site B ${method} ${route}: ${await res.text().catch(() => '')}`).toBe(true);
            return res.json();
        };

        // Create filler pages on Site B so restored IDs are guaranteed to differ from Site A's IDs.
        for (let i = 1; i <= 4; i++) {
            await apiB('POST', '/wp/v2/pages', { title: `Site B Offset ${i}`, status: 'private' });
        }

        const pageB = await adminCtxB.newPage();
        await pageB.goto('/wp-admin/admin.php?page=wp-mem#/home');
        await expect(pageB.locator('#wm-sidebar')).toBeVisible();

        // 3. Reject a portable export (#361) with a clear format-mismatch error before any writes.
        const dialogB = await openBackupDialog(pageB);
        await chooseSnapshotFile(pageB, dialogB, {
            name: portableExport.filename,
            mimeType: 'application/zip',
            buffer: portableBuffer,
        });
        const formatErr = dialogB.locator('.components-notice.is-error');
        await expect(formatErr).toBeVisible();
        await expect(formatErr).toContainText(/wp-mem-workspace-export/i);
        await expect(dialogB.getByRole('button', { name: 'Restore workspace' })).toHaveCount(0);

        // 4. Validate, confirm and restore Site A's snapshot onto Site B.
        await chooseSnapshotFile(pageB, dialogB, {
            name: snapshot.filename,
            mimeType: 'application/zip',
            buffer: snapshot.buffer,
        });
        await expect(dialogB.getByText(/Integrity verified/i)).toBeVisible();
        await expect(dialogB.getByText(/Intentionally omitted state:/i)).toBeVisible();

        const phraseLabel = await dialogB.locator('label', { hasText: /Type RESTORE / }).textContent();
        const phrase = phraseLabel.match(/RESTORE [A-F0-9]{8}/)?.[0];
        expect(phrase).toBeTruthy();

        await dialogB.getByRole('checkbox', { name: /I reviewed the impact preview/i }).check();
        await dialogB.getByLabel(new RegExp(`Type ${phrase}`)).fill(phrase);
        await dialogB.getByRole('button', { name: 'Restore workspace' }).click();
        await expect(dialogB.getByText(/Restore completed:/i)).toBeVisible();
        await dialogB.getByRole('button', { name: 'Close' }).click();

        // 5. Inspect restored hub page on Site B: assert origin+ID remapping, external link preservation,
        //    and real Chromium navigation to both the restored page and restored database.
        await pageB.reload();
        await expect(pageB.locator('#wm-sidebar')).toContainText('Cross-Site Hub 360');
        await pageB.locator('#wm-sidebar button', { hasText: 'Cross-Site Hub 360' }).first().click();
        await expect(pageB.locator('#wm-content > article > h1')).toHaveText('Cross-Site Hub 360');

        const runbookLink = pageB.locator('.wm-doc-body a', { hasText: 'Open Runbook 360' });
        const dbLink = pageB.locator('.wm-doc-body a', { hasText: 'Open Components DB' });
        const extLink = pageB.locator('.wm-doc-body a', { hasText: 'External Docs' });

        const remappedRunbookHref = await runbookLink.getAttribute('href');
        const remappedDbHref = await dbLink.getAttribute('href');
        expect(remappedRunbookHref).toMatch(new RegExp(`^${siteB.url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}/#/read/\\d+$`));
        expect(remappedRunbookHref).not.toContain(server.url);
        expect(remappedRunbookHref).not.toBe(`${siteB.url}/#/read/${runbookId}`);

        expect(remappedDbHref).toMatch(new RegExp(`^${siteB.url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}/#/database/\\d+$`));
        expect(remappedDbHref).not.toContain(server.url);
        expect(await extLink.getAttribute('href')).toBe(externalHref);

        // Click the remapped page link and verify navigation on Site B.
        await runbookLink.click();
        await expect(pageB.locator('#wm-content > article > h1')).toHaveText('Linked Runbook 360');
        expect(pageB.url().startsWith(siteB.url)).toBe(true);

        // Return to hub and click the remapped database link; verify column header, data, and custom first-column label.
        await pageB.locator('#wm-sidebar button', { hasText: 'Cross-Site Hub 360' }).first().click();
        await expect(pageB.locator('#wm-content > article > h1')).toHaveText('Cross-Site Hub 360');
        await pageB.locator('.wm-doc-body a', { hasText: 'Open Components DB' }).click();
        await expect(pageB.locator('#wm-content')).toContainText('Components 360');
        await expect(pageB.locator('#wm-content')).toContainText('Priority');
        await expect(pageB.locator('#wm-content')).toContainText('Primary Router');
        expect(pageB.url().startsWith(siteB.url)).toBe(true);

        const restoredDbId = Number(remappedDbHref.match(/#\/database\/(\d+)/)[1]);
        const csvExport = await apiB('GET', `/wp-mem/v1/transfer/export/database/${restoredDbId}`);
        expect(csvExport.content).toMatch(/^Component,Priority\r?\n/);

        // 6. Verify database & page access reconstruction as reader on Site B (allowed vs denied).
        const dbsOnB = await apiB('GET', '/wp-mem/v1/databases');
        const restoredRestrictedDb = (dbsOnB.databases || []).find((d) => d.title === 'Restricted Vault 360');
        expect(restoredRestrictedDb, 'Restored ungranted private database on Site B').toBeTruthy();
        expect(restoredRestrictedDb.id).not.toBe(restrictedDb.id);

        const readerCtxB = await loginToSite(browser, siteB.url, 'reader');
        contexts.push(readerCtxB);
        const readerPageB = await readerCtxB.newPage();

        await readerPageB.goto(`/wp-admin/admin.php?page=wp-mem#/database/${restoredDbId}`);
        await expect(readerPageB.locator('#wm-content')).toContainText('Components 360');
        await expect(readerPageB.locator('#wm-content')).toContainText('Primary Router');

        await readerPageB.goto(`/wp-admin/admin.php?page=wp-mem#/database/${restoredRestrictedDb.id}`);
        await expect(readerPageB.locator('#wm-content .components-notice.is-error')).toBeVisible();
        await expect(readerPageB.locator('#wm-content')).not.toContainText('Restricted Vault 360');
    } finally {
        await Promise.all(contexts.map((c) => c.close()));
        await siteB.stop();
    }
});

function rewriteSnapshotZip(buffer, phpMutator) {
    const dir = mkdtempSync(join(process.env.WP_MEM_E2E_ROOT, 'snap-mut-'));
    const zipPath = join(dir, 'snapshot.zip');
    try {
        writeFileSync(zipPath, buffer);
        const script = `
            $path = $argv[1];
            $z = new ZipArchive();
            if (true !== $z->open($path)) { exit(1); }
            $manifest = json_decode($z->getFromName('manifest.json'), true);
            ${phpMutator}
            $z->close();

            $z2 = new ZipArchive();
            if (true !== $z2->open($path)) { exit(1); }
            $entries = [];
            foreach ($manifest['entries'] as $p => $info) {
                $raw = $z2->getFromName($p);
                $entries[$p] = ['sha256' => hash('sha256', $raw), 'bytes' => strlen($raw)];
            }
            ksort($entries, SORT_STRING);
            $lines = [];
            foreach ($entries as $p => $info) {
                $lines[] = $p . ':' . $info['bytes'] . ':' . $info['sha256'];
            }
            $manifest['entries'] = $entries;
            $manifest['integrity']['entriesDigest'] = hash('sha256', implode("\\n", $lines));
            $z2->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES));
            $z2->close();
        `;
        execFileSync('php', ['-r', script, zipPath]);
        return readFileSync(zipPath);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
}
