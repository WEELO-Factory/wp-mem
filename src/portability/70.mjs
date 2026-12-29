const NOTION_ID_SUFFIX_RE = /^(.*?)\s+([0-9a-f]{32})$/i;
const NOTION_CSV_ID_SUFFIX_RE = /^(.*?)\s+([0-9a-f]{32})(_all)?$/i;
const EXTERNAL_URL_RE = /^(?:[a-z][a-z0-9+.-]*:|\/\/|#)/i;

const DEFAULT_MAX_ENTRY_BYTES = 50 * 1024 * 1024;
const DEFAULT_MAX_TOTAL_BYTES = 250 * 1024 * 1024;
const DEFAULT_MAX_ENTRIES = 10000;

const SUPPORTED_ASSET_EXTENSIONS = new Set([
    '.png',
    '.jpg',
    '.jpeg',
    '.gif',
    '.webp',
    '.avif',
    '.bmp',
    '.ico',
    '.tif',
    '.tiff',
    '.pdf',
    '.txt',
    '.rtf',
    '.doc',
    '.docx',
    '.xls',
    '.xlsx',
    '.ppt',
    '.pptx',
    '.odt',
    '.ods',
    '.odp',
    '.epub',
    '.mp3',
    '.wav',
    '.ogg',
    '.m4a',
    '.mp4',
    '.webm',
    '.mov',
    '.json',
]);

const BLOCKED_ASSET_MIME_TYPES = new Set([
    'application/x-msdownload',
    'application/x-executable',
    'application/x-sh',
    'application/x-csh',
    'application/x-bat',
    'text/javascript',
    'application/javascript',
]);

const utf8Encoder = new TextEncoder();

/**
 * Convert a title or path segment into a URL-safe lowercase ASCII slug.
 */
export function slugifySegment(value, fallback = 'untitled') {
    if (typeof value !== 'string') {
        return fallback;
    }

    const normalized = value
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');

    return normalized || fallback;
}

/**
 * Parse RFC 4180 CSV text into rows of string cells.
 * Preserves quoted commas, escaped quotes (""), embedded line breaks, and empty cells.
 * Returns { rows, error } so callers can detect malformed quoting without silent data corruption.
 */
export function parseCsvRows(input) {
    if (typeof input !== 'string') {
        return { rows: [], error: 'CSV content must be a string' };
    }

    const text = input.startsWith('\uFEFF') ? input.slice(1) : input;
    if (text.length === 0) {
        return { rows: [], error: null };
    }

    const rows = [];
    let currentRow = [];
    let currentField = '';
    let inQuotes = false;
    let fieldStarted = false;
    let afterClosingQuote = false;

    for (let i = 0; i < text.length; i += 1) {
        const ch = text[i];

        if (inQuotes) {
            if (ch === '"') {
                if (text[i + 1] === '"') {
                    currentField += '"';
                    i += 1;
                } else {
                    inQuotes = false;
                    afterClosingQuote = true;
                }
            } else {
                currentField += ch;
            }
            continue;
        }

        if (afterClosingQuote) {
            if (ch === ',') {
                currentRow.push(currentField);
                currentField = '';
                fieldStarted = false;
                afterClosingQuote = false;
            } else if (ch === '\r' || ch === '\n') {
                if (ch === '\r' && text[i + 1] === '\n') {
                    i += 1;
                }
                currentRow.push(currentField);
                rows.push(currentRow);
                currentRow = [];
                currentField = '';
                fieldStarted = false;
                afterClosingQuote = false;
            } else {
                return {
                    rows: [],
                    error: `Unexpected character after closing quote on row ${rows.length + 1}`,
                };
            }
            continue;
        }

        if (ch === '"' && !fieldStarted) {
            inQuotes = true;
            fieldStarted = true;
        } else if (ch === ',') {
            currentRow.push(currentField);
            currentField = '';
            fieldStarted = false;
        } else if (ch === '\r' || ch === '\n') {
            if (ch === '\r' && text[i + 1] === '\n') {
                i += 1;
            }
            currentRow.push(currentField);
            rows.push(currentRow);
            currentRow = [];
            currentField = '';
            fieldStarted = false;
        } else {
            currentField += ch;
            fieldStarted = true;
        }
    }

    if (inQuotes) {
        return {
            rows: [],
            error: `Unclosed quoted field on row ${rows.length + 1}`,
        };
    }

    if (fieldStarted || currentRow.length > 0) {
        currentRow.push(currentField);
        rows.push(currentRow);
    }

    return { rows, error: null };
}

function getExtension(fileName) {
    const base = fileName.slice(fileName.lastIndexOf('/') + 1);
    const dotIndex = base.lastIndexOf('.');
    if (dotIndex <= 0) {
        return '';
    }
    return base.slice(dotIndex).toLowerCase();
}

function stripExtension(fileName) {
    const dotIndex = fileName.lastIndexOf('.');
    if (dotIndex <= 0) {
        return fileName;
    }
    return fileName.slice(0, dotIndex);
}

function parseNotionName(rawName, allowAllSuffix = false) {
    const trimmed = rawName.trim();
    const match = (allowAllSuffix ? NOTION_CSV_ID_SUFFIX_RE : NOTION_ID_SUFFIX_RE).exec(trimmed);
    if (match && match[1].trim().length > 0) {
        return {
            title: match[1].trim(),
            notionId: match[2].toLowerCase(),
            isAll: Boolean(allowAllSuffix && match[3]),
            stemWithoutAll: `${match[1].trim()} ${match[2]}`,
        };
    }
    return {
        title: trimmed || 'Untitled',
        notionId: null,
        isAll: false,
        stemWithoutAll: trimmed || 'Untitled',
    };
}

function normalizeMatchTitle(value) {
    return String(value ?? '')
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase();
}

function extractLeadingHeadingTitle(markdown, fallback) {
    const lines = String(markdown ?? '').split(/\r\n|\r|\n/);
    for (const line of lines) {
        const trimmed = line.trim();
        if (!trimmed) continue;
        const m = /^#\s+(.+?)\s*#*$/.exec(trimmed);
        if (m && m[1].trim()) {
            return m[1].trim();
        }
        break;
    }
    return fallback;
}

function validateArchivePath(rawPath) {
    if (typeof rawPath !== 'string' || rawPath.trim().length === 0) {
        return { ok: false, reason: 'Archive entry path is empty' };
    }
    // biome-ignore lint/suspicious/noControlCharactersInRegex: reject ASCII controls in archive entry paths
    if (/[\0\r\n]/.test(rawPath) || /[\u0000-\u001F\u007F]/.test(rawPath)) {
        return { ok: false, reason: 'Archive entry path contains control characters' };
    }
    const normalized = rawPath.replace(/\\/g, '/');
    if (normalized.startsWith('/') || /^[a-zA-Z]:/.test(normalized)) {
        return { ok: false, reason: 'Absolute archive entry paths are not allowed' };
    }
    const segments = normalized.split('/');
    for (const segment of segments) {
        if (segment.length === 0 || segment === '.' || segment === '..') {
            return { ok: false, reason: 'Archive entry path contains unsafe traversal segment' };
        }
    }
    return { ok: true, normalized, segments };
}

function sanitizeAssetFileName(rawName) {
    // biome-ignore lint/suspicious/noControlCharactersInRegex: strip ASCII controls from asset file names
    const cleaned = rawName.replace(/[\\/\u0000-\u001F\u007F]/g, '').trim();
    if (!cleaned || cleaned === '.' || cleaned === '..') {
        return 'attachment';
    }
    return cleaned;
}

function computeEntrySizeBytes(entry) {
    if (entry.sizeBytes !== undefined && entry.sizeBytes !== null) {
        if (typeof entry.sizeBytes !== 'number' || !Number.isFinite(entry.sizeBytes) || entry.sizeBytes < 0) {
            return null;
        }
        return entry.sizeBytes;
    }
    if (typeof entry.content === 'string') {
        return utf8Encoder.encode(entry.content).byteLength;
    }
    if (entry.content instanceof Uint8Array) {
        return entry.content.byteLength;
    }
    return 0;
}

function inferEntryKind(entry, ext) {
    if (entry.type === 'markdown' || (!entry.type && (ext === '.md' || ext === '.markdown'))) {
        return 'markdown';
    }
    if (entry.type === 'csv' || (!entry.type && ext === '.csv')) {
        return 'csv';
    }
    if (entry.type === 'asset') {
        return 'asset';
    }
    return 'unknown';
}

function isSupportedAsset(ext, mimeType) {
    if (!ext || !SUPPORTED_ASSET_EXTENSIONS.has(ext)) {
        return false;
    }
    if (typeof mimeType === 'string' && BLOCKED_ASSET_MIME_TYPES.has(mimeType.toLowerCase())) {
        return false;
    }
    return true;
}

function allocateUniqueSlug(parentSlug, baseSegment, usedSlugs) {
    const prefix = parentSlug ? `${parentSlug}/` : '';
    let candidate = `${prefix}${baseSegment}`;
    if (!usedSlugs.has(candidate)) {
        usedSlugs.add(candidate);
        return candidate;
    }
    let counter = 2;
    while (usedSlugs.has(`${prefix}${baseSegment}-${counter}`)) {
        counter += 1;
    }
    candidate = `${prefix}${baseSegment}-${counter}`;
    usedSlugs.add(candidate);
    return candidate;
}

function allocateUniqueAssetPath(dirPrefix, fileName, usedAssetPaths) {
    const ext = getExtension(fileName);
    const stem = stripExtension(fileName);
    let candidate = `${dirPrefix}/${fileName}`;
    if (!usedAssetPaths.has(candidate)) {
        usedAssetPaths.add(candidate);
        return candidate;
    }
    let counter = 2;
    while (usedAssetPaths.has(`${dirPrefix}/${stem}-${counter}${ext}`)) {
        counter += 1;
    }
    candidate = `${dirPrefix}/${stem}-${counter}${ext}`;
    usedAssetPaths.add(candidate);
    return candidate;
}

function resolveRelativeArchivePath(sourceDirSegments, relativeTarget) {
    let decoded;
    try {
        decoded = decodeURIComponent(relativeTarget);
    } catch {
        return null;
    }
    const normalized = decoded.replace(/\\/g, '/');
    if (normalized.startsWith('/')) {
        return null;
    }
    const stack = [...sourceDirSegments];
    for (const part of normalized.split('/')) {
        if (!part || part === '.') {
            continue;
        }
        if (part === '..') {
            if (stack.length === 0) {
                return null;
            }
            stack.pop();
        } else {
            stack.push(part);
        }
    }
    return stack.join('/');
}

function splitTargetAndSuffix(rawTarget) {
    let splitIdx = rawTarget.length;
    const hashIdx = rawTarget.indexOf('#');
    const queryIdx = rawTarget.indexOf('?');
    if (hashIdx !== -1 && hashIdx < splitIdx) {
        splitIdx = hashIdx;
    }
    if (queryIdx !== -1 && queryIdx < splitIdx) {
        splitIdx = queryIdx;
    }
    return {
        pathPart: rawTarget.slice(0, splitIdx),
        suffix: rawTarget.slice(splitIdx),
    };
}

function isPageLikeReference(isImage, pathPart) {
    if (isImage) {
        return false;
    }
    const ext = getExtension(pathPart);
    return ext === '.md' || ext === '.markdown' || ext === '';
}

function rewriteMarkdownSegment(segment, sourcePath, sourceDirSegments, maps, entryWarnings) {
    const linkPattern = /(!?)\[([^\]]*)\]\(([^)\s]+(?:\s+[^)]*)?)\)/g;
    return segment.replace(linkPattern, (fullMatch, bang, label, inner) => {
        const trimmedInner = inner.trim();
        let rawTarget = trimmedInner;
        let titleSuffix = '';

        if (trimmedInner.startsWith('<')) {
            const closeIdx = trimmedInner.indexOf('>');
            if (closeIdx !== -1) {
                rawTarget = trimmedInner.slice(1, closeIdx);
                titleSuffix = trimmedInner.slice(closeIdx + 1);
            }
        } else {
            const spaceMatch = /\s+/.exec(trimmedInner);
            if (spaceMatch) {
                rawTarget = trimmedInner.slice(0, spaceMatch.index);
                titleSuffix = trimmedInner.slice(spaceMatch.index);
            }
        }

        if (!rawTarget || EXTERNAL_URL_RE.test(rawTarget)) {
            return fullMatch;
        }

        const isImage = bang === '!';
        const { pathPart, suffix } = splitTargetAndSuffix(rawTarget);
        const resolvedPath = resolveRelativeArchivePath(sourceDirSegments, pathPart);

        if (resolvedPath) {
            const pageTarget = maps.pageByPath.get(resolvedPath);
            if (pageTarget) {
                return `${bang}[${label}](/pages/${pageTarget.slug}${suffix}${titleSuffix})`;
            }

            const assetTarget = maps.assetByPath.get(resolvedPath);
            if (assetTarget) {
                return `${bang}[${label}](${assetTarget.path}${suffix}${titleSuffix})`;
            }

            const dbTarget = maps.databaseByPath.get(resolvedPath);
            if (dbTarget) {
                return `${bang}[${label}](/databases/${dbTarget.slug}${suffix}${titleSuffix})`;
            }
        }

        // Fallback lookup by Notion 32-hex ID if the path differed slightly.
        let decodedPath = pathPart;
        try {
            decodedPath = decodeURIComponent(pathPart);
        } catch {
            // Keep raw pathPart for ID check failure.
        }
        const targetBase = stripExtension(decodedPath.slice(decodedPath.lastIndexOf('/') + 1));
        const { notionId } = parseNotionName(targetBase);
        if (notionId) {
            const pageById = maps.pageByNotionId.get(notionId);
            if (pageById && isPageLikeReference(isImage, decodedPath)) {
                return `${bang}[${label}](/pages/${pageById.slug}${suffix}${titleSuffix})`;
            }
            const dbById = maps.databaseByNotionId.get(notionId);
            if (dbById && getExtension(decodedPath) === '.csv') {
                return `${bang}[${label}](/databases/${dbById.slug}${suffix}${titleSuffix})`;
            }
        }

        if (isPageLikeReference(isImage, decodedPath)) {
            entryWarnings.push({
                code: 'unresolved_link',
                sourcePath,
                reference: rawTarget,
                reason: 'Target page not found in archive',
            });
        } else {
            entryWarnings.push({
                code: 'unresolved_asset',
                sourcePath,
                reference: rawTarget,
                reason: 'Referenced attachment not found in archive',
            });
        }

        return fullMatch;
    });
}

