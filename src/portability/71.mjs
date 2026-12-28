const MARKDOWN_EXTENSIONS = new Set(['.md', '.markdown']);
const PLAIN_TEXT_EXTENSIONS = new Set(['.txt', '.text']);

const MARKDOWN_MIMES = new Set(['text/markdown', 'text/x-markdown']);
const PLAIN_TEXT_MIMES = new Set(['text/plain']);

const SAFE_URL_PROTOCOLS = new Set(['http:', 'https:', 'mailto:']);
const EXPLICIT_SCHEME_RE = /^([a-z][a-z0-9+.-]*):/i;

/**
 * Validate whether a URL is safe to emit as a link target in documents/HTML.
 * Permits http:, https:, mailto:, and relative/hash paths; blocks javascript:, vbscript:, data:, etc.
 */
export function isSafeUrl(href) {
    if (typeof href !== 'string') {
        return false;
    }
    const trimmed = href.trim();
    if (trimmed.length === 0 || /[\u0000-\u001F\u007F]/.test(trimmed)) {
        return false;
    }
    if (trimmed.startsWith('\\') || /^[/\\]{2}/.test(trimmed)) {
        return false;
    }
    const schemeMatch = EXPLICIT_SCHEME_RE.exec(trimmed);
    if (!schemeMatch) {
        return true;
    }
    const protocol = `${schemeMatch[1].toLowerCase()}:`;
    if (!SAFE_URL_PROTOCOLS.has(protocol)) {
        return false;
    }
    if ((protocol === 'http:' || protocol === 'https:') && !/^https?:\/\/[^/\\]/i.test(trimmed)) {
        return false;
    }
    return true;
}

function getBaseName(fileName) {
    const normalized = fileName.replace(/\\/g, '/');
    const base = normalized.slice(normalized.lastIndexOf('/') + 1).trim();
    return base;
}

function splitFileName(fileName) {
    const base = getBaseName(fileName);
    const dotIndex = base.lastIndexOf('.');
    if (dotIndex <= 0) {
        return { stem: base, ext: '' };
    }
    return {
        stem: base.slice(0, dotIndex),
        ext: base.slice(dotIndex).toLowerCase(),
    };
}

function normalizeMimeType(mimeType) {
    if (typeof mimeType !== 'string') {
        return '';
    }
    return mimeType.split(';')[0].trim().toLowerCase();
}

function detectDocumentFormat(fileName, mimeType) {
    const { stem, ext } = splitFileName(fileName);
    const mime = normalizeMimeType(mimeType);

    if (ext) {
        if (MARKDOWN_EXTENSIONS.has(ext)) {
            if (mime && !MARKDOWN_MIMES.has(mime) && !PLAIN_TEXT_MIMES.has(mime)) {
                return { format: null, stem, error: `Unsupported file format ${ext}` };
            }
            return { format: 'markdown', stem, error: null };
        }
        if (PLAIN_TEXT_EXTENSIONS.has(ext)) {
            if (mime && !PLAIN_TEXT_MIMES.has(mime)) {
                return { format: null, stem, error: `Unsupported file format ${ext}` };
            }
            return { format: 'plain_text', stem, error: null };
        }
        return { format: null, stem, error: `Unsupported file format ${ext}` };
    }

    if (MARKDOWN_MIMES.has(mime)) {
        return { format: 'markdown', stem, error: null };
    }
    if (PLAIN_TEXT_MIMES.has(mime)) {
        return { format: 'plain_text', stem, error: null };
    }

    return {
        format: null,
        stem,
        error: `Unsupported file format ${mime || 'unknown'}`,
    };
}

function decodeTextContent(content) {
    let text;
    if (typeof content === 'string') {
        text = content;
    } else if (content instanceof Uint8Array || content instanceof ArrayBuffer) {
        try {
            const bytes = content instanceof Uint8Array ? content : new Uint8Array(content);
            text = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
        } catch {
            return { text: null, error: 'File is not valid UTF-8 encoded text' };
        }
    } else {
        return { text: null, error: 'File content must be UTF-8 text' };
    }

    if (text.includes('\0')) {
        return { text: null, error: 'Binary content is not supported for text import' };
    }

    if (text.startsWith('\uFEFF')) {
        text = text.slice(1);
    }

    return { text, error: null };
}

function pushTextRun(runs, text) {
    if (!text) {
        return;
    }
    const prev = runs[runs.length - 1];
    if (prev && Object.keys(prev).length === 1 && typeof prev.text === 'string') {
        prev.text += text;
    } else {
        runs.push({ text });
    }
}

/**
 * Parse inline Markdown formatting (bold, italic, inline code, links) into structured runs.
 */
