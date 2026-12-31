import { mkdirSync, readFileSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium, type Page } from 'playwright';
import { z } from 'zod';
import { people, team, type Person } from './models.ts';
import { configuredSite, home, loginService, password, site } from './credentials.ts';

export { site };
const loginOrigin = 'https://wordpress.com';
const account = z.object({ email: z.email(), id: z.number().int().positive(), login: z.string().min(1) });
export type Account = z.infer<typeof account>;
export class ProfileError extends Error {}

export function checkAccounts(data: Record<string, unknown>, roster: readonly Person[]) {
    const accounts = roster.map(name => account.parse(data[name]));
    if (new Set(accounts.map(a => a.id)).size !== roster.length ||
        new Set(accounts.map(a => a.login.toLowerCase())).size !== roster.length ||
        accounts.some((a, i) => !a.email.startsWith(roster[i] + '@'))) throw new ProfileError('Invalid account map');
}

export function enrollment(person: Person): Account {
    if (!configuredSite) throw new ProfileError('Configure the workspace origin before enrollment');
    const data = JSON.parse(readFileSync(join(home, 'accounts.json'), 'utf8'));
    checkAccounts(data, people.filter(p => p === person || Object.hasOwn(data, p)));
    return account.parse(data[person]);
}

export async function launch(person: Person, directory = home) {
    const profile = join(directory, 'profiles', person);
    mkdirSync(profile, { recursive: true, mode: 0o700 });
    const ctx = await chromium.launchPersistentContext(profile, {
        headless: true, timezoneId: team[person].zone, locale: 'en-US',
        viewport: { width: 1180, height: 840 }, deviceScaleFactor: 1,
        acceptDownloads: false, serviceWorkers: 'block', permissions: [],
        env: { HOME: homedir(), TMPDIR: tmpdir(), PATH: '/usr/bin:/bin' },
    });
    ctx.setDefaultTimeout(10000);
    ctx.setDefaultNavigationTimeout(35000);
    return ctx;
}

export async function verify(page: Page, person: Person, expected: Account) {
    if (new URL(page.url()).origin !== site) throw new ProfileError('Outside workspace');
    const config = await page.evaluate(() => {
        const c = (window as Window & { wpMemConfig?: { userId: number; canCreate: boolean } }).wpMemConfig;
        return c && document.getElementById('wp-mem-root') ? { id: c.userId, editor: c.canCreate } : null;
    });
    if (!config || config.id !== expected.id || config.editor !== (person !== 'sam')) {
        throw new ProfileError('Workspace identity or role mismatch');
    }
}

// Sign-in is completely separate from the model. Never take a screenshot, log
// the URL or pass an authentication page to an actor. A challenge ends the attempt.
export async function authenticate(page: Page, expected: Account, getPassword = password) {
    await page.goto(site + '/wp-login.php', { waitUntil: 'domcontentloaded' });
    const sso = page.locator('#jetpack-sso-button, a[href*="action=jetpack-sso"]').first();
    if (new URL(page.url()).origin === site && await sso.isVisible()) await sso.click();
    const username = page.locator('input#usernameOrEmail, input[name="usernameOrEmail"], input[autocomplete="username"]').first();
    const secret = page.locator('input[type="password"]').first();
    const submit = page.locator('button[type="submit"]:visible').first();
    const requireLogin = () => {
        const u = new URL(page.url());
        if (u.origin !== loginOrigin || !u.pathname.startsWith('/log-in')) throw new ProfileError('Unexpected login origin');
    };
    if (await username.waitFor({ timeout: 8000 }).then(() => true, () => false)) {
        requireLogin();
        // Newly invited accounts can default to an emailed link when identified
        // by address. The verified login offers the normal password form.
        await username.fill(expected.login);
        requireLogin();
        // The combined screen already renders the password box while "Continue"
        // still identifies the account. Wait for the actual password submit.
        if ((await submit.innerText()).trim() === 'Continue') {
            await submit.click();
        }
        const logIn = page.getByRole('button', { name: /^Log in$/i }).first();
        await logIn.waitFor({ timeout: 15000 });
        await secret.waitFor({ timeout: 15000 });
        requireLogin();
        await secret.fill(getPassword(loginService, expected.email));
        requireLogin();
        await logIn.click();
        await page.waitForURL(u => u.origin === site || (u.origin === loginOrigin && !u.pathname.startsWith('/log-in')),
            { timeout: 25000, waitUntil: 'domcontentloaded' });
    }
    const approve = page.getByRole('link', { name: /continue as|approve login/i }).first();
    if (new URL(page.url()).origin === site && await approve.isVisible()) await approve.click();
    await page.goto(site, { waitUntil: 'domcontentloaded' });
}

export async function openProfile(person: Person, allowSignIn = true) {
    const expected = enrollment(person);
    const context = await launch(person);
    try {
        const page = context.pages()[0] ?? await context.newPage();
        if (!allowSignIn) await page.route('**/*', route =>
            route.request().method() === 'GET' ? route.fallback() : route.abort());
        for (const other of context.pages()) if (other !== page) await other.close();
        await page.goto(site, { waitUntil: 'domcontentloaded' });
        if (!await page.locator('#wp-mem-root').count()) {
            if (!allowSignIn) throw new ProfileError('No signed-in session');
            await authenticate(page, expected);
        }
        await page.locator('#wp-mem-root').waitFor({ state: 'attached' });
        await verify(page, person, expected);
        return { context, page, expected };
    } catch (error) {
        await context.close();
        if (error instanceof ProfileError) throw error;
        throw new ProfileError('Profile unavailable or sign-in needs verification');
    }
}
