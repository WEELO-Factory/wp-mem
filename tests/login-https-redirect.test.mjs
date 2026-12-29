import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const loginModule = fileURLToPath(new URL('../includes/login.php', import.meta.url));
const loginSource = readFileSync(loginModule, 'utf8');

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

const httpsSite = {
    homeUrl: 'https://workspace.example/',
    adminUrl: 'https://workspace.example/wp-admin/',
    siteUrl: 'https://workspace.example/',
};

function assertHttpsUrl(url, label) {
    assert.equal(typeof url, 'string', `${label} must return a string URL`);
    assert.equal(url.startsWith('https://'), true, `${label} must stay on HTTPS, got ${url}`);
    assert.equal(url.toLowerCase().includes('http://'), false, `${label} must not contain http://, got ${url}`);
}

test('#637 HTTP redirects on an HTTPS site resolve to the HTTPS site origin', () => {
    const results = runPhp(
        `echo json_encode([
            'httpDefault' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'http://workspace.example/?page_id=7',
            ]),
            'httpTlsPort' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'http://workspace.example:443/?page_id=7',
            ]),
            'httpsDefault' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'https://workspace.example/?page_id=7',
            ]),
            'httpsExplicitTlsPort' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'https://workspace.example:443/wp-admin/edit.php',
            ]),
            'httpAdminTlsPort' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'http://workspace.example:443/wp-admin/plugins.php',
            ]),
            'originHelper' => wp_mem_login_origin(wp_mem_login_parse_base($input['base']['homeUrl'])),
        ], JSON_THROW_ON_ERROR);`,
        { base: httpsSite }
    );

    assert.equal(results.originHelper, 'https://workspace.example');

    for (const [name, outcome] of Object.entries({
        httpDefault: results.httpDefault,
        httpTlsPort: results.httpTlsPort,
        httpsDefault: results.httpsDefault,
    })) {
        assert.equal(outcome.valid, true, `${name} should be accepted`);
        assert.equal(outcome.reason, '');
        assert.equal(outcome.surface, 'workspace');
        assert.equal(outcome.url, 'https://workspace.example/?page_id=7');
        assertHttpsUrl(outcome.url, name);
    }

    assert.equal(results.httpsExplicitTlsPort.valid, true);
    assert.equal(results.httpsExplicitTlsPort.surface, 'native');
    assert.equal(results.httpsExplicitTlsPort.url, 'https://workspace.example/wp-admin/edit.php');
    assertHttpsUrl(results.httpsExplicitTlsPort.url, 'httpsExplicitTlsPort');

    assert.equal(results.httpAdminTlsPort.valid, true);
    assert.equal(results.httpAdminTlsPort.surface, 'native');
    assert.equal(results.httpAdminTlsPort.url, 'https://workspace.example/wp-admin/plugins.php');
    assertHttpsUrl(results.httpAdminTlsPort.url, 'httpAdminTlsPort');
});

test('#637 scheme-relative, off-site and mismatched-port redirects keep their current rejections', () => {
    const cases = {
        schemeRelative: '//evil.example/phish',
        schemeRelativeSameHost: '//workspace.example/',
        offSiteHttp: 'http://evil.example/phish',
        offSiteHttps: 'https://evil.example/phish',
        httpWrongPort: 'http://workspace.example:80/',
        httpsWrongPort: 'https://workspace.example:8443/',
        httpOtherPort: 'http://workspace.example:8080/',
    };

    const results = runPhp(
        `$out = [];
        foreach ($input['cases'] as $name => $url) {
            $out[$name] = wp_mem_login_resolve_destination($input['base'] + ['redirect' => $url]);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);`,
        { base: httpsSite, cases }
    );

    for (const [name, outcome] of Object.entries(results)) {
        assert.equal(outcome.valid, false, `${name} must be rejected`);
        assert.equal(outcome.url, 'https://workspace.example/');
        assert.equal(outcome.reason, 'off_site_redirect', `${name} must keep off_site_redirect`);
        assertHttpsUrl(outcome.url, name);
    }
});