function rewriteMarkdownLineOutsideInlineCode(line, sourcePath, sourceDirSegments, maps, entryWarnings) {
    const parts = line.split(/(`+[^`]*`+)/g);
    return parts
        .map((part, idx) =>
            idx % 2 === 1
                ? part
                : rewriteMarkdownSegment(part, sourcePath, sourceDirSegments, maps, entryWarnings),
        )
        .join('');
}

function rewriteMarkdownLinks(content, sourcePath, sourceDirSegments, maps, entryWarnings) {
    const lines = content.split('\n');
    let inFence = false;
    let fenceChar = '';
    let fenceLen = 0;

    const outLines = lines.map((line) => {
        const fenceMatch = /^\s*(`{3,}|~{3,})/.exec(line);
        if (fenceMatch) {
            const marker = fenceMatch[1];
            if (!inFence) {
                inFence = true;
                fenceChar = marker[0];
                fenceLen = marker.length;
                return line;
            }
            if (marker[0] === fenceChar && marker.length >= fenceLen) {
                inFence = false;
                fenceChar = '';
                fenceLen = 0;
                return line;
            }
        }
        if (inFence) {
            return line;
        }

        return rewriteMarkdownLineOutsideInlineCode(
            line,
            sourcePath,
            sourceDirSegments,
            maps,
            entryWarnings,
        );
    });

    return outLines.join('\n');
}

