import { spawnSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('../..', import.meta.url));
const tsc = join(repoRoot, 'scripts', 'dataviews', 'node_modules', '.bin', 'tsc');

/**
 * @param {string} directory
 * @param {string[]} files
 */
function walkUnitTests(directory, files) {
	for (const entry of readdirSync(directory, { withFileTypes: true })) {
		if (entry.name === 'node_modules' || entry.name === 'e2e' || entry.name === 'integration') continue;
		const full = join(directory, entry.name);
		if (entry.isDirectory()) {
			walkUnitTests(full, files);
			continue;
		}
		if (!entry.isFile()) continue;
		if (entry.name.endsWith('.test.mjs') || entry.name.endsWith('.test.mts')) files.push(full);
	}
}

/**
 * @param {string} [root]
 * @returns {string[]}
 */
export function listUnitTestFiles(root = repoRoot) {
	const files = [];
	walkUnitTests(join(root, 'tests'), files);
	return files.map((file) => relative(root, file).replaceAll('\\', '/')).sort();
}

/**
 * @param {string} [configPath]
 * @param {string} [root]
 * @returns {string[]}
 */
export function listTsconfigTestsFiles(configPath = join(repoRoot, 'tsconfig.tests.json'), root = repoRoot) {
	const result = spawnSync(tsc, ['--listFilesOnly', '-p', configPath], {
		cwd: root,
		encoding: 'utf8',
	});
	if (result.status !== 0) {
		throw new Error(result.stderr || result.stdout || 'tsc --listFilesOnly failed');
	}
	return result.stdout
		.split(/\r?\n/)
		.map((line) => line.trim())
		.filter(Boolean)
		.map((file) => relative(root, file).replaceAll('\\', '/'))
		.sort();
}

/**
 * @param {string[]} listedFiles
 * @param {string[]} unitTests
 * @returns {string[]}
 */
export function missingUnitTestsFromTypecheck(listedFiles, unitTests) {
	const listed = new Set(listedFiles);
	return unitTests.filter((file) => !listed.has(file));
}
