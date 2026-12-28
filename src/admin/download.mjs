/**
 * Shared client-side binary download helpers (#470).
 *
 * Node-safe: no top-level DOM or window reads.
 */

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
		for (let i = 0; i < binary.length; i += 1) {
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
 * Trigger a browser download from either a Blob (`(filename, blob)`) or
 * base64-encoded binary payload (`(filename, mimeType, base64)`).
 *
 * @param {string} filename
 * @param {Blob | string} blobOrMimeType
 * @param {string} [base64]
 */
export function triggerBinaryDownload(filename, blobOrMimeType, base64) {
	/** @type {Blob} */
	let blob;
	let fallbackFilename = 'workspace-export.zip';
	if (typeof base64 === 'string') {
		const bytes = decodeBase64Bytes(base64);
		blob = new Blob([bytes], { type: typeof blobOrMimeType === 'string' && blobOrMimeType ? blobOrMimeType : 'application/zip' });
		fallbackFilename = 'wp-mem-snapshot.zip';
	} else {
		blob = /** @type {Blob} */ (blobOrMimeType);
	}
	const url = URL.createObjectURL(blob);
	const anchor = document.createElement('a');
	anchor.href = url;
	anchor.download = filename || fallbackFilename;
	anchor.style.display = 'none';
	document.body.appendChild(anchor);
	anchor.click();
	anchor.remove();
	setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * Trigger a browser download from text or other Blob-compatible content.
 *
 * @param {string} filename
 * @param {string} mimeType
 * @param {BlobPart} content
 */
export function triggerFileDownload(filename, mimeType, content) {
	const blob = new Blob([content], { type: mimeType || 'text/plain; charset=utf-8' });
	triggerBinaryDownload(filename, blob);
}
