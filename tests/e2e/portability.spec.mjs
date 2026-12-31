import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { saveEditor, test, expect, openAccountMenu } from './fixtures.mjs';
import { PDF_BYTES, PNG_BYTES } from './media.mjs';

const TINY_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
    'base64'
);

function buildZip(entries) {
    const payload = JSON.stringify(
        entries.map(({ path, content }) => ({
            path,
            base64: Buffer.from(content).toString('base64'),
        }))
    );
    const script = `
        $entries = json_decode(stream_get_contents(STDIN), true);
        $tmp = tempnam(sys_get_temp_dir(), 'wpmem-zip-');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            fwrite(STDERR, "Failed to open ZipArchive");
            exit(1);
        }
        foreach ($entries as $entry) {
            $zip->addFromString($entry['path'], base64_decode($entry['base64']));
        }
        $zip->close();
        readfile($tmp);
        unlink($tmp);
    `;
    return execFileSync('php', ['-r', script], { input: payload });
}

async function openImportDialog(page) {
    await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Import', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Import' });
    await expect(dialog).toBeVisible();
    return dialog;
}

async function chooseFile(page, dialog, file) {
    const [chooser] = await Promise.all([
        page.waitForEvent('filechooser'),
        dialog.getByRole('button', { name: 'Choose file' }).click(),
    ]);
    await chooser.setFiles(file);
}

async function captureDownload(page, trigger) {
    const [download] = await Promise.all([page.waitForEvent('download'), trigger()]);
    const filePath = await download.path();
    return {
        filename: download.suggestedFilename(),
        content: readFileSync(filePath, 'utf8'),
    };
}

function parseCsvRfc4180(text) {
    const src = text.replace(/^\uFEFF/, '');
    const rows = [];
    let row = [];
    let field = '';
    let inQuotes = false;
    for (let i = 0; i < src.length; i++) {
        const ch = src[i];
        if (inQuotes) {
            if (ch === '"') {
                if (i + 1 < src.length && src[i + 1] === '"') {
                    field += '"';
                    i++;
                } else {
                    inQuotes = false;
                }
            } else {
                field += ch;
            }
            continue;
        }
        if (ch === '"' && field === '') {
            inQuotes = true;
            continue;
        }
        if (ch === ',') {
            row.push(field);
            field = '';
            continue;
        }
        if (ch === '\r' || ch === '\n') {
            row.push(field);
            field = '';
            rows.push(row);
            row = [];
            if (ch === '\r' && i + 1 < src.length && src[i + 1] === '\n') i++;
            continue;
        }
        field += ch;
    }
    if (field !== '' || row.length > 0) {
        row.push(field);
        rows.push(row);
    }
    while (rows.length > 0 && rows[rows.length - 1].length === 1 && rows[rows.length - 1][0] === '') {
        rows.pop();
    }
    return rows;
}

test('#70 warns about direct file URLs in WordPress.com import previews only when the ZIP includes media', async ({ page, site, server }) => {
    server.emulateWordPressCom();
    await site.open(page);
    const dialog = await openImportDialog(page);
    const preview = (entries) => chooseFile(page, dialog, {
        name: 'workspace.zip', mimeType: 'application/zip', buffer: buildZip(entries),
    });
    const warning = dialog.getByText(/anyone with the file URL/i);
    await preview([{ path: 'Text.md', content: '# Text' }]);
    await expect(dialog.getByText('Text.md', { exact: true })).toBeVisible();
    await expect(warning).toHaveCount(0);
    await preview([
        { path: 'Pictures.md', content: '![one](one.png) ![two](two.png)' },
        { path: 'one.png', content: TINY_PNG },
        { path: 'two.png', content: TINY_PNG },
    ]);
    await expect(warning).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Import', exact: true })).toBeEnabled();
    expect(await site.api('GET', '/wp/v2/media?search=one.png')).toHaveLength(0);

    await test.step('#701 Preview and import skip the same files without upload permission', async () => {
        await site.post('/wp/v2/users', {
            username: 'pagewriter', email: 'pagewriter@example.test',
            roles: ['page_writer'], password: process.env.WP_MEM_E2E_PASSWORD,
        });
        const writer = await site.login('pagewriter');
        await site.open(writer);
        const limited = await openImportDialog(writer);
        const buffer = buildZip([
            { path: 'Notes.md', content: '# Notes\n\n![Figure](figure.png)' },
            { path: 'figure.png', content: TINY_PNG },
        ]);
        await chooseFile(writer, limited, { name: 'media.zip', mimeType: 'application/zip', buffer });
        await expect(limited).toContainText('1 pages · 0 databases · 0 attachments');
        await expect(limited).toContainText('Skipped attachment figure.png');
        await expect(limited.getByText(/anyone with the file URL/i)).toHaveCount(0);
        await limited.getByRole('button', { name: 'Import', exact: true }).click();
        const done = writer.getByRole('dialog', { name: 'Import complete' });
        await expect(done).toContainText('1 pages · 0 databases · 0 attachments');
        await expect(done).toContainText('Skipped attachment figure.png');
        await expect(done).not.toContainText('missing_target');
    });
});

test('#70 imports a Notion ZIP archive with nested folders, database, attachment, and rewritten links', async ({
    page,
    site,
}) => {
    const folder = 'Project Hub 1234567890abcdef1234567890abcdef';
    const childPath = `${folder}/Design Spec aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md`;
    const dbPath = `${folder}/Sprint Tasks bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.csv`;
    const assetPath = `${folder}/diagram-70.png`;

    const zipBuffer = buildZip([
        {
            path: `${folder}.md`,
            content: [
                '# Project Hub',
                '',
                'Welcome to the workspace migration.',
                '',
                `See [Design Spec](${encodeURI(childPath)}) and [Sprint Tasks](${encodeURI(dbPath)}).`,
                '',
                `![System diagram](${encodeURI(assetPath)})`,
            ].join('\n'),
        },
        {
            path: childPath,
            content: '# Design Spec\n\nDetailed architecture notes for the child page.\n',
        },
        {
            path: dbPath,
            content: 'Task,Points,Done\nShip importer,5,true\nVerify links,3,false\n',
        },
        {
            path: assetPath,
            content: TINY_PNG,
        },
    ]);

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'notion-export.zip',
        mimeType: 'application/zip',
        buffer: zipBuffer,
    });

    await expect(dialog.getByText('2 pages · 1 databases · 1 attachments')).toBeVisible();
    await expect(dialog.getByText(childPath)).toBeVisible();
    await expect(dialog.getByRole('list').getByText(dbPath, { exact: true })).toBeVisible();
    await expect(dialog.getByText(assetPath)).toBeVisible();

    await dialog.getByRole('button', { name: 'Import', exact: true }).click();
    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await expect(complete.getByRole('button', { name: 'Project Hub' })).toBeVisible();
    await expect(complete.getByRole('button', { name: 'Design Spec' })).toBeVisible();
    await expect(complete.getByRole('button', { name: 'Sprint Tasks' })).toBeVisible();

    await complete.getByRole('button', { name: 'Project Hub' }).click();
    await expect(page.locator('#wm-content > article > h1')).toHaveText('Project Hub');
    await expect(page.locator('.wm-doc-body')).toContainText('Welcome to the workspace migration.');

    const diagram = page.locator('.wm-doc-body img[alt="System diagram"]');
    await expect(diagram).toBeVisible();
    let authorized;
    let anonymous;
    let denied;
    await test.step('Imported drafts use protected media. Verify the actual imported file,', async () => {
        // including the denial at the same URL outside the signed-in workspace.
        await expect(diagram).toHaveAttribute('src', /[?&]wp_mem_media=\d+/);
        const diagramUrl = await diagram.getAttribute('src');
        authorized = await page.request.get(diagramUrl);
        expect(authorized.status()).toBe(200);
        expect(await authorized.body()).toEqual(TINY_PNG);
        anonymous = await site.visitor();
        denied = await anonymous.request.get(diagramUrl);
        expect(denied.status()).toBe(401);
        expect(denied.headers()['cache-control']).toContain('no-store');
        expect(await denied.body()).not.toEqual(TINY_PNG);
        await expect
            .poll(() => diagram.evaluate((img) => img.complete && img.naturalWidth > 0))
            .toBe(true);

        await expect(page.getByRole('heading', { name: 'Subpages' })).toBeVisible();
        await expect(page.locator('#wm-content').getByRole('menuitem', { name: 'Design Spec' })).toBeVisible();

    });
    await test.step('Follow rewritten relative link to child page and verify hierarchy persists across reload.', async () => {
        await page.locator('.wm-doc-body a', { hasText: 'Design Spec' }).click();
        await expect(page.locator('#wm-content > article > h1')).toHaveText('Design Spec');
        await expect(page.locator('.wm-doc-body')).toContainText('Detailed architecture notes for the child page.');
        await expect(page.locator('#wm-breadcrumbs')).toContainText('Project Hub');

        await page.reload();
        await expect(page.locator('#wm-sidebar')).toBeVisible();
        await expect(page.locator('#wm-content > article > h1')).toHaveText('Design Spec');
        await expect(page.locator('#wm-breadcrumbs')).toContainText('Project Hub');

        await page.locator('#wm-breadcrumbs').getByRole('button', { name: 'Project Hub' }).click();
        await expect(page.locator('#wm-content > article > h1')).toHaveText('Project Hub');
        await page.locator('.wm-doc-body a', { hasText: 'Sprint Tasks' }).click();
        await expect(page.locator('#wm-content .wm-database h1')).toHaveText('Sprint Tasks');
        await expect(page.locator('#wm-content')).toContainText('Ship importer');
        await expect(page.locator('#wm-content')).toContainText('Verify links');
    });
    await test.step('#701–720 Review and import a Notion archive with confirmed settings', async () => {
        await site.open(page);
        const dialog = await openImportDialog(page);
        const sample = JSON.parse(readFileSync(new URL('../support/notion-export.json', import.meta.url), 'utf8'));
        sample[1].content += '\n\nOpen @Work and @Item.';
        const archive = buildZip([...sample, {path: 'Exclude.md', content: '# Exclude'}]);
        await chooseFile(page, dialog, { name: 'sample.zip', mimeType: 'application/zip', buffer: archive });
        await expect(dialog.getByText('4 pages · 1 databases · 0 attachments · 1 records')).toBeVisible();
        await expect(dialog).toContainText('unsupported_markdown × 2');
        await expect(dialog).toContainText('Administrators and Editors');
        await dialog.getByLabel('Include Exclude.md').uncheck();
        await dialog.getByLabel('Destination', {exact:true}).selectOption('draft');
        await dialog.getByText('Map Jobs', { exact: false }).click();
        await expect(dialog.getByLabel('Cost · EUR')).toHaveValue('');
        await dialog.getByLabel('Status', { exact: true }).selectOption('status');
        await dialog.getByText('Source metadata and advanced mappings').click();
        const json = dialog.getByLabel('Notion settings (JSON)');
        const options = JSON.parse(await json.inputValue());
        options.metadata = {
            ['1'.repeat(32)]: { icon: '📚', editedAt: '2025-03-08', toggles: ['Review', 'Actions'] },
            ['2'.repeat(32)]: { mentions: [
                {text: 'December 1, 2026', date: '2026-12-01'},
                {text: '@Work', page: '4'.repeat(32)},
                {text: '@Item', page: '5'.repeat(32)},
            ] },
        };
        await json.fill(JSON.stringify(options));
        const submit = dialog.getByRole('button', {name:'Import', exact:true});
        await expect(submit).toBeDisabled();
        const response = action => page.waitForResponse(r => decodeURIComponent(r.url()).includes('/transfer/' + action));
        const [review] = await Promise.all([response('preview'),dialog.getByRole('button', {name:'Update preview'}).click()]);
        const preview = await review.json();
        expect(preview.totals.pages).toBe(3);
        expect(preview.databases[0].fields.Status.type).toBe('status');
        await expect(dialog).toContainText('Database definitions · draft');
        const [created] = await Promise.all([response('import'),submit.click()]);
        const result = await created.json();
        expect(result.warnings).toEqual(preview.warnings);
        expect(result.totals).toEqual(preview.totals);
        const done = page.getByRole('dialog', { name: 'Import complete' });
        await expect(done).toContainText('unsupported_markdown × 2');
        await done.getByRole('button', { name: 'Hub',exact:true }).click();
        const article = page.locator('#wm-content > article');
        const body = article.locator('.wm-doc-body');
        await expect(article).toContainText('Edited in Notion on 2025-03-08');
        await expect(body.locator('.wp-mem-callout')).toContainText('💡');
        await expect(body.locator('u')).toHaveText('Shift');
        await expect(body.locator('details')).toHaveCount(2);
        await expect(body.locator('pre.language-json')).toContainText('ready');
        await expect(article.getByRole('heading', {name:'Subpages'})).toHaveCount(0);
        await expect(body.locator('a')).toHaveText(['Zulu', 'Alpha', 'Jobs']);
        await body.getByRole('link', {name:'Alpha'}).click();
        const backlinks = body.locator('.wp-mem-backlinks a');
        await expect(backlinks).toHaveText(['Task','Zulu']);
        await backlinks.first().press('Enter');
        await expect(article.locator('h1')).toHaveText('Task');
        await expect(body.locator('.wp-mem-callout')).toContainText('Note');
        await page.goBack();
        await expect(article.locator('h1')).toHaveText('Alpha');
        await page.reload();
        await backlinks.last().click();
        await expect(article.locator('h1')).toHaveText('Zulu');
        await expect(body.locator('time')).toHaveText('2026-12-01');
        await expect(body.getByRole('link', {name:'Jobs'})).toHaveAttribute('href', new RegExp('/database/' + result.databases[0].id + '$'));
        await body.getByRole('link', {name:'Task'}).click();
        await expect(article.locator('h1')).toHaveText('Task');
        const hub = result.pages.find(p => p.title === 'Hub');
        const canvas = await site.editor(page, hub.id);
        await expect(canvas.locator('.block-editor-warning')).toHaveCount(0);
        await canvas.getByText('Shift', {exact:true}).click();
        await page.keyboard.press('End');
        await page.keyboard.type(' Saved');
        await saveEditor(page);
        const reopened = await site.editor(page, hub.id);
        await expect(reopened.locator('.block-editor-warning')).toHaveCount(0);
        await expect(reopened.locator('body')).toContainText('Saved');
        await expect(reopened.locator('u')).toContainText('Shift');
    });
});

