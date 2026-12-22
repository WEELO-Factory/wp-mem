import { readFileSync } from 'node:fs';
import { test, expect, saveEditor } from './fixtures.mjs';
import { PNG_BYTES, PDF_BYTES, VIDEO_BYTES, WAV_BYTES } from './media.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

async function sessionNonce(page) {
    const res = await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    expect(res.ok()).toBe(true);
    return res.text();
}

async function sessionRest(page, nonce, method, route, data = undefined) {
    const params = { rest_route: route };
    if (method === 'GET' && data) {
        for (const [k, v] of Object.entries(data)) params[k] = String(v);
    }
    return page.request.fetch('/', {
        method,
        headers: { 'X-WP-Nonce': nonce },
        params,
        ...(method !== 'GET' && data !== undefined ? { data } : {}),
    });
}

async function captureDownload(page, trigger) {
    const [download] = await Promise.all([page.waitForEvent('download'), trigger()]);
    const filePath = await download.path();
    return {
        filename: download.suggestedFilename(),
        bytes: readFileSync(filePath),
    };
}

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

test('#13 copies multiline and long-line code from the workspace reader via pointer and keyboard with denied-clipboard fallback', async ({ page, site }) => {
    const longToken = 'segment_'.repeat(28) + 'end';
    const rawBlock =
        '<!-- wp:code -->\n' +
        '<pre class="wp-block-code"><code>\t&lt;config&gt;\n  &lt;flag&gt;a &amp; b&lt;/flag&gt;\n\n  &lt;entity&gt;&amp;amp;&lt;/entity&gt;\n  const line = "' +
        longToken +
        '";\n\t&lt;/config&gt;</code></pre>\n' +
        '<!-- /wp:code -->';
    const expectedText =
        '\t<config>\n  <flag>a & b</flag>\n\n  <entity>&amp;</entity>\n  const line = "' +
        longToken +
        '";\n\t</config>';
    const id = await site.createPage('Copyable Code Snippet', rawBlock);

    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await site.open(page, `read/${id}`);

    const codeBlock = page.locator('.wm-doc-body .wm-code-block').first();
    const readerCode = codeBlock.locator('pre.wp-block-code code');
    await expect(readerCode).toBeVisible();
    await expect(readerCode).toHaveJSProperty('textContent', expectedText);

    // Pointer copy succeeds and matches both stored block and authorized REST/MCP ability read.
    const copyBtn = codeBlock.getByRole('button', { name: 'Copy', exact: true });
    await copyBtn.click();
    await expect(codeBlock.getByRole('button', { name: 'Copied', exact: true })).toBeVisible();
    await expect(codeBlock.getByRole('status')).toContainText(/copied/i);
    const copiedByPointer = await page.evaluate(() => navigator.clipboard.readText());
    expect(copiedByPointer).toBe(expectedText);

    const abilityBlocks = await site.api('GET', '/wp-abilities/v1/abilities/wp-mem/get-document-blocks/run', {
        'input[pageId]': id,
    });
    expect(abilityBlocks.blocks[0].text).toBe(expectedText);

    // Toggling Wrap lines changes presentation without mutating literal text or copied whitespace.
    const wrapBtn = codeBlock.getByRole('button', { name: 'Wrap lines', exact: true });
    await expect(wrapBtn).toHaveAttribute('aria-pressed', 'true');
    await wrapBtn.click();
    await expect(wrapBtn).toHaveAttribute('aria-pressed', 'false');
    await expect(readerCode).toHaveCSS('white-space', 'pre');
    await wrapBtn.click();
    await expect(wrapBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(readerCode).toHaveCSS('white-space', 'break-spaces');

    // Keyboard activation copies exact literal text including the unwrapped long line.
    const activeCopyBtn = codeBlock.getByRole('button', { name: /^(Copy|Copied)$/ });
    await activeCopyBtn.focus();
    await page.keyboard.press('Enter');
    await expect(codeBlock.getByRole('status')).toContainText(/copied/i);
    const copiedByKeyboard = await page.evaluate(() => navigator.clipboard.readText());
    expect(copiedByKeyboard).toBe(expectedText);

    // Denied clipboard access shows failure feedback and selects the code element as fallback.
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: {
                writeText: () => Promise.reject(new DOMException('Permission denied', 'NotAllowedError')),
            },
        });
    });
    await activeCopyBtn.click();
    await expect(codeBlock.getByRole('status')).toContainText(/could not copy automatically/i);
    const fallbackSelected = await page.evaluate(() => window.getSelection()?.toString() || '');
    expect(fallbackSelected).toBe(expectedText);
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

