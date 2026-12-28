import { registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const stubUrl =
    'data:text/javascript,' +
    encodeURIComponent(`
function test(name) {
    if (typeof name === 'string') {
        (globalThis.__wpMemEmittedTitles ??= []).push(name);
    }
}
test.skip = test;
test.only = test;
test.todo = test;
export { test };
export default test;
`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === 'node:test') {
            return { shortCircuit: true, url: stubUrl };
        }
        return nextResolve(specifier, context);
    },
});

globalThis.__wpMemEmittedTitles = [];

for (const file of process.argv.slice(2)) {
    await import(pathToFileURL(file).href);
}

process.stdout.write(JSON.stringify(globalThis.__wpMemEmittedTitles));
