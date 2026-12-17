import { readFileSync } from 'node:fs';
import { test, expect, saveEditor } from './fixtures.mjs';

// Minimal valid binary assets so uploads pass WordPress MIME inspection and browser rendering.
const PNG_BYTES = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=',
    'base64'
);

const PDF_BYTES = Buffer.from(
    '%PDF-1.4\n' +
        '1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
        '2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n' +
        '3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\n' +
        'xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \n' +
        'trailer<</Size 4/Root 1 0 R>>\nstartxref\n170\n%%EOF\n'
);

// A quarter-second, silent 32x32 VP8 clip. Verify the browser can decode it.
const VIDEO_BYTES = readFileSync(new URL('./media/blue.webm', import.meta.url));

function makeWavBytes() {
    const dataLen = 1600;
    const wav = Buffer.alloc(44 + dataLen);
    wav.write('RIFF', 0);
    wav.writeUInt32LE(36 + dataLen, 4);
    wav.write('WAVEfmt ', 8);
    wav.writeUInt32LE(16, 16);
    wav.writeUInt16LE(1, 20);
    wav.writeUInt16LE(1, 22);
    wav.writeUInt32LE(8000, 24);
    wav.writeUInt32LE(8000, 28);
    wav.writeUInt16LE(1, 32);
    wav.writeUInt16LE(8, 34);
    wav.write('data', 36);
    wav.writeUInt32LE(dataLen, 40);
    wav.fill(128, 44);
    return wav;
}

const WAV_BYTES = makeWavBytes();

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
        { name, mimeType, bytes: Array.from(buffer), altText: alt }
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

// ---------------------------------------------------------------------------
// #12 – Select several blocks together
// ---------------------------------------------------------------------------

test('#12 moves a multi-block selection together and persists the new order', async ({ page, site }) => {
    const content = [
        '<!-- wp:paragraph --><p>Intro paragraph</p><!-- /wp:paragraph -->',
        '<!-- wp:heading --><h2>Goals section</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Ship v1 milestone</p><!-- /wp:paragraph -->',
        '<!-- wp:paragraph --><p>Next steps</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Multi-Block Move', content);

    const canvas = await site.editor(page, id);
    await expect(canvas.getByText('Goals section')).toBeVisible();

    // Select both the Goals heading (index 1) and Ship v1 paragraph (index 2) together.
    await multiSelectListViewRange(page, 1, 2);
    await expect(canvas.locator('.is-multi-selected')).toHaveCount(2);

    // Move the entire selected range down past "Next steps".
    const toolbar = page.locator('.block-editor-block-toolbar');
    await toolbar.getByRole('button', { name: 'Move down' }).click();

    await saveEditor(page);

    // Verify persisted block order in wp-mem workspace reader.
    await site.open(page, `read/${id}`);
    const blocks = page.locator('.wm-doc-body > p, .wm-doc-body > h2');
    await expect(blocks).toHaveText([
        'Intro paragraph',
        'Next steps',
        'Goals section',
        'Ship v1 milestone',
    ]);
});

async function selectTwoBlocks(page, site) {
    const content = [
        '<!-- wp:paragraph --><p>Intro block</p><!-- /wp:paragraph -->',
        '<!-- wp:heading --><h2>Alpha heading</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Beta body</p><!-- /wp:paragraph -->',
        '<!-- wp:paragraph --><p>Closing block</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Multi-Block Duplicate and Delete', content);

    const canvas = await site.editor(page, id);
    await expect(canvas.getByText('Alpha heading')).toBeVisible();

    await multiSelectListViewRange(page, 1, 2);
    return { canvas, id };
}

test('#12 duplicates a multi-block selection and saves two intact copies', async ({ page, site }) => {
    const { canvas, id } = await selectTwoBlocks(page, site);
    const toolbar = page.locator('.block-editor-block-toolbar');
    await toolbar.getByRole('button', { name: 'Options' }).click();
    await page.getByRole('menuitem', { name: 'Duplicate' }).click();

    await expect(canvas.getByText('Alpha heading')).toHaveCount(2);
    await expect(canvas.getByText('Beta body')).toHaveCount(2);

    await saveEditor(page);
    await site.open(page, `read/${id}`);
    await expect(page.locator('.wm-doc-body > :is(h2, p)')).toHaveText([
        'Intro block', 'Alpha heading', 'Beta body', 'Alpha heading', 'Beta body', 'Closing block',
    ]);
});

