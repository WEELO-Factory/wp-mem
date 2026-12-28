import { execFileSync } from 'node:child_process';
import { test, expect, openAndFocusDialog } from './fixtures.mjs';

function paragraphBlock(text) {
    return `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
}

function runWpPhp(server, code, args = []) {
    const wrapped = `
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/';
        require 'wordpress/wp-load.php';
        ${code}
    `;
    return execFileSync('php', ['-d', 'sendmail_path=/usr/bin/false', '-r', wrapped, ...args], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: server.state },
        encoding: 'utf8',
    }).trim();
}

async function fetchRest(page, path, method = 'GET') {
    const [route, query] = path.split('?');
    const params = new URLSearchParams({ rest_route: route });
    if (query) {
        for (const [key, value] of new URLSearchParams(query)) {
            params.set(key, value);
        }
    }
    const nonceRes = await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce');
    const headers = nonceRes.ok() ? { 'X-WP-Nonce': (await nonceRes.text()).trim() } : {};
    const res = await page.request.fetch('/?' + params.toString(), { method, headers });
    const text = await res.text();
    let json = null;
    try {
        json = text ? JSON.parse(text) : null;
    } catch {
        json = null;
    }
    return {
        status: res.status(),
        total: Number(res.headers()['x-wp-total'] ?? NaN),
        totalPages: Number(res.headers()['x-wp-totalpages'] ?? NaN),
        json,
        text,
    };
}

test('#65 former editors lose private note access in workspace UI and comments REST after downgrade or revocation (#555)', async ({
    page,
    site,
    server,
}) => {
    const publicPageId = await site.createPage(
        'Public Editorial Brief 555',
        paragraphBlock('Public briefing copy for editorial note authorization.'),
        { comment_status: 'open' }
    );
    const internalPageId = Number(
        runWpPhp(
            server,
            `
            wp_set_current_user(1);
            $id = wp_insert_post([
                'post_type' => 'page',
                'post_status' => 'private',
                'post_title' => 'Internal Editorial Brief 555',
                'post_content' => '<!-- wp:paragraph --><p>Internal briefing copy.</p><!-- /wp:paragraph -->',
                'post_author' => 1,
                'comment_status' => 'open',
                'meta_input' => ['_wp_mem_audience' => 'internal'],
            ]);
            echo $id;
            `
        )
    );
    expect(internalPageId).toBeGreaterThan(0);

    // Grant Subscriber (reader) edit access on both pages.
    const pubGrantRes = await site.post(`/wp-mem/v1/sharing/pages/${publicPageId}/grants`, {
        email: 'reader@example.test',
        level: 'edit',
    });
    const pubGrantId = pubGrantRes.grants.find((g) => g.email === 'reader@example.test')?.id;
    const intGrantRes = await site.post(`/wp-mem/v1/sharing/pages/${internalPageId}/grants`, {
        email: 'reader@example.test',
        level: 'edit',
    });
    const intGrantId = intGrantRes.grants.find((g) => g.email === 'reader@example.test')?.id;
    expect(pubGrantId).toBeTruthy();
    expect(intGrantId).toBeTruthy();

    // Sign in as reader and create a private editorial note on each page through the workspace UI/API.
    const reader = await site.login('reader');
    await site.open(reader, `read/${publicPageId}`);

    const pubDiscuss = await openAndFocusDialog(
        reader,
        () => reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click(),
        { name: 'Discuss' }
    );
    await pubDiscuss.getByRole('tab', { name: 'Private notes' }).click();
    await pubDiscuss.getByRole('textbox', { name: 'Add note' }).fill('Former editor private note public 555');
    await pubDiscuss.getByRole('button', { name: 'Add note' }).click();
    await expect(pubDiscuss).toContainText('Former editor private note public 555');

    // Also create a note on the internal page via wp-mem REST as reader while granted edit.
    const readerNonce = await (await reader.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
    const intNoteCreate = await reader.request.post(
        `/?rest_route=/wp-mem/v1/sharing/pages/${internalPageId}/notes`,
        {
            headers: { 'X-WP-Nonce': readerNonce.trim() },
            data: { content: 'Former editor private note internal 555' },
        }
    );
    expect(intNoteCreate.status()).toBe(200);
    const intNoteJson = await intNoteCreate.json();

    const pubNoteId = Number(
        runWpPhp(
            server,
            `
            wp_set_current_user(1);
            $notes = get_comments(['post_id' => (int) $argv[1], 'type' => 'note', 'status' => ['hold', 'approve'], 'fields' => 'ids']);
            echo (int) ($notes[0] ?? 0);
            `,
            [String(publicPageId)]
        )
    );
    const intNoteId = Number(String(intNoteJson.noteId || '').replace(/^note_core_/, ''));
    expect(pubNoteId).toBeGreaterThan(0);
    expect(intNoteId).toBeGreaterThan(0);

    // Active editor (Admin) can read both notes through /wp/v2/comments/{id}.
    const adminPubNote = await fetchRest(page, `/wp/v2/comments/${pubNoteId}`);
    expect(adminPubNote.status).toBe(200);
    expect(adminPubNote.text).toContain('Former editor private note public 555');
    const adminIntNote = await fetchRest(page, `/wp/v2/comments/${intNoteId}`);
    expect(adminIntNote.status).toBe(200);
    expect(adminIntNote.text).toContain('Former editor private note internal 555');

    // Downgrade reader from edit to view on both pages.
    await site.api('PATCH', `/wp-mem/v1/sharing/pages/${publicPageId}/grants/${pubGrantId}`, { level: 'view' });
    await site.api('PATCH', `/wp-mem/v1/sharing/pages/${internalPageId}/grants/${intGrantId}`, { level: 'view' });

    // Workspace Discuss dialog no longer shows private notes to the downgraded reader.
    await site.open(reader, `read/${publicPageId}`);
    const readerDiscussAfter = await openAndFocusDialog(
        reader,
        () => reader.locator('#wm-page-actions').getByRole('button', { name: /^Discuss/ }).click(),
        { name: 'Discuss' }
    );
    await expect(readerDiscussAfter.getByRole('tab', { name: 'Private notes' })).toHaveCount(0);
    await expect(readerDiscussAfter).not.toContainText('Former editor private note public 555');

    // Direct /wp/v2/comments/{noteId} requests now return 403 for the downgraded former editor.
    for (const [noteId, secret] of [
        [pubNoteId, 'Former editor private note public 555'],
        [intNoteId, 'Former editor private note internal 555'],
    ]) {
        const res = await fetchRest(reader, `/wp/v2/comments/${noteId}`);
        expect(res.status).toBe(403);
        expect(res.text).not.toContain(secret);
    }

    // Revoke grants completely and verify direct /wp/v2/comments/{noteId} still returns 403.
    await site.api('DELETE', `/wp-mem/v1/sharing/pages/${publicPageId}/grants/${pubGrantId}`);
    await site.api('DELETE', `/wp-mem/v1/sharing/pages/${internalPageId}/grants/${intGrantId}`);
    for (const noteId of [pubNoteId, intNoteId]) {
        const res = await fetchRest(reader, `/wp/v2/comments/${noteId}`);
        expect(res.status).toBe(403);
    }

    // Active editor (Admin) still retains access to both notes.
    expect((await fetchRest(page, `/wp/v2/comments/${pubNoteId}`)).status).toBe(200);
    expect((await fetchRest(page, `/wp/v2/comments/${intNoteId}`)).status).toBe(200);
});

test('#40 logged-in users only see and count authorized record comments in Recent Comments and comments REST (#556, #557)', async ({
    page,
    site,
    server,
}) => {
    // Create a public page that renders core's Latest Comments block (uses get_comments for published posts).
    const recentCommentsPageId = await site.createPage(
        'Community Recent Comments 556',
        `${paragraphBlock('Public comments showcase.')}\n<!-- wp:latest-comments {"commentsToShow":10,"displayExcerpt":true} /-->`,
        { comment_status: 'open' }
    );

    // Seed a public comment plus a private database with a published record and approved comment.
    const seeded = JSON.parse(
        runWpPhp(
            server,
            `
            wp_set_current_user(1);
            $pub_page = (int) $argv[1];
            $pub_cid = (int) wp_insert_comment([
                'comment_post_ID' => $pub_page,
                'user_id' => 1,
                'comment_author' => 'Admin',
                'comment_content' => 'Public welcome comment 556',
                'comment_approved' => 1,
            ]);
            $priv_db = (int) wp_insert_post([
                'post_type' => 'wp_mem_db',
                'post_status' => 'private',
                'post_title' => 'Private Deals DB 556',
                'post_author' => 1,
            ]);
            $priv_rec = (int) wp_insert_post([
                'post_type' => 'wp_mem_record',
                'post_status' => 'publish',
                'post_title' => 'Target Acme 556',
                'post_author' => 1,
                'comment_status' => 'open',
                'meta_input' => ['_wp_mem_db' => $priv_db],
            ]);
            $rec_cid = (int) wp_insert_comment([
                'comment_post_ID' => $priv_rec,
                'user_id' => 1,
                'comment_author' => 'Admin',
                'comment_content' => 'Secret acquisition terms 556',
                'comment_approved' => 1,
            ]);
            echo json_encode([
                'pubUrl' => get_permalink($pub_page),
                'pubCid' => $pub_cid,
                'privDb' => $priv_db,
                'privRec' => $priv_rec,
                'recCid' => $rec_cid,
            ]);
            `,
            [String(recentCommentsPageId)]
        )
    );

    const pubPath = `/?page_id=${recentCommentsPageId}`;

    // Anonymous guest baseline on frontend page and /wp/v2/comments.
    const visitor = await site.visitor();
    await visitor.goto(pubPath);
    await expect(visitor.locator('.wp-block-latest-comments')).toContainText('Public welcome comment 556');
    await expect(visitor.locator('body')).not.toContainText('Secret acquisition terms 556');
    await expect(visitor.locator('body')).not.toContainText('Target Acme 556');
    const guestRest = await fetchRest(visitor, '/wp/v2/comments');
    expect(guestRest.status).toBe(200);

    // Signed-in Subscriber without access to the private database.
    const reader = await site.login('reader');
    await reader.goto(pubPath);
    await expect(reader.locator('.wp-block-latest-comments')).toContainText('Public welcome comment 556');
    await expect(reader.locator('body')).not.toContainText('Secret acquisition terms 556');
    await expect(reader.locator('body')).not.toContainText('Target Acme 556');

    const readerRest = await fetchRest(reader, '/wp/v2/comments');
    expect(readerRest.status).toBe(200);
    const readerIds = readerRest.json.map((c) => c.id);
    expect(readerIds).toContain(seeded.pubCid);
    expect(readerIds).not.toContain(seeded.recCid);
    expect(readerRest.total).toBe(guestRest.total);

    const readerHead = await fetchRest(reader, '/wp/v2/comments', 'HEAD');
    expect(readerHead.status).toBe(200);
    expect(readerHead.total).toBe(guestRest.total);

    // Grant Subscriber view access on the private database: record comment now appears and increments X-WP-Total by 1.
    const grantRes = await site.post(`/wp-mem/v1/sharing/pages/${seeded.privDb}/grants`, {
        email: 'reader@example.test',
        level: 'view',
    });
    const grantId = grantRes.grants.find((g) => g.email === 'reader@example.test')?.id;
    expect(grantId).toBeTruthy();

    await reader.reload();
    await expect(reader.locator('.wp-block-latest-comments')).toContainText('Secret acquisition terms 556');
    const grantedRest = await fetchRest(reader, '/wp/v2/comments');
    expect(grantedRest.status).toBe(200);
    expect(grantedRest.json.map((c) => c.id)).toContain(seeded.recCid);
    expect(grantedRest.total).toBe(guestRest.total + 1);

    // Revoke the database grant: record comment and count immediately disappear again.
    await site.api('DELETE', `/wp-mem/v1/sharing/pages/${seeded.privDb}/grants/${grantId}`);
    await reader.reload();
    await expect(reader.locator('body')).not.toContainText('Secret acquisition terms 556');
    const revokedRest = await fetchRest(reader, '/wp/v2/comments');
    expect(revokedRest.status).toBe(200);
    expect(revokedRest.json.map((c) => c.id)).not.toContain(seeded.recCid);
    expect(revokedRest.total).toBe(guestRest.total);

    // Admin still sees both comments and the higher total.
    const adminRest = await fetchRest(page, '/wp/v2/comments');
    expect(adminRest.status).toBe(200);
    expect(adminRest.json.map((c) => c.id)).toContain(seeded.recCid);
    expect(adminRest.total).toBeGreaterThanOrEqual(guestRest.total + 1);
});
