import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, openAndFocusDialog, saveEditor, test } from './fixtures.mjs';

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

function setClock(state, unixTs) {
    writeFileSync(join(state, 'wiki-clock'), String(unixTs));
}

async function saveWithMetabox(page) {
    const saved = page.waitForResponse(
        (res) => res.url().includes('meta-box-loader=1') && res.request().method() === 'POST',
    );
    await saveEditor(page);
    // WordPress redirects the metabox POST before Gutenberg finishes saving.
    await saved;
    await page.waitForFunction(() => !window.wp?.data?.select('core/edit-post')?.isSavingMetaBoxes());
}

function triggerDueWikiCron(state) {
    const out = runWpPhp(
        state,
        `
        $now = wp_mem_wiki_expiry_now();
        $crons = _get_cron_array();
        $results = [];
        if (is_array($crons)) {
            foreach ($crons as $ts => $hooks) {
                if ((int) $ts > $now || !is_array($hooks) || empty($hooks[WP_MEM_WIKI_EXPIRY_CRON_HOOK])) {
                    continue;
                }
                foreach ($hooks[WP_MEM_WIKI_EXPIRY_CRON_HOOK] as $event) {
                    $args = is_array($event) && isset($event['args']) ? $event['args'] : [];
                    wp_unschedule_event((int) $ts, WP_MEM_WIKI_EXPIRY_CRON_HOOK, $args);
                    $results[] = wp_mem_wiki_expiry_handle_cron((int) ($args[0] ?? 0), (string) ($args[1] ?? ''));
                }
            }
        }
        echo wp_json_encode($results);
        `,
    );
    return JSON.parse(out || '[]');
}

