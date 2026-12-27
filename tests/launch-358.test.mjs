import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import {
    accountScopeLabel,
    groupInventoryItems,
    guestSummaryLine,
    itemRoute,
    levelLabel,
    objectTypeLabel,
    revokeActionLabel,
    revokeAllNotice,
    sourceLabel,
    stateLabel,
} from '../src/admin/guests.mjs';

const phpFile = fileURLToPath(new URL('../includes/guests.php', import.meta.url));

function runPhp(code, payload = {}) {
    const out = execFileSync(
        'php',
        [
            '-r',
            `define('ABSPATH', dirname($argv[1]) . '/'); require $argv[1]; $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR); ${code}`,
            phpFile,
        ],
        { input: JSON.stringify(payload), encoding: 'utf8' }
    );
    return JSON.parse(out);
}

const NOW = 1_760_000_000;

test('#358 separates delegated sharing from guest management on each page', () => {
    const managed = runPhp(`
        function wp_mem_resharing_can_manage_policy() {}
        function wp_mem_sharing_can($page, $level, $user) {
            return $level === 'share' || ($level === 'manage_sharing' && $page === 11 && $user === 8);
        }
        echo json_encode([wp_mem_guests_can_manage_page(11, 8), wp_mem_guests_can_manage_page(12, 8),
            wp_mem_guests_can_manage_page(11, 7), wp_mem_guests_can_manage_page(11, 0)]);
    `);
    assert.deepEqual(managed, [true, false, false, false]);
});

test('#358 aggregates mixed sources, deduplicates accepted invites, handles expiry and strips secrets', () => {
    const pages = [
        {
            id: 10,
            title: 'Client Proposal',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [
                {
                    id: 'inv_accepted',
                    page_id: 10,
                    email: 'reader@example.test',
                    token_hash: 'secret_hash_accepted_never_expose',
                    level: 'view',
                    created_at: NOW - 500,
                    expires_at: NOW + 86400,
                    status: 'accepted',
                    accepted_by: 3,
                    accepted_at: NOW - 400,
                    revoked_at: 0,
                },
                {
                    id: 'inv_expired',
                    page_id: 10,
                    email: 'expired@example.test',
                    token_hash: 'secret_hash_expired_never_expose',
                    level: 'comment',
                    created_at: NOW - 900,
                    expires_at: NOW - 10,
                    status: 'pending',
                    accepted_by: 0,
                    accepted_at: 0,
                    revoked_at: 0,
                },
            ],
            grants: [
                {
                    id: 'grt_from_invite',
                    page_id: 10,
                    user_id: 3,
                    email: 'reader@example.test',
                    level: 'view',
                    source: 'invite',
                    invite_id: 'inv_accepted',
                    granted_at: NOW - 400,
                    expires_at: 0,
                    revoked_at: 0,
                },
                {
                    id: 'grt_link_expired',
                    page_id: 10,
                    user_id: 4,
                    email: 'contractor@example.test',
                    level: 'edit',
                    source: 'link',
                    invite_id: '',
                    granted_at: NOW - 700,
                    expires_at: NOW - 1,
                    revoked_at: 0,
                },
            ],
        },
        {
            id: 11,
            title: 'Roadmap Notes',
            postType: 'post',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [
                {
                    id: 'inv_pending',
                    page_id: 11,
                    email: 'READER@EXAMPLE.TEST',
                    token_hash: 'secret_hash_pending_never_expose',
                    level: 'edit',
                    created_at: NOW - 100,
                    expires_at: NOW + 86400,
                    status: 'pending',
                    accepted_by: 0,
                    accepted_at: 0,
                    revoked_at: 0,
                },
            ],
            grants: [
                {
                    id: 'grt_direct',
                    page_id: 11,
                    user_id: 3,
                    email: 'reader@example.test',
                    level: 'comment',
                    source: 'direct',
                    invite_id: '',
                    granted_at: NOW - 200,
                    expires_at: 0,
                    revoked_at: 0,
                },
            ],
        },
    ];

    const result = runPhp(
        'echo json_encode(wp_mem_guests_build_inventory($input["pages"], $input["options"]), JSON_THROW_ON_ERROR);',
        {
            pages,
            options: {
                now: NOW,
                users: {
                    3: { id: 3, email: 'reader@example.test', name: 'Reader Guest' },
                    4: { id: 4, email: 'contractor@example.test', name: 'Contractor' },
                },
            },
        }
    );

    const serialized = JSON.stringify(result);
    assert.equal(serialized.includes('secret_hash_'), false, 'Inventory must never leak token hashes');

    // Accepted invite inv_accepted is deduplicated into grt_from_invite -> 5 records total:
    // 2 active (grt_direct, grt_from_invite), 1 pending (inv_pending), 2 ended/expired (grt_link_expired, inv_expired).
    assert.deepEqual(result.counts, { total: 5, active: 2, pending: 1, ended: 2, guests: 3 });
    assert.equal(result.items.some((i) => i.recordId === 'inv_accepted'), false);

    // Duplicate guest records for reader@example.test merge into a single user:3 guest summary.
    const reader = result.guests.find((g) => g.guestKey === 'user:3');
    assert.ok(reader);
    assert.equal(reader.name, 'Reader Guest');
    assert.equal(reader.status, 'active');
    assert.equal(reader.activeCount, 2);
    assert.equal(reader.pendingCount, 1);
    assert.equal(reader.revocableCount, 3);
    assert.equal(reader.pageCount, 2);
    assert.equal(reader.highestLevel, 'edit');
    assert.deepEqual(reader.sources, ['direct', 'invite']);

    // Expired grant and expired invite are ended and non-revocable.
    const expInvite = result.items.find((i) => i.recordId === 'inv_expired');
    const expGrant = result.items.find((i) => i.recordId === 'grt_link_expired');
    assert.equal(expInvite.state, 'ended');
    assert.equal(expInvite.stateReason, 'expired');
    assert.equal(expInvite.revocable, false);
    assert.equal(expGrant.state, 'ended');
    assert.equal(expGrant.stateReason, 'expired');
    assert.equal(expGrant.revocable, false);
});

