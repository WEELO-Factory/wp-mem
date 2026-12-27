import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const moduleFile = fileURLToPath(new URL('../includes/features/347.php', import.meta.url));

function runPhp(fn, payload) {
    const result = execFileSync(
        'php',
        [
            '-r',
            `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];
                $args = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                echo json_encode($argv[2]($args), JSON_THROW_ON_ERROR);
            `,
            moduleFile,
            fn,
        ],
        { input: JSON.stringify(payload), encoding: 'utf8' }
    );
    return JSON.parse(result);
}

const baseAccount = {
    userId: 7,
    canRead: true,
    displayName: 'Original Name',
    storedPreference: '',
    storedAppearance: '',
    siteDefault: 'workspace',
};

test('#347 trims valid display names including Unicode and apostrophes', () => {
    const res = runPhp('wp_mem_account_evaluate_update', {
        current: baseAccount,
        input: { displayName: "  María O'Connor  " },
    });

    assert.equal(res.ok, true);
    assert.deepEqual(res.changed, { displayName: true, openingPreference: false, appearance: false });
    assert.equal(res.account.displayName, "María O'Connor");
    assert.equal(res.account.openingPreference, 'default');
    assert.equal(res.account.effectiveMode, 'workspace');
    assert.equal(res.account.usesSiteDefault, true);
    assert.equal(res.account.appearance, 'system');
});

test('#347 rejects empty, whitespace-only, control-char, HTML, overly long, and non-string display names without mutating the account', () => {
    const invalidNames = [
        ['', 'wp_mem_account_empty_display_name'],
        ['   ', 'wp_mem_account_empty_display_name'],
        ['\t  \t', 'wp_mem_account_empty_display_name'],
        ['Alex\nRivera', 'wp_mem_account_invalid_display_name'],
        ['Alex\rRivera', 'wp_mem_account_invalid_display_name'],
        ['Alex\0Rivera', 'wp_mem_account_invalid_display_name'],
        ['Alex\tRivera', 'wp_mem_account_invalid_display_name'],
        ['<b>Alex</b>', 'wp_mem_account_invalid_display_name'],
        ['<script>alert(1)</script>', 'wp_mem_account_invalid_display_name'],
        ['A'.repeat(251), 'wp_mem_account_display_name_too_long'],
        [42, 'wp_mem_account_invalid_display_name'],
        [null, 'wp_mem_account_invalid_display_name'],
        [['Alex'], 'wp_mem_account_invalid_display_name'],
    ];

    for (const [displayName, expectedCode] of invalidNames) {
        const res = runPhp('wp_mem_account_evaluate_update', {
            current: { ...baseAccount, storedPreference: 'native' },
            input: { displayName, openingPreference: 'workspace' },
        });
        assert.equal(res.ok, false, `Expected rejection for ${JSON.stringify(displayName)}`);
        assert.equal(res.status, 400);
        assert.equal(res.code, expectedCode);
        assert.deepEqual(res.account, {
            userId: 7,
            displayName: 'Original Name',
            openingPreference: 'native',
            effectiveMode: 'native',
            siteDefaultMode: 'workspace',
            usesSiteDefault: false,
            appearance: 'system',
        });
    }
});

test('#347 resolves supported opening preferences and falls back to the site default', () => {
    assert.deepEqual(runPhp('wp_mem_account_evaluate_preference', { stored: false, siteDefault: 'workspace' }), {
        openingPreference: 'default',
        effectiveMode: 'workspace',
        siteDefaultMode: 'workspace',
        usesSiteDefault: true,
    });
    assert.deepEqual(runPhp('wp_mem_account_evaluate_preference', { stored: '', siteDefault: 'native' }), {
        openingPreference: 'default',
        effectiveMode: 'native',
        siteDefaultMode: 'native',
        usesSiteDefault: true,
    });
    assert.deepEqual(runPhp('wp_mem_account_evaluate_preference', { stored: 'workspace', siteDefault: 'native' }), {
        openingPreference: 'workspace',
        effectiveMode: 'workspace',
        siteDefaultMode: 'native',
        usesSiteDefault: false,
    });
    assert.deepEqual(runPhp('wp_mem_account_evaluate_preference', { stored: 'native', siteDefault: 'workspace' }), {
        openingPreference: 'native',
        effectiveMode: 'native',
        siteDefaultMode: 'workspace',
        usesSiteDefault: false,
    });

    const resetToDefault = runPhp('wp_mem_account_evaluate_update', {
        current: { ...baseAccount, storedPreference: 'workspace', siteDefault: 'native' },
        input: { openingPreference: 'default' },
    });
    assert.equal(resetToDefault.ok, true);
    assert.deepEqual(resetToDefault.account, {
        userId: 7,
        displayName: 'Original Name',
        openingPreference: 'default',
        effectiveMode: 'native',
        siteDefaultMode: 'native',
        usesSiteDefault: true,
        appearance: 'system',
    });
});

