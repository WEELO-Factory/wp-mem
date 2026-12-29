import { test, expect, saveEditor } from './fixtures.mjs';

function paragraphBlock(text, attrs = {}) {
    const json = Object.keys(attrs).length ? ' ' + JSON.stringify(attrs) : '';
    const idAttr = attrs.anchor ? ` id="${attrs.anchor}"` : '';
    return `<!-- wp:paragraph${json} -->\n<p${idAttr}>${text}</p>\n<!-- /wp:paragraph -->`;
}

function headingBlock(text, level = 2, attrs = {}) {
    const merged = { ...(level === 2 ? {} : { level }), ...attrs };
    const json = Object.keys(merged).length ? ' ' + JSON.stringify(merged) : '';
    const idAttr = attrs.anchor ? ` id="${attrs.anchor}"` : '';
    return `<!-- wp:heading${json} -->\n<h${level} class="wp-block-heading"${idAttr}>${text}</h${level}>\n<!-- /wp:heading -->`;
}

async function openQuickEdit(page, postId) {
    const row = page.locator(`#post-${postId}`);
    await expect(row).toBeVisible();
    await row.hover();
    await row.locator('button.editinline').click();
    const inlineRow = page.locator(`#edit-${postId}`);
    await expect(inlineRow).toBeVisible();
    return inlineRow;
}

async function saveQuickEdit(page, postId) {
    const inlineRow = page.locator(`#edit-${postId}`);
    await inlineRow.locator('button.save').click();
    await expect(inlineRow).toBeHidden();
}
async function openBlockOptionsMenu(page, blockLocator) {
    await blockLocator.click();
    const optionsBtn = page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Options' });
    await expect(optionsBtn).toBeVisible();
    await optionsBtn.click();
}

function sidebarPanel(page, title) {
    return page
        .locator('#wm-sidebar .components-panel__body')
        .filter({ has: page.locator('.components-panel__body-title', { hasText: new RegExp(`^${title}$`) }) });
}

function treeRow(page, title) {
    return page.locator('#wm-tree [data-wm-action="tree-open"]').filter({ hasText: new RegExp(`^${title}$`) });
}

async function reloadWorkspace(page) {
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
}
async function seedMedia(page, site, { name, mimeType, buffer, alt = '' }) {
    if (!(await page.locator('#wm-sidebar').isVisible())) {
        await site.open(page, 'home');
    }
    return page.evaluate(
        async ({ name: fileName, mimeType: type, bytes, altText }) => {
            const form = new FormData();
            form.append('file', new File([new Uint8Array(bytes)], fileName, { type }));
            if (altText) form.append('alt_text', altText);
            return window.wp.apiFetch({
                path: '/wp/v2/media',
                method: 'POST',
                body: form,
            });
        },
        { name, mimeType, bytes: Array.from(buffer), altText: alt },
    );
}

