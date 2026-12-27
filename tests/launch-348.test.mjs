import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const loginModule = fileURLToPath(new URL('../includes/login.php', import.meta.url));

function runPhp(code, input = {}) {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', dirname($argv[1]) . '/');
            require $argv[1];
            $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
            loginModule,
        ],
        { input: JSON.stringify(input), encoding: 'utf8' }
    );
    return JSON.parse(output);
}

const baseSite = {
    homeUrl: 'https://workspace.example/',
    adminUrl: 'https://workspace.example/wp-admin/',
    siteUrl: 'https://workspace.example/',
};

test('#348 workspace versus native destinations resolve to safe local URLs', () => {
    const results = runPhp(
        `echo json_encode([
            'defaultWorkspace' => wp_mem_login_resolve_destination($input['base'] + ['destination' => 'default', 'fallback' => 'workspace']),
            'defaultNative'    => wp_mem_login_resolve_destination($input['base'] + ['destination' => 'default', 'fallback' => 'native']),
            'explicitWorkspace'=> wp_mem_login_resolve_destination($input['base'] + ['destination' => 'workspace']),
            'explicitNative'   => wp_mem_login_resolve_destination($input['base'] + ['destination' => 'native']),
            'localDoc'         => wp_mem_login_resolve_destination($input['base'] + ['redirect' => 'https://workspace.example/?page_id=42']),
            'localAdmin'       => wp_mem_login_resolve_destination($input['base'] + ['redirect' => 'https://workspace.example/wp-admin/plugins.php?page=wp-mem-settings']),
            'relativeAdmin'    => wp_mem_login_resolve_destination($input['base'] + ['redirect' => '/wp-admin/edit.php']),
            'mismatch'         => wp_mem_login_resolve_destination($input['base'] + ['destination' => 'workspace', 'redirect' => 'https://workspace.example/wp-admin/index.php']),
        ], JSON_THROW_ON_ERROR);`,
        { base: baseSite }
    );

    assert.equal(results.defaultWorkspace.valid, true);
    assert.equal(results.defaultWorkspace.surface, 'workspace');
    assert.equal(results.defaultWorkspace.url, 'https://workspace.example/');

    assert.equal(results.defaultNative.valid, true);
    assert.equal(results.defaultNative.surface, 'native');
    assert.equal(results.defaultNative.url, 'https://workspace.example/wp-admin/index.php');

    assert.equal(results.explicitWorkspace.surface, 'workspace');
    assert.equal(results.explicitWorkspace.url, 'https://workspace.example/');
    assert.equal(results.explicitNative.surface, 'native');
    assert.equal(results.explicitNative.url, 'https://workspace.example/wp-admin/index.php');

    assert.equal(results.localDoc.valid, true);
    assert.equal(results.localDoc.surface, 'workspace');
    assert.equal(results.localDoc.url, 'https://workspace.example/?page_id=42');

    assert.equal(results.localAdmin.valid, true);
    assert.equal(results.localAdmin.surface, 'native');
    assert.equal(results.localAdmin.url, 'https://workspace.example/wp-admin/plugins.php?page=wp-mem-settings');

    assert.equal(results.relativeAdmin.valid, true);
    assert.equal(results.relativeAdmin.surface, 'native');
    assert.equal(results.relativeAdmin.url, 'https://workspace.example/wp-admin/edit.php');

    assert.equal(results.mismatch.valid, false);
    assert.equal(results.mismatch.reason, 'destination_mismatch');
});