test('#358 redacts unmanageable, missing and trashed pages and paginates deterministically', () => {
    const pages = [
        {
            id: 20,
            title: 'Visible One',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [
                { id: 'inv_1', page_id: 20, email: 'a@example.test', level: 'view', created_at: NOW - 10, expires_at: NOW + 1000, status: 'pending' },
                { id: 'inv_2', page_id: 20, email: 'b@example.test', level: 'comment', created_at: NOW - 20, expires_at: NOW + 1000, status: 'pending' },
                { id: 'inv_3', page_id: 20, email: 'c@example.test', level: 'edit', created_at: NOW - 30, expires_at: NOW + 1000, status: 'pending' },
            ],
            grants: [],
        },
        {
            id: 21,
            title: 'Secret Other Owner Page',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: false,
            invites: [{ id: 'inv_hidden', page_id: 21, email: 'secret@example.test', level: 'edit', created_at: NOW, expires_at: NOW + 1000, status: 'pending' }],
            grants: [{ id: 'grt_hidden', page_id: 21, user_id: 9, email: 'secret@example.test', level: 'edit', source: 'direct', granted_at: NOW }],
        },
        {
            id: 22,
            title: 'Trashed Doc',
            postType: 'page',
            status: 'trash',
            exists: true,
            canManage: true,
            invites: [],
            grants: [{ id: 'grt_trash', page_id: 22, user_id: 3, email: 'reader@example.test', level: 'view', source: 'direct', granted_at: NOW }],
        },
        {
            id: 23,
            title: 'Deleted Doc',
            postType: 'page',
            status: 'private',
            exists: false,
            canManage: true,
            invites: [],
            grants: [{ id: 'grt_missing', page_id: 23, user_id: 3, email: 'reader@example.test', level: 'view', source: 'direct', granted_at: NOW }],
        },
    ];

    const page1 = runPhp(
        'echo json_encode(wp_mem_guests_build_inventory($input["pages"], $input["options"]), JSON_THROW_ON_ERROR);',
        { pages, options: { now: NOW, page: 1, perPage: 2 } }
    );
    const page2 = runPhp(
        'echo json_encode(wp_mem_guests_build_inventory($input["pages"], $input["options"]), JSON_THROW_ON_ERROR);',
        { pages, options: { now: NOW, page: 2, perPage: 2 } }
    );

    assert.equal(JSON.stringify(page1).includes('Secret Other Owner Page'), false);
    assert.equal(JSON.stringify(page1).includes('Trashed Doc'), false);
    assert.equal(JSON.stringify(page1).includes('Deleted Doc'), false);
    assert.deepEqual(page1.pagination, { page: 1, perPage: 2, totalItems: 3, totalPages: 2, hasMore: true });
    assert.deepEqual(page1.items.map((i) => i.recordId), ['inv_1', 'inv_2']);
    assert.deepEqual(page2.pagination, { page: 2, perPage: 2, totalItems: 3, totalPages: 2, hasMore: false });
    assert.deepEqual(page2.items.map((i) => i.recordId), ['inv_3']);
});