import { PNG_BYTES } from './media.mjs';
for (const pretty of [false, true]) {
    const mode = pretty ? 'pretty' : 'plain';
    test('#22.1 #22.2 #25.1 #25.2 follow saved index links before and after a parent change with ' +
        mode + ' permalinks', async ({ page, site }) => {
        if (pretty) {
            await page.goto('/wp-admin/options-permalink.php');
            await page.locator('input[name="selection"][value$="/%postname%/"]').last().check();
            await page.locator('#submit').click();
        }
        const old = await site.createPage('Library'),
            next = await site.createPage('Staff');
        const get = (id) => site.api('GET', '/wp/v2/pages/' + id);
        const first = await get(
            await site.createPage('Video guide', paragraphBlock('Outputs and settings'), { parent: old }),
        );
        const second = await get(
            await site.createPage('Audio guide', paragraphBlock('Volume and gain'), { parent: old }),
        );
        if (pretty) expect(first.link).toContain('/library/');
        expect(first.parent).toBe(old);
        expect(second.parent).toBe(old);
        const index = old;
        await site.post('/wp/v2/pages/' + index, {
            content: [
                '<!-- wp:navigation {"overlayMenu":"never"} -->',
                '<!-- wp:navigation-link ' +
                    JSON.stringify({
                        label: 'Video guide',
                        id: first.id,
                        type: 'page',
                        kind: 'post-type',
                        url: first.link,
                    }) +
                    ' /-->',
                '<!-- /wp:navigation -->',
                '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' +
                    second.link +
                    '">Audio guide</a></div><!-- /wp:button --></div><!-- /wp:buttons -->',
            ].join('\n'),
        });
        const reader = await site.login('reader');
        const follow = async (title, expected) => {
            await reader.goto('/?page_id=' + index);
            const l = reader.locator('main').getByRole('link', { name: title, exact: true }).first();
            await expect(l).toBeVisible();
            for (let i = 0; i < 38 && !(await l.evaluate((x) => x === document.activeElement)); i++)
                await reader.keyboard.press('Tab');
            await expect(l).toBeFocused();
            await reader.keyboard.press('Enter');
            await expect(reader.locator('main')).toContainText(expected);
        };
        await follow('Video guide', 'Outputs and settings');
        await follow('Audio guide', 'Volume and gain');
        await page.goto('/wp-admin/edit.php?post_type=page');
        const edit = await openQuickEdit(page, first.id);
        await edit.locator('select[name="post_parent"]').selectOption(String(next));
        await saveQuickEdit(page, first.id);
        await site.open(page, 'read/' + first.id);
        await expect(page.locator('#wm-breadcrumbs')).toContainText('Staff');
        const moved = await get(first.id);
        expect(moved.parent).toBe(next);
        if (pretty) expect(moved.link).not.toBe(first.link);
        else expect(moved.link).toBe(first.link);
        const res = await reader.goto(first.link);
        expect(res.status()).toBe(200);
        if (pretty) expect(new URL(reader.url()).pathname).toBe(new URL(moved.link).pathname);
        await expect(reader.locator('main')).toContainText('Outputs and settings');
        await follow('Video guide', 'Outputs and settings');
        await follow('Audio guide', 'Volume and gain');
    });
}
test('#23.1 duplicates a nested page from Pages list preserving blocks, parent, excerpt, and regenerating block IDs', async ({
    page,
    site,
}) => {
    const parentId = await site.createPage('Projects', paragraphBlock('All projects.'));
    const media = await seedMedia(page, site, { name: 'brief.png', mimeType: 'image/png', buffer: PNG_BYTES });
    const nestedContent = [
        '<!-- wp:image {"id":' +
            media.id +
            '} --><figure class="wp-block-image"><img src="' +
            media.source_url +
            '" alt="Brief"/></figure><!-- /wp:image -->',
        paragraphBlock('Deliver the onboarding refresh by August.'),
        '<!-- wp:group {"layout":{"type":"constrained"}} -->',
        '<div class="wp-block-group">',
        headingBlock('Milestones', 2),
        paragraphBlock('Beta opens July 15.'),
        '</div>',
        '<!-- /wp:group -->',
    ].join('\n');

    const sourceId = await site.createPage('Q3 Brief', nestedContent, {
        parent: parentId,
        excerpt: 'Scope and timeline for the Q3 launch.',
        comment_status: 'closed',
    });

    const sourceBefore = await site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`);
    const sourceBlockIds = [...sourceBefore.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
    expect(sourceBlockIds.length).toBeGreaterThanOrEqual(3);

    await page.goto('/wp-admin/edit.php?post_type=page');
    const row = page.locator(`#post-${sourceId}`);
    await row.hover();
    await row.getByRole('link', { name: /Duplicate.*Q3 Brief/i }).click();

    await page.waitForURL(/\/wp-admin\/post\.php\?post=\d+&action=edit/);
    const copyId = Number(new URL(page.url()).searchParams.get('post'));
    expect(copyId).toBeGreaterThan(0);
    expect(copyId).not.toBe(sourceId);

    const copyData = await site.api('GET', `/wp/v2/pages/${copyId}?context=edit`);
    expect(copyData.title.raw).toBe('Copy of Q3 Brief');
    expect(copyData.status).toBe('draft');
    expect(copyData.parent).toBe(parentId);
    expect(copyData.excerpt.raw).toBe('Scope and timeline for the Q3 launch.');
    expect(copyData.comment_status).toBe('closed');
    expect(copyData.content.raw).toContain('Deliver the onboarding refresh by August.');
    expect(copyData.content.raw).toContain('Milestones');
    expect(copyData.content.raw).toContain('Beta opens July 15.');

    expect(copyData.content.raw).toContain(media.source_url);
    await site.open(page, 'read/' + copyId);
    await expect(page.locator('.wm-doc-body img[alt=Brief]')).toHaveJSProperty('complete', true);
    expect(await page.locator('.wm-doc-body img[alt=Brief]').evaluate((el) => el.naturalWidth)).toBeGreaterThan(0);
    await test.step('Block IDs must be freshly generated so duplicated blocks don\'t collide with the source.', async () => {
        const copyBlockIds = [...copyData.content.raw.matchAll(/"wpMemBlockId":"([^"]+)"/g)].map((m) => m[1]);
        expect(copyBlockIds.length).toBeGreaterThanOrEqual(3);
        for (const id of copyBlockIds) {
            expect(sourceBlockIds).not.toContain(id);
        }

        // Original page stays published and unchanged.
        const sourceAfter = await site.api('GET', `/wp/v2/pages/${sourceId}?context=edit`);
        expect(sourceAfter.status).toBe('publish');
        expect(sourceAfter.title.raw).toBe('Q3 Brief');
    });
});
test('#27.2 preserves manual HTML anchors and keeps block deep links stable after reordering blocks', async ({
    page,
    site,
}) => {
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);

    const pageId = await site.createPage(
        'Pricing',
        [
            headingBlock('Pricing FAQ', 2, { anchor: 'pricing-faq' }),
            ...Array.from({ length: 48 }, (_, i) => paragraphBlock('Section ' + i)),
            paragraphBlock('Annual plans include a 20 percent discount.'),
        ].join('\n'),
    );

    const canvas = await site.editor(page, pageId);

    // Heading with manual anchor preserves #pricing-faq.
    await openBlockOptionsMenu(page, canvas.locator('h2', { hasText: 'Pricing FAQ' }));
    await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
    const headingUrl = await page.evaluate(() => navigator.clipboard.readText());
    expect(new URL(headingUrl).hash).toBe('#pricing-faq');

    let discountPara;
    let paraUrl;
    let paraAnchor;
    let reader;
    await test.step('Paragraph without manual anchor gets a persistent #block-b-... deep link.', async () => {
        discountPara = canvas.locator('p', { hasText: 'Annual plans include a 20 percent discount.' });
        await openBlockOptionsMenu(page, discountPara);
        await page.getByRole('menuitem', { name: 'Copy link', exact: true }).click();
        paraUrl = await page.evaluate(() => navigator.clipboard.readText());
        paraAnchor = new URL(paraUrl).hash.slice(1);
        expect(paraAnchor).toMatch(/^block-b-[a-z0-9]+$/i);

        reader = await site.login('reader');
        await reader.goto(paraUrl);
        await expect(reader.locator('#' + paraAnchor)).toHaveText('Annual plans include a 20 percent discount.');
        await expect.soft(reader.locator('#' + paraAnchor)).toBeInViewport({ timeout: 2600 });
        console.log(
            'arrival',
            new URL(reader.url()).hash.startsWith('#/read/'),
            await reader.locator('#' + paraAnchor).evaluate((e) => Math.round(e.getBoundingClientRect().top)),
        );
        await reader.goto('about:blank');
        await page.bringToFront();
    });
    await test.step('Insert a new block before the discount paragraph and save to shift block positions.', async () => {
        await openBlockOptionsMenu(page, discountPara);
        await page.getByRole('menuitem', { name: 'Add before' }).click();
        const insertedPara = canvas.locator('[data-type="core/paragraph"]').nth(48);
        await insertedPara.fill('Updated pricing takes effect in April.');
        await expect(insertedPara).toHaveText('Updated pricing takes effect in April.');
        await saveEditor(page);

        await reader.goto(paraUrl);
        await expect(reader.locator('#' + paraAnchor)).toHaveText('Annual plans include a 20 percent discount.');
        await expect.soft(reader.locator('#' + paraAnchor)).toBeInViewport({ timeout: 2600 });
        console.log(
            'arrival',
            new URL(reader.url()).hash.startsWith('#/read/'),
            await reader.locator('#' + paraAnchor).evaluate((e) => Math.round(e.getBoundingClientRect().top)),
        );
        await expect(reader.locator('#wm-content')).toContainText('Updated pricing takes effect in April.');
    });
});

