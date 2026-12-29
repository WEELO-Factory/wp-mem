import { createHmac } from 'node:crypto';
import { test, expect, fillFreshLogin, openAccountMenu } from './fixtures.mjs';

const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
const abilityRoute = slug => '/wp-abilities/v1/abilities/wp-mem/' + slug + '/run';

/** Compute an RFC 6238 6-digit SHA-1 TOTP code matching WordPress Two_Factor_Totp::calc_totp(). */
function totp(base32Key, stepOffset = 0, nowMs = Date.now()) {
    const clean = base32Key.toUpperCase().replace(/[^A-Z2-7]/g, '');
    let bits = 0;
    let value = 0;
    const bytes = [];
    for (const ch of clean) {
        value = (value << 5) | BASE32.indexOf(ch);
        bits += 5;
        if (bits >= 8) {
            bits -= 8;
            bytes.push((value >>> bits) & 0xff);
        }
    }
    let secret = Buffer.from(bytes);
    while (secret.length < 20) secret = Buffer.concat([secret, secret]);
    if (secret.length > 20) secret = secret.subarray(0, 20);

    const step = BigInt(Math.floor(nowMs / 1000 / 30) + stepOffset);
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(step);
    const hmac = createHmac('sha1', secret).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0x0f;
    const binary = ((hmac[offset] & 0x7f) << 24)
        | ((hmac[offset + 1] & 0xff) << 16)
        | ((hmac[offset + 2] & 0xff) << 8)
        | (hmac[offset + 3] & 0xff);
    return String(binary % 1_000_000).padStart(6, '0');
}

/** Submit a Two-Factor challenge code; two-factor-login-authcode.js auto-submits on full length. */
async function submitChallenge(page, code, selector = '#authcode') {
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.locator(selector).fill(code),
    ]);
}

/** Enroll the signed-in user in Authenticator App (TOTP) with real proof on profile.php. */
async function enrollTotp(page) {
    await page.goto('/wp-admin/profile.php#two-factor-options');
    const secret = await page.locator('#two-factor-totp-key').inputValue();
    expect(secret).toMatch(/^[A-Z2-7]{16,}$/);
    const code = totp(secret);
    await page.locator('#two-factor-totp-authcode').fill(code);
    await page.locator('#two-factor-totp-options .totp-submit').click();
    await expect(page.locator('#two-factor-totp-options .success')).toBeVisible();
    await expect(page.locator('#enabled-Two_Factor_Totp')).toBeChecked();
    return secret;
}