test('#637 login, recovery and checkemail resolvers never emit http:// on an HTTPS site', () => {
    const results = runPhp(
        `echo json_encode([
            'loginHttp' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'http://workspace.example:443/?page_id=3',
                'requested' => 'http://workspace.example:443/?page_id=3',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'workspace',
            ]),
            'loginHttpDefaultPort' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'http://workspace.example/?page_id=3',
                'requested' => 'http://workspace.example/?page_id=3',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'workspace',
            ]),
            'loginHttps' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://workspace.example/?page_id=3',
                'requested' => 'https://workspace.example/?page_id=3',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'workspace',
            ]),
            'loginSchemeRelative' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => '//evil.example/phish',
                'requested' => '//evil.example/phish',
                'authenticated' => true,
                'canRead' => true,
                'userMode' => 'workspace',
            ]),
            'loginOffsite' => wp_mem_login_resolve_login_redirect($input['base'] + [
                'destination' => 'https://evil.example/phish',
                'requested' => 'https://evil.example/phish',
                'authenticated' => false,
            ]),
            'screenHttp' => wp_mem_login_resolve_screen_login_url($input['base'] + [
                'loginUrl' => 'https://workspace.example/wp-login.php',
                'redirect' => '',
                'requestedRedirect' => 'http://workspace.example:443/?page_id=4',
            ]),
            'lostHttp' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'http://workspace.example/?page_id=5',
            ]),
            'lostHttpTlsPort' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'http://workspace.example:443/?page_id=5',
            ]),
            'lostHttps' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'https://workspace.example/?page_id=5',
            ]),
            'lostCheckemailHttpPort' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'http://workspace.example:443/wp-login.php?checkemail=confirm&redirect_to=' . rawurlencode('http://workspace.example:443/?page_id=5'),
            ]),
            'lostCheckemailHttpDefault' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'http://workspace.example/wp-login.php?checkemail=confirm&redirect_to=' . rawurlencode('http://workspace.example/?page_id=5'),
            ]),
            'lostCheckemailHttps' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'https://workspace.example/wp-login.php?checkemail=confirm&redirect_to=' . rawurlencode('https://workspace.example/?page_id=5'),
            ]),
            'lostCheckemailOffsite' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => 'https://evil.example/wp-login.php?checkemail=confirm&redirect_to=https://workspace.example/',
            ]),
            'lostSchemeRelative' => wp_mem_login_lostpassword_redirect_value($input['base'] + [
                'requested' => '//evil.example/phish',
            ]),
            'actionsHttp' => wp_mem_login_build_actions($input['base'] + [
                'redirect' => 'http://workspace.example:443/?page_id=8',
                'allowInvitation' => false,
            ]),
        ], JSON_THROW_ON_ERROR);`,
        { base: httpsSite }
    );

    assert.equal(results.loginHttp, 'https://workspace.example/?page_id=3');
    assert.equal(results.loginHttpDefaultPort, 'https://workspace.example/?page_id=3');
    assert.equal(results.loginHttps, 'https://workspace.example/?page_id=3');
    assert.equal(results.loginSchemeRelative, 'https://workspace.example/');
    assert.equal(results.loginOffsite, '');
    assert.equal(
        results.screenHttp,
        'https://workspace.example/wp-login.php?redirect_to=https%3A%2F%2Fworkspace.example%2F%3Fpage_id%3D4'
    );

    for (const name of ['lostHttp', 'lostHttpTlsPort', 'lostHttps', 'lostCheckemailHttpPort', 'lostCheckemailHttpDefault', 'lostCheckemailHttps']) {
        assert.match(results[name], /^https:\/\/workspace\.example\/wp-login\.php\?/);
        assert.match(results[name], /checkemail=confirm/);
        assert.match(results[name], /redirect_to=https%3A%2F%2Fworkspace\.example%2F%3Fpage_id%3D5/);
        assertHttpsUrl(results[name], name);
        assert.equal(decodeURIComponent(results[name]).includes('http://'), false, `${name} nested redirect must be HTTPS`);
    }

    assert.equal(results.lostCheckemailOffsite, '');
    assert.equal(results.lostSchemeRelative, '');

    assert.equal(results.actionsHttp.valid, true);
    assert.equal(results.actionsHttp.destination.url, 'https://workspace.example/?page_id=8');
    assertHttpsUrl(results.actionsHttp.destination.url, 'actions destination');
    assertHttpsUrl(results.actionsHttp.loginUrl, 'actions loginUrl');
    assertHttpsUrl(results.actionsHttp.recoveryUrl, 'actions recoveryUrl');
    assertHttpsUrl(results.actionsHttp.workspaceUrl, 'actions workspaceUrl');
    assertHttpsUrl(results.actionsHttp.nativeUrl, 'actions nativeUrl');

    for (const [name, value] of Object.entries(results)) {
        if (typeof value === 'string' && value !== '') {
            assertHttpsUrl(value, name);
        }
    }
});

