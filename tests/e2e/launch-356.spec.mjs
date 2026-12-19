import { test, expect } from './fixtures.mjs';

const abilityRoute = (slug) => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

async function restNonce(page) {
    const response = await page.context().request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    expect(response.ok()).toBe(true);
    return response.text();
}

async function rawRest(page, method, path, data = null) {
    const nonce = await restNonce(page);
    const [route, query] = path.split('?');
    const params = { rest_route: route, ...Object.fromEntries(new URLSearchParams(query)) };
    return page.context().request.fetch('/', {
        method,
        headers: { 'X-WP-Nonce': nonce },
        ...(method === 'GET' ? { params: { ...params, ...(data || {}) } } : { params, ...(data ? { data } : {}) }),
    });
}

test('#356 administrator reviews a member, changes their role in the UI, and demotes them while preserving page grants', async ({
    page,
    site,
}) => {
    const privateId = await site.createPage('Confidential Plan', '<p>Internal roadmap details.</p>', {
        status: 'private',
    });
    const sharedId = await site.createPage('Shared Handbook', '<p>Shared onboarding notes.</p>', {
        status: 'private',
    });
    await site.post(`/wp-mem/v1/sharing/pages/${sharedId}/grants`, { user_id: 3, level: 'view' });

    const reader = await site.login('reader');
    await site.open(reader, 'roles');
    await expect(reader.locator('[data-wm-section="my-role"]')).toContainText('Member (Subscriber)');
    await expect(reader.locator('#wm-sidebar [data-wm-action="new"]')).toHaveCount(0);

    await site.open(reader, `read/${privateId}`);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await site.open(reader, `read/${sharedId}`);
    await expect(reader.locator('#wm-content h1')).toHaveText('Shared Handbook');

    // Administrator reviews members in the UI and promotes reader from Subscriber to Editor.
    await site.open(page, 'home');
    await page.locator('#wm-sidebar [data-wm-action="roles"]').click();
    await expect(page.locator('[data-wm-section="my-role"]')).toContainText('Owner (Administrator)');
    await expect(page.locator('[data-wm-section="member-roles"]')).toContainText('Workspace owners on this site: 1');

    const readerCard = page.locator('[data-wm-member-id="3"]');
    await expect(readerCard).toContainText('Subscriber');
    await readerCard.getByLabel('Role for reader').selectOption('editor');
    await readerCard.getByRole('button', { name: 'Save role' }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Updated reader to Editor');

    // Persisted after reload for both administrator and the promoted member.
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('[data-wm-member-id="3"]')).toContainText('Member · Editor');

    await site.open(reader, 'roles');
    await expect(reader.locator('[data-wm-section="my-role"]')).toContainText('Member (Editor)');
    await expect(reader.locator('#wm-sidebar [data-wm-action="new"]')).toBeVisible();
    await site.open(reader, `read/${privateId}`);
    await expect(reader.locator('#wm-content h1')).toHaveText('Confidential Plan');

    // Demote reader back to Subscriber: Editor access is withdrawn while the page grant stays intact.
    const reloadedCard = page.locator('[data-wm-member-id="3"]');
    await reloadedCard.getByLabel('Role for reader').selectOption('subscriber');
    await reloadedCard.getByRole('button', { name: 'Save role' }).click();
    await expect(page.locator('.wm-notifications')).toContainText('Updated reader to Subscriber');

    await site.open(reader, 'roles');
    await expect(reader.locator('[data-wm-section="my-role"]')).toContainText('Member (Subscriber)');
    await expect(reader.locator('#wm-sidebar [data-wm-action="new"]')).toHaveCount(0);
    await site.open(reader, `read/${privateId}`);
    await expect(reader.locator('#wm-content .components-notice.is-error')).toBeVisible();
    await site.open(reader, `read/${sharedId}`);
    await expect(reader.locator('#wm-content h1')).toHaveText('Shared Handbook');
});

test('#356 ordinary member sees own capabilities only and direct requests cannot read admin data or change roles', async ({
    site,
}) => {
    const reader = await site.login('reader');
    await site.open(reader, 'roles');

    await expect(reader.locator('[data-wm-section="my-role"]')).toContainText('Member (Subscriber)');
    await expect(reader.locator('[data-wm-section="role-definitions"]')).toContainText('Administrator');
    await expect(reader.locator('[data-wm-section="member-roles"]')).toHaveCount(0);

    // Direct requests to admin-only member list and role change routes are denied.
    const listAttempt = await rawRest(reader, 'GET', '/wp-mem/v1/roles/members');
    expect(listAttempt.status()).toBe(403);
    const listBody = await listAttempt.text();
    expect(listBody).not.toContain('admin@example.test');
    expect(listBody).not.toContain('ownerCount');

    const selfEscalate = await rawRest(reader, 'POST', '/wp-mem/v1/roles/members/3', { role: 'administrator' });
    expect(selfEscalate.status()).toBe(403);

    const demoteAdmin = await rawRest(reader, 'POST', '/wp-mem/v1/roles/members/1', { role: 'subscriber' });
    expect(demoteAdmin.status()).toBe(403);

    // Confirm stored roles remain completely unchanged.
    const members = await site.api('GET', '/wp-mem/v1/roles/members');
    const byId = Object.fromEntries(members.members.map((m) => [m.id, m]));
    expect(byId[1].primaryRole).toBe('administrator');
    expect(byId[3].primaryRole).toBe('subscriber');
});

