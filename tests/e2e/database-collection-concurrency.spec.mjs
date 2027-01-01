import { execFileSync } from 'node:child_process';
import { test, expect } from './fixtures.mjs';

function runWpPhp(state, code) {
    const script = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REQUEST_URI'] = '/';
        require 'wordpress/wp-load.php';
        ${code}
    `;
    return execFileSync('php', ['-r', script], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: state },
        encoding: 'utf8',
    });
}

function holdCanonicalLock(state, key) {
    const value = runWpPhp(
        state,
        `$fresh = wp_mem_lock_fresh_value(time(), 60); if (1 !== wp_mem_lock_insert_row('${key}', $fresh['value'])) { exit(1); } echo $fresh['value'];`,
    );
    return value;
}

function releaseCanonicalLock(state, key, value) {
    return runWpPhp(
        state,
        `echo wp_mem_lock_delete_row('${key}', '${value}') ? 'released' : 'missing';`,
    );
}

async function createDb(site, title, extra = {}) {
    const res = await site.post('/wp-mem/v1/databases', { title, ...extra });
    return res.database;
}

async function createRecord(site, dbId, title, fields = {}, extra = {}) {
    const res = await site.post(`/wp-mem/v1/databases/${dbId}/records`, { title, fields, ...extra });
    return res.record;
}

async function openDatabase(page, site, dbId, title) {
    await site.open(page, `database/${dbId}`);
    if (title) {
        await expect(page.locator('#wm-content h1')).toHaveText(title);
    }
    await expect(page.locator('.wm-database')).toBeVisible();
    await expect(page.locator('.wm-database > [aria-busy="false"]')).toBeVisible();
}

async function openDbOption(page, label) {
    await page.getByRole('button', { name: 'Database options' }).click();
    await page.getByRole('menuitem', { name: label, exact: true }).click();
}

test('#49 concurrent view, preset, and template saves surface conflicts safely and preserve competing changes on retry (#51, #56, #576)', async ({
    page,
    site,
    server,
}) => {
    const db = await createDb(site, 'Concurrent Config DB');
    await createRecord(site, db.id, 'Track release', { status: 'To do' });
    await openDatabase(page, site, db.id, 'Concurrent Config DB');

    // --- 1. Saved views ---
    await openDbOption(page, 'New view');
    const viewDialog = page.getByRole('dialog', { name: 'New view' });
    await viewDialog.getByLabel('View name').fill('Editor B View');

    const viewLock = `wp_mem_db_views_lock_${db.id}`;
    const viewClaim = holdCanonicalLock(server.state, viewLock);
    expect(viewClaim).toMatch(/^\d+:[a-f0-9]{32}$/);
    try {
        await viewDialog.getByRole('button', { name: 'Save view' }).click();
        await expect(viewDialog).toContainText('Another view change is saving');

        // Unauthorized reader still receives 403 before lock contention.
        const readerPage = await site.login('reader');
        await openDatabase(readerPage, site, db.id, 'Concurrent Config DB');
        const readerStatus = await readerPage.evaluate(async (dbId) => {
            try {
                await window.wp.apiFetch({
                    path: `/wp-mem/v1/databases/${dbId}/views`,
                    method: 'POST',
                    data: { name: 'Unauthorized Shared View', visibility: 'shared' },
                });
                return 201;
            } catch (err) {
                return err?.data?.status || 0;
            }
        }, db.id);
        expect(readerStatus).toBe(403);
        await readerPage.context().close();
    } finally {
        expect(releaseCanonicalLock(server.state, viewLock, viewClaim)).toBe('released');
    }

    // Editor A completes their view creation before Editor B retries.
    await site.post(`/wp-mem/v1/databases/${db.id}/views`, { name: 'Editor A View', visibility: 'shared' });

    await viewDialog.getByRole('button', { name: 'Save view' }).click();
    await expect(viewDialog).toBeHidden();

    await openDatabase(page, site, db.id, 'Concurrent Config DB');
    const viewNames = await page.getByLabel('Saved view').locator('option').allTextContents();
    expect(viewNames).toContain('Editor A View');
    expect(viewNames).toContain('Editor B View');

    // --- 2. Quick filter presets ---
    await openDbOption(page, 'New quick filter');
    const presetDialog = page.getByRole('dialog', { name: 'New quick filter' });
    await presetDialog.getByLabel('Preset name').fill('Editor B Preset');
    await presetDialog.getByRole('button', { name: 'Add filter' }).click();
    await presetDialog.getByLabel('Property').first().selectOption('status');
    await presetDialog.getByLabel('Condition').first().selectOption('eq');
    await presetDialog.getByLabel('Status').selectOption('To do');

    const presetLock = `wp_mem_db_presets_lock_${db.id}`;
    const presetClaim = holdCanonicalLock(server.state, presetLock);
    expect(presetClaim).toMatch(/^\d+:[a-f0-9]{32}$/);
    try {
        await presetDialog.getByRole('button', { name: 'Save quick filter' }).click();
        await expect(presetDialog).toContainText('Another quick filter change is saving');
    } finally {
        expect(releaseCanonicalLock(server.state, presetLock, presetClaim)).toBe('released');
    }

    await site.post(`/wp-mem/v1/databases/${db.id}/presets`, {
        name: 'Editor A Preset',
        visibility: 'shared',
        filters: [{ field: 'status', op: 'eq', value: 'Done' }],
    });

    await presetDialog.getByRole('button', { name: 'Save quick filter' }).click();
    await expect(presetDialog).toBeHidden();

    await openDatabase(page, site, db.id, 'Concurrent Config DB');
    const presetNames = await page.getByRole('group', { name: 'Quick filters' }).getByRole('button').allTextContents();
    expect(presetNames).toContain('Editor A Preset');
    expect(presetNames).toContain('Editor B Preset');

    // --- 3. Entry templates ---
    await openDbOption(page, 'Templates');
    const tplDialog = page.getByRole('dialog', { name: 'Templates' });
    await tplDialog.getByLabel('Template name').fill('Editor B Template');

    const tplLock = `wp_mem_db_templates_lock_${db.id}`;
    const tplClaim = holdCanonicalLock(server.state, tplLock);
    expect(tplClaim).toMatch(/^\d+:[a-f0-9]{32}$/);
    try {
        await tplDialog.getByRole('button', { name: 'Save template' }).click();
        await expect(tplDialog).toContainText('Another template change is saving');
    } finally {
        expect(releaseCanonicalLock(server.state, tplLock, tplClaim)).toBe('released');
    }

    await site.post(`/wp-mem/v1/databases/${db.id}/templates`, {
        name: 'Editor A Template',
        fields: { status: 'To do' },
    });

    await tplDialog.getByRole('button', { name: 'Save template' }).click();
    await expect(tplDialog).toBeHidden();

    await openDatabase(page, site, db.id, 'Concurrent Config DB');
    await openDbOption(page, 'Templates');
    const reloadedTplDialog = page.getByRole('dialog', { name: 'Templates' });
    await expect(reloadedTplDialog).toContainText('Editor A Template');
    await expect(reloadedTplDialog).toContainText('Editor B Template');
});
