import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import {
	accessLevelLabel,
	canPerformAction,
	effectiveAccessLevel,
	normalizeGrantLevel,
} from '../src/admin/permissions.mjs';
import { pageControls } from '../src/admin/sharing.mjs';

const permissionsPhp = fileURLToPath(new URL('../includes/permissions.php', import.meta.url));

function runPhp(code, payload = {}) {
	const raw = execFileSync(
		'php',
		[
			'-r',
			`
			define('ABSPATH', dirname($argv[1]) . '/');
			require $argv[1];
			$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
			${code}
			`,
			permissionsPhp,
		],
		{ input: JSON.stringify(payload), encoding: 'utf8' }
	);
	return JSON.parse(raw);
}

test('#353 JS and PHP four-level action matrix enforces read, comment, edit and manage boundaries', () => {
	// JS effective levels and action matrix.
	assert.equal(effectiveAccessLevel(null), 'none');
	assert.equal(effectiveAccessLevel({ read: false, comment: true, edit: true, manage: true }), 'none');
	assert.equal(effectiveAccessLevel({ read: true, comment: false, edit: false, manage: false }), 'read');
	assert.equal(effectiveAccessLevel({ read: true, comment: true, edit: false, manage: false }), 'comment');
	assert.equal(effectiveAccessLevel({ read: true, comment: true, edit: true, manage: false }), 'edit');
	assert.equal(effectiveAccessLevel({ read: true, comment: true, edit: true, manage: true }), 'manage');
	assert.equal(effectiveAccessLevel({ read: true, comment: true, edit: true, share: true }), 'manage');

	assert.equal(accessLevelLabel('none'), 'No access');
	assert.equal(accessLevelLabel('read'), 'Read');
	assert.equal(accessLevelLabel('comment'), 'Comment');
	assert.equal(accessLevelLabel('edit'), 'Can edit', 'Distinguish the permission from the Edit action (#443)');
	assert.equal(accessLevelLabel('manage'), 'Manage');

	// Content grants can never normalize to manage or share.
	assert.equal(normalizeGrantLevel('read'), 'view');
	assert.equal(normalizeGrantLevel('view'), 'view');
	assert.equal(normalizeGrantLevel('comment'), 'comment');
	assert.equal(normalizeGrantLevel('edit'), 'edit');
	assert.equal(normalizeGrantLevel('manage'), '');
	assert.equal(normalizeGrantLevel('share'), '');
	assert.equal(normalizeGrantLevel('admin'), '');

	const editorOnly = { read: true, comment: true, edit: true, manage: false, share: false };
	assert.equal(canPerformAction(editorOnly, 'read'), true);
	assert.equal(canPerformAction(editorOnly, 'comment'), true);
	assert.equal(canPerformAction(editorOnly, 'edit'), true);
	assert.equal(canPerformAction(editorOnly, 'manage'), false);
	assert.equal(canPerformAction(editorOnly, 'share'), false);
	assert.equal(canPerformAction(editorOnly, 'delete'), false);
	assert.deepEqual(pageControls(editorOnly), { discuss: true, edit: true, share: false, presence: true });

	const delegate = { ...editorOnly, share: true };
	assert.equal(effectiveAccessLevel(delegate), 'edit');
	assert.equal(canPerformAction(delegate, 'share'), true);
	assert.equal(canPerformAction(delegate, 'manage'), false);
	assert.equal(pageControls(delegate).share, true);
	assert.equal(effectiveAccessLevel({ read: true, share: true }), 'manage', 'Legacy payloads have no manage flag');
	assert.equal(canPerformAction(editorOnly, 'constructor'), false);

	const manager = { read: true, comment: true, edit: true, manage: true };
	assert.equal(canPerformAction(manager, 'manage'), true);
	assert.deepEqual(pageControls(manager), { discuss: true, edit: true, share: true, presence: true });

	// PHP normalization and grant satisfaction matrix.
	const matrix = runPhp(`
		$levels = ['view', 'read', 'comment', 'edit', 'manage', 'share', 'admin', ''];
		$out = [
			'normalizeAction' => [],
			'normalizeGrant'  => [],
			'satisfies'       => [],
		];
		foreach ($levels as $l) {
			$out['normalizeAction'][$l] = wp_mem_permissions_normalize_action($l);
			$out['normalizeGrant'][$l]  = wp_mem_permissions_normalize_grant_level($l);
		}
		foreach (['view', 'comment', 'edit', 'manage', 'invalid'] as $g) {
			foreach (['read', 'view', 'comment', 'edit', 'manage', 'share', 'delete'] as $r) {
				$out['satisfies']["$g:$r"] = wp_mem_permissions_grant_satisfies($g, $r);
			}
		}
		echo json_encode($out, JSON_THROW_ON_ERROR);
	`);

	assert.equal(matrix.normalizeAction.view, 'read');
	assert.equal(matrix.normalizeAction.read, 'read');
	assert.equal(matrix.normalizeAction.comment, 'comment');
	assert.equal(matrix.normalizeAction.edit, 'edit');
	assert.equal(matrix.normalizeAction.manage, 'manage');
	assert.equal(matrix.normalizeAction.share, 'manage');
	assert.equal(matrix.normalizeAction.admin, '');

	assert.equal(matrix.normalizeGrant.view, 'view');
	assert.equal(matrix.normalizeGrant.read, 'view');
	assert.equal(matrix.normalizeGrant.comment, 'comment');
	assert.equal(matrix.normalizeGrant.edit, 'edit');
	assert.equal(matrix.normalizeGrant.manage, '');
	assert.equal(matrix.normalizeGrant.share, '');
	assert.equal(matrix.normalizeGrant.admin, '');

	assert.equal(matrix.satisfies['view:read'], true);
	assert.equal(matrix.satisfies['view:comment'], false);
	assert.equal(matrix.satisfies['view:edit'], false);
	assert.equal(matrix.satisfies['view:manage'], false);
	assert.equal(matrix.satisfies['comment:read'], true);
	assert.equal(matrix.satisfies['comment:comment'], true);
	assert.equal(matrix.satisfies['comment:edit'], false);
	assert.equal(matrix.satisfies['comment:manage'], false);
	assert.equal(matrix.satisfies['edit:read'], true);
	assert.equal(matrix.satisfies['edit:comment'], true);
	assert.equal(matrix.satisfies['edit:edit'], true);
	assert.equal(matrix.satisfies['edit:manage'], false);
	assert.equal(matrix.satisfies['edit:share'], false);
	assert.equal(matrix.satisfies['edit:delete'], false);
	assert.equal(matrix.satisfies['manage:read'], false);
	assert.equal(matrix.satisfies['manage:manage'], false);
	assert.equal(matrix.satisfies['invalid:read'], false);
});