test('#70 skips unsafe archive entries, protects root-level assets, preserves backslashes, and reports unresolved references', async ({
    page,
    site,
}) => {
    const zipBuffer = buildZip([
        {
            path: 'Safe Notes 11111111111111111111111111111111.md',
            content: [
                '# C:\\notes',
                '',
                'Path is C:\\notes\\draft and [Missing guide](missing-guide.md) before launch.',
                '',
                '- [ ] Check C:\\notes\\checklist',
                '',
                '![Root secret](secret.png)',
            ].join('\n'),
        },
        {
            path: 'secret.png',
            content: TINY_PNG,
        },
        {
            path: 'orphan.png',
            content: TINY_PNG,
        },
        {
            path: '../escape.md',
            content: '# Escaped Page\n\nShould never be imported.\n',
        },
        {
            path: 'runner.sh',
            content: '#!/bin/sh\necho blocked\n',
        },
    ]);

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'mixed-archive.zip',
        mimeType: 'application/zip',
        buffer: zipBuffer,
    });

    await expect(dialog.getByText('1 pages · 0 databases · 2 attachments')).toBeVisible();
    await expect(dialog).toContainText('../escape.md');
    await expect(dialog).toContainText('runner.sh');
    await expect(dialog).toContainText('missing-guide.md');
    const root = dialog.getByLabel('Include Safe Notes 11111111111111111111111111111111.md');
    await root.uncheck();
    await root.check();
    await dialog.getByRole('button', { name: 'Update preview' }).click();
    await expect(dialog.getByRole('button', { name: 'Import', exact: true })).toBeEnabled();
    await expect(dialog.getByText('1 pages · 0 databases · 2 attachments')).toBeVisible();

    const [importResp] = await Promise.all([
        page.waitForResponse((r) => decodeURIComponent(r.url()).includes('/transfer/import')),
        dialog.getByRole('button', { name: 'Import', exact: true }).click(),
    ]);
    expect(importResp.ok()).toBe(true);
    const imported = await importResp.json();

    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await expect(complete.getByRole('button', { name: 'C:\\notes' })).toBeVisible();
    await expect(complete.getByRole('button', { name: 'Escaped Page' })).toHaveCount(0);
    await expect(complete).toContainText('missing-guide.md');

    // #558: Both single-referrer root secret.png and unreferenced orphan.png stay in protected private storage.
    expect(imported.assets).toHaveLength(2);
    const notesId = imported.pages[0].id;
    const secretAsset = imported.assets.find((a) => a.path === 'secret.png');
    const orphanAsset = imported.assets.find((a) => a.path === 'orphan.png');
    expect(secretAsset?.url).toMatch(/[?&]wp_mem_media=\d+/);
    expect(secretAsset?.url).not.toContain('/wp-content/uploads/');
    expect(orphanAsset?.url).toMatch(/[?&]wp_mem_media=\d+/);
    expect(orphanAsset?.url).not.toContain('/wp-content/uploads/');

    const [secretMedia, orphanMedia] = await Promise.all([
        site.api('GET', `/wp/v2/media/${secretAsset.id}?context=edit`),
        site.api('GET', `/wp/v2/media/${orphanAsset.id}?context=edit`),
    ]);
    expect(secretMedia.post).toBe(notesId);
    expect(orphanMedia.post).toBeNull();

    // #566: Backslashes survive in title, paragraph, and checklist across page open and reload.
    await complete.getByRole('button', { name: 'C:\\notes' }).click();
    await expect(page.locator('#wm-content > article > h1')).toHaveText('C:\\notes');
    await expect(page.locator('.wm-doc-body')).toContainText('Path is C:\\notes\\draft');
    await expect(page.locator('.wm-doc-body')).toContainText('Check C:\\notes\\checklist');
    await expect(page.locator('.wm-doc-body')).toContainText('Missing guide');
    await expect(page.locator('#wm-tree')).toContainText('C:\\notes');
    await expect(page.locator('#wm-tree')).not.toContainText('Escaped Page');

    const secretImg = page.locator('.wm-doc-body img[alt="Root secret"]');
    await expect(secretImg).toBeVisible();
    await expect(secretImg).toHaveAttribute('src', new RegExp(`[?&]wp_mem_media=${secretAsset.id}\\b`));
    await expect.poll(() => secretImg.evaluate((img) => img.complete && img.naturalWidth > 0)).toBe(true);

    // Signed-out visitors receive 401 and unauthorized subscribers receive 403 for both root assets.
    const anonymous = await site.visitor();
    const readerPage = await site.login('reader');
    for (const asset of [secretAsset, orphanAsset]) {
        const ownerRes = await page.request.get(asset.url);
        expect(ownerRes.status()).toBe(200);
        expect((await ownerRes.body()).equals(TINY_PNG)).toBe(true);

        const anonRes = await anonymous.request.get(asset.url);
        expect(anonRes.status()).toBe(401);
        expect(anonRes.headers()['cache-control']).toContain('no-store');
        expect((await anonRes.body()).equals(TINY_PNG)).toBe(false);

        const readerRes = await readerPage.request.get(asset.url);
        expect(readerRes.status()).toBe(403);
        expect((await readerRes.body()).equals(TINY_PNG)).toBe(false);
    }

    await page.reload();
    await expect(page.locator('#wm-content > article > h1')).toHaveText('C:\\notes');
    await expect(page.locator('.wm-doc-body')).toContainText('Path is C:\\notes\\draft');
});