test('#12 deletes a multi-block selection without disturbing its neighbours', async ({ page, site }) => {
    const { canvas, id } = await selectTwoBlocks(page, site);
    const toolbar = page.locator('.block-editor-block-toolbar');
    await toolbar.getByRole('button', { name: 'Options' }).click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();

    await expect(canvas.getByText('Alpha heading')).toHaveCount(0);
    await expect(canvas.getByText('Beta body')).toHaveCount(0);

    await saveEditor(page);

    // Confirm only Intro block and Closing block remain after reload in workspace reader.
    await site.open(page, `read/${id}`);
    const paragraphs = page.locator('.wm-doc-body > p');
    await expect(paragraphs).toHaveText(['Intro block', 'Closing block']);
});

// ---------------------------------------------------------------------------
// #13 – Formatted code snippets
// ---------------------------------------------------------------------------

test('#13 creates a Code block in Gutenberg preserving indentation, blank lines, and literal angle brackets', async ({ page, site }) => {
    const id = await site.createPage('Code Block Authoring');
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'code', 'Code');
    const codeInput = canvas.locator('pre.wp-block-code code');
    await expect(codeInput).toBeVisible();
    await codeInput.click();

    const snippet = [
        'function ok(a, b) {',
        '  if (a < b && b > 0) {',
        '',
        '    return "<tag>";',
        '  }',
        '}',
    ].join('\n');
    await page.keyboard.insertText(snippet);
    await saveEditor(page);

    // Verify in wp-mem workspace reader.
    await site.open(page, `read/${id}`);
    const readerCode = page.locator('.wm-doc-body pre.wp-block-code code');
    await expect(readerCode).toBeVisible();
    await expect(readerCode).toHaveJSProperty('textContent', snippet);
    await expect(page.locator('.wm-doc-body tag')).toHaveCount(0);

    // Verify on the public WordPress frontend as a visitor.
    const frontPage = await visitPublicPage(site, id);
    const frontCode = frontPage.locator('pre.wp-block-code code');
    await expect(frontCode).toBeVisible();
    await expect(frontCode).toHaveJSProperty('textContent', snippet);
});

test('#13 displays saved indented XML and literal HTML entities without mangling whitespace', async ({ page, site }) => {
    const rawBlock =
        '<!-- wp:code -->\n' +
        '<pre class="wp-block-code"><code>\t&lt;config&gt;\n\t\t&lt;flag&gt;a &amp; b&lt;/flag&gt;\n\n\t\t&lt;entity&gt;&amp;amp;&lt;/entity&gt;\n\t&lt;/config&gt;</code></pre>\n' +
        '<!-- /wp:code -->';
    const expectedText = '\t<config>\n\t\t<flag>a & b</flag>\n\n\t\t<entity>&amp;</entity>\n\t</config>';
    const id = await site.createPage('XML Snippet', rawBlock);

    await site.open(page, `read/${id}`);
    const readerCode = page.locator('.wm-doc-body pre.wp-block-code code');
    await expect(readerCode).toBeVisible();
    await expect(readerCode).toHaveJSProperty('textContent', expectedText);

    const whiteSpace = await readerCode.evaluate((el) => getComputedStyle(el).whiteSpace);
    expect(['pre', 'pre-wrap', 'break-spaces']).toContain(whiteSpace);

    // Verify on public frontend as well and confirm no raw <config> DOM node was created.
    const frontPage = await visitPublicPage(site, id);
    await expect(frontPage.locator('pre.wp-block-code code')).toHaveJSProperty('textContent', expectedText);
    await expect(frontPage.locator('config')).toHaveCount(0);
});

// ---------------------------------------------------------------------------
// #14 – Simple grids inside documents
// ---------------------------------------------------------------------------

