// Run the WordPress-hook PHP integration checks against the pinned WordPress distribution.
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { WORDPRESS_ARCHIVE, extract } from '../e2e/setup.mjs';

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
