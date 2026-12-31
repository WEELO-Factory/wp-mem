import { test, expect, openAccountMenu } from './fixtures.mjs';

const BLOCK = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;

const MOBILE_VIEWPORTS = [
    { name: '402x874', width: 402, height: 874 },
    { name: '466x678', width: 466, height: 678 },
    { name: '626x890', width: 626, height: 890 },
    { name: '874x402', width: 874, height: 402 },
];

const MODAL_VIEWPORTS = [
    { name: '375x667', width: 375, height: 667 },
    { name: '402x874', width: 402, height: 874 },
    { name: '874x402', width: 874, height: 402 },
];

async function setCompactViewport(page, vp) {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const isDrawerViewport = vp.width <= 600 || (vp.width <= 900 && vp.height <= 500);
    if (isDrawerViewport) {
        await expect(page.locator('#wm-sidebar')).toBeHidden();
    } else {
        await expect(page.locator('#wp-mem-root > #wm-sidebar')).toBeVisible();
    }
}

async function openDrawerIfCompact(page) {
    const toggle = page.locator('#wm-toggle');
    const sidebar = page.locator('#wm-sidebar');
    if (!(await sidebar.isVisible())) {
        await toggle.click();
        await expect(sidebar).toBeVisible();
    }
}

async function openCompactAccountMenu(page) {
    await openDrawerIfCompact(page);
    return openAccountMenu(page);
}

async function openPageAction(page, name) {
    const optionsBtn = page.locator('#wm-page-options');
    await expect(optionsBtn).toBeVisible();
    await optionsBtn.click();
    const actionBtn = page.locator('#wm-page-actions').getByRole('button', { name, exact: typeof name === 'string' });
    await expect(actionBtn).toBeVisible();
    await actionBtn.click();
}

async function assertNoHorizontalOverflow(page, label, scopeSelector = '#wm-content') {
    const metrics = await page.evaluate((selector) => {
        const doc = document.documentElement;
        const container = document.querySelector(selector);
        const containerRect = container ? container.getBoundingClientRect() : null;
        const offenders = container
            ? Array.from(container.querySelectorAll('*'))
                  .map((el) => {
                      const r = el.getBoundingClientRect();
                      return {
                          tag: el.tagName.toLowerCase(),
                          cls: typeof el.className === 'string' ? el.className : '',
                          text: (el.textContent || '').trim().slice(0, 40),
                          right: Math.round(r.right),
                          containerRight: Math.round(containerRect.right),
                          scrollOverflow: Math.round(el.scrollWidth - el.clientWidth),
                      };
                  })
                  .filter((item) => item.right > item.containerRight + 1 || item.scrollOverflow > 1)
                  .slice(0, 8)
            : [];
        return {
            docOverflow: doc.scrollWidth - doc.clientWidth,
            containerOverflow: container ? container.scrollWidth - container.clientWidth : 0,
            offenders,
        };
    }, scopeSelector);
    expect(metrics.docOverflow, `${label}: document overflow`).toBeLessThanOrEqual(1);
    expect(
        metrics.containerOverflow,
        `${label}: ${scopeSelector} overflow (${JSON.stringify(metrics.offenders)})`
    ).toBeLessThanOrEqual(1);
}