test('#499 (#38) verifies a page with site-timezone expiry, reassigns author, expires into Needs review, delivers deduplicated Inbox and local mail, and renews', async ({
    page,
    server,
    site,
}) => {
    // 2026-07-01 10:00 America/New_York (EDT = UTC-4) => 2026-07-01T14:00:00Z
    const t0 = Math.floor(Date.parse('2026-07-01T14:00:00Z') / 1000);
    setClock(server.state, t0);

    let seeded;
    await test.step('Seed site timezone (America/New_York) and two workspace members: alice499 (author) and bob499 (reassignment target).', async () => {
        seeded = JSON.parse(
            runWpPhp(
                server.state,
                `
                update_option('timezone_string', 'America/New_York');
                $pass = getenv('WP_MEM_E2E_PASSWORD');
                $alice = wp_insert_user([
                    'user_login'   => 'alice499',
                    'user_email'   => 'alice499@example.test',
                    'user_pass'    => $pass,
                    'display_name' => 'Alice Author',
                    'role'         => 'editor',
                ]);
                $bob = wp_insert_user([
                    'user_login'   => 'bob499',
                    'user_email'   => 'bob499@example.test',
                    'user_pass'    => $pass,
                    'display_name' => 'Bob Owner',
                    'role'         => 'editor',
                ]);
                $root = wp_insert_post([
                    'post_type'     => 'page',
                    'post_status'   => 'publish',
                    'post_title'    => 'Engineering Handbook 499',
                    'post_content'  => '<!-- wp:paragraph --><p>Wiki root.</p><!-- /wp:paragraph -->',
                    'post_author'   => 1,
                    'wp_mem_public' => true,
                ], true);
                update_option(WP_Mem_Feature_38_Wiki::OPTION_ROOT_PAGE_ID, (int) $root);

                // Alice writes draft; admin publishes it — Alice stays credited post_author.
                wp_set_current_user((int) $alice);
                $guide = wp_insert_post([
                    'post_type'    => 'page',
                    'post_status'  => 'draft',
                    'post_title'   => 'Incident Playbook 499',
                    'post_content' => '<!-- wp:paragraph --><p>Follow these steps.</p><!-- /wp:paragraph -->',
                    'post_parent'  => (int) $root,
                    'post_author'  => (int) $alice,
                ], true);
                wp_set_current_user(1);
                wp_update_post(['ID' => (int) $guide, 'post_status' => 'publish', 'wp_mem_public' => true]);
                update_post_meta((int) $guide, '_wp_mem_wiki_category', 'guide');

                $indef = wp_insert_post([
                    'post_type'     => 'page',
                    'post_status'   => 'publish',
                    'post_title'    => 'Architecture Charter 499',
                    'post_content'  => '<!-- wp:paragraph --><p>Indefinite guide.</p><!-- /wp:paragraph -->',
                    'post_parent'   => (int) $root,
                    'post_author'   => (int) $alice,
                    'wp_mem_public' => true,
                ], true);
                update_post_meta((int) $indef, '_wp_mem_wiki_category', 'policy');
                WP_Mem_Feature_38_Wiki::set_review_status((int) $indef, 'verified', 'Timeless', 1, 'policy', null);

                echo wp_json_encode([
                    'aliceId' => (int) $alice,
                    'bobId'   => (int) $bob,
                    'rootId'  => (int) $root,
                    'guideId' => (int) $guide,
                    'indefId' => (int) $indef,
                ]);
                `,
            ),
        );

    });
    let docWiki;
    let deadline;
    await test.step('Verify page in Chromium with a future site-timezone deadline (2026-07-02T12:00 America/New_York).', async () => {
        await site.open(page, 'read/' + seeded.guideId);
        docWiki = page.locator('[data-wp-mem-doc-wiki]');
        await expect(docWiki).toBeVisible();
        const refresh = Promise.withResolvers();
        await page.route(
            (url) => (url.searchParams.get('rest_route') || url.pathname).endsWith(`/wp-mem/v1/document/${seeded.guideId}`),
            async (route) => {
                await refresh.promise;
                await route.continue();
            },
            { times: 1 },
        );
        await docWiki.getByRole('textbox', { name: /Review note for Incident Playbook 499/i }).fill('Verified for Q3');
        await docWiki.locator('[data-wp-mem-wiki-expiry-input]').fill('2026-07-02T12:00');
        await docWiki.locator('[data-wp-mem-wiki-action="verified"]').click();

        await expect(docWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(docWiki.locator('[data-wp-mem-wiki-expiry]')).toContainText('America/New_York');
        await expect(docWiki.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Review status updated.');

        // Saving a review refreshes the document. A section change proves the refresh
        // has arrived before we submit the new draft, which must keep its past date.
        deadline = docWiki.locator('[data-wp-mem-wiki-expiry-input]');
        try {
            await deadline.fill('2026-06-30T09:00');
            await site.post(`/wp-mem/v1/wiki/pages/${seeded.guideId}/section`, { section: 'decisions' });
        } finally {
            refresh.resolve();
        }
        await expect(docWiki.locator('[data-wp-mem-wiki-section-select]')).toHaveValue('decisions');
        await expect(deadline).toHaveValue('2026-06-30T09:00');
        await docWiki.locator('[data-wp-mem-wiki-action="verified"]').click();
        await expect(docWiki.locator('[data-wp-mem-wiki-feedback]')).toContainText(/future/i);
        await expect(docWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(docWiki.locator('[data-wp-mem-wiki-expiry]')).toContainText('July 2, 2026');

        // 2. Reassign authorship explicitly to Bob before expiry.
        runWpPhp(
            server.state,
            `wp_update_post(['ID' => ${seeded.guideId}, 'post_author' => ${seeded.bobId}]);`,
        );

    });
    await test.step('Advance clock past expiry WITHOUT running WP-Cron yet.', async () => {
        const tExpired = Math.floor(Date.parse('2026-07-02T18:00:00Z') / 1000);
        setClock(server.state, tExpired);

    });
    await test.step('Document reader immediately shows Needs review and preserves last human review.', async () => {
        await site.open(page, 'read/' + seeded.guideId);
        await expect(docWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
        await expect(docWiki.locator('[data-wp-mem-wiki-expiry]')).toContainText(/Verification expired.*America\/New_York/);
        await expect(docWiki).toContainText('Verified for Q3');

    });
    await test.step('Team Wiki index, totals, and status filter immediately reflect Needs review while indefinite stays Verified.', async () => {
        await site.open(page, 'wiki');
        const wikiIndex = page.locator('[data-wp-mem-wiki-index]');
        await expect(wikiIndex.locator('[data-wp-mem-wiki-total]')).toHaveText('2');
        await expect(wikiIndex.locator('[data-wp-mem-wiki-verified]')).toHaveText('1');
        await expect(wikiIndex.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('1');

        await wikiIndex.locator('[data-wp-mem-wiki-status-filter]').selectOption('needs_review');
        await expect(wikiIndex.locator(`[data-wp-mem-wiki-row="${seeded.guideId}"]`)).toBeVisible();
        await expect(wikiIndex.locator(`[data-wp-mem-wiki-row="${seeded.indefId}"]`)).toHaveCount(0);

        await wikiIndex.locator('[data-wp-mem-wiki-status-filter]').selectOption('verified');
        await expect(wikiIndex.locator(`[data-wp-mem-wiki-row="${seeded.indefId}"]`)).toBeVisible();
        await expect(wikiIndex.locator(`[data-wp-mem-wiki-row="${seeded.guideId}"]`)).toHaveCount(0);

    });
    let mailBefore;
    await test.step('Trigger late WP-Cron (and repeat execution to verify zero duplicates).', async () => {
        mailBefore = site.mail().length;
        const cronResults = triggerDueWikiCron(server.state);
        expect(cronResults).toHaveLength(1);
        expect(cronResults[0].status).toBe('delivered');
        expect(cronResults[0].ownerId).toBe(seeded.bobId);

        // Repeat the same verification expiry handler directly to confirm deduplication.
        const dupOut = JSON.parse(
            runWpPhp(
                server.state,
                `
                $tok = get_post_meta(${seeded.guideId}, WP_MEM_WIKI_META_REVIEW_TOKEN, true);
                echo wp_json_encode(wp_mem_wiki_expiry_handle_cron(${seeded.guideId}, $tok));
                `,
            ),
        );
        expect(dupOut.status).toBe('duplicate');

    });
    let bobPage;
    let alicePage;
    await test.step('Bob (new owner) sees 1 reminder in Workspace Inbox; Alice (previous owner) sees 0.', async () => {
        bobPage = await site.login('bob499');
        await site.open(bobPage, 'inbox');
        const bobCards = bobPage.locator('#wm-content .components-card');
        await expect(bobCards).toHaveCount(1);
        await expect(bobCards.first()).toContainText('Incident Playbook 499');
        await expect(bobCards.first()).toContainText('America/New_York');

        alicePage = await site.login('alice499');
        await site.open(alicePage, 'inbox');
        await expect(alicePage.locator('#wm-content')).toContainText('No updates yet.');

    });
    let sent;
    await test.step('Captured local mail: exactly 1 email to Bob, 0 to Alice.', async () => {
        sent = site.mail().slice(mailBefore);
        const bobMails = sent.filter((m) => m.to === 'bob499@example.test');
        const aliceMails = sent.filter((m) => m.to === 'alice499@example.test');
        expect(bobMails).toHaveLength(1);
        expect(aliceMails).toHaveLength(0);
        expect(bobMails[0].subject).toContain('Incident Playbook 499');
        expect(bobMails[0].message).toContain(`#/read/${seeded.guideId}`);

    });
    await test.step('Renew (re-verify) the page in Chromium with a new future deadline — resolves Bob\'s Inbox reminder.', async () => {
        await site.open(page, 'read/' + seeded.guideId);
        await docWiki.getByRole('textbox', { name: /Review note for Incident Playbook 499/i }).fill('Renewed for Q4');
        await docWiki.locator('[data-wp-mem-wiki-expiry-input]').fill('2026-08-15T15:00');
        await docWiki.locator('[data-wp-mem-wiki-action="verified"]').click();

        await expect(docWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(docWiki.locator('[data-wp-mem-wiki-expiry]')).toContainText('August 15, 2026');

        await site.open(bobPage, 'inbox');
        await expect(bobPage.locator('#wm-content')).toContainText('No updates yet.');

        // Renew again as indefinite using the No expiry button.
        await docWiki.locator('[data-wp-mem-wiki-clear-expiry]').click();
        await docWiki.locator('[data-wp-mem-wiki-action="verified"]').click();
        await expect(docWiki.locator('[data-wp-mem-wiki-expiry]')).toHaveText('No expiry');
    });
});

test('#499 (#38) verifies from All pages and renews an expired item in Pages I own', async ({ page, server, site }) => {
    setClock(server.state, Date.parse('2026-08-01T10:00:00Z') / 1000);
    runWpPhp(server.state, "update_option('timezone_string', 'America/New_York');");
    const root = await site.createPage('Safety Handbook', '<p>Handbook.</p>');
    const guide = await site.createPage('Safety Checklist', '<p>Steps.</p>', { parent: root });
    await site.post(`/wp-mem/v1/wiki/pages/${root}/home`, { enabled: true });
    await site.post(`/wp-mem/v1/wiki/pages/${guide}/review`, {
        status: 'verified', note: 'Checked with Sam', expires_at: '2026-08-02T18:00:25Z',
    });
    await site.open(page, 'wiki');
    const wiki = page.locator('[data-wp-mem-wiki-index]');
    await wiki.getByRole('tab', { name: 'All pages' }).click();
    const row = wiki.locator('tr', { hasText: 'Safety Checklist' });
    const openReview = async () => {
        await row.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Mark verified' }).click();
    };
    const dialog = page.getByRole('dialog', { name: 'Verify page' });
    const expiry = dialog.locator('[data-wp-mem-wiki-expiry-input]');
    const save = dialog.getByRole('button', { name: 'Mark verified' });
    await expect(row.locator('[data-wp-mem-wiki-expiry]')).toContainText('America/New_York');
    await openReview();
    await expect(dialog.getByLabel('Review note for Safety Checklist')).toHaveValue('Checked with Sam');
    await expect(expiry).toHaveValue('2026-08-02T14:00');
    await expiry.fill('2026-07-30T14:00');
    await save.click();
    await expect(dialog).toContainText(/future/i);
    await expiry.fill('2027-03-14T02:30');
    await save.click();
    await expect(dialog).toContainText('does not exist in the site time zone');
    const unchanged = await site.api('GET', `/wp-mem/v1/document/${guide}`);
    expect(unchanged.wiki.reviewExpiresAt).toBe('2026-08-02T18:00:25Z');
    await expiry.fill('2026-08-02T14:00');
    await save.click();
    await expect(dialog).toHaveCount(0);
    const saved = await site.api('GET', `/wp-mem/v1/document/${guide}`);
    expect(saved.wiki.reviewExpiresAt).toBe('2026-08-02T18:00:25Z');
    expect(saved.wiki.reviewNote).toBe('Checked with Sam');

    setClock(server.state, Date.parse('2026-08-02T18:00:25Z') / 1000);
    await wiki.getByRole('tab', { name: 'Pages I own' }).click();
    await wiki.locator('[data-wp-mem-wiki-quick-filter="needs_review"]').click();
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(row.locator('[data-wp-mem-wiki-expiry]')).toContainText('Verification expired');
    await openReview();
    await expect(expiry).toHaveValue('');
    await expiry.fill('2026-09-10T12:00');
    await save.click();
    await expect(dialog).toHaveCount(0);
    await expect(wiki.locator('[data-wp-mem-wiki-inventory-count]')).toHaveText('0 pages');
    await wiki.getByRole('tab', { name: 'Home', exact: true }).click();
    const homeRow = wiki.locator(`[data-wp-mem-wiki-row="${guide}"]`);
    await expect(homeRow.locator('[data-wp-mem-wiki-expiry-input]')).toHaveValue('2026-09-10T12:00');
    await expect(homeRow.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await expect(homeRow).toContainText('Checked with Sam');
});

test('#499 (#38) classic review forms retain seconds in the final minute with and without JavaScript', async ({
    browser, page, server, site,
}) => {
    setClock(server.state, Date.parse('2026-08-02T18:00:15Z') / 1000);
    runWpPhp(server.state, "update_option('timezone_string', 'America/New_York');");
    const root = await site.createPage('Procedures');
    const id = await site.createPage('Review checklist', '', { parent: root });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: root });
    const deadline = '2026-08-02T18:00:25Z';
    await site.post(`/wp-mem/v1/wiki/pages/${id}/review`, {
        status: 'verified', note: 'Initial', category: 'guide', expires_at: deadline,
    });
    const index = '/wp-admin/edit.php?post_type=page&page=wp-mem-wiki';
    const row = `[data-wp-mem-wiki-row="${id}"]`;
    const verify = '[data-wp-mem-wiki-action="verified"]';
    const check = async (note, expiry = deadline) => {
        const doc = await site.api('GET', `/wp-mem/v1/document/${id}`);
        expect(doc.wiki).toMatchObject({ reviewStatus: 'verified', reviewNote: note, reviewExpiresAt: expiry });
    };

    const noScripts = await browser.newContext({
        baseURL: server.url, storageState: await page.context().storageState(), javaScriptEnabled: false,
    });
    try {
        const classic = await noScripts.newPage();
        await classic.goto(index);
        const form = classic.locator(row);
        await expect(form.locator('[name="expires_at"]')).toHaveValue('2026-08-02T14:00');
        await form.locator('[name="note"]').fill('Without scripts');
        await form.locator(verify).click();
        await expect(classic.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Review status updated.');
        await check('Without scripts');
    } finally {
        await noScripts.close();
    }

    await site.editor(page, id);
    const box = page.locator('[data-wp-mem-wiki-metabox]');
    await box.locator('#wp-mem-wiki-review-note').fill('Editor save');
    await saveWithMetabox(page);
    await check('Editor save');

    const markVerified = async (container, note, expiry = deadline) => {
        await container.locator('[name="note"], #wp-mem-wiki-review-note').fill(note);
        await container.locator(verify).click();
        if (container === box) {
            await expect(box.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Review status updated.');
        } else {
            await expect(container).toContainText(note);
        }
        await check(note, expiry);
    };
    await markVerified(box, 'Editor button');
    await page.goto(index);
    const item = page.locator(row);
    await markVerified(item, 'Index button');
    await markVerified(item, 'Refreshed row');
    await item.locator('[name="expires_at"]').fill('2026-08-02T14:05');
    await markVerified(item, 'New time', '2026-08-02T18:05:00Z');
    await item.locator('[name="expires_at"]').fill('');
    await markVerified(item, 'Cleared', null);
});

test('#499 (#38) respects pageOwner opt-outs, private email redaction, and denied access in Chromium', async ({
    server,
    site,
}) => {
    const t0 = Math.floor(Date.parse('2026-07-10T14:00:00Z') / 1000);
    setClock(server.state, t0);

    const seeded = JSON.parse(
        runWpPhp(
            server.state,
            `
            wp_set_current_user(1);
            $pass = getenv('WP_MEM_E2E_PASSWORD');
            $owner = wp_insert_user([
                'user_login'   => 'optowner499',
                'user_email'   => 'optowner499@example.test',
                'user_pass'    => $pass,
                'display_name' => 'Opt Owner',
                'role'         => 'editor',
            ]);
            $revoked = wp_insert_user([
                'user_login'   => 'revoked499',
                'user_email'   => 'revoked499@example.test',
                'user_pass'    => $pass,
                'display_name' => 'Revoked Sub',
                'role'         => 'subscriber',
            ]);
            $root = wp_insert_post([
                'post_type'     => 'page',
                'post_status'   => 'publish',
                'post_title'    => 'Policy Wiki 499',
                'post_content'  => '<!-- wp:paragraph --><p>Root.</p><!-- /wp:paragraph -->',
                'post_author'   => 1,
                'wp_mem_public' => true,
            ], true);
            update_option(WP_Mem_Feature_38_Wiki::OPTION_ROOT_PAGE_ID, (int) $root);

            $pub = wp_insert_post([
                'post_type'     => 'page',
                'post_status'   => 'publish',
                'post_title'    => 'Public OptOut SOP 499',
                'post_content'  => '<!-- wp:paragraph --><p>Public SOP.</p><!-- /wp:paragraph -->',
                'post_parent'   => (int) $root,
                'post_author'   => (int) $owner,
                'wp_mem_public' => true,
            ], true);
            WP_Mem_Feature_38_Wiki::set_review_status((int) $pub, 'verified', 'Checked', 1, 'policy', '2026-07-11T14:00:00Z');

            $priv = wp_insert_post([
                'post_type'    => 'page',
                'post_status'  => 'private',
                'post_title'   => 'Secret Board Notes 499',
                'post_content' => '<!-- wp:paragraph --><p>Secret.</p><!-- /wp:paragraph -->',
                'post_parent'  => (int) $root,
                'post_author'  => 1,
            ], true);
            WP_Mem_Feature_38_Wiki::set_review_status((int) $priv, 'verified', 'Checked', 1, 'decision', '2026-07-11T14:00:00Z');

            $draftDenied = wp_insert_post([
                'post_type'    => 'page',
                'post_status'  => 'draft',
                'post_title'   => 'Denied Draft 499',
                'post_content' => '<!-- wp:paragraph --><p>Draft.</p><!-- /wp:paragraph -->',
                'post_parent'  => (int) $root,
                'post_author'  => (int) $revoked,
            ], true);
            WP_Mem_Feature_38_Wiki::set_review_status((int) $draftDenied, 'verified', 'Checked', 1, 'guide', '2026-07-11T14:00:00Z');

            echo wp_json_encode([
                'ownerId'       => (int) $owner,
                'pubId'         => (int) $pub,
                'privId'        => (int) $priv,
                'draftDeniedId' => (int) $draftDenied,
            ]);
            `,
        ),
    );

    // Owner disables pageOwner email notifications via the workspace Notification settings dialog.
    const ownerPage = await site.login('optowner499');
    await site.open(ownerPage, 'inbox');
    const dialog = await openAndFocusDialog(
        ownerPage,
        () => ownerPage.getByRole('button', { name: 'Notification settings', exact: true }).click(),
        { name: 'Notification settings' },
    );
    await dialog.getByLabel('New activity on authored pages by email').uncheck();
    await dialog.getByRole('button', { name: 'Save preferences', exact: true }).click();
    await expect(dialog).toBeHidden();

    await test.step('Subscriber (reader) cannot review or set expiry via UI or REST.', async () => {
        const readerPage = await site.login('reader');
        await site.open(readerPage, 'read/' + seeded.pubId);
        const readerWiki = readerPage.locator('[data-wp-mem-doc-wiki]');
        await expect(readerWiki.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(readerWiki.locator('[data-wp-mem-wiki-action]')).toHaveCount(0);
        await expect(readerWiki.locator('[data-wp-mem-wiki-expiry-input]')).toHaveCount(0);

        const readerNonce = await (await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const deniedResp = await readerPage.request.post('/', {
            params: { rest_route: `/wp-mem/v1/wiki/pages/${seeded.pubId}/review` },
            headers: { 'X-WP-Nonce': readerNonce },
            data: { status: 'verified', expires_at: '2026-07-20T12:00:00Z' },
        });
        expect(deniedResp.status()).toBe(403);

    });
    let mailBefore;
    await test.step('Authorized editor attempting direct core REST meta bypass preserves the valid verification and deadline.', async () => {
        await site.post(`/wp/v2/pages/${seeded.pubId}`, {
            meta: { _wp_mem_wiki_review_expires_at: 'not-a-date' },
        });
        const afterBypass = await site.api('GET', `/wp-mem/v1/document/${seeded.pubId}`);
        expect(afterBypass.wiki?.reviewStatus).toBe('verified');
        expect(afterBypass.wiki?.reviewExpiresAt).toBe('2026-07-11T14:00:00Z');

        // Advance clock past expiry and trigger WP-Cron.
        setClock(server.state, Math.floor(Date.parse('2026-07-11T15:00:00Z') / 1000));
        mailBefore = site.mail().length;
        triggerDueWikiCron(server.state);

    });
    let sent;
    await test.step('Opt-out owner gets Inbox reminder, but 0 emails.', async () => {
        await site.open(ownerPage, 'inbox');
        await expect(ownerPage.locator('#wm-content .components-card')).toHaveCount(1);
        await expect(ownerPage.locator('#wm-content .components-card').first()).toContainText('Public OptOut SOP 499');

        sent = site.mail().slice(mailBefore);
        expect(sent.filter((m) => m.to === 'optowner499@example.test')).toHaveLength(0);

    });
    await test.step('Private page owner (admin) gets redacted email without private title.', async () => {
        const adminMails = sent.filter((m) => m.subject && m.subject.includes('Page verification expired'));
        expect(adminMails).toHaveLength(1);
        expect(adminMails[0].subject).not.toContain('Secret Board Notes 499');
        expect(adminMails[0].message).not.toContain('Secret Board Notes 499');

    });
    await test.step('Denied draft owner gets 0 emails and 0 Inbox items.', async () => {
        expect(sent.filter((m) => m.to === 'revoked499@example.test')).toHaveLength(0);
        const revokedPage = await site.login('revoked499');
        await site.open(revokedPage, 'inbox');
        await expect(revokedPage.locator('#wm-content')).toContainText('No updates yet.');
    });
});

test('#499 (#38) preserves expired human review and Inbox reminder on partial metabox saves and supports explicit renewal and deadline-passed-while-open flows', async ({
    page,
    server,
    site,
}) => {
    const t0 = Math.floor(Date.parse('2026-08-01T14:00:00Z') / 1000);
    setClock(server.state, t0);

    const seeded = JSON.parse(
        runWpPhp(
            server.state,
            `
            wp_set_current_user(1);
            update_option('timezone_string', 'America/New_York');
            $pass = getenv('WP_MEM_E2E_PASSWORD');
            $alice = wp_insert_user([
                'user_login'   => 'alice_mb499',
                'user_email'   => 'alice_mb499@example.test',
                'user_pass'    => $pass,
                'display_name' => 'Alice Metabox',
                'role'         => 'editor',
            ]);
            $root = wp_insert_post([
                'post_type'     => 'page',
                'post_status'   => 'publish',
                'post_title'    => 'Metabox Wiki Root 499',
                'post_content'  => '<!-- wp:paragraph --><p>Root.</p><!-- /wp:paragraph -->',
                'post_author'   => 1,
                'wp_mem_public' => true,
            ], true);
            update_option(WP_Mem_Feature_38_Wiki::OPTION_ROOT_PAGE_ID, (int) $root);

            $doc = wp_insert_post([
                'post_type'     => 'page',
                'post_status'   => 'publish',
                'post_title'    => 'Expired Metabox Runbook 499',
                'post_content'  => '<!-- wp:paragraph --><p>Steps.</p><!-- /wp:paragraph -->',
                'post_parent'   => (int) $root,
                'post_author'   => (int) $alice,
                'wp_mem_public' => true,
            ], true);
            WP_Mem_Feature_38_Wiki::set_review_status((int) $doc, 'verified', 'Alice checked', (int) $alice, 'guide', '2026-08-02T14:00:00Z');
            echo wp_json_encode(['aliceId' => (int) $alice, 'pageId' => (int) $doc]);
            `,
        ),
    );

    // Expire and deliver reminder to Alice.
    setClock(server.state, Math.floor(Date.parse('2026-08-02T15:00:00Z') / 1000));
    triggerDueWikiCron(server.state);

    const alicePage = await site.login('alice_mb499');
    await site.open(alicePage, 'inbox');
    await expect(alicePage.locator('#wm-content .components-card')).toHaveCount(1);

    let metaBox;
    await test.step('Admin opens the expired page in the WordPress Page editor metabox.', async () => {
        await site.editor(page, seeded.pageId);
        metaBox = page.locator('[data-wp-mem-wiki-metabox]');
        await expect(metaBox).toBeVisible();
        await expect(metaBox.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
        await expect(metaBox.locator('[data-wp-mem-wiki-review-meta]')).toContainText('Last reviewed by Alice Metabox');
        await expect(metaBox.locator('#wp-mem-wiki-review-status')).toHaveValue('expired');

        // A section-only editor submission can omit the review control entirely.
        await metaBox.locator('#wp-mem-wiki-category').selectOption('policy');
        await metaBox.locator('#wp-mem-wiki-review-status').evaluate((field) => { field.disabled = true; });
        await saveWithMetabox(page);
        await site.editor(page, seeded.pageId);
        await expect(metaBox.locator('#wp-mem-wiki-category')).toHaveValue('policy');
        await expect(metaBox.locator('#wp-mem-wiki-review-status')).toHaveValue('expired');

        // Edit ONLY the review note without choosing Verified or Needs review, then save the page.
        await metaBox.locator('#wp-mem-wiki-review-note').fill('Note without explicit status');
        await saveWithMetabox(page);

    });
    await test.step('Reload editor: feedback explains explicit choice is needed, Alice\'s review & Inbox reminder are intact.', async () => {
        await site.editor(page, seeded.pageId);
        await expect(metaBox.locator('[data-wp-mem-wiki-feedback]')).toContainText('This verification has expired.');
        await expect(metaBox.locator('[data-wp-mem-wiki-review-meta]')).toContainText('Last reviewed by Alice Metabox');
        await expect(metaBox.locator('#wp-mem-wiki-review-note')).toHaveValue('Alice checked');

        await site.open(alicePage, 'inbox');
        await expect(alicePage.locator('#wm-content .components-card')).toHaveCount(1);

    });
    await test.step('Explicitly choose Verified + new future deadline in metabox and save -> renews & resolves reminder.', async () => {
        await metaBox.locator('#wp-mem-wiki-review-status').selectOption('verified');
        await metaBox.locator('#wp-mem-wiki-review-expires-at').fill('2026-08-10T10:00');
        await metaBox.locator('#wp-mem-wiki-review-note').fill('Admin renewed via metabox');
        await saveWithMetabox(page);

        await site.editor(page, seeded.pageId);
        await expect(metaBox.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
        await expect(metaBox.locator('[data-wp-mem-wiki-expiry]')).toContainText('August 10, 2026');
        await expect(metaBox.locator('#wp-mem-wiki-review-status')).toHaveValue('verified');
        await expect(metaBox.locator('#wp-mem-wiki-review-expires-at')).toHaveValue('2026-08-10T10:00');

        await site.open(alicePage, 'inbox');
        await expect(alicePage.locator('#wm-content')).toContainText('No updates yet.');

    });
    await test.step('Deadline passes WHILE the metabox is open:', async () => {
        // First, note-only edit with now-past prefilled expiry is rejected with visible feedback;
        // then explicit switch to Needs review (without manually clearing prefilled expiry) succeeds.
        setClock(server.state, Math.floor(Date.parse('2026-08-10T15:00:00Z') / 1000));
        await metaBox.locator('#wp-mem-wiki-review-note').fill('Stale save after deadline passed');
        await saveWithMetabox(page);

        await site.editor(page, seeded.pageId);
        await expect(metaBox.locator('[data-wp-mem-wiki-feedback]')).toContainText(/must be in the future/i);
        await expect(metaBox.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
        await expect(metaBox.locator('#wp-mem-wiki-review-note')).toHaveValue('Admin renewed via metabox');

    });
    await test.step('Re-verify to set up a second deadline-passed-while-open editor session, then explicitly mark Needs review.', async () => {
        await metaBox.locator('#wp-mem-wiki-review-status').selectOption('verified');
        await metaBox.locator('#wp-mem-wiki-review-expires-at').fill('2026-08-20T10:00');
        await saveWithMetabox(page);
        await site.editor(page, seeded.pageId);
        await expect(metaBox.locator('#wp-mem-wiki-review-status')).toHaveValue('verified');
        await expect(metaBox.locator('#wp-mem-wiki-review-expires-at')).toHaveValue('2026-08-20T10:00');

        setClock(server.state, Math.floor(Date.parse('2026-08-20T15:00:00Z') / 1000));
        await metaBox.locator('#wp-mem-wiki-review-status').selectOption('needs_review');
        await metaBox.locator('#wp-mem-wiki-review-note').fill('Manual needs review after deadline passed');
        await saveWithMetabox(page);

        await site.editor(page, seeded.pageId);
        await expect(metaBox.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
        await expect(metaBox.locator('#wp-mem-wiki-review-status')).toHaveValue('needs_review');
        await expect(metaBox.locator('#wp-mem-wiki-review-note')).toHaveValue('Manual needs review after deadline passed');
        await expect(metaBox.locator('[data-wp-mem-wiki-feedback]')).toHaveText('');
    });
});

test('#494 the credited author stays the only page owner through publication and review (#20)', async ({ page, site, server }) => {
    const id = await site.createPage('Ownership brief', '<p>Draft</p>', { status: 'draft', author: 2 });
    const owner = page.locator('article [data-wp-mem-page-owner]');
    await site.open(page, 'read/' + id);
    await expect(owner).toHaveText(/Owner: editor/i);
    await site.post('/wp/v2/pages/' + id, { status: 'publish' });
    runWpPhp(server.state, `
        $reviewer = wp_insert_user(['user_login' => 'reviewer494', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
        wp_set_current_user($reviewer);
        WP_Mem_Feature_38_Wiki::set_review_status(${id}, 'verified', 'Reviewed', $reviewer);
    `);
    await page.reload();
    await expect(owner).toHaveText(/Owner: editor/i);
    await expect(page.locator('[data-wp-mem-doc-wiki]')).toContainText('reviewer494');
    await expect(page.locator('article')).not.toContainText('Owner: reviewer494');
    await expect(page.locator('article').getByText(/Owner:/)).toHaveCount(1);

    await site.post('/wp/v2/pages/' + id, { author: 1 });
    await page.reload();
    await expect(owner).toHaveText(/Owner: admin/i);
    await expect(page.locator('[data-wp-mem-doc-wiki]')).toContainText('reviewer494');
    await expect(page.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
});

test('#494 a missing author can be repaired through WordPress without a silent reassignment (#20)', async ({ page, site, server }) => {
    const id = await site.createPage('Unassigned page', '<p>Plan</p>');
    const owner = page.locator('article [data-wp-mem-page-owner]');
    // Simulate an existing page whose account no longer exists.
    runWpPhp(server.state, `wp_update_post(['ID' => ${id}, 'post_author' => 99999999]);`);
    await site.open(page, 'read/' + id);
    await expect(owner).toContainText('Unassigned');
    await expect(owner.getByRole('link')).toHaveAttribute('href', new RegExp('post.php.*post=' + id));
    await site.post('/wp/v2/pages/' + id, { author: 1 });
    await page.reload();
    await expect(owner).toHaveText(/Owner: admin/i);
});

test('#495 a saved Gutenberg edit requests review until an editor verifies it again (#38)', async ({ page, site }) => {
    const home = await site.createPage('Flight operations');
    const id = await site.createPage('Landing procedure', '<!-- wp:paragraph --><p>Plan A.</p><!-- /wp:paragraph -->', { parent: home });
    await site.post('/wp-mem/v1/wiki/pages/' + home + '/home', { enabled: true });
    await site.post('/wp-mem/v1/wiki/pages/' + id + '/review', { status: 'verified', note: 'Checked flight plan' });
    const canvas = await site.editor(page, id);
    const box = page.locator('[data-wp-mem-wiki-metabox]');
    await expect(box.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await canvas.getByText('Plan A.', { exact: true }).fill('Use runway B.');
    await saveWithMetabox(page);
    await expect(box.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(box.locator('[data-wp-mem-wiki-expiry]')).toHaveText('Page changed since verification.');

    const reader = await site.login('reader');
    await site.open(reader, 'read/' + id);
    const review = reader.locator('[data-wp-mem-doc-wiki]');
    await expect(review.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(review).toContainText('Page changed since verification.');
    await expect(review.locator('[data-wp-mem-wiki-action]')).toHaveCount(0);

    await site.open(page, 'wiki');
    const wiki = page.locator('[data-wp-mem-wiki-index]');
    await wiki.getByRole('tab', { name: 'All pages' }).click();
    const row = wiki.locator('tr', { hasText: 'Landing procedure' });
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(row).toContainText('Page changed since verification.');
    await site.open(page, 'read/' + id);
    await page.locator('[data-wp-mem-doc-wiki] [data-wp-mem-wiki-action="verified"]').click();
    await expect(page.locator('[data-wp-mem-doc-wiki] [data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await reader.reload();
    await expect(review.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await expect(review).not.toContainText('Page changed since verification.');
});

test('#495 a competing review shows a conflict and can be retried after refreshing (#38)', async ({ page, site, server }) => {
    const id = await site.createPage('Safety policy', 'Original text');
    await site.post(`/wp-mem/v1/wiki/pages/${id}/review`, { status: 'needs_review', note: 'Check the dates' });
    await site.open(page, 'read/' + id);
    const review = page.locator('[data-wp-mem-doc-wiki]');
    const badge = review.locator('[data-wp-mem-wiki-status-badge]');
    const verify = review.locator('[data-wp-mem-wiki-action="verified"]');
    await expect(badge).toHaveText('Needs review');

    let key;
    await test.step('Hold the first request\'s lease in WordPress while the second reviewer submits in Chromium.', async () => {
        key = `wp_mem_wiki_review_lock_${id}`;
        const claim = runWpPhp(
            server.state,
            `$value = (time() + 60) . ':' . bin2hex(random_bytes(16)); update_option('${key}', $value, false); echo $value;`,
        );
        expect(claim).toMatch(/^\d+:[a-f0-9]+$/);
        try {
            await verify.click();
            await expect(review.locator('[data-wp-mem-wiki-feedback]')).toContainText('Refresh the page');
            await expect(badge).toHaveText('Needs review');
        } finally {
            runWpPhp(server.state, `delete_option('${key}');`);
        }

        await page.reload();
        await expect(badge).toHaveText('Needs review');
        await expect(review.getByRole('textbox', { name: /Review note/i })).toHaveValue('Check the dates');
        await verify.click();
        await expect(badge).toHaveText('Verified');
    });
});

test('#495 the reader and inventory keep a manual Needs review decision during an edit (#38)', async ({ page, site, server }) => {
    const home = await site.createPage('Operations');
    const id = await site.createPage('Policy', 'Original text', { parent: home });
    await site.post(`/wp-mem/v1/wiki/pages/${home}/home`, { enabled: true });
    await site.post(`/wp-mem/v1/wiki/pages/${id}/review`, { status: 'verified' });
    runWpPhp(server.state, `
        wp_set_current_user(1);
        add_action('deleted_post_meta', static function ($metaIds, $pageId, $key) {
            if ($pageId === ${id} && $key === '_wp_mem_verified_revision') {
                wp_update_post(['ID' => $pageId, 'post_title' => 'Updated policy']);
            }
        }, 20, 3);
        WP_Mem_Feature_38_Wiki::set_review_status(${id}, 'needs_review', 'Check the dates', 1);
    `);

    const reader = await site.login('reader');
    await site.open(reader, 'read/' + id);
    const review = reader.locator('[data-wp-mem-doc-wiki]');
    await expect(review.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(review).toContainText('Check the dates');
    await expect(review).not.toContainText('Page changed since verification.');

    await site.open(page, 'wiki');
    const wiki = page.locator('[data-wp-mem-wiki-index]');
    await wiki.getByRole('tab', { name: 'All pages' }).click();
    const row = wiki.locator('tr', { hasText: 'Updated policy' });
    await expect(row.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    await expect(row).not.toContainText('Page changed since verification.');
});

test('#495 an administrator can opt into a cumulative verification threshold (#38)', async ({ page, site, server }) => {
    await site.open(page, 'admin');
    const threshold = page.getByRole('spinbutton', { name: /Verification change threshold/ });
    await expect(threshold).toHaveValue('0');
    await threshold.fill('5');
    await page.getByRole('button', { name: 'Save defaults' }).click();
    await expect(page.getByRole('button', { name: 'Save defaults' })).toBeDisabled();
    await expect.poll(async () => (await site.api('GET', '/wp-mem/v1/admin/settings')).verificationChangeThreshold).toBe(5);
    await page.reload();
    await expect(threshold).toHaveValue('5');

    let body;
    let id;
    let badge;
    await test.step('Interleave a five-byte edit with the review, then exceed the limit in a separate save.', async () => {
        body = 'a'.repeat(100);
        id = await site.createPage('Concurrent changes', body);
        runWpPhp(server.state, `
            wp_set_current_user(1);
            add_action('added_post_meta', static function ($metaId, $pageId, $key) {
                if ($pageId === ${id} && $key === '_wp_mem_wiki_review_status') {
                    wp_update_post(['ID' => $pageId, 'post_content' => get_post($pageId)->post_content . '12345']);
                }
            }, 20, 3);
            WP_Mem_Feature_38_Wiki::set_review_status(${id}, 'verified', 'Checked', 1);
        `);
        await site.open(page, 'read/' + id);
        badge = page.locator('[data-wp-mem-doc-wiki] [data-wp-mem-wiki-status-badge]');
        await expect(page.locator('article')).toContainText(body + '12345');
        await expect(badge).toHaveText('Verified');
        await site.post('/wp/v2/pages/' + id, { content: body + '123456' });
        await page.reload();
        await expect(badge).toHaveText('Needs review');
    });
});

test('#495 re-verifying during a small edit keeps the new expiry and one reminder (#38)', async ({ page, site, server }) => {
    const advanceTo = (date) => setClock(server.state, Date.parse(date) / 1000);
    advanceTo('2027-07-01T12:00:00Z');
    const body = 'a'.repeat(100);
    const id = await site.createPage('Renewing a review', body);
    await site.post('/wp-mem/v1/admin/settings', { verificationChangeThreshold: 5 });
    await site.post(`/wp-mem/v1/wiki/pages/${id}/review`, { status: 'verified', expiresAt: '2027-07-02T12:00:00Z' });
    await site.post('/wp/v2/pages/' + id, { content: body + '12345' });

    // The edit crosses 5% of the original version, but only adds one byte to the version being reviewed.
    runWpPhp(server.state, `
        wp_set_current_user(1);
        add_action('updated_post_meta', static function ($metaId, $pageId, $key) {
            if ($pageId === ${id} && $key === WP_MEM_WIKI_META_EXPIRES_AT) {
                wp_update_post(['ID' => $pageId, 'post_content' => get_post($pageId)->post_content . '6']);
            }
        }, 20, 3);
        WP_Mem_Feature_38_Wiki::set_review_status(${id}, 'verified', 'Renewed', 1, null, '2027-07-03T12:00:00Z');
    `);
    advanceTo('2027-07-02T12:00:00Z');
    expect(triggerDueWikiCron(server.state)).toHaveLength(0);
    await site.open(page, 'read/' + id);
    const review = page.locator('[data-wp-mem-doc-wiki]');
    await expect(page.locator('article')).toContainText(body + '123456');
    await expect(review.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Verified');
    await expect(review.locator('[data-wp-mem-wiki-expiry]')).toContainText('July 3, 2027');

    advanceTo('2027-07-03T12:00:00Z');
    await page.reload();
    await expect(review.locator('[data-wp-mem-wiki-status-badge]')).toHaveText('Needs review');
    expect(triggerDueWikiCron(server.state)).toEqual([expect.objectContaining({ status: 'delivered', inboxSent: true })]);
});