test('#347 rejects unsupported opening preference values and leaves the original account intact', () => {
    for (const bad of ['admin', 'dashboard', 'WORKSPACE', '', 1, null, ['workspace']]) {
        const res = runPhp('wp_mem_account_evaluate_update', {
            current: { ...baseAccount, storedPreference: 'workspace' },
            input: { displayName: 'Should Not Apply', openingPreference: bad },
        });
        assert.equal(res.ok, false, `Expected rejection for ${JSON.stringify(bad)}`);
        assert.equal(res.status, 400);
        assert.equal(res.code, 'wp_mem_account_invalid_preference');
        assert.equal(res.account.displayName, 'Original Name');
        assert.equal(res.account.openingPreference, 'workspace');
    }
});

test('#347 rejects caller-supplied user IDs, roles, sensitive fields, and empty updates without mutating the account', () => {
    const rejectedCases = [
        [{ userId: 1, displayName: 'Other User' }, 'wp_mem_account_user_override_forbidden'],
        [{ user_id: 2, displayName: 'Other User' }, 'wp_mem_account_user_override_forbidden'],
        [{ ID: 1, displayName: 'Other User' }, 'wp_mem_account_user_override_forbidden'],
        [{ role: 'administrator', displayName: 'Escalated' }, 'wp_mem_account_role_change_forbidden'],
        [{ roles: ['administrator'] }, 'wp_mem_account_role_change_forbidden'],
        [{ capabilities: { manage_options: true } }, 'wp_mem_account_role_change_forbidden'],
        [{ email: 'hijack@example.test' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ user_email: 'hijack@example.test' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ password: 'NewPassword123!' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ user_pass: 'NewPassword123!' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ user_login: 'superadmin' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ reset_key: 'fake-key' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ sessions: [] }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ defaultMode: 'native' }, 'wp_mem_account_sensitive_field_forbidden'],
        [{ unknownFlag: true, displayName: 'Ignored' }, 'wp_mem_account_unsupported_field'],
        [{}, 'wp_mem_account_empty_update'],
    ];

    for (const [input, expectedCode] of rejectedCases) {
        const res = runPhp('wp_mem_account_evaluate_update', {
            current: { ...baseAccount, storedPreference: 'native' },
            input,
        });
        assert.equal(res.ok, false, `Expected rejection for ${JSON.stringify(input)}`);
        assert.equal(res.status, 400);
        assert.equal(res.code, expectedCode);
        assert.equal(res.account.userId, 7);
        assert.equal(res.account.displayName, 'Original Name');
        assert.equal(res.account.openingPreference, 'native');
    }
});

test('#347 denies unauthenticated or non-reading callers without mutating account state', () => {
    for (const current of [
        { ...baseAccount, userId: 0 },
        { ...baseAccount, canRead: false },
    ]) {
        const res = runPhp('wp_mem_account_evaluate_update', {
            current,
            input: { displayName: 'Blocked Update', appearance: 'dark' },
        });
        assert.equal(res.ok, false);
        assert.equal(res.status, 403);
        assert.equal(res.code, 'wp_mem_account_forbidden');
        assert.equal(res.account.displayName, 'Original Name');
        assert.equal(res.account.appearance, 'system');
    }
});

