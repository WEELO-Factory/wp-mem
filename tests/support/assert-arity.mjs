import { readdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { extname, join, relative } from 'node:path';
import { pathToFileURL, fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('../..', import.meta.url));
const requireFromDataviews = createRequire(join(repoRoot, 'scripts', 'dataviews', 'package.json'));

const ASSERT_MODULES = new Set(['node:assert', 'node:assert/strict', 'assert', 'assert/strict']);

/** @type {Record<string, number>} */
export const ASSERT_MAX_ARGS = {
    assert: 2,
    deepEqual: 3,
    deepStrictEqual: 3,
    doesNotMatch: 3,
    doesNotReject: 3,
    doesNotThrow: 3,
    equal: 3,
    fail: 5,
    ifError: 1,
    match: 3,
    notDeepEqual: 3,
    notDeepStrictEqual: 3,
    notEqual: 3,
    notStrictEqual: 3,
    ok: 2,
    partialDeepStrictEqual: 3,
    rejects: 3,
    strictEqual: 3,
    throws: 3,
};

/**
 * @typedef {{ api: { createSourceFile: Function, close: Function }, isCallExpression: Function, isIdentifier: Function, isPropertyAccessExpression: Function, isImportDeclaration: Function, isStringLiteral: Function, isNamedImports: Function, isNamespaceImport: Function }} AssertArityTools
 */

/** @type {Promise<AssertArityTools> | undefined} */
let typescriptTools;

/**
 * @returns {Promise<AssertArityTools>}
 */
async function loadTypescript() {
    if (!typescriptTools) {
        typescriptTools = (async () => {
            const ast = await import(pathToFileURL(requireFromDataviews.resolve('typescript/ast')).href);
            const sync = await import(pathToFileURL(requireFromDataviews.resolve('typescript/sync')).href);
            const api = new sync.API();
            process.once('exit', () => {
                api.close();
            });
            return {
                api,
                isCallExpression: ast.isCallExpression,
                isIdentifier: ast.isIdentifier,
                isPropertyAccessExpression: ast.isPropertyAccessExpression,
                isImportDeclaration: ast.isImportDeclaration,
                isStringLiteral: ast.isStringLiteral,
                isNamedImports: ast.isNamedImports,
                isNamespaceImport: ast.isNamespaceImport,
            };
        })();
    }
    return typescriptTools;
}

/**
 * @param {string} source
 * @param {number} offset
 * @returns {number}
 */
function lineNumberAt(source, offset) {
    return source.slice(0, offset).split('\n').length;
}

/**
 * @param {string} directory
 * @param {string[]} files
 */
function walkTestFiles(directory, files) {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
        if (entry.name === 'node_modules') continue;
        const full = join(directory, entry.name);
        if (entry.isDirectory()) {
            walkTestFiles(full, files);
            continue;
        }
        if (!entry.isFile()) continue;
        const ext = extname(entry.name);
        if (ext === '.mjs' || ext === '.mts') files.push(full);
    }
}

/**
 * @param {string} [root]
 * @returns {string[]}
 */
export function listTestSources(root = join(repoRoot, 'tests')) {
    const files = [];
    walkTestFiles(root, files);
    return files.sort();
}

/**
 * @param {any} declaration
 * @param {AssertArityTools} tools
 * @returns {{ defaultName?: string, namespaceName?: string, named: Map<string, string> }}
 */
function assertBindings(declaration, tools) {
    const named = new Map();
    const specifier = declaration.moduleSpecifier;
    if (!tools.isStringLiteral(specifier) || !ASSERT_MODULES.has(specifier.text)) {
        return { named };
    }
    const clause = declaration.importClause;
    if (!clause) return { named };
    const defaultName = clause.name?.text;
    const bindings = clause.namedBindings;
    if (bindings && tools.isNamespaceImport(bindings)) {
        return { defaultName, namespaceName: bindings.name.text, named };
    }
    if (bindings && tools.isNamedImports(bindings)) {
        for (const element of bindings.elements) {
            const imported = (element.propertyName ?? element.name).text;
            named.set(element.name.text, imported);
        }
    }
    return { defaultName, named };
}

