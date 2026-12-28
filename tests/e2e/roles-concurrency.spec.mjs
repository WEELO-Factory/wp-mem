import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { createInterface } from 'node:readline';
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

// Start a second independent PHP server process sharing the exact same SQLite
// state directory so two browser/API requests genuinely overlap across OS processes.
async function startPeerServer(state) {
    const root = process.env.WP_MEM_E2E_ROOT;
    const php = spawn('php', ['-d', 'sendmail_path=/usr/bin/false', '-S', '127.0.0.1:0', '-t', 'wordpress'], {
        cwd: root,
        env: { ...process.env, WP_MEM_E2E_STATE: state },
        stdio: ['ignore', 'ignore', 'pipe'],
    });
    const closed = once(php, 'close');
    const log = [];
    const lines = createInterface({ input: php.stderr });
    lines.on('line', (line) => log.push(line));
    const [banner] = await Promise.race([once(lines, 'line'), closed]);
    const url = String(banner).match(/http:\/\/127\.0\.0\.1:\d+/)?.[0];
    if (!url) {
        php.kill();
        await closed;
        throw new Error('Peer PHP server failed to start: ' + log.join('\n'));
    }
    return {
        url,
        async stop() {
            php.kill();
            await closed;
        },
    };
}

async function loginOnUrl(browser, url, username) {
    const context = await browser.newContext({ baseURL: url });
    const response = await context.request.post('/wp-login.php', {
        form: { log: username, pwd: process.env.WP_MEM_E2E_PASSWORD },
        maxRedirects: 0,
    });
    expect(response.status(), 'WordPress login for ' + username + ' on ' + url).toBe(302);
    const page = await context.newPage();
    return { context, page };
}

function setRaceBarrier(state, config) {
    const file = join(state, 'role-race-barrier.json');
    if (config) writeFileSync(file, JSON.stringify(config));
    else rmSync(file, { force: true });
}

test('#553 concurrent owner demotions in the workspace UI preserve one owner and report the conflict', async ({
    browser,
    page,
    site,
    server,
}) => {
    // Promote user 2 (editor) so the site has exactly two owners: admin (1) and editor (2).
    const promoted = await site.post('/wp-mem/v1/roles/members/2', { role: 'administrator' });
    expect(promoted.ownerCount).toBe(2);

    const peer = await startPeerServer(server.state);
    let peerSession;
    try {
        peerSession = await loginOnUrl(browser, peer.url, 'editor');

        // Open Roles & access on both independent PHP server processes.
        await site.open(page, 'roles');
        await expect(page.locator('[data-wm-section="member-roles"]')).toContainText('Workspace owners on this site: 2');

        await peerSession.page.goto('/wp-admin/admin.php?page=wp-mem#/roles');
        await expect(peerSession.page.locator('#wm-sidebar')).toBeVisible();
        await expect(peerSession.page.locator('[data-wm-section="member-roles"]')).toContainText(
            'Workspace owners on this site: 2'
        );

        // Select Editor on owner 1 in page A and on owner 2 in page B.
        const cardA = page.locator('[data-wm-member-id="1"]');
        const cardB = peerSession.page.locator('[data-wm-member-id="2"]');
        await cardA.getByLabel('Role for admin').selectOption('editor');
        await cardB.getByLabel('Role for editor').selectOption('editor');

        // Enable deterministic write-window hold so both PHP server processes overlap.
        setRaceBarrier(server.state, { targets: [1, 2], holdMs: 250 });

        const [resA, resB] = await Promise.all([
            Promise.all([
                page.waitForResponse(
                    (res) =>
                        decodeURIComponent(res.url()).includes('/roles/members/1') && res.request().method() === 'POST'
                ),
                cardA.getByRole('button', { name: 'Save role' }).click(),
            ]).then(([res]) => res),
            Promise.all([
                peerSession.page.waitForResponse(
                    (res) =>
                        decodeURIComponent(res.url()).includes('/roles/members/2') && res.request().method() === 'POST'
                ),
                cardB.getByRole('button', { name: 'Save role' }).click(),
            ]).then(([res]) => res),
        ]);
        setRaceBarrier(server.state, null);

        const statuses = [resA.status(), resB.status()].sort((a, b) => a - b);
        expect(statuses).toEqual([200, 409]);

        // The rejected browser displays the last-owner conflict notice; the winner shows the update notice.
        const loserPage = resA.status() === 409 ? page : peerSession.page;
        const loserCardId = resA.status() === 409 ? 1 : 2;
        const winnerPage = resA.status() === 200 ? page : peerSession.page;

        await expect(loserPage.locator(`[data-wm-member-id="${loserCardId}"] .components-notice.is-error`)).toContainText(
            'This site must keep at least one workspace owner'
        );
        await expect(winnerPage.locator('.wm-notifications')).toContainText('to Editor');

        // Reload as the surviving owner and verify exactly 1 owner remains with role repair intact.
        await loserPage.reload();
        await expect(loserPage.locator('#wm-sidebar')).toBeVisible();
        await expect(loserPage.locator('[data-wm-section="member-roles"]')).toContainText(
            'Workspace owners on this site: 1'
        );
        const survivingCard = loserPage.locator(`[data-wm-member-id="${loserCardId}"]`);
        await expect(survivingCard).toContainText('Last workspace owner');
        await expect(survivingCard.getByRole('button', { name: 'Save role' })).toBeDisabled();

        const listed = await rawRest(loserPage, 'GET', abilityRoute('list-member-roles'));
        expect(listed.status()).toBe(200);
        const listedData = await listed.json();
        expect(listedData.ownerCount).toBe(1);
    } finally {
        setRaceBarrier(server.state, null);
        if (peerSession) await peerSession.context.close();
        await peer.stop();
    }
});

