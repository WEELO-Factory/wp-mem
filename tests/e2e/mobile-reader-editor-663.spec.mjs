import { test, expect } from './fixtures.mjs';

const READER_VIEWPORTS = [
    { name: '402x874', width: 402, height: 874 },
    { name: '466x678', width: 466, height: 678 },
    { name: '626x890', width: 626, height: 890 },
    { name: '874x402', width: 874, height: 402 },
];

const EDITOR_VIEWPORTS = [
    { name: '402x874', width: 402, height: 874 },
    { name: '626x890', width: 626, height: 890 },
    { name: '874x402', width: 874, height: 402 },
];

async function openMobileRoute(page, route, waitSelector) {
    await page.goto('/wp-admin/admin.php?page=wp-mem#/' + route);
    await expect(page.locator('#wm-content')).toBeVisible();
    if (waitSelector) {
        await expect(page.locator(waitSelector)).toBeVisible({ timeout: 20_000 });
    }
}

async function expectNoContentHorizontalOverflow(page, label) {
    const metrics = await page.locator('#wm-content').evaluate((el) => ({
        scrollWidth: el.scrollWidth,
        clientWidth: el.clientWidth,
    }));
    expect(
        metrics.scrollWidth,
        `${label}: #wm-content scrollWidth (${metrics.scrollWidth}) must not exceed clientWidth (${metrics.clientWidth})`,
    ).toBeLessThanOrEqual(metrics.clientWidth + 1);
}

test('#663 document reader scrolls 6-column tables horizontally without breaking header words or overflowing #wm-content', async ({ page, site }) => {
    const longUrl = 'https://example.test/docs/mobile-reader/' + 'segment_alpha_beta_gamma_'.repeat(5) + 'end';
    const content = [
        '<!-- wp:paragraph --><p>Reference URL: <a href="' + longUrl + '">' + longUrl + '</a></p><!-- /wp:paragraph -->',
        '<!-- wp:table --><figure class="wp-block-table"><table class="has-fixed-layout">' +
            '<thead><tr>' +
            '<th>Feature</th>' +
            '<th>Desktop</th>' +
            '<th>iPhone 18 Pro</th>' +
            '<th>iPhone Duo Folded</th>' +
            '<th>iPhone Duo Unfolded</th>' +
            '<th>Landscape Verification Matrix</th>' +
            '</tr></thead>' +
            '<tbody><tr>' +
            '<td>Document reader table layout</td>' +
            '<td>Full workspace width with sidebar</td>' +
            '<td>Horizontal scroll inside figure</td>' +
            '<td>Compact cover display scrolling</td>' +
            '<td>Expanded foldable inner viewport</td>' +
            '<td>Short viewport readable columns</td>' +
            '</tr></tbody>' +
            '</table></figure><!-- /wp:table -->',
        '<table><thead><tr>' +
            '<th>Metric</th><th>Desktop</th><th>Phone</th><th>Folded</th><th>Unfolded</th><th>Landscape Notes</th>' +
            '</tr></thead><tbody><tr>' +
            '<td>Bare table</td><td>Standard</td><td>Scrollable</td><td>Scrollable</td><td>Scrollable</td><td>Zero outer overflow</td>' +
            '</tr></tbody></table>',
    ].join('\n');

    const id = await site.createPage('Mobile Reader Table Matrix', content);

    for (const vp of READER_VIEWPORTS) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await openMobileRoute(page, `read/${id}`, '.wm-doc-body figure.wp-block-table table');

        await expectNoContentHorizontalOverflow(page, vp.name);

        const tableMetrics = await page.locator('.wm-doc-body figure.wp-block-table').first().evaluate((fig) => {
            const overflowX = getComputedStyle(fig).overflowX;
            const scrollWidth = fig.scrollWidth;
            const clientWidth = fig.clientWidth;
            fig.scrollLeft = 60;
            const scrolledLeft = fig.scrollLeft;
            fig.scrollLeft = 0;

            const singleWordRects = (word) => {
                const th = Array.from(fig.querySelectorAll('thead th')).find((cell) => cell.textContent?.trim() === word);
                if (!th || !th.firstChild) return 0;
                const range = document.createRange();
                range.selectNodeContents(th.firstChild);
                return range.getClientRects().length;
            };

            return {
                overflowX,
                scrollWidth,
                clientWidth,
                scrolledLeft,
                featureLines: singleWordRects('Feature'),
                desktopLines: singleWordRects('Desktop'),
            };
        });

        expect(tableMetrics.overflowX, `${vp.name}: figure.wp-block-table overflow-x must be auto`).toBe('auto');
        if (vp.width <= 626) {
            expect(
                tableMetrics.scrollWidth,
                `${vp.name}: figure.wp-block-table must scroll horizontally (${tableMetrics.scrollWidth} > ${tableMetrics.clientWidth})`,
            ).toBeGreaterThan(tableMetrics.clientWidth);
            expect(tableMetrics.scrolledLeft, `${vp.name}: figure.wp-block-table scrollLeft should advance`).toBeGreaterThan(0);
        }
        expect(tableMetrics.featureLines, `${vp.name}: "Feature" header must stay on one line`).toBe(1);
        expect(tableMetrics.desktopLines, `${vp.name}: "Desktop" header must stay on one line`).toBe(1);

        const bareMetrics = await page.locator('.wm-doc-body > table').first().evaluate((tbl) => ({
            display: getComputedStyle(tbl).display,
            overflowX: getComputedStyle(tbl).overflowX,
            scrollWidth: tbl.scrollWidth,
            clientWidth: tbl.clientWidth,
        }));
        expect(bareMetrics.display).toBe('block');
        expect(bareMetrics.overflowX).toBe('auto');
        if (vp.width <= 626) {
            expect(bareMetrics.scrollWidth).toBeGreaterThan(bareMetrics.clientWidth);
        }
    }

    await site.post('/wp-mem/v1/account', { appearance: 'dark' });
    await page.setViewportSize({ width: 402, height: 874 });
    await openMobileRoute(page, `read/${id}`, '.wm-doc-body figure.wp-block-table table');
    await expectNoContentHorizontalOverflow(page, 'dark-402x874');
    const darkBorder = await page
        .locator('.wm-doc-body figure.wp-block-table td')
        .first()
        .evaluate((cell) => getComputedStyle(cell).borderTopColor);
    expect(darkBorder).toBe('rgb(70, 75, 89)');
});