/**
 * @param {any} expression
 * @param {{ defaultNames: Set<string>, namespaceNames: Set<string>, named: Map<string, string> }} bindings
 * @param {AssertArityTools} tools
 * @returns {{ method: string, maxArgs: number } | undefined}
 */
function calledAssertMethod(expression, bindings, tools) {
    if (tools.isIdentifier(expression) && bindings.defaultNames.has(expression.text)) {
        return { method: 'assert', maxArgs: ASSERT_MAX_ARGS.assert };
    }
    if (tools.isIdentifier(expression) && bindings.named.has(expression.text)) {
        const imported = bindings.named.get(expression.text);
        if (imported === 'default') return { method: 'assert', maxArgs: ASSERT_MAX_ARGS.assert };
        const maxArgs = ASSERT_MAX_ARGS[imported];
        if (maxArgs === undefined) return undefined;
        return { method: imported, maxArgs };
    }
    if (!tools.isPropertyAccessExpression(expression) || !tools.isIdentifier(expression.name)) {
        return undefined;
    }
    const method = expression.name.text;
    const maxArgs = ASSERT_MAX_ARGS[method];
    if (maxArgs === undefined) return undefined;
    const receiver = expression.expression;
    if (tools.isIdentifier(receiver) && (bindings.defaultNames.has(receiver.text) || bindings.namespaceNames.has(receiver.text))) {
        return { method, maxArgs };
    }
    if (
        tools.isPropertyAccessExpression(receiver) &&
        tools.isIdentifier(receiver.expression) &&
        tools.isIdentifier(receiver.name) &&
        receiver.name.text === 'strict' &&
        (bindings.defaultNames.has(receiver.expression.text) || bindings.namespaceNames.has(receiver.expression.text))
    ) {
        return { method, maxArgs };
    }
    return undefined;
}

/**
 * @param {string} contents
 * @param {string} [fileName]
 * @returns {Promise<Array<{ file: string, line: number, method: string, args: number, maxArgs: number }>>}
 */
export async function assertArityViolationsInSource(contents, fileName = 'file.mjs') {
    const tools = await loadTypescript();
    const retained = tools.api.createSourceFile(fileName, contents);
    const sourceFile = retained.sourceFile;
    const bindings = {
        defaultNames: new Set(),
        namespaceNames: new Set(),
        named: new Map(),
    };
    for (const statement of sourceFile.statements) {
        if (!tools.isImportDeclaration(statement)) continue;
        const found = assertBindings(statement, tools);
        if (found.defaultName) bindings.defaultNames.add(found.defaultName);
        if (found.namespaceName) bindings.namespaceNames.add(found.namespaceName);
        for (const [local, imported] of found.named) {
            if (imported === 'strict') bindings.defaultNames.add(local);
            else bindings.named.set(local, imported);
        }
    }

    const violations = [];
    const visit = (node) => {
        if (tools.isCallExpression(node)) {
            const called = calledAssertMethod(node.expression, bindings, tools);
            if (called && node.arguments.length > called.maxArgs) {
                violations.push({
                    file: fileName,
                    line: lineNumberAt(contents, node.getStart(sourceFile)),
                    method: called.method,
                    args: node.arguments.length,
                    maxArgs: called.maxArgs,
                });
            }
        }
        for (const child of node.getChildren(sourceFile)) visit(child);
    };
    visit(sourceFile);
    retained.dispose();
    return violations;
}

/**
 * @param {string} [root]
 * @returns {Promise<Array<{ file: string, line: number, method: string, args: number, maxArgs: number }>>}
 */
export async function repositoryAssertArityViolations(root = join(repoRoot, 'tests')) {
    const violations = [];
    for (const file of listTestSources(root)) {
        const rel = relative(repoRoot, file).replaceAll('\\', '/');
        const found = await assertArityViolationsInSource(readFileSync(file, 'utf8'), rel);
        violations.push(...found);
    }
    return violations;
}
