import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

// Issue numbers are the test prefixes. The catalog IDs keep the same leading
// zeros as FEATURES.md. Feature PRs can land independently in any order.
const ids = JSON.parse(readFileSync(new URL('./launch.json', import.meta.url), 'utf8'));

export function launchFeatures(exists = path => existsSync(join(import.meta.dirname, path))) {
    return Object.entries(ids).map(([number, id]) => {
        const base = 'launch-' + number;
        const paths = [base + '.test.mjs', 'e2e/' + base + '.spec.mjs', 'abilities/' + base + '.php'];
        const missing = paths.filter(path => !exists(path));
        if (missing.length && missing.length !== paths.length) {
            throw new Error('Missing tests for #' + number + ': ' + missing.join(', '));
        }
        return { issue: Number(number), id, active: !missing.length };
    });
}
