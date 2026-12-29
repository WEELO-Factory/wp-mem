import { spawnSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { extname, join, relative } from 'node:path';
import { pathToFileURL, fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('../..', import.meta.url));
const phpExtractor = join(repoRoot, 'scripts', 'php-comments.php');
const xmlExtractor = join(repoRoot, 'scripts', 'xml-comments.php');
const baselinePath = join(repoRoot, 'tests', 'support', 'comment-baseline.json');
const requireFromDataviews = createRequire(join(repoRoot, 'scripts', 'dataviews', 'package.json'));

export const BUILT_BUNDLES = new Set([
    'assets/admin/dataviews-rtl.css',
    'assets/admin/dataviews.css',
    'assets/admin/dataviews.js',
    'assets/admin/dataviews.mjs',
    'assets/admin/helpers.js',
    'assets/admin/helpers.mjs',
    'assets/admin/workspace.js',
]);

const SKIP_DIR_NAMES = new Set(['.git', 'node_modules', 'vendor']);
const JS_EXTENSIONS = new Set(['.js', '.jsx', '.mjs', '.cjs', '.ts', '.tsx', '.mts', '.cts']);
const SCAN_EXTENSIONS = new Set(['.css', '.php', '.xml', ...JS_EXTENSIONS]);

const TYPECHECK_TAG =
    /@(?:param|return|returns|var|throws|template|extends|implements|property(?:-read|-write)?|method|mixin|phpstan-[\w-]+|psalm-[\w-]+|type|typedef|callback|enum|satisfies|import|overload|this|augments)\b/;

const SECURITY_REASONING =
    /\b(?:security|insecure|vulnerabilit(?:y|ies)|privacy|private title|private data|data[- ]loss|nonce|csrf|xss|unauthorized|unauthorised|credential|secret)\b/i;

const LINE_CITATION_FIX = 'refer to the function, class or test by name';
const SOURCE_EXTENSION = 'php|mjs|cjs|jsx|tsx|mts|cts|css|json|yaml|yml|js|ts|md';

/** @type {Promise<{ api: { createSourceFile: Function, close: Function }, getChildren: Function, getLeadingCommentRanges: Function, getTrailingCommentRanges: Function }> | undefined} */
let typescriptTools;

/**
 * @param {string} root
 * @returns {string[]}
 */
export function listScanFiles(root = repoRoot) {
    const files = [];
    walk(root, root, files);
    return files.sort();
}

/**
 * @param {string} root
 * @param {string} directory
 * @param {string[]} files
 */
function walk(root, directory, files) {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
        if (SKIP_DIR_NAMES.has(entry.name)) continue;
        const full = join(directory, entry.name);
        if (entry.isDirectory()) {
            walk(root, full, files);
            continue;
        }
        if (!entry.isFile()) continue;
        const rel = relative(root, full).replaceAll('\\', '/');
        if (BUILT_BUNDLES.has(rel)) continue;
        const ext = extname(entry.name);
        if (SCAN_EXTENSIONS.has(ext) || entry.name.endsWith('.d.ts') || entry.name.endsWith('.xml.dist')) {
            files.push(full);
        }
    }
}

/**
 * @param {string} source
 * @param {number} offset
 * @returns {number}
 */
export function lineNumberAt(source, offset) {
    return source.slice(0, offset).split('\n').length;
}

/**
 * @returns {Promise<{ api: { createSourceFile: Function, close: Function }, getChildren: Function, getLeadingCommentRanges: Function, getTrailingCommentRanges: Function }>}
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
                getChildren: ast.getChildren,
                getLeadingCommentRanges: ast.getLeadingCommentRanges,
                getTrailingCommentRanges: ast.getTrailingCommentRanges,
            };
        })();
    }
    return typescriptTools;
}

/**
 * @param {string} contents
 * @param {string} [fileName]
 * @returns {Promise<Array<{ line: number, text: string }>>}
 */