test('#70 imports a real Notion export with stripped companion folders, _all CSV deduplication, task rows, row child warnings, single headings, and assets', async ({
    page,
    site,
}) => {
    const instructionsPath = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links/Instructions.md';
    const checklistPath = 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links/Instructions/Checklist.md';
    const zipBuffer = buildZip([
        {
            path: 'Private & Shared/WMQA19 Atlas feed0000000000000000000000000003.md',
            content: [
                '# WMQA19 Atlas',
                '',
                'Project briefing and decisions',
                '',
                '# Release plan',
                '',
                '[Atlas Tasks](WMQA19%20Atlas/Atlas%20Tasks%20feed0000000000000000000000000006.csv)',
                '',
                '[WMQA19 Review](WMQA19%20Atlas/WMQA19%20Review%20feed0000000000000000000000000004.md)',
            ].join('\n'),
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006.csv',
            content:
                '\uFEFFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks feed0000000000000000000000000006_all.csv',
            content:
                '\uFEFFName,Status,Status 1\r\nCheck permissions,Not started,Not started\r\nVerify links,Not started,Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review feed0000000000000000000000000004.md',
            content: [
                '# WMQA19 Review',
                '',
                'Atlas launch review and open questions.',
                '',
                '[WMQA19 Schedule](WMQA19%20Review/WMQA19%20Schedule%20feed0000000000000000000000000005.md)',
            ].join('\n'),
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Verify links feed0000000000000000000000000001.md',
            content: [
                '# Verify links',
                '',
                'Status: Not started',
                'Status 1: Not started',
                '',
                'Follow [Instructions](Verify%20links/Instructions.md) before marking complete.',
            ].join('\n'),
        },
        {
            path: instructionsPath,
            content: '# Instructions\n\nConfirm every internal link opens in the workspace.\n',
        },
        {
            path: checklistPath,
            content: '# Checklist\n\nVerify links on both desktop and mobile views.\n',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/Atlas Tasks/Check permissions feed0000000000000000000000000002.md',
            content: '# Check permissions\n\nStatus: Not started\nStatus 1: Not started',
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule feed0000000000000000000000000005.md',
            content: [
                '# WMQA19 Schedule',
                '',
                'Milestones and links',
                '',
                '![atlas.png](WMQA19%20Schedule/atlas.png)',
                '',
                '[brief.pdf](WMQA19%20Schedule/brief.pdf)',
            ].join('\n'),
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/atlas.png',
            content: PNG_BYTES,
        },
        {
            path: 'Private & Shared/WMQA19 Atlas/WMQA19 Review/WMQA19 Schedule/brief.pdf',
            content: PDF_BYTES,
        },
    ]);

    await site.open(page);
    const dialog = await openImportDialog(page);
    const [previewResp] = await Promise.all([
        page.waitForResponse((r) => decodeURIComponent(r.url()).includes('/transfer/preview')),
        chooseFile(page, dialog, {
            name: 'atlas.zip',
            mimeType: 'application/zip',
            buffer: zipBuffer,
        }),
    ]);
    expect(previewResp.ok()).toBe(true);
    const preview = await previewResp.json();

    await expect(dialog.getByText('5 pages · 1 databases · 2 attachments')).toBeVisible();
    await expect(dialog.locator('.components-notice.is-warning')).toHaveCount(1);
    await expect(dialog.locator('.components-notice.is-warning')).toContainText(instructionsPath);
    await expect(dialog.locator('.components-notice.is-warning')).toContainText('Verify links');

    expect(preview.warnings).toHaveLength(1);
    expect(preview.warnings[0]).toMatchObject({
        code: 'unsupported_parent',
        path: instructionsPath,
    });
    expect(preview.pages.find((p) => p.path === instructionsPath)?.parentPath).toBeNull();
    expect(preview.pages.find((p) => p.path === checklistPath)?.parentPath).toBe(instructionsPath);

    let imported;
    let complete;
    let ids;
    let docs;
    await test.step('Compare UI preview with Abilities preview-import on the exact same ZIP fixture.', async () => {
        const abilityPreview = await site.post('/wp-abilities/v1/abilities/wp-mem/preview-import/run', {
            input: { filename: 'atlas.zip', contentBase64: zipBuffer.toString('base64') },
        });
        expect(abilityPreview.pages).toEqual(preview.pages);
        expect(abilityPreview.warnings).toEqual(preview.warnings);

        const [importResp] = await Promise.all([
            page.waitForResponse((r) => decodeURIComponent(r.url()).includes('/transfer/import')),
            dialog.getByRole('button', { name: 'Import', exact: true }).click(),
        ]);
        expect(importResp.ok()).toBe(true);
        imported = await importResp.json();

        complete = page.getByRole('dialog', { name: 'Import complete' });
        await expect(complete).toBeVisible();
        await expect(complete.locator('.components-notice.is-warning')).toHaveCount(1);
        await expect(complete.locator('.components-notice.is-warning')).toContainText(instructionsPath);
        await expect(complete.locator('.components-notice.is-warning')).toContainText('Verify links');

        expect(imported.pages).toHaveLength(5);
        expect(imported.databases).toHaveLength(1);
        expect(imported.assets).toHaveLength(2);
        expect(imported.warnings).toEqual(preview.warnings);

        ids = ['WMQA19 Atlas', 'WMQA19 Review', 'WMQA19 Schedule', 'Instructions', 'Checklist'].map(
            (name) => imported.pages.find((x) => x.title === name)?.id
        );
        expect(ids.every((id) => Number.isInteger(id) && id > 0)).toBe(true);

        docs = await Promise.all(ids.map((id) => site.api('GET', `/wp/v2/pages/${id}?context=edit`)));
        expect(docs.map((d) => d.parent)).toEqual([0, ids[0], ids[1], 0, ids[3]]);

        const db = imported.databases[0];
        const dbData = await site.api('GET', `/wp-mem/v1/databases/${db.id}`);
        expect(dbData.records.map((r) => r.title).sort()).toEqual(['Check permissions', 'Verify links']);

    });
    await test.step('Navigate from Atlas -> Review -> Schedule, checking single title headings and working links.', async () => {
        await complete.getByRole('button', { name: 'WMQA19 Atlas' }).click();
        await expect(page.locator('#wm-content > article > h1')).toHaveText('WMQA19 Atlas');
        await expect(page.getByRole('heading', { name: 'WMQA19 Atlas', exact: true })).toHaveCount(1);
        await expect(page.getByRole('heading', { name: 'Release plan', exact: true })).toHaveCount(1);
        await expect(page.locator('#wm-tree')).not.toContainText('Check permissions');
        await expect(page.locator('#wm-tree')).not.toContainText('Verify links');

        const reviewLink = page.locator('.wm-doc-body a', { hasText: 'WMQA19 Review' }).first();
        await expect(reviewLink).toHaveAttribute('href', new RegExp(`/read/${ids[1]}$`));
        await reviewLink.click();

        await expect(page.locator('#wm-content > article > h1')).toHaveText('WMQA19 Review');
        await expect(page.getByRole('heading', { name: 'WMQA19 Review', exact: true })).toHaveCount(1);
        await expect(page.locator('#wm-breadcrumbs')).toContainText('WMQA19 Atlas');

        const scheduleLink = page.locator('.wm-doc-body a', { hasText: 'WMQA19 Schedule' }).first();
        await expect(scheduleLink).toHaveAttribute('href', new RegExp(`/read/${ids[2]}$`));
        await scheduleLink.click();

        await expect(page.locator('#wm-content > article > h1')).toHaveText('WMQA19 Schedule');
        await expect(page.getByRole('heading', { name: 'WMQA19 Schedule', exact: true })).toHaveCount(1);
        await expect(page.locator('#wm-breadcrumbs')).toContainText('WMQA19 Atlas');
        await expect(page.locator('#wm-breadcrumbs')).toContainText('WMQA19 Review');

        const imgUrl = await page.locator('.wm-doc-body img').first().getAttribute('src');
        const pdfUrl = await page.locator('.wm-doc-body a').first().getAttribute('href');
        const imgRes = await page.request.get(imgUrl);
        const pdfRes = await page.request.get(pdfUrl);
        expect(imgRes.ok()).toBe(true);
        expect(pdfRes.ok()).toBe(true);
        expect((await imgRes.body()).equals(PNG_BYTES)).toBe(true);
        expect((await pdfRes.body()).equals(PDF_BYTES)).toBe(true);

        await page.locator('#wm-breadcrumbs').getByRole('button', { name: 'WMQA19 Atlas' }).click();
        await page.locator('.wm-doc-body a', { hasText: 'Atlas Tasks' }).first().click();
        await expect(page.locator('#wm-content .wm-database h1')).toHaveText('Atlas Tasks');
        await expect(page.locator('#wm-content')).toContainText('Check permissions');
        await expect(page.locator('#wm-content')).toContainText('Verify links');

    });
    await test.step('Open the Verify links record, follow its rewritten link to Instructions, and verify Checklist nests under Instructions.', async () => {
        await page.locator('#wm-content').getByRole('button', { name: 'Verify links' }).first().click();
        await expect(page.locator('#wm-content > article > h1')).toHaveText('Verify links');
        const instructionsLink = page.locator('.wm-doc-body a', { hasText: 'Instructions' }).first();
        await expect(instructionsLink).toHaveAttribute('href', new RegExp(`/read/${ids[3]}$`));
        await instructionsLink.click();

        await expect(page.locator('#wm-content > article > h1')).toHaveText('Instructions');
        await expect(page.getByRole('heading', { name: 'Instructions', exact: true })).toHaveCount(1);
        await expect(page.locator('.wm-doc-body')).toContainText('Confirm every internal link opens in the workspace.');
        await expect(page.locator('#wm-content').getByRole('menuitem', { name: 'Checklist' })).toBeVisible();
        await page.locator('#wm-content').getByRole('menuitem', { name: 'Checklist' }).click();
        await expect(page.locator('#wm-content > article > h1')).toHaveText('Checklist');
        await expect(page.locator('#wm-breadcrumbs')).toContainText('Instructions');
    });
});