test('#14 creates a Table block with header, body, and footer sections in Gutenberg', async ({ page, site }) => {
    const id = await site.createPage('Pricing Grid');
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'table', 'Table');
    const createBtn = canvas.getByRole('button', { name: 'Create Table' });
    await expect(createBtn).toBeVisible();
    await createBtn.click();

    // Open block settings sidebar if needed and enable Header & Footer sections.
    const settingsBtn = page.getByRole('button', { name: 'Settings', exact: true });
    if ((await settingsBtn.getAttribute('aria-pressed')) !== 'true') {
        await settingsBtn.click();
    }
    await page.getByRole('tab', { name: 'Block', exact: true }).click();
    await page.getByLabel('Header section').check();
    await page.getByLabel('Footer section').check();

    // Populate header, body, and footer cells.
    const headCells = canvas.locator('figure.wp-block-table thead th');
    await headCells.nth(0).click();
    await page.keyboard.insertText('Plan');
    await headCells.nth(1).click();
    await page.keyboard.insertText('Price');

    const bodyCells = canvas.locator('figure.wp-block-table tbody td');
    await bodyCells.nth(0).click();
    await page.keyboard.insertText('Starter');
    await bodyCells.nth(1).click();
    await page.keyboard.insertText('$0');
    await bodyCells.nth(2).click();
    await page.keyboard.insertText('Team');
    await bodyCells.nth(3).click();
    await page.keyboard.insertText('$12');

    const footCells = canvas.locator('figure.wp-block-table tfoot td');
    await footCells.nth(0).click();
    await page.keyboard.insertText('Total');
    await footCells.nth(1).click();
    await page.keyboard.insertText('$12');

    await saveEditor(page);

    // Verify rendered table structure in wp-mem workspace reader.
    await site.open(page, `read/${id}`);
    const table = page.locator('.wm-doc-body figure.wp-block-table table');
    await expect(table.locator('thead th')).toHaveText(['Plan', 'Price']);
    await expect(table.locator('tbody td')).toHaveText(['Starter', '$0', 'Team', '$12']);
    await expect(table.locator('tfoot td')).toHaveText(['Total', '$12']);
});

test('#14 inserts a row and deletes a column in an existing Table block while keeping cells aligned', async ({ page, site }) => {
    const tableMarkup =
        '<!-- wp:table -->\n' +
        '<figure class="wp-block-table"><table>' +
        '<thead><tr><th>Plan</th><th>Storage</th><th>Price</th></tr></thead>' +
        '<tbody>' +
        '<tr><td>Starter</td><td>10 GB</td><td>$0</td></tr>' +
        '<tr><td>Business</td><td>1 TB</td><td>$25</td></tr>' +
        '</tbody>' +
        '<tfoot><tr><td>Summary</td><td>2 tiers</td><td>$25</td></tr></tfoot>' +
        '</table></figure>\n' +
        '<!-- /wp:table -->';
    const id = await site.createPage('Editable Comparison Table', tableMarkup);

    const canvas = await site.editor(page, id);
    const table = canvas.locator('figure.wp-block-table table');
    await expect(table).toBeVisible();

    // Insert a row after the Starter row.
    await table.locator('tbody tr').nth(0).locator('td').nth(0).click();
    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Edit table' }).click();
    await page.getByRole('menuitem', { name: 'Insert row after' }).click();

    const newRowCells = table.locator('tbody tr').nth(1).locator('td');
    await newRowCells.nth(0).click();
    await page.keyboard.insertText('Team');
    await newRowCells.nth(1).click();
    await page.keyboard.insertText('100 GB');
    await newRowCells.nth(2).click();
    await page.keyboard.insertText('$12');

    // Delete the middle "Storage" column.
    await table.locator('thead th').nth(1).click();
    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Edit table' }).click();
    await page.getByRole('menuitem', { name: 'Delete column' }).click();

    await saveEditor(page);

    // Verify column alignment on public frontend.
    const frontPage = await visitPublicPage(site, id);
    const frontTable = frontPage.locator('figure.wp-block-table table');
    await expect(frontTable.locator('thead th')).toHaveText(['Plan', 'Price']);
    await expect(frontTable.locator('tbody td')).toHaveText([
        'Starter',
        '$0',
        'Team',
        '$12',
        'Business',
        '$25',
    ]);
    await expect(frontTable.locator('tfoot td')).toHaveText(['Summary', '$25']);
});

// ---------------------------------------------------------------------------
// #15 – Attach files to pages
// ---------------------------------------------------------------------------

