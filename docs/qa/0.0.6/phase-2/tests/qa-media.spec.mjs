import { test, expect, saveEditor } from './fixtures.mjs';
import { PNG_BYTES, PDF_BYTES, VIDEO_BYTES, WAV_BYTES } from './media.mjs';

async function openListView(page) {
    const tree = page.getByRole('treegrid', { name: 'Block navigation structure' });
    if (!(await tree.isVisible())) {
        await page.getByRole('button', { name: 'Document Overview' }).click();
        await expect(tree).toBeVisible();
    }
    return tree;
}

async function multiSelectListViewRange(page, startIndex, endIndex) {
    const tree = await openListView(page);
    const items = tree.locator('a.block-editor-list-view-block-select-button');
    await items.nth(startIndex).click();
    await page.keyboard.down('Shift');
    await items.nth(endIndex).click();
    await page.keyboard.up('Shift');
    return tree;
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

async function visitPublicPage(site, id) {
    const visitor = await site.visitor();
    await visitor.goto(`/?page_id=${id}`);
    await expect(visitor.locator('#wm-sidebar')).toHaveCount(0);
    return visitor;
}

async function openBlockInserter(page) {
    const inserter = page.locator('.block-editor-inserter__menu');
    if (!(await inserter.isVisible())) {
        await page.getByRole('button', { name: 'Block Inserter' }).click();
        await expect(inserter).toBeVisible();
    }
    return inserter;
}

async function insertBlockViaInserter(page, query, optionName) {
    const inserter = await openBlockInserter(page);
    const search = inserter.getByRole('searchbox', { name: 'Search' });
    await search.fill(query);
    await inserter.getByRole('option', { name: optionName, exact: true }).first().click();
}

// #12 – Select several blocks together

async function openBlockOptions(page) {
    const toolbar = page.locator('.block-editor-block-toolbar');
    await expect(toolbar).toBeVisible();
    await toolbar.getByRole('button', { name: 'Options' }).click();
    const menu = page.getByRole('menu', { name: 'Options' });
    await expect(menu).toBeVisible();
    return menu;
}
test('#15.2 #16.1 displays inline Image, Gallery, and Video blocks in context across reader and frontend', async ({
    page,
    site,
}) => {
    const imgMain = await seedMedia(page, site, {
        name: 'arch.png',
        mimeType: 'image/png',
        buffer: PNG_BYTES,
        alt: 'System diagram',
    });
    const imgStep1 = await seedMedia(page, site, {
        name: 'step1.png',
        mimeType: 'image/png',
        buffer: PNG_BYTES,
        alt: 'Step one',
    });
    const imgStep2 = await seedMedia(page, site, {
        name: 'step2.png',
        mimeType: 'image/png',
        buffer: PNG_BYTES,
        alt: 'Step two',
    });
    const video = await seedMedia(page, site, {
        name: 'demo.webm',
        mimeType: 'video/webm',
        buffer: VIDEO_BYTES,
    });

    const audio = await seedMedia(page, site, { name: 'briefing.wav', mimeType: 'audio/wav', buffer: WAV_BYTES });
    const docs = [];
    for (const name of ['report.pdf', 'handout.pdf'])
        docs.push(await seedMedia(page, site, { name, mimeType: 'application/pdf', buffer: PDF_BYTES }));
    const content = [
        '<!-- wp:paragraph --><p>Media overview</p><!-- /wp:paragraph -->',
        `<!-- wp:image {"id":${imgMain.id}} --><figure class="wp-block-image"><img src="${imgMain.source_url}" alt="System diagram" class="wp-image-${imgMain.id}"/></figure><!-- /wp:image -->`,
        '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">' +
            `<!-- wp:image {"id":${imgStep1.id}} --><figure class="wp-block-image"><img src="${imgStep1.source_url}" alt="Step one" class="wp-image-${imgStep1.id}"/></figure><!-- /wp:image -->` +
            `<!-- wp:image {"id":${imgStep2.id}} --><figure class="wp-block-image"><img src="${imgStep2.source_url}" alt="Step two" class="wp-image-${imgStep2.id}"/></figure><!-- /wp:image -->` +
            '</figure><!-- /wp:gallery -->',
        ...docs.map(
            (f) =>
                '<!-- wp:file {"id":' +
                f.id +
                '} --><div class="wp-block-file"><a href="' +
                f.source_url +
                '">Report</a><a href="' +
                f.source_url +
                '" class="wp-block-file__button" download>Download</a></div><!-- /wp:file -->',
        ),
        '<!-- wp:audio {"id":' +
            audio.id +
            '} --><figure class="wp-block-audio"><audio controls src="' +
            audio.source_url +
            '"></audio></figure><!-- /wp:audio -->',
        `<!-- wp:video {"id":${video.id}} --><figure class="wp-block-video"><video controls src="${video.source_url}"></video></figure><!-- /wp:video -->`,
        '<!-- wp:paragraph --><p>Media summary</p><!-- /wp:paragraph -->',
    ].join('\n');

    const id = await site.createPage('Inline Media Showcase', content);

    let reader;
    let body;
    await test.step('Check wp-mem workspace reader preserves order, loads images, and renders video controls.', async () => {
        await site.open(page, `read/${id}`);
        reader = await site.login('reader');
        await site.open(reader, 'read/' + id);
        const links = reader.locator('.wm-doc-body .wp-block-file__button');
        await expect(links).toHaveCount(2);
        for (const [i, name] of ['report.pdf', 'handout.pdf'].entries()) {
            const link = links.nth(i);
            const url = await link.getAttribute('href');
            expect(new URL(url).pathname.split('/').pop()).toBe(name);
            const response = await reader.request.get(url);
            expect(response.ok()).toBe(true);
            expect((await response.body()).equals(PDF_BYTES)).toBe(true);
        }
        body = reader.locator('.wm-doc-body');
        await expect(body.getByText('Media overview')).toBeVisible();
        await expect(body.getByText('Media summary')).toBeVisible();

        const mainImg = body.locator('img[alt="System diagram"]');
        await expect(mainImg).toBeVisible();
        await expect.poll(() => mainImg.evaluate((el) => el.complete && el.naturalWidth > 0)).toBe(true);

        const galleryImgs = body.locator('.wp-block-gallery img');
        await expect(galleryImgs).toHaveCount(2);
        await expect(galleryImgs.nth(0)).toHaveAttribute('alt', 'Step one');
        await expect(galleryImgs.nth(1)).toHaveAttribute('alt', 'Step two');

        await expect(body.locator('audio[controls]')).toHaveJSProperty('duration', 0.2);
        const videoEl = body.locator('video[controls]');
        await expect(videoEl).toBeVisible();
        await expect(videoEl).toHaveAttribute('src', video.source_url);
        await expect(videoEl).toHaveJSProperty('videoWidth', 32);

        // Confirm relative document order in DOM: overview < mainImg < gallery < video < summary.
        const ordered = await body.evaluate((root) => {
            const nodes = [
                root.querySelector('p'),
                root.querySelector('img[alt="System diagram"]'),
                root.querySelector('.wp-block-gallery'),
                root.querySelector('.wp-block-file'),
                root.querySelector('audio[controls]'),
                root.querySelector('video[controls]'),
                root.querySelectorAll('p')[1],
            ];
            return nodes.every(
                (n, i) =>
                    Boolean(n) &&
                    (i === 0 || Boolean(nodes[i - 1].compareDocumentPosition(n) & Node.DOCUMENT_POSITION_FOLLOWING)),
            );
        });
        expect(ordered).toBe(true);

        // Check public frontend renders all media blocks as well.
        const frontPage = await visitPublicPage(site, id);
        await expect(frontPage.locator('img[alt="System diagram"]')).toBeVisible();
        await expect(frontPage.locator('.wp-block-gallery img')).toHaveCount(2);
        await expect(frontPage.locator('video[controls]')).toBeVisible();
    });
});
test('#11.1 reorders blocks by dragging in List View and preserves nested toggle content', async ({
    page,
    site,
}) => {
    const image = await seedMedia(page, site, { name: 'figure.png', mimeType: 'image/png', buffer: PNG_BYTES });
    const content = [
        '<!-- wp:heading --><h2 class="wp-block-heading">Annual Report</h2><!-- /wp:heading -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Q1 target</li><!-- /wp:list-item --><!-- wp:list-item --><li>Q2 target</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:details --><details class="wp-block-details"><summary>Notes</summary><!-- wp:paragraph --><p>Nested detail.</p><!-- /wp:paragraph --></details><!-- /wp:details -->',
        '<!-- wp:image {"id":' +
            image.id +
            '} --><figure class="wp-block-image"><img src="' +
            image.source_url +
            '" alt="Figure" class="wp-image-' +
            image.id +
            '"/></figure><!-- /wp:image -->',
    ].join('\n');
    const id = await site.createPage('Drag List View', content);

    const canvas = await site.editor(page, id);
    await page.getByRole('button', { name: 'Document Overview' }).click();

    const listView = page.getByRole('treegrid', { name: 'Block navigation structure' });
    await expect(listView).toBeVisible();

    const listRow = listView.getByRole('link', { name: /^List$/ }).first();
    const closingRow = listView.getByRole('link', { name: /^Image$/ }).first();
    await expect(listRow).toBeVisible();
    await expect(closingRow).toBeVisible();

    const closingBox = await closingRow.boundingBox();
    expect(closingBox).not.toBeNull();

    let body;
    await test.step('Drag the List block below the Image in List View.', async () => {
        await listRow.dragTo(closingRow, {
            targetPosition: { x: Math.round(closingBox.width / 2), y: Math.max(1, Math.round(closingBox.height - 2)) },
        });

        await expect
            .poll(async () =>
                canvas
                    .locator('.is-root-container > [data-block]')
                    .evaluateAll((els) => els.map((el) => el.getAttribute('data-type'))),
            )
            .toEqual(['core/heading', 'core/details', 'core/image', 'core/list']);

        await saveEditor(page);

        await site.open(page, `read/${id}`);
        body = page.locator('.wm-doc-body');
        await expect(body.locator('> *').first()).toBeVisible();
        const order = await body.locator('> *').evaluateAll((els) => els.map((el) => el.tagName.toLowerCase()));
        expect(order).toEqual(['h2', 'details', 'figure', 'ul']);
        await expect(body.locator('details summary')).toHaveText('Notes');
        await body.locator('details summary').click();
        await expect(body.locator('details')).toContainText('Nested detail.');
        await expect(body.locator('ul li')).toHaveText(['Q1 target', 'Q2 target']);
    });
});
test('#19.2 saves an unsynced pattern in Gutenberg and creates independent pages from it', async ({
    page,
    site,
}) => {
    const templateSeed =
        '<!-- wp:group --><div class="wp-block-group">' +
        '<!-- wp:heading --><h2>Agenda</h2><!-- /wp:heading -->' +
        '<!-- wp:paragraph --><p>Add discussion topics here.</p><!-- /wp:paragraph -->' +
        '<!-- wp:list --><ul><li>Wins</li><li>Blockers</li></ul><!-- /wp:list -->' +
        '</div><!-- /wp:group -->';
    const sourceId = await site.createPage('Agenda Template Source', templateSeed);
    const sprint14Id = await site.createPage('Sprint 14 Agenda');
    const sprint15Id = await site.createPage('Sprint 15 Agenda');

    await test.step('Save the Group block as an unsynced pattern named "Weekly Meeting Agenda".', async () => {
        const sourceCanvas = await site.editor(page, sourceId);
        await expect(sourceCanvas.getByText('Add discussion topics here.')).toBeVisible();

        const tree = await openListView(page);
        await tree.locator('a.block-editor-list-view-block-select-button').first().click();

        await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Options' }).click();
        await page.getByRole('menuitem', { name: 'Create pattern' }).click();

        const modal = page.getByRole('dialog');
        await expect(modal).toBeVisible();
        await modal.getByLabel('Name').fill('Weekly Meeting Agenda');

        const syncedToggle = modal.getByLabel('Synced');
        if (await syncedToggle.isChecked()) {
            await syncedToggle.uncheck();
        }
        const patternSave = page.waitForResponse(
            (res) =>
                decodeURIComponent(res.url()).includes('/wp/v2/blocks') &&
                res.request().method() === 'POST' &&
                res.ok(),
        );
        await modal.getByRole('button', { name: 'Add' }).click();
        await patternSave;
        await expect(modal).toBeHidden();

    });
    await test.step('Insert "Weekly Meeting Agenda" into Sprint 14 Agenda and customize its paragraph.', async () => {
        const canvas14 = await site.editor(page, sprint14Id);
        const inserter14 = await openBlockInserter(page);
        await inserter14.getByRole('searchbox', { name: 'Search' }).fill('Weekly Meeting Agenda');
        await inserter14.getByRole('option', { name: 'Weekly Meeting Agenda' }).first().click();

        const topic14 = canvas14.locator('p', { hasText: 'Add discussion topics here.' });
        await expect(topic14).toBeVisible();
        await topic14.click();
        await page.keyboard.press('ControlOrMeta+a');
        await page.keyboard.insertText('Review Q4 launch readiness.');
        await saveEditor(page);

    });
    await test.step('Insert the same unsynced pattern into Sprint 15 Agenda without modifying it.', async () => {
        const canvas15 = await site.editor(page, sprint15Id);
        const inserter15 = await openBlockInserter(page);
        await inserter15.getByRole('searchbox', { name: 'Search' }).fill('Weekly Meeting Agenda');
        await inserter15.getByRole('option', { name: 'Weekly Meeting Agenda' }).first().click();
        await expect(canvas15.getByText('Add discussion topics here.')).toBeVisible();
        await saveEditor(page);

    });
    let last;
    await test.step('Verify both pages are completely independent in wp-mem workspace reader.', async () => {
        await site.open(page, `read/${sprint14Id}`);
        await expect(page.locator('.wm-doc-body')).toContainText('Review Q4 launch readiness.');
        await expect(page.locator('.wm-doc-body')).not.toContainText('Add discussion topics here.');

        await site.open(page, `read/${sprint15Id}`);
        await expect(page.locator('.wm-doc-body')).toContainText('Add discussion topics here.');
        await expect(page.locator('.wm-doc-body')).not.toContainText('Review Q4 launch readiness.');
        last = await site.createPage('Agenda for sprint 16');
        const fresh = await site.editor(page, last);
        const ins = await openBlockInserter(page);
        await ins.getByRole('searchbox', { name: 'Search' }).fill('Weekly Meeting Agenda');
        await ins.getByRole('option', { name: 'Weekly Meeting Agenda' }).first().click();
        await expect(fresh.getByText('Add discussion topics here.')).toBeVisible();
        await expect(fresh.getByText('Review Q4 launch readiness.')).toHaveCount(0);
    });
});

for (const kind of ['paragraph', 'list', 'image'])
    test('#9.1 #9.2 copy, paste, duplicate, move and delete ' + kind, async ({ page, context, site }) => {
        await context.grantPermissions(['clipboard-read', 'clipboard-write']);
        const image = await seedMedia(page, site, { name: 'mark.png', mimeType: 'image/png', buffer: PNG_BYTES });
        const markup = {
            paragraph: '<!-- wp:paragraph --><p><strong>Alpha</strong> beta</p><!-- /wp:paragraph -->',
            list: '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Alpha beta</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
            image:
                '<!-- wp:image {"id":' +
                image.id +
                '} --><figure class="wp-block-image"><img src="' +
                image.source_url +
                '" alt="Figure" class="wp-image-' +
                image.id +
                '"/></figure><!-- /wp:image -->',
        };
        const id = await site.createPage(
            'Actions',
            [
                markup[kind],
                '<!-- wp:heading --><h2 class="wp-block-heading">Remain here</h2><!-- /wp:heading -->',
                '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->',
            ].join('\n'),
        );
        const canvas = await site.editor(page, id);
        const t = canvas.locator(
            '[data-type="core/' + kind + '"]',
            kind === 'paragraph' ? { hasText: 'Alpha beta' } : {},
        );
        const select = async (i) => {
            const el = t.nth(i);
            if (kind === 'list') {
                await el.locator('li').first().click();
                await page.getByRole('button', { name: 'Select parent block: List' }).click();
            } else await (kind === 'image' ? el.locator('img') : el).click();
        };
        const action = async (re) => {
            const m = await openBlockOptions(page);
            await m.getByRole('menuitem', { name: re }).click();
        };
        await select(0);
        await action(/^Copy(?!\s+(styles|link))\b/i);
        await expect(page.locator('.components-snackbar').first()).toContainText(/Copied/i);
        await page.keyboard.press('Escape');
        await canvas.locator('p[data-type="core/paragraph"]').last().click();
        await page.keyboard.press('ControlOrMeta+v');
        await expect(t).toHaveCount(2);
        await select(0);
        await action(/Duplicate/);
        await expect(t).toHaveCount(3);
        await select(1);
        await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Move down' }).click();
        const roots = canvas.locator('.is-root-container > [data-block]');
        await expect(roots.nth(1)).toHaveAttribute('data-type', 'core/heading');
        for (const i of [2, 1]) {
            await select(i);
            await action(/^Delete/);
            await expect(t).toHaveCount(i);
        }
        await saveEditor(page);
        await site.open(page, 'read/' + id);
        const body = page.locator('.wm-doc-body');
        await expect(body.locator('h2')).toHaveText('Remain here');
        if (kind === 'image') {
            await expect(body.locator('img')).toHaveAttribute('src', image.source_url);
        } else
            await expect(body.locator(kind === 'list' ? 'li' : 'p strong')).toHaveText(
                kind === 'list' ? 'Alpha beta' : 'Alpha',
            );
    });