test('#29.1 #33.1 expand, collapse and capture while editing without dropping unsaved text', async ({
    page,
    site,
}) => {
    const a = await site.createPage('Systems');
    await site.createPage('Diagram', '', { parent: a });
    const id = await site.createPage('Current draft', paragraphBlock('Keep this work'));
    await site.open(page, 'edit/' + id);
    const frame = page.frameLocator('iframe.wm-editor').frameLocator('iframe[name="editor-canvas"]');
    const p = frame.locator('p[data-type="core/paragraph"]').first();
    await p.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' in progress');
    for (const action of ['Expand', 'Collapse']) {
        await page.getByRole('button', { name: action + ' Systems' }).click();
        await expect(treeRow(page, 'Diagram')).toHaveCount(action === 'Expand' ? 1 : 0);
    }
    await page.locator('#wm-sidebar [data-wm-action=capture]').click();
    const d = page.getByRole('dialog', { name: 'Quick capture' });
    await d.getByLabel('Title').fill('Revisit scope');
    await d.getByLabel('Details').fill('Cross check');
    await d.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(d).toBeHidden();
    await expect(sidebarPanel(page, 'Personal')).toContainText('Revisit scope');
    await expect(page).toHaveURL(new RegExp('/edit/' + id + '$'));
    await expect(p).toHaveText('Keep this work in progress');
});
test('#33.2 captures a task with due date into a chosen database without leaving the current page', async ({
    page,
    site,
}) => {
    const specId = await site.createPage('API Spec', '<p>Spec content.</p>');
    const launchDb = await site.post('/wp-mem/v1/databases', { title: 'Q2 Launch' });
    const onboardingDb = await site.post('/wp-mem/v1/databases', { title: 'Onboarding' });
    const launchDbId = launchDb.database?.id ?? launchDb.id;
    const onboardingDbId = onboardingDb.database?.id ?? onboardingDb.id;

    await site.open(page, `read/${specId}`);
    await expect(page.locator('#wm-content h1')).toHaveText('API Spec');

    await page.locator('#wm-content h1').click();
    await page.keyboard.press('Control+Shift+K');
    const dialog = page.getByRole('dialog', { name: 'Quick capture' });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('radio', { name: 'Task' }).check();
    await expect(dialog.getByRole('radio', { name: 'Task' })).toBeChecked();
    await expect(dialog).not.toContainText('draft page under Personal');
    await dialog.getByLabel('Title').fill('Finalize DNS cutover');
    await dialog.getByLabel('Details').fill('Verify TTL 24 hours ahead.');
    await expect(dialog.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();

    await dialog.getByLabel('Database').selectOption(String(launchDbId));
    await dialog.getByLabel('Due date').fill('2026-06-15');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();

    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${specId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('API Spec');

    const snackbar = page.locator('.wm-notifications');
    await expect(snackbar).toContainText('Saved “Finalize DNS cutover”.');

    await sidebarPanel(page, 'Databases').getByRole('button', { name: 'Q2 Launch', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${launchDbId}$`));
    await expect(page.locator('#wm-content')).toContainText('Finalize DNS cutover');
    await expect(page.locator('#wm-content')).toContainText('To do');
    await expect(page.locator('#wm-content')).toContainText('2026-06-15');

    const rows = (await site.api('GET', '/wp-mem/v1/databases/' + launchDbId)).records.filter(
        (r) => r.title === 'Finalize DNS cutover',
    );
    expect(rows).toHaveLength(1);
    const record = (await site.api('GET', '/wp-mem/v1/databases/' + launchDbId + '/records/' + rows[0].id)).record;
    console.log('capture response', Object.keys(record), record.fields.notes);
    expect(JSON.stringify(record)).toContain('Verify TTL 24 hours ahead.');
    await sidebarPanel(page, 'Databases').getByRole('button', { name: 'Onboarding', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${onboardingDbId}$`));
    await expect(page.locator('#wm-content')).toContainText('Onboarding');
    await expect(page.locator('#wm-content')).not.toContainText('Finalize DNS cutover');
});
test('#34.1 #34.2 highlights matches across blocks and steps forward and backward with wraparound', async ({
    page,
    site,
}) => {
    const id = await site.createPage(
        'Release Guide',
        [
            '<!-- wp:heading --><h2>Release checklist</h2><!-- /wp:heading -->',
            '<!-- wp:paragraph --><p>Confirm the release notes and release date.</p><!-- /wp:paragraph -->',
            ...Array.from({ length: 120 }, (_, i) => paragraphBlock('Context ' + i)),
            '<!-- wp:list --><ul><li>Announce the release in team chat.</li></ul><!-- /wp:list -->',
        ].join('\n'),
    );

    await site.open(page, `read/${id}`);
    await page.getByRole('button', { name: 'Find in page' }).click();

    const findBar = page.locator('.wm-find');
    await expect(findBar).toBeVisible();
    const input = findBar.getByRole('searchbox', { name: 'Find in page' });
    await expect(input).toBeFocused();

    await input.fill('release');
    const marks = page.locator('.wm-doc-body mark');
    await expect(marks).toHaveCount(4);
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');
    await expect(marks.nth(0)).toHaveAttribute('aria-current', 'true');
    await expect(marks.nth(0)).toHaveText('Release');

    await findBar.getByRole('button', { name: 'Next match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('2 / 4');
    await expect(marks.nth(1)).toHaveAttribute('aria-current', 'true');
    await expect(marks.nth(0)).not.toHaveAttribute('aria-current', 'true');

    await findBar.getByRole('button', { name: 'Previous match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');
    await expect(marks.nth(0)).toHaveAttribute('aria-current', 'true');

    await findBar.getByRole('button', { name: 'Previous match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('4 / 4');
    await expect(marks.nth(3)).toHaveAttribute('aria-current', 'true');

    await findBar.getByRole('button', { name: 'Next match' }).click();
    await expect(findBar.getByRole('status')).toHaveText('1 / 4');
    await expect(marks.nth(0)).toHaveAttribute('aria-current', 'true');
    await input.fill('not-in-this-long-document');
    await expect(marks).toHaveCount(0);
    console.log('no match', await findBar.innerText());
    await input.press('Escape');
    await expect(findBar).toBeHidden();
    await expect(page.locator('.wm-doc-body')).toContainText('Context 119');
    await expect(page.locator('.wm-doc-body mark')).toHaveCount(0);
});
test('#35.1 searches across pages, comments, and database records and opens a matching item', async ({
    page,
    site,
}) => {
    const guideId = await site.createPage('Storage Migration Guide', '<p>Step-by-step migration checklist.</p>', {
        comment_status: 'open',
    });
    const archId = await site.createPage('Architecture Notes', '<p>System topology overview.</p>', {
        comment_status: 'open',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${archId}/comments`, {
        content: 'We need a rollback plan for the migration window.',
    });
    const createdDb = await site.post('/wp-mem/v1/databases', { title: 'Ops Tracker' });
    const dbId = createdDb.database?.id ?? createdDb.id;
    const createdRecord = await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'Cutover Runbook',
        content: '<p>Verify migration metrics before switching traffic.</p>',
    });
    const recordId = createdRecord.record.id;

    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();

    const modal = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(modal).toBeVisible();
    await modal.getByRole('searchbox', { name: 'Search' }).fill('migration');

    const results = modal.getByRole('menu', { name: 'Results and actions' });
    await expect(results).toContainText('Storage Migration Guide');
    await expect(results).toContainText('Architecture Notes');
    await expect(results).toContainText('rollback plan for the migration window');
    await expect(results).toContainText('Cutover Runbook');

    await results.getByRole('menuitem', { name: /Cutover Runbook/ }).click();
    await expect(modal).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/read/${recordId}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Cutover Runbook');
    for (const [title, correct] of [
        ['Storage Migration Guide', guideId],
        ['Architecture Notes', archId],
    ]) {
        await page.locator('#wm-sidebar [data-wm-action="search"]').click();
        await modal.getByRole('searchbox', { name: 'Search' }).fill('migration');
        await results.getByRole('menuitem', { name: new RegExp(title) }).click();
        await expect(page).toHaveURL(new RegExp('/read/' + correct + '$'));
        await expect(page.locator('#wm-content h1')).toHaveText(title);
    }
    await expect(page.getByText('We need a rollback plan for the migration window.', { exact: false })).toBeVisible(
        { timeout: 2000 },
    );
});
test('#38.1 configures a wiki root and displays categorized pages by section with paths and counts', async ({
    page,
    site,
}) => {
    const rootId = await site.createPage('Engineering Wiki');
    const guideId = await site.createPage('Deployment Guide', '<p>Deploy steps.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    const policyId = await site.createPage('Security Policy', '<p>Security rules.</p>', {
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'policy' },
    });
    const archId = await site.createPage('Architecture', '<p>Overview.</p>', { parent: rootId });
    const decisionId = await site.createPage('ADR 001 Cache', '<p>Cache choice.</p>', {
        parent: archId,
        meta: { _wp_mem_wiki_category: 'decision' },
    });
    await site.createPage('Scratchpad', '<p>Unrelated notes.</p>', {
        meta: { _wp_mem_wiki_category: 'guide' },
    });

    await page.goto('/wp-admin/edit.php?post_type=page&page=wp-mem-wiki');
    const root = page.locator('[data-wp-mem-wiki-index]');
    await expect(root.locator('h1')).toHaveText('Team Wiki');

    await root.locator('#wp-mem-wiki-root-select').selectOption(String(rootId));
    await root.getByRole('button', { name: 'Save wiki root', exact: true }).click();

    await expect(root.locator('[data-wp-mem-wiki-feedback]')).toHaveText('Wiki root updated.');
    await expect(root.locator('[data-wp-mem-wiki-total]')).toHaveText('3');
    await expect(root.locator('[data-wp-mem-wiki-verified]')).toHaveText('0');
    await expect(root.locator('[data-wp-mem-wiki-needs-review]')).toHaveText('0');

    const guides = root.locator('[data-wp-mem-wiki-section="guides"]');
    const policies = root.locator('[data-wp-mem-wiki-section="policies"]');
    const decisions = root.locator('[data-wp-mem-wiki-section="decisions"]');

    await expect(guides.locator(`[data-wp-mem-wiki-row="${guideId}"]`)).toContainText('Deployment Guide');
    await expect(guides.locator(`[data-wp-mem-wiki-row="${guideId}"]`)).toContainText(
        'Engineering Wiki / Deployment Guide',
    );
    await expect(policies.locator(`[data-wp-mem-wiki-row="${policyId}"]`)).toContainText('Security Policy');
    await expect(decisions.locator(`[data-wp-mem-wiki-row="${decisionId}"]`)).toContainText(
        'Engineering Wiki / Architecture / ADR 001 Cache',
    );
    await expect(guides).not.toContainText('Scratchpad');
    await expect(policies).not.toContainText('Scratchpad');
    await expect(decisions).not.toContainText('Scratchpad');

    await page.reload();
    await expect(root.locator('[data-wp-mem-wiki-total]')).toHaveText('3');
    await expect(guides.locator(`[data-wp-mem-wiki-row="${guideId}"]`)).toBeVisible();
    await expect(decisions.locator(`[data-wp-mem-wiki-row="${decisionId}"]`)).toBeVisible();

    for (const [id, title, copy] of [
        [guideId, 'Deployment Guide', 'Deploy steps.'],
        [policyId, 'Security Policy', 'Security rules.'],
        [decisionId, 'ADR 001 Cache', 'Cache choice.'],
    ]) {
        await root
            .locator('[data-wp-mem-wiki-row="' + id + '"]')
            .getByRole('link', { name: title, exact: true })
            .click();
        await expect(page.locator('main')).toContainText(copy);
        await page.goBack();
    }
});
