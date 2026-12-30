import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('..', import.meta.url));
const lintScript = join(rootDir, 'scripts', 'php-lint-settings.php');
const settingsPhp = join(rootDir, 'includes', 'settings.php');

function runLint(args = []) {
    return spawnSync('php', [lintScript, ...args], {
        cwd: rootDir,
        encoding: 'utf8',
    });
}

function withTempSettings(contents, fn) {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-settings-lint-'));
    const file = join(dir, 'settings.php');
    writeFileSync(file, contents, 'utf8');
    try {
        return fn(file);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
}

test('#650 Settings API lint passes on the migrated settings.php', () => {
    const result = runLint([]);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /Settings API lint passed/);
});

test('#650 Settings API lint fails when an admin_post_*settings* handler is reintroduced', () => {
    const weed = `${readFileSync(settingsPhp, 'utf8')}\nadd_action( 'admin_post_wp_mem_save_settings', 'wp_mem_settings_save' );\n`;
    withTempSettings(weed, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /register_setting\(\)/);
        assert.match(result.stderr, /options\.php/);
        assert.match(result.stderr, /admin_post_\*settings\*/);
    });
});

test('#650 Settings API lint fails when the form action returns to admin-post.php', () => {
    const weed = readFileSync(settingsPhp, 'utf8').replace("admin_url( 'options.php' )", "admin_url( 'admin-post.php' )");
    withTempSettings(weed, (file) => {
        const result = runLint([file]);
        assert.notEqual(result.status, 0, result.stdout);
        assert.match(result.stderr, /register_setting\(\)/);
        assert.match(result.stderr, /options\.php/);
        assert.match(result.stderr, /admin-post\.php/);
    });
});

test('#650 sanitizers keep stored defaults and reject invalid Settings API values', () => {
    const output = spawnSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                $GLOBALS['opts'] = [];
                function __($s) { return $s; }
                function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
                function update_option($k, $v) { $GLOBALS['opts'][$k] = $v; return true; }
                function add_action() {}
                function add_settings_error() {}
                require $argv[1];
                echo json_encode([
                    'modeNative' => wp_mem_sanitize_default_admin_mode('native'),
                    'modeInvalid' => wp_mem_sanitize_default_admin_mode('classic'),
                    'emailTrue' => wp_mem_sanitize_sharing_email_enabled(true),
                    'emailFalse' => wp_mem_sanitize_sharing_email_enabled(false),
                    'emailInvalid' => wp_mem_sanitize_sharing_email_enabled('maybe'),
                    'replyZero' => wp_mem_sanitize_sharing_reply_emails('0'),
                ], JSON_THROW_ON_ERROR);
            `,
            settingsPhp,
        ],
        { encoding: 'utf8' }
    );
    assert.equal(output.status, 0, output.stderr);
    const result = JSON.parse(output.stdout);
    assert.equal(result.modeNative, 'native');
    assert.equal(result.modeInvalid, 'workspace');
    assert.equal(result.emailTrue, '1');
    assert.equal(result.emailFalse, '0');
    assert.equal(result.emailInvalid, '1');
    assert.equal(result.replyZero, '0');
});