test('#15 uploads a file through the Gutenberg File block and serves a working download link', async ({ page, site }) => {
    const id = await site.createPage('Release Attachment');
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'file', 'File');
    const fileBlock = canvas.locator('.wp-block-file');
    await expect(fileBlock).toBeVisible();

    const uploadResponse = page.waitForResponse(
        (res) =>
            decodeURIComponent(res.url()).includes('/wp/v2/media') &&
            res.request().method() === 'POST' &&
            res.ok()
    );
    await fileBlock.locator('input[type="file"]').setInputFiles({
        name: 'release-notes.pdf',
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
    });
    await uploadResponse;

    await expect(fileBlock.locator('.wp-block-file__button')).toBeVisible();
    await saveEditor(page);

    // Check workspace reader shows the attached file and download button.
    await site.open(page, `read/${id}`);
    const downloadLink = page.locator('.wm-doc-body .wp-block-file a.wp-block-file__button');
    await expect(downloadLink).toBeVisible();
    await expect(page.locator('.wm-doc-body .wp-block-file')).toContainText('release-notes');

    // Download the linked file and verify bytes match the uploaded PDF.
    const href = await downloadLink.getAttribute('href');
    expect(href).toBeTruthy();
    const fetched = await page.request.get(href);
    expect(fetched.ok()).toBe(true);
    const body = await fetched.body();
    expect(body.equals(PDF_BYTES)).toBe(true);
});

test('#15 attaches an existing Media Library file without duplicating the library item', async ({ page, site }) => {
    const media = await seedMedia(page, site, {
        name: 'handbook-guide.pdf',
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
    });
    const beforeItems = await site.api('GET', '/wp/v2/media?per_page=100');
    const beforeCount = beforeItems.length;

    const id = await site.createPage('Library File Reference');
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'file', 'File');
    await canvas.locator('.wp-block-file').getByRole('button', { name: 'Media Library' }).click();

    const modal = page.locator('.media-modal');
    await expect(modal).toBeVisible();
    await modal.locator(`li.attachment[data-id="${media.id}"]`).click();
    await modal.getByRole('button', { name: 'Select', exact: true }).click();
    await expect(modal).toBeHidden();

    await expect(canvas.locator('.wp-block-file .wp-block-file__button')).toBeVisible();
    await saveEditor(page);

    // Confirm download link renders on public frontend and library count did not increase.
    const frontPage = await visitPublicPage(site, id);
    const frontDownload = frontPage.locator('.wp-block-file a.wp-block-file__button');
    await expect(frontDownload).toBeVisible();
    expect(await frontDownload.getAttribute('href')).toContain(media.source_url);

    const afterItems = await site.api('GET', '/wp/v2/media?per_page=100');
    expect(afterItems.length).toBe(beforeCount);
});

// ---------------------------------------------------------------------------
// #16 – Display images, files, audio and video in the page
// ---------------------------------------------------------------------------

test('#16 displays inline Image, Gallery, and Video blocks in context across reader and frontend', async ({ page, site }) => {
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

    const content = [
        '<!-- wp:paragraph --><p>Media overview</p><!-- /wp:paragraph -->',
        `<!-- wp:image {"id":${imgMain.id}} --><figure class="wp-block-image"><img src="${imgMain.source_url}" alt="System diagram" class="wp-image-${imgMain.id}"/></figure><!-- /wp:image -->`,
        '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">' +
            `<!-- wp:image {"id":${imgStep1.id}} --><figure class="wp-block-image"><img src="${imgStep1.source_url}" alt="Step one" class="wp-image-${imgStep1.id}"/></figure><!-- /wp:image -->` +
            `<!-- wp:image {"id":${imgStep2.id}} --><figure class="wp-block-image"><img src="${imgStep2.source_url}" alt="Step two" class="wp-image-${imgStep2.id}"/></figure><!-- /wp:image -->` +
            '</figure><!-- /wp:gallery -->',
        `<!-- wp:video {"id":${video.id}} --><figure class="wp-block-video"><video controls src="${video.source_url}"></video></figure><!-- /wp:video -->`,
        '<!-- wp:paragraph --><p>Media summary</p><!-- /wp:paragraph -->',
    ].join('\n');

    const id = await site.createPage('Inline Media Showcase', content);

    // Check wp-mem workspace reader preserves order, loads images, and renders video controls.
    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.getByText('Media overview')).toBeVisible();
    await expect(body.getByText('Media summary')).toBeVisible();

    const mainImg = body.locator('img[alt="System diagram"]');
    await expect(mainImg).toBeVisible();
    await expect.poll(() => mainImg.evaluate((el) => el.complete && el.naturalWidth > 0)).toBe(true);

    const galleryImgs = body.locator('.wp-block-gallery img');
    await expect(galleryImgs).toHaveCount(2);
    await expect(galleryImgs.nth(0)).toHaveAttribute('alt', 'Step one');
    await expect(galleryImgs.nth(1)).toHaveAttribute('alt', 'Step two');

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
            root.querySelector('video[controls]'),
            root.querySelectorAll('p')[1],
        ];
        return nodes.every(
            (n, i) =>
                Boolean(n) &&
                (i === 0 || Boolean(nodes[i - 1].compareDocumentPosition(n) & Node.DOCUMENT_POSITION_FOLLOWING))
        );
    });
    expect(ordered).toBe(true);

    // Check public frontend renders all media blocks as well.
    const frontPage = await visitPublicPage(site, id);
    await expect(frontPage.locator('img[alt="System diagram"]')).toBeVisible();
    await expect(frontPage.locator('.wp-block-gallery img')).toHaveCount(2);
    await expect(frontPage.locator('video[controls]')).toBeVisible();
});