test('#70 preserves same-name sibling pages, reports ambiguous folders, and enforces import permissions', async ({
    page,
    site,
}) => {
    const zipBuffer = buildZip([
        {
            path: 'Notes 11111111111111111111111111111111.md',
            content:
                '# Notes\n\nAlpha notes.\n\n[Alpha Child](Notes/Alpha%20Child%2044444444444444444444444444444444.md)\n',
        },
        {
            path: 'Notes 22222222222222222222222222222222.md',
            content: '# Notes\n\nBeta notes.\n',
        },
        {
            path: 'Notes/Alpha Child 44444444444444444444444444444444.md',
            content: '# Alpha Child\n\nBelongs to Alpha.\n',
        },
        {
            path: 'Notes/Ambiguous Child 55555555555555555555555555555555.md',
            content: '# Ambiguous Child\n\nUnlinked child in shared folder name.\n',
        },
        {
            path: 'Index 33333333333333333333333333333333.md',
            content: [
                '# Index',
                '',
                '- [Alpha](Notes%2011111111111111111111111111111111.md)',
                '- [Beta](Notes%2022222222222222222222222222222222.md)',
                '- [Docs](https://wordpress.org/documentation/)',
            ].join('\n'),
        },
    ]);

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'same-name.zip',
        mimeType: 'application/zip',
        buffer: zipBuffer,
    });

    await expect(dialog.getByText('5 pages · 0 databases · 0 attachments')).toBeVisible();
    await expect(dialog).toContainText('Notes/Ambiguous Child 55555555555555555555555555555555.md');

    const [importResp] = await Promise.all([
        page.waitForResponse((r) => decodeURIComponent(r.url()).includes('/transfer/import')),
        dialog.getByRole('button', { name: 'Import', exact: true }).click(),
    ]);
    expect(importResp.ok()).toBe(true);
    const imported = await importResp.json();
    expect(imported.pages).toHaveLength(5);
    expect(imported.warnings.map((w) => w.code)).toEqual(['ambiguous_parent']);

    const byPath = Object.fromEntries(imported.pages.map((p) => [p.path, p]));
    const alphaId = byPath['Notes 11111111111111111111111111111111.md'].id;
    const betaId = byPath['Notes 22222222222222222222222222222222.md'].id;
    const alphaChildId = byPath['Notes/Alpha Child 44444444444444444444444444444444.md'].id;
    const ambiguousChildId = byPath['Notes/Ambiguous Child 55555555555555555555555555555555.md'].id;
    const indexId = byPath['Index 33333333333333333333333333333333.md'].id;
    expect(alphaId).not.toBe(betaId);

    const [alphaChildDoc, ambiguousChildDoc] = await Promise.all([
        site.api('GET', `/wp/v2/pages/${alphaChildId}?context=edit`),
        site.api('GET', `/wp/v2/pages/${ambiguousChildId}?context=edit`),
    ]);
    expect(alphaChildDoc.parent).toBe(alphaId);
    expect(ambiguousChildDoc.parent).toBe(0);

    await site.open(page, `read/${indexId}`);
    await expect(page.locator('.wm-doc-body a', { hasText: 'Alpha' })).toHaveAttribute('href', new RegExp(`/read/${alphaId}$`));
    await expect(page.locator('.wm-doc-body a', { hasText: 'Beta' })).toHaveAttribute('href', new RegExp(`/read/${betaId}$`));
    await expect(page.locator('.wm-doc-body a', { hasText: 'Docs' })).toHaveAttribute('href', 'https://wordpress.org/documentation/');

    let readerPage;
    await test.step('Read-only subscriber sees no Import control and is rejected by the REST importer endpoints.', async () => {
        readerPage = await site.login('reader');
        await site.open(readerPage);
        await expect((await openAccountMenu(readerPage)).getByRole('menuitem', { name: 'Import', exact: true })).toHaveCount(0);

        const readerStatus = await readerPage.evaluate(async (bytes) => {
            const results = {};
            for (const action of ['preview', 'import']) {
                const body = new FormData();
                body.append('file', new File([new Uint8Array(bytes)], 'same-name.zip', { type: 'application/zip' }));
                try {
                    await wp.apiFetch({ path: '/wp-mem/v1/transfer/' + action, method: 'POST', body });
                    results[action] = 200;
                } catch (err) {
                    results[action] = err?.data?.status ?? 0;
                }
            }
            return results;
        }, Array.from(zipBuffer));
        expect(readerStatus).toEqual({ preview: 403, import: 403 });

    });
    await test.step('Malformed ZIP fails with 400 and importing under a trashed parent fails with 403.', async () => {
        const trashedId = await site.createPage('Trashed Destination', '<!-- wp:paragraph --><p>Temp</p><!-- /wp:paragraph -->');
        await site.post(`/wp-mem/v1/transfer/trash/${trashedId}`, {});

        const boundaryStatus = await page.evaluate(
            async ({ validBytes, parentId }) => {
                const out = {};
                const badBody = new FormData();
                badBody.append('file', new File([new TextEncoder().encode('not-a-zip')], 'broken.zip', { type: 'application/zip' }));
                try {
                    await wp.apiFetch({ path: '/wp-mem/v1/transfer/preview', method: 'POST', body: badBody });
                    out.badZip = 200;
                } catch (err) {
                    out.badZip = err?.data?.status ?? 0;
                }

                const trashBody = new FormData();
                trashBody.append('file', new File([new Uint8Array(validBytes)], 'same-name.zip', { type: 'application/zip' }));
                trashBody.append('parentId', String(parentId));
                try {
                    await wp.apiFetch({ path: '/wp-mem/v1/transfer/import', method: 'POST', body: trashBody });
                    out.trashedParent = 200;
                } catch (err) {
                    out.trashedParent = err?.data?.status ?? 0;
                }
                return out;
            },
            { validBytes: Array.from(zipBuffer), parentId: trashedId }
        );
        expect(boundaryStatus).toEqual({ badZip: 400, trashedParent: 403 });
    });
});

test('#71 imports a Markdown file with headings, lists, and safe links into an editable document', async ({
    page,
    site,
}) => {
    const markdown = [
        '# Release Notes',
        '',
        '## Highlights',
        '',
        'Built **fast** and *portable* imports with `wp-mem`.',
        '',
        'Read [WordPress Docs](https://wordpress.org/documentation/) and avoid [Unsafe action](javascript:alert(1)).',
        '',
        '- First milestone',
        '- Second milestone',
    ].join('\n');

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'release-notes.md',
        mimeType: 'text/markdown',
        buffer: Buffer.from(markdown, 'utf8'),
    });

    const titleInput = dialog.getByLabel('Title');
    await expect(titleInput).toHaveValue('Release Notes');
    await expect(dialog.locator('h2', { hasText: 'Highlights' })).toBeVisible();
    await expect(dialog.locator('a[href="https://wordpress.org/documentation/"]')).toHaveText('WordPress Docs');
    await expect(dialog.locator('a[href^="javascript:"]')).toHaveCount(0);

    await titleInput.fill('Q4 Release Notes');
    await dialog.getByRole('button', { name: 'Import', exact: true }).click();

    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await complete.getByRole('button', { name: 'Q4 Release Notes' }).click();

    await expect(page.locator('#wm-content > article > h1')).toHaveText('Q4 Release Notes');
    await expect(page.locator('.wm-doc-body h2')).toHaveText('Highlights');
    await expect(page.locator('.wm-doc-body strong')).toHaveText('fast');
    await expect(page.locator('.wm-doc-body em')).toHaveText('portable');
    await expect(page.locator('.wm-doc-body code')).toHaveText('wp-mem');
    await expect(page.locator('.wm-doc-body li')).toHaveText(['First milestone', 'Second milestone']);
    await expect(page.locator('.wm-doc-body a[href="https://wordpress.org/documentation/"]')).toHaveText(
        'WordPress Docs'
    );
    await expect(page.locator('.wm-doc-body')).toContainText('Unsafe action');
    await expect(page.locator('.wm-doc-body a[href^="javascript:"]')).toHaveCount(0);

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#wm-content > article > h1')).toHaveText('Q4 Release Notes');

    const match = /#\/read\/(\d+)/.exec(page.url());
    expect(match).not.toBeNull();
    const canvas = await site.editor(page, Number(match[1]));
    await expect(canvas.locator('h2', { hasText: 'Highlights' })).toBeVisible();
    await expect(canvas.getByText('First milestone')).toBeVisible();
});

test('#71 imports a plain-text file preserving literal characters and rejects unsupported or binary files', async ({
    page,
    site,
}) => {
    await site.open(page);
    const dialog = await openImportDialog(page);
    const submitButton = dialog.getByRole('button', { name: 'Import', exact: true });

    await chooseFile(page, dialog, {
        name: 'payload.exe',
        mimeType: 'application/octet-stream',
        buffer: Buffer.from('MZfake'),
    });
    await expect(dialog).toContainText('Choose a Markdown, text, CSV or Notion ZIP file.');
    await expect(submitButton).toBeDisabled();

    await chooseFile(page, dialog, {
        name: 'binary.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from([0x41, 0x00, 0x42, 0x43]),
    });
    await expect(dialog).toContainText('Binary content cannot be imported as text.');
    await expect(submitButton).toBeDisabled();

    const plainText = [
        '# Not a heading',
        'Line two with <b>literal tags</b>.',
        '',
        'Compare 5 < 10 & 20 > 15 cleanly.',
    ].join('\n');

    await chooseFile(page, dialog, {
        name: 'standup_notes.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from(plainText, 'utf8'),
    });

    await expect(dialog.getByLabel('Title')).toHaveValue('standup notes');
    await expect(dialog).toContainText('# Not a heading');
    await expect(dialog).toContainText('<b>literal tags</b>');
    await expect(dialog.locator('b')).toHaveCount(0);
    await expect(submitButton).toBeEnabled();

    await submitButton.click();
    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await complete.getByRole('button', { name: 'standup notes' }).click();

    await expect(page.locator('#wm-content h1')).toHaveText('standup notes');
    await expect(page.locator('.wm-doc-body')).toContainText('# Not a heading');
    await expect(page.locator('.wm-doc-body')).toContainText('<b>literal tags</b>');
    await expect(page.locator('.wm-doc-body')).toContainText('Compare 5 < 10 & 20 > 15 cleanly.');
    await expect(page.locator('.wm-doc-body b')).toHaveCount(0);

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('.wm-doc-body')).toContainText('<b>literal tags</b>');
});

