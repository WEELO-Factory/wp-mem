import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseNeon } from './neon.mjs';

const repoRoot = fileURLToPath(new URL('../..', import.meta.url));
export const BASELINE_FILES = ['phpstan-baseline.neon', 'phpstan-tests-baseline.neon'];
export const FORBIDDEN_IDENTIFIERS = ['argument.type', 'return.type'];

export function parseBaselineDocument(source) {
	const document = parseNeon(source);
	const ignoreErrors = document?.parameters?.ignoreErrors;
	if (!Array.isArray(ignoreErrors)) {
		throw new Error('PHPStan baseline is missing parameters.ignoreErrors');
	}
	return ignoreErrors.map((entry, index) => {
		if (!entry || typeof entry !== 'object' || Array.isArray(entry)) {
			throw new Error(`PHPStan baseline entry ${index} is not a mapping`);
		}
		const identifier = entry.identifier;
		const path = entry.path;
		const count = entry.count ?? 1;
		if (typeof identifier !== 'string' || identifier === '') {
			throw new Error(`PHPStan baseline entry ${index} is missing identifier`);
		}
		if (typeof path !== 'string' || path === '') {
			throw new Error(`PHPStan baseline entry ${index} is missing path`);
		}
		if (!Number.isInteger(count) || count < 1) {
			throw new Error(`PHPStan baseline entry ${index} has invalid count`);
		}
		return {
			message: typeof entry.message === 'string' ? entry.message : '',
			identifier,
			path,
			count,
		};
	});
}

export function summarizeBaseline(entries) {
	const byIdentifier = {};
	const byFile = {};
	let total = 0;
	for (const entry of entries) {
		total += entry.count;
		byIdentifier[entry.identifier] = (byIdentifier[entry.identifier] || 0) + entry.count;
		byFile[entry.path] = (byFile[entry.path] || 0) + entry.count;
	}
	return { total, byIdentifier, byFile, entries };
}

export function readBaselineFile(path) {
	return summarizeBaseline(parseBaselineDocument(readFileSync(path, 'utf8')));
}

export function forbiddenIdentifierViolations(summary, file) {
	const violations = [];
	for (const identifier of FORBIDDEN_IDENTIFIERS) {
		const count = summary.byIdentifier[identifier] || 0;
		if (count > 0) {
			violations.push(`${file}: forbidden identifier ${identifier} appears ${count} time(s)`);
		}
	}
	for (const entry of summary.entries) {
		if (entry.identifier === 'class.notFound' && /Two_Factor_/.test(entry.message)) {
			violations.push(`${file}: Two_Factor class.notFound remains in ${entry.path}`);
		}
	}
	return violations;
}

function countGrowth(current, previous, label) {
	const violations = [];
	const keys = new Set([...Object.keys(current), ...Object.keys(previous)]);
	for (const key of [...keys].sort()) {
		const now = current[key] || 0;
		const before = previous[key] || 0;
		if (now > before) {
			violations.push(`${label} ${key} grew from ${before} to ${now}`);
		}
	}
	return violations;
}

export function ratchetViolations(current, previous, file) {
	const violations = [];
	if (current.total > previous.total) {
		violations.push(`${file}: total ignored errors grew from ${previous.total} to ${current.total}`);
	}
	violations.push(...countGrowth(current.byIdentifier, previous.byIdentifier, `${file} identifier`));
	violations.push(...countGrowth(current.byFile, previous.byFile, `${file} file`));
	return violations;
}

function gitShow(ref, file) {
	const result = spawnSync('git', ['show', `${ref}:${file}`], {
		cwd: repoRoot,
		encoding: 'utf8',
	});
	return result.status === 0 ? result.stdout : null;
}

export function readMainBaseline(file) {
	const refs = ['origin/main', 'main'];
	if (process.env.GITHUB_BASE_REF) {
		refs.unshift(`origin/${process.env.GITHUB_BASE_REF}`, process.env.GITHUB_BASE_REF);
	}
	for (const ref of refs) {
		const source = gitShow(ref, file);
		if (source !== null) {
			return summarizeBaseline(parseBaselineDocument(source));
		}
	}
	const fetched = spawnSync('git', ['fetch', '--depth=1', 'origin', process.env.GITHUB_BASE_REF || 'main'], {
		cwd: repoRoot,
		encoding: 'utf8',
	});
	if (fetched.status === 0) {
		const source = gitShow('origin/main', file) ?? gitShow('FETCH_HEAD', file);
		if (source !== null) {
			return summarizeBaseline(parseBaselineDocument(source));
		}
	}
	throw new Error(`Unable to read ${file} from main for the PHPStan baseline ratchet`);
}

export function repositoryBaselineViolations(root = repoRoot) {
	const violations = [];
	for (const file of BASELINE_FILES) {
		const current = readBaselineFile(join(root, file));
		violations.push(...forbiddenIdentifierViolations(current, file));
		violations.push(...ratchetViolations(current, readMainBaseline(file), file));
	}
	return violations;
}