test('#348 allowed invitation parameters are preserved while unknown or malformed values are dropped', () => {
    const results = runPhp(
        `echo json_encode([
            'inviteWithPage'  => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'https://workspace.example/?wp_mem_page=42&wp_mem_invite=abcdef1234567890&utm_source=mail&next=https://evil.test',
                'allowInvitation' => true,
            ]),
            'shareWithPage'   => wp_mem_login_resolve_destination($input['base'] + [
                'params' => ['wp_mem_page' => '17', 'wp_mem_share' => 'share_token_98765', 'extra' => 'ignored'],
                'allowInvitation' => true,
            ]),
            'invitePrecedence'=> wp_mem_login_invitation_params([
                'wp_mem_page' => '9',
                'wp_mem_invite' => 'invite_token_1111',
                'wp_mem_share' => 'share_token_2222',
            ]),
            'malformedTokens' => [
                wp_mem_login_invitation_params(['wp_mem_page' => '42', 'wp_mem_invite' => '']),
                wp_mem_login_invitation_params(['wp_mem_page' => '42', 'wp_mem_invite' => 'bad token!']),
                wp_mem_login_invitation_params(['wp_mem_page' => '42', 'wp_mem_share' => '../etc/passwd']),
                wp_mem_login_invitation_params(['wp_mem_page' => '42']),
                wp_mem_login_invitation_params(['wp_mem_page' => ['42'], 'wp_mem_invite' => ['abcdef123456']]),
            ],
            'badPageWithInvite' => wp_mem_login_invitation_params(['wp_mem_page' => '0', 'wp_mem_invite' => 'valid_token_99999']),
            'mcpRejectsInvite'  => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'https://workspace.example/?wp_mem_page=42&wp_mem_invite=abcdef1234567890',
                'allowInvitation' => false,
            ]),
            'mcpOmitsInvite'    => wp_mem_login_resolve_destination($input['base'] + [
                'params' => ['wp_mem_page' => '42', 'wp_mem_invite' => 'abcdef1234567890'],
                'allowInvitation' => false,
            ]),
        ], JSON_THROW_ON_ERROR);`,
        { base: baseSite }
    );

    assert.equal(results.inviteWithPage.valid, true);
    assert.equal(results.inviteWithPage.hasInvitation, true);
    assert.equal(results.inviteWithPage.invitationType, 'invite');
    assert.equal(results.inviteWithPage.pageId, 42);
    assert.equal(results.inviteWithPage.url, 'https://workspace.example/?wp_mem_page=42&wp_mem_invite=abcdef1234567890');

    assert.equal(results.shareWithPage.valid, true);
    assert.equal(results.shareWithPage.invitationType, 'share');
    assert.equal(results.shareWithPage.pageId, 17);
    assert.equal(results.shareWithPage.url, 'https://workspace.example/?wp_mem_page=17&wp_mem_share=share_token_98765');

    assert.deepEqual(results.invitePrecedence, { wp_mem_page: '9', wp_mem_invite: 'invite_token_1111' });
    assert.deepEqual(results.malformedTokens, [[], [], [], [], []]);
    assert.deepEqual(results.badPageWithInvite, { wp_mem_invite: 'valid_token_99999' });

    assert.equal(results.mcpRejectsInvite.valid, false);
    assert.equal(results.mcpRejectsInvite.reason, 'credentials_not_allowed');
    assert.equal(results.mcpRejectsInvite.url, 'https://workspace.example/');

    assert.equal(results.mcpOmitsInvite.valid, true);
    assert.equal(results.mcpOmitsInvite.hasInvitation, false);
    assert.equal(results.mcpOmitsInvite.url, 'https://workspace.example/');
});