test('#353 competing, expired, revoked, mismatched and invalid grants resolve fail-closed', () => {
	const now = 1_760_000_000;
	const result = runPhp(
		`
		$now = $input['now'];
		$grants = [
			// Mismatched page_id and user_id must be ignored.
			['page_id' => 999, 'user_id' => 3, 'level' => 'edit', 'expires_at' => 0, 'revoked_at' => 0],
			['page_id' => 42, 'user_id' => 9, 'level' => 'edit', 'expires_at' => 0, 'revoked_at' => 0],
			// Invalid level (including 'manage') must be ignored.
			['page_id' => 42, 'user_id' => 3, 'level' => 'manage', 'expires_at' => 0, 'revoked_at' => 0],
			['page_id' => 42, 'user_id' => 3, 'level' => 'owner', 'expires_at' => 0, 'revoked_at' => 0],
			// Expired edit grant must be ignored.
			['page_id' => 42, 'user_id' => 3, 'level' => 'edit', 'expires_at' => $now - 1, 'revoked_at' => 0],
			// Revoked edit grant must be ignored.
			['page_id' => 42, 'user_id' => 3, 'level' => 'edit', 'expires_at' => 0, 'revoked_at' => $now - 10],
			// Active view and active comment compete -> highest active ('comment') wins.
			['page_id' => 42, 'user_id' => 3, 'level' => 'view', 'expires_at' => $now + 3600, 'revoked_at' => 0],
			['page_id' => 42, 'user_id' => 3, 'level' => 'comment', 'expires_at' => $now + 3600, 'revoked_at' => 0],
		];

		$competing = wp_mem_permissions_evaluate_grants($grants, 42, 3, $now);
		// Advance clock past expiry: all grants expire.
		$afterExpiry = wp_mem_permissions_evaluate_grants($grants, 42, 3, $now + 3600);
		// Add active edit grant -> edit wins over comment.
		$grants[] = ['page_id' => 42, 'user_id' => 3, 'level' => 'edit', 'expires_at' => 0, 'revoked_at' => 0];
		$upgraded = wp_mem_permissions_evaluate_grants($grants, 42, 3, $now);

		echo json_encode([
			'competing'   => $competing,
			'afterExpiry' => $afterExpiry,
			'upgraded'    => $upgraded,
		], JSON_THROW_ON_ERROR);
		`,
		{ now }
	);

	assert.equal(result.competing, 'comment');
	assert.equal(result.afterExpiry, '');
	assert.equal(result.upgraded, 'edit');
});