test('#71 imports mixed Markdown with snake_case, formatted links, nested lists, tasks, tables, and warnings, survives Gutenberg edit, and matches REST and MCP imports', async ({
    page,
    site,
}) => {
    const markdown = [
        '# Mixed QA Spec',
        '',
        'Keep snake_case_identifier and foo__bar__baz intact with [**Bold Link**](https://example.org/spec), ***bold italic***, and ~~old~~.',
        '',
        '- Parent item',
        '  - Nested child item',
        '    1. Deep ordered child',
        '',
        '- [ ] Unchecked follow-up',
        '- [x] Completed **task** item',
        '',
        '| Name | Rule |',
        '| :--- | ---: |',
        '| Alpha | a \\| b |',
        '',
        '<div class="raw">Literal HTML</div>',
    ].join('\n');

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'mixed-qa-spec.md',
        mimeType: 'text/markdown',
        buffer: Buffer.from(markdown, 'utf8'),
    });

    await expect(dialog.getByLabel('Title')).toHaveValue('Mixed QA Spec');
    await expect(dialog).toContainText('snake_case_identifier');
    await expect(dialog.locator('a[href="https://example.org/spec"] strong')).toHaveText('Bold Link');
    await expect(dialog.locator('table')).toContainText('a | b');
    await expect(dialog.locator('input[type="checkbox"]')).toHaveCount(2);
    await expect(dialog).toContainText('Preserved raw HTML as literal text.');

    await dialog.getByRole('button', { name: 'Import', exact: true }).click();
    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await expect(complete).toContainText('Preserved raw HTML as literal text.');
    await complete.getByRole('button', { name: 'Mixed QA Spec' }).click();

    await expect(page.locator('#wm-content > article > h1')).toHaveText('Mixed QA Spec');
    await expect(page.locator('.wm-doc-body')).toContainText('snake_case_identifier');
    await expect(page.locator('.wm-doc-body em', { hasText: 'case' })).toHaveCount(0);
    await expect(page.locator('.wm-doc-body a[href="https://example.org/spec"] strong')).toHaveText('Bold Link');
    await expect(page.locator('.wm-doc-body s')).toHaveText('old');
    await expect(page.locator('.wm-doc-body ul > li > ul > li')).toContainText('Nested child item');
    await expect(page.locator('.wm-doc-body ul > li > ul > li > ol > li')).toHaveText('Deep ordered child');
    await expect(page.locator('.wm-doc-body .wp-mem-checklist input[type="checkbox"]')).toHaveCount(2);
    await expect(page.locator('.wm-doc-body .wp-mem-checklist input[type="checkbox"]').nth(0)).not.toBeChecked();
    await expect(page.locator('.wm-doc-body .wp-mem-checklist input[type="checkbox"]').nth(1)).toBeChecked();
    await expect(page.locator('.wm-doc-body table td')).toContainText(['Alpha', 'a | b']);

    const match = /#\/read\/(\d+)/.exec(page.url());
    expect(match).not.toBeNull();
    const uiPageId = Number(match[1]);

    await test.step('Compare block tree against authorized REST and Abilities/MCP imports of the same Markdown.', async () => {
        const restImported = await site.post('/wp-mem/v1/transfer/import', {
            filename: 'mixed-qa-spec.md',
            content: markdown,
        });
        const mcpImported = await site.post('/wp-abilities/v1/abilities/wp-mem/import-content/run', {
            input: { filename: 'mixed-qa-spec.md', content: markdown },
        });
        const [uiBlocks, restBlocks, mcpBlocks] = await Promise.all([
            site.api('GET', `/wp-abilities/v1/abilities/wp-mem/get-document-blocks/run`, {
                'input[pageId]': String(uiPageId),
            }),
            site.api('GET', `/wp-abilities/v1/abilities/wp-mem/get-document-blocks/run`, {
                'input[pageId]': String(restImported.page.id),
            }),
            site.api('GET', `/wp-abilities/v1/abilities/wp-mem/get-document-blocks/run`, {
                'input[pageId]': String(mcpImported.page.id),
            }),
        ]);
        const stripBlockIds = (blocks) =>
            blocks.map((b) => ({
                blockName: b.blockName,
                text: b.text,
                innerHtml: b.innerHtml,
                attrs: b.attrs,
                innerBlocks: stripBlockIds(b.innerBlocks || []),
            }));
        expect(stripBlockIds(uiBlocks.blocks)).toEqual(stripBlockIds(restBlocks.blocks));
        expect(stripBlockIds(uiBlocks.blocks)).toEqual(stripBlockIds(mcpBlocks.blocks));

    });
    let canvas;
    let readerPage;
    await test.step('Open in Gutenberg, verify zero block validation warnings, edit, save, and reopen.', async () => {
        canvas = await site.editor(page, uiPageId);
        await expect(canvas.locator('.block-editor-warning')).toHaveCount(0);
        await expect(canvas.locator('table')).toContainText('a | b');
        await expect(canvas.locator('a strong', { hasText: 'Bold Link' })).toBeVisible();
        await canvas.getByText('snake_case_identifier').click();
        await page.keyboard.press('End');
        await page.keyboard.type(' edited_suffix');
        await saveEditor(page);

        const reopenedCanvas = await site.editor(page, uiPageId);
        await expect(reopenedCanvas.locator('.block-editor-warning')).toHaveCount(0);
        await expect(reopenedCanvas.locator('body')).toContainText('edited_suffix');
        await expect(reopenedCanvas.locator('table')).toContainText('a | b');

        readerPage = await site.login('reader');
        await site.open(readerPage);
        const pagesBefore = (await site.api('GET', '/wp/v2/pages', { status: 'any', per_page: 100 })).length;
        const deniedStatus = await readerPage.evaluate(async () => {
            try {
                await wp.apiFetch({
                    path: '/wp-mem/v1/transfer/import',
                    method: 'POST',
                    data: { filename: 'denied.md', content: '# Denied' },
                });
                return 200;
            } catch (err) {
                return err?.data?.status ?? 0;
            }
        });
        expect(deniedStatus).toBe(403);
        const pagesAfter = (await site.api('GET', '/wp/v2/pages', { status: 'any', per_page: 100 })).length;
        expect(pagesAfter).toBe(pagesBefore);
    });
});

test('#71 import preview strips protocol-relative and backslash links and images without remote requests (#551)', async ({
    page,
    site,
}) => {
    const evilRequests = [];
    page.on('request', (req) => {
        if (req.url().includes('evil.example')) evilRequests.push(req.url());
    });

    const markdown = [
        '# Import Preview Safety 551',
        '',
        'Open [Payroll](//evil.example) or [Backslash](/\\evil.example/phish) or [Safe Path](/docs/guide) or [Safe Docs](https://wordpress.org/documentation/).',
        '',
        '![RemoteImg](//evil.example/x.png)',
        '',
        'Inline ![BackslashImg](/\\evil.example/y.png)',
    ].join('\n');

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'preview-safety-551.md',
        mimeType: 'text/markdown',
        buffer: Buffer.from(markdown, 'utf8'),
    });

    await expect(dialog).toContainText('Payroll');
    await expect(dialog).toContainText('Backslash');
    await expect(dialog).toContainText('RemoteImg');
    await expect(dialog).toContainText('BackslashImg');
    await expect(dialog.locator('a[href*="evil.example"]')).toHaveCount(0);
    await expect(dialog.locator('img[src*="evil.example"]')).toHaveCount(0);
    await expect(dialog.locator('a', { hasText: 'Safe Path' })).toHaveAttribute('href', '/docs/guide');
    await expect(dialog.locator('a', { hasText: 'Safe Docs' })).toHaveAttribute('href', 'https://wordpress.org/documentation/');
    await expect(dialog.locator('a', { hasText: 'Safe Docs' })).toHaveAttribute('rel', 'noopener noreferrer');
    await expect(dialog).toContainText('Removed an unsupported');

    // Client-side defense-in-depth: even if previewHtml ever contained raw protocol-relative or backslash
    // links/images, sanitizePreviewFragment strips them before mounting and triggers zero remote requests.
    await page.route(
        (url) => decodeURIComponent(url.toString()).includes('/wp-mem/v1/transfer/preview'),
        async (route) => {
            const response = await route.fetch();
            const json = await response.json();
            json.previewHtml = '<p><a href="//evil.example">RawProto</a> <a href="/\\evil.example/phish">RawSlash</a> <img src="//evil.example/raw.png" alt="RawImg" /> <img src="/\\evil.example/raw2.png" alt="RawImg2" /> <a href="/docs/clean">RawSafe</a></p>';
            await route.fulfill({ response, json });
        },
        { times: 1 }
    );
    await chooseFile(page, dialog, {
        name: 'preview-client-551.md',
        mimeType: 'text/markdown',
        buffer: Buffer.from('# Client Defense\n\nTrigger preview.', 'utf8'),
    });
    await expect(dialog).toContainText('RawProto');
    await expect(dialog).toContainText('RawSlash');
    await expect(dialog.locator('a[href*="evil.example"]')).toHaveCount(0);
    await expect(dialog.locator('a', { hasText: 'RawProto' })).not.toHaveAttribute('href', /.+/);
    await expect(dialog.locator('a', { hasText: 'RawProto' })).not.toHaveAttribute('target', /.+/);
    await expect(dialog.locator('a', { hasText: 'RawSlash' })).not.toHaveAttribute('href', /.+/);
    await expect(dialog.locator('img[src*="evil.example"]')).toHaveCount(0);
    await expect(dialog.locator('img[alt="RawImg"]')).not.toHaveAttribute('src', /.+/);
    await expect(dialog.locator('img[alt="RawImg2"]')).not.toHaveAttribute('src', /.+/);
    await expect(dialog.locator('a', { hasText: 'RawSafe' })).toHaveAttribute('href', '/docs/clean');
    expect(evilRequests).toEqual([]);

    // Permission boundary: read-only subscriber cannot preview Markdown imports.
    const readerPage = await site.login('reader');
    await site.open(readerPage);
    const previewDenied = await readerPage.evaluate(async (md) => {
        try {
            await wp.apiFetch({
                path: '/wp-mem/v1/transfer/preview',
                method: 'POST',
                data: { filename: 'denied-551.md', content: md },
            });
            return 200;
        } catch (err) {
            return err?.data?.status ?? 0;
        }
    }, markdown);
    expect(previewDenied).toBe(403);
});

test('#72 previews a CSV file with inferred column types, lets the user override a type, and creates a database', async ({
    page,
    site,
}) => {
    const csv = [
        'Task,Points,Due Date,Shipped,Code',
        '"Fix, login",5,2026-05-01,true,001',
        '"Say ""hello""",8,2026-05-15,false,002',
        'Ship docs,3,2026-06-01,yes,003',
    ].join('\n');

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'sprint_tracker.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(csv, 'utf8'),
    });

    await expect(dialog.getByText('3 rows')).toBeVisible();
    await expect(dialog.getByLabel('Task')).toHaveValue('text');
    await expect(dialog.getByLabel('Points')).toHaveValue('number');
    await expect(dialog.getByLabel('Due Date')).toHaveValue('date');
    await expect(dialog.getByLabel('Shipped')).toHaveValue('boolean');
    await expect(dialog.getByLabel('Code')).toHaveValue('number');

    // Override inferred number type to text so leading zeros stay intact.
    await dialog.getByLabel('Code').selectOption('text');
    await dialog.getByLabel('Title').fill('Sprint Tracker');
    await dialog.getByRole('button', { name: 'Import', exact: true }).click();

    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await expect(complete.getByText('3 imported · 0 rejected')).toBeVisible();
    await complete.getByRole('button', { name: 'Sprint Tracker' }).click();

    await expect(page.locator('#wm-content h1')).toHaveText('Sprint Tracker');
    await expect(page.locator('#wm-content')).toContainText('Fix, login');
    await expect(page.locator('#wm-content')).toContainText('Say "hello"');
    await expect(page.locator('#wm-content')).toContainText('Ship docs');
    await expect(page.locator('#wm-content')).toContainText('001');

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#wm-content h1')).toHaveText('Sprint Tracker');
    await expect(page.locator('#wm-content')).toContainText('Fix, login');
    await expect(page.locator('#wm-content')).toContainText('001');
});