test('#14 renders visible Table grid borders and padding in the workspace reader and supports Tab cell traversal with clean exit', async ({ page, site }) => {
    const tableMarkup =
        '<!-- wp:table -->\n' +
        '<figure class="wp-block-table"><table>' +
        '<thead><tr><th>Plan</th><th>Storage</th><th>Price</th></tr></thead>' +
        '<tbody>' +
        '<tr><td>Starter</td><td>10 GB</td><td>$0</td></tr>' +
        '<tr><td>Team</td><td>100 GB</td><td>$12</td></tr>' +
        '</tbody>' +
        '<tfoot><tr><td>Summary</td><td>2 tiers</td><td>$12</td></tr></tfoot>' +
        '</table></figure>\n' +
        '<!-- /wp:table -->';
    const id = await site.createPage('Visible Grid Table', tableMarkup);

    // Workspace reader loads core Table styles with visible cell borders and padding.
    await site.open(page, `read/${id}`);
    const readerTable = page.locator('.wm-doc-body figure.wp-block-table table');
    await expect(readerTable).toBeVisible();
    await expect(readerTable.locator('thead th')).toHaveText(['Plan', 'Storage', 'Price']);
    await expect(readerTable.locator('tfoot td')).toHaveText(['Summary', '2 tiers', '$12']);

    const metrics = await readerTable.evaluate((tbl) => {
        const th = tbl.querySelector('thead th');
        const td = tbl.querySelector('tbody td');
        const tblStyle = getComputedStyle(tbl);
        const thStyle = getComputedStyle(th);
        const tdStyle = getComputedStyle(td);
        return {
            borderCollapse: tblStyle.borderCollapse,
            thBorderTopWidth: parseFloat(thStyle.borderTopWidth),
            thBorderTopStyle: thStyle.borderTopStyle,
            thPaddingTop: parseFloat(thStyle.paddingTop),
            thPaddingLeft: parseFloat(thStyle.paddingLeft),
            tdBorderTopWidth: parseFloat(tdStyle.borderTopWidth),
            tdBorderTopStyle: tdStyle.borderTopStyle,
            tdPaddingTop: parseFloat(tdStyle.paddingTop),
            tdPaddingLeft: parseFloat(tdStyle.paddingLeft),
        };
    });
    expect(metrics.borderCollapse).toBe('collapse');
    expect(metrics.thBorderTopWidth).toBeGreaterThanOrEqual(1);
    expect(metrics.thBorderTopStyle).toBe('solid');
    expect(metrics.thPaddingTop).toBeGreaterThanOrEqual(5);
    expect(metrics.thPaddingLeft).toBeGreaterThanOrEqual(5);
    expect(metrics.tdBorderTopWidth).toBeGreaterThanOrEqual(1);
    expect(metrics.tdBorderTopStyle).toBe('solid');
    expect(metrics.tdPaddingTop).toBeGreaterThanOrEqual(5);
    expect(metrics.tdPaddingLeft).toBeGreaterThanOrEqual(5);

    // Editor keyboard traversal: Tab steps across all cells in header -> body -> footer order.
    const canvas = await site.editor(page, id);
    const expectedOrder = [
        'Plan', 'Storage', 'Price',
        'Starter', '10 GB', '$0',
        'Team', '100 GB', '$12',
        'Summary', '2 tiers', '$12',
    ];
    const readFocusedCell = () =>
        canvas.locator('figure.wp-block-table').evaluate((fig) => {
            const active = fig.ownerDocument.activeElement;
            if (!active || !fig.contains(active)) return null;
            return active.textContent?.trim() ?? '';
        });

    await canvas.locator('figure.wp-block-table thead th').first().click();
    expect(await readFocusedCell()).toBe(expectedOrder[0]);

    for (let i = 1; i < expectedOrder.length; i += 1) {
        await page.keyboard.press('Tab');
        expect(await readFocusedCell()).toBe(expectedOrder[i]);
    }

    // Shift+Tab moves backward to previous cell.
    await page.keyboard.press('Shift+Tab');
    expect(await readFocusedCell()).toBe('2 tiers');

    // Tab from the last cell exits the table cleanly (no keyboard trap).
    await page.keyboard.press('Tab');
    expect(await readFocusedCell()).toBe('$12');
    await page.keyboard.press('Tab');
    expect(await readFocusedCell()).toBeNull();

    // Shift+Tab from the first header cell also exits the table cleanly backward.
    await canvas.locator('figure.wp-block-table thead th').first().click();
    expect(await readFocusedCell()).toBe('Plan');
    await page.keyboard.press('Shift+Tab');
    expect(await readFocusedCell()).toBeNull();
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

test('#15 warns before WordPress.com uploads and keeps page access separate from direct file URLs', async ({ page, site, server }) => {
    const warning = /anyone with the file URL/i;
    await page.goto('/wp-admin/media-new.php');
    await expect(page.getByText(warning)).toHaveCount(0);
    server.emulateWordPressCom();
    await page.reload();
    await expect(page.getByText(warning)).toBeVisible();
    await page.goto('/wp-admin/upload.php?mode=grid');
    await expect(page.getByText(warning)).toBeVisible();
    await page.getByRole('link', { name: 'Add Media File' }).click();
    await expect(page.getByText(warning)).toHaveCount(1);

    const id = await site.createPage('Hosted private document', '', { status: 'private' });
    const canvas = await site.editor(page, id);
    await insertBlockViaInserter(page, 'file', 'File');
    const file = canvas.locator('.wp-block-file');
    await file.getByRole('button', { name: 'Media Library' }).click();
    const library = page.locator('.media-modal');
    await library.getByRole('tab', { name: /Upload files/i }).click();
    await expect(library.getByText(warning)).toBeVisible();
    await library.getByRole('button', { name: 'Close', exact: true }).click();

    // The block's direct file input bypasses the Media Library dialog.
    const uploads = [];
    const isUpload = request => request.method() === 'POST' && decodeURIComponent(request.url()).includes('/wp/v2/media');
    page.on('request', request => { if (isUpload(request)) uploads.push(request.url()); });
    const pick = name => file.locator('input[type="file"]').setInputFiles({
        name, mimeType: 'application/pdf', buffer: PDF_BYTES,
    });
    const dialog = page.getByRole('dialog', { name: 'File privacy' });
    await pick('cancelled.pdf');
    await expect(dialog.getByText(warning)).toBeVisible();
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toBeHidden();
    expect(uploads).toHaveLength(0);
    await pick('shared-by-url.pdf');
    await expect(dialog.getByText(warning)).toBeVisible();
    expect(uploads).toHaveLength(0);
    const response = page.waitForResponse(res => isUpload(res.request()));
    await dialog.getByRole('button', { name: 'Upload', exact: true }).click();
    const media = await (await response).json();
    expect(uploads).toHaveLength(1);
    expect(media.source_url).toContain('/wp-content/uploads/');
    await expect(file.locator('.wp-block-file__button')).toBeVisible();
    await saveEditor(page);
    const visitor = await site.visitor();
    const direct = await visitor.request.get(media.source_url);
    expect((await direct.body()).equals(PDF_BYTES)).toBe(true);
    for (const route of ['pages/' + id, 'media/' + media.id]) {
        expect([401, 403, 404]).toContain((await visitor.request.get('/?rest_route=/wp/v2/' + route)).status());
    }
});

test('#15 protects private page attachment bytes across separate sessions, sharing, and revocation', async ({ page, site }) => {
    const id = await site.createPage('Confidential Attachment Page', '', { status: 'private' });
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'file', 'File');
    const fileBlock = canvas.locator('.wp-block-file');
    await expect(fileBlock).toBeVisible();

    const uploadPromise = page.waitForResponse(
        (res) =>
            decodeURIComponent(res.url()).includes('/wp/v2/media') &&
            res.request().method() === 'POST' &&
            res.ok()
    );
    await fileBlock.locator('input[type="file"]').setInputFiles({
        name: 'private-brief.pdf',
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
    });
    const uploadRes = await uploadPromise;
    const uploadedMedia = await uploadRes.json();
    expect(uploadedMedia.source_url).toContain(`wp_mem_media=${uploadedMedia.id}`);
    expect(uploadedMedia.source_url).not.toContain('/wp-content/uploads/');

    await expect(fileBlock.locator('.wp-block-file__button')).toBeVisible();
    await saveEditor(page);

    // Owner downloads exact bytes and expected filename via real browser download in workspace reader.
    await site.open(page, `read/${id}`);
    const ownerDownloadLink = page.locator('.wm-doc-body .wp-block-file a.wp-block-file__button');
    await expect(ownerDownloadLink).toBeVisible();
    const protectedHref = await ownerDownloadLink.getAttribute('href');
    expect(protectedHref).toContain(`wp_mem_media=${uploadedMedia.id}`);

    const ownerDl = await captureDownload(page, () => ownerDownloadLink.click());
    expect(ownerDl.filename).toBe('private-brief.pdf');
    expect(ownerDl.bytes.equals(PDF_BYTES)).toBe(true);

    // Signed-out visitor is denied raw bytes (401) and media REST metadata, with no-store caching and no metadata leak.
    const visitor = await site.visitor();
    const anonBytesRes = await visitor.request.get(protectedHref);
    expect(anonBytesRes.status()).toBe(401);
    expect(anonBytesRes.headers()['cache-control'] || '').toContain('no-store');
    const anonBody = await anonBytesRes.text();
    expect(anonBody).not.toContain('%PDF-');
    expect(anonBody).not.toContain('private-brief');

    const anonMetaRes = await visitor.request.get(`/?rest_route=/wp/v2/media/${uploadedMedia.id}`);
    expect([401, 403]).toContain(anonMetaRes.status());

    // Unrelated signed-in reader is denied the private page, media metadata, and raw bytes (403).
    const reader = await site.login('reader');
    const readerNonce = await sessionNonce(reader);
    await site.open(reader, `read/${id}`);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();

    const deniedBytesRes = await reader.request.get(protectedHref);
    expect(deniedBytesRes.status()).toBe(403);
    const deniedBody = await deniedBytesRes.text();
    expect(deniedBody).not.toContain('%PDF-');
    expect(deniedBody).not.toContain('private-brief');
    expect((await sessionRest(reader, readerNonce, 'GET', `/wp/v2/media/${uploadedMedia.id}`)).status()).toBe(403);
    expect(
        (
            await sessionRest(reader, readerNonce, 'GET', abilityRoute('get-media'), {
                'input[attachmentId]': uploadedMedia.id,
                'input[includeContentBase64]': 1,
            })
        ).status()
    ).toBe(403);

    // Grant reader view access -> reader downloads exact bytes in browser and through Abilities REST.
    const users = await site.api('GET', '/wp/v2/users?context=edit');
    const readerUser = users.find((u) => u.username === 'reader');
    expect(readerUser).toBeTruthy();
    const grantRes = await site.post(abilityRoute('grant-page-access'), {
        input: { pageId: id, userId: readerUser.id, level: 'view' },
    });
    const grantId = grantRes.grant?.id || grantRes.grants?.find((g) => g.userId === readerUser.id)?.id;
    expect(grantId).toBeTruthy();

    await site.open(reader, `read/${id}`);
    const sharedDownloadLink = reader.locator('.wm-doc-body .wp-block-file a.wp-block-file__button');
    await expect(sharedDownloadLink).toBeVisible();
    const sharedDl = await captureDownload(reader, () => sharedDownloadLink.click());
    expect(sharedDl.filename).toBe('private-brief.pdf');
    expect(sharedDl.bytes.equals(PDF_BYTES)).toBe(true);

    const sharedAbilityRes = await sessionRest(reader, readerNonce, 'GET', abilityRoute('get-media'), {
        'input[attachmentId]': uploadedMedia.id,
        'input[includeContentBase64]': 1,
    });
    expect(sharedAbilityRes.ok()).toBe(true);
    const sharedAbilityJson = await sharedAbilityRes.json();
    expect(sharedAbilityJson.storage).toBe('protected');
    expect(sharedAbilityJson.isPrivate).toBe(true);
    expect(Buffer.from(sharedAbilityJson.contentBase64, 'base64').equals(PDF_BYTES)).toBe(true);

    // Revoke reader's grant -> previously working protected URL and Abilities REST fail 403 immediately.
    await site.api(
        'DELETE',
        `${abilityRoute('revoke-page-grant')}?input[pageId]=${id}&input[grantId]=${encodeURIComponent(grantId)}`
    );
    const revokedBytesRes = await reader.request.get(protectedHref);
    expect(revokedBytesRes.status()).toBe(403);
    const revokedBody = await revokedBytesRes.text();
    expect(revokedBody).not.toContain('%PDF-');
    expect(revokedBody).not.toContain('private-brief');
    expect(
        (
            await sessionRest(reader, readerNonce, 'GET', abilityRoute('get-media'), {
                'input[attachmentId]': uploadedMedia.id,
            })
        ).status()
    ).toBe(403);
});

test('#15 preserves public reuse and unrelated uploads while enforcing visibility transitions', async ({ page, site }) => {
    // 1. Unrelated unattached Media Library upload stays untouched in standard public uploads.
    const unrelated = await seedMedia(page, site, {
        name: 'public-brochure.pdf',
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
    });
    expect(unrelated.source_url).toContain('/wp-content/uploads/');

    const visitor = await site.visitor();
    const unrelatedVisitorRes = await visitor.request.get(unrelated.source_url);
    expect(unrelatedVisitorRes.status()).toBe(200);
    expect((await unrelatedVisitorRes.body()).equals(PDF_BYTES)).toBe(true);

    // 2. Public page upload starts in public uploads, migrates out of webroot when page becomes private,
    // and enforces live visibility when toggled back to explicitly public and private again.
    const pageId = await site.createPage('Visibility Transition Doc', '', { status: 'publish' });
    const attached = await site.post(abilityRoute('attach-file'), {
        input: {
            pageId,
            upload: {
                filename: 'transition-plan.pdf',
                contentBase64: PDF_BYTES.toString('base64'),
                mimeType: 'application/pdf',
                title: 'Transition Plan',
            },
        },
    });
    expect(attached.storage).toBe('public');
    expect(attached.isPrivate).toBe(false);
    const oldPublicUrl = attached.attachment.url;
    expect(oldPublicUrl).toContain('/wp-content/uploads/');
    expect((await visitor.request.get(oldPublicUrl)).status()).toBe(200);

    // Core retains an unscaled original alongside the resized attachment.
    const largeImage = await page.evaluate(async (post) => {
        const canvas = document.createElement('canvas');
        canvas.width = 2800;
        canvas.height = 180;
        const body = new FormData();
        body.append('post', String(post));
        body.append('file', await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg')), 'panorama.jpg');
        return window.wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body });
    }, pageId);
    expect(largeImage.media_details.original_image).toMatch(/\.jpg$/);
    const original = new URL(largeImage.media_details.original_image, largeImage.source_url).href;
    expect((await visitor.request.get(original)).status()).toBe(200);

    // Flip page Public -> Private: old public uploads file is removed (404) and protected endpoint denies visitor (401).
    await site.post(`/wp/v2/pages/${pageId}`, { status: 'private' });
    expect((await visitor.request.get(oldPublicUrl)).status()).toBe(404);
    expect((await visitor.request.get(largeImage.source_url)).status()).toBe(404);
    expect((await visitor.request.get(original)).status()).toBe(404);

    await site.open(page, `read/${pageId}`);
    const migratedLink = page.locator('.wm-doc-body .wp-block-file a.wp-block-file__button');
    await expect(migratedLink).toBeVisible();
    const protectedUrl = await migratedLink.getAttribute('href');
    expect(protectedUrl).toContain(`wp_mem_media=${attached.attachment.id}`);

    const ownerFetched = await page.request.get(protectedUrl);
    expect(ownerFetched.status()).toBe(200);
    expect((await ownerFetched.body()).equals(PDF_BYTES)).toBe(true);
    expect((await visitor.request.get(protectedUrl)).status()).toBe(401);

    const reader = await site.login('reader');
    expect((await reader.request.get(protectedUrl)).status()).toBe(403);

    // Explicitly publish page Public -> signed-out visitor can now download bytes via protected URL.
    await site.post(`/wp/v2/pages/${pageId}`, { status: 'publish', meta: { _wp_mem_explicit_public: true } });
    const pubFetched = await visitor.request.get(protectedUrl);
    expect(pubFetched.status()).toBe(200);
    expect((await pubFetched.body()).equals(PDF_BYTES)).toBe(true);

    // Flip back to Private -> signed-out visitor immediately denied (401).
    await site.post(`/wp/v2/pages/${pageId}`, { status: 'private' });
    expect((await visitor.request.get(protectedUrl)).status()).toBe(401);

    // 3. Reusing the unrelated public Media Library item on the private page preserves its public bytes
    // and clearly reports public storage so it is never confused with protected private bytes.
    const reused = await site.post(abilityRoute('attach-file'), {
        input: { pageId, attachmentId: unrelated.id, label: 'Reused Public Brochure' },
    });
    expect(reused.createdMedia).toBe(false);
    expect(reused.storage).toBe('public');
    expect(reused.isPrivate).toBe(false);
    expect(reused.publiclyRetrievable).toBe(true);
    expect((await visitor.request.get(unrelated.source_url)).status()).toBe(200);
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

test('#16 renders a safe PDF preview in both native frontend and workspace reader with download fallback', async ({ browser, page, site, baseURL }) => {
    const id = await site.createPage('Inline PDF Spec');
    const canvas = await site.editor(page, id);

    // 1. Insert a PDF via Gutenberg File block with default inline preview enabled.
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
    const uploadedSpec = await (await uploadResponse).json();

    await expect(fileBlock.locator('.wp-block-file__button')).toBeVisible();
    await expect(page.getByLabel('Show inline embed')).toBeChecked();
    await saveEditor(page);

    // 2. Also attach a PDF with preview explicitly disabled and a plain text file (unsupported for PDF preview).
    const disabledPdf = await site.post(abilityRoute('attach-file'), {
        input: {
            pageId: id,
            upload: {
                filename: 'download-only.pdf',
                contentBase64: PDF_BYTES.toString('base64'),
                mimeType: 'application/pdf',
                title: 'Download Only PDF',
            },
            displayPreview: false,
        },
    });
    const plainText = await site.post(abilityRoute('attach-file'), {
        input: {
            pageId: id,
            upload: {
                filename: 'readme.txt',
                contentBase64: Buffer.from('Plain text attachment.\n').toString('base64'),
                mimeType: 'text/plain',
                title: 'Readme Text',
            },
        },
    });

    // 3. Compare native WordPress frontend and workspace reader: BOTH show exactly 1 PDF preview + all 3 download buttons.
    const frontPage = await visitPublicPage(site, id);
    const frontPdfObject = frontPage.locator('.wp-block-file object.wp-block-file__embed[type="application/pdf"]');
    await expect(frontPdfObject).toHaveCount(1);
    await expect(frontPdfObject).toBeVisible();
    const frontPdfData = await frontPdfObject.getAttribute('data');
    expect(frontPdfData).toMatch(/\.pdf$/i);
    await expect(frontPage.locator('.wp-block-file a.wp-block-file__button')).toHaveCount(3);

    const reader = await site.login('reader');
    const readerNonce = await sessionNonce(reader);
    await site.open(reader, `read/${id}`);
    const readerPdfObject = reader.locator('.wm-doc-body .wp-block-file object.wp-block-file__embed[type="application/pdf"]');
    await expect(readerPdfObject).toHaveCount(1);
    await expect(readerPdfObject).toBeVisible();
    expect(await readerPdfObject.getAttribute('data')).toBe(frontPdfData);

    const readerButtons = reader.locator('.wm-doc-body .wp-block-file a.wp-block-file__button');
    await expect(readerButtons).toHaveCount(3);
    const specRes = await reader.request.get(await readerButtons.nth(0).getAttribute('href'));
    expect(specRes.ok()).toBe(true);
    expect((await specRes.body()).equals(PDF_BYTES)).toBe(true);

    // 4. Verify REST/MCP list-page-media matches what the same reader account can open.
    const mediaRes = await sessionRest(reader, readerNonce, 'GET', abilityRoute('list-page-media'), {
        'input[pageId]': id,
    });
    expect(mediaRes.ok()).toBe(true);
    const mediaList = (await mediaRes.json()).media;
    expect(mediaList).toHaveLength(3);
    expect(mediaList.find((m) => m.attachmentId === uploadedSpec.id)).toMatchObject({
        display: 'inline-pdf',
        displayPreview: true,
    });
    expect(mediaList.find((m) => m.attachmentId === disabledPdf.attachment.id)).toMatchObject({
        display: 'download-link',
        displayPreview: false,
    });
    expect(mediaList.find((m) => m.attachmentId === plainText.attachment.id)).toMatchObject({
        display: 'download-link',
        displayPreview: false,
    });

    // 5. Verify clean download fallback in a browser session where inline PDF viewing is unavailable (matching core's mobile check).
    const noPdfCtx = await browser.newContext({
        baseURL,
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36',
    });
    try {
        await noPdfCtx.addInitScript(() => {
            Object.defineProperty(Navigator.prototype, 'pdfViewerEnabled', {
                get: () => false,
                configurable: true,
            });
        });
        const loginRes = await noPdfCtx.request.post('/wp-login.php', {
            form: { log: 'reader', pwd: process.env.WP_MEM_E2E_PASSWORD },
            maxRedirects: 0,
        });
        expect(loginRes.status()).toBe(302);
        const noPdfPage = await noPdfCtx.newPage();
        await site.open(noPdfPage, `read/${id}`);
        await expect(noPdfPage.locator('.wm-doc-body object')).toHaveCount(0);
        await expect(noPdfPage.locator('.wm-doc-body .wp-block-file a.wp-block-file__button')).toHaveCount(3);
        const dlFallback = await captureDownload(noPdfPage, () =>
            noPdfPage.locator('.wm-doc-body .wp-block-file a.wp-block-file__button').first().click()
        );
        expect(dlFallback.bytes.equals(PDF_BYTES)).toBe(true);
    } finally {
        await noPdfCtx.close();
    }
});

test('#16 authorizes private PDF previews in workspace reader while stripping arbitrary embeds and denied attachments', async ({ page, site }) => {
    const hubId = await site.createPage('Private PDF Hub', '', { status: 'private' });
    const siblingId = await site.createPage('Private Sibling Vault', '', { status: 'private' });

    const allowedPdf = await site.post(abilityRoute('attach-file'), {
        input: {
            pageId: hubId,
            upload: {
                filename: 'private-spec.pdf',
                contentBase64: PDF_BYTES.toString('base64'),
                mimeType: 'application/pdf',
                title: 'Private Spec PDF',
            },
            displayPreview: true,
        },
    });
    expect(allowedPdf.storage).toBe('protected');
    expect(allowedPdf.isPrivate).toBe(true);
    expect(allowedPdf.displayPreview).toBe(true);

    const siblingPdf = await site.post(abilityRoute('attach-file'), {
        input: {
            pageId: siblingId,
            upload: {
                filename: 'hidden-sibling.pdf',
                contentBase64: PDF_BYTES.toString('base64'),
                mimeType: 'application/pdf',
                title: 'Hidden Sibling PDF',
            },
            displayPreview: true,
        },
    });

    // Inject raw arbitrary embeds, forged preview slot, external unvalidated File block, and denied sibling PDF block.
    const currentHub = await site.api('GET', `/wp/v2/pages/${hubId}?context=edit`);
    await site.post(`/wp/v2/pages/${hubId}`, {
        content: [
            currentHub.content.raw,
            '<!-- wp:html --><object class="wp-block-file__embed" data="https://evil.example/raw.pdf" type="application/pdf"></object><iframe src="https://evil.example/embed"></iframe><div data-wp-mem-pdf-preview="pdf-999-deadbeef0000"></div><!-- /wp:html -->',
            '<!-- wp:file {"id":0,"href":"https://evil.example/external.pdf","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="https://evil.example/external.pdf" type="application/pdf"></object><a href="https://evil.example/external.pdf">External Unvalidated PDF</a></div><!-- /wp:file -->',
            `<!-- wp:file {"id":${siblingPdf.attachment.id},"href":"${siblingPdf.attachment.url}","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="${siblingPdf.attachment.url}" type="application/pdf"></object><a href="${siblingPdf.attachment.url}">Hidden Sibling PDF</a></div><!-- /wp:file -->`,
        ].join('\n\n'),
    });

    // Share ONLY Private PDF Hub with reader.
    const users = await site.api('GET', '/wp/v2/users?context=edit');
    const readerUser = users.find((u) => u.username === 'reader');
    const grantRes = await site.post(abilityRoute('grant-page-access'), {
        input: { pageId: hubId, userId: readerUser.id, level: 'view' },
    });
    const grantId = grantRes.grant?.id || grantRes.grants?.find((g) => g.userId === readerUser.id)?.id;

    const reader = await site.login('reader');
    const readerNonce = await sessionNonce(reader);
    await site.open(reader, `read/${hubId}`);

    // Only the 1 validated authorized private PDF mounts an <object>; arbitrary embeds, forged slots, and sibling PDF are stripped.
    const objects = reader.locator('.wm-doc-body object');
    await expect(objects).toHaveCount(1);
    await expect(objects.first()).toBeVisible();
    await expect(objects.first()).toHaveAttribute('type', 'application/pdf');
    const previewUrl = await objects.first().getAttribute('data');
    expect(previewUrl).toContain(`wp_mem_media=${allowedPdf.attachment.id}`);
    await expect(reader.locator('.wm-doc-body iframe')).toHaveCount(0);
    await expect(reader.locator('.wm-doc-body [data-wp-mem-pdf-preview]')).toHaveCount(0);
    await expect(reader.locator('.wm-doc-body')).not.toContainText('Hidden Sibling PDF');

    // Authorized reader receives exact PDF bytes from the preview URL; signed-out visitor gets 401.
    const readerPdfRes = await reader.request.get(previewUrl);
    expect(readerPdfRes.status()).toBe(200);
    expect((await readerPdfRes.body()).equals(PDF_BYTES)).toBe(true);

    const visitor = await site.visitor();
    const visitorPdfRes = await visitor.request.get(previewUrl);
    expect(visitorPdfRes.status()).toBe(401);
    expect(await visitorPdfRes.text()).not.toContain('%PDF-');

    // REST/MCP list-page-media agrees 1-to-1 with what reader can preview.
    const mediaRes = await sessionRest(reader, readerNonce, 'GET', abilityRoute('list-page-media'), {
        'input[pageId]': hubId,
    });
    expect(mediaRes.ok()).toBe(true);
    const items = (await mediaRes.json()).media;
    expect(items.filter((m) => m.display === 'inline-pdf').map((m) => m.attachmentId)).toEqual([allowedPdf.attachment.id]);
    expect(items.some((m) => m.attachmentId === siblingPdf.attachment.id)).toBe(false);
    expect(items.find((m) => m.attachmentId === 0)).toMatchObject({ display: 'download-link', displayPreview: false });

    // Revoke reader's grant -> reader loses page access and preview URL immediately returns 403.
    await site.api(
        'DELETE',
        `${abilityRoute('revoke-page-grant')}?input[pageId]=${hubId}&input[grantId]=${encodeURIComponent(grantId)}`
    );
    await site.open(reader, `read/${hubId}`);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await expect(reader.locator('.wm-doc-body object')).toHaveCount(0);
    const revokedPreviewRes = await reader.request.get(previewUrl);
    expect(revokedPreviewRes.status()).toBe(403);
    expect(await revokedPreviewRes.text()).not.toContain('%PDF-');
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

test('#17 toggles the workspace sidebar via Ctrl or Cmd backslash from inside the embedded editor while keeping editor shortcuts and document intact', async ({ page, site }) => {
    const content = [
        '<!-- wp:paragraph --><p>Launch checklist</p><!-- /wp:paragraph -->',
        '<!-- wp:paragraph --><p>Review metrics</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Embedded Shortcut Bridge', content);
    const beforeBlocks = await site.api('GET', '/wp-abilities/v1/abilities/wp-mem/get-document-blocks/run', {
        'input[pageId]': id,
    });

    await site.open(page, `read/${id}`);
    await expect(page.locator('#wm-sidebar')).toBeVisible();

    // Toggle sidebar from outer workspace.
    await page.keyboard.press('ControlOrMeta+\\');
    await expect(page.locator('#wm-sidebar')).toBeHidden();
    await page.keyboard.press('ControlOrMeta+\\');
    await expect(page.locator('#wm-sidebar')).toBeVisible();

    // Open embedded editor and focus a paragraph inside the nested Gutenberg canvas iframe.
    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    const embedFrame = page.frameLocator('iframe.wm-editor');
    const editorCanvas = embedFrame.frameLocator('iframe[name="editor-canvas"]');
    const firstPara = editorCanvas.locator('p.wp-block-paragraph', { hasText: 'Launch checklist' });
    await expect(firstPara).toBeVisible();
    await firstPara.click();

    // Toggle workspace sidebar from inside the embedded editor canvas without modifying content.
    await page.keyboard.press('ControlOrMeta+\\');
    await expect(page.locator('#wm-sidebar')).toBeHidden();
    await page.keyboard.press('ControlOrMeta+\\');
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(firstPara).toHaveText('Launch checklist');

    // Gutenberg shortcuts (Link + Escape, Undo, Save) remain intact inside the embedded editor.
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.press('ControlOrMeta+k');
    const linkControl = embedFrame.locator('.block-editor-link-control');
    await expect(linkControl).toBeVisible();
    // Core Popover focuses LinkControl asynchronously via useFocusOnMount();
    // wait for focus before Escape so Escape dismisses the popover rather than canvas edit mode.
    await expect(linkControl.getByRole('combobox', { name: 'Search or type URL' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(linkControl).toBeHidden();

    // Type and undo temporary edit, leaving the document identical.
    await firstPara.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' temp');
    await expect(firstPara).toContainText('temp');
    for (let i = 0; i < 4; i += 1) {
        if (!(await firstPara.textContent())?.includes('temp')) break;
        await page.keyboard.press('ControlOrMeta+z');
    }
    await expect(firstPara).toHaveText('Launch checklist');

    // Save shortcut still works cleanly and authorized agent read confirms document is unchanged.
    const afterBlocks = await site.api('GET', '/wp-abilities/v1/abilities/wp-mem/get-document-blocks/run', {
        'input[pageId]': id,
    });
    expect(afterBlocks.blocks.map((b) => b.text)).toEqual(beforeBlocks.blocks.map((b) => b.text));

    // Workspace Help documents both embedded sidebar toggle and Table navigation exit.
    await page.locator('#wm-sidebar').getByRole('button', { name: 'Help', exact: true }).click();
    const helpDialog = page.getByRole('dialog', { name: 'Workspace help' });
    await expect(helpDialog).toBeVisible();
    await helpDialog.getByRole('button', { name: 'Keyboard shortcuts' }).click();
    await expect(helpDialog).toContainText(/Toggle workspace sidebar/i);
    await expect(helpDialog).toContainText(/leave the table/i);
    await page.keyboard.press('Escape');
    await expect(helpDialog).toBeHidden();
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

test('#18 preserves readable high-contrast colors on multi-selected nested blocks, links, toolbar and dialogs under explicit and forced colors', async ({ page, site }) => {
    const content = [
        '<!-- wp:paragraph --><p>Review the <a href="https://example.test/guide">release guide</a> first.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Nested list item</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Nested quote line</p><!-- /wp:paragraph --><cite>Ops team</cite></blockquote><!-- /wp:quote -->',
    ].join('\n');
    const id = await site.createPage('Nested Multi-Select Contrast', content);

    await site.open(page, `read/${id}`);
    const contrastBtn = page.locator('#wm-sidebar').getByRole('button', { name: 'High contrast', exact: true });
    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);

    // Verify workspace toolbar and dialog meet >= 7:1 contrast in explicit high-contrast mode.
    const measureRatio = (fg, bg) => {
        const parse = (c) => (c.match(/\d+/g) || [0, 0, 0]).slice(0, 3).map(Number);
        const lum = ([r, g, b]) =>
            [r, g, b]
                .map((v) => {
                    const s = v / 255;
                    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
                })
                .reduce((acc, v, i) => acc + v * [0.2126, 0.7152, 0.0722][i], 0);
        const l1 = lum(parse(fg));
        const l2 = lum(parse(bg));
        return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
    };

    const toolbarColors = await page.locator('.wm-toolbar').evaluate((el) => {
        const btn = el.querySelector('button');
        return {
            barColor: getComputedStyle(el).color,
            barBg: getComputedStyle(el).backgroundColor,
            btnColor: getComputedStyle(btn).color,
            btnBg: getComputedStyle(btn).backgroundColor,
        };
    });
    expect(measureRatio(toolbarColors.barColor, toolbarColors.barBg)).toBeGreaterThanOrEqual(7);
    expect(measureRatio(toolbarColors.btnColor, toolbarColors.btnBg)).toBeGreaterThanOrEqual(7);

    await page.locator('#wm-sidebar').getByRole('button', { name: 'Search', exact: true }).click();
    const searchDialog = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(searchDialog).toBeVisible();
    const dialogColors = await searchDialog.evaluate((el) => ({
        color: getComputedStyle(el).color,
        bg: getComputedStyle(el).backgroundColor,
        borderWidth: parseFloat(getComputedStyle(el).borderTopWidth),
    }));
    expect(measureRatio(dialogColors.color, dialogColors.bg)).toBeGreaterThanOrEqual(7);
    expect(dialogColors.borderWidth).toBeGreaterThanOrEqual(2);
    await page.keyboard.press('Escape');
    await expect(searchDialog).toBeHidden();

    // Open embedded editor and multi-select paragraph + list + quote together.
    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    const embedFrame = page.frameLocator('iframe.wm-editor');
    const editorCanvas = embedFrame.frameLocator('iframe[name="editor-canvas"]');
    await expect(editorCanvas.getByText('Nested quote line')).toBeVisible();

    const overviewBtn = embedFrame.getByRole('button', { name: 'Document Overview' });
    await overviewBtn.click();
    const listTree = embedFrame.getByRole('treegrid', { name: 'Block navigation structure' });
    await expect(listTree).toBeVisible();
    const treeItems = listTree.locator('a.block-editor-list-view-block-select-button');
    await treeItems.nth(0).click();
    await page.keyboard.down('Shift');
    await treeItems.nth(2).click();
    await page.keyboard.up('Shift');

    await expect(editorCanvas.locator('.wp-block.is-multi-selected')).toHaveCount(3);

    // Inspect computed colors on paragraph, link, nested list item, and nested quote paragraph.
    const multiColors = await editorCanvas.locator('.editor-styles-wrapper').evaluate((wrapper) => {
        const effectiveBg = (el) => {
            let cur = el;
            while (cur) {
                const bg = getComputedStyle(cur).backgroundColor;
                if (bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent') return bg;
                cur = cur.parentElement;
            }
            return 'rgb(255, 255, 255)';
        };
        const para = wrapper.querySelector('p.wp-block.is-multi-selected');
        const link = para?.querySelector('a');
        const listItem = wrapper.querySelector('ul.wp-block.is-multi-selected li');
        const quotePara = wrapper.querySelector('blockquote.wp-block.is-multi-selected p');
        const afterOpacity = para ? parseFloat(getComputedStyle(para, '::after').opacity) : 1;
        return {
            para: { fg: getComputedStyle(para).color, bg: effectiveBg(para) },
            link: {
                fg: getComputedStyle(link).color,
                bg: effectiveBg(link),
                decoration: getComputedStyle(link).textDecorationLine,
            },
            listItem: { fg: getComputedStyle(listItem).color, bg: effectiveBg(listItem) },
            quotePara: { fg: getComputedStyle(quotePara).color, bg: effectiveBg(quotePara) },
            afterOpacity,
        };
    });

    expect(measureRatio(multiColors.para.fg, multiColors.para.bg)).toBeGreaterThanOrEqual(7);
    expect(measureRatio(multiColors.link.fg, multiColors.link.bg)).toBeGreaterThanOrEqual(7);
    expect(multiColors.link.decoration).toContain('underline');
    expect(measureRatio(multiColors.listItem.fg, multiColors.listItem.bg)).toBeGreaterThanOrEqual(7);
    expect(measureRatio(multiColors.quotePara.fg, multiColors.quotePara.bg)).toBeGreaterThanOrEqual(7);
    expect(multiColors.afterOpacity).toBe(0);

    // Emulate forced colors and confirm link underline and multi-selected contrast remain distinct.
    await page.emulateMedia({ forcedColors: 'active' });
    const forcedLinkDecoration = await editorCanvas
        .locator('p.wp-block.is-multi-selected a')
        .evaluate((el) => getComputedStyle(el).textDecorationLine);
    expect(forcedLinkDecoration).toContain('underline');
});

test('#18 keeps the active reader, embedded editor, document anchor and calendar month open when toggling high contrast', async ({ page, site }) => {
    const rawContent = [
        '<!-- wp:heading {"anchor":"section-anchor"} --><h2 id="section-anchor">Anchored section</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Route persistence document.</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Contrast Route Persistence', rawContent);
    const beforePage = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);

    // Toggle High contrast ON from reader -> stays on #/read/<id> instead of returning to Home.
    await site.open(page, `read/${id}`);
    await expect(page.locator('#wm-content h1')).toHaveText('Contrast Route Persistence');
    const contrastBtn = page.locator('#wm-sidebar').getByRole('button', { name: 'High contrast', exact: true });

    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`#/read/${id}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('Contrast Route Persistence');
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);

    // Switch to embedded editor (#/edit/<id>) and toggle High contrast OFF -> stays on #/edit/<id>.
    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#/edit/${id}$`));
    const embedFrame = page.frameLocator('iframe.wm-editor');
    await expect(embedFrame.frameLocator('iframe[name="editor-canvas"]').getByText('Route persistence document.')).toBeVisible();

    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`#/edit/${id}$`));
    await expect(page.locator('body')).not.toHaveClass(/wp-mem-high-contrast/);
    await expect(
        page.frameLocator('iframe.wm-editor').frameLocator('iframe[name="editor-canvas"]').getByText('Route persistence document.')
    ).toBeVisible();

    // Document anchor on permalink survives high-contrast toggles both ways.
    await page.goto(`/?page_id=${id}#section-anchor`);
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#section-anchor')).toBeVisible();
    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page).toHaveURL(new RegExp(`page_id=${id}#section-anchor$`));
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);
    await Promise.all([page.waitForNavigation(), contrastBtn.click()]);
    await expect(page).toHaveURL(new RegExp(`page_id=${id}#section-anchor$`));
    await expect(page.locator('body')).not.toHaveClass(/wp-mem-high-contrast/);

    const afterPage = await site.api('GET', `/wp/v2/pages/${id}?context=edit`);
    expect(afterPage.content.raw).toBe(beforePage.content.raw);

    // #413: Toggle high contrast on and off via keyboard from a noncurrent saved calendar month.
    await page.clock.setFixedTime(new Date('2026-12-05T12:00:00Z'));
    const { database: db } = await site.post('/wp-mem/v1/databases', {
        title: 'Release Calendar',
        visibility: 'workspace',
    });
    const { record: janRecord } = await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'January kickoff',
        visibility: 'workspace',
        fields: { status: 'To do', due_date: '2027-01-10' },
    });
    await site.post(`/wp-mem/v1/databases/${db.id}/records`, {
        title: 'December sync',
        visibility: 'workspace',
        fields: { status: 'In progress', due_date: '2026-12-15' },
    });

    // Compare stored per-account preference via Abilities REST before toggling, confirm second account isolation and unauthorized denial.
    const adminBefore = await site.api('GET', abilityRoute('get-contrast'));
    expect(adminBefore.enabled).toBe(false);
    expect(adminBefore.mode).toBe('standard');

    const editorPage = await site.login('editor');
    const editorNonce = await sessionNonce(editorPage);
    const editorBeforeRes = await sessionRest(editorPage, editorNonce, 'GET', abilityRoute('get-contrast'));
    expect(editorBeforeRes.ok()).toBe(true);
    expect((await editorBeforeRes.json()).enabled).toBe(false);

    const visitorPage = await site.visitor();
    const anonWrite = await visitorPage.request.fetch('/', {
        method: 'POST',
        params: { rest_route: abilityRoute('set-contrast') },
        data: { input: { enabled: true } },
    });
    expect([401, 403]).toContain(anonWrite.status());

    const crossUserWrite = await sessionRest(editorPage, editorNonce, 'POST', abilityRoute('set-contrast'), {
        input: { enabled: true, userId: 1 },
    });
    expect(crossUserWrite.status()).toBe(400);

    // Open the database, switch to the saved calendar view, and advance to January 2027 via keyboard.
    await site.open(page, `database/${db.id}`);
    await page.getByLabel('Saved view', { exact: true }).selectOption('view_calendar');
    await expect(page.locator('#wm-content').getByRole('heading', { level: 2, name: 'December 2026', exact: true })).toBeVisible();
    const nextMonthBtn = page.getByRole('button', { name: 'Next month', exact: true });
    await nextMonthBtn.focus();
    await expect(nextMonthBtn).toBeFocused();
    await page.keyboard.press('Enter');

    const expectedCalendarUrl = new RegExp(`#/database/${db.id}/view_calendar\\?month=2027-01$`);
    const calendar = page.locator('.wm-calendar');
    const janHeading = page.locator('#wm-content').getByRole('heading', { level: 2, name: 'January 2027', exact: true });
    const jan10 = calendar.locator('> div', { has: page.locator('time[datetime="2027-01-10"]') });
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Calendar');
    await expect(janHeading).toBeVisible();
    await expect(jan10).toContainText('January kickoff');
    await expect(calendar).not.toContainText('December sync');

    // Toggle High contrast ON using the keyboard (Enter).
    await contrastBtn.focus();
    await expect(contrastBtn).toBeFocused();
    await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);

    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Calendar');
    await expect(janHeading).toBeVisible();
    await expect(jan10).toContainText('January kickoff');
    await expect(calendar).not.toContainText('December sync');

    // Stored preference reflects high-contrast for admin while leaving editor unaffected.
    const adminOn = await site.api('GET', abilityRoute('get-contrast'));
    expect(adminOn.enabled).toBe(true);
    expect(adminOn.mode).toBe('high-contrast');
    const editorDuringRes = await sessionRest(editorPage, editorNonce, 'GET', abilityRoute('get-contrast'));
    expect(editorDuringRes.ok()).toBe(true);
    expect((await editorDuringRes.json()).enabled).toBe(false);

    // Reloading keeps the same database, saved view, month and high-contrast state.
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Calendar');
    await expect(janHeading).toBeVisible();
    await expect(jan10).toContainText('January kickoff');

    // Keyboard focus remains usable with a visible high-contrast focus indicator after reload.
    await page.keyboard.press('Tab');
    const focusInfo = await page.evaluate(() => {
        const el = document.activeElement;
        const style = el ? getComputedStyle(el) : null;
        return {
            tag: el?.tagName || '',
            inWorkspace: Boolean(el?.closest('#wp-mem-root')),
            outlineWidth: style ? parseFloat(style.outlineWidth) || 0 : 0,
        };
    });
    expect(['BUTTON', 'A', 'INPUT', 'SELECT']).toContain(focusInfo.tag);
    expect(focusInfo.inWorkspace).toBe(true);
    expect(focusInfo.outlineWidth).toBeGreaterThanOrEqual(3);

    // Toggle High contrast OFF using the keyboard (Space).
    await contrastBtn.focus();
    await expect(contrastBtn).toBeFocused();
    await Promise.all([page.waitForNavigation(), page.keyboard.press('Space')]);

    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'false');
    await expect(page.locator('body')).not.toHaveClass(/wp-mem-high-contrast/);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Calendar');
    await expect(janHeading).toBeVisible();
    await expect(jan10).toContainText('January kickoff');
    await expect(calendar).not.toContainText('December sync');

    const adminOff = await site.api('GET', abilityRoute('get-contrast'));
    expect(adminOff.enabled).toBe(false);
    expect(adminOff.mode).toBe('standard');
    const editorAfterRes = await sessionRest(editorPage, editorNonce, 'GET', abilityRoute('get-contrast'));
    expect(editorAfterRes.ok()).toBe(true);
    expect((await editorAfterRes.json()).enabled).toBe(false);

    // Confirm Abilities REST set-contrast shares the same per-account preference without affecting editor or route.
    const apiOn = await site.post(abilityRoute('set-contrast'), { input: { enabled: true } });
    expect(apiOn.enabled).toBe(true);
    await page.reload();
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('body')).toHaveClass(/wp-mem-high-contrast/);
    await expect(janHeading).toBeVisible();
    await expect(jan10).toContainText('January kickoff');
    const editorAfterApiOn = await sessionRest(editorPage, editorNonce, 'GET', abilityRoute('get-contrast'));
    expect(editorAfterApiOn.ok()).toBe(true);
    expect((await editorAfterApiOn.json()).enabled).toBe(false);

    const apiOff = await site.post(abilityRoute('set-contrast'), { input: { enabled: false } });
    expect(apiOff.enabled).toBe(false);
    await page.reload();
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(contrastBtn).toHaveAttribute('aria-pressed', 'false');
    await expect(page.locator('body')).not.toHaveClass(/wp-mem-high-contrast/);

    // Open the January record via keyboard and confirm browser Back returns to January 2027.
    const kickoffBtn = jan10.getByRole('button', { name: 'January kickoff', exact: true });
    await kickoffBtn.focus();
    await expect(kickoffBtn).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(new RegExp(`#/read/${janRecord.id}$`));
    await expect(page.locator('#wm-content h1')).toHaveText('January kickoff');

    await page.goBack();
    await expect(page).toHaveURL(expectedCalendarUrl);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Calendar');
    await expect(janHeading).toBeVisible();
    await expect(jan10).toContainText('January kickoff');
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

