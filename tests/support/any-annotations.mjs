import { readdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { extname, join, relative } from 'node:path';
import { pathToFileURL, fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('../..', import.meta.url));
const requireFromDataviews = createRequire(join(repoRoot, 'scripts', 'dataviews', 'package.json'));
const baselinePath = join(repoRoot, 'tests', 'support', 'any-annotation-baseline.json');
const SCAN_EXTENSIONS = new Set(['.mjs', '.mts', '.js', '.jsx', '.ts', '.cts']);

/**
 * @typedef {{ api: { createSourceFile: Function, close: Function }, SyntaxKind: { AnyKeyword: number } }} AnyAnnotationTools
 */

/** @type {Promise<AnyAnnotationTools> | undefined} */
let typescriptTools;

/**
 * @returns {Promise<AnyAnnotationTools>}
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
				SyntaxKind: ast.SyntaxKind,
			};
		})();
	}
	return typescriptTools;
}

/**
 * @param {string} directory
 * @param {string[]} files
 */
function walkSources(directory, files) {
	for (const entry of readdirSync(directory, { withFileTypes: true })) {
		if (entry.name === 'node_modules') continue;
		const full = join(directory, entry.name);
		if (entry.isDirectory()) {
			walkSources(full, files);
			continue;
		}
		if (!entry.isFile()) continue;
		if (SCAN_EXTENSIONS.has(extname(entry.name))) files.push(full);
	}
}

/**
 * @param {string} [root]
 * @returns {string[]}
 */
export function listAnyAnnotationFiles(root = repoRoot) {
	const files = [];
	walkSources(join(root, 'src'), files);
	walkSources(join(root, 'tests'), files);
	return files.sort();
}

/**
 * @param {string} contents
 * @param {string} [fileName]
 * @returns {Promise<number>}
 */
export async function countAnyAnnotationsInSource(contents, fileName = 'file.mjs') {
	const tools = await loadTypescript();
	const retained = tools.api.createSourceFile(fileName, contents);
	const sourceFile = retained.sourceFile;
	let count = 0;
	const visit = (node) => {
		if (node.kind === tools.SyntaxKind.AnyKeyword) count += 1;
		for (const child of node.getChildren(sourceFile)) visit(child);
	};
	visit(sourceFile);
	retained.dispose();
	return count;
}

/**
 * @param {string} [root]
 * @returns {Promise<Record<string, number>>}
 */
export async function countRepositoryAnyAnnotations(root = repoRoot) {
	/** @type {Record<string, number>} */
	const counts = {};
	for (const file of listAnyAnnotationFiles(root)) {
		const rel = relative(root, file).replaceAll('\\', '/');
		const count = await countAnyAnnotationsInSource(readFileSync(file, 'utf8'), rel);
		if (count > 0) counts[rel] = count;
	}
	return counts;
}

/**
 * @param {string} [path]
 * @returns {Record<string, number>}
 */
export function readAnyAnnotationBaseline(path = baselinePath) {
	return JSON.parse(readFileSync(path, 'utf8'));
}

/**
 * @param {Record<string, number>} counts
 * @param {Record<string, number>} baseline
 * @returns {string[]}
 */
export function anyAnnotationRatchetViolations(counts, baseline) {
	const violations = [];
	const files = new Set([...Object.keys(counts), ...Object.keys(baseline)]);
	for (const file of [...files].sort()) {
		const count = counts[file] || 0;
		const allowed = baseline[file] || 0;
		if (count > allowed) {
			violations.push(`${file}: any annotations increased from ${allowed} to ${count}`);
		} else if (count < allowed) {
			violations.push(
				`${file}: any annotations dropped from ${allowed} to ${count}; lower the baseline in tests/support/any-annotation-baseline.json`,
			);
		}
	}
	return violations;
}

/**
 * @param {string} [root]
 * @param {Record<string, number>} [baseline]
 * @returns {Promise<string[]>}
 */
export async function repositoryAnyAnnotationViolations(
	root = repoRoot,
	baseline = readAnyAnnotationBaseline(),
) {
	return anyAnnotationRatchetViolations(await countRepositoryAnyAnnotations(root), baseline);
}