export function parseInlineRuns(text) {
    const runs = [];
    let i = 0;

    while (i < text.length) {
        // Escaped punctuation (e.g., \*, \[)
        if (text[i] === '\\' && i + 1 < text.length && /[\\`*_{}[\]()#+\-.!]/.test(text[i + 1])) {
            pushTextRun(runs, text[i + 1]);
            i += 2;
            continue;
        }

        // Inline code: `code`
        if (text[i] === '`') {
            const end = text.indexOf('`', i + 1);
            if (end !== -1 && end > i + 1) {
                runs.push({ text: text.slice(i + 1, end), code: true });
                i = end + 1;
                continue;
            }
        }

        // Link: [label](href)
        if (text[i] === '[') {
            const closeBracket = text.indexOf(']', i + 1);
            if (closeBracket !== -1 && text[closeBracket + 1] === '(') {
                const closeParen = text.indexOf(')', closeBracket + 2);
                if (closeParen !== -1) {
                    const label = text.slice(i + 1, closeBracket);
                    const rawHref = text.slice(closeBracket + 2, closeParen).trim();
                    if (label.length > 0 && isSafeUrl(rawHref)) {
                        runs.push({ text: label, href: rawHref });
                        i = closeParen + 1;
                        continue;
                    }
                }
            }
        }

        // Bold + Italic: ***text*** or ___text___
        if (text.startsWith('***', i) || text.startsWith('___', i)) {
            const delim = text.slice(i, i + 3);
            const end = text.indexOf(delim, i + 3);
            if (end !== -1 && end > i + 3) {
                runs.push({ text: text.slice(i + 3, end), bold: true, italic: true });
                i = end + 3;
                continue;
            }
        }

        // Bold: **text** or __text__
        if (text.startsWith('**', i) || text.startsWith('__', i)) {
            const delim = text.slice(i, i + 2);
            const isUnderscore = delim[0] === '_';
            const precededByWord = i > 0 && /[a-zA-Z0-9]/.test(text[i - 1]);
            if (!isUnderscore || !precededByWord) {
                const end = text.indexOf(delim, i + 2);
                const followedByWord = end !== -1 && end + 2 < text.length && /[a-zA-Z0-9]/.test(text[end + 2]);
                if (end !== -1 && end > i + 2 && (!isUnderscore || !followedByWord)) {
                    runs.push({ text: text.slice(i + 2, end), bold: true });
                    i = end + 2;
                    continue;
                }
            }
        }

        // Italic: *text* or _text_
        if ((text[i] === '*' || text[i] === '_') && text[i + 1] !== text[i] && text[i + 1] !== ' ') {
            const delim = text[i];
            const isUnderscore = delim === '_';
            const precededByWord = i > 0 && /[a-zA-Z0-9]/.test(text[i - 1]);
            if (!isUnderscore || !precededByWord) {
                const end = text.indexOf(delim, i + 1);
                const followedByWord = end !== -1 && end + 1 < text.length && /[a-zA-Z0-9]/.test(text[end + 1]);
                if (end !== -1 && end > i + 1 && text[end - 1] !== ' ' && (!isUnderscore || !followedByWord)) {
                    runs.push({ text: text.slice(i + 1, end), italic: true });
                    i = end + 1;
                    continue;
                }
            }
        }

        pushTextRun(runs, text[i]);
        i += 1;
    }

    return runs;
}

function isHeadingLine(line) {
    return /^(#{1,6})\s+(.+?)\s*#*$/.exec(line);
}

function isUnorderedListLine(line) {
    return /^\s*[-*+]\s+(.+)$/.exec(line);
}

function isOrderedListLine(line) {
    return /^\s*\d+[.)]\s+(.+)$/.exec(line);
}

function isFenceLine(line) {
    return /^\s*(`{3,}|~{3,})\s*([^\s`~]*)\s*$/.exec(line);
}

function isQuoteLine(line) {
    return /^\s*>\s?(.*)$/.exec(line);
}

