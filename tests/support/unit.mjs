import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { test } from 'node:test';

// Load the subject inside each test so one missing module can't hide the other cases.
export function casesFor(area) {
    const path = `src/${area}.mjs`;
    const url = new URL(`../../${path}`, import.meta.url);

    return function check(issue, operation, description, input, expected) {
        test(`#${issue} ${description}`, async () => {
            assert.ok(existsSync(url), `Missing ${path} for ${operation}()`);
            const subject = (await import(url.href))[operation];
            assert.equal(typeof subject, 'function', `Missing export ${operation}() in ${path}`);

            // Fixtures can be shared across cases, even if an operation mutates its input.
            const actual = await subject(structuredClone(input));
            assert.deepStrictEqual(actual, expected);
        });
    };
}
