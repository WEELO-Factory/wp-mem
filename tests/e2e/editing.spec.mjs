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
        let node = walker.nextNode();
        while (node) {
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
            node = walker.nextNode();
        }
        throw new Error(`Could not find text "${target}" in block.`);
    }, phrase);
}

/**
 * Open the block toolbar "Options" menu for the currently selected block.
 */
async function openBlockOptions(page) {
    const toolbar = page.locator('.block-editor-block-toolbar');
    await expect(toolbar).toBeVisible();
    await toolbar.getByRole('button', { name: 'Options' }).click();
    const menu = page.getByRole('menu', { name: 'Options' });
    await expect(menu).toBeVisible();
    return menu;
}

/**
 * Transform the currently selected block using the block switcher in the toolbar.
 */
async function transformBlockTo(page, currentBlockLabel, targetBlockLabel) {
    const toolbar = page.locator('.block-editor-block-toolbar');
    await expect(toolbar).toBeVisible();
    await toolbar.getByRole('button', { name: currentBlockLabel, exact: true }).click();
    const menu = page.getByRole('menu', { name: currentBlockLabel });
    await expect(menu).toBeVisible();
    await menu.getByRole('menuitem', { name: new RegExp(`(?:^|\\s)${targetBlockLabel}$`) }).click();
}

// #4 – Create a page inside a collection

