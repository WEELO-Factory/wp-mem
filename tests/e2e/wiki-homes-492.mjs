import { test } from '@playwright/test';
import { expect } from '@playwright/test';

/**
 * End-to-end Chromium verification for #492 (reversible multi-home wiki pages):
 * - Two independent wiki homes on the same site (preserving blocks, ID, URL, revisions, ownership, permissions)
 * - Automatic descendant listing (uncategorized + categorized) and nested wiki home display
 * - Live membership update on page move, trash, and restoration
 * - Safe reversible Undo wiki and idempotent repeat toggle without duplicate blocks
 * - Locked/restricted wiki home + direct grant on child (zero disclosure)
 * - Granted and revoked access on a private descendant
 * - Embedded [wp_mem_wiki_index] shortcode single-render compatibility
 */
export async function runWikiHomesScenario({ page, site, readerPage, readerUser, restAsReader }) {
    let alphaId;
    let alphaUncatId;
    let alphaGuideId;
    let alphaPrivateId;
    let alphaSubWikiId;
    let alphaSubChildId;
    let betaId;
    let betaChildId;
    await test.step('Two ordinary pages with authored intro blocks & links.', async () => {
        alphaId = await site.createPage(
            'Team Alpha Handbook',
            '<!-- wp:paragraph --><p>Alpha intro paragraph and handbook overview.</p><!-- /wp:paragraph -->'
        );
        alphaUncatId = await site.createPage('Alpha Onboarding', '<p>First-week steps.</p>', {
            parent: alphaId,
        });
        alphaGuideId = await site.createPage('Alpha Deploy Guide', '<p>Deploy steps.</p>', {
            parent: alphaId,
            meta: { _wp_mem_wiki_category: 'guide' },
        });
        alphaPrivateId = await site.createPage('Alpha Private Postmortem', '<p>Restricted incident.</p>', {
            parent: alphaId,
            status: 'private',
        });
        alphaSubWikiId = await site.createPage('Alpha Platform Wiki', '<p>Sub-team home.</p>', {
            parent: alphaId,
        });
        alphaSubChildId = await site.createPage('Platform SLOs', '<p>Service objectives.</p>', {
            parent: alphaSubWikiId,
        });

        betaId = await site.createPage(
            'Team Beta Playbook',
            '<!-- wp:paragraph --><p>Beta playbook intro content.</p><!-- /wp:paragraph -->'
        );
        betaChildId = await site.createPage('Beta Launch Checklist', '<p>Launch steps.</p>', {
            parent: betaId,
        });

        await site.post(`/wp-mem/v1/wiki/pages/${alphaGuideId}/review`, {
            status: 'verified',
            note: 'Verified before wiki mode',
        });

    });
    await test.step('Turn Team Alpha Handbook into a wiki from the workspace page header.', async () => {
        await site.open(page, `read/${alphaId}`);
        await expect(page.locator('#wm-content')).toContainText('Alpha intro paragraph and handbook overview.');
        const turnAlphaBtn = page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="enable"]');
        await expect(turnAlphaBtn).toHaveText('Turn into wiki');
        await turnAlphaBtn.click();

        await expect(page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="disable"]')).toHaveText('Undo wiki');
        const alphaHomeIndex = page.locator('[data-wp-mem-wiki-home-index]');
        await expect(alphaHomeIndex).toBeVisible();
        await expect(page.locator('#wm-content')).toContainText('Alpha intro paragraph and handbook overview.');
        await expect(alphaHomeIndex.locator('[data-wp-mem-wiki-section="guides"]')).toContainText('Alpha Deploy Guide');
        await expect(alphaHomeIndex.locator('[data-wp-mem-wiki-section="uncategorized"]')).toContainText('Alpha Onboarding');
        await expect(alphaHomeIndex.locator('[data-wp-mem-wiki-section="uncategorized"]')).toContainText(
            'Alpha Private Postmortem'
        );

    });
    await test.step('Repeating enable via REST is safe and never duplicates authored blocks.', async () => {
        const repeatEnable = await site.post(`/wp-mem/v1/wiki/pages/${alphaId}/home`, { enabled: true });
        expect(repeatEnable.ok).toBe(true);
        expect(repeatEnable.changed).toBe(false);
        await site.open(page, `read/${alphaId}`);
        const introCount = await page
            .locator('.wm-doc-body')
            .getByText('Alpha intro paragraph and handbook overview.')
            .count();
        expect(introCount).toBe(1);

        // Clicking a listed entry links back to the existing page.
        await page
            .locator(`[data-wp-mem-wiki-home-index] [data-wp-mem-wiki-row="${alphaUncatId}"]`)
            .getByRole('button', { name: 'Alpha Onboarding', exact: true })
            .click();
        await expect(page).toHaveURL(new RegExp(`#/read/${alphaUncatId}$`));
        await expect(page.locator('#wm-content h1')).toHaveText('Alpha Onboarding');

    });
    await test.step('Turn nested Alpha Platform Wiki and independent Team Beta Playbook into wiki homes.', async () => {
        await site.post(`/wp-mem/v1/wiki/pages/${alphaSubWikiId}/home`, { enabled: true });
        await site.open(page, `read/${betaId}`);
        await page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="enable"]').click();
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toContainText('Beta Launch Checklist');

    });
    await test.step('The nested home is an entry in Alpha. Its children keep their own sections.', async () => {
        await site.post('/wp-mem/v1/wiki/sections', { root_page_id: alphaId, action: 'add', label: 'Teams' });
        await site.post(`/wp-mem/v1/wiki/pages/${alphaSubWikiId}/section`, { root_page_id: alphaId, section: 'teams' });

        // Nested wiki home appears in Alpha's Nested wikis without duplicating its own descendant.
        await site.open(page, `read/${alphaId}`);
        const alphaWithNested = page.locator('[data-wp-mem-wiki-home-index]');
        await expect(alphaWithNested.locator('[data-wp-mem-wiki-section="teams"]')).toContainText('Alpha Platform Wiki');
        await expect(alphaWithNested.locator('[data-wp-mem-wiki-nested-homes]')).toContainText('Alpha Platform Wiki');
        await expect(alphaWithNested).not.toContainText('Platform SLOs');
        await alphaWithNested
            .locator('[data-wp-mem-wiki-nested-homes]')
            .getByRole('button', { name: 'Alpha Platform Wiki', exact: true })
            .click();
        await expect(page).toHaveURL(new RegExp(`#/read/${alphaSubWikiId}$`));
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toContainText('Platform SLOs');

    });
    await test.step('Team Wiki screen switches cleanly between both independent homes.', async () => {
        await site.open(page, 'wiki');
        const wikiSwitcher = page.locator('[data-wp-mem-wiki-home-switcher] select');
        await expect(wikiSwitcher).toBeVisible();
        await wikiSwitcher.selectOption(String(betaId));
        await expect(page.locator('[data-wp-mem-wiki-index]')).toContainText('Beta Launch Checklist');
        await wikiSwitcher.selectOption(String(alphaId));
        await expect(page.locator('[data-wp-mem-wiki-index]')).toContainText('Alpha Onboarding');

    });
    await test.step('Move Beta Launch Checklist under Alpha Handbook -> live membership updates in both homes.', async () => {
        await site.post(`/wp/v2/pages/${betaChildId}`, { parent: alphaId });
        await site.open(page, `read/${alphaId}`);
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toContainText('Beta Launch Checklist');
        await site.open(page, `read/${betaId}`);
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).not.toContainText('Beta Launch Checklist');

        // Trash and restore moved page -> live membership updates.
        await site.post(`/wp-mem/v1/transfer/trash/${betaChildId}`);
        await site.open(page, `read/${alphaId}`);
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).not.toContainText('Beta Launch Checklist');
        await site.post(`/wp-mem/v1/transfer/trash/${betaChildId}/restore`);
        await site.post(`/wp/v2/pages/${betaChildId}`, { status: 'publish' });
        await site.open(page, `read/${alphaId}`);
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toContainText('Beta Launch Checklist');

    });
    await test.step('Undo wiki on Team Beta Playbook leaves Team Alpha Handbook and Beta\'s content intact.', async () => {
        await site.open(page, `read/${betaId}`);
        await page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="disable"]').click();
        await expect(page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="enable"]')).toHaveText('Turn into wiki');
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toHaveCount(0);
        await expect(page.locator('#wm-content')).toContainText('Beta playbook intro content.');
        await site.open(page, `read/${alphaId}`);
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toContainText('Alpha Onboarding');

    });
    await test.step('Reader visibility: granted & revoked private descendant, plus locked wiki home with granted child.', async () => {
        await site.open(readerPage, `read/${alphaId}`);
        await expect(readerPage.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle]')).toHaveCount(0);
        const readerAlpha = readerPage.locator('[data-wp-mem-wiki-home-index]');
        await expect(readerAlpha).toContainText('Alpha Onboarding');
        await expect(readerAlpha).not.toContainText('Alpha Private Postmortem');

        // Reader denied writing wiki home toggle via REST.
        const deniedToggle = await restAsReader(readerPage, `/wp-mem/v1/wiki/pages/${alphaId}/home`, 'POST', {
            enabled: false,
        });
        expect(deniedToggle.status).toBe(403);

        // Grant access to Alpha Private Postmortem -> visible -> revoke -> hidden again.
        const privGrantRes = await site.post(`/wp-mem/v1/sharing/pages/${alphaPrivateId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });
        const privGrantId = (privGrantRes.grants || []).find((g) => g.userId === readerUser.id)?.id;
        expect(privGrantId).toBeTruthy();

        await site.open(readerPage, `read/${alphaId}`);
        await expect(readerAlpha).toContainText('Alpha Private Postmortem');

        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${alphaPrivateId}/grants/${privGrantId}`);
        await site.open(readerPage, `read/${alphaId}`);
        await expect(readerAlpha).not.toContainText('Alpha Private Postmortem');

    });
    await test.step('Locked wiki home with a direct grant on its child never exposes the locked home.', async () => {
        const lockedHomeId = await site.createPage('Locked Board Wiki', '<p>Board home.</p>', {
            password: 'board-secret-pass',
        });
        const lockedChildId = await site.createPage('Board Shared Note', '<p>Granted child note.</p>', {
            parent: lockedHomeId,
            status: 'private',
        });
        await site.post(`/wp-mem/v1/wiki/pages/${lockedHomeId}/home`, { enabled: true });
        await site.post(`/wp-mem/v1/sharing/pages/${lockedChildId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });

        await site.open(readerPage, `read/${lockedChildId}`);
        await expect(readerPage.locator('#wm-content h1')).toHaveText('Board Shared Note');
        await expect(readerPage.locator('#wm-content')).not.toContainText('Locked Board Wiki');
        const lockedHomesRes = await restAsReader(readerPage, '/wp-mem/v1/wiki/homes');
        expect(lockedHomesRes.status).toBe(200);
        expect((lockedHomesRes.body?.homes || []).some((h) => h.id === lockedHomeId)).toBe(false);
        const lockedIdxRes = await readerPage.evaluate(async (targetId) => {
            const nonce = window.wpMemConfig?.nonce || window.wpApiSettings?.nonce || '';
            const res = await fetch(
                '/index.php?rest_route=' + encodeURIComponent('/wp-mem/v1/wiki/index') + '&root_page_id=' + targetId,
                { credentials: 'same-origin', headers: nonce ? { 'X-WP-Nonce': nonce } : {} }
            );
            return { status: res.status, body: await res.json().catch(() => null) };
        }, lockedHomeId);
        expect(lockedIdxRes.status).toBe(200);
        expect(lockedIdxRes.body?.rootPageId).toBe(0);
        expect(lockedIdxRes.body?.rootTitle).toBeNull();
        expect(lockedIdxRes.body?.totalPages).toBe(0);

    });
    await test.step('Shortcode [wp_mem_wiki_index] embedded on an opted-in wiki home renders once, never twice.', async () => {
        const embeddedHomeId = await site.createPage(
            'Embedded Index Home',
            '<p>Authored lead.</p>\n[wp_mem_wiki_index]'
        );
        await site.createPage('Embedded Child Note', '<p>Child.</p>', { parent: embeddedHomeId });
        await site.post(`/wp-mem/v1/wiki/pages/${embeddedHomeId}/home`, { enabled: true });
        await site.open(page, `read/${embeddedHomeId}`);
        await expect(page.locator('.wm-doc-body')).toContainText('Embedded Child Note');
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toHaveCount(0);
        await expect(page.locator('.wp-mem-wiki-embedded-index')).toHaveCount(1);

        const pattern = await site.post('/wp/v2/blocks', {
            title: 'Synced wiki index',
            status: 'publish',
            content: '<!-- wp:shortcode -->[wp_mem_wiki_index]<!-- /wp:shortcode -->',
        });
        await site.post(`/wp/v2/pages/${embeddedHomeId}`, {
            content: `<!-- wp:block {"ref":${pattern.id}} /-->`,
        });
        const undoSynced = await site.post(`/wp-mem/v1/wiki/pages/${embeddedHomeId}/home`, { enabled: false });
        expect(undoSynced.wiki.hasEmbeddedIndex).toBe(true);
        const enableSynced = await site.post(`/wp-mem/v1/wiki/pages/${embeddedHomeId}/home`, { enabled: true });
        const syncedDoc = await site.api('GET', `/wp-mem/v1/document/${embeddedHomeId}`);
        expect(syncedDoc.wiki.hasEmbeddedIndex).toBe(true);
        expect(enableSynced.wiki).toEqual(syncedDoc.wiki);
        await site.open(page, `read/${embeddedHomeId}`);
        await expect(page.locator('.wp-mem-wiki-embedded-index')).toContainText('Embedded Child Note');
        await expect(page.locator('.wp-mem-wiki-embedded-index, [data-wp-mem-wiki-home-index]')).toHaveCount(1);

    });
    await test.step('Clean up Alpha Handbook via Undo wiki and confirm child review metadata remains intact.', async () => {
        await site.open(page, `read/${alphaId}`);
        await page.locator('#wm-page-actions [data-wp-mem-wiki-home-toggle="disable"]').click();
        await expect(page.locator('[data-wp-mem-wiki-home-index]')).toHaveCount(0);
        await site.open(page, `read/${alphaGuideId}`);
        await expect(page.locator('[data-wp-mem-doc-wiki] [data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        expect(alphaSubChildId).toBeGreaterThan(0);
    });
}
