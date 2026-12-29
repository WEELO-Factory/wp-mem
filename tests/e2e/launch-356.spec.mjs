import { execFileSync } from 'node:child_process';
import { test, expect, openAccountMenu } from './fixtures.mjs';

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
    await (await openAccountMenu(page)).getByRole('menuitem', { name: 'Roles & access', exact: true }).click();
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

    await test.step('Demote reader back to Subscriber: Editor access is withdrawn while the page grant stays intact.', async () => {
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

    let editorCard;
    await test.step('Promote editor (user 2) to Administrator -> owner count rises to 2 and last-owner warning clears.', async () => {
        editorCard = page.locator('[data-wm-member-id="2"]');
        await editorCard.getByLabel('Role for editor').selectOption('administrator');
        await editorCard.getByRole('button', { name: 'Save role' }).click();
        await expect(page.locator('[data-wm-section="member-roles"]')).toContainText('Workspace owners on this site: 2');
        await expect(adminCard).not.toContainText('Last workspace owner');

    });
    await test.step('Demote user 2 back to Editor -> owner count returns to 1 and last-owner guard re-engages.', async () => {
        await editorCard.getByLabel('Role for editor').selectOption('editor');
        await editorCard.getByRole('button', { name: 'Save role' }).click();
        await page.reload();
        await expect(page.locator('#wm-sidebar')).toBeVisible();
        await expect(page.locator('[data-wm-section="member-roles"]')).toContainText('Workspace owners on this site: 1');
        await expect(page.locator('[data-wm-member-id="1"]')).toContainText('Last workspace owner');
    });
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

    let reader;
    await test.step('Connected ordinary member can inspect own capabilities but is denied member listing and role changes.', async () => {
        reader = await site.login('reader');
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
});

test('#356 finds and manages a member beyond 50 accounts with DataViews server paging and labels page-only guests accurately', async ({
    page,
    site,
    server,
}) => {
    const seedScript = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REQUEST_URI'] = '/';
        require getcwd() . '/wordpress/wp-load.php';
        $pass = getenv('WP_MEM_E2E_PASSWORD');
        $late_id = 0;
        for ($i = 1; $i <= 54; $i++) {
            $pad = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $login = 'member50_' . $pad;
            $uid = wp_insert_user([
                'user_login'   => $login,
                'display_name' => 'Roster Member ' . $pad,
                'user_email'   => $login . '@example.test',
                'user_pass'    => $pass,
                'role'         => 'subscriber',
            ]);
            if (is_wp_error($uid)) { fwrite(STDERR, $uid->get_error_message()); exit(1); }
            if ($i === 54) { $late_id = $uid; }
        }
        $guest_id = wp_insert_user([
            'user_login'   => 'pageguest356',
            'display_name' => 'Page Guest 356',
            'user_email'   => 'pageguest356@example.test',
            'user_pass'    => $pass,
            'role'         => 'subscriber',
        ]);
        if (is_wp_error($guest_id)) { fwrite(STDERR, $guest_id->get_error_message()); exit(1); }
        update_user_option($guest_id, WP_MEM_GUEST_ACCOUNT_OPTION, 1, false);
        echo json_encode(['lateId' => $late_id, 'guestId' => $guest_id]);
    `;
    const seeded = JSON.parse(
        execFileSync('php', ['-r', seedScript], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
            encoding: 'utf8',
        })
    );

    let memberSection;
    await test.step('Open Roles as administrator with >50 accounts; verify server-side pagination and search beyond first 50.', async () => {
        await site.open(page, 'roles');
        memberSection = page.locator('[data-wm-section="member-roles"]');
        await expect(memberSection).toBeVisible();
        await expect(memberSection.locator(`[data-wm-member-id="${seeded.lateId}"]`)).toHaveCount(0);

        // DataViews pagination advances to page 2 from the server.
        const nextPageBtn = memberSection.getByRole('button', { name: /Next page|Next/i });
        await expect(nextPageBtn).toBeVisible();
        await nextPageBtn.click();
        await expect(memberSection.locator('[data-wm-member-id="1"]')).toHaveCount(0);

    });
    let lateCard;
    await test.step('Server-side search locates member #54 outside the first 50 and matches REST + Abilities results.', async () => {
        const searchInput = memberSection.getByRole('searchbox', { name: /Filter members/i });
        await searchInput.fill('member50_054');
        lateCard = memberSection.locator(`[data-wm-member-id="${seeded.lateId}"]`);
        await expect(lateCard).toBeVisible();
        await expect(lateCard).toContainText('Roster Member 054');
        await expect(lateCard).toContainText('Member · Subscriber');

        const restMatch = await site.api('GET', abilityRoute('list-member-roles'), { 'input[search]': 'member50_054' });
        expect(restMatch.total).toBe(1);
        expect(restMatch.members[0].id).toBe(seeded.lateId);

    });
    await test.step('Promote and demote member #54 through the UI and compare with Abilities REST after each change.', async () => {
        await lateCard.getByLabel('Role for Roster Member 054').selectOption('editor');
        await lateCard.getByRole('button', { name: 'Save role' }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Updated Roster Member 054 to Editor');
        await expect(lateCard).toContainText('Member · Editor');

        const afterPromote = await site.api('GET', abilityRoute('list-member-roles'), { 'input[search]': 'member50_054' });
        expect(afterPromote.members[0].primaryRole).toBe('editor');

        await lateCard.getByLabel('Role for Roster Member 054').selectOption('subscriber');
        await lateCard.getByRole('button', { name: 'Save role' }).click();
        await expect(page.locator('.wm-notifications')).toContainText('Updated Roster Member 054 to Subscriber');
        await expect(lateCard).toContainText('Member · Subscriber');

        const afterDemote = await site.api('GET', abilityRoute('list-member-roles'), { 'input[search]': 'member50_054' });
        expect(afterDemote.members[0].primaryRole).toBe('subscriber');

    });
    await test.step('Repeat as non-owner: denied member list & role updates.', async () => {
        const lateSession = await site.login('member50_054');
        await site.open(lateSession, 'roles');
        await expect(lateSession.locator('[data-wm-section="my-role"]')).toContainText('Member (Subscriber)');
        await expect(lateSession.locator('[data-wm-section="member-roles"]')).toHaveCount(0);
        expect((await rawRest(lateSession, 'GET', abilityRoute('list-member-roles'), { 'input[search]': 'member50_054' })).status()).toBe(403);
        expect((await rawRest(lateSession, 'POST', abilityRoute('change-member-role'), { input: { userId: seeded.lateId, role: 'editor' } })).status()).toBe(403);

    });
    await test.step('Compare page-only guest vs ordinary subscriber (both hold core Subscriber role).', async () => {
        const guestSession = await site.login('pageguest356');
        await site.open(guestSession, 'roles');
        const guestMyRole = guestSession.locator('[data-wm-section="my-role"]');
        await expect(guestMyRole).toHaveAttribute('data-wm-tier', 'guest');
        await expect(guestMyRole).toContainText('Guest (Subscriber)');
        await expect(guestMyRole).toContainText(/Page-only guest/i);
        await expect(guestSession.locator('[data-wm-section="member-roles"]')).toHaveCount(0);

        const guestMeRes = await rawRest(guestSession, 'GET', abilityRoute('get-role-capabilities'));
        expect(guestMeRes.status()).toBe(200);
        const guestMeData = await guestMeRes.json();
        expect(guestMeData.user).toMatchObject({ tier: 'guest', tierLabel: 'Guest', isGuest: true, isOwner: false, primaryRole: 'subscriber' });
        expect((await rawRest(guestSession, 'GET', abilityRoute('list-member-roles'))).status()).toBe(403);

        const readerSession = await site.login('reader');
        await site.open(readerSession, 'roles');
        const readerMyRole = readerSession.locator('[data-wm-section="my-role"]');
        await expect(readerMyRole).toHaveAttribute('data-wm-tier', 'member');
        await expect(readerMyRole).toContainText('Member (Subscriber)');
        await expect(readerMyRole).not.toContainText(/Page-only guest/i);
    });
});