async function assertDialogFits(dialog, label) {
    const metrics = await dialog.evaluate((el) => {
        const frame = el.closest('.components-modal__frame') || el;
        const content = frame.querySelector('.components-modal__content') || el;
        const frameRect = frame.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const buttons = Array.from(content.querySelectorAll('button')).filter(
            (btn) => btn.offsetParent !== null && btn.getBoundingClientRect().width > 0
        );
        const overflowingButtons = buttons
            .map((btn) => {
                const r = btn.getBoundingClientRect();
                return {
                    text: (btn.innerText || btn.getAttribute('aria-label') || '').trim(),
                    left: Math.round(r.left),
                    right: Math.round(r.right),
                    frameLeft: Math.round(frameRect.left),
                    frameRight: Math.round(frameRect.right),
                };
            })
            .filter((b) => b.right > b.frameRight + 1 || b.left < b.frameLeft - 1);
        return {
            docOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
            frameOverflow: frame.scrollWidth - frame.clientWidth,
            contentOverflow: content.scrollWidth - content.clientWidth,
            frameExceedsViewport: frameRect.right - viewportWidth,
            overflowingButtons,
        };
    });
    expect(metrics.docOverflow, `${label}: document overflow`).toBeLessThanOrEqual(1);
    expect(metrics.frameOverflow, `${label}: modal frame overflow`).toBeLessThanOrEqual(1);
    expect(metrics.contentOverflow, `${label}: modal content overflow`).toBeLessThanOrEqual(1);
    expect(metrics.frameExceedsViewport, `${label}: modal exceeds viewport`).toBeLessThanOrEqual(1);
    expect(metrics.overflowingButtons, `${label}: overflowing buttons`).toEqual([]);
}

test('#665 Workspace Administration wraps headers, links, and member rows without horizontal overflow', async ({
    page,
    site,
}) => {
    await site.post('/wp-mem/v1/admin/members', {
        login: 'longmember665',
        email: 'very-long-workspace-member-address-665@sub.enterprise-domain.example.test',
        displayName: 'Long Address Member 665',
        sendNotification: false,
    });

    await site.open(page, 'admin');
    await expect(page.locator('#wm-content h1')).toHaveText('Workspace administration');
    await expect(page.locator('[data-member-login="longmember665"]')).toBeVisible();

    for (const vp of MOBILE_VIEWPORTS) {
        await setCompactViewport(page, vp);
        await assertNoHorizontalOverflow(page, `Admin ${vp.name}`);

        const headerMetrics = await page.evaluate(() => {
            const headers = Array.from(document.querySelectorAll('.components-card__header'));
            return headers.map((header) => {
                const headerRect = header.getBoundingClientRect();
                const heading = header.querySelector('strong');
                const headingRect = heading ? heading.getBoundingClientRect() : null;
                const actions = Array.from(header.querySelectorAll('a, button')).map((el) => {
                    const r = el.getBoundingClientRect();
                    return { text: el.textContent?.trim() || '', left: r.left, right: r.right, top: r.top, bottom: r.bottom };
                });
                return {
                    title: heading?.textContent?.trim() || '',
                    headerLeft: headerRect.left,
                    headerRight: headerRect.right,
                    headingWidth: headingRect ? headingRect.width : 0,
                    headingHeight: headingRect ? headingRect.height : 0,
                    overflowingActions: actions.filter((a) => a.right > headerRect.right + 1 || a.left < headerRect.left - 1),
                };
            });
        });

        expect(headerMetrics.length, `Admin ${vp.name}: card headers count`).toBeGreaterThanOrEqual(2);
        for (const h of headerMetrics) {
            expect(h.headingWidth, `Admin ${vp.name} (${h.title}): heading width`).toBeGreaterThanOrEqual(55);
            expect(h.headingHeight, `Admin ${vp.name} (${h.title}): heading not crushed`).toBeLessThanOrEqual(48);
            expect(h.overflowingActions, `Admin ${vp.name} (${h.title}): overflowing actions`).toEqual([]);
        }

        const memberBounds = await page.locator('[data-member-login="longmember665"]').evaluate((row) => {
            const card = row.closest('.components-card');
            return {
                rowRight: row.getBoundingClientRect().right,
                cardRight: card.getBoundingClientRect().right,
                rowOverflow: row.scrollWidth - row.clientWidth,
            };
        });
        expect(memberBounds.rowRight, `Admin ${vp.name}: member row right`).toBeLessThanOrEqual(memberBounds.cardRight + 1);
        expect(memberBounds.rowOverflow, `Admin ${vp.name}: member row overflow`).toBeLessThanOrEqual(1);
    }
});

