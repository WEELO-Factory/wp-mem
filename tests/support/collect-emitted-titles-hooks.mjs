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

export async function resolve(specifier, context, nextResolve) {
    if (specifier === 'node:test') {
        return { shortCircuit: true, url: stubUrl };
    }
    return nextResolve(specifier, context);
}
