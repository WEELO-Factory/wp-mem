import { test, expect } from './fixtures.mjs';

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

test('#706 displays persistent responsive sidebar on open iPhone Duo and transitions cleanly across fold and unfold', async ({
    page,
    site,
}) => {
    await site.createPage('Duo Architecture', '<p>Fold and unfold test page.</p>');
    await site.open(page, 'home');

    for (const vp of [
        { name: 'duo-open-portrait-narrow', width: 626, height: 890, maxSidebar: 235 },
        { name: 'duo-open-portrait', width: 669, height: 951, maxSidebar: 235 },
        { name: 'duo-open-landscape-safari', width: 867, height: 669, maxSidebar: 248 },
        { name: 'duo-open-landscape', width: 890, height: 626, maxSidebar: 248 },
    ]) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        const sidebar = page.locator('#wp-mem-root > #wm-sidebar');
        await expect(sidebar, `${vp.name}: persistent sidebar visible`).toBeVisible();
        await expect(page.locator('.wm-sidebar-modal')).toHaveCount(0);

        const metrics = await page.evaluate(() => {
            const sb = document.querySelector('#wp-mem-root > #wm-sidebar');
            const main = document.getElementById('wm-main');
            const admin = document.querySelector('#wp-mem-root > #wm-sidebar #wm-admin');
            const buttons = Array.from(admin?.querySelectorAll('button, a') || []).map((el) =>
                el.getBoundingClientRect().toJSON(),
            );
            const sbRect = sb.getBoundingClientRect();
            const mainRect = main.getBoundingClientRect();
            return {
                sbWidth: sbRect.width,
                sbRight: sbRect.right,
                mainLeft: mainRect.left,
                mainWidth: mainRect.width,
                docOverflow: document.documentElement.scrollWidth > window.innerWidth + 1,
                adminOverflow: buttons.some((b) => b.right > sbRect.right + 1 || b.bottom > window.innerHeight + 1),
            };
        });

        expect(metrics.sbWidth, `${vp.name}: sidebar fits compact rail`).toBeLessThanOrEqual(vp.maxSidebar);
        expect(metrics.mainLeft, `${vp.name}: main sits beside sidebar`).toBeGreaterThanOrEqual(metrics.sbRight - 1);
        expect(metrics.mainWidth, `${vp.name}: main pane remains usable`).toBeGreaterThanOrEqual(390);
        expect(metrics.docOverflow, `${vp.name}: no horizontal overflow`).toBe(false);
        expect(metrics.adminOverflow, `${vp.name}: footer controls fit inside sidebar`).toBe(false);
    }

    await page.setViewportSize({ width: 382, height: 678 });
    await expect(page.locator('#wp-mem-root > #wm-sidebar')).toHaveCount(0);
    await page.locator('#wm-toggle').click();
    await expect(page.locator('.wm-sidebar-modal')).toBeVisible();

    await page.setViewportSize({ width: 867, height: 669 });
    await expect(page.locator('.wm-sidebar-modal')).toHaveCount(0);
    await expect(page.locator('#wp-mem-root > #wm-sidebar')).toBeVisible();
});