test('#665 Inbox follow-ups render distinct row dividers and wrap long titles cleanly on mobile', async ({
    page,
    site,
}) => {
    const dbRes = await site.post('/wp-mem/v1/databases', {
        title: 'Mobile Follow-up Tracker 665',
        visibility: 'workspace',
    });
    const dbId = dbRes.database.id;

    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'ReviewMobileWrappingForExtremelyLongFollowUpTaskTitle665Alpha',
        visibility: 'workspace',
        fields: { status: 'In progress', due_date: '2026-01-10', owner: 1 },
    });
    await site.post(`/wp-mem/v1/databases/${dbId}/records`, {
        title: 'VerifySecondFollowUpSeparationAndBorderDivider665Beta',
        visibility: 'workspace',
        fields: { status: 'In progress', due_date: '2026-01-12', owner: 1 },
    });

    await site.open(page, 'inbox');
    const region = page.getByRole('region', { name: 'Outstanding follow-ups' });
    await expect(region).toBeVisible();
    const rows = region.locator('[role="listitem"]');
    await expect(rows).toHaveCount(2);

    for (const vp of MOBILE_VIEWPORTS) {
        await setCompactViewport(page, vp);
        await assertNoHorizontalOverflow(page, `Inbox ${vp.name}`);

        const rowMetrics = await rows.evaluateAll((elements) =>
            elements.map((el) => {
                const style = getComputedStyle(el);
                const rect = el.getBoundingClientRect();
                const link = el.querySelector('button.is-link');
                const linkRect = link ? link.getBoundingClientRect() : null;
                return {
                    hasMemberRowClass: el.classList.contains('wm-member-row'),
                    borderBottomWidth: parseFloat(style.borderBottomWidth) || 0,
                    paddingTop: parseFloat(style.paddingTop) || 0,
                    paddingBottom: parseFloat(style.paddingBottom) || 0,
                    top: rect.top,
                    bottom: rect.bottom,
                    right: rect.right,
                    linkRight: linkRect ? linkRect.right : 0,
                };
            })
        );

        expect(rowMetrics[0].hasMemberRowClass, `Inbox ${vp.name}: row 0 wm-member-row`).toBe(true);
        expect(rowMetrics[1].hasMemberRowClass, `Inbox ${vp.name}: row 1 wm-member-row`).toBe(true);
        expect(rowMetrics[0].borderBottomWidth, `Inbox ${vp.name}: row 0 divider`).toBeGreaterThanOrEqual(1);
        expect(rowMetrics[0].paddingBottom, `Inbox ${vp.name}: row 0 vertical padding`).toBeGreaterThanOrEqual(4);
        expect(rowMetrics[1].paddingTop, `Inbox ${vp.name}: row 1 vertical padding`).toBeGreaterThanOrEqual(4);
        expect(rowMetrics[0].bottom, `Inbox ${vp.name}: row 0 above row 1`).toBeLessThanOrEqual(rowMetrics[1].top + 1);
        expect(rowMetrics[0].linkRight, `Inbox ${vp.name}: link inside row`).toBeLessThanOrEqual(rowMetrics[0].right + 1);
    }
});

test('#665 Guests filter bar gives search input full readable width on narrow phones and wraps long guest metadata', async ({
    page,
    site,
}) => {
    const pageId = await site.createPage(
        'VeryLongSharedPageTitleForMobileGuestWrapping665_UnbrokenSegment',
        BLOCK('Shared page content.'),
        { status: 'private', comment_status: 'open' }
    );
    await site.post(`/wp-mem/v1/sharing/pages/${pageId}/invites`, {
        email: 'very-long-external-guest-email-665@partner.enterprise-domain.example.test',
        level: 'view',
        expires_in_days: 7,
    });

    await site.open(page, 'guests');
    await expect(page.locator('[data-wm-view="guests"] h1')).toHaveText('Guest access');
    await expect(page.locator('[data-guest-key]')).toHaveCount(1);
    const searchInput = page.getByRole('searchbox', { name: 'Filter guests' });
    await expect(searchInput).toBeVisible();

    for (const vp of MOBILE_VIEWPORTS) {
        await setCompactViewport(page, vp);
        await assertNoHorizontalOverflow(page, `Guests ${vp.name}`);

        const searchBox = await searchInput.boundingBox();
        expect(searchBox, `Guests ${vp.name}: searchbox bounds`).not.toBeNull();
        expect(searchBox.width, `Guests ${vp.name}: searchbox width >= 200px`).toBeGreaterThanOrEqual(200);

        if (vp.width >= 626) {
            const stateBox = await page.getByLabel('State').boundingBox();
            expect(Math.abs(stateBox.y - searchBox.y), `Guests ${vp.name}: side by side`).toBeLessThan(60);
        }
    }
});