export async function extractJsComments(contents, fileName = 'file.js') {
    const { api, getChildren, getLeadingCommentRanges, getTrailingCommentRanges } = await loadTypescript();
    const retained = api.createSourceFile(fileName, contents);
    const sourceFile = retained.sourceFile;
    const text = sourceFile.text;
    const seen = new Set();
    const comments = [];
    const addRanges = (ranges) => {
        for (const range of ranges || []) {
            const key = `${range.pos}:${range.end}`;
            if (seen.has(key)) continue;
            seen.add(key);
            comments.push({
                line: lineNumberAt(text, range.pos),
                text: text.slice(range.pos, range.end),
            });
        }
    };
    const visit = (node) => {
        addRanges(getLeadingCommentRanges(text, node.pos));
        addRanges(getTrailingCommentRanges(text, node.end));
        for (const child of getChildren(node, sourceFile)) visit(child);
    };
    visit(sourceFile);
    addRanges(getLeadingCommentRanges(text, text.length));
    retained.dispose();
    comments.sort((left, right) => left.line - right.line || left.text.localeCompare(right.text));
    return comments;
}

/**
 * @param {string} contents
 * @param {number} start
 * @returns {number}
 */
function skipCssString(contents, start) {
    const quote = contents[start];
    let index = start + 1;
    while (index < contents.length) {
        if (contents[index] === '\\') {
            index += 2;
            continue;
        }
        if (contents[index] === quote) return index + 1;
        index += 1;
    }
    return contents.length;
}

/**
 * @param {string} contents
 * @returns {Array<{ line: number, text: string }>}
 */
export function extractCssComments(contents) {
    const comments = [];
    let index = 0;
    while (index < contents.length) {
        const char = contents[index];
        if (char === "'" || char === '"') {
            index = skipCssString(contents, index);
            continue;
        }
        if (char === '/' && contents[index + 1] === '*') {
            const close = contents.indexOf('*/', index + 2);
            const end = close === -1 ? contents.length : close + 2;
            comments.push({ line: lineNumberAt(contents, index), text: contents.slice(index, end) });
            index = end;
            continue;
        }
        index += 1;
    }
    return comments;
}

/**
 * @param {string[]} files
 * @returns {Record<string, Array<{ line: number, text: string, kind?: string }>>}
 */
export function extractPhpComments(files) {
    if (files.length === 0) return {};
    const result = spawnSync('php', [phpExtractor], {
        cwd: repoRoot,
        encoding: 'utf8',
        input: `${files.join('\n')}\n`,
        maxBuffer: 32 * 1024 * 1024,
    });
    if (result.status !== 0) {
        throw new Error(result.stderr || result.stdout || 'PHP comment extraction failed');
    }
    return JSON.parse(result.stdout);
}

/**
 * @param {string[]} files
 * @returns {Record<string, Array<{ line: number, text: string, kind?: string }>>}
 */
export function extractXmlComments(files) {
    if (files.length === 0) return {};
    const result = spawnSync('php', [xmlExtractor], {
        cwd: repoRoot,
        encoding: 'utf8',
        input: `${files.join('\n')}\n`,
        maxBuffer: 32 * 1024 * 1024,
    });
    if (result.status !== 0) {
        throw new Error(result.stderr || result.stdout || 'XML comment extraction failed');
    }
    return JSON.parse(result.stdout);
}

/**
 * @param {string} text
 * @returns {string}
 */
