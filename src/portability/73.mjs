import { slugifySegment } from './70.mjs';
import { isSafeUrl } from './71.mjs';

const SUPPORTED_FORMATS = new Set(['markdown', 'html']);

function escapeHtml(value) {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function canViewerAccess(resource, viewer) {
    if (!viewer) {
        return resource.visibility !== 'private' && !Array.isArray(resource.allowedRoles) && !Array.isArray(resource.allowedUserIds);
    }
    if (Array.isArray(resource.allowedRoles) || Array.isArray(resource.allowedUserIds)) {
        const hasRole = Array.isArray(resource.allowedRoles) && typeof viewer.role === 'string' && resource.allowedRoles.includes(viewer.role);
        const hasUser =
            Array.isArray(resource.allowedUserIds) &&
            typeof viewer.id === 'string' &&
            resource.allowedUserIds.includes(viewer.id);
        if (!hasRole && !hasUser) {
            return false;
        }
    }
    if (resource.visibility === 'private' && viewer.role === 'guest') {
        return false;
    }
    return true;
}

function deriveSafeFileBase(page) {
    if (typeof page.slug === 'string' && page.slug.trim().length > 0) {
        const lastSegment = page.slug.replace(/\\/g, '/').split('/').filter(Boolean).pop();
        const safe = slugifySegment(lastSegment, '');
        if (safe) {
            return safe;
        }
    }
    return slugifySegment(page.title, 'page');
}

function serializeRunsMarkdown(runs) {
    if (!Array.isArray(runs)) {
        return '';
    }
    return runs
        .map((run) => {
            if (!run || typeof run.text !== 'string') {
                return '';
            }
            let text = run.text;
            if (run.code) {
                text = `\`${text}\``;
            }
            if (run.bold && run.italic) {
                text = `***${text}***`;
            } else if (run.bold) {
                text = `**${text}**`;
            } else if (run.italic) {
                text = `*${text}*`;
            }
            if (run.href && isSafeUrl(run.href)) {
                text = `[${text}](${run.href.trim()})`;
            }
            return text;
        })
        .join('');
}

function serializeBlockMarkdown(block, viewer) {
    if (!block || typeof block !== 'object') {
        return null;
    }

    switch (block.type) {
        case 'heading': {
            const level = Math.min(6, Math.max(1, Number(block.level) || 2));
            return `${'#'.repeat(level)} ${block.text ?? ''}`;
        }
        case 'paragraph': {
            if (Array.isArray(block.runs)) {
                return serializeRunsMarkdown(block.runs);
            }
            return typeof block.text === 'string' ? block.text : '';
        }
        case 'list': {
            const items = Array.isArray(block.items) ? block.items : [];
            if (items.length === 0) {
                return null;
            }
            return items
                .map((item, idx) => {
                    const text = Array.isArray(item) ? serializeRunsMarkdown(item) : String(item ?? '');
                    return block.ordered ? `${idx + 1}. ${text}` : `- ${text}`;
                })
                .join('\n');
        }
        case 'attachment': {
            if (!canViewerAccess(block, viewer)) {
                return null;
            }
            const label = block.label || block.fileName || block.href || 'Attachment';
            if (typeof block.href === 'string' && isSafeUrl(block.href)) {
                return `[${label}](${block.href.trim()})`;
            }
            return label;
        }
        case 'code': {
            const lang = typeof block.language === 'string' ? block.language : '';
            return `\`\`\`${lang}\n${block.text ?? ''}\n\`\`\``;
        }
        case 'quote': {
            const content = Array.isArray(block.runs)
                ? serializeRunsMarkdown(block.runs)
                : String(block.text ?? '');
            return content
                .split('\n')
                .map((line) => `> ${line}`)
                .join('\n');
        }
        case 'section': {
            const parts = [];
            if (block.title) {
                parts.push(`## ${block.title}`);
            }
            if (Array.isArray(block.children)) {
                for (const child of block.children) {
                    const serialized = serializeBlockMarkdown(child, viewer);
                    if (serialized !== null) {
                        parts.push(serialized);
                    }
                }
            }
            return parts.length > 0 ? parts.join('\n\n') : null;
        }
        default:
            return null;
    }
}

function serializeRunsHtml(runs) {
    if (!Array.isArray(runs)) {
        return '';
    }
    return runs
        .map((run) => {
            if (!run || typeof run.text !== 'string') {
                return '';
            }
            let html = escapeHtml(run.text);
            if (run.code) {
                html = `<code>${html}</code>`;
            }
            if (run.italic) {
                html = `<em>${html}</em>`;
            }
            if (run.bold) {
                html = `<strong>${html}</strong>`;
            }
            if (run.href && isSafeUrl(run.href)) {
                html = `<a href="${escapeHtml(run.href.trim())}">${html}</a>`;
            }
            return html;
        })
        .join('');
}

function serializeBlockHtml(block, viewer) {
    if (!block || typeof block !== 'object') {
        return null;
    }

    switch (block.type) {
        case 'heading': {
            const level = Math.min(6, Math.max(1, Number(block.level) || 2));
            return `<h${level}>${escapeHtml(block.text ?? '')}</h${level}>`;
        }
        case 'paragraph': {
            const inner = Array.isArray(block.runs)
                ? serializeRunsHtml(block.runs)
                : escapeHtml(block.text ?? '');
            return `<p>${inner}</p>`;
        }
        case 'list': {
            const items = Array.isArray(block.items) ? block.items : [];
            if (items.length === 0) {
                return null;
            }
            const tag = block.ordered ? 'ol' : 'ul';
            const renderedItems = items
                .map((item) => {
                    const inner = Array.isArray(item) ? serializeRunsHtml(item) : escapeHtml(item ?? '');
                    return `<li>${inner}</li>`;
                })
                .join('');
            return `<${tag}>${renderedItems}</${tag}>`;
        }
        case 'attachment': {
            if (!canViewerAccess(block, viewer)) {
                return null;
            }
            const label = escapeHtml(block.label || block.fileName || block.href || 'Attachment');
            if (typeof block.href === 'string' && isSafeUrl(block.href)) {
                return `<p><a href="${escapeHtml(block.href.trim())}">${label}</a></p>`;
            }
            return `<p>${label}</p>`;
        }
        case 'code': {
            return `<pre><code>${escapeHtml(block.text ?? '')}</code></pre>`;
        }
        case 'quote': {
            const inner = Array.isArray(block.runs)
                ? serializeRunsHtml(block.runs)
                : escapeHtml(block.text ?? '');
            return `<blockquote><p>${inner}</p></blockquote>`;
        }
        case 'section': {
            const parts = [];
            if (block.title) {
                parts.push(`<h2>${escapeHtml(block.title)}</h2>`);
            }
            if (Array.isArray(block.children)) {
                for (const child of block.children) {
                    const serialized = serializeBlockHtml(child, viewer);
                    if (serialized !== null) {
                        parts.push(serialized);
                    }
                }
            }
            return parts.length > 0 ? `<section>${parts.join('')}</section>` : null;
        }
        default:
            return null;
    }
}

/**
 * Export a single page as downloadable Markdown or HTML.
 * Excludes unrelated pages, private comments/discussions, and unauthorized content.
 */
export function exportPage(input) {
    const fail = (error) => ({
        fileName: null,
        mimeType: null,
        content: null,
        error,
    });

    if (!input || typeof input !== 'object') {
        return fail('Invalid page export request');
    }

    const rawFormat = typeof input.format === 'string' ? input.format.trim() : '';
    const format = rawFormat.toLowerCase();
    if (!SUPPORTED_FORMATS.has(format)) {
        return fail(`Unsupported export format ${rawFormat || 'unknown'}`);
    }

    if (!Array.isArray(input.pages)) {
        return fail('Pages collection is missing or invalid');
    }

    const page = input.pages.find((candidate) => candidate && candidate.id === input.pageId);
    if (!page) {
        return fail(`Page ${input.pageId} not found`);
    }

    const viewer = input.viewer ?? input.actor ?? null;
    if (!canViewerAccess(page, viewer)) {
        return fail('Viewer is not allowed to export this page');
    }

    const title = typeof page.title === 'string' ? page.title : 'Untitled';
    const blocks = Array.isArray(page.blocks) ? page.blocks : [];
    const baseName = deriveSafeFileBase(page);

    if (format === 'markdown') {
        const sections = [`# ${title}`];
        for (const block of blocks) {
            const rendered = serializeBlockMarkdown(block, viewer);
            if (rendered !== null) {
                sections.push(rendered);
            }
        }
        return {
            fileName: `${baseName}.md`,
            mimeType: 'text/markdown; charset=utf-8',
            content: `${sections.join('\n\n')}\n`,
            error: null,
        };
    }

    const bodyLines = [`<h1>${escapeHtml(title)}</h1>`];
    for (const block of blocks) {
        const rendered = serializeBlockHtml(block, viewer);
        if (rendered !== null) {
            bodyLines.push(rendered);
        }
    }

    const escapedTitle = escapeHtml(title);
    const html = [
        '<!DOCTYPE html>',
        '<html lang="en">',
        `<head><meta charset="utf-8"><title>${escapedTitle}</title></head>`,
        '<body>',
        ...bodyLines,
        '</body>',
        '</html>',
    ].join('\n');

    return {
        fileName: `${baseName}.html`,
        mimeType: 'text/html; charset=utf-8',
        content: `${html}\n`,
        error: null,
    };
}
