import { test, expect, saveEditor } from './fixtures.mjs';

/**
 * Focus an empty paragraph on the Gutenberg canvas (clicking the default appender if present).
 */
async function focusEmptyParagraph(canvas) {
    const appender = canvas.getByRole('button', { name: 'Add default block' });
    if (await appender.isVisible()) {
        await appender.click();
    } else {
        await canvas.locator('p[data-empty="true"]').last().click();
    }
}

/**
 * Select an exact substring inside a RichText element inside the Gutenberg canvas.
 */
async function selectTextIn(locator, phrase) {
    await locator.click();
    await locator.evaluate((el, target) => {
        const doc = el.ownerDocument;
        const walker = doc.createTreeWalker(el, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode())) {
            const index = node.data.indexOf(target);
            if (index !== -1) {
                const range = doc.createRange();
                range.setStart(node, index);
                range.setEnd(node, index + target.length);
                const selection = doc.defaultView.getSelection();
                selection.removeAllRanges();
                selection.addRange(range);
                doc.dispatchEvent(new Event('selectionchange'));
                return;
            }
        }
        throw new Error(`Could not find text "${target}" in block.`);
    }, phrase);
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
test('#5.3 toggles checklist items interactively in reading view and editor and persists state', async ({
    page,
    site,
}) => {
    const content = [
        '<!-- wp:wp-mem/checklist {"items":[{"id":"t1","text":"Book conference room","checked":false},{"id":"t2","text":"Send meeting summary","checked":false},{"id":"t3","text":"Update roadmap","checked":true}]} /-->',
        '<!-- wp:wp-mem/callout {"tone":"warning","icon":"alert"} --><p>Budget approval closes Friday.</p><!-- /wp:wp-mem/callout -->',
    ].join('\n');
    const id = await site.createPage('Action Items', content);

    await site.open(page, `read/${id}`);
    const checklist = page.locator('.wm-doc-body [data-wp-mem-checklist="true"]');
    const roomBox = checklist.getByRole('checkbox', { name: 'Book conference room' });
    const summaryBox = checklist.getByRole('checkbox', { name: 'Send meeting summary' });
    const roadmapBox = checklist.getByRole('checkbox', { name: 'Update roadmap' });

    await expect(checklist).toHaveAttribute('data-wp-mem-bound', 'true');
    await expect(roomBox).not.toBeChecked();
    await expect(summaryBox).not.toBeChecked();
    await expect(roadmapBox).toBeChecked();

    // Toggle two items from the reading view and wait for each toggle POST to finish.
    const toggle1 = page.waitForResponse(
        (res) => decodeURIComponent(res.url()).includes('/wp-mem/v1/checklist/toggle') && res.status() === 200,
    );
    await summaryBox.click();
    await toggle1;

    const toggle2 = page.waitForResponse(
        (res) => decodeURIComponent(res.url()).includes('/wp-mem/v1/checklist/toggle') && res.status() === 200,
    );
    await roadmapBox.click();
    await toggle2;

    let callout;
    await test.step('Reload and confirm persisted states plus intact adjacent callout.', async () => {
        await page.reload();
        await expect(page.locator('#wm-sidebar')).toBeVisible();
        const reloadedChecklist = page.locator('.wm-doc-body [data-wp-mem-checklist="true"]');
        await expect(reloadedChecklist.getByRole('checkbox', { name: 'Book conference room' })).not.toBeChecked();
        await expect(reloadedChecklist.getByRole('checkbox', { name: 'Send meeting summary' })).toBeChecked();
        await expect(reloadedChecklist.getByRole('checkbox', { name: 'Update roadmap' })).not.toBeChecked();
        callout = page.locator('.wm-doc-body aside.wp-mem-callout');
        await expect(callout).toHaveAttribute('data-tone', 'warning');
        await expect(callout).toContainText('Budget approval closes Friday.');

    });
    let canvas;
    await test.step('Reopen in Gutenberg, verify matching states, add a new item, save, and verify again.', async () => {
        canvas = await site.editor(page, id);
        await expect(canvas.locator('.wp-mem-callout')).toHaveAttribute('data-tone', 'warning');
        await expect(canvas.locator('.wp-mem-callout')).toContainText('Budget approval closes Friday.');
        const editorChecklist = canvas.locator('.wp-mem-checklist');
        await expect(editorChecklist.getByRole('checkbox', { name: /Book conference room/ })).not.toBeChecked();
        await expect(editorChecklist.getByRole('checkbox', { name: /Send meeting summary/ })).toBeChecked();
        await expect(editorChecklist.getByRole('checkbox', { name: /Update roadmap/ })).not.toBeChecked();

        await editorChecklist.locator('.wp-mem-checklist__text').first().click();
        await editorChecklist.getByRole('button', { name: 'Add task' }).click();
        await page.keyboard.type('Publish recap');
        await saveEditor(page);

        await site.open(page, `read/${id}`);
        await expect(page.locator('.wm-doc-body .wp-mem-checklist__text')).toHaveText([
            'Book conference room',
            'Send meeting summary',
            'Update roadmap',
            'Publish recap',
        ]);
    });
});
test('#6.2 applies bold, italic, highlight, link and inline code in one paragraph and persists them', async ({
    page,
    site,
    baseURL,
}) => {
    const dest = await site.createPage(
        'Design Hub',
        '<!-- wp:paragraph --><p>Correct target</p><!-- /wp:paragraph -->',
    );
    const url = new URL('/?page_id=' + dest, baseURL).href;
    const sentence = 'Review the launch brief, check urgent risks, open Design Hub, and run wp eval.';
    const id = await site.createPage(
        'Inline Formatting',
        `<!-- wp:paragraph --><p>${sentence}</p><!-- /wp:paragraph -->`,
    );

    const canvas = await site.editor(page, id);
    const paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
    await expect(paragraph).toContainText(sentence);

    const toolbar = page.locator('.block-editor-block-toolbar');

    // Bold "Review"
    await selectTextIn(paragraph, 'Review');
    await toolbar.getByRole('button', { name: 'Bold' }).click();

    // Italic "launch brief"
    await selectTextIn(paragraph, 'launch brief');
    await toolbar.getByRole('button', { name: 'Italic' }).click();

    // Highlight "urgent risks"
    await selectTextIn(paragraph, 'urgent risks');
    await toolbar.getByRole('button', { name: 'More', exact: true }).click();
    await page
        .getByRole('menuitemcheckbox', { name: 'Highlight' })
        .or(page.getByRole('menuitem', { name: 'Highlight' }))
        .click();
    await page.getByRole('tab', { name: 'Background' }).click();
    await page.locator('.components-popover .components-circular-option-picker__option').first().click();
    await page.keyboard.press('Escape');

    // Link "Design Hub"
    await selectTextIn(paragraph, 'Design Hub');
    await toolbar.getByRole('button', { name: 'Link' }).click();
    const urlInput = page
        .locator('.block-editor-link-control input[type="text"], .block-editor-url-input input')
        .first();
    await expect(urlInput).toBeVisible();
    await urlInput.fill(url);
    await page.keyboard.press('Enter');

    // Inline code "wp eval"
    await selectTextIn(paragraph, 'wp eval');
    await toolbar.getByRole('button', { name: 'More', exact: true }).click();
    await page
        .getByRole('menuitemcheckbox', { name: 'Inline code' })
        .or(page.getByRole('menuitem', { name: 'Inline code' }))
        .click();

    await saveEditor(page);

    let block;
    await test.step('Verify all five formats persist inside the single paragraph in reading view.', async () => {
        await site.open(page, `read/${id}`);
        const readP = page.locator('.wm-doc-body p').first();
        await expect(readP).toHaveText(sentence);
        await expect(readP.locator('strong')).toHaveText('Review');
        await expect(readP.locator('em')).toHaveText('launch brief');
        await expect(readP.locator('mark')).toHaveText('urgent risks');
        await expect(readP.locator('a')).toHaveText('Design Hub');
        await expect(readP.locator('a')).toHaveAttribute('href', url);
        await expect(readP.locator('code')).toHaveText('wp eval');
        const reopened = await site.editor(page, id);
        block = reopened.locator('p[data-type="core/paragraph"]').first();
        for (const [tag, text] of Object.entries({
            strong: 'Review',
            em: 'launch brief',
            mark: 'urgent risks',
            a: 'Design Hub',
            code: 'wp eval',
        }))
            await expect(block.locator(tag)).toHaveText(text);
        await site.open(page, 'read/' + id);
        await readP.locator('a').click();
        await expect(page.getByText('Correct target', { exact: true })).toBeVisible();
    });
});
test('#7.1 inserts a quote and a checklist from the keyboard slash menu and preserves earlier blocks', async ({
    page,
    site,
}) => {
    const id = await site.createPage(
        'Slash Insert',
        '<!-- wp:heading --><h2 class="wp-block-heading">Project Plan</h2><!-- /wp:heading -->',
    );

    const canvas = await site.editor(page, id);
    const heading = canvas.locator('h2[data-type="core/heading"]', { hasText: 'Project Plan' });
    await heading.click();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');

    // Insert Quote via slash command.
    await page.keyboard.type('/quo');
    const quoteOption = page.getByRole('option', { name: /Quote/i }).first();
    await expect(quoteOption).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(canvas.locator('blockquote')).toBeVisible();
    await page.keyboard.type('Stay focused.');

    let body;
    await test.step('Exit quote into a new empty paragraph and insert Checklist via slash command.', async () => {
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await page.keyboard.type('/checkl');
        const checklistOption = page.getByRole('option', { name: /Checklist/i }).first();
        await expect(checklistOption).toBeVisible();
        await page.keyboard.press('Enter');
        await expect(canvas.locator('.wp-mem-checklist')).toBeVisible();
        await canvas.locator('.wp-mem-checklist__text').first().click();
        await page.keyboard.type('Ship milestone');

        await saveEditor(page);

        await site.open(page, `read/${id}`);
        body = page.locator('.wm-doc-body');
        await expect(body.locator('h2')).toHaveText('Project Plan');
        await expect(body.locator('blockquote')).toContainText('Stay focused.');
        await expect(body.locator('.wp-mem-checklist__text')).toHaveText(['Ship milestone']);
    });
});
test('#7.2 dismisses the slash menu with Escape and ignores mid-sentence slashes', async ({ page, site }) => {
    const id = await site.createPage(
        'Slash Cancel',
        '<!-- wp:heading --><h2 class="wp-block-heading">Project Plan</h2><!-- /wp:heading -->',
    );

    const canvas = await site.editor(page, id);
    await canvas.locator('h2[data-type="core/heading"]', { hasText: 'Project Plan' }).click();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');

    // Open slash menu, then cancel with Escape.
    await page.keyboard.type('/cal');
    const calloutOption = page.getByRole('option', { name: /Callout/i }).first();
    await expect(calloutOption).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(calloutOption).toBeHidden();
    await expect(canvas.locator('.wp-mem-callout')).toHaveCount(0);

    const remaining = await canvas.locator('p[data-type="core/paragraph"]').last().innerText();
    expect(remaining).toBe('/cal');
    await expect(canvas.locator('h2')).toHaveText('Project Plan');
    let body;
    await test.step('Clear the aborted query and type a mid-sentence slash that must not open the slash menu.', async () => {
        await page.keyboard.press('ControlOrMeta+a');
        await page.keyboard.type('Check /quote later');
        await expect(page.getByRole('option', { name: /Quote/i })).toHaveCount(0);
        await expect(canvas.locator('blockquote')).toHaveCount(0);

        await saveEditor(page);

        await site.open(page, `read/${id}`);
        body = page.locator('.wm-doc-body');
        await expect(body.locator('h2')).toHaveText('Project Plan');
    });
});

