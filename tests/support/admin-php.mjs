import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

export function phpCasesFor(area) {
    const file = fileURLToPath(new URL(`../../includes/${area}.php`, import.meta.url));
    return function check(issue, operation, description, input, expected) {
        test(`#${issue} ${description}`, () => {
            const result = execFileSync('php', ['-r', `
                define('ABSPATH', dirname($argv[1]) . '/');
                require $argv[1];
                $args = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                echo json_encode($argv[2]($args), JSON_THROW_ON_ERROR);
            `, file, operation], { input: JSON.stringify(input), encoding: 'utf8' });
            assert.deepStrictEqual(JSON.parse(result), expected);
        });
    };
}