test('#637 redirect builders use the shared site origin helper and never copy a supplied scheme', () => {
    assert.match(loginSource, /function wp_mem_login_origin\s*\(/);
    assert.match(loginSource, /function wp_mem_login_redirect_matches_origin\s*\(/);

    const resolveStart = loginSource.indexOf('function wp_mem_login_resolve_destination');
    const resolveEnd = loginSource.indexOf('function wp_mem_login_build_actions');
    const lostStart = loginSource.indexOf('function wp_mem_login_lostpassword_redirect_value');
    const lostEnd = loginSource.indexOf('function wp_mem_login_recovery_url');
    assert.ok(resolveStart >= 0 && resolveEnd > resolveStart);
    assert.ok(lostStart >= 0 && lostEnd > lostStart);

    const resolveBody = loginSource.slice(resolveStart, resolveEnd);
    const lostBody = loginSource.slice(lostStart, lostEnd);

    assert.match(resolveBody, /wp_mem_login_origin\s*\(/);
    assert.match(resolveBody, /wp_mem_login_redirect_matches_origin\s*\(/);
    assert.match(lostBody, /wp_mem_login_redirect_matches_origin\s*\(/);
    assert.match(resolveBody, /\$origin\s*=\s*wp_mem_login_origin\s*\(/);
    assert.doesNotMatch(resolveBody, /\$origin\s*=\s*strtolower\(\s*\$parts\['scheme'\]/);
    assert.doesNotMatch(lostBody, /\$scheme\s*=\s*strtolower\(\s*\$parts\['scheme'\]/);
    assert.doesNotMatch(loginSource, /strtolower\(\s*\$parts\['scheme'\]\s*\)\s*\.\s*':\/\/'/);
});

test('#637 an HTTP site keeps HTTP origins and still rejects HTTPS upgrades of the wrong port', () => {
    const httpSite = {
        homeUrl: 'http://workspace.example/',
        adminUrl: 'http://workspace.example/wp-admin/',
        siteUrl: 'http://workspace.example/',
    };
    const results = runPhp(
        `echo json_encode([
            'httpLocal' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'http://workspace.example/?page_id=9',
            ]),
            'httpsLocal' => wp_mem_login_resolve_destination($input['base'] + [
                'redirect' => 'https://workspace.example/?page_id=9',
            ]),
            'originHelper' => wp_mem_login_origin(wp_mem_login_parse_base($input['base']['homeUrl'])),
        ], JSON_THROW_ON_ERROR);`,
        { base: httpSite }
    );

    assert.equal(results.originHelper, 'http://workspace.example');
    assert.equal(results.httpLocal.valid, true);
    assert.equal(results.httpLocal.url, 'http://workspace.example/?page_id=9');
    assert.equal(results.httpsLocal.valid, false);
    assert.equal(results.httpsLocal.reason, 'off_site_redirect');
    assert.equal(results.httpsLocal.url, 'http://workspace.example/');
});
