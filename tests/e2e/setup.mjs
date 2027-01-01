import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, renameSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const here = import.meta.dirname;
const cache = join(here, '.cache');

export const WORDPRESS_ARCHIVE = {
    url: 'https://wordpress.org/wordpress-7.2.zip',
    checksum: '1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7',
};

export function extract(url, checksum, directory) {
    mkdirSync(cache, { recursive: true });
    const archive = join(cache, url.split('/').pop());
    const digest = (file) => createHash('sha256').update(readFileSync(file)).digest('hex');
    if (!existsSync(archive) || digest(archive) !== checksum) {
        const download = archive + '.' + process.pid;
        try {
            execFileSync('curl', ['-fsSL', '--retry', '3', '-o', download, url]);
            if (digest(download) !== checksum) throw new Error('Checksum mismatch for ' + url);
            renameSync(download, archive);
        } finally {
            rmSync(download, { force: true });
        }
    }
    execFileSync('unzip', ['-q', archive, '-d', directory]);
}

// Only the packaged plugin goes into the document root. One install is enough
// for the run, but every browser test gets a separate copy of the database.
export default function setup() {
    mkdirSync(cache, { recursive: true });
    const root = mkdtempSync(join(tmpdir(), 'wp-mem-e2e-'));
    const clean = () => rmSync(root, { force: true, recursive: true });
    try {
        const content = join(root, 'wordpress/wp-content');
        const plugins = join(content, 'plugins');
        extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, root);
        extract('https://downloads.wordpress.org/plugin/sqlite-database-integration.3.2.1.zip',
            '931fb6767b8296e69eb6e681725f4b194cc7faabb9b0976150553d14277bf798', plugins);
        // Official WordPress Two-Factor provider plugin for #349; test fixture only, never bundled in wp-mem.
        extract('https://downloads.wordpress.org/plugin/two-factor.0.17.0.zip',
            '4d1b0f8e5d82e24876c2b4e86f119122e28a8dbaf76dfde495173226c3356f37', plugins);
        cpSync(join(plugins, 'sqlite-database-integration/db.copy'), join(content, 'db.php'));
        // The live editor also loads its collaboration module from src/.
        for (const path of ['wp-mem.php', 'includes', 'assets', 'src', 'blocks']) {
            cpSync(resolve(here, '../..', path), join(plugins, 'wp-mem', path), { recursive: true });
        }
        cpSync(join(here, 'wordpress/config.php'), join(root, 'wp-config.php'));
        cpSync(join(here, 'wordpress/mail.php'), join(content, 'mu-plugins/mail.php'));
        cpSync(join(here, 'wordpress/core-services.php'), join(content, 'mu-plugins/core-services.php'));
        cpSync(join(here, 'wordpress/split-page-create.php'), join(content, 'mu-plugins/split-page-create.php'));
        cpSync(join(here, 'wordpress/deny-self-edit.php'), join(content, 'mu-plugins/deny-self-edit.php'));
        cpSync(join(here, 'wordpress/classic-editor.php'), join(content, 'mu-plugins/classic-editor.php'));
        cpSync(join(here, 'wordpress/wiki-clock.php'), join(content, 'mu-plugins/wiki-clock.php'));
        cpSync(join(here, 'wordpress/role-race-barrier.php'), join(content, 'mu-plugins/role-race-barrier.php'));
        process.env.WP_MEM_E2E_ROOT = root;
        process.env.WP_MEM_E2E_PASSWORD = randomBytes(24).toString('hex');
        execFileSync('php', [join(here, 'wordpress/install.php')], {
            cwd: root, env: { ...process.env, WP_MEM_E2E_STATE: root }, stdio: 'inherit',
        });
        return clean;
    } catch (error) {
        clean();
        throw error;
    }
}