test('#353 core capabilities, parent database restrictions, password locks and trash are enforced consistently', () => {
	const cases = runPhp(`
		echo json_encode([
			'coreManagerPage' => wp_mem_permissions_evaluate_context([
				'userId' => 1, 'postType' => 'page', 'postStatus' => 'private',
				'coreEdit' => true, 'coreRead' => true, 'commentsOpen' => true,
			]),
			'coreManagerDb' => wp_mem_permissions_evaluate_context([
				'userId' => 1, 'postType' => 'wp_mem_db', 'postStatus' => 'private',
				'coreEdit' => true, 'coreRead' => true, 'commentsOpen' => false,
			]),
			'grantEditCannotManage' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'page', 'postStatus' => 'private',
				'coreEdit' => false, 'coreRead' => false, 'grantLevel' => 'edit',
			]),
			'grantViewReadOnly' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'page', 'postStatus' => 'private',
				'coreEdit' => false, 'coreRead' => false, 'grantLevel' => 'view',
			]),
			'grantCommentAllowsDiscuss' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'page', 'postStatus' => 'private',
				'coreEdit' => false, 'coreRead' => false, 'grantLevel' => 'comment',
			]),
			'passwordBlockedDeniesEditGrant' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'page', 'postStatus' => 'private',
				'coreEdit' => false, 'passwordBlocked' => true, 'grantLevel' => 'edit',
			]),
			'trashedObjectDeniesManager' => wp_mem_permissions_evaluate_context([
				'userId' => 1, 'postType' => 'page', 'postStatus' => 'trash',
				'coreEdit' => true, 'grantLevel' => 'edit',
			]),
			'recordDeniedWithoutParentDb' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_record', 'postStatus' => 'publish',
				'isRecord' => true, 'parentReadable' => false, 'coreRead' => true, 'grantLevel' => 'edit',
			]),
			'recordEditableViaParentDbEditGrant' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_record', 'postStatus' => 'publish',
				'isRecord' => true, 'parentReadable' => true, 'parentEditable' => true, 'coreRead' => true,
			]),
			'privateRecordHiddenDespiteParentDbEditGrant' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_record', 'postStatus' => 'private',
				'isRecord' => true, 'parentReadable' => true, 'parentEditable' => true, 'coreRead' => false,
			]),
			'dbCommentDenied' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_db', 'postStatus' => 'private',
				'coreEdit' => false, 'grantLevel' => 'comment',
			]),
		], JSON_THROW_ON_ERROR);
	`);

	assert.equal(cases.coreManagerPage.level, 'manage');
	assert.equal(cases.coreManagerPage.access.manage, true);
	assert.equal(cases.coreManagerPage.access.comment, true);

	assert.equal(cases.coreManagerDb.level, 'manage');
	assert.equal(cases.coreManagerDb.access.comment, false);
	assert.equal(cases.coreManagerDb.access.manage, true);

	assert.equal(cases.grantEditCannotManage.level, 'edit');
	assert.equal(cases.grantEditCannotManage.access.edit, true);
	assert.equal(cases.grantEditCannotManage.access.manage, false);
	assert.equal(cases.grantEditCannotManage.access.share, false);

	assert.equal(cases.grantViewReadOnly.level, 'read');
	assert.equal(cases.grantViewReadOnly.access.read, true);
	assert.equal(cases.grantViewReadOnly.access.comment, false);
	assert.equal(cases.grantViewReadOnly.access.edit, false);

	assert.equal(cases.grantCommentAllowsDiscuss.level, 'comment');
	assert.equal(cases.grantCommentAllowsDiscuss.access.comment, true);
	assert.equal(cases.grantCommentAllowsDiscuss.access.edit, false);

	assert.equal(cases.passwordBlockedDeniesEditGrant.level, 'none');
	assert.equal(cases.passwordBlockedDeniesEditGrant.access.read, false);

	assert.equal(cases.trashedObjectDeniesManager.level, 'none');
	assert.equal(cases.trashedObjectDeniesManager.access.read, false);

	assert.equal(cases.recordDeniedWithoutParentDb.level, 'none');
	assert.equal(cases.recordDeniedWithoutParentDb.access.read, false);

	assert.equal(cases.recordEditableViaParentDbEditGrant.level, 'edit');
	assert.equal(cases.recordEditableViaParentDbEditGrant.access.edit, true);
	assert.equal(cases.recordEditableViaParentDbEditGrant.access.manage, false);

	assert.equal(cases.privateRecordHiddenDespiteParentDbEditGrant.level, 'none');
	assert.equal(cases.privateRecordHiddenDespiteParentDbEditGrant.access.read, false);

	assert.equal(cases.dbCommentDenied.level, 'read');
	assert.equal(cases.dbCommentDenied.access.comment, false);
});