test('#348 missing, malformed, credential-bearing and off-site redirects are rejected safely', () => {
    const cases = {
        offSite: 'https://evil.example/phish',
        schemeRelative: '//evil.example/phish',
        wrongPort: 'https://workspace.example:8443/',
        javascriptScheme: 'javascript:alert(1)',
        dataScheme: 'data:text/html,hi',
        credentialsInUrl: 'https://alice:secret@workspace.example/',
        secretQuery: 'https://workspace.example/?key=resetkey123',
        passwordQuery: 'https://workspace.example/?pwd=topsecret',
        loginLoop: 'https://workspace.example/wp-login.php?action=logout',
        controlChars: 'https://workspace.example/\r\nSet-Cookie: a=b',
        traversal: 'https://workspace.example/../other/',
        relativeNoSlash: 'wp-admin/index.php',
    };

    const results = runPhp(
        `$out = [];
        foreach ($input['cases'] as $name => $url) {
            $out[$name] = wp_mem_login_resolve_destination($input['base'] + ['redirect' => $url]);
        }
        $out['invalidDestination'] = wp_mem_login_resolve_destination($input['base'] + ['destination' => 'external']);
        $out['nonStringRedirect']  = wp_mem_login_resolve_destination($input['base'] + ['redirect' => ['https://workspace.example/']]);
        $out['missingRedirect']    = wp_mem_login_resolve_destination($input['base']);
        echo json_encode($out, JSON_THROW_ON_ERROR);`,
        { base: baseSite, cases }
    );

    for (const [name, outcome] of Object.entries(results)) {
        if (name === 'missingRedirect') {
            assert.equal(outcome.valid, true);
            assert.equal(outcome.url, 'https://workspace.example/');
            continue;
        }
        assert.equal(outcome.valid, false, `Expected ${name} to be rejected`);
        assert.equal(outcome.url, 'https://workspace.example/', `Expected ${name} to fall back locally`);
        assert.notEqual(outcome.reason, '', `Expected ${name} to report a rejection reason`);
    }

    assert.equal(results.offSite.reason, 'off_site_redirect');
    assert.equal(results.schemeRelative.reason, 'off_site_redirect');
    assert.equal(results.wrongPort.reason, 'off_site_redirect');
    assert.equal(results.javascriptScheme.reason, 'invalid_scheme');
    assert.equal(results.dataScheme.reason, 'invalid_scheme');
    assert.equal(results.credentialsInUrl.reason, 'credentials_not_allowed');
    assert.equal(results.secretQuery.reason, 'credentials_not_allowed');
    assert.equal(results.passwordQuery.reason, 'credentials_not_allowed');
    assert.equal(results.loginLoop.reason, 'login_loop');
    assert.equal(results.controlChars.reason, 'malformed_redirect');
    assert.equal(results.traversal.reason, 'outside_install_path');
    assert.equal(results.invalidDestination.reason, 'invalid_destination');
});

test('#348 generated login and recovery actions honor WordPress URL filters and contain no credentials', () => {
    const result = runPhp(
        `
        $GLOBALS['filters'] = [];
        function apply_filters($tag, $value, ...$args) {
            if ($tag === 'login_url') {
                return str_replace('/wp-login.php', '/sign-in', $value) . '&pwd=leaked&from_filter=1';
            }
            if ($tag === 'lostpassword_url') {
                return 'https://user:pass@workspace.example/account/recover?action=lostpassword&key=secretkey&source=filter';
            }
            return $value;
        }
        $actions = wp_mem_login_build_actions($input['base'] + [
            'destination' => 'workspace',
            'allowInvitation' => false,
        ]);
        echo json_encode($actions, JSON_THROW_ON_ERROR);
        `,
        { base: baseSite }
    );

    assert.equal(result.valid, true);
    assert.match(result.loginUrl, /^https:\/\/workspace\.example\/sign-in\?/);
    assert.match(result.loginUrl, /from_filter=1/);
    assert.match(result.loginUrl, /redirect_to=https%3A%2F%2Fworkspace\.example%2F/);
    assert.doesNotMatch(result.loginUrl, /pwd=|leaked|@/);

    assert.match(result.recoveryUrl, /^https:\/\/workspace\.example\/account\/recover\?/);
    assert.match(result.recoveryUrl, /source=filter/);
    assert.doesNotMatch(result.recoveryUrl, /user:pass|key=|secretkey/);
});