test('#358 single revocation preserves independent grants, handles stale retries and enforces page auth', () => {
    const pageSnapshot = {
        id: 30,
        title: 'Dual Grant Doc',
        postType: 'page',
        status: 'private',
        exists: true,
        canManage: true,
        invites: [
            {
                id: 'inv_a',
                page_id: 30,
                email: 'reader@example.test',
                token_hash: 'hash_a',
                level: 'view',
                status: 'accepted',
                accepted_by: 3,
                revoked_at: 0,
            },
        ],
        grants: [
            { id: 'grt_inv', page_id: 30, user_id: 3, email: 'reader@example.test', level: 'view', source: 'invite', invite_id: 'inv_a', revoked_at: 0 },
            { id: 'grt_dir', page_id: 30, user_id: 3, email: 'reader@example.test', level: 'edit', source: 'direct', invite_id: '', revoked_at: 0 },
            { id: 'grt_other', page_id: 30, user_id: 7, email: 'other@example.test', level: 'view', source: 'direct', invite_id: '', revoked_at: 0 },
        ],
    };

    // Revoking grt_inv invalidates inv_a's hash, but keeps grt_dir & grt_other active and retains shared index.
    const first = runPhp(
        'echo json_encode(wp_mem_guests_revoke_single($input["page"], $input["kind"], $input["id"], $input["now"]), JSON_THROW_ON_ERROR);',
        { page: pageSnapshot, kind: 'grant', id: 'grt_inv', now: NOW }
    );
    assert.equal(first.ok, true);
    assert.equal(first.revoked, true);
    assert.equal(first.alreadyEnded, false);
    assert.equal(first.retainedPageAccess, true);
    assert.equal(first.accountPreserved, true);
    assert.deepEqual(first.removedTokenHashes, ['hash_a']);
    assert.deepEqual(first.removeSharedUsers, []);
    assert.equal(first.grants.find((g) => g.id === 'grt_dir').revoked_at, 0);
    assert.equal(first.grants.find((g) => g.id === 'grt_other').revoked_at, 0);

    // Stale retry on already-revoked grt_inv is idempotent and preserves original revoked_at timestamp.
    const updatedPage = { ...pageSnapshot, grants: first.grants, invites: first.invites };
    const retry = runPhp(
        'echo json_encode(wp_mem_guests_revoke_single($input["page"], $input["kind"], $input["id"], $input["now"]), JSON_THROW_ON_ERROR);',
        { page: updatedPage, kind: 'grant', id: 'grt_inv', now: NOW + 500 }
    );
    assert.equal(retry.ok, true);
    assert.equal(retry.revoked, false);
    assert.equal(retry.alreadyEnded, true);
    assert.equal(retry.grantsChanged, false);
    assert.equal(retry.grants.find((g) => g.id === 'grt_inv').revoked_at, NOW);

    // Revoking the final remaining grant grt_dir removes user 3 from shared index.
    const second = runPhp(
        'echo json_encode(wp_mem_guests_revoke_single($input["page"], $input["kind"], $input["id"], $input["now"]), JSON_THROW_ON_ERROR);',
        { page: updatedPage, kind: 'grant', id: 'grt_dir', now: NOW + 10 }
    );
    assert.equal(second.revoked, true);
    assert.equal(second.retainedPageAccess, false);
    assert.deepEqual(second.removeSharedUsers, [3]);

    // Unauthorized page fails closed with 403.
    const denied = runPhp(
        'echo json_encode(wp_mem_guests_revoke_single($input["page"], $input["kind"], $input["id"], $input["now"]), JSON_THROW_ON_ERROR);',
        { page: { ...pageSnapshot, canManage: false }, kind: 'grant', id: 'grt_dir', now: NOW }
    );
    assert.equal(denied.ok, false);
    assert.equal(denied.status, 403);
});