test('#19 creates and reuses an independent pattern containing a PDF File block across the editor and abilities', async ({ page, site }) => {
    const sourceId = await site.createPage(
        'PDF Template Source',
        '<!-- wp:paragraph --><p>Placeholder brief summary.</p><!-- /wp:paragraph -->'
    );
    const sourceCanvas = await site.editor(page, sourceId);
    await expect(sourceCanvas.getByText('Placeholder brief summary.')).toBeVisible();

    // Insert a core File block and upload a PDF with default inline preview enabled.
    await insertBlockViaInserter(page, 'file', 'File');
    const fileBlock = sourceCanvas.locator('.wp-block-file');
    const uploadResponse = page.waitForResponse(
        (res) =>
            decodeURIComponent(res.url()).includes('/wp/v2/media') &&
            res.request().method() === 'POST' &&
            res.ok()
    );
    await fileBlock.locator('input[type="file"]').setInputFiles({
        name: 'template-spec.pdf',
        mimeType: 'application/pdf',
        buffer: PDF_BYTES,
    });
    await uploadResponse;
    await expect(fileBlock.locator('.wp-block-file__button')).toBeVisible();
    await expect(page.getByLabel('Show inline embed')).toBeChecked();
    await saveEditor(page);

    // Create an unsynced page template from this source page via Abilities REST.
    const createdTemplate = await site.post('/wp-abilities/v1/abilities/wp-mem/create-page-template/run', {
        input: {
            title: 'PDF Spec Template',
            sourcePageId: sourceId,
        },
    });
    expect(createdTemplate.synced).toBe(false);
    expect(createdTemplate.content).toContain('wp-block-file__embed');

    // Apply the template twice via Abilities REST and verify fresh distinct block IDs.
    const instA = await site.post('/wp-abilities/v1/abilities/wp-mem/apply-page-template/run', {
        input: { templateId: createdTemplate.id, title: 'PDF Instance A' },
    });
    const instB = await site.post('/wp-abilities/v1/abilities/wp-mem/apply-page-template/run', {
        input: { templateId: createdTemplate.id, title: 'PDF Instance B' },
    });
    expect(instA.pageId).not.toBe(instB.pageId);
    expect(instA.blockIds.length).toBeGreaterThan(0);
    expect(instA.blockIds.filter((bid) => instB.blockIds.includes(bid))).toEqual([]);

    // Open Instance A in Gutenberg, confirm zero block recovery warnings, edit its paragraph, and save.
    const canvasA = await site.editor(page, instA.pageId);
    await expect(canvasA.getByText('Placeholder brief summary.')).toBeVisible();
    await expect(canvasA.locator('.block-editor-warning')).toHaveCount(0);
    const validBlocks = await page.evaluate(() =>
        wp.data.select('core/block-editor').getBlocks().every((block) => block.isValid)
    );
    expect(validBlocks).toBe(true);

    await canvasA.locator('p', { hasText: 'Placeholder brief summary.' }).click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.insertText('Customized brief for instance A.');
    await saveEditor(page);

    // Instance A reflects its edit while Instance B keeps the original placeholder and both retain PDF links.
    await site.open(page, `read/${instA.pageId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Customized brief for instance A.');
    await expect(page.locator('.wm-doc-body .wp-block-file a.wp-block-file__button')).toBeVisible();

    await site.open(page, `read/${instB.pageId}`);
    await expect(page.locator('.wm-doc-body')).toContainText('Placeholder brief summary.');
    await expect(page.locator('.wm-doc-body .wp-block-file a.wp-block-file__button')).toBeVisible();
});