test('#348 subdirectory installs keep workspace, native, login and recovery URLs scoped to the site path', () => {
    const subdir = {
        homeUrl: 'https://corp.example/team/notes/',
        adminUrl: 'https://corp.example/team/notes/wp-admin/',
        siteUrl: 'https://corp.example/team/notes/',
    };
    const separateCore = {
        homeUrl: 'https://corp.example/notes/',
        adminUrl: 'https://corp.example/wp/wp-admin/',
        siteUrl: 'https://corp.example/wp/',
    };

    const results = runPhp(
        `echo json_encode([
            'validInvite'    => wp_mem_login_resolve_destination($input['subdir'] + [
                'redirect' => 'https://corp.example/team/notes/?wp_mem_page=7&wp_mem_invite=valid_sub_token_99',
                'allowInvitation' => true,
            ]),
            'validRelative'  => wp_mem_login_resolve_destination($input['subdir'] + [
                'redirect' => '/team/notes/wp-admin/edit.php',
            ]),
            'siblingReject'  => wp_mem_login_resolve_destination($input['subdir'] + [
                'redirect' => 'https://corp.example/other-app/',
            ]),
            'prefixCollision'=> wp_mem_login_resolve_destination($input['subdir'] + [
                'redirect' => 'https://corp.example/team/notes-evil/',
            ]),
            'subdirActions'  => wp_mem_login_build_actions($input['subdir'] + ['destination' => 'workspace']),
            'separateCore'   => wp_mem_login_build_actions($input['separateCore'] + ['destination' => 'native']),
            'separateAdmin'  => wp_mem_login_resolve_destination($input['separateCore'] + [
                'redirect' => 'https://corp.example/wp/wp-admin/plugins.php',
            ]),
        ], JSON_THROW_ON_ERROR);`,
        { subdir, separateCore }
    );

    assert.equal(results.validInvite.valid, true);
    assert.equal(results.validInvite.surface, 'workspace');
    assert.equal(results.validInvite.url, 'https://corp.example/team/notes/?wp_mem_page=7&wp_mem_invite=valid_sub_token_99');

    assert.equal(results.validRelative.valid, true);
    assert.equal(results.validRelative.surface, 'native');
    assert.equal(results.validRelative.url, 'https://corp.example/team/notes/wp-admin/edit.php');

    assert.equal(results.siblingReject.valid, false);
    assert.equal(results.siblingReject.reason, 'outside_install_path');
    assert.equal(results.siblingReject.url, 'https://corp.example/team/notes/');

    assert.equal(results.prefixCollision.valid, false);
    assert.equal(results.prefixCollision.reason, 'outside_install_path');

    assert.equal(
        results.subdirActions.loginUrl,
        'https://corp.example/team/notes/wp-login.php?redirect_to=https%3A%2F%2Fcorp.example%2Fteam%2Fnotes%2F'
    );
    assert.equal(
        results.subdirActions.recoveryUrl,
        'https://corp.example/team/notes/wp-login.php?action=lostpassword'
    );

    assert.equal(results.separateAdmin.valid, true);
    assert.equal(results.separateAdmin.surface, 'native');
    assert.equal(
        results.separateCore.loginUrl,
        'https://corp.example/wp/wp-login.php?redirect_to=https%3A%2F%2Fcorp.example%2Fwp%2Fwp-admin%2Findex.php'
    );
    assert.equal(
        results.separateCore.recoveryUrl,
        'https://corp.example/wp/wp-login.php?action=lostpassword'
    );
});

test('#348 login_redirect and lostpassword_redirect hooks preserve safe targets and block off-site URLs', () => {
    const results = runPhp(
        `echo json_encode([
            'standaloneGet' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => '',
                'requested' => '',
                'authenticated' => false,
            ]),
            'offsiteGet' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://evil.example/phish',
                'requested' => 'https://evil.example/phish',
                'authenticated' => false,
            ]),
            'offsitePostWorkspace' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://evil.example/phish',
                'requested' => 'https://evil.example/phish',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'workspace',
            ]),
            'offsitePostNative' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://evil.example/phish',
                'requested' => 'https://evil.example/phish',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'native',
            ]),
            'invitePost' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://workspace.example/?wp_mem_page=5&wp_mem_invite=valid_invite_1234&evil=1',
                'requested' => 'https://workspace.example/?wp_mem_page=5&wp_mem_invite=valid_invite_1234&evil=1',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'workspace',
            ]),
            'lostSafe' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'https://workspace.example/?wp_mem_page=5&wp_mem_invite=valid_invite_1234',
            ]),
            'lostOffsite' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'https://evil.example/phish',
            ]),
            'lostOffsiteCheckemail' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'https://evil.example/wp-login.php?checkemail=confirm&redirect_to=https://workspace.example/',
            ]),
        ], JSON_THROW_ON_ERROR);`,
        { base: baseSite }
    );

    assert.equal(results.standaloneGet, '');
    assert.equal(results.offsiteGet, '');
    assert.equal(results.offsitePostWorkspace, 'https://workspace.example/');
    assert.equal(results.offsitePostNative, 'https://workspace.example/wp-admin/index.php');
    assert.equal(results.invitePost, 'https://workspace.example/?wp_mem_page=5&wp_mem_invite=valid_invite_1234');

    assert.match(results.lostSafe, /^https:\/\/workspace\.example\/wp-login\.php\?/);
    assert.match(results.lostSafe, /checkemail=confirm/);
    assert.match(results.lostSafe, /wp_mem_invite%3Dvalid_invite_1234/);

    assert.equal(results.lostOffsite, '');
    assert.equal(results.lostOffsiteCheckemail, '');
});