test('#358 bulk revocation enforces per-page auth, reports partial failures and handles stale retries', () => {
    const pages = [
        {
            id: 40,
            title: 'Manageable One',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [{ id: 'inv_40', page_id: 40, email: 'reader@example.test', token_hash: 'h40', level: 'view', status: 'pending', expires_at: NOW + 1000 }],
            grants: [{ id: 'grt_40_other', page_id: 40, user_id: 9, email: 'other@example.test', level: 'edit', source: 'direct', revoked_at: 0 }],
        },
        {
            id: 41,
            title: 'Manageable Failing Write',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [],
            grants: [{ id: 'grt_41', page_id: 41, user_id: 3, email: 'reader@example.test', level: 'edit', source: 'direct', revoked_at: 0 }],
        },
        {
            id: 42,
            title: 'Unauthorized Page',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: false,
            invites: [],
            grants: [{ id: 'grt_42', page_id: 42, user_id: 3, email: 'reader@example.test', level: 'edit', source: 'direct', revoked_at: 0 }],
        },
    ];

    const partialOutcome = runPhp(
        `
        $saved = array();
        $res = wp_mem_guests_revoke_all(
            $input["pages"],
            $input["target"],
            static function ($page_id, $change) use (&$saved) {
                if ($page_id === 41) {
                    return array("code" => "db_error", "message" => "Disk full");
                }
                $saved[$page_id] = $change;
                return true;
            },
            array("now" => $input["now"], "users" => array(3 => array("id" => 3, "email" => "reader@example.test", "name" => "Reader")))
        );
        echo json_encode(array("res" => $res, "savedPageIds" => array_keys($saved), "otherGrantRevoked" => $saved[40]["grants"][0]["revoked_at"] ?? null), JSON_THROW_ON_ERROR);
        `,
        { pages, target: { userId: 3 }, now: NOW }
    );

    assert.equal(partialOutcome.res.ok, false);
    assert.equal(partialOutcome.res.complete, false);
    assert.equal(partialOutcome.res.partial, true);
    assert.equal(partialOutcome.res.revokedInvites, 1);
    assert.equal(partialOutcome.res.revokedGrants, 0);
    assert.deepEqual(partialOutcome.res.revokedPages, [40]);
    assert.deepEqual(partialOutcome.res.failedPages, [{ pageId: 41, code: 'db_error', message: 'Disk full' }]);
    assert.equal(partialOutcome.res.accountPreserved, true);
    assert.deepEqual(partialOutcome.savedPageIds, [40], 'Unauthorized page 42 must never be persisted');
    assert.equal(partialOutcome.otherGrantRevoked, 0, 'Unrelated guest on page 40 must remain active');

    // When all records are already ended, a stale retry reports complete + alreadyEnded.
    const alreadyEndedPages = [
        {
            id: 40,
            title: 'Manageable One',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [{ id: 'inv_40', page_id: 40, email: 'reader@example.test', level: 'view', status: 'revoked', revoked_at: NOW - 5 }],
            grants: [],
        },
    ];
    const stale = runPhp(
        'echo json_encode(wp_mem_guests_revoke_all($input["pages"], $input["target"], static fn() => true, array("now" => $input["now"])), JSON_THROW_ON_ERROR);',
        { pages: alreadyEndedPages, target: { email: 'reader@example.test' }, now: NOW }
    );
    assert.equal(stale.complete, true);
    assert.equal(stale.partial, false);
    assert.equal(stale.revokedCount, 0);
    assert.equal(stale.alreadyEnded, true);
});

