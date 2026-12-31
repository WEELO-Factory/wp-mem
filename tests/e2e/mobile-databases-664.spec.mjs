import { test, expect } from './fixtures.mjs';

const VIEWPORTS = [
    { name: '402x874', width: 402, height: 874 },
    { name: '440x956', width: 440, height: 956 },
    { name: '466x678', width: 466, height: 678 },
    { name: '626x890', width: 626, height: 890 },
    { name: '874x402', width: 874, height: 402 },
];

async function createDb(site, title, extra = {}) {
    const res = await site.post('/wp-mem/v1/databases', { title, ...extra });
    return res.database;
}

async function createRecord(site, dbId, title, fields = {}, extra = {}) {
    const res = await site.post(`/wp-mem/v1/databases/${dbId}/records`, { title, fields, ...extra });
    return res.record;
}

async function createView(site, dbId, payload) {
    const res = await site.post(`/wp-mem/v1/databases/${dbId}/views`, payload);
    return res.view;
}

async function openAtViewport(page, route, viewport, readySelector) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await page.goto('/wp-admin/admin.php?page=wp-mem#/' + route);
    await expect(page.locator('#wm-content')).toBeVisible();
    await expect(page.locator(readySelector)).toBeVisible();
}

async function expectNoHorizontalOverflow(page, label) {
    const metrics = await page.evaluate(() => {
        const content = document.querySelector('#wm-content');
        return {
            docScrollWidth: document.documentElement.scrollWidth,
            innerWidth: window.innerWidth,
            contentScrollWidth: content ? content.scrollWidth : 0,
            contentClientWidth: content ? content.clientWidth : 0,
        };
    });
    expect(metrics.docScrollWidth, `${label}: document horizontal overflow`).toBeLessThanOrEqual(
        metrics.innerWidth + 1
    );
    expect(metrics.contentScrollWidth, `${label}: #wm-content horizontal overflow`).toBeLessThanOrEqual(
        metrics.contentClientWidth + 1
    );
}

test('#664 Table view avoids horizontal overflow, un-sticks Actions on narrow screens, and fits inline edit popovers', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Mobile Launch Tracker');
    const title = 'Finalize quarterly pricing tier comparison matrix';
    await createRecord(site, db.id, title, {
        status: 'To do',
        priority: 3,
        notes: 'Verify starter, team, and enterprise plan limits before release',
    });
    await createRecord(site, db.id, 'Audit onboarding checklist', {
        status: 'In progress',
        priority: 1,
        notes: 'Confirm walkthrough copy on phones',
    });

    for (const vp of VIEWPORTS) {
        await openAtViewport(page, `database/${db.id}`, vp, '.wm-database > [aria-busy="false"]');
        await expect(page.locator('.dataviews-view-table')).toBeVisible();
        await expectNoHorizontalOverflow(page, `Table ${vp.name}`);

        const tableInfo = await page.evaluate((targetTitle) => {
            const dbContainer = document.querySelector('#wm-content .wm-database');
            const table = document.querySelector('.dataviews-view-table');
            const row = Array.from(table.querySelectorAll('tbody tr.dataviews-view-table__row')).find((tr) =>
                tr.textContent?.includes(targetTitle)
            );
            const titleButton = row?.querySelector('button.is-link');
            const actionsCell = row?.querySelector('td.dataviews-view-table__actions-column');
            const actionsStyle = actionsCell ? getComputedStyle(actionsCell) : null;
            const beforeStyle = actionsCell ? getComputedStyle(actionsCell, '::before') : null;
            return {
                dbWidth: dbContainer ? dbContainer.getBoundingClientRect().width : window.innerWidth,
                actionsPosition: actionsStyle?.position ?? null,
                beforeDisplay: beforeStyle?.display ?? null,
                titleRect: titleButton?.getBoundingClientRect().toJSON() ?? null,
                actionsRect: actionsCell?.getBoundingClientRect().toJSON() ?? null,
            };
        }, title);

        if (vp.width <= 600 || tableInfo.dbWidth <= 560) {
            expect(tableInfo.actionsPosition, `${vp.name}: actions column un-stuck`).toBe('static');
            expect(tableInfo.beforeDisplay, `${vp.name}: actions fade disabled`).toBe('none');
            expect(tableInfo.titleRect, `${vp.name}: title rect`).not.toBeNull();
            expect(tableInfo.actionsRect, `${vp.name}: actions rect`).not.toBeNull();
            expect(
                tableInfo.titleRect.right,
                `${vp.name}: actions column does not overlap record title`
            ).toBeLessThanOrEqual(tableInfo.actionsRect.left + 1);
        } else {
            expect(tableInfo.actionsPosition, `${vp.name}: desktop actions column stays sticky`).toBe('sticky');
        }
    }

    await openAtViewport(page, `database/${db.id}`, VIEWPORTS[0], '.wm-database > [aria-busy="false"]');
    const statusButton = page.getByRole('button', { name: `Edit Status for ${title}` });
    await statusButton.scrollIntoViewIfNeeded();
    const buttonBox = await statusButton.boundingBox();
    expect(buttonBox).not.toBeNull();
    expect(buttonBox.height, '402x874 inline cell button touch height').toBeGreaterThanOrEqual(36);
    expect(buttonBox.width, '402x874 inline cell button touch width').toBeGreaterThanOrEqual(36);

    await statusButton.click();
    const popover = page.locator('.wm-property');
    await expect(popover).toBeVisible();
    const popoverBox = await popover.boundingBox();
    expect(popoverBox).not.toBeNull();
    expect(popoverBox.x, '402x874 popover left edge within viewport').toBeGreaterThanOrEqual(0);
    expect(
        popoverBox.x + popoverBox.width,
        '402x874 popover right edge within viewport'
    ).toBeLessThanOrEqual(VIEWPORTS[0].width + 1);

    await popover.getByLabel('Status', { exact: true }).selectOption('Review');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(page.getByRole('button', { name: `Edit Status for ${title}` })).toHaveText('Review');
});