test('#553 concurrent Abilities REST and core /wp/v2/users owner demotions preserve one owner and enforce permissions', async ({
    browser,
    page,
    site,
    server,
}) => {
    // Promote user 2 to administrator and create a delegated user_manager (non-owner promoter).
    const promoted = await site.post('/wp-mem/v1/roles/members/2', { role: 'administrator' });
    expect(promoted.ownerCount).toBe(2);

    const seedScript = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REQUEST_URI'] = '/';
        require getcwd() . '/wordpress/wp-load.php';
        add_role('user_manager_553', 'User Manager 553', [
            'read' => true,
            'list_users' => true,
            'promote_users' => true,
            'edit_users' => true,
        ]);
        $uid = wp_insert_user([
            'user_login'   => 'manager553',
            'display_name' => 'Manager 553',
            'user_email'   => 'manager553@example.test',
            'user_pass'    => getenv('WP_MEM_E2E_PASSWORD'),
            'role'         => 'user_manager_553',
        ]);
        if (is_wp_error($uid)) { fwrite(STDERR, $uid->get_error_message()); exit(1); }
        echo json_encode(['managerId' => $uid]);
    `;
    const seeded = JSON.parse(
        execFileSync('php', ['-r', seedScript], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
            encoding: 'utf8',
        })
    );
    expect(seeded.managerId).toBeGreaterThan(0);

    const peer = await startPeerServer(server.state);
    let managerSession;
    let readerSession;
    try {
        managerSession = await loginOnUrl(browser, peer.url, 'manager553');
        readerSession = await loginOnUrl(browser, peer.url, 'reader');

        // Pre-fetch nonces so the concurrent POSTs fire simultaneously without nonce-fetch skew.
        const [adminNonce, managerNonce, readerNonce] = await Promise.all([
            restNonce(page),
            restNonce(managerSession.page),
            restNonce(readerSession.page),
        ]);

        setRaceBarrier(server.state, { targets: [1, 2], holdMs: 250 });

        const [abilityRes, coreRestRes, readerPluginRes, readerCoreRes] = await Promise.all([
            page.context().request.fetch('/', {
                method: 'POST',
                headers: { 'X-WP-Nonce': adminNonce },
                params: { rest_route: abilityRoute('change-member-role') },
                data: { input: { userId: 1, role: 'editor' } },
            }),
            managerSession.context.request.fetch('/', {
                method: 'POST',
                headers: { 'X-WP-Nonce': managerNonce },
                params: { rest_route: '/wp/v2/users/2' },
                data: { roles: ['editor'] },
            }),
            readerSession.context.request.fetch('/', {
                method: 'POST',
                headers: { 'X-WP-Nonce': readerNonce },
                params: { rest_route: '/wp-mem/v1/roles/members/1' },
                data: { role: 'subscriber' },
            }),
            readerSession.context.request.fetch('/', {
                method: 'POST',
                headers: { 'X-WP-Nonce': readerNonce },
                params: { rest_route: '/wp/v2/users/1' },
                data: { roles: ['subscriber'] },
            }),
        ]);
        setRaceBarrier(server.state, null);

        // Unauthorized ordinary member is denied on both endpoints.
        expect(readerPluginRes.status()).toBe(403);
        expect(readerCoreRes.status()).toBe(403);

        // Exactly one owner demotion succeeds and the competing one is rejected with 409 wp_mem_last_owner.
        const ownerStatuses = [abilityRes.status(), coreRestRes.status()].sort((a, b) => a - b);
        expect(ownerStatuses).toEqual([200, 409]);

        const rejectedRes = abilityRes.status() === 409 ? abilityRes : coreRestRes;
        const rejectedBody = await rejectedRes.json();
        expect(rejectedBody.code).toBe('wp_mem_last_owner');

        // Confirm via surviving owner's UI and list-member-roles that exactly 1 owner remains.
        const survivorLogin = abilityRes.status() === 409 ? 'admin' : 'editor';
        const survivorPage = await site.login(survivorLogin);
        await site.open(survivorPage, 'roles');
        await expect(survivorPage.locator('[data-wm-section="member-roles"]')).toContainText(
            'Workspace owners on this site: 1'
        );
        await expect(survivorPage.locator('[data-wm-section="member-roles"]')).toContainText('Last workspace owner');
    } finally {
        setRaceBarrier(server.state, null);
        if (managerSession) await managerSession.context.close();
        if (readerSession) await readerSession.context.close();
        await peer.stop();
    }
});

test('#553 concurrent demotions succeed when a third owner remains and protect the surviving owner', async ({
    browser,
    site,
    server,
}) => {
    // Set up 3 workspace owners: admin (1), editor (2), and owner3.
    const promoted = await site.post('/wp-mem/v1/roles/members/2', { role: 'administrator' });
    expect(promoted.ownerCount).toBe(2);

    const seedScript = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REQUEST_URI'] = '/';
        require getcwd() . '/wordpress/wp-load.php';
        $uid = wp_insert_user([
            'user_login'   => 'owner3_553',
            'display_name' => 'Owner Three 553',
            'user_email'   => 'owner3_553@example.test',
            'user_pass'    => getenv('WP_MEM_E2E_PASSWORD'),
            'role'         => 'administrator',
        ]);
        if (is_wp_error($uid)) { fwrite(STDERR, $uid->get_error_message()); exit(1); }
        echo json_encode(['owner3Id' => $uid]);
    `;
    const seeded = JSON.parse(
        execFileSync('php', ['-r', seedScript], {
            cwd: process.env.WP_MEM_E2E_ROOT,
            env: { ...process.env, WP_MEM_E2E_STATE: server.state },
            encoding: 'utf8',
        })
    );
    expect(seeded.owner3Id).toBeGreaterThan(0);

    const peer = await startPeerServer(server.state);
    let peerSession;
    try {
        const owner3Page = await site.login('owner3_553');
        peerSession = await loginOnUrl(browser, peer.url, 'owner3_553');

        const [nonceA, nonceB] = await Promise.all([restNonce(owner3Page), restNonce(peerSession.page)]);
        setRaceBarrier(server.state, { targets: [1, 2], holdMs: 200 });

        const [demote1, demote2] = await Promise.all([
            owner3Page.context().request.fetch('/', {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonceA },
                params: { rest_route: '/wp-mem/v1/roles/members/1' },
                data: { role: 'editor' },
            }),
            peerSession.context.request.fetch('/', {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonceB },
                params: { rest_route: '/wp-mem/v1/roles/members/2' },
                data: { role: 'editor' },
            }),
        ]);
        setRaceBarrier(server.state, null);

        // Both concurrent demotions succeed because owner3 remains an effective owner.
        expect(demote1.status()).toBe(200);
        expect(demote2.status()).toBe(200);

        // Owner3 is now protected as the sole remaining workspace owner in the UI and via REST.
        await site.open(owner3Page, 'roles');
        await expect(owner3Page.locator('[data-wm-section="member-roles"]')).toContainText(
            'Workspace owners on this site: 1'
        );
        const owner3Card = owner3Page.locator(`[data-wm-member-id="${seeded.owner3Id}"]`);
        await expect(owner3Card).toContainText('Last workspace owner');
        await expect(owner3Card.getByRole('button', { name: 'Save role' })).toBeDisabled();

        const blockedSelf = await rawRest(owner3Page, 'POST', `/wp-mem/v1/roles/members/${seeded.owner3Id}`, {
            role: 'editor',
        });
        expect(blockedSelf.status()).toBe(409);
    } finally {
        setRaceBarrier(server.state, null);
        if (peerSession) await peerSession.context.close();
        await peer.stop();
    }
});