test('#358 UI helpers format lifecycle labels and group paginated items cleanly', () => {
    assert.equal(stateLabel('active', 'active'), 'Active');
    assert.equal(stateLabel('pending', 'pending'), 'Pending');
    assert.equal(stateLabel('ended', 'revoked'), 'Ended (revoked)');
    assert.equal(stateLabel('ended', 'expired'), 'Ended (expired)');
    assert.equal(levelLabel('edit'), 'Can edit');
    assert.equal(sourceLabel('link'), 'Share link');
    assert.equal(revokeActionLabel('invite'), 'Cancel invite');
    assert.equal(revokeActionLabel('grant'), 'Revoke');

    const grouped = groupInventoryItems({
        guests: [
            {
                guestKey: 'user:3',
                userId: 3,
                name: 'Reader Guest',
                email: 'reader@example.test',
                status: 'active',
                activeCount: 1,
                pendingCount: 1,
                endedCount: 0,
                revocableCount: 2,
                highestLevel: 'edit',
            },
        ],
        items: [
            { entryId: 'grant:10:grt_1', guestKey: 'user:3', pageId: 10, pageTitle: 'Alpha', state: 'active', level: 'edit', revocable: true },
            { entryId: 'invite:11:inv_1', guestKey: 'user:3', pageId: 11, pageTitle: 'Beta', state: 'pending', level: 'view', revocable: true },
        ],
    });

    assert.equal(grouped.length, 1);
    assert.equal(grouped[0].items.length, 2);
    assert.equal(guestSummaryLine(grouped[0].guest), 'Active · 1 active · 1 pending · Can edit');

    assert.equal(objectTypeLabel('wp_mem_db'), 'Database');
    assert.equal(objectTypeLabel('wp_mem_record'), 'Record');
    assert.equal(objectTypeLabel('post'), 'Post');
    assert.equal(objectTypeLabel('page'), 'Page');
    assert.equal(itemRoute({ pageType: 'wp_mem_db' }), 'database');
    assert.equal(itemRoute({ pageType: 'page' }), 'read');
    assert.equal(accountScopeLabel({ accountScope: 'guest', isGuestAccount: true }), 'Guest account');
    assert.equal(accountScopeLabel({ accountScope: 'member', isGuestAccount: false }), 'Site member');
    assert.equal(accountScopeLabel({ accountScope: 'invited', isGuestAccount: false }), 'Invited guest');

    const incompleteNotice = revokeAllNotice({ name: 'Casey' }, { complete: false, remainingCount: 1 });
    assert.equal(incompleteNotice.type, 'error');
    assert.match(incompleteNotice.message, /1 record remains/);
    const completeNotice = revokeAllNotice({ name: 'Casey' }, { complete: true, revokedCount: 2, remainingCount: 0 });
    assert.equal(completeNotice.type, 'success');
    assert.match(completeNotice.message, /Removed remaining access/);
});