test('#72 flags invalid CSV cells when column types change and reports rejected rows on import', async ({
    page,
    site,
}) => {
    const csv = [
        'Item,Amount,Target Date,Approved',
        'Hosting,120,2026-06-01,true',
        'Domain,not-a-number,2026-06-15,false',
        'CDN,45.5,2026-07-01,yes',
    ].join('\n');

    await site.open(page);
    const dialog = await openImportDialog(page);
    await chooseFile(page, dialog, {
        name: 'budget_items.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(csv, 'utf8'),
    });

    await expect(dialog.getByText('3 rows')).toBeVisible();
    await expect(dialog.getByLabel('Amount')).toHaveValue('text');

    await dialog.getByLabel('Amount').selectOption('number');
    await expect(dialog).toContainText('Row 3 · Amount Value is not a valid number.');

    await dialog.getByRole('button', { name: 'Import', exact: true }).click();
    const complete = page.getByRole('dialog', { name: 'Import complete' });
    await expect(complete).toBeVisible();
    await expect(complete.getByText('2 imported · 1 rejected')).toBeVisible();
    await expect(complete).toContainText('Row 3 · Amount Value is not a valid number.');

    await complete.getByRole('button', { name: 'budget items' }).click();
    await expect(page.locator('#wm-content h1')).toHaveText('budget items');
    await expect(page.locator('#wm-content')).toContainText('Hosting');
    await expect(page.locator('#wm-content')).toContainText('CDN');
    await expect(page.locator('#wm-content')).not.toContainText('Domain');
});

test('#72 preserves literal text, quoted newlines, unambiguous numeric first column on CSV round-trip, and reports total and preservation warnings', async ({
    page,
    site,
}) => {
    let dialog;
    await test.step('Preview >10 invalid rows + value preservation warnings before import.', async () => {
        const warnRows = [
            'Code,Item,Flag',
            '001,Alpha,yes',
            '1.50,Beta,no',
        ];
        for (let i = 1; i <= 12; i++) {
            warnRows.push(`bad-${i},Broken ${i},true`);
        }

        await site.open(page);
        dialog = await openImportDialog(page);
        await chooseFile(page, dialog, {
            name: 'many_warnings.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(warnRows.join('\n'), 'utf8'),
        });

        await dialog.getByLabel('Code').selectOption('number');
        await expect(dialog).toContainText('12 conversion warnings (showing first 10; 2 more omitted)');
        await expect(dialog).toContainText('value preservation notes');
        await expect(dialog).toContainText('001');
        await dialog.getByRole('button', { name: 'Show all 12' }).click();
        await expect(dialog).toContainText('Row 15 · Code');

    });
    let roundtripCsv;
    let complete;
    await test.step('Import a CSV with numeric first column Code + quoted newlines, literal <tag>, quotes, &, Unicode.', async () => {
        roundtripCsv = [
            'Code,Notes,Flag',
            '101,"Line 1\n<v1> & ""quoted""\n日本語",true',
            '202,"Plain <b>tag</b>, ok",false',
        ].join('\n');

        await chooseFile(page, dialog, {
            name: 'numeric_first.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(roundtripCsv, 'utf8'),
        });

        await expect(dialog.getByLabel('Code')).toHaveValue('number');
        await dialog.getByLabel('Title').fill('Numeric Code Roundtrip');
        await dialog.getByRole('button', { name: 'Import', exact: true }).click();

        complete = page.getByRole('dialog', { name: 'Import complete' });
        await expect(complete).toBeVisible();
        await expect(complete.getByText('2 imported · 0 rejected')).toBeVisible();
        await complete.getByRole('button', { name: 'Numeric Code Roundtrip' }).click();

        await expect(page.locator('#wm-content h1')).toHaveText('Numeric Code Roundtrip');
    });
    await test.step('Code column appears once (not duplicated) in the table UI and in the downloaded CSV.', async () => {
        await expect(page.locator('#wm-content')).toContainText('<v1> & "quoted"');
        await expect(page.locator('#wm-content')).toContainText('<b>tag</b>');

        await page.getByRole('button', { name: 'Export', exact: true }).click();
        const exported = await captureDownload(page, () =>
            page.getByRole('menuitem', { name: 'Export database CSV' }).click()
        );
        expect(exported.filename).toBe('numeric-code-roundtrip.csv');

        const sourceRows = parseCsvRfc4180(roundtripCsv);
        const exportedRows = parseCsvRfc4180(exported.content);
        expect(exportedRows[0]).toEqual(sourceRows[0]);
        expect(new Set(exportedRows[0]).size).toBe(exportedRows[0].length);
        const sortByCode = (rows) => rows.slice(1).sort((a, b) => Number(a[0]) - Number(b[0]));
        expect(sortByCode(exportedRows)).toEqual(sortByCode(sourceRows));
    });
});

