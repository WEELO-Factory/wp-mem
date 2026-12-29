import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    buildPolicyPayload,
    effectiveCreationPreview,
    validatePolicyDraft,
} from '../src/admin/initial-access.mjs';

const modulePath = fileURLToPath(new URL('../includes/initial-access.php', import.meta.url));

test('#354 delegated resharing cannot change the audience for future children', () => {
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        require $argv[1];
        class WP_Post { public $ID = 5, $post_type = 'page', $post_status = 'private', $post_author = 1; }
        function get_post($id) { return new WP_Post(); }
        function wp_mem_resharing_can_manage_policy() {}
        function wp_mem_sharing_can($page, $level, $user) {
            return $level === 'share' || ($level === 'manage_sharing' && $user === 1);
        }
        echo json_encode([wp_mem_initial_access_can_manage(5, 1), wp_mem_initial_access_can_manage(5, 2)]);
    `, modulePath], { encoding: 'utf8' });
    assert.deepEqual(JSON.parse(result), [true, false]);
});

function runPhp(fn, payload) {
    const code = `
        define('ABSPATH', dirname($argv[1]) . '/');
        require $argv[1];
        $input = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
        $users = $input['users'] ?? [];
        $lookup = static function (int $uid) use ($users): ?array {
            $key = (string) $uid;
            return isset($users[$key]) && is_array($users[$key]) ? $users[$key] : null;
        };
        if ('validate' === $argv[2]) {
            $res = wp_mem_initial_access_validate_policy_input($input['policy'], $lookup);
        } elseif ('resolve' === $argv[2]) {
            $ctx = $input['context'];
            $ctx['userLookup'] = $lookup;
            $res = wp_mem_initial_access_resolve_plan($ctx);
        } elseif ('choice' === $argv[2]) {
            $res = wp_mem_initial_access_normalize_choice($input['value']);
        } elseif ('cap' === $argv[2]) {
            $res = wp_mem_initial_access_cap_level($input['parentLevel'], $input['defaultLevel']);
        } else {
            fwrite(STDERR, 'Unknown op');
            exit(1);
        }
        echo json_encode($res, JSON_THROW_ON_ERROR);
    `;
    const out = execFileSync('php', ['-r', code, modulePath, fn, JSON.stringify(payload)], {
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

const USERS = {
    1: { id: 1, name: 'Admin', canRead: true },
    2: { id: 2, name: 'Editor', canRead: true },
    3: { id: 3, name: 'Reader', canRead: true },
    4: { id: 4, name: 'Collaborator', canRead: true },
    5: { id: 5, name: 'Suspended', canRead: false },
};

test('#354 root and unconfigured nested pages stay private by default', () => {
    const root = runPhp('resolve', {
        users: USERS,
        context: {
            operation: 'create',
            parentId: 0,
            parentAccessible: false,
            parentPolicy: null,
            creatorId: 1,
            creatorCanCreate: true,
            creatorCanPublishPages: true,
        },
    });
    assert.equal(root.effectiveAudience, 'private');
    assert.equal(root.applied, false);
    assert.equal(root.reason, 'no_parent');
    assert.deepEqual(root.grants, []);

    const unconfiguredNested = runPhp('resolve', {
        users: USERS,
        context: {
            operation: 'create',
            parentId: 10,
            parentTitle: 'Team Hub',
            parentAccessible: true,
            parentPolicy: null,
            creatorId: 1,
            creatorCanCreate: true,
            creatorCanPublishPages: true,
        },
    });
    assert.equal(unconfiguredNested.effectiveAudience, 'private');
    assert.equal(unconfiguredNested.applied, false);
    assert.equal(unconfiguredNested.reason, 'no_policy');
    assert.deepEqual(unconfiguredNested.grants, []);
});

test('#354 configured members policy applies only intended grants and skips self or stale users', () => {
    const creatorSelfGrant = { userId: 1, level: 'edit' };
    const readerViewGrant = { userId: 3, level: 'view' };
    const collaboratorCommentGrant = { userId: 4, level: 'comment' };
    const suspendedEditGrant = { userId: 5, level: 'edit' };
    const deletedUserViewGrant = { userId: 999, level: 'view' };
    const plan = runPhp('resolve', {
        users: USERS,
        context: {
            operation: 'create',
            parentId: 10,
            parentTitle: 'Project Hub',
            parentAccessible: true,
            parentPolicy: {
                audience: 'members',
                grants: [
                    creatorSelfGrant,
                    readerViewGrant,
                    collaboratorCommentGrant,
                    suspendedEditGrant,
                    deletedUserViewGrant,
                ],
            },
            creatorId: 1,
            creatorCanCreate: true,
            creatorCanPublishPages: true,
        },
    });
    assert.equal(plan.effectiveAudience, 'members');
    assert.equal(plan.applied, true);
    assert.equal(plan.reason, 'policy_members');
    assert.equal(plan.sourceParentId, 10);
    assert.deepEqual(plan.grants, [
        { userId: 3, name: 'Reader', level: 'view' },
        { userId: 4, name: 'Collaborator', level: 'comment' },
    ]);
    assert.equal(plan.skippedCount, 3);
    assert.match(plan.summary, /Project Hub/);
    assert.match(plan.summary, /Reader \(view\)/);
    assert.match(plan.summary, /Never published publicly/);

    const allStale = runPhp('resolve', {
        users: USERS,
        context: {
            operation: 'create',
            parentId: 10,
            parentTitle: 'Project Hub',
            parentAccessible: true,
            parentPolicy: {
                audience: 'members',
                grants: [
                    creatorSelfGrant,
                    { userId: 5, level: 'view' },
                    { userId: 999, level: 'comment' },
                ],
            },
            creatorId: 1,
            creatorCanCreate: true,
            creatorCanPublishPages: true,
        },
    });
    assert.equal(allStale.effectiveAudience, 'private');
    assert.equal(allStale.applied, false);
    assert.equal(allStale.reason, 'no_eligible_grants');
    assert.deepEqual(allStale.grants, []);
});

test('#354 parent_collaborators excludes revoked, expired, cross-page, and stale grants and never escalates level caps', () => {
    const now = 1_800_000_000;
    const activeReaderGrant = { page_id: 20, user_id: 3, level: 'view', revoked_at: 0, expires_at: 0 };
    const activeCollaboratorGrant = {
        page_id: 20,
        user_id: 4,
        level: 'edit',
        revoked_at: 0,
        expires_at: now + 3600,
    };
    const revokedEditorGrant = {
        page_id: 20,
        user_id: 2,
        level: 'edit',
        revoked_at: now - 10,
        expires_at: 0,
    };
    const suspendedReaderGrant = { page_id: 20, user_id: 5, level: 'view', revoked_at: 0, expires_at: 0 };
    const expiredEditorGrant = {
        page_id: 20,
        user_id: 8,
        level: 'edit',
        revoked_at: 0,
        expires_at: now - 5,
    };
    const otherPageGrant = { page_id: 99, user_id: 2, level: 'edit', revoked_at: 0, expires_at: 0 };
    const plan = runPhp('resolve', {
        users: USERS,
        context: {
            operation: 'create',
            parentId: 20,
            parentTitle: 'Shared Specs',
            parentAccessible: true,
            parentPolicy: {
                audience: 'parent_collaborators',
                defaultLevel: 'comment',
            },
            parentCollaborators: [
                activeReaderGrant,
                activeCollaboratorGrant,
                revokedEditorGrant,
                suspendedReaderGrant,
                expiredEditorGrant,
                otherPageGrant,
            ],
            creatorId: 1,
            creatorCanCreate: true,
            creatorCanPublishPages: true,
            now,
        },
    });
    assert.equal(plan.effectiveAudience, 'parent_collaborators');
    assert.equal(plan.applied, true);
    assert.deepEqual(plan.grants, [
        { userId: 3, name: 'Reader', level: 'view' },
        { userId: 4, name: 'Collaborator', level: 'comment' },
    ]);
    assert.equal(runPhp('cap', { parentLevel: 'view', defaultLevel: 'edit' }), 'view');
    assert.equal(runPhp('cap', { parentLevel: 'edit', defaultLevel: 'view' }), 'view');
    assert.equal(runPhp('cap', { parentLevel: 'comment', defaultLevel: 'match' }), 'comment');
});

test('#354 explicit private override, creator rights, and inaccessible parents take precedence without escalating', () => {
    const base = {
        operation: 'create',
        parentId: 10,
        parentTitle: 'Project Hub',
        parentAccessible: true,
        parentPolicy: { audience: 'members', grants: [{ userId: 3, level: 'view' }] },
        creatorId: 1,
        creatorCanCreate: true,
        creatorCanPublishPages: true,
    };

    const override = runPhp('resolve', { users: USERS, context: { ...base, explicitPrivate: true } });
    assert.equal(override.effectiveAudience, 'private');
    assert.equal(override.applied, false);
    assert.equal(override.reason, 'explicit_private_override');
    assert.deepEqual(override.grants, []);

    const noPublishRights = runPhp('resolve', {
        users: USERS,
        context: { ...base, creatorCanPublishPages: false },
    });
    assert.equal(noPublishRights.effectiveAudience, 'private');
    assert.equal(noPublishRights.applied, false);
    assert.equal(noPublishRights.reason, 'creator_lacks_publish_pages');
    assert.deepEqual(noPublishRights.grants, []);

    const unreadableParent = runPhp('resolve', {
        users: USERS,
        context: { ...base, parentAccessible: false },
    });
    assert.equal(unreadableParent.effectiveAudience, 'private');
    assert.equal(unreadableParent.applied, false);
    assert.equal(unreadableParent.reason, 'parent_unavailable');
    assert.deepEqual(unreadableParent.grants, []);

    const invalidStoredPolicy = runPhp('resolve', {
        users: USERS,
        context: { ...base, parentPolicy: { audience: 'public' } },
    });
    assert.equal(invalidStoredPolicy.effectiveAudience, 'private');
    assert.equal(invalidStoredPolicy.applied, false);
    assert.equal(invalidStoredPolicy.reason, 'invalid_policy');
    assert.deepEqual(invalidStoredPolicy.grants, []);
});

test('#354 policy validation rejects invalid audiences, public publishing, bad levels, duplicates, and invalid users', () => {
    for (const audience of ['public', 'everyone', 'workspace', '', null, 42]) {
        const res = runPhp('validate', { users: USERS, policy: { audience } });
        assert.equal(res.ok, false, `Audience ${JSON.stringify(audience)} must be rejected`);
        assert.equal(res.status, 400);
    }

    assert.equal(
        runPhp('validate', { users: USERS, policy: { audience: 'members', grants: [] } }).ok,
        false
    );
    assert.equal(
        runPhp('validate', {
            users: USERS,
            policy: { audience: 'members', grants: [{ userId: 3, level: 'share' }] },
        }).ok,
        false
    );
    assert.equal(
        runPhp('validate', {
            users: USERS,
            policy: { audience: 'members', grants: [{ userId: 999, level: 'view' }] },
        }).ok,
        false
    );
    assert.equal(
        runPhp('validate', {
            users: USERS,
            policy: { audience: 'members', grants: [{ userId: 5, level: 'view' }] },
        }).ok,
        false
    );
    assert.equal(
        runPhp('validate', {
            users: USERS,
            policy: {
                audience: 'members',
                grants: [
                    { userId: 3, level: 'view' },
                    { userId: 3, level: 'edit' },
                ],
            },
        }).code,
        'wp_mem_duplicate_grant_user'
    );
    assert.equal(
        runPhp('validate', {
            users: USERS,
            policy: { audience: 'private', grants: [{ userId: 3, level: 'view' }] },
        }).ok,
        false
    );
    assert.equal(
        runPhp('validate', {
            users: USERS,
            policy: { audience: 'parent_collaborators', defaultLevel: 'publish' },
        }).ok,
        false
    );

    const valid = runPhp('validate', {
        users: USERS,
        policy: { audience: 'members', grants: [{ userId: 3, level: 'view' }] },
    });
    assert.equal(valid.ok, true);
    assert.deepEqual(valid.policy, {
        audience: 'members',
        defaultLevel: '',
        grants: [{ userId: 3, level: 'view' }],
    });

    assert.equal(runPhp('choice', { value: 'inherit' }), 'inherit');
    assert.equal(runPhp('choice', { value: 'private' }), 'private');
    assert.equal(runPhp('choice', { value: 'public' }), '');
    assert.equal(runPhp('choice', { value: '' }), '');
});

test('#354 creation-only behavior prevents re-applying policies on updates, moves, copies, and retries', () => {
    const base = {
        parentId: 10,
        parentTitle: 'Project Hub',
        parentAccessible: true,
        parentPolicy: { audience: 'members', grants: [{ userId: 3, level: 'view' }] },
        creatorId: 1,
        creatorCanCreate: true,
        creatorCanPublishPages: true,
    };

    for (const operation of ['update', 'move', 'copy', 'retry']) {
        const res = runPhp('resolve', { users: USERS, context: { ...base, operation } });
        assert.equal(res.applied, false, `${operation} must not apply parent policy`);
        assert.equal(res.reason, 'non_create_operation');
        assert.deepEqual(res.grants, []);
    }

    const retried = runPhp('resolve', {
        users: USERS,
        context: { ...base, operation: 'create', alreadyEvaluated: true },
    });
    assert.equal(retried.applied, false);
    assert.equal(retried.reason, 'already_evaluated');
    assert.deepEqual(retried.grants, []);
});

test('#354 workspace UI helpers validate drafts, build payloads, and preview private exceptions', () => {
    assert.equal(validatePolicyDraft({ audience: 'public' }).ok, false);
    assert.equal(validatePolicyDraft({ audience: 'members', grants: [] }).ok, false);
    assert.equal(
        validatePolicyDraft({ audience: 'members', grants: [{ userId: 3, level: 'share' }] }).ok,
        false
    );
    assert.equal(
        validatePolicyDraft({ audience: 'members', grants: [{ userId: 3, level: 'view' }] }).ok,
        true
    );

    assert.deepEqual(
        buildPolicyPayload({ audience: 'members', grants: [{ userId: 3, level: 'comment' }] }),
        { audience: 'members', grants: [{ userId: 3, level: 'comment' }] }
    );
    assert.deepEqual(
        buildPolicyPayload({ audience: 'parent_collaborators', defaultLevel: 'view' }),
        { audience: 'parent_collaborators', defaultLevel: 'view' }
    );
    assert.deepEqual(buildPolicyPayload({ audience: 'private' }), { audience: 'private' });

    const serverPreview = {
        parentId: 10,
        parentTitle: 'Project Hub',
        effectiveAudience: 'members',
        applied: true,
        canOverridePrivate: true,
        grants: [{ userId: 3, name: 'Reader', level: 'view' }],
        summary: 'Inherited from "Project Hub": New child starts as a private draft shared with Reader (view). Never published publicly.',
    };
    const inherited = effectiveCreationPreview(serverPreview, false);
    assert.equal(inherited.applied, true);
    assert.equal(inherited.effectiveAudience, 'members');

    const privateException = effectiveCreationPreview(serverPreview, true);
    assert.equal(privateException.applied, false);
    assert.equal(privateException.effectiveAudience, 'private');
    assert.deepEqual(privateException.grants, []);
    assert.match(privateException.summary, /Private exception/);
    assert.match(privateException.summary, /Project Hub/);
});