test('#16 renders usable audio controls in the public page and the workspace reader', async ({ page, site }) => {
    const audio = await seedMedia(page, site, {
        name: 'briefing.wav',
        mimeType: 'audio/wav',
        buffer: WAV_BYTES,
    });
    const id = await site.createPage(
        'Recorded briefing',
        `<!-- wp:audio {"id":${audio.id}} --><figure class="wp-block-audio"><audio controls src="${audio.source_url}"></audio></figure><!-- /wp:audio -->`
    );

    const frontPage = await visitPublicPage(site, id);
    await site.open(page, `read/${id}`);
    for (const player of [frontPage.locator('audio[controls]'), page.locator('.wm-doc-body audio[controls]')]) {
        await expect(player).toHaveAttribute('src', audio.source_url);
        await expect(player).toHaveJSProperty('duration', 0.2);
        await expect(player).toBeVisible();
    }
});

test('#16 embeds a PDF inline via the File block on frontend and keeps the download link in workspace reader', async ({ page, site }) => {
    const id = await site.createPage('Inline PDF Spec');
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'file', 'File');
    const fileBlock = canvas.locator('.wp-block-file');
    const uploadResponse = page.waitForResponse(
        (res) =>
            decodeURIComponent(res.url()).includes('/wp/v2/media') &&
            res.request().method() === 'POST' &&
            res.ok()
    );
    await fileBlock.locator('input[type="file"]').setInputFiles({
        name: 'spec.pdf',
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
    });
    await uploadResponse;

    // Gutenberg enables inline PDF embed for uploaded PDFs by default.
    await expect(fileBlock.locator('.wp-block-file__button')).toBeVisible();
    await expect(page.getByLabel('Show inline embed')).toBeChecked();
    await saveEditor(page);

    // Verify inline PDF object and download button on the public WordPress frontend.
    const frontPage = await visitPublicPage(site, id);
    const pdfObject = frontPage.locator('.wp-block-file object.wp-block-file__embed[type="application/pdf"]');
    await expect(pdfObject).toBeVisible();
    expect(await pdfObject.getAttribute('data')).toMatch(/\.pdf$/i);
    await expect(frontPage.locator('.wp-block-file a.wp-block-file__button')).toBeVisible();

    // Verify workspace reader safely strips <object> while keeping the PDF download link usable.
    await site.open(page, `read/${id}`);
    await expect(page.locator('.wm-doc-body object')).toHaveCount(0);
    const readerDownload = page.locator('.wm-doc-body .wp-block-file a.wp-block-file__button');
    await expect(readerDownload).toBeVisible();
    const res = await page.request.get(await readerDownload.getAttribute('href'));
    expect(res.ok()).toBe(true);
});

// ---------------------------------------------------------------------------
// #17 – Keyboard navigation and editing commands
// ---------------------------------------------------------------------------

