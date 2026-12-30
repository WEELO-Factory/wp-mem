import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import setup, { WORDPRESS_ARCHIVE, extract } from '../e2e/setup.mjs';

const here = import.meta.dirname;
const root = mkdtempSync(join(tmpdir(), 'wp-mem-integration-'));
try {
    extract(WORDPRESS_ARCHIVE.url, WORDPRESS_ARCHIVE.checksum, root);
    const wordpress = join(root, 'wordpress');
    for (const file of ['hooks.php', 'settings.php', 'transfer.php', 'live.php', 'filter-null.php']) {
        execFileSync('php', [join(here, file), wordpress], { stdio: 'inherit' });
    }
} finally {
    rmSync(root, { force: true, recursive: true });
}

const clean = setup();
try {
    execFileSync('php', [join(here, 'admin-icons.php')], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: process.env.WP_MEM_E2E_ROOT },
        stdio: 'inherit',
    });
    execFileSync('php', [join(here, 'read-matrix-649.php')], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: {
            ...process.env,
            WP_MEM_E2E_STATE: process.env.WP_MEM_E2E_ROOT,
            WP_MEM_READ_MATRIX_SNAPSHOT: join(here, '../support/read-matrix-649.json'),
        },
        stdio: 'inherit',
    });
    execFileSync('php', [join(here, 'settings-api.php')], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: process.env.WP_MEM_E2E_ROOT },
        stdio: 'inherit',
    });
    execFileSync('php', [join(here, 'workspace-settings-rest.php')], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: process.env.WP_MEM_E2E_ROOT },
        stdio: 'inherit',
    });
    execFileSync('php', [join(here, 'rest-args-652.php')], {
        cwd: process.env.WP_MEM_E2E_ROOT,
        env: { ...process.env, WP_MEM_E2E_STATE: process.env.WP_MEM_E2E_ROOT },
        stdio: 'inherit',
    });
} finally {
    clean();
}