function parseMarkdownDocument(text, fallbackTitle) {
    const normalized = text.replace(/\r\n?/g, '\n');
    const lines = normalized.split('\n');
    const blocks = [];
    let title = fallbackTitle;
    let seenFirstBlock = false;
    let i = 0;

    while (i < lines.length) {
        const line = lines[i];

        if (line.trim().length === 0) {
            i += 1;
            continue;
        }

        // Fenced code block
        const fenceMatch = isFenceLine(line);
        if (fenceMatch) {
            seenFirstBlock = true;
            const fenceChar = fenceMatch[1][0];
            const fenceLen = fenceMatch[1].length;
            const language = fenceMatch[2] || '';
            const codeLines = [];
            i += 1;
            while (i < lines.length) {
                const closeMatch = /^\s*(`{3,}|~{3,})\s*$/.exec(lines[i]);
                if (closeMatch && closeMatch[1][0] === fenceChar && closeMatch[1].length >= fenceLen) {
                    i += 1;
                    break;
                }
                codeLines.push(lines[i]);
                i += 1;
            }
            blocks.push({ type: 'code', language, text: codeLines.join('\n') });
            continue;
        }

        // Heading
        const headingMatch = isHeadingLine(line);
        if (headingMatch) {
            const level = headingMatch[1].length;
            const headingText = headingMatch[2].trim();
            if (!seenFirstBlock && level === 1) {
                title = headingText;
                seenFirstBlock = true;
                i += 1;
                continue;
            }
            seenFirstBlock = true;
            blocks.push({ type: 'heading', level, text: headingText });
            i += 1;
            continue;
        }

        // Unordered list
        if (isUnorderedListLine(line)) {
            seenFirstBlock = true;
            const items = [];
            while (i < lines.length) {
                const match = isUnorderedListLine(lines[i]);
                if (!match) {
                    break;
                }
                items.push(parseInlineRuns(match[1].trim()));
                i += 1;
            }
            blocks.push({ type: 'list', ordered: false, items });
            continue;
        }

        // Ordered list
        if (isOrderedListLine(line)) {
            seenFirstBlock = true;
            const items = [];
            while (i < lines.length) {
                const match = isOrderedListLine(lines[i]);
                if (!match) {
                    break;
                }
                items.push(parseInlineRuns(match[1].trim()));
                i += 1;
            }
            blocks.push({ type: 'list', ordered: true, items });
            continue;
        }

        // Blockquote
        if (isQuoteLine(line)) {
            seenFirstBlock = true;
            const quoteLines = [];
            while (i < lines.length) {
                const match = isQuoteLine(lines[i]);
                if (!match) {
                    break;
                }
                quoteLines.push(match[1]);
                i += 1;
            }
            blocks.push({ type: 'quote', runs: parseInlineRuns(quoteLines.join(' ').trim()) });
            continue;
        }

        // Paragraph: gather consecutive lines until a blank line or another block opener.
        seenFirstBlock = true;
        const paraLines = [];
        while (
            i < lines.length &&
            lines[i].trim().length > 0 &&
            !isHeadingLine(lines[i]) &&
            !isUnorderedListLine(lines[i]) &&
            !isOrderedListLine(lines[i]) &&
            !isFenceLine(lines[i]) &&
            !isQuoteLine(lines[i])
        ) {
            paraLines.push(lines[i].trim());
            i += 1;
        }

        const paragraphText = paraLines.join(' ');
        if (paragraphText.length > 0) {
            blocks.push({ type: 'paragraph', runs: parseInlineRuns(paragraphText) });
        }
    }

    return { title, blocks };
}

function parsePlainTextDocument(text) {
    const normalized = text.replace(/\r\n?/g, '\n');
    const trimmedEdges = normalized.replace(/^(?:[ \t]*\n)+|(?:\n[ \t]*)+$/g, '');
    if (trimmedEdges.length === 0) {
        return [];
    }

    const paragraphs = trimmedEdges.split(/\n[ \t]*\n+/);
    const blocks = [];
    for (const paragraph of paragraphs) {
        if (paragraph.length > 0) {
            blocks.push({
                type: 'paragraph',
                runs: [{ text: paragraph }],
            });
        }
    }
    return blocks;
}

/**
 * Import a Markdown or plain-text file into editable document blocks.
 * Rejects unsupported file formats and invalid encodings without creating partial blocks.
 */
export function importDocumentFile(input) {
    const fail = (error) => ({
        title: null,
        format: null,
        editable: false,
        blocks: [],
        error,
    });

    if (!input || typeof input !== 'object') {
        return fail('Invalid document import payload');
    }

    const fileName = typeof input.fileName === 'string' ? input.fileName.trim() : '';
    if (!fileName) {
        return fail('File name is required');
    }

    const detected = detectDocumentFormat(fileName, input.mimeType);
    if (detected.error) {
        return fail(detected.error);
    }

    const decoded = decodeTextContent(input.content);
    if (decoded.error) {
        return fail(decoded.error);
    }

    const fallbackTitle = detected.stem || 'Untitled';

    if (detected.format === 'markdown') {
        const { title, blocks } = parseMarkdownDocument(decoded.text, fallbackTitle);
        return {
            title,
            format: 'markdown',
            editable: true,
            blocks,
            error: null,
        };
    }

    const blocks = parsePlainTextDocument(decoded.text);
    return {
        title: fallbackTitle,
        format: 'plain_text',
        editable: true,
        blocks,
        error: null,
    };
}