test('#17 formats, inserts, undoes, and saves content using only keyboard shortcuts in Gutenberg', async ({ page, site }) => {
    const content = [
        '<!-- wp:paragraph --><p>Launch plan</p><!-- /wp:paragraph -->',
        '<!-- wp:paragraph --><p>Check metrics</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Keyboard Editing', content);

    const canvas = await site.editor(page, id);
    const firstPara = canvas.locator('p.wp-block-paragraph', { hasText: 'Launch plan' });
    await firstPara.click();

    // Select block text and bold it via keyboard.
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.press('ControlOrMeta+b');
    await expect(canvas.locator('strong', { hasText: 'Launch plan' })).toBeVisible();

    // Move to second paragraph, insert a new paragraph after it, and type temporary text.
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Temporary note');
    await expect(canvas.getByText('Temporary note')).toBeVisible();

    // Undo until the temporary note is removed while preserving the bold formatting.
    for (let i = 0; i < 4; i += 1) {
        if ((await canvas.getByText('Temporary note').count()) === 0) break;
        await page.keyboard.press('ControlOrMeta+z');
    }
    await expect(canvas.getByText('Temporary note')).toHaveCount(0);
    await expect(canvas.locator('strong', { hasText: 'Launch plan' })).toBeVisible();

    // Save using keyboard shortcut ControlOrMeta+S.
    const saveResponse = page.waitForResponse(
        (res) =>
            decodeURIComponent(res.url()).includes('/wp/v2/pages/') &&
            res.request().method() === 'POST' &&
            res.ok()
    );
    await page.keyboard.press('ControlOrMeta+s');
    await saveResponse;

    // Verify persisted result in wp-mem workspace reader.
    await site.open(page, `read/${id}`);
    await expect(page.locator('.wm-doc-body strong', { hasText: 'Launch plan' })).toBeVisible();
    await expect(page.locator('.wm-doc-body')).toContainText('Check metrics');
    await expect(page.locator('.wm-doc-body')).not.toContainText('Temporary note');
});

test('#17 navigates Gutenberg regions and workspace controls via keyboard and dismisses overlays with Escape', async ({ page, site }) => {
    const id = await site.createPage(
        'Keyboard Navigation',
        '<!-- wp:paragraph --><p>Release checklist</p><!-- /wp:paragraph -->'
    );
    const canvas = await site.editor(page, id);
    const para = canvas.locator('p.wp-block-paragraph', { hasText: 'Release checklist' });
    await para.click();

    // Navigate between Gutenberg editor regions using Ctrl+` (cross-platform region shortcut).
    await page.keyboard.press('Control+Backquote');
    const regionMoved = await page.evaluate(() => {
        const active = document.activeElement;
        return Boolean(active && active !== document.body && active.closest('[role="region"]'));
    });
    expect(regionMoved).toBe(true);

    // Open Block Inserter and dismiss it with Escape.
    await page.getByRole('button', { name: 'Block Inserter' }).click();
    const inserter = page.locator('.block-editor-inserter__menu');
    await expect(inserter).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(inserter).toBeHidden();

    // Also verify workspace keyboard navigation: Ctrl/Meta+\ toggles sidebar and Escape closes Search dialog.
    await site.open(page, `read/${id}`);
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await page.keyboard.press('ControlOrMeta+\\');
    await expect(page.locator('#wm-sidebar')).toBeHidden();
    await page.keyboard.press('ControlOrMeta+\\');
    await expect(page.locator('#wm-sidebar')).toBeVisible();

    await page.keyboard.press('ControlOrMeta+k');
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
});

// ---------------------------------------------------------------------------
// #18 – High-contrast reading and editing
// ---------------------------------------------------------------------------

test('#18 toggles high-contrast mode across workspace reading and embedded editing without altering page content', async ({ page, site }) => {
    const rawContent = [
        '<!-- wp:paragraph --><p>Check service logs and <a href="https://example.test/runbook">open runbook</a>.</p><!-- /wp:paragraph -->',
        '<!-- wp:code --><pre class="wp-block-code"><code>tail -f /var/log/app.log</code></pre><!-- /wp:code -->',
    ].join('\n');
    const id = await site.createPage('High Contrast Runbook', rawContent);
    const beforePage = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);

    await site.open(page, `read/${id}`);
    await expect(page.locator('.wp-mem-reading-content a')).toBeVisible();
    const contrastBtn = page
        .locator('#wm-sidebar')
        .getByRole('button', { name: 'High contrast', exact: true });
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'false');

    // Enable explicit high-contrast mode via the workspace sidebar control.
    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);

    // Verify reading view tokens match WCAG AAA palette (#000 on #fff, #00c underlined links).
    await site.open(page, `read/${id}`);
    await expect(page.locator('.wp-mem-reading-content a')).toBeVisible();
    const readingStyles = await page.evaluate(() => {
        const box = document.querySelector('.wp-mem-reading-content');
        const link = box?.querySelector('a');
        const boxStyle = getComputedStyle(box);
        const linkStyle = getComputedStyle(link);
        return {
            color: boxStyle.color,
            backgroundColor: boxStyle.backgroundColor,
            linkColor: linkStyle.color,
            linkDecoration: linkStyle.textDecorationLine,
        };
    });
    expect(readingStyles.color).toBe('rgb(0, 0, 0)');
    expect(readingStyles.backgroundColor).toBe('rgb(255, 255, 255)');
    expect(readingStyles.linkColor).toBe('rgb(0, 0, 204)');
    expect(readingStyles.linkDecoration).toContain('underline');

    // Switch to embedded editor view and verify high-contrast applies to both embed shell and editor canvas iframe.
    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    const embedFrame = page.frameLocator('iframe.wm-editor');
    await expect(embedFrame.locator('body')).toHaveClass(/wp-mem-high-contrast/);
    const editorCanvas = embedFrame.frameLocator('iframe[name="editor-canvas"]');
    const canvasLink = editorCanvas.locator('.editor-styles-wrapper a').first();
    await expect(canvasLink).toBeVisible();
    const editorStyles = await editorCanvas.locator('.editor-styles-wrapper').evaluate((wrapper) => {
        const link = wrapper.querySelector('a');
        return {
            color: getComputedStyle(wrapper).color,
            backgroundColor: getComputedStyle(wrapper).backgroundColor,
            linkColor: link ? getComputedStyle(link).color : '',
            linkDecoration: link ? getComputedStyle(link).textDecorationLine : '',
        };
    });
    expect(editorStyles.color).toBe('rgb(0, 0, 0)');
    expect(editorStyles.backgroundColor).toBe('rgb(255, 255, 255)');
    expect(editorStyles.linkColor).toBe('rgb(0, 0, 204)');
    expect(editorStyles.linkDecoration).toContain('underline');

    // Disable high-contrast mode and verify saved page content was never modified.
    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'false');
    await expect(page.locator('body')).not.toHaveClass(/wp-mem-high-contrast/);

    const afterPage = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);
    expect(afterPage.content.raw).toBe(beforePage.content.raw);
});