test('#73 exports an individual page as Markdown and standalone HTML without leaking other pages', async ({
    page,
    site,
}) => {
    const content = [
        '<!-- wp:heading --><h2>Goals</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Design a <strong>reliable</strong> workflow based on <a href="https://example.org/rfc">RFC 42</a>.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul><li>Fast</li><li>Portable</li></ul><!-- /wp:list -->',
        '<!-- wp:quote --><blockquote class="wp-block-quote"><p>Keep it simple.</p></blockquote><!-- /wp:quote -->',
    ].join('\n\n');

    const pageId = await site.createPage('Architecture Overview', content);
    await site.createPage('Private Budget Secret', '<!-- wp:paragraph --><p>Unrelated secret content</p><!-- /wp:paragraph -->');

    await site.open(page, `read/${pageId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Architecture Overview');

    await page.getByRole('button', { name: 'Export and history' }).click();
    const md = await captureDownload(page, () => page.getByRole('menuitem', { name: 'Export Markdown' }).click());
    expect(md.filename).toBe('architecture-overview.md');
    expect(md.content).toContain('# Architecture Overview');
    expect(md.content).toContain('## Goals');
    expect(md.content).toContain('**reliable**');
    expect(md.content).toContain('[RFC 42](https://example.org/rfc)');
    expect(md.content).toContain('- Fast');
    expect(md.content).toContain('- Portable');
    expect(md.content).toContain('> Keep it simple.');
    expect(md.content).not.toContain('Unrelated secret content');

    await page.getByRole('button', { name: 'Export and history' }).click();
    const html = await captureDownload(page, () => page.getByRole('menuitem', { name: 'Export HTML' }).click());
    expect(html.filename).toBe('architecture-overview.html');
    expect(html.content).toContain('<!DOCTYPE html>');
    expect(html.content).toContain('<title>Architecture Overview</title>');
    expect(html.content).toContain('<h1>Architecture Overview</h1>');
    expect(html.content).toMatch(/<h2\b[^>]*>Goals<\/h2>/);
    expect(html.content).toContain('<strong>reliable</strong>');
    expect(html.content).toContain('href="https://example.org/rfc"');
    expect(html.content).toContain('<li>Fast</li>');
    expect(html.content).not.toContain('<script');
    expect(html.content).not.toContain('Unrelated secret content');
});

test('#73 allows a read-only subscriber to export a published page while blocking private page access', async ({
    site,
}) => {
    const publicId = await site.createPage(
        'Public Guide',
        '<!-- wp:paragraph --><p>Visible to all readers.</p><!-- /wp:paragraph -->'
    );
    const privateId = await site.createPage(
        'Executive Memo',
        '<!-- wp:paragraph --><p>Confidential strategy.</p><!-- /wp:paragraph -->',
        { status: 'private' }
    );

    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${publicId}`);
    await expect(readerPage.locator('#wm-content h1')).toHaveText('Public Guide');

    await readerPage.getByRole('button', { name: 'Export and history' }).click();
    await expect(readerPage.getByRole('menuitem', { name: 'Export Markdown' })).toBeVisible();
    await expect(readerPage.getByRole('menuitem', { name: 'Export HTML' })).toBeVisible();
    await expect(readerPage.getByRole('menuitem', { name: 'Version history' })).toHaveCount(0);
    await expect(readerPage.getByRole('menuitem', { name: 'Move to trash' })).toHaveCount(0);

    const md = await captureDownload(readerPage, () =>
        readerPage.getByRole('menuitem', { name: 'Export Markdown' }).click()
    );
    expect(md.filename).toBe('public-guide.md');
    expect(md.content).toContain('# Public Guide');
    expect(md.content).toContain('Visible to all readers.');

    await site.open(readerPage, `read/${privateId}`);
    await expect(readerPage.locator('#wm-content')).not.toContainText('Confidential strategy.');
    await expect(readerPage.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(readerPage.getByRole('button', { name: 'Export and history' })).toHaveCount(0);
});

test('#73 exports a private page with nested lists, GFM table, and checklist without Private prefix and round-trips Markdown reimport', async ({
    page,
    site,
}) => {
    const sourceMd = [
        '# Private Spec',
        '',
        '- Parent bullet',
        '  - Child bullet',
        '    1. Ordered subitem',
        '- \\[x] A literal marker',
        '',
        '- [ ] Pending item',
        '- [x] Done **item**',
        '',
        '| Field | Value |',
        '| :--- | ---: |',
        '| PipeCell | left \\| right |',
    ].join('\n');

    const imported = await site.post('/wp-mem/v1/transfer/import', {
        filename: 'private-spec.md',
        content: sourceMd,
        status: 'private',
    });
    const pageId = imported.page.id;

    await site.open(page, `read/${pageId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Private Spec');

    await page.getByRole('button', { name: 'Export and history' }).click();
    const md = await captureDownload(page, () => page.getByRole('menuitem', { name: 'Export Markdown' }).click());
    expect(md.filename).toBe('private-spec.md');
    expect(md.content).not.toContain('Private:');
    expect(md.content.startsWith('# Private Spec\n')).toBe(true);
    expect(md.content).toContain('- Parent bullet\n  - Child bullet\n    1. Ordered subitem');
    expect(md.content).toContain('- \\[x] A literal marker');
    expect(md.content).toContain('- [ ] Pending item\n- [x] Done **item**');
    expect(md.content).toContain('| Field | Value |');
    expect(md.content).toContain('| PipeCell | left \\| right |');

    await page.getByRole('button', { name: 'Export and history' }).click();
    const html = await captureDownload(page, () => page.getByRole('menuitem', { name: 'Export HTML' }).click());
    expect(html.filename).toBe('private-spec.html');
    expect(html.content).toContain('<title>Private Spec</title>');
    expect(html.content).not.toContain('Private:');

    const standalone = await page.context().newPage();
    try {
        await standalone.setContent(html.content);
        expect(await standalone.title()).toBe('Private Spec');
        await expect(standalone.locator('article > h1')).toHaveText('Private Spec');
        await expect(standalone.locator('ul > li > ul > li > ol > li')).toHaveText('Ordered subitem');
        await expect(standalone.locator('table td')).toContainText(['PipeCell', 'left | right']);
        const cbs = standalone.locator('input[type="checkbox"]');
        await expect(cbs).toHaveCount(2);
        await expect(cbs.nth(0)).toBeDisabled();
        await expect(cbs.nth(0)).not.toBeChecked();
        await expect(cbs.nth(1)).toBeDisabled();
        await expect(cbs.nth(1)).toBeChecked();
        await expect(standalone.locator('script')).toHaveCount(0);
    } finally {
        await standalone.close();
    }

    let dialog;
    await test.step('Reimport the downloaded Markdown in Chromium and confirm title, nested list, table, and checklist states survive.', async () => {
        dialog = await openImportDialog(page);
        await chooseFile(page, dialog, {
            name: md.filename,
            mimeType: 'text/markdown',
            buffer: Buffer.from(md.content, 'utf8'),
        });
        await expect(dialog.getByLabel('Title')).toHaveValue('Private Spec');
        await dialog.getByRole('button', { name: 'Import', exact: true }).click();
        const complete = page.getByRole('dialog', { name: 'Import complete' });
        await expect(complete).toBeVisible();
        await complete.getByRole('button', { name: 'Private Spec' }).click();

        await expect(page.locator('#wm-content > article > h1')).toHaveText('Private Spec');
        await expect(page.locator('.wm-doc-body ul > li > ul > li')).toContainText('Child bullet');
        await expect(page.locator('.wm-doc-body ul.wp-block-list > li').filter({ hasText: '[x] A literal marker' })).toHaveCount(1);
        await expect(page.locator('.wm-doc-body table td')).toContainText(['PipeCell', 'left | right']);
        await expect(page.locator('.wm-doc-body .wp-mem-checklist input[type="checkbox"]').nth(0)).not.toBeChecked();
        await expect(page.locator('.wm-doc-body .wp-mem-checklist input[type="checkbox"]').nth(1)).toBeChecked();
    });
});

test('#74 exports an entire database as RFC 4180 CSV with human-readable headers and typed values', async ({
    page,
    site,
}) => {
    const created = await site.post('/wp-mem/v1/databases', {
        title: 'Release Tracker',
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['Open', 'Done'] },
            { id: 'points', name: 'Story Points', type: 'number' },
            { id: 'notes', name: 'Notes', type: 'text' },
            { id: 'shipped', name: 'Shipped', type: 'boolean' },
        ],
    });
    const dbId = created.database.id;

    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Alpha, Core',
        fields: { status: 'Done', points: 8, notes: 'Check "quotes" & commas, ok', shipped: true },
    });
    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Beta Polish',
        fields: { status: 'Open', points: 3, notes: 'Ready next sprint', shipped: false },
    });

    await site.open(page, `database/${dbId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Tracker');
    await expect(page.locator('#wm-content')).toContainText('Alpha, Core');
    await expect(page.locator('#wm-content')).toContainText('Beta Polish');

    await page.getByRole('button', { name: 'Export', exact: true }).click();
    const csv = await captureDownload(page, () =>
        page.getByRole('menuitem', { name: 'Export database CSV' }).click()
    );

    expect(csv.filename).toBe('release-tracker.csv');
    const lines = csv.content.trim().split('\n');
    expect(lines[0]).toBe('Title,Status,Story Points,Notes,Shipped');
    expect(csv.content).toContain('"Alpha, Core",Done,8,"Check ""quotes"" & commas, ok",true');
    expect(csv.content).toContain('Beta Polish,Open,3,Ready next sprint,false');
});

test('#74 exports a filtered and sorted database view as CSV respecting visible columns', async ({
    page,
    site,
}) => {
    const created = await site.post('/wp-mem/v1/databases', {
        title: 'Bug Triage',
        fields: [
            { id: 'status', name: 'Status', type: 'status', options: ['Open', 'Closed'] },
            { id: 'severity', name: 'Severity', type: 'number' },
            { id: 'internal_note', name: 'Internal Note', type: 'text' },
        ],
    });
    const dbId = created.database.id;

    const viewRes = await site.post(`/wp-mem/v1/databases/${dbId}/views`, {
        name: 'Open Queue',
        layout: 'table',
        visibility: 'shared',
        visibleFields: ['status', 'severity'],
        sort: [{ field: 'severity', direction: 'desc' }],
    });
    const viewId = viewRes.view.id;

    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Minor glitch',
        fields: { status: 'Open', severity: 2, internal_note: 'Secret minor' },
    });
    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Critical crash',
        fields: { status: 'Open', severity: 5, internal_note: 'Secret critical' },
    });
    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Old typo',
        fields: { status: 'Closed', severity: 1, internal_note: 'Secret typo' },
    });
    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Resolved leak',
        fields: { status: 'Closed', severity: 4, internal_note: 'Secret leak' },
    });

    await site.open(page, `database/${dbId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Bug Triage');
    await page.getByLabel('Saved view').selectOption(viewId);
    await expect(page.locator('#wm-content')).toContainText('Critical crash');
    await expect(page.locator('#wm-content')).toContainText('Old typo');

    await page.getByRole('button', { name: /Advanced filters/ }).click();
    const filterDialog = page.getByRole('dialog', { name: 'Advanced filters' });
    await expect(filterDialog).toBeVisible();
    await filterDialog.getByRole('button', { name: 'Add filter' }).click();
    await filterDialog.getByLabel('Status').selectOption('Open');
    await filterDialog.getByRole('button', { name: 'Apply' }).click();

    await expect(page.locator('#wm-content')).toContainText('Critical crash');
    await expect(page.locator('#wm-content')).toContainText('Minor glitch');
    await expect(page.locator('#wm-content')).not.toContainText('Old typo');
    await expect(page.locator('#wm-content')).not.toContainText('Resolved leak');

    await page.getByRole('button', { name: 'Export', exact: true }).click();
    const csv = await captureDownload(page, () =>
        page.getByRole('menuitem', { name: 'Export filtered CSV' }).click()
    );

    expect(csv.filename).toBe('bug-triage-view.csv');
    const lines = csv.content.trim().split('\n');
    expect(lines).toEqual([
        'Title,Status,Severity',
        'Critical crash,Open,5',
        'Minor glitch,Open,2',
    ]);
    expect(csv.content).not.toContain('Internal Note');
    expect(csv.content).not.toContain('Secret');
});

test('#74 preserves multiline writes from UI, REST, and MCP and exports readable permission-filtered labels for person, relation, and tags', async ({
    page,
    site,
}) => {
    const targetDb = await site.post('/wp-mem/v1/databases', {
        title: 'Milestones',
        visibility: 'workspace',
        fields: [{ id: 'summary', name: 'Summary', type: 'text' }],
    });
    const targetDbId = targetDb.database.id;
    const pubMilestone = await site.post(`/wp-mem/v1/databases/${targetDbId}/records`, {
        title: 'Beta Launch',
        visibility: 'workspace',
    });
    const secretMilestone = await site.post(`/wp-mem/v1/databases/${targetDbId}/records`, {
        title: 'Secret Launch',
        visibility: 'private',
    });

    const created = await site.post('/wp-mem/v1/databases', {
        title: 'Team Deliverables',
        visibility: 'workspace',
        fields: [
            { id: 'owner', name: 'Owner', type: 'person' },
            { id: 'milestone', name: 'Milestone', type: 'relation', targetDb: targetDbId },
            { id: 'tags', name: 'Tags', type: 'tags', options: ['api', 'docs'] },
            { id: 'notes', name: 'Notes', type: 'text' },
        ],
    });
    const dbId = created.database.id;

    await test.step('Create a record in Chromium UI with a real multiline Notes value and literal angle-bracket text.', async () => {
        await site.open(page, `database/${dbId}`);
        await page.getByRole('button', { name: 'New record' }).click();
        const recDialog = page.getByRole('dialog', { name: 'New record' });
        await expect(recDialog).toBeVisible();
        await recDialog.getByLabel('Title').fill('UI Multiline Row');
        await recDialog.getByLabel('Notes').fill('UI line 1\nUI line 2 <v1> & "ok"');
        await recDialog.getByRole('button', { name: 'Create', exact: true }).click();
        await expect(recDialog).toBeHidden();
        await expect(page.locator('#wm-content')).toContainText('UI Multiline Row');

    });
    await test.step('Create a record via REST (with person, mixed accessible + secret relations, tags, multiline notes).', async () => {
        await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
            title: 'REST Typed Row',
            visibility: 'workspace',
            fields: {
                owner: 2,
                milestone: [pubMilestone.record.id, secretMilestone.record.id],
                tags: ['api', 'docs'],
                notes: 'REST line 1\nREST line 2',
            },
        });

    });
    let readerPage;
    await test.step('Create a record via Abilities/MCP and a private restricted record.', async () => {
        await site.post('/wp-abilities/v1/abilities/wp-mem/create-record/run', {
            input: {
                databaseId: dbId,
                title: 'MCP Typed Row',
                visibility: 'workspace',
                fields: {
                    owner: 1,
                    tags: ['docs'],
                    notes: 'MCP line 1\nMCP line 2',
                },
            },
        });
        await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
            title: 'Private Admin Row',
            visibility: 'private',
            fields: { notes: 'Restricted body' },
        });

        readerPage = await site.login('reader');
        await site.open(readerPage, `database/${dbId}`);
        await expect(readerPage.locator('#wm-content')).toContainText('UI Multiline Row');
        await expect(readerPage.locator('#wm-content')).not.toContainText('Private Admin Row');

        await readerPage.getByRole('button', { name: 'Export', exact: true }).click();
        const fullCsv = await captureDownload(readerPage, () =>
            readerPage.getByRole('menuitem', { name: 'Export database CSV' }).click()
        );
        expect(fullCsv.filename).toBe('team-deliverables.csv');
        expect(fullCsv.content).not.toContain('Private Admin Row');
        expect(fullCsv.content).not.toContain('Secret Launch');
        expect(fullCsv.content).not.toContain('["api"');

        const parsed = parseCsvRfc4180(fullCsv.content);
        expect(parsed[0]).toEqual(['Title', 'Owner', 'Milestone', 'Tags', 'Notes']);
        expect(new Set(parsed[0]).size).toBe(parsed[0].length);
        const byTitle = Object.fromEntries(parsed.slice(1).map((r) => [r[0], r]));
        expect(Object.keys(byTitle).sort()).toEqual(['MCP Typed Row', 'REST Typed Row', 'UI Multiline Row']);
        expect(byTitle['UI Multiline Row'][4]).toBe('UI line 1\nUI line 2 <v1> & "ok"');
        expect(byTitle['REST Typed Row'][1]).not.toMatch(/^\d+$/);
        expect(byTitle['REST Typed Row'][1]).not.toContain('@');
        expect(byTitle['REST Typed Row'][2]).toBe(`Beta Launch (#${pubMilestone.record.id})`);
        expect(byTitle['REST Typed Row'][3]).toBe('api, docs');
        expect(byTitle['REST Typed Row'][4]).toBe('REST line 1\nREST line 2');
        expect(byTitle['MCP Typed Row'][4]).toBe('MCP line 1\nMCP line 2');
    });
});