for (const [prefix, selector] of [
    ['-', 'ul'],
    ['1.', 'ol'],
    ['>', 'blockquote'],
    ['##', 'h2'],
]) {
    test('#8.2 undo ' + prefix + ' restores the editable literal', async ({ page, site }) => {
        const id = await site.createPage('Markers', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->');
        const canvas = await site.editor(page, id);
        await focusEmptyParagraph(canvas);
        await page.keyboard.type(prefix + ' ');
        await expect(canvas.locator(selector)).toBeVisible();
        const undo = page.getByRole('button', { name: 'Undo', exact: true });
        await expect(undo).toHaveAttribute('aria-disabled', 'false');
        await undo.click();
        await expect(canvas.locator(selector)).toHaveCount(0);
        await expect(canvas.locator('p[data-type="core/paragraph"]').first()).toContainText(prefix);
    });
}
test('#12.1 moves a multi-block selection together and persists the new order', async ({ page, site }) => {
    const content = [
        '<!-- wp:paragraph --><p>Intro paragraph</p><!-- /wp:paragraph -->',
        '<!-- wp:heading --><h2>Goals section</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Ship v1 milestone</p><!-- /wp:paragraph -->',
        '<!-- wp:paragraph --><p>Discuss v2</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Check scope</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:paragraph --><p>Next steps</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Multi-Block Move', content);

    const canvas = await site.editor(page, id);
    await expect(canvas.getByText('Goals section')).toBeVisible();

    // Select the heading, two paragraphs and the entire list together.
    await multiSelectListViewRange(page, 1, 4);
    await expect(canvas.locator('.is-multi-selected')).toHaveCount(4);

    // Move the entire selected range down past "Next steps".
    const toolbar = page.locator('.block-editor-block-toolbar');
    await toolbar.getByRole('button', { name: 'Move down' }).click();

    await saveEditor(page);

    // Verify persisted block order in wp-mem workspace reader.
    await site.open(page, `read/${id}`);
    const blocks = page.locator('.wm-doc-body > p, .wm-doc-body > h2, .wm-doc-body > ul');
    await expect(blocks).toHaveText([
        'Intro paragraph',
        'Next steps',
        'Goals section',
        'Ship v1 milestone',
        'Discuss v2',
        'Check scope',
    ]);
});
test('#13.1 #13.2 pastes into a Code block in Gutenberg preserving indentation, blank lines, and literal angle brackets', async ({
    page,
    site,
}) => {
    const id = await site.createPage('Code Block Authoring');
    const canvas = await site.editor(page, id);

    await insertBlockViaInserter(page, 'code', 'Code');
    const codeInput = canvas.locator('pre.wp-block-code code');
    await expect(codeInput).toBeVisible();
    await codeInput.click();

    const snippet = ['function ok(a, b) {', '  if (a < b && b > 0) {', '', '    return "<tag>";', '  }', '}'].join(
        '\n',
    );
    await page.context().grantPermissions(['clipboard-write', 'clipboard-read']);
    await page.evaluate((s) => navigator.clipboard.writeText(s), snippet);
    await page.keyboard.press('ControlOrMeta+v');
    console.log('paste equality', (await codeInput.innerText()) === snippet);
    expect(await codeInput.innerText()).toBe(snippet);
    await saveEditor(page);

    // Verify in wp-mem workspace reader.
    await site.open(page, `read/${id}`);
    const readerCode = page.locator('.wm-doc-body pre.wp-block-code code');
    await expect(readerCode).toBeVisible();
    await expect(readerCode).toHaveJSProperty('textContent', snippet);
    await expect(page.locator('.wm-doc-body tag')).toHaveCount(0);

    await readerCode.evaluate((el) => {
        const r = document.createRange();
        r.selectNodeContents(el);
        getSelection().removeAllRanges();
        getSelection().addRange(r);
    });
    await page.keyboard.press('ControlOrMeta+c');
    const plain = await page.context().newPage();
    await plain.goto('/robots.txt');
    await plain.setContent('<textarea></textarea>');
    await plain.locator('textarea').focus();
    await plain.keyboard.press('ControlOrMeta+v');
    await expect(plain.locator('textarea')).toHaveValue(snippet);
    // Verify on the public WordPress frontend as a visitor.
    const frontPage = await visitPublicPage(site, id);
    const frontCode = frontPage.locator('pre.wp-block-code code');
    await expect(frontCode).toBeVisible();
    await expect(frontCode).toHaveJSProperty('textContent', snippet);
});
test('#14.1 #14.2 inserts a row and deletes a column in an existing Table block while keeping cells aligned', async ({
    page,
    site,
}) => {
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

    async function change(cell, action) {
        await cell.click();
        await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Edit table' }).click();
        await page.getByRole('menuitem', { name: action, exact: true }).click();
    }
    await change(table.locator('tbody tr').nth(2).locator('td').first(), 'Delete row');
    await change(table.locator('thead th').nth(0), 'Insert column after');
    await expect(table.locator('thead th')).toHaveCount(4);
    // Delete the middle "Storage" column.
    await table.locator('thead th').nth(1).click();
    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Edit table' }).click();
    await page.getByRole('menuitem', { name: 'Delete column' }).click();

    await saveEditor(page);

    for (const location of ['editor', 'reader']) {
        if (location === 'reader') await site.open(page, 'read/' + id);
        const container = location === 'reader' ? page.locator('.wm-doc-body') : await site.editor(page, id);
        const t = container.locator('figure.wp-block-table table');
        await expect(t.locator('thead th')).toHaveText(['Plan', 'Storage', 'Price']);
        await expect(t.locator('tbody td')).toHaveText(['Starter', '10 GB', '$0', 'Team', '100 GB', '$12']);
        await expect(t.locator('tfoot td')).toHaveText(['Summary', '2 tiers', '$25']);
    }
});
