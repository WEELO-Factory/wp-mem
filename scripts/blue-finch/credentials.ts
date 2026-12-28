import { spawnSync } from 'node:child_process';
import { lstatSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';

export const home = join(homedir(), 'Library', 'Application Support', 'Blue Finch');
export const apiService = 'wp-mem.blue-finch.models';

// Keep the live destination with the private account map, outside the checkout.
export function readSiteOrigin(directory = home): string | undefined {
    const file = join(directory, 'site-origin');
    const info = lstatSync(file, { throwIfNoEntry: false });
    if (!info) return undefined;
    if (!info.isFile() || info.uid !== process.getuid?.() || (info.mode & 0o077)) {
        throw Error('Workspace origin must be a private file');
    }
    const value = readFileSync(file, 'utf8').trim();
    if (!/^https:\/\/[a-z0-9.-]+$/.test(value) || !URL.canParse(value) || new URL(value).origin !== value) {
        throw Error('Expected a single HTTPS origin without a path');
    }
    return value;
}

// Offline Chromium uses a reserved domain, even on an enrolled operator's Mac.
export const configuredSite = process.env.NODE_TEST_CONTEXT ? undefined : readSiteOrigin();
export const site = configuredSite ?? 'https://blue-finch.invalid';
export const siteHost = new URL(site).hostname;
export const loginService = 'wp-mem.' + siteHost;

export type Provider = 'openai' | 'anthropic';

// Use a dedicated Keychain item per provider. Ignore inherited shell credentials.
// An unavailable or locked login Keychain must never make the service wait forever.
export function password(service: string, account: string) {
    const result = spawnSync('/usr/bin/security', ['find-generic-password', '-s', service, '-a', account, '-w'], {
        encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'ignore'],
    });
    if (result.status !== 0 || !result.stdout?.trim()) throw Error('Keychain item unavailable');
    return result.stdout.trimEnd();
}

export const apiKey = (provider: Provider) => password(apiService, provider);

// Organization-wide Claude credentials require a billing workspace. A key
// already scoped to one workspace can omit the header.
export function anthropicWorkspace(directory = home): string | undefined {
    let id: string;
    try {
        id = readFileSync(join(directory, 'anthropic-workspace'), 'utf8').trim();
    } catch (error) {
        if ((error as NodeJS.ErrnoException).code === 'ENOENT') return undefined;
        throw error;
    }
    if (!/^wrkspc_[a-zA-Z0-9]+$/.test(id)) throw Error('Invalid Anthropic workspace ID');
    return id;
}

// Accept input from a private file descriptor only. No secret in argv, plist or logs.
export function provision(provider: string, value: string) {
    if (!['openai', 'anthropic'].includes(provider) || !/^[A-Za-z0-9._-]{20,400}$/.test(value)) {
        throw Error('Expected provider key');
    }
    const result = spawnSync('/usr/bin/security', ['-i'], {
        timeout: 15000, stdio: ['pipe', 'ignore', 'ignore'],
        input: 'add-generic-password -U -a ' + provider + ' -s ' + apiService +
            ' -X ' + Buffer.from(value).toString('hex') + '\n',
    });
    if (result.status !== 0 || password(apiService, provider) !== value) throw Error('Keychain verification failed');
}