test('#75 moves a nested page to trash and restores it with its content and parent hierarchy intact', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage(
        'Engineering Handbook',
        '<!-- wp:paragraph --><p>Top-level handbook.</p><!-- /wp:paragraph -->'
    );
    const childId = await site.createPage(
        'Deployment Runbook',
        '<!-- wp:paragraph --><p>Run smoke checks before release.</p><!-- /wp:paragraph -->',
        { parent: parentId }
    );

    await site.open(page, `read/${childId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Deployment Runbook');
    await expect(page.locator('#wm-breadcrumbs')).toContainText('Engineering Handbook');
    await expect(page.locator('.wm-doc-body')).toContainText('Run smoke checks before release.');

    await page.getByRole('button', { name: 'Export and history' }).click();
    await page.getByRole('menuitem', { name: 'Move to trash' }).click();
    const confirmTrash = page.getByRole('dialog', { name: 'Move to trash?' });
    await expect(confirmTrash).toContainText('Deployment Runbook');
    await confirmTrash.getByRole('button', { name: 'Move to trash' }).click();

    await expect(page.locator('.wm-notifications')).toContainText('Moved to trash.');
    await expect(page.locator('#wm-tree')).not.toContainText('Deployment Runbook');

    await page.locator('#wm-sidebar button[data-wm-action="trash"]').click();
    const trashDialog = page.getByRole('dialog', { name: 'Trash' });
    await expect(trashDialog).toContainText('Retention in days · 30');
    await expect(trashDialog).toContainText('Deployment Runbook');
    await expect(trashDialog).toContainText('days left');

    await trashDialog.getByRole('button', { name: 'Restore' }).click();
    const confirmRestore = page.getByRole('dialog', { name: 'Restore page?' });
    await expect(confirmRestore).toContainText('Deployment Runbook');
    await confirmRestore.getByRole('button', { name: 'Restore' }).click();

    await expect(page.locator('#wm-content h1')).toHaveText('Deployment Runbook');
    await expect(page.locator('.wm-doc-body')).toContainText('Run smoke checks before release.');
    await expect(page.locator('#wm-breadcrumbs')).toContainText('Engineering Handbook');

    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#wm-content h1')).toHaveText('Deployment Runbook');
    await expect(page.locator('#wm-breadcrumbs')).toContainText('Engineering Handbook');

    await page.locator('#wm-sidebar button[data-wm-action="trash"]').click();
    await expect(page.getByRole('dialog', { name: 'Trash' })).toContainText('Trash is empty.');
});

test('#75 lets a non-admin editor trash and recover their page while hiding it from a subscriber', async ({
    site,
}) => {
    const pageId = await site.createPage(
        'Editor Field Notes',
        '<!-- wp:paragraph --><p>Field observations from testing.</p><!-- /wp:paragraph -->',
        { author: 2 }
    );

    const editorPage = await site.login('editor');
    await site.open(editorPage, `read/${pageId}`);
    await expect(editorPage.locator('#wm-content h1')).toHaveText('Editor Field Notes');

    await editorPage.getByRole('button', { name: 'Export and history' }).click();
    await editorPage.getByRole('menuitem', { name: 'Move to trash' }).click();
    await editorPage.getByRole('dialog', { name: 'Move to trash?' }).getByRole('button', { name: 'Move to trash' }).click();
    await expect(editorPage.locator('.wm-notifications')).toContainText('Moved to trash.');
    await expect(editorPage.locator('#wm-tree')).not.toContainText('Editor Field Notes');

    const readerPage = await site.login('reader');
    await site.open(readerPage);
    await readerPage.locator('#wm-sidebar button[data-wm-action="trash"]').click();
    await expect(readerPage.getByRole('dialog', { name: 'Trash' })).toContainText('Trash is empty.');

    await editorPage.locator('#wm-sidebar button[data-wm-action="trash"]').click();
    const trashDialog = editorPage.getByRole('dialog', { name: 'Trash' });
    await expect(trashDialog).toContainText('Editor Field Notes');
    const restoreBtn = trashDialog.getByRole('button', { name: 'Restore' });
    await expect(restoreBtn).toBeEnabled();
    await restoreBtn.click();

    await editorPage.getByRole('dialog', { name: 'Restore page?' }).getByRole('button', { name: 'Restore' }).click();
    await expect(editorPage.locator('#wm-content h1')).toHaveText('Editor Field Notes');
    await expect(editorPage.locator('.wm-doc-body')).toContainText('Field observations from testing.');
});

test('#76 inspects revision diffs against the current version and between two historical revisions', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage(
        'Policy Draft',
        '<!-- wp:paragraph --><p>Initial placeholder.</p><!-- /wp:paragraph -->'
    );
    await site.post(`/wp/v2/pages/${pageId}`, {
        title: 'Policy Draft',
        content: '<!-- wp:paragraph --><p>Baseline clause one.</p><!-- /wp:paragraph -->',
    });
    await site.post(`/wp/v2/pages/${pageId}`, {
        title: 'Policy Draft',
        content: '<!-- wp:paragraph --><p>Updated clause two.</p><!-- /wp:paragraph -->',
    });
    await site.post(`/wp/v2/pages/${pageId}`, {
        title: 'Policy Final',
        content: '<!-- wp:paragraph --><p>Final clause three.</p><!-- /wp:paragraph -->',
    });

    await site.open(page, `read/${pageId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Policy Final');

    await page.getByRole('button', { name: 'Export and history' }).click();
    await page.getByRole('menuitem', { name: 'Version history' }).click();

    const historyDialog = page.getByRole('dialog', { name: 'Version history' });
    await expect(historyDialog).toBeVisible();

    const revisionSelect = historyDialog.getByLabel('Revision');
    const compareSelect = historyDialog.getByLabel('Compare with');
    await expect(revisionSelect).toBeVisible();

    const revisionValues = await revisionSelect.locator('option').evaluateAll((opts) =>
        opts.map((o) => ({ value: o.value, text: o.textContent || '' })).filter((o) => o.value !== '')
    );
    expect(revisionValues.length).toBeGreaterThanOrEqual(3);
    expect(revisionValues[0].text).toContain('admin');

    const oldest = revisionValues[revisionValues.length - 1].value;
    const middle = revisionValues[revisionValues.length - 2].value;

    await revisionSelect.selectOption(oldest);
    await expect(historyDialog).toContainText('Policy Draft → Policy Final');
    await expect(historyDialog.locator('pre.wm-revisions')).toContainText('- Baseline clause one.');
    await expect(historyDialog.locator('pre.wm-revisions')).toContainText('+ Final clause three.');

    await compareSelect.selectOption(middle);
    await expect(historyDialog.locator('pre.wm-revisions')).toContainText('- Baseline clause one.');
    await expect(historyDialog.locator('pre.wm-revisions')).toContainText('+ Updated clause two.');
});

test('#76 restores an earlier revision after another user saved a bad edit while keeping history', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage(
        'Launch Plan',
        '<!-- wp:paragraph --><p>Initial placeholder.</p><!-- /wp:paragraph -->'
    );
    await site.post(`/wp/v2/pages/${pageId}`, {
        title: 'Launch Plan',
        content: '<!-- wp:paragraph --><p>Approved milestone schedule.</p><!-- /wp:paragraph -->',
    });

    const editorPage = await site.login('editor');
    const canvas = await site.editor(editorPage, pageId);
    const paragraph = canvas.getByText('Approved milestone schedule.');
    await expect(paragraph).toBeVisible();
    await paragraph.click();
    await editorPage.keyboard.press('ControlOrMeta+A');
    await editorPage.keyboard.type('Accidental bad overwrite by editor.');
    await editorPage.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(editorPage.getByTestId('snackbar')).toContainText('Page updated.');

    let beforeCount;
    await test.step('Original author inspects history, sees the editor\'s revision, and restores the earlier version.', async () => {
        await site.open(page, `read/${pageId}`);
        await expect(page.locator('.wm-doc-body')).toContainText('Accidental bad overwrite by editor.');

        await page.getByRole('button', { name: 'Export and history' }).click();
        await page.getByRole('menuitem', { name: 'Version history' }).click();

        const historyDialog = page.getByRole('dialog', { name: 'Version history' });
        const revisionSelect = historyDialog.getByLabel('Revision');
        await expect(revisionSelect).toBeVisible();

        const options = await revisionSelect.locator('option').evaluateAll((opts) =>
            opts.map((o) => ({ value: o.value, text: o.textContent || '' })).filter((o) => o.value !== '')
        );
        expect(options.length).toBeGreaterThanOrEqual(2);
        expect(options.some((o) => o.text.includes('editor'))).toBe(true);
        beforeCount = options.length;
        const originalRev = options[options.length - 1].value;

        await revisionSelect.selectOption(originalRev);
        await expect(historyDialog.locator('pre.wm-revisions')).toContainText('- Approved milestone schedule.');
        await expect(historyDialog.locator('pre.wm-revisions')).toContainText('+ Accidental bad overwrite by editor.');

        await historyDialog.getByRole('button', { name: 'Restore revision' }).click();
        const confirmRestore = page.getByRole('dialog', { name: 'Restore revision?' });
        await expect(confirmRestore).toContainText(/The current version will remain in the .*history\./);
        await confirmRestore.getByRole('button', { name: 'Restore' }).click();

        await expect(page.locator('.wm-notifications')).toContainText('Revision restored.');
        await expect(page.locator('.wm-doc-body')).toContainText('Approved milestone schedule.');
        await expect(page.locator('.wm-doc-body')).not.toContainText('Accidental bad overwrite by editor.');

        await page.reload();
        await expect(page.locator('#wm-sidebar')).toBeVisible();
        await expect(page.locator('.wm-doc-body')).toContainText('Approved milestone schedule.');

    });
    await test.step('Reopen history to confirm the superseded bad edit remained preserved in revision history.', async () => {
        await page.getByRole('button', { name: 'Export and history' }).click();
        await page.getByRole('menuitem', { name: 'Version history' }).click();
        const reopened = page.getByRole('dialog', { name: 'Version history' });
        const afterSelect = reopened.getByLabel('Revision');
        await expect(afterSelect).toBeVisible();
        const afterOptions = await afterSelect.locator('option').evaluateAll((opts) =>
            opts.map((o) => o.value).filter(Boolean)
        );
        expect(afterOptions.length).toBeGreaterThan(beforeCount);
    });
});
