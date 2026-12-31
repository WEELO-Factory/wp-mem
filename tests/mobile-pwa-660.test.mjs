import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const pwaPhp = join(root, 'includes', 'pwa.php');

function runPwaPhp(code, payload = {}) {
    const output = execFileSync(
        'php',
        [
            '-r',
            `
            define('ABSPATH', $argv[1] . '/');
            require $argv[2];
            $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            ${code}
            `,
            root,
            pwaPhp,
        ],
        { input: JSON.stringify(payload), encoding: 'utf8' },
    );
    return JSON.parse(output);
}

function readPngDimensions(filePath) {
    const buf = readFileSync(filePath);
    assert.equal(buf.subarray(0, 8).toString('hex'), '89504e470d0a1a0a', `${filePath} must have a valid PNG signature`);
    return {
        width: buf.readUInt32BE(16),
        height: buf.readUInt32BE(20),
    };
}

test('#660 builds manifest payload for root and subdirectory installs with bundled fallback PNG icons', () => {
    const result = runPwaPhp(`
        echo json_encode(array(
            'root' => wp_mem_pwa_build_manifest(array(
                'siteName'  => 'Team Notes',
                'homeUrl'   => 'https://notes.example.test/',
                'pluginUrl' => 'https://notes.example.test/wp-content/plugins/wp-mem/',
            )),
            'subdir' => wp_mem_pwa_build_manifest(array(
                'siteName'  => 'Alice &amp; Bob&#039;s Engineering Knowledge Base',
                'homeUrl'   => 'https://example.test/team/wiki',
                'pluginUrl' => 'https://example.test/team/wiki/wp-content/plugins/wp-mem',
            )),
            'utf8TrailingByte' => wp_mem_pwa_build_manifest(array(
                'siteName'  => 'Team Notes À Extraordinary Workspace',
                'homeUrl'   => 'https://notes.example.test/',
                'pluginUrl' => 'https://notes.example.test/wp-content/plugins/wp-mem/',
            )),
            'emDash' => wp_mem_pwa_build_manifest(array(
                'siteName'  => 'Team Notes — Extraordinary Workspace',
                'homeUrl'   => 'https://notes.example.test/',
                'pluginUrl' => 'https://notes.example.test/wp-content/plugins/wp-mem/',
            )),
            'empty' => wp_mem_pwa_build_manifest(array(
                'siteName'  => '   ',
                'homeUrl'   => 'https://blank.example.test',
                'pluginUrl' => 'https://blank.example.test/wp-content/plugins/wp-mem/',
            )),
        ), JSON_THROW_ON_ERROR);
    `);

    assert.equal(result.root.name, 'Team Notes');
    assert.equal(result.root.short_name, 'Team Notes');
    assert.equal(result.root.start_url, 'https://notes.example.test/');
    assert.equal(result.root.scope, 'https://notes.example.test/');
    assert.equal(result.root.display, 'standalone');
    assert.equal(result.root.background_color, '#ffffff');
    assert.equal(result.root.theme_color, '#ffffff');
    assert.deepEqual(result.root.icons, [
        {
            src: 'https://notes.example.test/wp-content/plugins/wp-mem/assets/icons/icon-180.png',
            sizes: '180x180',
            type: 'image/png',
            purpose: 'any',
        },
        {
            src: 'https://notes.example.test/wp-content/plugins/wp-mem/assets/icons/icon-192.png',
            sizes: '192x192',
            type: 'image/png',
            purpose: 'any',
        },
        {
            src: 'https://notes.example.test/wp-content/plugins/wp-mem/assets/icons/icon-512.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'any',
        },
    ]);

    assert.equal(result.subdir.name, "Alice & Bob's Engineering Knowledge Base");
    assert.ok(result.subdir.short_name.length <= 15);
    assert.equal(result.subdir.short_name, "Alice & Bob's");
    assert.equal(result.subdir.start_url, 'https://example.test/team/wiki/');
    assert.equal(result.subdir.scope, 'https://example.test/team/wiki/');
    assert.equal(
        result.subdir.icons[1].src,
        'https://example.test/team/wiki/wp-content/plugins/wp-mem/assets/icons/icon-192.png',
    );

    assert.equal(result.utf8TrailingByte.short_name, 'Team Notes À');
    assert.equal(result.emDash.short_name, 'Team Notes');

    assert.equal(result.empty.name, 'wp-mem');
    assert.equal(result.empty.short_name, 'wp-mem');

    for (const size of [180, 192, 512]) {
        const iconPath = join(root, 'assets', 'icons', `icon-${size}.png`);
        assert.equal(existsSync(iconPath), true, `bundled icon-${size}.png must exist`);
        assert.deepEqual(readPngDimensions(iconPath), { width: size, height: size });
    }
});