test('#69 safe discussion link parameters survive login redirects while malformed values are dropped', () => {
    const results = runPhp(
        `echo json_encode([
            'validComment' => wp_mem_login_discussion_params([
                'wp_mem_page' => '42',
                'wp_mem_scope' => 'comment',
                'wp_mem_thread' => 'comment-15',
                'wp_mem_message' => '19',
                'extra' => 'dropped',
            ]),
            'validNote' => wp_mem_login_workspace_destination([
                'wp_mem_page' => '42',
                'wp_mem_scope' => 'note',
                'wp_mem_thread' => 'note_abc123',
                'wp_mem_message' => 'rep_456',
            ], 'https://workspace.example/'),
            'resolvedRedirect' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'https://workspace.example/?wp_mem_page=42&wp_mem_scope=note&wp_mem_thread=note_abc123&evil=1',
            ]),
            'malformedScope' => wp_mem_login_discussion_params([
                'wp_mem_page' => '42',
                'wp_mem_scope' => 'admin',
                'wp_mem_thread' => 'note_abc123',
            ]),
            'malformedThread' => wp_mem_login_discussion_params([
                'wp_mem_page' => '42',
                'wp_mem_scope' => 'note',
                'wp_mem_thread' => '../bad',
            ]),
        ], JSON_THROW_ON_ERROR);`,
        { base: baseSite }
    );

    assert.deepEqual(results.validComment, {
        wp_mem_page: '42',
        wp_mem_scope: 'comment',
        wp_mem_thread: '15',
        wp_mem_message: '19',
    });
    assert.equal(
        results.validNote,
        'https://workspace.example/?wp_mem_page=42&wp_mem_scope=note&wp_mem_thread=note_abc123&wp_mem_message=rep_456'
    );
    assert.equal(results.resolvedRedirect.valid, true);
    assert.equal(
        results.resolvedRedirect.url,
        'https://workspace.example/?wp_mem_page=42&wp_mem_scope=note&wp_mem_thread=note_abc123'
    );
    assert.deepEqual(results.malformedScope, []);
    assert.deepEqual(results.malformedThread, []);
});