test('#18 responds to system prefers-contrast and forced-colors media preferences', async ({ page, site }) => {
    const id = await site.createPage(
        'System Contrast Runbook',
        '<!-- wp:paragraph --><p>Inspect <a href="https://example.test/status">service status</a>.</p><!-- /wp:paragraph -->'
    );

    await site.open(page, `read/${id}`);
    await expect(page.locator('.wp-mem-reading-content a')).toBeVisible();
    const contrastBtn = page
        .locator('#wm-sidebar')
        .getByRole('button', { name: 'High contrast', exact: true });
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'false');

    // Emulate system prefers-contrast: more without turning on the explicit toggle.
    await page.emulateMedia({ contrast: 'more' });
    const readingBox = page.locator('.wp-mem-reading-content');
    const readingLink = readingBox.locator('a');
    await expect(readingBox).toHaveCSS('color', 'rgb(0, 0, 0)');
    await expect(readingBox).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(readingLink).toHaveCSS('color', 'rgb(0, 0, 204)');
    await expect(readingLink).toHaveCSS('text-decoration-line', /underline/);

    // Emulate system forced-colors: active and verify structural link underline and visible toggle.
    await page.emulateMedia({ contrast: 'no-preference', forcedColors: 'active' });
    await expect(readingLink).toHaveCSS('text-decoration-line', /underline/);
    await expect(contrastBtn).toBeVisible();
});

test('#18 stores high-contrast preference per user without affecting other accounts', async ({ page, site }) => {
    const id = await site.createPage(
        'Shared Contrast Note',
        '<!-- wp:paragraph --><p>Shared handbook note.</p><!-- /wp:paragraph -->'
    );

    await site.open(page, `read/${id}`);
    const adminBtn = page
        .locator('#wm-sidebar')
        .getByRole('button', { name: 'High contrast', exact: true });
    await Promise.all([page.waitForNavigation(), adminBtn.click()]);
    await expect(adminBtn).toHaveAttribute('aria-pressed', 'true');

    // Editor signs in separately and should still see standard mode by default.
    const editorPage = await site.login('editor');
    await site.open(editorPage, `read/${id}`);
    const editorBtn = editorPage
        .locator('#wm-sidebar')
        .getByRole('button', { name: 'High contrast', exact: true });
    await expect(editorBtn).toHaveAttribute('aria-pressed', 'false');
    await expect(editorPage.locator('body')).not.toHaveClass(/wp-mem-high-contrast/);
});

// ---------------------------------------------------------------------------
// #19 – Reusable page templates
// ---------------------------------------------------------------------------