test('#660 prefers WordPress Site Icon URLs when configured and never includes private workspace fields', () => {
    const manifest = runPwaPhp(`
        echo json_encode(wp_mem_pwa_build_manifest(array(
            'siteName'    => 'Private Wiki',
            'homeUrl'     => 'https://wiki.example.test/',
            'pluginUrl'   => 'https://wiki.example.test/wp-content/plugins/wp-mem/',
            'siteIcon192' => 'https://wiki.example.test/wp-content/uploads/icon-192.webp?v=2',
            'siteIcon512' => 'https://wiki.example.test/wp-content/uploads/icon-512.jpg?v=2',
            'pages'       => array('Secret page'),
            'userName'    => 'admin',
        )), JSON_THROW_ON_ERROR);
    `);

    assert.deepEqual(
        Object.keys(manifest).sort(),
        ['background_color', 'display', 'icons', 'name', 'scope', 'short_name', 'start_url', 'theme_color'],
    );
    assert.deepEqual(manifest.icons, [
        {
            src: 'https://wiki.example.test/wp-content/uploads/icon-192.webp?v=2',
            sizes: '192x192',
            type: 'image/webp',
            purpose: 'any',
        },
        {
            src: 'https://wiki.example.test/wp-content/uploads/icon-512.jpg?v=2',
            sizes: '512x512',
            type: 'image/jpeg',
            purpose: 'any',
        },
    ]);
    assert.equal(JSON.stringify(manifest).includes('Secret page'), false);
    assert.equal(JSON.stringify(manifest).includes('admin'), false);
});

test('#660 detects manifest requests strictly on GET and HEAD with wp_mem_manifest=1', () => {
    const result = runPwaPhp(`
        echo json_encode(array(
            'getValid'    => wp_mem_pwa_is_manifest_request(array('wp_mem_manifest' => '1'), 'GET'),
            'headValid'   => wp_mem_pwa_is_manifest_request(array('wp_mem_manifest' => '1'), 'HEAD'),
            'postDenied'  => wp_mem_pwa_is_manifest_request(array('wp_mem_manifest' => '1'), 'POST'),
            'zeroDenied'  => wp_mem_pwa_is_manifest_request(array('wp_mem_manifest' => '0'), 'GET'),
            'otherDenied' => wp_mem_pwa_is_manifest_request(array('wp_mem_manifest' => '2'), 'GET'),
            'arrayDenied' => wp_mem_pwa_is_manifest_request(array('wp_mem_manifest' => array('1')), 'GET'),
            'missing'     => wp_mem_pwa_is_manifest_request(array(), 'GET'),
            'rootUrl'     => wp_mem_pwa_manifest_url('https://notes.example.test/'),
            'subdirUrl'   => wp_mem_pwa_manifest_url('https://example.test/sub'),
        ), JSON_THROW_ON_ERROR);
    `);

    assert.equal(result.getValid, true);
    assert.equal(result.headValid, true);
    assert.equal(result.postDenied, false);
    assert.equal(result.zeroDenied, false);
    assert.equal(result.otherDenied, false);
    assert.equal(result.arrayDenied, false);
    assert.equal(result.missing, false);
    assert.equal(result.rootUrl, 'https://notes.example.test/?wp_mem_manifest=1');
    assert.equal(result.subdirUrl, 'https://example.test/sub/?wp_mem_manifest=1');
});

