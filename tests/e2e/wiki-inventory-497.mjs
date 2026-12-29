import { execFileSync } from 'node:child_process';
import { test, expect, saveEditor } from './fixtures.mjs';

export async function runWikiInventoryScenario({ page, site, server, readerUser, readerPage, readerWiki, restAsReader, reloadWorkspace }) {
    let seededAuthors;
    let handbookId;
    let mayaUncatId;
    let mayaGuideId;
    let adminPolicyId;
    let soloPrivateId;
    await test.step('#497 — All pages & Pages I own with DataViews, two authors, reader, ownership reassignment,', async () => {
        // active-filter access revocation, back-navigation persistence, keyboard tabs, narrow screen,
        // and WordPress-without-DataViews accessible fallback.
        const authorSeedScript = `
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            $_SERVER['SERVER_PORT'] = 80;
            $_SERVER['REQUEST_URI'] = '/';
            require 'wordpress/wp-load.php';
            $pass = getenv('WP_MEM_E2E_PASSWORD');
            $author_id = wp_insert_user([
                'user_login'   => 'wikiauthor497',
                'display_name' => 'Maya Author',
                'user_email'   => 'wikiauthor497@example.test',
                'user_pass'    => $pass,
                'role'         => 'editor',
            ]);
            if (is_wp_error($author_id)) { fwrite(STDERR, $author_id->get_error_message()); exit(1); }
            $solo_id = wp_insert_user([
                'user_login'   => 'wikisolo497',
                'display_name' => 'Solo Private Author',
                'user_email'   => 'wikisolo497@example.test',
                'user_pass'    => $pass,
                'role'         => 'editor',
            ]);
            if (is_wp_error($solo_id)) { fwrite(STDERR, $solo_id->get_error_message()); exit(1); }
            echo json_encode(['authorId' => (int) $author_id, 'soloId' => (int) $solo_id]);
        `;
        seededAuthors = JSON.parse(
            execFileSync('php', ['-r', authorSeedScript], {
                cwd: process.env.WP_MEM_E2E_ROOT,
                env: { ...process.env, WP_MEM_E2E_STATE: server.state },
                encoding: 'utf8',
            })
        );

        handbookId = await site.createPage('Product Handbook 497', '<p>Editable handbook intro.</p>');
        await site.post('/wp-mem/v1/wiki/root', { root_page_id: handbookId });
        mayaUncatId = await site.createPage('Alpha Onboarding Notes', '<p>Uncategorized unreviewed page.</p>', {
            parent: handbookId,
            author: seededAuthors.authorId,
        });
        mayaGuideId = await site.createPage('Beta Runbook', '<p>Needs review by Maya.</p>', {
            parent: handbookId,
            author: seededAuthors.authorId,
            meta: { _wp_mem_wiki_category: 'guide' },
        });
        adminPolicyId = await site.createPage('Gamma Access Policy', '<p>Owned by admin.</p>', {
            parent: handbookId,
            meta: { _wp_mem_wiki_category: 'policy' },
        });
        soloPrivateId = await site.createPage('Delta Solo Secret', '<p>Private page owned by Solo.</p>', {
            parent: handbookId,
            author: seededAuthors.soloId,
            status: 'private',
        });
    });
    await test.step('Admin reviews Maya\'s guide so Owner (Maya Author) and Reviewer (admin) are distinct.', async () => {
        await site.post(`/wp-mem/v1/wiki/pages/${mayaGuideId}/review`, {
            status: 'needs_review',
            note: 'Verify deploy steps',
            root_page_id: handbookId,
        });
        await site.post(`/wp-mem/v1/wiki/pages/${adminPolicyId}/review`, {
            status: 'verified',
            note: 'Checked by admin',
            root_page_id: handbookId,
        });

    });
    let mayaPage;
    let mayaWiki;
    let ownedTab;
    await test.step('Maya (author #2) switches between Home, All pages, and Pages I own via keyboard & mouse,', async () => {
        //    sees uncategorized/unreviewed pages and distinct Owner vs Reviewer, combines Pages I own + Needs review,
        //    opens the original page, reviews it, and returns to the updated filtered view.
        mayaPage = await site.login('wikiauthor497');
        await site.open(mayaPage, 'wiki');
        mayaWiki = mayaPage.locator('[data-wp-mem-wiki-index]');
        const homeTab = mayaWiki.getByRole('tab', { name: 'Home', exact: true });
        const allPagesTab = mayaWiki.getByRole('tab', { name: 'All pages', exact: true });
        ownedTab = mayaWiki.getByRole('tab', { name: 'Pages I own', exact: true });
        await expect(homeTab).toHaveAttribute('aria-selected', 'true');

        // Keyboard ArrowRight moves from Home -> All pages.
        await homeTab.focus();
        await homeTab.press('ArrowRight');
        await expect(allPagesTab).toHaveAttribute('aria-selected', 'true');
        const allInventory = mayaWiki.locator('[data-wp-mem-wiki-inventory="all_pages"]');
        await expect(allInventory).toBeVisible();
        await expect(allInventory).toContainText('Alpha Onboarding Notes');
        await expect(allInventory).toContainText('Beta Runbook');
        await expect(allInventory).toContainText('Gamma Access Policy');
        await expect(allInventory).toContainText('Uncategorized');
        await expect(allInventory).toContainText('Maya Author');

        // Verify Owner (Maya Author) and Reviewer (admin) appear distinctly on Beta Runbook's row.
        const runbookRow = allInventory.locator('tr', { hasText: 'Beta Runbook' }).first();
        await expect(runbookRow.locator('[data-wp-mem-wiki-cell="owner"]')).toHaveText('Maya Author');
        await expect(runbookRow.locator('[data-wp-mem-wiki-cell="reviewer"]')).toHaveText('admin');
        await expect(runbookRow.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');

        // Switch to Pages I own + Needs review.
        await ownedTab.click();
        await expect(ownedTab).toHaveAttribute('aria-selected', 'true');
        const ownedInventory = mayaWiki.locator('[data-wp-mem-wiki-inventory="owned"]');
        await expect(ownedInventory).toContainText('Alpha Onboarding Notes');
        await expect(ownedInventory).toContainText('Beta Runbook');
        await expect(ownedInventory).not.toContainText('Gamma Access Policy');

        await ownedInventory.locator('[data-wp-mem-wiki-quick-filter="needs_review"]').click();
        await expect(ownedInventory).toContainText('Beta Runbook');
        await expect(ownedInventory).not.toContainText('Alpha Onboarding Notes');

        // Open original WordPress page from row, mark verified, and return to the preserved filtered view.
        await ownedInventory.locator(`[data-wp-mem-wiki-open="${mayaGuideId}"]`).click();
        await expect(mayaPage).toHaveURL(new RegExp(`#/read/${mayaGuideId}$`));
        const mayaDocWiki = mayaPage.locator('[data-wp-mem-doc-wiki]');
        await expect(mayaPage.locator('article [data-wp-mem-page-owner]')).toContainText('Maya Author');
        const returnBtn = mayaDocWiki.locator('[data-wp-mem-wiki-return]');
        await expect(returnBtn).toContainText('Back to Pages I own (Needs review)');
        await mayaDocWiki.locator('[data-wp-mem-wiki-action="verified"]').click();
        await expect(mayaDocWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');

    });
    await test.step('Navigate back via browser Back: view stays on Pages I own + Needs review and Beta Runbook is gone.', async () => {
        await mayaPage.goBack();
        await expect(mayaPage).toHaveURL(/#\/wiki$/);
        await expect(ownedTab).toHaveAttribute('aria-selected', 'true');
        await expect(
            mayaWiki.locator('[data-wp-mem-wiki-quick-filter="needs_review"]')
        ).toHaveAttribute('aria-pressed', 'true');
        await expect(mayaWiki.locator('[data-wp-mem-wiki-inventory="owned"]')).not.toContainText('Beta Runbook');

    });
    let adminOwned;
    await test.step('Explicit post_author reassignment moves Alpha Onboarding Notes from Maya to admin without copying.', async () => {
        await site.api('POST', `/wp/v2/pages/${mayaUncatId}`, { author: 1 });
        await site.open(page, 'wiki');
        const adminWiki = page.locator('[data-wp-mem-wiki-index]');
        await adminWiki.getByRole('tab', { name: 'Pages I own', exact: true }).click();
        adminOwned = adminWiki.locator('[data-wp-mem-wiki-inventory="owned"]');
        await expect(adminOwned.locator(`[data-wp-mem-wiki-open="${mayaUncatId}"]`)).toBeVisible();
        await expect(adminOwned.locator(`[data-wp-mem-wiki-open="${adminPolicyId}"]`)).toBeVisible();
    });
    await test.step('An unreviewed, uncategorized member of a curated root can be reviewed', async () => {
        // from inventory without adding it to the Home section list.
        await adminOwned.locator(`[data-wp-mem-wiki-open="${mayaUncatId}"]`).click();
        const adminDoc = page.locator('[data-wp-mem-doc-wiki]');
        await expect(page.locator('article [data-wp-mem-page-owner]')).toContainText('admin');
        await expect(adminDoc.locator('[data-wp-mem-wiki-action="verified"]')).toBeEnabled();
        await adminDoc.locator('[data-wp-mem-wiki-return]').click();
        await expect(adminOwned).toContainText('Alpha Onboarding Notes');

        await site.open(mayaPage, 'wiki');
        await mayaWiki.getByRole('tab', { name: 'Pages I own', exact: true }).click();
        await expect(mayaWiki.locator('[data-wp-mem-wiki-inventory="owned"]')).not.toContainText(
            'Alpha Onboarding Notes'
        );

    });
    let soloGrantId;
    await test.step('Reader compares identical visible results with Abilities REST, sees no review controls,', async () => {
        //    and loses a granted page everywhere when access is revoked while an Owner filter is active.
        const soloGrant = await site.post(`/wp-mem/v1/sharing/pages/${soloPrivateId}/grants`, {
            user_id: readerUser.id,
            level: 'view',
        });
        soloGrantId = (soloGrant.grants || []).find((g) => g.userId === readerUser.id)?.id;
        expect(soloGrantId).toBeTruthy();

        await site.open(readerPage, 'wiki');
        await readerWiki.getByRole('tab', { name: 'All pages', exact: true }).click();
        const readerAll = readerWiki.locator('[data-wp-mem-wiki-inventory="all_pages"]');
        await expect(readerAll).toContainText('Delta Solo Secret');
        await expect(readerAll).toContainText('Solo Private Author');
        await expect(readerAll.locator('[data-wp-mem-wiki-action]')).toHaveCount(0);

        // Filter by Owner = Solo Private Author via DataViews filter UI.
        await readerAll.getByRole('button', { name: /Add filter/i }).click();
        await readerPage.getByRole('menuitem', { name: 'Owner', exact: true }).click();
        await readerPage.getByRole('option', { name: 'Solo Private Author' }).click();
        await readerPage.keyboard.press('Escape');
        await expect(readerAll).toContainText('Delta Solo Secret');
        await expect(readerAll).not.toContainText('Beta Runbook');

        // Abilities REST matches visible reader results before revocation and denies review writes.
        const readerAbilityBefore = await restAsReader(
            readerPage,
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            'GET',
            null,
            `input[rootPageId]=${handbookId}&input[view]=all_pages&input[ownerId]=${seededAuthors.soloId}`
        );
        expect(readerAbilityBefore.status).toBe(200);
        expect(readerAbilityBefore.body?.totalPages).toBe(1);
        expect(readerAbilityBefore.body?.items?.[0]?.id).toBe(soloPrivateId);
        expect(readerAbilityBefore.body.sectionDefinitions.find((section) => section.key === 'guides').count).toBe(0);
        expect(readerAbilityBefore.body.availableSections.find((section) => section.key === 'guides').count).toBe(1);
        const readerDeniedReview = await restAsReader(
            readerPage,
            '/wp-abilities/v1/abilities/wp-mem/review-wiki-page/run',
            'POST',
            { input: { pageId: mayaGuideId, status: 'needs_review' } }
        );
        expect(readerDeniedReview.status).toBe(403);

    });
    await test.step('Revoke Solo grant while Owner filter is active -> disappears from rows, totals, owner choices, and Abilities REST.', async () => {
        await site.api('DELETE', `/wp-mem/v1/sharing/pages/${soloPrivateId}/grants/${soloGrantId}`);
        await reloadWorkspace(readerPage);
        await expect(readerWiki.locator('[data-wp-mem-wiki-inventory="all_pages"]')).not.toContainText(
            'Delta Solo Secret'
        );
        await expect(readerWiki.locator('[data-wp-mem-wiki-inventory-count]')).toHaveText('0 pages');

        const readerAbilityAfter = await restAsReader(
            readerPage,
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            'GET',
            null,
            `input[rootPageId]=${handbookId}&input[view]=all_pages`
        );
        expect(readerAbilityAfter.status).toBe(200);
        expect(readerAbilityAfter.body?.owners?.some((o) => o.id === seededAuthors.soloId)).toBe(false);
        expect(JSON.stringify(readerAbilityAfter.body)).not.toContain('Delta Solo Secret');
        expect(JSON.stringify(readerAbilityAfter.body)).not.toContain('Solo Private Author');

    });
    let fallback;
    await test.step('Narrow screen & accessible fallback when WordPress DataViews is unavailable.', async () => {
        await readerPage.setViewportSize({ width: 390, height: 844 });
        await readerPage.addInitScript(() => {
            Object.defineProperty(window, 'wpMemDataViews', {
                configurable: true,
                get() {
                    return undefined;
                },
                set() {},
            });
        });
        await readerPage.reload();
        await expect(readerWiki).toBeVisible();
        await readerWiki.locator('[data-wp-mem-wiki-clear-filters]').click();
        fallback = readerWiki.locator('[data-wp-mem-wiki-fallback]');
        await expect(fallback).toBeVisible();
        await expect(fallback.locator('.wm-wiki-fallback-list')).toBeVisible();
        await expect(fallback).toContainText('Beta Runbook');
        await expect(fallback).toContainText('Alpha Onboarding Notes');
        await expect(fallback.locator('[data-wp-mem-wiki-action]')).toHaveCount(0);

    });
    let clampedPage;
    await test.step('Regression #497: clamped pagination reconciles into DataViews and persisted back-navigation history,', async () => {
        //    and a single readable explicit home remains reachable when the configured site root is hidden.
        await readerPage.setViewportSize({ width: 1280, height: 900 });
        clampedPage = await site.login('reader');
    });
    let clampedWiki;
    await test.step('Seed a history state pointing at an out-of-range page=3 on All pages (only 1 page of results exists).', async () => {
        await site.open(clampedPage, 'wiki');
        await clampedPage.evaluate((rootId) => {
            window.history.replaceState(
                {
                    wpMemWikiState: {
                        rootPageId: rootId,
                        tab: 'all_pages',
                        search: '',
                        owner: 0,
                        section: '',
                        reviewStatus: '',
                        sortBy: 'title',
                        sortDirection: 'asc',
                        page: 3,
                        perPage: 10,
                        layout: '',
                    },
                },
                '',
                window.location.href
            );
        }, handbookId);
        await clampedPage.reload();
        clampedWiki = clampedPage.locator('[data-wp-mem-wiki-index]');
        await expect(clampedWiki.locator('[data-wp-mem-wiki-inventory="all_pages"]')).toContainText('Beta Runbook');
        // Client reconciles stale page=3 back to clamped server page=1 in browser history state.
        await expect
            .poll(() => clampedPage.evaluate(() => window.history.state?.wpMemWikiState?.page))
            .toBe(1);
        // Opening a page and navigating back preserves the reconciled page=1.
        await clampedWiki.locator(`[data-wp-mem-wiki-open="${mayaGuideId}"]`).click();
        await expect(clampedPage).toHaveURL(new RegExp(`#/read/${mayaGuideId}$`));
        await clampedPage.goBack();
        await expect(clampedPage).toHaveURL(/#\/wiki$/);
        await expect
            .poll(() => clampedPage.evaluate(() => window.history.state?.wpMemWikiState?.page))
            .toBe(1);

    });
    await test.step('A grant on a curated child keeps the Home link without disclosing its private parent or section.', async () => {
        const sharedChild = await site.createPage('Shared checklist', '', {
            parent: soloPrivateId,
            status: 'private',
            meta: { _wp_mem_wiki_category: 'guide' },
        });
        const grantPath = `/wp-mem/v1/sharing/pages/${sharedChild}/grants`;
        const sharedGrant = await site.post(grantPath, { user_id: readerUser.id, level: 'view' });
        const sharedGrantId = sharedGrant.grants.find((g) => g.userId === readerUser.id).id;
        await clampedWiki.getByRole('tab', { name: 'Home', exact: true }).click();
        await expect(clampedWiki.locator('[data-wp-mem-wiki-section="uncategorized"]')).toContainText('Shared checklist');
        await expect(clampedWiki.locator('[data-wp-mem-wiki-section="guides"]')).not.toContainText('Shared checklist');
        await expect(clampedWiki).not.toContainText('Delta Solo Secret');
        await expect(clampedWiki).not.toContainText('Alpha Onboarding Notes');
        await site.api('DELETE', `${grantPath}/${sharedGrantId}`);
        await reloadWorkspace(clampedPage);
        await expect(clampedWiki).toContainText('Beta Runbook');
        await expect(clampedWiki).not.toContainText('Shared checklist');

    });
    let hiddenRoot497;
    let singleHome497;
    let supportDoc497;
    await test.step('Single readable explicit home fallback when configured site root is hidden.', async () => {
        hiddenRoot497 = await site.createPage('Hidden Root 497', '<p>Private site root.</p>', {
            status: 'private',
        });
        singleHome497 = await site.createPage('Support Wiki 497', '<p>Public explicit home.</p>');
        supportDoc497 = await site.createPage('Support FAQ 497', '<p>FAQ body.</p>', {
            parent: singleHome497,
        });
        const setHomeMetaScript = `
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            $_SERVER['SERVER_PORT'] = 80;
            $_SERVER['REQUEST_URI'] = '/';
            require 'wordpress/wp-load.php';
            update_post_meta(${singleHome497}, '_wp_mem_wiki_home', '1');
            update_post_meta(${singleHome497}, '_wp_mem_wiki_sections', [
                ['key' => 'faqs', 'label' => 'FAQs'],
                ['key' => 'troubleshooting', 'label' => 'Troubleshooting'],
            ]);
            update_post_meta(${supportDoc497}, '_wp_mem_wiki_category', 'faqs');
            update_post_meta(${supportDoc497}, '_wp_mem_wiki_section_home', ${singleHome497});
        `;
        execFileSync('php', ['-r', setHomeMetaScript], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
            encoding: 'utf8',
        });
        await site.post('/wp-mem/v1/wiki/root', { root_page_id: hiddenRoot497 });

        await site.open(clampedPage, 'wiki');
        await expect(clampedWiki).toHaveAttribute('data-root-page-id', String(singleHome497));
        await clampedWiki.getByRole('tab', { name: 'All pages', exact: true }).click();
        await expect(clampedWiki.locator('[data-wp-mem-wiki-inventory="all_pages"]')).toContainText('Support FAQ 497');
        await expect(clampedWiki.locator('[data-wp-mem-wiki-inventory="all_pages"]')).toContainText('FAQs');

    });
    await test.step('Explicit navigation to the hidden root stays protected (empty) yet still offers opening the single readable home.', async () => {
        await site.open(clampedPage, `wiki/${hiddenRoot497}`);
        await expect(clampedWiki).toHaveAttribute('data-root-page-id', '0');
        await expect(clampedWiki.getByLabel('Wiki home', { exact: true })).toBeVisible();
        await clampedWiki.getByLabel('Wiki home', { exact: true }).selectOption(String(singleHome497));
        await expect(clampedWiki).toHaveAttribute('data-root-page-id', String(singleHome497));

    });
    let saveWithMetaBoxes;
    let supportCanvas;
    await test.step('Regression #497 meta box persistence in real WordPress page editor:', async () => {
        //    opening and saving a page with a custom handbook section preserves the custom section,
        //    allows intentional clearing, and hides/preserves hidden-handbook sections for a scoped page editor.
        saveWithMetaBoxes = async (targetPage) => {
            const metaBoxResponse = targetPage.waitForResponse(
                (res) =>
                    res.request().method() === 'POST' &&
                    res.url().includes('meta-box-loader=1') &&
                    res.status() >= 200 &&
                    res.status() < 400
            );
            await saveEditor(targetPage);
            await metaBoxResponse;
        };

        supportCanvas = await site.editor(page, supportDoc497);
        const supportMetaBox = page.locator('[data-wp-mem-wiki-metabox]');
        await expect(supportMetaBox).toBeVisible();
        const sectionSelect = supportMetaBox.locator('#wp-mem-wiki-category');
        await expect(sectionSelect).toHaveValue('faqs');
        await expect(sectionSelect.locator('option[value="troubleshooting"]')).toHaveText('Troubleshooting');

    });
    await test.step('Permitted admin GET /wp/v2/pages/{id}?context=edit retains readable _wp_mem_wiki_category', async () => {
        // without exposing internal _wp_mem_wiki_section_home or _wp_mem_wiki_sections fields.
        const adminSupportEdit = await site.api('GET', `/wp/v2/pages/${supportDoc497}?context=edit`);
        expect(adminSupportEdit.meta._wp_mem_wiki_category).toBe('faqs');
        expect('_wp_mem_wiki_section_home' in adminSupportEdit.meta).toBe(false);
        expect('_wp_mem_wiki_sections' in adminSupportEdit.meta).toBe(false);

        // Ordinary page edit & save without touching Wiki section preserves 'faqs'.
        await supportCanvas.getByRole('textbox', { name: 'Add title' }).fill('Support FAQ 497 Edited');
        await saveWithMetaBoxes(page);
        await site.editor(page, supportDoc497);
        await expect(page.locator('[data-wp-mem-wiki-metabox] #wp-mem-wiki-category')).toHaveValue('faqs');
        const faqAfterSave = await site.api(
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            { 'input[rootPageId]': String(singleHome497), 'input[view]': 'all_pages', 'input[section]': 'faqs' }
        );
        expect(faqAfterSave.totalPages).toBe(1);
        expect(faqAfterSave.items[0].id).toBe(supportDoc497);
        expect(faqAfterSave.items[0].title).toBe('Support FAQ 497 Edited');

        // Intentional clear removes the section assignment cleanly.
        await page.locator('[data-wp-mem-wiki-metabox] #wp-mem-wiki-category').selectOption('');
        await saveWithMetaBoxes(page);
        const faqAfterClear = await site.api(
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            { 'input[rootPageId]': String(singleHome497), 'input[view]': 'all_pages', 'input[section]': 'uncategorized' }
        );
        expect(faqAfterClear.items.some((item) => item.id === supportDoc497)).toBe(true);

    });
    await test.step('Ordinary Gutenberg edit & save on a default-sections wiki home preserves default Guides/Policies/Decisions.', async () => {
        const defaultHome497 = await site.createPage('Default Sections Home 497', '<p>Default wiki.</p>');
        execFileSync(
            'php',
            [
                '-r',
                `
                $_SERVER['HTTP_HOST'] = '127.0.0.1';
                $_SERVER['SERVER_PORT'] = 80;
                $_SERVER['REQUEST_URI'] = '/';
                require 'wordpress/wp-load.php';
                update_post_meta(${defaultHome497}, '_wp_mem_wiki_home', '1');
                `,
            ],
            {
                cwd: process.env.WP_MEM_E2E_ROOT,
                env: { ...process.env, WP_MEM_E2E_STATE: server.state },
                encoding: 'utf8',
            }
        );
        const defaultHomeCanvas = await site.editor(page, defaultHome497);
        await defaultHomeCanvas.getByRole('textbox', { name: 'Add title' }).fill('Default Sections Home 497 Edited');
        await saveWithMetaBoxes(page);
        const defaultHomeIndex = await site.api(
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            { 'input[rootPageId]': String(defaultHome497), 'input[view]': 'all_pages' }
        );
        expect(defaultHomeIndex.sectionDefinitions.map((s) => s.key)).toEqual(['guides', 'policies', 'decisions']);

    });
    let scopedE2e;
    let scopedPage;
    let scopedNonce;
    let headers;
    let meta;
    await test.step('Scoped page editor without read_private_pages editing pages under a hidden handbook or behind a', async () => {
        // restricted intermediate ancestor does not receive raw section meta on core ?context=edit, cannot
        // mutate hidden sections via REST or meta box, and ordinary title saves persist while preserving sections.
        const scopedSeedScript = `
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            $_SERVER['SERVER_PORT'] = 80;
            $_SERVER['REQUEST_URI'] = '/';
            require 'wordpress/wp-load.php';
            $pass = getenv('WP_MEM_E2E_PASSWORD');
            add_role('wiki_scoped_e2e_497', 'Wiki scoped e2e 497', [
                'read' => true,
                'edit_pages' => true,
                'edit_published_pages' => true,
                'publish_pages' => true,
            ]);
            $uid = wp_insert_user([
                'user_login' => 'wikiscopede2e497',
                'display_name' => 'Scoped E2E Editor',
                'user_email' => 'wikiscopede2e497@example.test',
                'user_pass' => $pass,
                'role' => 'wiki_scoped_e2e_497',
            ]);
            if (is_wp_error($uid)) { fwrite(STDERR, $uid->get_error_message()); exit(1); }
            update_user_meta((int) $uid, 'wp_persisted_preferences', [
                'core/edit-post' => ['welcomeGuide' => false],
                'core' => ['enableChoosePatternModal' => false],
            ]);
            update_post_meta(${hiddenRoot497}, '_wp_mem_wiki_home', '1');
            update_post_meta(${hiddenRoot497}, '_wp_mem_wiki_sections', [['key' => 'secret_ops', 'label' => 'Secret Ops']]);
            $child_id = wp_insert_post([
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_title' => 'Scoped Editable Page 497',
                'post_content' => '<p>Initial body.</p>',
                'post_parent' => ${hiddenRoot497},
                'post_author' => (int) $uid,
                'meta_input' => ['_wp_mem_explicit_public' => '1'],
            ], true);
            if (is_wp_error($child_id)) { fwrite(STDERR, $child_id->get_error_message()); exit(1); }
            update_post_meta((int) $child_id, '_wp_mem_wiki_category', 'secret_ops');
            update_post_meta((int) $child_id, '_wp_mem_wiki_section_home', ${hiddenRoot497});

            $mid_folder_id = wp_insert_post([
                'post_type' => 'page',
                'post_status' => 'private',
                'post_title' => 'Private Mid Folder E2E 497',
                'post_content' => '<p>Private intermediate ancestor.</p>',
                'post_parent' => ${singleHome497},
                'post_author' => 1,
            ], true);
            if (is_wp_error($mid_folder_id)) { fwrite(STDERR, $mid_folder_id->get_error_message()); exit(1); }
            $mid_child_id = wp_insert_post([
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_title' => 'Scoped Behind Private Folder 497',
                'post_content' => '<p>Authored behind private folder.</p>',
                'post_parent' => (int) $mid_folder_id,
                'post_author' => (int) $uid,
                'meta_input' => ['_wp_mem_explicit_public' => '1'],
            ], true);
            if (is_wp_error($mid_child_id)) { fwrite(STDERR, $mid_child_id->get_error_message()); exit(1); }
            update_post_meta((int) $mid_child_id, '_wp_mem_wiki_category', 'troubleshooting');
            update_post_meta((int) $mid_child_id, '_wp_mem_wiki_section_home', ${singleHome497});
            echo json_encode(['userId' => (int) $uid, 'childId' => (int) $child_id, 'midChildId' => (int) $mid_child_id]);
        `;
        scopedE2e = JSON.parse(
            execFileSync('php', ['-r', scopedSeedScript], {
                cwd: process.env.WP_MEM_E2E_ROOT,
                env: { ...process.env, WP_MEM_E2E_STATE: server.state },
                encoding: 'utf8',
            })
        );
        scopedPage = await site.login('wikiscopede2e497');
        const scopedNonceRes = await scopedPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
        await expect(scopedNonceRes).toBeOK();
        scopedNonce = await scopedNonceRes.text();

        // Gutenberg can echo an old assignment during a move and again after the destination hides it.
        const movedId = await site.createPage('Movable FAQ', '', {
            parent: singleHome497,
            author: scopedE2e.userId,
            meta: { _wp_mem_wiki_category: 'faqs' },
        });
        const moveRoute = `/wp/v2/pages/${movedId}`;
        headers = { 'X-WP-Nonce': scopedNonce };
        const initial = await scopedPage.request.get('/', { headers, params: { rest_route: moveRoute, context: 'edit' } });
        await expect(initial).toBeOK();
        ({ meta } = await initial.json());
        expect(meta._wp_mem_wiki_category).toBe('faqs');
        for (const edit of [{ parent: scopedE2e.midChildId }, { content: '<p>Updated after move.</p>' }]) {
            const saved = await scopedPage.request.post('/', {
                headers, params: { rest_route: moveRoute }, data: { ...edit, meta },
            });
            await expect(saved).toBeOK();
            expect((await saved.json()).meta).not.toHaveProperty('_wp_mem_wiki_category');
        }
        const moved = await site.api('GET', moveRoute, { context: 'edit' });
        expect(moved.parent).toBe(scopedE2e.midChildId);
        expect(moved.content.raw).toContain('Updated after move.');
        expect(moved.meta._wp_mem_wiki_category).toBe('faqs');

    });
    await test.step('Core GET /wp/v2/pages/{id}?context=edit withholds _wp_mem_wiki_category and _wp_mem_wiki_section_home', async () => {
        // for both hidden-home and restricted-intermediate-ancestor fixtures, and core REST meta writes are 403.
        for (const { id, secretKey } of [
            { id: scopedE2e.childId, secretKey: 'secret_ops' },
            { id: scopedE2e.midChildId, secretKey: 'troubleshooting' },
        ]) {
            const editRes = await scopedPage.request.get('/', {
                headers: { 'X-WP-Nonce': scopedNonce },
                params: { rest_route: `/wp/v2/pages/${id}`, context: 'edit' },
            });
            await expect(editRes).toBeOK();
            const editBody = await editRes.json();
            expect('_wp_mem_wiki_category' in (editBody.meta || {})).toBe(false);
            expect('_wp_mem_wiki_section_home' in (editBody.meta || {})).toBe(false);
            expect('_wp_mem_wiki_sections' in (editBody.meta || {})).toBe(false);
            expect(JSON.stringify(editBody.meta || {})).not.toContain(secretKey);

            const forbiddenMetaWrite = await scopedPage.request.post('/', {
                headers: { 'X-WP-Nonce': scopedNonce },
                params: { rest_route: `/wp/v2/pages/${id}` },
                data: { meta: { _wp_mem_wiki_category: '' } },
            });
            expect(forbiddenMetaWrite.status()).toBe(403);
        }

        const scopedCanvas = await site.editor(scopedPage, scopedE2e.childId);
        const scopedMetaBox = scopedPage.locator('[data-wp-mem-wiki-metabox]');
        await expect(scopedMetaBox).toBeVisible();
        await expect(scopedMetaBox.locator('#wp-mem-wiki-category')).toHaveCount(0);
        await expect(scopedMetaBox).not.toContainText('Secret Ops');
        await scopedCanvas.getByRole('textbox', { name: 'Add title' }).fill('Scoped Editable Page 497 Edited');
        await saveWithMetaBoxes(scopedPage);

        // Verify scoped editor's title save actually persisted and core edit response still withholds section meta.
        const scopedAfterSaveRes = await scopedPage.request.get('/', {
            headers: { 'X-WP-Nonce': scopedNonce },
            params: { rest_route: `/wp/v2/pages/${scopedE2e.childId}`, context: 'edit' },
        });
        await expect(scopedAfterSaveRes).toBeOK();
        const scopedAfterSaveBody = await scopedAfterSaveRes.json();
        expect(scopedAfterSaveBody.title.raw).toBe('Scoped Editable Page 497 Edited');
        expect('_wp_mem_wiki_category' in (scopedAfterSaveBody.meta || {})).toBe(false);
        expect('_wp_mem_wiki_section_home' in (scopedAfterSaveBody.meta || {})).toBe(false);

        // Admin verifies both the persisted title and hidden custom section survived the scoped editor's save.
        const adminHiddenCheck = await site.api(
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            { 'input[rootPageId]': String(hiddenRoot497), 'input[view]': 'all_pages', 'input[section]': 'secret_ops' }
        );
        expect(adminHiddenCheck.totalPages).toBe(1);
        expect(adminHiddenCheck.items[0].id).toBe(scopedE2e.childId);
        expect(adminHiddenCheck.items[0].title).toBe('Scoped Editable Page 497 Edited');

    });
    await test.step('Admin also verifies intermediate-ancestor page retained its \'troubleshooting\' section after forbidden write.', async () => {
        const adminMidCheck = await site.api(
            'GET',
            '/wp-abilities/v1/abilities/wp-mem/get-wiki-index/run',
            { 'input[rootPageId]': String(singleHome497), 'input[view]': 'all_pages', 'input[section]': 'troubleshooting' }
        );
        expect(adminMidCheck.items.some((item) => item.id === scopedE2e.midChildId)).toBe(true);
    });
}