test('#706 slides closed-screen sidebar drawer from inline-start edge in LTR and RTL without bottom-sheet positioning', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');

    for (const vp of [
        { name: 'duo-closed-safari', width: 382, height: 678 },
        { name: 'iphone-18-pro', width: 402, height: 874 },
        { name: 'iphone-18-pro-landscape', width: 874, height: 402 },
    ]) {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await page.locator('#wm-toggle').click();
        const drawer = page.locator('.wm-sidebar-modal');
        await expect(drawer).toBeVisible();
        await drawer.evaluate((el) => Promise.all(el.getAnimations().map((a) => a.finished)));

        const ltr = await page.evaluate(() => {
            const frame = document.querySelector('.wm-sidebar-modal');
            const rect = frame.getBoundingClientRect();
            const cs = getComputedStyle(frame);
            return {
                left: rect.left,
                top: rect.top,
                width: rect.width,
                height: rect.height,
                animationName: cs.animationName,
                borderTopLeftRadius: cs.borderTopLeftRadius,
                innerWidth: window.innerWidth,
                innerHeight: window.innerHeight,
            };
        });

        expect(ltr.left, `${vp.name} LTR: drawer docked at left edge`).toBeLessThanOrEqual(1);
        expect(ltr.top, `${vp.name} LTR: drawer starts at top edge`).toBeLessThanOrEqual(1);
        expect(ltr.height, `${vp.name} LTR: drawer spans full height`).toBeGreaterThanOrEqual(ltr.innerHeight - 1);
        expect(ltr.width, `${vp.name} LTR: leaves dimmed canvas strip on right`).toBeLessThanOrEqual(ltr.innerWidth - 47);
        expect(ltr.animationName, `${vp.name} LTR: slides horizontally from start edge`).toBe('wm-sidebar-drawer-in');
        expect(ltr.borderTopLeftRadius, `${vp.name} LTR: flush drawer corner`).toBe('0px');

        await page.evaluate(() => {
            window.__wmDrawerExitNames = [];
            document.querySelector('.wm-sidebar-modal')?.addEventListener('animationend', (event) => {
                window.__wmDrawerExitNames.push(event.animationName);
            });
        });

        await page.mouse.click(vp.width - 16, Math.round(vp.height / 2));
        await expect(drawer).toBeHidden();
        const exitNames = await page.evaluate(() => window.__wmDrawerExitNames);
        expect(exitNames, `${vp.name} LTR: fires core exit animationend`).toContain('components-modal__disappear-animation');
        expect(exitNames, `${vp.name} LTR: slides out horizontally`).toContain('wm-sidebar-drawer-out');
    }

    await page.setViewportSize({ width: 382, height: 678 });
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl';
    });
    await page.locator('#wm-toggle').click();
    const rtlDrawer = page.locator('.wm-sidebar-modal');
    await expect(rtlDrawer).toBeVisible();
    await rtlDrawer.evaluate((el) => Promise.all(el.getAnimations().map((a) => a.finished)));

    const rtl = await page.evaluate(() => {
        const frame = document.querySelector('.wm-sidebar-modal');
        const rect = frame.getBoundingClientRect();
        return {
            right: rect.right,
            innerWidth: window.innerWidth,
            animationName: getComputedStyle(frame).animationName,
        };
    });
    expect(rtl.right, 'RTL drawer docked at right edge').toBeGreaterThanOrEqual(rtl.innerWidth - 1);
    expect(rtl.animationName, 'RTL drawer slides horizontally from right edge').toBe('wm-sidebar-drawer-in-rtl');
    await page.keyboard.press('Escape');
    await expect(rtlDrawer).toBeHidden();
    await page.evaluate(() => {
        document.documentElement.dir = 'ltr';
    });
});