test('#660 renders iOS Home Screen head tags with fallback apple-touch-icon only when no Site Icon is set', () => {
    const result = runPwaPhp(`
        function esc_url(string $url): string { return htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); }
        function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }

        ob_start();
        wp_mem_pwa_render_head_tags(array(
            'siteName'    => 'Ops &amp; Docs',
            'homeUrl'     => 'https://example.test/wiki/',
            'pluginUrl'   => 'https://example.test/wiki/wp-content/plugins/wp-mem/',
            'hasSiteIcon' => false,
        ));
        $without_icon = ob_get_clean();

        ob_start();
        wp_mem_pwa_render_head_tags(array(
            'siteName'    => 'Ops &amp; Docs',
            'homeUrl'     => 'https://example.test/wiki/',
            'pluginUrl'   => 'https://example.test/wiki/wp-content/plugins/wp-mem/',
            'hasSiteIcon' => true,
        ));
        $with_icon = ob_get_clean();

        echo json_encode(array(
            'withoutIcon' => $without_icon,
            'withIcon'    => $with_icon,
        ), JSON_THROW_ON_ERROR);
    `);

    assert.match(
        result.withoutIcon,
        /<link rel="manifest" href="https:\/\/example\.test\/wiki\/\?wp_mem_manifest=1" crossorigin="use-credentials">/,
    );
    assert.match(result.withoutIcon, /<meta name="apple-mobile-web-app-capable" content="yes">/);
    assert.match(result.withoutIcon, /<meta name="mobile-web-app-capable" content="yes">/);
    assert.match(result.withoutIcon, /<meta name="apple-mobile-web-app-status-bar-style" content="default">/);
    assert.match(result.withoutIcon, /<meta name="apple-mobile-web-app-title" content="Ops &amp; Docs">/);
    assert.match(result.withoutIcon, /<meta name="theme-color" content="#ffffff">/);
    assert.match(
        result.withoutIcon,
        /<link rel="apple-touch-icon" sizes="180x180" href="https:\/\/example\.test\/wiki\/wp-content\/plugins\/wp-mem\/assets\/icons\/icon-180\.png">/,
    );

    assert.match(
        result.withIcon,
        /<link rel="manifest" href="https:\/\/example\.test\/wiki\/\?wp_mem_manifest=1" crossorigin="use-credentials">/,
    );
    assert.equal(result.withIcon.includes('apple-touch-icon'), false);
});

test('#660 resolves dynamic theme-color across Light, Dark, System, contrast, and restricted appearance states', () => {
    const result = runPwaPhp(`
        echo json_encode(array(
            'lightOsDark'      => wp_mem_pwa_resolve_theme_color('light', true),
            'darkOsLight'      => wp_mem_pwa_resolve_theme_color('dark', false),
            'systemOsLight'    => wp_mem_pwa_resolve_theme_color('system', false),
            'systemOsDark'     => wp_mem_pwa_resolve_theme_color('system', true),
            'darkMoreContrast' => wp_mem_pwa_resolve_theme_color('dark', true, true, false, true),
            'darkHighContrast' => wp_mem_pwa_resolve_theme_color('dark', true, false, true, true),
            'darkDenied'       => wp_mem_pwa_resolve_theme_color('dark', true, false, false, false),
        ), JSON_THROW_ON_ERROR);
    `);

    assert.deepEqual(result, {
        lightOsDark: '#ffffff',
        darkOsLight: '#141517',
        systemOsLight: '#ffffff',
        systemOsDark: '#141517',
        darkMoreContrast: '#ffffff',
        darkHighContrast: '#ffffff',
        darkDenied: '#ffffff',
    });
});

test('#660 workspace template and frame stylesheet declare viewport-fit, overscroll containment, and safe-area rules', () => {
    const template = readFileSync(join(root, 'includes', 'templates', 'workspace.php'), 'utf8');
    const css = readFileSync(join(root, 'assets', 'admin', 'frame.css'), 'utf8');

    assert.match(template, /viewport-fit=cover/);
    assert.match(template, /wp_mem_pwa_render_head_tags/);
    assert.match(template, /meta\[name="theme-color"\]/);
    assert.match(template, /#141517/);
    assert.match(template, /#ffffff/);
    assert.equal(template.includes('serviceWorker'), false);

    assert.match(css, /html,\s*body\.wp-mem-workspace\s*\{[^}]*overscroll-behavior:\s*none;/);
    assert.match(css, /#wm-sidebar \.wm-destinations\s*\{[^}]*overscroll-behavior-y:\s*contain;/);
    assert.match(css, /#wm-content\s*\{[^}]*overscroll-behavior-y:\s*contain;/);
    assert.match(css, /env\(safe-area-inset-top/);
    assert.match(css, /env\(safe-area-inset-right/);
    assert.match(css, /env\(safe-area-inset-bottom/);
    assert.match(css, /env\(safe-area-inset-left/);
    assert.match(css, /\[dir="rtl"\]\s*\{[^}]*--wm-safe-inline-start:\s*env\(safe-area-inset-right/);
    assert.match(css, /\.components-modal__frame\s*\{[^}]*safe-area-inset-bottom/);
    const cssWithoutSidebarModal = css.replace(/[^\n]*\.wm-sidebar-modal[^{]*\{[^}]*\}/gs, '');
    assert.doesNotMatch(cssWithoutSidebarModal, /\.components-modal__header\s*\{[^}]*(?:safe-area-inset|--wm-safe-inline)/);
    assert.match(css, /#wp-mem-root \.wm-toolbar\s*\{[^}]*safe-area-inset-top/);
    assert.match(css, /#wm-admin\s*\{[^}]*safe-area-inset-bottom/);
    assert.match(css, /#wp-mem-root \.wm-notifications\s*\{[^}]*safe-area-inset-bottom/);
});
