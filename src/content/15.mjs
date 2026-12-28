function buildDownloadUrl(mediaId, filename) {
    return `/media/${mediaId}/${filename}`;
}

function buildAttachmentEntry(mediaItem) {
    return {
        mediaId: mediaItem.id,
        filename: mediaItem.filename,
        downloadUrl: buildDownloadUrl(mediaItem.id, mediaItem.filename),
        sha256: mediaItem.sha256,
    };
}

function sanitizeHeaderFilename(filename) {
    return String(filename ?? '').replace(/["\\\r\n]/g, '_');
}

function canViewerAccessPage(page, viewer) {
    if (!page) {
        return false;
    }

    if (page.visibility !== 'private') {
        return true;
    }

    if (!viewer || !viewer.id) {
        return false;
    }

    if (viewer.role === 'admin' || viewer.role === 'administrator') {
        return true;
    }

    if (page.ownerId && page.ownerId === viewer.id) {
        return true;
    }

    return Array.isArray(page.allowedUsers) && page.allowedUsers.includes(viewer.id);
}

function deniedResponse(status) {
    return {
        allowed: false,
        status,
        filename: null,
        mimeType: null,
        size: null,
        sha256: null,
        contentDisposition: null,
    };
}

export function attachFileToPage({ page, mediaLibrary = [], source } = /** @type {any} */ ({})) {
    const nextPage = structuredClone(page);
    nextPage.attachments = Array.isArray(nextPage.attachments) ? nextPage.attachments : [];
    const nextLibrary = structuredClone(mediaLibrary);

    if (!source) {
        return { page: nextPage, mediaLibrary: nextLibrary };
    }

    let mediaItem = null;

    if (source.kind === 'upload') {
        const existing = nextLibrary.find((item) => item.id === source.id);
        if (existing) {
            mediaItem = existing;
        } else {
            mediaItem = {
                id: source.id,
                filename: source.filename,
                mimeType: source.mimeType,
                size: source.size,
                sha256: source.sha256,
            };
            nextLibrary.push(mediaItem);
        }
    } else if (source.kind === 'library') {
        mediaItem = nextLibrary.find((item) => item.id === source.mediaId) ?? null;
    }

    if (mediaItem) {
        const alreadyAttached = nextPage.attachments.some(
            (attachment) => attachment.mediaId === mediaItem.id,
        );
        if (!alreadyAttached) {
            nextPage.attachments.push(buildAttachmentEntry(mediaItem));
        }
    }

    return { page: nextPage, mediaLibrary: nextLibrary };
}

export function resolveAttachmentDownload({ page, mediaLibrary = [], mediaId, viewer } = /** @type {any} */ ({})) {
    if (!canViewerAccessPage(page, viewer)) {
        return deniedResponse(403);
    }

    const attachments = Array.isArray(page?.attachments) ? page.attachments : [];
    const isAttached = attachments.some((attachment) => attachment.mediaId === mediaId);
    const mediaItem = mediaLibrary.find((item) => item.id === mediaId);

    if (!isAttached || !mediaItem) {
        return deniedResponse(404);
    }

    const safeName = sanitizeHeaderFilename(mediaItem.filename);
    return {
        allowed: true,
        status: 200,
        filename: mediaItem.filename,
        mimeType: mediaItem.mimeType,
        size: mediaItem.size,
        sha256: mediaItem.sha256,
        contentDisposition: `attachment; filename="${safeName}"`,
    };
}