test('#356 protects the last workspace owner in the UI and across direct requests until another owner exists', async ({
    page,
    site,
}) => {
    await site.open(page, 'roles');

    const adminCard = page.locator('[data-wm-member-id="1"]');
    await expect(adminCard).toContainText('Last workspace owner');
    await expect(adminCard.getByRole('button', { name: 'Save role' })).toBeDisabled();

    // Direct wp-mem REST, core /wp/v2/users role demotion, and user deletion are all blocked.
    const demoteViaPlugin = await rawRest(page, 'POST', '/wp-mem/v1/roles/members/1', { role: 'editor' });
    expect(demoteViaPlugin.status()).toBe(409);

    const demoteViaCore = await rawRest(page, 'POST', '/wp/v2/users/1', { roles: ['subscriber'] });
    expect(demoteViaCore.status()).toBe(409);

    const deleteViaCore = await rawRest(page, 'DELETE', '/wp/v2/users/1', { force: true, reassign: 2 });
    expect(deleteViaCore.status()).toBe(403);

    // Promote editor (user 2) to Administrator -> owner count rises to 2 and last-owner warning clears.
    const editorCard = page.locator('[data-wm-member-id="2"]');
    await editorCard.getByLabel('Role for editor').selectOption('administrator');
    await editorCard.getByRole('button', { name: 'Save role' }).click();
    await expect(page.locator('[data-wm-section="member-roles"]')).toContainText('Workspace owners on this site: 2');
    await expect(adminCard).not.toContainText('Last workspace owner');

    // Demote user 2 back to Editor -> owner count returns to 1 and last-owner guard re-engages.
    await editorCard.getByLabel('Role for editor').selectOption('editor');
    await editorCard.getByRole('button', { name: 'Save role' }).click();
    await page.reload();
    await expect(page.locator('#wm-sidebar')).toBeVisible();
    await expect(page.locator('[data-wm-section="member-roles"]')).toContainText('Workspace owners on this site: 1');
    await expect(page.locator('[data-wm-member-id="1"]')).toContainText('Last workspace owner');
});

test('#356 enforces connected user permissions through WordPress Abilities REST discovery and execution', async ({
    page,
    site,
}) => {
    // Discover abilities through WordPress Abilities REST.
    const discovered = [];
    for (let pageNum = 1; pageNum <= 10; pageNum++) {
        const res = await rawRest(page, 'GET', '/wp-abilities/v1/abilities', {
            category: 'wp-mem',
            per_page: '100',
            page: String(pageNum),
        });
        expect(res.status()).toBe(200);
        const batch = await res.json();
        discovered.push(...batch.map((item) => item.name));
        const totalPages = Number(res.headers()['x-wp-totalpages'] || 1);
        if (pageNum >= totalPages) break;
    }
    expect(discovered).toContain('wp-mem/get-role-capabilities');
    expect(discovered).toContain('wp-mem/list-member-roles');
    expect(discovered).toContain('wp-mem/change-member-role');

    // Admin updates reader to custom role page_writer via Abilities REST and sees it persisted in UI.
    const updated = await site.post(abilityRoute('change-member-role'), {
        input: { userId: 3, role: 'page_writer' },
    });
    expect(updated.changed).toBe(true);
    expect(updated.member.primaryRole).toBe('page_writer');
    expect(updated.member.capabilities.createPages).toBe(true);
    expect(updated.member.capabilities.publishPages).toBe(false);

    await site.open(page, 'roles');
    await expect(page.locator('[data-wm-member-id="3"]')).toContainText('Page writer');

    // Connected ordinary member can inspect own capabilities but is denied member listing and role changes.
    const reader = await site.login('reader');
    const readerCaps = await rawRest(reader, 'GET', abilityRoute('get-role-capabilities'));
    expect(readerCaps.status()).toBe(200);
    const readerData = await readerCaps.json();
    expect(readerData.user.primaryRole).toBe('page_writer');
    expect(readerData.user.capabilities.createPages).toBe(true);
    expect(readerData.user.isOwner).toBe(false);
    expect(readerData.members).toBeUndefined();

    const deniedList = await rawRest(reader, 'GET', abilityRoute('list-member-roles'));
    expect(deniedList.status()).toBe(403);

    const deniedChange = await rawRest(reader, 'POST', abilityRoute('change-member-role'), {
        input: { userId: 3, role: 'administrator' },
    });
    expect(deniedChange.status()).toBe(403);

    // Confirm role stayed page_writer.
    const afterList = await site.api('GET', abilityRoute('list-member-roles'));
    const readerAfter = afterList.members.find((m) => m.id === 3);
    expect(readerAfter.primaryRole).toBe('page_writer');
});