export function commentBody(text) {
    return text
        .replace(/^\/\*\*?/, '')
        .replace(/\*\/$/, '')
        .replace(/^\/\//, '')
        .replace(/^<!--/, '')
        .replace(/-->$/, '')
        .replace(/^\s*\* ?/gm, '')
        .trim();
}

/**
 * @param {string} text
 * @returns {boolean}
 */
function isConcise(text) {
    const body = commentBody(text);
    return body.length > 0 && body.length <= 280 && body.split('\n').length <= 5;
}

/**
 * @param {string} text
 * @returns {boolean}
 */
export function phpcsSuppressionHasReason(text) {
    const lines = text.split('\n');
    for (const line of lines) {
        if (!/\b(?:phpcs:(?:ignoreFile|ignore|disable)|@codingStandardsIgnore(?:File|Start|Line))\b/i.test(line)) {
            continue;
        }
        const match = line.match(/(?:^|\s)--\s+(.+?)(?:\*\/)?\s*$/);
        if (!match || !/[A-Za-z0-9]/.test(match[1])) return false;
    }
    return true;
}

/**
 * @param {string} text
 * @returns {boolean}
 */
export function biomeSuppressionHasReason(text) {
    const body = commentBody(text);
    if (!/^biome-ignore(?:-all|-start|-end)?\b/.test(body)) return true;
    if (/^biome-ignore-end\b/.test(body)) return true;
    const match = body.match(/^biome-ignore(?:-all|-start)?\b[^:]*:\s*(.+)$/);
    return Boolean(match && /[A-Za-z0-9]/.test(match[1]));
}

/**
 * True when a comment cites a source line instead of a named symbol.
 *
 * @param {string} text
 * @returns {boolean}
 */
export function commentCitesLineNumber(text) {
    const body = commentBody(text);
    if (/\blines?\s+\d+(?:\s*(?:[-–]|to|,|&|and)\s*\d+)*/i.test(body)) return true;
    if (/\bL\d+(?:-\d+)?\b/.test(body)) return true;
    const fileLine = new RegExp(
        `(?<![\\w.-])(?:[A-Za-z]:)?[\\\\/]?(?:[\\w.-]+[\\\\/])*[\\w.-]+\\.(?:${SOURCE_EXTENSION}):\\d+(?:(?:\\s*[-–]\\s*|\\s*,\\s*)\\d+)*`,
        'i',
    );
    return fileLine.test(body);
}

/**
 * @param {string} text
 * @param {{ file?: string, language?: string }} [context]
 * @returns {boolean}
 */
export function isAllowedComment(text, context = {}) {
    const body = commentBody(text);
    const file = context.file || '';
    if (/translators\s*:/i.test(body)) return true;
    if (file === 'wp-mem.php' && /Plugin Name\s*:/i.test(text)) return true;
    if (
        /(?:^|\n)\s*(?:\*\s*)?(?:@license\b|SPDX-License-Identifier\b|License:\s*GPL)/i.test(body) ||
        /Bundled license information/i.test(text)
    ) {
        return true;
    }
    if (/^\/\*!/.test(text) || /^\/\*\s*REPORT\s*\*\/$/.test(text.trim())) return true;
    if (text.trimStart().startsWith('/**') && TYPECHECK_TAG.test(text)) return true;
    if (/\b(?:phpcs:(?:ignoreFile|ignore|disable|enable)|@codingStandardsIgnore(?:File|Start|End|Line))\b/i.test(body)) {
        return phpcsSuppressionHasReason(text);
    }
    if (/^biome-ignore(?:-all|-start|-end)?\b/.test(body)) {
        return biomeSuppressionHasReason(text);
    }
    if (isConcise(text) && SECURITY_REASONING.test(body)) return true;
    if (
        context.language === 'xml' &&
        isConcise(text) &&
        /\b(?:exclude(?:-pattern)?|exclusion|dedicated)\b/i.test(body)
    ) {
        return true;
    }
    return false;
}

/**
 * @param {string} file
 * @param {string} root
 * @returns {string}
 */
export function languageFor(file, root = repoRoot) {
    const rel = relative(root, file).replaceAll('\\', '/');
    const ext = extname(rel);
    if (ext === '.php') return 'php';
    if (ext === '.css') return 'css';
    if (ext === '.xml' || rel.endsWith('.xml.dist')) return 'xml';
    return 'js';
}

/**
 * @param {string} file
 * @param {string} language
 * @param {Array<{ line: number, text: string, kind?: string }>} comments
 * @returns {{ allowed: Array<{ line: number, text: string }>, disallowed: Array<{ line: number, text: string }>, suppressions: string[], lineCitations: string[] }}
 */
export function classifyComments(file, language, comments) {
    const allowed = [];
    const disallowed = [];
    const suppressions = [];
    const lineCitations = [];
    for (const comment of comments) {
        if (!phpcsSuppressionHasReason(comment.text) || !biomeSuppressionHasReason(comment.text)) {
            suppressions.push(`${file}:${comment.line}: suppression comment requires a reason`);
        }
        if (commentCitesLineNumber(comment.text)) {
            lineCitations.push(`${file}:${comment.line}: comment cites a line number; ${LINE_CITATION_FIX}`);
        }
        if (isAllowedComment(comment.text, { file, language })) allowed.push(comment);
        else disallowed.push(comment);
    }
    return { allowed, disallowed, suppressions, lineCitations };
}

/**
 * @param {string} file
 * @param {string} [root]
 * @param {Record<string, Array<{ line: number, text: string, kind?: string }>>} [phpComments]
 * @returns {Promise<Array<{ line: number, text: string, kind?: string }>>}
 */
export async function extractCommentsFromFile(file, root = repoRoot, phpComments = {}, xmlComments = {}) {
    const language = languageFor(file, root);
    if (language === 'php') {
        return phpComments[file] || phpComments[relative(root, file)] || [];
    }
    if (language === 'xml') {
        return xmlComments[file] || xmlComments[relative(root, file)] || [];
    }
    const source = readFileSync(file, 'utf8');
    if (language === 'css') return extractCssComments(source);
    return extractJsComments(source, file);
}

/**
 * @param {string} [root]
 * @returns {Promise<{ counts: Record<string, number>, details: Record<string, Array<{ line: number, text: string }>>, suppressions: string[], lineCitations: string[] }>}
 */
export async function scanRepositoryComments(root = repoRoot) {
    const files = listScanFiles(root);
    const phpFiles = files.filter((file) => file.endsWith('.php'));
    const xmlFiles = files.filter((file) => file.endsWith('.xml') || file.endsWith('.xml.dist'));
    const phpComments = extractPhpComments(phpFiles);
    const xmlComments = extractXmlComments(xmlFiles);
    /** @type {Record<string, number>} */
    const counts = {};
    /** @type {Record<string, Array<{ line: number, text: string }>>} */
    const details = {};
    const suppressions = [];
    const lineCitations = [];
    for (const file of files) {
        const rel = relative(root, file).replaceAll('\\', '/');
        const language = languageFor(file, root);
        const comments = await extractCommentsFromFile(file, root, phpComments, xmlComments);
        const classified = classifyComments(rel, language, comments);
        suppressions.push(...classified.suppressions);
        lineCitations.push(...classified.lineCitations);
        if (classified.disallowed.length > 0) {
            counts[rel] = classified.disallowed.length;
            details[rel] = classified.disallowed;
        }
    }
    return { counts, details, suppressions, lineCitations };
}

/**
 * @param {string} [path]
 * @returns {Record<string, number>}
 */
export function readCommentBaseline(path = baselinePath) {
    return JSON.parse(readFileSync(path, 'utf8'));
}

/**
 * @param {Record<string, number>} counts
 * @param {Record<string, number>} baseline
 * @param {Record<string, Array<{ line: number, text: string }>>} [details]
 * @param {string[]} [suppressions]
 * @returns {string[]}
 */
export function commentRatchetViolations(counts, baseline, details = {}, suppressions = []) {
    const violations = [...suppressions];
    const files = new Set([...Object.keys(counts), ...Object.keys(baseline)]);
    for (const file of [...files].sort()) {
        const count = counts[file] || 0;
        const allowed = baseline[file] || 0;
        if (count > allowed) {
            const extras = (details[file] || [])
                .map((comment) => `${file}:${comment.line}: non-allowed comment`)
                .join('\n');
            violations.push(
                `${file}: non-allowed comments increased from ${allowed} to ${count}${extras ? `\n${extras}` : ''}`,
            );
        } else if (count < allowed) {
            violations.push(
                `${file}: non-allowed comments dropped from ${allowed} to ${count}; lower the baseline in tests/support/comment-baseline.json`,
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
export async function repositoryCommentViolations(root = repoRoot, baseline = readCommentBaseline()) {
    const scan = await scanRepositoryComments(root);
    return [
        ...scan.lineCitations,
        ...commentRatchetViolations(scan.counts, baseline, scan.details, scan.suppressions),
    ];
}

/**
 * @param {Record<string, number>} counts
 * @returns {string}
 */
export function formatBaseline(counts) {
    const ordered = {};
    for (const file of Object.keys(counts).sort()) {
        if (counts[file] > 0) ordered[file] = counts[file];
    }
    return `${JSON.stringify(ordered, null, 4)}\n`;
}

export { baselinePath, phpExtractor, repoRoot, xmlExtractor };