test('#664 Board view scrolls lanes horizontally without overflowing content and keeps lane editing working', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Mobile Sprint Board');
    const boardView = await createView(site, db.id, { name: 'Board', layout: 'board' });
    await createRecord(site, db.id, 'Ship touch lane scroll', { status: 'To do', notes: 'Verify snap behavior' });
    await createRecord(site, db.id, 'Check in-progress lane', { status: 'In progress' });
    await createRecord(site, db.id, 'Confirm review lane', { status: 'Review' });
    await createRecord(site, db.id, 'Archive done card', { status: 'Done' });

    for (const vp of VIEWPORTS) {
        await openAtViewport(
            page,
            `database/${db.id}/${boardView.id}`,
            vp,
            '.wm-database > [aria-busy="false"]'
        );
        const board = page.locator('.wm-board');
        await expect(board).toBeVisible();
        await expectNoHorizontalOverflow(page, `Board ${vp.name}`);

        const boardMetrics = await board.evaluate((el) => {
            const target = el.children[1];
            el.scrollLeft = target ? target.offsetLeft : 320;
            return {
                scrollWidth: el.scrollWidth,
                clientWidth: el.clientWidth,
                scrollLeft: el.scrollLeft,
            };
        });
        expect(boardMetrics.scrollWidth, `Board ${vp.name}: lanes overflow board container`).toBeGreaterThan(
            boardMetrics.clientWidth
        );
        expect(boardMetrics.scrollLeft, `Board ${vp.name}: board scrolls horizontally`).toBeGreaterThan(0);
    }

    await openAtViewport(
        page,
        `database/${db.id}/${boardView.id}`,
        VIEWPORTS[0],
        '.wm-database > [aria-busy="false"]'
    );
    const todoLane = page.locator('.wm-board section[aria-label="To do"]');
    const addButton = todoLane.getByRole('button', { name: 'New record for To do' });
    const addBox = await addButton.boundingBox();
    expect(addBox).not.toBeNull();
    expect(addBox.height, '402x874 board add button touch height').toBeGreaterThanOrEqual(36);
    expect(addBox.width, '402x874 board add button touch width').toBeGreaterThanOrEqual(36);

    const moveSelect = todoLane.getByLabel('Move Ship touch lane scroll', { exact: true });
    await moveSelect.selectOption('Done');
    const doneLane = page.locator('.wm-board section[aria-label="Done"]');
    await expect(doneLane).toContainText('Ship touch lane scroll');
});