/**
 * Import a Notion ZIP export (pre-read archive entry manifest) into structured pages,
 * databases, assets, and detailed warnings.
 */
export function importNotionZip(input) {
    if (!input || typeof input !== 'object' || !Array.isArray(input.entries)) {
        return {
            pages: [],
            databases: [],
            assets: [],
            warnings: [
                {
                    code: 'invalid_archive',
                    sourcePath: String(input?.archiveName ?? ''),
                    reference: null,
                    reason: 'Archive entries list is missing or invalid',
                },
            ],
        };
    }

    const maxEntryBytes =
        typeof input.maxEntryBytes === 'number' && input.maxEntryBytes > 0
            ? input.maxEntryBytes
            : DEFAULT_MAX_ENTRY_BYTES;
    const maxTotalBytes =
        typeof input.maxTotalBytes === 'number' && input.maxTotalBytes > 0
            ? input.maxTotalBytes
            : DEFAULT_MAX_TOTAL_BYTES;
    const maxEntries =
        typeof input.maxEntries === 'number' && input.maxEntries > 0 ? input.maxEntries : DEFAULT_MAX_ENTRIES;

    const entries = input.entries;
    const warningsByEntry = entries.map(() => []);
    const validatedEntries = [];
    let totalBytes = 0;

    // Pass 1: Validate archive paths, limits, and classify entries.
    for (let i = 0; i < entries.length; i += 1) {
        const entry = entries[i];
        const rawPath = entry && typeof entry === 'object' ? entry.path : '';

        if (i >= maxEntries) {
            warningsByEntry[i].push({
                code: 'entry_limit_exceeded',
                sourcePath: String(rawPath ?? ''),
                reference: null,
                reason: `Archive exceeds maximum entry count of ${maxEntries}`,
            });
            continue;
        }

        if (!entry || typeof entry !== 'object') {
            warningsByEntry[i].push({
                code: 'invalid_entry',
                sourcePath: '',
                reference: null,
                reason: 'Archive entry must be an object',
            });
            continue;
        }

        const pathCheck = validateArchivePath(entry.path);
        if (!pathCheck.ok) {
            warningsByEntry[i].push({
                code: 'unsafe_path',
                sourcePath: String(entry.path ?? ''),
                reference: null,
                reason: pathCheck.reason,
            });
            continue;
        }

        const sizeBytes = computeEntrySizeBytes(entry);
        if (sizeBytes === null) {
            warningsByEntry[i].push({
                code: 'invalid_size',
                sourcePath: pathCheck.normalized,
                reference: null,
                reason: 'Archive entry has an invalid byte size',
            });
            continue;
        }

        if (sizeBytes > maxEntryBytes || totalBytes + sizeBytes > maxTotalBytes) {
            warningsByEntry[i].push({
                code: 'size_limit_exceeded',
                sourcePath: pathCheck.normalized,
                reference: null,
                reason: 'Archive entry exceeds allowed size limits',
            });
            continue;
        }
        totalBytes += sizeBytes;

        const fileName = pathCheck.segments[pathCheck.segments.length - 1];
        const ext = getExtension(fileName);
        const kind = inferEntryKind(entry, ext);

        if (kind === 'asset' && !isSupportedAsset(ext, entry.mimeType)) {
            warningsByEntry[i].push({
                code: 'unsupported_file',
                sourcePath: pathCheck.normalized,
                reference: null,
                reason: ext ? `Unsupported file type ${ext}` : 'Unsupported file type',
            });
            continue;
        }

        if (kind === 'unknown') {
            warningsByEntry[i].push({
                code: 'unsupported_file',
                sourcePath: pathCheck.normalized,
                reference: null,
                reason: ext ? `Unsupported file type ${ext}` : 'Unsupported file type',
            });
            continue;
        }

        validatedEntries.push({
            index: i,
            entry,
            kind,
            normalizedPath: pathCheck.normalized,
            segments: pathCheck.segments,
            dirSegments: pathCheck.segments.slice(0, -1),
            fileName,
            ext,
            sizeBytes,
        });
    }

    // Pass 2: Build hierarchy & unique slugs, shallowest depth first so parent folders always exist.
    const usedPageAndDbSlugs = new Set();
    const usedFolderSlugs = new Set();
    const usedAssetPaths = new Set();
    const folderPathToSlug = new Map();
    const folderPathToPageSlug = new Map();

    const pageByPath = new Map();
    const pageByNotionId = new Map();
    const databaseByPath = new Map();
    const databaseByNotionId = new Map();
    const assetByPath = new Map();

    const pageRecords = new Map();
    const databaseRecords = new Map();
    const assetRecords = new Map();

    function resolveParentDirSlug(dirSegments) {
        if (dirSegments.length === 0) {
            return { folderSlug: null, ownerPageSlug: null };
        }
        const dirKey = dirSegments.join('/');
        if (folderPathToSlug.has(dirKey)) {
            return {
                folderSlug: folderPathToSlug.get(dirKey),
                ownerPageSlug: folderPathToPageSlug.get(dirKey) ?? null,
            };
        }

        const parentInfo = resolveParentDirSlug(dirSegments.slice(0, -1));
        const rawDirName = dirSegments[dirSegments.length - 1];
        const { title } = parseNotionName(rawDirName);
        const folderSlug = allocateUniqueSlug(parentInfo.folderSlug, slugifySegment(title), usedFolderSlugs);
        folderPathToSlug.set(dirKey, folderSlug);
        folderPathToPageSlug.set(dirKey, parentInfo.ownerPageSlug);
        return { folderSlug, ownerPageSlug: parentInfo.ownerPageSlug };
    }

    // Pre-parse and deduplicate Notion CSV databases (`.csv` + `_all.csv` pairs) so
    // database row Markdown companions inside `<Database>/` are not duplicated as pages.
    const sortedCsv = validatedEntries
        .filter((item) => item.kind === 'csv')
        .sort((a, b) => a.segments.length - b.segments.length || a.index - b.index);

    const parsedCsvEntries = [];
    const csvPairIndex = new Map();
    for (const item of sortedCsv) {
        const stem = stripExtension(item.fileName);
        const { title, notionId, isAll, stemWithoutAll } = parseNotionName(stem, true);
        const parsed = parseCsvRows(typeof item.entry.content === 'string' ? item.entry.content : '');

        if (parsed.error || parsed.rows.length === 0) {
            warningsByEntry[item.index].push({
                code: 'invalid_csv',
                sourcePath: item.normalizedPath,
                reference: null,
                reason: parsed.error || 'CSV database has no header row',
            });
            continue;
        }

        const dirKey = item.dirSegments.join('/');
        const exactFolderKey = [...item.dirSegments, stemWithoutAll].join('/');
        const strippedFolderKey = notionId ? [...item.dirSegments, title].join('/') : exactFolderKey;
        const entryInfo = {
            item,
            title,
            notionId,
            isAll,
            exactFolderKey,
            strippedFolderKey,
            aliasPaths: [item.normalizedPath],
            columns: parsed.rows[0],
            rows: parsed.rows.slice(1),
        };

        if (notionId) {
            const pairKey = `${dirKey}\0${notionId}`;
            if (csvPairIndex.has(pairKey)) {
                const existingIdx = csvPairIndex.get(pairKey);
                const existing = parsedCsvEntries[existingIdx];
                if (existing.isAll !== isAll) {
                    const viewEntry = existing.isAll ? entryInfo : existing;
                    const allEntry = existing.isAll ? existing : entryInfo;
                    const useAll =
                        allEntry.rows.length > viewEntry.rows.length ||
                        (allEntry.rows.length === viewEntry.rows.length &&
                            allEntry.columns.length > viewEntry.columns.length);
                    const dataSource = useAll ? allEntry : viewEntry;
                    parsedCsvEntries[existingIdx] = {
                        ...viewEntry,
                        columns: dataSource.columns,
                        rows: dataSource.rows,
                        aliasPaths: Array.from(new Set([...existing.aliasPaths, ...entryInfo.aliasPaths])),
                    };
                    continue;
                }
            } else {
                csvPairIndex.set(pairKey, parsedCsvEntries.length);
            }
        }

        parsedCsvEntries.push(entryInfo);
    }

    const sortedMarkdown = validatedEntries
        .filter((item) => item.kind === 'markdown')
        .sort((a, b) => a.segments.length - b.segments.length || a.index - b.index);

    const exactPageFolders = new Set();
    const strippedPageFolderCounts = new Map();
    for (const item of sortedMarkdown) {
        const stem = stripExtension(item.fileName);
        const { title, notionId } = parseNotionName(stem);
        const exactKey = [...item.dirSegments, stem].join('/');
        const strippedKey = notionId ? [...item.dirSegments, title].join('/') : exactKey;
        exactPageFolders.add(exactKey);
        strippedPageFolderCounts.set(strippedKey, (strippedPageFolderCounts.get(strippedKey) ?? 0) + 1);
    }

    const exactDbFolders = new Map();
    const strippedDbFolders = new Map();
    for (let dbIdx = 0; dbIdx < parsedCsvEntries.length; dbIdx += 1) {
        const db = parsedCsvEntries[dbIdx];
        const exactKeys = new Set([db.exactFolderKey]);
        for (const aliasPath of db.aliasPaths) {
            const aliasFolder = stripExtension(aliasPath);
            if (aliasFolder) exactKeys.add(aliasFolder);
        }
        for (const key of exactKeys) {
            if (!exactDbFolders.has(key)) exactDbFolders.set(key, []);
            exactDbFolders.get(key).push(dbIdx);
        }
        if (!strippedDbFolders.has(db.strippedFolderKey)) strippedDbFolders.set(db.strippedFolderKey, []);
        strippedDbFolders.get(db.strippedFolderKey).push(dbIdx);
    }

    const consumedDbRows = new Map();
    const standaloneMarkdown = [];
    for (const item of sortedMarkdown) {
        const dirKey = item.dirSegments.join('/');
        const stem = stripExtension(item.fileName);
        const { title } = parseNotionName(stem);
        const mdTitle = extractLeadingHeadingTitle(item.entry.content, title);
        const mdTitleNorm = normalizeMatchTitle(mdTitle);
        const stemTitleNorm = normalizeMatchTitle(title);

        let candidateDbs = [];
        let isExactDbDir = false;
        if (dirKey && exactDbFolders.has(dirKey)) {
            candidateDbs = exactDbFolders.get(dirKey);
            isExactDbDir = true;
        } else if (dirKey && strippedDbFolders.has(dirKey) && !exactPageFolders.has(dirKey) && !strippedPageFolderCounts.has(dirKey)) {
            candidateDbs = strippedDbFolders.get(dirKey);
        }

        let matchedDbRow = false;
        for (const dbIdx of candidateDbs) {
            const db = parsedCsvEntries[dbIdx];
            if (!consumedDbRows.has(dbIdx)) consumedDbRows.set(dbIdx, new Set());
            const used = consumedDbRows.get(dbIdx);
            const rowIdx = db.rows.findIndex((row, idx) => {
                if (used.has(idx)) return false;
                const cellNorm = normalizeMatchTitle(row[0] ?? '');
                if (!cellNorm) return mdTitleNorm === 'untitled' || stemTitleNorm === 'untitled';
                return cellNorm === mdTitleNorm || cellNorm === stemTitleNorm;
            });
            if (rowIdx !== -1) {
                used.add(rowIdx);
                matchedDbRow = true;
                break;
            }
            if (isExactDbDir) {
                matchedDbRow = true;
                break;
            }
        }

        if (!matchedDbRow) {
            standaloneMarkdown.push(item);
        }
    }

    const standaloneStrippedCounts = new Map();
    for (const item of standaloneMarkdown) {
        const stem = stripExtension(item.fileName);
        const { title, notionId } = parseNotionName(stem);
        if (notionId) {
            const strippedKey = [...item.dirSegments, title].join('/');
            standaloneStrippedCounts.set(strippedKey, (standaloneStrippedCounts.get(strippedKey) ?? 0) + 1);
        }
    }

    for (const item of standaloneMarkdown) {
        const { folderSlug: parentSlug } = resolveParentDirSlug(item.dirSegments);
        const stem = stripExtension(item.fileName);
        const { title, notionId } = parseNotionName(stem);
        const slug = allocateUniqueSlug(parentSlug, slugifySegment(title), usedPageAndDbSlugs);
        usedFolderSlugs.add(slug);

        // Register both exact and unambiguous stripped Notion companion folders.
        const companionDirKey = [...item.dirSegments, stem].join('/');
        folderPathToSlug.set(companionDirKey, slug);
        folderPathToPageSlug.set(companionDirKey, slug);
        if (notionId) {
            const strippedDirKey = [...item.dirSegments, title].join('/');
            if (standaloneStrippedCounts.get(strippedDirKey) === 1 && !folderPathToSlug.has(strippedDirKey)) {
                folderPathToSlug.set(strippedDirKey, slug);
                folderPathToPageSlug.set(strippedDirKey, slug);
            }
        }

        const pageObj = {
            slug,
            title,
            parentSlug,
            content: typeof item.entry.content === 'string' ? item.entry.content : '',
        };

        pageByPath.set(item.normalizedPath, pageObj);
        if (notionId && !pageByNotionId.has(notionId)) {
            pageByNotionId.set(notionId, pageObj);
        }
        pageRecords.set(item.index, { item, pageObj });
    }

    for (const dbInfo of parsedCsvEntries) {
        const { item, title, notionId, columns, rows, aliasPaths } = dbInfo;
        const { folderSlug: parentSlug } = resolveParentDirSlug(item.dirSegments);
        const slug = allocateUniqueSlug(parentSlug, slugifySegment(title), usedPageAndDbSlugs);
        const records = rows.map((row) => {
            const record = {};
            for (let colIdx = 0; colIdx < columns.length; colIdx += 1) {
                record[columns[colIdx]] = row[colIdx] ?? '';
            }
            return record;
        });

        const dbObj = {
            slug,
            title,
            parentSlug,
            columns,
            records,
        };

        for (const aliasPath of aliasPaths) {
            databaseByPath.set(aliasPath, dbObj);
        }
        if (notionId && !databaseByNotionId.has(notionId)) {
            databaseByNotionId.set(notionId, dbObj);
        }
        databaseRecords.set(item.index, dbObj);
    }

    const sortedAssets = validatedEntries
        .filter((item) => item.kind === 'asset')
        .sort((a, b) => a.segments.length - b.segments.length || a.index - b.index);

    for (const item of sortedAssets) {
        const { folderSlug, ownerPageSlug } = resolveParentDirSlug(item.dirSegments);
        const safeFileName = sanitizeAssetFileName(item.fileName);
        const dirPrefix = folderSlug ? `/assets/${folderSlug}` : '/assets';
        const assetPath = allocateUniqueAssetPath(dirPrefix, safeFileName, usedAssetPaths);

        const assetObj = {
            path: assetPath,
            fileName: safeFileName,
            mimeType: typeof item.entry.mimeType === 'string' ? item.entry.mimeType : 'application/octet-stream',
            sizeBytes: item.sizeBytes,
            ownerSlug: ownerPageSlug,
        };

        assetByPath.set(item.normalizedPath, assetObj);
        assetRecords.set(item.index, assetObj);
    }

    // Pass 3: Rewrite local links in Markdown pages using the complete archive maps.
    const maps = {
        pageByPath,
        pageByNotionId,
        databaseByPath,
        databaseByNotionId,
        assetByPath,
    };

    for (const { item, pageObj } of pageRecords.values()) {
        pageObj.content = rewriteMarkdownLinks(
            pageObj.content,
            item.normalizedPath,
            item.dirSegments,
            maps,
            warningsByEntry[item.index],
        );
    }

    // Collect outputs in deterministic archive entry order.
    const pages = [];
    const databases = [];
    const assets = [];
    const warnings = [];

    for (let i = 0; i < entries.length; i += 1) {
        if (pageRecords.has(i)) {
            pages.push(pageRecords.get(i).pageObj);
        }
        if (databaseRecords.has(i)) {
            databases.push(databaseRecords.get(i));
        }
        if (assetRecords.has(i)) {
            assets.push(assetRecords.get(i));
        }
        if (warningsByEntry[i].length > 0) {
            warnings.push(...warningsByEntry[i]);
        }
    }

    return {
        pages,
        databases,
        assets,
        warnings,
    };
}