test('#706 prevents asymmetric inline safe-area padding inside centered modals and trims double-counted inline insets', async ({
    page,
    site,
}) => {
    await site.open(page, 'home');
    await page.setViewportSize({ width: 867, height: 669 });

    const contentMetrics = await page.evaluate(() => {
        // Measure before a resize callback can replace the simulated trim with the real viewport's value.
        const root = document.documentElement.style;
        root.setProperty('--wm-safe-inline-end', '84px');
        root.setProperty('--wm-safe-trim-right', '84px');

        const content = document.getElementById('wm-content');
        const toolbar = document.querySelector('#wp-mem-root .wm-toolbar');
        return {
            contentPadRight: Number.parseFloat(getComputedStyle(content).paddingRight),
            toolbarPadRight: Number.parseFloat(getComputedStyle(toolbar).paddingRight),
        };
    });
    expect(contentMetrics.contentPadRight, 'Trimmed right safe-area leaves zero dead gutter on #wm-content').toBe(0);
    expect(contentMetrics.toolbarPadRight, 'Trimmed right safe-area restores 16px toolbar padding').toBe(16);

    await page.evaluate(() => {
        const root = document.documentElement.style;
        root.setProperty('--wm-safe-inline-end', '59px');
        root.setProperty('--wm-safe-trim-right', '0px');
    });
    await page.locator('#wm-sidebar [data-wm-action="search"]').click();
    const modal = page.getByRole('dialog', { name: 'Search workspace' });
    await expect(modal).toBeVisible();
    const modalPads = await modal.evaluate((el) => {
        const cs = getComputedStyle(el);
        return {
            padLeft: Number.parseFloat(cs.paddingLeft),
            padRight: Number.parseFloat(cs.paddingRight),
        };
    });
    expect(modalPads.padLeft, 'Centered modal avoids internal left safe-area skew').toBe(0);
    expect(modalPads.padRight, 'Centered modal avoids internal right safe-area skew').toBe(0);
    await page.keyboard.press('Escape');
});

