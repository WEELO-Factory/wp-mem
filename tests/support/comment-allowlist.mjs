import { spawnSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { extname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = fileURLToPath(new URL('../..', import.meta.url));
const phpExtractor = join(repoRoot, 'scripts', 'php-comments.php');
const baselinePath = join(repoRoot, 'tests', 'support', 'comment-baseline.json');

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
const SCAN_EXTENSIONS = new Set([
    '.css',
    '.html',
    '.js',
    '.jsx',
    '.mjs',
    '.cjs',
    '.php',
    '.ts',
    '.tsx',
    '.mts',
    '.cts',
    '.yml',
    '.yaml',
]);

const TYPECHECK_TAG =
    /@(?:param|return|returns|var|throws|template|extends|implements|property(?:-read|-write)?|method|mixin|phpstan-[\w-]+|psalm-[\w-]+|type|typedef|callback|enum|satisfies|import|overload|this|augments)\b/;

const SECURITY_REASONING =
    /\b(?:security|insecure|vulnerabilit(?:y|ies)|privacy|private title|private data|data[- ]loss|nonce|csrf|xss|unauthorized|unauthorised|credential|secret)\b/i;

const JS_REGEX_PREFIX_KEYWORDS = new Set([
    'return',
    'throw',
    'case',
    'typeof',
    'void',
    'delete',
    'new',
    'in',
    'of',
    'instanceof',
    'yield',
    'await',
    'else',
    'do',
]);

const JS_CONTROL_PAREN_KEYWORDS = new Set(['if', 'while', 'for', 'with', 'switch']);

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
        if (SCAN_EXTENSIONS.has(extname(entry.name))) files.push(full);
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
 * @param {string} contents
 * @param {number} start
 * @returns {number}
 */
function skipJsString(contents, start) {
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
 * @param {string} token
 * @returns {boolean}
 */
function isJsValueToken(token) {
    if (!token || token === '=>' || token === '++' || token === '--' || token === '!') return false;
    if (token === 'value') return true;
    if (token.length > 1) return !JS_REGEX_PREFIX_KEYWORDS.has(token);
    return /[A-Za-z0-9_$)\]\}'"`]/.test(token);
}

/**
 * @param {string} lastToken
 * @param {boolean} lastClosedParenWasControl
 * @returns {boolean}
 */
function jsRegexCanFollow(lastToken, lastClosedParenWasControl) {
    if (!lastToken) return true;
    if (JS_REGEX_PREFIX_KEYWORDS.has(lastToken)) return true;
    if (lastToken === '=>') return true;
    if (lastToken === ')') return lastClosedParenWasControl;
    if (lastToken === '>') return false;
    return lastToken.length === 1 && !/[A-Za-z0-9_$)'"`\]\}>]/.test(lastToken);
}

/**
 * @param {string} contents
 * @param {number} start
 * @returns {number}
 */
function skipJsNumber(contents, start) {
    let index = start;
    while (index < contents.length && /[0-9A-Fa-fXxNn._]/.test(contents[index])) index += 1;
    return index;
}

/**
 * @param {string} contents
 * @param {number} index
 * @param {string} lastToken
 * @returns {boolean}
 */
function looksLikeJsxStart(contents, index, lastToken) {
    if (contents[index] !== '<') return false;
    const next = contents[index + 1];
    if (next !== '>' && !/[A-Za-z]/.test(next || '')) return false;
    if (!lastToken) return true;
    if (JS_REGEX_PREFIX_KEYWORDS.has(lastToken)) return true;
    if (lastToken === '=>') return true;
    return lastToken.length === 1 && /[({[=,:;!?&|+\-*%^~<>]/.test(lastToken);
}

/**
 * @param {string} contents
 * @param {number} start
 * @param {boolean} jsx
 * @returns {{ comments: Array<{ line: number, text: string }>, index: number }}
 */
function skipJsxElement(contents, start, jsx) {
    const comments = [];
    let index = start;
    if (contents[index] !== '<') return { comments, index };
    index += 1;
    if (contents[index] === '/') {
        const close = contents.indexOf('>', index);
        return { comments, index: close === -1 ? contents.length : close + 1 };
    }
    while (index < contents.length) {
        const char = contents[index];
        if (char === "'" || char === '"') {
            index = skipJsString(contents, index);
            continue;
        }
        if (char === '{') {
            const nested = extractJsComments(contents, index + 1, true, jsx);
            comments.push(...nested.comments);
            index = nested.index + 1;
            continue;
        }
        if (char === '/' && contents[index + 1] === '/') {
            const lineEnd = contents.indexOf('\n', index);
            const end = lineEnd === -1 ? contents.length : lineEnd;
            comments.push({ line: lineNumberAt(contents, index), text: contents.slice(index, end) });
            index = lineEnd === -1 ? contents.length : lineEnd + 1;
            continue;
        }
        if (char === '/' && contents[index + 1] === '*') {
            const close = contents.indexOf('*/', index + 2);
            const end = close === -1 ? contents.length : close + 2;
            comments.push({ line: lineNumberAt(contents, index), text: contents.slice(index, end) });
            index = end;
            continue;
        }
        if (char === '/' && contents[index + 1] === '>') {
            return { comments, index: index + 2 };
        }
        if (char === '>') {
            index += 1;
            break;
        }
        index += 1;
    }
    while (index < contents.length) {
        if (contents[index] === '{') {
            const nested = extractJsComments(contents, index + 1, true, jsx);
            comments.push(...nested.comments);
            index = nested.index + 1;
            continue;
        }
        if (contents[index] === '<') {
            if (contents[index + 1] === '/') {
                const close = contents.indexOf('>', index);
                return { comments, index: close === -1 ? contents.length : close + 1 };
            }
            const nested = skipJsxElement(contents, index, jsx);
            comments.push(...nested.comments);
            index = nested.index;
            continue;
        }
        index += 1;
    }
    return { comments, index };
}

/**
 * @param {string} contents
 * @param {number} start
 * @returns {number}
 */
function skipJsRegex(contents, start) {
    let index = start + 1;
    let inClass = false;
    while (index < contents.length) {
        const char = contents[index];
        if (char === '\\') {
            index += 2;
            continue;
        }
        if (char === '[') inClass = true;
        else if (char === ']') inClass = false;
        else if (char === '/' && !inClass) return index + 1;
        else if (char === '\n') return index;
        index += 1;
    }
    return contents.length;
}

/**
 * @param {string} contents
 * @param {number} [start]
 * @param {boolean} [stopAtUnmatchedBrace]
 * @returns {{ comments: Array<{ line: number, text: string }>, index: number }}
 */
export function extractJsComments(contents, start = 0, stopAtUnmatchedBrace = false, jsx = false) {
    const comments = [];
    let index = start;
    let braceDepth = 0;
    let lastToken = '';
    let previousToken = '';
    let lastClosedParenWasControl = false;
    const parenStack = [];
    const remember = (token) => {
        previousToken = lastToken;
        lastToken = token;
    };
    if (start === 0 && contents.startsWith('#!')) {
        const lineEnd = contents.indexOf('\n');
        index = lineEnd === -1 ? contents.length : lineEnd + 1;
    }
    while (index < contents.length) {
        const char = contents[index];
        if (/\s/.test(char)) {
            index += 1;
            continue;
        }
        if (stopAtUnmatchedBrace && char === '}' && braceDepth === 0) {
            return { comments, index };
        }
        if (char === "'" || char === '"') {
            index = skipJsString(contents, index);
            remember('value');
            continue;
        }
        if (char === '`') {
            const nested = extractJsTemplate(contents, index, jsx);
            comments.push(...nested.comments);
            index = nested.index;
            remember('value');
            continue;
        }
        if (jsx && looksLikeJsxStart(contents, index, lastToken)) {
            const nested = skipJsxElement(contents, index, jsx);
            comments.push(...nested.comments);
            index = nested.index;
            remember('value');
            continue;
        }
        if (char === '/' && contents[index + 1] === '/') {
            const lineEnd = contents.indexOf('\n', index);
            const end = lineEnd === -1 ? contents.length : lineEnd;
            comments.push({ line: lineNumberAt(contents, index), text: contents.slice(index, end) });
            index = lineEnd === -1 ? contents.length : lineEnd + 1;
            continue;
        }
        if (char === '/' && contents[index + 1] === '*') {
            const close = contents.indexOf('*/', index + 2);
            const end = close === -1 ? contents.length : close + 2;
            comments.push({ line: lineNumberAt(contents, index), text: contents.slice(index, end) });
            index = end;
            continue;
        }
        if (char === '/' && jsRegexCanFollow(lastToken, lastClosedParenWasControl)) {
            index = skipJsRegex(contents, index);
            remember('value');
            continue;
        }
        if (/[A-Za-z_$]/.test(char)) {
            let end = index + 1;
            while (end < contents.length && /[A-Za-z0-9_$]/.test(contents[end])) end += 1;
            remember(contents.slice(index, end));
            index = end;
            continue;
        }
        if (/[0-9]/.test(char) || (char === '.' && /[0-9]/.test(contents[index + 1] || ''))) {
            index = skipJsNumber(contents, index);
            remember('value');
            continue;
        }
        if (char === '(') {
            const opensControl =
                JS_CONTROL_PAREN_KEYWORDS.has(lastToken) || (lastToken === 'await' && previousToken === 'for');
            parenStack.push(opensControl);
            remember('(');
            index += 1;
            continue;
        }
        if (char === ')') {
            lastClosedParenWasControl = parenStack.pop() === true;
            remember(')');
            index += 1;
            continue;
        }
        if (char === '!') {
            remember(isJsValueToken(lastToken) ? 'value' : '!');
            index += 1;
            continue;
        }
        if ((char === '+' || char === '-') && contents[index + 1] === char) {
            remember(isJsValueToken(lastToken) ? 'value' : char + char);
            index += 2;
            continue;
        }
        if (char === '>' && lastToken === '=') {
            remember('=>');
            index += 1;
            continue;
        }
        if (char === '{') braceDepth += 1;
        else if (char === '}') braceDepth -= 1;
        remember(char);
        index += 1;
    }
    return { comments, index };
}

/**
 * @param {string} contents
 * @param {number} start
 * @returns {{ comments: Array<{ line: number, text: string }>, index: number }}
 */
function extractJsTemplate(contents, start, jsx = false) {
    const comments = [];
    let index = start + 1;
    while (index < contents.length) {
        if (contents[index] === '\\') {
            index += 2;
            continue;
        }
        if (contents[index] === '`') return { comments, index: index + 1 };
        if (contents[index] === '$' && contents[index + 1] === '{') {
            const nested = extractJsComments(contents, index + 2, true, jsx);
            comments.push(...nested.comments);
            index = nested.index + 1;
            continue;
        }
        index += 1;
    }
    return { comments, index };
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
            index = skipJsString(contents, index);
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
 * @param {string} contents
 * @returns {Array<{ line: number, text: string }>}
 */
export function extractYamlComments(contents) {
    const comments = [];
    const lines = contents.split('\n');
    let quote = '';
    let blockIndent = -1;
    for (let lineIndex = 0; lineIndex < lines.length; lineIndex += 1) {
        const line = lines[lineIndex];
        const indent = (line.match(/^ */) || [''])[0].length;
        if (blockIndent >= 0) {
            if (line.trim() === '' || indent > blockIndent) continue;
            blockIndent = -1;
        }
        if (/:\s*[|>][-+]?\s*(?:#.*)?$/.test(line) || /^\s*-\s*[|>][-+]?\s*(?:#.*)?$/.test(line)) {
            blockIndent = indent;
        }
        for (let i = 0; i < line.length; i += 1) {
            const char = line[i];
            if (quote) {
                if (char === '\\' && quote === '"') {
                    i += 1;
                    continue;
                }
                if (char === quote) {
                    if (quote === "'" && line[i + 1] === "'") {
                        i += 1;
                        continue;
                    }
                    quote = '';
                }
                continue;
            }
            if (char === "'" || char === '"') {
                const prev = i === 0 ? '' : line[i - 1];
                if (i === 0 || /[\s:\[{,]/.test(prev) || (prev === '-' && /^\s*-/.test(line.slice(0, i)))) {
                    quote = char;
                }
                continue;
            }
            if (char === '#' && (i === 0 || /\s/.test(line[i - 1]))) {
                comments.push({ line: lineIndex + 1, text: line.slice(i) });
                break;
            }
        }
    }
    return comments;
}

/**
 * @param {string} contents
 * @returns {Array<{ line: number, text: string }>}
 */
export function extractHtmlComments(contents) {
    const comments = [];
    let index = 0;
    let inTag = false;
    const lower = contents.toLowerCase();
    while (index < contents.length) {
        const char = contents[index];
        if (inTag && (char === "'" || char === '"')) {
            index = skipJsString(contents, index);
            continue;
        }
        if (contents.startsWith('<!--', index)) {
            const close = contents.indexOf('-->', index + 4);
            const end = close === -1 ? contents.length : close + 3;
            comments.push({ line: lineNumberAt(contents, index), text: contents.slice(index, end) });
            index = end;
            inTag = false;
            continue;
        }
        if (lower.startsWith('<script', index) && /[\s>]/.test(contents[index + 7] || '')) {
            const tagEnd = contents.indexOf('>', index);
            if (tagEnd === -1) break;
            const scriptClose = lower.indexOf('</script>', tagEnd + 1);
            const bodyEnd = scriptClose === -1 ? contents.length : scriptClose;
            const body = contents.slice(tagEnd + 1, bodyEnd);
            for (const comment of extractJsComments(body).comments) {
                comments.push({
                    line: lineNumberAt(contents, tagEnd + 1) + comment.line - 1,
                    text: comment.text,
                });
            }
            index = scriptClose === -1 ? contents.length : scriptClose + 9;
            inTag = false;
            continue;
        }
        if (char === '<') inTag = true;
        else if (char === '>') inTag = false;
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
 * @param {string} text
 * @returns {string}
 */
export function commentBody(text) {
    return text
        .replace(/^\/\*\*?/, '')
        .replace(/\*\/$/, '')
        .replace(/^\/\//, '')
        .replace(/^#/, '')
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
        /(?:^|\n)\s*(?:\*\s*)?(?:@license\b|SPDX-License-Identifier\b|License:\s*GPL)/i.test(commentBody(text)) ||
        /Bundled license information/i.test(text)
    ) {
        return true;
    }
    if (/^\/\*!/.test(text) || /^\/\*\s*REPORT\s*\*\/$/.test(text.trim())) return true;
    if ((context.language === 'yaml' || file.endsWith('.yml') || file.endsWith('.yaml')) && /^#\s*v\d+(?:\.\d+)*\b/.test(text.trim())) {
        return true;
    }
    if (text.trimStart().startsWith('/**') && TYPECHECK_TAG.test(text)) return true;
    if (/\b(?:phpcs:(?:ignoreFile|ignore|disable|enable)|@codingStandardsIgnore(?:File|Start|End|Line))\b/i.test(body)) {
        return phpcsSuppressionHasReason(text);
    }
    if (/\bbiome-ignore(?:-all|-start|-end)?\b/.test(body)) {
        return biomeSuppressionHasReason(text);
    }
    if (isConcise(text) && SECURITY_REASONING.test(body)) return true;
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
    if (ext === '.html') return 'html';
    if (ext === '.yml' || ext === '.yaml') return 'yaml';
    if (ext === '.jsx' || ext === '.tsx') return 'jsx';
    return 'js';
}

/**
 * @param {string} file
 * @param {string} language
 * @param {Array<{ line: number, text: string, kind?: string }>} comments
 * @returns {{ allowed: Array<{ line: number, text: string }>, disallowed: Array<{ line: number, text: string }>, suppressions: string[] }}
 */
export function classifyComments(file, language, comments) {
    const allowed = [];
    const disallowed = [];
    const suppressions = [];
    const rel = file;
    for (const comment of comments) {
        if (!phpcsSuppressionHasReason(comment.text) || !biomeSuppressionHasReason(comment.text)) {
            suppressions.push(`${rel}:${comment.line}: suppression comment requires a reason`);
        }
        if (isAllowedComment(comment.text, { file: rel, language })) allowed.push(comment);
        else disallowed.push(comment);
    }
    return { allowed, disallowed, suppressions };
}

/**
 * @param {string} file
 * @param {string} [root]
 * @param {Record<string, Array<{ line: number, text: string, kind?: string }>>} [phpComments]
 * @returns {Array<{ line: number, text: string, kind?: string }>}
 */
export function extractCommentsFromFile(file, root = repoRoot, phpComments = {}) {
    const language = languageFor(file, root);
    if (language === 'php') {
        return phpComments[file] || phpComments[relative(root, file)] || [];
    }
    const source = readFileSync(file, 'utf8');
    if (language === 'css') return extractCssComments(source);
    if (language === 'html') return extractHtmlComments(source);
    if (language === 'yaml') return extractYamlComments(source);
    return extractJsComments(source, 0, false, language === 'jsx').comments;
}

/**
 * @param {string} [root]
 * @returns {{ counts: Record<string, number>, details: Record<string, Array<{ line: number, text: string }>>, suppressions: string[] }}
 */
export function scanRepositoryComments(root = repoRoot) {
    const files = listScanFiles(root);
    const phpFiles = files.filter((file) => file.endsWith('.php'));
    const phpComments = extractPhpComments(phpFiles);
    /** @type {Record<string, number>} */
    const counts = {};
    /** @type {Record<string, Array<{ line: number, text: string }>>} */
    const details = {};
    const suppressions = [];
    for (const file of files) {
        const rel = relative(root, file).replaceAll('\\', '/');
        const language = languageFor(file, root);
        const comments = extractCommentsFromFile(file, root, phpComments);
        const classified = classifyComments(rel, language, comments);
        suppressions.push(...classified.suppressions);
        if (classified.disallowed.length > 0) {
            counts[rel] = classified.disallowed.length;
            details[rel] = classified.disallowed;
        }
    }
    return { counts, details, suppressions };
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
 * @returns {string[]}
 */
export function repositoryCommentViolations(root = repoRoot, baseline = readCommentBaseline()) {
    const scan = scanRepositoryComments(root);
    return commentRatchetViolations(scan.counts, baseline, scan.details, scan.suppressions);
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

export { baselinePath, phpExtractor, repoRoot };