test('#665 Wiki Home aligns filters to flex-start and wraps long breadcrumb paths without overflow', async ({
    page,
    site,
}) => {
    const rootId = await site.createPage('Engineering Handbook 665', BLOCK('Wiki root.'), { status: 'publish' });
    await site.post('/wp-mem/v1/wiki/root', { root_page_id: rootId });
    const midId = await site.createPage('SubDepartmentArchitectureGuidelinesWithoutBreaks665', BLOCK('Mid page.'), {
        status: 'publish',
        parent: rootId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });
    await site.createPage('DeeplyNestedOnboardingRunbookSpecification665', BLOCK('Leaf page.'), {
        status: 'publish',
        parent: midId,
        meta: { _wp_mem_wiki_category: 'guide' },
    });

    await site.open(page, 'wiki');
    await expect(page.locator('[data-wp-mem-wiki-index]')).toBeVisible();
    await expect(page.locator('[data-wp-mem-wiki-status-filter]')).toBeVisible();
    await expect(page.locator('.wm-wiki-path').first()).toBeVisible();

    for (const vp of MOBILE_VIEWPORTS) {
        await setCompactViewport(page, vp);
        await assertNoHorizontalOverflow(page, `Wiki ${vp.name}`);

        const filterMetrics = await page.evaluate(() => {
            const screen = document.querySelector('[data-wp-mem-wiki-index]');
            const summary = document.querySelector('.wp-mem-wiki-summary');
            const manageBtn = document.querySelector('[data-wp-mem-wiki-manage-sections]');
            const bar = manageBtn?.parentElement;
            const firstItem = bar?.firstElementChild;
            return {
                justifyContent: bar ? getComputedStyle(bar).justifyContent : '',
                summaryLeft: summary ? summary.getBoundingClientRect().left : 0,
                firstItemLeft: firstItem ? firstItem.getBoundingClientRect().left : 0,
                screenRight: screen ? screen.getBoundingClientRect().right : 0,
                pathRects: Array.from(document.querySelectorAll('.wm-wiki-path')).map((el) => ({
                    right: el.getBoundingClientRect().right,
                })),
            };
        });

        expect(
            ['flex-start', 'start', 'flow-start'],
            `Wiki ${vp.name}: filter bar justify-content`
        ).toContain(filterMetrics.justifyContent);
        expect(
            Math.abs(filterMetrics.firstItemLeft - filterMetrics.summaryLeft),
            `Wiki ${vp.name}: filter aligned with left edge`
        ).toBeLessThanOrEqual(4);
        expect(filterMetrics.pathRects.length, `Wiki ${vp.name}: wiki paths rendered`).toBeGreaterThan(0);
        for (const rect of filterMetrics.pathRects) {
            expect(rect.right, `Wiki ${vp.name}: breadcrumb path inside screen`).toBeLessThanOrEqual(
                filterMetrics.screenRight + 1
            );
        }
    }
});