test('#353 scoped database draft creation, narrower object restrictions and associated media reconciliation', () => {
	const cases = runPhp(`
		echo json_encode([
			'creatorDraftWithDbEdit' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_record', 'postStatus' => 'draft',
				'isRecord' => true, 'isAuthor' => true, 'parentReadable' => true, 'parentEditable' => true,
				'coreEdit' => false, 'coreRead' => false,
			]),
			'creatorDraftAfterDowngradeToView' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_record', 'postStatus' => 'draft',
				'isRecord' => true, 'isAuthor' => true, 'parentReadable' => true, 'parentEditable' => false,
				'parentGranted' => true, 'coreEdit' => false, 'coreRead' => false,
			]),
			'otherUsersDraftHiddenDespiteDbEdit' => wp_mem_permissions_evaluate_context([
				'userId' => 4, 'postType' => 'wp_mem_record', 'postStatus' => 'draft',
				'isRecord' => true, 'isAuthor' => false, 'parentReadable' => true, 'parentEditable' => true,
				'coreEdit' => false, 'coreRead' => false,
			]),
			'privateRecordViewGrantNotEscalatedByDbEdit' => wp_mem_permissions_evaluate_context([
				'userId' => 3, 'postType' => 'wp_mem_record', 'postStatus' => 'private',
				'isRecord' => true, 'isAuthor' => false, 'parentReadable' => true, 'parentEditable' => true,
				'grantLevel' => 'view', 'coreEdit' => false, 'coreRead' => false,
			]),
			'workspaceRecordForDbGuestView' => wp_mem_permissions_evaluate_context([
				'userId' => 9, 'postType' => 'wp_mem_record', 'postStatus' => 'publish',
				'isRecord' => true, 'parentReadable' => true, 'parentGranted' => true, 'parentEditable' => false,
				'coreEdit' => false, 'coreRead' => false,
			]),
			'attPrivatePageAuthorizedReader' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 10, 'parentType' => 'page', 'parentStatus' => 'private',
				'userId' => 3, 'canAccessAttachment' => true,
			]),
			'attPrivatePageDeniedReader' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 10, 'parentType' => 'page', 'parentStatus' => 'private',
				'userId' => 3, 'canAccessAttachment' => false,
			]),
			'attPrivatePageEditCapPassthrough' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'edit_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 10, 'parentType' => 'page', 'parentStatus' => 'private',
				'userId' => 3, 'canAccessAttachment' => true,
			]),
			'attPrivateStatusPassthrough' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'private',
				'parentId' => 10, 'parentType' => 'page', 'parentStatus' => 'private',
				'userId' => 3, 'canAccessAttachment' => true,
			]),
			'attPublicPageNormalUserPassthrough' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 10, 'parentType' => 'page', 'parentStatus' => 'publish',
				'userId' => 3, 'isScopedGuest' => false, 'canAccessAttachment' => true,
			]),
			'attPublicPageUnsharedScopedGuestDenied' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 10, 'parentType' => 'page', 'parentStatus' => 'publish',
				'userId' => 9, 'isScopedGuest' => true, 'canAccessAttachment' => false,
			]),
			'attRecordAuthorizedReader' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 55, 'parentType' => 'wp_mem_record', 'parentStatus' => 'publish',
				'userId' => 3, 'canAccessAttachment' => true,
			]),
			'attRecordUnauthorizedReaderDenied' => wp_mem_permissions_attachment_cap_decision([
				'cap' => 'read_post', 'postType' => 'attachment', 'postStatus' => 'inherit',
				'parentId' => 55, 'parentType' => 'wp_mem_record', 'parentStatus' => 'publish',
				'userId' => 3, 'canAccessAttachment' => false,
			]),
		], JSON_THROW_ON_ERROR);
	`);

	assert.equal(cases.creatorDraftWithDbEdit.level, 'edit');
	assert.equal(cases.creatorDraftWithDbEdit.access.read, true);
	assert.equal(cases.creatorDraftWithDbEdit.access.edit, true);
	assert.equal(cases.creatorDraftWithDbEdit.access.manage, false);
	assert.equal(cases.creatorDraftWithDbEdit.access.share, false);

	assert.equal(cases.creatorDraftAfterDowngradeToView.level, 'none');
	assert.equal(cases.creatorDraftAfterDowngradeToView.access.read, false);
	assert.equal(cases.creatorDraftAfterDowngradeToView.access.edit, false);

	assert.equal(cases.otherUsersDraftHiddenDespiteDbEdit.level, 'none');
	assert.equal(cases.otherUsersDraftHiddenDespiteDbEdit.access.read, false);

	assert.equal(cases.privateRecordViewGrantNotEscalatedByDbEdit.level, 'read');
	assert.equal(cases.privateRecordViewGrantNotEscalatedByDbEdit.access.read, true);
	assert.equal(cases.privateRecordViewGrantNotEscalatedByDbEdit.access.edit, false);

	assert.equal(cases.workspaceRecordForDbGuestView.level, 'read');
	assert.equal(cases.workspaceRecordForDbGuestView.access.read, true);
	assert.equal(cases.workspaceRecordForDbGuestView.access.edit, false);
	assert.equal(cases.workspaceRecordForDbGuestView.access.comment, false);

	assert.equal(cases.attPrivatePageAuthorizedReader, 'allow');
	assert.equal(cases.attPrivatePageDeniedReader, 'deny');
	assert.equal(cases.attPrivatePageEditCapPassthrough, 'passthrough');
	assert.equal(cases.attPrivateStatusPassthrough, 'passthrough');
	assert.equal(cases.attPublicPageNormalUserPassthrough, 'passthrough');
	assert.equal(cases.attPublicPageUnsharedScopedGuestDenied, 'deny');
	assert.equal(cases.attRecordAuthorizedReader, 'allow');
	assert.equal(cases.attRecordUnauthorizedReaderDenied, 'deny');
});