test('#452 scopes the starter pattern footer palette to the embedded dark editor (#463)', () => {
    const css = readFileSync(new URL('../assets/admin/appearance.css', import.meta.url), 'utf8');
    const footer = /^html\[data-wp-mem-scheme="dark"\] \.wp-mem-embed \.editor-start-page-options__modal__actions\s*\{([^{}]+)/m;
    const styles = css.match(footer)?.[1];
    assert.ok(styles, 'Target the action bar only in the embedded editor with resolved dark appearance');
    assert.match(styles, /background-color:\s*var\(--wm-raised\)/);
    assert.match(styles, /border-color:\s*var\(--wm-border\)/);
    assert.match(styles, /color:\s*var\(--wm-text\)/);
});

test('#452 resolves supported appearance values and defaults to system for unset or bad stored data', () => {
    for (const value of ['light', 'dark', 'system']) {
        assert.equal(runPhp('wp_mem_account_resolve_appearance', value), value);
    }
    for (const bad of [null, '', false, true, 0, 1, 'auto', 'DARK', 'Light', ' dark ', ['dark'], { mode: 'dark' }]) {
        assert.equal(
            runPhp('wp_mem_account_resolve_appearance', bad),
            'system',
            `Expected system fallback for ${JSON.stringify(bad)}`
        );
    }
});

test('#452 updates appearance without resetting unrelated fields and rejects invalid values atomically', () => {
    const darkUpdate = runPhp('wp_mem_account_evaluate_update', {
        current: { ...baseAccount, displayName: 'Alex Rivera', storedPreference: 'native', storedAppearance: 'light' },
        input: { appearance: 'dark' },
    });
    assert.equal(darkUpdate.ok, true);
    assert.deepEqual(darkUpdate.changed, { displayName: false, openingPreference: false, appearance: true });
    assert.deepEqual(darkUpdate.account, {
        userId: 7,
        displayName: 'Alex Rivera',
        openingPreference: 'native',
        effectiveMode: 'native',
        siteDefaultMode: 'workspace',
        usesSiteDefault: false,
        appearance: 'dark',
    });

    // Updating another field preserves existing appearance.
    const nameOnly = runPhp('wp_mem_account_evaluate_update', {
        current: { ...baseAccount, storedPreference: 'native', storedAppearance: 'dark' },
        input: { displayName: 'Alex Rivera' },
    });
    assert.equal(nameOnly.ok, true);
    assert.deepEqual(nameOnly.changed, { displayName: true, openingPreference: false, appearance: false });
    assert.equal(nameOnly.account.appearance, 'dark');
    assert.equal(nameOnly.account.openingPreference, 'native');

    // Idempotent appearance update succeeds with changed.appearance = false.
    const sameAppearance = runPhp('wp_mem_account_evaluate_update', {
        current: { ...baseAccount, storedAppearance: 'dark' },
        input: { appearance: 'dark' },
    });
    assert.equal(sameAppearance.ok, true);
    assert.deepEqual(sameAppearance.changed, { displayName: false, openingPreference: false, appearance: false });
    assert.equal(sameAppearance.account.appearance, 'dark');

    // Invalid appearance values are rejected atomically before mutating other fields.
    for (const bad of ['auto', 'DARK', 'Light', ' dark ', 'high-contrast', '', null, true, false, 1, ['dark']]) {
        const res = runPhp('wp_mem_account_evaluate_update', {
            current: { ...baseAccount, storedPreference: 'native', storedAppearance: 'light' },
            input: { displayName: 'Should Not Apply', openingPreference: 'workspace', appearance: bad },
        });
        assert.equal(res.ok, false, `Expected rejection for ${JSON.stringify(bad)}`);
        assert.equal(res.status, 400);
        assert.equal(res.code, 'wp_mem_account_invalid_appearance');
        assert.equal(res.account.displayName, 'Original Name');
        assert.equal(res.account.openingPreference, 'native');
        assert.equal(res.account.appearance, 'light');
    }

    // Invalid sibling field or cross-user override prevents appearance mutation.
    for (const [input, expectedCode] of [
        [{ displayName: '', appearance: 'dark' }, 'wp_mem_account_empty_display_name'],
        [{ openingPreference: 'invalid', appearance: 'dark' }, 'wp_mem_account_invalid_preference'],
        [{ userId: 1, appearance: 'dark' }, 'wp_mem_account_user_override_forbidden'],
        [{ unknownField: 1, appearance: 'dark' }, 'wp_mem_account_unsupported_field'],
    ]) {
        const res = runPhp('wp_mem_account_evaluate_update', {
            current: { ...baseAccount, storedAppearance: 'light' },
            input,
        });
        assert.equal(res.ok, false);
        assert.equal(res.status, 400);
        assert.equal(res.code, expectedCode);
        assert.equal(res.account.appearance, 'light');
    }
});
