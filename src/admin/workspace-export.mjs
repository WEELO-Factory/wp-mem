/**
 * Portable complete workspace offline archive export helpers (#361).
 *
 * Pure exports are Node-safe (no top-level DOM/window reads).
 */

import { formatByteSize } from './transfer.mjs';

/**
 * Summarize a workspace export REST payload for UI presentation.
 *
 * Explicitly flags any archive where complete !== true, status !== 'complete',
 * missingFiles is non-empty, or limits.truncated is true so an incomplete archive
 * can never be mistaken for a complete one.
 *
 * @param {Record<string, any> | null | undefined} result
 */
export function summarizeExportResult(result) {
	if (!result || typeof result !== 'object') {
		return null;
	}

	const counts = result.counts && typeof result.counts === 'object' ? result.counts : {};
	const pages = Math.max(0, Number(counts.pages) || 0);
	const posts = Math.max(0, Number(counts.posts) || 0);
	const databases = Math.max(0, Number(counts.databases) || 0);
	const records = Math.max(0, Number(counts.records) || 0);
	const attachments = Math.max(0, Number(counts.attachments) || 0);
	const missingFiles = Array.isArray(result.missingFiles) ? result.missingFiles : [];
	const warnings = Array.isArray(result.warnings) ? result.warnings : [];
	const limits = result.limits && typeof result.limits === 'object' ? result.limits : {};
	const limitsReached = Array.isArray(limits.reached) ? limits.reached : [];

	const complete =
		result.complete === true &&
		result.status === 'complete' &&
		missingFiles.length === 0 &&
		limits.truncated !== true &&
		limitsReached.length === 0;

	const parts = [
		`${pages} ${pages === 1 ? 'page' : 'pages'}`,
		...(posts > 0 ? [`${posts} ${posts === 1 ? 'post' : 'posts'}`] : []),
		`${databases} ${databases === 1 ? 'database' : 'databases'}`,
		`${records} ${records === 1 ? 'record' : 'records'}`,
		`${attachments} ${attachments === 1 ? 'attachment' : 'attachments'}`,
	];

	return {
		exportId: typeof result.exportId === 'string' ? result.exportId : '',
		filename: typeof result.filename === 'string' ? result.filename : 'workspace-export.zip',
		sizeLabel: formatByteSize(result.sizeBytes),
		complete,
		status: complete ? 'complete' : 'incomplete',
		summaryLine: parts.join(' · '),
		counts: {
			pages,
			posts,
			databases,
			records,
			attachments,
			missingFiles: missingFiles.length,
			excluded: counts.excluded && typeof counts.excluded === 'object' ? counts.excluded : {},
		},
		missingFiles,
		warnings,
		limitsReached,
	};
}

/**
 * Trigger a browser download from a binary Blob (e.g. application/zip).
 *
 * @param {string} filename
 * @param {Blob} blob
 */
export function triggerBinaryDownload(filename, blob) {
	const url = URL.createObjectURL(blob);
	const link = document.createElement('a');
	link.href = url;
	link.download = filename || 'workspace-export.zip';
	link.style.display = 'none';
	document.body.appendChild(link);
	link.click();
	link.remove();
	setTimeout(() => URL.revokeObjectURL(url), 1000);
}
