import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { findRawLoginFieldViolations } from './e2e/coverage.mjs';

function withTempSpecs(files, fn) {
    const dir = mkdtempSync(join(tmpdir(), 'wp-mem-e2e-check-'));
    try {
        for (const [name, content] of Object.entries(files)) {
            writeFileSync(join(dir, name), content);
        }
        return fn(dir);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
}

test('E2E specs contain no raw #user_login or #user_pass selectors outside fixtures.mjs', () => {
    assert.deepEqual(findRawLoginFieldViolations(), []);
});

test('coverage check rejects direct #user_login and #user_pass selectors in *.spec.mjs and points to fillFreshLogin()', () => {
    const violations = withTempSpecs(
        {
            'fixtures.mjs': [
                "export async function fillFreshLogin(page) {",
                "    await page.locator('#user_login').fill('admin');",
                "    await page.locator('#user_pass').fill('secret');",
                '}',
            ].join('\n'),
            'alpha.spec.mjs': [
                "await page.fill('#user_login', 'reader');",
                'await page.locator("#user_pass").fill(password);',
                'await page.locator(`#loginform #user_login`).focus();',
            ].join('\n'),
            'beta.spec.mjs': [
                '// Comments mentioning #user_login and #user_pass are ignored.',
                '/* Block comment with #user_login',
                ' * and #user_pass */',
                "const ok = { user_login: 'admin', user_pass: 'secret' };",
                "const url = 'http://127.0.0.1/wp-login.php'; // inline #user_pass comment",
                "await page.locator('#user_pass').fill('oops');",
            ].join('\n'),
        },
        (dir) => findRawLoginFieldViolations(dir)
    );

    assert.equal(violations.length, 4);
    assert.match(violations[0], /^alpha\.spec\.mjs:1:.*#user_login.*fillFreshLogin\(\).*tests\/e2e\/fixtures\.mjs/);
    assert.match(violations[1], /^alpha\.spec\.mjs:2:.*#user_pass.*fillFreshLogin\(\).*tests\/e2e\/fixtures\.mjs/);
    assert.match(violations[2], /^alpha\.spec\.mjs:3:.*#user_login.*fillFreshLogin\(\).*tests\/e2e\/fixtures\.mjs/);
    assert.match(violations[3], /^beta\.spec\.mjs:6:.*#user_pass.*fillFreshLogin\(\).*tests\/e2e\/fixtures\.mjs/);
});
