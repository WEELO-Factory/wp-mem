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

test('E2E specs contain no raw #user_login, #user_pass, #pass1, or #pass2 selectors outside fixtures.mjs', () => {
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

test('coverage check rejects direct #pass1 and #pass2 selectors in *.spec.mjs and points to fillResetPassword()', () => {
    const violations = withTempSpecs(
        {
            'fixtures.mjs': [
                'export async function fillResetPassword(page, password) {',
                "    await page.locator('#pass1').fill(password);",
                "    await page.locator('#pass2').fill(password);",
                '}',
            ].join('\n'),
            'reset.spec.mjs': [
                '// Comments mentioning #pass1 and #pass2 are ignored.',
                '/* Block comment with #pass1 and #pass2 */',
                'const pattern = /rp_key|pass1|pass2|pwd=/;',
                "const fields = { pass1: 'secret', pass2: 'secret' };",
                "await page.locator('#pass1').fill(newPassword);",
                'await page.locator("#resetpassform #pass2").fill(newPassword);',
            ].join('\n'),
        },
        (dir) => findRawLoginFieldViolations(dir)
    );

    assert.equal(violations.length, 2);
    assert.match(violations[0], /^reset\.spec\.mjs:5:.*#pass1.*fillResetPassword\(\).*tests\/e2e\/fixtures\.mjs/);
    assert.match(violations[1], /^reset\.spec\.mjs:6:.*#pass2.*fillResetPassword\(\).*tests\/e2e\/fixtures\.mjs/);
});