test('#349 enrolls with proof, blocks password-only sign-in, and lands at the original destination', async ({ site, page }) => {
    const pageId = await site.createPage('Protected Launch Destination', '<!-- wp:paragraph --><p>Private brief</p><!-- /wp:paragraph -->', {
        status: 'private',
    });

    // Reach Two-Factor settings from the workspace sidebar footer.
    await site.open(page, 'home');
    const control = (await openAccountMenu(page)).locator('a[data-wm-two-factor-status="disabled"]');
    await expect(control).toContainText('Two-factor sign-in (Off)');
    await control.click();
    await expect(page).toHaveURL(/profile\.php#two-factor-options/);

    // Wrong proof cannot enroll the user.
    const secret = await page.locator('#two-factor-totp-key').inputValue();
    await page.locator('#two-factor-totp-authcode').fill('000000');
    await page.locator('#two-factor-totp-options .totp-submit').click();
    await expect(page.locator('#totp-setup-error')).toBeVisible();
    await expect(page.locator('#enabled-Two_Factor_Totp')).not.toBeChecked();

    // Valid TOTP proof completes enrollment.
    await page.locator('#two-factor-totp-authcode').fill(totp(secret));
    await page.locator('#two-factor-totp-options .totp-submit').click();
    await expect(page.locator('#two-factor-totp-options .success')).toBeVisible();
    await expect(page.locator('#enabled-Two_Factor_Totp')).toBeChecked();

    // Workspace reflects active protection.
    await site.open(page, 'home');
    await expect((await openAccountMenu(page)).locator('a[data-wm-two-factor-status="enabled"]')).toContainText('Two-factor sign-in (On)');

    // Fresh logged-out browser attempts to open a scoped workspace destination link for the private page.
    const { url: targetUrl } = await site.post(abilityRoute('create-share-link'), {
        input: { pageId, level: 'view' },
    });
    const visitor = await site.visitor();
    await visitor.goto(targetUrl);
    await expect(visitor).toHaveURL(/wp-login\.php/);

    await test.step('Submit password alone -> intercepted by Two-Factor challenge, no workspace access yet.', async () => {
        await fillFreshLogin(visitor, 'admin');
        await visitor.locator('#wp-submit').click();
        await expect(visitor.locator('form[name="validate_2fa_form"]')).toBeVisible();

    });
    await test.step('Missing second step: visiting the workspace in a second tab of the same context redirects back to login.', async () => {
        const probe = await visitor.context().newPage();
        await probe.goto(targetUrl);
        await expect(probe).toHaveURL(/wp-login\.php/);
        await expect(probe.locator('#wm-sidebar')).toHaveCount(0);
        await probe.close();

    });
    await test.step('Wrong second step is rejected and still grants no workspace access.', async () => {
        await submitChallenge(visitor, '000000');
        await expect(visitor.locator('#login_error')).toContainText(/Invalid verification code/i);

        const probeAfterWrong = await visitor.context().newPage();
        await probeAfterWrong.goto('/');
        await expect(probeAfterWrong).toHaveURL(/wp-login\.php/);
        await probeAfterWrong.close();

        // Wait past Two-Factor's 2-second rate-limit backoff after 1 failed attempt, then submit a real TOTP code.
        await visitor.waitForTimeout(2500);
        await submitChallenge(visitor, totp(secret));

        // Lands at the original workspace destination with the private page rendered.
        await expect(visitor.locator('#wm-sidebar')).toBeVisible();
        await expect(visitor.locator('article h1')).toHaveText('Protected Launch Destination');
    });
});

test('#349 recovers access with single-use recovery and emailed codes while rejecting replay', async ({ site, page }) => {
    await page.goto('/wp-admin/profile.php#two-factor-options');

    // Generate 10 recovery codes and enable Recovery Codes + Email first so session marks two-factor-login on profile save.
    await page.locator('.button-two-factor-backup-codes-generate').click();
    const codeItems = page.locator('.two-factor-backup-codes-unused-codes li');
    await expect(codeItems).toHaveCount(10);
    const recoveryCodes = (await codeItems.allTextContents()).map(text => text.trim());

    await page.locator('#enabled-Two_Factor_Backup_Codes').check();
    await page.locator('#enabled-Two_Factor_Email').check();
    await page.locator('#submit').click();
    await expect(page.locator('#message')).toBeVisible();

    // Now enroll TOTP with real proof, reload to refresh server-rendered primary options, and set TOTP as primary.
    await enrollTotp(page);
    await page.reload();
    await page.locator('#two-factor-primary-provider').selectOption('Two_Factor_Totp');
    await page.locator('#submit').click();
    await expect(page.locator('#message')).toBeVisible();

    await test.step('Recover access using recovery code #1.', async () => {
        const recoverySession = await site.visitor();
        await recoverySession.goto('/');
        await fillFreshLogin(recoverySession, 'admin');
        await recoverySession.locator('#wp-submit').click();
        await expect(recoverySession.locator('form[name="validate_2fa_form"]')).toBeVisible();

        await recoverySession.getByRole('link', { name: /Use a recovery code/i }).click();
        await submitChallenge(recoverySession, recoveryCodes[0]);
        await expect(recoverySession.locator('#wm-sidebar')).toBeVisible();

    });
    let replaySession;
    await test.step('Replaying the already-used recovery code #1 is rejected.', async () => {
        replaySession = await site.visitor();
        await replaySession.goto('/');
        await fillFreshLogin(replaySession, 'admin');
        await replaySession.locator('#wp-submit').click();
        await replaySession.getByRole('link', { name: /Use a recovery code/i }).click();
        await submitChallenge(replaySession, recoveryCodes[0]);
        await expect(replaySession.locator('#login_error')).toContainText(/Invalid verification code/i);

    });
    let emailCode;
    await test.step('Complete sign-in using an emailed one-time code delivered to the local intercepted mail fixture.', async () => {
        await replaySession.getByRole('link', { name: /Send a code to your email/i }).click();
        await expect(replaySession.locator('input[name="two-factor-email-code"]')).toBeVisible();
        const messages = site.mail().filter(entry => entry.to === 'admin@example.test');
        expect(messages.length).toBeGreaterThan(0);
        emailCode = messages.at(-1).message.match(/\b(\d{8})\b/)?.[1];
        expect(emailCode).toMatch(/^\d{8}$/);

        // Wait past the 2-second rate-limit delay from the rejected recovery replay above.
        await replaySession.waitForTimeout(2500);
        await submitChallenge(replaySession, emailCode, 'input[name="two-factor-email-code"]');
        await expect(replaySession.locator('#wm-sidebar')).toBeVisible();

    });
    await test.step('Replaying the already-consumed emailed code is rejected.', async () => {
        const emailReplay = await site.visitor();
        await emailReplay.goto('/');
        await fillFreshLogin(emailReplay, 'admin');
        await emailReplay.locator('#wp-submit').click();
        await emailReplay.getByRole('link', { name: /Send a code to your email/i }).click();
        await submitChallenge(emailReplay, emailCode, 'input[name="two-factor-email-code"]');
        await expect(emailReplay.locator('#login_error')).toContainText(/Invalid verification code/i);
    });
});

test('#349 requires fresh proof to disable protection and leaves unenrolled accounts unaffected', async ({ site, page }) => {
    // Enroll TOTP from the initial password-only session (no two-factor-login session flag yet).
    const secret = await enrollTotp(page);

    // Reloading profile.php shows the fieldset disabled behind a Revalidate now gate.
    await page.reload();
    await expect(page.locator('#two-factor-options')).toHaveAttribute('disabled', '');
    await expect(page.locator('#enabled-Two_Factor_Totp')).toBeDisabled();
    const revalidateLink = page.getByRole('link', { name: /Revalidate now/i });
    await expect(revalidateLink).toBeVisible();

    let nonce;
    await test.step('Direct REST DELETE without revalidation fails with revalidation_required.', async () => {
        nonce = await (await page.context().request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const blockedDelete = await page.context().request.delete('/?rest_route=/two-factor/1.0/totp&user_id=1', {
            headers: { 'X-WP-Nonce': nonce },
        });
        expect(blockedDelete.ok()).toBe(false);
        expect(await blockedDelete.text()).toContain('revalidation_required');

    });
    await test.step('A second, unenrolled user (editor) can still sign in with username + password alone.', async () => {
        const editorPage = await site.visitor();
        await editorPage.goto('/');
        await fillFreshLogin(editorPage, 'editor');
        await editorPage.locator('#wp-submit').click();
        await expect(editorPage.locator('#wm-sidebar')).toBeVisible();

        // Admin completes fresh proof via Revalidate now -> profile unlocks -> disables TOTP.
        await revalidateLink.click();
        await expect(page).toHaveURL(/action=revalidate_2fa/);
        await submitChallenge(page, totp(secret, 1));
        await expect(page).toHaveURL(/profile\.php#two-factor-options/);
        await expect(page.locator('#enabled-Two_Factor_Totp')).toBeEnabled();

        await page.locator('#two-factor-totp-options .reset-totp-key').click();
        await expect(page.locator('#two-factor-totp-authcode')).toBeVisible();
        await expect(page.locator('#enabled-Two_Factor_Totp')).not.toBeChecked();

    });
    await test.step('Subsequent sign-in as admin succeeds with password alone and no second-factor challenge.', async () => {
        const afterDisable = await site.visitor();
        await afterDisable.goto('/');
        await fillFreshLogin(afterDisable, 'admin');
        await afterDisable.locator('#wp-submit').click();
        await expect(afterDisable.locator('#wm-sidebar')).toBeVisible();
        await expect((await openAccountMenu(afterDisable)).locator('a[data-wm-two-factor-status="disabled"]')).toBeVisible();
    });
});

test('#349 exposes safe status and protected self-service handoff through Abilities REST', async ({ site, page }) => {
    const initial = await site.api('GET', abilityRoute('get-two-factor-status'));
    expect(initial).toMatchObject({
        userId: 1,
        status: 'disabled',
        enabled: false,
        required: false,
        revalidationRequired: false,
        recoveryCodesRemaining: 0,
    });

    let enroll;
    let secret;
    await test.step('Initiating enroll gives a safe local profile URL without enabling 2FA.', async () => {
        enroll = await site.post(abilityRoute('start-two-factor-flow'), { input: { action: 'enroll' } });
        expect(enroll.completed).toBe(false);
        expect(enroll.requiresBrowserProof).toBe(true);
        expect(enroll.handoffUrl).toContain('profile.php#two-factor-options');

        // Follow the returned handoff URL and enroll with real proof.
        await page.goto(enroll.handoffUrl);
        secret = await page.locator('#two-factor-totp-key').inputValue();
        await page.locator('#two-factor-totp-authcode').fill(totp(secret));
        await page.locator('#two-factor-totp-options .totp-submit').click();
        await expect(page.locator('#two-factor-totp-options .success')).toBeVisible();

    });
    await test.step('Status reflects active 2FA and required revalidation without leaking any secret.', async () => {
        const afterEnroll = await site.api('GET', abilityRoute('get-two-factor-status'));
        expect(afterEnroll).toMatchObject({
            userId: 1,
            status: 'enabled',
            enabled: true,
            required: true,
            primaryProvider: 'Two_Factor_Totp',
            revalidationRequired: true,
        });
        expect(JSON.stringify(afterEnroll)).not.toContain(secret);
        expect(JSON.stringify(afterEnroll)).not.toContain('otpauth://');

    });
    await test.step('Requesting disable flow returns a revalidation handoff and does not disable protection.', async () => {
        const disableFlow = await site.post(abilityRoute('start-two-factor-flow'), { input: { action: 'disable' } });
        expect(disableFlow.completed).toBe(false);
        expect(disableFlow.requiresFreshProof).toBe(true);
        expect(disableFlow.handoffUrl).toContain('action=revalidate_2fa');
        expect(JSON.stringify(disableFlow)).not.toContain(secret);

        const stillEnabled = await site.api('GET', abilityRoute('get-two-factor-status'));
        expect(stillEnabled.enabled).toBe(true);

    });
    await test.step('Another user (reader) sees only their own unenrolled state and cannot pass userId.', async () => {
        const readerPage = await site.login('reader');
        const readerNonce = await (await readerPage.context().request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
        const readerStatus = await readerPage.context().request.get('/?rest_route=' + encodeURIComponent(abilityRoute('get-two-factor-status')), {
            headers: { 'X-WP-Nonce': readerNonce },
        });
        expect(readerStatus.status()).toBe(200);
        expect(await readerStatus.json()).toMatchObject({ userId: 3, status: 'disabled', enabled: false });

        const crossUserAttempt = await readerPage.context().request.get(
            '/?rest_route=' + encodeURIComponent(abilityRoute('get-two-factor-status')) + '&input[userId]=1',
            { headers: { 'X-WP-Nonce': readerNonce } }
        );
        expect(crossUserAttempt.status()).toBe(400);
    });
});

test('#349 guides revalidation before recovery code generation from a password-only session and surfaces actionable errors', async ({ site, page }) => {
    let secret;
    await test.step('Start enrollment handoff from a fresh password-only session and verify explicit instructions.', async () => {
        const enrollFlow = await site.post(abilityRoute('start-two-factor-flow'), { input: { action: 'enroll' } });
        expect(enrollFlow.requiresFreshProof).toBe(false);
        expect(enrollFlow.handoffUrl).toContain('profile.php#two-factor-options');
        expect(enrollFlow.recoveryRevalidateUrl).toContain('action=revalidate_2fa');
        expect(enrollFlow.steps.join(' ')).toMatch(/revalidate.*recovery codes/i);

        // 2. Follow returned handoff URL and verify TOTP from the password-only session.
        await page.goto(enrollFlow.handoffUrl);
        secret = await page.locator('#two-factor-totp-key').inputValue();
        expect(secret).toMatch(/^[A-Z2-7]{16,}$/);
        await page.locator('#two-factor-totp-authcode').fill(totp(secret));
        await page.locator('#two-factor-totp-options .totp-submit').click();
        await expect(page.locator('#two-factor-totp-options .success')).toBeVisible();

    });
    await test.step('Browser shows explicit post-verify guidance pointing to the provider revalidation flow.', async () => {
        await expect(page.locator('#wp-mem-backup-codes-revalidation-hint')).toBeVisible();
        await expect(page.locator('#wp-mem-backup-codes-revalidation-hint a')).toHaveAttribute('href', /action=revalidate_2fa/);

    });
    let errorNotice;
    await test.step('Clicking Generate new recovery codes before revalidating surfaces an actionable error (never silent).', async () => {
        await page.locator('.button-two-factor-backup-codes-generate').click();
        errorNotice = page.locator('#wp-mem-backup-codes-error');
        await expect(errorNotice).toBeVisible();
        await expect(errorNotice).toContainText(/revalidate/i);
        await expect(page.locator('.two-factor-backup-codes-unused-codes li')).toHaveCount(0);

    });
    let recoveryCodes;
    await test.step('Recovery ability handoff agrees: requires fresh proof and leaks no secrets.', async () => {
        const recoveryFlow = await site.post(abilityRoute('start-two-factor-flow'), { input: { action: 'recovery' } });
        expect(recoveryFlow.requiresFreshProof).toBe(true);
        expect(recoveryFlow.handoffUrl).toContain('action=revalidate_2fa');
        expect(decodeURIComponent(recoveryFlow.handoffUrl)).toContain('profile.php#two-factor-backup-codes');
        expect(JSON.stringify(recoveryFlow)).not.toContain(secret);

        // 4. Follow the actionable Revalidate now link, confirm with a fresh TOTP step, and generate codes.
        await errorNotice.getByRole('link', { name: /Revalidate now/i }).click();
        await expect(page).toHaveURL(/action=revalidate_2fa/);
        await submitChallenge(page, totp(secret, 1));
        await expect(page).toHaveURL(/profile\.php#two-factor-backup-codes/);

        await page.locator('.button-two-factor-backup-codes-generate').click();
        const codeItems = page.locator('.two-factor-backup-codes-unused-codes li');
        await expect(codeItems).toHaveCount(10);
        await expect(page.locator('#wp-mem-backup-codes-error')).toHaveCount(0);
        recoveryCodes = (await codeItems.allTextContents()).map(text => text.trim());

        await page.locator('#enabled-Two_Factor_Backup_Codes').check();
        await page.locator('#submit').click();
        await expect(page.locator('#message')).toBeVisible();

    });
    await test.step('Status reflects 10 recovery codes remaining without exposing any code.', async () => {
        const statusAfter = await site.api('GET', abilityRoute('get-two-factor-status'));
        expect(statusAfter.recoveryCodesRemaining).toBe(10);
        for (const code of recoveryCodes) {
            expect(JSON.stringify(statusAfter)).not.toContain(code);
        }

    });
    await test.step('Recovery code #1 works once to sign in and fails on replay.', async () => {
        const recoverVisitor = await site.visitor();
        await recoverVisitor.goto('/');
        await fillFreshLogin(recoverVisitor, 'admin');
        await recoverVisitor.locator('#wp-submit').click();
        await expect(recoverVisitor.locator('form[name="validate_2fa_form"]')).toBeVisible();
        await recoverVisitor.getByRole('link', { name: /Use a recovery code/i }).click();
        await submitChallenge(recoverVisitor, recoveryCodes[0]);
        await expect(recoverVisitor.locator('#wm-sidebar')).toBeVisible();

        const replayVisitor = await site.visitor();
        await replayVisitor.goto('/');
        await fillFreshLogin(replayVisitor, 'admin');
        await replayVisitor.locator('#wp-submit').click();
        await replayVisitor.getByRole('link', { name: /Use a recovery code/i }).click();
        await submitChallenge(replayVisitor, recoveryCodes[0]);
        await expect(replayVisitor.locator('#login_error')).toContainText(/Invalid verification code/i);
    });
});
