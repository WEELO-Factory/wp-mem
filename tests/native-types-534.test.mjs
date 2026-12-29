import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { WORDPRESS_ARCHIVE, extract } from './e2e/setup.mjs';

const root = fileURLToPath(new URL('..', import.meta.url));

function runPhp(script) {
    return execFileSync('php', ['-r', script, root], {
        encoding: 'utf8',
        cwd: root,
    });
}

test('#534 login_redirect still accepts a non-user object and a missing REST status', () => {
    const output = runPhp(`
        define('ABSPATH', $argv[1] . '/');
        function add_action() {}
        function add_filter() {}
        function apply_filters($tag, $value) { return $value; }
        function __($text) { return $text; }
        function admin_url($path = '') { return 'https://demo.invalid/wp-admin/' . $path; }
        function home_url($path = '') { return 'https://demo.invalid/' . ltrim($path, '/'); }
        function site_url($path = '') { return home_url($path); }
        function wp_mem_entry_workspace_url() { return home_url('/'); }
        function current_user_can($cap) { return true; }
        function sanitize_key($text) { return strtolower(preg_replace('/[^a-z0-9_\\-]/', '', (string) $text)); }
        require $argv[1] . '/includes/login.php';
        require $argv[1] . '/includes/transfer.php';
        require $argv[1] . '/includes/databases.php';

        $loose_user = wp_mem_login_filter_redirect(admin_url(), '', new stdClass());
        $null_status = wp_mem_transfer_resolve_import_status(null);
        $null_layout = wp_mem_databases_resolve_layout(null, [['type' => 'text']]);
        echo json_encode([
            'looseUserIsString' => is_string($loose_user),
            'nullStatus' => $null_status,
            'nullLayout' => $null_layout,
        ], JSON_THROW_ON_ERROR);
    `);

    assert.deepEqual(JSON.parse(output), {
        looseUserIsString: true,
        nullStatus: 'draft',
        nullLayout: 'table',
    });
});

test('#534 ability permission callback still denies a non-array input', () => {
    const output = runPhp(`
        define('ABSPATH', $argv[1] . '/');
        function add_action() {}
        function is_user_logged_in() { return true; }
        function current_user_can($cap) { return true; }
        function wp_register_ability_category() {}
        function wp_register_ability($name, $args) { $GLOBALS['captured'] = $args; }
        require $argv[1] . '/includes/abilities.php';
        wp_mem_mcp_register('demo', [1], 'Demo', 'Demo', 'read', [], [], static fn() => []);
        $denied = ($GLOBALS['captured']['permission_callback'])(null);
        $allowed = ($GLOBALS['captured']['permission_callback'])([]);
        echo json_encode(['denied' => $denied, 'allowed' => $allowed], JSON_THROW_ON_ERROR);
    `);

    assert.deepEqual(JSON.parse(output), {
        denied: false,
        allowed: true,
    });
});

test('#534 registered filter callbacks accept null as the first argument', () => {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-filter-null-'));
    try {
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, dir);
        const output = execFileSync(
            'php',
            [fileURLToPath(new URL('./integration/filter-null.php', import.meta.url)), join(dir, 'wordpress')],
            { encoding: 'utf8' },
        );
        assert.match(output, /saw no TypeError/);
    } finally {
        rmSync(dir, { force: true, recursive: true });
    }
});