test('#706 renders all five database view types and RecordProperties cleanly across closed and open iPhone Duo viewports', async ({
    page,
    site,
}) => {
    const db = await createDb(site, 'Duo Tasks', { description: 'Track work across mobile screens.' });
    const listView = await createView(site, db.id, { name: 'List', layout: 'list' });
    const galleryView = await createView(site, db.id, { name: 'Gallery', layout: 'grid' });
    const boardView = await createView(site, db.id, { name: 'Board', layout: 'board' });
    const calView = await createView(site, db.id, { name: 'Calendar', layout: 'calendar' });

    const todayIso = new Date().toISOString().slice(0, 10);
    const rec = await createRecord(site, db.id, 'Finalize iPhone Duo launch checklist and screenshots', {
        status: 'In progress',
        priority: 1,
        due_date: todayIso,
        notes: 'Verify Table, List, Gallery, Board, and Calendar views across portrait and landscape.',
    });
    await createRecord(site, db.id, 'Follow up on undated mobile follow-up record', {
        status: 'To do',
        priority: 2,
    });

    for (const vp of [
        { width: 382, height: 678 },
        { width: 669, height: 951 },
    ]) {
        await page.setViewportSize(vp);
        await page.goto(`/wp-admin/admin.php?page=wp-mem#/database/${db.id}`);
        await expect(page.locator('.dataviews-view-table')).toBeVisible();
        const tableCheck = await page.evaluate(() => {
            const actionsBar = document.querySelector('.wm-database .dataviews__view-actions');
            const actionsCol = document.querySelector('.dataviews-view-table td.dataviews-view-table__actions-column');
            const content = document.getElementById('wm-content');
            return {
                actionsPadLeft: actionsBar ? Number.parseFloat(getComputedStyle(actionsBar).paddingLeft) : -1,
                actionsPos: actionsCol ? getComputedStyle(actionsCol).position : '',
                contentOverflow: content.scrollWidth > content.clientWidth + 1,
            };
        });
        expect(tableCheck.actionsPadLeft, `Table ${vp.width}x${vp.height}: flush DataViews toolbar`).toBe(0);
        expect(tableCheck.actionsPos, `Table ${vp.width}x${vp.height}: un-stuck Actions column`).toBe('static');
        expect(tableCheck.contentOverflow, `Table ${vp.width}x${vp.height}: no #wm-content overflow`).toBe(false);
    }

    await page.setViewportSize({ width: 382, height: 678 });
    await page.goto(`/wp-admin/admin.php?page=wp-mem#/database/${db.id}/${listView.id}`);
    await expect(page.locator('.dataviews-view-list')).toBeVisible();
    expect(
        await page.evaluate(() => document.getElementById('wm-content').scrollWidth <= document.getElementById('wm-content').clientWidth + 1),
    ).toBe(true);

    await page.goto(`/wp-admin/admin.php?page=wp-mem#/database/${db.id}/${galleryView.id}`);
    await expect(page.locator('.dataviews-view-grid')).toBeVisible();
    const galleryCheck = await page.evaluate(() => {
        const media = document.querySelector('.dataviews-view-grid__media');
        const preview = document.querySelector('.wm-gallery-preview');
        const mediaRect = media?.getBoundingClientRect();
        return {
            mediaHeight: mediaRect ? mediaRect.height : 999,
            previewTextDecoration: preview ? getComputedStyle(preview).textDecorationLine : '',
            previewPadLeft: preview ? Number.parseFloat(getComputedStyle(preview).paddingLeft) : 0,
            overflow: document.getElementById('wm-content').scrollWidth > document.getElementById('wm-content').clientWidth + 1,
        };
    });
    expect(galleryCheck.mediaHeight, 'Closed Duo Gallery media box stays compact').toBeLessThanOrEqual(125);
    expect(galleryCheck.previewTextDecoration, 'Gallery preview removes raw link underline').toBe('none');
    expect(galleryCheck.previewPadLeft, 'Gallery preview has interior padding').toBeGreaterThanOrEqual(12);
    expect(galleryCheck.overflow, 'Gallery has zero horizontal overflow').toBe(false);

    await page.goto(`/wp-admin/admin.php?page=wp-mem#/database/${db.id}/${boardView.id}`);
    await expect(page.locator('.wm-board-card-title').first()).toBeVisible();
    const boardCheck = await page.evaluate(() => {
        const title = document.querySelector('.wm-board-card-title');
        return {
            decoration: title ? getComputedStyle(title).textDecorationLine : '',
            overflow: document.getElementById('wm-content').scrollWidth > document.getElementById('wm-content').clientWidth + 1,
        };
    });
    expect(boardCheck.decoration).toBe('none');
    expect(boardCheck.overflow).toBe(false);

    await page.setViewportSize({ width: 867, height: 669 });
    await page.goto(`/wp-admin/admin.php?page=wp-mem#/database/${db.id}/${calView.id}`);
    await expect(page.locator('.wm-calendar')).toBeVisible();
    const calCheck = await page.evaluate(() => {
        const nav = document.querySelector('.wm-calendar-nav');
        const heading = document.querySelector('.wm-calendar-nav h2');
        const select = document.querySelector('.wm-calendar-bar select');
        const cal = document.querySelector('.wm-calendar');
        const todayCell = document.querySelector('.wm-calendar [data-today="true"]');
        return {
            headingHeight: heading ? heading.getBoundingClientRect().height : 99,
            sameRow: Boolean(nav && select && Math.abs(nav.getBoundingClientRect().bottom - select.getBoundingClientRect().bottom) < 20),
            calFitsAllSevenDays: cal ? cal.scrollWidth <= cal.clientWidth + 2 : false,
            hasTodayHighlight: Boolean(todayCell),
            hasEventChip: Boolean(document.querySelector('.wm-calendar-event')),
        };
    });
    expect(calCheck.headingHeight, 'Calendar month heading stays single line').toBeLessThan(36);
    expect(calCheck.sameRow, 'Calendar nav and Date field share one row on open Duo landscape').toBe(true);
    expect(calCheck.calFitsAllSevenDays, 'All 7 calendar columns fit on open Duo landscape with sidebar visible').toBe(true);
    expect(calCheck.hasTodayHighlight).toBe(true);
    expect(calCheck.hasEventChip).toBe(true);

    await page.setViewportSize({ width: 382, height: 678 });
    await page.goto(`/wp-admin/admin.php?page=wp-mem#/read/${rec.id}`);
    await expect(page.locator('.wm-record-prop-row').first()).toBeVisible();
    await expect(page.locator('.wm-record-meta')).toBeVisible();
});