test('#19 saves an unsynced pattern in Gutenberg and creates independent pages from it', async ({ page, site }) => {
    const templateSeed =
        '<!-- wp:group --><div class="wp-block-group">' +
        '<!-- wp:heading --><h2>Agenda</h2><!-- /wp:heading -->' +
        '<!-- wp:paragraph --><p>Add discussion topics here.</p><!-- /wp:paragraph -->' +
        '<!-- wp:list --><ul><li>Wins</li><li>Blockers</li></ul><!-- /wp:list -->' +
        '</div><!-- /wp:group -->';
    const sourceId = await site.createPage('Agenda Template Source', templateSeed);
    const sprint14Id = await site.createPage('Sprint 14 Agenda');
    const sprint15Id = await site.createPage('Sprint 15 Agenda');

    // Save the Group block as an unsynced pattern named "Weekly Meeting Agenda".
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
            res.ok()
    );
    await modal.getByRole('button', { name: 'Add' }).click();
    await patternSave;
    await expect(modal).toBeHidden();

    // Insert "Weekly Meeting Agenda" into Sprint 14 Agenda and customize its paragraph.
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

    // Insert the same unsynced pattern into Sprint 15 Agenda without modifying it.
    const canvas15 = await site.editor(page, sprint15Id);
    const inserter15 = await openBlockInserter(page);
    await inserter15.getByRole('searchbox', { name: 'Search' }).fill('Weekly Meeting Agenda');
    await inserter15.getByRole('option', { name: 'Weekly Meeting Agenda' }).first().click();
    await expect(canvas15.getByText('Add discussion topics here.')).toBeVisible();
    await saveEditor(page);

    // Verify both pages are completely independent in wp-mem workspace reader.
    await site.open(page, `read/${sprint14Id}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Review Q4 launch readiness.');
    await expect(page.locator('.wm-doc-body')).not.toContainText('Add discussion topics here.');

    await site.open(page, `read/${sprint15Id}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Add discussion topics here.');
    await expect(page.locator('.wm-doc-body')).not.toContainText('Review Q4 launch readiness.');
});

test('#19 updating an unsynced pattern affects future pages without changing pages already created from it', async ({ page, site }) => {
    // Seed an unsynced pattern via WordPress blocks REST API.
    const pattern = await site.api('POST', '/wp/v2/blocks', {
        title: 'Project Brief Template',
        status: 'publish',
        content:
            '<!-- wp:heading --><h2>Original Brief</h2><!-- /wp:heading -->' +
            '<!-- wp:paragraph --><p>Initial summary prompt.</p><!-- /wp:paragraph -->',
        meta: { wp_pattern_sync_status: 'unsynced' },
    });

    const earlyPageId = await site.createPage('Early Brief');
    const laterPageId = await site.createPage('Later Brief');

    // Insert the unsynced pattern into Early Brief and save.
    const earlyCanvas = await site.editor(page, earlyPageId);
    const inserterEarly = await openBlockInserter(page);
    await inserterEarly.getByRole('searchbox', { name: 'Search' }).fill('Project Brief Template');
    await inserterEarly.getByRole('option', { name: 'Project Brief Template' }).first().click();
    await expect(earlyCanvas.getByText('Original Brief')).toBeVisible();
    await saveEditor(page);

    // Edit the pattern itself in Gutenberg to update its heading.
    const patternCanvas = await site.editor(page, pattern.id);
    const patternHeading = patternCanvas.locator('h2', { hasText: 'Original Brief' });
    await expect(patternHeading).toBeVisible();
    await patternHeading.click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.insertText('Revised Brief');

    const savePatternBtn = page.locator('.editor-post-publish-button__button');
    const savePatternResp = page.waitForResponse(
        (res) =>
            decodeURIComponent(res.url()).includes('/wp/v2/blocks/') &&
            res.request().method() === 'POST' &&
            res.ok()
    );
    await savePatternBtn.click();
    await savePatternResp;

    // Create Later Brief from the updated pattern.
    const laterCanvas = await site.editor(page, laterPageId);
    const inserterLater = await openBlockInserter(page);
    await inserterLater.getByRole('searchbox', { name: 'Search' }).fill('Project Brief Template');
    await inserterLater.getByRole('option', { name: 'Project Brief Template' }).first().click();
    await expect(laterCanvas.getByText('Revised Brief')).toBeVisible();
    await saveEditor(page);

    // Early Brief stays untouched while Later Brief has the revised template heading.
    await site.open(page, `read/${earlyPageId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Original Brief');
    await expect(page.locator('.wm-doc-body')).not.toContainText('Revised Brief');

    await site.open(page, `read/${laterPageId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Revised Brief');
});
