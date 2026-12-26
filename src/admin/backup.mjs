/**
 * Pure client helpers for recoverable workspace snapshots and operator restore (#360).
 *
 * Node-safe: no top-level DOM/window reads.
 */

export const DEFAULT_MAX_SNAPSHOT_BYTES = 25 * 1024 * 1024;

export const DUPLICATE_STRATEGIES = Object.freeze([
	{ value: 'skip', label: 'Skip previously restored items (safe retry)' },
	{ value: 'update', label: 'Update previously restored items' },
	{ value: 'duplicate', label: 'Import all items as new copies' },
]);

/**
 * Format byte sizes cleanly for operator display.
 *
 * @param {number} bytes
 * @returns {string}
 */
export function formatSnapshotBytes(bytes) {
	const value = Number(bytes);
	if (!Number.isFinite(value) || value < 0) return '0 B';
	if (value < 1024) return Math.round(value) + ' B';
	if (value < 1024 * 1024) return (value / 1024).toFixed(1) + ' KB';
	return (value / (1024 * 1024)).toFixed(2) + ' MB';
}

/**
 * Validate a selected snapshot archive file before uploading to the validation endpoint.
 *
 * @param {{ name?: string, size?: number } | null} file
 * @param {{ maxZipBytes?: number }} [limits]
 * @returns {{ ok: boolean, error?: string }}
 */
export function validateSnapshotFileSelection(file, limits = {}) {
	if (!file || typeof file.name !== 'string' || !file.name.trim()) {
		return { ok: false, error: 'Choose a workspace snapshot .zip archive.' };
	}
	if (!/\.zip$/i.test(file.name.trim())) {
		return { ok: false, error: 'Workspace snapshots must be .zip archives.' };
	}
	const size = Number(file.size);
	if (!Number.isFinite(size) || size <= 0) {
		return { ok: false, error: 'The selected snapshot file is empty.' };
	}
	const max = Number(limits.maxZipBytes) > 0 ? Number(limits.maxZipBytes) : DEFAULT_MAX_SNAPSHOT_BYTES;
	if (size > max) {
		return {
			ok: false,
			error: 'Snapshot archive exceeds the maximum limit of ' + formatSnapshotBytes(max) + '.',
		};
	}
	return { ok: true };
}

/**
 * Check whether the operator has explicitly confirmed a validated restore preview.
 *
 * @param {{ valid?: boolean, confirmationToken?: string, confirmationPhrase?: string } | null} preview
 * @param {boolean} acknowledged
 * @param {string} typedPhrase
 * @returns {boolean}
 */
export function isRestoreConfirmationReady(preview, acknowledged, typedPhrase) {
	if (!preview || preview.valid !== true) return false;
	if (typeof preview.confirmationToken !== 'string' || !preview.confirmationToken.startsWith('cfm_')) {
		return false;
	}
	if (typeof preview.confirmationPhrase !== 'string' || !preview.confirmationPhrase.trim()) {
		return false;
	}
	if (acknowledged !== true) return false;
	return typeof typedPhrase === 'string' && typedPhrase.trim().toUpperCase() === preview.confirmationPhrase.trim().toUpperCase();
}

/**
 * Summarize counts from a snapshot or current workspace in a concise human-readable line.
 *
 * @param {Record<string, number> | null | undefined} counts
 * @returns {string}
 */
export function formatSnapshotCounts(counts) {
	if (!counts || typeof counts !== 'object') return 'No items';
	const parts = [
		[counts.pages || 0, 'pages'],
		[counts.posts || 0, 'posts'],
		[counts.databases || 0, 'databases'],
		[counts.records || 0, 'records'],
		[counts.attachments || 0, 'attachments'],
		[counts.comments || 0, 'comments'],
		[counts.grants || 0, 'grants'],
	];
	return parts.map(([n, label]) => `${n} ${label}`).join(' · ');
}

/**
 * Decode a base64 string into a Uint8Array in both browser and Node environments.
 *
 * @param {string} base64
 * @returns {Uint8Array<ArrayBuffer>}
 */
export function decodeBase64Bytes(base64) {
	if (typeof atob === 'function') {
		const binary = atob(base64);
		const out = new Uint8Array(binary.length);
		for (let i = 0; i < binary.length; i++) {
			out[i] = binary.charCodeAt(i);
		}
		return out;
	}
	const NodeBuffer = /** @type {{ from: (data: string, encoding: string) => Uint8Array }} */ (
		/** @type {any} */ (globalThis).Buffer
	);
	return Uint8Array.from(NodeBuffer.from(base64, 'base64'));
}

/**
 * Trigger an authenticated client-side download from base64-encoded binary archive bytes.
 * Never exposes a public URL on the server.
 *
 * @param {string} filename
 * @param {string} mimeType
 * @param {string} base64
 */
export function triggerBinaryDownload(filename, mimeType, base64) {
	const bytes = decodeBase64Bytes(base64);
	const blob = new Blob([bytes], { type: mimeType || 'application/zip' });
	const url = URL.createObjectURL(blob);
	const anchor = document.createElement('a');
	anchor.href = url;
	anchor.download = filename || 'wp-mem-snapshot.zip';
	anchor.style.display = 'none';
	document.body.appendChild(anchor);
	anchor.click();
	anchor.remove();
	setTimeout(() => URL.revokeObjectURL(url), 1000);
}