test('#348 post-reset login respects explicit destination precedence and all three opening choices', () => {
    const results = runPhp(
        `echo json_encode([
            'resetNoExplicit' => wp_mem_login_resolve_screen_login_url($input['base'] + [
                'loginUrl' => 'https://workspace.example/wp-login.php',
                'redirect' => '',
                'requestedRedirect' => '',
            ]),
            'resetExplicitInvite' => wp_mem_login_resolve_screen_login_url($input['base'] + [
                'loginUrl' => 'https://workspace.example/wp-login.php',
                'redirect' => '',
                'requestedRedirect' => 'https://workspace.example/?wp_mem_page=11&wp_mem_invite=valid_reset_invite_88&extra=drop',
            ]),
            'resetExplicitNative' => wp_mem_login_resolve_screen_login_url($input['base'] + [
                'loginUrl' => 'https://workspace.example/wp-login.php',
                'redirect' => '',
                'requestedRedirect' => 'https://workspace.example/wp-admin/options-general.php',
            ]),
            'resetOffsiteIgnored' => wp_mem_login_resolve_screen_login_url($input['base'] + [
                'loginUrl' => 'https://workspace.example/wp-login.php',
                'redirect' => '',
                'requestedRedirect' => 'https://evil.example/hijack',
            ]),
            'callerRedirectWins' => wp_mem_login_resolve_screen_login_url($input['base'] + [
                'loginUrl' => 'https://workspace.example/wp-login.php?redirect_to=https%3A%2F%2Fworkspace.example%2Fwp-admin%2F',
                'redirect' => 'https://workspace.example/wp-admin/',
                'requestedRedirect' => 'https://workspace.example/',
            ]),
            'choiceDefaultSiteWorkspace' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => '',
                'requested' => '',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'default',
                'siteDefault' => 'workspace',
            ]),
            'choiceDefaultSiteNative' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => '',
                'requested' => '',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'default',
                'siteDefault' => 'native',
            ]),
            'choiceWorkspaceOverridesNativeSite' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => '',
                'requested' => '',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'workspace',
                'siteDefault' => 'native',
            ]),
            'choiceNativeOverridesWorkspaceSite' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => '',
                'requested' => '',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'native',
                'siteDefault' => 'workspace',
            ]),
            'explicitDocOverridesNativeChoice' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://workspace.example/?page_id=99',
                'requested' => 'https://workspace.example/?page_id=99',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'native',
                'siteDefault' => 'native',
            ]),
            'explicitInviteOverridesNativeChoice' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://workspace.example/?wp_mem_page=11&wp_mem_invite=valid_reset_invite_88',
                'requested' => 'https://workspace.example/?wp_mem_page=11&wp_mem_invite=valid_reset_invite_88',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'native',
                'siteDefault' => 'native',
            ]),
            'explicitAdminOverridesWorkspaceChoice' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://workspace.example/wp-admin/plugins.php',
                'requested' => 'https://workspace.example/wp-admin/plugins.php',
                'authenticated' => true,
                'canRead' => true,
                'personalPreference' => 'workspace',
                'siteDefault' => 'workspace',
            ]),
        ], JSON_THROW_ON_ERROR);`,
        { base: baseSite }
    );

    assert.equal(results.resetNoExplicit, 'https://workspace.example/wp-login.php');
    assert.equal(
        results.resetExplicitInvite,
        'https://workspace.example/wp-login.php?redirect_to=https%3A%2F%2Fworkspace.example%2F%3Fwp_mem_page%3D11%26wp_mem_invite%3Dvalid_reset_invite_88'
    );
    assert.equal(
        results.resetExplicitNative,
        'https://workspace.example/wp-login.php?redirect_to=https%3A%2F%2Fworkspace.example%2Fwp-admin%2Foptions-general.php'
    );
    assert.equal(results.resetOffsiteIgnored, 'https://workspace.example/wp-login.php');
    assert.equal(
        results.callerRedirectWins,
        'https://workspace.example/wp-login.php?redirect_to=https%3A%2F%2Fworkspace.example%2Fwp-admin%2F'
    );

    assert.equal(results.choiceDefaultSiteWorkspace, 'https://workspace.example/');
    assert.equal(results.choiceDefaultSiteNative, 'https://workspace.example/wp-admin/index.php');
    assert.equal(results.choiceWorkspaceOverridesNativeSite, 'https://workspace.example/');
    assert.equal(results.choiceNativeOverridesWorkspaceSite, 'https://workspace.example/wp-admin/index.php');
    assert.equal(results.explicitDocOverridesNativeChoice, 'https://workspace.example/?page_id=99');
    assert.equal(
        results.explicitInviteOverridesNativeChoice,
        'https://workspace.example/?wp_mem_page=11&wp_mem_invite=valid_reset_invite_88'
    );
    assert.equal(results.explicitAdminOverridesWorkspaceChoice, 'https://workspace.example/wp-admin/plugins.php');
});