test('#4 creates a record inside a database without affecting sibling databases', async ({ page, site }) => {
    const { database: sprintDb } = await site.post('/wp-mem/v1/databases', { title: 'Sprint Tasks' });
    const { database: docsDb } = await site.post('/wp-mem/v1/databases', { title: 'Team Docs' });

    await site.open(page, `database/${sprintDb.id}`);
    await expect(page.getByRole('heading', { name: 'Sprint Tasks' })).toBeVisible();

    await page.getByRole('button', { name: 'New record' }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await expect(dialog).toBeVisible();

    await dialog.getByLabel('Title').fill('Sprint Retro');
    await dialog.getByLabel('Notes').fill('Review shipped milestones.');
    await dialog.getByRole('button', { name: 'Create' }).click();
    await expect(dialog).toBeHidden();

    const recordButton = page.locator('#wm-content').getByRole('button', { name: 'Sprint Retro', exact: true });
    await expect(recordButton).toBeVisible();
    await recordButton.click();

    await expect(page).toHaveURL(/#\/read\/\d+/);
    await expect(page.locator('#wm-content h1')).toHaveText('Sprint Retro');
    await expect(page.locator('#wm-content').getByRole('button', { name: 'Sprint Tasks' })).toBeVisible();
    await expect(page.locator('#wm-content')).toContainText('Review shipped milestones.');

    // Reloading preserves collection membership and field values.
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('#wm-content h1')).toHaveText('Sprint Retro');
    await expect(page.locator('#wm-content').getByRole('button', { name: 'Sprint Tasks' })).toBeVisible();

    // Sibling database remains unaffected.
    await site.open(page, `database/${docsDb.id}`);
    await expect(page.getByRole('heading', { name: 'Team Docs' })).toBeVisible();
    await expect(page.locator('#wm-content').getByRole('button', { name: 'Sprint Retro', exact: true })).toHaveCount(0);
});

test('#4 creates a database record with open editor enabled and persists body content', async ({ page, site }) => {
    const { database: releaseDb } = await site.post('/wp-mem/v1/databases', { title: 'Product Releases' });

    await site.open(page, `database/${releaseDb.id}`);
    await expect(page.getByRole('heading', { name: 'Product Releases' })).toBeVisible();

    await page.getByRole('button', { name: 'New record' }).click();
    const dialog = page.getByRole('dialog', { name: 'New record' });
    await expect(dialog).toBeVisible();

    await dialog.getByLabel('Title').fill('Release Checklist');
    await dialog.getByLabel('Open editor after creating').check();
    await dialog.getByRole('button', { name: 'Create' }).click();
    await expect(dialog).toBeHidden();

    await expect(page).toHaveURL(/#\/edit\/\d+/);
    const embedFrame = page.frameLocator('iframe.wm-editor');
    const editorCanvas = embedFrame.frameLocator('iframe[name="editor-canvas"]');
    const canvasBody = editorCanvas.locator('.is-root-container');
    await expect(canvasBody).toBeVisible({ timeout: 20_000 });

    await focusEmptyParagraph(editorCanvas);
    await page.keyboard.type('Verify staging deploy.');

    const saveBtn = page.locator('#wm-page-actions').getByRole('button', { name: 'Save', exact: true });
    await saveBtn.click();
    await expect(page.locator('.components-snackbar')).toContainText('Page saved.');

    await page.locator('#wm-page-actions').getByRole('button', { name: 'Read', exact: true }).click();
    await expect(page).toHaveURL(/#\/read\/\d+/);
    await expect(page.locator('#wm-content h1')).toHaveText('Release Checklist');
    await expect(page.locator('.wm-doc-body')).toContainText('Verify staging deploy.');
    await expect(page.locator('#wm-content').getByRole('button', { name: 'Product Releases' })).toBeVisible();

    // Navigating back to the collection lists the newly created record.
    await page.locator('#wm-content').getByRole('button', { name: 'Product Releases' }).click();
    await expect(page).toHaveURL(new RegExp(`#/database/${releaseDb.id}`));
    await expect(page.locator('#wm-content').getByRole('button', { name: 'Release Checklist', exact: true })).toBeVisible();
});

// #5 – Headings, lists, checklists, toggles, quotes, dividers and callouts

test('#5 authors and persists headings, lists, toggles, quotes, dividers, checklists and callouts', async ({ page, site }) => {
    const seedContent = [
        '<!-- wp:heading --><h2 class="wp-block-heading">Weekly Sync</h2><!-- /wp:heading -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Review milestones</li><!-- /wp:list-item --><!-- wp:list-item --><li>Confirm owners</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:details --><details class="wp-block-details"><summary>Past Decisions</summary><!-- wp:paragraph --><p>Adopted weekly demos.</p><!-- /wp:paragraph --></details><!-- /wp:details -->',
        '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Ship small increments.</p><!-- /wp:paragraph --><cite>Team Handbook</cite></blockquote><!-- /wp:quote -->',
        '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->',
    ].join('\n');
    const id = await site.createPage('Structured Notes', seedContent);

    const canvas = await site.editor(page, id);
    await expect(canvas.locator('h2[data-type="core/heading"]', { hasText: 'Weekly Sync' })).toBeVisible();

    // Insert a Checklist block via the block inserter.
    const inserterToggle = page.getByRole('button', { name: 'Block Inserter', exact: true });
    await inserterToggle.click();
    const inserterSearch = page.getByRole('searchbox', { name: 'Search' });
    await inserterSearch.fill('Checklist');
    await page.getByRole('listbox', { name: 'Blocks' }).getByRole('option', { name: /Checklist/ }).first().click();

    const checklistBlock = canvas.locator('.wp-mem-checklist');
    await expect(checklistBlock).toBeVisible();
    await checklistBlock.locator('.wp-mem-checklist__text').first().click();
    await page.keyboard.type('Confirm release window');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Notify stakeholders');

    // Insert a Callout block and switch its tone to Warning.
    if (!(await inserterSearch.isVisible())) {
        await inserterToggle.click();
    }
    await inserterSearch.fill('Callout');
    await page.getByRole('listbox', { name: 'Blocks' }).getByRole('option', { name: /Callout/ }).first().click();

    const calloutBlock = canvas.locator('.wp-mem-callout');
    await expect(calloutBlock).toBeVisible();
    await calloutBlock.locator('p').click();
    await page.keyboard.type('Next release freezes Thursday.');

    await page.getByLabel('Tone', { exact: true }).selectOption('warning');
    await expect(calloutBlock).toHaveAttribute('data-tone', 'warning');

    await saveEditor(page);

    // Verify every block type in the wp-mem reading view.
    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('h2')).toHaveText('Weekly Sync');
    await expect(body.locator('ul.wp-block-list li')).toHaveText(['Review milestones', 'Confirm owners']);

    const details = body.locator('details');
    await expect(details.locator('summary')).toHaveText('Past Decisions');
    await expect(details).not.toHaveAttribute('open', '');
    await details.locator('summary').click();
    await expect(details).toHaveAttribute('open', '');
    await expect(details).toContainText('Adopted weekly demos.');

    await expect(body.locator('blockquote')).toContainText('Ship small increments.');
    await expect(body.locator('blockquote cite')).toHaveText('Team Handbook');
    await expect(body.locator('hr')).toBeVisible();

    const readChecklist = body.locator('[data-wp-mem-checklist="true"]');
    await expect(readChecklist.locator('.wp-mem-checklist__text')).toHaveText([
        'Confirm release window',
        'Notify stakeholders',
    ]);

    const readCallout = body.locator('aside.wp-mem-callout[role="note"]');
    await expect(readCallout).toHaveAttribute('data-tone', 'warning');
    await expect(readCallout).toContainText('Next release freezes Thursday.');
});

test('#5 toggles checklist items interactively in reading view and editor and persists state', async ({ page, site }) => {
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
        (res) => decodeURIComponent(res.url()).includes('/wp-mem/v1/checklist/toggle') && res.status() === 200
    );
    await summaryBox.click();
    await toggle1;

    const toggle2 = page.waitForResponse(
        (res) => decodeURIComponent(res.url()).includes('/wp-mem/v1/checklist/toggle') && res.status() === 200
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
    let editorChecklist;
    await test.step('Reopen in Gutenberg, verify matching states, add a new item, save, and verify again.', async () => {
        canvas = await site.editor(page, id);
        editorChecklist = canvas.locator('.wp-mem-checklist');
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

test('#5 renders checklists as read-only for a subscriber and sanitizes unsafe checklist HTML in the editor (#549)', async ({ site }) => {
    const content = [
        '<!-- wp:wp-mem/checklist {"items":[{"id":"t1","text":"Book conference room","checked":true},{"id":"t2","text":"Send meeting summary","checked":false}]} /-->',
        '<!-- wp:wp-mem/callout {"tone":"info","icon":"info"} --><p>Read-only notice.</p><!-- /wp:wp-mem/callout -->',
    ].join('\n');
    const id = await site.createPage('Shared Checklist', content);

    const readerPage = await site.login('reader');
    await site.open(readerPage, `read/${id}`);

    const checklist = readerPage.locator('.wm-doc-body [data-wp-mem-checklist="true"]');
    await expect(checklist).toHaveAttribute('data-editable', 'false');
    await expect(checklist.getByRole('checkbox', { name: 'Book conference room' })).toBeChecked();
    await expect(checklist.getByRole('checkbox', { name: 'Book conference room' })).toBeDisabled();
    await expect(checklist.getByRole('checkbox', { name: 'Send meeting summary' })).not.toBeChecked();
    await expect(checklist.getByRole('checkbox', { name: 'Send meeting summary' })).toBeDisabled();
    await expect(readerPage.locator('.wm-doc-body aside.wp-mem-callout')).toContainText('Read-only notice.');

    // #549: Admin saves a checklist with synthetic unsafe item HTML alongside supported inline formatting.
    const marker = 'window.__wpMem549Triggered = (window.__wpMem549Triggered || 0) + 1';
    const items = [
        {
            id: 't1',
            text:
                `<img src="x" onerror="${marker}">Review <strong>bold</strong>, <em>italic</em>, ` +
                `<code>wp eval</code>, <s>done</s>, ` +
                `<mark style="background-color:#ffe082;position:fixed" class="has-inline-color">highlight</mark>, ` +
                `<a href="https://docs.example.com/spec" rel="nofollow OpEnEr" target="_blank" onclick="${marker}">Spec</a>, and ` +
                `<a href="docs/setup">Setup</a>`,
            checked: false,
        },
        {
            id: 't2',
            text: `<svg onload="${marker}"><script>${marker}</script></svg><iframe srcdoc="<script>${marker}</script>"></iframe>`,
            checked: false,
        },
        {
            id: 't3',
            text:
                `<a href="javascript:void(0)" onclick="${marker}">Plain</a> ` +
                `<a href="https://">Hostless</a> ` +
                `<a href="https:///evil.example">Triple</a> ` +
                `<a href="http:evil.example">NoSlashes</a> ` +
                `<a href="https://\\evil.example">Backslash</a> ` +
                `<a href="//evil.example/x">ProtoRel</a>`,
            checked: true,
        },
    ];
    const sanitizedId = await site.createPage(
        'Checklist Editor Sanitization',
        `<!-- wp:wp-mem/checklist ${JSON.stringify({ items })} /-->`
    );

    // Open in Gutenberg as a second editor (editor user) to verify cross-editor protection.
    const editorPage = await site.login('editor');
    const canvas = await site.editor(editorPage, sanitizedId);
    const editorChecklist = canvas.locator('.wp-mem-checklist');
    await expect(editorChecklist).toBeVisible();

    const helpersLoaded = await editorPage.evaluate(
        () => Boolean(window.wpMemHelpers && typeof window.wpMemHelpers.isSafeLinkUrl === 'function')
    );
    expect(helpersLoaded).toBe(true);

    const outerTriggered = await editorPage.evaluate(() => window.__wpMem549Triggered || 0);
    const canvasTriggered = await editorChecklist.evaluate(
        (el) => el.ownerDocument.defaultView.__wpMem549Triggered || 0
    );
    expect(outerTriggered).toBe(0);
    expect(canvasTriggered).toBe(0);

    await expect(editorChecklist.locator('img, script, iframe, style')).toHaveCount(0);
    await expect(editorChecklist.locator('.wp-mem-checklist__text').locator('img, svg, script, iframe, style')).toHaveCount(0);
    const unsafeAttrs = await editorChecklist.evaluate((el) => {
        const found = [];
        for (const node of el.querySelectorAll('*')) {
            for (const attr of node.attributes) {
                if (attr.name.toLowerCase().startsWith('on')) {
                    found.push(`${node.tagName}:${attr.name}`);
                }
            }
        }
        return found;
    });
    expect(unsafeAttrs).toEqual([]);

    await expect(
        editorChecklist.getByRole('checkbox', {
            name: 'Toggle completion for Review bold, italic, wp eval, done, highlight, Spec, and Setup',
        })
    ).not.toBeChecked();
    await expect(editorChecklist.getByRole('checkbox', { name: 'Toggle completion for Task 2' })).not.toBeChecked();
    await expect(
        editorChecklist.getByRole('checkbox', {
            name: 'Toggle completion for Plain Hostless Triple NoSlashes Backslash ProtoRel',
        })
    ).toBeChecked();

    const firstText = editorChecklist.locator('.wp-mem-checklist__text').first();
    await expect(firstText.locator('strong')).toHaveText('bold');
    await expect(firstText.locator('em')).toHaveText('italic');
    await expect(firstText.locator('code')).toHaveText('wp eval');
    await expect(firstText.locator('s')).toHaveText('done');
    await expect(firstText.locator('a')).toHaveText(['Spec', 'Setup']);
    await expect(firstText.locator('a').nth(0)).toHaveAttribute('href', 'https://docs.example.com/spec');
    await expect(firstText.locator('a').nth(0)).toHaveAttribute('target', '_blank');
    await expect(firstText.locator('a').nth(0)).toHaveAttribute('rel', 'nofollow noopener noreferrer');
    await expect(firstText.locator('a').nth(1)).toHaveAttribute('href', 'docs/setup');
    await expect(firstText.locator('a').nth(1)).not.toHaveAttribute('rel');
    const markStyle = await firstText.locator('mark').evaluate((el) => {
        const cs = el.ownerDocument.defaultView.getComputedStyle(el);
        return {
            text: el.textContent,
            attrStyle: el.getAttribute('style') || '',
            backgroundColor: cs.backgroundColor,
            position: cs.position,
        };
    });
    expect(markStyle.text).toBe('highlight');
    expect(markStyle.attrStyle).not.toContain('position');
    expect(markStyle.backgroundColor).toBe('rgb(255, 224, 130)');
    expect(markStyle.position).toBe('static');
    await expect(editorChecklist.locator('.wp-mem-checklist__text').nth(2).locator('a')).toHaveCount(0);
    await expect(editorChecklist.locator('.wp-mem-checklist__text').nth(2)).toHaveText(
        'Plain Hostless Triple NoSlashes Backslash ProtoRel'
    );

    // Toggling and saving persists the sanitized checklist with all supported formatting intact.
    await editorChecklist
        .getByRole('checkbox', {
            name: 'Toggle completion for Review bold, italic, wp eval, done, highlight, Spec, and Setup',
        })
        .click();
    await saveEditor(editorPage);

    // Subscriber sees sanitized reading view with formatting preserved and cannot toggle via REST.
    await site.open(readerPage, `read/${sanitizedId}`);
    const readChecklist = readerPage.locator('.wm-doc-body [data-wp-mem-checklist="true"]');
    await expect(readChecklist).toHaveAttribute('data-editable', 'false');
    await expect(readChecklist.locator('img, svg, script, iframe')).toHaveCount(0);
    const readFirst = readChecklist.locator('.wp-mem-checklist__text').first();
    await expect(readFirst.locator('strong')).toHaveText('bold');
    await expect(readFirst.locator('em')).toHaveText('italic');
    await expect(readFirst.locator('code')).toHaveText('wp eval');
    await expect(readFirst.locator('s')).toHaveText('done');
    await expect(readFirst.locator('mark')).toHaveText('highlight');
    await expect(readFirst.locator('a').nth(0)).toHaveAttribute('href', 'https://docs.example.com/spec');
    await expect(readFirst.locator('a').nth(0)).toHaveAttribute('target', '_blank');
    await expect(readFirst.locator('a').nth(0)).toHaveAttribute('rel', 'noopener noreferrer');
    await expect(readFirst.locator('a').nth(1)).toHaveAttribute('href', 'docs/setup');
    await expect(readChecklist.locator('.wp-mem-checklist__text').nth(2).locator('a')).toHaveCount(0);
    await expect(readChecklist.locator('input[type="checkbox"]').first()).toBeChecked();
    await expect(readChecklist.locator('input[type="checkbox"]').first()).toBeDisabled();

    const readerNonce = await (
        await readerPage.context().request.get('/wp-admin/admin-ajax.php?action=rest-nonce')
    ).text();
    const deniedToggle = await readerPage.context().request.post('/?rest_route=/wp-mem/v1/checklist/toggle', {
        headers: { 'X-WP-Nonce': readerNonce },
        data: { post_id: sanitizedId, block_index: 0, item_id: 't1', checked: false },
    });
    expect(deniedToggle.status()).toBe(403);
});

test('#5 preserves callout icons, custom colors, nested callout content, and checklist Enter split and exit', async ({ page, site }) => {
    const content = [
        '<!-- wp:wp-mem/callout {"tone":"warning","icon":"alert"} -->\n<!-- wp:paragraph --><p>Freeze starts Thursday.</p><!-- /wp:paragraph -->\n<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Notify release lead</li><!-- /wp:list-item --></ul><!-- /wp:list -->\n<!-- /wp:wp-mem/callout -->',
        '<!-- wp:wp-mem/callout {"tone":"info","icon":"info","style":{"color":{"background":"#e0f2fe","text":"#14532d"}}} -->\n<!-- wp:paragraph --><p>Custom colored callout.</p><!-- /wp:paragraph -->\n<!-- /wp:wp-mem/callout -->',
        '<!-- wp:wp-mem/checklist {"items":[{"id":"t1","text":"Draft launch notes","checked":false}]} /-->',
    ].join('\n\n');
    const id = await site.createPage('Callout Colors And Checklist Enter', content);

    const canvas = await site.editor(page, id);
    const editorCallouts = canvas.locator('.wp-mem-callout');
    await expect(editorCallouts).toHaveCount(2);

    await test.step('Every block should open cleanly without Gutenberg recovery.', async () => {
        const validStates = await page.evaluate(() =>
            wp.data.select('core/block-editor').getBlocks().map((b) => ({ name: b.name, valid: b.isValid }))
        );
        expect(validStates).toEqual([
            { name: 'wp-mem/callout', valid: true },
            { name: 'wp-mem/callout', valid: true },
            { name: 'wp-mem/checklist', valid: true },
        ]);

    });
    let editorColors;
    let checklist;
    await test.step('Both callouts render visible SVG icons in the editor, and custom colors are applied.', async () => {
        for (let i = 0; i < 2; i++) {
            const iconSvg = editorCallouts.nth(i).locator('.wp-mem-callout__icon svg');
            await expect(iconSvg).toBeVisible();
            const box = await iconSvg.boundingBox();
            expect(box && box.width > 0 && box.height > 0).toBe(true);
        }
        editorColors = await editorCallouts.nth(1).evaluate((el) => {
            const s = el.ownerDocument.defaultView.getComputedStyle(el);
            return { backgroundColor: s.backgroundColor, color: s.color };
        });
        expect(editorColors.backgroundColor).toBe('rgb(224, 242, 254)');
        expect(editorColors.color).toBe('rgb(20, 83, 45)');
        await expect(editorCallouts.nth(0).locator('ul li')).toHaveText(['Notify release lead']);

        // Split "Draft launch notes" at the caret after "Draft " with Enter.
        checklist = canvas.locator('.wp-mem-checklist');
        const firstRow = checklist.locator('.wp-mem-checklist__text').first();
        await firstRow.click();
        await firstRow.evaluate((el) => {
            const doc = el.ownerDocument;
            const walker = doc.createTreeWalker(el, NodeFilter.SHOW_TEXT);
            const node = walker.nextNode();
            const range = doc.createRange();
            range.setStart(node, 6);
            range.collapse(true);
            const sel = doc.defaultView.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
            doc.dispatchEvent(new Event('selectionchange'));
        });
        await page.keyboard.press('Enter');
        await expect(checklist.locator('.wp-mem-checklist__text')).toHaveText(['Draft', 'launch notes']);

    });
    let readerPage;
    let visitor;
    await test.step('Press End + Enter (new empty task) + Enter (remove blank row and exit into a paragraph).', async () => {
        await page.keyboard.press('End');
        await page.keyboard.press('Enter');
        await expect(checklist.locator('.wp-mem-checklist__item')).toHaveCount(3);
        await page.keyboard.press('Enter');
        await expect(checklist.locator('.wp-mem-checklist__item')).toHaveCount(2);
        await page.keyboard.type('After checklist');
        await expect(canvas.locator('p[data-type="core/paragraph"]', { hasText: 'After checklist' })).toBeVisible();

        await saveEditor(page);

        const assertRendered = async (targetPage, rootSelector, expectReadOnly = false) => {
            const root = targetPage.locator(rootSelector);
            const callouts = root.locator('aside.wp-mem-callout');
            await expect(callouts).toHaveCount(2);
            await expect(callouts.nth(0)).toHaveAttribute('data-tone', 'warning');
            await expect(callouts.nth(0)).toContainText('Freeze starts Thursday.');
            await expect(callouts.nth(0).locator('ul li')).toHaveText(['Notify release lead']);

            for (let i = 0; i < 2; i++) {
                const svg = callouts.nth(i).locator('.wp-mem-callout__icon svg');
                await expect(svg).toBeVisible();
                const box = await svg.boundingBox();
                expect(box && box.width > 0 && box.height > 0).toBe(true);
            }

            const renderedColors = await callouts.nth(1).evaluate((el) => {
                const s = el.ownerDocument.defaultView.getComputedStyle(el);
                return { backgroundColor: s.backgroundColor, color: s.color };
            });
            expect(renderedColors).toEqual(editorColors);

            await expect(root.locator('.wp-mem-checklist__text')).toHaveText(['Draft', 'launch notes']);
            await expect(root.locator('> p, .wp-mem-checklist + p')).toContainText('After checklist');
            if (expectReadOnly) {
                await expect(root.locator('[data-wp-mem-checklist="true"] input[type="checkbox"]').first()).toBeDisabled();
            }
        };

        // Signed-in editor workspace reader.
        await site.open(page, `read/${id}`);
        await assertRendered(page, '.wm-doc-body');

        // Signed-in read-only subscriber workspace reader.
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${id}`);
        await assertRendered(readerPage, '.wm-doc-body', true);

        // Logged-out published page.
        visitor = await site.visitor();
        await visitor.goto('/?page_id=' + id);
        await assertRendered(visitor, '.entry-content, main');
    });
});

// #6 – Inline text styles, links and code

test('#6 applies bold, italic, highlight, link and inline code in one paragraph and persists them', async ({ page, site }) => {
    const sentence = 'Review the launch brief, check urgent risks, open Design Hub, and run wp eval.';
    const id = await site.createPage('Inline Formatting', `<!-- wp:paragraph --><p>${sentence}</p><!-- /wp:paragraph -->`);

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
    await page.getByRole('menuitemcheckbox', { name: 'Highlight' }).or(page.getByRole('menuitem', { name: 'Highlight' })).click();
    await page.getByRole('tab', { name: 'Background' }).click();
    await page.locator('.components-popover .components-circular-option-picker__option').first().click();
    await page.keyboard.press('Escape');

    // Link "Design Hub"
    await selectTextIn(paragraph, 'Design Hub');
    await toolbar.getByRole('button', { name: 'Link' }).click();
    const urlInput = page.locator('.block-editor-link-control input[type="text"], .block-editor-url-input input').first();
    await expect(urlInput).toBeVisible();
    await urlInput.fill('https://docs.example.com/design');
    await page.keyboard.press('Enter');

    // Inline code "wp eval"
    await selectTextIn(paragraph, 'wp eval');
    await toolbar.getByRole('button', { name: 'More', exact: true }).click();
    await page.getByRole('menuitemcheckbox', { name: 'Inline code' }).or(page.getByRole('menuitem', { name: 'Inline code' })).click();

    await saveEditor(page);

    let readP;
    await test.step('Verify all five formats persist inside the single paragraph in reading view.', async () => {
        await site.open(page, `read/${id}`);
        readP = page.locator('.wm-doc-body p').first();
        await expect(readP).toHaveText(sentence);
        await expect(readP.locator('strong')).toHaveText('Review');
        await expect(readP.locator('em')).toHaveText('launch brief');
        await expect(readP.locator('mark')).toHaveText('urgent risks');
        await expect(readP.locator('a')).toHaveText('Design Hub');
        await expect(readP.locator('a')).toHaveAttribute('href', 'https://docs.example.com/design');
        await expect(readP.locator('code')).toHaveText('wp eval');
    });
});

test('#6 edits and removes an inline link without disturbing adjacent bold and code formatting', async ({ page, site }) => {
    const content =
        '<!-- wp:paragraph --><p><strong>Release</strong> notes for <a href="https://docs.example.com/old">API Guide</a> and <code>wp eval</code>.</p><!-- /wp:paragraph -->';
    const id = await site.createPage('Edit Inline Link', content);

    // Edit the existing link destination.
    let canvas = await site.editor(page, id);
    let paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
    await paragraph.locator('a', { hasText: 'API Guide' }).click();
    const linkPopover = page.locator('.block-editor-link-control');
    await expect(linkPopover).toBeVisible();
    await linkPopover.getByRole('button', { name: 'Edit' }).click();
    const linkInput = linkPopover.getByRole('combobox', { name: 'Link' }).or(linkPopover.getByLabel('Link', { exact: true }));
    await linkInput.fill('https://docs.example.com/v2');
    await linkPopover.getByRole('button', { name: 'Apply' }).click();
    await saveEditor(page);

    await site.open(page, `read/${id}`);
    let readP = page.locator('.wm-doc-body p').first();
    await expect(readP.locator('a')).toHaveAttribute('href', 'https://docs.example.com/v2');
    await expect(readP.locator('strong')).toHaveText('Release');
    await expect(readP.locator('code')).toHaveText('wp eval');

    // Remove the link while preserving text and sibling inline styles.
    canvas = await site.editor(page, id);
    paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
    await paragraph.locator('a', { hasText: 'API Guide' }).click();
    await expect(page.locator('.block-editor-link-control')).toBeVisible();
    await page.locator('.block-editor-link-control').getByRole('button', { name: 'Remove link' }).click();
    await saveEditor(page);

    await site.open(page, `read/${id}`);
    readP = page.locator('.wm-doc-body p').first();
    await expect(readP).toContainText('API Guide');
    await expect(readP.locator('a')).toHaveCount(0);
    await expect(readP.locator('strong')).toHaveText('Release');
    await expect(readP.locator('code')).toHaveText('wp eval');
});

test('#6 preserves distinct highlight background colors and text-color-only styling across editor, published page and workspace reader', async ({ page, site }) => {
    const sentence = 'Compare amber alert, ocean note, crimson ink, and Release Docs.';
    const id = await site.createPage('Inline Color Consistency', `<!-- wp:paragraph --><p>${sentence}</p><!-- /wp:paragraph -->`);

    const canvas = await site.editor(page, id);
    const paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
    const toolbar = page.locator('.block-editor-block-toolbar');

    const applyHighlightSwatch = async (phrase, tabName, swatchIndex) => {
        await selectTextIn(paragraph, phrase);
        await toolbar.getByRole('button', { name: 'More', exact: true }).click();
        await page
            .getByRole('menuitemcheckbox', { name: 'Highlight' })
            .or(page.getByRole('menuitem', { name: 'Highlight' }))
            .click();
        await page.getByRole('tab', { name: tabName }).click();
        await page.locator('.components-popover .components-circular-option-picker__option').nth(swatchIndex).click();
        await page.keyboard.press('Escape');
    };

    let readerPage;
    await test.step('Two distinct background highlights plus one text-color-only palette highlight.', async () => {
        await applyHighlightSwatch('amber alert', 'Background', 3);
        await applyHighlightSwatch('ocean note', 'Background', 5);
        await applyHighlightSwatch('crimson ink', 'Text', 3);

        // Adjacent link.
        await selectTextIn(paragraph, 'Release Docs');
        await toolbar.getByRole('button', { name: 'Link' }).click();
        const urlInput = page.locator('.block-editor-link-control input[type="text"], .block-editor-url-input input').first();
        await expect(urlInput).toBeVisible();
        await urlInput.fill('https://docs.example.com/release');
        await page.keyboard.press('Enter');

        const readMarkStyles = async (container) =>
            container.evaluate((el) => {
                const view = el.ownerDocument.defaultView;
                const pColor = view.getComputedStyle(el).color;
                const marks = Array.from(el.querySelectorAll('mark')).map((m) => {
                    const s = view.getComputedStyle(m);
                    return {
                        text: m.textContent,
                        backgroundColor: s.backgroundColor,
                        color: s.color,
                    };
                });
                const link = el.querySelector('a');
                return { pColor, marks, href: link ? link.getAttribute('href') : null };
            });

        const editorStyles = await readMarkStyles(paragraph);
        expect(editorStyles.marks).toHaveLength(3);
        expect(editorStyles.marks[0].text).toBe('amber alert');
        expect(editorStyles.marks[1].text).toBe('ocean note');
        expect(editorStyles.marks[2].text).toBe('crimson ink');
        expect(editorStyles.marks[0].backgroundColor).not.toBe('rgba(0, 0, 0, 0)');
        expect(editorStyles.marks[1].backgroundColor).not.toBe('rgba(0, 0, 0, 0)');
        expect(editorStyles.marks[0].backgroundColor).not.toBe(editorStyles.marks[1].backgroundColor);
        expect(editorStyles.marks[2].backgroundColor).toBe('rgba(0, 0, 0, 0)');
        expect(editorStyles.marks[2].color).not.toBe(editorStyles.pColor);
        expect(editorStyles.href).toBe('https://docs.example.com/release');

        await saveEditor(page);

        const assertColorsMatch = async (targetParagraph) => {
            await expect(targetParagraph).toHaveText(sentence);
            const actual = await readMarkStyles(targetParagraph);
            expect(actual.marks).toHaveLength(3);
            expect(actual.marks[0].backgroundColor).toBe(editorStyles.marks[0].backgroundColor);
            expect(actual.marks[1].backgroundColor).toBe(editorStyles.marks[1].backgroundColor);
            expect(actual.marks[0].backgroundColor).not.toBe(actual.marks[1].backgroundColor);
            expect(actual.marks[2].backgroundColor).toBe('rgba(0, 0, 0, 0)');
            expect(actual.marks[2].color).toBe(editorStyles.marks[2].color);
            expect(actual.href).toBe('https://docs.example.com/release');
        };

        // Signed-in workspace reader (admin).
        await site.open(page, `read/${id}`);
        await assertColorsMatch(page.locator('.wm-doc-body p').first());

        // Signed-in workspace reader (read-only subscriber).
        readerPage = await site.login('reader');
        await site.open(readerPage, `read/${id}`);
        await assertColorsMatch(readerPage.locator('.wm-doc-body p').first());

        // Logged-out published page.
        const visitor = await site.visitor();
        await visitor.goto('/?page_id=' + id);
        await assertColorsMatch(visitor.locator('p', { hasText: 'Compare amber alert' }).first());
    });
});

test('#6 workspace reader strips backslash and protocol-relative hrefs while preserving safe links (#550)', async ({ site }) => {
    const id = await site.createPage(
        'Payroll Links 550',
        '<!-- wp:paragraph --><p><a href="/\\evil.example/phish">Payroll</a> <a href="//evil.example/proto">Proto</a> <a href="/&#92;evil.example/entity">Entity</a> <a href="/docs/payroll">Safe Path</a> <a href="https://wordpress.org/documentation/">Safe Docs</a></p><!-- /wp:paragraph -->'
    );
    const privateId = await site.createPage(
        'Private Payroll 550',
        '<!-- wp:paragraph --><p><a href="/\\evil.example/secret">Private Link</a></p><!-- /wp:paragraph -->',
        { status: 'private' }
    );

    const readerPage = await site.login('reader');
    const evilRequests = [];
    readerPage.on('request', (req) => {
        if (req.url().includes('evil.example')) evilRequests.push(req.url());
    });

    await site.open(readerPage, `read/${id}`);
    const body = readerPage.locator('.wm-doc-body');
    await expect(body).toContainText('Payroll');
    await expect(body).toContainText('Proto');
    await expect(body).toContainText('Entity');

    // Unsafe hrefs are stripped server-side and client-side; clicking Payroll keeps the reader on the workspace origin.
    const startOrigin = new URL(readerPage.url()).origin;
    await expect(body.locator('a[href*="evil.example"]')).toHaveCount(0);
    await expect(body.locator('a', { hasText: 'Payroll' })).not.toHaveAttribute('href', /.+/);
    await expect(body.locator('a', { hasText: 'Proto' })).not.toHaveAttribute('href', /.+/);
    await expect(body.locator('a', { hasText: 'Entity' })).not.toHaveAttribute('href', /.+/);
    await body.locator('a', { hasText: 'Payroll' }).click();
    expect(new URL(readerPage.url()).origin).toBe(startOrigin);

    // Safe root-relative and explicit HTTPS links remain intact.
    await expect(body.locator('a', { hasText: 'Safe Path' })).toHaveAttribute('href', '/docs/payroll');
    await expect(body.locator('a', { hasText: 'Safe Docs' })).toHaveAttribute('href', 'https://wordpress.org/documentation/');

    // Client-side defense-in-depth: even if the API response ever carried raw backslash/protocol-relative markup,
    // sanitizeHtmlToFragment strips it in the browser without issuing remote requests.
    await readerPage.route(
        (url) => decodeURIComponent(url.toString()).includes(`/wp-mem/v1/document/${id}`),
        async (route) => {
            const response = await route.fetch();
            const json = await response.json();
            json.html = '<p><a href="/\\evil.example/client">ClientBypass</a> <a href="//evil.example/client2">ClientProto</a> <img src="/\\evil.example/client.png" srcset="/\\evil.example/client.png 1x" alt="ClientImg" /> <img src="trend.jpg" srcset="/img.jpg?resize=800,600 800w, trend.jpg 1x" alt="ResponsiveImg" /> <a href="/docs/ok">ClientSafe</a></p>';
            await route.fulfill({ response, json });
        },
        { times: 1 }
    );
    await readerPage.reload();
    await expect(body).toContainText('ClientBypass');
    await expect(body.locator('a[href*="evil.example"]')).toHaveCount(0);
    await expect(body.locator('img[src*="evil.example"]')).toHaveCount(0);
    await expect(body.locator('img[srcset*="evil.example"]')).toHaveCount(0);
    await expect(body.locator('img[alt="ResponsiveImg"]')).toHaveAttribute('srcset', '/img.jpg?resize=800,600 800w, trend.jpg 1x');
    await expect(body.locator('a', { hasText: 'ClientBypass' })).not.toHaveAttribute('href', /.+/);
    await expect(body.locator('a', { hasText: 'ClientSafe' })).toHaveAttribute('href', '/docs/ok');
    expect(evilRequests).toEqual([]);

    // Permission boundary: unauthorized reader still cannot fetch a private page via the workspace document endpoint.
    const deniedStatus = await readerPage.evaluate(async (pid) => {
        try {
            await wp.apiFetch({ path: `/wp-mem/v1/document/${pid}` });
            return 200;
        } catch (err) {
            return err?.data?.status ?? 0;
        }
    }, privateId);
    expect(deniedStatus).toBe(403);
});

// #7 – Insert blocks with a slash menu

test('#7 inserts a quote and a checklist from the keyboard slash menu and preserves earlier blocks', async ({ page, site }) => {
    const id = await site.createPage(
        'Slash Insert',
        '<!-- wp:heading --><h2 class="wp-block-heading">Project Plan</h2><!-- /wp:heading -->'
    );

    const canvas = await site.editor(page, id);
    const heading = canvas.locator('h2[data-type="core/heading"]', { hasText: 'Project Plan' });
    await heading.click();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');

    // Insert Quote via slash command.
    await page.keyboard.type('/quote');
    const quoteOption = page.getByRole('option', { name: /Quote/i }).first();
    await expect(quoteOption).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(canvas.locator('blockquote')).toBeVisible();
    await page.keyboard.type('Stay focused.');

    // Exit quote into a new empty paragraph and insert Checklist via slash command.
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await page.keyboard.type('/checklist');
    const checklistOption = page.getByRole('option', { name: /Checklist/i }).first();
    await expect(checklistOption).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(canvas.locator('.wp-mem-checklist')).toBeVisible();
    await canvas.locator('.wp-mem-checklist__text').first().click();
    await page.keyboard.type('Ship milestone');

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('h2')).toHaveText('Project Plan');
    await expect(body.locator('blockquote')).toContainText('Stay focused.');
    await expect(body.locator('.wp-mem-checklist__text')).toHaveText(['Ship milestone']);
});

test('#7 dismisses the slash menu with Escape and ignores mid-sentence slashes', async ({ page, site }) => {
    const id = await site.createPage(
        'Slash Cancel',
        '<!-- wp:heading --><h2 class="wp-block-heading">Project Plan</h2><!-- /wp:heading -->'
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
        await expect(body.locator('p')).toHaveText('Check /quote later');
    });
});

// #8 – Type Markdown to format a block

test('#8 transforms Markdown prefixes into heading, bullet list, numbered list and quote blocks', async ({ page, site }) => {
    const id = await site.createPage('Markdown Shortcuts', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->');

    const canvas = await site.editor(page, id);
    await focusEmptyParagraph(canvas);

    // Heading (## )
    await page.keyboard.type('## Agenda');
    await expect(canvas.locator('h2[data-type="core/heading"]')).toHaveText('Agenda');

    // Unordered list (- )
    await page.keyboard.press('Enter');
    await page.keyboard.type('- Budget');
    await expect(canvas.locator('ul[data-type="core/list"]')).toContainText('Budget');

    // Exit unordered list and start ordered list (1. )
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await page.keyboard.type('1. First step');
    await expect(canvas.locator('ol[data-type="core/list"]')).toContainText('First step');

    // Exit ordered list and start quote (> )
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await page.keyboard.type('> Ship small increments.');
    await expect(canvas.locator('blockquote[data-type="core/quote"]')).toContainText('Ship small increments.');

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('h2')).toHaveText('Agenda');
    await expect(body.locator('ul li')).toHaveText(['Budget']);
    await expect(body.locator('ol li')).toHaveText(['First step']);
    await expect(body.locator('blockquote')).toContainText('Ship small increments.');
});

test('#8 undoes a Markdown heading transform, restoring the typed prefix', async ({ page, site }) => {
    const id = await site.createPage('Markdown Undo', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->');

    const canvas = await site.editor(page, id);
    await focusEmptyParagraph(canvas);

    await page.keyboard.type('## ');
    await expect(canvas.locator('h2[data-type="core/heading"]')).toHaveCount(1);

    const undoButton = page.getByRole('button', { name: 'Undo', exact: true });
    await expect(undoButton).toHaveAttribute('aria-disabled', 'false');
    await undoButton.click();
    await expect(canvas.locator('h2[data-type="core/heading"]')).toHaveCount(0);
    await expect(canvas.locator('p[data-type="core/paragraph"]').first()).toContainText('##');
});

test('#8 leaves hash marks without a space as plain text', async ({ page, site }) => {
    const id = await site.createPage('Literal Markdown', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->');
    const canvas = await site.editor(page, id);
    await focusEmptyParagraph(canvas);
    await page.keyboard.type('##NoSpace');
    await expect(canvas.locator('h2[data-type="core/heading"]')).toHaveCount(0);
    await expect(canvas.locator('p[data-type="core/paragraph"]').last()).toHaveText('##NoSpace');

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('h2')).toHaveCount(0);
    await expect(body.locator('p').last()).toHaveText('##NoSpace');
});

test('#8 transforms task Markdown shortcuts with undo and matches task blocks inserted through abilities', async ({ page, site }) => {
    const id = await site.createPage('Checklist Shortcuts', '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->');
    const canvas = await site.editor(page, id);
    await focusEmptyParagraph(canvas);

    await test.step('Typing "[] " converts to a checklist, and Undo restores the literal prefix.', async () => {
        await page.keyboard.type('[] ');
        await expect(canvas.locator('.wp-mem-checklist')).toHaveCount(1);
        const undoButton = page.getByRole('button', { name: 'Undo', exact: true });
        await expect(undoButton).toHaveAttribute('aria-disabled', 'false');
        await undoButton.click();
        await expect(canvas.locator('.wp-mem-checklist')).toHaveCount(0);
        await expect(canvas.locator('p[data-type="core/paragraph"]').first()).toContainText('[]');

    });
    await test.step('Clear and test unchecked [] shortcut, checked [x] shortcut, inline literal, and no-space literal.', async () => {
        await canvas.locator('p[data-type="core/paragraph"]').first().click();
        await page.keyboard.press('ControlOrMeta+a');
        await page.keyboard.press('Backspace');
        await page.keyboard.type('[] Open task');
        await expect(canvas.locator('.wp-mem-checklist')).toHaveCount(1);
        await expect(canvas.locator('.wp-mem-checklist').first().locator('.wp-mem-checklist__text')).toHaveText(['Open task']);
        await expect(canvas.locator('.wp-mem-checklist').first().locator('input[type="checkbox"]')).not.toBeChecked();

        // Exit first checklist into a paragraph, then type [x] shortcut.
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await page.keyboard.type('[x] Done task');
        await expect(canvas.locator('.wp-mem-checklist')).toHaveCount(2);
        await expect(canvas.locator('.wp-mem-checklist').nth(1).locator('.wp-mem-checklist__text')).toHaveText(['Done task']);
        await expect(canvas.locator('.wp-mem-checklist').nth(1).locator('input[type="checkbox"]')).toBeChecked();

    });
    let body;
    let lists;
    await test.step('Exit second checklist and verify inline and no-space markers stay plain paragraphs.', async () => {
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await page.keyboard.type('Keep [] inline');
        await page.keyboard.press('Enter');
        await page.keyboard.type('[]NoSpace');

        await saveEditor(page);

        await site.open(page, `read/${id}`);
        body = page.locator('.wm-doc-body');
        lists = body.locator('[data-wp-mem-checklist="true"]');
        await expect(lists).toHaveCount(2);
        await expect(lists.nth(0).getByRole('checkbox', { name: 'Open task' })).not.toBeChecked();
        await expect(lists.nth(1).getByRole('checkbox', { name: 'Done task' })).toBeChecked();
        await expect(body.locator('p', { hasText: 'Keep [] inline' })).toBeVisible();
        await expect(body.locator('p', { hasText: '[]NoSpace' })).toBeVisible();

    });
    let abilityPageId;
    await test.step('Agent equivalent: insert-markdown-blocks maps - [ ] and - [x] to valid wp-mem/checklist blocks.', async () => {
        abilityPageId = await site.createPage('Markdown Ability Tasks');
        await site.post('/wp-abilities/v1/abilities/wp-mem/insert-markdown-blocks/run', {
            input: {
                pageId: abilityPageId,
                markdown: '- [ ] Review checklist\n- [x] Ship release\n\n\\[] Escaped line\n\n> Native quote',
            },
        });

        await site.editor(page, abilityPageId);
        const abilityBlocks = await page.evaluate(() =>
            wp.data.select('core/block-editor').getBlocks().map((b) => ({ name: b.name, valid: b.isValid }))
        );
        expect(abilityBlocks).toEqual([
            { name: 'wp-mem/checklist', valid: true },
            { name: 'core/paragraph', valid: true },
            { name: 'core/quote', valid: true },
        ]);

        await site.open(page, `read/${abilityPageId}`);
        const abilityBody = page.locator('.wm-doc-body');
        await expect(abilityBody.getByRole('checkbox', { name: 'Review checklist' })).not.toBeChecked();
        await expect(abilityBody.getByRole('checkbox', { name: 'Ship release' })).toBeChecked();
        await expect(abilityBody.locator('p', { hasText: '[] Escaped line' })).toBeVisible();
        await expect(abilityBody.locator('blockquote')).toContainText('Native quote');

    });
    await test.step('Subscriber without edit permission is denied insert-markdown-blocks.', async () => {
        const readerPage = await site.login('reader');
        const readerNonce = await (await readerPage.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const denied = await readerPage.request.post('/', {
            params: { rest_route: '/wp-abilities/v1/abilities/wp-mem/insert-markdown-blocks/run' },
            headers: { 'X-WP-Nonce': readerNonce },
            data: { input: { pageId: abilityPageId, markdown: '- [ ] Blocked' } },
        });
        expect(denied.status()).toBe(403);
    });
});

// #9 – Actions on individual blocks

test('#9 duplicates, moves and deletes individual blocks from the block toolbar', async ({ page, site }) => {
    const content = [
        '<!-- wp:paragraph --><p><strong>Launch</strong> day plan.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>QA signoff</li><!-- /wp:list-item --><!-- wp:list-item --><li>Publish</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:paragraph --><p>Temporary scratch note.</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Block Actions', content);

    const canvas = await site.editor(page, id);

    // Duplicate the formatted paragraph.
    await canvas.locator('p[data-type="core/paragraph"]', { hasText: 'Launch day plan.' }).click();
    let menu = await openBlockOptions(page);
    await menu.getByRole('menuitem', { name: /Duplicate/ }).click();
    await expect(canvas.locator('p[data-type="core/paragraph"]', { hasText: 'Launch day plan.' })).toHaveCount(2);

    // Move the parent list block up above the duplicated paragraph.
    await canvas.locator('li', { hasText: 'QA signoff' }).click();
    await page.getByRole('button', { name: 'Select parent block: List' }).click();
    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Move up' }).click();

    // Delete the temporary scratch paragraph.
    await canvas.locator('p[data-type="core/paragraph"]', { hasText: 'Temporary scratch note.' }).click();
    menu = await openBlockOptions(page);
    await menu.getByRole('menuitem', { name: /Delete/ }).click();
    await expect(canvas.locator('p[data-type="core/paragraph"]', { hasText: 'Temporary scratch note.' })).toHaveCount(0);

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('> *').first()).toBeVisible();
    const topLevelTags = await body.locator('> *').evaluateAll((els) => els.map((el) => el.tagName.toLowerCase()));
    expect(topLevelTags).toEqual(['p', 'ul', 'p']);
    await expect(body.locator('p').nth(0).locator('strong')).toHaveText('Launch');
    await expect(body.locator('ul li')).toHaveText(['QA signoff', 'Publish']);
    await expect(body.locator('p').nth(1).locator('strong')).toHaveText('Launch');
    await expect(body).not.toContainText('Temporary scratch note.');
});

test('#9 copies a block from the block options menu and pastes it elsewhere in the page', async ({ page, context, site }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    const content = [
        '<!-- wp:paragraph --><p>Release notes.</p><!-- /wp:paragraph -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>QA signoff</li><!-- /wp:list-item --><!-- wp:list-item --><li>Publish</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Copy Paste Block', content);

    const canvas = await site.editor(page, id);

    // Select the parent List block and choose Copy from its Options menu.
    await canvas.locator('li', { hasText: 'QA signoff' }).click();
    await page.getByRole('button', { name: 'Select parent block: List' }).click();
    const menu = await openBlockOptions(page);
    await menu.getByRole('menuitem', { name: /^Copy(?!\s+(styles|link))\b/i }).click();
    await expect(page.locator('.components-snackbar')).toContainText(/Copied/i);
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();

    // Paste into the trailing empty paragraph.
    await canvas.locator('p[data-type="core/paragraph"]').last().click();
    await page.keyboard.press('ControlOrMeta+v');
    await expect(canvas.locator('ul[data-type="core/list"]')).toHaveCount(2);

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('p').first()).toHaveText('Release notes.');
    await expect(body.locator('ul')).toHaveCount(2);
    await expect(body.locator('ul').nth(0).locator('li')).toHaveText(['QA signoff', 'Publish']);
    await expect(body.locator('ul').nth(1).locator('li')).toHaveText(['QA signoff', 'Publish']);
});

// #10 – Convert one block type to another

test('#10 converts a paragraph to a heading and back while preserving text and inline links', async ({ page, site }) => {
    const content =
        '<!-- wp:paragraph --><p>See <a href="https://docs.example.com/api">API Guide</a> for token setup.</p><!-- /wp:paragraph -->';
    const id = await site.createPage('Transform Heading', content);

    // Paragraph -> Heading
    let canvas = await site.editor(page, id);
    await canvas.locator('p[data-type="core/paragraph"]', { hasText: 'API Guide' }).click();
    await transformBlockTo(page, 'Paragraph', 'Heading');

    const heading = canvas.locator('h2[data-type="core/heading"]');
    await expect(heading).toHaveText('See API Guide for token setup.');
    await expect(heading.locator('a')).toHaveAttribute('href', 'https://docs.example.com/api');
    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const readHeading = page.locator('.wm-doc-body h2');
    await expect(readHeading).toHaveText('See API Guide for token setup.');
    await expect(readHeading.locator('a')).toHaveAttribute('href', 'https://docs.example.com/api');

    // Heading -> Paragraph
    canvas = await site.editor(page, id);
    await canvas.locator('h2[data-type="core/heading"]', { hasText: 'API Guide' }).click();
    await transformBlockTo(page, 'Heading 2', 'Paragraph');

    const restoredParagraph = canvas.locator('p[data-type="core/paragraph"]');
    await expect(restoredParagraph).toHaveText('See API Guide for token setup.');
    await expect(restoredParagraph.locator('a')).toHaveAttribute('href', 'https://docs.example.com/api');
    await saveEditor(page);

    await site.open(page, `read/${id}`);
    await expect(page.locator('.wm-doc-body h2')).toHaveCount(0);
    const readP = page.locator('.wm-doc-body p');
    await expect(readP).toHaveText('See API Guide for token setup.');
    await expect(readP.locator('a')).toHaveAttribute('href', 'https://docs.example.com/api');
});

test('#10 converts a list to an interactive checklist while preserving text and links', async ({ page, site }) => {
    const id = await site.createPage(
        'Checklist conversion',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Draft agenda</li><!-- /wp:list-item --><!-- wp:list-item --><li>Share <a href="https://docs.example.com/releases">Release Notes</a> with QA</li><!-- /wp:list-item --><!-- wp:list-item --><li>Publish recap</li><!-- /wp:list-item --></ul><!-- /wp:list -->'
    );

    const canvas = await site.editor(page, id);

    // List -> Checklist
    await canvas.locator('li', { hasText: 'Draft agenda' }).click();
    await page.getByRole('button', { name: 'Select parent block: List' }).click();
    await transformBlockTo(page, 'List', 'Checklist');

    const checklist = canvas.locator('.wp-mem-checklist');
    await expect(checklist.locator('.wp-mem-checklist__item')).toHaveCount(3);
    await expect(checklist.locator('a', { hasText: 'Release Notes' })).toHaveAttribute(
        'href',
        'https://docs.example.com/releases'
    );

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    const readChecklist = body.locator('[data-wp-mem-checklist="true"]');
    await expect(readChecklist.locator('.wp-mem-checklist__text')).toHaveText([
        'Draft agenda',
        'Share Release Notes with QA',
        'Publish recap',
    ]);
    await expect(readChecklist.locator('a', { hasText: 'Release Notes' })).toHaveAttribute(
        'href',
        'https://docs.example.com/releases'
    );
    for (const checkbox of await readChecklist.locator('input[type="checkbox"]').all()) {
        await expect(checkbox).not.toBeChecked();
    }
});

test('#10 converts a quote to a callout without dropping the paragraph', async ({ page, site }) => {
    const id = await site.createPage(
        'Callout conversion',
        '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Keep customer feedback visible.</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->'
    );
    const canvas = await site.editor(page, id);
    await canvas.locator('blockquote p', { hasText: 'Keep customer feedback visible.' }).click();
    await page.getByRole('button', { name: 'Select parent block: Quote' }).click();
    await transformBlockTo(page, 'Quote', 'Callout');
    await expect(canvas.locator('.wp-mem-callout')).toContainText('Keep customer feedback visible.');

    await saveEditor(page);
    await site.open(page, `read/${id}`);
    await expect(page.locator('.wm-doc-body aside.wp-mem-callout')).toContainText('Keep customer feedback visible.');
});

test('#10 offers only compatible conversions for a separator', async ({ page, site }) => {
    const id = await site.createPage(
        'Separator conversion',
        '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->'
    );
    const canvas = await site.editor(page, id);
    await canvas.locator('hr[data-type="core/separator"]').click();
    await page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Separator', exact: true }).click();
    const menu = page.getByRole('menu', { name: 'Separator' });
    await expect(menu).toBeVisible();
    await expect(menu.getByRole('menuitem', { name: 'Heading', exact: true })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(canvas.locator('hr[data-type="core/separator"]')).toBeVisible();
});

test('#10 preserves quote citations, nested lists and ordered lists across block transforms and undo', async ({ page, site }) => {
    const content = [
        '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Read <strong>core</strong> <a href="https://docs.example.com/guide">Guide</a>.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second point.</p><!-- /wp:paragraph --><cite>Team Handbook</cite></blockquote><!-- /wp:quote -->',
        '<!-- wp:list {"ordered":true} --><ol class="wp-block-list"><!-- wp:list-item --><li>Step one<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Subtask with <a href="https://docs.example.com/sub">Spec</a></li><!-- /wp:list-item --></ul><!-- /wp:list --></li><!-- /wp:list-item --><!-- wp:list-item --><li>Step two</li><!-- /wp:list-item --></ol><!-- /wp:list -->',
    ].join('\n\n');
    const id = await site.createPage('Lossless Block Transforms', content);

    let canvas = await site.editor(page, id);

    let body;
    await test.step('Quote -> Callout preserves both paragraphs, emphasis, link, and citation; Undo restores Quote.', async () => {
        await canvas.locator('blockquote p', { hasText: 'Second point.' }).click();
        await page.getByRole('button', { name: 'Select parent block: Quote' }).click();
        await transformBlockTo(page, 'Quote', 'Callout');

        let callout = canvas.locator('.wp-mem-callout');
        await expect(callout).toContainText('Read core Guide.');
        await expect(callout).toContainText('Second point.');
        await expect(callout.locator('strong')).toHaveText('core');
        await expect(callout.locator('a', { hasText: 'Guide' })).toHaveAttribute('href', 'https://docs.example.com/guide');
        await expect(callout.locator('cite')).toHaveText('Team Handbook');

        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await expect(canvas.locator('blockquote[data-type="core/quote"] cite')).toHaveText('Team Handbook');

        // Transform Quote -> Callout again, and Ordered Nested List -> Checklist.
        await canvas.locator('blockquote p', { hasText: 'Second point.' }).click();
        await page.getByRole('button', { name: 'Select parent block: Quote' }).click();
        await transformBlockTo(page, 'Quote', 'Callout');
        await expect(canvas.locator('.wp-mem-callout cite')).toHaveText('Team Handbook');

        await canvas.locator('ol > li', { hasText: 'Step one' }).first().click();
        await page.getByRole('button', { name: 'Select parent block: List' }).click();
        await transformBlockTo(page, 'List', 'Checklist');

        const checklist = canvas.locator('.wp-mem-checklist');
        await expect(checklist.locator('.wp-mem-checklist__sublist')).toBeVisible();
        await expect(checklist.locator('.wp-mem-checklist__sublist a', { hasText: 'Spec' })).toHaveAttribute(
            'href',
            'https://docs.example.com/sub'
        );

        await saveEditor(page);

        // Verify Callout (citation + nested paragraphs) and nested Checklist in workspace reader.
        await site.open(page, `read/${id}`);
        body = page.locator('.wm-doc-body');
        await expect(body.locator('aside.wp-mem-callout cite')).toHaveText('Team Handbook');
        await expect(body.locator('aside.wp-mem-callout')).toContainText('Second point.');
        await expect(body.locator('aside.wp-mem-callout a', { hasText: 'Guide' })).toHaveAttribute('href', 'https://docs.example.com/guide');
        await expect(body.locator('.wp-mem-checklist__sublist a', { hasText: 'Spec' })).toHaveAttribute('href', 'https://docs.example.com/sub');

        // Reopen in editor and round-trip Callout -> Quote and Checklist -> List.
        canvas = await site.editor(page, id);
        await canvas.locator('.wp-mem-callout p', { hasText: 'Second point.' }).click();
        await page.getByRole('button', { name: 'Select parent block: Callout' }).click();
        await transformBlockTo(page, 'Callout', 'Quote');

        const restoredQuote = canvas.locator('blockquote[data-type="core/quote"]');
        await expect(restoredQuote).toContainText('Read core Guide.');
        await expect(restoredQuote).toContainText('Second point.');
        await expect(restoredQuote.locator('strong')).toHaveText('core');
        await expect(restoredQuote.locator('a', { hasText: 'Guide' })).toHaveAttribute('href', 'https://docs.example.com/guide');
        await expect(restoredQuote.locator('cite')).toHaveText('Team Handbook');

        await canvas.locator('.wp-mem-checklist__text', { hasText: 'Step one' }).click();
        await transformBlockTo(page, 'Checklist', 'List');

        const restoredList = canvas.locator('ol[data-type="core/list"]');
        await expect(restoredList).toBeVisible();
        await expect(restoredList.locator('ul a', { hasText: 'Spec' })).toHaveAttribute('href', 'https://docs.example.com/sub');
        await expect(restoredList).toContainText('Step two');

        await saveEditor(page);

        // Verify round-tripped Quote and Ordered Nested List in workspace reader.
        await site.open(page, `read/${id}`);
        body = page.locator('.wm-doc-body');
        await expect(body.locator('blockquote cite')).toHaveText('Team Handbook');
        await expect(body.locator('blockquote a', { hasText: 'Guide' })).toHaveAttribute('href', 'https://docs.example.com/guide');
        await expect(body.locator('ol > li > ul > li a', { hasText: 'Spec' })).toHaveAttribute('href', 'https://docs.example.com/sub');
    });
});

// #11 – Drag blocks into a new order

test('#11 drags a block to a new position on the editor canvas and persists the order', async ({ page, site }) => {
    const content = [
        '<!-- wp:heading --><h2 class="wp-block-heading">Annual Report</h2><!-- /wp:heading -->',
        '<!-- wp:paragraph --><p>Executive summary.</p><!-- /wp:paragraph -->',
        '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Closing remarks.</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->',
    ].join('\n');
    const id = await site.createPage('Drag Canvas', content);

    const canvas = await site.editor(page, id);
    const heading = canvas.locator('h2[data-type="core/heading"]');
    const summary = canvas.locator('p[data-type="core/paragraph"]', { hasText: 'Executive summary.' });
    await summary.click();

    const dragHandle = page.locator('.block-editor-block-toolbar').getByRole('button', { name: 'Drag' });
    await expect(dragHandle).toBeVisible();

    const handleBox = await dragHandle.boundingBox();
    const headingBox = await heading.boundingBox();
    expect(handleBox).not.toBeNull();
    expect(headingBox).not.toBeNull();

    // Drag the paragraph handle to the top edge of the heading on the canvas.
    await page.mouse.move(handleBox.x + handleBox.width / 2, handleBox.y + handleBox.height / 2);
    await page.mouse.down();
    const targetX = headingBox.x + headingBox.width / 2;
    // The first move into the canvas iframe can fire only dragenter. Move
    // again inside the heading so Gutenberg receives dragover before release.
    await page.mouse.move(targetX, headingBox.y + 4, { steps: 15 });
    await page.mouse.move(targetX, headingBox.y + 2);

    // Gutenberg throttles dragover, so the drop marker can still be below the
    // heading when the pointer reaches the top. Wait for the intended gap.
    const marker = page.getByTestId('block-list-insertion-point-indicator');
    await expect.poll(async () => (await marker.boundingBox())?.y).toBeLessThanOrEqual(headingBox.y);
    await page.mouse.up();

    await expect
        .poll(async () =>
            canvas
                .locator('.is-root-container > [data-block]')
                .evaluateAll((els) => els.map((el) => el.getAttribute('data-type')))
        )
        .toEqual(['core/paragraph', 'core/heading', 'core/quote']);

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('> *').first()).toBeVisible();
    const order = await body.locator('> *').evaluateAll((els) => els.map((el) => el.tagName.toLowerCase()));
    expect(order).toEqual(['p', 'h2', 'blockquote']);
    await expect(body.locator('p').first()).toHaveText('Executive summary.');
    await expect(body.locator('h2')).toHaveText('Annual Report');
    await expect(body.locator('blockquote')).toContainText('Closing remarks.');
});

test('#11 reorders blocks by dragging in List View and preserves nested toggle content', async ({ page, site }) => {
    const content = [
        '<!-- wp:heading --><h2 class="wp-block-heading">Annual Report</h2><!-- /wp:heading -->',
        '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Q1 target</li><!-- /wp:list-item --><!-- wp:list-item --><li>Q2 target</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
        '<!-- wp:details --><details class="wp-block-details"><summary>Notes</summary><!-- wp:paragraph --><p>Nested detail.</p><!-- /wp:paragraph --></details><!-- /wp:details -->',
        '<!-- wp:paragraph --><p>Closing note.</p><!-- /wp:paragraph -->',
    ].join('\n');
    const id = await site.createPage('Drag List View', content);

    const canvas = await site.editor(page, id);
    await page.getByRole('button', { name: 'Document Overview' }).click();

    const listView = page.getByRole('treegrid', { name: 'Block navigation structure' });
    await expect(listView).toBeVisible();

    const listRow = listView.getByRole('link', { name: /^List$/ }).first();
    const closingRow = listView.getByRole('link', { name: /^Paragraph$/ }).first();
    await expect(listRow).toBeVisible();
    await expect(closingRow).toBeVisible();

    const closingBox = await closingRow.boundingBox();
    expect(closingBox).not.toBeNull();

    // Drag the List block below the Closing note paragraph in List View.
    await listRow.dragTo(closingRow, {
        targetPosition: { x: Math.round(closingBox.width / 2), y: Math.max(1, Math.round(closingBox.height - 2)) },
    });

    await expect
        .poll(async () =>
            canvas
                .locator('.is-root-container > [data-block]')
                .evaluateAll((els) => els.map((el) => el.getAttribute('data-type')))
        )
        .toEqual(['core/heading', 'core/details', 'core/paragraph', 'core/list']);

    await saveEditor(page);

    await site.open(page, `read/${id}`);
    const body = page.locator('.wm-doc-body');
    await expect(body.locator('> *').first()).toBeVisible();
    const order = await body.locator('> *').evaluateAll((els) => els.map((el) => el.tagName.toLowerCase()));
    expect(order).toEqual(['h2', 'details', 'p', 'ul']);
    await expect(body.locator('details summary')).toHaveText('Notes');
    await body.locator('details summary').click();
    await expect(body.locator('details')).toContainText('Nested detail.');
    await expect(body.locator('ul li')).toHaveText(['Q1 target', 'Q2 target']);
});