test('#665 Trash, Share, Discuss, Sessions, Backup, Export, and Import modals fit cleanly on mobile viewports', async ({
    page,
    site,
}) => {
    const docId = await site.createPage(
        'Mobile Modal Verification Page 665',
        BLOCK('Body text for mobile modal verification.'),
        { status: 'publish', comment_status: 'open' }
    );
    await site.post(`/wp-mem/v1/sharing/pages/${docId}/invites`, {
        email: 'very-long-share-modal-recipient-665@partner.enterprise-domain.example.test',
        level: 'comment',
        expires_in_days: 7,
    });
    await site.post(`/wp-mem/v1/sharing/pages/${docId}/links`, {
        label: 'StakeholderShareLinkWithVeryLongUnbrokenLabel665',
        level: 'view',
    });

    let parentId = 0;
    for (let depth = 0; depth < 5; depth++) {
        const res = await site.post(`/wp-mem/v1/sharing/pages/${docId}/comments`, {
            content:
                depth === 4
                    ? 'Deepest threaded reply with long URL https://example.test/' + 'segment665/'.repeat(10)
                    : `Threaded comment depth ${depth + 1}`,
            parent_id: parentId,
        });
        parentId = res.comment?.id || res.commentId || res.id;
        expect(parentId, `Created comment at depth ${depth}`).toBeTruthy();
    }

    const trashId1 = await site.createPage(
        'VeryLongTrashedPageTitleWithoutSpacesForMobileWrapping665Alpha',
        BLOCK('Trashed page one.')
    );
    const trashId2 = await site.createPage('Second Trashed Page 665 Beta', BLOCK('Trashed page two.'));
    await site.post(`/wp-mem/v1/transfer/trash/${trashId1}`, {});
    await site.post(`/wp-mem/v1/transfer/trash/${trashId2}`, {});

    await site.post('/wp-mem/v1/backup/create', {
        label: 'PreMobileUpgradeSnapshotWithLongUnbrokenLabel665',
        storePrivate: true,
        includeArchiveBase64: false,
    });

    await site.open(page, `read/${docId}`);
    await expect(page.locator('article h1')).toHaveText('Mobile Modal Verification Page 665');

    await test.step('Share modal wraps long summaries and actions without horizontal overflow', async () => {
        await setCompactViewport(page, { width: 402, height: 874 });
        await openPageAction(page, 'Share');
        const dialog = page.getByRole('dialog', { name: 'Share page' });
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('very-long-share-modal-recipient-665');

        for (const vp of MODAL_VIEWPORTS) {
            await setCompactViewport(page, vp);
            await assertDialogFits(dialog, `Share ${vp.name}`);
        }
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    });

    await test.step('Discuss modal caps nested reply indentation and wraps deep URLs on mobile', async () => {
        await setCompactViewport(page, { width: 402, height: 874 });
        await openPageAction(page, /^Discuss/);
        const dialog = page.getByRole('dialog', { name: 'Discuss' });
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('Deepest threaded reply with long URL');

        for (const vp of MODAL_VIEWPORTS) {
            await setCompactViewport(page, vp);
            await assertDialogFits(dialog, `Discuss ${vp.name}`);

            const quoteMetrics = await dialog.evaluate((el) => {
                const frameRect = (el.closest('.components-modal__frame') || el).getBoundingClientRect();
                const quotes = Array.from(el.querySelectorAll('blockquote'));
                const deepest = quotes[quotes.length - 1];
                const deepestRect = deepest ? deepest.getBoundingClientRect() : null;
                return {
                    count: quotes.length,
                    deepestWidth: deepestRect ? deepestRect.width : 0,
                    deepestRight: deepestRect ? deepestRect.right : 0,
                    frameRight: frameRect.right,
                };
            });
            expect(quoteMetrics.count, `Discuss ${vp.name}: nested blockquotes`).toBeGreaterThanOrEqual(4);
            expect(quoteMetrics.deepestWidth, `Discuss ${vp.name}: deepest reply readable width`).toBeGreaterThanOrEqual(180);
            expect(quoteMetrics.deepestRight, `Discuss ${vp.name}: deepest reply inside frame`).toBeLessThanOrEqual(
                quoteMetrics.frameRight + 1
            );
        }
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    });

    await test.step('Trash modal renders wrapped rows with dividers and reachable Restore buttons', async () => {
        await setCompactViewport(page, { width: 402, height: 874 });
        await openDrawerIfCompact(page);
        await page.locator('#wm-sidebar button[data-wm-action="trash"]').click();
        const dialog = page.getByRole('dialog', { name: 'Trash' });
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('.wm-member-row')).toHaveCount(2);

        for (const vp of MODAL_VIEWPORTS) {
            await setCompactViewport(page, vp);
            await assertDialogFits(dialog, `Trash ${vp.name}`);
        }
        await dialog.getByRole('button', { name: 'Restore', exact: true }).first().click();
        const confirmDialog = page.getByRole('dialog', { name: 'Restore page?' });
        await expect(confirmDialog).toBeVisible();
        await setCompactViewport(page, MODAL_VIEWPORTS[0]);
        await assertDialogFits(confirmDialog, 'Restore FormDialog 375x667');
        await confirmDialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    });

    await test.step('Sessions modal wraps header actions and session cards cleanly', async () => {
        await setCompactViewport(page, { width: 402, height: 874 });
        const menu = await openCompactAccountMenu(page);
        await menu.getByRole('menuitem', { name: 'Devices & sessions', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Devices & sessions' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Log out everywhere else' })).toBeVisible();

        for (const vp of MODAL_VIEWPORTS) {
            await setCompactViewport(page, vp);
            await assertDialogFits(dialog, `Sessions ${vp.name}`);
        }
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    });

    await test.step('Backup modal wraps stored snapshot actions and restore confirmation footer', async () => {
        await setCompactViewport(page, { width: 402, height: 874 });
        const menu = await openCompactAccountMenu(page);
        await menu.getByRole('menuitem', { name: 'Backup & restore', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Backup & restore' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Validate for restore' }).first()).toBeVisible();

        await dialog.getByRole('button', { name: 'Validate for restore' }).first().click();
        await expect(dialog.getByRole('button', { name: 'Restore workspace' })).toBeVisible();

        for (const vp of MODAL_VIEWPORTS) {
            await setCompactViewport(page, vp);
            await assertDialogFits(dialog, `Backup ${vp.name}`);
        }
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    });

    await test.step('Export workspace modal wraps footer action buttons after generating archive', async () => {
        await setCompactViewport(page, { width: 402, height: 874 });
        const menu = await openCompactAccountMenu(page);
        await menu.getByRole('menuitem', { name: 'Export workspace', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Export workspace' });
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: 'Generate export' }).click();
        await expect(dialog.getByRole('button', { name: /Download .*archive/i })).toBeVisible();

        for (const vp of MODAL_VIEWPORTS) {
            await setCompactViewport(page, vp);
            await assertDialogFits(dialog, `Export ${vp.name}`);
        }
        await dialog.getByRole('button', { name: 'Close', exact: true }).first().click();
        await expect(dialog).toBeHidden();
    });

    await test.step('CSV Import preview keeps column type selects readable inside scrollable preview', async () => {
        await setCompactViewport(page, { width: 375, height: 667 });
        const menu = await openCompactAccountMenu(page);
        await menu.getByRole('menuitem', { name: 'Import', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Import' });
        await expect(dialog).toBeVisible();

        const csvContent = 'Task Name,Status,Priority,Owner,Due Date\nAudit mobile layout,Open,High,Paolo,2026-12-30\n';
        const [chooser] = await Promise.all([
            page.waitForEvent('filechooser'),
            dialog.getByRole('button', { name: 'Choose file' }).click(),
        ]);
        await chooser.setFiles({
            name: 'tasks-665.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(csvContent, 'utf8'),
        });

        await expect(dialog.locator('.wm-import-preview table th')).toHaveCount(5);
        await assertDialogFits(dialog, 'Import CSV 375x667');

        const thWidths = await dialog.locator('.wm-import-preview table th').evaluateAll((cells) =>
            cells.map((cell) => cell.getBoundingClientRect().width)
        );
        for (const width of thWidths) {
            expect(width, 'CSV preview header min-width >= 140px').toBeGreaterThanOrEqual(140);
        }
    });
});