test('#664 Calendar view scrolls horizontally inside .wm-calendar and wraps undated records cleanly', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Mobile Release Calendar');
    const calView = await createView(site, db.id, { name: 'Calendar', layout: 'calendar' });
    const todayIso = new Date().toISOString().slice(0, 10);
    const longUndatedTitle = 'Prepare comprehensive multi-region mobile rollout verification guide without date';

    await createRecord(site, db.id, 'Scheduled launch milestone', { due_date: todayIso, status: 'In progress' });
    await createRecord(site, db.id, longUndatedTitle, { status: 'To do' });

    for (const vp of VIEWPORTS) {
        await openAtViewport(
            page,
            `database/${db.id}/${calView.id}`,
            vp,
            '.wm-database > [aria-busy="false"]'
        );
        const calendar = page.locator('.wm-calendar');
        await expect(calendar).toBeVisible();
        await expectNoHorizontalOverflow(page, `Calendar ${vp.name}`);

        const calMetrics = await calendar.evaluate((el) => {
            const cells = el.querySelectorAll(':scope > div').length;
            el.scrollLeft = 100;
            return {
                cells,
                scrollWidth: el.scrollWidth,
                clientWidth: el.clientWidth,
                scrollLeft: el.scrollLeft,
            };
        });
        expect(calMetrics.cells, `Calendar ${vp.name}: preserves day cells`).toBeGreaterThanOrEqual(28);
        if (vp.width <= 600) {
            expect(calMetrics.scrollWidth, `Calendar ${vp.name}: scrolls inside .wm-calendar`).toBeGreaterThan(
                calMetrics.clientWidth
            );
            expect(calMetrics.scrollLeft, `Calendar ${vp.name}: horizontal scroll moves`).toBeGreaterThan(0);
        }
    }

    await openAtViewport(
        page,
        `database/${db.id}/${calView.id}`,
        VIEWPORTS[0],
        '.wm-database > [aria-busy="false"]'
    );
    const addDayButton = page.locator('.wm-calendar').getByRole('button', { name: `New record for ${todayIso}` });
    await addDayButton.scrollIntoViewIfNeeded();
    const addDayBox = await addDayButton.boundingBox();
    expect(addDayBox).not.toBeNull();
    expect(addDayBox.height, '402x874 calendar + button touch height').toBeGreaterThanOrEqual(36);
    expect(addDayBox.width, '402x874 calendar + button touch width').toBeGreaterThanOrEqual(36);

    const editRecordButton = page.locator('.wm-calendar').getByRole('button', { name: 'Edit', exact: true }).first();
    await editRecordButton.scrollIntoViewIfNeeded();
    const editBox = await editRecordButton.boundingBox();
    expect(editBox).not.toBeNull();
    expect(editBox.height, '402x874 calendar Edit button touch height').toBeGreaterThanOrEqual(36);
    expect(editBox.width, '402x874 calendar Edit button touch width').toBeGreaterThanOrEqual(36);

    const undatedToggle = page.getByRole('button', { name: /Undated records/ });
    if ((await undatedToggle.getAttribute('aria-expanded')) !== 'true') {
        await undatedToggle.click();
    }
    const undatedEditButton = page.getByRole('button', { name: `Edit Due date for ${longUndatedTitle}` });
    await expect(undatedEditButton).toBeVisible();
    await expectNoHorizontalOverflow(page, 'Calendar 402x874 undated open');
    const undatedBox = await undatedEditButton.boundingBox();
    expect(undatedBox).not.toBeNull();
    expect(
        undatedBox.x + undatedBox.width,
        '402x874 undated edit button stays inside viewport'
    ).toBeLessThanOrEqual(VIEWPORTS[0].width + 1);
});

test('#664 RecordProperties card renders cleanly without overflow and inline editing works on 402x874', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Mobile Release Specifications Directory');
    const record = await createRecord(
        site,
        db.id,
        'Mobile database property inspection record',
        {
            status: 'To do',
            priority: 2,
            notes: 'Long descriptive notes verifying that inline property buttons wrap cleanly without overflowing narrow phone viewports',
        },
        {
            content: '<!-- wp:paragraph --><p>Record page body copy.</p><!-- /wp:paragraph -->',
        }
    );

    for (const vp of VIEWPORTS) {
        await openAtViewport(page, `read/${record.id}`, vp, '.wm-record-properties');
        await expectNoHorizontalOverflow(page, `RecordProperties ${vp.name}`);
    }

    await openAtViewport(page, `read/${record.id}`, VIEWPORTS[0], '.wm-record-properties');
    const statusButton = page.getByRole('button', {
        name: 'Edit Status for Mobile database property inspection record',
    });
    const statusBox = await statusButton.boundingBox();
    expect(statusBox).not.toBeNull();
    expect(statusBox.height, '402x874 RecordProperties inline edit touch height').toBeGreaterThanOrEqual(36);
    expect(
        statusBox.x + statusBox.width,
        '402x874 RecordProperties inline edit button stays inside viewport'
    ).toBeLessThanOrEqual(VIEWPORTS[0].width + 1);

    await statusButton.click();
    const popover = page.locator('.wm-property');
    await expect(popover).toBeVisible();
    const popoverBox = await popover.boundingBox();
    expect(popoverBox).not.toBeNull();
    expect(popoverBox.x, '402x874 RecordProperties popover left edge').toBeGreaterThanOrEqual(0);
    expect(
        popoverBox.x + popoverBox.width,
        '402x874 RecordProperties popover right edge'
    ).toBeLessThanOrEqual(VIEWPORTS[0].width + 1);

    await popover.getByLabel('Status', { exact: true }).selectOption('Done');
    await popover.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(popover).toBeHidden();
    await expect(statusButton).toHaveText('Done');
});