test('#663 embedded block editor hides WP 7.2 back button, keeps canvas editable, and avoids horizontal overflow across mobile viewports', async ({ page, site }) => {
    const id = await site.createPage('Mobile Embedded Editor Page', '<!-- wp:paragraph --><p>Initial mobile copy.</p><!-- /wp:paragraph -->');

    for (const vp of EDITOR_VIEWPORTS) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await openMobileRoute(page, `edit/${id}`, 'iframe.wm-editor');

        const embedFrame = page.frameLocator('iframe.wm-editor');
        const editorCanvas = embedFrame.frameLocator('iframe[name="editor-canvas"]');
        const canvasRoot = editorCanvas.locator('.is-root-container');
        await expect(canvasRoot, `${vp.name}: embedded editor canvas should be visible`).toBeVisible({ timeout: 20_000 });

        await expect(
            embedFrame.locator('.editor-header__back-button'),
            `${vp.name}: WordPress 7.2 back button must be hidden in embedded editor`,
        ).toBeHidden();

        await expectNoContentHorizontalOverflow(page, `editor-${vp.name}`);

        const inputFontSize = await embedFrame.locator('body.wp-mem-embed').evaluate((body) => {
            const probe = body.ownerDocument.createElement('input');
            probe.type = 'text';
            body.appendChild(probe);
            const size = parseFloat(body.ownerDocument.defaultView.getComputedStyle(probe).fontSize);
            probe.remove();
            return size;
        });
        expect(inputFontSize, `${vp.name}: embedded editor inputs must be >= 16px to prevent iOS zoom`).toBeGreaterThanOrEqual(16);

        if (vp.name === '874x402') {
            const headerHeight = await embedFrame.locator('.editor-header').evaluate((el) => el.getBoundingClientRect().height);
            expect(headerHeight, '874x402: compact landscape editor header height').toBeLessThanOrEqual(52);
        }

        if (vp.name === '402x874') {
            const paragraph = editorCanvas.getByText('Initial mobile copy.');
            await paragraph.click();
            await page.keyboard.type(' Edited on mobile.');
            await expect(canvasRoot).toContainText('Edited on mobile.');
        }
    }
});

test('#663 reader code block actions have comfortable mobile tap height and wiki status bar avoids overflow across mobile viewports', async ({ page, site }) => {
    const handbookId = await site.createPage('Mobile Handbook Root');
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: handbookId });
    const codeBlock =
        '<!-- wp:code --><pre class="wp-block-code"><code>const status = "ready_for_mobile_touch_targets_and_horizontal_scroll";</code></pre><!-- /wp:code -->';
    const id = await site.createPage('Mobile Code Block Page', codeBlock, {
        parent: handbookId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    await site.post(`/wp-mem/v1/wiki/pages/${id}/review`, {
        status: 'needs_review',
        note: 'Verify mobile review bar controls',
        root_page_id: handbookId,
    });

    for (const vp of READER_VIEWPORTS) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await openMobileRoute(page, `read/${id}`, '.wm-doc-body .wm-code-block');

        await expectNoContentHorizontalOverflow(page, `code-wiki-${vp.name}`);

        const wikiBar = page.locator('.wm-wiki-bar');
        await expect(wikiBar).toBeVisible();
        await expect(wikiBar.locator('[data-wp-mem-wiki-action="verified"]')).toBeVisible();
        await expect(wikiBar.locator('[data-wp-mem-wiki-action="needs_review"]')).toBeVisible();
        await expect(wikiBar.locator('[data-wp-mem-wiki-expiry-input]')).toBeVisible();

        const wrapBtn = page.locator('.wm-code-block__bar').getByRole('button', { name: 'Wrap lines', exact: true });
        const copyBtn = page.locator('.wm-code-block__bar').getByRole('button', { name: 'Copy', exact: true });
        await expect(wrapBtn).toBeVisible();
        await expect(copyBtn).toBeVisible();

        const wrapBox = await wrapBtn.boundingBox();
        const copyBox = await copyBtn.boundingBox();
        expect(wrapBox?.height ?? 0, `${vp.name}: Wrap lines tap height`).toBeGreaterThanOrEqual(36);
        expect(copyBox?.height ?? 0, `${vp.name}: Copy tap height`).toBeGreaterThanOrEqual(36);
    }

    const wrapBtn = page.locator('.wm-code-block__bar').getByRole('button', { name: 'Wrap lines', exact: true });
    await expect(wrapBtn).toHaveAttribute('aria-pressed', 'true');
    await wrapBtn.click();
    await expect(wrapBtn).toHaveAttribute('aria-pressed', 'false');
});