test('#358 inventory, single revoke, bulk revoke and verification cover mixed object types including databases', () => {
    const pages = [
        {
            id: 50,
            title: 'Project Brief',
            postType: 'page',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [],
            grants: [
                { id: 'grt_page_50', page_id: 50, user_id: 8, email: 'guest8@example.test', level: 'view', source: 'invite', granted_at: NOW - 300, revoked_at: 0 },
            ],
        },
        {
            id: 51,
            title: 'Client Tracker DB',
            postType: 'wp_mem_db',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [
                { id: 'inv_db_51_pending', page_id: 51, email: 'pending@example.test', token_hash: 'db_secret_hash', level: 'edit', status: 'pending', created_at: NOW - 100, expires_at: NOW + 3600 },
            ],
            grants: [
                { id: 'grt_db_51', page_id: 51, user_id: 8, email: 'guest8@example.test', level: 'edit', source: 'invite', invite_id: 'inv_db_51_acc', granted_at: NOW - 200, revoked_at: 0 },
            ],
        },
        {
            id: 52,
            title: 'Private Record Entry',
            postType: 'wp_mem_record',
            status: 'private',
            exists: true,
            canManage: true,
            invites: [],
            grants: [
                { id: 'grt_rec_52', page_id: 52, user_id: 8, email: 'guest8@example.test', level: 'view', source: 'direct', granted_at: NOW - 150, revoked_at: 0 },
            ],
        },
        {
            id: 53,
            title: 'Other Owner Database',
            postType: 'wp_mem_db',
            status: 'private',
            exists: true,
            canManage: false,
            invites: [],
            grants: [
                { id: 'grt_db_53', page_id: 53, user_id: 8, email: 'guest8@example.test', level: 'view', source: 'direct', granted_at: NOW - 100, revoked_at: 0 },
            ],
        },
    ];

    const inventory = runPhp(
        'echo json_encode(wp_mem_guests_build_inventory($input["pages"], $input["options"]), JSON_THROW_ON_ERROR);',
        {
            pages,
            options: {
                now: NOW,
                users: {
                    8: { id: 8, email: 'guest8@example.test', name: 'Guest Eight', isGuestAccount: true, accountScope: 'guest' },
                },
            },
        }
    );

    assert.equal(JSON.stringify(inventory).includes('db_secret_hash'), false);
    assert.equal(JSON.stringify(inventory).includes('Other Owner Database'), false);
    assert.deepEqual(
        inventory.items.map((i) => i.pageType).sort(),
        ['page', 'wp_mem_db', 'wp_mem_db', 'wp_mem_record']
    );
    const guest8 = inventory.guests.find((g) => g.guestKey === 'user:8');
    assert.equal(guest8.isGuestAccount, true);
    assert.equal(guest8.accountScope, 'guest');
    assert.equal(guest8.activeCount, 3);
    const pendingGuest = inventory.guests.find((g) => g.guestKey === 'email:pending@example.test');
    assert.equal(pendingGuest.isGuestAccount, false);
    assert.equal(pendingGuest.accountScope, 'invited');

    // Single revocation works on wp_mem_db and denies unmanageable wp_mem_db.
    const singleDb = runPhp(
        'echo json_encode(wp_mem_guests_revoke_single($input["page"], "grant", "grt_db_51", $input["now"]), JSON_THROW_ON_ERROR);',
        { page: pages[1], now: NOW }
    );
    assert.equal(singleDb.ok, true);
    assert.equal(singleDb.revoked, true);
    assert.deepEqual(singleDb.removeSharedUsers, [8]);

    const deniedDb = runPhp(
        'echo json_encode(wp_mem_guests_revoke_single($input["page"], "grant", "grt_db_53", $input["now"]), JSON_THROW_ON_ERROR);',
        { page: pages[3], now: NOW }
    );
    assert.equal(deniedDb.ok, false);
    assert.equal(deniedDb.status, 403);

    // Bulk revocation covers page + wp_mem_db + wp_mem_record and reports remaining access when verification finds any.
    const verifiedIncomplete = runPhp(
        `
        $saved = [];
        $res = wp_mem_guests_revoke_all(
            $input["pages"],
            ["userId" => 8],
            static function ($pid, $change) use (&$saved) {
                $saved[] = $pid;
                return true;
            },
            [
                "now" => $input["now"],
                "users" => [8 => ["id" => 8, "email" => "guest8@example.test", "name" => "Guest Eight", "isGuestAccount" => true]],
                "verify" => static fn() => [
                    "remainingCount" => 1,
                    "remainingPages" => [["pageId" => 51, "pageTitle" => "Client Tracker DB", "pageType" => "wp_mem_db", "recordCount" => 1]],
                ],
            ]
        );
        echo json_encode(["res" => $res, "saved" => $saved], JSON_THROW_ON_ERROR);
        `,
        { pages, now: NOW }
    );
    assert.deepEqual(verifiedIncomplete.saved, [50, 51, 52], 'Must persist page, database and record, never unmanageable 53');
    assert.equal(verifiedIncomplete.res.complete, false, 'Must not confirm complete removal when verification reports remaining access');
    assert.equal(verifiedIncomplete.res.remainingCount, 1);
    assert.equal(verifiedIncomplete.res.remainingPages[0].pageId, 51);
    assert.equal(verifiedIncomplete.res.remainingPages[0].pageType, 'wp_mem_db');
});
