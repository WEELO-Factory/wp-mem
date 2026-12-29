import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const databases = fileURLToPath(new URL('../includes/databases.php', import.meta.url));

function creationStatuses(canPublish) {
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        function add_action() {}
        function current_user_can($cap) {
            return 'publish_pages' === $cap && 'yes' === $GLOBALS['argv'][2];
        }
        require $argv[1];
        echo json_encode(array_map('wp_mem_databases_creation_status', ['private', 'workspace']));
    `, databases, canPublish ? 'yes' : 'no'], { encoding: 'utf8' });
    return JSON.parse(result);
}

test('#42 Only workspace visibility maps to the shared WordPress status.', () => {
    assert.deepEqual(creationStatuses(true), ['private', 'publish']);
});

test('#40 A creator without page publishing rights gets drafts for both choices.', () => {
    assert.deepEqual(creationStatuses(false), ['draft', 'draft']);
});
